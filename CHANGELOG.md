# Changelog

## 0.10.2

- **Fix: daily pushes from the iPhone were stored as 0 samples.** The generated shortcut sent `"v": 1`, which marks the Android companion
  payload, so the server read the push with the Android reader, found no Android fields and answered `ok` with 0 samples. A
  payload with a `v` next to flat `<type>_values` columns (or `client: shortcut…`) is now read as a shortcut push, so shortcuts
  that are already installed work again without being replaced; the new shortcut no longer sends `v`.
- **"The iPhone sends, but no data arrives" is now said out loud.** When pushes keep coming but carry no samples for 36 hours
  (Apple Health gives the shortcut nothing: a Health category was never granted, or the phone was locked), the *Today* tab and
  *Data → Automatic push* show what to do (Settings → Health → Data Access & Devices → Shortcuts) instead of the misleading
  "upload a new export".
- **Shortcut v3 shows the outcome of every run** as a notification: how many samples arrived per type, or what to check when
  nothing was read. The answer of the server has two new fields: `notice` (in the user's language) and `run_samples`.
- **The signed shortcut file ships with the app again** (the *Install shortcut* button returned 404 because the file was not part of the repository).
  It reads 3 days instead of 2 for the daily types, so a late watch sync no longer leaves a gap.
- `GET /api/status` → `push.silent` (`{hours}` or null) and `push.dataAt`.

## 0.10.1

- **Time machine: now always visible.** In 0.10.0 the card was hidden in the *Warning* tab whenever the newest data was older than a few days ("not enough data
  since …"), which is exactly when the history is still worth a look. It is shown again, with the film ending on the newest day.
- **New entry on the Today tab**: a small card with the last 30 days as a coloured ribbon opens the Time machine in one tap (hidden until there is data).
- New browser checks for old data and the Today entry (`tests/frontend/tools/replay_check.py`).

## 0.10.0

- **Time machine (new card in the *Warning* tab).** Play the last 30 days, 90 days, 6 months or a year back like a film. The deviation radar grows and
  shrinks day by day (the colour follows the level, a faint afterimage shows the six days before), three ring gauges follow sleep, recovery and movement, and
  the day's own numbers, workouts and "what was away from your normal" are written next to it. Below, a ribbon with one bar per day (coloured by level,
  workouts marked on top) can be tapped, dragged or moved with the arrow keys; the future part is veiled so the film reveals itself. Three speeds, step by
  day, and **moments worth a look** to jump to: the longest alert period, the day furthest from your normal, the best recovery, the best sleep and the
  longest workout. It uses exactly the rules of Early Warning (same z-scores, same levels), so the film never disagrees with the alerts. Runs on your server,
  nothing leaves it; with *reduce motion* it steps from day to day instead of gliding; the level is always also written as text. New endpoint
  `GET /api/warn/replay?days=14..365` (see `docs/API.md`). Spanish, German, Italian and English.
- Under the hood: `EarlyWarning` builds its day series in one place that the replay reuses; new tests (PHP, node and a headless-browser check with synthetic data).

## 0.9.0

- **Spanish (Español) is now a full fourth language**: the whole app, the doctor report, notifications, the admin page, the 35 lab values (with Spanish names and aliases, so `Colesterol LDL` or `Glucosa 5,4 mmol/L` can be pasted) and the weekly n8n report. Numbers and dates follow es-ES; Nextcloud users set to `es_MX`, `es_AR` and similar get Spanish automatically. Thanks to protogen1955 for asking; native-speaker corrections are very welcome.
- **Early Warning (new tab *Warning* and a card on Today).** Notices when your body drifts from your own normal, often before you feel it. It compares resting heart rate, HRV, SpO2, sleep duration and sleep efficiency (and respiratory rate and temperature when your data has them) with your last 28 days, shows each signal on an animated baseline band, a live deviation radar and a 30-day timeline, and explains in plain words what contributed. It never diagnoses: it says what deviates and suggests rest, fluids and seeing a doctor if you have symptoms or it persists. Choose low, normal or high sensitivity (in simulation: about 4 % of 90-day runs with a false alert at normal, 76 % of a moderate simulated illness detected). Optionally get one Nextcloud notification per episode (with quiet hours) and a Home Assistant `early_warning` event. Everything is computed on your own server.
- **Medications and supplements (new tab *Meds*).** A private log of what you take: dose, schedule (daily, certain weekdays or as needed), course dates and an optional stock count. Mark each dose Taken, Skipped or Later with one tap and undo it. Animated adherence rings, a 30/90-day heat map and streaks show how you are doing. Optional Nextcloud reminders respect quiet hours, and a refill countdown warns before your stock runs out. "Since I started" compares your own resting heart rate, HRV, sleep, blood pressure, weight and steps before and after an item's start date, as an observation and not as proof. It stays on your server and is left out of share links and the AI unless you choose otherwise; an optional doctor-report section is off by default. There is no drug database, no interaction check and no dosing advice.
- Export and "delete my data" now include medications and the early-warning settings.

## 0.8.1

* App Store listing: the Italian summary was too long for the store (max 128 characters); shortened. No functional changes.

## 0.8.0

- **Blood work (new tab *Blood*).** Keep the results of your lab reports next to your wearable data. Add a report by date (and lab):
  type the values, paste a table from the report, or import a CSV. A catalogue of about 40 common values (cholesterol, LDL, HDL,
  triglycerides, glucose, HbA1c, thyroid, liver, kidney, blood count, iron, vitamins, CRP, electrolytes, hormones …) plus your own values;
  units convert (mg/dL ↔ mmol/L, ng/mL ↔ nmol/L, % ↔ mmol/mol …) and you choose conventional or SI display.
  Every value shows a range bar with a marker, a status (in range / slightly / clearly outside, as a share of the range width), and the
  change since the previous test. Your lab's own range always wins; otherwise a general adult reference is used (sex and age aware where
  usual, clearly labelled, never a diagnosis). Also: trend per value with the range band, "what changed since the last test", the share in
  range per group, and the **wearable averages (resting heart rate, HRV, sleep, weight) around each test date** (observational only).
