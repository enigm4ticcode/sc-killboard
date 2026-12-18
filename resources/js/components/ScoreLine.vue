<script setup lang="ts">
import type { Tally } from '@/types/models';

/** Kills and losses as two numbers, and as two parts of one bar. `note` says what is in neither number. */
defineProps<{ tally: Tally; kills: string; losses: string; note?: string }>();
</script>

<template>
    <div class="w-full max-w-[34rem]">
        <p class="display flex flex-wrap justify-between gap-x-8 text-[clamp(1.625rem,3vw,2.25rem)] leading-tight">
            <strong class="font-semibold text-kill">{{ kills }}</strong>
            <strong class="font-semibold text-loss">{{ losses }}</strong>
        </p>
        <div aria-hidden="true" class="cut mt-2 flex h-2.5 gap-1 [--cut:0.5rem]" :class="{ 'bg-seam': !tally.kills && !tally.losses }">
            <i v-if="tally.kills" class="bg-kill" :style="{ flexGrow: tally.kills }" />
            <i v-if="tally.losses" class="bg-loss" :style="{ flexGrow: tally.losses }" />
        </div>
        <p v-if="note" class="mt-2.5 text-ink-2">{{ note }}</p>
    </div>
</template>
