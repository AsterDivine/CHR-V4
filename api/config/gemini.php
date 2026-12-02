<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/config/gemini.php
 * =============================================================================
 *
 * Plain PHP server-side helper for calling the Google Gemini REST API.
 * - Reads GEMINI_API_KEY from server environment variables or local `.env`.
 * - Never exposes API keys to the React browser frontend.
 * - Uses native PHP cURL (no Composer or external frameworks required).
 * - Strictly scoped to read-only advisory review of procurement and financial records.
 */

/**
 * Loads key=value pairs from the project root `.env` file if present,
 * without overwriting environment variables already set by the OS/shell.
 *
 * Used by: getGeminiApiKey() and getGeminiModelName().
 * Database table affected: None.
 *
 * @return array Associative array of environment values from `.env`.
 */
function loadLocalEnvVariables() {
    static $cachedEnv = null;
    if ($cachedEnv !== null) {
        return $cachedEnv;
    }

    $cachedEnv = [];
    $envPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
    if (!is_readable($envPath)) {
        return $cachedEnv;
    }

    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return $cachedEnv;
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
        // Strip optional surrounding quotes
        if (
            (strlen($val) >= 2) &&
            (($val[0] === '"' && substr($val, -1) === '"') || ($val[0] === "'" && substr($val, -1) === "'"))
        ) {
            $val = substr($val, 1, -1);
        }
        $cachedEnv[$key] = $val;
    }

    return $cachedEnv;
}

/**
 * Retrieves an environment variable from PHP's runtime environment or local `.env`.
 *
 * @param string $key     Environment variable name.
 * @param string $default Fallback value if not defined.
 * @return string
 */
function getServerEnvValue($key, $default = '') {
    $runtimeVal = getenv($key);
    if ($runtimeVal !== false && trim((string)$runtimeVal) !== '') {
        return trim((string)$runtimeVal);
    }
    if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
        return trim((string)$_ENV[$key]);
    }
    $localEnv = loadLocalEnvVariables();
    if (isset($localEnv[$key]) && trim((string)$localEnv[$key]) !== '') {
        return trim((string)$localEnv[$key]);
    }
    return $default;
}

/**
 * Returns the server-side Gemini API key.
 *
 * @return string
 */
function getGeminiApiKey() {
    return getServerEnvValue('GEMINI_API_KEY', '');
}

/**
 * Returns the configured Gemini model name (defaults to `gemini-4-hydrogen`).
 *
 * @return string
 */
function getGeminiModelName() {
    return getServerEnvValue('GEMINI_MODEL', 'gemini-4-hydrogen');
}

/**
 * Sends a structured JSON generation request to the Google Gemini REST API
 * using PHP cURL and returns the decoded response array.
 *
 * Used by: api/ai/review_procurement.php
 * External service: https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent
 * Database table affected: None (pure external API call).
 *
 * @param string $systemInstruction Advisory-only system prompt for Gemini.
 * @param string $userPrompt        Serialized procurement/financial dataset for review.
 * @param array  $responseSchema    JSON Schema defining the structured advisory output.
 * @return array{ok: bool, model: string, data: array|null, error: string|null, http_status: int}
 */
function callGeminiStructuredReview($systemInstruction, $userPrompt, $responseSchema) {
    $apiKey = getGeminiApiKey();
    $model  = getGeminiModelName();

    if ($apiKey === '') {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'GEMINI_API_KEY is not configured on the PHP server. Add GEMINI_API_KEY to your server environment or local .env file and restart php -S localhost:8000.',
            'http_status' => 503,
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'The PHP cURL extension (php_curl) is not enabled in php.ini. Enable extension=curl to call the Gemini API.',
            'http_status' => 500,
        ];
    }

    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
        rawurlencode($model),
        rawurlencode($apiKey)
    );

    $requestBody = [
        'systemInstruction' => [
            'parts' => [
                ['text' => $systemInstruction],
            ],
        ],
        'contents' => [
            [
                'role'  => 'user',
                'parts' => [
                    ['text' => $userPrompt],
                ],
            ],
        ],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'responseSchema'   => $responseSchema,
        ],
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'User-Agent: aistudio-build',
        ],
        CURLOPT_POSTFIELDS     => json_encode($requestBody, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 15,
    ]);

    $rawResponse = curl_exec($ch);
    $curlErr     = curl_error($ch);
    $httpStatus  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $curlErr !== '') {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'Unable to reach Gemini API from PHP server: ' . $curlErr,
            'http_status' => 502,
        ];
    }

    $decoded = json_decode($rawResponse, true);
    if (!is_array($decoded)) {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'Gemini API returned an invalid JSON response (HTTP ' . $httpStatus . ').',
            'http_status' => 502,
        ];
    }

    if ($httpStatus < 200 || $httpStatus >= 300) {
        $apiMessage = $decoded['error']['message'] ?? ('Gemini API error (HTTP ' . $httpStatus . ').');
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => $apiMessage,
            'http_status' => $httpStatus,
        ];
    }

    $textOutput = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if (trim((string)$textOutput) === '') {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'Gemini API returned an empty advisory review response.',
            'http_status' => 502,
        ];
    }

    $parsedReview = json_decode($textOutput, true);
    if (!is_array($parsedReview)) {
        return [
            'ok'          => false,
            'model'       => $model,
            'data'        => null,
            'error'       => 'Could not parse structured JSON returned by Gemini API.',
            'http_status' => 502,
        ];
    }

    return [
        'ok'          => true,
        'model'       => $model,
        'data'        => $parsedReview,
        'error'       => null,
        'http_status' => 200,
    ];
}
