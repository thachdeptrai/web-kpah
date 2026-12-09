<?php
/**
 * KPAH payment module. No database schema migration.
 * Existing tables are read-only except for deliberate grants/queue inserts.
 * Durable order and admin audit records are stored in protected JSON files.
 */
if (!defined('KP_ROOT')) { http_response_code(403); exit; }

function kp_topup_env($name, $default = '') {
    $value = getenv($name);
    return is_string($value) && $value !== '' ? $value : $default;
}
function kp_topup_cfg() {
    // Optional private file for Windows/XAMPP installs. Never commit it.
    $file=KP_ROOT.'/config/topup.local.php';
    $local=is_file($file)?require $file:[];
    if (!is_array($local)) $local=[];
    $id=kp_topup_env('KPAH_CARD_PARTNER_ID',(string)($local['partner_id']??''));
    $key=kp_topup_env('KPAH_CARD_PARTNER_KEY',(string)($local['partner_key']??''));
    $secret=kp_topup_env('KPAH_TOPUP_SIGNING_SECRET',(string)($local['signing_secret']??''));
    // This installation now uses Thesieure Merchant credentials only.
    $provider='thesieure';
    // Domain-separated stable key to avoid needing a THIRD credential.
    if ($secret==='' && $key!=='') $secret=hash_hmac('sha256','kpah-card-data-v1',$key);
    $verified=kp_topup_env('KPAH_TOPUP_GAME_QUEUE_VERIFIED',!empty($local['game_queue_verified'])?'1':'0')==='1';
    $server=(int)kp_topup_env('KPAH_TOPUP_SERVER_ID',(string)($local['server_id']??'-1'));
    return [
        'partner_id'=>$id,'partner_key'=>$key,'secret'=>$secret,
        'api_url'=>'https://thesieure.com/chargingws/v2','provider'=>$provider,
        'card_ready'=>$id!=='' && $key!=='' && $id!=='DAN_PARTNER_ID_VAO_DAY' && $key!=='DAN_PARTNER_KEY_VAO_DAY' && strlen($secret)>=32 && function_exists('curl_init') && function_exists('openssl_encrypt'),
        'game_queue_verified'=>$verified,'server_id'=>$server
    ];
}
function kp_topup_root() {
    $dir = KP_ROOT . '/storage/topup';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Không có nơi lưu lịch sử nạp. Liên hệ quản trị.');
    }
    if (!is_writable($dir)) throw new RuntimeException('Thư mục lưu lịch sử nạp không có quyền ghi.');
    return $dir;
}
function kp_topup_path($type, $id) {
    if (!in_array($type, ['orders', 'grants'], true) || !preg_match('/^[a-f0-9]{32}$/D', (string)$id)) {
        throw new RuntimeException('Mã giao dịch không hợp lệ.');
    }
    $dir = kp_topup_root() . '/' . $type;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Không thể tạo vùng lưu giao dịch.');
    }
    return $dir . '/' . $id . '.json';
}
function kp_topup_read_file($path) {
    if (!is_file($path)) return null;
    $data = json_decode((string)@file_get_contents($path), true);
    if (!is_array($data)) throw new RuntimeException('Dữ liệu giao dịch cần đối soát.');
    return $data;
}
function kp_topup_write_file($path, array $data) {
    $raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($raw)) throw new RuntimeException('Không thể lưu giao dịch.');
    $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
    if (@file_put_contents($tmp, $raw, LOCK_EX) !== strlen($raw)) {
        @unlink($tmp);
        throw new RuntimeException('Không ghi được lịch sử giao dịch.');
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Không thể hoàn tất ghi lịch sử giao dịch.');
    }
}

