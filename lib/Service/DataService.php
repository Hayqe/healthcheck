<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\PushDiag;
use OCA\HealthCheck\Domain\Agent;
use OCA\HealthCheck\Domain\AiTasks;
use OCA\HealthCheck\Domain\BodyAge;
use OCA\HealthCheck\Domain\Correlations;
use OCA\HealthCheck\Domain\Weight;
use OCA\HealthCheck\Domain\Chat;
use OCA\HealthCheck\Domain\Coach;
use OCA\HealthCheck\Domain\Checkins;
use OCA\HealthCheck\Domain\Infographic;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Domain\Messages;
use OCA\HealthCheck\Domain\Insights;
use OCA\HealthCheck\Domain\Radar;
use OCA\HealthCheck\Domain\SleepStages;
use OCA\HealthCheck\Domain\Vitals;
use OCA\HealthCheck\Domain\Wrapped;
use OCP\AppFramework\Utility\ITimeFactory;

/** Read models for the UI, the report, the automation and the chat. Everything is scoped to one user. */
class DataService {
	public function __construct(
		private Store $store,
		private Settings $settings,
		private Files $files,
		private ImportService $import,
		private Calendar $calendar,
		private Outbound $outbound,
		private Notify $notify,
		private AndroidStatus $android,
		private LabResultsService $labs,
		private MedsService $meds,
		private ITimeFactory $time,
	) {
	}

	public function status(string $uid): array {
		$last = $this->store->lastOkImport($uid);
		$imports = $this->store->imports($uid, 1);
		$today = $this->import->today($uid);
		$push = [
			'lastAt' => (int)$this->settings->get($uid, 'ingest_last', '0') ?: null,
			'lastDay' => $this->settings->get($uid, 'ingest_last_day') ?: null,
			'samples' => (int)$this->settings->get($uid, 'ingest_last_samples', '0'),
			'types' => json_decode($this->settings->get($uid, 'ingest_last_types', '{}'), true) ?: new \stdClass(),
			'tokenSet' => $this->settings->get($uid, 'ingest_token_hash') !== '',
		];
		// the phone pushes, but Health gives the shortcut no samples (permission missing or phone locked)
		$nowTs = $this->time->getTime();
		$dataAt = (int)$this->settings->get($uid, 'ingest_data_at', '0') ?: PushDiag::standIn($push['lastDay'], new \DateTimeZone($this->settings->tz($uid)));
		$push['dataAt'] = $dataAt ?: null;
		$push['silent'] = PushDiag::silent($push['lastAt'], $dataAt ?: null, $nowTs);
		// a push with a wrong token after the last good one: the shortcut holds an old or mistyped token
		$bad = $this->settings->unauthPush();
		$push['badTokenAt'] = $push['tokenSet'] && $bad > (int)$push['lastAt'] ? $bad : null;
		// freshness: whichever channel (zip export or daily push) delivered the newest day
		$newest = max((string)($last['lastDay'] ?? ''), (string)($push['lastDay'] ?? ''), (string)$this->store->lastDataDay($uid)) ?: null;
		$age = ImportService::ageDays($newest, $today);
		return [
			'today' => $today,
			'lastImport' => $last,
			'lastAttempt' => $imports[0] ?? null,
			'push' => $push,
			'newestDay' => $newest,
			'ageDays' => $age,
			'stale' => $age !== null && $age > ImportService::STALE_DAYS,
			'staleAfterDays' => ImportService::STALE_DAYS,
			'android' => $this->androidBrief($uid),
			'pending' => $this->files->pendingInfo($uid),
			'running' => $this->import->running($uid),
		];
	}

	/** the part of the Android status the banner needs */
	private function androidBrief(string $uid): array {
		$a = $this->android->status($uid);
		return ['paired' => $a['paired'], 'stale' => $a['stale'], 'lastAt' => $a['lastAt'], 'hoursSince' => $a['hoursSince'], 'staleHours' => $a['staleHours'], 'error' => $a['error']];
	}

