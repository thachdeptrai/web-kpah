<?php
/**
 * Point Shop Auto-Mailbox Reward Delivery ("Đổi Point -> Tự duyệt & gửi Hòm thư").
 *
 * Stores structured in-game mailbox payloads for Point Shop items in kpah_points,
 * validates Admin inputs against the real game catalog, and converts payloads
 * into kp_mailbox_insert_for_char() attachments inside kp_points_redeem().
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }
require_once __DIR__ . '/mailbox.php';
require_once __DIR__ . '/points_storage.php';
require_once __DIR__ . '/points_reward_display.php';

function kp_points_mailbox_kinds(): array
{
    return [
        'item' => 'Trang bị (data_item)',
        'potion' => 'Vật phẩm / Potion (data_potion)',
        'gem' => 'Ngọc / Nguyên liệu (GemTemplate)',
        'xu' => 'Xu (tiền game)',
        'luong' => 'Lượng mở',
        'luong_lock' => 'Lượng khóa',
        'bundle' => 'Combo nhiều món / tiền tùy chỉnh',
    ];
}

function kp_points_mailbox_table_available(PDO $db): bool
{
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $schema = kp_points_schema_name();
            $prefix = $schema !== '' ? ('`' . $schema . '`.') : '';
            $st = $db->prepare("SELECT name FROM {$prefix}sqlite_master WHERE type = 'table' AND name = 'kp_points_reward_mail_payload' LIMIT 1");
            $st->execute();
            return $st->fetchColumn() !== false;
        }
        $st = $db->query(kp_points_sql("SHOW TABLES LIKE 'kp_points_reward_mail_payload'"));
        return $st !== false && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_points_mailbox_has_attr_column(PDO $db): bool
{
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $schema = kp_points_schema_name();
            $prefix = $schema !== '' ? ('`' . $schema . '`.') : '';
            $cols = $db->query("PRAGMA {$prefix}table_info('kp_points_reward_mail_payload')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'item_attr') {
                    return true;
                }
            }
            return false;
        }
        $st = $db->query(kp_points_sql("SHOW COLUMNS FROM kp_points_reward_mail_payload LIKE 'item_attr'"));
        return $st !== false && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_points_mailbox_ensure_table(PDO $db): void
{
    static $readyKeys = [];
    $key = spl_object_id($db) . ':' . kp_points_schema_name();
    if (!empty($readyKeys[$key])) {
        return;
    }
    if (kp_points_mailbox_table_available($db)) {
        try {
            if (!kp_points_mailbox_has_attr_column($db)) {
                if (kp_mailbox_is_sqlite($db)) {
                    $db->exec(kp_points_sql("ALTER TABLE kp_points_reward_mail_payload ADD COLUMN item_attr TEXT NOT NULL DEFAULT ''"));
                } else {
                    $db->exec(kp_points_sql("ALTER TABLE kp_points_reward_mail_payload ADD COLUMN item_attr VARCHAR(255) NOT NULL DEFAULT '' AFTER expire_days"));
                }
            }
        } catch (Throwable $e) {
        }
        $readyKeys[$key] = true;
        return;
    }

    if (kp_mailbox_is_sqlite($db)) {
        $db->exec(kp_points_sql("CREATE TABLE IF NOT EXISTS kp_points_reward_mail_payload (
          reward_id INTEGER PRIMARY KEY,
          enabled INTEGER NOT NULL DEFAULT 1,
          reward_kind TEXT NOT NULL DEFAULT 'item',
          ref_id INTEGER NOT NULL DEFAULT -1,
          amount INTEGER NOT NULL DEFAULT 1,
          item_class INTEGER NOT NULL DEFAULT -1,
          is_locked INTEGER NOT NULL DEFAULT 0,
          expire_days INTEGER NOT NULL DEFAULT 0,
          item_attr TEXT NOT NULL DEFAULT '',
          attach_xu INTEGER NOT NULL DEFAULT 0,
          attach_luong INTEGER NOT NULL DEFAULT 0,
          attach_luong_lock INTEGER NOT NULL DEFAULT 0,
          extra_attachments TEXT NOT NULL DEFAULT '',
          mail_expire_days INTEGER NOT NULL DEFAULT 30,
          updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"));
        $readyKeys[$key] = true;
        return;
    }

    $db->exec(kp_points_sql("CREATE TABLE IF NOT EXISTS kp_points_reward_mail_payload (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"));
    $readyKeys[$key] = true;
}

/**
 * Decodes canonical item_attr spec string ("4-20;33-5") into [{id, param}, ...].
 *
 * @return array<int, array{id:int, param:int}>
 */
