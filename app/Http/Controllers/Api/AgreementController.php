<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgreedIn;
use App\Http\Controllers\Controller;
use App\Http\Requests\AppAgreementRequest;
use App\Services\Terms;
use Illuminate\Http\JsonResponse;

/**
 * Whoever uses the app has agreed to the terms of use in it, before it read or sent anything. The app says so as soon as
 * it is connected to an account, and the site writes it down.
 */
class AgreementController extends Controller
{
    public function __invoke(AppAgreementRequest $request): JsonResponse
    {
        // Terms from before the ones that apply now say nothing about those. The app asks its owner again.
        if ($request->validated('version') >= Terms::version()) {
            Terms::agree($request->user(), AgreedIn::App, $request->validated('app_version'));
        }

        return response()->json(['terms' => ['version' => Terms::version(), 'agreed' => Terms::areAgreedBy($request->user())]]);
    }
}
