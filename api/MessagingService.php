<?php
declare(strict_types=1);

/** Local conversation/message cache fed by sync + webhooks. */
final class MessagingService
{
    public function __construct(private App $app) {}
    private function pdo(): PDO { return $this->app->pdo; }

    public static function normalizeStatus(?string $raw): string
    {
        $s = strtolower(trim((string)$raw));
        if ($s === '') return 'unknown';
        if (preg_match('/\b(delivered|read)\b/', $s)) return 'delivered';
        if (preg_match('/(fail|error|undeliverable|rejected|undelivered)/', $s)) return 'failed';
        if (preg_match('/\b(sending|queued|pending|sent|accepted)\b/', $s)) return 'sending';
        return 'unknown';
    }

    /**
     * Docs: direction "orig" = inbound, "term" = outbound.
     * Fallbacks infer from numbers when direction is empty (adapter-isolated).
     */
    public static function normalizeDirection(array $nsMsg, ?string $smsNumberE164, ?string $remoteE164): string
    {
        $dir = strtolower(trim((string)($nsMsg['direction'] ?? '')));
        if ($dir === 'orig') return 'in';
        if ($dir === 'term') return 'out';
        $from = Util::nsNumber((string)($nsMsg['from-number'] ?? ''));
        $sms = Util::nsNumber($smsNumberE164 ?? '');
        if ($from !== null && $from !== '' && $sms !== null && $from !== $sms) return 'in';
        if ($from !== null && $sms !== null && $from === $sms) return 'out';
        $term = Util::nsNumber((string)($nsMsg['terminating-number'] ?? $nsMsg['dialed'] ?? ''));
        if ($term !== null && $sms !== null && $term === $sms) return 'in';
        if ($term !== null && $remoteE164 !== null && $term === Util::nsNumber($remoteE164)) return 'out';
        // from-user-id "user@domain" matching the session user implies outbound.
        return 'out';
    }

    public function findOrCreateConversation(int $smsNumberId, string $remoteE164): int
    {
        $stmt = $this->pdo()->prepare("SELECT id FROM conversations WHERE sms_number_id=? AND remote_number=?");
        $stmt->execute([$smsNumberId, $remoteE164]);
        $id = $stmt->fetchColumn();
        if ($id) return (int)$id;
        $this->pdo()->prepare("INSERT INTO conversations(sms_number_id, remote_number) VALUES(?,?)")
            ->execute([$smsNumberId, $remoteE164]);
        return (int)$this->pdo()->lastInsertId();
    }

    public function linkNsSession(int $conversationId, ?int $domainId, ?int $nsUserId, string $nsSessionId, bool $primary = false): int
    {
        $stmt = $this->pdo()->prepare(
            "SELECT id FROM conversation_ns_sessions WHERE domain_id IS ? AND ns_user_id IS ? AND ns_session_id=?"
        );
        // IS ? works for null-safe equality in SQLite.
        $stmt->execute([$domainId, $nsUserId, $nsSessionId]);
        $id = $stmt->fetchColumn();
        if ($id) {
            if ($primary) {
                $this->pdo()->prepare("UPDATE conversation_ns_sessions SET is_primary=0 WHERE conversation_id=? AND ns_user_id IS ?")
                    ->execute([$conversationId, $nsUserId]);
                $this->pdo()->prepare("UPDATE conversation_ns_sessions SET is_primary=1, conversation_id=? WHERE id=?")
                    ->execute([$conversationId, $id]);
            }
            return (int)$id;
        }
        if ($primary) {
            $this->pdo()->prepare("UPDATE conversation_ns_sessions SET is_primary=0 WHERE conversation_id=? AND ns_user_id IS ?")
                ->execute([$conversationId, $nsUserId]);
        }
        $this->pdo()->prepare(
            "INSERT INTO conversation_ns_sessions(conversation_id, domain_id, ns_user_id, ns_session_id, is_primary) VALUES(?,?,?,?,?)"
        )->execute([$conversationId, $domainId, $nsUserId, $nsSessionId, $primary ? 1 : 0]);
        return (int)$this->pdo()->lastInsertId();
    }

