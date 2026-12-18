<?php

namespace App\Http\Requests;

use App\Models\Player;
use Illuminate\Foundation\Http\FormRequest;

class VerifyPilotRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['pilot' => ['required', 'string', 'regex:'.Player::NAME_PATTERN, 'not_regex:'.Player::REMOVED_NAME_PATTERN]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['pilot.*' => __('site.flash.verify.not_found')];
    }
}
