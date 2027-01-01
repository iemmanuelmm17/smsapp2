import React, { useCallback, useEffect, useState } from 'react';
import { api, downloadFile } from './api';
import { useApp } from './context';
import { EmptyState, Field, Modal, Skeleton, SpinnerBlock, friendlyError, toast } from './components';
import { bytesLabel, fmtDateTime, prettyPhone, tzOptions } from './util';

interface AdminUser {
  id: number; email: string; display_name: string; role: string; is_active: boolean; timezone: string;
  time_format?: string; created_at: string; last_login_at: string | null; sms_numbers: string[]; ns_users: string[];
  sms_number_ids?: number[]; ns_user_ids?: number[];
}
interface NsNumber {
  id: number; number: string; label: string; domain_id: number | null; domain: string;
  ns_user_id: number | null; ns_user: string; carrier: string; application: string; dest: string;
  mms_capable: boolean; is_active: boolean;
}
interface NsUser { id: number; domain_id: number; domain: string; ns_user: string; display_name: string; email: string }
interface NsDomain { id: number; domain: string; description: string }
interface Paged<T> { items: T[]; total: number; page: number; per_page: number; pages: number }

function ResultBox({ data, error }: { data: unknown; error?: string }) {
  if (error) return <div className="auth-error" role="alert">{error}</div>;
  if (data === null || data === undefined) return null;
  return <pre className="detail">{typeof data === 'string' ? data : JSON.stringify(data, null, 2)}</pre>;
}

