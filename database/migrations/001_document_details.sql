-- =============================================================================
-- CHR-CAR Centralized Procurement System - Active Non-Destructive Migration
-- File: database/migrations/001_document_details.sql
-- =============================================================================
-- ACTIVE SOURCE TABLE:
-- `procurement_document_details` is the sole active table for BURS and DV
-- document details across the entire application. It supersedes the earlier
-- legacy migration `001_create_procurement_vouchers.sql` (`procurement_vouchers`).
-- If an older database already has rows in `procurement_vouchers`, run
-- `003_migrate_legacy_vouchers_to_document_details.sql` after this file to
-- copy those records non-destructively without deleting any existing data.
--
-- PURPOSE:
-- Extends the existing `chr_procurement` MySQL database to support the CHR
-- BURS (Budget Utilization Request and Status) and DV (Disbursement Voucher)
-- template (`templates/BURs_and_DV.xlsx` workbook with BURs, DV, and hidden
-- Copy of Form Responses 1 worksheets).
--
-- MASTER-DETAIL DESIGN:
-- - Uses the existing `procurements` table as the master record.
-- - Adds `procurement_document_details` linked via `procurement_id` foreign key
--   referencing `procurements.id` (ON DELETE CASCADE).
-- - Avoids duplicating existing procurement fields (reference_no, title,
--   description, procurement_type, abc, budget_source, status, awarded_amount).
--   Those master fields are retrieved through SQL JOIN queries.
--
-- PROTOTYPE LIMITATION:
-- - Enforces `UNIQUE (procurement_id)` so the initial implementation supports
--   one draft BURS and one draft DV per procurement record. Supporting multiple
--   partial billings / progress-payment vouchers per procurement can be added
--   in a later phase by removing the UNIQUE constraint and adding a sequence
--   number column.
--
-- DATA TYPE SAFETY:
-- - VARCHAR is used for serial numbers, TIN/Employee numbers, UACS codes,
--   MFO/PAP codes, Fund Cluster, Responsibility Center, Check/ADA numbers,
--   JEV numbers, and receipt references so leading zeroes (e.g., "01",
--   "000-123-456-000", "0502030100") are preserved verbatim.
-- - DECIMAL(14,2) is used for all monetary fields (NULL when not yet entered,
--   preventing unconfirmed zero values).
-- - DATE is used for document, payment, and receipt dates.
-- - Signatory printed names/positions are stored purely as administrative draft
--   text for manual confirmation; NO electronic signatures, digital certificates,
--   or automatic certification/approval timestamps are created or stored.
--
-- NON-DESTRUCTIVE GUARANTEE:
-- - Does NOT run DROP TABLE, TRUNCATE, DELETE, or reset existing records in
--   `procurements`, `bids`, or `transaction_history`.
-- =============================================================================

USE chr_procurement;

