<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import EntityPage from '@/components/EntityPage.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RankList from '@/components/RankList.vue';
import RsiLink from '@/components/RsiLink.vue';
import ScoreLine from '@/components/ScoreLine.vue';
import { faceOf } from '@/composables/useFace';
import { placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Kill, KillPage, Pilot, RankedPlace, ShipCount, Side, Tally } from '@/types/models';

const props = defineProps<{
    pilot: Pilot;
    /** Null when no ban hides the pilot's kills. Without a proof the pilot can be somebody else's. */
    ban: { isProven: boolean } | null;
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
// Whoever is banned cannot verify a pilot, so nobody is sent there in vain.
const canBeClaimed = computed(() => props.ban !== null && !props.ban.isProven && !props.isViewer && !page.props.auth?.ban);
const empty = computed(() => {
    if (!props.ban) {
        return t(`pilot.no_${props.show}`, { pilot: props.pilot.name });
    }

    return props.show === 'kills' ? t('pilot.banned_text') : t('pilot.no_losses', { pilot: props.pilot.name });
});
const sideOf = (kill: Kill) => (kill.killer?.name === props.pilot.name ? 'kill' : 'loss');
</script>

<template>
    <PageHead
        :title="t('head.pilot.title', { pilot: pilot.name })"
        :description="t('head.pilot.description', { pilot: pilot.name, ...scores })"
        :image="pilot.avatar"
        card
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
        :empty="empty"
    >
        <template #portrait><Portrait :name="pilot.name" :image="faceOf(pilot)" class="size-20 text-4xl md:size-28 md:text-6xl [--cut:1rem]" /></template>
        <template #facts>
            <span v-if="ban" class="kill-tag is-banned">{{ t('pilot.banned') }}</span>
            <span v-if="pilot.organization" class="flex items-baseline gap-x-2">
                <Link :href="pilot.organization.url" class="link">{{ pilot.organization.name }}</Link>
                <RsiLink :organization="pilot.organization" short />
            </span>
            <RsiLink :pilot="pilot.name" />
            <span v-if="pilot.verified" class="font-semibold">{{ t('pilot.verified') }}</span>
            <Link v-else-if="isViewer && !ban" :href="`/verify?pilot=${pilot.name}`" class="link">{{ t('pilot.verify') }}</Link>
            <Link v-if="page.props.auth?.isAdmin" :href="`/admin?q=${encodeURIComponent(pilot.name)}`" class="link">{{ t('nav.admin') }}</Link>
            <p v-if="ban" class="w-full max-w-[44rem] text-base">
                {{ t(canBeClaimed ? 'pilot.banned_unproven' : 'pilot.banned_text') }}
                <Link v-if="canBeClaimed" :href="`/verify?pilot=${pilot.name}`" class="link">{{ t('pilot.verify') }}</Link>
            </p>
        </template>
        <template #numbers><ScoreLine :tally="tally" :kills="n('total.kills', tally.kills.total)" :losses="n('total.losses', tally.losses.total)" /></template>
        <template #side>
            <RankList :title="t('pilot.marks')" :rows="shipRanks(marks)" :max="8" />
            <RankList :title="t('pilot.flown')" :rows="shipRanks(flown)" />
            <RankList :title="t('pilot.places')" :rows="placeRanks(places)" />
        </template>
    </EntityPage>
</template>
