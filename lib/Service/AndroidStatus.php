<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\AndroidSync;
use OCP\AppFramework\Utility\ITimeFactory;

/** What the Android companion did: last pushes, last error, per-metric freshness, stale alert setting. Stored in the user's own settings. */
class AndroidStatus {
	public function __construct(private Settings $settings, private ITimeFactory $time, private Notify $notify) {
	}

	private function json(string $uid, string $key, array $default = []): array {
		$j = json_decode($this->settings->get($uid, $key, ''), true);
		return is_array($j) ? $j : $default;
	}

	public function staleHours(string $uid): int {
		$h = AndroidSync::staleHours($this->settings->get($uid, 'android_stale_hours', (string)AndroidSync::DEFAULT_STALE_HOURS));
		return $h ?? AndroidSync::DEFAULT_STALE_HOURS;
	}

	public function status(string $uid): array {
		$m = [
			'seen' => (int)$this->settings->get($uid, 'android_seen', '0'), 'last' => (int)$this->settings->get($uid, 'android_last', '0'),
			'device' => $this->json($uid, 'android_device') ?: null, 'error' => $this->json($uid, 'android_error') ?: null, 'fresh' => $this->json($uid, 'android_fresh'),
			'log' => $this->json($uid, 'android_log'), 'received' => (int)$this->settings->get($uid, 'android_received', '0'), 'new' => (int)$this->settings->get($uid, 'android_new', '0'),
		];
		$s = AndroidSync::status($this->settings->get($uid, 'ingest_token_hash') !== '', $m, $this->time->getTime(), $this->staleHours($uid));
		$s['notify'] = $this->settings->get($uid, 'android_stale_notify', '1') === '1';
		return $s;
	}

	/** after a good push */
	public function pushed(string $uid, ?array $device, array $samples, array $workouts, array $res, int $now): void {
		$device ??= AndroidSync::device([]);
		$log = AndroidSync::pushLog($this->json($uid, 'android_log'), ['at' => $now, 'ok' => true, 'device' => $device['label'], 'received' => $res['received'], 'new' => $res['stored_new'],
			'rejected' => $res['rejected'], 'days' => count($res['days']), 'workouts' => $res['workouts_added'], 'workouts_updated' => $res['workouts_updated'] ?? 0]);
		$this->settings->set($uid, 'android_log', (string)json_encode($log));
		$this->settings->set($uid, 'android_device', (string)json_encode($device));
		$this->settings->set($uid, 'android_fresh', (string)json_encode(AndroidSync::freshness($samples, $workouts, $this->json($uid, 'android_fresh'), $now)));
		if ((int)$this->settings->get($uid, 'android_seen', '0') === 0) {
			$this->settings->set($uid, 'android_seen', (string)$now);
		}
		$this->settings->set($uid, 'android_last', (string)$now);
		$this->settings->set($uid, 'android_received', (string)$res['received']);
		$this->settings->set($uid, 'android_new', (string)$res['stored_new']);
		$this->settings->del($uid, 'android_error');
		// data is flowing again: take the "no longer sending" notification away now, not at the next hourly stale check
		if ($this->settings->get($uid, 'android_stale_notified') !== '') {
			$this->notify->dismiss($uid, 'android');
			$this->settings->del($uid, 'android_stale_notified');
		}
	}

	/** a rejected push of an Android client: kept for the panel */
	public function failed(string $uid, string $code, string $detail, ?array $device, int $now): void {
		$device ??= AndroidSync::device([]);
		$err = ['at' => $now, 'code' => $code, 'detail' => mb_substr($detail, 0, 80)];
		$this->settings->set($uid, 'android_error', (string)json_encode($err));
		$log = AndroidSync::pushLog($this->json($uid, 'android_log'), $err + ['ok' => false, 'device' => $device['label']]);
		$this->settings->set($uid, 'android_log', (string)json_encode($log));
		if ((int)$this->settings->get($uid, 'android_seen', '0') === 0) {
			$this->settings->set($uid, 'android_seen', (string)$now);
		}
	}

	/** token rotated or revoked: the pairing is over */
	public function unpair(string $uid): void {
		foreach (['android_seen', 'android_last', 'android_device', 'android_error', 'android_fresh', 'android_log', 'android_received', 'android_new', 'android_stale_notified'] as $k) {
			$this->settings->del($uid, $k);
		}
	}

	public function update(string $uid, array $in): array {
		$bad = [];
		if (array_key_exists('androidStaleHours', $in)) {
			$h = AndroidSync::staleHours($in['androidStaleHours']);
			$h === null ? $bad[] = 'androidStaleHours' : $this->settings->set($uid, 'android_stale_hours', (string)$h);
		}
		if (array_key_exists('androidStaleNotify', $in)) {
			$this->settings->set($uid, 'android_stale_notify', filter_var($in['androidStaleNotify'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
		}
		return $bad;
	}
}
