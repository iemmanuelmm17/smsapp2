<?php
declare(strict_types=1);
/**
 * HTTP-route integration tests (simulated requests against route_request()).
 * Run: php tests/run_route_tests.php   (CLI / PHP-WASM harness)
 */
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING); // header() warns in CLI; keep JSON clean
ini_set('display_errors', '0');

$root = dirname(__DIR__);
$testDb = sys_get_temp_dir() . '/smsapp_routes_' . getmypid() . '.sqlite';
@unlink($testDb);
$_ENV['DB_PATH'] = $testDb;
$_ENV['NS_SERVER'] = 'fake.test';
$_ENV['NS_API_KEY'] = 'test-api-key-secret';
$_ENV['WEBHOOK_SECRET'] = 'test-secret-1234567890';
$_ENV['EMAIL_MODE'] = 'log';
$_ENV['PUBLIC_BASE_URL'] = 'http://localhost/smsapp2';

require_once $root . '/api/factory.php';
require_once $root . '/api/routes.php';

$pass = 0; $fail = 0; $failures = [];
function ok(bool $cond, string $name): void
{
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "ok - {$name}\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL - {$name}\n"; }
}

final class FakeNs2
{
    public array $calls = [];
    public function handler(): callable
    {
        return function (string $method, string $path, ?array $query, ?array $body): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];
            if ($method === 'POST' && str_contains($path, '/messages')) {
                return ['status' => 202, 'body' => ['code' => 202, 'message' => 'Accepted'], 'raw' => '{}'];
            }
            if ($method === 'GET' && preg_match('#/messagesessions/([^/]+)/messages$#', $path, $m)) {
                $start = (int)($query['start'] ?? 0);
                if ($start > 0) return ['status' => 200, 'body' => [], 'raw' => '[]'];
                return ['status' => 200, 'body' => [[
                    'id' => 7001, 'timestamp' => '2026-01-05 10:00:00', 'type' => 'sms', 'domain' => 'test.example',
                    'direction' => 'orig', 'text' => 'Route test inbound', 'status' => 'read',
                    'from-number' => '639173333333', 'dialed' => '639171111111', 'terminating-number' => '639171111111',
                    'media-type' => '', 'media-size' => 0, 'messagesession-id' => urldecode($m[1]),
                ]], 'raw' => '[]'];
            }
            if ($method === 'GET' && $path === '/domains') return ['status' => 200, 'body' => [['domain' => 'test.example']], 'raw' => '[]'];
            if ($method === 'GET' && $path === '/smsnumbers') return ['status' => 200, 'body' => [['number' => '639171111111', 'application' => 'user', 'domain' => 'test.example', 'carrier' => 'Fake', 'dest' => '1000', 'mms-capable' => true]], 'raw' => '[]'];
            if ($method === 'GET' && str_ends_with($path, '/users')) return ['status' => 200, 'body' => [['user' => '1000', 'first-name' => 'T', 'last-name' => 'U']], 'raw' => '[]'];
            if ($method === 'GET' && $path === '/subscriptions') return ['status' => 200, 'body' => [], 'raw' => '[]'];
            if ($method === 'POST' && str_ends_with($path, '/subscriptions')) return ['status' => 409, 'body' => ['message' => 'exists'], 'raw' => '{}'];
            return ['status' => 200, 'body' => [], 'raw' => '[]'];
        };
    }
    public function messagePosts(): array
    {
        return array_values(array_filter($this->calls, fn($c) => $c['method'] === 'POST' && str_contains($c['path'], '/messages')));
    }
}
$fake = new FakeNs2();

function freshSvc(): array
{
    global $fake;
    return build_services(['ns_transport' => $fake->handler()]);
}

