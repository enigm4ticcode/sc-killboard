<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import KillSentence from '@/components/KillSentence.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import type { JudgedKill } from '@/types/admin';

/** Kills on an admin page, one to a row, with the server's word for why one is suspicious. */
defineProps<{
    kills: JudgedKill[];
    /** The account these are the kills of, so that the page of a kill leads back to it. */
    from?: string;
}>();
const { t } = useText();
</script>

<template>
    <ul>
        <li v-for="{ kill, why } in kills" :key="kill.id" class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t border-seam py-3 first:border-t-0">
            <span class="min-w-0 wrap-anywhere">
                <Link :href="`/admin/kills/${kill.id}${from ? `?from=${from}` : ''}`" class="link font-semibold">{{ t('admin.kill.title', { number: kill.id }) }}</Link>
                <span class="ml-3"><KillSentence :kill="kill" /></span>
            </span>
            <span class="flex flex-wrap gap-x-5 text-ink-2">
                <strong v-if="why" class="text-loss">{{ why }}</strong>
                <span v-if="kill.testServer">{{ kill.testServer }}</span>
                <span>{{ t(kill.confirmed ? 'admin.kill.confirmed' : 'kill.unconfirmed') }}</span>
                <TimeAgo :at="kill.destroyedAt" />
            </span>
        </li>
    </ul>
</template>
