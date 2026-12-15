'use strict';
/**
 * Behavioral & strict CSP audit for assets/js/points-mailbox-picker.js.
 * Run: node tests/points_mailbox_ui.test.js
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const src = fs.readFileSync(path.join(root, 'assets/js/points-mailbox-picker.js'), 'utf8');

assert.ok(!/eval\s*\(|new\s+Function\s*\(|innerHTML\s*=|document\.write\s*\(/i.test(src), 'no unsafe HTML/JS sinks');
assert.ok(!/\.style\./.test(src), 'no inline .style mutations under strict CSP');
assert.ok(!/(?:fetch|XMLHttpRequest|WebSocket)\s*\(/i.test(src), 'no unexpected network requests');

function makeNode(tag, attrs = {}) {
  const listeners = {};
  const classes = new Set();
  const node = {
    tagName: String(tag || 'DIV').toUpperCase(),
    attrs: { ...attrs },
    children: [],
    value: '',
    checked: false,
    hidden: false,
    required: false,
    max: '',
    textContent: '',
    className: '',
    classList: {
      toggle(c, force) {
        const on = force === undefined ? !classes.has(c) : !!force;
        if (on) classes.add(c); else classes.delete(c);
        node.className = Array.from(classes).join(' ');
      },
      contains(c) { return classes.has(c); }
    },
    appendChild(ch) { this.children.push(ch); return ch; },
    removeChild(ch) {
      const idx = this.children.indexOf(ch);
      if (idx >= 0) this.children.splice(idx, 1);
      return ch;
    },
    get firstChild() { return this.children[0] || null; },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    fire(ev, payload) { (listeners[ev] || []).forEach(fn => fn(payload || {})); },
    closest() { return null; },
    querySelector() { return null; },
    querySelectorAll() { return []; }
  };
  return node;
}

const catEl = makeNode('script');
catEl.textContent = JSON.stringify({
  potions: [{ id: 14, name: 'Hoa Tuyết', icon: '/res/images_potion/14.png' }],
  gems: [{ id: 266, name: 'Ngọc Rồng 7 Sao', icon: '/res/images_gem/50.png' }],
  items: [{ id: 616, name: 'Đại Bạch Thử', icon_id: 616, level: 1, icon: '/res/icon/616.png' }],
  attributes: [
    { id: 4, name: 'Sức mạnh', percent: false, min: 1, max: 127, display_multiplier: 1 },
    { id: 33, name: 'Sinh lực', percent: false, min: 1, max: 127, display_multiplier: 1000 }
  ]
});

const titleField = makeNode('input');
const iconField = makeNode('input');
const itemField = makeNode('input');
const srcField = makeNode('input');
srcField.value = 'data_item';
const form = makeNode('form');
form.querySelector = sel => {
  if (sel === 'input[name="title"]') return titleField;
  if (sel === 'input[name="icon_id"]') return iconField;
  if (sel === 'input[name="item_id"]') return itemField;
  if (sel === 'input[name="item_source"]') return srcField;
  return null;
};

const radioMail = makeNode('input'); radioMail.value = 'mailbox'; radioMail.checked = true;
const radioManual = makeNode('input'); radioManual.value = 'manual'; radioManual.checked = false;
const fieldsWrap = makeNode('div');
const kindSel = makeNode('select'); kindSel.value = 'item';
const refInput = makeNode('input');
const amountInput = makeNode('input'); amountInput.value = '1';
const amountWrap = makeNode('div');
const pickerWrap = makeNode('div');
const equipOpts = makeNode('div');
const lockOpt = makeNode('div');
const searchInput = makeNode('input');
const resultsBox = makeNode('div');
const previewBox = makeNode('div');
const optHidden = makeNode('input');
const optTagsBox = makeNode('div');
const optSearch = makeNode('input');
const optSel = makeNode('select');
const optParam = makeNode('input'); optParam.value = '1';
const optAddBtn = makeNode('button');
const optMsg = makeNode('p');

const editor = makeNode('div');
editor.closest = sel => (sel === 'form' ? form : null);
editor.querySelectorAll = sel => (sel === 'input[name="delivery_mode"]' ? [radioMail, radioManual] : []);
editor.querySelector = sel => ({
  '[data-pmb-fields]': fieldsWrap,
  'select[name="mail_reward_kind"]': kindSel,
  'input[name="mail_ref_id"]': refInput,
  'input[name="mail_amount"]': amountInput,
  '[data-pmb-amount-wrap]': amountWrap,
  '[data-pmb-picker-wrap]': pickerWrap,
  '[data-pmb-equip-opts]': equipOpts,
  '[data-pmb-lock-opt]': lockOpt,
  '[data-pmb-search]': searchInput,
  '[data-pmb-results]': resultsBox,
  '[data-pmb-preview]': previewBox,
  'input[name="mail_item_options"]': optHidden,
  '[data-pmb-option-tags]': optTagsBox,
  '[data-pmb-opt-search]': optSearch,
  '[data-pmb-opt-select]': optSel,
  '[data-pmb-opt-param]': optParam,
  '[data-pmb-opt-add]': optAddBtn,
  '[data-pmb-opt-msg]': optMsg
}[sel] || null);

vm.runInNewContext(src, {
  document: {
    getElementById: id => (id === 'point-mailbox-catalog' ? catEl : null),
    querySelectorAll: sel => (sel === '[data-point-mailbox-editor]' ? [editor] : []),
    createElement: tag => makeNode(tag)
  }
}, { timeout: 2000 });

assert.equal(fieldsWrap.hidden, false, 'mailbox fields visible when mailbox selected');
assert.equal(pickerWrap.hidden, false);
assert.equal(equipOpts.hidden, false);
assert.equal(resultsBox.children.length, 1, 'shows Đại Bạch Thử in item results');

resultsBox.children[0].fire('click');
assert.equal(refInput.value, '616', 'clicking item populates mail_ref_id');
assert.equal(titleField.value, 'Đại Bạch Thử', 'auto-fills empty title');
assert.equal(iconField.value, '616', 'auto-syncs display icon_id');
assert.equal(itemField.value, '616', 'auto-syncs display item_id');

assert.equal(optSel.children.length, 2, 'populates attribute options from catalog');
optSel.value = '4';
optSel.fire('change');
optParam.value = '25';
optAddBtn.fire('click');
assert.equal(optHidden.value, '[{"id":4,"param":25}]', 'adds option into mail_item_options JSON');
assert.equal(optTagsBox.children.length, 1, 'renders option tag chip');
optAddBtn.fire('click');
assert.ok(/được thêm/.test(optMsg.textContent), 'blocks duplicate option add with friendly message');
optTagsBox.children[0].children[1].fire('click');
assert.equal(optHidden.value, '[]', 'removes option tag when clicking ×');

kindSel.value = 'potion';
kindSel.fire('change');
assert.equal(equipOpts.hidden, true, 'equip options hide for potion');
assert.equal(lockOpt.hidden, true, 'lock option hides for potion');
assert.equal(resultsBox.children.length, 1, 'shows Hoa Tuyết for potion');

kindSel.value = 'bundle';
kindSel.fire('change');
assert.equal(amountWrap.hidden, true, 'amount hides for bundle');
assert.equal(pickerWrap.hidden, true, 'picker hides for bundle');

radioMail.checked = false;
radioManual.checked = true;
radioManual.fire('change');
assert.equal(fieldsWrap.hidden, true, 'manual mode hides mailbox fields cleanly');
assert.equal(refInput.required, false, 'manual mode disables required on hidden mail_ref_id');

console.log('PASS: Point Auto-Mailbox Admin Picker JS & strict CSP audit');
