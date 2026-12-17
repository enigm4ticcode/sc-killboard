import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig(({ command }) => ({
    plugins: [
        laravel({
            input: ['resources/js/app.ts'],
            ssr: 'resources/js/app.ts',
            refresh: true,
        }),
        // The rendering server has a shutdown address, so nothing but this machine may reach it.
        inertia({ ssr: { host: '127.0.0.1' } }),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: { base: null, includeAbsolute: false },
            },
        }),
    ],
    // The production image has no node_modules, so the SSR bundle carries every dependency. Only for builds:
    // inlining CommonJS packages breaks the dev server's module runner.
    ssr: command === 'build' ? { noExternal: true } : {},
    resolve: {
        alias: { '@': '/resources/js' },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**', '**/windows-app/**'],
        },
    },
}));
