<?php
declare(strict_types=1);

/** NetSapiens -> local synchronisation: reference data, threads, contacts, subscriptions. */
final class SyncService
{
    public function __construct(
        private App $app,
        private NsClient $ns,
        private MessagingService $store,
    ) {}
    private function pdo(): PDO { return $this->app->pdo; }

    // ---------- Reference data ----------
    public function syncReferenceData(): array
    {
        $stats = ['domains' => 0, 'users' => 0, 'numbers' => 0];
        $domains = $this->ns->listDomains();
        foreach ($domains as $d) {
            if (!is_array($d) || empty($d['domain'])) continue;
            $this->upsertDomain((string)$d['domain'], (string)($d['description'] ?? ''));
            $stats['domains']++;
        }
        // SMS numbers (system view covers every domain the key can see).
        try {
            $numbers = $this->ns->listSmsNumbersSystem();
            foreach ($numbers as $n) {
                if (is_array($n) && !empty($n['number'])) { $this->upsertSmsNumber($n); $stats['numbers']++; }
            }
        } catch (Throwable $e) {
            $this->app->logger->log('error', null, 'sync_sms_numbers_system', 'Could not list system SMS numbers.', $e);
        }
        // Users per known domain (bounded; domains list may be large on shared servers).
        $domainRows = $this->pdo()->query("SELECT * FROM ns_domains ORDER BY id LIMIT 200")->fetchAll();
        foreach ($domainRows as $dom) {
            try {
                foreach ($this->ns->listUsers($dom['domain']) as $u) {
                    if (!is_array($u)) continue;
                    $ext = (string)($u['user'] ?? $u['username'] ?? $u['uid'] ?? '');
                    if ($ext === '') continue;
                    $name = trim(((string)($u['first-name'] ?? $u['first_name'] ?? '')) . ' ' . ((string)($u['last-name'] ?? $u['last_name'] ?? '')));
                    if ($name === '') $name = (string)($u['display-name'] ?? $u['name'] ?? $ext);
                    $this->pdo()->prepare(
                        "INSERT INTO ns_users(domain_id, ns_user, display_name, email) VALUES(?,?,?,?)
                         ON CONFLICT(domain_id, ns_user) DO UPDATE SET display_name=excluded.display_name, email=excluded.email, updated_at=datetime('now')"
                    )->execute([$dom['id'], $ext, $name, (string)($u['email'] ?? '')]);
                    $stats['users']++;
                }
            } catch (Throwable $e) {
                $this->app->logger->log('error', null, 'sync_users', "Could not list users for a domain.", $e, ['domain' => $dom['domain']]);
            }
        }
        // Back-fill number ownership where we now know the NS user (tolerates
        // dest reported as 'user@domain' vs the short form stored in ns_users).
        $unlinked = $this->pdo()->query("SELECT id, domain_id, dest FROM sms_numbers WHERE ns_user_id IS NULL AND dest<>'' AND domain_id IS NOT NULL")->fetchAll();
        if ($unlinked) {
            $updNum = $this->pdo()->prepare("UPDATE sms_numbers SET ns_user_id=?, updated_at=datetime('now') WHERE id=?");
            foreach ($unlinked as $row) {
                $uid = $this->nsUserIdForDest((int)$row['domain_id'], (string)$row['dest']);
                if ($uid) $updNum->execute([$uid, $row['id']]);
            }
        }
        return $stats;
    }

    /** Resolve the local ns_users id for a number's NS `dest`, tolerating 'user@domain' vs 'user'. */
    private function nsUserIdForDest(int $domainId, string $dest): ?int
    {
        $candidates = [$dest];
        $short = Util::nsUserKey($dest);
        if ($short !== '' && $short !== $dest) $candidates[] = $short;
        $s = $this->pdo()->prepare("SELECT id FROM ns_users WHERE domain_id=? AND ns_user=?");
        foreach ($candidates as $cand) {
            $s->execute([$domainId, $cand]);
            $id = $s->fetchColumn();
            if ($id) return (int)$id;
        }
        return null;
    }

    public function upsertDomain(string $domain, string $description = ''): int
    {
        $this->pdo()->prepare(
            "INSERT INTO ns_domains(domain, description) VALUES(?,?)
             ON CONFLICT(domain) DO UPDATE SET description=excluded.description, updated_at=datetime('now')"
        )->execute([$domain, $description]);
        $s = $this->pdo()->prepare("SELECT id FROM ns_domains WHERE domain=?");
        $s->execute([$domain]);
        return (int)$s->fetchColumn();
    }

