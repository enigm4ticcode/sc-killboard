<script setup lang="ts">
import type { PageProps } from '@inertiajs/core';
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

/** The top of every admin page: where you are, the way to the others, and what the last button did. */
defineProps<{ title: string }>();
const page = usePage<PageProps & { isFull: boolean; notice: string | null; problem: string | null; about: string | null }>();
const { t } = useText();
const path = computed(() => page.url.split('?')[0]);
// A sub-admin has only the first of them, and one tab alone is no choice.
const links = [
    { href: '/admin', text: 'admin.tab.users' },
    { href: '/admin/feedback', text: 'admin.tab.feedback' },
    { href: '/admin/log', text: 'admin.tab.log' },
    { href: '/admin/discord', text: 'admin.tab.discord' },
];
const isHere = (href: string): boolean => path.value === href || (href === '/admin' && /^\/admin\/(accounts|kills)\//.test(path.value));
</script>

<template>
    <PageHead :title="t('admin.title', { title })" noindex />
    <div class="page-head">
        <h1 class="wrap-anywhere">{{ title }}</h1>
        <Link v-if="!page.props.isFull && path !== '/admin'" href="/admin" class="link shade font-semibold">{{ t('admin.all_users') }}</Link>
        <nav v-if="page.props.isFull" class="tabs" :aria-label="t('admin.label')">
            <Link v-for="link in links" :key="link.href" :href="link.href" :aria-current="isHere(link.href) ? 'page' : undefined">{{ t(link.text) }}</Link>
        </nav>
    </div>
    <!-- What belongs to one part of the page is said there. -->
    <div id="admin-result" tabindex="-1" class="scroll-mt-6 outline-none" aria-live="polite">
        <template v-if="!page.props.about">
            <p v-if="page.props.problem" class="panel mb-6 py-4 font-semibold text-loss [--cut:1rem]">{{ page.props.problem }}</p>
            <p v-if="page.props.notice" class="panel mb-6 py-4 font-semibold [--cut:1rem]">{{ page.props.notice }}</p>
        </template>
    </div>
</template>
