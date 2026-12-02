<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/offline_demo_reviews.php
 * =============================================================================
 *
 * PURPOSE:
 * Plain PHP helper managing the local Offline Demo Mode review store
 * (`api/data/offline_demo_ai_reviews.json`) for capstone defense presentations
 * when internet access to the Google Gemini API is unavailable.
 *
 * KEY DESIGN & HONESTY GUARANTEES:
 * 1. Exact Record Matching Only:
 *    - Saved reviews are matched strictly by `reference_no`.
 *    - A saved sample response is NEVER applied to an unrelated procurement.
 * 2. Outdated-Record Detection:
 *    - Computes a deterministic SHA-256 fingerprint (`computeProcurementReviewFingerprint`)
 *      from the live MySQL procurement, bids, and BURS/DV fields.
 *    - If the MySQL record was edited after the review was captured/prepared,
 *      the response is explicitly flagged `is_outdated = true`.
 * 3. Transparent Origin Labeling:
 *    - Clearly distinguishes:
 *        * `live_gemini`                (real-time Gemini API response)
 *        * `saved_gemini_review`        (actual Gemini response captured online for a demo record)
 *        * `simulated_sample_review`    (manually prepared offline sample review for demo)
 *        * `rule_based_validation_only` (no saved review exists; live PHP/MySQL rules only)
 * 4. Confined Local File Storage:
 *    - Always reads/writes a single fixed server path inside `api/data/`.
 *    - Never constructs file paths from user input and never stores API keys or PII.
 *
 * Used by: api/procurements/ai_review.php
 * Database tables affected: None (reads/writes local JSON demo store only).
 */

/**
 * Returns the fixed absolute path to the local offline demo AI reviews JSON file.
 * Path is strictly hardcoded relative to `__DIR__` to prevent path traversal.
 *
 * @return string Absolute filesystem path to `api/data/offline_demo_ai_reviews.json`.
 */
function getOfflineDemoReviewsFilePath() {
    return __DIR__ . '/../data/offline_demo_ai_reviews.json';
}

/**
 * Formats a nullable numeric value into a canonical 2-decimal string so
 * fingerprint hashes stay stable across integer/float/decimal MySQL formats.
 *
 * @param mixed $value Raw database value.
 * @return string Canonical numeric string (e.g., "120000.00") or empty string.
 */
function canonicalizeFingerprintNumber($value) {
    if ($value === null) {
        return '';
    }
    $trimmed = trim((string)$value);
    if ($trimmed === '') {
        return '';
    }
    if (is_numeric($trimmed)) {
        return number_format((float)$trimmed, 2, '.', '');
    }
    return $trimmed;
}

/**
 * Formats a nullable text/date value into a trimmed, single-spaced canonical string.
 *
 * @param mixed $value Raw database value.
 * @return string Canonical trimmed string.
 */
function canonicalizeFingerprintText($value) {
    if ($value === null) {
        return '';
    }
    return trim((string)$value);
}

/**
 * Formats a nullable boolean/tinyint flag into '1', '0', or '' for fingerprinting.
 *
 * @param mixed $value Raw database value.
 * @return string Canonical flag string.
 */
function canonicalizeFingerprintBool($value) {
    if ($value === null || $value === '') {
        return '';
    }
    return ((int)$value === 1) ? '1' : '0';
}

/**
 * Computes a deterministic SHA-256 fingerprint representing the financial,
 * workflow, bid, and BURS/DV state of a live MySQL procurement record.
 *
 * Used to detect whether a procurement record has been modified since its
 * offline demonstration review was saved.
 *
 * @param array      $procurement Master row from `procurements`.
 * @param array      $bids        Rows from `bids`.
 * @param array|null $docDetails  Row from `procurement_document_details` or null.
 * @return string 64-character lowercase SHA-256 hex digest.
 */
