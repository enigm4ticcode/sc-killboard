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

function start(): void {
    void (byHand.value ? run('OpenPage', 'update') : run('Update'));
}
</script>

<template>
    <p v-if="update.state === 'downloading'" role="status">{{ t('update.downloading', { progress: String(update.progress) }) }}</p>
    <p v-else-if="update.state === 'installing'" role="status">{{ t('update.installing') }}</p>
    <template v-else>
        <p v-if="failed" class="failure" role="alert">{{ t(`update.failed_${failed}` as TextKey) }}</p>
        <button v-if="!byHand || update.url" type="button" :class="main ? 'main' : 'quiet'" :disabled="busy" @click="start">{{ t(label) }}</button>
    </template>
    <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
</template>
