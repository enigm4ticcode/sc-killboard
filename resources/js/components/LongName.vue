<script setup lang="ts">
import { computed } from 'vue';
import { fitWidth, twoLines } from '@/composables/useFit';

/**
 * A name in display letters: a pilot, a ship, a place (which may still be a raw code such as "RR_P9_L2").
 * It never leaves a letter or two on a line of their own. Where room is tight (a row, a tile, a ranking) it keeps
 * to one line and what does not fit is cut off with "…": the whole name is in the tooltip, and in the page for
 * screen readers. With `fit` the type first shrinks until the name is as wide as the line. A headline shows the
 * name `whole`: one too long even for the smallest type takes a second line, and breaks after "_" or "-", or
 * where a capital begins, before it breaks inside a word.
 */
const props = defineProps<{ name: string; fit?: boolean; whole?: boolean }>();
const split = computed(() => (props.whole ? twoLines(props.name) : { lines: [props.name], share: undefined }));
const sizes = computed(() => (props.fit ? { '--em': fitWidth(props.name), '--two': split.value.share } : undefined));
</script>

<template>
    <span class="display" :class="{ 'one-line': !whole, fit }" :style="sizes" :title="whole ? undefined : name"
        ><template v-for="(line, index) in split.lines" :key="index"><wbr v-if="index" />{{ line }}</template></span
    >
</template>