// Seed world using one service instance.
$svc = freshSvc();
$app = $svc['app']; $pdo = $app->pdo; $store = $svc['store']; $sync = $svc['sync'];
$domainId = $sync->upsertDomain('test.example');
$mkUser = function (string $email, string $role) use ($pdo): int {
    $pdo->prepare("INSERT INTO users(email, display_name, password_hash, role) VALUES(?,?,?,?)")
        ->execute([$email, $email, Util::hashPassword('correct horse battery staple'), $role]);
    return (int)$pdo->lastInsertId();
};
$adminId = $mkUser('admin@test.example', 'super_admin');
$userAId = $mkUser('a@test.example', 'user');
$userBId = $mkUser('b@test.example', 'user');
$pdo->prepare("INSERT INTO ns_users(id, domain_id, ns_user, display_name) VALUES(?,?,?,?)")->execute([501, $domainId, '1000', 'Test']);
$pdo->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(?,?,?,?,?,?,?)")
    ->execute([601, '+639171111111', $domainId, 501, 'Fake', 1, '1000']);
$pdo->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(?,?,?,?,?,?,?)")
    ->execute([602, '+639172222222', $domainId, 501, 'Fake', 1, '1000']);
$pdo->prepare("INSERT INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,601)")->execute([$userAId]);
$pdo->prepare("INSERT INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,602)")->execute([$userBId]);
$pdo->prepare("INSERT INTO user_ns_users(app_user_id, ns_user_id) VALUES(?,501)")->execute([$userAId]);
$pdo->prepare("INSERT INTO user_ns_users(app_user_id, ns_user_id) VALUES(?,501)")->execute([$userBId]);
$convId = $store->findOrCreateConversation(601, '+639173333333');
$store->upsertNsMessage($convId, [
    'id' => 7000, 'timestamp' => '2026-01-05 09:00:00', 'type' => 'sms', 'direction' => 'orig',
    'text' => 'Welcome searchable zebra', 'status' => 'read', 'from-number' => '639173333333',
    'dialed' => '639171111111', 'terminating-number' => '639171111111', 'media-type' => '', 'media-size' => 0,
], 601, '+639173333333', 501);

// Sessions for route calls.
$mkSession = function (int $uid) use ($pdo): string {
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO sessions(id, user_id, expires_at) VALUES(?,?,datetime('now','+12 hours'))")
        ->execute([hash('sha256', $token), $uid]);
    return $token;
};
$tokA = $mkSession($userAId); $tokB = $mkSession($userBId); $tokAdmin = $mkSession($adminId);

function call(string $method, string $path, ?array $body, ?string $token): array
{
    // Split query string like a real web server would.
    if (str_contains($path, '?')) {
        [$path, $qs] = explode('?', $path, 2);
        parse_str($qs, $_GET);
    } else { $_GET = []; }
    $svc = freshSvc();
    $app = $svc['app'];
    $_COOKIE['SMSAPP_SESSION'] = $token ?? '';
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $app->_testBody = $body;
    // Build CSRF token for mutations (same derivation as App::csrfToken).
    if ($token && $method !== 'GET') {
        $u = $app->currentUser();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $u ? hash_hmac('sha256', 'csrf:' . $u['id'], $token) : '';
    } else {
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }
    // Reset cached auth on this fresh app (already fresh, but currentUser may have run).
    ob_start();
    try { route_request($svc, $method, $path); } catch (Throwable $e) {
        // route_request may exit() on requireUser failures; in CLI exit ends the script,
        // so tests only call authed endpoints with valid tokens.
        echo json_encode(['__exception' => $e->getMessage()]);
    }
    $out = ob_get_clean();
    $decoded = json_decode($out, true);
    return ['raw' => $out, 'json' => is_array($decoded) ? $decoded : null, 'svc' => $svc];
}
function data(array $r): mixed { return $r['json']['data'] ?? null; }

