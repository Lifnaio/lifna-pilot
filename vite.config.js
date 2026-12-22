import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import lucideSubset from './vite-plugins/lucide-subset.js';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                bunny('Inter', {
                    weights: [400, 500, 600, 700],
                }),
                // Lifna's second voice: hashes, branches, hosts and figures are set in mono.
                bunny('JetBrains Mono', {
                    weights: [400, 500],
                }),
            ],
        }),
        lucideSubset({
            scan: ['resources', 'app', 'config', 'node_modules/@lifnaio/ui/resources', 'vendor/lifnaio/lifna-ui/resources'],
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
