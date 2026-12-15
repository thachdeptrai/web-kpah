/* Admin Shop Combo visual builder: data_item (+ options 0..122), data_potion, gem. */
(function () {
  'use strict';

  var SAFE_ICON = /^\/res\/(?:icon|images_potion|images_gem)\/[0-9]+\.png$/;

  function formatVnd(n) {
    var v = Math.max(0, Math.floor(Number(n) || 0));
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + 'đ';
  }

  function computeFinalPrice(orig, pct) {
    var o = Math.max(0, Math.floor(Number(orig) || 0));
    var p = Math.max(0, Math.min(95, Math.floor(Number(pct) || 0)));
    if (o < 1) return { orig: 0, pct: p, finalPrice: 0, savings: 0 };
    var finalPrice = Math.max(1, Math.floor((o * (100 - p)) / 100));
    return { orig: o, pct: p, finalPrice: finalPrice, savings: Math.max(0, o - finalPrice) };
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function makeIcon(url, fallback) {
    if (typeof url === 'string' && SAFE_ICON.test(url)) {
      var img = document.createElement('img');
      img.src = url;
      img.width = 30;
      img.height = 30;
      img.alt = '';
      img.loading = 'lazy';
      img.decoding = 'async';
      return img;
    }
    return el('span', 'cb-icon-fallback', fallback || '✦');
  }

  function encodeAttrSpec(options) {
    if (!Array.isArray(options) || !options.length) return '';
    return options.map(function (o) { return String(o.id) + '-' + String(o.param); }).join(';');
  }

  function estimateMailCount(rewards) {
    var expanded = [];
    for (var i = 0; i < rewards.length; i++) {
      var r = rewards[i];
      if (r.kind === 'item') {
        var qty = Math.max(1, Math.min(16, Math.floor(Number(r.qty) || 1)));
        var attr = encodeAttrSpec(r.options || []);
        for (var q = 0; q < qty; q++) {
          expanded.push({ kind: 'I', token: 'I:' + r.id + ':' + (r.class == null ? -1 : r.class) + ':' + (r.locked ? 1 : 0) + ':' + Math.max(0, r.days || 0) + (attr ? ':' + attr.replace(/;/g, ',') : '') });
        }
      } else if (r.kind === 'potion') {
        expanded.push({ kind: 'P', token: 'P:' + r.id + ':' + Math.max(1, r.qty || 1) });
      } else if (r.kind === 'gem') {
        expanded.push({ kind: 'G', token: 'G:' + r.id + ':' + Math.max(1, r.qty || 1) + ':' + (r.locked ? 1 : 0) });
      }
    }
    var mails = 1;
    var hasP = false, hasG = false, hasI = false, extras = 0, extraLen = 0;
    for (var j = 0; j < expanded.length; j++) {
      var e = expanded[j];
      if (e.kind === 'P' && !hasP) { hasP = true; continue; }
      if (e.kind === 'G' && !hasG) { hasG = true; continue; }
      if (e.kind === 'I' && !hasI) { hasI = true; continue; }
      var addLen = (extras > 0 ? 1 : 0) + e.token.length;
      if (extras + 1 <= 15 && extraLen + addLen <= 1000) {
        extras++;
        extraLen += addLen;
      } else {
        mails++;
        hasP = e.kind === 'P';
        hasG = e.kind === 'G';
        hasI = e.kind === 'I';
        extras = 0;
        extraLen = 0;
      }
    }
    return { totalSlots: expanded.length, mailCount: mails };
  }

  if (typeof window !== 'undefined') {
    window.KpComboBuilderMath = {
      computeFinalPrice: computeFinalPrice,
      encodeAttrSpec: encodeAttrSpec,
      estimateMailCount: estimateMailCount
    };
  }

  function init() {
    var form = document.getElementById('cb-admin-form');
    var dataEl = document.getElementById('cb-catalog-data');
    var hiddenInput = document.getElementById('cb-rewards-json');
    if (!form || !dataEl || !hiddenInput) return;

    var origInput = document.getElementById('cb-orig-price');
    var discInput = document.getElementById('cb-discount-pct');
    var finalText = document.getElementById('cb-final-price-text');
    var savingsText = document.getElementById('cb-savings-text');

    function refreshPricePreview() {
      if (!origInput || !discInput || !finalText || !savingsText) return;
      var p = computeFinalPrice(origInput.value, discInput.value);
      finalText.textContent = formatVnd(p.finalPrice);
      if (p.pct > 0 && p.savings > 0) {
        savingsText.textContent = '-' + p.pct + '% OFF · Tiết kiệm ' + formatVnd(p.savings);
      } else {
        savingsText.textContent = 'Bán đúng giá gốc (0% OFF)';
      }
    }
    if (origInput) origInput.addEventListener('input', refreshPricePreview);
    if (discInput) discInput.addEventListener('input', refreshPricePreview);
    refreshPricePreview();

    var catalog = { items: [], potions: [], gems: [], attributes: [], classes: {} };
    try {
      catalog = JSON.parse(dataEl.textContent || '{}');
    } catch (e) {
      return;
    }

    var itemMap = {};
    (catalog.items || []).forEach(function (x) { itemMap[x.id] = x; });
    var potionMap = {};
    (catalog.potions || []).forEach(function (x) { potionMap[x.id] = x; });
    var gemMap = {};
    (catalog.gems || []).forEach(function (x) { gemMap[x.id] = x; });
    var attrList = catalog.attributes || [];
    var attrMap = {};
    attrList.forEach(function (x) { attrMap[x.id] = x; });

    var state = [];
    try {
      var parsed = JSON.parse(hiddenInput.value || '[]');
      if (Array.isArray(parsed)) {
        state = parsed.map(function (row) {
          var copy = Object.assign({}, row);
          if (copy.kind === 'item') {
            var opts = [];
            if (Array.isArray(copy.options)) {
              opts = copy.options.map(function (o) { return { id: Number(o.id), param: Number(o.param) }; });
            } else if (typeof copy.attr === 'string' && copy.attr.trim()) {
              copy.attr.split(';').forEach(function (tok) {
                var bits = tok.split('-');
                if (bits.length === 2) opts.push({ id: Number(bits[0]), param: Number(bits[1]) });
              });
            }
            copy.options = opts;
            copy.qty = Math.max(1, Math.min(16, Number(copy.qty) || 1));
            copy.class = copy.class == null ? -1 : Number(copy.class);
            copy.locked = copy.locked ? 1 : 0;
            copy.days = Math.max(0, Number(copy.days) || 0);
          } else {
            copy.qty = Math.max(1, Number(copy.qty) || 1);
            if (copy.kind === 'gem') copy.locked = copy.locked ? 1 : 0;
          }
          return copy;
        });
      }
    } catch (e) {
      state = [];
    }

    var activeTab = 'item';
    var page = 1;
    var perPage = 24;
    var searchEl = document.getElementById('cb-picker-q');
    var metaEl = document.getElementById('cb-picker-meta');
    var gridEl = document.getElementById('cb-picker-grid');
    var pagerEl = document.getElementById('cb-picker-pager');
    var selectedEl = document.getElementById('cb-selected-list');
    var summaryEl = document.getElementById('cb-builder-summary');
    var clearBtn = document.getElementById('cb-clear-all');

    function syncHidden() {
      var serialized = state.map(function (r) {
        if (r.kind === 'item') {
          return {
            kind: 'item',
            id: Number(r.id),
            qty: Math.max(1, Math.min(16, Number(r.qty) || 1)),
            class: Number(r.class == null ? -1 : r.class),
            locked: r.locked ? 1 : 0,
            days: Math.max(0, Number(r.days) || 0),
            attr: encodeAttrSpec(r.options || []),
            options: (r.options || []).map(function (o) { return { id: Number(o.id), param: Number(o.param) }; })
          };
        }
        if (r.kind === 'potion') {
          return { kind: 'potion', id: Number(r.id), qty: Math.max(1, Number(r.qty) || 1) };
        }
        return { kind: 'gem', id: Number(r.id), qty: Math.max(1, Number(r.qty) || 1), locked: r.locked ? 1 : 0 };
      });
      hiddenInput.value = JSON.stringify(serialized);
      var est = estimateMailCount(serialized);
      if (summaryEl) {
        summaryEl.textContent = serialized.length + ' dòng (' + est.totalSlots + ' ô) · ' + est.mailCount + ' thư kpah_mail';
      }
    }

    function renderSelected() {
      if (!selectedEl) return;
      selectedEl.textContent = '';
      if (!state.length) {
        selectedEl.appendChild(el('p', 'cb-empty-msg', 'Chưa chọn vật phẩm nào. Chọn Trang bị, Potion hoặc Ngọc từ bảng bên trái (hoặc chỉ dùng Xu/Lượng).'));
        syncHidden();
        return;
      }

      state.forEach(function (row, idx) {
        var card = el('div', 'cb-sel-item');
        var head = el('div', 'cb-sel-head');
        var metaObj = row.kind === 'item' ? itemMap[row.id] : (row.kind === 'potion' ? potionMap[row.id] : gemMap[row.id]);
        var kindLabel = row.kind === 'item' ? 'Trang bị' : (row.kind === 'potion' ? 'Potion' : 'Ngọc');
        var iconWrap = el('span', 'cb-sel-icon');
        iconWrap.appendChild(makeIcon(metaObj && metaObj.icon, kindLabel.charAt(0)));
        head.appendChild(iconWrap);

        var titleBox = el('div', 'cb-sel-title');
        titleBox.appendChild(el('strong', '', (metaObj && metaObj.name) ? metaObj.name : (kindLabel + ' #' + row.id)));
        titleBox.appendChild(el('small', '', kindLabel + ' #' + row.id));
        head.appendChild(titleBox);

        var rmBtn = el('button', 'cb-btn-mini cb-btn-danger', '×');
        rmBtn.type = 'button';
        rmBtn.title = 'Xóa khỏi combo';
        rmBtn.addEventListener('click', function () {
          state.splice(idx, 1);
          renderSelected();
        });
        head.appendChild(rmBtn);
        card.appendChild(head);

        var controls = el('div', 'cb-sel-controls');

        var qtyLabel = el('label', 'cb-mini-field');
        qtyLabel.appendChild(el('span', '', 'Số lượng'));
        var qtyIn = document.createElement('input');
        qtyIn.type = 'number';
        qtyIn.min = '1';
        qtyIn.max = row.kind === 'item' ? '16' : '999999';
        qtyIn.value = String(row.qty || 1);
        qtyIn.addEventListener('input', function () {
          var v = Math.max(1, Math.floor(Number(this.value) || 1));
          if (row.kind === 'item') v = Math.min(16, v);
          row.qty = v;
          syncHidden();
        });
        qtyLabel.appendChild(qtyIn);
        controls.appendChild(qtyLabel);

        if (row.kind === 'item' || row.kind === 'gem') {
          var lockLabel = el('label', 'cb-mini-check');
          var lockIn = document.createElement('input');
          lockIn.type = 'checkbox';
          lockIn.checked = !!row.locked;
          lockIn.addEventListener('change', function () {
            row.locked = this.checked ? 1 : 0;
            syncHidden();
          });
          lockLabel.appendChild(lockIn);
          lockLabel.appendChild(el('span', '', 'Khóa'));
          controls.appendChild(lockLabel);
        }

        if (row.kind === 'item') {
          var daysLabel = el('label', 'cb-mini-field');
          daysLabel.appendChild(el('span', '', 'Hạn (ngày, 0=VV)'));
          var daysIn = document.createElement('input');
          daysIn.type = 'number';
          daysIn.min = '0';
          daysIn.max = '3650';
          daysIn.value = String(row.days || 0);
          daysIn.addEventListener('input', function () {
            row.days = Math.max(0, Math.min(3650, Math.floor(Number(this.value) || 0)));
            syncHidden();
          });
          daysLabel.appendChild(daysIn);
          controls.appendChild(daysLabel);

          var clsLabel = el('label', 'cb-mini-field');
          clsLabel.appendChild(el('span', '', 'Phái'));
          var clsSel = document.createElement('select');
          var classes = catalog.classes || { '-1': 'Theo nhân vật nhận' };
          Object.keys(classes).forEach(function (ck) {
            var opt = document.createElement('option');
            opt.value = ck;
            opt.textContent = classes[ck];
            if (Number(ck) === Number(row.class)) opt.selected = true;
            clsSel.appendChild(opt);
          });
          clsSel.addEventListener('change', function () {
            row.class = Number(this.value);
            syncHidden();
          });
          clsLabel.appendChild(clsSel);
          controls.appendChild(clsLabel);
        }

        card.appendChild(controls);

        // Custom attribute options for data_item (ID 0..122)
        if (row.kind === 'item') {
          var optBox = el('div', 'cb-opt-box');
          optBox.appendChild(el('div', 'cb-opt-title', 'Chỉ số tùy chỉnh (ID 0..122)'));

          var optTags = el('div', 'cb-opt-tags');
          (row.options || []).forEach(function (o, oIdx) {
            var am = attrMap[o.id];
            var mult = am ? (am.display_multiplier || 1) : 1;
            var pct = (am && am.percent) ? '%' : '';
            var text = '#' + o.id + ' ' + (am ? am.name : 'Option') + ': +' + String(o.param * mult).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + pct;
            var tag = el('span', 'cb-opt-tag');
            tag.appendChild(el('span', '', text));
            var delO = el('button', '', '×');
            delO.type = 'button';
            delO.addEventListener('click', function () {
              row.options.splice(oIdx, 1);
              renderSelected();
            });
            tag.appendChild(delO);
            optTags.appendChild(tag);
          });
          optBox.appendChild(optTags);

          var addRow = el('div', 'cb-opt-add');
          var sel = document.createElement('select');
          attrList.forEach(function (a) {
            var opt = document.createElement('option');
            opt.value = String(a.id);
            opt.textContent = '#' + a.id + ' · ' + a.name + ' (max ' + a.max + (a.percent ? '%' : '') + ')';
            sel.appendChild(opt);
          });
          var valIn = document.createElement('input');
          valIn.type = 'number';
          valIn.min = '1';
          valIn.placeholder = 'Giá trị';
          var addBtn = el('button', 'cb-btn-mini', '+ Thêm chỉ số');
          addBtn.type = 'button';
          addBtn.addEventListener('click', function () {
            var aid = Number(sel.value);
            var am = attrMap[aid];
            var maxVal = am ? Number(am.max) : 30000;
            var param = Math.floor(Number(valIn.value) || 0);
            if (param < 1 || param > maxVal) {
              valIn.focus();
              valIn.setCustomValidity('Giá trị phải từ 1 đến ' + maxVal);
              valIn.reportValidity();
              return;
            }
            valIn.setCustomValidity('');
            row.options = row.options || [];
            var found = false;
            for (var k = 0; k < row.options.length; k++) {
              if (row.options[k].id === aid) {
                row.options[k].param = param;
                found = true;
                break;
              }
            }
            if (!found) {
              if (row.options.length >= 12) return;
              row.options.push({ id: aid, param: param });
            }
            valIn.value = '';
            renderSelected();
          });
          addRow.appendChild(sel);
          addRow.appendChild(valIn);
          addRow.appendChild(addBtn);
          optBox.appendChild(addRow);
          card.appendChild(optBox);
        }

        selectedEl.appendChild(card);
      });

      syncHidden();
    }

    function addFromCatalog(kind, entry) {
      if (state.length >= 25) return;
      if (kind === 'potion') {
        for (var i = 0; i < state.length; i++) {
          if (state[i].kind === 'potion' && state[i].id === entry.id) {
            state[i].qty = Math.min(999999, (state[i].qty || 1) + 1);
            renderSelected();
            return;
          }
        }
        state.push({ kind: 'potion', id: entry.id, qty: 1 });
      } else if (kind === 'gem') {
        for (var j = 0; j < state.length; j++) {
          if (state[j].kind === 'gem' && state[j].id === entry.id && !state[j].locked) {
            state[j].qty = Math.min(999999, (state[j].qty || 1) + 1);
            renderSelected();
            return;
          }
        }
        state.push({ kind: 'gem', id: entry.id, qty: 1, locked: 0 });
      } else {
        state.push({ kind: 'item', id: entry.id, qty: 1, class: -1, locked: 1, days: 0, options: [] });
      }
      renderSelected();
    }

    function renderPicker() {
      if (!gridEl) return;
      var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
      var source = activeTab === 'item' ? (catalog.items || []) : (activeTab === 'potion' ? (catalog.potions || []) : (catalog.gems || []));
      var filtered = q === '' ? source : source.filter(function (entry) {
        return String(entry.id).indexOf(q) !== -1 || String(entry.name || '').toLowerCase().indexOf(q) !== -1;
      });

      var totalPages = Math.max(1, Math.ceil(filtered.length / perPage));
      if (page > totalPages) page = totalPages;
      var start = (page - 1) * perPage;
      var slice = filtered.slice(start, start + perPage);

      if (metaEl) metaEl.textContent = filtered.length + ' mục';
      gridEl.textContent = '';

      if (!slice.length) {
        gridEl.appendChild(el('p', 'cb-empty-msg', 'Không tìm thấy vật phẩm phù hợp.'));
      } else {
        slice.forEach(function (entry) {
          var btn = el('button', 'cb-pick-card');
          btn.type = 'button';
          var iconBox = el('span', 'cb-pick-icon');
          iconBox.appendChild(makeIcon(entry.icon, activeTab.charAt(0).toUpperCase()));
          btn.appendChild(iconBox);
          var copy = el('span', 'cb-pick-copy');
          copy.appendChild(el('strong', '', entry.name || ('#' + entry.id)));
          copy.appendChild(el('small', '', '#' + entry.id + (entry.level ? (' · Lv.' + entry.level) : '')));
          btn.appendChild(copy);
          btn.addEventListener('click', function () { addFromCatalog(activeTab, entry); });
          gridEl.appendChild(btn);
        });
      }

      if (pagerEl) {
        pagerEl.textContent = '';
        if (totalPages > 1) {
          var prev = el('button', 'cb-btn-mini', '← Trước');
          prev.type = 'button';
          prev.disabled = page <= 1;
          prev.addEventListener('click', function () { page = Math.max(1, page - 1); renderPicker(); });
          var info = el('span', 'cb-page-info', 'Trang ' + page + '/' + totalPages);
          var next = el('button', 'cb-btn-mini', 'Sau →');
          next.type = 'button';
          next.disabled = page >= totalPages;
          next.addEventListener('click', function () { page = Math.min(totalPages, page + 1); renderPicker(); });
          pagerEl.appendChild(prev);
          pagerEl.appendChild(info);
          pagerEl.appendChild(next);
        }
      }
    }

    var tabs = form.querySelectorAll('[data-cb-tab]');
    for (var t = 0; t < tabs.length; t++) {
      tabs[t].addEventListener('click', function () {
        activeTab = this.getAttribute('data-cb-tab') || 'item';
        page = 1;
        for (var k = 0; k < tabs.length; k++) {
          var isAct = tabs[k] === this;
          tabs[k].classList.toggle('is-active', isAct);
          tabs[k].setAttribute('aria-selected', isAct ? 'true' : 'false');
        }
        renderPicker();
      });
    }
    if (searchEl) {
      searchEl.addEventListener('input', function () {
        page = 1;
        renderPicker();
      });
    }
    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        state = [];
        renderSelected();
      });
    }
    form.addEventListener('submit', function () { syncHidden(); });

    var confirmForms = document.querySelectorAll('form[data-cb-confirm]');
    for (var cf = 0; cf < confirmForms.length; cf++) {
      confirmForms[cf].addEventListener('submit', function (event) {
        var msg = this.getAttribute('data-cb-confirm') || 'Xác nhận thao tác?';
        if (!window.confirm(msg)) event.preventDefault();
      });
    }

    renderPicker();
    renderSelected();
  }

  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', init);
    } else {
      init();
    }
  }
})();
