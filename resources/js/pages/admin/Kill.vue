<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AdminHead from '@/components/AdminHead.vue';
import AdminKills from '@/components/AdminKills.vue';
import ConfirmButton from '@/components/ConfirmButton.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { KillSource } from '@/types/admin';
import type { Kill } from '@/types/models';

const { t } = useText();
const { moment } = useTime();
defineProps<{
    isFull: boolean;
    kill: Kill;
    why: string | null;
    /** Whether everybody can see it on a page of its own. */
    hasPage: boolean;
    /** It has none because its pilot is banned. */
    isHidden: boolean;
    /** It has none yet, because a protected player is part of it. */
    heldUntil: string | null;
    /** The account whose page led here, to go back to when the kill is gone. */
    from: string | null;
    reports: KillSource[];
}>();
</script>

<template>
    <AdminHead :title="t('admin.kill.title', { number: kill.id })" />
    <div class="grid gap-6">
        <section class="panel">
            <AdminKills :kills="[{ kill, why }]" />
            <p v-if="hasPage" class="mt-2"><Link :href="kill.url" class="link">{{ t('admin.kill.see') }}</Link></p>
            <p v-else-if="isHidden" class="mt-2">{{ t('admin.kill.hidden') }}</p>
            <p v-else-if="heldUntil" class="mt-2" data-allow-mismatch>{{ t('admin.kill.held', { time: moment(heldUntil) }) }}</p>
            <ConfirmButton
                v-if="isFull"
                class="mt-5"
                :label="t('admin.kill.remove')"
                :question="t('admin.kill.remove_question')"
                :yes="t('admin.kill.remove_yes')"
                :address="`/admin/kills/${kill.id}${from ? `?from=${from}` : ''}`"
            />
        </section>
        <section class="panel">
            <h2 class="mb-1">{{ t('admin.kill.sources') }}</h2>
            <ul>
                <li v-for="report in reports" :key="report.id" class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t border-seam py-3 first:border-t-0 last:pb-0">
                    <span class="min-w-0 wrap-anywhere">
                        <Link v-if="report.account" :href="`/admin/accounts/${report.account}`" class="link font-semibold">{{ report.name === null ? t('admin.deleted_account') : `${report.name} (${report.account})` }}</Link>
                        <strong v-else>{{ t('admin.deleted_account') }}</strong>
                        <strong v-if="report.isBanned" class="ml-3 text-loss">{{ t('admin.ban.label') }}</strong>
                        <span class="ml-3 text-ink-2">{{ report.from }}</span>
                    </span>
                    <TimeAgo :at="report.at" class="text-ink-2" />
                </li>
            </ul>
        </section>
    </div>
</template>
