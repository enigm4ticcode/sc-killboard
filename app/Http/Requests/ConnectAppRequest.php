<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConnectAppRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:16']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['code.*' => __('site.connect.missing_text')];
    }
}
