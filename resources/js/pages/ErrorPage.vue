<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

const props = defineProps<{ status: number }>();
const { t } = useText();
const kind = computed(() => ([403, 404, 429, 503].includes(props.status) ? props.status : 500));
</script>

<template>
    <PageHead :title="t(`error.${kind}_title`)" noindex />
    <div class="panel mt-10 max-w-[38rem] md:mt-16">
        <h1 class="text-[clamp(1.875rem,3.4vw,2.5rem)]">{{ t(`error.${kind}_title`) }}</h1>
        <p class="mt-4 text-lg">{{ t(`error.${kind}_text`) }}</p>
        <p class="mt-6"><Link href="/" class="btn">{{ t('error.home') }}</Link></p>
    </div>
</template>
