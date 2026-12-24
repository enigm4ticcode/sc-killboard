<script setup lang="ts">
import ConfirmedNote from '@/components/ConfirmedNote.vue';
import { useText } from '@/composables/useText';
import type { Tally } from '@/types/models';

/**
 * Kills and losses as two numbers, each with how many of them are confirmed under it, and as two parts of one bar.
 * `kills` and `losses` are the totals in words, which a ship says differently from a pilot.
 */
defineProps<{ tally: Tally; kills: string; losses: string }>();
const { n } = useText();
</script>

<template>
    <div class="w-full max-w-[34rem]">
        <div class="flex flex-wrap justify-between gap-x-8 gap-y-2">
            <p>
                <strong class="score text-kill">{{ kills }}</strong>
                <span class="block">{{ n('confirmed.kills', tally.kills.confirmed) }}</span>
            </p>
            <p>
                <strong class="score text-loss">{{ losses }}</strong>
                <span class="block">{{ n('confirmed.losses', tally.losses.confirmed) }}</span>
            </p>
        </div>
        <div aria-hidden="true" class="cut mt-2.5 flex h-2.5 gap-1 [--cut:0.5rem]" :class="{ 'bg-seam': !tally.kills.total && !tally.losses.total }">
            <i v-if="tally.kills.total" class="bg-kill" :style="{ flexGrow: tally.kills.total }" />
            <i v-if="tally.losses.total" class="bg-loss" :style="{ flexGrow: tally.losses.total }" />
        </div>
        <ConfirmedNote class="mt-2.5" />
    </div>
</template>
