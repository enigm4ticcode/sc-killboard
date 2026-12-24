<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import { useText } from '@/composables/useText';

/**
 * A button for something with consequences, on the admin pages. The first press asks, in the place of the button, and
 * only the second one does it.
 */
const props = defineProps<{
    label: string;
    question: string;
    yes: string;
    address: string;
    method?: 'post' | 'delete';
    /** What has to be chosen first, one below the other: the name of the field, what it says above it, and what there is. */
    choices?: { name: string; text: string; options: { value: string; text: string }[] }[];
    /** Something to do along with it, for those who tick it: the name of the field, and what it says beside the box. */
    option?: { name: string; text: string } | null;
}>();
const { t } = useText();
const asks = ref(false);
const chosen = ref<Record<string, string>>({});
const ticked = ref(false);
const busy = ref(false);
const box = ref<HTMLElement | null>(null);

async function turn(on: boolean): Promise<void> {
    asks.value = on;
    chosen.value = Object.fromEntries((props.choices ?? []).map(({ name }) => [name, '']));
    ticked.value = false;
    await nextTick();
    box.value?.querySelector<HTMLElement>('[data-first]')?.focus();
}

function go(): void {
    router.visit(props.address, {
        method: props.method ?? 'delete',
        data: {
            ...chosen.value,
            ...(props.option && ticked.value ? { [props.option.name]: true } : {}),
        },
        // The line that says what happened stays in the page and gets new words. Only then does a screen reader say them.
        preserveState: true,
        onStart: () => (busy.value = true),
        onSuccess: async () => {
            // The button that was pressed may be gone, and the answer is at the top of the page.
            await nextTick();
            document.getElementById('admin-result')?.focus();
        },
        onFinish: () => {
            busy.value = false;
            asks.value = false;
        },
    });
}
</script>

<template>
    <div ref="box">
        <button v-if="!asks" type="button" data-first class="btn-quiet" @click="turn(true)">{{ label }}</button>
        <form v-else class="grid gap-4" @submit.prevent="go">
            <p data-first tabindex="-1" class="max-w-[40rem] outline-none">{{ question }}</p>
            <label v-for="choice in choices" :key="choice.name" class="grid max-w-[20rem] gap-1.5 font-semibold">
                {{ choice.text }}
                <select v-model="chosen[choice.name]" required class="field font-normal">
                    <option value="" disabled>{{ t('admin.ban.choose') }}</option>
                    <option v-for="item in choice.options" :key="item.value" :value="item.value">{{ item.text }}</option>
                </select>
            </label>
            <label v-if="option" class="flex max-w-[40rem] cursor-pointer items-start gap-3">
                <input v-model="ticked" type="checkbox" class="mt-1 size-5 shrink-0 accent-arc" />
                {{ option.text }}
            </label>
            <p class="flex flex-wrap items-center gap-x-5 gap-y-2">
                <button type="submit" class="btn-quiet text-loss" :disabled="busy">{{ busy ? t('admin.busy') : yes }}</button>
                <button type="button" class="link" :disabled="busy" @click="turn(false)">{{ t('admin.cancel') }}</button>
            </p>
        </form>
    </div>
</template>
