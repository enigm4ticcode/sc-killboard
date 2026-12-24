<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AdminHead from '@/components/AdminHead.vue';
import AdminKills from '@/components/AdminKills.vue';
import AdminLog from '@/components/AdminLog.vue';
import AdminProtection from '@/components/AdminProtection.vue';
import ConfirmButton from '@/components/ConfirmButton.vue';
import RichText from '@/components/RichText.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { AdminAccount, AdminPilot, AdminProtection as Protection, Agreement, JudgedKill, LogLine } from '@/types/admin';
import type { ConnectedApp } from '@/types/models';

const props = defineProps<{
    isFull: boolean;
    account: AdminAccount;
    /** How long a ban can last. */
    lengths: string[];
    protection: Protection | null;
    /** How much later the kills of a protected player can appear, and how long that can last. */
    delays: string[];
    protectionLengths: string[];
    withoutNumber: string[];
    pilots: AdminPilot[];
    apps: ConnectedApp[];
    /** When they agreed to which terms of use, newest first. */
    agreements: Agreement[];
    hasAgreed: boolean;
    reports: number;
    alone: number;
    suspiciousCount: number;
    suspicious: JudgedKill[];
    newest: JudgedKill[];
    log: LogLine[];
}>();
const { t, n, number } = useText();
const { left, moment } = useTime();
const address = computed(() => `/admin/accounts/${props.account.key}`);
const name = computed(() => props.account.name ?? '');
const title = computed(() => (props.account.number === null ? t('admin.deleted_account') : `${name.value} (${props.account.number})`));
const gone = computed(() => n('admin.reports.gone', props.alone));
const length = computed(() => ({ name: 'length', text: t('admin.ban.length'), options: props.lengths.map((value) => ({ value, text: t(`admin.length.${value}`) })) }));
</script>

