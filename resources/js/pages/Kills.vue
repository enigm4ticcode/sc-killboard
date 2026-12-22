<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import KillFeed from '@/components/KillFeed.vue';
import PageHead from '@/components/PageHead.vue';
import { useLive } from '@/composables/useLive';
import { useText } from '@/composables/useText';
import type { KillPage } from '@/types/models';

const props = defineProps<{
    feed: KillPage;
    systems: string[];
    filters: { system: string | null; ship: string | null };
    boardVersion: string;
    newest: boolean;
}>();
const { t } = useText();
const filtered = computed(() => Boolean(props.filters.system || props.filters.ship));
const title = computed(() => (props.filters.ship ? t('kills.title_ship', { ship: props.filters.ship }) : t('kills.title')));
useLive(() => props.boardVersion, ['feed'], () => props.newest);

function choose(event: Event): void {
    const system = (event.target as HTMLSelectElement).value;
    // With its state kept, the page keeps the focus in the list of systems too.
    router.get('/kills', { ...(system && { system }), ...(props.filters.ship && { ship: props.filters.ship }) }, { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <PageHead :title="t('head.kills.title')" :description="t('head.kills.description')" />
    <div class="page-head">
        <h1>{{ title }}</h1>
        <label v-if="systems.length > 1" class="grid gap-1.5 text-[0.9375rem]">
            {{ t('kills.system') }}
            <select class="field min-w-56" :value="filters.system ?? ''" @change="choose">
                <option value="">{{ t('kills.every_system') }}</option>
                <option v-for="system in systems" :key="system" :value="system">{{ system }}</option>
            </select>
        </label>
    </div>
    <div class="panel board">
        <p v-if="!newest" class="pad pt-4 pb-3"><Link :href="feed.newest ?? '/kills'" class="link font-semibold">{{ t('kills.newest') }}</Link></p>
        <!-- With another choice or page the table starts afresh, or its rows would light up as if they had just come in. -->
        <KillFeed :key="`${filters.system}/${filters.ship}/${newest}`" :feed="feed" :label="title" :empty="filtered ? t('kills.none_match') : undefined" />
        <p v-if="!feed.data.length && filtered" class="pad pt-5"><Link href="/kills" class="btn-quiet">{{ t('kills.show_all') }}</Link></p>
    </div>
</template>
