# API

All app endpoints live under `/apps/healthcheck/` (add `/index.php` if your server has no pretty URLs). Session endpoints
work on the data of the logged-in user only. Responses are JSON.

## Push endpoint (token authenticated)

`POST /api/ingest` · `GET /api/ingest/ping`

```
Authorization: Bearer hc_<45 alphanumeric>      (or X-HC-Token: hc_…)
Content-Type: application/json
Content-Encoding: gzip                          (optional)
```

The token is created in *Data → Android sync* (or *Automatic push*). It can only **add** health samples for its user; only
its SHA-256 is stored. Brute force protected, 60 requests per hour per IP, body limit 3 MB (after decompression).

Accepted bodies:

1. **Versioned companion payload** `{"v":1, …}` sent by the Android app "Health Check Sync". Full specification in
   [android-sync-contract.md](android-sync-contract.md). Hourly buckets for steps, distance, energy and floors,
   daily values (resting heart rate, HRV, SpO₂, VO₂max, weight, body fat), heart-rate / sleep-stage / blood pressure /
   glucose / weight samples and workouts. Items from 45 days ago to 1 hour ahead are accepted.
2. The shapes of the iPhone shortcut and of Tasker-style automations (columnar `<type>_values/_starts/…`, `samples`,
   `lines`, `workouts`), see [ANDROID.md](ANDROID.md). Window: 30 days.

Idempotent: re-sending never duplicates. Every sample is merged per hour and per source exactly like the zip import
(a watch beats a phone, no double counting).

Success: `200 {"ok":true,"received":n,"stored_new":n,"rejected":n,"days":[…],"merge":{…},"workouts_added":n,"workouts_updated":n}`
(`v:1` payloads add `v`, `server_time`, `next_sync_hint_s`).

| HTTP | `error` | |
|---|---|---|
| 400 | `empty`, `bad_json`, `bad_encoding`, `unsupported_version`, `invalid_payload` (`detail` = field) | |
| 401 | `unauthorized` | unknown or revoked token |
| 403 | `disabled` | pushes disabled by the administrator |
| 413 | `too_large`, `too_many_items` | |
| 429 | – | rate limit |
| 500 | `server_error` | |

A shortcut push (not the Android app) is answered with two more fields: `run_samples` (samples of the whole run: pushes within 5 minutes count as one run)
and `notice`, a one-line text in the user's language that the shortcut shows as a notification (`✓ 1234 samples sent: steps 120, …`, or what to check when the run was empty).

`GET /api/ingest/ping` → `{"ok":true,"v":1,"server_time":"…","user_label":"…"}` checks a pairing without sending data.

## Session endpoints

