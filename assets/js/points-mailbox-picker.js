/*! Admin Point Shop Auto-Mailbox Picker & Mode Toggle (CSP-safe, zero innerHTML/.style) */
(function () {
  'use strict';

  var catEl = document.getElementById('point-mailbox-catalog');
  var catalog = { potions: [], gems: [], items: [], attributes: [] };
  if (catEl) {
    try { catalog = JSON.parse(catEl.textContent || '{}'); } catch (e) {}
  }

  var attrList = Array.isArray(catalog.attributes) ? catalog.attributes : [];
  var attrById = {};
  attrList.forEach(function (a) {
    if (a && a.id !== undefined) attrById[String(a.id)] = a;
  });

  var KIND_UNIT = {
    item: 'Trang bị (tối đa 10/lượt)',
    potion: 'Potion / Vật phẩm',
    gem: 'Ngọc / Nguyên liệu',
    xu: 'Xu',
    luong: 'Lượng mở',
    luong_lock: 'Lượng khóa'
  };

  function normText(v) {
    var s = String(v === undefined || v === null ? '' : v).toLowerCase();
    if (s.normalize) s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    return s.replace(/đ/g, 'd').trim();
  }

  function findPool(kind) {
    if (kind === 'potion') return Array.isArray(catalog.potions) ? catalog.potions : [];
    if (kind === 'gem') return Array.isArray(catalog.gems) ? catalog.gems : [];
    if (kind === 'item') return Array.isArray(catalog.items) ? catalog.items : [];
    return [];
  }

  function formatNumber(n) {
    return Number(n || 0).toLocaleString('vi-VN');
  }

  document.querySelectorAll('[data-point-mailbox-editor]').forEach(function (editor) {
    var form = editor.closest ? editor.closest('form') : null;
    var modeRadios = editor.querySelectorAll('input[name="delivery_mode"]');
    var fieldsWrap = editor.querySelector('[data-pmb-fields]');
    var kindSel = editor.querySelector('select[name="mail_reward_kind"]');
    var refInput = editor.querySelector('input[name="mail_ref_id"]');
    var amountInput = editor.querySelector('input[name="mail_amount"]');
    var amountWrap = editor.querySelector('[data-pmb-amount-wrap]');
    var pickerWrap = editor.querySelector('[data-pmb-picker-wrap]');
    var equipOpts = editor.querySelector('[data-pmb-equip-opts]');
    var lockOpt = editor.querySelector('[data-pmb-lock-opt]');
    var searchInput = editor.querySelector('[data-pmb-search]');
    var resultsBox = editor.querySelector('[data-pmb-results]');
    var previewBox = editor.querySelector('[data-pmb-preview]');

    var optHidden = editor.querySelector('input[name="mail_item_options"]');
    var optTagsBox = editor.querySelector('[data-pmb-option-tags]');
    var optSearch = editor.querySelector('[data-pmb-opt-search]');
    var optSel = editor.querySelector('[data-pmb-opt-select]');
    var optParam = editor.querySelector('[data-pmb-opt-param]');
    var optAddBtn = editor.querySelector('[data-pmb-opt-add]');
    var optMsg = editor.querySelector('[data-pmb-opt-msg]');

    var optList = [];
    if (optHidden && optHidden.value) {
      try {
        var parsedOpts = JSON.parse(optHidden.value);
        if (Array.isArray(parsedOpts)) {
          optList = parsedOpts.filter(function (o) {
            return o && Number.isInteger(Number(o.id)) && Number(o.id) >= 0 && Number(o.param) > 0;
          }).map(function (o) {
            return { id: parseInt(o.id, 10), param: parseInt(o.param, 10) };
          });
        }
      } catch (e) {}
    }

    function formatAttrLabel(id, param) {
      var meta = attrById[String(id)];
      if (!meta) return 'Option #' + id + ' +' + formatNumber(param);
      var mult = meta.display_multiplier ? Number(meta.display_multiplier) : 1;
      var pct = meta.percent ? '%' : '';
      return '#' + meta.id + ' ' + meta.name + ' +' + formatNumber(param * mult) + pct;
    }

    function syncParamRange() {
      if (!optSel || !optParam) return;
      var meta = attrById[String(optSel.value || '')];
      var minVal = meta && meta.min ? Number(meta.min) : 1;
      var maxVal = meta && meta.max ? Number(meta.max) : 32767;
      optParam.min = String(minVal);
      optParam.max = String(maxVal);
      var cur = parseInt(optParam.value || String(minVal), 10);
      if (isNaN(cur) || cur < minVal) optParam.value = String(minVal);
      else if (cur > maxVal) optParam.value = String(maxVal);
    }

    function syncOptionSelect() {
      if (!optSel) return;
      var prev = optSel.value;
      while (optSel.firstChild) optSel.removeChild(optSel.firstChild);
      if (!attrList.length) {
        var none = document.createElement('option');
        none.value = '';
        none.textContent = '(Chưa có data_attribute từ DB)';
        optSel.appendChild(none);
        return;
      }
      var q = optSearch ? normText(optSearch.value) : '';
      var qNum = q.replace(/^#/, '');
      var count = 0;
      var kept = false;
      for (var i = 0; i < attrList.length && count < 150; i++) {
        var a = attrList[i];
        if (!q || String(a.id) === qNum || normText(a.name).indexOf(q) !== -1) {
          var op = document.createElement('option');
          op.value = String(a.id);
          var note = Number(a.display_multiplier) > 1 ? (' [x' + a.display_multiplier + ']') : '';
          op.textContent = '#' + a.id + ' · ' + a.name + (a.percent ? ' (%)' : '') + note + ' (' + (a.min || 1) + '..' + (a.max || 32767) + ')';
          if (String(a.id) === prev) kept = true;
          optSel.appendChild(op);
          count++;
        }
      }
      if (!count) {
        var emptyOp = document.createElement('option');
        emptyOp.value = '';
        emptyOp.textContent = 'Không tìm thấy chỉ số phù hợp';
        optSel.appendChild(emptyOp);
      } else if (kept) {
        optSel.value = prev;
      }
      syncParamRange();
    }

    function renderOptionTags() {
      if (optHidden) optHidden.value = JSON.stringify(optList);
      if (!optTagsBox) return;
      while (optTagsBox.firstChild) optTagsBox.removeChild(optTagsBox.firstChild);
      if (!optList.length) {
        var blank = document.createElement('span');
        blank.className = 'tp-muted';
        blank.textContent = 'Chưa gắn option (mặc định chỉ số gốc của trang bị).';
        optTagsBox.appendChild(blank);
        return;
      }
      optList.forEach(function (entry, idx) {
        var tag = document.createElement('span');
        tag.className = 'point-mailbox-opt-tag';
        var txt = document.createElement('span');
        txt.textContent = formatAttrLabel(entry.id, entry.param);
        tag.appendChild(txt);
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'point-mailbox-opt-remove';
        rm.setAttribute('aria-label', 'Xóa option ' + entry.id);
        rm.textContent = '×';
        rm.addEventListener('click', function () {
          optList.splice(idx, 1);
          if (optMsg) optMsg.textContent = '';
          renderOptionTags();
          updatePreview();
        });
        tag.appendChild(rm);
        optTagsBox.appendChild(tag);
      });
    }

    function currentMode() {
      for (var i = 0; i < modeRadios.length; i++) {
        if (modeRadios[i].checked) return modeRadios[i].value;
      }
      return 'manual';
    }

    function updatePreview() {
      if (!previewBox || !kindSel) return;
      while (previewBox.firstChild) previewBox.removeChild(previewBox.firstChild);

      var kind = kindSel.value;
      var amt = amountInput ? parseInt(amountInput.value || '1', 10) : 1;
      if (isNaN(amt) || amt < 1) amt = 1;

      if (kind === 'potion' || kind === 'gem' || kind === 'item') {
        var refId = refInput ? parseInt(refInput.value || '-1', 10) : -1;
        var pool = findPool(kind);
        var found = null;
        for (var i = 0; i < pool.length; i++) {
          if (Number(pool[i].id) === refId) { found = pool[i]; break; }
        }
        var iconUrl = found && found.icon ? found.icon : '';
        var box = document.createElement('span');
        box.className = 'point-mailbox-preview-icon';
        if (iconUrl && /^\/res\/(?:icon|images_potion|images_gem)\/\d+\.png$/.test(iconUrl)) {
          var img = document.createElement('img');
          img.src = iconUrl;
          img.width = 36;
          img.height = 36;
          img.alt = '';
          box.appendChild(img);
        } else {
          box.textContent = '✉';
        }
        previewBox.appendChild(box);

        var optSuffix = (kind === 'item' && optList.length) ? (' · ' + optList.length + ' options') : '';
        var copy = document.createElement('span');
        copy.className = 'point-mailbox-preview-text';
        copy.textContent = (found
          ? ('Tự gửi thư: ' + (amt > 1 ? (amt + '× ') : '') + found.name + ' (#' + found.id + ')')
          : (refId >= 0 ? ('ID #' + refId + ' · ' + (KIND_UNIT[kind] || kind)) : 'Chọn hoặc nhập ID vật phẩm cần gửi')) + optSuffix;
        previewBox.appendChild(copy);
      } else if (kind === 'bundle') {
        var bSpan = document.createElement('span');
        bSpan.className = 'point-mailbox-preview-text';
        bSpan.textContent = 'Gói combo: điền Xu / Lượng / chuỗi đính kèm ở phần Mở rộng bên dưới.';
        previewBox.appendChild(bSpan);
      } else {
        var cSpan = document.createElement('span');
        cSpan.className = 'point-mailbox-preview-text';
        cSpan.textContent = 'Tự gửi thư: ' + formatNumber(amt) + ' ' + (KIND_UNIT[kind] || '');
        previewBox.appendChild(cSpan);
      }
    }

    function renderResults() {
      if (!resultsBox || !kindSel) return;
      while (resultsBox.firstChild) resultsBox.removeChild(resultsBox.firstChild);
      var kind = kindSel.value;
      if (kind !== 'potion' && kind !== 'gem' && kind !== 'item') return;

      var pool = findPool(kind);
      if (!pool.length) {
        var empty = document.createElement('p');
        empty.className = 'tp-muted';
        empty.textContent = 'Catalog chưa tải từ DB; vẫn có thể nhập trực tiếp ID.';
        resultsBox.appendChild(empty);
        return;
      }

      var q = searchInput ? normText(searchInput.value) : '';
      var qNum = q.replace(/^#/, '');
      var curId = refInput ? parseInt(refInput.value || '-1', 10) : -1;
      var matches = [];
      for (var i = 0; i < pool.length && matches.length < 48; i++) {
        var it = pool[i];
        if (!q || String(it.id) === qNum || normText(it.name).indexOf(q) !== -1) {
          matches.push(it);
        }
      }

      matches.forEach(function (it) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'point-mailbox-pick-btn' + (Number(it.id) === curId ? ' is-picked' : '');
        if (it.icon && /^\/res\/(?:icon|images_potion|images_gem)\/\d+\.png$/.test(it.icon)) {
          var img = document.createElement('img');
          img.src = it.icon;
          img.width = 24;
          img.height = 24;
          img.alt = '';
          img.loading = 'lazy';
          btn.appendChild(img);
        }
        var label = document.createElement('span');
        label.textContent = '#' + it.id + ' · ' + it.name + (it.level ? (' (Lv.' + it.level + ')') : '');
        btn.appendChild(label);

        btn.addEventListener('click', function () {
          if (refInput) refInput.value = String(it.id);
          if (form) {
            var titleField = form.querySelector('input[name="title"]');
            if (titleField && !titleField.value.trim()) {
              var qv = amountInput ? parseInt(amountInput.value || '1', 10) : 1;
              titleField.value = (qv > 1 ? (qv + '× ') : '') + it.name;
            }
            if (kind === 'item') {
              var srcField = form.querySelector('input[name="item_source"]');
              if (srcField) srcField.value = 'data_item';
              var iconField = form.querySelector('input[name="icon_id"]');
              var itemField = form.querySelector('input[name="item_id"]');
              if (iconField && it.icon_id !== undefined && !iconField.value.trim()) iconField.value = String(it.icon_id);
              if (itemField && !itemField.value.trim()) itemField.value = String(it.id);
            }
          }
          renderResults();
          updatePreview();
        });
        resultsBox.appendChild(btn);
      });
    }

    function syncVisibility() {
      var isMailbox = currentMode() === 'mailbox';
      editor.classList.toggle('is-mailbox', isMailbox);
      if (fieldsWrap) fieldsWrap.hidden = !isMailbox;
      if (!kindSel) return;

      var kind = kindSel.value;
      var needsRef = kind === 'item' || kind === 'potion' || kind === 'gem';
      if (pickerWrap) pickerWrap.hidden = !needsRef;
      if (refInput) refInput.required = isMailbox && needsRef;
      if (amountWrap) amountWrap.hidden = kind === 'bundle';
      if (amountInput) {
        amountInput.max = kind === 'item' ? '10' : '2000000000';
      }
      if (equipOpts) equipOpts.hidden = kind !== 'item';
      if (lockOpt) lockOpt.hidden = !(kind === 'item' || kind === 'gem');

      renderResults();
      updatePreview();
    }

    modeRadios.forEach(function (r) {
      r.addEventListener('change', syncVisibility);
    });
    if (kindSel) kindSel.addEventListener('change', syncVisibility);
    if (refInput) refInput.addEventListener('input', function () { renderResults(); updatePreview(); });
    if (amountInput) amountInput.addEventListener('input', updatePreview);
    if (searchInput) searchInput.addEventListener('input', renderResults);
    if (optSearch) optSearch.addEventListener('input', syncOptionSelect);
    if (optSel) optSel.addEventListener('change', syncParamRange);
    if (optAddBtn) {
      optAddBtn.addEventListener('click', function () {
        if (optMsg) optMsg.textContent = '';
        if (!optSel) return;
        var aid = parseInt(optSel.value || '-1', 10);
        if (isNaN(aid) || aid < 0) {
          if (optMsg) optMsg.textContent = 'Hãy chọn 1 chỉ số từ danh sách.';
          return;
        }
        if (optList.length >= 12) {
          if (optMsg) optMsg.textContent = 'Mỗi trang bị chỉ hỗ trợ tối đa 12 options.';
          return;
        }
        for (var i = 0; i < optList.length; i++) {
          if (Number(optList[i].id) === aid) {
            if (optMsg) optMsg.textContent = 'Option #' + aid + ' đã được thêm rồi (xóa để đặt lại).';
            return;
          }
        }
        var meta = attrById[String(aid)];
        var minVal = meta && meta.min ? Number(meta.min) : 1;
        var maxVal = meta && meta.max ? Number(meta.max) : 32767;
        var val = optParam ? parseInt(optParam.value || String(minVal), 10) : minVal;
        if (isNaN(val) || val < minVal || val > maxVal) {
          if (optMsg) optMsg.textContent = 'Giá trị chỉ số phải từ ' + minVal + ' đến ' + maxVal + '.';
          return;
        }
        optList.push({ id: aid, param: val });
        renderOptionTags();
        updatePreview();
      });
    }

    syncOptionSelect();
    renderOptionTags();
    syncVisibility();
  });
})();
