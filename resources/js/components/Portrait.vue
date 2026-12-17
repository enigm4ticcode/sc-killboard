<script setup lang="ts">
import { ref } from 'vue';

/** A pilot's picture or an organization's emblem. Without one, the first letter of the name. */
defineProps<{ name: string; image: string | null }>();
const failed = ref(false);
</script>

<template>
    <span class="cut grid place-items-center overflow-hidden bg-hull-2">
        <img v-if="image && !failed" :src="image" alt="" loading="lazy" decoding="async" class="size-full object-cover" @error="failed = true" />
        <span v-else aria-hidden="true" class="display text-arc-2">{{ name.charAt(0) }}</span>
    </span>
</template>
