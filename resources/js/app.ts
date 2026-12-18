import '../css/app.css';

import { createInertiaApp } from '@inertiajs/vue3';
import SiteLayout from '@/layouts/SiteLayout.vue';

// The sky rests while another window is the one in use, so a board left open beside the game costs the graphics
// card nothing (sky.css). On the server there is no window to ask.
if (typeof window !== 'undefined') {
    const rest = (): void => {
        document.querySelector('.sky')?.classList.toggle('sky-rests', !document.hasFocus());
    };

    window.addEventListener('focus', rest);
    window.addEventListener('blur', rest);
    rest();
}

createInertiaApp({
    pages: './pages',
    layout: () => SiteLayout,
    title: (title) => (title ? `${title} | SC Killboard` : 'SC Killboard'),
    // Styled in app.css (#nprogress), so no <style> element breaks the Content-Security-Policy.
    progress: { delay: 200, includeCSS: false },
});
