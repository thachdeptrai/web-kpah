<?php
/**
 * Unit & Two-Schema Integration Smoke Suite for Auto-Approved Point Exchange -> Hòm thư (kpah_mail).
 * Run: php tests/points_mailbox_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));
require_once KP_ROOT . '/app/includes/config_loader.php';
require_once KP_ROOT . '/app/includes/security.php';
require_once KP_ROOT . '/app/includes/loyalty_points.php';
require_once KP_ROOT . '/app/includes/points_reward_admin.php';

function pm_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, 'FAIL: ' . $msg . PHP_EOL);
        exit(1);
    }
    echo 'PASS: ' . $msg . PHP_EOL;
}

// 1. SQL routing qualifies kp_points_reward_mail_payload into kpah_points without altering literals
pm_ok(
    kp_points_sql('SELECT * FROM kp_points_reward_mail_payload WHERE reward_id = ?', 'kpah_points')
    === 'SELECT * FROM `kpah_points`.`kp_points_reward_mail_payload` WHERE reward_id = ?',
    'kp_points_sql routes kp_points_reward_mail_payload to kpah_points'
);
pm_ok(
    kp_points_sql("SELECT 'FROM kp_points_reward_mail_payload' AS note FROM kp_points_rewards", 'kpah_points')
    === "SELECT 'FROM kp_points_reward_mail_payload' AS note FROM `kpah_points`.`kp_points_rewards`",
    'kp_points_sql preserves quoted literal mentioning reward_mail_payload'
);

// 2. Payload validation rules (data_shop block, empty bundle block, multi-item equip limit, valid formats)
$fakeCatalog = [
    'potions' => [14 => ['id' => 14, 'name' => 'Hoa tuyet', 'icon' => '/res/images_potion/14.png']],
    'gems' => [266 => ['id' => 266, 'name' => 'Ngoc rong 7 sao', 'icon' => '/res/images_gem/50.png']],
    'items' => [616 => ['id' => 616, 'name' => 'Dai Bach Thu', 'icon_id' => 616, 'icon' => '/res/icon/616.png']],
    'attributes' => [
        4 => ['id' => 4, 'name' => 'Sức mạnh', 'percent' => false, 'min' => 1, 'max' => 127, 'display_multiplier' => 1],
        33 => ['id' => 33, 'name' => 'Sinh lực', 'percent' => false, 'min' => 1, 'max' => 127, 'display_multiplier' => 1000],
    ],
];

$equipWithOpts = kp_points_mailbox_payload_input([
    'delivery_mode' => 'mailbox',
    'mail_reward_kind' => 'item',
    'mail_ref_id' => '616',
    'mail_amount' => '1',
    'mail_item_class' => '-1',
    'mail_is_locked' => '1',
    'mail_expire_days' => '0',
    'mail_item_options' => '[{"id":4,"param":20},{"id":33,"param":5}]',
], $fakeCatalog);
pm_ok(
    $equipWithOpts['item_attr'] === '4-20;33-5'
    && strpos($equipWithOpts['auto_option_lines'], '#4 Sức mạnh +20') !== false
    && strpos($equipWithOpts['auto_option_lines'], '#33 Sinh lực +5.000') !== false,
    'equip item_options validates, serializes item_attr, and formats auto_option_lines cleanly'
);

foreach ([
    ['[{"id":99,"param":10}]', 'unknown attribute ID'],
    ['[{"id":4,"param":999}]', 'byte attribute > max 127'],
    ['[{"id":4,"param":10},{"id":4,"param":20}]', 'duplicate attribute ID'],
] as [$badJson, $label]) {
    $caughtBad = false;
    try {
        kp_points_mailbox_payload_input([
            'delivery_mode' => 'mailbox',
            'mail_reward_kind' => 'item',
            'mail_ref_id' => '616',
            'mail_item_options' => $badJson,
        ], $fakeCatalog);
    } catch (RuntimeException $e) {
        $caughtBad = true;
    }
    pm_ok($caughtBad, 'rejects invalid equip option (' . $label . ')');
}

$shopBlocked = false;
try {
    kp_points_mailbox_payload_input([
        'delivery_mode' => 'mailbox',
        'item_source' => 'data_shop',
        'mail_reward_kind' => 'item',
        'mail_ref_id' => '616',
    ], $fakeCatalog);
} catch (RuntimeException $e) {
    $shopBlocked = true;
}
pm_ok($shopBlocked, 'auto-mailbox rejects data_shop item_source safely');

$emptyBundleBlocked = false;
try {
    kp_points_mailbox_payload_input([
        'delivery_mode' => 'mailbox',
        'mail_reward_kind' => 'bundle',
    ], $fakeCatalog);
} catch (RuntimeException $e) {
    $emptyBundleBlocked = true;
}
pm_ok($emptyBundleBlocked, 'empty bundle payload is rejected');

$tooManyEquips = false;
try {
    kp_points_mailbox_payload_input([
        'delivery_mode' => 'mailbox',
        'mail_reward_kind' => 'item',
        'mail_ref_id' => '616',
        'mail_amount' => '11',
    ], $fakeCatalog);
} catch (RuntimeException $e) {
    $tooManyEquips = true;
}
pm_ok($tooManyEquips, 'equip quantity > 10 is rejected');

$potionCombo = kp_points_mailbox_payload_input([
    'delivery_mode' => 'mailbox',
    'mail_reward_kind' => 'potion',
    'mail_ref_id' => '14',
    'mail_amount' => '5',
    'mail_attach_luong' => '100',
    'mail_extra_attachments' => 'G:266:1:1; I:616:-1:1:7',
    'mail_box_expire_days' => '30',
], $fakeCatalog);
$builtCombo = kp_points_mailbox_to_mail_reward($potionCombo);
pm_ok(
    $builtCombo['potion_id'] === 14
    && $builtCombo['potion_qty'] === 5
    && $builtCombo['luong'] === 100
    && $builtCombo['extra_attachments'] === 'G:266:1:1;I:616:-1:1:7',
    'combo mailbox payload converts cleanly to kp_mailbox_insert_for_char format'
);

// 3. Real Two-Schema (main + kpah_points) SQLite integration test exercising kp_points_redeem()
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

    // Main game schema tables (matching exact production column names)
    $pdo->exec('CREATE TABLE team_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, ban INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE tob_char (id INTEGER PRIMARY KEY AUTOINCREMENT, charname TEXT NOT NULL, `class` INTEGER DEFAULT 0, lastLv INTEGER DEFAULT 50, userId INTEGER NOT NULL, ban INTEGER NOT NULL DEFAULT 0, del INTEGER NOT NULL DEFAULT 1)');
    $pdo->exec('CREATE TABLE data_potion (id INTEGER PRIMARY KEY, idImage INTEGER NOT NULL, name TEXT NOT NULL, name2 TEXT NOT NULL DEFAULT "")');
    $pdo->exec('CREATE TABLE data_item (id INTEGER PRIMARY KEY, name TEXT NOT NULL, type INTEGER NOT NULL DEFAULT 0, level INTEGER NOT NULL DEFAULT 1, gender INTEGER NOT NULL DEFAULT 0, xstart INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE data_attribute (id INTEGER PRIMARY KEY, name TEXT NOT NULL, ispercent INTEGER NOT NULL DEFAULT 0, decript TEXT NOT NULL DEFAULT "")');
    $pdo->exec("INSERT INTO team_user (id, username, ban) VALUES (10, 'heroacc', 0), (20, 'otheracc', 0), (30, 'bannedacc', 1)");
    $pdo->exec("INSERT INTO tob_char (id, charname, `class`, lastLv, userId, ban, del) VALUES (101, 'KiemKhach', 0, 95, 10, 0, 1), (202, 'OtherHero', 1, 70, 20, 0, 1), (301, 'BanHero', 0, 50, 30, 0, 1)");
    $pdo->exec("INSERT INTO data_potion (id, idImage, name) VALUES (14, 14, 'Hoa Tuyết')");
    $pdo->exec("INSERT INTO data_item (id, name, type, level, xstart) VALUES (616, 'Đại Bạch Thử', 26, 1, 616)");
    $pdo->exec("INSERT INTO data_attribute (id, name, ispercent, decript) VALUES (4, 'Sức mạnh', 0, ''), (33, 'Sinh lực', 0, '')");

    // kpah_points tables
    $pdo->exec(kp_points_sql('CREATE TABLE kp_points_wallet (user_id INTEGER PRIMARY KEY, balance INTEGER NOT NULL DEFAULT 0, total_earned INTEGER NOT NULL DEFAULT 0, total_spent INTEGER NOT NULL DEFAULT 0, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)'));
    $pdo->exec(kp_points_sql('CREATE TABLE kp_points_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, points_delta INTEGER NOT NULL, source_type TEXT NOT NULL, source_ref TEXT NOT NULL, amount_vnd INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT "", created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (source_type, source_ref))'));
    $pdo->exec(kp_points_sql('CREATE TABLE kp_points_rewards (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, description TEXT DEFAULT "", points_cost INTEGER NOT NULL, stock INTEGER DEFAULT NULL, delivery_type TEXT NOT NULL DEFAULT "manual", is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP)'));
    $pdo->exec(kp_points_sql('CREATE TABLE kp_points_redemptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, reward_id INTEGER NOT NULL, reward_title TEXT NOT NULL, points_cost INTEGER NOT NULL, request_token TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT "pending", admin_note TEXT NOT NULL DEFAULT "", created_at TEXT DEFAULT CURRENT_TIMESTAMP)'));
    $pdo->exec(kp_points_sql('CREATE TABLE kp_points_redemption_control (id INTEGER PRIMARY KEY, is_enabled INTEGER NOT NULL DEFAULT 1, changed_by INTEGER DEFAULT NULL)'));
    $pdo->exec(kp_points_sql('INSERT INTO kp_points_redemption_control (id, is_enabled) VALUES (1, 1)'));
    $pdo->exec(kp_points_sql('INSERT INTO kp_points_wallet (user_id, balance, total_earned, total_spent) VALUES (10, 500, 1000, 0), (30, 500, 1000, 0)'));

    kp_points_mailbox_ensure_table($pdo);
    kp_mailbox_ensure_tables($pdo);

    // Insert an auto-mailbox Potion+Combo reward (cost 100 Points, stock 2)
    $pdo->prepare(kp_points_sql('INSERT INTO kp_points_rewards (title, description, points_cost, stock, delivery_type, is_active) VALUES (?, ?, ?, ?, ?, 1)'))
        ->execute(['Combo Hoa Tuyết + Lượng', 'Tự động gửi vào Hòm thư', 100, 2, 'mailbox']);
    $autoId = (int) $pdo->lastInsertId();
    kp_points_mailbox_save($pdo, $autoId, $potionCombo);

    // Insert a legacy manual reward (cost 50 Points)
    $pdo->prepare(kp_points_sql('INSERT INTO kp_points_rewards (title, description, points_cost, stock, delivery_type, is_active) VALUES (?, ?, ?, ?, ?, 1)'))
        ->execute(['Gói Thủ Công', 'Chờ admin duyệt', 50, null, 'manual']);
    $manualId = (int) $pdo->lastInsertId();

    // Check resolved icon for Potion fallback when display icon_id is absent
    $resolvedIcon = kp_points_reward_resolved_icon([], $potionCombo, $fakeCatalog);
    pm_ok($resolvedIcon === '/res/images_potion/14.png', 'resolved reward icon automatically uses potion sprite');

    // Wrong character owner rejected BEFORE Point/mail mutation
    $wrongChar = false;
    try {
        kp_points_redeem(10, $autoId, str_repeat('a', 32), 202, $pdo);
    } catch (RuntimeException $e) {
        $wrongChar = true;
    }
    pm_ok($wrongChar, 'foreign character rejected before touching Points or kpah_mail');

    // Banned account rejected BEFORE Point/mail mutation
    $bannedBlocked = false;
    try {
        kp_points_redeem(30, $autoId, str_repeat('b', 32), 301, $pdo);
    } catch (RuntimeException $e) {
        $bannedBlocked = true;
    }
    pm_ok($bannedBlocked, 'banned account blocked inside kp_points_redeem');

    // Valid auto-mailbox redemption -> immediate fulfilled + kpah_mail inserted atomically
    $tok = str_repeat('c', 32);
    $rid = kp_points_redeem(10, $autoId, $tok, 101, $pdo);
    $red = $pdo->query(kp_points_sql('SELECT status, admin_note FROM kp_points_redemptions WHERE id = ' . $rid))->fetch();
    pm_ok($red['status'] === 'fulfilled' && strpos((string) $red['admin_note'], 'KiemKhach') !== false && strpos((string) $red['admin_note'], 'Hòm thư #') !== false, 'auto-mailbox redemption immediately sets status=fulfilled with character & mail ID note');

    $wal = $pdo->query(kp_points_sql('SELECT balance, total_spent FROM kp_points_wallet WHERE user_id = 10'))->fetch();
    pm_ok((int) $wal['balance'] === 400 && (int) $wal['total_spent'] === 100, 'wallet debited exact 100 Points');
    $stLeft = (int) $pdo->query(kp_points_sql('SELECT stock FROM kp_points_rewards WHERE id = ' . $autoId))->fetchColumn();
    pm_ok($stLeft === 1, 'finite reward stock decremented cleanly');

    $mail = $pdo->query('SELECT * FROM kpah_mail ORDER BY id DESC LIMIT 1')->fetch();
    pm_ok(
        $mail
        && (int) $mail['mail_type'] === KP_MAIL_TYPE_POINTS
        && $mail['sender_name'] === 'Đổi Point'
        && (int) $mail['recipient_char_id'] === 101
        && (int) $mail['attach_potion_id'] === 14
        && (int) $mail['attach_potion_qty'] === 5
        && (int) $mail['attach_luong'] === 100
        && $mail['extra_attachments'] === 'G:266:1:1;I:616:-1:1:7'
        && (int) $mail['is_claimed'] === 0,
        'kpah_mail row delivered with KP_MAIL_TYPE_POINTS and full combo attachments'
    );

    // Player web mailbox sees the delivered Đổi Point mail immediately
    $inbox = kp_mailbox_list_for_user($pdo, 10, 101, 'unclaimed');
    pm_ok(count($inbox['mails']) === 1 && $inbox['mails'][0]['source_label'] === 'Đổi Point' && $inbox['mails'][0]['source_slug'] === 'points', 'player /hom-thu lists Đổi Point mail with source_label=Đổi Point');

    // Idempotent replay with same request_token -> zero double-charge, zero duplicate mail
    $ridReplay = kp_points_redeem(10, $autoId, $tok, 101, $pdo);
    $mailCnt = (int) $pdo->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn();
    $balNow = (int) $pdo->query(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = 10'))->fetchColumn();
    pm_ok($ridReplay === $rid && $mailCnt === 1 && $balNow === 400, 'replay token is idempotent and prevents duplicate mail');

    // Admin cannot reject or double-process auto-fulfilled order
    $rejectAutoBlocked = false;
    try {
        kp_points_review_redemption($rid, 1, 'rejected', 'Không thể hủy', $pdo);
    } catch (RuntimeException $e) {
        $rejectAutoBlocked = true;
    }
    pm_ok($rejectAutoBlocked, 'auto-fulfilled redemption cannot be rejected or refunded');

    // Save an equipment reward with real custom options & verify mailbox + hydration
    $pdo->prepare(kp_points_sql('INSERT INTO kp_points_rewards (title, description, points_cost, stock, delivery_type, is_active) VALUES (?, ?, ?, ?, ?, 1)'))
        ->execute(['Đại Bạch Thử VIP', 'Full options thật', 150, 3, 'mailbox']);
    $equipRewardId = (int) $pdo->lastInsertId();
    kp_points_mailbox_save($pdo, $equipRewardId, $equipWithOpts);

    $loadedMap = kp_points_mailbox_all($pdo, [['id' => $equipRewardId]]);
    pm_ok(
        isset($loadedMap[$equipRewardId])
        && $loadedMap[$equipRewardId]['item_attr'] === '4-20;33-5'
        && in_array('#4 Sức mạnh +20', $loadedMap[$equipRewardId]['item_attr_labels'], true)
        && in_array('#33 Sinh lực +5.000', $loadedMap[$equipRewardId]['item_attr_labels'], true),
        'kp_points_mailbox_all hydrates item_attr_labels and options_json from SQLite/MySQL'
    );

    $equipRid = kp_points_redeem(10, $equipRewardId, str_repeat('e', 32), 101, $pdo);
    $equipMail = $pdo->query("SELECT attach_item_id, attach_item_attr FROM kpah_mail WHERE title = 'Quà Đổi Point #" . $equipRid . "' LIMIT 1")->fetch();
    pm_ok($equipMail && (int) $equipMail['attach_item_id'] === 616 && $equipMail['attach_item_attr'] === '4-20;33-5', 'kpah_mail receives exact attach_item_attr from Point Shop equip reward');

    // Legacy manual reward still enters pending cleanly without creating kpah_mail
    $manualRid = kp_points_redeem(10, $manualId, str_repeat('d', 32), 101, $pdo);
    $manualStatus = $pdo->query(kp_points_sql('SELECT status FROM kp_points_redemptions WHERE id = ' . $manualRid))->fetchColumn();
    pm_ok($manualStatus === 'pending' && (int) $pdo->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn() === 2, 'manual reward preserves legacy pending flow without premature mail');

    // Verify auto-ALTER upgrade on pre-existing kp_points_reward_mail_payload missing item_attr
    $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($ptsSchema !== '') {
        $legacyPdo->exec('ATTACH DATABASE ":memory:" AS `' . $ptsSchema . '`');
    }
    $legacyPdo->exec(kp_points_sql('CREATE TABLE kp_points_reward_mail_payload (reward_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, reward_kind TEXT NOT NULL DEFAULT "item", ref_id INTEGER NOT NULL DEFAULT -1, amount INTEGER NOT NULL DEFAULT 1, item_class INTEGER NOT NULL DEFAULT -1, is_locked INTEGER NOT NULL DEFAULT 0, expire_days INTEGER NOT NULL DEFAULT 0, attach_xu INTEGER NOT NULL DEFAULT 0, attach_luong INTEGER NOT NULL DEFAULT 0, attach_luong_lock INTEGER NOT NULL DEFAULT 0, extra_attachments TEXT NOT NULL DEFAULT "", mail_expire_days INTEGER NOT NULL DEFAULT 30)'));
    kp_points_mailbox_ensure_table($legacyPdo);
    pm_ok(kp_points_mailbox_has_attr_column($legacyPdo), 'ensure_table upgrades older kp_points_reward_mail_payload missing item_attr');

    // Deleting an unused mailbox reward removes both rewards row and payload row
    $pdo->prepare(kp_points_sql('INSERT INTO kp_points_rewards (title, points_cost, delivery_type, is_active) VALUES (?, ?, ?, 1)'))
        ->execute(['Unused Auto Reward', 99, 'mailbox']);
    $unusedId = (int) $pdo->lastInsertId();
    kp_points_mailbox_save($pdo, $unusedId, $potionCombo);
    kp_points_admin_delete_reward($pdo, $unusedId);
    pm_ok(kp_points_mailbox_for_reward($pdo, $unusedId) === null, 'deleting unused auto-mailbox reward cleans up kp_points_reward_mail_payload');
} else {
    echo "SKIP: pdo_sqlite not loaded\n";
}

// 4. Static CSP & security assertions on touched files
foreach ([
    'app/includes/points_mailbox.php',
    'app/topup/admin/points.php',
    'assets/js/points-mailbox-picker.js',
] as $file) {
    $src = (string) file_get_contents(KP_ROOT . '/' . $file);
    pm_ok(!preg_match('/\bstyle\s*=|\.style\.|\bonsubmit\s*=|\bonclick\s*=|\.innerHTML\s*=/', $src), 'strict CSP safe (no inline style/handler/innerHTML): ' . $file);
}
$playerSrc = (string) file_get_contents(KP_ROOT . '/app/topup/points.php');
pm_ok(strpos($playerSrc, '$user=kp_topup_user()') !== false && strpos($playerSrc, 'kp_points_audit_list($db,$userId') !== false, 'player route invariants intact');
$adminSrc = (string) file_get_contents(KP_ROOT . '/app/topup/admin/points.php');
pm_ok(
    strpos($adminSrc, 'point-mailbox-options-box') !== false
    && strpos($adminSrc, 'point-reward-edit-drawer') !== false
    && strpos($adminSrc, 'LIMIT 25') !== false
    && strpos($adminSrc, 'LIMIT 20') !== false,
    'admin points page renders inline options builder and compacted drawers/logs'
);

echo "PASS: Point auto-mailbox smoke suite\n";
