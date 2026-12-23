<?php

namespace App\Models;

use App\Enums\FeedbackKind;
use Database\Factories\FeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What somebody told the owner of the site: something that does not work, or an idea. Stored first and posted in
 * Discord afterwards, so nothing is lost while Discord is away or no channel is set up. "posted_at" is empty until then.
 */
#[Table('feedback')]
#[Fillable(['user_id', 'kind', 'text', 'page', 'browser', 'app_version', 'locale', 'thread_id', 'posted_at'])]
class Feedback extends Model
{
    /** @use HasFactory<FeedbackFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['kind' => FeedbackKind::class, 'posted_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
