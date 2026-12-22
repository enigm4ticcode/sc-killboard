import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { nextTick } from 'vue';
import { trouble } from '@/composables/useTrouble';
import SiteLayout from '@/layouts/SiteLayout.vue';

// On the server there is no window to ask, and nobody who clicks.
if (typeof window !== 'undefined') {
    // The sky rests while another window is the one in use, so a board left open beside the game costs the graphics
    // card nothing (sky.css).
    const rest = (): void => {
        document.querySelector('.sky')?.classList.toggle('sky-rests', !document.hasFocus());
    };

    window.addEventListener('focus', rest);
    window.addEventListener('blur', rest);
    rest();

    // After a release the server sends an open page to its own address for the new scripts. When the page only asked
    // for news in the background, Inertia ignores that, and a board left open would never show another kill. The
    // server leaves out a slash at the end of the address, and the browser's own address may have one.
    const plain = (url: URL | Location): string => url.origin + url.pathname.replace(/\/$/, '') + url.search;
    router.on('location', ({ detail: { url, versionChange } }) => {
        if (versionChange && plain(url) === plain(window.location)) {
            window.location.reload();
        }
    });

    // The focus goes to the title of a new page, so that the keyboard continues there and a screen reader says where
    // it is. What has the focus inside the page keeps it, such as the tab that was just pressed.
    router.on('navigate', async ({ detail: { type } }) => {
        // Going back asks the server nothing, so nothing else takes the line about a failed click away.
        trouble.value = false;

        if (type === 'initial') {
            return;
        }

        await nextTick();
        const main = document.getElementById('main');

        if (main && !main.contains(document.activeElement)) {
            const title = main.querySelector('h1');
            title?.setAttribute('tabindex', '-1');
            title?.focus({ preventScroll: true });
        }
    });

    // A click that comes to nothing says so in the page. Inertia itself lays the foreign answer over the page, in a
    // box without a button to close it, and says nothing at all when there is no connection.
    router.on('httpException', ({ detail: { response } }) => {
        if (!response.headers['x-inertia']) {
            trouble.value = true;

            return false;
        }
    });
    router.on('networkError', () => {
        trouble.value = true;

        return false;
    });
    router.on('start', ({ detail: { visit } }) => {
        if (!visit.async) {
            trouble.value = false;
        }
    });
    router.on('success', () => {
        trouble.value = false;
    });
}

createInertiaApp({
    pages: './pages',
    layout: () => SiteLayout,
    title: (title) => (title ? `${title} | SC Killboard` : 'SC Killboard'),
    // Styled in app.css (#nprogress), so no <style> element breaks the Content-Security-Policy.
    progress: { delay: 200, includeCSS: false },
});
