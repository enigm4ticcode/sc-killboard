<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import KillTable from '@/components/KillTable.vue';
import { useText } from '@/composables/useText';
import type { Kill, KillPage } from '@/types/models';

/** A page of the kill table with the way to the next, older one. */
defineProps<{ feed: KillPage; label: string; sideOf?: (kill: Kill) => 'kill' | 'loss'; empty?: string; moreHref?: string; more?: string }>();
const { t } = useText();
</script>

<template>
    <p v-if="!feed.data.length" class="pad max-w-[38rem] pt-5 text-ink-2">{{ empty ?? t('feed.empty') }}</p>
    <template v-else>
        <KillTable :kills="feed.data" :label="label" :side-of="sideOf" />
        <p v-if="moreHref || feed.older" class="pad pt-5">
            <!-- Search engines need not follow: with every kill the older pages get new addresses. -->
            <Link :href="(moreHref ?? feed.older)!" :rel="moreHref ? undefined : 'nofollow'" class="btn-quiet">{{ more ?? t('feed.older') }}</Link>
        </p>
    </template>
</template>
