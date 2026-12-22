<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\KillReportRequest;
use App\Services\Kills\DailyLimit;
use App\Services\Kills\KillIngestor;
use App\Services\Kills\PilotNameTaken;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class KillReportController extends Controller
{
    public function __invoke(KillReportRequest $request, KillIngestor $ingestor, DailyLimit $limit): JsonResponse
    {
        if ($limit->isReached($request->user())) {
            // The app keeps the kills. Nothing here says that there is a limit, or which.
            throw new TooManyRequestsHttpException(3600, 'The app sends the rest later.');
        }

        try {
            return response()->json(['results' => $ingestor->ingest($request->user(), $request->validated())]);
        } catch (PilotNameTaken $exception) {
            return response()->json([
                'error' => 'name_taken',
                'message' => $exception->getMessage(),
                'verify_url' => route('verify', ['pilot' => $exception->pilot]),
            ], 409);
        }
    }
}
