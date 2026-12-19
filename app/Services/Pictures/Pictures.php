<?php

namespace App\Services\Pictures;

use App\Jobs\DiscardPicture;
use App\Models\Organization;
use App\Models\Player;
use App\Services\Board;
use App\Services\Rsi\Pace;
use App\Services\Rsi\RsiPictures;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The site's own copies of pilots' pictures and organizations' emblems. Visitors' browsers load these and never
 * anything from RSI.
 *
 * A row says three things. "avatar" (a pilot) or "icon" (an organization) is the address RSI names, as the last
 * look-up found it. "picture_source" is the address the row was last brought in step with, and "picture_hash" is
 * the copy made from it, if it held a picture the site can show. While the first two differ there is work to do.
 * That is all this class goes by, so it makes no difference who wrote the address: a look-up, the release before
 * this one, or the one that still runs beside it during a deploy.
 */
class Pictures
{
    public const string PILOTS = 'pilots';

    public const string ORGANIZATIONS = 'organizations';

    /** Present while the bucket does not take what is sent to it. */
    private const string BUCKET_REFUSED = 'pictures.bucket-refused';

    /** Present for a day after the owner was told that the endpoint is misspelled. */
    private const string MISSPELLING_REPORTED = 'pictures.misspelling-reported';

    /** Rows that lost their picture and are cleared in one run of the scheduled task. That needs no request to anybody. */
    private const int FORGOTTEN_AT_ONCE = 100;

    /**
     * How long no copy is made after the bucket refused one. Every attempt costs RSI a download, and a wrong key
     * stays wrong until somebody corrects it.
     */
    private const int REFUSED_SECONDS = 3600;

    /**
     * Rows of each kind the scheduled task looks at to find the few it copies. More than it copies, because the
     * ones whose address failed not long ago are passed over (RsiPictures), and only the cache knows which those are.
     */
    private const int LOOKED_AT = 30;

    /**
     * Seconds an old file outlives the rankings that may still name it. The longest any list is kept stands in
     * killboard.leaderboards.cache_seconds, and a page that was read at the last moment still has to load it.
     */
    private const int SPARE_SECONDS = 300;

    public function __construct(
        private readonly PictureStore $store,
        private readonly RsiPictures $rsi,
        private readonly PictureMaker $maker,
        private readonly Board $board,
        private readonly Pace $pace,
    ) {}

    /**
     * Brings the copy in step with the address RSI names: nothing when it is the same as before, no copy when
     * there is no picture any more, and else a new copy, after which the old one goes.
     *
     * @return bool false when that has to wait: for a turn in the pace, for RSI, or for the bucket
     */
    public function follow(Player|Organization $owner): bool
    {
        $address = $owner->getAttribute(self::addressOf($owner));

        if ($address === $owner->picture_source) {
            return true;
        }

        if ($address === null || RsiPictures::isStock($address)) {
            $this->point($owner, null, $address);

            return true;
        }

        if (! $this->canCopy()) {
            return false;
        }

        try {
            $bytes = $this->rsi->download($address);
        } catch (RsiUnreachable) {
            return false;
        }

        $copy = $bytes === null ? null : $this->maker->make($bytes);
        // Half of SHA-256 is plenty to tell files apart, and every kill in a list carries two of these names.
        $hash = $copy === null ? null : substr(hash('sha256', $copy), 0, 32);

        if ($hash !== null && ! $this->isShown(self::kindOf($owner), $hash) && ! $this->keep(PictureStore::name(self::kindOf($owner), $hash), $copy)) {
            return false;
        }

        // A picture that cannot be read leaves the letter, and is not asked for again while RSI names this address.
        $this->point($owner, $hash, $address);

        return true;
    }

