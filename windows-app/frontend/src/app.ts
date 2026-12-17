import { inject, type InjectionKey, ref, type Ref } from 'vue';
import type { Bridge, Method, State } from './bridge';
import { has, t } from './text';

export interface App {
    state: State;
    bridge: Bridge;
}

export const appKey: InjectionKey<App> = Symbol('app');

export function useApp(): App {
    return inject(appKey)!;
}

/** One thing a person can do: tells whether it is under way, and in plain words why it failed. */
export function useAction(): { busy: Ref<boolean>; failure: Ref<string>; run: (method: Method, ...args: unknown[]) => Promise<void> } {
    const { bridge } = useApp();
    const busy = ref(false);
    const failure = ref('');

    async function run(method: Method, ...args: unknown[]): Promise<void> {
        if (busy.value) {
            return;
        }
        busy.value = true;
        failure.value = '';
        try {
            await bridge.call(method, ...args);
        } catch (code) {
            const key = `error.${String(code)}`;
            failure.value = t(has(key) ? key : 'error.other');
        } finally {
            busy.value = false;
        }
    }

    return { busy, failure, run };
}
