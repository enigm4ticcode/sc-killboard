<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PageHead from '@/components/PageHead.vue';
import StepList from '@/components/StepList.vue';
import { useCopy } from '@/composables/useCopy';
import { useText } from '@/composables/useText';

const props = defineProps<{ pilot: string | null; code: string; profileUrl: string; verified: string[] }>();
const { t } = useText();
const page = usePage();
const form = useForm({ pilot: props.pilot ?? '' });

const { state: copy, copy: copyText } = useCopy();
const copied = ref(false);
const pasted = ref(false);
const current = computed(() => (pasted.value ? 2 : copied.value ? 1 : 0));
const steps = computed(() => [
    { key: 'copy', title: t('verify.step_copy') },
    { key: 'paste', title: t('verify.step_paste') },
    { key: 'check', title: t('verify.step_check') },
]);

async function copyCode(): Promise<void> {
    await copyText(props.code);
    copied.value = copy.value === 'copied';
}
</script>

<template>
    <PageHead :title="t('verify.title')" />
    <div class="shade pt-10 pb-8 md:pt-14">
        <h1>{{ t('verify.title') }}</h1>
        <p class="mt-4 max-w-[40rem] text-lg">{{ t('verify.intro') }}</p>
        <p v-if="verified.length" class="mt-4 max-w-[40rem] font-semibold">{{ t('verify.already', { names: verified.join(', ') }) }}</p>
    </div>
    <p v-if="page.props.auth?.ban" class="panel max-w-[46rem] text-lg">{{ t('flash.banned') }}</p>
    <StepList v-else :steps="steps" :current="current" class="max-w-[46rem]">
        <template #copy>
            <p class="cut mb-5 w-fit max-w-full bg-field px-4 py-3 text-lg font-semibold break-all select-all">{{ code }}</p>
            <p v-if="copy === 'failed'" class="mb-4" role="alert">{{ t('copy.failed') }}</p>
            <!-- One button in both cases, so that it keeps the focus. -->
            <button type="button" class="btn" @click="copy === 'failed' ? (copied = true) : copyCode()">
                {{ t(copy === 'failed' ? 'copy.done_myself' : 'verify.copy') }}
            </button>
        </template>
        <template #paste>
            <p class="mb-4">{{ t('verify.paste_text') }}</p>
            <a :href="profileUrl" target="_blank" rel="noopener" class="btn" @click="pasted = true">{{ t('verify.open_profile') }}</a>
        </template>
        <template #check>
            <!-- Once more: they are on the other page now and come back to read what to do there. -->
            <p class="mb-5">{{ t('verify.paste_text') }}</p>
            <form class="max-w-[26rem]" @submit.prevent="form.post('/verify', { preserveState: true })">
                <label class="grid gap-1.5">
                    {{ t('verify.name') }}
                    <input v-model="form.pilot" required maxlength="60" autocomplete="off" autocapitalize="off" spellcheck="false" class="field" />
                </label>
                <p v-if="form.errors.pilot" class="mt-2 font-semibold text-loss" role="alert">{{ form.errors.pilot }}</p>
                <button type="submit" class="btn mt-4" :disabled="form.processing">{{ form.processing ? t('verify.checking') : t('verify.check') }}</button>
            </form>
            <p class="mt-5 text-ink-2">
                {{ t('verify.need_code') }}
                <button type="button" class="link" @click="((copied = false), (pasted = false))">{{ t('verify.back') }}</button>
            </p>
        </template>
    </StepList>
</template>
