<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue';
import { useAction, useApp } from '../app';
import { t } from '../text';
import ConnectCode from './ConnectCode.vue';

/** The first start: one step after the other, and each step ends by itself when its work is done. */
const { state } = useApp();
const { busy, failure, run } = useAction();

type Step = 'connect' | 'find' | 'telemetry' | 'start' | 'ready';
const steps = computed<Step[]>(() =>
    state.telemetry.logOnly ? ['connect', 'find', 'start', 'ready'] : ['connect', 'find', 'telemetry', 'start', 'ready'],
);

const skipped = ref(false);
const telemetryOn = computed(() => state.telemetry.switchedOn || ['waiting', 'live', 'locked'].includes(state.telemetry.state));

// Whether the app starts with Windows is the person's choice: the app asks once, and never decides for them.
const startChosen = ref(false);
async function chooseStart(on: boolean): Promise<void> {
    await run('SetStartWithWindows', on);
    if (!failure.value) {
        startChosen.value = true;
    }
}

const next = computed<Step>(() => {
    if (state.account.state !== 'connected') {
        return 'connect';
    }
    if (['searching', 'not_found'].includes(state.gameLog.state)) {
        return 'find';
    }
    if (state.telemetry.canSwitchOn && !skipped.value) {
        return 'telemetry';
    }

    return startChosen.value ? 'ready' : 'start';
});

// The app needs a moment to read the version of a game it has just found. Only then it knows whether telemetry
// can be switched on, so the step after the search waits for that instead of flashing up and going back.
const current = ref(next.value);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(next, (step) => {
    clearTimeout(timer);
    failure.value = '';
    const wait = current.value === 'find' && step === 'start' ? 800 : 0;
    timer = setTimeout(() => (current.value = step), wait);
});
onUnmounted(() => clearTimeout(timer));

// In a small window the list is longer than the window; the step to do now is always in view.
const list = useTemplateRef<HTMLElement>('list');
async function showCurrent(): Promise<void> {
    await nextTick();
    list.value?.querySelector('.now')?.scrollIntoView({ block: 'nearest' });
}
onMounted(showCurrent);

// The button just pressed is gone, so the keyboard and a screen reader follow to the step to do now.
watch([current, () => state.account.state === 'linking'], async () => {
    await showCurrent();
    list.value?.querySelector<HTMLElement>('.now h2')?.focus({ preventScroll: true });
});

const place = (step: Step) => steps.value.indexOf(step);
const done = (step: Step) => place(step) < place(current.value);

/** What a finished step came to. */
function result(step: Step): string {
    switch (step) {
        case 'connect':
            return state.account.name ? t('connect.done', { name: state.account.name }) : t('connect.done_nameless');
        case 'find':
            return t('setup.found', { folder: state.gameLog.path.replace(/[\\/]Game\.log$/i, '') });
        case 'telemetry':
            if (state.telemetry.state === 'locked') {
                return t('note.telemetry_locked');
            }
            if (telemetryOn.value) {
                return t(state.telemetry.state === 'off' ? 'setup.telemetry_done' : 'setup.telemetry_works');
            }
            return t(skipped.value ? 'setup.telemetry_skipped' : 'setup.telemetry_later');
        case 'start':
            return t(state.startWithWindows ? 'setup.start_on' : 'setup.start_off');
        default:
            return '';
    }
}
</script>

<template>
    <div class="setup">
        <h1>{{ t('setup.title') }}</h1>
        <ol ref="list">
            <li v-for="(step, index) in steps" :key="step" :class="{ done: done(step), now: step === current }" :aria-current="step === current ? 'step' : undefined">
                <span class="display number" aria-hidden="true">{{ index + 1 }}</span>
                <div>
                    <h2 tabindex="-1">
                        {{ t(`setup.${step}`) }}
                        <span v-if="done(step)" class="hidden">{{ t('setup.done') }}</span>
                    </h2>
                    <p v-if="done(step)" class="second result">{{ result(step) }}</p>

                    <div v-else-if="step === current" class="open" aria-live="polite">
                        <template v-if="step === 'connect'">
                            <ConnectCode v-if="state.account.state === 'linking'" />
                            <template v-else>
                                <p v-if="state.problem?.code === 'link_expired'" role="status"><strong>{{ t('problem.link_expired') }}</strong></p>
                                <p>{{ t(state.problem?.code === 'link_expired' ? 'problem.link_expired_text' : 'connect.text') }}</p>
                                <button type="button" class="main" :disabled="busy" @click="run('Connect')">{{ t('connect.button') }}</button>
                            </template>
                        </template>

                        <p v-else-if="step === 'find' && state.gameLog.state !== 'not_found'" role="status">{{ t('setup.searching') }}</p>
                        <template v-else-if="step === 'find'">
                            <p>{{ t('problem.game_not_found_text') }}</p>
                            <button type="button" class="main" :disabled="busy" @click="run('ChooseGameLog')">{{ t('action.choose') }}</button>
                            <p class="second">{{ t('problem.game_not_found_later') }}</p>
                        </template>

                        <template v-else-if="step === 'telemetry'">
                            <p>{{ t('setup.telemetry_text') }}</p>
                            <p class="second">{{ t('settings.telemetry_file') }}</p>
                            <p class="actions">
                                <button type="button" class="main" :disabled="busy" @click="run('EnableTelemetry')">{{ t('setup.telemetry_on') }}</button>
                                <button type="button" class="link" :disabled="busy" @click="skipped = true">{{ t('setup.telemetry_skip') }}</button>
                            </p>
                        </template>

                        <template v-else-if="step === 'start'">
                            <p>{{ t('setup.start_text') }}</p>
                            <p class="actions">
                                <button type="button" class="main" :disabled="busy" @click="chooseStart(true)">{{ t('setup.start_yes') }}</button>
                                <button type="button" class="link" :disabled="busy" @click="chooseStart(false)">{{ t('setup.start_no') }}</button>
                            </p>
                        </template>

                        <template v-else>
                            <p>{{ t('setup.ready_text') }}</p>
                            <p class="second">{{ t(state.startWithWindows ? 'setup.ready_tray' : 'setup.ready_tray_by_hand') }}</p>
                            <button type="button" class="main" :disabled="busy" @click="run('FinishSetup')">{{ t('setup.finish') }}</button>
                        </template>

                        <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
                    </div>
                </div>
            </li>
        </ol>
    </div>
</template>
