<?php
declare(strict_types=1);

require_once __DIR__ . '/factory.php';
require_once __DIR__ . '/Xlsx.php';

function r_ok(App $app, mixed $data, int $status = 200): void { $app->json(['data' => $data], $status); }
function r_err(App $app, string $msg, int $status = 422, string $code = 'validation'): void { $app->json(['error' => $msg, 'code' => $code], $status); }

function r_user_public(array $u): array
{
    return [
        'id' => (int)$u['id'], 'email' => $u['email'], 'display_name' => $u['display_name'],
        'role' => $u['role'], 'timezone' => $u['timezone'] ?? 'Asia/Manila',
        'time_format' => (($u['time_format'] ?? '12') === '24' ? '24' : '12'),
        'browser_notifications' => (bool)($u['browser_notifications'] ?? 0),
    ];
}

function r_visible_clause(App $app, array $user, string $numberAlias = 'c.sms_number_id'): array
{
    if ($app->isAdmin($user)) return ['1=1', []];
    $ids = $app->visibleNumberIds($user) ?? [];
    if (!$ids) return ['0=1', []];
    return [$numberAlias . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
}

function r_serialize_message(App $app, array $m, ?string $convRemoteName = null): array
{
    $media = null;
    if (!empty($m['media_id'])) {
        $s = $app->pdo->prepare("SELECT * FROM media WHERE id=?");
        $s->execute([$m['media_id']]);
        $row = $s->fetch();
        if ($row) {
            $media = [
                'id' => (int)$row['id'], 'mime' => $row['mime'], 'size' => (int)$row['size_bytes'],
                'width' => (int)$row['width'], 'height' => (int)$row['height'],
                'name' => $row['original_name'], 'unavailable' => (bool)$row['unavailable'],
                'animated' => (bool)$row['is_animated_gif'],
                'url' => (trim((string)(parse_url($app->baseUrl(), PHP_URL_PATH) ?? ''), '/') === '' ? '' : '/' . trim((string)parse_url($app->baseUrl(), PHP_URL_PATH), '/')) . '/api/media/' . $row['id'],
                'download_url' => (trim((string)(parse_url($app->baseUrl(), PHP_URL_PATH) ?? ''), '/') === '' ? '' : '/' . trim((string)parse_url($app->baseUrl(), PHP_URL_PATH), '/')) . '/api/media/' . $row['id'] . '?download=1',
            ];
        }
    }
    $sentBy = null;
    if (!empty($m['sent_by_app_user_id'])) {
        $s = $app->pdo->prepare("SELECT display_name, email FROM users WHERE id=?");
        $s->execute([$m['sent_by_app_user_id']]);
        $u = $s->fetch();
        if ($u) $sentBy = ['id' => (int)$m['sent_by_app_user_id'], 'name' => $u['display_name'] !== '' ? $u['display_name'] : $u['email']];
    }
    return [
        'id' => (int)$m['id'], 'client_id' => $m['client_id'] ?? null, 'conversation_id' => (int)$m['conversation_id'],
        'direction' => $m['direction'], 'type' => $m['type'], 'body' => $m['body'],
        'status' => $m['status_norm'], 'status_raw' => $m['status_raw'],
        'media' => $media, 'from_number' => $m['from_number'], 'to_number' => $m['to_number'],
        'sent_at' => $m['sent_at'], 'sent_by' => $sentBy,
        'delivered_at' => $m['delivered_at'] ?? null, 'read_at' => $m['read_at'] ?? null,
        'segments' => (int)$m['segments'], 'encoding' => $m['encoding'],
    ];
}

function r_serialize_conversation(App $app, MessagingService $store, array $user, array $c): array
{
    $name = $store->contactName($c['remote_number'], (int)$c['sms_number_id'], (int)$user['id']);
    $blocked = (bool)($c['is_blocked'] ?? 0);
    return [
        'id' => (int)$c['id'], 'sms_number_id' => (int)$c['sms_number_id'],
        'sms_number' => $c['number_e164'], 'sms_number_label' => $c['label'] ?? '',
        'remote_number' => $c['remote_number'],
        'name' => $name !== '' ? $name : Util::prettyPhone($c['remote_number']),
        'contact_name' => $name,
        'last_message_at' => $c['last_message_at'], 'last_preview' => $c['last_preview'],
        'last_type' => $c['last_type'], 'last_direction' => $c['last_direction'],
        'unread' => (int)($c['unread'] ?? 0),
        'pinned' => (bool)($c['is_pinned'] ?? 0), 'archived' => (bool)($c['is_archived'] ?? 0),
        'folder_id' => isset($c['folder_id']) && $c['folder_id'] !== null ? (int)$c['folder_id'] : null,
        'history_complete' => (bool)$c['history_complete'],
        'blocked' => $blocked,
    ];
}

/** Conversation list SQL (shared by inbox + search-conversations). */
function r_conversations_query(App $app, array $user, array $opts): array
{
    [$visClause, $visParams] = r_visible_clause($app, $user);
    $where = [$visClause];
    $params = $visParams;
    $tab = $opts['tab'] ?? 'all';
    $blockedExists = "EXISTS(SELECT 1 FROM blocked_numbers b WHERE b.sms_number_id=c.sms_number_id AND b.phone_e164=c.remote_number)";
    if ($tab === 'blocked') {
        $where[] = $blockedExists;
    } else {
        $where[] = "NOT $blockedExists";
        if ($tab === 'archived') $where[] = "COALESCE(st.is_archived,0)=1";
        else $where[] = "COALESCE(st.is_archived,0)=0";
    }
    if (!empty($opts['folder_id'])) { $where[] = "st.folder_id=?"; $params[] = (int)$opts['folder_id']; }
    if (!empty($opts['sms_number_id'])) { $where[] = "c.sms_number_id=?"; $params[] = (int)$opts['sms_number_id']; }
    $unreadExpr = "(SELECT COUNT(*) FROM messages m WHERE m.conversation_id=c.id AND m.direction='in'
                     AND (st.last_read_message_id IS NULL OR m.id > st.last_read_message_id))";
    if ($tab === 'unread') $where[] = "$unreadExpr > 0";
    if (!empty($opts['q'])) {
        $like = '%' . ($opts['q']) . '%';
        $where[] = "(c.remote_number LIKE ? OR c.remote_name LIKE ? OR c.last_preview LIKE ?)";
        $params[] = $like; $params[] = $like; $params[] = $like;
    }
    $sql = "SELECT c.*, sn.number_e164, sn.label, COALESCE(st.is_pinned,0) AS is_pinned,
              COALESCE(st.is_archived,0) AS is_archived, st.folder_id,
              $unreadExpr AS unread, CASE WHEN $blockedExists THEN 1 ELSE 0 END AS is_blocked
            FROM conversations c JOIN sms_numbers sn ON sn.id=c.sms_number_id
            LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
            WHERE " . implode(' AND ', $where) . "
            ORDER BY COALESCE(st.is_pinned,0) DESC, COALESCE(c.last_message_at,'') DESC, c.id DESC";
    array_unshift($params, (int)$user['id']); // st param position is after SELECT; params order follows SQL text order
    // NOTE: PDO binds by order of appearance: st.app_user_id appears in JOIN (before WHERE),
    // while visible params appear in WHERE — so prepend user id is correct only if no
    // params appear before the JOIN. They don't. WHERE params follow.
    return [$sql, $params];
}

