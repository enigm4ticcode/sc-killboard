<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * What search engines and link previews read. A page that is no page of its own, such as an error, sets `noindex`:
 * it then names no address as its own and asks to be left out of search results. A page that is told from others by
 * its query, such as the second leaderboard, says its address itself in `path`.
 */
const props = defineProps<{
    title?: string;
    description?: string;
    image?: string | null;
    noindex?: boolean;
    path?: string;
    /** For a page about one kill, pilot or organization: a link to it, pasted in a chat, becomes a small card with the picture at its side. */
    card?: boolean;
    /** What such a card says, when it is not the description. */
    cardText?: string;
}>();
const page = usePage();
// Without the query and without a slash at the end: "/kills/" shows the page of "/kills" and names that address.
const url = computed(() => page.props.appUrl + (props.path ?? page.url.split('?')[0].replace(/(.)\/+$/, '$1')));
// Pilots' and organizations' pictures have a whole address already: they are kept elsewhere.
const picture = computed(() => new URL(props.image ?? (props.card ? '/icon-512.png' : '/share.png'), page.props.appUrl).href);
</script>

<template>
    <Head :title="title">
        <meta v-if="description" head-key="description" name="description" :content="description" />
        <meta v-if="noindex" head-key="robots" name="robots" content="noindex" />
        <link v-else head-key="canonical" rel="canonical" :href="url" />
        <meta head-key="og:type" property="og:type" content="website" />
        <meta head-key="og:site_name" property="og:site_name" content="SC Killboard" />
        <meta head-key="og:title" property="og:title" :content="title ?? 'SC Killboard'" />
        <meta v-if="cardText ?? description" head-key="og:description" property="og:description" :content="cardText ?? description" />
        <meta v-if="!noindex" head-key="og:url" property="og:url" :content="url" />
        <meta head-key="og:image" property="og:image" :content="picture" />
        <meta head-key="twitter:card" name="twitter:card" :content="card ? 'summary' : 'summary_large_image'" />
    </Head>
</template>
