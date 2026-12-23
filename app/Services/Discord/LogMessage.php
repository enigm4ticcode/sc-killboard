<?php

namespace App\Services\Discord;

use App\Models\AuditEntry;
use App\Services\Audit\AuditText;
use App\Support\AdminText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Some lines of the log, as the owner's channel in Discord shows them. Accounts are in it by number, those of the
 * admins too, with a link to their admin page: what is posted in Discord stays there, also when somebody deletes their
 * account.
 */
final class LogMessage
{
    /** Lines in one message. A description in Discord has room for 4096 characters, and for this many of the longest lines. */
    public const int MOST = 10;

    /**
     * @param  Collection<int, AuditEntry>  $entries
     * @param  string|null  $locale  the language of whoever chose the channel
     * @return array<string, mixed>
     */
    public static function of(Collection $entries, ?string $locale = null): array
    {
        $account = fn (int $number): string => DiscordText::link(AdminText::say('log.account', ['number' => $number], $locale), "/admin/accounts/{$number}");
        $lines = array_map(fn (array $line): string => implode(' ', array_filter([
            // Discord shows every reader the time in their own time zone.
            '<t:'.Carbon::parse($line['at'])->getTimestamp().':f>',
            '**'.DiscordText::plain($line['text']).'**',
            $line['account'] === null ? null : $account($line['account']),
            $line['by'] === null ? null : AdminText::say('log.by', ['name' => $line['byAccount'] === null ? $line['by'] : $account($line['byAccount'])], $locale),
        ])), AuditText::lines($entries, $locale));

        return SiteMessage::note(implode("\n", $lines));
    }
}