	public function overview(string $uid): array {
		$this->settings->activate($uid);
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$goals = $this->settings->goals($uid);
		$lastDay = $rows === [] ? null : $rows[count($rows) - 1]['day'];
		$ai = $this->store->aiReports($uid, 1)[0] ?? null;
		return [
			'status' => $this->status($uid),
			'hasData' => $rows !== [],
			'range' => $rows === [] ? null : ['from' => $rows[0]['day'], 'to' => $lastDay, 'days' => count($rows)],
			'rings' => Insights::rings($rows),
			'warnings' => Insights::warnings($rows),
			'latest' => array_slice($rows, -8),
			'week' => $rows === [] ? null : Insights::summary($rows, $workouts, $lastDay, 7, 28),
			'progress' => $lastDay === null ? null : Agent::progress($goals, $rows, $workouts, $lastDay),
			'streaks' => ['steps' => Agent::streak($rows, 'steps', $goals['steps']), 'sleep' => Agent::streak($rows, 'sleep_total', $goals['sleep_min'])],
			'recentWorkouts' => array_reverse(array_slice($workouts, -5)),
			'weight' => Weight::stats($rows, $goals['weight'], $this->import->today($uid)),
			'weightTrend' => Weight::movingAverage(array_values(array_filter(Weight::points($rows), fn ($p) => $p['day'] >= Insights::addDays($this->import->today($uid), -365)))),
			'weightEntries' => array_reverse(array_slice($this->store->weights($uid), -10)),
			'vitals' => Vitals::stats($rows, $this->store->measures($uid, null, Insights::addDays($this->import->today($uid), -400)), $this->import->today($uid)),
			'sleep' => SleepStages::summary($rows),
			'nights' => SleepStages::nights($rows, 7),
			'correlations' => Correlations::compute($rows, $workouts, 365),
			'bodyAge' => $this->bodyAge($uid, $rows),
			'radar' => Radar::compute($rows),
			'years' => Wrapped::years($rows),
			'coach' => Coach::compute($rows, $goals, $lastDay, $this->settings->tz($uid)),
			'labs' => $this->labs->brief($uid),
			'aiLatest' => $this->aiLatest($uid),
			'ai' => $ai === null ? null : $ai + ['planEvaluation' => Agent::evaluatePlan($ai['plan'], $rows, $workouts, $this->settings->tz($uid))],
			'settings' => $this->settings->forUser($uid),
			'calendar' => $this->calendar->info($uid),
		];
	}

	public function series(string $uid, ?string $from, ?string $to): array {
		$days = $this->store->days($uid, $from, $to);
		return ['days' => self::trimHypnograms($days, 62), 'workouts' => $this->store->workouts($uid, $from, $to)];
	}

	/** hypnograms are ~1 KB per night: long ranges keep them only for the last $keep rows */
	public static function trimHypnograms(array $rows, int $keep): array {
		$n = count($rows);
		foreach ($rows as $i => $r) {
			if ($i < $n - $keep) {
				$rows[$i]['sleep_seg'] = null;
			}
		}
		return $rows;
	}

