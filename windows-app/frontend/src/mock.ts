import type { Bridge, Kill, State, Update } from './bridge';

/**
 * The page without the app, for "npm run dev": http://localhost:5173/?state=recording shows one of the states
 * below, "&language=de" in another language, "#settings" at the end the settings in that state, "&fail=not_allowed"
 * what a failure looks like, and the buttons do what they would do. Pilots and ids are made up. Not part of a build.
 */
const kill = (change: Partial<Kill>, minutes: number): Kill => ({
    key: String(minutes),
    at: new Date(Date.now() - minutes * 60_000).toISOString(),
    role: 'killer',
    shipClass: 'RSI_Mantis',
    killer: 'Sample_Vex',
    environment: 'LIVE',
    status: 'recorded',
    url: 'https://killboard.invalid/kills/1',
    message: '',
    ...change,
});

const kills = [
    kill({ status: 'waiting', url: '' }, 1),
    kill({ shipClass: 'ANVL_Arrow', status: 'confirmed' }, 22),
    kill({ role: 'victim', shipClass: 'AEGS_Gladius', killer: 'Test-Maru' }, 41),
    kill({ role: 'witness', shipClass: 'DRAK_Cutlass_Black', killer: 'Example_Orrin', status: 'duplicate' }, 63),
    kill({ shipClass: 'ANVL_Asgard_Collector_Military', environment: 'PTU' }, 4000),
    kill({ shipClass: 'DRAK_Cutter', status: 'ignored', url: '', message: 'This happened too long ago.' }, 30000),
];

const offered = (change: Partial<Update> = {}): Update => ({
    version: '1.1.0',
    forced: false,
    automatic: true,
    url: 'https://killboard.invalid/app',
    state: 'ready',
    progress: 0,
    failure: '',
    ...change,
});

const folder = 'C:\\Program Files\\Roberts Space Industries\\StarCitizen\\LIVE\\Game.log';

const both = { logOnly: false, logOnlyForAll: false, paused: false };

const ready: State = {
    mood: 'waiting',
    version: '1.0.0',
    account: { state: 'connected', name: 'Orrin', killsUrl: 'https://killboard.invalid/kills', link: null },
    pilot: { name: 'Sample_Vex', verified: true },
    gameLog: { state: 'reading', path: folder, automatic: true, channel: 'LIVE' },
    telemetry: { state: 'off', switchedOn: true, canSwitchOn: false, ...both },
    kills,
    problem: null,
    update: null,
    startWithWindows: true,
    notifications: true,
    language: new URLSearchParams(location.search).get('language') ?? 'en',
    languageChoice: '',
    setupDone: true,
};

const first: State = {
    ...ready,
    mood: 'attention',
    account: { state: 'disconnected', name: '', killsUrl: '', link: null },
    pilot: null,
    telemetry: { state: 'off', switchedOn: false, canSwitchOn: true, ...both },
    kills: [],
    problem: { code: 'not_connected', url: '', optional: false },
    setupDone: false,
};

const linking: State['account'] = { state: 'linking', name: '', killsUrl: '', link: { code: 'KRT-4921' } };
const missing: State['gameLog'] = { state: 'not_found', path: '', automatic: true, channel: '' };
const problem = (code: string, change: Partial<State> = {}): State => ({
    ...ready,
    mood: 'attention',
    problem: { code, url: 'https://killboard.invalid/app', optional: false },
    ...change,
});
const note = (code: string, change: Partial<State> = {}): State => ({ ...ready, problem: { code, url: '', optional: true }, ...change });

