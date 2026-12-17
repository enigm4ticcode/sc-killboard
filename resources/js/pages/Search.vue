<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LongName from '@/components/LongName.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { useText } from '@/composables/useText';
import type { Organization, Pilot, RankedPlace, Ship } from '@/types/models';

const props = defineProps<{ query: string; pilots: Pilot[]; organizations: Organization[]; ships: Ship[]; places: RankedPlace[] }>();
const { t } = useText();

interface Found {
    key: string;
    name: string;
    href: string | null;
    note: string | null;
    ship?: Ship;
    portrait?: string | null;
}

const groups = computed(() =>
    (
        [
            ['pilots', props.pilots.map((pilot) => ({ key: pilot.name, name: pilot.name, href: pilot.url, note: pilot.organization?.name ?? null, portrait: pilot.avatar }))],
            ['organizations', props.organizations.map((found) => ({ key: found.sid, name: found.name, href: found.url, note: found.sid, portrait: found.icon }))],
            ['ships', props.ships.map((ship) => ({ key: String(ship.id), name: ship.name, href: ship.url, note: ship.manufacturer, ship }))],
            ['places', props.places.map((place) => ({ key: `${place.system}/${place.place}`, name: place.place, href: place.url, note: place.system }))],
        ] as [string, Found[]][]
    ).filter(([, found]) => found.length),
);
</script>

<template>
    <PageHead :title="t('search.title', { query })" />
    <div class="page-head"><h1 class="break-words">{{ t('search.title', { query }) }}</h1></div>
    <p v-if="query.length < 2" class="panel max-w-[40rem]">{{ t('search.too_short') }}</p>
    <p v-else-if="!groups.length" class="panel max-w-[40rem]">{{ t('search.none') }}</p>
    <div v-else class="grid items-start gap-6 md:grid-cols-2">
        <section v-for="[group, found] in groups" :key="group" class="panel">
            <h2 class="mb-2.5">{{ t(`search.${group}`) }}</h2>
            <ul>
                <li v-for="item in found" :key="item.key" class="flex items-center gap-4 border-t border-seam py-2.5 first:border-t-0 last:pb-0">
                    <ShipPicture v-if="item.ship" :ship="item.ship" plain class="cut h-13 w-22 shrink-0" />
                    <Portrait v-else-if="item.portrait !== undefined" :name="item.name" :image="item.portrait" class="size-13 shrink-0 text-2xl" />
                    <span class="min-w-0">
                        <Link v-if="item.href" :href="item.href" class="text-lg leading-tight hover:underline"><LongName :name="item.name" /></Link>
                        <LongName v-else :name="item.name" class="text-lg leading-tight" />
                        <span v-if="item.note" class="block text-[0.9375rem] text-ink-2">{{ item.note }}</span>
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>
