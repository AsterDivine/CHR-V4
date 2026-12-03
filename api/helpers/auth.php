<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/auth.php
 * =============================================================================
 *
 * PURPOSE:
 * Reusable native PHP session authentication, role-based access control (RBAC),
 * CSRF protection, and login brute-force throttling helper.
 *
 * SUPPORTED ROLES (EXACTLY TWO):
 * - `chr_personnel` : CHR-CAR staff (procurement management, bid evaluation,
 *                     financial monitoring, BURS/DV export, automated validation,
 *                     AI assistance, transaction history).
 * - `bidder`        : Prospective supplier/bidder (view open opportunities,
 *                     submit quotations linked to their account, view own bids).
 *
 * SECURITY DESIGN:
 * - Native PHP sessions ONLY (no JWT, Firebase, OAuth, or external auth).
 * - `HttpOnly` session cookies (`session.cookie_httponly = 1`) with `SameSite=Lax`
 *   on local HTTP and `Secure=true` automatically enabled when served over HTTPS.
 * - Strict session mode (`session.use_strict_mode = 1`) and `session_regenerate_id(true)`
 *   on successful login to prevent session fixation.
 * - Per-session cryptographic CSRF token (`X-CSRF-Token` header verified with
 *   `hash_equals()`) for all state-changing (`POST`, `PUT`, `DELETE`) requests.
 * - Basic file-backed rate limiting / temporary lockout against repeated failed
 *   login attempts per IP and User ID.
 * - Strictly offline: depends only on local PHP + MySQLi (`users` table).
 *
 * Used by: api/auth/* and all protected endpoints under api/procurements/ and api/documents/.
 * Database tables affected: Read-only SELECT on `users` (prepared statements).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/response.php';

define('CHR_AUTH_SESSION_NAME', 'CHR_CAR_SESSION');
define('CHR_ROLE_PERSONNEL', 'chr_personnel');
define('CHR_ROLE_BIDDER', 'bidder');
define('CHR_LOGIN_MAX_ATTEMPTS', 5);
define('CHR_LOGIN_WINDOW_SECONDS', 900); // 15-minute lockout window

/**
 * Detects whether the current HTTP request was received over HTTPS (including
 * reverse-proxy `X-Forwarded-Proto: https` in production).
 *
 * @return bool True when running over HTTPS.
 */
function isHttpsRequest() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

/**
 * Returns the standardized session cookie options:
 * - `httponly = true` (prevents JavaScript from reading the session cookie)
 * - `secure = true` automatically when served over HTTPS in production
 * - `samesite = 'Lax'` (supports local `http://localhost:3000` -> `http://localhost:8000`
 *   same-site requests while blocking cross-site POST forgery)
 *
 * @param int $lifetime Cookie lifetime in seconds (0 = session cookie until browser closes).
 * @return array<string, mixed> Cookie parameters for `session_set_cookie_params()` / `setcookie()`.
 */
