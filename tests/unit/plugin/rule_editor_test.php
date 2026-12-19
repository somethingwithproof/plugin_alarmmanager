<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('endpoint testing is in the editor', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}
		ob_start();

		try {
			alarmmanager_endpoint_editor(['id' => 7, 'name' => 'Destination', 'type' => 'webhook', 'enabled' => true, 'transport' => alarmmanager_integration_templates()['teams']['transport']], 1);
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		expect($html)->toContain('readonly');
		expect($html)->toContain('Workflows');
		expect($html)->toContain('name="test_destination" value="yes"');
		expect($html)->not->toContain('section=test');
		expect($html)->toContain('Test destination saves the current settings');
		expect(strpos($html, '>Save endpoint</button>'))->toBeLessThan(strpos($html, 'name="test_destination"'));
		expect(alarmmanager_admin_sections())->not->toHaveKey('test');
	});

it('daemon worker counts are bounded', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/supervisor.php');
		$settings = ['processing_workers' => 3, 'delivery_workers' => 0] + alarmmanager_supervisor_defaults();
		alarmmanager_supervisor_validate($settings);
		expect($settings['enabled'])->toBeFalse();
		expect([$settings['processing_workers'], $settings['delivery_workers']])->toBe([3, 0], 'Zero delivery workers is a valid choice.');

		foreach ([['processing_workers' => 65], ['processing_workers' => 0], ['delivery_workers' => 65], ['delivery_workers' => -1], ['processing_workers' => '3']] as $bad) {
			try {
				alarmmanager_supervisor_validate($bad + $settings);
				$this->fail('Out-of-range or mistyped worker counts must be rejected: ' . json_encode($bad));
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('invalid_supervisor_config');
			}
		}
	});

it('configuration cards save independently with file import', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'configuration');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$document = new DOMDocument();
		// libxml's HTML4 parser reports HTML5 elements such as <section>; collect those instead of raising warnings.
		$errors = libxml_use_internal_errors(true);
		$document->loadHTML($html);
		libxml_clear_errors();
		libxml_use_internal_errors($errors);
		$xpath = new DOMXPath($document);

		expect($xpath->query('//form[input[@value="settings_save"]]')->length)->toBe(0, 'Settings moved to Cacti Settings.');

		foreach (['offline_summary', 'recovering_summary', 'online_summary', 'daemon_enabled', 'processing_workers', 'delivery_workers'] as $field) {
			expect($xpath->query('//input[@name="' . $field . '"]')->length)->toBe(0, "$field belongs on the Cacti Settings tab.");
		}
		expect($html)->not->toContain('settings.php?tab=alarmmanager');
		expect($xpath->query('//section[@class="alarmmanagerSettingsCard"]')->length)->toBe(1, 'Only the backup and restore card remains.');
		expect($html)->not->toContain('section=daemon');
		expect($html)->not->toContain('Administration sections');
		expect($html)->not->toContain('class="tabs"');
		expect($html)->not->toContain('name="configuration_json"');
		expect($xpath->query('//form[@enctype="multipart/form-data"]//input[@type="file" and @name="configuration_file"]')->length)->toBe(1);
		expect($html)->toContain('download=configuration');
	});

it('configuration upload rejects missing failed and local files', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');

		foreach ([[], ['error' => UPLOAD_ERR_INI_SIZE], ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__], ['error' => UPLOAD_ERR_OK, 'tmp_name' => []]] as $file) {
			try {
				alarmmanager_admin_configuration_upload($file);
				$this->fail('Invalid upload accepted');
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->toBe('invalid_configuration_upload');
			}
		}
	});

it('log lines name the user not the id', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');

		$before                                 = $_SESSION['sess_user_id'] ?? null;
		$_SESSION['sess_user_id']               = 7;
		$GLOBALS['alarmmanager_test_usernames'] = [7 => 'sean'];

		try {
			expect(alarmmanager_web_username())->toBe('sean', 'Logs must name the signed-in user.');
		} finally {
			$_SESSION['sess_user_id'] = $before;
			unset($GLOBALS['alarmmanager_test_usernames']);
		}
		expect(AlarmManagerTestCase::alarmmanager_test_read_source('includes/admin.php'))->not->toContain('alarmmanager_web_user()');
	});

