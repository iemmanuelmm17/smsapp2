# SMS Hub — Architecture, Schema & Phase Plan

Multi-user SMS/MMS web app on the **NetSapiens API v2**, built to run on a
**Windows XAMPP** machine (Apache + PHP + SQLite) and served from
`http://112.198.136.174/smsapp2`. The frontend is **React (Vite + TypeScript)**;
it is built to static files so the Windows PC does **not** need Node at runtime.

> Status: Phases 1–5 are implemented in this codebase (see "Phase map" below).
> Anything that could not be verified against a real NetSapiens server is
> listed in **"Unverified against a real server"** and isolated behind the
> typed client / adapter switches so it can be confirmed with the built-in
> Test Tools without code changes.

---

## 1. Stack & deployment shape

| Layer | Choice | Why |
|---|---|---|
| Frontend | React 18 + Vite + TypeScript (hash routing) | Kind to sub-path hosting (`/smsapp2/`), no server rewrites needed, works when deep links are refreshed |
| Backend | PHP 8.1+ (XAMPP), no framework/composer deps | Pull-and-run on XAMPP; nothing to `composer install` |
| Database | SQLite (PDO, WAL) | Single-file DB inside the app folder, per requirements |
| Media store | Private files under `data/media/` | Served only through permission-checked URLs |
| Realtime | Server-Sent Events (SSE) + polling fallback | Works through Apache/XAMPP without extra daemons |
| Background work | DB-backed job queue + CLI worker (`worker.php`) | Scheduled sends, bulk, email, sync, webhook processing; runs also opportunistically inline (config) so XAMPP demos work before the worker service is installed |
| Email | Minimal built-in SMTP client (STARTTLS/TLS/AUTH LOGIN) + `.eml` log mode | No PHPMailer dependency; testable before SMTP creds exist |

Request flow: Apache → `index.php` (front controller) → API routes in
`api/routes.php`; static SPA served from `public/`; webhook
`POST /api/webhook/{secret}`; browser live updates `GET /api/events` (SSE).

## 2. NetSapiens integration (what the docs actually say)

Verified in the official docs (docs.ns-api.com, API v2):

- Base URL `https://{server}/ns-api/v2`, Bearer API key on every call.
- Send SMS/MMS/chat:
  `POST /domains/{domain}/users/{user}/messagesessions/{messagesession}/messages`
  Body: `type` (`sms` | `mms` | `chat` | `chat-media` | `chat-video` …),
  `message` (**required**, also on MMS), `destination` (string or array),
  `from-number` (SMS only), and for media `data` (base64), `mime-type`, `size`.
  A successful send returns **202 Accepted** = accepted/queued, **not delivered**.
- New session IDs: ≥ 32 chars, `[A-Za-z0-9_]` only.
- Alternative for brand-new threads: `POST /domains/{d}/users/{u}/messages`
  ("Start a new Message Session", same body, also expects 202).
- List sessions: `GET /domains/{d}/users/{u}/messagesessions` (`limit` param);
  list messages: `GET …/messagesessions/{id}/messages` (`limit` param).
  Session fields include `messagesession-id`, `-remote`, `-sms-number`,
  `-last-timestamp`, `-last-message`, `-last-sender`, `-last-status`,
  `-last-type`, `-last-media-type/-size`.
  Message fields include `id`, `timestamp`, `type`, `direction`
  (**`orig` = inbound, `term` = outbound** per docs), `text`, `status`
  (example value `"sending"`), `from-number`, `from-user-id` (`user@domain`),
  `dialed`, `terminating-number`, `media-type`, `media-size`, `messagesession-id`.
- SMS numbers: `GET /smsnumbers`, `GET /domains/{d}/smsnumbers`,
  `GET /domains/{d}/users/{u}/smsnumbers` → `{number, application, domain,
  carrier, dest, mms-capable, group-mms-capable}`.
- Domains `GET /domains`; users `GET /domains/{d}/users`,
  `GET /domains/{d}/users/{u}`; Contacts `GET/POST /domains/{d}/users/{u}/contacts`
  and shared `GET/POST /domains/{d}/contacts`
  (fields `unique-id`, `name-first-name`, …, `phonenumber-cell`, `email`,
  `company`, `tags`, `created-datetime`).
