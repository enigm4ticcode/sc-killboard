<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import LongName from '@/components/LongName.vue';
import { useText } from '@/composables/useText';
import type { Pilot } from '@/types/models';

/** The side of a kill decides the color: green scored it, red lost the ship. */
defineProps<{ pilot: Pilot | null; side?: 'killer' | 'victim' }>();
const { t } = useText();
</script>

<template>
    <Link v-if="pilot" :href="pilot.url" class="hover:underline" :class="{ 'text-kill': side === 'killer', 'text-loss': side === 'victim' }"
        ><LongName :name="pilot.name"
    /></Link>
    <span v-else class="font-semibold">{{ t('pilot.unknown') }}</span>
</template>
