import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted } from 'vue';

/** Kills arrive minutes apart, and every open tab asks this often. */
const EVERY = 30_000;

/**
 * Shows new kills without a reload. /live answers with nothing but the newest kill's id (a few bytes from a
 * cache); only when that changed are the listed props fetched again. Pauses while the tab is hidden.
 */
export function useLive(latestId: () => number, props: string[], enabled: () => boolean = () => true): void {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stopped = false;

    async function check(): Promise<void> {
        if (document.visibilityState === 'visible' && enabled()) {
            try {
                const answer = await fetch('/live', { headers: { Accept: 'application/json' } });

                if (answer.ok) {
                    const { latestId: latest } = (await answer.json()) as { latestId: number };

                    if (!stopped && latest !== latestId()) {
                        router.reload({ only: [...props, 'latestId'] });
                    }
                }
            } catch {
                // Offline for a moment; the next round tries again.
            }
        }

        if (!stopped) {
            timer = setTimeout(check, EVERY);
        }
    }

    onMounted(() => {
        timer = setTimeout(check, EVERY);
    });
    onUnmounted(() => {
        stopped = true;
        clearTimeout(timer);
    });
}
