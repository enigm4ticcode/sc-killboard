<script setup lang="ts">
import { computed } from 'vue';
import { useAction, useApp } from '../app';
import type { Method } from '../bridge';
import { has, t, type TextKey } from '../text';

/** What keeps the app from recording, and the one thing to do about it. */
const { state } = useApp();
const { busy, failure, run } = useAction();

const code = computed(() => state.problem!.code);
const gone = computed(() => code.value === 'game_not_found' && !state.gameLog.automatic);

const title = computed<TextKey>(() => {
    const key = gone.value ? 'problem.game_moved' : `problem.${code.value}`;
    return has(key) ? key : 'menu.attention';
});
const text = computed<TextKey | null>(() => {
    const key = `${title.value}_text`;
    return has(key) ? key : null;
});

const action = computed<{ label: TextKey; method: Method; args: string[] } | null>(() => {
    switch (code.value) {
        case 'link_expired':
        case 'reconnect':
        case 'not_connected':
            return { label: 'connect.button', method: 'Connect', args: [] };
        case 'game_not_found':
            return gone.value
                ? { label: 'action.find', method: 'FindGame', args: [] }
                : { label: 'action.choose', method: 'ChooseGameLog', args: [] };
        case 'name_taken':
            return state.problem!.url ? { label: 'action.verify', method: 'OpenPage', args: ['problem'] } : null;
        case 'log_not_understood': // a newer version may understand it
        case 'log_unknown':
            if (!state.update) {
                return null;
            }
            return state.update.automatic ? { label: 'update.button', method: 'Update', args: [] } : { label: 'action.update', method: 'OpenPage', args: ['update'] };
        default:
            return null;
    }
});
</script>

<template>
    <h1>{{ t(title) }}</h1>
    <p v-if="text">{{ t(text) }}</p>
    <p v-if="code === 'log_unreadable'" class="path">{{ state.gameLog.path }}</p>
    <button v-if="action" type="button" class="main" :disabled="busy" @click="run(action.method, ...action.args)">{{ t(action.label) }}</button>
    <p v-if="code === 'game_not_found' && !gone" class="second">{{ t('problem.game_not_found_later') }}</p>
    <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
</template>
