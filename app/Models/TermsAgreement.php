<?php

namespace App\Models;

use App\Enums\AgreedIn;
use Database\Factories\TermsAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who agreed to which terms of use, when and where (App\Services\Terms). It outlives the account: from then on only
 * "account_code" says whose it was, and only to somebody who knows the account number at Discord.
 */
#[Fillable(['user_id', 'account_code', 'version', 'given_in', 'app_version', 'locale', 'agreed_at', 'account_deleted_at'])]
class TermsAgreement extends Model
{
    /** So many years it stays after the account is deleted. The page "Legal and privacy" says so too. */
    public const int KEEP_YEARS = 3;

    /** @use HasFactory<TermsAgreementFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['given_in' => AgreedIn::class, 'agreed_at' => 'datetime', 'account_deleted_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
