-- ============================================================================
-- FinSmart Smart Banking Management System - Complete MySQL Schema & Seed Data
-- Target: MySQL 8.0+ / MariaDB 10.4+ (XAMPP)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `finsmart_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `finsmart_db`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `schema_migrations`;
DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `support_tickets`;
DROP TABLE IF EXISTS `loans`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `fraud_alerts`;
DROP TABLE IF EXISTS `scheduled_transfers`;
DROP TABLE IF EXISTS `monthly_budgets`;
DROP TABLE IF EXISTS `savings_goals`;
DROP TABLE IF EXISTS `transactions`;
DROP TABLE IF EXISTS `accounts`;
DROP TABLE IF EXISTS `users`;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- 1. Users Table
--    Stores admins and customers, bcrypt password hashes (PHP password_hash),
--    and customer onboarding approval status (pending, approved, rejected).
-- ============================================================================
CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(25) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'Generated via PHP password_hash()',
  `role` ENUM('admin', 'customer') NOT NULL DEFAULT 'customer',
  `approval_status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `account_status` ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
  `address` VARCHAR(255) DEFAULT NULL,
  `date_of_birth` DATE DEFAULT NULL,
  `national_id` VARCHAR(50) DEFAULT NULL,
  `approved_by` BIGINT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_approval` (`role`, `approval_status`),
  KEY `idx_users_phone` (`phone`),
  KEY `idx_users_approved_by` (`approved_by`),
  CONSTRAINT `fk_users_approved_by`
    FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 2. Accounts Table
--    Stores customer bank accounts with DECIMAL monetary precision and
--    approval / operational status.
-- ============================================================================
CREATE TABLE `accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `account_number` VARCHAR(24) NOT NULL,
  `account_type` ENUM('checking', 'savings', 'business') NOT NULL DEFAULT 'checking',
  `balance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `currency` CHAR(3) NOT NULL DEFAULT 'USD',
  `interest_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.50,
  `daily_transfer_limit` DECIMAL(15,2) NOT NULL DEFAULT 10000.00,
  `approval_status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `status` ENUM('active', 'frozen', 'closed') NOT NULL DEFAULT 'active',
  `last_interest_date` DATE DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounts_number` (`account_number`),
  KEY `idx_accounts_user_id` (`user_id`),
  KEY `idx_accounts_approval_status` (`approval_status`, `status`),
  CONSTRAINT `chk_accounts_balance_nonneg` CHECK (`balance` >= 0.00),
  CONSTRAINT `chk_accounts_limit_pos` CHECK (`daily_transfer_limit` > 0.00),
  CONSTRAINT `fk_accounts_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. Transactions Table
--    Immutable-style ledger recording deposits, outgoing transfers, and
--    incoming received transfers with categories and fraud risk status.
-- ============================================================================
CREATE TABLE `transactions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reference_no` VARCHAR(32) NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `related_account_id` BIGINT UNSIGNED DEFAULT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `transaction_type` ENUM('deposit', 'transfer', 'received') NOT NULL,
  `category` ENUM('Food', 'Bills', 'Education', 'Shopping', 'Others') NOT NULL DEFAULT 'Others',
  `amount` DECIMAL(15,2) NOT NULL,
  `fee` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `balance_before` DECIMAL(15,2) NOT NULL,
  `balance_after` DECIMAL(15,2) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `fraud_risk_status` ENUM('low', 'medium', 'high', 'blocked') NOT NULL DEFAULT 'low',
  `status` ENUM('completed', 'pending', 'failed', 'reversed') NOT NULL DEFAULT 'completed',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_transactions_ref` (`reference_no`),
  KEY `idx_txn_account_created` (`account_id`, `created_at`),
  KEY `idx_txn_user_type` (`user_id`, `transaction_type`),
  KEY `idx_txn_category` (`category`),
  KEY `idx_txn_fraud_risk` (`fraud_risk_status`),
  KEY `idx_txn_related_account` (`related_account_id`),
  CONSTRAINT `chk_txn_amount_pos` CHECK (`amount` > 0.00),
  CONSTRAINT `chk_txn_fee_nonneg` CHECK (`fee` >= 0.00),
  CONSTRAINT `fk_txn_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_txn_related_account`
    FOREIGN KEY (`related_account_id`) REFERENCES `accounts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_txn_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. Savings Goals Table
--    Tracks customer financial targets linked to specific bank accounts.
-- ============================================================================
CREATE TABLE `savings_goals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `goal_name` VARCHAR(120) NOT NULL,
  `target_amount` DECIMAL(15,2) NOT NULL,
  `current_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `target_date` DATE DEFAULT NULL,
  `status` ENUM('active', 'paused', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_goals_user_status` (`user_id`, `status`),
  KEY `idx_goals_account` (`account_id`),
  CONSTRAINT `chk_goals_target_pos` CHECK (`target_amount` > 0.00),
  CONSTRAINT `chk_goals_current_nonneg` CHECK (`current_amount` >= 0.00),
  CONSTRAINT `fk_goals_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_goals_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 5. Monthly Budgets Table
--    Stores per-user, per-category monthly spending caps and utilization.
-- ============================================================================
CREATE TABLE `monthly_budgets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `category` ENUM('Food', 'Bills', 'Education', 'Shopping', 'Others') NOT NULL,
  `budget_month` CHAR(7) NOT NULL COMMENT 'Format: YYYY-MM',
  `budget_limit` DECIMAL(15,2) NOT NULL,
  `spent_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `alert_threshold_pct` DECIMAL(5,2) NOT NULL DEFAULT 80.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budgets_user_cat_month` (`user_id`, `category`, `budget_month`),
  KEY `idx_budgets_month` (`budget_month`),
  CONSTRAINT `chk_budgets_limit_pos` CHECK (`budget_limit` > 0.00),
  CONSTRAINT `chk_budgets_spent_nonneg` CHECK (`spent_amount` >= 0.00),
  CONSTRAINT `fk_budgets_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 6. Scheduled Transfers Table
--    Standing orders processed automatically by scheduled cron jobs.
-- ============================================================================
CREATE TABLE `scheduled_transfers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `from_account_id` BIGINT UNSIGNED NOT NULL,
  `to_account_id` BIGINT UNSIGNED NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `category` ENUM('Food', 'Bills', 'Education', 'Shopping', 'Others') NOT NULL DEFAULT 'Bills',
  `frequency` ENUM('once', 'daily', 'weekly', 'monthly', 'yearly') NOT NULL DEFAULT 'once',
  `description` VARCHAR(255) DEFAULT NULL,
  `next_run_date` DATE NOT NULL,
  `last_run_at` DATETIME DEFAULT NULL,
  `status` ENUM('active', 'paused', 'completed', 'failed', 'cancelled') NOT NULL DEFAULT 'active',
  `failure_reason` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sched_due` (`status`, `next_run_date`),
  KEY `idx_sched_user` (`user_id`),
  KEY `idx_sched_from` (`from_account_id`),
  KEY `idx_sched_to` (`to_account_id`),
  CONSTRAINT `chk_sched_amount_pos` CHECK (`amount` > 0.00),
  CONSTRAINT `fk_sched_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sched_from_account`
    FOREIGN KEY (`from_account_id`) REFERENCES `accounts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sched_to_account`
    FOREIGN KEY (`to_account_id`) REFERENCES `accounts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 7. Fraud Alerts Table
