<?php
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/player_portal.php';
require_once __DIR__ . '/../includes/user_center.php';

$user = kp_player_account();
$rows = [];
$unavailable = false;
$result = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!kp_csrf_check($_POST['csrf'] ?? '')) {
        $result = 'error';
    } else {
        try {
            if (($_POST['action'] ?? '') !== 'read_all') {
                throw new RuntimeException('invalid action');
            }
            $through = filter_var($_POST['through_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($through === false) {
                throw new RuntimeException('invalid snapshot');
            }
            kp_center_mark_read_through(kp_db(), (int) $user['id'], $through);
            if (($_POST['auto_read'] ?? '') === '1') {
                http_response_code(204);
                exit;
            }
            $_SESSION['kp_toast'] = [
                'type' => 'success',
                'title' => 'Đã đọc thông báo',
                'message' => 'Đã đánh dấu các thông báo của bạn là đã đọc.',
            ];
            header('Location: /thong-bao', true, 303);
            exit;
        } catch (Throwable $e) {
            kp_log('notification mark read failed', $e);
            $result = 'error';
        }
    }
    if (($_POST['auto_read'] ?? '') === '1') {
        http_response_code(403);
        exit;
    }
}

$unreadCount = 0;
$throughId = 0;
try {
    $db = kp_db();
    $rows = kp_center_notifications($db, $user['id']);
    $throughId = (int) ($rows[0]['id'] ?? 0);
    $unreadCount = kp_center_unread_count($db, (int) $user['id']);
} catch (Throwable $e) {
    kp_log('notification center unavailable', $e);
    $unavailable = true;
}

$categoryLabels = [
    'system' => 'Hệ thống',
    'gift' => 'Quà tặng',
    'payment' => 'Thanh toán',
    'security' => 'Bảo mật',
];
$categoryIcons = [
    'system' => 'bell',
    'gift' => 'gift',
    'payment' => 'wallet',
    'security' => 'shield',
];

$catCounts = ['system' => 0, 'gift' => 0, 'payment' => 0, 'security' => 0];
$visibleUnread = 0;
$groupedRows = [];
$todayKey = date('Y-m-d');
$yesterdayKey = date('Y-m-d', strtotime('-1 day'));
$weekAgoTs = strtotime('-7 days');

foreach ($rows as $r) {
    $cat = (string) ($r['category'] ?? 'system');
    if (!isset($categoryLabels[$cat])) {
        $cat = 'system';
    }
    $catCounts[$cat]++;
    if ((int) ($r['is_read'] ?? 0) === 0) {
        $visibleUnread++;
    }
    $ts = strtotime((string) ($r['created_at'] ?? ''));
    if ($ts === false) {
        $groupKey = 'Gần đây';
        $displayTime = (string) ($r['created_at'] ?? '');
    } else {
        $d = date('Y-m-d', $ts);
        if ($d === $todayKey) {
            $groupKey = 'Hôm nay';
        } elseif ($d === $yesterdayKey) {
            $groupKey = 'Hôm qua';
        } elseif ($ts >= $weekAgoTs) {
            $groupKey = '7 ngày qua';
        } else {
            $groupKey = 'Trước đó';
        }
        $displayTime = date('H:i · d/m/Y', $ts);
    }
    $r['_cat'] = $cat;
    $r['_time'] = $displayTime;
    $groupedRows[$groupKey][] = $r;
}

$totalShown = count($rows);

