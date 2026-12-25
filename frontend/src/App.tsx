import { useCallback, useEffect, useState } from 'react';
import {
  apiFetch,
  clearSession,
  dismissToast,
  getSavedSession,
  subscribeToasts,
  type AuthSession,
  type ToastItem,
} from './api/client';
import { GuideTour } from './components/GuideTour';
import { Layout } from './components/Layout';
import type { AlertsData, ScreenId } from './components/NotificationBell';
import { ProtectedRoute } from './components/ProtectedRoute';
import { FarmerApp } from './farmer/FarmerApp';
import { I18nProvider } from './i18n';
import { AutomationsPage } from './pages/AutomationsPage';
import { BackupPage } from './pages/BackupPage';
import { DashboardPage } from './pages/DashboardPage';
import { FarmersPage } from './pages/FarmersPage';
import { InventoryPage } from './pages/InventoryPage';
import { LoginPage } from './pages/LoginPage';
import { MiniStorePage } from './pages/MiniStorePage';
import { PosPage } from './pages/PosPage';
import { PurchasePage } from './pages/PurchasePage';
import { ReportsPage } from './pages/ReportsPage';
import { VoicePage } from './pages/VoicePage';

export default function App() {
  const [session, setSession] = useState<AuthSession | null>(() => getSavedSession());
  const [activeScreen, setActiveScreen] = useState<ScreenId>('dashboard');
  const [repayFarmerId, setRepayFarmerId] = useState<string | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [alerts, setAlerts] = useState<AlertsData | null>(null);
  const [isOffline, setIsOffline] = useState<boolean>(() => !navigator.onLine);
  const [toasts, setToasts] = useState<ToastItem[]>([]);
  const [tourOpen, setTourOpen] = useState<boolean>(false);
  const [tourStep, setTourStep] = useState<number>(0);

  useEffect(() => subscribeToasts(setToasts), []);

  useEffect(() => {
    const onOnline = () => setIsOffline(false);
    const onOffline = () => setIsOffline(true);
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    return () => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
    };
  }, []);

  const handleLogout = useCallback(async () => {
    try {
      const endpoint = session?.role === 'farmer' ? '/v1/farmer/auth/logout' : '/v1/auth/logout';
      await apiFetch(endpoint, { method: 'POST', silentErrorToast: true });
    } catch {
      // Clear local session regardless of network state
    }
    clearSession();
    setSession(null);
    setActiveScreen('dashboard');
  }, [session?.role]);

  const handleAlertsLoaded = useCallback((next: AlertsData) => {
    setAlerts(next);
  }, []);

  const startTour = useCallback(() => {
    setTourStep(0);
    setTourOpen(true);
  }, []);

  const renderScreen = () => {
    switch (activeScreen) {
      case 'dashboard':
        return <DashboardPage onNavigate={setActiveScreen} onAlertsLoaded={handleAlertsLoaded} />;
      case 'pos':
        return (
          <PosPage
            isOffline={isOffline}
            onRecordRepayment={(fid) => {
              setRepayFarmerId(fid ?? null);
              setActiveScreen('farmers');
            }}
          />
        );
      case 'inventory':
        return <InventoryPage />;
      case 'farmers':
        return (
          <FarmersPage
            initialRepayFarmerId={repayFarmerId}
            onRepayHandled={() => setRepayFarmerId(null)}
          />
        );
      case 'purchase':
        return <PurchasePage />;
      case 'reports':
        return <ReportsPage />;
      case 'automations':
        return <AutomationsPage />;
      case 'voice':
        return <VoicePage />;
      case 'ministore':
        return <MiniStorePage />;
      case 'backup':
        return <BackupPage />;
    }
  };

  if (session?.role === 'farmer') {
    return (
      <I18nProvider>
        <FarmerApp session={session} onLogout={() => void handleLogout()} />
      </I18nProvider>
    );
  }

  return (
    <I18nProvider>
      <ProtectedRoute
        session={session}
        fallback={<LoginPage onLoginSuccess={(next) => setSession(next)} />}
      >
        {session && (
          <Layout
            session={session}
            activeScreen={activeScreen}
            onNavigate={setActiveScreen}
            onLogout={() => void handleLogout()}
            onStartTour={startTour}
            isOffline={isOffline}
            searchQuery={searchQuery}
            onSearchChange={setSearchQuery}
            alerts={alerts}
            onAlertsLoaded={handleAlertsLoaded}
          >
            {renderScreen()}
          </Layout>
        )}
      </ProtectedRoute>

      <GuideTour
        open={Boolean(session) && tourOpen}
        step={tourStep}
        onStepChange={setTourStep}
        onNavigate={setActiveScreen}
        onClose={() => setTourOpen(false)}
      />

      {toasts.length > 0 && (
        <div className="kk-toast-stack kk-no-print" aria-live="polite">
          {toasts.map((toast) => (
            <div key={toast.id} className={`kk-toast kk-toast--${toast.kind}`}>
              <span>{toast.message}</span>
              <button
                type="button"
                className="kk-btn kk-btn--sm"
                onClick={() => dismissToast(toast.id)}
                aria-label="Dismiss"
              >
                ×
              </button>
            </div>
          ))}
        </div>
      )}
    </I18nProvider>
  );
}
