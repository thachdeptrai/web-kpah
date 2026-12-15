<?php
/**
 * Unified admin navigation. Desktop: compact grouped menus.
 * Mobile: accessible collapsible drawer. Links never grant permissions.
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }
require_once __DIR__.'/admin_notifications.php';

function kp_admin_nav($active = 'home', $role = null)
{
    $role = $role === null ? (string)($_SESSION['kp_admin_role'] ?? '') : (string)$role;
    if (!in_array($role, ['admin', 'key'], true)) return;
    $attention=$role==='admin'?kp_admin_attention_summary():['total'=>0,'latest'=>null];
    $noticeMarker=(int)$attention['total'].'|'.(int)($attention['latest_id']??0);
    $attentionToast=$role==='admin'&&$attention['total']>0
        &&(string)($_SESSION['kp_admin_notice_toast_marker']??'')!==$noticeMarker;
    if($role==='admin')$_SESSION['kp_admin_notice_toast_marker']=$noticeMarker;
    $pendingRewards=$role==='admin'?(int)$attention['points']:0;
    $pendingForum=$role==='admin'?(int)($attention['forum']??0):0;

    $items = [
        'home' => ['/quan-tri', 'Tổng quan'],
        'notifications' => ['/quan-tri/thong-bao', 'Thông báo'],
        'forum' => ['/quan-tri/forum', 'Báo lỗi & góp ý'],
        'downloads' => ['/quan-tri/tai-game', 'Tải game'],
        'referrals' => ['/quan-tri/ma-gioi-thieu', 'Mã giới thiệu'],
        'giftcodes' => ['/quan-tri/giftcode', 'Giftcode game'],
        'key-users' => ['/quan-tri/tai-khoan-key', 'Tài khoản key'],
        'game-accounts' => ['/quan-tri/tai-khoan-game', 'Tài khoản game'],
        'mod-history' => ['/quan-tri/lich-su-thao-tac', 'Lịch sử thao tác'],
        'index' => ['/quan-tri/nap', 'Quản lý nạp'],
        'orders' => ['/quan-tri/doi-soat', 'Đối soát'],
        'rates' => ['/quan-tri/ty-le', 'Tỷ lệ & thưởng'],
        'wallet-credit' => ['/quan-tri/cong-vnd', 'Cộng VNĐ & tổng nạp'],
        'grant' => ['/quan-tri/cong-tai-nguyen', 'Cộng tài nguyên'],
        'points' => ['/quan-tri/diem-tich-luy', 'Point & quà'],
        'lucky-wheel' => ['/quan-tri/vong-quay', 'Vòng quay may mắn'],
        'mailbox' => ['/quan-tri/hom-thu', 'Hòm thư phát quà'],
        'combo-shop' => ['/quan-tri/shop-combo', 'Shop Combo'],
        'farmer' => ['/quan-tri/diem-nong-dan', 'Điểm nông dân'],
        'farmer-claims' => ['/quan-tri/diem-nong-dan/nhan-qua', 'Lịch sử nhận điểm'],
    ];
    $groups = $role === 'key'
        ? ['Tài khoản' => ['referrals']]
        : [
            'Truy cập nhanh' => ['home', 'notifications', 'forum', 'downloads'],
            'Tài khoản' => ['game-accounts', 'mod-history', 'giftcodes', 'referrals', 'key-users'],
            'Thanh toán' => ['index', 'orders', 'rates', 'wallet-credit'],
            'Vận hành' => ['combo-shop', 'lucky-wheel', 'mailbox', 'grant', 'points', 'farmer', 'farmer-claims'],
        ];
    $currentLabel = isset($items[$active]) ? $items[$active][1] : 'Quản trị';
    $desktopGroups = ['Tài khoản', 'Thanh toán', 'Vận hành'];
    $base = $role === 'key' ? '/quan-tri/ma-gioi-thieu' : '/quan-tri';
    ?>
<nav class="kp-admin-nav kp-admin-nav-v2" aria-label="Điều hướng quản trị">
  <a class="kp-admin-nav-brand" href="<?= kp_e($base) ?>" aria-label="KPAH - <?= $role === 'key' ? 'Mã giới thiệu' : 'Tổng quan quản trị' ?>">
    <span class="kp-admin-nav-brand-mark" aria-hidden="true"><img src="/assets/img/emblem.webp" width="40" height="40" alt=""></span>
    <span class="kp-admin-nav-brand-copy"><strong>NGHIỆN KPAH</strong><small><?= $role === 'key' ? 'QUẢN LÝ MÃ · KEY' : 'TRUNG TÂM QUẢN TRỊ' ?></small></span>
  </a>

  <div class="kp-admin-nav-desktop">
    <?php if ($role === 'key'): ?>
      <a class="kp-admin-nav-item<?= $active === 'referrals' ? ' is-active' : '' ?>" href="/quan-tri/ma-gioi-thieu"<?= $active === 'referrals' ? ' aria-current="page"' : '' ?>>Mã giới thiệu</a>
    <?php else: ?>
      <?php foreach ($groups['Truy cập nhanh'] as $id): ?>
        <a class="kp-admin-nav-item<?= $active === $id ? ' is-active' : '' ?>" href="<?= kp_e($items[$id][0]) ?>"<?= $active === $id ? ' aria-current="page"' : '' ?>><?= kp_e($items[$id][1]) ?><?php if($id==='forum'&&$pendingForum>0):?><b class="kp-admin-nav-badge" aria-label="<?=$pendingForum?> báo lỗi hoặc góp ý mới"><?=$pendingForum>99?'99+':$pendingForum?></b><?php endif;?></a>
      <?php endforeach; ?>
      <?php foreach ($desktopGroups as $heading): ?>
        <?php $selected = in_array($active, $groups[$heading], true); ?>
        <details class="kp-admin-nav-dropdown">
          <summary class="kp-admin-nav-item kp-admin-nav-trigger<?= $selected ? ' is-active' : '' ?>"><?= kp_e($heading) ?><span class="kp-admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="kp-admin-nav-popover">
            <span class="kp-admin-nav-popover-heading"><?= kp_e($heading) ?></span>
            <?php foreach ($groups[$heading] as $id): ?>
              <a href="<?= kp_e($items[$id][0]) ?>" class="kp-admin-nav-popover-link<?= $active === $id ? ' is-active' : '' ?>"<?= $active === $id ? ' aria-current="page"' : '' ?>><?= kp_e($items[$id][1]) ?><?php if($id==='points'&&$pendingRewards>0):?><b class="kp-admin-nav-badge"><?=$pendingRewards>99?'99+':$pendingRewards?></b><?php endif;?><span aria-hidden="true">↗</span></a>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div class="kp-admin-nav-actions">
    <?php if($role==='admin'):?><a class="kp-admin-notification-bell<?= $active==='notifications'?' is-active':''?>" href="/quan-tri/thong-bao" aria-label="Thông báo quản trị<?= $attention['total']?' · '.$attention['total'].' việc cần xử lý':''?>"><span aria-hidden="true">●</span><b>Thông báo</b><?php if($attention['total']):?><i><?=$attention['total']>99?'99+':(int)$attention['total']?></i><?php endif;?></a><?php endif;?>
    <a class="kp-admin-nav-exit" href="/quan-tri/dang-xuat" title="Đăng xuất khỏi quản trị">Đăng xuất <span aria-hidden="true">↗</span></a>
    <details class="kp-admin-nav-mobile">
      <summary class="kp-admin-nav-mobile-toggle">
        <span class="kp-admin-nav-hamburger" aria-hidden="true"><i></i><i></i><i></i></span>
        <span class="kp-admin-nav-mobile-title">Menu <small><?= kp_e($currentLabel) ?></small></span>
        <span class="kp-admin-nav-chevron" aria-hidden="true"></span>
      </summary>
      <div class="kp-admin-nav-mobile-panel">
        <div class="kp-admin-nav-mobile-heading"><strong>Điều hướng quản trị</strong><span><?= kp_e($currentLabel) ?></span></div>
        <?php foreach ($groups as $heading => $ids): ?>
          <div class="kp-admin-nav-mobile-group">
            <span class="kp-admin-nav-mobile-group-title"><?= kp_e($heading) ?></span>
            <?php foreach ($ids as $id): ?>
              <a class="kp-admin-nav-mobile-link<?= $active === $id ? ' is-active' : '' ?>" href="<?= kp_e($items[$id][0]) ?>"<?= $active === $id ? ' aria-current="page"' : '' ?>><span><?= kp_e($items[$id][1]) ?><?php if($id==='points'&&$pendingRewards>0):?> <b class="kp-admin-nav-badge"><?=$pendingRewards>99?'99+':$pendingRewards?></b><?php endif;?><?php if($id==='forum'&&$pendingForum>0):?> <b class="kp-admin-nav-badge" aria-label="<?=$pendingForum?> báo lỗi hoặc góp ý mới"><?=$pendingForum>99?'99+':$pendingForum?></b><?php endif;?></span><span aria-hidden="true">↗</span></a>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
        <div class="kp-admin-nav-mobile-bottom">
          <a href="/" target="_blank" rel="noopener noreferrer">Xem website <span aria-hidden="true">↗</span></a>
          <a href="/quan-tri/dang-xuat">Đăng xuất <span aria-hidden="true">↗</span></a>
        </div>
      </div>
    </details>
  </div>
</nav>
<?php if($attentionToast):?><div hidden data-ui-toast="warning" data-ui-toast-title="<?=kp_e($attention['latest']['title']??'Có việc cần xử lý')?>" data-ui-toast-message="<?=kp_e($attention['latest']['body']??('Hiện có '.$attention['total'].' giao dịch hoặc yêu cầu chưa xử lý.'))?>" data-ui-toast-duration="7000"></div><?php endif;?>
<script src="/assets/js/admin-nav.js?v=1" defer></script>
<script src="/assets/js/ui-system.js?v=<?= (int)@filemtime(KP_ROOT.'/assets/js/ui-system.js') ?>" defer></script>
<script src="/assets/js/fantasy-foundation.js?v=<?= (int)@filemtime(KP_ROOT.'/assets/js/fantasy-foundation.js') ?>" defer></script>
    <?php
}
