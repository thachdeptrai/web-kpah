/*! Admin Visual Catalog Picker & Rarity Preview for Lucky Wheel & Web Mailbox */
(function () {
  'use strict';

  var catalogEl = document.getElementById('awm-catalog-json');
  var catalog = { potions: [], gems: [], items: [] };
  if (catalogEl) {
    try { catalog = JSON.parse(catalogEl.textContent || '{}'); } catch (e) {}
  }

  // 1. Live Percentage Sum Checker on Lucky Wheel Config Form
  var pctInputs = document.querySelectorAll('[data-wheel-pct]');
  var sumOut = document.getElementById('awm-pct-sum');
  if (pctInputs.length && sumOut) {
    var updateSum = function () {
      var total = 0;
      pctInputs.forEach(function (inp) {
        var v = parseFloat(String(inp.value || '0').replace(',', '.'));
        if (!isNaN(v)) total += v;
      });
      var rounded = Math.round(total * 100) / 100;
      sumOut.textContent = rounded.toFixed(2) + '%';
      sumOut.className = Math.abs(rounded - 100) < 0.001 ? 'awm-sum-ok' : 'awm-sum-bad';
    };
    pctInputs.forEach(function (inp) { inp.addEventListener('input', updateSum); });
    updateSum();
  }

  // 2. Lucky Wheel Prize Form Picker & Live Rarity Border Preview
  var kindSel = document.getElementById('awm-reward-kind');
  var raritySel = document.getElementById('awm-rarity');
  var refInput = document.getElementById('awm-ref-id');
  var titleInput = document.getElementById('awm-title');
  var amountInput = document.getElementById('awm-amount');
  var pickerWrap = document.getElementById('awm-picker-wrap');
  var searchInput = document.getElementById('awm-picker-search');
  var resultsBox = document.getElementById('awm-picker-results');
  var itemOptsWrap = document.getElementById('awm-item-opts');
  var attrBuilderWrap = document.getElementById('awm-attr-builder');
  var previewTile = document.getElementById('awm-preview-tile');
  var previewName = document.getElementById('awm-preview-name');

  var currentIconUrl = previewTile ? (previewTile.getAttribute('data-icon') || '') : '';

  if (kindSel && resultsBox) {
    var syncKindUi = function () {
      var kind = kindSel.value;
      var needsRef = kind === 'potion' || kind === 'gem' || kind === 'item';
      if (pickerWrap) pickerWrap.hidden = !needsRef;
      if (itemOptsWrap) itemOptsWrap.hidden = !(kind === 'item' || kind === 'gem');
      if (attrBuilderWrap) attrBuilderWrap.hidden = kind !== 'item';
      if (!needsRef) currentIconUrl = '';
      renderSearchList();
      updatePreview();
    };

    var renderSearchList = function () {
      var kind = kindSel.value;
      var pool = kind === 'potion' ? (catalog.potions || [])
        : (kind === 'gem' ? (catalog.gems || []) : (kind === 'item' ? (catalog.items || []) : []));
      while (resultsBox.firstChild) resultsBox.removeChild(resultsBox.firstChild);
      if (!pool.length) return;

      var q = searchInput ? String(searchInput.value || '').trim().toLowerCase() : '';
      var curId = refInput ? parseInt(refInput.value || '-1', 10) : -1;
      var matches = [];
      for (var i = 0; i < pool.length && matches.length < 60; i++) {
        var it = pool[i];
        if (!q || String(it.id) === q || (it.name && it.name.toLowerCase().indexOf(q) !== -1)) {
          matches.push(it);
        }
      }

      matches.forEach(function (it) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'awm-pick-item' + (it.id === curId ? ' is-picked' : '');
        if (it.icon) {
          var img = document.createElement('img');
          img.src = it.icon;
          img.width = 24;
          img.height = 24;
          img.alt = '';
          btn.appendChild(img);
        }
        var sp = document.createElement('span');
        sp.textContent = '#' + it.id + ' · ' + it.name + (it.level ? (' (Lv.' + it.level + ')') : '');
        btn.appendChild(sp);
        btn.addEventListener('click', function () {
          if (refInput) refInput.value = String(it.id);
          currentIconUrl = it.icon || '';
          if (titleInput && !titleInput.value.trim()) {
            var qty = amountInput ? parseInt(amountInput.value || '1', 10) : 1;
            titleInput.value = (qty > 1 ? (qty + '× ') : '') + it.name;
          }
          renderSearchList();
          updatePreview();
        });
        resultsBox.appendChild(btn);
      });
    };

    var updatePreview = function () {
      if (!previewTile) return;
      var rar = raritySel ? raritySel.value : 'gray';
      previewTile.setAttribute('data-rarity', rar);
      while (previewTile.firstChild) previewTile.removeChild(previewTile.firstChild);
      if (currentIconUrl) {
        var img = document.createElement('img');
        img.src = currentIconUrl;
        img.width = 36;
        img.height = 36;
        img.alt = '';
        previewTile.appendChild(img);
      } else {
        var b = document.createElement('b');
        b.className = 'awm-preview-glyph';
        b.textContent = '✦';
        previewTile.appendChild(b);
      }
      if (previewName) {
        var t = titleInput && titleInput.value.trim() ? titleInput.value.trim() : 'Tên hiển thị tự động theo vật phẩm';
        previewName.textContent = t;
      }
    };

    kindSel.addEventListener('change', syncKindUi);
    if (raritySel) raritySel.addEventListener('change', updatePreview);
    if (titleInput) titleInput.addEventListener('input', updatePreview);
    if (searchInput) searchInput.addEventListener('input', renderSearchList);
    syncKindUi();
  }

  // 3. Quick Catalog Helper on Admin Mailbox Page (/quan-tri/hom-thu)
  var mailSearchKind = document.getElementById('awm-mail-kind');
  var mailSearchQuery = document.getElementById('awm-mail-query');
  var mailSearchOut = document.getElementById('awm-mail-results');
  if (mailSearchKind && mailSearchOut) {
    var renderMailHelper = function () {
      var k = mailSearchKind.value;
      var pool = k === 'potion' ? (catalog.potions || []) : (k === 'gem' ? (catalog.gems || []) : (catalog.items || []));
      var q = mailSearchQuery ? String(mailSearchQuery.value || '').trim().toLowerCase() : '';
      while (mailSearchOut.firstChild) mailSearchOut.removeChild(mailSearchOut.firstChild);
      var shown = 0;
      for (var i = 0; i < pool.length && shown < 48; i++) {
        var it = pool[i];
        if (q && String(it.id) !== q && (!it.name || it.name.toLowerCase().indexOf(q) === -1)) continue;
        shown++;
        (function (entry) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'awm-pick-item';
          if (entry.icon) {
            var img = document.createElement('img');
            img.src = entry.icon;
            img.width = 22;
            img.height = 22;
            img.alt = '';
            btn.appendChild(img);
          }
          var sp = document.createElement('span');
          sp.textContent = '#' + entry.id + ' · ' + entry.name;
          btn.appendChild(sp);
          btn.addEventListener('click', function () {
            if (k === 'potion') {
              var pid = document.getElementById('awm-pot-id');
              var pq = document.getElementById('awm-pot-qty');
              if (pid) pid.value = String(entry.id);
              if (pq && (!pq.value || pq.value === '0')) pq.value = '1';
            } else if (k === 'gem') {
              var gid = document.getElementById('awm-gem-id');
              var gq = document.getElementById('awm-gem-qty');
              if (gid) gid.value = String(entry.id);
              if (gq && (!gq.value || gq.value === '0')) gq.value = '1';
            } else {
              var iid = document.getElementById('awm-item-id');
              if (iid) iid.value = String(entry.id);
            }
          });
          mailSearchOut.appendChild(btn);
        })(it);
      }
    };
    mailSearchKind.addEventListener('change', renderMailHelper);
    if (mailSearchQuery) mailSearchQuery.addEventListener('input', renderMailHelper);
    renderMailHelper();
  }

  // Mode toggle on Admin Mailbox (Single char vs Global)
  var scopeRadios = document.querySelectorAll('input[name="send_scope"]');
  if (scopeRadios.length) {
    var syncScope = function () {
      var isGlobal = false;
      scopeRadios.forEach(function (r) { if (r.checked && r.value === 'global') isGlobal = true; });
      var charBox = document.getElementById('awm-target-char-wrap');
      var globalBox = document.getElementById('awm-global-cond-wrap');
      if (charBox) charBox.hidden = isGlobal;
      if (globalBox) globalBox.hidden = !isGlobal;
    };
    scopeRadios.forEach(function (r) { r.addEventListener('change', syncScope); });
    syncScope();
  }

  // 4. Visual Item Attribute Builder on Lucky Wheel Prize Form
  var attrSelect = document.getElementById('awm-attr-select');
  var attrVal = document.getElementById('awm-attr-val');
  var attrAddBtn = document.getElementById('awm-attr-add-btn');
  var attrChips = document.getElementById('awm-attr-chips');
  var attrInput = document.getElementById('awm-item-attr');
  if (attrInput && attrChips) {
    var attrMap = {};
    (catalog.attributes || []).forEach(function (a) { attrMap[String(a.id)] = a; });

    var parseAttrPairs = function (raw) {
      var out = [];
      var seen = {};
      String(raw || '').split(/[;,|]/).forEach(function (chunk) {
        var t = chunk.trim();
        if (!t) return;
        var bits = t.split(/[-=]/);
        if (bits.length !== 2) return;
        var aid = parseInt(bits[0].trim(), 10);
        var val = parseInt(bits[1].trim(), 10);
        if (isNaN(aid) || isNaN(val) || aid < 0 || aid > 122 || val < 1 || seen[aid]) return;
        seen[aid] = true;
        out.push({ id: aid, val: val });
      });
      return out.slice(0, 12);
    };

    var writeAttrPairs = function (pairs) {
      attrInput.value = pairs.map(function (p) { return p.id + '-' + p.val; }).join(';');
      renderAttrChips();
    };

    var renderAttrChips = function () {
      while (attrChips.firstChild) attrChips.removeChild(attrChips.firstChild);
      var pairs = parseAttrPairs(attrInput.value);
      pairs.forEach(function (p) {
        var chip = document.createElement('span');
        chip.className = 'awm-attr-chip';
        var meta = attrMap[String(p.id)];
        var mult = meta && meta.display_multiplier ? meta.display_multiplier : 1;
        var pct = meta && meta.percent ? '%' : '';
        var label = meta ? ('#' + p.id + ' ' + meta.name + ' +' + (p.val * mult) + pct) : ('Option #' + p.id + ' +' + p.val);
        var txt = document.createElement('span');
        txt.textContent = label;
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'awm-attr-chip-rm';
        rm.textContent = '×';
        rm.setAttribute('aria-label', 'Xóa ' + label);
        rm.addEventListener('click', function () {
          writeAttrPairs(parseAttrPairs(attrInput.value).filter(function (x) { return x.id !== p.id; }));
        });
        chip.appendChild(txt);
        chip.appendChild(rm);
        attrChips.appendChild(chip);
      });
    };

    if (attrAddBtn && attrSelect && attrVal) {
      attrAddBtn.addEventListener('click', function () {
        var aid = parseInt(attrSelect.value || '-1', 10);
        var val = parseInt(attrVal.value || '0', 10);
        if (isNaN(aid) || aid < 0 || isNaN(val) || val < 1) return;
        var pairs = parseAttrPairs(attrInput.value).filter(function (x) { return x.id !== aid; });
        if (pairs.length >= 12) return;
        pairs.push({ id: aid, val: val });
        writeAttrPairs(pairs);
        attrVal.value = '';
      });
    }
    attrInput.addEventListener('input', renderAttrChips);
    renderAttrChips();
  }

  // 5. Live Pity & VNĐ Cost Estimator on Lucky Wheel Config Form
  var estLine = document.getElementById('awm-est-line');
  var cfgMode = document.getElementById('cfg-pity-mode');
  var cfgTarget = document.getElementById('cfg-pity-target');
  var cfgSoftStart = document.getElementById('cfg-soft-start');
  var cfgSoftStep = document.getElementById('cfg-soft-step');
  var cfgGoldPct = document.getElementById('cfg-gold-pct');
  var cfgRedPct = document.getElementById('cfg-red-pct');
  var cfgX1 = document.getElementById('cfg-x1');
  var cfgX10 = document.getElementById('cfg-x10');

  if (estLine && cfgMode && cfgTarget && cfgRedPct) {
    var fmtInt = function (n) {
      return String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    };
    var parseFloatVn = function (el) {
      if (!el) return 0;
      var v = parseFloat(String(el.value || '0').replace(',', '.'));
      return isNaN(v) ? 0 : Math.max(0, v);
    };
    var updateEstimator = function () {
      var mode = cfgMode.value || 'red_only';
      var pityTarget = Math.max(0, parseInt(cfgTarget.value || '0', 10) || 0);
      var softStart = Math.max(0, parseInt(cfgSoftStart ? cfgSoftStart.value : '0', 10) || 0);
      var softStep = Math.min(100, parseFloatVn(cfgSoftStep)) / 100;
      var goldP = Math.min(100, parseFloatVn(cfgGoldPct)) / 100;
      var redP = Math.min(100, parseFloatVn(cfgRedPct)) / 100;
      var baseP = mode === 'gold_or_red' ? Math.min(1, goldP + redP) : redP;
      var pityOn = mode !== 'off' && pityTarget > 0;

      if (!pityOn && baseP <= 0) {
        estLine.textContent = 'Tỉ lệ và bảo hiểm đều bằng 0% (không thể nổ).';
        return;
      }

      var expSpins = 0;
      var median = null;
      var early30 = 0;
      if (pityOn) {
        var maxN = Math.min(2000, pityTarget);
        var surv = 1;
        for (var k = 1; k <= maxN; k++) {
          var p = k === pityTarget ? 1 : baseP;
          if (k !== pityTarget && softStart > 0 && softStep > 0 && k >= softStart) {
            p = Math.min(1, p + (k - softStart + 1) * softStep);
          }
          var hit = surv * p;
          expSpins += k * hit;
          surv *= (1 - p);
          var cdf = 1 - surv;
          if (median === null && cdf >= 0.5) median = k;
          if (k === 30) early30 = cdf * 100;
        }
        if (maxN < 30) early30 = (1 - surv) * 100;
        if (median === null) median = maxN;
      } else {
        expSpins = 1 / baseP;
        median = Math.ceil(Math.log(0.5) / Math.log(Math.max(1e-9, 1 - baseP)));
        early30 = (1 - Math.pow(1 - baseP, 30)) * 100;
      }

      var targetTxt = mode === 'gold_or_red' ? 'Vàng/Đỏ' : 'Đỏ';
      var line = 'Trung bình ' + (Math.round(expSpins * 10) / 10).toFixed(1).replace('.', ',') + ' lượt / 1 lần nổ ' + targetTxt
        + ' (50% nổ quanh lượt ' + median + (pityOn ? (' · Trần tối đa ' + pityTarget + ' lượt') : '') + ').';

      if (catalog.pool === 'ticket' && catalog.ticketShop) {
        var ts = catalog.ticketShop;
        var c1 = Math.max(1, parseInt(cfgX1 ? cfgX1.value : '1', 10) || 1);
        var c10 = Math.max(1, parseInt(cfgX10 ? cfgX10.value : '10', 10) || 10);
        var vnd1 = (ts.price_1_vnd || 10000);
        var vnd10 = (ts.price_10_vnd || 90000) / Math.max(1, ts.pack10_qty || 10);
        var costSingle = expSpins * c1 * vnd1;
        var costPack10 = expSpins * (c10 / 10) * vnd10;
        var maxPack10 = pityOn ? (pityTarget * (c10 / 10) * vnd10) : 0;
        line += ' Chi phí VNĐ TB: ' + fmtInt(costPack10) + 'đ (gói ' + (ts.pack10_qty || 10) + ' vé) – ' + fmtInt(costSingle) + 'đ (vé lẻ)'
          + (pityOn ? (' · Trần: ' + fmtInt(maxPack10) + 'đ') : '')
          + ' · Nổ sớm 30 lượt đầu: ' + (Math.round(early30 * 10) / 10).toFixed(1).replace('.', ',') + '%.';
      }
      estLine.textContent = line;
    };

    [cfgMode, cfgTarget, cfgSoftStart, cfgSoftStep, cfgGoldPct, cfgRedPct, cfgX1, cfgX10].forEach(function (el) {
      if (el) {
        el.addEventListener('input', updateEstimator);
        el.addEventListener('change', updateEstimator);
      }
    });
    updateEstimator();
  }

  // CSP-compliant confirmation dialog for destructive forms
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      var msg = form.getAttribute('data-confirm') || 'Xác nhận thực hiện thao tác này?';
      if (!window.confirm(msg)) {
        ev.preventDefault();
      }
    });
  });
})();
