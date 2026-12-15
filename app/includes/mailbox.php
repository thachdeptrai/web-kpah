<?php
/**
 * Web Mailbox ("Hòm thư nhận quà") service shared with KPAHSERVER Java MailService.
 *
 * Security & data integrity rules:
 * - Reads/deletes on player routes are strictly scoped to characters owned by $_SESSION['kp_user_id']
 *   (tob_char.userId = team_user.id AND del = 1 AND ban = 0).
 * - Actual item/currency claiming MUST happen in-game ("Bản thân -> Khác -> Hòm thư" or /thu)
 *   because tob_char is MyISAM and Java server holds live online character inventory in memory.
 * - Unclaimed gift mails can NEVER be deleted from web or game.
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }

const KP_MAIL_TYPE_SYSTEM = 0;
const KP_MAIL_TYPE_ADMIN = 1;
const KP_MAIL_TYPE_GIFTCODE = 2;
const KP_MAIL_TYPE_LUCKY_WHEEL = 3;
const KP_MAIL_TYPE_EVENT = 4;
const KP_MAIL_TYPE_GLOBAL = 5;
const KP_MAIL_TYPE_POINTS = 6;

function kp_mailbox_source_label(int $type): string
{
    static $map = [
        KP_MAIL_TYPE_SYSTEM => 'Hệ thống',
        KP_MAIL_TYPE_ADMIN => 'Admin',
        KP_MAIL_TYPE_GIFTCODE => 'Giftcode',
        KP_MAIL_TYPE_LUCKY_WHEEL => 'Vòng quay',
        KP_MAIL_TYPE_EVENT => 'Sự kiện',
        KP_MAIL_TYPE_GLOBAL => 'Toàn Server',
        KP_MAIL_TYPE_POINTS => 'Đổi Point',
    ];
    return $map[$type] ?? 'Hệ thống';
}

function kp_mailbox_source_slug(int $type): string
{
    static $map = [
        KP_MAIL_TYPE_SYSTEM => 'system',
        KP_MAIL_TYPE_ADMIN => 'admin',
        KP_MAIL_TYPE_GIFTCODE => 'giftcode',
        KP_MAIL_TYPE_LUCKY_WHEEL => 'wheel',
        KP_MAIL_TYPE_EVENT => 'event',
        KP_MAIL_TYPE_GLOBAL => 'global',
        KP_MAIL_TYPE_POINTS => 'points',
    ];
    return $map[$type] ?? 'system';
}

function kp_mailbox_has_attach_sql(string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    return "({$p}attach_xu > 0 OR {$p}attach_luong > 0 OR {$p}attach_luong_lock > 0"
         . " OR ({$p}attach_potion_id >= 0 AND {$p}attach_potion_qty > 0)"
         . " OR ({$p}attach_gem_id >= 0 AND {$p}attach_gem_qty > 0)"
         . " OR {$p}attach_item_id >= 0"
         . " OR {$p}extra_attachments <> '')";
}

function kp_mailbox_is_sqlite(PDO $db): bool
{
    try {
        return strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    } catch (Throwable $e) {
        return false;
    }
}

function kp_mailbox_table_exists(PDO $db, string $table): bool
{
    if (!preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', $table)) {
        return false;
    }
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $st = $db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
            $st->execute([$table]);
            return $st->fetchColumn() !== false;
        }
        $st = $db->query("SHOW TABLES LIKE '" . $table . "'");
        return $st && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_mailbox_column_exists(PDO $db, string $table, string $column): bool
{
    if (!in_array($table, ['kpah_mail', 'kpah_mail_global'], true) || !preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', $column)) {
        return false;
    }
    try {
        if (kp_mailbox_is_sqlite($db)) {
            $cols = $db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $c) {
                if (($c['name'] ?? '') === $column) return true;
            }
            return false;
        }
        $st = $db->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $column . "'");
        return $st && $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function kp_mailbox_has_attr_column(PDO $db, string $table = 'kpah_mail'): bool
{
    static $cache = [];
    $key = spl_object_id($db) . ':' . $table;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    return $cache[$key] = kp_mailbox_column_exists($db, $table, 'attach_item_attr');
}

function kp_mailbox_ensure_tables(PDO $db): void
{
    static $readyIds = [];
    $cacheKey = spl_object_id($db);
    if (!empty($readyIds[$cacheKey])) return;

    $hasGlobal = kp_mailbox_table_exists($db, 'kpah_mail_global');
    $hasMail = kp_mailbox_table_exists($db, 'kpah_mail');

    if (kp_mailbox_is_sqlite($db)) {
        if (!$hasGlobal) {
            $db->exec("CREATE TABLE IF NOT EXISTS kpah_mail_global (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              mail_type INTEGER NOT NULL DEFAULT 5,
              sender_name TEXT NOT NULL DEFAULT 'Hệ thống',
              title TEXT NOT NULL,
              body TEXT NOT NULL,
              min_level INTEGER NOT NULL DEFAULT 0,
              attach_xu INTEGER NOT NULL DEFAULT 0,
              attach_luong INTEGER NOT NULL DEFAULT 0,
              attach_luong_lock INTEGER NOT NULL DEFAULT 0,
              attach_potion_id INTEGER NOT NULL DEFAULT -1,
              attach_potion_qty INTEGER NOT NULL DEFAULT 0,
              attach_gem_id INTEGER NOT NULL DEFAULT -1,
              attach_gem_qty INTEGER NOT NULL DEFAULT 0,
              attach_gem_lock INTEGER NOT NULL DEFAULT 0,
              attach_item_id INTEGER NOT NULL DEFAULT -1,
              attach_item_class INTEGER NOT NULL DEFAULT -1,
              attach_item_lock INTEGER NOT NULL DEFAULT 0,
              attach_item_days INTEGER NOT NULL DEFAULT 0,
              attach_item_attr TEXT NOT NULL DEFAULT '',
              extra_attachments TEXT NOT NULL DEFAULT '',
              active INTEGER NOT NULL DEFAULT 1,
              created_at INTEGER NOT NULL,
              expires_at INTEGER NOT NULL
            )");
        }
        if (!$hasMail) {
            $db->exec("CREATE TABLE IF NOT EXISTS kpah_mail (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              global_mail_id INTEGER NULL DEFAULT NULL,
              sender_char_id INTEGER NOT NULL DEFAULT 0,
              sender_name TEXT NOT NULL DEFAULT 'Hệ thống',
              recipient_char_id INTEGER NOT NULL,
              recipient_name TEXT NOT NULL,
              mail_type INTEGER NOT NULL DEFAULT 0,
              title TEXT NOT NULL,
              body TEXT NOT NULL,
              attach_xu INTEGER NOT NULL DEFAULT 0,
              attach_luong INTEGER NOT NULL DEFAULT 0,
              attach_luong_lock INTEGER NOT NULL DEFAULT 0,
              attach_potion_id INTEGER NOT NULL DEFAULT -1,
              attach_potion_qty INTEGER NOT NULL DEFAULT 0,
              attach_gem_id INTEGER NOT NULL DEFAULT -1,
              attach_gem_qty INTEGER NOT NULL DEFAULT 0,
              attach_gem_lock INTEGER NOT NULL DEFAULT 0,
              attach_item_id INTEGER NOT NULL DEFAULT -1,
              attach_item_class INTEGER NOT NULL DEFAULT -1,
              attach_item_lock INTEGER NOT NULL DEFAULT 0,
              attach_item_days INTEGER NOT NULL DEFAULT 0,
              attach_item_attr TEXT NOT NULL DEFAULT '',
              extra_attachments TEXT NOT NULL DEFAULT '',
              is_read INTEGER NOT NULL DEFAULT 0,
              is_claimed INTEGER NOT NULL DEFAULT 0,
              deleted_by_recipient INTEGER NOT NULL DEFAULT 0,
              created_at INTEGER NOT NULL,
              expires_at INTEGER NOT NULL,
              UNIQUE (global_mail_id, recipient_char_id)
            )");
        }
        foreach (['kpah_mail_global', 'kpah_mail'] as $tbl) {
            if (!kp_mailbox_column_exists($db, $tbl, 'attach_item_attr')) {
                $db->exec("ALTER TABLE {$tbl} ADD COLUMN attach_item_attr TEXT NOT NULL DEFAULT ''");
            }
        }
        $readyIds[$cacheKey] = true;
        return;
    }

    try {
        if (!$hasGlobal) {
            $db->exec("CREATE TABLE IF NOT EXISTS `kpah_mail_global` (
              `id` BIGINT NOT NULL AUTO_INCREMENT,
              `mail_type` TINYINT NOT NULL DEFAULT 5,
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        if (!$hasMail) {
            $db->exec("CREATE TABLE IF NOT EXISTS `kpah_mail` (
              `id` BIGINT NOT NULL AUTO_INCREMENT,
              `global_mail_id` BIGINT NULL DEFAULT NULL,
              `sender_char_id` INT NOT NULL DEFAULT 0,
              `sender_name` VARCHAR(64) NOT NULL DEFAULT 'Hệ thống',
              `recipient_char_id` INT NOT NULL,
              `recipient_name` VARCHAR(64) NOT NULL,
              `mail_type` TINYINT NOT NULL DEFAULT 0,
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    } catch (PDOException $e) {
        kp_log('kp_mailbox_ensure_tables ddl failed', $e);
        throw new RuntimeException('Bảng Hòm thư game (kpah_mail) chưa được khởi tạo hoặc tài khoản DB web chưa được cấp quyền trên bảng kpah_mail.');
    }
    foreach (['kpah_mail_global', 'kpah_mail'] as $tbl) {
        if (!kp_mailbox_column_exists($db, $tbl, 'attach_item_attr')) {
            try {
                $db->exec("ALTER TABLE `{$tbl}` ADD COLUMN `attach_item_attr` VARCHAR(255) NOT NULL DEFAULT '' AFTER `attach_item_days`");
            } catch (Throwable $ignored) {
                // Keep operational if web DB account has read/insert-only grants on kpah.*
            }
        }
    }
    $readyIds[$cacheKey] = true;
}

function kp_mailbox_now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}

function kp_mailbox_clean_text(string $raw, int $maxLen): string
{
    $clean = trim(str_replace(["\r", "\t", "\0"], [' ', ' ', ''], $raw));
    $clean = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $clean) ?? '';
    if (function_exists('mb_substr')) {
        return trim(mb_substr($clean, 0, $maxLen, 'UTF-8'));
    }
    return trim(substr($clean, 0, $maxLen * 3));
}

/**
 * Loads game item, potion, and gem lookup catalogs with authentic /res/ pixel icon URLs.
 */
