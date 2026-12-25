import React, { useState } from 'react';
import { ApiError, apiFetch, saveSession, type AuthSession } from '../api/client';
import { useI18n } from '../i18n';

interface LoginPageProps {
  onLoginSuccess: (session: AuthSession) => void;
}

export function LoginPage({ onLoginSuccess }: LoginPageProps) {
  const { lang, setLang, t } = useI18n();
  const [mode, setMode] = useState<'staff' | 'farmer'>('staff');
  const [username, setUsername] = useState('owner');
  const [password, setPassword] = useState('');
  const [mobile, setMobile] = useState('');
  const [pin, setPin] = useState('');
  const [pinConfirm, setPinConfirm] = useState('');
  const [needsConfirm, setNeedsConfirm] = useState(false);
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const switchMode = (nextMode: 'staff' | 'farmer') => {
    setMode(nextMode);
    setError('');
    setNeedsConfirm(false);
    setPinConfirm('');
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setSubmitting(true);
    try {
      const session =
        mode === 'staff'
          ? await apiFetch<AuthSession>('/v1/auth/login', {
              method: 'POST',
              body: { username, password },
              silentErrorToast: true,
            })
          : await apiFetch<AuthSession>('/v1/farmer/auth/login', {
              method: 'POST',
              body: needsConfirm ? { mobile, pin, pin_confirm: pinConfirm } : { mobile, pin },
              silentErrorToast: true,
            });
      saveSession(session);
      onLoginSuccess(session);
    } catch (err) {
      if (err instanceof ApiError) {
        if (mode === 'farmer' && err.code === 'invalid_pin') {
          setNeedsConfirm(true);
        }
        setError(`${err.code}: ${err.message}`);
      } else {
        setError('Unable to sign in');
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
            {t('brand.tagline')}
          </div>
          <h1 style={{ marginTop: 26 }}>
            Krushi
            <br />
            Kendra
          </h1>
          <p style={{ maxWidth: 340, color: 'var(--kk-earth)', marginTop: 14 }}>
            {t('login.heroBody')}
          </p>
        </div>

        <svg className="season-line" viewBox="0 0 360 54" fill="none" stroke="#a8a173" strokeWidth="1.5">
          <path d="M0 44 C50 40 70 14 120 22 S200 46 250 26 S320 8 360 14" />
          <circle cx="120" cy="22" r="3" fill="#3e4420" />
          <circle cx="250" cy="26" r="3" fill="#3e4420" />
        </svg>

        <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)' }}>
          {t('login.heroFoot')}
        </div>
      </div>

      <div className="login-form">
        <form className="login-card" onSubmit={handleSubmit}>
          <div className="kk-eyebrow">{t('login.eyebrow')}</div>
          <h1 style={{ margin: '8px 0 6px' }}>{t('login.title')}</h1>
          <p className="kk-muted" style={{ margin: '0 0 18px' }}>
            {t('login.subtitle')}
          </p>

          <div className="pills-row" role="group" aria-label="Login mode" style={{ marginBottom: 16 }}>
            <button
              type="button"
              className={`cat ${mode === 'staff' ? 'active' : ''}`}
              aria-pressed={mode === 'staff'}
              onClick={() => switchMode('staff')}
            >
              {t('login.modeStaff')}
            </button>
            <button
              type="button"
              className={`cat ${mode === 'farmer' ? 'active' : ''}`}
              aria-pressed={mode === 'farmer'}
              onClick={() => switchMode('farmer')}
            >
              {t('login.modeFarmer')}
            </button>
          </div>

          {error && (
            <div className="kk-banner kk-banner--danger" style={{ marginBottom: 16 }}>
              {error}
            </div>
          )}

          {mode === 'staff' ? (
            <>
              <div className="field">
                <label htmlFor="kk-username">{t('login.username')}</label>
                <input
                  id="kk-username"
                  className="kk-input"
                  value={username}
                  onChange={(e) => setUsername(e.target.value)}
                  autoComplete="username"
                  required
                />
              </div>

              <div className="field">
                <label htmlFor="kk-password">{t('login.password')}</label>
                <input
                  id="kk-password"
                  className="kk-input"
                  type="password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  autoComplete="current-password"
                  required
                />
              </div>
            </>
          ) : (
            <>
              <div className="field">
                <label htmlFor="kk-mobile">{t('login.mobile')}</label>
                <input
                  id="kk-mobile"
                  className="kk-input"
                  inputMode="tel"
                  value={mobile}
                  onChange={(e) => setMobile(e.target.value)}
                  autoComplete="tel"
                  required
                />
              </div>

              <div className="field">
                <label htmlFor="kk-pin">{t('login.pin')}</label>
                <input
                  id="kk-pin"
                  className="kk-input"
                  type="password"
                  inputMode="numeric"
                  value={pin}
                  onChange={(e) => setPin(e.target.value)}
                  autoComplete="current-password"
                  required
                />
              </div>

              {needsConfirm && (
                <>
                  <p className="kk-muted" style={{ fontSize: 12, margin: '6px 0 10px' }}>
                    {t('login.firstPinHint')}
                  </p>
                  <div className="field">
                    <label htmlFor="kk-pin-confirm">{t('login.pinConfirm')}</label>
                    <input
                      id="kk-pin-confirm"
                      className="kk-input"
                      type="password"
                      inputMode="numeric"
                      value={pinConfirm}
                      onChange={(e) => setPinConfirm(e.target.value)}
                      autoComplete="new-password"
                      required
                    />
                  </div>
                </>
              )}
            </>
          )}

          <div className="kk-row" style={{ margin: '18px 0 24px' }}>
            <span className="kk-eyebrow">{t('login.language')}</span>
            <div style={{ display: 'flex', gap: 6 }}>
              <button
                type="button"
                className={`kk-btn kk-btn--sm ${lang === 'hi' ? 'kk-btn--primary' : ''}`}
                onClick={() => setLang('hi')}
              >
                हिंदी
              </button>
              <button
                type="button"
                className={`kk-btn kk-btn--sm ${lang === 'en' ? 'kk-btn--primary' : ''}`}
                onClick={() => setLang('en')}
              >
                English
              </button>
            </div>
          </div>

          <button
            type="submit"
            className="kk-btn kk-btn--primary"
            style={{ width: '100%' }}
            disabled={submitting}
          >
            {submitting ? t('login.signingIn') : t('login.submit')}
          </button>

          <p className="mini-note">{t('login.note')}</p>
        </form>
      </div>
    </div>
  );
}
