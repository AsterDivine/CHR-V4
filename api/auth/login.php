<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/auth/login.php
 * =============================================================================
 *
 * PURPOSE:
 * Authenticates a CHR Personnel or Bidder user using their User ID and password
 * against the local MySQL `users` table and establishes a native PHP session.
 *
 * ENDPOINT:
 * POST /api/auth/login.php
 * JSON Body: { "user_id": "chr.demo1", "password": "..." }
 *
 * FLOW:
 * 1. Accepts POST requests only and validates User ID & password input.
 * 2. Checks brute-force rate limiting for repeated failed attempts.
 * 3. Fetches the account from MySQL `users` using a prepared statement.
 * 4. Verifies the password via `password_verify()` against `password_hash`.
 * 5. Rejects invalid credentials and inactive accounts (`is_active != 1`).
 * 6. Regenerates the PHP session ID (`session_regenerate_id(true)`) and stores
 *    the user's internal ID and MySQL-assigned role in `$_SESSION`.
 * 7. Returns ONLY safe user fields (never `password_hash`) plus `csrf_token`.
 *
 * Used by: React Login page (`src/pages/Login.jsx`) via `src/services/api.js`.
 * Database tables affected: Read-only SELECT on `users`.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST to sign in.', null, 405);
}

startAuthSession();

$input = getJsonInput();
$userId = trim((string)($input['user_id'] ?? ''));
$password = (string)($input['password'] ?? '');

if ($userId === '' || $password === '') {
    sendError('Both User ID and password are required.', ['error_code' => 'MISSING_CREDENTIALS'], 422);
}

if (strlen($userId) > 60 || strlen($password) > 255) {
    sendError('Invalid User ID or password.', ['error_code' => 'INVALID_CREDENTIALS'], 401);
}

$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

// Enforce basic lockout protection against repeated failed login attempts
$throttle = checkLoginRateLimit($clientIp, $userId);
if ($throttle['blocked']) {
    header('Retry-After: ' . (int)$throttle['retry_after_seconds']);
    $minutes = max(1, (int)ceil($throttle['retry_after_seconds'] / 60));
    sendError(
        sprintf('Too many failed sign-in attempts. Please wait %d minute(s) before trying again.', $minutes),
        [
            'error_code'          => 'LOGIN_RATE_LIMITED',
            'retry_after_seconds' => (int)$throttle['retry_after_seconds'],
        ],
        429
    );
}

$conn = getDbConnection();

// Fetch user account strictly via MySQLi prepared statement
$stmt = $conn->prepare('
    SELECT id, user_id, password_hash, full_name, company_name, role, is_active, created_at
    FROM users
    WHERE user_id = ?
    LIMIT 1
');
if (!$stmt) {
    sendError(
        'Authentication service unavailable. Please verify that migration 004_create_users_and_bid_owner.sql has been applied.',
        ['error_code' => 'AUTH_DB_ERROR'],
        500
    );
}

$stmt->bind_param('s', $userId);
$stmt->execute();
$result = $stmt->get_result();
$account = $result ? $result->fetch_assoc() : null;
$stmt->close();

// Verify password using constant-time password_verify()
if (!$account || !password_verify($password, (string)$account['password_hash'])) {
    recordFailedLoginAttempt($clientIp, $userId);
    sendError('Invalid User ID or password.', ['error_code' => 'INVALID_CREDENTIALS'], 401);
}

// Reject inactive accounts even if password matched
if ((int)$account['is_active'] !== 1) {
    recordFailedLoginAttempt($clientIp, $userId);
    sendError(
        'This account is currently inactive. Please contact CHR-CAR Procurement Unit.',
        ['error_code' => 'ACCOUNT_INACTIVE'],
        403
    );
}

// Validate assigned role is strictly one of the two allowed roles
$assignedRole = (string)($account['role'] ?? '');
if ($assignedRole !== CHR_ROLE_PERSONNEL && $assignedRole !== CHR_ROLE_BIDDER) {
    sendError('Account role configuration is invalid.', ['error_code' => 'INVALID_ROLE'], 403);
}

// Clear failed attempt counter, regenerate session ID, and store ID + role in session
clearFailedLoginAttempts($clientIp, $userId);
$safeUser = formatSafeUser($account);
$csrfToken = establishAuthenticatedSession($safeUser);

sendSuccess('Sign-in successful.', [
    'user'       => $safeUser,
    'csrf_token' => $csrfToken,
]);
