<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/config/gemini.php
 * =============================================================================
 *
 * PURPOSE:
 * Server-side configuration loader for the Google Gemini API integration.
 * Reads `GEMINI_API_KEY` and `GEMINI_MODEL` exclusively on the PHP server
 * from environment variables (with an optional local `.env` fallback strictly
 * confined to the project root for local `php -S localhost:8000` development).
 *
 * SECURITY BOUNDARIES:
 * - Never exposes `GEMINI_API_KEY` to React, Vite, HTML, JavaScript, or API responses.
 * - Validates `GEMINI_MODEL` against a strict allowlist pattern and rejects
 *   deprecated models so malformed values cannot alter the HTTPS endpoint path.
 * - Enforces HTTPS endpoint confinement to `generativelanguage.googleapis.com`.
 *
 * Used by: api/helpers/gemini_client.php and api/procurements/ai_review.php
 * Database tables affected: None (configuration only).
 */

/**
 * Loads key=value pairs from the project root `.env` file into PHP environment
 * ONLY when those variables are not already set in the host OS environment.
 * Uses strict `realpath()` confinement inside the project root directory.
 *
 * @return void
 */
function loadLocalProjectEnvIfPresent() {
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $projectRoot = realpath(__DIR__ . '/../../');
    if ($projectRoot === false) {
        return;
    }

    $envPath = $projectRoot . DIRECTORY_SEPARATOR . '.env';
    if (!is_file($envPath) || !is_readable($envPath)) {
        return;
    }

    $realEnvPath = realpath($envPath);
    if ($realEnvPath === false || strpos($realEnvPath, $projectRoot . DIRECTORY_SEPARATOR) !== 0) {
        return;
    }

    $lines = @file($realEnvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '#') === 0) {
            continue;
        }
        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key = trim(substr($trimmed, 0, $eqPos));
        $val = trim(substr($trimmed, $eqPos + 1));

        // Only allow simple uppercase environment variable keys
        if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
            continue;
        }

        // Strip matching surrounding single or double quotes if present
        if (
            strlen($val) >= 2 &&
            (($val[0] === '"' && substr($val, -1) === '"') ||
             ($val[0] === "'" && substr($val, -1) === "'"))
        ) {
            $val = substr($val, 1, -1);
        }

        // Never overwrite an environment variable already provided by the OS/shell
        $existing = getenv($key);
        if ($existing === false || trim((string)$existing) === '') {
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
            @putenv($key . '=' . $val);
        }
    }
}

/**
 * Safely reads a single server-side environment variable.
 *
 * @param string $name    Environment variable name.
 * @param string $default Default value if unset or blank.
 * @return string Trimmed value.
 */
function readServerEnvVar($name, $default = '') {
    loadLocalProjectEnvIfPresent();

    $value = getenv($name);
    if ($value === false || trim((string)$value) === '') {
        if (isset($_ENV[$name]) && trim((string)$_ENV[$name]) !== '') {
            $value = $_ENV[$name];
        } elseif (isset($_SERVER[$name]) && trim((string)$_SERVER[$name]) !== '') {
            $value = $_SERVER[$name];
        } else {
            return $default;
        }
    }

    return trim((string)$value);
}

/**
 * Returns the list of deprecated Gemini models that must never be used.
 *
 * @return array<int, string>
 */
function getDeprecatedGeminiModels() {
    return [
        'gemini-1.5-flash',
        'gemini-1.5-pro',
        'gemini-pro',
        'gemini-2.0-flash',
        'gemini-2.0-pro',
        'gemini-2.0-flash-thinking',
    ];
}

/**
 * Validates a configured Gemini model slug so it contains only safe URL
 * characters and is not a deprecated/unsupported model.
 *
 * @param string $model Raw model name from GEMINI_MODEL.
 * @return array{valid: bool, model: string, error: string|null}
 */
function validateGeminiModelName($model) {
    $clean = trim((string)$model);
    if ($clean === '') {
        $clean = 'gemini-4-hydrogen';
    }

    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{1,63}$/', $clean)) {
        return [
            'valid' => false,
            'model' => '',
            'error' => 'Configured GEMINI_MODEL contains invalid characters.',
        ];
    }

    if (in_array(strtolower($clean), getDeprecatedGeminiModels(), true)) {
        return [
            'valid' => false,
            'model' => $clean,
            'error' => 'Configured GEMINI_MODEL ("' . $clean . '") is deprecated. Set GEMINI_MODEL to a supported model such as gemini-4-hydrogen or gemini-2.5-flash.',
        ];
    }

    return [
        'valid' => true,
        'model' => $clean,
        'error' => null,
    ];
}

/**
 * Returns the consolidated server-side Gemini API configuration.
 * API key is kept strictly in memory on the PHP server and must never be
 * echoed or serialized into HTTP responses.
 *
 * @return array{
 *   api_key: string,
 *   has_api_key: bool,
 *   model: string,
 *   model_valid: bool,
 *   model_error: string|null,
 *   endpoint_url: string,
 *   connect_timeout_seconds: int,
 *   request_timeout_seconds: int,
 *   max_payload_bytes: int,
 *   cooldown_seconds: int,
 *   max_requests_per_hour: int
 * }
 */
function getGeminiConfig() {
    $apiKey = readServerEnvVar('GEMINI_API_KEY', '');
    $rawModel = readServerEnvVar('GEMINI_MODEL', 'gemini-3.5-flash-lite');
    $modelCheck = validateGeminiModelName($rawModel);

    $model = $modelCheck['model'];
    $endpointUrl = $modelCheck['valid']
        ? 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent'
        : '';

    return [
        'api_key'                 => $apiKey,
        'has_api_key'             => ($apiKey !== ''),
        'model'                   => $model,
        'model_valid'             => $modelCheck['valid'],
        'model_error'             => $modelCheck['error'],
        'endpoint_url'            => $endpointUrl,
        'connect_timeout_seconds' => 10,
        'request_timeout_seconds' => 30,
        'max_payload_bytes'       => 48000,
        'cooldown_seconds'        => 15,
        'max_requests_per_hour'   => 20,
    ];
}
