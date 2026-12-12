<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\EarlyWarning as W;
use OCA\HealthCheck\Domain\Replay;
use OCA\HealthCheck\Tests\TestCase;

class ReplayTest extends TestCase {
	private const SICK = ['rhr' => 3.0, 'hrv' => -3.0, 'sleep' => -2.5, 'spo2' => -2.5, 'eff' => -2.5];

	private function rows(): array {
		return (new EwSim(21))->rows(130, '2026-01-01', ['sick' => ['from' => 100, 'days' => 5, 'shift' => self::SICK]]);
	}

	public function testClampDays(): void {
		$this->assertSame(90, Replay::clampDays(null));
		$this->assertSame(90, Replay::clampDays('abc'));
		$this->assertSame(14, Replay::clampDays(3));
		$this->assertSame(365, Replay::clampDays(9999));
		$this->assertSame(60, Replay::clampDays('60'));
	}

	public function testEmptyAndShape(): void {
		$r = Replay::build([], [], null, 'normal', 30);
		$this->assertSame([], $r['days']);
		$this->assertSame([], $r['moments']);
		$this->assertNull($r['from']);
		$res = Replay::build($this->rows(), [], null, 'normal', 60);
		$this->assertSame(60, count($res['days']));
		$this->assertSame($res['days'][0]['day'], $res['from']);
		$this->assertSame($res['days'][59]['day'], $res['to']);
		$this->assertSame(60, $res['summary']['days']);
		$this->assertSame(60, $res['summary']['calm'] + $res['summary']['watch'] + $res['summary']['alert'] + $res['summary']['none']);
	}

	public function testSameLevelsAsEarlyWarning(): void {
		$rows = $this->rows();
		$res = Replay::build($rows, [], null, 'normal', 60);
		$w = W::compute($rows, null, 'normal', 60, 60);
		$this->assertSame(array_column($w['days'], 'level', 'day'), array_column($res['days'], 'level', 'day'), 'a replay never disagrees with the alerts');
	}

	public function testSickEpisodeIsAMoment(): void {
		$res = Replay::build($this->rows(), [], null, 'normal', 60);
		$kinds = array_column($res['moments'], 'day', 'kind');
		$this->assertTrue(isset($kinds['alert']), 'the alert run is a moment');
		$this->assertTrue($kinds['alert'] >= '2026-04-10' && $kinds['alert'] <= '2026-04-16', 'alert moment inside the episode, got ' . ($kinds['alert'] ?? '-'));
		$this->assertTrue(isset($kinds['strain']));
		$this->assertTrue(isset($kinds['recovery']) && isset($kinds['sleep']));
		$d = null;
		foreach ($res['days'] as $x) {
			if ($x['day'] === $kinds['alert']) {
				$d = $x;
			}
		}
		$this->assertTrue($d !== null && count($d['signals']) >= 3, 'the day carries its signals');
		$this->assertTrue(isset($d['signals']['rhr']['z'], $d['signals']['rhr']['value'], $d['signals']['rhr']['median']));
	}

	public function testWorkoutsAndRings(): void {
		$rows = $this->rows();
		$day = $rows[110]['day'];
		$wk = [['day' => $day, 'activity' => 'Running', 'duration_min' => 47.4], ['day' => $day, 'activity' => 'Yoga', 'duration_min' => 20.0], ['day' => '1999-01-01', 'activity' => 'Old', 'duration_min' => 99]];
		$res = Replay::build($rows, $wk, null, 'normal', 60);
		$hit = array_values(array_filter($res['days'], fn ($d) => $d['day'] === $day))[0];
		$this->assertSame([['Running', 47], ['Yoga', 20]], $hit['workouts'], 'sorted by length, rounded');
		$this->assertTrue(is_array($hit['rings']) && count($hit['rings']) === 3);
		$m = array_column($res['moments'], 'day', 'kind');
		$this->assertSame($day, $m['workout']);
		foreach ($res['days'] as $d) {
			$this->assertTrue($d['day'] !== '1999-01-01');
		}
	}

	public function testNoStrainMomentWhenCalm(): void {
		$days = [['day' => '2026-01-01', 'level' => 'calm', 'score' => 0.2, 'count' => 0, 'signals' => [], 'rings' => [70, 80, 60]]];
		$kinds = array_column(Replay::moments($days), 'kind');
		$this->assertTrue(!in_array('strain', $kinds, true), 'a calm day is not a strain moment');
		$this->assertTrue(in_array('recovery', $kinds, true));
	}

	public function testStaleOrShortDataDoesNotCrash(): void {
		$res = Replay::build(array_slice($this->rows(), 0, 5), [], null, 'high', 30);
		$this->assertTrue(count($res['days']) <= 5);
		$res = Replay::build(array_slice($this->rows(), 0, 1), [], null, 'low', 365);
		$this->assertTrue(is_array($res['days']));
	}
}
