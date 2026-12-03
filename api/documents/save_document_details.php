<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/save_document_details.php
 * =============================================================================
 *
 * PURPOSE:
 * Inserts or updates the draft BURS and DV document details for an existing
 * procurement record in `procurement_document_details`.
 *
 * ENDPOINT:
 * POST /api/documents/save_document_details.php
 *
 * PROTOTYPE LIMITATION:
 * Enforces one draft BURS and one draft DV per procurement record using
 * `UNIQUE (procurement_id)`. Authentication is temporarily excluded in this
 * local demonstration prototype.
 *
 * ACTIVE SOURCE TABLE:
 * Writes exclusively to `procurement_document_details` (created by
 * `database/migrations/001_document_details.sql`), which supersedes the
 * deprecated legacy `procurement_vouchers` table.
 *
 * SAFETY & BUSINESS RULES:
 * - Allows incomplete drafts to be saved (optional fields are stored as NULL).
 * - Never invents official accounting codes, payment references, tax values,
 *   or signatory information when omitted.
 * - Never creates electronic signatures or automatically certifies/approves
 *   documents or modifies official procurement status.
 * - Preserves leading zeroes in VARCHAR serial numbers, TINs, UACS codes,
 *   MFO/PAP codes, and payment references.
 * - Uses MySQLi prepared statements and strict server-side input validation.
 * - Logs draft creation/update into `transaction_history` via audit helper.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/audit.php';

// Accept POST requests only
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST.', null, 405);
}

// Enforce CHR Personnel role and CSRF token before modifying BURS/DV drafts
requireRole(CHR_ROLE_PERSONNEL);
requireCsrfToken();

/**
 * Checks whether the `procurement_document_details` migration table exists.
 *
 * @param mysqli $conn Active MySQLi connection.
 * @return bool True if the table exists.
 */
function documentDetailsTableExists($conn) {
    $stmt = $conn->prepare('
        SELECT COUNT(*) AS table_count
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = ?
    ');
    if (!$stmt) {
        return false;
    }

    $tableName = 'procurement_document_details';
    $stmt->bind_param('s', $tableName);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row && ((int)$row['table_count'] > 0);
}

/**
 * Normalizes an optional VARCHAR/TEXT input while preserving leading zeroes.
 * Returns null if blank; records a validation error if length exceeds $maxLen.
 *
 * @param array  $data       Decoded JSON request body.
 * @param string $key        Field name.
 * @param int    $maxLen     Maximum allowed character length.
 * @param string $label      Human-readable label for validation errors.
 * @param array  &$errors    Error list collected by reference.
 * @return string|null Trimmed string or null when empty.
 */
function parseOptionalString($data, $key, $maxLen, $label, &$errors) {
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return null;
    }
    if (is_array($data[$key]) || is_object($data[$key])) {
        $errors[$key] = "$label must be a text value.";
        return null;
    }

    $value = trim((string)$data[$key]);
    if ($value === '') {
        return null;
    }

    $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    if ($length > $maxLen) {
        $errors[$key] = "$label must not exceed $maxLen characters.";
        return null;
    }

    return $value;
}

/**
 * Validates an optional DATE input in strict YYYY-MM-DD format.
 *
 * @param array  $data    Decoded JSON request body.
 * @param string $key     Field name.
 * @param string $label   Human-readable label.
 * @param array  &$errors Error list collected by reference.
 * @return string|null Valid YYYY-MM-DD date string or null when empty.
 */
function parseOptionalDate($data, $key, $label, &$errors) {
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return null;
    }
    $raw = trim((string)$data[$key]);
    if ($raw === '') {
        return null;
    }

    $dt = DateTime::createFromFormat('Y-m-d', $raw);
    if (!$dt || $dt->format('Y-m-d') !== $raw) {
        $errors[$key] = "$label must be a valid date in YYYY-MM-DD format.";
        return null;
    }

    return $raw;
}

