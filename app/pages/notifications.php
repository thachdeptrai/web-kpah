<?php
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/player_portal.php';
require_once __DIR__.'/../includes/user_center.php';
$user=kp_player_account();$rows=[];$unavailable=false;$result='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 if(!kp_csrf_check($_POST['csrf']??'')){$result='error';}
 else {
  try{
   if(($_POST['action']??'')!=='read_all')throw new RuntimeException('invalid action');
   $through=filter_var($_POST['through_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if($through===false)throw new RuntimeException('invalid snapshot');
   kp_center_mark_read_through(kp_db(),(int)$user['id'],$through);
   if(($_POST['auto_read']??'')==='1'){http_response_code(204);exit;}
   $_SESSION['kp_toast']=['type'=>'success','title'=>'Đã đọc thông báo','message'=>'Đã đánh dấu các thông báo của bạn là đã đọc.'];
   header('Location: /thong-bao',true,303);exit;
  }catch(Throwable $e){kp_log('notification mark read failed',$e);$result='error';}
 }
 if(($_POST['auto_read']??'')==='1'){http_response_code(403);exit;}
}
$unreadCount=0;$throughId=0;
try{
 $db=kp_db();
 $rows=kp_center_notifications($db,$user['id']);
 $throughId=(int)($rows[0]['id']??0);
 $unreadCount=kp_center_unread_count($db,(int)$user['id']);
}catch(Throwable $e){kp_log('notification center unavailable',$e);$unavailable=true;}
kp_player_head('Thông báo','notifications',$user);
?>
<section class="portal-hero portal-hero--compact player-inbox-hero"><div class="portal-hero-copy"><span class="portal-kicker"><i></i> HỘP THƯ CỦA BẠN</span><h1>Trung tâm <em>thông báo.</em></h1><p>Theo dõi tin tức, sự kiện và những cập nhật liên quan đến tài khoản của bạn.</p></div><div class="player-inbox-hero-art" aria-hidden="true"><?=kp_player_icon_art('bell')?></div></section>
<section class="player-inbox-panel" aria-label="Hộp thư người chơi">
<?php if($result==='error'):?><div class="uc-alert">Không thể đánh dấu đã đọc. Hãy tải lại trang và thử lại.</div><div hidden data-ui-toast="error" data-ui-toast-title="Đánh dấu chưa thành công" data-ui-toast-message="Yêu cầu không hợp lệ hoặc máy chủ chưa lưu được thay đổi."></div><?php endif;?>
<?php if($unavailable):?><div class="uc-alert">Chưa bật trung tâm thông báo. Quản trị viên cần cài đặt dữ liệu hệ thống.</div>
<?php else:?>
<div class="uc-toolbar"><div class="player-inbox-heading"><h2>Hộp thư</h2><span class="uc-count"><?= $unreadCount>0?(int)$unreadCount.' thông báo chưa đọc':'Bạn đã xem tất cả thông báo' ?></span></div><?php if($unreadCount>0): ?><form method="post" action="/thong-bao" class="uc-actions"<?= $result!=='error'&&$throughId>0?' data-notification-read-on-exit="1"':'' ?>><input type="hidden" name="csrf" value="<?=kp_e(kp_csrf_token())?>"><input type="hidden" name="action" value="read_all"><input type="hidden" name="through_id" value="<?= (int)$throughId ?>"><button type="submit">Đánh dấu tất cả đã đọc</button></form><?php endif; ?></div>
<?php if(!$rows):?><div class="uc-empty uc-empty-illustrated"><?= kp_player_icon_art('bell') ?><strong>Chưa có thông báo</strong><p>Những cập nhật liên quan đến tài khoản sẽ xuất hiện ở đây.</p></div><?php endif;?>
<div class="uc-list"><?php $categoryLabels=['system'=>'Hệ thống','security'=>'Bảo mật','payment'=>'Thanh toán','gift'=>'Quà tặng'];$categoryIcons=['system'=>'bell','security'=>'shield','payment'=>'wallet','gift'=>'gift'];foreach($rows as $r):$category=(string)($r['category']??'system');?>
<article class="uc-record uc-record--notification <?= (int)$r['is_read']===0?'uc-unread':'uc-read'?>"><span class="uc-record-art" aria-hidden="true"><?= kp_player_icon_art($categoryIcons[$category]??'bell') ?></span><div><span class="player-inbox-category"><?=kp_e($categoryLabels[$category]??'Hệ thống')?></span><strong><?=kp_e($r['title'])?></strong><small><?=kp_e($r['created_at'])?> · <?= (int)$r['is_read']===0?'Chưa đọc':'Đã đọc'?></small><p><?=kp_e($r['body'])?></p></div>
<?php if(kp_center_safe_path((string)$r['link_path']) && (string)$r['link_path'] !== ''):?><a href="<?=kp_e($r['link_path'])?>">Xem chi tiết ↗</a><?php endif;?>
</article><?php endforeach;?></div>
<?php endif;?>
</section>
<script src="/assets/js/notification-auto-read.js?v=<?= (int)@filemtime(KP_ROOT.'/assets/js/notification-auto-read.js') ?>" defer></script>
<?php kp_player_foot();?>
