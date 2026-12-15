<?php
/**
 * KPAH Lucky Wheel ("Vòng Quay May Mắn") engine.
 *
 * Design & security invariants:
 * - Spins consume website Loyalty Points (kp_points_wallet via kp_points_sql) inside ONE atomic
 *   InnoDB transaction covering Point deduction, Point ledger, prize stock decrement, spin history,
 *   and instant reward insertion into kpah_mail (mail_type = 3 - Vòng quay).
 * - Server-side CSPRNG (random_int(1, 1000000)) decides every outcome; client JS only animates.
 * - Rarity buckets (gray / green / purple / gold / red) each own an Admin-configured fixed percentage
 *   pool (default 10% / 5% / 3% / 1.5% / 0.5% = 20%, plus 80% "Chúc bạn may mắn lần sau").
 * - Prizes within the same color bucket share that color's pool equally. Any color bucket with 0
 *   active in-stock prizes rolls its pool safely into "Chúc bạn may mắn lần sau" (never inflating rare tiers).
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }
require_once __DIR__ . '/mailbox.php';
require_once __DIR__ . '/points_storage.php';
require_once __DIR__ . '/points_recipient.php';
require_once __DIR__ . '/points_audit.php';
require_once __DIR__ . '/user_center.php';

const KP_WHEEL_PITY_THRESHOLD = 150;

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
    $tables = '(?:config|prizes|spins|pity)';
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
    if (!preg_match('/\Akp_lucky_wheel_(?:config|prizes|spins|pity)\z/D', $table)) {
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

function kp_wheel_ensure_tables(PDO $db): void
{
    static $ready = false;
    if ($ready) return;

    $hasCfg = kp_wheel_table_exists($db, 'kp_lucky_wheel_config');
    $hasPrizes = kp_wheel_table_exists($db, 'kp_lucky_wheel_prizes');
    $hasSpins = kp_wheel_table_exists($db, 'kp_lucky_wheel_spins');
    $hasPity = kp_wheel_table_exists($db, 'kp_lucky_wheel_pity');
    if ($hasCfg && $hasPrizes && $hasSpins && $hasPity) {
        $ready = true;
        return;
    }

    if (kp_mailbox_is_sqlite($db)) {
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
          updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"));
        $db->exec(kp_wheel_sql("INSERT OR IGNORE INTO kp_lucky_wheel_config
          (id, is_active, cost_x1, cost_x10, miss_bp, gray_bp, green_bp, purple_bp, gold_bp, red_bp, mail_expire_days)
          VALUES (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30)"));
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_prizes (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          title TEXT NOT NULL,
          rarity TEXT NOT NULL DEFAULT 'gray',
          reward_kind TEXT NOT NULL,
          amount INTEGER NOT NULL DEFAULT 1,
          ref_id INTEGER NOT NULL DEFAULT -1,
          item_class INTEGER NOT NULL DEFAULT -1,
          is_locked INTEGER NOT NULL DEFAULT 0,
          expire_days INTEGER NOT NULL DEFAULT 0,
          icon_url TEXT NOT NULL DEFAULT '',
          stock INTEGER NULL DEFAULT NULL,
          won_count INTEGER NOT NULL DEFAULT 0,
          sort_order INTEGER NOT NULL DEFAULT 0,
          is_active INTEGER NOT NULL DEFAULT 1,
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"));
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_spins (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          request_token TEXT NOT NULL,
          batch_index INTEGER NOT NULL DEFAULT 0,
          batch_size INTEGER NOT NULL DEFAULT 1,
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
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_pity (
          user_id INTEGER NOT NULL PRIMARY KEY,
          pity_count INTEGER NOT NULL DEFAULT 0,
          total_pity_triggers INTEGER NOT NULL DEFAULT 0,
          updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"));
        $ready = true;
        return;
    }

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
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    $db->exec(kp_wheel_sql("INSERT IGNORE INTO kp_lucky_wheel_config
      (`id`, `is_active`, `cost_x1`, `cost_x10`, `miss_bp`, `gray_bp`, `green_bp`, `purple_bp`, `gold_bp`, `red_bp`, `mail_expire_days`)
      VALUES (1, 1, 10, 90, 8000, 1000, 500, 300, 150, 50, 30)"));

    if (!$hasPrizes) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_prizes (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `title` VARCHAR(120) NOT NULL,
          `rarity` VARCHAR(16) NOT NULL DEFAULT 'gray',
          `reward_kind` VARCHAR(20) NOT NULL,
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasSpins) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_spins (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    if (!$hasPity) {
        $db->exec(kp_wheel_sql("CREATE TABLE IF NOT EXISTS kp_lucky_wheel_pity (
          `user_id` INT NOT NULL PRIMARY KEY,
          `pity_count` INT UNSIGNED NOT NULL DEFAULT 0,
          `total_pity_triggers` INT UNSIGNED NOT NULL DEFAULT 0,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    }

    // One-time seamless migration if prizes/config were created in default DB before kpah_points routing.
    if (!$hasPrizes && kp_points_schema_name() !== '') {
        try {
            $oldCheck = $db->query("SHOW TABLES LIKE 'kp_lucky_wheel_prizes'");
            if ($oldCheck && $oldCheck->fetchColumn() !== false) {
                $cntNew = (int) $db->query(kp_wheel_sql('SELECT COUNT(*) FROM kp_lucky_wheel_prizes'))->fetchColumn();
                if ($cntNew === 0) {
                    $db->exec(kp_wheel_sql('INSERT IGNORE INTO kp_lucky_wheel_prizes SELECT * FROM `kp_lucky_wheel_prizes`'));
                }
                $oldCfgCheck = $db->query("SHOW TABLES LIKE 'kp_lucky_wheel_config'");
                if ($oldCfgCheck && $oldCfgCheck->fetchColumn() !== false) {
                    $db->exec(kp_wheel_sql('REPLACE INTO kp_lucky_wheel_config SELECT * FROM `kp_lucky_wheel_config` WHERE id = 1'));
                }
            }
        } catch (Throwable $e) {
            // Non-fatal if default DB had no legacy wheel tables.
        }
    }

    $ready = true;
}

function kp_wheel_for_update_clause(PDO $db, bool $forUpdate): string
{
    if (!$forUpdate || kp_mailbox_is_sqlite($db)) {
        return '';
    }
    return ' FOR UPDATE';
}

function kp_wheel_get_config(PDO $db, bool $forUpdate = false): array
{
    kp_wheel_ensure_tables($db);
    $sql = kp_wheel_sql('SELECT * FROM kp_lucky_wheel_config WHERE id = 1' . kp_wheel_for_update_clause($db, $forUpdate));
    $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'id' => 1, 'is_active' => 1, 'cost_x1' => 10, 'cost_x10' => 90,
            'miss_bp' => 8000, 'gray_bp' => 1000, 'green_bp' => 500,
            'purple_bp' => 300, 'gold_bp' => 150, 'red_bp' => 50, 'mail_expire_days' => 30,
        ];
    }
    return $row;
}

function kp_wheel_list_prizes(PDO $db, bool $activeOnly = true, bool $forUpdate = false): array
{
    kp_wheel_ensure_tables($db);
    $sql = kp_wheel_sql('SELECT * FROM kp_lucky_wheel_prizes'
         . ($activeOnly ? ' WHERE is_active = 1' : '')
         . ' ORDER BY sort_order ASC, id ASC'
         . kp_wheel_for_update_clause($db, $forUpdate));
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $catalog = kp_game_reward_catalog($db);
    foreach ($rows as &$r) {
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

function kp_wheel_prize_to_mail_reward(array $prize): array
{
    $kind = (string) $prize['reward_kind'];
    $amt = max(1, (int) ($prize['amount'] ?? 1));
    $ref = (int) ($prize['ref_id'] ?? -1);
    $locked = !empty($prize['is_locked']);
    $days = max(0, (int) ($prize['expire_days'] ?? 0));
    $cls = (int) ($prize['item_class'] ?? -1);

    $r = [
        'xu' => 0, 'luong' => 0, 'luong_lock' => 0,
        'potion_id' => -1, 'potion_qty' => 0,
        'gem_id' => -1, 'gem_qty' => 0, 'gem_lock' => false,
        'item_id' => -1, 'item_class' => -1, 'item_lock' => false, 'item_days' => 0,
        'extra_attachments' => '',
    ];
    if ($kind === 'xu') $r['xu'] = $amt;
    elseif ($kind === 'luong') $r['luong'] = $amt;
    elseif ($kind === 'luong_lock') $r['luong_lock'] = $amt;
    elseif ($kind === 'potion') { $r['potion_id'] = $ref; $r['potion_qty'] = $amt; }
    elseif ($kind === 'gem') { $r['gem_id'] = $ref; $r['gem_qty'] = $amt; $r['gem_lock'] = $locked; }
    elseif ($kind === 'item') {
        $r['item_id'] = $ref;
        $r['item_class'] = $cls;
        $r['item_lock'] = $locked;
        $r['item_days'] = $days;
        if ($amt > 1) {
            $extras = [];
            for ($i = 1; $i < min(10, $amt); $i++) {
                $extras[] = ['kind' => 'I', 'id' => $ref, 'qty' => 1, 'class' => $cls, 'locked' => $locked, 'days' => $days];
            }
            $r['extra_attachments'] = kp_mailbox_encode_extra($extras);
        }
    }
    return $r;
}

function kp_wheel_user_pity(PDO $db, int $userId): array
{
    if ($userId < 1) {
        return ['pity_count' => 0, 'pity_target' => KP_WHEEL_PITY_THRESHOLD, 'total_triggers' => 0];
    }
    kp_wheel_ensure_tables($db);
    $st = $db->prepare(kp_wheel_sql('SELECT pity_count, total_pity_triggers FROM kp_lucky_wheel_pity WHERE user_id = ? LIMIT 1'));
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return [
        'pity_count' => (int) ($row['pity_count'] ?? 0),
        'pity_target' => KP_WHEEL_PITY_THRESHOLD,
        'total_triggers' => (int) ($row['total_pity_triggers'] ?? 0),
    ];
}

/**
 * Picks a guaranteed Gold or Red active in-stock prize on the 150th pity roll,
 * respecting the Admin's relative Gold vs Red probabilities (normalized to 100%).
 * Returns null only if zero Gold & zero Red prizes are active & in stock.
 */
