<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/procurement_validation.php
 * =============================================================================
 *
 * PURPOSE:
 * Deterministic, rule-based Automated Validation helper for CHR-CAR procurement
 * transactions and related BURS / DV document drafts.
 *
 * IMPORTANT BOUNDARIES:
 * 1. This is Automated Validation (deterministic PHP rules), NOT Artificial
 *    Intelligence (no LLM or Gemini API calls are made here).
 * 2. Read-only inspection only: never modifies database records, never
 *    auto-approves procurements, never auto-corrects errors, and never
 *    authorizes payments.
 * 3. Financial Concept Accuracy:
 *    - `ABC - Awarded Amount` is realized procurement savings for a single
 *      contract — it is NOT the remaining balance of a fund allocation.
 *    - Remaining fund allocation balances are NOT calculated unless an
 *      authoritative budget-allocation ledger and approved deduction rules
 *      exist in the database.
 * 4. Every finding is derived strictly from actual MySQL records and clearly
 *    distinguishes:
 *    - `definite_error`     (severity: "error")   — definite data-validation error
 *    - `needs_human_review` (severity: "warning") — possible inconsistency or
 *      incomplete preparation requiring CHR personnel review.
 *
 * Used by: api/procurements/validate_procurement.php
 * Database tables inspected (read-only):
 *   - procurements
 *   - bids
 *   - transaction_history
 *   - procurement_document_details (when migration 001_document_details.sql is applied)
 */

/**
 * Normalizes the optional document preparation context parameter to an
 * allowlisted value so downstream rules know which document is being prepared.
 *
 * @param string|null $context Raw context value from query string.
 * @return string One of 'general', 'burs', 'dv', 'combined_burs_dv'.
 */
function normalizeValidationContext($context) {
    $allowed = ['general', 'burs', 'dv', 'combined_burs_dv'];
    $normalized = strtolower(trim((string)$context));
    if (in_array($normalized, $allowed, true)) {
        return $normalized;
    }
    return 'general';
}

/**
 * Checks whether a specific column/field actually exists in the fetched MySQL
 * associative row so validation rules only run on columns present in the live
 * database schema (never inventing or assuming missing columns).
 *
 * @param array|null $record Associative row fetched from MySQL.
 * @param string     $field  Column name to verify.
 * @return bool True when $record is an array containing the column key.
 */
function hasValidationField($record, $field) {
    return is_array($record) && array_key_exists($field, $record);
}

/**
 * Checks whether a value is considered empty/unset for validation purposes.
 * Preserves numeric zero strings like "0" or "0.00" as non-empty.
 *
 * @param mixed $value Value retrieved from MySQL.
 * @return bool True when NULL or blank whitespace.
 */
function isValidationBlank($value) {
    if ($value === null) {
        return true;
    }
    return trim((string)$value) === '';
}

/**
 * Formats a recorded database value into a clear, human-readable string so
 * reviewers can see the exact value currently stored in MySQL.
 *
 * @param mixed $value    Raw value from MySQL.
 * @param bool  $isMoney  Whether to format valid numbers with PHP currency prefix.
 * @return string Display representation of the recorded database value.
 */
function formatRecordedDbValue($value, $isMoney = false) {
    if ($value === null || trim((string)$value) === '') {
        return 'NULL / Blank';
    }
    if ($isMoney && is_numeric($value)) {
        return 'PHP ' . number_format((float)$value, 2, '.', ',');
    }
    return (string)$value;
}

/**
 * Validates that a string is a real YYYY-MM-DD calendar date.
 *
 * @param mixed $dateStr Date value from MySQL.
 * @return bool True if valid YYYY-MM-DD date.
 */
function isValidCalendarDate($dateStr) {
    if (isValidationBlank($dateStr)) {
        return false;
    }
    $clean = substr(trim((string)$dateStr), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
        return false;
    }
    $parts = explode('-', $clean);
    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
}

/**
 * Builds a single structured validation finding object with consistent keys
 * for both JSON consumers and React UI rendering.
 *
 * @param string       $warningCode             Unique machine-readable code (e.g., AWARD_EXCEEDS_ABC).
 * @param string       $severity                'error' (definite error) or 'warning' (needs human review).
 * @param string       $classification          'definite_error' or 'needs_human_review'.
 * @param string       $ruleCategory            Human-readable rule group label.
 * @param string|array $affectedField           Database table.column string or list of affected field names.
 * @param string       $recordedValue           Actual value stored in MySQL.
 * @param string       $explanation             Factual explanation referencing recorded data.
 * @param string       $recommendedManualAction Concrete manual verification/correction step for CHR staff.
 * @param array|null   $extraAffectedFields     Optional list of all related affected field names.
 * @return array Structured validation finding.
 */
function createValidationFinding(
    $warningCode,
    $severity,
    $classification,
    $ruleCategory,
    $affectedField,
    $recordedValue,
    $explanation,
    $recommendedManualAction,
    $extraAffectedFields = null
) {
    if (is_array($affectedField)) {
        $affectedList = array_values(array_filter(array_map('strval', $affectedField), function ($v) {
            return trim($v) !== '';
        }));
        $primaryField = !empty($affectedList) ? $affectedList[0] : 'Unspecified Field';
    } else {
        $primaryField = (string)$affectedField;
        $affectedList = [$primaryField];
    }

    if (is_array($extraAffectedFields)) {
        foreach ($extraAffectedFields as $extra) {
            $cleanExtra = trim((string)$extra);
            if ($cleanExtra !== '' && !in_array($cleanExtra, $affectedList, true)) {
                $affectedList[] = $cleanExtra;
            }
        }
    }

    return [
        'warning_code'              => (string)$warningCode,
        'severity'                  => (string)$severity,
        'classification'            => (string)$classification,
        'rule_category'             => (string)$ruleCategory,
        'affected_field'            => $primaryField,
        'affected_fields'           => $affectedList,
        'recorded_value'            => (string)$recordedValue,
        'explanation'               => (string)$explanation,
        'recommended_manual_action' => (string)$recommendedManualAction,
    ];
}

/**
 * Helper to categorize procurement statuses consistently across both the
 * legacy schema values ('Open', 'For Evaluation', 'Awarded', 'In Progress',
 * 'Completed') and UI labels ('Published / Open', 'Under Evaluation', 'Draft', 'Cancelled').
 *
 * @param string|null $status Status string from `procurements.status`.
 * @return string Canonical status bucket: 'draft', 'open', 'evaluation', 'awarded', 'in_progress', 'completed', 'cancelled', or 'unknown'.
 */
function normalizeProcurementStatusBucket($status) {
    $clean = strtolower(trim((string)$status));
    if ($clean === 'draft') {
        return 'draft';
    }
    if ($clean === 'open' || $clean === 'published / open' || $clean === 'published') {
        return 'open';
    }
    if ($clean === 'for evaluation' || $clean === 'under evaluation') {
        return 'evaluation';
    }
    if ($clean === 'awarded') {
        return 'awarded';
    }
    if ($clean === 'in progress') {
        return 'in_progress';
    }
    if ($clean === 'completed') {
        return 'completed';
    }
    if ($clean === 'cancelled' || $clean === 'canceled') {
        return 'cancelled';
    }
    return 'unknown';
}

/**
 * RULE 1: Missing required procurement information.
 * Verifies that core identifying fields in `procurements` are present.
 *
 * @param array $procurement Master procurement row from MySQL.
 * @return array List of validation findings.
 */
