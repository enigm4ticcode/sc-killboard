<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import AgreeToTerms from '@/components/AgreeToTerms.vue';
import PageHead from '@/components/PageHead.vue';
import { keepDraft, readDraft } from '@/composables/useDraft';
import { useText } from '@/composables/useText';

const props = defineProps<{
    /** The page they came from, or null when that is not known. */
    page: string | null;
    signInWorks: boolean;
    maxLength: number;
    sent: boolean;
}>();
const site = usePage();
const { t } = useText();
const kinds = ['bug', 'idea'] as const;
const form = useForm<{ kind: (typeof kinds)[number]; text: string; page: string | null }>({ kind: 'bug', text: '', page: props.page });
const signIn = computed(() => (props.page ? `/feedback/sign-in?page=${encodeURIComponent(props.page)}` : '/feedback/sign-in'));
const error = computed(() => form.errors.text ?? form.errors.kind);
const title = ref<HTMLElement | null>(null);

/** Signed out with something written: here since they came, or since the form was refused. */
const draftKept = computed(() => !site.props.auth && form.text.trim() !== '');

function restore(): void {
    const draft = readDraft();

    if (draft) {
        form.kind = kinds.find((kind) => kind === draft.kind) ?? 'bug';
        form.text = draft.text;
    }
}

function keep(): void {
    keepDraft({ kind: form.kind, text: form.text });
}

/** The page has turned into another one at the same address, so nothing else says so to somebody who cannot see it. */
async function arrive(): Promise<void> {
    // No form.reset(): once a form was sent, that brings back what was sent.
    form.kind = 'bug';
    form.text = '';
    keep();
    await nextTick();
    title.value?.focus({ preventScroll: true });
}

watch(() => [form.kind, form.text], keep);
watch(() => props.sent, arrive);
onMounted(() => (props.sent ? arrive() : restore()));
</script>

<template>
    <PageHead :title="t('feedback.title')" noindex />
    <div class="page-head"><h1 ref="title" tabindex="-1" class="outline-none">{{ sent ? t('feedback.sent_title') : t('feedback.title') }}</h1></div>
    <div class="panel max-w-[46rem]">
        <template v-if="sent">
            <p class="text-lg">{{ t('feedback.sent_text') }}</p>
            <p class="mt-6 flex flex-wrap items-center gap-x-6 gap-y-3">
                <Link :href="page ?? '/'" class="btn">{{ t('feedback.back') }}</Link>
                <Link :href="page ? `/feedback?page=${encodeURIComponent(page)}` : '/feedback'" preserve-state class="link">{{ t('feedback.another') }}</Link>
            </p>
        </template>
        <template v-else-if="!site.props.auth">
            <p class="text-lg">{{ t('feedback.text') }}</p>
            <template v-if="signInWorks">
                <p class="mt-3" :class="{ 'font-semibold': draftKept }">{{ t(draftKept ? 'feedback.draft_kept' : 'feedback.sign_in') }}</p>
                <!-- Away to Discord, so no visit of Inertia. -->
                <a :href="signIn" class="btn mt-6">{{ t('sign_in.button') }}</a>
                <AgreeToTerms by="signing_in" class="mt-4" />
            </template>
            <p v-else class="mt-3">{{ t('sign_in.not_configured') }}</p>
        </template>
        <p v-else-if="site.props.auth.ban" class="text-lg">{{ t('flash.banned') }}</p>
        <form v-else @submit.prevent="form.post('/feedback')">
            <p class="mb-6 text-lg">{{ t('feedback.text') }}</p>
            <fieldset>
                <legend class="mb-2.5 font-semibold">{{ t('feedback.kind') }}</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label v-for="kind in kinds" :key="kind" class="field flex min-h-12 cursor-pointer items-center gap-3 has-[:checked]:bg-hull-2 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-arc">
                        <input v-model="form.kind" type="radio" name="kind" :value="kind" class="size-5 shrink-0 accent-arc" />
                        {{ t(`feedback.${kind}`) }}
                    </label>
                </div>
            </fieldset>
            <label class="mt-6 grid gap-2">
                <span class="font-semibold">{{ t(`feedback.${form.kind}_label`) }}</span>
                <textarea
                    v-model="form.text"
                    required
                    rows="7"
                    :maxlength="maxLength"
                    class="field h-auto py-3"
                    :aria-invalid="error ? true : undefined"
                    :aria-describedby="error ? 'feedback-error' : undefined"
                ></textarea>
            </label>
            <p v-if="error" id="feedback-error" class="mt-2 font-semibold text-loss" role="alert">{{ error }}</p>
            <button type="submit" class="btn mt-5" :disabled="form.processing">{{ t(form.processing ? 'feedback.sending' : 'feedback.send') }}</button>
            <p class="mt-5 text-[0.9375rem] text-ink-2">{{ t('feedback.along') }}</p>
        </form>
    </div>
</template>
