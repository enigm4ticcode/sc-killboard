<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AppLinkTokenRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['device_code' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['device_code.*' => 'The device code is missing or unreadable.'];
    }
}
