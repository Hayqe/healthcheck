# Daily push from the iPhone (Apple Shortcuts)

A web app cannot read HealthKit, so the daily push uses Apple Shortcuts, which ships with iOS and costs nothing.

## Set up once

1. In the app open **Data → Automatic push** and press **Create token**. Copy it: it is shown only once
   (the server stores only its SHA-256 hash). You can rotate or revoke it at any time.
2. Tap **Install shortcut** (the signed file `shortcuts/Health-Check-Invio.shortcut` ships with the app; rebuild with `python3 shortcuts/build_shortcut.py`). On import it asks
   for two things: the address of your Nextcloud and the token.
3. Run the shortcut once by hand and allow access to Health.
4. Shortcuts → **Automation** → **+** → **Time of Day** → 07:00, **Daily** → **Run Immediately** → choose the shortcut.
5. Repeat with **Time of Day** 23:00, so the full day and the night arrive.

iOS does not release Health data while the phone is locked: a run with the phone locked may find nothing. The next run
(or a manual tap) catches up, duplicates are recognised.

## After every run: a notification with the real outcome

The last request of a run is answered with a one-line summary and the shortcut shows it as a notification
(`✓ 1234 samples sent: steps 120, sleep 12, heart rate 640`). If Health gave the shortcut nothing, the notification says
what to check instead. The server returns it in the user's language as `notice` (plus `run_samples`) in the JSON answer.

## "The iPhone sends, but no new data arrives"

Every run reaches the server but all lists are empty: iOS does not hand Health data to the shortcut. The app notices (no run
with samples for 36 hours while pushes keep arriving) and shows this on the *Today* tab and in *Data → Automatic push*
instead of "upload a new export". Fix:

1. iPhone **Settings → Health → Data Access & Devices → Shortcuts**: turn on every category (steps, active energy, distance,
   floors, sleep, resting heart rate, heart rate). A category that was declined once returns an empty list without any error.
2. Unlock the iPhone and run the shortcut once by hand. A freshly imported shortcut asks for each category on its first run.
3. A run with the phone locked finds nothing (the 07:00 / 23:00 automations catch up on the next run).

## What is sent

The last 48 hours of steps, active calories, walking + running distance and floors, plus sleep analysis (all stages) and
heart rate (3 days) and resting heart rate (7 days), as JSON to `POST /apps/healthcheck/api/ingest` with the header `X-HC-Token`.

Find Health Samples stops the whole shortcut with an alert ("No measurements found") when a type has no sample in the
period. So the shortcut sends **each type right after reading it**, most reliable types first: a missing type never blocks
the ones before it. Sparse types (blood oxygen, weight, body fat, VO₂max, HRV, cycling, workouts) are not read by the
shortcut; they come from the weekly export, and the weight also from the manual weigh-in in the app.

The server accepts the formats Shortcuts really produces, including localized dates and sleep stage names
(English, German, Italian, Spanish) and decimal commas. Repeated pushes are idempotent, and the weekly export fills gaps and
corrects values. Manual weigh-ins are never overwritten.

Payload: flat JSON with `<type>_values|_starts|_ends|_units|_sources` (newline separated), or
`samples: [{type, value, unit, start, end, source}]`.

## Build it by hand

The app contains a step-by-step guide (**Data → Automatic push**) with the exact actions, in case the signed file does
not import on your iOS version. To regenerate and sign the file on a Mac: `python3 shortcuts/build_shortcut.py`.
