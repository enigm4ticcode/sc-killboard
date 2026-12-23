<script setup lang="ts">
import { computed } from 'vue';
import { useText } from '@/composables/useText';

/**
 * The way to somebody's page at RSI, the official site of the game. In a `short` one, for tight rows, there is room for
 * the name of that site only.
 */
const props = defineProps<{ pilot?: string; organization?: { sid: string; name: string }; short?: boolean }>();
const { t } = useText();
const address = computed(
    () => `https://robertsspaceindustries.com/en/${props.organization ? `orgs/${encodeURIComponent(props.organization.sid)}` : `citizens/${encodeURIComponent(props.pilot ?? '')}`}`,
);
const words = computed(() => t(props.organization ? 'rsi.organization' : 'rsi.pilot'));
</script>

<template>
    <a :href="address" target="_blank" rel="noopener" :class="short ? 'rsi' : 'link'" :title="short ? words : undefined"
        >{{ short ? 'RSI' : words }}<span class="sr-only">: {{ organization?.name ?? pilot }}</span></a
    >
</template>
