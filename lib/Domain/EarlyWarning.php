<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Early Warning: notices when the body drifts away from the person's OWN normal, typically before it is felt. Pure, deterministic.
 * Never a diagnosis: the output says which measurements deviate from the own normal and in which direction.
 *
 * Per day and signal: z = direction × (value − median) / robust SD of the 28 days before that day (Insights::BASELINE_DAYS, the day
 * itself is not part of its baseline), robust SD = max(floor, 1.4826 × MAD), at least 14 values (Radar::robust). z is signed so that
 * a positive value always means "in the strain direction" (resting HR / respiration / temperature up, HRV / SpO2 / sleep / efficiency down).
 * A signal "deviates" when z >= zDev. A signal without enough baseline or without a value that day is skipped (no imputation).
 *
 * Sensitivity (zDev, nWatch, nAlert):
 *   low    2.0  2  4
 *   normal 1.5  2  3
 *   high   1.25 2  2
 * Day level: at least 2 usable signals, otherwise none. "alert" = at least nAlert signals deviating (and at least nAlert usable) on this day
 * AND on the day before; "watch" = at least nWatch deviating today (or the alert condition on one day only); else "calm".
 * So with fewer usable signals than nAlert the level can never exceed watch.
 * An episode is a run of alert days; alert days at most 3 days apart belong to the same episode (a notification is sent once per episode).
 */
final class EarlyWarning {
	public const SENSITIVITIES = ['low', 'normal', 'high'];
	/** sensitivity => [zDev, nWatch, nAlert] */
	public const RULES = ['low' => [2.0, 2, 3], 'normal' => [1.5, 2, 3], 'high' => [1.25, 2, 3]];
	public const MIN_USABLE = 2;
	public const EPISODE_GAP_DAYS = 3;
	/** signal => [direction (+1 = higher is strain), minimum SD, weight, unit]; resp and temp are used when the daily rows carry them */
	public const SIGNALS = [
		'rhr' => [1, 1.5, 0.25, 'bpm'],
		'hrv' => [-1, 4.0, 0.25, 'ms'],
		'resp' => [1, 0.6, 0.15, '/min'],
		'temp' => [1, 0.25, 0.15, '°C'],
		'spo2' => [-1, 0.005, 0.10, 'pct'],
		'sleep' => [-1, 30.0, 0.10, 'min'],
		'eff' => [-1, 0.02, 0.05, 'pct'],
	];
	private const Z_CAP = 4.0;

	public static function sensitivity(mixed $s): string {
		return is_string($s) && in_array($s, self::SENSITIVITIES, true) ? $s : 'normal';
	}

	/** the value of a signal in a daily row, null when missing or implausible */
	public static function value(array $row, string $key): ?float {
		$num = static fn ($v) => $v === null || $v === '' || !is_numeric($v) ? null : (float)$v;
		switch ($key) {
			case 'rhr': return $num($row['resting_hr'] ?? null);
			case 'hrv': return $num($row['hrv'] ?? null);
			case 'resp': return $num($row['resp_rate'] ?? null);
			case 'temp': return $num($row['wrist_temp'] ?? null);
			case 'spo2': return $num($row['spo2_avg'] ?? null);
			case 'sleep':
				$v = $num($row['sleep_total'] ?? null);
				return $v !== null && $v >= 120 ? $v : null;
			case 'eff':
				$a = $num($row['sleep_total'] ?? null);
				$b = $num($row['sleep_inbed'] ?? null);
				return $a !== null && $b !== null && $a >= 120 && $b >= $a ? $a / $b : null;
		}
		return null;
	}

	/** @param array<int,array> $byIdx day number => row @return array{usable:array,missing:array} usable signals of one day */
	private static function evalDay(array $byIdx, int $day, float $zDev): array {
		$usable = [];
		$missing = [];
		foreach (self::SIGNALS as $k => [$dir, $floor]) {
			$row = $byIdx[$day] ?? null;
			$v = $row === null ? null : self::value($row, $k);
			$hist = [];
			for ($i = Insights::BASELINE_DAYS; $i >= 1; $i--) {
				$x = isset($byIdx[$day - $i]) ? self::value($byIdx[$day - $i], $k) : null;
				if ($x !== null) {
					$hist[] = $x;
				}
			}
			if ($v === null) {
				$missing[$k] = $hist === [] ? 'no_data' : 'no_value';
				continue;
			}
			$rb = Radar::robust($hist, $floor);
			if ($rb === null) {
				$missing[$k] = 'few_baseline';
				continue;
			}
			$z = max(-self::Z_CAP, min(self::Z_CAP, $dir * ($v - $rb[0]) / $rb[1]));
			$usable[$k] = ['key' => $k, 'value' => $v, 'median' => $rb[0], 'sd' => $rb[1], 'z' => round($z, 2), 'dev' => $z >= $zDev, 'dir' => $dir, 'n' => count($hist)];
		}
		return ['usable' => $usable, 'missing' => $missing];
	}

