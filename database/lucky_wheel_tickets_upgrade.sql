-- KPAH Website: Lucky Wheel Spin Ticket (Ve Quay) + Soft/Hard Pity + Item Attributes Upgrade
-- InnoDB tables only in `kpah_points`; never alters MyISAM game tables (`team_user`, `tob_char`).
-- Safe to run on MariaDB 10.4+ (XAMPP) / MySQL; also auto-initialized on first access when privileges allow.

CREATE DATABASE IF NOT EXISTS `kpah_points` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `kpah_points`;

-- 1. Extend kp_lucky_wheel_config so Admin can configure Pity Mode, Soft Pity, and Hard Pity for BOTH Point (id=1) & Ticket (id=2) wheels.
ALTER TABLE `kp_lucky_wheel_config`
  ADD COLUMN IF NOT EXISTS `pity_target` INT UNSIGNED NOT NULL DEFAULT 150 AFTER `mail_expire_days`,
  ADD COLUMN IF NOT EXISTS `pity_mode` VARCHAR(16) NOT NULL DEFAULT 'gold_or_red' AFTER `pity_target`,
  ADD COLUMN IF NOT EXISTS `soft_pity_start` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `pity_mode`,
  ADD COLUMN IF NOT EXISTS `soft_pity_step_bp` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `soft_pity_start`;

INSERT IGNORE INTO `kp_lucky_wheel_config`
  (`id`, `is_active`, `cost_x1`, `cost_x10`, `miss_bp`, `gray_bp`, `green_bp`, `purple_bp`, `gold_bp`, `red_bp`,
   `mail_expire_days`, `pity_target`, `pity_mode`, `soft_pity_start`, `soft_pity_step_bp`)
VALUES
  (2, 1, 1, 10, 2000, 3500, 2500, 1560, 400, 40, 30, 60, 'red_only', 50, 900);

-- 2. Extend kp_lucky_wheel_prizes with pool separation ('point' | 'ticket') and custom item attributes (`item_attr`, matching kpah_mail.attach_item_attr).
ALTER TABLE `kp_lucky_wheel_prizes`
  ADD COLUMN IF NOT EXISTS `wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point' AFTER `id`,
  ADD COLUMN IF NOT EXISTS `item_attr` VARCHAR(255) NOT NULL DEFAULT '' AFTER `expire_days`;

-- 3. Extend kp_lucky_wheel_spins with pool & currency audit columns.
ALTER TABLE `kp_lucky_wheel_spins`
  ADD COLUMN IF NOT EXISTS `wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point' AFTER `batch_size`,
  ADD COLUMN IF NOT EXISTS `currency_type` VARCHAR(16) NOT NULL DEFAULT 'point' AFTER `wheel_pool`;

-- 4. Dedicated Red/Pity progress table for Ticket Wheel (keeps Point Wheel kp_lucky_wheel_pity untouched).
CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_ticket_pity` (
  `user_id` INT NOT NULL PRIMARY KEY,
  `pity_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_pity_triggers` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Admin-configurable Spin Ticket Shop pricing & bundle settings (buy tickets using VNĐ).
CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_ticket_shop` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `price_1_vnd` INT UNSIGNED NOT NULL DEFAULT 10000,
  `pack10_qty` INT UNSIGNED NOT NULL DEFAULT 10,
  `price_10_vnd` INT UNSIGNED NOT NULL DEFAULT 90000,
  `pack50_qty` INT UNSIGNED NOT NULL DEFAULT 50,
  `price_50_vnd` INT UNSIGNED NOT NULL DEFAULT 440000,
  `allow_custom_qty` TINYINT(1) NOT NULL DEFAULT 1,
  `max_custom_qty` INT UNSIGNED NOT NULL DEFAULT 500,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `kp_lucky_wheel_ticket_shop`
  (`id`, `is_active`, `price_1_vnd`, `pack10_qty`, `price_10_vnd`, `pack50_qty`, `price_50_vnd`, `allow_custom_qty`, `max_custom_qty`)
VALUES
  (1, 1, 10000, 10, 90000, 50, 440000, 1, 500);

-- 6. Player Spin Ticket InnoDB wallet (atomic spins + event gifts, never touches MyISAM during spin).
CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_ticket_wallet` (
  `user_id` INT NOT NULL PRIMARY KEY,
  `balance` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_bought` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_gifted` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_spent` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Full Ticket ledger for purchases, spins, admin event gifts, revocations & reconciliations.
CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_ticket_ledger` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `tickets_delta` INT NOT NULL,
  `balance_after` INT UNSIGNED NOT NULL DEFAULT 0,
  `source_type` VARCHAR(24) NOT NULL,
  `source_ref` VARCHAR(80) NOT NULL,
  `vnd_amount` INT UNSIGNED NOT NULL DEFAULT 0,
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_wheel_tled_user` (`user_id`, `id`),
  KEY `idx_wheel_tled_src` (`source_type`, `source_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Write-ahead journal for VNĐ -> Spin Ticket purchases (MyISAM-safe reconciliation).
CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_ticket_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `order_token` CHAR(32) NOT NULL,
  `user_id` INT NOT NULL,
  `username` VARCHAR(64) NOT NULL,
  `package_key` VARCHAR(24) NOT NULL,
  `tickets_qty` INT UNSIGNED NOT NULL,
  `vnd_cost` INT UNSIGNED NOT NULL,
  `balance_before` INT UNSIGNED NOT NULL DEFAULT 0,
  `balance_after` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(24) NOT NULL DEFAULT 'prepared',
  `error_note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` DATETIME NULL DEFAULT NULL,
  UNIQUE KEY `uk_wheel_tord_token` (`order_token`),
  KEY `idx_wheel_tord_user` (`user_id`, `id`),
  KEY `idx_wheel_tord_status` (`status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
