<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import BiggestShips from '@/components/BiggestShips.vue';
import DangerousPlaces from '@/components/DangerousPlaces.vue';
import FleetRow from '@/components/FleetRow.vue';
import HowItWorks from '@/components/HowItWorks.vue';
import KillFeed from '@/components/KillFeed.vue';
import KillPlace from '@/components/KillPlace.vue';
import KillScene from '@/components/KillScene.vue';
import KillTag from '@/components/KillTag.vue';
import PageHead from '@/components/PageHead.vue';
import PilotName from '@/components/PilotName.vue';
import RankList from '@/components/RankList.vue';
import RichText from '@/components/RichText.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import WeekNumbers from '@/components/WeekNumbers.vue';
import { useLive } from '@/composables/useLive';
import { organizationRanks, pilotRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Activity, AppRelease, Board, Kill, KillPage, RankedOrganization, RankedPilot, RankedPlace, ServerStatus, Ship, ShipCount } from '@/types/models';

const props = defineProps<{
    latest: Kill | null;
    feed: KillPage;
    places: RankedPlace[];
    biggest: Kill[];
    activity: Activity;
    top: Record<Board, RankedPilot[]>;
    organizations: Record<Board, RankedOrganization[]>;
    ships: ShipCount[];
    /** Ships to look at while the board is empty: the first one for the top of the page. */
    fleet: Ship[];
    release: AppRelease;
    boardVersion: string;
    servers: ServerStatus;
}>();
const page = usePage();
const { t } = useText();
useLive(() => props.boardVersion, ['latest', 'feed', 'places', 'biggest', 'activity', 'top', 'organizations', 'ships', 'fleet']);
const BOARDS: Board[] = ['unconfirmed', 'confirmed'];

// Who signed in has the app already or knows where it is.
const invite = computed(() => !page.props.auth || !props.latest);

// The largest size of the name. A name too wide for the line in that size gets smaller type, down to --floor.
const nameCap = computed(() => {
    const letters = props.latest?.killer?.name.length ?? 0;

    return letters <= 12 ? '[--cap:clamp(2.75rem,5.4vw,4.75rem)]' : letters <= 18 ? '[--cap:clamp(2.25rem,4.2vw,3.5rem)]' : '[--cap:clamp(1.75rem,3vw,2.5rem)]';
});
</script>

<template>
    <PageHead :title="t('head.home.title')" :description="t('head.home.description')" :image="latest?.ship.image?.large" />

    <KillScene :ship="latest?.ship ?? fleet[0] ?? null">
        <h1 v-if="latest" class="sentence @container text-[1.375rem] leading-snug font-medium md:text-[1.625rem]">
            <RichText :text="latest.victim ? 'home.latest' : 'home.latest_unknown'">
                <template #killer>
                    <span class="mb-2 block leading-[0.95] [--floor:clamp(1.25rem,2.2vw,2rem)] [&_.display]:font-extrabold" :class="nameCap"><PilotName :pilot="latest.killer" side="killer" headline /></span>
                </template>
                <template #victim><PilotName :pilot="latest.victim" side="victim" headline /></template>
                <template #ship
                    ><Link :href="latest.url" class="font-bold text-loss hover:underline">{{ latest.ship.name }}</Link></template
                >
            </RichText>
        </h1>
        <h1 v-else class="max-w-[12ch] text-[clamp(2.875rem,7vw,5.5rem)] leading-[0.98] font-extrabold">{{ t('home.empty_title') }}</h1>
        <p v-if="latest" class="mt-1.5 flex flex-wrap gap-x-4">
            <KillPlace :kill="latest" />
            <TimeAgo :at="latest.destroyedAt" class="tabular-nums" />
            <KillTag :kill="latest" class="self-center" />
        </p>
        <template v-if="invite">
            <p class="mt-5 max-w-[33rem]">{{ t('home.pitch') }}</p>
            <Link v-if="release.url" href="/app" class="btn mt-4">{{ t('home.get_app') }}</Link>
            <p v-else class="mt-4 max-w-[33rem] font-semibold">{{ t('app.not_yet') }}</p>
        </template>
        <template #beside>
            <DangerousPlaces v-if="latest" :places="places" />
            <HowItWorks v-else />
        </template>
    </KillScene>

    <template v-if="latest">
        <section v-if="biggest.length" class="mb-6">
            <h2 class="shade mb-2.5">{{ t('home.biggest') }}</h2>
            <BiggestShips :kills="biggest" />
        </section>

        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <section class="panel board">
                <h2 class="pad pt-[1.125rem] pb-2.5">{{ t('home.feed') }}</h2>
                <KillFeed :feed="feed" :label="t('home.feed')" :more-href="feed.older ? '/kills' : undefined" :more="t('home.all_kills')" />
            </section>
            <div class="side-lists">
                <RankList v-for="board in BOARDS" :key="board" :title="t(`home.top_${board}`)" :note="t(`home.${board}_note`)" :rows="pilotRanks(top[board])" />
                <RankList
                    v-for="board in BOARDS"
                    :key="board"
                    :title="t(`home.organizations_${board}`)"
                    :note="t(`home.${board}_note`)"
                    :rows="organizationRanks(organizations[board])"
                />
                <RankList :title="t('home.ships')" :rows="shipRanks(ships)" losses />
                <WeekNumbers v-if="activity.kills" :activity="activity" />
                <p class="panel py-4 [--cut:1rem]">
                    <Link href="/leaderboards" class="link font-semibold">{{ t('home.all_rankings') }}</Link>
                    <span v-if="servers !== 'unknown'" class="mt-2 block text-ink-2">{{ t(`servers.${servers}`) }}</span>
                </p>
            </div>
        </div>
    </template>
    <section v-else-if="fleet.length > 1">
        <h2 class="shade mb-2.5">{{ t('home.first_ship') }}</h2>
        <FleetRow :ships="fleet.slice(1)" />
    </section>
</template>
