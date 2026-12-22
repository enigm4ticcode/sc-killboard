<?php

use Illuminate\Support\Facades\File;

/**
 * @return array<string, array<string, string>>
 */
function supervisedPrograms(): array
{
    $sections = parse_ini_file(base_path('docker/supervisord.conf'), true, INI_SCANNER_RAW);

    return array_filter($sections, static fn (string $name): bool => str_starts_with($name, 'program:'), ARRAY_FILTER_USE_KEY);
}

it('restarts every process that ends, also one that ended without an error', function () {
    $programs = supervisedPrograms();

    expect($programs)->toHaveKeys(['program:octane', 'program:ssr', 'program:queue', 'program:schedule', 'program:nightwatch']);

    foreach ($programs as $program) {
        expect($program['autorestart'] ?? null)->toBe('true')
            ->and($program['user'] ?? null)->toBe('www-data');
    }
});

it('gives up on a job before the queue hands it out a second time', function () {
    expect(preg_match('/--timeout=(\d+)/', supervisedPrograms()['program:queue']['command'], $matches))->toBe(1)
        ->and((int) $matches[1])->toBeLessThan(config('queue.connections.database.retry_after'));
});

it('gives every job less time than the queue waits before it hands it out again', function () {
    foreach (File::files(app_path('Jobs')) as $file) {
        $timeout = (new ReflectionClass('App\\Jobs\\'.$file->getBasename('.php')))->getDefaultProperties()['timeout'] ?? 0;

        expect($timeout)->toBeLessThan(config('queue.connections.database.retry_after'), $file->getBasename());
    }
});

it('keeps the settings of the machine above the first table of fly.toml, where Fly reads them', function (string $setting) {
    $toml = file_get_contents(base_path('fly.toml'));

    expect(preg_match("/^{$setting} = /m", $toml, $matches, PREG_OFFSET_CAPTURE))->toBe(1)
        ->and($matches[0][1])->toBeLessThan(strpos($toml, "\n["));
})->with(['swap_size_mb', 'kill_signal', 'kill_timeout']);

it('lets nobody keep the answer that a build file is missing', function () {
    $caddyfile = file_get_contents(base_path('docker/octane/Caddyfile'));

    expect($caddyfile)->toMatch('/handle \/build\/\* \{\s+header Cache-Control "no-store"\s+respond 404\s+\}/');
});

it('installs mbstring in the image, which the base image for PHP 8.6 comes without', function () {
    expect(preg_match('/^RUN install-php-extensions (.+)$/m', file_get_contents(base_path('Dockerfile')), $matches))->toBe(1)
        ->and(explode(' ', $matches[1]))->toContain('mbstring');
});
