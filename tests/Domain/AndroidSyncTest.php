<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Aggregator;
use OCA\HealthCheck\Domain\AndroidSync;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Tests\TestCase;

class AndroidSyncTest extends TestCase {
	private function tz(): \DateTimeZone {
		return new \DateTimeZone('Europe/Berlin');
	}

	private function fixture(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../fixtures/android-push-v1.json'), true);
	}

	/** what IngestService does with a payload, without the database */
	private function aggregate(array $payload, ?Aggregator $a = null): array {
		$n = AndroidSync::normalize($payload, $this->tz());
		$p = Ingest::parse(['samples' => $n['raw']], $this->tz());
		$a ??= new Aggregator('Europe/Berlin');
		$seen = [];
		foreach ($p['samples'] as $s) {
			$s['hash'] = Ingest::hash($s);
			$seen[$s['hash']] = $s; // like insertRaw: the same hash is one sample (the later value wins for upsert samples)
		}
		foreach ($seen as $s) {
			$a->record($s['type'] === 'sleep' ? $s['hk'] : $s['hk'], $s['source'], $s['unit'], Ingest::appleDate($s['start'], $this->tz()), Ingest::appleDate($s['end'], $this->tz()), $s['value'], $s['context'] ?? null);
		}
		return [$a->days(), $n, $p];
	}

	public function testFixtureBecomesOneDayRow(): void {
		[$days, $n, $p] = $this->aggregate($this->fixture());
		$d = $days['2026-12-01'];
		$this->assertSame(2312, $d['steps']);
		$this->assertSame(641, (int)round($d['distance_m']));
		$this->assertSame(2, $d['flights']);
		$this->assertSame(54.0, (float)$d['resting_hr']);
		$this->assertSame(42, (int)round($d['hrv']));
		$this->assertSame(0.962, round($d['spo2_avg'], 3));
		$this->assertSame(0.95, round($d['spo2_min'], 3));
		$this->assertSame(78.2, round((float)$d['weight'], 1));
		$this->assertSame(61, $d['hr_min'] === null ? 0 : $d['hr_min']);
		$this->assertSame(75, $d['hr_max']);
		// deep 55, rem 30, core 55, awake 5 => asleep 140
		$this->assertSame(140, $d['sleep_total']);
		$this->assertSame(55, $d['sleep_deep']);
		$this->assertSame('Health Connect · Pixel 8 Phone', $p['samples'][0]['source']);
		$this->assertSame(1, count($n['workouts']));
		$this->assertSame('Running', $n['workouts'][0]['activity']);
		$this->assertSame(148.0, $n['workouts'][0]['hr_avg']);
		// bad day, zero bucket, absurd bucket, heart rate 5: counted as rejected
		$this->assertSame(1 + 1 + 1 + 1, $n['rejected']);
	}

	public function testLegacyDaysSpo2StillAggregates(): void {
		$payload = ['v' => 1, 'days' => [['day' => '2026-12-01', 'spo2' => 96.2]]];
		[$days] = $this->aggregate($payload);
		$this->assertSame(0.962, round($days['2026-12-01']['spo2_avg'], 3));
		$this->assertSame(0.962, round($days['2026-12-01']['spo2_min'], 3));
	}

	public function testResendIsIdempotentAndHourReplacesValue(): void {
		$f = $this->fixture();
		[$d1] = $this->aggregate($f);
		[$d2] = $this->aggregate($f);
		$this->assertSame($d1['2026-12-01']['steps'], $d2['2026-12-01']['steps']);
		// a late step count for the 07:00 hour has the same hash: one slot, not two
		$g = $f;
		$g['hourly']['steps'][0]['v'] = 900;
		$h1 = Ingest::hash(Ingest::parse(['samples' => AndroidSync::normalize($f, $this->tz())['raw']], $this->tz())['samples'][0]);
		$h2 = Ingest::hash(Ingest::parse(['samples' => AndroidSync::normalize($g, $this->tz())['raw']], $this->tz())['samples'][0]);
		$this->assertSame($h1, $h2);
		[$d3] = $this->aggregate($g);
		$this->assertSame(900 + 1500, $d3['2026-12-01']['steps']);
	}

