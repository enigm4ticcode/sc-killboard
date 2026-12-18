<script setup lang="ts">
import { computed } from 'vue';
import { fitWidth, twoLines } from '@/composables/useFit';

/**
 * A name in display letters: a pilot, a ship, a place (which may still be a raw code such as "RR_P9_L2").
 * It never leaves a letter or two on a line of their own. Where room is tight (a row, a tile, a ranking) a name
 * of one word keeps to one line and what does not fit is cut off with "…". A name of several words goes on to the
 * next line between its words and is cut only after the third: cut after the first, the ships of one family would
 * all read the same. The whole name is in the tooltip, and in the page for screen readers.
 *
 * A name shown `whole` is never cut. With `fit`, in a headline, the type first shrinks until the name is as wide
 * as the line, and a name too long for that takes a second line: between its words, after "_" or "-", where a
 * capital begins, or else in the middle. Without `fit` it wraps as often as it has to, between its words and
 * after "_" and "-" (where three letters or more follow) before inside a word: that is for a name that is no
 * link, where nothing else would lead to the letters cut off.
 *
 * A screen reader would read a space at every place where a line may break, so those places are hidden from it.
 */
const props = defineProps<{ name: string; fit?: boolean; whole?: boolean }>();
const words = computed(() => /\s/.test(props.name));
const split = computed(() => (props.whole && props.fit ? twoLines(props.name) : null));
const pieces = computed(() => split.value?.lines ?? ((props.whole && props.name.match(/.+?[_-](?=[^_-].{2})|.+/gsu)) || [props.name]));
const sizes = computed(() => (props.fit ? { '--em': fitWidth(props.name), '--two': split.value?.share } : undefined));
</script>

<template>
    <span class="display" :class="{ 'one-line': !whole && !words, 'by-words': !whole && words, fit, 'in-parts': split?.clean }" :style="sizes" :title="whole ? undefined : name"
        ><template v-for="(piece, index) in pieces" :key="index"><wbr v-if="index" aria-hidden="true" />{{ piece }}</template></span
    >
</template>
