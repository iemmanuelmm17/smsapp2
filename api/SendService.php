<?php
declare(strict_types=1);

/**
 * Outbound sending through NetSapiens. A 202 means "accepted", never
 * "delivered" — local rows start as 'sending'/'accepted' and only a later
 * API-reported status (sync/webhook) can mark a message Delivered.
 * Sends are never blindly retried: after an ambiguous failure the row is
 * marked Failed and the user retries manually (explicit button).
 */
final class SendService
{
    public function __construct(
        private App $app,
        private NsClient $ns,
        private MessagingService $store,
    ) {}

    private function pdo(): PDO { return $this->app->pdo; }

    public function isBlocked(int $smsNumberId, string $phoneE164): bool
    {
        $s = $this->pdo()->prepare("SELECT 1 FROM blocked_numbers WHERE sms_number_id=? AND phone_e164=?");
        $s->execute([$smsNumberId, $phoneE164]);
        return (bool)$s->fetchColumn();
    }

    public function isOptedOut(int $smsNumberId, string $phoneE164): bool
    {
        $s = $this->pdo()->prepare("SELECT 1 FROM opt_outs WHERE sms_number_id=? AND phone_e164=?");
        $s->execute([$smsNumberId, $phoneE164]);
        return (bool)$s->fetchColumn();
    }

    public function isOwnNumber(string $phoneE164): bool
    {
        $s = $this->pdo()->prepare("SELECT 1 FROM sms_numbers WHERE number_e164=? LIMIT 1");
        $s->execute([$phoneE164]);
        return (bool)$s->fetchColumn();
    }