function kp_game_reward_catalog(PDO $db): array
{
    static $cachedByDb = [];
    $cacheKey = spl_object_id($db);
    if (isset($cachedByDb[$cacheKey])) return $cachedByDb[$cacheKey];

    $gemsRaw = is_file(__DIR__ . '/gem_catalog.php') ? (require __DIR__ . '/gem_catalog.php') : [];
    $gems = [];
    foreach ($gemsRaw as $gid => $g) {
        $id = (int) $gid;
        $img = (int) ($g['img'] ?? 0);
        $rel = 'res/images_gem/' . $img . '.png';
        $gems[$id] = [
            'id' => $id,
            'name' => (string) ($g['name'] ?? ('Ngọc #' . $id)),
            'icon' => is_file(KP_ROOT . '/' . $rel) ? ('/' . $rel) : '',
        ];
    }

    $potions = [];
    try {
        $rows = $db->query('SELECT id, idImage, name, name2 FROM data_potion ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $img = (int) $r['idImage'];
            $nm = trim((string) ($r['name'] ?? ''));
            if ($nm === '') $nm = trim((string) ($r['name2'] ?? ''));
            if ($nm === '') $nm = 'Vật phẩm #' . $id;
            $rel = 'res/images_potion/' . $img . '.png';
            $potions[$id] = [
                'id' => $id,
                'name' => $nm,
                'icon' => is_file(KP_ROOT . '/' . $rel) ? ('/' . $rel) : '',
            ];
        }
    } catch (Throwable $e) {
        // Test/minimal DB schemas without data_potion still work cleanly.
    }

    $items = [];
    try {
        $rows = $db->query('SELECT id, name, type, level, gender, xstart FROM data_item ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $iconId = (int) $r['xstart'];
            $rel = 'res/icon/' . $iconId . '.png';
            $items[$id] = [
                'id' => $id,
                'name' => trim((string) ($r['name'] ?? '')) ?: ('Trang bị #' . $id),
                'level' => (int) ($r['level'] ?? 0),
                'type' => (int) ($r['type'] ?? 0),
                'icon_id' => $iconId,
                'icon' => is_file(KP_ROOT . '/' . $rel) ? ('/' . $rel) : '',
            ];
        }
    } catch (Throwable $e) {
    }

    $attributes = [];
    try {
        if (function_exists('kp_giftcode_option_storage') || is_file(__DIR__ . '/giftcodes.php')) {
            require_once __DIR__ . '/giftcodes.php';
        }
        $rows = $db->query('SELECT id, name, ispercent, decript FROM data_attribute ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $aid = (int) $r['id'];
            $isPct = ((int) ($r['ispercent'] ?? 0)) > 0;
            $storage = function_exists('kp_giftcode_option_storage') ? kp_giftcode_option_storage($aid, $isPct) : null;
            if ($storage === null) continue;
            $attributes[$aid] = [
                'id' => $aid,
                'name' => trim((string) ($r['name'] ?? '')) ?: ('Option #' . $aid),
                'percent' => $isPct,
                'description' => trim((string) ($r['decript'] ?? '')),
                'min' => 1,
                'max' => (int) $storage['max'],
                'display_multiplier' => ($aid === 33 || $aid === 34) ? 1000 : 1,
            ];
        }
    } catch (Throwable $e) {
    }

    $cachedByDb[$cacheKey] = ['potions' => $potions, 'gems' => $gems, 'items' => $items, 'attributes' => $attributes];
    return $cachedByDb[$cacheKey];
}

