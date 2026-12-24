import React from 'react';
import type { AuthSession } from '../api/client';
import { useI18n, type TranslationKey } from '../i18n';
import { Header } from './Header';
import type { AlertsData, ScreenId } from './NotificationBell';

interface NavEntry {
  id: ScreenId;
  labelKey: TranslationKey;
  icon: React.ReactNode;
}

const NAV_ITEMS: NavEntry[] = [
  {
    id: 'dashboard',
    labelKey: 'nav.dashboard',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <rect x="2" y="2" width="7" height="7" />
        <rect x="11" y="2" width="7" height="7" />
        <rect x="2" y="11" width="7" height="7" />
        <rect x="11" y="11" width="7" height="7" />
      </svg>
    ),
  },
  {
    id: 'pos',
    labelKey: 'nav.pos',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M4 2h12v16l-2-1.5-2 1.5-2-1.5-2 1.5-2-1.5L4 18z" />
        <path d="M7 6h6M7 10h6" />
      </svg>
    ),
  },
  {
    id: 'inventory',
    labelKey: 'nav.inventory',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M10 2l8 4-8 4-8-4z" />
        <path d="M2 10l8 4 8-4M2 14l8 4 8-4" />
      </svg>
    ),
  },
  {
    id: 'farmers',
    labelKey: 'nav.farmers',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <circle cx="7" cy="7" r="3" />
        <path d="M2 17c0-3 2-5 5-5s5 2 5 5" />
        <path d="M14 7a3 3 0 110 6M14 14c2 0 4 1 4 3" />
      </svg>
    ),
  },
  {
    id: 'purchase',
    labelKey: 'nav.purchase',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M2 5h10v9H2zM12 8h4l2 3v3h-6z" />
        <circle cx="5" cy="16" r="1.5" />
        <circle cx="15" cy="16" r="1.5" />
      </svg>
    ),
  },
  {
    id: 'reports',
    labelKey: 'nav.reports',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M3 17h14M5 14V9M10 14V4M15 14v-7" />
      </svg>
    ),
  },
  {
    id: 'automations',
    labelKey: 'nav.automations',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M11 2L4 11h5l-1 7 8-10h-5z" />
      </svg>
    ),
  },
  {
    id: 'voice',
    labelKey: 'nav.voice',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <rect x="7" y="2" width="6" height="10" rx="3" />
        <path d="M4 10a6 6 0 0012 0M10 16v2" />
      </svg>
    ),
  },
  {
    id: 'ministore',
    labelKey: 'nav.ministore',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M3 7h14l-1 11H4zM2 7l2-4h12l2 4" />
      </svg>
    ),
  },
  {
    id: 'backup',
    labelKey: 'nav.backup',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M10 2l7 3v5c0 4-3 7-7 8-4-1-7-4-7-8V5z" />
      </svg>
    ),
  },
];

interface LayoutProps {
  session: AuthSession;
  activeScreen: ScreenId;
  onNavigate: (screen: ScreenId) => void;
  onLogout: () => void;
  onStartTour: () => void;
  isOffline: boolean;
  searchQuery: string;
  onSearchChange: (q: string) => void;
  alerts: AlertsData | null;
  onAlertsLoaded: (next: AlertsData) => void;
  children: React.ReactNode;
}

export function Layout({
  session,
  activeScreen,
  onNavigate,
  onLogout,
  onStartTour,
  isOffline,
  searchQuery,
  onSearchChange,
  alerts,
  onAlertsLoaded,
  children,
}: LayoutProps) {
  const { lang, setLang, t } = useI18n();

  return (
    <div className="shell">
      <aside className="sidebar kk-no-print">
        <div className="brand">
          <div className="brand-name">{t('brand.name')}</div>
          <div className="kk-eyebrow" style={{ marginTop: 2 }}>
            {t('brand.subtitle')}
          </div>
        </div>

        <div className="nav-label kk-eyebrow">{t('nav.menu')}</div>
        <nav className="nav" aria-label="Main navigation">
          {NAV_ITEMS.map((item) => (
            <button
              key={item.id}
              type="button"
              className={`nav-item ${activeScreen === item.id ? 'active' : ''}`}
              onClick={() => onNavigate(item.id)}
            >
              {item.icon}
              <span>{t(item.labelKey)}</span>
            </button>
          ))}
        </nav>

        <div className="sidebar-foot">
          <button type="button" className="foot-link" onClick={onStartTour}>
            <span className="foot-text">{t('footer.tour')}</span>
          </button>
          <button
            type="button"
            className="foot-link"
            onClick={() => setLang(lang === 'en' ? 'hi' : 'en')}
          >
            <span className="foot-text">EN | हिंदी</span>
          </button>
          <button type="button" className="foot-link" onClick={onLogout}>
            <span className="foot-text">{t('footer.logout')}</span>
          </button>
          <div className="kk-eyebrow foot-text" style={{ marginTop: 6 }}>
            {session.shop_id} · {t('footer.standalone')}
          </div>
        </div>
      </aside>

      <div className="main">
        <Header
          session={session}
          isOffline={isOffline}
          searchQuery={searchQuery}
          onSearchChange={onSearchChange}
          alerts={alerts}
          onAlertsLoaded={onAlertsLoaded}
          onNavigate={onNavigate}
          onStartTour={onStartTour}
        />
        <main className="content">{children}</main>
      </div>
    </div>
  );
}
