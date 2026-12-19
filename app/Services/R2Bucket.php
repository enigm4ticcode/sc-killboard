<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * One bucket in Cloudflare R2, which speaks Amazon's S3 protocol. The few requests this site sends do not need
 * Amazon's library. The copies of the database go to a private bucket (Backups\BackupStore), the small copies of
 * pilots' pictures to a public one (Pictures\PictureStore).
 */
final readonly class R2Bucket
{
    /** What Amazon's signature expects in place of the hash of a body when there is none. */
    public const string NO_BODY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private const string SIGNED_HEADERS = 'host;x-amz-content-sha256;x-amz-date';

    public function __construct(
        private ?string $endpoint,
        private ?string $bucket,
        private ?string $key,
        private ?string $secret,
    ) {}

    public function isSetUp(): bool
    {
        return filled($this->endpoint) && filled($this->bucket) && filled($this->key) && filled($this->secret);
    }

    /**
     * Whether the endpoint is the address of the account and nothing else: "https://" and a host. Only then does
     * a file get the name it is asked for by: with the bucket's name after the host, R2 puts every file into a
     * folder of that name. Without "https://" there is no host to sign a request for.
     */
    public function hasPlainEndpoint(): bool
    {
        $parts = parse_url((string) $this->endpoint);

        return is_array($parts)
            && array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) === []
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    /**
     * A request about one file that R2 accepts: it is signed for this method and for exactly these contents. The
     * caller adds the body, if there is one, and sends it to address().
     *
     * @param  string  $contentHash  SHA-256 of the body; R2 refuses the file if it arrives with another
     */
    public function request(string $method, string $name, string $contentHash = self::NO_BODY): PendingRequest
    {
        $time = now('UTC')->format('Ymd\THis\Z');

        return Http::withoutRedirecting()->withHeaders([
            'x-amz-content-sha256' => $contentHash,
            'x-amz-date' => $time,
            'Authorization' => $this->signature($method, $this->address($name), $contentHash, $time),
        ]);
    }

    public function address(string $name): string
    {
        return rtrim((string) $this->endpoint, '/')."/{$this->bucket}/{$name}";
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
        $key = array_reduce($scope, fn (string $key, string $part): string => hash_hmac('sha256', $part, $key, true), "AWS4{$this->secret}");

        return "AWS4-HMAC-SHA256 Credential={$this->key}/".implode('/', $scope)
            .', SignedHeaders='.self::SIGNED_HEADERS.', Signature='.hash_hmac('sha256', $text, $key);
    }
}
