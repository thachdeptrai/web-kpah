/* Interactive category/unread filter & search for /thong-bao.
   Strict CSP hygiene: DOM API only (no innerHTML, no inline handlers). */
(function () {
  'use strict';

  var chips = Array.prototype.slice.call(document.querySelectorAll('[data-pn-filter]'));
  var items = Array.prototype.slice.call(document.querySelectorAll('[data-pn-item]'));
  var groups = Array.prototype.slice.call(document.querySelectorAll('[data-pn-group]'));
  var searchInput = document.getElementById('pn-search-input');
  var emptyBox = document.getElementById('pn-filter-empty');
  var resetBtn = document.getElementById('pn-filter-reset');

  if (!items.length || !chips.length) return;

  var activeFilter = 'all';

  function applyFilters() {
    var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
    var totalVisible = 0;

    items.forEach(function (item) {
      var cat = item.getAttribute('data-category') || 'system';
      var state = item.getAttribute('data-state') || 'read';
      var haystack = item.getAttribute('data-search') || '';
      var matchFilter = activeFilter === 'all'
        || (activeFilter === 'unread' && state === 'unread')
        || cat === activeFilter;
      var matchSearch = q === '' || haystack.indexOf(q) !== -1;
      var show = matchFilter && matchSearch;
      item.hidden = !show;
      if (show) totalVisible++;
    });

    groups.forEach(function (group) {
      var groupItems = Array.prototype.slice.call(group.querySelectorAll('[data-pn-item]'));
      var shownInGroup = 0;
      groupItems.forEach(function (it) {
        if (!it.hidden) shownInGroup++;
      });
      group.hidden = shownInGroup === 0;
      var badge = group.querySelector('[data-pn-group-count]');
      if (badge) badge.textContent = String(shownInGroup);
    });

    if (emptyBox) {
      emptyBox.hidden = totalVisible > 0;
    }
  }

  function setFilter(nextFilter) {
    activeFilter = nextFilter || 'all';
    chips.forEach(function (btn) {
      var active = btn.getAttribute('data-pn-filter') === activeFilter;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    applyFilters();
  }

  chips.forEach(function (btn) {
    btn.addEventListener('click', function () {
      setFilter(btn.getAttribute('data-pn-filter') || 'all');
    });
  });

  if (searchInput) {
    searchInput.addEventListener('input', applyFilters);
    searchInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && searchInput.value !== '') {
        searchInput.value = '';
        applyFilters();
      }
    });
  }

  if (resetBtn) {
    resetBtn.addEventListener('click', function () {
      if (searchInput) searchInput.value = '';
      setFilter('all');
    });
  }
})();
