<?php
/**
 * Player Web Mailbox (/hom-thu) — View in-game rewards, filter by character/status,
 * and safely clean up already-claimed mails.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/player_portal.php';
require_once __DIR__ . '/../includes/mailbox.php';

$user = kp_player_account();
$userId = (int) $user['id'];
$filterCharId = filter_var($_GET['nv'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
$statusFilter = (string) ($_GET['trang-thai'] ?? 'all');
if (!in_array($statusFilter, ['all', 'unclaimed', 'claimed'], true)) {
    $statusFilter = 'all';
}

$error = '';
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!kp_csrf_check($_POST['csrf'] ?? '')) {
        $error = 'Phiên bảo mật không hợp lệ. Hãy tải lại trang và thử lại.';
    } else {
        try {
            $db = kp_db();
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'delete_one') {
                $mailId = filter_var($_POST['mail_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($mailId === false) throw new RuntimeException('Mã thư không hợp lệ.');
                if (!kp_mailbox_delete_claimed_one($db, $userId, (int) $mailId)) {
                    throw new RuntimeException('Không thể xóa thư còn quà chưa nhận hoặc thư không thuộc tài khoản.');
                }
                $_SESSION['kp_toast'] = ['type' => 'success', 'title' => 'Đã xóa thư', 'message' => 'Đã xóa thư cũ khỏi danh sách hiển thị.'];
            } elseif ($action === 'clean_claimed') {
                $charScope = filter_var($_POST['char_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
                $deleted = kp_mailbox_clean_claimed_all($db, $userId, $charScope);
                $_SESSION['kp_toast'] = [
                    'type' => 'success',
                    'title' => 'Đã dọn hòm thư',
                    'message' => $deleted > 0
                        ? ('Đã xóa ' . $deleted . ' thư đã nhận. Các thư còn quà vẫn được giữ nguyên an toàn.')
                        : 'Không có thư đã nhận nào cần dọn.',
                ];
            } else {
                throw new RuntimeException('Thao tác không hợp lệ.');
            }
            $qs = [];
            if ($filterCharId > 0) $qs['nv'] = $filterCharId;
            if ($statusFilter !== 'all') $qs['trang-thai'] = $statusFilter;
            header('Location: /hom-thu' . ($qs ? ('?' . http_build_query($qs)) : ''), true, 303);
            exit;
        } catch (Throwable $e) {
            kp_log('web mailbox action error uid=' . $userId, $e);
            $error = (!($e instanceof PDOException) && ($e instanceof RuntimeException || $e instanceof InvalidArgumentException))
                ? $e->getMessage()
                : 'Không thể thực hiện thao tác trên Hòm thư lúc này. Vui lòng thử lại sau.';
        }
    }
}

$unavailable = false;
$chars = [];
$mails = [];
$counts = ['total' => 0, 'unread' => 0, 'unclaimed' => 0];
try {
    $db = kp_db();
    $counts = kp_mailbox_account_counts($db, $userId);
    $listed = kp_mailbox_list_for_user($db, $userId, $filterCharId, $statusFilter, 80);
    $chars = $listed['chars'];
    $mails = $listed['mails'];
} catch (Throwable $e) {
    kp_log('web mailbox load error', $e);
    $unavailable = true;
}

$nowMs = kp_mailbox_now_ms();
kp_player_head('Hòm thư nhân vật', 'mailbox', $user);
?>

<section class="portal-hero portal-hero--compact mw-mailbox-hero">
    <div class="portal-hero-copy">
        <span class="portal-kicker"><i></i> KHO QUÀ &amp; HÒM THƯ GAME</span>
        <h1>Hòm thư <em>nhân vật.</em></h1>
        <p>Theo dõi phần thưởng từ Admin, Vòng quay may mắn, Giftcode và Sự kiện của từng nhân vật theo thời gian thực.</p>
        <div class="mw-hero-pills">
            <span class="mw-pill mw-pill--gold"><b><?= (int) $counts['unclaimed'] ?></b> quà chờ nhận</span>
            <span class="mw-pill"><b><?= (int) $counts['total'] ?></b> tổng số thư</span>
            <a class="mw-pill mw-pill--link" href="/shop-combo">Shop Combo giá rẻ ↗</a>
            <a class="mw-pill mw-pill--link" href="/vong-quay">Vào Vòng quay may mắn ↗</a>
        </div>
    </div>
</section>

<section class="mw-guide-banner" aria-label="Hướng dẫn nhận quà trong game">
    <div class="mw-guide-icon" aria-hidden="true"><?= kp_player_icon_art('gift') ?></div>
    <div class="mw-guide-body">
        <strong>Cách nhận quà vào hành trang an toàn 100%</strong>
        <p>Đăng nhập vào game → chọn <b>Menu Bản thân → Khác → Hòm thư</b> (hoặc gõ chat <code>/thu</code>) để nhận Xu, Lượng và vật phẩm trực tiếp vào túi mà không lo lệch dữ liệu khi đang online.</p>
    </div>
</section>

<?php if ($error !== ''): ?>
<div class="uc-alert" role="alert"><?= kp_e($error) ?></div>
<?php endif; ?>

<?php if ($unavailable): ?>
<div class="uc-alert" role="alert">Tạm thời chưa tải được dữ liệu Hòm thư. Vui lòng thử lại sau ít phút.</div>
<?php elseif (!$chars): ?>
<div class="uc-empty uc-empty-illustrated mw-empty-box">
    <?= kp_player_icon_art('gamepad') ?>
    <strong>Tài khoản chưa có nhân vật trong game</strong>
    <p>Hãy tải game và tạo nhân vật đầu tiên để bắt đầu nhận quà sự kiện, Giftcode và quay thưởng!</p>
    <a class="portal-primary" href="/tai-game">Tải game ngay ↗</a>
</div>
<?php else: ?>
<section class="mw-mailbox-shell" aria-label="Danh sách thư nhân vật">
    <div class="mw-toolbar">
        <div class="mw-filter-group" role="group" aria-label="Lọc theo nhân vật">
            <?php
            $buildUrl = static function (int $nv, string $st): string {
                $q = [];
                if ($nv > 0) $q['nv'] = $nv;
                if ($st !== 'all') $q['trang-thai'] = $st;
                return '/hom-thu' . ($q ? ('?' . http_build_query($q)) : '');
            };
            ?>
            <a class="mw-chip<?= $filterCharId === 0 ? ' is-active' : '' ?>" href="<?= kp_e($buildUrl(0, $statusFilter)) ?>">Tất cả nhân vật (<?= count($chars) ?>)</a>
            <?php foreach ($chars as $c): $cid = (int) $c['id']; ?>
                <a class="mw-chip<?= $filterCharId === $cid ? ' is-active' : '' ?>" href="<?= kp_e($buildUrl($cid, $statusFilter)) ?>">
                    <?= kp_e((string) $c['charname']) ?> <small>Lv.<?= (int) $c['lv'] ?></small>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="mw-toolbar-right">
            <div class="mw-status-tabs" role="tablist" aria-label="Trạng thái nhận quà">
                <a class="<?= $statusFilter === 'all' ? 'is-active' : '' ?>" href="<?= kp_e($buildUrl($filterCharId, 'all')) ?>">Tất cả</a>
                <a class="<?= $statusFilter === 'unclaimed' ? 'is-active' : '' ?>" href="<?= kp_e($buildUrl($filterCharId, 'unclaimed')) ?>">Chờ nhận quà</a>
                <a class="<?= $statusFilter === 'claimed' ? 'is-active' : '' ?>" href="<?= kp_e($buildUrl($filterCharId, 'claimed')) ?>">Đã nhận</a>
            </div>
            <form method="post" action="<?= kp_e($buildUrl($filterCharId, $statusFilter)) ?>" class="mw-clean-form">
                <input type="hidden" name="csrf" value="<?= kp_e(kp_csrf_token()) ?>">
                <input type="hidden" name="action" value="clean_claimed">
                <input type="hidden" name="char_id" value="<?= (int) $filterCharId ?>">
                <button type="submit" class="mw-btn-ghost" title="Chỉ xóa thư đã nhận quà, giữ nguyên thư còn quà">Dọn thư đã nhận</button>
            </form>
        </div>
    </div>

    <?php if (!$mails): ?>
    <div class="uc-empty uc-empty-illustrated mw-empty-box">
        <?= kp_player_icon_art('gift') ?>
        <strong><?= $statusFilter !== 'all' || $filterCharId > 0 ? 'Không có thư khớp bộ lọc hiện tại' : 'Hòm thư của bạn đang trống' ?></strong>
        <p><?= $statusFilter !== 'all' || $filterCharId > 0
            ? 'Bạn có thể quay về xem tất cả thư hoặc thử vận may tại Vòng quay may mắn.'
            : 'Khi bạn trúng thưởng Vòng quay may mắn hoặc Admin phát quà sự kiện, thư sẽ hiển thị ngay tại đây.' ?></p>
        <div class="mw-empty-actions">
            <?php if ($statusFilter !== 'all' || $filterCharId > 0): ?>
                <a class="portal-secondary" href="/hom-thu">Xóa bộ lọc</a>
            <?php endif; ?>
            <a class="portal-primary" href="/vong-quay">Thử Vòng quay may mắn ↗</a>
        </div>
    </div>
    <?php else: ?>
    <div class="mw-mail-grid">
        <?php foreach ($mails as $m):
            $createdSec = (int) floor(((int) $m['created_at']) / 1000);
            $expMs = (int) ($m['expires_at'] ?? 0);
            if ($expMs <= 0) {
                $remainText = 'Vĩnh viễn';
            } else {
                $diffMs = max(0, $expMs - $nowMs);
                $days = (int) floor($diffMs / 86400000);
                $remainText = $days >= 1 ? ('Còn ' . $days . ' ngày') : ('Còn ' . max(1, (int) floor($diffMs / 3600000)) . ' giờ');
            }
            $unclaimed = !empty($m['has_unclaimed']);
        ?>
        <article class="mw-mail-card <?= $unclaimed ? 'is-unclaimed' : 'is-claimed' ?>">
            <div class="mw-mail-card-inner">
                <header class="mw-mail-head">
                    <div class="mw-mail-badges">
                        <span class="mw-source-badge mw-source-badge--<?= kp_e($m['source_slug']) ?>"><?= kp_e($m['source_label']) ?></span>
                        <span class="mw-char-badge">NV: <b><?= kp_e((string) $m['recipient_name']) ?></b></span>
                        <span class="mw-claim-badge <?= $unclaimed ? 'is-pending' : 'is-done' ?>">
                            <?= $unclaimed ? '● Chờ nhận trong game' : ($m['has_attachments'] ? '✓ Đã nhận quà' : '✓ Thông báo') ?>
                        </span>
                    </div>
                    <time class="mw-mail-time"><?= $createdSec > 0 ? date('d/m/Y H:i', $createdSec) : '' ?> · <?= kp_e($remainText) ?></time>
                </header>

                <h3 class="mw-mail-title"><?= kp_e((string) $m['title']) ?></h3>
                <p class="mw-mail-body"><?= nl2br(kp_e((string) $m['body'])) ?></p>

                <?php if (!empty($m['attachments'])): ?>
                <div class="mw-attach-list" aria-label="Danh sách quà đính kèm">
                    <?php foreach ($m['attachments'] as $att): ?>
                    <div class="mw-attach-item mw-attach-item--<?= kp_e($att['kind']) ?>">
                        <span class="mw-attach-icon" aria-hidden="true">
                            <?php if ($att['icon'] !== ''): ?>
                                <img src="<?= kp_e($att['icon']) ?>" width="28" height="28" alt="" loading="lazy" decoding="async">
                            <?php elseif ($att['kind'] === 'xu'): ?>
                                <b class="mw-coin mw-coin--xu">XU</b>
                            <?php elseif ($att['kind'] === 'luong'): ?>
                                <b class="mw-coin mw-coin--luong">L</b>
                            <?php else: ?>
                                <b class="mw-coin mw-coin--lock">LK</b>
                            <?php endif; ?>
                        </span>
                        <span class="mw-attach-copy">
                            <strong><?= kp_e($att['label']) ?></strong>
                            <small><?= kp_e($att['meta']) ?></small>
                        </span>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <footer class="mw-mail-foot">
                    <?php if ($unclaimed): ?>
                        <span class="mw-claim-hint">Vào game → <b>Bản thân → Khác → Hòm thư</b> (hoặc <code>/thu</code>) để nhận quà này</span>
                    <?php else: ?>
                        <span class="mw-claim-hint mw-claim-hint--muted">Từ: <?= kp_e((string) $m['sender_name']) ?> · Mã thư #<?= (int) $m['id'] ?></span>
                        <form method="post" action="<?= kp_e($buildUrl($filterCharId, $statusFilter)) ?>">
                            <input type="hidden" name="csrf" value="<?= kp_e(kp_csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete_one">
                            <input type="hidden" name="mail_id" value="<?= (int) $m['id'] ?>">
                            <button type="submit" class="mw-btn-delete-one">Xóa thư</button>
                        </form>
                    <?php endif; ?>
                </footer>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php kp_player_foot(); ?>
