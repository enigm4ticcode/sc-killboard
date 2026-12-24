<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useText } from '@/composables/useText';

/** What "confirmed" beside a number means, with the page that explains it. */
const { t } = useText();
</script>

<template>
    <p class="text-ink-2">{{ t('confirmed.note') }} <Link href="/how-kills-count" class="link">{{ t('nav.how') }}</Link></p>
</template>
