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
  var previewTile = document.getElementById('awm-preview-tile');
  var previewName = document.getElementById('awm-preview-name');

  var currentIconUrl = previewTile ? (previewTile.getAttribute('data-icon') || '') : '';

  if (kindSel && resultsBox) {
    var syncKindUi = function () {
      var kind = kindSel.value;
      var needsRef = kind === 'potion' || kind === 'gem' || kind === 'item';
      if (pickerWrap) pickerWrap.hidden = !needsRef;
      if (itemOptsWrap) itemOptsWrap.hidden = !(kind === 'item' || kind === 'gem');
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
