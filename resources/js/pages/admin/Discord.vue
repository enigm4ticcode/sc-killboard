<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminHead from '@/components/AdminHead.vue';
import ConfirmButton from '@/components/ConfirmButton.vue';
import RichText from '@/components/RichText.vue';
import TimeAgo from '@/components/TimeAgo.vue';
import { useText } from '@/composables/useText';
import type { SiteChannel } from '@/types/admin';

const { t } = useText();
defineProps<{
    canChoose: boolean;
    feedback: SiteChannel | null;
    log: SiteChannel | null;
    /** What a test came to, and of which channel. */
    about: 'feedback' | 'log' | null;
    notice: string | null;
    problem: string | null;
}>();
const form = useForm({ address: '' });
const testing = ref(false);

function test(purpose: 'feedback' | 'log'): void {
    router.post(`/admin/discord/${purpose}/test`, {}, { preserveScroll: true, onStart: () => (testing.value = true), onFinish: () => (testing.value = false) });
}
</script>

<template>
    <AdminHead :title="t('admin.tab.discord')" />
    <div class="grid max-w-[52rem] gap-6">
        <section class="panel">
            <h2>{{ t('admin.tab.feedback') }}</h2>
            <p class="mt-2 text-ink-2">{{ t('admin.discord.feedback_text') }}</p>
            <template v-if="feedback">
                <p v-if="feedback.failure" class="mt-4 font-semibold text-loss">{{ t('admin.discord.stopped') }} {{ feedback.failure }}</p>
                <p v-else class="mt-4 font-semibold"><RichText text="admin.discord.works"><template #time><TimeAgo :at="feedback.since" /></template></RichText> <a v-if="feedback.url" :href="feedback.url" target="_blank" rel="noopener" class="link">{{ t('admin.discord.open') }}</a></p>
                <div class="mt-5 flex flex-wrap items-start gap-4">
                    <button type="button" class="btn-quiet" :disabled="testing" @click="test('feedback')">{{ t('admin.discord.test') }}</button>
                    <ConfirmButton :label="t('admin.discord.stop')" :question="t('admin.discord.feedback_stop')" :yes="t('admin.discord.stop_yes')" address="/admin/discord/feedback" />
                </div>
                <div class="mt-4 font-semibold empty:hidden" aria-live="polite">
                    <p v-if="about === 'feedback' && problem" class="text-loss">{{ problem }}</p>
                    <p v-else-if="about === 'feedback' && notice">{{ notice }}</p>
                </div>
            </template>
            <template v-if="!feedback || (feedback.failure && !feedback.canStay)">
                <ol class="mt-5 grid list-decimal gap-2 pl-6">
                    <li>{{ t('admin.discord.step_forum') }}</li>
                    <li>{{ t('admin.discord.step_webhook') }}</li>
                    <li>{{ t('admin.discord.step_paste') }}</li>
                </ol>
                <form class="mt-5" @submit.prevent="form.post('/admin/discord/feedback', { preserveScroll: true, onSuccess: () => form.reset() })">
                    <label class="grid gap-1.5">
                        {{ t('admin.discord.address') }}
                        <!-- Whoever has it can post there, so it is not shown and no browser remembers it. -->
                        <input v-model="form.address" type="password" required autocomplete="off" spellcheck="false" class="field" placeholder="https://discord.com/api/webhooks/…" />
                    </label>
                    <p v-if="form.errors.address" class="mt-2 font-semibold text-loss" role="alert">{{ form.errors.address }}</p>
                    <button type="submit" class="btn mt-4" :disabled="form.processing">{{ t(form.processing ? 'admin.discord.saving' : 'admin.discord.save') }}</button>
                </form>
            </template>
        </section>
        <section class="panel">
            <h2>{{ t('admin.tab.log') }}</h2>
            <p class="mt-2 text-ink-2">{{ t('admin.discord.log_text') }}</p>
            <template v-if="log">
                <p v-if="log.failure" class="mt-4 font-semibold text-loss">{{ t('admin.discord.stopped') }} {{ log.failure }}</p>
                <p v-else class="mt-4 font-semibold"><RichText text="admin.discord.works"><template #time><TimeAgo :at="log.since" /></template></RichText> <a v-if="log.url" :href="log.url" target="_blank" rel="noopener" class="link">{{ t('admin.discord.open') }}</a></p>
                <div class="mt-5 flex flex-wrap items-start gap-4">
                    <button type="button" class="btn-quiet" :disabled="testing" @click="test('log')">{{ t('admin.discord.test') }}</button>
                    <ConfirmButton :label="t('admin.discord.stop')" :question="t('admin.discord.log_stop')" :yes="t('admin.discord.stop_yes')" address="/admin/discord/log" />
                </div>
                <div class="mt-4 font-semibold empty:hidden" aria-live="polite">
                    <p v-if="about === 'log' && problem" class="text-loss">{{ problem }}</p>
                    <p v-else-if="about === 'log' && notice">{{ notice }}</p>
                </div>
            </template>
            <template v-if="!log || log.failure">
                <a v-if="canChoose" href="/admin/discord/log/choose" class="btn mt-5">{{ t('admin.discord.choose') }}</a>
                <p v-if="canChoose" class="mt-3 text-[0.9375rem] text-ink-2">{{ t('admin.discord.choose_hint') }}</p>
                <p v-else class="mt-4">{{ t('admin.discord.no_sign_in') }}</p>
            </template>
        </section>
    </div>
</template>
