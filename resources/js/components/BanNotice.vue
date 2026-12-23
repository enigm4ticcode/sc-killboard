<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import RichText from '@/components/RichText.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';

/** On every page for somebody who is banned: that they are, until when, and what to do about a mistake. */
defineProps<{ until: string | null }>();
const page = usePage();
const { t } = useText();
const { left, moment } = useTime();
</script>

<template>
    <section class="wrap mt-5" :aria-label="t('ban.label')">
        <div class="cut border-2 border-loss bg-[rgb(64_10_18/0.92)] px-5 py-4 [--cut:1.25rem]">
            <p class="text-xl font-bold text-loss" data-allow-mismatch>{{ until ? t('ban.until', { time: moment(until), left: left(until) }) : t('ban.forever') }}</p>
            <p class="mt-1.5 max-w-[56rem]">{{ t(until ? 'ban.text_until' : 'ban.text_forever') }}</p>
            <p class="mt-1.5">
                <RichText text="ban.mistake"
                    ><template #contact>{{ page.props.links.contact }}</template></RichText
                >
            </p>
        </div>
    </section>
</template>
