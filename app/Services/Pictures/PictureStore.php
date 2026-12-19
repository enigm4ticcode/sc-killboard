<?php

namespace App\Services\Pictures;

use App\Services\R2Bucket;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;

/**
 * The public bucket in Cloudflare R2 with the site's own copies of pilots' pictures and organizations' emblems.
 * Everybody can read a file at its address and nobody can list the bucket. A file is named after its contents: it
 * never changes, so browsers may keep it for good, and two rows with the same picture share one file.
 */
class PictureStore
{
    /**
     * A year for browsers, which is as long as they keep anything: a file never changes. A day for whatever stands
     * between the bucket and the browsers ("s-maxage"), which is Cloudflare's own cache: a file that was deleted,
     * such as the copy of a removed pilot, is then no longer handed out from there for the rest of the year.
     */
    private const string KEEP = 'public, max-age=31536000, s-maxage=86400, immutable';

    /** What the owner is told while the endpoint is written in a way the site cannot use (isMisspelled). */
    public const string MISSPELLED = 'PICTURES_ENDPOINT has to be the address of the Cloudflare account and nothing else, '
        .'like https://<account id>.r2.cloudflarestorage.com: with "https://" before it and without the bucket\'s name after it. '
        .'No picture is copied until it is (README, "Pilot pictures").';

    /**
     * Without the three secrets there is no bucket: no copy is made, nothing is sent to anybody, and pages show
     * a letter in place of a picture. The same goes while the endpoint is misspelled.
     */
    public function isSetUp(): bool
    {
        return $this->bucket()->isSetUp() && $this->bucket()->hasPlainEndpoint();
    }

    /**
     * The secrets are there, but the endpoint is not the account's address alone. Pages read a copy at the public
     * address followed by its name, so it has to be written under exactly that name. Written with the bucket's
     * name after the endpoint, every copy would land in a folder and every page would name a picture that is not
     * there. Written without "https://", every attempt would fail after RSI was asked for the picture.
     */
    public function isMisspelled(): bool
    {
        return $this->bucket()->isSetUp() && ! $this->bucket()->hasPlainEndpoint();
    }

    /**
     * The name of a copy in the bucket, which is also what follows the bucket's public address.
     *
     * @param  string  $kind  whose picture it is: Pictures::PILOTS or Pictures::ORGANIZATIONS
     * @param  string  $hash  of the copy's own bytes
     */
    public static function name(string $kind, string $hash): string
    {
        return "{$kind}/{$hash}.webp";
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function put(string $name, string $webp): void
    {
        // R2 refuses the file if it arrives with another hash.
        $this->request('PUT', $name, hash('sha256', $webp))
            ->withHeaders(['Cache-Control' => self::KEEP])
            ->withBody($webp, 'image/webp')
            ->put($this->bucket()->address($name))
            ->throw();
    }

    /**
     * Deleting a file that is not there is no error to R2.
     *
     * @throws ConnectionException|RequestException
     */
    public function delete(string $name): void
    {
        $this->request('DELETE', $name, R2Bucket::NO_BODY)->delete($this->bucket()->address($name))->throw();
    }

    private function request(string $method, string $name, string $contentHash): PendingRequest
    {
        return $this->bucket()->request($method, $name, $contentHash)->connectTimeout(5)->timeout(10);
    }

    private function bucket(): R2Bucket
    {
        return new R2Bucket(
            config('services.pictures.endpoint'), config('killboard.pictures.bucket'), config('services.pictures.key'), config('services.pictures.secret'),
        );
    }
}
