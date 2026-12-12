/* Health Check – "Time machine" (Zeitreise): inside the Warning tab. Plays the last weeks or months back as a film: the shape of the deviation radar
 * grows and shrinks day by day (with an afterimage trail of the days before), three ring gauges follow sleep, recovery and movement, a timeline
 * ribbon (one bar per day, coloured by level) can be dragged, and "moments" jump to the days worth a look. The server computes everything with the
 * same rules as Early Warning (Domain/Replay.php), so the film never disagrees with the alerts. Plain SVG/DOM, requestAnimationFrame only for the
 * playhead, no dependencies; with prefers-reduced-motion it steps from day to day instead of morphing. Wording is neutral, never a diagnosis.
 * Pure helpers are exported (HC.replay._pure) for node tests. */
(function (root) {
  'use strict';
  var HC = root.HC, h = HC.h;
  var t = function (k, p) { return HC.i18n.t(k, p); };
  var doc = root.document;
  var R = HC.replay = { teased: false };
  var NS = 'http://www.w3.org/2000/svg';
  var SPAN = 4, TRAIL = 6;
  var ORDER = ['rhr', 'hrv', 'resp', 'temp', 'spo2', 'sleep', 'eff'];
  var SPEEDS = { 1: 3, 2: 8, 3: 20 }; // days per second
  var RANGES = [30, 90, 180, 365];
  var LV = { none: '–', calm: '✓', watch: '◐', alert: '!' };
  var MOMENT_KEY = { alert: 'rp_m_alert', strain: 'rp_m_strain', recovery: 'rp_m_recovery', sleep: 'rp_m_sleep', workout: 'rp_m_workout' };
  var RING_KEY = ['rp_ring_sleep', 'rp_ring_recovery', 'rp_ring_movement'];
  var RING_CLS = ['sleep', 'recovery', 'movement'];

  /* ---------- pure helpers ---------- */
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
  function lerp(a, b, f) { return a + (b - a) * f; }
  /* the axes of the whole film: signals that exist on at least 3 days, always in the same order (the shape never jumps between axis sets) */
  function axesOf(days) {
    var cnt = {};
    (days || []).forEach(function (d) { Object.keys(d.signals || {}).forEach(function (k) { cnt[k] = (cnt[k] || 0) + 1; }); });
    return ORDER.filter(function (k) { return (cnt[k] || 0) >= 3; });
  }
  /* strain of one day on one axis: z limited to 0..SPAN (calmer than normal counts as 0); null when the signal is missing that day */
  function zOf(day, k) {
    var s = day && day.signals ? day.signals[k] : null;
    return s ? clamp(s.z, 0, SPAN) : null;
  }
  function seg(n, pos) {
    var i = clamp(Math.floor(pos), 0, n - 1);
    return { i: i, j: Math.min(n - 1, i + 1), f: clamp(pos - i, 0, 1) };
  }
  /* strain per axis at a fractional position between two days; a signal missing on one of them takes the value of the other */
  function zsAt(days, axes, pos) {
    var g = seg(days.length, pos);
    return axes.map(function (k) {
      var a = zOf(days[g.i], k), b = zOf(days[g.j], k);
      if (a === null && b === null) { return 0; }
      if (a === null) { a = b; }
      if (b === null) { b = a; }
      return lerp(a, b, g.f);
    });
  }
  /* the three ring scores at a fractional position (null = no value) */
  function ringsAt(days, pos) {
    var g = seg(days.length, pos);
    return [0, 1, 2].map(function (n) {
      var a = days[g.i].rings ? days[g.i].rings[n] : null, b = days[g.j].rings ? days[g.j].rings[n] : null;
      if (a === null || a === undefined) { a = b; }
      if (b === null || b === undefined) { b = a; }
      return a === null || a === undefined ? null : lerp(a, b, g.f);
    });
  }
  /* polygon points of the shape for strain values on a circle of radius Rr (SPAN = rim) */
  function points(zs, cx, cy, Rr) {
    var n = zs.length;
    return zs.map(function (z, i) {
      var a = -Math.PI / 2 + 2 * Math.PI * i / n, r = Rr * clamp(z, 0, SPAN) / SPAN;
      return (cx + r * Math.cos(a)).toFixed(1) + ',' + (cy + r * Math.sin(a)).toFixed(1);
    }).join(' ');
  }
  function vertex(z, i, n, cx, cy, Rr) {
    var a = -Math.PI / 2 + 2 * Math.PI * i / n, r = Rr * clamp(z, 0, SPAN) / SPAN;
    return [cx + r * Math.cos(a), cy + r * Math.sin(a)];
  }
  /* playhead step: where it is after dtMs at dps days per second; end = reached the last day */
  function nextPos(pos, dtMs, dps, n) {
    var np = pos + dtMs / 1000 * dps;
    return np >= n - 1 ? { pos: n - 1, end: true } : { pos: np, end: false };
  }
  function indexOfDay(days, day) {
    for (var i = 0; i < days.length; i++) { if (days[i].day === day) { return i; } }
    return -1;
  }
  /* what is away from the own normal on that day: up to three signals with a strain of at least one spread, strongest first */
  function devList(day, limit) {
    var out = [];
    Object.keys((day && day.signals) || {}).forEach(function (k) {
      var s = day.signals[k];
      if (s.z >= 1) { out.push({ key: k, value: s.value, median: s.median, z: s.z, dev: !!s.dev }); }
    });
    out.sort(function (a, b) { return b.z - a.z; });
    return out.slice(0, limit || 3);
  }
  R._pure = { axesOf: axesOf, zOf: zOf, zsAt: zsAt, ringsAt: ringsAt, points: points, vertex: vertex, nextPos: nextPos, indexOfDay: indexOfDay, devList: devList, seg: seg, SPAN: SPAN, TRAIL: TRAIL, SPEEDS: SPEEDS, RANGES: RANGES };

  /* ---------- small DOM helpers ---------- */
  function s(tag, attrs, kids) {
    var el = doc.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, attrs[k]); } });
    (kids || []).forEach(function (c) { el.appendChild(c); });
    return el;
  }
  function stxt(tag, attrs, text) { var el = s(tag, attrs); el.textContent = text; return el; }
  function icon(d) { return s('svg', { viewBox: '0 0 24 24', class: 'hc-rp-ico', 'aria-hidden': 'true', focusable: 'false' }, [s('path', { d: d })]); }
  var ICO = {
    play: 'M8 5.5v13l11-6.5z', pause: 'M7 5h4v14H7zM13 5h4v14h-4z', prev: 'M15 6l-6 6 6 6', next: 'M9 6l6 6-6 6',
    start: 'M6 5v14M18 6l-9 6 9 6z', end: 'M18 5v14M6 6l9 6-9 6z'
  };
  function dayLabel(day) { return (HC.weekday ? HC.weekday(day) + ' ' : '') + (HC.shortDay ? HC.shortDay(day) : day); }
  function levelName(l) { return t('ew_lv_' + l); }
  function reduced() { return !!(root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches); }
  function raf(fn) { return root.requestAnimationFrame ? root.requestAnimationFrame(fn) : root.setTimeout(function () { fn(Date.now()); }, 16); }

  /* ---------- entry on the Today tab: a small card with the last 30 days as a ribbon, leads to the Warning tab ---------- */
  R.todayCard = function () {
    var host = h('div', { class: 'hc-rp-today', hidden: true });
    HC.api('GET', '/api/warn/replay', undefined, { days: 30 }).then(function (d) {
      var days = d.days || [];
      if (days.length < 7) { return; }
      var n = days.length, Wd = 300, Hh = 40, gap = 2, bw = (Wd - gap * (n - 1)) / n;
      var svg = s('svg', { viewBox: '0 0 ' + Wd + ' ' + Hh, class: 'hc-rp-mini', preserveAspectRatio: 'none', 'aria-hidden': 'true' });
      days.forEach(function (x, i) {
        var sc = x.score === null || x.score === undefined ? 0 : x.score;
        var bh = x.level === 'none' ? 4 : clamp(7 + sc / 2.5 * 28, 7, Hh - 2);
        svg.appendChild(s('rect', { x: (i * (bw + gap)).toFixed(2), y: (Hh - bh).toFixed(1), width: bw.toFixed(2), height: bh.toFixed(1), rx: 1.5, class: 'hc-rp-bar hc-ew-' + x.level }));
      });
      host.appendChild(h('a', { class: 'hc-rp-todaycard', href: '#warn', 'aria-label': t('rp_title') + ': ' + t('rp_today_text') }, [
        h('div', { class: 'hc-rp-todaytext' }, [h('strong', { text: t('rp_title') }), h('span', { class: 'hc-muted hc-small', text: t('rp_today_text') })]),
        svg, h('span', { class: 'hc-ew-go', 'aria-hidden': 'true', text: '›' })]));
      host.hidden = false;
    }, function () { /* no card without data */ });
    return host;
  };

  /* ---------- the card ---------- */
  R.card = function (ui) {
    var host = h('section', { class: 'hc-card hc-rp' }, [h('h2', { text: t('rp_title') }), h('p', { class: 'hc-muted', text: t('rp_intro') })]);
    var body = h('div', { class: 'hc-rp-body' }, [h('p', { class: 'hc-muted', text: t('rp_loading') })]);
    host.appendChild(body);
    var st = { range: 90, speed: 2, data: null, axes: [], pos: 0, idx: -1, playing: false, gliding: false, timer: 0, tween: 0, last: 0 };
    var els = null;

    function load(n) {
      stopAll();
      HC.api('GET', '/api/warn/replay', undefined, { days: n }).then(function (d) {
        st.data = d; st.range = n;
        if (!d.days || d.days.length < 7) { HC.clear(body).appendChild(h('p', { class: 'hc-muted', text: t('rp_empty') })); return; }
        build();
      }, function (e) { HC.clear(body).appendChild(h('p', { text: ui.errText(e) })); });
    }

    function build() {
      var d = st.data, days = d.days, n = days.length, axes = axesOf(days), zDev = d.zDev || 1.5;
      st.axes = axes; st.idx = -1; st.pos = n - 1;
      if (axes.length < 3) { HC.clear(body).appendChild(h('p', { class: 'hc-muted', text: t('rp_few') })); return; }
      var size = 280, c = size / 2, Rr = 96;

      /* radar */
      var svg = s('svg', { viewBox: '-40 0 ' + (size + 80) + ' ' + size, class: 'hc-ew-radar hc-rp-radar hc-ew-none', role: 'img', 'aria-label': t('rp_title') });
      var pulse = s('g', { class: 'hc-ew-pulses', 'aria-hidden': 'true' });
      [0, 1, 2].forEach(function (i) { pulse.appendChild(s('circle', { cx: c, cy: c, r: 30, class: 'hc-ew-pulse', style: 'animation-delay:' + (i * 0.9) + 's' })); });
      svg.appendChild(pulse);
      [1, 2, 3, 4].forEach(function (z) { svg.appendChild(s('circle', { cx: c, cy: c, r: Rr * z / SPAN, class: 'hc-ew-ring' + (z === 4 ? ' hc-ew-rim' : '') })); });
      svg.appendChild(s('circle', { cx: c, cy: c, r: Rr * zDev / SPAN, class: 'hc-ew-thresh' }));
      axes.forEach(function (k, i) {
        var a = -Math.PI / 2 + 2 * Math.PI * i / axes.length;
        svg.appendChild(s('line', { x1: c, y1: c, x2: c + Rr * Math.cos(a), y2: c + Rr * Math.sin(a), class: 'hc-ew-axis' }));
        var lx = c + (Rr + 20) * Math.cos(a), ly = c + (Rr + 20) * Math.sin(a);
        var anchor = Math.abs(Math.cos(a)) < 0.2 ? 'middle' : (Math.cos(a) > 0 ? 'start' : 'end');
        svg.appendChild(stxt('text', { x: lx + (anchor === 'start' ? -6 : anchor === 'end' ? 6 : 0), y: ly + 4, 'text-anchor': anchor, class: 'hc-ew-axl' }, t('ew_s_' + k)));
      });
      var trail = [];
      for (var q = TRAIL; q >= 1; q--) {
        var tp = s('polygon', { points: '', class: 'hc-rp-trail', style: 'opacity:' + (0.34 - q * 0.045).toFixed(2) });
        trail.push(tp); svg.appendChild(tp);
      }
      trail.reverse(); // trail[0] = yesterday
      var poly = s('polygon', { points: '', class: 'hc-ew-poly hc-rp-poly' });
      svg.appendChild(poly);
      var verts = axes.map(function () { var v = s('circle', { cx: c, cy: c, r: 3.5, class: 'hc-ew-vert' }); svg.appendChild(v); return v; });
      svg.appendChild(s('circle', { cx: c, cy: c, r: 22, class: 'hc-ew-core' }));
      var core = stxt('text', { x: c, y: c + 6, 'text-anchor': 'middle', class: 'hc-ew-core-t' }, '–');
      svg.appendChild(core);

      /* ring gauges */
      var donuts = [0, 1, 2].map(function (i) {
        var r = 26, circ = 2 * Math.PI * r;
        var fg = s('circle', { cx: 32, cy: 32, r: r, class: 'hc-rp-dfg', 'stroke-dasharray': circ.toFixed(2), 'stroke-dashoffset': circ.toFixed(2), transform: 'rotate(-90 32 32)' });
        var val = stxt('text', { x: 32, y: 37, 'text-anchor': 'middle', class: 'hc-rp-dv' }, '–');
        var dsvg = s('svg', { viewBox: '0 0 64 64', class: 'hc-rp-donut hc-rp-r-' + RING_CLS[i], 'aria-hidden': 'true' }, [s('circle', { cx: 32, cy: 32, r: r, class: 'hc-rp-dbg' }), fg, val]);
        return { el: h('figure', { class: 'hc-rp-ring' }, [dsvg, h('figcaption', { text: t(RING_KEY[i]) })]), fg: fg, val: val, circ: circ };
      });

      /* day panel */
      var dateEl = h('div', { class: 'hc-rp-date' });
      var badgeHost = h('div', { class: 'hc-rp-badge' });
      var numsEl = h('dl', { class: 'hc-rp-nums' });
      var wkEl = h('div', { class: 'hc-rp-wk' });
      var devEl = h('div', { class: 'hc-rp-dev' });
      var sr = h('p', { class: 'hc-sr', role: 'status', 'aria-live': 'polite' });
      var panel = h('div', { class: 'hc-rp-panel' }, [dateEl, badgeHost, h('div', { class: 'hc-rp-rings' }, donuts.map(function (x) { return x.el; })), numsEl, wkEl, devEl, sr]);

      /* timeline ribbon: one bar per day, the future part is veiled so the film "reveals" itself */
      var Wd = 600, Hh = 64, gap = n > 120 ? 0.35 : 2, bw = (Wd - gap * (n - 1)) / n;
      var tl = s('svg', { viewBox: '0 0 ' + Wd + ' ' + Hh, class: 'hc-rp-tl', preserveAspectRatio: 'none', 'aria-hidden': 'true' });
      days.forEach(function (x, i) {
        var sc = x.score === null || x.score === undefined ? 0 : x.score;
        var bh = x.level === 'none' ? 5 : clamp(9 + sc / 2.5 * 40, 9, Hh - 12);
        tl.appendChild(s('rect', { x: (i * (bw + gap)).toFixed(2), y: (Hh - bh).toFixed(1), width: bw.toFixed(2), height: bh.toFixed(1), class: 'hc-rp-bar hc-ew-' + x.level }));
        if (x.workouts && x.workouts.length) { tl.appendChild(s('rect', { x: (i * (bw + gap)).toFixed(2), y: 0, width: Math.max(bw, 1.2).toFixed(2), height: 4, class: 'hc-rp-wmark' })); }
      });
      var veil = s('rect', { x: 0, y: 0, width: 0, height: Hh, class: 'hc-rp-veil' });
      var head = s('line', { x1: 0, y1: 0, x2: 0, y2: Hh, class: 'hc-rp-head', 'vector-effect': 'non-scaling-stroke' });
      tl.appendChild(veil); tl.appendChild(head);
      var ribbon = h('div', { class: 'hc-rp-ribbon', role: 'presentation' }, [tl]);
      var range = h('input', { type: 'range', class: 'hc-rp-range', min: 0, max: n - 1, step: 1, value: n - 1, 'aria-label': t('rp_slider') });
      var axis = h('div', { class: 'hc-rp-axis hc-muted hc-small' }, [h('span', { text: HC.shortDay ? HC.shortDay(days[0].day) : days[0].day }), h('span', { text: t('rp_tl_hint') }), h('span', { text: HC.shortDay ? HC.shortDay(days[n - 1].day) : days[n - 1].day })]);

      /* controls */
      function ib(label, ico, fn, cls) { var b = h('button', { type: 'button', class: 'hc-btn hc-rp-ib' + (cls ? ' ' + cls : ''), 'aria-label': label, title: label }, [icon(ico)]); b.addEventListener('click', fn); return b; }
      var playBtn = ib(t('rp_play'), ICO.play, function () { setPlaying(!st.playing); }, 'hc-rp-play');
      var controls = h('div', { class: 'hc-rp-controls' }, [
        ib(t('rp_start'), ICO.start, function () { stopAll(); render(0); }),
        ib(t('rp_prev'), ICO.prev, function () { stopAll(); render(Math.max(0, Math.round(st.pos) - 1)); }),
        playBtn,
        ib(t('rp_next'), ICO.next, function () { stopAll(); render(Math.min(n - 1, Math.round(st.pos) + 1)); }),
        ib(t('rp_end'), ICO.end, function () { stopAll(); render(n - 1); })
      ]);
      function segmented(label, items, current, onPick) {
        var wrap = h('div', { class: 'hc-seg hc-rp-seg', role: 'group', 'aria-label': label });
        items.forEach(function (it) {
          var b = h('button', { type: 'button', class: 'hc-seg-b', 'aria-pressed': it.id === current ? 'true' : 'false', text: it.label });
          b.addEventListener('click', function () {
            Array.prototype.forEach.call(wrap.children, function (x) { x.setAttribute('aria-pressed', 'false'); });
            b.setAttribute('aria-pressed', 'true'); onPick(it.id);
          });
          wrap.appendChild(b);
        });
        return wrap;
      }
      var speedSeg = segmented(t('rp_speed'), [{ id: 1, label: t('rp_sp_1') }, { id: 2, label: t('rp_sp_2') }, { id: 3, label: t('rp_sp_3') }], st.speed, function (id) { st.speed = id; });
      var rangeSeg = segmented(t('rp_range'), [{ id: 30, label: t('rp_r_30') }, { id: 90, label: t('rp_r_90') }, { id: 180, label: t('rp_r_180') }, { id: 365, label: t('rp_r_365') }], st.range, function (id) { load(id); });

      /* moments */
      var momentsEl = null;
      if (d.moments && d.moments.length) {
        momentsEl = h('div', { class: 'hc-rp-moments' }, [h('h3', { text: t('rp_moments') }), h('div', { class: 'hc-rp-chips' }, d.moments.map(function (m) {
          var b = h('button', { type: 'button', class: 'hc-chip hc-rp-m hc-rp-m-' + m.kind }, [h('i', { class: 'hc-rp-dot' }), h('span', { text: t(MOMENT_KEY[m.kind]) }), h('span', { class: 'hc-muted', text: ' · ' + (HC.shortDay ? HC.shortDay(m.day) : m.day) })]);
          b.addEventListener('click', function () { var i = indexOfDay(days, m.day); if (i >= 0) { glide(i); } });
          return b;
        }))]);
      }
      var sum = d.summary || {};

      els = { svg: svg, poly: poly, verts: verts, trail: trail, core: core, donuts: donuts, dateEl: dateEl, badgeHost: badgeHost, numsEl: numsEl, wkEl: wkEl, devEl: devEl, sr: sr, veil: veil, head: head, range: range, playBtn: playBtn, Wd: Wd, bw: bw, gap: gap };

      HC.clear(body);
      body.appendChild(h('div', { class: 'hc-rp-stage' }, [h('div', { class: 'hc-rp-radarbox' }, [svg]), panel]));
      body.appendChild(h('div', { class: 'hc-rp-deck' }, [controls, speedSeg]));
      body.appendChild(ribbon); body.appendChild(range); body.appendChild(axis);
      body.appendChild(h('div', { class: 'hc-rp-deck2' }, [rangeSeg]));
      if (momentsEl) { body.appendChild(momentsEl); }
      body.appendChild(h('p', { class: 'hc-muted hc-small', text: t('rp_summary', { a: sum.alert || 0, w: sum.watch || 0, c: sum.calm || 0, n: sum.days || n }) }));
      body.appendChild(h('p', { class: 'hc-ew-nodiag', text: t('ew_nodiag') }));

      /* pointer on the ribbon: tap or drag to jump */
      function posFromEvent(ev) {
        var r = ribbon.getBoundingClientRect();
        return clamp(Math.round((ev.clientX - r.left) / Math.max(1, r.width) * n - 0.5), 0, n - 1);
      }
      var down = false;
      ribbon.addEventListener('pointerdown', function (ev) { down = true; stopAll(); if (ribbon.setPointerCapture) { try { ribbon.setPointerCapture(ev.pointerId); } catch (e) { /* ignore */ } } render(posFromEvent(ev)); ev.preventDefault(); });
      ribbon.addEventListener('pointermove', function (ev) { if (down) { render(posFromEvent(ev)); } });
      var up = function () { down = false; };
      ribbon.addEventListener('pointerup', up); ribbon.addEventListener('pointercancel', up);
      range.addEventListener('input', function () { stopAll(); render(parseInt(range.value, 10)); });

      render(n - 1);
      // a short teaser the first time: the last three weeks play once, so the card shows what it does
      if (!R.teased && !reduced() && n > 30) { R.teased = true; render(n - 1 - 21); setPlaying(true); }
    }

    /* ---------- drawing one moment of the film ---------- */
    function render(pos) {
      if (!els) { return; }
      var days = st.data.days, n = days.length, axes = st.axes;
      pos = clamp(pos, 0, n - 1); st.pos = pos;
      var smooth = !reduced();
      var dp = smooth ? pos : Math.round(pos);
      var zDev = st.data.zDev || 1.5, c = 140, Rr = 96;
      var zs = zsAt(days, axes, dp);
      els.poly.setAttribute('points', points(zs, c, c, Rr));
      els.verts.forEach(function (v, i) {
        var p = vertex(zs[i], i, axes.length, c, c, Rr), dev = zs[i] >= zDev;
        v.setAttribute('cx', p[0].toFixed(1)); v.setAttribute('cy', p[1].toFixed(1));
        var cls = 'hc-ew-vert' + (dev ? ' hc-ew-vert-dev' : '');
        if (v.getAttribute('class') !== cls) { v.setAttribute('class', cls); }
      });
      els.trail.forEach(function (tp, k) {
        tp.setAttribute('points', smooth && dp - (k + 1) >= 0 ? points(zsAt(days, axes, dp - (k + 1)), c, c, Rr) : '');
      });
      var rg = ringsAt(days, dp);
      els.donuts.forEach(function (dn, i) {
        var v = rg[i];
        dn.fg.setAttribute('stroke-dashoffset', (dn.circ * (1 - (v === null ? 0 : clamp(v, 0, 100) / 100))).toFixed(2));
        dn.val.textContent = v === null ? '–' : String(Math.round(v));
      });
      var x = (pos + 0.5) / n * els.Wd;
      els.head.setAttribute('x1', x.toFixed(2)); els.head.setAttribute('x2', x.toFixed(2));
      els.veil.setAttribute('x', x.toFixed(2)); els.veil.setAttribute('width', Math.max(0, els.Wd - x).toFixed(2));
      var idx = Math.round(pos);
      if (String(idx) !== els.range.value) { els.range.value = String(idx); }
      if (idx !== st.idx) { st.idx = idx; renderDay(days[idx]); }
    }

    function renderDay(day) {
      var lv = day.level;
      els.svg.setAttribute('class', 'hc-ew-radar hc-rp-radar hc-ew-' + lv);
      els.core.textContent = LV[lv] || '–';
      els.svg.setAttribute('aria-label', t('rp_aria_stage', { day: dayLabel(day.day), level: levelName(lv) }));
      els.dateEl.textContent = dayLabel(day.day);
      HC.clear(els.badgeHost).appendChild(h('span', { class: 'hc-ew-badge hc-ew-' + lv }, [h('i', { class: 'hc-ew-ping' }), h('span', { text: (LV[lv] || '–') + ' ' + levelName(lv) })]));
      var nm = day.nums;
      HC.clear(els.numsEl);
      var rows = [['rp_n_sleep', nm && nm.sleep !== null ? HC.hm(nm.sleep) : '–'], ['rp_n_rhr', nm && nm.rhr !== null ? HC.num(nm.rhr, 0) + ' bpm' : '–'],
        ['rp_n_hrv', nm && nm.hrv !== null ? HC.num(nm.hrv, 0) + ' ms' : '–'], ['rp_n_steps', nm && nm.steps !== null ? HC.num(nm.steps, 0) : '–']];
      rows.forEach(function (r) { els.numsEl.appendChild(h('div', {}, [h('dt', { text: t(r[0]) }), h('dd', { text: r[1] })])); });
      HC.clear(els.wkEl);
      (day.workouts || []).forEach(function (w) { els.wkEl.appendChild(h('span', { class: 'hc-rp-wchip', text: w[0] + ' · ' + w[1] + ' min' })); });
      HC.clear(els.devEl);
      var devs = devList(day, 3), txt = '';
      if (lv === 'none') {
        els.devEl.appendChild(h('p', { class: 'hc-muted hc-small', text: t('rp_no_data') }));
      } else if (devs.length) {
        els.devEl.appendChild(h('h3', { text: t('rp_dev_title') }));
        els.devEl.appendChild(h('ul', { class: 'hc-tips' }, devs.map(function (x) {
          var line = HC.warn && HC.warn.contributionText ? HC.warn.contributionText(x) : t('ew_s_' + x.key);
          txt += line + ' ';
          return h('li', { class: x.dev ? 'hc-ew-li-dev' : '', text: line });
        })));
      } else {
        els.devEl.appendChild(h('p', { class: 'hc-muted hc-small', text: t('rp_all_normal') }));
      }
      // screen readers: announce only when the film is not running, otherwise it would talk the whole time
      if (!st.playing && !st.gliding) { els.sr.textContent = dayLabel(day.day) + ': ' + levelName(lv) + '. ' + txt; }
    }

    /* ---------- playing ---------- */
    function setBtn() {
      if (!els) { return; }
      var on = st.playing, lab = on ? t('rp_pause') : t('rp_play');
      els.playBtn.setAttribute('aria-label', lab); els.playBtn.setAttribute('title', lab);
      els.playBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      HC.clear(els.playBtn).appendChild(icon(on ? ICO.pause : ICO.play));
    }
    function stopAll() {
      st.playing = false; st.gliding = false; st.tween++;
      if (st.timer) { root.clearInterval(st.timer); st.timer = 0; }
      setBtn();
    }
    function setPlaying(on) {
      if (!els) { return; }
      var n = st.data.days.length;
      stopAll();
      if (!on) { return; }
      if (st.pos >= n - 1) { render(0); }
      st.playing = true; setBtn();
      if (reduced()) {
        st.timer = root.setInterval(function () {
          if (!host.isConnected) { stopAll(); return; }
          var np = Math.round(st.pos) + 1;
          if (np >= n - 1) { render(n - 1); stopAll(); return; }
          render(np);
        }, Math.round(1000 / Math.min(4, SPEEDS[st.speed] / 4)));
        return;
      }
      st.last = 0;
      var id = ++st.tween;
      (function tick(ts) {
        if (id !== st.tween || !st.playing) { return; }
        if (!host.isConnected) { stopAll(); return; }
        if (!st.last) { st.last = ts; }
        var dt = Math.min(64, ts - st.last); st.last = ts;
        var nx = nextPos(st.pos, dt, SPEEDS[st.speed], n);
        render(nx.pos);
        if (nx.end) { stopAll(); if (els) { els.sr.textContent = dayLabel(st.data.days[n - 1].day) + ': ' + levelName(st.data.days[n - 1].level); } return; }
        raf(tick);
      }(root.performance ? root.performance.now() : Date.now()));
    }
    /* eased glide to a day (the "moments") */
    function glide(to) {
      stopAll();
      if (reduced()) { render(to); return; }
      st.gliding = true;
      var from = st.pos, id = ++st.tween, t0 = null, dur = clamp(Math.abs(to - from) * 14, 380, 1200);
      (function step(ts) {
        if (id !== st.tween || !host.isConnected) { return; }
        if (t0 === null) { t0 = ts; }
        var f = clamp((ts - t0) / dur, 0, 1), e = f < 0.5 ? 4 * f * f * f : 1 - Math.pow(-2 * f + 2, 3) / 2;
        render(lerp(from, to, e));
        if (f < 1) { raf(step); } else { st.tween++; st.gliding = false; render(to); if (els) { renderDay(st.data.days[to]); } }
      }(root.performance ? root.performance.now() : Date.now()));
    }

    load(st.range);
    return host;
  };

  if (typeof module === 'object' && module.exports) { module.exports = R; }
})(typeof self !== 'undefined' ? self : this);
