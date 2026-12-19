<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LongName from '@/components/LongName.vue';
import PilotName from '@/components/PilotName.vue';
import Portrait from '@/components/Portrait.vue';
import { fitWidth } from '@/composables/useFit';
import type { Pilot, Ship } from '@/types/models';

/**
 * One side of a kill in the table: the pilot with their picture, the ship they were in, and their organization.
 * In the wide table the picture stands in the line of the name and is as high as that line, so no row is higher
 * for it. In the narrow one the styles put it after the label ("Victim", "Killer"). Its box is there from the
 * start, with the pilot's first letter while there is no picture, so nothing moves when one arrives. The width of
 * the name goes along as --name: a table narrower than most phones gives a name too wide to stand beside label and
 * picture a line of its own.
 */
const props = defineProps<{ pilot: Pilot | null; ship: Ship | null; side?: 'killer' | 'victim' }>();
const nameWidth = computed(() => (props.pilot ? fitWidth(props.pilot.name) : undefined));
</script>

<template>
    <div class="kill-party" :style="{ '--name': nameWidth }">
        <span class="kill-name"><Portrait :name="pilot?.name ?? '?'" :image="pilot?.avatar ?? null" class="kill-face" /><PilotName :pilot="pilot" :side="side" /></span>
        <span class="kill-more">
            <Link v-if="ship" :href="ship.url" class="kill-ship"><LongName :name="ship.name" /></Link>
            <Link v-if="pilot?.organization" :href="pilot.organization.url" class="kill-org"><LongName :name="pilot.organization.name" /></Link>
        </span>
    </div>
</template>
