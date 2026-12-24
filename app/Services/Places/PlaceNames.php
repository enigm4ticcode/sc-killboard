<?php

namespace App\Services\Places;

use App\Jobs\RenameKillPlaces;
use App\Models\PlaceSighting;
use App\Models\User;

/**
 * Turns what the app reports about a location into the names people use: "Daymar" in "Stanton". The place
 * is always the bare name; the page adds words such as "near".
 *
 * A code has one name for everybody, the first of these that exists:
 *
 * 1. A correction in config/places.php.
 * 2. What the list of known places says: by the code, or because it knows the name the code contains or the game
 *    showed to two accounts.
 * 3. What the pattern of the code tells: "RR_CRU_L2" is at "Crusader L2".
 * 4. A name the game showed to two accounts.
 * 5. The code in a readable form.
 *
 * One account alone is not believed: its game may run with a translation, or its owner may be joking. The exception
 * is a name the list knows in that star system, for a code that has nothing better than its readable form.
 *
 * @phpstan-import-type Known from PlaceCatalog
 */
class PlaceNames
{
    private const string REST_STOP = '/(?:^|_)RR_([A-Z]{3}|P\d)_(LEO|L\d)(?:_|$)/i';

    private const string GATEWAY = '/(?:^|_)RR_JP_([A-Z][a-z]{1,30})([A-Z][a-z]{1,30})(?:_|$)/';

    private const int ACCOUNTS_THAT_AGREE = 2;

    /** How many spellings of the names reported for one code are looked at, those most accounts saw first. */
    private const int SHOWN_SPELLINGS = 50;

    /** The API's codes are single words; the log sometimes spreads one over several ("Stanton_2b"). */
    private const int WORDS_IN_A_CODE = 4;

    public function __construct(private readonly PlaceCatalog $catalog) {}

    /**
     * @param  array<string, mixed>|null  $place  the "place" part of a reported kill
     * @return array{system: string|null, place: string|null, place_code: string|null, place_source: string|null}
     */
    public function resolve(?array $place): array
    {
        $place ??= [];
        $found = ($place['source'] ?? null) === 'telemetry' ? $this->fromTelemetry($place['hierarchy'] ?? null) : null;

        return $found ?? $this->fromLog($place) ?? ['system' => null, 'place' => null, 'place_code' => null, 'place_source' => null];
    }

    /**
     * The name everybody sees for a code, whoever reports it. "is_settled" tells a name that somebody gave this
     * place from one that is only made from the code.
     *
     * @return array{system: string|null, place: string|null, is_settled: bool}
     */
    public function forCode(string $code): array
    {
        $known = $this->catalog->known($this->words($code));
        $name = $this->certain($code, $known);

        if ($name !== null) {
            return [...$name, 'is_settled' => true];
        }

        $system = $this->systemIn($code, $known);
        $readable = $this->readable($code, $known);
        $pattern = $this->fromPattern($code, $known);
        // Nothing to read and no pattern: the code is the star system itself, and no place in it.
        $shown = $readable === null && $pattern === null ? [] : $this->shownFor($code);
        $agreed = array_values(array_filter($shown, static fn (array $name): bool => $name['accounts'] >= self::ACCOUNTS_THAT_AGREE));

        $listed = $this->listed([
            ['key' => PlaceText::key((string) $readable), 'system' => null],
            ...($agreed === [] && $pattern === null ? $shown : $agreed),
        ], $system);

        if ($listed !== null) {
            return [...$listed, 'is_settled' => true];
        }

        return [
            'system' => $system,
            'place' => $pattern ?? $agreed[0]['name'] ?? $readable,
            'is_settled' => $pattern === null && $agreed !== [],
        ];
    }