    /**
     * What the scheduled task does every minute (pictures:catch-up): first everything that needs no request, then a
     * few of the copies that wait, among them all the pictures from before the site made copies.
     *
     * @return array{forgotten: int, followed: int, waiting: int}
     */
    public function catchUp(): array
    {
        $forgotten = 0;
        $followed = 0;

        foreach ($this->withoutPicture() as $owner) {
            $owner->update([self::addressOf($owner) => null]);
            $this->follow($owner);
            $forgotten++;
        }

        if ($this->canCopy()) {
            foreach ($this->waiting() as $owner) {
                if (! $this->follow($owner)) {
                    break;
                }

                $followed++;
            }
        }

        return ['forgotten' => $forgotten, 'followed' => $followed, 'waiting' => $this->behind(Player::query())->count() + $this->behind(Organization::query())->count()];
    }

    /**
     * Whether the scheduled task would find anything to do. Asked every minute, and the answer is nearly always no:
     * also during a break, and while the only addresses that wait are ones that failed not long ago or that are on
     * a host that is not asked. A process that starts every minute to ask nothing is work for nothing.
     *
     * While the endpoint of the bucket is misspelled there is nothing to do either, and the log says so once a
     * day from here: the command says it too, but nobody runs that by hand to read it.
     */
    public function hasWork(): bool
    {
        if (! $this->store->isSetUp()) {
            if ($this->store->isMisspelled() && Cache::add(self::MISSPELLING_REPORTED, true, 86400)) {
                report(PictureStore::MISSPELLED);
            }

            return false;
        }

        return $this->left(Player::query())->exists()
            || $this->left(Organization::query())->exists()
            || ($this->canCopy() && $this->pace->pausedFor(Pace::PICTURES) === 0 && $this->waiting()->isNotEmpty());
    }

    /**
     * A copy is no longer shown by the row that had it. The file is deleted in the background, where a bucket
     * that does not answer is asked again, and only if no other row shows the same picture.
     *
     * At once is for a pilot who was taken off the board. After a change of picture the file waits ($later): the
     * rankings and the lists of top pilots are kept for minutes and go on naming it, and a page would show a hole.
     */
    public function discard(string $kind, ?string $hash, bool $later = false): void
    {
        if ($hash !== null && $this->store->isSetUp()) {
            DiscardPicture::dispatch($kind, $hash)->delay($later ? max((array) config('killboard.leaderboards.cache_seconds')) + self::SPARE_SECONDS : null);
        }
    }

    /**
     * @throws ConnectionException|RequestException when the bucket could not be asked; worth another try later
     */
    public function deleteUnlessShown(string $kind, string $hash): void
    {
        if ($this->store->isSetUp() && ! $this->isShown($kind, $hash)) {
            $this->store->delete(PictureStore::name($kind, $hash));
        }
    }

    private function canCopy(): bool
    {
        return $this->store->isSetUp() && ! Cache::has(self::BUCKET_REFUSED);
    }

    /**
     * Whatever goes wrong counts as the bucket not taking the copy, also what is no answer of the bucket at all,
     * such as a request that cannot be made: RSI was asked for this picture already, and without the pause it
     * would be asked for the next one a minute later, in vain again.
     */
    private function keep(string $name, string $copy): bool
    {
        try {
            $this->store->put($name, $copy);
        } catch (Throwable $exception) {
            report($exception);
            Cache::put(self::BUCKET_REFUSED, true, self::REFUSED_SECONDS);

            return false;
        }

        return true;
    }

