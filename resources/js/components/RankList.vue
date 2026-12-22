<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import LongName from '@/components/LongName.vue';
import Portrait from '@/components/Portrait.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import type { Rank } from '@/composables/useRanks';
import { useText } from '@/composables/useText';

/**
 * A short ranking for the side of a page, or for half its width: pilots, organizations, ships or places with their
 * number of kills, or of losses where `losses` is set. How many of the kills are confirmed stands under the name and
 * not beside the number, where it would take room from the name. `note` says what the list counts. A list longer than
 * `max` opens up when asked.
 *
 * A list that has a whole row of the page to itself is `wide`: on a wide screen its rows go down two columns, so
 * that no number is a screen's width away from its name. All its rows are then alike, the first with its line and
 * the last with its space below: the second column begins with a line in any case, and with a shorter last row the
 * browser would make the left column the shorter one.
 */
const props = withDefaults(defineProps<{ title: string; note?: string; rows: Rank[]; losses?: boolean; max?: number; wide?: boolean }>(), { max: 10 });
const { t, n, number } = useText();
const open = ref(false);
const shown = computed(() => (open.value ? props.rows : props.rows.slice(0, props.max)));
</script>

<template>
    <section v-if="rows.length" class="panel">
        <h2>{{ title }}</h2>
        <p v-if="note" class="mt-0.5 text-[0.9375rem] text-ink-2">{{ note }}</p>
        <ol class="mt-2.5" :class="{ 'lg:-mb-2 lg:columns-2 lg:gap-x-6': wide }">
            <li
                v-for="(row, index) in shown"
                :key="row.key"
                class="flex items-center gap-x-3 border-t border-seam py-2 first:border-t-0 last:pb-0"
                :class="{ 'break-inside-avoid lg:first:border-t lg:last:pb-2': wide }"
            >
                <span class="display w-5 shrink-0 text-ink-2">{{ index + 1 }}</span>
                <ShipPicture v-if="row.ship" :ship="row.ship" empty class="cut h-10 w-[4.25rem] shrink-0 [--cut:0.5rem]" />
                <Portrait v-else-if="row.portrait !== undefined" :name="row.name" :image="row.portrait" class="size-10 shrink-0 text-lg [--cut:0.5rem]" />
                <!--
                    A column of its own, so that each link is as wide as its words and as high as its line. The name of a
                    pilot or an organization gets smaller type before it is cut: two pilots could read the same.
                -->
                <span class="@container flex min-w-0 flex-1 flex-col items-start leading-tight">
                    <Link v-if="row.href" :href="row.href" class="tap-up max-w-full [--floor:0.8em] hover:underline"><LongName :name="row.name" :fit="row.portrait !== undefined" /></Link>
                    <LongName v-else :name="row.name" whole />
                    <template v-if="row.note">
                        <Link v-if="row.note.href" :href="row.note.href" class="tap-down mt-0.5 max-w-full text-[0.9063rem] text-ink-2 hover:text-ink hover:underline"
                            ><LongName :name="row.note.name" class="font-normal"
                        /></Link>
                        <LongName v-else :name="row.note.name" whole class="mt-0.5 text-[0.9063rem] font-normal text-ink-2" />
                    </template>
                    <span v-if="row.confirmed !== undefined" class="mt-0.5 text-[0.9063rem] text-ink-2">{{ n('confirmed.kills', row.confirmed) }}</span>
                </span>
                <span class="display shrink-0 text-xl tabular-nums" :class="losses ? 'text-loss' : 'text-kill'"
                    ><span aria-hidden="true">{{ number(row.count) }}</span
                    ><span class="sr-only">{{ n(losses ? 'losses' : 'kills', row.count) }}</span></span
                >
            </li>
        </ol>
        <p v-if="rows.length > max" class="mt-3">
            <button type="button" class="link" :aria-expanded="open" @click="open = !open">{{ open ? t('list.fewer') : t('list.all', { count: rows.length }) }}</button>
        </p>
    </section>
</template>
