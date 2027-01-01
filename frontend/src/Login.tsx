import React, { useState } from 'react';
import { api, normalizeUser, setCsrf } from './api';
import type { User } from './api';
import { friendlyError, toast } from './components';

interface LoginDest { user: User; csrf_token?: string }

export default function Login({ appName, appTagline, onLoggedIn }: {
  appName: string;
  appTagline: string;
  onLoggedIn: (u: User) => void;
}) {
  const hashToken = (() => {
    const m = window.location.hash.match(/^#\/reset\/(.+)$/);
    return m ? decodeURIComponent(m[1]) : '';
  })();
  const [mode, setMode] = useState<'login' | 'forgot' | 'reset'>(hashToken ? 'reset' : 'login');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [token, setToken] = useState(hashToken);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  async function submitLogin(e: React.FormEvent) {
    e.preventDefault();
    setError(''); setNotice(''); setBusy(true);
    try {
      const res = await api.post<LoginDest>('api/auth/login', { email: email.trim(), password });
      if (res.csrf_token) setCsrf(res.csrf_token);
      const loggedInUser = normalizeUser(res.user);
      if (!loggedInUser) {
        setError('We couldn’t sign you in because the server responded unexpectedly. Please make sure the backend is running (see README) and try again.');
        return;
      }
      toast(`Welcome back${loggedInUser.display_name ? ', ' + loggedInUser.display_name.split(' ')[0] : ''}!`, 'success');
      onLoggedIn(loggedInUser);
    } catch (err) {
      setError(friendlyError(err, 'We couldn’t sign you in. Please check your email and password.'));
    } finally { setBusy(false); }
  }

  async function submitForgot(e: React.FormEvent) {
    e.preventDefault();
    setError(''); setNotice(''); setBusy(true);
    try {
      await api.post('api/auth/forgot', { email: email.trim() });
      setNotice('If an account exists for that email, a reset link is on its way. It stays valid for 1 hour.');
    } catch (err) {
      setError(friendlyError(err, 'We couldn’t send the reset email just now. Please try again.'));
    } finally { setBusy(false); }
  }

  async function submitReset(e: React.FormEvent) {
    e.preventDefault();
    setError(''); setNotice(''); setBusy(true);
    try {
      await api.post('api/auth/reset', { token: token.trim(), password });
      toast('Password changed. Please sign in with your new password.', 'success');
      setMode('login'); setPassword(''); setToken('');
      window.location.hash = '#/inbox';
    } catch (err) {
      setError(friendlyError(err, 'That reset link didn’t work. Please request a new one.'));
    } finally { setBusy(false); }
  }

  return (
    <div className="auth-wrap">
      <form className="auth-card" onSubmit={mode === 'login' ? submitLogin : mode === 'forgot' ? submitForgot : submitReset}>
        <p className="auth-logo" aria-hidden="true">💬</p>
        <h1>{appName}</h1>
        <p className="auth-sub">{appTagline || 'Send and receive SMS & MMS from your assigned numbers.'}</p>
        {error ? <div className="auth-error" role="alert">{error}</div> : null}
        {notice ? <div className="auth-ok" role="status">{notice}</div> : null}

        {mode === 'login' && (
          <>
            <label className="field"><span className="field-label">Email address</span>
              <input type="email" required autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="you@company.com" />
            </label>
            <label className="field"><span className="field-label">Password</span>
              <input type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="Your password" />
            </label>
            <button type="submit" className="btn btn-primary btn-block" disabled={busy}>
              {busy ? 'Signing in…' : 'Sign in'}
            </button>
            <div className="auth-links">
              <span />
              <button type="button" className="link-btn" onClick={() => { setMode('forgot'); setError(''); setNotice(''); }}>
                Forgot your password?
              </button>
            </div>
          </>
        )}

        {mode === 'forgot' && (
          <>
            <label className="field"><span className="field-label">Email address</span>
              <input type="email" required autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="you@company.com" />
            </label>
            <button type="submit" className="btn btn-primary btn-block" disabled={busy}>
              {busy ? 'Sending…' : 'Email me a reset link'}
            </button>
            <div className="auth-links">
              <button type="button" className="link-btn" onClick={() => { setMode('login'); setError(''); setNotice(''); }}>Back to sign in</button>
              <button type="button" className="link-btn" onClick={() => { setMode('reset'); setError(''); setNotice(''); }}>I have a reset link</button>
            </div>
          </>
        )}

        {mode === 'reset' && (
          <>
            <label className="field"><span className="field-label">Reset code from your email link</span>
              <input type="text" required value={token} onChange={(e) => setToken(e.target.value)} placeholder="Paste the code, or open the emailed link" />
            </label>
            <label className="field"><span className="field-label">New password</span>
              <input type="password" required minLength={8} autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="At least 8 characters" />
            </label>
            <button type="submit" className="btn btn-primary btn-block" disabled={busy}>
              {busy ? 'Saving…' : 'Set new password'}
            </button>
            <div className="auth-links">
              <button type="button" className="link-btn" onClick={() => { setMode('login'); setError(''); setNotice(''); }}>Back to sign in</button>
              <span />
            </div>
          </>
        )}
      </form>
    </div>
  );
}
