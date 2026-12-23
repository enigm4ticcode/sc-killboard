<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useCopy } from '@/composables/useCopy';
import { useText } from '@/composables/useText';
import type { ChannelGuest, DiscordChannel, EndedChannel, JoinedChannel } from '@/types/models';

/**
 * Where a player's new kills are posted in Discord: the channels they run, with whom they have invited, and those they
 * were invited to. Only one thing is open at a time, whatever the number of channels.
 */
const props = defineProps<{ isSetUp: boolean; channels: DiscordChannel[]; joined: JoinedChannel[]; ended: EndedChannel[]; most: number; hasApp: boolean }>();
const page = usePage();
const { t, n } = useText();
const { state: copyState, copy } = useCopy();
const MAX_LENGTH = 40;

type Task = 'name' | 'name-new' | 'name-first' | 'invite' | 'stop' | 'remove' | 'leave' | 'handover';
const NAMING: Task[] = ['name', 'name-new', 'name-first'];
const asked = ref<{ task: Task; id: number } | null>(newcomer());
/** What is open. Nothing any more when its channel is gone, taken back in another tab for example: every button would be hidden. */
const open = computed(() => (asked.value && [...props.channels, ...props.joined].some((channel) => channel.id === asked.value?.id) ? asked.value : null));
/** The guest somebody is about to send away. */
const leaving = ref<number | null>(null);
/** The guest who is to take a channel over. */
const successor = ref<number | null>(null);
const busy = ref(false);
/** Whether the link that is shown has just taken the place of another one. */
const isNewLink = ref(false);
const box = ref<HTMLElement | null>(null);
const form = useForm({ name: '' });

const isBanned = computed(() => Boolean(page.props.auth?.ban));
const count = computed(() => props.channels.length + props.joined.length);
const hasRoom = computed(() => props.isSetUp && count.value < props.most && !isBanned.value);

/** With a second channel, a number no longer says which is which: the one that was just added asks for its name. */
function newcomer(): { task: Task; id: number } | null {
    const last = props.channels.at(-1);

    return page.props.flash.status === 'discord.added' && props.channels.length > 1 && last && !last.name ? { task: 'name-new', id: last.id } : null;
}

const isOpen = (id: number, ...tasks: Task[]): boolean => open.value?.id === id && tasks.includes(open.value.task);
const offeredTo = (channel: DiscordChannel): ChannelGuest | undefined => channel.guests.find((guest) => guest.offered);
const withPilots = (guest: ChannelGuest): string => (guest.pilots.length ? `${guest.name} (${guest.pilots.join(', ')})` : guest.name);
const nameOf = (channel: DiscordChannel, index: number): string => channel.name ?? t('discord.channel', { number: index + 1 });

/** The pressed button is gone after this, or something new stands below it: the focus goes there, or to the title. */
async function show(task: Task | null, id?: number): Promise<void> {
    if (asked.value?.task === 'name-new' && task !== 'name-new') {
        // Answered or put off. With the browser's "back" the page would ask again.
        router.replaceProp('flash.status', null);
    }

    asked.value = task && id ? { task, id } : null;
    leaving.value = null;
    successor.value = null;
    copyState.value = 'idle';
    isNewLink.value = false;
    await focusOn(`[data-place="${id}"]`);
}

async function askAbout(guest: number | null, place: number): Promise<void> {
    leaving.value = guest;
    await focusOn(`[data-guest="${place}"]`);
}

async function focusOn(place: string): Promise<void> {
    await nextTick();
    (box.value?.querySelector<HTMLElement>(place) ?? box.value?.querySelector<HTMLElement>('h2'))?.focus();
}

// The question for the name may be far down the page.
onMounted(() => {
    if (open.value) {
        show(open.value.task, open.value.id);
    }
});

function editName(channel: DiscordChannel, task: Task = 'name'): void {
    form.clearErrors();
    form.name = channel.name ?? '';
    show(task, channel.id);
}

