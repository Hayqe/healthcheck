/* Node tests for the time machine (js/hc-replay.js, js/hc-i18n-replay.js): node tests/frontend/replay.test.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
try { require('../../js/hc-i18n-090.js'); } catch (e) { /* optional */ }
const add = require('../../js/hc-i18n-replay.js');
const R = require('../../js/hc-replay.js');
const P = R._pure;
const JS = path.join(__dirname, '../../js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];

test('i18n: en/de/it/es have the same keys, same placeholders, no empty text', () => {
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  const keys = Object.keys(add.en).sort();
  assert.ok(keys.length >= 40, 'enough keys');
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l + ' keys');
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' placeholders ' + k); });
  });
  LANGS.forEach((l) => assert.strictEqual(i18n.dict[l].rp_title, add[l].rp_title));
});
test('i18n: translations are real translations (not the English text)', () => {
  const same = new Set(['rp_n_hrv', 'rp_sp_2', 'rp_ring_movement']);
  ['de', 'it', 'es'].forEach((l) => Object.keys(add.en).forEach((k) => { if (!same.has(k) && add.en[k].length > 12) { assert.notStrictEqual(add[l][k], add.en[k], l + ' still English: ' + k); } }));
});
test('i18n: every key used by hc-replay.js exists (literal, mapped and borrowed from the warning texts)', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-replay.js'), 'utf8');
  const used = new Set(); const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m;
  while ((m = re.exec(src))) { used.add(m[1]); }
  const mapped = [...src.matchAll(/'(rp_[a-z0-9_]+)'/g)].map((x) => x[1]);
  mapped.forEach((k) => used.add(k));
  LANGS.forEach((l) => [...used].forEach((k) => assert.ok(i18n.dict[l][k], l + ' missing ' + k)));
  ['none', 'calm', 'watch', 'alert'].forEach((k) => LANGS.forEach((l) => assert.ok(i18n.dict[l]['ew_lv_' + k], 'ew_lv_' + k)));
  ['rhr', 'hrv', 'resp', 'temp', 'spo2', 'sleep', 'eff'].forEach((k) => LANGS.forEach((l) => assert.ok(i18n.dict[l]['ew_s_' + k], 'ew_s_' + k)));
});
test('wording: the film is not a diagnosis (the shared no-diagnosis text is shown under it)', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-replay.js'), 'utf8');
  assert.ok(/t\('ew_nodiag'\)/.test(src));
  LANGS.forEach((l) => assert.ok(!/diagnos(e|is|tic)|Diagnose stellen|diagnostic/i.test(add[l].rp_intro + add[l].rp_summary) || /not|kein|non|no /i.test(add[l].rp_intro)));
});

const frame = (day, z, extra) => Object.assign({ day, level: 'calm', score: 0.4, count: 0, signals: z, rings: [70, 80, 60], nums: null }, extra || {});
const sig = (z) => ({ z, value: 50, median: 48, dev: z >= 1.5 });

