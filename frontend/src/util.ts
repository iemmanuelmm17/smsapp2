// SMS segment counting — mirror of api/Segments.php (keep in sync; both are tested).
const GSM_BASIC = "@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
const GSM_EXTENDED = "^{}\\[]~|€";

export interface SegmentInfo {
  encoding: 'GSM-7' | 'UCS-2';
  units: number;
  segments: number;
  perSegment: number;
}

export function countSegments(text: string): SegmentInfo {
  if (!text) return { encoding: 'GSM-7', units: 0, segments: 0, perSegment: 160 };
  const chars = Array.from(text);
  let units = 0;
  let isGsm = true;
  for (const ch of chars) {
    if (GSM_EXTENDED.includes(ch)) units += 2;
    else if (GSM_BASIC.includes(ch)) units += 1;
    else { isGsm = false; break; }
  }
  if (isGsm) {
    const segments = units <= 160 ? 1 : Math.ceil(units / 153);
    return { encoding: 'GSM-7', units, segments, perSegment: units <= 160 ? 160 : 153 };
  }
  // UCS-2 units = UTF-16 code units (JS string length counts surrogate pairs as 2).
  const u16 = text.length;
  const segments = u16 <= 70 ? 1 : Math.ceil(u16 / 67);
  return { encoding: 'UCS-2', units: u16, segments, perSegment: u16 <= 70 ? 70 : 67 };
}

export function normalizeE164Client(raw: string, defaultCountry = 'PH', codes: Record<string, string> = {}): string | null {
  const s = raw.trim();
  if (!s) return null;
  let hasPlus = s.startsWith('+');
  let digits = s.replace(/\D+/g, '');
  if (!hasPlus && digits.startsWith('00')) { digits = digits.slice(2); hasPlus = true; }
  if (!hasPlus) {
    const cc = codes[defaultCountry.toUpperCase()];
    if (cc) {
      if (digits.startsWith('0')) digits = cc + digits.slice(1);
      else if (digits.length < 11 && !digits.startsWith(cc)) digits = cc + digits;
    }
  }
  const e164 = '+' + digits;
  return /^\+\d{7,15}$/.test(e164) ? e164 : null;
}

export function prettyPhone(e164?: string | null): string {
  if (!e164) return '';
  const d = e164.replace(/^\+/, '');
  if (d.length <= 4) return '+' + d;
  const ccLen = d.length > 10 ? d.length - 10 : 1;
  const head = '+' + d.slice(0, ccLen);
  const rest = d.slice(ccLen);
  const parts = [head];
  for (let i = 0; i < rest.length; i += 3) parts.push(rest.slice(i, i + 3));
  return parts.join(' ');
}

export function fmtDateTime(utc: string | null | undefined, timeZone?: string): string {
  if (!utc) return '';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  if (isNaN(d.getTime())) return utc;
  try {
    return new Intl.DateTimeFormat(undefined, {
      timeZone, year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
    }).format(d);
  } catch {
    return d.toLocaleString();
  }
}

export function fmtTime(utc: string | null | undefined, timeZone?: string): string {
  if (!utc) return '';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  if (isNaN(d.getTime())) return utc;
  try {
    return new Intl.DateTimeFormat(undefined, { timeZone, hour: 'numeric', minute: '2-digit' }).format(d);
  } catch { return d.toLocaleTimeString(); }
}

export function timeAgo(utc: string | null | undefined): string {
  if (!utc) return '';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  const diff = Date.now() - d.getTime();
  if (isNaN(diff)) return utc;
  const mins = Math.floor(diff / 60000);
  if (mins < 1) return 'now';
  if (mins < 60) return `${mins}m`;
  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h`;
  const days = Math.floor(hours / 24);
  if (days < 7) return `${days}d`;
  return d.toLocaleDateString();
}

export function isToday(utc: string): boolean {
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  const now = new Date();
  return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate();
}

export function sameDay(a: string, b: string): boolean {
  const da = new Date(a.replace(' ', 'T') + 'Z');
  const db = new Date(b.replace(' ', 'T') + 'Z');
  return da.getFullYear() === db.getFullYear() && da.getMonth() === db.getMonth() && da.getDate() === db.getDate();
}

export function bytesLabel(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

export const COMMON_TIMEZONES = [
  'Asia/Manila', 'Asia/Singapore', 'Asia/Kuala_Lumpur', 'Asia/Jakarta', 'Asia/Bangkok',
  'Asia/Tokyo', 'Asia/Seoul', 'Asia/Shanghai', 'Asia/Taipei', 'Asia/Hong_Kong',
  'Asia/Kolkata', 'Asia/Dubai', 'Australia/Sydney', 'Pacific/Auckland',
  'Europe/London', 'Europe/Berlin', 'Europe/Madrid', 'America/New_York', 'America/Chicago',
  'America/Denver', 'America/Los_Angeles', 'America/Toronto', 'UTC',
];

export function tzOptions(current?: string): string[] {
  const out = [...COMMON_TIMEZONES];
  try {
    const sys = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (sys && !out.includes(sys)) out.unshift(sys);
  } catch { /* ignore */ }
  if (current && !out.includes(current)) out.unshift(current);
  return out;
}

export function debounce<T extends (...args: never[]) => void>(fn: T, ms: number): T {
  let h: ReturnType<typeof setTimeout> | undefined;
  return ((...args: never[]) => {
    if (h) clearTimeout(h);
    h = setTimeout(() => fn(...args), ms);
  }) as T;
}
