<script setup lang="ts">
import { useAction, useApp } from '../app';
import { t } from '../text';

/** Waiting for the person to confirm the code in the browser. */
const { state } = useApp();
const { busy, failure, run } = useAction();
</script>

<template>
    <p>{{ t('connect.compare') }}</p>
    <p class="display code">{{ state.account.link?.code }}</p>
    <p class="second" role="status">{{ t('connect.waiting') }}</p>
    <!-- While a code is good, "Connect" opens its page again. -->
    <button type="button" class="quiet" :disabled="busy" @click="run('Connect')">{{ t('connect.again') }}</button>
    <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
</template>
