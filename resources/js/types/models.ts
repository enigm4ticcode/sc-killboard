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
     * Where the kill counts, beside the totals, which have every kill from the live servers. "unconfirmed" and
     * "counted" are each on a leaderboard of their own; a "suspicious" one, marked by the server, is on neither.
     */
    standing: 'unconfirmed' | 'counted' | 'suspicious';
    /** Whether the killer's app and the victim's app have both sent it. A suspicious kill can be either. */
    confirmed: boolean;
}

export interface KillPage {
    data: Kill[];
    /** URL of the next, older page, or null at the end. */
    older: string | null;
    /** URL of the first page when this is an older one, else null. */
    newest: string | null;
}

/** A number of kills or losses: every one from the live servers, and how many of them are confirmed. */
export interface Score {
    total: number;
    confirmed: number;
}

export interface Tally {
    kills: Score;
    losses: Score;
}

/** One ship type in a pilot's marks: the ship, and how many of it. */
export interface ShipCount {
    ship: Ship;
    count: number;
}

export interface RankedPilot {
    pilot: Pilot;
    kills: number;
    /** How many of these kills are confirmed. Left out where the whole list is of one kind, as on the leaderboards. */
    confirmed?: number;
    marks: ShipCount[];
}

export interface RankedOrganization {
    organization: Organization;
    kills: number;
    /** As for a pilot. */
    confirmed?: number;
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
    /** How many of these kills are confirmed. */
    confirmed: number;
    pilots: number;
    organizations: number;
    ships: number;
    places: number;
}

/** Kills at a place within the past 24 hours, the past 7 days and ever. */
export interface PlaceTally {
    day: Score;
    week: Score;
    all: Score;
}

/** Which kills a list shows: kills and losses mixed, or one side only. */
export type Side = 'all' | 'kills' | 'losses';

export type Period = 'week' | 'month' | 'all';

/** The two leaderboards: kills that one side alone reported, and kills that both pilots' apps reported. */
export type Board = 'unconfirmed' | 'confirmed';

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

/** A channel in Discord that gets this person's new kills. */
interface PostingPlace {
    id: number;
    /** What the player who chose it calls it, if they gave it a name. Discord does not say what it is called there. */
    name: string | null;
    /** Null when Discord did not say where it is. */
    url: string | null;
    /** False once Discord no longer lets the site post there. */
    works: boolean;
}

/** A channel in Discord that this player chose for their kills. */
export interface DiscordChannel extends PostingPlace {
    addedAt: string;
    /** The whole address others can join it with, once there is one. */
    invitation: string | null;
    guests: ChannelGuest[];
}

export interface ChannelGuest {
    id: number;
    name: string;
    /** How the messages in Discord name them. */
    pilots: string[];
    /** Whether the channel is offered to them, to take it over. */
    offered: boolean;
}

/** A channel that somebody else runs, and this player was invited to. */
export interface JoinedChannel extends PostingPlace {
    owner: string;
    offered: boolean;
}

/** One they had joined, and that is no more. */
export interface EndedChannel {
    id: number;
    name: string;
    /** Null when whoever ran it has deleted their account. */
    owner: string | null;
}

export type ServerStatus = 'operational' | 'degraded' | 'maintenance' | 'outage' | 'unknown';
