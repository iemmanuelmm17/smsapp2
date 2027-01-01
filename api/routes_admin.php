<?php
declare(strict_types=1);

/** Super-admin routes: users, assignments, sync, settings, test tools, logs. */
function route_request_admin(array $svc, array $user, string $method, string $path): bool
{
    if ($user['role'] !== 'super_admin') return false;
    /** @var App $app */ $app = $svc['app'];
    /** @var NsClient $ns */ $ns = $svc['ns'];
    /** @var MessagingService $store */ $store = $svc['store'];
    /** @var SyncService $sync */ $sync = $svc['sync'];
    /** @var SendService $sender */ $sender = $svc['sender'];
    /** @var Worker $worker */ $worker = $svc['worker'];
    $pdo = $app->pdo;

    // ---- Admin user management ----
    if ($path === 'api/admin/users' && $method === 'GET') {
        $rows = $pdo->query("SELECT id, email, display_name, role, is_active, timezone, time_format, created_at, last_login_at FROM users ORDER BY role DESC, email")->fetchAll();
        $out = [];
        foreach ($rows as $u) {
            $s = $pdo->prepare("SELECT sn.id, sn.number_e164, sn.label FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=?");
            $s->execute([$u['id']]);
            $nums = $s->fetchAll();
            $s2 = $pdo->prepare("SELECT nu.id, nd.domain, nu.ns_user FROM user_ns_users unu JOIN ns_users nu ON nu.id=unu.ns_user_id JOIN ns_domains nd ON nd.id=nu.domain_id WHERE unu.app_user_id=?");
            $s2->execute([$u['id']]);
            $nsRows = $s2->fetchAll();
            $out[] = [
                'id' => (int)$u['id'], 'email' => $u['email'], 'display_name' => $u['display_name'],
                'role' => $u['role'], 'is_active' => (bool)$u['is_active'], 'timezone' => $u['timezone'],
                'time_format' => (($u['time_format'] ?? '12') === '24' ? '24' : '12'),
                'created_at' => $u['created_at'], 'last_login_at' => $u['last_login_at'],
                'sms_numbers' => array_map(fn($n) => $n['label'] !== '' ? $n['label'] . ' (' . $n['number_e164'] . ')' : $n['number_e164'], $nums),
                'sms_number_ids' => array_map(fn($n) => (int)$n['id'], $nums),
                'ns_users' => array_map(fn($n) => $n['ns_user'] . '@' . $n['domain'], $nsRows),
                'ns_user_ids' => array_map(fn($n) => (int)$n['id'], $nsRows),
            ];
        }
        r_ok($app, $out);
        return true;
    }
    if ($path === 'api/admin/users' && $method === 'POST') {
        $b = $app->bodyJson();
        $email = strtolower(trim((string)($b['email'] ?? '')));
        $password = (string)($b['password'] ?? '');
        $role = ($b['role'] ?? 'user') === 'super_admin' ? 'super_admin' : 'user';
        if (!str_contains($email, '@')) { r_err($app, 'Please enter a valid email address.'); return true; }
        if (strlen($password) < (int)$app->config['security']['password_min_length']) {
            r_err($app, 'Please choose a password at least ' . $app->config['security']['password_min_length'] . ' characters long.'); return true;
        }
        try {
            $pdo->prepare("INSERT INTO users(email, display_name, password_hash, role, timezone) VALUES(?,?,?,?,?)")
                ->execute([$email, trim((string)($b['display_name'] ?? '')), Util::hashPassword($password), $role, (string)($b['timezone'] ?? 'Asia/Manila')]);
        } catch (Throwable) { r_err($app, 'An account with that email already exists.'); return true; }
        r_ok($app, ['id' => (int)$pdo->lastInsertId()], 201);
        return true;
    }
    if (preg_match('#^api/admin/users/(\d+)(/(activate|deactivate|password|assignments))?$#', $path, $m)) {
        $uid = (int)$m[1]; $action = $m[3] ?? '';
        $s = $pdo->prepare("SELECT * FROM users WHERE id=?"); $s->execute([$uid]);
        $target = $s->fetch();
        if (!$target) { r_err($app, 'That user could not be found.', 404, 'not_found'); return true; }
        if ($method === 'PUT') {
            $b = $app->bodyJson();
            if (($target['role'] === 'super_admin' && (int)$target['id'] !== (int)$user['id'] && isset($b['role']) && $b['role'] !== 'super_admin')) {
                // Prevent accidental lockout of the last admin via role change.
                $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='super_admin' AND is_active=1")->fetchColumn();
                if ($admins <= 1) { r_err($app, 'There must always be at least one active administrator.'); return true; }
            }
            $sets = [];
            foreach (['display_name', 'timezone', 'role'] as $f) if (isset($b[$f])) $sets[$f] = (string)$b[$f];
            if (isset($b['time_format'])) $sets['time_format'] = ((string)$b['time_format'] === '24' || (string)$b['time_format'] === 'h23') ? '24' : '12';
            if (isset($b['is_active'])) $sets['is_active'] = $b['is_active'] ? 1 : 0;
            if ($sets) {
                $sql = implode(', ', array_map(fn($k) => "$k=?", array_keys($sets)));
                $pdo->prepare("UPDATE users SET $sql WHERE id=?")->execute([...array_values($sets), $uid]);
            }
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && $action === 'password') {
            $b = $app->bodyJson();
            $new = (string)($b['password'] ?? '');
            if (strlen($new) < (int)$app->config['security']['password_min_length']) { r_err($app, 'Please choose a longer password.'); return true; }
            $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([Util::hashPassword($new), $uid]);
            $pdo->prepare("DELETE FROM sessions WHERE user_id=?")->execute([$uid]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && ($action === 'activate' || $action === 'deactivate')) {
            if ((int)$uid === (int)$user['id'] && $action === 'deactivate') { r_err($app, 'You can’t deactivate your own account.'); return true; }
            $pdo->prepare("UPDATE users SET is_active=? WHERE id=?")->execute([$action === 'activate' ? 1 : 0, $uid]);
            if ($action === 'deactivate') $pdo->prepare("DELETE FROM sessions WHERE user_id=?")->execute([$uid]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && $action === 'assignments') {
            $b = $app->bodyJson();
            $nsIds = array_map('intval', (array)($b['ns_user_ids'] ?? []));
            $numIds = array_map('intval', (array)($b['sms_number_ids'] ?? []));
            $pdo->prepare("DELETE FROM user_ns_users WHERE app_user_id=?")->execute([$uid]);
            $pdo->prepare("DELETE FROM user_sms_numbers WHERE app_user_id=?")->execute([$uid]);
            $insN = $pdo->prepare("INSERT OR IGNORE INTO user_ns_users(app_user_id, ns_user_id) VALUES(?,?)");
            foreach ($nsIds as $id) $insN->execute([$uid, $id]);
            $insS = $pdo->prepare("INSERT OR IGNORE INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,?)");
            foreach ($numIds as $id) {
                $insS->execute([$uid, $id]);
                // Default email preference ON for newly assigned numbers.
                $pdo->prepare("INSERT OR IGNORE INTO email_prefs(app_user_id, sms_number_id, enabled) VALUES(?,?,1)")->execute([$uid, $id]);
            }
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'DELETE') {
            if ((int)$uid === (int)$user['id']) { r_err($app, 'You can’t delete your own account.'); return true; }
            // Soft-delete: keep history/messages attribution intact.
            $pdo->prepare("UPDATE users SET is_active=0 WHERE id=?")->execute([$uid]);
            $pdo->prepare("DELETE FROM sessions WHERE user_id=?")->execute([$uid]);
            r_ok($app, ['ok' => true, 'message' => 'User deactivated. Their history is kept for audit.']);
            return true;
        }
    }

    // ---- NS reference data (local mirror + live actions) ----
    if ($path === 'api/admin/ns/domains' && $method === 'GET') {
        $rows = $pdo->query("SELECT * FROM ns_domains ORDER BY domain")->fetchAll();
        r_ok($app, array_map(fn($d) => ['id' => (int)$d['id'], 'domain' => $d['domain'], 'description' => $d['description']], $rows));
        return true;
    }
    if ($path === 'api/admin/ns/users' && $method === 'GET') {
        $where = []; $params = [];
        $domainId = (int)($_GET['domain_id'] ?? 0);
        if ($domainId > 0) { $where[] = 'nu.domain_id=?'; $params[] = $domainId; }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(nu.ns_user LIKE ? OR nu.display_name LIKE ? OR nu.email LIKE ? OR nd.domain LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(1000, max(1, (int)($_GET['per_page'] ?? 50)));
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $cs = $pdo->prepare("SELECT COUNT(*) FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id {$whereSql}");
        $cs->execute($params);
        $total = (int)$cs->fetchColumn();
        $offset = ($page - 1) * $perPage;
        $s = $pdo->prepare("SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id {$whereSql} ORDER BY nd.domain, nu.ns_user, nu.id LIMIT {$perPage} OFFSET {$offset}");
        $s->execute($params);
        r_ok($app, [
            'items' => array_map(fn($u) => [
                'id' => (int)$u['id'], 'domain_id' => (int)$u['domain_id'], 'domain' => $u['domain_name'],
                'ns_user' => $u['ns_user'], 'display_name' => $u['display_name'], 'email' => $u['email'],
            ], $s->fetchAll()),
            'total' => $total, 'page' => $page, 'per_page' => $perPage,
            'pages' => max(1, (int)ceil($total / $perPage)),
        ]);
        return true;
    }
    if ($path === 'api/admin/ns/numbers' && $method === 'GET') {
        $where = []; $params = [];
        $domainId = (int)($_GET['domain_id'] ?? 0);
        if ($domainId > 0) { $where[] = 'sn.domain_id=?'; $params[] = $domainId; }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $digits = (string)preg_replace('/\D+/', '', $q);
            $where[] = '(sn.number_e164 LIKE ? OR sn.number_e164 LIKE ? OR sn.label LIKE ? OR sn.carrier LIKE ? OR sn.dest LIKE ? OR nu.ns_user LIKE ? OR nd.domain LIKE ?)';
            array_push($params, $like, '%' . ($digits !== '' ? $digits : $q) . '%', $like, $like, $like, $like, $like);
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(1000, max(1, (int)($_GET['per_page'] ?? 50)));
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $fromSql = 'FROM sms_numbers sn LEFT JOIN ns_domains nd ON nd.id=sn.domain_id LEFT JOIN ns_users nu ON nu.id=sn.ns_user_id';
        $cs = $pdo->prepare("SELECT COUNT(*) {$fromSql} {$whereSql}");
        $cs->execute($params);
        $total = (int)$cs->fetchColumn();
        $offset = ($page - 1) * $perPage;
        $s = $pdo->prepare("SELECT sn.*, nd.domain AS domain_name, nu.ns_user {$fromSql} {$whereSql} ORDER BY nd.domain, sn.number_e164, sn.id LIMIT {$perPage} OFFSET {$offset}");
        $s->execute($params);
        r_ok($app, [
            'items' => array_map(fn($n) => [
                'id' => (int)$n['id'], 'number' => $n['number_e164'], 'label' => $n['label'],
                'domain_id' => $n['domain_id'] ? (int)$n['domain_id'] : null, 'domain' => $n['domain_name'] ?? '',
                'ns_user_id' => $n['ns_user_id'] ? (int)$n['ns_user_id'] : null, 'ns_user' => $n['ns_user'] ?? '',
                'carrier' => $n['carrier'], 'application' => $n['application'], 'dest' => $n['dest'],
                'mms_capable' => (bool)$n['mms_capable'], 'is_active' => (bool)$n['is_active'],
            ], $s->fetchAll()),
            'total' => $total, 'page' => $page, 'per_page' => $perPage,
            'pages' => max(1, (int)ceil($total / $perPage)),
        ]);
        return true;
    }
    if (preg_match('#^api/admin/ns/numbers/(\d+)$#', $path, $m) && $method === 'PUT') {
        $b = $app->bodyJson();
        $sets = [];
        if (isset($b['label'])) $sets['label'] = trim((string)$b['label']);
        if (isset($b['ns_user_id'])) $sets['ns_user_id'] = $b['ns_user_id'] ? (int)$b['ns_user_id'] : null;
        if (isset($b['is_active'])) $sets['is_active'] = $b['is_active'] ? 1 : 0;
        if (isset($b['mms_capable'])) $sets['mms_capable'] = $b['mms_capable'] ? 1 : 0;
        if ($sets) {
            $sql = implode(', ', array_map(fn($k) => "$k=?", array_keys($sets)));
            $pdo->prepare("UPDATE sms_numbers SET $sql, updated_at=datetime('now') WHERE id=?")->execute([...array_values($sets), (int)$m[1]]);
        }
        r_ok($app, ['ok' => true]);
        return true;
    }
    if ($path === 'api/admin/sync/reference' && $method === 'POST') {
        try {
            $stats = $sync->syncReferenceData();
            $worker->enqueue('contacts_pull', [], 1);
            r_ok($app, ['ok' => true, 'stats' => $stats]);
        } catch (Throwable $e) {
            $app->fail('admin_sync_reference', 'We couldn’t sync with NetSapiens just now. Please check the connection in Test Tools.', $e);
        }
        return true;
    }
    if ($path === 'api/admin/sync/threads' && $method === 'POST') {
        $b = $app->bodyJson();
        $ids = array_map('intval', (array)($b['ns_user_ids'] ?? []));
        if ($ids) {
            foreach ($ids as $id) $worker->enqueue('sync_ns_user', ['ns_user_id' => $id, 'fetch_messages' => true], 2);
        } else {
            $worker->enqueue('reconcile', [], 1);
        }
        r_ok($app, ['ok' => true]);
        return true;
    }

    // ---- Settings ----
    if ($path === 'api/admin/settings' && $method === 'GET') {
        $rows = $pdo->query("SELECT key, value FROM app_settings")->fetchAll();
        $overrides = [];
        foreach ($rows as $r) $overrides[$r['key']] = $r['value'];
        r_ok($app, [
            'app_name' => $app->config['app_name'],
            'features' => $app->config['features'],
            'overrides' => $overrides,
            'problems' => $app->configProblems(),
            'config_summary' => [
                'default_country' => $app->config['default_country'],
                'default_timezone' => $app->config['default_timezone'],
                'mms_max_bytes' => $app->config['mms']['max_bytes'],
                'mms_max_dimension' => $app->config['mms']['max_dimension'],
                'bulk_rate_per_minute' => $app->config['bulk']['rate_per_minute'],
                'auto_reply_cooldown_minutes' => $app->config['auto_reply']['cooldown_minutes'],
                'provider_tags' => $app->config['provider_tags'],
                'ns_new_session_strategy' => $app->config['ns']['new_session_strategy'],
                'ns_mms_empty_message_mode' => $app->config['ns']['mms_empty_message_mode'],
                'subscription_scope' => $app->config['ns']['subscription_scope'],
                'email_mode' => $app->config['email']['mode'],
                'retention' => $app->config['retention'],
                'webhook_url' => $app->webhookUrl(),
                'public_base_url' => $app->baseUrl(),
            ],
        ]);
        return true;
    }
    if ($path === 'api/admin/settings' && $method === 'PUT') {
        $b = $app->bodyJson();
        if (isset($b['app_name'])) {
            $pdo->prepare("INSERT INTO app_settings(key, value) VALUES('app_name',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value")
                ->execute([trim((string)$b['app_name'])]);
        }
        if (isset($b['features']) && is_array($b['features'])) {
            foreach ($b['features'] as $k => $v) {
                if (!in_array($k, ['bulk', 'mms', 'email_notifications', 'auto_replies', 'scheduled', 'contacts_sync'], true)) continue;
                $pdo->prepare("INSERT INTO app_settings(key, value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value")
                    ->execute(['feature.' . $k, $v ? '1' : '0']);
            }
        }
        r_ok($app, ['ok' => true, 'message' => 'Settings saved.']);
        return true;
    }

    // ---- Test tools ----
    if ($path === 'api/admin/test/connection' && $method === 'POST') {
        try {
            $res = $ns->checkConnection();
            r_ok($app, ['ok' => true, 'result' => $res, 'adapter_notes' => NsClient::adapterNotes()]);
        } catch (Throwable $e) {
            $ref = $app->logger->log('error', (int)$user['id'], 'test_connection', 'Connection check failed.', $e);
            r_ok($app, ['ok' => false, 'error' => 'Could not reach NetSapiens. Check NS_SERVER / NS_API_KEY in .env.', 'ref' => $ref, 'detail' => $e->getMessage()]);
        }
        return true;
    }
    if ($path === 'api/admin/test/numbers' && $method === 'GET') {
        try {
            $numbers = $ns->listSmsNumbersSystem();
            r_ok($app, ['ok' => true, 'numbers' => $numbers]);
        } catch (Throwable $e) {
            r_ok($app, ['ok' => false, 'error' => 'Could not list numbers: ' . $e->getMessage()]);
        }
        return true;
    }
    if ($path === 'api/admin/test/send-sms' && $method === 'POST') {
        $b = $app->bodyJson();
        $numId = (int)($b['sms_number_id'] ?? 0);
        $to = Util::toE164((string)($b['to'] ?? ''), $app->config['default_country'], $app->config['country_calling_codes']);
        if (!$numId || $to === null) { r_err($app, 'Please choose a sending number and enter a valid destination.'); return true; }
        $number = $pdo->query("SELECT * FROM sms_numbers WHERE id={$numId}")->fetch();
        $nsUser = $number ? $sender->resolveNsUserForNumber($number) : null;
        if (!$number || !$nsUser) { r_err($app, 'That number isn’t linked to a NetSapiens user yet. Sync reference data first.'); return true; }
        $convId = $store->findOrCreateConversation((int)$number['id'], $to);
        $r = $sender->sendSms($user, $number, $nsUser, $convId, $to, (string)($b['message'] ?? 'Test message from SMS Hub'));
        r_ok($app, ['ok' => !empty($r['ok']), 'error' => $r['error'] ?? null, 'message_id' => $r['message_id'] ?? null, 'conversation_id' => $convId,
            'note' => '202 Accepted from NetSapiens means accepted/queued — not delivered. Watch the thread for a reported status.']);
        return true;
    }
    if ($path === 'api/admin/test/send-mms' && $method === 'POST') {
        $numId = (int)($_POST['sms_number_id'] ?? 0);
        $to = Util::toE164((string)($_POST['to'] ?? ''), $app->config['default_country'], $app->config['country_calling_codes']);
        if (!$numId || $to === null) { r_err($app, 'Please choose a sending number and enter a valid destination.'); return true; }
        $up = r_uploaded_bytes('file');
        if (!$up) { r_err($app, 'Please choose a photo.'); return true; }
        $result = (new ImageProcessor($app->config['mms']))->process($up['bytes']);
        if (!$result['ok']) { r_err($app, $result['error']); return true; }
        $mediaId = $store->saveMediaFile($result['bytes'], $result['mime'], substr($up['name'], 0, 120), 'upload', (int)$user['id']);
        $number = $pdo->query("SELECT * FROM sms_numbers WHERE id={$numId}")->fetch();
        $nsUser = $number ? $sender->resolveNsUserForNumber($number) : null;
        if (!$number || !$nsUser) { r_err($app, 'That number isn’t linked to a NetSapiens user yet.'); return true; }
        $convId = $store->findOrCreateConversation((int)$number['id'], $to);
        $media = $pdo->query("SELECT * FROM media WHERE id={$mediaId}")->fetch();
        $text = trim((string)($_POST['message'] ?? ''));
        $mode = (string)($_POST['mode'] ?? 'media_now'); // media_now | mms_with_text
        $r = $mode === 'media_now'
            ? $sender->sendMediaNow($user, $number, $nsUser, $convId, $to, $text, $media)
            : $sender->sendMms($user, $number, $nsUser, $convId, $to, $text, $media);
        r_ok($app, [
            'ok' => true, 'result' => $r,
            'image' => ['mime' => $result['mime'], 'width' => $result['width'], 'height' => $result['height'], 'size' => $result['size'], 'resized' => $result['resized']],
            'mms_empty_message_mode' => $app->config['ns']['mms_empty_message_mode'],
            'note' => 'If the MMS failed, try NS_MMS_EMPTY_MESSAGE_MODE=placeholder in config/app.php and re-test — the docs example sends the word "media" as the message.',
        ]);
        return true;
    }
    if ($path === 'api/admin/test/image-preview' && $method === 'POST') {
        $up = r_uploaded_bytes('file');
        if (!$up) { r_err($app, 'Please choose a photo to preview.'); return true; }
        $result = (new ImageProcessor($app->config['mms']))->process($up['bytes']);
        if (!$result['ok']) { r_err($app, $result['error']); return true; }
        // Thumbnail for preview (max 420px) so the page stays light.
        $thumbB64 = '';
        $img = @imagecreatefromstring($result['bytes']);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $scale = min(1.0, 420 / max($w, $h, 1));
            $tw = max(1, (int)round($w * $scale)); $th = max(1, (int)round($h * $scale));
            $canvas = imagecreatetruecolor($tw, $th);
            if ($result['mime'] === 'image/png') { imagealphablending($canvas, false); imagesavealpha($canvas, true); }
            imagecopyresampled($canvas, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
            ob_start();
            if ($result['mime'] === 'image/png') imagepng($canvas);
            elseif ($result['mime'] === 'image/gif') imagegif($canvas);
            else imagejpeg($canvas, null, 82);
            $thumbB64 = base64_encode((string)ob_get_clean());
            $canvas = null; $img = null; // imagedestroy() deprecated/no-op since PHP 8.5
        }
        r_ok($app, [
            'original_size' => strlen($up['bytes']),
            'processed' => ['mime' => $result['mime'], 'width' => $result['width'], 'height' => $result['height'], 'size' => $result['size'], 'resized' => $result['resized'], 'animated' => $result['animated'], 'note' => $result['note'] ?? ''],
            'limits' => ['max_bytes' => $app->config['mms']['max_bytes'], 'max_dimension' => $app->config['mms']['max_dimension']],
            'preview_data_url' => $thumbB64 !== '' ? 'data:' . $result['mime'] . ';base64,' . $thumbB64 : null,
        ]);
        return true;
    }
    if ($path === 'api/admin/test/simulate-webhook' && $method === 'POST') {
        $b = $app->bodyJson();
        $payload = $b['payload'] ?? null;
        if ($payload === null && isset($b['payload_json'])) {
            $payload = json_decode((string)$b['payload_json'], true);
        }
        if ($payload === null) { r_err($app, 'Please paste a webhook payload (JSON).'); return true; }
        $raw = is_string($payload) ? $payload : (string)json_encode($payload);
        $pdo->prepare("INSERT INTO webhook_events(secret_ok, model_hint, payload_hash, payload, status) VALUES(1,'simulated',?,?,'received')")
            ->execute([hash('sha256', $raw), $raw]);
        $eid = (int)$pdo->lastInsertId();
        $worker->enqueue('webhook_process', ['event_id' => $eid], 3);
        r_ok($app, ['ok' => true, 'event_id' => $eid, 'message' => 'Simulated event queued. Check Recent webhook events / Inbox after the worker ticks.']);
        return true;
    }
    if ($path === 'api/admin/test/webhook-events' && $method === 'GET') {
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
        $rows = $pdo->query("SELECT * FROM webhook_events ORDER BY id DESC LIMIT {$limit}")->fetchAll();
        r_ok($app, array_map(fn($e) => [
            'id' => (int)$e['id'], 'secret_ok' => (bool)$e['secret_ok'], 'model_hint' => $e['model_hint'],
            'domain' => $e['domain'], 'ns_user' => $e['ns_user'], 'status' => $e['status'],
            'error' => $e['error'], 'received_at' => $e['received_at'], 'processed_at' => $e['processed_at'],
            'payload' => json_decode($e['payload'], true),
        ], $rows));
        return true;
    }
    if ($path === 'api/admin/test/subscriptions' && $method === 'GET') {
        try {
            $live = $ns->listSubscriptions();
        } catch (Throwable $e) { $live = ['__error' => $e->getMessage()]; }
        $local = $pdo->query("SELECT * FROM subscriptions ORDER BY id")->fetchAll();
        r_ok($app, ['live' => $live, 'local' => array_map(fn($s) => [
            'id' => (int)$s['id'], 'ns_id' => $s['ns_subscription_id'], 'model' => $s['model'],
            'domain' => $s['domain_filter'], 'user' => $s['user_filter'], 'post_url' => $s['post_url'],
            'status' => $s['status'], 'expires_at' => $s['expires_at'], 'last_checked_at' => $s['last_checked_at'],
        ], $local), 'expected_post_url' => $app->webhookUrl()]);
        return true;
    }
    if ($path === 'api/admin/test/subscriptions-ensure' && $method === 'POST') {
        try {
            $results = $sync->ensureSubscriptions();
            r_ok($app, ['ok' => true, 'results' => $results]);
        } catch (Throwable $e) {
            $app->fail('subscriptions_ensure', 'We couldn’t set up the webhook subscriptions. Check the connection and your API key scope.', $e);
        }
        return true;
    }
    if ($path === 'api/admin/test/subscriptions-check' && $method === 'POST') {
        try {
            $results = $sync->checkAndRenewSubscriptions();
            r_ok($app, ['ok' => true, 'results' => $results]);
        } catch (Throwable $e) {
            $app->fail('subscriptions_check', 'We couldn’t check the subscriptions just now.', $e);
        }
        return true;
    }
    if ($path === 'api/admin/test/email' && $method === 'POST') {
        $b = $app->bodyJson();
        $to = trim((string)($b['to'] ?? ''));
        if (!str_contains($to, '@')) { r_err($app, 'Please enter a valid email address.'); return true; }
        $pdo->prepare("INSERT INTO email_log(to_address, subject, status) VALUES(?,?,'queued')")
            ->execute([$to, 'Test email from ' . $app->config['app_name']]);
        $logId = (int)$pdo->lastInsertId();
        $worker->enqueue('email_send', [
            'kind' => 'test', 'to' => $to, 'subject' => 'Test email from ' . $app->config['app_name'],
            'body' => "This is a test email from {$app->config['app_name']}.\n\nMode: {$app->config['email']['mode']}. If mode is \"log\", the message was saved as .eml under data/emails/.",
            'message_id' => null, 'media_id' => null, 'email_log_id' => $logId,
        ], 2);
        r_ok($app, ['ok' => true, 'message' => 'Test email queued. Check Error Logs / email status in the dashboard if it fails.']);
        return true;
    }

    // ---- Error logs ----
    if ($path === 'api/admin/error-logs' && $method === 'GET') {
        $where = ['1=1']; $params = [];
        if (!empty($_GET['level'])) { $where[] = 'el.level=?'; $params[] = $_GET['level']; }
        if (!empty($_GET['user_id'])) { $where[] = 'el.app_user_id=?'; $params[] = (int)$_GET['user_id']; }
        if (!empty($_GET['action'])) { $where[] = 'el.action LIKE ?'; $params[] = '%' . $_GET['action'] . '%'; }
        if (!empty($_GET['q'])) { $where[] = '(el.summary LIKE ? OR el.detail LIKE ? OR el.ref_id LIKE ?)'; $q = '%' . $_GET['q'] . '%'; $params[] = $q; $params[] = $q; $params[] = $q; }
        if (!empty($_GET['from'])) { $where[] = 'el.created_at>=?'; $params[] = $_GET['from']; }
        if (!empty($_GET['to'])) { $where[] = 'el.created_at<=?'; $params[] = $_GET['to']; }
        $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));
        $s = $pdo->prepare("SELECT el.*, u.email AS user_email FROM error_logs el LEFT JOIN users u ON u.id=el.app_user_id WHERE " . implode(' AND ', $where) . " ORDER BY el.id DESC LIMIT {$limit}");
        $s->execute($params);
        r_ok($app, array_map(fn($r) => [
            'id' => (int)$r['id'], 'ref_id' => $r['ref_id'], 'level' => $r['level'],
            'user_email' => $r['user_email'] ?? '', 'action' => $r['action'], 'summary' => $r['summary'],
            'detail' => $r['detail'], 'context' => json_decode((string)$r['context'], true),
            'ip' => $r['ip'], 'created_at' => $r['created_at'],
        ], $s->fetchAll()));
        return true;
    }
    if ($path === 'api/admin/error-logs/export' && $method === 'GET') {
        $rows = $pdo->query("SELECT el.*, u.email AS user_email FROM error_logs el LEFT JOIN users u ON u.id=el.app_user_id ORDER BY el.id DESC LIMIT 5000")->fetchAll();
        $headers = ['reference', 'time_utc', 'level', 'user', 'action', 'summary', 'detail'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = array_map(fn($v) => Util::neutralizeCell($v), [$r['ref_id'], $r['created_at'], $r['level'], $r['user_email'] ?? '', $r['action'], $r['summary'], $r['detail']]);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="error-logs.csv"');
        echo r_csv_bytes($headers, $out);
        return true;
    }

    // ---- System dashboard ----
    if ($path === 'api/admin/dashboard' && $method === 'GET') {
        $jobs = [];
        foreach ($pdo->query("SELECT status, COUNT(*) c FROM jobs GROUP BY status")->fetchAll() as $r) $jobs[$r['status']] = (int)$r['c'];
        $byType = [];
        foreach ($pdo->query("SELECT type, status, COUNT(*) c FROM jobs WHERE status IN ('queued','processing','failed') GROUP BY type, status")->fetchAll() as $r) {
            $byType[$r['type']][$r['status']] = (int)$r['c'];
        }
        $lastWebhook = $pdo->query("SELECT * FROM webhook_events ORDER BY id DESC LIMIT 1")->fetch();
        $webhook24 = (int)$pdo->query("SELECT COUNT(*) FROM webhook_events WHERE received_at > datetime('now','-24 hours')")->fetchColumn();
        $emailFailed = (int)$pdo->query("SELECT COUNT(*) FROM email_log WHERE status='failed'")->fetchColumn();
        $recentErrors = $pdo->query("SELECT ref_id, level, action, summary, created_at FROM error_logs ORDER BY id DESC LIMIT 10")->fetchAll();
        $subs = $pdo->query("SELECT model, domain_filter, status, expires_at FROM subscriptions ORDER BY id")->fetchAll();
        r_ok($app, [
            'totals' => [
                'users' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active=1")->fetchColumn(),
                'numbers' => (int)$pdo->query("SELECT COUNT(*) FROM sms_numbers WHERE is_active=1")->fetchColumn(),
                'conversations' => (int)$pdo->query("SELECT COUNT(*) FROM conversations")->fetchColumn(),
                'messages' => (int)$pdo->query("SELECT COUNT(*) FROM messages")->fetchColumn(),
                'scheduled_pending' => (int)$pdo->query("SELECT COUNT(*) FROM scheduled_messages WHERE status='pending'")->fetchColumn(),
            ],
            'jobs' => $jobs, 'jobs_by_type' => $byType,
            'email_failed' => $emailFailed,
            'webhook' => [
                'events_24h' => $webhook24,
                'last_event_at' => $lastWebhook['received_at'] ?? null,
                'last_status' => $lastWebhook['status'] ?? null,
                'last_secret_ok' => $lastWebhook ? (bool)$lastWebhook['secret_ok'] : null,
            ],
            'subscriptions' => array_map(fn($s) => ['model' => $s['model'], 'domain' => $s['domain_filter'], 'status' => $s['status'], 'expires_at' => $s['expires_at']], $subs),
            'recent_errors' => array_map(fn($e) => ['ref' => $e['ref_id'], 'level' => $e['level'], 'action' => $e['action'], 'summary' => $e['summary'], 'created_at' => $e['created_at']], $recentErrors),
            'problems' => $app->configProblems(),
        ]);
        return true;
    }

    return false;
}
