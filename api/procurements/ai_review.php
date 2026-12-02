<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/ai_review.php
 * =============================================================================
 *
 * PURPOSE:
 * Server-side AI-Assisted Procurement Review endpoint using the Google Gemini
 * REST API over PHP cURL.
 *
 * ENDPOINT:
 * POST /api/procurements/ai_review.php
 * JSON Body: { "procurement_id": 1, "document_context": "general|burs|dv|combined_burs_dv" }
 *
 * EXECUTION PIPELINE:
 * 1. Accepts and validates a positive integer procurement ID.
 * 2. Enforces lightweight server-side rate limiting (cost protection).
 * 3. Verifies server-side `GEMINI_API_KEY` and `GEMINI_MODEL` configuration.
 * 4. Reads live procurement, bids, audit trail, and BURS/DV draft from MySQL
 *    using MySQLi prepared statements (strictly read-only).
 * 5. Runs deterministic Automated Validation (`runProcurementValidation()`).
 * 6. Builds a minimal, PII-redacted dataset excluding personal names, TINs,
 *    employee numbers, addresses, bank details, signatures, and attachments.
 * 7. Sends the sanitized dataset to Google Gemini via PHP cURL requesting
 *    structured JSON output.
 * 8. Validates the returned JSON schema strictly.
 * 9. Returns advisory AI findings via `sendSuccess()` without saving any
 *    AI-generated values into official database records.
 *
 * IMPORTANT GOVERNANCE NOTICE:
 * - Local demonstration prototype using synthetic procurement records only.
 *   Do NOT process actual CHR confidential information through this endpoint.
 * - AI outputs are strictly advisory and require human verification.
 * - Automated Validation and Excel Export remain completely independent and
 *   continue working if Gemini is unavailable or unconfigured.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/procurement_validation.php';
require_once __DIR__ . '/../helpers/gemini_client.php';

// Enforce POST so AI analysis is never triggered accidentally by GET prefetches or crawlers
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST to initiate AI-assisted procurement review.', null, 405);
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
 * Fetches submitted bids for deterministic validation and anonymized summary.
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
 * strictly for deterministic validation and PII-stripped boolean/numeric summary.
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

// 1. Parse and validate JSON input
$input = getJsonInput();
$rawId = $input['procurement_id'] ?? ($input['id'] ?? null);
$procurementId = filter_var($rawId, FILTER_VALIDATE_INT);
if (!$procurementId || $procurementId <= 0) {
    sendError('A valid positive procurement_id is required to run AI-assisted review.', null, 422);
}

$documentContext = normalizeValidationContext($input['document_context'] ?? 'general');

// 2. Verify server-side Gemini configuration (never fabricate simulated AI responses)
$geminiConfig = getGeminiConfig();
if (!$geminiConfig['has_api_key']) {
    sendError(
        'Gemini AI Assistance is not configured on the PHP server. Set the GEMINI_API_KEY environment variable on the server and restart PHP. Automated Validation and Excel Export remain fully operational.',
        ['error_code' => 'GEMINI_API_KEY_MISSING'],
        503
    );
}
if (!$geminiConfig['model_valid']) {
    sendError(
        $geminiConfig['model_error'] ?: 'Configured GEMINI_MODEL is invalid.',
        ['error_code' => 'GEMINI_MODEL_INVALID'],
        500
    );
}

// 3. Enforce rate limiting / cooldown before calling external Gemini API
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$rateCheck = checkAiReviewRateLimit($clientIp, $procurementId, $geminiConfig);
if (!$rateCheck['allowed']) {
    header('Retry-After: ' . (int)$rateCheck['retry_after_seconds']);
    sendError(
        $rateCheck['message'],
        [
            'error_code'          => 'AI_RATE_LIMITED',
            'retry_after_seconds' => (int)$rateCheck['retry_after_seconds'],
        ],
        429
    );
}

// 4. Retrieve live records directly from MySQL (strictly read-only)
$conn = getDbConnection();
$procurement = aiReviewLoadProcurement($conn, $procurementId);
if (!$procurement) {
    sendError('Procurement record not found.', null, 404);
}

$bids = aiReviewLoadBids($conn, $procurementId);
$history = aiReviewLoadHistory($conn, $procurementId);
$docTableAvailable = aiReviewTableExists($conn, 'procurement_document_details');
$docDetails = $docTableAvailable ? aiReviewLoadDocumentDetails($conn, $procurementId) : null;

// 5. Run deterministic Automated Validation first so Gemini explains factual rule findings
$validationReport = runProcurementValidation(
    $procurement,
    $bids,
    $history,
    $docDetails,
    $docTableAvailable,
    $documentContext
);

// 6. Prepare minimal, PII-excluded dataset for Gemini
$sanitizedBundle = buildSanitizedAiProcurementDataset(
    $procurement,
    $bids,
    $history,
    $docDetails,
    $validationReport
);

// 7. Build structured-JSON prompt payload and call Gemini API via PHP cURL
$requestPayload = buildGeminiReviewRequestPayload($sanitizedBundle['dataset'], $documentContext);
$apiResult = callGeminiStructuredApi($geminiConfig, $requestPayload);

if (!$apiResult['ok']) {
    sendError(
        $apiResult['error_message'] ?: 'Unable to complete AI-assisted review.',
        ['error_code' => $apiResult['error_code'] ?: 'GEMINI_REQUEST_FAILED'],
        (int)($apiResult['http_status'] ?: 502)
    );
}

// 8. Strictly validate returned JSON structure before forwarding to React
$validated = validateAndNormalizeAiReviewResponse($apiResult['parsed_json']);
if (!$validated['valid']) {
    sendError(
        'Gemini returned a response that did not match the required structured JSON format. Please retry.',
        ['error_code' => 'GEMINI_SCHEMA_MISMATCH'],
        502
    );
}

// 9. Return advisory AI findings (never saved to official MySQL tables)
$aiData = $validated['data'];

sendSuccess('AI-assisted procurement review completed.', [
    'is_ai_generated'    => true,
    'advisory_only'      => true,
    'disclaimer'         => 'AI-Generated Advisory Review: These insights were generated by Google Gemini from a sanitized, non-confidential summary of this procurement record. All findings require human verification by authorized CHR-CAR personnel. No database values were modified, and this review does not constitute approval, tax determination, or payment authorization.',
    'procurement_id'     => (int)$procurement['id'],
    'reference_no'       => (string)($procurement['reference_no'] ?? ''),
    'document_context'   => $documentContext,
    'model_used'         => $geminiConfig['model'],
    'analyzed_at'        => date('Y-m-d H:i:s'),
    'sanitization_summary' => [
        'payload_bytes'       => (int)$sanitizedBundle['payload_bytes'],
        'excluded_categories' => $sanitizedBundle['excluded_categories'],
    ],
    'deterministic_validation_summary' => [
        'validation_status'    => $validationReport['validation_status'],
        'definite_error_count' => $validationReport['summary']['definite_error_count'],
        'human_review_count'   => $validationReport['summary']['human_review_count'],
    ],
    // Core required structured JSON output fields
    'summary'            => $aiData['summary'],
    'findings'           => $aiData['findings'],
    'document_readiness' => $aiData['document_readiness'],
]);
