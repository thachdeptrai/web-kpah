-- Shop Combo gia re (mua bang vi VND team_user.vnd, gui qua thang vao Hom thu game kpah_mail).
-- Dat trong database phu InnoDB `kpah_points` (cung may chu MariaDB voi DB game) de khong lam ban schema game.
-- Chay duoc nhieu lan an toan (idempotent).

CREATE DATABASE IF NOT EXISTS `kpah_points` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `kpah_points`;

CREATE TABLE IF NOT EXISTS `kp_combo_packages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(100) NOT NULL,
  `badge_text` VARCHAR(40) NOT NULL DEFAULT '',
  `description` VARCHAR(500) NOT NULL DEFAULT '',
  `original_price_vnd` INT UNSIGNED NOT NULL,
  `discount_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `price_vnd` INT UNSIGNED NOT NULL,
  `xu` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `luong` INT UNSIGNED NOT NULL DEFAULT 0,
  `luong_lock` INT UNSIGNED NOT NULL DEFAULT 0,
  `rewards_json` TEXT NOT NULL,
  `stock` INT NULL DEFAULT NULL,
  `sold_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `per_user_limit` INT UNSIGNED NOT NULL DEFAULT 0,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_combo_active_sort` (`is_active`, `sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kp_combo_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_token` CHAR(32) NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `username` VARCHAR(45) NOT NULL,
  `char_id` INT UNSIGNED NOT NULL,
  `char_name` VARCHAR(45) NOT NULL,
  `package_id` BIGINT UNSIGNED NOT NULL,
  `package_title` VARCHAR(100) NOT NULL,
  `original_price_vnd` INT UNSIGNED NOT NULL,
  `discount_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `price_vnd` INT UNSIGNED NOT NULL,
  `balance_before` INT UNSIGNED NOT NULL,
  `balance_after` INT UNSIGNED NOT NULL,
  `rewards_snapshot` TEXT NOT NULL,
  `mail_ids` VARCHAR(255) NOT NULL DEFAULT '',
  `status` VARCHAR(24) NOT NULL DEFAULT 'prepared',
  `error_note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_combo_order_token` (`order_token`),
  KEY `idx_combo_order_user_pkg` (`user_id`, `package_id`, `status`),
  KEY `idx_combo_order_status` (`status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
