-- KPAH Website: Web Mailbox & Lucky Wheel (Vong Quay May Man) - 2026-12-14
-- InnoDB tables only; never alters MyISAM game tables (team_user, tob_char).
-- Safe to run multiple times; also auto-initialized on first access.
--
-- Architecture:
--   1) `kpah_mail_global` & `kpah_mail` live in the GAME database (`kpah`) so KPAHSERVER
--      Java MailService and the website share the exact same live reward mailbox.
--      (If your web MySQL user is restricted on `kpah`, grant:
--       GRANT SELECT, INSERT, UPDATE ON `kpah`.`kpah_mail` TO 'kpah_web'@'localhost';
--       GRANT SELECT, INSERT, UPDATE ON `kpah`.`kpah_mail_global` TO 'kpah_web'@'localhost';)
--   2) `kp_lucky_wheel_config`, `kp_lucky_wheel_prizes`, & `kp_lucky_wheel_spins` live in
--      the website Point InnoDB database (`kpah_points`, matching `kp_points_*`).

USE `kpah`;

CREATE TABLE IF NOT EXISTS `kpah_mail_global` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `mail_type` TINYINT NOT NULL DEFAULT 5 COMMENT '0=System, 1=Admin, 2=Giftcode, 3=LuckyWheel, 4=Event, 5=Global',
  `sender_name` VARCHAR(64) NOT NULL DEFAULT 'Hệ thống',
  `title` VARCHAR(80) NOT NULL,
  `body` VARCHAR(600) NOT NULL,
  `min_level` INT NOT NULL DEFAULT 0,
  `attach_xu` BIGINT NOT NULL DEFAULT 0,
  `attach_luong` INT NOT NULL DEFAULT 0,
  `attach_luong_lock` INT NOT NULL DEFAULT 0,
  `attach_potion_id` INT NOT NULL DEFAULT -1,
  `attach_potion_qty` INT NOT NULL DEFAULT 0,
  `attach_gem_id` INT NOT NULL DEFAULT -1,
  `attach_gem_qty` INT NOT NULL DEFAULT 0,
  `attach_gem_lock` TINYINT NOT NULL DEFAULT 0,
  `attach_item_id` INT NOT NULL DEFAULT -1,
  `attach_item_class` TINYINT NOT NULL DEFAULT -1,
  `attach_item_lock` TINYINT NOT NULL DEFAULT 0,
  `attach_item_days` INT NOT NULL DEFAULT 0,
  `attach_item_attr` VARCHAR(255) NOT NULL DEFAULT '',
  `extra_attachments` VARCHAR(1000) NOT NULL DEFAULT '',
  `active` TINYINT NOT NULL DEFAULT 1,
  `created_at` BIGINT NOT NULL,
  `expires_at` BIGINT NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_global_active_exp` (`active`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kpah_mail` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `global_mail_id` BIGINT NULL DEFAULT NULL,
  `sender_char_id` INT NOT NULL DEFAULT 0,
  `sender_name` VARCHAR(64) NOT NULL DEFAULT 'Hệ thống',
  `recipient_char_id` INT NOT NULL,
  `recipient_name` VARCHAR(64) NOT NULL,
  `mail_type` TINYINT NOT NULL DEFAULT 0 COMMENT '0=System, 1=Admin, 2=Giftcode, 3=LuckyWheel, 4=Event, 5=Global',
  `title` VARCHAR(80) NOT NULL,
  `body` VARCHAR(600) NOT NULL,
  `attach_xu` BIGINT NOT NULL DEFAULT 0,
  `attach_luong` INT NOT NULL DEFAULT 0,
  `attach_luong_lock` INT NOT NULL DEFAULT 0,
  `attach_potion_id` INT NOT NULL DEFAULT -1,
  `attach_potion_qty` INT NOT NULL DEFAULT 0,
  `attach_gem_id` INT NOT NULL DEFAULT -1,
  `attach_gem_qty` INT NOT NULL DEFAULT 0,
  `attach_gem_lock` TINYINT NOT NULL DEFAULT 0,
  `attach_item_id` INT NOT NULL DEFAULT -1,
  `attach_item_class` TINYINT NOT NULL DEFAULT -1,
  `attach_item_lock` TINYINT NOT NULL DEFAULT 0,
  `attach_item_days` INT NOT NULL DEFAULT 0,
  `attach_item_attr` VARCHAR(255) NOT NULL DEFAULT '',
  `extra_attachments` VARCHAR(1000) NOT NULL DEFAULT '',
  `is_read` TINYINT NOT NULL DEFAULT 0,
  `is_claimed` TINYINT NOT NULL DEFAULT 0,
  `deleted_by_recipient` TINYINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL,
  `expires_at` BIGINT NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_global_recipient` (`global_mail_id`, `recipient_char_id`),
  KEY `idx_recipient_inbox` (`recipient_char_id`, `deleted_by_recipient`, `expires_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS `kpah_points` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `kpah_points`;

CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_config` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `cost_x1` INT UNSIGNED NOT NULL DEFAULT 10,
  `cost_x10` INT UNSIGNED NOT NULL DEFAULT 90,
  `miss_bp` INT UNSIGNED NOT NULL DEFAULT 8000 COMMENT 'Basis points: 8000 = 80.00%',
  `gray_bp` INT UNSIGNED NOT NULL DEFAULT 1000 COMMENT '10.00%',
  `green_bp` INT UNSIGNED NOT NULL DEFAULT 500 COMMENT '5.00%',
  `purple_bp` INT UNSIGNED NOT NULL DEFAULT 300 COMMENT '3.00%',
  `gold_bp` INT UNSIGNED NOT NULL DEFAULT 150 COMMENT '1.50%',
  `red_bp` INT UNSIGNED NOT NULL DEFAULT 50 COMMENT '0.50%',
  `mail_expire_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `kp_lucky_wheel_config`
  (`id`, `is_active`, `cost_x1`, `cost_x10`, `miss_bp`, `gray_bp`, `green_bp`, `purple_bp`, `gold_bp`, `red_bp`, `mail_expire_days`)
VALUES
  (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30);

CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_prizes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(120) NOT NULL,
  `rarity` VARCHAR(16) NOT NULL DEFAULT 'gray' COMMENT 'gray|green|purple|gold|red',
  `reward_kind` VARCHAR(20) NOT NULL COMMENT 'xu|luong|luong_lock|potion|gem|item',
  `amount` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `ref_id` INT NOT NULL DEFAULT -1,
  `item_class` TINYINT NOT NULL DEFAULT -1,
  `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
  `expire_days` INT UNSIGNED NOT NULL DEFAULT 0,
  `icon_url` VARCHAR(180) NOT NULL DEFAULT '',
  `stock` INT UNSIGNED NULL DEFAULT NULL,
  `won_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY `idx_wheel_prizes_active` (`is_active`, `sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_spins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `request_token` CHAR(32) NOT NULL,
  `batch_index` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `batch_size` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `user_id` INT NOT NULL,
  `char_id` INT NOT NULL,
  `char_name` VARCHAR(64) NOT NULL,
  `points_spent` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_win` TINYINT(1) NOT NULL DEFAULT 0,
  `prize_id` INT UNSIGNED NULL DEFAULT NULL,
  `prize_title` VARCHAR(120) NOT NULL,
  `rarity` VARCHAR(16) NOT NULL DEFAULT 'miss',
  `icon_url` VARCHAR(180) NOT NULL DEFAULT '',
  `mail_id` BIGINT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_wheel_spin_token` (`request_token`, `batch_index`),
  KEY `idx_wheel_spin_user` (`user_id`, `id`),
  KEY `idx_wheel_spin_fame` (`is_win`, `rarity`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kp_lucky_wheel_pity` (
  `user_id` INT NOT NULL PRIMARY KEY,
  `pity_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_pity_triggers` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