    /**
     * Remembers the name the game showed to this account. When that gives the code a better name, the kills
     * already stored there get it too.
     *
     * @param  array<string, mixed>|null  $place  the "place" part of a reported kill
     */
    public function learn(User $reporter, ?array $place): void
    {
        $shown = $this->shownIn($place ?? []);

        if ($shown === null || $this->certain($shown['code'], $this->catalog->known($this->words($shown['code']))) !== null) {
            return;
        }

        $sighting = ['code' => $shown['code'], 'name_key' => PlaceText::key($shown['name']), 'user_id' => $reporter->id];

        if (PlaceSighting::query()->where($sighting)->exists()) {
            return;
        }

        $before = $this->forCode($shown['code']);
        PlaceSighting::query()->createOrFirst($sighting, ['name' => $shown['name'], 'system' => $shown['system']]);

        if ($this->forCode($shown['code']) !== $before) {
            RenameKillPlaces::dispatch($shown['code']);
        }
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array{code: string, name: string, system: string|null}|null
     */
    private function shownIn(array $place): ?array
    {
        $level = ($place['source'] ?? null) === 'telemetry' ? $this->innermost($place['hierarchy'] ?? null) : null;

        if ($level !== null) {
            return $level['code'] === null || $level['name'] === null ? null : $level;
        }

        $code = PlaceText::code($place['station'] ?? null);
        $name = PlaceText::name($place['station_name'] ?? null);
        $body = PlaceText::code($place['body'] ?? null);

        return $code === null || $name === null ? null : [
            'code' => $code,
            'name' => $name,
            'system' => $this->systemOf($body),
        ];
    }

    /**
     * The telemetry names the location itself, so that name stays unless its code has one for everybody. When it
     * names only the star system, there is no place.
     *
     * @return array{system: string|null, place: string|null, place_code: string|null, place_source: string}|null
     */
    private function fromTelemetry(mixed $hierarchy): ?array
    {
        $level = $this->innermost($hierarchy);

        if ($level === null) {
            return null;
        }

        $known = $level['code'] === null ? null : $this->forCode($level['code']);

        if ($level['name'] !== null && $known !== null && $known['is_settled']) {
            $name = $known['place'];
            $system = $known['system'] ?? $level['system'];
        } else {
            $system = $level['system'];
            $name = $level['name'] === null ? null : $this->inList($level['name'], $system)['place'] ?? $level['name'];
        }

        return ['system' => $system, 'place' => $name, 'place_code' => $level['code'], 'place_source' => 'telemetry'];
    }

    /**
     * The star system and the last level below it. The levels go from the outside to the inside, so the first one
     * is the system even when nobody has heard of it yet, unless the codes or that level itself tell another one.
     * Without a level below it the code is the system's own, so that its name can still be corrected later.
     *
     * @return array{system: string, name: string|null, code: string|null}|null
     */
    private function innermost(mixed $hierarchy): ?array
    {
        $levels = [];

        foreach (is_array($hierarchy) ? $hierarchy : [] as $level) {
            $name = PlaceText::name($level['name'] ?? null);

            if ($name !== null) {
                $code = PlaceText::code($level['id'] ?? null);
                $levels[] = [
                    'name' => $name,
                    'code' => $code,
                    'words' => [PlaceText::word((string) PlaceText::system($name)), PlaceText::word((string) $code)],
                ];
            }
        }

        if ($levels === []) {
            return null;
        }

        $known = $this->catalog->known(array_merge(...array_column($levels, 'words')));
        $system = null;
        $systemOfPlace = null;
        $place = null;

        foreach ($levels as $level) {
            [$nameWord, $codeWord] = $level['words'];

            // A planet can be called like its system; its code tells them apart.
            $asSystem = isset($known['places'][$codeWord]) ? null : $known['systems'][$nameWord] ?? $known['systems'][$codeWord] ?? null;

            if ($asSystem === null) {
                $place = $level;
                $systemOfPlace ??= $known['places'][$codeWord]['system'] ?? null;
            } else {
                $system ??= $asSystem;
            }
        }

        $outermost = $levels[0];
        $system ??= $systemOfPlace
            ?? $this->systemOf($outermost['code'])
            ?? $this->inList($outermost['name'], null)['system'] ?? null;

        if ($system === null) {
            $system = (string) PlaceText::system($outermost['name']);
            $place = count($levels) === 1 ? null : $place;
        }

        return ['system' => $system, 'name' => $place['name'] ?? null, 'code' => ($place ?? $outermost)['code']];
    }

    /**
     * The log says which planet or moon the ship was near and which station was visited last. The station
     * counts when the ship was there, or when nothing else is known. After a quantum jump to somewhere else the app
     * sends no station until the log names the next one, so such a report often names the star system alone. An app
     * before 0.8.1 sends no system.
     *
     * @param  array<string, mixed>  $place
     * @return array{system: string|null, place: string|null, place_code: string|null, place_source: string}|null
     */
    private function fromLog(array $place): ?array
    {
        $bodyCode = PlaceText::code($place['body'] ?? null);
        $stationCode = PlaceText::code($place['station'] ?? null);

        $body = $bodyCode === null ? null : $this->forCode($bodyCode);
        $station = $stationCode === null ? null : $this->forCode($stationCode);

        if ($body === null && $station === null) {
            return $this->systemAlone($place['system'] ?? null);
        }

        $stationFirst = ($place['at_station'] ?? false) === true || ($body['place'] ?? null) === null;
        [$chosen, $code, $other] = $stationFirst && $station !== null
            ? [$station, $stationCode, $body]
            : [$body, $bodyCode, $station];

        return [
            'system' => $chosen['system'] ?? $other['system'] ?? $this->systemOf(PlaceText::code($place['system'] ?? null)),
            'place' => $chosen['place'],
            'place_code' => $code,
            'place_source' => 'log',
        ];
    }

    /**
     * Far from everything only the star system is known. The code is the system's own, so that the name of a new one
     * can still be corrected later.
     *
     * @return array{system: string, place: null, place_code: string, place_source: string}|null
     */
    private function systemAlone(mixed $name): ?array
    {
        $code = PlaceText::code($name);
        $system = $this->systemOf($code) ?? PlaceText::system($name);

        return $code === null || $system === null ? null : ['system' => $system, 'place' => null, 'place_code' => $code, 'place_source' => 'log'];
    }

    /**
     * The name from config/places.php or the list, found by the code alone.
     *
     * @param  Known  $known
     * @return array{system: string|null, place: string}|null
     */
    private function certain(string $code, array $known): ?array
    {
        return $this->correctedStation($code)
            ?? $this->site($code, $known)
            ?? $this->gateway($code, $known)
            ?? $this->body($code, $known)
            ?? $this->restStop($code);
    }

    /**
     * @return array{system: string, place: string}|null
     */
    private function correctedStation(string $code): ?array
    {
        $code = '_'.strtolower($code).'_';

        foreach (config('places.stations') as $system => $stations) {
            foreach ($stations as $stationCode => $name) {
                if (str_contains($code, "_{$stationCode}_")) {
                    return ['system' => $system, 'place' => $name];
                }
            }
        }

        return null;
    }

    /**
     * A city or station whose code is part of this one: "Hospital_Stanton1_Lorville". Planets and moons do not
     * count here, they only say where it is. Nor does a city in another star system, whose code may be an everyday
     * word such as "hospital".
     *
     * @param  Known  $known
     * @return array{system: string, place: string}|null
     */
    private function site(string $code, array $known): ?array
    {
        $system = $this->systemIn($code, $known);
        $found = '';

        foreach ($this->words($code) as $word) {
            $isBody = preg_match('/^([a-z]+)\d+[a-z]?$/', $word, $parts) === 1 && isset($known['systems'][$parts[1]]);
            $isThere = isset($known['places'][$word]) && in_array($system, [null, $known['places'][$word]['system']], true);

            if ($isThere && ! $isBody && strlen($word) > strlen($found)) {
                $found = $word;
            }
        }

        return $known['places'][$found] ?? null;
    }

    /**
     * RR_JP_StantonPyro is the station in Stanton at the jump point to Pyro: "Pyro Gateway". Some codes still name
     * the system a gateway was first planned to lead to, so only a name from the config or the list is certain.
     *
     * @param  Known  $known
     * @return array{system: string, place: string}|null
     */
    private function gateway(string $code, array $known): ?array
    {
        $gateway = $this->gatewayByPattern($code, $known);

        return $gateway === null || $gateway['is_corrected']
            ? ($gateway === null ? null : ['system' => $gateway['system'], 'place' => $gateway['place']])
            : $this->inList($gateway['place'], $gateway['system']);
    }

    /**
     * @param  Known  $known
     * @return array{system: string, place: string, is_corrected: bool}|null
     */
    private function gatewayByPattern(string $code, array $known): ?array
    {
        if (preg_match(self::GATEWAY, $code, $parts) !== 1) {
            return null;
        }

        [, $from, $to] = $parts;
        $corrected = config("places.gateways.{$from}{$to}");

        return [
            'system' => $known['systems'][strtolower($from)] ?? $from,
            'place' => ($corrected ?? $known['systems'][strtolower($to)] ?? $to).' Gateway',
            'is_corrected' => $corrected !== null,
        ];
    }

    /**
     * A planet or moon itself: "OOC_Stanton_2b_Daymar", "pyro5a".
     *
     * @param  Known  $known
     * @return array{system: string, place: string}|null
     */
    private function body(string $code, array $known): ?array
    {
        $parts = $this->bodyParts($code, $known);

        return $parts !== null && $parts['rest'] === '' ? $parts['body'] : null;
    }

    /**
     * A code that begins with a star system: "Stanton2b_ShubinMining_SCD1" is in Stanton, at Daymar, and the rest
     * is the place there.
     *
     * @param  Known  $known
     * @return array{system: string, number: string, body: array{system: string, place: string}|null, rest: string}|null
     */
    private function bodyParts(string $code, array $known): ?array
    {
        if (preg_match('/^(OOC_)?([a-z]+)(?:_?(\d+[a-z]?))?(?:_(.+))?$/i', $code, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $word = strtolower($parts[2]);
        $system = $known['systems'][$word] ?? null;

        if ($system === null) {
            return null;
        }

        $number = strtolower($parts[3] ?? '');
        $body = $known['places'][$word.$number] ?? $known['places'][PlaceText::word($system).$number] ?? null;
        $rest = $parts[4] ?? '';

        // "OOC" codes are the planets and moons themselves; what follows the number is the game's internal name.
        $isBodyItself = $body !== null && ($parts[1] !== null || PlaceText::word($rest) === PlaceText::word($body['place']));

        return ['system' => $system, 'number' => $number, 'body' => $number === '' ? null : $body, 'rest' => $isBodyItself ? '' : $rest];
    }

    /**
     * The list names these stations by their address: "RR_CRU_L1" is "CRU-L1 Ambitious Dream Station".
     *
     * @return array{system: string, place: string}|null
     */
    private function restStop(string $code): ?array
    {
        return preg_match(self::REST_STOP, $code, $parts) === 1 ? $this->catalog->stationAt("{$parts[1]}-{$parts[2]}") : null;
    }

    /**
     * Where a code without a name of its own is: "RR_CRU_L2" -> "Crusader L2", "pyro2_l4" -> "Monox L4",
     * "pyro9" -> "Pyro 9", "pyro9_l4" -> "Pyro 9 L4", "RR_JP_PyroNyx" -> "Nyx Gateway".
     *
     * @param  Known  $known
     */
    private function fromPattern(string $code, array $known): ?string
    {
        $gateway = $this->gatewayByPattern($code, $known);

        if ($gateway !== null) {
            return $gateway['place'];
        }

        if (preg_match(self::REST_STOP, $code, $parts) === 1) {
            $body = $known['places'][config('places.rest_stop_bodies.'.strtoupper($parts[1]))]['place'] ?? null;
            $point = strtoupper($parts[2]);

            return $body === null || $point === 'LEO' ? $body : "{$body} {$point}";
        }

        $parts = $this->bodyParts($code, $known);

        if ($parts === null || $parts['number'] === '') {
            return null;
        }

        $body = $parts['body']['place'] ?? "{$parts['system']} ".strtoupper($parts['number']);

        return match (true) {
            $parts['rest'] === '' => $body,
            preg_match('/^L\d$/i', $parts['rest']) === 1 => "{$body} ".strtoupper($parts['rest']),
            default => null,
        };
    }

    /**
     * "AsteroidClusterBase_Pyro_Dungeon_001" -> "Asteroid Cluster Base Pyro Dungeon 001", and only what follows a
     * planet or moon: "Stanton2b_ShubinMining_SCD1" -> "Shubin Mining SCD1".
     *
     * @param  Known  $known
     */
    private function readable(string $code, array $known): ?string
    {
        $code = $this->bodyParts($code, $known)['rest'] ?? $code;

        $words = preg_replace(['/^OOC_/i', '/[_{}]+/'], ['', ' '], $code);
        $words = preg_replace('/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', (string) $words);

        return PlaceText::name($words);
    }

    /**
     * The star system a code is in, without asking what the game showed to anybody: one account could otherwise move
     * all reports from a new system to another one.
     */
    private function systemOf(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $known = $this->catalog->known($this->words($code));

        return $this->certain($code, $known)['system'] ?? $this->systemIn($code, $known);
    }

    /**
     * The first system named in a code.
     *
     * @param  Known  $known
     */
    private function systemIn(string $code, array $known): ?string
    {
        $gateway = $this->gatewayByPattern($code, $known);

        if ($gateway !== null) {
            return $gateway['system'];
        }

        if (preg_match(self::REST_STOP, $code, $parts) === 1) {
            return $known['places'][config('places.rest_stop_bodies.'.strtoupper($parts[1]))]['system'] ?? null;
        }

        foreach (explode('_', strtolower($code)) as $part) {
            if (preg_match('/^([a-z]+)(?:\d|$)/', $part, $parts) === 1 && isset($known['systems'][$parts[1]])) {
                return $known['systems'][$parts[1]];
            }
        }

        return null;
    }

    /**
     * Every part of a code that may be a code the list knows: "Stanton_2b_Daymar" contains "stanton", "stanton2b"
     * and "daymar".
     *
     * @return list<string>
     */
    private function words(string $code): array
    {
        $parts = preg_split('/[^a-z0-9]+/', strtolower($code), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];

        foreach ($parts as $start => $part) {
            $words[] = rtrim($part, '0123456789');
            $words[] = (string) preg_replace('/\d.*$/', '', $part);

            for ($length = 1; $length <= self::WORDS_IN_A_CODE && $start + $length <= count($parts); $length++) {
                $words[] = implode('', array_slice($parts, $start, $length));
            }
        }

        if (preg_match(self::GATEWAY, $code, $systems) === 1) {
            array_push($words, strtolower($systems[1]), strtolower($systems[2]));
        }

        if (preg_match(self::REST_STOP, $code, $stop) === 1) {
            $words[] = (string) config('places.rest_stop_bodies.'.strtoupper($stop[1]));
        }

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }

    /**
     * The names the game showed for this code, the one most accounts saw first, each in the spelling and with the
     * system most of them saw.
     *
     * @return list<array{name: string, key: string, system: string|null, accounts: int}>
     */
    private function shownFor(string $code): array
    {
        return PlaceSighting::query()->toBase()
            ->where('code', $code)
            ->selectRaw('name_key, name, system, count(*) as same_spelling, min(id) as first_id')
            ->selectRaw('sum(count(*)) over (partition by name_key) as accounts, min(min(id)) over (partition by name_key) as first_of_name')
            ->groupBy('name_key', 'name', 'system')
            ->orderByDesc('accounts')->orderBy('first_of_name')->orderByDesc('same_spelling')->orderBy('first_id')
            ->limit(self::SHOWN_SPELLINGS)
            ->get()->unique('name_key')->values()
            ->map(static fn (object $shown): array => [
                'name' => $shown->name, 'key' => $shown->name_key, 'system' => $shown->system, 'accounts' => (int) $shown->accounts,
            ])
            ->all();
    }

    /**
     * The first of these names that the list knows in that star system.
     *
     * @param  non-empty-list<array{key: string, system: string|null, ...}>  $names
     * @param  string|null  $system  the one the code names, if it does
     * @return array{system: string, place: string}|null
     */
    private function listed(array $names, ?string $system): ?array
    {
        $named = $this->catalog->named(array_column($names, 'key'));

        foreach ($names as $name) {
            $found = $this->pick($named[$name['key']] ?? [], $system ?? $name['system']);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return array{system: string, place: string}|null
     */
    private function inList(string $name, ?string $system): ?array
    {
        $key = PlaceText::key($name);

        return $this->pick($this->catalog->named([$key])[$key] ?? [], $system);
    }

    /**
     * The place in this system. Without a system the name has to be the only one of its kind.
     *
     * @param  array<string, string>  $places  names by star system
     * @return array{system: string, place: string}|null
     */
    private function pick(array $places, ?string $system): ?array
    {
        $system ??= count($places) === 1 ? (string) array_key_first($places) : '';

        return isset($places[$system]) ? ['system' => $system, 'place' => $places[$system]] : null;
    }
}
