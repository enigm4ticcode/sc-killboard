<?php

namespace App\Services\Rsi;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * How much this site asks of RSI: profile pages and the pictures they name. One count for all machines and queue
 * workers, and one break for all of them when RSI asks for it. Both are kept in the cache the machines share, never
 * in the page data, which every machine has for itself.
 *
 * What runs in the background waits for a turn. A person who wants their pilot verified does not, but is counted.
 *
 * When RSI refuses the site one kind of thing, profile pages or pictures, only that kind takes a break (refused).
 * A picture that is refused says nothing about somebody's profile or about the status page, so those go on.
 */
class Pace
{
    public const string PROFILES = 'profiles';

    public const string PICTURES = 'pictures';

    private const string REQUESTS = 'rsi.requests';

    private const string BY_PEOPLE = 'rsi.requests-by-people';

    private const string PAUSED_UNTIL = 'rsi.paused-until';

    private const string REFUSED = 'rsi.refused';

    /** RSI is taken at its word up to a day. An answer can also name a year, and nothing would ever be asked again. */
    private const int LONGEST_PAUSE = 86400;

    /** So many different pages or pictures refused one after the other are no longer about one of them. */
    private const int REFUSED_IN_A_ROW = 3;

    /**
     * Seconds for which one kind of thing is not asked for after that: longer every time, until RSI answers one
     * again. Somebody may be waiting to verify their pilot, so a profile is asked for again after an hour at the
     * latest. A picture can wait for a day.
     */
    private const array BREAKS_AFTER_REFUSALS = [
        self::PROFILES => [900, 3600],
        self::PICTURES => [900, 3600, 86400],
    ];

    /**
     * Asks for a turn, and counts the request when it may be sent. Whoever is refused comes back later: that is no
     * failure.
     *
     * The count goes on past the pace, so it is also a place in the line. The first ones refused in a minute are
     * told to come back when it is over, as many as the next minute has turns, and the ones after them a minute
     * later each time. Told the same moment, a long line would come back together, a few would get a turn, and the
     * minutes in between would go unused.
     *
     * @param  string  $kind  what is to be asked for, Pace::PROFILES or Pace::PICTURES: a kind that RSI refuses waits for its own break too
     * @return int seconds until it is worth asking again, or 0 when the request may be sent now
     */
    public function wait(string $kind): int
    {
        $paused = $this->pausedFor($kind);

        if ($paused > 0) {
            return $paused;
        }

        $turns = (int) config('killboard.rsi.requests_per_minute');
        // Counted first and looked at afterwards: two workers that ask at the same moment cannot both get the last turn.
        $place = self::countInThisMinute(self::REQUESTS) - $turns;

        if ($place <= 0) {
            return 0;
        }

        return 60 - now()->getTimestamp() % 60 + 60 * intdiv($place - 1, max(1, $turns));
    }

    /**
     * A person who wants their pilot verified is waiting at the screen, so they are not sent away for a turn. Their
     * request takes one all the same, and the background asks for one thing less in that minute. People are only
     * refused when they alone have asked for more than the pace within a minute, and never is that one person, who
     * has a limit of their own (RateLimitServiceProvider).
     *
     * What RSI gets at the very most is therefore twice the pace in a minute of the clock: once from the background
     * and once from people. Where one minute ends and the next begins the two can fall together, so within a few
     * seconds it can be what two minutes allow, four times the pace. Over an hour or a day it is twice at most.
     *
     * @return bool false when this person has to try again in a minute
     */
    public function countPerson(): bool
    {
        if (self::countInThisMinute(self::BY_PEOPLE) > (int) config('killboard.rsi.requests_per_minute')) {
            return false;
        }

        self::countInThisMinute(self::REQUESTS);

        return true;
    }

    /**
     * @param  string|null  $kind  Pace::PROFILES or Pace::PICTURES, to count in the break that kind alone takes while RSI refuses it
     * @return int seconds for which nothing at all may be asked of RSI, or nothing of this kind; 0 when it may
     */
    public function pausedFor(?string $kind = null): int
    {
        $known = Cache::many($kind === null ? [self::PAUSED_UNTIL] : [self::PAUSED_UNTIL, self::REFUSED.'.'.$kind]);
        $until = max((int) $known[self::PAUSED_UNTIL], (int) ($known[self::REFUSED.'.'.$kind]['until'] ?? 0));

        return max(0, $until - now()->getTimestamp());
    }