function kp_mailbox_clean_attr_spec(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $pairs = preg_split('/[;,|]/', $raw) ?: [];
    $clean = [];
    $seen = [];
    foreach ($pairs as $pair) {
        $pair = trim($pair);
        if ($pair === '') continue;
        $bits = preg_split('/[-=]/', $pair, 2);
        if (!is_array($bits) || count($bits) !== 2 || !preg_match('/^\d{1,3}$/D', trim($bits[0])) || !preg_match('/^[1-9]\d{0,5}$/D', trim($bits[1]))) {
            throw new InvalidArgumentException('Sai cú pháp chỉ số trang bị: ' . $pair);
        }
        $id = (int) trim($bits[0]);
        $val = (int) trim($bits[1]);
        if ($id < 0 || $id > 122 || isset($seen[$id])) {
            throw new InvalidArgumentException('ID chỉ số trang bị không hợp lệ hoặc bị lặp: #' . $id);
        }
        $seen[$id] = true;
        if (count($clean) >= 12) {
            throw new InvalidArgumentException('Mỗi trang bị hỗ trợ tối đa 12 chỉ số tùy chỉnh.');
        }
        $clean[] = $id . '-' . $val;
    }
    return implode(';', $clean);
}

function kp_mailbox_format_attr_labels(string $attrSpec, array $catalog): array
{
    $attrSpec = trim($attrSpec);
    if ($attrSpec === '') return [];
    $attrs = $catalog['attributes'] ?? [];
    $out = [];
    foreach (preg_split('/[;,|]/', $attrSpec) ?: [] as $pair) {
        $pair = trim($pair);
        if ($pair === '') continue;
        $bits = preg_split('/[-=]/', $pair, 2);
        if (!is_array($bits) || count($bits) !== 2) continue;
        $aid = (int) trim($bits[0]);
        $val = (int) trim($bits[1]);
        $meta = $attrs[$aid] ?? null;
        if ($meta) {
            $mult = (int) ($meta['display_multiplier'] ?? 1);
            $pct = !empty($meta['percent']) ? '%' : '';
            $out[] = '#' . $aid . ' ' . $meta['name'] . ' +' . number_format($val * $mult, 0, ',', '.') . $pct;
        } else {
            $out[] = 'Option #' . $aid . ' +' . number_format($val, 0, ',', '.');
        }
    }
    return $out;
}

/**
 * Strictly validates and parses extra_attachments string (same syntax as Java MailRecord).
 * Format: P:id:qty; G:id:qty[:lock01]; I:id[:class[:lock01[:days]]]
 */
