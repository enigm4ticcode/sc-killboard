<?php

namespace App\Http\Requests;

use App\Services\Kills\AppVersion;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The app says that its owner has agreed to the terms of use, and to which ones.
 */
class AppAgreementRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'date_format:Y-m-d'],
            'app_version' => ['required', 'string', 'max:32', 'regex:'.AppVersion::PATTERN],
        ];
    }
}