// Public config + login
$r = call('GET', 'api/config', null, null);
ok(($r['json']['data']['app_name'] ?? '') !== '', 'config endpoint public');
$r = call('POST', 'api/auth/login', ['email' => 'a@test.example', 'password' => 'wrong password here'], null);
ok(($r['json']['error'] ?? '') !== '', 'login rejects wrong password');
$r = call('POST', 'api/auth/login', ['email' => 'a@test.example', 'password' => 'correct horse battery staple'], null);
ok(($r['json']['data']['user']['email'] ?? '') === 'a@test.example', 'login succeeds with correct password');

// Numbers visibility
$r = call('GET', 'api/numbers', null, $tokA);
$nums = array_column(data($r) ?? [], 'id');
ok(in_array(601, $nums, true) && !in_array(602, $nums, true), 'user A sees only assigned number');
$r = call('GET', 'api/numbers', null, $tokAdmin);
ok(count(data($r) ?? []) >= 2, 'admin sees all numbers');

// Inbox isolation + detail
$r = call('GET', 'api/conversations', null, $tokA);
$ids = array_column(data($r)['conversations'] ?? [], 'id');
ok(in_array($convId, $ids, true), 'A inbox contains the thread');
$r = call('GET', 'api/conversations', null, $tokB);
$idsB = array_column(data($r)['conversations'] ?? [], 'id');
ok(!in_array($convId, $idsB, true), 'B inbox excludes A thread (permission isolation)');
$r = call('GET', "api/conversations/{$convId}", null, $tokA);
ok(count(data($r)['messages'] ?? []) >= 1, 'conversation detail has messages');
$r = call('POST', "api/conversations/{$convId}/read", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'mark read works');
$r = call('POST', "api/conversations/{$convId}/pin", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'pin works');

// Folders
$r = call('POST', 'api/folders', ['name' => 'VIP'], $tokA);
$folderId = data($r)['id'] ?? null;
ok($folderId !== null, 'folder created');
$r = call('POST', "api/conversations/{$convId}/folder", ['folder_id' => $folderId], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'move to folder works');

// Search
$r = call('GET', 'api/search?q=zebra', null, $tokA);
ok(count(data($r)['messages'] ?? []) >= 1, 'search finds message body (FTS/LIKE)');
$r = call('GET', 'api/search?q=zebra', null, $tokB);
ok(count(data($r)['messages'] ?? []) === 0, 'search respects visibility for B');

// Send SMS via route
$before = count($fake->messagePosts());
$r = call('POST', 'api/messages/send', ['conversation_id' => $convId, 'body' => 'Route hello', 'client_id' => 'test-client-1'], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true && count($fake->messagePosts()) === $before + 1, 'send SMS route hits NetSapiens once');

// Media upload + media_now via routes
$img = imagecreatetruecolor(120, 80);
ob_start(); imagejpeg($img, null, 90); $jpeg = (string)ob_get_clean();
$tmpFile = tempnam(sys_get_temp_dir(), 'upl') . '.jpg';
file_put_contents($tmpFile, $jpeg);
$_FILES['file'] = ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'type' => 'image/jpeg', 'size' => strlen($jpeg)];
$r = call('POST', 'api/media/upload', [], $tokA);
$mediaId = data($r)['media']['id'] ?? null;
ok($mediaId !== null, 'media upload processed');
$_FILES = [];
$r = call('GET', "api/media/{$mediaId}", null, $tokB);
ok(str_contains((string)($r['json']['error'] ?? ''), 'available'), 'media denied to unrelated user B');
$r = call('GET', "api/media/{$mediaId}", null, $tokA);
ok(str_starts_with($r['raw'], "\xFF\xD8"), 'media served to authorized user A');
$r = call('POST', 'api/messages/send', ['conversation_id' => $convId, 'mode' => 'media_now', 'body' => 'Caption via route', 'media_id' => $mediaId], $tokA);
ok(($r['json']['data']['media']['ok'] ?? false) === true && ($r['json']['data']['text']['ok'] ?? false) === true, 'media_now route reports both parts');

