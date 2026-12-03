import React, { createContext, useContext, useState, useEffect, useCallback } from 'react';
import {
  fetchCurrentUser,
  loginUser,
  logoutUser,
  clearStoredCsrfToken,
  registerUnauthorizedHandler,
} from '../services/api.js';
import { normalizeSafeUser } from '../utils/auth.js';

/**
 * React Context holding the authenticated CHR-CAR user profile and session helpers.
 * Session state is backed exclusively by native PHP HttpOnly session cookies verified
 * against MySQL via `/api/auth/me.php` — never stored in localStorage/sessionStorage.
 */
const AuthContext = createContext(null);

/**
 * AuthProvider Component
 * Wraps the entire application in `App.jsx` and synchronizes React auth state with
 * the PHP backend session on initial mount, login, logout, and mid-session expiry.
 *
 * @param {{ children: React.ReactNode }} props
 * @returns {JSX.Element}
 */
export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [authLoading, setAuthLoading] = useState(true);
  const [sessionNotice, setSessionNotice] = useState('');

  /**
   * Verifies the current PHP session cookie against `GET /api/auth/me.php`.
   * Sets `user` when active, or clears state when unauthenticated (HTTP 401).
   */
  const refreshSession = useCallback(async () => {
    setAuthLoading(true);
    try {
      const payload = await fetchCurrentUser();
      const safeUser = normalizeSafeUser(payload?.user);
      setUser(safeUser);
      setSessionNotice('');
    } catch (err) {
      // HTTP 401 simply means no active session yet — not a fatal error
      if (err?.status === 401 || err?.status === 403) {
        clearStoredCsrfToken();
        setUser(null);
        setSessionNotice('');
      } else {
        clearStoredCsrfToken();
        setUser(null);
        setSessionNotice(err?.message || 'Unable to verify session with PHP backend.');
      }
    } finally {
      setAuthLoading(false);
    }
  }, []);

  useEffect(() => {
    refreshSession();
  }, [refreshSession]);

  // Keep frontend state synchronized if the PHP session expires during use
  useEffect(() => {
    registerUnauthorizedHandler(() => {
      setUser(null);
      setSessionNotice('Your session has expired. Please sign in again.');
    });
    return () => {
      registerUnauthorizedHandler(null);
    };
  }, []);

  /**
   * Authenticates using User ID and Password via `POST /api/auth/login.php`.
   * Automatically receives the user's authoritative role from MySQL.
   *
   * @param {string} userId
   * @param {string} password
   * @returns {Promise<object>} Normalized safe user profile.
   */
  const login = useCallback(async (userId, password) => {
    const payload = await loginUser(userId, password);
    const safeUser = normalizeSafeUser(payload?.user);
    if (!safeUser) {
      throw new Error('Authentication succeeded, but the server returned an invalid user profile.');
    }
    setUser(safeUser);
    setSessionNotice('');
    return safeUser;
  }, []);

  /**
   * Ends the current PHP session via `POST /api/auth/logout.php` and clears client state.
   */
  const logout = useCallback(async () => {
    try {
      await logoutUser();
    } catch {
      // Even if the server session already expired, ensure local state is cleared
    } finally {
      clearStoredCsrfToken();
      setUser(null);
      setSessionNotice('');
    }
  }, []);

  return (
    <AuthContext.Provider
      value={{
        user,
        authLoading,
        sessionNotice,
        isAuthenticated: Boolean(user),
        login,
        logout,
        refreshSession,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
}

/**
 * Hook to access authentication state and actions (`user`, `authLoading`, `login`, `logout`).
 *
 * @returns {{
 *   user: {
 *     id: number,
 *     user_id: string,
 *     full_name: string,
 *     company_name: string|null,
 *     role: 'chr_personnel'|'bidder',
 *     is_active: boolean,
 *     created_at: string
 *   }|null,
 *   authLoading: boolean,
 *   sessionNotice: string,
 *   isAuthenticated: boolean,
 *   login: (userId: string, password: string) => Promise<object>,
 *   logout: () => Promise<void>,
 *   refreshSession: () => Promise<void>
 * }}
 */
export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) {
    throw new Error('useAuth() must be used within an <AuthProvider>.');
  }
  return ctx;
}
