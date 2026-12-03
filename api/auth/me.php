<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/auth/me.php
 * =============================================================================
 *
 * PURPOSE:
 * Returns the currently authenticated user's safe profile, MySQL-assigned role
 * (`chr_personnel` or `bidder`), and active session CSRF token, or returns
 * HTTP 401 when unauthenticated.
 *
 * ENDPOINT:
 * GET /api/auth/me.php
 *
 * Used by: React AuthContext on initial app load and session refresh.
 * Database tables affected: Read-only SELECT on `users` (prepared statement).
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('Method not allowed. Use GET.', null, 405);
}

$conn = getDbConnection();
$user = requireAuth($conn);

sendSuccess('Authenticated session verified.', [
    'user'       => $user,
    'csrf_token' => getCsrfToken(),
]);