// Drafts + templates
$r = call('PUT', 'api/drafts', ['conversation_id' => $convId, 'body' => 'draft text'], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'draft autosave works');
$r = call('GET', "api/conversations/{$convId}", null, $tokA);
ok((data($r)['draft']['body'] ?? '') === 'draft text', 'draft restored in conversation');
call('PUT', 'api/drafts', ['conversation_id' => $convId, 'body' => '', 'clear' => 1], $tokA);
$r = call('POST', 'api/templates', ['scope' => 'personal', 'title' => 'Greet', 'body' => 'Hi {first_name}'], $tokA);
ok(data($r)['id'] !== null, 'personal template created');

// Scheduled
$future = (new DateTimeImmutable('+2 hours', new DateTimeZone('Asia/Manila')))->format('Y-m-d\TH:i');
$r = call('POST', 'api/scheduled', ['conversation_id' => $convId, 'body' => 'later', 'run_at_local' => $future, 'timezone' => 'Asia/Manila'], $tokA);
$schedId = data($r)['id'] ?? null;
if ($schedId === null) echo "DEBUG scheduled response: {$r['raw']}\n";
ok($schedId !== null, 'scheduled message created');
$r = call('POST', "api/scheduled/{$schedId}/cancel", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'scheduled message cancelled');

