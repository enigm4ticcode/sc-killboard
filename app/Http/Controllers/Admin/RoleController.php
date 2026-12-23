<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\AdminText;
use Illuminate\Http\RedirectResponse;

/**
 * Who helps an admin: sub-admins look people up, ban and unban them. Full admins are made with the command
 * accounts:admin only, and nothing here touches them.
 */
class RoleController extends AdminController
{
    public function store(string $account, AuditLog $log): RedirectResponse
    {
        $user = self::find($account);

        if ($user->isBanned()) {
            return back()->with('problem', AdminText::say('problem.is_banned', ['name' => $user->name]));
        }

        if ($user->admin_role === null) {
            $user->forceFill(['admin_role' => AdminRole::Sub])->save();
            $log->record(AuditAction::AdminAdded, $user->id, ['role' => AdminRole::Sub->value]);
        }

        return back()->with('notice', AdminText::say('notice.sub_added', ['name' => $user->name]));
    }

    public function destroy(string $account, AuditLog $log): RedirectResponse
    {
        $user = self::find($account);

        if ($user->admin_role !== null) {
            $user->forceFill(['admin_role' => null])->save();
            $log->record(AuditAction::AdminRemoved, $user->id, ['role' => AdminRole::Sub->value]);
        }

        return back()->with('notice', AdminText::say('notice.sub_removed', ['name' => $user->name]));
    }

    private static function find(string $account): User
    {
        abort_unless(preg_match('/^[1-9]\d{0,17}$/D', $account) === 1, 404);
        $user = User::query()->findOrFail((int) $account);
        abort_if($user->admin_role === AdminRole::Full, 404);

        return $user;
    }
}
