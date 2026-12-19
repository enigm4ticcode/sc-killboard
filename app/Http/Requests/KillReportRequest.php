<?php

namespace App\Http\Requests;

use App\Models\Player;
use App\Services\Kills\AppVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The body of POST /api/app/v1/kills. Its exact form is the agreement with the Windows app.
 */
class KillReportRequest extends FormRequest
{
    /** The game's entity numbers, always as text: they are too long for a JSON number. */
    private const GAME_ID = 'regex:/^(0|[1-9][0-9]{0,23})$/';

    private const TIME = 'date_format:Y-m-d\TH:i:s.v\Z';

    /** A kill with eight levels of places has about 45. */
    private const VALUES_IN_A_KILL = 60;

    private const CLASS_NAME = 'regex:/^[A-Za-z0-9_-]{1,96}$/';

    /** Text the game shows; control characters would be refused by the database. */
    private const PLAIN_TEXT = 'regex:/^[^\p{Cc}]+$/u';

    /**
     * An outdated app may send something this version cannot read, so its version is checked first.
     */
    protected function prepareForValidation(): void
    {
        $version = $this->input('app_version');

        if (is_string($version) && preg_match(AppVersion::PATTERN, $version) === 1 && AppVersion::isOutdated($version)) {
            throw new HttpResponseException(response()->json([
                'error' => 'update_required',
                'message' => 'This version of the app is too old. Update it to keep reporting kills.',
                'latest' => AppVersion::latest(),
            ], 426));
        }

        $this->refuseFlood();
    }

    /**
     * The rules are written out for every kill before any of them is looked at, so far too many or far too big ones
     * have to be turned away first.
     */
    private function refuseFlood(): void
    {
        $kills = $this->input('kills');
        $most = (int) config('killboard.ingest.max_reports');

        if (is_array($kills) && (count($kills) > $most || count($kills, COUNT_RECURSIVE) > $most * self::VALUES_IN_A_KILL)) {
            throw ValidationException::withMessages(['kills' => "One report can hold at most {$most} kills."]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $name = ['required', 'string', 'regex:'.Player::NAME_PATTERN, 'not_regex:'.Player::REMOVED_NAME_PATTERN];

        return [
            'app_version' => ['required', 'string', 'max:32', 'regex:'.AppVersion::PATTERN],
            'sent_at' => ['nullable', 'string', self::TIME],
            'environment' => ['required', 'string', Rule::in(config('killboard.environments'))],
            'game_version' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._+-]{1,32}$/'],
            'pilot' => ['required', 'array'],
            'pilot.name' => $name,
            'pilot.game_id' => ['required', 'string', self::GAME_ID, 'not_in:0'],

            'kills' => ['required', 'list', 'max:'.config('killboard.ingest.max_reports')],
            'kills.*' => ['required', 'array'],
            'kills.*.key' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/', 'distinct:strict'],
            'kills.*.destroyed_at' => ['required', 'string', self::TIME],
            'kills.*.vehicle_id' => ['required', 'string', self::GAME_ID, 'not_in:0'],
            'kills.*.vehicle_class' => ['required', 'string', self::CLASS_NAME],
            'kills.*.owner_id' => ['required', 'string', self::GAME_ID],
            'kills.*.killer' => ['required', 'array'],
            'kills.*.killer.name' => $name,
            'kills.*.killer.game_id' => ['required', 'string', self::GAME_ID],
            'kills.*.reason' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,32}$/'],
            'kills.*.pilot_ship_class' => ['nullable', 'string', self::CLASS_NAME],
            'kills.*.at_controls' => ['nullable', 'boolean'],

            'kills.*.place' => ['nullable', 'array'],
            'kills.*.place.source' => ['required_with:kills.*.place', 'string', 'in:log,telemetry'],
            'kills.*.place.body' => ['nullable', 'string', 'max:96', self::PLAIN_TEXT],
            'kills.*.place.station' => ['nullable', 'string', 'max:96', self::PLAIN_TEXT],
            'kills.*.place.station_name' => ['nullable', 'string', 'max:80', self::PLAIN_TEXT],
            'kills.*.place.at_station' => ['nullable', 'boolean'],
            'kills.*.place.hierarchy' => ['nullable', 'list', 'max:8'],
            'kills.*.place.hierarchy.*' => ['array'],
            'kills.*.place.hierarchy.*.id' => ['nullable', 'string', 'max:96', self::PLAIN_TEXT],
            'kills.*.place.hierarchy.*.name' => ['nullable', 'string', 'max:96', self::PLAIN_TEXT],
            'kills.*.place.jurisdiction' => ['nullable', 'string', 'max:96', self::PLAIN_TEXT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'app_version.*' => 'The version of the app is missing or unreadable.',
            'environment.*' => 'This kind of game server is not known to the killboard.',
            'pilot.*' => 'The name or number of the pilot is missing or unreadable.',
            'kills.required' => 'The report holds no kills.',
            'kills.max' => 'One report can hold at most :max kills.',
            'kills.*.key.distinct' => 'The same kill is in this report twice.',
            'kills.*.destroyed_at.date_format' => 'The time of a kill must look like 2026-01-31T09:08:07.065Z.',
            'regex' => 'The field :attribute is unreadable.',
            'not_regex' => 'The field :attribute holds a name nobody can have.',
        ];
    }
}