	public function report(string $uid, int $days, string $lang = ''): array {
		$days = in_array($days, [30, 90], true) ? $days : 30;
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$end = $rows === [] ? $this->import->today($uid) : $rows[count($rows) - 1]['day'];
		$from = Insights::addDays($end, -($days - 1));
		$ai = $this->store->aiReports($uid, 1)[0] ?? null;
		return [
			'summary' => Insights::summary($rows, $workouts, $end, $days, max(91, $days)),
			'days' => Insights::range($rows, $from, $end),
			'workouts' => array_values(array_filter($workouts, fn ($w) => $w['day'] >= $from && $w['day'] <= $end)),
			'ai' => $ai === null ? null : ['createdAt' => $ai['createdAt'], 'model' => $ai['model'], 'doctor' => $ai['doctor'], 'doctorLang' => $ai['doctorLang'], 'to' => $ai['to']],
			'weight' => Weight::stats($rows, $this->settings->goals($uid)['weight'], $this->import->today($uid)),
			'weightTrend' => Weight::movingAverage(Weight::points(Insights::range($rows, Insights::addDays($end, -364), $end))),
			'doctorQuestions' => $this->aiLatest($uid)['doctorq'] ?? null,
			'vitals' => Vitals::stats(Insights::range($rows, Insights::addDays($end, -400), $end), $this->store->measures($uid, null, Insights::addDays($end, -400), $end), $end),
			'measures' => array_slice(array_reverse($this->store->measures($uid, null, $from, $end)), 0, 60),
			'sleep' => SleepStages::summary($rows, $end),
			'nights' => SleepStages::nights($rows, 7, $end),
			'bodyAge' => BodyAge::compute($rows, $this->settings->profile($uid), $end, $this->settings->tz($uid)),
			'radar' => Radar::compute($rows, $end),
			'labs' => $this->labs->reportSection($uid, in_array($lang, Messages::LANGS, true) ? $lang : $this->settings->reportLang($uid)),
			'meds' => $this->meds->reportSection($uid), // only if the person switched this section on
			'status' => $this->status($uid),
			'lang' => $this->settings->lang($uid),
			'reportLang' => $this->settings->reportLang($uid),
		];
	}

	/** body age now, plus its monthly history */
	public function bodyAge(string $uid, array $rows): ?array {
		$profile = $this->settings->profile($uid);
		$tz = $this->settings->tz($uid);
		$now = BodyAge::compute($rows, $profile, null, $tz);
		return $now === null ? null : $now + ['history' => BodyAge::history($rows, $profile, 12, null, $tz), 'sex' => $profile['sex']];
	}

	/** the year-in-review story; $year 0 = the newest year with data */
	public function wrapped(string $uid, int $year): array {
		$rows = $this->store->days($uid);
		$years = Wrapped::years($rows);
		if ($years === []) {
			return ['years' => [], 'wrapped' => null];
		}
		$year = in_array($year, $years, true) ? $year : $years[0];
		return ['years' => $years, 'wrapped' => Wrapped::build($rows, $this->store->workouts($uid), $this->settings->goals($uid), $year, $this->settings->profile($uid), $this->settings->tz($uid))];
	}

	public function infographic(string $uid, string $period): array {
		$rows = $this->store->days($uid);
		return Infographic::build($rows, $this->store->workouts($uid), $this->settings->goals($uid), isset(Infographic::PERIODS[$period]) ? $period : 'week');
	}