kp_player_head('Thông báo', 'notifications', $user);
?>
<section class="portal-hero portal-hero--compact player-inbox-hero">
  <div class="portal-hero-copy">
    <span class="portal-kicker"><i></i> HỘP THƯ CỦA BẠN</span>
    <h1>Trung tâm <em>thông báo.</em></h1>
    <p>Theo dõi tin tức toàn server, quà tặng, giao dịch ví VNĐ và cảnh báo bảo mật tài khoản tại một nơi duy nhất.</p>
    <?php if (!$unavailable): ?>
      <div class="pn-hero-stats" aria-label="Tóm tắt hộp thư">
        <span class="pn-stat-pill <?= $unreadCount > 0 ? 'is-unread' : 'is-clear' ?>">
          <i aria-hidden="true"></i>
          <?= $unreadCount > 0 ? ((int) $unreadCount . ' chưa đọc') : 'Đã xem hết thông báo' ?>
        </span>
        <span class="pn-stat-pill">Hiển thị <?= $totalShown ?> mục mới nhất</span>
      </div>
    <?php endif; ?>
  </div>
  <div class="player-inbox-hero-art<?= $unreadCount > 0 ? ' has-unread' : '' ?>" aria-hidden="true">
    <?= kp_player_icon_art('bell') ?>
    <?php if ($unreadCount > 0): ?>
      <span class="pn-hero-badge"><?= $unreadCount > 99 ? '99+' : (int) $unreadCount ?></span>
    <?php endif; ?>
  </div>
</section>