	public function testBloodPressureGlucoseWeightFatAndMeal(): void {
		$p = Ingest::parse(['samples' => AndroidSync::normalize($this->fixture(), $this->tz())['raw']], $this->tz());
		$types = array_count_values(array_column($p['samples'], 'type'));
		$this->assertSame(1, $types['bp_systolic']);
		$this->assertSame(1, $types['bp_diastolic']);
		$this->assertSame(2, $types['blood_glucose']);
		$this->assertSame(1, $types['body_fat'] ?? 0 ? 1 : 0, 'fat from the weight sample and the day value are both body_fat samples');
		$ctx = array_values(array_map(fn ($s) => $s['context'] ?? null, array_filter($p['samples'], fn ($s) => $s['type'] === 'blood_glucose')));
		$this->assertSame(['fasting', 'after_meal'], $ctx);
		$a = new Aggregator('Europe/Berlin');
		[$days] = $this->aggregate($this->fixture(), $a);
		$this->assertSame(128.0, (float)$days['2026-12-01']['bp_sys']);
		$this->assertSame(82.0, (float)$days['2026-12-01']['bp_dia']);
	}

	public function testErrors(): void {
		foreach ([['v' => 2], ['v' => 'x'], ['v' => 0]] as $bad) {
			try {
				AndroidSync::normalize($bad, $this->tz());
				$this->assertTrue(false, 'unsupported version accepted');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('unsupported_version', explode('|', $e->getMessage())[0]);
			}
		}
		foreach ([['v' => 1, 'days' => 'x'], ['v' => 1, 'hourly' => ['steps' => 5]], ['v' => 1, 'samples' => ['sleep' => 'x']], ['v' => 1, 'device' => 'x']] as $bad) {
			try {
				AndroidSync::normalize($bad, $this->tz());
				$this->assertTrue(false, 'invalid payload accepted');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('invalid_payload', explode('|', $e->getMessage())[0]);
			}
		}
		$big = ['v' => 1, 'hourly' => ['steps' => array_fill(0, AndroidSync::MAX_ITEMS + 1, ['t' => '2026-12-01T07:00:00+01:00', 'v' => 1])]];
		try {
			AndroidSync::normalize($big, $this->tz());
			$this->assertTrue(false, 'too many items accepted');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('too_many_items', explode('|', $e->getMessage())[0]);
		}
		$empty = AndroidSync::normalize(['v' => 1], $this->tz());
		$this->assertSame([], $empty['raw']);
	}

	public function testSourceRanksAsPhoneAndLabelIsCleaned(): void {
		$this->assertSame('Health Connect · Android Phone', AndroidSync::source(''));
		$this->assertSame('Health Connect · Pixel Phone', AndroidSync::source("Pixel\n\x01"));
		$this->assertSame(30, \OCA\HealthCheck\Domain\Sources::priority(AndroidSync::source('Pixel 8')));
		$this->assertTrue(strlen(AndroidSync::source(str_repeat('x', 200))) < 80);
	}