- **Lab results in the doctor report** (values outside their range, trends you picked); share links show them only with the new scope
  "Lab results". Optional **reminder for the next test** per group (Nextcloud notification and a card on *Today*, off by default).
  The AI (weekly report, chat) sees lab results only as aggregates and only if the administrator **and** you allow it (both off by default).
  CSV import and export are documented in `docs/LABS.md`; lab results are part of the JSON export and are deleted with your data.
- **Evening sleep reminder** (promised in 0.7): switch it on in the Sleep Coach card of the *Lab* tab. One Nextcloud notification per
  evening at your wind-down time (in your own time zone) with tonight's bedtime window; skip tonight, pause for 7 days or switch off at any time.
- **Android sync checked against a real Nextcloud 35** with the app on an emulator (pairing, sync, idempotent re-sync, rotated and
  revoked token, stale alert). Fixes: the "Android is no longer sending data" notification now disappears as soon as data arrives again,
  and a push refused because the administrator switched pushes off is now shown in the Android panel. The download link in the guide
  always points to the latest app release.
- Polish: 7 tabs fit on phones, the doctor report follows the report language for lab names, panel in-range bars animate (respecting
  reduced motion), new screenshots. Tested on Nextcloud 32 and 35, upgrade from 0.7.0 keeps all data.

## 0.7.0

