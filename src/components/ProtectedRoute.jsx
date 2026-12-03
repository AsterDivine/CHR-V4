import React from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext.jsx';
import { getDefaultRouteForRole } from '../utils/auth.js';

/**
 * ProtectedRoute Component
 * Enforces frontend route protection aligned with server-side PHP RBAC:
 * - While checking the active PHP session (`/api/auth/me.php`), renders a clean loading notice.
 * - Unauthenticated visitors are redirected to `/login`.
 * - Authenticated users whose MySQL-assigned role does not match `allowedRole` are
 *   redirected automatically to their own role's default home page.
 *
 * @param {{
 *   allowedRole?: 'chr_personnel'|'bidder',
 *   children: React.ReactNode
 * }} props
 * @returns {JSX.Element}
 */
export default function ProtectedRoute({ allowedRole, children }) {
  const { user, authLoading } = useAuth();
  const location = useLocation();

  if (authLoading) {
    return (
      <main className="auth-loading-state">
        <section className="gov-card auth-loading-card" role="status" aria-live="polite">
          <div className="agency-seal auth-loading-seal" aria-hidden="true">CHR</div>
          <div className="auth-spinner auth-spinner-lg" aria-hidden="true" />
          <p className="auth-loading-title">Verifying active session...</p>
          <p className="auth-loading-subtitle">
            Checking your CHR-CAR authentication status with the local server.
          </p>
        </section>
      </main>
    );
  }

  if (!user) {
    return <Navigate to="/login" state={{ from: location.pathname }} replace />;
  }

  if (allowedRole && user.role !== allowedRole) {
    return <Navigate to={getDefaultRouteForRole(user.role)} replace />;
  }

  return <>{children}</>;
}
