<?php

namespace App\Http\Requests;

use App\Services\Kills\AppVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class AppLinkRequest extends FormRequest
{
    /**
     * A PC can have any name. Characters nobody can see are left out, so that the name on the page is the whole name.
     * An app too old to report kills is not connected either: it has to update first.
     */
    protected function prepareForValidation(): void
    {
        AppVersion::refuseOutdated($this->input('app_version'));

        $name = $this->input('device_name');

        if (is_string($name)) {
            $this->merge(['device_name' => Str::limit(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name)), 64, '')]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'device_name' => ['required', 'string', 'max:64'],
            'app_version' => ['required', 'string', 'max:32', 'regex:'.AppVersion::PATTERN],
            // 32 bytes in base64. The app has sent one since requests are signed (version 0.2.0).
            'public_key' => ['required', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_name.*' => 'The name of this PC is missing or unreadable.',
            'app_version.*' => 'The version of the app is missing or unreadable.',
            'public_key.*' => 'The key of this PC is missing or unreadable. Update the app and connect again.',
        ];
    }
}
