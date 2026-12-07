import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.tsx'], refresh: true }),
        react(),
        tailwindcss(),
    ],
    resolve: { alias: { '@': '/resources/js' } },
    server: { watch: { ignored: ['**/storage/framework/views/**'] } },
    build: {
        rollupOptions: {
            output: {
                // One long-cached vendor file (React, Inertia, icons) instead of a request per icon.
                // and the shared layout/components in one file, so a page needs only its own small file on top.
                manualChunks: (id) => {
                    if (id.includes('node_modules')) return 'vendor';
                    if (/resources\/js\/(lib\/|Components\/(ui|Brand|Flash|InstallPrompt|AuthShell|CheckIcon)\.|Layouts\/PortalLayout)/.test(id)) return 'shared';
                    return undefined;
                },
            },
        },
    },
});
