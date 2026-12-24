<script setup lang="ts">
import Chapters from '@/components/Chapters.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

const { t } = useText();
const CHAPTERS: [string, number][] = [
    ['unconfirmed', 2],
    ['confirmed', 2],
    ['yours', 2],
    ['names', 2],
    ['counts', 3],
];
</script>

<template>
    <PageHead :title="t('how.title')" :description="t('head.how.description')" />
    <Chapters texts="how" under="intro" :promises="['unconfirmed', 'confirmed', 'yours']" :chapters="CHAPTERS" />
</template>