function kp_points_mailbox_decode_attr_pairs(string $attrSpec): array
{
    $attrSpec = trim($attrSpec);
    if ($attrSpec === '') {
        return [];
    }
    $pairs = [];
    foreach (preg_split('/[;,|]/', $attrSpec) ?: [] as $pair) {
        $pair = trim($pair);
        if ($pair === '') {
            continue;
        }
        $bits = preg_split('/[-=]/', $pair, 2);
        if (!is_array($bits) || count($bits) !== 2) {
            continue;
        }
        $aid = (int) trim($bits[0]);
        $val = (int) trim($bits[1]);
        if ($aid >= 0 && $aid <= 122 && $val > 0) {
            $pairs[] = ['id' => $aid, 'param' => $val];
        }
    }
    return $pairs;
}

/**
 * Validates JSON or spec string for equipment custom attributes against catalog attributes.
 *
 * @return array{item_attr:string, options:array<int,array{id:int,param:int}>, auto_option_lines:array<int,string>}
 */
function kp_points_mailbox_parse_item_options(string $raw, ?array $gameCatalog = null): array
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '[]' || $raw === 'null') {
        return ['item_attr' => '', 'options' => [], 'auto_option_lines' => []];
    }

    $pairs = [];
    if ($raw[0] === '[') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Dữ liệu Options trang bị (JSON) không hợp lệ.');
        }
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Mỗi Option trang bị phải là cặp id/param hợp lệ.');
            }
            $aid = filter_var($entry['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 122]]);
            $val = filter_var($entry['param'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 32767]]);
            if ($aid === false || $val === false) {
                throw new RuntimeException('ID hoặc giá trị Option trang bị không hợp lệ.');
            }
            $pairs[] = ['id' => (int) $aid, 'param' => (int) $val];
        }
    } else {
        $cleanSpec = kp_mailbox_clean_attr_spec($raw);
        $pairs = kp_points_mailbox_decode_attr_pairs($cleanSpec);
    }

    if (!$pairs) {
        return ['item_attr' => '', 'options' => [], 'auto_option_lines' => []];
    }

    $attrs = $gameCatalog['attributes'] ?? [];
    $seen = [];
    $normalized = [];
    $specParts = [];
    foreach ($pairs as $p) {
        $aid = (int) $p['id'];
        $val = (int) $p['param'];
        if (isset($seen[$aid])) {
            throw new RuntimeException('Option #' . $aid . ' bị trùng lặp trên cùng 1 trang bị.');
        }
        $seen[$aid] = true;
        if (!empty($attrs)) {
            $meta = $attrs[$aid] ?? null;
            if (!$meta) {
                throw new RuntimeException('Option ID #' . $aid . ' không tồn tại hoặc không hỗ trợ trong data_attribute.');
            }
            $min = max(1, (int) ($meta['min'] ?? 1));
            $max = max($min, (int) ($meta['max'] ?? 32767));
            if ($val < $min || $val > $max) {
                throw new RuntimeException('Option #' . $aid . ' (' . $meta['name'] . ') chỉ nhận giá trị từ ' . $min . ' đến ' . $max . '.');
            }
        }
        $normalized[] = ['id' => $aid, 'param' => $val];
        $specParts[] = $aid . '-' . $val;
        if (count($normalized) > 12) {
            throw new RuntimeException('Mỗi trang bị chỉ hỗ trợ tối đa 12 options.');
        }
    }

    $spec = implode(';', $specParts);
    if (strlen($spec) > 255) {
        throw new RuntimeException('Chuỗi Options trang bị vượt quá 255 ký tự.');
    }

    $labels = kp_mailbox_format_attr_labels($spec, $gameCatalog ?? []);
    return [
        'item_attr' => $spec,
        'options' => $normalized,
        'auto_option_lines' => $labels,
    ];
}

