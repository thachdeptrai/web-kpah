<?php
/**
 * KPAH Lucky Wheel ("Vòng Quay May Mắn") engine — Dual Pool (Point & Spin Ticket / Vé Quay).
 *
 * Design & security invariants:
 * - Point pool (`point`, config id=1) consumes website Loyalty Points (`kp_points_wallet`) in 1 atomic InnoDB tx.
 * - Ticket pool (`ticket`, config id=2) consumes Spin Tickets (`kp_lucky_wheel_ticket_wallet`) in 1 atomic InnoDB tx.
 * - Buying Spin Tickets with VNĐ uses a MyISAM-safe write-ahead journal (`kp_lucky_wheel_ticket_orders`) before
 *   compare-and-set debit on `team_user.vnd` (MyISAM), followed by InnoDB ticket credit and Admin reconciliation on failure.
 * - Server-side CSPRNG (`random_int(1, 1000000)`) decides every outcome; client JS only animates.
 * - Admin controls all costs, bundle prices, 6 rarity pools, pity mode (`gold_or_red` / `red_only` / `off`),
 *   Soft Pity start & step, Hard Pity cap, custom item attributes (`item_attr`), and event ticket gifting/revocation.
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }
require_once __DIR__ . '/mailbox.php';
require_once __DIR__ . '/points_storage.php';
require_once __DIR__ . '/points_recipient.php';
require_once __DIR__ . '/points_audit.php';
require_once __DIR__ . '/user_center.php';

const KP_WHEEL_PITY_THRESHOLD = 150;
const KP_WHEEL_TICKET_ICON = '/assets/img/wheel-ticket.svg';

function kp_wheel_rarities(): array
{
    return [
        'gray' => ['key' => 'gray', 'label' => 'Phổ thông (Xám)', 'short' => 'Xám', 'bp_col' => 'gray_bp', 'default_bp' => 1000, 'announce' => false],
        'green' => ['key' => 'green', 'label' => 'Tinh anh (Xanh lục)', 'short' => 'Xanh lục', 'bp_col' => 'green_bp', 'default_bp' => 500, 'announce' => false],
        'purple' => ['key' => 'purple', 'label' => 'Hiếm (Tím)', 'short' => 'Tím', 'bp_col' => 'purple_bp', 'default_bp' => 300, 'announce' => false],
        'gold' => ['key' => 'gold', 'label' => 'Sử thi (Vàng)', 'short' => 'Vàng', 'bp_col' => 'gold_bp', 'default_bp' => 150, 'announce' => true],
        'red' => ['key' => 'red', 'label' => 'Thần thoại (Đỏ)', 'short' => 'Đỏ', 'bp_col' => 'red_bp', 'default_bp' => 50, 'announce' => true],
    ];
}

function kp_wheel_normalize_pool(string $pool): string
{
    return strtolower(trim($pool)) === 'ticket' ? 'ticket' : 'point';
}

function kp_wheel_config_id(string $pool): int
{
    return kp_wheel_normalize_pool($pool) === 'ticket' ? 2 : 1;
}

function kp_wheel_pity_table(string $pool): string
{
    return kp_wheel_normalize_pool($pool) === 'ticket' ? 'kp_lucky_wheel_ticket_pity' : 'kp_lucky_wheel_pity';
}

function kp_wheel_default_config(string $pool = 'point'): array
{
    if (kp_wheel_normalize_pool($pool) === 'ticket') {
        return [
            'id' => 2,
            'is_active' => 1,
            'cost_x1' => 1,
            'cost_x10' => 10,
            'miss_bp' => 2000,
            'gray_bp' => 3500,
            'green_bp' => 2500,
            'purple_bp' => 1560,
            'gold_bp' => 400,
            'red_bp' => 40,
            'mail_expire_days' => 30,
            'pity_target' => 60,
            'pity_mode' => 'red_only',
            'soft_pity_start' => 50,
            'soft_pity_step_bp' => 900,
        ];
    }
    return [
        'id' => 1,
        'is_active' => 1,
        'cost_x1' => 10,
        'cost_x10' => 90,
        'miss_bp' => 8000,
        'gray_bp' => 1000,
        'green_bp' => 500,
        'purple_bp' => 300,
        'gold_bp' => 150,
        'red_bp' => 50,
        'mail_expire_days' => 30,
        'pity_target' => KP_WHEEL_PITY_THRESHOLD,
        'pity_mode' => 'gold_or_red',
        'soft_pity_start' => 0,
        'soft_pity_step_bp' => 0,
    ];
}

function kp_wheel_default_ticket_shop(): array
{
    return [
        'id' => 1,
        'is_active' => 1,
        'price_1_vnd' => 10000,
        'pack10_qty' => 10,
        'price_10_vnd' => 90000,
        'pack50_qty' => 50,
        'price_50_vnd' => 440000,
        'allow_custom_qty' => 1,
        'max_custom_qty' => 500,
    ];
}

/**
 * Qualifies kp_lucky_wheel_* tables into the Point InnoDB schema (kpah_points) on the
 * same MySQL/MariaDB server as kp_db(), matching kp_points_sql / kp_center_sql / kp_forum_sql.
 */
function kp_wheel_sql(string $sql, ?string $schemaOverride = null): string
{
    $schema = $schemaOverride === null ? kp_points_schema_name() : $schemaOverride;
    if ($schema === '') return $sql;
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $schema)) {
        throw new InvalidArgumentException('Tên database Vòng quay không hợp lệ.');
    }
    $tables = '(?:config|prizes|spins|pity|ticket_pity|ticket_shop|ticket_wallet|ticket_ledger|ticket_orders)';
    if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+["\'](kp_lucky_wheel_' . $tables . ')["\']\s*$/i', $sql, $m)) {
        return "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . $schema . "' AND TABLE_NAME='" . $m[1] . "' LIMIT 1";
    }
    $pattern = "/'(?:''|[^'])*'|\"(?:\"\"|[^\"])*\"|\\b(FROM|JOIN|UPDATE|INTO|TABLE)\\s+(IF\\s+NOT\\s+EXISTS\\s+)?`?(kp_lucky_wheel_" . $tables . ")`?\\b/i";
    return preg_replace_callback($pattern, static function (array $m) use ($schema): string {
        if (!isset($m[3])) return $m[0];
        return $m[1] . ' ' . ($m[2] ?? '') . chr(96) . $schema . chr(96) . '.' . chr(96) . $m[3] . chr(96);
    }, $sql);
}

function kp_wheel_table_exists(PDO $db, string $table): bool
{
    if (!preg_match('/\Akp_lucky_wheel_(?:config|prizes|spins|pity|ticket_pity|ticket_shop|ticket_wallet|ticket_ledger|ticket_orders)\z/D', $table)) {
        return false;
    }
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $schema = kp_points_schema_name();
            $master = $schema !== '' ? (chr(96) . $schema . chr(96) . '.sqlite_master') : 'sqlite_master';
            $st = $db->prepare("SELECT name FROM {$master} WHERE type = 'table' AND name = ? LIMIT 1");
            $st->execute([$table]);
            return $st->fetchColumn() !== false;
        }
        $st = $db->query(kp_wheel_sql("SHOW TABLES LIKE '" . $table . "'"));
        return $st && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_wheel_column_exists(PDO $db, string $table, string $column): bool
{
    if (!preg_match('/\Akp_lucky_wheel_(?:config|prizes|spins|pity|ticket_pity|ticket_shop|ticket_wallet|ticket_ledger|ticket_orders)\z/D', $table)
        || !preg_match('/\A[a-z0-9_]{1,48}\z/D', $column)) {
        return false;
    }
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $schema = kp_points_schema_name();
            $prefix = $schema !== '' ? (chr(96) . $schema . chr(96) . '.') : '';
            $st = $db->query("PRAGMA {$prefix}table_info(`{$table}`)");
            if (!$st) return false;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $col) {
                if (strtolower((string) ($col['name'] ?? '')) === strtolower($column)) {
                    return true;
                }
            }
            return false;
        }
        $schema = kp_points_schema_name();
        if ($schema !== '') {
            $st = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
            $st->execute([$schema, $table, $column]);
        } else {
            $st = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
            $st->execute([$table, $column]);
        }
        return $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_wheel_ensure_column(PDO $db, string $table, string $column, string $ddlFragment): void
{
    if (kp_wheel_column_exists($db, $table, $column)) {
        return;
    }
    try {
        $db->exec(kp_wheel_sql("ALTER TABLE {$table} ADD COLUMN {$ddlFragment}"));
    } catch (Throwable $e) {
        if (function_exists('kp_log')) {
            kp_log("wheel ensure column {$table}.{$column} skipped", $e);
        }
    }
}

