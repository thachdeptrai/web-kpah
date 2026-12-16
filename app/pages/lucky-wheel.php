<?php
/**
 * Lucky Wheel ("Vòng Quay May Mắn") — /vong-quay
 * Supports dual pools:
 *   - Vòng Vé Quay (`ticket`): uses Spin Tickets bought with VNĐ or gifted in events, with configurable Soft/Hard Red Pity.
 *   - Vòng Point (`point`): uses website Loyalty Points.
 * Accessible both to guests (public preview of prizes, odds, 3 switchable UIs, & Hall of Fame)
 * and to logged-in players (live Ticket/Point/VNĐ balances, Ticket Shop modal, character selector, x1/x10 spins -> kpah_mail).
 */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/lucky_wheel.php';

$isLoggedIn = false;
$user = null;
$userId = (int) ($_SESSION['kp_user_id'] ?? 0);
$lastSeen = (int) ($_SESSION['kp_user_last_seen'] ?? 0);
if ($userId > 0 && $lastSeen > 0 && (time() - $lastSeen) <= 1800) {
    try {
        $st = kp_db()->prepare('SELECT id, userid, username, email, phone, regdate, ban, vnd FROM team_user WHERE id = ? LIMIT 1');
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

$requestedTab = strtolower(trim((string) ($_GET['tab'] ?? '')));
$unavailable = false;
$activePool = ($requestedTab === 'ticket' || $requestedTab === 'point') ? $requestedTab : 'point';

$pointConfig = kp_wheel_default_config('point');
$ticketConfig = kp_wheel_default_config('ticket');
$ticketShop = kp_wheel_default_ticket_shop();
$config = $pointConfig;
$odds = ['miss_percent' => 80, 'miss_units' => 800000, 'prizes' => []];
$pointPrizeCount = 0;
$ticketPrizeCount = 0;

$chars = [];
$pointBalance = 0;
$ticketBalance = 0;
$vndBalance = $isLoggedIn ? max(0, (int) ($user['vnd'] ?? 0)) : 0;
$unclaimedCount = 0;
$pityCount = 0;
$pityTarget = KP_WHEEL_PITY_THRESHOLD;
$pityMode = 'gold_or_red';
$softPityStart = 0;
$softPityStepBp = 0;
$hallOfFame = [];
$myHistory = [];
$myTicketLedger = [];

try {
    $db = kp_db();
    $pointConfig = kp_wheel_get_config($db, false, 'point');
    $ticketConfig = kp_wheel_get_config($db, false, 'ticket');
    $ticketShop = kp_wheel_get_ticket_shop($db);

    $pointPrizes = kp_wheel_list_prizes($db, true, false, 'point');
    $ticketPrizes = kp_wheel_list_prizes($db, true, false, 'ticket');
    $pointPrizeCount = count($pointPrizes);
    $ticketPrizeCount = count($ticketPrizes);

    // Default to Ticket Wheel once Admin has enabled & populated it; otherwise smoothly land on Point Wheel.
    if ($requestedTab !== 'ticket' && $requestedTab !== 'point') {
        if ((int) ($ticketConfig['is_active'] ?? 0) === 1 && $ticketPrizeCount > 0) {
            $activePool = 'ticket';
        } else {
            $activePool = 'point';
        }
    }

    $config = $activePool === 'ticket' ? $ticketConfig : $pointConfig;
    $activePrizes = $activePool === 'ticket' ? $ticketPrizes : $pointPrizes;
    $odds = kp_wheel_compute_odds($config, $activePrizes);
    $hallOfFame = kp_wheel_hall_of_fame($db, 16);

    $pityMode = (string) ($config['pity_mode'] ?? ($activePool === 'ticket' ? 'red_only' : 'gold_or_red'));
    $pityTarget = (int) ($config['pity_target'] ?? ($activePool === 'ticket' ? 60 : KP_WHEEL_PITY_THRESHOLD));
    $softPityStart = (int) ($config['soft_pity_start'] ?? 0);
    $softPityStepBp = (int) ($config['soft_pity_step_bp'] ?? 0);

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
            $ticketBalance = kp_wheel_ticket_balance($db, (int) $user['id']);
            $myTicketLedger = kp_wheel_ticket_ledger_for_user($db, (int) $user['id'], 12);
        } catch (Throwable $tkErr) {
            kp_log('lucky wheel ticket balance check failed', $tkErr);
        }
        try {
            $mailCounts = kp_mailbox_account_counts($db, (int) $user['id']);
            $unclaimedCount = (int) ($mailCounts['unclaimed'] ?? 0);
        } catch (Throwable $mailErr) {
            kp_log('lucky wheel mail badge skipped', $mailErr);
        }
        try {
            $pityInfo = kp_wheel_user_pity($db, (int) $user['id'], $activePool);
            $pityCount = (int) ($pityInfo['pity_count'] ?? 0);
            $pityTarget = (int) ($pityInfo['pity_target'] ?? $pityTarget);
            $pityMode = (string) ($pityInfo['pity_mode'] ?? $pityMode);
            $softPityStart = (int) ($pityInfo['soft_pity_start'] ?? $softPityStart);
            $softPityStepBp = (int) ($pityInfo['soft_pity_step_bp'] ?? $softPityStepBp);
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
$buyToken = bin2hex(random_bytes(16));
$isTicketPool = $activePool === 'ticket';
$unitLabel = $isTicketPool ? 'Vé Quay' : 'Point';
$pityEnabled = ($pityMode !== 'off' && $pityTarget > 0);
$pityTargetLabel = $pityMode === 'red_only' ? 'Đỏ' : 'Vàng hoặc Đỏ';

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
        'attrLabels' => is_array($p['attr_labels'] ?? null) ? $p['attr_labels'] : [],
    ];
}

// Compute bundle savings badges for Ticket Shop modal
$p1Price = max(1000, (int) ($ticketShop['price_1_vnd'] ?? 10000));
$p10Qty = max(2, (int) ($ticketShop['pack10_qty'] ?? 10));
$p10Price = max(1000, (int) ($ticketShop['price_10_vnd'] ?? 90000));
$p50Qty = max(2, (int) ($ticketShop['pack50_qty'] ?? 50));
$p50Price = max(1000, (int) ($ticketShop['price_50_vnd'] ?? 440000));
$save10Pct = ($p1Price * $p10Qty > $p10Price) ? (int) round((1 - ($p10Price / ($p1Price * $p10Qty))) * 100) : 0;
$save50Pct = ($p1Price * $p50Qty > $p50Price) ? (int) round((1 - ($p50Price / ($p1Price * $p50Qty))) * 100) : 0;

$wheelPayload = [
    'loggedIn' => $isLoggedIn,
    'loginUrl' => '/dang-nhap',
    'endpoint' => '/api/lucky-wheel-spin',
    'buyEndpoint' => '/api/lucky-wheel-buy-ticket',
    'pool' => $activePool,
    'unitLabel' => $unitLabel,
    'csrf' => $isLoggedIn ? kp_csrf_token() : '',
    'requestToken' => $initialToken,
    'buyToken' => $buyToken,
    'active' => (int) ($config['is_active'] ?? 0) === 1,
    'costX1' => (int) ($config['cost_x1'] ?? ($isTicketPool ? 1 : 10)),
    'costX10' => (int) ($config['cost_x10'] ?? ($isTicketPool ? 10 : 90)),
    'missPercent' => (float) ($odds['miss_percent'] ?? 80),
    'missUnits' => (int) ($odds['miss_units'] ?? 800000),
    'pityCount' => $pityCount,
    'pityTarget' => $pityTarget,
    'pityMode' => $pityMode,
    'softPityStart' => $softPityStart,
    'softPityStepBp' => $softPityStepBp,
    'ticketShop' => [
        'active' => (int) ($ticketShop['is_active'] ?? 1) === 1,
        'price1' => $p1Price,
        'pack10Qty' => $p10Qty,
        'price10' => $p10Price,
        'pack50Qty' => $p50Qty,
        'price50' => $p50Price,
        'allowCustom' => (int) ($ticketShop['allow_custom_qty'] ?? 1) === 1,
        'maxCustom' => (int) ($ticketShop['max_custom_qty'] ?? 500),
    ],
    'prizes' => $clientPrizes,
];

if ($isLoggedIn) {
    require_once __DIR__ . '/../includes/player_portal.php';
    kp_player_head('Vòng quay may mắn', 'wheel', $user);
} else {
    require_once __DIR__ . '/../includes/public_landing.php';
    kp_send_security_headers(true);
    header('Content-Type: text/html; charset=utf-8');
    kp_public_page_start('Vòng quay may mắn', 'wheel', 'Vòng quay may mắn NGHIỆN KPAH — quay bằng Vé Quay hoặc Point tích lũy săn vật phẩm hiếm 5 bậc màu, nhận quà trực tiếp qua Hòm thư game.');
}
?>

<div class="<?= $isLoggedIn ? 'mw-wheel-portal-wrap' : 'lp-container mw-wheel-public-wrap' ?>">
    <section class="mw-wheel-hero">
        <div class="mw-wheel-hero-copy">
            <span class="mw-eyebrow"><i></i> VÒNG QUAY KHO BÁU · 5 BẬC ĐỘ HIẾM</span>
            <h1>Vòng Quay <em>May Mắn</em></h1>
            <p>Thử vận may với <b>Vé Quay</b> (mua bằng VNĐ hoặc nhận từ sự kiện) và <b>Point tích lũy</b> qua 5 bậc hiếm <span class="mw-inline-tier mw-t-gray">Xám</span> · <span class="mw-inline-tier mw-t-green">Xanh lục</span> · <span class="mw-inline-tier mw-t-purple">Tím</span> · <span class="mw-inline-tier mw-t-gold">Vàng</span> · <span class="mw-inline-tier mw-t-red">Đỏ</span>. Quà trúng gửi thẳng vào <b>Hòm thư</b> kể cả khi nhân vật offline!</p>
        </div>

        <div class="mw-wheel-wallet-box">
            <?php if ($isLoggedIn): ?>
                <div class="mw-wallet-pills">
                    <div class="mw-balance-pill mw-balance-pill--ticket">
                        <div class="mw-ticket-head">
                            <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="28" height="28" alt="">
                            <div>
                                <span>Vé Quay hiện có</span>
                                <strong id="mw-ticket-balance"><?= number_format($ticketBalance, 0, ',', '.') ?></strong>
                            </div>
                        </div>
                        <button type="button" class="mw-buy-ticket-cta" id="mw-open-ticket-shop">+ Mua Vé</button>
                    </div>
                    <div class="mw-balance-pill">
                        <span>Point hiện có</span>
                        <strong id="mw-point-balance"><?= number_format($pointBalance, 0, ',', '.') ?></strong>
                    </div>
                    <div class="mw-balance-pill mw-balance-pill--vnd">
                        <span>Ví VNĐ</span>
                        <strong id="mw-vnd-balance"><?= number_format($vndBalance, 0, ',', '.') ?>đ</strong>
                    </div>
                </div>
                <div class="mw-wallet-links">
                    <a href="/hom-thu" class="mw-mailbox-pill">Hòm thư <b id="mw-mail-badge"><?= $unclaimedCount ?></b></a>
                    <a href="/nap" class="mw-topup-pill">Nạp VNĐ &amp; Point ↗</a>
                </div>
            <?php else: ?>
                <div class="mw-guest-cta">
                    <span>Bạn đang xem chế độ khách</span>
                    <a href="/dang-nhap" class="mw-btn-primary">Đăng nhập để quay &amp; mua Vé ↗</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($unavailable): ?>
        <div class="uc-alert" role="alert">Không thể kết nối dữ liệu Vòng quay lúc này. Vui lòng tải lại trang sau ít phút.</div>
    <?php else: ?>

    <!-- Pool Switcher Bar: Vòng Vé Quay vs Vòng Point -->
    <nav class="mw-pool-tabs" aria-label="Chọn loại Vòng Quay">
        <a href="/vong-quay?tab=ticket" class="mw-pool-tab mw-pool-tab--ticket<?= $isTicketPool ? ' is-active' : '' ?>"<?= $isTicketPool ? ' aria-current="page"' : '' ?>>
            <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="26" height="26" alt="">
            <span class="mw-pool-tab-copy">
                <strong>Vòng Vé Quay</strong>
                <small><?= number_format((int) $ticketConfig['cost_x1'], 0, ',', '.') ?> vé/lượt · <?= $ticketPrizeCount ?> vật phẩm<?php if ((string) ($ticketConfig['pity_mode'] ?? '') === 'red_only' && (int) ($ticketConfig['pity_target'] ?? 0) > 0): ?> · Bảo hiểm Đỏ <?= (int) $ticketConfig['pity_target'] ?><?php endif; ?></small>
            </span>
        </a>
        <a href="/vong-quay?tab=point" class="mw-pool-tab mw-pool-tab--point<?= !$isTicketPool ? ' is-active' : '' ?>"<?= !$isTicketPool ? ' aria-current="page"' : '' ?>>
            <span class="mw-pool-point-emblem" aria-hidden="true">★</span>
            <span class="mw-pool-tab-copy">
                <strong>Vòng Point Tích Lũy</strong>
                <small><?= number_format((int) $pointConfig['cost_x1'], 0, ',', '.') ?> Point/lượt · <?= $pointPrizeCount ?> vật phẩm</small>
            </span>
        </a>
        <?php if ($isLoggedIn && (int) ($ticketShop['is_active'] ?? 0) === 1): ?>
            <button type="button" class="mw-pool-buy-btn" data-open-ticket-shop>
                <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="20" height="20" alt="">
                <span>Mua Vé Quay bằng VNĐ</span>
            </button>
        <?php endif; ?>
    </nav>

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
    <section class="mw-stage-shell<?= $isTicketPool ? ' mw-stage-shell--ticket' : '' ?>" aria-label="Sân khấu Vòng quay may mắn">
        <div class="mw-stage-core">
            <?php if ((int) ($config['is_active'] ?? 0) !== 1): ?>
                <div class="mw-paused-banner"><?= $isTicketPool ? 'Vòng Vé Quay' : 'Vòng Point' ?> đang tạm bảo trì hoặc cập nhật phần thưởng mới. Bạn vẫn có thể xem trước danh sách giải bên dưới!</div>
            <?php endif; ?>

            <?php if (!$clientPrizes): ?>
                <div class="mw-empty-wheel">
                    <strong><?= $isTicketPool ? 'Vòng Vé Quay đang được Admin chuẩn bị giải thưởng' : 'Vòng quay đang được Admin chuẩn bị giải thưởng' ?></strong>
                    <p>Quản trị viên chưa mở ô phần thưởng nào cho vòng này. <?= $isTicketPool && $pointPrizeCount > 0 ? 'Trong lúc chờ, bạn có thể chuyển sang tab Vòng Point Tích Lũy phía trên!' : 'Hãy quay lại sau ít phút nhé!' ?></p>
                </div>
            <?php else: ?>
                <!-- UI 1: RPG Square Matrix Board -->
                <div class="mw-stage-view is-active" data-wheel-stage="matrix">
                    <div class="mw-matrix-board" id="mw-matrix-board"></div>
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

                <!-- Configurable Hard + Soft Pity Progress Bar (Real Spins Only) -->
                <?php
                $pityDisplay = $pityEnabled ? min($pityTarget, max(0, $pityCount)) : 0;
                $pityRemain = $pityEnabled ? max(1, $pityTarget - $pityCount) : 0;
                $inSoftZone = $pityEnabled && $softPityStart > 0 && $softPityStepBp > 0 && ($pityCount + 1) >= $softPityStart;
                ?>
                <div class="mw-pity-box<?= $isLoggedIn && $pityEnabled && ($pityCount >= ($pityTarget - 10) || $inSoftZone) ? ' is-near' : '' ?><?= $pityMode === 'red_only' ? ' mw-pity-box--red' : '' ?>" id="mw-pity-box"<?= !$pityEnabled ? ' hidden' : '' ?> aria-label="Tiến độ bảo hiểm nổ hũ">
                    <div class="mw-pity-head">
                        <span class="mw-pity-title">
                            <?php if ($pityMode === 'red_only'): ?>
                                ★ BẢO HIỂM ĐỎ · ĐỦ <?= (int) $pityTarget ?> LƯỢT CHẮC CHẮN 100% VẬT PHẨM ĐỎ
                            <?php else: ?>
                                ★ BẢO HIỂM NỔ HŨ · ĐỦ <?= (int) $pityTarget ?> LƯỢT CHẮC CHẮN 100% VÀNG HOẶC ĐỎ
                            <?php endif; ?>
                            <?php if ($softPityStart > 0 && $softPityStepBp > 0): ?>
                                <em class="mw-soft-pity-chip">Tăng tỉ lệ từ lượt <?= (int) $softPityStart ?> (+<?= number_format($softPityStepBp / 100, 1, ',', '.') ?>%/lượt)</em>
                            <?php endif; ?>
                        </span>
                        <?php if ($isLoggedIn): ?>
                            <span class="mw-pity-counter"><strong id="mw-pity-count"><?= (int) $pityDisplay ?></strong> / <span id="mw-pity-target"><?= (int) $pityTarget ?></span> lượt</span>
                        <?php else: ?>
                            <span class="mw-pity-counter">Đăng nhập để tích lũy</span>
                        <?php endif; ?>
                    </div>
                    <progress class="mw-pity-progress" id="mw-pity-progress" value="<?= $isLoggedIn ? (int) $pityDisplay : 0 ?>" max="<?= max(1, (int) $pityTarget) ?>" aria-label="Số lượt quay thật đã tích lũy"></progress>
                    <p class="mw-pity-sub" id="mw-pity-remain">
                        <?php if ($isLoggedIn): ?>
                            <?php if ($pityMode === 'red_only'): ?>
                                Còn <b><?= (int) $pityRemain ?></b> lượt quay thật nữa chắc chắn trúng vật phẩm <b>Đỏ</b> (trúng Vàng không reset mốc; chơi thử không tính; tự đặt lại về 0 khi nổ Đỏ).
                            <?php else: ?>
                                Còn <b><?= (int) $pityRemain ?></b> lượt quay thật nữa chắc chắn trúng vật phẩm <b>Vàng</b> hoặc <b>Đỏ</b> (chơi thử không tính; tự đặt lại về 0 khi trúng Vàng/Đỏ).
                            <?php endif; ?>
                        <?php else: ?>
                            Mỗi lượt quay thật bằng <?= kp_e($unitLabel) ?> được cộng dồn vào mốc bảo hiểm <?= (int) $pityTarget ?> lượt — đạt mốc 100% nhận ngay vật phẩm <b><?= kp_e($pityTargetLabel) ?></b>!
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Unified Spin Action Dock -->
                <div class="mw-spin-dock">
                    <button type="button" class="mw-spin-btn mw-spin-btn--x1" data-spin-trigger="1">
                        <span class="mw-spin-main">QUAY ×1 LƯỢT</span>
                        <small>
                            <?php if ($isTicketPool): ?><img class="mw-ticket-ico-sm" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="16" height="16" alt=""><?php endif; ?>
                            <?= number_format((int) $config['cost_x1'], 0, ',', '.') ?> <?= kp_e($unitLabel) ?>
                        </small>
                    </button>
                    <button type="button" class="mw-spin-btn mw-spin-btn--x10" data-spin-trigger="10">
                        <span class="mw-spin-main">QUAY NHANH ×10</span>
                        <small>
                            <?php if ($isTicketPool): ?><img class="mw-ticket-ico-sm" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="16" height="16" alt=""><?php endif; ?>
                            <?= number_format((int) $config['cost_x10'], 0, ',', '.') ?> <?= kp_e($unitLabel) ?>
                        </small>
                    </button>
                </div>
                <div class="mw-demo-dock" aria-label="Chế độ chơi thử miễn phí">
                    <span class="mw-demo-label">CHƠI THỬ GIẢI TRÍ · XEM HIỆU ỨNG NỔ HŨ · KHÔNG TỐN <?= kp_e(mb_strtoupper($unitLabel, 'UTF-8')) ?> &amp; KHÔNG NHẬN QUÀ</span>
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

    <!-- Prize Showcase Grid -->
    <?php if ($clientPrizes): ?>
    <section class="mw-prize-showcase" aria-labelledby="mw-showcase-title">
        <div class="mw-sec-head">
            <div>
                <span class="mw-eyebrow">DANH MỤC PHẦN THƯỞNG · <?= $isTicketPool ? 'VÒNG VÉ QUAY' : 'VÒNG POINT' ?></span>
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
                    <?php if (!empty($cp['attrLabels'])): ?>
                        <ul class="mw-prize-attrs">
                            <?php foreach ($cp['attrLabels'] as $al): ?>
                                <li><?= kp_e((string) $al) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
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

    <!-- Bottom Bento: Hall of Fame + Personal Spin History & Ticket Ledger -->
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
                        $fp = (string) ($f['wheel_pool'] ?? 'point');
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
                            <?php if ($fp === 'ticket'): ?><span class="mw-pool-chip">Vé Quay</span><?php endif; ?>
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
                        $hp = (string) ($h['wheel_pool'] ?? 'point');
                    ?>
                    <div class="mw-history-row <?= $isWin ? ('is-win mw-rarity-' . kp_e($rk)) : 'is-miss' ?>">
                        <div>
                            <strong><?= kp_e((string) $h['prize_title']) ?><?php if ($hp === 'ticket'): ?> <span class="mw-pool-chip">Vé</span><?php endif; ?></strong>
                            <small>NV: <?= kp_e((string) $h['char_name']) ?> · <?= kp_e((string) $h['created_at']) ?></small>
                        </div>
                        <span class="mw-history-tag"><?= $isWin ? 'Đã gửi Hòm thư' : 'Trượt' ?></span>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </article>
    </section>

    <?php if ($isLoggedIn && $myTicketLedger): ?>
    <section class="mw-bento-card mw-ticket-ledger-card" aria-label="Biến động Vé Quay gần đây">
        <header class="mw-bento-head">
            <div>
                <span class="mw-eyebrow">SỔ CÁI VÉ QUAY</span>
                <h2>Biến Động <em>Vé Quay Của Tôi</em></h2>
            </div>
            <button type="button" class="mw-link-sm mw-link-btn" data-open-ticket-shop>+ Mua thêm Vé</button>
        </header>
        <div class="mw-history-list" id="mw-ticket-ledger-list">
            <?php foreach ($myTicketLedger as $tl):
                $delta = (int) $tl['tickets_delta'];
            ?>
            <div class="mw-history-row <?= $delta >= 0 ? 'is-win mw-rarity-gold' : 'is-miss' ?>">
                <div>
                    <strong><?= kp_e((string) $tl['note']) ?></strong>
                    <small><?= kp_e((string) $tl['created_at']) ?> · Số dư sau: <?= number_format((int) $tl['balance_after'], 0, ',', '.') ?> vé</small>
                </div>
                <span class="mw-history-tag"><?= $delta >= 0 ? ('+' . number_format($delta, 0, ',', '.')) : number_format($delta, 0, ',', '.') ?> vé</span>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Buy Spin Ticket Modal (VNĐ -> InnoDB Ticket Wallet) -->
<?php if ($isLoggedIn): ?>
<div class="mw-modal" id="mw-ticket-shop-modal" role="dialog" aria-modal="true" aria-labelledby="mw-ticket-shop-title" hidden>
    <div class="mw-modal-backdrop" data-modal-close></div>
    <div class="mw-modal-card mw-modal-card--shop">
        <div class="mw-modal-core">
            <span class="mw-eyebrow">CỬA HÀNG VÉ QUAY · TRỪ TRỰC TIẾP VÍ VNĐ</span>
            <h3 id="mw-ticket-shop-title" class="mw-shop-heading">
                <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="30" height="30" alt="">
                <span>Mua Vé Quay May Mắn</span>
            </h3>
            <div class="mw-shop-balances">
                <div><span>Ví VNĐ hiện có</span><strong id="mw-shop-vnd-balance"><?= number_format($vndBalance, 0, ',', '.') ?>đ</strong></div>
                <div><span>Vé Quay hiện có</span><strong id="mw-shop-ticket-balance"><?= number_format($ticketBalance, 0, ',', '.') ?> vé</strong></div>
            </div>

            <?php if ((int) ($ticketShop['is_active'] ?? 0) !== 1): ?>
                <div class="uc-alert">Cửa hàng mua Vé Quay bằng VNĐ hiện đang tạm đóng. Bạn vẫn có thể dùng Vé đang có hoặc nhận Vé từ sự kiện!</div>
            <?php else: ?>
                <div class="mw-pack-grid">
                    <button type="button" class="mw-pack-card" data-buy-pack="single">
                        <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="38" height="38" alt="">
                        <strong>1 Vé Quay</strong>
                        <span class="mw-pack-price"><?= number_format($p1Price, 0, ',', '.') ?>đ</span>
                        <small>Mua lẻ trải nghiệm</small>
                    </button>
                    <button type="button" class="mw-pack-card mw-pack-card--hot" data-buy-pack="pack10">
                        <?php if ($save10Pct > 0): ?><em class="mw-pack-badge">-<?= $save10Pct ?>%</em><?php endif; ?>
                        <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="38" height="38" alt="">
                        <strong><?= $p10Qty ?> Vé Quay</strong>
                        <span class="mw-pack-price"><?= number_format($p10Price, 0, ',', '.') ?>đ</span>
                        <small><?= number_format((int) round($p10Price / $p10Qty), 0, ',', '.') ?>đ / vé</small>
                    </button>
                    <button type="button" class="mw-pack-card mw-pack-card--vip" data-buy-pack="pack50">
                        <?php if ($save50Pct > 0): ?><em class="mw-pack-badge">-<?= $save50Pct ?>%</em><?php endif; ?>
                        <img class="mw-ticket-ico" src="<?= kp_e(KP_WHEEL_TICKET_ICON) ?>" width="38" height="38" alt="">
                        <strong><?= $p50Qty ?> Vé Quay</strong>
                        <span class="mw-pack-price"><?= number_format($p50Price, 0, ',', '.') ?>đ</span>
                        <small><?= number_format((int) round($p50Price / $p50Qty), 0, ',', '.') ?>đ / vé</small>
                    </button>
                </div>

                <?php if ((int) ($ticketShop['allow_custom_qty'] ?? 1) === 1): ?>
                <div class="mw-custom-buy">
                    <label for="mw-custom-ticket-qty">Hoặc mua số lượng tùy chọn (1 – <?= number_format((int) $ticketShop['max_custom_qty'], 0, ',', '.') ?> vé):</label>
                    <div class="mw-custom-buy-row">
                        <input id="mw-custom-ticket-qty" type="number" min="1" max="<?= (int) $ticketShop['max_custom_qty'] ?>" value="5">
                        <span class="mw-custom-total" id="mw-custom-ticket-total">= <?= number_format(5 * $p1Price, 0, ',', '.') ?>đ</span>
                        <button type="button" class="mw-btn-primary" id="mw-buy-custom-btn" data-buy-pack="custom">Mua ngay</button>
                    </div>
                </div>
                <?php endif; ?>

                <p class="mw-buy-status" id="mw-buy-status" role="status" aria-live="polite">Chọn gói Vé Quay bên trên để thanh toán bằng số dư VNĐ (cộng vé ngay lập tức).</p>
            <?php endif; ?>

            <div class="mw-modal-actions">
                <a href="/nap" class="mw-btn-ghost">Nạp thêm VNĐ ↗</a>
                <button type="button" class="mw-btn-primary" data-modal-close>Đóng</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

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
            <span class="mw-eyebrow">MINH BẠCH XÁC SUẤT · <?= $isTicketPool ? 'VÒNG VÉ QUAY' : 'VÒNG POINT' ?></span>
            <h3 id="mw-odds-title">Cơ cấu tỉ lệ theo Bậc Màu</h3>
            <p class="mw-odds-desc">
                Mỗi bậc màu có quỹ % cố định do hệ thống cấu hình; các vật phẩm còn hàng cùng màu chia đều quỹ % của màu đó. Bậc màu chưa có vật phẩm sẽ hoàn trả tỉ lệ về ô Chúc may mắn lần sau.
                <?php if ($pityEnabled): ?>
                    Ngoài ra, tích lũy đủ <b><?= (int) $pityTarget ?> lượt quay thật</b> chưa nổ <?= kp_e($pityTargetLabel) ?> sẽ kích hoạt <b>Bảo hiểm 100% trúng 1 vật phẩm <?= kp_e($pityTargetLabel) ?></b>
                    <?php if ($softPityStart > 0 && $softPityStepBp > 0): ?>
                        (từ lượt thứ <b><?= (int) $softPityStart ?></b> trở đi tỉ lệ tăng thêm <b>+<?= number_format($softPityStepBp / 100, 2, ',', '.') ?>% mỗi lượt</b>).
                    <?php else: ?>
                        .
                    <?php endif; ?>
                <?php endif; ?>
            </p>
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