function computeProcurementReviewFingerprint($procurement, $bids = [], $docDetails = null) {
    $lines = [];

    // 1. Master procurement record core fields
    $lines[] = 'reference_no=' . strtoupper(canonicalizeFingerprintText($procurement['reference_no'] ?? ''));
    $lines[] = 'title=' . canonicalizeFingerprintText($procurement['title'] ?? '');
    $lines[] = 'procurement_type=' . canonicalizeFingerprintText($procurement['procurement_type'] ?? '');
    $lines[] = 'abc=' . canonicalizeFingerprintNumber($procurement['abc'] ?? null);
    $lines[] = 'budget_source=' . canonicalizeFingerprintText($procurement['budget_source'] ?? '');
    $lines[] = 'deadline=' . canonicalizeFingerprintText($procurement['deadline'] ?? '');
    $lines[] = 'status=' . canonicalizeFingerprintText($procurement['status'] ?? '');
    $lines[] = 'awarded_amount=' . canonicalizeFingerprintNumber($procurement['awarded_amount'] ?? null);
    $lines[] = 'savings=' . canonicalizeFingerprintNumber($procurement['savings'] ?? null);

    // 2. Bid amounts & statuses (sorted so ordering changes do not cause false positives)
    $bidTokens = [];
    if (is_array($bids)) {
        foreach ($bids as $bid) {
            if (!is_array($bid)) {
                continue;
            }
            $bidTokens[] = canonicalizeFingerprintNumber($bid['bid_amount'] ?? null)
                . '|' . strtolower(canonicalizeFingerprintText($bid['status'] ?? 'Submitted'));
        }
    }
    sort($bidTokens, SORT_STRING);
    $lines[] = 'bids=' . implode(',', $bidTokens);

    // 3. BURS & DV draft document fields (numeric amounts, status/codes, confirmations)
    $doc = is_array($docDetails) ? $docDetails : [];
    $lines[] = 'has_doc=' . (is_array($docDetails) ? '1' : '0');
    $lines[] = 'burs_serial_no=' . canonicalizeFingerprintText($doc['burs_serial_no'] ?? '');
    $lines[] = 'burs_date=' . canonicalizeFingerprintText($doc['burs_date'] ?? '');
    $lines[] = 'fund_cluster=' . canonicalizeFingerprintText($doc['fund_cluster'] ?? '');
    $lines[] = 'mfo_pap=' . canonicalizeFingerprintText($doc['mfo_pap'] ?? '');
    $lines[] = 'uacs_object_code=' . canonicalizeFingerprintText($doc['uacs_object_code'] ?? '');
    $lines[] = 'utilization_amount=' . canonicalizeFingerprintNumber($doc['utilization_amount'] ?? null);
    $lines[] = 'dv_number=' . canonicalizeFingerprintText($doc['dv_number'] ?? '');
    $lines[] = 'dv_date=' . canonicalizeFingerprintText($doc['dv_date'] ?? '');
    $lines[] = 'mode_of_payment=' . canonicalizeFingerprintText($doc['mode_of_payment'] ?? '');
    $lines[] = 'ors_burs_number=' . canonicalizeFingerprintText($doc['ors_burs_number'] ?? '');
    $lines[] = 'gross_payment_amount=' . canonicalizeFingerprintNumber($doc['gross_payment_amount'] ?? null);
    $lines[] = 'tax_applicable=' . canonicalizeFingerprintBool($doc['tax_applicable'] ?? null);
    $lines[] = 'tax_classification=' . canonicalizeFingerprintText($doc['tax_classification'] ?? '');
    $lines[] = 'vat_withheld_amount=' . canonicalizeFingerprintNumber($doc['vat_withheld_amount'] ?? null);
    $lines[] = 'ewt_withheld_amount=' . canonicalizeFingerprintNumber($doc['ewt_withheld_amount'] ?? null);
    $lines[] = 'total_withholding_amount=' . canonicalizeFingerprintNumber($doc['total_withholding_amount'] ?? null);
    $lines[] = 'net_amount_due=' . canonicalizeFingerprintNumber($doc['net_amount_due'] ?? null);
    $lines[] = 'accounting_debit_amount=' . canonicalizeFingerprintNumber($doc['accounting_debit_amount'] ?? null);
    $lines[] = 'accounting_due_to_bir_amount=' . canonicalizeFingerprintNumber($doc['accounting_due_to_bir_amount'] ?? null);
    $lines[] = 'accounting_cash_in_bank_amount=' . canonicalizeFingerprintNumber($doc['accounting_cash_in_bank_amount'] ?? null);
    $lines[] = 'check_ada_reference_no=' . canonicalizeFingerprintText($doc['check_ada_reference_no'] ?? '');
    $lines[] = 'payment_date=' . canonicalizeFingerprintText($doc['payment_date'] ?? '');
    $lines[] = 'receipt_reference=' . canonicalizeFingerprintText($doc['receipt_reference'] ?? '');
    $lines[] = 'payee_confirmed=' . canonicalizeFingerprintBool($doc['payee_confirmed'] ?? null);
    $lines[] = 'amount_confirmed=' . canonicalizeFingerprintBool($doc['amount_confirmed'] ?? null);
    $lines[] = 'signatories_confirmed=' . canonicalizeFingerprintBool($doc['signatories_confirmed'] ?? null);

    return hash('sha256', implode("\n", $lines));
}

