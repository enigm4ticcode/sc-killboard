<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import BiggestShips from '@/components/BiggestShips.vue';
import LongName from '@/components/LongName.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RankList from '@/components/RankList.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { faceOf } from '@/composables/useFace';
import { organizationLossRanks, organizationRanks, placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Board, Kill, OrganizationLosses, Period, RankedOrganization, RankedPilot, RankedPlace, ShipCount } from '@/types/models';

const props = defineProps<{
    board: Board;
    period: Period;
    pilots: RankedPilot[];
    organizations: RankedOrganization[];
    organizationLosses: OrganizationLosses[];
    ships: ShipCount[];
    places: RankedPlace[];
    biggest: Kill[];
    /** Whether the other board has any pilot in this period. */
    other: boolean;
}>();
const { t, n, number } = useText();
const boards: Board[] = ['unconfirmed', 'confirmed'];
const periods: Period[] = ['week', 'month', 'all'];
const otherBoard = computed<Board>(() => (props.board === 'confirmed' ? 'unconfirmed' : 'confirmed'));

/** The shortest address of a board: what it shows without being asked is left out. */
function address(board: Board, period: Period): string {
    const query = [...(board === 'confirmed' ? ['kills=confirmed'] : []), ...(period === 'week' ? [] : [`period=${period}`])];

    return ['/leaderboards', ...(query.length ? [query.join('&')] : [])].join('?');
}
</script>

<template>
    <PageHead :title="t(`head.leaderboards.${board}_title`)" :description="t(`head.leaderboards.${board}_description`)" :path="address(board, 'week')" />
    <div class="page-head">
        <h1>{{ t('leaderboards.title') }}</h1>
        <nav class="tabs" :aria-label="t('leaderboards.kind')">
            <Link
                v-for="choice in boards"
                :key="choice"
                :href="address(choice, period)"
                :aria-current="board === choice ? 'page' : undefined"
                class="text-base sm:text-lg"
                preserve-scroll
                preserve-state
                >{{ t(`leaderboards.${choice}`) }}</Link
            >
        </nav>
    </div>
    <div class="mb-6 flex flex-wrap items-center justify-between gap-x-8 gap-y-4">
        <p class="shade max-w-[44rem]">{{ t(`leaderboards.${board}_note`) }} <Link href="/how-kills-count" class="link">{{ t('nav.how') }}</Link></p>
        <nav class="tabs" :aria-label="t('leaderboards.period')">
            <Link
                v-for="choice in periods"
                :key="choice"
                :href="address(board, choice)"
                :aria-current="period === choice ? 'page' : undefined"
                preserve-scroll
                preserve-state
                >{{ t(`period.${choice}`) }}</Link
            >
        </nav>
    </div>
    <template v-if="pilots.length">
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
            <section class="panel">
                <h2 class="mb-3">{{ t('leaderboards.pilots') }}</h2>
                <!-- A row has one line where this list has the room for it, however wide the screen is. -->
                <ol class="@container/ranks">
                    <li
                        v-for="(row, index) in pilots"
                        :key="row.pilot.name"
                        class="grid grid-cols-[1.5rem_3rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 border-t border-seam py-3 first:border-t-0 last:pb-0 @[44rem]/ranks:grid-cols-[2rem_3.5rem_minmax(0,1fr)_auto_4.75rem]"
                    >
                        <span class="display text-xl text-ink-2">{{ index + 1 }}</span>
                        <Portrait :name="row.pilot.name" :image="faceOf(row.pilot)" class="size-12 text-2xl @[44rem]/ranks:size-14" />
                        <!-- A long name gets smaller type before it is cut: in the full size a narrow phone kept ten letters of it. -->
                        <span class="@container min-w-0 leading-tight">
                            <Link :href="row.pilot.url" class="tap-up block text-lg leading-tight [--floor:0.8em] hover:underline @[44rem]/ranks:text-xl"><LongName :name="row.pilot.name" fit /></Link>
                            <Link v-if="row.pilot.organization" :href="row.pilot.organization.url" class="tap-down mt-0.5 block text-[0.9375rem] text-ink-2 hover:text-ink hover:underline"
                                ><LongName :name="row.pilot.organization.name" class="font-normal"
                            /></Link>
                        </span>
                        <span class="display text-right text-2xl whitespace-nowrap text-kill @[44rem]/ranks:order-last"
                            ><span aria-hidden="true">{{ number(row.kills) }}</span><span class="sr-only">{{ n('kills', row.kills) }}</span></span
                        >
                        <!-- What they destroyed most. -->
                        <ul class="col-span-3 col-start-2 flex flex-wrap gap-x-3.5 gap-y-2 @[44rem]/ranks:col-auto @[44rem]/ranks:grid @[44rem]/ranks:w-[18rem] @[44rem]/ranks:grid-cols-3 @[44rem]/ranks:gap-x-1">
                            <li v-for="{ ship, count } in row.marks.slice(0, 3)" :key="ship.id" class="flex items-center gap-1.5">
                                <Link :href="ship.url" :title="ship.name" :aria-label="ship.name"><ShipPicture :ship="ship" class="mark cut h-8 w-14 [--cut:0.5rem]" /></Link>
                                <span class="display whitespace-nowrap text-ink-2">{{ number(count) }}</span>
                            </li>
                        </ul>
                    </li>
                </ol>
            </section>
            <div class="side-lists">
                <RankList :title="t('leaderboards.ships')" :rows="shipRanks(ships)" losses :max="5" />
                <RankList :title="t('leaderboards.places')" :rows="placeRanks(places)" :max="5" />
            </div>
        </div>
        <!-- Side by side, as wide as the page: kills and lost ships of the same organizations are read against each other. -->
        <!-- An empty list leaves no element. The other one then takes the whole row: beside it half the page was blank. -->
        <div v-if="organizations.length || organizationLosses.length" class="mt-6 grid items-start gap-6 min-[44rem]:grid-cols-2 [&>:only-child]:col-span-full">
            <RankList :title="t('leaderboards.organizations')" :rows="organizationRanks(organizations)" :wide="!organizationLosses.length" />
            <RankList :title="t('leaderboards.organization_losses')" :rows="organizationLossRanks(organizationLosses)" losses :wide="!organizations.length" />
        </div>
        <section v-if="biggest.length" class="mt-6">
            <h2 class="shade mb-2.5">{{ t('leaderboards.biggest') }}</h2>
            <BiggestShips :kills="biggest" />
        </section>
        <!-- Under everything it is about, on a phone too. As wide as one of the two lists above, so that its lines stay short. -->
        <p class="panel mt-6 py-4 text-ink-2 [--cut:1rem] lg:max-w-[calc(50%-0.75rem)]">{{ t('leaderboards.note') }}</p>
    </template>
    <div v-else class="panel max-w-[40rem]">
        <p>{{ t(`leaderboards.${board}_empty`) }}</p>
        <p v-if="other" class="mt-5"><Link :href="address(otherBoard, period)" class="btn-quiet">{{ t(`leaderboards.show_${otherBoard}`) }}</Link></p>
        <p v-else-if="period !== 'all'" class="mt-5"><Link :href="address(board, 'all')" class="btn-quiet">{{ t('leaderboards.show_all') }}</Link></p>
    </div>
</template>