// Scheduled quick actions + recurrence + preferences time format
$recUntilDate = (new DateTimeImmutable('+30 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$r = call('POST', 'api/scheduled', ['conversation_id' => $convId, 'body' => 'daily ping', 'run_at_local' => $future, 'timezone' => 'Asia/Manila', 'recurrence' => 'daily', 'recurrence_until' => $recUntilDate], $tokA);
$recSchedId = data($r)['id'] ?? null;
ok($recSchedId !== null, 'recurring scheduled message created');
$schedRow = function ($id) use ($tokA) {
    $r = call('GET', 'api/scheduled', null, $tokA);
    foreach ((data($r) ?? []) as $s) { if ((int)($s['id'] ?? 0) === (int)$id) return $s; }
    return null;
};
$row = $schedRow($recSchedId);
ok(($row['recurrence'] ?? '') === 'daily' && ($row['recurrence_until'] ?? '') === $recUntilDate, 'scheduled list exposes recurrence fields');
$r = call('POST', "api/scheduled/{$recSchedId}/pause", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'scheduled message paused');
ok(($schedRow($recSchedId)['status'] ?? '') === 'paused', 'paused status visible in scheduled list');
$r = call('POST', "api/scheduled/{$recSchedId}/resume", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'scheduled message resumed');
ok(($schedRow($recSchedId)['status'] ?? '') === 'pending', 'resumed message back to pending');
$r = call('POST', "api/scheduled/{$recSchedId}/duplicate", [], $tokA);
$dupId = data($r)['id'] ?? null;
ok($dupId !== null && (int)$dupId !== (int)$recSchedId, 'scheduled message duplicated with fresh id');
ok(($schedRow($dupId)['status'] ?? '') === 'pending', 'duplicate starts out pending');
$r = call('PUT', "api/scheduled/{$dupId}", ['body' => 'edited ping', 'run_at_local' => $future, 'timezone' => 'Asia/Manila', 'recurrence' => 'weekdays'], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'scheduled message edited (body/time/recurrence)');
$row = $schedRow($dupId);
ok(($row['body'] ?? '') === 'edited ping' && ($row['recurrence'] ?? '') === 'weekdays', 'edit persisted body and recurrence');
$r = call('POST', "api/scheduled/{$dupId}/send-now", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'send-now accepted');
$svcS = freshSvc();
$svcS['worker']->tick(10, 5);
ok(($schedRow($dupId)['status'] ?? '') === 'sent', 'send-now delivered the message right away');
$r = call('POST', 'api/scheduled', ['conversation_id' => $convId, 'body' => 'retry me', 'run_at_local' => $future, 'timezone' => 'Asia/Manila'], $tokA);
$retryId = data($r)['id'] ?? null;
$svcR = freshSvc();
$svcR['app']->pdo->prepare("UPDATE scheduled_messages SET status='failed', last_error='boom' WHERE id=?")->execute([$retryId]);
$r = call('POST', "api/scheduled/{$retryId}/retry", [], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'failed scheduled message retry accepted');
ok(in_array($schedRow($retryId)['status'] ?? '', ['pending', 'sent'], true), 'retried message is queued again (pending, or already sent by the opportunistic dispatch)');

$r = call('POST', 'api/account/preferences', ['display_name' => 'User A', 'timezone' => 'Asia/Manila', 'time_format' => '24', 'browser_notifications' => false], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'preferences save accepts 24-hour format');
$r = call('GET', 'api/auth/me', null, $tokA);
ok(str_contains($r['raw'], '"time_format":"24"'), 'me exposes time_format 24');
$r = call('POST', 'api/account/preferences', ['display_name' => 'User A', 'timezone' => 'Asia/Manila', 'time_format' => 'banana', 'browser_notifications' => false], $tokA);
ok(($r['json']['error'] ?? '') !== '', 'invalid time_format rejected');
call('POST', 'api/account/preferences', ['display_name' => 'User A', 'timezone' => 'Asia/Manila', 'time_format' => '12', 'browser_notifications' => false], $tokA);

// Contacts + import tag validation
$r = call('POST', 'api/contacts', ['scope' => 'personal', 'first_name' => 'Juan', 'last_name' => 'Dela', 'phone_cell' => '09171234567', 'tags' => 'customer'], $tokA);
ok(data($r)['id'] !== null, 'personal contact created');
$r = call('POST', 'api/contacts', ['scope' => 'personal', 'first_name' => 'Bad', 'phone_cell' => '09170000000', 'tags' => 'not-allowed'], $tokA);
ok(($r['json']['error'] ?? '') !== '', 'disallowed provider tag rejected');
$csv = "first_name,last_name,phone_cell,tag\nAna,Santos,09179998888,customer\nBad,Tag,09179997777,rogue\n";
$csvFile = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
file_put_contents($csvFile, $csv);
$_FILES['file'] = ['tmp_name' => $csvFile, 'name' => 'contacts.csv', 'type' => 'text/csv', 'size' => strlen($csv)];
$r = call('POST', 'api/contacts/import/preview', [], $tokA);
$_FILES = [];
$rows = data($r)['rows'] ?? [];
ok(count($rows) === 2 && ($rows[1]['errors'][0] ?? '') !== '', 'CSV import preview flags bad tag row');
$r = call('GET', 'api/contacts/export?format=csv', null, $tokA);
ok(str_contains($r['raw'], '+639171234567') || str_contains($r['raw'], 'Juan'), 'contacts CSV export contains data');
ok(!preg_match('/(^|\n)[=+\-@]/', str_replace('+639171234567', '', $r['raw'])), 'export has no unneutralised formula cells (E.164 excepted)');

// Auto-reply create + tester
$r = call('POST', 'api/auto-replies', ['sms_number_id' => 601, 'name' => 'Away', 'message' => 'We are away', 'enabled' => true, 'priority' => 10, 'timezone' => 'Asia/Manila', 'days_of_week' => [1, 2, 3, 4, 5]], $tokA);
ok(data($r)['id'] !== null, 'auto-reply rule created');
$r = call('POST', 'api/auto-replies/test', ['sms_number_id' => 601, 'datetime_local' => '2026-02-02T10:00', 'timezone' => 'Asia/Manila'], $tokA);
ok((data($r)['would_fire'] ?? false) === true, 'auto-reply tester fires on Monday 10:00 Manila');

// Bulk preview + confirm + worker send
$bulkCsv = "number,name,first_name\n09171110000,Ana,Ana\n+639171110000,Ana2,Ana\nbad,Bad,Bad\n";
$bulkFile = tempnam(sys_get_temp_dir(), 'bulk') . '.csv';
file_put_contents($bulkFile, $bulkCsv);
$_FILES['file'] = ['tmp_name' => $bulkFile, 'name' => 'list.csv', 'type' => 'text/csv', 'size' => strlen($bulkCsv)];
$_POST['from_number_id'] = '601'; $_POST['template_body'] = 'Hi {first_name}'; $_POST['title'] = 'Promo';
$r = call('POST', 'api/bulk/preview', [], $tokA);
$_FILES = []; $_POST = [];
$cid = data($r)['campaign_id'] ?? null;
$summary = data($r)['summary'] ?? [];
ok($cid !== null && ($summary['valid'] ?? 0) === 1 && ($summary['duplicate'] ?? 0) === 1 && ($summary['invalid'] ?? 0) === 1, 'bulk preview classifies rows');
$before = count($fake->messagePosts());
$r = call('POST', "api/bulk/{$cid}/confirm", ['consent_confirmed' => true], $tokA);
ok(($r['json']['data']['ok'] ?? false) === true, 'bulk campaign confirmed');
$svc2 = freshSvc();
$svc2['worker']->tick(25, 10);
ok(count($fake->messagePosts()) > $before, 'bulk worker sent the valid row');
$r = call('GET', "api/bulk/{$cid}/report?format=csv", null, $tokA);
ok(str_contains($r['raw'], 'sent'), 'bulk report downloadable with sent status');

// Webhook route (secret in path)
$svcW = freshSvc();
$svcW['app']->_testRaw = (string)json_encode([[
    'messagesession-id' => 'sessRoute', 'domain' => 'test.example', 'user' => '1000',
    'messagesession-sms-number' => '639171111111', 'messagesession-remote' => '639173333333',
]]);
$_COOKIE['SMSAPP_SESSION'] = '';
ob_start();
try { route_request($svcW, 'POST', 'api/webhook/test-secret-1234567890'); } catch (Throwable) {}
$out = ob_get_clean();
ok(str_contains($out, '"ok":true'), 'webhook accepted with correct secret');
$svcW['worker']->tick(5, 5);
$stored = (int)$svcW['app']->pdo->query("SELECT COUNT(*) FROM messages WHERE ns_message_id='7001'")->fetchColumn();
ok($stored >= 1, 'webhook job ingested the session message');

// Dashboard + notifications
$r = call('GET', 'api/dashboard?from=2026-01-01&to=2026-12-31', null, $tokA);
ok(($r['json']['data']['totals']['received'] ?? 0) >= 1, 'dashboard totals computed');
$r = call('GET', 'api/notifications', null, $tokA);
ok(is_array(data($r)), 'notifications list works');

// Admin flows
$r = call('GET', 'api/admin/users', null, $tokAdmin);
ok(count(data($r) ?? []) >= 3, 'admin user list works');
$r = call('POST', 'api/admin/test/connection', [], $tokAdmin);
ok(($r['json']['data']['ok'] ?? false) === true, 'admin connection check via fake NS');
$r = call('POST', "api/admin/users/{$userBId}/assignments", ['ns_user_ids' => [501], 'sms_number_ids' => [601, 602]], $tokAdmin);
ok(($r['json']['data']['ok'] ?? false) === true, 'admin reassigns numbers (shared number)');
$r = call('GET', 'api/numbers', null, $tokB);
$numsB = array_column(data($r) ?? [], 'id');
ok(in_array(601, $numsB, true), 'shared number now visible to B too');
$r = call('PUT', 'api/admin/settings', ['features' => ['bulk' => true]], $tokAdmin);
ok(($r['json']['data']['ok'] ?? false) === true, 'admin settings save works');
$r = call('GET', 'api/admin/error-logs', null, $tokAdmin);
ok(is_array(data($r)), 'admin error logs endpoint works');
$r = call('GET', 'api/admin/dashboard', null, $tokAdmin);
ok(($r['json']['data']['totals']['users'] ?? 0) >= 3, 'admin dashboard works');

// Error-logs filters (regression: unqualified created_at collided with the users join)
$r = call('GET', 'api/admin/error-logs?from=2020-01-01&to=2030-01-01&level=error&q=x', null, $tokAdmin);
ok(is_array(data($r)), 'error-logs accepts date/level/search filters without ambiguity');

// NS numbers: pagination + domain filter + search
$svcN = freshSvc();
$pdoN = $svcN['app']->pdo;
$domain2Id = (int)$pdoN->query("SELECT id FROM ns_domains WHERE domain='second.example'")->fetchColumn();
if (!$domain2Id) {
    $pdoN->prepare("INSERT INTO ns_domains(domain, description) VALUES('second.example','Second')")->execute();
    $domain2Id = (int)$pdoN->lastInsertId();
}
$insNum = $pdoN->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(?,?,?,?,?,?,?)");
$insNum->execute([603, '+639173333333', $domainId, 501, 'Fake', 1, '1000']);
$insNum->execute([604, '+639174444444', $domain2Id, null, 'OtherTel', 0, '']);
$insNum->execute([605, '+639175555555', $domain2Id, null, 'OtherTel', 1, '']);
$r = call('GET', 'api/admin/ns/numbers?per_page=2&page=1', null, $tokAdmin);
$d = data($r);
ok(($d['total'] ?? 0) >= 5 && count($d['items'] ?? []) === 2, 'ns numbers paginate with total');
$page1Ids = array_column($d['items'] ?? [], 'id');
$r = call('GET', 'api/admin/ns/numbers?per_page=2&page=2', null, $tokAdmin);
$page2Ids = array_column(data($r)['items'] ?? [], 'id');
ok($page1Ids !== [] && count(array_intersect($page1Ids, $page2Ids)) === 0, 'ns numbers pages are disjoint');
$r = call('GET', "api/admin/ns/numbers?domain_id={$domain2Id}", null, $tokAdmin);
$d = data($r);
ok(($d['total'] ?? 0) === 2 && count($d['items'] ?? []) === 2, 'ns numbers filter by domain');
$r = call('GET', 'api/admin/ns/numbers?q=OtherTel', null, $tokAdmin);
ok((data($r)['total'] ?? 0) === 2, 'ns numbers search matches carrier');
$r = call('GET', 'api/admin/ns/numbers?q=9174444', null, $tokAdmin);
ok((data($r)['total'] ?? 0) === 1, 'ns numbers search matches number digits');
$r = call('GET', 'api/admin/ns/users?q=1000', null, $tokAdmin);
ok((data($r)['total'] ?? 0) >= 1, 'ns users search works with envelope');

// Send gate: app user assigned the NUMBER (but not linked to its NS user) can send
$svcG = freshSvc();
$pdoG = $svcG['app']->pdo;
$pdoG->prepare("INSERT INTO ns_users(id, domain_id, ns_user, display_name) VALUES(502, ?, '2000', 'Second User')")->execute([$domainId]);
$pdoG->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(607, '+639176666666', ?, 502, 'Fake', 1, '2000')")->execute([$domainId]);
$pdoG->prepare("INSERT INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,607)")->execute([$userBId]);
$postsBeforeGate = count($fake->messagePosts());
$r = call('POST', 'api/messages/send-new', ['from_number_id' => 607, 'to_number' => '+639173333333', 'body' => 'number-assigned send'], $tokB);
ok(($r['json']['error'] ?? '') === '' && count($fake->messagePosts()) > $postsBeforeGate, 'number-assigned app user can send without a direct NS-user link');

@unlink($tmpFile); @unlink($csvFile); @unlink($bulkFile); @unlink($testDb);
echo "\n=== routes: {$pass} passed, {$fail} failed ===\n";
if ($failures) { echo "Failures:\n - " . implode("\n - ", $failures) . "\n"; }
exit($fail > 0 ? 1 : 0);