function checkRequiredProcurementInfo($procurement) {
    $findings = [];
    $category = 'Required Procurement Information';

    if (hasValidationField($procurement, 'reference_no') && isValidationBlank($procurement['reference_no'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_REFERENCE_NO',
            'error',
            'definite_error',
            $category,
            'procurements.reference_no',
            formatRecordedDbValue($procurement['reference_no']),
            'The procurement record has no official Reference Number.',
            'Edit the procurement record and enter the official CHR-CAR Reference Number (e.g., CHR-CAR-2026-001).'
        );
    }

    if (hasValidationField($procurement, 'title') && isValidationBlank($procurement['title'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_TITLE',
            'error',
            'definite_error',
            $category,
            'procurements.title',
            formatRecordedDbValue($procurement['title']),
            'The procurement record is missing its Project Title.',
            'Edit the procurement record and enter the complete official project title from the Purchase Request.'
        );
    }

    if (hasValidationField($procurement, 'procurement_type') && isValidationBlank($procurement['procurement_type'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_MODE',
            'error',
            'definite_error',
            $category,
            'procurements.procurement_type',
            formatRecordedDbValue($procurement['procurement_type']),
            'No Procurement Mode / Method (e.g., NP-53.9 Small Value Procurement) is recorded.',
            'Edit the procurement record and specify the approved R.A. 9184 procurement mode.'
        );
    }

    if (hasValidationField($procurement, 'status')) {
        if (isValidationBlank($procurement['status'])) {
            $findings[] = createValidationFinding(
                'PROC_MISSING_STATUS',
                'error',
                'definite_error',
                $category,
                'procurements.status',
                formatRecordedDbValue($procurement['status']),
                'The procurement workflow status is blank.',
                'Review the procurement timeline and manually set the accurate workflow status.'
            );
        } elseif (normalizeProcurementStatusBucket($procurement['status']) === 'unknown') {
            $findings[] = createValidationFinding(
                'PROC_UNRECOGNIZED_STATUS',
                'warning',
                'needs_human_review',
                $category,
                'procurements.status',
                formatRecordedDbValue($procurement['status']),
                'The stored status "' . $procurement['status'] . '" is outside the standard CHR-CAR workflow statuses (Open, For Evaluation, Awarded, In Progress, Completed, Draft, Cancelled).',
                'Verify whether this status value was entered intentionally or update it to a standard workflow status.'
            );
        }
    }

    if (hasValidationField($procurement, 'abc') && isValidationBlank($procurement['abc'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_ABC',
            'error',
            'definite_error',
            $category,
            'procurements.abc',
            formatRecordedDbValue($procurement['abc']),
            'The Approved Budget for the Contract (ABC) is missing.',
            'Edit the procurement record and enter the authorized ABC from the approved Purchase Request.'
        );
    }

    if (hasValidationField($procurement, 'deadline') && isValidationBlank($procurement['deadline'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_DEADLINE',
            'warning',
            'needs_human_review',
            $category,
            'procurements.deadline',
            formatRecordedDbValue($procurement['deadline']),
            'No quotation submission deadline is recorded for this procurement.',
            'Check the Request for Quotation (RFQ) and manually record the submission deadline date if applicable.'
        );
    }

    if (hasValidationField($procurement, 'description') && isValidationBlank($procurement['description'])) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_DESCRIPTION',
            'warning',
            'needs_human_review',
            $category,
            'procurements.description',
            formatRecordedDbValue($procurement['description']),
            'No scope or technical description is recorded on the master procurement record.',
            'Review the Purchase Request and consider adding a concise description for audit and BURS/DV particulars reference.'
        );
    }

    return $findings;
}

/**
 * RULE 2: Invalid or negative monetary amounts.
 * Checks numeric validity and non-negativity across `procurements`, `bids`,
 * and `procurement_document_details`.
 *
 * @param array      $procurement Master procurement row.
 * @param array      $bids        List of bid rows for this procurement.
 * @param array|null $docDetails  Related `procurement_document_details` row or null.
 * @return array List of validation findings.
 */
function checkMonetaryAmounts($procurement, $bids, $docDetails) {
    $findings = [];
    $category = 'Monetary Validity';

    // ABC must be a strictly positive number
    if (!isValidationBlank($procurement['abc'] ?? null)) {
        if (!is_numeric($procurement['abc']) || (float)$procurement['abc'] <= 0) {
            $findings[] = createValidationFinding(
                'MONEY_INVALID_ABC',
                'error',
                'definite_error',
                $category,
                'procurements.abc',
                formatRecordedDbValue($procurement['abc'], true),
                'The Approved Budget for the Contract (ABC) must be greater than PHP 0.00.',
                'Edit the procurement record and enter the valid positive ABC from the approved budget document.'
            );
        }
    }

    // Awarded amount, when stored, must be strictly positive
    if (!isValidationBlank($procurement['awarded_amount'] ?? null)) {
        if (!is_numeric($procurement['awarded_amount']) || (float)$procurement['awarded_amount'] <= 0) {
            $findings[] = createValidationFinding(
                'MONEY_INVALID_AWARDED_AMOUNT',
                'error',
                'definite_error',
                $category,
                'procurements.awarded_amount',
                formatRecordedDbValue($procurement['awarded_amount'], true),
                'The recorded Awarded Amount is zero, negative, or non-numeric.',
                'Verify the Notice of Award / winning quotation and correct the stored awarded amount manually.'
            );
        }
    }

    // Stored savings must be numeric and non-negative (negative savings means awarded exceeded ABC)
    if (!isValidationBlank($procurement['savings'] ?? null)) {
        if (!is_numeric($procurement['savings']) || (float)$procurement['savings'] < 0) {
            $findings[] = createValidationFinding(
                'MONEY_NEGATIVE_SAVINGS',
                'error',
                'definite_error',
                $category,
                'procurements.savings',
                formatRecordedDbValue($procurement['savings'], true),
                'The stored procurement savings value is negative or invalid. Realized procurement savings (ABC minus Awarded Amount) cannot be negative under R.A. 9184.',
                'Inspect both the ABC and Awarded Amount against the BAC Resolution and Notice of Award, then correct the master record.'
            );
        }
    }

    // Check every submitted bid quotation for invalid/negative amounts
    foreach ($bids as $bid) {
        $bidAmount = $bid['bid_amount'] ?? null;
        if (isValidationBlank($bidAmount) || !is_numeric($bidAmount) || (float)$bidAmount <= 0) {
            $company = $bid['company_name'] ?? ('Bid #' . ($bid['id'] ?? 'Unknown'));
            $findings[] = createValidationFinding(
                'MONEY_INVALID_BID_AMOUNT',
                'error',
                'definite_error',
                $category,
                'bids.bid_amount (Bid #' . ($bid['id'] ?? '?') . ')',
                formatRecordedDbValue($bidAmount, true),
                'Supplier quotation from "' . $company . '" has a zero, negative, or invalid bid amount.',
                'Review the original supplier quotation document and correct or invalidate the erroneous bid record.'
            );
        }
    }

    // Check document monetary columns when a BURS/DV draft exists
    if (is_array($docDetails)) {
        $positiveDocFields = [
            'utilization_amount'   => 'BURS Utilization Amount',
            'gross_payment_amount' => 'DV Gross Payment Amount',
        ];
        foreach ($positiveDocFields as $field => $label) {
            if (!isValidationBlank($docDetails[$field] ?? null)) {
                if (!is_numeric($docDetails[$field]) || (float)$docDetails[$field] <= 0) {
                    $findings[] = createValidationFinding(
                        'MONEY_INVALID_DOC_' . strtoupper($field),
                        'error',
                        'definite_error',
                        $category,
                        'procurement_document_details.' . $field,
                        formatRecordedDbValue($docDetails[$field], true),
                        $label . ' must be a positive monetary amount greater than PHP 0.00.',
                        'Open Export Procurement -> BURS & DV Document Information and enter the confirmed positive amount.'
                    );
                }
            }
        }

        $nonNegativeDocFields = [
            'tax_base_amount'                => 'Tax Base Amount',
            'vat_withheld_amount'            => 'VAT / Percentage Tax Withheld',
            'ewt_withheld_amount'            => 'EWT Withheld Amount',
            'total_withholding_amount'       => 'Total Withholding Tax Amount',
            'net_amount_due'                 => 'DV Net Amount Due',
            'accounting_debit_amount'        => 'Accounting Entry Debit Amount',
            'accounting_due_to_bir_amount'   => 'Accounting Entry Due to BIR Amount',
            'accounting_cash_in_bank_amount' => 'Accounting Entry Cash in Bank Amount',
        ];
        foreach ($nonNegativeDocFields as $field => $label) {
            if (!isValidationBlank($docDetails[$field] ?? null)) {
                if (!is_numeric($docDetails[$field]) || (float)$docDetails[$field] < 0) {
                    $findings[] = createValidationFinding(
                        'MONEY_NEGATIVE_DOC_' . strtoupper($field),
                        'error',
                        'definite_error',
                        $category,
                        'procurement_document_details.' . $field,
                        formatRecordedDbValue($docDetails[$field], true),
                        $label . ' cannot be negative or non-numeric.',
                        'Review the Accounting Unit computation sheet and update ' . $label . ' to a valid non-negative value.'
                    );
                }
            }
        }
    }

    return $findings;
}

/**
 * RULE 3: Awarded amount exceeding ABC.
 * Under R.A. 9184, the ABC is the upper ceiling for contract award.
 *
 * @param array $procurement Master procurement row.
 * @param array $bids        List of bid rows.
 * @return array List of validation findings.
 */
function checkAwardedAgainstAbc($procurement, $bids) {
    $findings = [];
    $category = 'ABC vs Awarded Ceiling';

    $abcValid = !isValidationBlank($procurement['abc'] ?? null) && is_numeric($procurement['abc']) && (float)$procurement['abc'] > 0;
    $awardedValid = !isValidationBlank($procurement['awarded_amount'] ?? null) && is_numeric($procurement['awarded_amount']);

    if ($abcValid && $awardedValid) {
        $abc = (float)$procurement['abc'];
        $awarded = (float)$procurement['awarded_amount'];

        if ($awarded > $abc + 0.005) {
            $excess = $awarded - $abc;
            $findings[] = createValidationFinding(
                'AWARD_EXCEEDS_ABC',
                'error',
                'definite_error',
                $category,
                'procurements.awarded_amount',
                formatRecordedDbValue($awarded, true) . ' (ABC: ' . formatRecordedDbValue($abc, true) . ')',
                'The recorded Awarded Amount exceeds the Approved Budget for the Contract (ABC) by ' . formatRecordedDbValue($excess, true) . '. Under R.A. 9184, award amounts cannot exceed the ABC.',
                'Stop document processing immediately and verify the BAC Resolution, Purchase Request ABC, and winning quotation price.',
                ['procurements.abc']
            );
        }
    }

    // Also check any bid marked as "Selected" against ABC
    if ($abcValid) {
        $abc = (float)$procurement['abc'];
        foreach ($bids as $bid) {
            $bidStatus = strtolower(trim((string)($bid['status'] ?? '')));
            if ($bidStatus === 'selected' || $bidStatus === 'selected / awarded') {
                if (is_numeric($bid['bid_amount'] ?? null) && (float)$bid['bid_amount'] > $abc + 0.005) {
                    $findings[] = createValidationFinding(
                        'SELECTED_BID_EXCEEDS_ABC',
                        'error',
                        'definite_error',
                        $category,
                        'bids.bid_amount (Bid #' . ($bid['id'] ?? '?') . ')',
                        formatRecordedDbValue($bid['bid_amount'], true) . ' (ABC: ' . formatRecordedDbValue($abc, true) . ')',
                        'The bid marked as Selected from "' . ($bid['company_name'] ?? 'Unknown Supplier') . '" exceeds the Approved Budget for the Contract (ABC).',
                        'Re-examine the bid evaluation abstract with the BAC; bids above the ABC are non-compliant.'
                    );
                }
            }
        }
    }

    return $findings;
}

/**
 * RULE 4: Stored savings not matching ABC minus awarded amount.
 * Strictly validates realized procurement savings (`ABC - Awarded Amount`),
 * NEVER treating this figure as a remaining fund allocation balance.
 *
 * @param array $procurement Master procurement row.
 * @return array List of validation findings.
 */
function checkStoredSavingsConsistency($procurement) {
    $findings = [];
    $category = 'Savings Verification';

    $abcValid = !isValidationBlank($procurement['abc'] ?? null) && is_numeric($procurement['abc']) && (float)$procurement['abc'] > 0;
    $awardedPresent = !isValidationBlank($procurement['awarded_amount'] ?? null) && is_numeric($procurement['awarded_amount']);
    $savingsPresent = !isValidationBlank($procurement['savings'] ?? null) && is_numeric($procurement['savings']);

    if ($abcValid && $awardedPresent) {
        $abc = (float)$procurement['abc'];
        $awarded = (float)$procurement['awarded_amount'];
        $expectedSavings = round($abc - $awarded, 2);

        if (!$savingsPresent) {
            $findings[] = createValidationFinding(
                'SAVINGS_NOT_STORED',
                'error',
                'definite_error',
                $category,
                'procurements.savings',
                formatRecordedDbValue($procurement['savings'] ?? null),
                'An Awarded Amount (' . formatRecordedDbValue($awarded, true) . ') is recorded against an ABC of ' . formatRecordedDbValue($abc, true) . ', but `procurements.savings` is NULL. Expected realized procurement savings (ABC minus Awarded Amount): ' . formatRecordedDbValue($expectedSavings, true) . '. (Note: procurement savings is not a remaining fund allocation balance.)',
                'Verify the award record and manually update `procurements.savings` so stored financial monitoring reports stay accurate.'
            );
        } else {
            $storedSavings = round((float)$procurement['savings'], 2);
            if (abs($storedSavings - $expectedSavings) > 0.01) {
                $findings[] = createValidationFinding(
                    'SAVINGS_MISMATCH',
                    'error',
                    'definite_error',
                    $category,
                    'procurements.savings',
                    formatRecordedDbValue($storedSavings, true) . ' (Expected ABC − Awarded: ' . formatRecordedDbValue($expectedSavings, true) . ')',
                    'Stored procurement savings (' . formatRecordedDbValue($storedSavings, true) . ') does not match ABC (' . formatRecordedDbValue($abc, true) . ') minus Awarded Amount (' . formatRecordedDbValue($awarded, true) . ') = ' . formatRecordedDbValue($expectedSavings, true) . '. (This checks single-contract procurement savings only, not remaining fund allocation balance.)',
                    'Verify whether ABC or Awarded Amount was edited after award and manually reconcile the stored savings figure.',
                    ['procurements.abc', 'procurements.awarded_amount']
                );
            }
        }
    } elseif (!$awardedPresent && $savingsPresent) {
        $findings[] = createValidationFinding(
            'SAVINGS_WITHOUT_AWARD',
            'error',
            'definite_error',
            $category,
            'procurements.savings',
            formatRecordedDbValue($procurement['savings'], true),
            'Procurement savings is recorded even though `awarded_amount` is NULL. Realized procurement savings cannot exist before a contract price is awarded.',
            'Review the procurement record and either record the confirmed Awarded Amount or clear the premature savings figure.'
        );
    }

    return $findings;
}

/**
 * RULE 5: Missing budget source.
 * Verifies that `procurements.budget_source` identifies the funding source.
 *
 * @param array $procurement Master procurement row.
 * @return array List of validation findings.
 */
function checkBudgetSource($procurement) {
    $findings = [];
    if (!hasValidationField($procurement, 'budget_source')) {
        return $findings;
    }

    $category = 'Budget Source';
    $budgetSource = $procurement['budget_source'];
    if (isValidationBlank($budgetSource)) {
        $findings[] = createValidationFinding(
            'PROC_MISSING_BUDGET_SOURCE',
            'error',
            'definite_error',
            $category,
            'procurements.budget_source',
            formatRecordedDbValue($budgetSource),
            'No Budget Source / Funding Attribution (e.g., GAA Fund Cluster / Program) is recorded on the procurement.',
            'Confirm the funding source with the Budget Unit and manually enter `budget_source` before preparing BURS or DV forms.'
        );
    } elseif (strlen(trim((string)$budgetSource)) < 3) {
        $findings[] = createValidationFinding(
            'PROC_INCOMPLETE_BUDGET_SOURCE',
            'warning',
            'needs_human_review',
            $category,
            'procurements.budget_source',
            formatRecordedDbValue($budgetSource),
            'The recorded Budget Source "' . trim((string)$budgetSource) . '" appears abbreviated or incomplete.',
            'Confirm with the Budget Unit that the full GAA / Fund Cluster attribution is clearly documented.'
        );
    }

    return $findings;
}

/**
 * RULE 6: Missing confirmed payee information.
 * Verifies that payee details are recorded and explicitly confirmed by CHR
 * personnel, and flags payee-vs-winning-bidder name differences for review.
 *
 * @param array      $procurement     Master procurement row.
 * @param array|null $docDetails      Related `procurement_document_details` row or null.
 * @param array      $selectedBids    Bids marked as Selected.
 * @param string     $documentContext Active context ('general', 'burs', 'dv', 'combined_burs_dv').
 * @return array List of validation findings.
 */
function checkConfirmedPayeeInfo($procurement, $docDetails, $selectedBids, $documentContext) {
    $findings = [];
    $category = 'Confirmed Payee Information';
    $statusBucket = normalizeProcurementStatusBucket($procurement['status'] ?? '');
    $preparingDocument = ($documentContext !== 'general');
    $postAwardStage = in_array($statusBucket, ['awarded', 'in_progress', 'completed'], true);

    if (!is_array($docDetails)) {
        if ($preparingDocument) {
            $findings[] = createValidationFinding(
                'PAYEE_MISSING_DOCUMENT_DRAFT',
                'error',
                'definite_error',
                $category,
                'procurement_document_details.payee_name',
                'No Document Draft Saved',
                'No confirmed payee information is stored in `procurement_document_details` for this procurement while preparing official BURS/DV documents.',
                'Open the BURS & DV Document Information form, enter the official Payee Name, Office, and Address, check Payee Confirmed, and save the draft.'
            );
        } elseif ($postAwardStage) {
            $findings[] = createValidationFinding(
                'PAYEE_NOT_YET_CONFIRMED_FOR_DISBURSEMENT',
                'warning',
                'needs_human_review',
                $category,
                'procurement_document_details.payee_name',
                'No Document Draft Saved',
                'This procurement is "' . ($procurement['status'] ?? 'Awarded') . '", but confirmed payee information for BURS/DV preparation has not been saved yet.',
                'When ready to prepare BURS/DV, go to Export Procurement to enter and explicitly confirm the official payee details.'
            );
        }
        return $findings;
    }

    $payeeName = $docDetails['payee_name'] ?? null;
    $payeeAddress = $docDetails['payee_address'] ?? null;
    $payeeConfirmed = (int)($docDetails['payee_confirmed'] ?? 0) === 1;

    if (isValidationBlank($payeeName)) {
        $findings[] = createValidationFinding(
            'PAYEE_NAME_MISSING',
            $preparingDocument ? 'error' : 'warning',
            $preparingDocument ? 'definite_error' : 'needs_human_review',
            $category,
            'procurement_document_details.payee_name',
            formatRecordedDbValue($payeeName),
            'The Payee Name field in `procurement_document_details` is blank.',
            'Verify the official supplier/payee registration name and enter it manually in the Document Information form.'
        );
    }

    if (isValidationBlank($payeeAddress)) {
        $findings[] = createValidationFinding(
            'PAYEE_ADDRESS_MISSING',
            $preparingDocument ? 'error' : 'warning',
            $preparingDocument ? 'definite_error' : 'needs_human_review',
            $category,
            'procurement_document_details.payee_address',
            formatRecordedDbValue($payeeAddress),
            'The Payee Address field required by both BURS (Cell I9) and DV (Address) is blank.',
            'Enter the verified payee business or mailing address from the supplier BIR Certificate / Invoice.'
        );
    }

    if (!$payeeConfirmed) {
        $findings[] = createValidationFinding(
            'PAYEE_CONFIRMATION_PENDING',
            $preparingDocument ? 'error' : 'warning',
            $preparingDocument ? 'definite_error' : 'needs_human_review',
            $category,
            'procurement_document_details.payee_confirmed',
            '0 (Not Confirmed)',
            'Payee information has not been explicitly confirmed by CHR Personnel (`payee_confirmed = 0`).',
            'Verify Payee Name, Office, Address, and TIN against supporting documents, then check the Payee Confirmed box and save.'
        );
    }

    // Possible inconsistency needing human review: confirmed payee differs from awarded bidder company name
    if (!isValidationBlank($payeeName) && count($selectedBids) === 1) {
        $winningCompany = trim((string)($selectedBids[0]['company_name'] ?? ''));
        if ($winningCompany !== '' && strcasecmp(trim((string)$payeeName), $winningCompany) !== 0) {
            $findings[] = createValidationFinding(
                'PAYEE_DIFFERS_FROM_WINNING_BIDDER',
                'warning',
                'needs_human_review',
                $category,
                'procurement_document_details.payee_name',
                'Payee: "' . trim((string)$payeeName) . '" vs Winning Bid: "' . $winningCompany . '"',
                'The recorded Payee Name differs from the selected winning bidder\'s company name. This may be valid (e.g., registered legal name vs trade name) or a data-entry discrepancy.',
                'Verify the BIR Certificate of Registration and Notice of Award to confirm that payment is addressed to the authorized legal payee.'
            );
        }
    }

    return $findings;
}

/**
 * RULE 7: Missing BURS or DV information when preparing those documents.
 * Checks required template fields based on the active document preparation
 * context (or checks saved draft completeness in general view).
 *
 * @param array      $procurement     Master procurement row.
 * @param array|null $docDetails      Related `procurement_document_details` row or null.
 * @param string     $documentContext 'general', 'burs', 'dv', or 'combined_burs_dv'.
 * @return array List of validation findings.
 */
function checkBursAndDvPreparation($procurement, $docDetails, $documentContext) {
    $findings = [];
    $category = 'BURS/DV Preparation Completeness';

    $checkBurs = in_array($documentContext, ['burs', 'combined_burs_dv'], true)
        || ($documentContext === 'general' && is_array($docDetails));
    $checkDv = in_array($documentContext, ['dv', 'combined_burs_dv'], true)
        || ($documentContext === 'general' && is_array($docDetails));

    // When explicitly preparing BURS/DV/Combined and no draft row exists in MySQL
    if (!is_array($docDetails)) {
        if ($documentContext !== 'general') {
            $findings[] = createValidationFinding(
                'DOC_DRAFT_NOT_FOUND',
                'error',
                'definite_error',
                $category,
                'procurement_document_details',
                'No Saved Row for procurement_id=' . ($procurement['id'] ?? '?'),
                'Cannot prepare an official ' . strtoupper(str_replace('_', ' / ', $documentContext)) . ' document because no BURS/DV details have been saved in MySQL yet.',
                'Complete the BURS & DV Document Information form and click Save Document Draft before generating the final Excel workbook.'
            );
        }
        return $findings;
    }

    // Strictness: definite_error when explicitly preparing that document; needs_human_review in general overview
    $bursSeverity = in_array($documentContext, ['burs', 'combined_burs_dv'], true) ? 'error' : 'warning';
    $bursClass    = ($bursSeverity === 'error') ? 'definite_error' : 'needs_human_review';

    $dvSeverity   = in_array($documentContext, ['dv', 'combined_burs_dv'], true) ? 'error' : 'warning';
    $dvClass      = ($dvSeverity === 'error') ? 'definite_error' : 'needs_human_review';

    if ($checkBurs) {
        $requiredBurs = [
            'burs_serial_no'        => 'BURS Serial No.',
            'burs_date'             => 'BURS Date',
            'fund_cluster'          => 'Fund Cluster',
            'responsibility_center' => 'Responsibility Center',
            'particulars'           => 'Particulars',
            'mfo_pap'               => 'MFO/PAP Code',
            'uacs_object_code'      => 'UACS Object Code',
            'utilization_amount'    => 'Utilization Amount',
        ];
        $missingBurs = [];
        foreach ($requiredBurs as $col => $label) {
            if (isValidationBlank($docDetails[$col] ?? null)) {
                $missingBurs[] = $label;
            }
        }
        if (count($missingBurs) > 0) {
            $findings[] = createValidationFinding(
                'BURS_MISSING_REQUIRED_FIELDS',
                $bursSeverity,
                $bursClass,
                $category,
                'procurement_document_details (BURS fields)',
                count($missingBurs) . ' blank field(s): ' . implode(', ', $missingBurs),
                'Required BURS worksheet fields are currently blank in MySQL: ' . implode(', ', $missingBurs) . '.',
                'Obtain the official codes and details from the Budget Unit, enter them in the BURS section, and save the draft.'
            );
        }
    }

    if ($checkDv) {
        $requiredDv = [
            'dv_number'            => 'DV Number',
            'dv_date'              => 'DV Date',
            'mode_of_payment'      => 'Mode of Payment',
            'tin_or_employee_no'   => 'TIN / Employee No.',
            'ors_burs_number'      => 'ORS/BURS Number',
            'gross_payment_amount' => 'Gross Payment Amount',
            'net_amount_due'       => 'Net Amount Due',
        ];
        $missingDv = [];
        foreach ($requiredDv as $col => $label) {
            if (isValidationBlank($docDetails[$col] ?? null)) {
                $missingDv[] = $label;
            }
        }
        if (($docDetails['mode_of_payment'] ?? '') === 'Others' && isValidationBlank($docDetails['mode_of_payment_other'] ?? null)) {
            $missingDv[] = 'Specified Other Mode of Payment';
        }
        $taxApplicableVal = $docDetails['tax_applicable'] ?? null;
        if ($taxApplicableVal === null) {
            $missingDv[] = 'Tax Applicability (Yes/No)';
        } elseif ((int)$taxApplicableVal === 1) {
            if (isValidationBlank($docDetails['tax_classification'] ?? null) || $docDetails['tax_classification'] === 'Not Applicable') {
                $missingDv[] = 'Tax Classification (Non-VAT or VAT)';
            }
            if (isValidationBlank($docDetails['total_withholding_amount'] ?? null)) {
                $missingDv[] = 'Confirmed Total Withholding Tax';
            }
        }

        if (count($missingDv) > 0) {
            $findings[] = createValidationFinding(
                'DV_MISSING_REQUIRED_FIELDS',
                $dvSeverity,
                $dvClass,
                $category,
                'procurement_document_details (DV fields)',
                count($missingDv) . ' blank field(s): ' . implode(', ', $missingDv),
                'Required Disbursement Voucher (DV) fields are incomplete in MySQL: ' . implode(', ', $missingDv) . '.',
                'Confirm voucher numbers, payment mode, TIN, and Accounting Unit tax computations, then save the DV draft.'
            );
        }

        if ((int)($docDetails['amount_confirmed'] ?? 0) !== 1) {
            $findings[] = createValidationFinding(
                'DOC_AMOUNT_CONFIRMATION_PENDING',
                $dvSeverity,
                $dvClass,
                $category,
                'procurement_document_details.amount_confirmed',
                '0 (Not Confirmed)',
                'Payable and utilization amounts have not been explicitly confirmed (`amount_confirmed = 0`).',
                'Cross-check Gross Amount, Withholding Taxes, and Net Amount Due against the invoice/contract and check Amount Confirmed.'
            );
        }
    }

    if (($checkBurs || $checkDv) && (int)($docDetails['signatories_confirmed'] ?? 0) !== 1) {
        $findings[] = createValidationFinding(
            'DOC_SIGNATORIES_NOT_CONFIRMED',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.signatories_confirmed',
            '0 (Not Confirmed)',
            'Authorized signatory printed names and positions have not been marked as reviewed (`signatories_confirmed = 0`). Signatory blocks will remain blank on exported documents until confirmed.',
            'Review the authorized CHR signatory names/titles for Box A/B/C/D manually; physical wet signatures remain required on printed copies.'
        );
    }

    return $findings;
}

/**
 * RULE 8: Document amounts differing from confirmed procurement or payable amounts.
 * Reconciles BURS utilization, DV gross/net amounts, withholding tax totals,
 * accounting entry debit/credit totals, and the master procurement awarded amount.
 *
 * @param array      $procurement Master procurement row.
 * @param array|null $docDetails  Related `procurement_document_details` row or null.
 * @return array List of validation findings.
 */
function checkDocumentAmountReconciliation($procurement, $docDetails) {
    $findings = [];
    if (!is_array($docDetails)) {
        return $findings;
    }

    $category = 'Document Amount Reconciliation';

    $abc = (!isValidationBlank($procurement['abc'] ?? null) && is_numeric($procurement['abc']))
        ? (float)$procurement['abc'] : null;
    $awarded = (!isValidationBlank($procurement['awarded_amount'] ?? null) && is_numeric($procurement['awarded_amount']))
        ? (float)$procurement['awarded_amount'] : null;
    $utilization = (!isValidationBlank($docDetails['utilization_amount'] ?? null) && is_numeric($docDetails['utilization_amount']))
        ? (float)$docDetails['utilization_amount'] : null;
    $gross = (!isValidationBlank($docDetails['gross_payment_amount'] ?? null) && is_numeric($docDetails['gross_payment_amount']))
        ? (float)$docDetails['gross_payment_amount'] : null;
    $vatWithheld = (!isValidationBlank($docDetails['vat_withheld_amount'] ?? null) && is_numeric($docDetails['vat_withheld_amount']))
        ? (float)$docDetails['vat_withheld_amount'] : null;
    $ewtWithheld = (!isValidationBlank($docDetails['ewt_withheld_amount'] ?? null) && is_numeric($docDetails['ewt_withheld_amount']))
        ? (float)$docDetails['ewt_withheld_amount'] : null;
    $totalTax = (!isValidationBlank($docDetails['total_withholding_amount'] ?? null) && is_numeric($docDetails['total_withholding_amount']))
        ? (float)$docDetails['total_withholding_amount'] : null;
    $netDue = (!isValidationBlank($docDetails['net_amount_due'] ?? null) && is_numeric($docDetails['net_amount_due']))
        ? (float)$docDetails['net_amount_due'] : null;

    // 8a. BURS Utilization Amount exceeding ABC is a definite ceiling error
    if ($utilization !== null && $abc !== null && $abc > 0 && $utilization > $abc + 0.01) {
        $findings[] = createValidationFinding(
            'DOC_UTILIZATION_EXCEEDS_ABC',
            'error',
            'definite_error',
            $category,
            'procurement_document_details.utilization_amount',
            formatRecordedDbValue($utilization, true) . ' (ABC: ' . formatRecordedDbValue($abc, true) . ')',
            'BURS Utilization Amount (' . formatRecordedDbValue($utilization, true) . ') exceeds the procurement Approved Budget for the Contract (ABC: ' . formatRecordedDbValue($abc, true) . ').',
            'Verify the Purchase Order / Notice of Award and correct the BURS Utilization Amount so it does not exceed the ABC.',
            ['procurements.abc']
        );
    }

    // 8a-ii. DV Gross Payment exceeding ABC is a definite ceiling error
    if ($gross !== null && $abc !== null && $abc > 0 && $gross > $abc + 0.01) {
        $findings[] = createValidationFinding(
            'DOC_GROSS_EXCEEDS_ABC',
            'error',
            'definite_error',
            $category,
            'procurement_document_details.gross_payment_amount',
            formatRecordedDbValue($gross, true) . ' (ABC: ' . formatRecordedDbValue($abc, true) . ')',
            'DV Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ') exceeds the procurement Approved Budget for the Contract (ABC: ' . formatRecordedDbValue($abc, true) . ').',
            'Verify the supplier billing statement and Purchase Order against the authorized ABC before issuing disbursement.',
            ['procurements.abc']
        );
    }

    // 8b. BURS Utilization Amount differing from Awarded Amount needs manual review
    // (partial obligations, progress billings, or approved variation orders may differ from the contract award)
    if ($utilization !== null && $awarded !== null && abs($utilization - $awarded) > 0.01) {
        $isHigher = $utilization > $awarded;
        $findings[] = createValidationFinding(
            'DOC_UTILIZATION_DIFFERS_FROM_AWARD',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.utilization_amount',
            'BURS: ' . formatRecordedDbValue($utilization, true) . ' vs Awarded: ' . formatRecordedDbValue($awarded, true),
            $isHigher
                ? 'BURS Utilization Amount (' . formatRecordedDbValue($utilization, true) . ') is higher than the recorded Awarded Amount (' . formatRecordedDbValue($awarded, true) . '). Verify whether an approved contract adjustment applies or whether an entry error occurred.'
                : 'BURS Utilization Amount (' . formatRecordedDbValue($utilization, true) . ') is lower than the Awarded Amount (' . formatRecordedDbValue($awarded, true) . '). Confirm whether this is a partial obligation/delivery or an entry mismatch.',
            'Compare the BURS Utilization Amount against the signed Purchase Order / Contract Price and adjust manually if erroneous.',
            ['procurements.awarded_amount']
        );
    }

    // 8c. DV Gross Payment vs BURS Utilization Amount
    if ($gross !== null && $utilization !== null && $gross > $utilization + 0.01) {
        $findings[] = createValidationFinding(
            'DOC_GROSS_EXCEEDS_BURS',
            'error',
            'definite_error',
            $category,
            'procurement_document_details.gross_payment_amount',
            'DV Gross: ' . formatRecordedDbValue($gross, true) . ' vs BURS: ' . formatRecordedDbValue($utilization, true),
            'DV Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ') exceeds the obligated BURS Utilization Amount (' . formatRecordedDbValue($utilization, true) . '). Disbursement cannot exceed the obligated budget utilization.',
            'Verify the Billing Statement / Invoice and Budget Unit BURS obligation before releasing payment.',
            ['procurement_document_details.utilization_amount']
        );
    } elseif ($gross !== null && $utilization !== null && $gross < $utilization - 0.01) {
        $findings[] = createValidationFinding(
            'DOC_GROSS_LESS_THAN_BURS',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.gross_payment_amount',
            'DV Gross: ' . formatRecordedDbValue($gross, true) . ' vs BURS: ' . formatRecordedDbValue($utilization, true),
            'DV Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ') is less than the BURS Utilization Amount (' . formatRecordedDbValue($utilization, true) . '). This may indicate partial payment, liquidated damages, or a data-entry difference.',
            'Confirm with the Accounting Unit whether a partial disbursement or deduction applies and document the reason in Particulars.',
            ['procurement_document_details.utilization_amount']
        );
    }

    // 8d. DV Gross Payment differing from Awarded Amount (possible discrepancy requiring manual review;
    // does not assume every procurement is settled in a single full-contract voucher)
    if ($gross !== null && $awarded !== null && abs($gross - $awarded) > 0.01) {
        $isHigher = $gross > $awarded;
        $findings[] = createValidationFinding(
            'DOC_GROSS_DIFFERS_FROM_AWARD',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.gross_payment_amount',
            'DV Gross: ' . formatRecordedDbValue($gross, true) . ' vs Awarded: ' . formatRecordedDbValue($awarded, true),
            $isHigher
                ? 'DV Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ') is higher than the recorded Awarded Contract Price (' . formatRecordedDbValue($awarded, true) . '). Verify whether an approved amendment applies or correct the voucher amount.'
                : 'DV Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ') differs from the Awarded Contract Price (' . formatRecordedDbValue($awarded, true) . '). Confirm whether this represents a partial delivery/billing or an entry mismatch.',
            'Reconcile the supplier invoice amount against the Purchase Order and Notice of Award.',
            ['procurements.awarded_amount']
        );
    }

    // 8e. Tax component sum check (VAT/Percentage + EWT == Total Withholding)
    if ($totalTax !== null && ($vatWithheld !== null || $ewtWithheld !== null)) {
        $computedTaxSum = round(($vatWithheld ?? 0.0) + ($ewtWithheld ?? 0.0), 2);
        if (abs($totalTax - $computedTaxSum) > 0.01) {
            $findings[] = createValidationFinding(
                'DOC_TAX_TOTAL_MISMATCH',
                'error',
                'definite_error',
                $category,
                'procurement_document_details.total_withholding_amount',
                formatRecordedDbValue($totalTax, true) . ' (VAT + EWT = ' . formatRecordedDbValue($computedTaxSum, true) . ')',
                'Recorded Total Withholding Tax (' . formatRecordedDbValue($totalTax, true) . ') does not equal VAT/Percentage Tax (' . formatRecordedDbValue($vatWithheld ?? 0, true) . ') plus EWT (' . formatRecordedDbValue($ewtWithheld ?? 0, true) . ') = ' . formatRecordedDbValue($computedTaxSum, true) . '.',
                'Verify the BIR withholding tax breakdown with the Accounting Unit and update the confirmed tax amounts.',
                ['procurement_document_details.vat_withheld_amount', 'procurement_document_details.ewt_withheld_amount']
            );
        }
    }

    // 8f. Net Amount Due check:
    // - Net > Gross is always mathematically impossible (definite_error).
    // - Net != Gross - Total Withholding when Net < Expected may reflect legitimate
    //   non-tax deductions (e.g., liquidated damages or retention), so flag for manual review;
    //   when Net > Expected (exceeding Gross minus recorded taxes), flag as definite_error.
    if ($gross !== null && $netDue !== null) {
        if ($netDue > $gross + 0.01) {
            $findings[] = createValidationFinding(
                'DOC_NET_EXCEEDS_GROSS',
                'error',
                'definite_error',
                $category,
                'procurement_document_details.net_amount_due',
                'Net: ' . formatRecordedDbValue($netDue, true) . ' vs Gross: ' . formatRecordedDbValue($gross, true),
                'DV Net Amount Due (' . formatRecordedDbValue($netDue, true) . ') is greater than Gross Payment Amount (' . formatRecordedDbValue($gross, true) . ').',
                'Recompute Net Amount Due (Gross Payment minus confirmed withholding taxes) with the Accounting Unit.',
                ['procurement_document_details.gross_payment_amount']
            );
        } else {
            $taxApplicable = $docDetails['tax_applicable'] ?? null;
            $expectedDeduction = ($taxApplicable !== null && (int)$taxApplicable === 0)
                ? 0.0
                : ($totalTax !== null ? $totalTax : (($vatWithheld !== null || $ewtWithheld !== null) ? (($vatWithheld ?? 0.0) + ($ewtWithheld ?? 0.0)) : null));

            if ($expectedDeduction !== null) {
                $expectedNet = round($gross - $expectedDeduction, 2);
                if (abs($netDue - $expectedNet) > 0.01) {
                    $netHigherThanExpected = $netDue > $expectedNet + 0.01;
                    $findings[] = createValidationFinding(
                        'DOC_NET_AMOUNT_MISMATCH',
                        $netHigherThanExpected ? 'error' : 'warning',
                        $netHigherThanExpected ? 'definite_error' : 'needs_human_review',
                        $category,
                        'procurement_document_details.net_amount_due',
                        formatRecordedDbValue($netDue, true) . ' (Gross − Tax = ' . formatRecordedDbValue($expectedNet, true) . ')',
                        $netHigherThanExpected
                            ? 'DV Net Amount Due (' . formatRecordedDbValue($netDue, true) . ') exceeds Gross Payment (' . formatRecordedDbValue($gross, true) . ') minus recorded Withholding Taxes (' . formatRecordedDbValue($expectedDeduction, true) . ') = ' . formatRecordedDbValue($expectedNet, true) . '.'
                            : 'DV Net Amount Due (' . formatRecordedDbValue($netDue, true) . ') is lower than Gross Payment minus recorded Withholding Taxes (' . formatRecordedDbValue($expectedNet, true) . '). Confirm whether additional deductions (such as liquidated damages or warranty retention) apply.',
                        'Verify the voucher computation sheet with the Accounting Unit and document any additional deductions or correct Net Amount Due manually.',
                        ['procurement_document_details.gross_payment_amount', 'procurement_document_details.total_withholding_amount']
                    );
                }
            }
        }
    }

    // 8g. DV Section B Accounting Entry Debit vs Credit (Due to BIR + Cash in Bank)
    // Classified for manual review if debit exceeds BIR+Cash (since additional credit lines like
    // Liquidated Damages / Other Payables can exist on special vouchers), or definite error if credits exceed debit.
    $debit = (!isValidationBlank($docDetails['accounting_debit_amount'] ?? null) && is_numeric($docDetails['accounting_debit_amount']))
        ? (float)$docDetails['accounting_debit_amount'] : null;
    $dueToBir = (!isValidationBlank($docDetails['accounting_due_to_bir_amount'] ?? null) && is_numeric($docDetails['accounting_due_to_bir_amount']))
        ? (float)$docDetails['accounting_due_to_bir_amount'] : null;
    $cashInBank = (!isValidationBlank($docDetails['accounting_cash_in_bank_amount'] ?? null) && is_numeric($docDetails['accounting_cash_in_bank_amount']))
        ? (float)$docDetails['accounting_cash_in_bank_amount'] : null;

    if ($debit !== null && ($dueToBir !== null || $cashInBank !== null)) {
        $totalCredits = round(($dueToBir ?? 0.0) + ($cashInBank ?? 0.0), 2);
        if (abs($debit - $totalCredits) > 0.01) {
            $creditsExceedDebit = $totalCredits > $debit + 0.01;
            $findings[] = createValidationFinding(
                'DOC_ACCOUNTING_UNBALANCED',
                $creditsExceedDebit ? 'error' : 'warning',
                $creditsExceedDebit ? 'definite_error' : 'needs_human_review',
                $category,
                'procurement_document_details.accounting_debit_amount',
                'Debit: ' . formatRecordedDbValue($debit, true) . ' vs Credits (BIR + Cash): ' . formatRecordedDbValue($totalCredits, true),
                'DV Section B accounting entry shows Debit (' . formatRecordedDbValue($debit, true) . ') vs recorded Credits Due to BIR (' . formatRecordedDbValue($dueToBir ?? 0, true) . ') + Cash in Bank (' . formatRecordedDbValue($cashInBank ?? 0, true) . ') = ' . formatRecordedDbValue($totalCredits, true) . '.',
                'Reconcile the DV Section B debit and credit amounts with the Accounting Unit (and verify whether another credit account applies) before printing the voucher.',
                ['procurement_document_details.accounting_due_to_bir_amount', 'procurement_document_details.accounting_cash_in_bank_amount']
            );
        }
    }

    return $findings;
}

