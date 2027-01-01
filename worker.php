<?php
declare(strict_types=1);
/**
 * CLI background worker (Windows Task Scheduler / manual run).
 * Usage:
 *   php worker.php            loop forever (for a service-like window)
 *   php worker.php --once     process due work and exit
 * Periodic housekeeping (reconciliation, subscription checks, retention)
 * is triggered from the loop on the configured cadence.
 */
require_once __DIR__ . '/api/factory.php';

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "worker.php is a command-line script only.\n";
    exit(1);
}

$svc = build_services();
$app = $svc['app'];
$worker = $svc['worker'];
$once = in_array('--once', $argv ?? [], true);

$reconcileEveryMins = (int)($app->config['sync']['reconcile_every_minutes'] ?? 5);
$lastReconcile = 0;
$lastSubCheck = 0;
$lastRetention = 0;

function worker_log(string $msg): void { echo '[' . gmdate('Y-m-d H:i:s') . " UTC] {$msg}\n"; }

worker_log('SMS Hub worker started. Inline fallback: ' . (!empty($app->config['worker_inline_fallback']) ? 'on' : 'off'));

while (true) {
    $now = time();
    // Periodic tasks (staggered so the first pass happens promptly).
    if ($now - $lastReconcile >= $reconcileEveryMins * 60) {
        $lastReconcile = $now;
        try { $worker->enqueue('reconcile', [], 1); } catch (Throwable $e) { worker_log('reconcile enqueue failed: ' . $e->getMessage()); }
    }
    if ($now - $lastSubCheck >= 3600) {
        $lastSubCheck = $now;
        try { $worker->enqueue('subscription_check', [], 1); } catch (Throwable $e) { worker_log('subscription check enqueue failed: ' . $e->getMessage()); }
    }
    if ($now - $lastRetention >= 86400) {
        $lastRetention = $now;
        try { $worker->enqueue('retention_cleanup', [], 1); } catch (Throwable $e) { worker_log('retention enqueue failed: ' . $e->getMessage()); }
    }
    try {
        $processed = $worker->tick(25, 20);
        if ($processed > 0) worker_log("processed {$processed} job(s)");
    } catch (Throwable $e) {
        worker_log('tick error: ' . $e->getMessage());
        $app->logger->log('error', null, 'worker_loop', 'Worker loop error.', $e);
    }
    if ($once) {
        worker_log('one pass complete, exiting (--once).');
        break;
    }
    sleep(2);
}
