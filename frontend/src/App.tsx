import React, { useCallback, useEffect, useRef, useState } from 'react';
import { api, apiUrl, normalizeUser, setCsrf } from './api';
import type { AppConfig, NotificationItem, SmsNumber, User } from './api';
import { AppCtx } from './context';
import type { AppContextValue, ComposePreset } from './context';
import Login from './Login';
import Inbox, { NewMessageModal } from './Inbox';
import { ContactsPage, BulkPage, AutoRepliesPage, ScheduledPage, DashboardPage, TemplatesPage, PreferencesPage, SearchPage } from './pages';
import AdminPage from './Admin';
import { ErrorBoundary, SpinnerBlock, ToastHost, friendlyError, toast } from './components';
import { setDateTimeDefaults, timeAgo } from './util';

interface MeResp { user: User; csrf_token?: string; unread_count?: number; notification_count?: number; is_admin?: boolean }

function parseHash(): { route: string; sub: string } {
  const h = window.location.hash.replace(/^#\/?/, '');
  const [route = 'inbox', sub = ''] = h.split('/');
  return { route: route || 'inbox', sub };
}

const DEFAULT_CONFIG: AppConfig = {
  app_name: 'SMS Hub', app_tagline: '', default_country: 'PH', default_timezone: 'Asia/Manila',
  features: {}, mms: { max_bytes: 600000, max_dimension: 1280 }, provider_tags: [],
  country_calling_codes: { PH: '63' }, problems: [], user_count: 0,
};

export default function App() {
  const [booting, setBooting] = useState(true);
  const [user, setUser] = useState<User | null>(null);
  const [config, setConfig] = useState<AppConfig>(DEFAULT_CONFIG);
  const [numbers, setNumbers] = useState<SmsNumber[]>([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const [route, setRoute] = useState(parseHash());
  const [refreshTick, setRefreshTick] = useState(0);
  const [theme, setTheme] = useState<string>(() => {
    try { return localStorage.getItem('sms-theme') || 'dark'; } catch { return 'dark'; }
  });
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [newMsg, setNewMsg] = useState<{ open: boolean; preset?: ComposePreset }>({ open: false });
  const esRef = useRef<EventSource | null>(null);
  const lastMeRef = useRef(0);

  const bumpRefresh = useCallback(() => setRefreshTick((t) => t + 1), []);
  const go = useCallback((hash: string) => { window.location.hash = hash; }, []);
  const openConversation = useCallback((id: number) => { go(`/inbox/${id}`); }, [go]);
  const composeNew = useCallback((preset?: ComposePreset) => setNewMsg({ open: true, preset }), []);
  const toggleTheme = useCallback(() => {
    setTheme((t) => {
      const next = t === 'dark' ? 'light' : 'dark';
      try { localStorage.setItem('sms-theme', next); } catch { /* ignore */ }
      document.documentElement.dataset.theme = next;
      return next;
    });
  }, []);

  useEffect(() => { document.documentElement.dataset.theme = theme; }, [theme]);

  // Keep all date/time helpers in sync with the signed-in user's settings.
  useEffect(() => {
    if (user) setDateTimeDefaults(user.timezone, user.time_format === '24' ? 'h23' : 'h12');
  }, [user?.timezone, user?.time_format]);

  const refreshNumbers = useCallback(async () => {
    try {
      const ns = await api.get<SmsNumber[]>('api/numbers');
      setNumbers(Array.isArray(ns) ? ns : []);
    } catch { /* keep previous */ }
  }, []);

  const loadMe = useCallback(async () => {
    const res = await api.get<MeResp>('api/auth/me');
    if (res.csrf_token) setCsrf(res.csrf_token);
    const me = normalizeUser(res.user);
    if (!me) { setUser(null); return res; }
    setUser(me);
    setUnreadCount(res.unread_count ?? 0);
    return res;
  }, []);

  // Boot: config + session.
  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const cfg = await api.get<AppConfig>('api/config');
        if (!cancelled && cfg && typeof cfg === 'object') setConfig({ ...DEFAULT_CONFIG, ...cfg });
      } catch { /* keep defaults */ }
      try {
        await loadMe();
      } catch { if (!cancelled) setUser(null); }
      if (!cancelled) setBooting(false);
    })();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => { if (user) { void refreshNumbers(); } }, [user, refreshNumbers]);

  // Hash routing.
  useEffect(() => {
    const onHash = () => { setRoute(parseHash()); setSidebarOpen(false); };
    window.addEventListener('hashchange', onHash);
    return () => window.removeEventListener('hashchange', onHash);
  }, []);

  // Silent unread refresh on ticks (throttled).
  useEffect(() => {
    if (!user || refreshTick === 0) return;
    const now = Date.now();
    if (now - lastMeRef.current < 4000) return;
    lastMeRef.current = now;
    loadMe().catch(() => { /* transient */ });
  }, [refreshTick, user, loadMe]);

  // Live updates via SSE.
  useEffect(() => {
    if (!user) return;
    const es = new EventSource(apiUrl('api/events'));
    esRef.current = es;
    const onActivity = (e: MessageEvent) => {
      try {
        const data = JSON.parse(String(e.data)) as { type?: string; conversation_id?: number | null; payload?: Record<string, unknown> };
        bumpRefresh();
        const p = data.payload ?? {};
        const isInbound = String(data.type ?? '').includes('receiv') || p.direction === 'in';
        if (isInbound && document.hidden && user.browser_notifications && 'Notification' in window && Notification.permission === 'granted') {
          const title = typeof p.title === 'string' ? p.title : 'New message';
          const body = typeof p.body === 'string' ? p.body : typeof p.preview === 'string' ? p.preview : 'You have a new message.';
          try { new Notification(title, { body }); } catch { /* ignore */ }
        }
        if (data.conversation_id) {
          // Flash the tab title as a gentle cue.
          document.title = '● New message — ' + (DEFAULT_CONFIG.app_name);
          setTimeout(() => { document.title = DEFAULT_CONFIG.app_name; }, 6000);
        }
      } catch { /* ignore malformed */ }
    };
    es.addEventListener('activity', onActivity as EventListener);
    return () => { es.removeEventListener('activity', onActivity as EventListener); es.close(); esRef.current = null; };
  }, [user, bumpRefresh]);

  const logout = useCallback(async () => {
    try { await api.post('api/auth/logout', {}); } catch { /* still clear locally */ }
    setCsrf('');
    setUser(null);
    setNumbers([]);
    go('/inbox');
    toast('You’ve been signed out. See you soon!', 'info');
  }, [go]);

  const onLoggedIn = useCallback((u: User) => {
    const normalized = normalizeUser(u);
    if (!normalized) return;
    setUser(normalized);
    if (!window.location.hash || window.location.hash === '#/reset') go('/inbox');
  }, [go]);

  const ctx: AppContextValue = {
    user: user as User, config, numbers, refreshTick, bumpRefresh, go, openConversation,
    composeNew, logout, theme, toggleTheme, setUser, refreshNumbers,
    timeFormat: user?.time_format ?? '12', hourCycle: user?.time_format === '24' ? 'h23' : 'h12',
  };

  if (booting) {
    return (
      <div className="auth-wrap">
        <div style={{ textAlign: 'center' }}>
          <p className="auth-logo" aria-hidden="true">💬</p>
          <SpinnerBlock label="Opening your inbox…" />
          <ToastHost />
        </div>
      </div>
    );
  }

  if (!user) {
    return (
      <>
        <Login appName={config.app_name || 'SMS Hub'} appTagline={config.app_tagline || ''} onLoggedIn={onLoggedIn} />
        <ToastHost />
      </>
    );
  }

  const isAdmin = user.role === 'super_admin';
  const featureOn = (f: string) => config.features?.[f] !== false;
  const active = (r: string) => (route.route === r || (r === 'inbox' && route.route === '')) ? 'active' : '';

  const navItems: Array<{ route: string; hash: string; icon: string; label: string; show?: boolean; badge?: number }> = [
    { route: 'inbox', hash: '/inbox', icon: '📥', label: 'Inbox', badge: unreadCount },
    { route: 'search', hash: '/search', icon: '🔎', label: 'Search messages' },
    { route: 'contacts', hash: '/contacts', icon: '👥', label: 'Contacts' },
    { route: 'dashboard', hash: '/dashboard', icon: '📊', label: 'Dashboard' },
    ...(featureOn('scheduled') ? [{ route: 'scheduled', hash: '/scheduled', icon: '🗓️', label: 'Scheduled' }] : []),
    ...(featureOn('bulk') ? [{ route: 'bulk', hash: '/bulk', icon: '📨', label: 'Bulk sending' }] : []),
    ...(featureOn('auto_replies') ? [{ route: 'auto', hash: '/auto', icon: '🤖', label: 'Auto-replies' }] : []),
    { route: 'templates', hash: '/templates', icon: '📝', label: 'Templates' },
    { route: 'preferences', hash: '/preferences', icon: '⚙️', label: 'Preferences' },
  ];

  return (
    <AppCtx.Provider value={ctx}>
      <div className="app-shell">
        <aside className={`sidebar ${sidebarOpen ? 'open' : ''}`} aria-label="Main">
          <div className="brand">
            <span className="brand-icon" aria-hidden="true">💬</span>
            <span>
              <div className="brand-name">{config.app_name || 'SMS Hub'}</div>
              <div className="brand-sub">{isAdmin ? 'Administrator' : 'Messenger'}</div>
            </span>
          </div>

          <button type="button" className="nav-item" onClick={() => composeNew()} style={{ background: 'var(--accent-strong)', color: '#fff', marginBottom: 8 }}>
            <span aria-hidden="true">✉️</span> New message
          </button>

          {navItems.map((n) => (
            <a key={n.route} href={`#${n.hash}`} className={`nav-item ${active(n.route)}`} aria-current={active(n.route) ? 'page' : undefined}>
              <span aria-hidden="true">{n.icon}</span>
              <span>{n.label}</span>
              {n.badge ? <span className="nav-badge">{n.badge > 99 ? '99+' : n.badge}</span> : null}
            </a>
          ))}

          {isAdmin && (
            <>
              <div className="nav-section">Administration</div>
              <a href="#/admin" className={`nav-item ${route.route === 'admin' ? 'active' : ''}`}><span aria-hidden="true">🛠️</span> Admin &amp; test tools</a>
            </>
          )}

          <div className="sidebar-user">
            <div style={{ fontWeight: 700, color: 'var(--text)' }}>{user.display_name || user.email}</div>
            <div className="small">{user.email}</div>
            <div className="flex-gap mt">
              <button type="button" className="btn btn-xs btn-secondary" onClick={toggleTheme} aria-label="Toggle light or dark mode">
                {theme === 'dark' ? '☀️ Light' : '🌙 Dark'}
              </button>
              <button type="button" className="btn btn-xs btn-ghost" onClick={() => void logout()}>Sign out</button>
            </div>
          </div>
        </aside>

        <div className="main-pane">
          <div className="topbar">
            <button type="button" className="icon-btn" aria-label="Open menu" onClick={() => setSidebarOpen((o) => !o)}>☰</button>
            <span className="topbar-title">{config.app_name || 'SMS Hub'}</span>
            <NotificationBell />
            <button type="button" className="icon-btn" aria-label="New message" onClick={() => composeNew()}>✉️</button>
          </div>

          <main className="page-scroll" key={`${route.route}-${user.id}`}>
            <ErrorBoundary key={`err-${route.route}`}>
            {route.route === 'contacts' && <ContactsPage />}
            {route.route === 'bulk' && featureOn('bulk') && <BulkPage />}
            {route.route === 'auto' && featureOn('auto_replies') && <AutoRepliesPage />}
            {route.route === 'scheduled' && featureOn('scheduled') && <ScheduledPage />}
            {route.route === 'dashboard' && <DashboardPage />}
            {route.route === 'templates' && <TemplatesPage />}
            {route.route === 'preferences' && <PreferencesPage />}
            {route.route === 'search' && <SearchPage />}
            {route.route === 'admin' && isAdmin && <AdminPage sub={route.sub} />}
            {(route.route === 'inbox' || route.route === '') && (
              <Inbox conversationId={route.sub ? Number(route.sub) || null : null} />
            )}
            {route.route === 'bulk' && !featureOn('bulk') && <FeatureOff name="Bulk sending" />}
            {route.route === 'auto' && !featureOn('auto_replies') && <FeatureOff name="Auto-replies" />}
            {route.route === 'scheduled' && !featureOn('scheduled') && <FeatureOff name="Scheduled sending" />}
            {route.route === 'admin' && !isAdmin && <FeatureOff name="Administration" />}
            </ErrorBoundary>
          </main>
        </div>
      </div>

      <nav className="mobile-nav" aria-label="Quick navigation">
        <a href="#/inbox" className={active('inbox')}><span className="micon" aria-hidden="true">📥</span>Inbox{unreadCount > 0 ? <span className="badge-dot">{unreadCount > 9 ? '9+' : unreadCount}</span> : null}</a>
        <a href="#/contacts" className={active('contacts')}><span className="micon" aria-hidden="true">👥</span>Contacts</a>
        <button type="button" onClick={() => composeNew()} aria-label="New message"><span className="micon" aria-hidden="true">✉️</span>New</button>
        <a href="#/dashboard" className={active('dashboard')}><span className="micon" aria-hidden="true">📊</span>Stats</a>
        <a href="#/preferences" className={active('preferences')}><span className="micon" aria-hidden="true">⚙️</span>More</a>
      </nav>

      {newMsg.open && (
        <NewMessageModal
          preset={newMsg.preset}
          onClose={() => setNewMsg({ open: false })}
          onCreated={(convId) => { setNewMsg({ open: false }); bumpRefresh(); if (convId) openConversation(convId); }}
        />
      )}
      <ToastHost />
    </AppCtx.Provider>
  );
}

