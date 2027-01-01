// API client: cookie session auth + CSRF header on mutations.
// All URLs are relative to the app path (works under /smsapp2/ on XAMPP).

export const APP_BASE: string = (() => {
  let p = window.location.pathname;
  const idx = p.indexOf('/src/'); // vite dev safety
  if (idx > 0) p = p.slice(0, idx + 1);
  // Strip entry filenames: /smsapp2/index.php, /smsapp2/public/index.html
  if (p.endsWith('/index.html') || p.endsWith('/index.php')) {
    p = p.slice(0, p.lastIndexOf('/') + 1);
  }
  // The built SPA lives in public/ under the app root, but the API is at the
  // app root — e.g. /smsapp2/public/index.html must map to /smsapp2/ so calls
  // go to /smsapp2/api/... (not /smsapp2/public/index.html/api/...).
  if (p.endsWith('/public/')) {
    p = p.slice(0, p.length - 'public/'.length);
  } else if (p.endsWith('/public')) {
    p = p.slice(0, p.length - 'public'.length);
  }
  if (!p.endsWith('/')) p += '/';
  return p;
})();

export function apiUrl(path: string): string {
  return APP_BASE + path.replace(/^\//, '');
}

let csrfToken = '';
export function setCsrf(token: string): void { csrfToken = token; }
export function getCsrf(): string { return csrfToken; }

export class ApiError extends Error {
  status: number;
  ref?: string;
  constructor(message: string, status: number, ref?: string) {
    super(message);
    this.status = status;
    this.ref = ref;
  }
}

async function parseBody(res: Response): Promise<{ json: unknown; text: string }> {
  const text = await res.text();
  try { return { json: JSON.parse(text), text }; } catch { return { json: null, text }; }
}

export async function apiFetch<T = unknown>(path: string, init: RequestInit = {}): Promise<T> {
  const method = (init.method ?? 'GET').toUpperCase();
  const headers = new Headers(init.headers ?? {});
  if (method !== 'GET' && method !== 'HEAD' && csrfToken) headers.set('X-CSRF-Token', csrfToken);
  if (init.body && typeof init.body === 'string') headers.set('Content-Type', 'application/json');
  const res = await fetch(apiUrl(path), { ...init, headers, credentials: 'same-origin' });
  const { json, text } = await parseBody(res);
  const payload = (json ?? {}) as Record<string, unknown>;
  if (!res.ok) {
    const message = typeof payload.error === 'string' ? payload.error : 'Something went wrong. Please try again.';
    throw new ApiError(message, res.status, typeof payload.ref === 'string' ? payload.ref : undefined);
  }
  if (json === null && text.trim() !== '') {
    // A 200 response that is not JSON means something served a web page
    // instead of API data (wrong proxy target / backend not running / SPA
    // fallback). Fail friendly instead of letting callers crash on missing fields.
    throw new ApiError('The server didn’t respond as expected. Please make sure the backend is running (php -S 127.0.0.1:8000 index.php) or open the XAMPP URL directly, then try again.', res.status);
  }
  if (payload && typeof payload === 'object' && 'data' in payload) return payload.data as T;
  return payload as T;
}

export const api = {
  get: <T = unknown>(path: string) => apiFetch<T>(path, { method: 'GET' }),
  post: <T = unknown>(path: string, body: unknown = {}) =>
    apiFetch<T>(path, { method: 'POST', body: JSON.stringify(body) }),
  put: <T = unknown>(path: string, body: unknown = {}) =>
    apiFetch<T>(path, { method: 'PUT', body: JSON.stringify(body) }),
  delete: <T = unknown>(path: string) => apiFetch<T>(path, { method: 'DELETE' }),
  upload: <T = unknown>(path: string, form: FormData) =>
    apiFetch<T>(path, { method: 'POST', body: form }),
};

/** Download helper for blob/text responses (reports, exports, sample file). */
export async function downloadFile(path: string, filename: string): Promise<void> {
  const res = await fetch(apiUrl(path), { credentials: 'same-origin', headers: csrfToken ? {} : {} });
  if (!res.ok) throw new ApiError('That download couldn’t be prepared. Please try again.', res.status);
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 4000);
}

/** Validate/normalize a user object from the API; null if it isn't a usable user. */
export function normalizeUser(u: unknown): User | null {
  if (!u || typeof u !== 'object') return null;
  const r = u as Record<string, unknown>;
  const id = Number(r.id ?? 0);
  const email = typeof r.email === 'string' ? r.email : '';
  if (!id || !email) return null;
  return {
    id,
    email,
    display_name: typeof r.display_name === 'string' ? r.display_name : '',
    role: typeof r.role === 'string' && r.role ? r.role : 'user',
    timezone: typeof r.timezone === 'string' && r.timezone ? r.timezone : 'Asia/Manila',
    time_format: r.time_format === '24' ? '24' : '12',
    browser_notifications: !!r.browser_notifications,
  };
}

// ---------- Types ----------
export interface User { id: number; email: string; display_name: string; role: string; timezone: string; time_format: string; browser_notifications: boolean }
export interface SmsNumber { id: number; number: string; label: string; domain: string; ns_user: string; ns_user_name: string; carrier: string; mms_capable: boolean; email_enabled: boolean; ready_to_send: boolean }
export interface MediaRef { id: number; mime: string; size: number; width: number; height: number; name: string; unavailable: boolean; animated: boolean; url: string; download_url: string }
export interface Message {
  id: number; client_id?: string | null; conversation_id: number; direction: 'in' | 'out'; type: string;
  body: string; status: string; status_raw: string; media: MediaRef | null;
  from_number: string; to_number: string; sent_at: string; sent_by: { id: number; name: string } | null;
  delivered_at: string | null; read_at: string | null;
  segments: number; encoding: string;
}
export interface Conversation {
  id: number; sms_number_id: number; sms_number: string; sms_number_label: string;
  remote_number: string; name: string; contact_name: string;
  last_message_at: string | null; last_preview: string; last_type: string; last_direction: string;
  unread: number; pinned: boolean; archived: boolean; folder_id: number | null;
  history_complete: boolean; blocked: boolean;
}
export interface AppConfig {
  app_name: string; app_tagline: string; default_country: string; default_timezone: string;
  features: Record<string, boolean>;
  mms: { max_bytes: number; max_dimension: number };
  provider_tags: string[]; country_calling_codes: Record<string, string>;
  problems: string[]; user_count: number;
}
export interface Template { id: number; scope: 'global' | 'personal'; title: string; body: string; mine: boolean }
export interface Folder { id: number; name: string }
export interface Contact {
  id: number; scope: 'personal' | 'shared'; first_name: string; last_name: string; company: string;
  email: string; phone_cell: string; phone_work: string; phone_home: string; phone_fax: string;
  tags: string; domain_id: number | null; synced: boolean; updated_at: string;
}
export interface Scheduled {
  id: number; conversation_id: number | null; sms_number_id: number; from_number: string;
  to_number: string; name: string; body: string; media_id: number | null; send_type: string;
  run_at_utc: string; timezone: string; recurrence: string; recurrence_until: string | null; status: string; last_error: string; created_at: string; mine: boolean;
}
export interface AutoRule {
  id: number; sms_number_id: number; number: string; name: string; message: string; enabled: boolean;
  priority: number; start_date: string | null; end_date: string | null; time_start: string | null; time_end: string | null;
  days_of_week: number[]; timezone: string;
}
export interface NotificationItem {
  id: number; type: string; title: string; body: string; conversation_id: number | null; is_read: boolean; created_at: string;
}
