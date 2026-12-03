import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext.jsx';
import { getDefaultRouteForRole, validateLoginFormInput } from '../utils/auth.js';

/**
 * Login Page Component
 * Semantic HTML5 login interface for the CHR-CAR Centralized Procurement System.
 *
 * SECURITY & DESIGN RULES:
 * - Accepts ONLY User ID and Password (NO role selection dropdown or switcher).
 * - Includes an accessible Show / Hide password toggle button.
 * - Uses semantic HTML5 elements: <main>, <section>, <form>, <label>, <input>, <button>.
 * - The user's role (`chr_personnel` or `bidder`) is determined exclusively by MySQL
 *   via `POST /api/auth/login.php` and native PHP sessions.
 * - Works 100% offline with local PHP built-in server and MySQL.
 */
export default function Login() {
  const navigate = useNavigate();
  const { user, authLoading, sessionNotice, login } = useAuth();

  const [userId, setUserId] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState('');

  // Automatically redirect authenticated users to their MySQL-assigned portal
  useEffect(() => {
    if (!authLoading && user) {
      navigate(getDefaultRouteForRole(user.role), { replace: true });
    }
  }, [authLoading, user, navigate]);

  /**
   * Toggles password visibility between masked (`password`) and plain text (`text`).
   */
  const handleTogglePasswordVisibility = () => {
    setShowPassword((prev) => !prev);
  };

  /**
   * Validates inputs and submits credentials to PHP `POST /api/auth/login.php`.
   *
   * @param {React.FormEvent} e
   */
  const handleSubmit = async (e) => {
    e.preventDefault();
    setErrorMessage('');

    const check = validateLoginFormInput(userId, password);
    if (!check.valid) {
      setErrorMessage(check.error);
      return;
    }

    setSubmitting(true);
    try {
      const authenticatedUser = await login(userId.trim(), password);
      setPassword('');
      setShowPassword(false);
      navigate(getDefaultRouteForRole(authenticatedUser.role), { replace: true });
    } catch (err) {
      setErrorMessage(err?.message || 'Invalid User ID or password. Please try again.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="login-page-shell">
      <header className="top-gov-bar">
        <div>
          <strong>Republic of the Philippines</strong> &bull; Commission on Human Rights &bull; Regional Office CAR
        </div>
        <div>
          <span style={{ opacity: 0.9 }}>Cordillera Administrative Region &bull; Procurement &amp; Finance Portal</span>
        </div>
      </header>

      <main className="login-main">
        <section className="gov-card login-card" aria-labelledby="login-heading">
          <header className="login-card-header">
            <div className="agency-seal login-agency-seal" aria-hidden="true">CHR</div>
            <p className="login-agency-kicker">
              Commission on Human Rights &mdash; Cordillera Administrative Region
            </p>
            <h1 id="login-heading" className="login-title">
              Centralized Procurement System
            </h1>
            <p className="login-subtitle">
              Sign in with your assigned User ID and password. Your authorized portal
              opens automatically after verification.
            </p>
          </header>

          <div className="login-card-body">
            {authLoading ? (
              <div className="login-session-check" role="status" aria-live="polite">
                <span className="auth-spinner auth-spinner-lg" aria-hidden="true" />
                <p className="auth-loading-title">Verifying active session...</p>
                <p className="auth-loading-subtitle">
                  Checking your CHR-CAR session with the local PHP server.
                </p>
              </div>
            ) : (
              <>
                {sessionNotice && !errorMessage && (
                  <aside className="notice-box warning login-alert" role="alert">
                    <div>
                      <strong>Backend Connection Notice:</strong> {sessionNotice}
                    </div>
                  </aside>
                )}

                {errorMessage && (
                  <aside className="login-error-alert" role="alert">
                    <strong>Sign-In Failed:</strong> {errorMessage}
                  </aside>
                )}

                <form onSubmit={handleSubmit} className="login-form" noValidate>
                  <div className="form-group">
                    <label htmlFor="login-user-id" className="form-label">
                      User ID <span className="required">*</span>
                    </label>
                    <input
                      id="login-user-id"
                      name="user_id"
                      type="text"
                      autoComplete="username"
                      className="form-input"
                      placeholder="Enter your assigned User ID"
                      value={userId}
                      onChange={(e) => setUserId(e.target.value)}
                      disabled={submitting}
                      maxLength={60}
                      required
                      autoFocus
                    />
                  </div>

                  <div className="form-group">
                    <label htmlFor="login-password" className="form-label">
                      Password <span className="required">*</span>
                    </label>
                    <div className="password-input-wrapper">
                      <input
                        id="login-password"
                        name="password"
                        type={showPassword ? 'text' : 'password'}
                        autoComplete="current-password"
                        className="form-input password-input-field"
                        placeholder="Enter your password"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        disabled={submitting}
                        required
                      />
                      <button
                        type="button"
                        className="password-toggle-btn"
                        onClick={handleTogglePasswordVisibility}
                        disabled={submitting}
                        aria-label={showPassword ? 'Hide password' : 'Show password'}
                        aria-pressed={showPassword}
                      >
                        {showPassword ? 'Hide' : 'Show'}
                      </button>
                    </div>
                  </div>

                  <button
                    type="submit"
                    className="btn btn-primary login-submit-btn"
                    disabled={submitting}
                  >
                    {submitting ? (
                      <>
                        <span className="auth-spinner auth-spinner-light" aria-hidden="true" />
                        <span>Signing In...</span>
                      </>
                    ) : (
                      'Sign In'
                    )}
                  </button>
                </form>
              </>
            )}
          </div>

          <footer className="login-card-footer">
            <p>
              Accounts are provisioned locally by the CHR-CAR system administrator.
              Works fully offline using local PHP sessions and MySQL authentication.
            </p>
          </footer>
        </section>
      </main>
    </div>
  );
}