/**
 * Loads the local offline demonstration reviews JSON store from disk.
 * Returns a safe empty structure if the file is missing or unreadable.
 *
 * @return array{schema_version: string, updated_at: string, reviews: array}
 */
function loadOfflineDemoReviewStore() {
    $path = getOfflineDemoReviewsFilePath();
    $defaultStore = [
        'schema_version' => '1.0',
        'updated_at'     => '',
        'reviews'        => [],
    ];

    if (!is_file($path) || !is_readable($path)) {
        return $defaultStore;
    }

    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $defaultStore;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['reviews']) || !is_array($decoded['reviews'])) {
        return $defaultStore;
    }

    return [
        'schema_version' => (string)($decoded['schema_version'] ?? '1.0'),
        'updated_at'     => (string)($decoded['updated_at'] ?? ''),
        'reviews'        => $decoded['reviews'],
    ];
}

/**
 * Searches the local offline demo JSON store for a saved review matching the
 * exact procurement `reference_no`.
 *
 * STRICT MATCHING RULE:
 * - Never returns a review belonging to a different `reference_no`.
 * - If multiple saved contexts exist for the same `reference_no`, prefers the
 *   requested `document_context`, then falls back to that SAME record's
 *   default saved entry (marking `context_matched` accurately).
 *
 * @param string $referenceNo     Exact procurement reference number from MySQL.
 * @param string $documentContext Requested review scope (`general|burs|dv|combined_burs_dv`).
 * @return array|null Matched review record or null if none exists for this procurement.
 */
