<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import EntityPage from '@/components/EntityPage.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RankList from '@/components/RankList.vue';
import ScoreLine from '@/components/ScoreLine.vue';
import { placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Kill, KillPage, Pilot, RankedPlace, ShipCount, Side, Tally } from '@/types/models';

const props = defineProps<{
    pilot: Pilot;
    tally: Tally;
    marks: ShipCount[];
    flown: ShipCount[];
    places: RankedPlace[];
    feed: KillPage;
    show: Side;
    isViewer: boolean;
}>();
const page = usePage();
const { t, n } = useText();
// For search engines and link previews.
const scores = computed(() => ({
    kills: n('kills', props.tally.kills.total),
    confirmed_kills: n('confirmed.kills', props.tally.kills.confirmed),
    losses: n('losses', props.tally.losses.total),
    confirmed_losses: n('confirmed.losses', props.tally.losses.confirmed),
}));
const sideOf = (kill: Kill) => (kill.killer?.name === props.pilot.name ? 'kill' : 'loss');
</script>

<template>
    <PageHead
        :title="t('head.pilot.title', { pilot: pilot.name })"
        :description="t('head.pilot.description', { pilot: pilot.name, ...scores })"
    />
    <!-- Outside the window: the ship this pilot flies most, of those that have a picture. -->
    <EntityPage
        :name="pilot.name"
        :url="pilot.url"
        :feed="feed"
        :label="t('tabs.label')"
        :scene="flown.find(({ ship }) => ship.image)?.ship"
        :show="show"
        :side-of="sideOf"
        :empty="t(`pilot.no_${show}`, { pilot: pilot.name })"
    >
        <template #portrait><Portrait :name="pilot.name" :image="pilot.avatar" class="size-20 text-4xl md:size-28 md:text-6xl [--cut:1rem]" /></template>
        <template #facts>
            <Link v-if="pilot.organization" :href="pilot.organization.url" class="link">{{ pilot.organization.name }}</Link>
            <span v-if="pilot.verified" class="font-semibold">{{ t('pilot.verified') }}</span>
            <Link v-else-if="isViewer" :href="`/verify?pilot=${pilot.name}`" class="link">{{ t('pilot.verify') }}</Link>
            <Link v-if="page.props.auth?.isAdmin" :href="`/admin?q=${encodeURIComponent(pilot.name)}`" class="link">{{ t('nav.admin') }}</Link>
        </template>
        <template #numbers><ScoreLine :tally="tally" :kills="n('total.kills', tally.kills.total)" :losses="n('total.losses', tally.losses.total)" /></template>
        <template #side>
            <RankList :title="t('pilot.marks')" :rows="shipRanks(marks)" :max="8" />
            <RankList :title="t('pilot.flown')" :rows="shipRanks(flown)" />
            <RankList :title="t('pilot.places')" :rows="placeRanks(places)" />
        </template>
    </EntityPage>
</template>
