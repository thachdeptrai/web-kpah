/**
 * Node-only verification for Admin Combo Builder math, encoding, and zero unsafe HTML sinks.
 * Run: node tests/combo_shop_ui.test.js
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const builderSrc = fs.readFileSync(path.join(__dirname, '../assets/js/admin-combo-builder.js'), 'utf8');
const playerSrc = fs.readFileSync(path.join(__dirname, '../assets/js/combo-shop.js'), 'utf8');

assert.ok(!/\.innerHTML\s*=/.test(builderSrc), 'admin-combo-builder.js must not use innerHTML');
assert.ok(!/\.innerHTML\s*=/.test(playerSrc), 'combo-shop.js must not use innerHTML');
assert.ok(!/\beval\s*\(/.test(builderSrc) && !/\beval\s*\(/.test(playerSrc), 'no eval in combo JS');

const sandbox = { window: {} };
vm.runInNewContext(builderSrc, sandbox, { filename: 'admin-combo-builder.js' });
const math = sandbox.window.KpComboBuilderMath;
assert.ok(math, 'KpComboBuilderMath exported');

const plain = (v) => JSON.parse(JSON.stringify(v));

assert.deepEqual(plain(math.computeFinalPrice(200000, 50)), { orig: 200000, pct: 50, finalPrice: 100000, savings: 100000 });
assert.deepEqual(plain(math.computeFinalPrice(100000, 30)), { orig: 100000, pct: 30, finalPrice: 70000, savings: 30000 });
assert.deepEqual(plain(math.computeFinalPrice(100000, 99)), { orig: 100000, pct: 95, finalPrice: 5000, savings: 95000 });
assert.equal(math.encodeAttrSpec([{ id: 0, param: 500 }, { id: 5, param: 20 }]), '0-500;5-20');

const est1 = plain(math.estimateMailCount([
  { kind: 'item', id: 501, qty: 1, class: -1, locked: 1, days: 0, options: [{ id: 0, param: 500 }] },
  { kind: 'potion', id: 14, qty: 5 },
  { kind: 'gem', id: 2, qty: 3, locked: 1 }
]));
assert.deepEqual(est1, { totalSlots: 3, mailCount: 1 });

const est2 = plain(math.estimateMailCount([
  { kind: 'item', id: 501, qty: 16, class: -1, locked: 1, days: 7, options: [{ id: 0, param: 500 }, { id: 5, param: 20 }] },
  { kind: 'item', id: 502, qty: 4, class: 0, locked: 1, days: 0, options: [{ id: 10, param: 200 }] }
]));
assert.deepEqual(est2, { totalSlots: 20, mailCount: 2 });

console.log('PASS: combo shop JS builder & security audit checks');
