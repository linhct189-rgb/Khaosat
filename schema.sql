-- BCNC Z189 - MySQL 8.0 / MariaDB 10.6+ Database Schema
-- Import file nay trong phpMyAdmin (hoac de api.php tu dong tao bang khi chay lan dau)
-- Charset: utf8mb4_unicode_ci

CREATE TABLE IF NOT EXISTS `bcnc_state` (
  `state_key` VARCHAR(64) NOT NULL,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `payload_json` LONGTEXT NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`state_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bcnc_users` (
  `id` VARCHAR(64) NOT NULL,
  `username` VARCHAR(64) NOT NULL,
  `full_name` VARCHAR(191) NOT NULL,
  `title` VARCHAR(191) NOT NULL DEFAULT '',
  `role` VARCHAR(32) NOT NULL DEFAULT 'statistician',
  `assigned_depts_json` TEXT NOT NULL,
  `permissions_json` TEXT NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `password_hash` VARCHAR(255) NOT NULL,
  `password_salt` VARCHAR(64) NOT NULL DEFAULT 'php_bcrypt',
  `created_at` VARCHAR(40) NOT NULL,
  `updated_at` VARCHAR(40) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_bcnc_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bcnc_audit_logs` (
  `id` VARCHAR(64) NOT NULL,
  `at` VARCHAR(40) NOT NULL,
  `user_id` VARCHAR(64) NOT NULL,
  `username` VARCHAR(64) NOT NULL,
  `full_name` VARCHAR(191) NOT NULL,
  `role` VARCHAR(32) NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `target_date` VARCHAR(16) DEFAULT NULL,
  `target_dept` VARCHAR(128) DEFAULT NULL,
  `summary` TEXT NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bcnc_audit_at` (`at`),
  KEY `idx_bcnc_audit_dept` (`target_dept`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bcnc_labor_daily_summary` (
  `report_date` VARCHAR(16) NOT NULL,
  `dept` VARCHAR(128) NOT NULL,
  `row_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `approval_status` VARCHAR(24) NOT NULL DEFAULT 'draft',
  `updated_by` VARCHAR(191) NOT NULL DEFAULT '',
  `updated_at` VARCHAR(40) NOT NULL,
  PRIMARY KEY (`report_date`, `dept`),
  KEY `idx_bcnc_summary_date` (`report_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
