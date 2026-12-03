import React, { useState } from 'react';
import { NavLink, useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext.jsx';
import { ROLE_CHR_PERSONNEL, ROLE_BIDDER, getRoleDisplayLabel } from '../utils/auth.js';

/**
 * Navigation Component
 * Provides the semantic HTML5 masthead, role-scoped sidebar navigation,
 * authenticated account header, and logout control for the CHR-CAR system.
 *
 * ACCESS CONTROL DESIGN:
 * - Displays ONLY links authorized for the authenticated user's MySQL-assigned role:
 *   - `chr_personnel` -> CHR Personnel navigation links only
 *   - `bidder`        -> Bidder / Supplier navigation links only
 * - Contains ZERO manual role switcher controls.
 *
 * Used by: App.jsx inside RoleProtectedLayout.
 */
export default function Navigation({ children }) {
  const navigate = useNavigate();
  const location = useLocation();
  const { user, logout } = useAuth();
  const [loggingOut, setLoggingOut] = useState(false);

  const isChrPersonnel = user?.role === ROLE_CHR_PERSONNEL;
  const isBidder = user?.role === ROLE_BIDDER;
  const roleLabel = getRoleDisplayLabel(user?.role);

  /**
   * Ends the active PHP session via `/api/auth/logout.php` and returns to `/login`.
   */
  const handleLogout = async () => {
    setLoggingOut(true);
    try {
      await logout();
    } finally {
      setLoggingOut(false);
      navigate('/login', { replace: true });
    }
  };

  return (
    <div>
      {/* Official Top Agency Masthead */}
      <header className="top-gov-bar">
        <div>
          <strong>Republic of the Philippines</strong> &bull; Commission on Human Rights &bull; Regional Office CAR
        </div>
        <div>
          <span style={{ marginRight: '16px', opacity: 0.9 }}>Cordillera Administrative Region</span>
          <span style={{ opacity: 0.85 }}>Procurement &amp; Finance Portal</span>
        </div>
      </header>

      <div className="app-container">
        {/* Semantic Sidebar Navigation */}
        <aside className="sidebar" aria-label="Main Navigation Sidebar">
          {/* Agency Branding */}
          <div className="sidebar-branding">
            <div className="agency-seal">CHR</div>
            <div className="branding-text">
              <h1>CHR-CAR</h1>
              <p>Procurement &amp; Finance</p>
            </div>
          </div>

          {/* Role-Scoped Navigation Links (no manual role switcher) */}
          <nav className="sidebar-nav" aria-label="Portal Navigation Links">
            {isChrPersonnel && (
              <>
                <div className="nav-section-title">CHR Personnel</div>
                <NavLink
                  to="/chr/dashboard"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Dashboard
                </NavLink>
                <NavLink
                  to="/chr/procurements"
                  end
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Procurement Records
                </NavLink>
                <NavLink
                  to="/chr/procurements/new"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  + Create Procurement
                </NavLink>
                <NavLink
                  to="/chr/bids"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Bids Evaluation
                </NavLink>
                <NavLink
                  to="/chr/financials"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Financial Monitoring
                </NavLink>
                <NavLink
                  to="/chr/history"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Transaction History
                </NavLink>
                <NavLink
                  to="/chr/export"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Export
                </NavLink>
              </>
            )}

            {isBidder && (
              <>
                <div className="nav-section-title">Bidder / Supplier</div>
                <NavLink
                  to="/bidder/opportunities"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Open Opportunities
                </NavLink>
                <NavLink
                  to="/bidder/submit-bid"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  Submit Quotation
                </NavLink>
                <NavLink
                  to="/bidder/my-quotations"
                  className={({ isActive }) => `sidebar-link ${isActive ? 'active' : ''}`}
                >
                  My Submitted Quotations
                </NavLink>
              </>
            )}
          </nav>

          {/* Signed-in Account Footer Inside Sidebar */}
          <div className="sidebar-footer">
            <div className="sidebar-account-name">{user?.full_name || 'Authenticated User'}</div>
            <div className="sidebar-account-role">{roleLabel}</div>
            <div className="sidebar-account-meta">
              ID: {user?.user_id || '—'}
              {isBidder && user?.company_name ? ` • ${user.company_name}` : ''}
            </div>
            <button
              type="button"
              onClick={handleLogout}
              disabled={loggingOut}
              className="sidebar-logout-btn no-print"
            >
              {loggingOut ? 'Signing Out...' : 'Sign Out'}
            </button>
          </div>
        </aside>

        {/* Main Content Area */}
        <div className="main-wrapper">
          {/* Semantic Header Bar */}
          <header className="app-header">
            <div className="header-title">
              <h2>Centralized Procurement Tracking and Financial Monitoring System</h2>
              <p>Commission on Human Rights &mdash; Cordillera Administrative Region (CHR-CAR)</p>
            </div>
            <div className="header-controls auth-header-controls no-print">
              <div className="auth-user-summary">
                <span className="auth-user-name">{user?.full_name}</span>
                <span className="auth-user-id">
                  {user?.user_id}
                  {isBidder && user?.company_name ? ` — ${user.company_name}` : ''}
                </span>
              </div>
              <span
                className={`auth-role-badge ${
                  isChrPersonnel ? 'auth-role-badge-chr' : 'auth-role-badge-bidder'
                }`}
              >
                {roleLabel}
              </span>
              <button
                type="button"
                onClick={handleLogout}
                disabled={loggingOut}
                className="btn btn-secondary btn-sm auth-logout-btn"
              >
                {loggingOut ? 'Signing Out...' : 'Log Out'}
              </button>
            </div>
          </header>

          {/* Main Semantic Body Viewport */}
          {location.pathname === '/chr/procurements' ||
          location.pathname === '/chr/procurements/new' ||
          location.pathname.endsWith('/edit') ? (
            <div className="content-body">
              {children}
            </div>
          ) : (
            <main className="content-body">
              {children}
            </main>
          )}
        </div>
      </div>
    </div>
  );
}
