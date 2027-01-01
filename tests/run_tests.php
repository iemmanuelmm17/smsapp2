<?php
declare(strict_types=1);
/**
 * Self-contained test suite. Runs under plain PHP CLI (XAMPP: `php tests/run_tests.php`)
 * or the PHP-WASM harness used in CI/sandboxes. Uses a fake NetSapiens transport —
 * no real server is contacted.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
$testDb = sys_get_temp_dir() . '/smsapp_test_' . getmypid() . '.sqlite';
@unlink($testDb);
$_ENV['DB_PATH'] = $testDb;
$_ENV['NS_SERVER'] = 'fake.test';
$_ENV['NS_API_KEY'] = 'test-api-key-secret';
$_ENV['WEBHOOK_SECRET'] = 'test-secret-1234567890';
$_ENV['EMAIL_MODE'] = 'log';
$_ENV['PUBLIC_BASE_URL'] = 'http://localhost/smsapp2';

require_once $root . '/api/factory.php';
require_once $root . '/api/routes.php'; // also pulls routes_part2/admin lazily? (functions defined on include of part files inside route_request)

$pass = 0; $fail = 0; $failures = [];
function ok(bool $cond, string $name): void
{
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "ok - {$name}\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL - {$name}\n"; }
}
function eq(mixed $a, mixed $b, string $name): void
{
    ok($a === $b, $name . ' (expected ' . var_export($b, true) . ', got ' . var_export($a, true) . ')');
}

// ---------- Fake NetSapiens transport ----------
final class FakeNs
{
    public array $calls = [];
    public bool $failSms = false;
    public bool $failAll = false;
    public bool $subscriptionExists = false;
    public array $messagesBySession = [
        'sessA' => [
            ['id' => 9001, 'timestamp' => '2026-01-05 10:00:00', 'type' => 'sms', 'domain' => 'test.example',
             'direction' => 'orig', 'text' => 'Hello from the fake carrier', 'status' => 'read',
             'from-number' => '639173333333', 'from-user-id' => '', 'dialed' => '639171111111',
             'terminating-number' => '639171111111', 'media-type' => '', 'media-size' => 0, 'messagesession-id' => 'sessA'],
            ['id' => 9002, 'timestamp' => '2026-01-05 10:05:00', 'type' => 'sms', 'domain' => 'test.example',
             'direction' => 'term', 'text' => 'Hi back!', 'status' => 'delivered',
             'from-number' => '639171111111', 'from-user-id' => '1000@test.example', 'dialed' => '639173333333',
             'terminating-number' => '639173333333', 'media-type' => '', 'media-size' => 0, 'messagesession-id' => 'sessA'],
        ],
        'sessOLD' => [
            ['id' => 8999, 'timestamp' => '2026-01-04 09:00:00', 'type' => 'sms', 'domain' => 'test.example',
             'direction' => 'orig', 'text' => 'An older message', 'status' => 'read',
             'from-number' => '639173333333', 'dialed' => '639171111111', 'terminating-number' => '639171111111',
             'media-type' => '', 'media-size' => 0, 'messagesession-id' => 'sessOLD'],
        ],
    ];

    public function handler(): callable
    {
        return function (string $method, string $path, ?array $query, ?array $body): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];
            if ($this->failAll) return ['status' => 503, 'body' => ['message' => 'down'], 'raw' => '{}'];
            if ($method === 'POST' && str_ends_with($path, '/subscriptions')) {
                return $this->subscriptionExists
                    ? ['status' => 409, 'body' => ['message' => 'Subscription already exists'], 'raw' => '{}']
                    : ['status' => 200, 'body' => ['id' => 'sub123', 'status' => 'pending'], 'raw' => '{}'];
            }
            if ($method === 'POST' && str_contains($path, '/messages')) {
                if ($this->failSms && ($body['type'] ?? '') === 'sms') {
                    return ['status' => 500, 'body' => ['message' => 'boom'], 'raw' => '{}'];
                }
                return ['status' => 202, 'body' => ['code' => 202, 'message' => 'Accepted'], 'raw' => '{}'];
            }
            if ($method === 'GET' && preg_match('#/messagesessions/([^/]+)/messages$#', $path, $m)) {
                $start = (int)($query['start'] ?? 0);
                if ($start > 0) return ['status' => 200, 'body' => [], 'raw' => '[]'];
                return ['status' => 200, 'body' => $this->messagesBySession[urldecode($m[1])] ?? [], 'raw' => '[]'];
            }
            if ($method === 'GET' && str_ends_with($path, '/messagesessions')) {
                return ['status' => 200, 'body' => [[
                    'messagesession-id' => 'sessA', 'messagesession-remote' => '639173333333',
                    'messagesession-sms-number' => '639171111111', 'messagesession-last-timestamp' => '2026-01-05 10:05:00',
                    'messagesession-last-message' => 'Hi back!', 'messagesession-last-type' => 'sms',
                ]], 'raw' => '[]'];
            }
            if ($method === 'GET' && $path === '/domains') return ['status' => 200, 'body' => [['domain' => 'test.example', 'description' => 'Test domain']], 'raw' => '[]'];
            if ($method === 'GET' && str_ends_with($path, '/users')) return ['status' => 200, 'body' => [['user' => '1000', 'first-name' => 'Test', 'last-name' => 'User', 'email' => 'nsuser@test.example']], 'raw' => '[]'];
            if ($method === 'GET' && $path === '/smsnumbers') return ['status' => 200, 'body' => [['number' => '639171111111', 'application' => 'user', 'domain' => 'test.example', 'carrier' => 'FakeTel', 'dest' => '1000', 'mms-capable' => true], ['number' => '639179999999', 'application' => 'user', 'domain' => 'test.example', 'carrier' => 'FakeTel', 'dest' => '1000@test.example', 'mms-capable' => true]], 'raw' => '[]'];
            if ($method === 'GET' && $path === '/subscriptions') return ['status' => 200, 'body' => [], 'raw' => '[]'];
            if ($method === 'GET' && str_contains($path, '/contacts')) return ['status' => 200, 'body' => [], 'raw' => '[]'];
            return ['status' => 200, 'body' => [], 'raw' => '[]'];
        };
    }
    public function postsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, fn($c) => $c['method'] === 'POST' && str_contains($c['path'], $needle)));
    }
}

$fake = new FakeNs();
$svc = build_services(['ns_transport' => $fake->handler()]);
$app = $svc['app']; $pdo = $app->pdo; $store = $svc['store']; $sync = $svc['sync'];
$sender = $svc['sender']; $processing = $svc['processing']; $worker = $svc['worker']; $ns = $svc['ns'];
$config = $app->config;
$cc = $config['country_calling_codes'];

// ---------- Segments ----------
eq(Segments::count(str_repeat('a', 160))['segments'], 1, 'GSM 160 chars = 1 segment');
eq(Segments::count(str_repeat('a', 161))['segments'], 2, 'GSM 161 chars = 2 segments');
eq(Segments::count(str_repeat('a', 306))['segments'], 2, 'GSM 306 chars = 2 segments');
eq(Segments::count(str_repeat('a', 307))['segments'], 3, 'GSM 307 chars = 3 segments');
eq(Segments::count(str_repeat('€', 80))['units'], 160, 'GSM extended € counts 2 units');
eq(Segments::count(str_repeat('€', 81))['segments'], 2, 'GSM extended overflow splits at 153');
eq(Segments::count(str_repeat('😀', 35))['segments'], 1, 'UCS-2 emoji 70 units = 1 segment');
eq(Segments::count(str_repeat('😀', 36))['segments'], 2, 'UCS-2 emoji 72 units = 2 segments');
eq(Segments::count(str_repeat('😀', 36))['encoding'], 'UCS-2', 'emoji forces UCS-2');
eq(Segments::count('Héllo wörld')['encoding'], 'GSM-7', 'accented latin stays GSM-7');
eq(Segments::count('') ['segments'], 0, 'empty text = 0 segments');

// ---------- E.164 ----------
eq(Util::toE164('09171234567', 'PH', $cc), '+639171234567', 'PH trunk 0 -> +63');
eq(Util::toE164('+63 917 123 4567', 'PH', $cc), '+639171234567', 'spaced +63 normalised');
eq(Util::toE164('00639171234567', 'PH', $cc), '+639171234567', '00 prefix -> +');
eq(Util::toE164('(650) 255-1212', 'US', $cc), '+16502551212', 'US bare -> +1');
eq(Util::toE164('abc', 'PH', $cc), null, 'letters invalid');
eq(Util::nsNumber('+639171234567'), '639171234567', 'NS digits form strips +');

// ---------- Formula injection ----------
eq(Util::neutralizeCell('=2+5+cmd'), "'=2+5+cmd", 'leading = neutralised');
eq(Util::neutralizeCell('+639171234567'), '+639171234567', 'E.164 preserved');
eq(Util::neutralizeCell('-5'), "'-5", 'leading - neutralised');
eq(Util::neutralizeCell('@SUM(A1)'), "'@SUM(A1)", 'leading @ neutralised');
eq(Util::neutralizeCell("\t=evil"), "'\t=evil", 'leading tab neutralised');
eq(Util::deneutralizeCell("'=2+5"), '=2+5', 'import deneutralises our quote');
eq(Util::deneutralizeCell('+639171234567'), '+639171234567', 'E.164 import untouched');

// ---------- Redaction ----------
$red = Util::redact(['api_key' => 'SECRET', 'message' => 'hello body', 'data' => 'AAAA', 'note' => 'Bearer abc.def.ghi']);
ok($red['api_key'] === '[redacted]' && $red['data'] === '[redacted]', 'secrets redacted');
ok(str_contains((string)$red['message'], 'redacted'), 'message bodies redacted');
ok(!str_contains((string)$red['note'], 'abc.def'), 'bearer tokens redacted');

// ---------- Session IDs ----------
$sid = Util::newSessionId();
ok(strlen($sid) >= 32 && preg_match('/^[A-Za-z0-9_]+$/', $sid), 'new session id >=32 url-safe chars');

// ---------- Status / direction normalisation ----------
eq(MessagingService::normalizeStatus('delivered'), 'delivered', 'delivered -> delivered');
eq(MessagingService::normalizeStatus('read'), 'delivered', 'read -> delivered');
eq(MessagingService::normalizeStatus('sending'), 'sending', 'sending stays neutral (not delivered)');
eq(MessagingService::normalizeStatus('Failed: undeliverable'), 'failed', 'failed variants');
eq(MessagingService::normalizeDirection(['direction' => 'orig'], '+639171111111', '+639173333333'), 'in', 'orig = inbound');
eq(MessagingService::normalizeDirection(['direction' => 'term'], '+639171111111', '+639173333333'), 'out', 'term = outbound');

// ---------- Seed local world ----------
$mkUser = function (string $email, string $role) use ($pdo): int {
    $pdo->prepare("INSERT INTO users(email, display_name, password_hash, role) VALUES(?,?,?,?)")
        ->execute([$email, $email, Util::hashPassword('correct horse battery staple'), $role]);
    return (int)$pdo->lastInsertId();
};
$adminId = $mkUser('admin@test.example', 'super_admin');
$userAId = $mkUser('a@test.example', 'user');
$userBId = $mkUser('b@test.example', 'user');
$admin = $pdo->query("SELECT * FROM users WHERE id={$adminId}")->fetch();
$userA = $pdo->query("SELECT * FROM users WHERE id={$userAId}")->fetch();
$userB = $pdo->query("SELECT * FROM users WHERE id={$userBId}")->fetch();

$domainId = $sync->upsertDomain('test.example', 'Test');
$pdo->prepare("INSERT INTO ns_users(id, domain_id, ns_user, display_name) VALUES(?,?,?,?)")
    ->execute([501, $domainId, '1000', 'Test User']);
$nsUserRow = $pdo->query("SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=501")->fetch();
$pdo->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(?,?,?,?,?,?,?)")
    ->execute([601, '+639171111111', $domainId, 501, 'FakeTel', 1, '1000']);
$pdo->prepare("INSERT INTO sms_numbers(id, number_e164, domain_id, ns_user_id, carrier, mms_capable, dest) VALUES(?,?,?,?,?,?,?)")
    ->execute([602, '+639172222222', $domainId, 501, 'FakeTel', 1, '1000']);
$number1 = $pdo->query("SELECT * FROM sms_numbers WHERE id=601")->fetch();
$number2 = $pdo->query("SELECT * FROM sms_numbers WHERE id=602")->fetch();
// A gets number1 only; B gets number2 only.
$pdo->prepare("INSERT INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,?)")->execute([$userAId, 601]);
$pdo->prepare("INSERT INTO user_sms_numbers(app_user_id, sms_number_id) VALUES(?,?)")->execute([$userBId, 602]);
$pdo->prepare("INSERT INTO user_ns_users(app_user_id, ns_user_id) VALUES(?,?)")->execute([$userAId, 501]);
$pdo->prepare("INSERT INTO user_ns_users(app_user_id, ns_user_id) VALUES(?,?)")->execute([$userBId, 501]);

// ---------- Permissions ----------
$convId = $store->findOrCreateConversation(601, '+639173333333');
ok($app->canAccessConversation($userA, $convId), 'user A can access assigned conversation');
ok(!$app->canAccessConversation($userB, $convId), 'user B cannot access A-only conversation');
ok($app->canAccessConversation($admin, $convId), 'admin can access any conversation');
ok(!$app->canUseNumber($userB, 601), 'user B cannot send from A-only number');

// ---------- Send flows (fake NS) ----------
$fake->calls = [];
$r = $sender->sendSms($userA, $number1, $nsUserRow, $convId, '+639173333333', 'Hello there');
ok(!empty($r['ok']), 'sendSms accepted by fake NS');
$msgRow = $pdo->query("SELECT * FROM messages WHERE id=" . (int)$r['message_id'])->fetch();
eq($msgRow['status_norm'], 'sending', '202 Accepted is NOT marked delivered');
$postBodies = array_map(fn($c) => $c['body'], $fake->postsTo('/messages'));
eq($postBodies[0]['destination'] ?? null, '639173333333', 'destination converted to NS digits');
eq($postBodies[0]['from-number'] ?? null, '639171111111', 'from-number converted to NS digits');
eq($postBodies[0]['type'] ?? null, 'sms', 'type sms sent');

// Failing send -> Failed row, manual retry creates successful new row.
$fake->failSms = true;
$r2 = $sender->sendSms($userA, $number1, $nsUserRow, $convId, '+639173333333', 'Please retry me');
ok(empty($r2['ok']), 'failed send reported');
eq($pdo->query("SELECT status_norm FROM messages WHERE id=" . (int)$r2['message_id'])->fetchColumn(), 'failed', 'failed row marked Failed');
$fake->failSms = false;
$r3 = $sender->retryMessage($userA, (int)$r2['message_id']);
ok(!empty($r3['ok']) && (int)$r3['message_id'] !== (int)$r2['message_id'], 'manual retry succeeds as new row');

// ---------- MMS (media now split + empty message) ----------
$img = imagecreatetruecolor(300, 200);
ob_start(); imagejpeg($img, null, 90); $jpegBytes = (string)ob_get_clean();
$mediaId = $store->saveMediaFile($jpegBytes, 'image/jpeg', 'test.jpg', 'upload', $userAId);
$mediaRow = $pdo->query("SELECT * FROM media WHERE id={$mediaId}")->fetch();
$fake->calls = [];
$split = $sender->sendMediaNow($userA, $number1, $nsUserRow, $convId, '+639173333333', 'Caption text', $mediaRow);
ok(!empty($split['media']['ok']) && !empty($split['text']['ok']), 'media_now sends photo + separate SMS');
$mmsPosts = array_values(array_filter($fake->postsTo('/messages'), fn($c) => ($c['body']['type'] ?? '') === 'mms'));
eq(count($mmsPosts), 1, 'one MMS post');
eq($mmsPosts[0]['body']['message'] ?? 'UNSET', '', 'media-only MMS sends empty message (config mode=empty)');
ok(($mmsPosts[0]['body']['size'] ?? 0) > 0 && ($mmsPosts[0]['body']['mime-type'] ?? '') === 'image/jpeg', 'MMS carries data size/mime');
// Text fails -> media not resent.
$fake->failSms = true; $fake->calls = [];
$split2 = $sender->sendMediaNow($userA, $number1, $nsUserRow, $convId, '+639173333333', 'Caption again', $mediaRow);
$fake->failSms = false;
ok(!empty($split2['media']['ok']) && empty($split2['text']['ok']), 'media succeeds independently when text fails');
eq(count(array_values(array_filter($fake->postsTo('/messages'), fn($c) => ($c['body']['type'] ?? '') === 'mms'))), 1, 'photo NOT resent when text fails');

// ---------- Webhook processing: duplicates + out-of-order ----------
$mkWebhook = function (array $payload) use ($pdo): int {
    $raw = (string)json_encode($payload);
    $pdo->prepare("INSERT INTO webhook_events(secret_ok, payload_hash, payload, status) VALUES(1,?,?,'received')")
        ->execute([hash('sha256', $raw), $raw]);
    return (int)$pdo->lastInsertId();
};
$payloadA = [[
    'messagesession-id' => 'sessA', 'domain' => 'test.example', 'user' => '1000',
    'messagesession-sms-number' => '639171111111', 'messagesession-remote' => '639173333333',
    'messagesession-last-timestamp' => '2026-01-05 10:05:00',
]];
$notifBefore = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE app_user_id={$userAId}")->fetchColumn();
$ev1 = $mkWebhook($payloadA);
$res1 = $processing->processWebhookEvent($ev1);
ok(!empty($res1['ok']), 'webhook event processed');
eq((int)$pdo->query("SELECT COUNT(*) FROM messages WHERE ns_message_id IN ('9001','9002')")->fetchColumn(), 2, 'session messages ingested once');
$notifAfter1 = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE app_user_id={$userAId}")->fetchColumn();
ok($notifAfter1 > $notifBefore, 'new inbound creates a notification for assigned user');
// Duplicate delivery (new event row, same payload) must be idempotent.
$ev2 = $mkWebhook($payloadA);
$processing->processWebhookEvent($ev2);
eq((int)$pdo->query("SELECT COUNT(*) FROM messages WHERE ns_message_id IN ('9001','9002')")->fetchColumn(), 2, 'duplicate webhook does not duplicate messages');
eq((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE app_user_id={$userAId}")->fetchColumn(), $notifAfter1, 'duplicate webhook does not re-notify');
// Out-of-order older session must not move the preview backwards.
$payloadOld = [[
    'messagesession-id' => 'sessOLD', 'domain' => 'test.example', 'user' => '1000',
    'messagesession-sms-number' => '639171111111', 'messagesession-remote' => '639173333333',
]];
$processing->processWebhookEvent($mkWebhook($payloadOld));
$convRow = $pdo->query("SELECT * FROM conversations WHERE id={$convId}")->fetch();
ok(strtotime((string)$convRow['last_message_at']) >= strtotime('2026-01-05 10:05:00'), 'out-of-order event keeps newest preview');
// Unknown tenancy is ignored safely.
$evBad = $mkWebhook([[ 'messagesession-id' => 'sessA', 'domain' => 'nope.example', 'user' => '9999', 'messagesession-sms-number' => '639171111111', 'messagesession-remote' => '639173333333']]);
$resBad = $processing->processWebhookEvent($evBad);
ok((int)$pdo->query("SELECT COUNT(*) FROM messages WHERE ns_message_id='9001'")->fetchColumn() === 1, 'unknown-tenancy webhook did not corrupt data');

// ---------- STOP opt-out ----------
$stopMsgId = $store->upsertNsMessage($convId, [
    'id' => 9100, 'timestamp' => '2026-01-06 09:00:00', 'type' => 'sms', 'direction' => 'orig',
    'text' => 'STOP', 'status' => 'read', 'from-number' => '639173333333',
    'dialed' => '639171111111', 'terminating-number' => '639171111111', 'media-type' => '', 'media-size' => 0,
], 601, '+639173333333', 501);
$processing->handleNewInbound($stopMsgId);
ok($sender->isOptedOut(601, '+639173333333'), 'STOP creates opt-out');
$bulkOpt = $sender->sendSms($userA, $number1, $nsUserRow, $convId, '+639173333333', 'Should not go', null, true);
ok(empty($bulkOpt['ok']), 'enforced send respects opt-out');
// START clears it.
$startMsgId = $store->upsertNsMessage($convId, [
    'id' => 9101, 'timestamp' => '2026-01-06 09:05:00', 'type' => 'sms', 'direction' => 'orig',
    'text' => 'START', 'status' => 'read', 'from-number' => '639173333333',
    'dialed' => '639171111111', 'terminating-number' => '639171111111', 'media-type' => '', 'media-size' => 0,
], 601, '+639173333333', 501);
$processing->handleNewInbound($startMsgId);
ok(!$sender->isOptedOut(601, '+639173333333'), 'START clears opt-out');

// ---------- Scheduled: exactly-once ----------
$pdo->prepare(
    "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, run_at_utc, timezone)
     VALUES(?,?,?,?,?,?,?)"
)->execute([$userAId, $convId, 601, '+639173333333', 'Scheduled hello', gmdate('Y-m-d H:i:s', time() - 60), 'Asia/Manila']);
$schedId = (int)$pdo->lastInsertId();
ok($worker->claimScheduledForTest($schedId), 'first claim of scheduled message wins');
// undo claim to test full dispatch path on a fresh row:
$pdo->prepare("UPDATE scheduled_messages SET status='pending', claim_token=NULL, attempts=0 WHERE id=?")->execute([$schedId]);
$fake->calls = [];
$worker->tick(10, 5);
$schedRow = $pdo->query("SELECT * FROM scheduled_messages WHERE id={$schedId}")->fetch();
eq($schedRow['status'], 'sent', 'due scheduled message sent by worker');
eq(count($fake->postsTo('/messages')), 1, 'scheduled message sent exactly once');
$worker->tick(10, 5);
eq(count($fake->postsTo('/messages')), 1, 'second tick does not re-send scheduled message');
// Double-claim semantics on a fresh pending row.
$pdo->prepare(
    "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, run_at_utc, timezone)
     VALUES(?,?,?,?,?,?,?)"
)->execute([$userAId, $convId, 601, '+639173333333', 'Future', gmdate('Y-m-d H:i:s', time() + 3600), 'Asia/Manila']);
$freshId = (int)$pdo->lastInsertId();
ok($worker->claimScheduledForTest($freshId), 'fresh scheduled claim succeeds');
ok(!$worker->claimScheduledForTest($freshId), 'second claim of same scheduled message fails (once-only)');

// ---------- Auto-reply evaluator ----------
$mkRule = function (array $r) use ($pdo, $userAId): int {
    $pdo->prepare(
        "INSERT INTO auto_reply_rules(sms_number_id, name, message, enabled, priority, start_date, end_date, time_start, time_end, days_of_week, timezone, created_by)
         VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
    )->execute([
        $r['sms_number_id'] ?? 601, $r['name'], $r['message'] ?? 'auto', 1, $r['priority'],
        $r['start_date'] ?? null, $r['end_date'] ?? null, $r['time_start'] ?? null, $r['time_end'] ?? null,
        (string)json_encode($r['days'] ?? []), $r['tz'] ?? 'Asia/Manila', $userAId,
    ]);
    return (int)$pdo->lastInsertId();
};
$mkRule(['name' => 'Always', 'priority' => 200]);
$mkRule(['name' => 'Office hours', 'priority' => 10, 'time_start' => '09:00', 'time_end' => '17:00', 'days' => [1, 2, 3, 4, 5]]);
$janRule = $mkRule(['name' => 'January promo', 'priority' => 5, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31']);
$dstRule = $mkRule(['name' => 'DST early', 'priority' => 1, 'time_start' => '01:00', 'time_end' => '01:59', 'tz' => 'America/New_York']);
$phone = '+639176666666';
$evalAt = fn(string $utc) => AutoReplyEvaluator::evaluate($app, 601, $phone, new DateTimeImmutable($utc, new DateTimeZone('UTC')));
$e = $evalAt('2026-01-05 02:00:00'); // Mon 10:00 Manila
eq($e['rule']['name'] ?? null, 'January promo', 'highest priority (date rule) wins in window');
$e = $evalAt('2026-02-02 02:00:00'); // Mon 10:00 Manila, after Jan
eq($e['rule']['name'] ?? null, 'Office hours', 'office-hours rule wins on weekday daytime');
$e = $evalAt('2026-02-01 02:00:00'); // Sun 10:00 Manila
eq($e['rule']['name'] ?? null, 'Always', 'no weekday rule on Sunday -> fallback');
$e = $evalAt('2026-01-31 15:00:00'); // Sat 23:00 Manila Jan 31 (end date inclusive)
eq($e['rule']['name'] ?? null, 'January promo', 'end date is inclusive');
$e = $evalAt('2026-02-01 16:30:00'); // Mon 00:30 Manila Feb 1
ok(($e['rule']['name'] ?? '') !== 'January promo', 'day after end date excluded');
$e = $evalAt('2026-02-02 09:00:00'); // Mon 17:00 Manila (time_end inclusive)
eq($e['rule']['name'] ?? null, 'Office hours', 'time_end minute inclusive');
$e = $evalAt('2026-02-02 09:01:00'); // Mon 17:01 Manila
ok(($e['rule']['name'] ?? '') !== 'Office hours', 'after time_end excluded');
$e = $evalAt('2026-03-08 06:30:00'); // Sun 01:30 EST spring-forward day (exists)
eq($e['rule']['name'] ?? null, 'DST early', 'DST: 01:30 EST before spring-forward fires');
$e = $evalAt('2026-03-08 07:30:00'); // Sun 03:30 EDT (02:xx skipped)
ok(($e['rule']['name'] ?? '') !== 'DST early', 'DST: skipped 02:xx hour handled via tz conversion');
$e = $evalAt('2026-11-01 05:30:00'); // 01:30 EDT (first)
eq($e['rule']['name'] ?? null, 'DST early', 'DST fall-back first 01:30 fires');
$e = $evalAt('2026-11-01 06:30:00'); // 01:30 EST (second)
eq($e['rule']['name'] ?? null, 'DST early', 'DST fall-back second 01:30 fires');
// Tie-break: equal priority -> earliest created wins.
$tie1 = $mkRule(['name' => 'Tie first', 'priority' => 50]);
$tie2 = $mkRule(['name' => 'Tie second', 'priority' => 50]);
$pdo->prepare("UPDATE auto_reply_rules SET created_at='2026-01-01 00:00:00' WHERE id=?")->execute([$tie1]);
$pdo->prepare("UPDATE auto_reply_rules SET created_at='2026-01-02 00:00:00' WHERE id=?")->execute([$tie2]);
$pdo->exec("UPDATE auto_reply_rules SET enabled=0 WHERE name IN ('January promo','Office hours') OR priority<10");
// Re-enable only ties + always for a clean tie test at a neutral time:
$pdo->exec("UPDATE auto_reply_rules SET enabled=1 WHERE name IN ('Tie first','Tie second','Always')");
$e = $evalAt('2026-02-04 03:00:00'); // Wed 11:00 Manila
eq($e['rule']['name'] ?? null, 'Tie first', 'priority tie broken by earliest created_at');
// Cooldown:
$pdo->prepare("INSERT INTO auto_reply_log(rule_id, conversation_id, phone_e164, evaluated_at, fired, reason) VALUES(?,?,?,?,1,'test')")
    ->execute([$tie1, $convId, $phone, '2026-02-04 03:00:00']);
$e = $evalAt('2026-02-04 03:10:00');
ok($e['rule'] === null && str_contains($e['reason'], 'Cooldown'), 'cooldown suppresses immediate re-reply');

// ---------- Image processor ----------
$processor = new ImageProcessor($config['mms']);
// PNG with transparency, oversized
$png = imagecreatetruecolor(1600, 800);
imagealphablending($png, false); imagesavealpha($png, true);
$transparent = imagecolorallocatealpha($png, 0, 0, 0, 127);
imagefilledrectangle($png, 0, 0, 1599, 799, $transparent);
imagefilledrectangle($png, 100, 100, 300, 300, imagecolorallocatealpha($png, 255, 0, 0, 0));
ob_start(); imagepng($png); $pngBytes = (string)ob_get_clean();
$pr = $processor->process($pngBytes);
ok($pr['ok'] && $pr['width'] <= 1280 && $pr['size'] <= $config['mms']['max_bytes'], 'PNG resized within limits');
$check = imagecreatefromstring($pr['bytes']);
$corner = imagecolorsforindex($check, imagecolorat($check, 0, 0));
ok(($corner['alpha'] ?? 0) > 0, 'PNG transparency preserved after resize');
// JPEG oversized
$jpg = imagecreatetruecolor(3000, 2000);
for ($x = 0; $x < 3000; $x += 60) imagefilledrectangle($jpg, $x, 0, $x + 30, 2000, imagecolorallocate($jpg, $x % 256, 128, 255 - ($x % 256)));
ob_start(); imagejpeg($jpg, null, 95); $jpgBytes = (string)ob_get_clean();
$pr2 = $processor->process($jpgBytes);
ok($pr2['ok'] && $pr2['width'] <= 1280 && $pr2['height'] <= 1280 && $pr2['size'] <= $config['mms']['max_bytes'], 'JPEG resized/compressed within limits');
// Static GIF
$gif = imagecreatetruecolor(2000, 1000);
imagefilledrectangle($gif, 0, 0, 1999, 999, imagecolorallocate($gif, 0, 200, 0));
ob_start(); imagegif($gif); $gifBytes = (string)ob_get_clean();
$pr3 = $processor->process($gifBytes);
ok($pr3['ok'] && $pr3['mime'] === 'image/gif' && $pr3['width'] <= 1280, 'GIF resized within limits');
// Animated GIF detection + oversized animated rejected kindly
ok(ImageProcessor::isAnimatedGif("GIF89a....NETSCAPE2.0...."), 'animated GIF marker detected');
ok(!ImageProcessor::isAnimatedGif($gifBytes), 'static GIF not flagged animated');
$strict = new ImageProcessor(['allowed_mimes' => ['image/jpeg', 'image/png', 'image/gif'], 'max_upload_bytes' => 10000000, 'max_bytes' => 1000, 'max_dimension' => 1280, 'jpeg_quality_start' => 85, 'jpeg_quality_min' => 40]);
$animatedBytes = $gifBytes . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . str_repeat("\x00", 5000);
$pr4 = $strict->process($animatedBytes);
ok(!$pr4['ok'] && !empty($pr4['animated']), 'oversized animated GIF refused (animation preserved)');
// Invalid
ok(!$processor->process('not an image')['ok'], 'non-image rejected');

// ---------- Bulk classification ----------
// routes_part2 defines r_bulk_classify via include inside route_request; load it directly here:
if (!function_exists('r_bulk_classify')) require_once $root . '/api/routes_part2.php';
$pdo->prepare("INSERT OR IGNORE INTO blocked_numbers(sms_number_id, phone_e164, blocked_by) VALUES(601,'+639174444444',?)")->execute([$userAId]);
$pdo->prepare("INSERT OR IGNORE INTO opt_outs(sms_number_id, phone_e164, source) VALUES(601,'+639175555555','test')")->execute();
$classified = r_bulk_classify($app, $sender, 601, ['number', 'name', 'first_name', 'city'], [
    ['09171112222', 'Maria Clara', 'Maria', 'Manila'],
    ['+639171112222', 'Maria Again', 'Maria', 'Manila'],
    ['not-a-number', 'Bad Row', 'Bad', 'Nowhere'],
    ['+639174444444', 'Blocked Bob', 'Bob', 'X'],
    ['+639175555555', 'Opted Out', 'Opt', 'Y'],
], 'Hi {first_name} from {city}!');
eq($classified[0]['classification'], 'valid', 'bulk: valid row');
eq($classified[0]['phone_e164'], '+639171112222', 'bulk: number normalised');
eq($classified[0]['rendered_body'], 'Hi Maria from Manila!', 'bulk: template variables rendered');
eq($classified[1]['classification'], 'duplicate', 'bulk: duplicate detected');
eq($classified[2]['classification'], 'invalid', 'bulk: invalid detected');
eq($classified[3]['classification'], 'blocked', 'bulk: blocked detected');
eq($classified[4]['classification'], 'opted_out', 'bulk: opted-out detected');

// ---------- XLSX round-trip ----------
$tmpXlsx = tempnam(sys_get_temp_dir(), 't') . '.xlsx';
Xlsx::write($tmpXlsx, [
    ['number', 'name'],
    [Util::neutralizeCell('+639171234567'), Util::neutralizeCell('=evil formula')],
    [Util::neutralizeCell('+15551234567'), Util::neutralizeCell('@attacker')],
]);
$rowsBack = Xlsx::read($tmpXlsx);
@unlink($tmpXlsx);
eq($rowsBack[1][0] ?? null, '+639171234567', 'xlsx: E.164 survives export untouched');
eq($rowsBack[1][1] ?? null, '=evil formula', 'xlsx: formula cell neutralised then safely restored on read');

// ---------- CSV parse helpers ----------
[$hdrs, $drows] = r_parse_csv("number,name\n+639171234567,\"' =x\".replace(' ','')\n");
ok($hdrs[0] === 'number', 'csv header parsed');

// ---------- FTS (when available) ----------
if ($app->db->ftsAvailable) {
    $fid = $store->upsertNsMessage($convId, [
        'id' => 9200, 'timestamp' => '2026-01-07 08:00:00', 'type' => 'sms', 'direction' => 'orig',
        'text' => 'zebrapricetag unique', 'status' => 'read', 'from-number' => '639176666666',
        'dialed' => '639171111111', 'terminating-number' => '639171111111', 'media-type' => '', 'media-size' => 0,
    ], 601, '+639176666666', 501);
    // upsert went to a different conversation (new remote) — FTS row is keyed by message id regardless.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages_fts WHERE rowid=? AND messages_fts MATCH 'zebrapricetag'");
    $stmt->execute([$fid]);
    eq((int)$stmt->fetchColumn(), 1, 'FTS index contains new message body');
} else {
    echo "skip - FTS5 unavailable in this PHP build (LIKE fallback will be used)\n";
}

// ---------- Sync reference (fake) ----------
$stats = $sync->syncReferenceData();
ok(($stats['domains'] ?? 0) >= 1 && ($stats['numbers'] ?? 0) >= 1, 'reference sync upserts domains/numbers');
eq((int)$pdo->query("SELECT ns_user_id FROM sms_numbers WHERE number_e164='+639179999999'")->fetchColumn(), 501, 'sync links number whose dest is user@domain form to the short-form NS user');
$resolveTest = $number1; $resolveTest['ns_user_id'] = null; $resolveTest['dest'] = '1000@test.example';
$resolvedRow = $sender->resolveNsUserForNumber($resolveTest);
ok($resolvedRow !== null && (int)$resolvedRow['id'] === 501, 'send resolution tolerates user@domain dest when ns_user_id is unset');
$threadStats = $sync->syncNsUser(501, true);
ok(($threadStats['sessions'] ?? 0) >= 1, 'thread sync ingests sessions');
$convAfter = $pdo->query("SELECT history_complete FROM conversations WHERE sms_number_id=601 AND remote_number='+639173333333'")->fetchColumn();
eq((int)$convAfter, 1, 'history marked complete after full fetch');

// ---------- Subscriptions (409 handling) ----------
$fake->subscriptionExists = true;
$subResults = $sync->ensureSubscriptions();
ok(count($subResults) >= 1, 'subscription ensure handles 409 gracefully');
$fake->subscriptionExists = false;

// ---------- Time format + delivery stamps + recurrence ----------
$fake->failSms = false; $fake->failAll = false;
eq((string)$pdo->query("SELECT time_format FROM users WHERE id={$userAId}")->fetchColumn(), '12', 'users default to 12-hour time format');

eq(Worker::nextOccurrenceUtc(['recurrence' => 'daily', 'timezone' => 'Asia/Manila', 'run_at_utc' => '2026-01-15 01:00:00']), '2026-01-16 01:00:00', 'daily recurrence keeps 9AM Manila wall time');
eq(Worker::nextOccurrenceUtc(['recurrence' => 'weekdays', 'timezone' => 'Asia/Manila', 'run_at_utc' => '2026-01-16 01:00:00']), '2026-01-19 01:00:00', 'weekdays recurrence skips weekend (Fri -> Mon)');
eq(Worker::nextOccurrenceUtc(['recurrence' => 'monthly', 'timezone' => 'Asia/Manila', 'run_at_utc' => '2026-01-31 01:00:00', 'recurrence_anchor_day' => 31]), '2026-02-28 01:00:00', 'monthly anchor 31 clamps to Feb 28');
eq(Worker::nextOccurrenceUtc(['recurrence' => 'monthly', 'timezone' => 'Asia/Manila', 'run_at_utc' => '2026-02-28 01:00:00', 'recurrence_anchor_day' => 31]), '2026-03-31 01:00:00', 'monthly anchor preserved after short month (Feb 28 -> Mar 31)');
eq(Worker::nextOccurrenceUtc(['recurrence' => 'daily', 'timezone' => 'America/New_York', 'run_at_utc' => '2026-03-07 14:00:00']), '2026-03-08 13:00:00', 'daily recurrence keeps wall time across DST spring-forward');
eq(Worker::nextOccurrenceUtc(['recurrence' => 'none', 'timezone' => 'Asia/Manila', 'run_at_utc' => '2026-01-15 01:00:00']), null, 'non-recurring schedule has no next occurrence');

$drId = $store->upsertNsMessage($convId, [
    'id' => 9300, 'timestamp' => '2026-01-07 10:00:00', 'type' => 'sms', 'direction' => 'term',
    'text' => 'Track my stamps', 'status' => 'delivered', 'from-number' => '639171111111',
    'dialed' => '639173333333', 'terminating-number' => '639173333333', 'media-type' => '', 'media-size' => 0,
], 601, '+639173333333', 501);
$drRow = $pdo->query("SELECT * FROM messages WHERE id={$drId}")->fetch();
ok(!empty($drRow['delivered_at']), 'delivered_at recorded when NS reports delivered');
ok(empty($drRow['read_at']), 'read_at empty before NS reports read');
$pdo->prepare("UPDATE messages SET delivered_at='2026-01-07 10:05:00' WHERE id=?")->execute([$drId]);
$store->upsertNsMessage($convId, [
    'id' => 9300, 'timestamp' => '2026-01-07 10:00:00', 'type' => 'sms', 'direction' => 'term',
    'text' => 'Track my stamps', 'status' => 'read', 'from-number' => '639171111111',
    'dialed' => '639173333333', 'terminating-number' => '639173333333', 'media-type' => '', 'media-size' => 0,
], 601, '+639173333333', 501);
$drRow2 = $pdo->query("SELECT * FROM messages WHERE id={$drId}")->fetch();
eq($drRow2['delivered_at'], '2026-01-07 10:05:00', 'delivered_at keeps first-observed time on later updates');
ok(!empty($drRow2['read_at']), 'read_at recorded when NS reports read');

$insSched = $pdo->prepare(
    "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, run_at_utc, timezone, recurrence, recurrence_anchor_day)
     VALUES(?,?,?,?,?,?,?,?,?)"
);
$dueWall = gmdate('Y-m-d H:i:s', time() - 60);
$insSched->execute([$userAId, $convId, 601, '+639173333333', 'Daily standup ping', $dueWall, 'Asia/Manila', 'daily', 0]);
$recId = (int)$pdo->lastInsertId();
$fake->calls = [];
$worker->tick(10, 5);
$recRow = $pdo->query("SELECT * FROM scheduled_messages WHERE id={$recId}")->fetch();
eq($recRow['status'], 'sent', 'due recurring message sent');
$nextRow = $pdo->query("SELECT * FROM scheduled_messages WHERE body='Daily standup ping' AND status='pending' ORDER BY id DESC LIMIT 1")->fetch();
ok($nextRow !== false, 'next daily occurrence spawned as pending');
if ($nextRow) {
    eq($nextRow['run_at_utc'], Worker::nextOccurrenceUtc($recRow), 'spawned occurrence run time matches nextOccurrenceUtc');
    eq((int)$nextRow['recurrence_count'], 1, 'spawned occurrence carries recurrence_count 1');
    eq($nextRow['recurrence'], 'daily', 'spawned occurrence keeps recurrence pattern');
}
$postsBefore = count($fake->postsTo('/messages'));
ok($postsBefore >= 1, 'recurring send hit NS exactly once so far');
$worker->tick(10, 5);
eq(count($fake->postsTo('/messages')), $postsBefore, 'spawned future occurrence is not sent early');

$insSched->execute([$userAId, $convId, 601, '+639173333333', 'Until ping', $dueWall, 'Asia/Manila', 'daily', 0]);
$untilId = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE scheduled_messages SET recurrence_until=? WHERE id=?")->execute([gmdate('Y-m-d', time() - 86400), $untilId]);
$countBefore = (int)$pdo->query("SELECT COUNT(*) FROM scheduled_messages WHERE body='Until ping'")->fetchColumn();
$worker->tick(10, 5);
eq($pdo->query("SELECT status FROM scheduled_messages WHERE id={$untilId}")->fetchColumn(), 'sent', 'until-bounded occurrence still sends its final run');
eq((int)$pdo->query("SELECT COUNT(*) FROM scheduled_messages WHERE body='Until ping'")->fetchColumn(), $countBefore, 'no new occurrence spawned past recurrence_until');

$insSched->execute([$userAId, $convId, 601, '+639173333333', 'Paused ping', $dueWall, 'Asia/Manila', 'none', 0]);
$pausedId = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE scheduled_messages SET status='paused' WHERE id=?")->execute([$pausedId]);
$fake->calls = [];
$worker->tick(10, 5);
eq($pdo->query("SELECT status FROM scheduled_messages WHERE id={$pausedId}")->fetchColumn(), 'paused', 'paused scheduled message stays paused when due');
eq(count($fake->postsTo('/messages')), 0, 'paused scheduled message is not sent');

// ---------- Cleanup + summary ----------
@unlink($testDb);
echo "\n=== {$pass} passed, {$fail} failed ===\n";
if ($failures) { echo "Failures:\n - " . implode("\n - ", $failures) . "\n"; }
exit($fail > 0 ? 1 : 0);
