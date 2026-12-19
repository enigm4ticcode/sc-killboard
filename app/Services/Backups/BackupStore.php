<?php

namespace App\Services\Backups;

use App\Services\R2Bucket;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;

/**
 * The private bucket in Cloudflare R2 that keeps the copies of the database. The bucket deletes old copies by
 * itself (README, "Backups").
 */
class BackupStore
{
    public function isSetUp(): bool
    {
        return $this->bucket()->isSetUp();
    }

    /**
     * @throws RequestException
     */
    public function put(string $name, string $path): void
    {
        // R2 refuses the file if it arrives with another hash.
        $this->request('PUT', $name, hash_file('sha256', $path))
            ->withBody(Utils::streamFor(Utils::tryFopen($path, 'r')), 'application/octet-stream')
            ->put($this->bucket()->address($name))
            ->throw();
    }

    /**
     * @throws RequestException
     */
    public function get(string $name, string $path): void
    {
        $this->request('GET', $name, R2Bucket::NO_BODY)->sink($path)->get($this->bucket()->address($name))->throw();
    }

    private function request(string $method, string $name, string $contentHash): PendingRequest
    {
        return $this->bucket()->request($method, $name, $contentHash)->connectTimeout(10)->timeout(300);
    }

    private function bucket(): R2Bucket
    {
        return new R2Bucket(
            config('services.backups.endpoint'), config('services.backups.bucket'), config('services.backups.key'), config('services.backups.secret'),
        );
    }
}
