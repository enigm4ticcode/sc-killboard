<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { nextTick, ref, useTemplateRef } from 'vue';
import AgreeToTerms from '@/components/AgreeToTerms.vue';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';
import { forgetDraft } from '@/composables/useDraft';

/**
 * The question everybody answers once before they use an account, and again when the terms change: the points that matter
 * most, the full terms behind a link, and yes or no. Somebody new has no account until they say yes.
 */
const props = defineProps<{
    /** The date of the terms on this page. The answer names it, so that it is clear what somebody agreed to. */
    version: string;
    state: 'new' | 'changed' | 'asked';
    /** Whether others have their kills posted in this player's channels, which end with the account. */
    hasGuests: boolean;
}>();
const page = usePage();
const { t } = useText();
const POINTS = ['reads', 'public', 'risk', 'age'];
const answer = useForm({ version: props.version });
const busy = ref(false);

/** For whoever uses this browser next, as on the account page. */
function leaveNothing(): void {
    router.clearHistory();
    forgetDraft();
}
function leave(address: string): void {
    router.delete(address, { onStart: () => (busy.value = true), onSuccess: leaveNothing, onFinish: () => (busy.value = false) });
}

const deleting = ref(false);
const question = useTemplateRef<HTMLElement>('question');
async function askToDelete(): Promise<void> {
    deleting.value = true;
    await nextTick();
    question.value?.focus();
}
</script>

<template>
    <PageHead :title="t('agree.title')" noindex />
    <div class="panel mt-10 max-w-[46rem] md:mt-16">
        <h1>{{ t(state === 'changed' ? 'agree.title_changed' : 'agree.title') }}</h1>
        <p v-if="state === 'changed'" class="mt-4 text-lg">{{ t('agree.changed') }}</p>
        <p class="mt-4 text-lg">{{ t('agree.text') }}</p>
        <ul class="mt-5 grid list-disc gap-3 pl-5">
            <li v-for="point in POINTS" :key="point">{{ t(`agree.${point}`) }}</li>
        </ul>
        <AgreeToTerms by="statement" class="mt-6 border-t border-seam pt-5" />
        <form class="mt-5 flex flex-wrap items-center gap-x-6 gap-y-3" @submit.prevent="answer.post('/agree')">
            <button type="submit" class="btn" :disabled="answer.processing || busy">{{ t('agree.yes') }}</button>
            <button type="button" class="link" :disabled="answer.processing || busy" @click="leave('/agree')">{{ t('agree.no') }}</button>
        </form>
        <p class="mt-5 text-ink-2">{{ t(state === 'new' ? 'agree.no_new' : 'agree.no_account') }}</p>
        <template v-if="state !== 'new'">
            <button v-if="!deleting" type="button" class="link mt-3" @click="askToDelete">{{ t('agree.delete') }}</button>
            <div v-else class="mt-5 border-t border-seam pt-5">
                <p ref="question" tabindex="-1" class="outline-none">{{ t('account.delete_sure') }} <template v-if="page.props.auth?.ban">{{ t('account.delete_banned') }}</template></p>
                <p v-if="hasGuests" class="mt-3">{{ t('account.delete_channels') }}</p>
                <p class="mt-4 flex flex-wrap items-center gap-4">
                    <button type="button" class="btn-quiet text-loss" :disabled="busy" @click="leave('/account')">{{ t('account.delete_yes') }}</button>
                    <button type="button" class="link" :disabled="busy" @click="deleting = false">{{ t('account.keep_account') }}</button>
                </p>
            </div>
        </template>
    </div>
</template>
