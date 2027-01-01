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

export type HourCycle = 'h12' | 'h23';

// Per-user display defaults (timezone + 12/24h), set by App once the user loads.
let dateDefaults: { timeZone?: string; hourCycle?: HourCycle } = {};
export function setDateTimeDefaults(timeZone?: string, hourCycle?: HourCycle): void {
  dateDefaults = { timeZone: timeZone || undefined, hourCycle };
}
function cycleOf(explicit?: HourCycle): HourCycle | undefined {
  return explicit ?? dateDefaults.hourCycle;
}

export function fmtDateTime(utc: string | null | undefined, timeZone?: string, opts?: HourCycle | { hourCycle?: HourCycle; weekday?: boolean }): string {
  if (!utc) return '';
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return utc;
  const o = typeof opts === 'string' ? { hourCycle: opts } : (opts ?? {});
  try {
    return new Intl.DateTimeFormat(undefined, {
      timeZone: timeZone ?? dateDefaults.timeZone,
      hourCycle: cycleOf(o.hourCycle),
      weekday: o.weekday ? 'short' : undefined,
      year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
    }).format(d);
  } catch {
    return d.toLocaleString();
  }
}

export function fmtTime(utc: string | null | undefined, timeZone?: string, hourCycle?: HourCycle): string {
  if (!utc) return '';
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return utc;
  try {
    return new Intl.DateTimeFormat(undefined, { timeZone: timeZone ?? dateDefaults.timeZone, hourCycle: cycleOf(hourCycle), hour: 'numeric', minute: '2-digit' }).format(d);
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

export function parseUtc(utc: string): Date {
  // DB timestamps are 'YYYY-MM-DD HH:MM:SS' (UTC, no suffix); ISO strings pass through.
  if (/Z$/.test(utc) || /[+-]\d{2}:?\d{2}$/.test(utc)) return new Date(utc);
  return new Date(utc.replace(' ', 'T') + (utc.includes('T') ? 'Z' : 'Z'));
}

function pad2(n: number): string { return String(n).padStart(2, '0'); }

interface ZonedParts { year: number; month: number; day: number; hour: number; minute: number; second: number; weekday: number }
function zonedParts(date: Date, timeZone: string): ZonedParts {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  }).formatToParts(date);
  const get = (t: string) => Number(parts.find((p) => p.type === t)?.value || 0);
  const y = get('year'); const m = get('month'); const d = get('day');
  return {
    year: y, month: m, day: d, hour: get('hour') % 24, minute: get('minute'), second: get('second'),
    weekday: new Date(Date.UTC(y, m - 1, d)).getUTCDay(),
  };
}
function systemZone(): string {
  try { return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'; } catch { return 'UTC'; }
}
function zoneOf(timeZone?: string): string { return timeZone ?? dateDefaults.timeZone ?? systemZone(); }

/** 'YYYY-MM-DDTHH:MM' wall-clock string for a UTC instant in a timezone (for datetime-local inputs). */
export function wallStringInTz(utc: string | null | undefined, timeZone?: string): string {
  if (!utc) return '';
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return '';
  try {
    const p = zonedParts(d, zoneOf(timeZone));
    return `${p.year}-${pad2(p.month)}-${pad2(p.day)}T${pad2(p.hour)}:${pad2(p.minute)}`;
  } catch { return ''; }
}

export function dayKeyInTz(utc: string, timeZone?: string): string {
  return wallStringInTz(utc, timeZone).slice(0, 10);
}

/** Day pill label: Today / Yesterday / Jan 15 / Jan 15, 2026 (in the given timezone). */
export function dayLabel(utc: string, timeZone?: string): string {
  const zone = zoneOf(timeZone);
  const key = dayKeyInTz(utc, zone);
  if (!key) return '';
  const nowKey = wallStringInTz(new Date().toISOString(), zone).slice(0, 10);
  const yKey = wallStringInTz(new Date(Date.now() - 86400000).toISOString(), zone).slice(0, 10);
  if (key === nowKey) return 'Today';
  if (key === yKey) return 'Yesterday';
  const d = parseUtc(utc);
  try {
    const sameYear = zonedParts(d, zone).year === zonedParts(new Date(), zone).year;
    return new Intl.DateTimeFormat(undefined, {
      timeZone: zone, month: 'short', day: 'numeric', ...(sameYear ? {} : { year: 'numeric' as const }),
    }).format(d);
  } catch { return key; }
}

/** Inbox-list timestamp cadence: 2m → 9:15 AM (today) → Yesterday → Mon → Jan 15. */
export function listTimeLabel(utc: string | null | undefined, timeZone?: string, hourCycle?: HourCycle): string {
  if (!utc) return '';
  const zone = zoneOf(timeZone);
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return utc;
  const diffMin = (Date.now() - d.getTime()) / 60000;
  if (diffMin < 1) return 'now';
  if (diffMin < 60) return `${Math.floor(diffMin)}m`;
  const key = dayKeyInTz(utc, zone);
  const todayKey = wallStringInTz(new Date().toISOString(), zone).slice(0, 10);
  if (key === todayKey) return fmtTime(utc, zone, hourCycle);
  const yKey = wallStringInTz(new Date(Date.now() - 86400000).toISOString(), zone).slice(0, 10);
  if (key === yKey) return 'Yesterday';
  const daysAgo = Math.round((Date.parse(todayKey) - Date.parse(key)) / 86400000);
  try {
    if (daysAgo < 7) return new Intl.DateTimeFormat(undefined, { timeZone: zone, weekday: 'short' }).format(d);
    const sameYear = zonedParts(d, zone).year === zonedParts(new Date(), zone).year;
    return new Intl.DateTimeFormat(undefined, {
      timeZone: zone, month: 'short', day: 'numeric', ...(sameYear ? {} : { year: 'numeric' as const }),
    }).format(d);
  } catch { return key; }
}

/** Countdown like "in 2h 15m" / "in 3d" / "Overdue by 2h". */
export function countdownLabel(utc: string | null | undefined): string {
  if (!utc) return '';
  const diff = parseUtc(utc).getTime() - Date.now();
  if (isNaN(diff)) return '';
  const abs = Math.abs(diff);
  const dur = (ms: number): string => {
    const mins = Math.floor(ms / 60000);
    if (mins < 1) return 'under a minute';
    if (mins < 60) return `${mins}m`;
    const hrs = Math.floor(mins / 60);
    if (hrs < 48) return `${hrs}h${mins % 60 ? ` ${pad2(mins % 60)}m` : ''}`;
    const days = Math.floor(hrs / 24);
    return `${days}d ${hrs % 24}h`;
  };
  if (diff >= 0) return abs < 60000 ? 'Due now' : `in ${dur(diff)}`;
  return `Overdue by ${dur(abs)}`;
}

function tzOffsetMs(date: Date, timeZone: string): number {
  const p = zonedParts(date, timeZone);
  const asUtc = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
  return asUtc - Math.floor(date.getTime() / 1000) * 1000;
}

/** Convert a 'YYYY-MM-DDTHH:MM' wall time in a timezone to a UTC Date (null if invalid). */
export function wallToUtcDate(wall: string, timeZone: string): Date | null {
  const m = wall.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/);
  if (!m) return null;
  try {
    const guess = Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]), 0);
    const off1 = tzOffsetMs(new Date(guess), timeZone);
    const off2 = tzOffsetMs(new Date(guess - off1), timeZone);
    return new Date(guess - off2);
  } catch { return null; }
}

