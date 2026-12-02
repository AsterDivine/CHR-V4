-- =============================================================================
-- CHR-CAR Centralized Procurement System - Non-Destructive Migration 001
-- File: database/migrations/001_create_procurement_vouchers.sql
-- =============================================================================
-- PURPOSE:
-- Adds a dedicated `procurement_vouchers` table to store CHR BURS (Budget
-- Utilization Request and Status) and DV (Disbursement Voucher) administrative
-- fields linked to existing records in `procurements`.
--
-- SAFETY NOTE:
-- Does NOT drop, truncate, or modify any existing rows in `procurements`,
-- `bids`, or `transaction_history`.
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
