<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import KillTag from '@/components/KillTag.vue';
import LongName from '@/components/LongName.vue';
import PilotName from '@/components/PilotName.vue';
import RichText from '@/components/RichText.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import type { Kill } from '@/types/models';

/** The biggest ships that went down, side by side like one long window. Each opens its kill. */
defineProps<{ kills: Kill[] }>();
</script>

<template>
    <ol class="window" :style="{ '--panes': kills.length }">
        <li v-for="kill in kills" :key="kill.id" class="pane">
            <ShipPicture :ship="kill.ship" plain class="pane-picture" />
            <div class="pane-words">
                <KillTag :kill="kill" />
                <Link :href="kill.url" class="pane-open"><LongName :name="kill.ship.name" /></Link>
                <p class="pane-who sentence">
                    <RichText :text="kill.victim ? 'kill.lost_to' : 'kill.lost_to_unknown'">
                        <template #victim><PilotName :pilot="kill.victim" side="victim" /></template>
                        <template #killer><PilotName :pilot="kill.killer" side="killer" /></template>
                    </RichText>
                </p>
            </div>
        </li>
    </ol>
</template>
