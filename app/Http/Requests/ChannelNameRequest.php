<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What a player calls one of their channels in Discord. An empty name takes it back, unless others were invited: they
 * know the channel by nothing else.
 */
class ChannelNameRequest extends FormRequest
{
    public const int MAX_LENGTH = 40;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['name' => [
            Rule::requiredIf(fn (): bool => $this->user()->discordChannels()->whereKey((int) $this->route('channel'))->whereNotNull('invitation')->exists()),
            'nullable', 'string', 'max:'.self::MAX_LENGTH,
        ]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.required' => __('site.discord.name_needed'), 'name.*' => __('site.discord.name_too_long')];
    }

    /**
     * Others can read the name, so it is one line, without signs that turn the direction of the text around it.
     */
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => Str::squish((string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $name)) ?: null]);
        }
    }
}