    /**
     * RSI answered "too many requests" or "service unavailable": nobody asks it anything for as long as it says,
     * and for a quarter of an hour when it does not say or says less.
     *
     * @param  string|null  $retryAfter  its Retry-After header: a number of seconds or a date
     */
    public function pause(?string $retryAfter = null): void
    {
        $seconds = min(self::LONGEST_PAUSE, max(self::asked($retryAfter), (int) config('killboard.rsi.pause_minutes') * 60));
        // A break that already lasts longer is not cut short by a second answer.
        $until = max(now()->getTimestamp() + $seconds, (int) Cache::get(self::PAUSED_UNTIL));

        Cache::put(self::PAUSED_UNTIL, $until, Carbon::createFromTimestamp($until));
    }

    /**
     * RSI refused a profile page or a picture (401 or 403). That can be about this one page or picture, which is
     * for whoever asked to deal with. Several different ones in a row, with no good answer in between, are about
     * this site: RSI's protection took the server for something else, or the site is blocked. More requests would
     * only make that worse, so nothing of this kind is asked for a while, longer every time, and the owner is
     * told, once for every break. Whatever else the site asks of RSI goes on.
     *
     * RSI names no time with a refusal, so the site picks one (BREAKS_AFTER_REFUSALS).
     *
     * @param  string  $kind  Pace::PROFILES or Pace::PICTURES
     * @param  string  $what  the pilot's name or the picture's address: it tells one refusal from the next
     */
    public function refused(string $kind, string $what, int $status): void
    {
        $note = Cache::get(self::REFUSED.'.'.$kind) ?? ['refused' => [], 'breaks' => 0, 'until' => 0];
        $note['refused'] = array_slice(array_values(array_unique([...$note['refused'], hash('xxh128', $what)])), -self::REFUSED_IN_A_ROW);

        // An answer to a request that was on its way when the break began starts no second one.
        if (count($note['refused']) >= self::REFUSED_IN_A_ROW && $note['until'] <= now()->getTimestamp()) {
            $seconds = self::BREAKS_AFTER_REFUSALS[$kind][min($note['breaks'], count(self::BREAKS_AFTER_REFUSALS[$kind]) - 1)];
            $note = [...$note, 'breaks' => $note['breaks'] + 1, 'until' => now()->getTimestamp() + $seconds];

            report(new RsiUnreachable(sprintf(
                'RSI refuses the site its %s (status %d, %d different ones in a row). None is asked for for %d minutes; everything else goes on.',
                $kind, $status, self::REFUSED_IN_A_ROW, intdiv($seconds, 60),
            )));
        }

        // Kept past the longest break, so that a refusal right after it is known to be one more in the row.
        Cache::put(self::REFUSED.'.'.$kind, $note, 2 * max(self::BREAKS_AFTER_REFUSALS[$kind]));
    }

    /**
     * RSI answered something of this kind: the refusals before it were about those pages or pictures, not about
     * the site, and the row ends.
     */
    public function answered(string $kind): void
    {
        Cache::forget(self::REFUSED.'.'.$kind);
    }

    /**
     * One more of something in this minute of the clock, for all machines together. The minute is part of the
     * entry's name, so a count ends with its minute and at no other time. Kept with a timer in an entry of its
     * own, as Laravel's rate limiter does, the two can end a second apart: whoever comes back at the very second
     * they were told to is then counted in the minute that is over, and sent to the back of the line.
     */
    private static function countInThisMinute(string $what): int
    {
        $entry = $what.'.'.intdiv(now()->getTimestamp(), 60);

        Cache::add($entry, 0, 120);

        return (int) Cache::increment($entry);
    }

    private static function asked(?string $retryAfter): int
    {
        $retryAfter = trim((string) $retryAfter);

        if (ctype_digit($retryAfter)) {
            return (int) min((float) $retryAfter, self::LONGEST_PAUSE);
        }

        $date = $retryAfter === '' ? false : strtotime($retryAfter);

        return $date === false ? 0 : max(0, $date - now()->getTimestamp());
    }
}
