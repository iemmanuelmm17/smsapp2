<?php
declare(strict_types=1);

/**
 * Webhook event processing + inbound automation.
 * Webhooks are acknowledged fast, stored raw, then processed here:
 * hints are extracted tolerantly (the exact message/messagesession payload
 * shape is adapter-isolated), then the authoritative session is re-fetched
 * through the documented GET endpoints and upserted idempotently.
 */
final class ProcessingService
{
    public function __construct(
        private App $app,
        private NsClient $ns,
        private MessagingService $store,
        private SyncService $sync,
        private SendService $sender,
    ) {}
    private function pdo(): PDO { return $this->app->pdo; }

    /** Extract whatever hints we can from a webhook item of unknown exact shape. */
    public static function extractHints(array $item): array
    {
        $get = function (array $keys) use ($item) {
            foreach ($keys as $k) {
                if (isset($item[$k]) && $item[$k] !== '' && $item[$k] !== null) return $item[$k];
            }
            return null;
        };
        return [
            'session_id' => $get(['messagesession-id', 'messagesession_id', 'messagesession', 'session-id', 'session_id']),
            'message_id' => $get(['id', 'message-id', 'message_id']),
            'domain' => $get(['domain', 'messagesession-domain']),
            'user' => $get(['user', 'from-user-id', 'terminating-user-id', 'messagesession-user']),
            'sms_number' => $get(['messagesession-sms-number', 'sms-number', 'from-number', 'sms_number']),
            'remote' => $get(['messagesession-remote', 'remote', 'dialed', 'terminating-number']),
            'text' => $get(['text', 'message', 'body']),
            'timestamp' => $get(['timestamp', 'messagesession-last-timestamp']),
            'status' => $get(['status', 'messagesession-last-status']),
            'type' => $get(['type', 'messagesession-last-type']),
            'media_type' => $get(['media-type', 'messagesession-last-media-type']),
            'media_size' => $get(['media-size', 'messagesession-last-media-size']),
        ];
    }

    public static function itemsFromPayload(mixed $payload): array
    {
        if (!is_array($payload)) return [];
        if (array_is_list($payload)) return array_values(array_filter($payload, 'is_array'));
        foreach (['events', 'data', 'items'] as $k) {
            if (isset($payload[$k]) && is_array($payload[$k])) return self::itemsFromPayload($payload[$k]);
        }
        return [$payload];
    }

    public function processWebhookEvent(int $eventId): array
    {
        $stmt = $this->pdo()->prepare("SELECT * FROM webhook_events WHERE id=?");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch();
        if (!$event) return ['ok' => false, 'reason' => 'missing'];
        if ($event['status'] === 'done') return ['ok' => true, 'reason' => 'already processed (idempotent)'];
        $payload = json_decode($event['payload'], true);
        $items = self::itemsFromPayload($payload);
        $processed = 0; $newInbound = [];
        foreach ($items as $item) {
            $hints = self::extractHints($item);
            $result = $this->processHint($hints, $item);
            $processed++;
            if (!empty($result['new_inbound_message_id'])) $newInbound[] = $result['new_inbound_message_id'];
        }
        // Automation for genuinely new inbound messages only (duplicates never re-trigger).
        foreach ($newInbound as $mid) $this->handleNewInbound((int)$mid);
        $this->pdo()->prepare("UPDATE webhook_events SET status='done', processed_at=datetime('now'), error='' WHERE id=?")
            ->execute([$eventId]);
        return ['ok' => true, 'items' => $processed, 'new_inbound' => count($newInbound)];
    }

