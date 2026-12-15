<?php
/**
 * Player Combo Shop (/shop-combo) — View curated item/potion/gem combos with real
 * sprites and pre-added options, pay directly from account VND wallet (team_user.vnd),
 * and receive items immediately in the character's in-game Reward Mailbox (kpah_mail).
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/player_portal.php';
require_once __DIR__ . '/../includes/wallet_vnd.php';
require_once __DIR__ . '/../includes/combo_shop.php';

$user = kp_player_account();
$uid = (int) $user['id'];
$csrf = kp_csrf_token();
$db = kp_db();

$error = '';
$notice = '';
$flash = $_SESSION['kp_combo_player_flash'] ?? null;
unset($_SESSION['kp_combo_player_flash']);
if (is_array($flash) && (int) ($flash['uid'] ?? 0) === $uid) {
    $notice = (string) ($flash['message'] ?? '');
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    try {
        if (!kp_csrf_check((string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Phiên bảo mật đã hết hạn. Vui lòng tải lại trang rồi thử lại.');
        }
        if ((string) ($_POST['action'] ?? '') !== 'buy_combo') {
            throw new RuntimeException('Yêu cầu không hợp lệ.');
        }
        [$allowedUser] = kp_rate_limit('combo_shop_buy', (string) $uid, 12, 3600, true);
        [$allowedIp] = kp_rate_limit('combo_shop_buy_ip', kp_client_ip(), 30, 3600, true);
        if (!$allowedUser || !$allowedIp) {
            throw new RuntimeException('Bạn vừa thao tác quá nhiều lần. Vui lòng chờ ít phút rồi kiểm tra lịch sử.');
        }
        $packageId = filter_var($_POST['package_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $charId = filter_var($_POST['char_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $expectedPrice = filter_var($_POST['expected_price'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $orderToken = trim((string) ($_POST['order_token'] ?? ''));
        if ($packageId === false || $charId === false || $expectedPrice === false) {
            throw new RuntimeException('Vui lòng chọn đúng gói combo và nhân vật nhận quà.');
        }
        $result = kp_combo_purchase($db, $uid, (int) $packageId, (int) $charId, (int) $expectedPrice, $orderToken);
        if ($result['status'] === 'delivered') {
            $mailCount = count($result['mail_ids']);
            $msg = 'Mua thành công "' . $result['package_title'] . '" (' . number_format((int) $result['price_vnd'], 0, ',', '.') . 'đ). '
                . 'Đã gửi ' . max(1, $mailCount) . ' thư quà về Hòm thư nhân vật ' . $result['char_name']
                . ' — vào game gõ /thu hoặc mở Bản thân → Khác → Hòm thư để nhận ngay!';
            $_SESSION['kp_toast'] = ['type' => 'success', 'title' => 'Mua Combo thành công', 'message' => $msg];
        } else {
            $msg = 'Đơn Combo #' . (int) $result['order_id'] . ' đang được hệ thống kiểm tra gửi thư. Vui lòng không bấm mua lại và liên hệ quản trị nếu sau vài phút chưa thấy thư.';
            $_SESSION['kp_toast'] = ['type' => 'warning', 'title' => 'Đơn đang đối soát', 'message' => $msg];
        }
        $_SESSION['kp_combo_player_flash'] = ['uid' => $uid, 'message' => $msg];
        header('Location: /shop-combo', true, 303);
        exit;
    } catch (Throwable $e) {
        kp_log('player combo purchase failed uid=' . $uid, $e);
        $error = (!($e instanceof PDOException) && ($e instanceof InvalidArgumentException || $e instanceof RuntimeException))
            ? $e->getMessage()
            : 'Không thể hoàn tất mua combo lúc này. Vui lòng thử lại sau.';
    }
}

$balance = null;
$chars = [];
$packages = [];
$buyCounts = [];
$orders = [];
$unavailable = false;
try {
    $balance = kp_vnd_balance($uid);
    $chars = kp_mailbox_user_characters($db, $uid);
    $catalog = kp_combo_catalog($db);
    $packages = kp_combo_list_packages($db, true, $catalog);
    $buyCounts = kp_combo_user_purchase_counts($db, $uid);
    $orders = kp_combo_list_orders($db, $uid, 30);
} catch (Throwable $e) {
    kp_log('player combo shop load failed', $e);
    $unavailable = true;
    if ($error === '') {
        $error = 'Shop Combo tạm thời chưa sẵn sàng. Vui lòng quay lại sau.';
    }
}

kp_player_head('Shop Combo', 'combo-shop', $user);
?>

<section class="portal-hero portal-hero--compact cb-player-hero">
  <div class="portal-hero-copy">
    <span class="portal-kicker"><i></i> SHOP COMBO GIÁ RẺ · VÍ VNĐ</span>
    <h1>Shop <em>Combo.</em></h1>
    <p>Chọn gói vật phẩm đã gắn sẵn chỉ số, trừ trực tiếp Ví VNĐ tài khoản chính và nhận quà ngay trong <strong>Hòm thư nhân vật</strong> (không cần thoát game).</p>
    <div class="cb-hero-bar">
      <div class="cb-wallet-pill">
        <span>Số dư Ví VNĐ</span>
        <strong id="cb-player-balance" data-balance="<?= $balance === null ? -1 : (int) $balance ?>"><?= $balance === null ? '—' : (number_format((int) $balance, 0, ',', '.') . 'đ') ?></strong>
      </div>
      <a class="cb-hero-link" href="/nap-ngan-hang">Nạp VietQR ↗</a>
      <a class="cb-hero-link" href="/nap-the">Nạp thẻ ↗</a>
      <a class="cb-hero-link cb-hero-link--mail" href="/hom-thu">Mở Hòm thư ↗</a>
    </div>
  </div>
</section>

<section class="cb-guide-strip" aria-label="Hướng dẫn nhận quà combo">
  <span class="cb-guide-badge" aria-hidden="true">✉</span>
  <div>
    <strong>Giao quà trực tiếp về Hòm thư game (vĩnh viễn)</strong>
    <p>Sau khi bấm mua, hệ thống trừ đúng giá sau giảm trong Ví VNĐ và gửi toàn bộ vật phẩm + chỉ số vào Hòm thư nhân vật đã chọn. Vào game gõ <code>/thu</code> hoặc mở <b>Bản thân → Khác → Hòm thư</b> để nhận vào hành trang bất cứ lúc nào.</p>
  </div>
</section>

<?php if ($notice !== ''): ?><div class="cb-alert cb-alert--ok" role="status"><?= kp_e($notice) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="cb-alert cb-alert--err" role="alert"><?= kp_e($error) ?></div><?php endif; ?>

<?php if (!$unavailable): ?>
  <?php if (!$chars): ?>
    <div class="cb-alert cb-alert--warn" role="note">Tài khoản chưa có nhân vật hợp lệ trong game. Hãy đăng nhập vào game tạo nhân vật trước khi mua Combo.</div>
  <?php endif; ?>

  <section class="cb-shop-section" aria-label="Danh sách gói Combo đang mở bán">
    <div class="cb-shop-heading">
      <div>
        <h2>Gói Combo đang mở bán</h2>
        <p>Xem đầy đủ hình ảnh, vật phẩm và chỉ số đính kèm trước khi xác nhận mua.</p>
      </div>
      <span class="cb-count-pill"><?= count($packages) ?> gói</span>
    </div>

    <?php if (!$packages): ?>
      <div class="cb-empty-card">
        <strong>Hiện chưa có gói Combo nào đang mở bán</strong>
        <p>Quản trị viên sẽ sớm cập nhật các gói ưu đãi giá rẻ mới. Bạn có thể kiểm tra lại sau nhé.</p>
      </div>
    <?php else: ?>
      <div class="cb-shop-grid">
      <?php foreach ($packages as $pkg): ?>
        <?php
          $pkgId = (int) $pkg['id'];
          $price = (int) $pkg['price_vnd'];
          $orig = (int) $pkg['original_price_vnd'];
          $off = (int) $pkg['discount_percent'];
          $savings = (int) ($pkg['savings_vnd'] ?? max(0, $orig - $price));
          $perUser = (int) ($pkg['per_user_limit'] ?? 0);
          $bought = (int) ($buyCounts[$pkgId] ?? 0);
          $stock = $pkg['stock'];
          $soldOut = ($stock !== null && (int) $stock < 1);
          $limitReached = ($perUser > 0 && $bought >= $perUser);
          $insufficient = ($balance !== null && $balance < $price);
          $canBuy = (!$soldOut && !$limitReached && !$insufficient && !empty($chars) && $balance !== null);
          $token = bin2hex(random_bytes(16));
        ?>
        <article class="cb-card<?= $off > 0 ? ' is-sale' : '' ?><?= ($soldOut || $limitReached) ? ' is-muted' : '' ?>">
          <header class="cb-card-head">
            <div class="cb-card-badges">
              <?php if ((string) $pkg['badge_text'] !== ''): ?>
                <span class="cb-badge cb-badge--custom"><?= kp_e((string) $pkg['badge_text']) ?></span>
              <?php endif; ?>
              <?php if ($off > 0): ?>
                <span class="cb-badge cb-badge--off">-<?= $off ?>% OFF</span>
              <?php endif; ?>
              <?php if ($soldOut): ?>
                <span class="cb-badge cb-badge--sold">HẾT HÀNG</span>
              <?php elseif ($limitReached): ?>
                <span class="cb-badge cb-badge--done">ĐÃ ĐẠT GIỚI HẠN</span>
              <?php endif; ?>
            </div>
            <h3><?= kp_e((string) $pkg['title']) ?></h3>
            <?php if ((string) $pkg['description'] !== ''): ?>
              <p class="cb-card-desc"><?= kp_e((string) $pkg['description']) ?></p>
            <?php endif; ?>
          </header>

          <div class="cb-price-box">
            <div class="cb-price-main">
              <strong><?= number_format($price, 0, ',', '.') ?>đ</strong>
              <?php if ($off > 0 && $orig > $price): ?>
                <del><?= number_format($orig, 0, ',', '.') ?>đ</del>
              <?php endif; ?>
            </div>
            <?php if ($off > 0 && $savings > 0): ?>
              <span class="cb-price-save">Tiết kiệm <?= number_format($savings, 0, ',', '.') ?>đ</span>
            <?php endif; ?>
            <div class="cb-limits">
              <?php if ($perUser > 0): ?>
                <span>Giới hạn: <b><?= $bought ?>/<?= $perUser ?></b> lần</span>
              <?php else: ?>
                <span>Mua không giới hạn lượt</span>
              <?php endif; ?>
              <?php if ($stock !== null): ?>
                <span>· Còn <b><?= (int) $stock ?></b> suất</span>
              <?php endif; ?>
            </div>
          </div>

          <div class="cb-contents">
            <div class="cb-contents-title">Vật phẩm &amp; chỉ số trong gói</div>

            <?php if ((int) $pkg['xu'] > 0 || (int) $pkg['luong'] > 0 || (int) $pkg['luong_lock'] > 0): ?>
              <div class="cb-currencies">
                <?php if ((int) $pkg['xu'] > 0): ?><span class="cb-cur cb-cur--xu">+<?= number_format((int) $pkg['xu'], 0, ',', '.') ?> Xu</span><?php endif; ?>
                <?php if ((int) $pkg['luong'] > 0): ?><span class="cb-cur cb-cur--luong">+<?= number_format((int) $pkg['luong'], 0, ',', '.') ?> Lượng</span><?php endif; ?>
                <?php if ((int) $pkg['luong_lock'] > 0): ?><span class="cb-cur cb-cur--lock">+<?= number_format((int) $pkg['luong_lock'], 0, ',', '.') ?> Lượng khóa</span><?php endif; ?>
              </div>
            <?php endif; ?>

            <?php if (!empty($pkg['display_items'])): ?>
              <div class="cb-item-list">
                <?php foreach ($pkg['display_items'] as $it): ?>
                  <div class="cb-item-row">
                    <span class="cb-item-icon">
                      <?php if ($it['icon'] !== ''): ?>
                        <img src="<?= kp_e($it['icon']) ?>" width="36" height="36" alt="" loading="lazy" decoding="async">
                      <?php else: ?>
                        <span class="cb-icon-fallback" aria-hidden="true">✦</span>
                      <?php endif; ?>
                    </span>
                    <div class="cb-item-info">
                      <div class="cb-item-top">
                        <strong><?= kp_e($it['name']) ?></strong>
                        <span class="cb-item-qty">×<?= number_format((int) $it['qty'], 0, ',', '.') ?></span>
                      </div>
                      <?php if (!empty($it['tags'])): ?>
                        <div class="cb-item-meta"><?= kp_e(implode(' · ', $it['tags'])) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($it['default_options'])): ?>
                        <ul class="cb-item-opts cb-item-opts--base">
                          <?php foreach ($it['default_options'] as $optText): ?>
                            <li><?= kp_e($optText) ?></li>
                          <?php endforeach; ?>
                        </ul>
                      <?php endif; ?>
                      <?php if (!empty($it['custom_options'])): ?>
                        <ul class="cb-item-opts cb-item-opts--custom">
                          <?php foreach ($it['custom_options'] as $optText): ?>
                            <li>✦ <?= kp_e($optText) ?></li>
                          <?php endforeach; ?>
                        </ul>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <form method="post" action="/shop-combo" class="cb-buy-form"
                data-cb-buy-form="1"
                data-pkg-title="<?= kp_e((string) $pkg['title']) ?>"
                data-pkg-price="<?= $price ?>">
            <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
            <input type="hidden" name="action" value="buy_combo">
            <input type="hidden" name="package_id" value="<?= $pkgId ?>">
            <input type="hidden" name="expected_price" value="<?= $price ?>">
            <input type="hidden" name="order_token" value="<?= kp_e($token) ?>">

            <label class="cb-char-field">
              <span>Nhân vật nhận quà trong hòm thư</span>
              <select name="char_id" required <?= !$canBuy ? 'disabled' : '' ?>>
                <?php if (!$chars): ?>
                  <option value="">Chưa có nhân vật</option>
                <?php else: ?>
                  <?php foreach ($chars as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"><?= kp_e((string) $c['charname']) ?> (Lv.<?= (int) $c['lv'] ?>)</option>
                  <?php endforeach; ?>
                <?php endif; ?>
              </select>
            </label>

            <?php if ($soldOut): ?>
              <button type="button" class="cb-buy-btn" disabled>Đã hết hàng</button>
            <?php elseif ($limitReached): ?>
              <button type="button" class="cb-buy-btn" disabled>Đã mua đủ <?= $perUser ?>/<?= $perUser ?> lượt</button>
            <?php elseif (!$chars): ?>
              <button type="button" class="cb-buy-btn" disabled>Cần tạo nhân vật trong game</button>
            <?php elseif ($insufficient): ?>
              <a class="cb-buy-btn cb-buy-btn--topup" href="/nap-ngan-hang">Thiếu <?= number_format($price - (int) $balance, 0, ',', '.') ?>đ · Nạp thêm ↗</a>
            <?php else: ?>
              <button type="submit" class="cb-buy-btn">Mua ngay · <?= number_format($price, 0, ',', '.') ?>đ ↗</button>
            <?php endif; ?>
          </form>
        </article>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="cb-history-section" aria-label="Lịch sử mua Combo">
    <div class="cb-shop-heading">
      <div>
        <h2>Lịch sử mua Combo của tôi</h2>
        <p>Theo dõi đơn đã mua và trạng thái nhận quà trong hòm thư game.</p>
      </div>
      <a class="cb-hero-link cb-hero-link--mail" href="/hom-thu">Xem Hòm thư ↗</a>
    </div>
    <?php if (!$orders): ?>
      <p class="cb-empty-msg">Bạn chưa mua gói Combo nào.</p>
    <?php else: ?>
      <div class="tp-table-wrap cb-table-wrap">
        <table class="cb-player-table">
          <thead>
            <tr>
              <th>Đơn</th>
              <th>Gói Combo</th>
              <th>Nhân vật nhận</th>
              <th>VNĐ trừ</th>
              <th>Trạng thái hòm thư</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($orders as $ord): ?>
            <?php
              $st = (string) $ord['status'];
              $claim = (string) ($ord['claim_state'] ?? 'unknown');
            ?>
            <tr>
              <td><strong>#<?= (int) $ord['id'] ?></strong><div class="cb-sub"><?= kp_e((string) $ord['created_at']) ?></div></td>
              <td>
                <strong><?= kp_e((string) $ord['package_title']) ?></strong>
                <?php if ((int) $ord['discount_percent'] > 0): ?><span class="cb-off-inline">-<?= (int) $ord['discount_percent'] ?>%</span><?php endif; ?>
              </td>
              <td><?= kp_e((string) $ord['char_name']) ?></td>
              <td><strong><?= number_format((int) $ord['price_vnd'], 0, ',', '.') ?>đ</strong></td>
              <td>
                <?php if ($st === 'delivered'): ?>
                  <?php if ($claim === 'claimed'): ?>
                    <span class="cb-status cb-status--ok">✓ Đã nhận trong game</span>
                  <?php else: ?>
                    <span class="cb-status cb-status--wait">✉ Chờ nhận trong /thu (#<?= kp_e((string) $ord['mail_ids']) ?>)</span>
                  <?php endif; ?>
                <?php elseif (in_array($st, ['needs_review', 'debited'], true)): ?>
                  <span class="cb-status cb-status--warn">Đang đối soát gửi thư</span>
                <?php else: ?>
                  <span class="cb-status cb-status--muted"><?= kp_e($st) ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<dialog id="cb-confirm-dialog" class="cb-modal" aria-labelledby="cb-modal-title">
  <div class="cb-modal-card">
    <h3 id="cb-modal-title">Xác nhận mua Combo</h3>
    <p id="cb-modal-body"></p>
    <div class="cb-modal-summary">
      <div><span>Gói chọn</span><strong id="cb-m-pkg"></strong></div>
      <div><span>Nhân vật nhận thư</span><strong id="cb-m-char"></strong></div>
      <div><span>Trừ Ví VNĐ</span><strong id="cb-m-price"></strong></div>
      <div><span>Số dư sau khi mua</span><strong id="cb-m-after"></strong></div>
    </div>
    <p class="cb-modal-note">Quà sẽ được gửi ngay vào <b>Hòm thư nhân vật</b> (gõ <code>/thu</code> trong game để nhận). Giao dịch trừ VNĐ một lần duy nhất.</p>
    <div class="cb-modal-actions">
      <button type="button" class="cb-btn-ghost" id="cb-modal-cancel">Hủy</button>
      <button type="button" class="cb-buy-btn" id="cb-modal-ok">Xác nhận trừ VNĐ &amp; mua ↗</button>
    </div>
  </div>
</dialog>

<script src="/assets/js/combo-shop.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/combo-shop.js') ?>" defer></script>
<?php kp_player_foot(); ?>
