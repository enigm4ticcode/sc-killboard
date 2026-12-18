<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import LongName from '@/components/LongName.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import type { Ship } from '@/types/models';

/** Ships side by side like one long window, as long as the board has no kills to show there. Each opens its page. */
defineProps<{ ships: Ship[] }>();
</script>

<template>
    <ol class="window" :style="{ '--panes': ships.length }">
        <li v-for="ship in ships" :key="ship.id" class="pane">
            <ShipPicture :ship="ship" plain class="pane-picture" />
            <div class="pane-words">
                <Link :href="ship.url" class="pane-open"><LongName :name="ship.name" /></Link>
                <p v-if="ship.manufacturer" class="pane-who">{{ ship.manufacturer }}</p>
            </div>
        </li>
    </ol>
</template>
