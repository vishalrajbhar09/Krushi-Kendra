import React from 'react';
import type { AuthSession } from '../api/client';

interface ProtectedRouteProps {
  session: AuthSession | null;
  fallback: React.ReactNode;
  children: React.ReactNode;
}

export function ProtectedRoute({ session, fallback, children }: ProtectedRouteProps) {
  if (!session || !session.token) {
    return <>{fallback}</>;
  }
  return <>{children}</>;
}
