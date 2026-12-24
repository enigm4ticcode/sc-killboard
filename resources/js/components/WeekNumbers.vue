<script setup lang="ts">
import ConfirmedNote from '@/components/ConfirmedNote.vue';
import { useText } from '@/composables/useText';
import type { Activity } from '@/types/models';

/** The past seven days in five numbers, the kills with how many of them are confirmed. */
defineProps<{ activity: Activity }>();
const { t, n, number } = useText();
const ROWS: (keyof Activity)[] = ['kills', 'pilots', 'organizations', 'ships', 'places'];
</script>

<template>
    <section class="panel">
        <h2 class="mb-2.5">{{ t('home.activity') }}</h2>
        <dl>
            <div v-for="row in ROWS" :key="row" class="flex items-baseline justify-between gap-4 border-t border-seam py-2 first:border-t-0 last:pb-0">
                <dt>{{ t(`activity.${row}`) }}</dt>
                <dd class="text-right">
                    <span class="display text-xl whitespace-nowrap" :class="{ 'text-kill': row === 'kills' }">{{ number(activity[row]) }}</span>
                    <span v-if="row === 'kills'" class="block text-[0.9063rem] leading-tight text-ink-2">{{ n('confirmed.kills', activity.confirmed) }}</span>
                </dd>
            </div>
        </dl>
        <ConfirmedNote class="mt-3 border-t border-seam pt-3 text-[0.9375rem]" />
    </section>
</template>
