import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import statamic from '@statamic/cms/vite-plugin';

export default defineConfig({
    plugins: [
        // The three values have to match $vite in src/ServiceProvider.php.
        laravel({
            input: ['resources/js/cp.js'],
            publicDirectory: 'resources/dist',
            hotFile: 'resources/dist/hot',
        }),
        // Takes Vue from the Control Panel instead of shipping a second one.
        statamic(),
    ],
});