function r_get_state_row(App $app, int $convId, int $userId): ?array
{
    $s = $app->pdo->prepare("SELECT * FROM conversation_user_state WHERE conversation_id=? AND app_user_id=?");
    $s->execute([$convId, $userId]);
    return $s->fetch() ?: null;
}

function r_set_state(App $app, int $convId, int $userId, array $fields): void
{
    $existing = r_get_state_row($app, $convId, $userId);
    if (!$existing) {
        $app->pdo->prepare("INSERT INTO conversation_user_state(conversation_id, app_user_id) VALUES(?,?)")
            ->execute([$convId, $userId]);
    }
    foreach ($fields as $k => $v) {
        $allowed = ['last_read_message_id', 'last_read_at', 'is_pinned', 'is_archived', 'folder_id'];
        if (!in_array($k, $allowed, true)) continue;
        $app->pdo->prepare("UPDATE conversation_user_state SET {$k}=? WHERE conversation_id=? AND app_user_id=?")
            ->execute([$v, $convId, $userId]);
    }
}

function r_uploaded_bytes(string $field): ?array
{
    if (!isset($_FILES[$field]) || !is_uploaded_file($_FILES[$field]['tmp_name'] ?? '')) {
        // In CLI tests $_FILES may point to plain files; accept readable tmp paths.
        if (!empty($_FILES[$field]['tmp_name']) && is_file($_FILES[$field]['tmp_name'])) {
            return ['bytes' => (string)file_get_contents($_FILES[$field]['tmp_name']), 'name' => $_FILES[$field]['name'] ?? 'upload', 'mime' => $_FILES[$field]['type'] ?? ''];
        }
        return null;
    }
    return ['bytes' => (string)file_get_contents($_FILES[$field]['tmp_name']), 'name' => $_FILES[$field]['name'] ?? 'upload', 'mime' => $_FILES[$field]['type'] ?? ''];
}

/** Parse CSV bytes -> [headers[], rows[]] with header normalisation. */
function r_parse_csv(string $bytes): array
{
    $rows = [];
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $bytes);
    rewind($stream);
    while (($line = fgetcsv($stream, null, ',', '"', '')) !== false) { // explicit escape '' is required on PHP 8.5+
        $rows[] = array_map(fn($v) => Util::deneutralizeCell((string)$v), $line);
    }
    fclose($stream);
    $rows = array_values(array_filter($rows, fn($r) => count(array_filter($r, fn($v) => trim((string)$v) !== '')) > 0));
    if (!$rows) return [[], []];
    $headers = array_map(fn($h) => strtolower(trim((string)$h)), $rows[0]);
    return [$headers, array_slice($rows, 1)];
}

/** Rows from an uploaded spreadsheet (xlsx or csv). */
function r_spreadsheet_rows(array $upload): array
{
    $name = strtolower($upload['name'] ?? '');
    $bytes = $upload['bytes'];
    $isZip = str_starts_with($bytes, "PK\x03\x04");
    if ($isZip || str_ends_with($name, '.xlsx')) {
        $tmp = tempnam(sys_get_temp_dir(), 'upl') . '.xlsx';
        file_put_contents($tmp, $bytes);
        try { $rows = Xlsx::read($tmp); } finally { @unlink($tmp); }
        $rows = array_values(array_filter($rows, fn($r) => count(array_filter($r, fn($v) => trim((string)$v) !== '')) > 0));
        if (!$rows) return [[], []];
        $headers = array_map(fn($h) => strtolower(trim((string)$h)), $rows[0]);
        return [$headers, array_slice($rows, 1)];
    }
    return r_parse_csv($bytes);
}

function r_header_index(array $headers, array $aliases): ?int
{
    foreach ($aliases as $a) {
        $i = array_search($a, $headers, true);
        if ($i !== false) return $i;
    }
    return null;
}

