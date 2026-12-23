<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\KillReportRequest;
use App\Services\Kills\DailyLimit;
use App\Services\Kills\KillIngestor;
use App\Services\Kills\PilotNameTaken;
use App\Services\Kills\ReporterBanned;
use App\Services\Terms;
use App\Support\UtcTime;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class KillReportController extends Controller
{
    public function __invoke(KillReportRequest $request, KillIngestor $ingestor, DailyLimit $limit): JsonResponse
    {
        if (! Terms::areAgreedBy($request->user())) {
            // The app keeps the kills until its owner has agreed.
            return response()->json([
                'error' => 'terms_required',
                'message' => 'Agree to the terms of use first.',
                'terms' => ['version' => Terms::version()],
            ], 403);
        }

        if ($limit->isReached($request->user())) {
            // The app keeps the kills. Nothing here says that there is a limit, or which.
            throw new TooManyRequestsHttpException(3600, 'The app sends the rest later.');
        }

        try {
            return response()->json(['results' => $ingestor->ingest($request->user(), $request->validated())]);
        } catch (ReporterBanned $exception) {
            return $this->banned($request, $exception);
        } catch (PilotNameTaken $exception) {
            return response()->json([
                'error' => 'name_taken',
                'message' => $exception->getMessage(),
                'verify_url' => route('verify', ['pilot' => $exception->pilot]),
            ], 409);
        }
    }

    /**
     * An answer the app does not ask about again: these kills count neither now nor when the ban is over. Every version
     * of the app shows the message beside the kill, and newer ones read "ban".
     */
    private function banned(KillReportRequest $request, ReporterBanned $exception): JsonResponse
    {
        $isTheirs = $exception->ban->user_id === $request->user()->id;
        $until = $exception->ban->ends_at;
        $message = __('site.report.'.($isTheirs ? 'banned' : 'pilot_banned').($until === null ? '' : '_until'));

        if ($until !== null) {
            $message = strtr($message, ['{time}' => UtcTime::say($until)]);
        }

        return response()->json([
            'results' => array_map(fn (array $kill): array => [
                'key' => $kill['key'], 'status' => 'ignored', 'kill_url' => null, 'message' => $message,
            ], $request->validated('kills')),
            'ban' => [
                'until' => $until?->toJSON(),
                // The name when the ban is on the pilot only, and not on the account that reports.
                'pilot' => $isTheirs ? null : $request->validated('pilot')['name'],
                'url' => $isTheirs ? route('account') : route('legal').'#rights',
            ],
        ]);
    }
}
