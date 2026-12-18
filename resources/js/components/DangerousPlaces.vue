<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LongName from '@/components/LongName.vue';
import { systemUrl } from '@/composables/useRanks';
import { useText } from '@/composables/useText';
import type { RankedPlace } from '@/types/models';

/** The places with the most kills in the past day. In the meters every lit cell is one kill. */
const props = defineProps<{ places: RankedPlace[] }>();
const { t, n } = useText();

// Few kills keep low levels, so that a single one does not look like a massacre. A very busy day shares cells.
const CELLS = 30;
const most = computed(() => Math.max(12, ...props.places.map((place) => place.kills)));
const scale = computed(() => Math.min(most.value, CELLS));
const lit = (kills: number) => (most.value > CELLS ? Math.max(1, Math.round((kills / most.value) * CELLS)) : kills);
</script>

<template>
    <section class="panel">
        <h2 class="text-2xl">{{ t('home.dangerous') }}</h2>
        <p class="mt-0.5 text-ink-2">{{ t(places.length ? 'home.dangerous_note' : 'home.dangerous_empty') }}</p>
        <ol v-if="places.length" class="mt-3.5 grid gap-3">
            <li v-for="place in places" :key="`${place.system}/${place.place}`" class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4">
                <p class="flex flex-wrap items-baseline gap-x-2.5 gap-y-1 leading-tight">
                    <Link v-if="place.url" :href="place.url" class="tap max-w-full text-[1.0625rem] hover:underline"><LongName :name="place.place" /></Link>
                    <LongName v-else :name="place.place" whole class="text-[1.0625rem]" />
                    <template v-if="place.system && place.system !== place.place">
                        <Link v-if="systemUrl(place.url)" :href="systemUrl(place.url)!" class="tap max-w-full text-[0.9375rem] text-ink-2 hover:text-ink hover:underline"
                            ><LongName :name="place.system" class="font-normal"
                        /></Link>
                        <LongName v-else :name="place.system" whole class="text-[0.9375rem] font-normal text-ink-2" />
                    </template>
                </p>
                <p class="display text-xl leading-tight whitespace-nowrap text-kill">{{ n('kills', place.kills) }}</p>
                <div aria-hidden="true" class="col-span-2 mt-1 grid h-2 auto-cols-fr grid-flow-col gap-[2px]">
                    <i v-for="cell in scale" :key="cell" :class="cell <= lit(place.kills) ? 'bg-arc' : 'bg-cell'" />
                </div>
            </li>
        </ol>
    </section>
</template>
