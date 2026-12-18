<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to connect a Windows app to an account. The app holds the secret device code and shows the
 * short user code; the signed-in person approves that code in the browser. "public_key" is the public half of the
 * key the app made for this PC: its requests are signed with the other half (VerifyAppSignature).
 */
#[Fillable(['device_code_hash', 'user_code', 'device_name', 'app_version', 'public_key', 'user_id', 'approved_at', 'expires_at'])]
#[Hidden(['device_code_hash'])]
class AppLink extends Model
{
    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
