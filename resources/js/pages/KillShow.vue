<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import KillPlace from '@/components/KillPlace.vue';
import KillScene from '@/components/KillScene.vue';
import KillSentence from '@/components/KillSentence.vue';
import KillTable from '@/components/KillTable.vue';
import KillTag from '@/components/KillTag.vue';
import LongName from '@/components/LongName.vue';
import PageHead from '@/components/PageHead.vue';
import Portrait from '@/components/Portrait.vue';
import RichText from '@/components/RichText.vue';
import RsiLink from '@/components/RsiLink.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { useCopy } from '@/composables/useCopy';
import { faceOf } from '@/composables/useFace';
import { fitWidth, twoLines } from '@/composables/useFit';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { Kill, Pilot, Ship } from '@/types/models';

const props = defineProps<{ kill: Kill; alsoToday: Kill[] }>();
const page = usePage();
const { t, n } = useText();
const { exact, ago, day, serverTime } = useTime();

const names = computed(() => ({
    killer: props.kill.killer?.name ?? t('pilot.unknown'),
    ship: props.kill.ship.name,
    victim: props.kill.victim?.name ?? '',
}));
const title = computed(() => t(props.kill.victim ? 'kill.title' : 'kill.sentence_unknown', names.value));
// For search engines and link previews: who, whose ship, where and on which day. The sentence is told in full here;
// the title is a short form of it in some languages, with the victim in brackets.
const description = computed(() =>
    t('head.kill.description', { sentence: t(props.kill.victim ? 'kill.sentence' : 'kill.sentence_unknown', names.value), where: whereAndWhen(day(props.kill.destroyedAt)) }),
);
function whereAndWhen(date: string): string {
    const { place, system } = props.kill;
    const known = place && system && place !== system ? 'near_in' : place ? 'near' : system ? 'in' : 'unknown';

    return t(`head.kill.where.${known}`, { place: place ?? '', system: system ?? '', date });
}
// The card a link to this page becomes in a chat: its title says who destroyed what, and this the rest.
const cardText = computed(() => {
    const who = (pilot: Pilot | null, ship: Ship | null) =>
        [pilot?.name ?? t('pilot.unknown'), pilot?.organization?.name, ship?.name].filter(Boolean).join(' | ');

    return [
        t('head.kill.killer', { who: who(props.kill.killer, props.kill.killerShip) }),
        t('head.kill.victim', { who: who(props.kill.victim, props.kill.ship) }),
        whereAndWhen(serverTime(props.kill.destroyedAt)),
    ].join('\n');
});
/** Not "SelfDestruct": Star Citizen 5.0 writes that for ships that were shot down as well. */
const KNOWN = ['Combat', 'Collision', 'Ejection'];
const how = computed(() => (KNOWN.includes(props.kill.reason) ? t(`reason.${props.kill.reason}`) : null));

interface Party {
    label: string;
    pilot: Pilot | null;
    ship: Ship | null;
    side: 'kill' | 'loss';
}

/**
 * Whether two lines beside the portrait hold the name on a narrow phone, in the smallest type a name gets: twelve
 * em for the longer line. A name longer than that keeps to one line there and is cut; the headline has it whole.
 */
const twoLinesHold = (name: string): boolean => fitWidth(name) * twoLines(name).share <= 12;

const sides = computed<Party[]>(() => [
    { label: 'kill.killer', pilot: props.kill.killer, ship: props.kill.killerShip, side: 'kill' },
    { label: 'kill.victim', pilot: props.kill.victim, ship: props.kill.ship, side: 'loss' },
]);

/** What sets this kill apart from a confirmed one. A test server is reason enough, whatever else is true. */
const notes = computed(() => {
    if (props.kill.testServer) {
        return ['kill.test_server_note'];
    }

    return [...(props.kill.standing === 'suspicious' ? ['kill.suspicious_note'] : []), ...(props.kill.confirmed ? [] : ['kill.unconfirmed_note'])];
});

const address = computed(() => page.props.appUrl + props.kill.url);
const { state: copyState, copy } = useCopy();
</script>

