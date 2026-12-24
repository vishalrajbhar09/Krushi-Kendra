import React, { useState } from 'react';
import {
  CentralApiError,
  centralFetch,
  saveCentralSession,
  type CentralSession,
} from '../api/central';

interface LoginPageProps {
  onLoginSuccess: (session: CentralSession) => void;
}

export function LoginPage({ onLoginSuccess }: LoginPageProps) {
  const [username, setUsername] = useState('admin');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setSubmitting(true);
    try {
      const session = await centralFetch<CentralSession>('/v1/auth/login', {
        method: 'POST',
        body: { username, password },
      });
      saveCentralSession(session);
      onLoginSuccess(session);
    } catch (err) {
      if (err instanceof CentralApiError) {
        setError(`${err.code}: ${err.message}`);
      } else {
        setError('Unable to reach Central API');
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="login-wrap">
      <div className="login-hero">
        <div>
          <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)' }}>
            COMPANY CENTRAL · MULTI-BRAND NETWORK
          </div>
          <h1 style={{ marginTop: 26 }}>
            Krushi
            <br />
            Central
          </h1>
          <p style={{ maxWidth: 340, color: 'var(--kk-earth)', marginTop: 14 }}>
            Cross-shop sales analytics, multi-brand catalog &amp; scheme visibility, distributor directory, and conflict-safe outbox ingestion.
          </p>
        </div>

        <svg className="season-line" viewBox="0 0 360 54" fill="none" stroke="#a8a173" strokeWidth="1.5">
          <path d="M0 44 C50 40 70 14 120 22 S200 46 250 26 S320 8 360 14" />
          <circle cx="120" cy="22" r="3" fill="#3e4420" />
          <circle cx="250" cy="26" r="3" fill="#3e4420" />
        </svg>

        <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)' }}>
          LOCALHOST DEMO · PHP 8.4 + MARIADB · ENGLISH UI
        </div>
      </div>

      <div className="login-form">
        <form className="login-card" onSubmit={handleSubmit}>
          <div className="kk-eyebrow">CENTRAL ADMIN LOGIN</div>
          <h1 style={{ margin: '8px 0 6px' }}>Network Console</h1>
          <p className="kk-muted" style={{ margin: '0 0 24px' }}>
            Sign in to view aggregated retailer performance and sync telemetry.
          </p>

          {error && (
            <div className="kk-banner kk-banner--danger" style={{ marginBottom: 16 }}>
              {error}
            </div>
          )}

          <div className="kk-stack">
            <div>
              <label className="kk-label" htmlFor="central-username">
                Username
              </label>
              <input
                id="central-username"
                className="kk-input"
                value={username}
                onChange={(e) => setUsername(e.target.value)}
                autoComplete="username"
                required
              />
            </div>

            <div>
              <label className="kk-label" htmlFor="central-password">
                Password
              </label>
              <input
                id="central-password"
                type="password"
                className="kk-input"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="secret"
                autoComplete="current-password"
                required
              />
            </div>

            <button
              type="submit"
              className="kk-btn kk-btn--primary"
              disabled={submitting}
              style={{ marginTop: 6 }}
            >
              {submitting ? 'Signing in…' : 'Sign in'}
            </button>
          </div>

          <p className="kk-muted" style={{ marginTop: 18, fontSize: 12 }}>
            Demo admin credentials: <strong>admin</strong> / <strong>secret</strong>
          </p>
        </form>
      </div>
    </div>
  );
}
