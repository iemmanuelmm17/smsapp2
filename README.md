# SMS Hub

A multi-user SMS/MMS web app on the **NetSapiens API v2**: each team member signs in and sends/receives texts from their assigned SMS numbers, with shared inboxes, scheduled sends, bulk campaigns, auto-replies, contacts, dashboards and email notifications.

- **Backend:** plain PHP 8.1+ (no framework, no Composer packages), SQLite via PDO (WAL mode).
- **Frontend:** React 18 + TypeScript + Vite, built to `public/` and served by Apache. Dark mode by default, light toggle in the sidebar.
- **Realtime:** Server-Sent Events with polling fallback; a DB-backed job queue processed by a small worker (plus a safe inline fallback on web requests).
- **Design & contracts:** see [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — schema, NetSapiens endpoints used, and the list of things to verify against a real server.

## Pulling this onto your Windows/XAMPP PC

```powershell
cd C:\xampp\htdocs
git clone https://github.com/iemmanuelmm17/smsapp2.git
cd smsapp2
git checkout arena/fb98d22e-smsapp2
```

(Or, if you already cloned earlier: `git pull`, then `git checkout arena/fb98d22e-smsapp2`.)

The built web interface is already in `public/` — **no Node.js needed** unless you want to change the frontend yourself (see “Rebuilding the frontend” below).

## Requirements on the XAMPP PC

- XAMPP with **PHP 8.1 or newer** (XAMPP 8.2 is ideal).
- PHP extensions enabled in `C:\xampp\php\php.ini` (most are on by default):
  `pdo_sqlite`, `sqlite3`, `gd`, `zip`, `mbstring`, `curl`, `openssl`, `fileinfo`.
  Uncomment lines like `;extension=pdo_sqlite` → `extension=pdo_sqlite`, then restart Apache.
- The `data/` folder is created automatically. It holds the SQLite database, uploaded photos and logged emails — back it up!

## First-time setup

```powershell
cd C:\xampp\htdocs\smsapp2

# 1) Settings / secrets
copy .env.example .env
notepad .env
```

Fill in `.env`:

| Key | What to put |
|---|---|
| `PUBLIC_BASE_URL` | `http://112.198.136.174/smsapp2` (already set; change if you add HTTPS) |
| `NS_SERVER` | Your NetSapiens host only, e.g. `your.netsapiens.server` (no `https://`, no path) |
| `NS_API_KEY` | Your NetSapiens API key (Bearer auth — all other settings live in SQLite/config) |
| `WEBHOOK_SECRET` | A long random string: `php -r "echo bin2hex(random_bytes(24));"` |
| `INITIAL_ADMIN_EMAIL` / `_NAME` / `_PASSWORD` | First super-admin login (used once by the seed script) |
| `EMAIL_MODE` | `log` (default: save emails as `.eml` in `data/emails/`) or `smtp` |
| `SMTP_*` | Only when `EMAIL_MODE=smtp` |

```powershell
# 2) Create the database tables, then the first administrator
php scripts\migrate.php
php scripts\seed-admin.php

# 3) Check the app answers
php -S localhost:8080
```

Open the XAMPP app at **http://112.198.136.174/smsapp2** (or `http://localhost/smsapp2` on the PC itself) and sign in with the initial admin.

> ⚠️ `.env` is git-ignored — never commit it. The initial admin password in `.env` is only used when seeding an empty database; change the password after first sign-in (Preferences), and you can delete the `INITIAL_ADMIN_*` lines afterwards.

## Run the background worker (needed for scheduled/auto-reply/email jobs)

The web app also ticks a little background work inline on each request, so things progress even without the worker — but for reliable scheduled sends and email retries, run the worker:

**Simplest:** open a terminal window and leave it running:

```powershell
cd C:\xampp\htdocs\smsapp2
php worker.php
```

**Or via Windows Task Scheduler** (every minute): program `C:\xampp\php\php.exe`, arguments `C:\xampp\htdocs\smsapp2\worker.php --once`, start-in `C:\xampp\htdocs\smsapp2`.

## Wire up NetSapiens (admin, in the web UI)

1. **Admin → Numbers & sync → “Sync reference data”** — pulls domains, users and SMS numbers into the local mirror.
2. **Admin → Numbers & sync** — for each number: set a friendly label, confirm its **NetSapiens user** link (required to send), MMS capability, active on/off.
3. **Admin → Users → Assign numbers** — pick each person’s SMS numbers and NetSapiens user(s). Shared numbers = shared inbox; each person keeps their own read/pin/archive state.
4. **Admin → Test tools → “Check connection”**, then **“List SMS numbers”** to confirm the API key works.
5. **Admin → Test tools → Webhook subscriptions → “Set up / renew subscriptions”** — creates the `message` and `messagesession` subscriptions posting to `{PUBLIC_BASE_URL}/api/webhook/{WEBHOOK_SECRET}` (shown in **Admin → Settings**).
6. **Test tools → Send test SMS / test MMS** — verify end-to-end with a friend’s phone. Watch the thread for Delivered status.
7. **Admin → Test tools → Simulate webhook** — paste a sample payload to see how events land (also useful to capture a *real* payload shape: text one of your numbers, then look at **Recent webhook events**).

Routing on port 80 and public reachability of `http://112.198.136.174/smsapp2` are assumed (your existing XAMPP/public-IP setup). NetSapiens officially prefers HTTPS post-urls; HTTP works but put TLS in front when you can (e.g. a reverse proxy), then update `PUBLIC_BASE_URL` to the `https://…` address and re-run subscription setup.

## Everyday use (quick tour)

- **Inbox** — All/Unread/Archived/Blocked tabs, folders, search by name/number, unread badges. Pins/archives/blocking are enforced per sender.
- **Composer** — live segment counter (GSM-7 160/153, Unicode 70/67), contact picker + E.164 validation, templates, emoji, auto-saved drafts, scheduling with timezone, photo attach with **“Send media now”** (photo first, text as a separate SMS) or photo+text MMS. Photos are auto-resized to carrier limits (configurable; default 600 KB / 1280 px).
- **Contacts** — personal vs shared (whole NetSapiens domain), CSV/Excel import with preview, export, two-way sync with NetSapiens (tag allowlist enforced; spreadsheet formula injection neutralized without corrupting phone numbers).
- **Bulk sending** — upload `.xlsx`/`.csv` (number, name, `{placeholders}`, optional photo), sample file provided; preview shows valid/invalid/duplicate/blocked/opted-out rows and total text parts; consent confirmation required; sends are rate-limited with pause/resume/cancel and a downloadable report; STOP/START opt-outs honored.
- **Auto-replies** — per number, with dates, time windows, weekdays and IANA timezone (DST-aware), priority + tie-break, per-contact cooldown, and a **“which rule would fire?” tester** for any moment.
- **Dashboard** — sent/received/failed/delivered/unread + activity chart + top contacts, date-range filter.
- **Email notifications** — per-user, per-number preferences; MMS photos attached when small enough (secure expiring link otherwise); queue with retries. Password resets by emailed link.
- **Admin** — users & assignments, number mirror, settings/feature switches, system dashboard (webhook health, job queue, email failures), redacted error logs with ref codes + CSV export, and the test tools above.

202 “Accepted” from NetSapiens is always shown as **Sending…** — a message only becomes **Delivered ✓✓** when NetSapiens reports it. Failed messages get a friendly Retry (re-send as a new message; sends are never blindly auto-retried).

## Rebuilding the frontend (only if you change the React code)

```powershell
cd C:\xampp\htdocs\smsapp2\frontend
npm install
npm run build
```

Output goes to `../public/` with relative asset paths, so it works under `/smsapp2/`.

For frontend development, `npm run dev` (run it **inside `frontend/`**) starts Vite on port 5173 and proxies `/api` to a PHP backend. You must run **both** servers — in two terminals:

```powershell
# Terminal 1 — project root (D:\www\smsapp2 in the example below), keep running:
php -S 127.0.0.1:8000 index.php

# Terminal 2 — frontend folder:
cd frontend
npm run dev
```

Then open http://localhost:5173/. The proxy target can be changed with `SMS_API_PROXY` (see `frontend/.env.example`) — e.g. point it at XAMPP Apache (`http://127.0.0.1/smsapp2`) instead of `php -S`.

## Configuration

- **Secrets & environment:** `.env` (see above; template in `.env.example`).
- **Everything else:** `config/app.php` — branding, default country/timezone, MMS limits, bulk rate, auto-reply cooldown, provider tag allowlist, retention, feature switches, and the NetSapiens adapter switches (`new_session_strategy`, `mms_empty_message_mode`, `subscription_scope`). Feature switches and app name can also be changed in **Admin → Settings** (stored in SQLite).

## Tests

```powershell
php tests\run_tests.php         # units/integration: segments, E.164, permissions,
                                # idempotent webhooks, STOP/START, scheduled once-only,
                                # auto-reply DST edges, XLSX, FTS, image processing…
php tests\run_route_tests.php   # simulated HTTP: auth, inbox isolation, send flows,
                                # bulk preview→send→report, admin tools…
```

Both suites currently pass fully (104 + 46 checks) against a fake NetSapiens transport.

## Not yet verified against a real NetSapiens server

The public docs don’t fully specify a few payloads, so they’re isolated behind adapter switches + test tools. **Please verify these on your server first** (details in `docs/ARCHITECTURE.md`):

1. Exact webhook payload shapes for `message` / `messagesession` events (capture one via Test tools → Recent webhook events, then adjust `api/ProcessingService.php` if needed).
2. Whether MMS accepts an empty `message` (`NS_MMS_EMPTY_MESSAGE_MODE=empty|placeholder` in `config/app.php`; the docs example sends the word `"media"`).
3. Real MMS limits — the 600 KB / 1280 px defaults are placeholders until tested; adjust `mms.max_bytes` / `mms.max_dimension`.
4. Message `status` vocabulary — only literal `delivered`/`read` map to “Delivered”, everything else stays “Sending…” until NetSapiens reports otherwise.
5. New-session strategy (`generated_id` vs the `startsession` endpoint) and subscription scope/filter fields.

## Troubleshooting

- **“502 Bad Gateway” on the login page (Vite dev mode, `ECONNREFUSED 127.0.0.1:8000` in the `npm run dev` terminal):** the frontend dev server started, but the PHP backend it proxies `/api` to is not running. Either (a) start it as in “Rebuilding the frontend” above — `php -S 127.0.0.1:8000 index.php` in the project root, kept running in its own terminal — or (b) skip Vite dev entirely and open the XAMPP/Apache URL (e.g. `http://localhost/smsapp2/` or `http://112.198.136.174/smsapp2/`), where Apache runs PHP itself and no port 8000 is needed.
- **White screen at the app URL, or login requests going to `.../public/index.html/api/...`:** open the canonical app-root URL (`http://localhost/smsapp2/`), not the built file directly (`/public/index.html`) — asset and API paths are relative to the app root. After pulling an update, hard-refresh with Ctrl+F5 so the browser loads the new JS bundle.
- Something fails in the UI? You’ll see a plain-language message with a short **reference code**. An admin can look it up under **Admin → Error logs** (search the ref) — passwords, tokens and message bodies are redacted there.
- **Admin → Settings** shows a “Setup needs attention” banner listing config problems (missing keys, etc.).
- Signed-out loops? Clear cookies for the site; check `PUBLIC_BASE_URL` matches how you open the app.
- Scheduled messages not sending? Make sure `php worker.php` (or the Task Scheduler job) is running; check **Admin → Overview** job counts.