	/** what the weekly automation receives: aggregates only */
	public function automationSummary(string $uid): array {
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$goals = $this->settings->goals($uid);
		$end = $rows === [] ? $this->import->today($uid) : $rows[count($rows) - 1]['day'];
		$prev = $this->store->aiReports($uid, 4);
		$last = $prev[0] ?? null;
		$nextMonday = Insights::addDays(Agent::monday($this->import->today($uid)), 7);
		$thisMonday = Agent::monday($this->import->today($uid));
		$planStart = $this->import->today($uid) === $thisMonday ? $thisMonday : $nextMonday;
		$info = Infographic::build($rows, $workouts, $goals, 'week', $end);
		unset($info['heatmap']);
		$summary = Insights::summary($rows, $workouts, $end, 7, 91);
		$weightStats = Weight::stats($rows, $goals['weight'], $this->import->today($uid));
		$present = [];
		foreach (Insights::METRICS as $m) {
			$present[$m] = ['period' => $summary['metrics'][$m]['period']];
		}
		$goalCheck = AiTasks::goalCheck($goals, $summary, $present, 7, $weightStats);
		$lang = $this->settings->lang($uid);
		foreach ($goalCheck as $k => $g) {
			// ready-made wording in the report language; the model must not compare values with goals itself
			$goalCheck[$k]['status'] = AiTasks::STATUS[$lang][$g['verdict']] ?? $g['verdict'];
		}
		return [
			'app' => 'healthcheck', 'version' => 1,
			'lang' => $this->settings->lang($uid),
			'report_lang' => $this->settings->reportLang($uid),
			'today' => $this->import->today($uid),
			'data_status' => $this->status($uid),
			'summary' => $summary,
			'week_infographic' => $info,
			'goals' => $goals,
			'goal_check' => $goalCheck,
			'progress' => Agent::progress($goals, $rows, $workouts, $end),
			'next_week' => ['start' => $planStart, 'end' => Insights::addDays($planStart, 6),
				'targets' => Agent::weeklyTargets($goals, $rows, $workouts, $planStart)],
			'previous_plan' => $last === null ? null : ['plan' => $last['plan'], 'evaluation' => Agent::evaluatePlan($last['plan'], $rows, $workouts, $this->settings->tz($uid))],
			'memory' => array_map(fn ($r) => ['period_to' => $r['to'], 'summary' => mb_substr($r['summary'], 0, 1200)], $prev),
			'weight' => Weight::stats($rows, $goals['weight'], $this->import->today($uid)),
			'correlations_90d' => Correlations::compute($rows, $workouts, 90),
			'vitals' => self::compactVitals(Vitals::stats($rows, $this->store->measures($uid, null, Insights::addDays($end, -120), $end), $this->import->today($uid))),
			'sleep_stages' => self::compactSleep(SleepStages::summary($rows, $end)),
			'body_age' => self::compactBodyAge(BodyAge::compute($rows, $this->settings->profile($uid), $end, $this->settings->tz($uid))),
			'body_radar' => self::compactRadar(Radar::compute($rows, $end)),
			'labs' => $this->labs->aiAggregate($uid),
			'units_note' => 'blood pressure mmHg, glucose mg/dL (1 mmol/L = 18.0156 mg/dL); categories are general reference labels (ESC/ESH), never a diagnosis',
		];
	}

	/** body age for the automation and the AI: the estimate and the factors (years, status), no birth year */
	public static function compactBodyAge(?array $b): ?array {
		if ($b === null) {
			return null;
		}
		return ['body_age' => $b['bodyAge'], 'difference_years' => $b['diff'], 'score' => $b['score'],
			'factors' => array_map(fn ($f) => ['key' => $f['key'], 'value' => $f['value'], 'unit' => $f['unit'], 'years' => $f['years'], 'status' => $f['status']], $b['factors']),
			'note' => 'estimate compared with population norms, orientation only'];
	}

	/** body radar for the automation and the AI: level, score and the deviating signals of the newest day */
	public static function compactRadar(?array $r): ?array {
		if ($r === null) {
			return null;
		}
		return ['level' => $r['level'], 'day' => $r['day'], 'score' => $r['score'], 'drivers' => array_values(array_filter($r['drivers'], fn ($d) => $d['z'] >= 1)),
			'episodes_last_year' => $r['episodes']['count'], 'note' => 'combined deviation of resting HR, HRV, SpO2 and sleep from the own normal (z-scores), never a diagnosis'];
	}

	/** vitals for the automation and the AI: aggregates only, no single readings, no sources */
	public static function compactVitals(array $v): array {
		foreach (['bp', 'glucose'] as $k) {
			unset($v[$k]['readings']);
			if (isset($v[$k]['last'])) {
				unset($v[$k]['last']['source'], $v[$k]['last']['id']);
			}
		}
		unset($v['reference']);
		return $v;
	}

	public static function compactSleep(array $s): array {
		if (isset($s['last'])) {
			unset($s['last']['hypnogram']);
		}
		return $s;
	}

