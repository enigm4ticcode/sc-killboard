<script setup lang="ts">
import { computed } from 'vue';
import { widthInEm } from '@/composables/useFit';
import { useText } from '@/composables/useText';

/**
 * A translated sentence whose {placeholders} are filled by slots of the same name, in the language's own word order.
 * A short ending such as "’s" or "," is glued to the slot before it, so that it never starts a line. Its width goes
 * along as --glue: a name that fills the line leaves that much room for it.
 */
const props = defineProps<{ text: string }>();
const { parts } = useText();
const pieces = computed(() => {
    const found = parts(props.text);
    const glued = found.map((piece, index) => (piece.slot ? (found[index + 1]?.text?.match(/^\S{1,2}(?=\s|$)/)?.[0] ?? '') : ''));

    return found.map((piece, index) => ({ slot: piece.slot, text: piece.text?.slice(glued[index - 1]?.length ?? 0), glue: glued[index] }));
});
</script>

<template>
    <template v-for="(piece, index) in pieces" :key="index"
        ><span v-if="piece.slot && piece.glue" class="glued" :style="{ '--glue': widthInEm(piece.glue) }"><slot :name="piece.slot" />{{ piece.glue }}</span
        ><slot v-else-if="piece.slot" :name="piece.slot" /><template v-else>{{ piece.text }}</template></template
    >
</template>
