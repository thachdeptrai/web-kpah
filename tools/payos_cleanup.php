<?php
// CLI only: run every minute from Windows Task Scheduler.
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/app/includes/bootstrap.php';
require_once dirname(__DIR__).'/app/includes/bank_payos.php';
require_once dirname(__DIR__).'/app/includes/user_center.php';
// Prune expired website security history even when payOS is disabled.
try{kp_center_maybe_prune_security(kp_db());}catch(Throwable $e){kp_log('security retention CLI unavailable',$e);}
// Keep card settlement automatic even if payOS is not configured.
try{
 $cardChecked=kp_topup_auto_recheck_cards(null,2);
 echo "card provider rechecked ".$cardChecked." pending deposits\n";
}catch(Throwable $e){kp_log('automatic card reconciliation job failed',$e);}
if(!kp_bank_cfg()['ready']){fwrite(STDERR,"payOS is not configured\n");exit(1);}
try{
 $synced=kp_bank_finalize_legacy_wallet_statuses(150);
 echo "payOS synchronized ".$synced." already-credited wallet statuses to completed\n";
 $n=kp_bank_cleanup(100);
 echo "payOS cleaned ".$n." cancelled unpaid orders\n";
 // Retry new wallet payments independently of the legacy game queue.
 $st=kp_db()->query("SELECT order_code FROM kp_bank_orders WHERE status='wallet_crediting' ORDER BY id ASC LIMIT 40");
 $retried=0;
 foreach($st->fetchAll(PDO::FETCH_COLUMN) as $code){
  try{kp_bank_reconcile((string)$code);$retried++;}
  catch(Throwable $e){kp_log('payOS VNĐ wallet retry deferred',$e);}
 }
 echo "payOS rechecked ".$retried." wallet credit attempts\n";
 // Recover existing paid-but-not-delivered orders only after queue verification.
 $cfg=kp_bank_cfg();
 if($cfg['queue_verified']){
  $st=kp_db()->query("SELECT order_code FROM kp_bank_orders WHERE status='paid_waiting_delivery' ORDER BY id ASC LIMIT 20");
  $checked=0;
  foreach($st->fetchAll(PDO::FETCH_COLUMN) as $code){
   try{kp_bank_reconcile((string)$code);$checked++;}
   catch(Throwable $e){kp_log('payOS paid-order retry deferred',$e);}
  }
  echo "payOS rechecked ".$checked." paid orders awaiting delivery\n";
 }
}
catch(Throwable $e){kp_log('payOS CLI cleanup failed',$e);fwrite(STDERR,"Cleanup failed\n");exit(1);}
