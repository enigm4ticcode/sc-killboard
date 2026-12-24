<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import FanNotice from '@/components/FanNotice.vue';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();

/**
 * The language reaches every text on the page, so the page is loaded afresh. The address of this page goes along:
 * the answer returns to it, and a browser can be set not to say where a request comes from. The pages seen so far
 * are forgotten, so that "Back" asks for them again and does not bring back the old language.
 */
function speak(event: Event): void {
    const choice = { locale: (event.target as HTMLSelectElement).value, from: window.location.pathname + window.location.search };

    router.post('/preferences', choice, {
        preserveScroll: true,
        onSuccess: () => {
            router.clearHistory();
            window.location.reload();
        },
    });
}
</script>

<template>
    <footer class="mt-20 border-t border-seam bg-[rgb(4_14_30/0.88)]">
        <div class="wrap grid gap-x-12 gap-y-8 py-9 lg:grid-cols-[minmax(0,1fr)_14rem]">
            <FanNotice />
            <div class="grid content-start gap-6">
                <p class="flex flex-wrap gap-x-6 gap-y-2 font-semibold lg:grid">
                    <Link href="/app" class="link">{{ t('nav.app') }}</Link>
                    <Link href="/how-kills-count" class="link">{{ t('nav.how') }}</Link>
                    <Link href="/legal" class="link">{{ t('nav.legal') }}</Link>
                    <Link href="/terms" class="link">{{ t('nav.terms') }}</Link>
                    <Link href="/feedback" class="link">{{ t('nav.feedback') }}</Link>
                    <a :href="page.props.links.github" class="link" rel="noopener">{{ t('nav.github') }}</a>
                </p>
                <label class="grid w-fit gap-1.5 text-[0.9375rem]">
                    {{ t('footer.language') }}
                    <select class="field min-w-44" :value="page.props.locale" @change="speak">
                        <option v-for="(name, code) in page.props.locales" :key="code" :value="code" :lang="String(code)">{{ name }}</option>
                    </select>
                </label>
            </div>
        </div>
    </footer>
</template>
