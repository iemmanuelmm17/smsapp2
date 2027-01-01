// API client: cookie session auth + CSRF header on mutations.
// All URLs are relative to the app path (works under /smsapp2/ on XAMPP).

export const APP_BASE: string = (() => {
  const p = window.location.pathname;
  const idx = p.indexOf('/src/'); // vite dev safety
  let base = idx > 0 ? p.slice(0, idx + 1) : p;
  if (base.endsWith('index.php')) base = base.slice(0, base.length - 'index.php'.length);
  if (!base.endsWith('/')) base += '/';
  return base;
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

// ---------- Types ----------
export interface User { id: number; email: string; display_name: string; role: string; timezone: string; browser_notifications: boolean }
export interface SmsNumber { id: number; number: string; label: string; domain: string; ns_user: string; ns_user_name: string; carrier: string; mms_capable: boolean; email_enabled: boolean; ready_to_send: boolean }
export interface MediaRef { id: number; mime: string; size: number; width: number; height: number; name: string; unavailable: boolean; animated: boolean; url: string; download_url: string }
export interface Message {
  id: number; client_id?: string | null; conversation_id: number; direction: 'in' | 'out'; type: string;
  body: string; status: string; status_raw: string; media: MediaRef | null;
  from_number: string; to_number: string; sent_at: string; sent_by: { id: number; name: string } | null;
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
  run_at_utc: string; timezone: string; status: string; last_error: string; created_at: string; mine: boolean;
}
export interface AutoRule {
  id: number; sms_number_id: number; number: string; name: string; message: string; enabled: boolean;
  priority: number; start_date: string | null; end_date: string | null; time_start: string | null; time_end: string | null;
  days_of_week: number[]; timezone: string;
}
export interface NotificationItem {
  id: number; type: string; title: string; body: string; conversation_id: number | null; is_read: boolean; created_at: string;
}
