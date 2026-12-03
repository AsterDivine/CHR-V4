<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/create_bid.php
 * =============================================================================
 *
 * PURPOSE:
 * Records a supplier price quotation for an Open CHR-CAR procurement.
 *
 * SECURITY & AUTHORIZATION:
 * - Strictly restricted to authenticated `bidder` accounts via `requireRole(CHR_ROLE_BIDDER)`.
 * - Enforces per-session CSRF token via `requireCsrfToken()`.
 * - Obtains `user_id`, `bidder_name` (registered full_name), and `company_name`
 *   EXCLUSIVELY from the authenticated MySQL user session (`$authUser`) — never
 *   trusts client-supplied user IDs, company names, representative names, or roles.
 * - Uses MySQLi prepared statements and records the authenticated bidder in `transaction_history`.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

// Accept only POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Method not allowed. Use POST.', null, 405);
}

/**
 * Checks whether `bids.user_id` (from migration 004) exists before inserting.
 *
 * @param mysqli $conn Active MySQLi database connection.
 * @return bool True if `bids.user_id` column exists.
 */
function createBidHasUserIdColumn($conn) {
    $stmt = $conn->prepare('
        SELECT COUNT(*) AS col_count
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = "bids"
          AND column_name = "user_id"
    ');
    if (!$stmt) {
        return false;
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return isset($row['col_count']) && (int)$row['col_count'] > 0;
}

/**
 * Records a new supplier bid quotation linked strictly to the authenticated
 * bidder account loaded from MySQL (`$authUser`).
 *
 * @param mysqli $conn     Active MySQLi database connection.
 * @param array  $data     Input payload (`procurement_id`, `bid_amount`, optional `remarks`).
 * @param array  $authUser Authenticated bidder profile from `requireRole(CHR_ROLE_BIDDER)`.
 * @return int Primary key ID of the newly inserted bid record.
 */
function createBidQuotation($conn, $data, $authUser) {
    $procurementId = filter_var($data['procurement_id'] ?? null, FILTER_VALIDATE_INT);
    $bidAmount     = $data['bid_amount'] ?? null;
    $remarks       = trim((string)($data['remarks'] ?? ''));

    // Authoritative bidder identity derived EXCLUSIVELY from PHP session / MySQL `users`
    $ownerUserId   = (int)$authUser['id'];
    $bidderName    = trim((string)($authUser['full_name'] ?? ''));
    $companyRaw    = trim((string)($authUser['company_name'] ?? ''));
    $companyName   = $companyRaw !== '' ? $companyRaw : $bidderName;

    // Input validation
    if (!$procurementId || $procurementId <= 0) {
        sendError('A valid procurement ID is required.', null, 422);
    }
    if ($ownerUserId <= 0 || $bidderName === '' || $companyName === '') {
        sendError('Your bidder account profile is incomplete. Please contact CHR-CAR Procurement Unit.', null, 422);
    }
    if (!is_numeric($bidAmount) || (float)$bidAmount <= 0) {
        sendError('Bid Quotation Amount must be a valid positive number.', null, 422);
    }
    if (strlen($remarks) > 2000) {
        sendError('Proposal remarks must not exceed 2000 characters.', null, 422);
    }

    if (!createBidHasUserIdColumn($conn)) {
        sendError(
            'The bids.user_id column is missing. Please run database/migrations/004_create_users_and_bid_owner.sql first.',
            ['migration_required' => 'database/migrations/004_create_users_and_bid_owner.sql'],
            500
        );
    }

    $bidAmount = round((float)$bidAmount, 2);

    // Verify procurement exists and is open for bidding
    $stmt = $conn->prepare('SELECT id, reference_no, title, abc, status, deadline FROM procurements WHERE id = ? LIMIT 1');
    if (!$stmt) {
        error_log('create_bid select procurement failed: ' . $conn->error);
        sendError('Unable to verify target procurement record.', null, 500);
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $procurement = $result->fetch_assoc();
    $stmt->close();

    if (!$procurement) {
        sendError('Procurement project not found.', null, 404);
    }

    // Bid submission allowed strictly for open procurements
    if ($procurement['status'] !== 'Open' && $procurement['status'] !== 'Published / Open') {
        sendError(
            sprintf('Cannot submit quotation: This procurement is currently "%s" (must be "Open").', $procurement['status']),
            null,
            422
        );
    }

    $conn->begin_transaction();

    try {
        $insertStmt = $conn->prepare('
            INSERT INTO bids (
                procurement_id,
                user_id,
                bidder_name,
                company_name,
                bid_amount,
                remarks,
                status,
                submitted_at
            ) VALUES (?, ?, ?, ?, ?, ?, "Submitted", NOW())
        ');
        if (!$insertStmt) {
            throw new Exception('SQL prepare error for bids: ' . $conn->error);
        }

        $insertStmt->bind_param(
            'iissds',
            $procurementId,
            $ownerUserId,
            $bidderName,
            $companyName,
            $bidAmount,
            $remarks
        );
        $insertStmt->execute();
        $bidId = (int)$conn->insert_id;
        $insertStmt->close();

        $action = 'Bid Submitted';
        $newVal = number_format($bidAmount, 2);
        $histRemarks = appendAuditActorToRemarks(
            sprintf(
                'Quotation of PHP %s submitted by "%s" (%s).',
                number_format($bidAmount, 2),
                $companyName,
                $bidderName
            ),
            $authUser
        );

        $histStmt = $conn->prepare('
            INSERT INTO transaction_history (
                procurement_id,
                action,
                old_value,
                new_value,
                remarks,
                created_at
            ) VALUES (?, ?, NULL, ?, ?, NOW())
        ');
        if (!$histStmt) {
            throw new Exception('SQL prepare error for history: ' . $conn->error);
        }

        $histStmt->bind_param('isss', $procurementId, $action, $newVal, $histRemarks);
        $histStmt->execute();
        $histStmt->close();

        $conn->commit();

        return $bidId;
    } catch (Exception $e) {
        $conn->rollback();
        error_log('create_bid transaction failed: ' . $e->getMessage());
        sendError('Failed to record bid submission. Please try again.', null, 500);
    }
}

// Establish database connection, enforce bidder role + CSRF verification
$conn = getDbConnection();
$authUser = requireRole(CHR_ROLE_BIDDER, $conn);
requireCsrfToken();

$input = getJsonInput();
$newBidId = createBidQuotation($conn, $input, $authUser);

sendSuccess('Price quotation submitted successfully.', [
    'bid_id'       => $newBidId,
    'company_name' => $authUser['company_name'] ?: $authUser['full_name'],
    'bidder_name'  => $authUser['full_name'],
], 201);