/**
 * Validates and normalizes Admin submission for Point reward delivery mode & mailbox payload.
 */
function kp_points_mailbox_payload_input(array $post, ?array $gameCatalog = null): array
{
    $mode = (string) ($post['delivery_mode'] ?? 'manual');
    if (!in_array($mode, ['manual', 'mailbox'], true)) {
        throw new RuntimeException('Hình thức giao quà không hợp lệ.');
    }
    if ($mode !== 'mailbox') {
        return [
            'enabled' => 0,
            'reward_kind' => 'item',
            'ref_id' => -1,
            'amount' => 1,
            'item_class' => -1,
            'is_locked' => 0,
            'expire_days' => 0,
            'item_attr' => '',
            'attach_xu' => 0,
            'attach_luong' => 0,
            'attach_luong_lock' => 0,
            'extra_attachments' => '',
            'mail_expire_days' => 30,
            'auto_icon_id' => null,
            'auto_item_id' => null,
            'auto_option_lines' => '',
            'resolved_icon' => '',
        ];
    }

    if ((string) ($post['item_source'] ?? 'data_item') === 'data_shop') {
        throw new RuntimeException('Data Shop (data_shop) chưa hỗ trợ gửi tự động về Hòm thư game; hãy chọn Trang bị (data_item) / Potion / Ngọc / Xu / Lượng, hoặc chuyển sang Duyệt thủ công.');
    }

    $kind = (string) ($post['mail_reward_kind'] ?? 'item');
    if (!array_key_exists($kind, kp_points_mailbox_kinds())) {
        throw new RuntimeException('Loại quà gửi Hòm thư không hợp lệ.');
    }

    $amount = $kind === 'bundle'
        ? 1
        : filter_var($post['mail_amount'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000000000]]);
    if ($amount === false) {
        throw new RuntimeException('Số lượng vật phẩm / tiền tệ phải là số nguyên dương.');
    }
    if ($kind === 'item' && $amount > 10) {
        throw new RuntimeException('Mỗi lượt đổi Trang bị chỉ hỗ trợ tối đa 10 món trong 1 thư.');
    }

    $refId = -1;
    $autoIconId = null;
    $autoItemId = null;
    $resolvedIcon = '';
    if (in_array($kind, ['potion', 'gem', 'item'], true)) {
        $refId = filter_var($post['mail_ref_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999]]);
        if ($refId === false) {
            throw new RuntimeException('Vui lòng nhập hoặc chọn ID Vật phẩm / Ngọc / Trang bị gửi Hòm thư.');
        }
        if ($kind === 'potion') {
            $p = $gameCatalog['potions'][$refId] ?? null;
            if (!$p && !empty($gameCatalog['potions'])) {
                throw new RuntimeException('Potion ID #' . $refId . ' không tồn tại trong data_potion.');
            }
            $resolvedIcon = (string) ($p['icon'] ?? '');
        } elseif ($kind === 'gem') {
            $g = $gameCatalog['gems'][$refId] ?? null;
            if (!$g && !empty($gameCatalog['gems'])) {
                throw new RuntimeException('Ngọc ID #' . $refId . ' không tồn tại trong GemTemplate.');
            }
            $resolvedIcon = (string) ($g['icon'] ?? '');
        } elseif ($kind === 'item') {
            $it = $gameCatalog['items'][$refId] ?? null;
            if (!$it && !empty($gameCatalog['items'])) {
                throw new RuntimeException('Trang bị ID #' . $refId . ' không tồn tại trong data_item.');
            }
            $autoItemId = (int) $refId;
            if ($it && isset($it['icon_id'])) {
                $autoIconId = (int) $it['icon_id'];
            }
            $resolvedIcon = (string) ($it['icon'] ?? '');
        }
    }

    $itemClass = filter_var($post['mail_item_class'] ?? -1, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1, 'max_range' => 5]]);
    if ($itemClass === false) {
        throw new RuntimeException('Hệ phái trang bị gửi Hòm thư không hợp lệ.');
    }
    $isLocked = !empty($post['mail_is_locked']) ? 1 : 0;
    $expireDays = filter_var($post['mail_expire_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    $mailExpireDays = filter_var($post['mail_box_expire_days'] ?? 30, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($expireDays === false || $mailExpireDays === false) {
        throw new RuntimeException('Thời hạn sử dụng hoặc hạn thư không hợp lệ.');
    }

    $itemAttr = '';
    $autoOptionLines = '';
    if ($kind === 'item') {
        $rawOpts = trim((string) ($post['mail_item_options'] ?? ''));
        if ($rawOpts === '' || $rawOpts === '[]') {
            $rawOpts = trim((string) ($post['mail_item_attr'] ?? ''));
        }
        $parsedOpts = kp_points_mailbox_parse_item_options($rawOpts, $gameCatalog);
        $itemAttr = $parsedOpts['item_attr'];
        $autoOptionLines = implode("\n", $parsedOpts['auto_option_lines']);
    }

    $parseOptionalInt = static function ($val, string $label): int {
        $raw = trim((string) ($val ?? ''));
        if ($raw === '') return 0;
        $n = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2000000000]]);
        if ($n === false) {
            throw new RuntimeException($label . ' phải là số nguyên >= 0.');
        }
        return (int) $n;
    };

    $attachXu = $parseOptionalInt($post['mail_attach_xu'] ?? '0', 'Xu đính kèm thêm');
    $attachLuong = $parseOptionalInt($post['mail_attach_luong'] ?? '0', 'Lượng mở đính kèm thêm');
    $attachLuongLock = $parseOptionalInt($post['mail_attach_luong_lock'] ?? '0', 'Lượng khóa đính kèm thêm');

    $extraRaw = trim((string) ($post['mail_extra_attachments'] ?? ''));
    $extraCanonical = $extraRaw !== '' ? kp_mailbox_encode_extra(kp_mailbox_parse_extra_strict($extraRaw)) : '';
    if (strlen($extraCanonical) > 1000) {
        throw new RuntimeException('Chuỗi vật phẩm đính kèm thêm vượt quá 1.000 ký tự.');
    }

    $payload = [
        'enabled' => 1,
        'reward_kind' => $kind,
        'ref_id' => (int) $refId,
        'amount' => (int) $amount,
        'item_class' => (int) $itemClass,
        'is_locked' => $isLocked,
        'expire_days' => (int) $expireDays,
        'item_attr' => $itemAttr,
        'attach_xu' => $attachXu,
        'attach_luong' => $attachLuong,
        'attach_luong_lock' => $attachLuongLock,
        'extra_attachments' => $extraCanonical,
        'mail_expire_days' => (int) $mailExpireDays,
        'auto_icon_id' => $autoIconId,
        'auto_item_id' => $autoItemId,
        'auto_option_lines' => $autoOptionLines,
        'resolved_icon' => $resolvedIcon,
    ];

    $built = kp_points_mailbox_to_mail_reward($payload);
    if (!kp_mailbox_reward_has_attachments($built)) {
        throw new RuntimeException('Quà gửi tự động qua Hòm thư phải có ít nhất 1 vật phẩm, Xu hoặc Lượng.');
    }
    return $payload;
}