| Method | Path | |
|---|---|---|
| GET | `/api/overview`, `/api/series`, `/api/report`, `/api/infographic`, `/api/wrapped`, `/api/status` | dashboards |
| GET | `/api/android` | Android sync status: last push, device, error, freshness per metric, stale alert, log |
| POST / DELETE | `/api/ingest/token` | create or rotate / revoke the personal ingest token (returns `token`, `pairUrl` once) |
| GET | `/api/labs` | lab results: evaluated values (status, delta, scale), panels, changes, due panels, wearable averages, catalogue, preferences |
| POST / PUT / DELETE | `/api/labs/reports`, `/api/labs/reports/{id}` | add / replace / delete a lab report `{day, lab?, note?, results:[{analyte, value, unit, refLow?, refHigh?}]}`; answers with the new `/api/labs` document, errors `validation` with `fields:["value:ldl"]` |
| POST | `/api/labs/parse` `{text}` | pasted table → entry rows (nothing is stored) |
| POST | `/api/labs/import` `{csv}` | CSV import, see [LABS.md](LABS.md#csv-format): `{imported, reports, errors:[{line,error}]}` |
| PUT | `/api/labs/settings` | `units` conv\|si, `intervals` {panel: 0\|3\|6\|12\|24}, `remind`, `pins`, `ai` |
| GET | `/api/meds` | medications and supplements: items (with refill countdown, 30/90 day adherence, heat map, streak), today's slots with status, earlier missed doses, as-needed items, today's counts, overall adherence, preferences, enums. Own items only |
| POST / PUT / DELETE | `/api/meds`, `/api/meds/{id}` | add / replace / delete an item `{name, kind: med\|supp, dose?, unit, schedule: daily\|weekdays\|prn, times:[\"08:00\"], weekdays:[1..7], startDay?, endDay?, notes?, color, icon, stock?, perDose?, refillDays?, remind?, refillAlert?}`; answers with the new `/api/meds` document, `400 validation` with `fields:[\"name\"]`, `404 not_found` for an id that is not yours |
| POST | `/api/meds/{id}/log` `{day?, slot?, status: taken\|skipped\|later, minutes?}` | log a dose (as-needed items: `{status:\"taken\"}` creates a slot); `later` takes 15, 30, 60 or 120 minutes; days up to 3 days back; the stock goes down with every taken dose |
| POST | `/api/meds/{id}/undo` `{day, slot}` | remove the log of a slot (restores the stock). A POST because DELETE bodies are not parsed by Nextcloud |
| PUT | `/api/meds/{id}/stock` `{stock}` | set the stock after a refill |
| GET | `/api/meds/{id}/impact` | "since I started": own values before and after the start day, see [MEDICATIONS.md](MEDICATIONS.md) |
| PUT | `/api/meds/settings` | `report` (doctor report section), `ai` (AI opt-in), `names` (item names in notifications), `quiet` `{on, from, to}` |
| POST | `/api/bedtime/snooze` `{days: 1\|7\|0}` | pause the Sleep Coach evening reminder (0 resumes) |
| GET | `/api/warn` | Early Warning for the signed-in user: `level` (none/calm/watch/alert), `signals` (value, median, spread, z, direction), `contributors`, 30-day `days`, `episodes`, `prefs`; see docs/EARLY-WARNING.md |
| GET | `/api/warn/replay?days=14..365` (default 90) | the "time machine": `days` (per day: `level`, `score`, `signals` with `z`/`value`/`median`, `rings` [sleep, recovery, movement], `nums`, `workouts`), `moments` (kind alert/strain/recovery/sleep/workout + day), `summary`, `zDev`; same rules as Early Warning |
| PUT | `/api/warn/settings` `{sensitivity: low, normal or high; notify; webhook; quietFrom; quietTo}` | change the Early Warning settings (any subset); returns the new `/api/warn` document. The user is always the session user |
| GET | `/api/lab` | Habit Lab findings, Sleep Coach, training load and readiness |
| GET / PUT | `/api/habits` | today's lifestyle tags / set the tags of a day `{day?, tags:[…]}` |
| GET / PUT | `/api/settings` | settings (`androidStaleHours` 0 or 6–720, `androidStaleNotify`, `webhookDaily`, `webhookDailyHour`, …) |
| POST / DELETE | `/api/summary/token` | create / revoke the read-only token of the Home Assistant sensor |
| POST | `/api/webhook/daily` | send the daily summary to the signed webhook now |
| GET | `/api/export?format=json\|csv\|measures\|labs` | everything as JSON, or CSV (daily table, readings, lab results) |

## Daily summary (read-only token)

`GET /api/summary/daily` with `Authorization: Bearer hcr_…` (token from *Data → Home Assistant & webhook*; it can read
nothing but this summary). Only aggregates, no raw data:

```json
{"app":"healthcheck","v":1,"day":"2026-12-03","newest_day":"2026-12-02","readiness":72,"readiness_suggestion":"steady",
 "sleep_score":85,"sleep_minutes":446,"sleep_debt_min":120,"bedtime":"22:30","radar_level":"calm","steps":8093,
 "resting_hr":54,"acwr":1.05,"form":4.2}
```

The same object is the `data` of the signed webhook event `daily` (see the README, *Weekly report* for the signature).
