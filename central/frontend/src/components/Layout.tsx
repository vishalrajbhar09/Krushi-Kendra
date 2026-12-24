import React from 'react';
import type { CentralAdmin } from '../api/central';

export type CentralScreen = 'dashboard' | 'shops' | 'catalog' | 'distributors' | 'sync' | 'future';

interface LayoutProps {
  admin: CentralAdmin;
  activeScreen: CentralScreen;
  onNavigate: (s: CentralScreen) => void;
  onLogout: () => void;
  children: React.ReactNode;
}

const NAV_ITEMS: Array<{ id: CentralScreen; label: string; icon: React.ReactNode }> = [
  {
    id: 'dashboard',
    label: 'Dashboard',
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
    id: 'shops',
    label: 'Shops',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M3 8l1-4h12l1 4M4 8v9h12V8M8 17v-5h4v5" />
      </svg>
    ),
  },
  {
    id: 'catalog',
    label: 'Catalog & Schemes',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M10 2l8 4-8 4-8-4z" />
        <path d="M2 10l8 4 8-4M2 14l8 4 8-4" />
      </svg>
    ),
  },
  {
    id: 'distributors',
    label: 'Distributors',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M2 5h10v9H2zM12 8h4l2 3v3h-6z" />
        <circle cx="5" cy="16" r="1.5" />
        <circle cx="15" cy="16" r="1.5" />
      </svg>
    ),
  },
  {
    id: 'sync',
    label: 'Sync Events',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <path d="M16 7a6 6 0 00-10-3L4 6m0 7a6 6 0 0010 3l2-2" />
        <path d="M4 2v4h4M16 18v-4h-4" />
      </svg>
    ),
  },
  {
    id: 'future',
    label: 'Future',
    icon: (
      <svg className="ico" viewBox="0 0 20 20">
        <circle cx="10" cy="10" r="7" />
        <path d="M10 6v4l3 2" />
      </svg>
    ),
  },
];

export function Layout({ admin, activeScreen, onNavigate, onLogout, children }: LayoutProps) {
  const initials = (admin.full_name || admin.username || 'CA')
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('') || 'CA';

  const todayStr = new Date().toLocaleDateString('en-IN', {
    weekday: 'short',
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }).toUpperCase();

  return (
    <div className="shell">
      <aside className="sidebar" aria-label="Central navigation">
        <div className="brand">
          <div className="brand-name">Krushi Kendra</div>
          <div className="kk-eyebrow" style={{ marginTop: 2 }}>
            COMPANY CENTRAL
          </div>
        </div>

        <div className="kk-eyebrow nav-label">NETWORK</div>
        <nav className="nav">
          {NAV_ITEMS.map((item) => (
            <button
              key={item.id}
              type="button"
              className={`nav-item${activeScreen === item.id ? ' active' : ''}`}
              onClick={() => onNavigate(item.id)}
            >
              {item.icon}
              <span>{item.label}</span>
            </button>
          ))}
        </nav>

        <div className="sidebar-foot">
          <button
            type="button"
            className="kk-btn"
            style={{ width: '100%' }}
            onClick={onLogout}
          >
            Logout
          </button>
          <div className="kk-eyebrow" style={{ marginTop: 10 }}>
            DEMO EDITION · PORT 8081
          </div>
        </div>
      </aside>

      <div className="main">
        <header className="topbar">
          <div>
            <div className="kk-eyebrow">{todayStr} · MULTI-BRAND AGGREGATOR</div>
            <div className="greeting">Krushi Kendra Central</div>
          </div>

          <div className="top-actions">
            <span className="kk-pill kk-pill--ok">{admin.username.toUpperCase()}</span>
            <div className="avatar" title={admin.full_name || admin.username}>
              {initials}
            </div>
          </div>
        </header>

        <main className="content">{children}</main>
      </div>
    </div>
  );
}