function saveName(channel: DiscordChannel): void {
    const goesOn = isOpen(channel.id, 'name-first');

    if (!form.name.trim() && (goesOn || channel.invitation)) {
        // The browser takes a space for a name.
        form.setError('name', t('discord.name_needed'));

        return;
    }

    form.patch(`/account/discord/${channel.id}`, { preserveScroll: true, onSuccess: () => (goesOn ? makeLink(channel.id) : show(null, channel.id)) });
}

function invite(channel: DiscordChannel): void {
    if (!channel.name) {
        editName(channel, 'name-first');
    } else if (channel.invitation) {
        show('invite', channel.id);
    } else {
        makeLink(channel.id);
    }
}

function makeLink(id: number): void {
    const link = (): string | null => props.channels.find((channel) => channel.id === id && channel.works && !isBanned.value)?.invitation ?? null;
    const old = link();

    send('post', `/account/discord/${id}/invitation`, async () => {
        await nextTick();
        // None that works when the channel has stopped working or was removed in the meantime, or its player is banned.
        await show(link() ? 'invite' : null, id);
        isNewLink.value = old !== null && link() !== null && link() !== old;
    });
}

async function copyLink(channel: DiscordChannel): Promise<void> {
    await copy(channel.invitation ?? '');

    if (copyState.value === 'failed') {
        // Marked, so that it can be copied with the keyboard or the finger.
        box.value?.querySelector<HTMLInputElement>('input[readonly]')?.select();
    }
}

function send(method: 'post' | 'delete', address: string, after: () => unknown = () => show(null)): void {
    router.visit(address, {
        method,
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onSuccess: () => {
            // Before the focus moves: a locked button cannot take it.
            busy.value = false;

            return after();
        },
        onFinish: () => (busy.value = false),
    });
}

function offer(id: number): void {
    send('post', `/account/discord/${id}/guests/${successor.value}/offer`, async () => {
        await show(null, id);

        // To the sentence that says it is offered, unless that did not work.
        if (props.channels.some((channel) => channel.id === id && offeredTo(channel))) {
            await focusOn(`[data-offer="${id}"]`);
        }
    });
}
</script>

