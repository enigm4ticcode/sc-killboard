<script setup lang="ts">
import { useTime } from '@/composables/useTime';

defineProps<{ at: string }>();
const { ago, exact } = useTime();
</script>

<template>
    <!-- The server's clock and time zone differ from the visitor's, so both texts may change on hydration. -->
    <time :datetime="at" :title="exact(at)" data-allow-mismatch>{{ ago(at) }}</time>
</template>