/**
 * RULE 9: Missing payment reference when payment is recorded as completed.
 * Checks Check/ADA reference number, payment date, and receipt reference
 * whenever the procurement status is Completed or payment/receipt fields exist.
 *
 * @param array      $procurement Master procurement row.
 * @param array|null $docDetails  Related `procurement_document_details` row or null.
 * @return array List of validation findings.
 */
function checkPaymentCompletionReference($procurement, $docDetails, $docTableAvailable = true) {
    $findings = [];
    // Only evaluate payment reference columns when the document details table/fields exist
    if (!$docTableAvailable && !is_array($docDetails)) {
        return $findings;
    }

    $category = 'Payment Completion Reference';
    $statusBucket = normalizeProcurementStatusBucket($procurement['status'] ?? '');
    $isCompletedStatus = ($statusBucket === 'completed');

    $hasCheckAdaField = !is_array($docDetails) || hasValidationField($docDetails, 'check_ada_reference_no');
    $hasPaymentDateField = !is_array($docDetails) || hasValidationField($docDetails, 'payment_date');
    $hasReceiptRefField = !is_array($docDetails) || hasValidationField($docDetails, 'receipt_reference');

    $checkAdaRef      = is_array($docDetails) ? ($docDetails['check_ada_reference_no'] ?? null) : null;
    $paymentDate      = is_array($docDetails) ? ($docDetails['payment_date'] ?? null) : null;
    $receiptReference = is_array($docDetails) ? ($docDetails['receipt_reference'] ?? null) : null;
    $receiptDate      = is_array($docDetails) ? ($docDetails['receipt_date'] ?? null) : null;
    $receiptName      = is_array($docDetails) ? ($docDetails['receipt_printed_name'] ?? null) : null;

    $hasPaymentOrReceiptRecorded = !isValidationBlank($paymentDate)
        || !isValidationBlank($receiptReference)
        || !isValidationBlank($receiptDate)
        || !isValidationBlank($receiptName);

    if ($hasCheckAdaField && ($isCompletedStatus || $hasPaymentOrReceiptRecorded) && isValidationBlank($checkAdaRef)) {
        $reasonText = $isCompletedStatus
            ? 'The procurement status is recorded as "Completed"'
            : 'Payment or payee receipt fields are recorded in DV Section E';
        $findings[] = createValidationFinding(
            'PAYMENT_MISSING_REFERENCE',
            'error',
            'definite_error',
            $category,
            'procurement_document_details.check_ada_reference_no',
            formatRecordedDbValue($checkAdaRef),
            $reasonText . ', but no Check or ADA Reference Number (`check_ada_reference_no`) is recorded.',
            'Verify the Cashier/Disbursing Officer Check or LDDAP-ADA log and record the official payment reference number.',
            ['procurements.status']
        );
    }

    if ($hasPaymentDateField && !isValidationBlank($checkAdaRef) && isValidationBlank($paymentDate)) {
        $findings[] = createValidationFinding(
            'PAYMENT_MISSING_DATE',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.payment_date',
            formatRecordedDbValue($paymentDate),
            'A Check/ADA Reference Number (' . trim((string)$checkAdaRef) . ') is recorded, but the Payment Date is blank.',
            'Verify the issue date on the Check/ADA Advice and record `payment_date` for audit completeness.',
            ['procurement_document_details.check_ada_reference_no']
        );
    }

    if ($hasReceiptRefField && $isCompletedStatus && isValidationBlank($receiptReference)) {
        $findings[] = createValidationFinding(
            'PAYMENT_MISSING_RECEIPT_REFERENCE',
            'warning',
            'needs_human_review',
            $category,
            'procurement_document_details.receipt_reference',
            formatRecordedDbValue($receiptReference),
            'The procurement is marked "Completed", but no Official Receipt No. / Supporting Document Reference is recorded in DV Section E.',
            'Obtain the supplier\'s Official Receipt or Collection Receipt number and enter it in DV Section E.',
            ['procurements.status']
        );
    }

    return $findings;
}