<template>
    <section ref="box" class="panel">
        <h2 class="mb-2 outline-none" tabindex="-1">{{ t('discord.title') }}</h2>
        <p class="mb-4 text-ink-2">{{ t('discord.text', { most }) }}</p>
        <p v-if="count && !hasApp" class="mb-4 font-semibold">{{ t('discord.no_app') }} <Link href="/app" class="link">{{ t('home.get_app') }}</Link></p>
        <ul v-if="ended.length" class="mb-5 grid gap-4">
            <li v-for="channel in ended" :key="`ended-${channel.id}`" class="border-l-2 border-loss pl-4">
                <p class="wrap-anywhere">{{ t(channel.owner ? 'discord.ended_by' : 'discord.ended', { channel: channel.name, name: channel.owner ?? '' }) }}</p>
                <button type="button" class="btn-quiet mt-2.5" :disabled="busy" @click="send('delete', `/account/discord/ended/${channel.id}`)">{{ t('discord.ended_ok') }}</button>
            </li>
        </ul>
        <ul v-if="count" class="mb-5 border-y border-seam">
            <li v-for="(channel, index) in channels" :key="channel.id" class="border-t border-seam py-3.5 first:border-t-0">
                <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                    <div class="min-w-0">
                        <strong class="block text-lg wrap-anywhere">{{ nameOf(channel, index) }}</strong>
                        <span class="flex flex-wrap gap-x-4 text-ink-2">
                            <span>{{ t('discord.added') }} <TimeAgo :at="channel.addedAt" /></span>
                            <button
                                v-if="!isBanned && !isOpen(channel.id, ...NAMING)"
                                type="button"
                                class="link"
                                :data-place="channel.works || open ? undefined : channel.id"
                                @click="editName(channel)"
                            >
                                {{ t(channel.name ? 'discord.rename' : 'discord.name_it') }}
                            </button>
                        </span>
                        <span v-if="channel.guests.length" class="flex flex-wrap gap-x-4">
                            <span>{{ n('discord.guests', channel.guests.length) }}</span>
                            <button v-if="!isBanned && !open && !offeredTo(channel)" type="button" class="link" @click="show('handover', channel.id)">{{ t('discord.handover') }}</button>
                        </span>
                    </div>
                    <div v-if="channel.works && !open" class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <a v-if="channel.url" :href="channel.url" target="_blank" rel="noopener" class="link">{{ t('discord.open') }}</a>
                        <button v-if="!isBanned" type="button" class="link" :data-place="channel.id" :disabled="busy" @click="invite(channel)">{{ t('discord.invite') }}</button>
                        <button type="button" class="btn-quiet" @click="show('stop', channel.id)">{{ t('discord.stop') }}</button>
                    </div>
                </div>

                <p v-if="offeredTo(channel)" tabindex="-1" class="mt-2 max-w-[42rem] outline-none" :data-offer="channel.id">
                    {{ t('discord.offered', { name: offeredTo(channel)?.name ?? '' }) }}
                    <button type="button" class="link" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}/offer`, () => show(null, channel.id))">{{ t('discord.offer_back') }}</button>
                </p>

                <form v-if="isOpen(channel.id, ...NAMING)" class="mt-3" @submit.prevent="saveName(channel)">
                    <p v-if="!isOpen(channel.id, 'name')" id="channel-name-why" class="mb-2.5">{{ t(isOpen(channel.id, 'name-new') ? 'discord.name_new' : 'discord.name_first') }}</p>
                    <label class="grid max-w-[28rem] gap-1.5">
                        <span class="font-semibold">{{ t('discord.name') }}</span>
                        <input
                            v-model="form.name"
                            type="text"
                            class="field"
                            autocomplete="off"
                            :data-place="channel.id"
                            :maxlength="MAX_LENGTH"
                            :required="isOpen(channel.id, 'name-first') || channel.invitation !== null"
                            :aria-invalid="form.errors.name ? true : undefined"
                            :aria-describedby="form.errors.name ? 'channel-name-error' : isOpen(channel.id, 'name') ? undefined : 'channel-name-why'"
                        />
                    </label>
                    <p v-if="form.errors.name" id="channel-name-error" class="mt-2 font-semibold text-loss" role="alert">{{ form.errors.name }}</p>
                    <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <button type="submit" class="btn" :disabled="form.processing || busy">{{ t('discord.name_save') }}</button>
                        <button type="button" class="link" @click="show(null, channel.id)">{{ t('discord.not_now') }}</button>
                    </p>
                </form>

                <div v-else-if="isOpen(channel.id, 'invite') && channel.invitation" class="mt-3">
                    <p tabindex="-1" class="max-w-[42rem] outline-none" :data-place="channel.id">{{ t('discord.invite_text') }}</p>
                    <div class="mt-3 flex flex-wrap items-end gap-3">
                        <label class="grid min-w-0 flex-1 basis-64 gap-1.5">
                            <span class="font-semibold">{{ t('discord.invite_link') }}</span>
                            <input type="text" readonly class="field" :value="channel.invitation" @focus="($event.target as HTMLInputElement).select()" />
                        </label>
                        <button type="button" class="btn" @click="copyLink(channel)">{{ t(copyState === 'copied' ? 'kill.copied' : 'kill.copy') }}</button>
                        <span class="sr-only" aria-live="polite">{{ copyState === 'copied' ? t('kill.copied') : '' }}</span>
                    </div>
                    <p class="mt-2 font-semibold" aria-live="polite">{{ copyState === 'failed' ? t('discord.copy_failed') : isNewLink && copyState === 'idle' ? t('discord.new_link') : '' }}</p>
                    <h3 class="mt-5 font-semibold">{{ t('discord.guests_title') }}</h3>
                    <p v-if="!channel.guests.length" class="text-ink-2">{{ t('discord.guests_none') }}</p>
                    <ul v-else class="max-h-80 overflow-y-auto">
                        <li v-for="guest in channel.guests" :key="guest.id" class="border-t border-seam py-2 first:border-t-0">
                            <span class="flex items-center justify-between gap-x-6">
                                <span class="min-w-0 wrap-anywhere">
                                    {{ guest.name }}
                                    <span v-if="guest.pilots.length" class="block text-[0.9375rem] text-ink-2">{{ t('discord.guest_pilots', { names: guest.pilots.join(', ') }) }}</span>
                                </span>
                                <button v-if="leaving !== guest.id" type="button" class="link shrink-0" :data-guest="guest.id" @click="askAbout(guest.id, guest.id)">
                                    {{ t('discord.guest_remove') }}<span class="sr-only">: {{ guest.name }}</span>
                                </button>
                            </span>
                            <span v-if="leaving === guest.id" class="mt-1 block">
                                <span tabindex="-1" class="block outline-none" :data-guest="guest.id">{{ t('discord.guest_sure', { name: guest.name }) }}</span>
                                <span class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                                    <button
                                        type="button"
                                        class="btn-quiet text-loss"
                                        :disabled="busy"
                                        @click="send('delete', `/account/discord/${channel.id}/guests/${guest.id}`, () => show('invite', channel.id))"
                                    >
                                        {{ t('discord.guest_yes') }}
                                    </button>
                                    <button type="button" class="link" @click="askAbout(null, guest.id)">{{ t('discord.not_now') }}</button>
                                </span>
                            </span>
                        </li>
                    </ul>
                    <p class="mt-5 text-ink-2">
                        <button type="button" class="link" :disabled="busy" @click="makeLink(channel.id)">{{ t('discord.invite_renew') }}</button> {{ t('discord.invite_renew_text') }}
                    </p>
                    <button type="button" class="btn-quiet mt-4" @click="show(null, channel.id)">{{ t('discord.close') }}</button>
                </div>

                <div v-else-if="isOpen(channel.id, 'stop')" class="mt-3">
                    <p tabindex="-1" class="outline-none" :data-place="channel.id">
                        {{ t('discord.stop_sure') }} <template v-if="channel.guests.length">{{ n('discord.stop_guests', channel.guests.length) }}</template>
                    </p>
                    <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}`)">{{ t('discord.stop_yes') }}</button>
                        <button type="button" class="link" @click="show(null, channel.id)">{{ t('discord.keep') }}</button>
                    </p>
                    <p v-if="channel.guests.length && !isBanned && !offeredTo(channel)" class="mt-4 text-ink-2">
                        {{ t('discord.handover_hint') }} <button type="button" class="link" @click="show('handover', channel.id)">{{ t('discord.handover') }}</button>
                    </p>
                </div>

                <form
                    v-else-if="isOpen(channel.id, 'handover') && channel.guests.length"
                    class="mt-3"
                    @submit.prevent="offer(channel.id)"
                >
                    <p tabindex="-1" class="max-w-[42rem] outline-none" :data-place="channel.id">{{ t('discord.handover_text') }}</p>
                    <label class="mt-3 grid max-w-[28rem] gap-1.5">
                        <span class="font-semibold">{{ t('discord.handover_who') }}</span>
                        <select v-model="successor" class="field" required>
                            <option :value="null" disabled>{{ t('discord.handover_pick') }}</option>
                            <option v-for="guest in channel.guests" :key="guest.id" :value="guest.id">{{ withPilots(guest) }}</option>
                        </select>
                    </label>
                    <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <button type="submit" class="btn" :disabled="busy || successor === null">{{ t('discord.handover_yes') }}</button>
                        <button type="button" class="link" @click="show(null, channel.id)">{{ t('discord.not_now') }}</button>
                    </p>
                </form>

                <template v-if="!channel.works">
                    <p class="mt-2 font-semibold text-loss">{{ t(isBanned ? 'discord.gone_banned' : 'discord.gone') }}</p>
                    <template v-if="isOpen(channel.id, 'remove')">
                        <p tabindex="-1" class="mt-3 outline-none" :data-place="channel.id">{{ n(isBanned ? 'discord.stop_guests' : 'discord.remove_guests', channel.guests.length) }}</p>
                        <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                            <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}`)">{{ t('discord.guest_yes') }}</button>
                            <button type="button" class="link" @click="show(null, channel.id)">{{ t('discord.not_now') }}</button>
                        </p>
                    </template>
                    <p v-else-if="!isOpen(channel.id, 'handover')" class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <a v-if="isSetUp && !isBanned" href="/account/discord/choose" class="btn">{{ t('discord.choose_again') }}</a>
                        <!-- Without anybody who has joined, nothing more is lost, so there is nothing to ask. -->
                        <button type="button" class="link" :disabled="busy" @click="channel.guests.length ? show('remove', channel.id) : send('delete', `/account/discord/${channel.id}`)">
                            {{ t('discord.remove') }}
                        </button>
                    </p>
                </template>
            </li>
            <li v-for="channel in joined" :key="`joined-${channel.id}`" class="border-t border-seam py-3.5 first:border-t-0">
                <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                    <div class="min-w-0">
                        <strong class="block text-lg wrap-anywhere">{{ channel.name }}</strong>
                        <span class="text-ink-2 wrap-anywhere">{{ t('discord.run_by', { name: channel.owner }) }}</span>
                    </div>
                    <div v-if="!open" class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <a v-if="channel.url && channel.works" :href="channel.url" target="_blank" rel="noopener" class="link">{{ t('discord.open') }}</a>
                        <button v-if="channel.works" type="button" class="btn-quiet" :data-place="channel.id" @click="show('leave', channel.id)">{{ t('discord.stop') }}</button>
                        <button v-else type="button" class="btn-quiet" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}/visit`)">{{ t('discord.remove') }}</button>
                    </div>
                </div>
                <div v-if="channel.offered && !isBanned && !isOpen(channel.id, 'leave')" class="mt-3 border-l-2 border-seam-2 pl-4">
                    <p class="max-w-[42rem] wrap-anywhere">{{ t('discord.offer_text', { name: channel.owner }) }}</p>
                    <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <button type="button" class="btn" :disabled="busy" @click="send('post', `/account/discord/${channel.id}/visit/offer`, () => show(null, channel.id))">{{ t('discord.offer_yes') }}</button>
                        <button type="button" class="link" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}/visit/offer`, () => show(null, channel.id))">{{ t('discord.offer_no') }}</button>
                    </p>
                </div>
                <div v-if="isOpen(channel.id, 'leave')" class="mt-3">
                    <p tabindex="-1" class="outline-none" :data-place="channel.id">{{ t('discord.leave_sure') }}</p>
                    <p class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
                        <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="send('delete', `/account/discord/${channel.id}/visit`)">{{ t('discord.stop_yes') }}</button>
                        <button type="button" class="link" @click="show(null, channel.id)">{{ t('discord.keep') }}</button>
                    </p>
                </div>
                <p v-if="!channel.works" class="mt-2 font-semibold text-loss">{{ t('discord.gone_joined', { name: channel.owner }) }}</p>
            </li>
        </ul>
        <p v-if="!hasApp && !count">{{ t('discord.needs_app') }}</p>
        <template v-else-if="hasRoom && !open">
            <!-- Away to Discord, so no visit of Inertia. -->
            <a href="/account/discord/choose" :class="count ? 'btn-quiet' : 'btn'">{{ t(count ? 'discord.another' : 'discord.choose') }}</a>
            <p class="mt-3 text-[0.9375rem] text-ink-2">{{ t('discord.hint') }}</p>
        </template>
    </section>
</template>
