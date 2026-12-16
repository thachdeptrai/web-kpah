<?php
require __DIR__.'/../includes/bootstrap.php'; require_once __DIR__.'/../includes/game_downloads.php'; require_once __DIR__.'/../includes/giftcodes.php'; require_once __DIR__.'/../includes/public_landing.php';
kp_send_security_headers(true); header('Content-Type: text/html; charset=utf-8'); $codes=[]; try{$codes=kp_giftcode_public_list(kp_db(),6);}catch(Throwable $e){kp_log('không tải được tin giftcode',$e);} $catalog=kp_game_download_catalog(); $ready=0; foreach($catalog as $release){if(!empty($release['enabled']))$ready++;}
$items=[['violet','CỘNG ĐỒNG','Thông báo trong nhóm Zalo','Theo dõi nhóm để xem thông báo và trao đổi với người chơi.','/cong-dong'],['cyan','BẢN TẢI',$ready>0?$ready.' nền tảng đang mở tải':'Chưa có bản tải','Xem bản cài đặt dành cho Android, Windows, Java và iOS.','/tai-game'],['rose','GIFTCODE',$codes?count($codes).' giftcode công khai':'Chưa có giftcode công khai',$codes?'Xem phần thưởng, số lượt còn lại và sao chép mã.':'Kiểm tra lại danh sách khi có thông báo phát mã.','/giftcode']];
kp_public_page_start('Tin tức','news','Tin nổi bật và cập nhật mới nhất từ NGHIỆN KPAH.'); kp_public_page_hero('TIN TỨC','Thông tin & <em>cập nhật</em>','Theo dõi sự kiện, Shop Combo, bản tải, giftcode và thông báo cộng đồng.','◉');
?>
<section class="lp-section lp-inner-content ls108-section kp-pinned-section" id="shop-combo" aria-labelledby="pinned-shop-title">
<div class="lp-container"><article class="ls108-article kp-pinned-article">
<header class="ls108-hero kp-pinned-hero">
<div class="ls108-intro"><span class="lp-section-kicker kp-pinned-kicker">GHIM ĐẦU TRANG · SHOP COMBO GIÁ RẺ · NGHIỆN KPAH</span>
<h2 id="pinned-shop-title">Ra mắt Shop Combo giá rẻ — Đồ gắn sẵn chỉ số, gửi thẳng Hòm thư</h2>
<p>Chào anh em NGHIỆN KPAH! Hệ thống <strong>Shop Combo giá rẻ</strong> chính thức mở bán ngay trên website: mua trực tiếp bằng <strong>Ví VNĐ</strong> tài khoản chính, ưu đãi giảm giá <strong>% OFF</strong> công khai từng gói và nhận toàn bộ vật phẩm ngay trong <strong>Hòm thư nhân vật (/thu)</strong> mà không cần thoát game.</p>
<div class="kp-pinned-actions"><a class="lp-inline-link" href="/shop-combo">Mở Shop Combo ngay ↗</a><a class="lp-inline-link" href="#pinned-shop-body">Xem hướng dẫn chi tiết ↓</a></div></div>
<div class="ls108-emblem kp-pinned-emblem" aria-hidden="true"><strong>GHIM</strong><span>SHOP COMBO</span></div>
</header>
<div class="ls108-stats kp-pinned-stats"><div><strong>Giảm giá % OFF</strong><span>Hiển thị rõ giá gốc &amp; mức tiết kiệm</span></div><div><strong>Đồ gắn sẵn chỉ số</strong><span>Trang bị · Vật phẩm · Ngọc · Xu/Lượng</span></div><div><strong>Nhận qua /thu</strong><span>Không cần thoát game · Thư không hết hạn</span></div></div>
<div class="ls108-body" id="pinned-shop-body">
<h3>01. Trong mỗi gói Shop Combo có gì?</h3>
<ul class="ls108-steps">
<li><strong>Minh bạch toàn bộ vật phẩm &amp; hình ảnh:</strong> Mỗi gói hiển thị đầy đủ hình ảnh vật phẩm, số lượng, trạng thái khóa/mở, hạn dùng cùng toàn bộ <strong>dòng chỉ số gắn sẵn</strong> trước khi anh em quyết định mua.</li>
<li><strong>Đa dạng loại quà chuẩn hòm thư game:</strong> Hỗ trợ trang bị gắn sẵn option tùy chỉnh, vật phẩm (Potion), Ngọc cùng Xu, Lượng và Lượng khóa đi kèm.</li>
<li><strong>Ưu đãi % OFF &amp; giới hạn lượt mua công bằng:</strong> Các gói giảm giá đều công khai giá gốc, phần trăm giảm và số lượt tối đa mỗi tài khoản (nếu có giới hạn).</li>
</ul>