function kp_points_mailbox_save(PDO $db, int $rewardId, array $payload): void
{
    if ($rewardId < 1) {
        throw new InvalidArgumentException('Mã quà không hợp lệ.');
    }
    $hasAttrCol = kp_points_mailbox_has_attr_column($db);
    $itemAttr = (string) ($payload['item_attr'] ?? '');
    if ($itemAttr !== '' && !$hasAttrCol) {
        kp_points_mailbox_ensure_table($db);
        $hasAttrCol = kp_points_mailbox_has_attr_column($db);
        if (!$hasAttrCol) {
            throw new RuntimeException('Database bảng kp_points_reward_mail_payload chưa có cột item_attr để lưu Options trang bị.');
        }
    }

    $params = [
        $rewardId,
        !empty($payload['enabled']) ? 1 : 0,
        (string) ($payload['reward_kind'] ?? 'item'),
        (int) ($payload['ref_id'] ?? -1),
        max(1, (int) ($payload['amount'] ?? 1)),
        (int) ($payload['item_class'] ?? -1),
        !empty($payload['is_locked']) ? 1 : 0,
        max(0, (int) ($payload['expire_days'] ?? 0)),
    ];
    if ($hasAttrCol) {
        $params[] = $itemAttr;
    }
    $params[] = max(0, (int) ($payload['attach_xu'] ?? 0));
    $params[] = max(0, (int) ($payload['attach_luong'] ?? 0));
    $params[] = max(0, (int) ($payload['attach_luong_lock'] ?? 0));
    $params[] = (string) ($payload['extra_attachments'] ?? '');
    $params[] = max(0, (int) ($payload['mail_expire_days'] ?? 30));

    $attrColSql = $hasAttrCol ? ', item_attr' : '';
    $attrPhSql = $hasAttrCol ? ', ?' : '';
    if (kp_mailbox_is_sqlite($db)) {
        $attrUpd = $hasAttrCol ? ",\n                  item_attr = excluded.item_attr" : '';
        $sql = "INSERT INTO kp_points_reward_mail_payload (
                  reward_id, enabled, reward_kind, ref_id, amount, item_class, is_locked, expire_days{$attrColSql},
                  attach_xu, attach_luong, attach_luong_lock, extra_attachments, mail_expire_days
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?{$attrPhSql}, ?, ?, ?, ?, ?)
                ON CONFLICT(reward_id) DO UPDATE SET
                  enabled = excluded.enabled,
                  reward_kind = excluded.reward_kind,
                  ref_id = excluded.ref_id,
                  amount = excluded.amount,
                  item_class = excluded.item_class,
                  is_locked = excluded.is_locked,
                  expire_days = excluded.expire_days{$attrUpd},
                  attach_xu = excluded.attach_xu,
                  attach_luong = excluded.attach_luong,
                  attach_luong_lock = excluded.attach_luong_lock,
                  extra_attachments = excluded.extra_attachments,
                  mail_expire_days = excluded.mail_expire_days,
                  updated_at = CURRENT_TIMESTAMP";
    } else {
        $attrUpd = $hasAttrCol ? ",\n                  item_attr = VALUES(item_attr)" : '';
        $sql = "INSERT INTO kp_points_reward_mail_payload (
                  reward_id, enabled, reward_kind, ref_id, amount, item_class, is_locked, expire_days{$attrColSql},
                  attach_xu, attach_luong, attach_luong_lock, extra_attachments, mail_expire_days
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?{$attrPhSql}, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                  enabled = VALUES(enabled),
                  reward_kind = VALUES(reward_kind),
                  ref_id = VALUES(ref_id),
                  amount = VALUES(amount),
                  item_class = VALUES(item_class),
                  is_locked = VALUES(is_locked),
                  expire_days = VALUES(expire_days){$attrUpd},
                  attach_xu = VALUES(attach_xu),
                  attach_luong = VALUES(attach_luong),
                  attach_luong_lock = VALUES(attach_luong_lock),
                  extra_attachments = VALUES(extra_attachments),
                  mail_expire_days = VALUES(mail_expire_days)";
    }
    $db->prepare(kp_points_sql($sql))->execute($params);
}

