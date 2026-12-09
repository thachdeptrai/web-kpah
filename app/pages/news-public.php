<?php
require __DIR__.'/../includes/bootstrap.php'; require_once __DIR__.'/../includes/game_downloads.php'; require_once __DIR__.'/../includes/giftcodes.php'; require_once __DIR__.'/../includes/public_landing.php';
kp_send_security_headers(true); header('Content-Type: text/html; charset=utf-8'); $codes=[]; try{$codes=kp_giftcode_public_list(kp_db(),6);}catch(Throwable $e){kp_log('không tải được tin giftcode',$e);} $catalog=kp_game_download_catalog(); $ready=0; foreach($catalog as $release){if(!empty($release['enabled']))$ready++;}
$items=[['violet','CỘNG ĐỒNG','Thông báo trong nhóm Zalo','Theo dõi nhóm để xem thông báo và trao đổi với người chơi.','/cong-dong'],['cyan','BẢN TẢI',$ready>0?$ready.' nền tảng đang mở tải':'Chưa có bản tải','Xem bản cài đặt dành cho Android, Windows, Java và iOS.','/tai-game'],['rose','GIFTCODE',$codes?count($codes).' giftcode công khai':'Chưa có giftcode công khai',$codes?'Xem phần thưởng, số lượt còn lại và sao chép mã.':'Kiểm tra lại danh sách khi có thông báo phát mã.','/giftcode']];
kp_public_page_start('Tin tức','news','Tin nổi bật và cập nhật mới nhất từ NGHIỆN KPAH.'); kp_public_page_hero('TIN TỨC','Thông tin & <em>cập nhật</em>','Theo dõi sự kiện, bản tải, giftcode và thông báo cộng đồng.','◉');
?>
<section class="lp-section lp-inner-content ls108-section" id="108-luong-son-bac" aria-labelledby="ls108-title">
<div class="lp-container"><article class="ls108-article">
<header class="ls108-hero">
<div class="ls108-intro"><span class="lp-section-kicker">SỰ KIỆN HẰNG TUẦN · NGHIỆN KPAH</span>
<h2 id="ls108-title">Truy bắt 108 Lương Sơn Bạc</h2>
<p>108 anh hùng Lương Sơn xuất hiện tại các bản đồ luyện cấp. Hãy tra bảng truy nã, tìm đúng mục tiêu và hạ boss để nhận Lượng, Lượng khóa, Xu cùng cơ hội sở hữu Ấn Hắc Thị.</p>
<a class="lp-inline-link" href="#ls108-guide">Hướng dẫn tham gia ↓</a></div>
<div class="ls108-emblem" aria-hidden="true"><strong>108</strong><span>BOSS LƯƠNG SƠN</span></div>
</header>
<div class="ls108-stats"><div><strong>19:00 – 00:00</strong><span>Chủ nhật → thứ Hai</span></div><div><strong>108 boss</strong><span>Cấp độ 40 – 80</span></div><div><strong>2%</strong><span>Cơ hội nhận Ấn Hắc Thị</span></div></div>
<div class="ls108-body">
<h3 id="ls108-guide">01. Thời gian và cơ chế sự kiện</h3>
<p>Sự kiện bắt đầu lúc <strong>19:00 Chủ nhật hằng tuần</strong> và kết thúc lúc <strong>00:00 thứ Hai</strong> theo giờ máy chủ, hoặc sớm hơn nếu toàn bộ 108 boss bị hạ. Boss xuất hiện tại các map luyện cấp hợp lệ trên toàn server, không tập trung ở Trường Giang. Boss chủ động tấn công người chơi từ cấp 40; sau khi bị tiêu diệt, boss không hồi sinh trong đợt sự kiện.</p>
<p>Trong thời gian truy bắt, chốt Lương Sơn tạm ngừng thu phí qua đường. Khi sự kiện kết thúc, hệ thống trở về chế độ chặn đường Trường Giang.</p>
<h3>02. Hướng dẫn săn boss</h3>
<ol class="ls108-steps">
<li><strong>Gặp NPC Gian hàng nông dân.</strong> Khi sự kiện mở, NPC có thêm mục truy bắt 108 Lương Sơn. Chọn <b>Bản truy bắt</b>.</li>
<li><strong>Chọn trang danh sách.</strong> Mỗi trang hiển thị tối đa 12 boss còn sống, cùng tên, cấp độ, bản đồ, khu vực, tọa độ và thưởng truy nã. Danh sách ưu tiên boss cấp cao.</li>
<li><strong>Di chuyển đến đúng map và khu.</strong> Đọc tọa độ X, Y trên bảng để tìm mục tiêu. Boss có thể di chuyển khi giao chiến, nên kiểm tra lại bảng nếu chưa tìm thấy.</li>
<li><strong>Hạ boss và nhận thưởng.</strong> Nhân vật tung đòn kết liễu nhận thưởng trực tiếp. Không cần quay về NPC để nhận thưởng. Kiểm tra thông báo trong game và hành trang sau khi chiến thắng.</li>
</ol>
<h3>03. Phần thưởng theo cấp boss</h3>
<p>Phần thưởng bên dưới tính cho <strong>mỗi boss</strong> bị hạ, không phải cho cả nhóm.</p>
<div class="ls108-table-wrap" tabindex="0" aria-label="Bảng phần thưởng boss Lương Sơn Bạc">
<table class="ls108-table"><thead><tr><th scope="col">Cấp boss</th><th scope="col">Số boss</th><th scope="col">Lượng</th><th scope="col">Lượng khóa</th><th scope="col">Xu</th></tr></thead><tbody>
<tr><th scope="row">40 – 49</th><td>44</td><td>50</td><td>50</td><td>100.000</td></tr>
<tr><th scope="row">50 – 59</th><td>28</td><td>100</td><td>100</td><td>150.000</td></tr>
<tr><th scope="row">60 – 69</th><td>18</td><td>200</td><td>200</td><td>250.000</td></tr>
<tr><th scope="row">70 – 75</th><td>12</td><td>300</td><td>300</td><td>400.000</td></tr>
<tr><th scope="row">76 – 80</th><td>6</td><td>500</td><td>500</td><td>700.000</td></tr>
</tbody><tfoot><tr><th scope="row">Tổng toàn sự kiện</th><td>108</td><td>15.200</td><td>15.200</td><td>22.100.000</td></tr></tfoot></table></div>
<p class="ls108-note">Tổng thưởng là tổng tài nguyên của tất cả 108 boss, không phải phần thưởng đảm bảo cho một người chơi. Lượng nhận từ sự kiện không tự mở khóa quyền giao dịch Lượng.</p>
<h3>04. Vật phẩm hiếm — Ấn Hắc Thị</h3>
<p>Mỗi lần hạ boss có <strong>2% cơ hội</strong> nhận thêm 1 Ấn Hắc Thị nếu hành trang còn chỗ hoặc nhân vật đã có vật phẩm này. Tỷ lệ áp dụng cho từng lần hạ boss, không có cơ chế bảo đảm rơi sau một số lượt nhất định trong sự kiện.</p>
<h3>05. Top truy bắt</h3>
<p>Tại NPC Gian hàng nông dân, chọn <strong>Top truy bắt</strong> để xem 10 nhân vật dẫn đầu trong đợt sự kiện. Bảng ghi nhận số boss đã hạ cùng tổng Lượng, Lượng khóa và Xu nhận được. Xếp hạng ưu tiên số boss tiêu diệt, sau đó đến tổng Lượng khóa; nếu vẫn bằng nhau thì xếp theo tên nhân vật. Bảng không có phần thưởng xếp hạng riêng được công bố.</p>
<h3>06. Bí quyết tham gia</h3>
<p>Chuẩn bị trang bị, thuốc hồi phục và chỗ trống trong hành trang trước 19:00. Ưu tiên boss phù hợp với sức mạnh nhân vật, phối hợp cùng đồng đội khi cần và kiểm tra lại danh sách boss còn sống trước khi di chuyển. Phần thưởng thuộc về nhân vật kết liễu boss, không mặc định chia đều cho tổ đội.</p>
<div class="ls108-note"><strong>Lưu ý:</strong> Bảng truy bắt và Top truy bắt được cập nhật trong game. Trang này là hướng dẫn sự kiện, không phải bảng theo dõi boss trực tiếp.</div>
</div></article></div></section>
<section class="lp-section lp-inner-content"><div class="lp-container"><div class="lp-content-heading"><div><span class="lp-section-kicker">CẬP NHẬT HIỆN TẠI</span><h2>Thông tin cho người chơi</h2></div><a class="lp-inline-link" href="/cong-dong">Theo dõi nhóm Zalo ↗</a></div><div class="lp-news-grid"><?php foreach($items as $item):?><article class="lp-news-card tone-<?=kp_e($item[0])?>" data-landing-reveal><div class="lp-news-art" aria-hidden="true"><img src="<?=kp_e($item[0]==='violet'?'/assets/img/auth-register-adventure.webp':($item[0]==='cyan'?'/assets/img/fantasy-world.webp':'/assets/img/treasure-chest-fantasy.webp'))?>" class="<?= $item[0]==='cyan'?'':'lp-news-character' ?>" width="400" height="190" alt="" loading="lazy" decoding="async"></div><div class="lp-news-copy"><span><?=kp_e($item[1])?></span><h3><?=kp_e($item[2])?></h3><p><?=kp_e($item[3])?></p><a href="<?=kp_e($item[4])?>">Xem thông tin <b>→</b></a></div></article><?php endforeach;?></div></div></section>
<?php kp_public_page_end(); ?>
