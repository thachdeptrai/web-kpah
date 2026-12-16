<?php
/**
 * Authenticated JSON endpoint for buying Lucky Wheel Spin Tickets ("Vé Quay") using VNĐ balance.
 * Enforces session auth, team_user.ban=0, CSRF, IP + user rate limits, server-side pricing,
 * and MyISAM-safe write-ahead idempotency via kp_wheel_buy_tickets().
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
    kp_log('wheel buy ticket session db check failed', $e);
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Máy chủ tạm thời bận, chưa trừ VNĐ của bạn. Vui lòng thử lại.'], JSON_UNESCAPED_UNICODE);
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
[$ipAllowed] = kp_rate_limit('wheel-buy-ip', $ip, 25, 60);
[$userAllowed] = kp_rate_limit('wheel-buy-user', (string) $userId, 15, 60);
if (!$ipAllowed || !$userAllowed) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Bạn thao tác mua vé quá nhanh. Vui lòng chờ vài giây rồi thử lại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$packageKey = strtolower(trim((string) ($payload['package_key'] ?? '')));
$customQty = filter_var($payload['custom_qty'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5000]]);
$requestToken = strtolower(trim((string) ($payload['request_token'] ?? '')));

if (!in_array($packageKey, ['single', 'pack10', 'pack50', 'custom'], true)
    || $customQty === false
    || !preg_match('/\A[a-f0-9]{32}\z/D', $requestToken)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Gói Vé Quay hoặc số lượng yêu cầu không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $res = kp_wheel_buy_tickets(kp_db(), $userId, $packageKey, (int) $customQty, $requestToken);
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
        kp_log('wheel buy ticket failed', $e);
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => 'Máy chủ tạm thời bận. Vui lòng tải lại trang kiểm tra số dư trước khi mua lại.',
        ], JSON_UNESCAPED_UNICODE);
    }
}
