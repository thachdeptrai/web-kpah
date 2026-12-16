<?php
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/forum_storage.php';

kp_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$admin = kp_admin_require('/quan-tri/dang-nhap', ['admin']);
$csrf = kp_csrf_token();
$error = '';
$notice = '';
$actor = (int) $admin['id'];

$broadcastTitle = '';
$broadcastBody = '';
$broadcastPath = '';
$broadcastPaths = [
    '' => 'Không đính kèm liên kết',
    '/tin-tuc' => 'Tin tức',
    '/tin-tuc#shop-combo' => 'Ra mắt Shop Combo giá rẻ (Ghim)',
    '/tin-tuc#thong-bao-cap-nhat' => 'Thông báo cập nhật & chính sách Mod',
    '/tin-tuc#108-luong-son-bac' => 'Sự kiện 108 Lương Sơn Bạc',
    '/shop-combo' => 'Shop Combo giá rẻ',
    '/vong-quay' => 'Vòng quay may mắn',
    '/hom-thu' => 'Hòm thư nhân vật',
    '/diem-tich-luy' => 'Điểm tích lũy',
    '/giftcode-cua-toi' => 'Giftcode của tôi',
    '/dien-dan' => 'Báo lỗi & góp ý',
    '/ho-so' => 'Hồ sơ tài khoản',
];

$flash = $_SESSION['kp_admin_broadcast_flash'] ?? null;
unset($_SESSION['kp_admin_broadcast_flash']);
if (is_array($flash) && (int) ($flash['actor'] ?? 0) === $actor) {
    $notice = (string) ($flash['message'] ?? '');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!kp_admin_csrf_valid($_POST['csrf'] ?? null)) {
            throw new InvalidArgumentException('Phiên bảo mật đã hết hạn.');
        }
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'read_all') {
            kp_db()->exec(kp_center_sql('UPDATE kp_admin_notifications SET is_read=1 WHERE is_read=0'));
            $_SESSION['kp_admin_broadcast_flash'] = [
                'actor' => $actor,
                'message' => 'Đã đánh dấu hộp thư hệ thống là đã đọc. Các hàng đợi chưa xử lý vẫn giữ chấm đỏ.',
            ];
            header('Location: /quan-tri/thong-bao#inbox', true, 303);
            exit;
        } elseif ($action === 'broadcast') {
            $broadcastTitle = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
            $broadcastBody = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';
            $broadcastPath = is_string($_POST['link_path'] ?? null) ? $_POST['link_path'] : '';
            $token = $_POST['broadcast_token'] ?? null;
            $issued = $_SESSION['kp_admin_broadcast_token'] ?? null;
            if (
                !is_string($token) || !is_array($issued)
                || (int) ($issued['actor'] ?? 0) !== $actor
                || time() > (int) ($issued['expires'] ?? 0)
                || !hash_equals((string) ($issued['value'] ?? ''), $token)
            ) {
                throw new InvalidArgumentException('Biểu mẫu đã hết hạn hoặc đã gửi. Vui lòng tải lại trang.');
            }
            if (($_POST['confirm_all'] ?? '') !== '1') {
                throw new InvalidArgumentException('Hãy xác nhận gửi thông báo toàn server.');
            }
            if (!array_key_exists($broadcastPath, $broadcastPaths)) {
                throw new InvalidArgumentException('Liên kết không hợp lệ.');
            }
            // Consume before writing; a duplicate POST cannot repeat this broadcast.
            unset($_SESSION['kp_admin_broadcast_token']);
            $count = kp_center_broadcast(kp_db(), $broadcastTitle, $broadcastBody, $broadcastPath);
            kp_admin_log_event('broadcast_sent_' . $count, $actor);
            $_SESSION['kp_admin_broadcast_flash'] = [
                'actor' => $actor,
                'message' => 'Đã gửi thông báo đến ' . number_format($count, 0, ',', '.') . ' tài khoản.',
            ];
            header('Location: /quan-tri/thong-bao#broadcast', true, 303);
            exit;
        } else {
            throw new InvalidArgumentException('Thao tác không hợp lệ.');
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        kp_log('admin notification write failed', $e);
        $error = 'Không xác nhận được thao tác. Kiểm tra hộp thư trước khi gửi lại.';
    }
}

