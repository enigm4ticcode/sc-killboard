<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ChannelPurpose;
use App\Models\Feedback;
use App\Services\Discord\Channels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * What people have sent, also while no channel in Discord is set up for it.
 */
class FeedbackController extends AdminController
{
    private const int PER_PAGE = 20;

    public function __invoke(Request $request, Channels $channels): Response
    {
        $before = $request->integer('before');
        $channel = $channels->ofSite(ChannelPurpose::Feedback);
        $found = Feedback::query()->with('user')
            ->when($before > 0, fn (Builder $feedback) => $feedback->where('id', '<', $before))
            ->latest('id')->limit(self::PER_PAGE + 1)->get();

        return $this->page('Feedback', [
            'feedback' => $found->take(self::PER_PAGE)->map(fn (Feedback $feedback): array => [
                'id' => $feedback->id,
                'kind' => $feedback->kind->value,
                'text' => $feedback->text,
                'at' => $feedback->created_at->toJSON(),
                'account' => $feedback->user_id,
                'name' => $feedback->user->name,
                'page' => $feedback->page,
                'browser' => $feedback->browser,
                'appVersion' => $feedback->app_version,
                'isPosted' => $feedback->posted_at !== null,
                'threadUrl' => $feedback->thread_id === null ? null : $channel?->url($feedback->thread_id),
            ])->values(),
            'hasChannel' => $channel !== null && $channel->failure === null,
            'older' => $found->count() > self::PER_PAGE ? route('admin.feedback', ['before' => $found[self::PER_PAGE - 1]->id], absolute: false) : null,
        ]);
    }
}