function kp_mailbox_parse_extra_strict(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') return [];
    if (strlen($raw) > 1000) {
        throw new InvalidArgumentException('Chuỗi đính kèm thêm quá dài (tối đa 1000 ký tự).');
    }
    $parts = explode(';', $raw);
    $out = [];
    foreach ($parts as $part) {
        $token = trim($part);
        if ($token === '') continue;
        if (count($out) >= 15) {
            throw new InvalidArgumentException('Tối đa 15 vật phẩm đính kèm thêm trong 1 thư.');
        }
        $seg = array_map('trim', explode(':', $token));
        $kind = strtoupper($seg[0] ?? '');
        if ($kind === 'P') {
            if (count($seg) !== 3 || !preg_match('/^\d+$/D', $seg[1]) || !preg_match('/^[1-9]\d*$/D', $seg[2])) {
                throw new InvalidArgumentException('Sai cú pháp Potion (đúng: P:id:sl): ' . $token);
            }
            $out[] = ['kind' => 'P', 'id' => (int) $seg[1], 'qty' => (int) $seg[2], 'class' => -1, 'locked' => false, 'days' => 0];
        } elseif ($kind === 'G') {
            if ((count($seg) !== 3 && count($seg) !== 4) || !preg_match('/^\d+$/D', $seg[1]) || !preg_match('/^[1-9]\d*$/D', $seg[2])) {
                throw new InvalidArgumentException('Sai cú pháp Ngọc (đúng: G:id:sl[:khoa01]): ' . $token);
            }
            $locked = isset($seg[3]) && $seg[3] !== '0';
            $out[] = ['kind' => 'G', 'id' => (int) $seg[1], 'qty' => (int) $seg[2], 'class' => -1, 'locked' => $locked, 'days' => 0];
        } elseif ($kind === 'I') {
            if (count($seg) < 2 || count($seg) > 6 || !preg_match('/^\d+$/D', $seg[1])) {
                throw new InvalidArgumentException('Sai cú pháp Trang bị (đúng: I:id[:phai[:khoa01[:ngay[:attr]]]]): ' . $token);
            }
            $cls = isset($seg[2]) && preg_match('/^-?\d+$/D', $seg[2]) ? (int) $seg[2] : -1;
            $locked = isset($seg[3]) && $seg[3] !== '0';
            $days = isset($seg[4]) && preg_match('/^\d+$/D', $seg[4]) ? (int) $seg[4] : 0;
            $attrSpec = isset($seg[5]) ? kp_mailbox_clean_attr_spec($seg[5]) : '';
            $out[] = ['kind' => 'I', 'id' => (int) $seg[1], 'qty' => 1, 'class' => $cls, 'locked' => $locked, 'days' => $days, 'attr' => $attrSpec];
        } else {
            throw new InvalidArgumentException('Loại đính kèm không hỗ trợ (chỉ P, G, I): ' . $token);
        }
    }
    return $out;
}

function kp_mailbox_encode_extra(array $extras): string
{
    $chunks = [];
    foreach ($extras as $ex) {
        $k = $ex['kind'] ?? '';
        if ($k === 'P') {
            $chunks[] = 'P:' . (int) $ex['id'] . ':' . (int) $ex['qty'];
        } elseif ($k === 'G') {
            $chunks[] = 'G:' . (int) $ex['id'] . ':' . (int) $ex['qty'] . ':' . (!empty($ex['locked']) ? 1 : 0);
        } elseif ($k === 'I') {
            $base = 'I:' . (int) $ex['id'] . ':' . (int) ($ex['class'] ?? -1) . ':' . (!empty($ex['locked']) ? 1 : 0) . ':' . max(0, (int) ($ex['days'] ?? 0));
            $attr = trim((string) ($ex['attr'] ?? ''));
            if ($attr !== '') {
                $base .= ':' . str_replace(';', ',', $attr);
            }
            $chunks[] = $base;
        }
    }
    return implode(';', $chunks);
}

/**
 * Shared converter from Lucky Wheel prize / Point Shop mail payload into kp_mailbox_insert_for_char() fields.
 * Supports primary slot (xu, luong, luong_lock, potion, gem, item, or bundle) plus optional bonus currency/extras & item options.
 */
function kp_mailbox_build_reward_spec(array $spec): array
{
    $kind = (string) ($spec['reward_kind'] ?? '');
    $amt = max(1, (int) ($spec['amount'] ?? 1));
    $ref = (int) ($spec['ref_id'] ?? -1);
    $locked = !empty($spec['is_locked']);
    $days = max(0, (int) ($spec['expire_days'] ?? 0));
    $cls = (int) ($spec['item_class'] ?? -1);
    $rawAttr = (string) ($spec['item_attr'] ?? '');
    $cleanAttr = ($kind === 'item' && trim($rawAttr) !== '') ? kp_mailbox_clean_attr_spec($rawAttr) : '';

    $r = [
        'xu' => max(0, (int) ($spec['attach_xu'] ?? 0)),
        'luong' => max(0, (int) ($spec['attach_luong'] ?? 0)),
        'luong_lock' => max(0, (int) ($spec['attach_luong_lock'] ?? 0)),
        'potion_id' => -1, 'potion_qty' => 0,
        'gem_id' => -1, 'gem_qty' => 0, 'gem_lock' => false,
        'item_id' => -1, 'item_class' => -1, 'item_lock' => false, 'item_days' => 0, 'item_attr' => '',
        'extra_attachments' => '',
    ];

    $extras = [];
    $rawExtra = trim((string) ($spec['extra_attachments'] ?? ''));
    if ($rawExtra !== '') {
        $extras = kp_mailbox_parse_extra_strict($rawExtra);
    }

    if ($kind === 'xu') {
        $r['xu'] += $amt;
    } elseif ($kind === 'luong') {
        $r['luong'] += $amt;
    } elseif ($kind === 'luong_lock') {
        $r['luong_lock'] += $amt;
    } elseif ($kind === 'potion') {
        $r['potion_id'] = $ref;
        $r['potion_qty'] = $amt;
    } elseif ($kind === 'gem') {
        $r['gem_id'] = $ref;
        $r['gem_qty'] = $amt;
        $r['gem_lock'] = $locked;
    } elseif ($kind === 'item') {
        $r['item_id'] = $ref;
        $r['item_class'] = $cls;
        $r['item_lock'] = $locked;
        $r['item_days'] = $days;
        $r['item_attr'] = $cleanAttr;
        if ($amt > 1) {
            for ($i = 1; $i < min(10, $amt) && count($extras) < 15; $i++) {
                $extras[] = ['kind' => 'I', 'id' => $ref, 'qty' => 1, 'class' => $cls, 'locked' => $locked, 'days' => $days, 'attr' => $cleanAttr];
            }
        }
    }

    $r['extra_attachments'] = kp_mailbox_encode_extra(array_slice($extras, 0, 15));
    return $r;
}