	/** everything a share link may show (Share::filter keeps the selected parts, Share::scrub removes sources) */
	public function shareData(string $uid, int $days, array $scopes): array {
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$end = $rows === [] ? $this->import->today($uid) : $rows[count($rows) - 1]['day'];
		$from = Insights::addDays($end, -($days - 1));
		$range = Insights::range($rows, $from, $end);
		$out = [
			'period' => ['from' => $from, 'to' => $end, 'days' => $days],
			'rings' => Insights::rings($range),
			'week' => $rows === [] ? null : Insights::summary($rows, $workouts, $end, 7, 28),
			'warnings' => Insights::warnings($rows, $end),
			'days' => self::trimHypnograms($range, 14),
			'vitals' => Vitals::stats(Insights::range($rows, Insights::addDays($end, -400), $end), $this->store->measures($uid, null, $from, $end), $end),
			'weight' => Weight::stats($range, null, $end),
			'weightTrend' => Weight::movingAverage(Weight::points($range)),
			'sleep' => SleepStages::summary($rows, $end),
			'nights' => SleepStages::nights($range, 14, $end),
		];
		if (in_array('labs', $scopes, true)) {
			$out['labs'] = $this->labs->reportSection($uid);
		}
		if (in_array('meds', $scopes, true)) {
			$out['meds'] = $this->meds->reportSection($uid, true); // the person chose this scope for this link
		}
		if (in_array('report', $scopes, true)) {
			$rep = $this->report($uid, $days);
			unset($rep['bodyAge']); // would reveal the age
			if (!in_array('labs', $scopes, true)) {
				unset($rep['labs']); // lab results only with the labs scope
			}
			unset($rep['meds']); // medications only with the meds scope, never as a side effect of the report scope
			$rep['status'] = ['lastImport' => ['finishedAt' => $rep['status']['lastImport']['finishedAt'] ?? null]];
			$rep['doctorQuestions'] = $rep['doctorQuestions'] === null ? null : ['result' => $rep['doctorQuestions']['result'] ?? null, 'at' => $rep['doctorQuestions']['at'] ?? null];
			$out['report'] = $rep;
		}
		return $out;
	}

	/** stores the result of the automation and notifies */
	public function saveAutomationReport(string $uid, array $in): array {
		$clean = fn ($s, $n) => mb_substr(trim(strip_tags((string)$s)), 0, $n);
		$tips = [];
		foreach (array_slice(is_array($in['tips'] ?? null) ? $in['tips'] : [], 0, 5) as $t) {
			$t = is_array($t) ? ($t['text'] ?? '') : $t;
			if (($t = $clean($t, 500)) !== '') {
				$tips[] = $t;
			}
		}
		$summary = $clean($in['summary'] ?? '', 4000);
		if ($summary === '') {
			throw new \InvalidArgumentException('summary');
		}
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$prev = $this->store->aiReports($uid, 1)[0] ?? null;
		$r = [
			'period_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['period_from'] ?? '')) ? $in['period_from'] : null,
			'period_to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['period_to'] ?? '')) ? $in['period_to'] : null,
			'lang' => $this->settings->lang($uid),
			'model' => $clean($in['model'] ?? '', 100),
			'summary' => $summary,
			'tips' => $tips,
			'doctor' => $clean($in['doctor'] ?? '', 4000),
			'doctor_lang' => in_array($in['doctor_lang'] ?? '', Messages::LANGS, true) ? $in['doctor_lang'] : $this->settings->reportLang($uid),
			'plan' => Agent::sanitizePlan($in['plan'] ?? null),
			'evaluation' => $prev === null ? null : Agent::evaluatePlan($prev['plan'], $rows, $workouts, $this->settings->tz($uid)),
			'report_path' => $clean($in['report_path'] ?? '', 255) ?: null,
		];
		$id = $this->store->saveAi($uid, $r, $this->time->getTime());
		$this->notify->send($uid, 'report', ['day' => $r['period_to'] ?? ''], 'report', '#ai');
		return ['id' => $id, 'stored' => true, 'plan' => $r['plan'] !== null];
	}

