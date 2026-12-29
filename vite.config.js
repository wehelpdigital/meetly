import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny, local } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                bunny('Outfit', {
                    weights: [400, 500, 600, 700, 800],
                }),
                // the wordmark (x-brand.logo, font-logo): LEMON MILK Bold by Marsnev, capitals only (READ_ME.txt beside it).
                // The files sit in public/ so the meeting room (meet.css) and e-mails can load them too.
                local('Lemon Milk', {
                    variants: [{ src: ['public/fonts/lemon-milk/LEMONMILK-Bold.woff2', 'public/fonts/lemon-milk/LEMONMILK-Bold.woff'], weight: 700 }],
                    optimizedFallbacks: false,
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**', '**/storage/app/**', '**/.tools/**'],
        },
    },
});
