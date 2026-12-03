<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/audit.php
 * =============================================================================
 *
 * PURPOSE:
 * Reusable transaction history / audit trail writer using MySQLi prepared
 * statements. Automatically appends the authenticated user's attribution tag
 * (`[Actor: Full Name | ID: user_id | Role: role]`) to new entries while
 * preserving all pre-existing historical rows untouched.
 */

/**
 * Inserts a transaction history entry into MySQL `transaction_history`.
 *
 * @param mysqli      $conn          Active MySQLi database connection
 * @param int         $procurementId Affected procurement project ID
 * @param string      $action        Action identifier (e.g., 'Status Changed', 'Excel Document Exported')
 * @param string|null $oldValue      Previous value or status
 * @param string|null $newValue      New value or status
 * @param string|null $remarks       Descriptive narrative
 * @param array|null  $authUser      Optional authenticated safe user array (auto-detected if omitted)
 * @return void
 */
function recordTransactionHistory(
    $conn,
    $procurementId,
    $action,
    $oldValue = null,
    $newValue = null,
    $remarks = null,
    $authUser = null
) {
    try {
        $actor = $authUser;
        if ($actor === null && function_exists('getAuthenticatedUser')) {
            $actor = getAuthenticatedUser($conn);
        }

        $finalRemarks = $remarks;
        if ($actor !== null && function_exists('appendAuditActorToRemarks')) {
            $finalRemarks = appendAuditActorToRemarks($remarks, $actor);
        }

        $stmt = $conn->prepare('
            INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ');
        if ($stmt) {
            $stmt->bind_param('issss', $procurementId, $action, $oldValue, $newValue, $finalRemarks);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Exception $e) {
        error_log('Transaction history log failure: ' . $e->getMessage());
    }
}
