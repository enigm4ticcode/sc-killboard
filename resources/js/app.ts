import '../css/app.css';

import { createInertiaApp } from '@inertiajs/vue3';
import SiteLayout from '@/layouts/SiteLayout.vue';

createInertiaApp({
    pages: './pages',
    layout: () => SiteLayout,
    title: (title) => (title ? `${title} | SC Killboard` : 'SC Killboard'),
    // Styled in app.css (#nprogress), so no <style> element breaks the Content-Security-Policy.
    progress: { delay: 200, includeCSS: false },
});
