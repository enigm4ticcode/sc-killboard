<?php

namespace App\Services\Kills;

use App\Enums\KillStanding;
use App\Models\AppLink;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\PlaceSighting;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\Ship;
use App\Models\User;
use App\Services\Board;
use App\Services\Pictures\Pictures;
use App\Services\Sitemap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the owner of the site does when a person cheats, or asks to be taken off the board.
 */
class Moderation
{
    public function __construct(
        private readonly KillMerger $merger,
        private readonly Pilots $pilots,
        private readonly Standings $standings,
        private readonly Board $board,
        private readonly Pictures $pictures,
        private readonly Sitemap $sitemap,
    ) {}

    /**
     * Everything the account behind this report has reported, also after that account was deleted.
     *
     * @return Builder<KillReport>
     */
    public function reportsOfTheSameAccount(KillReport $report): Builder
    {
        return $report->user_id !== null
            ? KillReport::query()->where('user_id', $report->user_id)
            : KillReport::query()->where('former_account', $report->former_account ?? '');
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
        // The pilots and places whose pages change: those of every kill as it was, and as it is when it stays, and
        // those of the kills that are suspicious or no longer suspicious because of it. Noted on the way, because the
        // kills can be very many, and told to the board only when everything is stored: a page read before that would
        // be the old one again.
        $pilots = collect();
        $places = collect();

        [$removed, $hasLeft, $players, $copies] = DB::transaction(function () use ($report, $pilots, $places): array {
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

            $this->reportsOfTheSameAccount($report)->with('kill')->lazyById()->each(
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

            PlaceSighting::query()->where('user_id', $report->user_id)->delete();

            return [$removed, $hasLeft, $players, $this->deleteUnused($players, $ships)];
        });

        // After everything is stored: had that failed, the pilots would still be there and their pictures gone.
        $copies->each(fn (string $hash) => $this->pictures->discard(Pictures::PILOTS, $hash));

        $this->board->refresh(pilots: $players->concat($pilots)->unique(), places: $places, killsAreGone: $removed > 0 || $hasLeft);

        return $removed;
    }

    /**
     * Ends all access of an account and gives back its pilots. Its kills stay. So does the account itself, or its
     * owner could simply sign in again, but of the person only the number at Discord that keeps them out.
     */
    public function ban(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'name' => 'Banned account',
                'avatar' => null,
                'rsi_code' => null,
                'banned_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();
            $user->players->each($this->release(...));
            AppLink::query()->whereBelongsTo($user)->delete();
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();
        });
    }

    /**
     * Lets a banned person sign in again. Their name and picture come back with that, their pilots when their app
     * reports the next kill, and the app has to be connected anew.
     */
    public function unban(User $user): void
    {
        $user->forceFill(['banned_at' => null])->save();
    }

    /**
     * Makes a pilot nobody's, with no game number, as if their app had never reported anything. Their kills stay.
     */
    public function release(Player $player): void
    {
        DB::transaction(function () use ($player): void {
            $this->pilots->forgetNumbers($player);
            $player->update(['user_id' => null, 'verified_at' => null]);
        });

        $this->board->refresh(pilots: [$player->id]);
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