--    Monitors suspicious transactions/accounts with risk scoring and review workflow.
-- ============================================================================
CREATE TABLE `fraud_alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `transaction_id` BIGINT UNSIGNED DEFAULT NULL,
  `alert_type` VARCHAR(80) NOT NULL,
  `risk_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `risk_level` ENUM('low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'medium',
  `fraud_status` ENUM('flagged', 'under_review', 'confirmed_fraud', 'false_positive', 'resolved') NOT NULL DEFAULT 'flagged',
  `description` VARCHAR(255) NOT NULL,
  `reviewed_by` BIGINT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `resolution_notes` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fraud_status_risk` (`fraud_status`, `risk_level`),
  KEY `idx_fraud_user` (`user_id`),
  KEY `idx_fraud_account` (`account_id`),
  KEY `idx_fraud_txn` (`transaction_id`),
  KEY `idx_fraud_reviewer` (`reviewed_by`),
  CONSTRAINT `chk_fraud_score_range` CHECK (`risk_score` <= 100),
  CONSTRAINT `fk_fraud_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_fraud_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_fraud_txn`
    FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_fraud_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 8. Notifications Table
--    In-app alerts for transaction confirmations, approvals, budgets, and fraud.
-- ============================================================================
CREATE TABLE `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `related_transaction_id` BIGINT UNSIGNED DEFAULT NULL,
  `related_fraud_alert_id` BIGINT UNSIGNED DEFAULT NULL,
  `title` VARCHAR(120) NOT NULL,
  `message` VARCHAR(255) NOT NULL,
  `type` ENUM('info', 'success', 'warning', 'danger') NOT NULL DEFAULT 'info',
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `read_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_user_read` (`user_id`, `is_read`, `created_at`),
  KEY `idx_notif_txn` (`related_transaction_id`),
  KEY `idx_notif_alert` (`related_fraud_alert_id`),
  CONSTRAINT `fk_notif_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_notif_txn`
    FOREIGN KEY (`related_transaction_id`) REFERENCES `transactions` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_notif_alert`
    FOREIGN KEY (`related_fraud_alert_id`) REFERENCES `fraud_alerts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 9. Loans Table
--    Customer loan applications, underwriting status, and repayment tracking.
-- ============================================================================
CREATE TABLE `loans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `loan_reference` VARCHAR(32) NOT NULL,
  `loan_type` ENUM('personal', 'home', 'auto', 'education', 'business') NOT NULL DEFAULT 'personal',
  `principal_amount` DECIMAL(15,2) NOT NULL,
  `interest_rate` DECIMAL(5,2) NOT NULL,
  `term_months` SMALLINT UNSIGNED NOT NULL,
  `monthly_payment` DECIMAL(15,2) NOT NULL,
  `remaining_balance` DECIMAL(15,2) NOT NULL,
  `purpose` VARCHAR(255) NOT NULL,
  `status` ENUM('pending', 'approved', 'rejected', 'paid_off') NOT NULL DEFAULT 'pending',
  `reviewed_by` BIGINT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_loans_reference` (`loan_reference`),
  KEY `idx_loans_user_status` (`user_id`, `status`, `created_at`),
  KEY `idx_loans_account` (`account_id`),
  KEY `idx_loans_reviewer` (`reviewed_by`),
  CONSTRAINT `chk_loans_principal_pos` CHECK (`principal_amount` > 0.00),
  CONSTRAINT `chk_loans_rate_nonneg` CHECK (`interest_rate` >= 0.00),
  CONSTRAINT `chk_loans_term_pos` CHECK (`term_months` > 0),
  CONSTRAINT `chk_loans_payment_pos` CHECK (`monthly_payment` > 0.00),
  CONSTRAINT `chk_loans_remaining_nonneg` CHECK (`remaining_balance` >= 0.00),
  CONSTRAINT `fk_loans_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_loans_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_loans_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 10. Support Tickets Table
--     Customer support inquiries and administrator resolution workflow.
-- ============================================================================
CREATE TABLE `support_tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `subject` VARCHAR(150) NOT NULL,
  `category` ENUM('account', 'transaction', 'loan', 'security', 'general') NOT NULL DEFAULT 'general',
  `message` TEXT NOT NULL,
  `status` ENUM('open', 'in_progress', 'resolved') NOT NULL DEFAULT 'open',
  `admin_reply` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tickets_user_created` (`user_id`, `created_at`),
  KEY `idx_tickets_status_created` (`status`, `created_at`),
  CONSTRAINT `fk_tickets_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 11. Audit Logs Table
--     Security, authentication, and administrative action trail.
-- ============================================================================
CREATE TABLE `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `action` VARCHAR(80) NOT NULL,
  `details` VARCHAR(255) DEFAULT NULL,
  `ip_address` VARCHAR(45) NOT NULL DEFAULT '0.0.0.0',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_user_created` (`user_id`, `created_at`),
  KEY `idx_audit_created` (`created_at`),
  CONSTRAINT `fk_audit_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 12. Schema Migrations Tracking Table
--     Used by database/migrate.php for safe, repeatable CLI migrations.
-- ============================================================================
CREATE TABLE `schema_migrations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(20) NOT NULL,
  `filename` VARCHAR(180) NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `status` ENUM('started', 'applied', 'failed') NOT NULL DEFAULT 'started',
  `executed_at` DATETIME DEFAULT NULL,
  `execution_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `error_message` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schema_migrations_version` (`version`),
  UNIQUE KEY `uq_schema_migrations_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Seed Data
-- Admin password    : Admin@123    (bcrypt via PHP password_hash)
-- Customer password : Customer@123 (bcrypt via PHP password_hash)
-- ============================================================================

INSERT INTO `users` (`id`, `full_name`, `email`, `phone`, `password_hash`, `role`, `approval_status`, `account_status`, `address`, `date_of_birth`, `national_id`, `approved_by`, `approved_at`) VALUES
(1, 'Marcus Vance',  'admin@finsmart.com', '+1-555-0100', '$2y$12$tBKkITEegEWR.QCkv4csJu8y7NqJe5hyjT2fQDd3KiVU1gfE7uQ6e', 'admin',    'approved', 'active', '100 FinSmart Plaza, New York, NY',  '1986-04-12', 'ADM-9001',   NULL, NOW()),
(2, 'Alice Johnson', 'alice@finsmart.com', '+1-555-0142', '$2y$12$dqYe5yVwSvqjDAa9AdYt0.G9dgG0qAvJxHeAn6fIjL3JeFnwKUiuG', 'customer', 'approved', 'active', '428 Maple Avenue, Austin, TX',      '1993-08-21', 'NID-448210', 1,    DATE_SUB(NOW(), INTERVAL 90 DAY)),
(3, 'Bob Martinez',  'bob@finsmart.com',   '+1-555-0188', '$2y$12$dqYe5yVwSvqjDAa9AdYt0.G9dgG0qAvJxHeAn6fIjL3JeFnwKUiuG', 'customer', 'approved', 'active', '791 Cedar Street, Seattle, WA',     '1990-11-03', 'NID-773912', 1,    DATE_SUB(NOW(), INTERVAL 60 DAY)),
(4, 'Clara Chen',    'clara@finsmart.com', '+1-555-0195', '$2y$12$dqYe5yVwSvqjDAa9AdYt0.G9dgG0qAvJxHeAn6fIjL3JeFnwKUiuG', 'customer', 'pending',  'active', '215 Harbor Blvd, San Diego, CA',    '1995-02-17', 'NID-619405', NULL, NULL),
(5, 'Devon Brooks',  'devon@finsmart.com', '+1-555-0177', '$2y$12$dqYe5yVwSvqjDAa9AdYt0.G9dgG0qAvJxHeAn6fIjL3JeFnwKUiuG', 'customer', 'rejected', 'suspended', '88 Pine Lane, Denver, CO',       '1989-06-30', 'NID-330184', 1,    DATE_SUB(NOW(), INTERVAL 10 DAY));

INSERT INTO `accounts` (`id`, `user_id`, `account_number`, `account_type`, `balance`, `currency`, `interest_rate`, `daily_transfer_limit`, `approval_status`, `status`, `last_interest_date`) VALUES
(1, 2, 'FS1000001001', 'checking', 8450.75,  'USD', 0.50, 10000.00, 'approved', 'active', DATE_SUB(CURDATE(), INTERVAL 1 MONTH)),
(2, 2, 'FS1000001002', 'savings',  24600.00, 'USD', 4.25, 15000.00, 'approved', 'active', DATE_SUB(CURDATE(), INTERVAL 1 MONTH)),
(3, 3, 'FS1000002001', 'checking', 5320.50,  'USD', 0.50, 10000.00, 'approved', 'active', DATE_SUB(CURDATE(), INTERVAL 1 MONTH)),
(4, 3, 'FS1000002002', 'business', 18900.00, 'USD', 1.50, 25000.00, 'approved', 'active', DATE_SUB(CURDATE(), INTERVAL 1 MONTH)),
(5, 4, 'FS1000003001', 'checking', 0.00,     'USD', 0.50, 10000.00, 'pending',  'frozen', NULL),
(6, 5, 'FS1000004001', 'checking', 0.00,     'USD', 0.50, 10000.00, 'rejected', 'closed', NULL);

INSERT INTO `transactions` (`id`, `reference_no`, `account_id`, `related_account_id`, `user_id`, `transaction_type`, `category`, `amount`, `fee`, `balance_before`, `balance_after`, `description`, `fraud_risk_status`, `status`, `created_at`) VALUES
(1, 'TXN2026000001', 1, NULL, 2, 'deposit',  'Others',    5400.00, 0.00, 3920.75,  9320.75,  'Monthly Payroll Direct Deposit',          'low',    'completed', DATE_SUB(NOW(), INTERVAL 25 DAY)),
(2, 'TXN2026000002', 1, NULL, 2, 'transfer', 'Bills',     1450.00, 0.00, 9320.75,  7870.75,  'Monthly Apartment Rent & Utilities',      'low',    'completed', DATE_SUB(NOW(), INTERVAL 20 DAY)),
(3, 'TXN2026000003', 1, NULL, 2, 'transfer', 'Food',       185.00, 0.00, 7870.75,  7685.75,  'FreshMart Groceries & Dining',            'low',    'completed', DATE_SUB(NOW(), INTERVAL 14 DAY)),
(4, 'TXN2026000004', 1, NULL, 2, 'transfer', 'Education',  320.00, 0.00, 7685.75,  7365.75,  'Online FinTech Certification Course',     'low',    'completed', DATE_SUB(NOW(), INTERVAL 10 DAY)),
(5, 'TXN2026000005', 1, NULL, 2, 'transfer', 'Shopping',   415.00, 0.00, 7365.75,  6950.75,  'Home Office Electronics Purchase',        'low',    'completed', DATE_SUB(NOW(), INTERVAL 7 DAY)),
(6, 'TXN2026000006', 1, 3,    2, 'transfer', 'Others',     650.00, 0.00, 6950.75,  6300.75,  'Project Reimbursement Sent to Bob',       'medium', 'completed', DATE_SUB(NOW(), INTERVAL 5 DAY)),
(7, 'TXN2026000007', 3, 1,    3, 'received', 'Others',     650.00, 0.00, 4670.50,  5320.50,  'Project Reimbursement Received from Alice','low',   'completed', DATE_SUB(NOW(), INTERVAL 5 DAY)),
(8, 'TXN2026000008', 1, NULL, 2, 'deposit',  'Others',    2150.00, 0.00, 6300.75,  8450.75,  'Consulting Invoice Settlement',           'low',    'completed', DATE_SUB(NOW(), INTERVAL 2 DAY)),
(9, 'TXN2026000009', 4, NULL, 3, 'transfer', 'Shopping',  8900.00, 0.00, 27800.00, 18900.00, 'Large Overseas Vendor Hardware Order',    'high',   'pending',   DATE_SUB(NOW(), INTERVAL 1 DAY));

INSERT INTO `savings_goals` (`user_id`, `account_id`, `goal_name`, `target_amount`, `current_amount`, `target_date`, `status`) VALUES
(2, 2, 'Emergency Reserve (6 Months)', 25000.00, 18500.00, DATE_ADD(CURDATE(), INTERVAL 180 DAY), 'active'),
(2, 2, 'Professional MBA Tuition',      8000.00,  6100.00, DATE_ADD(CURDATE(), INTERVAL 240 DAY), 'active'),
(3, 3, 'Studio Equipment Fund',         6000.00,  2200.00, DATE_ADD(CURDATE(), INTERVAL 120 DAY), 'active');

INSERT INTO `monthly_budgets` (`user_id`, `category`, `budget_month`, `budget_limit`, `spent_amount`, `alert_threshold_pct`) VALUES
(2, 'Food',      DATE_FORMAT(CURDATE(), '%Y-%m'),  600.00, 185.00, 80.00),
(2, 'Bills',     DATE_FORMAT(CURDATE(), '%Y-%m'), 1600.00, 1450.00, 85.00),
(2, 'Education', DATE_FORMAT(CURDATE(), '%Y-%m'),  400.00, 320.00, 80.00),
(2, 'Shopping',  DATE_FORMAT(CURDATE(), '%Y-%m'),  500.00, 415.00, 80.00),
(2, 'Others',    DATE_FORMAT(CURDATE(), '%Y-%m'),  800.00, 650.00, 80.00);

INSERT INTO `scheduled_transfers` (`user_id`, `from_account_id`, `to_account_id`, `amount`, `category`, `frequency`, `description`, `next_run_date`, `status`) VALUES
(2, 1, 2, 500.00, 'Others', 'monthly', 'Monthly Auto-Save to High-Yield Savings', DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'active'),
(3, 3, 1, 250.00, 'Bills',  'monthly', 'Shared Office Rent Split',                CURDATE(), 'active');

INSERT INTO `fraud_alerts` (`id`, `user_id`, `account_id`, `transaction_id`, `alert_type`, `risk_score`, `risk_level`, `fraud_status`, `description`, `reviewed_by`, `reviewed_at`, `resolution_notes`) VALUES
(1, 3, 4, 9, 'HIGH_VALUE_TRANSFER', 84, 'high', 'flagged', 'High-value $8,900.00 Shopping transfer flagged for manual compliance check.', NULL, NULL, NULL),
(2, 2, 1, 6, 'NEW_RECIPIENT_MEDIUM', 42, 'medium', 'resolved', 'First-time transfer of $650.00 to internal peer account FS1000002001 verified.', 1, DATE_SUB(NOW(), INTERVAL 4 DAY), 'Confirmed legitimate peer reimbursement');

INSERT INTO `notifications` (`user_id`, `related_transaction_id`, `related_fraud_alert_id`, `title`, `message`, `type`, `is_read`, `read_at`) VALUES
(2, 8, NULL, 'Deposit Credited',         'Your consulting deposit of $2,150.00 was credited to FS1000001001.', 'success', 0, NULL),
(2, 2, NULL, 'Bills Budget Alert (90%)', 'You have spent $1,450.00 of your $1,600.00 Bills budget this month.', 'warning', 0, NULL),
(3, 9, 1,    'Security Verification Needed', 'Your $8,900.00 transaction (TXN2026000009) is pending fraud review.', 'danger', 0, NULL),
(3, 7, NULL, 'Funds Received',           'You received $650.00 from Alice Johnson (Ref: TXN2026000007).', 'success', 1, DATE_SUB(NOW(), INTERVAL 4 DAY));
