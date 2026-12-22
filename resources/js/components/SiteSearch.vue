<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import Portrait from '@/components/Portrait.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { foundGroups, type Found, type FoundKind, type Results } from '@/composables/useFound';
import { useText } from '@/composables/useText';

/**
 * The search box. While somebody types, a list opens under it with the first few pilots, organizations, ships and
 * places of that name, each kind under its own heading. The arrow keys walk through the list, Enter opens the chosen
 * one, and Enter with nothing chosen shows all results, as it does without the list.
 */
const page = usePage();
const { t } = useText();
const id = useId();
const current = () => (page.url.startsWith('/search') ? (new URLSearchParams(page.url.split('?')[1]).get('q') ?? '') : '');
const query = ref(current());

const MIN_LENGTH = 2;
/** Long enough to skip the letters in the middle of a word, short enough to feel immediate. */
const PAUSE = 180;

const box = ref<HTMLInputElement | null>(null);
const results = ref<Results | null>(null);
const listedFor = ref('');
const open = ref(false);
const chosen = ref(-1);
const waiting = ref(false);
const answers = new Map<string, Results>();
let pause: ReturnType<typeof setTimeout> | undefined;
let slow: ReturnType<typeof setTimeout> | undefined;
let question: AbortController | undefined;

interface Option extends Found {
    index: number;
    href: string;
}

/** The kinds with their rows, and every row numbered in the order the arrow keys walk through them. */
const groups = computed(() => {
    let index = 0;

    return (results.value ? foundGroups(results.value, t) : [])
        .map(([kind, found]): [FoundKind, Option[]] => [kind, found.filter((item) => item.href).map((item) => ({ ...item, href: item.href!, index: index++ }))])
        .filter(([, found]) => found.length);
});
const count = computed(() => groups.value.reduce((sum, [, found]) => sum + found.length, 0));
const allHref = computed(() => `/search?q=${encodeURIComponent(listedFor.value)}`);
/** The rows, then the line that leads to all results. */
const hrefs = computed(() => [...groups.value.flatMap(([, found]) => found.map((item) => item.href)), ...(count.value ? [allHref.value] : [])]);
const optionId = (index: number) => `${id}-option-${index}`;

function forget(): void {
    clearTimeout(pause);
    clearTimeout(slow);
    question?.abort();
    waiting.value = false;
}

function close(): void {
    open.value = false;
    chosen.value = -1;
}

/** On the way to another page. The box is in the layout and stays: with the cursor in it, a phone keeps its keyboard open. */
function leave(): void {
    close();
    box.value?.blur();
}

function show(text: string, found: Results): void {
    results.value = found;
    listedFor.value = text;
    chosen.value = -1;
    open.value = true;
}

async function ask(text: string): Promise<void> {
    question = new AbortController();
    // Nothing moves for a moment on a fast connection. On a slow one, the box says that it is looking.
    slow = setTimeout(() => (waiting.value = true), 400);
    let found: Results | null = null;

    try {
        const answer = await fetch(`/search/suggestions?q=${encodeURIComponent(text)}`, { headers: { Accept: 'application/json' }, signal: question.signal });

        if (answer.ok) {
            found = (await answer.json()) as Results;
            answers.set(text, found);
        }
    } catch {
        // Overtaken by the next letter, or offline.
    }

    if (query.value.trim() !== text) {
        return;
    }

    clearTimeout(slow);
    waiting.value = false;

    if (found) {
        show(text, found);
    } else {
        // No answer: without a list, Enter still shows all results.
        results.value = null;
        close();
    }
}

function typed(): void {
    const text = query.value.trim();
    forget();

    if (text.length < MIN_LENGTH) {
        results.value = null;
        close();
    } else if (answers.has(text)) {
        show(text, answers.get(text)!);
    } else {
        pause = setTimeout(() => ask(text), PAUSE);
    }
}

