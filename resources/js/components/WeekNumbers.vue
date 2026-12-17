<script setup lang="ts">
import { useText } from '@/composables/useText';
import type { Activity } from '@/types/models';

/** The past seven days in five numbers. */
defineProps<{ activity: Activity }>();
const { t, number } = useText();
const ROWS: (keyof Activity)[] = ['kills', 'pilots', 'organizations', 'ships', 'places'];
</script>

<template>
    <section class="panel">
        <h2 class="mb-2.5">{{ t('home.activity') }}</h2>
        <dl>
            <div v-for="row in ROWS" :key="row" class="flex items-baseline justify-between gap-4 border-t border-seam py-2 first:border-t-0 last:pb-0">
                <dt>{{ t(`activity.${row}`) }}</dt>
                <dd class="display text-xl" :class="{ 'text-kill': row === 'kills' }">{{ number(activity[row]) }}</dd>
            </div>
        </dl>
    </section>
</template>
