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

// 7. 3-UI Wheel & security guard assertions
$wheelPage = (string) file_get_contents(KP_ROOT . '/app/pages/lucky-wheel.php');
foreach (['data-wheel-mode="matrix"', 'data-wheel-mode="circle"', 'data-wheel-mode="strip"'] as $modeAttr) {
    lwm_ok(strpos($wheelPage, $modeAttr) !== false, 'lucky wheel exposes UI mode ' . $modeAttr);
}
$spinApi = (string) file_get_contents(KP_ROOT . '/app/api/lucky-wheel-spin.php');
lwm_ok(strpos($spinApi, 'kp_csrf_check') !== false && strpos($spinApi, 'kp_limit') !== false && strpos($spinApi, 'kp_wheel_execute_spin') !== false, 'spin API enforces CSRF, rate-limit, and atomic spin engine');

foreach (['app/admin/lucky-wheel.php', 'app/admin/mailbox.php'] as $adminFile) {
    $src = (string) file_get_contents(KP_ROOT . '/' . $adminFile);
    lwm_ok(strpos($src, "kp_admin_require('/quan-tri/dang-nhap', ['admin'])") !== false && strpos($src, 'kp_admin_csrf_valid') !== false, 'admin guard & CSRF in ' . $adminFile);
}

echo "PASS: lucky wheel and web mailbox smoke suite\n";
