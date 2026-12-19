<?php
// SPDX-License-Identifier: GPL-2.0-or-later

function wm_test_changed_paths_test_asAdministrator(callable $body) {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$before = [$GLOBALS['config'], $_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null,
			$GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? [], $GLOBALS['alarmmanager_test_log'] ?? []];
		$GLOBALS['config']['poller_id']               = 1;
		$_SESSION['sess_user_id']                     = 1;
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
		$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
		$GLOBALS['alarmmanager_test_csrf_valid']      = true;
		$GLOBALS['alarmmanager_test_usernames']       = [1 => 'alice'];
		$GLOBALS['alarmmanager_test_log']             = [];
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'LAST_INSERT_ID') ? 9 : (str_contains($sql, 'config_revision') ? 1 : 0);
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			if (str_contains($sql, 'plugin_realms')) {
				return [['id' => 1]];
			}

			if (str_contains($sql, 'configuration_history')) {
				return [['definition' => json_encode(['version' => 1, 'endpoints' => [['id' => 7, 'name' => 'Test', 'type' => 'webhook', 'enabled' => true, 'transport' => alarmmanager_integration_templates()['teams']['transport']]], 'rules' => []])]];
			}

			if (str_contains($sql, 'plugin_alarmmanager_schema')) {
				return [['config_revision' => 1]];
			}

			return [];
		};

		try {
			$body($writes);
		} finally {
			[$GLOBALS['config'], $_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'],
				$GLOBALS['alarmmanager_test_allowed_realms'], $GLOBALS['alarmmanager_test_log']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid'], $GLOBALS['alarmmanager_test_usernames'], $GLOBALS['alarmmanager_test_cell_handler'],
				$GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('string event ids keep integration status and remote rows stay remote', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			if (str_contains($sql, 'GROUP BY event_row_id')) {
				expect($params)->toBe([42], 'Only the local BIGINT string ID is looked up.');

				return [];
			}

			if (str_contains($sql, 'AS suppressed')) {
				return [['id' => '42', 'status' => 'pending', 'suppressed' => 0]];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_decisions')) {
				expect($params)->toBe([42], 'Routing looks up only local event rows.');

				return [['event_row_id' => '42', 'endpoint_id' => '7', 'reason' => 'queued']];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_endpoints')) {
				return [['id' => '7', 'name' => 'Slack']];
			}

			return [['id' => '42'], ['id' => null]];
		};
		$rows = alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 42'], alarmmanager_report_filters([]))['rows'];
		expect($rows[0]['integration_status'])->toBe('Pending processing');
		expect($rows[1]['integration_status'])->toBe('Remote history');
		expect(array_column($rows, 'routing'))->toBe(['Queued → Slack', '—']);
		expect($queries)->toHaveCount(5);
	});

it('remote event and condition queries keep scope and collector', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			return [];
		};

		foreach (['events', 'conditions'] as $kind) {
			$filters = alarmmanager_report_filters(['collector_id' => 3]);

			if ($kind === 'events') {
				$filters['status'] = 'failed';
			}
			expect(alarmmanager_report_list($kind, ['device_sql' => 'e.device_id = 42'], $filters)['rows'])->toBe([]);
			[$sql, $params] = $queries[array_key_last($queries)];
			expect($sql)->toContain('UNION ALL');
			expect($sql)->toContain('e.device_id = 42');
			expect($sql)->toContain('h.poller_id = ?');
			expect($params)->toContain(3);
		}
	});

it('heartbeat acknowledges digest after committing peer', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/remote.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_query_handler']   = static fn () => [['id' => 3]];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$packet = ['version' => 1, 'poller_id' => 3, 'instance_uuid' => str_repeat('b', 32),
			'receiver_uuid'     => str_repeat('a', 32), 'through' => 0, 'records' => [], 'heartbeat' => true];
		$body = json_encode($packet, JSON_THROW_ON_ERROR);
		$ack  = json_decode(alarmmanager_sync_receive($body, 3), true, 8, JSON_THROW_ON_ERROR);
		expect($ack['digest'])->toBe(hash('sha256', $body));
		expect($ack['poller_id'])->toBe(3);
		expect($writes[0][0])->toBe('START TRANSACTION');
		expect($writes[1][0])->toContain('INSERT INTO plugin_alarmmanager_sync_peers');
		expect($writes[1][1])->toBe([3, str_repeat('b', 32)]);
		expect($writes[2][0])->toBe('COMMIT');
	});

