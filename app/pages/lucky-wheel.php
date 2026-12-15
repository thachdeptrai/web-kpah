<?php
/**
 * Lucky Wheel ("Vòng Quay May Mắn") — /vong-quay
 * Accessible both to guests (public preview of prizes, odds, 3 switchable UIs, & Hall of Fame)
 * and to logged-in players (live Point balance, character selector, x1/x10 spins -> kpah_mail).
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/lucky_wheel.php';

$isLoggedIn = false;
$user = null;
$userId = (int) ($_SESSION['kp_user_id'] ?? 0);
$lastSeen = (int) ($_SESSION['kp_user_last_seen'] ?? 0);
if ($userId > 0 && $lastSeen > 0 && (time() - $lastSeen) <= 1800) {
    try {
        $st = kp_db()->prepare('SELECT id, userid, username, email, phone, regdate, ban FROM team_user WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && (int) $row['ban'] === 0) {
            $user = $row;
            $isLoggedIn = true;
            $_SESSION['kp_user_last_seen'] = time();
        }
    } catch (Throwable $e) {
        kp_log('lucky wheel session check failed', $e);
    }
}

$unavailable = false;
$config = [
    'is_active' => 0, 'cost_x1' => 10, 'cost_x10' => 90,
    'miss_bp' => 8000, 'gray_bp' => 1000, 'green_bp' => 500,
    'purple_bp' => 300, 'gold_bp' => 150, 'red_bp' => 50,
];
$odds = ['miss_percent' => 80, 'prizes' => []];
$chars = [];
$pointBalance = 0;
$unclaimedCount = 0;
$pityCount = 0;
$pityTarget = KP_WHEEL_PITY_THRESHOLD;
$hallOfFame = [];
$myHistory = [];

try {
    $db = kp_db();
    $config = kp_wheel_get_config($db);
    $prizes = kp_wheel_list_prizes($db, true);
    $odds = kp_wheel_compute_odds($config, $prizes);
    $hallOfFame = kp_wheel_hall_of_fame($db, 16);

    if ($isLoggedIn) {
        $chars = kp_mailbox_user_characters($db, (int) $user['id']);
        try {
            $stPt = $db->prepare(kp_points_sql('SELECT balance FROM kp_points_wallet WHERE user_id = ? LIMIT 1'));
            $stPt->execute([(int) $user['id']]);
            $pointBalance = (int) ($stPt->fetchColumn() ?: 0);
        } catch (Throwable $ptErr) {
            kp_log('lucky wheel point balance check failed', $ptErr);
        }
        try {
            $mailCounts = kp_mailbox_account_counts($db, (int) $user['id']);
            $unclaimedCount = (int) ($mailCounts['unclaimed'] ?? 0);
        } catch (Throwable $mailErr) {
            kp_log('lucky wheel mail badge skipped', $mailErr);
        }
        try {
            $pityInfo = kp_wheel_user_pity($db, (int) $user['id']);
            $pityCount = (int) ($pityInfo['pity_count'] ?? 0);
            $pityTarget = (int) ($pityInfo['pity_target'] ?? KP_WHEEL_PITY_THRESHOLD);
        } catch (Throwable $pityErr) {
            kp_log('lucky wheel pity check skipped', $pityErr);
        }
        $myHistory = kp_wheel_user_history($db, (int) $user['id'], 20);
    }
} catch (Throwable $e) {
    kp_log('lucky wheel page load failed', $e);
    $unavailable = true;
}

$rarities = kp_wheel_rarities();
$initialToken = bin2hex(random_bytes(16));

// Build client-safe prize list for the 3 UI renderers (Matrix, Radial Wheel, Gacha Strip)
$clientPrizes = [];
foreach ($odds['prizes'] as $p) {
    $rKey = (string) ($p['rarity'] ?? 'gray');
    $rMeta = $rarities[$rKey] ?? $rarities['gray'];
    $clientPrizes[] = [
        'id' => (int) $p['id'],
        'title' => (string) $p['title'],
        'rarity' => $rKey,
        'rarityLabel' => $rMeta['short'],
        'icon' => (string) ($p['icon_url'] ?? ''),
        'kind' => (string) ($p['reward_kind'] ?? ''),
        'percent' => (float) ($p['percent'] ?? 0),
        'microUnits' => (int) ($p['micro_units'] ?? 0),
        'inStock' => !empty($p['in_stock']),
        'stock' => $p['stock'] !== null ? (int) $p['stock'] : null,
    ];
}

$wheelPayload = [
    'loggedIn' => $isLoggedIn,
    'loginUrl' => '/dang-nhap',
    'endpoint' => '/api/lucky-wheel-spin',
    'csrf' => $isLoggedIn ? kp_csrf_token() : '',
    'requestToken' => $initialToken,
    'active' => (int) ($config['is_active'] ?? 0) === 1,
    'costX1' => (int) ($config['cost_x1'] ?? 10),
    'costX10' => (int) ($config['cost_x10'] ?? 90),
    'missPercent' => (float) ($odds['miss_percent'] ?? 80),
    'missUnits' => (int) ($odds['miss_units'] ?? 800000),
    'pityCount' => $pityCount,
    'pityTarget' => $pityTarget,
    'prizes' => $clientPrizes,
];

if ($isLoggedIn) {
    require_once __DIR__ . '/../includes/player_portal.php';
    kp_player_head('Vòng quay may mắn', 'wheel', $user);
} else {
    require_once __DIR__ . '/../includes/public_landing.php';
    kp_send_security_headers(true);
    header('Content-Type: text/html; charset=utf-8');
    kp_public_page_start('Vòng quay may mắn', 'wheel', 'Vòng quay may mắn NGHIỆN KPAH — dùng Point tích lũy săn vật phẩm hiếm 5 bậc màu, nhận quà trực tiếp qua Hòm thư game.');
}
?>

<div class="<?= $isLoggedIn ? 'mw-wheel-portal-wrap' : 'lp-container mw-wheel-public-wrap' ?>">
    <section class="mw-wheel-hero">
        <div class="mw-wheel-hero-copy">
            <span class="mw-eyebrow"><i></i> VÒNG QUAY KHO BÁU · 5 BẬC ĐỘ HIẾM</span>
            <h1>Vòng Quay <em>May Mắn</em></h1>
            <p>Sử dụng <b>Point tích lũy</b> để thử vận may với 5 bậc viền hiếm <span class="mw-inline-tier mw-t-gray">Xám</span> · <span class="mw-inline-tier mw-t-green">Xanh lục</span> · <span class="mw-inline-tier mw-t-purple">Tím</span> · <span class="mw-inline-tier mw-t-gold">Vàng</span> · <span class="mw-inline-tier mw-t-red">Đỏ</span>. Quà trúng chuyển thẳng vào <b>Hòm thư</b> kể cả khi nhân vật đang offline!</p>
        </div>

        <div class="mw-wheel-wallet-box">
            <?php if ($isLoggedIn): ?>
                <div class="mw-balance-pill">
                    <span>Point hiện có</span>
                    <strong id="mw-point-balance"><?= number_format($pointBalance, 0, ',', '.') ?></strong>
                </div>
                <div class="mw-wallet-links">
                    <a href="/hom-thu" class="mw-mailbox-pill">Hòm thư <b id="mw-mail-badge"><?= $unclaimedCount ?></b></a>
                    <a href="/nap" class="mw-topup-pill">Tích thêm Point ↗</a>
                </div>
            <?php else: ?>
                <div class="mw-guest-cta">
                    <span>Bạn đang xem chế độ khách</span>
                    <a href="/dang-nhap" class="mw-btn-primary">Đăng nhập để quay ngay ↗</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($unavailable): ?>
        <div class="uc-alert" role="alert">Không thể kết nối dữ liệu Vòng quay lúc này. Vui lòng tải lại trang sau ít phút.</div>
    <?php else: ?>

    <!-- Top Control Bar: Character selector + 3-UI Switcher + Odds modal trigger -->
    <section class="mw-control-bar" aria-label="Tùy chọn bàn quay">
        <div class="mw-char-select-wrap">
            <label for="mw-char-select">Nhân vật nhận quà:</label>
            <?php if (!$isLoggedIn): ?>
                <a href="/dang-nhap" class="mw-char-login-link">Đăng nhập để chọn nhân vật ↗</a>
            <?php elseif (!$chars): ?>
                <span class="mw-char-empty">Chưa có nhân vật (vào game tạo nhân vật trước)</span>
            <?php else: ?>
                <select id="mw-char-select" class="mw-select">
                    <?php foreach ($chars as $c): ?>
                        <option value="<?= (int) $c['id'] ?>"><?= kp_e((string) $c['charname']) ?> (Lv.<?= (int) $c['lv'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </div>

        <div class="mw-mode-switcher" role="tablist" aria-label="Chọn giao diện bàn quay">
            <button type="button" role="tab" aria-selected="true" class="mw-mode-btn is-active" data-wheel-mode="matrix">
                <span aria-hidden="true">⊞</span> Bàn Ma Trận RPG
            </button>
            <button type="button" role="tab" aria-selected="false" class="mw-mode-btn" data-wheel-mode="circle">
                <span aria-hidden="true">🎡</span> Bánh Xe Tròn
            </button>
            <button type="button" role="tab" aria-selected="false" class="mw-mode-btn" data-wheel-mode="strip">
                <span aria-hidden="true">🎰</span> Dải Trượt Gacha
            </button>
        </div>

        <div class="mw-control-actions">
            <button type="button" class="mw-btn-sound is-on" id="mw-sound-toggle" aria-pressed="true" title="Bật hoặc tắt âm thanh Vòng quay">
                <span class="mw-sound-icon" id="mw-sound-icon" aria-hidden="true">🔊</span>
                <span id="mw-sound-label">Âm thanh: BẬT</span>
            </button>
            <label class="mw-fast-toggle">
                <input type="checkbox" id="mw-skip-anim">
                <span>Bỏ qua hiệu ứng</span>
            </label>
            <button type="button" class="mw-btn-odds" id="mw-open-odds">Tỉ lệ % công khai</button>
        </div>
    </section>

    <!-- Main Wheel Stage Wrapper (Double-Bezel Architecture) -->
    <section class="mw-stage-shell" aria-label="Sân khấu Vòng quay may mắn">
        <div class="mw-stage-core">
            <?php if ((int) ($config['is_active'] ?? 0) !== 1): ?>
                <div class="mw-paused-banner">Vòng quay đang tạm bảo trì hoặc cập nhật phần thưởng mới. Bạn vẫn có thể xem trước danh sách giải bên dưới!</div>
            <?php endif; ?>

            <?php if (!$clientPrizes): ?>
                <div class="mw-empty-wheel">
                    <strong>Vòng quay đang được Admin chuẩn bị giải thưởng</strong>
                    <p>Quản trị viên chưa mở ô phần thưởng nào cho đợt này. Hãy quay lại sau ít phút nhé!</p>
                </div>
            <?php else: ?>
                <!-- UI 1: RPG Square Matrix Board -->
                <div class="mw-stage-view is-active" data-wheel-stage="matrix">
                    <div class="mw-matrix-board" id="mw-matrix-board">
                        <!-- Populated & animated progressively by lucky-wheel.js with fallback list below -->
                    </div>
                </div>

                <!-- UI 2: Classic Radial Wheel -->
                <div class="mw-stage-view" data-wheel-stage="circle" hidden>
                    <div class="mw-circle-wrap">
                        <div class="mw-circle-pointer" aria-hidden="true">▼</div>
                        <canvas id="mw-circle-canvas" width="520" height="520" aria-label="Bánh xe quay thưởng"></canvas>
                        <button type="button" class="mw-circle-hub" data-spin-trigger="1" aria-label="Quay 1 lượt">QUAY</button>
                    </div>
                </div>

                <!-- UI 3: Horizontal Gacha Case Strip -->
                <div class="mw-stage-view" data-wheel-stage="strip" hidden>
                    <div class="mw-strip-shell">
                        <div class="mw-strip-laser" aria-hidden="true"></div>
                        <div class="mw-strip-viewport" id="mw-strip-viewport">
                            <div class="mw-strip-track" id="mw-strip-track"></div>
                        </div>
                    </div>
                </div>

                <!-- 150-Spin Guaranteed Gold/Red Pity Progress Bar (Real Spins Only) -->
                <?php
                $pityDisplay = min($pityTarget, max(0, $pityCount));
                $pityRemain = max(1, $pityTarget - $pityCount);
                ?>
                <div class="mw-pity-box<?= $isLoggedIn && $pityCount >= ($pityTarget - 10) ? ' is-near' : '' ?>" id="mw-pity-box" aria-label="Tiến độ bảo hiểm nổ hũ">
                    <div class="mw-pity-head">
                        <span class="mw-pity-title">★ BẢO HIỂM NỔ HŨ · ĐỦ <?= (int) $pityTarget ?> LƯỢT CHẮC CHẮN 100% VÀNG HOẶC ĐỎ</span>
                        <?php if ($isLoggedIn): ?>
                            <span class="mw-pity-counter"><strong id="mw-pity-count"><?= (int) $pityDisplay ?></strong> / <span id="mw-pity-target"><?= (int) $pityTarget ?></span> lượt</span>
                        <?php else: ?>
                            <span class="mw-pity-counter">Đăng nhập để tích lũy</span>
                        <?php endif; ?>
                    </div>
                    <progress class="mw-pity-progress" id="mw-pity-progress" value="<?= $isLoggedIn ? (int) $pityDisplay : 0 ?>" max="<?= (int) $pityTarget ?>" aria-label="Số lượt quay thật đã tích lũy"></progress>
                    <p class="mw-pity-sub" id="mw-pity-remain">
                        <?php if ($isLoggedIn): ?>
                            Còn <b><?= (int) $pityRemain ?></b> lượt quay thật nữa chắc chắn trúng vật phẩm <b>Vàng</b> hoặc <b>Đỏ</b> (chơi thử không tính; tự đặt lại về 0 khi trúng Vàng/Đỏ).
                        <?php else: ?>
                            Mỗi lượt quay thật bằng Point được cộng dồn vào mốc bảo hiểm <?= (int) $pityTarget ?> lượt — đạt mốc 100% nhận ngay vật phẩm <b>Vàng</b> hoặc <b>Đỏ</b>!
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Unified Spin Action Dock -->
                <div class="mw-spin-dock">
                    <button type="button" class="mw-spin-btn mw-spin-btn--x1" data-spin-trigger="1">
                        <span class="mw-spin-main">QUAY ×1 LƯỢT</span>
                        <small><?= number_format((int) $config['cost_x1'], 0, ',', '.') ?> Point</small>
                    </button>
                    <button type="button" class="mw-spin-btn mw-spin-btn--x10" data-spin-trigger="10">
                        <span class="mw-spin-main">QUAY NHANH ×10</span>
                        <small><?= number_format((int) $config['cost_x10'], 0, ',', '.') ?> Point</small>
                    </button>
                </div>
                <div class="mw-demo-dock" aria-label="Chế độ chơi thử miễn phí">
                    <span class="mw-demo-label">CHƠI THỬ GIẢI TRÍ · XEM HIỆU ỨNG NỔ HŨ · KHÔNG TỐN POINT &amp; KHÔNG NHẬN QUÀ</span>
                    <div class="mw-demo-actions">
                        <button type="button" class="mw-demo-btn" data-demo-trigger="1">
                            <span>Chơi thử ×1</span>
                            <small>Miễn phí</small>
                        </button>
                        <button type="button" class="mw-demo-btn mw-demo-btn--x10" data-demo-trigger="10">
                            <span>Chơi thử ×10</span>
                            <small>Miễn phí</small>
                        </button>
                    </div>
                </div>
                <p class="mw-status-line" id="mw-status-line" role="status" aria-live="polite">Chọn giao diện bàn quay bạn thích, nhấn Quay thật hoặc Chơi thử miễn phí.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- Prize Showcase Grid (No-JS fallback + full visual inspection of 5 rarity borders) -->
    <?php if ($clientPrizes): ?>
    <section class="mw-prize-showcase" aria-labelledby="mw-showcase-title">
        <div class="mw-sec-head">
            <div>
                <span class="mw-eyebrow">DANH MỤC PHẦN THƯỞNG</span>
                <h2 id="mw-showcase-title">Các vật phẩm <em>trên bàn quay</em></h2>
            </div>
            <span class="mw-odds-note">Ô Chúc may mắn lần sau: <b><?= number_format((float) $odds['miss_percent'], 2, ',', '.') ?>%</b></span>
        </div>
        <div class="mw-prize-grid">
            <?php foreach ($clientPrizes as $cp): ?>
            <article class="mw-prize-card mw-rarity-<?= kp_e($cp['rarity']) ?><?= !$cp['inStock'] ? ' is-out' : '' ?>">
                <div class="mw-prize-card-core">
                    <span class="mw-rarity-tag mw-rarity-tag--<?= kp_e($cp['rarity']) ?>"><?= kp_e($cp['rarityLabel']) ?></span>
                    <div class="mw-prize-icon">
                        <?php if ($cp['icon'] !== ''): ?>
                            <img src="<?= kp_e($cp['icon']) ?>" width="36" height="36" alt="" loading="lazy" decoding="async">
                        <?php else: ?>
                            <span class="mw-fallback-glyph">✦</span>
                        <?php endif; ?>
                    </div>
                    <strong class="mw-prize-name"><?= kp_e($cp['title']) ?></strong>
                    <small class="mw-prize-meta">
                        <?php if (!$cp['inStock']): ?>
                            ĐÃ HẾT QUÀ
                        <?php else: ?>
                            Tỉ lệ: <?= number_format($cp['percent'], 2, ',', '.') ?>%<?= $cp['stock'] !== null ? (' · Còn ' . $cp['stock']) : '' ?>
                        <?php endif; ?>
                    </small>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- Bottom Bento: Hall of Fame + Personal Spin History -->
    <section class="mw-bento-grid" aria-label="Bảng vinh danh và lịch sử quay">
        <article class="mw-bento-card">
            <header class="mw-bento-head">
                <div>
                    <span class="mw-eyebrow">TOÀN SERVER</span>
                    <h2>Bảng Vinh Danh <em>Nổ Hũ</em></h2>
                </div>
                <span class="mw-live-dot"><i></i> Vàng · Đỏ</span>
            </header>
            <div class="mw-fame-list" id="mw-fame-list">
                <?php if (!$hallOfFame): ?>
                    <p class="mw-muted-empty">Chưa có chiến binh nào nổ giải Sử thi (Vàng) / Thần thoại (Đỏ). Hãy là người đầu tiên!</p>
                <?php else: ?>
                    <?php foreach ($hallOfFame as $f):
                        $rk = (string) ($f['rarity'] ?? 'gold');
                        $rm = $rarities[$rk] ?? $rarities['gold'];
                    ?>
                    <div class="mw-fame-row mw-rarity-<?= kp_e($rk) ?>">
                        <span class="mw-fame-icon">
                            <?php if (!empty($f['icon_url'])): ?>
                                <img src="<?= kp_e((string) $f['icon_url']) ?>" width="26" height="26" alt="" loading="lazy">
                            <?php else: ?>✦<?php endif; ?>
                        </span>
                        <div class="mw-fame-copy">
                            <strong><?= kp_e((string) $f['char_name']) ?></strong> vừa trúng
                            <b class="mw-text-<?= kp_e($rk) ?>">[<?= kp_e($rm['short']) ?>] <?= kp_e((string) $f['prize_title']) ?></b>
                        </div>
                        <time><?= kp_e(date('d/m H:i', strtotime((string) $f['created_at']) ?: time())) ?></time>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </article>

        <article class="mw-bento-card">
            <header class="mw-bento-head">
                <div>
                    <span class="mw-eyebrow">CÁ NHÂN</span>
                    <h2>Lịch Sử <em>Quay Của Tôi</em></h2>
                </div>
                <?php if ($isLoggedIn): ?><a href="/hom-thu" class="mw-link-sm">Mở Hòm thư ↗</a><?php endif; ?>
            </header>
            <div class="mw-history-list" id="mw-history-list">
                <?php if (!$isLoggedIn): ?>
                    <p class="mw-muted-empty">Đăng nhập tài khoản để xem lịch sử các lượt quay và theo dõi quà trong Hòm thư.</p>
                <?php elseif (!$myHistory): ?>
                    <p class="mw-muted-empty">Bạn chưa thực hiện lượt quay nào.</p>
                <?php else: ?>
                    <?php foreach ($myHistory as $h):
                        $isWin = (int) $h['is_win'] === 1;
                        $rk = $isWin ? (string) $h['rarity'] : 'miss';
                    ?>
                    <div class="mw-history-row <?= $isWin ? ('is-win mw-rarity-' . kp_e($rk)) : 'is-miss' ?>">
                        <div>
                            <strong><?= kp_e((string) $h['prize_title']) ?></strong>
                            <small>NV: <?= kp_e((string) $h['char_name']) ?> · <?= kp_e((string) $h['created_at']) ?></small>
                        </div>
                        <span class="mw-history-tag"><?= $isWin ? 'Đã gửi Hòm thư' : 'Trượt' ?></span>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </article>
    </section>
    <?php endif; ?>
</div>

<!-- Result Modal -->
<div class="mw-modal" id="mw-result-modal" role="dialog" aria-modal="true" aria-labelledby="mw-result-title" hidden>
    <div class="mw-modal-backdrop" data-modal-close></div>
    <div class="mw-modal-card">
        <div class="mw-modal-core">
            <span class="mw-eyebrow" id="mw-result-kicker">KẾT QUẢ LƯỢT QUAY</span>
            <h3 id="mw-result-title">Kết quả Vòng Quay</h3>
            <div id="mw-result-grid" class="mw-result-grid"></div>
            <p class="mw-result-note" id="mw-result-note"></p>
            <div class="mw-modal-actions">
                <a href="/hom-thu" class="mw-btn-primary" id="mw-result-mail-link">Xem Hòm Thư Web ↗</a>
                <button type="button" class="mw-btn-ghost" data-modal-close>Đóng / Quay tiếp</button>
            </div>
        </div>
    </div>
</div>

<!-- Transparent Odds Modal -->
<div class="mw-modal" id="mw-odds-modal" role="dialog" aria-modal="true" aria-labelledby="mw-odds-title" hidden>
    <div class="mw-modal-backdrop" data-modal-close></div>
    <div class="mw-modal-card">
        <div class="mw-modal-core">
            <span class="mw-eyebrow">MINH BẠCH XÁC SUẤT</span>
            <h3 id="mw-odds-title">Cơ cấu tỉ lệ theo Bậc Màu</h3>
            <p class="mw-odds-desc">Mỗi bậc màu có quỹ % cố định do hệ thống cấu hình; các vật phẩm còn hàng cùng màu chia đều quỹ % của màu đó. Bậc màu chưa có vật phẩm sẽ hoàn trả tỉ lệ về ô Chúc may mắn lần sau. Ngoài ra, tích lũy đủ <b><?= (int) $pityTarget ?> lượt quay thật</b> chưa nổ Vàng/Đỏ sẽ kích hoạt <b>Bảo hiểm Nổ Hũ 100% trúng 1 vật phẩm Vàng hoặc Đỏ</b> (chia theo tỉ lệ giữa Vàng và Đỏ đang mở).</p>
            <ul class="mw-odds-list">
                <li><span>Chúc bạn may mắn lần sau</span><b><?= number_format((float) $odds['miss_percent'], 2, ',', '.') ?>%</b></li>
                <?php foreach ($rarities as $rKey => $rMeta):
                    $cfgBp = (int) ($config[$rMeta['bp_col']] ?? 0);
                ?>
                <li class="mw-text-<?= kp_e($rKey) ?>">
                    <span><?= kp_e($rMeta['label']) ?></span>
                    <b><?= number_format($cfgBp / 100, 2, ',', '.') ?>%</b>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="mw-modal-actions">
                <button type="button" class="mw-btn-primary" data-modal-close>Đã hiểu</button>
            </div>
        </div>
    </div>
</div>

<script id="mw-wheel-data" type="application/json"><?= json_encode($wheelPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="/assets/js/lucky-wheel.js?v=<?= (int) @filemtime(KP_ROOT . '/assets/js/lucky-wheel.js') ?>" defer></script>

<?php
if ($isLoggedIn) {
    kp_player_foot();
} else {
    kp_public_page_end();
}
