<?php
/**
 * Isolated SQLite tests for multi-source admin ban reason lookup and UI rendering.
 * Never connects to live MariaDB or modifies real player data.
 * Run: php tests/ban_reasons_smoke.php
 */
define('KP_ROOT', dirname(__DIR__));
function kp_log($msg, $e = null) {}

require_once KP_ROOT . '/app/includes/game_account_admin.php';

function br_ok(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

// 1. Graceful degradation on minimal DB without optional tables or ban_reason column
$minDb = new PDO('sqlite::memory:');
$minDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$minDb->exec('CREATE TABLE team_user (id INTEGER PRIMARY KEY, username TEXT, ban INTEGER DEFAULT 0)');
$minDb->exec('CREATE TABLE tob_char (id INTEGER PRIMARY KEY, charname TEXT, userId INTEGER, ban INTEGER DEFAULT 0, isAdmin INTEGER DEFAULT 0)');
$minDb->exec("INSERT INTO team_user (id, username, ban) VALUES (1, 'plainbanned', 1)");
$minDb->exec("INSERT INTO tob_char (id, charname, userId, ban, isAdmin) VALUES (10, 'PlainHero', 1, 1, 0)");

$minMap = kp_game_ban_reasons_map($minDb, [1], [1 => 'plainbanned'], [10], [10 => 1]);
br_ok($minMap['accounts'] === [] && $minMap['characters'] === [], 'gracefully returns empty reasons when optional tables/columns absent');

$bulkCharsMin = kp_game_moderation_bulk_targets($minDb, 'character');
br_ok(count($bulkCharsMin) === 1 && (int) $bulkCharsMin[0]['owner_id'] === 1 && $bulkCharsMin[0]['owner_name'] === 'plainbanned', 'bulk character target query includes owner_id and owner_name');

// 2. Full multi-source SQLite fixture: kp_game_moderation_log + mod_ban_logs + team_user.ban_reason
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE team_user (id INTEGER PRIMARY KEY, username TEXT, ban INTEGER DEFAULT 0, ban_reason TEXT DEFAULT "")');
$db->exec('CREATE TABLE tob_char (id INTEGER PRIMARY KEY, charname TEXT, userId INTEGER, ban INTEGER DEFAULT 0, isAdmin INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE kp_game_moderation_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id INTEGER, admin_name TEXT,
    target_type TEXT, target_id INTEGER, target_name TEXT, owner_id INTEGER,
    old_ban INTEGER, new_ban INTEGER, reason TEXT, result TEXT, created_at TEXT
)');
$db->exec('CREATE TABLE mod_ban_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NULL, username TEXT,
    warn_count INTEGER, mod_ver TEXT, ban_reason TEXT, banned_at TEXT
)');

$db->exec("INSERT INTO team_user (id, username, ban, ban_reason) VALUES
    (1, 'web_banned', 1, ''),
    (2, 'mod_banned', 1, 'Old game reason'),
    (3, 'ingame_banned', 1, 'GM khoa truc tiep trong game: pha su kien'),
    (4, 'both_web_newer', 1, ''),
    (5, 'char_only_owner', 0, '')");

$db->exec("INSERT INTO tob_char (id, charname, userId, ban, isAdmin) VALUES
    (101, 'CharWebOwn', 5, 1, 0),
    (102, 'CharInheritedMod', 2, 1, 0),
    (103, 'CharInheritedIngame', 3, 1, 0)");

// Web moderation logs (note: unapplied/unban rows must be ignored)
$db->exec("INSERT INTO kp_game_moderation_log
    (admin_id, admin_name, target_type, target_id, target_name, owner_id, old_ban, new_ban, reason, result, created_at) VALUES
    (1, 'admin1', 'account', 1, 'web_banned', 1, 0, 1, 'Lua dao giao dich cho troi', 'applied', '2026-12-15 10:00:00'),
    (1, 'admin1', 'account', 1, 'web_banned', 1, 1, 0, 'Mo thu', 'conflict', '2026-12-15 11:00:00'),
    (1, 'admin1', 'account', 4, 'both_web_newer', 4, 0, 1, 'Ban moi nhat tu Web Admin', 'applied', '2026-12-16 05:00:00'),
    (1, 'admin2', 'character', 101, 'CharWebOwn', 5, 0, 1, 'Spam kenh the gioi lien tuc', 'applied', '2026-12-16 04:00:00')");

// Game MOD auto-ban logs (including account_id IS NULL matched by lowercase username)
$db->exec("INSERT INTO mod_ban_logs (account_id, username, warn_count, mod_ver, ban_reason, banned_at) VALUES
    (NULL, 'MOD_BANNED', 3, '2.4.1', 'Phat hien client mod toc do', '2026-12-16 03:30:00'),
    (4, 'both_web_newer', 3, '2.4.0', 'Auto-ban cu hon', '2026-12-14 01:00:00')");

$map = kp_game_ban_reasons_map(
    $db,
    [1, 2, 3, 4, 5],
    [1 => 'web_banned', 2 => 'mod_banned', 3 => 'ingame_banned', 4 => 'both_web_newer', 5 => 'char_only_owner'],
    [101, 102, 103],
    [101 => 5, 102 => 2, 103 => 3]
);

br_ok(($map['accounts'][1]['source'] ?? '') === 'web' && $map['accounts'][1]['reason'] === 'Lua dao giao dich cho troi', 'resolves account ban reason from Web Admin log');
br_ok(($map['accounts'][2]['source'] ?? '') === 'mod' && $map['accounts'][2]['reason'] === 'Phat hien client mod toc do', 'resolves account ban reason from mod_ban_logs via case-insensitive username');
br_ok(($map['accounts'][3]['source'] ?? '') === 'game' && $map['accounts'][3]['reason'] === 'GM khoa truc tiep trong game: pha su kien', 'resolves in-game GM ban reason from team_user.ban_reason');
br_ok(($map['accounts'][4]['source'] ?? '') === 'web' && $map['accounts'][4]['reason'] === 'Ban moi nhat tu Web Admin', 'picks newest ban reason when both Web and MOD logs exist');
br_ok(!isset($map['accounts'][5]), 'unbanned account with no ban logs has no account ban reason');

br_ok(($map['characters'][101]['source'] ?? '') === 'web' && $map['characters'][101]['reason'] === 'Spam kenh the gioi lien tuc', 'resolves character-specific Web ban reason');
br_ok(($map['characters'][102]['source'] ?? '') === 'mod' && strpos($map['characters'][102]['source_label'], 'theo TK') !== false && $map['characters'][102]['reason'] === 'Phat hien client mod toc do', 'character inherits owning account MOD auto-ban reason');
br_ok(($map['characters'][103]['source'] ?? '') === 'game' && $map['characters'][103]['reason'] === 'GM khoa truc tiep trong game: pha su kien', 'character inherits owning account in-game GM ban reason');

// 3. Static checks on admin pages
$ga = (string) file_get_contents(KP_ROOT . '/app/admin/game-accounts.php');
$mh = (string) file_get_contents(KP_ROOT . '/app/admin/moderation-history.php');
br_ok(strpos($ga, 'kp_game_ban_reasons_map') !== false, 'game-accounts.php uses batched ban reason lookup');
br_ok(strpos($ga, 'gam-bulk-reason') !== false && strpos($ga, 'gam-list-reason') !== false && strpos($ga, 'gam-ban-banner') !== false, 'game-accounts.php renders ban reasons in bulk picker, account list, and detail cards');
br_ok(strpos($ga, 'catch(PDOException') !== false, 'game-accounts.php suppresses raw PDOException errors');
br_ok(strpos($mh, 'l.reason LIKE ?') !== false && strpos($mh, 'owner_username') !== false, 'moderation-history.php searches by reason and shows owning account for characters');

echo "PASS: all admin ban reason lookup & viewer checks passed\n";