/**
 * Validates an optional non-negative monetary DECIMAL(14,2) input.
 * Returns formatted string (e.g., "142500.00") or null when blank so MySQL
 * stores exact decimal precision without fabricating zeroes.
 *
 * @param array  $data    Decoded JSON request body.
 * @param string $key     Field name.
 * @param string $label   Human-readable label.
 * @param array  &$errors Error list collected by reference.
 * @return string|null Decimal string rounded to 2 decimal places, or null.
 */
function parseOptionalDecimal($data, $key, $label, &$errors) {
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return null;
    }

    $raw = trim((string)$data[$key]);
    if ($raw === '') {
        return null;
    }

    // Reject commas or non-numeric garbage cleanly
    if (!is_numeric($raw)) {
        $errors[$key] = "$label must be a valid numeric amount.";
        return null;
    }

    $num = (float)$raw;
    if (!is_finite($num) || $num < 0 || $num > 999999999999.99) {
        $errors[$key] = "$label must be between 0.00 and 999,999,999,999.99.";
        return null;
    }

    return number_format($num, 2, '.', '');
}

/**
 * Parses a tri-state boolean field (null = undecided, 0 = false, 1 = true).
 *
 * @param array  $data    Decoded JSON request body.
 * @param string $key     Field name.
 * @param string $label   Human-readable label.
 * @param array  &$errors Error list collected by reference.
 * @return int|null 1, 0, or null.
 */
function parseNullableBoolInt($data, $key, $label, &$errors) {
    if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
        return null;
    }

    $val = $data[$key];
    if ($val === true || $val === 1 || $val === '1' || $val === 'true') {
        return 1;
    }
    if ($val === false || $val === 0 || $val === '0' || $val === 'false') {
        return 0;
    }

    $errors[$key] = "$label must be true, false, or empty.";
    return null;
}

/**
 * Parses a confirmation checkbox boolean into 0 or 1.
 *
 * @param array  $data Decoded JSON request body.
 * @param string $key  Field name.
 * @return int 1 if truthy, 0 otherwise.
 */
function parseBoolInt($data, $key) {
    if (!array_key_exists($key, $data)) {
        return 0;
    }
    $val = $data[$key];
    return ($val === true || $val === 1 || $val === '1' || $val === 'true') ? 1 : 0;
}

/**
 * Validates and sanitizes the complete BURS/DV draft payload.
 * Incomplete drafts are explicitly permitted so CHR Personnel can save work in
 * progress and complete missing fields prior to final document generation.
 *
 * @param array $input Raw decoded JSON payload.
 * @return array Validated field map ready for MySQLi binding.
 */