function findOfflineDemoReviewForProcurement($referenceNo, $documentContext = 'general') {
    $targetRef = strtoupper(trim((string)$referenceNo));
    if ($targetRef === '') {
        return null;
    }

    $targetContext = strtolower(trim((string)$documentContext));
    $store = loadOfflineDemoReviewStore();
    $sameRecordMatches = [];

    foreach ($store['reviews'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $entryRef = strtoupper(trim((string)($entry['reference_no'] ?? '')));
        if ($entryRef !== $targetRef) {
            continue;
        }
        $sameRecordMatches[] = $entry;
    }

    if (empty($sameRecordMatches)) {
        return null;
    }

    // Prefer an entry matching the exact requested document context, and prefer
    // an actual saved Gemini review over a manually prepared sample if both exist
    $bestMatch = null;
    $bestScore = -1;
    foreach ($sameRecordMatches as $candidate) {
        $score = 0;
        $candContext = strtolower(trim((string)($candidate['document_context'] ?? 'general')));
        if ($candContext === $targetContext) {
            $score += 10;
        } elseif ($candContext === 'combined_burs_dv' || $candContext === 'general') {
            $score += 2;
        }

        $origin = (string)($candidate['response_origin'] ?? 'simulated_sample_review');
        if ($origin === 'saved_gemini_review') {
            $score += 5;
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestMatch = $candidate;
        }
    }

    return $bestMatch;
}

/**
 * Evaluates whether a matched offline demo review is outdated relative to the
 * current MySQL procurement record fingerprint.
 *
 * @param array  $savedEntry       Entry from `api/data/offline_demo_ai_reviews.json`.
 * @param string $liveFingerprint  SHA-256 fingerprint computed from live MySQL rows.
 * @return array{is_outdated: bool, reason: string}
 */
function evaluateOfflineDemoReviewFreshness($savedEntry, $liveFingerprint) {
    $savedFingerprint = trim((string)($savedEntry['record_fingerprint'] ?? ''));

    if ($savedFingerprint === '') {
        return [
            'is_outdated' => true,
            'reason'      => 'This saved demonstration review does not contain a record fingerprint and cannot be verified against the current MySQL values.',
        ];
    }

    if (!hash_equals($savedFingerprint, $liveFingerprint)) {
        return [
            'is_outdated' => true,
            'reason'      => 'This procurement record or its BURS/DV document details have changed in MySQL since this demonstration review was saved. Refer to the live Automated Validation results or re-capture the review while online.',
        ];
    }

    return [
        'is_outdated' => false,
        'reason'      => '',
    ];
}

/**
 * Saves an actual, server-verified Google Gemini response generated while online
 * into `api/data/offline_demo_ai_reviews.json` so it can be replayed honestly
 * during an offline capstone defense as a `saved_gemini_review`.
 *
 * SECURITY & INTEGRITY:
 * - Only called directly by `api/procurements/ai_review.php` immediately after a
 *   real Gemini response passes `validateAndNormalizeAiReviewResponse()`.
 * - Never writes API keys or raw PII fields.
 * - Uses an exclusive file lock (`LOCK_EX`) for safe atomic updates.
 *
 * @param array  $procurement      Master procurement row from MySQL.
 * @param string $documentContext  Review scope (`general|burs|dv|combined_burs_dv`).
 * @param string $liveFingerprint  Current SHA-256 fingerprint of the MySQL record.
 * @param string $modelUsed        Configured Gemini model name that generated the response.
 * @param array  $aiData           Validated structured JSON (`summary`, `findings`, `document_readiness`).
 * @param array  $sanitizedSummary Payload byte count and excluded PII categories.
 * @return array{saved: bool, message: string}
 */
function saveLiveGeminiReviewToOfflineDemoStore(
    $procurement,
    $documentContext,
    $liveFingerprint,
    $modelUsed,
    $aiData,
    $sanitizedSummary
) {
    $referenceNo = strtoupper(trim((string)($procurement['reference_no'] ?? '')));
    if ($referenceNo === '') {
        return [
            'saved'   => false,
            'message' => 'Cannot save offline demo snapshot: procurement reference_no is empty.',
        ];
    }

    $path = getOfflineDemoReviewsFilePath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return [
                'saved'   => false,
                'message' => 'Unable to create api/data directory for offline demo reviews.',
            ];
        }
    }

    $store = loadOfflineDemoReviewStore();
    $now = date('Y-m-d H:i:s');

    $newEntry = [
        'reference_no'         => $referenceNo,
        'scenario_label'       => 'Captured Online Gemini Review (' . $referenceNo . ')',
        'document_context'     => (string)$documentContext,
        'response_origin'      => 'saved_gemini_review',
        'is_demo_data'         => true,
        'model_used'           => (string)$modelUsed,
        'captured_at'          => $now,
        'record_fingerprint'   => (string)$liveFingerprint,
        'sanitization_summary' => [
            'payload_bytes'       => (int)($sanitizedSummary['payload_bytes'] ?? 0),
            'excluded_categories' => is_array($sanitizedSummary['excluded_categories'] ?? null)
                ? array_values($sanitizedSummary['excluded_categories'])
                : [],
        ],
        'review' => [
            'summary'            => $aiData['summary'],
            'findings'           => $aiData['findings'],
            'document_readiness' => $aiData['document_readiness'],
        ],
    ];

    // Replace existing entry for the same (reference_no, document_context), or append
    $replaced = false;
    foreach ($store['reviews'] as $idx => $existing) {
        if (!is_array($existing)) {
            continue;
        }
        $existingRef = strtoupper(trim((string)($existing['reference_no'] ?? '')));
        $existingCtx = strtolower(trim((string)($existing['document_context'] ?? 'general')));
        if ($existingRef === $referenceNo && $existingCtx === strtolower($documentContext)) {
            // Preserve the scenario_label if one was already documented
            if (!empty($existing['scenario_label'])) {
                $newEntry['scenario_label'] = (string)$existing['scenario_label'];
            }
            $store['reviews'][$idx] = $newEntry;
            $replaced = true;
            break;
        }
    }

    if (!$replaced) {
        $store['reviews'][] = $newEntry;
    }

    $store['schema_version'] = '1.0';
    $store['updated_at'] = $now;

    $encoded = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return [
            'saved'   => false,
            'message' => 'Failed to encode offline demo review JSON.',
        ];
    }

    $written = @file_put_contents($path, $encoded . "\n", LOCK_EX);
    if ($written === false) {
        return [
            'saved'   => false,
            'message' => 'Unable to write to api/data/offline_demo_ai_reviews.json. Check file permissions.',
        ];
    }

    return [
        'saved'   => true,
        'message' => 'Saved real Google Gemini response to api/data/offline_demo_ai_reviews.json for Offline Demo Mode.',
    ];
}