/** Global public visibility for the Top nạp ranking (defaults on for upgrades). */
function kp_topnap_enabled(): bool {
    if(array_key_exists('kp_topnap_enabled_cache',$GLOBALS))return (bool)$GLOBALS['kp_topnap_enabled_cache'];
    try {
        $path=kp_topup_root().'/topnap-visibility.json';
        if(!is_file($path))return $GLOBALS['kp_topnap_enabled_cache']=true;
        $data=json_decode((string)@file_get_contents($path),true);
        // A corrupt setting must not accidentally publish the ranking.
        return $GLOBALS['kp_topnap_enabled_cache']=(is_array($data)&&array_key_exists('enabled',$data)?$data['enabled']===true:false);
    }catch(Throwable $e){
        if(function_exists('kp_log'))kp_log('Top nạp visibility unavailable',$e);
        return $GLOBALS['kp_topnap_enabled_cache']=false;
    }
}
function kp_topnap_set_enabled(bool $enabled): void {
    $path=kp_topup_root().'/topnap-visibility.json';
    $lock=@fopen($path.'.lock','c+');
    if(!$lock)throw new RuntimeException('Không thể khóa cấu hình Top nạp.');
    try{
        if(!flock($lock,LOCK_EX))throw new RuntimeException('Không thể khóa cấu hình Top nạp.');
        kp_topup_write_file($path,['enabled'=>$enabled,'updated_at'=>date('c')]);
        $GLOBALS['kp_topnap_enabled_cache']=$enabled;
    }finally{
        @flock($lock,LOCK_UN);
        fclose($lock);
    }
}

