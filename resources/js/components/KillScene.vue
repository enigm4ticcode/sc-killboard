<script setup lang="ts">
import ShipPicture from '@/components/ShipPicture.vue';
import type { Ship } from '@/types/models';

/**
 * The top of a page as the view through the window: a ship out in space, the words in front of it. The `beside`
 * slot is a panel at the right of it, on wide screens over the end of the picture.
 */
defineProps<{ ship: Ship | null }>();
</script>

<template>
    <section class="scene" :class="{ 'has-ship': ship?.image, 'has-beside': $slots.beside }">
        <div v-if="ship?.image" class="scene-view">
            <ShipPicture :key="ship.id" :ship="ship" size="large" eager class="sight size-full" />
        </div>
        <div class="scene-words shade"><slot /></div>
        <div v-if="$slots.beside" class="scene-beside"><slot name="beside" /></div>
    </section>
</template>
