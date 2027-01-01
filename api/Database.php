<?php
declare(strict_types=1);

/** SQLite access + full schema creation (idempotent migrations). */
final class Database
{
    public PDO $pdo;
    public bool $ftsAvailable = false;

    public function __construct(string $path)
    {
        if ($path !== ':memory:' && !str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = dirname(__DIR__) . '/' . $path;
        }
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir)) mkdir($dir, 0775, true);
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode=WAL');
        $this->pdo->exec('PRAGMA synchronous=NORMAL');
        $this->pdo->exec('PRAGMA busy_timeout=5000');
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->migrate();
    }

    public function migrate(): void
    {
        $sql = self::schemaSql();
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
            if ($stmt !== '') $this->pdo->exec($stmt);
        }
        // Idempotent upgrades for databases created by older versions.
        $this->addColumnIfMissing('users', 'time_format', "TEXT NOT NULL DEFAULT '12'");
        $this->addColumnIfMissing('messages', 'delivered_at', 'TEXT');
        $this->addColumnIfMissing('messages', 'read_at', 'TEXT');
        $this->addColumnIfMissing('scheduled_messages', 'recurrence', "TEXT NOT NULL DEFAULT 'none'");
        $this->addColumnIfMissing('scheduled_messages', 'recurrence_until', 'TEXT');
        $this->addColumnIfMissing('scheduled_messages', 'recurrence_count', 'INTEGER NOT NULL DEFAULT 0');
        $this->addColumnIfMissing('scheduled_messages', 'recurrence_anchor_day', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureScheduledPausedStatus();
        // Probe FTS5 availability; search falls back to LIKE when missing.
        try {
            $this->pdo->exec("INSERT INTO messages_fts(rowid, body) VALUES (999999999, 'probe')");
            $this->pdo->exec("DELETE FROM messages_fts WHERE rowid=999999999");
            $this->ftsAvailable = true;
        } catch (Throwable) {
            $this->ftsAvailable = false;
        }
    }

    private function addColumnIfMissing(string $table, string $column, string $definition): void
    {
        foreach ($this->pdo->query("PRAGMA table_info({$table})")->fetchAll() as $col) {
            if (($col['name'] ?? '') === $column) return;
        }
        $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    /** SQLite cannot alter a CHECK constraint, so rebuild scheduled_messages once to allow 'paused'. */
    private function ensureScheduledPausedStatus(): void
    {
        $row = $this->pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='scheduled_messages'")->fetch();
        if (!$row || str_contains((string)$row['sql'], "'paused'")) return;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->exec("CREATE TABLE scheduled_messages_new (
              id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
              conversation_id INTEGER REFERENCES conversations(id), sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
              to_number TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', media_id INTEGER REFERENCES media(id),
              send_type TEXT NOT NULL DEFAULT 'sms', run_at_utc TEXT NOT NULL, timezone TEXT NOT NULL DEFAULT 'Asia/Manila',
              status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','processing','sent','failed','cancelled','paused')),
              recurrence TEXT NOT NULL DEFAULT 'none', recurrence_until TEXT, recurrence_count INTEGER NOT NULL DEFAULT 0, recurrence_anchor_day INTEGER NOT NULL DEFAULT 0,
              claim_token TEXT, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT NOT NULL DEFAULT '',
              result_message_ids TEXT NOT NULL DEFAULT '[]', created_at TEXT NOT NULL DEFAULT (datetime('now')),
              updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )");
            $this->pdo->exec("INSERT INTO scheduled_messages_new(id,app_user_id,conversation_id,sms_number_id,to_number,body,media_id,send_type,run_at_utc,timezone,status,recurrence,recurrence_until,recurrence_count,recurrence_anchor_day,claim_token,attempts,last_error,result_message_ids,created_at,updated_at)
              SELECT id,app_user_id,conversation_id,sms_number_id,to_number,body,media_id,send_type,run_at_utc,timezone,status,recurrence,recurrence_until,recurrence_count,recurrence_anchor_day,claim_token,attempts,last_error,result_message_ids,created_at,updated_at FROM scheduled_messages");
            $this->pdo->exec('DROP TABLE scheduled_messages');
            $this->pdo->exec('ALTER TABLE scheduled_messages_new RENAME TO scheduled_messages');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_sched_due ON scheduled_messages(status, run_at_utc)');
            $this->pdo->exec('COMMIT');
        } catch (Throwable) {
            try { $this->pdo->exec('ROLLBACK'); } catch (Throwable) {}
            throw new RuntimeException('Scheduled-messages upgrade failed; no data was changed.');
        }
    }

    public static function schemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE COLLATE NOCASE,
  display_name TEXT NOT NULL DEFAULT '', password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'user' CHECK(role IN ('super_admin','user')),
  is_active INTEGER NOT NULL DEFAULT 1, timezone TEXT NOT NULL DEFAULT 'Asia/Manila',
  time_format TEXT NOT NULL DEFAULT '12',
  browser_notifications INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), last_login_at TEXT
);
CREATE TABLE IF NOT EXISTS login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL DEFAULT '',
  success INTEGER NOT NULL DEFAULT 0, attempted_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS password_resets (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id),
  token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS sessions (
  id TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL DEFAULT (datetime('now')), expires_at TEXT NOT NULL,
  ip TEXT NOT NULL DEFAULT '', user_agent TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS ns_domains (
  id INTEGER PRIMARY KEY AUTOINCREMENT, domain TEXT NOT NULL UNIQUE,
  description TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS ns_users (
  id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL REFERENCES ns_domains(id),
  ns_user TEXT NOT NULL, display_name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
  is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(domain_id, ns_user)
);
CREATE TABLE IF NOT EXISTS sms_numbers (
  id INTEGER PRIMARY KEY AUTOINCREMENT, number_e164 TEXT NOT NULL,
  domain_id INTEGER REFERENCES ns_domains(id), ns_user_id INTEGER REFERENCES ns_users(id),
  carrier TEXT NOT NULL DEFAULT '', application TEXT NOT NULL DEFAULT '',
  dest TEXT NOT NULL DEFAULT '', mms_capable INTEGER NOT NULL DEFAULT 0,
  group_mms_capable INTEGER NOT NULL DEFAULT 0, label TEXT NOT NULL DEFAULT '',
  is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(domain_id, number_e164)
);
CREATE TABLE IF NOT EXISTS user_ns_users (
  app_user_id INTEGER NOT NULL REFERENCES users(id), ns_user_id INTEGER NOT NULL REFERENCES ns_users(id),
  PRIMARY KEY(app_user_id, ns_user_id)
);
CREATE TABLE IF NOT EXISTS user_sms_numbers (
  app_user_id INTEGER NOT NULL REFERENCES users(id), sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  PRIMARY KEY(app_user_id, sms_number_id)
);
CREATE TABLE IF NOT EXISTS media (
  id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL DEFAULT 'upload',
  original_name TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '',
  size_bytes INTEGER NOT NULL DEFAULT 0, width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0,
  path TEXT NOT NULL DEFAULT '', sha256 TEXT NOT NULL DEFAULT '', is_animated_gif INTEGER NOT NULL DEFAULT 0,
  unavailable INTEGER NOT NULL DEFAULT 0, uploaded_by INTEGER REFERENCES users(id),
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS conversations (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  remote_number TEXT NOT NULL, remote_name TEXT NOT NULL DEFAULT '',
  last_message_at TEXT, last_preview TEXT NOT NULL DEFAULT '', last_type TEXT NOT NULL DEFAULT '',
  last_direction TEXT NOT NULL DEFAULT '', history_complete INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE(sms_number_id, remote_number)
);
CREATE TABLE IF NOT EXISTS conversation_ns_sessions (
  id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL REFERENCES conversations(id),
  domain_id INTEGER REFERENCES ns_domains(id), ns_user_id INTEGER REFERENCES ns_users(id),
  ns_session_id TEXT NOT NULL, is_primary INTEGER NOT NULL DEFAULT 0,
  UNIQUE(domain_id, ns_user_id, ns_session_id)
);
CREATE TABLE IF NOT EXISTS messages (
  id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL REFERENCES conversations(id),
  ns_message_id TEXT, client_id TEXT UNIQUE, direction TEXT NOT NULL CHECK(direction IN ('in','out')),
  type TEXT NOT NULL DEFAULT 'sms', body TEXT NOT NULL DEFAULT '',
  status_raw TEXT NOT NULL DEFAULT '', status_norm TEXT NOT NULL DEFAULT 'unknown',
  media_id INTEGER REFERENCES media(id), media_type TEXT NOT NULL DEFAULT '', media_size INTEGER NOT NULL DEFAULT 0,
  from_number TEXT NOT NULL DEFAULT '', to_number TEXT NOT NULL DEFAULT '',
  from_ns_user_id INTEGER REFERENCES ns_users(id), sent_by_app_user_id INTEGER REFERENCES users(id),
  segments INTEGER NOT NULL DEFAULT 0, encoding TEXT NOT NULL DEFAULT '',
  sent_at TEXT NOT NULL, delivered_at TEXT, read_at TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE(ns_message_id)
);
CREATE INDEX IF NOT EXISTS idx_messages_conv_time ON messages(conversation_id, sent_at);
CREATE INDEX IF NOT EXISTS idx_conv_last ON conversations(last_message_at DESC);
CREATE TABLE IF NOT EXISTS folders (
  id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
  name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS conversation_user_state (
  conversation_id INTEGER NOT NULL REFERENCES conversations(id),
  app_user_id INTEGER NOT NULL REFERENCES users(id),
  last_read_message_id INTEGER, last_read_at TEXT, is_pinned INTEGER NOT NULL DEFAULT 0,
  is_archived INTEGER NOT NULL DEFAULT 0, folder_id INTEGER REFERENCES folders(id),
  PRIMARY KEY(conversation_id, app_user_id)
);
CREATE TABLE IF NOT EXISTS contacts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL CHECK(scope IN ('personal','shared')),
  app_user_id INTEGER REFERENCES users(id), domain_id INTEGER REFERENCES ns_domains(id),
  ns_kind TEXT, ns_contact_id TEXT, ns_user_id INTEGER REFERENCES ns_users(id),
  first_name TEXT NOT NULL DEFAULT '', last_name TEXT NOT NULL DEFAULT '', company TEXT NOT NULL DEFAULT '',
  email TEXT NOT NULL DEFAULT '', phone_cell TEXT NOT NULL DEFAULT '', phone_work TEXT NOT NULL DEFAULT '',
  phone_home TEXT NOT NULL DEFAULT '', phone_fax TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  last_synced_at TEXT, deleted_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_contacts_phone ON contacts(phone_cell);
CREATE TABLE IF NOT EXISTS templates (
  id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL CHECK(scope IN ('global','personal')),
  app_user_id INTEGER REFERENCES users(id), title TEXT NOT NULL, body TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS drafts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
  conversation_id INTEGER REFERENCES conversations(id), to_number TEXT NOT NULL DEFAULT '',
  from_sms_number_id INTEGER REFERENCES sms_numbers(id), body TEXT NOT NULL DEFAULT '',
  media_id INTEGER REFERENCES media(id), updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_drafts_user ON drafts(app_user_id, updated_at DESC);
CREATE TABLE IF NOT EXISTS scheduled_messages (
  id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
  conversation_id INTEGER REFERENCES conversations(id), sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  to_number TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', media_id INTEGER REFERENCES media(id),
  send_type TEXT NOT NULL DEFAULT 'sms', run_at_utc TEXT NOT NULL, timezone TEXT NOT NULL DEFAULT 'Asia/Manila',
  status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','processing','sent','failed','cancelled','paused')),
  recurrence TEXT NOT NULL DEFAULT 'none', recurrence_until TEXT, recurrence_count INTEGER NOT NULL DEFAULT 0, recurrence_anchor_day INTEGER NOT NULL DEFAULT 0,
  claim_token TEXT, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT NOT NULL DEFAULT '',
  result_message_ids TEXT NOT NULL DEFAULT '[]', created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_sched_due ON scheduled_messages(status, run_at_utc);
CREATE TABLE IF NOT EXISTS jobs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, payload TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'queued' CHECK(status IN ('queued','processing','done','failed')),
  attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3,
  run_after TEXT NOT NULL DEFAULT (datetime('now')), claim_token TEXT, last_error TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  completed_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_jobs_due ON jobs(status, run_after);
CREATE TABLE IF NOT EXISTS bulk_campaigns (
  id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
  sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id), title TEXT NOT NULL DEFAULT '',
  template_body TEXT NOT NULL DEFAULT '', media_id INTEGER REFERENCES media(id),
  status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','ready','running','paused','cancelled','done')),
  consent_confirmed INTEGER NOT NULL DEFAULT 0, total_rows INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS bulk_rows (
  id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER NOT NULL REFERENCES bulk_campaigns(id),
  row_no INTEGER NOT NULL, phone_raw TEXT NOT NULL DEFAULT '', phone_e164 TEXT NOT NULL DEFAULT '',
  name TEXT NOT NULL DEFAULT '', variables TEXT NOT NULL DEFAULT '{}', rendered_body TEXT NOT NULL DEFAULT '',
  classification TEXT NOT NULL DEFAULT 'valid' CHECK(classification IN ('valid','invalid','duplicate','blocked','opted_out')),
  status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','sending','sent','failed','skipped')),
  reason TEXT NOT NULL DEFAULT '', message_id INTEGER REFERENCES messages(id), claim_token TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_bulk_campaign ON bulk_rows(campaign_id, status);
CREATE TABLE IF NOT EXISTS opt_outs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  phone_e164 TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'keyword',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(sms_number_id, phone_e164)
);
CREATE TABLE IF NOT EXISTS blocked_numbers (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  phone_e164 TEXT NOT NULL, blocked_by INTEGER REFERENCES users(id), reason TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(sms_number_id, phone_e164)
);
CREATE TABLE IF NOT EXISTS auto_reply_rules (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  name TEXT NOT NULL, message TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1,
  priority INTEGER NOT NULL DEFAULT 100, start_date TEXT, end_date TEXT,
  time_start TEXT, time_end TEXT, days_of_week TEXT NOT NULL DEFAULT '[]',
  timezone TEXT NOT NULL DEFAULT 'Asia/Manila', created_by INTEGER REFERENCES users(id),
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_rules_number ON auto_reply_rules(sms_number_id, enabled, priority);
CREATE TABLE IF NOT EXISTS auto_reply_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INTEGER REFERENCES auto_reply_rules(id),
  conversation_id INTEGER REFERENCES conversations(id), phone_e164 TEXT NOT NULL DEFAULT '',
  evaluated_at TEXT NOT NULL, fired INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT '',
  reply_message_id INTEGER REFERENCES messages(id), created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS email_prefs (
  app_user_id INTEGER NOT NULL REFERENCES users(id), sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id),
  enabled INTEGER NOT NULL DEFAULT 1, PRIMARY KEY(app_user_id, sms_number_id)
);
CREATE TABLE IF NOT EXISTS notifications (
  id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL REFERENCES users(id),
  type TEXT NOT NULL DEFAULT 'message', title TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '',
  conversation_id INTEGER REFERENCES conversations(id), is_read INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS activity_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sms_number_id INTEGER REFERENCES sms_numbers(id),
  conversation_id INTEGER REFERENCES conversations(id), event_type TEXT NOT NULL DEFAULT '',
  payload TEXT NOT NULL DEFAULT '{}', created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS webhook_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT, secret_ok INTEGER NOT NULL DEFAULT 0,
  model_hint TEXT NOT NULL DEFAULT '', payload_hash TEXT NOT NULL DEFAULT '',
  payload TEXT NOT NULL DEFAULT '', domain TEXT NOT NULL DEFAULT '', ns_user TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'received', error TEXT NOT NULL DEFAULT '',
  received_at TEXT NOT NULL DEFAULT (datetime('now')), processed_at TEXT
);
CREATE TABLE IF NOT EXISTS subscriptions (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ns_subscription_id TEXT,
  model TEXT NOT NULL, domain_filter TEXT NOT NULL DEFAULT '', user_filter TEXT NOT NULL DEFAULT '',
  reseller_filter TEXT NOT NULL DEFAULT '', post_url TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT '', expires_at TEXT, extra TEXT NOT NULL DEFAULT '{}',
  last_checked_at TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE(model, domain_filter, user_filter, post_url)
);
CREATE TABLE IF NOT EXISTS error_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ref_id TEXT NOT NULL UNIQUE,
  level TEXT NOT NULL DEFAULT 'error', app_user_id INTEGER REFERENCES users(id),
  action TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
  detail TEXT NOT NULL DEFAULT '', context TEXT NOT NULL DEFAULT '{}', ip TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS email_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT, to_address TEXT NOT NULL DEFAULT '',
  subject TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'queued',
  error TEXT NOT NULL DEFAULT '', job_id INTEGER, created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS media_links (
  id TEXT PRIMARY KEY, media_id INTEGER NOT NULL REFERENCES media(id),
  expires_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE VIRTUAL TABLE IF NOT EXISTS messages_fts USING fts5(body, contact_name, phone, tokenize='unicode61');
SQL;
    }
}
