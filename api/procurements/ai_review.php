<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/ai_review.php
 * =============================================================================
 *
 * PURPOSE:
 * Server-side AI-Assisted Procurement Review endpoint supporting two explicit,
 * user-selected operating modes:
 *
 * 1. ONLINE AI MODE (`mode = "online"`, default):
 *    - Retains the existing Google Gemini REST API integration (`gemini-3.5-flash-lite`
 *      or configured `GEMINI_MODEL`) over PHP cURL.
 *    - Retrieves actual procurement, bids, history, and BURS/DV records from MySQL.
 *    - Runs deterministic Automated Validation (`runProcurementValidation()`).
 *    - Builds a minimal, PII-stripped dataset and calls Google Gemini.
 *    - Optionally saves a successful, server-verified Gemini response for a
 *      fictional demonstration record into `api/data/offline_demo_ai_reviews.json`
 *      when `save_to_offline_demo` is explicitly enabled.
 *
 * 2. OFFLINE DEMO MODE (`mode = "offline_demo"`):
 *    - Designed for capstone defense when internet access is unavailable.
 *    - NEVER contacts the Google Gemini API and does NOT require `GEMINI_API_KEY`.
 *    - Still reads actual records from local MySQL and runs live deterministic
 *      Automated Validation (`runProcurementValidation()`).
 *    - Looks up a saved review strictly matching the procurement's `reference_no`
 *      in `api/data/offline_demo_ai_reviews.json`.
 *    - NEVER applies a saved sample review to an unrelated procurement record.
 *    - Compares the live SHA-256 record fingerprint against the saved review to
 *      flag outdated reviews (`is_outdated = true`) whenever the record changed.
 *    - When no matching saved review exists, returns ONLY the actual rule-based
 *      Automated Validation results (`response_origin = "rule_based_validation_only"`).
 *
 * ENDPOINT:
 * POST /api/procurements/ai_review.php
 * JSON Body:
 * {
 *   "procurement_id": 1,
 *   "document_context": "general|burs|dv|combined_burs_dv",
 *   "mode": "online|offline_demo",
 *   "save_to_offline_demo": false
 * }
 *
 * IMPORTANT GOVERNANCE NOTICE:
 * - Strictly read-only on all MySQL tables (`SELECT` only). Never modifies
 *   official procurement records, approves awards, or determines tax liability.
 * - Clearly distinguishes live Gemini responses, saved Gemini demo reviews,
 *   simulated sample demo reviews, and rule-based automated validation.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/procurement_validation.php';
require_once __DIR__ . '/../helpers/gemini_client.php';
require_once __DIR__ . '/../helpers/offline_demo_reviews.php';

// Enforce POST so AI analysis is never triggered accidentally by GET prefetches or crawlers
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST to initiate AI-assisted procurement review.', null, 405);
}

// Enforce CHR Personnel role and CSRF token for Online AI and Offline Demo reviews
requireRole(CHR_ROLE_PERSONNEL);
requireCsrfToken();

/**
 * Normalizes the requested operating mode to strictly 'online' or 'offline_demo'.
 *
 * @param mixed $rawMode Incoming mode string from JSON request body.
 * @return string Either 'online' or 'offline_demo'.
 */
function normalizeAiReviewMode($rawMode) {
    $value = strtolower(trim((string)$rawMode));
    if ($value === 'offline_demo' || $value === 'offline') {
        return 'offline_demo';
    }
    return 'online';
}

/**
 * Checks whether a table exists in the current MySQL schema using a prepared statement.
 *
 * @param mysqli $conn      Active MySQLi connection.
 * @param string $tableName Table name to inspect.
 * @return bool True if table exists.
 */
