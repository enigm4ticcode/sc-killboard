<?php

namespace App\Http\Requests;

use App\Enums\FeedbackKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FeedbackRequest extends FormRequest
{
    public const int MAX_LENGTH = 2000;

    /** A page of this site, without a second slash in front: that would be the address of another site. */
    private const string PATH = '~^/(?![/\\\\])[\x21-\x7E]{0,250}$~D';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(FeedbackKind::class)],
            'text' => ['required', 'string', 'min:5', 'max:'.self::MAX_LENGTH],
            'page' => ['nullable', 'string', 'regex:'.self::PATH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'text.max' => __('site.feedback.too_long'),
            'text.*' => __('site.feedback.too_short'),
            'kind.*' => __('site.feedback.too_short'),
        ];
    }

    public static function isPage(?string $path): bool
    {
        return $path !== null && preg_match(self::PATH, $path) === 1;
    }

    /**
     * An address that is none is no reason to refuse what somebody took the time to write.
     */
    protected function prepareForValidation(): void
    {
        $page = $this->input('page');

        $this->merge(['page' => is_string($page) && self::isPage($page) ? $page : null]);
    }
}