function kp_topup_with_record($type, $id, callable $callback) {
    $path = kp_topup_path($type, $id);
    $fh = @fopen($path . '.lock', 'c+');
    if (!$fh) throw new RuntimeException('Không tạo được khóa giao dịch.');
    try {
        if (!flock($fh, LOCK_EX)) throw new RuntimeException('Không khóa được giao dịch.');
        return $callback(kp_topup_read_file($path), $path);
    } finally {
        @flock($fh, LOCK_UN);
        fclose($fh);
    }
}
function kp_topup_new_id() { return bin2hex(random_bytes(16)); }
function kp_topup_rates($new = null) {
    $path = kp_topup_root() . '/rates.json';
    $lock = @fopen($path . '.lock', 'c+');
    if (!$lock) throw new RuntimeException('Không thể đọc cấu hình tỷ lệ.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Lỗi khóa tỷ lệ.');
        $rates = ['gold' => 0, 'luong' => 100, 'luonglock' => 200];
        // Read the earlier module's rates as a one-way fallback. Never delete
        // or overwrite that file; new saves go to the canonical path only.
        $legacyRatesPath = KP_ROOT . '/storage/topup-rates.json';
        $source = is_file($path) ? $path : (is_file($legacyRatesPath) ? $legacyRatesPath : null);
        if ($source !== null) {
            $existing = kp_topup_read_file($source);
            foreach ($rates as $currency => $v) {
                if (isset($existing[$currency]) && is_int($existing[$currency]) && $existing[$currency] >= 0 && $existing[$currency] <= 1000000000) {
                    $rates[$currency] = $existing[$currency];
                }
            }
        }
        if (is_array($new)) {
            foreach ($rates as $currency => $v) {
                if (!array_key_exists($currency, $new) || !is_int($new[$currency]) || $new[$currency] < 0 || $new[$currency] > 1000000000) {
                    throw new RuntimeException('Tỷ lệ nhập vào không hợp lệ.');
                }
            }
            $rates = array_intersect_key($new, $rates);
            kp_topup_write_file($path, $rates);
        }
        return $rates;
    } finally { @flock($lock, LOCK_UN); fclose($lock); }
}
function kp_topup_units($vnd, $per10k) {
    if (!is_int($vnd) || !is_int($per10k) || $vnd < 1 || $vnd > 1000000000 || $per10k < 1 || $per10k > 1000000000) {
        throw new RuntimeException('Số VNĐ hoặc tỷ lệ chưa hợp lệ.');
    }
    // Integer math: avoids floats, no forced 10k milestones.
    $units = intdiv($vnd * $per10k, 10000);
    if ($units < 1 || $units > 1000000000) throw new RuntimeException('Giá trị quy đổi vượt giới hạn.');
    return $units;
}
function kp_card_packages() {
    return [
        10000=>['luong'=>250,'luonglock'=>500],
        50000=>['luong'=>1500,'luonglock'=>3000],
        100000=>['luong'=>3500,'luonglock'=>7000],
        500000=>['luong'=>20000,'luonglock'=>40000],
        1000000=>['luong'=>45000,'luonglock'=>90000],
    ];
}
function kp_card_package_units($face,$net,$currency) {
    $packages=kp_card_packages();
    if (!is_int($face) || !isset($packages[$face][$currency]) || !is_int($net) || $net<1 || $net>$face)
        throw new RuntimeException('Mệnh giá hoặc số tiền thực nhận không hợp lệ.');
    return intdiv($packages[$face][$currency]*$net,$face);
}
function kp_topup_after_discount($faceValue, $discountPercent) {
    if (!is_int($faceValue) || $faceValue < 1 || $faceValue > 1000000000 || !is_int($discountPercent) || $discountPercent < 0 || $discountPercent > 99) {
        throw new RuntimeException('Mệnh giá hoặc chiết khấu không hợp lệ.');
    }
    return intdiv($faceValue * (100 - $discountPercent), 100);
}
function kp_topup_secretbox($raw, $secret) {
    if (strlen($secret) < 32) throw new RuntimeException('Chưa cấu hình khóa lưu thẻ.');
    $nonce=random_bytes(12); $tag='';
    $cipher=openssl_encrypt($raw,'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,$nonce,$tag);
    if ($cipher===false) throw new RuntimeException('Không mã hóa được dữ liệu thẻ.');
    return base64_encode($nonce.$tag.$cipher);
}
function kp_topup_openbox($encoded,$secret) {
    $bytes=base64_decode((string)$encoded,true);
    if ($bytes===false || strlen($bytes)<29) throw new RuntimeException('Dữ liệu đối soát không hợp lệ.');
    $raw=openssl_decrypt(substr($bytes,28),'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16));
    if (!is_string($raw)) throw new RuntimeException('Không giải mã được dữ liệu đối soát.');
    return $raw;
}
// Public estimates only; settlement uses the verified charging response.
function kp_tsr_label_names($node, $xp) {
    $parts=[];
    foreach ($xp->query('descendant-or-self::*[not(ancestor-or-self::select or ancestor-or-self::script or ancestor-or-self::style or ancestor-or-self::form)]',$node) as $el) {
        foreach ($el->attributes as $attr) {
            if (preg_match('/^(?:id|class|title|alt|src|srcset|href|aria-label|style|data-.+)$/i',$attr->name)) $parts[]=$attr->value;
        }
        if (in_array(strtolower($el->nodeName),['caption','h1','h2','h3','h4','h5','h6','label','strong','b','span','a','td','th'],true)) {
            $s=trim($el->textContent);
            if (strlen($s)<=100) $parts[]=$s;
        }
    }
    $label=implode(' ',$parts);
    $label=preg_replace('/vina[\s_-]+phone/i','vinaphone',$label);
    $label=preg_replace('/mobi[\s_-]+fone/i','mobifone',$label);
    $label=preg_replace('/viet[\s_-]+tel/i','viettel',$label);
    preg_match_all('/(?<![a-z])(viettel|vinaphone|mobifone|vietnamobile|vnmobi|garena|zing|vcoin|scoin|gate|funcard|gosu|sohacoin|appota|gomobi)(?![a-z])/i',$label,$matches);
    return array_values(array_unique(array_map(function($name){$name=strtoupper($name);return $name==='VIETNAMOBILE'?'VNMOBI':$name;},$matches[1])));
}
function kp_tsr_carrier_labels() {
    return ['VIETTEL'=>'Viettel','VINAPHONE'=>'Vinaphone','MOBIFONE'=>'Mobifone','VNMOBI'=>'Vietnamobile','ZING'=>'Zing','GARENA'=>'Garena','VCOIN'=>'Vcoin','SCOIN'=>'Scoin'];
}
function kp_tsr_parse_fees($body) {
    if (!class_exists('DOMDocument')) throw new RuntimeException('PHP DOM extension missing.');
    $dom=new DOMDocument();
    if (!@$dom->loadHTML('<?xml encoding="UTF-8">'.$body,LIBXML_NONET)) throw new RuntimeException('Invalid TSR fee HTML.');
    $xp=new DOMXPath($dom);
    $rows=[];$ambiguous=[];
    foreach ($xp->query('//table') as $table) {
        $header=null;$member=null;
        foreach ($xp->query('.//tr',$table) as $tr) {
            $cells=[];
            foreach ($xp->query('./th|./td',$tr) as $cell) $cells[]=trim(preg_replace('/[\s\x{00a0}\x{202f}]+/u',' ',$cell->textContent));
            if (strcasecmp($cells[0]??'','Nhóm')===0) $header=$cells;
            if (strcasecmp($cells[0]??'','Thành viên')===0) $member=$cells;
        }
        if (!$header||!$member||count($header)!==count($member)) continue;
        // Look in the table, then in the smallest enclosing single-table card.
        // Do not infer carrier from global ordering or fee percentages.
        $names=kp_tsr_label_names($table,$xp);
        $node=$table;
        for ($depth=0;!$names && $depth<6;$depth++) {
            $parent=$node->parentNode;
            if (!$parent instanceof DOMElement || in_array(strtolower($parent->nodeName),['body','html','form'],true) || $xp->query('.//table',$parent)->length!==1) break;
            $names=kp_tsr_label_names($parent,$xp);
            $node=$parent;
        }
        // Also handle a dedicated heading/logo immediately before a standalone table wrapper.
        if (!$names) {
            $prev=$node->previousSibling;
            while ($prev && $prev->nodeType!==XML_ELEMENT_NODE) $prev=$prev->previousSibling;
            if ($prev instanceof DOMElement && $xp->query('.//table|.//form|.//select',$prev)->length===0 && strlen(trim($prev->textContent))<=120) {
                $names=kp_tsr_label_names($prev,$xp);
            }
        }
        if (count($names)!==1) continue;
        $name=$names[0];
        if (!isset(kp_tsr_carrier_labels()[$name])) continue;
        $fees=[];
        for ($i=1;$i<count($header);$i++) {
            if (!preg_match('/^([0-9][0-9,. ]*)\s*(?:đ|₫|VND|VNĐ)?$/ui',$header[$i],$m)) continue;
            $value=(int)str_replace([',','.',' '],'',$m[1]);
            if (!preg_match('/^([0-9]+(?:[.,][0-9]+)?)\s*%$/u',$member[$i],$f)) continue;
            $fee=(float)str_replace(',','.',$f[1]);
            if ($value>=5000 && $value<=10000000 && $fee>=0 && $fee<100) $fees[$value]=$fee;
        }
        if (!$fees) continue;
        if (isset($rows[$name]) && $rows[$name]!==$fees) {$ambiguous[$name]=true;continue;}
        $rows[$name]=$fees;
    }
    foreach ($ambiguous as $name=>$unused) unset($rows[$name]);
    if (!$rows) throw new RuntimeException('No unambiguous carrier labels in TSR fee HTML.');
    return $rows;
}
// Merchant-specific fee response. Public HTML must never authorize a real submission.
function kp_tsr_parse_merchant_fees($body) {
    $raw=json_decode($body,true);
    if (!is_array($raw)) throw new RuntimeException('TSR getfee invalid JSON.');
    $list=$raw['data']??$raw['fees']??$raw;
    if (!is_array($list)) throw new RuntimeException('TSR getfee invalid rows.');
    $rows=[];$ambiguous=[];
    foreach ($list as $row) {
        if (!is_array($row)) continue;
        $name=strtoupper(trim((string)($row['telco']??'')));
        if (!isset(kp_tsr_carrier_labels()[$name])) continue;
        $value=filter_var($row['value']??null,FILTER_VALIDATE_INT);
        $fee=$row['fees']??null;
        if ($value===false||$value<5000||$value>10000000||!is_numeric($fee)||!is_finite((float)$fee)||(float)$fee<0||(float)$fee>=100) continue;
        $fee=(float)$fee;
        if (isset($rows[$name][$value]) && $rows[$name][$value]!==$fee) $ambiguous[$name][$value]=true;
        $rows[$name][$value]=$fee;
    }
    foreach ($ambiguous as $name=>$values) foreach ($values as $value=>$unused) unset($rows[$name][$value]);
    $rows=array_filter($rows);
    if (!$rows) throw new RuntimeException('TSR getfee returned no valid merchant fees.');
    return $rows;
}
function kp_tsr_fee_catalog() {
    $cfg=kp_topup_cfg();
    if (!$cfg['card_ready']) throw new RuntimeException('TSR Merchant configuration missing.');
    // Separate cache per Merchant and credential version, without writing credentials to disk.
    $scope=hash_hmac('sha256','tsr-fees-v5|'.$cfg['partner_id'],$cfg['partner_key']);
    $cache=kp_topup_root().'/tsr-fees-v5-'.$scope.'.json';
    $saved=is_file($cache)?json_decode((string)@file_get_contents($cache),true):null;
    $now=time();
    $valid=is_array($saved)&&!empty($saved['rows'])&&is_array($saved['rows'])&&is_int($saved['updated_at']??null)&&$saved['updated_at']<=$now;
    if ($valid && $now-$saved['updated_at']<300) return $saved;
    try {
        $url=$cfg['api_url'].'/getfee?'.http_build_query(['partner_id'=>$cfg['partner_id']],'','&',PHP_QUERY_RFC3986);
        $h=curl_init($url);
        if (!$h) throw new RuntimeException('TSR getfee unavailable.');
        curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Accept: application/json']]);
        $body=curl_exec($h);$http=(int)curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);
        if (!is_string($body)||$http!==200||strlen($body)>1000000) throw new RuntimeException('TSR getfee HTTP '.$http);
        $data=['rows'=>kp_tsr_parse_merchant_fees($body),'updated_at'=>$now];
        $tmp=@tempnam(dirname($cache),'tsr-');
        if ($tmp!==false) {
            if (@file_put_contents($tmp,json_encode($data),LOCK_EX)!==false) @rename($tmp,$cache);
            if (is_file($tmp)) @unlink($tmp);
        }
        return $data;
    } catch (Throwable $e) {
        if (!$valid || $now-$saved['updated_at']>1800) throw $e;
        kp_log('TSR merchant fee refresh failed; using dated estimate',$e);
        return $saved;
    }
}
function kp_topup_provider_fee($telco,$faceValue) {
    $data=kp_tsr_fee_catalog();
    $fee=$data['rows'][$telco][$faceValue]??null;
    if (!is_numeric($fee)||(float)$fee<0||(float)$fee>=100) throw new OutOfBoundsException('No TSR quote for selected carrier and face value.');
    $basisPoints=(int)round((float)$fee*100);
    return ['fee'=>$fee,'net'=>intdiv($faceValue*(10000-$basisPoints),10000),'updated_at'=>$data['updated_at'],'stale'=>time()-$data['updated_at']>=300];
}
function kp_topup_user() {
    $id = (int)($_SESSION['kp_user_id'] ?? 0);
    if ($id <= 0) { header('Location: /dang-nhap'); exit; }
    if (empty($_SESSION['kp_user_last_seen']) || time() - (int)$_SESSION['kp_user_last_seen'] > 1800) {
        unset($_SESSION['kp_user_id'], $_SESSION['kp_user_username'], $_SESSION['kp_user_last_seen']);
        header('Location: /dang-nhap?expired=1'); exit;
    }
    $s = kp_db()->prepare('SELECT id,username,ban FROM team_user WHERE id=? LIMIT 1');
    $s->execute([$id]);
    $user = $s->fetch();
    if (!$user || (int)$user['ban'] !== 0) {
        unset($_SESSION['kp_user_id'], $_SESSION['kp_user_username'], $_SESSION['kp_user_last_seen']);
        header('Location: /dang-nhap'); exit;
    }
    $_SESSION['kp_user_last_seen'] = time();
    return $user;
}
function kp_topup_admin() {
    require_once __DIR__ . '/admin_security.php';
    return kp_admin_require('/quan-tri/dang-nhap');
}
function kp_topup_recent($kind, $userId = null, $limit = 50) {
    $dir = kp_topup_root() . '/' . $kind;
    if (!is_dir($dir)) return [];
    $paths = glob($dir . '/*.json') ?: [];
    $out = [];
    // Sensitive card data is encrypted at rest and must never be displayed.
    foreach ($paths as $p) {
        $d = json_decode((string)@file_get_contents($p), true);
        if (!is_array($d)) continue;
        if ($userId !== null && (int)($d['user_id'] ?? -1) !== (int)$userId) continue;
        $out[] = $d;
    }
    usort($out, function($a,$b){ return ((int)($b['created_at'] ?? 0)) <=> ((int)($a['created_at'] ?? 0)); });
    return array_slice($out, 0, $limit);
}
function kp_topup_hmac($code, $serial, $secret) {
    return hash_hmac('sha256', $code . ':' . $serial, $secret);
}
function kp_topup_provider_request(array $params) {
    $cfg = kp_topup_cfg();
    if (!$cfg['card_ready']) throw new RuntimeException('Cổng thẻ chưa được cấu hình.');
    $h = curl_init($cfg['api_url']);
    if (!$h) throw new RuntimeException('Cổng thẻ chưa khả dụng.');
    curl_setopt_array($h, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
    ]);
    $json = curl_exec($h);
    $http = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
    curl_close($h);
    if (!is_string($json) || $http !== 200 || strlen($json) > 100000) {
        throw new RuntimeException('Chưa nhận được trạng thái từ cổng thẻ. Không gửi lại thẻ.');
    }
    $data = json_decode($json, true);
    if (!is_array($data)) throw new RuntimeException('Phản hồi cổng thẻ chưa hợp lệ.');
    return $data;
}
function kp_tsr_request_sign(array $params,array $cfg) {
    $key=$cfg['partner_key'];
    if ($params['command']==='charging') return md5($key.$params['code'].$params['command'].$params['partner_id'].$params['request_id'].$params['serial'].$params['telco']);
    if ($params['command']==='check') return md5($key.$params['command'].$params['partner_id'].$params['request_id']);
    throw new RuntimeException('Unsupported TSR command.');
}
function kp_topup_provider_charge(array $order, $code, $serial) {
    if (($order['provider']??'')!=='thesieure') throw new RuntimeException('Không chuyển thẻ của cổng cũ sang Thẻ Siêu Rẻ.');
    $cfg = kp_topup_cfg();
    $p = [
        'telco' => $order['telco'], 'code' => $code, 'serial' => $serial,
        'amount' => $order['amount'], 'request_id' => $order['id'],
        'partner_id' => $cfg['partner_id'], 'command' => 'charging',
    ];
    $p['sign'] = kp_tsr_request_sign($p,$cfg);
    return kp_topup_provider_request($p);
}
function kp_topup_provider_check($id) {
    $cfg=kp_topup_cfg();
    $order=kp_topup_read_file(kp_topup_path('orders',$id));
    if (!$order || ($order['provider']??'')!=='thesieure') throw new RuntimeException('Giao dịch cổng cũ cần đối soát riêng.');
    $p=['command'=>'check','partner_id'=>$cfg['partner_id'],'request_id'=>$id];
    $p['sign']=kp_tsr_request_sign($p,$cfg);
    $response=kp_topup_provider_request($p);
    if (in_array((int)($response['status']??0),[100,101,102,103,104],true)) throw new RuntimeException('TSR check request error '.(int)$response['status']);
    if (($response['request_id']??null)!==$id || strtoupper((string)($response['telco']??''))!==$order['telco']) throw new RuntimeException('TSR check response does not match order.');
    return $response;
}
function kp_topup_status_label($status) {
    $labels = [
        'submitting' => 'Đang gửi thẻ',
        'pending' => 'Đang xử lý',
        'verified_pending_delivery' => 'Thẻ hợp lệ · chờ cấp',
        'crediting' => 'Cần kiểm tra cấp tiền',
        'queued' => 'Đã đưa vào hàng chờ game',
        'wallet_crediting' => 'Đang cộng VNĐ · nếu chờ lâu cần kiểm tra',
        'wallet_credited' => 'Đã cộng VNĐ vào ví',
        'failed' => 'Thẻ không hợp lệ',
        'needs_review' => 'Cần đối soát',
        'applied' => 'Đã cộng',
    ];
    return $labels[$status] ?? 'Đang kiểm tra';
}
function kp_topup_queue_existing_board(array $order) {
    $cfg = kp_topup_cfg();
    if (!$cfg['game_queue_verified']) return false;
    $currency = $order['currency'];
    if (!in_array($currency, ['gold','luong','luonglock'],true)) throw new RuntimeException('Loại tài nguyên không hợp lệ.');
    $units = (int)$order['units'];
    if ($units <= 0 || $units > 1000000000) throw new RuntimeException('Số lượng không hợp lệ.');
    // ID linkage: web login uses team_user.id, but board_naptien uses username.
    // The game-server consumer and svID MUST be validated prior to enabling this path.
    $st = kp_db()->prepare('SELECT username FROM team_user WHERE id=? AND username=? AND ban=0 LIMIT 1');
    $st->execute([(int)$order['user_id'], (string)$order['username']]);
    if (!$st->fetch()) throw new RuntimeException('Tài khoản nhận không còn hợp lệ.');
    $st = kp_db()->prepare('INSERT INTO board_naptien (username,svID,xu,luong,luongKhoa,ve) VALUES(?,?,?,?,?,0)');
    $st->execute([
        (string)$order['username'], $cfg['server_id'],
        $currency==='gold' ? $units : 0,
        $currency==='luong' ? $units : 0,
        $currency==='luonglock' ? $units : 0,
    ]);
    return true;
}
/**
 * Callback and on-demand reconciliation. A fresh provider "check" response is
 * required; callback alone does not authenticate the status/value fields.
 */
