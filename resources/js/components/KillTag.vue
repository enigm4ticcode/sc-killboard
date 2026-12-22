<script setup lang="ts">
import { computed } from 'vue';
import { useText } from '@/composables/useText';
import type { Kill } from '@/types/models';

/**
 * What sets a kill apart from a confirmed one, as one tag: it was on a test server, it is marked as suspicious, or
 * only one side has reported it. The mark has a sign and a ground of its own, so that nobody takes one tag for the
 * other, whatever colors they see.
 */
const props = defineProps<{ kill: Kill }>();
const { t } = useText();
const text = computed(() => {
    if (props.kill.testServer) {
        return t('kill.test_server', { name: props.kill.testServer });
    }

    return props.kill.standing === 'counted' ? null : t(`kill.${props.kill.standing}`);
});
const suspicious = computed(() => !props.kill.testServer && props.kill.standing === 'suspicious');
</script>

<template>
    <span v-if="text" class="kill-tag" :class="{ 'is-suspicious': suspicious }"
        ><svg v-if="suspicious" aria-hidden="true" viewBox="0 0 12 11"><path fill-rule="evenodd" d="M6 0 12 11H0Zm-.75 3.9v3.4h1.5V3.9Zm0 4.4v1.4h1.5V8.3Z" /></svg
        >{{ text }}</span
    >
</template>