- **Automatic Android sync.** The new companion app **Health Check Sync** reads Health Connect with the official API and
  pushes to your Nextcloud every 6 hours (first run: 30 days back). Pairing by **QR code** in *Data → Android sync*, no
  typing of tokens. The panel shows the connection status, device, rows received, the last error, a log of the recent
  pushes and the **freshness of every metric** (steps, heart rate, sleep, blood pressure …). If nothing arrives for 48 hours
  (6 hours to 30 days, or off) there is a red banner on *Today* and a Nextcloud notification. The token can be rotated or
  revoked. The push is idempotent (re-sends never duplicate) and merged per hour and source like the zip import. Versioned
  JSON contract in `docs/android-sync-contract.md`; `/api/ingest` also accepts gzip, answers with documented error codes and
  has a `GET /api/ingest/ping`. Workouts pushed by the phone now keep their average heart rate.
- **Habit Lab** (new tab *Lab*): log lifestyle tags in two taps (alcohol, late caffeine, late meal, screen late, stress,
  medication, travel, illness, hard workout, nap, sauna/cold, and your own). The app compares the next day's sleep, deep and
  REM sleep, HRV, resting heart rate, steps and energy on tag days with your other days (permutation test, bootstrap
  interval, false discovery control, minimum sample sizes, weekday adjustment, illness and travel days left out) and shows an
  animated impact map. Observational: it shows patterns in your own data, never causes.
- **Sleep Coach**: your estimated sleep need, sleep debt of the last 14 nights with a pay-back plan, chronotype from your
  free days, social jet lag, regularity, tonight's bedtime window and wind-down time on an animated moon dial.
- **Training load and readiness**: acute/chronic load ratio, fitness-fatigue-form curves from your workouts (heart rate when
  known, else an estimate), a daily readiness score from load, sleep, resting heart rate and HRV against your own normal, and
  a suggestion (go hard / steady / easy / rest) with the reasons and a confidence flag.
- **Home Assistant and webhook**: optional signed daily summary (readiness, sleep score, radar level, steps) to your
  webhook, and a read-only token for a Home Assistant REST sensor; ready configuration in `docs/HOME-ASSISTANT.md`.
- New API documentation `docs/API.md`; `bin/simulate-android-push.py` behaves like the app for tests; `bin/demo-habits.py`
  adds synthetic tags to the demo data.

## 0.6.0

- **Body age** (*Today*, doctor report): an estimate in years from six factors of the last 30 days – VO₂max as fitness
  age (population norms by age and sex), resting heart rate, HRV against an age-typical value, sleep duration, sleep
  regularity (spread of the sleep midpoint) and steps. A dial, the factors as "younger / older" bars, a 0–100 score and
  the monthly history of the last 12 months. Optional birth year and VO₂max reference (women / men / average) in the
  settings; without a birth year only the score is shown. Never in share links or sent to the AI with the age.
- **Body radar** (*Today*, doctor report): one daily strain signal from resting heart rate, HRV, night SpO₂ and sleep,
  each compared with your robust normal (median and MAD of days −60…−4). Only deviations towards strain count; levels
  calm / watch / strained (two days in a row), 21-day strip, spider chart of today's deviations, the signals that
  deviate and the strained periods of the last year. The weekly AI report receives level and drivers as aggregates.
- **Your year**: an animated year-in-review story (steps, distance in marathons, sleep and typical bedtime, workouts
  by sport, resting heart rate and VO₂max change, most active month and weekday, body age change, radar episodes).
  Tap / arrow keys to navigate, hold to pause, Esc to close. New endpoint `GET /api/wrapped?year=`.
- **New look**: tab bar with icons (a native-style bottom bar on phones), frosted sticky header, softer cards with
  staggered entrance, gradient hero card, focus rings, shimmering skeletons while loading, illustrated empty states,
  consistent colours in dark mode (theme variables instead of fixed blues / ambers), count-up numbers.
- Demo export (`bin/demo-export.py`): walking distance, cycling and yoga workouts, slow fitness progress and two
  synthetic strain episodes so body age and radar can be shown with fictional data.
- New screenshots.

## 0.5.1

0.5.0 shipped the server part of the four features below without their screens; 0.5.1 completes them.