function kp_topup_reconcile($id, $callback = null) {
    $cfg = kp_topup_cfg();
    if (!$cfg['card_ready']) throw new RuntimeException('Cổng thẻ chưa sẵn sàng.');
    $response = kp_topup_provider_check($id);
    return kp_topup_with_record('orders',$id,function($order,$path) use ($response,$cfg,$callback) {
        if (!$order) throw new RuntimeException('Không tìm thấy yêu cầu nạp.');
        if (($order['delivery_mode']??'game')==='wallet') {
            if(in_array($order['status'],['wallet_credited','failed','needs_review'],true))return $order;
            if(isset($response['request_id']) && (string)$response['request_id']!==(string)$order['id'])
                throw new RuntimeException('Mã thẻ đối soát không trùng.');
            $cardStatus=(int)($response['status']??99);
            if($cardStatus===1){
                $value=filter_var($response['value']??null,FILTER_VALIDATE_INT);
                $net=filter_var($response['amount']??null,FILTER_VALIDATE_INT);
                if($value===false||$value!==(int)$order['amount']||$net===false||$net<1||$net>$value) {
                    $order['status']='needs_review';$order['updated_at']=time();
                    kp_topup_write_file($path,$order);return $order;
                }
                $order['net_amount']=$net;
                $order['status']='wallet_crediting';$order['updated_at']=time();
                kp_topup_write_file($path,$order);
                try {
                    require_once __DIR__.'/wallet_vnd.php';
                    kp_vnd_credit((int)$order['user_id'],'card',(string)$order['id'],$net,0,(int)$order['amount']);
                    $order['status']='wallet_credited';$order['updated_at']=time();
                    kp_topup_write_file($path,$order);
                    try{
                        require_once __DIR__.'/loyalty_points.php';
                        kp_points_award((int)$order['user_id'],'card',(string)$order['id'],(int)$order['amount'],$order['created_at']);
                    }catch(Throwable $e){kp_log('card point ledger retry needed',$e);}
                }catch(Throwable $e){kp_log('verified card wallet credit retry needed',$e);}
            }elseif($cardStatus===3){
                $order['status']='failed';$order['updated_at']=time();kp_topup_write_file($path,$order);
            }elseif($cardStatus===2){
                $order['status']='needs_review';$order['updated_at']=time();kp_topup_write_file($path,$order);
            }else{
                $order['status']='pending';$order['updated_at']=time();kp_topup_write_file($path,$order);
            }
            return $order;
        }
        if (in_array($order['status'],['queued','failed','crediting','needs_review'],true)) return $order;
        if (isset($response['request_id']) && (string)$response['request_id'] !== $order['id']) {
            throw new RuntimeException('Mã giao dịch đối soát không trùng.');
        }
        $status = (int)($response['status'] ?? 99);
        if ($status === 1) {
            $value = filter_var($response['value'] ?? null,FILTER_VALIDATE_INT);
            if ($value === false || $value !== (int)$order['amount']) {
                $order['status']='needs_review';
                $order['updated_at']=time();
                kp_topup_write_file($path,$order);
                return $order;
            }
            $net=filter_var($response['amount']??null,FILTER_VALIDATE_INT);
            if ($net===false || $net<=0 || $net>(int)$order['amount']) {
                $order['status']='needs_review';$order['updated_at']=time();kp_topup_write_file($path,$order);return $order;
            }
            try { $units=($order['pricing']??'')==='card_packages_v1' ? kp_card_package_units((int)$order['amount'],$net,(string)$order['currency']) : kp_topup_units($net,(int)$order['rate']); }
            catch (Throwable $e) { $order['status']='needs_review';kp_topup_write_file($path,$order);return $order; }
            $order['net_amount']=$net;
            $order['units']=$units;
            $order['discount_percent']=round((1-$net/(int)$order['amount'])*100,2);
            $order['status']='verified_pending_delivery';
            $order['updated_at']=time();
            kp_topup_write_file($path,$order);
            if ($cfg['game_queue_verified']) {
                // Record "crediting" *before* the non-transactional MyISAM INSERT.
                // If interrupted, never replay this request automatically.
                $order['status']='crediting';
                kp_topup_write_file($path,$order);
                try {
                    kp_topup_queue_existing_board($order);
                    $order['status']='queued';
                    kp_topup_write_file($path,$order);
                } catch (Throwable $e) {
                    kp_log('topup game queue requires manual reconciliation',$e);
                    $order['status']='needs_review';
                    kp_topup_write_file($path,$order);
                }
            }
            // Card is provider-verified; one ledger reference prevents double Points.
            if(in_array($order['status'],['verified_pending_delivery','queued'],true)){
                try{
                    require_once __DIR__.'/loyalty_points.php';
                    kp_points_award((int)$order['user_id'],'card',(string)$order['id'],(int)$order['amount'],$order['created_at']);
                }catch(Throwable $e){kp_log('card Points award will need retry',$e);}
            }
        } elseif (in_array($status,[2,3],true)) {
            $order['status'] = $status===2 ? 'needs_review' : 'failed';
            $order['updated_at']=time();
            kp_topup_write_file($path,$order);
        } else {
            $order['status']='pending';
            $order['updated_at']=time();
            kp_topup_write_file($path,$order);
        }
        return $order;
    });
}