CREATE TABLE IF NOT EXISTS procurement_document_details (
    id INT AUTO_INCREMENT PRIMARY KEY,

    -- Foreign key to master `procurements` record.
    -- UNIQUE enforces the initial prototype scope: one draft BURS and one draft DV per procurement.
    procurement_id INT NOT NULL UNIQUE,

    -- =========================================================================
    -- 1. BURS (Budget Utilization Request and Status) Information
    -- =========================================================================
    burs_serial_no VARCHAR(60) NULL COMMENT 'BURS Serial No. (VARCHAR preserves leading zeroes)',
    burs_date DATE NULL COMMENT 'Date on the BURS form',
    fund_cluster VARCHAR(60) NULL COMMENT 'Fund Cluster code/label (e.g., 01 - Regular Agency Fund)',
    payee_name VARCHAR(180) NULL COMMENT 'Confirmed payee name (may differ from awarded_bidder_name)',
    payee_office VARCHAR(180) NULL COMMENT 'Payee office or business unit for BURS',
    payee_address VARCHAR(255) NULL COMMENT 'Payee full business or mailing address',
    responsibility_center VARCHAR(120) NULL COMMENT 'Responsibility Center code/name (VARCHAR preserves leading zeroes)',
    particulars TEXT NULL COMMENT 'Payment/utilization particulars (e.g., To payment of ...)',
    mfo_pap VARCHAR(120) NULL COMMENT 'MFO/PAP code (VARCHAR preserves leading zeroes)',
    uacs_object_code VARCHAR(80) NULL COMMENT 'UACS Object Code / Allotment Class (VARCHAR preserves leading zeroes)',
    utilization_amount DECIMAL(14,2) NULL COMMENT 'Confirmed BURS utilization amount',

    -- =========================================================================
    -- 2. DV (Disbursement Voucher) Core Information
    -- =========================================================================
    dv_number VARCHAR(60) NULL COMMENT 'DV No. (e.g., 101-26-11-508; VARCHAR preserves leading zeroes)',
    dv_date DATE NULL COMMENT 'Date on the Disbursement Voucher',
    mode_of_payment VARCHAR(40) NULL COMMENT 'MDS Check, Commercial Check, ADA, or Others',
    mode_of_payment_other VARCHAR(120) NULL COMMENT 'Specified mode when Others is selected',
    tin_or_employee_no VARCHAR(60) NULL COMMENT 'TIN or Employee No. (VARCHAR preserves leading zeroes and hyphens)',
    ors_burs_number VARCHAR(60) NULL COMMENT 'ORS/BURS No. referenced on the DV',
    gross_payment_amount DECIMAL(14,2) NULL COMMENT 'Confirmed gross payment amount prior to tax deductions',

    -- =========================================================================
    -- 3. Tax Applicability & Confirmed Withholding Information
    -- =========================================================================
    tax_applicable TINYINT(1) NULL COMMENT 'NULL = not confirmed, 0 = No tax deduction, 1 = Tax applies',
    tax_classification VARCHAR(30) NULL COMMENT 'Not Applicable, Non-VAT, or VAT',
    tax_base_amount DECIMAL(14,2) NULL COMMENT 'Confirmed tax base (Gross for Non-VAT; Gross/1.12 for VAT)',
    vat_withheld_amount DECIMAL(14,2) NULL COMMENT 'Confirmed VAT/Percentage tax withheld (3% Non-VAT or 5% VAT)',
    ewt_withheld_amount DECIMAL(14,2) NULL COMMENT 'Confirmed Expanded Withholding Tax (2% EWT)',
    total_withholding_amount DECIMAL(14,2) NULL COMMENT 'Confirmed total withholding taxes deducted',
    net_amount_due DECIMAL(14,2) NULL COMMENT 'Confirmed Net Amount Due reflected on the DV',

    -- =========================================================================
    -- 4. Accounting Entry Information (DV Section B)
    -- =========================================================================
    accounting_account_title VARCHAR(180) NULL COMMENT 'Primary debit account title in DV Section B',
    accounting_uacs_code VARCHAR(80) NULL COMMENT 'Accounting entry UACS code (VARCHAR preserves leading zeroes)',
    accounting_debit_amount DECIMAL(14,2) NULL COMMENT 'Accounting entry Debit amount',
    accounting_due_to_bir_amount DECIMAL(14,2) NULL COMMENT 'Credit amount for Due to BIR',
    accounting_cash_in_bank_amount DECIMAL(14,2) NULL COMMENT 'Credit amount for Cash in Bank',
    jev_number VARCHAR(60) NULL COMMENT 'Journal Entry Voucher (JEV) No. (VARCHAR preserves leading zeroes)',
    accounting_notes TEXT NULL COMMENT 'Additional accounting entry explanations or remarks',

    -- =========================================================================
    -- 5. Payment & Receipt Information (DV Section E)
    -- =========================================================================
    check_ada_reference_no VARCHAR(100) NULL COMMENT 'Check or ADA reference number (VARCHAR preserves leading zeroes)',
    payment_date DATE NULL COMMENT 'Date of Check / ADA payment',
    bank_name_account_no VARCHAR(180) NULL COMMENT 'Bank Name and Account Number (DV Section E)',
    receipt_reference VARCHAR(180) NULL COMMENT 'Official Receipt No. & Date / Other Supporting Documents reference',
    receipt_date DATE NULL COMMENT 'Date payment was received by payee',
    receipt_printed_name VARCHAR(180) NULL COMMENT 'Printed name of payee representative receiving payment',

    -- =========================================================================
    -- 6. Authorized Signatory Information (Confirmed Separately; No E-Signatures)
    -- =========================================================================
    burs_cert_a_name VARCHAR(150) NULL COMMENT 'BURS Box A printed name (Requesting Office)',
    burs_cert_a_position VARCHAR(150) NULL COMMENT 'BURS Box A official designation',
    burs_cert_b_name VARCHAR(150) NULL COMMENT 'BURS Box B printed name (Budget Unit)',
    burs_cert_b_position VARCHAR(150) NULL COMMENT 'BURS Box B official designation',
    dv_supervisor_name VARCHAR(150) NULL COMMENT 'DV Box A printed name (Immediate Supervisor)',
    dv_supervisor_position VARCHAR(150) NULL COMMENT 'DV Box A official designation',
    dv_accounting_cert_name VARCHAR(150) NULL COMMENT 'DV Box C printed name (Head, Accounting Unit / Authorized Rep)',
    dv_accounting_cert_position VARCHAR(150) NULL COMMENT 'DV Box C official designation',
    dv_approver_name VARCHAR(150) NULL COMMENT 'DV Box D printed name (Agency Head / Authorized Rep)',
    dv_approver_position VARCHAR(150) NULL COMMENT 'DV Box D official designation',

    -- =========================================================================
    -- 7. Draft Confirmation Tracking (Administrative Checkboxes Only)
    -- =========================================================================
    payee_confirmed TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 when CHR Personnel explicitly confirmed payee details',
    amount_confirmed TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 when CHR Personnel explicitly confirmed payable/utilization amounts',
    signatories_confirmed TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 when CHR Personnel reviewed signatory printed names/positions (physical signature still required)',

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_document_details_procurement FOREIGN KEY (procurement_id)
        REFERENCES procurements(id) ON DELETE CASCADE,

    INDEX idx_doc_details_burs_serial (burs_serial_no),
    INDEX idx_doc_details_dv_number (dv_number),
    INDEX idx_doc_details_ors_burs (ors_burs_number),
    INDEX idx_doc_details_check_ada (check_ada_reference_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
