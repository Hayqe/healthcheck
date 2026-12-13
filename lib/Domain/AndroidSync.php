<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * The payload of the Android companion app "Health Check Sync" (contract: docs/android-sync-contract.md, version 1) and the
 * sync status shown in the app. Pure functions, no Nextcloud.
 *
 * normalize() turns the versioned JSON into the same raw samples the iPhone shortcut produces (so the per-hour/per-source
 * merge is identical), plus workouts. Additive metrics (steps, distance, energy, floors) arrive as hourly buckets and day
 * values (resting heart rate, HRV ...) as one value per day; both are "upsert" samples: one value per slot, a re-send replaces.
 */
final class AndroidSync {
	public const VERSION = 1;
	public const MAX_ITEMS = 60000;
	/** accepted time window: this many days back (the first backfill is 30 days), at most 1 hour ahead */
	public const MAX_AGE_DAYS = 45;
	public const DEFAULT_STALE_HOURS = 48;
	public const LOG_KEEP = 20;
	public const SYNC_HINT_SECONDS = 21600;

	/** our sample type => metric shown in the freshness list */
	public const METRICS = ['steps', 'distance', 'active_energy', 'flights', 'heart_rate', 'resting_hr', 'hrv', 'spo2', 'vo2max', 'sleep', 'weight', 'body_fat', 'blood_pressure', 'glucose', 'workouts'];

	private const STAGES = [
		'awake' => 'Awake', 'out_of_bed' => 'Awake', 'light' => 'AsleepCore', 'deep' => 'AsleepDeep', 'rem' => 'AsleepREM',
		'sleeping' => 'AsleepUnspecified', 'in_bed' => 'InBed',
	];
	/** hourly key => [our type, unit, max per hour] */
	private const HOURLY = ['steps' => ['steps', 'count', 20000], 'distanceM' => ['distance', 'm', 60000], 'activeKcal' => ['active_energy', 'kcal', 3000], 'floors' => ['flights', 'count', 400]];
	/** day field => [our type, unit] */
	private const DAYFIELDS = ['restingHr' => ['resting_hr', 'bpm'], 'hrv' => ['hrv', 'ms'], 'spo2' => ['spo2', '%'], 'vo2max' => ['vo2max', ''], 'weightKg' => ['weight', 'kg'], 'bodyFatPct' => ['body_fat', '%']];

	/**
	 * a versioned companion payload (the iPhone shortcut and CSV style shapes have no "v").
	 * A stray "v" must never hide the flat columns of the shortcut: before 0.10.2 the generated shortcut sent "v": 1, every push was
	 * routed to the Android reader, which found no Android fields, and the server answered "ok" with 0 samples.
	 */
	public static function isPayload(array $p): bool {
		if (!array_key_exists('v', $p)) {
			return false;
		}
		if (str_starts_with(strtolower(trim((string)($p['client'] ?? ''))), 'shortcut')) {
			return false;
		}
		foreach ($p as $k => $_) {
			if (is_string($k) && str_ends_with($k, '_values')) {
				return false;
			}
		}
		return true;
	}

	/** "Health Connect · Pixel 8 Phone": the word Phone ranks it like any phone source (a watch source wins per hour) */
	public static function source(?string $label): string {
		$l = self::clean((string)$label, 40);
		return 'Health Connect · ' . ($l === '' ? 'Android' : $l) . ' Phone';
	}