    private function processHint(array $hints, array $item): array
    {
        // Resolve NS user from hints (domain + extension, or user@domain form).
        $domainName = $hints['domain'] ? (string)$hints['domain'] : null;
        $nsExt = null;
        $userHint = $hints['user'] ? (string)$hints['user'] : null;
        if ($userHint && str_contains($userHint, '@')) {
            [$ext, $dom] = explode('@', $userHint, 2);
            $nsExt = $ext;
            $domainName = $domainName ?: $dom;
        } elseif ($userHint) {
            $nsExt = $userHint;
        }
        $nsUser = null;
        if ($domainName && $nsExt) {
            $s = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id
                 WHERE nd.domain=? AND nu.ns_user=?"
            );
            $s->execute([$domainName, $nsExt]);
            $nsUser = $s->fetch() ?: null;
        }
        // Resolve by SMS number when user hint is missing/unknown.
        $smsDigits = Util::nsNumber((string)($hints['sms_number'] ?? ''));
        $numberRow = null;
        if ($smsDigits) $numberRow = $this->sync->findSmsNumberByDigits($smsDigits, $nsUser['domain_id'] ?? null);
        if (!$nsUser && $numberRow && !empty($numberRow['ns_user_id'])) {
            $s = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=?"
            );
            $s->execute([$numberRow['ns_user_id']]);
            $nsUser = $s->fetch() ?: null;
        }
        if (!$nsUser || !$numberRow) {
            // Unknown domain/user/number: keep the raw event, ask for a sync.
            // This is the documented guard — never guess tenancy from a webhook.
            return ['ok' => false, 'reason' => 'unknown tenancy'];
        }

        // Authoritative refetch for the session when we know its id.
        $sessionId = $hints['session_id'] ? (string)$hints['session_id'] : null;
        $remoteE164 = null;
        if ($hints['remote']) {
            $rd = Util::nsNumber(explode(',', (string)$hints['remote'])[0]);
            if ($rd) $remoteE164 = '+' . $rd;
        }
        if ($sessionId) {
            try {
                $messages = $this->ns->listMessagesAll($nsUser['domain_name'], $nsUser['ns_user'], $sessionId, 100, 5);
                if ($messages) {
                    // Remote of first message's session unknown: derive from hints/numbers.
                    if (!$remoteE164) $remoteE164 = $this->remoteFromHints($hints, $numberRow);
                    if ($remoteE164) {
                        $convId = $this->store->findOrCreateConversation((int)$numberRow['id'], $remoteE164);
                        $this->store->linkNsSession($convId, (int)$nsUser['domain_id'], (int)$nsUser['id'], $sessionId, true);
                        $newInboundId = null;
                        foreach ($messages as $m) {
                            if (!is_array($m)) continue;
                            $before = $this->messageIdByNsId(isset($m['id']) ? (string)$m['id'] : null);
                            $mid = $this->store->upsertNsMessage($convId, $m, (int)$numberRow['id'], $remoteE164, (int)$nsUser['id']);
                            if ($before === null) {
                                $d = $this->pdo()->query("SELECT direction FROM messages WHERE id={$mid}")->fetchColumn();
                                if ($d === 'in') $newInboundId = $mid;
                            }
                        }
                        return ['ok' => true, 'new_inbound_message_id' => $newInboundId];
                    }
                }
            } catch (Throwable $e) {
                $this->app->logger->log('error', null, 'webhook_refetch', 'Could not refetch a message session from NetSapiens.', $e, ['session_id' => $sessionId]);
                // Fall through to hint-based upsert.
            }
        }

        // Hint-based fallback (session refetch unavailable or unknown session).
        if (!$remoteE164) $remoteE164 = $this->remoteFromHints($hints, $numberRow);
        if (!$remoteE164) return ['ok' => false, 'reason' => 'no remote number'];
        $convId = $this->store->findOrCreateConversation((int)$numberRow['id'], $remoteE164);
        if ($sessionId) $this->store->linkNsSession($convId, (int)$nsUser['domain_id'], (int)$nsUser['id'], $sessionId, true);
        $nsMsg = [
            'id' => $hints['message_id'],
            'timestamp' => $hints['timestamp'],
            'type' => $hints['type'] ?: 'sms',
            'text' => $hints['text'] ?? '',
            'status' => $hints['status'] ?? '',
            'from-number' => $hints['sms_number'],
            'media-type' => $hints['media_type'] ?? '',
            'media-size' => $hints['media_size'] ?? 0,
        ];
        // Full item data may carry inline media fields — keep them.
        foreach (['data', 'media-data', 'base64'] as $k) if (!empty($item[$k])) $nsMsg[$k] = $item[$k];
        if ($hints['message_id'] && $this->messageIdByNsId((string)$hints['message_id'])) {
            $mid = $this->messageIdByNsId((string)$hints['message_id']);
            $this->store->upsertNsMessage($convId, $nsMsg, (int)$numberRow['id'], $remoteE164, (int)$nsUser['id']);
            return ['ok' => true];
        }
        $mid = $this->store->upsertNsMessage($convId, $nsMsg, (int)$numberRow['id'], $remoteE164, (int)$nsUser['id']);
        $dir = $this->pdo()->query("SELECT direction FROM messages WHERE id={$mid}")->fetchColumn();
        return ['ok' => true, 'new_inbound_message_id' => $dir === 'in' ? $mid : null];
    }

    private function remoteFromHints(array $hints, array $numberRow): ?string
    {
        // Direction orig/inbound: remote is the sender (from-number), outbound: terminating number.
        $from = Util::nsNumber((string)($hints['sms_number'] ?? ''));
        $own = Util::nsNumber((string)($numberRow['number_e164'] ?? ''));
        $candidates = [];
        if (!empty($hints['remote'])) $candidates[] = explode(',', (string)$hints['remote'])[0];
        if (!empty($hints['from_number'] ?? '')) $candidates[] = $hints['from_number'];
        foreach ($candidates as $c) {
            $d = Util::nsNumber((string)$c);
            if ($d && $d !== $own) return '+' . $d;
        }
        // Last resort: first candidate even if it equals own number is useless.
        return null;
    }

    private function messageIdByNsId(?string $nsId): ?int
    {
        if (!$nsId) return null;
        $s = $this->pdo()->prepare("SELECT id FROM messages WHERE ns_message_id=?");
        $s->execute([$nsId]);
        $v = $s->fetchColumn();
        return $v ? (int)$v : null;
    }

    /** Post-ingest side effects for a brand-new inbound message. */
    public function handleNewInbound(int $messageId): void
    {
        $s = $this->pdo()->prepare(
            "SELECT m.*, c.sms_number_id, c.remote_number FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=?"
        );
        $s->execute([$messageId]);
        $msg = $s->fetch();
        if (!$msg || $msg['direction'] !== 'in') return;
        $phone = (string)$msg['remote_number'];
        $smsNumberId = (int)$msg['sms_number_id'];
        $body = trim((string)$msg['body']);
        $upper = strtoupper($body);

        // STOP/START keyword handling (exact keyword, tolerant of punctuation).
        $keyword = preg_replace('/[^A-Z]/', '', $upper) ?? '';
        $stopWords = array_map('strtoupper', $this->app->config['auto_reply']['stop_keywords'] ?? []);
        $startWords = array_map('strtoupper', $this->app->config['auto_reply']['start_keywords'] ?? []);
        $isStop = in_array($keyword, $stopWords, true);
        $isStart = !$isStop && in_array($keyword, $startWords, true);
        if ($isStop) {
            $this->pdo()->prepare("INSERT OR IGNORE INTO opt_outs(sms_number_id, phone_e164, source) VALUES(?,?, 'keyword')")
                ->execute([$smsNumberId, $phone]);
        } elseif ($isStart) {
            $this->pdo()->prepare("DELETE FROM opt_outs WHERE sms_number_id=? AND phone_e164=?")
                ->execute([$smsNumberId, $phone]);
        }

        $blocked = $this->sender->isBlocked($smsNumberId, $phone);
        $contactName = $this->store->displayNameFor((int)$msg['conversation_id'], null);
        if (!$blocked) {
            $this->store->notifyNumber($smsNumberId, (int)$msg['conversation_id'], 'message',
                "New message from {$contactName}",
                Util::preview($body !== '' ? $body : '📷 Photo attachment', 120));
            // Email notifications honor per-user prefs (job retries handled there).
            if (!empty($this->app->config['features']['email_notifications'])) {
                $this->queueInboundEmail((int)$msg['id']);
            }
            // Auto-reply: never to opted-out/blocked/our own numbers or STOP keywords.
            if (!$isStop && !$this->sender->isOptedOut($smsNumberId, $phone) && !$this->sender->isOwnNumber($phone)
                && !empty($this->app->config['features']['auto_replies'])) {
                $this->processAutoReply($msg, Util::normalizeTimestamp((string)$msg['sent_at']) ?? Util::nowUtc());
            }
        } else {
            // Blocked sender: thread stays out of the normal inbox; still auditable.
            $this->store->activity('blocked_inbound', $smsNumberId, (int)$msg['conversation_id'], ['message_id' => (int)$msg['id']]);
        }
    }

    private function queueInboundEmail(int $messageId): void
    {
        $s = $this->pdo()->prepare(
            "SELECT m.*, c.sms_number_id, c.remote_number FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=?"
        );
        $s->execute([$messageId]);
        $msg = $s->fetch();
        if (!$msg) return;
        $recipients = $this->pdo()->prepare(
            "SELECT u.email, u.id FROM user_sms_numbers usn JOIN users u ON u.id=usn.app_user_id
             WHERE usn.sms_number_id=? AND u.is_active=1
             AND COALESCE((SELECT enabled FROM email_prefs ep WHERE ep.app_user_id=u.id AND ep.sms_number_id=usn.sms_number_id), 1)=1"
        );
        $recipients->execute([$msg['sms_number_id']]);
        foreach ($recipients->fetchAll() as $r) {
            $this->enqueueEmail((string)$r['email'], (int)$r['id'], $messageId);
        }
    }

    /** Insert an email_log row + queued job (retries via job max_attempts). */
    public function enqueueEmail(string $to, ?int $appUserId, int $messageId, ?string $overrideSubject = null, ?string $overrideBody = null): int
    {
        $s = $this->pdo()->prepare(
            "SELECT m.*, c.remote_number, sn.number_e164 FROM messages m
             JOIN conversations c ON c.id=m.conversation_id JOIN sms_numbers sn ON sn.id=c.sms_number_id WHERE m.id=?"
        );
        $s->execute([$messageId]);
        $msg = $s->fetch();
        $fromName = $msg ? Util::prettyPhone($msg['remote_number']) : 'Someone';
        $subject = $overrideSubject ?? ("New message from {$fromName}");
        $bodyText = $overrideBody;
        if ($bodyText === null) {
            $preview = $msg && $msg['body'] !== '' ? $msg['body'] : '📷 Photo attachment';
            $bodyText = "You received a message on {$this->app->config['app_name']}.\n\nFrom: {$fromName}\nNumber: {$this->app->baseUrl()}\n\n{$preview}\n\nOpen the app to reply.";
        }
        $this->pdo()->prepare("INSERT INTO email_log(to_address, subject, status) VALUES(?,?,'queued')")
            ->execute([$to, $subject]);
        $logId = (int)$this->pdo()->lastInsertId();
        $payload = [
            'kind' => 'new_message', 'to' => $to, 'subject' => $subject, 'body' => $bodyText,
            'message_id' => $messageId, 'media_id' => $msg['media_id'] ?? null, 'email_log_id' => $logId,
            'app_user_id' => $appUserId,
        ];
        $this->pdo()->prepare("INSERT INTO jobs(type, payload, max_attempts) VALUES('email_send', ?, ?)")
            ->execute([(string)json_encode($payload), (int)($this->app->config['email']['max_retries'] ?? 4)]);
        return $logId;
    }

    /**
     * Evaluate rules for an inbound message and queue at most one reply.
     * Highest priority matching rule wins; tie-break = earliest created, then id.
     */
    public function processAutoReply(array $msg, string $atUtc): ?array
    {
        $eval = AutoReplyEvaluator::evaluate($this->app, (int)$msg['sms_number_id'], (string)$msg['remote_number'], new DateTimeImmutable($atUtc, new DateTimeZone('UTC')));
        $this->pdo()->prepare(
            "INSERT INTO auto_reply_log(rule_id, conversation_id, phone_e164, evaluated_at, fired, reason)
             VALUES(?,?,?,?,?,?)"
        )->execute([
            $eval['rule']['id'] ?? null, $msg['conversation_id'], $msg['remote_number'],
            $atUtc, !empty($eval['rule']) ? 1 : 0, $eval['reason'],
        ]);
        $logId = (int)$this->pdo()->lastInsertId();
        if (empty($eval['rule'])) return $eval;
        // Queue the actual send (worker) so webhook processing stays fast.
        $payload = [
            'kind' => 'auto_reply', 'rule_id' => $eval['rule']['id'], 'conversation_id' => (int)$msg['conversation_id'],
            'sms_number_id' => (int)$msg['sms_number_id'], 'to' => (string)$msg['remote_number'],
            'body' => (string)$eval['rule']['message'], 'log_id' => $logId,
            'app_user_id' => $eval['rule']['created_by'] ?? null,
        ];
        $this->pdo()->prepare("INSERT INTO jobs(type, payload, max_attempts) VALUES('send_job', ?, 1)")
            ->execute([(string)json_encode($payload)]);
        $this->pdo()->prepare("UPDATE auto_reply_log SET fired=1 WHERE id=?")->execute([$logId]);
        return $eval;
    }
}

