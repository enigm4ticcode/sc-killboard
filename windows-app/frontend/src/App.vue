<script setup lang="ts">
import { nextTick, ref, useTemplateRef, watch } from 'vue';
import { useApp } from './app';
import Home from './components/Home.vue';
import Mark from './components/Mark.vue';
import Settings from './components/Settings.vue';
import Setup from './components/Setup.vue';
import { t } from './text';

const { state, bridge } = useApp();
const settings = ref(location.hash === '#settings');
bridge.onSettings(() => (settings.value = true));

// The keyboard and a screen reader follow to the new view.
const main = useTemplateRef<HTMLElement>('main');
watch([settings, () => state.setupDone], async () => {
    await nextTick();
    main.value?.focus();
    main.value?.scrollTo(0, 0);
});
</script>

<template>
    <header class="top">
        <p class="display brand"><Mark />{{ t('app.name') }}</p>
        <button v-if="settings" type="button" class="quiet" @click="settings = false">{{ t('app.back') }}</button>
        <button v-else-if="state.setupDone" type="button" class="quiet" @click="settings = true">{{ t('app.settings') }}</button>
    </header>
    <main ref="main" tabindex="-1">
        <Settings v-if="settings" />
        <Home v-else-if="state.setupDone" />
        <Setup v-else />
    </main>
</template>
