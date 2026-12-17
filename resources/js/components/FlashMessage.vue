<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();
</script>

<template>
    <div aria-live="polite" class="wrap">
        <p v-if="page.props.flash.error" class="panel mt-5 py-4 font-semibold text-loss [--cut:1rem]">{{ t(`flash.${page.props.flash.error}`) }}</p>
        <p v-else-if="page.props.flash.status" class="panel mt-5 py-4 font-semibold [--cut:1rem]">{{ t(`flash.${page.props.flash.status}`) }}</p>
    </div>
</template>