it('queue actions log the administrator by name', function () {
		wm_test_changed_paths_test_asAdministrator(function (array &$writes): void {
			expect(alarmmanager_admin_action(['action' => 'queue_pause']))->toBe('Alarm Queue updated.');
			expect(alarmmanager_admin_action(['action' => 'queue_resume']))->toBe('Alarm Queue updated.');
			expect(alarmmanager_admin_action(['action' => 'queue_clear', 'confirmed' => 'yes']))->toBe('Waiting notifications cleared. History preserved.');
			expect(array_values(array_filter($GLOBALS['alarmmanager_test_log'], static fn (string $line): bool => str_contains($line, ' by user '))))->toBe(['WARNING: Alarm Queue paused by user alice', 'Alarm Queue resumed by user alice', 'Waiting notifications cleared by user alice'], 'Queue actions name the person, not the user ID.');
		});
	});

it('new endpoint and rule are inserted before the configuration is written', function () {
		wm_test_changed_paths_test_asAdministrator(function (array &$writes): void {
			expect(alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 0, 'name' => 'New destination',
				'enabled'                                                                    => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts', 'auth_type' => 'none', 'transport_json' => '{}', 'mapping_json' => '{}']))->toBe('Configuration saved.');
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_endpoints')));
			expect($insert[1])->toBe(['New destination', 'webhook'], 'The endpoint row exists first so its generated ID can be written into the configuration.');

			$writes = [];
			expect(alarmmanager_admin_action(['action' => 'rule_save', 'revision' => 1, 'id' => 0, 'name' => 'Page the on-call',
				'enabled'                                                                    => 'yes', 'endpoints' => [7], 'priority' => 50]))->toBe('Configuration saved.');
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_rules')));
			expect(array_slice($insert[1], 0, 3))->toBe(['Page the on-call', 50, '[7]']);
		});
	});

it('configuration upload needs agenuine upload', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-upload-' . bin2hex(random_bytes(5)) . '.json';
		file_put_contents($path, '{"version":1,"endpoints":[],"rules":[],"event_log":{}}');

		try {
			expect(alarmmanager_admin_configuration_upload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $file): bool => $file === $path))->toBe(['version' => 1, 'endpoints' => [], 'rules' => []]);

			// Rejected: the check fails, PHP reports an upload error, or there is no temporary file at all. With no check
			// supplied PHP's own is_uploaded_file() decides, and a file that did not arrive over HTTP fails it.
			$attempts = [
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $name): bool => false],
				[['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => $path], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], null]
			];

			foreach ($attempts as [$file, $verify]) {
				try {
					alarmmanager_admin_configuration_upload($file, $verify);
					$this->fail('A file PHP did not accept as an upload must be rejected.');
				} catch (InvalidArgumentException $error) {
					expect($error->getMessage())->toBe('invalid_configuration_upload');
				}
			}
		} finally {
			@unlink($path);
		}
	});

it('configuration file is read without retired keys', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-import-' . bin2hex(random_bytes(5)) . '.json';

		try {
			file_put_contents($path, json_encode(['version' => 1, 'endpoints' => [], 'rules' => [], 'device_summaries' => ['offline' => 'x'], 'event_log' => ['x']]));
			expect(alarmmanager_admin_configuration_read($path))->toBe(['version' => 1, 'endpoints' => [], 'rules' => []], 'Keys from older backups are ignored.');

			foreach (['', str_repeat(' ', 1048577)] as $bad) {
				file_put_contents($path, $bad);

				try {
					alarmmanager_admin_configuration_read($path);
					$this->fail('An empty or oversized file must be rejected.');
				} catch (InvalidArgumentException $error) {
					expect($error->getMessage())->toBe('invalid_configuration_upload');
				}
			}
		} finally {
			@unlink($path);
		}
	});

