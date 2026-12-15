<?php
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/topup_core.php';
require_once __DIR__ . '/../includes/wallet_vnd.php';
require_once __DIR__ . '/_layout.php';

$user = kp_topup_user();
$uid = (int) $user['id'];
$csrf = kp_csrf_token();
$error = '';
$notice = '';
$noticeType = 'good';
$balance = null;
$chars = [];
$history = [];

$flash = $_SESSION['kp_vnd_exchange_flash'] ?? null;
unset($_SESSION['kp_vnd_exchange_flash']);
if (is_array($flash) && (int) ($flash['uid'] ?? 0) === $uid) {
    $notice = (string) ($flash['message'] ?? '');
    $noticeType = ($flash['type'] ?? 'good') === 'warning' ? 'warning' : 'good';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!kp_csrf_check((string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Phiên xác nhận đã hết hạn. Vui lòng tải lại trang rồi thử lại.');
        }
        if (($_POST['action'] ?? '') !== 'exchange') {
            throw new RuntimeException('Yêu cầu đổi mốc không hợp lệ.');
        }
        list($ok) = kp_rate_limit('vnd_exchange', (string) $uid, 6, 3600, true);
        list($okIp) = kp_rate_limit('vnd_exchange_ip', kp_client_ip(), 24, 3600, true);
        if (!$ok || !$okIp) {
            throw new RuntimeException('Bạn đã đổi quá nhiều lần, vui lòng kiểm tra lịch sử.');
        }
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT);
        $char = filter_var($_POST['char_id'] ?? null, FILTER_VALIDATE_INT);
        $currency = (string) ($_POST['currency'] ?? '');
        if ($amount === false || $char === false) {
            throw new RuntimeException('Mốc đổi hoặc nhân vật không hợp lệ.');
        }
        $result = kp_vnd_exchange($uid, (int) $char, $currency, (int) $amount, (string) ($_POST['token'] ?? ''));
        $shortCode = strtoupper(substr((string) ($result['id'] ?? ''), 0, 10));
        if (($result['status'] ?? '') === 'completed') {
            $label = ($result['currency'] ?? $currency) === 'luong' ? 'Lượng mở' : 'Lượng khóa';
            $unitsTxt = number_format((int) ($result['units'] ?? 0), 0, ',', '.');
            $charTxt = (string) ($result['char_name'] ?? '');
            $mailPart = !empty($result['mail_id']) ? (' · Thư #' . (int) $result['mail_id']) : '';
            $msg = 'Đổi mốc thành công! Đã gửi ' . $unitsTxt . ' ' . $label
                . ($charTxt !== '' ? (' vào Hòm thư nhân vật ' . $charTxt) : ' vào Hòm thư nhân vật')
                . ' (Mã #' . $shortCode . $mailPart . '). Vào game gõ /thu để nhận ngay!';
            $_SESSION['kp_vnd_exchange_flash'] = ['uid' => $uid, 'type' => 'good', 'message' => $msg];
        } else {
            $msg = 'Yêu cầu đổi #' . $shortCode . ' đang được hệ thống kiểm tra gửi thư. Bạn đừng gửi lại để tránh trùng nhé.';
            $_SESSION['kp_vnd_exchange_flash'] = ['uid' => $uid, 'type' => 'warning', 'message' => $msg];
        }
        header('Location: /vi-vnd', true, 303);
        exit;
    } catch (Throwable $e) {
        kp_log('vnd exchange request failed', $e);
        $error = (!($e instanceof PDOException) && ($e instanceof RuntimeException || $e instanceof InvalidArgumentException))
            ? $e->getMessage()
            : 'Không đổi được lúc này. Vui lòng thử lại sau.';
    }
}

try {
    $balance = kp_vnd_balance($uid);
    $st = kp_db()->prepare('SELECT id,charname FROM tob_char WHERE userId=? AND del=1 AND ban=0 ORDER BY id DESC LIMIT 40');
    $st->execute([$uid]);
    $chars = $st->fetchAll(PDO::FETCH_ASSOC);
    $history = kp_vnd_recent_exchanges($uid, 30);
} catch (Throwable $e) {
    kp_log('vnd exchange page wallet failed', $e);
    $error = $error ?: 'Chưa xem được ví VNĐ lúc này. Bạn thử lại sau nhé.';
}

$exchangeStatusLabels = [
    'completed' => ['label' => 'Đã gửi Hòm thư', 'class' => 'applied'],
    'needs_review' => ['label' => 'Đang đối soát', 'class' => 'needs_review'],
    'granting' => ['label' => 'Đang gửi thư', 'class' => 'crediting'],
    'prepared' => ['label' => 'Đang xử lý', 'class' => 'queued'],
    'failed' => ['label' => 'Đã hủy', 'class' => 'failed'],
];

kp_topup_page_start('Ví VNĐ & đổi mốc', 'wallet', (string) $user['username']);
?>
<section class="tp-hero">
  <span class="tp-kicker"><i></i> VÍ TÀI KHOẢN</span>
  <h1>Số dư <em>VNĐ.</em></h1>
  <p class="tp-lead">Dùng VNĐ trong ví để đổi Lượng mở hoặc Lượng khóa. Lượng sau khi đổi sẽ gửi trực tiếp vào <strong>Hòm thư nhân vật</strong> (gõ <code>/thu</code> trong game để nhận, không cần thoát game).</p>
</section>

<?php if ($error): ?>
  <div class="tp-alert bad" role="alert"><?= kp_e($error) ?></div>
<?php endif; ?>
<?php if ($notice): ?>
  <div class="tp-alert <?= $noticeType === 'warning' ? 'warning' : 'good' ?>" role="status">
    <?= kp_e($notice) ?>
    <?php if ($noticeType === 'good'): ?> <a href="/hom-thu">Mở Hòm thư web ↗</a><?php endif; ?>
  </div>
