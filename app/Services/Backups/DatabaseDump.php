<?php

namespace App\Services\Backups;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Writes the database to one file and reads it back, with Postgres' own programs.
 */
class DatabaseDump
{
    /** Their contents come back by themselves, or are worth nothing a day later. Pictures alone would be most of the file. */
    private const array WITHOUT_CONTENTS = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'sessions', 'ship_images'];

    public function write(string $path): void
    {
        $this->run([
            'pg_dump', '--format=custom', '--compress=zstd:1', '--no-owner', '--no-privileges', '--table=public.*',
            ...array_map(fn (string $table): string => "--exclude-table-data=public.{$table}", self::WITHOUT_CONTENTS),
            "--file={$path}",
        ]);

        $this->check($path);
    }

    /**
     * @throws RuntimeException if the file is not a complete copy of this site's database
     */
    public function check(string $path): void
    {
        if (! str_contains($this->run(['pg_restore', '--list', $path])->output(), 'TABLE DATA public kills ')) {
            throw new RuntimeException('The copy of the database has no kills table.');
        }
    }

    /**
     * Replaces everything in the database, or nothing if any of it fails.
     */
    public function restore(string $path): void
    {
        $this->check($path);
        $this->run([
            'pg_restore', '--clean', '--if-exists', '--no-owner', '--no-privileges', '--single-transaction', '--exit-on-error',
            '--dbname='.DB::connection()->getDatabaseName(), $path,
        ]);
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command): ProcessResult
    {
        $connection = DB::connection()->getConfig();

        // In the environment, because everybody on a machine can read the arguments of a program.
        return Process::timeout(600)->env([
            'PGHOST' => $connection['host'] ?? '',
            'PGPORT' => (string) ($connection['port'] ?? 5432),
            'PGDATABASE' => $connection['database'] ?? '',
            'PGUSER' => $connection['username'] ?? '',
            'PGPASSWORD' => $connection['password'] ?? '',
            'PGSSLMODE' => $connection['sslmode'] ?? 'prefer',
            'PGCONNECT_TIMEOUT' => '30',
        ])->run($command)->throw();
    }
}
