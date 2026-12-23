<?php

namespace App\Services\Kills;

use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\KillStanding;
use App\Jobs\FinishCleanUp;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\PlaceSighting;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\Ship;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Board;
use App\Services\Pictures\Pictures;
use App\Services\Sitemap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * What the owner of the site does when a person cheats, or asks to be taken off the board.
 */
class Moderation
{
    /** Reports taken back while somebody waits for the page. The rest of a long list follows in the background. */
    private const int AT_ONCE = 200;

    public function __construct(
        private readonly KillMerger $merger,
        private readonly Pilots $pilots,
        private readonly Standings $standings,
        private readonly Board $board,
        private readonly Pictures $pictures,
        private readonly Sitemap $sitemap,
        private readonly AuditLog $log,
        private readonly Bans $bans,
    ) {}

    /**
     * Everything the account behind this report has reported, also after that account was deleted.
     *
     * @return Builder<KillReport>
     */
    public function reportsOfTheSameAccount(KillReport $report): Builder
    {
        return ReportingAccount::behind($report)->reports();
    }

    /**
     * Takes back everything the account behind this report has reported. Kills nobody else reported disappear; the
     * others become what the remaining reports say, and are confirmed only while the killer's app and the victim's app
     * both still say so. Kills of the same pilots that were suspicious because of these are judged again. A ship that
     * is off the board because the pilot credited with it had been at its controls (KillStanding::AtControls) stays off
     * it while a remaining report says so, and is a kill again when the report that said it is among the removed ones.
     *
     * @return int how many kills disappeared
     */
    public function removeReports(KillReport $report): int
    {
        $account = ReportingAccount::behind($report);
        $reports = $account->reports()->count();
        $kills = $this->remove($account->reports()->with('kill')->lazyById());

        $this->forgetPlaces($account);
        $this->log->record(AuditAction::ReportsRemoved, $account->userId, ['reports' => $reports, 'kills' => $kills]);

        return $kills;
    }

    /**
     * The same for somebody who waits for a page: what fits is taken back at once, and the rest in the background.
     *
     * @param  int  $adminId  who does it, for the log
     * @return array{reports: int, kills: int, left: int}
     */
    public function removeReportsSoon(ReportingAccount $account, int $adminId): array
    {
        $ids = $account->reports()->orderBy('id')->limit(self::AT_ONCE)->pluck('id');
        $kills = $this->remove(KillReport::query()->whereKey($ids)->with('kill')->lazyById());
        $left = $account->reports()->count();

        if ($left === 0) {
            $this->forgetPlaces($account);
        } else {
            // The last one is the last to go, and leads to the others even when the account is deleted in between.
            FinishCleanUp::dispatch($adminId, $account->key(), lastReportId: $account->reports()->max('id'));
        }

        if ($ids->isNotEmpty()) {
            $this->log->record(AuditAction::ReportsRemoved, $account->userId, ['reports' => $ids->count(), 'kills' => $kills], $adminId);
        }

        return ['reports' => $ids->count(), 'kills' => $kills, 'left' => $left];
    }

    /**
     * Takes whole kills off the board, with every report about them, whoever sent it. The other kills of the same
     * pilots are judged again.
     *
     * The newest go first: whether a kill is suspicious depends on the ones before it, so what is left of a long list
     * for the background stays as it was.
     *
     * @param  Collection<int, int>  $killIds  the newest first
     * @param  int  $adminId  who does it, for the log
     * @param  int|null  $accountId  whose kills they are, for the log
     * @return array{kills: int, left: int}
     */
    public function removeKillsSoon(Collection $killIds, int $adminId, ?int $accountId = null): array
    {
        $now = $killIds->take(self::AT_ONCE);
        $later = $killIds->slice(self::AT_ONCE)->values();

        // In one go for each kill: a kill that loses one of its reports is another kill until it loses the last.
        $kills = $this->remove(LazyCollection::make(function () use ($now) {
            foreach ($now->chunk(100) as $some) {
                yield from KillReport::query()->whereIn('kill_id', $some)->with('kill')->orderBy('kill_id')->orderBy('id')->get();
            }
        }));

        if ($later->isNotEmpty()) {
            FinishCleanUp::dispatch($adminId, $accountId === null ? null : (string) $accountId, $later->all());
        }

        if ($kills > 0) {
            $details = ['kills' => $kills, ...($killIds->count() === 1 ? ['kill' => (int) $killIds->first()] : [])];
            $this->log->record(AuditAction::KillsRemoved, $accountId, $details, $adminId);
        }

        return ['kills' => $kills, 'left' => $later->count()];
    }

