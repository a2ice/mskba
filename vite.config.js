import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        vue(),
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/flash-banner-entry.js',
                'resources/js/backoffice-support-chat.js',
                'resources/js/duplicate-verification-chat.js',
                'resources/js/backoffice-schedule-studio.js',
                'resources/js/backoffice-venue-rental-navigation.js',
                'resources/js/backoffice-graphiql.jsx',
                'resources/js/backoffice-swagger.js',
                'resources/css/page-builder.css',
                'resources/css/page-builder-classic-home.css',
                'resources/js/page-builder.js',
                'resources/themes/mskba_dark/css/app.css',
                'resources/themes/mskba_dark/js/app.js',
                'resources/themes/mskba_streetball/css/app.css',
                'resources/themes/mskba_streetball/js/app.js',
                'resources/themes/mskba_app/css/app.css',
                'resources/themes/mskba_app/js/app.js',
                'resources/themes/mskba_app/js/court-app.js',
                'resources/themes/mskba_app/js/telegram-bootstrap.js',
                'resources/themes/mskba_app/js/venue-creator.js',
                'resources/js/ui-studio/unified-header.js',
                'resources/themes/mskba_app/js/schedule-studio/studio-fixture.js',
                'resources/themes/mskba_app/js/personal-notes/studio-fixture.js',
                'resources/themes/mskba_app/js/personal-notes/legacy-entry.js',
                'resources/themes/mskba_app/js/inertia.js',
                'resources/themes/blank/css/app.css',
                'resources/themes/blank/js/app.js',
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
