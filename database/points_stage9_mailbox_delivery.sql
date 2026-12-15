-- Stage 9: automatic mailbox reward payload configuration for Point Shop items.
-- New InnoDB table in kpah_points only: keeps existing rewards and game tables intact.
-- Run once on existing kpah_points (also auto-created safely on first admin/player access if omitted).
CREATE TABLE IF NOT EXISTS kp_points_reward_mail_payload (
  reward_id INT UNSIGNED NOT NULL PRIMARY KEY,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  reward_kind VARCHAR(16) NOT NULL DEFAULT 'item',
  ref_id INT NOT NULL DEFAULT -1,
  amount INT UNSIGNED NOT NULL DEFAULT 1,
  item_class TINYINT NOT NULL DEFAULT -1,
  is_locked TINYINT(1) NOT NULL DEFAULT 0,
  expire_days INT UNSIGNED NOT NULL DEFAULT 0,
  item_attr VARCHAR(255) NOT NULL DEFAULT '',
  attach_xu BIGINT UNSIGNED NOT NULL DEFAULT 0,
  attach_luong INT UNSIGNED NOT NULL DEFAULT 0,
  attach_luong_lock INT UNSIGNED NOT NULL DEFAULT 0,
  extra_attachments VARCHAR(1000) NOT NULL DEFAULT '',
  mail_expire_days INT UNSIGNED NOT NULL DEFAULT 30,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
