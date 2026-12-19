<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import RichText from '@/components/RichText.vue';
import { useText } from '@/composables/useText';

const page = usePage();
const { t } = useText();

// Wording and logo are prescribed by the Star Citizen Fankit Agreement (19 November 2025, section 2g) and its
// guidelines (sections 2 to 3): on every page, at least 10 pt (14 px), the logo unchanged. That is why the
// notice stays in English in every language; footer.fansite says the main point in the reader's own.
const notice =
    'This site is not endorsed by or affiliated with the Cloud Imperium or Roberts Space Industries group of companies. ' +
    'All game content and materials are copyright Cloud Imperium Rights LLC and Cloud Imperium Rights Ltd. ' +
    'Star Citizen®, Squadron 42®, Roberts Space Industries®, and Cloud Imperium® are registered trademarks of Cloud Imperium Rights LLC. ' +
    'All rights reserved.';
</script>

<template>
    <div class="grid max-w-[56rem] grid-cols-[auto_minmax(0,1fr)] items-center gap-x-5 gap-y-4 sm:items-start sm:gap-x-7 sm:gap-y-2.5">
        <img src="/images/made-by-the-community.webp" alt="Star Citizen, made by the community" width="112" height="112" loading="lazy" class="size-24 sm:row-span-2 sm:size-28" />
        <p class="text-lg leading-snug font-semibold">
            <RichText text="footer.fansite"
                ><template #author
                    ><a :href="page.props.links.author.url" class="link" rel="author noopener">{{ page.props.links.author.name }}</a></template
                ></RichText
            >
        </p>
        <div class="col-span-2 grid gap-2.5 text-base sm:col-span-1">
            <p lang="en">{{ notice }}</p>
            <p>{{ t('footer.pictures') }}</p>
        </div>
    </div>
</template>
