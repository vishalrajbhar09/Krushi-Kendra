import { useState } from 'react';
import type { AuthSession } from '../api/client';
import { useI18n } from '../i18n';
import { FarmerBillsPage } from './FarmerBillsPage';
import { FarmerDashboardPage } from './FarmerDashboardPage';
import { FarmerProfilePage } from './FarmerProfilePage';
import { FarmerSchemesPage } from './FarmerSchemesPage';

type FarmerScreen = 'dashboard' | 'bills' | 'schemes' | 'profile';

interface FarmerAppProps {
  session: AuthSession;
  onLogout: () => void;
}

export function FarmerApp({ session, onLogout }: FarmerAppProps) {
  const { lang, setLang, t } = useI18n();
  const [activeScreen, setActiveScreen] = useState<FarmerScreen>('dashboard');

  if (session.role !== 'farmer') {
    return null;
  }

  const navItems: Array<{ id: FarmerScreen; label: string }> = [
    { id: 'dashboard', label: t('farmer.navDashboard') },
    { id: 'bills', label: t('farmer.navBills') },
    { id: 'schemes', label: t('farmer.navSchemes') },
    { id: 'profile', label: t('farmer.navProfile') },
  ];

  const initials = (session.full_name || 'K')
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('') || 'K';

  return (
    <div className="shell">
      <aside className="sidebar" aria-label="Farmer navigation">
        <div className="brand">
          <div className="brand-name">{t('brand.name')}</div>
          <div className="kk-eyebrow" style={{ marginTop: 2 }}>
            {session.shop.name.toUpperCase()}
          </div>
        </div>

        <div className="kk-eyebrow nav-label">{t('nav.menu')}</div>
        <nav className="nav">
          {navItems.map((item) => (
            <button
              key={item.id}
              type="button"
              className={`nav-item${activeScreen === item.id ? ' active' : ''}`}
              onClick={() => setActiveScreen(item.id)}
            >
              <span>{item.label}</span>
            </button>
          ))}
        </nav>

        <div className="sidebar-foot">
          <button type="button" className="kk-btn" style={{ width: '100%' }} onClick={onLogout}>
            {t('farmer.logout')}
          </button>
        </div>
      </aside>

      <div className="main">
        <header className="topbar">
          <div>
            <div className="kk-eyebrow">{session.shop.name.toUpperCase()}</div>
            <div className="greeting">
              {t('topbar.greetingPrefix')} {session.full_name}
            </div>
          </div>

          <div className="top-actions">
            <button
              type="button"
              className="kk-btn kk-btn--sm"
              onClick={() => setLang(lang === 'en' ? 'hi' : 'en')}
              aria-label="Toggle language"
            >
              {lang === 'en' ? 'हिंदी' : 'EN'}
            </button>
            <div className="avatar" title={session.full_name}>
              {initials}
            </div>
          </div>
        </header>

        <main className="content">
          {activeScreen === 'dashboard' && <FarmerDashboardPage />}
          {activeScreen === 'bills' && <FarmerBillsPage />}
          {activeScreen === 'schemes' && <FarmerSchemesPage />}
          {activeScreen === 'profile' && <FarmerProfilePage />}
        </main>
      </div>
    </div>
  );
}
