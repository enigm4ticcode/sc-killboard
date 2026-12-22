<?php

use App\Models\ShipImage;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->withoutVite();
    $this->folder = storage_path('framework/testing/public-'.uniqid());
    File::makeDirectory($this->folder, recursive: true);
    $this->app->usePublicPath($this->folder);
    $this->hash = str_repeat('ab', 32);
    ShipImage::query()->create(['hash' => $this->hash, 'size' => 'small', 'width' => 416, 'height' => 256, 'contents' => base64_encode("webp\x00bytes")]);
});

afterEach(function () {
    File::chmod($this->folder, 0755);
    File::deleteDirectory($this->folder);
});

it('sends a picture that browsers may keep forever and leaves a copy for the web server', function () {
    $response = $this->get("/ship-images/{$this->hash}-small.webp")->assertOk()
        ->assertContent("webp\x00bytes")
        ->assertHeader('Content-Type', 'image/webp');

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable')
        ->and($response->headers->getCookies())->toBe([])
        ->and(File::get("{$this->folder}/ship-images/{$this->hash}-small.webp"))->toBe("webp\x00bytes")
        ->and(File::files("{$this->folder}/ship-images"))->toHaveCount(1);
});

it('still sends the picture when the disk is read-only', function () {
    File::chmod($this->folder, 0555);

    $this->get("/ship-images/{$this->hash}-small.webp")->assertOk()->assertContent("webp\x00bytes");

    expect(File::isDirectory("{$this->folder}/ship-images"))->toBeFalse();
});

it('has nobody keep the answer that a picture is missing, because it can be there a moment later', function () {
    $answer = $this->get('/ship-images/'.str_repeat('cd', 32).'-small.webp')->assertNotFound()->assertContent('');

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('max-age');
});

it('answers 404 without a page for anything else', function (string $path) {
    $this->get("/ship-images/{$path}")->assertNotFound();

    expect(File::isDirectory("{$this->folder}/ship-images"))->toBeFalse();
})->with([
    fn () => str_repeat('ab', 32).'-large.webp',
    fn () => str_repeat('cd', 32).'-small.webp',
    fn () => str_repeat('ab', 32).'-huge.webp',
    '..%2F..%2F.env',
    'x-small.webp',
]);
