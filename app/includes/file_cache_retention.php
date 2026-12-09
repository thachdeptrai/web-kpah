<?php
/** Only disposable, reproducible file caches. Never traverse payment journals. */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }

function kp_file_cache_prune(int $now=0): int {
    $cutoff=($now>0?$now:time())-7*86400;
    $dir=KP_ROOT.'/storage/topup';
    // Refuse redirected directories and links; do not recursively scan storage.
    if (!is_dir($dir) || is_link(KP_ROOT.'/storage') || is_link($dir)) return 0;
    $paths=array_merge([$dir.'/topnap-card-cache.json'],glob($dir.'/tsr-fees-v5-*.json')?:[]);
    $deleted=0;
    foreach ($paths as $path) {
        $name=basename($path);
        if ($name!=='topnap-card-cache.json' && !preg_match('/^tsr-fees-v5-[a-f0-9]{64}\.json$/D',$name)) continue;
        clearstatcache(true,$path);
        if (is_link($path)||!is_file($path)) continue;
        $modified=@filemtime($path);
        if ($modified!==false && $modified<$cutoff && @unlink($path)) $deleted++;
    }
    return $deleted;
}

/** Throttled maintenance, independent of payment provider configuration. */
function kp_file_cache_maybe_prune(): void {
    try {
        list($allowed)=kp_rate_limit('file_cache_retention','v1',1,300,true);
        if ($allowed) {
            kp_file_cache_prune();
            // Existing rate limiter TTL is shorter than seven days; keep it.
            // TOTP replay files and durable journals are not disposable caches.
        }
    } catch (Throwable $e) { kp_log('file cache retention unavailable',$e); }
}
