/* Health Check – "Warning" tab: Early Warning. Shows what the server computed (Domain/EarlyWarning.php): the level, a deviation radar with a
 * breathing pulse, one animated baseline band per signal (today's marker, last 7 days, direction), a 30-day timeline, what contributed in
 * plain words and the settings (sensitivity, notification, webhook, quiet hours). Plain SVG/DOM + CSS transitions (compositor friendly), no
 * dependencies; motion is switched off by prefers-reduced-motion. Wording is neutral: deviation from the own normal, never a diagnosis.
 * Pure helpers are exported (HC.warn._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var W = HC.warn = { cache: null };
  var NS = 'http://www.w3.org/2000/svg';
  var SPAN = 4; // the band shows the own normal ± 4 spreads

  /* ---------- pure helpers ---------- */
  var LEVELS = { none: { cls: 'hc-ew-none', icon: '–' }, calm: { cls: 'hc-ew-calm', icon: '✓' }, watch: { cls: 'hc-ew-watch', icon: '◐' }, alert: { cls: 'hc-ew-alert', icon: '!' } };
  function levelMeta(l) { return LEVELS[l] || LEVELS.none; }
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  /* position 0..1 of a value on the band (median in the middle, ±SPAN spreads at the edges; kept inside so the dot stays visible) */
  function bandPos(value, median, sd) {
    if (!sd || sd <= 0) { return 0.5; }
    return clamp(0.5 + (value - median) / (2 * SPAN * sd), 0.03, 0.97);
  }
  /* [from, to] of the zone median ± k spreads, 0..1 */
  function zone(k) { return [clamp(0.5 - k / (2 * SPAN), 0, 1), clamp(0.5 + k / (2 * SPAN), 0, 1)]; }
  /* what the value is compared with the own normal: up | down | ok | harmless (clearly away, but in the direction that does not signal strain) */
  function stateOf(s) {
    if (s.z >= 1) { return s.dir > 0 ? 'up' : 'down'; }
    if (s.z <= -1.5) { return 'harmless'; }
    return 'ok';
  }
  function fmtValue(key, v) {
    if (v === null || v === undefined || isNaN(v)) { return '–'; }
    switch (key) {
      case 'rhr': return HC.num(v, 0) + ' bpm';
      case 'hrv': return HC.num(v, 0) + ' ms';
      case 'resp': return HC.num(v, 1) + '/min';
      case 'temp': return HC.num(v, 2) + ' °C';
      case 'spo2': return HC.num(v * 100, 1) + ' %';
      case 'sleep': return HC.hm(v);
      case 'eff': return HC.num(v * 100, 0) + ' %';
    }
    return HC.num(v, 1);
  }
  /* size of the difference between value and normal, in the unit of the signal */
  function fmtDelta(key, a, b) {
    var d = Math.abs(a - b);
    switch (key) {
      case 'rhr': return HC.num(d, 0) + ' bpm';
      case 'hrv': return HC.num(d, 0) + ' ms';
      case 'resp': return HC.num(d, 1) + '/min';
      case 'temp': return HC.num(d, 2) + ' °C';
      case 'spo2': return HC.num(d * 100, 1) + ' ' + t('ew_pp');
      case 'sleep': return HC.hm(d);
      case 'eff': return HC.num(d * 100, 0) + ' ' + t('ew_pp');
    }
    return HC.num(d, 1);
  }
  W.contributionText = function (c) {
    return t('ew_c_' + c.key, { value: fmtValue(c.key, c.value), base: fmtValue(c.key, c.median), delta: fmtDelta(c.key, c.value, c.median) });
  };
  function countLevels(days) {
    var n = { alert: 0, watch: 0, calm: 0, none: 0 };
    (days || []).forEach(function (d) { n[d.level] = (n[d.level] || 0) + 1; });
    return n;
  }
  /* polygon points of the radar for axes [{z}] on a circle of radius R (z = 4 spreads at the rim) */
  function radarPoints(zs, cx, cy, R) {
    var n = zs.length;
    return zs.map(function (z, i) {
      var a = -Math.PI / 2 + 2 * Math.PI * i / n, r = R * clamp(Math.max(0, z), 0, SPAN) / SPAN;
      return (cx + r * Math.cos(a)).toFixed(1) + ',' + (cy + r * Math.sin(a)).toFixed(1);
    }).join(' ');
  }
  W._pure = { bandPos: bandPos, zone: zone, stateOf: stateOf, fmtValue: fmtValue, fmtDelta: fmtDelta, countLevels: countLevels, radarPoints: radarPoints, levelMeta: levelMeta, SPAN: SPAN };

  /* ---------- small DOM helpers ---------- */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, attrs[k]); } });
    (kids || []).forEach(function (c) { el.appendChild(c); });
    return el;
  }
  function stxt(tag, attrs, text) { var el = s(tag, attrs); el.textContent = text; return el; }
  function sigName(k) { return t('ew_s_' + k); }
  function levelName(l) { return t('ew_lv_' + l); }
  function nextFrame(fn) { if (root.requestAnimationFrame) { root.requestAnimationFrame(function () { root.requestAnimationFrame(fn); }); } else { fn(); } }

  /* ---------- the radar with the breathing pulse ---------- */
  function radar(w) {
    var size = 280, c = size / 2, R = 96, sigs = w.signals;
    var zs = sigs.map(function (x) { return x.z; });
    var lv = w.level;
    var label = t('ew_radar_label', { list: sigs.map(function (x) { return sigName(x.key) + ' ' + HC.num(Math.max(0, x.z), 1); }).join(', ') || '–' });
    var svg = s('svg', { viewBox: '-40 0 ' + (size + 80) + ' ' + size, class: 'hc-ew-radar hc-ew-' + lv, role: 'img', 'aria-label': label });
    // breathing pulse behind the rings: slower when calm, quicker when it is an alert (decorative)
    var pulse = s('g', { class: 'hc-ew-pulses', 'aria-hidden': 'true' });
    [0, 1, 2].forEach(function (i) { pulse.appendChild(s('circle', { cx: c, cy: c, r: 30, class: 'hc-ew-pulse', style: 'animation-delay:' + (i * 0.9) + 's' })); });
    svg.appendChild(pulse);
    [1, 2, 3, 4].forEach(function (z) { svg.appendChild(s('circle', { cx: c, cy: c, r: R * z / SPAN, class: 'hc-ew-ring' + (z === 4 ? ' hc-ew-rim' : '') })); });
    if (w.rules) { svg.appendChild(s('circle', { cx: c, cy: c, r: R * w.rules.zDev / SPAN, class: 'hc-ew-thresh' })); }
    if (sigs.length >= 3) {
      sigs.forEach(function (x, i) {
        var a = -Math.PI / 2 + 2 * Math.PI * i / sigs.length;
        svg.appendChild(s('line', { x1: c, y1: c, x2: c + R * Math.cos(a), y2: c + R * Math.sin(a), class: 'hc-ew-axis' }));
        var lx = c + (R + 20) * Math.cos(a), ly = c + (R + 20) * Math.sin(a);
        var anchor = Math.abs(Math.cos(a)) < 0.2 ? 'middle' : (Math.cos(a) > 0 ? 'start' : 'end');
        svg.appendChild(stxt('text', { x: lx + (anchor === 'start' ? -6 : anchor === 'end' ? 6 : 0), y: ly + 4, 'text-anchor': anchor, class: 'hc-ew-axl' + (x.dev ? ' hc-ew-axl-dev' : '') }, sigName(x.key)));
      });
      var g = s('g', { class: 'hc-ew-shape', style: 'transform-origin:' + c + 'px ' + c + 'px' });
      g.appendChild(s('polygon', { points: radarPoints(zs, c, c, R), class: 'hc-ew-poly' }));
      sigs.forEach(function (x, i) {
        var pt = radarPoints(zs.map(function (z, j) { return j === i ? z : 0; }), c, c, R).split(' ')[i].split(',');
        g.appendChild(s('circle', { cx: pt[0], cy: pt[1], r: x.dev ? 5 : 3, class: 'hc-ew-vert' + (x.dev ? ' hc-ew-vert-dev' : '') }, [s('title', {})]));
        g.lastChild.firstChild.textContent = t('ew_radar_axis', { name: sigName(x.key), v: HC.num(Math.max(0, x.z), 1) });
      });
      svg.appendChild(g);
    }
    svg.appendChild(s('circle', { cx: c, cy: c, r: 24, class: 'hc-ew-core' }));
    svg.appendChild(stxt('text', { x: c, y: c + 6, 'text-anchor': 'middle', class: 'hc-ew-core-t' }, levelMeta(lv).icon));
    return svg;
  }

  /* ---------- one baseline band per signal ---------- */
  function bandRow(sig, rules) {
    var st = stateOf(sig);
    var meta = sig.dev ? 'hc-ew-dev' : (st === 'ok' ? 'hc-ew-okay' : 'hc-ew-soft');
    var stateText = t(st === 'up' ? 'ew_dir_up' : st === 'down' ? 'ew_dir_down' : st === 'harmless' ? 'ew_dir_bad' : 'ew_dir_ok');
    var rawUp = sig.value > sig.median;
    var arrow = st === 'ok' ? '' : (rawUp ? '▲ ' : '▼ ');
    var label = t('ew_band_label', { name: sigName(sig.key), value: fmtValue(sig.key, sig.value), base: fmtValue(sig.key, sig.median), state: stateText });
    var tol = zone(rules.zDev), core = zone(1);
    var dots = sig.recent.slice(0, 6).map(function (v) {
      return v === null || v === undefined ? null : h('i', { class: 'hc-ew-rd', style: 'left:' + (bandPos(v, sig.median, sig.sd) * 100).toFixed(1) + '%' });
    });
    var marker = h('i', { class: 'hc-ew-mk ' + meta, style: 'left:50%' });
    var track = h('div', { class: 'hc-ew-track' }, [
      h('i', { class: 'hc-ew-tol', style: 'left:' + (tol[0] * 100).toFixed(1) + '%;width:' + ((tol[1] - tol[0]) * 100).toFixed(1) + '%' }),
      h('i', { class: 'hc-ew-zc', style: 'left:' + (core[0] * 100).toFixed(1) + '%;width:' + ((core[1] - core[0]) * 100).toFixed(1) + '%' }),
      h('i', { class: 'hc-ew-mid' })
    ].concat(dots).concat([marker]));
    var target = (bandPos(sig.value, sig.median, sig.sd) * 100).toFixed(1) + '%';
    nextFrame(function () { marker.style.left = target; });
    return h('li', { class: 'hc-ew-row ' + meta }, [
      h('div', { class: 'hc-ew-row-top' }, [h('strong', { text: sigName(sig.key) }),
        h('span', { class: 'hc-ew-val' }, [h('b', { text: fmtValue(sig.key, sig.value) }), h('span', { class: 'hc-muted hc-small', text: ' · ' + t('ew_val_usual', { base: fmtValue(sig.key, sig.median) }) })])]),
      h('div', { class: 'hc-ew-bandwrap', role: 'img', 'aria-label': label }, [track]),
      h('div', { class: 'hc-ew-state' }, [h('span', { class: 'hc-ew-chip ' + meta, text: arrow + stateText })])
    ]);
  }

  /* ---------- 30 day timeline ---------- */
  function timeline(days) {
    var n = days.length, Wd = 600, H = 84, gap = 3, bw = (Wd - gap * (n - 1)) / Math.max(1, n);
    var c = countLevels(days);
    var svg = s('svg', { viewBox: '0 0 ' + Wd + ' ' + H, class: 'hc-ew-tl', role: 'img', 'aria-label': t('ew_timeline_label', { a: c.alert, w: c.watch, c: c.calm }), preserveAspectRatio: 'none' });
    days.forEach(function (d, i) {
      var sc = d.score === null || d.score === undefined ? 0 : d.score;
      var bh = d.level === 'none' ? 6 : clamp(10 + sc / 2.5 * 60, 10, H - 4);
      var rect = s('rect', { x: (i * (bw + gap)).toFixed(1), y: (H - bh).toFixed(1), width: bw.toFixed(1), height: bh.toFixed(1), rx: 3, class: 'hc-ew-bar hc-ew-' + d.level, style: 'animation-delay:' + (i * 14) + 'ms' });
      rect.appendChild(stxt('title', {}, t('ew_tl_day', { day: HC.day(d.day), level: levelName(d.level) })));
      svg.appendChild(rect);
    });
    return svg;
  }

  /* ---------- the view ---------- */
  function hero(w) {
    var lv = w.level, m = levelMeta(lv);
    var left = h('div', { class: 'hc-ew-herotext' }, [
      h('span', { class: 'hc-ew-badge ' + m.cls, 'aria-label': t('ew_sr_level', { level: levelName(lv) }) }, [h('i', { class: 'hc-ew-ping' }), h('span', { text: m.icon + ' ' + levelName(lv) })]),
      h('h2', { class: 'hc-ew-head', text: lv === 'none' ? t('ew_none_title') : t('ew_head_' + lv) }),
      lv === 'none' ? h('p', { class: 'hc-muted', text: w.stale && w.newestDay ? t('ew_stale', { day: HC.day(w.newestDay) }) : t('ew_none_text') }) : h('p', { class: 'hc-ew-sugg', text: t('ew_sugg_' + lv) }),
      lv === 'none' ? null : h('p', { class: 'hc-muted hc-small', text: t('ew_asof', { day: HC.day(w.day) }) + ' · ' + t('ew_count', { a: w.count, b: w.usable }) + (w.streak >= 2 ? ' · ' + t('ew_streak', { n: w.streak }) : '') }),
      w.missing && w.missing.length && lv !== 'none' ? h('p', { class: 'hc-muted hc-small', text: t('ew_missing', { list: w.missing.map(function (x) { return sigName(x.key); }).join(', ') }) }) : null,
      h('p', { class: 'hc-ew-nodiag', text: t('ew_nodiag') })
    ]);
    return h('section', { class: 'hc-card hc-ew-hero hc-ew-' + lv }, [h('h1', { class: 'hc-ew-h1', text: t('ew_title') }), h('p', { class: 'hc-muted', text: t('ew_intro') }),
      h('div', { class: 'hc-ew-herogrid' }, [h('div', { class: 'hc-ew-radarbox' }, [radar(w)]), left])]);
  }

  function settingsCard(w, ui, reload) {
    var p = w.prefs;
    var save = function (patch, quiet) {
      HC.api('PUT', '/api/warn/settings', patch).then(function (res) { W.cache = res; if (!quiet) { ui.toast(t('ew_saved')); } if (patch.sensitivity) { reload(res); } }, function (e) { ui.toast(ui.errText(e), true); });
    };
    var sens = h('div', { class: 'hc-seg', role: 'radiogroup', 'aria-label': t('ew_sens') }, ['low', 'normal', 'high'].map(function (k) {
      var b = h('button', { type: 'button', class: 'hc-seg-b', role: 'radio', 'aria-checked': p.sensitivity === k ? 'true' : 'false', 'aria-pressed': p.sensitivity === k ? 'true' : 'false', text: t('ew_sens_' + k) });
      b.addEventListener('click', function () { save({ sensitivity: k }); });
      return b;
    }));
    var hint = h('p', { class: 'hc-muted hc-small', text: t('ew_sens_hint_' + p.sensitivity) });
    var nt = h('input', { type: 'checkbox', checked: p.notify ? true : null });
    var wh = h('input', { type: 'checkbox', checked: p.webhook ? true : null, disabled: p.webhookAvailable ? null : true });
    var qf = h('input', { type: 'time', value: p.quietFrom, 'aria-label': t('ew_quiet_from') });
    var qt = h('input', { type: 'time', value: p.quietTo, 'aria-label': t('ew_quiet_to') });
    nt.addEventListener('change', function () { save({ notify: nt.checked }); });
    wh.addEventListener('change', function () { save({ webhook: wh.checked }); });
    var quiet = function () { if (qf.value && qt.value) { save({ quietFrom: qf.value, quietTo: qt.value }); } };
    qf.addEventListener('change', quiet); qt.addEventListener('change', quiet);
    return ui.card(t('ew_settings_title'), [
      h('h3', { text: t('ew_sens') }), sens, hint,
      h('label', { class: 'hc-check' }, [nt, h('span', { text: t('ew_notify') })]), h('p', { class: 'hc-muted hc-small', text: t('ew_notify_hint') }),
      h('div', { class: 'hc-row' }, [h('strong', { text: t('ew_quiet') }), h('label', { class: 'hc-field hc-inline' }, [h('span', { text: t('ew_quiet_from') }), qf]), h('label', { class: 'hc-field hc-inline' }, [h('span', { text: t('ew_quiet_to') }), qt])]),
      h('label', { class: 'hc-check' }, [wh, h('span', { text: t('ew_webhook') })]), h('p', { class: 'hc-muted hc-small', text: p.webhookAvailable ? t('ew_webhook_hint') : t('ew_webhook_off') })
    ], { id: 'hc-ew-settings' });
  }

  function draw(main, w, ui) {
    HC.clear(main);
    W.cache = w;
    main.appendChild(hero(w));
    if (w.level !== 'none' || w.signals.length) {
      if (HC.replay && !w.stale) { main.appendChild(HC.replay.card(ui)); }
      if (w.signals.length) {
        main.appendChild(ui.card(t('ew_signals_title'), [h('p', { class: 'hc-muted hc-small', text: t('ew_signals_hint') }),
          h('ul', { class: 'hc-ew-rows' }, w.signals.map(function (x) { return bandRow(x, w.rules); }))], { cls: 'hc-ew-signals' }));
      }
      main.appendChild(ui.card(t('ew_timeline_title'), [timeline(w.days.slice(-30)),
        h('div', { class: 'hc-legend' }, ['calm', 'watch', 'alert'].map(function (k) { return h('span', {}, [h('i', { class: 'hc-ew-sw hc-ew-' + k }), levelName(k)]); })),
        h('p', { class: 'hc-muted hc-small', text: w.episodes.count ? t('ew_ep_some', { n: w.episodes.count, d: w.episodes.days, day: HC.day(w.episodes.last) }) : t('ew_ep_none', { d: w.episodes.days }) })], { cls: 'hc-ew-timelinecard' }));
      main.appendChild(ui.card(t('ew_contrib_title'), w.contributors.length ? [h('ul', { class: 'hc-tips' }, w.contributors.map(function (c) { return h('li', { class: c.dev ? 'hc-ew-li-dev' : '', text: W.contributionText(c) }); }))] : [h('p', { class: 'hc-muted', text: t('ew_contrib_none') })]));
    }
    main.appendChild(settingsCard(w, ui, function (res) { draw(main, res, ui); }));
    var how = w.rules ? t('ew_how', { z: HC.num(w.rules.zDev, w.rules.zDev % 1 ? 2 : 1), w: w.rules.nWatch, a: w.rules.nAlert }) : t('ew_how', { z: '1.5', w: 2, a: 3 });
    main.appendChild(h('details', { class: 'hc-how hc-card' }, [h('summary', { text: t('ew_how_title') }), h('p', { class: 'hc-small', text: how }), h('p', { class: 'hc-disclaimer', text: t('ew_nodiag') })]));
  }

  W.view = function (main, ui) {
    HC.clear(main);
    var slot = h('div', { class: 'hc-skel', 'aria-busy': 'true' }, [h('p', { class: 'hc-muted', text: t('ew_loading') })]);
    main.appendChild(slot);
    HC.api('GET', '/api/warn').then(function (w) { draw(main, w, ui); }, function (e) { HC.clear(slot).appendChild(h('p', { text: ui.errText(e) })); });
  };

  /* ---------- compact card for Today (loads on its own) ---------- */
  W.todayCard = function (ui) {
    var host = h('div', { class: 'hc-ew-today', hidden: true });
    HC.api('GET', '/api/warn').then(function (w) {
      if (w.level === 'none') { return; }
      var lv = w.level, m = levelMeta(lv);
      var mini = s('svg', { viewBox: '0 0 56 56', class: 'hc-ew-mini hc-ew-' + lv, 'aria-hidden': 'true' }, [
        s('circle', { cx: 28, cy: 28, r: 12, class: 'hc-ew-pulse' }), s('circle', { cx: 28, cy: 28, r: 12, class: 'hc-ew-pulse', style: 'animation-delay:.9s' }), s('circle', { cx: 28, cy: 28, r: 10, class: 'hc-ew-core' })]);
      var a = h('a', { class: 'hc-ew-card hc-ew-' + lv, href: '#warn', 'aria-label': t('ew_card_open') + ': ' + levelName(lv) }, [mini,
        h('div', { class: 'hc-ew-cardtext' }, [h('strong', { text: t('ew_card_title') + ' · ' + levelName(lv) }), h('span', { class: 'hc-muted hc-small', text: t('ew_head_' + lv) }),
          h('span', { class: 'hc-muted hc-small', text: t('ew_count', { a: w.count, b: w.usable }) })]), h('span', { class: 'hc-ew-go', 'aria-hidden': 'true', text: '›' })]);
      host.appendChild(a);
      host.hidden = false;
    }, function () { /* no card without data */ });
    return host;
  };

  if (typeof module === 'object' && module.exports) { module.exports = W; }
})(typeof self !== 'undefined' ? self : this);