/** Pure-ish rule evaluation (DB reads only) so the tester and live path share one truth. */
final class AutoReplyEvaluator
{
    /**
     * @return array{rule:?array, reason:string}
     */
    public static function evaluate(App $app, int $smsNumberId, string $phoneE164, DateTimeImmutable $atUtc): array
    {
        $pdo = $app->pdo;
        // Loop guards first.
        $s = $pdo->prepare("SELECT 1 FROM opt_outs WHERE sms_number_id=? AND phone_e164=?");
        $s->execute([$smsNumberId, $phoneE164]);
        if ($s->fetchColumn()) return ['rule' => null, 'reason' => 'Contact has opted out (STOP).'];
        $s = $pdo->prepare("SELECT 1 FROM blocked_numbers WHERE sms_number_id=? AND phone_e164=?");
        $s->execute([$smsNumberId, $phoneE164]);
        if ($s->fetchColumn()) return ['rule' => null, 'reason' => 'Contact is blocked.'];
        $s = $pdo->prepare("SELECT 1 FROM sms_numbers WHERE number_e164=?");
        $s->execute([$phoneE164]);
        if ($s->fetchColumn()) return ['rule' => null, 'reason' => 'Sender is one of our own numbers.'];

        $s = $pdo->prepare("SELECT * FROM auto_reply_rules WHERE sms_number_id=? AND enabled=1 ORDER BY priority ASC, created_at ASC, id ASC");
        $s->execute([$smsNumberId]);
        $rules = $s->fetchAll();
        if (!$rules) return ['rule' => null, 'reason' => 'No enabled rules for this number.'];

        foreach ($rules as $rule) {
            $tz = new DateTimeZone($rule['timezone'] ?: 'Asia/Manila');
            $local = $atUtc->setTimezone($tz);
            $dateStr = $local->format('Y-m-d');
            if (!empty($rule['start_date']) && $dateStr < $rule['start_date']) continue;
            if (!empty($rule['end_date']) && $dateStr > $rule['end_date']) continue;
            $days = json_decode((string)($rule['days_of_week'] ?? '[]'), true);
            if (is_array($days) && $days !== []) {
                $dow = (int)$local->format('w'); // 0=Sunday
                if (!in_array($dow, array_map('intval', $days), true)) continue;
            }
            if (!empty($rule['time_start']) || !empty($rule['time_end'])) {
                $t = $local->format('H:i');
                if (!empty($rule['time_start']) && $t < $rule['time_start']) continue;
                if (!empty($rule['time_end']) && $t > $rule['time_end']) continue; // inclusive end minute
            }
            // Matching rule found (highest priority first; tie-break by creation).
            // Cooldown + hourly cap per (number, contact).
            $cooldownMins = (int)($app->config['auto_reply']['cooldown_minutes'] ?? 60);
            $since = gmdate('Y-m-d H:i:s', $atUtc->getTimestamp() - $cooldownMins * 60);
            $s2 = $pdo->prepare(
                "SELECT COUNT(*) FROM auto_reply_log WHERE phone_e164=? AND fired=1 AND conversation_id IN
                   (SELECT id FROM conversations WHERE sms_number_id=?) AND evaluated_at > ?"
            );
            $s2->execute([$phoneE164, $smsNumberId, $since]);
            if ((int)$s2->fetchColumn() > 0) return ['rule' => null, 'reason' => "Cooldown: a reply was already sent to this contact within {$cooldownMins} minutes. Rule \"{$rule['name']}\" would have matched."];
            $maxHour = (int)($app->config['auto_reply']['max_per_hour_per_contact'] ?? 3);
            $sinceHour = gmdate('Y-m-d H:i:s', $atUtc->getTimestamp() - 3600);
            $s2->execute([$phoneE164, $smsNumberId, $sinceHour]);
            // Rebind correctly (prepared params reused above use fetched count carefully):
            $s3 = $pdo->prepare(
                "SELECT COUNT(*) FROM auto_reply_log WHERE phone_e164=? AND fired=1 AND conversation_id IN
                   (SELECT id FROM conversations WHERE sms_number_id=?) AND evaluated_at > ?"
            );
            $s3->execute([$phoneE164, $smsNumberId, $sinceHour]);
            if ((int)$s3->fetchColumn() >= $maxHour) return ['rule' => null, 'reason' => 'Hourly auto-reply cap reached for this contact.'];
            return ['rule' => $rule, 'reason' => 'Rule "' . $rule['name'] . '" matches.'];
        }
        return ['rule' => null, 'reason' => 'No rule matches that date and time for this number.'];
    }
}