<h3>02. Cách mua combo &amp; nhận quà trong game</h3>
<ol class="ls108-steps">
<li>Đăng nhập tài khoản web và chuẩn bị số dư trong <a href="/vi-vnd">Ví VNĐ</a> (có thể nạp nhanh qua <a href="/nap-ngan-hang">VietQR ngân hàng</a> hoặc <a href="/nap-the">thẻ cào</a>).</li>
<li>Truy cập <a href="/shop-combo">Shop Combo giá rẻ</a>, xem kỹ chi tiết từng vật phẩm &amp; chỉ số trong gói, chọn đúng <strong>nhân vật nhận quà</strong> rồi bấm xác nhận mua.</li>
<li>Hệ thống trừ trực tiếp số dư Ví VNĐ và gửi quà ngay vào <strong>Hòm thư nhân vật</strong> (có thể kiểm tra ngay trên web tại <a href="/hom-thu">Hòm thư nhân vật</a>).</li>
<li>Vào game gõ lệnh <strong>/thu</strong> (hoặc mở <b>Bản thân → Khác → Hòm thư</b>) để nhận đồ và tiền tệ trực tiếp vào hành trang ngay cả khi đang online.</li>
</ol>

<div class="ls108-note"><strong>Cập nhật tiện ích Ví VNĐ:</strong> Tính năng <a href="/vi-vnd">Đổi VNĐ lấy Lượng mở / Lượng khóa</a> hiện cũng đã chuyển sang gửi thẳng vào <strong>Hòm thư nhân vật (/thu)</strong>, giúp anh em đổi Lượng nhận ngay trong game mà <strong>không cần thoát game</strong>. Thư quà mua bằng VNĐ có thời hạn <strong>vĩnh viễn</strong> cho tới khi anh em bấm nhận.</div>
</div></article></div></section>
<section class="lp-section lp-inner-content ls108-section" id="thong-bao-cap-nhat" aria-labelledby="pinned-update-title">
<div class="lp-container"><article class="ls108-article">
<header class="ls108-hero">
<div class="ls108-intro"><span class="lp-section-kicker">THÔNG BÁO QUAN TRỌNG · NGHIỆN KPAH</span>
<h2 id="pinned-update-title">Cập nhật hệ thống bảo vệ, giao diện, sự kiện &amp; chính sách Mod</h2>
<p>Chào toàn thể anh em NGHIỆN KPAH. Để sân chơi ngày càng ổn định, mượt mà và công bằng hơn cho tất cả mọi người, máy chủ triển khai đợt nâng cấp toàn diện về hệ thống bảo vệ, giao diện, sửa lỗi hiển thị trên bản Mod mới, sự kiện Noel cùng quy định rõ ràng giữa Mod mới và Mod cũ.</p>
<div class="kp-pinned-actions"><a class="lp-inline-link" href="#pinned-update-body">Đọc chi tiết thông báo ↓</a><a class="lp-inline-link" href="/tai-game">Tải bản chính thức ↗</a></div></div>
<div class="ls108-emblem" aria-hidden="true"><strong>MOD</strong><span>THÔNG BÁO</span></div>
</header>
<div class="ls108-stats kp-pinned-stats"><div><strong>Bảo vệ sân chơi</strong><span>Kiểm tra bản sạch &amp; Anti-VPN</span></div><div><strong>Giao diện &amp; Sự kiện</strong><span>Cây Thông Noel &amp; 3 Thú Cưỡi Mới</span></div><div><strong>Chính sách Mod</strong><span>Mod mới cập nhật liên tục · Mod cũ giữ nguyên</span></div></div>
<div class="ls108-body" id="pinned-update-body">
<h3>01. Nâng cấp hệ thống bảo vệ sân chơi công bằng</h3>
<ul class="ls108-steps">
<li><strong>Kiểm tra bản game nguyên bản (Chống cài cắm chức năng lạ):</strong> Hệ thống sẽ tự động kiểm tra để đảm bảo bản game anh em đang chơi là bản sạch, nguyên gốc từ NGHIỆN KPAH, không bị gắn thêm tiện ích ngoài luồng hay can thiệp trái phép vào trò chơi. Mục đích duy nhất là giữ công bằng tuyệt đối cho anh em cày cuốc chân chính.</li>
<li><strong>Lọc kết nối mạng ảo (Anti-VPN / Proxy):</strong> Giúp ngăn chặn tình trạng lợi dụng phần mềm đổi địa chỉ mạng ảo để lách giới hạn tài khoản, kéo hàng loạt tài khoản phá game, gây nghẽn mạng hoặc tấn công làm giật lag máy chủ. Nhờ đó đường truyền ổn định hơn và vào game mượt hơn cho toàn bộ người chơi.</li>
</ul>
<div class="ls108-note"><strong>Lưu ý kết nối:</strong> Anh em đang bật các ứng dụng đổi mạng / mạng ảo (VPN, Proxy, 1.1.1.1...) nếu thấy không vào được game thì chỉ cần <strong>tắt đi rồi vào lại bằng WiFi / 4G bình thường</strong>. Anh em ở nước ngoài dùng mạng thật vẫn chơi hoàn toàn bình thường.</div>

