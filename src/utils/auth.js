/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: src/utils/auth.js
 * =============================================================================
 *
 * Pure, deterministic authentication and role-based access helper functions.
 * Enforces strictly two valid roles assigned by the MySQL `users` table:
 * - `chr_personnel` : CHR-CAR Personnel
 * - `bidder`        : Prospective Bidder / Supplier
 *
 * Never stores credentials or session tokens in localStorage/sessionStorage.
 */

export const ROLE_CHR_PERSONNEL = 'chr_personnel';
export const ROLE_BIDDER = 'bidder';

/**
 * Normalizes a role string into one of the two supported roles, or null if invalid.
 *
 * @param {unknown} role
 * @returns {'chr_personnel'|'bidder'|null}
 */
export function normalizeUserRole(role) {
  if (typeof role !== 'string') {
    return null;
  }
  const cleaned = role.trim().toLowerCase();
  if (cleaned === ROLE_CHR_PERSONNEL) {
    return ROLE_CHR_PERSONNEL;
  }
  if (cleaned === ROLE_BIDDER) {
    return ROLE_BIDDER;
  }
  return null;
}

/**
 * Normalizes a raw user object returned by `/api/auth/login.php` or `/api/auth/me.php`
 * into a safe client user profile, discarding any unexpected/sensitive fields.
 *
 * @param {unknown} rawUser
 * @returns {{
 *   id: number,
 *   user_id: string,
 *   full_name: string,
 *   company_name: string|null,
 *   role: 'chr_personnel'|'bidder',
 *   is_active: boolean,
 *   created_at: string
 * }|null}
 */
export function normalizeSafeUser(rawUser) {
  if (!rawUser || typeof rawUser !== 'object') {
    return null;
  }

  /** @type {Record<string, unknown>} */
  const record = /** @type {Record<string, unknown>} */ (rawUser);
  const role = normalizeUserRole(record.role);
  const id = Number(record.id);
  const userId = typeof record.user_id === 'string' ? record.user_id.trim() : '';
  const fullName = typeof record.full_name === 'string' ? record.full_name.trim() : '';

  if (!role || !Number.isInteger(id) || id <= 0 || !userId) {
    return null;
  }

  const companyRaw = typeof record.company_name === 'string' ? record.company_name.trim() : '';

  return {
    id,
    user_id: userId,
    full_name: fullName || userId,
    company_name: companyRaw ? companyRaw : null,
    role,
    is_active: record.is_active === true || Number(record.is_active) === 1,
    created_at: typeof record.created_at === 'string' ? record.created_at : '',
  };
}

/**
 * Returns the default landing route for an authenticated user based strictly
 * on their MySQL-assigned role.
 *
 * @param {unknown} role
 * @returns {'/chr/dashboard'|'/bidder/opportunities'|'/login'}
 */
export function getDefaultRouteForRole(role) {
  const normalized = normalizeUserRole(role);
  if (normalized === ROLE_CHR_PERSONNEL) {
    return '/chr/dashboard';
  }
  if (normalized === ROLE_BIDDER) {
    return '/bidder/opportunities';
  }
  return '/login';
}

/**
 * Returns a human-readable role badge label for display in the CHR-CAR header.
 *
 * @param {unknown} role
 * @returns {string}
 */
export function getRoleDisplayLabel(role) {
  const normalized = normalizeUserRole(role);
  if (normalized === ROLE_CHR_PERSONNEL) {
    return 'CHR Personnel';
  }
  if (normalized === ROLE_BIDDER) {
    return 'Bidder / Supplier';
  }
  return 'Unauthenticated';
}

/**
 * Evaluates whether a user holding the given role is permitted to access a path.
 * - `/login` is always accessible.
 * - `/chr/*` requires `chr_personnel`.
 * - `/bidder/*` requires `bidder`.
 * - Any other authenticated route requires a valid role.
 *
 * @param {string} pathname
 * @param {unknown} role
 * @returns {boolean}
 */
export function isRouteAllowedForRole(pathname, role) {
  const cleanPath = typeof pathname === 'string' ? pathname.trim() : '';
  if (cleanPath === '/login') {
    return true;
  }

  const normalized = normalizeUserRole(role);
  if (!normalized) {
    return false;
  }

  if (cleanPath === '/chr' || cleanPath.startsWith('/chr/')) {
    return normalized === ROLE_CHR_PERSONNEL;
  }

  if (cleanPath === '/bidder' || cleanPath.startsWith('/bidder/')) {
    return normalized === ROLE_BIDDER;
  }

  return true;
}

/**
 * Validates login form inputs before submitting to `POST /api/auth/login.php`.
 *
 * @param {string} userId
 * @param {string} password
 * @returns {{ valid: boolean, error: string }}
 */
export function validateLoginFormInput(userId, password) {
  const trimmedId = typeof userId === 'string' ? userId.trim() : '';
  const rawPassword = typeof password === 'string' ? password : '';

  if (!trimmedId) {
    return { valid: false, error: 'Please enter your assigned User ID.' };
  }
  if (trimmedId.length > 60) {
    return { valid: false, error: 'User ID must not exceed 60 characters.' };
  }
  if (!rawPassword) {
    return { valid: false, error: 'Please enter your password.' };
  }

  return { valid: true, error: '' };
}