function kp_mailbox_reward_has_attachments(array $reward): bool
{
    return ((int) ($reward['xu'] ?? 0)) > 0
        || ((int) ($reward['luong'] ?? 0)) > 0
        || ((int) ($reward['luong_lock'] ?? 0)) > 0
        || (((int) ($reward['potion_id'] ?? -1)) >= 0 && ((int) ($reward['potion_qty'] ?? 0)) > 0)
        || (((int) ($reward['gem_id'] ?? -1)) >= 0 && ((int) ($reward['gem_qty'] ?? 0)) > 0)
        || ((int) ($reward['item_id'] ?? -1)) >= 0
        || trim((string) ($reward['extra_attachments'] ?? '')) !== '';
}

function kp_mailbox_user_characters(PDO $db, int $userId): array
{
    if ($userId < 1) return [];
    $st = $db->prepare('SELECT id, charname, COALESCE(lastLv, 1) AS lv, `class` AS clazz
                        FROM tob_char
                        WHERE userId = ? AND del = 1 AND ban = 0
                        ORDER BY COALESCE(lastLv, 1) DESC, id ASC LIMIT 30');
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function kp_mailbox_sync_global_for_chars(PDO $db, array $chars): void
{
    if (!$chars) return;
    kp_mailbox_ensure_tables($db);
    $now = kp_mailbox_now_ms();
    $insertIgnore = kp_mailbox_is_sqlite($db) ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
    $sql = "{$insertIgnore} kpah_mail (
              global_mail_id, sender_char_id, sender_name, recipient_char_id, recipient_name,
              mail_type, title, body, attach_xu, attach_luong, attach_luong_lock,
              attach_potion_id, attach_potion_qty, attach_gem_id, attach_gem_qty, attach_gem_lock,
              attach_item_id, attach_item_class, attach_item_lock, attach_item_days, extra_attachments,
              is_read, is_claimed, deleted_by_recipient, created_at, expires_at
            )
            SELECT g.id, 0, g.sender_name, ?, ?, g.mail_type, g.title, g.body,
                   g.attach_xu, g.attach_luong, g.attach_luong_lock,
                   g.attach_potion_id, g.attach_potion_qty, g.attach_gem_id, g.attach_gem_qty, g.attach_gem_lock,
                   g.attach_item_id, g.attach_item_class, g.attach_item_lock, g.attach_item_days, g.extra_attachments,
                   0, 0, 0, g.created_at, g.expires_at
            FROM kpah_mail_global g
            WHERE g.active = 1 AND g.min_level <= ? AND (g.expires_at = 0 OR g.expires_at > ?)";
    $st = $db->prepare($sql);
    foreach ($chars as $c) {
        $cid = (int) ($c['id'] ?? 0);
        if ($cid < 1) continue;
        $st->execute([$cid, (string) ($c['charname'] ?? ''), max(0, (int) ($c['lv'] ?? 0)), $now]);
    }
}

function kp_mailbox_account_counts(PDO $db, int $userId): array
{
    $chars = kp_mailbox_user_characters($db, $userId);
    if (!$chars) return ['total' => 0, 'unread' => 0, 'unclaimed' => 0];
    kp_mailbox_sync_global_for_chars($db, $chars);
    $ids = array_map(static fn($c) => (int) $c['id'], $chars);
    $holders = implode(',', array_fill(0, count($ids), '?'));
    $now = kp_mailbox_now_ms();
    $hasAttach = kp_mailbox_has_attach_sql();
    $sql = "SELECT COUNT(*) AS total_cnt,
                   COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread_cnt,
                   COALESCE(SUM(CASE WHEN is_claimed = 0 AND {$hasAttach} THEN 1 ELSE 0 END), 0) AS gift_cnt
            FROM kpah_mail
            WHERE recipient_char_id IN ({$holders})
              AND deleted_by_recipient = 0
              AND (expires_at = 0 OR expires_at > ?)";
    $st = $db->prepare($sql);
    $st->execute(array_merge($ids, [$now]));
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'total' => (int) ($row['total_cnt'] ?? 0),
        'unread' => (int) ($row['unread_cnt'] ?? 0),
        'unclaimed' => (int) ($row['gift_cnt'] ?? 0),
    ];
}

