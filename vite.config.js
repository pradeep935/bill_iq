import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

function resolveViteBase(env) {
    // Laravel supplies entry URLs. Resolve lazy chunks relative to those files
    // so the same build can run at the web root or below a directory.
    const base = env.VITE_ASSET_BASE || './';
    return base.endsWith('/') ? base : `${base}/`;
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');

    return {
        base: resolveViteBase(env),
        build: {
            emptyOutDir: true,
            manifest: 'manifest.json',
        },
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/offlinePos.js'],
                refresh: true,
            }),
            vue({
                template: {
                    transformAssetUrls: {
                        base: null,
                        includeAbsolute: false,
                    },
                },
            }),
        ],
    };
});
