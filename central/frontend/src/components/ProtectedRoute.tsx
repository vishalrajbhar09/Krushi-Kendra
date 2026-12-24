import React from 'react';
import type { CentralSession } from '../api/central';
import { LoginPage } from '../pages/LoginPage';

interface ProtectedRouteProps {
  session: CentralSession | null;
  onLoginSuccess: (session: CentralSession) => void;
  children: React.ReactNode;
}

export function ProtectedRoute({ session, onLoginSuccess, children }: ProtectedRouteProps) {
  if (!session) {
    return <LoginPage onLoginSuccess={onLoginSuccess} />;
  }
  return <>{children}</>;
}
