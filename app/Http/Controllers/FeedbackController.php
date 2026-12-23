<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\FeedbackRequest;
use App\Jobs\RelayToOwner;
use App\Models\Feedback;
use App\Services\Audit\AuditLog;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\OwnerRelay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where anybody tells the owner of the site what does not work, or what they would like. Writing takes an account, so
 * that somebody can answer, and a ban counts here too. Reading the page takes none.
 */
class FeedbackController extends Controller
{
    private const string SENT = 'feedback_sent';

    private const int A_DAY = 20;

    public function show(Request $request): Response
    {
        return Inertia::render('Feedback', [
            'page' => self::pageBefore($request),
            'signInWorks' => ChannelPicker::isSetUp(),
            'maxLength' => FeedbackRequest::MAX_LENGTH,
            'sent' => $request->session()->get(self::SENT) === true,
        ]);
    }

    /**
     * Signs somebody in and brings them back to the form, with one press of a button.
     */
    public function signIn(Request $request): RedirectResponse
    {
        $form = self::form($request->query('page'));

        if ($request->user() !== null) {
            return redirect($form);
        }

        $request->session()->put('url.intended', $form);

        return to_route('sign-in.discord');
    }

    public function store(FeedbackRequest $request, AuditLog $log, OwnerRelay $relay): RedirectResponse
    {
        $user = $request->user();

        if (! RateLimiter::attempt("feedback-day:{$user->limitKey()}", self::A_DAY, fn (): bool => true, 86400)) {
            return back()->with('error', 'feedback.too_many');
        }

        $feedback = Feedback::query()->create([
            ...$request->safe(['kind', 'text', 'page']),
            'user_id' => $user->id,
            'browser' => Str::limit((string) $request->userAgent(), 250, '') ?: null,
            'app_version' => $user->killReports()->latest('id')->first()?->payload['app_version'] ?? null,
        ]);
        $log->record(AuditAction::FeedbackSent, $user->id, ['feedback' => $feedback->id]);

        // At once, when a channel is set up. Whatever goes wrong with it, the run every minute goes on (OwnerRelay).
        rescue(function () use ($relay): void {
            if ($relay->hasWork()) {
                RelayToOwner::dispatch();
            }
        });

        return to_route('feedback', array_filter(['page' => $feedback->page]))->with(self::SENT, true);
    }

    /**
     * The address of the form, which remembers the page somebody came from.
     */
    public static function form(mixed $page): string
    {
        return route('feedback', is_string($page) && FeedbackRequest::isPage($page) ? ['page' => $page] : []);
    }

    /**
     * The page somebody was on when they opened this one: named in the address after a sign-in, else by the browser.
     */
    private static function pageBefore(Request $request): ?string
    {
        $named = $request->query('page');

        if (is_string($named) && FeedbackRequest::isPage($named)) {
            return $named;
        }

        $before = (string) $request->headers->get('referer');
        $home = $request->getSchemeAndHttpHost();
        $path = str_starts_with($before, "{$home}/") ? substr($before, strlen($home)) : null;

        return FeedbackRequest::isPage($path) && ! Str::startsWith($path, ['/feedback', '/sign-in']) ? $path : null;
    }
}
