<script setup lang="ts">
import { onMounted, ref } from 'vue';

/** A pilot's picture (useFace) or an organization's emblem. Without one, the first letter of the name. */
defineProps<{ name: string; image: string | null }>();
const failed = ref(false);
// A picture that failed before the page came to life has told nobody. One that has not begun to load is not "complete".
const picture = ref<HTMLImageElement | null>(null);
onMounted(() => {
    if (picture.value?.complete && picture.value.naturalWidth === 0) {
        failed.value = true;
    }
});
</script>

<template>
    <span class="cut grid place-items-center overflow-hidden bg-hull-2">
        <img v-if="image && !failed" ref="picture" :src="image" alt="" loading="lazy" decoding="async" class="size-full object-cover" @error="failed = true" />
        <span v-else aria-hidden="true" class="display text-arc-2">{{ name.charAt(0) }}</span>
    </span>
</template>
