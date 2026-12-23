<script setup lang="ts">
import Chapters from '@/components/Chapters.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

const { t } = useText();
const CHAPTERS: [string, number][] = [
    ['agree', 3],
    ['what', 2],
    ['sharing', 3],
    ['fair', 2],
    ['bans', 2],
    ['software', 2],
    ['rights', 3],
    ['guarantee', 3],
    ['liability', 4],
    ['ending', 2],
    ['law', 6],
];
</script>

<template>
    <PageHead :title="t('terms.title')" :description="t('terms.description')" />
    <Chapters texts="terms" :promises="['what', 'sharing', 'liability']" :chapters="CHAPTERS">
        <p class="mt-3 max-w-[46rem]">{{ t('agree.changed') }}</p>
    </Chapters>
</template>
