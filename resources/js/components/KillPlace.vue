<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import RichText from '@/components/RichText.vue';
import type { Kill } from '@/types/models';

/**
 * Where it happened, in words. `linked` leads to the pages of the place and its star system. A long place goes on
 * to the next line between its words, and a raw code where it has to: a comma stays with the word before it anyway.
 */
const props = defineProps<{ kill: Kill; linked?: boolean }>();
const text = computed(() => {
    const { place, system } = props.kill;

    if (place && system && place !== system) {
        return 'place.near_in';
    }

    return place ? 'place.near' : system ? 'place.in' : 'place.unknown';
});
</script>

<template>
    <span class="wrap-anywhere [&_.glued]:whitespace-normal">
        <RichText :text="text">
            <template #place>
                <Link v-if="linked && kill.placeUrl" :href="kill.placeUrl" class="link">{{ kill.place }}</Link>
                <template v-else>{{ kill.place }}</template>
            </template>
            <template #system>
                <Link v-if="linked && kill.systemUrl" :href="kill.systemUrl" class="link">{{ kill.system }}</Link>
                <template v-else>{{ kill.system }}</template>
            </template>
        </RichText>
    </span>
</template>