<section class="player-inbox-panel" aria-label="Hộp thư người chơi">
  <?php if ($result === 'error'): ?>
    <div class="uc-alert">Không thể đánh dấu đã đọc. Hãy tải lại trang và thử lại.</div>
    <div hidden data-ui-toast="error" data-ui-toast-title="Đánh dấu chưa thành công" data-ui-toast-message="Yêu cầu không hợp lệ hoặc máy chủ chưa lưu được thay đổi."></div>
  <?php endif; ?>

  <?php if ($unavailable): ?>
    <div class="uc-alert">Chưa bật trung tâm thông báo. Quản trị viên cần cài đặt dữ liệu hệ thống.</div>
  <?php else: ?>
    <div class="uc-toolbar pn-toolbar">
      <div class="player-inbox-heading">
        <div class="pn-heading-row">
          <h2>Hộp thư</h2>
          <span class="uc-count<?= $unreadCount > 0 ? ' is-unread' : '' ?>"><?= $unreadCount > 0 ? ((int) $unreadCount . ' thông báo chưa đọc') : 'Bạn đã xem tất cả thông báo' ?></span>
        </div>
        <?php if ($unreadCount > 0): ?>
          <p class="pn-auto-hint">Thông báo mới đang được làm nổi bật và sẽ tự động chuyển sang đã đọc khi bạn chuyển sang trang khác.</p>
        <?php endif; ?>
      </div>
      <?php if($unreadCount>0): ?>
        <form method="post" action="/thong-bao" class="uc-actions"<?= $result !== 'error' && $throughId > 0 ? ' data-notification-read-on-exit="1"' : '' ?>>
          <input type="hidden" name="csrf" value="<?= kp_e(kp_csrf_token()) ?>">
          <input type="hidden" name="action" value="read_all">
          <input type="hidden" name="through_id" value="<?= (int) $throughId ?>">
          <button type="submit" class="pn-read-all-btn">Đánh dấu tất cả đã đọc</button>
        </form>
      <?php endif; ?>
    </div>

    <?php if (!$rows): ?>
      <div class="uc-empty uc-empty-illustrated">
        <?= kp_player_icon_art('bell') ?>
        <strong>Chưa có thông báo</strong>
        <p>Những cập nhật về sự kiện, giao dịch nạp tiền, quà tặng và bảo mật sẽ tự động xuất hiện tại đây.</p>
        <a href="/tai-khoan">Quay về tổng quan ↗</a>
      </div>
    <?php else: ?>
      <div class="pn-controls">
        <div class="pn-filter-chips" role="tablist" aria-label="Lọc thông báo theo danh mục">
          <button type="button" class="pn-chip is-active" role="tab" aria-selected="true" data-pn-filter="all">Tất cả <b><?= $totalShown ?></b></button>
          <button type="button" class="pn-chip<?= $visibleUnread > 0 ? ' has-dot' : '' ?>" role="tab" aria-selected="false" data-pn-filter="unread">Chưa đọc <b><?= $visibleUnread ?></b></button>
          <?php foreach ($categoryLabels as $catKey => $catName): ?>
            <button type="button" class="pn-chip pn-chip--<?= kp_e($catKey) ?>" role="tab" aria-selected="false" data-pn-filter="<?= kp_e($catKey) ?>"><?= kp_e($catName) ?> <b><?= $catCounts[$catKey] ?></b></button>
          <?php endforeach; ?>
        </div>
        <label class="pn-search-wrap">
          <span class="pn-sr-only">Tìm thông báo</span>
          <input type="search" id="pn-search-input" placeholder="Tìm theo tiêu đề hoặc nội dung..." autocomplete="off">
        </label>
      </div>

      <div class="pn-groups" id="pn-groups">
        <?php foreach ($groupedRows as $groupTitle => $groupItems): ?>
          <div class="pn-group" data-pn-group="1">
            <div class="pn-group-head">
              <span class="pn-group-label"><?= kp_e($groupTitle) ?></span>
              <span class="pn-group-count" data-pn-group-count="1"><?= count($groupItems) ?></span>
            </div>
            <div class="uc-list pn-list">
              <?php foreach ($groupItems as $r): ?>
                <?php
                  $category = (string) $r['_cat'];
                  $isUnread = (int) $r['is_read'] === 0;
                  $hasSafeLink = kp_center_safe_path((string) $r['link_path']) && (string) $r['link_path'] !== '';
                  $rawSearch = ((string) $r['title']) . ' ' . ((string) $r['body']) . ' ' . $categoryLabels[$category];
                  $searchText = function_exists('mb_strtolower') ? mb_strtolower($rawSearch, 'UTF-8') : strtolower($rawSearch);
                ?>
                <article class="uc-record uc-record--notification <?= (int)$r['is_read']===0?'uc-unread':'uc-read'?> pn-card pn-cat-<?= kp_e($category) ?>"
                         data-pn-item="1"
                         data-category="<?= kp_e($category) ?>"
                         data-state="<?= $isUnread ? 'unread' : 'read' ?>"
                         data-search="<?= kp_e($searchText) ?>">
                  <span class="uc-record-art pn-art--<?= kp_e($category) ?>" aria-hidden="true"><?= kp_player_icon_art($categoryIcons[$category] ?? 'bell') ?></span>
                  <div class="pn-card-body">
                    <div class="pn-card-meta">
                      <span class="player-inbox-category pn-badge--<?= kp_e($category) ?>"><?= kp_e($categoryLabels[$category] ?? 'Hệ thống') ?></span>
                      <span class="pn-state-tag <?= $isUnread ? 'is-unread' : 'is-read' ?>"><?= $isUnread ? 'Chưa đọc' : 'Đã đọc' ?></span>
                      <small class="pn-time"><?= kp_e((string) $r['_time']) ?></small>
                    </div>
                    <strong><?= kp_e((string) $r['title']) ?></strong>
                    <p><?= kp_e((string) $r['body']) ?></p>
                  </div>
                  <?php if ($hasSafeLink): ?>
                    <a class="pn-action-link" href="<?= kp_e((string) $r['link_path']) ?>">Xem chi tiết ↗</a>
                  <?php endif; ?>
                </article>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="pn-filter-empty" id="pn-filter-empty" hidden>
        <strong>Không tìm thấy thông báo phù hợp</strong>
        <p>Thử chuyển sang mục khác hoặc xóa từ khóa tìm kiếm để xem toàn bộ hộp thư.</p>
        <button type="button" class="pn-chip" id="pn-filter-reset">Xem tất cả thông báo</button>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>
<script src="/assets/js/notification-auto-read.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/notification-auto-read.js') ?>" defer></script>
<script src="/assets/js/player-notifications.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/player-notifications.js') ?>" defer></script>
<?php kp_player_foot(); ?>
