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

// 2. % OFF pricing math
cb_ok(kp_combo_final_price(200000, 50) === 100000, '50% OFF on 200.000 = 100.000');
cb_ok(kp_combo_final_price(100000, 0) === 100000, '0% OFF preserves original price');
cb_ok(kp_combo_final_price(100000, 95) === 5000, '95% OFF on 100.000 = 5.000');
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

// 11. Strict CSP hygiene check (no inline handlers, inline style=, or innerHTML)
foreach (['app/includes/combo_shop.php', 'app/pages/combo-shop.php', 'app/admin/combo-shop.php', 'assets/js/admin-combo-builder.js', 'assets/js/combo-shop.js'] as $rel) {
    $code = (string) file_get_contents(KP_ROOT . '/' . $rel);
    cb_ok(!preg_match('/\bon(?:click|submit|change|input|load|error)\s*=/i', $code), 'no inline JS event handler in ' . $rel);
    cb_ok(!preg_match('/\bstyle\s*=\s*["\']/i', $code), 'no inline style attribute in ' . $rel);
    cb_ok(strpos($code, '.innerHTML') === false, 'no innerHTML sink in ' . $rel);
}

echo "PASS: all Combo Shop smoke & SQLite integration tests passed\n";