- Event subscriptions: `POST /subscriptions` `{model, post-url, domain, user,
  reseller, subscription-expires-datetime, subscription-geo-support}`,
  models include **`message`** and **`messagesession`**; **409** when a matching
  subscription already exists; `GET /subscriptions` to list/check;
  expiry is returned per subscription. The guide warns delivery is polled
  server-side every ~3s (near-real-time, not instant) and HTTP post-urls are
  supported but HTTPS is recommended.

### Adapter-isolated unknowns (confirm with Test Tools on your server)

1. **Webhook payload shape** for `message`/`messagesession` models is only
   described as "an array of objects, structure specific to the model".
   → The webhook handler stores the raw event, extracts hints tolerantly,
   then **re-fetches the session/messages via the documented GET endpoints**
   (source of truth). Test tool "Simulate webhook" + "Recent webhook events"
   (raw view, admin only) lets you paste/see a real payload.
2. **New-thread strategy**: generated 32+ char session id + send-to-session
   (default, per your spec) vs the `…/messages` start-session endpoint.
   → Config `NS_NEW_SESSION_STRATEGY=generated_id|start_endpoint`.
   Test tool "Send test SMS" exercises the configured path.
3. **Empty `message` on MMS**: docs mark `message` required and the MMS
   example sends `"media"`. → Config `NS_MMS_EMPTY_MESSAGE_MODE=empty|placeholder`
   and `NS_MMS_PLACEHOLDER_TEXT=media`. Default `empty`.
   "Send media now" sends the MMS alone first; any typed text is then sent as
   a separate SMS, and the two results are reported independently
   (a failure of one never re-sends the other).
4. **Actual MMS limits** (bytes/dimensions) are not documented.
   → Config `MMS_MAX_BYTES` / `MMS_MAX_DIMENSION`; the image-resize preview
   test tool shows exactly what would be sent.
5. **`status` values** beyond `"sending"`/`"read"` are not enumerated.
   → Normalisation maps only explicit `delivered|sent|read` (case-insensitive,
   word-boundary) to **Delivered**, explicit `fail|error|undeliverable` to
   **Failed**, everything else to a neutral "Sending/Accepted".
   The UI therefore never claims delivery the API did not report.
6. **Inbound MMS binary retrieval**: the documented message GET returns
   `media-type`/`media-size` but no binary field.
   → If a payload ever includes `data`/`base64` fields we store it; otherwise
   the message shows a download placeholder and the limitation is logged.
   Outbound media always previews/downloads from our private store.
7. **Pagination**: only `limit` is documented for messages endpoints
   (some list endpoints also accept `start`). → The client pages with
   `limit`+`start` until a short page, and stops cleanly if `start` is ignored
   (detects repeated first page). Threads are marked *still loading* until a
   full pass completes, so a partial thread is never silently shown as complete.

## 3. Database schema (SQLite)

Timestamps are stored in **UTC** (`YYYY-MM-DD HH:MM:SS`); display converts to
the viewer's timezone; auto-reply rules evaluate in the rule's IANA timezone.

- **Auth/config**: `users` (email, `password_hash`, role `super_admin|user`),
  `sessions` (hashed token), `login_attempts`, `password_resets` (hashed token),
  `app_settings` (admin-editable overrides), `error_logs` (ref-id, redacted).
- **NetSapiens mirror**: `ns_domains`, `ns_users` (domain+extension),
  `sms_numbers` (E.164 `number`, domain, owning `ns_user_id`, carrier,
  `mms_capable`). Many-to-many: `user_ns_users`, `user_sms_numbers`.
- **Messaging cache**: `conversations` — unique per
  (`sms_number_id`, `remote_number`) so a shared number shows **one shared
  thread** to every assigned login; `conversation_ns_sessions` links a local
  thread to ≥1 NetSapiens sessions; `history_complete` flag.
  `messages` — unique `ns_message_id`, `client_id` for optimistic outbound,
  direction/type/body, `status_raw`/`status_norm`, `sent_by_app_user_id`
  (shown as "sent by …" on shared numbers), media FK, segments/encoding.
  `media` — private files (path, mime, size, dims, sha256, animated-GIF flag).
  `conversation_user_state` — **per login**: `last_read_message_id`, pinned,
  archived, `folder_id`. `folders` per login. `drafts` per login (+thread).
