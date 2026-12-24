<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AdminHead from '@/components/AdminHead.vue';
import BanLabel from '@/components/BanLabel.vue';
import Portrait from '@/components/Portrait.vue';
import RichText from '@/components/RichText.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { ListedAccount, SuspiciousAccount } from '@/types/admin';

type List = 'all' | 'suspicious' | 'banned' | 'protected' | 'admins';

const props = defineProps<{ isFull: boolean; show: List; search: string | null; accounts: ListedAccount[]; older: string | null; suspicious: SuspiciousAccount[]; missingChannels: string[] }>();
const { t, n } = useText();
const { moment } = useTime();
const lists = computed((): List[] => ['all', 'suspicious', 'banned', ...(props.isFull ? (['protected'] as const) : []), 'admins']);
const looked = ref(props.search ?? '');
let pause: ReturnType<typeof setTimeout> | undefined;

function address(list: List, text = ''): string {
    const query = new URLSearchParams({ ...(list === 'all' ? {} : { show: list }), ...(text === '' ? {} : { q: text }) }).toString();

    return query === '' ? '/admin' : `/admin?${query}`;
}

/** The list follows what is typed. Going back leads to the page before the search, not through every letter of it. */
function look(): void {
    clearTimeout(pause);
    const text = looked.value.trim();

    if (text !== (props.search ?? '')) {
        router.get(address(props.show, text), {}, { preserveState: true, preserveScroll: true, replace: true });
    }
}

watch(looked, () => {
    clearTimeout(pause);
    pause = setTimeout(look, 250);
});
onBeforeUnmount(() => clearTimeout(pause));

const missing = computed(() => t(`admin.users.missing_${props.missingChannels.length === 2 ? 'both' : props.missingChannels[0]}`));
const nobody = computed(() => t(props.search ? (props.show === 'all' ? 'admin.users.no_match' : 'admin.users.no_match_here') : `admin.users.none_${props.show}`));
</script>

<template>
    <AdminHead :title="t('admin.tab.users')" />
    <div class="grid gap-6">
        <p v-if="missingChannels.length" class="panel py-4 [--cut:1rem]">{{ missing }} <Link href="/admin/discord" class="link">{{ t('admin.users.set_up') }}</Link></p>
        <section class="panel">
            <nav class="tabs" :aria-label="t('admin.users.which')">
                <Link v-for="list in lists" :key="list" :href="address(list)" :aria-current="show === list ? 'page' : undefined">{{ t(`admin.users.${list}`) }}</Link>
            </nav>
            <template v-if="show === 'suspicious'">
                <ul v-if="suspicious.length" class="mt-3">
                    <li v-for="row in suspicious" :key="row.key" class="grid gap-x-8 gap-y-1 border-t border-seam py-4 first:border-t-0 last:pb-0 md:grid-cols-[minmax(0,1fr)_auto]">
                        <span class="min-w-0 wrap-anywhere">
                            <Link :href="`/admin/accounts/${row.key}`" class="link text-lg font-semibold">{{ row.name ?? t('admin.deleted_account') }}</Link>
                            <strong v-if="row.isBanned" class="ml-3 text-loss">{{ t('admin.ban.label') }}</strong>
                            <span v-if="row.pilots" class="block text-ink-2">{{ t('admin.users.pilots', { pilots: row.pilots }) }}</span>
                            <span v-for="reason in row.why" :key="reason" class="block text-ink-2">{{ reason }}</span>
                        </span>
                        <span class="md:text-right">
                            <span class="display block text-lg text-loss">{{ n('admin.users.count', row.suspicious) }}</span>
                            <span class="text-ink-2">{{ n('admin.users.of_kills', row.kills) }}</span>
                        </span>
                    </li>
                </ul>
                <p v-else class="mt-5 text-ink-2">{{ nobody }}</p>
            </template>
            <template v-else>
                <form class="mt-5" role="search" @submit.prevent="look">
                    <label class="grid max-w-[32rem] gap-1.5">
                        {{ t('admin.users.search') }}
                        <input v-model="looked" type="search" maxlength="60" autocomplete="off" autocapitalize="off" spellcheck="false" class="field" />
                    </label>
                </form>
                <ul v-if="accounts.length" class="mt-4">
                    <li v-for="account in accounts" :key="account.key" class="flex items-center gap-4 border-t border-seam py-3 first:border-t-0 last:pb-0">
                        <Portrait :name="account.name" :image="account.avatar" class="size-11 shrink-0 text-xl [--cut:0.5rem]" />
                        <span class="min-w-0 flex-1 wrap-anywhere">
                            <Link :href="`/admin/accounts/${account.key}`" class="link font-semibold">{{ account.name }}</Link>
                            <span class="ml-2 whitespace-nowrap text-ink-2">{{ t('admin.users.number', { number: account.number }) }}</span>
                            <strong v-if="account.role" class="ml-3">{{ t(`admin.role.${account.role}`) }}</strong>
                            <BanLabel v-if="account.ban" :ban="account.ban" class="block" />
                            <strong v-if="account.protection" class="block" data-allow-mismatch>{{ t('admin.protection.short_until', { time: moment(account.protection.until) }) }}</strong>
                            <span class="block text-ink-2">{{
                                account.pilots.length ? t('admin.users.pilots', { pilots: account.pilots.map((pilot) => pilot.name).join(', ') }) : t('admin.users.no_pilot')
                            }}</span>
                        </span>
                        <span class="hidden shrink-0 text-ink-2 sm:block"><RichText text="admin.users.joined"><template #time><TimeAgo :at="account.since" /></template></RichText></span>
                    </li>
                </ul>
                <p v-else class="mt-5 text-ink-2" aria-live="polite">{{ nobody }}</p>
                <p v-if="older" class="mt-5"><Link :href="older" class="btn-quiet">{{ t('admin.older') }}</Link></p>
            </template>
        </section>
    </div>
</template>
