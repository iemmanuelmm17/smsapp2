<?php
declare(strict_types=1);

require_once __DIR__ . '/Util.php';
require_once __DIR__ . '/Segments.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Logger.php';

/** Application bootstrap: .env + validated config + DB + auth + HTTP helpers. */
final class App
{
    public array $config;
    public Database $db;
    public PDO $pdo;
    public Logger $logger;
    private ?array $currentUser = null;
    private bool $authLoaded = false;
    private ?string $issuedSessionToken = null;

    public function __construct(array $configOverrides = [])
    {
        $this->config = self::loadConfig($configOverrides);
        $dbPath = $this->config['_env']['DB_PATH'] ?? 'data/app.sqlite';
        $this->db = new Database($dbPath);
        $this->pdo = $this->db->pdo;
        $this->logger = new Logger($this->pdo);
        // Merge DB app_settings overrides (admin-editable, non-secret keys).
        try {
            $rows = $this->pdo->query("SELECT key, value FROM app_settings")->fetchAll();
            foreach ($rows as $r) {
                $key = $r['key'];
                if (str_starts_with($key, 'feature.')) {
                    $this->config['features'][substr($key, 8)] = filter_var($r['value'], FILTER_VALIDATE_BOOLEAN);
                } elseif ($key === 'app_name') {
                    $this->config['app_name'] = $r['value'];
                }
            }
        } catch (Throwable) { /* DB not migrated yet */ }
    }

