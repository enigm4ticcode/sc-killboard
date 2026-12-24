import type { Kill } from '@/types/models';

/** What only the admin pages show (app/Http/Controllers/Admin). */
export interface AdminPilot {
    name: string;
    url: string;
    verified: boolean;
}

export interface AdminBan {
    since: string;
    /** Null when it never ends. */
    until: string | null;
}

/** Their kills and losses appear later by "delay" (App\Enums\HoldDelay). */
export interface AdminProtection {
    until: string;
    delay: string;
}

export interface ListedAccount {
    key: string;
    number: number;
    name: string;
    avatar: string | null;
    ban: AdminBan | null;
    /** For full admins only. */
    protection: AdminProtection | null;
    role: 'full' | 'sub' | null;
    pilots: AdminPilot[];
    since: string;
}

export interface SuspiciousAccount {
    key: string;
    /** Null when its owner has deleted it. */
    number: number | null;
    name: string | null;
    isBanned: boolean;
    pilots: string;
    suspicious: number;
    kills: number;
    /** In words from the server: nothing in the scripts, which everybody can load, says what makes a kill suspicious. */
    why: string[];
}

export interface AdminAccount {
    key: string;
    /** Null when its owner has deleted it. What it has reported is still there. */
    number: number | null;
    name: string | null;
    avatar: string | null;
    discordUrl: string | null;
    since: string | null;
    ban: AdminBan | null;
    /** Its owner has deleted it, and only what a ban needs is left. */
    isClosed: boolean;
    role: 'full' | 'sub' | null;
}

export interface JudgedKill {
    kill: Kill;
    why: string | null;
}

export interface KillSource {
    id: number;
    account: string;
    name: string | null;
    isBanned: boolean;
    from: string;
    at: string;
}

export interface LogLine {
    id: number;
    at: string;
    text: string;
    account: number | null;
    accountName: string | null;
    by: string | null;
    byAccount: number | null;
}

export interface SentFeedback {
    id: number;
    kind: 'bug' | 'idea';
    text: string;
    at: string;
    account: number;
    name: string;
    page: string | null;
    browser: string | null;
    appVersion: string | null;
    isPosted: boolean;
    threadUrl: string | null;
}

export interface SiteChannel {
    url: string | null;
    since: string;
    failure: string | null;
    /** Whether what is wrong with it can be put right in Discord, without choosing it again. */
    canStay: boolean;
}

/** That somebody agreed to the terms of use: on the site, or in the app when "app" names its version. */
export interface Agreement {
    id: number;
    version: string;
    app: string | null;
    at: string;
}
