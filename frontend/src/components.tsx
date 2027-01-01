import React, { useEffect, useMemo, useRef, useState } from 'react';
import { bytesLabel, checkScheduledWall, countSegments, fmtDateTime, schedulePresets } from './util';
import { ApiError } from './api';
import type { MediaRef } from './api';

// ---------- Toasts ----------
export type ToastKind = 'success' | 'error' | 'info';
export interface Toast { id: number; kind: ToastKind; text: string }
const toastListeners = new Set<(t: Toast) => void>();
let toastSeq = 0;
export function toast(text: string, kind: ToastKind = 'success'): void {
  const t: Toast = { id: ++toastSeq, kind, text };
  toastListeners.forEach((fn) => fn(t));
}
export function ToastHost() {
  const [toasts, setToasts] = useState<Toast[]>([]);
  useEffect(() => {
    const fn = (t: Toast) => {
      setToasts((prev) => [...prev.slice(-3), t]);
      setTimeout(() => setToasts((prev) => prev.filter((x) => x.id !== t.id)), 5200);
    };
    toastListeners.add(fn);
    return () => { toastListeners.delete(fn); };
  }, []);
  return (
    <div className="toast-host" role="status" aria-live="polite">
      {toasts.map((t) => (
        <div key={t.id} className={`toast toast-${t.kind}`}>
          <span className="toast-icon" aria-hidden="true">{t.kind === 'success' ? '✓' : t.kind === 'error' ? '!' : 'i'}</span>
          <span>{t.text}</span>
        </div>
      ))}
    </div>
  );
}

/** Friendly error text for caught ApiErrors (never raw codes or JS runtime errors). */
export function friendlyError(e: unknown, fallback = 'Something went wrong just now. Please try again.'): string {
  if (e instanceof ApiError) return e.message || fallback;
  if (e instanceof TypeError) return fallback; // e.g. "Cannot read properties of undefined..."
  if (e instanceof Error && e.message && !/cannot read propert|reading '|is not an object|undefined is not/i.test(e.message)) return e.message;
  return fallback;
}

// ---------- Skeleton ----------
export function Skeleton({ rows = 5 }: { rows?: number }) {
  return (
    <div className="skeleton-wrap" aria-label="Loading">
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="skeleton-row">
          <div className="sk sk-avatar" />
          <div className="sk-lines">
            <div className="sk sk-line w40" />
            <div className="sk sk-line w80" />
          </div>
        </div>
      ))}
    </div>
  );
}
export function SpinnerBlock({ label = 'Loading…' }: { label?: string }) {
  return <div className="spinner-block" role="status"><span className="spinner" aria-hidden="true" /> {label}</div>;
}

// ---------- Modal ----------
export function Modal({ title, onClose, children, wide }: { title: string; onClose: () => void; children: React.ReactNode; wide?: boolean }) {
  const ref = useRef<HTMLDivElement>(null);
  const closeRef = useRef(onClose);
  closeRef.current = onClose;
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') closeRef.current(); };
    document.addEventListener('keydown', onKey);
    // Focus the first field on open (never the ✕ button) — mount-only, so re-renders while typing keep focus.
    const root = ref.current;
    (root?.querySelector<HTMLElement>('input, textarea, select') ?? root?.querySelector<HTMLElement>('button'))?.focus();
    return () => document.removeEventListener('keydown', onKey);
  }, []);
  return (
    <div className="modal-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <div className={`modal ${wide ? 'modal-wide' : ''}`} role="dialog" aria-modal="true" aria-label={title} ref={ref}>
        <div className="modal-head">
          <h2>{title}</h2>
          <button type="button" className="icon-btn" onClick={onClose} aria-label="Close">✕</button>
        </div>
        <div className="modal-body">{children}</div>
      </div>
    </div>
  );
}

// ---------- Form field ----------
export function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
  return (
    <label className="field">
      <span className="field-label">{label}</span>
      {children}
      {hint ? <span className="field-hint">{hint}</span> : null}
    </label>
  );
}

export function EmptyState({ title, text, action }: { title: string; text?: string; action?: React.ReactNode }) {
  return (
    <div className="empty-state">
      <div className="empty-icon" aria-hidden="true">💬</div>
      <h3>{title}</h3>
      {text ? <p>{text}</p> : null}
      {action}
    </div>
  );
}

// ---------- Media rendering ----------
export function MediaImage({ media, thumb }: { media: MediaRef; thumb?: boolean }) {
  const [failed, setFailed] = useState(false);
  if (media.unavailable) {
    return (
      <div className="media-unavailable">
        <div className="media-unavailable-icon" aria-hidden="true">🖼️</div>
        <div>
          <strong>Photo received</strong>
          <span>The picture itself isn’t available here yet — it stays on your phone / NetSapiens server.</span>
        </div>
      </div>
    );
  }
  if (failed) {
    return (
      <div className="media-unavailable">
        <div className="media-unavailable-icon" aria-hidden="true">🖼️</div>
        <div>
          <strong>Photo couldn’t load</strong>
          <a href={media.download_url}>Download it instead</a>
        </div>
      </div>
    );
  }
  return (
    <a href={media.url} target="_blank" rel="noreferrer" className="media-link" aria-label="Open photo full size">
      <img
        src={media.url}
        alt={media.name || 'Photo attachment'}
        className={thumb ? 'media-thumb' : 'media-full'}
        loading="lazy"
        onError={() => setFailed(true)}
      />
    </a>
  );
}

