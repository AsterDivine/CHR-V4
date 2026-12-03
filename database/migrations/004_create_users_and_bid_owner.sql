-- =============================================================================
-- CHR-CAR Centralized Procurement Tracking and Financial Monitoring System
-- File: database/migrations/004_create_users_and_bid_owner.sql
-- =============================================================================
--
-- PURPOSE:
-- Non-destructive migration that adds native account authentication support
-- for the two CHR-CAR system roles (`chr_personnel` and `bidder`) and links
-- newly submitted bidder quotations in `bids` to the submitting bidder account.
--
-- NON-DESTRUCTIVE SAFETY GUARANTEE:
-- - Does NOT DROP, TRUNCATE, DELETE, or reset any existing tables or records.
-- - Uses `CREATE TABLE IF NOT EXISTS users`.
-- - Uses MySQL `information_schema` checks before adding `bids.user_id`, its
--   index, and its foreign key so this script can be executed safely even if
--   partially or previously applied.
-- - Preserves all existing historical rows in `bids` with `user_id = NULL`.
--   Historical bids are NEVER automatically assigned to unrelated user accounts.
--
-- PREREQUISITES:
--   `database/schema.sql` has already been imported into `chr_procurement`.
--
-- USAGE:
--   mysql -u root -p chr_procurement < database/migrations/004_create_users_and_bid_owner.sql
-- =============================================================================

USE chr_procurement;

-- =============================================================================
-- 1. Create `users` table (two roles only: chr_personnel and bidder)
-- =============================================================================
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(60) NOT NULL UNIQUE COMMENT 'Unique login identifier (e.g., chr.officer1 or bidder.pinewood)',
    password_hash VARCHAR(255) NOT NULL COMMENT 'Bcrypt/Argon2 hash created via PHP password_hash(..., PASSWORD_DEFAULT)',
    full_name VARCHAR(150) NOT NULL COMMENT 'Full name of the CHR personnel or bidder representative',
    company_name VARCHAR(180) NULL COMMENT 'Supplier/company name (applicable to bidder accounts; NULL for chr_personnel)',
    role ENUM('chr_personnel', 'bidder') NOT NULL COMMENT 'Assigned system role; automatically loaded from MySQL upon login',
    is_active TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = active account allowed to sign in; 0 = disabled account',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_users_role (role),
    INDEX idx_users_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =============================================================================
-- 2. Add nullable `user_id` column to `bids` (preserving historical bids as NULL)
-- =============================================================================
SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'bids'
      AND column_name = 'user_id'
);

SET @add_col_sql := IF(
    @col_exists = 0,
    'ALTER TABLE bids ADD COLUMN user_id INT NULL COMMENT ''Optional FK to users.id for authenticated bidder submissions (NULL for historical pre-auth bids)'' AFTER procurement_id',
    'SELECT ''Column bids.user_id already exists — skipped'' AS migration_notice'
);

PREPARE stmt_add_col FROM @add_col_sql;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;


-- =============================================================================
-- 3. Add index on `bids.user_id` if not present
-- =============================================================================
SET @idx_exists := (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'bids'
      AND index_name = 'idx_bids_user_id'
);

SET @add_idx_sql := IF(
    @idx_exists = 0,
    'ALTER TABLE bids ADD INDEX idx_bids_user_id (user_id)',
    'SELECT ''Index idx_bids_user_id already exists — skipped'' AS migration_notice'
);

PREPARE stmt_add_idx FROM @add_idx_sql;
EXECUTE stmt_add_idx;
DEALLOCATE PREPARE stmt_add_idx;


-- =============================================================================
-- 4. Add foreign key `fk_bids_user` (`bids.user_id` -> `users.id`) if not present
--    Uses ON DELETE SET NULL so historical quotation records remain intact if
--    a user row is ever removed.
-- =============================================================================
SET @fk_exists := (
    SELECT COUNT(*)
    FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'bids'
      AND constraint_name = 'fk_bids_user'
      AND constraint_type = 'FOREIGN KEY'
);

SET @add_fk_sql := IF(
    @fk_exists = 0,
    'ALTER TABLE bids ADD CONSTRAINT fk_bids_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL',
    'SELECT ''Foreign key fk_bids_user already exists — skipped'' AS migration_notice'
);

PREPARE stmt_add_fk FROM @add_fk_sql;
EXECUTE stmt_add_fk;
DEALLOCATE PREPARE stmt_add_fk;