function validateDocumentDetailsInput($input) {
    $errors = [];

    $procurementId = filter_var($input['procurement_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$procurementId || $procurementId <= 0) {
        $errors['procurement_id'] = 'A valid procurement_id is required.';
    }

    $allowedModesOfPayment = ['MDS Check', 'Commercial Check', 'ADA', 'Others'];
    $allowedTaxClasses     = ['Not Applicable', 'Non-VAT', 'VAT'];

    $modeOfPayment = parseOptionalString($input, 'mode_of_payment', 40, 'Mode of Payment', $errors);
    if ($modeOfPayment !== null && !in_array($modeOfPayment, $allowedModesOfPayment, true)) {
        $errors['mode_of_payment'] = 'Mode of Payment must be MDS Check, Commercial Check, ADA, or Others.';
    }

    $taxApplicable     = parseNullableBoolInt($input, 'tax_applicable', 'Tax Applicability', $errors);
    $taxClassification = parseOptionalString($input, 'tax_classification', 30, 'Tax Classification', $errors);
    if ($taxClassification !== null && !in_array($taxClassification, $allowedTaxClasses, true)) {
        $errors['tax_classification'] = 'Tax Classification must be Not Applicable, Non-VAT, or VAT.';
    }

    $fields = [
        'procurement_id'                 => (int)$procurementId,
        // 1. BURS Information
        'burs_serial_no'                 => parseOptionalString($input, 'burs_serial_no', 60, 'BURS Serial No.', $errors),
        'burs_date'                      => parseOptionalDate($input, 'burs_date', 'BURS Date', $errors),
        'fund_cluster'                   => parseOptionalString($input, 'fund_cluster', 60, 'Fund Cluster', $errors),
        'payee_name'                     => parseOptionalString($input, 'payee_name', 180, 'Payee Name', $errors),
        'payee_office'                   => parseOptionalString($input, 'payee_office', 180, 'Payee Office', $errors),
        'payee_address'                  => parseOptionalString($input, 'payee_address', 255, 'Payee Address', $errors),
        'responsibility_center'          => parseOptionalString($input, 'responsibility_center', 120, 'Responsibility Center', $errors),
        'particulars'                    => parseOptionalString($input, 'particulars', 4000, 'Particulars', $errors),
        'mfo_pap'                        => parseOptionalString($input, 'mfo_pap', 120, 'MFO/PAP', $errors),
        'uacs_object_code'               => parseOptionalString($input, 'uacs_object_code', 80, 'UACS Object Code', $errors),
        'utilization_amount'             => parseOptionalDecimal($input, 'utilization_amount', 'Utilization Amount', $errors),
        // 2. DV Core Information
        'dv_number'                      => parseOptionalString($input, 'dv_number', 60, 'DV Number', $errors),
        'dv_date'                        => parseOptionalDate($input, 'dv_date', 'DV Date', $errors),
        'mode_of_payment'                => $modeOfPayment,
        'mode_of_payment_other'          => $modeOfPayment === 'Others'
            ? parseOptionalString($input, 'mode_of_payment_other', 120, 'Other Mode of Payment', $errors)
            : null,
        'tin_or_employee_no'             => parseOptionalString($input, 'tin_or_employee_no', 60, 'TIN / Employee No.', $errors),
        'ors_burs_number'                => parseOptionalString($input, 'ors_burs_number', 60, 'ORS/BURS No.', $errors),
        'gross_payment_amount'           => parseOptionalDecimal($input, 'gross_payment_amount', 'Gross Payment Amount', $errors),
        // 3. Tax & Confirmed Withholding
        'tax_applicable'                 => $taxApplicable,
        'tax_classification'             => $taxClassification,
        'tax_base_amount'                => parseOptionalDecimal($input, 'tax_base_amount', 'Tax Base Amount', $errors),
        'vat_withheld_amount'            => parseOptionalDecimal($input, 'vat_withheld_amount', 'Confirmed VAT Withheld', $errors),
        'ewt_withheld_amount'            => parseOptionalDecimal($input, 'ewt_withheld_amount', 'Confirmed EWT Withheld', $errors),
        'total_withholding_amount'       => parseOptionalDecimal($input, 'total_withholding_amount', 'Total Withholding Amount', $errors),
        'net_amount_due'                 => parseOptionalDecimal($input, 'net_amount_due', 'Net Amount Due', $errors),
        // 4. Accounting Entry (Section B)
        'accounting_account_title'       => parseOptionalString($input, 'accounting_account_title', 180, 'Account Title', $errors),
        'accounting_uacs_code'           => parseOptionalString($input, 'accounting_uacs_code', 80, 'Accounting UACS Code', $errors),
        'accounting_debit_amount'        => parseOptionalDecimal($input, 'accounting_debit_amount', 'Accounting Debit Amount', $errors),
        'accounting_due_to_bir_amount'   => parseOptionalDecimal($input, 'accounting_due_to_bir_amount', 'Due to BIR Amount', $errors),
        'accounting_cash_in_bank_amount' => parseOptionalDecimal($input, 'accounting_cash_in_bank_amount', 'Cash in Bank Amount', $errors),
        'jev_number'                     => parseOptionalString($input, 'jev_number', 60, 'JEV Number', $errors),
        'accounting_notes'               => parseOptionalString($input, 'accounting_notes', 2000, 'Accounting Notes', $errors),
        // 5. Payment & Receipt (Section E)
        'check_ada_reference_no'         => parseOptionalString($input, 'check_ada_reference_no', 100, 'Check / ADA Reference No.', $errors),
        'payment_date'                   => parseOptionalDate($input, 'payment_date', 'Payment Date', $errors),
        'bank_name_account_no'           => parseOptionalString($input, 'bank_name_account_no', 180, 'Bank Name & Account Number', $errors),
        'receipt_reference'              => parseOptionalString($input, 'receipt_reference', 180, 'Receipt Reference', $errors),
        'receipt_date'                   => parseOptionalDate($input, 'receipt_date', 'Receipt Date', $errors),
        'receipt_printed_name'           => parseOptionalString($input, 'receipt_printed_name', 180, 'Receipt Printed Name', $errors),
        // 6. Authorized Signatory Information (Printed names/positions only; never e-signatures)
        'burs_cert_a_name'               => parseOptionalString($input, 'burs_cert_a_name', 150, 'BURS Box A Printed Name', $errors),
        'burs_cert_a_position'           => parseOptionalString($input, 'burs_cert_a_position', 150, 'BURS Box A Position', $errors),
        'burs_cert_b_name'               => parseOptionalString($input, 'burs_cert_b_name', 150, 'BURS Box B Printed Name', $errors),
        'burs_cert_b_position'           => parseOptionalString($input, 'burs_cert_b_position', 150, 'BURS Box B Position', $errors),
        'dv_supervisor_name'             => parseOptionalString($input, 'dv_supervisor_name', 150, 'DV Box A Supervisor Name', $errors),
        'dv_supervisor_position'         => parseOptionalString($input, 'dv_supervisor_position', 150, 'DV Box A Supervisor Position', $errors),
        'dv_accounting_cert_name'        => parseOptionalString($input, 'dv_accounting_cert_name', 150, 'DV Box C Accounting Unit Name', $errors),
        'dv_accounting_cert_position'    => parseOptionalString($input, 'dv_accounting_cert_position', 150, 'DV Box C Accounting Unit Position', $errors),
        'dv_approver_name'               => parseOptionalString($input, 'dv_approver_name', 150, 'DV Box D Approving Officer Name', $errors),
        'dv_approver_position'           => parseOptionalString($input, 'dv_approver_position', 150, 'DV Box D Approving Officer Position', $errors),
        // 7. Confirmation Flags
        'payee_confirmed'                => parseBoolInt($input, 'payee_confirmed'),
        'amount_confirmed'               => parseBoolInt($input, 'amount_confirmed'),
        'signatories_confirmed'          => parseBoolInt($input, 'signatories_confirmed'),
    ];

    // Cross-field financial consistency check when both gross and net are provided
    if (
        $fields['gross_payment_amount'] !== null &&
        $fields['net_amount_due'] !== null &&
        (float)$fields['net_amount_due'] > (float)$fields['gross_payment_amount']
    ) {
        $errors['net_amount_due'] = 'Net Amount Due cannot exceed Gross Payment Amount.';
    }

    if (!empty($errors)) {
        sendError('Please correct the highlighted document field errors.', ['errors' => $errors], 422);
    }

    return $fields;
}

// 1. Parse and validate JSON input
$rawInput = getJsonInput();
$fields   = validateDocumentDetailsInput($rawInput);

// 2. Establish MySQLi connection
$conn = getDbConnection();

// 3. Ensure migration table exists
if (!documentDetailsTableExists($conn)) {
    sendError(
        'The procurement_document_details table was not found. Please run database/migrations/001_document_details.sql first.',
        ['migration_required' => 'database/migrations/001_document_details.sql'],
        500
    );
}

// 4. Verify master procurement exists before saving child document details
$checkProcStmt = $conn->prepare('SELECT id, reference_no FROM procurements WHERE id = ? LIMIT 1');
if (!$checkProcStmt) {
    sendError('Database error while verifying procurement record.', null, 500);
}
$checkProcStmt->bind_param('i', $fields['procurement_id']);
$checkProcStmt->execute();
$procResult  = $checkProcStmt->get_result();
$procurement = $procResult ? $procResult->fetch_assoc() : null;
$checkProcStmt->close();

if (!$procurement) {
    sendError('Cannot save document details: procurement record was not found.', null, 404);
}

// 5. Check whether a draft already exists for this procurement (1 draft BURS + 1 draft DV per procurement)
$checkDraftStmt = $conn->prepare('SELECT id FROM procurement_document_details WHERE procurement_id = ? LIMIT 1');
if (!$checkDraftStmt) {
    sendError('Database error while checking existing document draft.', null, 500);
}
$checkDraftStmt->bind_param('i', $fields['procurement_id']);
$checkDraftStmt->execute();
$draftResult   = $checkDraftStmt->get_result();
$existingDraft = $draftResult ? $draftResult->fetch_assoc() : null;
$checkDraftStmt->close();

// 6. Save via prepared INSERT or UPDATE
if ($existingDraft) {
    $sql = '
        UPDATE procurement_document_details
        SET
            burs_serial_no = ?,
            burs_date = ?,
            fund_cluster = ?,
            payee_name = ?,
            payee_office = ?,
            payee_address = ?,
            responsibility_center = ?,
            particulars = ?,
            mfo_pap = ?,
            uacs_object_code = ?,
            utilization_amount = ?,
            dv_number = ?,
            dv_date = ?,
            mode_of_payment = ?,
            mode_of_payment_other = ?,
            tin_or_employee_no = ?,
            ors_burs_number = ?,
            gross_payment_amount = ?,
            tax_applicable = ?,
            tax_classification = ?,
            tax_base_amount = ?,
            vat_withheld_amount = ?,
            ewt_withheld_amount = ?,
            total_withholding_amount = ?,
            net_amount_due = ?,
            accounting_account_title = ?,
            accounting_uacs_code = ?,
            accounting_debit_amount = ?,
            accounting_due_to_bir_amount = ?,
            accounting_cash_in_bank_amount = ?,
            jev_number = ?,
            accounting_notes = ?,
            check_ada_reference_no = ?,
            payment_date = ?,
            bank_name_account_no = ?,
            receipt_reference = ?,
            receipt_date = ?,
            receipt_printed_name = ?,
            burs_cert_a_name = ?,
            burs_cert_a_position = ?,
            burs_cert_b_name = ?,
            burs_cert_b_position = ?,
            dv_supervisor_name = ?,
            dv_supervisor_position = ?,
            dv_accounting_cert_name = ?,
            dv_accounting_cert_position = ?,
            dv_approver_name = ?,
            dv_approver_position = ?,
            payee_confirmed = ?,
            amount_confirmed = ?,
            signatories_confirmed = ?,
            updated_at = NOW()
        WHERE procurement_id = ?
    ';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('Prepare failed in save_document_details (UPDATE): ' . $conn->error);
        sendError('Failed to prepare document details update statement.', null, 500);
    }

    // 52 parameters: 18 strings, 1 int (tax_applicable), 29 strings, 3 ints (confirmations), 1 int (procurement_id)
    $types = 'ssssssssssssssssss' . 'i' . 'sssssssssssssssssssssssssssss' . 'iiii';
    $stmt->bind_param(
        $types,
        $fields['burs_serial_no'],
        $fields['burs_date'],
        $fields['fund_cluster'],
        $fields['payee_name'],
        $fields['payee_office'],
        $fields['payee_address'],
        $fields['responsibility_center'],
        $fields['particulars'],
        $fields['mfo_pap'],
        $fields['uacs_object_code'],
        $fields['utilization_amount'],
        $fields['dv_number'],
        $fields['dv_date'],
        $fields['mode_of_payment'],
        $fields['mode_of_payment_other'],
        $fields['tin_or_employee_no'],
        $fields['ors_burs_number'],
        $fields['gross_payment_amount'],
        $fields['tax_applicable'],
        $fields['tax_classification'],
        $fields['tax_base_amount'],
        $fields['vat_withheld_amount'],
        $fields['ewt_withheld_amount'],
        $fields['total_withholding_amount'],
        $fields['net_amount_due'],
        $fields['accounting_account_title'],
        $fields['accounting_uacs_code'],
        $fields['accounting_debit_amount'],
        $fields['accounting_due_to_bir_amount'],
        $fields['accounting_cash_in_bank_amount'],
        $fields['jev_number'],
        $fields['accounting_notes'],
        $fields['check_ada_reference_no'],
        $fields['payment_date'],
        $fields['bank_name_account_no'],
        $fields['receipt_reference'],
        $fields['receipt_date'],
        $fields['receipt_printed_name'],
        $fields['burs_cert_a_name'],
        $fields['burs_cert_a_position'],
        $fields['burs_cert_b_name'],
        $fields['burs_cert_b_position'],
        $fields['dv_supervisor_name'],
        $fields['dv_supervisor_position'],
        $fields['dv_accounting_cert_name'],
        $fields['dv_accounting_cert_position'],
        $fields['dv_approver_name'],
        $fields['dv_approver_position'],
        $fields['payee_confirmed'],
        $fields['amount_confirmed'],
        $fields['signatories_confirmed'],
        $fields['procurement_id']
    );

    if (!$stmt->execute()) {
        error_log('Execute failed in save_document_details (UPDATE): ' . $stmt->error);
        $stmt->close();
        sendError('Failed to update document details draft in MySQL.', null, 500);
    }
    $stmt->close();

    $actionLabel = 'Document Draft Updated';
    $actionVerb  = 'updated';
} else {
    $sql = '
        INSERT INTO procurement_document_details (
            procurement_id,
            burs_serial_no,
            burs_date,
            fund_cluster,
            payee_name,
            payee_office,
            payee_address,
            responsibility_center,
            particulars,
            mfo_pap,
            uacs_object_code,
            utilization_amount,
            dv_number,
            dv_date,
            mode_of_payment,
            mode_of_payment_other,
            tin_or_employee_no,
            ors_burs_number,
            gross_payment_amount,
            tax_applicable,
            tax_classification,
            tax_base_amount,
            vat_withheld_amount,
            ewt_withheld_amount,
            total_withholding_amount,
            net_amount_due,
            accounting_account_title,
            accounting_uacs_code,
            accounting_debit_amount,
            accounting_due_to_bir_amount,
            accounting_cash_in_bank_amount,
            jev_number,
            accounting_notes,
            check_ada_reference_no,
            payment_date,
            bank_name_account_no,
            receipt_reference,
            receipt_date,
            receipt_printed_name,
            burs_cert_a_name,
            burs_cert_a_position,
            burs_cert_b_name,
            burs_cert_b_position,
            dv_supervisor_name,
            dv_supervisor_position,
            dv_accounting_cert_name,
            dv_accounting_cert_position,
            dv_approver_name,
            dv_approver_position,
            payee_confirmed,
            amount_confirmed,
            signatories_confirmed
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?
        )
    ';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('Prepare failed in save_document_details (INSERT): ' . $conn->error);
        sendError('Failed to prepare document details insert statement.', null, 500);
    }

    // 52 parameters: 1 int (procurement_id), 18 strings, 1 int (tax_applicable), 29 strings, 3 ints (confirmations)
    $types = 'i' . 'ssssssssssssssssss' . 'i' . 'sssssssssssssssssssssssssssss' . 'iii';
    $stmt->bind_param(
        $types,
        $fields['procurement_id'],
        $fields['burs_serial_no'],
        $fields['burs_date'],
        $fields['fund_cluster'],
        $fields['payee_name'],
        $fields['payee_office'],
        $fields['payee_address'],
        $fields['responsibility_center'],
        $fields['particulars'],
        $fields['mfo_pap'],
        $fields['uacs_object_code'],
        $fields['utilization_amount'],
        $fields['dv_number'],
        $fields['dv_date'],
        $fields['mode_of_payment'],
        $fields['mode_of_payment_other'],
        $fields['tin_or_employee_no'],
        $fields['ors_burs_number'],
        $fields['gross_payment_amount'],
        $fields['tax_applicable'],
        $fields['tax_classification'],
        $fields['tax_base_amount'],
        $fields['vat_withheld_amount'],
        $fields['ewt_withheld_amount'],
        $fields['total_withholding_amount'],
        $fields['net_amount_due'],
        $fields['accounting_account_title'],
        $fields['accounting_uacs_code'],
        $fields['accounting_debit_amount'],
        $fields['accounting_due_to_bir_amount'],
        $fields['accounting_cash_in_bank_amount'],
        $fields['jev_number'],
        $fields['accounting_notes'],
        $fields['check_ada_reference_no'],
        $fields['payment_date'],
        $fields['bank_name_account_no'],
        $fields['receipt_reference'],
        $fields['receipt_date'],
        $fields['receipt_printed_name'],
        $fields['burs_cert_a_name'],
        $fields['burs_cert_a_position'],
        $fields['burs_cert_b_name'],
        $fields['burs_cert_b_position'],
        $fields['dv_supervisor_name'],
        $fields['dv_supervisor_position'],
        $fields['dv_accounting_cert_name'],
        $fields['dv_accounting_cert_position'],
        $fields['dv_approver_name'],
        $fields['dv_approver_position'],
        $fields['payee_confirmed'],
        $fields['amount_confirmed'],
        $fields['signatories_confirmed']
    );

    if (!$stmt->execute()) {
        error_log('Execute failed in save_document_details (INSERT): ' . $stmt->error);
        $stmt->close();
        sendError('Failed to create document details draft in MySQL.', null, 500);
    }
    $stmt->close();

    $actionLabel = 'Document Draft Created';
    $actionVerb  = 'saved';
}