function FeatureOff({ name }: { name: string }) {
  return (
    <div className="page">
      <div className="empty-state">
        <div className="empty-icon" aria-hidden="true">🔒</div>
        <h3>{name} is turned off</h3>
        <p>An administrator has switched this feature off. Please ask them if you need it.</p>
      </div>
    </div>
  );
}

function NotificationBell() {
  const app = useAppSafe();
  const [open, setOpen] = useState(false);
  const [items, setItems] = useState<NotificationItem[]>([]);
  const [loading, setLoading] = useState(false);
  const unread = items.filter((i) => !i.is_read).length;
  const boxRef = useRef<HTMLDivElement>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const list = await api.get<NotificationItem[]>('api/notifications');
      setItems(Array.isArray(list) ? list.slice(0, 30) : []);
    } catch { /* keep */ } finally { setLoading(false); }
  }, []);

  useEffect(() => { if (open) void load(); }, [open, load, app?.refreshTick]);

  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => {
      if (boxRef.current && !boxRef.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', onDoc);
    return () => document.removeEventListener('mousedown', onDoc);
  }, [open]);

  if (!app) return null;

  const markOne = async (n: NotificationItem) => {
    try { await api.post(`api/notifications/${n.id}/read`, {}); } catch { /* ignore */ }
    setItems((prev) => prev.map((x) => x.id === n.id ? { ...x, is_read: true } : x));
    if (n.conversation_id) { app.openConversation(n.conversation_id); setOpen(false); }
  };
  const markAll = async () => {
    try { await api.post('api/notifications/read-all', {}); } catch { /* ignore */ }
    setItems((prev) => prev.map((x) => ({ ...x, is_read: true })));
    toast('All notifications marked as read.', 'success');
  };

  return (
    <div className="dropdown" ref={boxRef}>
      <button type="button" className="icon-btn" aria-label={`Notifications${unread ? ` (${unread} unread)` : ''}`} aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        🔔
        {unread > 0 ? <span className="badge-dot">{unread > 9 ? '9+' : unread}</span> : null}
      </button>
      {open && (
        <div className="dropdown-panel" role="menu" aria-label="Notifications">
          <div className="dropdown-head">
            <span>Notifications</span>
            {unread > 0 && <button type="button" className="link-btn small" onClick={() => void markAll()}>Mark all read</button>}
          </div>
          {loading && items.length === 0 ? <div className="spinner-block"><span className="spinner" /> Loading…</div> : null}
          {!loading && items.length === 0 && <p className="help-text" style={{ padding: '14px' }}>You’re all caught up. New message alerts will appear here.</p>}
          {items.map((n) => (
            <button key={n.id} type="button" className={`notif-item ${n.is_read ? '' : 'unread'}`} onClick={() => void markOne(n)}>
              <div className="notif-title">{n.title || 'Notification'}</div>
              {n.body ? <div className="notif-body">{n.body}</div> : null}
              <div className="notif-body">{timeAgo(n.created_at)}</div>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

// Local hook alias so the bell can live outside provider typing quirks.
function useAppSafe(): AppContextValue | null {
  // eslint-disable-next-line react-hooks/rules-of-hooks
  return React.useContext(AppCtx);
}
