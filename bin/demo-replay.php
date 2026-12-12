<?php

declare(strict_types=1);
/**
 * Writes tests/frontend/replay-demo.json: SYNTHETIC data (nothing from a real person) for tests/frontend/harness-replay.html.
 * Usage: php bin/demo-replay.php
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\EarlyWarning;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Replay;
use OCA\HealthCheck\Tests\Domain\EwSim;

$sick = ['rhr' => 3.0, 'hrv' => -3.0, 'sleep' => -2.5, 'spo2' => -2.5, 'eff' => -2.5, 'temp' => 4.0, 'resp' => 2.0];
$sim = new EwSim(7);
$rows = $sim->rows(400, '2025-11-01', ['with' => ['resp', 'temp'], 'sick' => ['from' => 340, 'days' => 6, 'shift' => $sick]]);
foreach ($rows as $i => &$r) {
	$r['steps'] = 5000 + (int)(4000 * $sim->u());
	$r['sleep_deep'] = $r['sleep_total'] === null ? null : (int)round($r['sleep_total'] * 0.17);
	$r['sleep_rem'] = $r['sleep_total'] === null ? null : (int)round($r['sleep_total'] * 0.21);
}
unset($r);
$workouts = [];
foreach ($rows as $i => $r) {
	if ($i % 3 === 0 && !($i >= 340 && $i < 350)) {
		$workouts[] = ['day' => $r['day'], 'activity' => ['Running', 'Cycling', 'Strength', 'Walking'][$i % 4], 'duration_min' => 25 + ($i * 7) % 50];
	}
}
$end = $rows[count($rows) - 1]['day'];
$replay = [];
foreach ([30, 90, 180, 365] as $n) {
	$replay[(string)$n] = Replay::build($rows, $workouts, null, 'normal', $n) + ['today' => $end, 'range' => $n];
}
$w = EarlyWarning::compute($rows, null, 'normal');
$w += ['today' => $end, 'newestDay' => $end, 'stale' => false, 'prefs' => ['sensitivity' => 'normal', 'notify' => false, 'webhook' => false, 'webhookAvailable' => false, 'quietFrom' => '22:00', 'quietTo' => '07:00']];
file_put_contents(__DIR__ . '/../tests/frontend/replay-demo.json', json_encode(['warn' => $w, 'replay' => $replay], JSON_UNESCAPED_UNICODE));
echo "ok: " . count($rows) . " days, ends $end, level {$w['level']}\n";
