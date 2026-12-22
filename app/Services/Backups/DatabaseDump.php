<?php

namespace App\Services\Backups;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Writes the database to one file and reads it back, with Postgres' own programs.
 */
class DatabaseDump
{
    /** Their contents come back by themselves, or are worth nothing a day later. Pictures alone would be most of the file. */
    private const array WITHOUT_CONTENTS = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'sessions', 'ship_images'];

    /** Tables only, and not the whole schema: the extension that finds misspelled names lives there too. */
    private const string DROP_EVERY_TABLE = <<<'SQL'
        do $$
        declare
            found text;
        begin
            for found in select tablename from pg_tables where schemaname = 'public' loop
                execute format('drop table if exists public.%I cascade', found);
            end loop;
        end $$
        SQL;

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
     *
     * Every table there is goes first, also those the copy does not know because a later release added them. The
     * "--clean" of pg_restore drops only what is in the copy, and fails when a newer table refers to one of those.
     */
    public function restore(string $path): void
    {
        $this->check($path);
        $script = (string) tempnam(sys_get_temp_dir(), 'restore');

        try {
            $this->run(['pg_restore', '--no-owner', '--no-privileges', "--file={$script}", $path]);
            $this->run([
                'psql', '--no-psqlrc', '--quiet', '--single-transaction', '--set=ON_ERROR_STOP=1',
                '--command='.self::DROP_EVERY_TABLE, "--file={$script}",
            ]);
        } finally {
            // It holds the whole database in plain text.
            File::delete($script);
        }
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
