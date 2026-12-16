<?php
/**
 * Authenticated JSON endpoint for KPAH Lucky Wheel spins (x1 / x10) — supports `point` & `ticket` pools.
 * Enforces session auth, team_user.ban=0, CSRF, rate-limit, character ownership, and idempotency token.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/lucky_wheel.php';

kp_send_security_headers(false);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Phương thức không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $userId = kp_player_api_user_id();
} catch (Throwable $e) {
    kp_log('lucky wheel spin session db check failed', $e);
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Máy chủ tạm thời bận, chưa trừ số dư của bạn. Vui lòng thử lại.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($userId < 1) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'login_required' => true, 'error' => 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$payload = $_POST;
if ($rawBody !== '' && strpos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) $payload = $decoded;
}

$csrf = (string) ($payload['csrf'] ?? '');
if (!kp_csrf_check($csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Phiên bảo mật đã hết hạn. Hãy tải lại trang và thử lại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$ip = kp_client_ip();
[$ipAllowed] = kp_rate_limit('wheel-spin-ip', $ip, 45, 60);
[$userAllowed] = kp_rate_limit('wheel-spin-user', (string) $userId, 30, 60);
if (!$ipAllowed || !$userAllowed) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Bạn thao tác quay quá nhanh. Vui lòng chờ vài giây rồi thử lại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$charId = filter_var($payload['char_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$spinCount = filter_var($payload['spin_count'] ?? 1, FILTER_VALIDATE_INT);
$requestToken = strtolower(trim((string) ($payload['request_token'] ?? '')));
$poolRaw = strtolower(trim((string) ($payload['pool'] ?? 'point')));

if ($charId === false || !in_array($spinCount, [1, 10], true) || !in_array($poolRaw, ['point', 'ticket'], true) || !preg_match('/\A[a-f0-9]{32}\z/D', $requestToken)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Vui lòng chọn nhân vật nhận quà và lượt quay hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $db = kp_db();
    $res = kp_wheel_execute_spin($db, $userId, (int) $charId, (int) $spinCount, $requestToken, $poolRaw);
    try {
        $counts = kp_mailbox_account_counts($db, $userId);
        $res['unclaimed_mail_count'] = (int) ($counts['unclaimed'] ?? 0);
    } catch (Throwable $mailErr) {
        kp_log('lucky wheel post-spin mail count skipped', $mailErr);
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (($e instanceof InvalidArgumentException || $e instanceof RuntimeException) && !($e instanceof PDOException)) {
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => $e->getMessage(),
            'next_token' => bin2hex(random_bytes(16)),
        ], JSON_UNESCAPED_UNICODE);
    } else {
        kp_log('lucky wheel spin failed', $e);
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => 'Máy chủ tạm thời bận, chưa trừ số dư của bạn. Vui lòng thử lại.',
        ], JSON_UNESCAPED_UNICODE);
    }
}
