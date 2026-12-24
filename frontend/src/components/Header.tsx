import { useEffect, useRef, useState } from 'react';
import { pushToast, type AuthSession } from '../api/client';
import { syncToCentral } from '../api/centralSync';
import { useI18n } from '../i18n';
import { NotificationBell, type AlertsData, type ScreenId } from './NotificationBell';

interface HeaderProps {
  session: AuthSession;
  isOffline: boolean;
  searchQuery: string;
  onSearchChange: (q: string) => void;
  alerts: AlertsData | null;
  onAlertsLoaded: (next: AlertsData) => void;
  onNavigate: (screen: ScreenId) => void;
  onStartTour: () => void;
}

export function Header({
  session,
  isOffline,
  searchQuery,
  onSearchChange,
  alerts,
  onAlertsLoaded,
  onNavigate,
  onStartTour,
}: HeaderProps) {
  const { lang, setLang, t } = useI18n();
  const searchRef = useRef<HTMLInputElement | null>(null);
  const [syncing, setSyncing] = useState(false);

  const handleSyncCentral = async () => {
    if (syncing || isOffline) return;
    setSyncing(true);
    try {
      const res = await syncToCentral();
      pushToast(
        'ok',
        res.pushed === 0
          ? 'Central already up to date (0 pending events)'
          : `Synced ${res.acked}/${res.pushed} events to Central (cursor #${res.cursor})`
      );
    } catch (err) {
      pushToast('error', err instanceof Error ? err.message : 'Central sync failed');
    } finally {
      setSyncing(false);
    }
  };

  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'F2') {
        e.preventDefault();
        searchRef.current?.focus();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, []);

  const todayStr = new Date().toLocaleDateString('en-IN', {
    weekday: 'short',
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }).toUpperCase();

  const ownerName = session.full_name || session.shop.owner_name || session.username;
  const initials = ownerName
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('') || 'KK';

  return (
    <header className="topbar kk-no-print">
      <div>
        <div className="kk-eyebrow">
          {todayStr} · {session.shop.name.toUpperCase()}
        </div>
        <div className="greeting">
          {t('topbar.greetingPrefix')} {ownerName}
        </div>
      </div>

      <div className="top-search">
        <input
          ref={searchRef}
          className="kk-input"
          value={searchQuery}
          onChange={(e) => onSearchChange(e.target.value)}
          placeholder={t('topbar.searchPlaceholder')}
          style={{ background: 'var(--kk-surface-subtle)' }}
          aria-label="Global search"
        />
      </div>

      <div className="top-actions">
        {isOffline && <span className="kk-pill kk-pill--warn">{t('topbar.offlineSafe')}</span>}

        <button
          type="button"
          className="kk-btn kk-btn--sm"
          onClick={() => setLang(lang === 'en' ? 'hi' : 'en')}
          aria-label="Toggle language"
        >
          {lang === 'en' ? 'हिंदी' : 'EN'}
        </button>

        <button
          type="button"
          className="kk-btn kk-btn--sm"
          onClick={onStartTour}
          title={t('footer.tour')}
          aria-label={t('footer.tour')}
        >
          ?
        </button>

        <NotificationBell
          alerts={alerts}
          onAlertsLoaded={onAlertsLoaded}
          onNavigate={onNavigate}
        />

        <button
          type="button"
          className="kk-btn kk-btn--sm"
          onClick={handleSyncCentral}
          disabled={syncing || isOffline}
          aria-label="Sync to Central"
        >
          {syncing ? t('topbar.syncing') : t('topbar.syncCentral')}
        </button>

        <button type="button" className="kk-btn kk-btn--primary" onClick={() => onNavigate('pos')}>
          {t('topbar.newBill')}
        </button>

        <div className="avatar" title={ownerName}>
          {initials}
        </div>
      </div>
    </header>
  );
}
