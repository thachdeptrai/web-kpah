<?php
// Disposable filesystem fixture: never point at real storage.
$root=sys_get_temp_dir().'/kpah-cache-retention-'.bin2hex(random_bytes(6));
$dir=$root.'/storage/topup';
if(!mkdir($dir.'/orders',0700,true))exit(1);
define('KP_ROOT',$root);
require dirname(__DIR__).'/app/includes/file_cache_retention.php';
function cache_check($ok,$label){if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
$now=time();$old=$now-8*86400;$fresh=$now-6*86400;
$files=[
 'topnap-card-cache.json'=>$old,
 'tsr-fees-v5-'.str_repeat('a',64).'.json'=>$old,
 'tsr-fees-v5-'.str_repeat('b',64).'.json'=>$fresh,
 'tsr-fees-v5-'.str_repeat('c',64).'.json'=>$now-7*86400,
 'tsr-fees-v5-other.json'=>$old,
 'topnap-visibility.json'=>$old,
 'rates.json'=>$old,
 'bank-farmer.json'=>$old,
 'orders/'.str_repeat('d',32).'.json'=>$old,
 'rates.json.lock'=>$old
];
try{
 foreach($files as $name=>$mtime){file_put_contents($dir.'/'.$name,'{}');touch($dir.'/'.$name,$mtime);}
 cache_check(kp_file_cache_prune($now)===2,'only two expired recognized cache files removed');
 cache_check(!file_exists($dir.'/topnap-card-cache.json'),'expired rankings cache removed');
 cache_check(!file_exists($dir.'/tsr-fees-v5-'.str_repeat('a',64).'.json'),'expired fee cache removed');
 foreach(array_slice(array_keys($files),2) as $name)cache_check(is_file($dir.'/'.$name),'preserved '.$name);
 cache_check(kp_file_cache_prune($now)===0,'cleanup is idempotent');
}finally{
 foreach(array_keys($files) as $name)if(is_file($dir.'/'.$name))unlink($dir.'/'.$name);
 rmdir($dir.'/orders');rmdir($dir);rmdir($root.'/storage');rmdir($root);
}
