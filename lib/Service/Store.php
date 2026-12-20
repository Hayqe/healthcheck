<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Service;

use OCA\HealthCheck\Domain\Aggregator;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** All database access. Every query is filtered by the user id: there is no cross-user read anywhere. */
class Store {
	private const INT = ['steps', 'distance_m', 'cycling_m', 'flights', 'active_kcal', 'hr_min', 'hr_avg', 'hr_max', 'sleep_total', 'sleep_deep',
		'sleep_rem', 'sleep_core', 'sleep_awake', 'sleep_start', 'sleep_end', 'bp_n', 'sleep_inbed'];
	private const FLOAT = ['resting_hr', 'spo2_avg', 'spo2_min', 'hrv', 'vo2max', 'weight', 'bmi', 'bodyfat', 'bp_sys', 'bp_dia', 'glucose_avg', 'glucose_min', 'glucose_max'];

	public function __construct(private IDBConnection $db) {
	}

	private static function dayRow(array $r): array {
		$o = ['day' => (string)$r['day']];
		foreach (self::INT as $c) {
			$o[$c] = ($r[$c] ?? null) === null ? null : (int)$r[$c];
		}
		foreach (self::FLOAT as $c) {
			$o[$c] = ($r[$c] ?? null) === null ? null : round((float)$r[$c], 4);
		}
		$o['src'] = $r['src'];
		$o['sleep_seg'] = ($r['sleep_seg'] ?? null) === null || $r['sleep_seg'] === '' ? null : (string)$r['sleep_seg'];
		return $o;
	}

