<?php

namespace App\Services\Audit;

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\ChannelPurpose;
use App\Enums\HoldDelay;
use App\Models\AuditEntry;
use App\Models\User;
use App\Support\AdminText;
use Illuminate\Support\Collection;

/**
 * The log in words, for the admin pages and for the owner's channel in Discord. The names of accounts are looked up when
 * it is read, so a deleted account has none.
 */
final class AuditText
{
    /** What only somebody who runs the site can do. With nobody signed in, it was done with a command. */
    private const array DONE_BY_ADMINS = [
        AuditAction::AccountBanned, AuditAction::AccountUnbanned, AuditAction::AccountProtected, AuditAction::AccountUnprotected, AuditAction::AdminAdded, AuditAction::AdminRemoved,
        AuditAction::PilotReleased, AuditAction::PilotRemoved, AuditAction::ReportsRemoved, AuditAction::KillsRemoved,
    ];

    /**
     * @param  Collection<int, AuditEntry>  $entries
     * @return list<array{id: int, at: string, text: string, account: int|null, accountName: string|null, by: string|null, byAccount: int|null}>
     */
    public static function lines(Collection $entries, ?string $locale = null): array
    {
        $names = User::query()
            ->whereKey($entries->pluck('actor_id')->concat($entries->pluck('account_id'))->filter()->unique()->values())
            ->whereNull('closed_at')
            ->pluck('name', 'id');

        return $entries->map(fn (AuditEntry $entry): array => [
            'id' => $entry->id,
            'at' => $entry->created_at->toJSON(),
            'text' => self::say($entry, $locale),
            'account' => $entry->account_id,
            'accountName' => $names[$entry->account_id] ?? null,
            'by' => match (true) {
                $entry->actor_id === null => in_array($entry->action, self::DONE_BY_ADMINS, true) ? AdminText::say('log.command', locale: $locale) : null,
                // Whoever did something to their own account needs no mention.
                $entry->actor_id === $entry->account_id => null,
                default => $names[$entry->actor_id] ?? AdminText::say('log.account', ['number' => $entry->actor_id], $locale),
            },
            'byAccount' => $entry->actor_id === $entry->account_id ? null : $entry->actor_id,
        ])->values()->all();
    }

    private static function say(AuditEntry $entry, ?string $locale): string
    {
        $number = fn (string $name): int => (int) ($entry->details[$name] ?? 0);
        $key = 'did.'.$entry->action->value;

        return match ($entry->action) {
            AuditAction::AccountBanned => match ($length = BanLength::tryFrom((string) ($entry->details['length'] ?? '')) ?? BanLength::Forever) {
                BanLength::Forever => AdminText::say("{$key}_forever", locale: $locale),
                default => AdminText::say($key, ['length' => AdminText::say("length.{$length->value}", locale: $locale)], $locale),
            },
            AuditAction::AccountProtected => AdminText::say($key, [
                'delay' => AdminText::say('delay.'.(HoldDelay::tryFrom((string) ($entry->details['delay'] ?? '')) ?? HoldDelay::longest())->value, locale: $locale),
                'length' => AdminText::say('length.'.(BanLength::tryFrom((string) ($entry->details['length'] ?? '')) ?? BanLength::Forever)->value, locale: $locale),
            ], $locale),
            AuditAction::AdminAdded, AuditAction::AdminRemoved, AuditAction::AdminSignedIn => AdminText::say(
                $key.'_'.(AdminRole::tryFrom((string) ($entry->details['role'] ?? '')) ?? AdminRole::Full)->value, locale: $locale,
            ),
            AuditAction::ReportsRemoved => AdminText::count($key, $number('reports'), [
                'kills' => AdminText::count('did.kills.removed', $number('kills'), locale: $locale),
            ], $locale),
            AuditAction::KillsRemoved => isset($entry->details['kill'])
                ? AdminText::say('did.kills.removed_one', ['number' => $number('kill')], $locale)
                : AdminText::count($key, $number('kills'), locale: $locale),
            AuditAction::PilotFromBanned => AdminText::say($key, ['number' => $number('banned')], $locale),
            AuditAction::FeedbackSent => AdminText::say($key, ['number' => $number('feedback')], $locale),
            AuditAction::ChannelAdded, AuditAction::ChannelRemoved => AdminText::say(
                $key.'_'.(ChannelPurpose::tryFrom((string) ($entry->details['purpose'] ?? '')) ?? ChannelPurpose::Kills)->value, locale: $locale,
            ),
            AuditAction::ChannelJoined, AuditAction::ChannelLeft, AuditAction::ChannelTakenOver => AdminText::say($key, ['number' => $number('account')], $locale),
            default => AdminText::say($key, locale: $locale),
        };
    }
}
