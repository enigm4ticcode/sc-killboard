<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/**
 * Copies of the Windows app's installers in the site's public bucket (config/killboard.php, "pictures"), for the
 * Microsoft Store: it takes an installer only from an address that answers with the file itself, and GitHub's
 * addresses lead on to another one. The Store goes on downloading a version from its address for as long as it offers
 * it, so a copy is never replaced and never deleted here. The app updates itself from GitHub, not from these copies.
 */
class InstallerStore
{
    /** The file of a version never changes. */
    private const string KEEP = 'public, max-age=31536000, immutable';

    public function isSetUp(): bool
    {
        return $this->bucket()->isSetUp() && $this->bucket()->hasPlainEndpoint();
    }

    /**
     * What follows the bucket's public address: https://img.sc-killboard.com/app/SC-Killboard-Setup-1.2.3.exe
     */
    public static function name(string $version): string
    {
        return "app/SC-Killboard-Setup-{$version}.exe";
    }

    /**
     * Copies the installer of a release, unless its copy is there already.
     *
     * @param  string  $sha256  of the installer, as GitHub computed it
     *
     * @throws ConnectionException|RequestException|UnexpectedValueException
     */
    public function copy(string $version, string $url, string $sha256): void
    {
        $name = self::name($version);
        $address = $this->bucket()->address($name);

        $copy = $this->request('HEAD', $name)->timeout(5)->head($address);
        if (! $copy->notFound()) {
            $copy->throw();

            return;
        }

        $installer = Http::withUserAgent(config('killboard.user_agent'))
            ->withOptions(['allow_redirects' => ['protocols' => ['https']]])
            ->connectTimeout(5)
            ->timeout(25)
            ->get($url)
            ->throw()
            ->body();
        if (! hash_equals($sha256, hash('sha256', $installer))) {
            throw new UnexpectedValueException("The installer of version {$version} does not match its checksum on GitHub.");
        }

        // With "If-None-Match" R2 refuses to write over a file that has come to be there since the question above.
        $answer = $this->request('PUT', $name, $sha256)
            ->withHeaders(['Cache-Control' => self::KEEP, 'If-None-Match' => '*'])
            ->withBody($installer, 'application/octet-stream')
            ->timeout(25)
            ->put($address);
        if ($answer->status() !== 412) {
            $answer->throw();
        }
    }

    private function request(string $method, string $name, string $contentHash = R2Bucket::NO_BODY): PendingRequest
    {
        return $this->bucket()->request($method, $name, $contentHash)->connectTimeout(5);
    }

    private function bucket(): R2Bucket
    {
        return new R2Bucket(
            config('services.pictures.endpoint'), config('killboard.pictures.bucket'), config('services.pictures.key'), config('services.pictures.secret'),
        );
    }
}
