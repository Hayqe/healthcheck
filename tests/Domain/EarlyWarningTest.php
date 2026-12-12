<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\EarlyWarning as W;
use OCA\HealthCheck\Domain\EarlyWarningMessages;
use OCA\HealthCheck\Domain\QuietHours;
use OCA\HealthCheck\Tests\TestCase;

class EarlyWarningTest extends TestCase {
	/** raw shifts in units of the own SD (hrv/spo2/sleep/eff negative = strain) */
	private const SICK = ['rhr' => 3.0, 'hrv' => -3.0, 'sleep' => -2.5, 'spo2' => -2.5, 'eff' => -2.5];

	private function levels(array $res): array {
		return array_column($res['days'], 'level', 'day');
	}

	public function testSickEpisodeTriggers(): void {
		$rows = (new EwSim(11))->rows(100, '2026-01-01', ['sick' => ['from' => 80, 'days' => 5, 'shift' => self::SICK]]);
		$res = W::compute($rows, null, 'normal', 60, 60);
		$lv = $this->levels($res);
		$this->assertTrue(in_array('alert', $lv, true), 'an alert during the episode');
		$first = array_search('alert', $lv, true);
		$this->assertTrue($first >= '2026-03-22' && $first <= '2026-03-26', 'alert starts within the episode, got ' . $first);
		$this->assertTrue($res['episodes']['count'] >= 1);
		$at = W::compute($rows, $first, 'normal');
		$this->assertSame('alert', $at['level']);
		$this->assertTrue(count($at['contributors']) >= 3, 'what contributed is listed');
		$this->assertSame($first, $at['episodeStart']);
	}

	public function testTemperatureAndRespirationCountWhenPresent(): void {
		$sick = ['rhr' => 2.5, 'hrv' => -2.5, 'temp' => 5.0, 'resp' => 3.0];
		$rows = (new EwSim(12))->rows(100, '2026-01-01', ['with' => ['resp', 'temp'], 'sick' => ['from' => 80, 'days' => 5, 'shift' => $sick]]);
		$res = W::compute($rows, '2026-03-23', 'normal');
		$keys = array_column($res['signals'], 'key');
		$this->assertTrue(in_array('temp', $keys, true) && in_array('resp', $keys, true));
		$this->assertSame('alert', $res['level']);
		$dev = array_column(array_filter($res['signals'], fn ($s) => $s['dev']), 'key');
		$this->assertTrue(in_array('temp', $dev, true), 'temperature up deviates');
	}

	public function testFalsePositiveRateOfNormalVariation(): void {
		$runs = 150;
		$withAlert = 0;
		$watchDays = 0;
		$days = 0;
		for ($i = 0; $i < $runs; $i++) {
			$res = W::compute((new EwSim(1000 + $i))->rows(118), null, 'normal', 90, 90);
			$withAlert += $res['episodes']['count'] > 0 ? 1 : 0;
			$watchDays += count(array_filter($res['days'], fn ($d) => $d['level'] === 'watch'));
			$days += 90;
		}
		// measured over 1000 runs: ~5 % of 90-day periods contain an alert, ~7 % of the days are "watch" (docs/EARLY-WARNING.md)
		$this->assertTrue($withAlert / $runs <= 0.12, 'alert rate ' . round(100 * $withAlert / $runs, 1) . ' %');
		$this->assertTrue($watchDays / $days <= 0.12, 'watch days ' . round(100 * $watchDays / $days, 1) . ' %');
		$low = 0;
		for ($i = 0; $i < 60; $i++) {
			$low += W::compute((new EwSim(1000 + $i))->rows(118), null, 'low', 90, 90)['episodes']['count'];
		}
		$this->assertSame(0, $low, 'low sensitivity: no false alert in 60 runs');
	}

