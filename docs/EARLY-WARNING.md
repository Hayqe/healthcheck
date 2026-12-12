# Early Warning

Notices when your body drifts away from **your own** normal, often before you feel it (the start of an infection, overtraining, stress, poor recovery).
It is a deviation detector, not a diagnosis: the app says "your body deviates from your normal in these ways" and suggests resting, drinking enough and seeing a
doctor if you have symptoms or if it lasts. **Not medical advice.** All computation happens on your own server; nothing is sent anywhere.

## How it decides

* **Baseline**: for every signal the 28 days *before* the day (the day itself is excluded), at least 14 values, robust statistics (median and 1.4826 x MAD with a floor per signal), the same
  baseline length as the recovery score (`Insights::BASELINE_DAYS`).
* **Signals** (each optional; direction that counts as strain): resting heart rate (up), HRV (down), respiratory rate (up), wrist temperature (up), SpO2 (down), sleep duration (down),
  sleep efficiency (down). Respiratory rate and wrist temperature are used only if rows carry them; the current importers do not store them, so the live signals are the other five.
* **z** = direction x (value - median) / spread. A signal *deviates* when z >= the sensitivity threshold. Moving the "good" way never counts.
* **Level of a day** (needs at least 2 usable signals): `watch` = at least N_watch signals deviate; `alert` = at least N_alert signals deviate **today and yesterday** (2 consecutive days);
  otherwise `calm`. With fewer usable signals than N_alert the maximum is `watch`. No data in the last 3 days: no level.

| Sensitivity | z threshold | watch | alert |
|---|---|---|---|
| low | 2.0 | 2 signals | 3 signals, 2 days in a row |
| normal (default) | 1.5 | 2 signals | 3 signals, 2 days in a row |
| high | 1.25 | 2 signals | 3 signals, 2 days in a row |

An *episode* is a run of alert days no more than 3 days apart.

## Measured error rates (synthetic data, honest numbers)

`php bin/early-warning-sim.php 1000` simulates 1000 runs of 90 days of normal, correlated day-to-day variation (5 signals, 5 % missing days, weekend sleep effect) and a moderate
simulated illness (resting HR +2.5 spreads, HRV -2.5, sleep -1.8, SpO2 -1.5, efficiency -1.5, over 5 days):

| Sensitivity | false alert episodes per 90 days | 90-day runs with at least one false alert | days at watch (normal life) | illness detected as alert |
|---|---|---|---|---|
| low | 0.004 | 0.4 % | 1.7 % | 40 % |
| normal | 0.044 | 4.3 % | 6.9 % | 76 % |
| high | 0.188 | 17.6 % | 12.5 % | 90 % |

So with the default, a false alert shows up about once in 5-6 years on average; "watch" days are common (about 1 in 14) and mean only "look at it". These numbers come from a simulation, not from
real people: real data has colds, travel and shift work, which are exactly what the tool should point out, so real-life rates will differ. The unit tests assert generous upper bounds (<= 12 %).

## Notifications

Opt-in (*Warning -> Settings*). One Nextcloud notification per episode, never daily: the episode is identified by its first alert day. Not sent inside the quiet hours (default 22:00-08:00,
your time zone); it is then sent at the first check after the quiet hours if the alert still holds. The check runs every 30 minutes (`EarlyWarningJob`) for users who have data. Optional Home Assistant
webhook event `early_warning` (signed like the daily summary, see HOME-ASSISTANT.md), also once per episode, and only if the administrator allows webhooks.

## Limits

* Needs about two weeks of data per signal; illness, travel, alcohol, a new watch or changed wear habits move the numbers as well.
* Simulated detection rates (above) are not clinical sensitivity. Many illnesses show no deviation at all.
* Respiratory rate and wrist temperature are supported by the engine but not yet delivered by the importers.
* Data is erased with the account / "delete all my data" (settings `warn_*` included).

## Time machine

The *Warning* tab also plays the last 30 days to a year back as a film (`GET /api/warn/replay`, `Domain/Replay.php`). It does not have rules of its own: every frame is the day as
`EarlyWarning::frames()` evaluates it, i.e. the same baselines, z-scores and levels as the alerts, plus the three ring scores and the workouts of that day. Moments to jump to:
the first day of the longest alert run, the day with the highest score (only if it was at least half a spread away from normal), the best recovery and sleep ring and the longest workout.