    public function upsertSmsNumber(array $n): int
    {
        $digits = Util::nsNumber((string)($n['number'] ?? ''));
        if ($digits === null || $digits === '') return 0;
        $e164 = '+' . $digits;
        $domainName = (string)($n['domain'] ?? '');
        $domainId = null;
        if ($domainName !== '') {
            $s = $this->pdo()->prepare("SELECT id FROM ns_domains WHERE domain=?");
            $s->execute([$domainName]);
            $domainId = $s->fetchColumn() ?: null;
            if (!$domainId) $domainId = $this->upsertDomain($domainName);
        }
        $dest = (string)($n['dest'] ?? '');
        $nsUserId = ($domainId && $dest !== '') ? $this->nsUserIdForDest((int)$domainId, $dest) : null;
        $mmsCapable = filter_var($n['mms-capable'] ?? $n['mms_capable'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $groupCapable = filter_var($n['group-mms-capable'] ?? $n['group_mms_capable'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $this->pdo()->prepare(
            "INSERT INTO sms_numbers(number_e164, domain_id, ns_user_id, carrier, application, dest, mms_capable, group_mms_capable)
             VALUES(?,?,?,?,?,?,?,?)
             ON CONFLICT(domain_id, number_e164) DO UPDATE SET carrier=excluded.carrier, application=excluded.application,
               dest=excluded.dest, ns_user_id=COALESCE(excluded.ns_user_id, sms_numbers.ns_user_id),
               mms_capable=excluded.mms_capable, group_mms_capable=excluded.group_mms_capable, updated_at=datetime('now')"
        )->execute([$e164, $domainId, $nsUserId, (string)($n['carrier'] ?? ''), (string)($n['application'] ?? ''), $dest, $mmsCapable, $groupCapable]);
        $s = $this->pdo()->prepare("SELECT id FROM sms_numbers WHERE domain_id IS ? AND number_e164=?");
        $s->execute([$domainId, $e164]);
        $id = $s->fetchColumn();
        if (!$id) {
            $s = $this->pdo()->prepare("SELECT id FROM sms_numbers WHERE number_e164=? ORDER BY id LIMIT 1");
            $s->execute([$e164]);
            $id = $s->fetchColumn();
        }
        return (int)($id ?: 0);
    }

    public function findSmsNumberByDigits(string $digits, ?int $domainId = null): ?array
    {
        $e164 = '+' . ltrim($digits, '+');
        if ($domainId) {
            $s = $this->pdo()->prepare("SELECT * FROM sms_numbers WHERE number_e164=? AND domain_id=?");
            $s->execute([$e164, $domainId]);
            $r = $s->fetch();
            if ($r) return $r;
        }
        $s = $this->pdo()->prepare("SELECT * FROM sms_numbers WHERE number_e164=? ORDER BY id LIMIT 1");
        $s->execute([$e164]);
        $r = $s->fetch();
        return $r ?: null;
    }

    /** Create a local number row discovered from a session (admin assigns it later). */
    public function ensureSmsNumber(string $digits, ?int $domainId, ?int $nsUserId): array
    {
        $found = $this->findSmsNumberByDigits($digits, $domainId);
        if ($found) return $found;
        $e164 = '+' . ltrim($digits, '+');
        $this->pdo()->prepare(
            "INSERT INTO sms_numbers(number_e164, domain_id, ns_user_id) VALUES(?,?,?)"
        )->execute([$e164, $domainId, $nsUserId]);
        $id = (int)$this->pdo()->lastInsertId();
        return $this->pdo()->query("SELECT * FROM sms_numbers WHERE id={$id}")->fetch();
    }

    // ---------- Threads ----------
    /**
     * Full thread sync for one NS user: sessions, then every message.
     * history_complete is only set when the message fetch ran to exhaustion
     * without hitting the page cap — otherwise the UI keeps showing
     * "still loading history" instead of pretending the thread is complete.
     */
    public function syncNsUser(int $nsUserId, bool $fetchMessages = true): array
    {
        $s = $this->pdo()->prepare(
            "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=?"
        );
        $s->execute([$nsUserId]);
        $nsUser = $s->fetch();
        if (!$nsUser) throw new RuntimeException('NS user not found.');
        $pageSize = (int)($this->app->config['sync']['backfill_page_size'] ?? 100);
        $maxPages = (int)($this->app->config['sync']['backfill_max_pages'] ?? 50);
        $sessions = $this->ns->listMessageSessionsAll($nsUser['domain_name'], $nsUser['ns_user'], $pageSize, $maxPages);
        $stats = ['sessions' => 0, 'messages' => 0, 'incomplete' => 0];
        foreach ($sessions as $sess) {
            if (!is_array($sess)) continue;
            $sessionId = (string)($sess['messagesession-id'] ?? '');
            $smsDigits = Util::nsNumber((string)($sess['messagesession-sms-number'] ?? ''));
            if ($sessionId === '' || $smsDigits === null || $smsDigits === '') continue; // chat-only session
            $remoteRaw = (string)($sess['messagesession-remote'] ?? '');
            $remoteDigits = Util::nsNumber(explode(',', $remoteRaw)[0]);
            if ($remoteDigits === null || $remoteDigits === '') continue;
            $remoteE164 = '+' . $remoteDigits;
            $number = $this->ensureSmsNumber($smsDigits, (int)$nsUser['domain_id'], (int)$nsUser['id']);
            $convId = $this->store->findOrCreateConversation((int)$number['id'], $remoteE164);
            $this->store->linkNsSession($convId, (int)$nsUser['domain_id'], (int)$nsUser['id'], $sessionId, true);
            $stats['sessions']++;
            if ($fetchMessages) {
                $r = $this->syncSessionMessages($convId, $nsUser, $sessionId, (int)$number['id'], $remoteE164);
                $stats['messages'] += $r['messages'];
                if (!$r['complete']) $stats['incomplete']++;
            }
        }
        return $stats;
    }

    public function syncSessionByLink(int $linkId): array
    {
        $s = $this->pdo()->prepare(
            "SELECT l.*, c.sms_number_id, c.remote_number, nd.domain AS domain_name, nu.ns_user
             FROM conversation_ns_sessions l
             JOIN conversations c ON c.id=l.conversation_id
             LEFT JOIN ns_domains nd ON nd.id=l.domain_id
             LEFT JOIN ns_users nu ON nu.id=l.ns_user_id
             WHERE l.id=?"
        );
        $s->execute([$linkId]);
        $link = $s->fetch();
        if (!$link || empty($link['domain_name']) || empty($link['ns_user'])) return ['messages' => 0, 'complete' => false];
        $nsUser = ['id' => $link['ns_user_id'], 'domain_id' => $link['domain_id'], 'domain_name' => $link['domain_name'], 'ns_user' => $link['ns_user']];
        return $this->syncSessionMessages((int)$link['conversation_id'], $nsUser, (string)$link['ns_session_id'], (int)$link['sms_number_id'], (string)$link['remote_number']);
    }

    public function syncSessionMessages(int $conversationId, array $nsUser, string $sessionId, int $smsNumberId, string $remoteE164): array
    {
        $pageSize = (int)($this->app->config['sync']['backfill_page_size'] ?? 100);
        $maxPages = (int)($this->app->config['sync']['backfill_max_pages'] ?? 50);
        $messages = $this->ns->listMessagesAll($nsUser['domain_name'], $nsUser['ns_user'], $sessionId, $pageSize, $maxPages);
        $count = 0;
        foreach ($messages as $m) {
            if (is_array($m)) { $this->store->upsertNsMessage($conversationId, $m, $smsNumberId, $remoteE164, (int)$nsUser['id']); $count++; }
        }
        $hitCap = count($messages) >= $pageSize * $maxPages;
        if (!$hitCap) {
            $this->pdo()->prepare("UPDATE conversations SET history_complete=1 WHERE id=?")->execute([$conversationId]);
        }
        return ['messages' => $count, 'complete' => !$hitCap];
    }

    /** Reconciliation: cheap session pass for every assigned NS user (+ full fetch when changed). */
    public function reconcileAll(): array
    {
        $rows = $this->pdo()->query(
            "SELECT DISTINCT nu.id FROM ns_users nu
             JOIN sms_numbers sn ON sn.ns_user_id=nu.id
             JOIN user_sms_numbers usn ON usn.sms_number_id=sn.id"
        )->fetchAll();
        $total = ['users' => 0, 'sessions' => 0, 'messages' => 0, 'incomplete' => 0];
        foreach ($rows as $r) {
            try {
                $st = $this->syncNsUser((int)$r['id'], true);
                $total['users']++;
                $total['sessions'] += $st['sessions'];
                $total['messages'] += $st['messages'];
                $total['incomplete'] += $st['incomplete'];
            } catch (Throwable $e) {
                $this->app->logger->log('error', null, 'reconcile', 'A reconciliation sync failed for one account.', $e, ['ns_user_id' => $r['id']]);
            }
        }
        return $total;
    }

    // ---------- Contacts (two-way) ----------
    public static function nsContactPayload(array $c): array
    {
        // Field names per documented Contact schema.
        return [
            'name-first-name' => (string)($c['first_name'] ?? ''),
            'name-middle-name' => '',
            'name-last-name' => (string)($c['last_name'] ?? ''),
            'email' => (string)($c['email'] ?? ''),
            'company' => (string)($c['company'] ?? ''),
            'phonenumber-work' => (string)($c['phone_work'] ?? ''),
            'phonenumber-cell' => Util::nsNumber((string)($c['phone_cell'] ?? '')) ?? '',
            'phonenumber-fax' => (string)($c['phone_fax'] ?? ''),
            'phonenumber-home' => (string)($c['phone_home'] ?? ''),
            'tags' => (string)($c['tags'] ?? ''),
        ];
    }

    public function pushContact(int $contactId): array
    {
        $s = $this->pdo()->prepare("SELECT * FROM contacts WHERE id=?");
        $s->execute([$contactId]);
        $c = $s->fetch();
        if (!$c) return ['ok' => false, 'error' => 'Contact not found.'];
        if ($c['deleted_at'] !== null) {
            if ($c['ns_contact_id']) $this->nsDeleteContact($c);
            return ['ok' => true];
        }
        $payload = self::nsContactPayload($c);
        if ($c['scope'] === 'shared') {
            $dom = $this->pdo()->query("SELECT domain FROM ns_domains WHERE id=" . (int)$c['domain_id'])->fetchColumn();
            if (!$dom) return ['ok' => false, 'error' => 'This shared contact needs a domain first.'];
            if ($c['ns_contact_id']) {
                $this->ns->updateDomainContact($dom, $c['ns_contact_id'], $payload);
            } else {
                $resp = $this->ns->createDomainContact($dom, $payload);
                $this->adoptNsContactId($contactId, $resp);
            }
        } else {
            $target = $this->resolvePersonalSyncTarget($c);
            if (!$target) return ['ok' => false, 'error' => 'No NetSapiens account is linked yet, so this contact is saved here only.'];
            if ($c['ns_contact_id']) {
                $this->ns->updateUserContact($target['domain_name'], $target['ns_user'], $c['ns_contact_id'], $payload);
            } else {
                $resp = $this->ns->createUserContact($target['domain_name'], $target['ns_user'], $payload);
                $this->adoptNsContactId($contactId, $resp);
            }
        }
        $this->pdo()->prepare("UPDATE contacts SET last_synced_at=datetime('now') WHERE id=?")->execute([$contactId]);
        return ['ok' => true];
    }

    private function adoptNsContactId(int $contactId, mixed $resp): void
    {
        $id = null;
        if (is_array($resp)) {
            $id = $resp['unique-id'] ?? $resp['unique_id'] ?? $resp['id'] ?? null;
        }
        if ($id !== null && $id !== '') {
            $this->pdo()->prepare("UPDATE contacts SET ns_contact_id=? WHERE id=?")->execute([(string)$id, $contactId]);
        }
    }

    private function nsDeleteContact(array $c): void
    {
        if ($c['scope'] === 'shared') {
            $dom = $this->pdo()->query("SELECT domain FROM ns_domains WHERE id=" . (int)$c['domain_id'])->fetchColumn();
            if ($dom) $this->ns->deleteDomainContact($dom, $c['ns_contact_id']);
        } elseif ($c['ns_user_id']) {
            $t = $this->pdo()->query("SELECT nu.ns_user, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=" . (int)$c['ns_user_id'])->fetch();
            if ($t) $this->ns->deleteUserContact($t['domain_name'], $t['ns_user'], $c['ns_contact_id']);
        }
    }

    public function resolvePersonalSyncTarget(array $contact): ?array
    {
        if (!empty($contact['ns_user_id'])) {
            $t = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id WHERE nu.id=?"
            );
            $t->execute([$contact['ns_user_id']]);
            $r = $t->fetch();
            if ($r) return $r;
        }
        if (!empty($contact['app_user_id'])) {
            $t = $this->pdo()->prepare(
                "SELECT nu.*, nd.domain AS domain_name FROM ns_users nu JOIN ns_domains nd ON nd.id=nu.domain_id
                 JOIN user_ns_users unu ON unu.ns_user_id=nu.id WHERE unu.app_user_id=? ORDER BY nu.id LIMIT 1"
            );
            $t->execute([$contact['app_user_id']]);
            $r = $t->fetch();
            if ($r) return $r;
        }
        return null;
    }

    /** Pull NS contacts into local rows (personal + shared). Last-write-wins by NS timestamp. */
    public function pullContacts(): array
    {
        $stats = ['personal' => 0, 'shared' => 0];
        // Shared (domain) contacts
        foreach ($this->pdo()->query("SELECT * FROM ns_domains ORDER BY id LIMIT 200")->fetchAll() as $dom) {
            try {
                foreach ($this->ns->listDomainContacts($dom['domain']) as $nc) {
                    if (is_array($nc)) { if ($this->upsertPulledContact($nc, 'shared', null, (int)$dom['id'], null)) $stats['shared']++; }
                }
            } catch (Throwable $e) {
                $this->app->logger->log('error', null, 'contacts_pull_shared', 'Could not pull shared contacts.', $e, ['domain' => $dom['domain']]);
            }
        }
        // Personal contacts for each linked NS user that belongs to at least one login.
        $rows = $this->pdo()->query(
            "SELECT nu.*, nd.domain AS domain_name, unu.app_user_id FROM ns_users nu
             JOIN ns_domains nd ON nd.id=nu.domain_id JOIN user_ns_users unu ON unu.ns_user_id=nu.id"
        )->fetchAll();
        foreach ($rows as $nu) {
            try {
                foreach ($this->ns->listUserContacts($nu['domain_name'], $nu['ns_user']) as $nc) {
                    if (is_array($nc)) { if ($this->upsertPulledContact($nc, 'personal', (int)$nu['app_user_id'], null, (int)$nu['id'])) $stats['personal']++; }
                }
            } catch (Throwable $e) {
                $this->app->logger->log('error', null, 'contacts_pull_personal', 'Could not pull personal contacts.', $e, ['ns_user_id' => $nu['id']]);
            }
        }
        return $stats;
    }

    private function upsertPulledContact(array $nc, string $scope, ?int $appUserId, ?int $domainId, ?int $nsUserId): bool
    {
        $nsId = (string)($nc['unique-id'] ?? $nc['unique_id'] ?? $nc['id'] ?? '');
        if ($nsId === '') return false;
        $cellRaw = (string)($nc['phonenumber-cell'] ?? '');
        $cell = Util::toE164(Util::nsNumber($cellRaw) ? '+' . Util::nsNumber($cellRaw) : null) ?? $cellRaw;
        $created = Util::normalizeTimestamp((string)($nc['created-datetime'] ?? $nc['created_datetime'] ?? '')) ?? Util::nowUtc();
        $s = $this->pdo()->prepare("SELECT * FROM contacts WHERE ns_contact_id=? AND scope=?");
        $s->execute([$nsId, $scope]);
        $existing = $s->fetch();
        if ($existing && $existing['last_synced_at'] && strtotime($created) <= strtotime($existing['last_synced_at']) && $existing['deleted_at'] === null) {
            // Local write is newer; skip (push handles propagation).
            return false;
        }
        $fields = [
            'first_name' => (string)($nc['name-first-name'] ?? ''),
            'last_name' => (string)($nc['name-last-name'] ?? ''),
            'company' => (string)($nc['company'] ?? ''),
            'email' => (string)($nc['email'] ?? ''),
            'phone_cell' => $cell,
            'phone_work' => (string)($nc['phonenumber-work'] ?? ''),
            'phone_home' => (string)($nc['phonenumber-home'] ?? ''),
            'phone_fax' => (string)($nc['phonenumber-fax'] ?? ''),
            'tags' => (string)($nc['tags'] ?? ''),
        ];
        if ($existing) {
            $set = implode(', ', array_map(fn($k) => "$k=?", array_keys($fields)));
            $this->pdo()->prepare("UPDATE contacts SET $set, last_synced_at=datetime('now'), deleted_at=NULL WHERE id=?")
                ->execute([...array_values($fields), $existing['id']]);
        } else {
            $this->pdo()->prepare(
                "INSERT INTO contacts(scope, app_user_id, domain_id, ns_kind, ns_contact_id, ns_user_id, first_name, last_name, company, email, phone_cell, phone_work, phone_home, phone_fax, tags, last_synced_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,datetime('now'))"
            )->execute([
                $scope, $appUserId, $domainId, $scope === 'shared' ? 'domain' : 'user', $nsId, $nsUserId,
                $fields['first_name'], $fields['last_name'], $fields['company'], $fields['email'],
                $fields['phone_cell'], $fields['phone_work'], $fields['phone_home'], $fields['phone_fax'], $fields['tags'],
            ]);
        }
        return true;
    }

    // ---------- Subscriptions ----------
    public function subscriptionPostUrl(): string
    {
        return $this->app->webhookUrl();
    }

    public function ensureSubscriptions(): array
    {
        $postUrl = $this->subscriptionPostUrl();
        $scope = (string)($this->app->config['ns']['subscription_scope'] ?? 'per_domain');
        $expires = gmdate('Y-m-d H:i:s', time() + (int)($this->app->config['ns']['subscription_expires_days'] ?? 3650) * 86400);
        $targets = [];
        if ($scope === 'all') {
            $targets[] = ['domain' => '*', 'user' => '*', 'reseller' => '*'];
        } else {
            foreach ($this->pdo()->query("SELECT domain FROM ns_domains ORDER BY id LIMIT 200")->fetchAll() as $d) {
                $targets[] = ['domain' => $d['domain'], 'user' => '*', 'reseller' => '*'];
            }
            if (!$targets) $targets[] = ['domain' => '*', 'user' => '*', 'reseller' => '*'];
        }
        $results = [];
        foreach (['message', 'messagesession'] as $model) {
            foreach ($targets as $t) {
                $payload = [
                    'model' => $model,
                    'post-url' => $postUrl,
                    'domain' => $t['domain'],
                    'user' => $t['user'],
                    'reseller' => $t['reseller'],
                    'subscription-geo-support' => 'yes',
                    'subscription-expires-datetime' => $expires,
                ];
                try {
                    $resp = $this->ns->createSubscription($payload);
                    $this->recordSubscription($model, $t, $postUrl, is_array($resp) ? $resp : []);
                    $results[] = ['model' => $model, 'domain' => $t['domain'], 'status' => 'created'];
                } catch (NsApiException $e) {
                    if ($e->status === 409) {
                        $this->adoptExistingSubscription($model, $t, $postUrl);
                        $results[] = ['model' => $model, 'domain' => $t['domain'], 'status' => 'already exists (adopted)'];
                    } else {
                        $this->app->logger->log('error', null, 'subscription_create', 'Could not create a webhook subscription.', $e, ['model' => $model, 'domain' => $t['domain']]);
                        $results[] = ['model' => $model, 'domain' => $t['domain'], 'status' => 'failed', 'detail' => $e->getMessage()];
                    }
                }
            }
        }
        return $results;
    }

    private function recordSubscription(string $model, array $target, string $postUrl, array $resp): void
    {
        $this->pdo()->prepare(
            "INSERT INTO subscriptions(ns_subscription_id, model, domain_filter, user_filter, reseller_filter, post_url, status, expires_at, extra, last_checked_at)
             VALUES(?,?,?,?,?,?,?,?,?,datetime('now'))
             ON CONFLICT(model, domain_filter, user_filter, post_url) DO UPDATE SET
               ns_subscription_id=excluded.ns_subscription_id, status=excluded.status, expires_at=excluded.expires_at,
               extra=excluded.extra, last_checked_at=datetime('now'), updated_at=datetime('now')"
        )->execute([
            isset($resp['id']) ? (string)$resp['id'] : null, $model, $target['domain'], $target['user'], $target['reseller'],
            $postUrl, (string)($resp['status'] ?? ''), Util::normalizeTimestamp((string)($resp['subscription-expires-datetime'] ?? '')),
            (string)json_encode(Util::redact($resp)),
        ]);
    }

    private function adoptExistingSubscription(string $model, array $target, string $postUrl): void
    {
        try {
            foreach ($this->ns->listSubscriptions() as $sub) {
                if (!is_array($sub)) continue;
                if (($sub['model'] ?? '') === $model && (($sub['post-url'] ?? '') === $postUrl)
                    && (($sub['domain'] ?? '*') === $target['domain'] || $target['domain'] === '*')) {
                    $this->recordSubscription($model, ['domain' => (string)($sub['domain'] ?? $target['domain']), 'user' => (string)($sub['user'] ?? '*'), 'reseller' => (string)($sub['reseller'] ?? '*')], $postUrl, $sub);
                    return;
                }
            }
        } catch (Throwable) { /* recorded on next check */ }
        $this->recordSubscription($model, $target, $postUrl, ['status' => 'exists']);
    }

    /** Check all subscriptions against NS; renew those expiring soon (update, else recreate). */
    public function checkAndRenewSubscriptions(): array
    {
        $subs = $this->ns->listSubscriptions();
        $byKey = [];
        foreach ($subs as $s) {
            if (is_array($s) && isset($s['id'])) $byKey[(string)$s['id']] = $s;
        }
        $results = [];
        $locals = $this->pdo()->query("SELECT * FROM subscriptions ORDER BY id")->fetchAll();
        $renewBefore = (int)($this->app->config['ns']['subscription_renew_before_days'] ?? 30);
        foreach ($locals as $loc) {
            $nsSub = $loc['ns_subscription_id'] ? ($byKey[(string)$loc['ns_subscription_id']] ?? null) : null;
            if ($nsSub) {
                $this->recordSubscription($loc['model'], ['domain' => $loc['domain_filter'], 'user' => $loc['user_filter'], 'reseller' => $loc['reseller_filter']], $loc['post_url'], $nsSub);
            }
            $expires = $loc['expires_at'] ?? ($nsSub['subscription-expires-datetime'] ?? null);
            $needsRenew = !$nsSub;
            if ($expires && strtotime((string)$expires) < time() + $renewBefore * 86400) $needsRenew = true;
            if (!$needsRenew) {
                $results[] = ['id' => $loc['id'], 'model' => $loc['model'], 'action' => 'ok'];
                continue;
            }
            $newExpiry = gmdate('Y-m-d H:i:s', time() + (int)($this->app->config['ns']['subscription_expires_days'] ?? 3650) * 86400);
            $renewed = false;
            if ($nsSub) {
                try {
                    $resp = $this->ns->updateSubscription((string)$loc['ns_subscription_id'], [
                        'post-url' => $loc['post_url'], 'model' => $loc['model'],
                        'domain' => $loc['domain_filter'], 'user' => $loc['user_filter'],
                        'subscription-expires-datetime' => $newExpiry,
                    ]);
                    $this->recordSubscription($loc['model'], $loc, $loc['post_url'], is_array($resp) ? $resp : $nsSub);
                    $renewed = true;
                } catch (Throwable $e) {
                    $this->app->logger->log('error', null, 'subscription_update', 'Subscription update failed; recreating instead.', $e, ['id' => $loc['id']]);
                }
            }
            if (!$renewed) {
                if ($nsSub) { try { $this->ns->deleteSubscription((string)$nsSub['id']); } catch (Throwable) {} }
                try {
                    $resp = $this->ns->createSubscription([
                        'model' => $loc['model'], 'post-url' => $loc['post_url'],
                        'domain' => $loc['domain_filter'], 'user' => $loc['user_filter'],
                        'reseller' => $loc['reseller_filter'], 'subscription-geo-support' => 'yes',
                        'subscription-expires-datetime' => $newExpiry,
                    ]);
                    $this->recordSubscription($loc['model'], $loc, $loc['post_url'], is_array($resp) ? $resp : []);
                    $renewed = true;
                } catch (NsApiException $e) {
                    if ($e->status === 409) $renewed = true; // still there; refreshed on next check
                    else $this->app->logger->log('error', null, 'subscription_renew', 'Subscription renewal failed.', $e, ['id' => $loc['id']]);
                }
            }
            $results[] = ['id' => $loc['id'], 'model' => $loc['model'], 'action' => $renewed ? 'renewed' : 'failed'];
        }
        $this->pdo()->exec("UPDATE subscriptions SET last_checked_at=datetime('now')");
        return $results;
    }
}