	public function testSingleOutlierAndOneDayAreNotAnAlert(): void {
		$rows = (new EwSim(21))->rows(80);
		$rows[79]['resting_hr'] = 85.0; // one wild value
		$res = W::compute($rows, null, 'normal');
		$this->assertTrue($res['level'] !== 'alert');
		// three signals for ONE day only: watch, not alert
		$rows = (new EwSim(22))->rows(80, '2026-01-01', ['sick' => ['from' => 79, 'days' => 1, 'shift' => ['rhr' => 4, 'hrv' => -4, 'sleep' => -4, 'spo2' => -4, 'eff' => -4]]]);
		$res = W::compute($rows, null, 'normal');
		$this->assertSame('watch', $res['level']);
	}

	public function testGracefulWithMissingSignals(): void {
		// only resting HR and HRV exist: at most "watch", never an alert (nAlert = 3), no errors
		$rows = (new EwSim(31))->rows(100, '2026-01-01', ['without' => ['spo2', 'sleep', 'eff'], 'sick' => ['from' => 93, 'days' => 7, 'shift' => ['rhr' => 4, 'hrv' => -4]]]);
		$res = W::compute($rows, null, 'normal');
		$this->assertSame(2, $res['usable']);
		$this->assertSame('watch', $res['level']);
		// one signal only: no level
		$one = (new EwSim(32))->rows(100, '2026-01-01', ['without' => ['hrv', 'spo2', 'sleep', 'eff']]);
		$this->assertSame('none', W::compute($one, null, 'normal')['level']);
		// a few days of data: no baseline -> none, no exception
		$this->assertSame('none', W::compute(array_slice((new EwSim(33))->rows(10), 0), null, 'normal')['level']);
		$this->assertNull(W::compute([]));
		// rows with only null values
		$nulls = [];
		for ($i = 0; $i < 40; $i++) {
			$nulls[] = ['day' => date('Y-m-d', 1767225600 + $i * 86400), 'resting_hr' => null, 'hrv' => null];
		}
		$this->assertSame('none', W::compute($nulls)['level']);
		// the signals that exist are reported, the others are not invented
		$res = W::compute((new EwSim(34))->rows(100), null, 'normal');
		$this->assertSame(['rhr', 'hrv', 'spo2', 'sleep', 'eff'], array_column($res['signals'], 'key'));
	}

	public function testSensitivityOrdering(): void {
		$rows = (new EwSim(41))->rows(100, '2026-01-01', ['sick' => ['from' => 80, 'days' => 5, 'shift' => ['rhr' => 2.0, 'hrv' => -2.0, 'sleep' => -1.4, 'spo2' => -1.3, 'eff' => -1.3]]]);
		$rank = ['none' => 0, 'calm' => 1, 'watch' => 2, 'alert' => 3];
		$best = [];
		foreach (W::SENSITIVITIES as $s) {
			$best[$s] = max(array_map(fn ($d) => $rank[$d['level']], W::compute($rows, null, $s, 100, 100)['days']));
		}
		$this->assertTrue($best['low'] <= $best['normal'] && $best['normal'] <= $best['high'], json_encode($best));
		$this->assertSame('normal', W::sensitivity('bogus'));
		$this->assertSame('high', W::sensitivity('high'));
	}

	public function testBaselineIsRobustAndExcludesToday(): void {
		$rows = [];
		for ($i = 0; $i < 40; $i++) {
			$rows[] = ['day' => date('Y-m-d', 1767225600 + $i * 86400), 'resting_hr' => 55.0 + ($i % 3) * 0.5, 'hrv' => 50.0 - ($i % 3), 'spo2_avg' => 0.96, 'sleep_total' => 430, 'sleep_inbed' => 480];
		}
		$rows[10]['resting_hr'] = 120.0; // outlier inside the baseline does not move the median
		$rows[39]['resting_hr'] = 62.0;
		$res = W::compute($rows, null, 'normal');
		$rhr = array_values(array_filter($res['signals'], fn ($s) => $s['key'] === 'rhr'))[0];
		$this->assertTrue($rhr['median'] >= 55.0 && $rhr['median'] <= 56.0, 'median ' . $rhr['median']);
		$this->assertTrue($rhr['dev'] && $rhr['z'] > 1.5);
		$this->assertSame(28, $rhr['n']);
		$this->assertSame(7, count($rhr['recent']));
	}

