<?php
declare(strict_types=1);

require_once __DIR__ . '/App.php';
require_once __DIR__ . '/NsClient.php';
require_once __DIR__ . '/ImageProcessor.php';
require_once __DIR__ . '/MessagingService.php';
require_once __DIR__ . '/SendService.php';
require_once __DIR__ . '/SyncService.php';
require_once __DIR__ . '/ProcessingService.php';
require_once __DIR__ . '/Worker.php';

/**
 * Build the service graph. $overrides may include:
 *  - '_env' => [...], 'db_path' handled via _env DB_PATH (tests use :memory:/tmp)
 *  - 'ns_transport' => callable (fake NetSapiens for tests)
 * @return array{app:App, ns:NsClient, store:MessagingService, sync:SyncService, sender:SendService, processing:ProcessingService, worker:Worker}
 */
function build_services(array $overrides = []): array
{
    $appOverrides = [];
    if (isset($overrides['_env'])) {
        foreach ($overrides['_env'] as $k => $v) $_ENV[$k] = $v;
    }
    if (isset($overrides['config'])) $appOverrides = $overrides['config'];
    $app = new App($appOverrides);
    if (isset($overrides['_env'])) {
        // Re-load DB path from overrides when explicitly provided.
        if (isset($overrides['_env']['DB_PATH'])) {
            $app->db = new Database($overrides['_env']['DB_PATH']);
            $app->pdo = $app->db->pdo;
            $app->logger = new Logger($app->pdo);
        }
    }
    $nsConfig = $app->config['ns'];
    if (!empty($overrides['ns_transport'])) $nsConfig['_test_mode'] = true;
    $ns = new NsClient($nsConfig, $overrides['ns_transport'] ?? null);
    $store = new MessagingService($app);
    $sync = new SyncService($app, $ns, $store);
    $sender = new SendService($app, $ns, $store);
    $processing = new ProcessingService($app, $ns, $store, $sync, $sender);
    $worker = new Worker($app, $ns, $store, $sync, $sender, $processing);
    return ['app' => $app, 'ns' => $ns, 'store' => $store, 'sync' => $sync, 'sender' => $sender, 'processing' => $processing, 'worker' => $worker];
}