- **Sleep stages** on *Today*: hypnogram of each of the last 7 nights (core/deep/REM/awake, time in bed, wake-ups),
  minutes and shares, 7/30-day averages against your own normal (middle half of the 90 nights before). Also in the
  doctor report.
- **Blood pressure and glucose** card on *Today*: last reading with its general reference category (ESC/ESH; never a
  diagnosis), 7/30-day averages, personal normal range, manual entry (blood pressure with pulse, glucose with meal
  relation, date and time) with a live reference label, last readings with delete. Trend charts (blood pressure as
  range bars with your normal band and 140/90 lines, glucose with your normal band), a section in the doctor report,
  glucose unit mg/dL or mmol/L in the settings, CSV download of all readings.
- **Share links** under *Data*: create (1/7/30 days or a date, parts to show, 30/90 days, optional password), copy once,
  list with status, views and access log, revoke and delete. The public page without login shows only the chosen parts
  (password form, "link not available" for expired, revoked or switched-off links).
- **Android**: import guide in the app and [docs/ANDROID.md](docs/ANDROID.md) (Health Connect export, CSV format,
  Tasker / HTTP Shortcuts push); the upload button accepts zip, xml, db and csv and keeps the file type.
- Apple export: the meal relation of glucose readings (`HKBloodGlucoseMealTime`) is read.
- Fix: a full import (e.g. a Health Connect file covering a few days) deleted all workouts after its first workout;
  now only the workouts of the days the file covers are replaced.
- Fix: the daily blood pressure / glucose value is the mean of all readings of the day (export, CSV, push and manual),
  not only of the first source that wrote the day.
- Fix: Health Connect exercise types used wrong numbers (e.g. running was read as "guided breathing").
- Fix: elements hidden by the app (e.g. AI buttons when AI is off) stayed visible.
- Fix: the doctor report table no longer makes the page wider than a phone screen.
- Server (0.5.0): blood pressure / glucose parsing and storage, Health Connect and CSV import, share links with hashed
  tokens, rate limit and brute force protection, admin switch, hints, AI and automation aggregates.

## 0.4.6

- Steps, distance, calories and floors: per hour the source with the most, summed over the day. A watch that has not synced the rest of the day no longer hides the phone's steps (today stuck at the early-morning value).

## 0.4.5

- Warning on the overview when the phone pushed with a wrong or old token (rejected with 401) after the last good push.

## 0.4.4

- Warning on the overview when the shortcut stopped before heart rate (Apple Health had no heart rate for the last 2 days, so heart rate, sleep and resting heart rate were not sent).
- Shortcut: sleep and resting heart rate are read before heart rate, with a wider window (3/7/3 days), so a late watch sync no longer blocks them.
- Setup guide: automations at 07:00 and 23:00 (Time of Day) instead of the alarm.

## 0.4.3

- "Latest data" uses the newest day stored (it showed the day of the last request of a push, one day behind).

## 0.4.2

- Charts and cards reload when you return to the app (after 2 minutes), so a push or import shows up without closing the app.

## 0.4.1

- Data tab: "Latest data" now shows the newest day from the zip export *or* the daily push (it showed only the export).
- Daily push: a run (one request per type) is counted as one, with the number of samples per type (steps, kcal, HR, sleep…).

## 0.4.0 – 2026-11-20

* **Tips for this week** on "Today": up to three plain tips computed from your own data, without AI (rule-based,
  neutral, no diagnoses): enough sleep versus your goal, steadiness of bedtime, weekend shift ("social jet lag"),
  steps versus goal, and load versus recovery (a heavy week with a resting heart rate above your normal suggests an easy
  day). Together with three numbers: sleep rhythm (±min), weekend shift and load.

## 0.3.1 – 2026-11-20

* Shortcut no longer stops on an empty type ("No measurements found … Blood Oxygen"): blood oxygen is not read any more
  (it comes with the weekly export) and every type is POSTed right after it was read, most reliable types first, so an
  empty type can never block the data before it. A notification confirms a complete run.