/**
 * RULE 10: Passed deadlines and chronological date anomalies where applicable.
 *
 * @param array      $procurement Master procurement row.
 * @param array|null $docDetails  Related `procurement_document_details` row or null.
 * @param string     $todayDate   Reference date in YYYY-MM-DD format (defaults to server today).
 * @return array List of validation findings.
 */
function checkProcurementDeadlines($procurement, $docDetails, $todayDate) {
    $findings = [];
    $category = 'Procurement Deadline & Dates';
    $statusBucket = normalizeProcurementStatusBucket($procurement['status'] ?? '');
    $deadline = $procurement['deadline'] ?? null;

    if (!isValidationBlank($deadline)) {
        if (!isValidCalendarDate($deadline)) {
            $findings[] = createValidationFinding(
                'DEADLINE_INVALID_FORMAT',
                'error',
                'definite_error',
                $category,
                'procurements.deadline',
                formatRecordedDbValue($deadline),
                'The stored deadline is not a valid YYYY-MM-DD calendar date.',
                'Edit the procurement record and enter a valid submission deadline date.'
            );
        } else {
            $cleanDeadline = substr(trim((string)$deadline), 0, 10);
            if (in_array($statusBucket, ['open', 'draft'], true) && $cleanDeadline < $todayDate) {
                $findings[] = createValidationFinding(
                    'DEADLINE_PASSED_STILL_OPEN',
                    'warning',
                    'needs_human_review',
                    $category,
                    'procurements.deadline',
                    $cleanDeadline . ' (Status: ' . ($procurement['status'] ?? 'Open') . ')',
                    'The quotation submission deadline (' . $cleanDeadline . ') has already passed as of ' . $todayDate . ', yet the procurement status is still "' . ($procurement['status'] ?? 'Open') . '".',
                    'Review submitted quotations and either advance the status to "For Evaluation" / "Under Evaluation" or document an authorized deadline extension.'
                );
            } elseif ($statusBucket === 'evaluation' && $cleanDeadline > $todayDate) {
                $findings[] = createValidationFinding(
                    'EVALUATION_BEFORE_DEADLINE',
                    'warning',
                    'needs_human_review',
                    $category,
                    'procurements.deadline',
                    $cleanDeadline . ' (Status: ' . ($procurement['status'] ?? 'For Evaluation') . ')',
                    'The procurement is already marked "' . ($procurement['status'] ?? 'For Evaluation') . '" even though the recorded submission deadline (' . $cleanDeadline . ') is still in the future (' . $todayDate . ').',
                    'Confirm whether the submission period was closed early or whether the recorded deadline date needs correction.'
                );
            }
        }
    }

    // Chronological checks between BURS, DV, and Payment dates when recorded
    if (is_array($docDetails)) {
        $bursDate = $docDetails['burs_date'] ?? null;
        $dvDate = $docDetails['dv_date'] ?? null;
        $paymentDate = $docDetails['payment_date'] ?? null;

        if (isValidCalendarDate($bursDate) && isValidCalendarDate($dvDate)) {
            $b = substr(trim((string)$bursDate), 0, 10);
            $d = substr(trim((string)$dvDate), 0, 10);
            if ($d < $b) {
                $findings[] = createValidationFinding(
                    'DV_DATE_BEFORE_BURS_DATE',
                    'warning',
                    'needs_human_review',
                    $category,
                    'procurement_document_details.dv_date',
                    'DV Date: ' . $d . ' vs BURS Date: ' . $b,
                    'The Disbursement Voucher date (' . $d . ') is earlier than the BURS date (' . $b . '). Normally budget utilization (BURS) precedes disbursement (DV).',
                    'Verify the dates on the physical BURS and DV forms with the Budget and Accounting Units.'
                );
            }
        }

        if (isValidCalendarDate($dvDate) && isValidCalendarDate($paymentDate)) {
            $d = substr(trim((string)$dvDate), 0, 10);
            $p = substr(trim((string)$paymentDate), 0, 10);
            if ($p < $d) {
                $findings[] = createValidationFinding(
                    'PAYMENT_DATE_BEFORE_DV_DATE',
                    'warning',
                    'needs_human_review',
                    $category,
                    'procurement_document_details.payment_date',
                    'Payment Date: ' . $p . ' vs DV Date: ' . $d,
                    'The recorded Payment Date (' . $p . ') is earlier than the Disbursement Voucher Date (' . $d . ').',
                    'Verify the Check/ADA issue date against the DV date and correct any transcription error.'
                );
            }
        }
    }

    return $findings;
}