	private static function score(array $usable): ?float {
		$sum = 0.0;
		$w = 0.0;
		foreach ($usable as $k => $s) {
			$sum += self::SIGNALS[$k][2] * max(0.0, $s['z']);
			$w += self::SIGNALS[$k][2];
		}
		return $w > 0 ? round($sum / $w, 2) : null;
	}

	/**
	 * One entry per day from $from to $end: level, score and (key "_ev") the evaluated signals of that day.
	 * @param array<int,array> $byIdx day number => row
	 * @return array<string,array>
	 */
	private static function buildSeries(array $byIdx, string $from, string $end, float $zDev, int $nWatch, int $nAlert): array {
		$series = [];
		$prevAlertCand = false;
		for ($d = $from; $d <= $end; $d = Insights::addDays($d, 1)) {
			$i = Radar::idx($d);
			$ev = self::evalDay($byIdx, $i, $zDev);
			$u = $ev['usable'];
			$n = count($u);
			$count = count(array_filter($u, fn ($s) => $s['dev']));
			if ($n < self::MIN_USABLE) {
				$series[$d] = ['day' => $d, 'level' => 'none', 'score' => null, 'count' => 0, 'usable' => $n, '_ev' => $ev];
				$prevAlertCand = false;
				continue;
			}
			$cand = $n >= $nAlert && $count >= $nAlert;
			$level = $cand && $prevAlertCand ? 'alert' : ($count >= $nWatch || $cand ? 'watch' : 'calm');
			$prevAlertCand = $cand;
			$series[$d] = ['day' => $d, 'level' => $level, 'score' => self::score($u), 'count' => $count, 'usable' => $n, '_ev' => $ev];
		}
		return $series;
	}

	/**
	 * Day by day replay data: for each of the last $days days the level, the score and, per signal, the z-score against the own normal (positive =
	 * away from normal in the direction that signals strain), the value and the median. Same rules as compute(), so a replay never disagrees with the alerts.
	 *
	 * @param list<array> $rows daily rows sorted ascending
	 * @return list<array{day:string,level:string,score:?float,count:int,signals:array<string,array>}>
	 */
	public static function frames(array $rows, ?string $end = null, string $sensitivity = 'normal', int $days = 90): array {
		if ($rows === []) {
			return [];
		}
		[$zDev, $nWatch, $nAlert] = self::RULES[self::sensitivity($sensitivity)];
		$end ??= $rows[count($rows) - 1]['day'];
		$byIdx = [];
		foreach ($rows as $r) {
			if ($r['day'] <= $end) {
				$byIdx[Radar::idx($r['day'])] = $r;
			}
		}
		$from = max($rows[0]['day'], Insights::addDays($end, -(max(1, $days) - 1)));
		$out = [];
		foreach (self::buildSeries($byIdx, $from, $end, $zDev, $nWatch, $nAlert) as $p) {
			$sig = [];
			foreach ($p['_ev']['usable'] as $k => $u) {
				$sig[$k] = ['z' => $u['z'], 'value' => round($u['value'], 3), 'median' => round($u['median'], 3), 'dev' => $u['dev']];
			}
			$out[] = ['day' => $p['day'], 'level' => $p['level'], 'score' => $p['score'], 'count' => $p['count'], 'signals' => $sig];
		}
		return $out;
	}

