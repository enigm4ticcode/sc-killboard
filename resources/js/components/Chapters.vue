<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import RichText from '@/components/RichText.vue';
import { useText } from '@/composables/useText';

/**
 * A page to read, such as "Legal and privacy": its name, a line `under` it (when it changed), the three things most people come to
 * find out, each with the chapter that says it in full, and the chapters with their numbered paragraphs. The slot is for
 * what is new since the last time.
 */
withDefaults(defineProps<{ texts: string; under?: string; promises: string[]; chapters: [string, number][] }>(), { under: 'updated' });
const page = usePage();
const { t } = useText();
</script>

<template>
    <div class="shade pt-10 pb-7 md:pt-14">
        <h1>{{ t(`${texts}.title`) }}</h1>
        <p class="mt-3">{{ t(`${texts}.${under}`) }}</p>
        <slot />
    </div>
    <ul class="promises">
        <li v-for="(chapter, index) in promises" :key="chapter" class="promise">
            <p class="display">{{ t(`${texts}.promise_${index + 1}`) }}</p>
            <a :href="`#${chapter}`" class="link">{{ t(`${texts}.${chapter}`) }}</a>
        </li>
    </ul>
    <div class="chapters">
        <section v-for="[chapter, paragraphs] in chapters" :id="chapter" :key="chapter" class="panel">
            <h2 class="mb-3">{{ t(`${texts}.${chapter}`) }}</h2>
            <div class="grid gap-3">
                <p v-for="number in paragraphs" :key="number">
                    <RichText :text="`${texts}.${chapter}_${number}`"
                        ><template #contact>{{ page.props.links.contact }}</template
                        ><template #author
                            ><a :href="page.props.links.author.url" class="link" rel="author noopener">{{ page.props.links.author.name }}</a></template
                        ><template #privacy
                            ><Link href="/legal" class="link">{{ t('nav.legal') }}</Link></template
                        ></RichText
                    >
                </p>
            </div>
        </section>
    </div>
</template>