function kp_wheel_ensure_tables(PDO $db): void
{
    static $readyIds = [];
    $key = spl_object_id($db);
    if (!empty($readyIds[$key])) return;

    $hasCfg = kp_wheel_table_exists($db, 'kp_lucky_wheel_config');
    $hasPrizes = kp_wheel_table_exists($db, 'kp_lucky_wheel_prizes');
    $hasSpins = kp_wheel_table_exists($db, 'kp_lucky_wheel_spins');
    $hasPity = kp_wheel_table_exists($db, 'kp_lucky_wheel_pity');
    $hasTicketPity = kp_wheel_table_exists($db, 'kp_lucky_wheel_ticket_pity');
    $hasTicketShop = kp_wheel_table_exists($db, 'kp_lucky_wheel_ticket_shop');
    $hasTicketWallet = kp_wheel_table_exists($db, 'kp_lucky_wheel_ticket_wallet');
    $hasTicketLedger = kp_wheel_table_exists($db, 'kp_lucky_wheel_ticket_ledger');
    $hasTicketOrders = kp_wheel_table_exists($db, 'kp_lucky_wheel_ticket_orders');

    $isSqlite = kp_mailbox_is_sqlite($db);

    if ($isSqlite) {
        if (!$hasCfg) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_config (
              id INTEGER PRIMARY KEY,
              is_active INTEGER NOT NULL DEFAULT 1,
              cost_x1 INTEGER NOT NULL DEFAULT 10,
              cost_x10 INTEGER NOT NULL DEFAULT 90,
              miss_bp INTEGER NOT NULL DEFAULT 8000,
              gray_bp INTEGER NOT NULL DEFAULT 1000,
              green_bp INTEGER NOT NULL DEFAULT 500,
              purple_bp INTEGER NOT NULL DEFAULT 300,
              gold_bp INTEGER NOT NULL DEFAULT 150,
              red_bp INTEGER NOT NULL DEFAULT 50,
              mail_expire_days INTEGER NOT NULL DEFAULT 30,
              pity_target INTEGER NOT NULL DEFAULT 150,
              pity_mode TEXT NOT NULL DEFAULT 'gold_or_red',
              soft_pity_start INTEGER NOT NULL DEFAULT 0,
              soft_pity_step_bp INTEGER NOT NULL DEFAULT 0,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        } else {
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'pity_target', 'pity_target INTEGER NOT NULL DEFAULT 150');
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'pity_mode', "pity_mode TEXT NOT NULL DEFAULT 'gold_or_red'");
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'soft_pity_start', 'soft_pity_start INTEGER NOT NULL DEFAULT 0');
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'soft_pity_step_bp', 'soft_pity_step_bp INTEGER NOT NULL DEFAULT 0');
        }
        $db->exec(kp_wheel_sql("INSERT OR IGNORE INTO kp_lucky_wheel_config
          (id, is_active, cost_x1, cost_x10, miss_bp, gray_bp, green_bp, purple_bp, gold_bp, red_bp, mail_expire_days, pity_target, pity_mode, soft_pity_start, soft_pity_step_bp)
          VALUES
          (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30, 150, 'gold_or_red', 0, 0),
          (2, 1, 1, 10, 2000, 3500, 2500, 1560, 400, 40, 30, 60, 'red_only', 50, 900)"));

        if (!$hasPrizes) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_prizes (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              wheel_pool TEXT NOT NULL DEFAULT 'point',
              title TEXT NOT NULL,
              rarity TEXT NOT NULL DEFAULT 'gray',
              reward_kind TEXT NOT NULL,
              amount INTEGER NOT NULL DEFAULT 1,
              ref_id INTEGER NOT NULL DEFAULT -1,
              item_class INTEGER NOT NULL DEFAULT -1,
              is_locked INTEGER NOT NULL DEFAULT 0,
              expire_days INTEGER NOT NULL DEFAULT 0,
              item_attr TEXT NOT NULL DEFAULT '',
              icon_url TEXT NOT NULL DEFAULT '',
              stock INTEGER NULL DEFAULT NULL,
              won_count INTEGER NOT NULL DEFAULT 0,
              sort_order INTEGER NOT NULL DEFAULT 0,
              is_active INTEGER NOT NULL DEFAULT 1,
              created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        } else {
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_prizes', 'wheel_pool', "wheel_pool TEXT NOT NULL DEFAULT 'point'");
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_prizes', 'item_attr', "item_attr TEXT NOT NULL DEFAULT ''");
        }

        if (!$hasSpins) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_spins (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              request_token TEXT NOT NULL,
              batch_index INTEGER NOT NULL DEFAULT 0,
              batch_size INTEGER NOT NULL DEFAULT 1,
              wheel_pool TEXT NOT NULL DEFAULT 'point',
              currency_type TEXT NOT NULL DEFAULT 'point',
              user_id INTEGER NOT NULL,
              char_id INTEGER NOT NULL,
              char_name TEXT NOT NULL,
              points_spent INTEGER NOT NULL DEFAULT 0,
              is_win INTEGER NOT NULL DEFAULT 0,
              prize_id INTEGER NULL DEFAULT NULL,
              prize_title TEXT NOT NULL,
              rarity TEXT NOT NULL DEFAULT 'miss',
              icon_url TEXT NOT NULL DEFAULT '',
              mail_id INTEGER NULL DEFAULT NULL,
              created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE (request_token, batch_index)
            )"));
        } else {
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_spins', 'wheel_pool', "wheel_pool TEXT NOT NULL DEFAULT 'point'");
            kp_wheel_ensure_column($db, 'kp_lucky_wheel_spins', 'currency_type', "currency_type TEXT NOT NULL DEFAULT 'point'");
        }

        if (!$hasPity) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_pity (
              user_id INTEGER NOT NULL PRIMARY KEY,
              pity_count INTEGER NOT NULL DEFAULT 0,
              total_pity_triggers INTEGER NOT NULL DEFAULT 0,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        }
        if (!$hasTicketPity) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_pity (
              user_id INTEGER NOT NULL PRIMARY KEY,
              pity_count INTEGER NOT NULL DEFAULT 0,
              total_pity_triggers INTEGER NOT NULL DEFAULT 0,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        }
        if (!$hasTicketShop) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_shop (
              id INTEGER PRIMARY KEY,
              is_active INTEGER NOT NULL DEFAULT 1,
              price_1_vnd INTEGER NOT NULL DEFAULT 10000,
              pack10_qty INTEGER NOT NULL DEFAULT 10,
              price_10_vnd INTEGER NOT NULL DEFAULT 90000,
              pack50_qty INTEGER NOT NULL DEFAULT 50,
              price_50_vnd INTEGER NOT NULL DEFAULT 440000,
              allow_custom_qty INTEGER NOT NULL DEFAULT 1,
              max_custom_qty INTEGER NOT NULL DEFAULT 500,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        }
        $db->exec(kp_wheel_sql("INSERT OR IGNORE INTO kp_lucky_wheel_ticket_shop
          (id, is_active, price_1_vnd, pack10_qty, price_10_vnd, pack50_qty, price_50_vnd, allow_custom_qty, max_custom_qty)
          VALUES (1, 1, 10000, 10, 90000, 50, 440000, 1, 500)"));

        if (!$hasTicketWallet) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_wallet (
              user_id INTEGER NOT NULL PRIMARY KEY,
              balance INTEGER NOT NULL DEFAULT 0,
              total_bought INTEGER NOT NULL DEFAULT 0,
              total_gifted INTEGER NOT NULL DEFAULT 0,
              total_spent INTEGER NOT NULL DEFAULT 0,
              updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        }
        if (!$hasTicketLedger) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_ledger (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              user_id INTEGER NOT NULL,
              tickets_delta INTEGER NOT NULL,
              balance_after INTEGER NOT NULL DEFAULT 0,
              source_type TEXT NOT NULL,
              source_ref TEXT NOT NULL,
              vnd_amount INTEGER NOT NULL DEFAULT 0,
              note TEXT NOT NULL DEFAULT '',
              created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"));
        }
        if (!$hasTicketOrders) {
            $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_orders (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              order_token TEXT NOT NULL UNIQUE,
              user_id INTEGER NOT NULL,
              username TEXT NOT NULL,
              package_key TEXT NOT NULL,
              tickets_qty INTEGER NOT NULL,
              vnd_cost INTEGER NOT NULL,
              balance_before INTEGER NOT NULL DEFAULT 0,
              balance_after INTEGER NOT NULL DEFAULT 0,
              status TEXT NOT NULL DEFAULT 'prepared',
              error_note TEXT NOT NULL DEFAULT '',
              created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
              completed_at TEXT NULL DEFAULT NULL
            )"));
        }

        $readyIds[$key] = true;
        return;
    }

    // MariaDB / MySQL InnoDB setup & idempotent column upgrades
    if (!$hasCfg) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_config (
          `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `cost_x1` INT UNSIGNED NOT NULL DEFAULT 10,
          `cost_x10` INT UNSIGNED NOT NULL DEFAULT 90,
          `miss_bp` INT UNSIGNED NOT NULL DEFAULT 8000,
          `gray_bp` INT UNSIGNED NOT NULL DEFAULT 1000,
          `green_bp` INT UNSIGNED NOT NULL DEFAULT 500,
          `purple_bp` INT UNSIGNED NOT NULL DEFAULT 300,
          `gold_bp` INT UNSIGNED NOT NULL DEFAULT 150,
          `red_bp` INT UNSIGNED NOT NULL DEFAULT 50,
          `mail_expire_days` INT UNSIGNED NOT NULL DEFAULT 30,
          `pity_target` INT UNSIGNED NOT NULL DEFAULT 150,
          `pity_mode` VARCHAR(16) NOT NULL DEFAULT 'gold_or_red',
          `soft_pity_start` INT UNSIGNED NOT NULL DEFAULT 0,
          `soft_pity_step_bp` INT UNSIGNED NOT NULL DEFAULT 0,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    } else {
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'pity_target', '`pity_target` INT UNSIGNED NOT NULL DEFAULT 150');
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'pity_mode', "`pity_mode` VARCHAR(16) NOT NULL DEFAULT 'gold_or_red'");
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'soft_pity_start', '`soft_pity_start` INT UNSIGNED NOT NULL DEFAULT 0');
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_config', 'soft_pity_step_bp', '`soft_pity_step_bp` INT UNSIGNED NOT NULL DEFAULT 0');
    }

    if (kp_wheel_column_exists($db, 'kp_lucky_wheel_config', 'pity_target')) {
        $db->exec(kp_wheel_sql("INSERT IGNORE INTO kp_lucky_wheel_config
          (`id`, `is_active`, `cost_x1`, `cost_x10`, `miss_bp`, `gray_bp`, `green_bp`, `purple_bp`, `gold_bp`, `red_bp`, `mail_expire_days`, `pity_target`, `pity_mode`, `soft_pity_start`, `soft_pity_step_bp`)
          VALUES
          (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30, 150, 'gold_or_red', 0, 0),
          (2, 1, 1, 10, 2000, 3500, 2500, 1560, 400, 40, 30, 60, 'red_only', 50, 900)"));
    } else {
        $db->exec(kp_wheel_sql("INSERT IGNORE INTO kp_lucky_wheel_config
          (`id`, `is_active`, `cost_x1`, `cost_x10`, `miss_bp`, `gray_bp`, `green_bp`, `purple_bp`, `gold_bp`, `red_bp`, `mail_expire_days`)
          VALUES
          (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30),
          (2, 1, 1, 10, 2000, 3500, 2500, 1560, 400, 40, 30)"));
    }

    if (!$hasPrizes) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_prizes (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point',
          `title` VARCHAR(120) NOT NULL,
          `rarity` VARCHAR(16) NOT NULL DEFAULT 'gray',
          `reward_kind` VARCHAR(20) NOT NULL,
          `amount` BIGINT UNSIGNED NOT NULL DEFAULT 1,
          `ref_id` INT NOT NULL DEFAULT -1,
          `item_class` TINYINT NOT NULL DEFAULT -1,
          `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
          `expire_days` INT UNSIGNED NOT NULL DEFAULT 0,
          `item_attr` VARCHAR(255) NOT NULL DEFAULT '',
          `icon_url` VARCHAR(180) NOT NULL DEFAULT '',
          `stock` INT UNSIGNED NULL DEFAULT NULL,
          `won_count` INT UNSIGNED NOT NULL DEFAULT 0,
          `sort_order` INT NOT NULL DEFAULT 0,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          KEY `idx_wheel_prizes_active` (`wheel_pool`, `is_active`, `sort_order`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    } else {
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_prizes', 'wheel_pool', "`wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point'");
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_prizes', 'item_attr', "`item_attr` VARCHAR(255) NOT NULL DEFAULT ''");
    }

    if (!$hasSpins) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_spins (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `request_token` CHAR(32) NOT NULL,
          `batch_index` TINYINT UNSIGNED NOT NULL DEFAULT 0,
          `batch_size` TINYINT UNSIGNED NOT NULL DEFAULT 1,
          `wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point',
          `currency_type` VARCHAR(16) NOT NULL DEFAULT 'point',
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    } else {
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_spins', 'wheel_pool', "`wheel_pool` VARCHAR(16) NOT NULL DEFAULT 'point'");
        kp_wheel_ensure_column($db, 'kp_lucky_wheel_spins', 'currency_type', "`currency_type` VARCHAR(16) NOT NULL DEFAULT 'point'");
    }

    if (!$hasPity) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_pity (
          `user_id` INT NOT NULL PRIMARY KEY,
          `pity_count` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_pity_triggers` INT UNSIGNED NOT NULL DEFAULT 0,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasTicketPity) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_pity (
          `user_id` INT NOT NULL PRIMARY KEY,
          `pity_count` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_pity_triggers` INT UNSIGNED NOT NULL DEFAULT 0,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasTicketShop) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_shop (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }
    $db->exec(kp_wheel_sql("INSERT IGNORE INTO kp_lucky_wheel_ticket_shop
      (`id`, `is_active`, `price_1_vnd`, `pack10_qty`, `price_10_vnd`, `pack50_qty`, `price_50_vnd`, `allow_custom_qty`, `max_custom_qty`)
      VALUES (1, 1, 10000, 10, 90000, 50, 440000, 1, 500)"));

    if (!$hasTicketWallet) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_wallet (
          `user_id` INT NOT NULL PRIMARY KEY,
          `balance` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_bought` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_gifted` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_spent` INT UNSIGNED NOT NULL DEFAULT 0,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasTicketLedger) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_ledger (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasTicketOrders) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_ticket_orders (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    // One-time seamless migration if prizes/config were created in default DB before kpah_points routing.
    if (!$hasPrizes && kp_points_schema_name() !== '') {
        try {
            $oldCheck = $db->query("SHOW TABLES LIKE 'kp_lucky_wheel_prizes'");
            if ($oldCheck && $oldCheck->fetchColumn() !== false) {
                $cntNew = (int) $db->query(kp_wheel_sql('SELECT COUNT(*) FROM kp_lucky_wheel_prizes'))->fetchColumn();
                if ($cntNew === 0) {
                    $db->exec(kp_wheel_sql("INSERT IGNORE INTO kp_lucky_wheel_prizes
                        (id, wheel_pool, title, rarity, reward_kind, amount, ref_id, item_class, is_locked, expire_days, item_attr, icon_url, stock, won_count, sort_order, is_active, created_at, updated_at)
                        SELECT id, 'point', title, rarity, reward_kind, amount, ref_id, item_class, is_locked, expire_days, '', icon_url, stock, won_count, sort_order, is_active, created_at, updated_at
                        FROM `kp_lucky_wheel_prizes`"));
                }
            }
        } catch (Throwable $e) {
            // Non-fatal if default DB had no legacy wheel tables.
        }
    }

    $readyIds[$key] = true;
}

function kp_wheel_for_update_clause(PDO $db, bool $forUpdate): string
{
    if (!$forUpdate || kp_mailbox_is_sqlite($db)) {
        return '';
    }
    return ' FOR UPDATE';
}

function kp_wheel_acquire_user_lock(PDO $db, string $lockName, int $timeoutSec = 4): bool
{
    if (kp_mailbox_is_sqlite($db)) {
        return true;
    }
    if (!preg_match('/\A[a-z0-9_]{3,60}\z/D', $lockName)) {
        return false;
    }
    $st = $db->prepare('SELECT GET_LOCK(?, ?)');
    $st->bindValue(1, $lockName, PDO::PARAM_STR);
    $st->bindValue(2, max(0, min(15, $timeoutSec)), PDO::PARAM_INT);
    $st->execute();
    return (int) $st->fetchColumn() === 1;
}

function kp_wheel_release_user_lock(PDO $db, string $lockName): void
{
    if (kp_mailbox_is_sqlite($db) || !preg_match('/\A[a-z0-9_]{3,60}\z/D', $lockName)) {
        return;
    }
    try {
        $st = $db->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([$lockName]);
    } catch (Throwable $e) {
    }
}

const KP_WHEEL_MAX_TICKET_BALANCE = 100000000;

function kp_wheel_scoped_token(int $userId, string $rawToken, string $purpose = 'spin'): string
{
    if ($userId < 1 || !preg_match('/\A[a-f0-9]{32}\z/D', $rawToken)) {
        throw new InvalidArgumentException('Mã phiên thao tác không hợp lệ.');
    }
    return substr(hash('sha256', 'kp_wheel_' . $purpose . '_v1:' . $userId . ':' . $rawToken), 0, 32);
}

function kp_wheel_assert_mail_attr_support(PDO $db): void
{
    kp_mailbox_ensure_tables($db);
    if (!kp_mailbox_has_attr_column($db, 'kpah_mail')) {
        throw new RuntimeException('Bảng kpah_mail chưa có cột attach_item_attr để gửi trang bị có chỉ số tùy chỉnh. Hãy cập nhật/khởi động lại game server trước.');
    }
}

function kp_wheel_validate_item_attr(string $rawAttr, array $catalog): string
{
    $clean = kp_mailbox_clean_attr_spec($rawAttr);
    if ($clean === '') return '';
    $attrs = $catalog['attributes'] ?? [];
    if (!$attrs) return $clean;

    foreach (explode(';', $clean) as $pair) {
        [$idStr, $valStr] = explode('-', $pair, 2);
        $aid = (int) $idStr;
        $val = (int) $valStr;
        if (!isset($attrs[$aid])) {
            throw new InvalidArgumentException('Chỉ số #' . $aid . ' không tồn tại trong data_attribute.');
        }
        $max = (int) ($attrs[$aid]['max'] ?? 999999);
        if ($val < 1 || $val > $max) {
            throw new InvalidArgumentException('Giá trị chỉ số #' . $aid . ' (' . $attrs[$aid]['name'] . ') phải từ 1 đến ' . number_format($max, 0, ',', '.') . '.');
        }
    }
    return $clean;
}

function kp_wheel_get_config(PDO $db, bool $forUpdate = false, string $pool = 'point'): array
{
    kp_wheel_ensure_tables($db);
    $pool = kp_wheel_normalize_pool($pool);
    $defaults = kp_wheel_default_config($pool);
    $cfgId = kp_wheel_config_id($pool);
    $st = $db->prepare(kp_wheel_sql('SELECT * FROM kp_lucky_wheel_config WHERE id = ?' . kp_wheel_for_update_clause($db, $forUpdate)));
    $st->execute([$cfgId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $defaults;
    }
    $merged = array_merge($defaults, $row);
    $merged['pity_target'] = max(0, (int) ($merged['pity_target'] ?? $defaults['pity_target']));
    $mode = (string) ($merged['pity_mode'] ?? $defaults['pity_mode']);
    if (!in_array($mode, ['gold_or_red', 'red_only', 'off'], true)) {
        $mode = $defaults['pity_mode'];
    }
    $merged['pity_mode'] = $mode;
    $merged['soft_pity_start'] = max(0, (int) ($merged['soft_pity_start'] ?? $defaults['soft_pity_start']));
    $merged['soft_pity_step_bp'] = max(0, min(10000, (int) ($merged['soft_pity_step_bp'] ?? $defaults['soft_pity_step_bp'])));
    return $merged;
}

function kp_wheel_get_ticket_shop(PDO $db, bool $forUpdate = false): array
{
    kp_wheel_ensure_tables($db);
    $defaults = kp_wheel_default_ticket_shop();
    $sql = kp_wheel_sql('SELECT * FROM kp_lucky_wheel_ticket_shop WHERE id = 1' . kp_wheel_for_update_clause($db, $forUpdate));
    $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    if (!$row) return $defaults;
    return array_merge($defaults, $row);
}

function kp_wheel_resolve_ticket_package(array $shop, string $packageKey, int $customQty = 0): array
{
    $packageKey = strtolower(trim($packageKey));
    $price1 = max(100, (int) ($shop['price_1_vnd'] ?? 10000));
    $pack10Qty = max(2, (int) ($shop['pack10_qty'] ?? 10));
    $price10 = max(100, (int) ($shop['price_10_vnd'] ?? 90000));
    $pack50Qty = max(2, (int) ($shop['pack50_qty'] ?? 50));
    $price50 = max(100, (int) ($shop['price_50_vnd'] ?? 440000));
    $allowCustom = !empty($shop['allow_custom_qty']);
    $maxCustom = max(1, min(5000, (int) ($shop['max_custom_qty'] ?? 500)));

    if ($packageKey === 'single') {
        return ['package_key' => 'single', 'label' => '1 Vé Quay', 'tickets_qty' => 1, 'vnd_cost' => $price1];
    }
    if ($packageKey === 'pack10') {
        return ['package_key' => 'pack10', 'label' => $pack10Qty . ' Vé Quay', 'tickets_qty' => $pack10Qty, 'vnd_cost' => $price10];
    }
    if ($packageKey === 'pack50') {
        return ['package_key' => 'pack50', 'label' => $pack50Qty . ' Vé Quay', 'tickets_qty' => $pack50Qty, 'vnd_cost' => $price50];
    }
    if ($packageKey === 'custom') {
        if (!$allowCustom) {
            throw new InvalidArgumentException('Admin hiện đã tắt chế độ mua số lượng vé tùy chọn.');
        }
        if ($customQty < 1 || $customQty > $maxCustom) {
            throw new InvalidArgumentException('Số lượng vé tùy chọn phải từ 1 đến ' . number_format($maxCustom, 0, ',', '.') . ' vé.');
        }
        if ($customQty > intdiv(1000000000, $price1)) {
            throw new InvalidArgumentException('Tổng tiền VNĐ vượt quá giới hạn một giao dịch.');
        }
        return [
            'package_key' => 'custom',
            'label' => $customQty . ' Vé Quay (tùy chọn)',
            'tickets_qty' => $customQty,
            'vnd_cost' => $customQty * $price1,
        ];
    }
    throw new InvalidArgumentException('Gói Vé Quay không hợp lệ.');
}

/**
 * Computes exact expected spins & VNĐ cost for Admin's live probability estimator.
 */
function kp_wheel_estimate_pity_metrics(array $config, ?array $shop = null): array
{
    $mode = (string) ($config['pity_mode'] ?? 'red_only');
    $pityTarget = max(0, (int) ($config['pity_target'] ?? 0));
    $softStart = max(0, (int) ($config['soft_pity_start'] ?? 0));
    $softStep = max(0, (int) ($config['soft_pity_step_bp'] ?? 0)) / 10000.0;

    $baseBp = $mode === 'gold_or_red'
        ? (max(0, (int) ($config['gold_bp'] ?? 0)) + max(0, (int) ($config['red_bp'] ?? 0)))
        : max(0, (int) ($config['red_bp'] ?? 0));
    $baseP = min(1.0, $baseBp / 10000.0);

    $pityEnabled = ($mode !== 'off' && $pityTarget > 0);
    if (!$pityEnabled && $baseP <= 0.0) {
        return [
            'expected_spins' => null, 'median_spins' => null, 'max_spins' => null,
            'expected_vnd_single' => null, 'expected_vnd_pack10' => null, 'expected_vnd_pack50' => null,
            'max_vnd_pack10' => null, 'early30_pct' => 0.0,
        ];
    }

    $maxN = $pityEnabled ? min(2000, $pityTarget) : min(5000, (int) ceil(10.0 / max(0.0001, $baseP)));
    $surv = 1.0;
    $expSpins = 0.0;
    $median = null;
    $early30 = 0.0;

    for ($k = 1; $k <= $maxN; $k++) {
        if ($pityEnabled && $k === $pityTarget) {
            $p = 1.0;
        } else {
            $p = $baseP;
            if ($pityEnabled && $softStart > 0 && $softStep > 0 && $k >= $softStart) {
                $p = min(1.0, $p + ($k - $softStart + 1) * $softStep);
            }
        }
        $hit = $surv * $p;
        $expSpins += $k * $hit;
        $surv *= (1.0 - $p);
        $cdf = 1.0 - $surv;
        if ($median === null && $cdf >= 0.5) {
            $median = $k;
        }
        if ($k === 30) {
            $early30 = $cdf * 100.0;
        }
    }
    if (!$pityEnabled && $baseP > 0.0) {
        $expSpins = 1.0 / $baseP;
        $median = (int) ceil(log(0.5) / log(max(1e-9, 1.0 - $baseP)));
        $early30 = (1.0 - pow(1.0 - $baseP, 30)) * 100.0;
    } elseif ($maxN < 30) {
        $early30 = (1.0 - $surv) * 100.0;
    }

    $costX1 = max(1, (int) ($config['cost_x1'] ?? 1));
    $costX10 = max(1, (int) ($config['cost_x10'] ?? 10));
    $ticketsPerSpinX1 = $costX1;
    $ticketsPerSpinX10 = $costX10 / 10.0;

    $shopCfg = $shop ?: kp_wheel_default_ticket_shop();
    $vndPerTicket1 = max(1, (int) ($shopCfg['price_1_vnd'] ?? 10000));
    $vndPerTicket10 = max(1, (int) ($shopCfg['price_10_vnd'] ?? 90000)) / max(1, (int) ($shopCfg['pack10_qty'] ?? 10));
    $vndPerTicket50 = max(1, (int) ($shopCfg['price_50_vnd'] ?? 440000)) / max(1, (int) ($shopCfg['pack50_qty'] ?? 50));

    return [
        'expected_spins' => round($expSpins, 2),
        'median_spins' => $median ?? $maxN,
        'max_spins' => $pityEnabled ? $pityTarget : null,
        'expected_vnd_single' => (int) round($expSpins * $ticketsPerSpinX1 * $vndPerTicket1),
        'expected_vnd_pack10' => (int) round($expSpins * $ticketsPerSpinX10 * $vndPerTicket10),
        'expected_vnd_pack50' => (int) round($expSpins * $ticketsPerSpinX10 * $vndPerTicket50),
        'max_vnd_pack10' => $pityEnabled ? (int) round($pityTarget * $ticketsPerSpinX10 * $vndPerTicket10) : null,
        'early30_pct' => round($early30, 1),
    ];
}

function kp_wheel_list_prizes(PDO $db, bool $activeOnly = true, bool $forUpdate = false, string $pool = 'point'): array
{
    kp_wheel_ensure_tables($db);
    $pool = kp_wheel_normalize_pool($pool);
    $hasPoolCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_prizes', 'wheel_pool');
    if (!$hasPoolCol && $pool === 'ticket') {
        return [];
    }

    $where = [];
    $params = [];
    if ($hasPoolCol) {
        $where[] = 'wheel_pool = ?';
        $params[] = $pool;
    }
    if ($activeOnly) {
        $where[] = 'is_active = 1';
    }
    $sql = kp_wheel_sql('SELECT * FROM kp_lucky_wheel_prizes'
         . ($where ? (' WHERE ' . implode(' AND ', $where)) : '')
         . ' ORDER BY sort_order ASC, id ASC'
         . kp_wheel_for_update_clause($db, $forUpdate));
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $catalog = kp_game_reward_catalog($db);
    foreach ($rows as &$r) {
        $r['wheel_pool'] = kp_wheel_normalize_pool((string) ($r['wheel_pool'] ?? 'point'));
        $r['item_attr'] = trim((string) ($r['item_attr'] ?? ''));
        $r['attr_labels'] = $r['item_attr'] !== '' ? kp_mailbox_format_attr_labels($r['item_attr'], $catalog) : [];
        $r['icon_url'] = kp_wheel_resolve_prize_icon($r, $catalog);
        $r['in_stock'] = ($r['stock'] === null || (int) $r['stock'] > 0);
    }
    unset($r);
    return $rows;
}

function kp_wheel_resolve_prize_icon(array $prize, array $catalog): string
{
    $explicit = trim((string) ($prize['icon_url'] ?? ''));
    if ($explicit !== '' && preg_match('#^/(?:res|assets)/[A-Za-z0-9_./-]+$#D', $explicit)) {
        return $explicit;
    }
    $kind = (string) ($prize['reward_kind'] ?? '');
    $refId = (int) ($prize['ref_id'] ?? -1);
    if ($kind === 'potion' && isset($catalog['potions'][$refId])) {
        return (string) $catalog['potions'][$refId]['icon'];
    }
    if ($kind === 'gem' && isset($catalog['gems'][$refId])) {
        return (string) $catalog['gems'][$refId]['icon'];
    }
    if ($kind === 'item' && isset($catalog['items'][$refId])) {
        return (string) $catalog['items'][$refId]['icon'];
    }
    return '';
}

/**
 * Computes exact micro-unit probabilities (1,000,000 = 100.0000%) per prize and for the miss slot.
 * Any color bucket with 0 active in-stock prizes safely rolls its pool into miss_units.
 */
function kp_wheel_compute_odds(array $config, array $prizes): array
{
    $rarities = kp_wheel_rarities();
    $grouped = ['gray' => [], 'green' => [], 'purple' => [], 'gold' => [], 'red' => []];
    foreach ($prizes as $idx => $p) {
        $isActive = (int) ($p['is_active'] ?? 1) === 1;
        $inStock = ($p['stock'] === null || (int) $p['stock'] > 0);
        $rKey = (string) ($p['rarity'] ?? 'gray');
        if ($isActive && $inStock && isset($grouped[$rKey])) {
            $grouped[$rKey][] = $idx;
        }
    }

    $missUnits = max(0, min(10000, (int) ($config['miss_bp'] ?? 8000))) * 100;
    $prizeUnits = array_fill(0, count($prizes), 0);
    $tierEffectiveBp = [];

    foreach ($rarities as $rKey => $meta) {
        $bp = max(0, min(10000, (int) ($config[$meta['bp_col']] ?? $meta['default_bp'])));
        $tierUnits = $bp * 100;
        $indices = $grouped[$rKey];
        $cnt = count($indices);
        if ($cnt === 0 || $tierUnits === 0) {
            $missUnits += $tierUnits;
            $tierEffectiveBp[$rKey] = 0;
            continue;
        }
        $tierEffectiveBp[$rKey] = $bp;
        $base = intdiv($tierUnits, $cnt);
        $rem = $tierUnits % $cnt;
        foreach ($indices as $pos => $pIdx) {
            $prizeUnits[$pIdx] = $base + ($pos < $rem ? 1 : 0);
        }
    }

    $allocated = $missUnits + array_sum($prizeUnits);
    if ($allocated !== 1000000) {
        $missUnits = max(0, 1000000 - array_sum($prizeUnits));
    }

    $decorated = [];
    foreach ($prizes as $idx => $p) {
        $units = $prizeUnits[$idx] ?? 0;
        $p['micro_units'] = $units;
        $p['percent'] = round($units / 10000, 4);
        $decorated[] = $p;
    }

    return [
        'miss_units' => $missUnits,
        'miss_percent' => round($missUnits / 10000, 4),
        'tier_effective_bp' => $tierEffectiveBp,
        'prizes' => $decorated,
    ];
}

/**
 * Applies Soft Pity boost to target rarity tier(s) while keeping total micro_units = 1,000,000 exact.
 * Never boosts non-target tiers and does nothing if target tier has 0 active in-stock prizes.
 */
function kp_wheel_apply_soft_pity(array $odds, string $pityMode, int $pityCount, int $softStart, int $softStepBp): array
{
    if (!in_array($pityMode, ['red_only', 'gold_or_red'], true)
        || $softStart < 1 || $softStepBp < 1 || $pityCount < $softStart) {
        return $odds;
    }

    $targetIndices = [];
    $nonTargetIndices = [];
    $curTargetTotal = 0;
    $curNonTargetPrizeTotal = 0;

    foreach ($odds['prizes'] as $idx => $op) {
        $isActive = (int) ($op['is_active'] ?? 1) === 1;
        $inStock = ($op['stock'] === null || (int) $op['stock'] > 0);
        $rKey = (string) ($op['rarity'] ?? '');
        $isTarget = $isActive && $inStock && (
            ($pityMode === 'red_only' && $rKey === 'red')
            || ($pityMode === 'gold_or_red' && ($rKey === 'gold' || $rKey === 'red'))
        );
        if ($isTarget) {
            $targetIndices[] = $idx;
            $curTargetTotal += max(0, (int) ($op['micro_units'] ?? 0));
        } else {
            $nonTargetIndices[] = $idx;
            $curNonTargetPrizeTotal += max(0, (int) ($op['micro_units'] ?? 0));
        }
    }

    if (!$targetIndices) {
        return $odds;
    }

    $steps = $pityCount - $softStart + 1;
    $extraUnits = min(1000000, $steps * $softStepBp * 100);
    $newTargetTotal = min(1000000, $curTargetTotal + $extraUnits);
    $remNonTarget = 1000000 - $newTargetTotal;

    $newPrizes = $odds['prizes'];
    $allocatedTarget = 0;
    $tCount = count($targetIndices);

    if ($curTargetTotal > 0) {
        foreach ($targetIndices as $pos => $idx) {
            $baseU = max(0, (int) ($odds['prizes'][$idx]['micro_units'] ?? 0));
            $u = ($pos === $tCount - 1)
                ? max(0, $newTargetTotal - $allocatedTarget)
                : intdiv($baseU * $newTargetTotal, $curTargetTotal);
            $newPrizes[$idx]['micro_units'] = $u;
            $newPrizes[$idx]['percent'] = round($u / 10000, 4);
            $allocatedTarget += $u;
        }
    } else {
        $base = intdiv($newTargetTotal, $tCount);
        $rem = $newTargetTotal % $tCount;
        foreach ($targetIndices as $pos => $idx) {
            $u = $base + ($pos < $rem ? 1 : 0);
            $newPrizes[$idx]['micro_units'] = $u;
            $newPrizes[$idx]['percent'] = round($u / 10000, 4);
            $allocatedTarget += $u;
        }
    }

    $curMiss = max(0, (int) ($odds['miss_units'] ?? 0));
    $curNonTargetTotal = $curMiss + $curNonTargetPrizeTotal;
    $allocatedNonTargetPrizes = 0;

    foreach ($nonTargetIndices as $idx) {
        $baseU = max(0, (int) ($odds['prizes'][$idx]['micro_units'] ?? 0));
        $u = ($remNonTarget > 0 && $curNonTargetTotal > 0 && $baseU > 0)
            ? intdiv($baseU * $remNonTarget, $curNonTargetTotal)
            : 0;
        $newPrizes[$idx]['micro_units'] = $u;
        $newPrizes[$idx]['percent'] = round($u / 10000, 4);
        $allocatedNonTargetPrizes += $u;
    }

    $newMiss = max(0, 1000000 - $allocatedTarget - $allocatedNonTargetPrizes);
    return [
        'miss_units' => $newMiss,
        'miss_percent' => round($newMiss / 10000, 4),
        'tier_effective_bp' => $odds['tier_effective_bp'] ?? [],
        'prizes' => $newPrizes,
    ];
}

function kp_wheel_prize_to_mail_reward(array $prize): array
{
    return kp_mailbox_build_reward_spec($prize);
}

function kp_wheel_user_pity(PDO $db, int $userId, string $pool = 'point'): array
{
    $pool = kp_wheel_normalize_pool($pool);
    kp_wheel_ensure_tables($db);
    $cfg = kp_wheel_get_config($db, false, $pool);
    $target = (int) ($cfg['pity_target'] ?? ($pool === 'ticket' ? 60 : KP_WHEEL_PITY_THRESHOLD));
    $mode = (string) ($cfg['pity_mode'] ?? ($pool === 'ticket' ? 'red_only' : 'gold_or_red'));
    $softStart = (int) ($cfg['soft_pity_start'] ?? 0);
    $softStepBp = (int) ($cfg['soft_pity_step_bp'] ?? 0);

    if ($userId < 1) {
        return [
            'pity_count' => 0,
            'pity_target' => $target,
            'pity_mode' => $mode,
            'soft_pity_start' => $softStart,
            'soft_pity_step_bp' => $softStepBp,
            'total_triggers' => 0,
        ];
    }
    $pityTbl = kp_wheel_pity_table($pool);
    $st = $db->prepare(kp_wheel_sql("SELECT pity_count, total_pity_triggers FROM {$pityTbl} WHERE user_id = ? LIMIT 1"));
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return [
        'pity_count' => (int) ($row['pity_count'] ?? 0),
        'pity_target' => $target,
        'pity_mode' => $mode,
        'soft_pity_start' => $softStart,
        'soft_pity_step_bp' => $softStepBp,
        'total_triggers' => (int) ($row['total_pity_triggers'] ?? 0),
    ];
}

function kp_wheel_ticket_balance(PDO $db, int $userId): int
{
    if ($userId < 1) return 0;
    kp_wheel_ensure_tables($db);
    $st = $db->prepare(kp_wheel_sql('SELECT balance FROM kp_lucky_wheel_ticket_wallet WHERE user_id = ? LIMIT 1'));
    $st->execute([$userId]);
    return max(0, (int) ($st->fetchColumn() ?: 0));
}

function kp_wheel_pick_pity_prize(array $odds, string $pityMode = 'gold_or_red'): ?int
{
    if ($pityMode === 'off') {
        return null;
    }
    $candidates = [];
    $totalWeight = 0;
    foreach ($odds['prizes'] as $idx => $op) {
        $isActive = (int) ($op['is_active'] ?? 1) === 1;
        $inStock = ($op['stock'] === null || (int) $op['stock'] > 0);
        $rKey = (string) ($op['rarity'] ?? '');
        $matches = $pityMode === 'red_only'
            ? ($rKey === 'red')
            : ($rKey === 'gold' || $rKey === 'red');
        if (!$isActive || !$inStock || !$matches) {
            continue;
        }
        $w = max(1, (int) ($op['micro_units'] ?? 0));
        $candidates[] = ['idx' => $idx, 'weight' => $w];
        $totalWeight += $w;
    }
    if (!$candidates || $totalWeight < 1) {
        return null;
    }
    $roll = random_int(1, $totalWeight);
    $cursor = 0;
    foreach ($candidates as $c) {
        $cursor += $c['weight'];
        if ($roll <= $cursor) {
            return (int) $c['idx'];
        }
    }
    return (int) $candidates[count($candidates) - 1]['idx'];
}

function kp_wheel_pick_pity_gold_or_red(array $odds): ?int
{
    return kp_wheel_pick_pity_prize($odds, 'gold_or_red');
}

/**
 * Executes a x1 or x10 Lucky Wheel spin atomically for either `point` or `ticket` pool.
 * Checks ban=0, character ownership, per-user scoped idempotency token, wallet balance, prize stock,
 * item_attr column support (fail-closed), and configurable Soft/Hard Pity.
 */
function kp_wheel_execute_spin(PDO $db, int $userId, int $charId, int $spinCount, string $requestToken, string $pool = 'point'): array
{
    $pool = kp_wheel_normalize_pool($pool);
    if ($userId < 1 || !in_array($spinCount, [1, 10], true) || !preg_match('/\A[a-f0-9]{32}\z/D', $requestToken)) {
        throw new InvalidArgumentException('Yêu cầu quay không hợp lệ.');
    }

    kp_wheel_ensure_tables($db);
    kp_mailbox_ensure_tables($db);

    // Verify account is active & unbanned directly against team_user (per AGENTS.md)
    $stAcc = $db->prepare('SELECT id, ban FROM team_user WHERE id = ? LIMIT 1');
    $stAcc->execute([$userId]);
    $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
    if (!$acc || (int) $acc['ban'] !== 0) {
        throw new RuntimeException('Tài khoản không hợp lệ hoặc đang bị khóa.');
    }

    // Verify recipient character belongs to this user
    $char = kp_points_validate_character($db, $userId, $charId);

    // Pre-check item_attr column support BEFORE opening transaction / deducting currency (fail-closed)
    $prePrizes = kp_wheel_list_prizes($db, true, false, $pool);
    foreach ($prePrizes as $pp) {
        if (!empty($pp['in_stock']) && trim((string) ($pp['item_attr'] ?? '')) !== '') {
            kp_wheel_assert_mail_attr_support($db);
            break;
        }
    }

    $scopedToken = kp_wheel_scoped_token($userId, $requestToken, 'spin_' . $pool);
    $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
    $forUpd = kp_wheel_for_update_clause($db, true);
    $pityTbl = kp_wheel_pity_table($pool);
    $hasSpinPoolCols = kp_wheel_column_exists($db, 'kp_lucky_wheel_spins', 'wheel_pool');

    // Ensure per-user wallet & pity rows exist BEFORE opening InnoDB transaction (avoids gap-lock contention).
    if ($pool === 'ticket') {
        $db->prepare(kp_wheel_sql($insertIgnore . ' kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent) VALUES (?, 0, 0, 0, 0)'))->execute([$userId]);
    } else {
        $db->prepare(kp_points_sql($insertIgnore . ' kp_points_wallet (user_id) VALUES (?)'))->execute([$userId]);
    }
    $db->prepare(kp_wheel_sql($insertIgnore . " {$pityTbl} (user_id, pity_count, total_pity_triggers) VALUES (?, 0, 0)"))->execute([$userId]);

    $db->beginTransaction();
    try {
        // 1. Lock per-user wallet FIRST so concurrent requests from the same user serialize cleanly
        //    and bypass REPEATABLE READ stale snapshots on replay checks.
        if ($pool === 'ticket') {
            $stWal = $db->prepare(kp_wheel_sql('SELECT balance FROM kp_lucky_wheel_ticket_wallet WHERE user_id = ?' . $forUpd));
        } else {
            $stWal = $db->prepare(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = ?' . $forUpd));
        }
        $stWal->execute([$userId]);
        $balanceBefore = $stWal->fetchColumn();

        // 2. Idempotency replay check (FOR UPDATE reads latest committed state for this scoped token)
        $stPrev = $db->prepare(kp_wheel_sql('SELECT * FROM kp_lucky_wheel_spins WHERE request_token = ? ORDER BY batch_index ASC' . $forUpd));
        $stPrev->execute([$scopedToken]);
        $existing = $stPrev->fetchAll(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) $existing[0]['user_id'] !== $userId) {
                throw new RuntimeException('Mã phiên quay không hợp lệ.');
            }
            $cfgNow = kp_wheel_get_config($db, false, $pool);
            $bal = max(0, (int) ($balanceBefore ?: 0));
            $stPityNow = $db->prepare(kp_wheel_sql("SELECT pity_count FROM {$pityTbl} WHERE user_id = ?"));
            $stPityNow->execute([$userId]);
            $pityNow = (int) ($stPityNow->fetchColumn() ?: 0);
            $db->commit();
            return kp_wheel_format_spin_response($existing, $bal, true, $pityNow, $cfgNow, $pool);
        }

        // Re-verify active unbanned account inside lock window (closes ban-race window)
        $stAcc2 = $db->prepare('SELECT ban FROM team_user WHERE id = ? LIMIT 1');
        $stAcc2->execute([$userId]);
        $banNow = $stAcc2->fetchColumn();
        if ($banNow === false || (int) $banNow !== 0) {
            throw new RuntimeException('Tài khoản không hợp lệ hoặc đang bị khóa.');
        }

        // 3. Lock config & active prizes for this pool
        $config = kp_wheel_get_config($db, true, $pool);
        if ((int) ($config['is_active'] ?? 0) !== 1) {
            throw new RuntimeException(($pool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng Quay Point') . ' hiện đang tạm đóng để bảo trì hoặc cập nhật giải thưởng.');
        }

        $prizes = kp_wheel_list_prizes($db, true, true, $pool);
        $hasAnyInStock = false;
        foreach ($prizes as $p) {
            if ($p['stock'] === null || (int) $p['stock'] > 0) {
                $hasAnyInStock = true;
                if (trim((string) ($p['item_attr'] ?? '')) !== '' && !kp_mailbox_has_attr_column($db, 'kpah_mail')) {
                    throw new RuntimeException('Bảng kpah_mail chưa có cột attach_item_attr để gửi trang bị có chỉ số tùy chỉnh. Hãy cập nhật/khởi động lại game server trước.');
                }
            }
        }
        if (!$hasAnyInStock) {
            throw new RuntimeException('Vòng quay hiện chưa có phần thưởng nào mở hoặc đã phát hết số lượng.');
        }

        $cost = $spinCount === 10 ? (int) $config['cost_x10'] : (int) $config['cost_x1'];
        if ($cost < 1) {
            throw new RuntimeException('Cấu hình giá lượt quay chưa hợp lệ.');
        }

        // 4. Deduct locked currency wallet (InnoDB Points OR InnoDB Spin Tickets)
        if ($pool === 'ticket') {
            if ($balanceBefore === false || (int) $balanceBefore < $cost) {
                throw new RuntimeException('Bạn không đủ Vé Quay (cần ' . number_format($cost, 0, ',', '.') . ' vé). Hãy mua thêm Vé bằng VNĐ!');
            }
            $balanceBefore = (int) $balanceBefore;
            $balanceAfter = $balanceBefore - $cost;

            $stDed = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = balance - ?, total_spent = total_spent + ? WHERE user_id = ? AND balance >= ?'));
            $stDed->execute([$cost, $cost, $userId, $cost]);
            if ($stDed->rowCount() !== 1) {
                throw new RuntimeException('Không trừ được Vé Quay. Vui lòng thử lại.');
            }
            $stTLed = $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note) VALUES (?, ?, ?, ?, ?, 0, ?)'));
            $stTLed->execute([
                $userId,
                -$cost,
                $balanceAfter,
                'spin',
                'wheel:' . $scopedToken,
                'Quay Vòng Vé Quay x' . $spinCount . ' cho NV ' . $char['charname'],
            ]);
        } else {
            if ($balanceBefore === false || (int) $balanceBefore < $cost) {
                throw new RuntimeException('Bạn không đủ Point để quay (cần ' . number_format($cost, 0, ',', '.') . ' Point).');
            }
            $balanceBefore = (int) $balanceBefore;
            $balanceAfter = $balanceBefore - $cost;

            $stDed = $db->prepare(kp_points_sql('UPDATE kp_points_wallet SET balance = balance - ?, total_spent = total_spent + ? WHERE user_id = ? AND balance >= ?'));
            $stDed->execute([$cost, $cost, $userId, $cost]);
            if ($stDed->rowCount() !== 1) {
                throw new RuntimeException('Không trừ được Point. Vui lòng thử lại.');
            }
            $stLed = $db->prepare(kp_points_sql('INSERT INTO kp_points_ledger (user_id, points_delta, source_type, source_ref, note) VALUES (?, ?, ?, ?, ?)'));
            $stLed->execute([
                $userId,
                -$cost,
                'lucky_wheel',
                'wheel:' . $scopedToken,
                'Quay Vòng quay may mắn x' . $spinCount . ' cho NV ' . $char['charname'],
            ]);
            kp_points_audit_append($db, $userId, null, null, 'lucky_wheel', 'wheel:' . $scopedToken, -$cost, $balanceBefore, $balanceAfter);
        }

        // 5. Lock player's pool-specific pity counter
        $pityMode = (string) ($config['pity_mode'] ?? ($pool === 'ticket' ? 'red_only' : 'gold_or_red'));
        $pityTarget = max(0, (int) ($config['pity_target'] ?? ($pool === 'ticket' ? 60 : KP_WHEEL_PITY_THRESHOLD)));
        $softStart = max(0, (int) ($config['soft_pity_start'] ?? 0));
        $softStepBp = max(0, (int) ($config['soft_pity_step_bp'] ?? 0));
        $pityEnabled = ($pityMode !== 'off' && $pityTarget > 0);

        $stPityLock = $db->prepare(kp_wheel_sql("SELECT pity_count, total_pity_triggers FROM {$pityTbl} WHERE user_id = ?" . $forUpd));
        $stPityLock->execute([$userId]);
        $pityRow = $stPityLock->fetch(PDO::FETCH_ASSOC) ?: ['pity_count' => 0, 'total_pity_triggers' => 0];
        $pityCount = max(0, (int) ($pityRow['pity_count'] ?? 0));
        $pityTriggers = max(0, (int) ($pityRow['total_pity_triggers'] ?? 0));

        // 5. Roll each spin with CSPRNG, Soft + Hard Pity, live stock updates, and instant kpah_mail delivery
        $expireDays = max(0, (int) ($config['mail_expire_days'] ?? 30));
        $stStock = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes SET stock = CASE WHEN stock IS NULL THEN NULL ELSE stock - 1 END, won_count = won_count + 1 WHERE id = ? AND (stock IS NULL OR stock > 0)'));
        $stLog = $hasSpinPoolCols
            ? $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_spins (request_token, batch_index, batch_size, wheel_pool, currency_type, user_id, char_id, char_name, points_spent, is_win, prize_id, prize_title, rarity, icon_url, mail_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'))
            : $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_spins (request_token, batch_index, batch_size, user_id, char_id, char_name, points_spent, is_win, prize_id, prize_title, rarity, icon_url, mail_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));

        $execLog = static function (array $vals) use ($stLog, $hasSpinPoolCols, $pool): void {
            if ($hasSpinPoolCols) {
                $stLog->execute([
                    $vals[0], $vals[1], $vals[2], $pool, $pool,
                    $vals[3], $vals[4], $vals[5], $vals[6], $vals[7], $vals[8], $vals[9], $vals[10], $vals[11], $vals[12],
                ]);
            } else {
                $stLog->execute($vals);
            }
        };

        $results = [];
        for ($i = 0; $i < $spinCount; $i++) {
            $odds = kp_wheel_compute_odds($config, $prizes);
            if ($pityEnabled) {
                $pityCount++;
            }
            $pickedIdx = null;
            $isPityHit = false;

            if ($pityEnabled && $pityCount >= $pityTarget) {
                $pityIdx = kp_wheel_pick_pity_prize($odds, $pityMode);
                if ($pityIdx !== null) {
                    $pickedIdx = $pityIdx;
                    $isPityHit = true;
                } else {
                    // Hold pity at target-1 if Admin temporarily has 0 target prizes in stock
                    $pityCount = max(0, $pityTarget - 1);
                }
            }

            if (!$isPityHit) {
                $rollOdds = ($pityEnabled && $softStart > 0 && $softStepBp > 0 && $pityCount >= $softStart)
                    ? kp_wheel_apply_soft_pity($odds, $pityMode, $pityCount, $softStart, $softStepBp)
                    : $odds;
                $roll = random_int(1, 1000000);
                if ($roll > $rollOdds['miss_units']) {
                    $cursor = $rollOdds['miss_units'];
                    foreach ($rollOdds['prizes'] as $idx => $op) {
                        $u = (int) $op['micro_units'];
                        if ($u <= 0) continue;
                        $cursor += $u;
                        if ($roll <= $cursor) {
                            $pickedIdx = $idx;
                            break;
                        }
                    }
                }
            }

            $spentThisRow = ($i === 0) ? $cost : 0;
            if ($pickedIdx === null) {
                $execLog([
                    $scopedToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
                    $spentThisRow, 0, null, 'Chúc bạn may mắn lần sau', 'miss', '', null,
                ]);
                $results[] = [
                    'batch_index' => $i, 'is_win' => 0, 'prize_id' => null,
                    'prize_title' => 'Chúc bạn may mắn lần sau', 'rarity' => 'miss',
                    'icon_url' => '', 'mail_id' => null, 'is_pity' => false,
                ];
            } else {
                $won = $prizes[$pickedIdx];
                $stStock->execute([(int) $won['id']]);
                if ($stStock->rowCount() !== 1) {
                    if ($isPityHit && $pityEnabled) {
                        $pityCount = max(0, $pityTarget - 1);
                    }
                    $execLog([
                        $scopedToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
                        $spentThisRow, 0, null, 'Chúc bạn may mắn lần sau', 'miss', '', null,
                    ]);
                    $results[] = [
                        'batch_index' => $i, 'is_win' => 0, 'prize_id' => null,
                        'prize_title' => 'Chúc bạn may mắn lần sau', 'rarity' => 'miss',
                        'icon_url' => '', 'mail_id' => null, 'is_pity' => false,
                    ];
                    continue;
                }
                if ($prizes[$pickedIdx]['stock'] !== null) {
                    $prizes[$pickedIdx]['stock'] = max(0, (int) $prizes[$pickedIdx]['stock'] - 1);
                }

                $wonRarity = (string) $won['rarity'];
                $shouldResetPity = $pityEnabled && (
                    ($pityMode === 'red_only' && $wonRarity === 'red')
                    || ($pityMode === 'gold_or_red' && ($wonRarity === 'gold' || $wonRarity === 'red'))
                );
                if ($shouldResetPity) {
                    $pityCount = 0;
                    if ($isPityHit) {
                        $pityTriggers++;
                    }
                }

                $rarityInfo = kp_wheel_rarities()[$wonRarity] ?? kp_wheel_rarities()['gray'];
                $mailTitle = ($pool === 'ticket' ? 'Thưởng Vé Quay: ' : 'Thưởng Vòng Quay: ') . kp_mailbox_clean_text((string) $won['title'], 36);
                $mailBody = 'Chúc mừng nhân vật ' . $char['charname'] . ' đã quay trúng [' . $rarityInfo['short'] . '] '
                          . $won['title'] . ($isPityHit ? (' (Bảo hiểm mốc ' . $pityTarget . ' lượt)') : '')
                          . ' trên ' . ($pool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng Quay May Mắn') . ' Web! Hãy nhận quà vào hành trang.';
                $mailId = kp_mailbox_insert_for_char(
                    $db,
                    KP_MAIL_TYPE_LUCKY_WHEEL,
                    $pool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng quay',
                    (int) $char['id'],
                    (string) $char['charname'],
                    $mailTitle,
                    $mailBody,
                    kp_wheel_prize_to_mail_reward($won),
                    $expireDays
                );

                $execLog([
                    $scopedToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
                    $spentThisRow, 1, (int) $won['id'], (string) $won['title'], $wonRarity,
                    (string) $won['icon_url'], $mailId,
                ]);
                $results[] = [
                    'batch_index' => $i, 'is_win' => 1, 'prize_id' => (int) $won['id'],
                    'prize_title' => (string) $won['title'], 'rarity' => $wonRarity,
                    'icon_url' => (string) $won['icon_url'], 'mail_id' => $mailId, 'is_pity' => $isPityHit,
                ];
            }
        }

        $stPitySave = $db->prepare(kp_wheel_sql("UPDATE {$pityTbl} SET pity_count = ?, total_pity_triggers = ? WHERE user_id = ?"));
        $stPitySave->execute([$pityCount, $pityTriggers, $userId]);

        $db->commit();
        return kp_wheel_format_spin_response($results, $balanceAfter, false, $pityCount, $config, $pool);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function kp_wheel_format_spin_response(array $rows, int $balance, bool $replayed, int $pityCount = 0, ?array $config = null, string $pool = 'point'): array
{
    $pool = kp_wheel_normalize_pool($pool);
    $cfg = $config ?: kp_wheel_default_config($pool);
    $items = [];
    $winCount = 0;
    foreach ($rows as $r) {
        $isWin = (int) ($r['is_win'] ?? 0) === 1;
        if ($isWin) $winCount++;
        $items[] = [
            'index' => (int) ($r['batch_index'] ?? 0),
            'is_win' => $isWin,
            'prize_id' => $r['prize_id'] !== null ? (int) $r['prize_id'] : null,
            'title' => (string) ($r['prize_title'] ?? ''),
            'rarity' => (string) ($r['rarity'] ?? 'miss'),
            'icon_url' => (string) ($r['icon_url'] ?? ''),
            'mail_id' => $r['mail_id'] !== null ? (int) $r['mail_id'] : null,
            'is_pity' => !empty($r['is_pity']),
        ];
    }
    return [
        'ok' => true,
        'replayed' => $replayed,
        'pool' => $pool,
        'balance' => $balance,
        'pity_count' => $pityCount,
        'pity_target' => (int) ($cfg['pity_target'] ?? ($pool === 'ticket' ? 60 : KP_WHEEL_PITY_THRESHOLD)),
        'pity_mode' => (string) ($cfg['pity_mode'] ?? ($pool === 'ticket' ? 'red_only' : 'gold_or_red')),
        'win_count' => $winCount,
        'next_token' => bin2hex(random_bytes(16)),
        'results' => $items,
    ];
}

/**
 * Buys Spin Tickets with player's VNĐ wallet (`team_user.vnd` — MyISAM) safely using:
 * write-ahead InnoDB journal -> MyISAM compare-and-set debit -> InnoDB ticket credit -> `needs_review` alert on error.
 */
function kp_wheel_buy_tickets(PDO $db, int $userId, string $packageKey, int $customQty, string $requestToken): array
{
    if ($userId < 1 || !preg_match('/\A[a-f0-9]{32}\z/D', $requestToken)) {
        throw new InvalidArgumentException('Yêu cầu mua Vé Quay không hợp lệ.');
    }
    kp_wheel_ensure_tables($db);

    $shop = kp_wheel_get_ticket_shop($db);
    if ((int) ($shop['is_active'] ?? 0) !== 1) {
        throw new RuntimeException('Cửa hàng mua Vé Quay bằng VNĐ hiện đang tạm đóng.');
    }
    $pkg = kp_wheel_resolve_ticket_package($shop, $packageKey, $customQty);
    $ticketsQty = (int) $pkg['tickets_qty'];
    $vndCost = (int) $pkg['vnd_cost'];
    if ($ticketsQty < 1 || $ticketsQty > 5000 || $vndCost < 1000 || $vndCost > 1000000000) {
        throw new InvalidArgumentException('Số lượng vé hoặc tổng tiền VNĐ không hợp lệ.');
    }
    $scopedToken = kp_wheel_scoped_token($userId, $requestToken, 'buy_ticket');

    // Serialize all VNĐ -> Ticket purchases per user to eliminate MyISAM concurrent-purchase races.
    $lockName = 'kp_wheel_buy_u_' . $userId;
    if (!kp_wheel_acquire_user_lock($db, $lockName, 4)) {
        throw new RuntimeException('Bạn đang có một giao dịch mua Vé Quay đang xử lý. Vui lòng chờ vài giây rồi thử lại.');
    }

    try {
        // 1. Verify active unbanned account & VND balance on team_user
        $stAcc = $db->prepare('SELECT id, username, vnd, ban FROM team_user WHERE id = ? LIMIT 1');
        $stAcc->execute([$userId]);
        $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
        if (!$acc || (int) $acc['ban'] !== 0) {
            throw new RuntimeException('Tài khoản không hợp lệ hoặc đang bị khóa.');
        }
        $username = (string) $acc['username'];
        $vndBefore = (int) ($acc['vnd'] ?? 0);

        // 2. Idempotency replay check
        $stPrev = $db->prepare(kp_wheel_sql('SELECT * FROM kp_lucky_wheel_ticket_orders WHERE order_token = ? LIMIT 1'));
        $stPrev->execute([$scopedToken]);
        $prev = $stPrev->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            if ((int) $prev['user_id'] !== $userId) {
                throw new RuntimeException('Mã phiên mua vé không hợp lệ.');
            }
            $prevStatus = (string) ($prev['status'] ?? '');
            if ($prevStatus === 'completed') {
                return [
                    'ok' => true,
                    'replayed' => true,
                    'order_id' => (int) $prev['id'],
                    'tickets_added' => (int) $prev['tickets_qty'],
                    'vnd_spent' => (int) $prev['vnd_cost'],
                    'ticket_balance' => kp_wheel_ticket_balance($db, $userId),
                    'vnd_balance' => $vndBefore,
                    'next_token' => bin2hex(random_bytes(16)),
                ];
            }
            if ($prevStatus === 'debited' || $prevStatus === 'needs_review') {
                throw new RuntimeException('Đơn mua Vé Quay #' . (int) $prev['id'] . ' đang chờ Admin đối soát, không trừ tiền lại. Vui lòng liên hệ Admin.');
            }
            throw new RuntimeException('Phiên mua vé này đã được xử lý hoặc đang chờ phản hồi. Vui lòng tải lại trang.');
        }

        // Check wallet cap BEFORE deducting MyISAM VND so INT UNSIGNED can never overflow
        $curTickets = kp_wheel_ticket_balance($db, $userId);
        if ($curTickets + $ticketsQty > KP_WHEEL_MAX_TICKET_BALANCE) {
            throw new RuntimeException('Số lượng Vé Quay trong tài khoản đã đạt giới hạn tối đa.');
        }

        if ($vndBefore < $vndCost) {
            throw new RuntimeException('Số dư VNĐ không đủ để mua ' . $pkg['label'] . ' (cần ' . number_format($vndCost, 0, ',', '.') . 'đ, hiện có ' . number_format($vndBefore, 0, ',', '.') . 'đ).');
        }
        $vndAfterExpected = $vndBefore - $vndCost;

        // 3. Write-ahead journal BEFORE touching MyISAM team_user.vnd
        try {
            $stIns = $db->prepare(kp_wheel_sql(
                'INSERT INTO kp_lucky_wheel_ticket_orders (order_token, user_id, username, package_key, tickets_qty, vnd_cost, balance_before, balance_after, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            ));
            $stIns->execute([$scopedToken, $userId, $username, $pkg['package_key'], $ticketsQty, $vndCost, $vndBefore, $vndAfterExpected, 'prepared']);
            $orderId = (int) $db->lastInsertId();
        } catch (PDOException $e) {
            if (function_exists('kp_log')) kp_log('wheel ticket order journal insert failed', $e);
            throw new RuntimeException('Phiên mua vé đã tồn tại hoặc máy chủ đang bận. Vui lòng tải lại trang.');
        }

        // 4. Compare-and-set debit on MyISAM team_user.vnd (not rollbackable once executed!)
        $stDebit = $db->prepare('UPDATE team_user SET vnd = vnd - ? WHERE id = ? AND ban = 0 AND vnd >= ?');
        $stDebit->bindValue(1, $vndCost, PDO::PARAM_INT);
        $stDebit->bindValue(2, $userId, PDO::PARAM_INT);
        $stDebit->bindValue(3, $vndCost, PDO::PARAM_INT);
        $stDebit->execute();
        if ($stDebit->rowCount() !== 1) {
            try {
                $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'failed', error_note = ? WHERE id = ? AND status = 'prepared'"))
                   ->execute(['Không đủ VNĐ hoặc tài khoản bị khóa lúc trừ tiền', $orderId]);
            } catch (Throwable $ignore) {
            }
            throw new RuntimeException('Không đủ số dư VNĐ hoặc trạng thái tài khoản vừa thay đổi. Chưa trừ tiền.');
        }

        // 5. Mark debited (wrapped so MyISAM debit is never retried even if status write throws)
        try {
            $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'debited' WHERE id = ? AND status = 'prepared'"))->execute([$orderId]);
        } catch (Throwable $markErr) {
            if (function_exists('kp_log')) kp_log('wheel ticket order mark debited failed for #' . $orderId, $markErr);
        }

        // 6. Credit InnoDB Spin Ticket wallet + ledger + mark completed atomically (guarded against concurrent reconcile!)
        $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $forUpd = kp_wheel_for_update_clause($db, true);
        $orderRef = 'order:' . $orderId;
        $db->prepare(kp_wheel_sql($insertIgnore . ' kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent) VALUES (?, 0, 0, 0, 0)'))->execute([$userId]);

        try {
            $db->beginTransaction();
            $stOrdLock = $db->prepare(kp_wheel_sql('SELECT status FROM kp_lucky_wheel_ticket_orders WHERE id = ?' . $forUpd));
            $stOrdLock->execute([$orderId]);
            $ordStatusNow = (string) ($stOrdLock->fetchColumn() ?: '');
            if (!in_array($ordStatusNow, ['prepared', 'debited'], true)) {
                throw new RuntimeException('Trạng thái đơn #' . $orderId . ' đã thay đổi (' . $ordStatusNow . ').');
            }

            $stDupCred = $db->prepare(kp_wheel_sql("SELECT 1 FROM kp_lucky_wheel_ticket_ledger WHERE source_ref = ? AND source_type IN ('buy_vnd', 'reconcile') LIMIT 1"));
            $stDupCred->execute([$orderRef]);
            if ($stDupCred->fetchColumn() !== false) {
                throw new RuntimeException('Đơn #' . $orderId . ' đã được ghi nhận cộng vé trước đó.');
            }

            $stWal = $db->prepare(kp_wheel_sql('SELECT balance FROM kp_lucky_wheel_ticket_wallet WHERE user_id = ?' . $forUpd));
            $stWal->execute([$userId]);
            $tBefore = (int) ($stWal->fetchColumn() ?: 0);
            if ($tBefore + $ticketsQty > KP_WHEEL_MAX_TICKET_BALANCE) {
                throw new RuntimeException('Vượt quá giới hạn số dư Vé Quay tối đa.');
            }
            $tAfter = $tBefore + $ticketsQty;

            $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = balance + ?, total_bought = total_bought + ? WHERE user_id = ?'))
               ->execute([$ticketsQty, $ticketsQty, $userId]);
            $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note) VALUES (?, ?, ?, ?, ?, ?, ?)'))
               ->execute([
                   $userId,
                   $ticketsQty,
                   $tAfter,
                   'buy_vnd',
                   $orderRef,
                   $vndCost,
                   'Mua ' . $pkg['label'] . ' bằng ' . number_format($vndCost, 0, ',', '.') . 'đ',
               ]);
            $stDone = $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'completed', completed_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('prepared', 'debited')"));
            $stDone->execute([$orderId]);
            if ($stDone->rowCount() !== 1) {
                throw new RuntimeException('Không thể hoàn tất cập nhật đơn #' . $orderId . '.');
            }
            $db->commit();
        } catch (Throwable $creditErr) {
            if ($db->inTransaction()) $db->rollBack();
            if (function_exists('kp_log')) kp_log('wheel ticket credit failed after VND debit for order #' . $orderId, $creditErr);
            try {
                $errNote = substr(preg_replace('/[\r\n\t]+/', ' ', $creditErr->getMessage()), 0, 240);
                $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'needs_review', error_note = ? WHERE id = ? AND status IN ('prepared', 'debited')"))
                   ->execute([$errNote, $orderId]);
            } catch (Throwable $ignore) {
            }
            if (function_exists('kp_admin_notify')) {
                kp_admin_notify(
                    'Đơn mua Vé Quay cần đối soát',
                    'Đơn #' . $orderId . ' (' . $username . ' mua ' . $ticketsQty . ' vé = ' . number_format($vndCost, 0, ',', '.') . 'đ) đã trừ VNĐ nhưng chưa cộng vé.',
                    'payment',
                    '/quan-tri/vong-quay'
                );
            }
            throw new RuntimeException('Đã trừ ' . number_format($vndCost, 0, ',', '.') . 'đ nhưng hệ thống chưa cộng được Vé Quay. Đơn #' . $orderId . ' đã chuyển Admin đối soát cộng bù, vui lòng không mua lặp lại.');
        }

        // Re-read authoritative VND balance after debit
        $stVndNow = $db->prepare('SELECT vnd FROM team_user WHERE id = ? LIMIT 1');
        $stVndNow->execute([$userId]);
        $vndNow = max(0, (int) ($stVndNow->fetchColumn() ?: 0));

        return [
            'ok' => true,
            'replayed' => false,
            'order_id' => $orderId,
            'tickets_added' => $ticketsQty,
            'vnd_spent' => $vndCost,
            'ticket_balance' => $tAfter,
            'vnd_balance' => $vndNow,
            'next_token' => bin2hex(random_bytes(16)),
        ];
    } finally {
        kp_wheel_release_user_lock($db, $lockName);
    }
}

/**
 * Admin reconciliation for ambiguous/failed-credit ticket purchase orders (`debited` / `needs_review`).
 */
function kp_wheel_admin_reconcile_ticket_order(PDO $db, int $orderId, string $decision, string $adminName, string $note = ''): array
{
    if ($orderId < 1 || !in_array($decision, ['grant', 'close'], true)) {
        throw new InvalidArgumentException('Thao tác đối soát đơn Vé Quay không hợp lệ.');
    }
    kp_wheel_ensure_tables($db);
    $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
    $forUpd = kp_wheel_for_update_clause($db, true);
    $cleanNote = kp_mailbox_clean_text($note, 160);

    $db->beginTransaction();
    try {
        $st = $db->prepare(kp_wheel_sql('SELECT * FROM kp_lucky_wheel_ticket_orders WHERE id = ?' . $forUpd));
        $st->execute([$orderId]);
        $ord = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ord) {
            throw new RuntimeException('Không tìm thấy đơn mua Vé Quay #' . $orderId . '.');
        }
        if (!in_array((string) $ord['status'], ['debited', 'needs_review'], true)) {
            throw new RuntimeException('Đơn #' . $orderId . ' không còn ở trạng thái cần đối soát (' . $ord['status'] . ').');
        }

        $uid = (int) $ord['user_id'];
        $qty = (int) $ord['tickets_qty'];
        $vnd = (int) $ord['vnd_cost'];

        if ($decision === 'grant') {
            $stAccBan = $db->prepare('SELECT ban FROM team_user WHERE id = ? LIMIT 1');
            $stAccBan->execute([$uid]);
            $accBan = $stAccBan->fetchColumn();
            if ($accBan === false || (int) $accBan !== 0) {
                throw new RuntimeException('Tài khoản chủ đơn #' . $orderId . ' không tồn tại hoặc đang bị khóa (ban). Hãy mở khóa hoặc đóng đơn.');
            }
            $orderRef = 'order:' . $orderId;
            $stDupCred = $db->prepare(kp_wheel_sql("SELECT 1 FROM kp_lucky_wheel_ticket_ledger WHERE source_ref = ? AND source_type IN ('buy_vnd', 'reconcile') LIMIT 1"));
            $stDupCred->execute([$orderRef]);
            if ($stDupCred->fetchColumn() !== false) {
                throw new RuntimeException('Đơn #' . $orderId . ' đã từng được cộng vé trong sổ cái, chặn cộng trùng!');
            }

            $db->prepare(kp_wheel_sql($insertIgnore . ' kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent) VALUES (?, 0, 0, 0, 0)'))->execute([$uid]);
            $stWal = $db->prepare(kp_wheel_sql('SELECT balance FROM kp_lucky_wheel_ticket_wallet WHERE user_id = ?' . $forUpd));
            $stWal->execute([$uid]);
            $tBefore = (int) ($stWal->fetchColumn() ?: 0);
            if ($tBefore + $qty > KP_WHEEL_MAX_TICKET_BALANCE) {
                throw new RuntimeException('Số dư vé sau cộng vượt quá giới hạn cho phép.');
            }
            $tAfter = $tBefore + $qty;

            $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = balance + ?, total_bought = total_bought + ? WHERE user_id = ?'))
               ->execute([$qty, $qty, $uid]);
            $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note) VALUES (?, ?, ?, ?, ?, ?, ?)'))
               ->execute([
                   $uid,
                   $qty,
                   $tAfter,
                   'reconcile',
                   $orderRef,
                   $vnd,
                   'Admin ' . $adminName . ' đối soát cộng bù đơn #' . $orderId . ($cleanNote !== '' ? (' — ' . $cleanNote) : ''),
               ]);
            $stUpd = $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'completed', error_note = ?, completed_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('debited', 'needs_review')"));
            $stUpd->execute(['Đã cộng bù bởi ' . $adminName . ($cleanNote !== '' ? (': ' . $cleanNote) : ''), $orderId]);
            if ($stUpd->rowCount() !== 1) {
                throw new RuntimeException('Đơn #' . $orderId . ' vừa được xử lý bởi thao tác khác.');
            }
            $db->commit();

            if (function_exists('kp_center_notify')) {
                kp_center_notify(
                    $uid,
                    'Đã cộng bù ' . number_format($qty, 0, ',', '.') . ' Vé Quay',
                    'Admin đã kiểm tra đơn #' . $orderId . ' và cộng đủ ' . number_format($qty, 0, ',', '.') . ' Vé Quay vào tài khoản của bạn.',
                    'payment',
                    '/vong-quay'
                );
            }
            return ['order_id' => $orderId, 'status' => 'completed', 'tickets_granted' => $qty, 'ticket_balance' => $tAfter];
        }

        // decision === 'close' (Admin manually resolved/refunded outside)
        $stUpd = $db->prepare(kp_wheel_sql("UPDATE kp_lucky_wheel_ticket_orders SET status = 'failed', error_note = ? WHERE id = ? AND status IN ('debited', 'needs_review')"));
        $stUpd->execute(['Admin ' . $adminName . ' đóng đơn' . ($cleanNote !== '' ? (': ' . $cleanNote) : ''), $orderId]);
        if ($stUpd->rowCount() !== 1) {
            throw new RuntimeException('Đơn #' . $orderId . ' vừa được xử lý bởi thao tác khác.');
        }
        $db->commit();
        return ['order_id' => $orderId, 'status' => 'failed', 'tickets_granted' => 0];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Admin grant or revoke Spin Tickets for 1..100 specified usernames (event gift / compensation / adjustment).
 */
function kp_wheel_admin_adjust_tickets(PDO $db, array $rawUsernames, string $mode, int $qty, string $reason, bool $notifyUsers, string $adminName): array
{
    if (!in_array($mode, ['grant', 'revoke'], true)) {
        throw new InvalidArgumentException('Chế độ tặng/thu hồi vé không hợp lệ.');
    }
    if ($qty < 1 || $qty > 100000) {
        throw new InvalidArgumentException('Số lượng Vé Quay mỗi tài khoản phải từ 1 đến 100.000.');
    }
    $cleanReason = kp_mailbox_clean_text($reason, 140);
    if ($cleanReason === '') {
        $cleanReason = $mode === 'grant' ? 'Quà sự kiện từ Admin' : 'Điều chỉnh Vé Quay bởi Admin';
    }

    $targets = [];
    $seenLower = [];
    foreach ($rawUsernames as $raw) {
        $u = trim((string) $raw);
        if ($u === '') continue;
        $low = strtolower($u);
        if (isset($seenLower[$low])) continue;
        $seenLower[$low] = true;
        $targets[] = $u;
    }
    if (!$targets) {
        throw new InvalidArgumentException('Vui lòng nhập ít nhất 1 tên tài khoản (username).');
    }
    if (count($targets) > 100) {
        throw new InvalidArgumentException('Mỗi lần chỉ xử lý tối đa 100 tài khoản riêng lẻ (nếu phát toàn server hãy dùng mục Phát sự kiện toàn server).');
    }

    kp_wheel_ensure_tables($db);

    // Resolve all usernames before opening write transaction
    $resolved = [];
    $stFind = $db->prepare('SELECT id, username, ban FROM team_user WHERE LOWER(username) = LOWER(?) LIMIT 1');
    foreach ($targets as $uname) {
        $stFind->execute([$uname]);
        $row = $stFind->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Không tìm thấy tài khoản "' . $uname . '" trong hệ thống.');
        }
        if ($mode === 'grant' && (int) $row['ban'] !== 0) {
            throw new InvalidArgumentException('Tài khoản "' . $row['username'] . '" đang bị khóa (ban), không thể tặng Vé Quay.');
        }
        $resolved[] = ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'ban' => (int) $row['ban']];
    }
    // Sort by user_id ASC so concurrent Admin adjustments never deadlock on wallet row locks.
    usort($resolved, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
    $forUpd = kp_wheel_for_update_clause($db, true);
    $batchRef = 'adm:' . substr(bin2hex(random_bytes(8)), 0, 16);

    $db->beginTransaction();
    try {
        $updated = [];
        foreach ($resolved as $acc) {
            $uid = $acc['id'];
            $db->prepare(kp_wheel_sql($insertIgnore . ' kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent) VALUES (?, 0, 0, 0, 0)'))->execute([$uid]);
            $stWal = $db->prepare(kp_wheel_sql('SELECT balance FROM kp_lucky_wheel_ticket_wallet WHERE user_id = ?' . $forUpd));
            $stWal->execute([$uid]);
            $before = (int) ($stWal->fetchColumn() ?: 0);

            if ($mode === 'grant') {
                if ($before + $qty > KP_WHEEL_MAX_TICKET_BALANCE) {
                    throw new RuntimeException('Tài khoản ' . $acc['username'] . ' vượt quá giới hạn số dư Vé Quay tối đa.');
                }
                $after = $before + $qty;
                $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = balance + ?, total_gifted = total_gifted + ? WHERE user_id = ?'))
                   ->execute([$qty, $qty, $uid]);
                $delta = $qty;
                $srcType = 'admin_grant';
            } else {
                if ($before < $qty) {
                    throw new RuntimeException('Tài khoản ' . $acc['username'] . ' chỉ còn ' . number_format($before, 0, ',', '.') . ' vé, không thể thu hồi ' . number_format($qty, 0, ',', '.') . ' vé.');
                }
                $after = $before - $qty;
                $stRev = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = balance - ? WHERE user_id = ? AND balance >= ?'));
                $stRev->execute([$qty, $uid, $qty]);
                if ($stRev->rowCount() !== 1) {
                    throw new RuntimeException('Không thể thu hồi vé của ' . $acc['username'] . '.');
                }
                $delta = -$qty;
                $srcType = 'admin_revoke';
            }

            $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note) VALUES (?, ?, ?, ?, ?, 0, ?)'))
               ->execute([$uid, $delta, $after, $srcType, $batchRef, $cleanReason . ' (Admin: ' . $adminName . ')']);
            $updated[] = ['user_id' => $uid, 'username' => $acc['username'], 'balance_after' => $after];
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    if ($notifyUsers && $mode === 'grant' && function_exists('kp_center_notify')) {
        $title = 'Bạn nhận được +' . number_format($qty, 0, ',', '.') . ' Vé Quay!';
        $body = $cleanReason . '. Vào Vòng Quay May Mắn (tab Vòng Vé Quay) để sử dụng ngay!';
        foreach ($updated as $u) {
            kp_center_notify((int) $u['user_id'], $title, $body, 'gift', '/vong-quay');
        }
    }

    return ['count' => count($updated), 'qty' => $qty, 'mode' => $mode, 'accounts' => $updated];
}

/**
 * Admin server-wide Event Ticket Gift to all unbanned accounts (optionally requiring an active character >= minCharLevel).
 */
function kp_wheel_admin_gift_all_tickets(PDO $db, int $qty, int $minCharLevel, string $reason, bool $notifyUsers, string $adminName): array
{
    if ($qty < 1 || $qty > 1000) {
        throw new InvalidArgumentException('Số lượng Vé phát toàn server phải từ 1 đến 1.000 vé/tài khoản.');
    }
    if ($minCharLevel < 0 || $minCharLevel > 999) {
        throw new InvalidArgumentException('Cấp nhân vật tối thiểu không hợp lệ (0..999).');
    }
    $cleanReason = kp_mailbox_clean_text($reason, 140);
    if ($cleanReason === '') {
        throw new InvalidArgumentException('Vui lòng nhập tên sự kiện hoặc lý do phát Vé Quay toàn server.');
    }

    kp_wheel_ensure_tables($db);
    $batchRef = 'event:' . substr(bin2hex(random_bytes(8)), 0, 16);
    $note = $cleanReason . ' (Phát sự kiện bởi ' . $adminName . ($minCharLevel > 0 ? (', NV Lv>=' . $minCharLevel) : '') . ')';
    $isSqlite = kp_mailbox_is_sqlite($db);

    if ($minCharLevel > 0) {
        $eligibleSelect = 'SELECT DISTINCT u.id FROM team_user u
            INNER JOIN tob_char c ON c.userId = u.id AND c.del = 1 AND c.ban = 0 AND c.lastLv IS NOT NULL AND c.lastLv >= ?
            WHERE u.id > 0 AND u.ban = 0';
        $eligibleParams = [$minCharLevel];
    } else {
        $eligibleSelect = 'SELECT id FROM team_user WHERE id > 0 AND ban = 0';
        $eligibleParams = [];
    }

    $stCount = $db->prepare('SELECT COUNT(*) FROM (' . $eligibleSelect . ') AS kp_elig');
    if ($eligibleParams) {
        $stCount->bindValue(1, $minCharLevel, PDO::PARAM_INT);
    }
    $stCount->execute();
    $eligibleCount = (int) $stCount->fetchColumn();
    if ($eligibleCount < 1) {
        throw new RuntimeException('Không có tài khoản hợp lệ nào thỏa điều kiện để phát Vé Quay.');
    }

    $db->beginTransaction();
    try {
        if ($isSqlite) {
            $stUp = $db->prepare(kp_wheel_sql(
                'INSERT INTO kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent)
                 SELECT e.id, ?, 0, ?, 0 FROM (' . $eligibleSelect . ') AS e WHERE 1 = 1
                 ON CONFLICT(user_id) DO UPDATE SET
                   balance = balance + excluded.balance,
                   total_gifted = total_gifted + excluded.total_gifted,
                   updated_at = CURRENT_TIMESTAMP'
            ));
        } else {
            $stUp = $db->prepare(kp_wheel_sql(
                'INSERT INTO kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent)
                 SELECT e.id, ?, 0, ?, 0 FROM (' . $eligibleSelect . ') AS e
                 ON DUPLICATE KEY UPDATE
                   balance = balance + VALUES(balance),
                   total_gifted = total_gifted + VALUES(total_gifted),
                   updated_at = CURRENT_TIMESTAMP'
            ));
        }
        $stUp->bindValue(1, $qty, PDO::PARAM_INT);
        $stUp->bindValue(2, $qty, PDO::PARAM_INT);
        if ($eligibleParams) {
            $stUp->bindValue(3, $minCharLevel, PDO::PARAM_INT);
        }
        $stUp->execute();

        $stLed = $db->prepare(kp_wheel_sql(
            'INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note)
             SELECT w.user_id, ?, w.balance, ?, ?, 0, ?
             FROM kp_lucky_wheel_ticket_wallet w
             INNER JOIN (' . $eligibleSelect . ') AS e ON e.id = w.user_id'
        ));
        $stLed->bindValue(1, $qty, PDO::PARAM_INT);
        $stLed->bindValue(2, 'event_gift', PDO::PARAM_STR);
        $stLed->bindValue(3, $batchRef, PDO::PARAM_STR);
        $stLed->bindValue(4, $note, PDO::PARAM_STR);
        if ($eligibleParams) {
            $stLed->bindValue(5, $minCharLevel, PDO::PARAM_INT);
        }
        $stLed->execute();
        $granted = $stLed->rowCount();

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    if ($notifyUsers && function_exists('kp_center_sql')) {
        try {
            $title = 'Quà sự kiện: +' . number_format($qty, 0, ',', '.') . ' Vé Quay!';
            $body = $cleanReason . '. Mở Vòng Quay May Mắn → tab Vòng Vé Quay để quay thưởng ngay!';
            $stNotif = $db->prepare(kp_center_sql(
                'INSERT INTO kp_user_notifications (user_id, title, body, category, link_path, is_read)
                 SELECT e.id, ?, ?, ?, ?, 0 FROM (' . $eligibleSelect . ') AS e'
            ));
            $stNotif->bindValue(1, $title, PDO::PARAM_STR);
            $stNotif->bindValue(2, $body, PDO::PARAM_STR);
            $stNotif->bindValue(3, 'gift', PDO::PARAM_STR);
            $stNotif->bindValue(4, '/vong-quay', PDO::PARAM_STR);
            if ($eligibleParams) {
                $stNotif->bindValue(5, $minCharLevel, PDO::PARAM_INT);
            }
            $stNotif->execute();
        } catch (Throwable $notifErr) {
            if (function_exists('kp_log')) kp_log('event ticket broadcast notify skipped', $notifErr);
        }
    }

    return ['count' => $granted > 0 ? $granted : $eligibleCount, 'qty' => $qty, 'batch_ref' => $batchRef];
}

function kp_wheel_ticket_orders_recent(PDO $db, int $limit = 40, bool $attentionOnly = false): array
{
    kp_wheel_ensure_tables($db);
    $limit = max(1, min(100, $limit));
    $where = $attentionOnly ? " WHERE status IN ('debited', 'needs_review')" : '';
    $sql = kp_wheel_sql("SELECT * FROM kp_lucky_wheel_ticket_orders{$where} ORDER BY id DESC LIMIT {$limit}");
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_ticket_ledger_for_user(PDO $db, int $userId, int $limit = 20): array
{
    if ($userId < 1) return [];
    kp_wheel_ensure_tables($db);
    $limit = max(1, min(60, $limit));
    $st = $db->prepare(kp_wheel_sql("SELECT id, tickets_delta, balance_after, source_type, vnd_amount, note, created_at
                        FROM kp_lucky_wheel_ticket_ledger
                        WHERE user_id = ?
                        ORDER BY id DESC LIMIT {$limit}"));
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_ticket_ledger_recent(PDO $db, int $limit = 35): array
{
    kp_wheel_ensure_tables($db);
    $limit = max(1, min(100, $limit));
    $sql = kp_wheel_sql("SELECT l.*, u.username
            FROM kp_lucky_wheel_ticket_ledger l
            LEFT JOIN team_user u ON u.id = l.user_id
            ORDER BY l.id DESC LIMIT {$limit}");
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Deletes spin logs below Gold tier (miss, gray, green, purple), keeping only Gold & Red wins.
 */
function kp_wheel_admin_prune_non_gold_logs(PDO $db): int
{
    kp_wheel_ensure_tables($db);
    $st = $db->prepare(kp_wheel_sql("DELETE FROM kp_lucky_wheel_spins WHERE is_win = 0 OR rarity NOT IN ('gold', 'red')"));
    $st->execute();
    return $st->rowCount();
}

function kp_wheel_prune_legacy_logs_once(PDO $db): void
{
    static $checked = false;
    if ($checked || kp_mailbox_is_sqlite($db)) {
        return;
    }
    $checked = true;
    try {
        if (!function_exists('kp_rate_dir')) {
            return;
        }
        $dir = kp_rate_dir();
        if ($dir === '') {
            return;
        }
        $marker = $dir . '/wheel-prune-gold-20261215.done';
        if (is_file($marker)) {
            return;
        }
        kp_wheel_admin_prune_non_gold_logs($db);
        @file_put_contents($marker, date('c'), LOCK_EX);
        @chmod($marker, 0600);
    } catch (Throwable $e) {
        if (function_exists('kp_log')) {
            kp_log('lucky wheel legacy log prune skipped', $e);
        }
    }
}

function kp_wheel_hall_of_fame(PDO $db, int $limit = 18, ?string $pool = null): array
{
    kp_wheel_ensure_tables($db);
    kp_wheel_prune_legacy_logs_once($db);
    $limit = max(1, min(50, $limit));
    $hasPoolCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_spins', 'wheel_pool');
    if ($pool !== null && $hasPoolCol) {
        $norm = kp_wheel_normalize_pool($pool);
        $st = $db->prepare(kp_wheel_sql("SELECT char_name, prize_title, rarity, icon_url, wheel_pool, created_at
                FROM kp_lucky_wheel_spins
                WHERE is_win = 1 AND rarity IN ('gold', 'red') AND wheel_pool = ?
                ORDER BY id DESC LIMIT {$limit}"));
        $st->execute([$norm]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $poolSel = $hasPoolCol ? ', wheel_pool' : ", 'point' AS wheel_pool";
    $sql = kp_wheel_sql("SELECT char_name, prize_title, rarity, icon_url{$poolSel}, created_at
            FROM kp_lucky_wheel_spins
            WHERE is_win = 1 AND rarity IN ('gold', 'red')
            ORDER BY id DESC LIMIT {$limit}");
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_user_history(PDO $db, int $userId, int $limit = 25, ?string $pool = null): array
{
    if ($userId < 1) return [];
    kp_wheel_ensure_tables($db);
    kp_wheel_prune_legacy_logs_once($db);
    $limit = max(1, min(80, $limit));
    $hasPoolCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_spins', 'wheel_pool');
    if ($pool !== null && $hasPoolCol) {
        $norm = kp_wheel_normalize_pool($pool);
        $st = $db->prepare(kp_wheel_sql("SELECT id, batch_size, wheel_pool, currency_type, char_name, points_spent, is_win, prize_title, rarity, icon_url, mail_id, created_at
                            FROM kp_lucky_wheel_spins
                            WHERE user_id = ? AND wheel_pool = ?
                            ORDER BY id DESC LIMIT {$limit}"));
        $st->execute([$userId, $norm]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $poolCols = $hasPoolCol ? 'wheel_pool, currency_type, ' : "'point' AS wheel_pool, 'point' AS currency_type, ";
    $st = $db->prepare(kp_wheel_sql("SELECT id, batch_size, {$poolCols}char_name, points_spent, is_win, prize_title, rarity, icon_url, mail_id, created_at
                        FROM kp_lucky_wheel_spins
                        WHERE user_id = ?
                        ORDER BY id DESC LIMIT {$limit}"));
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_admin_save_config(PDO $db, array $input, ?string $poolOverride = null): void
{
    kp_wheel_ensure_tables($db);
    $pool = kp_wheel_normalize_pool($poolOverride !== null ? $poolOverride : (string) ($input['pool'] ?? 'point'));
    $cfgId = kp_wheel_config_id($pool);
    $existing = kp_wheel_get_config($db, false, $pool);

    $isActive = !empty($input['is_active']) ? 1 : 0;
    $costX1 = filter_var($input['cost_x1'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    $costX10 = filter_var($input['cost_x10'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
    $expireDays = filter_var($input['mail_expire_days'] ?? 30, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($costX1 === false || $costX10 === false || $expireDays === false) {
        throw new InvalidArgumentException('Giá lượt quay hoặc hạn nhận thư không hợp lệ.');
    }

    $parsePct = static function ($val, string $label): int {
        $raw = str_replace(',', '.', trim((string) $val));
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $raw)) {
            throw new InvalidArgumentException('Tỉ lệ ' . $label . ' phải là số từ 0 đến 100 (tối đa 2 chữ số thập phân).');
        }
        $bp = (int) round(((float) $raw) * 100);
        if ($bp < 0 || $bp > 10000) {
            throw new InvalidArgumentException('Tỉ lệ ' . $label . ' vượt quá 100%.');
        }
        return $bp;
    };

    $missBp = $parsePct($input['miss_pct'] ?? (string) ((int) $existing['miss_bp'] / 100), 'Chúc may mắn lần sau');
    $grayBp = $parsePct($input['gray_pct'] ?? (string) ((int) $existing['gray_bp'] / 100), 'Bậc Xám');
    $greenBp = $parsePct($input['green_pct'] ?? (string) ((int) $existing['green_bp'] / 100), 'Bậc Xanh lục');
    $purpleBp = $parsePct($input['purple_pct'] ?? (string) ((int) $existing['purple_bp'] / 100), 'Bậc Tím');
    $goldBp = $parsePct($input['gold_pct'] ?? (string) ((int) $existing['gold_bp'] / 100), 'Bậc Vàng');
    $redBp = $parsePct($input['red_pct'] ?? (string) ((int) $existing['red_bp'] / 100), 'Bậc Đỏ');

    $sumBp = $missBp + $grayBp + $greenBp + $purpleBp + $goldBp + $redBp;
    if ($sumBp !== 10000) {
        throw new InvalidArgumentException('Tổng tỉ lệ 6 nhóm phải bằng đúng 100% (hiện tại là ' . number_format($sumBp / 100, 2, '.', '') . '%).');
    }

    // Optional Admin-editable Pity settings (preserve existing when omitted for backward compatibility)
    $pityMode = isset($input['pity_mode']) ? trim((string) $input['pity_mode']) : (string) $existing['pity_mode'];
    if (!in_array($pityMode, ['gold_or_red', 'red_only', 'off'], true)) {
        throw new InvalidArgumentException('Chế độ bảo hiểm không hợp lệ (chọn gold_or_red, red_only hoặc off).');
    }

    $pityTargetRaw = $input['pity_target'] ?? $existing['pity_target'];
    $pityTarget = filter_var($pityTargetRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5000]]);
    if ($pityTarget === false) {
        throw new InvalidArgumentException('Mốc bảo hiểm cứng phải từ 0 đến 5.000 lượt.');
    }
    if ($pityMode !== 'off' && $pityTarget < 1) {
        throw new InvalidArgumentException('Khi bật bảo hiểm, mốc bảo hiểm cứng phải >= 1 lượt.');
    }

    $softStartRaw = $input['soft_pity_start'] ?? $existing['soft_pity_start'];
    $softStart = filter_var($softStartRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5000]]);
    if ($softStart === false) {
        throw new InvalidArgumentException('Mốc bắt đầu Soft Pity phải là số nguyên >= 0 (0 = tắt).');
    }
    if ($softStart > 0 && $pityTarget > 0 && $softStart >= $pityTarget) {
        throw new InvalidArgumentException('Mốc bắt đầu Soft Pity phải nhỏ hơn mốc bảo hiểm cứng (' . $pityTarget . ' lượt).');
    }

    if (array_key_exists('soft_pity_step_pct', $input)) {
        $softStepBp = $parsePct($input['soft_pity_step_pct'], 'bước tăng Soft Pity');
    } elseif (array_key_exists('soft_pity_step_bp', $input)) {
        $rawStep = filter_var($input['soft_pity_step_bp'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000]]);
        if ($rawStep === false) throw new InvalidArgumentException('Bước tăng Soft Pity không hợp lệ.');
        $softStepBp = (int) $rawStep;
    } else {
        $softStepBp = (int) $existing['soft_pity_step_bp'];
    }

    $hasPityCols = kp_wheel_column_exists($db, 'kp_lucky_wheel_config', 'pity_target');
    if ($hasPityCols) {
        $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_config
                            SET is_active = ?, cost_x1 = ?, cost_x10 = ?,
                                miss_bp = ?, gray_bp = ?, green_bp = ?, purple_bp = ?, gold_bp = ?, red_bp = ?,
                                mail_expire_days = ?, pity_target = ?, pity_mode = ?, soft_pity_start = ?, soft_pity_step_bp = ?
                            WHERE id = ?'));
        $st->execute([
            $isActive, $costX1, $costX10,
            $missBp, $grayBp, $greenBp, $purpleBp, $goldBp, $redBp,
            $expireDays, $pityTarget, $pityMode, $softStart, $softStepBp, $cfgId,
        ]);
    } else {
        $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_config
                            SET is_active = ?, cost_x1 = ?, cost_x10 = ?,
                                miss_bp = ?, gray_bp = ?, green_bp = ?, purple_bp = ?, gold_bp = ?, red_bp = ?,
                                mail_expire_days = ?
                            WHERE id = ?'));
        $st->execute([$isActive, $costX1, $costX10, $missBp, $grayBp, $greenBp, $purpleBp, $goldBp, $redBp, $expireDays, $cfgId]);
    }
}

function kp_wheel_admin_save_ticket_shop(PDO $db, array $input): void
{
    kp_wheel_ensure_tables($db);
    $isActive = !empty($input['ticket_shop_active']) ? 1 : 0;
    $allowCustom = !empty($input['allow_custom_qty']) ? 1 : 0;

    $price1 = filter_var($input['price_1_vnd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 100000000]]);
    $pack10Qty = filter_var($input['pack10_qty'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 500]]);
    $price10 = filter_var($input['price_10_vnd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 500000000]]);
    $pack50Qty = filter_var($input['pack50_qty'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 2000]]);
    $price50 = filter_var($input['price_50_vnd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 1000000000]]);
    $maxCustom = filter_var($input['max_custom_qty'] ?? 500, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);

    if ($price1 === false || $pack10Qty === false || $price10 === false || $pack50Qty === false || $price50 === false || $maxCustom === false) {
        throw new InvalidArgumentException('Giá VNĐ hoặc số lượng gói Vé Quay không hợp lệ (giá tối thiểu 1.000đ).');
    }

    $st = $db->prepare(kp_wheel_sql(
        'UPDATE kp_lucky_wheel_ticket_shop
         SET is_active = ?, price_1_vnd = ?, pack10_qty = ?, price_10_vnd = ?, pack50_qty = ?, price_50_vnd = ?, allow_custom_qty = ?, max_custom_qty = ?
         WHERE id = 1'
    ));
    $st->execute([$isActive, $price1, $pack10Qty, $price10, $pack50Qty, $price50, $allowCustom, $maxCustom]);
}

function kp_wheel_admin_save_prize(PDO $db, array $input, ?int $id = null): int
{
    kp_wheel_ensure_tables($db);
    $pool = kp_wheel_normalize_pool((string) ($input['wheel_pool'] ?? 'point'));
    $hasPoolCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_prizes', 'wheel_pool');
    $hasAttrCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_prizes', 'item_attr');

    if ($pool === 'ticket' && !$hasPoolCol) {
        throw new RuntimeException('Bảng kp_lucky_wheel_prizes chưa có cột wheel_pool. Hãy chạy database/lucky_wheel_tickets_upgrade.sql.');
    }

    $rarities = kp_wheel_rarities();
    $rarity = (string) ($input['rarity'] ?? 'gray');
    if (!isset($rarities[$rarity])) {
        throw new InvalidArgumentException('Bậc màu độ hiếm không hợp lệ.');
    }

    $kind = (string) ($input['reward_kind'] ?? '');
    if (!in_array($kind, ['xu', 'luong', 'luong_lock', 'potion', 'gem', 'item'], true)) {
        throw new InvalidArgumentException('Loại phần thưởng không hợp lệ.');
    }

    $amount = filter_var($input['amount'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000000000]]);
    if ($amount === false) {
        throw new InvalidArgumentException('Số lượng phần thưởng phải là số nguyên dương.');
    }
    if ($kind === 'item' && $amount > 10) {
        throw new InvalidArgumentException('Mỗi ô Trang bị chỉ đính kèm tối đa 10 món/lần trúng.');
    }

    $catalog = kp_game_reward_catalog($db);
    $refId = -1;
    $autoTitle = '';
    $iconUrl = '';

    if (in_array($kind, ['potion', 'gem', 'item'], true)) {
        $refId = filter_var($input['ref_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999]]);
        if ($refId === false) {
            throw new InvalidArgumentException('Vui lòng chọn ID Vật phẩm / Ngọc / Trang bị hợp lệ.');
        }
        if ($kind === 'potion') {
            $p = $catalog['potions'][$refId] ?? null;
            if (!$p && !empty($catalog['potions'])) {
                throw new InvalidArgumentException('Potion ID #' . $refId . ' không tồn tại trong data_potion.');
            }
            $autoTitle = $amount . '× ' . ($p['name'] ?? ('Potion #' . $refId));
            $iconUrl = (string) ($p['icon'] ?? '');
        } elseif ($kind === 'gem') {
            $g = $catalog['gems'][$refId] ?? null;
            if (!$g && !empty($catalog['gems'])) {
                throw new InvalidArgumentException('Ngọc ID #' . $refId . ' không tồn tại trong GemTemplate.');
            }
            $autoTitle = $amount . '× ' . ($g['name'] ?? ('Ngọc #' . $refId));
            $iconUrl = (string) ($g['icon'] ?? '');
        } elseif ($kind === 'item') {
            $it = $catalog['items'][$refId] ?? null;
            if (!$it && !empty($catalog['items'])) {
                throw new InvalidArgumentException('Trang bị ID #' . $refId . ' không tồn tại trong data_item.');
            }
            $autoTitle = ($amount > 1 ? ($amount . '× ') : '') . ($it['name'] ?? ('Trang bị #' . $refId));
            $iconUrl = (string) ($it['icon'] ?? '');
        }
    } else {
        $unit = $kind === 'xu' ? 'Xu' : ($kind === 'luong' ? 'Lượng' : 'Lượng khóa');
        $autoTitle = number_format($amount, 0, ',', '.') . ' ' . $unit;
    }

    $title = kp_mailbox_clean_text((string) ($input['title'] ?? ''), 100);
    if ($title === '') $title = $autoTitle;

    $itemClass = filter_var($input['item_class'] ?? -1, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1, 'max_range' => 4]]);
    if ($itemClass === false) $itemClass = -1;
    $isLocked = !empty($input['is_locked']) ? 1 : 0;
    $expireDays = filter_var($input['expire_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($expireDays === false) $expireDays = 0;

    $rawAttr = $kind === 'item' ? trim((string) ($input['item_attr'] ?? '')) : '';
    $itemAttr = $rawAttr !== '' ? kp_wheel_validate_item_attr($rawAttr, $catalog) : '';
    if ($itemAttr !== '') {
        if (!$hasAttrCol) {
            throw new RuntimeException('Bảng kp_lucky_wheel_prizes chưa có cột item_attr. Hãy chạy database/lucky_wheel_tickets_upgrade.sql.');
        }
        kp_wheel_assert_mail_attr_support($db);
    }

    $stockRaw = trim((string) ($input['stock'] ?? ''));
    $stock = null;
    if ($stockRaw !== '') {
        $stock = filter_var($stockRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000000]]);
        if ($stock === false) throw new InvalidArgumentException('Giới hạn số lượng phải để trống (vô hạn) hoặc nhập số >= 0.');
    }

    $sortOrder = filter_var($input['sort_order'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => -9999, 'max_range' => 9999]]);
    if ($sortOrder === false) $sortOrder = 0;
    $isActive = !empty($input['is_active']) ? 1 : 0;

    if ($id !== null && $id > 0) {
        if ($hasPoolCol && $hasAttrCol) {
            $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes
                                SET wheel_pool = ?, title = ?, rarity = ?, reward_kind = ?, amount = ?, ref_id = ?,
                                    item_class = ?, is_locked = ?, expire_days = ?, item_attr = ?, icon_url = ?,
                                    stock = ?, sort_order = ?, is_active = ?
                                WHERE id = ?'));
            $st->execute([$pool, $title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $itemAttr, $iconUrl, $stock, $sortOrder, $isActive, $id]);
        } else {
            $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes
                                SET title = ?, rarity = ?, reward_kind = ?, amount = ?, ref_id = ?,
                                    item_class = ?, is_locked = ?, expire_days = ?, icon_url = ?,
                                    stock = ?, sort_order = ?, is_active = ?
                                WHERE id = ?'));
            $st->execute([$title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $iconUrl, $stock, $sortOrder, $isActive, $id]);
        }
        return $id;
    }

    if ($hasPoolCol && $hasAttrCol) {
        $st = $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_prizes
                            (wheel_pool, title, rarity, reward_kind, amount, ref_id, item_class, is_locked, expire_days, item_attr, icon_url, stock, sort_order, is_active)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
        $st->execute([$pool, $title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $itemAttr, $iconUrl, $stock, $sortOrder, $isActive]);
    } else {
        $st = $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_prizes
                            (title, rarity, reward_kind, amount, ref_id, item_class, is_locked, expire_days, icon_url, stock, sort_order, is_active)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
        $st->execute([$title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $iconUrl, $stock, $sortOrder, $isActive]);
    }
    return (int) $db->lastInsertId();
}
