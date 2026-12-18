<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import PilotName from '@/components/PilotName.vue';
import RichText from '@/components/RichText.vue';
import type { Kill } from '@/types/models';

const props = defineProps<{ kill: Kill; linked?: boolean }>();
const text = computed(() => {
    if (props.kill.ownLoss) {
        return { SelfDestruct: 'kill.own_self_destruct', Collision: 'kill.own_crash' }[props.kill.reason] ?? 'kill.title_own';
    }

    return props.kill.victim ? 'kill.sentence' : 'kill.sentence_unknown';
});
</script>

<template>
    <RichText :text="text">
        <template #killer><PilotName :pilot="kill.killer" side="killer" /></template>
        <template #victim><PilotName :pilot="kill.victim" side="victim" /></template>
        <template #pilot><PilotName :pilot="kill.victim" side="victim" /></template>
        <template #ship
            ><Link v-if="linked" :href="kill.url" class="font-bold text-loss hover:underline">{{ kill.ship.name }}</Link
            ><strong v-else class="font-bold text-loss">{{ kill.ship.name }}</strong></template
        >
    </RichText>
</template>
