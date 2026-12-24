import { faceOf } from '@/composables/useFace';
import type { Organization, Pilot, RankedPlace, Ship } from '@/types/models';

/** What the lookup found, each kind by itself (App\Services\Lookup). */
export interface Results {
    pilots: Pilot[];
    organizations: Organization[];
    ships: Ship[];
    places: RankedPlace[];
}

/** One found thing, whatever its kind: a name, where it leads, and a few words that tell it from others. */
export interface Found {
    key: string;
    name: string;
    href: string | null;
    note: string | null;
    ship?: Ship;
    portrait?: string | null;
}

export type FoundKind = keyof Results;

/** The kinds that have something, in the order the site always shows them. `t` is the one of useText(). */
export function foundGroups(results: Results, t: (key: string) => string): [FoundKind, Found[]][] {
    const groups: [FoundKind, Found[]][] = [
        ['pilots', results.pilots.map((pilot) => ({ key: pilot.name, name: pilot.name, href: pilot.url, note: pilot.organization?.name ?? null, portrait: faceOf(pilot) }))],
        ['organizations', results.organizations.map((found) => ({ key: found.sid, name: found.name, href: found.url, note: found.sid, portrait: found.icon }))],
        ['ships', results.ships.map((ship) => ({ key: String(ship.id), name: ship.name, href: ship.url, note: ship.manufacturer, ship }))],
        [
            'places',
            results.places.map(({ system, place, url }) => ({
                key: `${system}/${place}`,
                name: place,
                href: url,
                // A star system found by its own name says what it is instead of saying its name twice.
                note: system === place ? t('place.system') : system,
            })),
        ],
    ];

    return groups.filter(([, found]) => found.length);
}
