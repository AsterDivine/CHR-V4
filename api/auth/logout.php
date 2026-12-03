<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/auth/logout.php
 * =============================================================================
 *
 * PURPOSE:
 * Destroys the active native PHP authentication session and expires the
 * browser's session cookie.
 *
 * ENDPOINT:
 * POST /api/auth/logout.php
 * Headers: X-CSRF-Token: <session csrf token>
 *
 * Used by: React Navigation logout button (`src/components/Navigation.jsx`).
 * Database tables affected: None.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST to sign out.', null, 405);
}

startAuthSession();

// Protect logout against cross-site request forgery when a session is active
if (!empty($_SESSION['auth_internal_id'])) {
    requireCsrfToken();
}

destroyAuthenticatedSession();

sendSuccess('You have been signed out successfully.', [
    'authenticated' => false,
]);
