<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\PushDiag;
use OCA\HealthCheck\Tests\TestCase;

class PushDiagTest extends TestCase {
	private const NOW = 1797100000; // 2026-12-12

	public function testSilentWhenPushesArriveButNothingElse(): void {
		$h = 3600;
		// last push yesterday night, the last one with samples 9 days ago: the phone reaches us, Health gives nothing
		$r = PushDiag::silent(self::NOW - 14 * $h, self::NOW - 9 * 86400, self::NOW);
		$this->assertSame(9 * 24, $r['hours']);
		// data came in the last day and a half: all fine
		$this->assertNull(PushDiag::silent(self::NOW - $h, self::NOW - 30 * $h, self::NOW));
		// the phone does not push at all (5 days): that is "not pushing", handled by the stale banner, not "pushing empty"
		$this->assertNull(PushDiag::silent(self::NOW - 5 * 86400, self::NOW - 9 * 86400, self::NOW));
		// the last push is the one with data
		$this->assertNull(PushDiag::silent(self::NOW - 100 * $h, self::NOW - 100 * $h, self::NOW));
		// no push yet / unknown data time
		$this->assertNull(PushDiag::silent(null, null, self::NOW));
		$this->assertNull(PushDiag::silent(self::NOW, null, self::NOW));
	}

	public function testStandInIsTheEndOfTheNewestDay(): void {
		$tz = new \DateTimeZone('Europe/Rome');
		$this->assertSame((new \DateTimeImmutable('2026-12-04 00:00', $tz))->getTimestamp(), PushDiag::standIn('2026-12-03', $tz));
		$this->assertNull(PushDiag::standIn(null, $tz));
		$this->assertNull(PushDiag::standIn('nonsense', $tz));
	}

	public function testNoticeSaysWhatWasSent(): void {
		$n = PushDiag::notice('it', 1234, ['steps' => 120, 'sleep' => 12, 'heart_rate' => 640, 'flights' => 0]);
		$this->assertTrue(str_starts_with($n, '✓ 1234 misure inviate: '));
		$this->assertTrue(str_contains($n, 'passi 120') && str_contains($n, 'sonno 12') && str_contains($n, 'battito 640'));
		$this->assertTrue(!str_contains($n, 'piani'), 'types without samples are not listed');
		$this->assertTrue(str_contains(PushDiag::notice('de', 5, []), '5 Messwerte gesendet'));
		$this->assertSame('✓ 5 samples sent', PushDiag::notice('xx', 5, []), 'unknown language falls back to English');
	}

	public function testNoticeForAnEmptyRunExplainsTheFix(): void {
		foreach (['de' => 'Kurzbefehle', 'en' => 'Shortcuts', 'it' => 'Comandi rapidi', 'es' => 'Atajos'] as $lang => $word) {
			$n = PushDiag::notice($lang, 0, []);
			$this->assertTrue(str_contains($n, $word), $lang . ' names the place in the settings');
			$this->assertTrue(!str_starts_with($n, '✓'), $lang . ' is not a success message');
		}
	}
}
