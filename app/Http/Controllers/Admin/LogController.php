<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Services\Audit\AuditText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The log, the newest first.
 */
class LogController extends AdminController
{
    private const int PER_PAGE = 50;

    public function __invoke(Request $request): Response
    {
        $before = $request->integer('before');
        $found = AuditEntry::query()
            ->when($before > 0, fn (Builder $entries) => $entries->where('id', '<', $before))
            ->latest('id')->limit(self::PER_PAGE + 1)->get();

        return $this->page('Log', [
            'entries' => AuditText::lines($found->take(self::PER_PAGE)),
            'older' => $found->count() > self::PER_PAGE ? route('admin.log', ['before' => $found[self::PER_PAGE - 1]->id], absolute: false) : null,
        ]);
    }
}
