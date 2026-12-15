<?php
/**
 * Isolated Combo Shop smoke & SQLite end-to-end integration tests.
 * Never touches live MariaDB, production player balances, or live kpah_mail.
 * Run: php tests/combo_shop_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));

function kp_config($key = null, $default = null)
{
    if ($key === 'points_db.name') return '';
    return $default;
}
function kp_log($msg, $e = null) {}

require_once KP_ROOT . '/app/includes/combo_shop.php';

function cb_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

// 1. Route & SQL schema qualification checks
$routes = require KP_ROOT . '/config/routes.php';
cb_ok(($routes['routes']['/shop-combo']['file'] ?? '') === 'app/pages/combo-shop.php', 'player /shop-combo route registered');
cb_ok(($routes['routes']['/shop-combo']['scope'] ?? '') === 'player', '/shop-combo uses player scope');
cb_ok(($routes['routes']['/quan-tri/shop-combo']['file'] ?? '') === 'app/admin/combo-shop.php', 'admin /quan-tri/shop-combo route registered');
cb_ok(($routes['routes']['/quan-tri/shop-combo']['scope'] ?? '') === 'admin', '/quan-tri/shop-combo uses admin scope');

$qualified = kp_combo_sql("SELECT * FROM kp_combo_packages WHERE title <> 'FROM kp_combo_orders'", 'kpah_points');
cb_ok(strpos($qualified, 'FROM `kpah_points`.`kp_combo_packages`') !== false, 'kp_combo_sql qualifies table name into kpah_points');
cb_ok(strpos($qualified, "'FROM kp_combo_orders'") !== false, 'kp_combo_sql never rewrites SQL string literals');
cb_ok(strpos(kp_combo_sql('INSERT INTO kp_combo_orders (id) VALUES (1)', 'kpah_points'), 'INTO `kpah_points`.`kp_combo_orders`') !== false, 'kp_combo_sql qualifies INSERT INTO');
cb_ok(strpos(kp_combo_sql('UPDATE kp_combo_packages SET stock = 1', 'kpah_points'), 'UPDATE `kpah_points`.`kp_combo_packages`') !== false, 'kp_combo_sql qualifies UPDATE');
cb_ok(strpos(kp_combo_sql('DELETE FROM kp_combo_packages WHERE id = 1', 'kpah_points'), 'FROM `kpah_points`.`kp_combo_packages`') !== false, 'kp_combo_sql qualifies DELETE FROM');
cb_ok(strpos(kp_combo_sql('CREATE TABLE IF NOT EXISTS kp_combo_orders (id INT)', 'kpah_points'), 'TABLE IF NOT EXISTS `kpah_points`.`kp_combo_orders`') !== false, 'kp_combo_sql qualifies CREATE TABLE IF NOT EXISTS');
cb_ok(strpos(kp_combo_sql("SHOW TABLES LIKE 'kp_combo_packages'", 'kpah_points'), "TABLE_SCHEMA='kpah_points'") !== false, 'kp_combo_sql rewrites SHOW TABLES LIKE to information_schema');
$threw = false;
try { kp_combo_sql('SELECT * FROM kp_combo_packages', 'kpah_points; DROP TABLE x'); } catch (InvalidArgumentException $e) { $threw = true; }
cb_ok($threw, 'kp_combo_sql rejects invalid schema name');

// Static audit: every SQL query referencing kp_combo_* in combo_shop.php must pass through kp_combo_sql()
$comboLibSrc = (string) file_get_contents(KP_ROOT . '/app/includes/combo_shop.php');
cb_ok(!preg_match('/->(?:query|prepare|exec)\s*\(\s*[\'"][^\'"]*kp_combo_(?:packages|orders)/i', $comboLibSrc), 'no direct unqualified kp_combo_* SQL call bypasses kp_combo_sql()');
$comboDdl = (string) file_get_contents(KP_ROOT . '/database/combo_shop.sql');
cb_ok(strpos($comboDdl, 'CREATE TABLE IF NOT EXISTS `kp_combo_packages`') !== false && strpos($comboDdl, 'CREATE TABLE IF NOT EXISTS `kp_combo_orders`') !== false && strpos($comboDdl, 'ENGINE=InnoDB') !== false, 'database/combo_shop.sql defines InnoDB tables');

// 2. % OFF pricing math (including 32-bit overflow safety)
cb_ok(kp_combo_final_price(200000, 50) === 100000, '50% OFF on 200.000 = 100.000');
cb_ok(kp_combo_final_price(100000, 0) === 100000, '0% OFF preserves original price');
cb_ok(kp_combo_final_price(100000, 95) === 5000, '95% OFF on 100.000 = 5.000');
cb_ok(kp_combo_final_price(1000000000, 33) === 670000000, 'overflow-safe math: 33% OFF on 1.000.000.000 = 670.000.000');
cb_ok(kp_combo_final_price(12345, 17) === intdiv(12345 * 83, 100), 'quotient/remainder split matches exact integer division on odd price');
cb_ok(kp_combo_final_price(1000000000, 95) === 50000000, '95% OFF on 1.000.000.000 = 50.000.000');
$threw = false;
try { kp_combo_final_price(100000, 96); } catch (InvalidArgumentException $e) { $threw = true; }
cb_ok($threw, 'discount > 95% rejected');
$threw = false;
try { kp_combo_final_price(500, 10); } catch (InvalidArgumentException $e) { $threw = true; }
cb_ok($threw, 'original price < 1000 rejected');

// 3. In-memory SQLite fixture matching team_user, tob_char, data_item, data_potion, data_attribute
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE team_user (id INTEGER PRIMARY KEY, username TEXT, ban INTEGER DEFAULT 0, vnd INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE tob_char (id INTEGER PRIMARY KEY, charname TEXT, userId INTEGER, lastLv INTEGER DEFAULT 50, class INTEGER DEFAULT 1, del INTEGER DEFAULT 1, ban INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE data_item (id INTEGER PRIMARY KEY, name TEXT, type INTEGER, level INTEGER, gender INTEGER, he INTEGER, durable INTEGER, xstart INTEGER, atb0 INTEGER DEFAULT 0, atb1 INTEGER DEFAULT 0, atb2 INTEGER DEFAULT 0, atb3 INTEGER DEFAULT 0, atb4 INTEGER DEFAULT 0, atb5 INTEGER DEFAULT 0, atb6 INTEGER DEFAULT 0, atb7 INTEGER DEFAULT 0, atb8 INTEGER DEFAULT 0, atb9 INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE data_potion (id INTEGER PRIMARY KEY, idImage INTEGER, name TEXT, name2 TEXT)");
$db->exec("CREATE TABLE data_attribute (id INTEGER PRIMARY KEY, name TEXT, ispercent INTEGER, decript TEXT)");

$db->exec("INSERT INTO team_user (id, username, ban, vnd) VALUES
    (1, 'buyer1', 0, 150000),
    (2, 'buyer2', 0, 200000),
    (3, 'buyer3', 0, 200000),
    (4, 'banned1', 1, 500000),
    (5, 'poor1', 0, 10000)");
$db->exec("INSERT INTO tob_char (id, charname, userId, lastLv, class, del, ban) VALUES
    (101, 'HeroOne', 1, 65, 0, 1, 0),
    (102, 'HeroTwo', 2, 70, 2, 1, 0),
    (103, 'HeroThree', 3, 55, 4, 1, 0),
    (104, 'HeroBanned', 4, 60, 1, 1, 0),
    (105, 'HeroPoor', 5, 40, 3, 1, 0)");
$db->exec("INSERT INTO data_item (id, name, type, level, gender, he, durable, xstart, atb0) VALUES
    (501, 'Kiếm Hắc Long', 3, 60, 0, 0, 100, 10, 120),
    (502, 'Áo Giáp Hoàng Kim', 0, 60, 0, 0, 100, 20, 80)");
$db->exec("INSERT INTO data_potion (id, idImage, name, name2) VALUES
    (14, 14, 'Hoa Tuyết', 'Vật phẩm sự kiện'),
    (25, 25, 'Bình Sinh Lực', 'Hồi HP')");
$db->exec("INSERT INTO data_attribute (id, name, ispercent, decript) VALUES
    (0, 'Tấn công', 0, 'Tăng sát thương'),
    (5, 'Chí mạng', 1, 'Tăng tỷ lệ chí mạng'),
    (10, 'Phòng thủ', 0, 'Tăng phòng thủ'),
    (33, 'Tăng HP', 0, 'Nhân 1000'),
    (43, 'Cộng kỹ năng 1', 0, 'Tối đa 15'),
    (123, 'Vượt giới hạn Java', 0, 'Server không hỗ trợ')");

kp_combo_ensure_tables($db);
kp_mailbox_ensure_tables($db);
$catalog = kp_combo_catalog($db);
cb_ok(isset($catalog['items'][501]) && isset($catalog['potions'][14]) && !empty($catalog['gems']), 'catalog loads items, potions, and gems');
cb_ok(isset($catalog['attributes'][0]) && !isset($catalog['attributes'][123]), 'catalog excludes unsupported attrId >= 123');

// 4. Reject data_shop & out-of-range options
$threw = false;
try {
    kp_combo_validate_rewards([['kind' => 'shop', 'id' => 1, 'qty' => 1]], $catalog);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
cb_ok($threw, 'data_shop kind explicitly rejected for mailbox combo');

$threw = false;
try {
    kp_combo_validate_rewards([['kind' => 'item', 'id' => 501, 'qty' => 1, 'options' => [['id' => 43, 'param' => 16]]]], $catalog);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
cb_ok($threw, 'option value exceeding GiftCode.java cap rejected');

// Fail closed when catalog tables are empty or data_attribute ID is missing
foreach ([
    ['item', [['kind' => 'item', 'id' => 501, 'qty' => 1]], ['items' => [], 'potions' => $catalog['potions'], 'gems' => $catalog['gems'], 'attributes' => $catalog['attributes']]],
    ['potion', [['kind' => 'potion', 'id' => 14, 'qty' => 1]], ['items' => $catalog['items'], 'potions' => [], 'gems' => $catalog['gems'], 'attributes' => $catalog['attributes']]],
    ['gem', [['kind' => 'gem', 'id' => 1, 'qty' => 1]], ['items' => $catalog['items'], 'potions' => $catalog['potions'], 'gems' => [], 'attributes' => $catalog['attributes']]],
    ['missing attr in options', [['kind' => 'item', 'id' => 501, 'qty' => 1, 'options' => [['id' => 99, 'param' => 10]]]], $catalog],
    ['missing attr in attr string', [['kind' => 'item', 'id' => 501, 'qty' => 1, 'attr' => '99-10']], $catalog],
] as $case) {
    $threw = false;
    try { kp_combo_validate_rewards($case[1], $case[2]); } catch (InvalidArgumentException $e) { $threw = true; }
    cb_ok($threw, 'fail-closed reward validation rejects ' . $case[0]);
}

// 5. Multi-mail batch packing (>16 items splits cleanly with <= 15 extras and <= 1000 bytes each)
$manyItems = [
    ['kind' => 'item', 'id' => 501, 'qty' => 16, 'class' => -1, 'locked' => 1, 'days' => 7, 'attr' => '0-500;5-20'],
    ['kind' => 'item', 'id' => 502, 'qty' => 4, 'class' => 2, 'locked' => 1, 'days' => 0, 'attr' => '10-300'],
];
$packedMany = kp_combo_build_mails(100000, 50, 100, $manyItems);
cb_ok(count($packedMany) === 2, '20 equip items split cleanly into 2 kpah_mail batches');
cb_ok($packedMany[0]['xu'] === 100000 && $packedMany[1]['xu'] === 0, 'currency attached only to mail #1');
foreach ($packedMany as $idx => $batch) {
    cb_ok(strlen($batch['extra_attachments']) <= 1000, 'mail batch ' . ($idx + 1) . ' extra_attachments <= 1000 bytes');
    $parsedExtra = kp_mailbox_parse_extra_strict($batch['extra_attachments']);
    cb_ok(count($parsedExtra) <= 15, 'mail batch ' . ($idx + 1) . ' has <= 15 extra attachments');
}

// 6. Admin creates combo package
$gemIds = array_keys($catalog['gems']);
$sampleGemId = (int) $gemIds[0];
$pkgId = kp_combo_admin_save_package($db, [
    'title' => 'Combo Tân Thủ Khởi Nghiệp',
    'badge_text' => 'Siêu hời',
    'description' => 'Full trang bị add sẵn chỉ số + potion + ngọc',
    'original_price_vnd' => '100000',
    'discount_percent' => '30',
    'xu' => '500000',
    'luong' => '100',
    'luong_lock' => '250',
    'stock' => '2',
    'per_user_limit' => '1',
    'sort_order' => '1',
    'is_active' => '1',
    'rewards_json' => json_encode([
        ['kind' => 'item', 'id' => 501, 'qty' => 1, 'class' => -1, 'locked' => 1, 'days' => 0, 'options' => [['id' => 0, 'param' => 500], ['id' => 5, 'param' => 20]]],
        ['kind' => 'item', 'id' => 502, 'qty' => 1, 'class' => 0, 'locked' => 1, 'days' => 7, 'options' => [['id' => 10, 'param' => 250], ['id' => 33, 'param' => 5]]],
        ['kind' => 'potion', 'id' => 14, 'qty' => 5],
        ['kind' => 'gem', 'id' => $sampleGemId, 'qty' => 3, 'locked' => 1],
    ]),
], $catalog);
cb_ok($pkgId >= 1, 'admin creates combo package with items, options, potion, gem and 30% OFF');

$pkgs = kp_combo_list_packages($db, true, $catalog);
cb_ok(count($pkgs) === 1 && $pkgs[0]['price_vnd'] === 70000 && $pkgs[0]['savings_vnd'] === 30000, 'hydrated package computes 70.000đ price and 30.000đ savings');
cb_ok(count($pkgs[0]['display_items']) === 4, 'hydrated package displays all 4 combo items');
cb_ok(count($pkgs[0]['display_items'][0]['custom_options']) === 2, 'item custom options formatted for player display');
cb_ok(strpos($pkgs[0]['display_items'][1]['custom_options'][1], '5.000') !== false, 'HP option #33 multiplies x1000 for player display');

// 7. Security guards before real purchase
$threw = false;
try { kp_combo_purchase($db, 4, $pkgId, 104, 70000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'banned account blocked from buying combo');

$threw = false;
try { kp_combo_purchase($db, 1, $pkgId, 102, 70000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'non-owned recipient character rejected');

$threw = false;
try { kp_combo_purchase($db, 1, $pkgId, 101, 50000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'stale/tampered expected_price rejected without deducting VND');

$threw = false;
try { kp_combo_purchase($db, 5, $pkgId, 105, 70000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'insufficient VND balance rejected');

// 8. Real purchase + idempotency + kpah_mail verification
$tok1 = bin2hex(random_bytes(16));
$res1 = kp_combo_purchase($db, 1, $pkgId, 101, 70000, $tok1);
cb_ok($res1['status'] === 'delivered' && count($res1['mail_ids']) === 1, 'buyer1 purchase delivers 1 kpah_mail atomically');
cb_ok((int) $db->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 80000, 'team_user.vnd deducted exactly 70.000đ (150.000 -> 80.000)');

$mailRow = $db->query('SELECT * FROM kpah_mail WHERE id = ' . (int) $res1['mail_ids'][0])->fetch(PDO::FETCH_ASSOC);
cb_ok((int) $mailRow['recipient_char_id'] === 101 && $mailRow['recipient_name'] === 'HeroOne', 'kpah_mail targets exact recipient character');
cb_ok((int) $mailRow['expires_at'] === 0, 'paid combo mail is permanent (expires_at = 0)');
cb_ok((int) $mailRow['attach_xu'] === 500000 && (int) $mailRow['attach_luong'] === 100 && (int) $mailRow['attach_luong_lock'] === 250, 'currencies persisted in kpah_mail');
cb_ok((int) $mailRow['attach_item_id'] === 501 && $mailRow['attach_item_attr'] === '0-500;5-20', 'primary equip item & ;-delimited attr persisted');
cb_ok((int) $mailRow['attach_potion_id'] === 14 && (int) $mailRow['attach_potion_qty'] === 5, 'potion persisted in kpah_mail');
cb_ok((int) $mailRow['attach_gem_id'] === $sampleGemId && (int) $mailRow['attach_gem_qty'] === 3 && (int) $mailRow['attach_gem_lock'] === 1, 'locked gem persisted in kpah_mail');
cb_ok($mailRow['extra_attachments'] === 'I:502:0:1:7:10-250,33-5', 'second equip item serialized with Java MailRecord comma-delimited attrs');
cb_ok(count(kp_mailbox_parse_extra_strict($mailRow['extra_attachments'])) === 1, 'extra_attachments passes strict mailbox parser');

// Replay same order_token -> no double charge or duplicate mail
$replay = kp_combo_purchase($db, 1, $pkgId, 101, 70000, $tok1);
cb_ok(!empty($replay['replayed']) && $replay['order_id'] === $res1['order_id'], 'duplicate order_token safely replayed');
cb_ok((int) $db->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 80000, 'replayed token does not double-debit VND');
cb_ok((int) $db->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn() === 1, 'replayed token does not duplicate mail');

// Per-user limit enforcement (per_user_limit = 1)
$threw = false;
try { kp_combo_purchase($db, 1, $pkgId, 101, 70000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'per_user_limit=1 blocks second purchase by same account');
cb_ok((int) $db->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 80000, 'limit-blocked attempt preserves VND');

// Stock depletion (stock 1 -> 0, then buyer3 blocked)
$res2 = kp_combo_purchase($db, 2, $pkgId, 102, 70000, bin2hex(random_bytes(16)));
cb_ok($res2['status'] === 'delivered', 'buyer2 consumes final stock unit');
$threw = false;
try { kp_combo_purchase($db, 3, $pkgId, 103, 70000, bin2hex(random_bytes(16))); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'sold-out package blocks buyer3');

// 9. Admin manual retry delivery for a needs_review order with empty mail_ids
$db->exec("INSERT INTO kp_combo_orders
    (order_token, user_id, username, char_id, char_name, package_id, package_title,
     original_price_vnd, discount_percent, price_vnd, balance_before, balance_after,
     rewards_snapshot, mail_ids, status, error_note)
    VALUES ('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 3, 'buyer3', 103, 'HeroThree', {$pkgId}, 'Combo Retry Test',
            50000, 0, 50000, 200000, 150000,
            '{\"xu\":1000,\"luong\":0,\"luong_lock\":0,\"rewards\":[{\"kind\":\"potion\",\"id\":25,\"qty\":2}]}',
            '', 'needs_review', 'Simulated mailbox timeout')");
$retryId = (int) $db->lastInsertId();
$retryRes = kp_combo_admin_retry_delivery($db, $retryId);
cb_ok(count($retryRes['mail_ids']) === 1, 'admin retry delivers missing mail once');
$threw = false;
try { kp_combo_admin_retry_delivery($db, $retryId); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'admin retry refuses already-delivered order');

// 10. Order claim status enrichment + package delete archive behavior
$db->exec('UPDATE kpah_mail SET is_claimed = 1 WHERE id = ' . (int) $res1['mail_ids'][0]);
$buyer1Orders = kp_combo_list_orders($db, 1, 10);
cb_ok(count($buyer1Orders) === 1 && $buyer1Orders[0]['claim_state'] === 'claimed', 'player order history reflects live kpah_mail.is_claimed=1');

cb_ok(kp_combo_admin_delete_package($db, $pkgId) === 'archived', 'package with existing orders archives instead of hard-deleting');
$unusedPkgId = kp_combo_admin_save_package($db, [
    'title' => 'Gói nháp',
    'original_price_vnd' => '20000',
    'discount_percent' => '0',
    'xu' => '1000',
    'rewards_json' => '[]',
], $catalog);
cb_ok(kp_combo_admin_delete_package($db, $unusedPkgId) === 'deleted', 'unused package hard-deletes cleanly');

// Non-existent package toggle/delete must fail closed
$threw = false;
try { kp_combo_admin_toggle_package($db, 999999, 0); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'toggle non-existent package rejected');
$threw = false;
try { kp_combo_admin_delete_package($db, 999999); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'delete non-existent package rejected');

// 10b. Cross-user order_token isolation (identical raw token from 2 users must NOT collide/oracle)
$sharedPkgId = kp_combo_admin_save_package($db, [
    'title' => 'Combo Token Isolation',
    'original_price_vnd' => '10000',
    'discount_percent' => '0',
    'xu' => '5000',
    'stock' => '5',
    'per_user_limit' => '2',
    'is_active' => '1',
    'rewards_json' => '[]',
], $catalog);
$sharedRawToken = str_repeat('b', 32);
$iso1 = kp_combo_purchase($db, 1, $sharedPkgId, 101, 10000, $sharedRawToken);
$iso2 = kp_combo_purchase($db, 2, $sharedPkgId, 102, 10000, $sharedRawToken);
cb_ok($iso1['status'] === 'delivered' && $iso2['status'] === 'delivered' && $iso1['order_id'] !== $iso2['order_id'], 'identical raw order_token from two accounts scoped independently with no collision/oracle');
$iso1Replay = kp_combo_purchase($db, 1, $sharedPkgId, 101, 10000, $sharedRawToken);
cb_ok(!empty($iso1Replay['replayed']) && $iso1Replay['order_id'] === $iso1['order_id'], 'same user replaying raw token still replays own order idempotently');

// 10c. Admin retry guards: banned account, banned char, and duplicate mail detection
$db->exec("INSERT INTO kp_combo_orders
    (order_token, user_id, username, char_id, char_name, package_id, package_title,
     original_price_vnd, discount_percent, price_vnd, balance_before, balance_after,
     rewards_snapshot, mail_ids, status, error_note)
    VALUES ('cccccccccccccccccccccccccccccccc', 4, 'banned1', 104, 'HeroBanned', {$sharedPkgId}, 'Combo Banned Test',
            10000, 0, 10000, 500000, 490000,
            '{\"xu\":1000,\"luong\":0,\"luong_lock\":0,\"rewards\":[]}',
            '', 'needs_review', 'Test banned retry')");
$bannedRetryOrd = (int) $db->lastInsertId();
$threw = false;
try { kp_combo_admin_retry_delivery($db, $bannedRetryOrd); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'admin retry refuses banned account');

$db->exec("INSERT INTO tob_char (id, charname, userId, lastLv, class, del, ban) VALUES (106, 'Hero3Banned', 3, 50, 1, 1, 1)");
$db->exec("INSERT INTO kp_combo_orders
    (order_token, user_id, username, char_id, char_name, package_id, package_title,
     original_price_vnd, discount_percent, price_vnd, balance_before, balance_after,
     rewards_snapshot, mail_ids, status, error_note)
    VALUES ('dddddddddddddddddddddddddddddddd', 3, 'buyer3', 106, 'Hero3Banned', {$sharedPkgId}, 'Combo Banned Char',
            10000, 0, 10000, 200000, 190000,
            '{\"xu\":1000,\"luong\":0,\"luong_lock\":0,\"rewards\":[]}',
            '', 'needs_review', 'Test banned char retry')");
$bannedCharOrd = (int) $db->lastInsertId();
$threw = false;
try { kp_combo_admin_retry_delivery($db, $bannedCharOrd); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'admin retry refuses banned/inactive character');

$db->exec("INSERT INTO kp_combo_orders
    (order_token, user_id, username, char_id, char_name, package_id, package_title,
     original_price_vnd, discount_percent, price_vnd, balance_before, balance_after,
     rewards_snapshot, mail_ids, status, error_note)
    VALUES ('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 3, 'buyer3', 103, 'HeroThree', {$sharedPkgId}, 'Combo Dup Guard',
            10000, 0, 10000, 200000, 190000,
            '{\"xu\":1000,\"luong\":0,\"luong_lock\":0,\"rewards\":[]}',
            '', 'needs_review', 'Test dup mail guard')");
$dupGuardOrd = (int) $db->lastInsertId();
$db->exec("INSERT INTO kpah_mail (sender_name, recipient_char_id, recipient_name, title, body, attach_xu, created_at, expires_at)
    VALUES ('Shop Combo', 103, 'HeroThree', 'Shop Combo: Combo Dup Guard', 'Cảm ơn bạn đã mua \"Combo Dup Guard\" (Đơn #{$dupGuardOrd}, 10.000đ).', 1000, 1000, 0)");
$threw = false;
try { kp_combo_admin_retry_delivery($db, $dupGuardOrd); } catch (RuntimeException $e) { $threw = true; }
cb_ok($threw, 'admin retry refuses delivery when kpah_mail already contains mail for that order');

// 10d. Fail closed when legacy kpah_mail lacks attach_item_attr (simulating MariaDB DB user without ALTER privilege)
class CbNoAlterPdo extends PDO {
    #[\ReturnTypeWillChange]
    public function exec($statement) {
        if (stripos((string) $statement, 'ALTER TABLE') !== false) {
            return 0; // Mimics MariaDB kp_mailbox_ensure_tables() ignoring denied ALTER TABLE
        }
        return parent::exec($statement);
    }
}
$dbNoAttr = new CbNoAlterPdo('sqlite::memory:');
$dbNoAttr->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbNoAttr->exec("CREATE TABLE team_user (id INTEGER PRIMARY KEY, username TEXT, ban INTEGER DEFAULT 0, vnd INTEGER DEFAULT 0)");
$dbNoAttr->exec("CREATE TABLE tob_char (id INTEGER PRIMARY KEY, charname TEXT, userId INTEGER, lastLv INTEGER DEFAULT 50, class INTEGER DEFAULT 1, del INTEGER DEFAULT 1, ban INTEGER DEFAULT 0)");
$dbNoAttr->exec("CREATE TABLE data_item (id INTEGER PRIMARY KEY, name TEXT, type INTEGER, level INTEGER, gender INTEGER, he INTEGER, durable INTEGER, xstart INTEGER)");
$dbNoAttr->exec("CREATE TABLE data_potion (id INTEGER PRIMARY KEY, idImage INTEGER, name TEXT, name2 TEXT)");
$dbNoAttr->exec("CREATE TABLE data_attribute (id INTEGER PRIMARY KEY, name TEXT, ispercent INTEGER, decript TEXT)");
$dbNoAttr->exec("CREATE TABLE kpah_mail (
  id INTEGER PRIMARY KEY AUTOINCREMENT, global_mail_id INTEGER NULL, sender_char_id INTEGER DEFAULT 0,
  sender_name TEXT DEFAULT 'Hệ thống', recipient_char_id INTEGER NOT NULL, recipient_name TEXT NOT NULL,
  mail_type INTEGER DEFAULT 0, title TEXT NOT NULL, body TEXT NOT NULL,
  attach_xu INTEGER DEFAULT 0, attach_luong INTEGER DEFAULT 0, attach_luong_lock INTEGER DEFAULT 0,
  attach_potion_id INTEGER DEFAULT -1, attach_potion_qty INTEGER DEFAULT 0,
  attach_gem_id INTEGER DEFAULT -1, attach_gem_qty INTEGER DEFAULT 0, attach_gem_lock INTEGER DEFAULT 0,
  attach_item_id INTEGER DEFAULT -1, attach_item_class INTEGER DEFAULT -1, attach_item_lock INTEGER DEFAULT 0, attach_item_days INTEGER DEFAULT 0,
  extra_attachments TEXT DEFAULT '', is_read INTEGER DEFAULT 0, is_claimed INTEGER DEFAULT 0, deleted_by_recipient INTEGER DEFAULT 0,
  created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL
)");
$dbNoAttr->exec("INSERT INTO team_user (id, username, ban, vnd) VALUES (1, 'legacybuyer', 0, 100000)");
$dbNoAttr->exec("INSERT INTO tob_char (id, charname, userId, lastLv, class, del, ban) VALUES (101, 'LegacyHero', 1, 50, 0, 1, 0)");
$dbNoAttr->exec("INSERT INTO data_item (id, name, type, level, gender, he, durable, xstart) VALUES (501, 'Kiếm Test', 3, 50, 0, 0, 100, 10)");
$dbNoAttr->exec("INSERT INTO data_attribute (id, name, ispercent, decript) VALUES (0, 'Tấn công', 0, '')");
$legacyCat = kp_combo_catalog($dbNoAttr);

$threw = false;
try {
    kp_combo_admin_save_package($dbNoAttr, [
        'title' => 'Combo Opt Legacy Block',
        'original_price_vnd' => '20000',
        'discount_percent' => '0',
        'rewards_json' => json_encode([['kind' => 'item', 'id' => 501, 'qty' => 1, 'options' => [['id' => 0, 'param' => 200]]]]),
    ], $legacyCat);
} catch (RuntimeException $e) {
    $threw = true;
}
cb_ok($threw, 'admin save fails closed for custom-option combo when kpah_mail lacks attach_item_attr');

$plainLegacyPkg = kp_combo_admin_save_package($dbNoAttr, [
    'title' => 'Combo Plain Legacy OK',
    'original_price_vnd' => '20000',
    'discount_percent' => '0',
    'xu' => '5000',
    'is_active' => '1',
    'rewards_json' => json_encode([['kind' => 'item', 'id' => 501, 'qty' => 1]]),
], $legacyCat);
$plainLegacyRes = kp_combo_purchase($dbNoAttr, 1, $plainLegacyPkg, 101, 20000, str_repeat('1', 32));
cb_ok($plainLegacyRes['status'] === 'delivered', 'combo without custom options still works on legacy kpah_mail');

// Pre-existing custom-option row in legacy DB must fail closed BEFORE deducting VND
$dbNoAttr->exec("INSERT INTO kp_combo_packages
    (title, original_price_vnd, discount_percent, price_vnd, xu, luong, luong_lock, rewards_json, is_active)
    VALUES ('Preexisting Opt Pkg', 30000, 0, 30000, 0, 0, 0, '[{\"kind\":\"item\",\"id\":501,\"qty\":1,\"class\":-1,\"locked\":1,\"days\":0,\"attr\":\"0-250\",\"options\":[{\"id\":0,\"param\":250}]}]', 1)");
$preOptPkgId = (int) $dbNoAttr->lastInsertId();
$threw = false;
try {
    kp_combo_purchase($dbNoAttr, 1, $preOptPkgId, 101, 30000, str_repeat('2', 32));
} catch (RuntimeException $e) {
    $threw = true;
}
cb_ok($threw, 'purchase of custom-option combo fails closed when kpah_mail lacks attach_item_attr');
cb_ok((int) $dbNoAttr->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 80000, 'failed attr-schema check preserves team_user.vnd (no debit)');

// 11. Strict CSP hygiene, PDOException sanitization, and admin notifications integration
$playerPageSrc = (string) file_get_contents(KP_ROOT . '/app/pages/combo-shop.php');
$adminPageSrc = (string) file_get_contents(KP_ROOT . '/app/admin/combo-shop.php');
$adminNotifSrc = (string) file_get_contents(KP_ROOT . '/app/includes/admin_notifications.php');
cb_ok(strpos($playerPageSrc, '!($e instanceof PDOException)') !== false, 'player page suppresses raw PDOException messages');
cb_ok(strpos($adminPageSrc, '!($e instanceof PDOException)') !== false, 'admin page suppresses raw PDOException messages');
cb_ok(strpos($adminNotifSrc, 'kp_combo_orders') !== false && strpos($adminNotifSrc, "'combo'") !== false, 'admin attention summary surfaces unresolved kp_combo_orders');

foreach (['app/includes/combo_shop.php', 'app/pages/combo-shop.php', 'app/admin/combo-shop.php', 'assets/js/admin-combo-builder.js', 'assets/js/combo-shop.js'] as $rel) {
    $code = (string) file_get_contents(KP_ROOT . '/' . $rel);
    cb_ok(!preg_match('/\bon(?:click|submit|change|input|load|error)\s*=/i', $code), 'no inline JS event handler in ' . $rel);
    cb_ok(!preg_match('/\bstyle\s*=\s*["\']/i', $code), 'no inline style attribute in ' . $rel);
    cb_ok(strpos($code, '.innerHTML') === false, 'no innerHTML sink in ' . $rel);
}

echo "PASS: all Combo Shop smoke & SQLite integration tests passed\n";
