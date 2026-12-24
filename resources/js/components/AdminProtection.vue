<script setup lang="ts">
import { computed } from 'vue';
import ConfirmButton from '@/components/ConfirmButton.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { AdminProtection } from '@/types/admin';

/** On the page of an account, for full admins: that its kills and losses appear later, for streamers. */
const props = defineProps<{
    name: string;
    /** Where it is switched on (POST) and off (DELETE). */
    address: string;
    protection: AdminProtection | null;
    delays: string[];
    lengths: string[];
    hasPilots: boolean;
    /** Pilots whose losses the site cannot tell yet. */
    withoutNumber: string[];
}>();
const { t } = useText();
const { left, moment } = useTime();
const choices = computed(() => [
    { name: 'delay', text: t('admin.protection.which_delay'), options: props.delays.map((value) => ({ value, text: t(`admin.delay.${value}`) })) },
    { name: 'length', text: t('admin.protection.length'), options: props.lengths.map((value) => ({ value, text: t(`admin.length.${value}`) })) },
]);
</script>

<template>
    <section class="panel">
        <h2 class="mb-2">{{ t('admin.protection.title') }}</h2>
        <template v-if="protection">
            <p class="text-lg font-semibold" data-allow-mismatch>{{ t('admin.protection.until', { time: moment(protection.until), left: left(protection.until) }) }}</p>
            <p>{{ t('admin.protection.delay', { delay: t(`admin.delay.${protection.delay}`) }) }}</p>
        </template>
        <p v-else class="max-w-[40rem] text-ink-2">{{ t('admin.protection.text') }}</p>
        <p v-if="!hasPilots" class="mt-2 max-w-[40rem]">{{ t('admin.protection.no_pilot') }}</p>
        <p v-else-if="withoutNumber.length" class="mt-2 max-w-[40rem]">{{ t('admin.protection.no_number', { pilots: withoutNumber.join(', ') }) }}</p>
        <div class="mt-4 flex flex-wrap items-start gap-4">
            <ConfirmButton
                v-if="protection"
                key="end"
                :label="t('admin.protection.end')"
                :question="t('admin.protection.end_question', { name })"
                :yes="t('admin.protection.end_yes')"
                :address="address"
            />
            <ConfirmButton
                :key="protection ? 'change' : 'begin'"
                :label="t(protection ? 'admin.protection.change' : 'admin.protection.button')"
                :question="protection ? t('admin.ban.change_question') : t('admin.protection.question', { name })"
                :yes="t(protection ? 'admin.ban.change_yes' : 'admin.protection.yes')"
                :address="address"
                method="post"
                :choices="choices"
            />
        </div>
    </section>
</template>