    /**
     * Points the row at its new copy, or at none, and lets go of the copy it had.
     *
     * A pilot can be taken off the board while the copy is being made. The row in hand was read before that, so the
     * database is asked once more as it writes: a removed pilot gets no picture back, and the copy that was just
     * made goes again. Clearing a row is always allowed.
     */
    private function point(Player|Organization $owner, ?string $hash, ?string $source): void
    {
        $before = $owner->picture_hash;
        $shown = ['picture_hash' => $hash, 'picture_source' => $source];

        $written = $owner->newQuery()->whereKey($owner->getKey())
            ->when($owner instanceof Player && $source !== null, fn (Builder $pilots) => $pilots->whereNull('removed_key'))
            ->update($shown);

        if ($written === 0) {
            $this->discard(self::kindOf($owner), $hash);

            return;
        }

        $owner->forceFill($shown)->syncOriginal();

        if ($before === $hash) {
            return;
        }

        // A row of a removed pilot that still held something is cleared here too, and that file goes at once.
        $this->discard(self::kindOf($owner), $before, later: ! ($owner instanceof Player && $owner->removed_key !== null));

        // The first page of the board shows it at once, and so does a pilot's own page. An emblem is also on the
        // pages of all its members: their lists are kept for a few seconds only and follow by themselves.
        $this->board->refresh(pilots: $owner instanceof Player ? [$owner->id] : []);
    }

    private function isShown(string $kind, string $hash): bool
    {
        return ($kind === self::PILOTS ? Player::query() : Organization::query())->where('picture_hash', $hash)->exists();
    }

    /**
     * Rows that still hold something of a picture they no longer have: pilots whose profile shows none any more or
     * who were taken off the board, and organizations that no pilot on the board belongs to.
     *
     * @return Collection<int, Player|Organization>
     */
    private function withoutPicture(): Collection
    {
        return collect([
            ...$this->left(Player::query())->limit(self::FORGOTTEN_AT_ONCE)->get(),
            ...$this->left(Organization::query())->limit(self::FORGOTTEN_AT_ONCE)->get(),
        ]);
    }

    /**
     * @template T of Player|Organization
     *
     * @param  Builder<T>  $owners
     * @return Builder<T>
     */
    private function left(Builder $owners): Builder
    {
        return $owners->getModel() instanceof Player
            ? $owners->whereNull('avatar')->whereNotNull('picture_source')
            : $owners->whereDoesntHave('players')->where(fn (Builder $query) => $query->whereNotNull('icon')->orWhereNotNull('picture_source'));
    }

    /**
     * A few of the rows whose copy is behind the address RSI names, in no order: an address that RSI keeps
     * failing on then holds nobody else up. One that failed not long ago is not among them, nor one on a host that
     * is not asked, and when more such rows wait than are looked at here, the next minute looks at others.
     *
     * @return Collection<int, Player|Organization>
     */
    private function waiting(): Collection
    {
        $few = (int) config('killboard.pictures.catch_up_per_minute');
        $lookedAt = max($few, self::LOOKED_AT);

        $owners = collect([
            ...$this->behind(Player::query())->inRandomOrder()->limit($lookedAt)->get(),
            ...$this->behind(Organization::query())->inRandomOrder()->limit($lookedAt)->get(),
        ]);
        $leftAlone = $this->rsi->leftAlone($owners->map(fn (Player|Organization $owner): string => $owner->getAttribute(self::addressOf($owner)))->all());

        return $owners
            ->reject(fn (Player|Organization $owner): bool => in_array($owner->getAttribute(self::addressOf($owner)), $leftAlone, true))
            ->shuffle()->take($few);
    }

    /**
     * @template T of Player|Organization
     *
     * @param  Builder<T>  $owners
     * @return Builder<T>
     */
    private function behind(Builder $owners): Builder
    {
        $address = self::addressOf($owners->getModel());

        return $owners->whereNotNull($address)
            ->where(fn (Builder $query) => $query->whereNull('picture_source')->orWhereColumn($address, '!=', 'picture_source'))
            ->when($owners->getModel() instanceof Organization, fn (Builder $query) => $query->whereHas('players'));
    }

    private static function kindOf(Player|Organization $owner): string
    {
        return $owner instanceof Player ? self::PILOTS : self::ORGANIZATIONS;
    }

    /**
     * The column with the address RSI names.
     */
    private static function addressOf(Player|Organization $owner): string
    {
        return $owner instanceof Player ? 'avatar' : 'icon';
    }
}