export function MediaMeta({ media }: { media: MediaRef }) {
  return (
    <span className="media-meta">
      {media.mime.replace('image/', '').toUpperCase()} · {bytesLabel(media.size)}
      {media.width > 0 ? ` · ${media.width}×${media.height}` : ''}
      {media.animated ? ' · animated' : ''}
    </span>
  );
}

// ---------- Segment counter ----------
export function SegmentMeter({ text }: { text: string }) {
  const info = countSegments(text);
  const pct = Math.min(100, info.segments === 0 ? 0 : info.encoding === 'GSM-7'
    ? (info.units / (info.segments * info.perSegment)) * 100
    : (info.units / (info.segments * info.perSegment)) * 100);
  const warn = info.segments > 3;
  return (
    <div className={`segment-meter ${warn ? 'warn' : ''}`} aria-live="polite">
      <span>
        {text.length === 0 ? '0 characters' : `${info.units} char${info.units === 1 ? '' : 's'} · ${info.segments} segment${info.segments === 1 ? '' : 's'} (${info.encoding})`}
      </span>
      <span className="segment-bar" aria-hidden="true"><span style={{ width: `${Math.max(pct, text ? 4 : 0)}%` }} /></span>
    </div>
  );
}

// ---------- Status icon for messages ----------
export function StatusIcon({ status, onRetry }: { status: string; onRetry?: () => void }) {
  if (status === 'delivered') {
    return <span className="status-delivered" title="Delivered">✓✓ Delivered</span>;
  }
  if (status === 'failed') {
    return (
      <span className="status-failed">
        <span title="Not sent">✕ Failed</span>
        {onRetry ? (
          <button type="button" className="btn btn-xs btn-secondary" onClick={onRetry}>Retry</button>
        ) : null}
      </span>
    );
  }
  if (status === 'sending') {
    return <span className="status-sending" title="Accepted by the carrier — waiting for a delivery report">🕐 Sending…</span>;
  }
  return <span className="status-unknown">Sent</span>;
}

/** Safety net: a rendering crash shows a friendly reload prompt, not a blank page. */
export class ErrorBoundary extends React.Component<{ children: React.ReactNode }, { failed: boolean }> {
  constructor(props: { children: React.ReactNode }) {
    super(props);
    this.state = { failed: false };
  }
  static getDerivedStateFromError(): { failed: boolean } { return { failed: true }; }
  render(): React.ReactNode {
    if (this.state.failed) {
      return (
        <div className="empty-state">
          <div className="empty-icon" aria-hidden="true">⚠️</div>
          <h3>Something didn’t load properly</h3>
          <p>Please reload the page. If it keeps happening, hard-refresh with Ctrl+F5.</p>
          <button type="button" className="btn btn-primary" onClick={() => window.location.reload()}>Reload page</button>
        </div>
      );
    }
    return this.props.children;
  }
}

// ---------- Scheduling helpers ----------
export function SchedulePresets({ value, onChange, timezone }: { value: string; onChange: (v: string) => void; timezone: string }) {
  const presets = useMemo(() => schedulePresets(timezone), [timezone]);
  return (
    <div className="preset-row" role="group" aria-label="Quick schedule times">
      {presets.map((p) => (
        <button
          key={p.id} type="button"
          className={`tool-chip preset-chip ${value === p.value ? 'active' : ''}`}
          disabled={p.disabled}
          title={p.disabled ? 'That time has already passed today' : p.label}
          aria-pressed={value === p.value}
          onClick={() => onChange(p.value)}
        >🕐 {p.label}</button>
      ))}
    </div>
  );
}

export function ScheduleTimeWarning({ wall, timezone, userTimezone }: { wall: string; timezone: string; userTimezone?: string }) {
  const check = useMemo(() => (wall ? checkScheduledWall(wall, timezone) : null), [wall, timezone]);
  if (!wall || !check) return null;
  if (check.past) {
    return <p className="field-hint warn-text" role="alert">⚠️ That time has already passed in {timezone}. Please choose a future time.</p>;
  }
  if (check.gap) {
    return <p className="field-hint warn-text" role="alert">⚠️ That clock time doesn’t exist in {timezone} — clocks jump forward that day (daylight saving). Please pick a time after the jump.</p>;
  }
  return (
    <p className="field-hint">
      🕐 Sends in <strong>{timezone}</strong>{check.offsetLabel ? ` (${check.offsetLabel})` : ''}
      {userTimezone && userTimezone !== timezone && check.utcIso ? <> — your time: <strong>{fmtDateTime(check.utcIso, userTimezone)}</strong></> : null}.
      Daylight-saving changes are handled automatically{check.ambiguous ? ' — this time occurs twice that day; we’ll use the first one' : ''}.
    </p>
  );
}
