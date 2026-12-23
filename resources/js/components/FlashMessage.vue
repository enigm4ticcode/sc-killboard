<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { useText } from '@/composables/useText';
import { trouble } from '@/composables/useTrouble';

const page = usePage();
const { t } = useText();
</script>

<template>
    <div aria-live="polite" class="wrap">
        <p v-if="page.props.flash.error" class="panel mt-5 py-4 font-semibold text-loss [--cut:1rem]">{{ t(`flash.${page.props.flash.error}`, { contact: page.props.links.contact }) }}</p>
        <p v-else-if="page.props.flash.status" class="panel mt-5 py-4 font-semibold [--cut:1rem]">{{ t(`flash.${page.props.flash.status}`) }}</p>
        <!-- At the edge of the window: the page has not changed, and whoever clicked may be far down in it. -->
        <p
            v-if="trouble"
            class="panel fixed inset-x-4 bottom-4 z-40 mx-auto w-fit max-w-[40rem] py-4 font-semibold text-loss [--cut:1rem] [--fill-end:var(--hull)] [--fill:var(--hull)]"
        >
            {{ t('error.no_answer') }}
        </p>
    </div>
</template>
