<?php
/**
 * Admin Web Mailbox Sender — /quan-tri/hom-thu
 * Send in-game reward mails directly from the browser to a single character (online/offline)
 * or to the entire server (kpah_mail_global), shared seamlessly with KPAHSERVER Java MailService.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/mailbox.php';

kp_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$admin = kp_admin_require('/quan-tri/dang-nhap', ['admin']);
$actor = (int) $admin['id'];
$csrf = kp_csrf_token();
$db = kp_db();

$notice = '';
$error = '';
try {
    kp_mailbox_ensure_tables($db);
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$flash = $_SESSION['kp_admin_mail_flash'] ?? null;
unset($_SESSION['kp_admin_mail_flash']);
if (is_array($flash) && (int) ($flash['actor'] ?? 0) === $actor) {
    $notice = (string) ($flash['message'] ?? '');
}

$nonce = (string) ($_SESSION['kp_admin_mail_nonce'] ?? '');
if (!preg_match('/\A[a-f0-9]{32}\z/D', $nonce)) {
    $nonce = bin2hex(random_bytes(16));
    $_SESSION['kp_admin_mail_nonce'] = $nonce;
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!kp_admin_csrf_valid($_POST['csrf'] ?? '')) {
        $error = 'Phiên bảo mật không hợp lệ. Vui lòng tải lại trang.';
    } else {
        try {
            [$allowed] = kp_admin_limit('mailbox-admin-write', (string) $actor, 45, 3600);
            if (!$allowed) throw new RuntimeException('Thao tác quá nhiều. Vui lòng chờ ít phút.');

            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'send_mail') {
                if (!hash_equals($nonce, (string) ($_POST['mail_nonce'] ?? ''))) {
                    throw new RuntimeException('Biểu mẫu gửi quà đã được xử lý hoặc hết hạn. Vui lòng thử lại.');
                }
                $_SESSION['kp_admin_mail_nonce'] = bin2hex(random_bytes(16));

                $scope = (string) ($_POST['send_scope'] ?? 'single');
                $mailType = filter_var($_POST['mail_type'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 6]]);
                if ($mailType === false) $mailType = KP_MAIL_TYPE_ADMIN;
                $senderName = trim((string) ($_POST['sender_name'] ?? 'Admin'));
                $title = trim((string) ($_POST['title'] ?? ''));
                $body = trim((string) ($_POST['body'] ?? ''));
                $expireDays = filter_var($_POST['expire_days'] ?? 30, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
                if ($expireDays === false) $expireDays = 30;

                $reward = [
                    'xu' => max(0, (int) ($_POST['xu'] ?? 0)),
                    'luong' => max(0, (int) ($_POST['luong'] ?? 0)),
                    'luong_lock' => max(0, (int) ($_POST['luong_lock'] ?? 0)),
                    'potion_id' => (int) ($_POST['potion_id'] ?? -1),
                    'potion_qty' => max(0, (int) ($_POST['potion_qty'] ?? 0)),
                    'gem_id' => (int) ($_POST['gem_id'] ?? -1),
                    'gem_qty' => max(0, (int) ($_POST['gem_qty'] ?? 0)),
                    'gem_lock' => !empty($_POST['gem_lock']),
                    'item_id' => (int) ($_POST['item_id'] ?? -1),
                    'item_class' => (int) ($_POST['item_class'] ?? -1),
                    'item_lock' => !empty($_POST['item_lock']),
                    'item_days' => max(0, (int) ($_POST['item_days'] ?? 0)),
                    'extra_attachments' => trim((string) ($_POST['extra_attachments'] ?? '')),
                ];

                if ($scope === 'global') {
                    if (($_POST['confirm_global'] ?? '') !== '1') {
                        throw new InvalidArgumentException('Vui lòng tích xác nhận trước khi phát quà Toàn Server.');
                    }
                    $minLv = max(0, (int) ($_POST['min_level'] ?? 0));
                    $gid = kp_mailbox_admin_send_global($db, KP_MAIL_TYPE_GLOBAL, $senderName, $title, $body, $minLv, $reward, $expireDays);
                    kp_admin_log_event('mail_global_sent_' . $gid, $actor);
                    $_SESSION['kp_admin_mail_flash'] = ['actor' => $actor, 'message' => 'Đã phát quà Toàn Server #' . $gid . ' (mỗi nhân vật đủ cấp sẽ tự nhận đúng 1 lần).'];
                } else {
                    $target = trim((string) ($_POST['target_char'] ?? ''));
                    $sent = kp_mailbox_admin_send_by_name($db, (int) $mailType, $senderName, $target, $title, $body, $reward, $expireDays);
                    kp_admin_log_event('mail_char_sent_' . $sent['mail_id'], $actor);
                    $_SESSION['kp_admin_mail_flash'] = ['actor' => $actor, 'message' => 'Đã gửi thư #' . $sent['mail_id'] . ' tới nhân vật ' . $sent['char_name'] . '.'];
                }
            } elseif ($action === 'toggle_global') {
                $gid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$gid) throw new InvalidArgumentException('ID thư toàn server không hợp lệ.');
                $db->prepare('UPDATE kpah_mail_global SET active = 1 - active WHERE id = ?')->execute([$gid]);
                kp_admin_log_event('mail_global_toggle_' . $gid, $actor);
                $_SESSION['kp_admin_mail_flash'] = ['actor' => $actor, 'message' => 'Đã đổi trạng thái thư toàn server #' . $gid . '.'];
            } else {
                throw new InvalidArgumentException('Thao tác không hợp lệ.');
            }
            header('Location: /quan-tri/hom-thu', true, 303);
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $nonce = bin2hex(random_bytes(16));
            $_SESSION['kp_admin_mail_nonce'] = $nonce;
        }
    }
}

$catalog = kp_game_reward_catalog($db);
$globals = [];
$recents = [];
try {
    $globals = $db->query('SELECT * FROM kpah_mail_global ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC);
    $recents = $db->query('SELECT * FROM kpah_mail ORDER BY id DESC LIMIT 60')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($recents as &$rm) {
        $rm['attachments'] = kp_mailbox_hydrate_attachments($rm, $catalog);
    }
    unset($rm);
} catch (Throwable $e) {
    kp_log('admin mailbox load failed', $e);
    if ($error === '') {
        $error = 'Chưa tải được dữ liệu bảng Hòm thư game: ' . $e->getMessage();
    }
}

$pickerPayload = [
    'potions' => array_values($catalog['potions']),
    'gems' => array_values($catalog['gems']),
    'items' => array_values($catalog['items']),
];
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Quản trị Hòm Thư Game · KPAH</title>
<link rel="stylesheet" href="/assets/css/admin-home.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-home.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-nav.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-nav.css') ?>">
<link rel="stylesheet" href="/assets/css/site-responsive.css?v=<?= @filemtime(KP_ROOT . '/assets/css/site-responsive.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-theme.css') ?>">
<link rel="stylesheet" href="/assets/css/ui-system.css?v=<?= @filemtime(KP_ROOT . '/assets/css/ui-system.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-wheel-mail.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-wheel-mail.css') ?>">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/quan-tri"><span class="brand-icon"><img src="/assets/img/emblem.webp" width="50" height="50" alt=""></span><span><small>NGHIỆN KPAH · QUẢN TRỊ</small><strong>Hòm Thư Phát Quà</strong></span></a>
    <div class="top-actions"><span class="secure"><i></i> Đồng bộ trực tiếp Game DB</span><span class="user"><?= kp_e($admin['username']) ?></span><a class="logout" href="/quan-tri/dang-xuat">Đăng xuất ↗</a></div>
</header>
<?php kp_admin_nav('mailbox', 'admin'); ?>

<main class="awm-shell">
    <?php if ($error !== ''): ?><div class="admin-notice-alert bad" role="alert"><?= kp_e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="admin-notice-alert good" role="status"><?= kp_e($notice) ?></div><?php endif; ?>

    <div class="awm-grid-2">
        <!-- Send Form -->
        <section class="awm-card">
            <span class="eyebrow">PHÁT QUÀ TRÊN TRÌNH DUYỆT</span>
            <h2>Gửi Quà / Thư Vào Hòm Thư Game</h2>
            <form method="post" action="/quan-tri/hom-thu">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="send_mail">
                <input type="hidden" name="mail_nonce" value="<?= kp_e($nonce) ?>">

                <div class="awm-check-row">
                    <label><input type="radio" name="send_scope" value="single" checked> Gửi 1 nhân vật (online / offline)</label>
                    <label><input type="radio" name="send_scope" value="global"> Phát TOÀN SERVER (mỗi NV nhận 1 lần)</label>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label>Nhãn nguồn quà</label>
                        <select name="mail_type">
                            <option value="1">Admin</option>
                            <option value="0">Hệ thống</option>
                            <option value="4">Sự kiện</option>
                            <option value="2">Giftcode</option>
                            <option value="3">Vòng quay</option>
                            <option value="6">Đổi Point</option>
                            <option value="5">Toàn Server</option>
                        </select>
                    </div>
                    <div class="awm-field">
                        <label>Tên người gửi hiển thị</label>
                        <input type="text" name="sender_name" maxlength="50" value="Admin">
                    </div>
                </div>

                <div class="awm-field" id="awm-target-char-wrap">
                    <label>Tên nhân vật nhận (không phân biệt hoa thường, kể cả đang offline)</label>
                    <input type="text" name="target_char" maxlength="40" placeholder="Nhập tên nhân vật...">
                </div>

                <div class="awm-picker-box" id="awm-global-cond-wrap" hidden>
                    <div class="awm-field awm-field--sm">
                        <label>Cấp độ tối thiểu được nhận (Toàn Server)</label>
                        <input type="number" name="min_level" min="0" value="0">
                    </div>
                    <label class="awm-danger-confirm">
                        <input type="checkbox" name="confirm_global" value="1"> Tôi xác nhận phát thư quà này cho toàn bộ nhân vật trên Server.
                    </label>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label>Tiêu đề thư (&lt;= 60 ký tự)</label>
                        <input type="text" name="title" maxlength="60" required placeholder="VD: Quà đền bù bảo trì">
                    </div>
                    <div class="awm-field">
                        <label>Hạn nhận (ngày, 0 = vĩnh viễn)</label>
                        <input type="number" name="expire_days" min="0" value="30">
                    </div>
                </div>

                <div class="awm-field">
                    <label>Nội dung thư (&lt;= 400 ký tự)</label>
                    <textarea name="body" rows="3" maxlength="400" required placeholder="Lời nhắn gửi tới người chơi..."></textarea>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field"><label>Đính kèm Xu</label><input type="number" name="xu" min="0" value="0"></div>
                    <div class="awm-field"><label>Lượng mở</label><input type="number" name="luong" min="0" value="0"></div>
                    <div class="awm-field"><label>Lượng khóa</label><input type="number" name="luong_lock" min="0" value="0"></div>
                </div>

                <div class="awm-form-grid">
                    <div class="awm-field"><label>Potion ID (-1 = không)</label><input id="awm-pot-id" type="number" name="potion_id" value="-1"></div>
                    <div class="awm-field"><label>Số lượng Potion</label><input id="awm-pot-qty" type="number" name="potion_qty" min="0" value="0"></div>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field"><label>Ngọc ID (-1 = không)</label><input id="awm-gem-id" type="number" name="gem_id" value="-1"></div>
                    <div class="awm-field"><label>Số lượng Ngọc</label><input id="awm-gem-qty" type="number" name="gem_qty" min="0" value="0"></div>
                    <div class="awm-field"><label>&nbsp;</label><label class="awm-inline-check-pad"><input type="checkbox" name="gem_lock" value="1"> Khóa ngọc</label></div>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field"><label>Trang bị ID (-1 = không)</label><input id="awm-item-id" type="number" name="item_id" value="-1"></div>
                    <div class="awm-field"><label>Phái (-1 = theo NV)</label><input type="number" name="item_class" min="-1" max="5" value="-1"></div>
                    <div class="awm-field"><label>HSD ngày (0 = VV)</label><input type="number" name="item_days" min="0" value="0"></div>
                </div>
                <div class="awm-check-row awm-check-row--flush">
                    <label><input type="checkbox" name="item_lock" value="1"> Khóa trang bị</label>
                </div>

                <div class="awm-field">
                    <label>Đính kèm thêm nhiều món (tùy chọn: <code>P:id:sl; G:id:sl:khoa01; I:id:phai:khoa01:ngay</code>)</label>
                    <input type="text" name="extra_attachments" placeholder="VD: P:14:20; G:266:1:1; I:616:-1:1:7">
                </div>

                <button type="submit" class="awm-btn">Gửi vào Hòm thư ngay ↗</button>
            </form>
        </section>

        <!-- Right Helper: Live Catalog Search + Active Global Broadcasts -->
        <div>
            <section class="awm-card">
                <span class="eyebrow">TRA CỨU NHANH ICON &amp; ID</span>
                <h2>Bộ chọn nhanh Trang bị / Potion / Ngọc</h2>
                <p class="awm-subnote">Bấm vào món bất kỳ để tự điền ID sang biểu mẫu bên trái.</p>
                <div class="awm-form-grid">
                    <div class="awm-field">
                        <label>Nhóm danh mục</label>
                        <select id="awm-mail-kind">
                            <option value="item">Trang bị (data_item)</option>
                            <option value="potion">Vật phẩm / Potion (data_potion)</option>
                            <option value="gem">Ngọc / Nguyên liệu (GemTemplate)</option>
                        </select>
                    </div>
                    <div class="awm-field">
                        <label>Từ khóa / ID</label>
                        <input id="awm-mail-query" type="text" placeholder="Gõ tên để lọc nhanh...">
                    </div>
                </div>
                <div class="awm-picker-results awm-picker-results--tall" id="awm-mail-results"></div>
            </section>

            <section class="awm-card">
                <span class="eyebrow">QUÀ TOÀN SERVER</span>
                <h2>Đợt phát Toàn Server (kpah_mail_global)</h2>
                <?php if (!$globals): ?>
                    <p class="awm-muted">Chưa có đợt phát quà toàn server nào.</p>
                <?php else: ?>
                <div class="awm-table-wrap">
                    <table class="awm-table">
                        <thead><tr><th>ID</th><th>Tiêu đề</th><th>Lv&gt;=</th><th>Trạng thái</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($globals as $g): ?>
                            <tr>
                                <td>#<?= (int) $g['id'] ?></td>
                                <td><strong><?= kp_e((string) $g['title']) ?></strong></td>
                                <td><?= (int) $g['min_level'] ?></td>
                                <td><?= (int) $g['active'] === 1 ? '<b class="awm-state-on">Đang bật</b>' : '<span class="awm-state-off">Đã tắt</span>' ?></td>
                                <td>
                                    <form method="post" action="/quan-tri/hom-thu">
                                        <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                        <input type="hidden" name="action" value="toggle_global">
                                        <input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                                        <button type="submit" class="awm-btn awm-btn--ghost awm-btn--sm"><?= (int) $g['active'] === 1 ? 'Tắt' : 'Bật' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </div>
    </div>

    <!-- Recent Individual Mails -->
    <section class="awm-card">
        <span class="eyebrow">LỊCH SỬ HÒM THƯ</span>
        <h2>60 thư gửi gần nhất (kpah_mail)</h2>
        <?php if (!$recents): ?>
            <p class="awm-muted">Chưa có thư nào trong hệ thống.</p>
        <?php else: ?>
        <div class="awm-table-wrap">
            <table class="awm-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Nguồn</th>
                        <th>Nhân vật nhận</th>
                        <th>Tiêu đề</th>
                        <th>Quà đính kèm</th>
                        <th>Trạng thái</th>
                        <th>Thời gian</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recents as $r):
                    $hasAtt = count($r['attachments']) > 0;
                    $stTxt = $hasAtt ? ((int) $r['is_claimed'] === 1 ? '✓ Đã nhận quà' : '● Chờ nhận quà') : ((int) $r['is_read'] === 1 ? 'Đã đọc' : 'Chưa đọc');
                    $attSummary = implode(', ', array_map(static fn($a) => $a['label'], $r['attachments']));
                ?>
                    <tr>
                        <td>#<?= (int) $r['id'] ?></td>
                        <td><?= kp_e(kp_mailbox_source_label((int) $r['mail_type'])) ?></td>
                        <td><b><?= kp_e((string) $r['recipient_name']) ?></b></td>
                        <td><?= kp_e((string) $r['title']) ?></td>
                        <td><?= $attSummary !== '' ? kp_e($attSummary) : '(Thông báo)' ?></td>
                        <td><?= kp_e($stTxt) ?></td>
                        <td><?= (int) $r['created_at'] > 0 ? date('d/m/Y H:i', (int) floor(((int) $r['created_at']) / 1000)) : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>

<script id="awm-catalog-json" type="application/json"><?= json_encode($pickerPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="/assets/js/admin-reward-picker.js?v=<?= @filemtime(KP_ROOT . '/assets/js/admin-reward-picker.js') ?>" defer></script>
</body>
</html>
