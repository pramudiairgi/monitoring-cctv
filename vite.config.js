import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');

    // laravel-vite-plugin sets the CORS origin to `server.origin` whenever it
    // is defined, which blocks module scripts loaded from the Laravel app
    // (http://localhost:8000, http://127.0.0.1:8000, ...). Allow the local app
    // origins explicitly instead.
    const allowedOrigins = [
        /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.1|\[::1\])(?::\d+)?$/,
    ];

    if (env.APP_URL) {
        allowedOrigins.push(env.APP_URL.replace(/\/$/, ''));
    }

    return {
        cacheDir: env.VITE_CACHE_DIR || 'node_modules/.vite',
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
            origin: env.VITE_ORIGIN || 'http://localhost:5173',
            cors: {
                origin: allowedOrigins,
            },
            hmr: {
                host: env.VITE_HMR_HOST || 'localhost',
                clientPort: 5173,
            },
            watch: {
                ignored: ['**/storage/framework/views/**'],
            },
        },
    };
});
