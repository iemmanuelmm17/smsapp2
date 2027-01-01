<?php
declare(strict_types=1);

require_once __DIR__ . '/Mailer.php';

/**
 * Database-backed job worker. Jobs are claimed atomically (status +
 * claim_token) so two workers — or the inline fallback hit during a web
 * request — can never send the same scheduled/bulk message twice.
 * Sends inside jobs are attempted once (never blindly retried).
 */
final class Worker
{
    public function __construct(
        private App $app,
        private NsClient $ns,
        private MessagingService $store,
        private SyncService $sync,
        private SendService $sender,
        private ProcessingService $processing,
    ) {}
    private function pdo(): PDO { return $this->app->pdo; }

    public function enqueue(string $type, array $payload, int $maxAttempts = 3, ?string $runAfterUtc = null): int
    {
        if ($runAfterUtc) {
            $this->pdo()->prepare("INSERT INTO jobs(type, payload, max_attempts, run_after) VALUES(?,?,?,?)")
                ->execute([$type, (string)json_encode($payload), $maxAttempts, $runAfterUtc]);
        } else {
            $this->pdo()->prepare("INSERT INTO jobs(type, payload, max_attempts) VALUES(?,?,?)")
                ->execute([$type, (string)json_encode($payload), $maxAttempts]);
        }
        return (int)$this->pdo()->lastInsertId();
    }

    /**
     * Process up to $maxJobs due jobs (plus due scheduled dispatch).
     * Safe to call inline from web requests with a small budget.
     */
    public function tick(int $maxJobs = 10, float $budgetSeconds = 10): int
    {
        $deadline = microtime(true) + $budgetSeconds;
        $this->dispatchDueScheduled();
        $done = 0;
        while ($done < $maxJobs && microtime(true) < $deadline) {
            $token = Util::uuid();
            $job = $this->claimNextJob($token);
            if (!$job) break;
            try {
                $this->handle($job, $token);
                $this->pdo()->prepare(
                    "UPDATE jobs SET status='done', completed_at=datetime('now'), updated_at=datetime('now'), last_error='' WHERE id=? AND claim_token=?"
                )->execute([$job['id'], $token]);
            } catch (Throwable $e) {
                $attempts = (int)$job['attempts'] + 1;
                $max = (int)$job['max_attempts'];
                $status = $attempts >= $max ? 'failed' : 'queued';
                $delayMins = $attempts * 2;
                $this->pdo()->prepare(
                    "UPDATE jobs SET status=?, attempts=?, claim_token=NULL,
                     run_after=datetime('now', ?), last_error=? WHERE id=? AND claim_token=?"
                )->execute([
                    $status, $attempts, '+' . $delayMins . ' minutes',
                    Util::redactText($e->getMessage()), $job['id'], $token,
                ]);
                $this->app->logger->log('error', null, 'job_' . $job['type'], 'A background job failed.', $e, ['job_id' => $job['id']]);
            }
            $done++;
        }
        return $done;
    }

