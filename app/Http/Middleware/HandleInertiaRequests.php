<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * Props every page receives. Only the fields listed here ever reach the browser; never share a model.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => fn (): string => app()->getLocale(),
            'locales' => fn (): array => config('killboard.locales'),
            // Sent with the first page only; the browser keeps it for the pages after that.
            'messages' => Inertia::once(fn (): array => self::messages(app()->getLocale()))->as('messages.'.app()->getLocale()),
            'appUrl' => rtrim((string) config('app.url'), '/'),
            'auth' => fn (): ?array => self::viewer($request->user()),
            'links' => [
                'github' => config('killboard.github_url'),
                'contact' => config('killboard.contact'),
                'author' => config('killboard.author'),
            ],
            'flash' => [
                'status' => fn (): ?string => $request->session()->get('status'),
                'error' => fn (): ?string => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * What an error page needs when the request ended before this middleware ran: an unknown address, or a
     * database outage, which already stops the session of a visitor who brought one. So nothing here may touch the
     * session or the visitor.
     *
     * @return array<string, mixed>
     */
    public static function shareForErrorPage(): array
    {
        return [
            'locale' => app()->getLocale(),
            'locales' => config('killboard.locales'),
            'messages' => self::messages(app()->getLocale()),
            'appUrl' => rtrim((string) config('app.url'), '/'),
            'auth' => null,
            'links' => ['github' => config('killboard.github_url'), 'contact' => config('killboard.contact'), 'author' => config('killboard.author')],
            'flash' => ['status' => null, 'error' => null],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function messages(string $locale): array
    {
        return array_replace(trans('site', locale: 'en'), $locale === 'en' ? [] : (array) trans('site', locale: $locale));
    }

    /**
     * @return array{name: string, avatar: string|null, isAdmin?: true, ban?: array{until: string|null}}|null
     */
    private static function viewer(?User $user): ?array
    {
        return $user === null ? null : [
            'name' => $user->name,
            'avatar' => $user->avatar,
            ...($user->admin_role !== null ? ['isAdmin' => true] : []),
            ...($user->isBanned() ? ['ban' => ['until' => $user->banned_until?->toJSON()]] : []),
        ];
    }
}