// ---------------- System dashboard ----------------
function SystemDashboard() {
  const [data, setData] = useState<Record<string, any> | null>(null);
  const [loading, setLoading] = useState(true);
  const load = useCallback(async () => {
    setLoading(true);
    try { setData(await api.get<Record<string, any>>('api/admin/dashboard')); }
    catch (e) { toast(friendlyError(e, 'We couldn’t load the system overview.'), 'error'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  if (loading && !data) return <Skeleton rows={4} />;
  if (!data) return <EmptyState title="No data yet" text="The overview will appear once there’s activity." />;

  const t = data.totals ?? {};
  const jobsByType: Array<[string, Record<string, number>]> = Object.entries(data.jobs_by_type ?? {});
  const wh = data.webhook ?? {};

  return (
    <>
      <div className="grid-stats">
        <div className="stat-card"><div className="stat-num">{t.users ?? 0}</div><div className="stat-label">Active users</div></div>
        <div className="stat-card"><div className="stat-num">{t.numbers ?? 0}</div><div className="stat-label">SMS numbers</div></div>
        <div className="stat-card"><div className="stat-num">{t.conversations ?? 0}</div><div className="stat-label">Conversations</div></div>
        <div className="stat-card"><div className="stat-num">{t.messages ?? 0}</div><div className="stat-label">Messages stored</div></div>
        <div className="stat-card"><div className="stat-num">{t.scheduled_pending ?? 0}</div><div className="stat-label">Scheduled waiting</div></div>
      </div>

      <div className="grid-2">
        <div className="card">
          <h2>📬 Webhook health</h2>
          <p className="help-text">
            Events received in the last 24h: <strong>{wh.events_24h ?? 0}</strong><br />
            {wh.last_received_at ? <>Last event: {fmtDateTime(wh.last_received_at)}</> : 'No events received yet.'}<br />
            {wh.last_error ? <span style={{ color: 'var(--danger)' }}>Last processing problem: {String(wh.last_error)}</span> : 'No recent processing errors.'}
          </p>
          <h3 className="mt">Subscriptions we track</h3>
          {(data.subscriptions ?? []).length === 0 ? <p className="help-text">None tracked yet — open Test tools → Subscriptions and press “Set up / renew subscriptions”.</p> : (
            <div className="table-wrap" style={{ border: 0 }}>
              <table>
                <thead><tr><th>Model</th><th>Filter</th><th>Status</th><th>Expires</th></tr></thead>
                <tbody>
                  {(data.subscriptions ?? []).map((s: any, i: number) => (
                    <tr key={i}><td>{s.model}</td><td className="small">{s.domain_filter || '—'}{s.user_filter ? ' / ' + s.user_filter : ''}</td><td><span className="pill">{s.status}</span></td><td className="small">{s.expires_at ? fmtDateTime(s.expires_at) : '—'}</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>

        <div className="card">
          <h2>🧰 Background jobs</h2>
          <p className="help-text">
            Queued: <strong>{data.jobs?.queued ?? 0}</strong> · Processing: <strong>{data.jobs?.processing ?? 0}</strong> · Failed: <strong>{data.jobs?.failed ?? 0}</strong><br />
            Failed emails waiting on record: <strong style={{ color: data.email_failed ? 'var(--danger)' : undefined }}>{data.email_failed ?? 0}</strong>
          </p>
          {jobsByType.length > 0 && (
            <div className="table-wrap mt" style={{ border: 0 }}>
              <table>
                <thead><tr><th>Job type</th><th>Queued</th><th>Processing</th><th>Failed</th></tr></thead>
                <tbody>
                  {jobsByType.map(([type, counts]) => (
                    <tr key={type}><td>{type}</td><td>{counts.queued ?? 0}</td><td>{counts.processing ?? 0}</td><td>{counts.failed ?? 0}</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <h3 className="mt">Most recent problems</h3>
          {(data.recent_errors ?? []).length === 0 ? <p className="help-text">Nothing flagged. 🎉</p> : (
            <div className="table-wrap" style={{ border: 0 }}>
              <table>
                <thead><tr><th>When</th><th>Ref</th><th>What</th></tr></thead>
                <tbody>
                  {(data.recent_errors ?? []).map((e: any, i: number) => (
                    <tr key={i}><td className="small">{fmtDateTime(e.created_at)}</td><td className="small">{e.ref_id}</td><td className="small"><strong>{e.action}</strong> — {e.summary}</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>
    </>
  );
}

// ---------------- Users ----------------
function UsersAdmin() {
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [allNumbers, setAllNumbers] = useState<NsNumber[]>([]);
  const [allNsUsers, setAllNsUsers] = useState<NsUser[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<AdminUser | 'new' | null>(null);
  const [assignFor, setAssignFor] = useState<AdminUser | null>(null);
  const [pwFor, setPwFor] = useState<AdminUser | null>(null);
  const [form, setForm] = useState({ email: '', display_name: '', password: '', role: 'user', timezone: 'Asia/Manila', time_format: '12', is_active: true });
  const [selNums, setSelNums] = useState<number[]>([]);
  const [selNs, setSelNs] = useState<number[]>([]);
  const [newPw, setNewPw] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const [u, n, ns] = await Promise.all([
        api.get<AdminUser[]>('api/admin/users'),
        api.get<Paged<NsNumber>>('api/admin/ns/numbers?per_page=1000').then((r) => r?.items ?? []).catch(() => [] as NsNumber[]),
        api.get<Paged<NsUser>>('api/admin/ns/users?per_page=1000').then((r) => r?.items ?? []).catch(() => [] as NsUser[]),
      ]);
      setUsers(Array.isArray(u) ? u : []);
      setAllNumbers(Array.isArray(n) ? n : []);
      setAllNsUsers(Array.isArray(ns) ? ns : []);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load users.'), 'error'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const openNew = () => {
    setForm({ email: '', display_name: '', password: '', role: 'user', timezone: 'Asia/Manila', time_format: '12', is_active: true });
    setEditing('new');
  };
  const openEdit = (u: AdminUser) => {
    setForm({ email: u.email, display_name: u.display_name, password: '', role: u.role, timezone: u.timezone, time_format: u.time_format === '24' ? '24' : '12', is_active: u.is_active });
    setEditing(u);
  };
  const openAssign = (u: AdminUser) => {
    setAssignFor(u);
    setSelNums(u.sms_number_ids ?? []);
    setSelNs(u.ns_user_ids ?? []);
  };

  const saveUser = async () => {
    setBusy(true);
    try {
      if (editing === 'new') {
        await api.post('api/admin/users', { email: form.email.trim(), display_name: form.display_name, password: form.password, role: form.role, timezone: form.timezone });
        toast('User created. Now assign their numbers and NetSapiens user.', 'success');
      } else {
        await api.put(`api/admin/users/${(editing as AdminUser).id}`, { display_name: form.display_name, role: form.role, timezone: form.timezone, time_format: form.time_format, is_active: form.is_active });
        toast('User updated.', 'success');
      }
      setEditing(null); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const saveAssign = async () => {
    if (!assignFor) return;
    setBusy(true);
    try {
      await api.post(`api/admin/users/${assignFor.id}/assignments`, { sms_number_ids: selNums, ns_user_ids: selNs });
      toast('Assignments saved. New email prefs default to ON for newly assigned numbers.', 'success');
      setAssignFor(null); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const act = async (u: AdminUser, action: 'activate' | 'deactivate') => {
    try { await api.post(`api/admin/users/${u.id}/${action}`, {}); toast(action === 'activate' ? 'User activated.' : 'User deactivated and signed out everywhere.', 'success'); void load(); }
    catch (e) { toast(friendlyError(e), 'error'); }
  };

  const setPw = async () => {
    if (!pwFor || newPw.length < 8) { toast('Please choose a password at least 8 characters long.', 'error'); return; }
    setBusy(true);
    try {
      await api.post(`api/admin/users/${pwFor.id}/password`, { password: newPw });
      toast(`Password reset for ${pwFor.email}. They’ll need to sign in again.`, 'success');
      setPwFor(null); setNewPw(''); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  const toggleIn = (arr: number[], set: (v: number[]) => void, id: number) =>
    set(arr.includes(id) ? arr.filter((x) => x !== id) : [...arr, id]);

  if (loading) return <Skeleton rows={4} />;

  return (
    <>
      <div className="flex-gap mb">
        <span className="help-text">{users.length} account(s). Regular users only ever see their assigned NetSapiens user(s) and number(s).</span>
        <span className="spacer" />
        <button type="button" className="btn btn-primary" onClick={openNew}>+ Add user</button>
      </div>
      <div className="table-wrap">
        <table>
          <thead><tr><th>User</th><th>Role</th><th>SMS numbers</th><th>NetSapiens user(s)</th><th>Status</th><th /></tr></thead>
          <tbody>
            {users.map((u) => (
              <tr key={u.id}>
                <td><strong>{u.display_name || u.email}</strong><div className="small muted">{u.email} · {u.timezone}</div><div className="small muted">Last sign-in: {u.last_login_at ? fmtDateTime(u.last_login_at) : 'never'}</div></td>
                <td><span className={`pill ${u.role === 'super_admin' ? 'pill-accent' : ''}`}>{u.role === 'super_admin' ? 'Super admin' : 'User'}</span></td>
                <td className="small">{u.sms_numbers.length ? u.sms_numbers.join(', ') : <span className="muted">none assigned</span>}</td>
                <td className="small">{u.ns_users.length ? u.ns_users.join(', ') : <span className="muted">none assigned</span>}</td>
                <td><span className={`pill ${u.is_active ? 'pill-ok' : 'pill-bad'}`}>{u.is_active ? 'Active' : 'Inactive'}</span></td>
                <td>
                  <div className="row-actions">
                    <button type="button" className="btn btn-xs btn-primary" onClick={() => openAssign(u)}>Assign numbers</button>
                    <button type="button" className="btn btn-xs btn-secondary" onClick={() => openEdit(u)}>Edit</button>
                    <button type="button" className="btn btn-xs btn-secondary" onClick={() => { setPwFor(u); setNewPw(''); }}>Password</button>
                    {u.is_active
                      ? <button type="button" className="btn btn-xs btn-danger" onClick={() => void act(u, 'deactivate')}>Deactivate</button>
                      : <button type="button" className="btn btn-xs btn-secondary" onClick={() => void act(u, 'activate')}>Activate</button>}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {editing && (
        <Modal title={editing === 'new' ? 'Add user' : 'Edit user'} onClose={() => setEditing(null)}>
          {editing === 'new' && (
            <>
              <Field label="Email (sign-in)"><input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} placeholder="person@company.com" /></Field>
              <Field label="Initial password" hint="At least 8 characters. Share it securely — they can change it in Preferences."><input type="password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} /></Field>
            </>
          )}
          <Field label="Display name"><input type="text" value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} /></Field>
          <div className="form-grid">
            <Field label="Role">
              <select value={form.role} onChange={(e) => setForm({ ...form, role: e.target.value })}>
                <option value="user">User</option>
                <option value="super_admin">Super administrator</option>
              </select>
            </Field>
            <Field label="Timezone">
              <select value={form.timezone} onChange={(e) => setForm({ ...form, timezone: e.target.value })} aria-label="User timezone">
                {tzOptions(form.timezone).map((tz) => <option key={tz} value={tz}>{tz}</option>)}
              </select>
            </Field>
            <Field label="Time format">
              <select value={form.time_format} onChange={(e) => setForm({ ...form, time_format: e.target.value })} aria-label="User time format">
                <option value="12">12-hour — 9:15 AM</option>
                <option value="24">24-hour — 09:15</option>
              </select>
            </Field>
          </div>
          {editing !== 'new' && (
            <label className="check-row"><input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} /><span>Active (can sign in)</span></label>
          )}
          <div className="flex-gap mt">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void saveUser()}>{busy ? 'Saving…' : 'Save user'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}

      {assignFor && (
        <Modal title={`Assign numbers — ${assignFor.email}`} onClose={() => setAssignFor(null)} wide>
          <p className="help-text">Tick the SMS numbers this user may use, and the NetSapiens user(s) their outbound messages should be sent as. Saving replaces the current assignment.</p>
          <h3>SMS numbers</h3>
          <div className="assign-list">
            {allNumbers.length === 0 && <p className="help-text">No numbers synced yet — use “Sync reference data” on the Numbers tab first.</p>}
            {allNumbers.map((n) => (
              <label key={n.id} className="check-row">
                <input type="checkbox" checked={selNums.includes(n.id)} onChange={() => toggleIn(selNums, setSelNums, n.id)} />
                <span>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''} <span className="muted small">({n.domain || 'no domain'}{n.ns_user ? ' · ' + n.ns_user : ''})</span></span>
              </label>
            ))}
          </div>
          <h3>NetSapiens users (sender identity)</h3>
          <div className="assign-list">
            {allNsUsers.length === 0 && <p className="help-text">No NetSapiens users synced yet.</p>}
            {allNsUsers.map((u) => (
              <label key={u.id} className="check-row">
                <input type="checkbox" checked={selNs.includes(u.id)} onChange={() => toggleIn(selNs, setSelNs, u.id)} />
                <span>{u.ns_user}@{u.domain}{u.display_name ? <span className="muted small"> · {u.display_name}</span> : null}</span>
              </label>
            ))}
          </div>
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void saveAssign()}>{busy ? 'Saving…' : 'Save assignments'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setAssignFor(null)}>Cancel</button>
          </div>
        </Modal>
      )}

      {pwFor && (
        <Modal title={`Reset password — ${pwFor.email}`} onClose={() => setPwFor(null)}>
          <Field label="New password" hint="They’ll be signed out everywhere and use this next time."><input type="password" value={newPw} onChange={(e) => setNewPw(e.target.value)} /></Field>
          <div className="flex-gap">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void setPw()}>Reset password</button>
            <button type="button" className="btn btn-secondary" onClick={() => setPwFor(null)}>Cancel</button>
          </div>
        </Modal>
      )}
    </>
  );
}

// ---------------- Numbers ----------------
function NumbersAdmin() {
  const [numbers, setNumbers] = useState<NsNumber[]>([]);
  const [nsUsers, setNsUsers] = useState<NsUser[]>([]);
  const [domains, setDomains] = useState<NsDomain[]>([]);
  const [loading, setLoading] = useState(true);
  const [busyList, setBusyList] = useState(false);
  const [editing, setEditing] = useState<NsNumber | null>(null);
  const [label, setLabel] = useState('');
  const [nsUserId, setNsUserId] = useState('');
  const [isActive, setIsActive] = useState(true);
  const [mmsCap, setMmsCap] = useState(true);
  const [busy, setBusy] = useState(false);
  const [syncBusy, setSyncBusy] = useState('');
  // Server-side filtering + pagination
  const [domainId, setDomainId] = useState('');
  const [search, setSearch] = useState('');
  const [debSearch, setDebSearch] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);
  const [total, setTotal] = useState(0);
  const [pages, setPages] = useState(1);

  useEffect(() => {
    const t = setTimeout(() => setDebSearch(search.trim()), 300);
    return () => clearTimeout(t);
  }, [search]);
  useEffect(() => { setPage(1); }, [domainId, debSearch, perPage]);

  const load = useCallback(async () => {
    setBusyList(true);
    try {
      const qs = new URLSearchParams();
      if (domainId) qs.set('domain_id', domainId);
      if (debSearch) qs.set('q', debSearch);
      qs.set('page', String(page));
      qs.set('per_page', String(perPage));
      const r = await api.get<Paged<NsNumber>>(`api/admin/ns/numbers?${qs.toString()}`);
      setNumbers(Array.isArray(r.items) ? r.items : []);
      setTotal(r.total ?? 0);
      setPages(r.pages ?? 1);
      if (r.pages && page > r.pages) setPage(r.pages);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load numbers.'), 'error'); }
    finally { setBusyList(false); setLoading(false); }
  }, [domainId, debSearch, page, perPage]);
  useEffect(() => { void load(); }, [load]);

  // Domains (filter dropdown) + NS users (edit dropdown) load once.
  useEffect(() => {
    api.get<NsDomain[]>('api/admin/ns/domains').then((d) => setDomains(Array.isArray(d) ? d : [])).catch(() => { /* ignore */ });
    api.get<Paged<NsUser>>('api/admin/ns/users?per_page=1000').then((r) => setNsUsers(r?.items ?? [])).catch(() => { /* ignore */ });
  }, []);

  const syncRef = async () => {
    setSyncBusy('ref');
    try {
      await api.post('api/admin/sync/reference', {});
      toast('Reference data synced from NetSapiens (domains, users, numbers).', 'success');
      void load();
    } catch (e) { toast(friendlyError(e, 'Sync didn’t finish — check the connection in Test tools.'), 'error'); }
    finally { setSyncBusy(''); }
  };
  const syncThreads = async () => {
    setSyncBusy('threads');
    toast('Thread sync started for all NetSapiens users. This runs in the background — inboxes fill in over the next minutes.', 'info');
    try { await api.post('api/admin/sync/threads', {}); }
    catch (e) { toast(friendlyError(e), 'error'); }
    finally { setSyncBusy(''); }
  };

  const openEdit = (n: NsNumber) => {
    setEditing(n); setLabel(n.label || ''); setNsUserId(n.ns_user_id ? String(n.ns_user_id) : ''); setIsActive(n.is_active); setMmsCap(n.mms_capable);
  };
  const save = async () => {
    if (!editing) return;
    setBusy(true);
    try {
      await api.put(`api/admin/ns/numbers/${editing.id}`, { label, ns_user_id: nsUserId ? Number(nsUserId) : null, is_active: isActive, mms_capable: mmsCap });
      toast('Number updated.', 'success');
      setEditing(null); void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  if (loading) return <Skeleton rows={4} />;

  return (
    <>
      <div className="flex-gap mb">
        <span className="help-text">{total} number(s) known locally. A number can be sent from only when it has a NetSapiens user linked.</span>
        <span className="spacer" />
        <button type="button" className="btn btn-secondary" disabled={syncBusy === 'ref'} onClick={() => void syncRef()}>{syncBusy === 'ref' ? 'Syncing…' : '↻ Sync reference data'}</button>
        <button type="button" className="btn btn-secondary" disabled={syncBusy === 'threads'} onClick={() => void syncThreads()}>{syncBusy === 'threads' ? 'Starting…' : '↻ Sync all threads'}</button>
      </div>
      <div className="flex-gap mb" role="search">
        <label className="small muted">Search
          <input type="search" value={search} placeholder="Number, label, carrier, NS user…" aria-label="Search numbers"
            onChange={(e) => setSearch(e.target.value)} style={{ width: 260, marginLeft: 8 }} />
        </label>
        <label className="small muted">Domain
          <select value={domainId} onChange={(e) => setDomainId(e.target.value)} aria-label="Filter by domain" style={{ width: 'auto', marginLeft: 8 }}>
            <option value="">All domains</option>
            {domains.map((d) => <option key={d.id} value={d.id}>{d.domain}</option>)}
          </select>
        </label>
        <label className="small muted">Per page
          <select value={perPage} onChange={(e) => setPerPage(Number(e.target.value))} aria-label="Rows per page" style={{ width: 'auto', marginLeft: 8 }}>
            {[25, 50, 100, 200].map((n) => <option key={n} value={n}>{n}</option>)}
          </select>
        </label>
        {(domainId || search) && (
          <button type="button" className="btn btn-sm btn-ghost" onClick={() => { setSearch(''); setDomainId(''); }}>Clear filters</button>
        )}
        {busyList && <span className="small muted"><span className="spinner" aria-hidden="true" /> Loading…</span>}
      </div>
      {total === 0 && !domainId && !debSearch ? (
        <EmptyState title="No numbers yet" text="Press “Sync reference data” to pull domains, users and SMS numbers from NetSapiens." action={<button type="button" className="btn btn-primary" onClick={() => void syncRef()}>Sync reference data</button>} />
      ) : numbers.length === 0 ? (
        <EmptyState title="No numbers match" text="No local numbers match that search or domain filter. Try a different number fragment, label, carrier or domain — or clear the filters." action={<button type="button" className="btn btn-primary" onClick={() => { setSearch(''); setDomainId(''); }}>Clear filters</button>} />
      ) : (
        <div className="table-wrap">
          <table>
            <thead><tr><th>Number</th><th>Label</th><th>Domain / NS user</th><th>Carrier</th><th>Photo?</th><th>Status</th><th /></tr></thead>
            <tbody>
              {numbers.map((n) => (
                <tr key={n.id}>
                  <td><strong>{prettyPhone(n.number)}</strong></td>
                  <td>{n.label || '—'}</td>
                  <td className="small">{n.domain || '—’'}<div className="muted">{n.ns_user ? n.ns_user : <span style={{ color: 'var(--warn)' }}>not linked</span>}</div></td>
                  <td className="small">{n.carrier || '—'}</td>
                  <td>{n.mms_capable ? <span className="pill pill-ok">📷 MMS</span> : <span className="pill">SMS only</span>}</td>
                  <td><span className={`pill ${n.is_active ? 'pill-ok' : 'pill-bad'}`}>{n.is_active ? 'Active' : 'Off'}</span></td>
                  <td><button type="button" className="btn btn-xs btn-secondary" onClick={() => openEdit(n)}>Edit</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {total > 0 && (
        <div className="flex-gap mt" aria-label="Numbers pagination">
          <button type="button" className="btn btn-sm btn-secondary" disabled={page <= 1 || busyList} onClick={() => setPage((p) => Math.max(1, p - 1))}>← Previous</button>
          <span className="small muted">Page {page} of {pages} · {total} total</span>
          <button type="button" className="btn btn-sm btn-secondary" disabled={page >= pages || busyList} onClick={() => setPage((p) => Math.min(pages, p + 1))}>Next →</button>
        </div>
      )}

      {editing && (
        <Modal title={`Edit number ${prettyPhone(editing.number)}`} onClose={() => setEditing(null)}>
          <Field label="Label" hint="Friendly name shown to users, e.g. “Support line”."><input type="text" value={label} onChange={(e) => setLabel(e.target.value)} /></Field>
          <Field label="Send as NetSapiens user" hint="The identity NetSapiens sends this number’s messages from.">
            <select value={nsUserId} onChange={(e) => setNsUserId(e.target.value)}>
              <option value="">— Not linked —</option>
              {nsUsers.map((u) => <option key={u.id} value={u.id}>{u.ns_user}@{u.domain}</option>)}
            </select>
          </Field>
          <label className="check-row"><input type="checkbox" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} /><span>Active (visible &amp; usable)</span></label>
          <label className="check-row"><input type="checkbox" checked={mmsCap} onChange={(e) => setMmsCap(e.target.checked)} /><span>Can send photo messages (MMS)</span></label>
          <div className="flex-gap mt">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save number'}</button>
            <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </Modal>
      )}
    </>
  );
}

// ---------------- Settings ----------------
const FEATURE_DEFS: Array<{ key: string; label: string; help: string }> = [
  { key: 'bulk', label: 'Bulk sending', help: 'Spreadsheet campaigns from the Bulk page.' },
  { key: 'mms', label: 'Photo messages (MMS)', help: 'Attaching photos to sends.' },
  { key: 'email_notifications', label: 'Email notifications', help: '“New message” emails to assigned users.' },
  { key: 'auto_replies', label: 'Auto-replies', help: 'Automatic replies per number.' },
  { key: 'scheduled', label: 'Scheduled sending', help: '“Send later” in the composer.' },
  { key: 'contacts_sync', label: 'Contacts sync', help: 'Two-way contact sync with NetSapiens.' },
];

function SettingsAdmin() {
  const [appName, setAppName] = useState('');
  const [features, setFeatures] = useState<Record<string, boolean>>({});
  const [summary, setSummary] = useState<Record<string, any> | null>(null);
  const [problems, setProblems] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const d = await api.get<{ app_name: string; features: Record<string, boolean>; problems: string[]; config_summary: Record<string, any> }>('api/admin/settings');
      setAppName(d.app_name || '');
      setFeatures(d.features ?? {});
      setSummary(d.config_summary ?? null);
      setProblems(d.problems ?? []);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load settings.'), 'error'); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const save = async () => {
    setBusy(true);
    try {
      await api.put('api/admin/settings', { app_name: appName, features });
      toast('Settings saved.', 'success');
      void load();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusy(false); }
  };

  if (loading) return <Skeleton rows={3} />;

  return (
    <>
      {problems.length > 0 && (
        <div className="alert-problems" role="alert">
          <strong>⚠️ Setup needs attention before go-live:</strong>
          <ul>{problems.map((p, i) => <li key={i}>{p}</li>)}</ul>
        </div>
      )}
      <div className="grid-2">
        <div className="card">
          <h2>Branding &amp; features</h2>
          <Field label="App name (shown in the sidebar & emails)"><input type="text" value={appName} onChange={(e) => setAppName(e.target.value)} /></Field>
          {FEATURE_DEFS.map((f) => (
            <label key={f.key} className="check-row">
              <input type="checkbox" checked={features[f.key] !== false} onChange={(e) => setFeatures({ ...features, [f.key]: e.target.checked })} />
              <span><strong>{f.label}</strong> <span className="muted small">— {f.help}</span></span>
            </label>
          ))}
          <button type="button" className="btn btn-primary mt" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save settings'}</button>
        </div>

        <div className="card">
          <h2>Current configuration (read-only)</h2>
          <p className="help-text">These live in <code>config/app.php</code> and <code>.env</code> on the server. Webhook URL to register with NetSapiens:</p>
          {summary?.webhook_url && (
            <p><code style={{ wordBreak: 'break-all' }}>{summary.webhook_url}</code>
              <button type="button" className="btn btn-xs btn-secondary" style={{ marginLeft: 8 }} onClick={() => { void navigator.clipboard?.writeText(String(summary.webhook_url)); toast('Webhook URL copied.', 'success'); }}>Copy</button></p>
          )}
          <div className="table-wrap mt" style={{ border: 0 }}>
            <table>
              <tbody>
                {summary && Object.entries(summary).filter(([k]) => k !== 'webhook_url').map(([k, v]) => (
                  <tr key={k}><td className="muted small" style={{ width: '45%' }}>{k}</td><td className="small">{Array.isArray(v) ? v.join(', ') : typeof v === 'object' ? JSON.stringify(v) : String(v)}</td></tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </>
  );
}

// ---------------- Test tools ----------------
function TestTools() {
  const app = useApp();
  const [conn, setConn] = useState<unknown>(null);
  const [connErr, setConnErr] = useState('');
  const [connBusy, setConnBusy] = useState(false);
  const [liveNums, setLiveNums] = useState<unknown>(null);
  const [liveNumsErr, setLiveNumsErr] = useState('');
  // send SMS
  const [smsNum, setSmsNum] = useState<number>(app.numbers[0]?.id ?? 0);
  const [smsTo, setSmsTo] = useState('');
  const [smsMsg, setSmsMsg] = useState('Test message from SMS Hub');
  const [smsRes, setSmsRes] = useState<unknown>(null);
  const [smsErr, setSmsErr] = useState('');
  // send MMS
  const [mmsNum, setMmsNum] = useState<number>(app.numbers[0]?.id ?? 0);
  const [mmsTo, setMmsTo] = useState('');
  const [mmsMsg, setMmsMsg] = useState('');
  const [mmsFile, setMmsFile] = useState<File | null>(null);
  const [mmsMode, setMmsMode] = useState<'media_now' | 'mms_with_text'>('media_now');
  const [mmsRes, setMmsRes] = useState<unknown>(null);
  const [mmsErr, setMmsErr] = useState('');
  // image preview
  const [imgFile, setImgFile] = useState<File | null>(null);
  const [imgRes, setImgRes] = useState<{ original_size?: number; processed?: any; limits?: any; preview_data_url?: string | null } | null>(null);
  const [imgErr, setImgErr] = useState('');
  // webhook sim
  const [simText, setSimText] = useState('');
  const [simRes, setSimRes] = useState('');
  // events
  const [events, setEvents] = useState<any[]>([]);
  const [eventsBusy, setEventsBusy] = useState(false);
  // subscriptions
  const [subs, setSubs] = useState<{ live: unknown; local: any[]; expected_post_url?: string } | null>(null);
  const [subsErr, setSubsErr] = useState('');
  const [subsBusy, setSubsBusy] = useState('');
  // email
  const [emailTo, setEmailTo] = useState(app.user?.email || '');
  const [busyKey, setBusyKey] = useState('');

  const wrap = async (key: string, fn: () => Promise<void>) => {
    setBusyKey(key);
    try { await fn(); } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setBusyKey(''); }
  };

  const checkConn = () => void wrap('conn', async () => {
    setConnErr(''); setConn(null); setConnBusy(true);
    try {
      const res = await api.post<any>('api/admin/test/connection', {});
      setConn(res);
      if (res?.ok === false) setConnErr(res.error || 'Connection failed.');
    } catch (e) { setConnErr(friendlyError(e, 'Could not reach NetSapiens.')); }
    finally { setConnBusy(false); }
  });

  const listLive = () => void wrap('nums', async () => {
    setLiveNumsErr(''); setLiveNums(null);
    try { setLiveNums(await api.get('api/admin/test/numbers')); }
    catch (e) { setLiveNumsErr(friendlyError(e, 'Couldn’t list numbers from NetSapiens just now.')); }
  });

  const sendSms = () => void wrap('sms', async () => {
    setSmsErr(''); setSmsRes(null);
    try {
      const res = await api.post<any>('api/admin/test/send-sms', { sms_number_id: smsNum, to: smsTo, message: smsMsg });
      setSmsRes(res);
      if (res?.ok) toast('Test SMS accepted by NetSapiens (202 = queued, not yet delivered).', 'success');
      else setSmsErr(res?.error || 'The test SMS didn’t go through.');
    } catch (e) { setSmsErr(friendlyError(e)); }
  });

  const sendMms = () => void wrap('mms', async () => {
    setMmsErr(''); setMmsRes(null);
    if (!mmsFile) { setMmsErr('Please choose a photo first.'); return; }
    const fd = new FormData();
    fd.append('sms_number_id', String(mmsNum));
    fd.append('to', mmsTo);
    fd.append('message', mmsMsg);
    fd.append('mode', mmsMode);
    fd.append('file', mmsFile);
    try {
      const res = await api.upload<any>('api/admin/test/send-mms', fd);
      setMmsRes(res);
    } catch (e) { setMmsErr(friendlyError(e)); }
  });

  const previewImage = () => void wrap('img', async () => {
    setImgErr(''); setImgRes(null);
    if (!imgFile) { setImgErr('Please choose a photo to preview.'); return; }
    const fd = new FormData();
    fd.append('file', imgFile);
    try { setImgRes(await api.upload<typeof imgRes>('api/admin/test/image-preview', fd)); }
    catch (e) { setImgErr(friendlyError(e, 'That photo couldn’t be processed.')); }
  });

  const simulate = () => void wrap('sim', async () => {
    setSimRes('');
    try {
      const res = await api.post<{ message?: string }>('api/admin/test/simulate-webhook', { payload_json: simText });
      setSimRes(res.message || 'Simulated event queued.');
      toast('Simulated webhook queued. Watch Recent events below.', 'success');
      void loadEvents();
    } catch (e) { setSimRes(friendlyError(e, 'Please paste valid JSON.')); }
  });

  const loadEvents = useCallback(async () => {
    setEventsBusy(true);
    try { const ev = await api.get<any[]>('api/admin/test/webhook-events?limit=25'); setEvents(Array.isArray(ev) ? ev : []); }
    catch { /* ignore */ }
    finally { setEventsBusy(false); }
  }, []);
  useEffect(() => { void loadEvents(); }, [loadEvents]);

  const loadSubs = useCallback(async () => {
    setSubsErr('');
    try { setSubs(await api.get<any>('api/admin/test/subscriptions')); }
    catch (e) { setSubsErr(friendlyError(e)); }
  }, []);
  useEffect(() => { void loadSubs(); }, [loadSubs]);

  const subsAct = (kind: 'ensure' | 'check') => void wrap('subs-' + kind, async () => {
    setSubsBusy(kind);
    try {
      const res = await api.post<any>(`api/admin/test/subscriptions-${kind}`, {});
      toast(kind === 'ensure' ? 'Subscriptions set up / renewed.' : 'Subscriptions checked.', 'success');
      setSubs((prev) => prev ? { ...prev, live: res?.results ?? res } : prev);
      void loadSubs();
    } catch (e) { toast(friendlyError(e), 'error'); }
    finally { setSubsBusy(''); }
  });

  const sendEmail = () => void wrap('email', async () => {
    try {
      await api.post('api/admin/test/email', { to: emailTo });
      toast('Test email queued. In “log” mode it’s saved under data/emails/ on the server; with SMTP it’s delivered directly.', 'success');
    } catch (e) { toast(friendlyError(e), 'error'); }
  });

  const samplePayload = JSON.stringify([
    {
      model: 'message',
      domain: 'YOUR_DOMAIN', user: 'YOUR_NS_USER',
      message: { 'relation-id': 'test-1', direction: 'orig', 'from-number': '+639171234567', status: 'delivered', body: 'Hello from the simulated webhook' },
    },
  ], null, 2);

  const numOptions = (val: number, set: (n: number) => void, label: string) => (
    <Field label={label}>
      <select value={val} onChange={(e) => set(Number(e.target.value))} aria-label={label}>
        {app.numbers.map((n) => <option key={n.id} value={n.id}>{prettyPhone(n.number)}{n.label ? ` — ${n.label}` : ''}</option>)}
        {app.numbers.length === 0 && <option value={0}>No numbers — sync reference data first</option>}
      </select>
    </Field>
  );

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
      <div className="card">
        <h2>🔌 NetSapiens connection</h2>
        <p className="help-text">Checks the API key and shows the adapter decisions taken where the public docs were unclear. Nothing is sent.</p>
        <button type="button" className="btn btn-primary" disabled={connBusy} onClick={checkConn}>{connBusy ? 'Checking…' : 'Check connection'}</button>
        <div className="mt"><ResultBox data={conn} error={connErr || undefined} /></div>
      </div>

      <div className="grid-2">
        <div className="card" style={{ marginBottom: 0 }}>
          <h2>✉️ Send a test SMS</h2>
          <p className="help-text">202 Accepted means NetSapiens queued it — watch the thread for a Delivered report.</p>
          {numOptions(smsNum, setSmsNum, 'From number')}
          <Field label="To number"><input type="text" value={smsTo} onChange={(e) => setSmsTo(e.target.value)} placeholder="+639171234567" /></Field>
          <Field label="Message"><input type="text" value={smsMsg} onChange={(e) => setSmsMsg(e.target.value)} /></Field>
          <button type="button" className="btn btn-secondary" disabled={busyKey === 'sms'} onClick={sendSms}>{busyKey === 'sms' ? 'Sending…' : 'Send test SMS'}</button>
          <div className="mt"><ResultBox data={smsRes} error={smsErr || undefined} /></div>
        </div>

        <div className="card" style={{ marginBottom: 0 }}>
          <h2>📷 Send a test MMS</h2>
          <p className="help-text">“Media now” sends the photo on its own first, then your text as a separate SMS — each result is reported separately. Use this to verify whether your server accepts an empty message on MMS (the docs example sends the word “media”).</p>
          {numOptions(mmsNum, setMmsNum, 'From number')}
          <Field label="To number"><input type="text" value={mmsTo} onChange={(e) => setMmsTo(e.target.value)} placeholder="+639171234567" /></Field>
          <Field label="Caption / message text"><input type="text" value={mmsMsg} onChange={(e) => setMmsMsg(e.target.value)} placeholder="Optional text" /></Field>
          <Field label="Photo"><input type="file" accept="image/jpeg,image/png,image/gif" onChange={(e) => setMmsFile(e.target.files?.[0] ?? null)} /></Field>
          <div className="mode-toggle mb" role="radiogroup" aria-label="MMS test mode">
            <label><input type="radio" name="t-mms" checked={mmsMode === 'media_now'} onChange={() => setMmsMode('media_now')} /><span><strong>Media now</strong> — photo alone, then text as SMS</span></label>
            <label><input type="radio" name="t-mms" checked={mmsMode === 'mms_with_text'} onChange={() => setMmsMode('mms_with_text')} /><span><strong>MMS with text</strong> — one photo message</span></label>
          </div>
          <button type="button" className="btn btn-secondary" disabled={busyKey === 'mms'} onClick={sendMms}>{busyKey === 'mms' ? 'Sending…' : 'Send test MMS'}</button>
          <div className="mt"><ResultBox data={mmsRes} error={mmsErr || undefined} /></div>
        </div>
      </div>

      <div className="grid-2">
        <div className="card" style={{ marginBottom: 0 }}>
          <h2>🖼️ Photo resize preview</h2>
          <p className="help-text">See exactly what the server would send: final size, dimensions and whether it was resized — nothing is sent anywhere.</p>
          <Field label="Photo"><input type="file" accept="image/jpeg,image/png,image/gif" onChange={(e) => setImgFile(e.target.files?.[0] ?? null)} /></Field>
          <button type="button" className="btn btn-secondary" disabled={busyKey === 'img'} onClick={previewImage}>{busyKey === 'img' ? 'Processing…' : 'Preview processing'}</button>
          {imgErr && <div className="auth-error mt" role="alert">{imgErr}</div>}
          {imgRes && (
            <div className="mt">
              <p className="help-text">
                Original: <strong>{bytesLabel(imgRes.original_size ?? 0)}</strong> → Processed: <strong>{bytesLabel(imgRes.processed?.size ?? 0)}</strong> ({imgRes.processed?.mime}, {imgRes.processed?.width}×{imgRes.processed?.height}{imgRes.processed?.animated ? ', animated GIF kept' : ''})<br />
                Limits: max {bytesLabel(imgRes.limits?.max_bytes ?? 0)} · max dimension {imgRes.limits?.max_dimension}px
                {imgRes.processed?.note ? <><br />{imgRes.processed.note}</> : null}
              </p>
              {imgRes.preview_data_url && <img src={imgRes.preview_data_url} alt="Processed preview" style={{ maxWidth: 320, borderRadius: 10, border: '1px solid var(--border)' }} />}
            </div>
          )}
        </div>

        <div className="card" style={{ marginBottom: 0 }}>
          <h2>📋 List numbers from NetSapiens (live)</h2>
          <p className="help-text">Asks NetSapiens directly (not our local mirror) so you can compare. If this fails, the API key or its scope needs attention.</p>
          <button type="button" className="btn btn-secondary" disabled={busyKey === 'nums'} onClick={listLive}>{busyKey === 'nums' ? 'Asking NetSapiens…' : 'List SMS numbers'}</button>
          <div className="mt"><ResultBox data={liveNums} error={liveNumsErr || undefined} /></div>
        </div>
      </div>

      <div className="card">
        <h2>🔗 Webhook subscriptions</h2>
        <p className="help-text">NetSapiens pushes events to this app’s webhook URL. “Set up / renew” creates missing <code>message</code> and <code>messagesession</code> subscriptions (per domain, or one global pair depending on config) and is safe to re-run.</p>
        <div className="flex-gap">
          <button type="button" className="btn btn-primary" disabled={!!subsBusy} onClick={() => subsAct('ensure')}>{subsBusy === 'ensure' ? 'Working…' : 'Set up / renew subscriptions'}</button>
          <button type="button" className="btn btn-secondary" disabled={!!subsBusy} onClick={() => subsAct('check')}>{subsBusy === 'check' ? 'Checking…' : 'Check & renew expiring'}</button>
          <button type="button" className="btn btn-ghost" onClick={() => void loadSubs()}>↻ Reload</button>
        </div>
        {subsErr && <div className="auth-error mt" role="alert">{subsErr}</div>}
        {subs && (
          <div className="mt">
            <p className="help-text">Expected post URL: <code>{subs.expected_post_url}</code></p>
            {(subs.local ?? []).length === 0 ? <p className="help-text">Nothing tracked locally yet.</p> : (
              <div className="table-wrap" style={{ border: 0 }}>
                <table>
                  <thead><tr><th>Model</th><th>Domain filter</th><th>User filter</th><th>Status</th><th>Expires</th><th>Post URL</th></tr></thead>
                  <tbody>
                    {(subs.local ?? []).map((s: any) => (
                      <tr key={s.id}><td>{s.model}</td><td>{s.domain || '—'}</td><td>{s.user || '—'}</td><td><span className="pill">{s.status}</span></td><td className="small">{s.expires_at ? fmtDateTime(s.expires_at) : '—'}</td><td className="small" style={{ wordBreak: 'break-all' }}>{s.post_url}</td></tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <details className="mt"><summary>What NetSapiens currently returns (live)</summary><pre className="detail">{JSON.stringify(subs.live, null, 2)}</pre></details>
          </div>
        )}
      </div>

      <div className="grid-2">
        <div className="card" style={{ marginBottom: 0 }}>
          <h2>🧪 Simulate an incoming webhook</h2>
          <p className="help-text">Paste a payload like NetSapiens would POST (a JSON array). It’s queued exactly like a real event — use it to confirm shapes against your server, then watch “Recent events” and the Inbox.</p>
          <textarea rows={8} value={simText} onChange={(e) => setSimText(e.target.value)} placeholder={samplePayload} aria-label="Simulated webhook JSON" style={{ fontFamily: 'ui-monospace, monospace', fontSize: 12.5 }} />
          <div className="flex-gap mt">
            <button type="button" className="btn btn-secondary" disabled={busyKey === 'sim'} onClick={simulate}>{busyKey === 'sim' ? 'Queuing…' : '▶ Queue simulated event'}</button>
            <button type="button" className="btn btn-ghost" onClick={() => setSimText(samplePayload)}>Fill example</button>
          </div>
          {simRes && <p className="help-text mt" role="status">{simRes}</p>}
        </div>

        <div className="card" style={{ marginBottom: 0 }}>
          <h2>✉️ Test email</h2>
          <p className="help-text">Queues a test email. In log mode it lands in <code>data/emails/</code> on the server; with SMTP settings filled in it’s delivered for real.</p>
          <Field label="Send to"><input type="email" value={emailTo} onChange={(e) => setEmailTo(e.target.value)} /></Field>
          <button type="button" className="btn btn-secondary" disabled={busyKey === 'email'} onClick={sendEmail}>{busyKey === 'email' ? 'Queuing…' : 'Send test email'}</button>
        </div>
      </div>

      <div className="card">
        <h2>📥 Recent webhook events</h2>
        <div className="flex-gap mb">
          <span className="help-text">{events.length} latest event(s), newest first. Secrets and message bodies are never shown to regular users — this page is admin-only.</span>
          <span className="spacer" />
          <button type="button" className="btn btn-sm btn-secondary" onClick={() => void loadEvents()} disabled={eventsBusy}>{eventsBusy ? 'Loading…' : '↻ Refresh'}</button>
        </div>
        {events.length === 0 ? <p className="help-text">No events yet. Set up subscriptions above, then text one of your numbers.</p> : (
          <div className="table-wrap" style={{ border: 0 }}>
            <table>
              <thead><tr><th>When</th><th>Model hint</th><th>Domain / user</th><th>Status</th><th>Payload</th></tr></thead>
              <tbody>
                {events.map((e) => (
                  <tr key={e.id}>
                    <td className="small">{fmtDateTime(e.received_at)}</td>
                    <td>{e.model_hint}</td>
                    <td className="small">{e.domain || '—'}{e.ns_user ? <><br />{e.ns_user}</> : null}</td>
                    <td><span className={`pill ${e.status === 'processed' ? 'pill-ok' : e.secret_ok === false ? 'pill-bad' : ''}`}>{e.status}</span>{e.error ? <div className="small muted">{String(e.error)}</div> : null}</td>
                    <td style={{ maxWidth: 420 }}><details><summary className="small">view</summary><pre className="detail">{JSON.stringify(e.payload, null, 2)}</pre></details></td>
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

// ---------------- Error logs ----------------
function LogsAdmin() {
  const [rows, setRows] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [level, setLevel] = useState('');
  const [action, setAction] = useState('');
  const [q, setQ] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [openId, setOpenId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams({ limit: '100' });
      if (level) params.set('level', level);
      if (action.trim()) params.set('action', action.trim());
      if (q.trim()) params.set('q', q.trim());
      if (from) params.set('from', from);
      if (to) params.set('to', to);
      const d = await api.get<any[]>(`api/admin/error-logs?${params.toString()}`);
      setRows(Array.isArray(d) ? d : []);
    } catch (e) { toast(friendlyError(e, 'We couldn’t load the logs.'), 'error'); }
    finally { setLoading(false); }
  }, [level, action, q, from, to]);
  useEffect(() => { void load(); }, [load]);

  const levelPill = (l: string) => {
    if (l === 'error') return <span className="pill pill-bad">error</span>;
    if (l === 'warn') return <span className="pill pill-warn">warn</span>;
    return <span className="pill">{l}</span>;
  };

  return (
    <>
      <div className="filters-row">
        <Field label="Level">
          <select value={level} onChange={(e) => setLevel(e.target.value)}>
            <option value="">All levels</option>
            <option value="error">Errors</option>
            <option value="warn">Warnings</option>
            <option value="info">Info</option>
          </select>
        </Field>
        <Field label="Action contains"><input type="text" value={action} onChange={(e) => setAction(e.target.value)} placeholder="e.g. send_sms" /></Field>
        <Field label="Search text"><input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Ref, summary, detail…" /></Field>
        <Field label="From"><input type="datetime-local" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
        <Field label="To"><input type="datetime-local" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
        <button type="button" className="btn btn-ghost" onClick={() => void downloadFile('api/admin/error-logs/export', 'error-logs.csv').catch((e) => toast(friendlyError(e), 'error'))}>⬇ Export CSV</button>
      </div>
      <p className="help-text mb">Everyday problems get a short reference code (like the ones shown if something fails). Search by that code to find the technical detail. Passwords, tokens and message contents are never stored here.</p>
      {loading ? <Skeleton rows={4} /> : rows.length === 0 ? (
        <EmptyState title="No log entries match" text="Loosen the filters — or enjoy the quiet. 🎉" />
      ) : (
        <div className="table-wrap">
          <table>
            <thead><tr><th>When (UTC)</th><th>Ref</th><th>Level</th><th>User</th><th>Action</th><th>Summary</th><th /></tr></thead>
            <tbody>
              {rows.map((r) => (
                <React.Fragment key={r.id}>
                  <tr>
                    <td className="small">{fmtDateTime(r.created_at)}</td>
                    <td className="small"><code>{r.ref_id}</code></td>
                    <td>{levelPill(r.level)}</td>
                    <td className="small">{r.user_email || 'system'}</td>
                    <td className="small">{r.action}</td>
                    <td className="small">{r.summary}</td>
                    <td><button type="button" className="btn btn-xs btn-secondary" onClick={() => setOpenId(openId === r.id ? null : r.id)}>{openId === r.id ? 'Hide' : 'Detail'}</button></td>
                  </tr>
                  {openId === r.id && (
                    <tr><td colSpan={7}><pre className="detail">{JSON.stringify({ detail: r.detail, context: r.context, ip: r.ip }, null, 2)}</pre></td></tr>
                  )}
                </React.Fragment>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

// ---------------- Shell ----------------
export default function AdminPage({ sub }: { sub: string }) {
  const app = useApp();
  const section = sub || 'overview';
  const tabs: Array<{ id: string; label: string }> = [
    { id: 'overview', label: 'Overview' },
    { id: 'users', label: 'Users' },
    { id: 'numbers', label: 'Numbers & sync' },
    { id: 'testtools', label: 'Test tools' },
    { id: 'logs', label: 'Error logs' },
    { id: 'settings', label: 'Settings' },
  ];
  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>🛠️ Administration</h1>
          <p className="sub">People, numbers, connections and diagnoses. Changes here affect everyone.</p>
        </div>
      </div>
      <div className="tabs mb" role="tablist" aria-label="Admin sections">
        {tabs.map((t) => (
          <a key={t.id} href={`#/admin${t.id === 'overview' ? '' : '/' + t.id}`} role="tab" aria-selected={section === t.id}
            className={`tab-btn ${section === t.id ? 'active' : ''}`} style={{ textDecoration: 'none', display: 'inline-block' }}
            onClick={(e) => { e.preventDefault(); app.go(`/admin${t.id === 'overview' ? '' : '/' + t.id}`); }}>
            {t.label}
          </a>
        ))}
      </div>
      {section === 'overview' && <SystemDashboard />}
      {section === 'users' && <UsersAdmin />}
      {section === 'numbers' && <NumbersAdmin />}
      {section === 'testtools' && <TestTools />}
      {section === 'logs' && <LogsAdmin />}
      {section === 'settings' && <SettingsAdmin />}
    </div>
  );
}