    /**
     * Deletes reports, and the kills that nobody else has reported.
     *
     * @param  LazyCollection<int, KillReport>  $reports  with their kill
     * @return int how many kills disappeared
     */
    private function remove(LazyCollection $reports): int
    {
        // The pilots and places whose pages change: those of every kill as it was, and as it is when it stays, and
        // those of the kills that are suspicious or no longer suspicious because of it. Noted on the way, because the
        // kills can be very many, and told to the board only when everything is stored: a page read before that would
        // be the old one again.
        $pilots = collect();
        $places = collect();

        [$removed, $hasLeft, $players, $copies] = DB::transaction(function () use ($reports, $pilots, $places): array {
            $removed = 0;
            // Whether a ship that stays is off the board now.
            $hasLeft = false;
            $players = collect();
            $ships = collect();
            // From when to when each pilot lost kills on each server. What depends on them is judged once at the end.
            $gone = [];

            $note = function (Kill $changed) use ($pilots, $places): void {
                $pilots->push($changed->killer_id, $changed->victim_id);
                $places->put("{$changed->system}/{$changed->place}", [$changed->system, $changed->place]);
            };

            $reports->each(
                function (KillReport $report) use (&$removed, &$gone, &$hasLeft, $players, $ships, $places, $note): void {
                    $kill = $report->kill;
                    $players->push($report->killer_id, $kill->killer_id, $kill->victim_id);
                    $ships->push($kill->ship_id, $kill->killer_ship_id);
                    $places->put("{$kill->system}/{$kill->place}", [$kill->system, $kill->place]);
                    $this->forgetNumber($report, $kill);
                    $report->delete();

                    if ($kill->reports()->exists()) {
                        $wasOnTheBoard = $kill->standing !== KillStanding::AtControls;
                        array_map($note, [$kill, ...$this->merger->merge($kill)]);
                        $hasLeft = $hasLeft || ($wasOnTheBoard && $kill->standing === KillStanding::AtControls);

                        return;
                    }

                    $kill->delete();
                    $removed++;

                    if ($kill->killer_id !== null) {
                        $known = $gone["{$kill->environment}/{$kill->killer_id}"] ?? null;
                        $gone["{$kill->environment}/{$kill->killer_id}"] = [
                            $kill->environment,
                            $kill->killer_id,
                            $known === null ? $kill->destroyed_at : $known[2]->min($kill->destroyed_at),
                            $known === null ? $kill->destroyed_at : $known[3]->max($kill->destroyed_at),
                        ];
                    }
                },
            );

            foreach ($gone as $span) {
                array_map($note, $this->standings->judgeAgain(...$span));
            }

            return [$removed, $hasLeft, $players, $this->deleteUnused($players, $ships)];
        });

        // After everything is stored: had that failed, the pilots would still be there and their pictures gone.
        $copies->each(fn (string $hash) => $this->pictures->discard(Pictures::PILOTS, $hash));

        $this->board->refresh(pilots: $players->concat($pilots)->unique(), places: $places, killsAreGone: $removed > 0 || $hasLeft);

        return $removed;
    }

    /**
     * What an account whose reports are taken back said about the names of places is as doubtful.
     */
    private function forgetPlaces(ReportingAccount $account): void
    {
        if ($account->userId !== null) {
            PlaceSighting::query()->where('user_id', $account->userId)->delete();
        }
    }

    /**
     * From now on nothing counts that this account reports, or anybody else as one of its pilots, and the kills of
     * these pilots are hidden (Bans). They are back when the ban is over. The person can still sign in, and reads there
     * and in the app when that is.
     *
     * Of somebody who is banned already, it changes how long.
     */
    public function ban(User $user, BanLength $length = BanLength::Forever): void
    {
        $this->bans->put($user, $length->until());
        $this->board->refreshKillsOf($this->bans->pilotsHeld($user));
        $this->log->record(AuditAction::AccountBanned, $user->id, ['length' => $length->value]);
    }

