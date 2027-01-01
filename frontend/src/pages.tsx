import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, downloadFile } from './api';
import type { AppConfig, AutoRule, Contact, Folder, Scheduled, Template } from './api';
import { useApp } from './context';
import { EmptyState, Field, Modal, SchedulePresets, ScheduleTimeWarning, SegmentMeter, Skeleton, SpinnerBlock, friendlyError, toast } from './components';
import { bytesLabel, checkScheduledWall, countdownLabel, fmtDateTime, normalizeE164Client, prettyPhone, setDateTimeDefaults, tzOptions, wallStringInTz } from './util';

// ---------------- Dashboard ----------------
interface DashData {
  totals: { sent: number; received: number; failed: number; delivered: number; unread: number };
  series: Array<{ date: string; received: number; sent: number; failed: number }>;
  top_contacts: Array<{ number: string; name: string; messages: number }>;
}

export function DashboardPage() {
  const app = useApp();
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [data, setData] = useState<DashData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const d = await api.get<DashData>(`api/dashboard?from=${from}&to=${to}`);
      setData(d); setError('');
    } catch (e) { setError(friendlyError(e, 'We couldn’t load your dashboard just now.')); }
    finally { setLoading(false); }
  }, [from, to]);

  useEffect(() => { void load(); }, [load]);

  const maxVal = useMemo(() => Math.max(1, ...(data?.series ?? []).flatMap((s) => [s.sent, s.received, s.failed])), [data]);

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>📊 Dashboard</h1>
          <p className="sub">Your numbers at a glance{app.user?.role === 'super_admin' ? ' (all numbers — for a system overview see Admin)' : ''}.</p>
        </div>
        <div className="page-head-actions">
          <button type="button" className="btn btn-secondary btn-sm" onClick={() => { const t = new Date().toISOString().slice(0, 10); const f = new Date(Date.now() - 6 * 86400000).toISOString().slice(0, 10); setFrom(f); setTo(t); }}>Last 7 days</button>
          <button type="button" className="btn btn-secondary btn-sm" onClick={() => { const t = new Date().toISOString().slice(0, 10); const f = new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10); setFrom(f); setTo(t); }}>Last 30 days</button>
        </div>
      </div>

      <div className="filters-row">
        <Field label="From date"><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
        <Field label="To date"><input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
        <button type="button" className="btn btn-primary" onClick={() => void load()}>↻ Refresh</button>
      </div>

      {error && <div className="auth-error" role="alert">{error}</div>}
      {loading && !data ? <Skeleton rows={4} /> : data && (
        <>
          <div className="grid-stats">
            <div className="stat-card"><div className="stat-num">{data.totals.sent}</div><div className="stat-label">Sent</div></div>
            <div className="stat-card"><div className="stat-num">{data.totals.received}</div><div className="stat-label">Received</div></div>
            <div className="stat-card"><div className="stat-num" style={{ color: 'var(--ok)' }}>{data.totals.delivered}</div><div className="stat-label">Delivered</div></div>
            <div className="stat-card"><div className="stat-num" style={{ color: data.totals.failed ? 'var(--danger)' : undefined }}>{data.totals.failed}</div><div className="stat-label">Failed</div></div>
            <div className="stat-card"><div className="stat-num">{data.totals.unread}</div><div className="stat-label">Unread now</div></div>
          </div>

          <div className="card">
            <h2>Activity by day</h2>
            <p className="help-text">
              <span className="legend-dot" style={{ background: 'var(--accent)' }} /> Sent&nbsp;&nbsp;
              <span className="legend-dot" style={{ background: 'var(--ok)' }} /> Received&nbsp;&nbsp;
              <span className="legend-dot" style={{ background: 'var(--danger)' }} /> Failed
            </p>
            {data.series.length === 0 ? <p className="help-text">No messages in this period yet.</p> : (
              <>
                <div className="chart" role="img" aria-label="Bar chart of sent, received and failed messages per day">
                  {data.series.map((s) => (
                    <div key={s.date} className="chart-col" title={`${s.date}: ${s.sent} sent, ${s.received} received, ${s.failed} failed`}>
                      <div style={{ display: 'flex', gap: 1, alignItems: 'flex-end', width: '70%', justifyContent: 'center' }}>
                        <div className="chart-bar-sent" style={{ height: `${Math.max(s.sent ? 3 : 0, (s.sent / maxVal) * 130)}px` }} />
                        <div className="chart-bar-recv" style={{ height: `${Math.max(s.received ? 3 : 0, (s.received / maxVal) * 130)}px` }} />
                        <div style={{ width: '18%', background: 'var(--danger)', borderRadius: '2px 2px 0 0', height: `${Math.max(s.failed ? 3 : 0, (s.failed / maxVal) * 130)}px` }} />
                      </div>
                    </div>
                  ))}
                </div>
                <div className="chart-labels">
                  <span>{data.series[0]?.date}</span><span>{data.series[data.series.length - 1]?.date}</span>
                </div>
              </>
            )}
          </div>

          <div className="card">
            <h2>Most active contacts</h2>
            {data.top_contacts.length === 0 ? <p className="help-text">No conversations in this period yet.</p> : (
              <div className="table-wrap" style={{ border: 0 }}>
                <table>
                  <thead><tr><th>Contact</th><th>Number</th><th>Messages</th><th /></tr></thead>
                  <tbody>
                    {data.top_contacts.map((c, i) => (
                      <tr key={i}>
                        <td>{c.name || prettyPhone(c.number)}</td>
                        <td>{prettyPhone(c.number)}</td>
                        <td>{c.messages}</td>
                        <td><button type="button" className="btn btn-xs btn-secondary" onClick={() => app.composeNew({ to: c.number })}>Message</button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </>
      )}
    </div>
  );
}

// ---------------- Contacts ----------------
interface ContactForm { first_name: string; last_name: string; company: string; email: string; phone_cell: string; phone_work: string; phone_home: string; phone_fax: string; tags: string; scope: string }

const emptyContact = (): ContactForm => ({ first_name: '', last_name: '', company: '', email: '', phone_cell: '', phone_work: '', phone_home: '', phone_fax: '', tags: '', scope: 'personal' });

function ContactFormFields({ form, set, config }: { form: ContactForm; set: (f: ContactForm) => void; config: AppConfig }) {
  const up = (k: keyof ContactForm) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => set({ ...form, [k]: e.target.value });
  return (
    <>
      <div className="form-grid">
        <Field label="First name"><input type="text" value={form.first_name} onChange={up('first_name')} /></Field>
        <Field label="Last name"><input type="text" value={form.last_name} onChange={up('last_name')} /></Field>
        <Field label="Mobile number" hint="Include the country code, e.g. +63 917 123 4567. Leave blank if you only have a name.">
          <input type="text" value={form.phone_cell} onChange={up('phone_cell')} />
        </Field>
        <Field label="Email"><input type="email" value={form.email} onChange={up('email')} /></Field>
        <Field label="Company"><input type="text" value={form.company} onChange={up('company')} /></Field>
        <Field label="Tag" hint="Optional label synced with NetSapiens.">
          <select value={form.tags} onChange={up('tags')}>
            <option value="">— None —</option>
            {config.provider_tags.map((t) => <option key={t} value={t}>{t}</option>)}
          </select>
        </Field>
        <Field label="Work phone"><input type="text" value={form.phone_work} onChange={up('phone_work')} /></Field>
        <Field label="Home phone"><input type="text" value={form.phone_home} onChange={up('phone_home')} /></Field>
        <Field label="Fax"><input type="text" value={form.phone_fax} onChange={up('phone_fax')} /></Field>
        <Field label="Whose contacts?" hint="Shared = everyone using the same NetSapiens domain can see these.">
          <select value={form.scope} onChange={up('scope')}>
            <option value="personal">Only me (personal)</option>
            <option value="shared">Everyone on my domain (shared)</option>
          </select>
        </Field>
      </div>
    </>
  );
}

export function ContactsPage() {
  const app = useApp();
  const syncOn = app.config.features?.contacts_sync !== false;
  const [scopeTabs, setScopeTabs] = useState('all');
  const [q, setQ] = useState('');
  const [debQ, setDebQ] = useState('');
  const [list, setList] = useState<Contact[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<Contact | 'new' | null>(null);
  const [form, setForm] = useState<ContactForm>(emptyContact());
  const [importFile, setImportFile] = useState<File | null>(null);
  const [importScope, setImportScope] = useState('personal');
  const [preview, setPreview] = useState<{ headers: string[]; rows: Array<Record<string, string>>; error_rows: unknown[]; total: number } | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => { const t = setTimeout(() => setDebQ(q.trim()), 400); return () => clearTimeout(t); }, [q]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams({ limit: '500' });
      if (scopeTabs !== 'all') params.set('scope', scopeTabs);
      if (debQ) params.set('q', debQ);
      const data = await api.get<Contact[]>(`api/contacts?${params.toString()}`);
      setList(Array.isArray(data) ? data : []);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load your contacts just now.'), 'error'); }
    finally { setLoading(false); }
  }, [scopeTabs, debQ]);

  useEffect(() => { void load(); }, [load]);

  const openNew = () => { setForm(emptyContact()); setEditing('new'); };
  const openEdit = (c: Contact) => {
    setForm({ first_name: c.first_name, last_name: c.last_name, company: c.company, email: c.email, phone_cell: c.phone_cell, phone_work: c.phone_work, phone_home: c.phone_home, phone_fax: c.phone_fax, tags: c.tags, scope: c.scope });
    setEditing(c);
  };

  const save = async () => {
    if (form.phone_cell.trim() !== '' && !normalizeE164Client(form.phone_cell, app.config.default_country, app.config.country_calling_codes)) {
      toast('That mobile number doesn’t look right. Please check it (country code + number).', 'error'); return;
    }
    setBusy(true);
    try {
      if (editing === 'new') {
        await api.post('api/contacts', form);
        toast('Contact added.', 'success');
      } else {
        await api.put(`api/contacts/${(editing as Contact).id}`, form);
        toast('Contact updated.', 'success');
      }
      setEditing(null);
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const remove = async (c: Contact) => {
    if (!window.confirm(`Remove ${`${c.first_name} ${c.last_name}`.trim() || prettyPhone(c.phone_cell)}? ${c.scope === 'shared' ? 'This removes it for everyone on the domain (and on NetSapiens).' : 'This only removes it from your list.'}`)) return;
    try { await api.delete(`api/contacts/${c.id}`); toast('Contact removed.', 'success'); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
  };

  const doSync = async () => {
    try {
      const res = await api.post<{ message?: string }>('api/contacts/sync', {});
      toast(res.message || 'Contacts sync started. Refresh in a moment.', 'success');
      setTimeout(() => void load(), 2500);
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  const doPreview = async () => {
    if (!importFile) { toast('Please choose a CSV or Excel file to import.', 'error'); return; }
    setBusy(true);
    const fd = new FormData();
    fd.append('file', importFile);
    fd.append('scope', importScope);
    try {
      const res = await api.upload<typeof preview>('api/contacts/import/preview', fd);
      setPreview(res);
      toast(`${res?.total ?? 0} rows read. Please review, then confirm the import.`, 'info');
    } catch (e) { toast(friendlyError(e, 'We couldn’t read that file. Please use a .csv or .xlsx with a header row.'), 'error'); }
    finally { setBusy(false); }
  };

  const doCommit = async () => {
    if (!preview) return;
    setBusy(true);
    try {
      const res = await api.post<{ imported: number; skipped: number }>('api/contacts/import/commit', { rows: preview.rows, scope: importScope });
      toast(`Imported ${res.imported} contact(s)${res.skipped ? `, skipped ${res.skipped}` : ''}.`, 'success');
      setPreview(null); setImportFile(null);
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>👥 Contacts</h1>
          <p className="sub">Personal contacts are just yours; shared ones belong to your whole NetSapiens domain and stay in sync.</p>
        </div>
        <div className="page-head-actions">
          {syncOn && <button type="button" className="btn btn-secondary" onClick={() => void doSync()}>↻ Sync with NetSapiens</button>}
          <button type="button" className="btn btn-primary" onClick={openNew}>+ Add contact</button>
        </div>
      </div>

      <div className="filters-row">
        <div className="tabs" role="tablist" aria-label="Contact scope">
          {[['all', 'All'], ['personal', 'Mine only'], ['shared', 'Shared']].map(([id, label]) => (
            <button key={id} type="button" role="tab" aria-selected={scopeTabs === id} className={`tab-btn ${scopeTabs === id ? 'active' : ''}`} onClick={() => setScopeTabs(id)}>{label}</button>
          ))}
        </div>
        <div className="search-box">
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search name, number, company or email…" aria-label="Search contacts" />
        </div>
      </div>

      {loading ? <Skeleton rows={5} /> : list.length === 0 ? (
        <EmptyState title="No contacts found" text="Add your first contact, import a list, or sync from NetSapiens." action={<button type="button" className="btn btn-primary" onClick={openNew}>+ Add contact</button>} />
      ) : (
        <div className="table-wrap">
          <table>
            <thead><tr><th>Name</th><th>Mobile</th><th>Company</th><th>Email</th><th>Type</th><th>Tag</th><th /></tr></thead>
            <tbody>
              {list.map((c) => (
                <tr key={c.id}>
                  <td><strong>{`${c.first_name} ${c.last_name}`.trim() || '—'}</strong></td>
                  <td>{c.phone_cell ? prettyPhone(c.phone_cell) : '—'}</td>
                  <td>{c.company || '—'}</td>
                  <td>{c.email || '—'}</td>
                  <td><span className={`pill ${c.scope === 'shared' ? 'pill-accent' : ''}`}>{c.scope === 'shared' ? 'Shared' : 'Mine'}</span> {c.synced ? <span className="pill pill-ok" title="Synced with NetSapiens">✓ NS</span> : <span className="pill pill-warn" title="Waiting to sync">pending</span>}</td>
                  <td>{c.tags || '—'}</td>
                  <td>
                    <div className="row-actions">
                      {c.phone_cell && <button type="button" className="btn btn-xs btn-primary" onClick={() => app.composeNew({ to: c.phone_cell })}>Message</button>}
                      <button type="button" className="btn btn-xs btn-secondary" onClick={() => openEdit(c)}>Edit</button>
                      <button type="button" className="btn btn-xs btn-danger" onClick={() => void remove(c)}>Remove</button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <div className="card mt">
        <h2>Import contacts (CSV or Excel)</h2>
        <p className="help-text">
          First row must be headers such as <code>first_name, last_name, phone_cell, email, company, tags</code>.
          You’ll see a preview before anything is saved, and rows with problems are listed so you can fix the file.
          Imported contacts sync to NetSapiens in the background.
        </p>
        <div className="flex-gap">
          <input type="file" accept=".csv,.xlsx" onChange={(e) => setImportFile(e.target.files?.[0] ?? null)} aria-label="Contacts file to import" style={{ maxWidth: 320 }} />
          <select value={importScope} onChange={(e) => setImportScope(e.target.value)} aria-label="Import into" style={{ width: 'auto' }}>
            <option value="personal">My contacts only</option>
            <option value="shared">Shared (whole domain)</option>
          </select>
          <button type="button" className="btn btn-secondary" disabled={busy || !importFile} onClick={() => void doPreview()}>Preview import</button>
          <button type="button" className="btn btn-ghost" onClick={() => void downloadFile(`api/contacts/export${scopeTabs !== 'all' ? '?scope=' + scopeTabs : ''}`, 'contacts.csv').catch((e) => toast(friendlyError(e), 'error'))}>⬇ Export CSV</button>
        </div>
        {preview && (
          <div className="mt">
            <p><strong>{preview.total}</strong> row(s) read{preview.error_rows && preview.error_rows.length > 0 ? ` · ${preview.error_rows.length} row(s) need attention` : ''}.</p>
            {preview.error_rows && preview.error_rows.length > 0 && (
              <details><summary>Rows with problems</summary><pre className="detail">{JSON.stringify(preview.error_rows, null, 2)}</pre></details>
            )}
            <div className="table-wrap mt" style={{ maxHeight: 320, overflowY: 'auto' }}>
              <table>
                <thead><tr>{preview.headers.map((h) => <th key={h}>{h}</th>)}</tr></thead>
                <tbody>
                  {preview.rows.slice(0, 50).map((r, i) => (
                    <tr key={i}>{preview.headers.map((h, j) => <td key={j}>{String(r[h] ?? r[j] ?? '')}</td>)}</tr>
                  ))}
                </tbody>
              </table>
            </div>
            {preview.rows.length > 50 && <p className="help-text">Showing first 50 rows — all {preview.rows.length} will be imported.</p>}
            <div className="flex-gap mt">
              <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void doCommit()}>Import {preview.rows.length} contacts</button>
              <button type="button" className="btn btn-secondary" onClick={() => setPreview(null)}>Cancel</button>
            </div>
          </div>
        )}
      </div>

      {editing && (
        <Modal title={editing === 'new' ? 'Add contact' : 'Edit contact'} onClose={() => setEditing(null)}>
          <ContactFormFields form={form} set={setForm} config={app.config} />
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save contact'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}
    </div>
  );
}

// ---------------- Bulk ----------------
interface BulkSummary { total: number; valid: number; invalid: number; duplicate: number; blocked: number; opted_out: number; pending: number; sending: number; sent: number; failed: number; skipped: number; segments: number; preview_segments?: number }
interface BulkRow { row_no: number; phone_raw?: string; phone_e164?: string; phone?: string; name?: string; classification: string; status?: string; reason?: string; rendered_body?: string; segments?: number }
interface CampaignDetail { campaign: { id: number; title: string; status: string; template_body: string }; summary: BulkSummary; rows: BulkRow[] }

function classPill(c: string) {
  if (c === 'valid') return <span className="pill pill-ok">Valid</span>;
  if (c === 'duplicate') return <span className="pill pill-warn">Duplicate</span>;
  if (c === 'blocked') return <span className="pill pill-bad">Blocked</span>;
  if (c === 'opted_out') return <span className="pill pill-bad">Opted out</span>;
  return <span className="pill pill-bad">Invalid</span>;
}

export function BulkPage() {
  const app = useApp();
  const [title, setTitle] = useState('');
  const [fromId, setFromId] = useState<number>(app.numbers[0]?.id ?? 0);
  const [template, setTemplate] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [media, setMedia] = useState<File | null>(null);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [campaignId, setCampaignId] = useState<number | null>(null);
  const [detail, setDetail] = useState<CampaignDetail | null>(null);
  const [campaigns, setCampaigns] = useState<Array<{ id: number; title: string; status: string; from_number: string; total_rows: number; created_at: string; summary: BulkSummary }>>([]);
  const [campaignsLoading, setCampaignsLoading] = useState(true);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  const loadCampaigns = useCallback(async () => {
    setCampaignsLoading(true);
    try { const c = await api.get<typeof campaigns>('api/bulk'); setCampaigns(Array.isArray(c) ? c : []); } catch { /* ignore */ }
    finally { setCampaignsLoading(false); }
  }, []);
  useEffect(() => { void loadCampaigns(); }, [loadCampaigns]);

  const loadDetail = useCallback(async (id: number) => {
    try { const d = await api.get<CampaignDetail>(`api/bulk/${id}`); setDetail(d); return d; }
    catch (e) { toast(friendlyError(e), 'error'); return null; }
  }, []);

  useEffect(() => {
    if (!campaignId) return;
    void loadDetail(campaignId);
    if (pollRef.current) clearInterval(pollRef.current);
    pollRef.current = setInterval(async () => {
      const d = await loadDetail(campaignId);
      if (d && !['running', 'ready', 'paused'].includes(d.campaign.status)) {
        if (pollRef.current) clearInterval(pollRef.current);
        void loadCampaigns();
      }
    }, 2500);
    return () => { if (pollRef.current) clearInterval(pollRef.current); };
  }, [campaignId, loadDetail, loadCampaigns]);

  const doPreview = async () => {
    if (!fromId) { toast('Please choose a sending number.', 'error'); return; }
    if (!template.trim()) { toast('Please write the message to send.', 'error'); return; }
    if (!file) { toast('Please upload your recipient list (.xlsx or .csv).', 'error'); return; }
    setBusy(true);
    const fd = new FormData();
    fd.append('file', file);
    fd.append('from_number_id', String(fromId));
    fd.append('template_body', template);
    fd.append('title', title || 'Bulk campaign');
    if (media) fd.append('media', media);
    try {
      const res = await api.upload<{ campaign_id: number; summary: BulkSummary; rows: BulkRow[]; has_media: boolean }>('api/bulk/preview', fd);
      setCampaignId(res.campaign_id);
      setDetail({ campaign: { id: res.campaign_id, title: title || 'Bulk campaign', status: 'ready', template_body: template }, summary: res.summary, rows: res.rows });
      toast(`Preview ready: ${res.summary.valid} valid recipient(s) out of ${res.summary.total}. Nothing has been sent yet.`, 'info');
    } catch (e) { toast(friendlyError(e, 'We couldn’t read that list. Please check the file and try again.'), 'error'); }
    finally { setBusy(false); }
  };

  const campAct = async (action: string, okMsg: string) => {
    if (!campaignId) return;
    try {
      await api.post(`api/bulk/${campaignId}/${action}`, action === 'confirm' ? { consent_confirmed: consent } : {});
      toast(okMsg, 'success');
      void loadDetail(campaignId);
    } catch (e) { toast(friendlyError(e), 'error'); }
  };

  const summary = detail?.summary;
  const validCount = summary?.valid ?? 0;
  const doneCount = (summary?.sent ?? 0) + (summary?.failed ?? 0);
  const pct = validCount > 0 ? Math.min(100, Math.round((doneCount / validCount) * 100)) : 0;
  const status = detail?.campaign.status ?? '';

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>📨 Bulk sending</h1>
          <p className="sub">Send one message to a list of people — slowly, politely, and only to people who agreed to hear from you.</p>
        </div>
        <div className="page-head-actions">
          <button type="button" className="btn btn-secondary" onClick={() => void downloadFile('api/bulk/sample', 'bulk-sample.xlsx').catch((e) => toast(friendlyError(e), 'error'))}>⬇ Sample spreadsheet</button>
        </div>
      </div>

      {!campaignId && (
        <div className="card">
          <h2>1 · Set up your campaign</h2>
          <div className="form-grid">
            <Field label="Campaign name (optional)"><input type="text" value={title} onChange={(e) => setTitle(e.target.value)} placeholder="e.g. June promo" /></Field>
            <Field label="Send from">
              <select value={fromId} onChange={(e) => setFromId(Number(e.target.value))} aria-label="Bulk sending number">
                {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
                {app.numbers.length === 0 && <option value={0}>No numbers assigned</option>}
              </select>
            </Field>
          </div>
          <Field label="Message" hint="Use {column_name} to drop in details from your spreadsheet — e.g. “Hi {first_name}, your appointment in {city} is confirmed.”">
            <textarea rows={4} value={template} onChange={(e) => setTemplate(e.target.value)} placeholder="Hi {first_name}, …" />
          </Field>
          <SegmentMeter text={template} />
          <div className="form-grid mt">
            <Field label="Recipient list (.xlsx or .csv)" hint="First row = headers. Needs a number column; add name and any columns you use in {placeholders}.">
              <input type="file" accept=".xlsx,.csv" onChange={(e) => setFile(e.target.files?.[0] ?? null)} aria-label="Recipient spreadsheet" />
            </Field>
            <Field label="Optional photo for every message" hint="Same photo goes to everyone (MMS). Leave empty for plain texts.">
              <input type="file" accept="image/jpeg,image/png,image/gif" onChange={(e) => setMedia(e.target.files?.[0] ?? null)} aria-label="Optional bulk photo" />
            </Field>
          </div>
          <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void doPreview()}>{busy ? 'Checking your list…' : 'Preview recipients →'}</button>
          <p className="help-text mt">Preview checks every row — valid numbers, duplicates, blocked senders and people who opted out — <em>before</em> anything is sent.</p>
        </div>
      )}

      {campaignId && detail && (
        <div className="card">
          <h2>2 · Review &amp; send — {detail.campaign.title}</h2>
          {summary && (
            <div className="grid-stats" style={{ marginBottom: 12 }}>
              <div className="stat-card"><div className="stat-num">{summary.total}</div><div className="stat-label">Rows in list</div></div>
              <div className="stat-card"><div className="stat-num" style={{ color: 'var(--ok)' }}>{summary.valid}</div><div className="stat-label">Valid</div></div>
              <div className="stat-card"><div className="stat-num" style={{ color: 'var(--danger)' }}>{summary.invalid + summary.duplicate + summary.blocked + summary.opted_out}</div><div className="stat-label">Will be skipped</div></div>
              <div className="stat-card"><div className="stat-num">{summary.preview_segments ?? summary.segments}</div><div className="stat-label">Text parts to send</div></div>
            </div>
          )}
          <p className="help-text">
            Skipped rows: {summary?.invalid ?? 0} invalid · {summary?.duplicate ?? 0} duplicate · {summary?.blocked ?? 0} blocked · {summary?.opted_out ?? 0} opted out.
            {' '}Messages are sent one by one at a gentle rate so numbers stay healthy.
          </p>

          {status === 'ready' && (
            <>
              <label className="check-row">
                <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />
                <span>I confirm everyone on this list has agreed to receive marketing/promotional texts from us, and I understand STOP replies will be honored automatically.</span>
              </label>
              <div className="flex-gap mt">
                <button type="button" className="btn btn-primary" disabled={!consent || busy} onClick={() => void campAct('confirm', 'Campaign started! You can watch progress here, or pause/cancel anytime.')}>▶ Start sending to {summary?.valid ?? 0} people</button>
                <button type="button" className="btn btn-secondary" onClick={() => { setCampaignId(null); setDetail(null); }}>Back to setup</button>
              </div>
            </>
          )}

          {(status === 'running' || status === 'paused' || status === 'done' || status === 'cancelled') && (
            <>
              <div className="flex-gap mb">
                <span className={`pill ${status === 'running' ? 'pill-accent' : status === 'done' ? 'pill-ok' : status === 'cancelled' ? 'pill-bad' : 'pill-warn'}`}>{status}</span>
                <span className="help-text">{summary?.sent ?? 0} sent · {summary?.failed ?? 0} failed · {summary?.pending ?? 0} waiting</span>
                <span className="spacer" />
                {status === 'running' && <button type="button" className="btn btn-sm btn-secondary" onClick={() => void campAct('pause', 'Campaign paused. Unsent messages wait safely.')}>⏸ Pause</button>}
                {status === 'paused' && <button type="button" className="btn btn-sm btn-primary" onClick={() => void campAct('resume', 'Campaign resumed.')}>▶ Resume</button>}
                {(status === 'running' || status === 'paused') && <button type="button" className="btn btn-sm btn-danger" onClick={() => { if (window.confirm('Cancel this campaign? Messages already sent stay sent; the rest won’t be sent.')) void campAct('cancel', 'Campaign cancelled.'); }}>Cancel campaign</button>}
                <button type="button" className="btn btn-sm btn-ghost" onClick={() => void downloadFile(`api/bulk/${campaignId}/report?format=xlsx`, `bulk-report-${campaignId}.xlsx`).catch((e) => toast(friendlyError(e), 'error'))}>⬇ Report (.xlsx)</button>
                <button type="button" className="btn btn-sm btn-ghost" onClick={() => void downloadFile(`api/bulk/${campaignId}/report?format=csv`, `bulk-report-${campaignId}.csv`).catch((e) => toast(friendlyError(e), 'error'))}>⬇ Report (.csv)</button>
              </div>
              <div className="progress-track" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label="Campaign progress">
                <div className="progress-fill" style={{ width: `${pct}%` }} />
              </div>
              <p className="help-text mt">{pct}% · {doneCount} of {validCount} valid recipients processed{status === 'done' ? ' — finished! Download the report above for per-person results.' : ''}</p>
            </>
          )}

          <div className="table-wrap mt" style={{ maxHeight: 380, overflowY: 'auto' }}>
            <table>
              <thead><tr><th>#</th><th>Number</th><th>Name</th><th>Check</th><th>Message</th><th>Send status</th></tr></thead>
              <tbody>
                {detail.rows.slice(0, detail.rows.length).map((r) => (
                  <tr key={r.row_no}>
                    <td>{r.row_no}</td>
                    <td>{prettyPhone((r.phone_e164 || r.phone || r.phone_raw || '') as string)}</td>
                    <td>{r.name || '—'}</td>
                    <td>{classPill(r.classification)}{r.reason ? <div className="small muted">{r.reason}</div> : null}</td>
                    <td className="small">{r.rendered_body || '—'}</td>
                    <td>{r.status ? <span className="pill">{r.status}</span> : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {detail.rows.length >= 500 && <p className="help-text">Showing the first rows — the downloadable report has everyone.</p>}
          <div className="flex-gap mt">
            <button type="button" className="btn btn-ghost" onClick={() => { setCampaignId(null); setDetail(null); void loadCampaigns(); }}>← New campaign</button>
          </div>
        </div>
      )}

      <div className="card">
        <h2>Past campaigns</h2>
        {campaignsLoading && campaigns.length === 0 ? <Skeleton rows={2} /> : campaigns.length === 0 ? <p className="help-text">No campaigns yet. Your previews and sends will be listed here.</p> : (
          <div className="table-wrap" style={{ border: 0 }}>
            <table>
              <thead><tr><th>Campaign</th><th>From</th><th>Status</th><th>Recipients</th><th>Created</th><th /></tr></thead>
              <tbody>
                {campaigns.map((c) => (
                  <tr key={c.id}>
                    <td><strong>{c.title}</strong></td>
                    <td>{prettyPhone(c.from_number)}</td>
                    <td><span className="pill">{c.status}</span></td>
                    <td>{c.summary?.valid ?? 0} valid / {c.total_rows} rows</td>
                    <td>{fmtDateTime(c.created_at)}</td>
                    <td><button type="button" className="btn btn-xs btn-secondary" onClick={() => setCampaignId(c.id)}>Open</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}

// ---------------- Auto-replies ----------------
const DAY_LABELS: Array<{ label: string; values: number[] }> = [
  { label: 'Mon', values: [1] }, { label: 'Tue', values: [2] }, { label: 'Wed', values: [3] },
  { label: 'Thu', values: [4] }, { label: 'Fri', values: [5] }, { label: 'Sat', values: [6] },
  { label: 'Sun', values: [0, 7] },
];

interface RuleForm { name: string; message: string; enabled: boolean; priority: number; start_date: string; end_date: string; all_day: boolean; time_start: string; time_end: string; days: number[]; timezone: string; sms_number_id: number }

export function AutoRepliesPage() {
  const app = useApp();
  const [numberFilter, setNumberFilter] = useState('');
  const [rules, setRules] = useState<AutoRule[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<AutoRule | 'new' | null>(null);
  const [form, setForm] = useState<RuleForm>({ name: '', message: '', enabled: true, priority: 100, start_date: '', end_date: '', all_day: true, time_start: '', time_end: '', days: [], timezone: app.user?.timezone || 'Asia/Manila', sms_number_id: app.numbers[0]?.id ?? 0 });
  const [busy, setBusy] = useState(false);
  // Tester
  const [tNumber, setTNumber] = useState<number>(app.numbers[0]?.id ?? 0);
  const [tWhen, setTWhen] = useState('');
  const [tTz, setTTz] = useState(app.user?.timezone || 'Asia/Manila');
  const [tPhone, setTPhone] = useState('');
  const [tResult, setTResult] = useState<{ would_fire: boolean; rule: { name: string; message: string } | null; reason?: string; evaluated_local?: string } | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const data = await api.get<AutoRule[]>(`api/auto-replies${numberFilter ? '?number_id=' + numberFilter : ''}`);
      setRules(Array.isArray(data) ? data : []);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load auto-replies just now.'), 'error'); }
    finally { setLoading(false); }
  }, [numberFilter]);
  useEffect(() => { void load(); }, [load]);

  const openNew = () => {
    setForm({ name: '', message: '', enabled: true, priority: 100, start_date: '', end_date: '', all_day: true, time_start: '', time_end: '', days: [], timezone: app.user?.timezone || 'Asia/Manila', sms_number_id: numberFilter ? Number(numberFilter) : (app.numbers[0]?.id ?? 0) });
    setEditing('new');
  };
  const openEdit = (r: AutoRule) => {
    setForm({
      name: r.name, message: r.message, enabled: r.enabled, priority: r.priority,
      start_date: r.start_date ?? '', end_date: r.end_date ?? '',
      all_day: !r.time_start && !r.time_end,
      time_start: r.time_start ?? '', time_end: r.time_end ?? '',
      days: r.days_of_week ?? [], timezone: r.timezone, sms_number_id: r.sms_number_id,
    });
    setEditing(r);
  };

  const toggleDay = (values: number[]) => {
    const has = values.some((v) => form.days.includes(v));
    const days = has ? form.days.filter((d) => !values.includes(d)) : [...form.days, ...values];
    setForm({ ...form, days });
  };

  const payload = () => ({
    name: form.name, message: form.message, enabled: form.enabled, priority: form.priority,
    start_date: form.start_date || null, end_date: form.end_date || null,
    time_start: form.all_day ? null : (form.time_start || null),
    time_end: form.all_day ? null : (form.time_end || null),
    days_of_week: form.days, timezone: form.timezone, sms_number_id: form.sms_number_id,
  });

  const save = async () => {
    if (!form.name.trim() || !form.message.trim()) { toast('Please give the rule a name and a message.', 'error'); return; }
    setBusy(true);
    try {
      if (editing === 'new') { await api.post('api/auto-replies', payload()); toast('Auto-reply created.', 'success'); }
      else { await api.put(`api/auto-replies/${(editing as AutoRule).id}`, payload()); toast('Auto-reply updated.', 'success'); }
      setEditing(null); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const remove = async (r: AutoRule) => {
    if (!window.confirm(`Delete auto-reply “${r.name}”?`)) return;
    try { await api.delete(`api/auto-replies/${r.id}`); toast('Auto-reply deleted.', 'success'); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
  };

  const toggleEnabled = async (r: AutoRule) => {
    try { await api.put(`api/auto-replies/${r.id}`, { enabled: !r.enabled }); toast(r.enabled ? 'Auto-reply turned off.' : 'Auto-reply turned on.', 'success'); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
  };

  const [tBusy, setTBusy] = useState(false);
  const runTest = async () => {
    if (!tNumber || !tWhen) { toast('Please pick a number and a date/time to test.', 'error'); return; }
    setTBusy(true);
    try {
      const res = await api.post<typeof tResult>('api/auto-replies/test', { sms_number_id: tNumber, datetime_local: tWhen, timezone: tTz, phone: tPhone || undefined });
      setTResult(res);
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setTBusy(false); }
  };

  const windowText = (r: AutoRule) => {
    const parts: string[] = [];
    if (r.start_date || r.end_date) parts.push(`${r.start_date ?? '…'} → ${r.end_date ?? '…'}`);
    if (r.time_start || r.time_end) parts.push(`${r.time_start ?? '00:00'}–${r.time_end ?? '24:00'}`);
    if (r.days_of_week && r.days_of_week.length > 0) {
      const chosen = DAY_LABELS.filter((d) => d.values.some((v) => r.days_of_week!.includes(v))).map((d) => d.label);
      if (chosen.length) parts.push(chosen.join(' '));
    }
    return parts.length ? parts.join(' · ') : 'Always';
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>🤖 Auto-replies</h1>
          <p className="sub">Automatic answers for your numbers — for example an after-hours message. Only the highest-priority matching rule replies, and never more than once per cooldown period.</p>
        </div>
        <div className="page-head-actions">
          <button type="button" className="btn btn-primary" onClick={openNew}>+ New auto-reply</button>
        </div>
      </div>

      <div className="filters-row">
        <Field label="Number">
          <select value={numberFilter} onChange={(e) => setNumberFilter(e.target.value)} aria-label="Filter auto-replies by number">
            <option value="">All my numbers</option>
            {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
          </select>
        </Field>
      </div>

      {loading ? <Skeleton rows={3} /> : rules.length === 0 ? (
        <EmptyState title="No auto-replies yet" text="Create one — for instance an after-hours reply — and it will answer new texts automatically." action={<button type="button" className="btn btn-primary" onClick={openNew}>+ New auto-reply</button>} />
      ) : (
        <div className="table-wrap">
          <table>
            <thead><tr><th>Rule</th><th>Number</th><th>Priority</th><th>Active window</th><th>Status</th><th /></tr></thead>
            <tbody>
              {rules.map((r) => (
                <tr key={r.id}>
                  <td><strong>{r.name}</strong><div className="small muted">“{r.message}”</div></td>
                  <td>{prettyPhone(r.number)}</td>
                  <td>{r.priority}</td>
                  <td className="small">{windowText(r)}<div className="muted">{r.timezone}</div></td>
                  <td><span className={`pill ${r.enabled ? 'pill-ok' : 'pill-warn'}`}>{r.enabled ? 'On' : 'Off'}</span></td>
                  <td>
                    <div className="row-actions">
                      <button type="button" className="btn btn-xs btn-secondary" onClick={() => void toggleEnabled(r)}>{r.enabled ? 'Turn off' : 'Turn on'}</button>
                      <button type="button" className="btn btn-xs btn-secondary" onClick={() => openEdit(r)}>Edit</button>
                      <button type="button" className="btn btn-xs btn-danger" onClick={() => void remove(r)}>Delete</button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <div className="card mt">
        <h2>🧪 Test: which rule would fire?</h2>
        <p className="help-text">Pick any moment — even a future holiday — and we’ll tell you exactly which auto-reply (if any) a new text would trigger on that number, in that timezone (daylight saving included).</p>
        <div className="form-grid">
          <Field label="Number">
            <select value={tNumber} onChange={(e) => setTNumber(Number(e.target.value))} aria-label="Tester number">
              {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
            </select>
          </Field>
          <Field label="Date & time"><input type="datetime-local" value={tWhen} onChange={(e) => setTWhen(e.target.value)} /></Field>
          <Field label="Timezone">
            <select value={tTz} onChange={(e) => setTTz(e.target.value)} aria-label="Tester timezone">
              {tzOptions(app.user?.timezone).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
            </select>
          </Field>
          <Field label="From number (optional)" hint="Lets us check cooldowns, blocks and opt-outs for that sender.">
            <input type="text" value={tPhone} onChange={(e) => setTPhone(e.target.value)} placeholder="+63 …" />
          </Field>
        </div>
        <button type="button" className="btn btn-primary" disabled={tBusy} onClick={() => void runTest()}>{tBusy ? 'Testing…' : 'Test this moment'}</button>
        {tResult && (
          <div className={tResult.would_fire ? 'auth-ok mt' : 'banner banner-info mt'} role="status" style={tResult.would_fire ? undefined : { borderRadius: 10 }}>
            {tResult.would_fire && tResult.rule ? (
              <span>✅ Rule <strong>“{tResult.rule.name}”</strong> would reply: “{tResult.rule.message}”{tResult.evaluated_local ? <span className="muted"> · evaluated as {tResult.evaluated_local}</span> : null}</span>
            ) : (
              <span>🚫 No auto-reply would fire.{tResult.reason ? ` ${tResult.reason}` : ''}{tResult.evaluated_local ? <span className="muted"> Evaluated as {tResult.evaluated_local}.</span> : null}</span>
            )}
          </div>
        )}
      </div>

      {editing && (
        <Modal title={editing === 'new' ? 'New auto-reply' : 'Edit auto-reply'} onClose={() => setEditing(null)} wide>
          <div className="form-grid">
            <Field label="Rule name"><input type="text" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="e.g. After hours" /></Field>
            <Field label="Number">
              <select value={form.sms_number_id} onChange={(e) => setForm({ ...form, sms_number_id: Number(e.target.value) })} aria-label="Auto-reply number" disabled={editing !== 'new'}>
                {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
              </select>
            </Field>
          </div>
          <Field label="Reply message" hint="Sent automatically when someone texts this number and the rule matches.">
            <textarea rows={3} value={form.message} onChange={(e) => setForm({ ...form, message: e.target.value })} />
          </Field>
          <SegmentMeter text={form.message} />
          <div className="form-grid mt">
            <Field label="Priority (lower = checked first)" hint="If two rules match, only the highest-priority one replies.">
              <input type="number" value={form.priority} onChange={(e) => setForm({ ...form, priority: Number(e.target.value) })} />
            </Field>
            <Field label="Timezone" hint="Dates and times below are in this timezone.">
              <select value={form.timezone} onChange={(e) => setForm({ ...form, timezone: e.target.value })} aria-label="Rule timezone">
                {tzOptions(form.timezone).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
              </select>
            </Field>
            <Field label="Starts on (optional)"><input type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} /></Field>
            <Field label="Ends on (optional)"><input type="date" value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} /></Field>
          </div>
          <label className="check-row">
            <input type="checkbox" checked={form.all_day} onChange={(e) => setForm({ ...form, all_day: e.target.checked })} />
            <span>All day (no time-of-day limit)</span>
          </label>
          {!form.all_day && (
            <div className="form-grid">
              <Field label="From time"><input type="time" value={form.time_start} onChange={(e) => setForm({ ...form, time_start: e.target.value })} /></Field>
              <Field label="Until time"><input type="time" value={form.time_end} onChange={(e) => setForm({ ...form, time_end: e.target.value })} /></Field>
            </div>
          )}
          <Field label="Days of the week" hint="Leave all unchecked for every day.">
            <div className="flex-gap" role="group" aria-label="Active days">
              {DAY_LABELS.map((d) => {
                const has = d.values.some((v) => form.days.includes(v));
                return (
                  <button key={d.label} type="button" className={`tab-btn ${has ? 'active' : ''}`} aria-pressed={has} onClick={() => toggleDay(d.values)}>{d.label}</button>
                );
              })}
            </div>
          </Field>
          <label className="check-row">
            <input type="checkbox" checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} />
            <span>Turn this auto-reply on right away</span>
          </label>
          <div className="flex-gap mt">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save auto-reply'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}
    </div>
  );
}

// ---------------- Scheduled ----------------
export function ScheduledPage() {
  const app = useApp();
  const [list, setList] = useState<Scheduled[]>([]);
  const [loading, setLoading] = useState(true);
  const [filter, setFilter] = useState<'upcoming' | 'failed' | 'all'>('upcoming');
  const [menuFor, setMenuFor] = useState<Scheduled | null>(null);
  const [editing, setEditing] = useState<Scheduled | null>(null);
  const [editBody, setEditBody] = useState('');
  const [editWhen, setEditWhen] = useState('');
  const [editTz, setEditTz] = useState(app.user?.timezone || 'Asia/Manila');
  const [editRec, setEditRec] = useState<'none' | 'daily' | 'weekdays' | 'monthly'>('none');
  const [editRecUntil, setEditRecUntil] = useState('');
  const [busy, setBusy] = useState('');
  const [, setNowTick] = useState(0);

  const load = useCallback(async () => {
    setLoading(true);
    try { const d = await api.get<Scheduled[]>('api/scheduled'); setList(Array.isArray(d) ? d : []); }
    catch (e) { toast(friendlyError(e, 'We couldn’t load scheduled messages just now.'), 'error'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);
  useEffect(() => {
    if (app.refreshTick === 0) return;
    void load();
  }, [app.refreshTick, load]);
  // Keep countdowns fresh and pick up sends that happened in the background.
  useEffect(() => {
    const t = window.setInterval(() => {
      setNowTick((n) => n + 1);
      if (!document.hidden) void load();
    }, 60000);
    return () => window.clearInterval(t);
  }, [load]);

  const failedMine = list.filter((s) => s.status === 'failed' && s.mine);
  const failedCount = list.filter((s) => s.status === 'failed').length;
  const upcomingCount = list.filter((s) => s.status === 'pending' || s.status === 'paused').length;
  const shown = filter === 'upcoming'
    ? list.filter((s) => s.status === 'pending' || s.status === 'paused')
    : filter === 'failed'
      ? list.filter((s) => s.status === 'failed')
      : list;

  const act = async (s: Scheduled, action: string, okMsg: string) => {
    setBusy(`${action}:${s.id}`);
    try {
      await api.post(`api/scheduled/${s.id}/${action}`, {});
      toast(okMsg, 'success');
      setMenuFor(null);
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(''); }
  };

  const retryAll = async () => {
    setBusy('retry-all');
    let ok = 0;
    for (const s of failedMine) {
      try { await api.post(`api/scheduled/${s.id}/retry`, {}); ok++; } catch { /* keep going */ }
    }
    toast(ok ? `${ok} message${ok === 1 ? '' : 's'} queued to retry now.` : 'Couldn’t retry those just now.', ok ? 'success' : 'error');
    setBusy('');
    void load();
  };

  const duplicate = async (s: Scheduled) => {
    setBusy(`duplicate:${s.id}`);
    try {
      const copy = await api.post<Scheduled>(`api/scheduled/${s.id}/duplicate`, {});
      toast(`Copied — new message scheduled for ${fmtDateTime(copy.run_at_utc, copy.timezone, app.hourCycle)}.`, 'success');
      setMenuFor(null);
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(''); }
  };

  const cancel = async (s: Scheduled) => {
    if (!window.confirm(`Cancel the scheduled message to ${s.name} for ${fmtDateTime(s.run_at_utc, s.timezone, app.hourCycle)}?`)) return;
    void act(s, 'cancel', 'Scheduled message cancelled.');
  };
  const remove = async (s: Scheduled) => {
    if (!window.confirm('Delete this scheduled message record?')) return;
    setBusy(`delete:${s.id}`);
    try { await api.delete(`api/scheduled/${s.id}`); toast('Deleted.', 'success'); setMenuFor(null); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(''); }
  };

  const openEdit = (s: Scheduled) => {
    setEditing(s);
    setEditBody(s.body);
    setEditTz(s.timezone);
    setEditWhen(wallStringInTz(s.run_at_utc, s.timezone));
    setEditRec((['daily', 'weekdays', 'monthly'].includes(s.recurrence) ? s.recurrence : 'none') as 'none' | 'daily' | 'weekdays' | 'monthly');
    setEditRecUntil(s.recurrence_until ?? '');
    setMenuFor(null);
  };
  const editCheck = editWhen ? checkScheduledWall(editWhen, editTz) : null;
  const saveEdit = async () => {
    if (!editing) return;
    if (editCheck?.gap) { toast('That clock time doesn’t exist in ' + editTz + ' (the clocks jump forward that day). Please pick a time after the jump.', 'error'); return; }
    if (editCheck?.past) { toast('That time is in the past. Please choose a future time.', 'error'); return; }
    setBusy('edit');
    try {
      await api.put(`api/scheduled/${editing.id}`, {
        body: editBody,
        run_at_local: editWhen,
        timezone: editTz,
        recurrence: editRec,
        recurrence_until: editRec !== 'none' && editRecUntil ? editRecUntil : null,
      });
      toast('Scheduled message updated.', 'success');
      setEditing(null);
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(''); }
  };

  const statusPill = (status: string) => {
    if (status === 'pending') return <span className="pill pill-accent">Queued</span>;
    if (status === 'paused') return <span className="pill pill-warn">Paused</span>;
    if (status === 'sent') return <span className="pill pill-ok">Sent</span>;
    if (status === 'cancelled') return <span className="pill pill-warn">Cancelled</span>;
    if (status === 'failed') return <span className="pill pill-bad">Failed</span>;
    return <span className="pill">{status}</span>;
  };
  const recLabel = (s: Scheduled) => {
    if (!s.recurrence || s.recurrence === 'none') return '';
    const base = s.recurrence === 'daily' ? 'Every day' : s.recurrence === 'weekdays' ? 'Weekdays' : 'Monthly';
    return s.recurrence_until ? `${base} until ${s.recurrence_until}` : base;
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>🗓️ Scheduled messages</h1>
          <p className="sub">Messages waiting to go out at a chosen time. Each is sent exactly once, even if nobody’s logged in. Tap a message’s ⋯ button for quick actions.</p>
        </div>
        <div className="page-head-actions">
          <button type="button" className="btn btn-primary" onClick={() => app.composeNew()}>✉️ New message</button>
        </div>
      </div>

      {failedMine.length > 0 && (
        <div className="banner banner-bad mb" role="alert">
          <span>⚠️ <strong>{failedMine.length} scheduled message{failedMine.length === 1 ? '' : 's'} failed to send.</strong> See the error on each row, then retry now — or open a message to send it immediately.</span>
          <button type="button" className="btn btn-xs btn-primary" disabled={busy === 'retry-all'} onClick={() => void retryAll()}>{busy === 'retry-all' ? 'Retrying…' : 'Retry all now'}</button>
        </div>
      )}

      <div className="tabs mb" role="tablist" aria-label="Scheduled filter">
        <button type="button" role="tab" aria-selected={filter === 'upcoming'} className={`tab-btn ${filter === 'upcoming' ? 'active' : ''}`} onClick={() => setFilter('upcoming')}>Upcoming ({upcomingCount})</button>
        <button type="button" role="tab" aria-selected={filter === 'failed'} className={`tab-btn ${filter === 'failed' ? 'active' : ''}`} onClick={() => setFilter('failed')}>Failed ({failedCount})</button>
        <button type="button" role="tab" aria-selected={filter === 'all'} className={`tab-btn ${filter === 'all' ? 'active' : ''}`} onClick={() => setFilter('all')}>Everything</button>
      </div>

      {loading ? <Skeleton rows={3} /> : shown.length === 0 ? (
        <EmptyState
          title={filter === 'failed' ? 'No failed sends 🎉' : 'Nothing scheduled'}
          text={filter === 'failed' ? 'Everything you scheduled has gone out (or is still waiting). Failures will appear here with a retry button.' : 'Use “Schedule” while composing to send a message later — birthdays, reminders, opening hours…'}
          action={filter === 'failed' ? undefined : <button type="button" className="btn btn-primary" onClick={() => app.composeNew()}>✉️ New message</button>}
        />
      ) : (
        <div className="table-wrap">
          <table>
            <thead><tr><th>Send at</th><th>To</th><th>From</th><th>Message</th><th>Status</th><th /></tr></thead>
            <tbody>
              {shown.map((s) => {
                const cd = (s.status === 'pending') ? countdownLabel(s.run_at_utc) : '';
                const overdue = cd.startsWith('Overdue');
                return (
                  <tr key={s.id}>
                    <td>
                      {fmtDateTime(s.run_at_utc, s.timezone, app.hourCycle)}
                      {cd && <div><span className={`pill countdown-pill ${overdue ? 'pill-bad' : ''}`}>{cd}</span></div>}
                      <div className="small muted">{s.timezone}{recLabel(s) ? ` · 🔁 ${recLabel(s)}` : ''}</div>
                    </td>
                    <td><strong>{s.name}</strong><div className="small muted">{prettyPhone(s.to_number)}</div></td>
                    <td>{prettyPhone(s.from_number)}</td>
                    <td>{s.body ? `“${s.body}”` : ''}{s.media_id ? <div className="small muted">📷 Photo {s.send_type === 'media_now' ? '(photo first, then text)' : '(with photo)'}</div> : null}{s.last_error ? <div className="small" style={{ color: 'var(--danger)' }}>{s.last_error}</div> : null}</td>
                    <td>{statusPill(s.status)}</td>
                    <td>
                      <div className="row-actions">
                        {s.conversation_id && <button type="button" className="btn btn-xs btn-secondary" onClick={() => app.openConversation(s.conversation_id as number)}>Open thread</button>}
                        <button type="button" className="btn btn-xs btn-secondary" aria-label={`Actions for message to ${s.name || s.to_number}`} aria-haspopup="dialog" onClick={() => setMenuFor(s)}>⋯ Actions</button>
                      </div>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}

      {menuFor && (
        <Modal title={`Message to ${menuFor.name || prettyPhone(menuFor.to_number)}`} onClose={() => setMenuFor(null)}>
          <p className="help-text">
            {menuFor.body ? <>“{menuFor.body}”<br /></> : null}
            {statusPill(menuFor.status)}{' '}
            sends {fmtDateTime(menuFor.run_at_utc, menuFor.timezone, app.hourCycle)} ({menuFor.timezone})
            {menuFor.status === 'pending' ? ` · ${countdownLabel(menuFor.run_at_utc)}` : ''}
            {recLabel(menuFor) ? <> · 🔁 {recLabel(menuFor)}</> : null}
          </p>
          {menuFor.last_error && <p className="field-hint warn-text">{menuFor.last_error}</p>}
          <div className="sheet-actions">
            {(menuFor.status === 'pending' || menuFor.status === 'paused') && menuFor.mine && (
              <>
                <button type="button" disabled={busy !== ''} onClick={() => openEdit(menuFor)}>🕐 <span>Edit time &amp; message<span className="sheet-desc">Change when it sends{menuFor.status === 'paused' ? ' — it stays paused until you resume' : ''}</span></span></button>
                <button type="button" disabled={busy !== ''} onClick={() => void act(menuFor, 'send-now', 'Sending that message now.')}>🚀 <span>Send now<span className="sheet-desc">Send immediately instead of waiting</span></span></button>
                {menuFor.status === 'pending' ? (
                  <button type="button" disabled={busy !== ''} onClick={() => void act(menuFor, 'pause', 'Paused — it won’t send until you resume it.')}>⏸ <span>Pause<span className="sheet-desc">Hold it in the queue</span></span></button>
                ) : (
                  <button type="button" disabled={busy !== ''} onClick={() => void act(menuFor, 'resume', 'Resumed — it’s back in the queue.')}>▶ <span>Resume<span className="sheet-desc">Put it back in the queue</span></span></button>
                )}
              </>
            )}
            {menuFor.status === 'failed' && menuFor.mine && (
              <button type="button" disabled={busy !== ''} onClick={() => void act(menuFor, 'retry', 'Retrying that message now.')}>↻ <span>Retry now<span className="sheet-desc">Try sending again right away</span></span></button>
            )}
            {menuFor.mine && (
              <button type="button" disabled={busy !== ''} onClick={() => void duplicate(menuFor)}>⧉ <span>Duplicate<span className="sheet-desc">Copy this message with a fresh schedule</span></span></button>
            )}
            {menuFor.conversation_id && (
              <button type="button" onClick={() => { setMenuFor(null); app.openConversation(menuFor.conversation_id as number); }}>💬 <span>Open thread<span className="sheet-desc">See the conversation with this recipient</span></span></button>
            )}
            {(menuFor.status === 'pending' || menuFor.status === 'paused') && menuFor.mine && (
              <button type="button" disabled={busy !== ''} style={{ color: 'var(--danger)' }} onClick={() => void cancel(menuFor)}>✕ <span>Cancel scheduled send<span className="sheet-desc">It will never be sent</span></span></button>
            )}
            {(menuFor.status === 'failed' || menuFor.status === 'cancelled' || menuFor.status === 'sent') && menuFor.mine && (
              <button type="button" disabled={busy !== ''} onClick={() => void remove(menuFor)}>🗑 <span>Delete record<span className="sheet-desc">Remove this row from history</span></span></button>
            )}
            {!menuFor.mine && <p className="help-text">This was scheduled by a teammate — only they can change it.</p>}
          </div>
        </Modal>
      )}

      {editing && (
        <Modal title="Edit scheduled message" onClose={() => setEditing(null)}>
          <Field label="Message"><textarea rows={3} value={editBody} onChange={(e) => setEditBody(e.target.value)} /></Field>
          <SegmentMeter text={editBody} />
          <div className="form-grid mt">
            <Field label="Send on"><input type="datetime-local" value={editWhen} onChange={(e) => setEditWhen(e.target.value)} aria-label="Send on" /></Field>
            <Field label="Timezone">
              <select value={editTz} onChange={(e) => setEditTz(e.target.value)} aria-label="Timezone">
                {tzOptions(editTz).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
              </select>
            </Field>
          </div>
          <div className="mt" style={{ marginBottom: 8 }}>
            <SchedulePresets value={editWhen} onChange={setEditWhen} timezone={editTz} />
          </div>
          <ScheduleTimeWarning wall={editWhen} timezone={editTz} userTimezone={app.user?.timezone} />
          <label className="check-row">
            <input type="checkbox" checked={editRec !== 'none'} onChange={(e) => setEditRec(e.target.checked ? 'daily' : 'none')} />
            <span>Repeat this message</span>
          </label>
          {editRec !== 'none' && (
            <div className="flex-gap" style={{ marginTop: 4 }}>
              <select value={editRec} onChange={(e) => setEditRec(e.target.value as 'daily' | 'weekdays' | 'monthly')} style={{ width: 'auto' }} aria-label="Repeat pattern">
                <option value="daily">Every day</option>
                <option value="weekdays">Weekdays (Mon–Fri)</option>
                <option value="monthly">Monthly</option>
              </select>
              <label className="small muted">until (optional)
                <input type="date" value={editRecUntil} onChange={(e) => setEditRecUntil(e.target.value)} style={{ width: 'auto', marginLeft: 6 }} aria-label="Repeat until date" />
              </label>
            </div>
          )}
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={busy === 'edit' || !editWhen || !!editCheck?.past || !!editCheck?.gap} onClick={() => void saveEdit()}>{busy === 'edit' ? 'Saving…' : 'Save changes'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}
    </div>
  );
}


// ---------------- Templates ----------------
export function TemplatesPage() {
  const app = useApp();
  const isAdmin = app.user?.role === 'super_admin';
  const [list, setList] = useState<Template[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<Template | 'new' | null>(null);
  const [title, setTitle] = useState('');
  const [body, setBody] = useState('');
  const [scope, setScope] = useState<'personal' | 'global'>('personal');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try { const d = await api.get<Template[]>('api/templates'); setList(Array.isArray(d) ? d : []); }
    catch (e) { toast(friendlyError(e, 'We couldn’t load templates just now.'), 'error'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const openNew = () => { setTitle(''); setBody(''); setScope('personal'); setEditing('new'); };
  const openEdit = (t: Template) => { setTitle(t.title); setBody(t.body); setScope(t.scope); setEditing(t); };

  const save = async () => {
    if (!title.trim() || !body.trim()) { toast('Please give the template a title and a message.', 'error'); return; }
    setBusy(true);
    try {
      if (editing === 'new') await api.post('api/templates', { title: title.trim(), body, scope });
      else await api.put(`api/templates/${(editing as Template).id}`, { title: title.trim(), body });
      toast('Template saved.', 'success');
      setEditing(null); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const remove = async (t: Template) => {
    if (!window.confirm(`Delete template “${t.title}”?`)) return;
    try { await api.delete(`api/templates/${t.id}`); toast('Template deleted.', 'success'); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>📝 Templates</h1>
          <p className="sub">Reusable messages. “Shared” templates are available to everyone; personal ones are just yours.</p>
        </div>
        <div className="page-head-actions">
          <button type="button" className="btn btn-primary" onClick={openNew}>+ New template</button>
        </div>
      </div>

      {loading ? <Skeleton rows={3} /> : list.length === 0 ? (
        <EmptyState title="No templates yet" text="Save your most-used messages here, then insert them in one tap while composing." action={<button type="button" className="btn btn-primary" onClick={openNew}>+ New template</button>} />
      ) : (
        <div className="grid-2">
          {list.map((t) => (
            <div className="card" key={t.id}>
              <div className="flex-gap">
                <h3 style={{ margin: 0 }}>{t.title}</h3>
                <span className={`pill ${t.scope === 'global' ? 'pill-accent' : ''}`}>{t.scope === 'global' ? 'Shared' : 'Mine'}</span>
                <span className="spacer" />
                <button type="button" className="btn btn-xs btn-primary" onClick={() => app.composeNew({ body: t.body })}>Use</button>
                {t.mine && <button type="button" className="btn btn-xs btn-secondary" onClick={() => openEdit(t)}>Edit</button>}
                {t.mine && <button type="button" className="btn btn-xs btn-danger" onClick={() => void remove(t)}>Delete</button>}
              </div>
              <p className="help-text" style={{ whiteSpace: 'pre-wrap' }}>{t.body}</p>
              <SegmentMeter text={t.body} />
            </div>
          ))}
        </div>
      )}

      {editing && (
        <Modal title={editing === 'new' ? 'New template' : 'Edit template'} onClose={() => setEditing(null)}>
          <Field label="Title"><input type="text" value={title} onChange={(e) => setTitle(e.target.value)} placeholder="e.g. Appointment reminder" /></Field>
          <Field label="Message"><textarea rows={4} value={body} onChange={(e) => setBody(e.target.value)} /></Field>
          <SegmentMeter text={body} />
          {editing === 'new' && (
            <Field label="Who can use this?" hint={isAdmin ? 'Shared templates appear for everyone.' : 'Only administrators can create shared templates.'}>
              <select value={scope} onChange={(e) => setScope(e.target.value as 'personal' | 'global')} disabled={!isAdmin}>
                <option value="personal">Only me</option>
                <option value="global">Everyone (shared)</option>
              </select>
            </Field>
          )}
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save template'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}
      <p className="help-text mt">Tip: templates also appear in the composer — tap <strong>📝 Templates</strong> while writing a message.</p>
    </div>
  );
}

// ---------------- Preferences ----------------
export function PreferencesPage() {
  const app = useApp();
  const [displayName, setDisplayName] = useState(app.user?.display_name || '');
  const [timezone, setTimezone] = useState(app.user?.timezone || 'Asia/Manila');
  const [timeFormat, setTimeFormat] = useState(app.user?.time_format === '24' ? '24' : '12');
  const [browserNotif, setBrowserNotif] = useState(!!app.user?.browser_notifications);
  const [emailPrefs, setEmailPrefs] = useState<Record<number, boolean>>({});
  const [curPass, setCurPass] = useState('');
  const [newPass, setNewPass] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const m: Record<number, boolean> = {};
    app.numbers.forEach((n) => { m[n.id] = n.email_enabled; });
    setEmailPrefs(m);
  }, [app.numbers]);

  const saveProfile = async () => {
    setBusy(true);
    try {
      await api.post('api/account/preferences', { display_name: displayName, timezone, time_format: timeFormat, browser_notifications: browserNotif });
      setDateTimeDefaults(timezone, timeFormat === '24' ? 'h23' : 'h12');
      app.setUser({ ...app.user, display_name: displayName, timezone, time_format: timeFormat, browser_notifications: browserNotif });
      toast('Preferences saved.', 'success');
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const saveEmailPrefs = async () => {
    setBusy(true);
    try {
      await api.post('api/account/preferences', { email_prefs: emailPrefs });
      await app.refreshNumbers();
      toast('Email notification settings saved.', 'success');
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const changePassword = async () => {
    if (newPass.length < 8) { toast('Please choose a password at least 8 characters long.', 'error'); return; }
    setBusy(true);
    try {
      await api.post('api/auth/change-password', { current_password: curPass, password: newPass, new_password: newPass });
      toast('Password changed. Use it next time you sign in.', 'success');
      setCurPass(''); setNewPass('');
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const enableBrowser = async (on: boolean) => {
    setBrowserNotif(on);
    if (on && 'Notification' in window && Notification.permission === 'default') {
      try { await Notification.requestPermission(); } catch { /* ignore */ }
    }
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>⚙️ Preferences</h1>
          <p className="sub">Signed in as {app.user?.email}.</p>
        </div>
      </div>

      <div className="grid-2">
        <div className="card">
          <h2>Your profile</h2>
          <Field label="Display name" hint="Shown to teammates on shared numbers next to messages you send.">
            <input type="text" value={displayName} onChange={(e) => setDisplayName(e.target.value)} />
          </Field>
          <Field label="Timezone" hint="Used for message times and as the default when scheduling.">
            <select value={timezone} onChange={(e) => setTimezone(e.target.value)} aria-label="Your timezone">
              {tzOptions(timezone).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
            </select>
          </Field>
          <Field label="Time format" hint="How clock times are shown everywhere (message times, scheduled sends, dashboards).">
            <select value={timeFormat} onChange={(e) => setTimeFormat(e.target.value)} aria-label="Time format">
              <option value="12">12-hour — 9:15 AM</option>
              <option value="24">24-hour — 09:15</option>
            </select>
          </Field>
          <label className="check-row">
            <input type="checkbox" checked={browserNotif} onChange={(e) => void enableBrowser(e.target.checked)} />
            <span>Browser notifications for new messages (while this tab is open)</span>
          </label>
          <div className="flex-gap mt">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void saveProfile()}>Save profile</button>
            <button type="button" className="btn btn-secondary" onClick={app.toggleTheme}>{app.theme === 'dark' ? '☀️ Switch to light mode' : '🌙 Switch to dark mode'}</button>
          </div>
        </div>

        <div className="card">
          <h2>Change password</h2>
          <Field label="Current password"><input type="password" value={curPass} onChange={(e) => setCurPass(e.target.value)} autoComplete="current-password" /></Field>
          <Field label="New password" hint="At least 8 characters."><input type="password" value={newPass} onChange={(e) => setNewPass(e.target.value)} autoComplete="new-password" /></Field>
          <button type="button" className="btn btn-primary" disabled={busy || !curPass || !newPass} onClick={() => void changePassword()}>Change password</button>
        </div>
      </div>

      <div className="card">
        <h2>✉️ Email notifications</h2>
        <p className="help-text">When a text or photo arrives on a number, we can email you about it (photos attached when small enough). Choose per number:</p>
        {app.numbers.length === 0 ? <p className="help-text">No numbers assigned yet.</p> : (
          <>
            {app.numbers.map((n) => (
              <label key={n.id} className="check-row">
                <input type="checkbox" checked={!!emailPrefs[n.id]} onChange={(e) => setEmailPrefs({ ...emailPrefs, [n.id]: e.target.checked })} />
                <span>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</span>
              </label>
            ))}
            <button type="button" className="btn btn-primary mt" disabled={busy} onClick={() => void saveEmailPrefs()}>Save email settings</button>
          </>
        )}
      </div>

      <div className="card">
        <h2>Your numbers</h2>
        {app.numbers.length === 0 ? <p className="help-text">None assigned yet — ask an administrator.</p> : (
          <div className="flex-gap">
            {app.numbers.map((n) => (
              <span key={n.id} className="pill" title={`${n.domain || ''} ${n.ns_user ? '· NetSapiens user ' + n.ns_user : ''}`}>{prettyPhone(n.number)}{n.label ? ` · ${n.label}` : ''}{n.mms_capable ? ' · 📷' : ''}</span>
            ))}
          </div>
        )}
        <p className="help-text mt">📷 means the number can send photos. Numbers without a linked NetSapiens user can’t send yet — an administrator can fix that under Admin → Numbers.</p>
      </div>
    </div>
  );
}

// ---------------- Search ----------------
interface SearchHit {
  id: number; conversation_id: number; direction: string; body: string; sent_at: string; type?: string;
  media?: { id: number } | null; remote_number?: string; remote_name?: string; contact_name?: string; name?: string;
  sms_number?: string; number_e164?: string;
}

export function SearchPage() {
  const app = useApp();
  const [q, setQ] = useState('');
  const [numberId, setNumberId] = useState('');
  const [direction, setDirection] = useState('');
  const [folderId, setFolderId] = useState('');
  const [read, setRead] = useState('');
  const [hasAtt, setHasAtt] = useState(false);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [folders, setFolders] = useState<Folder[]>([]);
  const [hits, setHits] = useState<SearchHit[] | null>(null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    api.get<Folder[]>('api/folders').then((f) => setFolders(Array.isArray(f) ? f : [])).catch(() => { /* ignore */ });
  }, []);

  const run = async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      if (q.trim()) params.set('q', q.trim());
      if (numberId) params.set('number_id', numberId);
      if (direction) params.set('direction', direction);
      if (folderId) params.set('folder_id', folderId);
      if (read) params.set('read', read);
      if (hasAtt) params.set('has_attachment', '1');
      if (from) params.set('from', from);
      if (to) params.set('to', to + ' 23:59:59');
      const res = await api.get<{ messages: SearchHit[]; conversations?: unknown }>(`api/search?${params.toString()}`);
      setHits(Array.isArray(res.messages) ? res.messages : []);
    } catch (e) { toast(friendlyError(e, 'Search didn’t work just now. Please try again.'), 'error'); setHits([]); }
    finally { setLoading(false); }
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>🔎 Search messages</h1>
          <p className="sub">Search everything you can see — words in messages, names, numbers — with filters.</p>
        </div>
      </div>

      <div className="card">
        <div className="form-grid">
          <Field label="Words, name or number">
            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="e.g. delivery, Maria, +63…" onKeyDown={(e) => { if (e.key === 'Enter') void run(); }} />
          </Field>
          <Field label="Your number">
            <select value={numberId} onChange={(e) => setNumberId(e.target.value)} aria-label="Search number">
              <option value="">All my numbers</option>
              {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
            </select>
          </Field>
          <Field label="Direction">
            <select value={direction} onChange={(e) => setDirection(e.target.value)}>
              <option value="">Received or sent</option>
              <option value="in">Received by you</option>
              <option value="out">Sent by you</option>
            </select>
          </Field>
          <Field label="Folder">
            <select value={folderId} onChange={(e) => setFolderId(e.target.value)}>
              <option value="">Any folder</option>
              {folders.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
            </select>
          </Field>
          <Field label="Read state">
            <select value={read} onChange={(e) => setRead(e.target.value)}>
              <option value="">Read or unread</option>
              <option value="unread">Unread</option>
              <option value="read">Read</option>
            </select>
          </Field>
          <Field label="Date range">
            <div className="flex-gap">
              <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From date" style={{ flex: 1 }} />
              <input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label="To date" style={{ flex: 1 }} />
            </div>
          </Field>
        </div>
        <label className="check-row">
          <input type="checkbox" checked={hasAtt} onChange={(e) => setHasAtt(e.target.checked)} />
          <span>Only messages with a photo attached</span>
        </label>
        <button type="button" className="btn btn-primary" disabled={loading} onClick={() => void run()}>{loading ? 'Searching…' : '🔎 Search'}</button>
      </div>

      {loading ? <SpinnerBlock label="Searching…" /> : hits === null ? (
        <EmptyState title="Find anything" text="Type a word from a message, or use the filters above. Results open the full conversation." />
      ) : hits.length === 0 ? (
        <EmptyState title="No matches" text="Try different words, or widen the date range and filters." />
      ) : (
        <div>
          <p className="help-text mb">{hits.length} result(s) — newest first. Tap one to open the conversation.</p>
          <div className="card" style={{ padding: '4px 16px' }}>
            {hits.map((m) => (
              <button key={m.id} type="button" className="search-result" style={{ display: 'block', width: '100%', textAlign: 'left', background: 'none', border: 0, borderBottom: '1px solid var(--border)', color: 'var(--text)', cursor: 'pointer', padding: '12px 4px' }}
                onClick={() => app.openConversation(m.conversation_id)}>
                <div className="flex-gap">
                  <strong>{m.contact_name || m.name || prettyPhone(m.remote_number || '') || 'Conversation'}</strong>
                  <span className="muted small">{prettyPhone(m.remote_number || '')} · {fmtDateTime(m.sent_at)}</span>
                  <span className={`pill ${m.direction === 'in' ? 'pill-accent' : 'pill-ok'}`}>{m.direction === 'in' ? 'Received' : 'Sent'}</span>
                  {m.media ? <span className="pill">📷 Photo</span> : null}
                </div>
                <div className="help-text" style={{ marginTop: 4 }}>{m.body || (m.media ? '📷 Photo message' : '—')}</div>
              </button>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
