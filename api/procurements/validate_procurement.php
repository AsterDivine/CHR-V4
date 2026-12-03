<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/validate_procurement.php
 * =============================================================================
 *
 * PURPOSE:
 * Read-only Automated Validation API endpoint that retrieves a procurement
 * record, its bids, its transaction history, and its related BURS/DV document
 * details directly from MySQL and runs deterministic rule-based checks.
 *
 * ENDPOINT:
 * GET /api/procurements/validate_procurement.php?procurement_id=X[&document_context=general|burs|dv|combined_burs_dv]
 * (Also accepts `?id=X` as an alias for `procurement_id`.)
 *
 * IMPORTANT BOUNDARIES:
 * - Automated Validation only (deterministic PHP rules — NOT Artificial Intelligence).
 * - Strictly read-only: performs SELECT queries using MySQLi prepared statements.
 * - Never auto-approves procurements, auto-corrects data, or authorizes payments.
 * - Local demonstration prototype only (authentication temporarily excluded).
 *
 * Used by:
 * - src/pages/chr/ProcurementDetails.jsx
 * - src/pages/chr/ExportProcurement.jsx
 * - src/components/ProcurementValidation.jsx
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/procurement_validation.php';

// Enforce GET method for read-only validation
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('Method not allowed. Use GET to run automated procurement validation.', null, 405);
}

// Enforce CHR Personnel role for automated procurement validation
requireRole(CHR_ROLE_PERSONNEL);

/**
 * Checks whether a given table exists in the currently selected MySQL schema.
 * Used to gracefully detect whether `procurement_document_details` has been
 * created via `database/migrations/001_document_details.sql`.
 *
 * @param mysqli $conn      Active MySQLi connection.
 * @param string $tableName Table name to check.
 * @return bool True if the table exists.
 */
