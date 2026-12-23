<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AgreeToTerms from '@/components/AgreeToTerms.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

/** Where the link leads that a player sent to others: one press, and their own new kills are posted in that channel too. */
const props = defineProps<{
    /** Null when the link does not work, or no longer. */
    invitation: { url: string; channel: string; owner: string } | null;
    /** What stands in the way. "open" when nothing does, except perhaps that they have to sign in first. */
    state: 'gone' | 'open' | 'own' | 'already' | 'too_many' | 'full';
    signInWorks: boolean;
    /** Whether they have connected our app, as far as the site can tell: not of somebody who is not signed in. */
    hasApp: boolean;
}>();
const page = usePage();
const { t } = useText();
const form = useForm({});
const names = computed(() => ({ name: props.invitation?.owner ?? '', channel: props.invitation?.channel ?? '' }));
const title = computed(() => t(props.invitation ? 'join.title' : 'join.gone_title', names.value));
const obstacle = computed(() => {
    if (page.props.auth?.ban) {
        return t('flash.banned');
    }

    const texts = { own: 'join.own', already: 'flash.discord.already', too_many: 'flash.discord.too_many', full: 'join.full' };

    return props.state === 'gone' || props.state === 'open' ? null : t(texts[props.state], names.value);
});
</script>

<template>
    <PageHead :title="title" noindex :description="invitation ? t('join.text', names) : undefined" card />
    <div class="page-head"><h1 class="wrap-anywhere">{{ title }}</h1></div>
    <div class="panel max-w-[46rem]">
        <template v-if="!invitation">
            <p class="text-lg">{{ t('join.gone_text') }}</p>
        </template>
        <template v-else-if="obstacle">
            <p class="text-lg wrap-anywhere">{{ obstacle }}</p>
            <Link href="/account" class="btn mt-6">{{ t('join.account') }}</Link>
        </template>
        <template v-else>
            <p class="text-lg wrap-anywhere">{{ t('join.text', names) }}</p>
            <p class="mt-3 text-ink-2 wrap-anywhere">{{ t('join.more', names) }}</p>
            <p v-if="!hasApp" class="mt-3 text-ink-2">{{ t('join.app') }}</p>
            <button v-if="page.props.auth" type="button" class="btn mt-6" :disabled="form.processing" @click="form.post(invitation.url)">{{ t('join.yes') }}</button>
            <template v-else-if="signInWorks">
                <p class="mt-6">{{ t('join.sign_in') }}</p>
                <!-- Away to Discord, so no visit of Inertia. -->
                <a :href="`${invitation.url}/sign-in`" class="btn mt-3">{{ t('sign_in.button') }}</a>
                <AgreeToTerms by="signing_in" class="mt-4" />
            </template>
            <p v-else class="mt-3">{{ t('sign_in.not_configured') }}</p>
        </template>
    </div>
</template>