## 0.3.0 – 2026-11-20

* **Daily check-in**: one tap for energy (1–5) with an optional short note on "Today"; last 14 days as bars, 7-day
  average; after about ten check-ins with sleep data a neutral line shows whether your energy differs after nights with
  at least 7 h of sleep (a pattern in your own data, never a diagnosis). Stored per user, deleted with "Delete all my data"
  and with the account.
* **Take my data with me**: download everything the app stored (days, workouts, weight, check-ins, AI reports) as JSON, or
  the daily table as CSV, from Data
* New app icons: three rings around a heart with a pulse line; sharper navigation icon (also for the dashboard widget)

## 0.2.2 – 2026-11-20

* OpenCode as a provider through a small bridge (`bridge/`): an OpenAI-compatible service on the Docker host that runs
  `opencode run`, so the OpenCode models that only answer inside OpenCode (free Zen models) can be used from the
  Nextcloud container. Bearer token, listens only on the Docker gateway, only `opencode/*` models, every call runs in an
  empty directory with a config that denies edit, bash and web fetch. Replaces the direct OpenCode Zen preset of 0.2.1.

## 0.2.1 – 2026-11-20

* Claude (Anthropic API) as an AI provider in the administration page, using the native Messages API
  (`x-api-key`, system prompt as its own field, no `temperature`, which newer Claude models reject). It needs an API key
  from the Claude Console: a Claude.ai / Claude Code subscription login cannot be used by other applications.
  Any other endpoint keeps the OpenAI-compatible format.
* OpenCode Zen as a provider preset (OpenAI-compatible, needs a Zen API key; the free models only answer inside
  OpenCode itself, so they cannot be used here)

## 0.2.0 – 2026-11-20

* **Administration settings** (Settings → Administration → Health Check), also in German and Italian:
  AI on/off, provider presets (IONOS, OpenAI, Mistral, OpenRouter, Ollama, custom OpenAI-compatible endpoint), model,
  write-only API key stored as a sensitive value, "Test connection", separate switches for the chat and for the
  check-up / explanations / doctor questions, requests per user per hour and day, maximum answer length and timeout
* Who writes the weekly report: an automation (n8n, as before) or this server with the configured AI (Monday morning,
  user time, no automation needed)
* Access: limit the app to groups (empty = every user); switches for the phone push and the user webhook; defaults for
  the app language (when the Nextcloud language is not supported) and the doctor report language; usage counters
  (users, AI requests in 24 h; counts only, never health data)
* User interface hides the AI buttons, the webhook and the push card when the administrator switched them off
* Ollama and other keyless endpoints work (no Authorization header without a key)
* Packaging now includes `templates/`

## 0.1.5 – 2026-11-20

* Weekly n8n report: goal comparisons are computed in code (`goal_check` in `/api/automation/summary` with verdicts
  met / close / below / above and, for a target weight, over/under target) and put into the prompt as ready-made status
  text in the report language; the raw goals are no longer passed to the model
* The prompt forbids comparing values with goals and mentioning technical names; correlation names and hint texts are
  translated in the workflow (de/it/en) before they reach the model

## 0.1.4 – 2026-11-20
- AI check-up: goal comparisons are now computed in code (`goal_check`: goal, period value, verdict met/close/below).
  The model no longer receives raw goals (such as `sleep_min: 450`), so it cannot compare them wrongly or mention field names.
- Shortcut: Health types use the iOS picker format; only daily types are sent (an empty type stops Find Health Samples).
- Public repository, English docs, screenshots from a synthetic demo dataset.

## 0.1.3 – 2026-11-20

* Daily push from the iPhone via Apple Shortcuts: `POST /api/ingest` with a personal ingest token (`X-HC-Token` or
  Bearer; only its sha256 is stored; create / rotate / revoke in Data → Settings, shown once), public endpoint with brute
  force protection, 60 requests per hour, 3 MB limit, samples at most 30 days old