/**
 * RULE 11: Conflicting or incomplete transaction information.
 * Cross-checks master procurement status, awarded amounts, selected bids,
 * BURS/DV reference numbers, payment records, and audit trail history.
 *
 * @param array      $procurement  Master procurement row.
 * @param array      $bids         All bids for this procurement.
 * @param array      $selectedBids Subset of bids marked as Selected.
 * @param array      $history      Transaction history rows for this procurement.
 * @param array|null $docDetails   Related `procurement_document_details` row or null.
 * @return array List of validation findings.
 */
function checkTransactionConsistency($procurement, $bids, $selectedBids, $history, $docDetails) {
    $findings = [];
    $category = 'Transaction Consistency';
    $statusBucket = normalizeProcurementStatusBucket($procurement['status'] ?? '');
    $awardedPresent = !isValidationBlank($procurement['awarded_amount'] ?? null) && is_numeric($procurement['awarded_amount']);

    $postAwardStatuses = ['awarded', 'in_progress', 'completed'];
    $preAwardStatuses  = ['draft', 'open', 'evaluation'];

    // 11a. Post-award status without recorded awarded amount
    if (in_array($statusBucket, $postAwardStatuses, true) && !$awardedPresent) {
        $findings[] = createValidationFinding(
            'TXN_AWARDED_MISSING_AMOUNT',
            'error',
            'definite_error',
            $category,
            'procurements.awarded_amount',
            'NULL (Status: ' . ($procurement['status'] ?? '') . ')',
            'The procurement status is "' . ($procurement['status'] ?? '') . '", but `awarded_amount` is NULL.',
            'Review the Notice of Award and winning bid, then manually record the confirmed Awarded Amount.'
        );
    }

    // 11b. Post-award status with no Selected bid in `bids`
    if (in_array($statusBucket, $postAwardStatuses, true) && count($selectedBids) === 0) {
        $findings[] = createValidationFinding(
            'TXN_AWARDED_NO_SELECTED_BID',
            'warning',
            'needs_human_review',
            $category,
            'bids.status',
            count($bids) . ' total bid(s), 0 marked Selected',
            'The procurement status is "' . ($procurement['status'] ?? '') . '", but no supplier quotation in `bids` is marked as "Selected".',
            'Verify whether the contract was awarded outside the bid table or select the winning quotation in Bids Evaluation.'
        );
    }

    // 11c. Multiple bids simultaneously marked as Selected
    if (count($selectedBids) > 1) {
        $companies = array_map(function ($b) {
            return $b['company_name'] ?? ('Bid #' . ($b['id'] ?? '?'));
        }, $selectedBids);
        $findings[] = createValidationFinding(
            'TXN_MULTIPLE_SELECTED_BIDS',
            'error',
            'definite_error',
            $category,
            'bids.status',
            count($selectedBids) . ' Selected bids: ' . implode(', ', $companies),
            'Multiple supplier quotations are simultaneously marked as "Selected" for a single procurement contract.',
            'Check the BAC Resolution and ensure only the single authorized winning bid is marked as Selected.'
        );
    }

    // 11d. Awarded amount stored while status is still pre-award (Open / Draft / For Evaluation)
    if (in_array($statusBucket, $preAwardStatuses, true) && $awardedPresent) {
        $findings[] = createValidationFinding(
            'TXN_AWARD_AMOUNT_ON_PREAWARD_STATUS',
            'error',
            'definite_error',
            $category,
            'procurements.status',
            'Status: "' . ($procurement['status'] ?? '') . '" with Awarded Amount ' . formatRecordedDbValue($procurement['awarded_amount'], true),
            'An Awarded Amount is recorded in `procurements`, yet the status is still "' . ($procurement['status'] ?? '') . '".',
            'Confirm whether the contract has been formally awarded (update status to "Awarded") or whether the awarded amount was entered prematurely.'
        );
    }

    // 11e. Selected bid price disagrees with `procurements.awarded_amount`
    if (count($selectedBids) === 1 && $awardedPresent && is_numeric($selectedBids[0]['bid_amount'] ?? null)) {
        $selectedPrice = round((float)$selectedBids[0]['bid_amount'], 2);
        $awardedPrice  = round((float)$procurement['awarded_amount'], 2);
        if (abs($selectedPrice - $awardedPrice) > 0.01) {
            $findings[] = createValidationFinding(
                'TXN_SELECTED_BID_AMOUNT_MISMATCH',
                'error',
                'definite_error',
                $category,
                'procurements.awarded_amount',
                'Procurement Awarded: ' . formatRecordedDbValue($awardedPrice, true) . ' vs Selected Bid: ' . formatRecordedDbValue($selectedPrice, true),
                'The stored `procurements.awarded_amount` (' . formatRecordedDbValue($awardedPrice, true) . ') does not match the selected winning bid price (' . formatRecordedDbValue($selectedPrice, true) . ' from "' . ($selectedBids[0]['company_name'] ?? 'Unknown') . '").',
                'Compare the Notice of Award against the winning quotation and reconcile the discrepancy manually.'
            );
        }
    }

    // 11f. Cross-check BURS Serial No. vs DV ORS/BURS Reference No.
    if (is_array($docDetails)) {
        $bursSerial = trim((string)($docDetails['burs_serial_no'] ?? ''));
        $dvOrsBurs  = trim((string)($docDetails['ors_burs_number'] ?? ''));
        if ($bursSerial !== '' && $dvOrsBurs !== '' && strcasecmp($bursSerial, $dvOrsBurs) !== 0) {
            $findings[] = createValidationFinding(
                'TXN_DV_BURS_NUMBER_MISMATCH',
                'warning',
                'needs_human_review',
                $category,
                'procurement_document_details.ors_burs_number',
                'DV ORS/BURS: "' . $dvOrsBurs . '" vs BURS Serial: "' . $bursSerial . '"',
                'The ORS/BURS Number recorded on the DV ("' . $dvOrsBurs . '") does not match the BURS Serial Number ("' . $bursSerial . '").',
                'Verify the official BURS serial number issued by the Budget Unit so both worksheets reference the exact same obligation number.'
            );
        }

        // 11g. Payment recorded while procurement is still pre-award or cancelled
        $hasPaymentRefOrDate = !isValidationBlank($docDetails['check_ada_reference_no'] ?? null)
            || !isValidationBlank($docDetails['payment_date'] ?? null);
        if ($hasPaymentRefOrDate && in_array($statusBucket, ['draft', 'open', 'evaluation', 'cancelled'], true)) {
            $findings[] = createValidationFinding(
                'TXN_PAYMENT_ON_NON_AWARDED_STATUS',
                'error',
                'definite_error',
                $category,
                'procurement_document_details.check_ada_reference_no',
                'Status: "' . ($procurement['status'] ?? '') . '" with Check/ADA Ref: ' . formatRecordedDbValue($docDetails['check_ada_reference_no'] ?? null),
                'Payment information (Check/ADA Reference or Payment Date) is recorded even though the procurement status is "' . ($procurement['status'] ?? '') . '".',
                'Audit the disbursement records immediately and verify both the procurement status and DV Section E entries.'
            );
        }
    }

    // 11h. Cancelled procurement carrying awarded financial amounts
    if ($statusBucket === 'cancelled' && $awardedPresent) {
        $findings[] = createValidationFinding(
            'TXN_CANCELLED_WITH_AWARD_AMOUNT',
            'warning',
            'needs_human_review',
            $category,
            'procurements.status',
            'Status: Cancelled; Awarded Amount: ' . formatRecordedDbValue($procurement['awarded_amount'], true),
            'This procurement is marked "Cancelled" yet still carries a recorded Awarded Amount (' . formatRecordedDbValue($procurement['awarded_amount'], true) . ').',
            'Verify whether the cancellation occurred post-award (contract termination) and document the BAC/Legal remarks in Transaction History.'
        );
    }

    // 11i. Missing audit trail entries in `transaction_history`
    if (count($history) === 0) {
        $findings[] = createValidationFinding(
            'TXN_MISSING_AUDIT_HISTORY',
            'warning',
            'needs_human_review',
            $category,
            'transaction_history',
            '0 history records',
            'No audit trail entries exist in `transaction_history` for this procurement.',
            'Confirm how this record was inserted into MySQL and document a status/audit remark so a clear chronological audit trail exists.'
        );
    }

    return $findings;
}

