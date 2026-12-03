<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/get_bids.php
 * =============================================================================
 *
 * PURPOSE:
 * Retrieves submitted bidder quotations scoped strictly by authenticated role:
 * - `chr_personnel`: Views all bids across suppliers (optionally filtered by
 *   `procurement_id`), including `potential_savings` for BAC evaluation.
 * - `bidder`: Views ONLY quotations where `b.user_id` equals the authenticated
 *   bidder's internal MySQL ID from the PHP session. Historical pre-login bids
 *   (`user_id IS NULL`) and other bidders' quotations are NEVER exposed, and
 *   internal CHR evaluation metrics (`potential_savings`) are excluded.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

/**
 * Checks whether the `bids.user_id` ownership column added by migration 004 exists.
 *
 * @param mysqli $conn Active MySQLi database connection.
 * @return bool True if `bids.user_id` exists in the current database.
 */
function bidsUserIdColumnExists($conn) {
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
 * Fetches all supplier quotations for authenticated CHR Personnel BAC evaluation.
 *
 * @param mysqli   $conn          Active MySQLi database connection.
 * @param int|null $procurementId Optional procurement filter.
 * @param bool     $hasUserIdCol  Whether `bids.user_id` exists in the schema.
 * @return array Array of bids with connected project titles, ABC, and potential savings.
 */
function fetchChrBidList($conn, $procurementId = null, $hasUserIdCol = false) {
    $userIdSelect = $hasUserIdCol ? 'b.user_id,' : 'NULL AS user_id,';

    $sql = '
        SELECT 
            b.id,
            b.procurement_id,
            ' . $userIdSelect . '
            b.bidder_name,
            b.company_name,
            b.bidder_name AS representative_name,
            b.bid_amount,
            b.remarks,
            b.status,
            b.submitted_at,
            b.submitted_at AS created_at,
            p.reference_no AS procurement_reference,
            p.reference_no,
            p.title AS procurement_title,
            p.abc AS procurement_abc,
            p.status AS procurement_status,
            (p.abc - b.bid_amount) AS potential_savings
        FROM bids b
        JOIN procurements p ON b.procurement_id = p.id
    ';

    if ($procurementId) {
        $sql .= ' WHERE b.procurement_id = ? ';
    }

    $sql .= ' ORDER BY b.submitted_at DESC, b.bid_amount ASC ';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('get_bids (CHR) prepare failed: ' . $conn->error);
        sendError('Unable to retrieve quotation records from the database.', null, 500);
    }

    if ($procurementId) {
        $stmt->bind_param('i', $procurementId);
    }

    if (!$stmt->execute()) {
        error_log('get_bids (CHR) execute failed: ' . $stmt->error);
        $stmt->close();
        sendError('Unable to retrieve quotation records from the database.', null, 500);
    }

    $result = $stmt->get_result();
    $bids = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($bids as &$b) {
        $b['id']                = (int)$b['id'];
        $b['procurement_id']    = (int)$b['procurement_id'];
        $b['user_id']           = $b['user_id'] !== null ? (int)$b['user_id'] : null;
        $b['bid_amount']        = (float)$b['bid_amount'];
        $b['procurement_abc']   = (float)$b['procurement_abc'];
        $b['potential_savings'] = (float)$b['potential_savings'];
    }
    unset($b);

    return $bids;
}

/**
 * Fetches ONLY the authenticated bidder's own submitted quotations via prepared
 * statement `WHERE b.user_id = ?`. Omits internal CHR evaluation calculations.
 *
 * @param mysqli   $conn          Active MySQLi database connection.
 * @param int      $ownerUserId   Authenticated bidder's internal `users.id` from session.
 * @param int|null $procurementId Optional procurement filter.
 * @return array Array of the bidder's own submitted quotations.
 */
function fetchBidderOwnBids($conn, $ownerUserId, $procurementId = null) {
    $sql = '
        SELECT
            b.id,
            b.procurement_id,
            b.bidder_name,
            b.company_name,
            b.bidder_name AS representative_name,
            b.bid_amount,
            b.remarks,
            b.status,
            b.submitted_at,
            b.submitted_at AS created_at,
            p.reference_no AS procurement_reference,
            p.reference_no,
            p.title AS procurement_title,
            p.abc AS procurement_abc,
            p.status AS procurement_status
        FROM bids b
        JOIN procurements p ON b.procurement_id = p.id
        WHERE b.user_id = ?
    ';

    $types  = 'i';
    $params = [(int)$ownerUserId];

    if ($procurementId) {
        $sql     .= ' AND b.procurement_id = ? ';
        $types   .= 'i';
        $params[] = (int)$procurementId;
    }

    $sql .= ' ORDER BY b.submitted_at DESC, b.id DESC ';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('get_bids (Bidder) prepare failed: ' . $conn->error);
        sendError('Unable to retrieve your submitted quotations.', null, 500);
    }

    $stmt->bind_param($types, ...$params);

    if (!$stmt->execute()) {
        error_log('get_bids (Bidder) execute failed: ' . $stmt->error);
        $stmt->close();
        sendError('Unable to retrieve your submitted quotations.', null, 500);
    }

    $result = $stmt->get_result();
    $bids = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($bids as &$b) {
        $b['id']              = (int)$b['id'];
        $b['procurement_id']  = (int)$b['procurement_id'];
        $b['bid_amount']      = (float)$b['bid_amount'];
        $b['procurement_abc'] = (float)$b['procurement_abc'];
    }
    unset($b);

    return $bids;
}

// Establish database connection and enforce authenticated session
$conn = getDbConnection();
$authUser = requireAuth($conn);
$hasUserIdCol = bidsUserIdColumnExists($conn);
$procurementId = filter_input(INPUT_GET, 'procurement_id', FILTER_VALIDATE_INT);

if ($authUser['role'] === CHR_ROLE_BIDDER) {
    if (!$hasUserIdCol) {
        sendError(
            'The bids.user_id column is missing. Please run database/migrations/004_create_users_and_bid_owner.sql first.',
            ['migration_required' => 'database/migrations/004_create_users_and_bid_owner.sql'],
            500
        );
    }
    $bids = fetchBidderOwnBids($conn, (int)$authUser['id'], $procurementId ?: null);
} else {
    $bids = fetchChrBidList($conn, $procurementId ?: null, $hasUserIdCol);
}

sendSuccess('Submitted bidder quotations retrieved successfully.', [
    'count' => count($bids),
    'bids'  => $bids,
]);
