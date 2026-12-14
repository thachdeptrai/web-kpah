/*! KPAH 3-Mode Lucky Wheel Controller (Matrix RPG, Radial Wheel, Gacha Strip) */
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
    title: 'Chúc may mắn lần sau',
    rarity: 'miss',
    rarityLabel: 'Trượt',
    icon: ''
  };

  var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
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

  // Build balanced 12-slot deck (used by Matrix 4x4 perimeter and Radial Wheel wedges)
  var deck = buildBalancedDeck(prizes, 12);

  // Preload icons for Canvas wheel
  deck.forEach(function (slot) {
    if (slot.icon && !iconCache[slot.icon]) {
      var img = new Image();
      img.onload = function () {
        if (currentMode === 'circle') drawRadialWheel();
      };
      img.src = slot.icon;
      iconCache[slot.icon] = img;
    }
  });

  // 1. Initialize all 3 UIs
  var matrixTiles = renderMatrixBoard(deck);
  drawRadialWheel();
  renderInitialStrip(deck);
  applyMode(currentMode);

  // 2. Mode switcher tabs
  var modeBtns = document.querySelectorAll('[data-wheel-mode]');
  modeBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (spinning) return;
      var m = btn.getAttribute('data-wheel-mode');
      if (m) applyMode(m);
    });
  });

  // 3. Spin triggers (x1 / x10 / hub)
  var triggers = document.querySelectorAll('[data-spin-trigger]');
  triggers.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var cnt = parseInt(btn.getAttribute('data-spin-trigger') || '1', 10) === 10 ? 10 : 1;
      handleSpin(cnt);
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

  function buildBalancedDeck(sourcePrizes, targetSize) {
    var list = sourcePrizes.slice(0, targetSize - 1);
    var out = [];
    var missCount = Math.max(1, targetSize - list.length);
    var step = Math.max(1, Math.floor(targetSize / missCount));
    var pIdx = 0;
    for (var i = 0; i < targetSize; i++) {
      if ((i % step === 0 && missCount > 0) || pIdx >= list.length) {
        if (missCount > 0) {
          out.push(MISS_SLOT);
          missCount--;
          continue;
        }
      }
      out.push(list[pIdx++]);
    }
    while (out.length < targetSize) out.push(MISS_SLOT);
    return out;
  }

  // 4x4 perimeter coordinates in clockwise order (12 slots via CSS Grid classes)
  function renderMatrixBoard(slots) {
    var board = document.getElementById('mw-matrix-board');
    if (!board) return [];
    while (board.firstChild) board.removeChild(board.firstChild);
    var els = [];
    for (var i = 0; i < 12; i++) {
      var s = slots[i % slots.length];
      var tile = document.createElement('div');
      tile.className = 'mw-tile mw-pos-' + i + ' mw-r-' + s.rarity;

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

      board.appendChild(tile);
      els.push(tile);
    }

    var center = document.createElement('div');
    center.className = 'mw-matrix-center';
    var centerStrong = document.createElement('strong');
    centerStrong.textContent = 'KHO BÁU KPAH';
    var centerSmall = document.createElement('small');
    centerSmall.textContent = '5 Bậc Viền Độ Hiếm · Quà gửi thẳng Hòm Thư';
    center.appendChild(centerStrong);
    center.appendChild(centerSmall);
    board.appendChild(center);
    return els;
  }

  function drawRadialWheel() {
    var canvas = document.getElementById('mw-circle-canvas');
    if (!canvas || !canvas.getContext) return;
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    var cssSize = 440;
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
    var n = deck.length;
    var arc = (Math.PI * 2) / n;
    // Slice 0 centered at top (-PI/2) plus live canvas rotation
    var startOffset = -Math.PI / 2 - arc / 2 + wheelRotationRad;

    for (var i = 0; i < n; i++) {
      var s = deck[i];
      var pal = RARITY_COLOR[s.rarity] || RARITY_COLOR.gray;
      var a0 = startOffset + i * arc;
      var a1 = a0 + arc;

      ctx.beginPath();
      ctx.moveTo(cx, cy);
      ctx.arc(cx, cy, radius, a0, a1);
      ctx.closePath();
      ctx.fillStyle = pal.fill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = 'rgba(255,255,255,0.14)';
      ctx.stroke();

      // Outer rarity color band
      ctx.beginPath();
      ctx.arc(cx, cy, radius - 4, a0 + 0.02, a1 - 0.02);
      ctx.lineWidth = 7;
      ctx.strokeStyle = pal.stroke;
      ctx.stroke();

      // Label & icon along slice bisector
      ctx.save();
      ctx.translate(cx, cy);
      ctx.rotate(a0 + arc / 2);

      var cachedImg = s.icon ? iconCache[s.icon] : null;
      if (cachedImg && cachedImg.complete && cachedImg.naturalWidth > 0) {
        ctx.imageSmoothingEnabled = false;
        ctx.drawImage(cachedImg, radius - 58, -14, 28, 28);
      } else {
        ctx.fillStyle = '#fde68a';
        ctx.font = 'bold 16px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(s.isMiss ? '🍀' : '✦', radius - 44, 0);
      }

      ctx.fillStyle = '#f8fafc';
      ctx.font = '700 11px "Be Vietnam Pro", sans-serif';
      ctx.textAlign = 'right';
      ctx.textBaseline = 'middle';
      var shortName = s.title.length > 14 ? s.title.slice(0, 13) + '…' : s.title;
      ctx.fillText(shortName, radius - 66, 0);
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
    for (var i = 0; i < 18; i++) {
      track.appendChild(createStripCard(slots[i % slots.length]));
    }
  }

  function createStripCard(slot) {
    var div = document.createElement('div');
    div.className = 'mw-strip-card mw-r-' + slot.rarity;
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

  function findDeckIndexForOutcome(outcome) {
    var candidates = [];
    for (var i = 0; i < deck.length; i++) {
      if (!outcome.is_win && deck[i].isMiss) {
        candidates.push(i);
      } else if (outcome.is_win && deck[i].id === outcome.prize_id) {
        candidates.push(i);
      }
    }
    if (!candidates.length) {
      for (var j = 0; j < deck.length; j++) {
        if (deck[j].rarity === outcome.rarity) candidates.push(j);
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
    var st = document.getElementById('mw-status-line');
    if (st && message) st.textContent = message;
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
          finishSpin(results, charSelect);
          return;
        }

        setStatus('Đang quay... Chúc bạn nổ giải Đỏ!');
        var targetIdx = findDeckIndexForOutcome(featured);

        if (currentMode === 'matrix') {
          animateMatrix(targetIdx, function () { finishSpin(results, charSelect); });
        } else if (currentMode === 'circle') {
          animateCircle(targetIdx, function () { finishSpin(results, charSelect); });
        } else {
          animateStrip(featured, function () { finishSpin(results, charSelect); });
        }
      })
      .catch(function () {
        // Keep the same requestToken so retrying is idempotent and cannot double-charge!
        setBusy(false, 'Mất kết nối mạng tạm thời. Nhấn Quay lại để kiểm tra kết quả an toàn (không trừ trùng Point).');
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
    if (!matrixTiles.length) { done(); return; }
    var totalSteps = 24 + targetIdx;
    var step = 0;

    function tick() {
      matrixTiles.forEach(function (el, idx) {
        el.classList.toggle('is-cursor', idx === (step % matrixTiles.length));
      });
      if (step >= totalSteps) {
        setTimeout(done, 360);
        return;
      }
      var progress = step / totalSteps;
      var delay = Math.round(45 + Math.pow(progress, 2.4) * 290);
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
    var twoPi = Math.PI * 2;
    var sliceRad = twoPi / deck.length;
    var targetMod = (twoPi - (targetIdx * sliceRad)) % twoPi;
    var jitter = (Math.random() - 0.5) * (sliceRad * 0.45);
    var currentMod = ((wheelRotationRad % twoPi) + twoPi) % twoPi;
    var delta = twoPi * 6 + ((targetMod - currentMod + twoPi) % twoPi) + jitter;
    var startRad = wheelRotationRad;
    var durationMs = 3600;
    var startTime = performance.now();

    function frame(now) {
      var t = Math.min(1, Math.max(0, (now - startTime) / durationMs));
      wheelRotationRad = startRad + delta * easeOutQuart(t);
      drawRadialWheel();
      if (t < 1) {
        requestAnimationFrame(frame);
      } else {
        setTimeout(done, 150);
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
      title: featured.title,
      rarity: featured.rarity,
      icon: featured.icon_url || ''
    } : MISS_SLOT;

    var targetIndex = 34;
    for (var i = 0; i < 44; i++) {
      var slot = i === targetIndex ? winSlot : deck[Math.floor(Math.random() * deck.length)];
      track.appendChild(createStripCard(slot));
    }

    var cardStride = 126; // 116px + 10px gap
    var vpWidth = viewport.clientWidth || 600;
    var centerX = 12 + targetIndex * cardStride + 58;
    var jitter = (Math.random() - 0.5) * 34;
    var targetScroll = Math.max(0, centerX - vpWidth / 2 + jitter);
    var durationMs = 3500;
    var startTime = performance.now();

    function frame(now) {
      var t = Math.min(1, Math.max(0, (now - startTime) / durationMs));
      viewport.scrollLeft = targetScroll * easeOutQuart(t);
      if (t < 1) {
        requestAnimationFrame(frame);
      } else {
        setTimeout(done, 150);
      }
    }
    requestAnimationFrame(frame);
  }

  function updateWalletAndBadges(data) {
    var balEl = document.getElementById('mw-point-balance');
    if (balEl && typeof data.balance === 'number') {
      balEl.textContent = formatNumber(data.balance);
    }
    var mailBadge = document.getElementById('mw-mail-badge');
    if (mailBadge && typeof data.unclaimed_mail_count === 'number') {
      mailBadge.textContent = String(data.unclaimed_mail_count);
    }
  }

  function finishSpin(results, charSelect) {
    var charText = charSelect && charSelect.options[charSelect.selectedIndex]
      ? charSelect.options[charSelect.selectedIndex].text.replace(/\s*\(Lv\.\d+\)$/, '')
      : 'Nhân vật';
    var wins = results.filter(function (r) { return r.is_win; });
    setBusy(false, wins.length > 0
      ? ('Chúc mừng! Bạn trúng ' + wins.length + ' phần thưởng — quà đã chuyển vào Hòm thư!')
      : 'Chúc bạn may mắn lần sau! Hãy thử lại vận may nhé.');

    prependHistoryAndFame(results, charText);
    openResultModal(results, wins.length, charText);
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
        if (r.is_win && (r.rarity === 'purple' || r.rarity === 'gold' || r.rarity === 'red')) {
          var emptyF = fameEl.querySelector('.mw-muted-empty');
          if (emptyF) emptyF.remove();
          var fRow = document.createElement('div');
          fRow.className = 'mw-fame-row mw-rarity-' + r.rarity;
          var pal = RARITY_COLOR[r.rarity] || RARITY_COLOR.purple;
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

  function openResultModal(results, winCount, charName) {
    var modal = document.getElementById('mw-result-modal');
    var grid = document.getElementById('mw-result-grid');
    var title = document.getElementById('mw-result-title');
    var note = document.getElementById('mw-result-note');
    if (!modal || !grid) return;

    title.textContent = winCount > 0
      ? ('Chúc mừng trúng ' + winCount + '/' + results.length + ' phần quà!')
      : 'Chúc bạn may mắn lần sau!';
    while (grid.firstChild) grid.removeChild(grid.firstChild);

    results.forEach(function (r) {
      var card = document.createElement('div');
      card.className = 'mw-prize-card mw-rarity-' + (r.is_win ? r.rarity : 'gray');
      var core = document.createElement('div');
      core.className = 'mw-prize-card-core';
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

    note.textContent = winCount > 0
      ? ('Quà đã được gửi vào Hòm thư của nhân vật ' + charName + '. Vào game → Bản thân → Khác → Hòm thư (hoặc chat /thu) để nhận vào túi!')
      : 'Đừng nản chí, các mốc vật phẩm hiếm Tím · Vàng · Đỏ vẫn đang chờ chủ nhân!';

    showModal(modal);
  }

  function bindSimpleModals() {
    var oddsBtn = document.getElementById('mw-open-odds');
    var oddsModal = document.getElementById('mw-odds-modal');
    if (oddsBtn && oddsModal) {
      oddsBtn.addEventListener('click', function () { showModal(oddsModal); });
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
})();
