#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Opens tests/frontend/harness-replay.html (real scripts and CSS, fake API, SYNTHETIC data from bin/demo-replay.php) in a headless Chrome and
checks the time machine: teaser, play/pause, scrubbing, moments, period switch, states, reduced motion, languages, dark theme, phone width.
No server is started: the fake host http://hc.test is answered straight from the repository folder.

  php bin/demo-replay.php && python3 tests/frontend/tools/replay_check.py [--out /tmp/hc-replay]
"""
import argparse, mimetypes, os, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
ap = argparse.ArgumentParser()
ap.add_argument('--out', default='/tmp/hc-replay')
a = ap.parse_args()
os.makedirs(a.out, exist_ok=True)
fails, errors = [], []
def ok(c, m):
    print(('ok   ' if c else 'FAIL ') + m)
    if not c: fails.append(m)

def serve(route):
    path = route.request.url.split('hc.test', 1)[1].split('?')[0].split('#')[0]
    fp = os.path.normpath(os.path.join(ROOT, path.lstrip('/')))
    if not fp.startswith(ROOT) or not os.path.isfile(fp):
        return route.fulfill(status=404, body='not found')
    route.fulfill(status=200, body=open(fp, 'rb').read(), content_type=mimetypes.guess_type(fp)[0] or 'application/octet-stream')

with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome', headless=True)
    def page(w=1280, h=1100, **kw):
        ctx = b.new_context(viewport={'width': w, 'height': h}, **kw)
        ctx.route('http://hc.test/**', serve)
        pg = ctx.new_page()
        pg.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
        pg.on('pageerror', lambda e: errors.append(str(e)))
        return pg
    url = lambda q='': f'http://hc.test/tests/frontend/harness-replay.html{q}'
    val = lambda pg, js: pg.evaluate(js)
    idx = lambda pg: int(pg.locator('.hc-rp-range').input_value())
    area = lambda pg: pg.evaluate("""() => { const pts = document.querySelector('.hc-rp-poly').getAttribute('points').split(' ').map(s => s.split(',').map(Number)); let a = 0; for (let i = 0; i < pts.length; i++) { const [x1, y1] = pts[i], [x2, y2] = pts[(i + 1) % pts.length]; a += x1 * y2 - x2 * y1; } return Math.abs(a / 2); }""")

    # --- teaser plays once, ends on the last day
    pg = page(); pg.goto(url('?lang=en')); pg.wait_for_selector('.hc-rp-stage', timeout=10000)
    ok('Time machine' in pg.locator('.hc-rp h2').first.inner_text(), 'card title in English')
    n = int(pg.locator('.hc-rp-range').get_attribute('max')) + 1
    ok(n == 90, f'90 days loaded ({n})')
    pg.wait_for_function("() => document.querySelector('.hc-rp-ib[aria-pressed]') === null || document.querySelector('.hc-rp-ib[aria-pressed]').getAttribute('aria-pressed') === 'false'", timeout=8000)
    pg.wait_for_timeout(300)
    ok(idx(pg) == n - 1, f'the teaser ends on the last day (index {idx(pg)})')
    ok(pg.locator('.hc-rp-poly').get_attribute('points').count(',') == 7, 'the shape has seven corners (all seven signals)')
    ok(pg.locator('.hc-rp-donut').count() == 3, 'three ring gauges')
    ok(pg.locator('.hc-rp-dv').nth(0).text_content() != '–', 'ring gauges show a score')
    pg.screenshot(path=f'{a.out}/1-today.png')

    # --- to the start, then a moment
    pg.get_by_role('button', name='To the start').click(); pg.wait_for_timeout(200)
    ok(idx(pg) == 0, 'to the start')
    first_date = pg.locator('.hc-rp-date').inner_text()
    pg.get_by_role('button', name='To today').click(); pg.wait_for_timeout(200)
    ok(idx(pg) == n - 1 and pg.locator('.hc-rp-date').inner_text() != first_date, 'to today changes the date')
    calm_area = area(pg)
    chip = pg.locator('.hc-rp-m-alert')
    ok(chip.count() == 1, 'an "alert" moment exists (the synthetic sick week)')
    chip.click(); pg.wait_for_timeout(1700)
    ok('alert' in (pg.locator('.hc-rp-radar').get_attribute('class') or ''), 'the radar turns to the alert level on that day')
    ok('Alert' in pg.locator('.hc-rp-badge').inner_text(), 'the badge says Alert (text, not only colour)')
    ok(area(pg) > calm_area * 2, f'the shape is far bigger on the alert day ({area(pg):.0f} vs {calm_area:.0f})')
    ok(pg.locator('.hc-rp-dev li').count() >= 3, 'the day lists what is away from the normal')
    pg.screenshot(path=f'{a.out}/2-alert.png')
    ok(len(pg.locator('.hc-rp-trail').all()) == 6 and pg.locator('.hc-rp-trail').nth(0).get_attribute('points') != '', 'afterimage trail is drawn')

    # --- keyboard and pointer scrubbing
    i0 = idx(pg); pg.locator('.hc-rp-range').focus(); pg.keyboard.press('ArrowRight'); pg.wait_for_timeout(100)
    ok(idx(pg) == i0 + 1, 'arrow key moves one day')
    box = pg.locator('.hc-rp-ribbon').bounding_box()
    pg.mouse.click(box['x'] + box['width'] * 0.5, box['y'] + box['height'] / 2); pg.wait_for_timeout(120)
    ok(abs(idx(pg) - n // 2) <= 1, f'a click on the middle of the ribbon jumps to the middle (index {idx(pg)})')
    pg.mouse.move(box['x'] + 4, box['y'] + 30); pg.mouse.down(); pg.mouse.move(box['x'] + box['width'] * 0.25, box['y'] + 30, steps=6); pg.mouse.up(); pg.wait_for_timeout(100)
    ok(abs(idx(pg) - n // 4) <= 2, f'dragging on the ribbon scrubs (index {idx(pg)})')

    # --- play / pause
    pg.get_by_role('button', name='To the start').click(); pg.wait_for_timeout(100)
    pg.get_by_role('button', name='Play').click(); pg.wait_for_timeout(800)
    moved = idx(pg)
    ok(moved >= 3, f'playing advances ({moved} days in 0.8 s)')
    pg.get_by_role('button', name='Pause').click(); pg.wait_for_timeout(150); at = idx(pg); pg.wait_for_timeout(400)
    ok(idx(pg) == at, 'pause holds the day')
    pg.get_by_role('button', name='Fast').click(); pg.get_by_role('button', name='Play').click(); pg.wait_for_timeout(500)
    ok(idx(pg) > at + 5, 'fast is faster')
    pg.get_by_role('button', name='Pause').click()

    # --- period switch
    pg.get_by_role('button', name='30 days').click(); pg.wait_for_function("() => document.querySelector('.hc-rp-range') && document.querySelector('.hc-rp-range').max === '29'", timeout=6000)
    ok(any('days=30' in c for c in val(pg, 'window.__calls')), 'the 30 day period is requested from the server')
    pg.get_by_role('button', name='1 year').click(); pg.wait_for_function("() => document.querySelector('.hc-rp-range') && document.querySelector('.hc-rp-range').max === '364'", timeout=6000)
    ok(True, 'one year loads (365 bars)'); pg.screenshot(path=f'{a.out}/3-year.png')
    ok(pg.locator('.hc-rp-bar').count() == 365, '365 bars drawn')

    # --- other languages
    for lang, word in (('de', 'Zeitreise'), ('it', 'Macchina del tempo'), ('es', 'Máquina del tiempo')):
        pl = page(); pl.goto(url(f'?lang={lang}')); pl.wait_for_selector('.hc-rp-stage', timeout=10000)
        ok(word in pl.locator('.hc-rp h2').first.inner_text(), f'{lang}: title "{word}"')
        pl.screenshot(path=f'{a.out}/lang-{lang}.png')

    # --- dark theme and phone width
    pd = page(); pd.goto(url('?theme=dark&lang=de')); pd.wait_for_selector('.hc-rp-stage', timeout=10000); pd.wait_for_timeout(3600)
    pd.locator('.hc-rp-m-alert').click(); pd.wait_for_timeout(1500)
    pd.screenshot(path=f'{a.out}/4-dark.png', full_page=True)
    pm = page(375, 812, is_mobile=True, has_touch=True); pm.goto(url('?lang=en')); pm.wait_for_selector('.hc-rp-stage', timeout=10000); pm.wait_for_timeout(3600)
    ow = pm.evaluate("() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})")
    ok(ow['sw'] <= ow['cw'] + 1, f"no sideways scrolling on a phone ({ow['sw']} of {ow['cw']})")
    pm.screenshot(path=f'{a.out}/5-phone.png', full_page=True)

    # --- reduced motion: no teaser, steps day by day
    pr = page(reduced_motion='reduce'); pr.goto(url('?lang=en')); pr.wait_for_selector('.hc-rp-stage', timeout=10000); pr.wait_for_timeout(1200)
    ok(idx(pr) == n - 1, 'reduced motion: no teaser, stays on today')
    pr.get_by_role('button', name='To the start').click(); pr.get_by_role('button', name='Play').click(); pr.wait_for_timeout(1800)
    ok(0 < idx(pr) <= 8, f'reduced motion: steps day by day ({idx(pr)} days in 1.8 s)')
    ok(pr.locator('.hc-rp-trail').nth(0).get_attribute('points') == '', 'reduced motion: no afterimage trail')
    pr.get_by_role('button', name='Pause').click()

    # --- old data (level none, "no data since ..."): the history card must still be there (it was hidden in 0.10.0)
    ps = page(); ps.goto(url('?stale=1&today=1&lang=en')); ps.wait_for_selector('.hc-rp-stage', timeout=10000)
    ok('Not enough data' in ps.locator('.hc-ew-hero').inner_text() or 'Few data' in ps.locator('.hc-ew-hero').inner_text() or ps.locator('.hc-ew-hero.hc-ew-none').count() == 1, 'stale data: the warning hero shows the "none" state')
    ok(ps.locator('.hc-rp-stage').count() == 1 and ps.locator('.hc-rp-poly').count() == 1, 'stale data: the time machine card is still shown')
    ps.wait_for_selector('.hc-rp-todaycard', timeout=6000)
    ok(ps.locator('.hc-rp-todaycard').get_attribute('href') == '#warn', 'Today tab: entry card links to the Warning tab')
    ok(ps.locator('.hc-rp-mini .hc-rp-bar').count() == 30, 'Today tab: the entry card shows the last 30 days')
    ps.screenshot(path=f'{a.out}/6-stale.png')
    pn = page(); pn.goto(url('?none=1&today=1')); pn.wait_for_selector('.hc-rp-body p', timeout=10000); pn.wait_for_timeout(500)
    ok(pn.locator('.hc-rp-todaycard').count() == 0, 'Today tab: no entry card without data')

    # --- empty and error states
    pe = page(); pe.goto(url('?none=1')); pe.wait_for_selector('.hc-rp-body p', timeout=10000)
    ok('Not enough data' in pe.locator('.hc-rp-body').inner_text(), 'no data: friendly message')
    pf = page(); pf.goto(url('?fail=1')); pf.wait_for_function("() => document.querySelector('.hc-rp-body') && /Error/.test(document.querySelector('.hc-rp-body').innerText)", timeout=10000)
    ok(True, 'server error: shown as text, no crash')
    b.close()

real = [e for e in errors if 'net::ERR_' not in e and 'status of 500' not in e and 'Failed to load resource' not in e]
ok(real == [], 'no console errors' + (': ' + '; '.join(real[:3]) if real else ''))
print('\nall ok' if not fails else f'\n{len(fails)} FAILED')
sys.exit(1 if fails else 0)
