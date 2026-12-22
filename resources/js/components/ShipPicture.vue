<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useText } from '@/composables/useText';
import type { Ship } from '@/types/models';

/**
 * The ship's picture. While there is none (a ship that came out this week), or it fails to load, a plate with its
 * name. Where the name stands next to it anyway, a `plain` one says that the picture is missing, and an `empty` one
 * (too small for words) nothing.
 */
withDefaults(defineProps<{ ship: Ship; size?: 'small' | 'large'; eager?: boolean; alt?: string; plain?: boolean; empty?: boolean }>(), { size: 'small', alt: '' });
const { t } = useText();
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
    <span class="block overflow-hidden">
        <img
            v-if="ship.image && !failed"
            ref="picture"
            :src="ship.image[size]"
            :alt="alt"
            :loading="eager ? 'eager' : 'lazy'"
            :fetchpriority="eager ? 'high' : undefined"
            decoding="async"
            class="size-full bg-hull object-cover"
            @error="failed = true"
        />
        <span v-else :aria-hidden="alt ? undefined : true" class="plate">
            <span v-if="plain && !empty" class="text-sm text-ink-2">{{ t('ship.no_picture') }}</span>
            <span v-else-if="!empty" class="display line-clamp-3">{{ ship.name }}</span>
        </span>
    </span>
</template>