function kp_mailbox_hydrate_attachments(array $mail, array $catalog): array
{
    $chips = [];
    $xu = (int) ($mail['attach_xu'] ?? 0);
    $luong = (int) ($mail['attach_luong'] ?? 0);
    $luongLock = (int) ($mail['attach_luong_lock'] ?? 0);
    if ($xu > 0) {
        $chips[] = ['kind' => 'xu', 'label' => number_format($xu, 0, ',', '.') . ' Xu', 'qty' => $xu, 'icon' => '', 'meta' => 'Tiền game'];
    }
    if ($luong > 0) {
        $chips[] = ['kind' => 'luong', 'label' => number_format($luong, 0, ',', '.') . ' Lượng', 'qty' => $luong, 'icon' => '', 'meta' => 'Lượng mở'];
    }
    if ($luongLock > 0) {
        $chips[] = ['kind' => 'luong_lock', 'label' => number_format($luongLock, 0, ',', '.') . ' Lượng khóa', 'qty' => $luongLock, 'icon' => '', 'meta' => 'Khóa'];
    }

    $addPotion = static function (int $pid, int $qty) use (&$chips, $catalog): void {
        if ($pid < 0 || $qty <= 0) return;
        $p = $catalog['potions'][$pid] ?? null;
        $name = $p['name'] ?? ('Vật phẩm #' . $pid);
        $chips[] = ['kind' => 'potion', 'label' => $qty . '× ' . $name, 'qty' => $qty, 'icon' => (string) ($p['icon'] ?? ''), 'meta' => 'Vật phẩm'];
    };
    $addGem = static function (int $gid, int $qty, bool $locked) use (&$chips, $catalog): void {
        if ($gid < 0 || $qty <= 0) return;
        $g = $catalog['gems'][$gid] ?? null;
        $name = $g['name'] ?? ('Ngọc #' . $gid);
        $chips[] = ['kind' => 'gem', 'label' => $qty . '× ' . $name, 'qty' => $qty, 'icon' => (string) ($g['icon'] ?? ''), 'meta' => $locked ? 'Ngọc · Khóa' : 'Ngọc'];
    };
    $addItem = static function (int $iid, int $cls, bool $locked, int $days, string $attrSpec = '') use (&$chips, $catalog): void {
        if ($iid < 0) return;
        $it = $catalog['items'][$iid] ?? null;
        $name = $it['name'] ?? ('Trang bị #' . $iid);
        $metaParts = [];
        if ($locked) $metaParts[] = 'Khóa';
        $metaParts[] = $days > 0 ? ($days . ' ngày') : 'Vĩnh viễn';
        $attrLabels = $attrSpec !== '' ? kp_mailbox_format_attr_labels($attrSpec, $catalog) : [];
        if ($attrLabels) {
            $metaParts[] = count($attrLabels) . ' option';
        }
        $chips[] = ['kind' => 'item', 'label' => '1× ' . $name, 'qty' => 1, 'icon' => (string) ($it['icon'] ?? ''), 'meta' => implode(' · ', $metaParts), 'attrs' => $attrLabels];
    };

    $addPotion((int) ($mail['attach_potion_id'] ?? -1), (int) ($mail['attach_potion_qty'] ?? 0));
    $addGem((int) ($mail['attach_gem_id'] ?? -1), (int) ($mail['attach_gem_qty'] ?? 0), !empty($mail['attach_gem_lock']));
    $addItem((int) ($mail['attach_item_id'] ?? -1), (int) ($mail['attach_item_class'] ?? -1), !empty($mail['attach_item_lock']), (int) ($mail['attach_item_days'] ?? 0), (string) ($mail['attach_item_attr'] ?? ''));

    $rawExtra = trim((string) ($mail['extra_attachments'] ?? ''));
    if ($rawExtra !== '') {
        try {
            foreach (kp_mailbox_parse_extra_strict($rawExtra) as $ex) {
                if ($ex['kind'] === 'P') $addPotion($ex['id'], $ex['qty']);
                elseif ($ex['kind'] === 'G') $addGem($ex['id'], $ex['qty'], $ex['locked']);
                elseif ($ex['kind'] === 'I') $addItem($ex['id'], $ex['class'], $ex['locked'], $ex['days'], (string) ($ex['attr'] ?? ''));
            }
        } catch (Throwable $e) {
        }
    }
    return $chips;
}

function kp_mailbox_list_for_user(PDO $db, int $userId, int $filterCharId = 0, string $statusFilter = 'all', int $limit = 60): array
{
    $chars = kp_mailbox_user_characters($db, $userId);
    if (!$chars) return ['chars' => [], 'mails' => []];
    kp_mailbox_sync_global_for_chars($db, $chars);

    $ownedIds = [];
    foreach ($chars as $c) $ownedIds[(int) $c['id']] = (string) $c['charname'];

    if ($filterCharId > 0 && isset($ownedIds[$filterCharId])) {
        $targetIds = [$filterCharId];
    } else {
        $targetIds = array_keys($ownedIds);
    }
    $holders = implode(',', array_fill(0, count($targetIds), '?'));
    $now = kp_mailbox_now_ms();
    $hasAttach = kp_mailbox_has_attach_sql();

    $whereStatus = '';
    if ($statusFilter === 'unclaimed') {
        $whereStatus = " AND is_claimed = 0 AND {$hasAttach}";
    } elseif ($statusFilter === 'claimed') {
        $whereStatus = " AND (is_claimed = 1 OR NOT {$hasAttach})";
    }

    $limit = max(1, min(120, $limit));
    $sql = "SELECT * FROM kpah_mail
            WHERE recipient_char_id IN ({$holders})
              AND deleted_by_recipient = 0
              AND (expires_at = 0 OR expires_at > ?)
              {$whereStatus}
            ORDER BY CASE WHEN is_claimed = 0 AND {$hasAttach} THEN 0 ELSE 1 END ASC, id DESC
            LIMIT {$limit}";
    $st = $db->prepare($sql);
    $st->execute(array_merge($targetIds, [$now]));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $catalog = kp_game_reward_catalog($db);
    foreach ($rows as &$r) {
        $r['attachments'] = kp_mailbox_hydrate_attachments($r, $catalog);
        $r['has_attachments'] = count($r['attachments']) > 0;
        $r['has_unclaimed'] = $r['has_attachments'] && (int) ($r['is_claimed'] ?? 0) === 0;
        $r['source_label'] = kp_mailbox_source_label((int) ($r['mail_type'] ?? 0));
        $r['source_slug'] = kp_mailbox_source_slug((int) ($r['mail_type'] ?? 0));
    }
    unset($r);
    return ['chars' => $chars, 'mails' => $rows];
}

