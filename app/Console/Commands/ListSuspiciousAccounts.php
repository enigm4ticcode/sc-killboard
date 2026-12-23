<?php

namespace App\Console\Commands;

use App\Services\Kills\SuspiciousAccounts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Where to look first for people who make kills up. It changes nothing: what to do about an account is for the owner
 * to decide, with accounts:ban and reports:remove.
 */
#[Signature('reports:suspicious {--days= : Only kills of the past days} {--limit=20 : How many accounts}')]
#[Description('List the accounts answerable for the most suspicious kills')]
class ListSuspiciousAccounts extends Command
{
    public function handle(SuspiciousAccounts $accounts): int
    {
        $days = $this->option('days');
        $limit = $this->option('limit');

        if (($days !== null && (int) $days < 1) || (int) $limit < 1) {
            $this->components->error('--days and --limit are whole numbers from 1 on.');

            return self::FAILURE;
        }

        $most = $accounts->most((int) $limit, $days === null ? null : (int) $days);

        if ($most === []) {
            $this->components->info('No kill is suspicious.');

            return self::SUCCESS;
        }

        $this->table(
            ['Account', 'Pilots', 'Suspicious', 'Too many', 'Same victim', 'All kills', 'Mostly against', 'Latest'],
            array_map(fn (array $row): array => [
                match (true) {
                    $row['account'] === null => 'deleted',
                    $row['isBanned'] => "{$row['account']} (banned already)",
                    default => "{$row['account']} {$row['name']}",
                },
                implode(', ', $row['pilots']) ?: '-',
                $row['suspicious'],
                $row['tooMany'],
                $row['sameVictim'],
                $row['kills'],
                $this->against($row['against']),
                $row['latest'],
            ], $most),
        );
        $this->components->info(
            'Look at the kills first: /admin/kills/ and the number under "Latest". accounts:ban with the number of an account stops it '
            .'and hides the kills of its pilots while the ban lasts. reports:remove with the number under "Latest" takes back for good '
            .'everything that account has reported.',
        );

        return self::SUCCESS;
    }

    /**
     * @param  array{pilot: string|null, number: string|null, account: int|null, kills: int}  $against
     */
    private function against(array $against): string
    {
        $victim = $against['pilot'] ?? "number {$against['number']}";
        $account = $against['account'] === null ? '' : " (account {$against['account']})";

        return "{$victim}{$account}: {$against['kills']}";
    }
}
