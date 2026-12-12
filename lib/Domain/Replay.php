<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * "Time machine": the last weeks or months as a film. For every day the state of the body against the own normal (the same rules and the same
 * z-scores as Early Warning), the three ring scores, a few headline numbers and the workouts, plus the "moments" worth jumping to.
 * Pure functions on the daily rows; nothing here leaves the server except aggregates.
 */
final class Replay {
	public const MIN_DAYS = 14;
	public const MAX_DAYS = 365;

	public static function clampDays(mixed $d): int {
		$n = is_numeric($d) ? (int)$d : 90;
		return max(self::MIN_DAYS, min(self::MAX_DAYS, $n));
	}

	/**
	 * @param list<array> $rows daily rows sorted ascending
	 * @param list<array> $workouts workout rows (day, activity, duration_min)
	 * @return array{days:list<array>,moments:array,summary:array,from:?string,to:?string,zDev:float}
	 */
	public static function build(array $rows, array $workouts, ?string $end = null, string $sensitivity = 'normal', int $days = 90): array {
		$days = self::clampDays($days);
		$frames = EarlyWarning::frames($rows, $end, $sensitivity, $days);
		if ($frames === []) {
			return ['days' => [], 'moments' => [], 'summary' => self::summary([]), 'from' => null, 'to' => null, 'zDev' => EarlyWarning::RULES[EarlyWarning::sensitivity($sensitivity)][0]];
		}
		$byDay = [];
		foreach ($rows as $r) {
			$byDay[$r['day']] = $r;
		}
		$wk = [];
		foreach ($workouts as $w) {
			$wk[$w['day']][] = [(string)$w['activity'], (int)round((float)$w['duration_min'])];
		}
		$out = [];
		foreach ($frames as $f) {
			$row = $byDay[$f['day']] ?? null;
			$rings = null;
			$nums = null;
			if ($row !== null) {
				$base = Insights::baselineRows($rows, $f['day']);
				$rings = [
					Insights::sleepScore($row)['score'] ?? null,
					Insights::recoveryScore($row, $base)['score'] ?? null,
					Insights::movementScore($row)['score'] ?? null,
				];
				$nums = [
					'sleep' => self::int($row['sleep_total'] ?? null),
					'steps' => self::int($row['steps'] ?? null),
					'rhr' => self::num($row['resting_hr'] ?? null, 0),
					'hrv' => self::num($row['hrv'] ?? null, 0),
				];
			}
			$day = ['day' => $f['day'], 'level' => $f['level'], 'score' => $f['score'], 'count' => $f['count'], 'signals' => $f['signals'], 'rings' => $rings, 'nums' => $nums];
			if (isset($wk[$f['day']])) {
				$list = $wk[$f['day']];
				usort($list, fn ($a, $b) => $b[1] <=> $a[1]);
				$day['workouts'] = array_slice($list, 0, 4);
			}
			$out[] = $day;
		}
		return [
			'days' => $out,
			'moments' => self::moments($out),
			'summary' => self::summary($out),
			'from' => $out[0]['day'],
			'to' => $out[count($out) - 1]['day'],
			'zDev' => EarlyWarning::RULES[EarlyWarning::sensitivity($sensitivity)][0],
		];
	}

	private static function int(mixed $v): ?int {
		return $v === null || $v === '' || !is_numeric($v) ? null : (int)round((float)$v);
	}

	private static function num(mixed $v, int $d): ?float {
		return $v === null || $v === '' || !is_numeric($v) ? null : round((float)$v, $d);
	}

	/** how many days at each level, and how many days carry data */
	public static function summary(array $days): array {
		$n = ['calm' => 0, 'watch' => 0, 'alert' => 0, 'none' => 0];
		foreach ($days as $d) {
			$n[$d['level']] = ($n[$d['level']] ?? 0) + 1;
		}
		return ['calm' => $n['calm'], 'watch' => $n['watch'], 'alert' => $n['alert'], 'none' => $n['none'], 'days' => count($days)];
	}

	/**
	 * Days worth jumping to. Each moment: kind + day (+ value). Kinds: strain (the day furthest from the own normal), recovery (best recovery ring),
	 * sleep (best sleep ring), workout (longest session), alert (first day of the longest alert run).
	 *
	 * @param list<array> $days
	 * @return list<array{kind:string,day:string,value:?float}>
	 */
	public static function moments(array $days): array {
		$best = [];
		$consider = function (string $kind, string $day, ?float $v) use (&$best): void {
			if ($v === null) {
				return;
			}
			if (!isset($best[$kind]) || $v > $best[$kind]['value']) {
				$best[$kind] = ['kind' => $kind, 'day' => $day, 'value' => $v];
			}
		};
		$run = null;
		$longest = null;
		foreach ($days as $d) {
			if ($d['score'] !== null && $d['count'] >= 1) {
				$consider('strain', $d['day'], (float)$d['score']);
			}
			if (($d['rings'][1] ?? null) !== null) {
				$consider('recovery', $d['day'], (float)$d['rings'][1]);
			}
			if (($d['rings'][0] ?? null) !== null) {
				$consider('sleep', $d['day'], (float)$d['rings'][0]);
			}
			foreach ($d['workouts'] ?? [] as $w) {
				$consider('workout', $d['day'], (float)$w[1]);
			}
			if ($d['level'] === 'alert') {
				$run = $run === null ? ['from' => $d['day'], 'n' => 1] : ['from' => $run['from'], 'n' => $run['n'] + 1];
				if ($longest === null || $run['n'] > $longest['n']) {
					$longest = $run;
				}
			} else {
				$run = null;
			}
		}
		if ($longest !== null) {
			$best['alert'] = ['kind' => 'alert', 'day' => $longest['from'], 'value' => (float)$longest['n']];
		}
		// a "strain" moment only if the day really was away from normal
		if (isset($best['strain']) && $best['strain']['value'] < 0.5) {
			unset($best['strain']);
		}
		$order = ['alert', 'strain', 'recovery', 'sleep', 'workout'];
		$out = [];
		foreach ($order as $k) {
			if (isset($best[$k])) {
				$out[] = $best[$k];
			}
		}
		return $out;
	}
}
