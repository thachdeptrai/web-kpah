<?php
/**
 * Isolated VND-to-Luong Mailbox delivery integration & security regression tests.
 * Uses SQLite in-memory DB and temp journal directory (never touches live MariaDB or balances).
 * Run: php tests/vnd_exchange_mailbox_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));

$tmpStorage = sys_get_temp_dir() . '/kpah_vnd_mail_test_' . bin2hex(random_bytes(6));
if (!@mkdir($tmpStorage, 0750, true) && !is_dir($tmpStorage)) {
    fwrite(STDERR, "FAIL: cannot create temp journal dir\n");
    exit(1);
}

$testDb = new PDO('sqlite::memory:');
$testDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function kp_db(): PDO
{
    global $testDb;
    return $testDb;
}
function kp_config($key = null, $default = null)
{
    if ($key === 'points_db.name') return '';
    return $default;
}
function kp_log($msg, $e = null) {}
function kp_topup_root(): string
{
    global $tmpStorage;
    return $tmpStorage;
}
function kp_topup_read_file(string $path)
{
    if (!is_file($path)) return null;
    $raw = file_get_contents($path);
    return is_string($raw) ? json_decode($raw, true) : null;
}
function kp_topup_write_file(string $path, array $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $ok = file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($ok === false) {
        throw new RuntimeException('Cannot write test journal');
    }
}
function kp_card_packages(): array
{
    return [
        10000 => ['luong' => 100, 'luonglock' => 150],
        50000 => ['luong' => 550, 'luonglock' => 800],
    ];
}

// Stubs so wallet_vnd.php does not pull full topup_core / production config
$loadedTopupCore = true;
require_once KP_ROOT . '/app/includes/mailbox.php';

// Load wallet_vnd.php functions without executing topup_core.php (already stubbed above)
$walletCode = (string) file_get_contents(KP_ROOT . '/app/includes/wallet_vnd.php');
$walletCode = preg_replace('/^\s*<\?php/', '', $walletCode);
$walletCode = str_replace("require_once __DIR__.'/topup_core.php';", '', $walletCode);
$walletCode = str_replace("__DIR__.'/mailbox.php'", "'" . addslashes(KP_ROOT . '/app/includes/mailbox.php') . "'", $walletCode);
$walletCode = str_replace("__DIR__.'/user_center.php'", "'" . addslashes(KP_ROOT . '/app/includes/user_center.php') . "'", $walletCode);
eval($walletCode);

function vex_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

function vex_cleanup(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}

register_shutdown_function(static function () use ($tmpStorage): void {
    vex_cleanup($tmpStorage);
});

// Seed isolated game schema tables
$testDb->exec("CREATE TABLE team_user (id INTEGER PRIMARY KEY, username TEXT, ban INTEGER DEFAULT 0, vnd INTEGER DEFAULT 0)");
$testDb->exec("CREATE TABLE tob_char (id INTEGER PRIMARY KEY, charname TEXT, userId INTEGER, lastLv INTEGER DEFAULT 50, class INTEGER DEFAULT 1, del INTEGER DEFAULT 1, ban INTEGER DEFAULT 0, luong INTEGER DEFAULT 0, luonglock INTEGER DEFAULT 0)");
$testDb->exec("INSERT INTO team_user (id, username, ban, vnd) VALUES
    (1, 'alice', 0, 100000),
    (2, 'bob', 0, 50000),
    (3, 'banned', 1, 200000),
    (4, 'poor', 0, 5000)");
$testDb->exec("INSERT INTO tob_char (id, charname, userId, lastLv, class, del, ban, luong, luonglock) VALUES
    (101, 'AliceHero', 1, 60, 0, 1, 0, 10, 20),
    (102, 'BobHero', 2, 55, 2, 1, 0, 5, 5),
    (103, 'BannedHero', 3, 50, 1, 1, 0, 0, 0),
    (104, 'PoorHero', 4, 30, 3, 1, 0, 0, 0)");

// 1. Exchange 10.000đ -> 100 Lượng mở delivered into kpah_mail (not tob_char directly!)
$tok1 = str_repeat('a', 32);
$res1 = kp_vnd_exchange(1, 101, 'luong', 10000, $tok1);
vex_ok($res1['status'] === 'completed' && $res1['mail_id'] > 0, 'exchange 10.000đ -> Lượng mở delivers kpah_mail');
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 90000, 'team_user.vnd debited exactly 10.000đ (100.000 -> 90.000)');
vex_ok((int) $testDb->query('SELECT luong FROM tob_char WHERE id = 101')->fetchColumn() === 10, 'tob_char.luong untouched (zero online MyISAM race)');

$mail1 = $testDb->query('SELECT * FROM kpah_mail WHERE id = ' . (int) $res1['mail_id'])->fetch(PDO::FETCH_ASSOC);
vex_ok((int) $mail1['recipient_char_id'] === 101 && $mail1['recipient_name'] === 'AliceHero', 'kpah_mail targets exact recipient character');
vex_ok((int) $mail1['attach_luong'] === 100 && (int) $mail1['attach_luong_lock'] === 0 && (int) $mail1['attach_xu'] === 0, 'kpah_mail attaches exact 100 Lượng mở');
vex_ok((int) $mail1['expires_at'] === 0, 'paid Lượng mailbox mail never expires (expires_at = 0)');
vex_ok($mail1['sender_name'] === 'Ví VNĐ', 'kpah_mail sender_name is Ví VNĐ');

// 2. Exchange 50.000đ -> 800 Lượng khóa delivered into kpah_mail
$tok2 = str_repeat('b', 32);
$res2 = kp_vnd_exchange(1, 101, 'luonglock', 50000, $tok2);
vex_ok($res2['status'] === 'completed' && $res2['mail_id'] > $res1['mail_id'], 'exchange 50.000đ -> Lượng khóa delivers kpah_mail');
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 40000, 'team_user.vnd debited to 40.000đ');
$mail2 = $testDb->query('SELECT * FROM kpah_mail WHERE id = ' . (int) $res2['mail_id'])->fetch(PDO::FETCH_ASSOC);
vex_ok((int) $mail2['attach_luong'] === 0 && (int) $mail2['attach_luong_lock'] === 800, 'kpah_mail attaches exact 800 Lượng khóa');

// 3. Idempotent replay with same token -> no double debit, no duplicate mail
$replay = kp_vnd_exchange(1, 101, 'luong', 10000, $tok1);
vex_ok(!empty($replay['replayed']) && $replay['mail_id'] === $res1['mail_id'], 'duplicate token safely replayed');
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 40000, 'replayed token does not double-debit VND');
vex_ok((int) $testDb->query('SELECT COUNT(*) FROM kpah_mail')->fetchColumn() === 2, 'replayed token does not create duplicate mail');

// 4. Cross-user token isolation (Bob submits same raw token as Alice -> independent success, no collision/oracle)
$bobRes = kp_vnd_exchange(2, 102, 'luong', 10000, $tok1);
vex_ok($bobRes['status'] === 'completed' && $bobRes['mail_id'] !== $res1['mail_id'], 'same raw token from another account scoped cleanly with no collision');
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 2')->fetchColumn() === 40000, 'Bob VND debited independently');

// 5. Security guards: banned user, non-owned char, insufficient funds, bad currency
foreach ([
    ['banned user', static fn() => kp_vnd_exchange(3, 103, 'luong', 10000, bin2hex(random_bytes(16)))],
    ['non-owned character', static fn() => kp_vnd_exchange(1, 102, 'luong', 10000, bin2hex(random_bytes(16)))],
    ['insufficient balance', static fn() => kp_vnd_exchange(4, 104, 'luong', 10000, bin2hex(random_bytes(16)))],
    ['invalid currency', static fn() => kp_vnd_exchange(1, 101, 'xu', 10000, bin2hex(random_bytes(16)))],
    ['invalid package amount', static fn() => kp_vnd_exchange(1, 101, 'luong', 12345, bin2hex(random_bytes(16)))],
] as [$label, $fn]) {
    $threw = false;
    try {
        $fn();
    } catch (RuntimeException $e) {
        $threw = true;
    }
    vex_ok($threw, 'guard rejects ' . $label);
}
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 1')->fetchColumn() === 40000, 'rejected attempts leave Alice VND untouched');
vex_ok((int) $testDb->query('SELECT vnd FROM team_user WHERE id = 4')->fetchColumn() === 5000, 'rejected attempt leaves Poor VND untouched');

// 6. UI & security static checks on app/topup/wallet.php
$walletPage = (string) file_get_contents(KP_ROOT . '/app/topup/wallet.php');
vex_ok(strpos($walletPage, 'Bắt buộc thoát game') === false && strpos($walletPage, 'vnd-exchange-warning') === false, 'logout warning banner removed from /vi-vnd');
vex_ok(strpos($walletPage, 'name="offline"') === false, 'logout confirmation checkbox removed from /vi-vnd');
vex_ok(strpos($walletPage, 'Hòm thư') !== false && strpos($walletPage, '/thu') !== false, '/vi-vnd explains mailbox (/thu) delivery');
vex_ok(strpos($walletPage, 'kp_csrf_check') !== false && strpos($walletPage, 'kp_rate_limit') !== false, '/vi-vnd preserves CSRF and rate limiting');
vex_ok(strpos($walletPage, '!($e instanceof PDOException)') !== false, '/vi-vnd suppresses raw PDOException messages');

echo "PASS: all VND-to-Luong mailbox smoke & integration tests passed\n";
