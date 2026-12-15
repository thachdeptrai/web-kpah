/* Interactive filter, search, queue focus and live broadcast preview for /quan-tri/thong-bao.
   Strict CSP hygiene: DOM API only (no innerHTML, no inline handlers). */
(function () {
  'use strict';

  function initQueueFilter() {
    var modeButtons = Array.prototype.slice.call(document.querySelectorAll('[data-queue-mode]'));
    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-queue-card]'));
    var allClear = document.getElementById('admin-queue-all-clear');
    var jumpLinks = Array.prototype.slice.call(document.querySelectorAll('[data-queue-jump]'));
    if (!cards.length) return;

    function applyQueueMode(mode) {
      modeButtons.forEach(function (btn) {
        var active = btn.getAttribute('data-queue-mode') === mode;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
      var visible = 0;
      cards.forEach(function (card) {
        var count = parseInt(card.getAttribute('data-queue-count') || '0', 10) || 0;
        var show = mode === 'all' || count > 0;
        card.hidden = !show;
        if (show) visible++;
      });
      if (allClear) {
        allClear.hidden = visible > 0;
      }
    }

    modeButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        applyQueueMode(btn.getAttribute('data-queue-mode') || 'all');
      });
    });

    jumpLinks.forEach(function (link) {
      link.addEventListener('click', function () {
        var targetId = link.getAttribute('data-queue-jump') || '';
        applyQueueMode('all');
        cards.forEach(function (card) {
          card.classList.toggle('is-highlighted', card.getAttribute('data-queue-card') === targetId);
        });
      });
    });
  }

  function initInboxFilter() {
    var filterButtons = Array.prototype.slice.call(document.querySelectorAll('[data-inbox-filter]'));
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-inbox-item]'));
    var searchInput = document.getElementById('an-inbox-search');
    var emptyBox = document.getElementById('an-inbox-filter-empty');
    var resetBtn = document.getElementById('an-inbox-reset');
    if (!items.length) return;

    var activeFilter = 'all';

    function applyFilter() {
      var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      var visible = 0;
      items.forEach(function (item) {
        var cat = item.getAttribute('data-category') || 'system';
        var state = item.getAttribute('data-state') || 'read';
        var haystack = item.getAttribute('data-search') || '';
        var matchTab = activeFilter === 'all'
          || (activeFilter === 'unread' && state === 'unread')
          || cat === activeFilter;
        var matchQuery = q === '' || haystack.indexOf(q) !== -1;
        var show = matchTab && matchQuery;
        item.hidden = !show;
        if (show) visible++;
      });
      if (emptyBox) {
        emptyBox.hidden = visible > 0;
      }
    }

    filterButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        activeFilter = btn.getAttribute('data-inbox-filter') || 'all';
        filterButtons.forEach(function (b) {
          var isAct = b === btn;
          b.classList.toggle('is-active', isAct);
          b.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        applyFilter();
      });
    });

    if (searchInput) {
      searchInput.addEventListener('input', applyFilter);
      searchInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && searchInput.value !== '') {
          searchInput.value = '';
          applyFilter();
        }
      });
    }

    if (resetBtn) {
      resetBtn.addEventListener('click', function () {
        activeFilter = 'all';
        if (searchInput) searchInput.value = '';
        filterButtons.forEach(function (b) {
          var isAct = b.getAttribute('data-inbox-filter') === 'all';
          b.classList.toggle('is-active', isAct);
          b.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        applyFilter();
      });
    }
  }

  function initBroadcastComposer() {
    var titleEl = document.getElementById('an-bc-title');
    var bodyEl = document.getElementById('an-bc-body');
    var linkEl = document.getElementById('an-bc-link');
    var titleCount = document.getElementById('an-title-count');
    var bodyCount = document.getElementById('an-body-count');
    var previewTitle = document.getElementById('an-preview-title');
    var previewBody = document.getElementById('an-preview-body');
    var previewLink = document.getElementById('an-preview-link');
    var presets = Array.prototype.slice.call(document.querySelectorAll('[data-preset-title]'));
    if (!titleEl || !bodyEl) return;

    function syncPreview() {
      var t = titleEl.value;
      var b = bodyEl.value;
      var l = linkEl ? linkEl.value : '';
      if (titleCount) {
        titleCount.textContent = t.length + '/120';
        titleCount.classList.toggle('is-near', t.length >= 100);
      }
      if (bodyCount) {
        bodyCount.textContent = b.length + '/500';
        bodyCount.classList.toggle('is-near', b.length >= 430);
      }
      if (previewTitle) {
        previewTitle.textContent = t.trim() !== '' ? t.trim() : 'Tiêu đề thông báo sẽ hiện tại đây';
      }
      if (previewBody) {
        previewBody.textContent = b.trim() !== '' ? b.trim() : 'Nội dung chi tiết hiển thị cho mọi tài khoản trong mục Thông báo.';
      }
      if (previewLink) {
        previewLink.hidden = l === '';
      }
    }

    titleEl.addEventListener('input', syncPreview);
    bodyEl.addEventListener('input', syncPreview);
    if (linkEl) linkEl.addEventListener('change', syncPreview);

    presets.forEach(function (btn) {
      btn.addEventListener('click', function () {
        titleEl.value = btn.getAttribute('data-preset-title') || '';
        bodyEl.value = btn.getAttribute('data-preset-body') || '';
        var targetLink = btn.getAttribute('data-preset-link') || '';
        if (linkEl) {
          var exists = Array.prototype.some.call(linkEl.options, function (opt) { return opt.value === targetLink; });
          if (exists) linkEl.value = targetLink;
        }
        syncPreview();
        titleEl.focus();
      });
    });

    syncPreview();
  }

  initQueueFilter();
  initInboxFilter();
  initBroadcastComposer();
})();
