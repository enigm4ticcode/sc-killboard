<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import PageHead from '@/components/PageHead.vue';
import RichText from '@/components/RichText.vue';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();
const sections: [string, number][] = [
    ['fansite', 3],
    ['data', 8],
    ['kills', 3],
    ['cookies', 1],
    ['rights', 2],
    ['credits', 2],
];
// The three things most people come to find out, each with the section that says it in full.
const PROMISES = ['data', 'kills', 'rights'];
</script>

<template>
    <PageHead :title="t('legal.title')" :description="t('head.legal.description')" />
    <div class="shade pt-10 pb-7 md:pt-14">
        <h1>{{ t('legal.title') }}</h1>
        <p class="mt-3">{{ t('legal.updated') }}</p>
    </div>
    <ul class="promises">
        <li v-for="(section, index) in PROMISES" :key="section" class="promise">
            <p class="display">{{ t(`legal.promise_${index + 1}`) }}</p>
            <a :href="`#${section}`" class="link">{{ t(`legal.${section}`) }}</a>
        </li>
    </ul>
    <div class="chapters">
        <section v-for="[section, paragraphs] in sections" :id="section" :key="section" class="panel">
            <h2 class="mb-3">{{ t(`legal.${section}`) }}</h2>
            <div class="grid gap-3">
                <p v-for="number in paragraphs" :key="number">
                    <RichText :text="`legal.${section}_${number}`"
                        ><template #contact>{{ page.props.links.contact }}</template
                        ><template #author
                            ><a :href="page.props.links.author.url" class="link" rel="author noopener">{{ page.props.links.author.name }}</a></template
                        ></RichText
                    >
                </p>
            </div>
        </section>
    </div>
</template>
