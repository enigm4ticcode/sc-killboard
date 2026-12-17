<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConnectAppRequest;
use App\Models\AppLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page the Windows app opens: "Connect this PC to your account?"
 */
class ConnectAppController extends Controller
{
    /** The app takes its token within seconds and the link is gone then; the session remembers the success. */
    private const CONNECTED = 'connected_app';

    public function show(Request $request): Response
    {
        $code = self::normalize($request->query('code'));

        if ($code === null) {
            return $this->page('missing');
        }

        $connected = $request->session()->get(self::CONNECTED);

        if ($connected !== null && $connected['code'] === $code) {
            return $this->page('connected', $code, $connected['device_name']);
        }

        $link = $this->link($request, $code);

        if ($link === null) {
            return $this->page('expired', $code);
        }

        return $this->page($link->approved_at === null ? 'ask' : 'connected', $code, $link->device_name);
    }

    public function store(ConnectAppRequest $request): RedirectResponse
    {
        $code = self::normalize($request->validated('code'));
        $link = $code === null ? null : $this->link($request, $code);

        if ($link !== null && $this->approve($link, $request->user()->id)) {
            $request->session()->put(self::CONNECTED, ['code' => $code, 'device_name' => $link->device_name]);
        }

        return to_route('connect', ['code' => $code]);
    }

    /**
     * A link this person can still use: not expired, and not approved by somebody else.
     */
    private function link(Request $request, string $code): ?AppLink
    {
        return AppLink::query()
            ->where('user_code', $code)
            ->where('expires_at', '>', now())
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $request->user()->id))
            ->first();
    }

    /**
     * The condition is part of the update, so of two people approving at the same moment only one succeeds.
     */
    private function approve(AppLink $link, int $userId): bool
    {
        return $link->approved_at !== null || AppLink::query()
            ->whereKey($link->id)
            ->whereNull('user_id')
            ->update(['user_id' => $userId, 'approved_at' => now()]) === 1;
    }

    /**
     * "krt 4827" and "KRT4827" are the code KRT-4827.
     */
    private static function normalize(mixed $code): ?string
    {
        $characters = is_string($code) ? preg_replace('/[^A-Z0-9]/', '', Str::upper($code)) : '';

        return $characters === '' ? null : Str::limit(substr($characters, 0, 3).'-'.substr($characters, 3), 16, '');
    }

    private function page(string $state, ?string $code = null, ?string $deviceName = null): Response
    {
        return Inertia::render('ConnectApp', ['state' => $state, 'code' => $code, 'deviceName' => $deviceName]);
    }
}
