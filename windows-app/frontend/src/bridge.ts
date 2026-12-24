import { Call, Events } from '@wailsio/runtime';

/** What the Go side sends: engine.Status (internal/engine/status.go) with the mood and the version of the app. */
export interface State {
    /**
     * Until they agree to the terms of use, the question is all the window shows. `changed`: they agreed to earlier ones.
     * `age` is what Windows says: a child under 13 cannot agree, and for a minor a parent or guardian does. `asking`: it has
     * not said yet. `account`: what happens to the account of a child.
     */
    terms: { agreed: boolean; asking: boolean; changed: boolean; age: '' | 'child' | 'minor'; account: '' | 'deleting' | 'deleted' };
    mood: 'recording' | 'starting' | 'waiting' | 'attention';
    version: string;
    account: { state: 'disconnected' | 'linking' | 'connected'; name: string; killsUrl: string; link: { code: string } | null };
    pilot: { name: string; verified: boolean } | null;
    gameLog: { state: 'searching' | 'not_found' | 'waiting' | 'reading' | 'unreadable'; path: string; automatic: boolean; channel: string };
    telemetry: {
        state: 'off' | 'waiting' | 'live' | 'locked' | 'not_offered';
        switchedOn: boolean;
        canSwitchOn: boolean;
        logOnly: boolean;
        logOnlyForAll: boolean;
        /** It did not answer, so the app stopped asking until RetryTelemetry. */
        paused: boolean;
    };
    /** Kills that could not be sent so far. */
    waiting: number;
    kills: Kill[];
    problem: Problem | null;
    update: Update | null;
    startWithWindows: boolean;
    notifications: boolean;
    /** The language to show, and the one the person chose: "" is the language of Windows. */
    language: string;
    languageChoice: string;
    setupDone: boolean;
}

export interface Kill {
    key: string;
    at: string;
    role: 'killer' | 'victim' | 'witness';
    shipClass: string;
    killer: string;
    environment: string;
    status: 'recorded' | 'confirmed' | 'duplicate' | 'ignored';
    url: string;
    message: string;
}

/** engine.Update: a newer version. A forced one is all the window shows. */
export interface Update {
    version: string;
    forced: boolean;
    /** Update installs it; otherwise OpenPage('update') opens the website, where it can be downloaded. */
    automatic: boolean;
    url: string;
    state: 'ready' | 'downloading' | 'installing' | 'failed';
    progress: number;
    failure: '' | 'offline' | 'damaged' | 'install';
}

export interface Problem {
    code: string;
    url: string;
    optional: boolean;
    /** When it ends by itself, or null: the end of a ban. */
    until?: string | null;
}

/** The methods of Bridge in cmd/sc-killboard/bridge.go. None of them returns anything; the state tells the result. */
export type Method =
    | 'AgreeToTerms'
    | 'DeclineTerms'
    | 'Connect'
    | 'Disconnect'
    | 'ChooseGameLog'
    | 'FindGame'
    | 'EnableTelemetry'
    | 'RetryTelemetry'
    | 'FinishSetup'
    | 'SetStartWithWindows'
    | 'SetNotifications'
    | 'SetLanguage'
    | 'SetLogOnly'
    | 'OpenPage'
    | 'OpenKill'
    | 'Update';

export interface Bridge {
    /** Calls back with the current state and after every change. */
    onState(callback: (state: State) => void): void;
    /** Calls back when the tray menu asks for the settings. */
    onSettings(callback: () => void): void;
    /** Rejects with a code that has a text "error.<code>". */
    call(method: Method, ...args: unknown[]): Promise<void>;
}

export const wails: Bridge = {
    onState(callback) {
        let changed = false;
        Events.On('state', (event) => {
            changed = true;
            callback(event.data);
        });
        void Call.ByName('main.Bridge.State').then((state: State) => {
            if (!changed) {
                callback(state);
            }
        });
    },
    onSettings(callback) {
        Events.On('settings', callback);
    },
    async call(method, ...args) {
        try {
            await Call.ByName(`main.Bridge.${method}`, ...args);
        } catch (error) {
            throw error instanceof Error ? error.cause : error;
        }
    },
};