/**
 * Best-effort automatic reconciliation of normal pending card deposits.
 *
 * It NEVER touches failed, needs_review, wallet_crediting or completed orders:
 * those states may represent ambiguous MyISAM writes and require human review.
 * A persistent per-order cooldown prevents history refreshes or scheduled
 * workers from spamming the card provider. The normal card provider check
 * still authorizes every successful credit.
 */
function kp_topup_auto_recheck_cards($userId = null, $limit = 3): int {
    if (!kp_topup_cfg()['card_ready']) return 0;
    $limit=max(1,min(10,(int)$limit));
    $now=time();
    $checked=0;
    foreach(kp_topup_recent('orders',$userId,$userId===null?160:35) as $order){
        if($checked >= $limit)break;
        if(($order['delivery_mode']??'game')!=='wallet'||($order['provider']??'')!=='thesieure')continue;
        if(!in_array(($order['status']??''),['submitting','pending'],true))continue;
        if($now-(int)($order['created_at']??0)<35)continue;
        if($now-(int)($order['auto_check_at']??0)<120)continue;
        $id=(string)($order['id']??'');
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;
        try {
            $reserved=false;
            kp_topup_with_record('orders',$id,function($fresh,$path)use($now,&$reserved){
                if(!is_array($fresh) || ($fresh['delivery_mode']??'game')!=='wallet'
                    || !in_array(($fresh['status']??''),['submitting','pending'],true)
                    || $now-(int)($fresh['created_at']??0)<35
                    || $now-(int)($fresh['auto_check_at']??0)<120)return;
                $fresh['auto_check_at']=$now;
                kp_topup_write_file($path,$fresh);
                $reserved=true;
            });
            if(!$reserved)continue;
            $checked++;
            kp_topup_reconcile($id);
        } catch(Throwable $e) {
            // Never log PIN/serial or re-submit the card.
            kp_log('automatic card provider check deferred '.substr($id,0,10),$e);
        }
    }
    return $checked;
}
