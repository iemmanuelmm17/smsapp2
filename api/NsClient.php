<?php
declare(strict_types=1);

/**
 * Typed NetSapiens API v2 client.
 *
 * - One place for all API calls; Bearer API key from config.
 * - Timeouts on every call; exponential-backoff retries ONLY for idempotent
 *   GETs (and subscription reads). Sends/subscription-creates are never
 *   blindly retried — a timeout can mean NetSapiens already accepted it.
 * - Errors throw NsApiException with a redacted detail for the error log;
 *   users only ever see friendly text produced by callers.
 * - Transport is injectable so tests can run against a fake NetSapiens.
 *
 * Uncertain behaviours (new-session strategy, empty MMS message, webhook
 * payload shape, status vocabulary, MMS limits) are isolated in
 * `adapterNotes()` and config switches — confirm with the Test Tools.
 */
final class NsApiException extends Exception
{
    public function __construct(string $message, public int $status = 0, public mixed $responseBody = null)
    {
        parent::__construct($message);
    }
}

final class NsClient
{
    /** @var callable(string,string,?array,array):array{status:int,body:mixed,raw:string} */
    private $transport;
    private string $baseUrl;
    private string $apiKey;

    /** @param callable|null $transport fn(method, path, ?jsonBody, query): [status, body, raw] */
    public function __construct(private array $nsConfig, ?callable $transport = null)
    {
        $server = trim($nsConfig['server'] ?? '');
        $this->baseUrl = $server !== '' ? 'https://' . $server . '/ns-api/v2' : '';
        $this->apiKey = $nsConfig['api_key'] ?? '';
        $this->transport = $transport ?? fn($m, $p, $q, $b) => $this->curlTransport($m, $p, $q, $b);
    }

    public static function adapterNotes(): array
    {
        return [
            'new_session_strategy' => 'generated_id posts to messagesessions/{generated >=32 chars}/messages; start_endpoint posts the first message to /messages.',
            'mms_empty_message' => 'Docs mark message required on MMS (example sends "media"). Mode "empty" sends ""; "placeholder" sends config text.',
            'message_status' => 'Only explicit delivered/sent/read map to Delivered in the UI; "sending" from examples maps to neutral Sending.',
            'direction' => 'Docs: direction "orig" = inbound, "term" = outbound. Heuristic fallback infers from from-number when direction is empty.',
            'pagination' => 'Only limit is documented for messages; client pages with start until a short/repeated page.',
            'inbound_mms_binary' => 'Message GET documents media-type/size only; binary is stored locally only if a data-like field is present.',
        ];
    }

