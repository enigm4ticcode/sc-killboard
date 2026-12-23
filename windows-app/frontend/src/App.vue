<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useApp } from './app';
import Consent from './components/Consent.vue';
import Home from './components/Home.vue';
import Mark from './components/Mark.vue';
import Settings from './components/Settings.vue';
import Setup from './components/Setup.vue';
import UpdateScreen from './components/UpdateScreen.vue';
import { t } from './text';

const { state, bridge } = useApp();
const settings = ref(location.hash === '#settings');
bridge.onSettings(() => (settings.value = true));
// A version the website no longer takes offers nothing but its update.
const forced = computed(() => Boolean(state.update?.forced));
// Nothing else is shown before the person has agreed to the terms of use, and nothing else happens.
const asked = computed(() => !state.terms.agreed);

// The keyboard and a screen reader follow to the new view.
const main = useTemplateRef<HTMLElement>('main');
watch([settings, () => state.setupDone, forced, asked], async () => {
    await nextTick();
    main.value?.focus();
    main.value?.scrollTo(0, 0);
});
</script>

<template>
    <header class="top">
        <p class="display brand"><Mark />{{ t('app.name') }}</p>
        <template v-if="!forced && !asked">
            <button v-if="settings" type="button" class="quiet" @click="settings = false">{{ t('app.back') }}</button>
            <button v-else-if="state.setupDone" type="button" class="quiet" @click="settings = true">{{ t('app.settings') }}</button>
        </template>
    </header>
    <main ref="main" tabindex="-1">
        <UpdateScreen v-if="forced" />
        <Consent v-else-if="asked" />
        <Settings v-else-if="settings" />
        <Home v-else-if="state.setupDone" />
        <Setup v-else />
    </main>
</template>
