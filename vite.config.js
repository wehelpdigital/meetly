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
                // the brand font (font-logo: the wordmark, the website's headings): SALTED LEMONS by Perspectype Studio, one
                // weight. The files sit in public/ so the meeting room (meet.css), the editor and e-mails can load them too.
                local('Salted Lemons', {
                    variants: [{ src: ['public/fonts/salted-lemons/SaltedLemons-Regular.woff2', 'public/fonts/salted-lemons/SaltedLemons-Regular.woff'], weight: 400 }],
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
