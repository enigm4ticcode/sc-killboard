<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();
const current = () => (page.url.startsWith('/search') ? (new URLSearchParams(page.url.split('?')[1]).get('q') ?? '') : '');
const query = ref(current());
watch(() => page.url, () => (query.value = current()));

function submit(): void {
    if (query.value.trim()) {
        router.get('/search', { q: query.value.trim() });
    }
}
</script>

<template>
    <form action="/search" method="get" role="search" @submit.prevent="submit">
        <input
            v-model="query"
            name="q"
            type="search"
            maxlength="64"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            enterkeyhint="search"
            class="field text-base max-sm:[&::-webkit-search-cancel-button]:hidden"
            :placeholder="t('search.placeholder')"
            :aria-label="t('search.placeholder')"
        />
    </form>
</template>
