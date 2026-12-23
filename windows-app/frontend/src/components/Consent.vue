<script setup lang="ts">
import { useAction, useApp } from '../app';
import { t } from '../text';

/**
 * The question before everything else. The app reads and sends nothing until the answer is yes, and ends when it is no. A
 * child under 13, as far as Windows knows, is not asked. Never suggest to change the age in Windows: the law forbids it.
 */
const { state } = useApp();
const { busy, failure, run } = useAction();
const POINTS = ['reads', 'public', 'risk', 'age'] as const;
</script>

<template>
    <section v-if="state.terms.asking" class="block">
        <p role="status">{{ t('consent.asking') }}</p>
    </section>
    <section v-else-if="state.terms.age === 'child'" class="block">
        <h1>{{ t('consent.child_title') }}</h1>
        <p>{{ t('consent.child_text') }}</p>
        <p v-if="state.terms.account === 'deleting'" role="status">{{ t('consent.child_deleting') }}</p>
        <template v-if="state.terms.account === 'deleted'">
            <p role="status">{{ t('consent.child_deleted') }}</p>
            <p>
                {{ t('consent.child_kills') }}
                <button type="button" class="link" @click="run('OpenPage', 'legal')">{{ t('settings.legal') }}</button>
            </p>
        </template>
        <template v-if="state.terms.account !== 'deleting'">
            <p>{{ t('consent.child_uninstall') }}</p>
            <p><button type="button" class="main" :disabled="busy" @click="run('DeclineTerms')">{{ t('consent.close') }}</button></p>
        </template>
    </section>
    <section v-else class="block">
        <h1>{{ t(state.terms.changed ? 'consent.title_changed' : 'consent.title') }}</h1>
        <p>{{ t('consent.text') }}</p>
        <ul class="points">
            <li v-for="point in POINTS" :key="point">{{ t(`consent.${point}`) }}</li>
        </ul>
        <p><button type="button" class="link" @click="run('OpenPage', 'terms')">{{ t('consent.read') }}</button></p>
        <!-- Always in view, also in a window that is too small for the text. -->
        <div class="answer">
            <p v-if="state.terms.age === 'minor'"><strong>{{ t('consent.minor') }}</strong></p>
            <p>{{ t('consent.statement') }}</p>
            <p class="actions">
                <button type="button" class="main" :disabled="busy" @click="run('AgreeToTerms')">{{ t('consent.yes') }}</button>
                <button type="button" class="link" :disabled="busy" @click="run('DeclineTerms')">{{ t('consent.no') }}</button>
            </p>
            <p v-if="failure" class="failure" role="alert">{{ failure }}</p>
        </div>
    </section>
</template>
