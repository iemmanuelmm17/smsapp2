import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Relative base so the built app works under any XAMPP sub-folder (/smsapp2/).
// Output goes to ../public which Apache serves next to index.php.
export default defineConfig({
  plugins: [react()],
  base: './',
  build: {
    outDir: '../public',
    emptyOutDir: true,
    assetsDir: 'assets',
  },
  server: {
    host: '0.0.0.0',
    port: 5173,
    allowedHosts: true,
    proxy: {
      '/api': 'http://127.0.0.1:8000',
    },
  },
  preview: {
    host: '0.0.0.0',
    port: 4173,
    allowedHosts: true,
  },
});
