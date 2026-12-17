import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [vue()],
    server: { host: '127.0.0.1' },
    build: {
        // WebView2 updates itself, so the page only ever runs in a current browser.
        target: 'es2022',
        // Nothing inline: the page's security policy only allows files.
        assetsInlineLimit: 0,
        modulePreload: { polyfill: false },
    },
});