function kp_mailbox_delete_claimed_one(PDO $db, int $userId, int $mailId): bool
{
    if ($userId < 1 || $mailId < 1) return false;
    $chars = kp_mailbox_user_characters($db, $userId);
    if (!$chars) return false;
    $ids = array_map(static fn($c) => (int) $c['id'], $chars);
    $holders = implode(',', array_fill(0, count($ids), '?'));
    $hasAttach = kp_mailbox_has_attach_sql();
    $sql = "UPDATE kpah_mail SET deleted_by_recipient = 1, is_read = 1
            WHERE id = ? AND recipient_char_id IN ({$holders})
              AND deleted_by_recipient = 0
              AND (is_claimed = 1 OR NOT {$hasAttach})";
    $st = $db->prepare($sql);
    $st->execute(array_merge([$mailId], $ids));
    return $st->rowCount() === 1;
}

function kp_mailbox_clean_claimed_all(PDO $db, int $userId, int $filterCharId = 0): int
{
    if ($userId < 1) return 0;
    $chars = kp_mailbox_user_characters($db, $userId);
    if (!$chars) return 0;
    $owned = [];
    foreach ($chars as $c) $owned[(int) $c['id']] = true;
    $ids = ($filterCharId > 0 && isset($owned[$filterCharId])) ? [$filterCharId] : array_keys($owned);
    $holders = implode(',', array_fill(0, count($ids), '?'));
    $hasAttach = kp_mailbox_has_attach_sql();
    $sql = "UPDATE kpah_mail SET deleted_by_recipient = 1, is_read = 1
            WHERE recipient_char_id IN ({$holders})
              AND deleted_by_recipient = 0
              AND (is_claimed = 1 OR NOT {$hasAttach})";
    $st = $db->prepare($sql);
    $st->execute($ids);
    return $st->rowCount();
}

/**
 * Inserts a reward/system mail directly into kpah_mail for a specific character ID.
 * Used by both Lucky Wheel (atomic inside transaction) and Web Admin Mailbox.
 */
function kp_mailbox_insert_for_char(
    PDO $db,
    int $mailType,
    string $senderName,
    int $recipientCharId,
    string $recipientName,
    string $title,
    string $body,
    array $reward,
    int $expireDays = 30
): int {
    kp_mailbox_ensure_tables($db);
    $cleanSender = kp_mailbox_clean_text($senderName, 50) ?: kp_mailbox_source_label($mailType);
    $cleanTitle = kp_mailbox_clean_text($title, 60);
    $cleanBody = kp_mailbox_clean_text($body, 400);
    if ($recipientCharId < 1 || $cleanTitle === '' || $cleanBody === '') {
        throw new InvalidArgumentException('Thiếu thông tin người nhận, tiêu đề hoặc nội dung thư.');
    }

    $extraRaw = trim((string) ($reward['extra_attachments'] ?? ''));
    if ($extraRaw !== '') {
        $extraRaw = kp_mailbox_encode_extra(kp_mailbox_parse_extra_strict($extraRaw));
    }

    $now = kp_mailbox_now_ms();
    $expiresAt = $expireDays > 0 ? ($now + $expireDays * 86400000) : 0;

    $potId = (int) ($reward['potion_id'] ?? -1);
    $potQty = (int) ($reward['potion_qty'] ?? 0);
    if ($potId < 0 || $potQty <= 0) { $potId = -1; $potQty = 0; }

    $gemId = (int) ($reward['gem_id'] ?? -1);
    $gemQty = (int) ($reward['gem_qty'] ?? 0);
    if ($gemId < 0 || $gemQty <= 0) { $gemId = -1; $gemQty = 0; }

    $itemId = (int) ($reward['item_id'] ?? -1);
    $itemClass = $itemId >= 0 ? (int) ($reward['item_class'] ?? -1) : -1;
    $itemAttr = $itemId >= 0 ? kp_mailbox_clean_attr_spec((string) ($reward['item_attr'] ?? '')) : '';
    $hasAttrCol = kp_mailbox_has_attr_column($db, 'kpah_mail');

    $cols = "global_mail_id, sender_char_id, sender_name, recipient_char_id, recipient_name,
              mail_type, title, body, attach_xu, attach_luong, attach_luong_lock,
              attach_potion_id, attach_potion_qty, attach_gem_id, attach_gem_qty, attach_gem_lock,
              attach_item_id, attach_item_class, attach_item_lock, attach_item_days, "
          . ($hasAttrCol ? "attach_item_attr, " : "")
          . "extra_attachments, is_read, is_claimed, deleted_by_recipient, created_at, expires_at";
    $vals = "NULL, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "
          . ($hasAttrCol ? "?, " : "")
          . "?, 0, 0, 0, ?, ?";

    $sql = "INSERT INTO kpah_mail ({$cols}) VALUES ({$vals})";
    $params = [
        $cleanSender,
        $recipientCharId,
        trim($recipientName),
        $mailType,
        $cleanTitle,
        $cleanBody,
        max(0, (int) ($reward['xu'] ?? 0)),
        max(0, (int) ($reward['luong'] ?? 0)),
        max(0, (int) ($reward['luong_lock'] ?? 0)),
        $potId,
        $potQty,
        $gemId,
        $gemQty,
        !empty($reward['gem_lock']) ? 1 : 0,
        $itemId,
        $itemClass,
        !empty($reward['item_lock']) ? 1 : 0,
        max(0, (int) ($reward['item_days'] ?? 0)),
    ];
    if ($hasAttrCol) {
        $params[] = $itemAttr;
    }
    $params[] = $extraRaw;
    $params[] = $now;
    $params[] = $expiresAt;
    $st = $db->prepare($sql);
    $st->execute($params);
    return (int) $db->lastInsertId();
}