function kp_points_mailbox_for_reward(PDO $db, int $rewardId): ?array
{
    if ($rewardId < 1 || !kp_points_mailbox_table_available($db)) {
        return null;
    }
    $st = $db->prepare(kp_points_sql('SELECT * FROM kp_points_reward_mail_payload WHERE reward_id = ? LIMIT 1'));
    $st->execute([$rewardId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int) ($row['enabled'] ?? 0) !== 1) {
        return null;
    }
    return $row;
}

function kp_points_mailbox_to_mail_reward(array $payload): array
{
    return kp_mailbox_build_reward_spec($payload);
}

/**
 * Batch loads configured auto-mailbox payloads + hydrated attachment preview chips for rewards.
 *
 * @return array<int, array<string, mixed>>
 */
function kp_points_mailbox_all(PDO $db, array $rewards, ?array $gameCatalog = null): array
{
    if (!$rewards || !kp_points_mailbox_table_available($db)) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', array_column($rewards, 'id')), static fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }
    $st = $db->prepare(kp_points_sql(
        'SELECT * FROM kp_points_reward_mail_payload WHERE enabled = 1 AND reward_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')'
    ));
    $st->execute($ids);
    $catalog = $gameCatalog ?? kp_game_reward_catalog($db);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $spec = kp_points_mailbox_to_mail_reward($row);
        $mailLike = [
            'attach_xu' => $spec['xu'],
            'attach_luong' => $spec['luong'],
            'attach_luong_lock' => $spec['luong_lock'],
            'attach_potion_id' => $spec['potion_id'],
            'attach_potion_qty' => $spec['potion_qty'],
            'attach_gem_id' => $spec['gem_id'],
            'attach_gem_qty' => $spec['gem_qty'],
            'attach_gem_lock' => !empty($spec['gem_lock']) ? 1 : 0,
            'attach_item_id' => $spec['item_id'],
            'attach_item_class' => $spec['item_class'],
            'attach_item_lock' => !empty($spec['item_lock']) ? 1 : 0,
            'attach_item_days' => $spec['item_days'],
            'attach_item_attr' => (string) ($spec['item_attr'] ?? ''),
            'extra_attachments' => $spec['extra_attachments'],
        ];
        $itemAttr = (string) ($row['item_attr'] ?? '');
        $row['item_attr'] = $itemAttr;
        $row['options_json'] = json_encode(
            kp_points_mailbox_decode_attr_pairs($itemAttr),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: '[]';
        $row['item_attr_labels'] = kp_mailbox_format_attr_labels($itemAttr, $catalog);
        $row['attachments'] = kp_mailbox_hydrate_attachments($mailLike, $catalog);
        $row['resolved_icon'] = kp_points_mailbox_catalog_icon($row, $catalog);
        $out[(int) $row['reward_id']] = $row;
    }
    return $out;
}

