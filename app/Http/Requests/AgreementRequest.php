<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "I agree", with the version of the terms that the page named.
 */
class AgreementRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['version' => ['required', 'string', 'date_format:Y-m-d']];
    }
}
