<?php

namespace App\Services\Backups;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * The private bucket in Cloudflare R2 that keeps the copies of the database. R2 speaks Amazon's S3 protocol. Two
 * requests do not need Amazon's library. The bucket deletes old copies by itself (README, "Backups").
 */
class BackupStore
{
    private const string SIGNED_HEADERS = 'host;x-amz-content-sha256;x-amz-date';

    public function isSetUp(): bool
    {
        return collect(['endpoint', 'bucket', 'key', 'secret'])->every(fn (string $name): bool => filled($this->setting($name)));
    }

    /**
     * @throws RequestException
     */
    public function put(string $name, string $path): void
    {
        // R2 refuses the file if it arrives with another hash.
        $this->request('PUT', $name, hash_file('sha256', $path))
            ->withBody(Utils::streamFor(Utils::tryFopen($path, 'r')), 'application/octet-stream')
            ->put($this->address($name))
            ->throw();
    }

    /**
     * @throws RequestException
     */
    public function get(string $name, string $path): void
    {
        $this->request('GET', $name, hash('sha256', ''))->sink($path)->get($this->address($name))->throw();
    }

    private function request(string $method, string $name, string $contentHash): PendingRequest
    {
        $time = now('UTC')->format('Ymd\THis\Z');

        return Http::connectTimeout(10)->timeout(300)->withoutRedirecting()->withHeaders([
            'x-amz-content-sha256' => $contentHash,
            'x-amz-date' => $time,
            'Authorization' => $this->signature($method, $this->address($name), $contentHash, $time),
        ]);
    }

    /**
     * Amazon's "Signature Version 4". The secret itself is never sent.
     */
    private function signature(string $method, string $address, string $contentHash, string $time): string
    {
        $url = parse_url($address);
        $host = $url['host'].(isset($url['port']) ? ":{$url['port']}" : '');
        $scope = [substr($time, 0, 8), 'auto', 's3', 'aws4_request'];

        $request = implode("\n", [
            $method, $url['path'], '', "host:{$host}", "x-amz-content-sha256:{$contentHash}", "x-amz-date:{$time}", '', self::SIGNED_HEADERS, $contentHash,
        ]);
        $text = implode("\n", ['AWS4-HMAC-SHA256', $time, implode('/', $scope), hash('sha256', $request)]);
        $key = array_reduce($scope, fn (string $key, string $part): string => hash_hmac('sha256', $part, $key, true), 'AWS4'.$this->setting('secret'));

        return 'AWS4-HMAC-SHA256 Credential='.$this->setting('key').'/'.implode('/', $scope)
            .', SignedHeaders='.self::SIGNED_HEADERS.', Signature='.hash_hmac('sha256', $text, $key);
    }

    private function address(string $name): string
    {
        return rtrim($this->setting('endpoint'), '/').'/'.$this->setting('bucket').'/'.$name;
    }

    private function setting(string $name): string
    {
        return (string) config("services.backups.{$name}");
    }
}
