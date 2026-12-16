<?php
/**
 * Comprehensive offline smoke & security suite for Lucky Wheel Spin Tickets ("Vé Quay"),
 * Soft/Hard Red-only Pity, Custom Item Attributes (attach_item_attr), Event Gifting,
 * MyISAM-safe VNĐ ticket purchases, and Admin reconciliation.
 * Run: php tests/lucky_wheel_tickets_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));
require_once KP_ROOT . '/app/includes/config_loader.php';
require_once KP_ROOT . '/app/includes/security.php';
require_once KP_ROOT . '/app/includes/lucky_wheel.php';

function lwt_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, 'FAIL: ' . $msg . PHP_EOL);
        exit(1);
    }
    echo 'PASS: ' . $msg . PHP_EOL;
}

// 1. Route, icon, API guards, and strict CSP
$routes = require KP_ROOT . '/config/routes.php';
lwt_ok(
    isset($routes['routes']['/api/lucky-wheel-buy-ticket'])
    && $routes['routes']['/api/lucky-wheel-buy-ticket']['file'] === 'app/api/lucky-wheel-buy-ticket.php'
    && $routes['routes']['/api/lucky-wheel-buy-ticket']['scope'] === 'player'
    && $routes['routes']['/api/lucky-wheel-buy-ticket']['redirect_legacy'] === false,
    'route /api/lucky-wheel-buy-ticket registered cleanly'
);

$iconPath = KP_ROOT . '/assets/img/wheel-ticket.svg';
$iconSvg = is_file($iconPath) ? (string) file_get_contents($iconPath) : '';
lwt_ok(
    $iconSvg !== '' && strpos($iconSvg, '<svg') !== false && stripos($iconSvg, '<script') === false,
    'custom Spin Ticket SVG icon exists and is script-free'
);

$buyApi = (string) file_get_contents(KP_ROOT . '/app/api/lucky-wheel-buy-ticket.php');
lwt_ok(
    strpos($buyApi, 'kp_send_security_headers(false)') !== false
    && strpos($buyApi, 'kp_player_api_user_id()') !== false
    && strpos($buyApi, 'kp_csrf_check') !== false
    && strpos($buyApi, 'kp_rate_limit(') !== false
    && strpos($buyApi, 'kp_wheel_buy_tickets(') !== false
    && strpos($buyApi, 'PDOException') !== false
    && strpos($buyApi, 'HTTP_SEC_FETCH_SITE') !== false
    && strpos($buyApi, 'http_response_code(413)') !== false
    && strpos($buyApi, 'is_bool($v)') !== false
    && strpos($buyApi, "kp_rate_limit('wheel-buy-ip'") < strpos($buyApi, 'kp_player_api_user_id()'),
    'buy-ticket API enforces headers, cross-site block, 8KB limit, IP-first rate limit, strict scalar types, auth, CSRF, and PDOException suppression'
);

$spinApi = (string) file_get_contents(KP_ROOT . '/app/api/lucky-wheel-spin.php');
lwt_ok(
    strpos($spinApi, "in_array(\$poolRaw, ['point', 'ticket'], true)") !== false
    && strpos($spinApi, 'PDOException') !== false
    && strpos($spinApi, 'HTTP_SEC_FETCH_SITE') !== false
    && strpos($spinApi, 'http_response_code(413)') !== false
    && strpos($spinApi, 'is_bool($v)') !== false
    && strpos($spinApi, "kp_rate_limit('wheel-spin-ip'") < strpos($spinApi, 'kp_player_api_user_id()'),
    'spin API allowlists pool, enforces cross-site block, 8KB limit, IP-first rate limit, strict scalar types, and PDOException suppression'
);

foreach ([
    'app/pages/lucky-wheel.php',
    'app/admin/lucky-wheel.php',
    'assets/js/lucky-wheel.js',
    'assets/js/admin-reward-picker.js',
] as $f) {
    $src = (string) file_get_contents(KP_ROOT . '/' . $f);
    lwt_ok(!preg_match('/\bstyle\s*=|\.style\.|\bonsubmit\s*=|\bonclick\s*=|\.innerHTML\s*=/', $src), 'strict CSP compliance in ' . $f);
}

$playerWheelSrc = (string) file_get_contents(KP_ROOT . '/app/pages/lucky-wheel.php');
foreach (['mw-open-odds', 'mw-odds-modal', 'Tỉ lệ:', 'missPercent', 'microUnits', 'softPityStepBp'] as $hiddenToken) {
    lwt_ok(strpos($playerWheelSrc, $hiddenToken) === false, 'player /vong-quay hides drop-rate token ' . $hiddenToken);
}

// 2. SQL qualification for all 5 new ticket tables
foreach (['ticket_pity', 'ticket_shop', 'ticket_wallet', 'ticket_ledger', 'ticket_orders'] as $tbl) {
    $full = 'kp_lucky_wheel_' . $tbl;
    lwt_ok(
        kp_wheel_sql("SELECT * FROM {$full} WHERE 1=1", 'kpah_points')
        === "SELECT * FROM `kpah_points`.`{$full}` WHERE 1=1",
        'kp_wheel_sql qualifies ' . $full
    );
}

// 3. Exact probability estimator & Soft Pity math
$defaultTicketCfg = kp_wheel_default_config('ticket');
$defaultShopCfg = kp_wheel_default_ticket_shop();
$est = kp_wheel_estimate_pity_metrics($defaultTicketCfg, $defaultShopCfg);
lwt_ok(
    $est['expected_spins'] >= 46.5 && $est['expected_spins'] <= 49.0
    && $est['expected_vnd_pack10'] >= 420000 && $est['expected_vnd_pack10'] <= 445000
    && $est['expected_vnd_single'] >= 465000 && $est['expected_vnd_single'] <= 490000
    && $est['max_vnd_pack10'] === 540000,
    'default Ticket Wheel Soft+Hard Red Pity lands accurately in 400k-500k VND target (' . $est['expected_vnd_pack10'] . 'd pack10 / ' . $est['expected_vnd_single'] . 'd single)'
);

$softBaseOdds = kp_wheel_compute_odds($defaultTicketCfg, [
    ['id' => 1, 'title' => 'Xam', 'rarity' => 'gray', 'is_active' => 1, 'stock' => null],
    ['id' => 2, 'title' => 'Vang', 'rarity' => 'gold', 'is_active' => 1, 'stock' => null],
    ['id' => 3, 'title' => 'Do 1', 'rarity' => 'red', 'is_active' => 1, 'stock' => null],
    ['id' => 4, 'title' => 'Do 2', 'rarity' => 'red', 'is_active' => 1, 'stock' => null],
]);
$soft50 = kp_wheel_apply_soft_pity($softBaseOdds, 'red_only', 50, 50, 900);
$redUnits50 = $soft50['prizes'][2]['micro_units'] + $soft50['prizes'][3]['micro_units'];
$sum50 = $soft50['miss_units'] + array_sum(array_column($soft50['prizes'], 'micro_units'));
lwt_ok($sum50 === 1000000 && $redUnits50 === 94000, 'Soft Pity at spin #50 boosts Red from 0.40% to exact 9.40% while summing to 1,000,000');

// 4. End-to-end two-schema SQLite execution tests
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: pdo_sqlite not loaded\n";
    exit(0);
}

class WheelNoAlterPdo extends PDO
{
    public function exec(string $statement): int|false
    {
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?kpah_mail/i', $statement)) {
            throw new PDOException('Simulated lack of ALTER privilege on kpah_mail');
        }
        return parent::exec($statement);
    }
}

$makeFixture = static function (bool $noAttrCol = false): PDO {
    $cls = $noAttrCol ? WheelNoAlterPdo::class : PDO::class;
    $pdo = new $cls('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $ptsSchema = kp_points_schema_name();
    if ($ptsSchema !== '') {
        $pdo->exec('ATTACH DATABASE ":memory:" AS `' . $ptsSchema . '`');
    }
    $pdo->exec("CREATE TABLE team_user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        userid TEXT NOT NULL DEFAULT '',
        username TEXT NOT NULL,
        password TEXT NOT NULL DEFAULT '',
        vnd INTEGER NOT NULL DEFAULT 0,
        ban INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE tob_char (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        charname TEXT NOT NULL,
        `class` INTEGER DEFAULT 0,
        lastLv INTEGER DEFAULT 1,
        userId INTEGER DEFAULT NULL,
        ban INTEGER NOT NULL DEFAULT 0,
        del INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE data_item (id INTEGER PRIMARY KEY, name TEXT, type INTEGER DEFAULT 0, level INTEGER DEFAULT 1, gender INTEGER DEFAULT 0, xstart INTEGER DEFAULT 0)");
    $pdo->exec("CREATE TABLE data_attribute (id INTEGER PRIMARY KEY, name TEXT, ispercent INTEGER DEFAULT 0, decript TEXT DEFAULT '')");
    $pdo->exec(kp_points_sql("CREATE TABLE kp_points_wallet (
        user_id INTEGER NOT NULL PRIMARY KEY,
        balance INTEGER NOT NULL DEFAULT 0,
        total_earned INTEGER NOT NULL DEFAULT 0,
        total_spent INTEGER NOT NULL DEFAULT 0
    )"));
    $pdo->exec(kp_points_sql("CREATE TABLE kp_points_ledger (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        points_delta INTEGER NOT NULL,
        source_type TEXT NOT NULL,
        source_ref TEXT NOT NULL,
        amount_vnd INTEGER NOT NULL DEFAULT 0,
        note TEXT NOT NULL DEFAULT ''
    )"));
    $pdo->exec(kp_center_sql("CREATE TABLE kp_user_notifications (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        title TEXT NOT NULL,
        body TEXT NOT NULL,
        category TEXT NOT NULL DEFAULT 'system',
        link_path TEXT NOT NULL DEFAULT '',
        is_read INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )"));

    if ($noAttrCol) {
        // Legacy kpah_mail WITHOUT attach_item_attr column
        $pdo->exec("CREATE TABLE kpah_mail (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            global_mail_id INTEGER NULL,
            sender_char_id INTEGER NOT NULL DEFAULT 0,
            sender_name TEXT NOT NULL DEFAULT 'He thong',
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
            extra_attachments TEXT NOT NULL DEFAULT '',
            is_read INTEGER NOT NULL DEFAULT 0,
            is_claimed INTEGER NOT NULL DEFAULT 0,
            deleted_by_recipient INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            expires_at INTEGER NOT NULL
        )");
    }

    $pdo->exec("INSERT INTO data_item (id, name, type, level, xstart) VALUES (616, 'Vu Khi Do VIP', 3, 60, 616)");
    $pdo->exec("INSERT INTO data_attribute (id, name, ispercent) VALUES (0, 'Tan cong', 0), (5, 'Chi mang', 1)");
    $pdo->exec("INSERT INTO team_user (id, userid, username, vnd, ban) VALUES
        (10, 'u10', 'player1', 500000, 0),
        (11, 'u11', 'lowclone', 200000, 0),
        (12, 'u12', 'bannedacc', 999000, 1)");
    $pdo->exec("INSERT INTO tob_char (id, charname, `class`, lastLv, userId, ban, del) VALUES
        (101, 'hero60', 2, 60, 10, 0, 1),
        (102, 'clone10', 1, 10, 11, 0, 1),
        (103, 'bannedhero', 0, 80, 12, 0, 1)");
    return $pdo;
};

$pdo = $makeFixture(false);

// 4a. Admin edits Ticket Shop prices & bundles
kp_wheel_admin_save_ticket_shop($pdo, [
    'ticket_shop_active' => 1,
    'price_1_vnd' => 10000,
    'pack10_qty' => 10,
    'price_10_vnd' => 90000,
    'pack50_qty' => 50,
    'price_50_vnd' => 440000,
    'allow_custom_qty' => 1,
    'max_custom_qty' => 100,
]);

// 4b. Player buys pack10 -> deducts 90k VND, adds 10 tickets, idempotent replay never double charges
$buyTok = str_repeat('1', 32);
$buy1 = kp_wheel_buy_tickets($pdo, 10, 'pack10', 0, $buyTok);
lwt_ok(
    $buy1['ok'] === true && $buy1['replayed'] === false && $buy1['tickets_added'] === 10
    && $buy1['ticket_balance'] === 10 && $buy1['vnd_balance'] === 410000,
    'buying pack10 deducts 90,000 VND and credits 10 Spin Tickets'
);
$buyReplay = kp_wheel_buy_tickets($pdo, 10, 'pack10', 0, $buyTok);
lwt_ok(
    $buyReplay['ok'] === true && $buyReplay['replayed'] === true && $buyReplay['ticket_balance'] === 10 && $buyReplay['vnd_balance'] === 410000,
    'idempotent buy replay does not double-debit VND or double-credit tickets'
);

// Different user reusing the same raw token succeeds independently (per-user token scoping)
$buyUser11 = kp_wheel_buy_tickets($pdo, 11, 'single', 0, $buyTok);
lwt_ok($buyUser11['ticket_balance'] === 1 && $buyUser11['vnd_balance'] === 190000, 'per-user scoped order_token prevents cross-user collisions');

// Banned user rejected before debiting VND
$banBlocked = false;
try {
    kp_wheel_buy_tickets($pdo, 12, 'single', 0, str_repeat('2', 32));
} catch (RuntimeException $e) {
    $banBlocked = true;
}
lwt_ok($banBlocked && (int) $pdo->query('SELECT vnd FROM team_user WHERE id = 12')->fetchColumn() === 999000, 'banned user blocked from buying tickets without touching VND');

// Custom qty > max_custom_qty rejected cleanly
$maxBlocked = false;
try {
    kp_wheel_buy_tickets($pdo, 10, 'custom', 101, str_repeat('3', 32));
} catch (InvalidArgumentException $e) {
    $maxBlocked = true;
}
lwt_ok($maxBlocked, 'custom quantity above Admin max_custom_qty rejected');

// 4c. Simulated needs_review order -> replay refuses re-debit; Admin reconcile credits once only
$needsTok = kp_wheel_scoped_token(10, str_repeat('4', 32), 'buy_ticket');
$pdo->prepare(kp_wheel_sql(
    "INSERT INTO kp_lucky_wheel_ticket_orders (order_token, user_id, username, package_key, tickets_qty, vnd_cost, balance_before, balance_after, status, error_note)
     VALUES (?, 10, 'player1', 'pack10', 10, 90000, 410000, 320000, 'needs_review', 'Simulated InnoDB timeout')"
))->execute([$needsTok]);
$ambigOrderId = (int) $pdo->lastInsertId();

$ambigBlocked = false;
try {
    kp_wheel_buy_tickets($pdo, 10, 'pack10', 0, str_repeat('4', 32));
} catch (RuntimeException $e) {
    $ambigBlocked = true;
}
lwt_ok($ambigBlocked, 'retrying a needs_review ticket order refuses to double-debit VND');

$rec = kp_wheel_admin_reconcile_ticket_order($pdo, $ambigOrderId, 'grant', 'admin', 'Da kiem tra');
lwt_ok($rec['status'] === 'completed' && $rec['tickets_granted'] === 10 && $rec['ticket_balance'] === 20, 'Admin reconcile credits exact 10 tickets and completes order');

$doubleRecBlocked = false;
try {
    kp_wheel_admin_reconcile_ticket_order($pdo, $ambigOrderId, 'grant', 'admin');
} catch (RuntimeException $e) {
    $doubleRecBlocked = true;
}
lwt_ok($doubleRecBlocked && kp_wheel_ticket_balance($pdo, 10) === 20, 'double Admin reconcile is blocked cleanly');

// 4d. Admin single/multi adjust & server-wide event ticket gift with minCharLevel anti-clone filter
$adjGrant = kp_wheel_admin_adjust_tickets($pdo, ['PLAYER1', 'lowclone'], 'grant', 5, 'Qua Livestream', true, 'admin');
lwt_ok($adjGrant['count'] === 2 && kp_wheel_ticket_balance($pdo, 10) === 25 && kp_wheel_ticket_balance($pdo, 11) === 6, 'Admin multi-user ticket grant works case-insensitively');

$adjRev = kp_wheel_admin_adjust_tickets($pdo, ['lowclone'], 'revoke', 4, 'Dieu chinh', false, 'admin');
lwt_ok($adjRev['count'] === 1 && kp_wheel_ticket_balance($pdo, 11) === 2, 'Admin ticket revoke deducts exact balance');

$overRevBlocked = false;
try {
    kp_wheel_admin_adjust_tickets($pdo, ['lowclone'], 'revoke', 99, 'Over', false, 'admin');
} catch (RuntimeException $e) {
    $overRevBlocked = true;
}
lwt_ok($overRevBlocked && kp_wheel_ticket_balance($pdo, 11) === 2, 'over-revoking tickets is rejected with balance unchanged');

$evRes = kp_wheel_admin_gift_all_tickets($pdo, 3, 50, 'Su kien cuoi tuan', true, 'admin');
lwt_ok(
    $evRes['count'] === 1
    && kp_wheel_ticket_balance($pdo, 10) === 28
    && kp_wheel_ticket_balance($pdo, 11) === 2
    && kp_wheel_ticket_balance($pdo, 12) === 0,
    'Event gift with minCharLevel=50 credits ONLY active unbanned Lv>=50 account (skips Lv10 clone & banned acc)'
);

// 4e. Ticket Wheel Red-only Pity (Gold win MUST NOT reset Red pity!) + Item Attributes delivery into kpah_mail
kp_wheel_admin_save_config($pdo, [
    'is_active' => 1,
    'cost_x1' => 1,
    'cost_x10' => 10,
    'mail_expire_days' => 30,
    'miss_pct' => '0',
    'gray_pct' => '0',
    'green_pct' => '0',
    'purple_pct' => '0',
    'gold_pct' => '100',
    'red_pct' => '0',
    'pity_mode' => 'red_only',
    'pity_target' => 60,
    'soft_pity_start' => 0,
    'soft_pity_step_pct' => '0',
], 'ticket');

$goldTicketId = kp_wheel_admin_save_prize($pdo, [
    'wheel_pool' => 'ticket',
    'rarity' => 'gold',
    'reward_kind' => 'luong',
    'amount' => 50,
    'is_active' => 1,
]);
$redTicketId = kp_wheel_admin_save_prize($pdo, [
    'wheel_pool' => 'ticket',
    'rarity' => 'red',
    'reward_kind' => 'item',
    'ref_id' => 616,
    'amount' => 1,
    'item_class' => -1,
    'is_locked' => 1,
    'expire_days' => 0,
    'item_attr' => '0-500;5-20',
    'is_active' => 1,
]);
lwt_ok($goldTicketId > 0 && $redTicketId > 0, 'Admin saved Gold & custom-option Red equip prizes into separate Ticket pool');
lwt_ok(count(kp_wheel_list_prizes($pdo, true, false, 'point')) === 0 && count(kp_wheel_list_prizes($pdo, true, false, 'ticket')) === 2, 'Point and Ticket prize pools are strictly isolated');

// Set Ticket pity to 58 -> spin #59 wins 100% Gold, yet Red-only pity MUST advance to 59 (NOT reset!)
$pdo->exec(kp_wheel_sql('INSERT OR REPLACE INTO kp_lucky_wheel_ticket_pity (user_id, pity_count, total_pity_triggers) VALUES (10, 58, 0)'));
$sp59 = kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('a', 32), 'ticket');
lwt_ok(
    $sp59['ok'] === true && $sp59['pool'] === 'ticket' && $sp59['balance'] === 27
    && $sp59['results'][0]['rarity'] === 'gold'
    && $sp59['pity_count'] === 59 && $sp59['pity_target'] === 60,
    'Gold win on Red-only Ticket Wheel does NOT reset Red pity (58 -> 59)'
);

// Spin #60 MUST trigger 100% Red equip prize with attach_item_attr='0-500;5-20' and reset pity to 0!
$sp60 = kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('b', 32), 'ticket');
$hit60 = $sp60['results'][0];
$mailAttr = (string) $pdo->query('SELECT attach_item_attr FROM kpah_mail WHERE id = ' . (int) $hit60['mail_id'])->fetchColumn();
lwt_ok(
    $sp60['ok'] === true && $sp60['balance'] === 26
    && $hit60['is_win'] === true && $hit60['is_pity'] === true && $hit60['rarity'] === 'red'
    && $sp60['pity_count'] === 0
    && $mailAttr === '0-500;5-20',
    '60th Ticket spin guarantees Red equip item with attach_item_attr=0-500;5-20 in kpah_mail and resets Red pity to 0'
);

// 4f. Fail-closed check when legacy kpah_mail lacks attach_item_attr
$legacyPdo = $makeFixture(true);
kp_wheel_ensure_tables($legacyPdo);
$attrSaveBlocked = false;
try {
    kp_wheel_admin_save_prize($legacyPdo, [
        'wheel_pool' => 'ticket',
        'rarity' => 'red',
        'reward_kind' => 'item',
        'ref_id' => 616,
        'amount' => 1,
        'item_attr' => '0-500',
        'is_active' => 1,
    ]);
} catch (RuntimeException $e) {
    $attrSaveBlocked = true;
}
lwt_ok($attrSaveBlocked, 'saving optioned wheel item fails closed when kpah_mail lacks attach_item_attr');

// Even if optioned prize already exists in DB, spinning fails closed BEFORE deducting tickets!
$legacyPdo->exec(kp_wheel_sql("INSERT INTO kp_lucky_wheel_prizes (wheel_pool, title, rarity, reward_kind, amount, ref_id, item_attr, is_active) VALUES ('ticket', 'Do VIP', 'red', 'item', 1, 616, '0-500', 1)"));
$legacyPdo->exec(kp_wheel_sql('INSERT INTO kp_lucky_wheel_ticket_wallet (user_id, balance, total_bought, total_gifted, total_spent) VALUES (10, 5, 5, 0, 0)'));
$attrSpinBlocked = false;
try {
    kp_wheel_execute_spin($legacyPdo, 10, 101, 1, str_repeat('c', 32), 'ticket');
} catch (RuntimeException $e) {
    $attrSpinBlocked = true;
}
lwt_ok($attrSpinBlocked && kp_wheel_ticket_balance($legacyPdo, 10) === 5, 'spinning a pool with optioned item fails closed BEFORE deducting tickets when attach_item_attr missing');

// 4g. Adversarial anti-cheat tests: duplicate-ledger reconcile block, banned reconcile/grant block, wallet cap, cross-pool pity isolation, zero-balance spin block
$dupOrdTok = kp_wheel_scoped_token(10, str_repeat('9', 32), 'buy_ticket');
$pdo->prepare(kp_wheel_sql(
    "INSERT INTO kp_lucky_wheel_ticket_orders (order_token, user_id, username, package_key, tickets_qty, vnd_cost, balance_before, balance_after, status)
     VALUES (?, 10, 'player1', 'pack10', 10, 90000, 100000, 10000, 'debited')"
))->execute([$dupOrdTok]);
$dupOrdId = (int) $pdo->lastInsertId();
// Simulate ledger already credited for this order (e.g., concurrent Step 6 vs Admin reconcile race)
$pdo->prepare(kp_wheel_sql(
    "INSERT INTO kp_lucky_wheel_ticket_ledger (user_id, tickets_delta, balance_after, source_type, source_ref, vnd_amount, note)
     VALUES (10, 10, 36, 'buy_vnd', ?, 90000, 'Already credited')"
))->execute(['order:' . $dupOrdId]);
$balBeforeDupRec = kp_wheel_ticket_balance($pdo, 10);
$dupLedBlocked = false;
try {
    kp_wheel_admin_reconcile_ticket_order($pdo, $dupOrdId, 'grant', 'admin');
} catch (RuntimeException $e) {
    $dupLedBlocked = true;
}
lwt_ok($dupLedBlocked && kp_wheel_ticket_balance($pdo, 10) === $balBeforeDupRec, 'reconcile blocks double-crediting an order already present in ticket ledger');

// Banned account blocked from Admin ticket grant & reconciled grant
$banGrantBlocked = false;
try {
    kp_wheel_admin_adjust_tickets($pdo, ['bannedacc'], 'grant', 5, 'Test', false, 'admin');
} catch (InvalidArgumentException $e) {
    $banGrantBlocked = true;
}
lwt_ok($banGrantBlocked && kp_wheel_ticket_balance($pdo, 12) === 0, 'Admin ticket grant rejects banned account');

$banOrdTok = kp_wheel_scoped_token(12, str_repeat('8', 32), 'buy_ticket');
$pdo->prepare(kp_wheel_sql(
    "INSERT INTO kp_lucky_wheel_ticket_orders (order_token, user_id, username, package_key, tickets_qty, vnd_cost, balance_before, balance_after, status)
     VALUES (?, 12, 'bannedacc', 'single', 1, 10000, 999000, 989000, 'needs_review')"
))->execute([$banOrdTok]);
$banOrdId = (int) $pdo->lastInsertId();
$banRecBlocked = false;
try {
    kp_wheel_admin_reconcile_ticket_order($pdo, $banOrdId, 'grant', 'admin');
} catch (RuntimeException $e) {
    $banRecBlocked = true;
}
lwt_ok($banRecBlocked && kp_wheel_ticket_balance($pdo, 12) === 0, 'Admin reconcile grant rejects banned account');

// Wallet balance cap prevents INT UNSIGNED overflow BEFORE debiting VND
$pdo->exec(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = ' . KP_WHEEL_MAX_TICKET_BALANCE . ' WHERE user_id = 11'));
$vnd11Before = (int) $pdo->query('SELECT vnd FROM team_user WHERE id = 11')->fetchColumn();
$capBlocked = false;
try {
    kp_wheel_buy_tickets($pdo, 11, 'single', 0, str_repeat('7', 32));
} catch (RuntimeException $e) {
    $capBlocked = true;
}
lwt_ok($capBlocked && (int) $pdo->query('SELECT vnd FROM team_user WHERE id = 11')->fetchColumn() === $vnd11Before, 'ticket wallet cap rejects purchase BEFORE debiting MyISAM VND');

// Zero-ticket spin rejected without changing pity or inserting mail
$pdo->exec(kp_wheel_sql('UPDATE kp_lucky_wheel_ticket_wallet SET balance = 0 WHERE user_id = 10'));
$mailCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn();
$zeroSpinBlocked = false;
try {
    kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('6', 32), 'ticket');
} catch (RuntimeException $e) {
    $zeroSpinBlocked = true;
}
$pityAfterZero = kp_wheel_user_pity($pdo, 10, 'ticket');
lwt_ok(
    $zeroSpinBlocked && (int) $pdo->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn() === $mailCountBefore && $pityAfterZero['pity_count'] === 0,
    'zero-ticket spin rejected cleanly with zero mail sent and pity untouched'
);

// Cross-pool pity isolation: spinning Point wheel never increments Ticket Red pity
$pdo->exec(kp_points_sql('INSERT OR REPLACE INTO kp_points_wallet (user_id, balance, total_earned, total_spent) VALUES (10, 50, 50, 0)'));
kp_wheel_admin_save_config($pdo, [
    'is_active' => 1, 'cost_x1' => 10, 'cost_x10' => 90, 'mail_expire_days' => 30,
    'miss_pct' => '100', 'gray_pct' => '0', 'green_pct' => '0', 'purple_pct' => '0', 'gold_pct' => '0', 'red_pct' => '0',
], 'point');
kp_wheel_admin_save_prize($pdo, ['wheel_pool' => 'point', 'rarity' => 'gray', 'reward_kind' => 'xu', 'amount' => 1000, 'is_active' => 1]);
kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('5', 32), 'point');
lwt_ok(
    kp_wheel_user_pity($pdo, 10, 'point')['pity_count'] === 1 && kp_wheel_user_pity($pdo, 10, 'ticket')['pity_count'] === 0,
    'Point wheel spin increments Point pity only and NEVER touches Ticket Red pity'
);

echo "PASS: lucky wheel Spin Tickets, Soft/Hard Red Pity, item_attr, and MyISAM-safe shop smoke suite\n";
