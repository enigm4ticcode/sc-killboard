<script setup lang="ts">
import { useApp } from '../app';
import { t } from '../text';
import UpdateSteps from './UpdateSteps.vue';

/** A newer version, said quietly: the person updates when it suits them. */
const { state } = useApp();
</script>

<template>
    <div v-if="state.update && !state.update.forced" class="note update">
        <p>{{ t('update.text', { version: state.update.version }) }}</p>
        <UpdateSteps />
    </div>
</template>
