<script setup lang="ts">
import { useApp } from '../app';
import { t } from '../text';
import UpdateSteps from './UpdateSteps.vue';

/** A version the website no longer takes: the update is all there is to do. */
const { state } = useApp();
</script>

<template>
    <section class="block" aria-live="polite">
        <h1>{{ t('problem.update_required') }}</h1>
        <p>{{ t('problem.update_required_text') }}</p>
        <p v-if="state.update?.version" class="second">{{ t('update.text', { version: state.update.version }) }}</p>
        <UpdateSteps main />
    </section>
</template>