test('axesOf: only signals with at least 3 days, in a fixed order', () => {
  const days = [frame('d1', { hrv: sig(1), rhr: sig(2), temp: sig(1) }), frame('d2', { rhr: sig(0), hrv: sig(0) }), frame('d3', { rhr: sig(1), hrv: sig(1), temp: sig(0) })];
  assert.deepStrictEqual(P.axesOf(days), ['rhr', 'hrv']);
  assert.deepStrictEqual(P.axesOf([]), []);
});
test('zOf: negative strain counts as 0, capped at the rim, missing is null', () => {
  assert.strictEqual(P.zOf(frame('d', { rhr: sig(-2) }), 'rhr'), 0);
  assert.strictEqual(P.zOf(frame('d', { rhr: sig(9) }), 'rhr'), 4);
  assert.strictEqual(P.zOf(frame('d', {}), 'rhr'), null);
  assert.strictEqual(P.zOf(null, 'rhr'), null);
});
test('zsAt: interpolates between two days and bridges a missing signal', () => {
  const days = [frame('a', { rhr: sig(0), hrv: sig(2) }), frame('b', { rhr: sig(2) }), frame('c', {})];
  assert.deepStrictEqual(P.zsAt(days, ['rhr', 'hrv'], 0), [0, 2]);
  assert.deepStrictEqual(P.zsAt(days, ['rhr', 'hrv'], 0.5), [1, 2]);
  assert.deepStrictEqual(P.zsAt(days, ['rhr', 'hrv'], 1), [2, 0 + 0], 'hrv missing on b and c → 0');
  assert.deepStrictEqual(P.zsAt(days, ['rhr'], 99), [0], 'clamped to the last day');
  assert.deepStrictEqual(P.zsAt(days, ['rhr'], -5), [0], 'clamped to the first day');
});
test('ringsAt: interpolates, bridges a missing day, null without any value', () => {
  const days = [frame('a', {}, { rings: [10, 20, 30] }), frame('b', {}, { rings: [30, null, 50] }), frame('c', {}, { rings: null })];
  assert.deepStrictEqual(P.ringsAt(days, 0.5), [20, 20, 40]);
  assert.deepStrictEqual(P.ringsAt(days, 2), [null, null, null]);
  assert.deepStrictEqual(P.ringsAt(days, 1.5), [30, null, 50], 'next day without rings keeps the value of the day before');
});
test('points / vertex: rim and centre', () => {
  assert.strictEqual(P.points([0, 0, 0], 100, 100, 90), '100.0,100.0 100.0,100.0 100.0,100.0');
  const top = P.points([4, 0, 0, 0], 100, 100, 80).split(' ')[0];
  assert.strictEqual(top, '100.0,20.0', 'first axis points up');
  assert.strictEqual(P.points([9, 0, 0], 0, 0, 10).split(' ')[0], '0.0,-10.0', 'capped at the rim');
  const v = P.vertex(4, 1, 4, 100, 100, 80);
  assert.ok(Math.abs(v[0] - 180) < 1e-9 && Math.abs(v[1] - 100) < 1e-9, 'second of four axes points right');
});
test('nextPos: advances by days per second and stops at the end', () => {
  assert.deepStrictEqual(P.nextPos(0, 500, 8, 90), { pos: 4, end: false });
  assert.deepStrictEqual(P.nextPos(88.5, 500, 8, 90), { pos: 89, end: true });
  assert.ok(P.SPEEDS[1] < P.SPEEDS[2] && P.SPEEDS[2] < P.SPEEDS[3]);
  assert.deepStrictEqual(P.RANGES, [30, 90, 180, 365]);
});
test('indexOfDay and devList', () => {
  const days = [frame('2026-01-01', {}), frame('2026-01-02', { rhr: sig(2.5), hrv: sig(1.2), resp: sig(0.4), temp: sig(3.1), spo2: sig(1.0) })];
  assert.strictEqual(P.indexOfDay(days, '2026-01-02'), 1);
  assert.strictEqual(P.indexOfDay(days, '1999-01-01'), -1);
  assert.deepStrictEqual(P.devList(days[1], 3).map((x) => x.key), ['temp', 'rhr', 'hrv']);
  assert.strictEqual(P.devList(days[1], 10).length, 4, 'only z >= 1');
  assert.deepStrictEqual(P.devList(days[0]), []);
  assert.deepStrictEqual(P.devList(null), []);
});
test('the card is cleaned up: loops stop when the card leaves the page, reduced motion is respected', () => {
  const src = fs.readFileSync(path.join(JS, 'hc-replay.js'), 'utf8');
  assert.ok(/host\.isConnected/.test(src), 'stops when removed');
  assert.ok(/prefers-reduced-motion/.test(src) && /prefers-reduced-motion/.test(fs.readFileSync(path.join(__dirname, '../../css/hc-replay.css'), 'utf8')));
  assert.ok(!/innerHTML/.test(src), 'no innerHTML');
  assert.ok(!/eval\(|new Function/.test(src));
});

console.log((failed ? 'FAILED ' + failed + ' of ' : 'OK: ') + n + ' tests');
process.exit(failed ? 1 : 0);
