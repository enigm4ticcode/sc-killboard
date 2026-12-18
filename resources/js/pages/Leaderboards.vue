<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import BiggestShips from '@/components/BiggestShips.vue';
import LongName from '@/components/LongName.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RankList from '@/components/RankList.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { organizationRanks, placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { Kill, Period, RankedOrganization, RankedPilot, RankedPlace, ShipCount } from '@/types/models';

defineProps<{
    period: Period;
    pilots: RankedPilot[];
    organizations: RankedOrganization[];
    ships: ShipCount[];
    places: RankedPlace[];
    biggest: Kill[];
}>();
const { t, n, number } = useText();
const periods: Period[] = ['week', 'month', 'all'];
</script>

<template>
    <PageHead :title="t('head.leaderboards.title')" :description="t('head.leaderboards.description')" />
    <div class="page-head">
        <h1>{{ t('leaderboards.title') }}</h1>
        <nav class="tabs" :aria-label="t('leaderboards.period')">
            <Link
                v-for="choice in periods"
                :key="choice"
                :href="choice === 'week' ? '/leaderboards' : `/leaderboards?period=${choice}`"
                :aria-current="period === choice ? 'page' : undefined"
                preserve-scroll
                >{{ t(`period.${choice}`) }}</Link
            >
        </nav>
    </div>
    <!-- Places count every reported kill, so there can be places before any pilot has a confirmed kill. -->
    <template v-if="pilots.length || places.length">
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
            <div class="grid gap-6">
                <section class="panel">
                    <h2 class="mb-3">{{ t('leaderboards.pilots') }}</h2>
                    <p v-if="!pilots.length" class="text-ink-2">{{ t('leaderboards.empty') }}</p>
                    <ol v-else>
                        <li
                            v-for="(row, index) in pilots"
                            :key="row.pilot.name"
                            class="grid grid-cols-[1.5rem_3rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 border-t border-seam py-3 first:border-t-0 last:pb-0 md:grid-cols-[2rem_3.5rem_minmax(0,1fr)_auto_4.75rem]"
                        >
                            <span class="display text-xl text-ink-2">{{ index + 1 }}</span>
                            <Portrait :name="row.pilot.name" :image="row.pilot.avatar" class="size-12 text-2xl md:size-14" />
                            <!-- A long name gets smaller type before it is cut: in the full size a narrow phone kept ten letters of it. -->
                            <span class="@container min-w-0 leading-tight">
                                <Link :href="row.pilot.url" class="tap-up block text-lg leading-tight [--floor:0.8em] hover:underline md:text-xl"><LongName :name="row.pilot.name" fit /></Link>
                                <Link v-if="row.pilot.organization" :href="row.pilot.organization.url" class="tap-down mt-0.5 block text-[0.9375rem] text-ink-2 hover:text-ink hover:underline"
                                    ><LongName :name="row.pilot.organization.name" class="font-normal"
                                /></Link>
                            </span>
                            <span class="display text-right text-2xl whitespace-nowrap text-kill md:order-last"
                                ><span aria-hidden="true">{{ number(row.kills) }}</span><span class="sr-only">{{ n('kills', row.kills) }}</span></span
                            >
                            <!-- What they destroyed most. -->
                            <ul class="col-span-3 col-start-2 flex flex-wrap gap-x-3.5 gap-y-2 md:col-auto md:grid md:w-[18rem] md:grid-cols-3 md:gap-x-4">
                                <li v-for="{ ship, count } in row.marks.slice(0, 3)" :key="ship.id" class="flex items-center gap-1.5">
                                    <Link :href="ship.url" :title="ship.name" :aria-label="ship.name"><ShipPicture :ship="ship" class="cut h-8 w-14 [--cut:0.5rem] md:h-9 md:w-16" /></Link>
                                    <span class="display text-ink-2">{{ count }}</span>
                                </li>
                            </ul>
                        </li>
                    </ol>
                </section>
                <section v-if="biggest.length">
                    <h2 class="shade mb-2.5">{{ t('leaderboards.biggest') }}</h2>
                    <BiggestShips :kills="biggest" class="is-narrow" />
                </section>
            </div>
            <div class="side-lists">
                <RankList :title="t('leaderboards.organizations')" :rows="organizationRanks(organizations)" />
                <RankList :title="t('leaderboards.ships')" :rows="shipRanks(ships)" losses :max="5" />
                <RankList :title="t('leaderboards.places')" :rows="placeRanks(places)" :max="5" />
                <p class="panel py-4 text-ink-2 [--cut:1rem]">{{ t('leaderboards.note') }}</p>
            </div>
        </div>
    </template>
    <div v-else class="panel max-w-[40rem]">
        <p>{{ t('leaderboards.empty') }}</p>
        <p v-if="period !== 'all'" class="mt-5"><Link href="/leaderboards?period=all" class="btn-quiet">{{ t('leaderboards.show_all') }}</Link></p>
    </div>
</template>
