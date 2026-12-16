<?php
/** Player-facing notification and security history, optional until migration installed. */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }
require_once __DIR__.'/points_storage.php';

/** Store all Admin/User notifications and site security events in the Point schema. */
function kp_center_sql(string $sql,?string $schemaOverride=null): string {
    $schema=$schemaOverride===null?kp_points_schema_name():$schemaOverride;
    if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema))
        throw new RuntimeException('Cấu hình database thông báo không hợp lệ.');
    $pattern="/'(?:''|[^'])*'|\"(?:\"\"|[^\"])*\"|\b(FROM|JOIN|UPDATE|INTO|TABLE)\s+(IF\s+NOT\s+EXISTS\s+)?(kp_(?:admin_notifications|user_notifications|user_security_events))\b/i";
    return preg_replace_callback($pattern,static function(array $m)use($schema): string {
        if(!isset($m[3]))return $m[0]; // Never rewrite content inside SQL string literals.
        return $m[1].' '.($m[2]??'').chr(96).$schema.chr(96).'.'.chr(96).$m[3].chr(96);
    },$sql);
}

/** Rolling 7-day retention. Delete only website security history, in bounded batches. */
function kp_center_prune_security($pdo): int {
    $deleted=$pdo->exec(kp_center_sql('DELETE FROM kp_user_security_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 5000'));
    if ($deleted===false) throw new RuntimeException('Security history cleanup failed.');
    return (int)$deleted;
}
/** Shared throttle: avoid scanning the log table on every login or page view. */
function kp_center_maybe_prune_security($pdo): void {
    try {
        list($allowed)=kp_rate_limit('security_history_retention',kp_points_schema_name(),1,300,true);
        if ($allowed) kp_center_prune_security($pdo);
    } catch (Throwable $e) { kp_log('security history retention unavailable',$e); }
}

