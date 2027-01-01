<?php
declare(strict_types=1);
/** Run database migrations (idempotent) and optionally seed the first admin. */
require_once dirname(__DIR__) . '/api/factory.php';

$svc = build_services(['_env' => []]);
$app = $svc['app'];
echo "Database ready: " . ($app->config['_env']['DB_PATH'] ?? 'data/app.sqlite') . "\n";
foreach ($app->configProblems() as $p) echo "Config note: {$p}\n";

// Seed first super admin if none exists and INITIAL_ADMIN_* are provided.
$env = $app->config['_env'];
$email = strtolower(trim($env['INITIAL_ADMIN_EMAIL'] ?? ''));
$password = (string)($env['INITIAL_ADMIN_PASSWORD'] ?? '');
$count = (int)$app->pdo->query("SELECT COUNT(*) FROM users WHERE role='super_admin'")->fetchColumn();
if ($count === 0 && $email !== '' && $password !== '' && $password !== 'replace-with-a-strong-password') {
    $app->pdo->prepare("INSERT INTO users(email, display_name, password_hash, role, timezone) VALUES(?,?,?,?,?)")
        ->execute([$email, trim($env['INITIAL_ADMIN_NAME'] ?? 'Administrator'), Util::hashPassword($password), 'super_admin', $app->config['default_timezone']]);
    echo "Super admin created: {$email}\n";
} elseif ($count === 0) {
    echo "No super admin yet. Set INITIAL_ADMIN_EMAIL / INITIAL_ADMIN_PASSWORD in .env and re-run:\n  php scripts/seed-admin.php\n";
} else {
    echo "Super admin already exists — nothing seeded.\n";
}
