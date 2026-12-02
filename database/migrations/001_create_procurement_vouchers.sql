-- =============================================================================
-- CHR-CAR Centralized Procurement System - DEPRECATED Legacy Migration 001
-- File: database/migrations/001_create_procurement_vouchers.sql
-- =============================================================================
-- STATUS: DEPRECATED / SUPERSEDED BY `database/migrations/001_document_details.sql`
--
-- ACTIVE TABLE RECONCILIATION:
-- - `procurement_document_details` (created by `001_document_details.sql`) is
--   the sole active source table used by all PHP API endpoints and Excel export
--   scripts (`get_document_details.php`, `save_document_details.php`,
--   `export_documents.php`, `validate_procurement.php`, `ai_review.php`).
-- - DO NOT run this legacy file on new installations.
-- - If an existing database already created `procurement_vouchers`, DO NOT drop
--   or delete it; instead run:
--       database/migrations/001_document_details.sql
--       database/migrations/003_migrate_legacy_vouchers_to_document_details.sql
--   to copy any existing legacy rows non-destructively into
--   `procurement_document_details`.
--
-- SAFETY NOTE:
-- Retained solely for historical auditability. Does NOT drop, truncate, or
-- modify any existing rows in `procurements`, `bids`, `transaction_history`,
-- or `procurement_vouchers`.
-- =============================================================================

USE chr_procurement;

CREATE TABLE IF NOT EXISTS procurement_vouchers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    procurement_id INT NOT NULL UNIQUE,
    burs_no VARCHAR(60) NULL,
    dv_no VARCHAR(60) NULL,
    voucher_date DATE NULL,
    fund_cluster VARCHAR(100) NULL DEFAULT '01 - Regular Agency Fund',
    payee_name VARCHAR(150) NULL,
    payee_tin VARCHAR(50) NULL,
    payee_address VARCHAR(255) NULL,
    responsibility_center VARCHAR(120) NULL DEFAULT 'CHR-CAR Regional Office',
    mfo_pap VARCHAR(120) NULL,
    uacs_object_code VARCHAR(80) NULL,
    particulars TEXT NULL,
    gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    tax_withheld DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    net_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    certified_a_name VARCHAR(150) NULL,
    certified_a_position VARCHAR(150) NULL DEFAULT 'Head, Requesting Office / Authorized Representative',
    certified_b_name VARCHAR(150) NULL,
    certified_b_position VARCHAR(150) NULL DEFAULT 'Head, Budget Division / Unit',
    approved_by_name VARCHAR(150) NULL,
    approved_by_position VARCHAR(150) NULL DEFAULT 'Regional Director, CHR-CAR',
    last_generated_at DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_vouchers_procurement FOREIGN KEY (procurement_id)
        REFERENCES procurements(id) ON DELETE CASCADE,
    INDEX idx_vouchers_burs_no (burs_no),
    INDEX idx_vouchers_dv_no (dv_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