it('import ignores device summaries from older backups', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$backup = ['version' => 1, 'device_summaries' => ['offline' => 'Device is Offline', 'recovering' => 'Recovering', 'online' => 'Online'], 'endpoints' => [], 'rules' => []];

		expect(alarmmanager_configuration(alarmmanager_admin_configuration_import($backup)))->toBe(['version' => 1, 'endpoints' => [], 'rules' => [], 'event_log' => ['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]], 'An older backup must import without its retired device summaries.');
		expect(alarmmanager_admin_configuration_import(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'cacti_log']]))->toBe(['version' => 1], 'Event log settings from other builds are ignored.');
		expect(alarmmanager_admin_error_message(new InvalidArgumentException('Unknown event fields.')))->toContain('does not recognize');
		expect(alarmmanager_admin_configuration_import(['version' => 1]))->toBe(['version' => 1], 'A current backup passes through unchanged.');
	});

it('admin page reads device summaries once', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');
		$before = $GLOBALS['alarmmanager_test_config_options'];

		try {
			$first = alarmmanager_view_device_summaries();
			expect(array_keys($first))->toBe(['offline', 'recovering', 'online']);
			$GLOBALS['alarmmanager_test_config_options']['alarmmanager_summary_offline'] = 'Changed mid-render ' . bin2hex(random_bytes(3));
			expect(alarmmanager_view_device_summaries())->toBe($first, 'One render reuses one read instead of a settings query per editor.');
			expect(alarmmanager_device_summaries())->not->toBe($first, 'Workers still read the current text.');
		} finally {
			$GLOBALS['alarmmanager_test_config_options'] = $before;
		}
	});

it('device summaries come from cacti settings', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');
		$before = $GLOBALS['alarmmanager_test_config_options'];

		try {
			$GLOBALS['alarmmanager_test_config_options'] = [];
			expect(alarmmanager_device_summaries())->toBe(['offline' => 'Device Offline', 'recovering' => 'Device Recovering', 'online' => 'Device Online']);
			$GLOBALS['alarmmanager_test_config_options'] = ['alarmmanager_summary_offline' => ' Device is Offline ', 'alarmmanager_summary_recovering' => "line\nbreak", 'alarmmanager_summary_online' => str_repeat('x', 513)];
			expect(alarmmanager_device_summaries())->toBe(['offline' => 'Device is Offline', 'recovering' => 'Device Recovering', 'online' => 'Device Online'], 'Invalid summaries fall back to defaults.');
		} finally {
			$GLOBALS['alarmmanager_test_config_options'] = $before;
		}
		$this->expectException(InvalidArgumentException::class);
		alarmmanager_configuration(['version' => 1, 'device_summaries' => ['offline' => 'x']]);
	});

it('guided fields produce the existing rule policy', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$policy = alarmmanager_admin_rule_policy([
			'rule_fields'                  => 'yes', 'filter_sources' => 'yes', 'match_sources' => ['syslog', 'thold'],
			'filter_severities'            => 'yes', 'match_severities' => ['critical', 'major'],
			'filter_transitions'           => 'yes', 'match_transitions' => ['raised', 'recovered'],
			'filter_device_ids'            => 'yes', 'match_device_ids' => ['42'],
			'filter_collector_ids'         => 'yes', 'match_collector_ids' => ['2'],
			'filter_tags'                  => 'yes', 'match_tags' => '["network","production"]',
			'suppress_acknowledged'        => 'yes', 'cooldown_seconds' => '60', 'duplicate_seconds' => '120',
			'schedule_enabled'             => 'yes', 'schedule_days' => ['1', '5'], 'schedule_timezone' => 'America/Toronto', 'schedule_start' => '22:00', 'schedule_end' => '06:00',
			'maintenance_schedule_enabled' => 'yes', 'maintenance_schedule_days' => ['7'], 'maintenance_schedule_timezone' => 'UTC', 'maintenance_schedule_start' => '00:00', 'maintenance_schedule_end' => '00:00'
		]);
		expect($policy['match']['sources'])->toBe(['syslog', 'thold']);
		expect($policy['match']['device_ids'])->toBe([42]);
		expect($policy['match']['collector_ids'])->toBe([2]);
		expect($policy['match']['tags'])->toBe(['network', 'production']);
		expect($policy['cooldown_seconds'])->toBe(60);
		expect($policy['duplicate_seconds'])->toBe(120);
		expect($policy['suppress_acknowledged'])->toBeTrue();
		expect($policy['schedule']['days'])->toBe([1, 5]);
		expect(alarmmanager_schedule_matches($policy['schedule'], '2026-10-17T03:00:00Z'))->toBeTrue();
		expect(alarmmanager_schedule_matches($policy['maintenance_schedule'], '2026-10-18T15:00:00Z'))->toBeTrue();
		expect(alarmmanager_admin_rule_policy(['policy_json' => json_encode($policy)]))->toBe($policy);
	});

