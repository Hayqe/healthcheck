<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\EarlyWarning;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\QuietHours;
use OCA\HealthCheck\Domain\Replay;
use OCP\AppFramework\Utility\ITimeFactory;

/** Early Warning for one user: read model, settings, and the check of the background job (one notification / webhook per episode). */
class EarlyWarningService {
	/** the app only computes on rows this old (baseline 28 days + 180 days of history) */
	private const LOOKBACK = 240;
	public const STALE_DAYS = 3;

	public function __construct(private Store $store, private Settings $settings, private ImportService $import, private Notify $notify, private Outbound $outbound, private ITimeFactory $time) {
	}

	public function prefs(string $uid): array {
		return [
			'sensitivity' => EarlyWarning::sensitivity($this->settings->get($uid, 'warn_sens')),
			'notify' => $this->settings->get($uid, 'warn_notify') === '1',
			'webhook' => $this->settings->get($uid, 'warn_webhook') === '1',
			'webhookAvailable' => $this->settings->adminBool('allow_webhooks') && $this->settings->get($uid, 'webhook_url') !== '' && $this->settings->get($uid, 'webhook_secret') !== '',
			'quietFrom' => QuietHours::clean($this->settings->get($uid, 'warn_quiet_from')) ?? QuietHours::DEFAULT_FROM,
			'quietTo' => QuietHours::clean($this->settings->get($uid, 'warn_quiet_to')) ?? QuietHours::DEFAULT_TO,
		];
	}

	/** @return list<string> invalid fields */
	public function setPrefs(string $uid, array $in): array {
		$bad = [];
		if (array_key_exists('sensitivity', $in)) {
			in_array($in['sensitivity'], EarlyWarning::SENSITIVITIES, true) ? $this->settings->set($uid, 'warn_sens', (string)$in['sensitivity']) : $bad[] = 'sensitivity';
		}
		foreach (['notify' => 'warn_notify', 'webhook' => 'warn_webhook'] as $k => $key) {
			if (array_key_exists($k, $in)) {
				$this->settings->set($uid, $key, filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
			}
		}
		foreach (['quietFrom' => 'warn_quiet_from', 'quietTo' => 'warn_quiet_to'] as $k => $key) {
			if (array_key_exists($k, $in)) {
				$v = QuietHours::clean($in[$k]);
				$v === null ? $bad[] = $k : $this->settings->set($uid, $key, $v);
			}
		}
		return $bad;
	}

	private function compute(string $uid, ?string $sens = null): array {
		$today = $this->import->today($uid);
		$rows = $this->store->days($uid, Insights::addDays($today, -self::LOOKBACK));
		$w = EarlyWarning::compute($rows, null, $sens ?? $this->prefs($uid)['sensitivity']);
		$newest = $rows === [] ? null : $rows[count($rows) - 1]['day'];
		return ['today' => $today, 'newest' => $newest, 'stale' => $newest === null || $newest < Insights::addDays($today, -self::STALE_DAYS), 'w' => $w];
	}

	/** the "time machine": the last $days days, day by day, with the same rules as the alerts */
	public function replay(string $uid, mixed $days): array {
		$n = Replay::clampDays($days);
		$today = $this->import->today($uid);
		// 28 days of baseline before the first replayed day
		$rows = $this->store->days($uid, Insights::addDays($today, -($n + 40)));
		$workouts = $this->store->workouts($uid, Insights::addDays($today, -$n));
		return Replay::build($rows, $workouts, null, $this->prefs($uid)['sensitivity'], $n) + ['today' => $today, 'range' => $n];
	}

	/** everything the Early Warning view and the Today card need */
	public function view(string $uid): array {
		$c = $this->compute($uid);
		$w = $c['w'] ?? ['level' => 'none', 'day' => null, 'score' => null, 'count' => 0, 'usable' => 0, 'streak' => 0, 'sensitivity' => $this->prefs($uid)['sensitivity'], 'rules' => null,
			'signals' => [], 'missing' => [], 'contributors' => [], 'days' => [], 'episodes' => ['count' => 0, 'last' => null, 'days' => 180, 'list' => []], 'episodeStart' => null];
		if ($c['stale']) {
			$w['level'] = 'none';
		}
		return $w + ['today' => $c['today'], 'newestDay' => $c['newest'], 'stale' => $c['stale'], 'prefs' => $this->prefs($uid)];
	}

	/**
	 * Background job: once per episode a notification (outside the quiet hours) and a webhook event. The episode is identified by the day of its
	 * first alert, so nothing is repeated daily and a notification held back by the quiet hours is sent later.
	 *
	 * @return list<string> what was sent ("notify", "webhook")
	 */
	public function check(string $uid): array {
		$p = $this->prefs($uid);
		if (!$p['notify'] && !($p['webhook'] && $p['webhookAvailable'])) {
			return [];
		}
		$c = $this->compute($uid, $p['sensitivity']);
		$w = $c['w'];
		if ($c['stale'] || $w === null || $w['level'] !== 'alert' || $w['episodeStart'] === null) {
			return [];
		}
		$key = (string)$w['episodeStart'];
		$sent = [];
		$signals = array_values(array_map(fn ($x) => $x['key'], array_filter($w['contributors'], fn ($x) => $x['dev'])));
		if ($p['notify'] && $this->settings->get($uid, 'warn_ep_notif') !== $key) {
			$local = (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone($this->settings->tz($uid)));
			if (!QuietHours::isQuiet($local, $p['quietFrom'], $p['quietTo'])) {
				$this->notify->send($uid, 'early_warning', ['signals' => implode(',', $signals), 'day' => $w['day']], 'early_warning', '#warn');
				$this->settings->set($uid, 'warn_ep_notif', $key);
				$sent[] = 'notify';
			}
		}
		if ($p['webhook'] && $p['webhookAvailable'] && $this->settings->get($uid, 'warn_ep_hook') !== $key) {
			$r = $this->outbound->webhook($uid, 'early_warning', (array)EarlyWarning::summary($w));
			if ($r['ok']) {
				$this->settings->set($uid, 'warn_ep_hook', $key);
				$sent[] = 'webhook';
			}
		}
		return $sent;
	}

	/** removes everything of this feature that is stored in the user's settings (used by "delete all my data") */
	public function forget(string $uid): void {
		foreach (['warn_sens', 'warn_notify', 'warn_webhook', 'warn_quiet_from', 'warn_quiet_to', 'warn_ep_notif', 'warn_ep_hook'] as $k) {
			$this->settings->del($uid, $k);
		}
	}
}