function validationTableExists($conn, $tableName) {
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
 * Introspects which allowlisted columns actually exist on a MySQL table using
 * a parameterized query against `information_schema.columns`.
 *
 * SAFETY: Only column names present in BOTH the live database AND the caller's
 * hardcoded `$allowedColumns` allowlist are returned, preventing both SQL
 * errors on partially migrated databases and SQL identifier injection.
 *
 * @param mysqli   $conn           Active MySQLi connection.
 * @param string   $tableName      Table name to inspect.
 * @param string[] $allowedColumns Hardcoded allowlist of expected column names.
 * @return string[] Verified list of existing column names in allowlist order.
 */
function getVerifiedExistingColumns($conn, $tableName, $allowedColumns) {
    $stmt = $conn->prepare('
        SELECT COLUMN_NAME
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = ?
    ');
    if (!$stmt) {
        return $allowedColumns;
    }
    $stmt->bind_param('s', $tableName);
    $stmt->execute();
    $result = $stmt->get_result();
    $existing = [];
    while ($result && ($row = $result->fetch_assoc())) {
        $existing[strtolower($row['COLUMN_NAME'])] = true;
    }
    $stmt->close();

    if (empty($existing)) {
        return [];
    }

    $verified = [];
    foreach ($allowedColumns as $col) {
        if (isset($existing[strtolower($col)])) {
            $verified[] = $col;
        }
    }
    return $verified;
}

/**
 * Loads the master procurement row directly from `procurements` using only
 * verified existing columns and a MySQLi prepared statement.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array|null Associative row or null if not found.
 */
function loadProcurementForValidation($conn, $procurementId) {
    $allowedColumns = [
        'id',
        'reference_no',
        'title',
        'description',
        'procurement_type',
        'abc',
        'budget_source',
        'deadline',
        'status',
        'awarded_amount',
        'savings',
        'created_at',
        'updated_at',
    ];
    $columns = getVerifiedExistingColumns($conn, 'procurements', $allowedColumns);
    if (empty($columns) || !in_array('id', $columns, true)) {
        return null;
    }

    $selectSql = 'SELECT ' . implode(', ', $columns) . ' FROM procurements WHERE id = ? LIMIT 1';
    $stmt = $conn->prepare($selectSql);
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
 * Loads all supplier quotations associated with the procurement from `bids`.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array Array of bid rows.
 */
function loadBidsForValidation($conn, $procurementId) {
    if (!validationTableExists($conn, 'bids')) {
        return [];
    }

    $allowedColumns = [
        'id',
        'procurement_id',
        'bidder_name',
        'company_name',
        'bid_amount',
        'remarks',
        'status',
        'submitted_at',
    ];
    $columns = getVerifiedExistingColumns($conn, 'bids', $allowedColumns);
    if (empty($columns) || !in_array('procurement_id', $columns, true)) {
        return [];
    }

    $orderClause = in_array('id', $columns, true) ? ' ORDER BY id ASC' : '';
    $stmt = $conn->prepare('SELECT ' . implode(', ', $columns) . ' FROM bids WHERE procurement_id = ?' . $orderClause);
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
 * Loads chronological audit log rows for the procurement from `transaction_history`.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array Array of transaction history rows.
 */
function loadHistoryForValidation($conn, $procurementId) {
    if (!validationTableExists($conn, 'transaction_history')) {
        return [];
    }

    $allowedColumns = [
        'id',
        'procurement_id',
        'action',
        'old_value',
        'new_value',
        'remarks',
        'created_at',
    ];
    $columns = getVerifiedExistingColumns($conn, 'transaction_history', $allowedColumns);
    if (empty($columns) || !in_array('procurement_id', $columns, true)) {
        return [];
    }

    $orderParts = [];
    if (in_array('created_at', $columns, true)) {
        $orderParts[] = 'created_at ASC';
    }
    if (in_array('id', $columns, true)) {
        $orderParts[] = 'id ASC';
    }
    $orderClause = !empty($orderParts) ? ' ORDER BY ' . implode(', ', $orderParts) : '';

    $stmt = $conn->prepare('SELECT ' . implode(', ', $columns) . ' FROM transaction_history WHERE procurement_id = ?' . $orderClause);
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
 * Loads the related BURS/DV draft row from `procurement_document_details`
 * using only verified existing columns so no non-existent column is ever queried.
 *
 * @param mysqli $conn          Active MySQLi connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array|null Associative document details row or null.
 */
function loadDocumentDetailsForValidation($conn, $procurementId) {
    $allowedColumns = [
        'id',
        'procurement_id',
        'burs_serial_no',
        'burs_date',
        'fund_cluster',
        'payee_name',
        'payee_office',
        'payee_address',
        'responsibility_center',
        'particulars',
        'mfo_pap',
        'uacs_object_code',
        'utilization_amount',
        'dv_number',
        'dv_date',
        'mode_of_payment',
        'mode_of_payment_other',
        'tin_or_employee_no',
        'ors_burs_number',
        'gross_payment_amount',
        'tax_applicable',
        'tax_classification',
        'tax_base_amount',
        'vat_withheld_amount',
        'ewt_withheld_amount',
        'total_withholding_amount',
        'net_amount_due',
        'accounting_account_title',
        'accounting_uacs_code',
        'accounting_debit_amount',
        'accounting_due_to_bir_amount',
        'accounting_cash_in_bank_amount',
        'jev_number',
        'accounting_notes',
        'check_ada_reference_no',
        'payment_date',
        'bank_name_account_no',
        'receipt_reference',
        'receipt_date',
        'receipt_printed_name',
        'burs_cert_a_name',
        'burs_cert_a_position',
        'burs_cert_b_name',
        'burs_cert_b_position',
        'dv_supervisor_name',
        'dv_supervisor_position',
        'dv_accounting_cert_name',
        'dv_accounting_cert_position',
        'dv_approver_name',
        'dv_approver_position',
        'payee_confirmed',
        'amount_confirmed',
        'signatories_confirmed',
        'created_at',
        'updated_at',
    ];
    $columns = getVerifiedExistingColumns($conn, 'procurement_document_details', $allowedColumns);
    if (empty($columns) || !in_array('procurement_id', $columns, true)) {
        return null;
    }

    $stmt = $conn->prepare('SELECT ' . implode(', ', $columns) . ' FROM procurement_document_details WHERE procurement_id = ? LIMIT 1');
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

// 1. Validate required procurement ID parameter (accepts `procurement_id` or `id`)
$rawId = $_GET['procurement_id'] ?? ($_GET['id'] ?? null);
$procurementId = filter_var($rawId, FILTER_VALIDATE_INT);
if (!$procurementId || $procurementId <= 0) {
    sendError('A valid positive procurement_id query parameter is required.', null, 422);
}

// 2. Normalize optional document preparation context
$documentContext = normalizeValidationContext($_GET['document_context'] ?? 'general');

// 3. Connect to MySQL using the existing database helper
$conn = getDbConnection();

// 4. Retrieve master procurement record directly from MySQL
$procurement = loadProcurementForValidation($conn, $procurementId);
if (!$procurement) {
    sendError('Procurement record not found.', null, 404);
}

// 5. Retrieve related bids, transaction history, and BURS/DV document details
$bids    = loadBidsForValidation($conn, $procurementId);
$history = loadHistoryForValidation($conn, $procurementId);

$docTableAvailable = validationTableExists($conn, 'procurement_document_details');
$docDetails = $docTableAvailable ? loadDocumentDetailsForValidation($conn, $procurementId) : null;

// 6. Execute deterministic rule-based Automated Validation (offline, no Gemini/AI)
$report = runProcurementValidation(
    $procurement,
    $bids,
    $history,
    $docDetails,
    $docTableAvailable,
    $documentContext
);

sendSuccess('Automated procurement validation completed.', $report);
