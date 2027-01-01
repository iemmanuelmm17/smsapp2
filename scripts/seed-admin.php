<?php
declare(strict_types=1);
/** Create/reset the first super admin from .env INITIAL_ADMIN_* values. */
require_once dirname(__DIR__) . '/api/factory.php';

$svc = build_services();
$app = $svc['app'];
$env = $app->config['_env'];
$email = strtolower(trim($env['INITIAL_ADMIN_EMAIL'] ?? ''));
$password = (string)($env['INITIAL_ADMIN_PASSWORD'] ?? '');
$name = trim($env['INITIAL_ADMIN_NAME'] ?? 'Administrator');
if ($email === '' || strlen($password) < (int)$app->config['security']['password_min_length']) {
    fwrite(STDERR, "Set INITIAL_ADMIN_EMAIL and a INITIAL_ADMIN_PASSWORD (min " . $app->config['security']['password_min_length'] . " chars) in .env first.\n");
    exit(1);
}
$app->pdo->prepare(
    "INSERT INTO users(email, display_name, password_hash, role, is_active, timezone) VALUES(?,?,?,?,1,?)
     ON CONFLICT(email) DO UPDATE SET password_hash=excluded.password_hash, role='super_admin', is_active=1, display_name=excluded.display_name"
)->execute([$email, $name, Util::hashPassword($password), 'super_admin', $app->config['default_timezone']]);
echo "Super admin ready: {$email}\n";
