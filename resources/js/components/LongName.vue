<script setup lang="ts">
import { computed } from 'vue';

/**
 * A name in display letters: a pilot, a ship, a place (which may still be a raw code such as "RR_P9_L2").
 * Long ones break after "_" and "-" before they break inside a word.
 */
const props = defineProps<{ name: string }>();
const pieces = computed(() => props.name.split(/(?<=[_-])(?=[^_-])/));
</script>

<template>
    <span class="display" :class="{ 'is-long': name.length > 14 }"><template v-for="(piece, index) in pieces" :key="index"><wbr v-if="index" />{{ piece }}</template></span>
</template>