<h3>02. Cảnh báo nghiêm khắc: Mod lạ — Tool — Crack Mod</h3>
<div class="ls108-note kp-pinned-warn">
<ul class="ls108-steps">
<li><strong>Tuyệt đối KHÔNG dùng bản Mod lạ</strong> trôi nổi ngoài nguồn chính thức tại <a href="/tai-game">nghienkpah.io.vn</a> — vừa dễ bị khóa tài khoản, vừa có nguy cơ bị kẻ gian đánh cắp mật khẩu hoặc đồ đạc.</li>
<li><strong>Nghiêm cấm sử dụng Tool ngoài luồng</strong> can thiệp vào quá trình chơi game.</li>
<li><strong>Nghiêm cấm hành vi chỉnh sửa, bẻ khóa (crack) bản Mod:</strong> Mọi hành vi cố tình mổ xẻ, sửa tệp hay sử dụng bản đã bị can thiệp sẽ bị hệ thống tự động phát hiện và xử lý khóa tài khoản nghiêm khắc (không hỗ trợ khiếu nại mở khóa).</li>
</ul>
</div>

<h3>03. Nâng cấp giao diện tổng thể, sửa lỗi hiển thị &amp; Sự kiện mới</h3>
<ul class="ls108-steps">
<li><strong>Nâng cấp giao diện tổng thể:</strong> Làm mới diện mạo tổng thể, thay logo màn hình đăng nhập mới, tối ưu hiển thị gọn gàng và mượt mà hơn khi trải nghiệm.</li>
<li><strong>Khắc phục các lỗi hiển thị &amp; thao tác trên Mod mới:</strong> Sửa lỗi đè ô trang bị giữa chổi và thú cưỡi (trả lại đúng vị trí xem thông tin thú cưỡi), sửa lỗi mất viền trắng khi chọn vật phẩm trong hành trang, sửa lỗi bị nhảy vị trí về khu vực chuyển tab khi sử dụng vật phẩm, đồng thời khôi phục lại kiểu chữ truyền thống sắc nét, dễ đọc và quen mắt.</li>
<li><strong>Sự kiện Trang trí Cây Thông Noel:</strong> Mở 2 mốc <b>Trang trí thường</b> và <b>Trang trí cao cấp</b>. Anh em thu thập <strong>Quả Châu</strong> khi đánh quái và <strong>Hoa Tuyết</strong> khi săn <strong>Thủ Lĩnh</strong> hoặc hoàn thành vận tiêu để nhận nhiều phần thưởng giá trị: EXP lớn, Lượng không khóa, Phi Phong, Xa Tiêu Lệnh, Hộ Vệ Lệnh, Ngọc Rồng, Dơi 20% tấn công, thời trang Noel...</li>
<li><strong>Bổ sung 3 thú cưỡi mới:</strong> <strong>Đại Bạch Thử</strong>, <strong>Phượng Hoàng Đa Sắc</strong> và <strong>Đại Bàng Đa Sắc</strong> (hỗ trợ nâng cấp và cho ăn đầy đủ).</li>
</ul>

