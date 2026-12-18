<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LongName from '@/components/LongName.vue';
import PilotName from '@/components/PilotName.vue';
import { fitWidth } from '@/composables/useFit';
import type { Pilot, Ship } from '@/types/models';

/**
 * One side of a kill in the table: the pilot, the ship they were in, and their organization. The width of the
 * name goes along as --name: on the narrowest phones the table gives a name too wide to stand beside its label
 * a line of its own.
 */
const props = defineProps<{ pilot: Pilot | null; ship: Ship | null; side?: 'killer' | 'victim' }>();
const nameWidth = computed(() => (props.pilot ? fitWidth(props.pilot.name) : undefined));
</script>

<template>
    <div class="kill-party" :style="{ '--name': nameWidth }">
        <span class="kill-name"><PilotName :pilot="pilot" :side="side" /></span>
        <span class="kill-more">
            <Link v-if="ship" :href="ship.url" class="kill-ship"><LongName :name="ship.name" /></Link>
            <Link v-if="pilot?.organization" :href="pilot.organization.url" class="kill-org"><LongName :name="pilot.organization.name" /></Link>
        </span>
    </div>
</template>
