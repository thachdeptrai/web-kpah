<?php
/**
 * Admin Lucky Wheel Manager — /quan-tri/vong-quay
 * Configure spin Point costs, 6 tier probability pools (Miss 80% + Gray/Green/Purple/Gold/Red = 20%),
 * and add/edit custom prizes with real KPAH pixel icons and optional stock caps.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/lucky_wheel.php';

kp_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$admin = kp_admin_require('/quan-tri/dang-nhap', ['admin']);
$actor = (int) $admin['id'];
$csrf = kp_csrf_token();
$db = kp_db();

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
            [$allowed] = kp_admin_limit('wheel-admin-write', (string) $actor, 60, 3600);
            if (!$allowed) throw new RuntimeException('Thao tác quá nhanh. Vui lòng chờ ít phút.');

            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'save_config') {
                kp_wheel_admin_save_config($db, $_POST);
                kp_admin_log_event('wheel_config_updated', $actor);
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => 'Đã cập nhật cấu hình Vòng quay & tỉ lệ bậc màu.'];
            } elseif ($action === 'save_prize') {
                $editId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
                $savedId = kp_wheel_admin_save_prize($db, $_POST, $editId);
                kp_admin_log_event(($editId ? 'wheel_prize_edit_' : 'wheel_prize_add_') . $savedId, $actor);
                $_SESSION['kp_admin_wheel_flash'] = ['actor' => $actor, 'message' => $editId ? ('Đã cập nhật ô thưởng #' . $savedId . '.') : ('Đã thêm ô thưởng mới #' . $savedId . ' vào Vòng quay.')];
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
            } else {
                throw new InvalidArgumentException('Thao tác không hợp lệ.');
            }
            header('Location: /quan-tri/vong-quay', true, 303);
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$rarities = kp_wheel_rarities();
$config = [
    'id' => 1, 'is_active' => 0, 'cost_x1' => 10, 'cost_x10' => 90,
    'miss_bp' => 8000, 'gray_bp' => 1000, 'green_bp' => 500,
    'purple_bp' => 300, 'gold_bp' => 150, 'red_bp' => 50, 'mail_expire_days' => 30,
];
$allPrizes = [];
$odds = kp_wheel_compute_odds($config, []);
$catalog = ['potions' => [], 'gems' => [], 'items' => []];
try {
    $config = kp_wheel_get_config($db);
    $allPrizes = kp_wheel_list_prizes($db, false);
    $odds = kp_wheel_compute_odds($config, $allPrizes);
    $catalog = kp_game_reward_catalog($db);
} catch (Throwable $e) {
    kp_log('wheel admin load failed', $e);
    if ($error === '') {
        $error = 'Chưa tải được dữ liệu bảng Vòng quay: ' . $e->getMessage();
    }
}

$editPrize = null;
$editIdReq = filter_var($_GET['sua'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($editIdReq) {
    foreach ($odds['prizes'] as $p) {
        if ((int) $p['id'] === (int) $editIdReq) { $editPrize = $p; break; }
    }
}

$stats = ['spins' => 0, 'wins' => 0, 'points' => 0];
$recentSpins = [];
try {
    kp_wheel_prune_legacy_logs_once($db);
    $stS = $db->query(kp_wheel_sql('SELECT COUNT(*) AS spins, COALESCE(SUM(is_win),0) AS wins, COALESCE(SUM(points_spent),0) AS points FROM kp_lucky_wheel_spins'))->fetch(PDO::FETCH_ASSOC);
    if ($stS) $stats = ['spins' => (int) $stS['spins'], 'wins' => (int) $stS['wins'], 'points' => (int) $stS['points']];
    $recentSpins = $db->query(kp_wheel_sql('SELECT s.*, u.username FROM kp_lucky_wheel_spins s LEFT JOIN team_user u ON u.id = s.user_id ORDER BY s.id DESC LIMIT 35'))->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    kp_log('wheel admin stats error', $e);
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
<title>Quản trị Vòng Quay May Mắn · KPAH</title>
<link rel="stylesheet" href="/assets/css/admin-home.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-home.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-nav.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-nav.css') ?>">
<link rel="stylesheet" href="/assets/css/site-responsive.css?v=<?= @filemtime(KP_ROOT . '/assets/css/site-responsive.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-theme.css') ?>">
<link rel="stylesheet" href="/assets/css/ui-system.css?v=<?= @filemtime(KP_ROOT . '/assets/css/ui-system.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-wheel-mail.css?v=<?= @filemtime(KP_ROOT . '/assets/css/admin-wheel-mail.css') ?>">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/quan-tri"><span class="brand-icon"><img src="/assets/img/emblem.webp" width="50" height="50" alt=""></span><span><small>NGHIỆN KPAH · QUẢN TRỊ</small><strong>Vòng Quay May Mắn</strong></span></a>
    <div class="top-actions"><a class="logout" href="/vong-quay" target="_blank" rel="noopener">Xem trang Vòng quay ↗</a><span class="user"><?= kp_e($admin['username']) ?></span><a class="logout" href="/quan-tri/dang-xuat">Đăng xuất ↗</a></div>
</header>
<?php kp_admin_nav('lucky-wheel', 'admin'); ?>

<main class="awm-shell">
    <?php if ($error !== ''): ?><div class="admin-notice-alert bad" role="alert"><?= kp_e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="admin-notice-alert good" role="status"><?= kp_e($notice) ?></div><?php endif; ?>

    <section class="awm-metrics" aria-label="Thống kê vòng quay">
        <div class="awm-metric"><span>Trạng thái</span><strong><?= (int) $config['is_active'] === 1 ? 'Đang mở' : 'Đang tạm đóng' ?></strong></div>
        <div class="awm-metric"><span>Giá quay x1 / x10</span><strong><?= number_format((int) $config['cost_x1']) ?> / <?= number_format((int) $config['cost_x10']) ?> Pt</strong></div>
        <div class="awm-metric"><span>Tổng lượt đã quay</span><strong><?= number_format($stats['spins'], 0, ',', '.') ?></strong></div>
        <div class="awm-metric"><span>Tổng lượt trúng quà</span><strong><?= number_format($stats['wins'], 0, ',', '.') ?></strong></div>
        <div class="awm-metric"><span>Tổng Point đã tiêu</span><strong><?= number_format($stats['points'], 0, ',', '.') ?></strong></div>
    </section>

    <div class="awm-grid-2">
        <!-- Panel 1: Config & Rarity Bucket Odds -->
        <section class="awm-card">
            <span class="eyebrow">CẤU HÌNH GIÁ &amp; XÁC SUẤT</span>
            <h2>Tỉ lệ theo 5 Bậc Màu &amp; Giá Point</h2>
            <form method="post" action="/quan-tri/vong-quay">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="save_config">

                <div class="awm-check-row">
                    <label><input type="checkbox" name="is_active" value="1"<?= (int) $config['is_active'] === 1 ? ' checked' : '' ?>> Mở Vòng quay cho người chơi</label>
                </div>

                <div class="awm-form-grid-3">
                    <div class="awm-field">
                        <label for="cfg-x1">Giá Point Quay ×1</label>
                        <input id="cfg-x1" type="number" name="cost_x1" min="1" required value="<?= (int) $config['cost_x1'] ?>">
                    </div>
                    <div class="awm-field">
                        <label for="cfg-x10">Giá Point Quay ×10</label>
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
                        <input type="text" name="gold_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['gold_bp'] / 100)) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Bậc Đỏ — Thần thoại (%)</label>
                        <input type="text" name="red_pct" data-wheel-pct required value="<?= kp_e((string) ((int) $config['red_bp'] / 100)) ?>">
                    </div>
                </div>

                <p class="awm-hint-sum">
                    Tổng tỉ lệ 6 nhóm: <span id="awm-pct-sum" class="awm-sum-ok">100.00%</span> (bắt buộc bằng 100%). Các món cùng màu sẽ tự chia đều quỹ % của màu đó.
                </p>
                <button type="submit" class="awm-btn">Lưu cấu hình &amp; tỉ lệ</button>
            </form>
        </section>

        <!-- Panel 2: Add / Edit Prize with Visual Catalog Search -->
        <section class="awm-card">
            <span class="eyebrow"><?= $editPrize ? ('CHỈNH SỬA Ô #' . (int) $editPrize['id']) : 'THÊM ĐỒ TÙY CHỈNH' ?></span>
            <h2><?= $editPrize ? 'Cập nhật ô phần thưởng' : 'Thêm phần thưởng mới vào Vòng quay' ?></h2>

            <div class="awm-preview-wrap">
                <div class="awm-preview-tile" id="awm-preview-tile" data-rarity="<?= kp_e($editPrize['rarity'] ?? 'gray') ?>" data-icon="<?= kp_e($editPrize['icon_url'] ?? '') ?>"></div>
                <div>
                    <small class="awm-preview-caption">Xem trước khung viền độ hiếm:</small>
                    <strong id="awm-preview-name"><?= kp_e($editPrize['title'] ?? 'Tên hiển thị tự động theo vật phẩm') ?></strong>
                </div>
            </div>

            <form method="post" action="/quan-tri/vong-quay">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="save_prize">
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
                        <input type="number" name="item_class" min="-1" max="5" value="<?= (int) ($editPrize['item_class'] ?? -1) ?>">
                    </div>
                    <div class="awm-field">
                        <label>Hạn sử dụng Trang bị (ngày, 0 = Vĩnh viễn)</label>
                        <input type="number" name="expire_days" min="0" value="<?= (int) ($editPrize['expire_days'] ?? 0) ?>">
                    </div>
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
                    <button type="submit" class="awm-btn"><?= $editPrize ? 'Lưu cập nhật ô thưởng' : '+ Thêm vào Vòng quay' ?></button>
                    <?php if ($editPrize): ?><a href="/quan-tri/vong-quay" class="awm-btn awm-btn--ghost">Hủy sửa</a><?php endif; ?>
                </div>
            </form>
        </section>
    </div>

    <!-- Panel 3: Current Prizes Table -->
    <section class="awm-card">
        <span class="eyebrow">DANH SÁCH HIỆN TẠI (<?= count($odds['prizes']) ?> Ô)</span>
        <h2>Các ô phần thưởng &amp; Tỉ lệ thực tế</h2>
        <p class="awm-subnote">Tỉ lệ ô "Chúc bạn may mắn lần sau" thực tế hiện tại: <b><?= number_format((float) $odds['miss_percent'], 2, ',', '.') ?>%</b></p>

        <?php if (!$odds['prizes']): ?>
            <p class="awm-muted">Chưa có ô phần thưởng nào. Hãy thêm vật phẩm ở khung phía trên.</p>
        <?php else: ?>
        <div class="awm-table-wrap">
            <table class="awm-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Icon</th>
                        <th>Tên phần thưởng</th>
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
                        <td><strong><?= kp_e((string) $p['title']) ?></strong><?= !empty($p['is_locked']) ? ' <small>(Khóa)</small>' : '' ?></td>
                        <td><span class="awm-rarity-pill awm-rarity-pill--<?= kp_e($rk) ?>"><?= kp_e($rm['short']) ?></span></td>
                        <td><?= kp_e((string) $p['reward_kind']) ?><?= (int) $p['ref_id'] >= 0 ? (' #' . (int) $p['ref_id']) : '' ?> × <?= number_format((int) $p['amount']) ?></td>
                        <td class="awm-num"><b><?= number_format((float) $p['percent'], 3, ',', '.') ?>%</b></td>
                        <td class="awm-num"><?= $p['stock'] === null ? '∞' : (int) $p['stock'] ?> / <?= (int) $p['won_count'] ?></td>
                        <td><?= (int) $p['is_active'] === 1 ? '<b class="awm-state-on">Đang mở</b>' : '<span class="awm-state-off">Đã ẩn</span>' ?></td>
                        <td>
                            <div class="awm-row-actions">
                                <a class="awm-btn awm-btn--ghost awm-btn--sm" href="/quan-tri/vong-quay?sua=<?= (int) $p['id'] ?>">Sửa</a>
                                <form method="post" action="/quan-tri/vong-quay" class="awm-inline-form">
                                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_prize">
                                    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                                    <button type="submit" class="awm-btn awm-btn--ghost awm-btn--sm"><?= (int) $p['is_active'] === 1 ? 'Ẩn' : 'Mở' ?></button>
                                </form>
                                <form method="post" action="/quan-tri/vong-quay" class="awm-inline-form" data-confirm="Xóa ô phần thưởng này?">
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
                <span class="eyebrow">NHẬT KÝ QUAY THƯỞNG</span>
                <h2>35 lượt quay gần nhất</h2>
            </div>
            <form method="post" action="/quan-tri/vong-quay" class="awm-inline-form" data-confirm="Xóa hết toàn bộ log quay dưới bậc Vàng (chỉ giữ lại vật phẩm Vàng & Đỏ)?">
                <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                <input type="hidden" name="action" value="prune_logs">
                <button type="submit" class="awm-btn awm-btn--danger">Xóa log cũ (chỉ giữ Vàng &amp; Đỏ)</button>
            </form>
        </div>
        <?php if (!$recentSpins): ?>
            <p class="awm-muted">Chưa có dữ liệu người chơi quay thưởng.</p>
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
                        <th class="awm-num">Point</th>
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
</main>

<script id="awm-catalog-json" type="application/json"><?= json_encode($pickerPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="/assets/js/admin-reward-picker.js?v=<?= @filemtime(KP_ROOT . '/assets/js/admin-reward-picker.js') ?>" defer></script>
</body>
</html>