function kp_points_mailbox_catalog_icon(array $payload, array $catalog): string
{
    $kind = (string) ($payload['reward_kind'] ?? '');
    $ref = (int) ($payload['ref_id'] ?? -1);
    $url = '';
    if ($kind === 'potion' && isset($catalog['potions'][$ref])) {
        $url = (string) ($catalog['potions'][$ref]['icon'] ?? '');
    } elseif ($kind === 'gem' && isset($catalog['gems'][$ref])) {
        $url = (string) ($catalog['gems'][$ref]['icon'] ?? '');
    } elseif ($kind === 'item' && isset($catalog['items'][$ref])) {
        $url = (string) ($catalog['items'][$ref]['icon'] ?? '');
    }
    return preg_match('#^/res/(?:icon|images_potion|images_gem)/[0-9]+\.png$#D', $url) ? $url : '';
}

function kp_points_reward_resolved_icon(array $display, ?array $mailPayload, array $catalog): string
{
    $icon = kp_point_reward_icon($display);
    if ($icon !== '') {
        return $icon;
    }
    if ($mailPayload && !empty($mailPayload['enabled'])) {
        return kp_points_mailbox_catalog_icon($mailPayload, $catalog);
    }
    return '';
}

/**
 * Fetches concise summary of an already-committed redemption belonging to $userId.
 */
function kp_points_redemption_brief(PDO $db, int $redemptionId, int $userId): ?array
{
    if ($redemptionId < 1 || $userId < 1) {
        return null;
    }
    $st = $db->prepare(kp_points_sql('SELECT id, reward_title, points_cost, status, admin_note FROM kp_points_redemptions WHERE id = ? AND user_id = ? LIMIT 1'));
    $st->execute([$redemptionId, $userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $targets = kp_points_targets($db, [['id' => $redemptionId]]);
    $row['char_name'] = (string) ($targets[$redemptionId]['char_name'] ?? '');
    return $row;
}
