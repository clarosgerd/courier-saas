import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { fileURLToPath } from 'node:url';

// StageCLI: el portal del cliente, en `{empresa}/cliente` (Laravel devuelve el index.html); los
// archivos compilados viven en `public/stagecli/`. En desarrollo, `/api` va al servidor de la empresa.
const api = process.env.STAGECLI_API ?? 'http://empresa-demo.courier-saas.test:8000';

export default defineConfig(({ command }) => ({
  base: command === 'build' ? '/stagecli/' : '/',
  // Caché propia: las dos apps comparten frontend/node_modules y vitest las mezclaba.
  cacheDir: '../node_modules/.vite-stagecli',
  plugins: [react(), tailwindcss()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
      '@comun': fileURLToPath(new URL('../comun', import.meta.url)),
    },
  },
  build: { outDir: '../../public/stagecli', emptyOutDir: true },
  server: {
    port: 5174,
    host: true,
    proxy: {
      '/api': { target: api, changeOrigin: true },
      '/storage': { target: api, changeOrigin: true },
    },
  },
  // Sin la caché de módulos en disco de vitest (node_modules/.vitest-cache): la comparten las dos apps
  // y a veces sirve un módulo viejo ("Invalid Chai property: toBeInTheDocument" en toda la suite).
  test: { environment: 'jsdom', globals: true, fsModuleCache: false, setupFiles: ['./src/test/setup.ts'], testTimeout: 15_000 },
}));
