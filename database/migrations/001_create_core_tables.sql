-- ============================================================================
-- Migration 001: Create Core 8 FinSmart Tables (Idempotent & Non-Destructive)
-- Preserves all existing tables and data in `finsmart_db`.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `users` (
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

CREATE TABLE IF NOT EXISTS `accounts` (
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

CREATE TABLE IF NOT EXISTS `transactions` (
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

CREATE TABLE IF NOT EXISTS `savings_goals` (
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

CREATE TABLE IF NOT EXISTS `monthly_budgets` (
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

CREATE TABLE IF NOT EXISTS `scheduled_transfers` (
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

CREATE TABLE IF NOT EXISTS `fraud_alerts` (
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

CREATE TABLE IF NOT EXISTS `notifications` (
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
