# Health Check – your private health agent inside Nextcloud

**Health Check** turns the Apple Health data of your iPhone and watch – or the Health Connect data of an Android phone –
into a private health dashboard and agent inside your own Nextcloud. Nothing goes to a vendor cloud: data, calendar,
reports and AI summaries stay on your server.

Any watch that writes into Apple Health works. It was built and tested with a **Huawei Watch GT 5 Pro**
(Huawei Health → Apple Health), which has no usable open API for individuals.

**Article:** [Health Check: my smartwatch data in my own Nextcloud](https://daniele-michelin.com/en/blog/health-check-nextcloud/) (also in [German](https://daniele-michelin.com/blog/gesundheits-check-nextcloud/) and [Italian](https://daniele-michelin.com/it/blog/health-check-nextcloud/)) · author: [daniele-michelin.com](https://daniele-michelin.com/en/)

> **Not a medical device and not medical advice.** All hints compare you only with your own recent past and never diagnose.

![How Health Check works](docs/img/how-it-works.svg)

## Screenshots

*All screenshots use a synthetic demo dataset (a fictional person, generated with `bin/demo-export.py`).*

| Today | Body age | Body radar | Your year |
|---|---|---|---|
| ![Today: rings, year story, body radar, hints](docs/screenshots/01-today.png) | ![Body age with the factors that make you younger or older](docs/screenshots/08-body-age.png) | ![Body radar: combined strain signal](docs/screenshots/10-body-radar.png) | ![Your year: animated year-in-review story](docs/screenshots/09-year-story.png) |

| Trends | Agent |
|---|---|
| ![Trends with personal normal range](docs/screenshots/02-trends.png) | ![Agent: weekly targets, AI check-up, correlations](docs/screenshots/03-agent.png) |

| Ask your data | Doctor report | Infographic | Phone |
|---|---|---|---|
| ![Ask your data chat](docs/screenshots/04-ask.png) | ![Printable doctor report](docs/screenshots/05-doctor-report.png) | ![Weekly infographic](docs/screenshots/06-infographic.png) | ![Mobile view](docs/screenshots/07-mobile.png) |

| Blood work | Blood trend | Blood work on a phone | Entry | Lab results in the doctor report |
|---|---|---|---|---|
| ![Blood work: latest values with range bars](docs/screenshots/v8-labs.png) | ![Trend with the range band](docs/screenshots/v8-labs-trend.png) | ![Blood work, dark, phone](docs/screenshots/v8-labs-mobile-dark.png) | ![Entry with a pasted table](docs/screenshots/v8-labs-entry.png) | ![Doctor report with lab results](docs/screenshots/v8-doctor-labs.png) |

| Lab: readiness | Sleep coach | Habit Lab | Android sync (QR) | Lab on a phone |
|---|---|---|---|---|
| ![Readiness dial, fitness-fatigue-form, ACWR](docs/screenshots/11-lab-readiness.png) | ![Sleep coach moon dial](docs/screenshots/12-sleep-coach-moon.png) | ![Habit Lab impact map](docs/screenshots/13-habit-impact-map.png) | ![Android sync panel with pairing QR code](docs/screenshots/14-android-sync-qr.png) | ![Lab, dark, phone](docs/screenshots/15-lab-mobile-dark.png) |

## Features

- **Medications and supplements** *(new in 0.9)*: a private log of what you take and when, with one-tap Taken / Skipped / Later, adherence rings and a heat map, streaks, optional reminders with quiet hours, a refill countdown and a "since I started" view of your own numbers (observation, not causation). No drug database, no interaction check, no dosing advice. Off the doctor report, share links and the AI unless you choose otherwise. See [docs/MEDICATIONS.md](docs/MEDICATIONS.md).
- **Blood work (lab results)** *(new in 0.8)*: enter the results of your lab reports (type, paste a table or import a CSV), see every
  value against your lab's range or a general adult reference, with status, change since the last test, a trend with the range band,
  the share in range per group, the wearable averages around each test, reminders for the next test and a section in the doctor report
  (share links only with their own scope). Units convert (mg/dL ↔ mmol/L, ng/mL ↔ nmol/L …). Orientation only, never a diagnosis
  ([guide](docs/LABS.md)).
- **Evening sleep reminder** *(new in 0.8)*: optional Nextcloud notification at your wind-down time with tonight's bedtime window; snooze or switch off any time.
- **Automatic Android sync** *(new in 0.7)*: the companion app *Health Check Sync* reads Health Connect and pushes to your
  Nextcloud every 6 hours. Pair with a QR code, see the status and the freshness of every metric, get warned when the phone
  goes quiet ([guide](docs/ANDROID.md), [contract](docs/android-sync-contract.md)).
- **Habit Lab** *(new in 0.7)*: tag your day in two taps (alcohol, late caffeine, stress, sauna, your own …) and see what
  moves your sleep, HRV, resting heart rate and steps the next day – with effect size, confidence and honest minimum sample sizes. Observational, never causal.
- **Sleep Coach** *(new in 0.7)*: personal sleep need, 14-day sleep debt, chronotype, social jet lag and tonight's bedtime on a moon dial.
- **Training load and readiness** *(new in 0.7)*: ACWR, fitness–fatigue–form and a daily readiness score with a "go hard / steady / easy / rest" suggestion.
- **Home Assistant and webhook** *(new in 0.7)*: signed daily summary and a read-only REST sensor ([docs](docs/HOME-ASSISTANT.md)).
- **Body age** *(new in 0.6)*: how old your body behaves, estimated from six transparent factors of the last 30 days –
  VO₂max as fitness age (population norms by age and sex), resting heart rate, HRV against an age-typical value, sleep
  duration, sleep regularity and steps. A dial, "younger / older" bars per factor, a 0–100 score and a 12-month
  history. The optional birth year stays in your settings and is never shared.
- **Time machine** *(new in 0.10)*: play the last month, quarter, half year or year back like a film. The deviation radar morphs day by day
  with an afterimage trail, ring gauges follow sleep, recovery and movement, a draggable timeline shows every day, and *moments worth a look*
  (longest alert period, best recovery, longest workout …) are one tap away. Same rules as Early Warning, computed on your server.
- **Body radar** *(new in 0.6)*: an early-warning signal that combines resting heart rate, HRV, night SpO₂ and sleep,
  each against your own robust normal (median ± MAD of the previous ~8 weeks). Single outliers do nothing; several
  signals deviating together for two days – the pattern often seen before a cold or after a hard week – mark the day
  as *strained*. 21-day strip, spider chart, past episodes. Orientation only.
- **Your year** *(new in 0.6)*: an animated, story-style year in review – steps, kilometres in marathons, sleep and
  bedtime, workouts by sport, heart rate and VO₂max change, best month, body age change – computed on your server.
- **Polished, mobile-first UI**: native-style bottom tab bar on phones, dark mode, skeleton loading, animated charts.
- **Import that scales**: drop the weekly `Export.zip` into `/Health/Import`. A streaming parser reads a ~1 GB export in
  about 15 seconds with ~40 MB of memory. Re-imports never create duplicates.
- **Android too**: the Health Connect export (zip with a SQLite database) and a documented generic CSV are detected
  automatically in `/Health/Import`; Tasker, HTTP Shortcuts & co. can push daily with a personal token
  ([Android guide](docs/ANDROID.md); the Health Connect reader is *experimental* until verified with real exports).
- **Daily push from the iPhone**: an Apple Shortcut sends the last 48 hours every morning when you stop the alarm.
- **Blood pressure and blood glucose** from the Apple export, Health Connect, CSV, the push or manual entry: every
  reading plus daily means, 7/30-day averages, your personal normal range, trend charts, general ESC/ESH and glucose
  reference categories (labelled as orientation, never a diagnosis), mg/dL or mmol/L.
- **Sleep stages**: core/deep/REM/awake per night with a hypnogram, totals and shares, 7/30-day averages against your
  own normal, on *Today* and in the doctor report.
- **Share links for the doctor or family**: read-only, time-limited (1/7/30 days or a date), only the parts you choose,
  optional password, access log, revoke any time; the public page needs no login, is rate limited and shows no names.
- **Three rings** (sleep, recovery, movement) with transparent formulas, **trend charts** with 7-day averages and your
  personal normal range, back to the first recorded day.
- **Tips for the week** without AI: sleep rhythm, weekend shift, load versus recovery, steps versus goal; always compared only with yourself.
- **Daily check-in**: one tap for energy (1–5) and a neutral link to your sleep after a few weeks.
- **Your data stays yours**: download everything as JSON, the daily table or all blood pressure / glucose readings as CSV.
- **Weight** as a first-class metric: BMI, body fat, 7/30/90-day change, target weight with an ETA, manual weigh-ins.
- **Early hints** (elevated resting heart rate, SpO₂ drop, short or shallow sleep, weight change): neutral, never a
  diagnosis, with an AI "Why?" explanation.
- **Doctor report**: printable A4 page for 30 or 90 days, in its own language (e.g. your doctor's), with AI-prepared
  questions for the visit.
- **Infographic** per week, month and year: records, streaks, consistency, activity heatmap, PNG export without identifiers.
- **Agent**: goals with adaptive weekly targets, an AI plan for next week that is evaluated the week after, nudges,
  correlations computed in code (the AI only narrates them), an **"Ask your data" chat** on aggregates only.
- **Weekly AI report**: written by your n8n automation (any OpenAI-compatible model, saved as files in `/Health/Reports`) or, without n8n, by the server with the AI the administrator configured. A notification arrives either way.
- **For everyone on the server**: an administration page (AI provider and model, limits, groups, defaults) and per-user data.
- **Private calendar** "Sport & Gesundheit" with one event per workout, dashboard widget, installable **PWA**.
- Languages: English, German, Italian, Spanish (UI, reports, notifications and lab names; a language per person, plus a separate one for the doctor report).

## Quick start

1. Download the latest `healthcheck-<version>.tar.gz` from [Releases](https://github.com/Mikweb2025-design/healthcheck/releases)
   and extract it into `custom_apps/`, then `occ app:enable healthcheck` ([full guide](docs/INSTALL.md)).
2. On the iPhone: **Health → profile picture → Export All Health Data → Save to Files → Nextcloud → `Health/Import`**.
3. Open `https://<your-cloud>/apps/healthcheck/`. The import runs within 15 minutes, or press **Import now**.
4. Optional: daily Shortcut push, n8n weekly AI report and the chat model (see below).

## How it works

```
iPhone Health app ──Export.zip──▶ Nextcloud /Health/Import ──(job every 15 min)──▶ streaming import ──▶ hc_day / hc_workout
                                                                                       │
            app UI / dashboard widget / calendar "Sport & Gesundheit" ◀────────────────┤
                                                                                       ▼
                      n8n "Health Check – Wochenbericht" ◀── signed webhook after import, or Monday 07:00
                        │  GET  /api/automation/summary   (aggregates only)
                        │  AI (OpenAI-compatible endpoint) → summary, 3 tips, doctor paragraph, plan for next week
                        │  PUT  /Health/Reports/Wochenbericht-<date>.md/.html  (WebDAV)
                        └▶ POST /api/automation/report  → stored, shown as "AI report", notification
```

* **Import**: `Export.zip` is opened with `ZipArchive`/`zip://` and `apple_health_export/Export.xml` (often 0.5–1 GB) is
  read with `XMLReader`, one element at a time. Unused record types are skipped after reading one attribute.
  `export_cda.xml`, workout routes and clinical records are ignored. Typical numbers for a 800 MB export with ~1.9 million
  records: ~15 s, ~40 MB peak memory.
* **Daily rows** per user: steps, distance, cycling distance, floors, active energy, heart rate min/avg/max, resting heart
  rate, SpO₂ avg/min, HRV (if present), VO₂max, weight, BMI, body fat, sleep total/deep/REM/core/awake, sleep start/end.
* **Several sources**: each metric is kept per source and per day; the most preferred source with data wins
  (current Huawei account > older Huawei account > other watches > other apps > test sources > phone). Steps of the watch
  and of the phone are therefore never added up; the phone is used only on days without watch data.
* **Sleep**: a segment belongs to the night that ends on the wake-up day (segment start + 6 h, local time). Overlapping
  segments are merged, only one source per night is used, nights under 30 minutes are ignored.
* **Idempotent**: a re-import replaces the days covered by the export and the workouts from its first workout on. Calendar
  events have stable IDs (source + start) and unchanged events are not rewritten.
* After a successful import the zip is moved to `/Health/Import/done/` (only the latest one is kept).

### Scores (shown in the app when tapping a ring)

| Ring | Formula |
|---|---|
| Sleep | 60 % duration (target 7.5 h) + 25 % deep-sleep share (target 15 %) + 15 % REM share (target 20 %); shares scaled by night length; > 60 min awake −10 |
| Recovery | 70 % resting heart rate vs. own 28-day median (−10 points per bpm above) + 30 % SpO₂ (92 % → 0, 97 % → 100); HRV only if the watch provides it |
| Movement | 60 % steps (target 8,000) + 40 % active energy (target 400 kcal), last complete day |

### Body age and body radar (computed in code, never diagnoses)

| | Formula |
|---|---|
| Body age | calendar age + years per factor (30 days): VO₂max → ½ × (fitness age − age), fitness age from men 62.5 − 0.42·age / women 50.5 − 0.33·age, ±7.5 · resting HR (bpm − 62) × 0.25 · HRV (age-typical 75 − 0.65·age ms − value) / typical × 8 · sleep 7–9 h −1, shorter +1.5/h · sleep-midpoint SD (min − 45) / 30 · steps (7,500 − steps) / 1,500; at least 3 factors |
| Body radar | per signal z = (value − median) / (1.4826 × MAD) over days −60…−4, only the strain direction, capped at 4; weighted resting HR 0.4, HRV 0.3, SpO₂ 0.15, sleep 0.15; ≥ 0.8 watch, ≥ 1.5 on two days in a row strained |

### Early hints (neutral, never diagnoses)

Resting HR ≥ baseline + 5 bpm on the last 2 measured days · night SpO₂ of the last 3 nights ≥ 1.5 points below the
baseline or below 93 % · deep-sleep share < 70 % of usual · average sleep < 6 h over ≥ 4 nights · steps < 50 % of usual ·
weight change ≥ 3 % in ~30 days. Data older than 8 days → banner + Nextcloud notification "please upload a new export".

### Agent

* Goals (sleep, steps, active energy, workouts per week, optional weight) with **adaptive weekly targets**
  (from the last 4 weeks, at most +10 % / +15 min / +1 workout per week, never above the goal), streaks.
* The weekly AI run writes a **plan for the next week** (train / easy / rest per day, bedtime). The next run receives a
  deterministic evaluation of that plan (workouts and sleep start from the data) and comments on it.
* **Nudges** after each import (no AI): "rest day recommended" when the resting HR is elevated or recovery < 50, streak
  notifications every 7 days. Each at most once per data day.
* **Ask your data**: questions are answered by the configured model from monthly/weekly/yearly aggregates and the last
  4 weekly summaries (never single records). 10 questions per hour, 40 per day per user.

## iPhone: weekly export

1. Open **Health** → tap the profile picture (top right).
2. **Export All Health Data** → **Export** (1–3 minutes).
3. Share sheet → **Save to Files** → Nextcloud → `Health/Import` (or upload it in the app under *Data*).
4. Done – the import runs within 15 minutes, a notification tells you the result.

Home-screen app: open `https://<cloud>/apps/healthcheck/` in Safari → **Share → Add to Home Screen**. The home-screen app
has its own storage, so sign in to Nextcloud there once.

## Android (Health Connect, CSV, Tasker)

Put the Health Connect export (*Settings → Health Connect → Export data*) or a CSV into `Health/Import`, or let an
automation app POST to `/api/ingest` every day. Step by step, the CSV format and a Tasker / HTTP Shortcuts recipe:
[docs/ANDROID.md](docs/ANDROID.md).

## Daily push from the iPhone (Apple Shortcuts)

A web app cannot read HealthKit. The shortcut **Health Check – Invio** (`shortcuts/Health-Check-Invio.shortcut`, also
downloadable in the app under *Data → Automatic push*) reads the last 2 days with *Find Health Samples* and posts them to
`/apps/healthcheck/api/ingest` with the personal token (header `X-HC-Token`). Create the token in the app (shown once),
add the shortcut on the iPhone (it asks for the address and the token), run it once by hand to allow Health access, then
add a personal automation: *Alarm → When the alarm is stopped → Run immediately → Health Check – Invio*. iOS does not
release Health data while the phone is locked, so unlock soon after or add a second automation when an app is opened.
The app also contains a step-by-step guide to build the shortcut by hand. Payload: flat JSON with
`<type>_values|_starts|_ends|_units|_sources` (newline separated), or `samples: [{type, value, unit, start, end, source}]`.
Regenerate and sign the file on a Mac with `python3 shortcuts/build_shortcut.py`.

## Installation

```bash
bin/pack.sh                                  # tests + dist/healthcheck-<version>.tar.gz
tar xzf dist/healthcheck-*.tar.gz -C /var/www/html/custom_apps/
occ app:enable healthcheck
```

`bin/deploy.sh user@host [container]` does the same for a Nextcloud AIO container over ssh.

### Administration settings

Settings → Administration → **Health Check** (en/de/it/es): AI on/off, provider (IONOS, OpenAI, Claude, OpenCode Zen, Mistral, OpenRouter,
Ollama or any OpenAI-compatible endpoint), model, write-only API key, connection test, per-feature switches, rate
limits, who writes the weekly report (your n8n automation, or this server with the configured AI), access by group,
phone push and webhook switches, default languages. See [docs/INSTALL.md](docs/INSTALL.md#administration-settings).

## n8n setup

1. In the app: *Data → Settings* → set the webhook URL (`https://<n8n>/webhook/<path>`) and press **New secret**.
2. In n8n create two credentials: *HTTP Basic Auth* with the Nextcloud user and an **app password** of that user
   (`occ user:auth-tokens:add --name="n8n Health Check" <user> </dev/null`), and *HTTP Header Auth*
   (`Authorization: Bearer <key>`) for the AI endpoint.
3. Fill the placeholders in `n8n/healthcheck-weekly.json` (`__NC_URL__`, `__HC_USER__`, `__HC_HOOK__`, `__HC_SECRET__`,
   `__HC_CRED_ID__`, `__AI_CRED_ID__`, `__AI_URL__`, `__AI_MODEL__`, `__WF_ID__`; `n8n/build_workflow.py` regenerates
   the template), then `n8n import:workflow` and `n8n publish:workflow`.
4. Webhook signature: `X-HC-Signature: sha256=HMAC_SHA256(secret, "<ts>.<event>.<user>.<nonce>.<payload>")`, checked in
   n8n with the Crypto node, max. 5 minutes old.

The workflow runs every Monday at 07:00 (Europe/Berlin) and after every import. Successful executions are not stored in n8n
(only failed ones), so no health aggregates stay in the n8n database.

## API (logged-in user or app password of the same user)

| Method | Path | |
|---|---|---|
| GET | `/api/overview` | rings, hints, latest days, week vs baseline, progress, AI report, settings |
| GET | `/api/series?from&to` | daily rows and workouts |
| GET | `/api/report?days=30\|90` | doctor report data |
| GET | `/api/infographic?period=week\|month\|year` | infographic data |
| GET | `/api/wrapped?year=` | year-in-review story (newest year with data when omitted) |
| POST | `/api/import` | import now |
| GET/PUT | `/api/settings`, POST `/api/settings/secret` | settings, new webhook secret |
| GET | `/api/android`, `/api/lab`, GET/PUT `/api/habits` | Android sync status, Habit Lab / Sleep Coach / readiness, lifestyle tags (see [docs/API.md](docs/API.md)) |
| POST | `/api/calendar/sync`, `/api/calendar/remove` | calendar |
| GET/POST | `/api/chat` | ask your data |
| POST | `/api/ai/request` | trigger the automation now |
| DELETE | `/api/data` | delete all own data (and the calendar) |
| GET/POST | `/api/measures`, DELETE `/api/measures/{id}` | blood pressure / glucose readings, manual entry (`kind` bp: `sys`, `dia`, `pulse`; glucose: `value`, `unit`, `context`; `day`, `time`) |
| GET/POST | `/api/shares`, POST `/api/shares/{id}/revoke`, DELETE `/api/shares/{id}` | share links (the token is returned once on create) |
| GET | `/api/export?format=json\|csv\|measures\|labs` | own data as JSON, daily table, readings or lab results as CSV |
| GET/POST/PUT/DELETE | `/api/labs`, `/api/labs/reports[/{id}]`, POST `/api/labs/parse`, `/api/labs/import`, PUT `/api/labs/settings` | lab results (see [docs/LABS.md](docs/LABS.md)) |
| POST | `/api/ingest` (token) | daily push from a phone (`Authorization: Bearer <token>` or `X-HC-Token`) |
| GET | `/api/automation/summary` | aggregates for the automation |
| POST | `/api/automation/report` | result of the automation |

## Privacy

* Every query is filtered by the logged-in user; there is no admin view of other users' data.
* The AI only receives aggregates; the chat is rate limited; answers must quote numbers from the context.
* The calendar "Sport & Gesundheit" is a personal calendar of the user and not shared.
* Share links are read-only, expire, can be revoked, store only a hash of the token and never show names or devices.
* *Delete all my data* removes days, workouts, readings, lab results, share links, imports, AI reports, chats and the calendar. Files in `/Health` stay.
* Retention is unlimited by default. Deleting a Nextcloud user deletes their data.

## Tests

```bash
php tests/run.php            # parser (synthetic fixture), aggregation, scores, hints, agent, infographic, chat, ICS
node tests/frontend/run.js   # i18n completeness, blood work widgets, formatting, aggregation, service worker, no innerHTML
```

The fixtures (`tests/fixtures/*.xml`, the Health Connect database built inside `HealthConnectTest`) are synthetic.
`bin/demo-export.py` writes a synthetic Apple export (120 days with blood pressure, glucose and sleep stages) for demos.
Never commit a real export.

## License

AGPL-3.0-or-later
