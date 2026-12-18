-- WeTicaret Central Vendor Control Plane (crm.weticaret.com.tr) Schema

CREATE TABLE IF NOT EXISTS `crm_admins` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `full_name` VARCHAR(140) NOT NULL,
    `email` VARCHAR(190) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(40) NOT NULL DEFAULT 'super_admin',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_tenants` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `company_name` VARCHAR(180) NOT NULL,
    `contact_name` VARCHAR(140) NOT NULL DEFAULT '',
    `email` VARCHAR(190) NOT NULL DEFAULT '',
    `phone` VARCHAR(40) NULL,
    `domain` VARCHAR(190) NOT NULL UNIQUE,
    `server_ip` VARCHAR(64) NULL,
    `plan_code` ENUM('starter', 'pro', 'enterprise') NOT NULL DEFAULT 'pro',
    `installed_version` VARCHAR(32) NOT NULL DEFAULT '2.0.0',
    `status` ENUM('active', 'suspended', 'expired') NOT NULL DEFAULT 'active',
    `annual_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `renewal_date` DATE NULL,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_apps` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `slug` VARCHAR(80) NOT NULL UNIQUE,
    `name` VARCHAR(160) NOT NULL,
    `category` VARCHAR(60) NOT NULL DEFAULT 'Uygulamalar',
    `price_monthly` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `price_yearly` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_licenses` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NOT NULL,
    `module_slug` VARCHAR(80) NOT NULL,
    `license_key` VARCHAR(64) NOT NULL UNIQUE,
    `domain` VARCHAR(190) NOT NULL,
    `status` ENUM('active', 'suspended', 'revoked', 'expired') NOT NULL DEFAULT 'active',
    `starts_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `last_verified_at` DATETIME NULL,
    `verify_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    INDEX `idx_lic_lookup` (`license_key`, `module_slug`, `status`),
    INDEX `idx_lic_tenant` (`tenant_id`),
    CONSTRAINT `fk_lic_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `crm_tenants`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_license_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `license_key` VARCHAR(64) NOT NULL,
    `module_slug` VARCHAR(80) NOT NULL,
    `domain` VARCHAR(190) NOT NULL,
    `ip_address` VARCHAR(64) NULL,
    `valid` TINYINT(1) NOT NULL DEFAULT 0,
    `message` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL,
    INDEX `idx_ll_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_releases` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `version` VARCHAR(32) NOT NULL UNIQUE,
    `channel` ENUM('stable', 'beta') NOT NULL DEFAULT 'stable',
    `download_url` VARCHAR(500) NOT NULL,
    `changelog` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `released_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_invoices` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NOT NULL,
    `invoice_no` VARCHAR(64) NOT NULL UNIQUE,
    `description` VARCHAR(255) NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `currency` CHAR(3) NOT NULL DEFAULT 'TRY',
    `due_date` DATE NOT NULL,
    `paid_at` DATETIME NULL,
    `status` ENUM('unpaid', 'paid', 'cancelled') NOT NULL DEFAULT 'unpaid',
    `created_at` DATETIME NOT NULL,
    INDEX `idx_ci_tenant` (`tenant_id`, `status`),
    CONSTRAINT `fk_ci_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `crm_tenants`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_support_tickets` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NULL,
    `domain` VARCHAR(190) NOT NULL DEFAULT '',
    `subject` VARCHAR(220) NOT NULL,
    `message` TEXT NOT NULL,
    `priority` ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    `status` ENUM('open', 'answered', 'closed') NOT NULL DEFAULT 'open',
    `admin_reply` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    INDEX `idx_st_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
