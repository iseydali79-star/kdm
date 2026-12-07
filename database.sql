-- =====================================================================
-- ساختار دیتابیس سامانه فرمولاسیون، بچینگ و کنترل موجودی انبار خوراک دام
-- آماده ایمپورت مستقیم در phpMyAdmin هاست اشتراکی (بدون CREATE DATABASE / USE)
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+03:30';

-- ۱. جدول تنظیمات سامانه
CREATE TABLE IF NOT EXISTS `settings` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` VARCHAR(255) NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۲. جدول کاربران و سطوح دسترسی (RBAC)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `full_name` VARCHAR(120) NOT NULL,
    `username` VARCHAR(60) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('admin', 'planner', 'operator') NOT NULL DEFAULT 'operator',
    `permissions_json` TEXT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۳. جدول محصولات / مواد اولیه انبار
CREATE TABLE IF NOT EXISTS `products` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(150) NOT NULL,
    `unit` VARCHAR(30) NOT NULL DEFAULT 'کیلوگرم',
    `current_stock` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `min_stock` DECIMAL(14,2) NOT NULL DEFAULT 500.00,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_products_name` (`name`),
    KEY `idx_products_active` (`is_active`),
    CONSTRAINT `fk_products_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۴. جدول فرمول‌ها و بچ‌های تولید روزانه
CREATE TABLE IF NOT EXISTS `production_batches` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `batch_code` VARCHAR(40) NOT NULL,
    `title` VARCHAR(180) NOT NULL,
    `batch_date` DATE NOT NULL,
    `total_input_kg` DECIMAL(14,2) NOT NULL,
    `waste_percent` DECIMAL(5,2) NOT NULL DEFAULT 2.00,
    `waste_kg` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `net_output_kg` DECIMAL(14,2) NOT NULL,
    `status` ENUM('pending', 'executed', 'cancelled') NOT NULL DEFAULT 'pending',
    `notes` VARCHAR(500) NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `executed_by` INT UNSIGNED NULL,
    `executed_at` DATETIME NULL,
    `cancelled_by` INT UNSIGNED NULL,
    `cancelled_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_batch_code` (`batch_code`),
    KEY `idx_batch_date` (`batch_date`),
    KEY `idx_batch_status` (`status`),
    CONSTRAINT `fk_batches_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`),
    CONSTRAINT `fk_batches_executed_by` FOREIGN KEY (`executed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_batches_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۵. جدول ریز اقلام هر فرمول تولید
CREATE TABLE IF NOT EXISTS `batch_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `batch_id` INT UNSIGNED NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `product_name_snapshot` VARCHAR(150) NOT NULL,
    `quantity_kg` DECIMAL(14,2) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_batch_items_batch` (`batch_id`),
    KEY `idx_batch_items_product` (`product_id`),
    CONSTRAINT `fk_batch_items_batch` FOREIGN KEY (`batch_id`) REFERENCES `production_batches`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_batch_items_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۶. جدول کاردکس و تراکنش‌های انبار (Inventory Transactions)
CREATE TABLE IF NOT EXISTS `stock_logs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id` INT UNSIGNED NOT NULL,
    `change_type` ENUM('opening', 'in', 'out_manual', 'out_production') NOT NULL,
    `change_amount` DECIMAL(14,2) NOT NULL,
    `balance_before` DECIMAL(14,2) NOT NULL,
    `balance_after` DECIMAL(14,2) NOT NULL,
    `batch_id` INT UNSIGNED NULL,
    `note` VARCHAR(255) NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_stock_logs_product` (`product_id`),
    KEY `idx_stock_logs_created` (`created_at`),
    KEY `idx_stock_logs_batch` (`batch_id`),
    CONSTRAINT `fk_stock_logs_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`),
    CONSTRAINT `fk_stock_logs_batch` FOREIGN KEY (`batch_id`) REFERENCES `production_batches`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_stock_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ۷. جدول لاگ فعالیت‌های مدیریتی (Audit Log)
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NULL,
    `user_name` VARCHAR(120) NOT NULL,
    `action_type` VARCHAR(60) NOT NULL,
    `description` VARCHAR(500) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_created` (`created_at`),
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- داده‌های اولیه (تنظیمات، حساب مدیر پیش‌فرض، مواد اولیه نمونه + کاردکس اولیه)
-- =====================================================================

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
('company_name', 'سامانه مدیریت تولید و انبار خوراک دام'),
('default_waste_percent', '2'),
('system_locked', '0'),
('app_version', '1.1.0');

-- حساب مدیر کل پیش‌فرض: نام کاربری admin / رمز عبور 1234 (هش امن bcrypt)
INSERT IGNORE INTO `users` (`id`, `full_name`, `username`, `password_hash`, `role`, `permissions_json`, `is_active`) VALUES
(1, 'مدیر کل سامانه', 'admin', '$2y$10$1KU0UdPW1KWlVRe5jwvmZOOM1MnmKoBaTQCpClFeSzpFahmArsVUG', 'admin', '{"create_batch":true,"execute_batch":true,"manage_stock":true,"manage_products":true,"view_reports":true,"view_audit":true,"manage_settings":true,"manage_users":true,"manage_updates":true}', 1);

-- مواد اولیه نمونه برای شروع سریع
INSERT IGNORE INTO `products` (`id`, `name`, `unit`, `current_stock`, `min_stock`, `is_active`, `created_by`) VALUES
(1, 'جو', 'کیلوگرم', 10000.00, 1500.00, 1, 1),
(2, 'ذرت دامی', 'کیلوگرم', 8500.00, 1500.00, 1, 1),
(3, 'پرک جو', 'کیلوگرم', 350.00, 500.00, 1, 1),
(4, 'کنجاله سویا', 'کیلوگرم', 4200.00, 800.00, 1, 1),
(5, 'مکمل X', 'کیلوگرم', 600.00, 150.00, 1, 1),
(6, 'مکمل Y', 'کیلوگرم', 120.00, 150.00, 1, 1);

-- ثبت تراکنش افتتاحیه در کاردکس انبار برای تطابق کامل موجودی
INSERT IGNORE INTO `stock_logs` (`id`, `product_id`, `change_type`, `change_amount`, `balance_before`, `balance_after`, `batch_id`, `note`, `user_id`) VALUES
(1, 1, 'opening', 10000.00, 0.00, 10000.00, NULL, 'موجودی اولیه افتتاحیه', 1),
(2, 2, 'opening', 8500.00, 0.00, 8500.00, NULL, 'موجودی اولیه افتتاحیه', 1),
(3, 3, 'opening', 350.00, 0.00, 350.00, NULL, 'موجودی اولیه افتتاحیه', 1),
(4, 4, 'opening', 4200.00, 0.00, 4200.00, NULL, 'موجودی اولیه افتتاحیه', 1),
(5, 5, 'opening', 600.00, 0.00, 600.00, NULL, 'موجودی اولیه افتتاحیه', 1),
(6, 6, 'opening', 120.00, 0.00, 120.00, NULL, 'موجودی اولیه افتتاحیه', 1);