    /**
     * Takes a ban back. The kills it had hidden are back at once.
     */
    public function unban(User $user): void
    {
        $pilots = $this->bans->pilotsHeld($user);
        $this->bans->takeBack($user);
        $this->board->refreshKillsOf($pilots);
        $this->log->record(AuditAction::AccountUnbanned, $user->id);
    }

    /**
     * Makes a pilot nobody's, with no game number, as if their app had never reported anything. Their kills stay. A
     * ban of the account that had the pilot is no longer on the pilot, and hides none of these kills any more.
     */
    public function release(Player $player): void
    {
        $account = $player->user_id;

        DB::transaction(function () use ($player): void {
            $this->pilots->forgetNumbers($player);
            $this->bans->letGo($player);
            $player->update(['user_id' => null, 'verified_at' => null]);
        });

        $this->board->refreshKillsOf([$player->id]);
        $this->log->record(AuditAction::PilotReleased, $account, ['pilot' => $player->id]);
    }

    /**
     * Takes a pilot's name, picture and organization off the board for good. Their kills stay, as those of a pilot
     * without a name, and so will everything that is reported about them later. The site's own copy of the picture
     * is deleted from the bucket, unless another pilot shows the very same one. The lists for search engines are
     * built anew, so the name is in none of them any more.
     */
    public function anonymize(Player $player): void
    {
        $copy = $player->picture_hash;
        $account = $player->user_id;

        $player->forceFill([
            'removed_key' => Player::removedKey($player->name),
            'name' => "Removed_Pilot_{$player->id}",
            'user_id' => null,
            'verified_at' => null,
            'organization_id' => null,
            'avatar' => null,
            'picture_hash' => null,
            'picture_source' => null,
        ])->save();

        $this->pictures->discard(Pictures::PILOTS, $copy);
        $this->board->refresh(pilots: [$player->id]);
        $this->sitemap->refresh();
        $this->log->record(AuditAction::PilotRemoved, $account, ['pilot' => $player->id]);
    }

    /**
     * A name that was learned for a number from this report is as doubtful as the report. The report does not say
     * which number that was, but a number it brought was stored in the same request, right before the report.
     */
    private function forgetNumber(KillReport $report, Kill $kill): void
    {
        $learned = PlayerGameId::query()->whereNull('confirmed_at')
            ->where('environment', $kill->environment)->where('player_id', $report->killer_id)
            ->whereBetween('created_at', [$report->created_at->copy()->subMinute(), $report->created_at])->get();

        foreach ($learned as $number) {
            Kill::query()->where('environment', $number->environment)->where('victim_game_id', $number->game_id)
                ->where('victim_id', $number->player_id)->update(['victim_id' => null]);
            $number->delete();
        }
    }

    /**
     * Pilots and ships that existed only because of the removed reports.
     *
     * @param  Collection<int, int|null>  $players
     * @param  Collection<int, int|null>  $ships
     * @return Collection<int, string> the site's own copies of the pictures of the pilots that are gone
     */
    private function deleteUnused(Collection $players, Collection $ships): Collection
    {
        $unused = Player::query()->whereKey($players->filter()->unique()->values())
            ->whereNull('user_id')->whereNull('removed_key')
            ->whereDoesntHave('kills')->whereDoesntHave('losses')
            ->whereNotIn('id', KillReport::query()->select('killer_id')->whereNotNull('killer_id'))
            ->whereDoesntHave('gameIds', fn (Builder $query) => $query->whereNotNull('confirmed_at'));

        $copies = $unused->clone()->whereNotNull('picture_hash')->pluck('picture_hash');
        $unused->delete();

        Ship::query()->whereKey($ships->filter()->unique()->values())->whereNull('details_synced_at')
            ->whereNotIn('id', Kill::query()->select('ship_id'))
            ->whereNotIn('id', Kill::query()->select('killer_ship_id')->whereNotNull('killer_ship_id'))
            ->delete();

        return $copies;
    }
}