/** Classify bulk rows: invalid / duplicate / blocked / opted_out / valid (+render). */
function r_bulk_classify(App $app, SendService $sender, int $smsNumberId, array $headers, array $dataRows, string $templateBody): array
{
    $numIdx = r_header_index($headers, ['number', 'phonenumber', 'phone', 'msisdn', 'recipient', 'destination']);
    $nameIdx = r_header_index($headers, ['name', 'contact', 'full_name']);
    $firstIdx = r_header_index($headers, ['first_name', 'firstname']);
    $lastIdx = r_header_index($headers, ['last_name', 'lastname']);
    if ($numIdx === null) $numIdx = 0;
    $seen = [];
    $out = [];
    $rowNo = 0;
    $cc = $app->config['country_calling_codes'];
    $defCountry = $app->config['default_country'];
    foreach ($dataRows as $row) {
        $rowNo++;
        $rawPhone = (string)($row[$numIdx] ?? '');
        $name = '';
        if ($nameIdx !== null) $name = (string)($row[$nameIdx] ?? '');
        if ($name === '' && ($firstIdx !== null || $lastIdx !== null)) {
            $name = trim(((string)($row[$firstIdx] ?? '')) . ' ' . ((string)($row[$lastIdx] ?? '')));
        }
        $variables = [];
        foreach ($headers as $i => $h) {
            if ($h === '' || in_array($i, [$numIdx, $nameIdx, $firstIdx, $lastIdx], true)) continue;
            $variables[$h] = (string)($row[$i] ?? '');
        }
        if ($firstIdx !== null) $variables['first_name'] = (string)($row[$firstIdx] ?? '');
        if ($lastIdx !== null) $variables['last_name'] = (string)($row[$lastIdx] ?? '');
        if ($name !== '') {
            $parts = preg_split('/\s+/', trim($name)) ?: [];
            $variables['name'] = trim($name);
            $variables['first_name'] = $variables['first_name'] ?? ($parts[0] ?? '');
            $variables['last_name'] = $variables['last_name'] ?? (isset($parts[1]) ? implode(' ', array_slice($parts, 1)) : '');
        }
        $e164 = Util::toE164($rawPhone, $defCountry, $cc);
        $rendered = (string)preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($m) use ($variables) {
            return $variables[$m[1]] ?? $m[0];
        }, $templateBody);
        $classification = 'valid'; $reason = '';
        if ($e164 === null) { $classification = 'invalid'; $reason = 'Not a valid phone number.'; }
        elseif (isset($seen[$e164])) { $classification = 'duplicate'; $reason = 'Duplicate row in this file.'; }
        elseif ($sender->isBlocked($smsNumberId, $e164)) { $classification = 'blocked'; $reason = 'Blocked number.'; }
        elseif ($sender->isOptedOut($smsNumberId, $e164)) { $classification = 'opted_out'; $reason = 'Opted out (STOP).'; }
        if ($e164 !== null) $seen[$e164] = true;
        $seg = $e164 !== null ? Segments::count($rendered) : ['segments' => 0, 'encoding' => ''];
        $out[] = [
            'row_no' => $rowNo, 'phone_raw' => $rawPhone, 'phone_e164' => $e164 ?? '',
            'name' => $name, 'variables' => $variables, 'rendered_body' => $rendered,
            'classification' => $classification, 'reason' => $reason, 'segments' => $seg['segments'],
        ];
    }
    return $out;
}

function r_download(App $app, string $path, string $filename, string $mime): void
{
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}

function r_csv_bytes(array $headers, array $rows): string
{
    $stream = fopen('php://memory', 'r+');
    fputcsv($stream, array_map(fn($h) => Util::neutralizeCell($h), $headers), ',', '"', '');
    foreach ($rows as $r) fputcsv($stream, array_map(fn($v) => Util::neutralizeCell($v), $r), ',', '"', '');
    rewind($stream);
    $out = stream_get_contents($stream);
    fclose($stream);
    return (string)$out;
}

