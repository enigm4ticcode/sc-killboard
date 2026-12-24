<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import ConfirmedNote from '@/components/ConfirmedNote.vue';
import DiscordChannels from '@/components/DiscordChannels.vue';
import PageHead from '@/components/PageHead.vue';
import LongName from '@/components/LongName.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { forgetDraft } from '@/composables/useDraft';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { ConnectedApp, DiscordChannel, EndedChannel, JoinedChannel, Score } from '@/types/models';

defineProps<{
    /** That their kills and losses appear later, and until when that lasts: "{time}" in the text. */
    protection: { text: string; until: string } | null;
    pilots: { name: string; url: string; verified: boolean; kills: Score }[];
    apps: ConnectedApp[];
    discord: { isSetUp: boolean; channels: DiscordChannel[]; joined: JoinedChannel[]; ended: EndedChannel[]; most: number };
}>();
const page = usePage();
const { t, n } = useText();
const { moment } = useTime();
const panels = ref<HTMLElement | null>(null);
const confirming = ref<string | null>(null);
/** While one of the red buttons is at work, a second press does nothing. */
const busy = ref(false);

/**
 * Opens a question or closes it again (null). The pressed button is gone then, so the focus moves to what took its
 * place: the question, or the button that opens it.
 */
async function ask(about: string | null): Promise<void> {
    const place = about ?? confirming.value;
    confirming.value = about;
    await nextTick();
    panels.value?.querySelector<HTMLElement>(`[data-place="${place}"]`)?.focus();
}

function takeBack(address: string): void {
    router.delete(address, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => {
            busy.value = false;
            confirming.value = null;
        },
    });
}

/** For whoever uses this browser next: "Back" would show them the pages seen so far. */
function leaveNothing(): void {
    router.clearHistory();
    forgetDraft();
}

function deleteAccount(): void {
    router.delete('/account', {
        onStart: () => (busy.value = true),
        onSuccess: leaveNothing,
        onFinish: () => (busy.value = false),
    });
}
</script>

<template>
    <PageHead :title="t('account.title')" />
    <div class="page-head"><h1>{{ t('account.title') }}</h1></div>
    <div ref="panels" class="grid max-w-[50rem] gap-6">
        <section class="panel">
            <h2 class="mb-4">{{ t('account.pilots') }}</h2>
            <ul v-if="pilots.length">
                <li v-for="pilot in pilots" :key="pilot.name" class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t border-seam py-3 first:border-t-0 first:pt-0 last:pb-0">
                    <Link :href="pilot.url" class="max-w-full text-2xl leading-tight hover:underline"><LongName :name="pilot.name" /></Link>
                    <span class="flex flex-wrap items-baseline gap-x-6">
                        <span>
                            <span class="display block text-lg leading-tight text-kill">{{ n('total.kills', pilot.kills.total) }}</span>
                            <span class="block text-[0.9063rem] text-ink-2">{{ n('confirmed.kills', pilot.kills.confirmed) }}</span>
                        </span>
                        <span v-if="pilot.verified" class="font-semibold">{{ t('pilot.verified') }}</span>
                        <Link v-else-if="!page.props.auth?.ban" :href="`/verify?pilot=${pilot.name}`" class="link">{{ t('pilot.verify') }}</Link>
                    </span>
                </li>
            </ul>
            <p v-else class="text-ink-2">{{ t('account.no_pilots') }}</p>
            <p v-if="protection" class="mt-4 border-t border-seam pt-4" data-allow-mismatch>{{ protection.text.replace('{time}', moment(protection.until)) }}</p>
            <ConfirmedNote v-if="pilots.length" class="mt-4 border-t border-seam pt-4" />
        </section>
        <section class="panel">
            <h2 class="mb-4">{{ t('account.apps') }}</h2>
            <ul v-if="apps.length">
                <li v-for="app in apps" :key="app.id" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-t border-seam py-3 first:border-t-0 first:pt-0 last:pb-0">
                    <span>
                        <strong class="block text-lg">{{ app.name }}</strong>
                        <span class="text-ink-2"
                            >{{ t(app.lastUsedAt ? 'account.last_used' : 'account.connected') }} <TimeAgo :at="app.lastUsedAt ?? app.connectedAt"
                        /></span>
                    </span>
                    <button v-if="confirming !== `app-${app.id}`" type="button" class="btn-quiet" :data-place="`app-${app.id}`" @click="ask(`app-${app.id}`)">
                        {{ t('account.disconnect') }}
                    </button>
                    <span v-else class="flex flex-wrap items-center gap-3">
                        <span tabindex="-1" class="outline-none" :data-place="`app-${app.id}`">{{ t('account.disconnect_sure') }}</span>
                        <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="takeBack(`/account/apps/${app.id}`)">{{ t('account.disconnect_yes') }}</button>
                        <button type="button" class="link" @click="ask(null)">{{ t('account.keep') }}</button>
                    </span>
                </li>
            </ul>
            <p v-if="apps.length" class="mt-4 border-t border-seam pt-4 text-ink-2">
                {{ t('app.another_pc') }} <Link href="/app" class="link">{{ t('home.get_app') }}</Link>
            </p>
            <template v-else>
                <p class="mb-4 text-ink-2">{{ t('account.no_apps') }}</p>
                <Link href="/app" class="btn">{{ t('home.get_app') }}</Link>
            </template>
        </section>
        <DiscordChannels v-if="(discord.isSetUp && !page.props.auth?.ban) || discord.channels.length || discord.joined.length || discord.ended.length" v-bind="discord" :has-app="apps.length > 0" />
        <section class="panel">
            <Link v-if="page.props.auth?.isAdmin" href="/admin" class="link mb-6 block w-fit font-semibold">{{ t('nav.admin') }}</Link>
            <Link href="/sign-out" method="post" as="button" class="btn-quiet" @success="leaveNothing">{{ t('account.sign_out') }}</Link>
            <div class="mt-6">
                <button v-if="confirming !== 'account'" type="button" class="link" data-place="account" @click="ask('account')">{{ t('account.delete') }}</button>
                <div v-else class="border-t border-seam pt-5">
                    <p tabindex="-1" class="outline-none" data-place="account">{{ t('account.delete_sure') }} <template v-if="page.props.auth?.ban">{{ t('account.delete_banned') }}</template></p>
                    <p v-if="discord.channels.some((channel) => channel.guests.length)" class="mt-3">{{ t('account.delete_channels') }} <template v-if="!page.props.auth?.ban">{{ t('account.delete_handover') }}</template></p>
                    <p class="mt-4 flex flex-wrap items-center gap-4">
                        <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="deleteAccount">{{ t('account.delete_yes') }}</button>
                        <button type="button" class="link" @click="ask(null)">{{ t('account.keep_account') }}</button>
                    </p>
                </div>
            </div>
        </section>
    </div>
</template>
