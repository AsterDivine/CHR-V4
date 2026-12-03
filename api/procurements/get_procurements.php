<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/procurements/get_procurements.php
 * =============================================================================
 *
 * PURPOSE:
 * Returns procurement records scoped strictly to the authenticated user's role:
 * - `chr_personnel`: Full procurement list including internal financial metrics,
 *   budget source, bid counts, and awarded supplier information.
 * - `bidder`: Minimal public fields for Open procurement opportunities ONLY.
 *   Internal financial fields (`budget_source`, `awarded_amount`, `savings`,
 *   `total_bids`, `awarded_bidder_name`) are NEVER queried or transmitted to bidders.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';

/**
 * Fetches full procurement records for authenticated CHR Personnel.
 *
 * @param mysqli $conn   Active MySQLi database connection.
 * @param string $status Optional procurement status filter string.
 * @return array List of full procurement rows sorted newest first.
 */
function fetchChrProcurementList($conn, $status = '') {
    $sql = '
        SELECT 
            p.id,
            p.reference_no,
            p.reference_no AS reference_number,
            p.title,
            p.description,
            p.procurement_type,
            p.procurement_type AS procurement_mode,
            p.abc,
            p.budget_source,
            p.deadline,
            p.status,
            p.awarded_amount,
            p.savings,
            p.created_at,
            p.updated_at,
            COUNT(DISTINCT b.id) AS total_bids,
            (SELECT b2.company_name FROM bids b2 WHERE b2.procurement_id = p.id AND b2.status = "Selected" LIMIT 1) AS awarded_bidder_name
        FROM procurements p
        LEFT JOIN bids b ON p.id = b.procurement_id
    ';

    if ($status !== '') {
        $sql .= ' WHERE p.status = ? ';
    }

    $sql .= ' GROUP BY p.id ORDER BY p.created_at DESC, p.id DESC ';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('get_procurements (CHR) prepare failed: ' . $conn->error);
        sendError('Unable to retrieve procurement records from the database.', null, 500);
    }

    if ($status !== '') {
        $stmt->bind_param('s', $status);
    }

    if (!$stmt->execute()) {
        error_log('get_procurements (CHR) execute failed: ' . $stmt->error);
        $stmt->close();
        sendError('Unable to retrieve procurement records from the database.', null, 500);
    }

    $result = $stmt->get_result();
    $records = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($records as &$row) {
        $row['id']             = (int)$row['id'];
        $row['abc']            = (float)$row['abc'];
        $row['awarded_amount'] = $row['awarded_amount'] !== null ? (float)$row['awarded_amount'] : null;
        $row['savings']        = $row['savings'] !== null ? (float)$row['savings'] : null;
        $row['total_bids']     = (int)$row['total_bids'];
    }
    unset($row);

    return $records;
}

/**
 * Fetches ONLY public Open procurement opportunity fields for authenticated Bidders.
 * Explicitly excludes internal CHR fields (`budget_source`, `awarded_amount`,
 * `savings`, `total_bids`, `awarded_bidder_name`) at the SQL SELECT level.
 *
 * @param mysqli $conn Active MySQLi database connection.
 * @return array List of minimal Open procurement opportunity objects.
 */
function fetchBidderOpenOpportunities($conn) {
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
        WHERE p.status IN ("Open", "Published / Open")
        ORDER BY p.created_at DESC, p.id DESC
    ');
    if (!$stmt) {
        error_log('get_procurements (Bidder) prepare failed: ' . $conn->error);
        sendError('Unable to retrieve open procurement opportunities.', null, 500);
    }

    if (!$stmt->execute()) {
        error_log('get_procurements (Bidder) execute failed: ' . $stmt->error);
        $stmt->close();
        sendError('Unable to retrieve open procurement opportunities.', null, 500);
    }

    $result = $stmt->get_result();
    $records = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($records as &$row) {
        $row['id']  = (int)$row['id'];
        $row['abc'] = (float)$row['abc'];
    }
    unset($row);

    return $records;
}

// Establish MySQLi database connection and enforce authenticated session
$conn = getDbConnection();
$authUser = requireAuth($conn);

if ($authUser['role'] === CHR_ROLE_BIDDER) {
    $procurements = fetchBidderOpenOpportunities($conn);
} else {
    $statusFilter = trim((string)($_GET['status'] ?? ''));
    $procurements = fetchChrProcurementList($conn, $statusFilter);
}

sendSuccess('Procurement records retrieved successfully.', [
    'count'        => count($procurements),
    'procurements' => $procurements,
]);
