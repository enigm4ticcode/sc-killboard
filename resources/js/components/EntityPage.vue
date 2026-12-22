<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import KillFeed from '@/components/KillFeed.vue';
import KillScene from '@/components/KillScene.vue';
import LongName from '@/components/LongName.vue';
import { useText } from '@/composables/useText';
import type { Kill, KillPage, Ship, Side } from '@/types/models';

/**
 * The page of one thing: a pilot, an organization, a ship, a place or a star system. All five look and work the
 * same: who or what it is, its numbers, the kill table, and short rankings at the side. Where a kill has two sides
 * (`show` and `sideOf` are given), tabs choose between them and every row is green or red.
 */
const props = defineProps<{
    name: string;
    url: string;
    feed: KillPage;
    label: string;
    scene?: Ship | null;
    show?: Side;
    sideOf?: (kill: Kill) => 'kill' | 'loss';
    empty?: string;
}>();
const { t } = useText();
const SIDES: Side[] = ['all', 'kills', 'losses'];

// Names run from 3 to 60 letters, so the length of the name decides the largest size of the headline.
// A name too wide for the line in that size gets smaller type, down to --floor.
const cap = computed(() => {
    if (props.name.length <= 12) {
        return '[--cap:clamp(2.5rem,6vw,5rem)]';
    }

    return props.name.length <= 20 ? '[--cap:clamp(2.125rem,4.6vw,4rem)]' : '[--cap:clamp(1.75rem,3.2vw,2.75rem)]';
});
</script>

<template>
    <KillScene :ship="scene ?? null">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-4">
            <slot name="portrait" />
            <div class="@container min-w-0 flex-[1_1_16rem]">
                <h1 class="leading-[0.98] [--floor:clamp(1.25rem,2.2vw,2rem)] [&_.display]:font-extrabold" :class="cap"><LongName :name="name" fit whole class="block" /></h1>
                <div class="mt-3 flex flex-wrap items-baseline gap-x-5 gap-y-1 text-lg"><slot name="facts" /></div>
            </div>
        </div>
        <div class="mt-7"><slot name="numbers" /></div>
    </KillScene>

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="panel board" :aria-label="label">
            <nav v-if="show" class="tabs pad pt-4 pb-3" :aria-label="t('tabs.label')">
                <Link
                    v-for="side in SIDES"
                    :key="side"
                    :href="side === 'all' ? url : `${url}?show=${side}`"
                    :aria-current="show === side ? 'page' : undefined"
                    :class="`tab-${side}`"
                    preserve-scroll
                    preserve-state
                    >{{ t(`tabs.${side}`) }}</Link
                >
            </nav>
            <h2 v-else class="pad pt-[1.125rem] pb-2.5">{{ label }}</h2>
            <p v-if="feed.newest" class="pad pt-1 pb-3"><Link :href="feed.newest" class="link font-semibold">{{ t('kills.newest') }}</Link></p>
            <!-- With another list or page the table starts afresh, or its rows would light up as if they had just come in. -->
            <KillFeed :key="`${show}/${feed.data[0]?.id}`" :feed="feed" :label="label" :side-of="sideOf" :empty="empty" :more="sideOf ? t('feed.older_mixed') : undefined" />
        </section>
        <div class="side-lists"><slot name="side" /></div>
    </div>
</template>
