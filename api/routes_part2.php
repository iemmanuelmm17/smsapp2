<?php
declare(strict_types=1);

/** Second half of user-facing routes. Returns true when handled. */
function route_request_part2(array $svc, array $user, string $method, string $path): bool
{
    /** @var App $app */ $app = $svc['app'];
    /** @var NsClient $ns */ $ns = $svc['ns'];
    /** @var MessagingService $store */ $store = $svc['store'];
    /** @var SyncService $sync */ $sync = $svc['sync'];
    /** @var SendService $sender */ $sender = $svc['sender'];
    /** @var ProcessingService $processing */ $processing = $svc['processing'];
    /** @var Worker $worker */ $worker = $svc['worker'];
    $pdo = $app->pdo;
    $feature = fn(string $k): bool => !empty($app->config['features'][$k]);
    $cc = $app->config['country_calling_codes'];
    $defCountry = $app->config['default_country'];

    // ---- Resolve sending context (number + NS user + conversation) ----
    $resolveSend = function (?int $conversationId, ?int $fromNumberId, ?string $toRaw) use ($app, $sender, $store, $user, $cc, $defCountry): array {
        $number = null; $convId = $conversationId; $toE164 = null;
        if ($conversationId) {
            $s = $app->pdo->prepare("SELECT * FROM conversations WHERE id=?");
            $s->execute([$conversationId]);
            $conv = $s->fetch();
            if (!$conv) return ['ok' => false, 'error' => 'That conversation could not be found.', 'status' => 404];
            if (!$app->canAccessConversation($user, $conversationId)) return ['ok' => false, 'error' => 'That conversation isn’t available to your account.', 'status' => 403];
            $number = $app->pdo->query("SELECT * FROM sms_numbers WHERE id=" . (int)$conv['sms_number_id'])->fetch();
            $toE164 = (string)$conv['remote_number'];
        } else {
            if (!$fromNumberId) return ['ok' => false, 'error' => 'Please choose which number to send from.'];
            $number = $app->pdo->query("SELECT * FROM sms_numbers WHERE id=" . (int)$fromNumberId)->fetch();
            if (!$number) return ['ok' => false, 'error' => 'That sending number could not be found.', 'status' => 404];
            if (!$app->canUseNumber($user, (int)$number['id'])) return ['ok' => false, 'error' => 'You can’t send from that number.', 'status' => 403];
            $toE164 = Util::toE164($toRaw, $defCountry, $cc);
            if ($toE164 === null) return ['ok' => false, 'error' => 'Please enter a valid phone number.'];
            $convId = $store->findOrCreateConversation((int)$number['id'], $toE164);
        }
        if (!$number) return ['ok' => false, 'error' => 'Sending number not found.', 'status' => 404];
        $nsUser = $sender->resolveNsUserForNumber($number);
        if (!$nsUser) return ['ok' => false, 'error' => 'This number isn’t fully set up yet. Please ask your administrator to link it.', 'status' => 200];
        if (!$sender->userCanUseNsUser($user, (int)$nsUser['id']) && !$app->canUseNumber($user, (int)$number['id'])) return ['ok' => false, 'error' => 'You can’t send from this number with your account yet. Please ask your administrator to assign it to you.', 'status' => 403];
        return ['ok' => true, 'number' => $number, 'ns_user' => $nsUser, 'conversation_id' => $convId, 'to' => $toE164];
    };

    $doSendNow = function (array $ctx, string $mode, string $body, ?array $media, ?string $clientId) use ($sender, $user): array {
        if ($mode === 'media_now') {
            return $sender->sendMediaNow($user, $ctx['number'], $ctx['ns_user'], (int)$ctx['conversation_id'], (string)$ctx['to'], $body, $media);
        }
        if ($mode === 'mms') {
            return $sender->sendMms($user, $ctx['number'], $ctx['ns_user'], (int)$ctx['conversation_id'], (string)$ctx['to'], $body, $media, $clientId);
        }
        return $sender->sendSms($user, $ctx['number'], $ctx['ns_user'], (int)$ctx['conversation_id'], (string)$ctx['to'], $body, $clientId);
    };

    $loadMedia = function (?int $mediaId) use ($pdo, $user, $app) {
        if (!$mediaId) return null;
        $s = $pdo->prepare("SELECT * FROM media WHERE id=?");
        $s->execute([$mediaId]);
        $m = $s->fetch();
        if (!$m) return null;
        if ((int)$m['uploaded_by'] !== (int)$user['id'] && $user['role'] !== 'super_admin') {
            // Allow media attached to a visible conversation (e.g. retry flows).
            $chk = $pdo->prepare("SELECT c.sms_number_id FROM messages msg JOIN conversations c ON c.id=msg.conversation_id WHERE msg.media_id=?");
            $chk->execute([$mediaId]);
            $allowed = false;
            foreach ($chk->fetchAll() as $r) if ($app->canAccessNumber($user, (int)$r['sms_number_id'])) { $allowed = true; break; }
            if (!$allowed) return null;
        }
        return $m;
    };

    // ---- Send now (existing thread or new) ----
    if (($path === 'api/messages/send' || $path === 'api/messages/send-new') && $method === 'POST') {
        $b = $app->bodyJson();
        $ctx = $resolveSend(
            !empty($b['conversation_id']) ? (int)$b['conversation_id'] : null,
            !empty($b['from_number_id']) ? (int)$b['from_number_id'] : null,
            $b['to_number'] ?? null
        );
        if (!$ctx['ok']) { r_err($app, $ctx['error'], $ctx['status'] ?? 422); return true; }
        $mode = (string)($b['mode'] ?? 'text');
        $body = (string)($b['body'] ?? '');
        $media = null;
        if (in_array($mode, ['mms', 'media_now'], true)) {
            if (!$feature('mms')) { r_err($app, 'Photo messages are turned off right now.'); return true; }
            $media = $loadMedia(!empty($b['media_id']) ? (int)$b['media_id'] : null);
            if (!$media) { r_err($app, 'Please attach a photo first.'); return true; }
        }
        $result = $doSendNow($ctx, $mode, $body, $media, $b['client_id'] ?? null);
        // Normalise response shapes for the client.
        if (isset($result['media'])) {
            $okCount = ($result['media']['ok'] ? 1 : 0) + (($result['text'] ?? null) && $result['text']['ok'] ? 1 : 0);
            r_ok($app, [
                'conversation_id' => $ctx['conversation_id'],
                'media' => ['ok' => $result['media']['ok'], 'message_id' => $result['media']['message_id'] ?? null, 'error' => $result['media']['error'] ?? null],
                'text' => $result['text'] ? ['ok' => $result['text']['ok'], 'message_id' => $result['text']['message_id'] ?? null, 'error' => $result['text']['error'] ?? null] : null,
                'partial' => $okCount === 1 && ($result['text'] !== null),
            ], ($result['media']['ok'] || ($result['text'] && $result['text']['ok'])) ? 200 : 422);
            return true;
        }
        if (empty($result['ok'])) {
            r_ok($app, ['ok' => false, 'conversation_id' => $ctx['conversation_id'], 'message_id' => $result['message_id'] ?? null, 'error' => $result['error']], 200);
            return true;
        }
        r_ok($app, ['ok' => true, 'conversation_id' => $ctx['conversation_id'], 'message_id' => $result['message_id']], 201);
        return true;
    }

    if (preg_match('#^api/messages/(\d+)/retry$#', $path, $m) && $method === 'POST') {
        $msgId = (int)$m[1];
        $s = $pdo->prepare("SELECT c.sms_number_id FROM messages msg JOIN conversations c ON c.id=msg.conversation_id WHERE msg.id=?");
        $s->execute([$msgId]);
        $row = $s->fetch();
        if (!$row || !$app->canAccessNumber($user, (int)$row['sms_number_id'])) { r_err($app, 'That message isn’t available to your account.', 404, 'not_found'); return true; }
        $r = $sender->retryMessage($user, $msgId);
        r_ok($app, ['ok' => !empty($r['ok']), 'message_id' => $r['message_id'] ?? null, 'error' => $r['error'] ?? null], !empty($r['ok']) ? 201 : 200);
        return true;
    }

    // ---- Drafts ----
    if ($path === 'api/drafts' && $method === 'GET') {
        $s = $pdo->prepare("SELECT d.*, sn.number_e164 AS from_number FROM drafts d LEFT JOIN sms_numbers sn ON sn.id=d.from_sms_number_id WHERE d.app_user_id=? ORDER BY d.updated_at DESC LIMIT 100");
        $s->execute([$user['id']]);
        $out = [];
        foreach ($s->fetchAll() as $d) {
            $name = '';
            if (!empty($d['conversation_id'])) $name = $store->displayNameFor((int)$d['conversation_id'], (int)$user['id']);
            $out[] = [
                'id' => (int)$d['id'], 'conversation_id' => $d['conversation_id'] ? (int)$d['conversation_id'] : null,
                'to_number' => $d['to_number'], 'from_number_id' => $d['from_sms_number_id'] ? (int)$d['from_sms_number_id'] : null,
                'from_number' => $d['from_number'] ?? '', 'body' => $d['body'], 'name' => $name,
                'updated_at' => $d['updated_at'],
            ];
        }
        r_ok($app, $out);
        return true;
    }
    if ($path === 'api/drafts' && $method === 'PUT') {
        $b = $app->bodyJson();
        $convId = !empty($b['conversation_id']) ? (int)$b['conversation_id'] : null;
        if ($convId && !$app->canAccessConversation($user, $convId)) { r_err($app, 'That conversation isn’t available.', 403); return true; }
        $body = (string)($b['body'] ?? '');
        $to = (string)($b['to_number'] ?? '');
        $fromId = !empty($b['from_number_id']) ? (int)$b['from_number_id'] : null;
        if ($body === '' && (int)($b['clear'] ?? 0) === 0 && $convId === null && $to === '') {
            r_ok($app, ['ok' => true]); return true;
        }
        // Upsert by (user, conversation) or (user, to, from).
        $pdo->prepare("DELETE FROM drafts WHERE app_user_id=? AND conversation_id IS ? AND to_number=? AND from_sms_number_id IS ?")
            ->execute([$user['id'], $convId, $to, $fromId]);
        if ($body !== '') {
            $pdo->prepare("INSERT INTO drafts(app_user_id, conversation_id, to_number, from_sms_number_id, body) VALUES(?,?,?,?,?)")
                ->execute([$user['id'], $convId, $to, $fromId, $body]);
        }
        r_ok($app, ['ok' => true]);
        return true;
    }
    if (preg_match('#^api/drafts/(\d+)$#', $path, $m) && $method === 'DELETE') {
        $pdo->prepare("DELETE FROM drafts WHERE id=? AND app_user_id=?")->execute([$m[1], $user['id']]);
        r_ok($app, ['ok' => true]);
        return true;
    }

    // ---- Templates ----
    if ($path === 'api/templates' && $method === 'GET') {
        $s = $pdo->prepare(
            "SELECT * FROM templates WHERE scope='global' OR (scope='personal' AND app_user_id=?)
             ORDER BY scope DESC, title ASC"
        );
        $s->execute([$user['id']]);
        r_ok($app, array_map(fn($t) => [
            'id' => (int)$t['id'], 'scope' => $t['scope'], 'title' => $t['title'], 'body' => $t['body'],
            'mine' => (int)($t['app_user_id'] ?? 0) === (int)$user['id'],
        ], $s->fetchAll()));
        return true;
    }
    if ($path === 'api/templates' && $method === 'POST') {
        $b = $app->bodyJson();
        $scope = ($b['scope'] ?? 'personal') === 'global' ? 'global' : 'personal';
        if ($scope === 'global' && !$app->isAdmin($user)) $scope = 'personal';
        $title = trim((string)($b['title'] ?? '')); $bodyText = (string)($b['body'] ?? '');
        if ($title === '' || trim($bodyText) === '') { r_err($app, 'Please give the template a title and a message.'); return true; }
        $pdo->prepare("INSERT INTO templates(scope, app_user_id, title, body) VALUES(?,?,?,?)")
            ->execute([$scope, $scope === 'personal' ? $user['id'] : null, $title, $bodyText]);
        r_ok($app, ['id' => (int)$pdo->lastInsertId()], 201);
        return true;
    }
    if (preg_match('#^api/templates/(\d+)$#', $path, $m)) {
        $tid = (int)$m[1];
        $s = $pdo->prepare("SELECT * FROM templates WHERE id=?"); $s->execute([$tid]);
        $t = $s->fetch();
        $canEdit = $t && (($t['scope'] === 'personal' && (int)$t['app_user_id'] === (int)$user['id']) || ($t['scope'] === 'global' && $app->isAdmin($user)));
        if (!$canEdit) { r_err($app, 'That template isn’t available to edit.', 403); return true; }
        if ($method === 'PUT') {
            $b = $app->bodyJson();
            $pdo->prepare("UPDATE templates SET title=?, body=?, updated_at=datetime('now') WHERE id=?")
                ->execute([trim((string)($b['title'] ?? $t['title'])), (string)($b['body'] ?? $t['body']), $tid]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'DELETE') {
            $pdo->prepare("DELETE FROM templates WHERE id=?")->execute([$tid]);
            r_ok($app, ['ok' => true]); return true;
        }
    }

    // ---- Scheduled ----
    if ($path === 'api/scheduled' && $method === 'GET') {
        $vis = $app->visibleNumberIds($user);
        $sql = "SELECT sm.*, sn.number_e164, c.remote_name FROM scheduled_messages sm
                JOIN sms_numbers sn ON sn.id=sm.sms_number_id
                LEFT JOIN conversations c ON c.id=sm.conversation_id
                WHERE (sm.app_user_id=?" . ($vis !== null ? " OR sn.id IN (" . implode(',', array_fill(0, count($vis), '?')) . ")" : "") . ")
                ORDER BY sm.run_at_utc ASC LIMIT 200";
        $params = [$user['id']];
        if ($vis !== null) $params = array_merge($params, $vis);
        $s = $pdo->prepare($sql); $s->execute($params);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $name = $r['conversation_id'] ? $store->contactName((string)$r['to_number'], (int)$r['sms_number_id'], (int)$user['id']) : '';
            $out[] = [
                'id' => (int)$r['id'], 'conversation_id' => $r['conversation_id'] ? (int)$r['conversation_id'] : null,
                'sms_number_id' => (int)$r['sms_number_id'], 'from_number' => $r['number_e164'],
                'to_number' => $r['to_number'], 'name' => $name !== '' ? $name : Util::prettyPhone((string)$r['to_number']),
                'body' => $r['body'], 'media_id' => $r['media_id'] ? (int)$r['media_id'] : null,
                'send_type' => $r['send_type'], 'run_at_utc' => $r['run_at_utc'], 'timezone' => $r['timezone'],
                'recurrence' => $r['recurrence'] ?? 'none', 'recurrence_until' => $r['recurrence_until'] ?? null,
                'status' => $r['status'], 'last_error' => $r['last_error'], 'created_at' => $r['created_at'],
                'mine' => (int)$r['app_user_id'] === (int)$user['id'],
            ];
        }
        r_ok($app, $out);
        return true;
    }
    if ($path === 'api/scheduled' && $method === 'POST') {
        if (!$feature('scheduled')) { r_err($app, 'Scheduled sending is turned off.'); return true; }
        $b = $app->bodyJson();
        $ctx = $resolveSend(
            !empty($b['conversation_id']) ? (int)$b['conversation_id'] : null,
            !empty($b['from_number_id']) ? (int)$b['from_number_id'] : null,
            $b['to_number'] ?? null
        );
        if (!$ctx['ok']) { r_err($app, $ctx['error'], $ctx['status'] ?? 422); return true; }
        $tzName = (string)($b['timezone'] ?? $user['timezone'] ?? 'Asia/Manila');
        try { $tz = new DateTimeZone($tzName); } catch (Throwable) { r_err($app, 'That timezone isn’t recognised.'); return true; }
        $local = trim((string)($b['run_at_local'] ?? ''));
        try { $dt = new DateTimeImmutable($local, $tz); } catch (Throwable) { r_err($app, 'Please choose a valid date and time.'); return true; }
        $runUtc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if (strtotime($runUtc) <= time()) { r_err($app, 'That time has already passed. Please choose a future time.'); return true; }
        $mode = (string)($b['mode'] ?? (($b['media_id'] ?? null) ? 'mms' : 'sms'));
        $mediaId = !empty($b['media_id']) ? (int)$b['media_id'] : null;
        if ($mediaId && !$loadMedia($mediaId)) { r_err($app, 'That photo couldn’t be found.'); return true; }
        $recurrence = (string)($b['recurrence'] ?? 'none');
        if (!in_array($recurrence, ['none', 'daily', 'weekdays', 'monthly'], true)) { r_err($app, 'That repeat option isn’t recognised.'); return true; }
        $recUntil = trim((string)($b['recurrence_until'] ?? ''));
        if ($recurrence !== 'none' && $recUntil !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $recUntil) || $recUntil < $dt->format('Y-m-d')) {
                r_err($app, 'Please choose a repeat-until date on or after the first send date (in the schedule timezone).'); return true;
            }
        } else {
            $recUntil = '';
        }
        $anchorDay = $recurrence === 'monthly' ? (int)$dt->format('j') : 0;
        $pdo->prepare(
            "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, media_id, send_type, run_at_utc, timezone, recurrence, recurrence_until, recurrence_anchor_day)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $user['id'], $ctx['conversation_id'], $ctx['number']['id'], $ctx['to'], (string)($b['body'] ?? ''),
            $mediaId, $mode === 'media_now' ? 'media_now' : ($mediaId ? 'mms' : 'sms'), $runUtc, $tzName,
            $recurrence, $recUntil ?: null, $anchorDay,
        ]);
        r_ok($app, ['id' => (int)$pdo->lastInsertId(), 'run_at_utc' => $runUtc], 201);
        return true;
    }
    if (preg_match('#^api/scheduled/(\d+)(/(edit|cancel|pause|resume|send-now|retry|duplicate))?$#', $path, $m)) {
        $id = (int)$m[1];
        $s = $pdo->prepare("SELECT * FROM scheduled_messages WHERE id=?"); $s->execute([$id]);
        $sch = $s->fetch();
        if (!$sch || ((int)$sch['app_user_id'] !== (int)$user['id'] && !$app->isAdmin($user))) { r_err($app, 'That scheduled message could not be found.', 404, 'not_found'); return true; }
        if ($method === 'POST' && ($m[3] ?? '') === 'cancel') {
            $upd = $pdo->prepare("UPDATE scheduled_messages SET status='cancelled', updated_at=datetime('now') WHERE id=? AND status IN ('pending','paused')");
            $upd->execute([$id]);
            if ($upd->rowCount() !== 1) { r_err($app, 'Only messages that haven’t been sent yet can be cancelled.'); return true; }
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && ($m[3] ?? '') === 'pause') {
            $upd = $pdo->prepare("UPDATE scheduled_messages SET status='paused', updated_at=datetime('now') WHERE id=? AND status='pending'");
            $upd->execute([$id]);
            if ($upd->rowCount() !== 1) { r_err($app, 'Only queued messages can be paused.'); return true; }
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && ($m[3] ?? '') === 'resume') {
            $upd = $pdo->prepare("UPDATE scheduled_messages SET status='pending', updated_at=datetime('now') WHERE id=? AND status='paused'");
            $upd->execute([$id]);
            if ($upd->rowCount() !== 1) { r_err($app, 'Only paused messages can be resumed.'); return true; }
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && in_array(($m[3] ?? ''), ['send-now', 'retry'], true)) {
            $upd = $pdo->prepare("UPDATE scheduled_messages SET status='pending', run_at_utc=?, last_error='', claim_token=NULL, updated_at=datetime('now') WHERE id=? AND status IN ('pending','paused','failed')");
            $upd->execute([Util::nowUtc(), $id]);
            if ($upd->rowCount() !== 1) { r_err($app, 'This message can’t be sent right now.'); return true; }
            try { $worker->dispatchDueScheduled(); $worker->tick(5, 2); } catch (Throwable) { /* worker will pick it up on its next tick */ }
            r_ok($app, ['ok' => true, 'message' => 'Sending now.']); return true;
        }
        if ($method === 'POST' && ($m[3] ?? '') === 'duplicate') {
            $b = $app->bodyJson();
            $tzName = (string)($b['timezone'] ?? $sch['timezone']);
            try { $tz = new DateTimeZone($tzName); } catch (Throwable) { r_err($app, 'That timezone isn’t recognised.'); return true; }
            $runUtc = null;
            if (!empty($b['run_at_local'])) {
                try { $dtNew = new DateTimeImmutable((string)$b['run_at_local'], $tz); } catch (Throwable) { r_err($app, 'Please choose a valid date and time.'); return true; }
                $runUtc = $dtNew->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                if (strtotime($runUtc) <= time()) { r_err($app, 'That time has already passed. Please choose a future time.'); return true; }
            } elseif (strtotime((string)$sch['run_at_utc']) > time() && $tzName === (string)$sch['timezone']) {
                $runUtc = (string)$sch['run_at_utc'];
            } else {
                $runUtc = (new DateTimeImmutable('tomorrow 08:00', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            $recurrence = (string)($b['recurrence'] ?? ($sch['recurrence'] ?? 'none'));
            if (!in_array($recurrence, ['none', 'daily', 'weekdays', 'monthly'], true)) $recurrence = 'none';
            $recUntil = trim((string)($b['recurrence_until'] ?? ($sch['recurrence_until'] ?? '')));
            $wallDate = (new DateTimeImmutable($runUtc, new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
            if ($recUntil !== '' && $recUntil < $wallDate) $recurrence = 'none';
            if ($recurrence === 'monthly') {
                $anchorDay = !empty($b['run_at_local'])
                    ? (int)(new DateTimeImmutable($runUtc, new DateTimeZone('UTC')))->setTimezone($tz)->format('j')
                    : ((int)($sch['recurrence_anchor_day'] ?? 0) ?: (int)(new DateTimeImmutable((string)$sch['run_at_utc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone((string)$sch['timezone']))->format('j'));
            } else {
                $anchorDay = 0;
            }
            $qmarks = implode(',', array_fill(0, 13, '?'));
            $pdo->prepare(
                "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, media_id, send_type, run_at_utc, timezone, recurrence, recurrence_until, recurrence_count, recurrence_anchor_day)
                 VALUES({$qmarks})"
            )->execute([
                (int)$sch['app_user_id'], $sch['conversation_id'], $sch['sms_number_id'], $sch['to_number'],
                (string)($b['body'] ?? $sch['body']), $sch['media_id'], $sch['send_type'], $runUtc, $tzName,
                $recurrence, $recurrence === 'none' ? null : ($recUntil ?: null), 0, $anchorDay,
            ]);
            r_ok($app, ['id' => (int)$pdo->lastInsertId(), 'run_at_utc' => $runUtc], 201); return true;
        }
        if ($method === 'PUT') {
            if (!in_array($sch['status'], ['pending', 'paused'], true)) { r_err($app, 'Only messages that haven’t been sent yet can be edited.'); return true; }
            $b = $app->bodyJson();
            $tzName = (string)($b['timezone'] ?? $sch['timezone']);
            try { $tz = new DateTimeZone($tzName); $dt = new DateTimeImmutable((string)($b['run_at_local'] ?? ''), $tz); }
            catch (Throwable) { r_err($app, 'Please choose a valid date, time and timezone.'); return true; }
            $runUtc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            if (strtotime($runUtc) <= time()) { r_err($app, 'That time has already passed.'); return true; }
            $recurrence = array_key_exists('recurrence', $b) ? (string)$b['recurrence'] : ((string)($sch['recurrence'] ?? 'none'));
            if (!in_array($recurrence, ['none', 'daily', 'weekdays', 'monthly'], true)) { r_err($app, 'That repeat option isn’t recognised.'); return true; }
            $recUntil = array_key_exists('recurrence_until', $b) ? trim((string)$b['recurrence_until']) : trim((string)($sch['recurrence_until'] ?? ''));
            if ($recurrence !== 'none' && $recUntil !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $recUntil) || $recUntil < $dt->format('Y-m-d'))) {
                r_err($app, 'Please choose a repeat-until date on or after the first send date (in the schedule timezone).'); return true;
            }
            if ($recurrence === 'none') $recUntil = '';
            $anchorDay = $recurrence === 'monthly' ? (int)$dt->format('j') : 0;
            $pdo->prepare("UPDATE scheduled_messages SET body=?, run_at_utc=?, timezone=?, recurrence=?, recurrence_until=?, recurrence_anchor_day=?, updated_at=datetime('now') WHERE id=?")
                ->execute([(string)($b['body'] ?? $sch['body']), $runUtc, $tzName, $recurrence, $recUntil ?: null, $anchorDay, $id]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'DELETE') {
            if (!in_array($sch['status'], ['pending', 'paused', 'failed'], true)) { r_err($app, 'Only messages that haven’t been sent can be deleted.'); return true; }
            $pdo->prepare("DELETE FROM scheduled_messages WHERE id=?")->execute([$id]);
            r_ok($app, ['ok' => true]); return true;
        }
    }

    // ---- Contacts ----
    $contactWhereFor = function (?string $scope) use ($app, $user, $pdo): array {
        // Returns [whereSql, params] enforcing personal=own, shared=assigned domains.
        $conds = []; $params = [];
        $wantPersonal = $scope === null || $scope === 'all' || $scope === 'personal';
        $wantShared = $scope === null || $scope === 'all' || $scope === 'shared';
        if ($wantPersonal) { $conds[] = "(c.scope='personal' AND c.app_user_id=?)"; $params[] = (int)$user['id']; }
        if ($wantShared) {
            if ($app->isAdmin($user)) { $conds[] = "c.scope='shared'"; }
            else {
                $conds[] = "(c.scope='shared' AND c.domain_id IN (SELECT DISTINCT sn.domain_id FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=?))";
                $params[] = (int)$user['id'];
            }
        }
        return ['(' . implode(' OR ', $conds) . ')', $params];
    };

    if ($path === 'api/contacts' && $method === 'GET') {
        [$where, $params] = $contactWhereFor($_GET['scope'] ?? null);
        $sql = "SELECT c.* FROM contacts c WHERE c.deleted_at IS NULL AND $where";
        $allParams = $params;
        if (!empty($_GET['q'])) {
            $like = '%' . $_GET['q'] . '%';
            $sql .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone_cell LIKE ? OR c.company LIKE ? OR c.email LIKE ?)";
            $allParams = array_merge($allParams, [$like, $like, $like, $like, $like]);
        }
        $limit = min(500, max(1, (int)($_GET['limit'] ?? 200)));
        $sql .= " ORDER BY c.first_name, c.last_name LIMIT {$limit}";
        $s = $pdo->prepare($sql); $s->execute($allParams);
        r_ok($app, array_map(fn($c) => [
            'id' => (int)$c['id'], 'scope' => $c['scope'], 'first_name' => $c['first_name'], 'last_name' => $c['last_name'],
            'company' => $c['company'], 'email' => $c['email'], 'phone_cell' => $c['phone_cell'],
            'phone_work' => $c['phone_work'], 'phone_home' => $c['phone_home'], 'phone_fax' => $c['phone_fax'],
            'tags' => $c['tags'], 'domain_id' => $c['domain_id'] ? (int)$c['domain_id'] : null,
            'synced' => !empty($c['ns_contact_id']), 'updated_at' => $c['updated_at'],
        ], $s->fetchAll()));
        return true;
    }
    if ($path === 'api/contacts' && $method === 'POST') {
        $b = $app->bodyJson();
        $scope = ($b['scope'] ?? 'personal') === 'shared' ? 'shared' : 'personal';
        $domainId = !empty($b['domain_id']) ? (int)$b['domain_id'] : null;
        if ($scope === 'shared') {
            if (!$domainId) {
                // Default: first domain among assigned numbers.
                $row = $pdo->prepare("SELECT sn.domain_id FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=? AND sn.domain_id IS NOT NULL LIMIT 1");
                $row->execute([$user['id']]);
                $domainId = $row->fetchColumn() ?: null;
            }
            if (!$domainId) { r_err($app, 'Shared contacts need a domain. Please ask your administrator.'); return true; }
            if (!$app->isAdmin($user)) {
                $chk = $pdo->prepare("SELECT 1 FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=? AND sn.domain_id=? LIMIT 1");
                $chk->execute([$user['id'], $domainId]);
                if (!$chk->fetchColumn()) { r_err($app, 'That domain isn’t assigned to your account.'); return true; }
            }
        }
        $cell = Util::toE164((string)($b['phone_cell'] ?? ''), $defCountry, $cc);
        if ($cell === null && trim((string)($b['phone_cell'] ?? '')) !== '') { r_err($app, 'Please enter a valid mobile number.'); return true; }
        if ($cell === null && trim((string)($b['first_name'] ?? '')) === '' && trim((string)($b['last_name'] ?? '')) === '') {
            r_err($app, 'Please add a name or a phone number.'); return true;
        }
        $tag = strtolower(trim((string)($b['tags'] ?? '')));
        if ($tag !== '' && !in_array($tag, array_map('strtolower', $app->config['provider_tags']), true)) {
            r_err($app, 'That tag isn’t in the allowed list (' . implode(', ', $app->config['provider_tags']) . ').'); return true;
        }
        $pdo->prepare(
            "INSERT INTO contacts(scope, app_user_id, domain_id, first_name, last_name, company, email, phone_cell, phone_work, phone_home, phone_fax, tags)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $scope, $scope === 'personal' ? $user['id'] : null, $scope === 'shared' ? $domainId : null,
            trim((string)($b['first_name'] ?? '')), trim((string)($b['last_name'] ?? '')),
            trim((string)($b['company'] ?? '')), trim((string)($b['email'] ?? '')), $cell ?? '',
            trim((string)($b['phone_work'] ?? '')), trim((string)($b['phone_home'] ?? '')),
            trim((string)($b['phone_fax'] ?? '')), $tag,
        ]);
        $cid = (int)$pdo->lastInsertId();
        if ($feature('contacts_sync')) $worker->enqueue('contact_push', ['contact_id' => $cid], 3);
        r_ok($app, ['id' => $cid], 201);
        return true;
    }
    if (preg_match('#^api/contacts/(\d+)$#', $path, $m)) {
        $cid = (int)$m[1];
        $s = $pdo->prepare("SELECT * FROM contacts WHERE id=?"); $s->execute([$cid]);
        $c = $s->fetch();
        $visible = false;
        if ($c) {
            if ($c['scope'] === 'personal' && (int)$c['app_user_id'] === (int)$user['id']) $visible = true;
            if ($c['scope'] === 'shared') {
                if ($app->isAdmin($user)) $visible = true;
                else {
                    $chk = $pdo->prepare("SELECT 1 FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=? AND sn.domain_id=? LIMIT 1");
                    $chk->execute([$user['id'], $c['domain_id']]);
                    $visible = (bool)$chk->fetchColumn();
                }
            }
        }
        if (!$visible) { r_err($app, 'That contact could not be found.', 404, 'not_found'); return true; }
        if ($method === 'PUT') {
            $b = $app->bodyJson();
            $cell = Util::toE164((string)($b['phone_cell'] ?? $c['phone_cell']), $defCountry, $cc) ?? (string)$c['phone_cell'];
            $tag = strtolower(trim((string)($b['tags'] ?? $c['tags'])));
            if ($tag !== '' && !in_array($tag, array_map('strtolower', $app->config['provider_tags']), true)) {
                r_err($app, 'That tag isn’t in the allowed list.'); return true;
            }
            $pdo->prepare("UPDATE contacts SET first_name=?, last_name=?, company=?, email=?, phone_cell=?, phone_work=?, phone_home=?, phone_fax=?, tags=?, updated_at=datetime('now') WHERE id=?")
                ->execute([
                    trim((string)($b['first_name'] ?? $c['first_name'])), trim((string)($b['last_name'] ?? $c['last_name'])),
                    trim((string)($b['company'] ?? $c['company'])), trim((string)($b['email'] ?? $c['email'])), $cell,
                    trim((string)($b['phone_work'] ?? $c['phone_work'])), trim((string)($b['phone_home'] ?? $c['phone_home'])),
                    trim((string)($b['phone_fax'] ?? $c['phone_fax'])), $tag, $cid,
                ]);
            if ($feature('contacts_sync')) $worker->enqueue('contact_push', ['contact_id' => $cid], 3);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'DELETE') {
            $pdo->prepare("UPDATE contacts SET deleted_at=datetime('now'), updated_at=datetime('now') WHERE id=?")->execute([$cid]);
            if ($feature('contacts_sync')) $worker->enqueue('contact_push', ['contact_id' => $cid], 3);
            r_ok($app, ['ok' => true]); return true;
        }
    }
    if ($path === 'api/contacts/sync' && $method === 'POST') {
        if (!$feature('contacts_sync')) { r_err($app, 'Contacts sync is turned off.'); return true; }
        $worker->enqueue('contacts_pull', [], 1);
        // Also queue pushes for all locally dirty visible contacts.
        [$where, $params] = $contactWhereFor(null);
        $s = $pdo->prepare("SELECT id FROM contacts c WHERE $where AND (ns_contact_id IS NULL OR updated_at > COALESCE(last_synced_at,'1970-01-01'))");
        $s->execute($params);
        foreach ($s->fetchAll() as $r) $worker->enqueue('contact_push', ['contact_id' => (int)$r['id']], 3);
        r_ok($app, ['ok' => true, 'message' => 'Contacts sync started. Refresh in a moment.']);
        return true;
    }
    if ($path === 'api/contacts/import/preview' && $method === 'POST') {
        $up = r_uploaded_bytes('file');
        if (!$up) { r_err($app, 'Please choose a CSV or Excel file to import.'); return true; }
        try { [$headers, $dataRows] = r_spreadsheet_rows($up); }
        catch (Throwable $e) { $app->fail('contacts_import_parse', 'We couldn’t read that file. Please check it and try again.', $e); return true; }
        $map = [];
        foreach (['first_name', 'last_name', 'company', 'email', 'phone_cell', 'phone_work', 'phone_home', 'phone_fax'] as $f) {
            $map[$f] = r_header_index($headers, [$f, str_replace('_', '', $f), $f === 'phone_cell' ? 'phone' : $f, $f === 'phone_cell' ? 'number' : $f]);
        }
        $tagIdx = r_header_index($headers, ['tag', 'tags', 'provider_tag', 'provider']);
        $allowed = array_map('strtolower', $app->config['provider_tags']);
        $rows = []; $errors = 0;
        foreach ($dataRows as $i => $row) {
            $get = fn($idx) => $idx === null ? '' : Util::deneutralizeCell((string)($row[$idx] ?? ''));
            $cellRaw = $get($map['phone_cell']);
            $e164 = $cellRaw !== '' ? Util::toE164($cellRaw, $defCountry, $cc) : null;
            $tag = strtolower(trim($get($tagIdx)));
            $rowErrors = [];
            if ($cellRaw !== '' && $e164 === null) $rowErrors[] = 'Invalid phone number.';
            if ($tag !== '' && !in_array($tag, $allowed, true)) $rowErrors[] = 'Tag “' . $tag . '” is not in the allowed list.';
            $email = $get($map['email']);
            if ($email !== '' && !str_contains($email, '@')) $rowErrors[] = 'Email looks invalid.';
            if ($rowErrors) $errors++;
            $rows[] = [
                'row_no' => $i + 1,
                'first_name' => $get($map['first_name']), 'last_name' => $get($map['last_name']),
                'company' => $get($map['company']), 'email' => $email,
                'phone_cell' => $e164 ?? $cellRaw,
                'phone_work' => $get($map['phone_work']), 'phone_home' => $get($map['phone_home']), 'phone_fax' => $get($map['phone_fax']),
                'tags' => $tag, 'errors' => $rowErrors,
            ];
        }
        r_ok($app, ['headers' => $headers, 'rows' => $rows, 'error_rows' => $errors, 'total' => count($rows)]);
        return true;
    }
    if ($path === 'api/contacts/import/commit' && $method === 'POST') {
        $b = $app->bodyJson();
        $rows = is_array($b['rows'] ?? null) ? $b['rows'] : [];
        $scope = ($b['scope'] ?? 'personal') === 'shared' ? 'shared' : 'personal';
        $domainId = !empty($b['domain_id']) ? (int)$b['domain_id'] : null;
        if ($scope === 'shared' && !$domainId) {
            $row = $pdo->prepare("SELECT sn.domain_id FROM user_sms_numbers usn JOIN sms_numbers sn ON sn.id=usn.sms_number_id WHERE usn.app_user_id=? AND sn.domain_id IS NOT NULL LIMIT 1");
            $row->execute([$user['id']]);
            $domainId = $row->fetchColumn() ?: null;
        }
        $imported = 0; $skipped = 0;
        foreach ($rows as $r) {
            if (!is_array($r) || !empty($r['errors'])) { $skipped++; continue; }
            $cell = Util::toE164((string)($r['phone_cell'] ?? ''), $defCountry, $cc) ?? '';
            $tag = strtolower(trim((string)($r['tags'] ?? '')));
            $pdo->prepare(
                "INSERT INTO contacts(scope, app_user_id, domain_id, first_name, last_name, company, email, phone_cell, phone_work, phone_home, phone_fax, tags)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
            )->execute([
                $scope, $scope === 'personal' ? $user['id'] : null, $scope === 'shared' ? $domainId : null,
                trim((string)($r['first_name'] ?? '')), trim((string)($r['last_name'] ?? '')),
                trim((string)($r['company'] ?? '')), trim((string)($r['email'] ?? '')), $cell,
                trim((string)($r['phone_work'] ?? '')), trim((string)($r['phone_home'] ?? '')),
                trim((string)($r['phone_fax'] ?? '')), $tag,
            ]);
            $cid = (int)$pdo->lastInsertId();
            if ($feature('contacts_sync')) $worker->enqueue('contact_push', ['contact_id' => $cid], 3);
            $imported++;
        }
        r_ok($app, ['imported' => $imported, 'skipped' => $skipped]);
        return true;
    }
    if ($path === 'api/contacts/export' && $method === 'GET') {
        [$where, $params] = $contactWhereFor($_GET['scope'] ?? null);
        $s = $pdo->prepare("SELECT c.* FROM contacts c WHERE c.deleted_at IS NULL AND $where ORDER BY c.first_name, c.last_name");
        $s->execute($params);
        $headers = ['first_name', 'last_name', 'company', 'email', 'phone_cell', 'phone_work', 'phone_home', 'phone_fax', 'tag', 'scope'];
        $rows = [];
        foreach ($s->fetchAll() as $c) {
            $rows[] = array_map(fn($v) => Util::neutralizeCell($v), [$c['first_name'], $c['last_name'], $c['company'], $c['email'], $c['phone_cell'], $c['phone_work'], $c['phone_home'], $c['phone_fax'], $c['tags'], $c['scope']]);
        }
        $format = ($_GET['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        if ($format === 'xlsx') {
            $tmp = tempnam(sys_get_temp_dir(), 'exp') . '.xlsx';
            Xlsx::write($tmp, array_merge([$headers], $rows), 'Contacts');
            r_download($app, $tmp, 'contacts.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            @unlink($tmp);
        } else {
            $headersOut = array_map(fn($h) => Util::neutralizeCell($h), $headers);
            $csv = r_csv_bytes($headers, array_map(fn($r) => array_map(fn($v) => Util::neutralizeCell($v), $r), $rows));
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="contacts.csv"');
            echo $csv;
        }
        return true;
    }

    // ---- Bulk ----
    if ($path === 'api/bulk/sample' && $method === 'GET') {
        $headers = ['number', 'name', 'first_name', 'city'];
        $examples = [
            ['+639171234567', 'Maria Clara', 'Maria', 'Manila'],
            ['+15551234567', 'John Smith', 'John', 'Austin'],
            ['=not-a-formula-name', 'Safe Text', 'Safe', 'Cebu'],
        ];
        $rows = array_map(fn($r) => array_map(fn($v) => Util::neutralizeCell($v), $r), $examples);
        $tmp = tempnam(sys_get_temp_dir(), 'sample') . '.xlsx';
        Xlsx::write($tmp, array_merge([$headers], $rows), 'Recipients');
        r_download($app, $tmp, 'bulk-sample.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        @unlink($tmp);
        return true;
    }
    if ($path === 'api/bulk/preview' && $method === 'POST') {
        if (!$feature('bulk')) { r_err($app, 'Bulk sending is turned off.'); return true; }
        $fromId = (int)($_POST['from_number_id'] ?? 0);
        $templateBody = (string)($_POST['template_body'] ?? '');
        $title = trim((string)($_POST['title'] ?? 'Bulk campaign'));
        if (!$fromId || trim($templateBody) === '') { r_err($app, 'Please choose a sending number, add your message, and upload a recipient list.'); return true; }
        if (!$app->canUseNumber($user, $fromId)) { r_err($app, 'You can’t send from that number.', 403); return true; }
        $up = r_uploaded_bytes('file');
        if (!$up) { r_err($app, 'Please upload the recipient spreadsheet (.xlsx or .csv).'); return true; }
        try { [$headers, $dataRows] = r_spreadsheet_rows($up); }
        catch (Throwable $e) { $app->fail('bulk_parse', 'We couldn’t read that spreadsheet. Please re-save it as .xlsx and try again.', $e); return true; }
        $maxRows = (int)$app->config['bulk']['max_rows'];
        if (count($dataRows) > $maxRows) { r_err($app, "That list has more than {$maxRows} recipients. Please split it into smaller batches."); return true; }
        $classified = r_bulk_classify($app, $sender, $fromId, $headers, $dataRows, $templateBody);
        $mediaId = null;
        if (!empty($_FILES['media']) && ($_FILES['media']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $mup = r_uploaded_bytes('media');
            if ($mup) {
                $result = (new ImageProcessor($app->config['mms']))->process($mup['bytes']);
                if (!$result['ok']) { r_err($app, $result['error']); return true; }
                $mediaId = $store->saveMediaFile($result['bytes'], $result['mime'], substr($mup['name'], 0, 120), 'upload', (int)$user['id']);
            }
        }
        $pdo->prepare("INSERT INTO bulk_campaigns(app_user_id, sms_number_id, title, template_body, media_id, status, total_rows) VALUES(?,?,?,?,?,'ready',?)")
            ->execute([$user['id'], $fromId, $title, $templateBody, $mediaId, count($classified)]);
        $cid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare(
            "INSERT INTO bulk_rows(campaign_id, row_no, phone_raw, phone_e164, name, variables, rendered_body, classification, reason)
             VALUES(?,?,?,?,?,?,?,?,?)"
        );
        foreach ($classified as $r) {
            $ins->execute([$cid, $r['row_no'], $r['phone_raw'], $r['phone_e164'], $r['name'], (string)json_encode($r['variables']), $r['rendered_body'], $r['classification'], $r['reason']]);
        }
        $summary = r_bulk_summary($pdo, $cid);
        $summary['preview_segments'] = (int)array_sum(array_map(fn($r) => $r['classification'] === 'valid' ? $r['segments'] : 0, $classified));
        r_ok($app, ['campaign_id' => $cid, 'summary' => $summary, 'rows' => array_slice($classified, 0, 500), 'has_media' => $mediaId !== null], 201);
        return true;
    }
    if ($path === 'api/bulk' && $method === 'GET') {
        $s = $pdo->prepare("SELECT bc.*, sn.number_e164 FROM bulk_campaigns bc JOIN sms_numbers sn ON sn.id=bc.sms_number_id WHERE bc.app_user_id=? ORDER BY bc.created_at DESC LIMIT 50");
        $s->execute([$user['id']]);
        $out = [];
        foreach ($s->fetchAll() as $c) {
            $out[] = ['id' => (int)$c['id'], 'title' => $c['title'], 'status' => $c['status'], 'from_number' => $c['number_e164'],
                'total_rows' => (int)$c['total_rows'], 'summary' => r_bulk_summary($pdo, (int)$c['id']), 'created_at' => $c['created_at']];
        }
        r_ok($app, $out);
        return true;
    }
    if (preg_match('#^api/bulk/(\d+)(/(confirm|pause|cancel|resume|report))?$#', $path, $m)) {
        $cid = (int)$m[1]; $action = $m[3] ?? '';
        $s = $pdo->prepare("SELECT * FROM bulk_campaigns WHERE id=? AND app_user_id=?");
        $s->execute([$cid, $user['id']]);
        $camp = $s->fetch();
        if (!$camp) { r_err($app, 'That campaign could not be found.', 404, 'not_found'); return true; }
        if ($method === 'GET' && $action === '') {
            $rows = $pdo->prepare("SELECT * FROM bulk_rows WHERE campaign_id=? ORDER BY row_no LIMIT 1000");
            $rows->execute([$cid]);
            r_ok($app, [
                'campaign' => ['id' => $cid, 'title' => $camp['title'], 'status' => $camp['status'], 'template_body' => $camp['template_body']],
                'summary' => r_bulk_summary($pdo, $cid),
                'rows' => array_map(fn($r) => [
                    'row_no' => (int)$r['row_no'], 'phone' => $r['phone_e164'] !== '' ? $r['phone_e164'] : $r['phone_raw'],
                    'name' => $r['name'], 'classification' => $r['classification'], 'status' => $r['status'],
                    'reason' => $r['reason'], 'rendered_body' => $r['rendered_body'],
                ], $rows->fetchAll()),
            ]);
            return true;
        }
        if ($method === 'GET' && $action === 'report') {
            $format = ($_GET['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx';
            $rows = $pdo->prepare("SELECT * FROM bulk_rows WHERE campaign_id=? ORDER BY row_no");
            $rows->execute([$cid]);
            $headers = ['number', 'name', 'status', 'classification', 'reason', 'message'];
            $outRows = [];
            foreach ($rows->fetchAll() as $r) {
                $outRows[] = array_map(fn($v) => Util::neutralizeCell($v), [
                    $r['phone_e164'] !== '' ? $r['phone_e164'] : $r['phone_raw'], $r['name'], $r['status'], $r['classification'], $r['reason'], $r['rendered_body'],
                ]);
            }
            if ($format === 'xlsx') {
                $tmp = tempnam(sys_get_temp_dir(), 'report') . '.xlsx';
                Xlsx::write($tmp, array_merge([$headers], $outRows), 'Report');
                r_download($app, $tmp, 'bulk-report-' . $cid . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                @unlink($tmp);
            } else {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="bulk-report-' . $cid . '.csv"');
                echo r_csv_bytes($headers, $outRows);
            }
            return true;
        }
        if ($method === 'POST' && $action === 'confirm') {
            $b = $app->bodyJson();
            if (empty($b['consent_confirmed'])) { r_err($app, 'Please confirm that every recipient has agreed to receive these messages.'); return true; }
            if ($camp['status'] !== 'ready') { r_err($app, 'This campaign has already been started.'); return true; }
            $pdo->prepare("UPDATE bulk_campaigns SET status='running', consent_confirmed=1, updated_at=datetime('now') WHERE id=?")->execute([$cid]);
            $worker->enqueue('bulk_dispatch', ['campaign_id' => $cid], 1);
            r_ok($app, ['ok' => true, 'message' => 'Campaign started. You can pause or cancel it at any time.']);
            return true;
        }
        if ($method === 'POST' && $action === 'pause') {
            $pdo->prepare("UPDATE bulk_campaigns SET status='paused', updated_at=datetime('now') WHERE id=? AND status='running'")->execute([$cid]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && $action === 'resume') {
            $pdo->prepare("UPDATE bulk_campaigns SET status='running', updated_at=datetime('now') WHERE id=? AND status='paused'")->execute([$cid]);
            $worker->enqueue('bulk_dispatch', ['campaign_id' => $cid], 1);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'POST' && $action === 'cancel') {
            $pdo->prepare("UPDATE bulk_campaigns SET status='cancelled', updated_at=datetime('now') WHERE id=? AND status IN ('ready','running','paused')")->execute([$cid]);
            $pdo->prepare("UPDATE bulk_rows SET status='skipped', reason='Campaign cancelled.' WHERE campaign_id=? AND status='pending'")->execute([$cid]);
            r_ok($app, ['ok' => true]); return true;
        }
    }

    // ---- Auto-replies ----
    if ($path === 'api/auto-replies' && $method === 'GET') {
        $vis = $app->visibleNumberIds($user);
        $sql = "SELECT ar.*, sn.number_e164 FROM auto_reply_rules ar JOIN sms_numbers sn ON sn.id=ar.sms_number_id WHERE 1=1";
        $params = [];
        if ($vis !== null) { $sql .= " AND ar.sms_number_id IN (" . implode(',', array_fill(0, count($vis), '?')) . ")"; $params = $vis; }
        if (!empty($_GET['number_id'])) { $sql .= " AND ar.sms_number_id=?"; $params[] = (int)$_GET['number_id']; }
        $sql .= " ORDER BY ar.priority ASC, ar.created_at ASC";
        $s = $pdo->prepare($sql); $s->execute($params);
        r_ok($app, array_map(function ($r) {
            return [
                'id' => (int)$r['id'], 'sms_number_id' => (int)$r['sms_number_id'], 'number' => $r['number_e164'],
                'name' => $r['name'], 'message' => $r['message'], 'enabled' => (bool)$r['enabled'],
                'priority' => (int)$r['priority'], 'start_date' => $r['start_date'], 'end_date' => $r['end_date'],
                'time_start' => $r['time_start'], 'time_end' => $r['time_end'],
                'days_of_week' => json_decode((string)$r['days_of_week'], true) ?: [],
                'timezone' => $r['timezone'],
            ];
        }, $s->fetchAll()));
        return true;
    }
    if ($path === 'api/auto-replies' && $method === 'POST') {
        if (!$feature('auto_replies')) { r_err($app, 'Auto-replies are turned off.'); return true; }
        $b = $app->bodyJson();
        $numId = (int)($b['sms_number_id'] ?? 0);
        if (!$numId || !$app->canUseNumber($user, $numId)) { r_err($app, 'Please choose a number you can manage.'); return true; }
        $v = r_validate_rule($app, $b);
        if ($v !== true) { r_err($app, $v); return true; }
        $pdo->prepare(
            "INSERT INTO auto_reply_rules(sms_number_id, name, message, enabled, priority, start_date, end_date, time_start, time_end, days_of_week, timezone, created_by)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $numId, trim((string)$b['name']), (string)$b['message'], !empty($b['enabled']) ? 1 : 0,
            (int)($b['priority'] ?? 100), $b['start_date'] ?: null, $b['end_date'] ?: null,
            $b['time_start'] ?: null, $b['time_end'] ?: null,
            (string)json_encode(array_map('intval', (array)($b['days_of_week'] ?? []))),
            (string)($b['timezone'] ?? $user['timezone'] ?? 'Asia/Manila'), $user['id'],
        ]);
        r_ok($app, ['id' => (int)$pdo->lastInsertId()], 201);
        return true;
    }
    if ($path === 'api/auto-replies/test' && $method === 'POST') {
        $b = $app->bodyJson();
        $numId = (int)($b['sms_number_id'] ?? 0);
        if (!$numId || !$app->canAccessNumber($user, $numId)) { r_err($app, 'Please choose a number you can manage.'); return true; }
        $tzName = (string)($b['timezone'] ?? 'Asia/Manila');
        try {
            $tz = new DateTimeZone($tzName);
            $dt = new DateTimeImmutable((string)($b['datetime_local'] ?? ''), $tz);
        } catch (Throwable) { r_err($app, 'Please choose a valid date, time and timezone.'); return true; }
        $phone = Util::toE164((string)($b['phone'] ?? ''), $defCountry, $cc) ?? '+10000000000';
        $eval = AutoReplyEvaluator::evaluate($app, $numId, $phone, $dt->setTimezone(new DateTimeZone('UTC')));
        r_ok($app, [
            'would_fire' => !empty($eval['rule']),
            'rule' => $eval['rule'] ? ['id' => (int)$eval['rule']['id'], 'name' => $eval['rule']['name'], 'message' => $eval['rule']['message']] : null,
            'reason' => $eval['reason'],
            'evaluated_utc' => $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'evaluated_local' => $dt->format('Y-m-d H:i:s') . ' (' . $tzName . ')',
        ]);
        return true;
    }
    if (preg_match('#^api/auto-replies/(\d+)$#', $path, $m)) {
        $rid = (int)$m[1];
        $s = $pdo->prepare("SELECT * FROM auto_reply_rules WHERE id=?"); $s->execute([$rid]);
        $rule = $s->fetch();
        if (!$rule || !$app->canAccessNumber($user, (int)$rule['sms_number_id'])) { r_err($app, 'That rule could not be found.', 404, 'not_found'); return true; }
        if ($method === 'PUT') {
            $b = $app->bodyJson();
            $v = r_validate_rule($app, $b);
            if ($v !== true) { r_err($app, $v); return true; }
            $pdo->prepare(
                "UPDATE auto_reply_rules SET name=?, message=?, enabled=?, priority=?, start_date=?, end_date=?, time_start=?, time_end=?, days_of_week=?, timezone=?, updated_at=datetime('now') WHERE id=?"
            )->execute([
                trim((string)($b['name'] ?? $rule['name'])), (string)($b['message'] ?? $rule['message']),
                array_key_exists('enabled', $b) ? (!empty($b['enabled']) ? 1 : 0) : (int)$rule['enabled'],
                (int)($b['priority'] ?? $rule['priority']), ($b['start_date'] ?? $rule['start_date']) ?: null,
                ($b['end_date'] ?? $rule['end_date']) ?: null, ($b['time_start'] ?? $rule['time_start']) ?: null,
                ($b['time_end'] ?? $rule['time_end']) ?: null,
                (string)json_encode(array_map('intval', (array)($b['days_of_week'] ?? json_decode((string)$rule['days_of_week'], true) ?? []))),
                (string)($b['timezone'] ?? $rule['timezone']), $rid,
            ]);
            r_ok($app, ['ok' => true]); return true;
        }
        if ($method === 'DELETE') {
            $pdo->prepare("DELETE FROM auto_reply_rules WHERE id=?")->execute([$rid]);
            r_ok($app, ['ok' => true]); return true;
        }
    }

    // ---- Notifications ----
    if ($path === 'api/notifications' && $method === 'GET') {
        $s = $pdo->prepare("SELECT * FROM notifications WHERE app_user_id=? ORDER BY id DESC LIMIT 100");
        $s->execute([$user['id']]);
        r_ok($app, array_map(fn($n) => [
            'id' => (int)$n['id'], 'type' => $n['type'], 'title' => $n['title'], 'body' => $n['body'],
            'conversation_id' => $n['conversation_id'] ? (int)$n['conversation_id'] : null,
            'is_read' => (bool)$n['is_read'], 'created_at' => $n['created_at'],
        ], $s->fetchAll()));
        return true;
    }
    if ($path === 'api/notifications/read-all' && $method === 'POST') {
        $pdo->prepare("UPDATE notifications SET is_read=1 WHERE app_user_id=?")->execute([$user['id']]);
        r_ok($app, ['ok' => true]); return true;
    }
    if (preg_match('#^api/notifications/(\d+)/read$#', $path, $m) && $method === 'POST') {
        $pdo->prepare("UPDATE notifications SET is_read=1 WHERE id=? AND app_user_id=?")->execute([$m[1], $user['id']]);
        r_ok($app, ['ok' => true]); return true;
    }

    // ---- Manual sync triggers ----
    if ($path === 'api/sync/threads' && $method === 'POST') {
        if ($app->isAdmin($user)) {
            $rows = $pdo->query("SELECT DISTINCT ns_user_id FROM sms_numbers WHERE ns_user_id IS NOT NULL")->fetchAll();
        } else {
            $s = $pdo->prepare("SELECT DISTINCT sn.ns_user_id FROM sms_numbers sn JOIN user_sms_numbers usn ON usn.sms_number_id=sn.id WHERE usn.app_user_id=? AND sn.ns_user_id IS NOT NULL");
            $s->execute([$user['id']]);
            $rows = $s->fetchAll();
        }
        $queued = 0;
        foreach ($rows as $r) { $worker->enqueue('sync_ns_user', ['ns_user_id' => (int)$r['ns_user_id'], 'fetch_messages' => true], 2); $queued++; }
        r_ok($app, ['ok' => true, 'queued' => $queued, 'message' => 'Sync started. New messages will appear shortly.']);
        return true;
    }
    if (preg_match('#^api/conversations/(\d+)/sync$#', $path, $m) && $method === 'POST') {
        $convId = (int)$m[1];
        if (!$app->canAccessConversation($user, $convId)) { r_err($app, 'That conversation isn’t available.', 403); return true; }
        $links = $pdo->prepare("SELECT id FROM conversation_ns_sessions WHERE conversation_id=?");
        $links->execute([$convId]);
        foreach ($links->fetchAll() as $l) $worker->enqueue('sync_session', ['link_id' => (int)$l['id']], 2);
        r_ok($app, ['ok' => true]);
        return true;
    }

    // ---- Dashboards ----
    if ($path === 'api/dashboard' && $method === 'GET') {
        $from = (string)($_GET['from'] ?? gmdate('Y-m-d', time() - 29 * 86400));
        $to = (string)($_GET['to'] ?? gmdate('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = gmdate('Y-m-d', time() - 29 * 86400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = gmdate('Y-m-d');
        $vis = $app->visibleNumberIds($user);
        $scope = $vis === null ? '1=1' : 'c.sms_number_id IN (' . ($vis ? implode(',', array_fill(0, count($vis), '?')) : 'NULL') . ')';
        $baseParams = $vis ?? [];
        $count = function (string $where, array $extra) use ($pdo, $scope, $baseParams, $from, $to) {
            $s = $pdo->prepare("SELECT COUNT(*) FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE $scope AND $where AND date(m.sent_at) BETWEEN ? AND ?");
            $s->execute([...$baseParams, ...$extra, $from, $to]);
            return (int)$s->fetchColumn();
        };
        $sent = $count("m.direction='out'", []);
        $received = $count("m.direction='in'", []);
        $failed = $count("m.direction='out' AND m.status_norm='failed'", []);
        $delivered = $count("m.direction='out' AND m.status_norm='delivered'", []);
        // Unread now (not range-bound)
        $s = $pdo->prepare("SELECT COUNT(*) FROM messages m JOIN conversations c ON c.id=m.conversation_id
            LEFT JOIN conversation_user_state st ON st.conversation_id=c.id AND st.app_user_id=?
            WHERE $scope AND m.direction='in' AND (st.last_read_message_id IS NULL OR m.id > st.last_read_message_id)");
        $s->execute([$user['id'], ...$baseParams]);
        $unread = (int)$s->fetchColumn();
        // Timeseries per day
        $s = $pdo->prepare("SELECT date(m.sent_at) d, SUM(m.direction='in') recv, SUM(m.direction='out') sent, SUM(m.direction='out' AND m.status_norm='failed') failed
            FROM messages m JOIN conversations c ON c.id=m.conversation_id
            WHERE $scope AND date(m.sent_at) BETWEEN ? AND ?
            GROUP BY d ORDER BY d");
        $s->execute([...$baseParams, $from, $to]);
        $byDay = [];
        foreach ($s->fetchAll() as $r) $byDay[$r['d']] = ['date' => $r['d'], 'received' => (int)$r['recv'], 'sent' => (int)$r['sent'], 'failed' => (int)$r['failed']];
        $series = [];
        $cur = new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone('UTC'));
        $end = new DateTimeImmutable($to . ' 00:00:00', new DateTimeZone('UTC'));
        $guard = 0;
        while ($cur <= $end && $guard++ < 400) {
            $key = $cur->format('Y-m-d');
            $series[] = $byDay[$key] ?? ['date' => $key, 'received' => 0, 'sent' => 0, 'failed' => 0];
            $cur = $cur->modify('+1 day');
        }
        // Top contacts by volume in range
        $s = $pdo->prepare("SELECT c.remote_number, COUNT(*) cnt FROM messages m JOIN conversations c ON c.id=m.conversation_id
            WHERE $scope AND date(m.sent_at) BETWEEN ? AND ? GROUP BY c.remote_number ORDER BY cnt DESC LIMIT 10");
        $s->execute([...$baseParams, $from, $to]);
        $top = array_map(fn($r) => [
            'number' => $r['remote_number'],
            'name' => $store->contactName((string)$r['remote_number'], 0, (int)$user['id']) ?: Util::prettyPhone((string)$r['remote_number']),
            'messages' => (int)$r['cnt'],
        ], $s->fetchAll());
        r_ok($app, [
            'from' => $from, 'to' => $to,
            'totals' => ['sent' => $sent, 'received' => $received, 'failed' => $failed, 'delivered' => $delivered, 'unread' => $unread],
            'series' => $series, 'top_contacts' => $top,
        ]);
        return true;
    }

    // ---- SSE live stream ----
    if ($path === 'api/events' && $method === 'GET') {
        // Permission-checked: only events for assigned numbers (admin: all).
        $vis = $app->visibleNumberIds($user);
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        @ini_set('zlib.output_compression', '0');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
        while (ob_get_level()) ob_end_flush();
        $lastId = (int)($_GET['since'] ?? 0);
        $deadline = time() + 50;
        echo ": connected\n\n";
        @flush();
        while (time() < $deadline && !connection_aborted()) {
            $sql = "SELECT * FROM activity_events WHERE id>?";
            $params = [$lastId];
            if ($vis !== null) {
                $sql .= " AND (sms_number_id IS NULL OR sms_number_id IN (" . implode(',', array_fill(0, count($vis), '?')) . "))";
                $params = array_merge($params, $vis);
            }
            $sql .= " ORDER BY id ASC LIMIT 50";
            $s = $pdo->prepare($sql); $s->execute($params);
            $rows = $s->fetchAll();
            foreach ($rows as $row) {
                $lastId = (int)$row['id'];
                $payload = json_decode((string)$row['payload'], true) ?: [];
                $data = json_encode([
                    'id' => $lastId, 'type' => $row['event_type'],
                    'sms_number_id' => $row['sms_number_id'] ? (int)$row['sms_number_id'] : null,
                    'conversation_id' => $row['conversation_id'] ? (int)$row['conversation_id'] : null,
                    'payload' => $payload, 'created_at' => $row['created_at'],
                ]);
                echo "event: activity\ndata: {$data}\n\n";
            }
            if ($rows) @flush();
            // Notification badge refresh ping every loop when new rows seen.
            if (!$rows) { echo ": heartbeat\n\n"; @flush(); usleep(400000); }
            else usleep(150000);
        }
        return true;
    }

    return false;
}

function r_bulk_summary(PDO $pdo, int $campaignId): array
{
    $s = $pdo->prepare("SELECT classification, status, COUNT(*) c FROM bulk_rows WHERE campaign_id=? GROUP BY classification, status");
    $s->execute([$campaignId]);
    $out = ['total' => 0, 'valid' => 0, 'invalid' => 0, 'duplicate' => 0, 'blocked' => 0, 'opted_out' => 0,
            'pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'segments' => 0];
    foreach ($s->fetchAll() as $r) {
        $out['total'] += (int)$r['c'];
        if (isset($out[$r['classification']])) $out[$r['classification']] += (int)$r['c'];
        if (isset($out[$r['status']])) $out[$r['status']] += (int)$r['c'];
    }
    $seg = $pdo->prepare("SELECT COALESCE(SUM(m.segments),0) FROM bulk_rows br JOIN messages m ON m.id=br.message_id WHERE br.campaign_id=?");
    $seg->execute([$campaignId]);
    $out['segments'] = (int)$seg->fetchColumn();
    return $out;
}

function r_validate_rule(App $app, array $b): bool|string
{
    if (trim((string)($b['name'] ?? '')) === '') return 'Please give the rule a name.';
    if (trim((string)($b['message'] ?? '')) === '') return 'Please write the auto-reply message.';
    if (strlen((string)$b['message']) > 1600) return 'That auto-reply message is too long.';
    foreach (['start_date', 'end_date'] as $f) {
        if (!empty($b[$f]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$b[$f])) return 'Dates should look like 2026-01-31.';
    }
    if (!empty($b['start_date']) && !empty($b['end_date']) && (string)$b['start_date'] > (string)$b['end_date']) {
        return 'The start date must be on or before the end date.';
    }
    foreach (['time_start', 'time_end'] as $f) {
        if (!empty($b[$f]) && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$b[$f])) return 'Times should look like 09:00 (24-hour).';
    }
    if (!empty($b['timezone'])) {
        try { new DateTimeZone((string)$b['timezone']); } catch (Throwable) { return 'That timezone isn’t recognised.'; }
    }
    foreach ((array)($b['days_of_week'] ?? []) as $d) {
        if (!in_array((int)$d, [0, 1, 2, 3, 4, 5, 6], true)) return 'Days should be from Sunday (0) to Saturday (6).';
    }
    return true;
}
