'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');

// Minimal DOM harness for verifying both admin-notifications.js and player-notifications.js
function makeEl(tag, attrs = {}) {
  const listeners = {};
  const classSet = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
  const attrMap = Object.assign({}, attrs);
  const el = {
    tagName: tag.toUpperCase(),
    id: attrs.id || '',
    value: attrs.value || '',
    textContent: attrs.textContent || '',
    hidden: Boolean(attrs.hidden),
    options: attrs.options || [],
    children: [],
    classList: {
      add(c) { classSet.add(c); },
      remove(c) { classSet.delete(c); },
      contains(c) { return classSet.has(c); },
      toggle(c, force) {
        if (force === undefined) {
          if (classSet.has(c)) { classSet.delete(c); return false; }
          classSet.add(c); return true;
        }
        if (force) classSet.add(c); else classSet.delete(c);
        return Boolean(force);
      },
    },
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrMap, k) ? String(attrMap[k]) : null; },
    setAttribute(k, v) { attrMap[k] = String(v); },
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
    dispatch(type, ev = {}) { (listeners[type] || []).forEach((fn) => fn(ev)); },
    focus() {},
    querySelector(sel) {
      return el.querySelectorAll(sel)[0] || null;
    },
    querySelectorAll(sel) {
      const m = sel.match(/^\[([a-z0-9-]+)\]$/i);
      if (!m) return [];
      const key = m[1];
      return el.children.filter((c) => c.getAttribute(key) !== null);
    },
  };
  return el;
}

function makeDoc(allEls) {
  return {
    getElementById(id) { return allEls.find((e) => e.id === id) || null; },
    querySelectorAll(sel) {
      const m = sel.match(/^\[([a-z0-9-]+)\]$/i);
      if (!m) return [];
      const key = m[1];
      return allEls.filter((e) => e.getAttribute(key) !== null);
    },
  };
}

// 1. Test assets/js/admin-notifications.js
{
  const src = fs.readFileSync(path.join(root, 'assets/js/admin-notifications.js'), 'utf8');
  assert.ok(!src.includes('.innerHTML'), 'admin-notifications.js must never use innerHTML');

  const qAllBtn = makeEl('button', { 'data-queue-mode': 'all', class: 'is-active' });
  const qPendingBtn = makeEl('button', { 'data-queue-mode': 'pending' });
  const cardForum = makeEl('article', { 'data-queue-card': 'forum', 'data-queue-count': '2' });
  const cardBank = makeEl('article', { 'data-queue-card': 'bank', 'data-queue-count': '0' });
  const allClear = makeEl('div', { id: 'admin-queue-all-clear', hidden: true });
  const jumpBank = makeEl('a', { 'data-queue-jump': 'bank' });

  const tabAll = makeEl('button', { 'data-inbox-filter': 'all', class: 'is-active' });
  const tabUnread = makeEl('button', { 'data-inbox-filter': 'unread' });
  const tabPay = makeEl('button', { 'data-inbox-filter': 'payment' });
  const item1 = makeEl('a', { 'data-inbox-item': '1', 'data-category': 'payment', 'data-state': 'unread', 'data-search': 'combo #12 thanh toán' });
  const item2 = makeEl('a', { 'data-inbox-item': '1', 'data-category': 'system', 'data-state': 'read', 'data-search': 'diễn đàn hệ thống' });
  const inboxSearch = makeEl('input', { id: 'an-inbox-search' });
  const inboxEmpty = makeEl('div', { id: 'an-inbox-filter-empty', hidden: true });
  const inboxReset = makeEl('button', { id: 'an-inbox-reset' });

  const titleEl = makeEl('input', { id: 'an-bc-title' });
  const bodyEl = makeEl('textarea', { id: 'an-bc-body' });
  const linkEl = makeEl('select', { id: 'an-bc-link', options: [{ value: '' }, { value: '/shop-combo' }] });
  const titleCount = makeEl('small', { id: 'an-title-count' });
  const bodyCount = makeEl('small', { id: 'an-body-count' });
  const previewTitle = makeEl('strong', { id: 'an-preview-title' });
  const previewBody = makeEl('p', { id: 'an-preview-body' });
  const previewLink = makeEl('span', { id: 'an-preview-link', hidden: true });
  const presetBtn = makeEl('button', {
    'data-preset-title': 'Ưu đãi Shop Combo',
    'data-preset-body': 'Giảm giá cực sốc hôm nay!',
    'data-preset-link': '/shop-combo',
  });

  const doc = makeDoc([
    qAllBtn, qPendingBtn, cardForum, cardBank, allClear, jumpBank,
    tabAll, tabUnread, tabPay, item1, item2, inboxSearch, inboxEmpty, inboxReset,
    titleEl, bodyEl, linkEl, titleCount, bodyCount, previewTitle, previewBody, previewLink, presetBtn,
  ]);

  vm.runInNewContext(src, { document: doc });

  // Queue filter: pending hides zero-count cards
  qPendingBtn.dispatch('click');
  assert.equal(cardForum.hidden, false, 'pending queue stays visible');
  assert.equal(cardBank.hidden, true, 'empty queue hidden in pending mode');
  assert.equal(allClear.hidden, true, 'all-clear banner stays hidden when a pending queue exists');

  // Jumping to bank restores all cards & highlights bank
  jumpBank.dispatch('click');
  assert.equal(cardBank.hidden, false, 'jump restores hidden queue');
  assert.equal(cardBank.classList.contains('is-highlighted'), true, 'jumped queue gets highlighted');

  // Inbox filter + search + reset
  tabUnread.dispatch('click');
  assert.equal(item1.hidden, false);
  assert.equal(item2.hidden, true);
  inboxSearch.value = 'khong-ton-tai';
  inboxSearch.dispatch('input');
  assert.equal(item1.hidden, true);
  assert.equal(inboxEmpty.hidden, false, 'empty state shown when search matches nothing');
  inboxReset.dispatch('click');
  assert.equal(item1.hidden, false);
  assert.equal(item2.hidden, false);
  assert.equal(inboxEmpty.hidden, true);

  // Broadcast preset fills fields, updates char counts and live preview
  presetBtn.dispatch('click');
  assert.equal(titleEl.value, 'Ưu đãi Shop Combo');
  assert.equal(bodyEl.value, 'Giảm giá cực sốc hôm nay!');
  assert.equal(linkEl.value, '/shop-combo');
  assert.equal(titleCount.textContent, '17/120');
  assert.equal(previewTitle.textContent, 'Ưu đãi Shop Combo');
  assert.equal(previewLink.hidden, false, 'preview link visible when link_path selected');
}

