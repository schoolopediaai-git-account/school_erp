import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            // elibrary-viewer.js: the E-library PDF viewer's own page (pdf.js),
            // kept out of app.js so no other page carries it.
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/elibrary-viewer.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
