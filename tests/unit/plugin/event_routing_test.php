<?php
// SPDX-License-Identifier: GPL-2.0-or-later

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('routing summarises local and mirrored decisions', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			if (str_contains($sql, 'FROM plugin_alarmmanager_decisions')) {
				return [
					['event_row_id' => '42', 'endpoint_id' => '7', 'reason' => 'queued'], ['event_row_id' => '42', 'endpoint_id' => '8', 'reason' => 'queued'],
					['event_row_id' => '43', 'endpoint_id' => '0', 'reason' => 'no_route'],
					['event_row_id' => '44', 'endpoint_id' => '9', 'reason' => 'cooldown'], ['event_row_id' => '44', 'endpoint_id' => '7', 'reason' => 'future_reason']
				];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_remote_history')) {
				expect($params)->toBe(['2026-10-26 20:00:00', 3, 'abc', 5], 'Mirrored decisions are bounded by time and limited to the displayed collectors, instances and events.');

				return [['poller_id' => '3', 'instance_uuid' => 'abc', 'event_row_id' => '5', 'endpoint_id' => '7', 'reason' => 'source_suppressed']];
			}

			return [['id' => '7', 'name' => 'Slack'], ['id' => '8', 'name' => 'SMS']];
		};
		$rows = [['id' => 42], ['id' => 43], ['id' => 44], ['id' => 45], ['id' => null, 'collector_id' => '3', 'received_at' => '2026-10-26 20:00:00', 'remote_entity_id' => '5', 'remote_instance_uuid' => 'abc']];
		expect(alarmmanager_report_routing($rows, [42, 43, 44, 45]))->toBe([
			'Queued → 2 destinations',
			'No matching rule',
			'Cooldown → Deleted destination #9 · future_reason → Slack',
			'—',
			'Suppressed by source → Slack'
		]);
		expect($queries)->toHaveCount(3);
		expect(alarmmanager_report_routing([['id' => null]], []))->toBe(['—'], 'Rows without decisions show a dash.');
	});

it('events filter on routing decisions', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$fields = alarmmanager_report_query_fields('events');
		expect($fields['decision_reason']['exists'])->toBe('plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id');
		expect($fields['decision_reason']['choices'])->toContain('cooldown');
		expect(alarmmanager_report_query_fields('dashboard'))->not->toHaveKey('decision_reason');

		$compiled = AlarmManager\QueryBuilder::compile(json_encode(['version' => 1, 'conditions' => [['field' => 'decision_reason', 'operator' => '=', 'value' => 'no_route'], ['join' => 'AND', 'field' => 'destination_id', 'operator' => '=', 'value' => '7']]]), $fields);
		expect($compiled['sql'])->toContain('EXISTS (SELECT 1 FROM plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id AND (r.reason = ?))');
		expect($compiled['sql'])->toContain('EXISTS (SELECT 1 FROM plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id AND (r.endpoint_id = ?))');
		expect($compiled['params'])->toBe(['no_route', '7']);

		$sql                                        = '';
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($query, $params) use (&$sql) {
			if ($sql === '') {
				$sql = $query;
				\PHPUnit\Framework\Assert::assertContains('cooldown', $params);
			}

			return [];
		};
		alarmmanager_report_list('events', ['device_sql' => '1 = 1'], alarmmanager_report_filters(['reason' => 'cooldown', 'collector_id' => 1]));
		expect($sql)->toContain('EXISTS (SELECT 1 FROM plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id AND r.reason = ?)');
	});

it('mirrored events apply the routing filters', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		expect(alarmmanager_report_remote_routing(alarmmanager_report_filters([])))->toBe(['', []], 'No routing filter leaves mirrored events untouched.');

		$filters       = alarmmanager_report_filters(['reason' => 'cooldown']);
		[$sql, $bound] = alarmmanager_report_remote_routing($filters);
		expect($sql)->toContain("x.entity = 'decision'");
		expect($bound)->toBe([$filters['from'], 'cooldown']);

		$filters       = alarmmanager_report_filters(['status' => 'failed', 'endpoint_id' => 7]);
		[$sql, $bound] = alarmmanager_report_remote_routing($filters);
		expect($sql)->toContain("x.entity = 'delivery'");
		expect($bound)->toBe([$filters['from'], 'failed', 7]);

		$filters       = alarmmanager_report_filters(['job' => 'attempt', 'status' => 'retry', 'endpoint_id' => 7]);
		[$sql, $bound] = alarmmanager_report_remote_routing($filters);
		expect($sql)->toContain("x.entity = 'attempt'");
		expect($sql)->toContain("d.entity = 'delivery'");
		expect($bound)->toBe([$filters['from'], 'retry', 7]);

		$filters       = alarmmanager_report_filters(['job' => 'processing', 'status' => 'pending', 'endpoint_id' => 7]);
		[$sql, $bound] = alarmmanager_report_remote_routing($filters);
		expect($sql)->toContain("x.entity = 'processing'");
		expect($bound)->toBe([$filters['from'], 'pending'], 'Processing jobs have no destination.');

		$captured                                   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $query, array $params) use (&$captured): array {
			$captured[] = [$query, $params];

			return [];
		};
		$filters = alarmmanager_report_filters(['reason' => 'cooldown', 'status' => 'failed']);
		alarmmanager_report_list('events', ['device_sql' => '1 = 1'], $filters);
		unset($GLOBALS['alarmmanager_test_query_handler']);
		[$query, $params] = current(array_filter($captured, static fn (array $call): bool => str_contains($call[0], 'UNION ALL')));
		expect($query)->toContain("x.entity = 'decision'");
		expect(count($params))->toBe(substr_count($query, '?'), 'Every placeholder is bound exactly once.');
		expect(array_slice($params, -4))->toBe([$filters['from'], 'cooldown', $filters['from'], 'failed'], 'Routing parameters follow the mirrored time window.');
	});

it('configuration version must be one', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');

		foreach ([2, 0, '1', null] as $version) {
			try {
				alarmmanager_configuration(['version' => $version, 'endpoints' => [], 'rules' => []]);
				$this->fail('Unsupported configuration version accepted: ' . json_encode($version));
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->toBe('invalid_configuration');
			}
		}
		expect(alarmmanager_configuration(['version' => 1, 'endpoints' => [], 'rules' => []]))->toBe(['version' => 1, 'endpoints' => [], 'rules' => [], 'event_log' => ['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]]);
	});

it('retired tables are dropped at schema fourteen', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql) use (&$writes) {
			$writes[] = $sql;

			return true;
		};
		expect(alarmmanager_schema_retired())->toBeTrue();
		expect($writes)->toBe(['DROP TABLE IF EXISTS plugin_alarmmanager_api_clients, plugin_alarmmanager_audit, plugin_alarmmanager_sync_batches', 'UPDATE plugin_alarmmanager_schema SET version = 14 WHERE id = 1']);
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn () => false;
		expect(alarmmanager_schema_retired())->toBeFalse();
	});
