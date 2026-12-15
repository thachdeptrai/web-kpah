'use strict';
/**
 * Behavioral & CSP safety test for assets/js/lucky-wheel.js (100% full-prize display + Web Audio SFX toggle)
 * and assets/js/admin-reward-picker.js.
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

function makeEl(tag, id, canvasTexts) {
  const attrs = {};
  const listeners = {};
  const classes = new Set();
  const el = {
    tagName: String(tag || 'DIV').toUpperCase(),
    id: id || '',
    _className: '',
    get className() { return this._className; },
    set className(val) {
      this._className = String(val || '');
      classes.clear();
      this._className.split(/\s+/).filter(Boolean).forEach(c => classes.add(c));
    },
    textContent: '',
    title: '',
    value: '',
    checked: false,
    disabled: false,
    hidden: false,
    scrollLeft: 0,
    clientWidth: 640,
    width: 520,
    height: 520,
    children: [],
    parentElement: null,
    get firstChild() { return this.children[0] || null; },
    classList: {
      toggle(c, force) {
        const on = force === undefined ? !classes.has(c) : !!force;
        if (on) classes.add(c); else classes.delete(c);
        el._className = Array.from(classes).join(' ');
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
        drawImage() {},
        fillText(txt) {
          if (canvasTexts) canvasTexts.push(String(txt));
        }
      };
    }
  };
  return el;
}

// 1. Verify ALL 18 configured prizes render across Matrix, Radial Wheel & Gacha Strip (zero hidden!), plus Audio mute/unmute
{
  const byId = {};
  const canvasLabels = [];
  const register = (tag, id) => (byId[id] = makeEl(tag, id, canvasLabels));

  // Create 18 distinct prizes (previously prizes #12..#18 were sliced off by slice(0, 11)!)
  const eighteenPrizes = [];
  const rarities = ['gray', 'green', 'purple', 'gold', 'red'];
  for (let i = 1; i <= 18; i++) {
    const rar = rarities[i % rarities.length];
    eighteenPrizes.push({
      id: i,
      title: 'Vat Pham Test #' + i,
      rarity: rar,
      rarityLabel: rar.toUpperCase(),
      icon: '/res/images_gem/' + i + '.png',
      kind: 'gem',
      percent: 1.1,
      microUnits: i === 18 ? 0 : 11000,
      inStock: i !== 18,
      stock: i === 18 ? 0 : null
    });
  }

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
    missUnits: 813000,
    pityCount: 149,
    pityTarget: 150,
    prizes: eighteenPrizes
  });

  const soundBtn = register('button', 'mw-sound-toggle');
  const soundIcon = register('span', 'mw-sound-icon');
  const soundLabel = register('span', 'mw-sound-label');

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
  const pityBox = register('div', 'mw-pity-box');
  const pityCountEl = register('strong', 'mw-pity-count');
  pityCountEl.textContent = '149';
  const pityProgressEl = register('progress', 'mw-pity-progress');
  pityProgressEl.value = 149;
  pityProgressEl.max = 150;
  const pityRemainEl = register('p', 'mw-pity-remain');
  const statusEl = register('p', 'mw-status-line');
  const histEl = register('div', 'mw-history-list');
  const fameEl = register('div', 'mw-fame-list');
  const modal = register('div', 'mw-result-modal');
  modal.setAttribute('hidden', 'hidden');
  const resultGrid = register('div', 'mw-result-grid');
  const resultKicker = register('span', 'mw-result-kicker');
  const resultTitle = register('h3', 'mw-result-title');
  const resultNote = register('p', 'mw-result-note');
  const resultMailLink = register('a', 'mw-result-mail-link');

  const btnMatrix = makeEl('button'); btnMatrix.setAttribute('data-wheel-mode', 'matrix');
  const btnCircle = makeEl('button'); btnCircle.setAttribute('data-wheel-mode', 'circle');
  const btnStrip = makeEl('button'); btnStrip.setAttribute('data-wheel-mode', 'strip');
  const stMatrix = makeEl('div'); stMatrix.setAttribute('data-wheel-stage', 'matrix');
  const stCircle = makeEl('div'); stCircle.setAttribute('data-wheel-stage', 'circle');
  const stStrip = makeEl('div'); stStrip.setAttribute('data-wheel-stage', 'strip');
  const spinX1 = makeEl('button'); spinX1.setAttribute('data-spin-trigger', '1');
  const demoX10 = makeEl('button'); demoX10.setAttribute('data-demo-trigger', '10');

  let oscStartedCount = 0;
  const storage = {};
  class FakeAudioContext {
    constructor() {
      this.currentTime = 0;
      this.state = 'running';
      this.destination = {};
    }
    resume() { this.state = 'running'; }
    createGain() {
      return {
        gain: { value: 1, setValueAtTime(v) { this.value = v; }, linearRampToValueAtTime() {}, exponentialRampToValueAtTime() {} },
        connect() {}
      };
    }
    createDynamicsCompressor() {
      return { threshold: { value: 0 }, ratio: { value: 1 }, connect() {} };
    }
    createOscillator() {
      return {
        type: 'triangle',
        frequency: { setValueAtTime() {}, exponentialRampToValueAtTime() {} },
        connect() {},
        start() { oscStartedCount++; },
        stop() {}
      };
    }
  }

  let fetchCalls = 0;
  let flushFetch = null;
  const fakeFetch = (url, opts) => {
    fetchCalls++;
    assert.equal(url, '/api/lucky-wheel-spin');
    const parsed = JSON.parse(opts.body);
    assert.equal(parsed.char_id, 101);
    assert.equal(parsed.spin_count, 1);
    return {
      then(cb1) {
        const p1 = cb1({
          status: 200,
          json() {
            return {
              then(cbJson) {
                return cbJson({
                  ok: true,
                  balance: 240 - (fetchCalls - 1) * 10,
                  pity_count: fetchCalls === 1 ? 0 : 1,
                  pity_target: 150,
                  unclaimed_mail_count: fetchCalls,
                  next_token: (fetchCalls === 1 ? 'b' : 'c').repeat(32),
                  results: fetchCalls === 1
                    ? [
                        { index: 0, is_win: true, prize_id: 16, title: 'Vat Pham Tim #16', rarity: 'purple', icon_url: '/res/images_gem/16.png', mail_id: 55, is_pity: false },
                        { index: 1, is_win: true, prize_id: 17, title: 'Vat Pham Test #17', rarity: 'red', icon_url: '/res/images_gem/17.png', mail_id: 56, is_pity: true }
                      ]
                    : [{ index: 0, is_win: true, prize_id: 14, title: 'Vat Pham Vang #14', rarity: 'gold', icon_url: '/res/images_gem/14.png', mail_id: 57, is_pity: false }]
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
      if (sel === '[data-demo-trigger]') return [demoX10];
      return [];
    }
  };

  vm.runInNewContext(wheelSrc, {
    window: {
      devicePixelRatio: 1,
      matchMedia: () => ({ matches: false }),
      location: { href: '' },
      AudioContext: FakeAudioContext
    },
    document,
    localStorage: {
      getItem: k => (Object.prototype.hasOwnProperty.call(storage, k) ? storage[k] : null),
      setItem: (k, v) => { storage[k] = String(v); }
    },
    Image: function () {},
    fetch: fakeFetch,
    performance: { now: () => 100 },
    requestAnimationFrame: fn => setTimeout(() => fn(4000), 0),
    setTimeout
  }, { timeout: 2000 });

  // Verify 100% of all 18 prizes appear on Matrix Board, Radial Wheel, and Gacha Strip (zero hidden!)
  const matrixTitles = board.children
    .flatMap(tile => tile.children.map(ch => ch.textContent))
    .join(' | ');
  const stripTitles = stripTrack.children
    .flatMap(card => card.children.map(ch => ch.textContent))
    .join(' | ');
  const radialTitles = canvasLabels.join(' | ');

  for (let i = 1; i <= 18; i++) {
    const expected = 'Vat Pham Test #' + i;
    assert.ok(matrixTitles.includes(expected), 'Matrix board MUST display prize #' + i + ' (no hidden items)');
    assert.ok(radialTitles.includes(expected), 'Radial wheel MUST display prize #' + i + ' (no hidden items)');
    assert.ok(stripTitles.includes(expected), 'Gacha strip MUST display prize #' + i + ' (no hidden items)');
  }
  assert.ok(board.className.includes('mw-cols-6') && board.className.includes('mw-rows-6'), '18 prizes + miss expands matrix dynamically to 6x6 hollow perimeter (20 slots)');

  // Verify default Sound state is ON and plays audio cues
  assert.equal(soundBtn.getAttribute('aria-pressed'), 'true', 'Sound is enabled by default');
  assert.equal(soundIcon.textContent, '🔊');
  assert.ok(soundLabel.textContent.includes('BẬT'));

  btnCircle.trigger('click');
  assert.ok(oscStartedCount > 0, 'Switching UI mode plays tactile Web Audio click when sound is ON');

  const beforeSpinNotes = oscStartedCount;
  spinX1.trigger('click');
  flushFetch();
  assert.ok(oscStartedCount > beforeSpinNotes + 4, 'Winning Red jackpot plays multi-note Web Audio fanfare when sound is ON');
  assert.equal(balEl.textContent, '240');
  assert.equal(pityCountEl.textContent, '0', 'Real pity hit resets pity counter UI to 0');
  assert.equal(pityProgressEl.value, 0, 'Native <progress> updates cleanly without inline style');
  const modalTexts = resultGrid.children.flatMap(c => c.children.flatMap(core => core.children.map(x => x.textContent))).join(' | ');
  assert.ok(modalTexts.includes('BẢO HIỂM 150'), 'Result modal shows ★ BẢO HIỂM 150 badge on pity hit');
  assert.equal(fameEl.children.length, 1, 'Hall of Fame live prepend ONLY includes Gold/Red (excludes Purple)');
  assert.ok(fameEl.children[0].className.includes('mw-rarity-red'), 'Hall of Fame live entry is the Red win, not Purple');
  assert.ok(statusEl.textContent.includes('Hòm thư'));

  // Toggle Sound OFF -> persisted to localStorage and completely silent during spin!
  soundBtn.trigger('click');
  assert.equal(soundBtn.getAttribute('aria-pressed'), 'false', 'Clicking sound toggle mutes audio');
  assert.equal(soundIcon.textContent, '🔇');
  assert.ok(soundLabel.textContent.includes('TẮT'));
  assert.equal(storage.kp_wheel_sound_muted, '1', 'Mute state saved to localStorage');

  const mutedBaseline = oscStartedCount;
  spinX1.trigger('click');
  flushFetch();
  assert.equal(oscStartedCount, mutedBaseline, 'Zero Web Audio notes played while muted');
  assert.equal(fameEl.children.length, 2, 'Gold win also prepends to Hall of Fame');

  // Toggle Sound back ON -> plays confirmation chime
  soundBtn.trigger('click');
  assert.equal(soundBtn.getAttribute('aria-pressed'), 'true', 'Clicking sound toggle again unmutes audio');
  assert.equal(storage.kp_wheel_sound_muted, '0');
  assert.ok(oscStartedCount > mutedBaseline, 'Unmuting plays subtle confirmation chime');

  // Verify Free Demo x10 mode: ZERO API fetch, ZERO Point/mail/history/fame writes, uses exact Admin prize odds!
  const fetchBeforeDemo = fetchCalls;
  const histBeforeDemo = histEl.children.length;
  const fameBeforeDemo = fameEl.children.length;
  const balBeforeDemo = balEl.textContent;
  const badgeBeforeDemo = mailBadge.textContent;
  const pityBeforeDemo = pityCountEl.textContent;

  demoX10.trigger('click');
  assert.equal(fetchCalls, fetchBeforeDemo, 'Demo spin must NEVER call /api/lucky-wheel-spin');
  assert.equal(resultGrid.children.length, 10, 'Demo x10 renders 10 simulated roll cards');
  assert.equal(histEl.children.length, histBeforeDemo, 'Demo spin must NOT pollute personal history');
  assert.equal(fameEl.children.length, fameBeforeDemo, 'Demo spin must NOT pollute server Hall of Fame');
  assert.equal(balEl.textContent, balBeforeDemo, 'Demo spin must NOT touch Point balance');
  assert.equal(mailBadge.textContent, badgeBeforeDemo, 'Demo spin must NOT touch mailbox count');
  assert.equal(pityCountEl.textContent, pityBeforeDemo, 'Demo spin must NOT touch real 150-spin pity counter');
  assert.ok(resultTitle.textContent.includes('[Chơi thử]'), 'Demo modal clearly displays [Chơi thử]');
  assert.ok(resultKicker.className.includes('is-demo'), 'Demo kicker highlights demo mode');
  assert.equal(resultMailLink.hidden, true, 'Demo modal hides Xem Hòm Thư Web link');
  assert.ok(resultNote.textContent.includes('CHƠI THỬ'), 'Demo modal clarifies zero real items granted');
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
    window: { confirm: () => false },
    document
  }, { timeout: 2000 });

  assert.equal(sumOut.textContent, '100.00%');
  let prevented = false;
  deleteForm.trigger('submit', { preventDefault() { prevented = true; } });
  assert.equal(prevented, true);
}

console.log('PASS: Lucky Wheel 100% full-prize display (18+ items), Web Audio SFX mute/unmute & strict CSP audit');
