import { useEffect, useState } from 'react';
import {
  clearCentralSession,
  getCentralSession,
  type CentralSession,
} from './api/central';
import { Layout, type CentralScreen } from './components/Layout';
import { ProtectedRoute } from './components/ProtectedRoute';
import { CatalogPage } from './pages/CatalogPage';
import { DashboardPage } from './pages/DashboardPage';
import { DistributorsPage } from './pages/DistributorsPage';
import { FuturePage } from './pages/FuturePage';
import { ShopsPage } from './pages/ShopsPage';
import { SyncEventsPage } from './pages/SyncEventsPage';

export function App() {
  const [session, setSession] = useState<CentralSession | null>(() => getCentralSession());
  const [activeScreen, setActiveScreen] = useState<CentralScreen>('dashboard');

  useEffect(() => {
    const onUnauthorized = () => {
      clearCentralSession();
      setSession(null);
    };
    window.addEventListener('kk:central-unauthorized', onUnauthorized);
    return () => window.removeEventListener('kk:central-unauthorized', onUnauthorized);
  }, []);

  const handleLogout = () => {
    clearCentralSession();
    setSession(null);
    setActiveScreen('dashboard');
  };

  return (
    <ProtectedRoute session={session} onLoginSuccess={setSession}>
      {session && (
        <Layout
          admin={session.admin}
          activeScreen={activeScreen}
          onNavigate={setActiveScreen}
          onLogout={handleLogout}
        >
          {activeScreen === 'dashboard' && <DashboardPage />}
          {activeScreen === 'shops' && <ShopsPage />}
          {activeScreen === 'catalog' && <CatalogPage />}
          {activeScreen === 'distributors' && <DistributorsPage />}
          {activeScreen === 'sync' && <SyncEventsPage />}
          {activeScreen === 'future' && <FuturePage />}
        </Layout>
      )}
    </ProtectedRoute>
  );
}
