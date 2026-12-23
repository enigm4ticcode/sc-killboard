<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AdminHead from '@/components/AdminHead.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import type { SentFeedback } from '@/types/admin';

const { t } = useText();
defineProps<{ feedback: SentFeedback[]; hasChannel: boolean; older: string | null }>();
</script>

<template>
    <AdminHead :title="t('admin.tab.feedback')" />
    <div class="grid gap-6">
        <p v-if="!hasChannel" class="panel py-4 [--cut:1rem]">
            {{ t('admin.feedback.no_channel') }} <Link href="/admin/discord" class="link">{{ t('admin.feedback.choose') }}</Link>
        </p>
        <p v-if="!feedback.length" class="panel">{{ t('admin.feedback.none') }}</p>
        <article v-for="item in feedback" :key="item.id" class="panel">
            <h2 class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                {{ t(`admin.feedback.${item.kind}`) }}
                <TimeAgo :at="item.at" class="text-base font-normal text-ink-2" />
            </h2>
            <p class="mt-3 max-w-[48rem] wrap-anywhere whitespace-pre-line" lang="">{{ item.text }}</p>
            <p class="mt-4 flex flex-wrap gap-x-6 gap-y-1 border-t border-seam pt-4 text-ink-2">
                <Link :href="`/admin/accounts/${item.account}`" class="link">{{ item.name }} ({{ item.account }})</Link>
                <Link v-if="item.page" :href="item.page" class="link wrap-anywhere">{{ item.page }}</Link>
                <span v-if="item.appVersion">{{ t('admin.feedback.app', { version: item.appVersion }) }}</span>
                <span v-if="item.browser" class="wrap-anywhere">{{ item.browser }}</span>
                <a v-if="item.threadUrl" :href="item.threadUrl" target="_blank" rel="noopener" class="link">{{ t('admin.feedback.thread') }}</a>
                <span v-else-if="!item.isPosted">{{ t('admin.feedback.not_posted') }}</span>
            </p>
        </article>
        <p v-if="older"><Link :href="older" class="btn-quiet">{{ t('admin.older') }}</Link></p>
    </div>
</template>
