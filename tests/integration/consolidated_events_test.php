<?php
// SPDX-License-Identifier: GPL-2.0-or-later


beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('event summaries details and filters stay scoped', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Disposable database creation must be enabled.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/ingestion.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			$db->exec('CREATE TABLE poller (id INT PRIMARY KEY, name VARCHAR(128))');
			$event                 = alarmmanager_validate_event(json_decode(file_get_contents(dirname(__DIR__, 2) . '/examples/event.json'), true));
			$event['device']['id'] = 42;
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($event, 'centralized', 1));
			$id      = (int) $db->query('SELECT id FROM plugin_alarmmanager_events')->fetchColumn();
			$filters = alarmmanager_report_filters(['until' => time() + 1]);
			$scope   = ['device_sql' => 'e.device_id = 42'];
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Pending processing');

			foreach ([1 => 'completed', 2 => 'failed'] as $endpoint => $status) {
				alarmmanager_db_write('INSERT INTO plugin_alarmmanager_deliveries (event_row_id, endpoint_id, stream_key, sequence, priority, status, available_at, created_at, updated_at, idempotency_key) VALUES (?, ?, ?, 1, 1, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?)', [$id, $endpoint, str_repeat('a', 64), $status, hash('sha256', (string) $endpoint)]);
			}
			$rows = alarmmanager_report_list('events', $scope, $filters)['rows'];
			expect($rows)->toHaveCount(1);
			expect($rows[0]['integration_status'])->toBe('1 Delivered · 1 Failed');
			expect(alarmmanager_report_list('events', $scope, array_replace($filters, ['status' => 'failed']))['rows'])->toHaveCount(1);
			expect(alarmmanager_report_list('events', $scope, array_replace($filters, ['status' => 'pending']))['rows'])->toBe([]);
			expect(alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 43'], $filters)['rows'])->toBe([]);
			$delivery = (int) $db->query('SELECT id FROM plugin_alarmmanager_deliveries LIMIT 1')->fetchColumn();
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_attempts (delivery_id, attempt_number, lease_token, outcome, code, started_at) VALUES (?, 1, ?, 'success', 'http_200', UTC_TIMESTAMP(6))", [$delivery, str_repeat('b', 32)]);
			$selected = array_replace($filters, ['event_id' => $id]);
			$detail   = alarmmanager_event_detail($scope, $selected);
			expect($detail['_workflow']['deliveries'])->toHaveCount(2);
			expect($detail['_workflow']['attempts'])->toHaveCount(1);
			expect($detail['_workflow']['deliveries'][0]['integration'])->toContain('Deleted endpoint #');
			expect(alarmmanager_event_detail(['device_sql' => 'e.device_id = 43'], $selected))->toBeNull();
			expect(alarmmanager_report_list('events', $scope, array_replace($filters, ['job' => 'attempt', 'status' => 'success']))['rows'])->toHaveCount(1);
			$db->exec('DELETE FROM plugin_alarmmanager_deliveries');
			$db->exec("UPDATE plugin_alarmmanager_jobs SET status = 'failed', last_error = 'fixture_failure'");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Processing failed');
			expect(alarmmanager_report_list('events', $scope, array_replace($filters, ['job' => 'processing', 'status' => 'failed']))['rows'])->toHaveCount(1);
			$db->exec("UPDATE plugin_alarmmanager_jobs SET status = 'completed'");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('No matching integration');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (?, 0, 0, 'no_route', UTC_TIMESTAMP(6))", [$id]);
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('No matching integration');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (?, 1, 1, 'maintenance', UTC_TIMESTAMP(6))", [$id]);
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Suppressed');
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	})->group('db');