// 2. Test assets/js/player-notifications.js
{
  const src = fs.readFileSync(path.join(root, 'assets/js/player-notifications.js'), 'utf8');
  assert.ok(!src.includes('.innerHTML'), 'player-notifications.js must never use innerHTML');

  const chipAll = makeEl('button', { 'data-pn-filter': 'all', class: 'is-active' });
  const chipUnread = makeEl('button', { 'data-pn-filter': 'unread' });
  const chipGift = makeEl('button', { 'data-pn-filter': 'gift' });
  const itemGift = makeEl('article', { 'data-pn-item': '1', 'data-category': 'gift', 'data-state': 'unread', 'data-search': 'combo quà tặng' });
  const itemPay = makeEl('article', { 'data-pn-item': '1', 'data-category': 'payment', 'data-state': 'read', 'data-search': 'vietqr thanh toán' });
  const countG1 = makeEl('span', { 'data-pn-group-count': '1', textContent: '1' });
  const countG2 = makeEl('span', { 'data-pn-group-count': '1', textContent: '1' });
  const groupToday = makeEl('div', { 'data-pn-group': '1' });
  groupToday.children.push(countG1, itemGift);
  const groupWeek = makeEl('div', { 'data-pn-group': '1' });
  groupWeek.children.push(countG2, itemPay);
  const searchInput = makeEl('input', { id: 'pn-search-input' });
  const emptyBox = makeEl('div', { id: 'pn-filter-empty', hidden: true });
  const resetBtn = makeEl('button', { id: 'pn-filter-reset' });

  const doc = makeDoc([
    chipAll, chipUnread, chipGift,
    itemGift, itemPay, groupToday, groupWeek,
    searchInput, emptyBox, resetBtn,
  ]);

  vm.runInNewContext(src, { document: doc });

  // Filter by gift hides 7-day group completely
  chipGift.dispatch('click');
  assert.equal(itemGift.hidden, false);
  assert.equal(itemPay.hidden, true);
  assert.equal(groupToday.hidden, false);
  assert.equal(groupWeek.hidden, true, 'empty date group auto-hides');
  assert.equal(countG1.textContent, '1');

  // Unmatched search shows empty state & hides both groups
  searchInput.value = 'khong-co-ket-qua';
  searchInput.dispatch('input');
  assert.equal(groupToday.hidden, true);
  assert.equal(emptyBox.hidden, false, 'filtered empty state displayed');

  // Reset restores all items and date groups
  resetBtn.dispatch('click');
  assert.equal(itemGift.hidden, false);
  assert.equal(itemPay.hidden, false);
  assert.equal(groupToday.hidden, false);
  assert.equal(groupWeek.hidden, false);
  assert.equal(emptyBox.hidden, true);
}

// 3. Static CSP hygiene check on rebuilt notification PHP, CSS & JS files
for (const rel of [
  'app/admin/notifications.php',
  'app/pages/notifications.php',
  'assets/js/admin-notifications.js',
  'assets/js/player-notifications.js',
]) {
  const code = fs.readFileSync(path.join(root, rel), 'utf8');
  assert.ok(!/\bon(?:click|submit|change|input|load|error)\s*=/i.test(code), 'no inline JS handler in ' + rel);
  assert.ok(!/\bstyle\s*=\s*["']/i.test(code), 'no inline style attribute in ' + rel);
  assert.ok(!code.includes('.innerHTML'), 'no innerHTML sink in ' + rel);
}

console.log('PASS: notification UI filter, preview & CSP checks');
