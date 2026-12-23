<script setup lang="ts">
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { AdminBan } from '@/types/admin';

/** Beside a name on the admin pages: that this account is banned, and until when. */
defineProps<{ ban: AdminBan }>();
const { t } = useText();
const { moment } = useTime();
</script>

<template>
    <strong class="text-loss" data-allow-mismatch>{{ ban.until ? t('admin.ban.short_until', { time: moment(ban.until) }) : t('admin.ban.forever') }}</strong>
</template>