export interface ScheduledWallCheck { past: boolean; gap: boolean; ambiguous: boolean; offsetLabel: string; utcIso: string | null }

/** Validate a scheduled wall time: past? DST gap (doesn't exist)? DST fold (occurs twice)? Plus GMT offset label. */
export function checkScheduledWall(wall: string, timeZone?: string): ScheduledWallCheck {
  const zone = zoneOf(timeZone);
  let offsetLabel = '';
  try {
    const ref = wallToUtcDate(wall, zone) ?? new Date();
    offsetLabel = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'shortOffset' })
      .formatToParts(ref).find((p) => p.type === 'timeZoneName')?.value ?? '';
  } catch { /* ignore */ }
  if (!wall) return { past: false, gap: false, ambiguous: false, offsetLabel, utcIso: null };
  const utc = wallToUtcDate(wall, zone);
  if (!utc) return { past: true, gap: true, ambiguous: false, offsetLabel, utcIso: null };
  const gap = wallStringInTz(utc.toISOString(), zone) !== wall;
  let candidates = 0;
  if (!gap) {
    const seen = new Set<number>();
    const base = Date.parse(`${wall}:00Z`);
    for (let h = -36; h <= 36; h += 6) {
      try {
        const off = tzOffsetMs(new Date(utc.getTime() + h * 3600000), zone);
        const cand = base - off;
        if (!seen.has(cand) && wallStringInTz(new Date(cand).toISOString(), zone) === wall) { seen.add(cand); candidates++; }
      } catch { /* ignore */ }
    }
  }
  return { past: utc.getTime() <= Date.now(), gap, ambiguous: !gap && candidates > 1, offsetLabel, utcIso: utc.toISOString() };
}

export interface SchedulePreset { id: string; label: string; value: string; disabled?: boolean }

/** One-tap schedule presets as wall-clock strings in the given timezone. */
export function schedulePresets(timeZone?: string, hourCycle?: HourCycle): SchedulePreset[] {
  const zone = zoneOf(timeZone);
  const now = zonedParts(new Date(), zone);
  const wall = (y: number, mo: number, d: number, h: number, mi: number) => `${y}-${pad2(mo)}-${pad2(d)}T${pad2(h)}:${pad2(mi)}`;
  const timeLabel = (w: string): string => {
    const ref = wallToUtcDate(w, zone);
    if (!ref) return '';
    try {
      return new Intl.DateTimeFormat(undefined, { timeZone: zone, hourCycle: cycleOf(hourCycle), hour: 'numeric', minute: '2-digit' }).format(ref);
    } catch { return ''; }
  };
  const addDays = (days: number) => {
    const b = new Date(Date.UTC(now.year, now.month - 1, now.day + days));
    return { y: b.getUTCFullYear(), m: b.getUTCMonth() + 1, d: b.getUTCDate() };
  };
  const nowWall = wall(now.year, now.month, now.day, now.hour, now.minute);
  const laterToday = wall(now.year, now.month, now.day, 18, 0);
  const tmr = addDays(1);
  const tomorrow = wall(tmr.y, tmr.m, tmr.d, 8, 0);
  const monOffset = (8 - now.weekday) % 7 || 7;
  const mon = addDays(monOffset);
  const nextMonday = wall(mon.y, mon.m, mon.d, 9, 0);
  return [
    { id: 'today', label: `Later today · ${timeLabel(laterToday)}`, value: laterToday, disabled: nowWall >= laterToday },
    { id: 'tomorrow', label: `Tomorrow · ${timeLabel(tomorrow)}`, value: tomorrow },
    { id: 'monday', label: `Next Monday · ${timeLabel(nextMonday)}`, value: nextMonday },
  ];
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
