<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Services\AccountRemoval;
use App\Services\Audit\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AccountController extends Controller
{
    /**
     * Deletes the account that a PC is connected to, just as its owner can on the account page. The app asks for this
     * when Windows says that the person is under 13. Why it asks is not recorded: the log says the same as after a
     * deletion on the page.
     */
    public function destroy(Request $request, AccountRemoval $removal, AuditLog $log): Response
    {
        $user = $request->user();

        $removal->remove($user);
        $log->record(AuditAction::AccountDeleted, $user->id, actorId: $user->id);

        return response()->noContent();
    }
}
