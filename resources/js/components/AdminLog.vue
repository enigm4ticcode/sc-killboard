<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { LogLine } from '@/types/admin';

/** Lines of the log, the newest first. */
defineProps<{ entries: LogLine[]; withoutAccount?: boolean }>();
const { t } = useText();
const { exact } = useTime();
</script>

<template>
    <ul>
        <li v-for="entry in entries" :key="entry.id" class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t border-seam py-2.5 first:border-t-0">
            <span class="flex min-w-0 flex-wrap gap-x-4 wrap-anywhere">
                <strong>{{ entry.text }}</strong>
                <Link v-if="!withoutAccount && entry.account" :href="`/admin/accounts/${entry.account}`" class="link">{{
                    entry.accountName ? `${entry.accountName} (${entry.account})` : t('admin.log.account', { number: entry.account })
                }}</Link>
                <span v-if="entry.by" class="text-ink-2">{{ t('admin.log.by', { name: entry.by }) }}</span>
            </span>
            <time :datetime="entry.at" class="text-ink-2" data-allow-mismatch>{{ exact(entry.at) }}</time>
        </li>
    </ul>
</template>
