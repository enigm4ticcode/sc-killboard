<script setup lang="ts">
import { Link, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import AgreeToTerms from '@/components/AgreeToTerms.vue';
import PageHead from '@/components/PageHead.vue';
import StepList from '@/components/StepList.vue';
import { useText } from '@/composables/useText';
import type { AppRelease } from '@/types/models';

const props = defineProps<{ release: AppRelease; progress: { connected: boolean; firstKillUrl: string | null } | null }>();
const { t } = useText();

// Known only in the browser. A phone cannot install the app, so it gets the address for the PC instead.
const onWindows = ref(true);
onMounted(() => (onWindows.value = /Windows/.test(navigator.userAgent)));
const FACTS = ['reads', 'sends'];
const page = usePage();
// Whoever is signed in has agreed to the terms already.
const hasAgreed = computed(() => Boolean(page.props.auth));
const address = `${page.props.appUrl.replace(/^https?:\/\//, '')}/app`;

// Kept while the tab is open: after a release the page loads itself afresh (app.ts) and must not go back a step.
const downloaded = ref(false);
watch(downloaded, () => sessionStorage.setItem('downloaded', 'yes'));
const downloadedAgain = ref(false);
const connected = computed(() => props.progress?.connected ?? false);
const current = computed(() => (connected.value ? 2 : downloaded.value ? 1 : 0));
const steps = computed(() => [
    { key: 'install', title: t('app.step_install') },
    { key: 'connect', title: t('app.step_connect') },
    { key: 'play', title: t('app.step_play') },
]);

// The page moves on by itself once the app is connected and the first kill has arrived. Who signed in meanwhile, in
// the tab the app opened, is signed in here too. Nobody asked for these requests, so nobody is told when one fails.
const { start, stop } = usePoll(5000, { only: ['progress', 'auth'], onHttpException: () => false, onNetworkError: () => false }, { autoStart: false });
// During a ban no kill arrives. The notice at the top of the page says so.
const isBanned = computed(() => Boolean(page.props.auth?.ban));
const waiting = computed(() => (downloaded.value || connected.value) && !props.progress?.firstKillUrl && !(connected.value && isBanned.value));
watch(waiting, (now) => (now ? start() : stop()));
onMounted(() => {
    downloaded.value = sessionStorage.getItem('downloaded') === 'yes';

    // Opened with the app connected already, or loaded afresh.
    if (waiting.value) {
        start();
    }
});
</script>

<template>
    <PageHead :title="t('head.app.title')" :description="t('head.app.description')" />
    <div class="app-top">
        <div class="shade pt-10 pb-8 md:pt-14">
            <h1>{{ t('app.title') }}</h1>
            <p class="mt-4 max-w-[40rem] text-lg">{{ t('app.intro') }}</p>
        </div>

        <p v-if="!release.url && !connected" class="app-steps panel text-lg">{{ t('app.not_yet') }}</p>

        <StepList v-else class="app-steps" :steps="steps" :current="current">
            <template #install>
                <template v-if="onWindows">
                    <p class="mb-4">{{ t('app.install_text') }}</p>
                    <AgreeToTerms v-if="!hasAgreed" by="downloading" class="mb-4" />
                    <a :href="release.url!" class="btn" @click="downloaded = true">{{ t(hasAgreed ? 'app.download' : 'app.agree_download', { version: release.version ?? '' }) }}</a>
                    <p class="mt-4 max-w-[36rem] text-ink-2">{{ t('app.smartscreen') }}</p>
                </template>
                <template v-else>
                    <p>{{ t('app.other_device') }}</p>
                    <p class="cut mt-3 w-fit max-w-full bg-field px-4 py-3 text-lg font-semibold break-all select-all">{{ address }}</p>
                    <AgreeToTerms v-if="!hasAgreed" by="downloading" class="mt-4 text-ink-2" />
                    <p class="mt-3 text-ink-2">
                        <a :href="release.url!" class="link" @click="downloaded = true">{{ t(hasAgreed ? 'app.download_anyway' : 'app.agree_anyway') }}</a>
                    </p>
                </template>
            </template>
            <template #connect>
                <!-- The file may still be on its way: what to do with it is said here once more. -->
                <template v-if="onWindows">
                    <p>{{ t('app.install_text') }}</p>
                    <p class="mt-3 mb-4 max-w-[36rem] text-ink-2">{{ t('app.smartscreen') }}</p>
                </template>
                <p>{{ t('app.connect_text') }}</p>
                <p class="mt-3 max-w-[36rem] text-ink-2">
                    {{ t('app.download_again') }}
                    <a :href="release.url!" class="link">{{ t('app.download_again_link') }}</a>
                </p>
            </template>
            <template #play>
                <template v-if="progress?.firstKillUrl">
                    <p class="mb-4">{{ t('app.first_kill') }}</p>
                    <Link :href="progress.firstKillUrl" class="btn">{{ t('app.see_kill') }}</Link>
                </template>
                <p v-else-if="!isBanned">{{ t('app.play_text') }}</p>
                <div v-if="release.url" class="mt-6 max-w-[36rem] border-t border-seam pt-4 text-ink-2">
                    <p>
                        {{ t('app.another_pc') }}
                        <a v-if="onWindows" :href="release.url" class="link" @click="downloadedAgain = true">{{ t('app.another_pc_link') }}</a>
                        <template v-else
                            >{{ t('app.other_device') }} <span class="font-semibold break-all select-all">{{ address }}</span></template
                        >
                    </p>
                    <p v-if="downloadedAgain" class="mt-2">{{ t('app.smartscreen') }}</p>
                </div>
            </template>
        </StepList>

        <figure class="app-window">
            <img src="/images/app-window.webp" :alt="t('app.window_alt')" width="420" height="616" />
        </figure>
    </div>

    <section class="panel mt-6">
        <h2 class="mb-4">{{ t('app.how_title') }}</h2>
        <div class="facts">
            <p v-for="fact in FACTS" :key="fact">{{ t(`app.how_${fact}`) }}</p>
        </div>
        <p class="mt-4"><Link href="/how-kills-count" class="link">{{ t('nav.how') }}</Link></p>
    </section>
</template>
