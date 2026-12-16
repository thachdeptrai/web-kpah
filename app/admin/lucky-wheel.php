<?php
/**
 * Admin Lucky Wheel & Spin Ticket Manager — /quan-tri/vong-quay
 * Full Admin control over:
 *   - Ticket Wheel (`ticket`) & Point Wheel (`point`): status, costs, 6 tier % pools, pity mode,
 *     Soft Pity start & step, Hard Pity threshold, live VNĐ/Red cost estimator, and prize items with custom options.
 *   - Spin Ticket Shop (`shop`): VNĐ pricing & bundles, 1-or-multi-account ticket grant/revoke,
 *     server-wide event ticket distribution (with min char level anti-clone filter), and `needs_review` reconciliation.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/lucky_wheel.php';

kp_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$admin = kp_admin_require('/quan-tri/dang-nhap', ['admin']);
$actor = (int) $admin['id'];
$adminName = (string) ($admin['username'] ?? ('Admin#' . $actor));
$csrf = kp_csrf_token();
$db = kp_db();

$reqTab = strtolower(trim((string) ($_GET['tab'] ?? $_POST['tab'] ?? '')));
if ($reqTab === 'tickets') $reqTab = 'shop';
$activeTab = in_array($reqTab, ['ticket', 'point', 'shop'], true) ? $reqTab : 'ticket';

$notice = '';
$error = '';
$flash = $_SESSION['kp_admin_wheel_flash'] ?? null;
unset($_SESSION['kp_admin_wheel_flash']);
if (is_array($flash) && (int) ($flash['actor'] ?? 0) === $actor) {
    $notice = (string) ($flash['message'] ?? '');
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!kp_admin_csrf_valid($_POST['csrf'] ?? '')) {
        $error = 'Phiên bảo mật không hợp lệ. Vui lòng tải lại trang.';
    } else {
        try {
            [$allowed] = kp_admin_limit('wheel-admin-write', (string) $actor, 80, 3600);
            if (!$allowed) throw new RuntimeException('Thao tác quá nhanh. Vui lòng chờ ít phút.');

            $action = (string) ($_POST['action'] ?? '');
            $redirectTab = $activeTab;

            if ($action === 'save_config') {
                $pool = kp_wheel_normalize_pool((string) ($_POST['pool'] ?? 'point'));
                kp_wheel_admin_save_config($db, $_POST, $pool);
                kp_admin_log_event('wheel_config_' . $pool . '_updated', $actor);
                $redirectTab = $pool;
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã cập nhật cấu hình, tỉ lệ & bảo hiểm cho ' . ($pool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng Point') . '.'];
            } elseif ($action === 'save_ticket_shop') {
                kp_wheel_admin_save_ticket_shop($db, $_POST);
                kp_admin_log_event('wheel_ticket_shop_updated', $actor);
                $redirectTab = 'shop';
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã cập nhật giá bán & gói Vé Quay bằng VNĐ.'];
            } elseif ($action === 'save_prize') {
                $editId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
                $pool = kp_wheel_normalize_pool((string) ($_POST['wheel_pool'] ?? 'point'));
                $savedId = kp_wheel_admin_save_prize($db, $_POST, $editId);
                kp_admin_log_event(($editId ? 'wheel_prize_edit_' : 'wheel_prize_add_') . $pool . '_' . $savedId, $actor);
                $redirectTab = $pool;
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => $editId ? ('Đã cập nhật ô thưởng #' . $savedId . '.') : ('Đã thêm ô thưởng mới #' . $savedId . ' vào ' . ($pool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng Point') . '.')];
            } elseif ($action === 'toggle_prize') {
                $pid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$pid) throw new InvalidArgumentException('ID ô thưởng không hợp lệ.');
                $db->prepare(kp_wheel_sql('UPDATE kp_lucky_wheel_prizes SET is_active = 1 - is_active WHERE id = ?'))->execute([$pid]);
                kp_admin_log_event('wheel_prize_toggle_' . $pid, $actor);
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã đổi trạng thái hiển thị ô thưởng #' . $pid . '.'];
            } elseif ($action === 'delete_prize') {
                $pid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$pid) throw new InvalidArgumentException('ID ô thưởng không hợp lệ.');
                $db->prepare(kp_wheel_sql('DELETE FROM kp_lucky_wheel_prizes WHERE id = ?'))->execute([$pid]);
                kp_admin_log_event('wheel_prize_delete_' . $pid, $actor);
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã xóa ô thưởng #' . $pid . '.'];
            } elseif ($action === 'prune_logs') {
                $deleted = kp_wheel_admin_prune_non_gold_logs($db);
                kp_admin_log_event('wheel_logs_pruned_' . $deleted, $actor);
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã xóa ' . number_format($deleted, 0, ',', '.') . ' dòng log quay cũ dưới bậc Vàng (chỉ giữ lại Vàng & Đỏ).'];
            } elseif ($action === 'adjust_tickets') {
                $rawUsers = preg_split('/[\r\n,;]+/', (string) ($_POST['usernames'] ?? '')) ?: [];
                $mode = (string) ($_POST['adjust_mode'] ?? 'grant');
                $qty = filter_var($_POST['tickets_qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
                if ($qty === false) throw new InvalidArgumentException('Số lượng Vé Quay phải từ 1 đến 100.000.');
                $reason = (string) ($_POST['reason'] ?? '');
                $notify = !empty($_POST['notify_users']);
                $res = kp_wheel_admin_adjust_tickets($db, $rawUsers, $mode, (int) $qty, $reason, $notify, $adminName);
                kp_admin_log_event('wheel_tickets_' . $mode . '_' . $res['count'] . 'acc_x' . $qty, $actor);
                $redirectTab = 'shop';
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => ($mode === 'grant' ? 'Đã tặng +' : 'Đã thu hồi -') . number_format((int) $qty, 0, ',', '.') . ' Vé Quay cho ' . $res['count'] . ' tài khoản.'];
            } elseif ($action === 'gift_all_tickets') {
                $token = $_POST['event_token'] ?? null;
                $issued = $_SESSION['kp_admin_wheel_event_token'] ?? null;
                if (!is_string($token) || !is_array($issued)
                    || (int) ($issued['actor'] ?? 0) !== $actor
                    || time() > (int) ($issued['expires'] ?? 0)
                    || !hash_equals((string) ($issued['value'] ?? ''), $token)) {
                    throw new InvalidArgumentException('Biểu mẫu phát Vé toàn server đã hết hạn hoặc đã gửi. Vui lòng tải lại trang.');
                }
                if (($_POST['confirm_all'] ?? '') !== '1') {
                    throw new InvalidArgumentException('Vui lòng tích xác nhận phát Vé sự kiện toàn server.');
                }
                $qty = filter_var($_POST['tickets_qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
                $minLv = filter_var($_POST['min_char_level'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999]]);
                if ($qty === false || $minLv === false) {
                    throw new InvalidArgumentException('Số lượng Vé hoặc cấp nhân vật tối thiểu không hợp lệ.');
                }
                $reason = (string) ($_POST['reason'] ?? '');
                $notify = !empty($_POST['notify_users']);
                unset($_SESSION['kp_admin_wheel_event_token']);
                $res = kp_wheel_admin_gift_all_tickets($db, (int) $qty, (int) $minLv, $reason, $notify, $adminName);
                kp_admin_log_event('wheel_tickets_event_all_' . $res['count'] . 'acc_x' . $qty, $actor);
                $redirectTab = 'shop';
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã phát sự kiện +' . number_format((int) $qty, 0, ',', '.') . ' Vé Quay cho ' . number_format((int) $res['count'], 0, ',', '.') . ' tài khoản hợp lệ!'];
            } elseif ($action === 'reconcile_ticket_order') {
                $oid = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $decision = (string) ($_POST['decision'] ?? '');
                $note = (string) ($_POST['note'] ?? '');
                if (!$oid) throw new InvalidArgumentException('ID đơn Vé Quay không hợp lệ.');
                $res = kp_wheel_admin_reconcile_ticket_order($db, (int) $oid, $decision, $adminName, $note);
                kp_admin_log_event('wheel_ticket_reconcile_' . $decision . '_' . $oid, $actor);
                $redirectTab = 'shop';
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => $decision === 'grant'
                    ? ('Đã cộng bù +' . number_format((int) $res['tickets_granted'], 0, ',', '.') . ' Vé Quay cho đơn #' . $oid . '.')
                    : ('Đã đánh dấu đóng đơn #' . $oid . '.')];
            } else {
                throw new InvalidArgumentException('Thao tác không hợp lệ.');
            }
            header('Location: /quan-tri/vong-quay?tab=' . rawurlencode($redirectTab), true, 303);
            exit;
        } catch (Throwable $e) {
            if (($e instanceof InvalidArgumentException || $e instanceof RuntimeException) && !($e instanceof PDOException)) {
                $error = $e->getMessage();
            } else {
                kp_log('wheel admin post failed', $e);
                $error = 'Không thể lưu thao tác lúc này. Kiểm tra lại dữ liệu hoặc log hệ thống.';
            }
        }
    }
}

$eventIssued = $_SESSION['kp_admin_wheel_event_token'] ?? null;
if (!is_array($eventIssued) || (int) ($eventIssued['actor'] ?? 0) !== $actor || time() > (int) ($eventIssued['expires'] ?? 0)) {
    $eventIssued = ['actor' => $actor, 'value' => bin2hex(random_bytes(32)), 'expires' => time() + 1800];
    $_SESSION['kp_admin_wheel_event_token'] = $eventIssued;
}

$rarities = kp_wheel_rarities();
$pointConfig = kp_wheel_default_config('point');
$ticketConfig = kp_wheel_default_config('ticket');
$ticketShop = kp_wheel_default_ticket_shop();
$pointPrizes = [];
$ticketPrizes = [];
$catalog = ['potions' => [], 'gems' => [], 'items' => [], 'attributes' => []];
$attentionOrders = [];
$recentTicketOrders = [];
$recentTicketLedger = [];
$ticketMetrics = ['wallets' => 0, 'circulating' => 0, 'bought' => 0, 'gifted' => 0, 'vnd_revenue' => 0];
$stats = ['spins' => 0, 'wins' => 0, 'spent' => 0];
$recentSpins = [];

try {
    $pointConfig = kp_wheel_get_config($db, false, 'point');
    $ticketConfig = kp_wheel_get_config($db, false, 'ticket');
    $ticketShop = kp_wheel_get_ticket_shop($db);
    $pointPrizes = kp_wheel_list_prizes($db, false, false, 'point');
    $ticketPrizes = kp_wheel_list_prizes($db, false, false, 'ticket');
    $catalog = kp_game_reward_catalog($db);
    $attentionOrders = kp_wheel_ticket_orders_recent($db, 50, true);
    $recentTicketOrders = kp_wheel_ticket_orders_recent($db, 30, false);
    $recentTicketLedger = kp_wheel_ticket_ledger_recent($db, 35);

    $stTm = $db->query(kp_wheel_sql('SELECT COUNT(*) AS wallets, COALESCE(SUM(balance),0) AS circulating, COALESCE(SUM(total_bought),0) AS bought, COALESCE(SUM(total_gifted),0) AS gifted FROM kp_lucky_wheel_ticket_wallet'))->fetch(PDO::FETCH_ASSOC);
    $vndRev = (int) ($db->query(kp_wheel_sql("SELECT COALESCE(SUM(vnd_cost),0) FROM kp_lucky_wheel_ticket_orders WHERE status = 'completed'"))->fetchColumn() ?: 0);
    if ($stTm) {
        $ticketMetrics = [
            'wallets' => (int) $stTm['wallets'],
            'circulating' => (int) $stTm['circulating'],
            'bought' => (int) $stTm['bought'],
            'gifted' => (int) $stTm['gifted'],
            'vnd_revenue' => $vndRev,
        ];
    }
} catch (Throwable $e) {
    kp_log('wheel admin load failed', $e);
    if ($error === '') {
        $error = 'Chưa tải được đầy đủ dữ liệu bảng Vòng quay. Hãy kiểm tra quyền DB hoặc chạy database/lucky_wheel_tickets_upgrade.sql.';
    }
}

// Resolve edit prize (?sua=ID) and auto-select its pool tab
$editPrize = null;
$editIdReq = filter_var($_GET['sua'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($editIdReq) {
    foreach (array_merge($ticketPrizes, $pointPrizes) as $p) {
        if ((int) $p['id'] === (int) $editIdReq) {
            $editPrize = $p;
            $activeTab = kp_wheel_normalize_pool((string) ($p['wheel_pool'] ?? 'point'));
            break;
        }
    }
}

$wheelPool = $activeTab === 'point' ? 'point' : 'ticket';
$config = $wheelPool === 'ticket' ? $ticketConfig : $pointConfig;
$allPrizes = $wheelPool === 'ticket' ? $ticketPrizes : $pointPrizes;
$odds = kp_wheel_compute_odds($config, $allPrizes);
$pityEst = kp_wheel_estimate_pity_metrics($config, $ticketShop);

if ($activeTab !== 'shop') {
    try {
        kp_wheel_prune_legacy_logs_once($db);
        $hasPoolCol = kp_wheel_column_exists($db, 'kp_lucky_wheel_spins', 'wheel_pool');
        if ($hasPoolCol) {
            $stS = $db->prepare(kp_wheel_sql('SELECT COUNT(*) AS spins, COALESCE(SUM(is_win),0) AS wins, COALESCE(SUM(points_spent),0) AS spent FROM kp_lucky_wheel_spins WHERE wheel_pool = ?'));
            $stS->execute([$wheelPool]);
            $rowS = $stS->fetch(PDO::FETCH_ASSOC);
            if ($rowS) $stats = ['spins' => (int) $rowS['spins'], 'wins' => (int) $rowS['wins'], 'spent' => (int) $rowS['spent']];
            $stRec = $db->prepare(kp_wheel_sql('SELECT s.*, u.username FROM kp_lucky_wheel_spins s LEFT JOIN team_user u ON u.id = s.user_id WHERE s.wheel_pool = ? ORDER BY s.id DESC LIMIT 35'));
            $stRec->execute([$wheelPool]);
            $recentSpins = $stRec->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rowS = $db->query(kp_wheel_sql('SELECT COUNT(*) AS spins, COALESCE(SUM(is_win),0) AS wins, COALESCE(SUM(points_spent),0) AS spent FROM kp_lucky_wheel_spins'))->fetch(PDO::FETCH_ASSOC);
            if ($rowS) $stats = ['spins' => (int) $rowS['spins'], 'wins' => (int) $rowS['wins'], 'spent' => (int) $rowS['spent']];
            $recentSpins = $db->query(kp_wheel_sql('SELECT s.*, u.username FROM kp_lucky_wheel_spins s LEFT JOIN team_user u ON u.id = s.user_id ORDER BY s.id DESC LIMIT 35'))->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        kp_log('wheel admin stats error', $e);
    }
}

$pickerPayload = [
    'potions' => array_values($catalog['potions'] ?? []),
    'gems' => array_values($catalog['gems'] ?? []),
    'items' => array_values($catalog['items'] ?? []),
    'attributes' => array_values($catalog['attributes'] ?? []),
    'ticketShop' => [
        'price_1_vnd' => (int) $ticketShop['price_1_vnd'],
        'pack10_qty' => (int) $ticketShop['pack10_qty'],
        'price_10_vnd' => (int) $ticketShop['price_10_vnd'],
        'pack50_qty' => (int) $ticketShop['pack50_qty'],
        'price_50_vnd' => (int) $ticketShop['price_50_vnd'],
    ],
    'pool' => $wheelPool,
];
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Quản trị Vòng Quay &amp; Vé Quay · KPAH</title>
<link rel="stylesheet" href="/assets/css/admin-home.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-home.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-nav.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-nav.css') ?>">
<link rel="stylesheet" href="/assets/css/site-responsive.css?v=<?= @filemtime(KP_ROOT . '/assets/css/site-responsive.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-theme.css') ?>">
<link rel="stylesheet" href="/assets/css/ui-system.css?v=<?= @filemtime(KP_ROOT . '/assets/css/ui-system.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-wheel-mail.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-wheel-mail.css') ?>">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/quan-tri"><span class="brand-icon"><img src="/assets/img/emblem.webp" width="50" height="50" alt=""></span><span><small>NGHIỆN KPAH · QUẢN TRỊ</small><strong>Vòng Quay &amp; Vé Quay</strong></span></a>
    <div class="top-actions"><a class="logout" href="/vong-quay" target="_blank" rel="noopener">Xem trang Vòng quay ↗</a><span class="user"><?= kp_e($adminName) ?></span><a class="logout" href="/quan-tri/dang-xuat">Đăng xuất ↗</a></div>
</header>
<?php kp_admin_nav('lucky-wheel', 'admin'); ?>

<main class="awm-shell">
    <?php if ($error !== ''): ?><div class="admin-notice-alert bad" role="alert"><?= kp_e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="admin-notice-alert good" role="status"><?= kp_e($notice) ?></div><?php endif; ?>

    <?php if ($attentionOrders): ?>
        <div class="admin-notice-alert bad" role="alert">
            Có <b><?= count($attentionOrders) ?></b> đơn mua Vé Quay bằng VNĐ đang cần đối soát!
            <a class="awm-alert-link" href="/quan-tri/vong-quay?tab=shop#reconcile">Xử lý ngay →</a>
        </div>
    <?php endif; ?>

    <!-- Top Admin Workspace Tabs -->
    <nav class="awm-tabs" aria-label="Phân khu quản trị Vòng quay">
        <a href="/quan-tri/vong-quay?tab=ticket" class="awm-tab<?= $activeTab === 'ticket' ? ' is-active' : '' ?>">
            <img class="awm-tab-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="22" height="22" alt="">
            <span>Vòng Vé Quay <small>(<?= count($ticketPrizes) ?> ô)</small></span>
        </a>
        <a href="/quan-tri/vong-quay?tab=point" class="awm-tab<?= $activeTab === 'point' ? ' is-active' : '' ?>">
            <span>★ Vòng Point Tích Lũy <small>(<?= count($pointPrizes) ?> ô)</small></span>
        </a>
        <a href="/quan-tri/vong-quay?tab=shop" class="awm-tab<?= $activeTab === 'shop' ? ' is-active' : '' ?>">
            <span>Cửa Hàng Vé VNĐ &amp; Phát Sự Kiện<?php if ($attentionOrders): ?> <b class="awm-tab-badge"><?= count($attentionOrders) ?></b><?php endif; ?></span>
        </a>
    </nav>

    <?php if ($activeTab === 'shop'): ?>
    <!-- ==================== TAB 3: TICKET SHOP, EVENT GIFTING & RECONCILE ==================== -->
    <section class="awm-metrics" aria-label="Thống kê Vé Quay">
        <div class="awm-metric"><span>Bán Vé bằng VNĐ</span><strong><?= (int) $ticketShop['is_active'] === 1 ? 'Đang mở' : 'Đang đóng' ?></strong></div>
        <div class="awm-metric"><span>Giá lẻ / Gói <?= (int) $ticketShop['pack10_qty'] ?></span><strong><?= number_format((int) $ticketShop['price_1_vnd'], 0, ',', '.') ?>đ / <?= number_format((int) $ticketShop['price_10_vnd'], 0, ',', '.') ?>đ</strong></div>
        <div class="awm-metric"><span>Vé đang lưu hành</span><strong><?= number_format($ticketMetrics['circulating'], 0, ',', '.') ?> vé</strong></div>
        <div class="awm-metric"><span>Đã bán / Đã tặng SK</span><strong><?= number_format($ticketMetrics['bought'], 0, ',', '.') ?> / <?= number_format($ticketMetrics['gifted'], 0, ',', '.') ?></strong></div>
        <div class="awm-metric"><span>Doanh thu bán Vé</span><strong><?= number_format($ticketMetrics['vnd_revenue'], 0, ',', '.') ?>đ</strong></div>
    </section>

    <?php if ($attentionOrders): ?>
    <section class="awm-card awm-card--warn" id="reconcile">
        <span class="eyebrow">CẦN XỬ LÝ NGAY</span>
        <h2>Đơn mua Vé Quay đã trừ VNĐ chờ đối soát (<?= count($attentionOrders) ?>)</h2>
        <div class="awm-table-wrap">
            <table class="awm-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Tài khoản</th>
                        <th class="awm-num">Số Vé</th>
                        <th class="awm-num">VNĐ đã trừ</th>
                        <th>Trạng thái / Lỗi</th>
                        <th>Thời gian</th>
                        <th>Đối soát</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($attentionOrders as $ao): ?>
                    <tr>
                        <td>#<?= (int) $ao['id'] ?></td>
                        <td><b><?= kp_e((string) $ao['username']) ?></b> (UID#<?= (int) $ao['user_id'] ?>)</td>
                        <td class="awm-num"><b><?= number_format((int) $ao['tickets_qty'], 0, ',', '.') ?></b></td>
                        <td class="awm-num"><?= number_format((int) $ao['vnd_cost'], 0, ',', '.') ?>đ</td>
                        <td><span class="awm-rarity-pill awm-rarity-pill--red"><?= kp_e((string) $ao['status']) ?></span><br><small><?= kp_e((string) ($ao['error_note'] ?? '')) ?></small></td>
                        <td><?= kp_e((string) $ao['created_at']) ?></td>
                        <td>
                            <div class="awm-row-actions">
                                <form method="post" action="/quan-tri/vong-quay?tab=shop" class="awm-inline-form" data-confirm="Xác nhận cộng bù <?= (int) $ao['tickets_qty'] ?> Vé Quay cho <?= kp_e((string) $ao['username']) ?>?">
                                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                    <input type="hidden" name="action" value="reconcile_ticket_order">
                                    <input type="hidden" name="order_id" value="<?= (int) $ao['id'] ?>">
                                    <input type="hidden" name="decision" value="grant">
                                    <button type="submit" class="awm-btn awm-btn--sm">Cộng bù Vé</button>
                                </form>
                                <form method="post" action="/quan-tri/vong-quay?tab=shop" class="awm-inline-form" data-confirm="Đóng đơn #<?= (int) $ao['id'] ?> (chỉ chọn sau khi đã xác minh/hoàn VNĐ thủ công)?">
                                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                    <input type="hidden" name="action" value="reconcile_ticket_order">
                                    <input type="hidden" name="order_id" value="<?= (int) $ao['id'] ?>">
                                    <input type="hidden" name="decision" value="close">
                                    <button type="submit" class="awm-btn awm-btn--danger">Đóng đơn</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <div class="awm-grid-2">
        <!-- Shop Pricing Config -->
        <section class="awm-card">
            <span class="eyebrow">BẢNG GIÁ VÉ QUAY BẰNG VNĐ</span>
            <h2>Cấu hình cửa hàng bán Vé Quay</h2>
            <form method="post" action="/quan-tri/vong-quay?tab=shop">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="save_ticket_shop">

                <div class="awm-check-row">
                    <label><input type="checkbox" name="ticket_shop_active" value="1"<?= (int) $ticketShop['is_active'] === 1 ? ' checked' : '' ?>> Mở bán Vé Quay bằng VNĐ trên web</label>
                    <label><input type="checkbox" name="allow_custom_qty" value="1"<?= (int) $ticketShop['allow_custom_qty'] === 1 ? ' checked' : '' ?>> Cho mua số lượng tùy chọn</label>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label for="shop-p1">Giá mua lẻ 1 Vé (VNĐ)</label>
                        <input id="shop-p1" type="number" name="price_1_vnd" min="1000" step="1000" required value="<?= (int) $ticketShop['price_1_vnd'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="shop-maxc">Tối đa mua tùy chọn / lần</label>
                        <input id="shop-maxc" type="number" name="max_custom_qty" min="1" max="5000" required value="<?= (int) $ticketShop['max_custom_qty'] ?>">
                    </div>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label for="shop-q10">Gói ưu đãi 1 — Số lượng Vé</label>
                        <input id="shop-q10" type="number" name="pack10_qty" min="2" max="500" required value="<?= (int) $ticketShop['pack10_qty'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="shop-p10">Gói ưu đãi 1 — Giá VNĐ</label>
                        <input id="shop-p10" type="number" name="price_10_vnd" min="1000" step="1000" required value="<?= (int) $ticketShop['price_10_vnd'] ?>">
                    </div>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label for="shop-q50">Gói ưu đãi 2 — Số lượng Vé</label>
                        <input id="shop-q50" type="number" name="pack50_qty" min="2" max="2000" required value="<?= (int) $ticketShop['pack50_qty'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="shop-p50">Gói ưu đãi 2 — Giá VNĐ</label>
                        <input id="shop-p50" type="number" name="price_50_vnd" min="1000" step="1000" required value="<?= (int) $ticketShop['price_50_vnd'] ?>">
                    </div>
                </div>

                <button type="submit" class="awm-btn">Lưu bảng giá Vé Quay</button>
            </form>
        </section>

        <!-- Single/Multi Account Grant or Revoke -->
        <section class="awm-card">
            <span class="eyebrow">TẶNG QUÀ / ĐIỀU CHỈNH CÁ NHÂN</span>
            <h2>Tặng hoặc thu hồi Vé Quay theo tài khoản</h2>
            <form method="post" action="/quan-tri/vong-quay?tab=shop">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="adjust_tickets">

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label for="adj-mode">Thao tác</label>
                        <select id="adj-mode" name="adjust_mode">
                            <option value="grant">Tặng thêm Vé Quay (+)</option>
                            <option value="revoke">Thu hồi Vé Quay (-)</option>
                        </select>
                    </div>
                    <div class="awm-field">
                        <label for="adj-qty">Số lượng Vé / tài khoản</label>
                        <input id="adj-qty" type="number" name="tickets_qty" min="1" max="100000" required value="5">
                    </div>
                </div>

                <div class="awm-field">
                    <label for="adj-users">Tên tài khoản (username — mỗi dòng hoặc cách nhau bằng dấu phẩy, tối đa 100 TK)</label>
                    <textarea id="adj-users" name="usernames" rows="3" required placeholder="VD:&#10;nguoichoi1&#10;nguoichoi2"></textarea>
                </div>

                <div class="awm-field">
                    <label for="adj-reason">Lý do / Tên sự kiện</label>
                    <input id="adj-reason" type="text" name="reason" maxlength="140" required placeholder="VD: Quà đua top tuần · Quà livestream">
                </div>

                <div class="awm-check-row">
                    <label><input type="checkbox" name="notify_users" value="1" checked> Gửi thông báo vào hộp thư /thong-bao của người nhận</label>
                </div>

                <button type="submit" class="awm-btn">Thực hiện cộng / trừ Vé Quay</button>
            </form>
        </section>
    </div>

    <!-- Server-wide Event Ticket Gift -->
    <section class="awm-card">
        <span class="eyebrow">PHÁT SỰ KIỆN TOÀN SERVER</span>
        <h2>Tặng Vé Quay cho toàn bộ người chơi đang hoạt động</h2>
        <form method="post" action="/quan-tri/vong-quay?tab=shop" data-confirm="Xác nhận phát Vé Quay sự kiện cho toàn bộ tài khoản thỏa điều kiện? Thao tác sẽ cộng ngay vào ví vé.">
            <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
            <input type="hidden" name="action" value="gift_all_tickets">
            <input type="hidden" name="event_token" value="<?= kp_e((string) $eventIssued['value']) ?>">

            <div class="awm-form-grid-3">
                <div class="awm-field">
                    <label for="ev-qty">Số Vé tặng mỗi tài khoản (1–1.000)</label>
                    <input id="ev-qty" type="number" name="tickets_qty" min="1" max="1000" required value="2">
                </div>
                <div class="awm-field">
                    <label for="ev-minlv">Lọc chống clone: NV đạt cấp tối thiểu (0 = mọi TK)</label>
                    <input id="ev-minlv" type="number" name="min_char_level" min="0" max="999" required value="20">
                </div>
                <div class="awm-field">
                    <label for="ev-reason">Tên sự kiện / Lời nhắn</label>
                    <input id="ev-reason" type="text" name="reason" maxlength="140" required placeholder="VD: Quà sự kiện cuối tuần · Đền bù bảo trì">
                </div>
            </div>

            <div class="awm-check-row">
                <label><input type="checkbox" name="notify_users" value="1" checked> Tự động gửi thông báo tới /thong-bao cho từng tài khoản nhận</label>
                <label><input type="checkbox" name="confirm_all" value="1" required> Tôi xác nhận phát Vé Quay sự kiện toàn server (chỉ tài khoản chưa bị khóa ban=0)</label>
            </div>
            <button type="submit" class="awm-btn">Phát Vé Sự Kiện Toàn Server</button>
        </form>
    </section>

    <div class="awm-grid-2">
        <!-- Recent VNĐ Ticket Orders -->
        <section class="awm-card">
            <span class="eyebrow">ĐƠN MUA VÉ BẰNG VNĐ</span>
            <h2>30 đơn mua Vé gần nhất</h2>
            <?php if (!$recentTicketOrders): ?>
                <p class="awm-muted">Chưa có giao dịch mua Vé Quay bằng VNĐ.</p>
            <?php else: ?>
            <div class="awm-table-wrap">
                <table class="awm-table">
                    <thead>
                        <tr><th>ID</th><th>Tài khoản</th><th class="awm-num">Vé</th><th class="awm-num">VNĐ</th><th>Trạng thái</th><th>Thời gian</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentTicketOrders as $to): ?>
                        <tr>
                            <td>#<?= (int) $to['id'] ?></td>
                            <td><b><?= kp_e((string) $to['username']) ?></b></td>
                            <td class="awm-num">+<?= number_format((int) $to['tickets_qty'], 0, ',', '.') ?></td>
                            <td class="awm-num"><?= number_format((int) $to['vnd_cost'], 0, ',', '.') ?>đ</td>
                            <td><span class="awm-rarity-pill awm-rarity-pill--<?= $to['status'] === 'completed' ? 'green' : ($to['status'] === 'failed' ? 'gray' : 'red') ?>"><?= kp_e((string) $to['status']) ?></span></td>
                            <td><?= kp_e((string) $to['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <!-- Ticket Ledger Audit -->
        <section class="awm-card">
            <span class="eyebrow">SỔ CÁI BIẾN ĐỘNG VÉ</span>
            <h2>35 biến động Vé Quay gần nhất</h2>
            <?php if (!$recentTicketLedger): ?>
                <p class="awm-muted">Chưa có biến động Vé Quay.</p>
            <?php else: ?>
            <div class="awm-table-wrap">
                <table class="awm-table">
                    <thead>
                        <tr><th>Tài khoản</th><th class="awm-num">Biến động</th><th class="awm-num">Sau GD</th><th>Nguồn / Ghi chú</th><th>Thời gian</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentTicketLedger as $tl):
                        $d = (int) $tl['tickets_delta'];
                    ?>
                        <tr>
                            <td><b><?= kp_e((string) ($tl['username'] ?? ('UID#' . $tl['user_id']))) ?></b></td>
                            <td class="awm-num"><b class="<?= $d >= 0 ? 'awm-state-on' : 'awm-state-off' ?>"><?= $d >= 0 ? ('+' . number_format($d, 0, ',', '.')) : number_format($d, 0, ',', '.') ?></b></td>
                            <td class="awm-num"><?= number_format((int) $tl['balance_after'], 0, ',', '.') ?></td>
                            <td><small><?= kp_e((string) $tl['source_type']) ?></small> · <?= kp_e((string) $tl['note']) ?></td>
                            <td><?= kp_e((string) $tl['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <?php else: ?>
    <!-- ==================== TAB 1 & TAB 2: TICKET WHEEL / POINT WHEEL FULL CONFIG ==================== -->
    <?php
    $unitShort = $wheelPool === 'ticket' ? 'Vé' : 'Pt';
    $poolTitle = $wheelPool === 'ticket' ? 'Vòng Vé Quay' : 'Vòng Point Tích Lũy';
    ?>
    <section class="awm-metrics" aria-label="Thống kê vòng quay">
        <div class="awm-metric"><span>Trạng thái (<?= kp_e($poolTitle) ?>)</span><strong><?= (int) $config['is_active'] === 1 ? 'Đang mở' : 'Đang tạm đóng' ?></strong></div>
        <div class="awm-metric"><span>Giá quay x1 / x10</span><strong><?= number_format((int) $config['cost_x1']) ?> / <?= number_format((int) $config['cost_x10']) ?> <?= kp_e($unitShort) ?></strong></div>
        <div class="awm-metric"><span>Bảo hiểm (<?= kp_e((string) $config['pity_mode']) ?>)</span><strong><?= (string) $config['pity_mode'] === 'off' ? 'Tắt' : ((int) $config['pity_target'] . ' lượt') ?></strong></div>
        <div class="awm-metric"><span>Tổng lượt đã quay</span><strong><?= number_format($stats['spins'], 0, ',', '.') ?></strong></div>
        <div class="awm-metric"><span>Tổng <?= kp_e($unitShort) ?> đã tiêu</span><strong><?= number_format($stats['spent'], 0, ',', '.') ?> <?= kp_e($unitShort) ?></strong></div>
    </section>

    <div class="awm-grid-2">
        <!-- Panel 1: Full Config, Rarity Pools & Soft/Hard Pity + Live Estimator -->
        <section class="awm-card">
            <span class="eyebrow">CẤU HÌNH TOÀN BỘ · <?= kp_e(function_exists('mb_strtoupper') ? mb_strtoupper($poolTitle, 'UTF-8') : strtoupper($poolTitle)) ?></span>
            <h2>Giá quay, Tỉ lệ 6 nhóm &amp; Bảo hiểm Đỏ / Vàng</h2>
            <form method="post" action="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>" id="awm-config-form">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="save_config">
                <input type="hidden" name="pool" value="<?= kp_e($wheelPool) ?>">

                <div class="awm-check-row">
                    <label><input type="checkbox" name="is_active" value="1"<?= (int) $config['is_active'] === 1 ? ' checked' : '' ?>> Mở <?= kp_e($poolTitle) ?> cho người chơi</label>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field">
                        <label for="cfg-x1">Giá Quay ×1 (<?= kp_e($unitShort) ?>)</label>
                        <input id="cfg-x1" type="number" name="cost_x1" min="1" required value="<?= (int) $config['cost_x1'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="cfg-x10">Giá Quay ×10 (<?= kp_e($unitShort) ?>)</label>
                        <input id="cfg-x10" type="number" name="cost_x10" min="1" required value="<?= (int) $config['cost_x10'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="cfg-exp">Hạn thư quà (ngày, 0=VV)</label>
                        <input id="cfg-exp" type="number" name="mail_expire_days" min="0" required value="<?= (int) $config['mail_expire_days'] ?>">
                    </div>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field">
                        <label>Chúc may mắn lần sau (%)</label>
                        <input type="text" name="miss_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['miss_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Xám — Phổ thông (%)</label>
                        <input type="text" name="gray_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['gray_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Xanh lục — Tinh anh (%)</label>
                        <input type="text" name="green_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['green_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Tím — Hiếm (%)</label>
                        <input type="text" name="purple_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['purple_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Vàng — Sử thi (%)</label>
                        <input type="text" name="gold_pct" data-wheel-pct id="cfg-gold-pct" required value="<?= kp_e((string) ((int) $config['gold_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Đỏ — Thần thoại (%)</label>
                        <input type="text" name="red_pct" data-wheel-pct id="cfg-red-pct" required value="<?= kp_e((string) ((int) $config['red_bp'] / 100)) ?>">
                    </div>
                </div>

                <p class="awm-hint-sum">
                    Tổng tỉ lệ 6 nhóm: <span id="awm-pct-sum" class="awm-sum-ok">100.00%</span> (bắt buộc bằng 100%). Các món cùng màu tự chia đều quỹ % của màu đó.
                </p>

                <!-- Admin-editable Pity Configuration -->
                <div class="awm-pity-panel">
                    <strong class="awm-pity-panel-title">Cấu hình Bảo hiểm (Hard Pity &amp; Soft Pity)</strong>
                    <div class="awm-form-grid">
                        <div class="awm-field">
                            <label for="cfg-pity-mode">Loại bảo hiểm</label>
                            <select id="cfg-pity-mode" name="pity_mode">
                                <option value="red_only"<?= $config['pity_mode'] === 'red_only' ? ' selected' : '' ?>>Chỉ bảo hiểm Đỏ (trúng Vàng không reset)</option>
                                <option value="gold_or_red"<?= $config['pity_mode'] === 'gold_or_red' ? ' selected' : '' ?>>Bảo hiểm Vàng hoặc Đỏ</option>
                                <option value="off"<?= $config['pity_mode'] === 'off' ? ' selected' : '' ?>>Tắt bảo hiểm</option>
                            </select>
                        </div>
                        <div class="awm-field">
                            <label for="cfg-pity-target">Mốc bảo hiểm cứng (Hard Pity — lượt)</label>
                            <input id="cfg-pity-target" type="number" name="pity_target" min="0" max="5000" required value="<?= (int) $config['pity_target'] ?>">
                        </div>
                    </div>
                    <div class="awm-form-grid">
                        <div class="awm-field">
                            <label for="cfg-soft-start">Bắt đầu tăng tỉ lệ Soft Pity ở lượt (0 = tắt)</label>
                            <input id="cfg-soft-start" type="number" name="soft_pity_start" min="0" max="5000" required value="<?= (int) $config['soft_pity_start'] ?>">
                        </div>
                        <div class="awm-field">
                            <label for="cfg-soft-step">Mỗi lượt Soft Pity cộng thêm (%)</label>
                            <input id="cfg-soft-step" type="text" name="soft_pity_step_pct" required value="<?= kp_e((string) ((int) $config['soft_pity_step_bp'] / 100)) ?>">
                        </div>
                    </div>

                    <div class="awm-estimator" id="awm-pity-estimator" aria-live="polite">
                        <strong>Ước tính thực tế (tự động cập nhật khi sửa số):</strong>
                        <p id="awm-est-line">
                            <?php if ($pityEst['expected_spins'] !== null): ?>
                                Trung bình <b><?= number_format((float) $pityEst['expected_spins'], 1, ',', '.') ?> lượt</b> / 1 lần nổ (50% nổ quanh lượt <b><?= (int) $pityEst['median_spins'] ?></b><?= $pityEst['max_spins'] ? (' · Trần tối đa <b>' . (int) $pityEst['max_spins'] . ' lượt</b>') : '' ?>).
                                <?php if ($wheelPool === 'ticket'): ?>
                                    Chi phí VNĐ TB: <b><?= number_format((int) $pityEst['expected_vnd_pack10'], 0, ',', '.') ?>đ</b> (gói <?= (int) $ticketShop['pack10_qty'] ?> vé) – <b><?= number_format((int) $pityEst['expected_vnd_single'], 0, ',', '.') ?>đ</b> (vé lẻ)<?= $pityEst['max_vnd_pack10'] ? (' · Trần: <b>' . number_format((int) $pityEst['max_vnd_pack10'], 0, ',', '.') . 'đ</b>') : '' ?> · Nổ sớm 30 lượt đầu: <b><?= number_format((float) $pityEst['early30_pct'], 1, ',', '.') ?>%</b>.
                                <?php endif; ?>
                            <?php else: ?>
                                Tỉ lệ và bảo hiểm đều bằng 0%.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <button type="submit" class="awm-btn">Lưu cấu hình &amp; tỉ lệ</button>
            </form>
        </section>

        <!-- Panel 2: Add / Edit Prize with Visual Catalog Search & Custom Item Attributes -->
        <section class="awm-card">
            <span class="eyebrow"><?= $editPrize ? ('CHỈNH SỬA Ô #' . (int) $editPrize['id']) : ('THÊM ĐỒ VÀO ' . kp_e(function_exists('mb_strtoupper') ? mb_strtoupper($poolTitle, 'UTF-8') : strtoupper($poolTitle))) ?></span>
            <h2><?= $editPrize ? 'Cập nhật ô phần thưởng' : 'Thêm phần thưởng mới vào ' . $poolTitle ?></h2>

            <div class="awm-preview-wrap">
                <div class="awm-preview-tile" id="awm-preview-tile" data-rarity="<?= kp_e($editPrize['rarity'] ?? 'gray') ?>" data-icon="<?= kp_e($editPrize['icon_url'] ?? '') ?>"></div>
                <div>
                    <small class="awm-preview-caption">Xem trước khung viền độ hiếm:</small>
                    <strong id="awm-preview-name"><?= kp_e($editPrize['title'] ?? 'Tên hiển thị tự động theo vật phẩm') ?></strong>
                </div>
            </div>

            <form method="post" action="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="save_prize">
                <input type="hidden" name="wheel_pool" value="<?= kp_e($wheelPool) ?>">
                <?php if ($editPrize): ?><input type="hidden" name="id" value="<?= (int) $editPrize['id'] ?>"><?php endif; ?>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label for="awm-rarity">Màu viền độ hiếm</label>
                        <select id="awm-rarity" name="rarity">
                            <?php foreach ($rarities as $rKey => $rMeta): ?>
                                <option value="<?= kp_e($rKey) ?>"<?= ($editPrize['rarity'] ?? 'gray') === $rKey ? ' selected' : '' ?>><?= kp_e($rMeta['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="awm-field">
                        <label for="awm-reward-kind">Loại phần thưởng</label>
                        <?php $curKind = $editPrize['reward_kind'] ?? 'item'; ?>
                        <select id="awm-reward-kind" name="reward_kind">
                            <option value="item"<?= $curKind === 'item' ? ' selected' : '' ?>>Trang bị (data_item)</option>
                            <option value="potion"<?= $curKind === 'potion' ? ' selected' : '' ?>>Vật phẩm / Potion (data_potion)</option>
                            <option value="gem"<?= $curKind === 'gem' ? ' selected' : '' ?>>Ngọc / Nguyên liệu (GemTemplate)</option>
                            <option value="xu"<?= $curKind === 'xu' ? ' selected' : '' ?>>Xu (tiền game)</option>
                            <option value="luong"<?= $curKind === 'luong' ? ' selected' : '' ?>>Lượng mở</option>
                            <option value="luong_lock"<?= $curKind === 'luong_lock' ? ' selected' : '' ?>>Lượng khóa</option>
                        </select>
                    </div>
                </div>

                <div class="awm-picker-box" id="awm-picker-wrap">
                    <div class="awm-form-grid">
                        <div class="awm-field awm-field--tight">
                            <label for="awm-picker-search">Tìm nhanh theo Tên hoặc ID</label>
                            <input id="awm-picker-search" type="text" placeholder="VD: phượng hoàng, hoa tuyết, ngọc 7 sao...">
                        </div>
                        <div class="awm-field awm-field--tight">
                            <label for="awm-ref-id">ID mẫu (tự điền khi bấm chọn)</label>
                            <input id="awm-ref-id" type="number" name="ref_id" value="<?= (int) ($editPrize['ref_id'] ?? 0) ?>">
                        </div>
                    </div>
                    <div class="awm-picker-results" id="awm-picker-results"></div>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field">
                        <label for="awm-amount">Số lượng nhận</label>
                        <input id="awm-amount" type="number" name="amount" min="1" required value="<?= (int) ($editPrize['amount'] ?? 1) ?>">
                    </div>
                    <div class="awm-field">
                        <label for="awm-stock">Giới hạn SL (trống = vô hạn)</label>
                        <input id="awm-stock" type="number" name="stock" min="0" placeholder="Vô hạn" value="<?= $editPrize && $editPrize['stock'] !== null ? (int) $editPrize['stock'] : '' ?>">
                    </div>
                    <div class="awm-field">
                        <label for="awm-sort">Thứ tự sắp xếp</label>
                        <input id="awm-sort" type="number" name="sort_order" value="<?= (int) ($editPrize['sort_order'] ?? 0) ?>">
                    </div>
                </div>

                <div class="awm-form-grid" id="awm-item-opts">
                    <div class="awm-field">
                        <label>Hệ phái Trang bị (-1 = theo phái NV nhận)</label>
                        <input type="number" name="item_class" min="-1" max="4" value="<?= (int) ($editPrize['item_class'] ?? -1) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Hạn sử dụng Trang bị (ngày, 0 = Vĩnh viễn)</label>
                        <input type="number" name="expire_days" min="0" value="<?= (int) ($editPrize['expire_days'] ?? 0) ?>">
                    </div>
                </div>

                <!-- Custom Item Attributes Builder (for Trang bị / data_item) -->
                <div class="awm-attr-builder" id="awm-attr-builder">
                    <label for="awm-item-attr">Chỉ số / Option tùy chỉnh cho Trang bị (tối đa 12 dòng, định dạng <code>id-giatri;id-giatri</code>)</label>
                    <div class="awm-attr-add-row">
                        <select id="awm-attr-select" aria-label="Chọn chỉ số trang bị">
                            <option value="">-- Chọn chỉ số để thêm nhanh --</option>
                            <?php foreach (($catalog['attributes'] ?? []) as $at): ?>
                                <option value="<?= (int) $at['id'] ?>">#<?= (int) $at['id'] ?> · <?= kp_e((string) $at['name']) ?> (tối đa <?= number_format((int) $at['max'], 0, ',', '.') ?><?= !empty($at['percent']) ? '%' : '' ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <input id="awm-attr-val" type="number" min="1" max="999999" placeholder="Giá trị">
                        <button type="button" class="awm-btn awm-btn--ghost awm-btn--sm" id="awm-attr-add-btn">+ Thêm chỉ số</button>
                    </div>
                    <div class="awm-attr-chips" id="awm-attr-chips"></div>
                    <input id="awm-item-attr" type="text" name="item_attr" maxlength="255" placeholder="VD: 0-500;5-20 (để trống = dùng chỉ số mặc định)" value="<?= kp_e((string) ($editPrize['item_attr'] ?? '')) ?>">
                </div>

                <div class="awm-field">
                    <label for="awm-title">Tên hiển thị trên Vòng quay (để trống = tự đặt theo tên vật phẩm)</label>
                    <input id="awm-title" type="text" name="title" maxlength="100" value="<?= kp_e($editPrize['title'] ?? '') ?>">
                </div>

                <div class="awm-check-row">
                    <label><input type="checkbox" name="is_locked" value="1"<?= !empty($editPrize['is_locked']) ? ' checked' : '' ?>> Khóa vật phẩm/ngọc</label>
                    <label><input type="checkbox" name="is_active" value="1"<?= !$editPrize || !empty($editPrize['is_active']) ? ' checked' : '' ?>> Mở ô này trên Vòng quay</label>
                </div>

                <div class="awm-btn-row">
                    <button type="submit" class="awm-btn"><?= $editPrize ? 'Lưu cập nhật ô thưởng' : '+ Thêm vào ' . $poolTitle ?></button>
                    <?php if ($editPrize): ?><a href="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>" class="awm-btn awm-btn--ghost">Hủy sửa</a><?php endif; ?>
                </div>
            </form>
        </section>
    </div>

    <!-- Panel 3: Current Prizes Table -->
    <section class="awm-card">
        <span class="eyebrow">DANH SÁCH <?= kp_e(function_exists('mb_strtoupper') ? mb_strtoupper($poolTitle, 'UTF-8') : strtoupper($poolTitle)) ?> (<?= count($odds['prizes']) ?> Ô)</span>
        <h2>Các ô phần thưởng &amp; Tỉ lệ thực tế</h2>
        <p class="awm-subnote">Tỉ lệ ô "Chúc bạn may mắn lần sau" thực tế hiện tại: <b><?= number_format((float) $odds['miss_percent'], 2, ',', '.') ?>%</b></p>

        <?php if (!$odds['prizes']): ?>
            <p class="awm-muted">Chưa có ô phần thưởng nào cho <?= kp_e($poolTitle) ?>. Hãy thêm vật phẩm ở khung phía trên.</p>
        <?php else: ?>
        <div class="awm-table-wrap">
            <table class="awm-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Icon</th>
                        <th>Tên phần thưởng &amp; Chỉ số</th>
                        <th>Bậc hiếm</th>
                        <th>Loại / SL</th>
                        <th class="awm-num">% Thực tế</th>
                        <th class="awm-num">Kho / Đã nổ</th>
                        <th>Trạng thái</th>
                        <th>Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($odds['prizes'] as $p):
                    $rk = (string) $p['rarity'];
                    $rm = $rarities[$rk] ?? $rarities['gray'];
                ?>
                    <tr>
                        <td>#<?= (int) $p['id'] ?></td>
                        <td><?php if ($p['icon_url'] !== ''): ?><img class="awm-pixel-icon" src="<?= kp_e($p['icon_url']) ?>" width="28" height="28" alt=""><?php else: ?>✦<?php endif; ?></td>
                        <td>
                            <strong><?= kp_e((string) $p['title']) ?></strong><?= !empty($p['is_locked']) ? ' <small>(Khóa)</small>' : '' ?>
                            <?php if (!empty($p['attr_labels'])): ?>
                                <div class="awm-attr-list-inline"><?= kp_e(implode(' · ', $p['attr_labels'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="awm-rarity-pill awm-rarity-pill--<?= kp_e($rk) ?>"><?= kp_e($rm['short']) ?></span></td>
                        <td><?= kp_e((string) $p['reward_kind']) ?><?= (int) $p['ref_id'] >= 0 ? (' #' . (int) $p['ref_id']) : '' ?> × <?= number_format((int) $p['amount']) ?></td>
                        <td class="awm-num"><b><?= number_format((float) $p['percent'], 3, ',', '.') ?>%</b></td>
                        <td class="awm-num"><?= $p['stock'] === null ? '∞' : (int) $p['stock'] ?> / <?= (int) $p['won_count'] ?></td>
                        <td><?= (int) $p['is_active'] === 1 ? '<b class="awm-state-on">Đang mở</b>' : '<span class="awm-state-off">Đã ẩn</span>' ?></td>
                        <td>
                            <div class="awm-row-actions">
                                <a class="awm-btn awm-btn--ghost awm-btn--sm" href="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>&amp;sua=<?= (int) $p['id'] ?>">Sửa</a>
                                <form method="post" action="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>" class="awm-inline-form">
                                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_prize">
                                    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                                    <button type="submit" class="awm-btn awm-btn--ghost awm-btn--sm"><?= (int) $p['is_active'] === 1 ? 'Ẩn' : 'Mở' ?></button>
                                </form>
                                <form method="post" action="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>" class="awm-inline-form" data-confirm="Xóa ô phần thưởng này?">
                                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_prize">
                                    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                                    <button type="submit" class="awm-btn awm-btn--danger">Xóa</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Panel 4: Recent Spins Audit -->
    <section class="awm-card">
        <div class="awm-card-head-row">
            <div>
                <span class="eyebrow">NHẬT KÝ QUAY THƯỞNG · <?= kp_e(function_exists('mb_strtoupper') ? mb_strtoupper($poolTitle, 'UTF-8') : strtoupper($poolTitle)) ?></span>
                <h2>35 lượt quay gần nhất</h2>
            </div>
            <form method="post" action="/quan-tri/vong-quay?tab=<?= kp_e($wheelPool) ?>" class="awm-inline-form" data-confirm="Xóa hết toàn bộ log quay dưới bậc Vàng (chỉ giữ lại vật phẩm Vàng & Đỏ)?">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="prune_logs">
                <button type="submit" class="awm-btn awm-btn--danger">Xóa log cũ (chỉ giữ Vàng &amp; Đỏ)</button>
            </form>
        </div>
        <?php if (!$recentSpins): ?>
            <p class="awm-muted">Chưa có dữ liệu người chơi quay thưởng ở vòng này.</p>
        <?php else: ?>
        <div class="awm-table-wrap">
            <table class="awm-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Tài khoản</th>
                        <th>Nhân vật</th>
                        <th>Kết quả</th>
                        <th>Bậc</th>
                        <th class="awm-num"><?= kp_e($unitShort) ?></th>
                        <th>Mã Thư</th>
                        <th>Thời gian</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recentSpins as $s): ?>
                    <tr>
                        <td>#<?= (int) $s['id'] ?></td>
                        <td><?= kp_e((string) ($s['username'] ?? ('UID#' . $s['user_id']))) ?></td>
                        <td><b><?= kp_e((string) $s['char_name']) ?></b></td>
                        <td><?= kp_e((string) $s['prize_title']) ?></td>
                        <td><span class="awm-rarity-pill awm-rarity-pill--<?= kp_e((string) $s['rarity']) ?>"><?= kp_e((string) $s['rarity']) ?></span></td>
                        <td class="awm-num"><?= (int) $s['points_spent'] > 0 ? ('-' . number_format((int) $s['points_spent'])) : '—' ?></td>
                        <td><?= $s['mail_id'] ? ('#' . (int) $s['mail_id']) : '—' ?></td>
                        <td><?= kp_e((string) $s['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>

<script id="awm-catalog-json" type="application/json"><?= json_encode($pickerPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="/assets/js/admin-reward-picker.js?v=<?= @filemtime(KP_ROOT . '/assets/js/admin-reward-picker.js') ?>" defer></script>
</body>
</html>