	/** "Ask your data" */
	public function ask(string $uid, string $question): array {
		$q = Chat::cleanQuestion($question);
		if (mb_strlen($q) < 3) {
			throw new \InvalidArgumentException('question');
		}
		$now = $this->time->getTime();
		if (!$this->settings->aiConfigured() || !$this->settings->adminBool('ai_chat')) {
			throw new \RuntimeException('ai_not_configured');
		}
		if (!Chat::allowed($this->store->chatTimes($uid, $now - 86400), $now, $this->settings->adminInt('ai_per_hour'), $this->settings->adminInt('ai_per_day'))) {
			throw new \OverflowException('rate_limited');
		}
		$rows = $this->store->days($uid);
		$memory = array_map(fn ($r) => ['period_to' => $r['to'], 'summary' => mb_substr($r['summary'], 0, 800)], $this->store->aiReports($uid, 4));
		$ctx = Chat::context($rows, $this->store->workouts($uid), $this->settings->goals($uid), $memory);
		if (($labs = $this->labs->aiAggregate($uid)) !== null) {
			$ctx['lab_results'] = $labs;
		}
		if (($meds = $this->meds->aiAggregate($uid)) !== null) {
			$ctx['medications_and_supplements'] = $meds; // only with the person's own opt-in for this data
		}
		$lang = $this->settings->lang($uid);
		try {
			$res = $this->outbound->chat(Chat::messages($q, $ctx, $lang));
			$this->store->saveChat($uid, $q, $res['answer'], $res['model'], 'ok', $now);
			return ['question' => $q, 'answer' => $res['answer'], 'model' => $res['model'], 'at' => $now];
		} catch (\Throwable $e) {
			$this->store->saveChat($uid, $q, '', '', 'error', $now);
			throw $e;
		}
	}

