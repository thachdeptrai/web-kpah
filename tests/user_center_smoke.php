<?php
define('KP_ROOT',dirname(__DIR__));
function kp_config($key,$default='') {
    if($key==='points_db.name')return 'kpah_points';
    return $default;
}
require KP_ROOT.'/app/includes/user_center.php';
function check($ok,$why){if(!$ok){fwrite(STDERR,"FAIL ".$why."\n");exit(1);}}
class CenterStatement {
 public $params=[];public function execute($params){$this->params=$params;return true;}
 public function fetchAll($mode){return [];}
 public function fetchColumn(){return 3;}
}
class CenterPdo {
 public $sql='';public $stmt;
 public function __construct(){$this->stmt=new CenterStatement();}
 public function prepare($sql){$this->sql=$sql;return $this->stmt;}
 public function exec($sql){$this->sql=$sql;return 2;}
}
$db=new CenterPdo();
check(kp_center_sql('SELECT id FROM kp_user_notifications WHERE user_id=?')==='SELECT id FROM `'.kp_points_schema_name().'`.`kp_user_notifications` WHERE user_id=?' && kp_points_schema_name()!=='','notifications never query game schema');
kp_center_gift_history($db,48,25);
check(strpos($db->sql,'w.userid=?')!==false,'giftcode ownership filter');
check(strpos($db->sql,'w.charname=g.player')!==false,'only player character logs');
check($db->stmt->params===[48],'gift user parameter');
kp_center_notifications($db,48);
check(strpos($db->sql,'WHERE user_id=?')!==false,'notification owner');
check($db->stmt->params===[48],'notification user parameter');
kp_center_mark_read_through($db,48,120);
check(strpos($db->sql,'WHERE user_id=? AND is_read=0 AND id<=?')!==false,'notification auto-read only updates own inbox snapshot');
check($db->stmt->params===[48,120],'notification auto-read binds account and latest displayed ID');
try { kp_center_mark_read_through($db,48,0);check(false,'invalid snapshot rejected'); }
catch(InvalidArgumentException $e) {check(true,'invalid snapshot rejected');}
check(kp_center_unread_count($db,48)===3,'all unread counted beyond visible list');
check($db->stmt->params===[48],'unread count scoped to player');
kp_center_security($db,48);
check(strpos($db->sql,'WHERE user_id=?')!==false,'security event owner');
check($db->stmt->params===[48],'security user parameter');
check(strpos($db->sql,'created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')!==false,'security history reads only latest seven days');
check(kp_center_prune_security($db)===2,'cleanup reports deleted rows');
check($db->sql==='DELETE FROM `'.kp_points_schema_name().'`.`kp_user_security_events` WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 5000','cleanup targets only expired security records in point schema');
check(strpos(file_get_contents(KP_ROOT.'/app/pages/notifications.php'),'kp_csrf_check')!==false,'notification POST csrf');
$noticeSource=file_get_contents(KP_ROOT.'/app/pages/notifications.php');
check(strpos($noticeSource, '<div class="uc-alert">Không thể đánh dấu') !== false,'notification inline error survives Toast');
check(strpos($noticeSource, 'data-ui-toast="error"') !== false,'notification failure toast uses shared UI engine');
$trackerSource=file_get_contents(KP_ROOT.'/app/pages/order-tracker.php');
check(strpos($trackerSource, "['completed','wallet_credited']") !== false,'only fulfilled payment states finish card');
check(strpos($trackerSource, "verified_pending_delivery") !== false,'verified card not confused with delivered card');
$toastSource=file_get_contents(KP_ROOT.'/assets/js/ui-system.js');
check(strpos($toastSource,'message.textContent = messageText') !== false,'Toast uses text only for untrusted status');
check(strpos($toastSource,'window.kpToast = toastCompat')!==false,'legacy AJAX toast API remains compatible');
$eventSource=file_get_contents(KP_ROOT.'/app/includes/user_center.php');
check(strpos($eventSource, 'mb_convert_encoding') !== false,'security history sanitizes browser header');
check(kp_center_safe_path('/lich-su-bao-mat')===true,'internal notification link allowed');
check(kp_center_safe_path('/diem-tich-luy')===true,'Point notifications can link to the user store');
check(kp_admin_center_safe_path('/quan-tri/diem-tich-luy')===true,'admin reward notification path allowed');
check(kp_admin_center_safe_path('//attacker.example')===false,'admin notification external path blocked');
foreach (['//attacker.example','/\\\\attacker.example','https://attacker.example','/thong-bao?return=//attacker.example','/quan-tri'] as $badLink) {
 check(kp_center_safe_path($badLink)===false,'untrusted notification link blocked');
}
check(strpos(file_get_contents(KP_ROOT.'/app/pages/notifications.php'),'kp_center_safe_path')!==false,'renderer verifies internal links');
foreach (['app/pages/my-giftcodes.php','app/pages/notifications.php','app/pages/order-tracker.php','app/pages/security-history.php'] as $p) {
 $html=file_get_contents(KP_ROOT.'/'.$p);
 check(strpos($html,'uc-record-art')!==false,'custom artwork in '.$p);
 check(strpos($html,'uc-empty-illustrated')!==false,'empty-state artwork in '.$p);
}
$notice=file_get_contents(KP_ROOT.'/app/pages/notifications.php');
check(strpos($notice,'if($unreadCount>0)')!==false,'read-all only offered with unread items');
check(strpos($notice,'data-notification-read-on-exit')!==false,'inbox auto read form');
check(strpos($notice,'through_id')!==false,'rendered snapshot ID');
$autoSource=file_get_contents(KP_ROOT.'/assets/js/notification-auto-read.js');
check(strpos($autoSource,"addEventListener('pagehide',fallback)")!==false && strpos($autoSource,'navigator.sendBeacon')!==false,'visible inbox acknowledges on page departure');
check(strpos($autoSource,'form.submit()')===false && strpos($autoSource,"addEventListener('visibilitychange', noteVisible)")!==false,'opening or hiding inbox does not acknowledge');
check(strpos($notice,'http_response_code(204)')!==false,'automatic acknowledgement does not redirect');
check(strpos($autoSource,'auto_read')!==false,'automatic read suppresses extra success toast');
$orders=file_get_contents(KP_ROOT.'/app/pages/order-tracker.php');
check(strpos($orders,'uc-state-pill')!==false,'payment status presentation uses backend states');
echo "User center smoke PASS\\n";
