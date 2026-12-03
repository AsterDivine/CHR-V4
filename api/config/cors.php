<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/config/cors.php
 * =============================================================================
 *
 * PURPOSE:
 * Configures strict, credentialed Cross-Origin Resource Sharing (CORS) headers
 * for native PHP session cookies between the local Vite React frontend and the
 * plain PHP backend (`php -S localhost:8000`).
 *
 * SECURITY RULES:
 * - NEVER uses wildcard `Access-Control-Allow-Origin: *`.
 * - NEVER blindly reflects arbitrary `$_SERVER['HTTP_ORIGIN']` values.
 * - Emits `Access-Control-Allow-Origin` and `Access-Control-Allow-Credentials: true`
 *   ONLY when the request's Origin matches the explicit local allowlist (or an
 *   explicitly configured `CHR_ALLOWED_ORIGINS` server environment variable).
 *
 * Used by: All PHP API endpoints under `/api/`.
 * Database tables affected: None.
 */

/**
 * Returns the explicit list of permitted frontend origins for credentialed CORS.
 *
 * @return array<int, string> Normalized allowed origins without trailing slashes.
 */
function getAllowedCorsOrigins() {
    $origins = [
        'http://localhost:3000',
        'http://127.0.0.1:3000',
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ];

    $extra = getenv('CHR_ALLOWED_ORIGINS');
    if (is_string($extra) && trim($extra) !== '') {
        foreach (explode(',', $extra) as $item) {
            $clean = rtrim(trim($item), '/');
            if ($clean !== '' && preg_match('#^https?://[A-Za-z0-9.\-:]+$#', $clean)) {
                $origins[] = $clean;
            }
        }
    }

    return array_values(array_unique($origins));
}

/**
 * Applies credentialed CORS headers for allowlisted frontend origins and
 * handles preflight `OPTIONS` requests cleanly.
 *
 * @return void
 */
function applyStrictCredentialedCors() {
    if (PHP_SAPI === 'cli') {
        return;
    }

    header('Vary: Origin');

    $requestOrigin = isset($_SERVER['HTTP_ORIGIN']) ? rtrim(trim((string)$_SERVER['HTTP_ORIGIN']), '/') : '';
    $allowedOrigins = getAllowedCorsOrigins();
    $isOriginAllowed = ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true));

    if ($isOriginAllowed) {
        header('Access-Control-Allow-Origin: ' . $requestOrigin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Requested-With');
        header('Access-Control-Expose-Headers: Content-Disposition, X-CHR-Export-Mode, X-CHR-Export-Status, X-CHR-Export-Note');
    }

    // Handle CORS preflight OPTIONS requests
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        if ($requestOrigin !== '' && !$isOriginAllowed) {
            http_response_code(403);
            exit;
        }
        http_response_code(204);
        exit;
    }
}

applyStrictCredentialedCors();
