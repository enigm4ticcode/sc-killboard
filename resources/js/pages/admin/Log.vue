<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AdminHead from '@/components/AdminHead.vue';
import AdminLog from '@/components/AdminLog.vue';
import { useText } from '@/composables/useText';
import type { LogLine } from '@/types/admin';

const { t } = useText();
defineProps<{ entries: LogLine[]; older: string | null }>();
</script>

<template>
    <AdminHead :title="t('admin.tab.log')" />
    <div class="grid gap-6">
        <section class="panel">
            <AdminLog v-if="entries.length" :entries="entries" />
            <p v-else>{{ t('admin.log.none') }}</p>
        </section>
        <p v-if="older"><Link :href="older" class="btn-quiet">{{ t('admin.older') }}</Link></p>
    </div>
</template>