$issued = $_SESSION['kp_admin_broadcast_token'] ?? null;
if (!is_array($issued) || (int) ($issued['actor'] ?? 0) !== $actor || time() > (int) ($issued['expires'] ?? 0)) {
    $issued = ['actor' => $actor, 'value' => bin2hex(random_bytes(32)), 'expires' => time() + 1800];
    $_SESSION['kp_admin_broadcast_token'] = $issued;
}

$recipientCount = null;
try {
    $recipientCount = (int) kp_db()->query('SELECT COUNT(*) FROM team_user WHERE id>0 AND ban=0')->fetchColumn();
} catch (Throwable $e) {
    kp_log('broadcast recipient count unavailable', $e);
}

$attention = kp_admin_attention_summary();
$messages = [];
$points = [];
$banks = [];
$forum = [];
$combos = [];
$wheelTicketOrders = [];

try {
    $db = kp_db();
    $messages = kp_admin_notifications($db, 100);
    $points = $db->query(kp_points_sql(
        "SELECT r.id,r.reward_title,r.points_cost,r.created_at,u.username
         FROM kp_points_redemptions r
         LEFT JOIN team_user u ON u.id=r.user_id
         WHERE r.status='pending' ORDER BY r.id ASC LIMIT 100"
    ))->fetchAll(PDO::FETCH_ASSOC);
    $banks = $db->query(
        "SELECT order_code,username,amount,status,created_at
         FROM kp_bank_orders
         WHERE status IN ('queued','paid_waiting_delivery','crediting','needs_review','wallet_crediting')
         ORDER BY id ASC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    kp_log('admin notification center query failed', $e);
    $error = $error ?: 'Một phần dữ liệu chưa tải được.';
}

try {
    $forum = kp_db()->query(kp_forum_sql(
        "SELECT id,title,kind,platform,created_at
         FROM kp_forum_topics WHERE status='new' ORDER BY id DESC LIMIT 100"
    ))->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    kp_log('admin forum notifications unavailable', $e);
    $error = $error ?: 'Không thể đọc các bài mới trên diễn đàn.';
}

try {
    $comboSchema = kp_points_schema_name();
    $comboTable = $comboSchema !== '' ? ('`' . $comboSchema . '`.`kp_combo_orders`') : 'kp_combo_orders';
    $combos = kp_db()->query(
        "SELECT id,username,char_name,package_title,price_vnd,status,created_at
         FROM {$comboTable}
         WHERE status IN ('debited','needs_review')
         ORDER BY id ASC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    kp_log('admin combo notifications unavailable', $e);
}

try {
    $wtSchema = kp_points_schema_name();
    $wtTable = $wtSchema !== '' ? ('`' . $wtSchema . '`.`kp_lucky_wheel_ticket_orders`') : 'kp_lucky_wheel_ticket_orders';
    $wheelTicketOrders = kp_db()->query(
        "SELECT id,username,tickets_qty,vnd_cost,status,created_at
         FROM {$wtTable}
         WHERE status IN ('debited','needs_review')
         ORDER BY id ASC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    kp_log('admin wheel ticket notifications unavailable', $e);
}

$cards = [];
foreach (kp_topup_recent('orders', null, 500) as $x) {
    if (in_array((string) ($x['status'] ?? ''), ['submitting', 'verified_pending_delivery', 'queued', 'crediting', 'needs_review', 'wallet_crediting'], true)) {
        $cards[] = $x;
    }
}
$wallet = [];
foreach (kp_vnd_recent_exchanges(null, 500) as $x) {
    if (in_array((string) ($x['status'] ?? ''), ['prepared', 'granting', 'needs_review'], true)) {
        $wallet[] = $x;
    }
}

$inboxUnreadCount = 0;
$inboxCatCounts = ['system' => 0, 'payment' => 0, 'reward' => 0];
foreach ($messages as $m) {
    if (!(int) ($m['is_read'] ?? 0)) {
        $inboxUnreadCount++;
    }
    $cat = (string) ($m['category'] ?? 'system');
    if (isset($inboxCatCounts[$cat])) {
        $inboxCatCounts[$cat]++;
    } else {
        $inboxCatCounts['system']++;
    }
}

$adminCategoryLabels = [
    'system' => 'Hệ thống',
    'payment' => 'Thanh toán',
    'reward' => 'Phần thưởng',
];

$sections = [
    [
        'forum',
        'Báo lỗi & góp ý mới',
        '/quan-tri/forum',
        $forum,
        static fn($x) => '#' . $x['id'] . ' · ' . $x['title'],
        static fn($x) => ($x['kind'] === 'suggestion' ? 'Góp ý' : 'Báo lỗi') . ' · ' . $x['platform'],
        static fn($x) => (string) ($x['created_at'] ?? ''),
    ],
    [
        'combo',
        'Đơn Shop Combo cần đối soát',
        '/quan-tri/shop-combo',
        $combos,
        static fn($x) => '#' . $x['id'] . ' · ' . $x['package_title'],
        static fn($x) => $x['username'] . ' (' . $x['char_name'] . ') · ' . number_format((int) $x['price_vnd'], 0, ',', '.') . 'đ · ' . $x['status'],
        static fn($x) => (string) ($x['created_at'] ?? ''),
    ],
    [
        'wheel_tickets',
        'Đơn mua Vé Quay cần đối soát',
        '/quan-tri/vong-quay?tab=tickets',
        $wheelTicketOrders,
        static fn($x) => '#' . $x['id'] . ' · ' . number_format((int) $x['tickets_qty'], 0, ',', '.') . ' Vé Quay',
        static fn($x) => $x['username'] . ' · ' . number_format((int) $x['vnd_cost'], 0, ',', '.') . 'đ · ' . $x['status'],
        static fn($x) => (string) ($x['created_at'] ?? ''),
    ],
    [
        'point',
        'Đơn đổi quà chờ duyệt',
        '/quan-tri/diem-tich-luy',
        $points,
        static fn($x) => '#' . $x['id'] . ' · ' . $x['reward_title'],
        static fn($x) => ($x['username'] ?? 'Tài khoản') . ' · ' . number_format((int) $x['points_cost'], 0, ',', '.') . ' Point',
        static fn($x) => (string) ($x['created_at'] ?? ''),
    ],
    [
        'bank',
        'Bank/PayOS queue hoặc đối soát',
        '/quan-tri/doi-soat',
        $banks,
        static fn($x) => '#' . $x['order_code'] . ' · ' . $x['status'],
        static fn($x) => $x['username'] . ' · ' . number_format((int) $x['amount'], 0, ',', '.') . 'đ',
        static fn($x) => (string) ($x['created_at'] ?? ''),
    ],
    [
        'card',
        'Đơn thẻ chưa kết thúc',
        '/quan-tri/doi-soat',
        array_slice($cards, 0, 100),
        static fn($x) => '#' . strtoupper(substr((string) ($x['id'] ?? ''), 0, 10)) . ' · ' . ($x['status'] ?? ''),
        static fn($x) => ($x['username'] ?? '') . ' · ' . number_format((int) ($x['amount'] ?? 0), 0, ',', '.') . 'đ',
        static fn($x) => is_numeric($x['created_at'] ?? '') ? date('Y-m-d H:i', (int) $x['created_at']) : (string) ($x['created_at'] ?? ''),
    ],
    [
        'wallet',
        'Lệnh đổi VNĐ cần kiểm tra',
        '/quan-tri/doi-soat',
        array_slice($wallet, 0, 100),
        static fn($x) => '#' . strtoupper(substr((string) ($x['id'] ?? ''), 0, 10)) . ' · ' . ($x['status'] ?? ''),
        static fn($x) => ($x['username'] ?? 'Tài khoản') . ' · ' . number_format((int) ($x['amount_vnd'] ?? 0), 0, ',', '.') . 'đ',
        static fn($x) => is_numeric($x['created_at'] ?? '') ? date('Y-m-d H:i', (int) $x['created_at']) : (string) ($x['created_at'] ?? ''),
    ],
];

$pendingQueuesCount = 0;
foreach ($sections as $sec) {
    if (!empty($sec[3])) {
        $pendingQueuesCount++;
    }
}

$totalPending = (int) ($attention['total'] ?? 0);
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Thông báo quản trị · KPAH</title>
<link rel="stylesheet" href="/assets/css/admin-home.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-home.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-nav.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-nav.css') ?>">
<link rel="stylesheet" href="/assets/css/site-responsive.css?v=<?= @filemtime(KP_ROOT . '/assets/css/site-responsive.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-theme.css') ?>">
<link rel="stylesheet" href="/assets/css/ui-system.css?v=<?= @filemtime(KP_ROOT . '/assets/css/ui-system.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-notifications.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-notifications.css') ?>">
</head>
<body>
<header class="topbar">
  <a class="brand" href="/quan-tri">
    <span class="brand-icon"><img src="/assets/img/emblem.webp" width="50" height="50" alt=""></span>
    <span><small>NGHIỆN KPAH · QUẢN TRỊ</small><strong>Control Center</strong></span>
  </a>
  <div class="top-actions">
    <span class="secure"><i></i> Phiên bảo mật</span>
    <span class="user"><?= kp_e($admin['username']) ?></span>
    <a class="logout" href="/quan-tri/dang-xuat">Đăng xuất ↗</a>
  </div>
</header>
<?php kp_admin_nav('notifications', 'admin'); ?>
<main class="shell admin-notice-shell">

  <section class="welcome admin-notice-hero">
    <div class="admin-notice-hero-copy">
      <div class="eyebrow">ADMIN / NOTIFICATIONS</div>
      <h1>Trung tâm thông báo.</h1>
      <p>Theo dõi nhanh hàng đợi vận hành, lọc hộp thư hệ thống và phát thông báo toàn server cho người chơi.</p>
      <div class="admin-hero-shortcuts">
        <a class="admin-shortcut-pill" href="#inbox">Hộp thư hệ thống<?php if ($inboxUnreadCount > 0): ?> <b><?= $inboxUnreadCount ?> mới</b><?php endif; ?></a>
        <a class="admin-shortcut-pill is-accent" href="#broadcast">Gửi thông báo toàn server ↓</a>
      </div>
    </div>
    <div class="admin-notice-total <?= $totalPending > 0 ? 'has-pending' : 'is-clear' ?>">
      <span class="admin-total-dot" aria-hidden="true"></span>
      <strong><?= $totalPending ?></strong>
      <span><?= $totalPending > 0 ? 'việc cần xử lý' : 'hàng đợi đã sạch' ?></span>
    </div>
  </section>

  <?php if ($error): ?>
    <div class="admin-notice-alert bad" role="alert"><?= kp_e($error) ?></div>
  <?php endif; ?>
  <?php if ($notice): ?>
    <div class="admin-notice-alert good" role="status"><?= kp_e($notice) ?></div>
  <?php endif; ?>

  <div class="section-heading admin-ops-heading">
    <div>
      <div class="eyebrow">VẬN HÀNH REAL-TIME</div>
      <h2>Hàng đợi cần xử lý</h2>
      <p>Đánh dấu hộp thư đã đọc không thay đổi trạng thái các yêu cầu đang chờ.</p>
    </div>
    <div class="admin-queue-filter-bar" role="group" aria-label="Lọc hàng đợi vận hành">
      <button type="button" class="an-chip is-active" data-queue-mode="all">Tất cả (<?= count($sections) ?>)</button>
      <button type="button" class="an-chip" data-queue-mode="pending">Có việc tồn (<?= $pendingQueuesCount ?>)</button>
    </div>
  </div>

  <section class="admin-notice-metrics" aria-label="Các yêu cầu đang chờ">
    <a href="#forum" data-queue-jump="forum" class="<?= ($attention['forum'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Diễn đàn</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['forum'] ?? 0) ?></strong>
      <small>Báo lỗi / góp ý mới</small>
    </a>
    <a href="#combo" data-queue-jump="combo" class="<?= ($attention['combo'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Shop Combo</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['combo'] ?? 0) ?></strong>
      <small>Đơn cần đối soát</small>
    </a>
    <a href="#wheel_tickets" data-queue-jump="wheel_tickets" class="<?= ($attention['wheel_tickets'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Vé Quay</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['wheel_tickets'] ?? 0) ?></strong>
      <small>Đơn vé cần đối soát</small>
    </a>
    <a href="#point" data-queue-jump="point" class="<?= ($attention['points'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Đổi quà</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['points'] ?? 0) ?></strong>
      <small>Point chờ duyệt</small>
    </a>
    <a href="#bank" data-queue-jump="bank" class="<?= ($attention['bank'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Ngân hàng</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['bank'] ?? 0) ?></strong>
      <small>Queue / đối soát</small>
    </a>
    <a href="#card" data-queue-jump="card" class="<?= ($attention['cards'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Thẻ cào</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['cards'] ?? 0) ?></strong>
      <small>Đơn đang xử lý</small>
    </a>
    <a href="#wallet" data-queue-jump="wallet" class="<?= ($attention['wallet'] ?? 0) > 0 ? 'has-pending' : 'is-clear' ?>">
      <div class="an-metric-head"><span>Đổi VNĐ</span><i aria-hidden="true"></i></div>
      <strong><?= (int) ($attention['wallet'] ?? 0) ?></strong>
      <small>Cần xác minh</small>
    </a>
  </section>

  <section class="admin-notice-grid" id="admin-queues-grid">
    <?php foreach ($sections as [$id, $title, $url, $rows, $heading, $copy, $ts]): ?>
      <?php $rowCount = count($rows); ?>
      <article class="admin-notice-panel admin-queue-card <?= $rowCount > 0 ? 'has-items' : 'is-empty' ?>" id="<?= kp_e($id) ?>" data-queue-card="<?= kp_e($id) ?>" data-queue-count="<?= $rowCount ?>">
        <header>
          <div class="admin-panel-title-wrap">
            <h2><?= kp_e($title) ?></h2>
            <span class="an-count-pill <?= $rowCount > 0 ? 'is-pending' : 'is-clear' ?>"><?= $rowCount > 0 ? ($rowCount . ' chờ') : 'Đã sạch' ?></span>
          </div>
          <a class="an-header-link" href="<?= kp_e($url) ?>">Xử lý ↗</a>
        </header>
        <?php if (!$rows): ?>
          <p class="admin-notice-empty">Không có việc tồn cần xử lý.</p>
        <?php else: ?>
          <div class="admin-notice-list">
            <?php foreach ($rows as $x): ?>
              <?php $timeLabel = trim((string) $ts($x)); ?>
              <a class="admin-queue-item" href="<?= kp_e($url) ?>">
                <div class="an-item-top">
                  <b><?= kp_e($heading($x)) ?></b>
                  <?php if ($timeLabel !== ''): ?><time><?= kp_e($timeLabel) ?></time><?php endif; ?>
                </div>
                <span><?= kp_e($copy($x)) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
    <div class="admin-queue-all-clear" id="admin-queue-all-clear" hidden>
      <strong>Tất cả hàng đợi đều đã sạch</strong>
      <p>Hiện không có mục nào còn việc tồn. Bấm nút bên dưới để xem lại toàn bộ 6 hàng đợi.</p>
      <button type="button" class="an-chip" data-queue-mode="all">Hiện cả 6 hàng đợi</button>
    </div>
  </section>

  <section class="admin-notice-workspace" aria-label="Hộp thư hệ thống và gửi thông báo">
    <section class="admin-notice-panel admin-notice-inbox" id="inbox">
      <header class="an-inbox-header">
        <div>
          <div class="eyebrow">HỘP THƯ HỆ THỐNG</div>
          <div class="admin-panel-title-wrap">
            <h2>Thông báo quản trị</h2>
            <span class="an-count-pill <?= $inboxUnreadCount > 0 ? 'is-pending' : 'is-clear' ?>">
              <?= $inboxUnreadCount > 0 ? ($inboxUnreadCount . ' chưa đọc') : 'Đã đọc hết' ?>
            </span>
          </div>
        </div>
        <?php if ($messages): ?>
          <form method="post" action="/quan-tri/thong-bao#inbox" class="an-read-all-form">
            <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
            <input type="hidden" name="action" value="read_all">
            <button type="submit" class="an-read-all-btn"<?= $inboxUnreadCount === 0 ? ' disabled' : '' ?>>
              Đánh dấu tất cả đã đọc<?= $inboxUnreadCount > 0 ? (' (' . $inboxUnreadCount . ')') : '' ?>
            </button>
          </form>
        <?php endif; ?>
      </header>

      <?php if (!$messages): ?>
        <div class="admin-inbox-empty-box">
          <strong>Chưa có thông báo hệ thống</strong>
          <p>Các cảnh báo nạp tiền, đối soát, đổi thưởng và diễn đàn sẽ tự động đổ về đây.</p>
        </div>
      <?php else: ?>
        <div class="admin-inbox-toolbar">
          <div class="admin-inbox-filters" role="tablist" aria-label="Lọc hộp thư quản trị">
            <button type="button" class="an-chip is-active" role="tab" aria-selected="true" data-inbox-filter="all">Tất cả (<?= count($messages) ?>)</button>
            <button type="button" class="an-chip" role="tab" aria-selected="false" data-inbox-filter="unread">Chưa đọc (<?= $inboxUnreadCount ?>)</button>
            <button type="button" class="an-chip" role="tab" aria-selected="false" data-inbox-filter="payment">Thanh toán (<?= $inboxCatCounts['payment'] ?>)</button>
            <button type="button" class="an-chip" role="tab" aria-selected="false" data-inbox-filter="reward">Phần thưởng (<?= $inboxCatCounts['reward'] ?>)</button>
            <button type="button" class="an-chip" role="tab" aria-selected="false" data-inbox-filter="system">Hệ thống (<?= $inboxCatCounts['system'] ?>)</button>
          </div>
          <label class="admin-inbox-search">
            <span class="sr-only">Tìm thông báo</span>
            <input type="search" id="an-inbox-search" placeholder="Tìm theo tiêu đề, nội dung..." autocomplete="off">
          </label>
        </div>

        <div class="admin-notice-list admin-inbox-list" id="an-inbox-list">
          <?php foreach ($messages as $x): ?>
            <?php
              $isUnread = !(int) ($x['is_read'] ?? 0);
              $cat = (string) ($x['category'] ?? 'system');
              if (!isset($adminCategoryLabels[$cat])) {
                  $cat = 'system';
              }
              $safeHref = kp_admin_center_safe_path($x['link_path']) && $x['link_path'] !== ''
                  ? (string) $x['link_path']
                  : '/quan-tri/thong-bao';
              $hasLink = $safeHref !== '/quan-tri/thong-bao';
              $rawSearch = $x['title'] . ' ' . $x['body'] . ' ' . $adminCategoryLabels[$cat];
              $searchBlob = function_exists('mb_strtolower') ? mb_strtolower($rawSearch, 'UTF-8') : strtolower($rawSearch);
            ?>
            <a class="an-inbox-item <?= $isUnread ? 'is-unread' : 'is-read' ?> an-cat-<?= kp_e($cat) ?>"
               href="<?= kp_e($safeHref) ?>"
               data-inbox-item="1"
               data-category="<?= kp_e($cat) ?>"
               data-state="<?= $isUnread ? 'unread' : 'read' ?>"
               data-search="<?= kp_e($searchBlob) ?>">
              <div class="an-inbox-meta">
                <span class="an-cat-pill an-cat-pill--<?= kp_e($cat) ?>"><?= kp_e($adminCategoryLabels[$cat]) ?></span>
                <?php if ($isUnread): ?><span class="an-state-badge is-new">Mới</span><?php endif; ?>
                <time><?= kp_e((string) $x['created_at']) ?></time>
              </div>
              <b><?= kp_e((string) $x['title']) ?></b>
              <span><?= kp_e((string) $x['body']) ?></span>
              <small><?= $isUnread ? 'Chưa đọc' : 'Đã đọc' ?><?= $hasLink ? ' · Mở trang xử lý ↗' : '' ?></small>
            </a>
          <?php endforeach; ?>
        </div>

        <div class="admin-inbox-filter-empty" id="an-inbox-filter-empty" hidden>
          <strong>Không có thông báo khớp bộ lọc</strong>
          <p>Thử đổi danh mục hoặc xóa từ khóa tìm kiếm.</p>
          <button type="button" class="an-chip" id="an-inbox-reset">Xem tất cả thông báo</button>
        </div>
      <?php endif; ?>
    </section>

    <section class="admin-notice-panel admin-broadcast-panel" id="broadcast">
      <header>
        <div>
          <div class="eyebrow">GỬI THÔNG BÁO</div>
          <h2>Thông báo toàn server</h2>
        </div>
        <span class="admin-broadcast-count"><?= $recipientCount === null ? 'Chưa tải được số tài khoản' : (number_format($recipientCount, 0, ',', '.') . ' tài khoản nhận') ?></span>
      </header>
      <p class="admin-broadcast-lead">Gửi vào hòm thông báo của tất cả tài khoản hiện có không bị khóa, kể cả người chơi đang offline. Người nhận sẽ thấy trạng thái chưa đọc và chấm đỏ khi vào website.</p>

      <div class="admin-broadcast-presets" aria-label="Mẫu thông báo nhanh">
        <span class="an-presets-label">Mẫu nhanh:</span>
        <button type="button" class="an-preset-chip"
                data-preset-title="Thông báo bảo trì &amp; cập nhật hệ thống"
                data-preset-body="Máy chủ sẽ tiến hành bảo trì ngắn để nâng cấp tính năng mới. Cảm ơn anh em đã đồng hành cùng Nghiện KPAH!"
                data-preset-link="/tin-tuc#thong-bao-cap-nhat">Bảo trì / Cập nhật</button>
        <button type="button" class="an-preset-chip"
                data-preset-title="Sự kiện mới đã mở trên toàn server!"
                data-preset-body="Sự kiện mới kèm nhiều phần quà hấp dẫn đã chính thức khởi động. Bấm xem chi tiết để không bỏ lỡ phần thưởng."
                data-preset-link="/tin-tuc">Sự kiện mới</button>
        <button type="button" class="an-preset-chip"
                data-preset-title="Ưu đãi Shop Combo giá rẻ đã lên kệ"
                data-preset-body="Nhiều gói combo trang bị gắn sẵn chỉ số, vật phẩm và ngọc đang giảm giá trực tiếp. Mua xong nhận ngay trong Hòm thư (/thu)!"
                data-preset-link="/shop-combo">Ưu đãi Shop Combo</button>
      </div>

      <form method="post" action="/quan-tri/thong-bao#broadcast" class="admin-broadcast-form" id="an-broadcast-form">
        <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
        <input type="hidden" name="action" value="broadcast">
        <input type="hidden" name="broadcast_token" value="<?= kp_e($issued['value']) ?>">

        <label class="an-field">
          <span class="an-field-head">
            <span>Tiêu đề</span>
            <small class="an-char-count" id="an-title-count"><?= function_exists('mb_strlen') ? mb_strlen($broadcastTitle, 'UTF-8') : strlen($broadcastTitle) ?>/120</small>
          </span>
          <input name="title" id="an-bc-title" maxlength="120" required placeholder="Ví dụ: Sự kiện Chủ nhật nhận quà lớn" value="<?= kp_e($broadcastTitle) ?>">
        </label>

        <label class="an-field">
          <span class="an-field-head">
            <span>Nội dung</span>
            <small class="an-char-count" id="an-body-count"><?= function_exists('mb_strlen') ? mb_strlen($broadcastBody, 'UTF-8') : strlen($broadcastBody) ?>/500</small>
          </span>
          <textarea name="body" id="an-bc-body" rows="5" maxlength="500" required placeholder="Nhập nội dung thông báo rõ ràng, ngắn gọn cho người chơi..."><?= kp_e($broadcastBody) ?></textarea>
        </label>

        <label class="an-field">
          <span class="an-field-head"><span>Liên kết xem chi tiết (không bắt buộc)</span></span>
          <select name="link_path" id="an-bc-link">
            <?php foreach ($broadcastPaths as $path => $label): ?>
              <option value="<?= kp_e($path) ?>"<?= $path === $broadcastPath ? ' selected' : '' ?>><?= kp_e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <div class="admin-broadcast-preview" aria-live="polite">
          <span class="an-preview-kicker">XEM TRƯỚC TRONG HỘP THƯ NGƯỜI CHƠI</span>
          <div class="an-preview-card">
            <span class="an-preview-dot" aria-hidden="true"></span>
            <div class="an-preview-content">
              <div class="an-preview-meta">
                <span class="an-cat-pill an-cat-pill--system">Hệ thống</span>
                <span class="an-state-badge is-new">Chưa đọc</span>
                <small>Vừa xong</small>
              </div>
              <strong id="an-preview-title"><?= kp_e($broadcastTitle !== '' ? $broadcastTitle : 'Tiêu đề thông báo sẽ hiện tại đây') ?></strong>
              <p id="an-preview-body"><?= kp_e($broadcastBody !== '' ? $broadcastBody : 'Nội dung chi tiết hiển thị cho mọi tài khoản trong mục Thông báo.') ?></p>
              <span class="an-preview-link" id="an-preview-link"<?= $broadcastPath === '' ? ' hidden' : '' ?>>Xem chi tiết ↗</span>
            </div>
          </div>
        </div>

        <label class="admin-broadcast-confirm">
          <input type="checkbox" name="confirm_all" value="1" required>
          <span>Tôi xác nhận gửi thông báo đến toàn bộ tài khoản không bị khóa.</span>
        </label>

        <button type="submit" class="an-submit-btn">Gửi thông báo toàn server ↗</button>
      </form>
    </section>
  </section>

</main>
<script src="/assets/js/admin-notifications.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/admin-notifications.js') ?>" defer></script>
</body>
</html>