    /** Resolve the NS user that must own the session for a number. */
    public function resolveNsUserForNumber(array $smsNumber): ?array
    {
        if (!empty($smsNumber['ns_user_id'])) {
            $s = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=?"
            );
            $s->execute([$smsNumber['ns_user_id']]);
            $r = $s->fetch();
            if ($r) return $r;
        }
        if (!empty($smsNumber['domain_id']) && ($smsNumber['dest'] ?? '') !== '') {
            $s = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id
                 WHERE nd.id=? AND nu.ns_user=?"
            );
            $candidates = [(string)$smsNumber['dest']];
            $short = Util::nsUserKey((string)$smsNumber['dest']);
            if ($short !== '' && $short !== $candidates[0]) $candidates[] = $short;
            foreach ($candidates as $cand) {
                $s->execute([$smsNumber['domain_id'], $cand]);
                $r = $s->fetch();
                if ($r) return $r;
            }
        }
        return null;
    }

    public function userCanUseNsUser(array $appUser, int $nsUserId): bool
    {
        if ($this->app->isAdmin($appUser)) return true;
        $s = $this->pdo()->prepare("SELECT 1 FROM user_ns_users WHERE app_user_id=? AND ns_user_id=?");
        $s->execute([$appUser['id'], $nsUserId]);
        return (bool)$s->fetchColumn();
    }

    /**
     * Core SMS send. Local row is created first (status sending) so the UI can
     * show it immediately and a crash never loses the attempt.
     * @return array{ok:bool, message_id:int, error?:string}
     */
    public function sendSms(array $appUser, array $smsNumber, array $nsUser, int $conversationId, string $toE164, string $body, ?string $clientId = null, bool $enforceOptOut = false): array
    {
        if ($body === '') return ['ok' => false, 'message_id' => 0, 'error' => 'Please type a message first.'];
        if ($this->isBlocked((int)$smsNumber['id'], $toE164)) {
            return ['ok' => false, 'message_id' => 0, 'error' => 'This number is blocked, so messages cannot be sent to it.'];
        }
        if ($enforceOptOut && $this->isOptedOut((int)$smsNumber['id'], $toE164)) {
            return ['ok' => false, 'message_id' => 0, 'error' => 'This person has opted out (STOP), so we cannot text them.'];
        }
        $seg = Segments::count($body);
        $msgId = $this->createLocalMessage($conversationId, 'out', 'sms', $body, $toE164, $smsNumber, $nsUser, $appUser, $clientId, null, '', 0, $seg, null, null);
        $sessionId = $this->resolveSessionId($conversationId, $nsUser, $smsNumber);
        try {
            $this->ns->sendMessage(
                $nsUser['domain_name'], $nsUser['ns_user'], $sessionId,
                'sms', $body, $toE164, $smsNumber['number_e164']
            );
        } catch (Throwable $e) {
            $this->markFailed($msgId, $e, $appUser, 'send_sms');
            return ['ok' => false, 'message_id' => $msgId, 'error' => 'We couldn’t send that just now. Your message is saved, so you can try again.'];
        }
        $this->markAccepted($msgId);
        $this->store->touchConversation($conversationId);
        $this->store->activity('message_sent', (int)$smsNumber['id'], $conversationId, ['message_id' => $msgId]);
        return ['ok' => true, 'message_id' => $msgId];
    }

    /** Core MMS send (single media message; text may be empty per adapter config). */
    public function sendMms(array $appUser, array $smsNumber, array $nsUser, int $conversationId, string $toE164, string $text, array $media, ?string $clientId = null, bool $enforceOptOut = false): array
    {
        if ($this->isBlocked((int)$smsNumber['id'], $toE164)) {
            return ['ok' => false, 'message_id' => 0, 'error' => 'This number is blocked, so messages cannot be sent to it.'];
        }
        if ($enforceOptOut && $this->isOptedOut((int)$smsNumber['id'], $toE164)) {
            return ['ok' => false, 'message_id' => 0, 'error' => 'This person has opted out (STOP), so we cannot text them.'];
        }
        $path = $this->store->mediaPath($media);
        if ($path === null) return ['ok' => false, 'message_id' => 0, 'error' => 'That photo is no longer available. Please attach it again.'];
        $bytes = (string)file_get_contents($path);
        $seg = Segments::count($text);
        $msgId = $this->createLocalMessage($conversationId, 'out', 'mms', $text, $toE164, $smsNumber, $nsUser, $appUser, $clientId, (int)$media['id'], (string)$media['mime'], strlen($bytes), $seg, null, null);
        $sessionId = $this->resolveSessionId($conversationId, $nsUser, $smsNumber);
        $wireText = $this->ns->mmsMessageText($text);
        try {
            $this->ns->sendMessage(
                $nsUser['domain_name'], $nsUser['ns_user'], $sessionId,
                'mms', $wireText, $toE164, $smsNumber['number_e164'],
                base64_encode($bytes), (string)$media['mime'], strlen($bytes)
            );
        } catch (Throwable $e) {
            $this->markFailed($msgId, $e, $appUser, 'send_mms');
            return ['ok' => false, 'message_id' => $msgId, 'error' => 'We couldn’t send that photo just now. It is saved, so you can try again.'];
        }
        $this->markAccepted($msgId);
        $this->store->touchConversation($conversationId);
        $this->store->activity('message_sent', (int)$smsNumber['id'], $conversationId, ['message_id' => $msgId]);
        return ['ok' => true, 'message_id' => $msgId];
    }

    /**
     * "Send media now": the photo goes out on its own; any typed text is then
     * sent as a separate SMS. Results are independent — a text failure never
     * re-sends the photo and vice versa.
     * @return array{media:array, text:?array}
     */
    public function sendMediaNow(array $appUser, array $smsNumber, array $nsUser, int $conversationId, string $toE164, string $text, array $media): array
    {
        $mediaResult = $this->sendMms($appUser, $smsNumber, $nsUser, $conversationId, $toE164, '', $media);
        $textResult = null;
        if (trim($text) !== '') {
            $textResult = $this->sendSms($appUser, $smsNumber, $nsUser, $conversationId, $toE164, $text);
        }
        return ['media' => $mediaResult, 'text' => $textResult];
    }

    private function resolveSessionId(int $conversationId, array $nsUser, array $smsNumber): string
    {
        $existing = $this->store->primarySessionId($conversationId, (int)$nsUser['id']);
        if ($existing !== null) return $existing;
        $strategy = $this->nsConfigStrategy();
        $generated = Util::newSessionId();
        if ($strategy === 'start_endpoint') {
            // Provisional link; sync will attach the real session id and make it primary.
            $this->store->linkNsSession($conversationId, (int)$nsUser['domain_id'], (int)$nsUser['id'], 'pending:' . $generated, false);
            return '';
        }
        $this->store->linkNsSession($conversationId, (int)$nsUser['domain_id'], (int)$nsUser['id'], $generated, true);
        return $generated;
    }

    private function nsConfigStrategy(): string
    {
        return (string)($this->app->config['ns']['new_session_strategy'] ?? 'generated_id');
    }

    private function createLocalMessage(int $conversationId, string $direction, string $type, string $body, string $toE164, $smsNumber, $nsUser, $appUser, ?string $clientId, ?int $mediaId, string $mediaType, int $mediaSize, array $seg, ?string $nsMessageId, ?int $sentByOverride): int
    {
        $fromNumber = $direction === 'out' ? (string)$smsNumber['number_e164'] : $toE164;
        $toNumber = $direction === 'out' ? $toE164 : (string)$smsNumber['number_e164'];
        $this->pdo()->prepare(
            "INSERT INTO messages(conversation_id, ns_message_id, client_id, direction, type, body, status_raw, status_norm,
              media_id, media_type, media_size, from_number, to_number, from_ns_user_id, sent_by_app_user_id, segments, encoding, sent_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $conversationId, $nsMessageId, $clientId, $direction, $type, $body, 'sending', 'sending',
            $mediaId, $mediaType, $mediaSize, $fromNumber, $toNumber, $nsUser['id'] ?? null,
            $sentByOverride ?? ($appUser['id'] ?? null), $seg['segments'] ?? 0, $seg['encoding'] ?? '', Util::nowUtc(),
        ]);
        $id = (int)$this->pdo()->lastInsertId();
        $this->store->ftsSync($id);
        return $id;
    }

    private function markAccepted(int $msgId): void
    {
        // 202 Accepted ≠ delivered. Norm stays 'sending' with raw detail until
        // NetSapiens itself reports a status via sync/webhook.
        $this->pdo()->prepare("UPDATE messages SET status_raw='accepted', status_norm='sending' WHERE id=?")->execute([$msgId]);
    }

    private function markFailed(int $msgId, Throwable $e, ?array $user, string $action): void
    {
        $this->pdo()->prepare("UPDATE messages SET status_raw='failed', status_norm='failed' WHERE id=?")->execute([$msgId]);
        $this->app->logger->log('error', $user['id'] ?? null, $action,
            'A message could not be sent.', $e, ['message_id' => $msgId]);
        $this->store->touchConversation((int)($this->pdo()->query("SELECT conversation_id FROM messages WHERE id={$msgId}")->fetchColumn() ?: 0));
    }

    /** Manual retry of a failed outbound row (creates a NEW attempt row). */
    public function retryMessage(array $appUser, int $messageId): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT m.*, c.sms_number_id, c.remote_number FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=?"
        );
        $stmt->execute([$messageId]);
        $msg = $stmt->fetch();
        if (!$msg) return ['ok' => false, 'message_id' => 0, 'error' => 'That message could not be found.'];
        if ($msg['direction'] !== 'out' || $msg['status_norm'] !== 'failed') {
            return ['ok' => false, 'message_id' => 0, 'error' => 'Only failed outgoing messages can be retried.'];
        }
        $smsNumber = $this->pdo()->query("SELECT * FROM sms_numbers WHERE id=" . (int)$msg['sms_number_id'])->fetch();
        $nsUser = $this->resolveNsUserForNumber($smsNumber);
        if (!$nsUser) return ['ok' => false, 'message_id' => 0, 'error' => 'This number isn’t fully set up yet. Please ask your administrator.'];
        if ($msg['media_id'] && in_array($msg['type'], ['mms'], true)) {
            $media = $this->pdo()->query("SELECT * FROM media WHERE id=" . (int)$msg['media_id'])->fetch();
            if ($media) return $this->sendMms($appUser, $smsNumber, $nsUser, (int)$msg['conversation_id'], (string)$msg['to_number'], (string)$msg['body'], $media);
        }
        return $this->sendSms($appUser, $smsNumber, $nsUser, (int)$msg['conversation_id'], (string)$msg['to_number'], (string)$msg['body']);
    }
}