    public static function loadConfig(array $overrides = []): array
    {
        $root = dirname(__DIR__);
        $config = require $root . '/config/app.php';
        $env = [];
        $envFile = $root . '/.env';
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $env[trim($k)] = trim(trim($v), "\"'");
            }
        }
        foreach (['NS_SERVER','NS_API_KEY','WEBHOOK_SECRET','DB_PATH','PUBLIC_BASE_URL',
                  'INITIAL_ADMIN_EMAIL','INITIAL_ADMIN_NAME','INITIAL_ADMIN_PASSWORD',
                  'EMAIL_MODE','SMTP_HOST','SMTP_PORT','SMTP_USER','SMTP_PASS','SMTP_FROM',
                  'SMTP_FROM_NAME','SMTP_ENCRYPTION','MAIL_ADMIN_EMAIL','WORKER_INLINE_FALLBACK'] as $k) {
            if (isset($_ENV[$k]) && $_ENV[$k] !== '') $env[$k] = $_ENV[$k];
            elseif (getenv($k) !== false && getenv($k) !== '') $env[$k] = getenv($k);
        }
        $config['_env'] = $env;
        $config['public_base_url'] = rtrim($env['PUBLIC_BASE_URL'] ?? '', '/');
        $config['ns']['server'] = $env['NS_SERVER'] ?? '';
        $config['ns']['api_key'] = $env['NS_API_KEY'] ?? '';
        $config['webhook_secret'] = $env['WEBHOOK_SECRET'] ?? '';
        if (isset($env['FEATURE_BULK'])) $config['features']['bulk'] = filter_var($env['FEATURE_BULK'], FILTER_VALIDATE_BOOLEAN);
        $config['worker_inline_fallback'] = filter_var($env['WORKER_INLINE_FALLBACK'] ?? 'true', FILTER_VALIDATE_BOOLEAN);
        $config['email']['mode'] = $env['EMAIL_MODE'] ?? $config['email']['mode'];
        foreach ($overrides as $k => $v) $config[$k] = $v;
        return $config;
    }

    /** Human-readable validation problems (shown on the setup screen, no secrets). */
    public function configProblems(): array
    {
        $problems = [];
        $env = $this->config['_env'];
        if (empty($env['NS_SERVER'])) $problems[] = 'NS_SERVER is not set in .env (your NetSapiens server host).';
        if (empty($env['NS_API_KEY'])) $problems[] = 'NS_API_KEY is not set in .env.';
        if (strlen($this->config['webhook_secret']) < 16) $problems[] = 'WEBHOOK_SECRET in .env should be at least 16 random characters.';
        if (empty($this->config['public_base_url'])) $problems[] = 'PUBLIC_BASE_URL is not set in .env — webhook subscriptions need it.';
        if (str_starts_with($this->config['public_base_url'], 'http://') && $this->config['public_base_url'] !== '') {
            $problems[] = 'PUBLIC_BASE_URL uses http:// — NetSapiens prefers HTTPS for webhook deliveries.';
        }
        return $problems;
    }

    public function baseUrl(): string
    {
        if (!empty($this->config['public_base_url'])) return $this->config['public_base_url'];
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        return $scheme . '://' . $host . ($dir === '/' ? '' : $dir);
    }

    public function webhookUrl(): string
    {
        return $this->baseUrl() . '/api/webhook/' . $this->config['webhook_secret'];
    }

    // ---------- HTTP helpers ----------
    public function json(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Test seams (null in production): allow CLI/harness tests to inject bodies. */
    public mixed $_testBody = null;
    public ?string $_testRaw = null;

    public function rawBody(): string
    {
        if ($this->_testRaw !== null) return $this->_testRaw;
        return (string)(file_get_contents('php://input') ?: '');
    }

    public function bodyJson(): array
    {
        if ($this->_testBody !== null) return is_array($this->_testBody) ? $this->_testBody : [];
        $raw = $this->rawBody();
        if ($raw === '') return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    public function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }

    // ---------- Auth / sessions ----------
    public function currentUser(): ?array
    {
        if ($this->authLoaded) return $this->currentUser;
        $this->authLoaded = true;
        $token = $_COOKIE['SMSAPP_SESSION'] ?? $this->issuedSessionToken ?? '';
        if ($token === '') return null;
        $stmt = $this->pdo->prepare(
            "SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.id = ? AND s.expires_at > datetime('now') AND u.is_active = 1"
        );
        $stmt->execute([hash('sha256', $token)]);
        $u = $stmt->fetch();
        $this->currentUser = $u ?: null;
        return $this->currentUser;
    }

    public function requireUser(): array
    {
        $u = $this->currentUser();
        if (!$u) {
            $this->json(['error' => 'Please sign in to continue.', 'code' => 'unauthorized'], 401);
            exit;
        }
        return $u;
    }

    public function requireAdmin(): array
    {
        $u = $this->requireUser();
        if ($u['role'] !== 'super_admin') {
            $this->json(['error' => 'Only administrators can do that.', 'code' => 'forbidden'], 403);
            exit;
        }
        return $u;
    }

    public function csrfToken(): string
    {
        $u = $this->currentUser();
        if (!$u) return '';
        // CSRF token derives from the session token (never sent as its own cookie).
        // issuedSessionToken covers the login request itself (cookie not yet present).
        return hash_hmac('sha256', 'csrf:' . $u['id'], $_COOKIE['SMSAPP_SESSION'] ?? $this->issuedSessionToken ?? '');
    }

    public function requireCsrf(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;
        $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($given === '' || !hash_equals($this->csrfToken(), $given)) {
            $this->json(['error' => 'Your session may have expired. Please refresh the page and try again.', 'code' => 'csrf'], 419);
            exit;
        }
    }

    public function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $lockMins = (int)$this->config['security']['login_lock_minutes'];
        $max = (int)$this->config['security']['login_max_attempts'];
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) c FROM login_attempts WHERE email=? AND success=0 AND attempted_at > datetime('now', ?)"
        );
        $stmt->execute([$email, '-' . $lockMins . ' minutes']);
        if ((int)$stmt->fetch()['c'] >= $max) {
            return ['ok' => false, 'error' => 'Too many failed sign-in attempts. Please wait a few minutes and try again.'];
        }
        $stmt = $this->pdo->prepare("SELECT * FROM users WHERE email=? AND is_active=1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $ok = $user && password_verify($password, $user['password_hash']);
        $this->pdo->prepare("INSERT INTO login_attempts(email, ip, success) VALUES(?,?,?)")
            ->execute([$email, $this->ip(), $ok ? 1 : 0]);
        if (!$ok) return ['ok' => false, 'error' => 'That email or password was not recognised. Please check and try again.'];

        $token = bin2hex(random_bytes(32));
        $hours = (int)$this->config['security']['session_lifetime_hours'];
        $this->pdo->prepare("INSERT INTO sessions(id, user_id, expires_at, ip, user_agent) VALUES(?,?,?,?,?)")
            ->execute([hash('sha256', $token), $user['id'], gmdate('Y-m-d H:i:s', time() + $hours * 3600), $this->ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)]);
        $secureCfg = $this->config['security']['cookie_secure'];
        $secure = $secureCfg === null
            ? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            : (bool)$secureCfg;
        setcookie('SMSAPP_SESSION', $token, [
            'expires' => time() + $hours * 3600, 'path' => $this->cookiePath(),
            'httponly' => true, 'samesite' => 'Lax', 'secure' => $secure,
        ]);
        $this->pdo->prepare("UPDATE users SET last_login_at=datetime('now') WHERE id=?")->execute([$user['id']]);
        $this->issuedSessionToken = $token;
        $this->currentUser = $user; $this->authLoaded = true;
        return ['ok' => true, 'user' => $user];
    }

    public function logout(): void
    {
        $token = $_COOKIE['SMSAPP_SESSION'] ?? '';
        if ($token !== '') {
            $this->pdo->prepare("DELETE FROM sessions WHERE id=?")->execute([hash('sha256', $token)]);
        }
        setcookie('SMSAPP_SESSION', '', ['expires' => 1, 'path' => $this->cookiePath(), 'httponly' => true, 'samesite' => 'Lax']);
        $this->currentUser = null; $this->authLoaded = false; $this->issuedSessionToken = null;
    }

    private function cookiePath(): string
    {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        return $dir === '' ? '/' : $dir;
    }

    // ---------- Permissions ----------
    public function isAdmin(array $user): bool { return $user['role'] === 'super_admin'; }

    /** SMS numbers visible to a login (all for admins). */
    public function visibleNumberIds(array $user): ?array
    {
        if ($this->isAdmin($user)) return null; // null = all
        $stmt = $this->pdo->prepare("SELECT sms_number_id FROM user_sms_numbers WHERE app_user_id=?");
        $stmt->execute([$user['id']]);
        return array_map('intval', array_column($stmt->fetchAll(), 'sms_number_id'));
    }

    public function canAccessNumber(array $user, int $smsNumberId): bool
    {
        if ($this->isAdmin($user)) return true;
        $ids = $this->visibleNumberIds($user);
        return in_array($smsNumberId, $ids ?? [], true);
    }

    public function canAccessConversation(array $user, int $conversationId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.sms_number_id FROM conversations c WHERE c.id=?"
        );
        $stmt->execute([$conversationId]);
        $row = $stmt->fetch();
        return $row && $this->canAccessNumber($user, (int)$row['sms_number_id']);
    }

    public function canUseNumber(array $user, int $smsNumberId): bool
    {
        return $this->canAccessNumber($user, $smsNumberId);
    }

    /** Friendly error response + structured log. Returns ref id for the user. */
    public function fail(string $action, string $friendly, Throwable|string|null $detail = null, int $status = 422, ?array $user = null): void
    {
        $ref = $this->logger->log('error', $user['id'] ?? ($this->currentUser()['id'] ?? null), $action, $friendly, $detail);
        $this->json(['error' => $friendly, 'ref' => $ref, 'code' => 'handled_error'], $status);
    }
}
