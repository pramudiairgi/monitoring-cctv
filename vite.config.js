import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    cacheDir: process.env.VITE_CACHE_DIR || 'node_modules/.vite',
    plugins: [
        laravel({
            input: ['resources/css/monitoring.css', 'resources/js/monitoring.js', 'resources/css/filament/admin/theme.css'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (id.includes('hls.js')) return 'vendor';
                },
            },
        },
    },
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        origin: process.env.VITE_ORIGIN || 'http://localhost:5173',
        hmr: {
            host: process.env.VITE_HMR_HOST || 'localhost',
            clientPort: 5173,
        },
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