	public function testFreshnessAndStatus(): void {
		$now = 1_800_000_000;
		$samples = [['type' => 'steps', 'start' => $now - 7200, 'end' => $now - 3600], ['type' => 'bp_systolic', 'start' => $now - 86400, 'end' => $now - 86400], ['type' => 'bp_diastolic', 'start' => $now - 86400, 'end' => $now - 86400]];
		$fresh = AndroidSync::freshness($samples, [['end_ts' => $now - 20000]], [], $now);
		$this->assertSame($now - 3600, $fresh['steps']['data']);
		$this->assertSame($now - 86400, $fresh['blood_pressure']['data']);
		$this->assertSame($now - 20000, $fresh['workouts']['data']);
		// older data in a later push does not move the metric backwards
		$again = AndroidSync::freshness([['type' => 'steps', 'start' => 1, 'end' => 2]], [], $fresh, $now + 10);
		$this->assertSame($now - 3600, $again['steps']['data']);
		$st = AndroidSync::status(true, ['last' => $now - 3 * 86400, 'seen' => $now - 9 * 86400, 'fresh' => $fresh], $now, 48);
		$this->assertTrue($st['paired']);
		$this->assertTrue($st['stale']);
		$this->assertSame(72, $st['hoursSince']);
		$this->assertSame('steps', $st['fresh'][0]['metric']);
		$this->assertSame(1, $st['fresh'][0]['ageHours']);
		$ok = AndroidSync::status(true, ['last' => $now - 3600, 'seen' => 1], $now, 48);
		$this->assertTrue(!$ok['stale']);
		$this->assertTrue(!AndroidSync::status(true, ['last' => $now - 99999999, 'seen' => 1], $now, 0)['stale'], 'alert off');
		$this->assertTrue(!AndroidSync::status(false, ['last' => $now - 99999999, 'seen' => 1], $now, 48)['stale'], 'revoked token: nothing to warn about');
		$this->assertTrue(!AndroidSync::status(true, [], $now, 48)['paired'], 'never paired: no alert');
		$err = AndroidSync::status(true, ['last' => 100, 'seen' => 1, 'error' => ['at' => 200, 'code' => 'invalid_payload', 'detail' => 'days']], 300, 48);
		$this->assertSame('invalid_payload', $err['error']['code']);
		$this->assertNull(AndroidSync::status(true, ['last' => 300, 'seen' => 1, 'error' => ['at' => 200, 'code' => 'x', 'detail' => '']], 400, 48)['error'], 'a later good push clears the error');
	}

	public function testStaleHoursSettingAndPairUrlAndLog(): void {
		$this->assertSame(48, AndroidSync::staleHours('48'));
		$this->assertSame(0, AndroidSync::staleHours(0));
		$this->assertNull(AndroidSync::staleHours(3));
		$this->assertNull(AndroidSync::staleHours('abc'));
		$this->assertNull(AndroidSync::staleHours(721));
		$this->assertSame('healthcheck://pair?server=https%3A%2F%2Fcloud.example.org%2Fnc&token=hc_abc&v=1', AndroidSync::pairUrl('https://cloud.example.org/nc/', 'hc_abc'));
		$log = [];
		for ($i = 0; $i < 30; $i++) {
			$log = AndroidSync::pushLog($log, ['at' => $i]);
		}
		$this->assertSame(AndroidSync::LOG_KEEP, count($log));
		$this->assertSame(29, $log[0]['at']);
	}

	public function testLegacyShapesStillParse(): void {
		$p = Ingest::parse(['samples' => [['type' => 'StepsRecord', 'value' => 100, 'start' => '2026-12-01T07:00:00+01:00', 'end' => '2026-12-01T07:10:00+01:00']]], $this->tz());
		$this->assertSame(1, count($p['samples']));
		$this->assertTrue(!isset($p['samples'][0]['upsert']));
		$this->assertTrue(!AndroidSync::isPayload(['samples' => []]));
		// the iPhone shortcut: a "v" (as in the shortcut built before 0.10.2) must not turn its flat columns into an Android payload
		$this->assertTrue(!AndroidSync::isPayload(['v' => 1, 'client' => 'shortcut-2', 'steps_values' => "1\n2"]));
		$this->assertTrue(!AndroidSync::isPayload(['v' => 1, 'steps_values' => '5', 'steps_starts' => '2026-12-12T08:00:00Z']));
		$this->assertTrue(!AndroidSync::isPayload(['v' => '1', 'client' => 'Shortcut-3']));
		$this->assertTrue(AndroidSync::isPayload(['v' => 1, 'device' => ['label' => 'Pixel'], 'hourly' => ['steps' => []]]), 'the Android shape is still recognised');
		$this->assertTrue(AndroidSync::isPayload(['v' => 1]), 'a bare versioned payload stays Android');
	}
}
