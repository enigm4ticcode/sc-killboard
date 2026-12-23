<script setup lang="ts">
import Chapters from '@/components/Chapters.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

const { t } = useText();
const CHAPTERS: [string, number][] = [
    ['fansite', 3],
    ['data', 9],
    ['kills', 3],
    ['cookies', 1],
    ['rights', 3],
    ['credits', 2],
];
</script>

<template>
    <PageHead :title="t('legal.title')" :description="t('head.legal.description')" />
    <Chapters texts="legal" :promises="['data', 'kills', 'rights']" :chapters="CHAPTERS" />
</template>