* Tolerant parser for what Shortcuts produces: flat newline-separated columns, sample lists or `;` lines; localized
  type names and sleep stages (it/de/en), ISO and localized dates, decimal commas and thousands dots, units glued to values
* Raw samples are stored deduplicated (idempotent) and the touched days are re-aggregated with the same aggregator as
  the zip import; days from a zip are only completed, days from the phone are replaced; zip imports still correct
  everything; manual weigh-ins still win; workouts are added unless one starts within 2 minutes
* Signed shortcut "Health Check – Invio" (generated by `shortcuts/build_shortcut.py`, signed with `shortcuts sign
  --mode anyone`), downloadable in the app; step-by-step manual build and the morning automation in the app (it/de/en)
* Data status shows the last automatic push; the "data too old" reminder uses the newest day of both channels

## 0.1.2 – 2026-11-20

* Weight as a first-class metric: card on "Today" (current value, change 7/30/90 days, BMI with WHO category, body fat,
  rate per week, ETA to the target weight, chart with 7-day moving average), in trends, agent, doctor report, infographic
  and weekly n8n report
* Manual weigh-ins ("weight today", optional body fat), stored separately, never overwritten by imports, deletable;
  weigh-in reminder after 7 days when a target weight is set
* Import ignores implausible scale values (≤ 20 kg, > 300 kg, BMI outside 10–80), converts lb/g/st
* Charts: smooth lines with 7-day moving average, personal normal range (mean ± 1 SD) band, anomaly marks, workout
  markers, tap/hover tooltips with exact values, sleep window chart (bedtime → wake-up with stage shares), weekday bars,
  nicer empty states, narrower drawing canvas on phones (verified at 375 px)
* AI functions (aggregates only, rate limited, stored): check-up for 30/90/365 days (good / watch / 3 actions / when
  to see a doctor), "Why?" explanation for each early hint, questions for the doctor in the report language
* Correlations computed in code (Pearson r with n, minimum 20 pairs; weekly workout minutes vs weight change; weekday
  means); the AI only narrates them
* Weekly n8n report: weight section and the computed correlations of the last 90 days
* Deploy script runs the Nextcloud update step right after replacing the app

## 0.1.1 – 2026-11-20

* Own language for the doctor report (`report_lang`, setting next to the app language); language switch IT/DE/EN on the
  report page for printing
* Weekly n8n report: summary, tips and plan in the app language, doctor paragraph in the doctor report language; extra
  files `Arztbericht-YYYY-WW.<lang>.md/.html`; durations always as "h min" (formatted before the prompt, safety net after)
* Calendar titles follow the app language: events whose text changed are rewritten (same UIDs, no duplicates)

## 0.1.0 – 2026-11-19

First version.

* Streaming import of Apple Health exports (Export.zip / Export.xml) with XMLReader, background job every 15 minutes,
  "import now" and upload in the app, archive of the last zip, import log with duration and peak memory
* Daily rows with source preference (watch over phone), sleep stages per wake-up day, workouts with deduplication
* Rings (sleep, recovery, movement) with transparent formulas, early hints against the 28-day baseline, data status with
  reminder after 8 days
* Trends (7/30/90/365 days, all), doctor report (30/90 days, print/PDF), infographic (week/month/year, heatmap, records,
  streaks, consistency, PNG export)
* Agent: goals, adaptive weekly targets, streaks, weekly plan from the AI with evaluation, rule based nudges
* Ask your data (aggregates only, rate limited)
* n8n workflow "Health Check – Wochenbericht" (weekly and after import, HMAC-signed webhook), report files in /Health/Reports
* Personal calendar "Sport & Gesundheit" with one event per workout, optional daily summary events
* Dashboard widget, notifications, PWA (manifest, icons, service worker for static files only), de/en/it
