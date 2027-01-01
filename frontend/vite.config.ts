import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';

const nodeEnv = (globalThis as { process?: { env?: Record<string, string | undefined> } }).process?.env ?? {};

// Relative base so the built app works under any XAMPP sub-folder (/smsapp2/).
// Output goes to ../public which Apache serves next to index.php.
//
// Dev proxy (`npm run dev`): /api is proxied to a PHP backend. The default
// target is the PHP built-in server on port 8000 — start it FIRST, in the
// project root, in a separate terminal:
//
//     php -S 127.0.0.1:8000 index.php
//
// Without it, login fails with "502 Bad Gateway" (ECONNREFUSED 127.0.0.1:8000).
// Alternatives:
//  - Simplest on XAMPP: skip Vite dev entirely and open http://localhost/smsapp2/
//    (Apache serves the built app in public/ and runs PHP itself — see README).
//  - Point the proxy at XAMPP Apache instead of php -S:
//    PowerShell:  $env:SMS_API_PROXY='http://127.0.0.1/smsapp2'; npm run dev
//    (adjust the path to your folder name under the web root)
export default defineConfig(({ mode }) => {
  const fileEnv = loadEnv(mode, '.', '');
  const apiProxyTarget =
    nodeEnv.SMS_API_PROXY || nodeEnv.VITE_API_PROXY ||
    fileEnv.SMS_API_PROXY || fileEnv.VITE_API_PROXY ||
    'http://127.0.0.1:8000';

  return {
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
        '/api': {
          target: apiProxyTarget,
          changeOrigin: true,
          // Backend may live under /smsapp2/ while dev URLs are at the root;
          // rewrite any cookie path to '/' so the session cookie comes back.
          cookiePathRewrite: { '*': '/' },
          configure: (proxy) => {
            proxy.on('error', (err) => {
              console.log(`[sms-hub] API proxy could not reach ${apiProxyTarget} (${err.message}).`);
              console.log('[sms-hub] Start the PHP backend first — in the project root run:  php -S 127.0.0.1:8000 index.php');
              console.log('[sms-hub] Or skip Vite dev and open the XAMPP URL, e.g. http://localhost/smsapp2/');
            });
          },
        },
      },
    },
    preview: {
      host: '0.0.0.0',
      port: 4173,
      allowedHosts: true,
    },
  };
});