function route_request(array $svc, string $method, string $path): void
{
    /** @var App $app */ $app = $svc['app'];
    /** @var NsClient $ns */ $ns = $svc['ns'];
    /** @var MessagingService $store */ $store = $svc['store'];
    /** @var SyncService $sync */ $sync = $svc['sync'];
    /** @var SendService $sender */ $sender = $svc['sender'];
    /** @var ProcessingService $processing */ $processing = $svc['processing'];
    /** @var Worker $worker */ $worker = $svc['worker'];
    $pdo = $app->pdo;
    $path = trim($path, '/');
    $feature = fn(string $k): bool => !empty($app->config['features'][$k]);

    // ---------------- Public ----------------
    if ($path === 'api/health') { r_ok($app, ['ok' => true, 'time' => Util::nowUtc()]); return; }

    if ($path === 'api/config' && $method === 'GET') {
        $user = $app->currentUser();
        r_ok($app, [
            'app_name' => $app->config['app_name'], 'app_tagline' => $app->config['app_tagline'],
            'features' => $app->config['features'],
            'default_country' => $app->config['default_country'], 'default_timezone' => $app->config['default_timezone'],
            'mms' => ['max_bytes' => $app->config['mms']['max_bytes'], 'max_dimension' => $app->config['mms']['max_dimension']],
            'provider_tags' => $app->config['provider_tags'],
            'country_calling_codes' => $app->config['country_calling_codes'],
            'problems' => $user && $app->isAdmin($user) ? $app->configProblems() : [],
            'user_count' => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
        ]);
        return;
    }

    if ($path === 'api/auth/login' && $method === 'POST') {
        $b = $app->bodyJson();
        $res = $app->login((string)($b['email'] ?? ''), (string)($b['password'] ?? ''));
        if (!$res['ok']) { $app->logger->log('info', null, 'login_failed', 'A sign-in attempt failed.', null, ['email' => $b['email'] ?? '']); r_err($app, $res['error'], 401, 'login'); return; }
        r_ok($app, ['user' => r_user_public($res['user']), 'csrf_token' => $app->csrfToken()]);
        return;
    }

    if ($path === 'api/auth/logout' && $method === 'POST') {
        $app->requireUser(); $app->requireCsrf(); $app->logout(); r_ok($app, ['ok' => true]); return;
    }

    if ($path === 'api/auth/me' && $method === 'GET') {
        $user = $app->currentUser();
        if (!$user) { r_err($app, 'Please sign in to continue.', 401, 'unauthorized'); return; }
        $numbers = $app->isAdmin($user) ? null : $app->visibleNumberIds($user);
        $unread = 0;
        // Global unread across visible numbers (blocked threads excluded).
        $vis = $app->isAdmin($user) ? '1=1' : 'c.sms_number_id IN (' . ($numbers ? implode(',', array_fill(0, count($numbers), '?')) : 'NULL') . ')';
        $s = $pdo->prepare("SELECT COALESCE(SUM(sub.cnt),0) FROM (
            SELECT (SELECT COUNT(*) FROM messages m WHERE m.conversation_id=c.id AND m.direction='in'
              AND (st.last_read_message_id IS NULL OR m.id > st.last_read_message_id)) cnt
            FROM conversations c LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
            WHERE $vis AND COALESCE(st.is_archived,0)=0
              AND NOT EXISTS(SELECT 1 FROM blocked_numbers b WHERE b.sms_number_id=c.sms_number_id AND b.phone_e164=c.remote_number)) sub");
        $params = [(int)$user['id']];
        if (!$app->isAdmin($user) && $numbers) $params = array_merge($params, $numbers);
        $s->execute($params);
        $unread = (int)$s->fetchColumn();
        $notif = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE app_user_id=? AND is_read=0");
        $notif->execute([$user['id']]);
        r_ok($app, [
            'user' => r_user_public($user), 'csrf_token' => $app->csrfToken(),
            'unread_count' => $unread, 'notification_count' => (int)$notif->fetchColumn(),
            'is_admin' => $app->isAdmin($user),
        ]);
        return;
    }

    if ($path === 'api/auth/forgot' && $method === 'POST') {
        $b = $app->bodyJson();
        $email = strtolower(trim((string)($b['email'] ?? '')));
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email=? AND is_active=1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user) {
            $token = bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO password_resets(user_id, token_hash, expires_at) VALUES(?,?,datetime('now','+1 hour'))")
                ->execute([$user['id'], hash('sha256', $token)]);
            $link = $app->baseUrl() . '/#/reset/' . $token;
            $body = "Hello,\n\nUse this link within 1 hour to choose a new password:\n{$link}\n\nIf you didn't ask for this, you can ignore this email.";
            // Queue via email job using a synthetic log row (no message FK).
            $pdo->prepare("INSERT INTO email_log(to_address, subject, status) VALUES(?,?,'queued')")
                ->execute([$email, 'Reset your ' . $app->config['app_name'] . ' password']);
            $logId = (int)$pdo->lastInsertId();
            $worker->enqueue('email_send', ['kind' => 'password_reset', 'to' => $email, 'subject' => 'Reset your ' . $app->config['app_name'] . ' password', 'body' => $body, 'message_id' => null, 'media_id' => null, 'email_log_id' => $logId], 4);
        }
        // Always the same friendly answer (no account enumeration).
        r_ok($app, ['ok' => true, 'message' => "If an account exists for that email, we've sent reset instructions."]);
        return;
    }

    if ($path === 'api/auth/reset' && $method === 'POST') {
        $b = $app->bodyJson();
        $token = (string)($b['token'] ?? '');
        $new = (string)($b['password'] ?? '');
        if (strlen($new) < (int)$app->config['security']['password_min_length']) {
            r_err($app, 'Please choose a password at least ' . $app->config['security']['password_min_length'] . ' characters long.'); return;
        }
        $s = $pdo->prepare("SELECT * FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at > datetime('now')");
        $s->execute([hash('sha256', $token)]);
        $row = $s->fetch();
        if (!$row) { r_err($app, 'That reset link is invalid or has expired. Please request a new one.'); return; }
        $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")
            ->execute([Util::hashPassword($new), $row['user_id']]);
        $pdo->prepare("UPDATE password_resets SET used_at=datetime('now') WHERE id=?")->execute([$row['id']]);
        $pdo->prepare("DELETE FROM sessions WHERE user_id=?")->execute([$row['user_id']]);
        r_ok($app, ['ok' => true, 'message' => 'Your password has been updated. Please sign in.']);
        return;
    }

    // Webhook (secret in path). Respond fast; processing happens in a job.
    if (preg_match('#^api/webhook/(.+)$#', $path, $m) && $method === 'POST') {
        $secretOk = Util::secretEquals(urldecode($m[1]), (string)$app->config['webhook_secret']);
        $raw = $app->rawBody();
        $payload = json_decode($raw, true);
        $items = ProcessingService::itemsFromPayload($payload);
        $hint = $items ? ProcessingService::extractHints($items[0]) : [];
        $pdo->prepare(
            "INSERT INTO webhook_events(secret_ok, model_hint, payload_hash, payload, domain, ns_user, status)
             VALUES(?,?,?,?,?,?,?)"
        )->execute([
            $secretOk ? 1 : 0, (string)($hint['type'] ?? ''), hash('sha256', $raw),
            mb_strlen($raw) > 200000 ? substr($raw, 0, 200000) : $raw,
            (string)($hint['domain'] ?? ''), (string)($hint['user'] ?? ''), $secretOk ? 'received' : 'rejected',
        ]);
        $eventId = (int)$pdo->lastInsertId();
        http_response_code($secretOk ? 202 : 403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => $secretOk]);
        if ($secretOk) $worker->enqueue('webhook_process', ['event_id' => $eventId], 3);
        else $app->logger->log('error', null, 'webhook_bad_secret', 'A webhook arrived with the wrong secret.', null, ['ip' => $app->ip()]);
        return;
    }

    // Secure media link from email (token + expiry, permission inherited from token).
    if (preg_match('#^api/media/link/(.+)$#', $path, $m) && $method === 'GET') {
        $s = $pdo->prepare("SELECT ml.*, m.path, m.mime, m.original_name, m.unavailable FROM media_links ml JOIN media m ON m.id=ml.media_id WHERE ml.id=? AND ml.expires_at>datetime('now')");
        $s->execute([$m[1]]);
        $link = $s->fetch();
        $file = $link ? $store->mediaPath($link) : null;
        if (!$file) { r_err($app, 'This link has expired or is invalid.', 410, 'gone'); return; }
        r_download($app, $file, $link['original_name'] !== '' ? $link['original_name'] : 'photo', $link['mime'] ?: 'application/octet-stream');
        return;
    }

    // ---------------- Authenticated ----------------
    $user = $app->requireUser();
    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) $app->requireCsrf();

    if ($path === 'api/auth/change-password' && $method === 'POST') {
        $b = $app->bodyJson();
        if (!password_verify((string)($b['current'] ?? ''), $user['password_hash'])) { r_err($app, 'Your current password doesn’t match.'); return; }
        $new = (string)($b['password'] ?? '');
        if (strlen($new) < (int)$app->config['security']['password_min_length']) { r_err($app, 'Please choose a longer password.'); return; }
        $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([Util::hashPassword($new), $user['id']]);
        r_ok($app, ['ok' => true, 'message' => 'Password updated.']);
        return;
    }

    if ($path === 'api/account/preferences' && $method === 'POST') {
        $b = $app->bodyJson();
        $sets = [];
        if (isset($b['display_name'])) { $sets['display_name'] = trim((string)$b['display_name']); }
        if (isset($b['timezone'])) {
            try { new DateTimeZone((string)$b['timezone']); $sets['timezone'] = (string)$b['timezone']; }
            catch (Throwable) { r_err($app, 'That timezone isn’t recognised.'); return; }
        }
        if (isset($b['browser_notifications'])) $sets['browser_notifications'] = $b['browser_notifications'] ? 1 : 0;
        if (isset($b['time_format'])) {
            $tf = (string)$b['time_format'];
            if (in_array($tf, ['24', 'h23'], true)) $sets['time_format'] = '24';
            elseif (in_array($tf, ['12', 'h12'], true)) $sets['time_format'] = '12';
            else { r_err($app, 'Please choose a 12-hour or 24-hour clock.'); return; }
        }
        if ($sets) {
            $sql = implode(', ', array_map(fn($k) => "$k=?", array_keys($sets)));
            $pdo->prepare("UPDATE users SET $sql WHERE id=?")->execute([...array_values($sets), $user['id']]);
        }
        if (isset($b['email_prefs']) && is_array($b['email_prefs'])) {
            foreach ($b['email_prefs'] as $numId => $enabled) {
                $numId = (int)$numId;
                if (!$app->canAccessNumber($user, $numId)) continue;
                $pdo->prepare("INSERT INTO email_prefs(app_user_id, sms_number_id, enabled) VALUES(?,?,?)
                    ON CONFLICT(app_user_id, sms_number_id) DO UPDATE SET enabled=excluded.enabled")
                    ->execute([$user['id'], $numId, $enabled ? 1 : 0]);
            }
        }
        r_ok($app, ['ok' => true]);
        return;
    }

    if ($path === 'api/numbers' && $method === 'GET') {
        $vis = $app->visibleNumberIds($user);
        $sql = "SELECT sn.*, nd.domain AS domain_name, nu.ns_user, nu.display_name AS ns_user_name,
                  COALESCE((SELECT enabled FROM email_prefs ep WHERE ep.app_user_id=? AND ep.sms_number_id=sn.id),1) AS email_enabled
                FROM sms_numbers sn LEFT JOIN ns_domains nd ON nd.id=sn.domain_id LEFT JOIN ns_users nu ON nu.id=sn.ns_user_id
                WHERE sn.is_active=1";
        $params = [(int)$user['id']];
        if ($vis !== null) { $sql .= " AND sn.id IN (" . implode(',', array_fill(0, count($vis), '?')) . ")"; $params = array_merge($params, $vis); }
        $sql .= " ORDER BY COALESCE(sn.label,''), sn.number_e164";
        $s = $pdo->prepare($sql); $s->execute($params);
        r_ok($app, array_map(fn($n) => [
            'id' => (int)$n['id'], 'number' => $n['number_e164'], 'label' => $n['label'] ?? '',
            'domain' => $n['domain_name'] ?? '', 'ns_user' => $n['ns_user'] ?? '', 'ns_user_name' => $n['ns_user_name'] ?? '',
            'carrier' => $n['carrier'], 'mms_capable' => (bool)$n['mms_capable'],
            'email_enabled' => (bool)$n['email_enabled'],
            'ready_to_send' => !empty($n['ns_user_id']) || ($n['ns_user'] ?? '') !== '',
        ], $s->fetchAll()));
        return;
    }

    // Folders
    if ($path === 'api/folders' && $method === 'GET') {
        $s = $pdo->prepare("SELECT * FROM folders WHERE app_user_id=? ORDER BY sort_order, name");
        $s->execute([$user['id']]);
        r_ok($app, array_map(fn($f) => ['id' => (int)$f['id'], 'name' => $f['name']], $s->fetchAll()));
        return;
    }
    if ($path === 'api/folders' && $method === 'POST') {
        $b = $app->bodyJson();
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '') { r_err($app, 'Please give the folder a name.'); return; }
        $pdo->prepare("INSERT INTO folders(app_user_id, name) VALUES(?,?)")->execute([$user['id'], $name]);
        r_ok($app, ['id' => (int)$pdo->lastInsertId(), 'name' => $name], 201);
        return;
    }
    if (preg_match('#^api/folders/(\d+)$#', $path, $m) && $method === 'DELETE') {
        $pdo->prepare("UPDATE conversation_user_state SET folder_id=NULL WHERE folder_id=? AND app_user_id=?")->execute([$m[1], $user['id']]);
        $s = $pdo->prepare("DELETE FROM folders WHERE id=? AND app_user_id=?"); $s->execute([$m[1], $user['id']]);
        r_ok($app, ['deleted' => $s->rowCount() > 0]);
        return;
    }

    // Inbox list (cursor pagination over pinned, last_message_at, id)
    if ($path === 'api/conversations' && $method === 'GET') {
        $tab = (string)($_GET['tab'] ?? 'all');
        $cursorRaw = $_GET['cursor'] ?? null;
        $cursor = null;
        if ($cursorRaw) {
            $pad = strlen($cursorRaw) % 4;
            $decoded = base64_decode(strtr($cursorRaw . str_repeat('=', $pad ? 4 - $pad : 0), '-_', '+/'), true);
            $d = $decoded !== false ? json_decode($decoded, true) : null;
            if (is_array($d) && count($d) === 3) $cursor = [(int)$d[0], (string)$d[1], (int)$d[2]];
        }
        [$sql, $params] = r_conversations_query($app, $user, [
            'tab' => $tab, 'folder_id' => $_GET['folder_id'] ?? null,
            'sms_number_id' => $_GET['number_id'] ?? null, 'q' => $_GET['q'] ?? null,
        ]);
        if ($cursor) {
            $clause = " AND (COALESCE(st.is_pinned,0), COALESCE(c.last_message_at,''), c.id) < (?,?,?)";
            $pos = strpos($sql, ' ORDER BY ');
            $sql = substr($sql, 0, $pos) . $clause . substr($sql, $pos);
            $params[] = $cursor[0]; $params[] = $cursor[1]; $params[] = $cursor[2];
        }
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 30)));
        $sql .= " LIMIT " . ($limit + 1);
        $s = $pdo->prepare($sql); $s->execute($params);
        $rows = $s->fetchAll();
        $next = null;
        if (count($rows) > $limit) {
            $last = $rows[$limit - 1];
            $next = rtrim(strtr(base64_encode(json_encode([(int)($last['is_pinned'] ?? 0), (string)($last['last_message_at'] ?? ''), (int)$last['id']])), '+/', '-_'), '=');
            $rows = array_slice($rows, 0, $limit);
        }
        r_ok($app, [
            'conversations' => array_map(fn($c) => r_serialize_conversation($app, $store, $user, $c), $rows),
            'next_cursor' => $next,
        ]);
        return;
    }

    // Search across messages + conversations
    if ($path === 'api/search' && $method === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));
        [$visClause, $visParams] = r_visible_clause($app, $user, 'c.sms_number_id');
        $filters = ["$visClause"];
        $params = $visParams;
        if (!empty($_GET['number_id'])) { $filters[] = 'c.sms_number_id=?'; $params[] = (int)$_GET['number_id']; }
        if (!empty($_GET['direction']) && in_array($_GET['direction'], ['in', 'out'], true)) { $filters[] = 'm.direction=?'; $params[] = $_GET['direction']; }
        if (!empty($_GET['folder_id'])) { $filters[] = 'st.folder_id=?'; $params[] = (int)$_GET['folder_id']; }
        if (($_GET['read'] ?? '') === 'unread') { $filters[] = "m.direction='in' AND (st.last_read_message_id IS NULL OR m.id > st.last_read_message_id)"; }
        if (($_GET['read'] ?? '') === 'read') { $filters[] = "m.direction='out' OR (st.last_read_message_id IS NOT NULL AND m.id <= st.last_read_message_id)"; }
        if (!empty($_GET['has_attachment'])) $filters[] = 'm.media_id IS NOT NULL';
        if (!empty($_GET['from'])) { $filters[] = 'm.sent_at>=?'; $params[] = $_GET['from']; }
        if (!empty($_GET['to'])) { $filters[] = 'm.sent_at<=?'; $params[] = $_GET['to']; }
        $msgIds = [];
        if ($q !== '') {
            if ($app->db->ftsAvailable) {
                try {
                    $ftsQ = '"' . str_replace('"', '""', $q) . '"';
                    $sqlF = "SELECT m.id FROM messages_fts f JOIN messages m ON m.id=f.rowid
                             JOIN conversations c ON c.id=m.conversation_id
                             LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
                             WHERE f.messages_fts MATCH ? AND " . implode(' AND ', $filters) . " ORDER BY m.sent_at DESC LIMIT 100";
                    // Placeholder order: join user_id, MATCH ?, then filter params.
                    $s = $pdo->prepare($sqlF); $s->execute(array_merge([(int)$user['id'], $ftsQ], $params));
                    $msgIds = array_map('intval', array_column($s->fetchAll(), 'id'));
                } catch (Throwable) { $msgIds = []; $app->db->ftsAvailable = false; }
            }
            if (!$msgIds) {
                $like = '%' . $q . '%';
                $sqlL = "SELECT m.id FROM messages m JOIN conversations c ON c.id=m.conversation_id
                         LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
                         WHERE (m.body LIKE ? OR c.remote_number LIKE ? OR c.remote_name LIKE ?) AND " . implode(' AND ', $filters)
                       . " ORDER BY m.sent_at DESC LIMIT 100";
                $s = $pdo->prepare($sqlL); $s->execute([...(int)$user['id'] ? [(int)$user['id']] : [], ...(array)$like ? [$like, $like, $like] : [], ...$params]);
                $msgIds = array_map('intval', array_column($s->fetchAll(), 'id'));
            }
        } else {
            $sqlA = "SELECT m.id FROM messages m JOIN conversations c ON c.id=m.conversation_id
                     LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
                     WHERE " . implode(' AND ', $filters) . " ORDER BY m.sent_at DESC LIMIT 100";
            $s = $pdo->prepare($sqlA); $s->execute(array_merge([(int)$user['id']], $params));
            $msgIds = array_map('intval', array_column($s->fetchAll(), 'id'));
        }
        $messages = [];
        $convIds = [];
        foreach ($msgIds as $mid) {
            $s = $pdo->prepare("SELECT * FROM messages WHERE id=?"); $s->execute([$mid]);
            $m = $s->fetch();
            if ($m) { $messages[] = r_serialize_message($app, $m); $convIds[] = (int)$m['conversation_id']; }
        }
        $conversations = [];
        foreach (array_unique($convIds) as $cid) {
            $s = $pdo->prepare("SELECT c.*, sn.number_e164, sn.label FROM conversations c JOIN sms_numbers sn ON sn.id=c.sms_number_id WHERE c.id=?");
            $s->execute([$cid]);
            $c = $s->fetch();
            if ($c) $conversations[] = r_serialize_conversation($app, $store, $user, $c + ['unread' => 0, 'is_pinned' => 0, 'is_archived' => 0, 'folder_id' => null, 'is_blocked' => 0]);
        }
        r_ok($app, ['messages' => $messages, 'conversations' => $conversations]);
        return;
    }

    // Conversation detail + messages
    if (preg_match('#^api/conversations/(\d+)$#', $path, $m) && $method === 'GET') {
        $convId = (int)$m[1];
        if (!$app->canAccessConversation($user, $convId)) { r_err($app, 'That conversation isn’t available to your account.', 404, 'not_found'); return; }
        $s = $pdo->prepare("SELECT c.*, sn.number_e164, sn.label FROM conversations c JOIN sms_numbers sn ON sn.id=c.sms_number_id WHERE c.id=?");
        $s->execute([$convId]);
        $c = $s->fetch();
        $state = r_get_state_row($app, $convId, (int)$user['id']);
        $blocked = $sender->isBlocked((int)$c['sms_number_id'], (string)$c['remote_number']);
        $c['unread'] = 0; $c['is_pinned'] = $state['is_pinned'] ?? 0; $c['is_archived'] = $state['is_archived'] ?? 0;
        $c['folder_id'] = $state['folder_id'] ?? null; $c['is_blocked'] = $blocked ? 1 : 0;
        $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));
        $cursor = Util::cursorDecode($_GET['cursor'] ?? null);
        $where = 'conversation_id=?'; $params = [$convId];
        if ($cursor) { $where .= ' AND (sent_at, id) < (?,?)'; $params[] = $cursor[0]; $params[] = (int)$cursor[1]; }
        $s = $pdo->prepare("SELECT * FROM messages WHERE $where ORDER BY sent_at DESC, id DESC LIMIT " . ($limit + 1));
        $s->execute($params);
        $rows = array_reverse($s->fetchAll());
        $next = null;
        $all = $s->fetchAll(); // (already fetched above; placeholder no-op)
        $rawRows = $rows;
        if (count($rawRows) === $limit + 1) {
            $oldest = $rawRows[0];
            $next = Util::cursorEncode((string)$oldest['sent_at'], (int)$oldest['id']);
            $rawRows = array_slice($rawRows, 1);
        }
        $draftStmt = $pdo->prepare("SELECT * FROM drafts WHERE app_user_id=? AND conversation_id=? ORDER BY updated_at DESC LIMIT 1");
        $draftStmt->execute([$user['id'], $convId]);
        $draft = $draftStmt->fetch();
        r_ok($app, [
            'conversation' => r_serialize_conversation($app, $store, $user, $c),
            'messages' => array_map(fn($mm) => r_serialize_message($app, $mm), $rawRows),
            'next_cursor' => $next,
            'draft' => $draft ? ['body' => $draft['body'], 'updated_at' => $draft['updated_at']] : null,
            'opted_out' => $sender->isOptedOut((int)$c['sms_number_id'], (string)$c['remote_number']),
        ]);
        return;
    }

    if (preg_match('#^api/conversations/(\d+)/(read|pin|archive|folder|block|unblock)$#', $path, $m) && $method === 'POST') {
        $convId = (int)$m[1]; $action = $m[2];
        if (!$app->canAccessConversation($user, $convId)) { r_err($app, 'That conversation isn’t available to your account.', 404, 'not_found'); return; }
        $b = $app->bodyJson();
        $conv = $pdo->query("SELECT * FROM conversations WHERE id={$convId}")->fetch();
        if ($action === 'read') {
            $maxIn = $pdo->query("SELECT MAX(id) FROM messages WHERE conversation_id={$convId} AND direction='in'")->fetchColumn();
            r_set_state($app, $convId, (int)$user['id'], [
                'last_read_message_id' => $maxIn ?: null, 'last_read_at' => Util::nowUtc(),
            ]);
            $store->activity('conversation_read', (int)$conv['sms_number_id'], $convId);
        } elseif ($action === 'pin') {
            $st = r_get_state_row($app, $convId, (int)$user['id']);
            r_set_state($app, $convId, (int)$user['id'], ['is_pinned' => ($st && $st['is_pinned']) ? 0 : 1]);
        } elseif ($action === 'archive') {
            $st = r_get_state_row($app, $convId, (int)$user['id']);
            r_set_state($app, $convId, (int)$user['id'], ['is_archived' => ($st && $st['is_archived']) ? 0 : 1]);
        } elseif ($action === 'folder') {
            $fid = !empty($b['folder_id']) ? (int)$b['folder_id'] : null;
            if ($fid !== null) {
                $chk = $pdo->prepare("SELECT 1 FROM folders WHERE id=? AND app_user_id=?");
                $chk->execute([$fid, $user['id']]);
                if (!$chk->fetchColumn()) { r_err($app, 'That folder could not be found.'); return; }
            }
            r_set_state($app, $convId, (int)$user['id'], ['folder_id' => $fid]);
        } elseif ($action === 'block') {
            $pdo->prepare("INSERT OR IGNORE INTO blocked_numbers(sms_number_id, phone_e164, blocked_by, reason) VALUES(?,?,?,?)")
                ->execute([$conv['sms_number_id'], $conv['remote_number'], $user['id'], (string)($b['reason'] ?? '')]);
            $store->activity('conversation_blocked', (int)$conv['sms_number_id'], $convId);
        } elseif ($action === 'unblock') {
            $pdo->prepare("DELETE FROM blocked_numbers WHERE sms_number_id=? AND phone_e164=?")
                ->execute([$conv['sms_number_id'], $conv['remote_number']]);
        }
        r_ok($app, ['ok' => true]);
        return;
    }

    // Media upload (process/resize server-side, store privately)
    if ($path === 'api/media/upload' && $method === 'POST') {
        if (!$feature('mms')) { r_err($app, 'Photo messages are turned off right now.'); return; }
        $up = r_uploaded_bytes('file');
        if (!$up) { r_err($app, 'Please choose a photo to upload.'); return; }
        $processor = new ImageProcessor($app->config['mms']);
        $result = $processor->process($up['bytes'], $up['mime'] ?: null);
        if (!$result['ok']) { r_err($app, $result['error']); return; }
        $mediaId = $store->saveMediaFile($result['bytes'], $result['mime'], substr($up['name'], 0, 120), 'upload', (int)$user['id']);
        r_ok($app, [
            'media' => [
                'id' => $mediaId, 'mime' => $result['mime'], 'size' => $result['size'],
                'width' => $result['width'], 'height' => $result['height'], 'animated' => $result['animated'],
                'resized' => $result['resized'], 'note' => $result['note'] ?? '',
                'url' => (trim((string)(parse_url($app->baseUrl(), PHP_URL_PATH) ?? ''), '/') === '' ? '' : '/' . trim((string)parse_url($app->baseUrl(), PHP_URL_PATH), '/')) . '/api/media/' . $mediaId,
            ],
            'message' => $result['resized'] ? 'Photo optimised to fit MMS limits and ready to send.' : 'Photo ready to send.',
        ], 201);
        return;
    }

    if (preg_match('#^api/media/(\d+)$#', $path, $m) && $method === 'GET') {
        $mediaId = (int)$m[1];
        $s = $pdo->prepare("SELECT * FROM media WHERE id=?"); $s->execute([$mediaId]);
        $media = $s->fetch();
        if (!$media) { r_err($app, 'That photo could not be found.', 404, 'not_found'); return; }
        // Permission: admin, uploader, or anyone who can see a conversation using it.
        $allowed = $app->isAdmin($user) || (int)$media['uploaded_by'] === (int)$user['id'];
        if (!$allowed) {
            $s = $pdo->prepare(
                "SELECT c.sms_number_id FROM messages msg JOIN conversations c ON c.id=msg.conversation_id WHERE msg.media_id=? LIMIT 5"
            );
            $s->execute([$mediaId]);
            foreach ($s->fetchAll() as $row) if ($app->canAccessNumber($user, (int)$row['sms_number_id'])) { $allowed = true; break; }
        }
        if (!$allowed) { r_err($app, 'That photo isn’t available to your account.', 403, 'forbidden'); return; }
        $file = $store->mediaPath($media);
        if (!$file) { r_err($app, 'That photo is no longer available on this server.', 404, 'gone'); return; }
        if (!empty($_GET['download'])) {
            r_download($app, $file, $media['original_name'] !== '' ? $media['original_name'] : 'photo-' . $mediaId, $media['mime'] ?: 'application/octet-stream');
        } else {
            header('Content-Type: ' . ($media['mime'] ?: 'application/octet-stream'));
            header('Content-Length: ' . filesize($file));
            header('Cache-Control: private, max-age=300');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
        }
        return;
    }

    require_once __DIR__ . '/routes_part2.php';
    // routes_part2.php handles the rest via route_request_part2() returning bool.
    if (route_request_part2($svc, $user, $method, $path)) return;

    require_once __DIR__ . '/routes_admin.php';
    if (route_request_admin($svc, $user, $method, $path)) return;

    r_err($app, 'We couldn’t find that. Please refresh the page.', 404, 'not_found');
}
