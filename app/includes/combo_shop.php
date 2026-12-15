<?php
/**
 * KPAH Combo Shop ("Shop Combo gia re") — purchase curated item/potion/gem/currency
 * bundles with website VND balance (team_user.vnd) and deliver directly to the
 * character's in-game Reward Mailbox (kpah_mail, InnoDB).
 *
 * Security & MyISAM safety invariants:
 * - Combo tables live in the separate InnoDB schema (kpah_points) via kp_combo_sql().
 * - Prices, % OFF discounts, stock, per-user limits and rewards are read strictly server-side.
 * - Uses the same per-user GET_LOCK key as wallet_vnd.php ('kp_vnd_' + sha256(userId)) so
 *   topups, exchanges and combo purchases never race on MyISAM team_user.vnd.
 * - Order intent + stock/limit reservation commit in InnoDB BEFORE touching MyISAM team_user.vnd.
 * - Mail delivery (kpah_mail) + order 'delivered' status commit together in one InnoDB transaction.
 * - Never retries ambiguous MyISAM debits; unexpected errors leave status='needs_review'.
 */
if (!defined('KP_ROOT')) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/mailbox.php';
require_once __DIR__ . '/points_storage.php';
require_once __DIR__ . '/giftcodes.php';
require_once __DIR__ . '/user_center.php';

/**
 * Qualify kp_combo_packages / kp_combo_orders into the configured InnoDB schema (kpah_points).
 */
function kp_combo_sql(string $sql, ?string $schemaOverride = null): string
{
    $schema = $schemaOverride === null ? kp_points_schema_name() : $schemaOverride;
    if ($schema === '') {
        return $sql;
    }
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $schema)) {
        throw new InvalidArgumentException('Tên database Shop Combo không hợp lệ.');
    }
    $tables = '(?:packages|orders)';
    if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+["\'](kp_combo_' . $tables . ')["\']\s*$/i', $sql, $m)) {
        return "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . $schema . "' AND TABLE_NAME='" . $m[1] . "' LIMIT 1";
    }
    $pattern = "/'(?:''|[^'])*'|\"(?:\"\"|[^\"])*\"|\\b(FROM|JOIN|UPDATE|INTO|TABLE)\\s+(IF\\s+NOT\\s+EXISTS\\s+)?`?(kp_combo_" . $tables . ")`?\\b/i";
    return preg_replace_callback($pattern, static function (array $m) use ($schema): string {
        if (!isset($m[3])) {
            return $m[0];
        }
        return $m[1] . ' ' . ($m[2] ?? '') . chr(96) . $schema . chr(96) . '.' . chr(96) . $m[3] . chr(96);
    }, $sql);
}

