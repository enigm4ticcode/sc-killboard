/** The shapes the server sends. Built by App\Support\Present; keep the two in step. */

export type ShipKind = 'ship' | 'gravlev' | 'ground' | 'suit';

export interface Ship {
    id: number;
    name: string;
    /** The page of this ship type. */
    url: string;
    manufacturer: string | null;
    kind: ShipKind;
    /** Metres, or null when the size is not known yet. */
    length: number | null;
    beam: number | null;
    image: { small: string; large: string } | null;
}

export interface Organization {
    name: string;
    /** RSI's short id, e.g. "TEST". */
    sid: string;
    url: string;
    icon: string | null;
}

export interface Pilot {
    name: string;
    url: string;
    avatar: string | null;
    verified: boolean;
    organization: Organization | null;
}

export interface Kill {
    id: number;
    url: string;
    /** ISO 8601, UTC. */
    destroyedAt: string;
    ship: Ship;
    /** Null only when the pilot's record is gone; the pages then say that the pilot is unknown. */
    killer: Pilot | null;
    killerShip: Ship | null;
    /** Null while nobody has told the site whose ship it was. */
    victim: Pilot | null;
    reason: string;
    system: string | null;
    systemUrl: string | null;
    place: string | null;
    /** Null when the place or its system is unknown. */
    placeUrl: string | null;
    /** "PTU" and the like when it happened on a test server, else null. */
    testServer: string | null;
    reports: number;
    /**
     * Whether the kill is in the rankings and totals. It is once the killer's app and the victim's app have both sent
     * it ("counted"), unless the killer has too many kills around that time or of that victim's ships.
     */
    standing: 'unconfirmed' | 'counted' | 'too_many' | 'same_victim';
}

export interface KillPage {
    data: Kill[];
    /** URL of the next, older page, or null at the end. */
    older: string | null;
}

export interface Tally {
    kills: number;
    losses: number;
    /** A pilot's kills and losses that only one side has sent so far. They are in neither number above. */
    waiting?: number;
}

/** One ship type in a pilot's marks: the ship, and how many of it. */
export interface ShipCount {
    ship: Ship;
    count: number;
}

export interface RankedPilot {
    pilot: Pilot;
    kills: number;
    marks: ShipCount[];
}

export interface RankedOrganization {
    organization: Organization;
    kills: number;
}

/** An organization in the list of those that lost the most ships. */
export interface OrganizationLosses {
    organization: Organization;
    losses: number;
}

export interface RankedPlace {
    system: string | null;
    place: string;
    url: string | null;
    kills: number;
}

/** What happened in the past seven days. */
export interface Activity {
    kills: number;
    pilots: number;
    organizations: number;
    ships: number;
    places: number;
}

/** Kills at a place within the past 24 hours, the past 7 days and ever. */
export interface PlaceTally {
    day: number;
    week: number;
    all: number;
}

/** Which kills a list shows: kills and losses mixed, or one side only. */
export type Side = 'all' | 'kills' | 'losses';

export type Period = 'week' | 'month' | 'all';

export interface AppRelease {
    version: string | null;
    url: string | null;
}

export interface ConnectedApp {
    id: number;
    name: string;
    connectedAt: string;
    lastUsedAt: string | null;
}

export type ServerStatus = 'operational' | 'degraded' | 'maintenance' | 'outage' | 'unknown';
