<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { useText } from '@/composables/useText';

/** The steps of a task: what is done, the one to do now (with its slot open), what comes next. */
const props = defineProps<{ steps: { key: string; title: string }[]; current: number }>();
const { t } = useText();
const list = ref<HTMLElement | null>(null);

// When the button that moved the steps on is gone, nothing has the focus. It goes to the new step then, so that the
// keyboard continues there and a screen reader says what comes next. Somebody busy elsewhere on the page is left alone.
watch(
    () => props.current,
    async () => {
        await nextTick();

        if (document.activeElement === document.body) {
            list.value?.querySelector<HTMLElement>('[aria-current="step"] h2')?.focus({ preventScroll: true });
        }
    },
);
</script>

<template>
    <ol ref="list" class="panel">
        <li
            v-for="(step, index) in steps"
            :key="step.key"
            :aria-current="index === current ? 'step' : undefined"
            class="grid grid-cols-[2.75rem_minmax(0,1fr)] gap-x-4 border-t border-seam py-5 first:border-t-0 first:pt-0 last:pb-0"
        >
            <span
                class="cut display grid size-11 place-items-center text-xl leading-none [--cut:0.625rem]"
                :class="index === current ? 'bg-arc-2 text-on-arc' : index < current ? 'bg-hull-2' : 'bg-field text-ink-2'"
                >{{ index + 1 }}</span
            >
            <div>
                <h2 tabindex="-1" class="flex min-h-11 flex-wrap items-center gap-x-3 outline-none" :class="{ 'text-ink-2': index !== current }">
                    {{ step.title }}
                    <span v-if="index < current" class="text-base">{{ t('steps.done') }}</span>
                </h2>
                <div v-if="index === current" class="mt-2"><slot :name="step.key" /></div>
            </div>
        </li>
    </ol>
</template>