	public function testEpisodesMergeAndNotifyOncePerEpisode(): void {
		$sick = ['from' => 60, 'days' => 6, 'shift' => self::SICK];
		$rows = (new EwSim(51))->rows(100, '2026-01-01', ['sick' => $sick]);
		$a = W::compute($rows, '2026-03-05', 'normal');
		$b = W::compute($rows, '2026-03-06', 'normal');
		if ($a['level'] === 'alert' && $b['level'] === 'alert') {
			$this->assertSame($a['episodeStart'], $b['episodeStart'], 'same episode on consecutive alert days (one notification)');
		}
		$day = array_search('alert', $this->levels(W::compute($rows, '2026-03-12', 'normal', 60, 60)), true);
		$this->assertTrue($day !== false);
	}

	public function testQuietHours(): void {
		$at = fn (string $t) => new \DateTimeImmutable('2026-12-10 ' . $t, new \DateTimeZone('Europe/Berlin'));
		$this->assertTrue(QuietHours::isQuiet($at('23:30'), '22:00', '08:00'));
		$this->assertTrue(QuietHours::isQuiet($at('03:00'), '22:00', '08:00'));
		$this->assertFalse(QuietHours::isQuiet($at('08:00'), '22:00', '08:00'));
		$this->assertFalse(QuietHours::isQuiet($at('12:00'), '22:00', '08:00'));
		$this->assertTrue(QuietHours::isQuiet($at('13:00'), '12:00', '14:00'), 'window inside one day');
		$this->assertFalse(QuietHours::isQuiet($at('03:00'), '08:00', '08:00'), 'equal times: no quiet hours');
		$this->assertFalse(QuietHours::isQuiet($at('03:00'), 'x', '08:00'));
		$this->assertSame('07:05', QuietHours::clean('7:05'));
		$this->assertNull(QuietHours::clean('25:00'));
		$this->assertNull(QuietHours::clean(5));
	}

	public function testMessagesAllLanguagesNoDiagnosis(): void {
		foreach (['de', 'en', 'it', 'es'] as $l) {
			$n = EarlyWarningMessages::notification('early_warning', ['signals' => 'rhr,hrv,bogus'], $l);
			$this->assertTrue($n !== null && $n[0] !== '' && !str_contains($n[1], '{'), $l);
			$this->assertTrue(!str_contains($n[1], 'bogus'));
		}
		$this->assertSame('Frühwarnung: dein Körper weicht von deinem Normalwert ab', EarlyWarningMessages::notification('early_warning', [], 'de')[0]);
		$this->assertNull(EarlyWarningMessages::notification('other', [], 'en'));
		$this->assertTrue(str_contains(EarlyWarningMessages::notification('early_warning', ['signals' => 'rhr'], 'es')[1], 'frecuencia cardíaca en reposo'));
	}

	public function testRoutesAreUserScoped(): void {
		$routes = (include __DIR__ . '/../../appinfo/routes.php')['routes'];
		$src = (string)file_get_contents(__DIR__ . '/../../lib/Controller/WarnController.php');
		$n = 0;
		foreach ($routes as $r) {
			if (!str_starts_with($r['name'], 'warn#')) {
				continue;
			}
			$n++;
			$m = substr($r['name'], 5);
			$this->assertTrue((bool)preg_match('/#\[NoAdminRequired\]\s+public function ' . $m . '\(([^)]*)\)/', $src, $x), 'NoAdminRequired + method ' . $m);
			$this->assertTrue(!preg_match('/uid|user/i', $x[1]), 'no user id parameter in ' . $m);
			$this->assertTrue(!str_contains($r['url'], '{'), 'no id in the url');
		}
		$this->assertSame(3, $n, 'get, replay and settings');
		$this->assertTrue(!preg_match('/getParam\(.uid|getParams\(\)\[.uid/', $src));
		$this->assertTrue(str_contains($src, '$this->session->getUser()'));
	}
}
