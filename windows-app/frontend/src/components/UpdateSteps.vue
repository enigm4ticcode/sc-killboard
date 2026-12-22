<script setup lang="ts">
import { computed } from 'vue';
import { useAction, useApp } from '../app';
import { t, type TextKey } from '../text';

/** The one thing to do about an update, and how far it is. main makes the button the main one of the view. */
defineProps<{ main?: boolean }>();

const { state } = useApp();
const { busy, failure, run } = useAction();
const update = computed(() => state.update!);

// What failed and can simply run again, runs again; what the app cannot install, the website offers.
const failed = computed(() => (update.value.state === 'failed' ? update.value.failure : ''));
const byHand = computed(() => !update.value.automatic || failed.value === 'install');
const label = computed<TextKey>(() => (byHand.value ? 'action.update' : failed.value ? 'update.again' : 'update.button'));

const downloading = (progress: number) => t('update.downloading', { progress: String(progress) });

function start(): void {
    void (byHand.value ? run('OpenPage', 'update') : run('Update'));
}
</script>

<template>
    <template v-if="update.state === 'downloading'">
        <p aria-hidden="true">{{ downloading(update.progress) }}</p>
        <!-- A screen reader says every change, so it gets one for each quarter instead of one for each percent. -->
        <p class="hidden" role="status">{{ downloading(Math.floor(update.progress / 25) * 25) }}</p>
    </template>
    <p v-else-if="update.state === 'installing'" role="status">{{ t('update.installing') }}</p>
    <template v-else>
        <p v-if="failed" class="failure" role="alert">{{ t(`update.failed_${failed}` as TextKey) }}</p>
        <button v-if="!byHand || update.url" type="button" :class="main ? 'main' : 'quiet'" :disabled="busy" @click="start">{{ t(label) }}</button>
        <!-- Where the app's download is blocked, trying again never helps, but the browser may get through. -->
        <button v-if="failed && !byHand && update.url" type="button" class="quiet" :disabled="busy" @click="run('OpenPage', 'update')">{{ t('action.update') }}</button>
    </template>
    <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
</template>
