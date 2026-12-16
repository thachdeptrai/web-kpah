/*! KPAH 3-Mode Lucky Wheel Controller (Full-Prize Matrix RPG, Radial Wheel, Gacha Strip + Web Audio SFX) */
(function () {
  'use strict';

  var dataEl = document.getElementById('mw-wheel-data');
  if (!dataEl) return;

  var state;
  try {
    state = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    return;
  }

  var audio = createWheelAudioController();
  bindSoundToggle(audio);
  bindTicketShopModal();

  var prizes = Array.isArray(state.prizes) ? state.prizes : [];
  if (!prizes.length) {
    bindSimpleModals();
    return;
  }

  var RARITY_COLOR = {
    miss: { stroke: '#64748b', fill: '#1e293b', label: 'May mắn' },
    gray: { stroke: '#94a3b8', fill: '#273449', label: 'Xám' },
    green: { stroke: '#22c55e', fill: '#133826', label: 'Lục' },
    purple: { stroke: '#a855f7', fill: '#2e1747', label: 'Tím' },
    gold: { stroke: '#f59e0b', fill: '#42290a', label: 'Vàng' },
    red: { stroke: '#ef4444', fill: '#451218', label: 'Đỏ' }
  };

  var MISS_SLOT = {
    id: null,
    isMiss: true,
    inStock: true,
    title: 'Chúc may mắn lần sau',
    rarity: 'miss',
    rarityLabel: 'Trượt',
    percent: typeof state.missPercent === 'number' ? state.missPercent : 80,
    icon: ''
  };

  var reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var currentMode = 'matrix';
  try {
    var savedMode = localStorage.getItem('kp_wheel_ui_mode');
    if (savedMode === 'matrix' || savedMode === 'circle' || savedMode === 'strip') {
      currentMode = savedMode;
    }
  } catch (e) {}

  var spinning = false;
  var wheelRotationRad = 0;
  var iconCache = {};

  // Build full decks that ALWAYS include 100% of configured prizes (never sliced or hidden!)
  var matrixSpec = buildFullMatrixSpec(prizes);
  var matrixDeck = matrixSpec.slots;
  var circleDeck = buildFullWheelDeck(prizes);

  // Preload icons for Canvas wheel
  prizes.forEach(function (slot) {
    if (slot.icon && !iconCache[slot.icon]) {
      var img = new Image();
      img.onload = function () {
        if (currentMode === 'circle') drawRadialWheel();
      };
      img.src = slot.icon;
      iconCache[slot.icon] = img;
    }
  });

  // 1. Initialize all 3 UIs with 100% of configured prizes
  var matrixTiles = renderMatrixBoard(matrixSpec);
  drawRadialWheel();
  renderInitialStrip(circleDeck);
  applyMode(currentMode, false);

  // 2. Mode switcher tabs
  var modeBtns = document.querySelectorAll('[data-wheel-mode]');
  modeBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (spinning) return;
      var m = btn.getAttribute('data-wheel-mode');
      if (m && m !== currentMode) {
        audio.unlock();
        audio.playUiTap();
        applyMode(m, true);
      }
    });
  });

  // 3. Spin triggers (real x1 / x10 / hub)
  var triggers = document.querySelectorAll('[data-spin-trigger]');
  triggers.forEach(function (btn) {
    btn.addEventListener('click', function () {
      audio.unlock();
      var cnt = parseInt(btn.getAttribute('data-spin-trigger') || '1', 10) === 10 ? 10 : 1;
      handleSpin(cnt);
    });
  });

  // 4. Free Demo triggers (client-only, zero DB/Point/mail impact, exact Admin odds)
  var demoTriggers = document.querySelectorAll('[data-demo-trigger]');
  demoTriggers.forEach(function (btn) {
    btn.addEventListener('click', function () {
      audio.unlock();
      var cnt = parseInt(btn.getAttribute('data-demo-trigger') || '1', 10) === 10 ? 10 : 1;
      handleDemoSpin(cnt);
    });
  });

  bindSimpleModals();

  function applyMode(mode) {
    currentMode = mode;
    try { localStorage.setItem('kp_wheel_ui_mode', mode); } catch (e) {}
    document.querySelectorAll('[data-wheel-mode]').forEach(function (b) {
      var active = b.getAttribute('data-wheel-mode') === mode;
      b.classList.toggle('is-active', active);
      b.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    document.querySelectorAll('[data-wheel-stage]').forEach(function (st) {
      var show = st.getAttribute('data-wheel-stage') === mode;
      st.classList.toggle('is-active', show);
      if (show) st.removeAttribute('hidden');
      else st.setAttribute('hidden', 'hidden');
    });
    if (mode === 'circle') {
      drawRadialWheel();
    }
  }

  /**
   * Interleaves `missCount` MISS_SLOT entries evenly across ALL `sourcePrizes`
   * without EVER dropping, slicing, or hiding a single prize.
   */
  function interleaveWithMissSlots(sourcePrizes, totalSlots) {
    var total = Math.max(sourcePrizes.length + 1, totalSlots);
    var missCount = total - sourcePrizes.length;
    var out = [];
    var pIdx = 0;
    var mPlaced = 0;
    for (var i = 0; i < total; i++) {
      var shouldMiss = mPlaced < missCount && (
        pIdx >= sourcePrizes.length ||
        Math.floor((i * missCount) / total) >= mPlaced && (i === 0 || (i * missCount) >= (mPlaced * total))
      );
      if (shouldMiss) {
        out.push(MISS_SLOT);
        mPlaced++;
      } else if (pIdx < sourcePrizes.length) {
        out.push(sourcePrizes[pIdx++]);
      } else {
        out.push(MISS_SLOT);
        mPlaced++;
      }
    }
    // Guarantee every single configured prize was pushed
    while (pIdx < sourcePrizes.length) {
      out.push(sourcePrizes[pIdx++]);
    }
    return out;
  }

  /**
   * Builds the deck for Radial Wheel & Gacha Strip:
   * Contains 100% of `sourcePrizes` plus 1 MISS_SLOT (or 2 opposite MISS_SLOTs when >= 10 prizes).
   */
  function buildFullWheelDeck(sourcePrizes) {
    var missSlots = sourcePrizes.length >= 10 ? 2 : 1;
    return interleaveWithMissSlots(sourcePrizes, sourcePrizes.length + missSlots);
  }

  /**
   * Builds a dynamic hollow-perimeter RPG Matrix specification that fits 100% of `sourcePrizes`
   * (3x3 = 8 slots up to 9x9 = 32 slots; 33+ slots automatically switch to full multi-row flow grid).
   */
  function buildFullMatrixSpec(sourcePrizes) {
    var minNeeded = sourcePrizes.length + 1;
    if (minNeeded > 32) {
      return {
        flow: true,
        cols: 0,
        rows: 0,
        coords: [],
        slots: interleaveWithMissSlots(sourcePrizes, minNeeded)
      };
    }

    var targetPerim = Math.max(8, minNeeded % 2 === 0 ? minNeeded : minNeeded + 1);
    // Perimeter = 2 * (cols + rows) - 4 => cols + rows = (targetPerim + 4) / 2
    var sumCR = (targetPerim + 4) / 2;
    var cols = Math.ceil(sumCR / 2);
    var rows = sumCR - cols;
    if (cols > 9) { cols = 9; rows = Math.min(9, sumCR - cols); }
    if (rows < 3) { rows = 3; cols = Math.min(9, sumCR - rows); }

    var coords = [];
    var c, r;
    for (c = 1; c <= cols; c++) coords.push([1, c]);
    for (r = 2; r <= rows - 1; r++) coords.push([r, cols]);
    for (c = cols; c >= 1; c--) coords.push([rows, c]);
    for (r = rows - 1; r >= 2; r--) coords.push([r, 1]);

    return {
      flow: false,
      cols: cols,
      rows: rows,
      coords: coords,
      slots: interleaveWithMissSlots(sourcePrizes, coords.length)
    };
  }

  function formatSlotTooltip(s) {
    if (s.isMiss) {
      return s.title + ' (' + formatPct(s.percent) + '%)';
    }
    var stockInfo = s.inStock === false ? ' · ĐÃ HẾT QUÀ' : (typeof s.stock === 'number' ? (' · Còn ' + s.stock) : '');
    var attrInfo = Array.isArray(s.attrLabels) && s.attrLabels.length ? (' · ' + s.attrLabels.join(', ')) : '';
    return '[' + s.rarityLabel + '] ' + s.title + ' · Tỉ lệ: ' + formatPct(s.percent) + '%' + stockInfo + attrInfo;
  }

  function formatPct(val) {
    if (typeof val !== 'number' || isNaN(val)) return '0';
    return String(Math.round(val * 1000) / 1000).replace('.', ',');
  }

  function renderMatrixBoard(spec) {
    var board = document.getElementById('mw-matrix-board');
    if (!board) return [];
    while (board.firstChild) board.removeChild(board.firstChild);

    if (spec.flow) {
      board.className = 'mw-matrix-board mw-matrix-board--flow';
    } else {
      board.className = 'mw-matrix-board mw-cols-' + spec.cols + ' mw-rows-' + spec.rows;
    }

    var center = document.createElement('div');
    center.className = 'mw-matrix-center';
    var centerStrong = document.createElement('strong');
    centerStrong.textContent = (state.pool === 'ticket' ? 'VÒNG VÉ QUAY' : 'KHO BÁU KPAH') + ' (' + prizes.length + ' PHẦN THƯỞNG)';
    var centerSmall = document.createElement('small');
    centerSmall.textContent = '5 Bậc Viền Độ Hiếm · Quà gửi thẳng Hòm Thư';
    center.appendChild(centerStrong);
    center.appendChild(centerSmall);

    if (spec.flow) {
      board.appendChild(center);
    }

    var els = [];
    var slots = spec.slots;
    for (var i = 0; i < slots.length; i++) {
      var s = slots[i];
      var tile = document.createElement('div');
      var posCls = spec.flow ? '' : (' mw-gr-' + spec.coords[i][0] + ' mw-gc-' + spec.coords[i][1]);
      var outCls = (!s.isMiss && s.inStock === false) ? ' is-out' : '';
      tile.className = 'mw-tile mw-r-' + s.rarity + posCls + outCls;
      tile.title = formatSlotTooltip(s);

      if (!s.isMiss) {
        var badge = document.createElement('span');
        badge.className = 'mw-tile-badge mw-rarity-tag--' + s.rarity;
        badge.textContent = s.rarityLabel;
        tile.appendChild(badge);
      }

      if (s.icon) {
        var img = document.createElement('img');
        img.src = s.icon;
        img.width = 32;
        img.height = 32;
        img.alt = '';
        tile.appendChild(img);
      } else {
        var gl = document.createElement('span');
        gl.className = 'mw-tile-glyph';
        gl.textContent = s.isMiss ? '🍀' : '✦';
        tile.appendChild(gl);
      }

      var title = document.createElement('span');
      title.className = 'mw-tile-title';
      title.textContent = s.title;
      tile.appendChild(title);

      if (!s.isMiss && s.inStock === false) {
        var outTag = document.createElement('small');
        outTag.className = 'mw-tile-stock-out';
        outTag.textContent = 'Đã hết';
        tile.appendChild(outTag);
      }

      board.appendChild(tile);
      els.push(tile);
    }

    if (!spec.flow) {
      board.appendChild(center);
    }
    return els;
  }

  function drawRadialWheel() {
    var canvas = document.getElementById('mw-circle-canvas');
    if (!canvas || !canvas.getContext) return;
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    var cssSize = 500;
    if (canvas.width !== cssSize * dpr) {
      canvas.width = cssSize * dpr;
      canvas.height = cssSize * dpr;
    }
    var ctx = canvas.getContext('2d');
    ctx.save();
    ctx.scale(dpr, dpr);
    ctx.clearRect(0, 0, cssSize, cssSize);

    var cx = cssSize / 2;
    var cy = cssSize / 2;
    var radius = cssSize / 2 - 10;
    var n = circleDeck.length;
    var arc = (Math.PI * 2) / n;
    // Slice 0 centered at top (-PI/2) plus live canvas rotation
    var startOffset = -Math.PI / 2 - arc / 2 + wheelRotationRad;

    var iconPx = n > 24 ? 18 : (n > 16 ? 22 : 26);
    var fontPx = n > 26 ? 8.5 : (n > 18 ? 9.5 : (n > 13 ? 10.5 : 11.5));
    var maxChars = n > 24 ? 22 : 25;

    for (var i = 0; i < n; i++) {
      var s = circleDeck[i];
      var pal = RARITY_COLOR[s.rarity] || RARITY_COLOR.gray;
      var a0 = startOffset + i * arc;
      var a1 = a0 + arc;

      ctx.beginPath();
      ctx.moveTo(cx, cy);
      ctx.arc(cx, cy, radius, a0, a1);
      ctx.closePath();
      ctx.fillStyle = (!s.isMiss && s.inStock === false) ? '#172032' : pal.fill;
      ctx.fill();
      ctx.lineWidth = n > 20 ? 1.2 : 1.8;
      ctx.strokeStyle = 'rgba(255,255,255,0.15)';
      ctx.stroke();

      // Outer rarity color band
      ctx.beginPath();
      ctx.arc(cx, cy, radius - 4, a0 + 0.012, a1 - 0.012);
      ctx.lineWidth = 7;
      ctx.strokeStyle = pal.stroke;
      ctx.stroke();

      // Label & icon along slice bisector
      ctx.save();
      ctx.translate(cx, cy);
      ctx.rotate(a0 + arc / 2);

      var iconX = radius - 22 - iconPx;
      var cachedImg = s.icon ? iconCache[s.icon] : null;
      if (cachedImg && cachedImg.complete && cachedImg.naturalWidth > 0) {
        ctx.imageSmoothingEnabled = false;
        ctx.drawImage(cachedImg, iconX, -iconPx / 2, iconPx, iconPx);
      } else {
        ctx.fillStyle = '#fde68a';
        ctx.font = 'bold ' + Math.round(iconPx * 0.65) + 'px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(s.isMiss ? '🍀' : '✦', iconX + iconPx / 2, 0);
      }

      ctx.fillStyle = (!s.isMiss && s.inStock === false) ? '#94a3b8' : '#f8fafc';
      ctx.font = '700 ' + fontPx + 'px "Be Vietnam Pro", sans-serif';
      ctx.textAlign = 'right';
      ctx.textBaseline = 'middle';
      var labelText = s.title.length > maxChars ? s.title.slice(0, maxChars - 1) + '…' : s.title;
      ctx.fillText(labelText, iconX - 7, 0);
      ctx.restore();
    }
    ctx.restore();
  }

  function renderInitialStrip(slots) {
    var track = document.getElementById('mw-strip-track');
    var viewport = document.getElementById('mw-strip-viewport');
    if (!track) return;
    while (track.firstChild) track.removeChild(track.firstChild);
    if (viewport) viewport.scrollLeft = 0;
    // Always render at least 1 full pass of EVERY configured prize on the strip
    var count = Math.max(18, slots.length);
    for (var i = 0; i < count; i++) {
      track.appendChild(createStripCard(slots[i % slots.length]));
    }
  }

  function createStripCard(slot) {
    var div = document.createElement('div');
    var outCls = (!slot.isMiss && slot.inStock === false) ? ' is-out' : '';
    div.className = 'mw-strip-card mw-r-' + slot.rarity + outCls;
    div.title = formatSlotTooltip(slot);
    if (slot.icon) {
      var img = document.createElement('img');
      img.src = slot.icon;
      img.width = 36;
      img.height = 36;
      img.alt = '';
      div.appendChild(img);
    } else {
      var em = document.createElement('b');
      em.className = 'mw-strip-glyph';
      em.textContent = slot.isMiss ? '🍀' : '✦';
      div.appendChild(em);
    }
    var sp = document.createElement('span');
    sp.textContent = slot.title;
    div.appendChild(sp);
    return div;
  }

  function findSlotIndexForOutcome(slots, outcome) {
    var candidates = [];
    for (var i = 0; i < slots.length; i++) {
      if (!outcome.is_win && slots[i].isMiss) {
        candidates.push(i);
      } else if (outcome.is_win && slots[i].id === outcome.prize_id) {
        candidates.push(i);
      }
    }
    if (!candidates.length) {
      for (var j = 0; j < slots.length; j++) {
        if (slots[j].rarity === outcome.rarity) candidates.push(j);
      }
    }
    if (!candidates.length) return 0;
    return candidates[Math.floor(Math.random() * candidates.length)];
  }

  function setBusy(busy, message) {
    spinning = busy;
    document.querySelectorAll('[data-spin-trigger]').forEach(function (b) {
      b.disabled = busy;
    });
    document.querySelectorAll('[data-demo-trigger]').forEach(function (b) {
      b.disabled = busy;
    });
    var st = document.getElementById('mw-status-line');
    if (st && message) st.textContent = message;
  }

  function randomInt1To1M() {
    if (window.crypto && window.crypto.getRandomValues) {
      var arr = new Uint32Array(1);
      window.crypto.getRandomValues(arr);
      return (arr[0] % 1000000) + 1;
    }
    return Math.floor(Math.random() * 1000000) + 1;
  }

  /**
   * Builds client-only boosted showcase weights for Demo mode (Gold & Red boosted so players
   * enjoy previewing Jackpot animations & audio). Never affects server-side real spins.
   */
  function buildDemoOddsTable() {
    var goldIndices = [];
    var redIndices = [];
    var rawUnits = [];
    for (var i = 0; i < prizes.length; i++) {
      var p = prizes[i];
      var base = typeof p.microUnits === 'number'
        ? Math.max(0, Math.round(p.microUnits))
        : (p.inStock === false ? 0 : Math.max(0, Math.round((p.percent || 0) * 10000)));
      rawUnits.push(base);
      if (base > 0) {
        if (p.rarity === 'gold') goldIndices.push(i);
        else if (p.rarity === 'red') redIndices.push(i);
      }
    }

    var demoUnits = rawUnits.slice();
    if (goldIndices.length > 0) {
      var goldBaseSum = 0;
      goldIndices.forEach(function (idx) { goldBaseSum += rawUnits[idx]; });
      var goldTarget = Math.min(180000, Math.max(100000, goldBaseSum * 6));
      var gEach = Math.floor(goldTarget / goldIndices.length);
      goldIndices.forEach(function (idx) { demoUnits[idx] = gEach; });
    }
    if (redIndices.length > 0) {
      var redBaseSum = 0;
      redIndices.forEach(function (idx) { redBaseSum += rawUnits[idx]; });
      var redTarget = Math.min(120000, Math.max(60000, redBaseSum * 8));
      var rEach = Math.floor(redTarget / redIndices.length);
      redIndices.forEach(function (idx) { demoUnits[idx] = rEach; });
    }

    var sumPrize = 0;
    for (var j = 0; j < demoUnits.length; j++) sumPrize += demoUnits[j];
    var realMiss = typeof state.missUnits === 'number'
      ? Math.max(0, Math.min(1000000, Math.round(state.missUnits)))
      : Math.max(0, Math.min(1000000, Math.round((state.missPercent || 80) * 10000)));
    var maxWinPool = realMiss === 0 ? 1000000 : 750000;
    if (sumPrize > maxWinPool && sumPrize > 0) {
      var scale = maxWinPool / sumPrize;
      sumPrize = 0;
      for (var k = 0; k < demoUnits.length; k++) {
        demoUnits[k] = Math.floor(demoUnits[k] * scale);
        sumPrize += demoUnits[k];
      }
    }
    return {
      missUnits: Math.max(0, 1000000 - sumPrize),
      prizeUnits: demoUnits
    };
  }

  /**
   * Simulates a single demo roll purely on the client using boosted showcase Gold/Red odds.
   * Never calls any API, never touches Points, never saves DB records, never sends mail.
   */
  function rollOneDemoOutcome(batchIndex) {
    var table = buildDemoOddsTable();
    var roll = randomInt1To1M();
    if (roll > table.missUnits) {
      var cursor = table.missUnits;
      for (var i = 0; i < prizes.length; i++) {
        var units = table.prizeUnits[i] || 0;
        if (units <= 0) continue;
        cursor += units;
        if (roll <= cursor) {
          var p = prizes[i];
          return {
            index: batchIndex,
            is_win: true,
            prize_id: p.id,
            title: p.title,
            rarity: p.rarity,
            icon_url: p.icon || '',
            mail_id: null
          };
        }
      }
    }
    return {
      index: batchIndex,
      is_win: false,
      prize_id: null,
      title: 'Chúc bạn may mắn lần sau',
      rarity: 'miss',
      icon_url: '',
      mail_id: null
    };
  }

  function handleDemoSpin(spinCount) {
    if (spinning) return;
    var results = [];
    for (var i = 0; i < spinCount; i++) {
      results.push(rollOneDemoOutcome(i));
    }
    var featured = pickFeaturedOutcome(results);
    var skip = reducedMotion || !!(document.getElementById('mw-skip-anim') && document.getElementById('mw-skip-anim').checked);

    if (skip || !featured) {
      finishDemoSpin(results, featured);
      return;
    }

    setBusy(true, '[CHƠI THỬ] Đang quay thử miễn phí cho vui (không lưu dữ liệu & không nhận quà)...');
    audio.playSpinLaunch();

    if (currentMode === 'matrix') {
      var targetMatrixIdx = findSlotIndexForOutcome(matrixDeck, featured);
      animateMatrix(targetMatrixIdx, function () { finishDemoSpin(results, featured); });
    } else if (currentMode === 'circle') {
      var targetCircleIdx = findSlotIndexForOutcome(circleDeck, featured);
      animateCircle(targetCircleIdx, function () { finishDemoSpin(results, featured); });
    } else {
      animateStrip(featured, function () { finishDemoSpin(results, featured); });
    }
  }

  function finishDemoSpin(results, featured) {
    var wins = results.filter(function (r) { return r.is_win; });
    var bestRarity = featured && featured.is_win ? featured.rarity : 'miss';
    audio.playResultStinger(bestRarity, wins.length > 0);

    setBusy(false, wins.length > 0
      ? ('[CHƠI THỬ] Trúng thử ' + wins.length + '/' + results.length + ' món cho vui mắt (không lưu & không gửi Hòm thư).')
      : '[CHƠI THỬ] Trượt rồi! Nhấn Chơi thử lại miễn phí hoặc Quay thật để nhận quà.');

    // Never touch Point balance, mailbox badge, personal history, or server Hall of Fame!
    openResultModal(results, wins.length, '', true);
  }

  function handleSpin(spinCount) {
    if (spinning) return;
    if (!state.loggedIn) {
      window.location.href = state.loginUrl || '/dang-nhap';
      return;
    }
    if (!state.active) {
      setStatus('Vòng quay hiện đang tạm đóng.');
      return;
    }
    var charSelect = document.getElementById('mw-char-select');
    var charId = charSelect ? parseInt(charSelect.value || '0', 10) : 0;
    if (!charId) {
      setStatus('Bạn cần tạo nhân vật trong game trước khi quay thưởng.');
      return;
    }

    setBusy(true, 'Đang kết nối máy chủ quay thưởng...');

    fetch(state.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        csrf: state.csrf,
        pool: state.pool || 'point',
        char_id: charId,
        spin_count: spinCount,
        request_token: state.requestToken
      })
    })
      .then(function (res) {
        return res.json().then(function (body) {
          return { status: res.status, body: body };
        });
      })
      .then(function (pack) {
        var data = pack.body || {};
        if (data.login_required) {
          window.location.href = state.loginUrl || '/dang-nhap';
          return;
        }
        if (data.next_token) {
          state.requestToken = data.next_token;
        }
        if (!data.ok) {
          setBusy(false, data.error || 'Không thể thực hiện lượt quay.');
          return;
        }

        updateWalletAndBadges(data);
        var results = Array.isArray(data.results) ? data.results : [];
        var featured = pickFeaturedOutcome(results);
        var skip = reducedMotion || !!(document.getElementById('mw-skip-anim') && document.getElementById('mw-skip-anim').checked);

        if (skip || !featured) {
          finishSpin(results, charSelect, featured);
          return;
        }

        audio.playSpinLaunch();
        setStatus('Đang quay... Chúc bạn nổ giải Đỏ!');

        if (currentMode === 'matrix') {
          var targetMatrixIdx = findSlotIndexForOutcome(matrixDeck, featured);
          animateMatrix(targetMatrixIdx, function () { finishSpin(results, charSelect, featured); });
        } else if (currentMode === 'circle') {
          var targetCircleIdx = findSlotIndexForOutcome(circleDeck, featured);
          animateCircle(targetCircleIdx, function () { finishSpin(results, charSelect, featured); });
        } else {
          animateStrip(featured, function () { finishSpin(results, charSelect, featured); });
        }
      })
      .catch(function () {
        // Keep the same requestToken so retrying is idempotent and cannot double-charge!
        var unit = state.unitLabel || 'Point';
        setBusy(false, 'Mất kết nối mạng tạm thời. Nhấn Quay lại để kiểm tra kết quả an toàn (không trừ trùng ' + unit + ').');
      });
  }

  function pickFeaturedOutcome(results) {
    if (!results.length) return null;
    var rank = { miss: 0, gray: 1, green: 2, purple: 3, gold: 4, red: 5 };
    var best = results[0];
    for (var i = 1; i < results.length; i++) {
      if ((rank[results[i].rarity] || 0) > (rank[best.rarity] || 0)) {
        best = results[i];
      }
    }
    return best;
  }

  function animateMatrix(targetIdx, done) {
    var len = matrixTiles.length;
    if (!len) { done(); return; }
    var loops = len >= 18 ? 1 : 2;
    var totalSteps = loops * len + targetIdx;
    var step = 0;

    function tick() {
      var activeIdx = step % len;
      matrixTiles.forEach(function (el, idx) {
        el.classList.toggle('is-cursor', idx === activeIdx);
      });
      var progress = totalSteps > 0 ? (step / totalSteps) : 1;
      audio.playTick(progress);

      if (step >= totalSteps) {
        setTimeout(done, 360);
        return;
      }
      var delay = Math.round(42 + Math.pow(progress, 2.5) * 285);
      step++;
      setTimeout(tick, delay);
    }
    tick();
  }

  function easeOutQuart(t) {
    return 1 - Math.pow(1 - t, 4);
  }

  function animateCircle(targetIdx, done) {
    var canvas = document.getElementById('mw-circle-canvas');
    if (!canvas) { done(); return; }
    var n = circleDeck.length;
    var twoPi = Math.PI * 2;
    var sliceRad = twoPi / n;
    var targetMod = (twoPi - (targetIdx * sliceRad)) % twoPi;
    var jitter = (Math.random() - 0.5) * (sliceRad * 0.42);
    var currentMod = ((wheelRotationRad % twoPi) + twoPi) % twoPi;
    var delta = twoPi * 6 + ((targetMod - currentMod + twoPi) % twoPi) + jitter;
    var startRad = wheelRotationRad;
    var durationMs = 3650;
    var startTime = performance.now();
    var lastSliceCount = Math.floor((startRad + sliceRad / 2) / sliceRad);

    function frame(now) {
      var t = Math.min(1, Math.max(0, (now - startTime) / durationMs));
      wheelRotationRad = startRad + delta * easeOutQuart(t);
      drawRadialWheel();

      var curSliceCount = Math.floor((wheelRotationRad + sliceRad / 2) / sliceRad);
      if (curSliceCount !== lastSliceCount) {
        lastSliceCount = curSliceCount;
        audio.playTick(t);
      }

      if (t < 1) {
        requestAnimationFrame(frame);
      } else {
        setTimeout(done, 160);
      }
    }
    requestAnimationFrame(frame);
  }

  function animateStrip(featured, done) {
    var track = document.getElementById('mw-strip-track');
    var viewport = document.getElementById('mw-strip-viewport') || (track ? track.parentElement : null);
    if (!track || !viewport) { done(); return; }
    while (track.firstChild) track.removeChild(track.firstChild);
    viewport.scrollLeft = 0;

    var winSlot = featured.is_win ? {
      id: featured.prize_id,
      isMiss: false,
      inStock: true,
      title: featured.title,
      rarity: featured.rarity,
      rarityLabel: (RARITY_COLOR[featured.rarity] || RARITY_COLOR.gray).label,
      percent: 0,
      icon: featured.icon_url || ''
    } : MISS_SLOT;

    // Ensure every single configured prize glides across the strip during the roll
    var totalCards = Math.max(46, circleDeck.length * 2 + 12);
    var targetIndex = totalCards - 9;
    var startOffset = Math.floor(Math.random() * circleDeck.length);
    for (var i = 0; i < totalCards; i++) {
      var slot = i === targetIndex ? winSlot : circleDeck[(startOffset + i) % circleDeck.length];
      track.appendChild(createStripCard(slot));
    }

    var cardStride = 134; // 124px card + 10px gap
    var vpWidth = viewport.clientWidth || 600;
    var centerX = 12 + targetIndex * cardStride + 62;
    var jitter = (Math.random() - 0.5) * 34;
    var targetScroll = Math.max(0, centerX - vpWidth / 2 + jitter);
    var durationMs = 3550;
    var startTime = performance.now();
    var lastCardCrossed = 0;

    function frame(now) {
      var t = Math.min(1, Math.max(0, (now - startTime) / durationMs));
      var sc = targetScroll * easeOutQuart(t);
      viewport.scrollLeft = sc;

      var curCard = Math.floor((sc + vpWidth / 2) / cardStride);
      if (curCard !== lastCardCrossed) {
        lastCardCrossed = curCard;
        audio.playTick(t);
      }

      if (t < 1) {
        requestAnimationFrame(frame);
      } else {
        setTimeout(done, 160);
      }
    }
    requestAnimationFrame(frame);
  }

  function updateWalletAndBadges(data) {
    var activePool = data.pool || state.pool || 'point';
    if (typeof data.balance === 'number') {
      if (activePool === 'ticket') {
        var tkEl = document.getElementById('mw-ticket-balance');
        if (tkEl) tkEl.textContent = formatNumber(data.balance);
        var tkShopEl = document.getElementById('mw-shop-ticket-balance');
        if (tkShopEl) tkShopEl.textContent = formatNumber(data.balance) + ' vé';
      } else {
        var balEl = document.getElementById('mw-point-balance');
        if (balEl) balEl.textContent = formatNumber(data.balance);
      }
    }
    var mailBadge = document.getElementById('mw-mail-badge');
    if (mailBadge && typeof data.unclaimed_mail_count === 'number') {
      mailBadge.textContent = String(data.unclaimed_mail_count);
    }
    if (typeof data.pity_count === 'number') {
      var mode = data.pity_mode || state.pityMode || (activePool === 'ticket' ? 'red_only' : 'gold_or_red');
      var target = typeof data.pity_target === 'number' && data.pity_target > 0
        ? data.pity_target
        : (typeof state.pityTarget === 'number' && state.pityTarget > 0 ? state.pityTarget : 150);
      var softStart = typeof data.soft_pity_start === 'number' ? data.soft_pity_start : (state.softPityStart || 0);
      var softStepBp = typeof data.soft_pity_step_bp === 'number' ? data.soft_pity_step_bp : (state.softPityStepBp || 0);
      var cnt = Math.max(0, Math.min(target, Math.round(data.pity_count)));
      state.pityMode = mode;
      state.pityTarget = target;
      state.pityCount = cnt;
      state.softPityStart = softStart;
      state.softPityStepBp = softStepBp;
      var pityCountEl = document.getElementById('mw-pity-count');
      if (pityCountEl) pityCountEl.textContent = String(cnt);
      var pityTargetEl = document.getElementById('mw-pity-target');
      if (pityTargetEl) pityTargetEl.textContent = String(target);
      var pityProg = document.getElementById('mw-pity-progress');
      if (pityProg) {
        pityProg.max = target;
        pityProg.value = cnt;
      }
      var inSoft = softStart > 0 && softStepBp > 0 && (cnt + 1) >= softStart;
      var pityBox = document.getElementById('mw-pity-box');
      if (pityBox) pityBox.classList.toggle('is-near', cnt >= target - 10 || inSoft);
      var pityRemainEl = document.getElementById('mw-pity-remain');
      if (pityRemainEl) {
        var rem = Math.max(1, target - cnt);
        if (mode === 'red_only') {
          var softHint = inSoft ? (' · Đang trong vùng tăng tỉ lệ Đỏ (+' + formatPct(((cnt + 1) - softStart + 1) * softStepBp / 100) + '%)!') : '';
          pityRemainEl.textContent = 'Còn ' + rem + ' lượt quay thật nữa chắc chắn trúng vật phẩm Đỏ (trúng Vàng không reset mốc; tự đặt lại về 0 khi nổ Đỏ)' + softHint;
        } else {
          pityRemainEl.textContent = 'Còn ' + rem + ' lượt quay thật nữa chắc chắn trúng vật phẩm Vàng hoặc Đỏ (chơi thử không tính; tự đặt lại về 0 khi trúng Vàng/Đỏ).';
        }
      }
    }
  }

  function finishSpin(results, charSelect, featured) {
    var charText = charSelect && charSelect.options[charSelect.selectedIndex]
      ? charSelect.options[charSelect.selectedIndex].text.replace(/\s*\(Lv\.\d+\)$/, '')
      : 'Nhân vật';
    var wins = results.filter(function (r) { return r.is_win; });
    var bestRarity = featured && featured.is_win ? featured.rarity : 'miss';

    audio.playResultStinger(bestRarity, wins.length > 0);

    setBusy(false, wins.length > 0
      ? ('Chúc mừng! Bạn trúng ' + wins.length + ' phần thưởng — quà đã chuyển vào Hòm thư!')
      : 'Chúc bạn may mắn lần sau! Hãy thử lại vận may nhé.');

    prependHistoryAndFame(results, charText);
    openResultModal(results, wins.length, charText, false);
  }

  function prependHistoryAndFame(results, charName) {
    var histEl = document.getElementById('mw-history-list');
    var fameEl = document.getElementById('mw-fame-list');

    if (histEl) {
      var emptyH = histEl.querySelector('.mw-muted-empty');
      if (emptyH) emptyH.remove();
      results.forEach(function (r) {
        var row = document.createElement('div');
        row.className = 'mw-history-row ' + (r.is_win ? ('is-win mw-rarity-' + r.rarity) : 'is-miss');
        var left = document.createElement('div');
        var st = document.createElement('strong');
        st.textContent = r.title;
        var sm = document.createElement('small');
        sm.textContent = 'NV: ' + charName + ' · Vừa xong';
        left.appendChild(st);
        left.appendChild(sm);
        var tag = document.createElement('span');
        tag.className = 'mw-history-tag';
        tag.textContent = r.is_win ? 'Đã gửi Hòm thư' : 'Trượt';
        row.appendChild(left);
        row.appendChild(tag);
        histEl.insertBefore(row, histEl.firstChild);
      });
    }

    if (fameEl) {
      results.forEach(function (r) {
        if (r.is_win && (r.rarity === 'gold' || r.rarity === 'red')) {
          var emptyF = fameEl.querySelector('.mw-muted-empty');
          if (emptyF) emptyF.remove();
          var fRow = document.createElement('div');
          fRow.className = 'mw-fame-row mw-rarity-' + r.rarity;
          var pal = RARITY_COLOR[r.rarity] || RARITY_COLOR.gold;
          var copy = document.createElement('div');
          copy.className = 'mw-fame-copy';
          var bName = document.createElement('strong');
          bName.textContent = charName;
          var bPrize = document.createElement('b');
          bPrize.className = 'mw-text-' + r.rarity;
          bPrize.textContent = '[' + pal.label + '] ' + r.title;
          copy.appendChild(bName);
          copy.appendChild(document.createTextNode(' vừa trúng '));
          copy.appendChild(bPrize);
          fRow.appendChild(copy);
          fameEl.insertBefore(fRow, fameEl.firstChild);
        }
      });
    }
  }

  function openResultModal(results, winCount, charName, isDemo) {
    var modal = document.getElementById('mw-result-modal');
    var grid = document.getElementById('mw-result-grid');
    var kicker = document.getElementById('mw-result-kicker');
    var title = document.getElementById('mw-result-title');
    var note = document.getElementById('mw-result-note');
    var mailLink = document.getElementById('mw-result-mail-link');
    if (!modal || !grid) return;

    if (kicker) {
      kicker.textContent = isDemo ? 'CHẾ ĐỘ CHƠI THỬ · CHỈ XEM CHO VUI' : 'KẾT QUẢ LƯỢT QUAY';
      kicker.classList.toggle('is-demo', !!isDemo);
    }
    if (mailLink) {
      mailLink.hidden = !!isDemo;
    }

    if (isDemo) {
      title.textContent = winCount > 0
        ? ('[Chơi thử] Trúng ' + winCount + '/' + results.length + ' phần quà!')
        : '[Chơi thử] Chúc bạn may mắn lần sau!';
    } else {
      title.textContent = winCount > 0
        ? ('Chúc mừng trúng ' + winCount + '/' + results.length + ' phần quà!')
        : 'Chúc bạn may mắn lần sau!';
    }
    while (grid.firstChild) grid.removeChild(grid.firstChild);

    results.forEach(function (r) {
      var card = document.createElement('div');
      card.className = 'mw-prize-card mw-rarity-' + (r.is_win ? r.rarity : 'gray');
      var core = document.createElement('div');
      core.className = 'mw-prize-card-core';
      if (!isDemo && r.is_pity) {
        var pityBadge = document.createElement('span');
        pityBadge.className = 'mw-pity-badge';
        pityBadge.textContent = '★ BẢO HIỂM ' + (typeof state.pityTarget === 'number' && state.pityTarget > 0 ? state.pityTarget : 150);
        core.appendChild(pityBadge);
      }
      if (r.icon_url) {
        var ic = document.createElement('div');
        ic.className = 'mw-prize-icon';
        var img = document.createElement('img');
        img.src = r.icon_url;
        img.width = 34;
        img.height = 34;
        img.alt = '';
        ic.appendChild(img);
        core.appendChild(ic);
      }
      var nm = document.createElement('strong');
      nm.className = 'mw-prize-name';
      nm.textContent = r.title;
      core.appendChild(nm);
      card.appendChild(core);
      grid.appendChild(card);
    });

    if (isDemo) {
      var unit = state.unitLabel || 'Point';
      note.textContent = 'Đây là lượt CHƠI THỬ giải trí xem hiệu ứng nổ hũ — không tốn ' + unit + ', không lưu dữ liệu và không nhận vật phẩm vào Hòm thư.';
    } else {
      note.textContent = winCount > 0
        ? ('Quà đã được gửi vào Hòm thư của nhân vật ' + charName + '. Vào game → Bản thân → Khác → Hòm thư (hoặc chat /thu) để nhận vào túi!')
        : 'Đừng nản chí, các mốc vật phẩm hiếm Vàng · Đỏ vẫn đang chờ chủ nhân!';
    }

    showModal(modal);
  }

  function bindTicketShopModal() {
    var shopModal = document.getElementById('mw-ticket-shop-modal');
    if (!shopModal) return;

    var openShop = function () {
      audio.unlock();
      audio.playUiTap();
      showModal(shopModal);
    };
    var openMain = document.getElementById('mw-open-ticket-shop');
    if (openMain) openMain.addEventListener('click', openShop);
    document.querySelectorAll('[data-open-ticket-shop]').forEach(function (btn) {
      btn.addEventListener('click', openShop);
    });

    var shopCfg = state.ticketShop || {};
    var price1 = typeof shopCfg.price1 === 'number' && shopCfg.price1 > 0 ? shopCfg.price1 : 10000;
    var maxCustom = typeof shopCfg.maxCustom === 'number' && shopCfg.maxCustom > 0 ? shopCfg.maxCustom : 500;
    var customInput = document.getElementById('mw-custom-ticket-qty');
    var customTotal = document.getElementById('mw-custom-ticket-total');
    var statusEl = document.getElementById('mw-buy-status');

    var syncCustomTotal = function () {
      if (!customInput || !customTotal) return;
      var q = parseInt(customInput.value || '0', 10);
      if (isNaN(q) || q < 1) {
        customTotal.textContent = '= 0đ';
        return;
      }
      if (q > maxCustom) q = maxCustom;
      customTotal.textContent = '= ' + formatNumber(q * price1) + 'đ';
    };
    if (customInput) {
      customInput.addEventListener('input', syncCustomTotal);
      syncCustomTotal();
    }

    var buying = false;
    var packBtns = document.querySelectorAll('[data-buy-pack]');
    var setBuyBusy = function (busy, msg, tone) {
      buying = busy;
      packBtns.forEach(function (b) { b.disabled = busy; });
      if (statusEl && msg) {
        statusEl.textContent = msg;
        statusEl.classList.toggle('is-ok', tone === 'ok');
        statusEl.classList.toggle('is-err', tone === 'err');
      }
    };

    packBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (buying || spinning) return;
        if (!state.loggedIn) {
          window.location.href = state.loginUrl || '/dang-nhap';
          return;
        }
        var pkg = btn.getAttribute('data-buy-pack') || '';
        var customQty = 0;
        var summaryText = '';
        if (pkg === 'single') {
          summaryText = '1 Vé Quay với giá ' + formatNumber(price1) + 'đ';
        } else if (pkg === 'pack10') {
          summaryText = (shopCfg.pack10Qty || 10) + ' Vé Quay với giá ' + formatNumber(shopCfg.price10 || 90000) + 'đ';
        } else if (pkg === 'pack50') {
          summaryText = (shopCfg.pack50Qty || 50) + ' Vé Quay với giá ' + formatNumber(shopCfg.price50 || 440000) + 'đ';
        } else if (pkg === 'custom') {
          customQty = customInput ? parseInt(customInput.value || '0', 10) : 0;
          if (isNaN(customQty) || customQty < 1 || customQty > maxCustom) {
            setBuyBusy(false, 'Vui lòng nhập số lượng từ 1 đến ' + formatNumber(maxCustom) + ' vé.', 'err');
            return;
          }
          summaryText = formatNumber(customQty) + ' Vé Quay với giá ' + formatNumber(customQty * price1) + 'đ';
        } else {
          return;
        }

        if (typeof window.confirm === 'function' && !window.confirm('Xác nhận mua ' + summaryText + ' (trừ trực tiếp số dư Ví VNĐ)?')) {
          return;
        }

        audio.unlock();
        setBuyBusy(true, 'Đang xử lý thanh toán VNĐ và cộng Vé Quay...', '');

        fetch(state.buyEndpoint || '/api/lucky-wheel-buy-ticket', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            csrf: state.csrf,
            package_key: pkg,
            custom_qty: customQty,
            request_token: state.buyToken || state.requestToken
          })
        })
          .then(function (res) {
            return res.json().then(function (body) { return { status: res.status, body: body }; });
          })
          .then(function (pack) {
            var data = pack.body || {};
            if (data.login_required) {
              window.location.href = state.loginUrl || '/dang-nhap';
              return;
            }
            if (data.next_token) {
              state.buyToken = data.next_token;
            }
            if (!data.ok) {
              setBuyBusy(false, data.error || 'Không thể mua Vé Quay lúc này.', 'err');
              return;
            }
            if (typeof data.ticket_balance === 'number') {
              var tkMain = document.getElementById('mw-ticket-balance');
              if (tkMain) tkMain.textContent = formatNumber(data.ticket_balance);
              var tkShop = document.getElementById('mw-shop-ticket-balance');
              if (tkShop) tkShop.textContent = formatNumber(data.ticket_balance) + ' vé';
            }
            if (typeof data.vnd_balance === 'number') {
              var vndMain = document.getElementById('mw-vnd-balance');
              if (vndMain) vndMain.textContent = formatNumber(data.vnd_balance) + 'đ';
              var vndShop = document.getElementById('mw-shop-vnd-balance');
              if (vndShop) vndShop.textContent = formatNumber(data.vnd_balance) + 'đ';
            }
            audio.playToggleOnChime();
            setBuyBusy(false, 'Mua thành công +' + formatNumber(data.tickets_added || 0) + ' Vé Quay! Bạn có thể đóng cửa sổ và quay ngay.', 'ok');
          })
          .catch(function () {
            // Preserve buyToken on network error for idempotent retry without double debit
            setBuyBusy(false, 'Mất kết nối mạng tạm thời. Vui lòng tải lại trang kiểm tra số dư trước khi mua lại.', 'err');
          });
      });
    });
  }

  function bindSimpleModals() {
    var oddsBtn = document.getElementById('mw-open-odds');
    var oddsModal = document.getElementById('mw-odds-modal');
    if (oddsBtn && oddsModal) {
      oddsBtn.addEventListener('click', function () {
        audio.unlock();
        audio.playUiTap();
        showModal(oddsModal);
      });
    }
    document.querySelectorAll('[data-modal-close]').forEach(function (el) {
      el.addEventListener('click', function () {
        var m = el.closest('.mw-modal');
        if (m) m.setAttribute('hidden', 'hidden');
      });
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        document.querySelectorAll('.mw-modal:not([hidden])').forEach(function (m) {
          m.setAttribute('hidden', 'hidden');
        });
      }
    });
  }

  function showModal(modal) {
    modal.removeAttribute('hidden');
    var btn = modal.querySelector('button, a');
    if (btn) btn.focus();
  }

  function setStatus(msg) {
    var st = document.getElementById('mw-status-line');
    if (st) st.textContent = msg;
  }

  function formatNumber(n) {
    return String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function bindSoundToggle(audioCtrl) {
    var btn = document.getElementById('mw-sound-toggle');
    var iconEl = document.getElementById('mw-sound-icon');
    var labelEl = document.getElementById('mw-sound-label');
    if (!btn) return;

    function renderToggleState() {
      var muted = audioCtrl.isMuted();
      btn.classList.toggle('is-on', !muted);
      btn.classList.toggle('is-muted', muted);
      btn.setAttribute('aria-pressed', muted ? 'false' : 'true');
      if (iconEl) iconEl.textContent = muted ? '🔇' : '🔊';
      if (labelEl) labelEl.textContent = muted ? 'Âm thanh: TẮT' : 'Âm thanh: BẬT';
    }

    renderToggleState();
    btn.addEventListener('click', function () {
      var nextMuted = !audioCtrl.isMuted();
      audioCtrl.setMuted(nextMuted);
      renderToggleState();
      if (!nextMuted) {
        audioCtrl.unlock();
        audioCtrl.playToggleOnChime();
      }
    });
  }

  /**
   * Procedural Web Audio SFX Engine (zero external media files, 100% CSP safe, <1ms latency).
   * Layered synthesis with soft master limiter (-6 dB headroom) and micro-pitch variation.
   */
  function createWheelAudioController() {
    var STORAGE_KEY = 'kp_wheel_sound_muted';
    var muted = false;
    try {
      muted = localStorage.getItem(STORAGE_KEY) === '1';
    } catch (e) {}

    var ctx = null;
    var master = null;
    var lastTickAt = 0;

    function ensureContext() {
      if (muted) return null;
      var AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return null;
      if (!ctx) {
        try {
          ctx = new AudioCtx();
          master = ctx.createGain();
          master.gain.value = muted ? 0 : 0.3;
          if (ctx.createDynamicsCompressor) {
            var comp = ctx.createDynamicsCompressor();
            comp.threshold.value = -14;
            comp.ratio.value = 6;
            master.connect(comp);
            comp.connect(ctx.destination);
          } else {
            master.connect(ctx.destination);
          }
        } catch (e) {
          ctx = null;
          master = null;
        }
      }
      if (ctx && ctx.state === 'suspended') {
        try { ctx.resume(); } catch (e) {}
      }
      return ctx;
    }

    function playNote(type, freqStart, freqEnd, startOffset, duration, peakGain) {
      var ac = ensureContext();
      if (!ac || !master || muted) return;
      try {
        var t0 = ac.currentTime + Math.max(0, startOffset || 0);
        var osc = ac.createOscillator();
        var g = ac.createGain();
        osc.type = type || 'triangle';
        osc.frequency.setValueAtTime(freqStart, t0);
        if (freqEnd && freqEnd !== freqStart) {
          osc.frequency.exponentialRampToValueAtTime(Math.max(30, freqEnd), t0 + duration);
        }
        g.gain.setValueAtTime(0.0001, t0);
        g.gain.linearRampToValueAtTime(peakGain, t0 + Math.min(0.012, duration * 0.25));
        g.gain.exponentialRampToValueAtTime(0.0001, t0 + duration);
        osc.connect(g);
        g.connect(master);
        osc.start(t0);
        osc.stop(t0 + duration + 0.015);
      } catch (e) {}
    }

    return {
      isMuted: function () { return muted; },
      setMuted: function (m) {
        muted = !!m;
        try { localStorage.setItem(STORAGE_KEY, muted ? '1' : '0'); } catch (e) {}
        if (ctx && master) {
          try {
            master.gain.setValueAtTime(muted ? 0 : 0.3, ctx.currentTime);
          } catch (e) {
            master.gain.value = muted ? 0 : 0.3;
          }
        }
      },
      unlock: function () {
        ensureContext();
      },
      playUiTap: function () {
        playNote('triangle', 680, 440, 0, 0.038, 0.22);
      },
      playToggleOnChime: function () {
        playNote('triangle', 523.25, 523.25, 0, 0.09, 0.28);
        playNote('triangle', 783.99, 783.99, 0.06, 0.14, 0.32);
      },
      playSpinLaunch: function () {
        playNote('triangle', 230, 620, 0, 0.19, 0.35);
        playNote('sine', 460, 980, 0.03, 0.18, 0.22);
      },
      playTick: function (progress) {
        if (muted) return;
        var nowMs = (typeof performance !== 'undefined' && performance.now) ? performance.now() : Date.now();
        if (nowMs - lastTickAt < 30) return;
        lastTickAt = nowMs;
        var p = Math.min(1, Math.max(0, progress || 0));
        var variance = 1 + (Math.random() - 0.5) * 0.045;
        // Subtle pitch rise toward final stop builds tension naturally
        var baseFreq = (740 + p * 320) * variance;
        playNote('triangle', baseFreq, baseFreq * 0.56, 0, 0.036, 0.26 + p * 0.12);
        playNote('sine', baseFreq * 1.95, baseFreq * 1.2, 0, 0.02, 0.1);
      },
      playResultStinger: function (rarity, hasWin) {
        if (muted) return;
        if (!hasWin || rarity === 'miss') {
          // Gentle 2-note marimba cadence (warm, non-harsh)
          playNote('triangle', 329.63, 320, 0, 0.14, 0.26);
          playNote('triangle', 261.63, 248, 0.12, 0.22, 0.24);
          return;
        }
        if (rarity === 'red' || rarity === 'gold') {
          // Epic Jackpot ("No Hu") multi-layer treasure fanfare
          var fanfare = [523.25, 659.25, 783.99, 1046.5, 1318.51, 1567.98];
          playNote('triangle', 130.81, 130.81, 0, 0.65, 0.3);
          for (var i = 0; i < fanfare.length; i++) {
            var dur = i === fanfare.length - 1 ? 0.52 : 0.13;
            playNote('triangle', fanfare[i], fanfare[i], i * 0.075, dur, 0.38);
            playNote('sine', fanfare[i] * 2, fanfare[i] * 2, i * 0.075 + 0.01, dur * 0.85, 0.16);
          }
          return;
        }
        if (rarity === 'purple') {
          var rareNotes = [523.25, 659.25, 783.99, 987.77, 1046.5];
          for (var j = 0; j < rareNotes.length; j++) {
            playNote('triangle', rareNotes[j], rareNotes[j], j * 0.07, j === 4 ? 0.38 : 0.12, 0.34);
          }
          return;
        }
        // Common / Elite (Gray / Green): crisp 3-note RPG item pickup chime
        playNote('triangle', 523.25, 523.25, 0, 0.1, 0.3);
        playNote('triangle', 659.25, 659.25, 0.07, 0.11, 0.3);
        playNote('triangle', 783.99, 783.99, 0.14, 0.28, 0.34);
      }
    };
  }
})();
