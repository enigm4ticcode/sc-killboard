<script setup lang="ts">
import AgreeToTerms from '@/components/AgreeToTerms.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

defineProps<{ configured: boolean }>();
const { t } = useText();
</script>

<template>
    <PageHead :title="t('sign_in.title')" />
    <div class="panel mt-10 max-w-[38rem] md:mt-16">
        <h1>{{ t('sign_in.title') }}</h1>
        <p class="mt-4 text-lg">{{ t('sign_in.text') }}</p>
        <!-- A plain link: Discord's page is not ours, so Inertia cannot load it. -->
        <template v-if="configured">
            <a href="/sign-in/discord" class="btn mt-6">{{ t('sign_in.button') }}</a>
            <AgreeToTerms by="signing_in" class="mt-4" />
        </template>
        <p v-else class="mt-6 font-semibold">{{ t('sign_in.not_configured') }}</p>
        <p class="mt-6 text-ink-2">{{ t('sign_in.privacy') }}</p>
    </div>
</template>