function kp_mailbox_admin_send_by_name(
    PDO $db,
    int $mailType,
    string $senderName,
    string $targetCharName,
    string $title,
    string $body,
    array $reward,
    int $expireDays = 30
): array {
    $cleanTarget = kp_mailbox_clean_text($targetCharName, 40);
    if ($cleanTarget === '') {
        throw new InvalidArgumentException('Vui lòng nhập tên nhân vật nhận quà.');
    }
    $st = $db->prepare('SELECT id, charname, userId FROM tob_char WHERE LOWER(charname) = LOWER(?) AND del = 1 LIMIT 1');
    $st->execute([$cleanTarget]);
    $char = $st->fetch(PDO::FETCH_ASSOC);
    if (!$char) {
        throw new InvalidArgumentException('Không tìm thấy nhân vật "' . $cleanTarget . '" trong database.');
    }
    $mailId = kp_mailbox_insert_for_char(
        $db, $mailType, $senderName, (int) $char['id'], (string) $char['charname'],
        $title, $body, $reward, $expireDays
    );
    return ['mail_id' => $mailId, 'char_id' => (int) $char['id'], 'char_name' => (string) $char['charname'], 'user_id' => (int) ($char['userId'] ?? 0)];
}

function kp_mailbox_admin_send_global(
    PDO $db,
    int $mailType,
    string $senderName,
    string $title,
    string $body,
    int $minLevel,
    array $reward,
    int $expireDays = 30
): int {
    kp_mailbox_ensure_tables($db);
    $cleanSender = kp_mailbox_clean_text($senderName, 50) ?: kp_mailbox_source_label($mailType);
    $cleanTitle = kp_mailbox_clean_text($title, 60);
    $cleanBody = kp_mailbox_clean_text($body, 400);
    if ($cleanTitle === '' || $cleanBody === '') {
        throw new InvalidArgumentException('Tiêu đề và nội dung thư toàn server không được để trống.');
    }
    $extraRaw = trim((string) ($reward['extra_attachments'] ?? ''));
    if ($extraRaw !== '') {
        $extraRaw = kp_mailbox_encode_extra(kp_mailbox_parse_extra_strict($extraRaw));
    }

    $potId = (int) ($reward['potion_id'] ?? -1);
    $potQty = (int) ($reward['potion_qty'] ?? 0);
    if ($potId < 0 || $potQty <= 0) { $potId = -1; $potQty = 0; }

    $gemId = (int) ($reward['gem_id'] ?? -1);
    $gemQty = (int) ($reward['gem_qty'] ?? 0);
    if ($gemId < 0 || $gemQty <= 0) { $gemId = -1; $gemQty = 0; }

    $itemId = (int) ($reward['item_id'] ?? -1);
    $itemClass = $itemId >= 0 ? (int) ($reward['item_class'] ?? -1) : -1;
    $itemAttr = $itemId >= 0 ? kp_mailbox_clean_attr_spec((string) ($reward['item_attr'] ?? '')) : '';
    $hasAttrCol = kp_mailbox_has_attr_column($db, 'kpah_mail_global');

    $now = kp_mailbox_now_ms();
    $expiresAt = $expireDays > 0 ? ($now + $expireDays * 86400000) : 0;

    $cols = "mail_type, sender_name, title, body, min_level,
              attach_xu, attach_luong, attach_luong_lock,
              attach_potion_id, attach_potion_qty, attach_gem_id, attach_gem_qty, attach_gem_lock,
              attach_item_id, attach_item_class, attach_item_lock, attach_item_days, "
          . ($hasAttrCol ? "attach_item_attr, " : "")
          . "extra_attachments, active, created_at, expires_at";
    $vals = "?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "
          . ($hasAttrCol ? "?, " : "")
          . "?, 1, ?, ?";

    $sql = "INSERT INTO kpah_mail_global ({$cols}) VALUES ({$vals})";
    $params = [
        $mailType,
        $cleanSender,
        $cleanTitle,
        $cleanBody,
        max(0, $minLevel),
        max(0, (int) ($reward['xu'] ?? 0)),
        max(0, (int) ($reward['luong'] ?? 0)),
        max(0, (int) ($reward['luong_lock'] ?? 0)),
        $potId,
        $potQty,
        $gemId,
        $gemQty,
        !empty($reward['gem_lock']) ? 1 : 0,
        $itemId,
        $itemClass,
        !empty($reward['item_lock']) ? 1 : 0,
        max(0, (int) ($reward['item_days'] ?? 0)),
    ];
    if ($hasAttrCol) {
        $params[] = $itemAttr;
    }
    $params[] = $extraRaw;
    $params[] = $now;
    $params[] = $expiresAt;
    $st = $db->prepare($sql);
    $st->execute($params);
    return (int) $db->lastInsertId();
}
