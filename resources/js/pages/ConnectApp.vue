<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import PageHead from '@/components/PageHead.vue';
import { useText } from '@/composables/useText';

const props = defineProps<{ state: 'ask' | 'missing' | 'expired' | 'connected'; code: string | null; deviceName: string | null }>();
const { t } = useText();
const form = useForm({ code: props.code ?? '' });
</script>

<template>
    <PageHead :title="t('connect.title')" />
    <div class="panel mt-10 max-w-[38rem] md:mt-16">
        <template v-if="state === 'ask'">
            <h1>{{ t('connect.ask_title') }}</h1>
            <p class="mt-5 text-lg">{{ t('connect.compare') }}</p>
            <p class="display my-5 text-[clamp(2.75rem,12vw,4.5rem)] leading-none font-bold whitespace-nowrap text-arc-2">{{ code }}</p>
            <p v-if="deviceName" class="text-ink-2">{{ t('connect.device', { name: deviceName }) }}</p>
            <form class="mt-6" @submit.prevent="form.post('/connect')">
                <button type="submit" class="btn" :disabled="form.processing">{{ t('connect.button') }}</button>
            </form>
            <p class="mt-6 text-ink-2">{{ t('connect.not_yours') }}</p>
        </template>
        <template v-else-if="state === 'connected'">
            <h1>{{ t('connect.done_title') }}</h1>
            <p class="mt-5 text-lg">{{ t('connect.done_text') }}</p>
        </template>
        <template v-else>
            <h1>{{ t(`connect.${state}_title`) }}</h1>
            <p class="mt-5 text-lg">{{ t(`connect.${state}_text`) }}</p>
            <p v-if="state === 'missing'" class="mt-6"><Link href="/app" class="btn">{{ t('home.get_app') }}</Link></p>
        </template>
    </div>
</template>