<?php endif; ?>

<section class="tp-section">
  <div class="tp-summary">
    <div>
      <small>VNĐ hiện có</small>
      <strong><?= $balance === null ? '—' : (number_format($balance, 0, ',', '.') . 'đ') ?></strong>
    </div>
    <div>
      <small>Thao tác nhanh</small>
      <a class="tp-button-secondary" href="/hom-thu">Hòm thư ↗</a>
      <a class="tp-button-secondary" href="/shop-combo">Shop Combo ↗</a>
      <a class="tp-button-secondary" href="/nap-ngan-hang">Nạp VietQR ↗</a>
    </div>
  </div>
</section>

<section class="tp-section">
  <div class="tp-grid two">
    <div class="tp-panel">
      <h2>Đổi VNĐ lấy Lượng</h2>
      <p class="tp-muted">Chọn mệnh giá, loại Lượng và nhân vật nhận. Thư gửi Lượng không hết hạn và có thể nhận ngay trong game bằng lệnh <code>/thu</code>.</p>
      <?php if (!$chars): ?>
        <p class="tp-muted">Không có nhân vật hợp lệ trong tài khoản để nhận Lượng. Hãy tạo nhân vật trong game trước khi đổi.</p>
      <?php endif; ?>
      <form id="vnd-exchange-form" method="post" class="tp-form">
        <input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
        <input type="hidden" name="action" value="exchange">
        <input type="hidden" name="token" value="<?= bin2hex(random_bytes(16)) ?>">
        <label class="tp-field">
          <span>Mệnh giá đổi</span>
          <select class="tp-select" name="amount" required>
            <?php foreach (kp_card_packages() as $vnd => $pkg): ?>
              <option value="<?= (int) $vnd ?>"><?= number_format($vnd, 0, ',', '.') ?>đ</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="tp-field">
          <span>Loại Lượng nhận</span>
          <select class="tp-select" name="currency" required>
            <option value="luong">Lượng mở</option>
            <option value="luonglock">Lượng khóa</option>
          </select>
        </label>
        <label class="tp-field">
          <span>Nhân vật nhận (Hòm thư)</span>
          <select class="tp-select" name="char_id" required>
            <option value="">Chọn nhân vật</option>
            <?php foreach ($chars as $c): ?>
              <option value="<?= (int) $c['id'] ?>"><?= kp_e($c['charname']) ?> (#<?= (int) $c['id'] ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <button id="vnd-exchange-button" type="submit" class="tp-button" <?= $balance === null || !$chars ? 'disabled' : '' ?>>Đổi và gửi vào Hòm thư ↗</button>
      </form>
    </div>

    <div class="tp-panel">
      <h2>Các mốc quy đổi</h2>
      <div class="tp-table-wrap">
        <table class="tp-table">
          <thead>
            <tr><th>VNĐ</th><th>Lượng mở</th><th>Lượng khóa</th></tr>
          </thead>
          <tbody>
            <?php foreach (kp_card_packages() as $vnd => $pkg): ?>
              <tr>
                <td><?= number_format($vnd, 0, ',', '.') ?>đ</td>
                <td><?= number_format($pkg['luong'], 0, ',', '.') ?></td>
                <td><?= number_format($pkg['luonglock'], 0, ',', '.') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<section class="tp-section">
  <div class="tp-panel">
    <h2>Lịch sử đổi mốc</h2>
    <?php if (!$history): ?>
      <p class="tp-muted">Chưa có giao dịch đổi mốc.</p>
    <?php else: ?>
      <div class="tp-table-wrap">
        <table class="tp-table">
          <thead>
            <tr><th>Mã</th><th>Thời gian</th><th>Nhân vật</th><th>VNĐ trừ</th><th>Lượng nhận</th><th>Trạng thái</th></tr>
          </thead>
          <tbody>
            <?php foreach ($history as $x): ?>
              <?php
                $rawTime = $x['created_at'] ?? '';
                $timeStr = is_numeric($rawTime) ? date('d/m/Y H:i', (int) $rawTime) : (string) $rawTime;
                $stKey = (string) ($x['status'] ?? '');
                $stMeta = $exchangeStatusLabels[$stKey] ?? ['label' => $stKey, 'class' => ''];
                $isMailbox = (($x['delivery_mode'] ?? '') === 'mailbox') || !empty($x['mail_id']);
                $stLabel = ($stKey === 'completed' && !$isMailbox) ? 'Hoàn tất' : $stMeta['label'];
                if (!empty($x['mail_id'])) {
                    $stLabel .= ' (#' . (int) $x['mail_id'] . ')';
                }
                $charLabel = trim((string) ($x['char_name'] ?? '')) !== ''
                    ? (string) $x['char_name']
                    : ('#' . (int) ($x['char_id'] ?? 0));
              ?>
              <tr>
                <td>#<?= kp_e(strtoupper(substr((string) $x['id'], 0, 10))) ?></td>
                <td><?= kp_e($timeStr) ?></td>
                <td><?= kp_e($charLabel) ?></td>
                <td><?= number_format((int) $x['amount_vnd'], 0, ',', '.') ?>đ</td>
                <td><?= number_format((int) $x['units'], 0, ',', '.') ?> <?= ($x['currency'] ?? '') === 'luong' ? 'Lượng mở' : 'Lượng khóa' ?></td>
                <td><span class="tp-pill <?= kp_e($stMeta['class']) ?>"><?= kp_e($stLabel) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>
<script src="/assets/js/vnd-exchange-guard.js" defer></script>
<?php kp_topup_page_end(); ?>