	// ---- manual weigh-ins ----------------------------------------------------------------------------------------
	public function addWeight(string $uid, array $in): array {
		$day = (string)($in['day'] ?? '') ?: $this->import->today($uid);
		$kg = str_replace(',', '.', (string)($in['weight'] ?? ''));
		$fat = str_replace(',', '.', (string)($in['bodyfat'] ?? ''));
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > $this->import->today($uid) || $day < '2000-01-01') {
			throw new \InvalidArgumentException('day');
		}
		if (!is_numeric($kg) || (float)$kg <= 20 || (float)$kg > 300) {
			throw new \InvalidArgumentException('weight');
		}
		if ($fat !== '' && (!is_numeric($fat) || (float)$fat < 2 || (float)$fat > 70)) {
			throw new \InvalidArgumentException('bodyfat');
		}
		$this->store->saveWeight($uid, $day, round((float)$kg, 2), $fat === '' ? null : round((float)$fat, 1), $this->time->getTime());
		$this->notify->dismiss($uid, 'nudge-weigh_in');
		return ['entries' => array_reverse($this->store->weights($uid))];
	}

	// ---- blood pressure and glucose readings -------------------------------------------------------------------------
	public function vitals(string $uid): array {
		$today = $this->import->today($uid);
		$rows = $this->store->days($uid, Insights::addDays($today, -400));
		$manual = array_values(array_filter($this->store->measures($uid, null, Insights::addDays($today, -400)), fn ($m) => $m['manual']));
		return ['stats' => Vitals::stats($rows, $this->store->measures($uid, null, Insights::addDays($today, -400)), $today), 'manual' => array_slice(array_reverse($manual), 0, 20)];
	}

	/** manual reading: kind bp (sys, dia, optional pulse) or glucose (value, unit mgdl|mmol, optional context); day + time */
	public function addMeasure(string $uid, array $in): array {
		$today = $this->import->today($uid);
		$day = (string)($in['day'] ?? '') ?: $today;
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > $today || $day < '2000-01-01') {
			throw new \InvalidArgumentException('day');
		}
		$time = (string)($in['time'] ?? '') ?: '12:00';
		if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
			throw new \InvalidArgumentException('time');
		}
		$ts = (new \DateTimeImmutable($day . ' ' . $time . ':00', new \DateTimeZone($this->settings->tz($uid))))->getTimestamp();
		$kind = (string)($in['kind'] ?? '');
		$num = fn ($k) => Ingest::number((string)($in[$k] ?? ''));
		if ($kind === 'bp') {
			$sys = $num('sys');
			$dia = $num('dia');
			$pulse = trim((string)($in['pulse'] ?? '')) === '' ? null : $num('pulse');
			if ($sys === null || $sys < 60 || $sys > 260) {
				throw new \InvalidArgumentException('sys');
			}
			if ($dia === null || $dia < 30 || $dia > 160 || $dia >= $sys) {
				throw new \InvalidArgumentException('dia');
			}
			if ($pulse !== null && ($pulse < 30 || $pulse > 220)) {
				throw new \InvalidArgumentException('pulse');
			}
			$m = ['kind' => 'bp', 'day' => $day, 'ts' => $ts, 'sys' => round($sys), 'dia' => round($dia), 'pulse' => $pulse === null ? null : round($pulse), 'value' => null, 'context' => null];
		} elseif ($kind === 'glucose') {
			$unit = (string)($in['unit'] ?? $this->settings->glucoseUnit($uid));
			$mg = Vitals::parseGlucose((string)($in['value'] ?? ''), $unit);
			if ($mg === null) {
				throw new \InvalidArgumentException('value');
			}
			$ctx = (string)($in['context'] ?? '');
			if ($ctx !== '' && !in_array($ctx, Vitals::GLUCOSE_CONTEXTS, true)) {
				throw new \InvalidArgumentException('context');
			}
			$m = ['kind' => 'glucose', 'day' => $day, 'ts' => $ts, 'sys' => null, 'dia' => null, 'pulse' => null, 'value' => $mg, 'context' => $ctx === '' ? null : $ctx];
		} else {
			throw new \InvalidArgumentException('kind');
		}
		$this->store->saveManualMeasure($uid, $m, $this->time->getTime());
		return $this->vitals($uid);
	}

	public function deleteMeasure(string $uid, int $id): array {
		if (!$this->store->deleteMeasure($uid, $id)) {
			throw new \DomainException('not_found');
		}
		return $this->vitals($uid);
	}

	public function deleteWeight(string $uid, int $id): array {
		if (!$this->store->deleteWeight($uid, $id)) {
			throw new \DomainException('not_found');
		}
		return ['entries' => array_reverse($this->store->weights($uid))];
	}

	// ---- on-demand AI functions ----------------------------------------------------------------------------------
	/** latest stored result per kind (check-up, doctor questions) */
	public function aiLatest(string $uid): array {
		$out = [];
		foreach (['checkup', 'doctorq'] as $k) {
			$c = $this->store->chats($uid, 1, $k)[0] ?? null;
			if ($c !== null && $c['status'] === 'ok') {
				$out[$k] = ['at' => $c['at'], 'model' => $c['model'], 'request' => $c['question'], 'result' => json_decode((string)$c['answer'], true)];
			}
		}
		return $out;
	}

	public function aiTask(string $uid, string $kind, array $in): array {
		if (!in_array($kind, AiTasks::KINDS, true)) {
			throw new \InvalidArgumentException('kind');
		}
		$now = $this->time->getTime();
		if (!$this->settings->aiConfigured() || !$this->settings->adminBool('ai_tasks')) {
			throw new \RuntimeException('ai_not_configured');
		}
		if (!Chat::allowed($this->store->chatTimes($uid, $now - 86400), $now, $this->settings->adminInt('ai_per_hour'), $this->settings->adminInt('ai_per_day'))) {
			throw new \OverflowException('rate_limited');
		}
		$rows = $this->store->days($uid);
		$workouts = $this->store->workouts($uid);
		$goals = $this->settings->goals($uid);
		$today = $this->import->today($uid);
		$lang = $this->settings->lang($uid);
		if ($kind === 'explain') {
			$key = (string)($in['key'] ?? '');
			$w = null;
			foreach (Insights::warnings($rows) as $x) {
				if ($x['key'] === $key) {
					$w = $x;
				}
			}
			if ($w === null) {
				throw new \InvalidArgumentException('key');
			}
			$messages = AiTasks::explainMessages(AiTasks::explainContext($w, $rows, $workouts), $lang);
			$request = 'explain:' . $key . ':' . $w['day'];
		} else {
			$days = (int)($in['days'] ?? 30);
			$days = in_array($days, [30, 90, 365], true) ? $days : 30;
			$ctx = AiTasks::periodContext($rows, $workouts, $goals, $days, $today);
			if (($labs = $this->labs->aiAggregate($uid)) !== null) {
				$ctx['lab_results'] = $labs; // only aggregates, only with the administrator's and the person's consent
			}
			if (($meds = $this->meds->aiAggregate($uid)) !== null) {
				$ctx['medications_and_supplements'] = $meds; // only with the person's own opt-in for this data
			}
			if ($kind === 'doctorq') {
				$lang = in_array((string)($in['lang'] ?? ''), Messages::LANGS, true) ? (string)$in['lang'] : $this->settings->reportLang($uid);
				$messages = AiTasks::doctorMessages($ctx, $lang);
			} else {
				$messages = AiTasks::checkupMessages($ctx, $lang);
			}
			$request = $kind . ':' . $days . ':' . $lang;
		}
		try {
			$res = $this->outbound->chat($messages);
			$clean = AiTasks::clean($kind, AiTasks::json($res['answer']));
			if ($clean === null) {
				throw new \RuntimeException('ai_empty');
			}
			$this->store->saveChat($uid, $request, (string)json_encode($clean, JSON_UNESCAPED_UNICODE), $res['model'], 'ok', $now, $kind);
			return ['kind' => $kind, 'request' => $request, 'result' => $clean, 'model' => $res['model'], 'at' => $now];
		} catch (\Throwable $e) {
			$this->store->saveChat($uid, $request, '', '', 'error', $now, $kind);
			throw $e;
		}
	}

	// ---- daily check-in and export -------------------------------------------------------------------------------
	public function checkins(string $uid): array {
		$today = $this->import->today($uid);
		$from = Insights::addDays($today, -89);
		$list = $this->store->checkins($uid, $from);
		$days = $this->store->days($uid, $from);
		$todayRow = null;
		foreach ($list as $c) {
			if ($c['day'] === $today) {
				$todayRow = $c;
			}
		}
		return ['today' => $today, 'entries' => array_slice($list, -30), 'todayEntry' => $todayRow, 'avg7' => Checkins::average($list, 7), 'link' => Checkins::sleepLink($days, $list)];
	}

	public function addCheckin(string $uid, array $in): array {
		$c = Checkins::clean($in, $this->import->today($uid));
		$this->store->saveCheckin($uid, $c['day'], $c['energy'], $c['note'], $this->time->getTime());
		return $this->checkins($uid);
	}

	public function deleteCheckin(string $uid, string $day): array {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
			throw new \InvalidArgumentException('day');
		}
		$this->store->deleteCheckin($uid, $day);
		return $this->checkins($uid);
	}

	/** everything stored for the person as one portable document (no AI chat history, no raw samples) */
	public function export(string $uid): array {
		return ['app' => 'healthcheck', 'exported_at' => gmdate('c'), 'units' => ['bp' => 'mmHg', 'glucose' => 'mg/dL', 'sleep' => 'minutes', 'lab_reports' => 'canonical unit of each analyte, see docs/LABS.md'],
			'days' => $this->store->days($uid), 'workouts' => $this->store->workouts($uid),
			'weights' => $this->store->weights($uid), 'measures' => $this->store->measures($uid), 'checkins' => $this->store->checkins($uid), 'lab_reports' => $this->labs->exportDoc($uid), 'medications' => $this->meds->exportDoc($uid), 'ai_reports' => $this->store->aiReports($uid, 100)];
	}

	public function deleteAll(string $uid, bool $calendar): array {
		$out = $this->store->deleteAll($uid) + $this->meds->deleteAll($uid);
		if ($calendar) {
			$out['calendar'] = $this->calendar->remove($uid);
		}
		foreach (['import_lock', 'failed', 'stale_notified', 'warn_sens', 'warn_notify', 'warn_webhook', 'warn_quiet_from', 'warn_quiet_to', 'warn_ep_notif', 'warn_ep_hook'] as $k) {
			$this->settings->del($uid, $k);
		}
		$this->android->unpair($uid);
		return $out;
	}
}