function getAuthSessionCookieOptions($lifetime = 0) {
    $secure = isHttpsRequest();
    return [
        'lifetime' => (int)$lifetime,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/**
 * Starts and configures the native PHP session safely if not already active.
 * Ensures HttpOnly, strict session mode, and an active per-session CSRF token.
 *
 * @return void
 */
function startAuthSession() {
    if (PHP_SAPI === 'cli') {
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        session_name(CHR_AUTH_SESSION_NAME);
        session_set_cookie_params(getAuthSessionCookieOptions(0));
        session_start();
    }

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

/**
 * Returns the active per-session CSRF token (creating the session if needed).
 *
 * @return string 64-character hex CSRF token.
 */
function getCsrfToken() {
    startAuthSession();
    return (string)($_SESSION['csrf_token'] ?? '');
}

/**
 * Strips sensitive fields (such as `password_hash`) and returns only safe user
 * account properties suitable for JSON API responses.
 *
 * @param array $row Raw row from MySQL `users` table.
 * @return array Safe public user profile array.
 */
function formatSafeUser($row) {
    return [
        'id'           => (int)($row['id'] ?? 0),
        'user_id'      => (string)($row['user_id'] ?? ''),
        'full_name'    => (string)($row['full_name'] ?? ''),
        'company_name' => isset($row['company_name']) && $row['company_name'] !== ''
            ? (string)$row['company_name']
            : null,
        'role'         => (string)($row['role'] ?? ''),
        'is_active'    => (int)($row['is_active'] ?? 0) === 1,
        'created_at'   => (string)($row['created_at'] ?? ''),
    ];
}

/**
 * Queries the MySQL `users` table by internal primary key ID using a prepared
 * statement to verify the account still exists and remains active.
 *
 * @param mysqli $conn   Active MySQLi connection.
 * @param int    $userId Internal `users.id` primary key.
 * @return array|null Safe user array if active, or null if not found/inactive.
 */
function fetchActiveUserByInternalId($conn, $userId) {
    $stmt = $conn->prepare('
        SELECT id, user_id, full_name, company_name, role, is_active, created_at
        FROM users
        WHERE id = ?
          AND is_active = 1
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    if (!$row) {
        return null;
    }

    $role = (string)($row['role'] ?? '');
    if ($role !== CHR_ROLE_PERSONNEL && $role !== CHR_ROLE_BIDDER) {
        return null;
    }

    return formatSafeUser($row);
}

/**
 * Stores the authenticated user's internal ID and assigned role into the PHP
 * session after regenerating the session ID and rotating the CSRF token.
 *
 * @param array $safeUser Safe user array from `formatSafeUser()`.
 * @return string Newly rotated CSRF token for the authenticated session.
 */
function establishAuthenticatedSession($safeUser) {
    startAuthSession();

    // Prevent session fixation attacks by rotating the PHP session ID on login
    session_regenerate_id(true);

    $_SESSION['auth_internal_id'] = (int)$safeUser['id'];
    $_SESSION['auth_user_id']     = (string)$safeUser['user_id'];
    $_SESSION['auth_role']        = (string)$safeUser['role'];
    $_SESSION['auth_logged_in_at'] = date('Y-m-d H:i:s');
    $_SESSION['csrf_token']       = bin2hex(random_bytes(32));

    return (string)$_SESSION['csrf_token'];
}

/**
 * Completely destroys the active PHP session and invalidates the browser's
 * session cookie.
 *
 * @return void
 */
function destroyAuthenticatedSession() {
    startAuthSession();

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $opts = getAuthSessionCookieOptions(0);
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $opts['path'],
            'domain'   => $opts['domain'],
            'secure'   => $opts['secure'],
            'httponly' => $opts['httponly'],
            'samesite' => $opts['samesite'],
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Retrieves the currently authenticated user by validating the PHP session
 * against the live MySQL `users` table (`is_active = 1`).
 * Automatically destroys the session if the account was deactivated or deleted.
 *
 * @param mysqli|null $conn Optional active MySQLi connection.
 * @return array|null Safe user array if authenticated, or null if unauthenticated.
 */
function getAuthenticatedUser($conn = null) {
    static $cachedUser = false;

    startAuthSession();

    if (empty($_SESSION['auth_internal_id']) || empty($_SESSION['auth_role'])) {
        return null;
    }

    $internalId = (int)$_SESSION['auth_internal_id'];
    if ($internalId <= 0) {
        return null;
    }

    if ($cachedUser !== false && is_array($cachedUser) && (int)$cachedUser['id'] === $internalId) {
        return $cachedUser;
    }

    $db = $conn ?: getDbConnection();
    $user = fetchActiveUserByInternalId($db, $internalId);
    if (!$user) {
        // Account was deactivated or removed since login — terminate session immediately
        destroyAuthenticatedSession();
        $cachedUser = null;
        return null;
    }

    // Keep session role synchronized with authoritative MySQL role
    $_SESSION['auth_role'] = $user['role'];
    $cachedUser = $user;
    return $user;
}

/**
 * Returns true if the current request has a valid, active authenticated session.
 *
 * @param mysqli|null $conn Optional active MySQLi connection.
 * @return bool True when logged in.
 */
function isLoggedIn($conn = null) {
    return getAuthenticatedUser($conn) !== null;
}

/**
 * Checks whether the currently authenticated user holds one of the specified roles.
 *
 * @param string|array<int, string> $allowedRoles Role string or array of allowed roles.
 * @param mysqli|null               $conn         Optional active MySQLi connection.
 * @return bool True if authenticated and role matches.
 */
function hasRequiredRole($allowedRoles, $conn = null) {
    $user = getAuthenticatedUser($conn);
    if (!$user) {
        return false;
    }
    $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];
    return in_array($user['role'], $roles, true);
}

/**
 * Clears any active PHP output buffer (such as in binary XLSX export endpoints)
 * before emitting a clean JSON authentication/authorization error response.
 *
 * @return void
 */
function clearAuthOutputBuffers() {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}

/**
 * Terminates execution with HTTP 401 Unauthorized using the standard JSON helper.
 *
 * @param string $message Custom error message.
 * @return void
 */
function respondUnauthorized($message = 'Authentication required. Please sign in with your CHR-CAR account.') {
    clearAuthOutputBuffers();
    sendError($message, ['error_code' => 'UNAUTHENTICATED'], 401);
}

/**
 * Terminates execution with HTTP 403 Forbidden using the standard JSON helper.
 *
 * @param string $message Custom error message.
 * @return void
 */
function respondForbidden($message = 'Access denied. Your account role is not authorized to perform this action.') {
    clearAuthOutputBuffers();
    sendError($message, ['error_code' => 'FORBIDDEN'], 403);
}

/**
 * Enforces that the request comes from an authenticated user (either role).
 * Returns HTTP 401 if unauthenticated.
 *
 * @param mysqli|null $conn Optional active MySQLi connection.
 * @return array Authenticated safe user array.
 */
function requireAuth($conn = null) {
    $user = getAuthenticatedUser($conn);
    if (!$user) {
        respondUnauthorized();
    }
    return $user;
}

/**
 * Enforces both authentication AND a required role (`chr_personnel` or `bidder`).
 * Returns HTTP 401 if unauthenticated or HTTP 403 if the user's role is unauthorized.
 *
 * @param string|array<int, string> $allowedRoles Required role(s).
 * @param mysqli|null               $conn         Optional active MySQLi connection.
 * @return array Authenticated safe user array.
 */
function requireRole($allowedRoles, $conn = null) {
    $user = requireAuth($conn);
    $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];
    if (!in_array($user['role'], $roles, true)) {
        respondForbidden();
    }
    return $user;
}

/**
 * Verifies the per-session CSRF token on state-changing HTTP methods
 * (`POST`, `PUT`, `PATCH`, `DELETE`) using constant-time `hash_equals()`.
 *
 * Accepts the token via the `X-CSRF-Token` HTTP request header (preferred).
 * Returns HTTP 403 if missing or invalid.
 *
 * @return void
 */
function requireCsrfToken() {
    startAuthSession();

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') {
        return;
    }

    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    $headerToken = '';

    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $headerToken = trim((string)$_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    if ($sessionToken === '' || $headerToken === '' || !hash_equals($sessionToken, $headerToken)) {
        clearAuthOutputBuffers();
        sendError(
            'Security verification failed (invalid or missing CSRF token). Please refresh the page and try again.',
            ['error_code' => 'CSRF_TOKEN_INVALID'],
            403
        );
    }
}

/**
 * Returns the confined temporary file path used to track failed login attempts.
 *
 * @return string Absolute path inside the OS temporary directory.
 */
function getLoginThrottleFilePath() {
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'chr_car_login_attempts.json';
}

/**
 * Builds a privacy-preserving hashed throttle key combining client IP and User ID.
 *
 * @param string $clientIp Client remote IP address.
 * @param string $userId   Attempted login identifier.
 * @return string SHA-256 bucket key.
 */
function buildLoginThrottleKey($clientIp, $userId) {
    return hash('sha256', trim((string)$clientIp) . '|' . strtolower(trim((string)$userId)));
}

/**
 * Reads and prunes expired login attempt buckets from the local throttle file.
 *
 * @return array<string, array<int, int>> Active attempt timestamps keyed by bucket hash.
 */
function loadLoginAttemptBuckets() {
    $path = getLoginThrottleFilePath();
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }

    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    $cutoff = time() - CHR_LOGIN_WINDOW_SECONDS;
    $cleaned = [];
    foreach ($decoded as $key => $timestamps) {
        if (!is_array($timestamps)) {
            continue;
        }
        $recent = array_values(array_filter($timestamps, function ($ts) use ($cutoff) {
            return is_int($ts) && $ts >= $cutoff;
        }));
        if (!empty($recent)) {
            $cleaned[$key] = $recent;
        }
    }

    return $cleaned;
}

/**
 * Persists pruned login attempt buckets safely using an exclusive lock.
 *
 * @param array<string, array<int, int>> $buckets Attempt timestamps map.
 * @return void
 */
function saveLoginAttemptBuckets($buckets) {
    $path = getLoginThrottleFilePath();
    $encoded = json_encode($buckets);
    if ($encoded !== false) {
        @file_put_contents($path, $encoded, LOCK_EX);
    }
}

/**
 * Checks whether a login attempt for the given client IP + User ID is currently
 * locked out due to repeated failures (`>= 5` failures within 15 minutes).
 *
 * @param string $clientIp Client IP address.
 * @param string $userId   Attempted User ID.
 * @return array{blocked: bool, retry_after_seconds: int}
 */
function checkLoginRateLimit($clientIp, $userId) {
    $buckets = loadLoginAttemptBuckets();
    $key = buildLoginThrottleKey($clientIp, $userId);
    $attempts = $buckets[$key] ?? [];

    if (count($attempts) >= CHR_LOGIN_MAX_ATTEMPTS) {
        $oldestAttempt = min($attempts);
        $retryAfter = max(1, ($oldestAttempt + CHR_LOGIN_WINDOW_SECONDS) - time());
        return [
            'blocked'             => true,
            'retry_after_seconds' => $retryAfter,
        ];
    }

    return [
        'blocked'             => false,
        'retry_after_seconds' => 0,
    ];
}

/**
 * Records a failed login timestamp for the given client IP + User ID.
 *
 * @param string $clientIp Client IP address.
 * @param string $userId   Attempted User ID.
 * @return void
 */
function recordFailedLoginAttempt($clientIp, $userId) {
    $buckets = loadLoginAttemptBuckets();
    $key = buildLoginThrottleKey($clientIp, $userId);
    if (!isset($buckets[$key]) || !is_array($buckets[$key])) {
        $buckets[$key] = [];
    }
    $buckets[$key][] = time();
    saveLoginAttemptBuckets($buckets);
}

/**
 * Clears recorded failed login attempts for a client IP + User ID upon
 * successful authentication.
 *
 * @param string $clientIp Client IP address.
 * @param string $userId   Authenticated User ID.
 * @return void
 */
function clearFailedLoginAttempts($clientIp, $userId) {
    $buckets = loadLoginAttemptBuckets();
    $key = buildLoginThrottleKey($clientIp, $userId);
    if (isset($buckets[$key])) {
        unset($buckets[$key]);
        saveLoginAttemptBuckets($buckets);
    }
}

/**
 * Formats a concise, standardized audit attribution tag identifying the
 * authenticated user responsible for a transaction or document change.
 *
 * @param array|null $authUser Safe user profile from `requireAuth()` / `requireRole()`.
 * @return string Standardized actor label or empty string if unavailable.
 */
function formatAuditActorLabel($authUser) {
    if (!is_array($authUser) || empty($authUser['user_id'])) {
        return '';
    }

    $fullName = trim((string)($authUser['full_name'] ?? ''));
    $userId   = trim((string)$authUser['user_id']);
    $role     = trim((string)($authUser['role'] ?? ''));

    if ($fullName !== '') {
        return sprintf('[Actor: %s | ID: %s | Role: %s]', $fullName, $userId, $role);
    }

    return sprintf('[Actor ID: %s | Role: %s]', $userId, $role);
}

/**
 * Appends the authenticated user's audit attribution tag to a transaction_history
 * remarks string without duplicating it if already present.
 * Preserves existing historical entries and requires no destructive schema changes.
 *
 * @param string|null $remarks  Original transaction remarks narrative.
 * @param array|null  $authUser Authenticated safe user array.
 * @return string Remarks with actor attribution appended when available.
 */
function appendAuditActorToRemarks($remarks, $authUser) {
    $base = trim((string)($remarks ?? ''));
    $tag  = formatAuditActorLabel($authUser);

    if ($tag === '') {
        return $base;
    }

    if ($base !== '' && strpos($base, '[Actor:') !== false) {
        return $base;
    }

    return $base !== '' ? ($base . ' ' . $tag) : $tag;
}

