import React from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext.jsx';
import { getDefaultRouteForRole } from '../utils/auth.js';

/**
 * Home Component (Root Route `/`)
 * Automatically routes users based on their live PHP/MySQL authentication state:
 * - Unauthenticated -> `/login`
 * - `chr_personnel` -> `/chr/dashboard`
 * - `bidder`        -> `/bidder/opportunities`
 *
 * Manual role selection is intentionally removed; roles are determined strictly
 * from the MySQL `users` table upon login.
 */
export default function Home() {
  const { user, authLoading } = useAuth();

  if (authLoading) {
    return (
      <main className="auth-loading-state">
        <section className="gov-card auth-loading-card" role="status" aria-live="polite">
          <div className="agency-seal auth-loading-seal" aria-hidden="true">CHR</div>
          <div className="auth-spinner auth-spinner-lg" aria-hidden="true" />
          <p className="auth-loading-title">Loading CHR-CAR Procurement Portal...</p>
          <p className="auth-loading-subtitle">
            Checking your active session with the local server.
          </p>
        </section>
      </main>
    );
  }

  if (!user) {
    return <Navigate to="/login" replace />;
  }

  return <Navigate to={getDefaultRouteForRole(user.role)} replace />;
}
