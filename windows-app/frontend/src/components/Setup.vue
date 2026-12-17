<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue';
import { useAction, useApp } from '../app';
import { t } from '../text';
import ConnectCode from './ConnectCode.vue';
import ProblemPanel from './ProblemPanel.vue';

/** The first start: one step after the other, and each step ends by itself when its work is done. */
const { state } = useApp();
const { busy, failure, run } = useAction();

type Step = 'connect' | 'find' | 'telemetry' | 'ready';
const steps = computed<Step[]>(() => (state.telemetry.logOnly ? ['connect', 'find', 'ready'] : ['connect', 'find', 'telemetry', 'ready']));

const skipped = ref(false);
const telemetryOn = computed(() => state.telemetry.switchedOn || ['waiting', 'live', 'locked'].includes(state.telemetry.state));

const next = computed<Step>(() => {
    if (state.account.state !== 'connected') {
        return 'connect';
    }
    if (['searching', 'not_found'].includes(state.gameLog.state)) {
        return 'find';
    }

    return state.telemetry.canSwitchOn && !skipped.value ? 'telemetry' : 'ready';
});

// The app needs a moment to read the version of a game it has just found. Only then it knows whether telemetry
// can be switched on, so the last step waits for that instead of flashing up.
const current = ref(next.value);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(next, (step) => {
    clearTimeout(timer);
    failure.value = '';
    timer = setTimeout(() => (current.value = step), step === 'ready' ? 800 : 0);
});
onUnmounted(() => clearTimeout(timer));

// In a small window the list is longer than the window; the step to do now is always in view.
const list = useTemplateRef<HTMLElement>('list');
async function showCurrent(): Promise<void> {
    await nextTick();
    list.value?.querySelector('.now')?.scrollIntoView({ block: 'nearest' });
}
onMounted(showCurrent);
watch(current, showCurrent);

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
            if (telemetryOn.value) {
                return t(state.telemetry.state === 'off' ? 'setup.telemetry_done' : 'setup.telemetry_works');
            }
            return t(skipped.value ? 'setup.telemetry_skipped' : 'setup.telemetry_later');
        default:
            return '';
    }
}
</script>

<template>
    <div v-if="state.problem?.code === 'update_required'" class="block"><ProblemPanel /></div>
    <div v-else class="setup">
        <h1>{{ t('setup.title') }}</h1>
        <ol ref="list">
            <li v-for="(step, index) in steps" :key="step" :class="{ done: done(step), now: step === current }" :aria-current="step === current ? 'step' : undefined">
                <span class="display number" aria-hidden="true">{{ index + 1 }}</span>
                <div>
                    <h2>
                        {{ t(`setup.${step}`) }}
                        <span v-if="done(step)" class="hidden">{{ t('setup.done') }}</span>
                    </h2>
                    <p v-if="done(step)" class="second result">{{ result(step) }}</p>

                    <div v-else-if="step === current" class="open">
                        <template v-if="step === 'connect'">
                            <ConnectCode v-if="state.account.state === 'linking'" />
                            <template v-else>
                                <p>{{ t(state.problem?.code === 'link_expired' ? 'problem.link_expired_text' : 'connect.text') }}</p>
                                <button type="button" class="main" :disabled="busy" @click="run('Connect')">{{ t('connect.button') }}</button>
                            </template>
                        </template>

                        <p v-else-if="step === 'find' && state.gameLog.state === 'searching'" role="status">{{ t('setup.searching') }}</p>
                        <template v-else-if="step === 'find'">
                            <p>{{ t('problem.game_not_found_text') }}</p>
                            <button type="button" class="main" :disabled="busy" @click="run('ChooseGameLog')">{{ t('action.choose') }}</button>
                            <p class="second">{{ t('problem.game_not_found_later') }}</p>
                        </template>

                        <template v-else-if="step === 'telemetry'">
                            <p>{{ t('setup.telemetry_text') }}</p>
                            <p class="actions">
                                <button type="button" class="main" :disabled="busy" @click="run('EnableTelemetry')">{{ t('setup.telemetry_on') }}</button>
                                <button type="button" class="link" :disabled="busy" @click="skipped = true">{{ t('setup.telemetry_skip') }}</button>
                            </p>
                        </template>

                        <template v-else>
                            <p>{{ t('setup.ready_text') }}</p>
                            <p class="second">{{ t('setup.ready_tray') }}</p>
                            <button type="button" class="main" :disabled="busy" @click="run('FinishSetup')">{{ t('setup.finish') }}</button>
                        </template>

                        <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
                    </div>
                </div>
            </li>
        </ol>
    </div>
</template>
