<?php
// SPDX-License-Identifier: GPL-2.0-or-later


beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('host conditions and multiple destinations', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Disposable database creation must be enabled.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/ingestion.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/processor.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$before                          = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']  = 2;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			$db->exec('CREATE TABLE plugin_config (directory VARCHAR(64), status INT)');
			$db->exec("INSERT INTO plugin_config VALUES ('alarmmanager', 1)");
			$db->exec('CREATE TABLE host (id INT PRIMARY KEY, location VARCHAR(40), poller_id INT, site_id INT, host_template_id INT, hostname VARCHAR(100), description VARCHAR(150), snmp_sysLocation VARCHAR(300))');
			$db->exec("INSERT INTO host VALUES (42, 'hello', 1, 3, 2, 'router.test', 'A test router', 'SNMP room')");
			$event                          = alarmmanager_validate_event(json_decode(file_get_contents(dirname(__DIR__, 2) . '/examples/event.json'), true));
			$event['device']['id']          = 42;
			$event['collector_id']          = 2;
			$event['device']['description'] = 'Stale payload';
			$make                           = static fn (array $conditions): array => alarmmanager_validate_rule_definition(['device_query' => json_encode(['version' => 1, 'conditions' => $conditions], JSON_THROW_ON_ERROR)]);
			$conditions                     = [['field' => 'location', 'operator' => '=', 'value' => 'hello'], ['join' => 'AND', 'field' => 'poller_id', 'operator' => '=', 'value' => '1'], ['join' => 'AND', 'field' => 'host_template_id', 'operator' => '=', 'value' => '2']];
			$policy                         = $make($conditions);
			expect(alarmmanager_rule_matches($policy, $event))->toBeTrue();

			foreach (['description' => 'test', 'hostname' => 'router', 'snmp_sysLocation' => 'SNMP', 'site_id' => '3'] as $field => $value) {
				expect(alarmmanager_rule_matches($make([['field' => $field, 'operator' => $field === 'site_id' ? '=' : 'contains', 'value' => $value]]), $event))->toBeTrue();
			}
			$or = $make([['field' => 'location', 'operator' => '=', 'value' => 'wrong'], ['join' => 'OR', 'rows' => array_slice($conditions, 1)]]);
			expect(alarmmanager_rule_matches($or, $event))->toBeTrue();
			$db->exec("UPDATE host SET location='changed' WHERE id=42");
			expect(alarmmanager_rule_matches($policy, $event))->toBeFalse();
			$db->exec("UPDATE host SET location='hello' WHERE id=42");
			expect(alarmmanager_rule_matches($make([['field' => 'description', 'operator' => 'contains', 'value' => "%_!' OR 1=1"]]), $event))->toBeFalse();
			$missing                 = $event;
			$missing['device']['id'] = 99;
			expect(alarmmanager_rule_matches($make([['field' => 'hostname', 'operator' => '!=', 'value' => 'anything']]), $missing))->toBeFalse();
			$alarm                   = $event;
			$alarm['source']         = 'thold';
			$alarm['severity']       = 'critical';
			$alarm['summary']        = 'Disk %_! outage';
			$alarm['device']['tags'] = ['core', 'branch'];
			$alarmPolicy             = static fn (array $rows): array => alarmmanager_validate_rule_definition(['alarm_query' => json_encode(['version' => 1, 'conditions' => $rows], JSON_THROW_ON_ERROR)]);
			$alarmRows               = [['rows' => [['field' => 'source', 'operator' => '=', 'value' => 'syslog'], ['join' => 'OR', 'field' => 'source', 'operator' => '=', 'value' => 'thold']]], ['join' => 'AND', 'field' => 'severity', 'operator' => '=', 'value' => 'critical'], ['join' => 'AND', 'negative' => true, 'field' => 'summary', 'operator' => 'contains', 'value' => 'maintenance']];
			expect(alarmmanager_rule_matches($alarmPolicy($alarmRows), $alarm))->toBeTrue();
			$alarm['severity'] = 'info';
			expect(alarmmanager_rule_matches($alarmPolicy($alarmRows), $alarm))->toBeFalse();
			$alarm['severity'] = 'critical';
			$alarm['summary']  = 'maintenance outage';
			expect(alarmmanager_rule_matches($alarmPolicy($alarmRows), $alarm))->toBeFalse();
			expect(alarmmanager_rule_matches($alarmPolicy([['field' => 'tags', 'operator' => 'has', 'value' => 'core']]), $alarm))->toBeTrue();
			expect(alarmmanager_rule_matches($alarmPolicy([['field' => 'tags', 'operator' => 'has', 'value' => 'cor']]), $alarm))->toBeFalse();
			expect(alarmmanager_rule_matches($alarmPolicy([['field' => 'summary', 'operator' => 'contains', 'value' => "%_!' OR 1=1"]]), $alarm))->toBeFalse();
			expect(alarmmanager_rule_matches($alarmPolicy([['field' => 'device_id', 'operator' => '=', 'value' => '42'], ['join' => 'AND', 'field' => 'collector_id', 'operator' => '=', 'value' => '2']]), $alarm))->toBeTrue();
			$policy['alarm_query'] = json_encode(['version' => 1, 'conditions' => [['field' => 'source', 'operator' => '=', 'value' => $event['source']]]], JSON_THROW_ON_ERROR);
			alarmmanager_apply_configuration(['version' => 1, 'endpoints' => [
				['id' => 1, 'name' => 'Slack', 'type' => 'webhook', 'transport' => ['url' => 'https://slack.example.test']],
				['id' => 2, 'name' => 'Second integration', 'type' => 'webhook', 'transport' => ['url' => 'https://other.example.test']]
			], 'rules' => [['id' => 1, 'name' => 'test', 'endpoints' => [1, 2], 'policy' => $policy]]]);
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($event, 'centralized', 2));
			expect(alarmmanager_process_job(alarmmanager_claim_processing()))->toBeTrue();
			expect(array_map('intval', $db->query('SELECT endpoint_id FROM plugin_alarmmanager_deliveries ORDER BY endpoint_id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([1, 2], 'Matching devices route to both selected integrations.');
			$db->exec('UPDATE host SET host_template_id=9 WHERE id=42');
			$event['event_id']  = 'nonmatching-device';
			$event['alarm_key'] = 'nonmatching-device';
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($event, 'centralized', 2));
			expect(alarmmanager_process_job(alarmmanager_claim_processing()))->toBeTrue();
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries')->fetchColumn())->toBe(2, 'A different template must not enqueue integrations.');
			expect((int) $db->query("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason='no_route'")->fetchColumn())->toBe(1);
		} finally {
			$db->exec("DROP DATABASE `$name`");
			$GLOBALS['config'] = $before;
		}
	})->group('db');
