<?php
/**
 * Admin Combo Shop Manager — /quan-tri/shop-combo
 * Create/edit VND combo bundles with data_item (+ custom options 0..122), data_potion,
 * gem (GemTemplate), currencies, % OFF discounts, stock & per-user limits.
 * Delivered directly to kpah_mail without touching Java server code.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_security.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/combo_shop.php';

kp_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$admin = kp_admin_require('/quan-tri/dang-nhap', ['admin']);
$actor = (int) $admin['id'];
$csrf = kp_csrf_token();
$db = kp_db();

$notice = '';
$error = '';
$flash = $_SESSION['kp_combo_admin_flash'] ?? null;
unset($_SESSION['kp_combo_admin_flash']);
if (is_array($flash) && (int) ($flash['actor'] ?? 0) === $actor) {
    $notice = (string) ($flash['message'] ?? '');
}

$catalog = ['items' => [], 'potions' => [], 'gems' => [], 'attributes' => []];
$catalogError = '';
try {
    kp_combo_ensure_tables($db);
    kp_mailbox_ensure_tables($db);
    $catalog = kp_combo_catalog($db);
} catch (Throwable $e) {
    kp_log('combo admin bootstrap failed', $e);
    $catalogError = (!($e instanceof PDOException) && $e instanceof RuntimeException)
        ? $e->getMessage()
        : 'Không thể khởi tạo dữ liệu Shop Combo. Kiểm tra cấu hình DB và log hệ thống.';
}

$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!kp_admin_csrf_valid($_POST['csrf'] ?? '')) {
        $error = 'Phiên bảo mật CSRF không hợp lệ. Vui lòng tải lại trang.';
    } else {
        try {
            [$allowed] = kp_admin_limit('combo-shop-admin', (string) $actor, 60, 3600);
            if (!$allowed) {
                throw new RuntimeException('Thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.');
            }
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'save_package') {
                $targetEdit = filter_var($_POST['edit_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
                $savedId = kp_combo_admin_save_package($db, $_POST, $catalog, (int) $targetEdit);
                kp_admin_log_event(($targetEdit > 0 ? 'combo_pkg_update_' : 'combo_pkg_create_') . $savedId, $actor);
                $_SESSION['kp_combo_admin_flash'] = [
                    'actor' => $actor,
                    'message' => $targetEdit > 0
                        ? ('Đã cập nhật gói Combo #' . $savedId . '.')
                        : ('Đã tạo gói Combo mới #' . $savedId . '.'),
                ];
                header('Location: /quan-tri/shop-combo', true, 303);
                exit;
            } elseif ($action === 'toggle_package') {
                $pkgId = filter_var($_POST['package_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $nextState = (string) ($_POST['next_active'] ?? '') === '1' ? 1 : 0;
                if ($pkgId === false) {
                    throw new InvalidArgumentException('Mã gói combo không hợp lệ.');
                }
                kp_combo_admin_toggle_package($db, (int) $pkgId, $nextState);
                kp_admin_log_event('combo_pkg_toggle_' . $pkgId . '_' . $nextState, $actor);
                $_SESSION['kp_combo_admin_flash'] = [
                    'actor' => $actor,
                    'message' => $nextState ? ('Đã mở bán gói Combo #' . $pkgId . '.') : ('Đã tạm tắt gói Combo #' . $pkgId . '.'),
                ];
                header('Location: /quan-tri/shop-combo', true, 303);
                exit;
            } elseif ($action === 'delete_package') {
                $pkgId = filter_var($_POST['package_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($pkgId === false) {
                    throw new InvalidArgumentException('Mã gói combo không hợp lệ.');
                }
                $mode = kp_combo_admin_delete_package($db, (int) $pkgId);
                kp_admin_log_event('combo_pkg_' . $mode . '_' . $pkgId, $actor);
                $_SESSION['kp_combo_admin_flash'] = [
                    'actor' => $actor,
                    'message' => $mode === 'deleted'
                        ? ('Đã xóa gói Combo #' . $pkgId . '.')
                        : ('Gói Combo #' . $pkgId . ' đã có đơn mua nên chuyển sang trạng thái tắt để giữ lịch sử.'),
                ];
                header('Location: /quan-tri/shop-combo', true, 303);
                exit;
            } elseif ($action === 'retry_delivery') {
                $ordId = filter_var($_POST['order_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($ordId === false) {
                    throw new InvalidArgumentException('Mã đơn hàng không hợp lệ.');
                }
                if (($_POST['confirm_reconciled'] ?? '') !== '1') {
                    throw new InvalidArgumentException('Vui lòng tích xác nhận đã đối soát VNĐ trước khi gửi bù hòm thư.');
                }
                $res = kp_combo_admin_retry_delivery($db, (int) $ordId);
                kp_admin_log_event('combo_order_retry_' . $ordId, $actor);
                $_SESSION['kp_combo_admin_flash'] = [
                    'actor' => $actor,
                    'message' => 'Đã gửi bù thư #' . implode(', #', $res['mail_ids']) . ' cho đơn Combo #' . $ordId . '.',
                ];
                header('Location: /quan-tri/shop-combo', true, 303);
                exit;
            } else {
                throw new InvalidArgumentException('Hành động không hợp lệ.');
            }
        } catch (Throwable $e) {
            kp_log('combo admin action error', $e);
            $error = (!($e instanceof PDOException) && ($e instanceof InvalidArgumentException || $e instanceof RuntimeException))
                ? $e->getMessage()
                : 'Không thể lưu thay đổi lúc này. Kiểm tra log hệ thống.';
        }
    }
}

$packages = [];
$orders = [];
$editing = null;
try {
    $packages = kp_combo_list_packages($db, false, $catalog);
    $orders = kp_combo_list_orders($db, null, 60);
    if ($editId > 0) {
        foreach ($packages as $p) {
            if ((int) $p['id'] === (int) $editId) {
                $editing = $p;
                break;
            }
        }
    }
} catch (Throwable $e) {
    kp_log('combo admin load failed', $e);
    if ($error === '') {
        $error = $e->getMessage();
    }
}

$formVal = static function (string $field, $default = '') use ($editing) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST[$field])) {
        return $_POST[$field];
    }
    if (is_array($editing) && array_key_exists($field, $editing)) {
        return $editing[$field] === null ? '' : $editing[$field];
    }
    return $default;
};

$initialRewardsJson = (string) $formVal('rewards_json', '[]');
$decodedInit = json_decode($initialRewardsJson, true);
if (!is_array($decodedInit)) {
    $initialRewardsJson = '[]';
}

$clientCatalog = [
    'items' => array_values($catalog['items']),
    'potions' => array_values($catalog['potions']),
    'gems' => array_values($catalog['gems']),
    'attributes' => array_values($catalog['attributes']),
    'classes' => kp_combo_class_labels(),
];
$catalogJson = json_encode(
    $clientCatalog,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
if (!is_string($catalogJson)) {
    $catalogJson = '{"items":[],"potions":[],"gems":[],"attributes":[],"classes":{}}';
}

$needsReviewCount = 0;
foreach ($orders as $o) {
    if (in_array((string) $o['status'], ['needs_review', 'debited'], true)) {
        $needsReviewCount++;
    }
}
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Quản lý Shop Combo · NGHIỆN KPAH</title>
<link rel="stylesheet" href="/assets/css/admin.css?v=<?= (int) @filemtime(KP_ROOT . '/assets/css/admin.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-nav.css?v=<?= (int) @filemtime(KP_ROOT . '/assets/css/admin-nav.css') ?>">
<link rel="stylesheet" href="/assets/css/site-responsive.css?v=<?= (int) @filemtime(KP_ROOT . '/assets/css/site-responsive.css') ?>">
<link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?= (int) @filemtime(KP_ROOT . '/assets/css/admin-theme.css') ?>">
<link rel="stylesheet" href="/assets/css/combo-shop.css?v=<?= (int) @filemtime(KP_ROOT . '/assets/css/combo-shop.css') ?>">
</head>
<body class="cb-admin-page">
<header>
  <div class="brand">
    <div class="brand-mark"><img src="/assets/img/emblem.webp" width="50" height="50" alt=""></div>
    <div class="brand-copy"><span class="eyebrow">NGHIỆN KPAH · QUẢN TRỊ</span><h1>Shop Combo giá rẻ</h1></div>
  </div>
  <div class="head-right">
    <a class="logout" href="/shop-combo" target="_blank" rel="noopener noreferrer">Xem Shop người chơi ↗</a>
    <span><?= kp_e($admin['username']) ?></span>
    <a class="logout" href="/quan-tri/dang-xuat">Đăng xuất ↗</a>
  </div>
</header>
<?php kp_admin_nav('combo-shop', 'admin'); ?>

<main class="wrap cb-admin-wrap">
  <section class="hero cb-admin-hero">
    <div>
      <div class="eyebrow">SHOP COMBO · TRỪ VÍ VNĐ → HÒM THƯ GAME</div>
      <h2>Quản lý gói <em>Combo giá rẻ.</em></h2>
      <p>Tạo gói gồm Trang bị (<code>data_item</code> + chỉ số 0..122), Vật phẩm (<code>data_potion</code>), Ngọc (<code>G:id</code>) và Xu/Lượng. Sau khi người chơi mua, hệ thống trừ thẳng <code>team_user.vnd</code> và gửi quà vào hòm thư <code>kpah_mail</code> (vĩnh viễn, không cần sửa Java server).</p>
    </div>
    <div class="cb-admin-stats">
      <div><small>Tổng gói</small><strong><?= count($packages) ?></strong></div>
      <div><small>Đơn gần đây</small><strong><?= count($orders) ?></strong></div>
      <div class="<?= $needsReviewCount > 0 ? 'is-warn' : '' ?>"><small>Cần đối soát</small><strong><?= $needsReviewCount ?></strong></div>
    </div>
  </section>

  <?php if ($notice !== ''): ?><div class="notice" role="status"><?= kp_e($notice) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="error" role="alert"><?= kp_e($error) ?></div><?php endif; ?>
  <?php if ($catalogError !== ''): ?><div class="error" role="alert"><?= kp_e($catalogError) ?></div><?php endif; ?>

  <section class="card cb-editor-card">
    <div class="cb-section-head">
      <div>
        <span class="section-kicker"><?= $editing ? ('ĐANG SỬA GÓI #' . (int) $editing['id']) : 'TẠO COMBO MỚI' ?></span>
        <h2><?= $editing ? ('Chỉnh sửa: ' . kp_e($editing['title'])) : 'Thêm gói Combo giá rẻ' ?></h2>
      </div>
      <?php if ($editing): ?><a class="cb-btn-ghost" href="/quan-tri/shop-combo">+ Tạo gói mới</a><?php endif; ?>
    </div>

    <form id="cb-admin-form" method="post" action="/quan-tri/shop-combo" class="cb-admin-form">
      <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
      <input type="hidden" name="action" value="save_package">
      <input type="hidden" name="edit_id" value="<?= $editing ? (int) $editing['id'] : (int) $formVal('edit_id', 0) ?>">

      <div class="cb-form-grid">
        <label class="cb-field cb-span-2">
          <span>Tên gói Combo *</span>
          <input type="text" name="title" required maxlength="100" value="<?= kp_e((string) $formVal('title', '')) ?>" placeholder="VD: Combo Tân Thủ VIP Khởi Nghiệp">
        </label>
        <label class="cb-field">
          <span>Nhãn nổi bật (tùy chọn)</span>
          <input type="text" name="badge_text" maxlength="40" value="<?= kp_e((string) $formVal('badge_text', '')) ?>" placeholder="VD: Tân thủ · Hot · Siêu hời">
        </label>
        <label class="cb-field cb-span-3">
          <span>Mô tả ngắn</span>
          <input type="text" name="description" maxlength="500" value="<?= kp_e((string) $formVal('description', '')) ?>" placeholder="VD: Full set trang bị có sẵn chỉ số ngon + bình hỗ trợ cày cấp nhanh.">
        </label>

        <label class="cb-field">
          <span>Giá gốc VNĐ *</span>
          <input id="cb-orig-price" type="number" name="original_price_vnd" required min="1000" max="1000000000" step="1000" value="<?= kp_e((string) $formVal('original_price_vnd', '50000')) ?>">
        </label>
        <label class="cb-field">
          <span>Giảm giá (% OFF: 0 – 95%)</span>
          <input id="cb-discount-pct" type="number" name="discount_percent" required min="0" max="95" step="1" value="<?= kp_e((string) $formVal('discount_percent', '0')) ?>">
        </label>
        <div class="cb-price-preview" id="cb-price-preview" aria-live="polite">
          <small>Giá bán thực sau giảm</small>
          <strong id="cb-final-price-text">50.000đ</strong>
          <span id="cb-savings-text">Chưa áp dụng giảm giá</span>
        </div>

        <label class="cb-field">
          <span>Giới hạn mua / tài khoản</span>
          <input type="number" name="per_user_limit" min="0" max="10000" step="1" value="<?= kp_e((string) $formVal('per_user_limit', '1')) ?>">
          <small>Nhập <code>0</code> = không giới hạn. Nhập <code>1</code> = mỗi acc chỉ mua 1 lần.</small>
        </label>
        <label class="cb-field">
          <span>Tồn kho tổng (trống = vô hạn)</span>
          <input type="number" name="stock" min="0" max="1000000" step="1" value="<?= kp_e((string) $formVal('stock', '')) ?>" placeholder="Không giới hạn">
          <small>Mỗi lần có người mua sẽ tự trừ 1.</small>
        </label>
        <label class="cb-field">
          <span>Thứ tự hiển thị (nhỏ lên trước)</span>
          <input type="number" name="sort_order" min="-9999" max="9999" step="1" value="<?= kp_e((string) $formVal('sort_order', '0')) ?>">
        </label>

        <label class="cb-field">
          <span>Xu tặng kèm</span>
          <input type="number" name="xu" min="0" max="2000000000" step="1" value="<?= kp_e((string) $formVal('xu', '0')) ?>">
        </label>
        <label class="cb-field">
          <span>Lượng mở tặng kèm</span>
          <input type="number" name="luong" min="0" max="100000000" step="1" value="<?= kp_e((string) $formVal('luong', '0')) ?>">
        </label>
        <label class="cb-field">
          <span>Lượng khóa tặng kèm</span>
          <input type="number" name="luong_lock" min="0" max="100000000" step="1" value="<?= kp_e((string) $formVal('luong_lock', '0')) ?>">
        </label>
      </div>

      <?php
        $activeChecked = (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST')
            ? !empty($_POST['is_active'])
            : ((string) $formVal('is_active', '1') === '1');
      ?>
      <label class="cb-check-inline">
        <input type="checkbox" name="is_active" value="1" <?= $activeChecked ? 'checked' : '' ?>>
        <span><strong>Mở bán gói này ngay trên Shop Combo</strong></span>
      </label>

      <!-- Visual reward builder -->
      <div class="cb-builder" id="cb-builder">
        <div class="cb-builder-head">
          <div>
            <span class="section-kicker">VẬT PHẨM TRONG COMBO</span>
            <h3>Chọn Trang bị (data_item) · Potion (data_potion) · Ngọc (Gem)</h3>
            <p>Chỉ dùng các loại Hòm thư <code>kpah_mail</code> hỗ trợ sẵn (<code>data_shop</code> không mở để tránh lỗi phát quà). Trang bị hỗ trợ gắn tối đa 12 option chỉ số (ID 0..122).</p>
          </div>
          <div class="cb-builder-summary" id="cb-builder-summary">0 vật phẩm · 1 thư</div>
        </div>

        <div class="cb-builder-layout">
          <div class="cb-picker-pane">
            <div class="cb-tabs" role="tablist">
              <button type="button" class="cb-tab is-active" data-cb-tab="item" role="tab" aria-selected="true">Trang bị (<?= count($catalog['items']) ?>)</button>
              <button type="button" class="cb-tab" data-cb-tab="potion" role="tab" aria-selected="false">Potion (<?= count($catalog['potions']) ?>)</button>
              <button type="button" class="cb-tab" data-cb-tab="gem" role="tab" aria-selected="false">Ngọc (<?= count($catalog['gems']) ?>)</button>
            </div>
            <div class="cb-picker-search">
              <input type="search" id="cb-picker-q" placeholder="Tìm theo tên hoặc ID...">
              <span id="cb-picker-meta"></span>
            </div>
            <div class="cb-picker-grid" id="cb-picker-grid"></div>
            <div class="cb-picker-pager" id="cb-picker-pager"></div>
          </div>

          <div class="cb-selected-pane">
            <div class="cb-selected-head">
              <strong>Danh sách vật phẩm đã add vào Combo</strong>
              <button type="button" class="cb-btn-mini cb-btn-danger" id="cb-clear-all">Xóa hết</button>
            </div>
            <div class="cb-selected-list" id="cb-selected-list"></div>
          </div>
        </div>

        <textarea id="cb-rewards-json" name="rewards_json" hidden><?= kp_e($initialRewardsJson) ?></textarea>
      </div>

      <div class="cb-form-actions">
        <button type="submit" class="cb-btn-primary"><?= $editing ? 'Lưu cập nhật Combo ↗' : 'Tạo gói Combo ngay ↗' ?></button>
        <?php if ($editing): ?><a class="cb-btn-ghost" href="/quan-tri/shop-combo">Hủy chỉnh sửa</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card cb-list-card">
    <div class="cb-section-head">
      <div>
        <span class="section-kicker">DANH SÁCH GÓI COMBO</span>
        <h2>Các gói hiện có (<?= count($packages) ?>)</h2>
      </div>
    </div>
    <?php if (!$packages): ?>
      <p class="cb-empty-msg">Chưa có gói combo nào. Hãy tạo gói đầu tiên ở khung phía trên.</p>
    <?php else: ?>
      <div class="table-wrap cb-table-wrap">
        <table class="cb-table">
          <thead>
            <tr>
              <th>ID / Gói</th>
              <th>Giá bán &amp; % OFF</th>
              <th>Quà trong gói</th>
              <th>Tồn kho / Giới hạn</th>
              <th>Trạng thái</th>
              <th>Thao tác</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($packages as $pkg): ?>
            <tr>
              <td>
                <strong>#<?= (int) $pkg['id'] ?> · <?= kp_e($pkg['title']) ?></strong>
                <?php if ($pkg['badge_text'] !== ''): ?><span class="cb-tag"><?= kp_e($pkg['badge_text']) ?></span><?php endif; ?>
                <?php if ($pkg['description'] !== ''): ?><div class="cb-sub"><?= kp_e($pkg['description']) ?></div><?php endif; ?>
              </td>
              <td>
                <strong><?= number_format((int) $pkg['price_vnd'], 0, ',', '.') ?>đ</strong>
                <?php if ((int) $pkg['discount_percent'] > 0): ?>
                  <div class="cb-sub"><del><?= number_format((int) $pkg['original_price_vnd'], 0, ',', '.') ?>đ</del> <b class="cb-off-inline">-<?= (int) $pkg['discount_percent'] ?>%</b></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="cb-mini-rewards">
                  <?php if ((int) $pkg['xu'] > 0): ?><span class="cb-chip"><?= number_format((int) $pkg['xu'], 0, ',', '.') ?> Xu</span><?php endif; ?>
                  <?php if ((int) $pkg['luong'] > 0): ?><span class="cb-chip"><?= number_format((int) $pkg['luong'], 0, ',', '.') ?> Lượng</span><?php endif; ?>
                  <?php if ((int) $pkg['luong_lock'] > 0): ?><span class="cb-chip"><?= number_format((int) $pkg['luong_lock'], 0, ',', '.') ?> L.Khóa</span><?php endif; ?>
                  <?php foreach ($pkg['display_items'] as $it): ?>
                    <span class="cb-chip cb-chip-item">
                      <?php if ($it['icon'] !== ''): ?><img src="<?= kp_e($it['icon']) ?>" width="18" height="18" alt=""><?php endif; ?>
                      <?= (int) $it['qty'] ?>× <?= kp_e($it['name']) ?>
                      <?php if (!empty($it['custom_options'])): ?><b>(+<?= count($it['custom_options']) ?> opt)</b><?php endif; ?>
                    </span>
                  <?php endforeach; ?>
                </div>
              </td>
              <td>
                <div>Đã bán: <strong><?= (int) $pkg['sold_count'] ?></strong></div>
                <div class="cb-sub">Kho: <?= $pkg['stock'] === null ? 'Vô hạn' : (int) $pkg['stock'] ?></div>
                <div class="cb-sub">Acc: <?= (int) $pkg['per_user_limit'] > 0 ? ('Tối đa ' . (int) $pkg['per_user_limit'] . ' lần') : 'Không giới hạn' ?></div>
              </td>
              <td>
                <span class="pill<?= (int) $pkg['is_active'] === 1 ? '' : ' off' ?>"><?= (int) $pkg['is_active'] === 1 ? 'Đang bán' : 'Đang tắt' ?></span>
              </td>
              <td>
                <div class="cb-row-actions">
                  <a class="cb-btn-mini" href="/quan-tri/shop-combo?edit=<?= (int) $pkg['id'] ?>">Sửa</a>
                  <form method="post" action="/quan-tri/shop-combo">
                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                    <input type="hidden" name="action" value="toggle_package">
                    <input type="hidden" name="package_id" value="<?= (int) $pkg['id'] ?>">
                    <input type="hidden" name="next_active" value="<?= (int) $pkg['is_active'] === 1 ? '0' : '1' ?>">
                    <button type="submit" class="cb-btn-mini"><?= (int) $pkg['is_active'] === 1 ? 'Tắt' : 'Mở' ?></button>
                  </form>
                  <form method="post" action="/quan-tri/shop-combo" data-cb-confirm="Xóa hoặc ẩn gói Combo #<?= (int) $pkg['id'] ?>?">
                    <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                    <input type="hidden" name="action" value="delete_package">
                    <input type="hidden" name="package_id" value="<?= (int) $pkg['id'] ?>">
                    <button type="submit" class="cb-btn-mini cb-btn-danger">Xóa</button>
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

  <section class="card cb-orders-card">
    <div class="cb-section-head">
      <div>
        <span class="section-kicker">LỊCH SỬ GIAO DỊCH &amp; ĐỐI SOÁT</span>
        <h2>Đơn mua Combo gần đây (<?= count($orders) ?>)</h2>
      </div>
    </div>
    <?php if (!$orders): ?>
      <p class="cb-empty-msg">Chưa có đơn mua combo nào.</p>
    <?php else: ?>
      <div class="table-wrap cb-table-wrap">
        <table class="cb-table">
          <thead>
            <tr>
              <th>Đơn / Thời gian</th>
              <th>Tài khoản / Nhân vật</th>
              <th>Gói Combo</th>
              <th>VNĐ trừ</th>
              <th>Hòm thư &amp; Trạng thái</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($orders as $ord): ?>
            <?php
              $st = (string) $ord['status'];
              $claimState = (string) ($ord['claim_state'] ?? 'unknown');
            ?>
            <tr>
              <td>
                <strong>#<?= (int) $ord['id'] ?></strong>
                <div class="cb-sub"><?= kp_e((string) $ord['created_at']) ?></div>
              </td>
              <td>
                <strong><?= kp_e((string) $ord['username']) ?></strong>
                <div class="cb-sub">NV: <?= kp_e((string) $ord['char_name']) ?> (#<?= (int) $ord['char_id'] ?>)</div>
              </td>
              <td>
                <strong><?= kp_e((string) $ord['package_title']) ?></strong>
                <?php if ((int) $ord['discount_percent'] > 0): ?><div class="cb-sub">Off <?= (int) $ord['discount_percent'] ?>%</div><?php endif; ?>
              </td>
              <td>
                <strong><?= number_format((int) $ord['price_vnd'], 0, ',', '.') ?>đ</strong>
                <div class="cb-sub"><?= number_format((int) $ord['balance_before'], 0, ',', '.') ?> → <?= number_format((int) $ord['balance_after'], 0, ',', '.') ?></div>
              </td>
              <td>
                <?php if ($st === 'delivered'): ?>
                  <span class="pill">Đã gửi thư #<?= kp_e((string) $ord['mail_ids']) ?></span>
                  <div class="cb-sub">
                    <?= $claimState === 'claimed' ? '✓ Đã nhận trong game' : ($claimState === 'partial' ? 'Đang nhận dở trong game' : 'Chờ nhận trong /thu') ?>
                  </div>
                <?php elseif (in_array($st, ['debited', 'needs_review'], true)): ?>
                  <span class="pill off">Cần đối soát (<?= kp_e($st) ?>)</span>
                  <?php if ((string) $ord['error_note'] !== ''): ?><div class="cb-sub"><?= kp_e((string) $ord['error_note']) ?></div><?php endif; ?>
                  <?php if (trim((string) $ord['mail_ids']) === ''): ?>
                    <form method="post" action="/quan-tri/shop-combo" class="cb-retry-form">
                      <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
                      <input type="hidden" name="action" value="retry_delivery">
                      <input type="hidden" name="order_id" value="<?= (int) $ord['id'] ?>">
                      <label><input type="checkbox" name="confirm_reconciled" value="1" required> Đã xác nhận đã trừ VNĐ</label>
                      <button type="submit" class="cb-btn-mini">Gửi bù thư ↗</button>
                    </form>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="pill off"><?= kp_e($st) ?></span>
                  <?php if ((string) $ord['error_note'] !== ''): ?><div class="cb-sub"><?= kp_e((string) $ord['error_note']) ?></div><?php endif; ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>

<script id="cb-catalog-data" type="application/json"><?= $catalogJson ?></script>
<script src="/assets/js/admin-combo-builder.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/admin-combo-builder.js') ?>" defer></script>
</body>
</html>