function kp_center_event($userId, $type) {
    if ((int)$userId < 1 || !in_array($type, ['login','password_change'], true)) return;
    try {
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        // The UA header is untrusted input; prevent invalid UTF-8 and control characters.
        $ua = preg_replace('/[\\x00-\\x1F\\x7F]/', ' ', $ua);
        if (function_exists('mb_convert_encoding')) {
            $ua = mb_convert_encoding($ua, 'UTF-8', 'UTF-8');
            $ua = mb_substr($ua, 0, 100, 'UTF-8');
        } else {
            $ua = preg_replace('/[^\\x20-\\x7E]/', '', $ua);
            $ua = substr($ua, 0, 100);
        }
        // Store only a coarse, masked network hint, never a raw address.
        $ip = (string)kp_client_ip();
        $hint = filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ? preg_replace('/\.\d+$/','.xxx',$ip) : 'IPv6 / không xác định';
        kp_db()->prepare(kp_center_sql('INSERT INTO kp_user_security_events (user_id,event_type,device_label,ip_hint) VALUES (?,?,?,?)'))
            ->execute([(int)$userId,$type,$ua,$hint]);
        kp_center_maybe_prune_security(kp_db());
    } catch (Throwable $e) { kp_log('security event recording unavailable', $e); }
}
function kp_center_safe_path($path) {
    // Explicit allowlist prevents protocol-relative links, external redirects,
    // injected query strings and future unreviewed user-controlled links.
    return is_string($path) && in_array($path, [
        '', '/thong-bao', '/lich-su-bao-mat', '/giftcode-cua-toi',
        '/theo-doi-don-nap', '/lich-su-nap', '/ho-so', '/nhan-vat',
        '/diem-tich-luy', '/hom-thu', '/shop-combo', '/vong-quay', '/dien-dan', '/tin-tuc', '/tin-tuc#shop-combo', '/tin-tuc#thong-bao-cap-nhat', '/tin-tuc#108-luong-son-bac'
    ], true);
}
function kp_admin_center_safe_path($path) {
    return is_string($path) && in_array($path, [
        '', '/quan-tri', '/quan-tri/thong-bao', '/quan-tri/diem-tich-luy', '/quan-tri/doi-soat', '/quan-tri/forum', '/quan-tri/shop-combo', '/quan-tri/vong-quay'
    ], true);
}
function kp_admin_notify($title,$body,$category='system',$path='') {
    if (strlen($title)>120 || strlen($body)>500
        || !in_array($category,['system','payment','reward'],true)
        || !kp_admin_center_safe_path($path)) return false;
    try {
        $st=kp_db()->prepare(kp_center_sql('INSERT INTO kp_admin_notifications (title,body,category,link_path) VALUES (?,?,?,?)'));
        return $st->execute([$title,$body,$category,$path]);
    } catch (Throwable $e) { kp_log('admin notification recording unavailable',$e); return false; }
}
function kp_admin_notifications($pdo,$max=30) {
    $st=$pdo->query(kp_center_sql('SELECT id,title,body,category,link_path,is_read,created_at
        FROM kp_admin_notifications ORDER BY id DESC LIMIT '.max(1,min(100,(int)$max))));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function kp_center_notify($userId,$title,$body,$category='system',$path='') {
    if ((int)$userId < 1 || strlen($title)>120 || strlen($body)>500
        || !in_array($category,['system','security','payment','gift'],true)
        || !kp_center_safe_path($path)) return false;
    try {
        $st=kp_db()->prepare(kp_center_sql('INSERT INTO kp_user_notifications (user_id,title,body,category,link_path) VALUES (?,?,?,?,?)'));
        return $st->execute([(int)$userId,$title,$body,$category,$path]);
    } catch (Throwable $e) { kp_log('notification recording unavailable',$e); return false; }
}
/** Broadcast to existing, unbanned game accounts using one atomic InnoDB insert.
 * Each player receives a separate row with an independent unread flag.
 */
function kp_center_broadcast($pdo,string $title,string $body,string $path=''): int {
    $title=trim($title);$body=trim($body);
    if ($title==='' || $body==='' || !preg_match('//u',$title) || !preg_match('//u',$body)
        || mb_strlen($title,'UTF-8')>120 || mb_strlen($body,'UTF-8')>500
        || !kp_center_safe_path($path)) {
        throw new InvalidArgumentException('Tiêu đề, nội dung hoặc liên kết thông báo không hợp lệ.');
    }
    $st=$pdo->prepare(kp_center_sql('INSERT INTO kp_user_notifications (user_id,title,body,category,link_path,is_read)
        SELECT id,?,?,?, ?,0 FROM team_user WHERE id>0 AND ban=0'));
    if (!$st->execute([$title,$body,'system',$path])) throw new RuntimeException('Không thể gửi thông báo.');
    return (int)$st->rowCount();
}
function kp_center_notifications($pdo,$userId,$max=60) {
    $st=$pdo->prepare(kp_center_sql('SELECT id,title,body,category,link_path,is_read,created_at
        FROM kp_user_notifications WHERE user_id=? ORDER BY id DESC LIMIT '.max(1,min(100,(int)$max))));
    $st->execute([(int)$userId]); return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Read the inbox for the authenticated player only; never acknowledge newer arrivals. */
function kp_center_mark_read_through($pdo,int $userId,int $throughId): void {
    if ($userId<1 || $throughId<1) throw new InvalidArgumentException('Invalid notification scope.');
    $st=$pdo->prepare(kp_center_sql('UPDATE kp_user_notifications SET is_read=1 WHERE user_id=? AND is_read=0 AND id<=?'));
    if (!$st->execute([$userId,$throughId])) throw new RuntimeException('Could not persist notification read state.');
}
function kp_center_unread_count($pdo,int $userId): int {
    $st=$pdo->prepare(kp_center_sql('SELECT COUNT(*) FROM kp_user_notifications WHERE user_id=? AND is_read=0'));
    if (!$st->execute([$userId])) throw new RuntimeException('Could not count notifications.');
    return (int)$st->fetchColumn();
}
function kp_center_security($pdo,$userId,$max=50) {
    $st=$pdo->prepare(kp_center_sql('SELECT event_type,device_label,ip_hint,created_at
        FROM kp_user_security_events WHERE user_id=? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY id DESC LIMIT '.max(1,min(100,(int)$max))));
    $st->execute([(int)$userId]); return $st->fetchAll(PDO::FETCH_ASSOC);
}
function kp_center_gift_history($pdo,$userId,$max=80) {
    // Explicit ownership join; no user-supplied player name in SQL.
    $st=$pdo->prepare('SELECT g.id,g.giftcode,g.player,g.item,g.xu,g.luong,g.luongK
         FROM giftcode_log g
         WHERE EXISTS (SELECT 1 FROM tob_web_info_char w
                       WHERE w.userid=? AND w.charname=g.player)
         ORDER BY g.id DESC LIMIT '.max(1,min(100,(int)$max)));
    $st->execute([(int)$userId]); return $st->fetchAll(PDO::FETCH_ASSOC);
}
