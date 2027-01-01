import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, apiUrl, getCsrf } from './api';
import type { Contact, Conversation, Folder, MediaRef, Message, SmsNumber, Template } from './api';
import { useApp } from './context';
import type { ComposePreset } from './context';
import { EmptyState, Field, MediaImage, MediaMeta, Modal, SchedulePresets, ScheduleTimeWarning, SegmentMeter, Skeleton, SpinnerBlock, StatusIcon, friendlyError, toast } from './components';
import { bytesLabel, checkScheduledWall, countSegments, dayKeyInTz, dayLabel, debounce, fmtDateTime, fmtTime, listTimeLabel, normalizeE164Client, parseUtc, prettyPhone, tzOptions } from './util';

const EMOJIS = ['😀', '🙂', '😊', '🙏', '👍', '🎉', '❤️', '✅'];

interface UploadedMedia { id: number; mime: string; size: number; width: number; height: number; animated: boolean; note?: string; localUrl?: string }

async function postSend(path: string, body: unknown): Promise<{ status: number; data: Record<string, unknown> }> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const csrf = getCsrf();
  if (csrf) headers['X-CSRF-Token'] = csrf;
  const res = await fetch(apiUrl(path), { method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(body) });
  const json = (await res.json().catch(() => ({}))) as Record<string, unknown>;
  const data = (json && typeof json === 'object' && 'data' in json ? (json.data as Record<string, unknown>) : json) ?? {};
  return { status: res.status, data };
}

