-- =============================================================================
-- CHR-CAR Centralized Procurement System - Non-Destructive Migration 002
-- File: database/migrations/002_create_ai_review_logs.sql
-- =============================================================================
-- PURPOSE:
-- Adds an optional read-only archive table `ai_review_logs` to record past
-- AI-assisted advisory reviews requested by CHR Personnel.
--
-- SAFETY NOTE:
-- This table ONLY stores advisory review snapshots for demonstration and
-- transparency. It never modifies or approves records in `procurements`,
-- `bids`, or `transaction_history`.
-- =============================================================================

USE chr_procurement;

CREATE TABLE IF NOT EXISTS ai_review_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    procurement_id INT NULL,
    review_scope VARCHAR(30) NOT NULL DEFAULT 'single',
    model_used VARCHAR(80) NOT NULL,
    overall_status VARCHAR(30) NOT NULL DEFAULT 'Needs Review',
    warning_count INT NOT NULL DEFAULT 0,
    attention_count INT NOT NULL DEFAULT 0,
    info_count INT NOT NULL DEFAULT 0,
    summary_text TEXT NULL,
    findings_json LONGTEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ai_reviews_procurement FOREIGN KEY (procurement_id)
        REFERENCES procurements(id) ON DELETE SET NULL,
    INDEX idx_ai_reviews_procurement (procurement_id),
    INDEX idx_ai_reviews_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