<h3>04. Quy định giữa Mod mới &amp; Mod cũ</h3>
<ul class="ls108-steps">
<li><strong>Mod mới (Bản chính thức — Khuyên dùng):</strong> Được cập nhật liên tục (sửa lỗi hiển thị, tối ưu độ mượt, bổ sung tính năng và thông báo cập nhật thuận tiện). Anh em nên dùng bản mới để có trải nghiệm tốt nhất.</li>
<li><strong>Mod cũ:</strong> <strong>Không sửa các lỗi hiển thị mới</strong>, chỉ giữ nguyên để đảm bảo các chức năng cũ cho anh em đã quen tay. <strong>Không cập nhật thêm cho Mod cũ</strong> (trừ khi nào quản trị viên muốn cập nhật thêm).</li>
<li><strong>Về các phiên bản cũ đang sử dụng:</strong> Anh em vẫn có thể tiếp tục dùng phiên bản cũ để vào game bình thường <strong>cho đến khi có đợt bắt buộc phải nâng phiên bản</strong>. Khi bắt buộc nâng lên bản mới, hệ thống sẽ <strong>gửi thông báo trực tiếp ngay trong bản Mod cũ</strong> để anh em biết và tải bản mới kịp thời.</li>
</ul>
<div class="ls108-note kp-pinned-sign"><strong>— Đội ngũ IT 1 người thân gửi ae NGHIỆN KPAH —</strong><br>Tải bản chính thức tại <a href="/tai-game">trang Tải game</a> và theo dõi thêm thông báo tại <a href="/cong-dong">nhóm cộng đồng</a>. Chúc anh em chơi game vui vẻ và đón sự kiện thật rực rỡ!</div>
</div></article></div></section>
<section class="lp-section lp-inner-content ls108-section" id="108-luong-son-bac" aria-labelledby="ls108-title">
<div class="lp-container"><article class="ls108-article">
<header class="ls108-hero">
<div class="ls108-intro"><span class="lp-section-kicker">SỰ KIỆN HẰNG TUẦN · NGHIỆN KPAH</span>
<h2 id="ls108-title">Truy bắt 108 Lương Sơn Bạc</h2>
<p>108 anh hùng Lương Sơn xuất hiện tại các bản đồ luyện cấp. Hãy tra bảng truy nã, tìm đúng mục tiêu và hạ bot để nhận Lượng, Lượng khóa, Xu cùng cơ hội sở hữu Ấn Hắc Thị.</p>
<a class="lp-inline-link" href="#ls108-guide">Hướng dẫn tham gia ↓</a></div>
<div class="ls108-emblem" aria-hidden="true"><strong>108</strong><span>BOT LƯƠNG SƠN</span></div>
</header>
<div class="ls108-stats"><div><strong>19:00 – 00:00</strong><span>Chủ nhật → thứ Hai</span></div><div><strong>108 bot</strong><span>Cấp độ 40 – 80</span></div><div><strong>Ấn Hắc Thị</strong><span>Có tỷ lệ rơi khi hạ bot</span></div></div>
<div class="ls108-body">
<h3 id="ls108-guide">01. Thời gian và cơ chế sự kiện</h3>
<p>Sự kiện bắt đầu lúc <strong>19:00 Chủ nhật hằng tuần</strong> và kết thúc lúc <strong>00:00 thứ Hai</strong> theo giờ máy chủ, hoặc sớm hơn nếu toàn bộ 108 bot bị hạ. Bot xuất hiện tại các map luyện cấp hợp lệ trên toàn server, không tập trung ở Trường Giang. Bot chủ động tấn công người chơi từ cấp 40; sau khi bị tiêu diệt, bot không hồi sinh trong đợt sự kiện.</p>
<p>Trong thời gian truy bắt, chốt Lương Sơn tạm ngừng thu phí qua đường. Khi sự kiện kết thúc, hệ thống trở về chế độ chặn đường Trường Giang.</p>
<h3>02. Hướng dẫn săn bot</h3>
<ol class="ls108-steps">
<li><strong>Gặp NPC Gian hàng nông dân.</strong> Khi sự kiện mở, NPC có thêm mục truy bắt 108 Lương Sơn. Chọn <b>Bản truy bắt</b>.</li>
<li><strong>Chọn trang danh sách.</strong> Mỗi trang hiển thị tối đa 12 bot còn sống, cùng tên, cấp độ, bản đồ, khu vực, tọa độ và thưởng truy nã. Danh sách ưu tiên bot cấp cao.</li>
<li><strong>Di chuyển đến đúng map và khu.</strong> Đọc tọa độ X, Y trên bảng để tìm mục tiêu. Bot có thể di chuyển khi giao chiến, nên kiểm tra lại bảng nếu chưa tìm thấy.</li>
<li><strong>Hạ bot và nhận thưởng.</strong> Nhân vật tung đòn kết liễu nhận thưởng trực tiếp. Không cần quay về NPC để nhận thưởng. Kiểm tra thông báo trong game và hành trang sau khi chiến thắng.</li>
</ol>
<h3>03. Phần thưởng theo cấp bot</h3>
<p>Phần thưởng bên dưới tính cho <strong>mỗi bot</strong> bị hạ, không phải cho cả nhóm.</p>
<div class="ls108-table-wrap" tabindex="0" aria-label="Bảng phần thưởng bot Lương Sơn Bạc">
<table class="ls108-table"><thead><tr><th scope="col">Cấp bot</th><th scope="col">Số bot</th><th scope="col">Lượng</th><th scope="col">Lượng khóa</th><th scope="col">Xu</th></tr></thead><tbody>
<tr><th scope="row">40 – 49</th><td>44</td><td>10</td><td>10</td><td>100.000</td></tr>
<tr><th scope="row">50 – 59</th><td>28</td><td>20</td><td>20</td><td>150.000</td></tr>
<tr><th scope="row">60 – 69</th><td>18</td><td>40</td><td>40</td><td>250.000</td></tr>
<tr><th scope="row">70 – 75</th><td>12</td><td>60</td><td>60</td><td>400.000</td></tr>
<tr><th scope="row">76 – 80</th><td>6</td><td>100</td><td>100</td><td>700.000</td></tr>
</tbody><tfoot><tr><th scope="row">Tổng toàn sự kiện</th><td>108</td><td>3.040</td><td>3.040</td><td>22.100.000</td></tr></tfoot></table></div>
<p class="ls108-note">Tổng thưởng là tổng tài nguyên của tất cả 108 bot, không phải phần thưởng đảm bảo cho một người chơi. Lượng nhận từ sự kiện không tự mở khóa quyền giao dịch Lượng.</p>
<h3>04. Vật phẩm hiếm — Ấn Hắc Thị</h3>
<p>Mỗi lần hạ bot có tỷ lệ rơi thêm 1 <strong>Ấn Hắc Thị</strong> nếu hành trang còn chỗ hoặc nhân vật đã có vật phẩm này. Vật phẩm không rơi chắc chắn sau mỗi lần hạ bot.</p>
<h3>05. Top truy bắt</h3>
<p>Tại NPC Gian hàng nông dân, chọn <strong>Top truy bắt</strong> để xem 10 nhân vật dẫn đầu trong đợt sự kiện. Bảng ghi nhận số bot đã hạ cùng tổng Lượng, Lượng khóa và Xu nhận được. Xếp hạng ưu tiên số bot tiêu diệt, sau đó đến tổng Lượng khóa; nếu vẫn bằng nhau thì xếp theo tên nhân vật. Bảng không có phần thưởng xếp hạng riêng được công bố.</p>
<h3>06. Bí quyết tham gia</h3>
<p>Chuẩn bị trang bị, thuốc hồi phục và chỗ trống trong hành trang trước 19:00. Ưu tiên bot phù hợp với sức mạnh nhân vật, phối hợp cùng đồng đội khi cần và kiểm tra lại danh sách bot còn sống trước khi di chuyển. Phần thưởng thuộc về nhân vật kết liễu bot, không mặc định chia đều cho tổ đội.</p>
<div class="ls108-note"><strong>Lưu ý:</strong> Bảng truy bắt và Top truy bắt được cập nhật trong game. Trang này là hướng dẫn sự kiện, không phải bảng theo dõi bot trực tiếp.</div>
</div></article></div></section>
<section class="lp-section lp-inner-content"><div class="lp-container"><div class="lp-content-heading"><div><span class="lp-section-kicker">CẬP NHẬT HIỆN TẠI</span><h2>Thông tin cho người chơi</h2></div><a class="lp-inline-link" href="/cong-dong">Theo dõi nhóm Zalo ↗</a></div><div class="lp-news-grid"><?php foreach($items as $item):?><article class="lp-news-card tone-<?=kp_e($item[0])?>" data-landing-reveal><div class="lp-news-art" aria-hidden="true"><img src="<?=kp_e($item[0]==='violet'?'/assets/img/auth-register-adventure.webp':($item[0]==='cyan'?'/assets/img/fantasy-world.webp':'/assets/img/treasure-chest-fantasy.webp'))?>" class="<?= $item[0]==='cyan'?'':'lp-news-character' ?>" width="400" height="190" alt="" loading="lazy" decoding="async"></div><div class="lp-news-copy"><span><?=kp_e($item[1])?></span><h3><?=kp_e($item[2])?></h3><p><?=kp_e($item[3])?></p><a href="<?=kp_e($item[4])?>">Xem thông tin <b>→</b></a></div></article><?php endforeach;?></div></div></section>
<?php kp_public_page_end(); ?>