it('settings save and inline test failure preserve saved configuration', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$before = [$GLOBALS['config'], $_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null,
			$GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];
		$root                                         = sys_get_temp_dir() . '/alarmmanager-changed-paths-' . bin2hex(random_bytes(6));
		$GLOBALS['config']['base_path']               = $root;
		$GLOBALS['config']['poller_id']               = 1;
		$_SESSION['sess_user_id']                     = 1;
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
		$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
		$GLOBALS['alarmmanager_test_csrf_valid']      = true;
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'config_revision') ? 2 : 0;
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			if (str_contains($sql, 'plugin_realms')) {
				return [['id' => 1]];
			}

			if (str_contains($sql, 'plugin_alarmmanager_schema') && !str_contains($sql, 'configuration_history')) {
				return [['config_revision' => 1]];
			}

			if (str_contains($sql, 'configuration_history')) {
				return [['definition' => json_encode(['version' => 1, 'endpoints' => [['id' => 7, 'name' => 'Test', 'type' => 'webhook', 'transport' => alarmmanager_integration_templates()['teams']['transport']]], 'rules' => []])]];
			}

			return [];
		};

		try {
			expect(alarmmanager_admin_action(['action' => 'configuration_save', 'revision' => 1, 'configuration_json' => '{"version":1}']))->toBe('Configuration saved.');
			$teams                                      = alarmmanager_integration_templates()['teams']['transport'];
			$url                                        = 'https://prod.logic.azure.com/workflows/fixture?sig=fixture';
			$key                                        = random_bytes(32);
			$cipher                                     = alarmmanager_encrypt_credential(['teams_webhook_url' => $url], 7, $key);
			$query_handler                              = $GLOBALS['alarmmanager_test_query_handler'];
			$cell_handler                               = $GLOBALS['alarmmanager_test_cell_handler'];
			$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'settings_user') ? base64_encode($key) : $cell_handler($sql);
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($query_handler, $cipher) {
				if (str_contains($sql, 'SELECT id FROM plugin_alarmmanager_endpoints')) {
					return [['id' => 7]];
				}

				if (str_contains($sql, 'SELECT endpoint_id FROM plugin_alarmmanager_credentials')) {
					return [['endpoint_id' => 7]];
				}

				if (str_contains($sql, 'SELECT ciphertext')) {
					return [['ciphertext' => $cipher]];
				}

				return $query_handler($sql);
			};

			foreach (['teams', 'keep'] as $auth) {
				expect(alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Teams',
					'enabled'                                                                    => 'yes', 'type' => 'webhook', 'url' => $teams['url'], 'auth_type' => $auth, 'teams_webhook_url' => $url,
					'transport_json'                                                             => json_encode($teams), 'mapping_json' => json_encode($teams['mapping'])]))->toBe('Configuration saved.');
			}
			$GLOBALS['alarmmanager_test_query_handler'] = $query_handler;
			$GLOBALS['alarmmanager_test_cell_handler']  = $cell_handler;

			$writes = [];

			try {
				alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Saved destination',
					'enabled'                          => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts',
					'transport_json'                   => '{}', 'mapping_json' => '{}', 'test_destination' => 'yes']);
				$this->fail('Unavailable ingestion should report the inline test failure.');
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('test_after_save_failed');
			}
			expect($writes[array_key_last($writes)][0])->toBe('COMMIT', 'Destination changes commit before attempting the inline test.');
			expect((bool) array_filter($writes, static fn ($write) => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_configuration_history')))->toBeTrue();
		} finally {
			[$GLOBALS['config'], $_SESSION, $_SERVER['REQUEST_METHOD'],
				$GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);

			foreach (glob($root . '/cache/alarmmanager/*') ?: [] as $file) {
				unlink($file);
			}

			if (is_dir($root . '/cache/alarmmanager')) {
				rmdir($root . '/cache/alarmmanager');
				rmdir($root . '/cache');
				rmdir($root);
			}
		}
	});