function kp_wheel_pick_pity_gold_or_red(array $odds): ?int
{
    $candidates = [];
    $totalWeight = 0;
    foreach ($odds['prizes'] as $idx => $op) {
        $isActive = (int) ($op['is_active'] ?? 1) === 1;
        $inStock = ($op['stock'] === null || (int) $op['stock'] > 0);
        $rKey = (string) ($op['rarity'] ?? '');
        if (!$isActive || !$inStock || ($rKey !== 'gold' && $rKey !== 'red')) {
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

/**
 * Executes a x1 or x10 Lucky Wheel spin atomically.
 * Checks ban=0, character ownership, idempotency request_token, Point balance, prize stock,
 * and 150-spin guaranteed Gold/Red pity counter.
 */
function kp_wheel_execute_spin(PDO $db, int $userId, int $charId, int $spinCount, string $requestToken): array
{
    if ($userId < 1 || !in_array($spinCount, [1, 10], true) || !preg_match('/\A[a-f0-9]{32}\z/D', $requestToken)) {
        throw new InvalidArgumentException('Yêu cầu quay không hợp lệ.');
    }

    // Ensure both wheel (kpah_points) and mailbox (kpah) tables BEFORE opening transaction
    // so MySQL never sees an implicit-commit DDL inside beginTransaction(), and 0 Points
    // are touched if kpah_mail is unavailable.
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

    $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
    $forUpd = kp_wheel_for_update_clause($db, true);

    $db->beginTransaction();
    try {
        // 1. Idempotency replay check
        $stPrev = $db->prepare(kp_wheel_sql('SELECT * FROM kp_lucky_wheel_spins WHERE request_token = ? ORDER BY batch_index ASC'));
        $stPrev->execute([$requestToken]);
        $existing = $stPrev->fetchAll(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) $existing[0]['user_id'] !== $userId) {
                throw new RuntimeException('Mã phiên quay không hợp lệ.');
            }
            $stBal = $db->prepare(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = ?'));
            $stBal->execute([$userId]);
            $bal = (int) ($stBal->fetchColumn() ?: 0);
            $stPityNow = $db->prepare(kp_wheel_sql('SELECT pity_count FROM kp_lucky_wheel_pity WHERE user_id = ?'));
            $stPityNow->execute([$userId]);
            $pityNow = (int) ($stPityNow->fetchColumn() ?: 0);
            $db->commit();
            return kp_wheel_format_spin_response($existing, $bal, true, $pityNow);
        }

        // 2. Lock config & active prizes
        $config = kp_wheel_get_config($db, true);
        if ((int) ($config['is_active'] ?? 0) !== 1) {
            throw new RuntimeException('Vòng quay may mắn hiện đang tạm đóng để bảo trì hoặc cập nhật giải thưởng.');
        }

        $prizes = kp_wheel_list_prizes($db, true, true);
        $hasAnyInStock = false;
        foreach ($prizes as $p) {
            if ($p['stock'] === null || (int) $p['stock'] > 0) {
                $hasAnyInStock = true;
                break;
            }
        }
        if (!$hasAnyInStock) {
            throw new RuntimeException('Vòng quay hiện chưa có phần thưởng nào mở hoặc đã phát hết số lượng.');
        }

        $cost = $spinCount === 10 ? (int) $config['cost_x10'] : (int) $config['cost_x1'];
        if ($cost < 1) {
            throw new RuntimeException('Cấu hình giá Point lượt quay chưa hợp lệ.');
        }

        // 3. Lock & deduct Point wallet
        $db->prepare(kp_points_sql($insertIgnore . ' kp_points_wallet (user_id) VALUES (?)'))->execute([$userId]);
        $stWal = $db->prepare(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = ?' . $forUpd));
        $stWal->execute([$userId]);
        $balanceBefore = $stWal->fetchColumn();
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
            'wheel:' . $requestToken,
            'Quay Vòng quay may mắn x' . $spinCount . ' cho NV ' . $char['charname'],
        ]);
        kp_points_audit_append($db, $userId, null, null, 'lucky_wheel', 'wheel:' . $requestToken, -$cost, $balanceBefore, $balanceAfter);

        // 4. Lock player's real-spin pity counter (never touched by Demo spins or log pruning)
        $db->prepare(kp_wheel_sql($insertIgnore . ' kp_lucky_wheel_pity (user_id, pity_count, total_pity_triggers) VALUES (?, 0, 0)'))->execute([$userId]);
        $stPityLock = $db->prepare(kp_wheel_sql('SELECT pity_count, total_pity_triggers FROM kp_lucky_wheel_pity WHERE user_id = ?' . $forUpd));
        $stPityLock->execute([$userId]);
        $pityRow = $stPityLock->fetch(PDO::FETCH_ASSOC) ?: ['pity_count' => 0, 'total_pity_triggers' => 0];
        $pityCount = max(0, (int) ($pityRow['pity_count'] ?? 0));
        $pityTriggers = max(0, (int) ($pityRow['total_pity_triggers'] ?? 0));

        // 5. Roll each spin with CSPRNG, 150-spin Gold/Red pity guarantee, live stock updates, and instant kpah_mail delivery
        $expireDays = max(0, (int) ($config['mail_expire_days'] ?? 30));
        $stStock = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes SET stock = CASE WHEN stock IS NULL THEN NULL ELSE stock - 1 END, won_count = won_count + 1 WHERE id = ? AND (stock IS NULL OR stock > 0)'));
        $stLog = $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_spins (request_token, batch_index, batch_size, user_id, char_id, char_name, points_spent, is_win, prize_id, prize_title, rarity, icon_url, mail_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));

        $results = [];
        for ($i = 0; $i < $spinCount; $i++) {
            $odds = kp_wheel_compute_odds($config, $prizes);
            $pityCount++;
            $pickedIdx = null;
            $isPityHit = false;

            if ($pityCount >= KP_WHEEL_PITY_THRESHOLD) {
                $pityIdx = kp_wheel_pick_pity_gold_or_red($odds);
                if ($pityIdx !== null) {
                    $pickedIdx = $pityIdx;
                    $isPityHit = true;
                } else {
                    // Hold pity at 149 if Admin temporarily has 0 Gold/Red prizes in stock so progress is never lost
                    $pityCount = KP_WHEEL_PITY_THRESHOLD - 1;
                }
            }

            if (!$isPityHit) {
                $roll = random_int(1, 1000000);
                if ($roll > $odds['miss_units']) {
                    $cursor = $odds['miss_units'];
                    foreach ($odds['prizes'] as $idx => $op) {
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
                $stLog->execute([
                    $requestToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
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
                    // Fallback to miss if stock depleted concurrently; preserve 149 pity if this was a pity roll
                    if ($isPityHit) {
                        $pityCount = KP_WHEEL_PITY_THRESHOLD - 1;
                    }
                    $stLog->execute([
                        $requestToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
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

                // Reset pity counter whenever player hits Gold or Red (naturally or via 150th guaranteed pity)
                $wonRarity = (string) $won['rarity'];
                if ($wonRarity === 'gold' || $wonRarity === 'red') {
                    $pityCount = 0;
                    if ($isPityHit) {
                        $pityTriggers++;
                    }
                }

                $rarityInfo = kp_wheel_rarities()[$wonRarity] ?? kp_wheel_rarities()['gray'];
                $mailTitle = 'Thưởng Vòng Quay: ' . kp_mailbox_clean_text((string) $won['title'], 38);
                $mailBody = 'Chúc mừng nhân vật ' . $char['charname'] . ' đã quay trúng [' . $rarityInfo['short'] . '] '
                          . $won['title'] . ($isPityHit ? ' (Bảo hiểm mốc ' . KP_WHEEL_PITY_THRESHOLD . ' lượt)' : '')
                          . ' trên Vòng Quay May Mắn Web! Hãy nhận quà vào hành trang.';
                $mailId = kp_mailbox_insert_for_char(
                    $db,
                    KP_MAIL_TYPE_LUCKY_WHEEL,
                    'Vòng quay',
                    (int) $char['id'],
                    (string) $char['charname'],
                    $mailTitle,
                    $mailBody,
                    kp_wheel_prize_to_mail_reward($won),
                    $expireDays
                );

                $stLog->execute([
                    $requestToken, $i, $spinCount, $userId, (int) $char['id'], (string) $char['charname'],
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

        $stPitySave = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_pity SET pity_count = ?, total_pity_triggers = ? WHERE user_id = ?'));
        $stPitySave->execute([$pityCount, $pityTriggers, $userId]);

        $db->commit();
        return kp_wheel_format_spin_response($results, $balanceAfter, false, $pityCount);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function kp_wheel_format_spin_response(array $rows, int $balance, bool $replayed, int $pityCount = 0): array
{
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
        'balance' => $balance,
        'pity_count' => $pityCount,
        'pity_target' => KP_WHEEL_PITY_THRESHOLD,
        'win_count' => $winCount,
        'next_token' => bin2hex(random_bytes(16)),
        'results' => $items,
    ];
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

/**
 * One-time automatic cleanup of legacy non-Gold spin logs on live deployment.
 */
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

function kp_wheel_hall_of_fame(PDO $db, int $limit = 18): array
{
    kp_wheel_ensure_tables($db);
    kp_wheel_prune_legacy_logs_once($db);
    $limit = max(1, min(50, $limit));
    $sql = kp_wheel_sql("SELECT char_name, prize_title, rarity, icon_url, created_at
            FROM kp_lucky_wheel_spins
            WHERE is_win = 1 AND rarity IN ('gold', 'red')
            ORDER BY id DESC LIMIT {$limit}");
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_user_history(PDO $db, int $userId, int $limit = 25): array
{
    if ($userId < 1) return [];
    kp_wheel_ensure_tables($db);
    kp_wheel_prune_legacy_logs_once($db);
    $limit = max(1, min(80, $limit));
    $st = $db->prepare(kp_wheel_sql("SELECT id, batch_size, char_name, points_spent, is_win, prize_title, rarity, icon_url, mail_id, created_at
                        FROM kp_lucky_wheel_spins
                        WHERE user_id = ?
                        ORDER BY id DESC LIMIT {$limit}"));
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function kp_wheel_admin_save_config(PDO $db, array $input): void
{
    kp_wheel_ensure_tables($db);
    $isActive = !empty($input['is_active']) ? 1 : 0;
    $costX1 = filter_var($input['cost_x1'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    $costX10 = filter_var($input['cost_x10'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
    $expireDays = filter_var($input['mail_expire_days'] ?? 30, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($costX1 === false || $costX10 === false || $expireDays === false) {
        throw new InvalidArgumentException('Giá Point hoặc hạn nhận thư không hợp lệ.');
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

    $missBp = $parsePct($input['miss_pct'] ?? '80', 'Chúc may mắn lần sau');
    $grayBp = $parsePct($input['gray_pct'] ?? '10', 'Bậc Xám');
    $greenBp = $parsePct($input['green_pct'] ?? '5', 'Bậc Xanh lục');
    $purpleBp = $parsePct($input['purple_pct'] ?? '3', 'Bậc Tím');
    $goldBp = $parsePct($input['gold_pct'] ?? '1.5', 'Bậc Vàng');
    $redBp = $parsePct($input['red_pct'] ?? '0.5', 'Bậc Đỏ');

    $sumBp = $missBp + $grayBp + $greenBp + $purpleBp + $goldBp + $redBp;
    if ($sumBp !== 10000) {
        throw new InvalidArgumentException('Tổng tỉ lệ 6 nhóm phải bằng đúng 100% (hiện tại là ' . number_format($sumBp / 100, 2, '.', '') . '%).');
    }

    $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_config
                        SET is_active = ?, cost_x1 = ?, cost_x10 = ?,
                            miss_bp = ?, gray_bp = ?, green_bp = ?, purple_bp = ?, gold_bp = ?, red_bp = ?,
                            mail_expire_days = ?
                        WHERE id = 1'));
    $st->execute([$isActive, $costX1, $costX10, $missBp, $grayBp, $greenBp, $purpleBp, $goldBp, $redBp, $expireDays]);
}

function kp_wheel_admin_save_prize(PDO $db, array $input, ?int $id = null): int
{
    kp_wheel_ensure_tables($db);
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

    $itemClass = filter_var($input['item_class'] ?? -1, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1, 'max_range' => 5]]);
    if ($itemClass === false) $itemClass = -1;
    $isLocked = !empty($input['is_locked']) ? 1 : 0;
    $expireDays = filter_var($input['expire_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($expireDays === false) $expireDays = 0;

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
        $st = $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes
                            SET title = ?, rarity = ?, reward_kind = ?, amount = ?, ref_id = ?,
                                item_class = ?, is_locked = ?, expire_days = ?, icon_url = ?,
                                stock = ?, sort_order = ?, is_active = ?
                            WHERE id = ?'));
        $st->execute([$title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $iconUrl, $stock, $sortOrder, $isActive, $id]);
        return $id;
    }

    $st = $db->prepare(kp_wheel_sql('INSERT INTO kp_lucky_wheel_prizes
                        (title, rarity, reward_kind, amount, ref_id, item_class, is_locked, expire_days, icon_url, stock, sort_order, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
    $st->execute([$title, $rarity, $kind, $amount, $refId, $itemClass, $isLocked, $expireDays, $iconUrl, $stock, $sortOrder, $isActive]);
    return (int) $db->lastInsertId();
}
