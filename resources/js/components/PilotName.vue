<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import LongName from '@/components/LongName.vue';
import { useText } from '@/composables/useText';
import type { Pilot } from '@/types/models';

/**
 * The side of a kill decides the color: green scored it, red lost the ship. In a `headline` the name is shown
 * whole, in type that fits the line; anywhere else it keeps to one line.
 */
defineProps<{ pilot: Pilot | null; side?: 'killer' | 'victim'; headline?: boolean }>();
const { t } = useText();
</script>

<template>
    <Link v-if="pilot" :href="pilot.url" class="hover:underline" :class="{ 'text-kill': side === 'killer', 'text-loss': side === 'victim' }"
        ><LongName :name="pilot.name" :fit="headline" :whole="headline"
    /></Link>
    <span v-else class="font-semibold">{{ t('pilot.unknown') }}</span>
</template>