function kp_combo_table_exists(PDO $db, string $table): bool
{
    if (!preg_match('/\Akp_combo_(?:packages|orders)\z/D', $table)) {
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
        $st = $db->query(kp_combo_sql("SHOW TABLES LIKE '" . $table . "'"));
        return $st && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_combo_ensure_tables(PDO $db): void
{
    static $readyIds = [];
    $key = spl_object_id($db);
    if (!empty($readyIds[$key])) {
        return;
    }

    $hasPkg = kp_combo_table_exists($db, 'kp_combo_packages');
    $hasOrd = kp_combo_table_exists($db, 'kp_combo_orders');
    if ($hasPkg && $hasOrd) {
        $readyIds[$key] = true;
        return;
    }

    if (kp_mailbox_is_sqlite($db)) {
        $db->exec(kp_combo_sql("CREATE TABLE IF NOT EXISTS kp_combo_packages (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          title TEXT NOT NULL,
          badge_text TEXT NOT NULL DEFAULT '',
          description TEXT NOT NULL DEFAULT '',
          original_price_vnd INTEGER NOT NULL,
          discount_percent INTEGER NOT NULL DEFAULT 0,
          price_vnd INTEGER NOT NULL,
          xu INTEGER NOT NULL DEFAULT 0,
          luong INTEGER NOT NULL DEFAULT 0,
          luong_lock INTEGER NOT NULL DEFAULT 0,
          rewards_json TEXT NOT NULL,
          stock INTEGER NULL DEFAULT NULL,
          sold_count INTEGER NOT NULL DEFAULT 0,
          per_user_limit INTEGER NOT NULL DEFAULT 0,
          sort_order INTEGER NOT NULL DEFAULT 0,
          is_active INTEGER NOT NULL DEFAULT 1,
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"));
        $db->exec(kp_combo_sql("CREATE TABLE IF NOT EXISTS kp_combo_orders (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          order_token TEXT NOT NULL UNIQUE,
          user_id INTEGER NOT NULL,
          username TEXT NOT NULL,
          char_id INTEGER NOT NULL,
          char_name TEXT NOT NULL,
          package_id INTEGER NOT NULL,
          package_title TEXT NOT NULL,
          original_price_vnd INTEGER NOT NULL,
          discount_percent INTEGER NOT NULL DEFAULT 0,
          price_vnd INTEGER NOT NULL,
          balance_before INTEGER NOT NULL,
          balance_after INTEGER NOT NULL,
          rewards_snapshot TEXT NOT NULL,
          mail_ids TEXT NOT NULL DEFAULT '',
          status TEXT NOT NULL DEFAULT 'prepared',
          error_note TEXT NOT NULL DEFAULT '',
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          completed_at TEXT NULL DEFAULT NULL
        )"));
        $readyIds[$key] = true;
        return;
    }

    try {
        if (!$hasPkg) {
            $db->exec(kp_combo_sql("CREATE TABLE IF NOT EXISTS kp_combo_packages (
              id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              title VARCHAR(100) NOT NULL,
              badge_text VARCHAR(40) NOT NULL DEFAULT '',
              description VARCHAR(500) NOT NULL DEFAULT '',
              original_price_vnd INT UNSIGNED NOT NULL,
              discount_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
              price_vnd INT UNSIGNED NOT NULL,
              xu BIGINT UNSIGNED NOT NULL DEFAULT 0,
              luong INT UNSIGNED NOT NULL DEFAULT 0,
              luong_lock INT UNSIGNED NOT NULL DEFAULT 0,
              rewards_json TEXT NOT NULL,
              stock INT NULL DEFAULT NULL,
              sold_count INT UNSIGNED NOT NULL DEFAULT 0,
              per_user_limit INT UNSIGNED NOT NULL DEFAULT 0,
              sort_order INT NOT NULL DEFAULT 0,
              is_active TINYINT(1) NOT NULL DEFAULT 1,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              KEY idx_combo_active_sort (is_active, sort_order, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
        }
        if (!$hasOrd) {
            $db->exec(kp_combo_sql("CREATE TABLE IF NOT EXISTS kp_combo_orders (
              id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              order_token CHAR(32) NOT NULL,
              user_id INT UNSIGNED NOT NULL,
              username VARCHAR(45) NOT NULL,
              char_id INT UNSIGNED NOT NULL,
              char_name VARCHAR(45) NOT NULL,
              package_id BIGINT UNSIGNED NOT NULL,
              package_title VARCHAR(100) NOT NULL,
              original_price_vnd INT UNSIGNED NOT NULL,
              discount_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
              price_vnd INT UNSIGNED NOT NULL,
              balance_before INT UNSIGNED NOT NULL,
              balance_after INT UNSIGNED NOT NULL,
              rewards_snapshot TEXT NOT NULL,
              mail_ids VARCHAR(255) NOT NULL DEFAULT '',
              status VARCHAR(24) NOT NULL DEFAULT 'prepared',
              error_note VARCHAR(255) NOT NULL DEFAULT '',
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              completed_at DATETIME NULL DEFAULT NULL,
              PRIMARY KEY (id),
              UNIQUE KEY uk_combo_order_token (order_token),
              KEY idx_combo_order_user_pkg (user_id, package_id, status),
              KEY idx_combo_order_status (status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
        }
    } catch (PDOException $e) {
        if (function_exists('kp_log')) {
            kp_log('kp_combo_ensure_tables ddl failed', $e);
        }
        throw new RuntimeException('Bảng Shop Combo chưa được tạo. Hãy chạy database/combo_shop.sql trên kpah_points.');
    }
    $readyIds[$key] = true;
}

/**
 * Exact integer price after % OFF discount (0..95%).
 */
function kp_combo_final_price(int $originalPriceVnd, int $discountPercent): int
{
    if ($originalPriceVnd < 1000 || $originalPriceVnd > 1000000000) {
        throw new InvalidArgumentException('Giá gốc VNĐ phải từ 1.000đ đến 1.000.000.000đ.');
    }
    if ($discountPercent < 0 || $discountPercent > 95) {
        throw new InvalidArgumentException('Phần trăm giảm giá phải từ 0% đến 95%.');
    }
    // Quotient/remainder split prevents 32-bit int overflow on 1e9 * 100.
    $keep = 100 - $discountPercent;
    $q = intdiv($originalPriceVnd, 100);
    $r = $originalPriceVnd % 100;
    $final = ($q * $keep) + intdiv($r * $keep, 100);
    return max(1, $final);
}

/**
 * Scope client order_token to the authenticated account so one user can never
 * collide with or probe another account's idempotency token.
 */
function kp_combo_scoped_token(int $userId, string $rawToken): string
{
    if ($userId < 1 || !preg_match('/\A[a-f0-9]{32}\z/D', $rawToken)) {
        throw new InvalidArgumentException('Mã phiên mua hàng không hợp lệ. Vui lòng tải lại trang.');
    }
    return substr(hash('sha256', 'kp_combo_v1:' . $userId . ':' . $rawToken), 0, 32);
}

/**
 * Fail closed before deducting VND or saving a combo with custom equip options if
 * kpah_mail lacks the attach_item_attr column (prevents silently stripping options).
 */
function kp_combo_assert_mail_attr_support(PDO $db, array $mailBatches): void
{
    $needsAttr = false;
    foreach ($mailBatches as $batch) {
        if (trim((string) ($batch['item_attr'] ?? '')) !== '') {
            $needsAttr = true;
            break;
        }
        $extra = trim((string) ($batch['extra_attachments'] ?? ''));
        if ($extra !== '') {
            foreach (kp_mailbox_parse_extra_strict($extra) as $ex) {
                if (($ex['kind'] ?? '') === 'I' && trim((string) ($ex['attr'] ?? '')) !== '') {
                    $needsAttr = true;
                    break 2;
                }
            }
        }
    }
    if ($needsAttr && !kp_mailbox_has_attr_column($db, 'kpah_mail')) {
        throw new RuntimeException('Bảng kpah_mail chưa có cột attach_item_attr để phát trang bị có option. Hãy cập nhật/khởi động lại game server trước khi bật combo có chỉ số.');
    }
}

/**
 * Class labels matching KPAH Char.charClass (0..4) plus -1 = follow recipient character class.
 */
function kp_combo_class_labels(): array
{
    return [
        -1 => 'Theo phái nhân vật nhận',
        0 => 'Kiếm Khách (0)',
        1 => 'Chiến Binh (1)',
        2 => 'Pháp Sư (2)',
        3 => 'Đấu Sĩ (3)',
        4 => 'Cung Thủ (4)',
    ];
}

/**
 * Rich catalog for Combo Shop admin picker & player renderer:
 * - items (data_item + default options atb0..atb9 + /res/icon/{xstart}.png)
 * - potions (data_potion + /res/images_potion/{idImage}.png)
 * - gems (gem_catalog.php + /res/images_gem/{img}.png)
 * - attributes (data_attribute ID 0..122 with GiftCode.java max caps)
 */
function kp_combo_catalog(PDO $db): array
{
    static $cached = [];
    $key = spl_object_id($db);
    if (isset($cached[$key])) {
        return $cached[$key];
    }

    $base = kp_game_reward_catalog($db);
    $items = $base['items'];
    $attributes = $base['attributes'];

    // Enrich data_item entries with type_name and default atb0..atb9 options when available.
    try {
        $rows = $db->query('SELECT id, type, level, gender, he, durable, xstart, atb0, atb1, atb2, atb3, atb4, atb5, atb6, atb7, atb8, atb9 FROM data_item ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($items[$id])) {
                continue;
            }
            $defaults = [];
            for ($i = 0; $i < 10; $i++) {
                $param = (int) ($row['atb' . $i] ?? 0);
                if ($param !== 0 && isset($attributes[$i])) {
                    $defaults[] = [
                        'id' => $i,
                        'name' => $attributes[$i]['name'],
                        'param' => $param,
                        'percent' => !empty($attributes[$i]['percent']),
                        'display_multiplier' => (int) ($attributes[$i]['display_multiplier'] ?? 1),
                    ];
                }
            }
            $items[$id]['type_name'] = kp_giftcode_item_type_name((int) ($row['type'] ?? 0));
            $items[$id]['default_options'] = $defaults;
        }
    } catch (Throwable $e) {
        // Minimal fixture tables without atb0..atb9 keep basic item metadata.
        foreach ($items as $id => &$it) {
            $it['type_name'] = kp_giftcode_item_type_name((int) ($it['type'] ?? 0));
            $it['default_options'] = [];
        }
        unset($it);
    }

    $cached[$key] = [
        'items' => $items,
        'potions' => $base['potions'],
        'gems' => $base['gems'],
        'attributes' => $attributes,
    ];
    return $cached[$key];
}

/**
 * Validate and normalize admin-submitted reward entries (data_item, data_potion, gem).
 * Strictly rejects data_shop / unknown kinds because Java MailService supports only I, P, G.
 *
 * @param mixed $rawJson JSON string or decoded array
 * @return array<int,array<string,mixed>>
 */
function kp_combo_validate_rewards($rawJson, array $catalog): array
{
    if (is_string($rawJson)) {
        $trimmed = trim($rawJson);
        if ($trimmed === '' || $trimmed === '[]') {
            return [];
        }
        if (strlen($trimmed) > 60000) {
            throw new InvalidArgumentException('Danh sách vật phẩm combo quá lớn.');
        }
        $decoded = json_decode($trimmed, true);
    } elseif (is_array($rawJson)) {
        $decoded = $rawJson;
    } else {
        throw new InvalidArgumentException('Dữ liệu vật phẩm combo không hợp lệ.');
    }

    if (!is_array($decoded)) {
        throw new InvalidArgumentException('JSON vật phẩm combo không hợp lệ.');
    }
    if (count($decoded) > 25) {
        throw new InvalidArgumentException('Mỗi combo chỉ chứa tối đa 25 dòng vật phẩm.');
    }

    $itemsMap = $catalog['items'] ?? [];
    $potionsMap = $catalog['potions'] ?? [];
    $gemsMap = $catalog['gems'] ?? [];
    $attrsMap = $catalog['attributes'] ?? [];

    $clean = [];
    $expandedCount = 0;

    foreach ($decoded as $row) {
        if (!is_array($row)) {
            throw new InvalidArgumentException('Dòng vật phẩm combo không hợp lệ.');
        }
        $kind = strtolower(trim((string) ($row['kind'] ?? '')));
        if (!in_array($kind, ['item', 'potion', 'gem'], true)) {
            throw new InvalidArgumentException('Loại vật phẩm không được Hòm thư hỗ trợ (chỉ hỗ trợ data_item, data_potion, gem).');
        }

        $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999]]);
        if ($id === false) {
            throw new InvalidArgumentException('ID vật phẩm không hợp lệ.');
        }
        $id = (int) $id;

        if ($kind === 'item') {
            if (!$itemsMap || !isset($itemsMap[$id])) {
                throw new InvalidArgumentException('Trang bị #' . $id . ' không tồn tại trong data_item.');
            }
            $qty = filter_var($row['qty'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16]]);
            if ($qty === false) {
                throw new InvalidArgumentException('Số lượng mỗi dòng trang bị phải từ 1 đến 16.');
            }
            $qty = (int) $qty;
            $cls = filter_var($row['class'] ?? -1, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1, 'max_range' => 4]]);
            if ($cls === false) {
                throw new InvalidArgumentException('Phái trang bị không hợp lệ (-1 hoặc 0..4).');
            }
            $locked = !empty($row['locked']) ? 1 : 0;
            $days = filter_var($row['days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if ($days === false) {
                throw new InvalidArgumentException('Hạn dùng trang bị phải từ 0 đến 3.650 ngày (0 = vĩnh viễn).');
            }

            // Accept either array of {id, param} or string attrSpec ("0-500;5-20").
            $attrPairs = [];
            $seenAttr = [];
            if (isset($row['options']) && is_array($row['options'])) {
                foreach ($row['options'] as $opt) {
                    if (!is_array($opt)) {
                        throw new InvalidArgumentException('Chỉ số trang bị không hợp lệ.');
                    }
                    $aid = filter_var($opt['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 122]]);
                    $param = filter_var($opt['param'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
                    if ($aid === false || $param === false) {
                        throw new InvalidArgumentException('ID hoặc giá trị chỉ số trang bị không hợp lệ (ID 0..122, giá trị > 0).');
                    }
                    $aid = (int) $aid;
                    $param = (int) $param;
                    if (isset($seenAttr[$aid])) {
                        throw new InvalidArgumentException('Chỉ số #' . $aid . ' bị lặp trên cùng trang bị #' . $id . '.');
                    }
                    $seenAttr[$aid] = true;
                    if (!$attrsMap || !isset($attrsMap[$aid])) {
                        throw new InvalidArgumentException('Chỉ số #' . $aid . ' không tồn tại trong data_attribute.');
                    }
                    $isPct = !empty($attrsMap[$aid]['percent']);
                    $storage = kp_giftcode_option_storage($aid, $isPct);
                    if ($storage === null) {
                        throw new InvalidArgumentException('Server chưa hỗ trợ chỉ số #' . $aid . '.');
                    }
                    if ($param > (int) $storage['max']) {
                        throw new InvalidArgumentException('Chỉ số #' . $aid . ' vượt mức tối đa server cho phép (' . $storage['max'] . ').');
                    }
                    $attrPairs[] = ['id' => $aid, 'param' => $param];
                }
            } elseif (trim((string) ($row['attr'] ?? '')) !== '') {
                $normalized = kp_mailbox_clean_attr_spec((string) $row['attr']);
                foreach (explode(';', $normalized) as $tok) {
                    if ($tok === '') continue;
                    [$aidStr, $valStr] = explode('-', $tok, 2);
                    $aid = (int) $aidStr;
                    $param = (int) $valStr;
                    if (!$attrsMap || !isset($attrsMap[$aid])) {
                        throw new InvalidArgumentException('Chỉ số #' . $aid . ' không tồn tại trong data_attribute.');
                    }
                    $isPct = !empty($attrsMap[$aid]['percent']);
                    $storage = kp_giftcode_option_storage($aid, $isPct);
                    if ($storage === null || $param > (int) $storage['max']) {
                        throw new InvalidArgumentException('Chỉ số #' . $aid . ' vượt giới hạn server.');
                    }
                    $attrPairs[] = ['id' => $aid, 'param' => $param];
                }
            }
            if (count($attrPairs) > 12) {
                throw new InvalidArgumentException('Mỗi trang bị chỉ hỗ trợ tối đa 12 chỉ số tùy chỉnh.');
            }
            $attrSpec = implode(';', array_map(static fn($p) => $p['id'] . '-' . $p['param'], $attrPairs));
            if (strlen($attrSpec) > 255) {
                throw new InvalidArgumentException('Chuỗi chỉ số trang bị #' . $id . ' vượt 255 ký tự của kpah_mail.');
            }

            $expandedCount += $qty;
            $clean[] = [
                'kind' => 'item',
                'id' => $id,
                'qty' => $qty,
                'class' => (int) $cls,
                'locked' => $locked,
                'days' => (int) $days,
                'attr' => $attrSpec,
                'options' => $attrPairs,
            ];
        } elseif ($kind === 'potion') {
            if (!$potionsMap || !isset($potionsMap[$id])) {
                throw new InvalidArgumentException('Vật phẩm #' . $id . ' không tồn tại trong data_potion.');
            }
            $qty = filter_var($row['qty'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if ($qty === false) {
                throw new InvalidArgumentException('Số lượng Potion phải từ 1 đến 999.999.');
            }
            $expandedCount += 1;
            $clean[] = ['kind' => 'potion', 'id' => $id, 'qty' => (int) $qty];
        } else {
            // gem
            if (!$gemsMap || !isset($gemsMap[$id])) {
                throw new InvalidArgumentException('Ngọc #' . $id . ' không tồn tại trong danh mục Ngọc.');
            }
            $qty = filter_var($row['qty'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if ($qty === false) {
                throw new InvalidArgumentException('Số lượng Ngọc phải từ 1 đến 999.999.');
            }
            $expandedCount += 1;
            $clean[] = ['kind' => 'gem', 'id' => $id, 'qty' => (int) $qty, 'locked' => !empty($row['locked']) ? 1 : 0];
        }
    }

    if ($expandedCount > 32) {
        throw new InvalidArgumentException('Tổng số ô vật phẩm trong 1 combo tối đa 32 (tối đa 2-3 thư).');
    }

    return $clean;
}

/**
 * Pack combo currencies + validated rewards into 1..N kpah_mail reward payloads,
 * strictly respecting Java MailRecord/MailService caps:
 *   - primary potion/gem/item slot per mail
 *   - max 15 extra_attachments entries and <= 1000 chars per mail
 */
function kp_combo_build_mails(int $xu, int $luong, int $luongLock, array $rewards): array
{
    $entries = [];
    foreach ($rewards as $row) {
        $kind = (string) ($row['kind'] ?? '');
        if ($kind === 'item') {
            $qty = max(1, (int) ($row['qty'] ?? 1));
            $attr = trim((string) ($row['attr'] ?? ''));
            if ($attr === '' && !empty($row['options']) && is_array($row['options'])) {
                $attr = implode(';', array_map(static fn($o) => ((int) $o['id']) . '-' . ((int) $o['param']), $row['options']));
            }
            for ($i = 0; $i < $qty; $i++) {
                $entries[] = [
                    'kind' => 'I',
                    'id' => (int) $row['id'],
                    'qty' => 1,
                    'class' => (int) ($row['class'] ?? -1),
                    'locked' => !empty($row['locked']),
                    'days' => max(0, (int) ($row['days'] ?? 0)),
                    'attr' => $attr,
                ];
            }
        } elseif ($kind === 'potion') {
            $entries[] = ['kind' => 'P', 'id' => (int) $row['id'], 'qty' => max(1, (int) ($row['qty'] ?? 1)), 'class' => -1, 'locked' => false, 'days' => 0, 'attr' => ''];
        } elseif ($kind === 'gem') {
            $entries[] = ['kind' => 'G', 'id' => (int) $row['id'], 'qty' => max(1, (int) ($row['qty'] ?? 1)), 'class' => -1, 'locked' => !empty($row['locked']), 'days' => 0, 'attr' => ''];
        }
    }

    $emptyMail = static function (int $mxu, int $mluong, int $mluongLock): array {
        return [
            'xu' => max(0, $mxu),
            'luong' => max(0, $mluong),
            'luong_lock' => max(0, $mluongLock),
            'potion_id' => -1,
            'potion_qty' => 0,
            'gem_id' => -1,
            'gem_qty' => 0,
            'gem_lock' => false,
            'item_id' => -1,
            'item_class' => -1,
            'item_lock' => false,
            'item_days' => 0,
            'item_attr' => '',
            'extras' => [],
            'extra_attachments' => '',
        ];
    };

    $mails = [$emptyMail($xu, $luong, $luongLock)];

    foreach ($entries as $entry) {
        $curIdx = count($mails) - 1;
        $cur = $mails[$curIdx];
        $placed = false;

        if ($entry['kind'] === 'P' && $cur['potion_id'] < 0) {
            $cur['potion_id'] = $entry['id'];
            $cur['potion_qty'] = $entry['qty'];
            $placed = true;
        } elseif ($entry['kind'] === 'G' && $cur['gem_id'] < 0) {
            $cur['gem_id'] = $entry['id'];
            $cur['gem_qty'] = $entry['qty'];
            $cur['gem_lock'] = $entry['locked'];
            $placed = true;
        } elseif ($entry['kind'] === 'I' && $cur['item_id'] < 0) {
            $cur['item_id'] = $entry['id'];
            $cur['item_class'] = $entry['class'];
            $cur['item_lock'] = $entry['locked'];
            $cur['item_days'] = $entry['days'];
            $cur['item_attr'] = $entry['attr'];
            $placed = true;
        } else {
            $candidate = $cur['extras'];
            $candidate[] = $entry;
            $encoded = kp_mailbox_encode_extra($candidate);
            if (count($candidate) <= 15 && strlen($encoded) <= 1000) {
                $cur['extras'] = $candidate;
                $cur['extra_attachments'] = $encoded;
                $placed = true;
            }
        }

        if ($placed) {
            $mails[$curIdx] = $cur;
            continue;
        }

        // Start a new mail batch when current mail reaches Java's 15-extra / 1000-byte limit.
        $next = $emptyMail(0, 0, 0);
        if ($entry['kind'] === 'P') {
            $next['potion_id'] = $entry['id'];
            $next['potion_qty'] = $entry['qty'];
        } elseif ($entry['kind'] === 'G') {
            $next['gem_id'] = $entry['id'];
            $next['gem_qty'] = $entry['qty'];
            $next['gem_lock'] = $entry['locked'];
        } else {
            $next['item_id'] = $entry['id'];
            $next['item_class'] = $entry['class'];
            $next['item_lock'] = $entry['locked'];
            $next['item_days'] = $entry['days'];
            $next['item_attr'] = $entry['attr'];
        }
        $mails[] = $next;
    }

    $result = [];
    foreach ($mails as $m) {
        unset($m['extras']);
        if (kp_mailbox_reward_has_attachments($m)) {
            $result[] = $m;
        }
    }
    if (!$result) {
        throw new InvalidArgumentException('Combo phải có ít nhất 1 vật phẩm hoặc Xu/Lượng/Lượng khóa.');
    }
    return $result;
}

/**
 * Hydrate combo package rewards for player/admin card display with verified local icons
 * (/res/icon/, /res/images_potion/, /res/images_gem/) and human-readable option labels.
 */
function kp_combo_hydrate_package(array $pkg, array $catalog): array
{
    $rawRewards = json_decode((string) ($pkg['rewards_json'] ?? '[]'), true);
    if (!is_array($rawRewards)) {
        $rawRewards = [];
    }

    $itemsMap = $catalog['items'] ?? [];
    $potionsMap = $catalog['potions'] ?? [];
    $gemsMap = $catalog['gems'] ?? [];
    $attrsMap = $catalog['attributes'] ?? [];
    $classLabels = kp_combo_class_labels();

    $displayItems = [];
    foreach ($rawRewards as $row) {
        if (!is_array($row)) continue;
        $kind = (string) ($row['kind'] ?? '');
        $id = (int) ($row['id'] ?? -1);
        $qty = max(1, (int) ($row['qty'] ?? 1));
        if ($kind === 'item') {
            $meta = $itemsMap[$id] ?? [];
            $name = trim((string) ($meta['name'] ?? '')) ?: ('Trang bị #' . $id);
            $icon = (string) ($meta['icon'] ?? '');
            if (!preg_match('~\A/res/icon/[0-9]+\.png\z~D', $icon)) {
                $icon = '';
            }
            $defaultLabels = [];
            foreach (($meta['default_options'] ?? []) as $def) {
                $mult = max(1, (int) ($def['display_multiplier'] ?? 1));
                $pct = !empty($def['percent']) ? '%' : '';
                $defaultLabels[] = (string) ($def['name'] ?? ('Option #' . (int) ($def['id'] ?? 0)))
                    . ': +' . number_format((int) ($def['param'] ?? 0) * $mult, 0, ',', '.') . $pct;
            }
            $attrSpec = trim((string) ($row['attr'] ?? ''));
            if ($attrSpec === '' && !empty($row['options']) && is_array($row['options'])) {
                $attrSpec = implode(';', array_map(static fn($o) => ((int) $o['id']) . '-' . ((int) $o['param']), $row['options']));
            }
            $customLabels = [];
            if ($attrSpec !== '') {
                foreach (explode(';', $attrSpec) as $tok) {
                    if ($tok === '' || strpos($tok, '-') === false) continue;
                    [$aidStr, $valStr] = explode('-', $tok, 2);
                    $aid = (int) $aidStr;
                    $val = (int) $valStr;
                    $am = $attrsMap[$aid] ?? null;
                    if ($am) {
                        $mult = max(1, (int) ($am['display_multiplier'] ?? 1));
                        $pct = !empty($am['percent']) ? '%' : '';
                        $customLabels[] = $am['name'] . ': +' . number_format($val * $mult, 0, ',', '.') . $pct;
                    } else {
                        $customLabels[] = 'Chỉ số #' . $aid . ': +' . number_format($val, 0, ',', '.');
                    }
                }
            }
            $cls = (int) ($row['class'] ?? -1);
            $days = max(0, (int) ($row['days'] ?? 0));
            $locked = !empty($row['locked']);
            $tags = [];
            if (!empty($meta['type_name'])) $tags[] = (string) $meta['type_name'];
            if ((int) ($meta['level'] ?? 0) > 0) $tags[] = 'Lv.' . (int) $meta['level'];
            $tags[] = $locked ? 'Khóa' : 'Không khóa';
            $tags[] = $days > 0 ? ($days . ' ngày') : 'Vĩnh viễn';
            if ($cls >= 0 && isset($classLabels[$cls])) {
                $tags[] = $classLabels[$cls];
            }
            $displayItems[] = [
                'kind' => 'item',
                'kind_label' => 'Trang bị',
                'id' => $id,
                'name' => $name,
                'qty' => $qty,
                'icon' => $icon,
                'tags' => $tags,
                'default_options' => $defaultLabels,
                'custom_options' => $customLabels,
            ];
        } elseif ($kind === 'potion') {
            $meta = $potionsMap[$id] ?? [];
            $name = trim((string) ($meta['name'] ?? '')) ?: ('Vật phẩm #' . $id);
            $icon = (string) ($meta['icon'] ?? '');
            if (!preg_match('~\A/res/images_potion/[0-9]+\.png\z~D', $icon)) {
                $icon = '';
            }
            $displayItems[] = [
                'kind' => 'potion',
                'kind_label' => 'Vật phẩm',
                'id' => $id,
                'name' => $name,
                'qty' => $qty,
                'icon' => $icon,
                'tags' => ['Potion #' . $id],
                'default_options' => [],
                'custom_options' => [],
            ];
        } elseif ($kind === 'gem') {
            $meta = $gemsMap[$id] ?? [];
            $name = trim((string) ($meta['name'] ?? '')) ?: ('Ngọc #' . $id);
            $icon = (string) ($meta['icon'] ?? '');
            if (!preg_match('~\A/res/images_gem/[0-9]+\.png\z~D', $icon)) {
                $icon = '';
            }
            $locked = !empty($row['locked']);
            $displayItems[] = [
                'kind' => 'gem',
                'kind_label' => 'Ngọc',
                'id' => $id,
                'name' => $name,
                'qty' => $qty,
                'icon' => $icon,
                'tags' => [$locked ? 'Ngọc khóa' : 'Ngọc mở'],
                'default_options' => [],
                'custom_options' => [],
            ];
        }
    }

    $orig = (int) ($pkg['original_price_vnd'] ?? 0);
    $disc = max(0, min(95, (int) ($pkg['discount_percent'] ?? 0)));
    $final = $orig >= 1000 ? kp_combo_final_price($orig, $disc) : (int) ($pkg['price_vnd'] ?? 0);
    $pkg['price_vnd'] = $final;
    $pkg['savings_vnd'] = max(0, $orig - $final);
    $pkg['rewards'] = $rawRewards;
    $pkg['display_items'] = $displayItems;
    return $pkg;
}

/**
 * Admin create or update a combo package.
 */
function kp_combo_admin_save_package(PDO $db, array $input, array $catalog, int $editId = 0): int
{
    kp_combo_ensure_tables($db);

    $title = kp_mailbox_clean_text((string) ($input['title'] ?? ''), 100);
    if ($title === '' || (function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') < 2 : strlen($title) < 2)) {
        throw new InvalidArgumentException('Tên gói combo phải từ 2 đến 100 ký tự.');
    }
    $badge = kp_mailbox_clean_text((string) ($input['badge_text'] ?? ''), 40);
    $desc = kp_mailbox_clean_text((string) ($input['description'] ?? ''), 500);

    $orig = filter_var($input['original_price_vnd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 1000000000]]);
    if ($orig === false) {
        throw new InvalidArgumentException('Giá gốc VNĐ phải là số nguyên từ 1.000đ đến 1.000.000.000đ.');
    }
    $disc = filter_var($input['discount_percent'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 95]]);
    if ($disc === false) {
        throw new InvalidArgumentException('Giảm giá (% OFF) phải là số nguyên từ 0 đến 95.');
    }
    $finalPrice = kp_combo_final_price((int) $orig, (int) $disc);

    $xu = filter_var($input['xu'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2000000000]]);
    $luong = filter_var($input['luong'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
    $luongLock = filter_var($input['luong_lock'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
    if ($xu === false || $luong === false || $luongLock === false) {
        throw new InvalidArgumentException('Giá trị Xu, Lượng hoặc Lượng khóa không hợp lệ.');
    }

    $stockRaw = trim((string) ($input['stock'] ?? ''));
    $stock = null;
    if ($stockRaw !== '') {
        $parsedStock = filter_var($stockRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
        if ($parsedStock === false) {
            throw new InvalidArgumentException('Tồn kho phải để trống (không giới hạn) hoặc số nguyên >= 0.');
        }
        $stock = (int) $parsedStock;
    }

    $perUserRaw = trim((string) ($input['per_user_limit'] ?? '0'));
    $perUser = $perUserRaw === '' ? 0 : filter_var($perUserRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000]]);
    if ($perUser === false) {
        throw new InvalidArgumentException('Giới hạn lượt mua / tài khoản phải từ 0 (không giới hạn) đến 10.000.');
    }

    $sortOrder = filter_var($input['sort_order'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => -9999, 'max_range' => 9999]]);
    if ($sortOrder === false) {
        $sortOrder = 0;
    }
    $isActive = !empty($input['is_active']) ? 1 : 0;

    $rewards = kp_combo_validate_rewards($input['rewards_json'] ?? '[]', $catalog);
    // Verify the combo can be cleanly packed into kpah_mail batches and schema supports item options before saving.
    $mailBatches = kp_combo_build_mails((int) $xu, (int) $luong, (int) $luongLock, $rewards);
    kp_mailbox_ensure_tables($db);
    kp_combo_assert_mail_attr_support($db, $mailBatches);
    $rewardsJson = json_encode($rewards, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($rewardsJson)) {
        throw new RuntimeException('Không thể mã hóa danh sách vật phẩm combo.');
    }

    if ($editId > 0) {
        $st = $db->prepare(kp_combo_sql(
            'UPDATE kp_combo_packages
             SET title = ?, badge_text = ?, description = ?,
                 original_price_vnd = ?, discount_percent = ?, price_vnd = ?,
                 xu = ?, luong = ?, luong_lock = ?, rewards_json = ?,
                 stock = ?, per_user_limit = ?, sort_order = ?, is_active = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        ));
        $st->execute([
            $title, $badge, $desc,
            (int) $orig, (int) $disc, $finalPrice,
            (int) $xu, (int) $luong, (int) $luongLock, $rewardsJson,
            $stock, (int) $perUser, (int) $sortOrder, $isActive,
            $editId,
        ]);
        if ($st->rowCount() < 1) {
            $chk = $db->prepare(kp_combo_sql('SELECT id FROM kp_combo_packages WHERE id = ? LIMIT 1'));
            $chk->execute([$editId]);
            if (!$chk->fetchColumn()) {
                throw new RuntimeException('Gói combo #' . $editId . ' không tồn tại.');
            }
        }
        return $editId;
    }

    $st = $db->prepare(kp_combo_sql(
        'INSERT INTO kp_combo_packages
         (title, badge_text, description, original_price_vnd, discount_percent, price_vnd,
          xu, luong, luong_lock, rewards_json, stock, per_user_limit, sort_order, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    ));
    $st->execute([
        $title, $badge, $desc,
        (int) $orig, (int) $disc, $finalPrice,
        (int) $xu, (int) $luong, (int) $luongLock, $rewardsJson,
        $stock, (int) $perUser, (int) $sortOrder, $isActive,
    ]);
    return (int) $db->lastInsertId();
}

function kp_combo_admin_toggle_package(PDO $db, int $packageId, int $active): void
{
    kp_combo_ensure_tables($db);
    if ($packageId < 1) {
        throw new InvalidArgumentException('Mã gói combo không hợp lệ.');
    }
    $chk = $db->prepare(kp_combo_sql('SELECT id FROM kp_combo_packages WHERE id = ? LIMIT 1'));
    $chk->execute([$packageId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Gói combo #' . $packageId . ' không tồn tại.');
    }
    $st = $db->prepare(kp_combo_sql('UPDATE kp_combo_packages SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'));
    $st->execute([$active ? 1 : 0, $packageId]);
}

function kp_combo_admin_delete_package(PDO $db, int $packageId): string
{
    kp_combo_ensure_tables($db);
    if ($packageId < 1) {
        throw new InvalidArgumentException('Mã gói combo không hợp lệ.');
    }
    $chk = $db->prepare(kp_combo_sql('SELECT id FROM kp_combo_packages WHERE id = ? LIMIT 1'));
    $chk->execute([$packageId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Gói combo #' . $packageId . ' không tồn tại.');
    }
    $cnt = $db->prepare(kp_combo_sql('SELECT COUNT(*) FROM kp_combo_orders WHERE package_id = ?'));
    $cnt->execute([$packageId]);
    if ((int) $cnt->fetchColumn() > 0) {
        kp_combo_admin_toggle_package($db, $packageId, 0);
        return 'archived';
    }
    $del = $db->prepare(kp_combo_sql('DELETE FROM kp_combo_packages WHERE id = ?'));
    $del->execute([$packageId]);
    return 'deleted';
}

function kp_combo_list_packages(PDO $db, bool $onlyActive, array $catalog): array
{
    kp_combo_ensure_tables($db);
    $where = $onlyActive ? 'WHERE is_active = 1' : '';
    $rows = $db->query(kp_combo_sql(
        "SELECT * FROM kp_combo_packages {$where} ORDER BY sort_order ASC, id DESC LIMIT 120"
    ))->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $out[] = kp_combo_hydrate_package($row, $catalog);
    }
    return $out;
}

function kp_combo_user_purchase_counts(PDO $db, int $userId): array
{
    if ($userId < 1) {
        return [];
    }
    kp_combo_ensure_tables($db);
    $st = $db->prepare(kp_combo_sql(
        "SELECT package_id, COUNT(*) AS cnt
         FROM kp_combo_orders
         WHERE user_id = ? AND status IN ('prepared', 'debited', 'delivered', 'needs_review')
         GROUP BY package_id"
    ));
    $st->execute([$userId]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int) $r['package_id']] = (int) $r['cnt'];
    }
    return $map;
}

/**
 * Shared MySQL named lock matching wallet_vnd.php so combo debit never races with topup/exchange.
 */
function kp_combo_with_wallet_lock(PDO $db, int $userId, callable $fn)
{
    if ($userId < 1) {
        throw new RuntimeException('Tài khoản không hợp lệ.');
    }
    if (kp_mailbox_is_sqlite($db)) {
        return $fn($db);
    }
    $key = 'kp_vnd_' . substr(hash('sha256', (string) $userId), 0, 40);
    $st = $db->prepare('SELECT GET_LOCK(?, 8)');
    $st->execute([$key]);
    if ((int) $st->fetchColumn() !== 1) {
        throw new RuntimeException('Ví tài khoản đang xử lý giao dịch khác. Vui lòng thử lại sau vài giây.');
    }
    try {
        return $fn($db);
    } finally {
        try {
            $rel = $db->prepare('SELECT RELEASE_LOCK(?)');
            $rel->execute([$key]);
        } catch (Throwable $e) {
            if (function_exists('kp_log')) {
                kp_log('combo wallet lock release failure', $e);
            }
        }
    }
}

/**
 * Player purchase flow:
 *   1) Acquire per-user wallet lock
 *   2) Idempotency check by order_token
 *   3) Verify active unbanned account + owned active character
 *   4) InnoDB Tx #1: lock package, verify price/stock/per_user_limit, reserve stock + insert 'prepared' order
 *   5) MyISAM compare-and-set debit on team_user.vnd
 *   6) Mark 'debited'
 *   7) InnoDB Tx #2: insert kpah_mail batch(es) + mark order 'delivered' atomically
 */
function kp_combo_purchase(PDO $db, int $userId, int $packageId, int $charId, int $expectedPriceVnd, string $orderToken): array
{
    if ($userId < 1 || $packageId < 1 || $charId < 1 || $expectedPriceVnd < 1) {
        throw new InvalidArgumentException('Thông tin gói combo hoặc nhân vật nhận không hợp lệ.');
    }
    $scopedToken = kp_combo_scoped_token($userId, $orderToken);

    kp_combo_ensure_tables($db);
    kp_mailbox_ensure_tables($db);

    return kp_combo_with_wallet_lock($db, $userId, static function (PDO $db) use ($userId, $packageId, $charId, $expectedPriceVnd, $scopedToken): array {
        // 1. Idempotency replay check (token is user-scoped, eliminating cross-account collisions/oracles)
        $existingSt = $db->prepare(kp_combo_sql('SELECT * FROM kp_combo_orders WHERE order_token = ? LIMIT 1'));
        $existingSt->execute([$scopedToken]);
        $existing = $existingSt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) $existing['user_id'] !== $userId) {
                throw new RuntimeException('Mã giao dịch không thuộc tài khoản này.');
            }
            return [
                'order_id' => (int) $existing['id'],
                'status' => (string) $existing['status'],
                'mail_ids' => array_values(array_filter(array_map('intval', explode(',', (string) $existing['mail_ids'])), static fn($v) => $v > 0)),
                'price_vnd' => (int) $existing['price_vnd'],
                'char_name' => (string) $existing['char_name'],
                'package_title' => (string) $existing['package_title'],
                'replayed' => true,
            ];
        }

        // 2. Verify active account & valid VND integer balance
        $accSt = $db->prepare('SELECT id, username, vnd FROM team_user WHERE id = ? AND ban = 0 LIMIT 1');
        $accSt->execute([$userId]);
        $acc = $accSt->fetch(PDO::FETCH_ASSOC);
        if (!$acc) {
            throw new RuntimeException('Tài khoản không tồn tại hoặc đang bị khóa.');
        }
        $vndRaw = $acc['vnd'] === null ? '0' : (string) $acc['vnd'];
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.0+)?$/D', $vndRaw) || (float) $vndRaw > 2000000000) {
            throw new RuntimeException('Số dư ví VNĐ chưa hợp lệ, vui lòng liên hệ quản trị.');
        }
        $balanceBefore = (int) $vndRaw;

        // 3. Verify character ownership strictly scoped to session user
        $charSt = $db->prepare('SELECT id, charname FROM tob_char WHERE id = ? AND userId = ? AND del = 1 AND ban = 0 LIMIT 1');
        $charSt->execute([$charId, $userId]);
        $char = $charSt->fetch(PDO::FETCH_ASSOC);
        if (!$char) {
            throw new RuntimeException('Nhân vật nhận quà không hợp lệ hoặc không thuộc tài khoản của bạn.');
        }
        $charName = (string) $char['charname'];

        // 4. InnoDB Tx #1: validate package, price, limit, reserve stock & write 'prepared' order BEFORE MyISAM write
        $isSqlite = kp_mailbox_is_sqlite($db);
        $lockClause = $isSqlite ? '' : ' FOR UPDATE';
        $catalog = kp_combo_catalog($db);

        $orderId = 0;
        $pkgTitle = '';
        $actualPrice = 0;
        $origPrice = 0;
        $discPct = 0;
        $mailBatches = [];
        $hasStockCap = false;

        $db->beginTransaction();
        try {
            $pkgSt = $db->prepare(kp_combo_sql('SELECT * FROM kp_combo_packages WHERE id = ? LIMIT 1' . $lockClause));
            $pkgSt->execute([$packageId]);
            $pkg = $pkgSt->fetch(PDO::FETCH_ASSOC);
            if (!$pkg || (int) ($pkg['is_active'] ?? 0) !== 1) {
                throw new RuntimeException('Gói combo không tồn tại hoặc đã tạm ngưng bán.');
            }

            $pkgTitle = (string) $pkg['title'];
            $origPrice = (int) $pkg['original_price_vnd'];
            $discPct = (int) $pkg['discount_percent'];
            $actualPrice = kp_combo_final_price($origPrice, $discPct);

            if ($actualPrice !== $expectedPriceVnd) {
                throw new RuntimeException('Giá gói combo vừa được cập nhật (' . number_format($actualPrice, 0, ',', '.') . 'đ). Vui lòng tải lại trang trước khi mua.');
            }
            if ($balanceBefore < $actualPrice) {
                throw new RuntimeException('Ví VNĐ không đủ để mua gói này (cần ' . number_format($actualPrice, 0, ',', '.') . 'đ, hiện có ' . number_format($balanceBefore, 0, ',', '.') . 'đ).');
            }

            $perUserLimit = (int) ($pkg['per_user_limit'] ?? 0);
            if ($perUserLimit > 0) {
                $cntSt = $db->prepare(kp_combo_sql(
                    "SELECT COUNT(*) FROM kp_combo_orders
                     WHERE user_id = ? AND package_id = ?
                       AND status IN ('prepared', 'debited', 'delivered', 'needs_review')"
                ));
                $cntSt->execute([$userId, $packageId]);
                $bought = (int) $cntSt->fetchColumn();
                if ($bought >= $perUserLimit) {
                    throw new RuntimeException('Tài khoản của bạn đã đạt giới hạn mua tối đa ' . $perUserLimit . ' lần cho gói combo này.');
                }
            }

            $rewards = kp_combo_validate_rewards((string) $pkg['rewards_json'], $catalog);
            $mailBatches = kp_combo_build_mails((int) $pkg['xu'], (int) $pkg['luong'], (int) $pkg['luong_lock'], $rewards);
            kp_combo_assert_mail_attr_support($db, $mailBatches);

            $hasStockCap = $pkg['stock'] !== null;
            if ($hasStockCap) {
                if ((int) $pkg['stock'] < 1) {
                    throw new RuntimeException('Gói combo này đã hết hàng.');
                }
                $upd = $db->prepare(kp_combo_sql('UPDATE kp_combo_packages SET stock = stock - 1, sold_count = sold_count + 1 WHERE id = ? AND stock >= 1'));
                $upd->execute([$packageId]);
                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException('Gói combo vừa hết hàng. Vui lòng kiểm tra lại.');
                }
            } else {
                $upd = $db->prepare(kp_combo_sql('UPDATE kp_combo_packages SET sold_count = sold_count + 1 WHERE id = ?'));
                $upd->execute([$packageId]);
            }

            $snapshot = json_encode([
                'xu' => (int) $pkg['xu'],
                'luong' => (int) $pkg['luong'],
                'luong_lock' => (int) $pkg['luong_lock'],
                'rewards' => $rewards,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $balanceAfter = $balanceBefore - $actualPrice;
            $ins = $db->prepare(kp_combo_sql(
                "INSERT INTO kp_combo_orders
                 (order_token, user_id, username, char_id, char_name, package_id, package_title,
                  original_price_vnd, discount_percent, price_vnd, balance_before, balance_after,
                  rewards_snapshot, mail_ids, status, error_note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', 'prepared', '')"
            ));
            $ins->execute([
                $scopedToken, $userId, (string) $acc['username'], $charId, $charName,
                $packageId, $pkgTitle, $origPrice, $discPct, $actualPrice,
                $balanceBefore, $balanceAfter, (string) $snapshot,
            ]);
            $orderId = (int) $db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // 5. Compare-and-set debit on MyISAM team_user.vnd (NEVER auto-retry on uncertain exception)
        $balanceAfter = $balanceBefore - $actualPrice;
        try {
            $debit = $db->prepare('UPDATE team_user SET vnd = ? WHERE id = ? AND COALESCE(vnd, 0) = ? AND ban = 0');
            $debit->bindValue(1, $balanceAfter, PDO::PARAM_INT);
            $debit->bindValue(2, $userId, PDO::PARAM_INT);
            $debit->bindValue(3, $balanceBefore, PDO::PARAM_INT);
            $debit->execute();
            $debitedRows = $debit->rowCount();
        } catch (Throwable $e) {
            if (function_exists('kp_log')) {
                kp_log('combo debit uncertain order=' . $orderId, $e);
            }
            try {
                $db->prepare(kp_combo_sql("UPDATE kp_combo_orders SET status = 'needs_review', error_note = ? WHERE id = ? AND status = 'prepared'"))
                    ->execute(['Lỗi khi trừ ví VNĐ — cần đối soát trước khi xử lý.', $orderId]);
            } catch (Throwable $ignored) {
            }
            throw new RuntimeException('Trạng thái trừ VNĐ chưa rõ ràng. Vui lòng không bấm mua lại và kiểm tra lịch sử đơn #' . $orderId . '.');
        }

        if ($debitedRows !== 1) {
            // Execute succeeded cleanly with 0 rows affected => team_user.vnd was NOT debited.
            $db->beginTransaction();
            try {
                $db->prepare(kp_combo_sql("UPDATE kp_combo_orders SET status = 'failed', error_note = ? WHERE id = ? AND status = 'prepared'"))
                    ->execute(['Số dư ví thay đổi hoặc tài khoản bị khóa trước khi trừ tiền.', $orderId]);
                if ($hasStockCap) {
                    $db->prepare(kp_combo_sql('UPDATE kp_combo_packages SET stock = stock + 1, sold_count = CASE WHEN sold_count > 0 THEN sold_count - 1 ELSE 0 END WHERE id = ?'))
                        ->execute([$packageId]);
                } else {
                    $db->prepare(kp_combo_sql('UPDATE kp_combo_packages SET sold_count = CASE WHEN sold_count > 0 THEN sold_count - 1 ELSE 0 END WHERE id = ?'))
                        ->execute([$packageId]);
                }
                $db->commit();
            } catch (Throwable $ignored) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
            throw new RuntimeException('Số dư ví vừa thay đổi hoặc tài khoản không hợp lệ. Giao dịch đã hủy an toàn, chưa trừ tiền.');
        }

        // 6. Mark 'debited' durably before mail insertion
        try {
            $db->prepare(kp_combo_sql("UPDATE kp_combo_orders SET status = 'debited' WHERE id = ? AND status = 'prepared'"))
                ->execute([$orderId]);
        } catch (Throwable $e) {
            if (function_exists('kp_log')) {
                kp_log('combo mark debited failed after MyISAM debit order=' . $orderId, $e);
            }
            try {
                $db->prepare(kp_combo_sql("UPDATE kp_combo_orders SET status = 'needs_review', error_note = ? WHERE id = ? AND status = 'prepared'"))
                    ->execute(['Đã trừ VNĐ nhưng lỗi cập nhật trạng thái đơn trước khi gửi thư.', $orderId]);
                if (function_exists('kp_admin_notify')) {
                    kp_admin_notify(
                        'Đơn Shop Combo #' . $orderId . ' cần đối soát',
                        'Tài khoản ' . $acc['username'] . ' đã trừ ' . number_format($actualPrice, 0, ',', '.') . 'đ nhưng lỗi cập nhật trạng thái trước khi gửi thư.',
                        'payment',
                        '/quan-tri/shop-combo'
                    );
                }
            } catch (Throwable $ignored) {
            }
            return [
                'order_id' => $orderId,
                'status' => 'needs_review',
                'mail_ids' => [],
                'price_vnd' => $actualPrice,
                'char_name' => $charName,
                'package_title' => $pkgTitle,
                'replayed' => false,
            ];
        }

        // 7. InnoDB Tx #2: deliver all mail batches into kpah_mail + mark 'delivered' atomically
        $mailIds = [];
        try {
            $db->beginTransaction();
            $totalBatches = count($mailBatches);
            foreach ($mailBatches as $idx => $batch) {
                $suffix = $totalBatches > 1 ? (' (' . ($idx + 1) . '/' . $totalBatches . ')') : '';
                $mailTitle = kp_mailbox_clean_text('Shop Combo: ' . $pkgTitle, 60 - strlen($suffix)) . $suffix;
                $mailBody = kp_mailbox_clean_text(
                    'Cảm ơn bạn đã mua "' . $pkgTitle . '" (Đơn #' . $orderId . ', ' . number_format($actualPrice, 0, ',', '.') . 'đ).'
                    . ($totalBatches > 1 ? ' Gói quà được chia thành ' . $totalBatches . ' thư.' : '')
                    . ' Chúc bạn chơi game vui vẻ!',
                    400
                );
                // Paid items never expire in mailbox (expireDays = 0).
                $mailIds[] = kp_mailbox_insert_for_char(
                    $db,
                    KP_MAIL_TYPE_SYSTEM,
                    'Shop Combo',
                    $charId,
                    $charName,
                    $mailTitle,
                    $mailBody,
                    $batch,
                    0
                );
            }
            $mailIdsStr = implode(',', $mailIds);
            $db->prepare(kp_combo_sql(
                "UPDATE kp_combo_orders
                 SET status = 'delivered', mail_ids = ?, completed_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'debited'"
            ))->execute([$mailIdsStr, $orderId]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (function_exists('kp_log')) {
                kp_log('combo mail delivery failed after debit order=' . $orderId, $e);
            }
            try {
                $db->prepare(kp_combo_sql("UPDATE kp_combo_orders SET status = 'needs_review', error_note = ? WHERE id = ? AND status = 'debited'"))
                    ->execute(['Đã trừ VNĐ nhưng chưa gửi được thư kpah_mail. Cần admin gửi bù.', $orderId]);
                if (function_exists('kp_admin_notify')) {
                    kp_admin_notify(
                        'Đơn Shop Combo #' . $orderId . ' cần đối soát',
                        'Tài khoản ' . $acc['username'] . ' đã trừ ' . number_format($actualPrice, 0, ',', '.') . 'đ nhưng lỗi gửi hòm thư.',
                        'payment',
                        '/quan-tri/shop-combo'
                    );
                }
            } catch (Throwable $ignored) {
            }
            return [
                'order_id' => $orderId,
                'status' => 'needs_review',
                'mail_ids' => [],
                'price_vnd' => $actualPrice,
                'char_name' => $charName,
                'package_title' => $pkgTitle,
                'replayed' => false,
            ];
        }

        // Best-effort player inbox receipt on web (/thong-bao)
        try {
            if (function_exists('kp_center_notify')) {
                kp_center_notify(
                    $userId,
                    'Mua thành công: ' . kp_mailbox_clean_text($pkgTitle, 80),
                    'Đã trừ ' . number_format($actualPrice, 0, ',', '.') . 'đ và gửi quà về Hòm thư nhân vật ' . $charName . ' (gõ /thu trong game để nhận).',
                    'gift',
                    '/hom-thu'
                );
            }
        } catch (Throwable $ignored) {
        }

        return [
            'order_id' => $orderId,
            'status' => 'delivered',
            'mail_ids' => $mailIds,
            'price_vnd' => $actualPrice,
            'char_name' => $charName,
            'package_title' => $pkgTitle,
            'replayed' => false,
        ];
    });
}

/**
 * Admin-only manual delivery retry for an order whose VND was already debited
 * but kpah_mail insertion failed (status IN ('debited','needs_review') AND mail_ids = '').
 */
function kp_combo_admin_retry_delivery(PDO $db, int $orderId): array
{
    if ($orderId < 1) {
        throw new InvalidArgumentException('Mã đơn combo không hợp lệ.');
    }
    kp_combo_ensure_tables($db);
    kp_mailbox_ensure_tables($db);

    $isSqlite = kp_mailbox_is_sqlite($db);
    $lockClause = $isSqlite ? '' : ' FOR UPDATE';
    $catalog = kp_combo_catalog($db);

    $db->beginTransaction();
    try {
        $st = $db->prepare(kp_combo_sql('SELECT * FROM kp_combo_orders WHERE id = ? LIMIT 1' . $lockClause));
        $st->execute([$orderId]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new RuntimeException('Không tìm thấy đơn combo #' . $orderId . '.');
        }
        if (!in_array((string) $order['status'], ['debited', 'needs_review'], true)) {
            throw new RuntimeException('Đơn #' . $orderId . ' không ở trạng thái cần gửi bù (' . $order['status'] . ').');
        }
        if (trim((string) ($order['mail_ids'] ?? '')) !== '') {
            throw new RuntimeException('Đơn #' . $orderId . ' đã có mã thư (' . $order['mail_ids'] . '), không gửi trùng.');
        }

        // Verify account & recipient character are still valid/unbanned and no prior mail already exists for this order.
        $accChk = $db->prepare('SELECT id FROM team_user WHERE id = ? AND ban = 0 LIMIT 1');
        $accChk->execute([(int) $order['user_id']]);
        if (!$accChk->fetchColumn()) {
            throw new RuntimeException('Tài khoản #' . (int) $order['user_id'] . ' không tồn tại hoặc đang bị khóa, không gửi bù quà.');
        }
        $charChk = $db->prepare('SELECT id, charname FROM tob_char WHERE id = ? AND userId = ? AND del = 1 AND ban = 0 LIMIT 1');
        $charChk->execute([(int) $order['char_id'], (int) $order['user_id']]);
        if (!$charChk->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Nhân vật nhận quà #' . (int) $order['char_id'] . ' không còn hợp lệ hoặc đang bị khóa.');
        }
        $dupMail = $db->prepare("SELECT id FROM kpah_mail WHERE recipient_char_id = ? AND sender_name = 'Shop Combo' AND (body LIKE ? OR body LIKE ?) LIMIT 1");
        $dupMail->execute([(int) $order['char_id'], '%(Đơn #' . $orderId . ',%', '%Shop Combo #' . $orderId . ' (%']);
        $existingMailId = $dupMail->fetchColumn();
        if ($existingMailId !== false) {
            throw new RuntimeException('Đã tìm thấy thư #' . (int) $existingMailId . ' trong kpah_mail cho đơn #' . $orderId . '. Không gửi trùng.');
        }

        $snap = json_decode((string) ($order['rewards_snapshot'] ?? '{}'), true);
        if (!is_array($snap)) {
            throw new RuntimeException('Snapshot phần thưởng của đơn #' . $orderId . ' bị lỗi.');
        }
        $rewards = kp_combo_validate_rewards($snap['rewards'] ?? [], $catalog);
        $mailBatches = kp_combo_build_mails(
            (int) ($snap['xu'] ?? 0),
            (int) ($snap['luong'] ?? 0),
            (int) ($snap['luong_lock'] ?? 0),
            $rewards
        );
        kp_combo_assert_mail_attr_support($db, $mailBatches);

        $mailIds = [];
        $totalBatches = count($mailBatches);
        $pkgTitle = (string) $order['package_title'];
        foreach ($mailBatches as $idx => $batch) {
            $suffix = $totalBatches > 1 ? (' (' . ($idx + 1) . '/' . $totalBatches . ')') : '';
            $mailTitle = kp_mailbox_clean_text('Shop Combo: ' . $pkgTitle, 60 - strlen($suffix)) . $suffix;
            $mailBody = kp_mailbox_clean_text(
                'Quà đơn Shop Combo #' . $orderId . ' ("' . $pkgTitle . '") đã được quản trị viên gửi bù vào hòm thư.',
                400
            );
            $mailIds[] = kp_mailbox_insert_for_char(
                $db,
                KP_MAIL_TYPE_SYSTEM,
                'Shop Combo',
                (int) $order['char_id'],
                (string) $order['char_name'],
                $mailTitle,
                $mailBody,
                $batch,
                0
            );
        }

        $updOrd = $db->prepare(kp_combo_sql(
            "UPDATE kp_combo_orders
             SET status = 'delivered', mail_ids = ?, error_note = '', completed_at = CURRENT_TIMESTAMP
             WHERE id = ? AND mail_ids = ''"
        ));
        $updOrd->execute([implode(',', $mailIds), $orderId]);
        if ($updOrd->rowCount() !== 1) {
            throw new RuntimeException('Đơn #' . $orderId . ' vừa được xử lý đồng thời. Hủy gửi bù để tránh trùng thư.');
        }
        $db->commit();
        return ['order_id' => $orderId, 'mail_ids' => $mailIds];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * List recent combo orders (for a single player or all players in admin),
 * enriched with real-time in-game claim status from kpah_mail.is_claimed.
 */
function kp_combo_list_orders(PDO $db, ?int $userId = null, int $limit = 50): array
{
    kp_combo_ensure_tables($db);
    $limit = max(1, min(150, $limit));
    if ($userId !== null) {
        $st = $db->prepare(kp_combo_sql("SELECT * FROM kp_combo_orders WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}"));
        $st->execute([$userId]);
    } else {
        $st = $db->query(kp_combo_sql("SELECT * FROM kp_combo_orders ORDER BY id DESC LIMIT {$limit}"));
    }
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$orders) {
        return [];
    }

    // Batch-fetch in-game claim statuses from kpah_mail.
    $allMailIds = [];
    foreach ($orders as $o) {
        foreach (explode(',', (string) ($o['mail_ids'] ?? '')) as $mid) {
            $mid = (int) trim($mid);
            if ($mid > 0) {
                $allMailIds[$mid] = true;
            }
        }
    }
    $mailState = [];
    if ($allMailIds) {
        try {
            $ids = array_keys($allMailIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $mst = $db->prepare("SELECT id, is_claimed FROM kpah_mail WHERE id IN ({$ph})");
            $mst->execute($ids);
            foreach ($mst->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                $mailState[(int) $mr['id']] = (int) $mr['is_claimed'];
            }
        } catch (Throwable $e) {
        }
    }

    foreach ($orders as &$o) {
        $mids = array_values(array_filter(array_map('intval', explode(',', (string) ($o['mail_ids'] ?? ''))), static fn($v) => $v > 0));
        $o['mail_id_list'] = $mids;
        $claimed = 0;
        $found = 0;
        foreach ($mids as $mid) {
            if (isset($mailState[$mid])) {
                $found++;
                if ($mailState[$mid] === 1) {
                    $claimed++;
                }
            }
        }
        if ($o['status'] === 'delivered' && $found > 0) {
            $o['claim_state'] = ($claimed === $found) ? 'claimed' : ($claimed > 0 ? 'partial' : 'unclaimed');
        } else {
            $o['claim_state'] = 'unknown';
        }
    }
    unset($o);
    return $orders;
}
