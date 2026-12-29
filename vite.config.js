import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

// One bundle for each kind of person. Code for staff never travels to a player's phone.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/app/app.css', ...['agent', 'office', 'admin', 'checkout', 'developers'].map((a) => `resources/app/${a}/main.tsx`)],
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    build: { target: 'es2020', sourcemap: false },
});