	/** replaces the days first..last of the export (idempotent: same export twice gives the same table) */
	public function replaceDays(string $uid, array $days): int {
		if ($days === []) {
			return 0;
		}
		$keys = array_keys($days);
		$first = (string)$keys[0];
		$last = (string)end($keys);
		$this->db->beginTransaction();
		try {
			$q = $this->db->getQueryBuilder();
			$q->delete('hc_day')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->gte('day', $q->createNamedParameter($first)))
				->andWhere($q->expr()->lte('day', $q->createNamedParameter($last)))
				->executeStatement();
			$ins = $this->db->getQueryBuilder();
			$ins->insert('hc_day')->setValue('uid', $ins->createParameter('uid'))->setValue('day', $ins->createParameter('day'));
			foreach (Aggregator::COLUMNS as $c) {
				$ins->setValue($c, $ins->createParameter($c));
			}
			foreach ($days as $day => $row) {
				$ins->setParameter('uid', $uid)->setParameter('day', (string)$day);
				foreach (Aggregator::COLUMNS as $c) {
					$v = $row[$c] ?? null;
					$type = $v === null ? IQueryBuilder::PARAM_NULL : (in_array($c, self::INT, true) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
					$ins->setParameter($c, $v === null ? null : (in_array($c, self::INT, true) ? (int)$v : (string)$v), $type);
				}
				$ins->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return count($days);
	}

	/**
	 * Workouts of a full export replace the stored ones of the days that export covers ([$fromDay, $toDay], the same
	 * range as replaceDays). Workouts outside of it stay: an older or shorter export (e.g. a Health Connect file next
	 * to the Apple history) must not wipe the rest.
	 */
	public function replaceWorkouts(string $uid, array $workouts, string $fromDay, string $toDay): int {
		$this->db->beginTransaction();
		try {
			$q = $this->db->getQueryBuilder();
			$q->delete('hc_workout')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->gte('day', $q->createNamedParameter($fromDay)))
				->andWhere($q->expr()->lte('day', $q->createNamedParameter($toDay)));
			$q->executeStatement();
			foreach ($workouts as $w) {
				$i = $this->db->getQueryBuilder();
				$i->insert('hc_workout')->values([
					'uid' => $i->createNamedParameter($uid),
					'wkey' => $i->createNamedParameter($w['wkey']),
					'day' => $i->createNamedParameter($w['day']),
					'activity' => $i->createNamedParameter(substr((string)$w['activity'], 0, 64)),
					'source' => $i->createNamedParameter(substr((string)$w['source'], 0, 64)),
					'start_ts' => $i->createNamedParameter((int)$w['start_ts'], IQueryBuilder::PARAM_INT),
					'end_ts' => $i->createNamedParameter((int)$w['end_ts'], IQueryBuilder::PARAM_INT),
					'duration_min' => $i->createNamedParameter((string)(float)$w['duration_min']),
					'distance_m' => $i->createNamedParameter($w['distance_m'] === null ? null : (int)$w['distance_m'], $w['distance_m'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
					'kcal' => $i->createNamedParameter($w['kcal'] === null ? null : (int)$w['kcal'], $w['kcal'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
					'hr_avg' => $i->createNamedParameter($w['hr_avg'] === null ? null : (string)$w['hr_avg'], $w['hr_avg'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				])->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return count($workouts);
	}

	/** @return list<array> ascending */
	public function days(string $uid, ?string $from = null, ?string $to = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_day')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		if ($to !== null) {
			$q->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)));
		}
		$q->orderBy('day', 'ASC');
		$res = $q->executeQuery();
		$out = [];
		while ($r = $res->fetch()) {
			$out[] = self::dayRow($r);
		}
		$res->closeCursor();
		return $this->withMeasures($uid, $this->withManualWeights($uid, $out, $from, $to), $from, $to);
	}

	/**
	 * Daily blood pressure / glucose values come from the single readings (hc_measure) whenever a day has any: an
	 * export, a CSV, the daily push and manual entries can each add readings to the same day, and the day shows the
	 * mean of all of them (the same reading from two sources counts once, see measures()).
	 */
	private function withMeasures(string $uid, array $rows, ?string $from, ?string $to): array {
		$byDay = [];
		foreach ($this->measures($uid, null, $from, $to) as $m) {
			$byDay[$m['day']][] = $m;
		}
		if ($byDay === []) {
			return $rows;
		}
		$idx = [];
		foreach ($rows as $i => $r) {
			$idx[$r['day']] = $i;
		}
		foreach ($byDay as $day => $ms) {
			if (!isset($idx[$day])) {
				$rows[] = ['day' => (string)$day] + array_fill_keys(Aggregator::COLUMNS, null);
				$idx[$day] = count($rows) - 1;
			}
			$i = $idx[$day];
			$bp = array_values(array_filter($ms, fn ($m) => $m['kind'] === 'bp'));
			$gl = array_values(array_filter($ms, fn ($m) => $m['kind'] === 'glucose'));
			if ($bp !== []) {
				$rows[$i]['bp_sys'] = round(array_sum(array_column($bp, 'sys')) / count($bp), 1);
				$rows[$i]['bp_dia'] = round(array_sum(array_column($bp, 'dia')) / count($bp), 1);
				$rows[$i]['bp_n'] = count($bp);
			}
			if ($gl !== []) {
				$v = array_column($gl, 'value');
				$rows[$i]['glucose_avg'] = round(array_sum($v) / count($v), 1);
				$rows[$i]['glucose_min'] = round(min($v), 1);
				$rows[$i]['glucose_max'] = round(max($v), 1);
			}
		}
		usort($rows, fn ($a, $b) => strcmp($a['day'], $b['day']));
		return $rows;
	}

	/**
	 * Single blood pressure / glucose readings, oldest first. Readings of different sources at the same time with the
	 * same values (an app and a sync tool writing the same measurement) are shown once.
	 * @return list<array{id:int,kind:string,day:string,ts:int,sys:?float,dia:?float,pulse:?float,value:?float,context:?string,source:?string,manual:bool}>
	 */
	public function measures(string $uid, ?string $kind = null, ?string $from = null, ?string $to = null, bool $manualOnly = false): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_measure')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		if ($kind !== null) {
			$q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
		}
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		if ($to !== null) {
			$q->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)));
		}
		if ($manualOnly) {
			$q->andWhere($q->expr()->eq('manual', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		}
		$q->orderBy('ts', 'ASC')->addOrderBy('manual', 'DESC');
		$res = $q->executeQuery();
		$out = [];
		$f = fn ($v) => $v === null ? null : round((float)$v, 1);
		while ($r = $res->fetch()) {
			$m = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'day' => (string)$r['day'], 'ts' => (int)$r['ts'], 'sys' => $f($r['sys']), 'dia' => $f($r['dia']),
				'pulse' => $f($r['pulse']), 'value' => $f($r['value']), 'context' => $r['context'] === null ? null : (string)$r['context'],
				'source' => $r['source'] === null ? null : (string)$r['source'], 'manual' => (int)$r['manual'] === 1];
			$dup = false;
			for ($j = count($out) - 1; $j >= 0 && $out[$j]['ts'] >= $m['ts'] - 120; $j--) {
				if ($out[$j]['kind'] === $m['kind'] && $out[$j]['sys'] === $m['sys'] && $out[$j]['dia'] === $m['dia'] && $out[$j]['value'] === $m['value']) {
					$dup = true;
					break;
				}
			}
			if (!$dup) {
				$out[] = $m;
			}
		}
		$res->closeCursor();
		return $out;
	}

	/**
	 * Stores imported readings. $replaceFrom/$replaceTo: an import of a whole export first removes the imported (not
	 * manual) readings of those days. Existing readings with the same key are kept (idempotent re-import).
	 * @return int number of new readings
	 */
	public function saveMeasures(string $uid, array $list, ?string $replaceFrom = null, ?string $replaceTo = null, int $now = 0): int {
		$this->db->beginTransaction();
		try {
			if ($replaceFrom !== null && $replaceTo !== null) {
				$d = $this->db->getQueryBuilder();
				$d->delete('hc_measure')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))
					->andWhere($d->expr()->eq('manual', $d->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
					->andWhere($d->expr()->gte('day', $d->createNamedParameter($replaceFrom)))
					->andWhere($d->expr()->lte('day', $d->createNamedParameter($replaceTo)))
					->executeStatement();
			}
			$have = [];
			foreach (array_chunk(array_column($list, 'mkey'), 500) as $chunk) {
				$q = $this->db->getQueryBuilder();
				$q->select('mkey')->from('hc_measure')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
					->andWhere($q->expr()->in('mkey', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
				foreach ($q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) as $k) {
					$have[$k] = true;
				}
			}
			$n = 0;
			foreach ($list as $m) {
				if (isset($have[$m['mkey']])) {
					continue;
				}
				$have[$m['mkey']] = true;
				$this->insertMeasure($uid, $m, false, $now);
				$n++;
			}
			$this->db->commit();
			return $n;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function insertMeasure(string $uid, array $m, bool $manual, int $now): int {
		$fl = fn ($v) => $v === null ? null : (string)(float)$v;
		$ty = fn ($v) => $v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR;
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_measure')->values([
			'uid' => $q->createNamedParameter($uid), 'mkey' => $q->createNamedParameter($m['mkey']), 'kind' => $q->createNamedParameter($m['kind']),
			'day' => $q->createNamedParameter($m['day']), 'ts' => $q->createNamedParameter((int)$m['ts'], IQueryBuilder::PARAM_INT),
			'sys' => $q->createNamedParameter($fl($m['sys'] ?? null), $ty($m['sys'] ?? null)), 'dia' => $q->createNamedParameter($fl($m['dia'] ?? null), $ty($m['dia'] ?? null)),
			'pulse' => $q->createNamedParameter($fl($m['pulse'] ?? null), $ty($m['pulse'] ?? null)), 'value' => $q->createNamedParameter($fl($m['value'] ?? null), $ty($m['value'] ?? null)),
			'context' => $q->createNamedParameter($m['context'] ?? null, ($m['context'] ?? null) === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
			'source' => $q->createNamedParameter(mb_substr((string)($m['source'] ?? ''), 0, 64)),
			'manual' => $q->createNamedParameter($manual ? 1 : 0, IQueryBuilder::PARAM_INT), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	/** a manual reading (blood pressure or glucose); same kind and minute replaces the older manual entry */
	public function saveManualMeasure(string $uid, array $m, int $now): int {
		$m['source'] = 'manual';
		$m['mkey'] = Aggregator::measureKey($m['kind'], (int)$m['ts'], 'manual');
		$d = $this->db->getQueryBuilder();
		$d->delete('hc_measure')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('mkey', $d->createNamedParameter($m['mkey'])))->executeStatement();
		return $this->insertMeasure($uid, $m, true, $now);
	}

	public function deleteMeasure(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		return $q->delete('hc_measure')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('manual', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))->executeStatement() > 0;
	}

	/**
	 * Partial import (CSV): only the columns that have a value in the new rows are written, everything else of the
	 * stored day stays. Importing the same file twice gives the same table.
	 */
	public function mergeColumns(string $uid, array $days): int {
		foreach ($days as $day => $new) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from('hc_day')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('day', $q->createNamedParameter((string)$day)));
			$old = $q->executeQuery()->fetch();
			$row = $old === false ? array_fill_keys(Aggregator::COLUMNS, null) : self::dayRow($old);
			foreach (Aggregator::COLUMNS as $c) {
				if (($new[$c] ?? null) !== null && $c !== 'src') {
					$row[$c] = $new[$c];
				}
			}
			$row['src'] ??= $new['src'] ?? 'csv';
			unset($row['day']);
			$this->replaceDays($uid, [$day => $row]);
		}
		return count($days);
	}

	/** manual weigh-ins win over imported values of the same day (and add days without other data) */
	private function withManualWeights(string $uid, array $rows, ?string $from, ?string $to): array {
		$manual = $this->weights($uid, $from, $to);
		if ($manual === []) {
			return $rows;
		}
		$idx = [];
		foreach ($rows as $i => $r) {
			$idx[$r['day']] = $i;
		}
		foreach ($manual as $m) {
			if (!isset($idx[$m['day']])) {
				$rows[] = ['day' => $m['day']] + array_fill_keys(Aggregator::COLUMNS, null);
				$idx[$m['day']] = count($rows) - 1;
			}
			$i = $idx[$m['day']];
			$rows[$i]['weight'] = $m['weight'];
			if ($m['bodyfat'] !== null) {
				$rows[$i]['bodyfat'] = round($m['bodyfat'] / 100, 4);
			}
			$rows[$i]['weight_src'] = 'manual';
		}
		usort($rows, fn ($a, $b) => strcmp($a['day'], $b['day']));
		return $rows;
	}

	/** @return list<array{id:int,day:string,weight:float,bodyfat:?float,createdAt:int}> bodyfat in percent */
	public function weights(string $uid, ?string $from = null, ?string $to = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_weight')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		if ($to !== null) {
			$q->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)));
		}
		$q->orderBy('day', 'ASC');
		return array_map(fn ($r) => ['id' => (int)$r['id'], 'day' => $r['day'], 'weight' => round((float)$r['weight'], 2),
			'bodyfat' => $r['bodyfat'] === null ? null : round((float)$r['bodyfat'], 1), 'createdAt' => (int)$r['created_at']], $q->executeQuery()->fetchAll());
	}

	/** one manual weigh-in per day: insert or replace */
	public function saveWeight(string $uid, string $day, float $kg, ?float $fatPct, int $now): void {
		$this->db->beginTransaction();
		try {
			$d = $this->db->getQueryBuilder();
			$d->delete('hc_weight')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('day', $d->createNamedParameter($day)))->executeStatement();
			$q = $this->db->getQueryBuilder();
			$q->insert('hc_weight')->values([
				'uid' => $q->createNamedParameter($uid), 'day' => $q->createNamedParameter($day), 'weight' => $q->createNamedParameter((string)$kg),
				'bodyfat' => $q->createNamedParameter($fatPct === null ? null : (string)$fatPct, $fatPct === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function deleteWeight(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		return $q->delete('hc_weight')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement() > 0;
	}

	/** @return list<array> ascending by start */
	public function workouts(string $uid, ?string $from = null, ?string $to = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_workout')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		if ($to !== null) {
			$q->andWhere($q->expr()->lte('day', $q->createNamedParameter($to)));
		}
		$q->orderBy('start_ts', 'ASC');
		$res = $q->executeQuery();
		$out = [];
		while ($r = $res->fetch()) {
			$out[] = ['wkey' => $r['wkey'], 'day' => $r['day'], 'activity' => $r['activity'], 'source' => $r['source'], 'start_ts' => (int)$r['start_ts'],
				'end_ts' => (int)$r['end_ts'], 'duration_min' => round((float)$r['duration_min'], 1), 'distance_m' => $r['distance_m'] === null ? null : (int)$r['distance_m'],
				'kcal' => $r['kcal'] === null ? null : (int)$r['kcal'], 'hr_avg' => $r['hr_avg'] === null ? null : round((float)$r['hr_avg'], 1)];
		}
		$res->closeCursor();
		return $out;
	}

	public function counts(string $uid): array {
		$c = [];
		foreach (['hc_day' => 'days', 'hc_workout' => 'workouts', 'hc_import' => 'imports', 'hc_ai' => 'reports', 'hc_chat' => 'chats', 'hc_checkin' => 'checkins', 'hc_measure' => 'measures', 'hc_share' => 'shares'] as $t => $k) {
			$q = $this->db->getQueryBuilder();
			$q->select($q->func()->count('*', 'n'))->from($t)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
			$c[$k] = (int)$q->executeQuery()->fetchOne();
		}
		return $c;
	}

	// ---- import log ---------------------------------------------------------------------------------------------
	public function importStart(string $uid, string $name, int $fileId, int $size, string $trigger, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_import')->values([
			'uid' => $q->createNamedParameter($uid), 'file_name' => $q->createNamedParameter(mb_substr($name, 0, 255)),
			'file_id' => $q->createNamedParameter($fileId, IQueryBuilder::PARAM_INT), 'file_size' => $q->createNamedParameter($size, IQueryBuilder::PARAM_INT),
			'trigger_kind' => $q->createNamedParameter($trigger), 'status' => $q->createNamedParameter('running'),
			'started_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	public function importFinish(int $id, array $f): void {
		$q = $this->db->getQueryBuilder();
		$q->update('hc_import')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		foreach ($f as $k => $v) {
			$q->set($k, $q->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : ($v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
		}
		$q->executeStatement();
	}

	public function imports(string $uid, int $limit = 10): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_import')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('started_at', 'DESC')->setMaxResults($limit);
		$rows = $q->executeQuery()->fetchAll();
		return array_map(fn ($r) => [
			'id' => (int)$r['id'], 'file' => $r['file_name'], 'size' => (int)$r['file_size'], 'trigger' => $r['trigger_kind'], 'status' => $r['status'],
			'startedAt' => (int)$r['started_at'], 'finishedAt' => $r['finished_at'] === null ? null : (int)$r['finished_at'],
			'durationMs' => $r['duration_ms'] === null ? null : (int)$r['duration_ms'], 'peakMb' => $r['peak_mb'] === null ? null : (int)$r['peak_mb'],
			'records' => $r['records'] === null ? null : (int)$r['records'], 'days' => $r['days'] === null ? null : (int)$r['days'],
			'workouts' => $r['workouts'] === null ? null : (int)$r['workouts'], 'firstDay' => $r['first_day'], 'lastDay' => $r['last_day'],
			'exportDate' => $r['export_date'], 'message' => $r['message'],
		], $rows);
	}

	public function lastOkImport(string $uid): ?array {
		foreach ($this->imports($uid, 20) as $i) {
			if ($i['status'] === 'ok') {
				return $i;
			}
		}
		return null;
	}

	// ---- AI reports (also the agent's memory) -------------------------------------------------------------------
	public function saveAi(string $uid, array $r, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_ai')->values([
			'uid' => $q->createNamedParameter($uid), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'period_from' => $q->createNamedParameter($r['period_from'] ?? null), 'period_to' => $q->createNamedParameter($r['period_to'] ?? null),
			'lang' => $q->createNamedParameter($r['lang'] ?? null), 'model' => $q->createNamedParameter(mb_substr((string)($r['model'] ?? ''), 0, 100)),
			'summary' => $q->createNamedParameter($r['summary'] ?? ''), 'tips' => $q->createNamedParameter(json_encode($r['tips'] ?? [], JSON_UNESCAPED_UNICODE)),
			'doctor' => $q->createNamedParameter($r['doctor'] ?? ''), 'doctor_lang' => $q->createNamedParameter($r['doctor_lang'] ?? null), 'plan' => $q->createNamedParameter($r['plan'] === null ? null : json_encode($r['plan'], JSON_UNESCAPED_UNICODE)),
			'evaluation' => $q->createNamedParameter(($r['evaluation'] ?? null) === null ? null : json_encode($r['evaluation'], JSON_UNESCAPED_UNICODE)),
			'report_path' => $q->createNamedParameter($r['report_path'] ?? null),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	public function aiReports(string $uid, int $limit = 5): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_ai')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);
		$rows = $q->executeQuery()->fetchAll();
		return array_map(fn ($r) => [
			'id' => (int)$r['id'], 'createdAt' => (int)$r['created_at'], 'from' => $r['period_from'], 'to' => $r['period_to'], 'lang' => $r['lang'],
			'model' => $r['model'], 'summary' => (string)$r['summary'], 'tips' => json_decode((string)$r['tips'], true) ?: [], 'doctor' => (string)$r['doctor'], 'doctorLang' => $r['doctor_lang'] ?? null,
			'plan' => $r['plan'] === null ? null : json_decode((string)$r['plan'], true), 'evaluation' => $r['evaluation'] === null ? null : json_decode((string)$r['evaluation'], true),
			'reportPath' => $r['report_path'],
		], $rows);
	}

	// ---- chat ---------------------------------------------------------------------------------------------------
	public function chatTimes(string $uid, int $since): array {
		$q = $this->db->getQueryBuilder();
		$q->select('created_at')->from('hc_chat')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gt('created_at', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		return array_map('intval', $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
	}

	/** @return list<array{day:string,energy:int,note:?string}> oldest first */
	public function checkins(string $uid, ?string $from = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('day', 'energy', 'note')->from('hc_checkin')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('day', 'ASC');
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		return array_map(fn ($r) => ['day' => (string)$r['day'], 'energy' => (int)$r['energy'], 'note' => $r['note'] === null ? null : (string)$r['note']], $q->executeQuery()->fetchAll());
	}

	public function saveCheckin(string $uid, string $day, int $energy, ?string $note, int $now): void {
		$d = $this->db->getQueryBuilder();
		$d->delete('hc_checkin')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('day', $d->createNamedParameter($day)))->executeStatement();
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_checkin')->values(['uid' => $q->createNamedParameter($uid), 'day' => $q->createNamedParameter($day), 'energy' => $q->createNamedParameter($energy, IQueryBuilder::PARAM_INT),
			'note' => $q->createNamedParameter($note), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
	}

	public function deleteCheckin(string $uid, string $day): int {
		$q = $this->db->getQueryBuilder();
		return $q->delete('hc_checkin')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('day', $q->createNamedParameter($day)))->executeStatement();
	}

	// ---- Habit Lab: lifestyle tags per day -------------------------------------------------------------------------
	/** @return array<string,list<string>> day => tags, for days from $from on */
	public function habits(string $uid, ?string $from = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('day', 'tag')->from('hc_habit')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('day', 'ASC')->addOrderBy('tag', 'ASC');
		if ($from !== null) {
			$q->andWhere($q->expr()->gte('day', $q->createNamedParameter($from)));
		}
		$out = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$out[(string)$r['day']][] = (string)$r['tag'];
		}
		return $out;
	}

	/** replaces the tags of one day (an empty list removes them all) */
	public function setHabits(string $uid, string $day, array $tags, int $now): void {
		$d = $this->db->getQueryBuilder();
		$d->delete('hc_habit')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('day', $d->createNamedParameter($day)))->executeStatement();
		foreach (array_values(array_unique($tags)) as $tag) {
			$q = $this->db->getQueryBuilder();
			$q->insert('hc_habit')->values(['uid' => $q->createNamedParameter($uid), 'day' => $q->createNamedParameter($day), 'tag' => $q->createNamedParameter((string)$tag),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
		}
	}

	// ---- lab results ------------------------------------------------------------------------------------------------
	/** @return list<array{id:int,day:string,lab:?string,note:?string,createdAt:int,updatedAt:int,results:list<array>}> oldest first */
	public function labReports(string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_lab_report')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('day', 'ASC')->addOrderBy('id', 'ASC');
		$reports = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$reports[(int)$r['id']] = ['id' => (int)$r['id'], 'day' => (string)$r['day'], 'lab' => $r['lab'] === null ? null : (string)$r['lab'], 'note' => $r['note'] === null ? null : (string)$r['note'],
				'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'], 'results' => []];
		}
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_lab_result')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'ASC');
		foreach ($q->executeQuery()->fetchAll() as $r) {
			if (isset($reports[(int)$r['report_id']])) {
				$reports[(int)$r['report_id']]['results'][] = ['id' => (int)$r['id'], 'analyte' => (string)$r['analyte'], 'value' => (float)$r['value'], 'unit' => (string)$r['unit'],
					'refLow' => $r['ref_low'] === null ? null : (float)$r['ref_low'], 'refHigh' => $r['ref_high'] === null ? null : (float)$r['ref_high']];
			}
		}
		return array_values($reports);
	}

	public function labReportCount(string $uid): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*', 'n'))->from('hc_lab_report')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		return (int)$q->executeQuery()->fetchOne();
	}

	/** inserts (id = null) or replaces a report with its results; returns the id, or null if the id is not the user's */
	public function saveLabReport(string $uid, ?int $id, array $rep, int $now): ?int {
		if ($id === null) {
			$q = $this->db->getQueryBuilder();
			$q->insert('hc_lab_report')->values(['uid' => $q->createNamedParameter($uid), 'day' => $q->createNamedParameter($rep['day']), 'lab' => $q->createNamedParameter($rep['lab']),
				'note' => $q->createNamedParameter($rep['note']), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
			$id = (int)$q->getLastInsertId();
		} else {
			$q = $this->db->getQueryBuilder();
			$n = $q->update('hc_lab_report')->set('day', $q->createNamedParameter($rep['day']))->set('lab', $q->createNamedParameter($rep['lab']))->set('note', $q->createNamedParameter($rep['note']))
				->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			if ($n === 0) {
				return null;
			}
			$d = $this->db->getQueryBuilder();
			$d->delete('hc_lab_result')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('report_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		foreach ($rep['results'] as $r) {
			$q = $this->db->getQueryBuilder();
			$q->insert('hc_lab_result')->values(['uid' => $q->createNamedParameter($uid), 'report_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT), 'day' => $q->createNamedParameter($rep['day']),
				'analyte' => $q->createNamedParameter($r['analyte']), 'value' => $q->createNamedParameter((string)(float)$r['value'], IQueryBuilder::PARAM_STR), 'unit' => $q->createNamedParameter($r['unit']),
				'ref_low' => $q->createNamedParameter($r['refLow'] === null ? null : (string)(float)$r['refLow'], $r['refLow'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'ref_high' => $q->createNamedParameter($r['refHigh'] === null ? null : (string)(float)$r['refHigh'], $r['refHigh'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)])->executeStatement();
		}
		return $id;
	}

	public function deleteLabReport(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		$n = $q->delete('hc_lab_report')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$d = $this->db->getQueryBuilder();
		$d->delete('hc_lab_result')->where($d->expr()->eq('uid', $d->createNamedParameter($uid)))->andWhere($d->expr()->eq('report_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		return $n > 0;
	}

	/** number of AI calls (chat and tasks) of all users since a time; counts only */
	public function chatCountSince(int $since): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*', 'n'))->from('hc_chat')->where($q->expr()->gt('created_at', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		return (int)$q->executeQuery()->fetchOne();
	}

	public function saveChat(string $uid, string $question, string $answer, string $model, string $status, int $now, string $kind = 'chat'): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_chat')->values([
			'uid' => $q->createNamedParameter($uid), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'question' => $q->createNamedParameter($question), 'answer' => $q->createNamedParameter($answer),
			'model' => $q->createNamedParameter($model), 'status' => $q->createNamedParameter($status), 'kind' => $q->createNamedParameter($kind),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	public function chats(string $uid, int $limit = 20, string $kind = 'chat'): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_chat')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);
		return array_map(fn ($r) => ['id' => (int)$r['id'], 'at' => (int)$r['created_at'], 'question' => $r['question'], 'answer' => $r['answer'], 'model' => $r['model'], 'status' => $r['status']],
			$q->executeQuery()->fetchAll());
	}

	// ---- raw samples from the phone ------------------------------------------------------------------------------
	/** inserts samples that are not stored yet; returns the number of new ones */
	public function insertRaw(string $uid, array $samples, int $now): int {
		if ($samples === []) {
			return 0;
		}
		$hashes = array_map(fn ($s) => $s['hash'], $samples);
		$have = [];
		foreach (array_chunk($hashes, 500) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('hash', 'value')->from('hc_raw')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->in('hash', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($q->executeQuery()->fetchAll() as $h) {
				$have[$h['hash']] = (string)$h['value'];
			}
		}
		$n = 0;
		$this->db->beginTransaction();
		try {
			foreach ($samples as $s) {
				if (isset($have[$s['hash']])) {
					// one value per slot (Android hourly buckets, day values): a changed value replaces the stored one
					if (!empty($s['upsert']) && $have[$s['hash']] !== mb_substr($s['value'], 0, 64)) {
						$u = $this->db->getQueryBuilder();
						$u->update('hc_raw')->set('value', $u->createNamedParameter(mb_substr($s['value'], 0, 64)))->set('created_at', $u->createNamedParameter($now, IQueryBuilder::PARAM_INT))
							->where($u->expr()->eq('uid', $u->createNamedParameter($uid)))->andWhere($u->expr()->eq('hash', $u->createNamedParameter($s['hash'])))->executeStatement();
						$have[$s['hash']] = mb_substr($s['value'], 0, 64);
						$n++;
					}
					continue;
				}
				$have[$s['hash']] = mb_substr($s['value'], 0, 64);
				$q = $this->db->getQueryBuilder();
				$q->insert('hc_raw')->values([
					'uid' => $q->createNamedParameter($uid), 'hash' => $q->createNamedParameter($s['hash']), 'type' => $q->createNamedParameter($s['hk']),
					'start_ts' => $q->createNamedParameter($s['start'], IQueryBuilder::PARAM_INT), 'end_ts' => $q->createNamedParameter($s['end'], IQueryBuilder::PARAM_INT),
					'value' => $q->createNamedParameter(mb_substr($s['value'], 0, 64)), 'unit' => $q->createNamedParameter(mb_substr($s['unit'], 0, 16)),
					'source' => $q->createNamedParameter($s['source']), 'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
				$n++;
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $n;
	}

	/** @return list<array{type:string,start_ts:int,end_ts:int,value:string,unit:?string,source:?string}> */
	public function raw(string $uid, int $from, int $to): array {
		$q = $this->db->getQueryBuilder();
		$q->select('type', 'start_ts', 'end_ts', 'value', 'unit', 'source')->from('hc_raw')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('start_ts', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->lte('start_ts', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		return $q->executeQuery()->fetchAll();
	}

	/**
	 * Merges daily rows computed from phone samples. A row that came from the phone before is replaced (the raw data
	 * only grows); a row from a zip import is only completed: empty columns are filled, sums take the larger value,
	 * heart rate min/max are widened. The next zip import overwrites everything again.
	 */
	public function mergeDays(string $uid, array $days): array {
		$stat = ['inserted' => 0, 'replaced' => 0, 'completed' => 0];
		$sums = ['steps', 'distance_m', 'cycling_m', 'flights', 'active_kcal'];
		foreach ($days as $day => $new) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from('hc_day')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('day', $q->createNamedParameter((string)$day)));
			$old = $q->executeQuery()->fetch();
			if ($old === false) {
				$this->replaceDays($uid, [$day => ['src' => 'shortcut'] + $new]);
				$stat['inserted']++;
				continue;
			}
			$old = self::dayRow($old);
			if ($old['src'] === 'shortcut') {
				$row = ['src' => 'shortcut'] + $new;
				$stat['replaced']++;
			} else {
				$row = $old;
				foreach (Aggregator::COLUMNS as $c) {
					$nv = $new[$c] ?? null;
					if ($nv === null || $c === 'src') {
						continue;
					}
					if ($row[$c] === null) {
						$row[$c] = $nv;
					} elseif (in_array($c, $sums, true)) {
						$row[$c] = max((int)$row[$c], (int)$nv);
					} elseif ($c === 'hr_min') {
						$row[$c] = min((int)$row[$c], (int)$nv);
					} elseif ($c === 'hr_max') {
						$row[$c] = max((int)$row[$c], (int)$nv);
					}
				}
				unset($row['day']);
				$stat['completed']++;
			}
			$this->replaceDays($uid, [$day => $row]);
		}
		return $stat;
	}

	/**
	 * Stores workouts: an existing workout starting within 2 minutes is updated when it comes from the same source or
	 * from an Android sync (re-sending a corrected workout replaces stale values); a workout of another source stays.
	 * @return array{added:list<array>,updated:list<array>}
	 */
	public function addWorkouts(string $uid, array $workouts): array {
		$added = [];
		$updated = [];
		foreach ($workouts as $w) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from('hc_workout')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->gte('start_ts', $q->createNamedParameter($w['start_ts'] - 120, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->lte('start_ts', $q->createNamedParameter($w['start_ts'] + 120, IQueryBuilder::PARAM_INT)))
				->orderBy('start_ts', 'ASC')->setMaxResults(1);
			$res = $q->executeQuery();
			$old = $res->fetch();
			$res->closeCursor();
			if (is_array($old)) {
				$oldSource = (string)($old['source'] ?? '');
				if ($oldSource !== (string)$w['source'] && !str_starts_with($oldSource, 'Health Connect · ')) {
					continue; // a workout of another source (shortcut, import) stays as it is
				}
				$u = $this->db->getQueryBuilder();
				$u->update('hc_workout')->where($u->expr()->eq('id', $u->createNamedParameter((int)$old['id'], IQueryBuilder::PARAM_INT)));
				$u->set('day', $u->createNamedParameter((string)$w['day']));
				$u->set('activity', $u->createNamedParameter(substr((string)$w['activity'], 0, 64)));
				$u->set('source', $u->createNamedParameter(substr((string)$w['source'], 0, 64)));
				$u->set('end_ts', $u->createNamedParameter((int)$w['end_ts'], IQueryBuilder::PARAM_INT));
				$u->set('duration_min', $u->createNamedParameter((string)(float)$w['duration_min']));
				foreach (['distance_m', 'kcal', 'hr_avg'] as $f) {
					if (($w[$f] ?? null) !== null) {
						$u->set($f, $u->createNamedParameter((int)$w[$f], IQueryBuilder::PARAM_INT));
					}
				}
				$u->executeStatement();
				$updated[] = $w;
				continue;
			}
			$i = $this->db->getQueryBuilder();
			$i->insert('hc_workout')->values([
				'uid' => $i->createNamedParameter($uid), 'wkey' => $i->createNamedParameter($w['wkey']), 'day' => $i->createNamedParameter($w['day']),
				'activity' => $i->createNamedParameter($w['activity']), 'source' => $i->createNamedParameter($w['source']),
				'start_ts' => $i->createNamedParameter($w['start_ts'], IQueryBuilder::PARAM_INT), 'end_ts' => $i->createNamedParameter($w['end_ts'], IQueryBuilder::PARAM_INT),
				'duration_min' => $i->createNamedParameter((string)$w['duration_min']),
				'distance_m' => $i->createNamedParameter($w['distance_m'] === null ? null : (int)$w['distance_m'], $w['distance_m'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'kcal' => $i->createNamedParameter($w['kcal'] === null ? null : (int)$w['kcal'], $w['kcal'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'hr_avg' => $i->createNamedParameter(isset($w['hr_avg']) ? (int)$w['hr_avg'] : null, isset($w['hr_avg']) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL),
			])->executeStatement();
			$added[] = $w;
		}
		return ['added' => $added, 'updated' => $updated];
	}

	/** last day that has any imported or pushed data */
	public function lastDataDay(string $uid): ?string {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->max('day'))->from('hc_day')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		$v = $q->executeQuery()->fetchOne();
		return $v === false || $v === null ? null : (string)$v;
	}

	// ---- share links ----------------------------------------------------------------------------------------------
	private static function shareRow(array $r): array {
		return ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'label' => $r['label'] === null ? null : (string)$r['label'],
			'scopes' => array_values(array_filter(explode(',', (string)$r['scopes']))), 'lang' => $r['lang'], 'days' => (int)$r['days'],
			'pw_hash' => $r['pw_hash'] === null || $r['pw_hash'] === '' ? null : (string)$r['pw_hash'], 'created_at' => (int)$r['created_at'], 'expires_at' => (int)$r['expires_at'],
			'revoked_at' => $r['revoked_at'] === null ? null : (int)$r['revoked_at'], 'last_access' => $r['last_access'] === null ? null : (int)$r['last_access'],
			'access_count' => (int)$r['access_count']];
	}

	public function createShare(string $uid, string $tokenHash, array $c, ?string $pwHash, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_share')->values([
			'uid' => $q->createNamedParameter($uid), 'token_hash' => $q->createNamedParameter($tokenHash), 'label' => $q->createNamedParameter($c['label']),
			'scopes' => $q->createNamedParameter(implode(',', $c['scopes'])), 'lang' => $q->createNamedParameter($c['lang']),
			'days' => $q->createNamedParameter((int)$c['days'], IQueryBuilder::PARAM_INT), 'pw_hash' => $q->createNamedParameter($pwHash),
			'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'expires_at' => $q->createNamedParameter((int)$c['expires_at'], IQueryBuilder::PARAM_INT),
			'access_count' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	/** @return list<array> newest first */
	public function shares(string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_share')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
		return array_map([self::class, 'shareRow'], $q->executeQuery()->fetchAll());
	}

	/** the only lookup without a user id: by the hash of a token from a public link */
	public function shareByHash(string $hash): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('hc_share')->where($q->expr()->eq('token_hash', $q->createNamedParameter($hash)))->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r === false ? null : self::shareRow($r);
	}

	public function revokeShare(string $uid, int $id, int $now): bool {
		$q = $this->db->getQueryBuilder();
		return $q->update('hc_share')->set('revoked_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNull('revoked_at'))->executeStatement() > 0;
	}

	/** removes an ended (revoked or expired) link and its log */
	public function deleteShare(string $uid, int $id): bool {
		$q = $this->db->getQueryBuilder();
		$n = $q->delete('hc_share')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$l = $this->db->getQueryBuilder();
		$l->delete('hc_share_log')->where($l->expr()->eq('uid', $l->createNamedParameter($uid)))->andWhere($l->expr()->eq('share_id', $l->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		return $n > 0;
	}

	/** one access (ok = data shown, else a wrong password); keeps the newest 200 entries per link */
	public function logShareAccess(array $share, int $now, bool $ok): void {
		$q = $this->db->getQueryBuilder();
		$q->insert('hc_share_log')->values(['share_id' => $q->createNamedParameter($share['id'], IQueryBuilder::PARAM_INT), 'uid' => $q->createNamedParameter($share['uid']),
			'at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'ok' => $q->createNamedParameter($ok ? 1 : 0, IQueryBuilder::PARAM_INT)])->executeStatement();
		if ($ok) {
			$u = $this->db->getQueryBuilder();
			$u->update('hc_share')->set('last_access', $u->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->set('access_count', $u->func()->add('access_count', $u->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
				->where($u->expr()->eq('id', $u->createNamedParameter($share['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		$c = $this->db->getQueryBuilder();
		$c->select('at')->from('hc_share_log')->where($c->expr()->eq('share_id', $c->createNamedParameter($share['id'], IQueryBuilder::PARAM_INT)))
			->orderBy('at', 'DESC')->setFirstResult(200)->setMaxResults(1);
		$cut = $c->executeQuery()->fetchOne();
		if ($cut !== false && $cut !== null) {
			$d = $this->db->getQueryBuilder();
			$d->delete('hc_share_log')->where($d->expr()->eq('share_id', $d->createNamedParameter($share['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($d->expr()->lte('at', $d->createNamedParameter((int)$cut, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
	}

	/** @return list<array{at:int,ok:bool}> newest first */
	public function shareLog(string $uid, int $shareId, int $limit = 30): array {
		$q = $this->db->getQueryBuilder();
		$q->select('at', 'ok')->from('hc_share_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('share_id', $q->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)))->orderBy('at', 'DESC')->setMaxResults($limit);
		return array_map(fn ($r) => ['at' => (int)$r['at'], 'ok' => (int)$r['ok'] === 1], $q->executeQuery()->fetchAll());
	}

	public function deleteAll(string $uid): array {
		$out = [];
		foreach (['hc_day', 'hc_workout', 'hc_import', 'hc_ai', 'hc_chat', 'hc_weight', 'hc_raw', 'hc_checkin', 'hc_habit', 'hc_measure', 'hc_lab_result', 'hc_lab_report', 'hc_share', 'hc_share_log'] as $t) {
			$q = $this->db->getQueryBuilder();
			$out[$t] = $q->delete($t)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
		}
		return $out;
	}
}
