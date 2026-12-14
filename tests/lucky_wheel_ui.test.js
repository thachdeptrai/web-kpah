'use strict';
/**
 * Behavioral & CSP safety test for assets/js/lucky-wheel.js and assets/js/admin-reward-picker.js.
 * Run: node tests/lucky_wheel_ui.test.js
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const wheelSrc = fs.readFileSync(path.join(root, 'assets/js/lucky-wheel.js'), 'utf8');
const pickerSrc = fs.readFileSync(path.join(root, 'assets/js/admin-reward-picker.js'), 'utf8');

for (const [label, code] of [['lucky-wheel.js', wheelSrc], ['admin-reward-picker.js', pickerSrc]]) {
  assert.ok(!/eval\s*\(|new\s+Function\s*\(|innerHTML\s*=|document\.write\s*\(/i.test(code), label + ' must not use dynamic HTML/JS evaluation');
  assert.ok(!/\.style\./.test(code), label + ' must not mutate inline .style under strict style-src CSP');
}

function makeEl(tag, id) {
  const attrs = {};
  const listeners = {};
  const classes = new Set();
  const el = {
    tagName: String(tag || 'DIV').toUpperCase(),
    id: id || '',
    className: '',
    textContent: '',
    value: '',
    checked: false,
    disabled: false,
    hidden: false,
    scrollLeft: 0,
    clientWidth: 640,
    width: 500,
    height: 500,
    children: [],
    parentElement: null,
    get firstChild() { return this.children[0] || null; },
    classList: {
      toggle(c, force) {
        const on = force === undefined ? !classes.has(c) : !!force;
        if (on) classes.add(c); else classes.delete(c);
        el.className = Array.from(classes).join(' ');
      },
      contains(c) { return classes.has(c); }
    },
    setAttribute(k, v) {
      attrs[k] = String(v);
      if (k === 'hidden') this.hidden = true;
    },
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null; },
    removeAttribute(k) {
      delete attrs[k];
      if (k === 'hidden') this.hidden = false;
    },
    appendChild(child) {
      child.parentElement = this;
      this.children.push(child);
      return child;
    },
    insertBefore(child) {
      child.parentElement = this;
      this.children.unshift(child);
      return child;
    },
    removeChild(child) {
      const idx = this.children.indexOf(child);
      if (idx >= 0) this.children.splice(idx, 1);
      return child;
    },
    remove() {
      if (this.parentElement) this.parentElement.removeChild(this);
    },
    addEventListener(ev, fn) {
      (listeners[ev] = listeners[ev] || []).push(fn);
    },
    trigger(ev, payload) {
      (listeners[ev] || []).forEach(fn => fn(payload || {}));
    },
    querySelector() { return null; },
    closest() { return null; },
    focus() {},
    getContext() {
      return {
        save() {}, restore() {}, scale() {}, clearRect() {},
        beginPath() {}, moveTo() {}, arc() {}, closePath() {},
        fill() {}, stroke() {}, translate() {}, rotate() {},
        drawImage() {}, fillText() {}
      };
    }
  };
  return el;
}

// 1. Execute lucky-wheel.js through mode switch & x1 spin
{
  const byId = {};
  const register = (tag, id) => (byId[id] = makeEl(tag, id));
  const dataEl = register('script', 'mw-wheel-data');
  dataEl.textContent = JSON.stringify({
    loggedIn: true,
    loginUrl: '/dang-nhap',
    endpoint: '/api/lucky-wheel-spin',
    csrf: 'csrf-tok-123',
    requestToken: 'a'.repeat(32),
    active: true,
    costX1: 10,
    costX10: 90,
    missPercent: 80,
    prizes: [
      { id: 7, title: 'Ngoc Rong 7 Sao', rarity: 'red', rarityLabel: 'Đỏ', icon: '/res/images_gem/50.png', kind: 'gem', percent: 0.5, inStock: true, stock: 3 },
      { id: 8, title: 'Hoa Tuyet', rarity: 'green', rarityLabel: 'Xanh lục', icon: '/res/images_potion/12.png', kind: 'potion', percent: 5, inStock: true, stock: null }
    ]
  });

  const board = register('div', 'mw-matrix-board');
  register('canvas', 'mw-circle-canvas');
  const stripVp = register('div', 'mw-strip-viewport');
  const stripTrack = register('div', 'mw-strip-track');
  stripVp.appendChild(stripTrack);

  const charSel = register('select', 'mw-char-select');
  charSel.value = '101';
  charSel.selectedIndex = 0;
  charSel.options = [{ value: '101', text: 'dizmegem (Lv.95)' }];

  const skipAnim = register('input', 'mw-skip-anim');
  skipAnim.checked = true;

  const balEl = register('strong', 'mw-point-balance');
  balEl.textContent = '250';
  const mailBadge = register('b', 'mw-mail-badge');
  mailBadge.textContent = '0';
  const statusEl = register('p', 'mw-status-line');
  const histEl = register('div', 'mw-history-list');
  const fameEl = register('div', 'mw-fame-list');
  const modal = register('div', 'mw-result-modal');
  modal.setAttribute('hidden', 'hidden');
  register('div', 'mw-result-grid');
  register('h3', 'mw-result-title');
  register('p', 'mw-result-note');

  const btnMatrix = makeEl('button'); btnMatrix.setAttribute('data-wheel-mode', 'matrix');
  const btnCircle = makeEl('button'); btnCircle.setAttribute('data-wheel-mode', 'circle');
  const btnStrip = makeEl('button'); btnStrip.setAttribute('data-wheel-mode', 'strip');
  const stMatrix = makeEl('div'); stMatrix.setAttribute('data-wheel-stage', 'matrix');
  const stCircle = makeEl('div'); stCircle.setAttribute('data-wheel-stage', 'circle');
  const stStrip = makeEl('div'); stStrip.setAttribute('data-wheel-stage', 'strip');
  const spinX1 = makeEl('button'); spinX1.setAttribute('data-spin-trigger', '1');

  let fetchCalls = 0;
  let flushFetch = null;
  const fakeFetch = (url, opts) => {
    fetchCalls++;
    assert.equal(url, '/api/lucky-wheel-spin');
    const parsed = JSON.parse(opts.body);
    assert.equal(parsed.char_id, 101);
    assert.equal(parsed.spin_count, 1);
    assert.equal(parsed.csrf, 'csrf-tok-123');
    return {
      then(cb1) {
        const p1 = cb1({
          status: 200,
          json() {
            return {
              then(cbJson) {
                return cbJson({
                  ok: true,
                  balance: 240,
                  unclaimed_mail_count: 1,
                  next_token: 'b'.repeat(32),
                  results: [{ index: 0, is_win: true, prize_id: 7, title: 'Ngoc Rong 7 Sao', rarity: 'red', icon_url: '/res/images_gem/50.png', mail_id: 55 }]
                });
              }
            };
          }
        });
        return {
          then(cb2) {
            flushFetch = () => cb2(p1);
            return { catch() {} };
          }
        };
      }
    };
  };

  const document = {
    getElementById(id) { return byId[id] || null; },
    createElement(tag) { return makeEl(tag); },
    createTextNode(txt) { return { textContent: txt }; },
    addEventListener() {},
    querySelectorAll(sel) {
      if (sel === '[data-wheel-mode]') return [btnMatrix, btnCircle, btnStrip];
      if (sel === '[data-wheel-stage]') return [stMatrix, stCircle, stStrip];
      if (sel === '[data-spin-trigger]') return [spinX1];
      return [];
    }
  };

  vm.runInNewContext(wheelSrc, {
    window: { devicePixelRatio: 1, matchMedia: () => ({ matches: false }), location: { href: '' } },
    document,
    localStorage: { getItem: () => null, setItem() {} },
    Image: function () {},
    fetch: fakeFetch,
    performance: { now: () => 0 },
    requestAnimationFrame: fn => setTimeout(() => fn(4000), 0),
    setTimeout
  }, { timeout: 2000 });

  assert.equal(board.children.length, 13, 'matrix board renders 12 perimeter tiles + 1 center box');
  assert.ok(board.children[0].className.includes('mw-pos-0'), 'matrix tile uses CSP-safe CSS Grid position class');

  btnCircle.trigger('click');
  assert.equal(stCircle.hidden, false, 'switching to circle reveals circle stage');
  assert.equal(stMatrix.hidden, true, 'switching to circle hides matrix stage');

  btnStrip.trigger('click');
  assert.equal(stStrip.hidden, false, 'switching to strip reveals strip stage');

  spinX1.trigger('click');
  assert.equal(fetchCalls, 1, 'clicking QUAY triggers POST /api/lucky-wheel-spin');
  flushFetch();
  assert.equal(balEl.textContent, '240', 'Point balance updates live after spin');
  assert.equal(mailBadge.textContent, '1', 'Unclaimed mailbox badge updates live after spin');
  assert.equal(modal.hidden, false, 'Result modal opens after spin');
  assert.equal(histEl.children.length, 1, 'Spin history prepends new win');
  assert.equal(fameEl.children.length, 1, 'Hall of Fame prepends Red win');
  assert.ok(statusEl.textContent.includes('Hòm thư'), 'Status bar confirms delivery to mailbox');
}

// 2. Execute admin-reward-picker.js through % sum validation & data-confirm cancel
{
  const byId = {};
  const register = (tag, id) => (byId[id] = makeEl(tag, id));
  const catEl = register('script', 'awm-catalog-json');
  catEl.textContent = JSON.stringify({
    potions: [{ id: 14, name: 'Hoa Tuyet', icon: '/res/images_potion/14.png' }],
    gems: [{ id: 266, name: 'Ngoc Rong 7 Sao', icon: '/res/images_gem/50.png' }],
    items: [{ id: 616, name: 'Dai Bach Thu', level: 1, icon: '/res/icon/616.png' }]
  });
  const sumOut = register('span', 'awm-pct-sum');
  const pcts = ['80', '10', '5', '3', '1.5', '0.5'].map(v => { const i = makeEl('input'); i.value = v; return i; });
  const deleteForm = makeEl('form');
  deleteForm.setAttribute('data-confirm', 'Xóa ô phần thưởng này?');

  let confirmAnswer = false;
  const document = {
    getElementById(id) { return byId[id] || null; },
    createElement(tag) { return makeEl(tag); },
    querySelectorAll(sel) {
      if (sel === '[data-wheel-pct]') return pcts;
      if (sel === 'form[data-confirm]') return [deleteForm];
      return [];
    }
  };

  vm.runInNewContext(pickerSrc, {
    window: { confirm: () => confirmAnswer },
    document
  }, { timeout: 2000 });

  assert.equal(sumOut.textContent, '100.00%', 'Admin 6-bucket percentage sum equals 100.00%');
  assert.equal(sumOut.className, 'awm-sum-ok');
  pcts[0].value = '75';
  pcts[0].trigger('input');
  assert.equal(sumOut.textContent, '95.00%');
  assert.equal(sumOut.className, 'awm-sum-bad');

  let prevented = false;
  deleteForm.trigger('submit', { preventDefault() { prevented = true; } });
  assert.equal(prevented, true, 'CSP-safe data-confirm cancels form submission when declined');
}

console.log('PASS: Lucky Wheel 3-mode UI & Admin Picker VM execution + strict CSP audit');