    private function claimNextJob(string $token): ?array
    {
        // BEGIN IMMEDIATE serialises claims in SQLite.
        $this->pdo()->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->pdo()->query(
                "SELECT * FROM jobs WHERE status='queued' AND run_after <= datetime('now') ORDER BY id ASC LIMIT 1"
            )->fetch();
            if (!$row) { $this->pdo()->exec('COMMIT'); return null; }
            $upd = $this->pdo()->prepare(
                "UPDATE jobs SET status='processing', claim_token=?, updated_at=datetime('now') WHERE id=? AND status='queued'"
            );
            $upd->execute([$token, $row['id']]);
            if ($upd->rowCount() !== 1) { $this->pdo()->exec('COMMIT'); return null; }
            $this->pdo()->exec('COMMIT');
            $row['claim_token'] = $token;
            return $row;
        } catch (Throwable $e) {
            try { $this->pdo()->exec('ROLLBACK'); } catch (Throwable) {}
            throw $e;
        }
    }

    /** Claim due scheduled messages exactly once and enqueue their sends. */
    public function dispatchDueScheduled(): int
    {
        $due = $this->pdo()->query(
            "SELECT id FROM scheduled_messages WHERE status='pending' AND run_at_utc <= datetime('now') ORDER BY run_at_utc ASC LIMIT 50"
        )->fetchAll();
        $claimed = 0;
        foreach ($due as $row) {
            $token = Util::uuid();
            $upd = $this->pdo()->prepare(
                "UPDATE scheduled_messages SET status='processing', claim_token=?, attempts=attempts+1, updated_at=datetime('now')
                 WHERE id=? AND status='pending'"
            );
            $upd->execute([$token, $row['id']]);
            if ($upd->rowCount() === 1) {
                $claimed++;
                $this->enqueue('send_scheduled', ['scheduled_id' => (int)$row['id'], 'claim_token' => $token], 1);
            }
        }
        return $claimed;
    }

    /** Public test hook: attempt to claim a scheduled message (once-only semantics). */
    public function claimScheduledForTest(int $id): bool
    {
        $token = Util::uuid();
        $upd = $this->pdo()->prepare(
            "UPDATE scheduled_messages SET status='processing', claim_token=?, attempts=attempts+1, updated_at=datetime('now')
             WHERE id=? AND status='pending'"
        );
        $upd->execute([$token, $id]);
        return $upd->rowCount() === 1;
    }

    private function handle(array $job, string $token): void
    {
        $payload = json_decode((string)$job['payload'], true) ?: [];
        switch ($job['type']) {
            case 'webhook_process':
                $this->processing->processWebhookEvent((int)$payload['event_id']);
                break;
            case 'sync_ns_user':
                $this->sync->syncNsUser((int)$payload['ns_user_id'], (bool)($payload['fetch_messages'] ?? true));
                break;
            case 'sync_session':
                $this->sync->syncSessionByLink((int)$payload['link_id']);
                break;
            case 'sync_reference':
                $this->sync->syncReferenceData();
                break;
            case 'reconcile':
                $this->sync->reconcileAll();
                break;
            case 'contacts_pull':
                if (!empty($this->app->config['features']['contacts_sync'])) $this->sync->pullContacts();
                break;
            case 'contact_push':
                $this->sync->pushContact((int)$payload['contact_id']);
                break;
            case 'send_scheduled':
                $this->handleScheduled($payload, $token);
                break;
            case 'send_job': // auto-reply sends (attempted once)
                $this->handleSendJob($payload);
                break;
            case 'bulk_dispatch':
                $this->dispatchBulk((int)$payload['campaign_id']);
                break;
            case 'bulk_send_row':
                $this->handleBulkRow($payload, $token);
                break;
            case 'email_send':
                $this->handleEmail($payload);
                break;
            case 'subscription_check':
                $this->sync->checkAndRenewSubscriptions();
                break;
            case 'retention_cleanup':
                $this->cleanupRetention();
                break;
            default:
                throw new RuntimeException('Unknown job type: ' . $job['type']);
        }
    }

    private function handleScheduled(array $payload, string $token): void
    {
        $id = (int)$payload['scheduled_id'];
        $s = $this->pdo()->prepare("SELECT * FROM scheduled_messages WHERE id=?");
        $s->execute([$id]);
        $sch = $s->fetch();
        if (!$sch) return;
        // Exactly-once: only the claim holder may send.
        if ($sch['status'] !== 'processing' || $sch['claim_token'] !== ($payload['claim_token'] ?? '')) return;
        $user = $this->pdo()->query("SELECT * FROM users WHERE id=" . (int)$sch['app_user_id'])->fetch();
        $number = $this->pdo()->query("SELECT * FROM sms_numbers WHERE id=" . (int)$sch['sms_number_id'])->fetch();
        if (!$user || !$number) { $this->finishScheduled($sch, false, 'The sender or number could not be found.'); return; }
        $nsUser = $this->sender->resolveNsUserForNumber($number);
        if (!$nsUser) { $this->finishScheduled($sch, false, 'This number isn’t fully set up yet.'); return; }
        $convId = (int)$sch['conversation_id'];
        if (!$convId) $convId = $this->store->findOrCreateConversation((int)$number['id'], (string)$sch['to_number']);
        $resultIds = [];
        if ($sch['media_id']) {
            $media = $this->pdo()->query("SELECT * FROM media WHERE id=" . (int)$sch['media_id'])->fetch();
            $r = $media ? $this->sender->sendMms($user, $number, $nsUser, $convId, (string)$sch['to_number'], (string)$sch['body'], $media, null, true) : ['ok' => false, 'error' => 'Photo unavailable.'];
            if (!empty($r['message_id'])) $resultIds[] = (int)$r['message_id'];
            if (empty($r['ok'])) { $this->finishScheduled($sch, false, $r['error'] ?? 'Send failed.', $resultIds); return; }
            if (trim((string)$sch['body']) !== '' && ($sch['send_type'] ?? '') === 'media_now') {
                $r2 = $this->sender->sendSms($user, $number, $nsUser, $convId, (string)$sch['to_number'], (string)$sch['body'], null, true);
                if (!empty($r2['message_id'])) $resultIds[] = (int)$r2['message_id'];
            }
        } else {
            $r = $this->sender->sendSms($user, $number, $nsUser, $convId, (string)$sch['to_number'], (string)$sch['body'], null, true);
            if (!empty($r['message_id'])) $resultIds[] = (int)$r['message_id'];
            if (empty($r['ok'])) { $this->finishScheduled($sch, false, $r['error'] ?? 'Send failed.', $resultIds); return; }
        }
        if ($this->finishScheduled($sch, true, '', $resultIds)) {
            $this->spawnNextScheduledOccurrence($sch);
        }
        $this->store->notifyNumber((int)$number['id'], $convId, 'scheduled_sent', 'Scheduled message sent', Util::preview((string)$sch['body'], 80) ?: 'Photo message');
    }

    private function finishScheduled(array $sch, bool $ok, string $error, array $resultIds = []): bool
    {
        $upd = $this->pdo()->prepare(
            "UPDATE scheduled_messages SET status=?, last_error=?, result_message_ids=?, claim_token=NULL, updated_at=datetime('now')
             WHERE id=? AND status='processing'"
        );
        $upd->execute([
            $ok ? 'sent' : 'failed', Util::redactText($error), (string)json_encode($resultIds), $sch['id'],
        ]);
        return $upd->rowCount() === 1;
    }

    /**
     * Next occurrence (UTC 'Y-m-d H:i:s') for a recurring scheduled row, or null.
     * Wall-clock arithmetic in the row's timezone keeps the local send time
     * stable across DST changes.
     */
    public static function nextOccurrenceUtc(array $sch): ?string
    {
        $rec = (string)($sch['recurrence'] ?? 'none');
        if (!in_array($rec, ['daily', 'weekdays', 'monthly'], true)) return null;
        try {
            $tz = new DateTimeZone((string)($sch['timezone'] ?? 'Asia/Manila'));
            $local = (new DateTimeImmutable((string)$sch['run_at_utc'], new DateTimeZone('UTC')))->setTimezone($tz);
        } catch (Throwable) { return null; }
        if ($rec === 'daily') {
            $next = $local->modify('+1 day');
        } elseif ($rec === 'weekdays') {
            $next = $local->modify('+1 day');
            while ((int)$next->format('N') >= 6) $next = $next->modify('+1 day');
        } else { // monthly, anchor day preserved (Jan 31 -> Feb 28 -> Mar 31)
            $anchor = (int)($sch['recurrence_anchor_day'] ?? 0);
            if ($anchor < 1 || $anchor > 31) $anchor = (int)$local->format('j');
            $first = $local->modify('first day of next month');
            $day = min($anchor, (int)$first->format('t'));
            $next = $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day)
                ->setTime((int)$local->format('H'), (int)$local->format('i'), (int)$local->format('s'));
        }
        return $next->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** After a successful recurring send, queue the next occurrence (exactly once: only the claim holder reaches here). */
    private function spawnNextScheduledOccurrence(array $sch): void
    {
        $nextUtc = self::nextOccurrenceUtc($sch);
        if ($nextUtc === null) return;
        $count = (int)($sch['recurrence_count'] ?? 0) + 1;
        if ($count > 366) return; // hard safety cap for open-ended repeats
        $until = trim((string)($sch['recurrence_until'] ?? ''));
        if ($until !== '') {
            try {
                $tz = new DateTimeZone((string)($sch['timezone'] ?? 'Asia/Manila'));
                $nextWallDate = (new DateTimeImmutable($nextUtc, new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
            } catch (Throwable) { return; }
            if ($nextWallDate > $until) return;
        }
        $qmarks = implode(',', array_fill(0, 13, '?'));
        $this->pdo()->prepare(
            "INSERT INTO scheduled_messages(app_user_id, conversation_id, sms_number_id, to_number, body, media_id, send_type, run_at_utc, timezone, recurrence, recurrence_until, recurrence_count, recurrence_anchor_day)
             VALUES({$qmarks})"
        )->execute([
            $sch['app_user_id'], $sch['conversation_id'], $sch['sms_number_id'], $sch['to_number'], $sch['body'],
            $sch['media_id'], $sch['send_type'], $nextUtc, $sch['timezone'],
            $sch['recurrence'], $sch['recurrence_until'] ?: null, $count, $sch['recurrence_anchor_day'] ?? 0,
        ]);
    }

    private function handleSendJob(array $payload): void
    {
        $userId = (int)($payload['app_user_id'] ?? 0);
        $user = $userId ? $this->pdo()->query("SELECT * FROM users WHERE id={$userId}")->fetch() : null;
        if (!$user) {
            // Fall back to any login assigned to the number (auto-reply sender identity).
            $stmt = $this->pdo()->prepare("SELECT u.* FROM users u JOIN user_sms_numbers usn ON usn.app_user_id=u.id WHERE usn.sms_number_id=? LIMIT 1");
            $stmt->execute([$payload['sms_number_id']]);
            $user = $stmt->fetch() ?: null;
        }
        $number = $this->pdo()->query("SELECT * FROM sms_numbers WHERE id=" . (int)$payload['sms_number_id'])->fetch();
        if (!$user || !$number) return;
        $nsUser = $this->sender->resolveNsUserForNumber($number);
        if (!$nsUser) return;
        $r = $this->sender->sendSms($user, $number, $nsUser, (int)$payload['conversation_id'], (string)$payload['to'], (string)$payload['body'], null, true);
        if (!empty($payload['log_id']) && !empty($r['message_id'])) {
            $this->pdo()->prepare("UPDATE auto_reply_log SET reply_message_id=? WHERE id=?")
                ->execute([$r['message_id'], $payload['log_id']]);
        }
        if (empty($r['ok'])) {
            $this->app->logger->log('error', $user['id'], 'auto_reply_send', 'An auto-reply could not be sent.', $r['error'] ?? '', ['rule_id' => $payload['rule_id'] ?? null]);
        }
    }

    private function dispatchBulk(int $campaignId): void
    {
        $camp = $this->pdo()->prepare("SELECT * FROM bulk_campaigns WHERE id=?");
        $camp->execute([$campaignId]);
        $c = $camp->fetch();
        if (!$c || $c['status'] !== 'running') return;
        // Rate limit: count sends in the last minute.
        $rate = (int)($this->app->config['bulk']['rate_per_minute'] ?? 120);
        $sentLastMin = (int)$this->pdo()->query(
            "SELECT COUNT(*) FROM bulk_rows br JOIN bulk_campaigns bc ON bc.id=br.campaign_id
             WHERE br.status='sent' AND br.updated_at > datetime('now','-1 minute')"
        )->fetchColumn();
        if ($sentLastMin >= $rate) {
            $this->enqueue('bulk_dispatch', ['campaign_id' => $campaignId], 1, gmdate('Y-m-d H:i:s', time() + 10));
            return;
        }
        $rows = $this->pdo()->prepare(
            "SELECT id FROM bulk_rows WHERE campaign_id=? AND status='pending' AND classification='valid' ORDER BY row_no ASC LIMIT 25"
        );
        $rows->execute([$campaignId]);
        $pending = $rows->fetchAll();
        if (!$pending) {
            $left = (int)$this->pdo()->query("SELECT COUNT(*) FROM bulk_rows WHERE campaign_id={$campaignId} AND status='pending'")->fetchColumn();
            if ($left === 0) {
                $this->pdo()->prepare(
                    "UPDATE bulk_campaigns SET status='done', updated_at=datetime('now') WHERE id=? AND status='running'"
                )->execute([$campaignId]);
            }
            return;
        }
        foreach ($pending as $p) {
            $token = Util::uuid();
            $upd = $this->pdo()->prepare(
                "UPDATE bulk_rows SET status='sending', claim_token=?, updated_at=datetime('now') WHERE id=? AND status='pending'"
            );
            $upd->execute([$token, $p['id']]);
            if ($upd->rowCount() === 1) {
                $this->enqueue('bulk_send_row', ['row_id' => (int)$p['id'], 'claim_token' => $token], 1);
            }
        }
        // Keep the pipeline fed.
        $this->enqueue('bulk_dispatch', ['campaign_id' => $campaignId], 1);
    }

    private function handleBulkRow(array $payload, string $jobToken): void
    {
        $rowId = (int)$payload['row_id'];
        $s = $this->pdo()->prepare(
            "SELECT br.*, bc.app_user_id, bc.sms_number_id, bc.media_id, bc.status AS campaign_status
             FROM bulk_rows br JOIN bulk_campaigns bc ON bc.id=br.campaign_id WHERE br.id=?"
        );
        $s->execute([$rowId]);
        $row = $s->fetch();
        if (!$row) return;
        if ($row['campaign_status'] === 'cancelled' || $row['campaign_status'] === 'paused') {
            $this->pdo()->prepare("UPDATE bulk_rows SET status='pending', claim_token=NULL WHERE id=? AND status='sending'")
                ->execute([$rowId]);
            return;
        }
        if ($row['status'] !== 'sending' || $row['claim_token'] !== ($payload['claim_token'] ?? '')) return; // once-only guard
        $user = $this->pdo()->query("SELECT * FROM users WHERE id=" . (int)$row['app_user_id'])->fetch();
        $number = $this->pdo()->query("SELECT * FROM sms_numbers WHERE id=" . (int)$row['sms_number_id'])->fetch();
        $nsUser = $number ? $this->sender->resolveNsUserForNumber($number) : null;
        $finish = function (string $status, string $reason = '', ?int $msgId = null) use ($rowId) {
            $this->pdo()->prepare("UPDATE bulk_rows SET status=?, reason=?, message_id=?, claim_token=NULL, updated_at=datetime('now') WHERE id=?")
                ->execute([$status, Util::redactText($reason), $msgId, $rowId]);
        };
        if (!$user || !$number || !$nsUser) { $finish('failed', 'This number isn’t fully set up yet.'); return; }
        if ($this->sender->isOptedOut((int)$number['id'], (string)$row['phone_e164'])) { $finish('skipped', 'Opted out (STOP).'); return; }
        if ($this->sender->isBlocked((int)$number['id'], (string)$row['phone_e164'])) { $finish('skipped', 'Blocked number.'); return; }
        $convId = $this->store->findOrCreateConversation((int)$number['id'], (string)$row['phone_e164']);
        if ($row['media_id']) {
            $media = $this->pdo()->query("SELECT * FROM media WHERE id=" . (int)$row['media_id'])->fetch();
            $r = $media ? $this->sender->sendMms($user, $number, $nsUser, $convId, (string)$row['phone_e164'], (string)$row['rendered_body'], $media, null, true) : ['ok' => false];
            // Media campaigns: text rides with the MMS (documented behaviour).
            $finish(!empty($r['ok']) ? 'sent' : 'failed', $r['error'] ?? '', $r['message_id'] ?? null);
            return;
        }
        $r = $this->sender->sendSms($user, $number, $nsUser, $convId, (string)$row['phone_e164'], (string)$row['rendered_body'], null, true);
        $finish(!empty($r['ok']) ? 'sent' : 'failed', $r['error'] ?? '', $r['message_id'] ?? null);
    }

    private function handleEmail(array $payload): void
    {
        $logId = (int)($payload['email_log_id'] ?? 0);
        $to = (string)$payload['to'];
        $attachments = [];
        $body = (string)$payload['body'];
        $mediaId = $payload['media_id'] ?? null;
        if ($mediaId) {
            $media = $this->pdo()->prepare("SELECT * FROM media WHERE id=?");
            $media->execute([$mediaId]);
            $m = $media->fetch();
            if ($m) {
                $path = $this->store->mediaPath($m);
                $maxAttach = (int)($this->app->config['email']['attach_max_bytes'] ?? 2097152);
                if ($path && (int)$m['size_bytes'] <= $maxAttach) {
                    $attachments[] = [
                        'name' => $m['original_name'] !== '' ? $m['original_name'] : ('photo-' . $m['id'] . '.' . (str_contains($m['mime'], 'png') ? 'png' : (str_contains($m['mime'], 'gif') ? 'gif' : 'jpg'))),
                        'mime' => $m['mime'],
                        'bytes' => (string)file_get_contents($path),
                    ];
                } elseif ($path) {
                    $token = bin2hex(random_bytes(24));
                    $expHours = (int)($this->app->config['email']['link_expiry_hours'] ?? 72);
                    $this->pdo()->prepare("INSERT INTO media_links(id, media_id, expires_at) VALUES(?,?,?)")
                        ->execute([$token, $m['id'], gmdate('Y-m-d H:i:s', time() + $expHours * 3600)]);
                    $body .= "\n\nThe photo is attached to the message in the app. Secure download link (expires in {$expHours} hours):\n"
                        . $this->app->baseUrl() . '/api/media/link/' . $token . "\n";
                }
            }
        }
        $mailer = new Mailer($this->app->config['email'], $this->app->config['_env'], dirname(__DIR__) . '/data');
        try {
            $res = $mailer->send($to, (string)$payload['subject'], $body, $attachments);
            $this->pdo()->prepare("UPDATE email_log SET status='sent', error=?, updated_at=datetime('now') WHERE id=?")
                ->execute([Util::redactText((string)($res['via'] ?? '') . (isset($res['file']) ? ' file ' . $res['file'] : '')), $logId]);
        } catch (Throwable $e) {
            $this->pdo()->prepare("UPDATE email_log SET status='failed', error=?, updated_at=datetime('now') WHERE id=?")
                ->execute([Util::redactText($e->getMessage()), $logId]);
            throw $e; // job retry/backoff applies
        }
    }

    public function cleanupRetention(): void
    {
        $r = $this->app->config['retention'];
        $del = function (string $sql) { try { $this->pdo()->exec($sql); } catch (Throwable) {} };
        $del("DELETE FROM error_logs WHERE created_at < datetime('now','-" . (int)$r['error_logs_days'] . " days')");
        $del("DELETE FROM webhook_events WHERE received_at < datetime('now','-" . (int)$r['webhook_events_days'] . " days') AND status='done'");
        $del("DELETE FROM jobs WHERE created_at < datetime('now','-" . (int)($r['jobs_days'] ?? 60) . " days') AND status IN ('done','failed')");
        $del("DELETE FROM password_resets WHERE (created_at < datetime('now','-" . (int)($r['password_resets_days'] ?? 7) . " days') OR used_at IS NOT NULL)");
        $del("DELETE FROM media_links WHERE expires_at < datetime('now')");
        $del("DELETE FROM login_attempts WHERE attempted_at < datetime('now','-30 days')");
    }
}
