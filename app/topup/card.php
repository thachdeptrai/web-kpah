<?php
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/topup_core.php';
require_once __DIR__ . '/../includes/wallet_vnd.php';
require_once __DIR__ . '/_layout.php';
$user = kp_topup_user();
$cfg = kp_topup_cfg();
// Cards now top up the site's VNĐ wallet; no game queue required.
$cardLive = $cfg['card_ready'];
if (!$cardLive) kp_log('card gateway not ready: missing Merchant credentials or required PHP extensions');
if($cardLive){
 try{kp_vnd_bonus_percent();kp_vnd_balance((int)$user['id']);kp_vnd_require_tongnap(kp_db());}
 catch(Throwable $e){$cardLive=false;kp_log('card wallet initialization failed',$e);}
}
$catalog=[];
try {
    $feeData=kp_tsr_fee_catalog();
    foreach(kp_tsr_carrier_labels() as $name=>$label) {
        if (empty($feeData['rows'][$name])) continue;
        $amounts=array_map('intval',array_keys($feeData['rows'][$name]));
        sort($amounts,SORT_NUMERIC);
        $catalog[$name]=$amounts;
    }
} catch(Throwable $e) { kp_log('TSR catalog unavailable',$e); }
if (!$catalog) $cardLive=false;
$rates = kp_topup_rates();
$csrf = kp_csrf_token();
$error = ''; $notice = ''; $createdId = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!$cardLive) throw new RuntimeException('Nạp thẻ đang tạm gián đoạn. Bạn vui lòng quay lại sau.');
        if (!kp_csrf_check($_POST['csrf'] ?? null)) throw new RuntimeException('Phiên đã hết hạn. Tải lại trang.');
        list($allow,$retry) = kp_rate_limit('kp_card', (string)$user['id'].'|'.kp_client_ip(), 5, 3600, true);
        if (!$allow) throw new RuntimeException('Bạn đã gửi nhiều yêu cầu. Thử lại sau '.(int)ceil($retry/60).' phút.');
        $telco = strtoupper(trim((string)($_POST['telco'] ?? '')));
        $currency = 'luong';
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT);
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $serial = strtoupper(trim((string)($_POST['serial'] ?? '')));
        if (!isset(kp_tsr_carrier_labels()[$telco])) {
            throw new RuntimeException('Loại thẻ không hỗ trợ.');
        }
        // Choice of game currency is done later when exchanging wallet VNĐ.
        if ($amount === false || $amount<5000 || $amount>10000000 || !in_array($amount,$catalog[$telco]??[],true)) throw new RuntimeException('Mệnh giá này chưa được Thẻ Siêu Rẻ hỗ trợ.');
        if (!preg_match('/^[A-Z0-9]{6,32}$/D',$code) || !preg_match('/^[A-Z0-9]{6,32}$/D',$serial)) {
            throw new RuntimeException('Mã thẻ hoặc serial không hợp lệ.');
        }
        $quote = kp_topup_provider_fee($telco,(int)$amount);
        if ($quote['stale']) throw new RuntimeException('Bảng phí đang cập nhật, chưa thể gửi thẻ. Vui lòng thử lại sau.');
        $netAmount = $quote['net'];
        $discountPercent = $quote['fee'];
        $units = 0; // Only assign after provider check confirms the actual merchant payout.
        $fingerprint = kp_topup_hmac($code,$serial,$cfg['secret']);
        $global = @fopen(kp_topup_root().'/new-card.lock','c+');
        if (!$global || !flock($global,LOCK_EX)) throw new RuntimeException('Không khóa được yêu cầu nạp thẻ.');
        try {
            // Prevent duplicate cards even across separate accounts and browser sessions.
            foreach (kp_topup_recent('orders',null,100000) as $existing) {
                if (hash_equals((string)($existing['fingerprint'] ?? ''),$fingerprint)) {
                    throw new RuntimeException('Thẻ này đã được gửi. Xem lịch sử hoặc liên hệ admin, không nhập lại.');
                }
            }
            $createdId = kp_topup_new_id();
            $order = [
                'id'=>$createdId,'user_id'=>(int)$user['id'],'username'=>(string)$user['username'],
                'currency'=>$currency,'delivery_mode'=>'wallet','provider'=>'thesieure','telco'=>$telco,'amount'=>(int)$amount,
                'discount_percent'=>$discountPercent,'net_amount'=>$netAmount,
                'units'=>$units,'rate'=>(int)$rates[$currency],'pricing'=>'wallet_vnd',
                'fingerprint'=>$fingerprint,'serial_end'=>substr($serial,-4),
                'sealed_card'=>kp_topup_secretbox(json_encode(['code'=>$code,'serial'=>$serial]),$cfg['secret']),
                'status'=>'submitting','created_at'=>time(),'updated_at'=>time()
            ];
            kp_topup_with_record('orders',$createdId,function($old,$path) use($order) {
                if ($old !== null) throw new RuntimeException('Mã giao dịch bị trùng.');
                kp_topup_write_file($path,$order);
            });
        } finally { @flock($global, LOCK_UN); fclose($global); }
        // No PIN/serial is recorded in our own database/files. Transmit to provider over TLS.
        try {
            $response = kp_topup_provider_charge($order,$code,$serial);
            if (isset($response['request_id']) && (string)$response['request_id'] !== $createdId) {
                throw new RuntimeException('Mã yêu cầu từ đối tác không khớp.');
            }
            kp_topup_with_record('orders',$createdId,function($old,$path) use($response) {
                if (!$old || $old['status']!=='submitting') return;
                $old['status'] = 'pending';
                $old['updated_at'] = time();
                kp_topup_write_file($path,$old);
            });
            $requestStatus=(int)($response['status']??99);
            if (in_array($requestStatus,[100,101,102,103,104],true)) {
                kp_log('TSR charging request error '.$requestStatus);
                // Request failure is not proof that the card is invalid; keep for reconciliation.
            }
            if (in_array($requestStatus,[1,2,3],true)) {
                try { kp_topup_reconcile($createdId); }
                catch (Throwable $e) { kp_log('instant card confirmation pending reconciliation',$e); }
            }
        } catch (Throwable $e) {
            // The provider may have received the request. Never ask to re-send the same PIN.
            kp_log('card submission uncertain; requires provider status check',$e);
        }
        $notice = 'Đã tiếp nhận yêu cầu #'.strtoupper(substr($createdId,0,10)).'. Xem lịch sử để theo dõi trạng thái. Không gửi lại cùng một thẻ.';
    } catch (RuntimeException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { kp_log('card submission failed',$e); $error='Chưa gửi được thẻ. Kiểm tra lịch sử trước khi thử lại.'; }
}
// Avoid accidentally echoing submitted card PIN/serial anywhere below.
kp_topup_page_start('Nạp thẻ cào','card',(string)$user['username']);
?>
<section class="tp-hero"><span class="tp-kicker"><i></i> NẠP THẺ CÀO</span><h1>Nạp thẻ, nhận <em>VNĐ.</em></h1><p class="tp-lead">Nạp thẻ để nhận VNĐ vào ví sau chiết khấu. Tổng nạp vẫn tính theo mệnh giá gốc của thẻ. Sau đó, bạn có thể dùng VNĐ để đổi Lượng.</p></section>
<?php if($error!==''): ?><div class="tp-alert bad" role="alert"><?= kp_e($error) ?></div><?php endif; ?>
<?php if($notice!==''): ?><div class="tp-alert good" role="status"><?= kp_e($notice) ?> <a class="tp-support" href="/lich-su-nap">Xem lịch sử →</a></div><?php endif; ?>
<?php if(!$cardLive): ?>
<div class="tp-alert warning"><strong>Nạp thẻ đang tạm gián đoạn.</strong> Bạn vui lòng thử lại sau hoặc chọn nạp ngân hàng.</div>
<?php endif; ?>
<section class="tp-section"><div class="tp-grid two">
<div class="tp-panel"><div class="tp-panel-head"><div><span class="tp-eyebrow">THÔNG TIN THẺ</span><h2>Gửi thẻ cào</h2></div><span class="tp-chip"><?= $cardLive ? 'SẴN SÀNG NẠP' : 'CHƯA MỞ' ?></span></div>
<form class="tp-form" id="card-topup-form" data-rate-luong="<?= (int)$rates['luong'] ?>" data-rate-luonglock="<?= (int)$rates['luonglock'] ?>" data-fee-endpoint="/api/card-fees" data-card-catalog="<?= kp_e(json_encode($catalog)) ?>" method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= kp_e($csrf) ?>">
<div class="tp-row">
<label class="tp-field"><span>Loại thẻ</span><select class="tp-select" name="telco" required <?= !$catalog?'disabled':'' ?>><option value="">Chọn nhà mạng</option><?php foreach($catalog as $name=>$amounts): ?><option value="<?= kp_e($name) ?>"><?= kp_e(kp_tsr_carrier_labels()[$name]) ?></option><?php endforeach; ?></select></label>
<label class="tp-field"><span>Mệnh giá ghi trên thẻ (VNĐ)</span><select class="tp-select" name="amount" required disabled><option value="">Chọn loại thẻ trước</option></select><small>Mệnh giá tự động đồng bộ từ Thẻ Siêu Rẻ.</small></label>
</div>
<div class="tp-row"><label class="tp-field"><span>Mã nạp thẻ</span><input class="tp-input" name="code" type="password" maxlength="32" minlength="6" spellcheck="false" autocomplete="off" placeholder="Mã PIN dưới lớp phủ" required <?= !$cardLive?'disabled':'' ?>></label><label class="tp-field"><span>Số serial</span><input class="tp-input" name="serial" type="text" maxlength="32" minlength="6" spellcheck="false" autocomplete="off" placeholder="Serial in trên thẻ" required <?= !$cardLive?'disabled':'' ?>></label></div>
<p id="tp-estimate" class="tp-alert warning" aria-live="polite">Số VNĐ nhận được sẽ hiển thị sau khi trừ chiết khấu thẻ.</p>
<label class="tp-check"><input type="checkbox" required <?= !$cardLive?'disabled':'' ?>><span>Tôi đã kiểm tra số serial, mã thẻ và mệnh giá. Mỗi thẻ chỉ được gửi một lần.</span></label>
<button class="tp-button" type="submit" <?= (!$cardLive||!$catalog)?'disabled':'' ?>>Gửi thẻ để kiểm tra <span aria-hidden="true">↗</span></button>
</form></div>
<div>
<div class="tp-panel"><span class="tp-eyebrow">TỶ LỆ HIỆN TẠI</span><h2>VNĐ về ví</h2><p class="tp-muted">Phí dự kiến lấy từ API Merchant Thẻ Siêu Rẻ (thesieure.com). Thẻ đã kiểm tra thành công cộng số VNĐ thực nhận sau phí, không cấp Lượng trực tiếp.</p><p class="tp-muted">Ví dụ: thẻ 10.000đ, phí 20% → cộng 8.000đ vào ví VNĐ. Thẻ ngân hàng có chương trình thưởng riêng.</p></div>
<div class="tp-panel"><span class="tp-eyebrow">QUY TRÌNH</span><h2>3 bước nạp thẻ</h2><div class="tp-steps tp-steps--stack tp-mt-15"><div class="tp-step"><span class="tp-step-number">01</span><b>Gửi đúng thông tin thẻ</b><span>Chỉ gửi khi cổng thẻ đã mở.</span></div><div class="tp-step"><span class="tp-step-number">02</span><b>Đối tác xác minh</b><span>Chỉ thẻ hợp lệ mới được chấp nhận.</span></div><div class="tp-step"><span class="tp-step-number">03</span><b>Kiểm tra trạng thái</b><span>Chỉ khi trạng thái báo Đã cộng VNĐ thì tiền đã ghi vào ví.</span></div></div></div>
</div></div></section>
<script src="/assets/js/topup-forms.js?v=4" defer></script>
<?php kp_topup_page_end(); ?>