/**
 * Orchestrates all 11 deterministic rule-based validation checks on real
 * MySQL data for a single procurement and produces the structured report.
 *
 * @param array      $procurement           Master row from `procurements`.
 * @param array      $bids                  Rows from `bids` for this procurement.
 * @param array      $history               Rows from `transaction_history` for this procurement.
 * @param array|null $docDetails            Row from `procurement_document_details` or null.
 * @param bool       $docTableAvailable     Whether `procurement_document_details` table exists.
 * @param string     $documentContext       'general', 'burs', 'dv', or 'combined_burs_dv'.
 * @param string|null $todayDate            Optional YYYY-MM-DD date override (defaults to current date).
 * @return array Structured Automated Validation report.
 */
function runProcurementValidation(
    $procurement,
    $bids,
    $history,
    $docDetails = null,
    $docTableAvailable = true,
    $documentContext = 'general',
    $todayDate = null
) {
    $context = normalizeValidationContext($documentContext);
    $referenceDate = ($todayDate !== null && isValidCalendarDate($todayDate))
        ? substr($todayDate, 0, 10)
        : date('Y-m-d');

    $selectedBids = [];
    foreach ($bids as $bid) {
        $bidStatus = strtolower(trim((string)($bid['status'] ?? '')));
        if ($bidStatus === 'selected' || $bidStatus === 'selected / awarded') {
            $selectedBids[] = $bid;
        }
    }

    $findings = array_merge(
        checkRequiredProcurementInfo($procurement),
        checkMonetaryAmounts($procurement, $bids, $docDetails),
        checkAwardedAgainstAbc($procurement, $bids),
        checkStoredSavingsConsistency($procurement),
        checkBudgetSource($procurement),
        checkConfirmedPayeeInfo($procurement, $docDetails, $selectedBids, $context),
        checkBursAndDvPreparation($procurement, $docDetails, $context),
        checkDocumentAmountReconciliation($procurement, $docDetails),
        checkPaymentCompletionReference($procurement, $docDetails, $docTableAvailable),
        checkProcurementDeadlines($procurement, $docDetails, $referenceDate),
        checkTransactionConsistency($procurement, $bids, $selectedBids, $history, $docDetails)
    );

    if (!$docTableAvailable) {
        $findings[] = createValidationFinding(
            'SYSTEM_DOC_DETAILS_TABLE_MISSING',
            'warning',
            'needs_human_review',
            'BURS/DV Preparation Completeness',
            'procurement_document_details',
            'Table not migrated',
            'The `procurement_document_details` table was not found in MySQL, so BURS/DV document checks could not be evaluated.',
            'Run database/migrations/001_document_details.sql in MySQL to enable BURS/DV storage and validation.'
        );
    }

    $definiteErrorCount = 0;
    $humanReviewCount = 0;
    foreach ($findings as $item) {
        if ($item['classification'] === 'definite_error' || $item['severity'] === 'error') {
            $definiteErrorCount++;
        } else {
            $humanReviewCount++;
        }
    }

    // Sort definite errors before human-review warnings for immediate operator clarity
    usort($findings, function ($a, $b) {
        $rankA = ($a['classification'] === 'definite_error') ? 0 : 1;
        $rankB = ($b['classification'] === 'definite_error') ? 0 : 1;
        return $rankA <=> $rankB;
    });

    if ($definiteErrorCount > 0) {
        $validationStatus = 'errors_found';
    } elseif ($humanReviewCount > 0) {
        $validationStatus = 'needs_review';
    } else {
        $validationStatus = 'passed';
    }

    return [
        'module_type'         => 'automated_validation',
        'module_label'        => 'Automated Validation (Deterministic Rule Engine — Not Artificial Intelligence)',
        'is_ai_generated'     => false,
        'procurement_id'      => (int)($procurement['id'] ?? 0),
        'reference_no'        => (string)($procurement['reference_no'] ?? ''),
        'procurement_title'   => (string)($procurement['title'] ?? ''),
        'procurement_status'  => (string)($procurement['status'] ?? ''),
        'document_context'    => $context,
        'validated_at'        => date('Y-m-d H:i:s'),
        'validation_status'   => $validationStatus,
        'summary'             => [
            'total_findings'                   => count($findings),
            'definite_error_count'             => $definiteErrorCount,
            'human_review_count'               => $humanReviewCount,
            'has_document_details'             => is_array($docDetails),
            'document_details_table_available' => (bool)$docTableAvailable,
            'bids_evaluated'                   => count($bids),
            'history_entries_evaluated'        => count($history),
        ],
        'financial_scope_note' => 'ABC minus Awarded Amount measures realized procurement savings for this single contract only — it is NOT the remaining balance of a fund allocation. Remaining fund allocation balances are not calculated because no authoritative budget-allocation ledger and approved deduction rules exist in this schema.',
        'findings'            => $findings,
    ];
}
