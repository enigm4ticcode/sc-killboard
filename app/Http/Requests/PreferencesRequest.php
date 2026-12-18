<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreferencesRequest extends FormRequest
{
    /**
     * The choice of language is the one form a visitor without a session can send, so no form token protects it
     * (bootstrap/app.php). In the token's place: the pages of this site send it through Inertia, which marks its
     * requests with a header of its own. A browser lets a page of another site add such a header only when this
     * site allows it, and for this address it does not. A plain form cannot add one at all.
     */
    public function authorize(): bool
    {
        return $this->inertia();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::in(array_keys(config('killboard.locales')))],
        ];
    }

    /**
     * The page the language was chosen on, as that page names it. Nothing else knows it for certain: a visitor
     * without a session has no page before, and a browser can be set not to say where it comes from. Only a path
     * of this site counts, so the answer sends nobody to another site.
     */
    public function pageChosenOn(): ?string
    {
        $path = $this->input('from');

        return is_string($path) && preg_match('~^/(?![/\\\\])[\x21-\x7E]{0,2000}$~D', $path) === 1 ? $path : null;
    }
}