    /** Best known NS session id for sending from a given NS user in a thread. */
    public function primarySessionId(int $conversationId, int $nsUserId): ?string
    {
        $stmt = $this->pdo()->prepare(
            "SELECT ns_session_id FROM conversation_ns_sessions
             WHERE conversation_id=? AND ns_user_id=? AND ns_session_id NOT LIKE 'pending:%'
             ORDER BY is_primary DESC, id ASC LIMIT 1"
        );
        $stmt->execute([$conversationId, $nsUserId]);
        $v = $stmt->fetchColumn();
        return $v ? (string)$v : null;
    }

    public function saveMediaFile(string $bytes, string $mime, string $originalName, string $kind, ?int $uploadedBy, array $extra = []): int
    {
        $dir = dirname(__DIR__) . '/data/media';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $ext = match ($mime) { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', default => 'bin' };
        $name = Util::uuid() . '.' . $ext;
        file_put_contents($dir . '/' . $name, $bytes);
        $info = @getimagesizefromstring($bytes);
        $this->pdo()->prepare(
            "INSERT INTO media(kind, original_name, mime, size_bytes, width, height, path, sha256, is_animated_gif, unavailable, uploaded_by)
             VALUES(?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $kind, $originalName, $mime, strlen($bytes), $info[0] ?? 0, $info[1] ?? 0,
            'data/media/' . $name, hash('sha256', $bytes),
            ($mime === 'image/gif' && ImageProcessor::isAnimatedGif($bytes)) ? 1 : 0,
            $extra['unavailable'] ?? 0, $uploadedBy,
        ]);
        return (int)$this->pdo()->lastInsertId();
    }

    public function mediaPath(array $media): ?string
    {
        if (($media['unavailable'] ?? 0) || empty($media['path'])) return null;
        $p = dirname(__DIR__) . '/' . $media['path'];
        return is_file($p) ? $p : null;
    }

    /**
     * Upsert one NetSapiens message (from GET messages or a webhook refetch).
     * Idempotent on ns_message_id; adopts optimistic local outbound rows when
     * NetSapiens later reports the message (202 responses carry no id).
     * @return int message id
     */
    public function upsertNsMessage(int $conversationId, array $ns, ?int $smsNumberId = null, ?string $remoteE164 = null, ?int $fromNsUserId = null): int
    {
        $nsId = isset($ns['id']) ? (string)$ns['id'] : null;
        if ($nsId === '') $nsId = null;
        $body = $ns['text'] ?? $ns['message'] ?? $ns['body'] ?? '';
        $body = is_scalar($body) ? (string)$body : '';
        $type = (string)($ns['type'] ?? 'sms');
        $sentAt = Util::normalizeTimestamp((string)($ns['timestamp'] ?? '')) ?? Util::nowUtc();
        $statusRaw = (string)($ns['status'] ?? '');
        $statusNorm = self::normalizeStatus($statusRaw);
        // First time NetSapiens *reported* delivered/read (observed time, UTC).
        $reportedAt = Util::nowUtc();
        $deliveredAt = $statusNorm === 'delivered' ? $reportedAt : null;
        $readAt = stripos($statusRaw, 'read') !== false ? $reportedAt : null;
        $mediaType = (string)($ns['media-type'] ?? $ns['media_type'] ?? '');
        $mediaSize = (int)($ns['media-size'] ?? $ns['media_size'] ?? 0);
        $fromNumber = Util::toE164(Util::nsNumber((string)($ns['from-number'] ?? '')) ? '+' . Util::nsNumber((string)($ns['from-number'])) : null) ?? '';
        $toNumber = $remoteE164 ?? '';
        if ($toNumber === '') {
            $term = Util::nsNumber((string)($ns['terminating-number'] ?? $ns['dialed'] ?? ''));
            if ($term) $toNumber = '+' . $term;
        }
        $directionSms = $this->smsNumberE164($smsNumberId);
        $direction = self::normalizeDirection($ns, $directionSms, $remoteE164);
        if ($direction === 'in' && $fromNumber === '') $fromNumber = $remoteE164 ?? '';
        if ($direction === 'out' && $fromNumber === '') $fromNumber = $this->smsNumberE164($smsNumberId) ?? '';

        // Existing by NS id?
        if ($nsId !== null) {
            $stmt = $this->pdo()->prepare("SELECT * FROM messages WHERE ns_message_id=?");
            $stmt->execute([$nsId]);
            $existing = $stmt->fetch();
            if ($existing) {
                $this->adoptMediaData((int)$existing['id'], $ns, $mediaType);
                $this->pdo()->prepare(
                    "UPDATE messages SET status_raw=?, status_norm=?, body=CASE WHEN body='' THEN ? ELSE body END,
                     media_type=CASE WHEN media_type='' THEN ? ELSE media_type END,
                     media_size=CASE WHEN media_size=0 THEN ? ELSE media_size END,
                     delivered_at=COALESCE(delivered_at, ?), read_at=COALESCE(read_at, ?)
                     WHERE id=?"
                )->execute([$statusRaw, $statusNorm, $body, $mediaType, $mediaSize, $deliveredAt, $readAt, $existing['id']]);
                $this->ftsSync((int)$existing['id']);
                $this->touchConversation($conversationId);
                return (int)$existing['id'];
            }
        }

        // Adopt an optimistic local outbound row (same thread/body, recent).
        if ($nsId !== null && $direction === 'out') {
            $stmt = $this->pdo()->prepare(
                "SELECT * FROM messages WHERE conversation_id=? AND direction='out' AND ns_message_id IS NULL
                 AND sent_at BETWEEN datetime(?, '-15 minutes') AND datetime(?, '+2 minutes')
                 ORDER BY ABS(julianday(sent_at) - julianday(?)) ASC LIMIT 5"
            );
            $stmt->execute([$conversationId, $sentAt, $sentAt, $sentAt]);
            foreach ($stmt->fetchAll() as $cand) {
                $bodyMatch = (string)$cand['body'] === $body;
                $mediaMatch = $mediaType !== '' && (int)$cand['media_size'] > 0 && (int)$cand['media_size'] === $mediaSize;
                if ($bodyMatch || $mediaMatch) {
                    $this->pdo()->prepare(
                        "UPDATE messages SET ns_message_id=?, status_raw=?, status_norm=?, sent_at=?
                         , delivered_at=COALESCE(delivered_at, ?), read_at=COALESCE(read_at, ?) WHERE id=?"
                    )->execute([$nsId, $statusRaw, $statusNorm, $sentAt, $deliveredAt, $readAt, $cand['id']]);
                    $this->touchConversation($conversationId);
                    return (int)$cand['id'];
                }
            }
        }

        $segments = $type === 'sms' ? Segments::count($body) : ['units' => 0, 'segments' => 0, 'encoding' => ''];
        $mediaId = $this->extractInlineMedia($ns, $mediaType);
        $this->pdo()->prepare(
            "INSERT INTO messages(conversation_id, ns_message_id, direction, type, body, status_raw, status_norm,
              media_id, media_type, media_size, from_number, to_number, from_ns_user_id, segments, encoding, sent_at, delivered_at, read_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $conversationId, $nsId, $direction, $type, $body, $statusRaw, $statusNorm,
            $mediaId, $mediaType, $mediaSize, $fromNumber, $toNumber, $fromNsUserId,
            $segments['segments'], $segments['encoding'], $sentAt, $deliveredAt, $readAt,
        ]);
        $id = (int)$this->pdo()->lastInsertId();
        $this->ftsSync($id);
        $this->touchConversation($conversationId);
        return $id;
    }

