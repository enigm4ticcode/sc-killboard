<script setup lang="ts">
import { useText } from '@/composables/useText';

/** The three steps from nothing to the first kill on the board, and what the app sends. The page of the app does them. */
const { t } = useText();
const STEPS = ['install', 'connect', 'play'];
</script>

<template>
    <section class="panel">
        <h2 class="mb-3.5">{{ t('home.how') }}</h2>
        <ol class="grid gap-2.5">
            <li v-for="(step, index) in STEPS" :key="step" class="flex items-center gap-3.5 text-lg font-semibold">
                <span class="cut display grid size-10 shrink-0 place-items-center bg-field text-arc-2 [--cut:0.5625rem]">{{ index + 1 }}</span>
                {{ t(`app.step_${step}`) }}
            </li>
        </ol>
        <p class="mt-4 border-t border-seam pt-3.5 text-ink-2">{{ t('app.how_sends') }}</p>
    </section>
</template>