	private static function clean(string $s, int $max): string {
		return mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s)), 0, $max);
	}

	/** @return array{label:string,model:string,os:string,app:string} */
	public static function device(mixed $d): array {
		$d = is_array($d) ? $d : [];
		return ['label' => self::clean((string)($d['label'] ?? ''), 60), 'model' => self::clean((string)($d['model'] ?? ''), 60),
			'os' => self::clean((string)($d['os'] ?? ''), 40), 'app' => self::clean((string)($d['app'] ?? ''), 20)];
	}

	private static function fail(string $detail, string $code = 'invalid_payload'): never {
		throw new \InvalidArgumentException($code . '|' . $detail);
	}

	/**
	 * @return array{device:array,raw:list<array>,workouts:list<array>,rejected:int,items:int}
	 * @throws \InvalidArgumentException message "code|detail" (unsupported_version, invalid_payload, too_many_items)
	 */
	public static function normalize(array $p, \DateTimeZone $tz): array {
		if (!is_int($p['v'] ?? null) && !(is_string($p['v'] ?? null) && ctype_digit($p['v']))) {
			self::fail('v', 'unsupported_version');
		}
		if ((int)$p['v'] !== self::VERSION) {
			self::fail((string)$p['v'], 'unsupported_version');
		}
		foreach (['device', 'hourly', 'samples'] as $k) {
			if (array_key_exists($k, $p) && !is_array($p[$k])) {
				self::fail($k);
			}
		}
		if (array_key_exists('days', $p) && !is_array($p['days'])) {
			self::fail('days');
		}
		$device = self::device($p['device'] ?? []);
		$src = self::source($device['label']);
		$raw = [];
		$rejected = 0;
		$items = 0;

		foreach (self::HOURLY as $key => [$type, $unit, $max]) {
			$list = $p['hourly'][$key] ?? [];
			if (!is_array($list)) {
				self::fail('hourly.' . $key);
			}
			foreach ($list as $i => $b) {
				$items++;
				$t = is_array($b) ? Ingest::date($b['t'] ?? null, $tz) : null;
				$v = is_array($b) ? Ingest::number($b['v'] ?? null) : null;
				if ($t === null || $v === null || $v <= 0 || $v > $max) {
					$rejected++;
					continue;
				}
				$t = intdiv($t, 3600) * 3600; // a bucket belongs to its hour whatever minute the phone wrote
				$raw[] = ['type' => $type, 'value' => $v, 'unit' => $unit, 'start' => $t, 'end' => $t + 3599, 'source' => $src, 'upsert' => true];
			}
		}

		foreach ($p['days'] ?? [] as $i => $d) {
			$items++;
			$day = is_array($d) && is_string($d['day'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['day']) && checkdate((int)substr($d['day'], 5, 2), (int)substr($d['day'], 8, 2), (int)substr($d['day'], 0, 4)) ? $d['day'] : null;
			if ($day === null) {
				$rejected++;
				continue;
			}
			$noon = (new \DateTimeImmutable($day . ' 12:00:00', $tz))->getTimestamp();
			foreach (self::DAYFIELDS as $field => [$type, $unit]) {
				if (!array_key_exists($field, $d) || $d[$field] === null) {
					continue;
				}
				$v = Ingest::number($d[$field]);
				if ($v === null || $v <= 0) {
					$rejected++;
					continue;
				}
				$raw[] = ['type' => $type, 'value' => $v, 'unit' => $unit, 'start' => $noon, 'end' => $noon, 'source' => $src, 'upsert' => true];
			}
		}

		$s = $p['samples'] ?? [];
		foreach (['heartRate', 'spo2', 'sleep', 'bloodPressure', 'glucose', 'weight', 'workouts'] as $k) {
			if (array_key_exists($k, $s) && !is_array($s[$k])) {
				self::fail('samples.' . $k);
			}
		}
		foreach ($s['heartRate'] ?? [] as $x) {
			$items++;
			$t = is_array($x) ? Ingest::date($x['t'] ?? null, $tz) : null;
			$v = is_array($x) ? Ingest::number($x['bpm'] ?? null) : null;
			if ($t === null || $v === null || $v < 20 || $v > 250) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'heart_rate', 'value' => $v, 'unit' => 'bpm', 'start' => $t, 'end' => $t, 'source' => $src];
		}
		foreach ($s['spo2'] ?? [] as $x) {
			$items++;
			$t = is_array($x) ? Ingest::date($x['t'] ?? null, $tz) : null;
			$v = is_array($x) ? Ingest::number($x['percentage'] ?? null) : null;
			if ($t === null || $v === null || $v <= 0 || $v > 100) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'spo2', 'value' => $v, 'unit' => '%', 'start' => $t, 'end' => $t, 'source' => $src];
		}
		foreach ($s['sleep'] ?? [] as $x) {
			$items++;
			$a = is_array($x) ? Ingest::date($x['start'] ?? null, $tz) : null;
			$b = is_array($x) ? Ingest::date($x['end'] ?? null, $tz) : null;
			$stage = is_array($x) ? strtolower(trim((string)($x['stage'] ?? ''))) : '';
			if ($a === null || $b === null || $b <= $a) {
				$rejected++;
				continue;
			}
			if ($stage === 'unknown' || $stage === '') {
				continue; // like an unknown iPhone stage: not an error, not counted
			}
			if (!isset(self::STAGES[$stage])) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'sleep', 'value' => 'HKCategoryValueSleepAnalysis' . self::STAGES[$stage], 'unit' => '', 'start' => $a, 'end' => $b, 'source' => $src];
		}
		foreach ($s['bloodPressure'] ?? [] as $x) {
			$items++;
			$t = is_array($x) ? Ingest::date($x['t'] ?? null, $tz) : null;
			$sys = is_array($x) ? Ingest::number($x['sys'] ?? null) : null;
			$dia = is_array($x) ? Ingest::number($x['dia'] ?? null) : null;
			if ($t === null || $sys === null || $dia === null || $sys < 60 || $sys > 260 || $dia < 30 || $dia > 160) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'blood_pressure', 'systolic' => $sys, 'diastolic' => $dia, 'unit' => 'mmHg', 'start' => $t, 'end' => $t, 'source' => $src];
		}
		foreach ($s['glucose'] ?? [] as $x) {
			$items++;
			$t = is_array($x) ? Ingest::date($x['t'] ?? null, $tz) : null;
			$mg = is_array($x) ? Ingest::number($x['mgdl'] ?? null) : null;
			$mm = is_array($x) ? Ingest::number($x['mmol'] ?? null) : null;
			if ($t === null || ($mg === null && $mm === null)) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'blood_glucose', 'value' => $mg ?? $mm, 'unit' => $mg !== null ? 'mg/dL' : 'mmol/L', 'start' => $t, 'end' => $t, 'source' => $src, 'context' => (string)($x['meal'] ?? '')];
		}
		foreach ($s['weight'] ?? [] as $x) {
			$items++;
			$t = is_array($x) ? Ingest::date($x['t'] ?? null, $tz) : null;
			$kg = is_array($x) ? Ingest::number($x['kg'] ?? null) : null;
			if ($t === null || $kg === null || $kg <= 20 || $kg > 300) {
				$rejected++;
				continue;
			}
			$raw[] = ['type' => 'weight', 'value' => $kg, 'unit' => 'kg', 'start' => $t, 'end' => $t, 'source' => $src];
			$fat = Ingest::number($x['fatPct'] ?? null);
			if ($fat !== null && $fat > 0 && $fat < 80) {
				$raw[] = ['type' => 'body_fat', 'value' => $fat, 'unit' => '%', 'start' => $t, 'end' => $t, 'source' => $src];
			}
		}
		$workouts = [];
		foreach ($s['workouts'] ?? [] as $x) {
			$items++;
			$a = is_array($x) ? Ingest::date($x['start'] ?? null, $tz) : null;
			$b = is_array($x) ? Ingest::date($x['end'] ?? null, $tz) : null;
			if ($a === null || $b === null || $b <= $a || $b - $a > 24 * 3600) {
				$rejected++;
				continue;
			}
			$dist = Ingest::number($x['distanceM'] ?? null);
			$kcal = Ingest::number($x['kcal'] ?? null);
			$hr = Ingest::number($x['hrAvg'] ?? null);
			$workouts[] = ['activity' => Ingest::activity((string)($x['type'] ?? '')), 'source' => $src, 'start_ts' => $a, 'end_ts' => $b, 'duration_min' => round(($b - $a) / 60, 1),
				'distance_m' => $dist === null || $dist <= 0 ? null : round($dist), 'kcal' => $kcal === null || $kcal <= 0 ? null : round($kcal),
				'hr_avg' => $hr !== null && $hr >= 30 && $hr <= 230 ? round($hr) : null];
		}
		if ($items > self::MAX_ITEMS) {
			self::fail((string)$items, 'too_many_items');
		}
		return ['device' => $device, 'raw' => $raw, 'workouts' => $workouts, 'rejected' => $rejected, 'items' => $items];
	}

	/** freshness metric of a parsed sample type */
	public static function metricOf(string $type): string {
		return match ($type) {
			'bp_systolic', 'bp_diastolic' => 'blood_pressure',
			'blood_glucose' => 'glucose',
			default => $type,
		};
	}

	/**
	 * Newest data time per metric in what was just accepted, merged into the stored map.
	 *
	 * @param list<array{type:string,start:int,end:int}> $samples
	 * @param list<array{end_ts:int}> $workouts
	 * @param array<string,array{data:int,rcv:int}> $old
	 * @return array<string,array{data:int,rcv:int}>
	 */
	public static function freshness(array $samples, array $workouts, array $old, int $now): array {
		$new = [];
		foreach ($samples as $s) {
			$m = self::metricOf((string)$s['type']);
			$new[$m] = max($new[$m] ?? 0, (int)$s['end']);
		}
		foreach ($workouts as $w) {
			$new['workouts'] = max($new['workouts'] ?? 0, (int)$w['end_ts']);
		}
		foreach ($new as $m => $ts) {
			if (!isset($old[$m]) || $ts >= (int)$old[$m]['data']) {
				$old[$m] = ['data' => $ts, 'rcv' => $now];
			}
		}
		return $old;
	}

	/**
	 * Status for the "Android sync" panel. fresh: per metric the time of the newest data and how many hours ago it was.
	 *
	 * @param array<string,mixed> $m stored meta: seen, last, device, error {at,code,detail}, fresh, log
	 */
	public static function status(bool $tokenSet, array $m, int $now, int $staleHours): array {
		$last = (int)($m['last'] ?? 0) ?: null;
		$paired = $last !== null || (int)($m['seen'] ?? 0) > 0;
		$fresh = [];
		foreach (self::METRICS as $k) {
			$f = $m['fresh'][$k] ?? null;
			if ($f !== null) {
				$fresh[] = ['metric' => $k, 'dataAt' => (int)$f['data'], 'receivedAt' => (int)$f['rcv'], 'ageHours' => max(0, (int)floor(($now - (int)$f['data']) / 3600))];
			}
		}
		$stale = $paired && $tokenSet && $staleHours > 0 && ($last === null || $now - $last > $staleHours * 3600);
		$err = $m['error'] ?? null;
		return [
			'tokenSet' => $tokenSet, 'paired' => $paired, 'lastAt' => $last, 'device' => $m['device'] ?? null,
			'lastReceived' => $m['received'] ?? null, 'lastNew' => $m['new'] ?? null,
			'error' => is_array($err) && (int)$err["at"] >= (int)$last ? $err : null,
			'staleHours' => $staleHours, 'stale' => $stale, 'hoursSince' => $last === null ? null : (int)floor(($now - $last) / 3600),
			'fresh' => $fresh, 'log' => array_slice($m['log'] ?? [], 0, self::LOG_KEEP),
		];
	}

	/** a new log line first, at most LOG_KEEP kept */
	public static function pushLog(array $log, array $entry): array {
		array_unshift($log, $entry);
		return array_slice($log, 0, self::LOG_KEEP);
	}

	/** staleHours setting: 0 = off, else 6 .. 720 */
	public static function staleHours(mixed $v): ?int {
		if (!is_numeric($v) || (float)$v != (int)$v) {
			return null;
		}
		$n = (int)$v;
		return $n === 0 || ($n >= 6 && $n <= 720) ? $n : null;
	}

	/** the QR code / deep link the app scans */
	public static function pairUrl(string $server, string $token): string {
		return 'healthcheck://pair?server=' . rawurlencode(rtrim($server, '/')) . '&token=' . rawurlencode($token) . '&v=1';
	}
}