// 7. Record non-intrusive audit trail entry in transaction_history
$auditSummary = sprintf(
    'BURS: %s | DV: %s',
    $fields['burs_serial_no'] ?: 'Draft',
    $fields['dv_number'] ?: 'Draft'
);
recordTransactionHistory(
    $conn,
    $fields['procurement_id'],
    $actionLabel,
    null,
    substr($auditSummary, 0, 255),
    sprintf(
        'BURS/DV draft document details %s for %s via Export Procurement page.',
        $actionVerb,
        $procurement['reference_no']
    )
);

// 8. Reload and return the freshly persisted row so the frontend stays strictly in sync
$reloadStmt = $conn->prepare('SELECT * FROM procurement_document_details WHERE procurement_id = ? LIMIT 1');
$savedRow   = null;
if ($reloadStmt) {
    $reloadStmt->bind_param('i', $fields['procurement_id']);
    $reloadStmt->execute();
    $res = $reloadStmt->get_result();
    $savedRow = $res ? $res->fetch_assoc() : null;
    $reloadStmt->close();
}

if ($savedRow) {
    $savedRow['id']             = (int)$savedRow['id'];
    $savedRow['procurement_id'] = (int)$savedRow['procurement_id'];

    $decimalFields = [
        'utilization_amount',
        'gross_payment_amount',
        'tax_base_amount',
        'vat_withheld_amount',
        'ewt_withheld_amount',
        'total_withholding_amount',
        'net_amount_due',
        'accounting_debit_amount',
        'accounting_due_to_bir_amount',
        'accounting_cash_in_bank_amount',
    ];
    foreach ($decimalFields as $col) {
        $savedRow[$col] = $savedRow[$col] !== null ? (float)$savedRow[$col] : null;
    }

    $savedRow['tax_applicable']        = $savedRow['tax_applicable'] !== null ? ((int)$savedRow['tax_applicable'] === 1) : null;
    $savedRow['payee_confirmed']       = (int)$savedRow['payee_confirmed'] === 1;
    $savedRow['amount_confirmed']      = (int)$savedRow['amount_confirmed'] === 1;
    $savedRow['signatories_confirmed'] = (int)$savedRow['signatories_confirmed'] === 1;
}

sendSuccess(
    sprintf('BURS/DV draft details %s successfully for %s.', $actionVerb, $procurement['reference_no']),
    [
        'document_details' => $savedRow,
        'procurement_id'   => $fields['procurement_id'],
        'has_saved_draft'  => $savedRow !== null,
    ]
);