- **Work queues**: `jobs` (webhook, sync, email, bulk rows, …),
  `scheduled_messages` (atomic claim → exactly-once send),
  `bulk_campaigns`/`bulk_rows`, `opt_outs`, `blocked_numbers`.
- **People**: `contacts` (scope `personal`|`shared`, optional NS id/kind +
  sync target, provider `tags`), `templates` (global|personal).
- **Automation**: `auto_reply_rules` + `auto_reply_log` (cooldown evidence),
  `email_prefs` (per login × number), `notifications`, `activity_events`
  (SSE feed), `webhook_events` (raw payload + hash), `subscriptions`
  (model, filters, expiry, NS id) for renewal tracking.
- **Search**: `messages_fts` (FTS5 when available; LIKE fallback otherwise).

### Contacts sync rules (two-way)

- **Personal** contacts belong to one login and sync to that login's assigned
  NetSapiens user contacts (`/users/{u}/contacts`); **shared** contacts belong
  to a domain and sync to `/domains/{d}/contacts`. A login only ever sees
  personal = own, shared = domains it is assigned to (admins: all).
- Conflict = **last write wins by timestamp**: a local edit pushes to NS
  immediately (queued job); a NS pull overwrites the local copy when the NS
  `created-datetime` is newer than our `last_synced_at`. Local-only fields
  (provider tag) are preserved on pull; the tag itself is also written to the
  NS `tags` field.
- Deletions are **tombstones** (`deleted_at`): a local delete queues a NS
  delete; during a full NS pull, a previously-synced contact missing from NS
  is tombstoned locally. Nothing is hard-deleted, so mistakes are recoverable
  by an admin (restore clears the tombstone).

## 4. Security model

- Server-side sessions (cookie `HttpOnly`, `SameSite=Lax`, `Secure` when the
  site is HTTPS), `password_hash` (Argon2id/bcrypt), login rate-limiting with
  lockout window, hashed single-use password-reset tokens,
  CSRF token on every mutation, prepared statements everywhere.
- **Every** endpoint (including media downloads and the SSE stream) checks
  visibility from `user_sms_numbers` (admins excepted). Shared thread *content*
  is shared; read/pin/archive/folder/draft state is per login.
- Webhook URL contains an unguessable secret (`WEBHOOK_SECRET`, ≥16 chars from
  `.env`); payloads are validated, domain/user/number must be known, raw
  events are stored, then processed idempotently in a background job.
- Errors shown to users are plain-language friendly messages with a reference
  id; technical detail (redacted: API key, auth headers, bodies, media data)
  goes to `error_logs` for admins only.
- CSV/XLSX exports **and** imports neutralise spreadsheet formula injection
  (cells starting `= + - @` TAB CR get a leading `'`), except genuine E.164
  numbers (`+` followed by digits) in our own data, which stay intact.

## 5. Phase map (delivered in this repo)

1. **Foundation** — config validation, schema/migrations, seed admin,
   auth/roles/assignments, typed NetSapiens client, admin Test Tools. ✅
2. **Messaging core** — send/receive SMS, webhook + subscriptions,
   reconciliation sync + polling fallback, inbox & conversation UI,
   SSE live updates, search, folders/pin/archive/block. ✅
3. **MMS + email** — image pipeline (resize/compress, GIF/PNG handling),
   private media serving/downloads, "send media now" split flow,
   email notifications with attachments/secure links, queued retries. ✅
4. **Productivity** — contacts (2-way sync, CSV import/export),
   templates/quick replies, drafts, scheduled sends (exactly-once worker),
   bulk XLSX campaigns with preview/pause/cancel/report, STOP/START opt-outs. ✅
5. **Automation & insight** — auto-reply rules engine (+tester), dashboards,
   error-log centre, retention cleanup, hardening + test suite. ✅

## 6. Unverified against a real server (needs your Test Tools pass)

Everything above in §2's adapter list, plus: subscription `user="*"` /
`domain="*"` acceptance under your API-key scope (defaults to per-domain
filters), contact create/update field requirements on your build, inbound
MMS binary retrieval, and true MMS byte/dimension limits. Run, in order:
API connection check → list SMS numbers → send test SMS → send test MMS →
resize preview → simulate webhook → check/renew subscriptions → test email.