    private function smsNumberE164(?int $smsNumberId): ?string
    {
        if (!$smsNumberId) return null;
        $stmt = $this->pdo()->prepare("SELECT number_e164 FROM sms_numbers WHERE id=?");
        $stmt->execute([$smsNumberId]);
        $v = $stmt->fetchColumn();
        return $v ? (string)$v : null;
    }

    private function extractInlineMedia(array $ns, string $mediaType): ?int
    {
        foreach (['data', 'media-data', 'base64', 'attachment-data'] as $key) {
            if (!empty($ns[$key]) && is_string($ns[$key])) {
                $raw = $ns[$key];
                $bytes = preg_match('/^[A-Za-z0-9+\/=]+$/', preg_replace('/\s+/', '', $raw) ?? '') ? base64_decode(preg_replace('/\s+/', '', $raw) ?? '', true) : null;
                if ($bytes !== null && $bytes !== '') {
                    $mime = ImageProcessor::sniffMime($bytes) ?? ($mediaType !== '' ? $mediaType : 'application/octet-stream');
                    return $this->saveMediaFile($bytes, $mime, 'inbound-media', 'inbound', null);
                }
            }
        }
        if ($mediaType !== '') {
            // Documented GETs carry media metadata only — record an
            // unavailable placeholder so the UI can explain, not fabricate.
            $this->pdo()->prepare(
                "INSERT INTO media(kind, mime, unavailable) VALUES('inbound_unavailable', ?, 1)"
            )->execute([$mediaType]);
            return (int)$this->pdo()->lastInsertId();
        }
        return null;
    }