function aiReviewTableExists($conn, $tableName) {
    $stmt = $conn->prepare('
        SELECT COUNT(*) AS table_count
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = ?
    ');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $tableName);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row && ((int)$row['table_count'] > 0);
}

/**
 * Fetches the master procurement record directly from MySQL (`procurements`).
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array|null Master procurement row or null.
 */
function aiReviewLoadProcurement($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT
            id, reference_no, title, description, procurement_type,
            abc, budget_source, deadline, status, awarded_amount, savings,
            created_at, updated_at
        FROM procurements
        WHERE id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

/**
 * Fetches submitted bids for deterministic validation, fingerprinting, and anonymized summary.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array Bid rows.
 */
function aiReviewLoadBids($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT id, procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at
        FROM bids
        WHERE procurement_id = ?
        ORDER BY id ASC
    ');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();

    return $rows;
}

/**
 * Fetches transaction history entries for deterministic validation and redacted audit summary.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array History rows.
 */
function aiReviewLoadHistory($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT id, procurement_id, action, old_value, new_value, remarks, created_at
        FROM transaction_history
        WHERE procurement_id = ?
        ORDER BY created_at ASC, id ASC
    ');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();

    return $rows;
}

/**
 * Fetches the saved BURS/DV draft record from `procurement_document_details`
 * strictly for deterministic validation, fingerprinting, and PII-stripped summary.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array|null Document details row or null.
 */
function aiReviewLoadDocumentDetails($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT *
        FROM procurement_document_details
        WHERE procurement_id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

/**
 * Handles an Offline Demo Mode request completely locally without contacting
 * the Google Gemini API or requiring an internet connection.
 *
 * Flow:
 * 1. Uses the live MySQL record and live deterministic `runProcurementValidation()`.
 * 2. Searches `api/data/offline_demo_ai_reviews.json` strictly by `reference_no`.
 * 3. If a matching saved review exists, validates its JSON structure and checks
 *    its SHA-256 fingerprint against the live MySQL record to detect edits.
 * 4. If no matching saved review exists, returns ONLY the actual live
 *    rule-based automated validation results (`rule_based_validation_only`).
 *
 * @param array      $procurement      Live master row from `procurements`.
 * @param array      $bids             Live rows from `bids`.
 * @param array|null $docDetails       Live row from `procurement_document_details` or null.
 * @param array      $validationReport Live output from `runProcurementValidation()`.
 * @param string     $documentContext  Requested review scope.
 * @param string     $liveFingerprint  SHA-256 fingerprint of current MySQL state.
 * @return void Sends JSON response and exits.
 */
function handleOfflineDemoReviewRequest(
    $procurement,
    $bids,
    $docDetails,
    $validationReport,
    $documentContext,
    $liveFingerprint
) {
    $referenceNo = (string)($procurement['reference_no'] ?? '');
    $matchedEntry = findOfflineDemoReviewForProcurement($referenceNo, $documentContext);

    $detSummary = [
        'validation_status'    => $validationReport['validation_status'],
        'definite_error_count' => $validationReport['summary']['definite_error_count'],
        'human_review_count'   => $validationReport['summary']['human_review_count'],
    ];

    // Case A: No saved demonstration review matches this procurement record.
    // STRICT HONESTY RULE: Never apply another record's review; display actual
    // live rule-based Automated Validation findings only.
    if (!$matchedEntry || !isset($matchedEntry['review']) || !is_array($matchedEntry['review'])) {
        sendSuccess('Offline Demo Mode: No saved AI review exists for this record. Displaying live rule-based Automated Validation results only.', [
            'mode'                             => 'offline_demo',
            'response_origin'                  => 'rule_based_validation_only',
            'has_saved_review'                 => false,
            'is_ai_generated'                  => false,
            'is_demo_data'                     => false,
            'is_outdated'                      => false,
            'outdated_reason'                  => '',
            'advisory_only'                    => true,
            'disclaimer'                       => 'Offline Mode — Rule-Based Automated Validation Only: No saved demonstration AI review exists for procurement "' . $referenceNo . '". To maintain accuracy, saved sample reviews from other demonstration records are never applied here. The findings shown below come strictly from live, offline PHP/MySQL deterministic validation rules.',
            'procurement_id'                   => (int)$procurement['id'],
            'reference_no'                     => $referenceNo,
            'document_context'                 => $documentContext,
            'model_used'                       => 'None (Offline Rule-Based Validation Only)',
            'analyzed_at'                      => date('Y-m-d H:i:s'),
            'captured_at'                      => '',
            'scenario_label'                   => '',
            'sanitization_summary'             => [
                'payload_bytes'       => 0,
                'excluded_categories' => [],
            ],
            'deterministic_validation_summary' => $detSummary,
            'deterministic_validation'         => [
                'validation_status' => $validationReport['validation_status'],
                'summary'           => $validationReport['summary'],
                'findings'          => $validationReport['findings'],
                'records_checked'   => $validationReport['records_checked'],
            ],
            'summary'                          => '',
            'findings'                         => [],
            'document_readiness'               => [
                'missing_fields' => [],
                'review_notes'   => [],
            ],
        ]);
    }

    // Case B: Matching saved demonstration review exists for this exact reference_no.
    $validated = validateAndNormalizeAiReviewResponse($matchedEntry['review']);
    if (!$validated['valid']) {
        sendError(
            'The local offline demonstration review entry for this record is malformed. Please verify api/data/offline_demo_ai_reviews.json or re-capture the review while online.',
            ['error_code' => 'OFFLINE_DEMO_SCHEMA_INVALID'],
            500
        );
    }

    $freshness = evaluateOfflineDemoReviewFreshness($matchedEntry, $liveFingerprint);
    $rawOrigin = (string)($matchedEntry['response_origin'] ?? 'simulated_sample_review');
    $responseOrigin = ($rawOrigin === 'saved_gemini_review')
        ? 'saved_gemini_review'
        : 'simulated_sample_review';

    $disclaimer = ($responseOrigin === 'saved_gemini_review')
        ? 'Offline Demo Mode — Saved Google Gemini AI Review (Demonstration Data): This review was previously generated by Google Gemini for this fictional demonstration record while online and loaded locally without calling the Gemini API. Live rule-based Automated Validation still runs directly on MySQL. Human verification is always required.'
        : 'Offline Demo Mode — Simulated Sample AI Review (Demonstration Data): This review was manually prepared in the Gemini JSON format for offline capstone demonstration without contacting the Google Gemini API. You may replace it with an actual captured Gemini response while online. Live rule-based Automated Validation still runs directly on MySQL.';

    $aiData = $validated['data'];
    $savedSanitization = is_array($matchedEntry['sanitization_summary'] ?? null)
        ? $matchedEntry['sanitization_summary']
        : ['payload_bytes' => 0, 'excluded_categories' => []];

    sendSuccess('Offline Demo Mode review loaded locally without external network calls.', [
        'mode'                             => 'offline_demo',
        'response_origin'                  => $responseOrigin,
        'has_saved_review'                 => true,
        'is_ai_generated'                  => ($responseOrigin === 'saved_gemini_review'),
        'is_demo_data'                     => true,
        'is_outdated'                      => $freshness['is_outdated'],
        'outdated_reason'                  => $freshness['reason'],
        'advisory_only'                    => true,
        'disclaimer'                       => $disclaimer,
        'procurement_id'                   => (int)$procurement['id'],
        'reference_no'                     => $referenceNo,
        'document_context'                 => $documentContext,
        'saved_document_context'           => (string)($matchedEntry['document_context'] ?? 'combined_burs_dv'),
        'scenario_label'                   => (string)($matchedEntry['scenario_label'] ?? ''),
        'model_used'                       => (string)($matchedEntry['model_used'] ?? 'Offline Demo Sample'),
        'analyzed_at'                      => date('Y-m-d H:i:s'),
        'captured_at'                      => (string)($matchedEntry['captured_at'] ?? ''),
        'sanitization_summary'             => [
            'payload_bytes'       => (int)($savedSanitization['payload_bytes'] ?? 0),
            'excluded_categories' => is_array($savedSanitization['excluded_categories'] ?? null)
                ? array_values($savedSanitization['excluded_categories'])
                : [],
        ],
        'deterministic_validation_summary' => $detSummary,
        'deterministic_validation'         => [
            'validation_status' => $validationReport['validation_status'],
            'summary'           => $validationReport['summary'],
            'findings'          => $validationReport['findings'],
            'records_checked'   => $validationReport['records_checked'],
        ],
        // Same core structured JSON fields as live Gemini API responses
        'summary'                          => $aiData['summary'],
        'findings'                         => $aiData['findings'],
        'document_readiness'               => $aiData['document_readiness'],
    ]);
}

// -----------------------------------------------------------------------------
// 1. Parse and validate JSON input
// -----------------------------------------------------------------------------
$input = getJsonInput();
$rawId = $input['procurement_id'] ?? ($input['id'] ?? null);
$procurementId = filter_var($rawId, FILTER_VALIDATE_INT);
if (!$procurementId || $procurementId <= 0) {
    sendError('A valid positive procurement_id is required to run AI-assisted review.', null, 422);
}

$documentContext = normalizeValidationContext($input['document_context'] ?? 'general');
$mode = normalizeAiReviewMode($input['mode'] ?? 'online');
$saveToOfflineDemo = !empty($input['save_to_offline_demo']);

// -----------------------------------------------------------------------------
// 2. Retrieve live records directly from MySQL (strictly read-only in BOTH modes)
// -----------------------------------------------------------------------------
$conn = getDbConnection();
$procurement = aiReviewLoadProcurement($conn, $procurementId);
if (!$procurement) {
    sendError('Procurement record not found.', null, 404);
}

$bids = aiReviewLoadBids($conn, $procurementId);
$history = aiReviewLoadHistory($conn, $procurementId);
$docTableAvailable = aiReviewTableExists($conn, 'procurement_document_details');
$docDetails = $docTableAvailable ? aiReviewLoadDocumentDetails($conn, $procurementId) : null;

// -----------------------------------------------------------------------------
// 3. Always run live deterministic Automated Validation first (works 100% offline)
// -----------------------------------------------------------------------------
$validationReport = runProcurementValidation(
    $procurement,
    $bids,
    $history,
    $docDetails,
    $docTableAvailable,
    $documentContext
);

// Compute SHA-256 fingerprint of the live record for outdated-review detection
$liveFingerprint = computeProcurementReviewFingerprint($procurement, $bids, $docDetails);

// -----------------------------------------------------------------------------
// 4. Branch immediately if Offline Demo Mode is enabled (ZERO Gemini API calls)
// -----------------------------------------------------------------------------
if ($mode === 'offline_demo') {
    handleOfflineDemoReviewRequest(
        $procurement,
        $bids,
        $docDetails,
        $validationReport,
        $documentContext,
        $liveFingerprint
    );
}

// =============================================================================
// ONLINE AI MODE (Existing Working Google Gemini API Integration Preserved)
// =============================================================================

// 5. Verify server-side Gemini configuration (never silently substitute dummy data)
$geminiConfig = getGeminiConfig();
if (!$geminiConfig['has_api_key']) {
    sendError(
        'Gemini AI Assistance is not configured on the PHP server. Set the GEMINI_API_KEY environment variable on the server and restart PHP, or switch to Offline Demo Mode for local demonstration.',
        [
            'error_code'             => 'GEMINI_API_KEY_MISSING',
            'offline_demo_available' => true,
        ],
        503
    );
}
if (!$geminiConfig['model_valid']) {
    sendError(
        $geminiConfig['model_error'] ?: 'Configured GEMINI_MODEL is invalid.',
        [
            'error_code'             => 'GEMINI_MODEL_INVALID',
            'offline_demo_available' => true,
        ],
        500
    );
}

// 6. Enforce rate limiting / cooldown before calling external Gemini API
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$rateCheck = checkAiReviewRateLimit($clientIp, $procurementId, $geminiConfig);
if (!$rateCheck['allowed']) {
    header('Retry-After: ' . (int)$rateCheck['retry_after_seconds']);
    sendError(
        $rateCheck['message'],
        [
            'error_code'             => 'AI_RATE_LIMITED',
            'retry_after_seconds'    => (int)$rateCheck['retry_after_seconds'],
            'offline_demo_available' => true,
        ],
        429
    );
}

// 7. Prepare minimal, PII-excluded dataset for Gemini
$sanitizedBundle = buildSanitizedAiProcurementDataset(
    $procurement,
    $bids,
    $history,
    $docDetails,
    $validationReport
);

// 8. Build structured-JSON prompt payload and call Gemini API via PHP cURL
$requestPayload = buildGeminiReviewRequestPayload($sanitizedBundle['dataset'], $documentContext);
$apiResult = callGeminiStructuredApi($geminiConfig, $requestPayload);

if (!$apiResult['ok']) {
    sendError(
        $apiResult['error_message'] ?: 'Unable to complete AI-assisted review.',
        [
            'error_code'             => $apiResult['error_code'] ?: 'GEMINI_REQUEST_FAILED',
            'offline_demo_available' => true,
        ],
        (int)($apiResult['http_status'] ?: 502)
    );
}

// 9. Strictly validate returned JSON structure before forwarding to React
$validated = validateAndNormalizeAiReviewResponse($apiResult['parsed_json']);
if (!$validated['valid']) {
    sendError(
        'Gemini returned a response that did not match the required structured JSON format. Please retry or switch to Offline Demo Mode.',
        [
            'error_code'             => 'GEMINI_SCHEMA_MISMATCH',
            'offline_demo_available' => true,
        ],
        502
    );
}

// 10. Optionally save this verified live Gemini response for Offline Demo Mode
$aiData = $validated['data'];
$savedSnapshotResult = [
    'saved'   => false,
    'message' => '',
];
if ($saveToOfflineDemo) {
    $savedSnapshotResult = saveLiveGeminiReviewToOfflineDemoStore(
        $procurement,
        $documentContext,
        $liveFingerprint,
        $geminiConfig['model'],
        $aiData,
        $sanitizedBundle
    );
}

// 11. Return live advisory AI findings (never saved to official MySQL tables)
sendSuccess('AI-assisted procurement review completed.', [
    'mode'                             => 'online',
    'response_origin'                  => 'live_gemini',
    'has_saved_review'                 => true,
    'is_ai_generated'                  => true,
    'is_demo_data'                     => false,
    'is_outdated'                      => false,
    'outdated_reason'                  => '',
    'saved_to_offline_demo'            => (bool)$savedSnapshotResult['saved'],
    'saved_to_offline_demo_message'    => (string)$savedSnapshotResult['message'],
    'advisory_only'                    => true,
    'disclaimer'                       => 'Live Google Gemini AI Advisory Review: These insights were freshly generated by Google Gemini (' . $geminiConfig['model'] . ') from a sanitized, non-confidential summary of this procurement record. All findings require human verification by authorized CHR-CAR personnel. No database values were modified, and this review does not constitute approval, tax determination, or payment authorization.',
    'procurement_id'                   => (int)$procurement['id'],
    'reference_no'                     => (string)($procurement['reference_no'] ?? ''),
    'document_context'                 => $documentContext,
    'model_used'                       => $geminiConfig['model'],
    'analyzed_at'                      => date('Y-m-d H:i:s'),
    'captured_at'                      => '',
    'scenario_label'                   => '',
    'sanitization_summary'             => [
        'payload_bytes'       => (int)$sanitizedBundle['payload_bytes'],
        'excluded_categories' => $sanitizedBundle['excluded_categories'],
    ],
    'deterministic_validation_summary' => [
        'validation_status'    => $validationReport['validation_status'],
        'definite_error_count' => $validationReport['summary']['definite_error_count'],
        'human_review_count'   => $validationReport['summary']['human_review_count'],
    ],
    // Core required structured JSON output fields
    'summary'                          => $aiData['summary'],
    'findings'                         => $aiData['findings'],
    'document_readiness'               => $aiData['document_readiness'],
]);
