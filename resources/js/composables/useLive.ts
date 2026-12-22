import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted } from 'vue';

/** Kills arrive minutes apart, and every open tab asks this often. */
const EVERY = 30_000;

/**
 * Shows new kills, and kills that became confirmed, without a reload. /live answers with nothing but a version of the
 * board's first page (a few bytes from a cache); only when that changed are the listed props fetched again. Pauses
 * while the tab is hidden.
 */
export function useLive(boardVersion: () => string, props: string[], enabled: () => boolean = () => true): void {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stopped = false;

    async function check(): Promise<void> {
        if (document.visibilityState === 'visible' && enabled()) {
            try {
                const answer = await fetch('/live', { headers: { Accept: 'application/json' } });

                if (answer.ok) {
                    const { version } = (await answer.json()) as { version: string };

                    if (!stopped && version !== boardVersion()) {
                        // Nobody asked for this, so nobody is told when it fails: the next round tries again.
                        router.reload({ only: [...props, 'boardVersion'], onHttpException: () => false, onNetworkError: () => false });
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
