<script setup lang="ts">
import { computed } from 'vue';
import { useAction, useApp } from '../app';
import { has, t } from '../text';
import ConnectCode from './ConnectCode.vue';
import KillRow from './KillRow.vue';
import Mark from './Mark.vue';
import ProblemPanel from './ProblemPanel.vue';
import UpdateNote from './UpdateNote.vue';

const { state } = useApp();
const { run } = useAction();
const retry = useAction();

const mood = computed(() => (state.mood === 'attention' ? 'waiting' : state.mood));

const note = computed(() => {
    const key = `note.${state.problem?.code}`;
    return has(key) ? t(key) : '';
});
</script>

<template>
    <section class="block" aria-live="polite">
        <template v-if="state.account.state === 'linking'">
            <h1>{{ t('mood.linking') }}</h1>
            <ConnectCode />
        </template>
        <ProblemPanel v-else-if="state.problem && !state.problem.optional" />
        <div v-else class="mood">
            <span class="badge" :class="{ on: state.mood === 'recording' }"><Mark /></span>
            <div>
                <h1>{{ t(`mood.${mood}`) }}</h1>
                <p>{{ t(`mood.${mood}_text`) }}</p>
            </div>
        </div>
        <div v-if="note" class="note">
            <p>{{ note }}</p>
            <button v-if="state.problem?.code === 'telemetry_lost'" type="button" class="quiet" :disabled="retry.busy.value" @click="retry.run('RetryTelemetry')">
                {{ t('action.retry_telemetry') }}
            </button>
            <p v-if="retry.failure.value" class="failure" role="alert">{{ retry.failure.value }}</p>
        </div>
        <UpdateNote />
    </section>

    <section v-if="state.pilot || state.account.name" class="block who">
        <template v-if="state.pilot">
            <h2 class="hidden">{{ t('pilot.title') }}</h2>
            <!-- A long name breaks after "_" or "-". -->
            <p class="display pilot"><template v-for="(part, index) in state.pilot.name.split(/(?<=[_-])/)" :key="index">{{ part }}<wbr /></template></p>
        </template>
        <p class="second">
            <span v-if="state.pilot?.verified">{{ t('pilot.verified') }}</span>
            <span v-if="state.account.name">{{ t('connect.done', { name: state.account.name }) }}</span>
        </p>
    </section>

    <section class="block">
        <h2>{{ t('kills.title') }}</h2>
        <p v-if="state.waiting" class="second" role="status">{{ t('kills.waiting', { count: String(state.waiting) }) }}</p>
        <ul v-if="state.kills.length" class="kills"><KillRow v-for="kill in state.kills" :key="kill.key" :kill="kill" /></ul>
        <p v-else-if="!state.waiting" class="second">{{ t('kills.empty') }}</p>
        <button v-if="state.account.killsUrl" type="button" class="quiet wide" @click="run('OpenPage', 'kills')">{{ t('kills.website') }}</button>
    </section>
</template>
