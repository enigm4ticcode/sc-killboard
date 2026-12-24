<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminRole;
use App\Enums\AgreedIn;
use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\ChannelPurpose;
use App\Enums\HoldDelay;
use App\Enums\KillStanding;
use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Models\AuditEntry;
use App\Models\Kill;
use App\Models\Player;
use App\Models\TermsAgreement;
use App\Models\User;
use App\Services\Audit\AuditText;
use App\Services\Board;
use App\Services\Discord\Channels;
use App\Services\Kills\Moderation;
use App\Services\Kills\ReportingAccount;
use App\Services\Kills\SuspiciousAccounts;
use App\Services\Terms;
use App\Support\AdminText;
use App\Support\Present;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Accounts: which ones have the most suspicious kills, what is known about one, and what an admin does about it.
 */
class AccountController extends AdminController
{
    use ReadsQueryText;

    private const int LISTED = 20;

    private const int PER_PAGE = 50;

    /** The lists to choose from, beside everybody. */
    private const array LISTS = ['suspicious', 'banned', 'admins'];

    /** One more for full admins. */
    private const string PROTECTED = 'protected';

    public function index(Request $request, SuspiciousAccounts $suspicious, Channels $channels): Response
    {
        $isFull = $request->user()->admin_role === AdminRole::Full;
        $list = in_array($request->query('show'), [...self::LISTS, ...($isFull ? [self::PROTECTED] : [])], true) ? $request->query('show') : 'all';
        $search = $list === 'suspicious' ? null : $this->text($request, 'q');
        $found = $list === 'suspicious' ? collect() : $this->accounts($search, $list, $request->integer('before'));

        return $this->page('Accounts', [
            'show' => $list,
            'search' => $search,
            'accounts' => $found->take(self::PER_PAGE)->map(fn (User $user): array => self::listed($user, $isFull))->values(),
            'older' => $found->count() > self::PER_PAGE
                ? route('admin', ['show' => $list === 'all' ? null : $list, 'q' => $search, 'before' => $found[self::PER_PAGE - 1]->id], absolute: false)
                : null,
            'suspicious' => $list === 'suspicious' ? array_map(self::suspicious(...), $suspicious->most(self::PER_PAGE)) : [],
            'missingChannels' => $isFull ? self::missing($channels) : [],
        ]);
    }

    /**
     * What has no channel in Discord that works.
     *
     * @return list<string>
     */
    private static function missing(Channels $channels): array
    {
        return collect([ChannelPurpose::Feedback, ChannelPurpose::Log])
            ->reject(function (ChannelPurpose $purpose) use ($channels): bool {
                $channel = $channels->ofSite($purpose);

                return $channel !== null && $channel->failure === null;
            })
            ->map(fn (ChannelPurpose $purpose): string => $purpose->value)
            ->values()->all();
    }