it('disabled filters and schedules do not restrict rules', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$policy = alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'match_sources' => 'ignored', 'schedule_days' => ['invalid']]);
		expect(alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'all_devices' => 'yes', 'device_query' => 'ignored conditions'])['device_query'])->toBe('');
		expect($policy['match'])->toBe([]);
		expect($policy['schedule'])->toBeNull();
		expect($policy['maintenance_schedule'])->toBeNull();
		expect($policy['suppress_acknowledged'])->toBeFalse();
		expect(alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'filter_severities' => 'yes'])['match'])->toBe(['severities' => []], 'An existing empty selector must keep matching nothing');
	});

it('alarm query and all alarm types', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');
		$query = json_encode(['version' => 1, 'conditions' => [['field' => 'severity', 'operator' => '=', 'value' => 'major'], ['join' => 'AND', 'negative' => true, 'field' => 'summary', 'operator' => 'contains', 'value' => 'maintenance']]], JSON_THROW_ON_ERROR);
		expect(alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'alarm_query' => $query])['alarm_query'])->toBe($query);
		$all = alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'all_alarm_types' => 'yes', 'alarm_query' => 'ignored', 'filter_sources' => 'yes', 'match_sources' => ['syslog']]);
		expect($all['alarm_query'])->toBe('');
		expect($all['match'])->toBe([]);
		$converted = alarmmanager_rule_alarm_query(alarmmanager_validate_rule_definition(['match' => ['sources' => ['syslog', 'thold'], 'tags' => ['core', 'network']]]));
		$compiled  = AlarmManager\QueryBuilder::compile($converted, alarmmanager_rule_alarm_fields());
		expect($compiled['params'])->toBe(['syslog', 'thold', 'core', 'network']);
		expect($compiled['sql'])->toContain(' OR ');
		expect($compiled['sql'])->toContain('JSON_CONTAINS');
		$this->expectException(InvalidArgumentException::class);
		alarmmanager_validate_rule_definition(['alarm_query' => json_encode(['version' => 1, 'conditions' => [['field' => 'unknown', 'operator' => '=', 'value' => 'bad']]])]);
	});

it('device query is validated and preserved', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$query = json_encode(['version' => 1, 'conditions' => [
			['field' => 'location', 'operator' => '=', 'value' => 'hello'],
			['join' => 'AND', 'field' => 'poller_id', 'operator' => '=', 'value' => '1'],
			['join' => 'OR', 'rows' => [['field' => 'description', 'operator' => 'contains', 'value' => 'test']]]
		]], JSON_THROW_ON_ERROR);
		$policy = alarmmanager_admin_rule_policy(['rule_fields' => 'yes', 'device_query' => $query]);
		expect($policy['device_query'])->toBe($query);
		$compiled = AlarmManager\QueryBuilder::compile($query, alarmmanager_rule_device_fields());
		expect($compiled['params'])->toBe(['hello', '1', '%test%']);
		expect($compiled['sql'])->toContain('h.poller_id = ?');
		expect($compiled['sql'])->toContain('OR (');

		foreach ([['device_query' => []], ['device_query' => '{'], ['device_query' => str_repeat('x', 8193)], ['device_query' => str_replace('location', 'snmp_password', $query)]] as $input) {
			try {
				alarmmanager_admin_rule_policy(['rule_fields' => 'yes'] + $input);
				$this->fail('Invalid device condition accepted');
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->not->toBe('');
			}
		}
	});

it('rejects invalid guided policy fields', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$cases = [
			['filter_sources' => 'yes', 'match_sources' => 'syslog'],
			['filter_tags' => 'yes', 'match_tags' => str_repeat('x', 8193)],
			['filter_device_ids' => 'yes', 'match_device_ids' => ['42 OR 1=1']],
			['filter_severities' => 'yes', 'match_severities' => ['invalid']],
			['filter_transitions' => 'yes', 'match_transitions' => ['raised' => 'raised']],
			['filter_severities' => 'yes', 'match_severities' => array_fill(0, 33, 'major')],
			['schedule_enabled' => 'yes', 'schedule_days' => []],
			['schedule_enabled' => 'yes', 'schedule_days' => ['8']],
			['schedule_enabled' => 'yes', 'schedule_days' => ['1'], 'schedule_timezone' => 'Invalid/Zone', 'schedule_start' => '09:00', 'schedule_end' => '17:00'],
			['cooldown_seconds' => '-1'], ['duplicate_seconds' => '86401']
		];

		foreach ($cases as $case) {
			try {
				alarmmanager_admin_rule_policy(['rule_fields' => 'yes'] + $case);
				$this->fail('Invalid rule fields were accepted');
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->not->toBe('');
			}
		}
	});
