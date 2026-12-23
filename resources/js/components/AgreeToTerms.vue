<script setup lang="ts">
import RichText from '@/components/RichText.vue';
import { useText } from '@/composables/useText';

/** Says beside a button what it has to do with the terms of use. They open in a tab of their own, so that nobody loses their place. */
defineProps<{ by: 'signing_in' | 'downloading' | 'statement' }>();
const { t } = useText();
</script>

<template>
    <p class="max-w-[36rem]">
        <RichText :text="`agree.${by}`"
            ><template #terms
                ><a href="/terms" target="_blank" class="link">{{ t('agree.terms') }}</a></template
            ></RichText
        >
    </p>
</template>