    private function curlTransport(string $method, string $path, ?array $query, ?array $body): array
    {
        $url = $this->baseUrl . $path;
        if ($query) $url .= '?' . http_build_query($query);
        $timeout = (int)($this->nsConfig['timeout_seconds'] ?? 20);
        $connect = (int)($this->nsConfig['connect_timeout_seconds'] ?? 8);
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connect,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            }
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new NsApiException('Network error reaching NetSapiens: ' . $err, 0);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);
        return ['status' => $status, 'body' => $decoded ?? $raw, 'raw' => $raw];
    }

    /**
     * @param bool $expectAccepted for sends: accept 200/202 as success
     */
    public function request(string $method, string $path, ?array $query = null, ?array $body = null, bool $idempotent = false): mixed
    {
        if ($this->baseUrl === '' && !isset($this->nsConfig['_test_mode'])) {
            throw new NsApiException('NetSapiens server is not configured (NS_SERVER).', 0);
        }
        $attempts = $idempotent ? max(1, (int)($this->nsConfig['get_retries'] ?? 3)) : 1;
        $last = null;
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $res = ($this->transport)($method, $path, $query, $body);
            } catch (NsApiException $e) {
                $last = $e;
                if ($i + 1 < $attempts) { usleep((int)(250000 * (2 ** $i))); continue; }
                throw $e;
            }
            $status = (int)($res['status'] ?? 0);
            if ($status >= 200 && $status < 300) return $res['body'];
            $last = new NsApiException("NetSapiens returned HTTP {$status} for {$method} {$path}", $status, $res['body'] ?? $res['raw'] ?? null);
            // Retry only transient idempotent failures.
            if ($idempotent && in_array($status, [429, 500, 502, 503, 504], true) && $i + 1 < $attempts) {
                usleep((int)(250000 * (2 ** $i)));
                continue;
            }
            throw $last;
        }
        throw $last ?? new NsApiException('Request failed.', 0);
    }

    private static function enc(string $v): string
    {
        return rawurlencode($v);
    }

    // ---------- Reference data ----------
    public function listDomains(): array
    {
        $r = $this->request('GET', '/domains', null, null, true);
        return is_array($r) ? $r : [];
    }

    /** Connection check uses a documented, cheap endpoint. */
    public function checkConnection(): array
    {
        $r = $this->request('GET', '/domains', ['limit' => 1], null, true);
        return ['ok' => true, 'sample' => is_array($r) ? array_slice($r, 0, 1) : $r];
    }

    public function listUsers(string $domain): array
    {
        $r = $this->request('GET', '/domains/' . self::enc($domain) . '/users', null, null, true);
        return is_array($r) ? $r : [];
    }

    public function getUser(string $domain, string $user): mixed
    {
        return $this->request('GET', '/domains/' . self::enc($domain) . '/users/' . self::enc($user), null, null, true);
    }

    public function listSmsNumbersSystem(): array
    {
        $r = $this->request('GET', '/smsnumbers', null, null, true);
        return is_array($r) ? $r : [];
    }

    public function listSmsNumbersForDomain(string $domain): array
    {
        $r = $this->request('GET', '/domains/' . self::enc($domain) . '/smsnumbers', null, null, true);
        return is_array($r) ? $r : [];
    }

    public function listSmsNumbersForUser(string $domain, string $user): array
    {
        $r = $this->request('GET', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/smsnumbers', null, null, true);
        return is_array($r) ? $r : [];
    }

    // ---------- Messages ----------
    /** All pages: pages with limit/start until short or repeated page. */
    public function listMessageSessionsAll(string $domain, string $user, int $pageSize = 100, int $maxPages = 50): array
    {
        return $this->page('/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/messagesessions', $pageSize, $maxPages);
    }

    public function listMessagesAll(string $domain, string $user, string $sessionId, int $pageSize = 100, int $maxPages = 50): array
    {
        return $this->page('/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/messagesessions/' . self::enc($sessionId) . '/messages', $pageSize, $maxPages);
    }

    private function page(string $path, int $pageSize, int $maxPages): array
    {
        $out = [];
        $seenFirstIds = [];
        for ($p = 0; $p < $maxPages; $p++) {
            $rows = $this->request('GET', $path, ['limit' => $pageSize, 'start' => $p * $pageSize], null, true);
            if (!is_array($rows) || $rows === []) break;
            $firstId = (string)($rows[0]['messagesession-id'] ?? $rows[0]['id'] ?? '');
            if ($firstId !== '' && isset($seenFirstIds[$firstId])) break; // start ignored by server
            if ($firstId !== '') $seenFirstIds[$firstId] = true;
            foreach ($rows as $row) if (is_array($row)) $out[] = $row;
            if (count($rows) < $pageSize) break;
        }
        return $out;
    }

    /**
     * Send one message. $destinationE164/phone digits are converted here to
     * the digits-only format NetSapiens documents ("18585551234").
     * Returns the decoded 202 body. Throws NsApiException on failure.
     * NEVER auto-retried.
     */
    public function sendMessage(
        string $domain, string $user, string $sessionId,
        string $type, string $message, string|array $destination,
        ?string $fromNumberE164 = null,
        ?string $dataBase64 = null, ?string $mimeType = null, ?int $size = null,
    ): mixed {
        $dest = is_array($destination)
            ? array_values(array_map(fn($d) => Util::nsNumber((string)$d), $destination))
            : Util::nsNumber($destination);
        $body = [
            'type' => $type,
            'message' => $message,
            'destination' => $dest,
        ];
        if ($fromNumberE164 !== null && $fromNumberE164 !== '') {
            $body['from-number'] = Util::nsNumber($fromNumberE164);
        }
        if ($dataBase64 !== null) $body['data'] = $dataBase64;
        if ($mimeType !== null) $body['mime-type'] = $mimeType;
        if ($size !== null) $body['size'] = $size;

        $strategy = $this->nsConfig['new_session_strategy'] ?? 'generated_id';
        if ($strategy === 'start_endpoint' && $sessionId === '') {
            return $this->request('POST', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/messages', null, $body, false);
        }
        if ($sessionId === '') $sessionId = Util::newSessionId();
        return $this->request('POST', '/domains/' . self::enc($domain) . '/users/' . self::enc($user)
            . '/messagesessions/' . self::enc($sessionId) . '/messages', null, $body, false);
    }

    /** Message text for MMS honoring the configured empty-message strategy. */
    public function mmsMessageText(string $userText): string
    {
        if ($userText !== '') return $userText;
        $mode = $this->nsConfig['mms_empty_message_mode'] ?? 'empty';
        return $mode === 'placeholder' ? (string)($this->nsConfig['mms_placeholder_text'] ?? 'media') : '';
    }

    // ---------- Subscriptions ----------
    public function listSubscriptions(): array
    {
        $r = $this->request('GET', '/subscriptions', null, null, true);
        return is_array($r) ? $r : [];
    }

    /** Throws NsApiException with status 409 when a matching subscription exists. */
    public function createSubscription(array $payload): mixed
    {
        return $this->request('POST', '/subscriptions', null, $payload, false);
    }

    public function updateSubscription(string $id, array $payload): mixed
    {
        return $this->request('PUT', '/subscriptions/' . self::enc($id), null, $payload, false);
    }

    public function deleteSubscription(string $id): mixed
    {
        return $this->request('DELETE', '/subscriptions/' . self::enc($id), null, null, false);
    }

    // ---------- Contacts ----------
    public function listUserContacts(string $domain, string $user): array
    {
        $r = $this->request('GET', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/contacts', null, null, true);
        return is_array($r) ? $r : [];
    }

    public function createUserContact(string $domain, string $user, array $contact): mixed
    {
        return $this->request('POST', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/contacts', null, $contact, false);
    }

    public function updateUserContact(string $domain, string $user, string $id, array $contact): mixed
    {
        return $this->request('PUT', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/contacts/' . self::enc($id), null, $contact, false);
    }

    public function deleteUserContact(string $domain, string $user, string $id): mixed
    {
        return $this->request('DELETE', '/domains/' . self::enc($domain) . '/users/' . self::enc($user) . '/contacts/' . self::enc($id), null, null, false);
    }

    public function listDomainContacts(string $domain): array
    {
        $r = $this->request('GET', '/domains/' . self::enc($domain) . '/contacts', null, null, true);
        return is_array($r) ? $r : [];
    }

    public function createDomainContact(string $domain, array $contact): mixed
    {
        return $this->request('POST', '/domains/' . self::enc($domain) . '/contacts', null, $contact, false);
    }

    public function updateDomainContact(string $domain, string $id, array $contact): mixed
    {
        return $this->request('PUT', '/domains/' . self::enc($domain) . '/contacts/' . self::enc($id), null, $contact, false);
    }

    public function deleteDomainContact(string $domain, string $id): mixed
    {
        return $this->request('DELETE', '/domains/' . self::enc($domain) . '/contacts/' . self::enc($id), null, null, false);
    }
}
