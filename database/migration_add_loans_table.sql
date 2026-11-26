-- ============================================================================
-- FinSmart - Additive SQL Migration: Create Missing `loans` Table
-- Preserves all existing tables and data in `finsmart_db`.
-- Compatible with MySQL 8.0+ / MariaDB 10.4+ (XAMPP)
-- ============================================================================

USE `finsmart_db`;

CREATE TABLE IF NOT EXISTS `loans` (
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