    public function show(Request $request, string $account, SuspiciousAccounts $suspicious): Response
    {
        [$known, $user] = $this->find($account);
        $kills = $suspicious->killsOf($known);
        $isFull = $request->user()->admin_role === AdminRole::Full;

        return $this->page('Account', [
            'account' => [
                'key' => $known->key(),
                'number' => $user?->id,
                'name' => $user === null ? null : self::name($user),
                'avatar' => $user?->avatar,
                'discordUrl' => $user === null ? null : "https://discord.com/users/{$user->discord_id}",
                'since' => $user?->created_at->toJSON(),
                'ban' => $user === null ? null : self::presentBan($user),
                'isClosed' => $user?->closed_at !== null,
                'role' => $user?->admin_role?->value,
            ],
            'pilots' => $user === null ? [] : $user->players()->orderBy('name_key')->get()->map(self::pilot(...)),
            'apps' => $user === null ? [] : $user->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'connectedAt' => $token->created_at->toJSON(),
                'lastUsedAt' => $token->last_used_at?->toJSON(),
            ]),
            'agreements' => $user === null ? [] : $user->termsAgreements()->whereNull('account_deleted_at')->latest('id')->get()->map(fn (TermsAgreement $agreement): array => [
                'id' => $agreement->id,
                'version' => $agreement->version,
                'app' => $agreement->given_in === AgreedIn::App ? (string) $agreement->app_version : null,
                'at' => $agreement->agreed_at->toJSON(),
            ]),
            'hasAgreed' => $user !== null && Terms::areAgreedBy($user),
            'reports' => $known->reports()->count(),
            // Kills that nobody else has told the site about: they go with this account's reports.
            'alone' => $known->reports()->whereHas('kill', fn (Builder $kill) => $kill->where('reports_count', 1))->count(),
            'lengths' => array_column(BanLength::cases(), 'value'),
            'protection' => $user === null || ! $isFull ? null : self::presentProtection($user),
            'delays' => array_column(HoldDelay::cases(), 'value'),
            'protectionLengths' => array_values(array_diff(array_column(BanLength::cases(), 'value'), [BanLength::Forever->value])),
            // The game names whose ship was destroyed by this number only, so these pilots' losses are not known as theirs.
            'withoutNumber' => $user === null ? [] : $user->players()->orderBy('name_key')
                ->whereDoesntHave('gameIds', fn (Builder $numbers) => $numbers->where('environment', Kill::LIVE))->pluck('name'),
            'suspiciousCount' => (clone $kills)->count(),
            'suspicious' => self::kills($kills),
            'newest' => self::kills(Kill::query()
                ->whereIn('id', $known->reports()->select('kill_id'))
                ->orderByDesc('destroyed_at')->orderByDesc('id')),
            'log' => $user === null ? [] : AuditText::lines(AuditEntry::query()->where('account_id', $user->id)
                ->when(! $isFull, fn (Builder $entries) => $entries->whereNotIn('action', [AuditAction::AccountProtected, AuditAction::AccountUnprotected]))
                ->latest('id')->limit(self::LISTED)->get()),
        ]);
    }

    /**
     * Bans an account for as long as "length" says, or changes that for one that is banned. With "remove" it takes back
     * everything the account has reported as well.
     */
    public function ban(Request $request, string $account, Moderation $moderation): RedirectResponse
    {
        [$known, $user] = $this->find($account);
        abort_if($user === null, 404);

        // It cannot be undone, so it is not for a sub-admin.
        abort_if($request->boolean('remove') && $request->user()->admin_role !== AdminRole::Full, 404);

        $length = is_string($request->input('length')) ? $request->enum('length', BanLength::class) : null;

        if ($length === null) {
            return back()->with('problem', AdminText::say('problem.no_length'));
        }

        if ($user->admin_role !== null) {
            return back()->with('problem', AdminText::say('problem.is_admin', ['name' => $user->name]));
        }

        $moderation->ban($user, $length);

        if ($request->boolean('remove')) {
            return back()->with('notice', AdminText::say('notice.banned', ['name' => $user->name])
                .' '.self::said($moderation->removeReportsSoon($known, $request->user()->id)));
        }

        // Until when, and what the ban does, stands right below.
        return back()->with('notice', AdminText::say('notice.banned', ['name' => $user->name]).' '.AdminText::say('notice.pages_follow'));
    }

    public function unban(string $account, Moderation $moderation): RedirectResponse
    {
        [, $user] = $this->find($account);
        abort_if($user === null, 404);

        if ($user->isBanned()) {
            $moderation->unban($user);
        }

        return back()->with('notice', AdminText::say('notice.unbanned', ['name' => $user->name]).' '.AdminText::say('notice.pages_follow'));
    }

    /**
     * Takes back everything an account has reported.
     */
    public function removeReports(Request $request, string $account, Moderation $moderation): RedirectResponse
    {
        [$known] = $this->find($account);
        $notice = self::said($moderation->removeReportsSoon($known, $request->user()->id));

        return self::backTo($known)->with('notice', $notice);
    }

    /**
     * Takes the suspicious kills of an account off the board, and leaves its other kills alone.
     */
    public function removeSuspicious(Request $request, string $account, SuspiciousAccounts $suspicious, Moderation $moderation): RedirectResponse
    {
        [$known] = $this->find($account);
        $removed = $moderation->removeKillsSoon($suspicious->killsOf($known)->pluck('kills.id'), $request->user()->id, $known->userId);

        return self::backTo($known)->with('notice', self::killsGone($removed['kills']).self::rest($removed['left']));
    }

    /**
     * Back to the page of the account, or to the list when nothing is left of one that was deleted.
     */
    private static function backTo(ReportingAccount $account): RedirectResponse
    {
        return $account->exists() ? back() : to_route('admin');
    }

    /**
     * An account by its number, also one that has no user any more: its reports are still there.
     *
     * @return array{ReportingAccount, User|null}
     */
    private function find(string $account): array
    {
        $known = ReportingAccount::fromKey($account);
        abort_if($known === null, 404);

        $user = $known->userId === null ? null : User::query()->find($known->userId);
        abort_if($user === null && $known->reports()->doesntExist(), 404);

        return [$known, $user];
    }

    /**
     * Everybody, the newest first, or those somebody looks for by number, by name in Discord or by pilot. One more than
     * fits on a page, to tell whether there are more.
     *
     * @return Collection<int, User>
     */
    private function accounts(?string $search, string $list, int $before): Collection
    {
        return User::query()->with(['players', 'protection'])
            ->when($list === self::PROTECTED, fn (Builder $users) => $users->whereHas('protection', fn (Builder $protections) => $protections->current()))
            ->when($list === 'banned', fn (Builder $users) => $users->banned())
            ->when($list === 'admins', fn (Builder $users) => $users->whereNotNull('admin_role'))
            ->when($before > 0, fn (Builder $users) => $users->where('id', '<', $before))
            ->when($search !== null, function (Builder $users) use ($search): void {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower((string) $search)).'%';

                $users->where(fn (Builder $users) => $users
                    ->when(preg_match('/^\d{1,18}$/D', (string) $search) === 1, fn (Builder $users) => $users->orWhere('id', (int) $search))
                    ->orWhereRaw("lower(name) like ? escape '!'", [$like])
                    ->orWhereHas('players', fn (Builder $players) => $players->whereRaw("name_key like ? escape '!'", [$like])));
            })
            ->latest('id')->limit(self::PER_PAGE + 1)->get()->toBase();
    }

    /**
     * @return array<string, mixed>
     */
    private static function listed(User $user, bool $isFull): array
    {
        return [
            'key' => (string) $user->id,
            'number' => $user->id,
            'name' => self::name($user),
            'avatar' => $user->avatar,
            'ban' => self::presentBan($user),
            'protection' => $isFull ? self::presentProtection($user) : null,
            'role' => $user->admin_role?->value,
            'pilots' => $user->players->sortBy('name_key')->map(self::pilot(...))->values(),
            'since' => $user->created_at->toJSON(),
        ];
    }

    /**
     * Why kills are suspicious is told here in words from the server, and nowhere in what every browser can load.
     *
     * @param  array<string, mixed>  $row  of SuspiciousAccounts::most()
     * @return array<string, mixed>
     */
    private static function suspicious(array $row): array
    {
        $victim = $row['against']['pilot'] ?? AdminText::say('why.number', ['number' => (string) $row['against']['number']]);

        if ($row['against']['account'] !== null) {
            $victim = AdminText::say('why.account', ['victim' => $victim, 'account' => $row['against']['account']]);
        }

        return [
            'key' => (string) ($row['account'] ?? $row['former']),
            'number' => $row['account'],
            'name' => $row['name'],
            'isBanned' => $row['isBanned'],
            'pilots' => implode(', ', $row['pilots']),
            'suspicious' => $row['suspicious'],
            'kills' => $row['kills'],
            'why' => array_values(array_filter([
                $row['tooMany'] > 0 ? self::counted(KillStanding::TooMany, $row['tooMany']) : null,
                $row['sameVictim'] > 0 ? self::counted(KillStanding::SameVictim, $row['sameVictim']) : null,
                AdminText::say('why.against', ['victim' => $victim, 'count' => $row['against']['kills']]),
            ])),
        ];
    }

    /**
     * @param  Builder<Kill>  $kills
     * @return Collection<int, array{kill: array<string, mixed>, why: string|null}>
     */
    private static function kills(Builder $kills): Collection
    {
        return $kills->with(Board::KILL_RELATIONS)->limit(self::LISTED)->get()->toBase()->map(fn (Kill $kill): array => [
            'kill' => Present::kill($kill),
            'why' => self::why($kill),
        ]);
    }

    /**
     * Why a kill counts less than others, or not at all.
     */
    public static function why(Kill $kill): ?string
    {
        return match (true) {
            $kill->standing === KillStanding::AtControls => AdminText::say('why.off_board'),
            $kill->isSuspicious() => self::reason($kill->standing->isConfirmed() ? $kill->standing : $kill->suspicion),
            default => null,
        };
    }

    private static function reason(?KillStanding $standing): ?string
    {
        return match ($standing) {
            KillStanding::TooMany => AdminText::say('why.too_many'),
            KillStanding::SameVictim => AdminText::say('why.same_victim'),
            default => null,
        };
    }

    private static function counted(KillStanding $standing, int $count): string
    {
        return AdminText::say('why.count', ['why' => (string) self::reason($standing), 'count' => $count]);
    }

    /**
     * The name of an account that its owner has deleted is gone (AccountRemoval).
     */
    public static function name(User $user): string
    {
        return $user->closed_at === null ? $user->name : AdminText::say('deleted_account');
    }

    /**
     * @return array{since: string, until: string|null}|null
     */
    private static function presentBan(User $user): ?array
    {
        return $user->isBanned() ? ['since' => $user->banned_at->toJSON(), 'until' => $user->banned_until?->toJSON()] : null;
    }

    /**
     * @return array{until: string, delay: string}|null
     */
    private static function presentProtection(User $user): ?array
    {
        return $user->protection?->isCurrent() ? ['until' => $user->protection->ends_at->toJSON(), 'delay' => $user->protection->delay->value] : null;
    }

    /**
     * @return array{name: string, url: string, verified: bool}
     */
    private static function pilot(Player $player): array
    {
        return ['name' => $player->name, 'url' => route('players.show', $player->name, absolute: false), 'verified' => $player->verified_at !== null];
    }

    /**
     * @param  array{reports: int, kills: int, left: int}  $removed
     */
    private static function said(array $removed): string
    {
        return AdminText::count('notice.reports_removed', $removed['reports']).' '.self::killsGone($removed['kills']).self::rest($removed['left']);
    }

    private static function killsGone(int $kills): string
    {
        return AdminText::count('did.kills.removed', $kills);
    }

    /**
     * What goes on in the background (Moderation::AT_ONCE).
     */
    private static function rest(int $left): string
    {
        return $left === 0 ? '' : ' '.AdminText::count('notice.reports_left', $left);
    }
}
