<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import BanNotice from '@/components/BanNotice.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import SiteFooter from '@/components/SiteFooter.vue';
import SiteSearch from '@/components/SiteSearch.vue';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();
const path = computed(() => page.url.split('?')[0]);
const links = [
    { href: '/kills', text: 'nav.kills' },
    { href: '/leaderboards', text: 'nav.leaderboards' },
    { href: '/app', text: 'nav.app' },
];
// On these pages somebody is signing in already: a second button for it would compete with the page's own.
const showSignIn = computed(() => !page.props.auth && !['/sign-in', '/agree'].includes(path.value));
</script>

<template>
    <a href="#main" class="btn absolute top-2 left-2 z-40 -translate-y-20 focus:translate-y-0">{{ t('nav.skip') }}</a>

    <header class="relative z-10 border-b border-seam bg-[rgb(4_14_30/0.8)]">
        <div class="wrap grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-5 pt-3 sm:gap-x-8 xl:flex xl:pt-0">
            <Link href="/" class="display justify-self-start text-[1.625rem] leading-none font-bold whitespace-nowrap">SC Killboard</Link>
            <nav :aria-label="t('nav.label')" class="col-span-2 row-start-3 flex gap-x-6 font-semibold md:col-span-1 md:row-start-2">
                <Link
                    v-for="link in links"
                    :key="link.href"
                    :href="link.href"
                    :aria-current="path === link.href ? 'page' : undefined"
                    class="-mb-px border-b-2 border-transparent py-3 text-ink-2 hover:text-ink aria-[current=page]:border-arc-2 aria-[current=page]:text-ink md:py-4 xl:py-5"
                    >{{ t(link.text) }}</Link
                >
            </nav>
            <SiteSearch class="col-span-2 row-start-2 mt-3 mb-1 md:col-span-1 md:col-start-2 md:mt-2 md:mb-2 md:w-[22rem] md:justify-self-end xl:ml-auto" />
            <Link v-if="page.props.auth" href="/account" class="col-start-2 row-start-1 flex min-h-11 min-w-0 max-w-full justify-self-end items-center gap-2.5 font-semibold hover:underline">
                <img v-if="page.props.auth.avatar" :src="page.props.auth.avatar" alt="" width="36" height="36" class="cut size-9 shrink-0 bg-hull [--cut:0.5rem]" />
                <span class="max-w-40 min-w-0 truncate">{{ page.props.auth.name }}</span>
            </Link>
            <Link v-else-if="showSignIn" href="/sign-in" class="btn-quiet col-start-2 row-start-1 justify-self-end">{{ t('nav.sign_in') }}</Link>
        </div>
    </header>

    <BanNotice v-if="page.props.auth?.ban" :until="page.props.auth.ban.until" />
    <FlashMessage />

    <main id="main" tabindex="-1" class="wrap flex-1 outline-none">
        <slot />
    </main>

    <SiteFooter />
</template>