<template>
    <AdminHead :title="title" />
    <div class="grid gap-6">
        <section class="panel">
            <div class="flex flex-wrap items-start gap-5">
                <img v-if="account.avatar" :src="account.avatar" alt="" width="64" height="64" class="cut size-16 shrink-0 bg-hull" />
                <div class="grid min-w-0 flex-1 gap-1">
                    <template v-if="account.ban">
                        <p class="text-lg font-semibold text-loss" data-allow-mismatch>
                            {{ account.ban.until ? t('admin.ban.until', { time: moment(account.ban.until), left: left(account.ban.until) }) : t('admin.ban.forever') }}
                        </p>
                        <p><RichText text="admin.ban.since"><template #time><TimeAgo :at="account.ban.since" /></template></RichText></p>
                        <p v-if="pilots.length">{{ t('admin.ban.hides') }}</p>
                    </template>
                    <p v-if="account.role" class="text-lg font-semibold">{{ t(`admin.account.${account.role}`) }}</p>
                    <p v-if="account.number === null || account.isClosed">{{ t(account.isClosed ? 'admin.account.closed' : 'admin.account.deleted') }}</p>
                    <p v-if="account.since" class="flex flex-wrap gap-x-5">
                        <span><RichText text="admin.account.joined"><template #time><TimeAgo :at="account.since" /></template></RichText></span>
                        <a v-if="account.discordUrl" :href="account.discordUrl" target="_blank" rel="noopener" class="link">{{ t('admin.account.discord') }}</a>
                    </p>
                    <p v-if="account.number !== null">
                        <RichText v-if="pilots.length" text="admin.account.pilots">
                            <template #pilots>
                                <template v-for="(pilot, index) in pilots" :key="pilot.name"
                                    >{{ index ? ', ' : ''
                                    }}<RichText v-if="pilot.verified" text="admin.account.verified"
                                        ><template #pilot><Link :href="pilot.url" class="link">{{ pilot.name }}</Link></template></RichText
                                    ><Link v-else :href="pilot.url" class="link">{{ pilot.name }}</Link></template
                                >
                            </template>
                        </RichText>
                        <template v-else>{{ t('admin.users.no_pilot') }}</template>
                    </p>
                    <p v-for="app in apps" :key="app.id">
                        <RichText text="admin.account.pc"
                            ><template #name>{{ app.name }}</template
                            ><template #time><TimeAgo :at="app.lastUsedAt ?? app.connectedAt" /></template
                        ></RichText>
                    </p>
                    <p v-for="agreement in agreements" :key="agreement.id">
                        <RichText :text="agreement.app === null ? 'admin.account.agreed_site' : 'admin.account.agreed_app'"
                            ><template #version>{{ agreement.version }}</template
                            ><template #app>{{ agreement.app }}</template
                            ><template #time><TimeAgo :at="agreement.at" /></template
                        ></RichText>
                    </p>
                    <p v-if="account.number !== null && !hasAgreed">{{ t('admin.account.not_agreed') }}</p>
                </div>
            </div>
            <div v-if="account.number !== null && !account.role" class="mt-6 flex flex-wrap items-start gap-4 border-t border-seam pt-5">
                <template v-if="account.ban">
                    <ConfirmButton
                        :label="t('admin.ban.take_back')"
                        :question="t('admin.ban.take_back_question', { name })"
                        :yes="t('admin.ban.take_back_yes')"
                        :address="`${address}/ban`"
                    />
                    <ConfirmButton
                        :label="t('admin.ban.change')"
                        :question="t('admin.ban.change_question')"
                        :yes="t('admin.ban.change_yes')"
                        :address="`${address}/ban`"
                        method="post"
                        :choices="[length]"
                    />
                </template>
                <ConfirmButton
                    v-else
                    :label="t('admin.ban.button')"
                    :question="t('admin.ban.question', { name })"
                    :yes="t('admin.ban.yes')"
                    :address="`${address}/ban`"
                    method="post"
                    :choices="[length]"
                    :option="isFull && reports ? { name: 'remove', text: `${t('admin.ban.also_remove', { count: number(reports) })} ${gone}` } : null"
                />
            </div>
        </section>
        <section class="panel">
            <h2 class="mb-1">{{ suspiciousCount ? n('admin.suspicious.title', suspiciousCount) : t('admin.suspicious.none') }}</h2>
            <template v-if="suspiciousCount">
                <p v-if="suspiciousCount > suspicious.length" class="text-ink-2">{{ t('admin.suspicious.newest', { count: suspicious.length }) }}</p>
                <AdminKills :kills="suspicious" :from="account.key" />
                <ConfirmButton
                    v-if="isFull"
                    class="mt-5"
                    :label="n('admin.suspicious.remove', suspiciousCount)"
                    :question="n('admin.suspicious.question', suspiciousCount)"
                    :yes="t('admin.kill.remove_yes')"
                    :address="`${address}/suspicious-kills`"
                />
            </template>
        </section>
        <section class="panel">
            <h2 class="mb-1">{{ t('admin.reports.title') }}</h2>
            <AdminKills v-if="newest.length" :kills="newest" :from="account.key" />
            <p v-else class="mt-2 text-ink-2">{{ t('admin.reports.none') }}</p>
            <ConfirmButton
                v-if="isFull && reports"
                class="mt-5"
                :label="t('admin.reports.take_back', { count: number(reports) })"
                :question="gone"
                :yes="t('admin.reports.yes')"
                :address="`${address}/reports`"
            />
        </section>
        <AdminProtection
            v-if="isFull && account.number !== null && !account.isClosed"
            :name="name"
            :address="`${address}/protection`"
            :protection="protection"
            :delays="delays"
            :lengths="protectionLengths"
            :has-pilots="pilots.length > 0"
            :without-number="withoutNumber"
        />
        <section v-if="isFull && account.number !== null && account.role !== 'full' && !account.ban" class="panel">
            <h2 class="mb-2">{{ t('admin.sub.title') }}</h2>
            <p class="mb-4 text-ink-2">{{ t('admin.sub.text') }}</p>
            <ConfirmButton
                v-if="account.role === 'sub'"
                :label="t('admin.sub.remove')"
                :question="t('admin.sub.remove_question', { name })"
                :yes="t('admin.sub.remove_yes')"
                :address="`${address}/sub-admin`"
            />
            <ConfirmButton
                v-else
                :label="t('admin.sub.make')"
                :question="t('admin.sub.make_question', { name })"
                :yes="t('admin.sub.make_yes')"
                :address="`${address}/sub-admin`"
                method="post"
            />
        </section>
        <section v-if="log.length" class="panel">
            <h2 class="mb-1">{{ t('admin.account.log') }}</h2>
            <AdminLog :entries="log" without-account />
        </section>
    </div>
</template>