    private function adoptMediaData(int $messageId, array $ns, string $mediaType): void
    {
        $stmt = $this->pdo()->prepare("SELECT media_id FROM messages WHERE id=?");
        $stmt->execute([$messageId]);
        $mid = $stmt->fetchColumn();
        if ($mid) {
            $m = $this->pdo()->prepare("SELECT unavailable FROM media WHERE id=?");
            $m->execute([$mid]);
            if ((int)$m->fetchColumn() === 0) return; // already have real bytes
        }
        $newId = $this->extractInlineMedia($ns, $mediaType);
        if ($newId && ($mid === false || $mid === null || !$this->mediaIsReal((int)$mid))) {
            $this->pdo()->prepare("UPDATE messages SET media_id=? WHERE id=?")->execute([$newId, $messageId]);
        }
    }

    private function mediaIsReal(int $mediaId): bool
    {
        $stmt = $this->pdo()->prepare("SELECT unavailable FROM media WHERE id=?");
        $stmt->execute([$mediaId]);
        return (int)$stmt->fetchColumn() === 0;
    }

    public function ftsSync(int $messageId): void
    {
        if (!$this->app->db->ftsAvailable) return;
        try {
            $stmt = $this->pdo()->prepare(
                "SELECT m.body, m.to_number, m.from_number, c.remote_number, c.remote_name
                 FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=?"
            );
            $stmt->execute([$messageId]);
            $row = $stmt->fetch();
            if (!$row) return;
            $this->pdo()->prepare("DELETE FROM messages_fts WHERE rowid=?")->execute([$messageId]);
            $this->pdo()->prepare("INSERT INTO messages_fts(rowid, body, contact_name, phone) VALUES(?,?,?,?)")
                ->execute([$messageId, $row['body'], $row['remote_name'], $row['remote_number']]);
        } catch (Throwable) { /* FTS is an optimisation; LIKE fallback exists. */ }
    }

