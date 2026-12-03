<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/get_document_details.php
 * =============================================================================
 *
 * PURPOSE:
 * Retrieves the saved BURS and DV draft details for a specific procurement
 * along with its authoritative master record fields from `procurements` and
 * awarded supplier suggestion from `bids`.
 *
 * ENDPOINT:
 * GET /api/documents/get_document_details.php?procurement_id=X
 *
 * PROTOTYPE LIMITATION:
 * Supports one draft BURS and one draft DV per procurement record.
 * Local demonstration prototype only (authentication temporarily excluded).
 *
 * ACTIVE SOURCE TABLE:
 * Reads exclusively from `procurement_document_details` (created by
 * `database/migrations/001_document_details.sql`), which supersedes the
 * deprecated legacy `procurement_vouchers` table.
 *
 * SAFETY & INTEGRITY:
 * - Uses MySQLi prepared statements exclusively.
 * - Never invents official accounting codes, tax values, payment references,
 *   or signatory names.
 * - Returns `suggestions` (awarded_bidder_name and awarded_amount) separately
 *   from `document_details` so CHR Personnel must explicitly confirm them.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

// Allow GET requests only
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('Method not allowed. Use GET.', null, 405);
}

// Enforce CHR Personnel role for official BURS/DV document details
requireRole(CHR_ROLE_PERSONNEL);

/**
 * Checks whether the `procurement_document_details` migration table exists.
 * Gives a clear, actionable message if the developer has not imported
 * `database/migrations/001_document_details.sql` yet.
 *
 * @param mysqli $conn Active MySQLi connection.
 * @return bool True if the table exists in the current database.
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
 * Fetches master procurement fields and awarded bidder suggestions through
 * the relational link between `procurements` and `bids`.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Master procurement primary key ID.
 * @return array|null Procurement master data or null if not found.
 */
function fetchProcurementMasterForDocument($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT
            p.id,
            p.reference_no,
            p.title,
            p.description,
            p.procurement_type,
            p.abc,
            p.budget_source,
            p.deadline,
            p.status,
            p.awarded_amount,
            p.savings,
            (
                SELECT b.company_name
                FROM bids b
                WHERE b.procurement_id = p.id AND b.status = "Selected"
                LIMIT 1
            ) AS awarded_bidder_name,
            (
                SELECT b.bidder_name
                FROM bids b
                WHERE b.procurement_id = p.id AND b.status = "Selected"
                LIMIT 1
            ) AS awarded_representative_name
        FROM procurements p
        WHERE p.id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $procurement = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    if (!$procurement) {
        return null;
    }

    $procurement['id']             = (int)$procurement['id'];
    $procurement['abc']            = $procurement['abc'] !== null ? (float)$procurement['abc'] : null;
    $procurement['awarded_amount'] = $procurement['awarded_amount'] !== null ? (float)$procurement['awarded_amount'] : null;
    $procurement['savings']        = $procurement['savings'] !== null ? (float)$procurement['savings'] : null;

    return $procurement;
}

/**
 * Fetches the saved draft row from `procurement_document_details` for a given
 * procurement ID, formatting numeric/boolean columns cleanly while preserving
 * all VARCHAR codes and leading zeroes verbatim.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Master procurement primary key ID.
 * @return array|null Saved document details record or null if no draft exists yet.
 */
function fetchDocumentDetailsByProcurementId($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT
            id,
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
            signatories_confirmed,
            created_at,
            updated_at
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

    if (!$row) {
        return null;
    }

    $row['id']             = (int)$row['id'];
    $row['procurement_id'] = (int)$row['procurement_id'];

    // Preserve NULL for unset decimal values so incomplete drafts remain transparent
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
    foreach ($decimalFields as $field) {
        $row[$field] = $row[$field] !== null ? (float)$row[$field] : null;
    }

    // Preserve tri-state for tax_applicable (null = unconfirmed, true/false = explicitly chosen)
    $row['tax_applicable']        = $row['tax_applicable'] !== null ? ((int)$row['tax_applicable'] === 1) : null;
    $row['payee_confirmed']       = (int)$row['payee_confirmed'] === 1;
    $row['amount_confirmed']      = (int)$row['amount_confirmed'] === 1;
    $row['signatories_confirmed'] = (int)$row['signatories_confirmed'] === 1;

    return $row;
}

// 1. Validate query parameter
$procurementId = filter_input(INPUT_GET, 'procurement_id', FILTER_VALIDATE_INT);
if (!$procurementId || $procurementId <= 0) {
    sendError('A valid procurement_id query parameter is required.', null, 422);
}

// 2. Establish database connection via existing helper
$conn = getDbConnection();

// 3. Verify migration table exists before querying
if (!documentDetailsTableExists($conn)) {
    sendError(
        'The procurement_document_details table was not found. Please run database/migrations/001_document_details.sql first.',
        ['migration_required' => 'database/migrations/001_document_details.sql'],
        500
    );
}

// 4. Verify master procurement exists and load master attributes
$procurement = fetchProcurementMasterForDocument($conn, $procurementId);
if (!$procurement) {
    sendError('Procurement record not found.', null, 404);
}

// 5. Load existing draft BURS/DV details (may be null if no draft has been saved yet)
$documentDetails = fetchDocumentDetailsByProcurementId($conn, $procurementId);

// 6. Provide explicit suggestions from the master record without auto-confirming them
$suggestions = [
    'payee_name'          => $procurement['awarded_bidder_name'] ?: null,
    'payee_representative'=> $procurement['awarded_representative_name'] ?: null,
    'payment_amount'      => $procurement['awarded_amount'],
    'particulars_hint'    => $procurement['title']
        ? 'To payment of ' . $procurement['title'] . ' (' . $procurement['reference_no'] . ')'
        : null,
];

sendSuccess('Document details retrieved successfully.', [
    'procurement'      => $procurement,
    'document_details' => $documentDetails,
    'suggestions'      => $suggestions,
    'has_saved_draft'  => $documentDetails !== null,
    'prototype_scope'  => 'Supports one draft BURS and one draft DV per procurement record.',
]);