const states: Record<string, State> = {
    'setup-connect': first,
    'setup-code': { ...first, account: linking, problem: null },
    'setup-expired': { ...first, problem: { code: 'link_expired', url: '', optional: false } },
    'setup-searching': { ...first, account: ready.account, gameLog: { ...missing, state: 'searching' }, problem: null },
    'setup-find': { ...first, account: ready.account, gameLog: missing, problem: { code: 'game_not_found', url: '', optional: false } },
    'setup-telemetry': { ...first, account: ready.account, problem: { code: 'telemetry_off', url: '', optional: true } },
    'setup-telemetry-locked': { ...first, account: ready.account, telemetry: { ...ready.telemetry, state: 'locked' }, problem: { code: 'telemetry_locked', url: '', optional: true } },
    // The question whether to start with Windows comes first; answering it leads to the last step.
    'setup-ready': { ...first, account: ready.account, telemetry: ready.telemetry, problem: null },
    'setup-update': { ...first, problem: { code: 'update_required', url: 'https://killboard.invalid/app', optional: false }, update: offered({ forced: true }) },
    recording: { ...ready, mood: 'recording', telemetry: { state: 'live', switchedOn: true, canSwitchOn: false, ...both } },
    waiting: ready,
    empty: { ...ready, kills: [], pilot: null },
    update: { ...ready, update: offered() },
    'update-downloading': { ...ready, update: offered({ state: 'downloading', progress: 42 }) },
    'update-failed': { ...ready, update: offered({ state: 'failed', failure: 'offline' }) },
    'update-damaged': { ...ready, update: offered({ state: 'failed', failure: 'damaged' }) },
    'update-by-hand': { ...ready, update: offered({ automatic: false }) },
    'long-names': { ...ready, pilot: { name: 'Placeholder_Pilot_With_A_Long_Name', verified: false }, account: { ...ready.account, name: 'An account name with $$ that nobody would choose' } },
    linking: { ...ready, mood: 'attention', account: linking },
    update_required: problem('update_required', { update: offered({ forced: true }) }),
    'update_required-offline': problem('update_required', { update: offered({ forced: true, state: 'failed', failure: 'offline' }) }),
    'update_required-failed': problem('update_required', { update: offered({ forced: true, state: 'failed', failure: 'install' }) }),
    link_expired: problem('link_expired', { account: first.account }),
    reconnect: problem('reconnect', { account: first.account }),
    not_connected: problem('not_connected', { account: first.account }),
    game_not_found: problem('game_not_found', { gameLog: missing }),
    game_moved: problem('game_not_found', { gameLog: { ...missing, automatic: false } }),
    log_unreadable: problem('log_unreadable', { gameLog: { ...ready.gameLog, state: 'unreadable' } }),
    log_not_understood: problem('log_not_understood', { pilot: null }),
    log_unknown: problem('log_unknown', { pilot: null }),
    'log_unknown-update': problem('log_unknown', { pilot: null, update: offered() }),
    'log_unknown-downloading': problem('log_unknown', { pilot: null, update: offered({ state: 'downloading', progress: 42 }) }),
    'log_not_understood-failed': problem('log_not_understood', { pilot: null, update: offered({ state: 'failed', failure: 'install' }) }),
    banned: problem('banned', { problem: { code: 'banned', url: 'https://killboard.invalid/account', optional: false, until: new Date(Date.now() + 6 * 86_400_000).toISOString() } }),
    'banned-forever': problem('banned'),
    pilot_banned: problem('pilot_banned', { problem: { code: 'pilot_banned', url: '', optional: false, until: new Date(Date.now() + 86_400_000).toISOString() } }),
    name_taken: problem('name_taken'),
    offline: note('offline', { mood: 'recording' }),
    restart_game: note('restart_game', { mood: 'recording' }),
    telemetry_locked: note('telemetry_locked', { mood: 'recording', telemetry: { state: 'locked', switchedOn: true, canSwitchOn: false, ...both } }),
    telemetry_lost: note('telemetry_lost', { mood: 'recording', telemetry: { state: 'off', switchedOn: true, canSwitchOn: false, ...both, paused: true } }),
    'settings-off': { ...ready, telemetry: first.telemetry, gameLog: { ...ready.gameLog, automatic: false, path: 'D:\\Games\\StarCitizen\\PTU\\Game.log' }, update: offered() },
    'settings-log-only': { ...ready, telemetry: { ...first.telemetry, canSwitchOn: false, logOnly: true } },
    'settings-log-only-for-all': { ...ready, telemetry: { ...first.telemetry, canSwitchOn: false, logOnly: true, logOnlyForAll: true } },
    'setup-log-only': { ...first, account: ready.account, telemetry: { ...first.telemetry, canSwitchOn: false, logOnly: true, logOnlyForAll: true }, problem: null },
};

const wanted = new URLSearchParams(location.search);
let current = states[wanted.get('state') ?? 'setup-connect'] ?? ready;
let tell: (state: State) => void = () => {};
const change = (next: Partial<State>) => tell((current = { ...current, ...next }));

/** The app knows the game's folder first, and a moment later what the log in it says. */
function find(automatic: boolean): void {
    const { telemetry } = current;
    change({ gameLog: { ...ready.gameLog, state: 'waiting', automatic }, telemetry: { ...telemetry, canSwitchOn: false }, problem: null });
    setTimeout(() => change({ gameLog: { ...ready.gameLog, automatic }, telemetry }), 300);
}

export const mock: Bridge = {
    onState(callback) {
        tell = callback;
        callback(structuredClone(current));
    },
    onSettings() {},
    async call(method, ...args) {
        await new Promise((done) => setTimeout(done, 300));
        const failure = wanted.get('fail');
        if (failure) {
            throw failure;
        }
        switch (method) {
            case 'Connect':
                change({ account: linking, problem: null });
                setTimeout(() => change({ account: ready.account }), 3000);
                break;
            case 'Disconnect':
                change({ account: first.account, problem: first.problem, mood: 'attention' });
                break;
            case 'ChooseGameLog':
                find(false);
                break;
            case 'FindGame':
                find(true);
                break;
            case 'EnableTelemetry':
                change({ telemetry: ready.telemetry, problem: null });
                break;
            case 'RetryTelemetry':
                change({ telemetry: { ...current.telemetry, state: 'waiting', paused: false }, problem: null });
                break;
            case 'FinishSetup':
                change({ setupDone: true, mood: 'waiting' });
                break;
            case 'SetStartWithWindows':
                change({ startWithWindows: Boolean(args[0]) });
                break;
            case 'SetLogOnly':
                change({ telemetry: { ...ready.telemetry, logOnly: Boolean(args[0]) } });
                break;
            case 'SetLanguage':
                change({ languageChoice: String(args[0]), language: String(args[0]) || 'en' });
                break;
            case 'SetNotifications':
                change({ notifications: Boolean(args[0]) });
                break;
            case 'Update': {
                // The download goes up in steps, then the installer would close the app.
                const step = (progress: number) => {
                    change({ update: { ...current.update!, state: progress < 100 ? 'downloading' : 'installing', progress, failure: '' } });
                    if (progress < 100) {
                        setTimeout(() => step(progress + 20), 400);
                    }
                };
                step(0);
                break;
            }
            default:
                console.info(method, ...args);
        }
    },
};
