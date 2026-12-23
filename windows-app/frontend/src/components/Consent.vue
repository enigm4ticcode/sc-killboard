<script setup lang="ts">
import { useAction, useApp } from '../app';
import { t } from '../text';

/** The question before everything else. The app reads and sends nothing until the answer is yes, and ends when it is no. */
const { state } = useApp();
const { busy, failure, run } = useAction();
const POINTS = ['reads', 'public', 'risk', 'age'] as const;
</script>

<template>
    <section class="block">
        <h1>{{ t(state.terms.changed ? 'consent.title_changed' : 'consent.title') }}</h1>
        <p>{{ t('consent.text') }}</p>
        <ul class="points">
            <li v-for="point in POINTS" :key="point">{{ t(`consent.${point}`) }}</li>
        </ul>
        <p><button type="button" class="link" @click="run('OpenPage', 'terms')">{{ t('consent.read') }}</button></p>
        <!-- Always in view, also in a window that is too small for the text. -->
        <div class="answer">
            <p>{{ t('consent.statement') }}</p>
            <p class="actions">
                <button type="button" class="main" :disabled="busy" @click="run('AgreeToTerms')">{{ t('consent.yes') }}</button>
                <button type="button" class="link" :disabled="busy" @click="run('DeclineTerms')">{{ t('consent.no') }}</button>
            </p>
            <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
        </div>
    </section>
</template>
