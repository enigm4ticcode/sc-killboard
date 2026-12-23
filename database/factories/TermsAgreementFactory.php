<?php

namespace Database\Factories;

use App\Enums\AgreedIn;
use App\Models\TermsAgreement;
use App\Models\User;
use App\Services\Terms;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TermsAgreement>
 */
class TermsAgreementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_code' => fn (array $agreement): string => User::query()->findOrFail($agreement['user_id'])->limitKey(),
            'version' => Terms::version(),
            'given_in' => AgreedIn::Site,
            'locale' => 'en',
            'agreed_at' => now(),
        ];
    }
}