function move(step: number): void {
    if (!results.value || !hrefs.value.length) {
        return;
    }

    if (!open.value) {
        open.value = true;
        return;
    }

    chosen.value = (chosen.value + step + hrefs.value.length + (chosen.value < 0 && step < 0 ? 1 : 0)) % hrefs.value.length;
    nextTick(() => document.getElementById(optionId(chosen.value))?.scrollIntoView({ block: 'nearest' }));
}

function submit(): void {
    const href = open.value ? hrefs.value[chosen.value] : undefined;
    forget();

    if (href) {
        leave();
        router.visit(href);
    } else if (query.value.trim()) {
        leave();
        router.get('/search', { q: query.value.trim() });
    }
}

function escape(event: KeyboardEvent): void {
    // The first Escape closes the list. The next one empties the box, which the browser does by itself.
    if (open.value) {
        event.preventDefault();
        close();
    }
}

function left(event: FocusEvent): void {
    if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) {
        close();
    }
}

watch(
    () => page.url,
    () => {
        forget();
        close();
        // A list from before would miss whoever got their first kill since.
        answers.clear();
        query.value = current();
    },
);
onBeforeUnmount(forget);
</script>

<template>
    <form action="/search" method="get" role="search" class="relative" @submit.prevent="submit" @focusout="left">
        <input
            ref="box"
            v-model="query"
            name="q"
            type="search"
            maxlength="64"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            enterkeyhint="search"
            role="combobox"
            aria-autocomplete="list"
            :aria-expanded="open"
            :aria-controls="`${id}-list`"
            :aria-activedescendant="open && chosen >= 0 ? optionId(chosen) : undefined"
            :aria-busy="waiting"
            class="field text-base max-sm:[&::-webkit-search-cancel-button]:hidden"
            :class="{ looking: waiting }"
            :placeholder="t('search.placeholder')"
            :aria-label="t('search.placeholder')"
            @input="typed"
            @focus="results && listedFor === query.trim() && (open = true)"
            @keydown.down.prevent="move(1)"
            @keydown.up.prevent="move(-1)"
            @keydown.esc="escape"
        />
        <!-- Pressing a row must not take the cursor out of the box: the list would close before the click arrives. -->
        <div v-show="open" :id="`${id}-list`" role="listbox" :aria-label="t('search.suggestions')" class="suggestions" @mousedown.prevent>
            <p v-if="!count" class="px-4 py-3.5 text-ink-2">{{ t('search.nothing') }}</p>
            <template v-else>
                <div v-for="[kind, found] in groups" :key="kind" role="group" :aria-labelledby="`${id}-${kind}`">
                    <p :id="`${id}-${kind}`" role="presentation" class="suggestions-kind">{{ t(`search.${kind}`) }}</p>
                    <Link
                        v-for="item in found"
                        :id="optionId(item.index)"
                        :key="item.key"
                        :href="item.href"
                        role="option"
                        tabindex="-1"
                        :aria-selected="chosen === item.index"
                        class="suggestion"
                        @mousemove="chosen = item.index"
                        @click="leave"
                    >
                        <ShipPicture v-if="item.ship" :ship="item.ship" empty class="cut h-9 w-15 shrink-0 [--cut:0.375rem]" />
                        <Portrait v-else-if="item.portrait !== undefined" :name="item.name" :image="item.portrait" class="size-9 shrink-0 text-lg [--cut:0.375rem]" />
                        <span class="min-w-0">
                            <span class="block truncate leading-tight font-semibold">{{ item.name }}</span>
                            <span v-if="item.note" class="block truncate text-[0.875rem] leading-tight text-ink-2">{{ item.note }}</span>
                        </span>
                    </Link>
                </div>
                <Link
                    :id="optionId(count)"
                    :href="allHref"
                    role="option"
                    tabindex="-1"
                    :aria-selected="chosen === count"
                    class="suggestion border-t border-seam font-semibold text-arc-2"
                    @mousemove="chosen = count"
                    @click="leave"
                    >{{ t('search.all', { query: listedFor }) }}</Link
                >
            </template>
        </div>
    </form>
</template>