    /** Recompute thread preview/last-at from the newest message. */
    public function touchConversation(int $conversationId): void
    {
        $stmt = $this->pdo()->prepare(
            "SELECT body, type, direction, sent_at, media_id FROM messages WHERE conversation_id=?
             ORDER BY sent_at DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$conversationId]);
        $last = $stmt->fetch();
        if (!$last) return;
        $preview = $last['body'] !== '' ? $last['body'] : ($last['media_id'] ? '📷 Photo' : '');
        $this->pdo()->prepare(
            "UPDATE conversations SET last_message_at=?, last_preview=?, last_type=?, last_direction=?, updated_at=datetime('now') WHERE id=?"
        )->execute([$last['sent_at'], Util::preview($preview, 140), $last['type'], $last['direction'], $conversationId]);
    }

    public function displayNameFor(int $conversationId, ?int $appUserId): string
    {
        $stmt = $this->pdo()->prepare(
            "SELECT c.remote_number, c.remote_name, c.sms_number_id FROM conversations c WHERE c.id=?"
        );
        $stmt->execute([$conversationId]);
        $conv = $stmt->fetch();
        if (!$conv) return '';
        $name = $this->contactName($conv['remote_number'], (int)$conv['sms_number_id'], $appUserId);
        return $name !== '' ? $name : Util::prettyPhone($conv['remote_number']);
    }

    public function contactName(string $phoneE164, int $smsNumberId, ?int $appUserId): string
    {
        // Personal first, then shared for the number's domain.
        if ($appUserId) {
            $stmt = $this->pdo()->prepare(
                "SELECT first_name, last_name, company FROM contacts WHERE deleted_at IS NULL AND phone_cell=? AND scope='personal' AND app_user_id=? LIMIT 1"
            );
            $stmt->execute([$phoneE164, $appUserId]);
            $r = $stmt->fetch();
            if ($r) { $n = trim($r['first_name'] . ' ' . $r['last_name']); return $n !== '' ? $n : $r['company']; }
        }
        $stmt = $this->pdo()->prepare(
            "SELECT c.first_name, c.last_name, c.company FROM contacts c
             JOIN sms_numbers sn ON sn.domain_id = c.domain_id
             WHERE c.deleted_at IS NULL AND c.phone_cell=? AND c.scope='shared' AND sn.id=? LIMIT 1"
        );
        $stmt->execute([$phoneE164, $smsNumberId]);
        $r = $stmt->fetch();
        if ($r) { $n = trim($r['first_name'] . ' ' . $r['last_name']); return $n !== '' ? $n : $r['company']; }
        return '';
    }

    /** Notify every login assigned to a number (+activity event for SSE). */
    public function notifyNumber(int $smsNumberId, ?int $conversationId, string $type, string $title, string $body): void
    {
        $stmt = $this->pdo()->prepare("SELECT app_user_id FROM user_sms_numbers WHERE sms_number_id=?");
        $stmt->execute([$smsNumberId]);
        $userIds = array_map('intval', array_column($stmt->fetchAll(), 'app_user_id'));
        // Super admins also see the notification centre badge for moderation.
        $admins = $this->pdo()->query("SELECT id FROM users WHERE role='super_admin' AND is_active=1")->fetchAll();
        foreach ($admins as $a) if (!in_array((int)$a['id'], $userIds, true)) $userIds[] = (int)$a['id'];
        foreach ($userIds as $uid) {
            $this->pdo()->prepare("INSERT INTO notifications(app_user_id, type, title, body, conversation_id) VALUES(?,?,?,?,?)")
                ->execute([$uid, $type, $title, $body, $conversationId]);
        }
        $this->pdo()->prepare("INSERT INTO activity_events(sms_number_id, conversation_id, event_type, payload) VALUES(?,?,?,?)")
            ->execute([$smsNumberId, $conversationId, $type, (string)json_encode(['title' => $title, 'body' => $body, 'conversation_id' => $conversationId])]);
    }

    public function activity(string $eventType, ?int $smsNumberId, ?int $conversationId, array $payload = []): void
    {
        $this->pdo()->prepare("INSERT INTO activity_events(sms_number_id, conversation_id, event_type, payload) VALUES(?,?,?,?)")
            ->execute([$smsNumberId, $conversationId, $eventType, (string)json_encode($payload)]);
    }
}
