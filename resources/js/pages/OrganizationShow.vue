<script setup lang="ts">
import { computed } from 'vue';
import EntityPage from '@/components/EntityPage.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RankList from '@/components/RankList.vue';
import RsiLink from '@/components/RsiLink.vue';
import ScoreLine from '@/components/ScoreLine.vue';
import { pilotRanks, placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Kill, KillPage, Organization, RankedPilot, RankedPlace, ShipCount, Side, Tally } from '@/types/models';

const props = defineProps<{
    organization: Organization;
    tally: Tally;
    pilots: RankedPilot[];
    marks: ShipCount[];
    places: RankedPlace[];
    feed: KillPage;
    show: Side;
}>();
const { t, n } = useText();
// For search engines and link previews.
const scores = computed(() => ({
    kills: n('kills', props.tally.kills.total),
    confirmed_kills: n('confirmed.kills', props.tally.kills.confirmed),
    losses: n('losses', props.tally.losses.total),
    confirmed_losses: n('confirmed.losses', props.tally.losses.confirmed),
}));
// When one member destroys another's ship, the chosen list decides what it counts as.
const sideOf = (kill: Kill) =>
    props.show === 'kills' || (props.show === 'all' && kill.killer?.organization?.sid === props.organization.sid) ? 'kill' : 'loss';
// Everybody in the list is in this organization, so its name under each of them would say nothing.
const members = (rows: RankedPilot[]) => pilotRanks(rows).map((row) => ({ ...row, note: null }));
</script>

<template>
    <PageHead
        :title="t('head.organization.title', { name: organization.name })"
        :description="t('head.organization.description', { name: organization.name, sid: organization.sid, ...scores })"
        :image="organization.icon"
        card
    />
    <EntityPage :name="organization.name" :url="organization.url" :feed="feed" :label="t('tabs.label')" :show="show" :side-of="sideOf" :empty="t(`feed.no_${show}`)">
        <template #portrait><Portrait :name="organization.name" :image="organization.icon" class="size-20 text-4xl md:size-28 md:text-6xl [--cut:1rem]" /></template>
        <template #facts>
            <span>{{ t('organization.kind') }}</span>
            <span class="text-ink-2">{{ organization.sid }}</span>
            <RsiLink :organization="organization" />
        </template>
        <template #numbers><ScoreLine :tally="tally" :kills="n('total.kills', tally.kills.total)" :losses="n('total.losses', tally.losses.total)" /></template>
        <template #side>
            <RankList :title="t('organization.pilots')" :rows="members(pilots)" />
            <RankList :title="t('pilot.marks')" :rows="shipRanks(marks)" />
            <RankList :title="t('pilot.places')" :rows="placeRanks(places)" />
        </template>
    </EntityPage>
</template>
