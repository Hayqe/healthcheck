# Android sync contract, version 1

The companion app "Health Check Sync" (repo `healthcheck-sync`) reads Health Connect with the official API and pushes to
the Nextcloud app. This file is the single source of truth for both sides. The server accepts it at the existing
endpoint; nothing else is needed.

## Transport

```
POST {server}/apps/healthcheck/api/ingest
Authorization: Bearer hc_<45 alphanumeric characters>     (or header X-HC-Token: hc_…)
Content-Type: application/json
Content-Encoding: gzip                                    (optional; the limits below apply after decompression)
```

* HTTPS only (the app refuses `http://` except for `localhost`/`10.0.2.2` in debug builds).
* The token is the personal ingest token the user created in *Data → Android sync*. It is only handed over inside the
  pairing QR code.
* Max body: 3 000 000 bytes after decompression. Larger backfills are split into chunks of at most **7 days** each
  (one POST per chunk, oldest first).
* Rate limit: 60 requests per hour per client IP. Send at most one request per chunk; WorkManager every 6 h needs ~4/day.
* Idempotent: sending the same payload again never duplicates anything. Overlap is fine and recommended: every
  periodic sync should re-send from `since = last successful until - 2 h`, and at least the whole current and previous
  local day.
* Server times: every timestamp is ISO 8601 with offset (`2026-12-01T07:42:10+01:00`) or `Z`. Local days are computed on
  the server in the time zone of the Nextcloud account.

## Pairing QR code

`healthcheck://pair?server=<https url, url-encoded, no trailing slash>&token=<hc_…>&v=1`

`server` is the Nextcloud base URL (e.g. `https://cloud.example.org`, may contain a sub-path such as `/nextcloud`).
The app posts to `{server}/apps/healthcheck/api/ingest`. A `GET {server}/apps/healthcheck/api/ingest/ping` with the
token verifies the pairing without sending data (see Responses).

## Body

```json
{
  "v": 1,
  "device": {"label": "Pixel 8", "model": "Google Pixel 8", "os": "Android 15", "app": "0.1.0"},
  "since": "2026-11-30T00:00:00+01:00",
  "until": "2026-12-01T09:00:00+01:00",
  "days": [
    {"day": "2026-12-01", "restingHr": 54, "hrv": 41.5, "vo2max": 44.0, "weightKg": 78.2, "bodyFatPct": 18.1}
  ],
  "hourly": {
    "steps":      [{"t": "2026-12-01T07:00:00+01:00", "v": 812}],
    "distanceM":  [{"t": "2026-12-01T07:00:00+01:00", "v": 640.5}],
    "activeKcal": [{"t": "2026-12-01T07:00:00+01:00", "v": 41.2}],
    "floors":     [{"t": "2026-12-01T07:00:00+01:00", "v": 2}]
  },
  "samples": {
    "heartRate":     [{"t": "2026-12-01T07:03:00+01:00", "bpm": 61}],
    "spo2":          [{"t": "2026-12-01T07:03:00+01:00", "percentage": 96.5}],
    "sleep":         [{"start": "2026-11-30T23:10:00+01:00", "end": "2026-12-01T00:05:00+01:00", "stage": "deep"}],
    "bloodPressure": [{"t": "2026-12-01T07:30:00+01:00", "sys": 128, "dia": 82, "pulse": 64}],
    "glucose":       [{"t": "2026-12-01T07:35:00+01:00", "mgdl": 96, "meal": "fasting"}],
    "weight":        [{"t": "2026-12-01T07:00:00+01:00", "kg": 78.2, "fatPct": 18.1}],
    "workouts":      [{"start": "2026-12-01T18:00:00+01:00", "end": "2026-12-01T18:40:00+01:00", "type": "Running",
                       "distanceM": 6200, "kcal": 410, "hrAvg": 148}]
  }
}
```

All keys except `v` are optional; empty arrays may be omitted. Unknown keys are ignored (forward compatible).

