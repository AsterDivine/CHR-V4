<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/get_procurement.php
 * =============================================================================
 *
 * PURPOSE:
 * Retrieves details for a single procurement record scoped strictly by role:
 * - `chr_personnel`: Full procurement record, all submitted bids, and internal
 *   transaction audit history.
 * - `bidder`: Public opportunity fields ONLY for Open procurements. Rejects
 *   non-Open procurements with HTTP 403 and NEVER transmits `budget_source`,
 *   `awarded_amount`, `savings`, competing bids, or internal audit history.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

/**
 * Loads a complete procurement record by primary key ID for CHR Personnel.
 *
 * @param mysqli $conn Active MySQLi database connection.
 * @param int    $id   Procurement primary key ID.
 * @return array|null Full procurement record or null if not found.
 */
function fetchProcurementById($conn, $id) {
    $stmt = $conn->prepare('
        SELECT 
            p.*,
            p.reference_no AS reference_number,
            p.procurement_type AS procurement_mode,
            (SELECT b.company_name FROM bids b WHERE b.procurement_id = p.id AND b.status = "Selected" LIMIT 1) AS awarded_bidder_name,
            (SELECT b.bidder_name FROM bids b WHERE b.procurement_id = p.id AND b.status = "Selected" LIMIT 1) AS awarded_representative_name
        FROM procurements p
        WHERE p.id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $procurement = $result->fetch_assoc();
    $stmt->close();

    if ($procurement) {
        $procurement['id']             = (int)$procurement['id'];
        $procurement['abc']            = (float)$procurement['abc'];
        $procurement['awarded_amount'] = $procurement['awarded_amount'] !== null ? (float)$procurement['awarded_amount'] : null;
        $procurement['savings']        = $procurement['savings'] !== null ? (float)$procurement['savings'] : null;
    }

    return $procurement ?: null;
}

/**
 * Loads ONLY public opportunity fields for a bidder viewing an eligible Open
 * procurement. Excludes all internal financial columns, competing bids, and audit logs.
 *
 * @param mysqli $conn Active MySQLi database connection.
 * @param int    $id   Procurement primary key ID.
 * @return array|null Minimal public opportunity row or null if not found.
 */
function fetchBidderOpportunityById($conn, $id) {
    $stmt = $conn->prepare('
        SELECT
            p.id,
            p.reference_no,
            p.reference_no AS reference_number,
            p.title,
            p.description,
            p.procurement_type,
            p.procurement_type AS procurement_mode,
            p.abc,
            p.deadline,
            p.status,
            p.created_at,
            p.updated_at
        FROM procurements p
        WHERE p.id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $opportunity = $result->fetch_assoc();
    $stmt->close();

    if ($opportunity) {
        $opportunity['id']  = (int)$opportunity['id'];
        $opportunity['abc'] = (float)$opportunity['abc'];
    }

    return $opportunity ?: null;
}

/**
 * Loads all supplier bids submitted for a procurement (CHR Personnel only).
 *
 * @param mysqli $conn          Active MySQLi database connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array Array of bids submitted by suppliers.
 */
function fetchProcurementBids($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT 
            id,
            procurement_id,
            bidder_name,
            company_name,
            bidder_name AS representative_name,
            bid_amount,
            remarks,
            status,
            submitted_at,
            submitted_at AS created_at
        FROM bids
        WHERE procurement_id = ?
        ORDER BY bid_amount ASC, submitted_at ASC
    ');
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $bids = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($bids as &$b) {
        $b['id']             = (int)$b['id'];
        $b['procurement_id'] = (int)$b['procurement_id'];
        $b['bid_amount']     = (float)$b['bid_amount'];
    }
    unset($b);

    return $bids;
}

/**
 * Loads the chronological transaction and status history for a procurement
 * (CHR Personnel only).
 *
 * @param mysqli $conn          Active MySQLi database connection.
 * @param int    $procurementId Procurement primary key ID.
 * @return array Array of audit history entries.
 */
function fetchProcurementHistory($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT 
            id,
            procurement_id,
            action,
            old_value,
            new_value,
            old_value AS previous_status,
            new_value AS new_status,
            remarks,
            created_at
        FROM transaction_history
        WHERE procurement_id = ?
        ORDER BY created_at DESC, id DESC
    ');
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $result = $stmt->get_result();
    $history = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($history as &$h) {
        $h['id']             = (int)$h['id'];
        $h['procurement_id'] = (int)$h['procurement_id'];
    }
    unset($h);

    return $history;
}

// Establish database connection and enforce authenticated session
$conn = getDbConnection();
$authUser = requireAuth($conn);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id <= 0) {
    sendError('A valid procurement ID is required.', null, 422);
}

if ($authUser['role'] === CHR_ROLE_BIDDER) {
    $opportunity = fetchBidderOpportunityById($conn, $id);
    if (!$opportunity) {
        sendError('Procurement opportunity not found.', null, 404);
    }

    // Bidders may inspect ONLY Open procurement opportunities
    $status = (string)($opportunity['status'] ?? '');
    if ($status !== 'Open' && $status !== 'Published / Open') {
        respondForbidden('Bidders can only view Open procurement opportunities.');
    }

    sendSuccess('Procurement opportunity details retrieved successfully.', [
        'procurement' => $opportunity,
    ]);
}

// CHR Personnel receives the full record including bids and internal audit history
$procurement = fetchProcurementById($conn, $id);
if (!$procurement) {
    sendError('Procurement record not found.', null, 404);
}

$procurement['items']   = [];
$procurement['bids']    = fetchProcurementBids($conn, $id);
$procurement['history'] = fetchProcurementHistory($conn, $id);

sendSuccess('Procurement details retrieved successfully.', [
    'procurement' => $procurement,
]);