	/**
	 * @param list<array> $rows daily rows sorted ascending (Aggregator columns, optional resp_rate / wrist_temp)
	 * @return array|null null without any row
	 */
	public static function compute(array $rows, ?string $end = null, string $sensitivity = 'normal', int $days = 30, int $historyDays = 180): ?array {
		if ($rows === []) {
			return null;
		}
		$sens = self::sensitivity($sensitivity);
		[$zDev, $nWatch, $nAlert] = self::RULES[$sens];
		$end ??= $rows[count($rows) - 1]['day'];
		$byIdx = [];
		foreach ($rows as $r) {
			if ($r['day'] <= $end) {
				$byIdx[Radar::idx($r['day'])] = $r;
			}
		}
		$span = max($days, $historyDays);
		$from = max($rows[0]['day'], Insights::addDays($end, -($span - 1)));
		$series = self::buildSeries($byIdx, $from, $end, $zDev, $nWatch, $nAlert);
		// the current state: the newest scored day of the last 3 days
		$cur = null;
		foreach (array_reverse($series) as $p) {
			if ($p['day'] < Insights::addDays($end, -2)) {
				break;
			}
			if ($p['level'] !== 'none') {
				$cur = $p;
				break;
			}
		}
		// episodes: alert days at most EPISODE_GAP_DAYS apart
		$episodes = [];
		$run = null;
		foreach ($series as $d => $p) {
			if ($p['level'] !== 'alert') {
				continue;
			}
			if ($run !== null && Radar::idx($d) - Radar::idx($run['to']) <= self::EPISODE_GAP_DAYS) {
				$run['to'] = $d;
				$run['peak'] = max($run['peak'], (float)$p['score']);
			} else {
				if ($run !== null) {
					$episodes[] = $run;
				}
				$run = ['from' => $d, 'to' => $d, 'peak' => (float)$p['score']];
			}
		}
		if ($run !== null) {
			$episodes[] = $run;
		}
		$signals = [];
		$missing = [];
		$contrib = [];
		$streak = 0;
		$episodeStart = null;
		if ($cur !== null) {
			foreach ($cur['_ev']['usable'] as $k => $s) {
				$recent = [];
				for ($i = 6; $i >= 0; $i--) {
					$row = $byIdx[Radar::idx($cur['day']) - $i] ?? null;
					$recent[] = $row === null ? null : self::value($row, $k);
				}
				$signals[] = $s + ['unit' => self::SIGNALS[$k][3], 'recent' => $recent];
				if ($s['z'] >= 1.0) {
					$contrib[] = ['key' => $k, 'z' => $s['z'], 'value' => $s['value'], 'median' => $s['median'], 'dir' => $s['dir'], 'dev' => $s['dev']];
				}
			}
			usort($contrib, fn ($a, $b) => $b['z'] <=> $a['z']);
			foreach ($cur['_ev']['missing'] as $k => $why) {
				if ($why !== 'no_data') {
					$missing[] = ['key' => $k, 'reason' => $why];
				}
			}
			for ($d = $cur['day']; isset($series[$d]) && !in_array($series[$d]['level'], ['calm', 'none'], true); $d = Insights::addDays($d, -1)) {
				$streak++;
			}
			if ($cur['level'] === 'alert' && $episodes !== []) {
				$episodeStart = $episodes[count($episodes) - 1]['from'];
			}
		}
		$recentDays = [];
		foreach (array_slice($series, -$days, null, true) as $p) {
			unset($p['_ev']);
			$recentDays[] = $p;
		}
		return [
			'level' => $cur === null ? 'none' : $cur['level'],
			'day' => $cur['day'] ?? null,
			'score' => $cur['score'] ?? null,
			'count' => $cur['count'] ?? 0,
			'usable' => $cur['usable'] ?? 0,
			'streak' => $streak,
			'sensitivity' => $sens,
			'rules' => ['zDev' => $zDev, 'nWatch' => $nWatch, 'nAlert' => $nAlert, 'consecutive' => 2, 'baselineDays' => Insights::BASELINE_DAYS, 'minBaseline' => 14],
			'signals' => $signals,
			'missing' => $missing,
			'contributors' => $contrib,
			'days' => $recentDays,
			'episodes' => ['count' => count($episodes), 'last' => $episodes === [] ? null : $episodes[count($episodes) - 1]['from'], 'days' => $historyDays,
				'list' => array_slice($episodes, -5)],
			'episodeStart' => $episodeStart,
		];
	}

	/** compact version for the webhook: aggregates only */
	public static function summary(?array $w): ?array {
		if ($w === null) {
			return null;
		}
		return ['level' => $w['level'], 'day' => $w['day'], 'score' => $w['score'],
			'deviating' => array_values(array_map(fn ($c) => $c['key'], array_filter($w['contributors'], fn ($c) => $c['dev']))),
			'streak' => $w['streak'], 'sensitivity' => $w['sensitivity'], 'episode_start' => $w['episodeStart']];
	}
}
