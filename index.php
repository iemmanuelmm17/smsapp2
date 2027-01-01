<?php
declare(strict_types=1);
/**
 * Front controller for XAMPP/Apache hosting under a sub-folder (/smsapp2/).
 * - /api/*       -> PHP API (api/routes.php)
 * - everything else -> serve the built React app (public/) with SPA fallback
 * Static files that exist on disk are served directly by Apache (.htaccess).
 *
 * This file doubles as the router for PHP's built-in server (used by the
 * Vite dev proxy on port 8000):  php -S 127.0.0.1:8000 index.php
 */
if (php_sapi_name() === 'cli-server') {
    // Let the built-in server serve real static files (e.g. /public/assets/...).
    $staticPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($staticPath !== '/' && is_file(__DIR__ . $staticPath) && !str_ends_with($staticPath, '.php')) {
        return false;
    }
}
require_once __DIR__ . '/api/factory.php';

$svc = build_services();
$app = $svc['app'];

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
if ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($requestPath, $scriptDir)) {
    $requestPath = substr($requestPath, strlen($scriptDir)) ?: '/';
}
$route = ltrim($requestPath, '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data: blob:; style-src \'self\' \'unsafe-inline\'; script-src \'self\'; connect-src \'self\'; frame-ancestors \'self\'');
}

if (str_starts_with($route, 'api/')) {
    security_headers();
    // Inline worker fallback: process a small slice of due background work so
    // scheduled sends/reconciliation progress even before the Windows worker
    // service is installed. Claims are atomic, so this can never double-send.
    $isStream = $route === 'api/events';
    $isWebhook = str_starts_with($route, 'api/webhook/');
    if (!empty($app->config['worker_inline_fallback']) && !$isStream && !$isWebhook && php_sapi_name() !== 'cli') {
        try { $svc['worker']->tick(3, 1.5); } catch (Throwable) { /* never block the request */ }
    }
    require_once __DIR__ . '/api/routes.php';
    route_request($svc, $method, $route);
    exit;
}

// Serve SPA: prefer public/index.html (built frontend).
$publicDir = __DIR__ . '/public';
$indexFile = $publicDir . '/index.html';
if (is_file($indexFile)) {
    // Let Apache serve real static assets under /public directly; this branch
    // is the SPA fallback for app routes. The built HTML references assets as
    // ./assets/... relative to public/, but this file may be served from the
    // app root (/smsapp2/) — there ./assets/ would resolve to missing files
    // (white screen). Rewrite to absolute app-root paths so assets load from
    // any serving depth.
    security_headers();
    header('Content-Type: text/html; charset=utf-8');
    $html = (string)file_get_contents($indexFile);
    $assetPrefix = $scriptDir . '/public/assets/';
    echo str_replace('./assets/', $assetPrefix, $html);
    exit;
}

security_headers();
header('Content-Type: text/plain; charset=utf-8');
echo "SMS Hub backend is running, but the web interface hasn't been built yet.\n";
echo "On this PC: install Node.js, run  npm --prefix frontend install  then  npm --prefix frontend run build\n";
echo "Or pull the built frontend (public/) from Git — see README.md.\n";
