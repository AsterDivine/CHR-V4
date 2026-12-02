-- =============================================================================
-- CHR-CAR Centralized Procurement System - Non-Destructive Reconciliation
-- File: database/migrations/003_migrate_legacy_vouchers_to_document_details.sql
-- =============================================================================
-- PURPOSE:
-- Reconciles the legacy `procurement_vouchers` table (from deprecated
-- `001_create_procurement_vouchers.sql`) with the active
-- `procurement_document_details` table (from `001_document_details.sql`).
--
-- SAFETY & NON-DESTRUCTIVE GUARANTEES:
-- 1. Checks `information_schema.tables` before reading `procurement_vouchers`,
--    so running this script on a fresh install where `procurement_vouchers`
--    was never created succeeds cleanly as a safe no-op.
-- 2. Uses `INSERT IGNORE` keyed on `UNIQUE (procurement_id)`, so any draft
--    already saved in `procurement_document_details` is NEVER overwritten.
-- 3. Does NOT run `DROP TABLE`, `TRUNCATE`, `DELETE`, or modify any existing
--    rows in `procurement_vouchers`, `procurements`, `bids`, or
--    `transaction_history`.
-- 4. Leaves `payee_confirmed = 0`, `amount_confirmed = 0`, and
--    `signatories_confirmed = 0` so CHR Personnel explicitly review and confirm
--    any migrated legacy records before generating official Excel workbooks.
-- 5. Preserves NULLs rather than fabricating zero amounts when legacy amounts
--    are 0.00 and unverified.
--
-- PREREQUISITE:
-- Run `database/migrations/001_document_details.sql` before this file.
-- =============================================================================

USE chr_procurement;

SET @has_legacy_vouchers := (
    SELECT COUNT(*)
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'procurement_vouchers'
);

SET @has_active_details := (
    SELECT COUNT(*)
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'procurement_document_details'
);

SET @migration_sql := IF(
    @has_legacy_vouchers > 0 AND @has_active_details > 0,
    'INSERT IGNORE INTO procurement_document_details (
        procurement_id,
        burs_serial_no,
        burs_date,
        fund_cluster,
        payee_name,
        payee_address,
        responsibility_center,
        particulars,
        mfo_pap,
        uacs_object_code,
        utilization_amount,
        dv_number,
        dv_date,
        tin_or_employee_no,
        ors_burs_number,
        gross_payment_amount,
        total_withholding_amount,
        net_amount_due,
        burs_cert_a_name,
        burs_cert_a_position,
        burs_cert_b_name,
        burs_cert_b_position,
        dv_approver_name,
        dv_approver_position,
        payee_confirmed,
        amount_confirmed,
        signatories_confirmed,
        created_at,
        updated_at
    )
    SELECT
        v.procurement_id,
        NULLIF(TRIM(v.burs_no), ''''),
        v.voucher_date,
        NULLIF(TRIM(v.fund_cluster), ''''),
        NULLIF(TRIM(v.payee_name), ''''),
        NULLIF(TRIM(v.payee_address), ''''),
        NULLIF(TRIM(v.responsibility_center), ''''),
        NULLIF(TRIM(v.particulars), ''''),
        NULLIF(TRIM(v.mfo_pap), ''''),
        NULLIF(TRIM(v.uacs_object_code), ''''),
        CASE WHEN v.gross_amount > 0 THEN v.gross_amount ELSE NULL END,
        NULLIF(TRIM(v.dv_no), ''''),
        v.voucher_date,
        NULLIF(TRIM(v.payee_tin), ''''),
        NULLIF(TRIM(v.burs_no), ''''),
        CASE WHEN v.gross_amount > 0 THEN v.gross_amount ELSE NULL END,
        CASE WHEN v.tax_withheld > 0 THEN v.tax_withheld ELSE NULL END,
        CASE WHEN v.net_amount > 0 THEN v.net_amount ELSE NULL END,
        NULLIF(TRIM(v.certified_a_name), ''''),
        NULLIF(TRIM(v.certified_a_position), ''''),
        NULLIF(TRIM(v.certified_b_name), ''''),
        NULLIF(TRIM(v.certified_b_position), ''''),
        NULLIF(TRIM(v.approved_by_name), ''''),
        NULLIF(TRIM(v.approved_by_position), ''''),
        0,
        0,
        0,
        COALESCE(v.created_at, CURRENT_TIMESTAMP),
        COALESCE(v.updated_at, CURRENT_TIMESTAMP)
    FROM procurement_vouchers v',
    'SELECT ''No legacy procurement_vouchers rows migrated (table absent or target not initialized).'' AS migration_status'
);

PREPARE stmt_reconcile_vouchers FROM @migration_sql;
EXECUTE stmt_reconcile_vouchers;
DEALLOCATE PREPARE stmt_reconcile_vouchers;