function clientId(): string {
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

// ---------------- Composer ----------------
interface ComposerProps {
  conversationId?: number | null;
  fixedFromId?: number | null;
  fixedTo?: string;
  fixedName?: string;
  initialBody?: string;
  disabledReason?: string;
  onSent: (conversationId: number | null) => void;
}

export function Composer({ conversationId, fixedFromId, fixedTo, fixedName, initialBody = '', disabledReason, onSent }: ComposerProps) {
  const app = useApp();
  const explore = app.config.features?.mms !== false;
  const schedulable = app.config.features?.scheduled !== false;
  const isNew = !conversationId && !fixedTo;
  const [fromId, setFromId] = useState<number>(fixedFromId ?? app.numbers[0]?.id ?? 0);
  const [to, setTo] = useState<string>(fixedTo ?? '');
  const [toName, setToName] = useState<string>(fixedName ?? '');
  const [body, setBody] = useState(initialBody);
  const [media, setMedia] = useState<UploadedMedia | null>(null);
  const [mediaMode, setMediaMode] = useState<'mms' | 'media_now'>('media_now');
  const [schedule, setSchedule] = useState(false);
  const [runAt, setRunAt] = useState('');
  const [runTz, setRunTz] = useState(app.user?.timezone || 'Asia/Manila');
  const [recurrenceOn, setRecurrenceOn] = useState(false);
  const [recurrence, setRecurrence] = useState('daily');
  const [recUntil, setRecUntil] = useState('');
  const [busy, setBusy] = useState(false);
  const [toError, setToError] = useState('');
  const [contacts, setContacts] = useState<Contact[]>([]);
  const [contactsLoading, setContactsLoading] = useState(false);
  const [showContacts, setShowContacts] = useState(false);
  const [templates, setTemplates] = useState<Template[]>([]);
  const [showTemplates, setShowTemplates] = useState(false);
  const [showEmoji, setShowEmoji] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);
  const taRef = useRef<HTMLTextAreaElement>(null);
  const bootedDraft = useRef(false);

  useEffect(() => { if (fixedFromId) setFromId(fixedFromId); }, [fixedFromId]);
  useEffect(() => { if (fixedTo) setTo(fixedTo); }, [fixedTo]);

  // Draft autosave (debounced).
  const saveDraft = useMemo(() => debounce((b: string) => {
    const payload: Record<string, unknown> = {
      conversation_id: conversationId ?? null,
      to_number: conversationId ? (fixedTo ?? '') : (normalizeE164Client(to, app.config.default_country, app.config.country_calling_codes) ?? to),
      from_number_id: fromId || null,
      body: b,
      clear: b.trim() === '' ? 1 : 0,
    };
    void api.put('api/drafts', payload).catch(() => { /* draft saving is best-effort */ });
  }, 800), [conversationId, fixedTo, to, fromId, app.config.default_country, app.config.country_calling_codes]);

  const onBodyChange = (v: string) => {
    setBody(v);
    if (bootedDraft.current) saveDraft(v);
  };

  useEffect(() => {
    if (!bootedDraft.current) { bootedDraft.current = true; saveDraft(initialBody); }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Contact suggestions for the To field.
  useEffect(() => {
    if (!isNew) return;
    let alive = true;
    const t = setTimeout(async () => {
      if (alive) setContactsLoading(true);
      try {
        const q = to.trim();
        const list = await api.get<Contact[]>(`api/contacts?limit=8${q ? '&q=' + encodeURIComponent(q) : ''}`);
        if (alive) setContacts(Array.isArray(list) ? list : []);
      } catch { if (alive) setContacts([]); }
      finally { if (alive) setContactsLoading(false); }
    }, 300);
    return () => { alive = false; clearTimeout(t); };
  }, [to, isNew]);

  const loadTemplates = async () => {
    if (templates.length === 0) {
      try { const t = await api.get<Template[]>('api/templates'); setTemplates(Array.isArray(t) ? t : []); } catch { /* ignore */ }
    }
    setShowTemplates((s) => !s); setShowEmoji(false);
  };

  const pickFile = async (f: File | undefined) => {
    if (!f) return;
    const okTypes = ['image/jpeg', 'image/png', 'image/gif'];
    if (!okTypes.includes(f.type)) { toast('Please choose a JPEG, PNG, or GIF photo.', 'error'); return; }
    const fd = new FormData();
    fd.append('file', f);
    try {
      const res = await api.upload<{ media: UploadedMedia; message?: string }>('api/media/upload', fd);
      setMedia({ ...res.media, localUrl: URL.createObjectURL(f) });
      if (res.message) toast(res.message, 'success');
    } catch (e) { toast(friendlyError(e, 'That photo couldn’t be prepared. Please try a smaller or different photo.'), 'error'); }
  };

  const insertText = (text: string) => {
    const ta = taRef.current;
    if (!ta) { onBodyChange((body ? body + '\n' : '') + text); return; }
    const start = ta.selectionStart ?? body.length;
    const end = ta.selectionEnd ?? body.length;
    const next = body.slice(0, start) + text + body.slice(end);
    onBodyChange(next);
    requestAnimationFrame(() => { ta.focus(); const pos = start + text.length; ta.setSelectionRange(pos, pos); });
  };

  const resolvedTo = (): string | null => normalizeE164Client(to, app.config.default_country, app.config.country_calling_codes);

  async function doSchedule(): Promise<boolean> {
    const e164 = conversationId ? (fixedTo ?? '') : resolvedTo();
    if (!e164) { setToError('Please enter a valid mobile number (with country code).'); toast('Please enter a valid mobile number.', 'error'); return false; }
    if (!runAt) { toast('Please pick a date and time for this message.', 'error'); return false; }
    const schedCheck = checkScheduledWall(runAt, runTz);
    if (schedCheck.gap) { toast('That clock time doesn’t exist in ' + runTz + ' (the clocks jump forward that day). Please pick a time after the jump.', 'error'); return false; }
    if (schedCheck.past || !schedCheck.utcIso) { toast('That time is in the past. Please choose a future time.', 'error'); return false; }
    const when = new Date(schedCheck.utcIso);
    try {
      await api.post('api/scheduled', {
        conversation_id: conversationId ?? null,
        from_number_id: conversationId ? null : fromId,
        to_number: e164,
        body,
        media_id: media?.id ?? null,
        mode: media ? mediaMode : 'sms',
        run_at_local: runAt,
        timezone: runTz,
        recurrence: recurrenceOn ? recurrence : 'none',
        recurrence_until: recurrenceOn && recUntil ? recUntil : null,
      });
      toast(`Scheduled for ${fmtDateTime(when.toISOString(), runTz, app.hourCycle)} (${runTz})${recurrenceOn ? ' and repeating' : ''}. We’ll send it then — even if you’re offline.`, 'success');
      return true;
    } catch (e) { toast(friendlyError(e), 'error'); return false; }
  }

  async function doSendNow(): Promise<number | null> {
    const e164 = conversationId ? (fixedTo ?? '') : resolvedTo();
    if (!e164) { setToError('Please enter a valid mobile number (with country code).'); toast('Please enter a valid mobile number.', 'error'); return null; }
    if (!media && body.trim() === '') { toast('Please type a message, or attach a photo first.', 'error'); return null; }
    const mode = media ? mediaMode : 'text';
    const path = conversationId ? 'api/messages/send' : 'api/messages/send-new';
    const { status, data } = await postSend(path, {
      conversation_id: conversationId ?? null,
      from_number_id: conversationId ? null : fromId,
      to_number: e164,
      mode,
      body,
      media_id: media?.id ?? null,
      client_id: clientId(),
    });
    const convId = typeof data.conversation_id === 'number' ? data.conversation_id : (conversationId ?? null);

    if (mode === 'media_now' && media) {
      const m = data.media as { ok?: boolean; error?: string } | undefined;
      const t = data.text as { ok?: boolean; error?: string } | null | undefined;
      if (m?.ok) toast('Photo sent. The carrier accepted it — delivery confirmation may follow shortly.', 'success');
      else toast(`The photo couldn’t be sent${m?.error ? ': ' + m.error : '.'}`, 'error');
      if (t) {
        if (t.ok) toast('Message text sent too.', 'success');
        else toast(`The photo went through, but the text didn’t: ${t.error ?? 'please re-send it.'}`, 'error');
      }
      if (m?.ok || t?.ok) return convId;
      return null;
    }
    if (status >= 200 && status < 300 && data.ok !== false) {
      toast(media ? 'Photo message sent — we’ll mark it Delivered when the carrier confirms.' : 'Message sent — we’ll mark it Delivered when the carrier confirms.', 'success');
      return convId;
    }
    const err = typeof data.error === 'string' ? data.error : (typeof (data.media as { error?: string })?.error === 'string' ? (data.media as { error: string }).error : null);
    toast(err ?? 'That message couldn’t be sent just now. Please try again.', 'error');
    return null;
  }

  const onSend = async () => {
    if (busy || disabledReason) return;
    setToError('');
    setBusy(true);
    try {
      const convId = schedule ? (await doSchedule() ? (conversationId ?? null) : null) : await doSendNow();
      if (convId !== null || schedule) {
        setBody(''); setMedia(null); setSchedule(false); setRunAt('');
        saveDraft('');
        app.bumpRefresh();
        onSent(convId);
      }
    } catch (e) {
      toast(friendlyError(e), 'error');
    } finally { setBusy(false); }
  };

  const wallCheck = schedule && runAt ? checkScheduledWall(runAt, runTz) : null;
  const scheduleInvalid = schedule && (!runAt || !wallCheck || wallCheck.past || wallCheck.gap);
  const recurrenceLabel = recurrence === 'weekdays' ? 'on weekdays' : recurrence === 'monthly' ? 'monthly' : 'daily';
  const canSend = !disabledReason && !busy && (media !== null || body.trim() !== '') && (schedule ? !scheduleInvalid : true) && (isNew ? to.trim() !== '' : true);
  const seg = countSegments(body);

  return (
    <div className={`composer${schedule ? ' composer-scheduled' : ''}`}>
      {isNew && (
        <div className="form-grid" style={{ marginBottom: 8 }}>
          <Field label="From (your SMS number)">
            <select value={fromId} onChange={(e) => { setFromId(Number(e.target.value)); }} aria-label="From number">
              {app.numbers.map((n) => (
                <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>
              ))}
              {app.numbers.length === 0 && <option value={0}>No sending numbers assigned yet</option>}
            </select>
          </Field>
          <Field label="To (mobile number or contact)">
            <div style={{ position: 'relative' }}>
              <input
                type="text" value={to} placeholder="+63 917 … or type a name" autoComplete="off"
                onChange={(e) => { setTo(e.target.value); setToName(''); setToError(''); setShowContacts(true); }}
                onFocus={() => setShowContacts(true)}
                onBlur={() => setTimeout(() => setShowContacts(false), 180)}
                aria-label="Recipient mobile number"
              />
              {showContacts && (contactsLoading || contacts.length > 0) && (
                <div className="dropdown-panel left" style={{ top: 'calc(100% + 4px)', width: '100%' }} role="listbox" aria-label="Contact suggestions">
                  {contactsLoading && contacts.length === 0 && (
                    <div className="notif-item"><span className="spinner" aria-hidden="true" /> Searching contacts…</div>
                  )}
                  {contacts.map((c) => (
                    <button key={c.id} type="button" className="notif-item" role="option" aria-selected="false"
                      onMouseDown={(e) => { e.preventDefault(); setTo(c.phone_cell); setToName(`${c.first_name} ${c.last_name}`.trim()); setShowContacts(false); }}>
                      <div className="notif-title">{`${c.first_name} ${c.last_name}`.trim() || prettyPhone(c.phone_cell)}</div>
                      <div className="notif-body">{prettyPhone(c.phone_cell)}{c.company ? ` · ${c.company}` : ''}</div>
                    </button>
                  ))}
                </div>
              )}
            </div>
            {toName ? <span className="field-hint">Messaging {toName}</span> : null}
            {toError ? <span className="field-hint" style={{ color: 'var(--danger)' }} role="alert">{toError}</span> : null}
          </Field>
        </div>
      )}

      {media && (
        <div className="attach-preview">
          {media.localUrl ? <img src={media.localUrl} alt="Attached photo preview" /> : null}
          <div>
            <strong>Photo ready</strong>
            <div className="small muted">{media.mime.replace('image/', '').toUpperCase()} · {bytesLabel(media.size)}{media.width > 0 ? ` · ${media.width}×${media.height}` : ''}{media.animated ? ' · animated GIF kept' : ''}</div>
            {media.note ? <div className="small muted">{media.note}</div> : null}
          </div>
          <span className="spacer" />
          <button type="button" className="btn btn-xs btn-danger" onClick={() => setMedia(null)}>Remove photo</button>
        </div>
      )}

      {media && !schedule && (
        <div className="mode-toggle mb" role="radiogroup" aria-label="How to send the photo and message">
          <label>
            <input type="radio" name="media-mode" checked={mediaMode === 'media_now'} onChange={() => setMediaMode('media_now')} />
            <span><strong>Send media now</strong> — photo goes first; your typed text is sent right after as a separate text message.{body.trim() === '' ? ' (No text typed, so only the photo will be sent.)' : ''}</span>
          </label>
          <label>
            <input type="radio" name="media-mode" checked={mediaMode === 'mms'} onChange={() => setMediaMode('mms')} />
            <span><strong>Photo + message together (MMS)</strong> — one photo message with your text attached.{body.trim() === '' ? ' Sends the photo on its own.' : ''}</span>
          </label>
        </div>
      )}

      {schedule && schedulable && (
        <div className="schedule-box">
          <div style={{ flexBasis: '100%' }}>
            <SchedulePresets value={runAt} onChange={setRunAt} timezone={runTz} />
          </div>
          <Field label="Send on">
            <input type="datetime-local" value={runAt} onChange={(e) => setRunAt(e.target.value)} aria-label="Scheduled date and time" />
          </Field>
          <Field label="Timezone">
            <select value={runTz} onChange={(e) => setRunTz(e.target.value)} aria-label="Scheduled timezone">
              {tzOptions(app.user?.timezone).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
            </select>
          </Field>
          <span className="help-text">Automatically at that time{recurrenceOn ? `, then ${recurrenceLabel}` : ', once'}.</span>
          <div style={{ flexBasis: '100%' }}>
            <ScheduleTimeWarning wall={runAt} timezone={runTz} userTimezone={app.user?.timezone} />
            <label className="check-row" style={{ marginTop: 4 }}>
              <input type="checkbox" checked={recurrenceOn} onChange={(e) => setRecurrenceOn(e.target.checked)} />
              <span>Repeat this message</span>
            </label>
            {recurrenceOn && (
              <div className="flex-gap" style={{ marginTop: 4 }}>
                <select value={recurrence} onChange={(e) => setRecurrence(e.target.value)} aria-label="Repeat pattern" style={{ width: 'auto' }}>
                  <option value="daily">Every day</option>
                  <option value="weekdays">Weekdays (Mon–Fri)</option>
                  <option value="monthly">Monthly</option>
                </select>
                <label className="small muted">until (optional)
                  <input type="date" value={recUntil} onChange={(e) => setRecUntil(e.target.value)} aria-label="Repeat until date" style={{ width: 'auto', marginLeft: 6 }} />
                </label>
              </div>
            )}
          </div>
        </div>
      )}

      <div className="composer-tools">
        <button type="button" className="tool-chip" onClick={() => void loadTemplates()} aria-expanded={showTemplates}>📝 Templates</button>
        {explore && (
          <button type="button" className="tool-chip" onClick={() => fileRef.current?.click()}>📷 Attach photo</button>
        )}
        <button type="button" className="tool-chip" onClick={() => { setShowEmoji((s) => !s); setShowTemplates(false); }} aria-expanded={showEmoji}>😀 Emoji</button>
        {schedulable && (
          <button type="button" className={`tool-chip ${schedule ? 'pill-accent' : ''}`} onClick={() => setSchedule((s) => !s)} aria-pressed={schedule}>🗓️ {schedule ? 'Scheduling…' : 'Schedule'}</button>
        )}
        <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/gif" hidden onChange={(e) => { void pickFile(e.target.files?.[0]); e.target.value = ''; }} aria-label="Choose a photo to attach" />
        <span className="small muted">JPEG, PNG or GIF · photos are resized to fit carrier limits automatically</span>
      </div>

      {showTemplates && (
        <div className="dropdown-panel left" style={{ position: 'relative', top: 0, width: '100%', marginBottom: 10 }} role="listbox" aria-label="Message templates">
          {templates.length === 0 && <p className="help-text" style={{ padding: 12 }}>No templates yet. Create some under Templates.</p>}
          {templates.map((t) => (
            <button key={t.id} type="button" className="notif-item" onClick={() => { insertText(t.body); setShowTemplates(false); }}>
              <div className="notif-title">{t.title} <span className="pill pill-accent">{t.scope === 'global' ? 'Shared' : 'Mine'}</span></div>
              <div className="notif-body">{t.body}</div>
            </button>
          ))}
        </div>
      )}
      {showEmoji && (
        <div className="flex-gap mb" role="group" aria-label="Emoji shortcuts">
          {EMOJIS.map((em) => (
            <button key={em} type="button" className="tool-chip" onClick={() => insertText(em)} aria-label={`Insert ${em}`}>{em}</button>
          ))}
        </div>
      )}

      {disabledReason ? <div className="banner banner-warn" style={{ borderRadius: 10, marginBottom: 8 }}>{disabledReason}</div> : null}

      {schedule && (
        <div className={`scheduled-pin ${wallCheck?.past || wallCheck?.gap ? 'pin-warn' : ''}`} role="status">
          🕐 {runAt && wallCheck?.utcIso && !wallCheck.past && !wallCheck.gap ? (
            <>Scheduled — sends <strong>{fmtDateTime(wallCheck.utcIso, runTz, app.hourCycle)}</strong> ({runTz}) automatically. Not sent yet.</>
          ) : runAt ? 'This scheduled time needs attention — see the warning above.' : 'Scheduling — pick a time above first. This will not send instantly.'}
        </div>
      )}
      <div className="composer-row">
        <div className="composer-input">
          <textarea
            ref={taRef} rows={3} value={body} disabled={!!disabledReason}
            onChange={(e) => onBodyChange(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter' && !e.shiftKey && canSend) { e.preventDefault(); void onSend(); }
            }}
            placeholder={disabledReason ? 'Messaging is paused for this contact.' : (media ? 'Add a caption — or leave blank to send just the photo…' : 'Type your message…  (Enter sends, Shift+Enter for a new line)')}
            aria-label="Message text"
          />
          <SegmentMeter text={body} />
        </div>
        <button type="button" className="btn btn-primary" disabled={!canSend} onClick={() => void onSend()} aria-label={schedule ? 'Schedule message' : 'Send message'}>
          {busy ? '…' : schedule ? '🗓️ Schedule' : 'Send ➤'}
        </button>
      </div>
      {seg.segments > 1 && <p className="small muted mt">Long messages are split into {seg.segments} parts by the carrier — that’s normal and billed per part.</p>}
    </div>
  );
}

// ---------------- New message modal ----------------
export function NewMessageModal({ preset, onClose, onCreated }: { preset?: ComposePreset; onClose: () => void; onCreated: (convId: number | null) => void }) {
  const app = useApp();
  if (app.numbers.length === 0) {
    return (
      <Modal title="New message" onClose={onClose}>
        <p className="help-text">You don’t have a sending number assigned yet. Please ask your administrator to assign one, then you’ll be able to send messages.</p>
        <button type="button" className="btn btn-secondary" onClick={onClose}>Close</button>
      </Modal>
    );
  }
  return (
    <Modal title="New message" onClose={onClose} wide>
      <Composer
        fixedFromId={preset?.fromId}
        fixedTo={preset?.to}
        initialBody={preset?.body ?? ''}
        onSent={(convId) => onCreated(convId)}
      />
    </Modal>
  );
}

// ---------------- Conversation view ----------------
function ConversationView({ conversationId }: { conversationId: number }) {
  const app = useApp();
  const [conv, setConv] = useState<Conversation | null>(null);
  const [messages, setMessages] = useState<Message[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [error, setError] = useState('');
  const [optedOut, setOptedOut] = useState(false);
  const [folders, setFolders] = useState<Folder[]>([]);
  const [confirmBlock, setConfirmBlock] = useState(false);
  const [syncing, setSyncing] = useState(false);
  const [expandedId, setExpandedId] = useState<number | null>(null);
  const scrollRef = useRef<HTMLDivElement>(null);
  const stickRef = useRef(true);
  const lastReadPostedFor = useRef<number>(0);

  const load = useCallback(async (cursor?: string) => {
    try {
      const res = await api.get<{ conversation: Conversation; messages: Message[]; next_cursor: string | null; draft?: { body: string } | null; opted_out?: boolean }>(
        `api/conversations/${conversationId}?limit=100${cursor ? '&cursor=' + encodeURIComponent(cursor) : ''}`,
      );
      setConv(res.conversation);
      setOptedOut(!!res.opted_out);
      setNextCursor(res.next_cursor ?? null);
      setMessages((prev) => {
        if (!cursor) {
          // Merge: keep already-loaded older messages not in this page.
          const freshIds = new Set(res.messages.map((m) => m.id));
          const older = prev.filter((m) => !freshIds.has(m.id));
          return [...older, ...res.messages].sort((a, b) => a.id - b.id);
        }
        const ids = new Set(prev.map((m) => m.id));
        return [...res.messages.filter((m) => !ids.has(m.id)), ...prev].sort((a, b) => a.id - b.id);
      });
      setError('');
      return res;
    } catch (e) {
      setError(friendlyError(e, 'We couldn’t load this conversation. Please reopen it.'));
      return null;
    }
  }, [conversationId]);

  useEffect(() => {
    let alive = true;
    setLoading(true); setMessages([]); setConv(null); lastReadPostedFor.current = 0;
    void load().then(() => { if (alive) setLoading(false); });
    api.get<Folder[]>('api/folders').then((f) => { if (alive) setFolders(Array.isArray(f) ? f : []); }).catch(() => { /* ignore */ });
    return () => { alive = false; };
  }, [conversationId, load]);

  // Live refresh + mark-read when new inbound arrives while open.
  useEffect(() => {
    if (app.refreshTick === 0) return;
    void load();
  }, [app.refreshTick, load]);

  useEffect(() => {
    const lastIn = [...messages].reverse().find((m) => m.direction === 'in');
    if (lastIn && lastReadPostedFor.current !== lastIn.id) {
      lastReadPostedFor.current = lastIn.id;
      void api.post(`api/conversations/${conversationId}/read`, {}).catch(() => { /* ignore */ });
    }
  }, [messages, conversationId]);

  useEffect(() => {
    const el = scrollRef.current;
    if (el && stickRef.current) el.scrollTop = el.scrollHeight;
  }, [messages]);

  const onScroll = () => {
    const el = scrollRef.current;
    if (!el) return;
    stickRef.current = el.scrollHeight - el.scrollTop - el.clientHeight < 120;
  };

  const act = async (action: string, body: Record<string, unknown> = {}, okMsg?: string) => {
    try {
      await api.post(`api/conversations/${conversationId}/${action}`, body);
      if (okMsg) toast(okMsg, 'success');
      app.bumpRefresh();
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  const doSync = async () => {
    setSyncing(true);
    toast('Refreshing this conversation from NetSapiens… this can take a few seconds.', 'info');
    try {
      await api.post(`api/conversations/${conversationId}/sync`, {});
      toast('Conversation refreshed.', 'success');
    } catch (e) { toast(friendlyError(e, 'Refresh didn’t finish. We’ll keep syncing in the background.'), 'error'); }
    finally { setSyncing(false); app.bumpRefresh(); void load(); }
  };

  const retry = async (m: Message) => {
    try {
      const res = await api.post<{ ok: boolean; error?: string }>(`api/messages/${m.id}/retry`, {});
      if (res.ok) { toast('Re-sending that message now.', 'success'); app.bumpRefresh(); }
      else toast(res.error ?? 'That message still couldn’t be sent.', 'error');
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  if (loading) return <SpinnerBlock label="Loading conversation…" />;
  if (error || !conv) {
    return (
      <div className="empty-state">
        <div className="empty-icon" aria-hidden="true">⚠️</div>
        <h3>We couldn’t open this conversation</h3>
        <p>{error || 'It may have been removed.'}</p>
        <button type="button" className="btn btn-secondary" onClick={() => { setLoading(true); void load().then(() => setLoading(false)); }}>Try again</button>
      </div>
    );
  }

  const otherNum = app.numbers.find((n) => n.id === conv.sms_number_id);

  return (
    <>
      <div className="conv-header">
        <button type="button" className="icon-btn mobile-only" aria-label="Back to inbox" onClick={() => app.go('/inbox')}>←</button>
        <div className="avatar" aria-hidden="true">{(conv.name || conv.remote_number || '?').trim().charAt(0).toUpperCase()}</div>
        <div className="who">
          <div className="name">{conv.name || prettyPhone(conv.remote_number)}</div>
          <div className="meta">{prettyPhone(conv.remote_number)} · via {prettyPhone(conv.sms_number)}{otherNum?.label ? ` (${otherNum.label})` : ''}</div>
        </div>
        <div className="row-actions">
          <button type="button" className="btn btn-sm btn-secondary" onClick={() => void act('pin', {}, conv.pinned ? 'Unpinned.' : 'Pinned to the top of your inbox.')}>{conv.pinned ? '📌 Unpin' : '📌 Pin'}</button>
          <button type="button" className="btn btn-sm btn-secondary" onClick={() => void act('archive', {}, conv.archived ? 'Moved back to your inbox.' : 'Archived. You’ll find it in the Archived tab.')}>{conv.archived ? 'Unarchive' : 'Archive'}</button>
          <select
            aria-label="Move to folder" value={conv.folder_id ?? ''}
            onChange={(e) => void act('folder', { folder_id: e.target.value ? Number(e.target.value) : null }, e.target.value ? 'Moved to folder.' : 'Removed from folder.')}
            style={{ width: 'auto', padding: '6px 10px', fontSize: 13 }}
          >
            <option value="">No folder</option>
            {folders.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
          </select>
          <button type="button" className="btn btn-sm btn-ghost" onClick={() => void doSync()} disabled={syncing}>{syncing ? 'Refreshing…' : '↻ Refresh'}</button>
          {conv.blocked ? (
            <button type="button" className="btn btn-sm btn-secondary" onClick={() => void act('unblock', {}, 'Sender unblocked. You’ll see their messages again.')}>Unblock</button>
          ) : (
            <button type="button" className="btn btn-sm btn-danger" onClick={() => setConfirmBlock(true)}>Block sender</button>
          )}
        </div>
      </div>

      {conv.blocked && (
        <div className="banner banner-warn">
          <span>🚫 This sender is <strong>blocked</strong> on {prettyPhone(conv.sms_number)}. Their new messages won’t reach your inbox, and you can’t reply.</span>
          <button type="button" className="btn btn-xs btn-secondary" onClick={() => void act('unblock', {}, 'Sender unblocked.')}>Unblock</button>
        </div>
      )}
      {!conv.blocked && optedOut && (
        <div className="banner banner-info">
          <span>✋ This person opted out of messages from {prettyPhone(conv.sms_number)} (they replied STOP). We won’t text them from this number unless they reply START.</span>
        </div>
      )}
      {!conv.history_complete && (
        <div className="banner banner-info">
          <span className="spinner" aria-hidden="true" style={{ width: 14, height: 14, borderWidth: 2 }} /> Older history for this thread is still being fetched from NetSapiens — you’re seeing everything we have so far.
        </div>
      )}

      <div className="messages-scroll" ref={scrollRef} onScroll={onScroll} aria-label="Messages">
        {nextCursor && (
          <div style={{ textAlign: 'center', marginBottom: 10 }}>
            <button type="button" className="btn btn-sm btn-secondary" disabled={loadingOlder} onClick={async () => { setLoadingOlder(true); await load(nextCursor); setLoadingOlder(false); }}>
              {loadingOlder ? 'Loading…' : '↑ Load older messages'}
            </button>
          </div>
        )}
        {messages.length === 0 && (
          <div className="empty-state">
            <div className="empty-icon" aria-hidden="true">💬</div>
            <h3>No messages yet</h3>
            <p>Say hello below — it’ll show up here right away.</p>
          </div>
        )}
        {messages.map((m, idx) => {
          const prev = messages[idx - 1];
          const dayChanged = !prev || dayKeyInTz(prev.sent_at, app.user?.timezone) !== dayKeyInTz(m.sent_at, app.user?.timezone);
          const next = messages[idx + 1];
          const gapMs = next ? parseUtc(next.sent_at).getTime() - parseUtc(m.sent_at).getTime() : Infinity;
          const endOfRun = !next || next.direction !== m.direction
            || dayKeyInTz(next.sent_at, app.user?.timezone) !== dayKeyInTz(m.sent_at, app.user?.timezone)
            || gapMs > 120 * 60000;
          const hideCaption = !!(m.media && m.body.trim() === 'media');
          const expanded = expandedId === m.id;
          const toggle = () => setExpandedId(expanded ? null : m.id);
          const userTzLabel = app.user?.timezone || 'local';
          return (
            <React.Fragment key={m.id}>
              {dayChanged && (
                <div className="day-chip"><span>{dayLabel(m.sent_at, app.user?.timezone)}</span></div>
              )}
              <div className={`msg-row ${m.direction === 'out' ? 'out' : 'in'}`}>
                <div
                  className="bubble bubble-tappable"
                  role="button" tabIndex={0} aria-expanded={expanded}
                  aria-label={`Message at ${fmtDateTime(m.sent_at, app.user?.timezone, app.hourCycle)}. Activate for exact delivery times.`}
                  title="Tap to see exact times"
                  onClick={toggle}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } }}
                >
                  {m.media && (
                    <span onClick={(e) => e.stopPropagation()}>
                      <MediaImage media={m.media} />
                    </span>
                  )}
                  {m.body && !hideCaption ? <div className="bubble-text">{m.body}</div> : null}
                  {m.media && !m.media.unavailable && <MediaMeta media={m.media} />}
                  {m.media && !m.media.unavailable && (
                    <div className="small" onClick={(e) => e.stopPropagation()}><a href={m.media.download_url} download>⬇ Download photo</a></div>
                  )}
                  {(m.direction === 'out' || endOfRun || expanded) && (
                    <div className="bubble-meta">
                      {endOfRun && <span>{fmtTime(m.sent_at, app.user?.timezone, app.hourCycle)}</span>}
                      {m.direction === 'out' && (
                        <span onClick={(e) => e.stopPropagation()}>
                          <StatusIcon status={m.status} onRetry={m.status === 'failed' ? () => void retry(m) : undefined} />
                        </span>
                      )}
                      <span className="expand-hint" aria-hidden="true" title="Tap for exact times">{expanded ? '▾' : 'ⓘ'}</span>
                    </div>
                  )}
                  {expanded && (
                    <div className="msg-details" onClick={(e) => e.stopPropagation()}>
                      <div><span>Sent</span><strong>{fmtDateTime(m.sent_at, app.user?.timezone, app.hourCycle)} ({userTzLabel})</strong></div>
                      {m.direction === 'out' ? (
                        <>
                          <div><span>Status</span><strong>{m.status}{m.status_raw && m.status_raw.toLowerCase() !== m.status.toLowerCase() ? ` (${m.status_raw})` : ''}</strong></div>
                          <div><span>Delivered</span><strong>{m.delivered_at ? fmtDateTime(m.delivered_at, app.user?.timezone, app.hourCycle) : 'Not reported yet'}</strong></div>
                          <div><span>Read</span><strong>{m.read_at ? fmtDateTime(m.read_at, app.user?.timezone, app.hourCycle) : 'Not reported yet'}</strong></div>
                        </>
                      ) : (
                        <div><span>Received</span><strong>{fmtDateTime(m.sent_at, app.user?.timezone, app.hourCycle)} ({userTzLabel})</strong></div>
                      )}
                      {m.segments > 0 && <div><span>Length</span><strong>{m.segments} segment{m.segments === 1 ? '' : 's'} ({m.encoding})</strong></div>}
                      <div className="small muted">Delivery times show when NetSapiens first reported them.</div>
                    </div>
                  )}
                  {m.direction === 'out' && m.sent_by && (
                    <div className="sent-by">Sent by {m.sent_by.name}</div>
                  )}
                </div>
              </div>
            </React.Fragment>
          );
        })}
      </div>

      <Composer
        conversationId={conversationId}
        fixedFromId={conv.sms_number_id}
        fixedTo={conv.remote_number}
        fixedName={conv.name || undefined}
        disabledReason={conv.blocked ? `This sender is blocked on ${prettyPhone(conv.sms_number)}, so messages can’t be sent here.` : undefined}
        onSent={() => { stickRef.current = true; app.bumpRefresh(); void load(); }}
      />

      {confirmBlock && (
        <Modal title="Block this sender?" onClose={() => setConfirmBlock(false)}>
          <p className="help-text">
            Messages from <strong>{prettyPhone(conv.remote_number)}</strong> on {prettyPhone(conv.sms_number)} will stop arriving,
            and you won’t be able to message them from this number. You can unblock anytime.
          </p>
          <div className="flex-gap">
            <button type="button" className="btn btn-danger-solid" onClick={async () => { setConfirmBlock(false); await act('block', {}, 'Sender blocked. Their messages will no longer reach this inbox.'); }}>Yes, block them</button>
            <button type="button" className="btn btn-secondary" onClick={() => setConfirmBlock(false)}>Keep messages</button>
          </div>
        </Modal>
      )}
    </>
  );
}

// ---------------- Inbox ----------------
export default function Inbox({ conversationId }: { conversationId: number | null }) {
  const app = useApp();
  const [items, setItems] = useState<Conversation[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [tab, setTab] = useState('all');
  const [q, setQ] = useState('');
  const [debouncedQ, setDebouncedQ] = useState('');
  const [numberId, setNumberId] = useState('');
  const [folderId, setFolderId] = useState('');
  const [folders, setFolders] = useState<Folder[]>([]);
  const [newFolderOpen, setNewFolderOpen] = useState(false);
  const [folderName, setFolderName] = useState('');
  const [draftsOpen, setDraftsOpen] = useState(false);
  const [drafts, setDraftsList] = useState<Array<{ id: number; conversation_id: number | null; to_number: string; from_number_id: number | null; body: string; name: string }>>([]);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedQ(q.trim()), 400);
    return () => clearTimeout(t);
  }, [q]);

  const loadFolders = useCallback(async () => {
    try { const f = await api.get<Folder[]>('api/folders'); setFolders(Array.isArray(f) ? f : []); } catch { /* ignore */ }
  }, []);

  const loadList = useCallback(async (cursor?: string) => {
    const params = new URLSearchParams({ tab, limit: '30' });
    if (debouncedQ) params.set('q', debouncedQ);
    if (numberId) params.set('number_id', numberId);
    if (folderId && tab !== 'blocked') params.set('folder_id', folderId);
    if (cursor) params.set('cursor', cursor);
    const res = await api.get<{ conversations: Conversation[]; next_cursor: string | null }>(`api/conversations?${params.toString()}`);
    const list = Array.isArray(res.conversations) ? res.conversations : [];
    setItems((prev) => (cursor ? [...prev, ...list] : list));
    setNextCursor(res.next_cursor ?? null);
    return res;
  }, [tab, debouncedQ, numberId, folderId]);

  useEffect(() => {
    let alive = true;
    setLoading(true);
    void loadList().catch(() => { /* error shown via empty state */ }).then(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [loadList]);

  useEffect(() => { void loadFolders(); }, [loadFolders]);

  useEffect(() => {
    if (app.refreshTick === 0) return;
    void loadList().catch(() => { /* keep */ });
  }, [app.refreshTick, loadList]);

  const createFolder = async () => {
    try {
      await api.post('api/folders', { name: folderName.trim() });
      toast(`Folder “${folderName.trim()}” created.`, 'success');
      setFolderName(''); setNewFolderOpen(false);
      void loadFolders();
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  const deleteFolder = async (f: Folder) => {
    if (!window.confirm(`Delete folder “${f.name}”? Conversations in it just move back to “All”, nothing is deleted.`)) return;
    try {
      await api.delete(`api/folders/${f.id}`);
      if (String(folderId) === String(f.id)) setFolderId('');
      toast('Folder deleted.', 'success');
      void loadFolders();
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  const openDrafts = async () => {
    setDraftsOpen(true);
    try { const d = await api.get<typeof drafts>('api/drafts'); setDraftsList(Array.isArray(d) ? d : []); } catch { setDraftsList([]); }
  };

  const TABS: Array<{ id: string; label: string }> = [
    { id: 'all', label: 'All' },
    { id: 'unread', label: 'Unread' },
    { id: 'archived', label: 'Archived' },
    { id: 'blocked', label: 'Blocked' },
  ];

  return (
    <div className="inbox-layout">
      <section className="inbox-list-pane" aria-label="Conversations">
        <div className="inbox-head">
          <h1>💬 Inbox
            <span className="spacer" />
            <button type="button" className="btn btn-xs btn-secondary" onClick={() => void openDrafts()}>✏️ Drafts</button>
            <button type="button" className="btn btn-xs btn-primary" onClick={() => app.composeNew()}>✉️ New</button>
          </h1>
          <div className="search-box">
            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search name or number…" aria-label="Search conversations by name or number" />
          </div>
          <div className="flex-gap mt" style={{ marginTop: 8 }}>
            <select value={numberId} onChange={(e) => setNumberId(e.target.value)} aria-label="Filter by your number" style={{ flex: 1, minWidth: 140 }}>
              <option value="">All my numbers</option>
              {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
            </select>
          </div>
          <div className="tabs" role="tablist" aria-label="Conversation filters">
            {TABS.map((t) => (
              <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} className={`tab-btn ${tab === t.id ? 'active' : ''}`} onClick={() => setTab(t.id)}>{t.label}</button>
            ))}
          </div>
          {tab !== 'blocked' && (
            <div className="folder-chips" aria-label="Folders">
              <button type="button" className={`folder-chip ${folderId === '' ? 'active' : ''}`} onClick={() => setFolderId('')}>All folders</button>
              {folders.map((f) => (
                <span key={f.id} className={`folder-chip ${String(folderId) === String(f.id) ? 'active' : ''}`} style={{ display: 'inline-flex', gap: 4, alignItems: 'center' }}>
                  <button type="button" style={{ background: 'none', border: 0, color: 'inherit', cursor: 'pointer', font: 'inherit' }} onClick={() => setFolderId(String(f.id))}>{f.name}</button>
                  <button type="button" aria-label={`Delete folder ${f.name}`} style={{ background: 'none', border: 0, color: 'inherit', cursor: 'pointer' }} onClick={() => void deleteFolder(f)}>✕</button>
                </span>
              ))}
              <button type="button" className="folder-chip" onClick={() => setNewFolderOpen(true)}>+ Folder</button>
            </div>
          )}
        </div>

        <div className="conv-list">
          {loading ? <Skeleton rows={6} /> : items.length === 0 ? (
            <EmptyState
              title={tab === 'unread' ? 'All caught up 🎉' : tab === 'archived' ? 'Nothing archived' : tab === 'blocked' ? 'No blocked senders' : 'No conversations yet'}
              text={tab === 'all' ? 'When someone texts one of your numbers, the conversation will appear here. You can also start a new one.' : 'Try a different filter — or start a new message.'}
              action={tab === 'all' ? <button type="button" className="btn btn-primary" onClick={() => app.composeNew()}>✉️ New message</button> : undefined}
            />
          ) : (
            <>
              {items.map((c) => (
                <button
                  key={c.id} type="button"
                  className={`conv-row ${conversationId === c.id ? 'selected' : ''}`}
                  onClick={() => app.openConversation(c.id)}
                  aria-current={conversationId === c.id ? 'true' : undefined}
                >
                  <span className="avatar" aria-hidden="true">{(c.name || c.remote_number || '?').trim().charAt(0).toUpperCase()}</span>
                  <span className="conv-main">
                    <span className="conv-top">
                      <span className="conv-name">{c.pinned ? <span className="pin-icon" title="Pinned">📌 </span> : null}{c.name || prettyPhone(c.remote_number)}</span>
                      <span className={`conv-time ${c.unread > 0 ? 'unread' : ''}`}>{listTimeLabel(c.last_message_at, app.user?.timezone, app.hourCycle)}</span>
                      {c.unread > 0 ? <span className="unread-badge" aria-label={`${c.unread} unread`}>{c.unread}</span> : null}
                    </span>
                    <span className={`conv-preview ${c.unread > 0 ? 'unread' : ''}`} style={{ display: 'block' }}>
                      {c.last_direction === 'out' ? 'You: ' : ''}{c.last_type === 'mms' ? '📷 Photo — ' : ''}{c.last_preview || 'No messages yet'}
                    </span>
                    <span className="conv-num" style={{ display: 'block' }}>{prettyPhone(c.remote_number)} · via {prettyPhone(c.sms_number)}{c.sms_number_label ? ` (${c.sms_number_label})` : ''}</span>
                  </span>
                </button>
              ))}
              {nextCursor && (
                <div className="list-more">
                  <button type="button" className="btn btn-secondary" disabled={loadingMore} onClick={async () => { setLoadingMore(true); try { await loadList(nextCursor); } catch { /* keep */ } setLoadingMore(false); }}>
                    {loadingMore ? 'Loading…' : 'Load more conversations'}
                  </button>
                </div>
              )}
            </>
          )}
        </div>
      </section>

      <section className="inbox-detail-pane" aria-label="Conversation">
        {conversationId ? (
          <ConversationView key={conversationId} conversationId={conversationId} />
        ) : (
          <EmptyState
            title="Pick a conversation"
            text="Choose a thread on the left to read and reply — or start something new. New messages will pop in here live."
            action={<button type="button" className="btn btn-primary" onClick={() => app.composeNew()}>✉️ New message</button>}
          />
        )}
      </section>

      {newFolderOpen && (
        <Modal title="New folder" onClose={() => setNewFolderOpen(false)}>
          <Field label="Folder name" hint="Folders are just for you — they don’t affect anyone else on a shared number.">
            <input type="text" value={folderName} onChange={(e) => setFolderName(e.target.value)} placeholder="e.g. VIP customers" autoFocus
              onKeyDown={(e) => { if (e.key === 'Enter' && folderName.trim()) void createFolder(); }} />
          </Field>
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={!folderName.trim()} onClick={() => void createFolder()}>Create folder</button>
            <button type="button" className="btn btn-secondary" onClick={() => setNewFolderOpen(false)}>Cancel</button>
          </div>
        </Modal>
      )}

      {draftsOpen && (
        <Modal title="Your drafts" onClose={() => setDraftsOpen(false)}>
          {drafts.length === 0 ? (
            <p className="help-text">No drafts right now. Anything you start typing is saved here automatically until you send it.</p>
          ) : drafts.map((d) => (
            <button key={d.id} type="button" className="notif-item" onClick={() => {
              setDraftsOpen(false);
              if (d.conversation_id) app.openConversation(d.conversation_id);
              else app.composeNew({ to: d.to_number, fromId: d.from_number_id ?? undefined, body: d.body });
            }}>
              <div className="notif-title">{d.name || prettyPhone(d.to_number) || 'Draft'}</div>
              <div className="notif-body">{d.body}</div>
            </button>
          ))}
        </Modal>
      )}
    </div>
  );
}
