<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\AppLinkRequest;
use App\Http\Requests\AppLinkTokenRequest;
use App\Models\AppLink;
use App\Services\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Connects a Windows app to an account without typing a password into the app: the app opens a page with a
 * short code, the signed-in person approves it there, and the app, which keeps asking, receives its token.
 */
class AppLinkController extends Controller
{
    /** Without vowels, so that no code spells a word, and without look-alikes. */
    private const LETTERS = 'BCDFGHJKLMNPQRSTVWXZ';

    private const DIGITS = '23456789';

    private const POLL_SECONDS = 3;

    public function store(AppLinkRequest $request): JsonResponse
    {
        AppLink::query()->where('expires_at', '<=', now())->delete();

        $deviceCode = bin2hex(random_bytes(32));
        $minutes = config('killboard.app.link_minutes');

        $link = retry(
            3,
            fn (): AppLink => DB::transaction(fn (): AppLink => AppLink::query()->create([
                'device_code_hash' => hash('sha256', $deviceCode),
                'user_code' => self::userCode(),
                'device_name' => $request->validated('device_name'),
                'app_version' => $request->validated('app_version'),
                'public_key' => $request->validated('public_key'),
                'expires_at' => now()->addMinutes($minutes),
            ])),
            when: fn (Throwable $exception): bool => $exception instanceof UniqueConstraintViolationException,
        );

        return response()->json([
            'device_code' => $deviceCode,
            'user_code' => $link->user_code,
            'connect_url' => route('connect', ['code' => $link->user_code]),
            'interval' => self::POLL_SECONDS,
            'expires_in' => $minutes * 60,
        ], 201);
    }

    public function token(AppLinkTokenRequest $request, AuditLog $log): JsonResponse
    {
        $hash = hash('sha256', $request->validated('device_code'));

        return DB::transaction(function () use ($hash, $log): JsonResponse {
            $link = AppLink::query()
                ->with('user')
                ->where('device_code_hash', $hash)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($link !== null && $link->approved_at === null) {
                return response()->json(['status' => 'waiting'], 202);
            }

            // Whoever deletes the row gets the token, so it is handed out once however many requests ask.
            if ($link === null || AppLink::query()->whereKey($link->id)->delete() !== 1) {
                return response()->json(['status' => 'expired'], 410);
            }

            $token = $link->user->createToken($link->device_name, ['report-kills']);
            // From now on this token is good only together with the signature of the PC that asked for it.
            $token->accessToken->forceFill(['public_key' => $link->public_key])->save();
            $log->record(AuditAction::AppConnected, $link->user->id);

            return response()->json([
                'status' => 'connected',
                'token' => $token->plainTextToken,
                'account' => ['name' => $link->user->name],
            ]);
        });
    }

    private static function userCode(): string
    {
        $pick = fn (string $from, int $count): string => implode('', array_map(
            fn (): string => $from[random_int(0, strlen($from) - 1)],
            range(1, $count),
        ));

        return $pick(self::LETTERS, 3).'-'.$pick(self::DIGITS, 4);
    }
}
