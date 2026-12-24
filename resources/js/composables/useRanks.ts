import { faceOf } from '@/composables/useFace';
import type { Organization, OrganizationLosses, RankedOrganization, RankedPilot, RankedPlace, Ship, ShipCount } from '@/types/models';

/** One line of a short ranking. `ship` and `portrait` decide which kind of picture it gets, if any. */
export interface Rank {
    key: string;
    name: string;
    href: string | null;
    note?: { name: string; href: string | null } | null;
    ship?: Ship;
    portrait?: string | null;
    count: number;
    /** How many of these kills are confirmed, where the list counts all. */
    confirmed?: number;
}

const under = (organization: Organization | null) => organization && { name: organization.name, href: organization.url };

export const pilotRanks = (rows: RankedPilot[]): Rank[] =>
    rows.map(({ pilot, kills, confirmed }) => ({
        key: pilot.name,
        name: pilot.name,
        href: pilot.url,
        note: under(pilot.organization),
        portrait: faceOf(pilot),
        count: kills,
        confirmed,
    }));

export const organizationRanks = (rows: RankedOrganization[]): Rank[] =>
    rows.map(({ organization, kills, confirmed }) => ({
        key: organization.sid,
        name: organization.name,
        href: organization.url,
        portrait: organization.icon,
        count: kills,
        confirmed,
    }));

export const organizationLossRanks = (rows: OrganizationLosses[]): Rank[] =>
    rows.map(({ organization, losses }) => ({ key: organization.sid, name: organization.name, href: organization.url, portrait: organization.icon, count: losses }));

export const shipRanks = (rows: ShipCount[]): Rank[] =>
    rows.map(({ ship, count }) => ({ key: String(ship.id), name: ship.name, href: ship.url, ship, count }));

/** The address of a system is the part of the place's address before the last slash, so it needs no table of systems. */
export const placeRanks = (rows: RankedPlace[], withSystem = true): Rank[] =>
    rows.map(({ system, place, url, kills }) => ({
        key: `${system}/${place}`,
        name: place,
        href: url,
        note: withSystem && system && system !== place ? { name: system, href: systemUrl(url) } : null,
        count: kills,
    }));

export function systemUrl(placeUrl: string | null): string | null {
    return placeUrl?.match(/^(\/systems\/[^/]+)\/[^/]+$/)?.[1] ?? null;
}
