<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ConfirmedNote from '@/components/ConfirmedNote.vue';
import EntityPage from '@/components/EntityPage.vue';
import PageHead from '@/components/PageHead.vue';
import RankList from '@/components/RankList.vue';
import RichText from '@/components/RichText.vue';
import { pilotRanks, placeRanks, shipRanks } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { KillPage, PlaceTally, RankedPilot, RankedPlace, ShipCount } from '@/types/models';

/** One place, or a whole star system when `place` is null. Both come from the kills, so new ones need nothing here. */
const props = defineProps<{
    system: { name: string; url: string };
    place: { name: string; url: string } | null;
    tally: PlaceTally;
    pilots: RankedPilot[];
    ships: ShipCount[];
    places: RankedPlace[];
    feed: KillPage;
}>();
const { t, n } = useText();
const here = computed(() => props.place ?? props.system);
const PERIODS: (keyof PlaceTally)[] = ['day', 'week', 'all'];
// A place and a whole star system are told about in different words.
const head = computed(() => (props.place ? 'head.place' : 'head.system'));
const names = computed(() => ({ place: props.place?.name ?? '', system: props.system.name, confirmed: n('confirmed.kills', props.tally.all.confirmed) }));
</script>

<template>
    <PageHead :title="t(`${head}.title`, names)" :description="n(`${head}.description`, tally.all.total, names)" />
    <EntityPage :name="here.name" :url="here.url" :feed="feed" :label="t('home.feed')">
        <template #facts>
            <span v-if="place"
                ><RichText text="place.in_system"
                    ><template #system
                        ><Link :href="system.url" class="link">{{ system.name }}</Link></template
                    ></RichText
                ></span
            >
            <span v-else>{{ t('place.system') }}</span>
        </template>
        <template #numbers>
            <dl class="flex flex-wrap gap-x-9 gap-y-3">
                <div v-for="period in PERIODS" :key="period" class="flex flex-col-reverse">
                    <dt class="text-ink-2">{{ t(`place.${period}`) }}</dt>
                    <dd>
                        <span class="score text-kill">{{ n('total.kills', tally[period].total) }}</span>
                        <span class="block">{{ n('confirmed.kills', tally[period].confirmed) }}</span>
                    </dd>
                </div>
            </dl>
            <ConfirmedNote class="mt-3" />
        </template>
        <template #side>
            <RankList :title="t('place.places')" :rows="placeRanks(places, false)" />
            <RankList :title="t('place.pilots')" :rows="pilotRanks(pilots)" />
            <RankList :title="t('place.ships')" :rows="shipRanks(ships)" losses />
        </template>
    </EntityPage>
</template>
