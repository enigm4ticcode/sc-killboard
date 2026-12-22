<script setup lang="ts">
import { computed } from 'vue';
import EntityPage from '@/components/EntityPage.vue';
import PageHead from '@/components/PageHead.vue';
import RankList from '@/components/RankList.vue';
import ScoreLine from '@/components/ScoreLine.vue';
import { pilotRanks, placeRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Kill, KillPage, RankedPilot, RankedPlace, Ship, Side, Tally } from '@/types/models';

const props = defineProps<{ ship: Ship; tally: Tally; pilots: RankedPilot[]; places: RankedPlace[]; feed: KillPage; show: Side }>();
const { t, n, number } = useText();
// When one such ship destroys another, the chosen list decides what it counts as. The address tells the ship and not
// its number: the game has several of some ships, and all of them share one page.
const sideOf = (kill: Kill) => (props.show === 'losses' || (props.show === 'all' && kill.ship.url === props.ship.url) ? 'loss' : 'kill');
const size = computed(() => {
    const { length, beam } = props.ship;

    return length && beam ? t('ship.size', { length: number(length), beam: number(beam) }) : length ? t('ship.length', { length: number(length) }) : null;
});
// For search engines and link previews. Each number has a sentence of its own, so every language can count it right.
const description = computed(() =>
    t('head.ship.description', {
        lost: n('head.ship.lost', props.tally.losses.total, { ship: props.ship.name, confirmed: n('confirmed.losses', props.tally.losses.confirmed) }),
        kills: n('head.ship.kills', props.tally.kills.total, { confirmed: n('confirmed.kills', props.tally.kills.confirmed) }),
    }),
);
</script>

<template>
    <PageHead :title="t('head.ship.title', { ship: ship.name })" :description="description" :image="ship.image?.large" />
    <EntityPage :name="ship.name" :url="ship.url" :feed="feed" :label="t('tabs.label')" :scene="ship" :show="show" :side-of="sideOf" :empty="t(`feed.no_${show}`)">
        <template #facts>
            <span>{{ t(`ship.kind.${ship.kind}`) }}</span>
            <span v-if="ship.manufacturer">{{ ship.manufacturer }}</span>
            <span v-if="size">{{ size }}</span>
        </template>
        <template #numbers><ScoreLine :tally="tally" :kills="n('ship.kills', tally.kills.total)" :losses="n('ship.losses', tally.losses.total)" /></template>
        <template #side>
            <RankList :title="t('ship.pilots')" :rows="pilotRanks(pilots)" />
            <RankList :title="t('ship.places')" :rows="placeRanks(places)" losses />
        </template>
    </EntityPage>
</template>
