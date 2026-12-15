<?php
/**
 * Offline unit & structural smoke suite for Web Mailbox & 3-Mode Lucky Wheel.
 * Run: php tests/lucky_wheel_mailbox_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));
require_once KP_ROOT . '/app/includes/config_loader.php';
require_once KP_ROOT . '/app/includes/security.php';
require_once KP_ROOT . '/app/includes/lucky_wheel.php';

function lwm_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, 'FAIL: ' . $msg . PHP_EOL);
        exit(1);
    }
    echo 'PASS: ' . $msg . PHP_EOL;
}

// 1. Routes & scopes
$routes = require KP_ROOT . '/config/routes.php';
foreach ([
    '/hom-thu' => ['app/pages/mailbox.php', 'player'],
    '/vong-quay' => ['app/pages/lucky-wheel.php', 'player'],
    '/api/lucky-wheel-spin' => ['app/api/lucky-wheel-spin.php', 'player'],
    '/quan-tri/vong-quay' => ['app/admin/lucky-wheel.php', 'admin'],
    '/quan-tri/hom-thu' => ['app/admin/mailbox.php', 'admin'],
] as $url => [$file, $scope]) {
    lwm_ok(isset($routes['routes'][$url]), 'route registered ' . $url);
    lwm_ok($routes['routes'][$url]['file'] === $file, 'route file ' . $url);
    lwm_ok($routes['routes'][$url]['scope'] === $scope, 'route scope ' . $url);
    lwm_ok(is_file(KP_ROOT . '/' . $file), 'handler file exists ' . $file);
}

// 2. Gem catalog integrity
$gems = require KP_ROOT . '/app/includes/gem_catalog.php';
lwm_ok(is_array($gems) && count($gems) >= 250 && isset($gems[266]), 'gem_catalog loaded 250+ GemTemplates');

// 3. Probability engine: 80% miss + 10/5/3/1.5/0.5% color buckets
$cfg = [
    'miss_bp' => 8000,
    'gray_bp' => 1000,
    'green_bp' => 500,
    'purple_bp' => 300,
    'gold_bp' => 150,
    'red_bp' => 50,
];
$prizes = [
    ['id' => 1, 'title' => 'Xam 1', 'rarity' => 'gray', 'is_active' => 1, 'stock' => null],
    ['id' => 2, 'title' => 'Xam 2', 'rarity' => 'gray', 'is_active' => 1, 'stock' => 5],
    ['id' => 3, 'title' => 'Luc 1', 'rarity' => 'green', 'is_active' => 1, 'stock' => null],
    ['id' => 4, 'title' => 'Tim 1', 'rarity' => 'purple', 'is_active' => 1, 'stock' => null],
    ['id' => 5, 'title' => 'Vang 1', 'rarity' => 'gold', 'is_active' => 1, 'stock' => 2],
    ['id' => 6, 'title' => 'Do 1', 'rarity' => 'red', 'is_active' => 1, 'stock' => 1],
    ['id' => 7, 'title' => 'Do 2', 'rarity' => 'red', 'is_active' => 1, 'stock' => 1],
];
$odds = kp_wheel_compute_odds($cfg, $prizes);
$sumUnits = $odds['miss_units'] + array_sum(array_column($odds['prizes'], 'micro_units'));
lwm_ok($sumUnits === 1000000, 'total probability equals exact 1,000,000 micro-units (100%)');
lwm_ok($odds['miss_units'] === 800000, 'default miss pool is exact 80.00% when all 5 tiers populated');
lwm_ok($odds['prizes'][0]['micro_units'] === 50000 && $odds['prizes'][1]['micro_units'] === 50000, '2 gray items split 10% into 5% + 5%');
lwm_ok($odds['prizes'][5]['micro_units'] === 2500 && $odds['prizes'][6]['micro_units'] === 2500, '2 red items split 0.5% into 0.25% + 0.25%');

// 4. Stock exhaustion rolls unused tier % into miss without inflating rare items!
$prizes[5]['stock'] = 0;
$prizes[6]['stock'] = 0;
$oddsDepleted = kp_wheel_compute_odds($cfg, $prizes);
lwm_ok($oddsDepleted['miss_units'] === 805000, 'exhausted red tier (0.5%) rolls safely into miss (80.5%)');
lwm_ok($oddsDepleted['prizes'][4]['micro_units'] === 15000, 'gold tier stays at 1.50% and never inflates');
lwm_ok($oddsDepleted['prizes'][5]['micro_units'] === 0 && $oddsDepleted['prizes'][6]['micro_units'] === 0, 'out-of-stock red items have 0% drop chance');

// 5. Extra attachment parser parity with Java MailRecord
$parsedExtra = kp_mailbox_parse_extra_strict('P:14:20; G:266:1:1; I:616:-1:1:7');
lwm_ok(count($parsedExtra) === 3 && kp_mailbox_encode_extra($parsedExtra) === 'P:14:20;G:266:1:1;I:616:-1:1:7', 'extra_attachments round-trip matches Java format');

$badRejected = false;
try {
    kp_mailbox_parse_extra_strict('BAD:1:2');
} catch (InvalidArgumentException $e) {
    $badRejected = true;
}
lwm_ok($badRejected, 'invalid extra_attachments token rejected');

// 6. Prize -> kpah_mail reward conversion
$equipReward = kp_wheel_prize_to_mail_reward([
    'reward_kind' => 'item', 'amount' => 2, 'ref_id' => 616,
    'item_class' => -1, 'is_locked' => 1, 'expire_days' => 7,
]);
lwm_ok($equipReward['item_id'] === 616 && $equipReward['item_days'] === 7 && $equipReward['extra_attachments'] === 'I:616:-1:1:7', 'multi-item wheel prize converts cleanly to kpah_mail fields');

// 7. 3-UI Wheel, CSP cleanliness & security guard assertions
$wheelPage = (string) file_get_contents(KP_ROOT . '/app/pages/lucky-wheel.php');
foreach (['data-wheel-mode="matrix"', 'data-wheel-mode="circle"', 'data-wheel-mode="strip"', 'id="mw-sound-toggle"', 'data-demo-trigger="1"', 'data-demo-trigger="10"', 'id="mw-pity-progress"'] as $modeAttr) {
    lwm_ok(strpos($wheelPage, $modeAttr) !== false, 'lucky wheel exposes UI control ' . $modeAttr);
}
lwm_ok(strpos($wheelPage, '<link rel="stylesheet"') === false, 'lucky wheel CSS is loaded in <head>, not <body>');
$mailboxPage = (string) file_get_contents(KP_ROOT . '/app/pages/mailbox.php');
lwm_ok(strpos($mailboxPage, '<link rel="stylesheet"') === false, 'mailbox CSS is loaded in <head>, not <body>');

$spinApi = (string) file_get_contents(KP_ROOT . '/app/api/lucky-wheel-spin.php');
lwm_ok(
    function_exists('kp_rate_limit')
    && strpos($spinApi, 'kp_csrf_check') !== false
    && strpos($spinApi, 'kp_rate_limit(') !== false
    && strpos($spinApi, 'kp_limit(') === false
    && strpos($spinApi, 'kp_player_api_user_id()') !== false
    && strpos($spinApi, 'kp_wheel_execute_spin') !== false,
    'spin API uses real kp_rate_limit(), kp_player_api_user_id(), CSRF, and atomic spin engine'
);

foreach (['app/admin/lucky-wheel.php', 'app/admin/mailbox.php'] as $adminFile) {
    $src = (string) file_get_contents(KP_ROOT . '/' . $adminFile);
    lwm_ok(strpos($src, "kp_admin_require('/quan-tri/dang-nhap', ['admin'])") !== false && strpos($src, 'kp_admin_csrf_valid') !== false, 'admin guard & CSRF in ' . $adminFile);
}

foreach ([
    'app/pages/lucky-wheel.php',
    'app/pages/mailbox.php',
    'app/admin/lucky-wheel.php',
    'app/admin/mailbox.php',
    'assets/js/lucky-wheel.js',
    'assets/js/admin-reward-picker.js',
] as $cspFile) {
    $content = (string) file_get_contents(KP_ROOT . '/' . $cspFile);
    lwm_ok(
        !preg_match('/\bstyle\s*=|\.style\.|\bonsubmit\s*=|\bonclick\s*=|\.innerHTML\s*=/', $content),
        'strict CSP compliance (no inline style/handler/innerHTML) in ' . $cspFile
    );
}

// 8. Separate kpah_points schema routing via kp_wheel_sql()
lwm_ok(
    kp_wheel_sql('SELECT * FROM kp_lucky_wheel_config WHERE id = 1', 'kpah_points')
    === 'SELECT * FROM `kpah_points`.`kp_lucky_wheel_config` WHERE id = 1',
    'kp_wheel_sql qualifies kp_lucky_wheel_config into kpah_points'
);
lwm_ok(
    kp_wheel_sql("SELECT 'FROM kp_lucky_wheel_prizes' AS note FROM kp_lucky_wheel_prizes", 'kpah_points')
    === "SELECT 'FROM kp_lucky_wheel_prizes' AS note FROM `kpah_points`.`kp_lucky_wheel_prizes`",
    'kp_wheel_sql never rewrites table names inside SQL string literals'
);
lwm_ok(
    strpos(kp_wheel_sql("SHOW TABLES LIKE 'kp_lucky_wheel_spins'", 'kpah_points'), "TABLE_SCHEMA='kpah_points'") !== false,
    'kp_wheel_sql rewrites SHOW TABLES LIKE to information_schema for kpah_points'
);

// 9. Real TWO-SCHEMA (main=`kpah` + attached `kpah_points`) PDO execution test against exact tob_char (`class`, no `clazz`) & team_user schema
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $ptsSchema = kp_points_schema_name();
    if ($ptsSchema !== '') {
        $pdo->exec('ATTACH DATABASE ":memory:" AS `' . $ptsSchema . '`');
    }

    // Exact production column names from tests/fixtures/schema.sql (`class`, NOT `clazz`; `charname`, NOT `name`)
    $pdo->exec("CREATE TABLE team_user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        userid TEXT NOT NULL DEFAULT '',
        username TEXT NOT NULL,
        password TEXT NOT NULL DEFAULT '',
        ban INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE tob_char (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        charname TEXT NOT NULL,
        `class` INTEGER DEFAULT NULL,
        lastLv INTEGER DEFAULT 1,
        userId INTEGER DEFAULT NULL,
        ban INTEGER NOT NULL DEFAULT 0,
        del INTEGER NOT NULL DEFAULT 1
    )");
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
        note TEXT NOT NULL DEFAULT '',
        UNIQUE (source_type, source_ref)
    )"));

    $pdo->exec("INSERT INTO team_user (id, userid, username, ban) VALUES (10, 'u10', 'thachdz', 0), (11, 'u11', 'banneduser', 1)");
    $pdo->exec("INSERT INTO tob_char (id, charname, `class`, lastLv, userId, ban, del) VALUES
        (101, 'dizmegem', 2, 95, 10, 0, 1),
        (102, 'deletedchar', 1, 50, 10, 0, 0),
        (201, 'otherchar', 0, 80, 11, 0, 1)");
    $pdo->exec(kp_points_sql("INSERT INTO kp_points_wallet (user_id, balance, total_earned, total_spent) VALUES (10, 250, 250, 0)"));

    $userChars = kp_mailbox_user_characters($pdo, 10);
    lwm_ok(count($userChars) === 1 && $userChars[0]['charname'] === 'dizmegem' && (int) $userChars[0]['clazz'] === 2, 'kp_mailbox_user_characters queries tob_char.`class` AS clazz cleanly');

    // Configure 100% win rate on Red tier to deterministically test stock decrement, kpah_mail delivery & Hall of Fame
    kp_wheel_admin_save_config($pdo, [
        'is_active' => 1,
        'cost_x1' => 10,
        'cost_x10' => 90,
        'mail_expire_days' => 30,
        'miss_pct' => '0',
        'gray_pct' => '0',
        'green_pct' => '0',
        'purple_pct' => '0',
        'gold_pct' => '0',
        'red_pct' => '100',
    ]);
    $redPrizeId = kp_wheel_admin_save_prize($pdo, [
        'rarity' => 'red',
        'reward_kind' => 'gem',
        'ref_id' => 266,
        'amount' => 2,
        'is_locked' => 1,
        'stock' => '2',
        'is_active' => 1,
    ]);
    lwm_ok($redPrizeId > 0, 'admin saved custom Red gem prize with stock=2');

    // Execute x1 spin
    $tok1 = str_repeat('a', 32);
    $spin1 = kp_wheel_execute_spin($pdo, 10, 101, 1, $tok1);
    lwm_ok($spin1['ok'] === true && $spin1['replayed'] === false && $spin1['balance'] === 240 && $spin1['win_count'] === 1, 'x1 spin deducted 10 Points and won Red prize');

    // Replay same request_token -> idempotent, NO double charge!
    $replay1 = kp_wheel_execute_spin($pdo, 10, 101, 1, $tok1);
    lwm_ok($replay1['ok'] === true && $replay1['replayed'] === true && $replay1['balance'] === 240, 'idempotency token prevents double-charging Points');

    // Execute x10 spin (stock has 1 left -> 1 win + 9 safe miss fallbacks, deducts 90 Points -> balance 150)
    $tok2 = str_repeat('b', 32);
    $spin10 = kp_wheel_execute_spin($pdo, 10, 101, 10, $tok2);
    lwm_ok($spin10['ok'] === true && $spin10['balance'] === 150 && count($spin10['results']) === 10 && $spin10['win_count'] === 1, 'x10 spin depleted last stock=1 prize and rolled remaining 9 rolls safely into miss');

    // Verify Hall of Fame (Gold & Red ONLY — Purple must NOT be announced!) & non-Gold log pruning
    $pdo->exec(kp_wheel_sql("INSERT INTO kp_lucky_wheel_spins
        (request_token, batch_index, batch_size, user_id, char_id, char_name, points_spent, is_win, prize_id, prize_title, rarity, icon_url, mail_id)
        VALUES
        ('d1111111111111111111111111111111', 0, 1, 10, 101, 'dizmegem', 10, 1, 90, 'Qua Tim', 'purple', '', 501),
        ('d2222222222222222222222222222222', 0, 1, 10, 101, 'dizmegem', 10, 1, 91, 'Qua Vang', 'gold', '', 502)"));
    $fame = kp_wheel_hall_of_fame($pdo, 10);
    $fameRarities = array_column($fame, 'rarity');
    $hist = kp_wheel_user_history($pdo, 10, 30);
    lwm_ok(count($fame) === 3 && !in_array('purple', $fameRarities, true) && in_array('gold', $fameRarities, true) && in_array('red', $fameRarities, true), 'Hall of Fame ONLY announces Gold and Red wins (excludes Purple)');
    lwm_ok(count($hist) === 13, 'history recorded all 13 rolls before pruning');

    $pruned = kp_wheel_admin_prune_non_gold_logs($pdo);
    $histAfterPrune = kp_wheel_user_history($pdo, 10, 30);
    $remainingRarities = array_unique(array_column($histAfterPrune, 'rarity'));
    sort($remainingRarities);
    lwm_ok($pruned === 10 && count($histAfterPrune) === 3 && $remainingRarities === ['gold', 'red'], 'kp_wheel_admin_prune_non_gold_logs deletes all miss/gray/green/purple logs and keeps ONLY gold & red');

    // Verify mails arrived in kpah_mail and unclaimed gifts CANNOT be deleted
    $inbox = kp_mailbox_list_for_user($pdo, 10, 101, 'unclaimed');
    lwm_ok(count($inbox['mails']) === 2 && $inbox['mails'][0]['has_unclaimed'] === true, '2 wheel prizes delivered directly to kpah_mail for offline/online claim');
    $firstMailId = (int) $inbox['mails'][0]['id'];
    lwm_ok(kp_mailbox_delete_claimed_one($pdo, 10, $firstMailId) === false, 'unclaimed gift mail cannot be deleted from web mailbox');

    // Simulate in-game claim (is_claimed = 1) -> web delete now succeeds
    $pdo->prepare('UPDATE kpah_mail SET is_claimed = 1, is_read = 1 WHERE id = ?')->execute([$firstMailId]);
    lwm_ok(kp_mailbox_delete_claimed_one($pdo, 10, $firstMailId) === true, 'claimed mail can be cleaned up by character owner');

    // Verify Admin single-char & global mail broadcast
    $sentChar = kp_mailbox_admin_send_by_name($pdo, KP_MAIL_TYPE_ADMIN, 'Admin', 'DIZMEGEM', 'Qua den bu', 'Tang 500 luong', ['luong' => 500], 15);
    lwm_ok($sentChar['char_id'] === 101, 'admin send by case-insensitive charname works');
    $gid = kp_mailbox_admin_send_global($pdo, KP_MAIL_TYPE_GLOBAL, 'He thong', 'Qua toan sv', 'Tang 100k xu', 10, ['xu' => 100000], 7);
    lwm_ok($gid > 0, 'admin global mail broadcast created');
    $countsAfter = kp_mailbox_account_counts($pdo, 10);
    lwm_ok($countsAfter['unclaimed'] === 3, 'global mail auto-synced once into eligible character mailbox');

    // Verify insufficient Points & unowned character rejections leave balance untouched at 150
    $unownedRejected = false;
    try {
        kp_wheel_execute_spin($pdo, 10, 201, 1, str_repeat('c', 32));
    } catch (RuntimeException $e) {
        $unownedRejected = true;
    }
    lwm_ok($unownedRejected, 'spinning for another account character is rejected');
    $balStill = (int) $pdo->query(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = 10'))->fetchColumn();
    lwm_ok($balStill === 150, 'wallet balance untouched after rejected spin');

    // 10. 150-Spin Guaranteed Gold/Red Pity System tests (x1, x10 crossing 150, reset on hit, stock-out hold at 149, immune to log pruning)
    $pdo->exec(kp_points_sql('UPDATE kp_points_wallet SET balance = 500 WHERE user_id = 10'));
    kp_wheel_admin_save_config($pdo, [
        'is_active' => 1,
        'cost_x1' => 10,
        'cost_x10' => 90,
        'mail_expire_days' => 30,
        'miss_pct' => '100',
        'gray_pct' => '0',
        'green_pct' => '0',
        'purple_pct' => '0',
        'gold_pct' => '0',
        'red_pct' => '0',
    ]);
    $goldPrizeId = kp_wheel_admin_save_prize($pdo, [
        'rarity' => 'gold',
        'reward_kind' => 'luong',
        'amount' => 100,
        'is_active' => 1,
    ]);
    $redUnlimitedId = kp_wheel_admin_save_prize($pdo, [
        'rarity' => 'red',
        'reward_kind' => 'xu',
        'amount' => 500000,
        'is_active' => 1,
    ]);
    lwm_ok($goldPrizeId > 0 && $redUnlimitedId > 0, 'added Gold & Red prizes for 150-spin pity test');

    // Set pity to 148 -> roll #149 misses (pity=149), roll #150 MUST trigger 100% Gold/Red & reset pity to 0!
    $pdo->exec(kp_wheel_sql('UPDATE kp_lucky_wheel_pity SET pity_count = 148, total_pity_triggers = 0 WHERE user_id = 10'));
    $r149 = kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('e', 32));
    lwm_ok($r149['win_count'] === 0 && $r149['pity_count'] === 149 && $r149['pity_target'] === 150, 'roll #149 increments pity_count cleanly to 149/150');

    // Pruning non-Gold logs MUST NOT reset player pity_count!
    kp_wheel_admin_prune_non_gold_logs($pdo);
    $pityAfterPrune = kp_wheel_user_pity($pdo, 10);
    lwm_ok($pityAfterPrune['pity_count'] === 149 && $pityAfterPrune['pity_target'] === 150, 'pruning spin logs preserves player pity_count=149');

    $r150 = kp_wheel_execute_spin($pdo, 10, 101, 1, str_repeat('f', 32));
    $hit150 = $r150['results'][0];
    lwm_ok(
        $r150['win_count'] === 1
        && $hit150['is_win'] === true
        && $hit150['is_pity'] === true
        && in_array($hit150['rarity'], ['gold', 'red'], true)
        && $r150['pity_count'] === 0,
        '150th real spin guarantees 100% Gold or Red prize even at 100% miss rate and resets pity to 0'
    );

    // x10 crossing 150: start at 145 -> roll index 4 triggers pity (150th) & remaining 5 rolls leave pity_count = 5!
    $pdo->exec(kp_wheel_sql('UPDATE kp_lucky_wheel_pity SET pity_count = 145 WHERE user_id = 10'));
    $rCross = kp_wheel_execute_spin($pdo, 10, 101, 10, '1234567890abcdef1234567890abcdef');
    lwm_ok(
        $rCross['win_count'] === 1
        && $rCross['results'][4]['is_pity'] === true
        && in_array($rCross['results'][4]['rarity'], ['gold', 'red'], true)
        && $rCross['pity_count'] === 5,
        'x10 spin starting at 145 triggers guaranteed Gold/Red on 5th roll and carries 5 rolls toward next cycle'
    );

    // Stock-out protection: if 0 Gold & 0 Red in stock at 149, pity holds safely at 149 (never wasted)
    $pdo->exec(kp_wheel_sql("UPDATE kp_lucky_wheel_prizes SET stock = 0 WHERE rarity IN ('gold', 'red')"));
    kp_wheel_admin_save_prize($pdo, ['rarity' => 'gray', 'reward_kind' => 'xu', 'amount' => 1000, 'is_active' => 1]);
    $pdo->exec(kp_wheel_sql('UPDATE kp_lucky_wheel_pity SET pity_count = 149 WHERE user_id = 10'));
    $rHold = kp_wheel_execute_spin($pdo, 10, 101, 1, 'abcdef1234567890abcdef1234567890');
    lwm_ok($rHold['pity_count'] === 149, 'when 0 Gold/Red in stock, 150th roll holds pity at 149 instead of wasting it');
} else {
    echo "SKIP: pdo_sqlite extension not loaded\n";
}

echo "PASS: lucky wheel and web mailbox smoke suite\n";