| Field | Rule |
|---|---|
| `v` | must be `1`. Any other value: HTTP 400 `unsupported_version` |
| `device.label` | text up to 60 chars shown in the app ("Pixel 8"). Also used as the source name `Health Connect · <label> Phone` |
| `hourly.*` | **Additive metrics, one bucket per local hour, as returned by Health Connect `aggregateGroupByDuration(1 h)`** (Health Connect already de-duplicates apps and watches by its own priority list). `t` is the start of the hour; the value is the sum for that hour. One value per hour and source: re-sending an hour with the same value changes nothing, a changed value (more steps came in, Health Connect re-aggregated) **replaces** the stored one (last write wins). Do not send zero buckets. |
| `days[]` | Non-additive daily values, one object per local `day` (`YYYY-MM-DD`): `restingHr` (bpm), `hrv` (ms, RMSSD), `vo2max`, `weightKg`, `bodyFatPct`. Only fields that exist. (Older app versions also sent `spo2` here as a daily mean; still accepted.) |
| `samples.heartRate` | Health Connect heart-rate samples. The app thins them to at most one per minute (mean). `bpm` 20–250 |
| `samples.spo2` | Raw blood-oxygen samples from Health Connect. `percentage` 0–100; the server derives the daily `spo2_avg` (mean) and `spo2_min` (minimum) from them. |
| `samples.sleep` | One entry per **stage** segment. `stage`: `awake`, `light`, `deep`, `rem`, `sleeping` (session without stages), `out_of_bed`, `in_bed`, `unknown`. Send complete sessions (whole night) in the same request when possible |
| `samples.bloodPressure` | `sys` 60–260, `dia` 30–160 mmHg, `pulse` optional |
| `samples.glucose` | `mgdl` or `mmol`; `meal`: `fasting`, `before_meal`, `after_meal`, `general` (Health Connect `relationToMeal`) |
| `samples.weight` | `kg`, optional `fatPct` |
| `samples.workouts` | `type` is the Health Connect exercise type name or a readable label (`Running`, `Walking`, `Biking`, `Swimming`, `StrengthTraining`, `Yoga`, `Hiking`, other text accepted). `distanceM`, `kcal`, `hrAvg` optional |

Time window accepted by the server: from 45 days ago to 1 hour in the future (items outside are counted in
`rejected`). The first run of the app sends a 30 day backfill in 7-day chunks.

## Responses

```
200 {"ok":true,"v":1,"received":1234,"stored_new":311,"rejected":0,"days":["2026-12-01"],"merge":{...},
     "workouts_added":1,"server_time":"2026-12-01T09:00:03+00:00","next_sync_hint_s":21600}
```

| HTTP | `error` | Meaning / app behaviour |
|---|---|---|
| 400 | `empty` | no body |
| 400 | `bad_json` | body is not a JSON object |
| 400 | `unsupported_version` | `v` is not 1 – ask the user to update the app/server |
| 400 | `invalid_payload` | a field has the wrong type; `detail` names it. Do not retry, show the error |
| 401 | `unauthorized` | token unknown or revoked – the user must pair again (show "re-pair") |
| 403 | `disabled` | the administrator disabled pushes, or the user is not allowed |
| 413 | `too_large` | split the chunk |
| 429 | – | rate limited, retry later (WorkManager back-off) |
| 5xx | `server_error` | retry later (back-off) |

`GET {server}/apps/healthcheck/api/ingest/ping` (same token) answers `200 {"ok":true,"v":1,"server_time":"…","user_label":"…"}`
or 401/403 as above. The pairing screen calls it once to confirm.

The app stores the last response and the error text and shows them in its log screen.

## What the server does with it

* Every item becomes a raw sample (idempotent by hash) with source `Health Connect · <device.label> Phone` and goes
  through the same per-hour/per-source merge as the iPhone shortcut and the zip imports: nothing is counted twice, a
  zip export later completes or replaces the days it covers.
* Sleep stages `light` map to core sleep, `sleeping` to unspecified sleep; the hypnogram and the night belong to the
  wake-up day.
* The server records per push: time, device label/model/OS/app version, counts, error; and per metric the last time
  something arrived. The web app shows this in *Data → Android sync* and warns if nothing arrives for 48 hours.

## Android permissions (what the app asks for in Health Connect)

Read: Steps, Distance, ActiveCaloriesBurned, TotalCaloriesBurned, FloorsClimbed, HeartRate, RestingHeartRate,
HeartRateVariabilityRmssd, OxygenSaturation, Vo2Max, Weight, BodyFat, SleepSession, BloodPressure, BloodGlucose,
ExerciseSession, plus `PERMISSION_READ_HEALTH_DATA_HISTORY` and `…_IN_BACKGROUND` so the periodic worker can read while
the app is closed.
