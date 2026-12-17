import { ref } from 'vue';

/** Copies a text. Some browsers refuse, so the page must also offer a way on when `state` is "failed". */
export function useCopy() {
    const state = ref<'idle' | 'copied' | 'failed'>('idle');

    async function copy(text: string): Promise<void> {
        try {
            await navigator.clipboard.writeText(text);
            state.value = 'copied';
        } catch {
            state.value = 'failed';
        }
    }

    return { state, copy };
}