<template>
    <PageHead :title="title" :description="description" :image="kill.ship.image?.large" card :card-text="cardText" />
    <article>
        <KillScene :ship="kill.ship">
            <h1 class="sentence @container text-[clamp(1.625rem,2.9vw,2.25rem)] leading-[1.2] font-medium [--cap:1.3em] md:py-12 [&_.display]:leading-none [&_.display]:font-bold">
                <KillSentence :kill="kill" />
            </h1>
        </KillScene>

        <div class="panel board">
            <div v-if="notes.length" class="pad border-b border-seam py-4">
                <KillTag :kill="kill" />
                <p v-for="note in notes" :key="note" class="mt-2 max-w-[56rem]">
                    <RichText :text="note"
                        ><template #name>{{ kill.testServer }}</template
                        ><template #contact>{{ page.props.links.contact }}</template></RichText
                    >
                </p>
                <p class="mt-2"><Link href="/how-kills-count" class="link">{{ t('nav.how') }}</Link></p>
            </div>
            <div class="grid md:grid-cols-2">
                <section v-for="{ label, pilot, ship, side } in sides" :key="label" class="pad py-5" :class="`side-${side}`">
                    <h2 class="text-base font-medium">{{ t(label) }}</h2>
                    <div class="mt-2.5 flex items-start gap-4">
                        <Portrait :name="pilot?.name ?? '?'" :image="faceOf(pilot)" class="size-20 shrink-0 text-4xl" />
                        <div class="@container min-w-0 flex-1">
                            <!-- The size is the name's own (--cap), not the link's: lines of smaller type would stand too far apart. -->
                            <Link v-if="pilot" :href="pilot.url" class="block leading-tight [--cap:1.5rem] [--floor:1.2rem] hover:underline" :class="side === 'kill' ? 'text-kill' : 'text-loss'"
                                ><LongName :name="pilot.name" fit :whole="twoLinesHold(pilot.name)"
                            /></Link>
                            <span v-else class="block text-xl font-semibold">{{ t('pilot.unknown') }}</span>
                            <p v-if="ship" class="mt-0.5">
                                <RichText text="kill.flying"
                                    ><template #ship
                                        ><Link :href="ship.url" class="link font-semibold">{{ ship.name }}</Link></template
                                    ></RichText
                                >
                            </p>
                            <p v-if="pilot?.organization" class="flex items-baseline gap-x-2">
                                <Link :href="pilot.organization.url" class="link wrap-anywhere">{{ pilot.organization.name }}</Link>
                                <RsiLink :organization="pilot.organization" short />
                            </p>
                            <RsiLink v-if="pilot" :pilot="pilot.name" class="mt-1 inline-block" />
                            <p v-if="!pilot" class="mt-1 max-w-[34rem]">{{ t('kill.unknown_victim_note') }}</p>
                        </div>
                        <ShipPicture v-if="ship" :ship="ship" class="cut hidden h-20 w-36 shrink-0 lg:block" />
                    </div>
                </section>
            </div>
            <dl class="pad grid gap-x-10 gap-y-5 border-t border-seam pt-5 sm:grid-cols-2 lg:grid-cols-[1fr_1.3fr_1fr_1fr]">
                <div>
                    <dt class="text-ink-2">{{ t('kill.place') }}</dt>
                    <dd class="font-semibold"><KillPlace :kill="kill" linked /></dd>
                </div>
                <div>
                    <dt class="text-ink-2">{{ t('kill.time') }}</dt>
                    <dd class="font-semibold">
                        <time :datetime="kill.destroyedAt" data-allow-mismatch>{{ exact(kill.destroyedAt) }}</time>
                        <span class="block font-normal text-ink-2" data-allow-mismatch>{{ ago(kill.destroyedAt) }}</span>
                    </dd>
                </div>
                <div v-if="how">
                    <dt class="text-ink-2">{{ t('kill.how') }}</dt>
                    <dd class="font-semibold">{{ how }}</dd>
                </div>
                <div>
                    <dt class="text-ink-2">{{ t('kill.source') }}</dt>
                    <dd class="font-semibold">{{ n('kill.reports', kill.reports) }}</dd>
                </div>
            </dl>
            <div class="pad pt-6">
                <p v-if="copyState === 'failed'" class="w-fit max-w-full bg-field px-4 py-2.5 break-all select-all">{{ address }}</p>
                <button v-else type="button" class="btn-quiet" @click="copy(address)">{{ copyState === 'copied' ? t('kill.copied') : t('kill.copy') }}</button>
                <span class="sr-only" aria-live="polite">{{ copyState === 'copied' ? t('kill.copied') : '' }}</span>
                <Link v-if="page.props.auth?.isAdmin" :href="`/admin/kills/${kill.id}`" class="link ml-5">{{ t('nav.admin') }}</Link>
            </div>
        </div>
    </article>
    <section v-if="alsoToday.length && kill.killer" class="panel board mt-6">
        <h2 class="@container pad pt-[1.125rem] pb-2.5">
            <RichText text="kill.also"
                ><template #pilot><LongName :name="kill.killer.name" fit whole class="inline-block max-w-full [--floor:1em]" /></template
            ></RichText>
        </h2>
        <KillTable :kills="alsoToday" :label="t('kill.also', { pilot: kill.killer.name })" />
    </section>
</template>
