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

function wm_test_setup_test_schemaStepFailures() {
		$innodb_count = "ENGINE <> 'InnoDB'";
		$version      = 'SELECT version FROM plugin_alarmmanager_schema';

		return [
			'v1 MySQL server'               => ['alarmmanager_schema_install', 'v1', 'requires_mariadb_10_11', ['SELECT VERSION()' => '8.0.36'], null],
			'v1 MariaDB older than 10.11'   => ['alarmmanager_schema_install', 'v1', 'requires_mariadb_10_11', ['SELECT VERSION()' => '5.5.5-10.6.18-MariaDB'], null],
			'v1 create table'               => ['alarmmanager_schema_install', 'v1', 'storage_failure', [], 'CREATE TABLE IF NOT EXISTS plugin_alarmmanager_jobs'],
			'v1 tables not InnoDB'          => ['alarmmanager_schema_install', 'v1', 'tables_not_innodb', ["ENGINE = 'InnoDB'" => 2], null],
			'v1 version row'                => ['alarmmanager_schema_install', 'v1', 'storage_failure', [], 'INSERT INTO plugin_alarmmanager_schema'],
			'v2 version unreadable'         => ['alarmmanager_schema_runtime', 'v2', 'storage_failure', [$version => false], null],
			'v2 newer schema'               => ['alarmmanager_schema_runtime', 'v2', 'newer_schema', [$version => 15], null],
			'v2 engine check unreadable'    => ['alarmmanager_schema_runtime', 'v2', 'storage_failure', [$innodb_count => false], null],
			'v2 tables not InnoDB'          => ['alarmmanager_schema_runtime', 'v2', 'tables_not_innodb', [$innodb_count => 1], null],
			'v2 write'                      => ['alarmmanager_schema_runtime', 'v2', 'storage_failure', [], 'SET stream_key = SHA2'],
			'v3 engine check unreadable'    => ['alarmmanager_schema_delivery', 'v3', 'storage_failure', ['plugin_alarmmanager_transports' => false], null],
			'v3 tables not InnoDB'          => ['alarmmanager_schema_delivery', 'v3', 'tables_not_innodb', ['plugin_alarmmanager_transports' => 1], null],
			'v3 write'                      => ['alarmmanager_schema_delivery', 'v3', 'storage_failure', [], 'CREATE TABLE IF NOT EXISTS plugin_alarmmanager_credentials'],
			'v5 create table'               => ['alarmmanager_schema_producers', 'v5', 'storage_failure', [], 'CREATE TABLE IF NOT EXISTS plugin_alarmmanager_producer_streams'],
			'v5 version update'             => ['alarmmanager_schema_producers', 'v5', 'storage_failure', [], 'GREATEST(version, 5)'],
			'v6 create table'               => ['alarmmanager_schema_remote', 'v6', 'storage_failure', [], 'CREATE TABLE IF NOT EXISTS plugin_alarmmanager_sync_outbox'],
			'v6 node identity insert'       => ['alarmmanager_schema_remote', 'v6', 'storage_failure', [], 'INSERT IGNORE INTO plugin_alarmmanager_node'],
			'v6 node identity missing'      => ['alarmmanager_schema_remote', 'v6', 'node_identity_missing', [$version => 6, 'SELECT instance_uuid' => false], null],
			'v6 sync sender'                => ['alarmmanager_schema_remote', 'v6', 'storage_failure', [], 'INSERT IGNORE INTO plugin_alarmmanager_sync_sender'],
			'v6 outbox trigger'             => ['alarmmanager_schema_remote', 'v6', 'storage_failure', [], 'CREATE TRIGGER IF NOT EXISTS plugin_alarmmanager_sync_delivery_update'],
			'v6 version update'             => ['alarmmanager_schema_remote', 'v6', 'storage_failure', [], 'GREATEST(version, 6)'],
			'v7 column check unreadable'    => ['alarmmanager_schema_record_ids', 'v7', 'storage_failure', ["EXTRA LIKE '%auto_increment%'" => false], null],
			'v7 write'                      => ['alarmmanager_schema_record_ids', 'v7', 'storage_failure', ["EXTRA LIKE '%auto_increment%'" => 0], 'MODIFY COLUMN id'],
			'v9 write'                      => ['alarmmanager_schema_integrations', 'v9', 'storage_failure', [], 'GREATEST(version, 9)'],
			'v10 write'                     => ['alarmmanager_schema_device_status', 'v10', 'storage_failure', [], 'CREATE TABLE IF NOT EXISTS plugin_alarmmanager_device_status'],
			'v11 write'                     => ['alarmmanager_schema_sync', 'v11', 'storage_failure', [], 'GREATEST(version, 11)'],
			'v12 write'                     => ['alarmmanager_schema_direct_routes', 'v12', 'storage_failure', [], 'DROP TABLE IF EXISTS plugin_alarmmanager_profiles'],
			'v13 index check unreadable'    => ['alarmmanager_schema_recipients', 'v13', 'storage_failure', ["INDEX_NAME = 'event_endpoint'" => false], null],
			'v14 write'                     => ['alarmmanager_schema_retired', 'v14', 'storage_failure', [], 'DROP TABLE IF EXISTS plugin_alarmmanager_api_clients'],
		];
	}

function wm_test_setup_test_fakeSchemaDatabase(array $cells, ?string $fail_on) {
		$GLOBALS['alarmmanager_test_schema_writes']   = [];
		$GLOBALS['alarmmanager_test_log']             = [];
		$GLOBALS['database_last_error']               = 'DB Execute Failed!, Error 2006: MySQL server has gone away';
		$GLOBALS['alarmmanager_test_cell_handler']    = static function (string $sql) use ($cells) {
			foreach ($cells as $needle => $value) {
				if (str_contains($sql, $needle)) {
					return $value;
				}
			}

			return match (true) {
				$sql === 'SELECT VERSION()'                          => '10.11.14-MariaDB',
				str_contains($sql, "ENGINE <> 'InnoDB'")             => 0,
				str_contains($sql, 'plugin_alarmmanager_transports') => 2,
				str_contains($sql, "ENGINE = 'InnoDB'")              => 3,
				str_contains($sql, 'SELECT instance_uuid')           => str_repeat('a', 32),
				default                                              => 1,
			};
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql) use ($fail_on) {
			if ($fail_on !== null && str_contains($sql, $fail_on)) {
				return false;
			}
			$GLOBALS['alarmmanager_test_schema_writes'][] = $sql;

			return true;
		};
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('key lifecycle and registration', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		expect(plugin_alarmmanager_install())->toBeTrue();
		$key = $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'];
		expect(strlen(alarmmanager_decode_key($key)))->toBe(32, 'Key length must be 256 bits.');
		expect(plugin_alarmmanager_install())->toBeTrue();
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($key, 'Repeat install changed the key.');
		expect(plugin_alarmmanager_upgrade())->toBeTrue();
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($key, 'Upgrade changed the key.');
		expect(array_diff($GLOBALS['alarmmanager_test_hooks'], ['config_arrays', 'config_settings', 'settings_bottom', 'global_settings_update', 'draw_navigation_text', 'alarmmanager_submit', 'admin_alert', 'poller_bottom', 'replicate_out', 'top_header_tabs', 'top_graph_header_tabs']))->toBe([], 'Unexpected producer/poller hook.');
		expect(array_unique($GLOBALS['alarmmanager_test_hooks']))->toHaveCount(11);
		plugin_alarmmanager_uninstall();
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($key, 'Uninstall removed the key.');
	});

it('current version repairs missing admin alert registration', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		expect(plugin_alarmmanager_install())->toBeTrue();
		$GLOBALS['alarmmanager_test_version'] = plugin_alarmmanager_version()['version'];
		$GLOBALS['alarmmanager_test_schema']  = 14;
		$key                                  = $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'];
		$GLOBALS['alarmmanager_test_hooks']   = array_values(array_diff($GLOBALS['alarmmanager_test_hooks'], ['admin_alert']));
		expect(plugin_alarmmanager_upgrade())->toBeTrue();
		expect($GLOBALS['alarmmanager_test_hooks'])->toContain('admin_alert');
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($key);
		expect(plugin_alarmmanager_upgrade())->toBeTrue();
		unset($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key']);
		expect(plugin_alarmmanager_upgrade())->toBeFalse();
	});

it('current plugin version upgrades older schema', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		expect(plugin_alarmmanager_install())->toBeTrue();
		$key                                  = $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'];
		$GLOBALS['alarmmanager_test_version'] = plugin_alarmmanager_version()['version'];
		$GLOBALS['alarmmanager_test_schema']  = 6;
		expect(plugin_alarmmanager_upgrade())->toBeTrue();
		expect($GLOBALS['alarmmanager_test_schema'])->toBe(14);
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($key);
	});

it('malformed keys are rejected', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		foreach ([false, null, '', 'invalid!', base64_encode('short'), base64_encode(str_repeat('x', 33))] as $invalid) {
			$rejected = false;

			try {
				alarmmanager_decode_key($invalid);
			} catch (RuntimeException $error) {
				$rejected = true;
			}
			expect($rejected)->toBeTrue();
		}

		$GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'] = 'broken';
		expect(plugin_alarmmanager_check_config())->toBeFalse();
		$rejected = false;

		try {
			alarmmanager_setup_key();
		} catch (RuntimeException $error) {
			$rejected = true;
		}
		expect($rejected && $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'] === 'broken')->toBeTrue();

		$GLOBALS['alarmmanager_test_store']       = [];
		$GLOBALS['alarmmanager_test_credentials'] = 1;
		$rejected                                 = false;

		try {
			alarmmanager_setup_key();
		} catch (RuntimeException $error) {
			$rejected = true;
		}
		expect($rejected && $GLOBALS['alarmmanager_test_store'] === [])->toBeTrue();

		$GLOBALS['alarmmanager_test_write_failure'] = true;
		$rejected                                   = false;

		try {
			alarmmanager_setup_key();
		} catch (RuntimeException $error) {
			$rejected = true;
		}
		expect($rejected && $GLOBALS['alarmmanager_test_store'] === [])->toBeTrue();
		$GLOBALS['alarmmanager_test_write_failure'] = false;
	});

it('upgrade refuses lost keys and failed writes', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		$GLOBALS['alarmmanager_test_store'] = [];
		expect(plugin_alarmmanager_upgrade())->toBeFalse();
	});

it('separate installations generate separate keys', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		$GLOBALS['alarmmanager_test_store'] = [];
		expect(plugin_alarmmanager_install())->toBeTrue();
		$key                                = $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'];
		$GLOBALS['alarmmanager_test_store'] = [];
		alarmmanager_setup_key();
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->not->toBe($key, 'Separate installation reused a key.');
	});

it('sql flow debug blocks key access', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		alarmmanager_setup_key();
		$GLOBALS['config']['DEBUG_SQL_FLOW'] = true;
		expect(alarmmanager_key_ready())->toBeFalse();
		unset($GLOBALS['config']['DEBUG_SQL_FLOW']);
	});

it('registration failure is detected', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		expect(plugin_alarmmanager_install())->toBeTrue();
		$saved_key                           = $GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'];
		AlarmManagerTestCase::resetAlarmManagerTestState();
		$GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'] = $saved_key;
		$GLOBALS['alarmmanager_test_registration_failure']        = true;
		expect(plugin_alarmmanager_install())->toBeFalse();
		expect($GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'])->toBe($saved_key, 'Registration failure changed the key.');
		$GLOBALS['alarmmanager_test_registration_failure'] = false;
	});

it('report navigation respects view and administration permissions', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/web_view.php');
		$GLOBALS['alarmmanager_test_allowed_pages'] = [];
		ob_start();
		alarmmanager_show_tab();
		expect(ob_get_clean())->toBe('', 'No top tab without the view realm');
		$GLOBALS['alarmmanager_test_allowed_pages'] = ['alarmmanager.php'];
		ob_start();
		alarmmanager_show_tab();
		expect(ob_get_clean())->toContain('alt="Alarm Manager"');
		unset($GLOBALS['alarmmanager_test_allowed_pages']);

		foreach ([false, true] as $admin) {
			ob_start();
			alarmmanager_web_open(['admin' => $admin], 'dashboard');
			$html = ob_get_clean();
			expect($html)->not->toContain('href="alarmmanager_admin.php"');
			expect(substr_count($html, 'href="alarmmanager.php?tab='))->toBe(3, 'Routing decisions are part of Events');
		}
		ob_start();
		alarmmanager_web_open(['admin' => true], 'admin');
		$html = ob_get_clean();
		expect($html)->not->toContain('href="alarmmanager.php"');
		expect($html)->not->toContain('alarmmanager.php?tab=');
	});

it('administration sections use the native console menu', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		$previous_menu    = $GLOBALS['menu'] ?? [];
		$previous_glyphs  = $GLOBALS['menu_glyphs'] ?? [];
		$previous_enabled = $GLOBALS['alarmmanager_test_plugin_enabled'] ?? null;

		try {
			$GLOBALS['menu']                              = ['Management' => ['host.php' => 'Devices'], 'Import/Export' => []];
			$GLOBALS['menu_glyphs']                       = [];
			$GLOBALS['alarmmanager_test_plugin_enabled']  = true;
			alarmmanager_config_arrays();
			$items = $GLOBALS['menu']['Alarm Manager Settings'];
			expect($items)->toHaveCount(6);

			foreach (alarmmanager_admin_sections() as $section => $label) {
				expect($items['plugins/alarmmanager/alarmmanager_admin.php?action=' . $section . '&section=' . $section])->toBe($label);
			}
			expect($items)->not->toHaveKey('plugins/alarmmanager/alarmmanager_admin.php');
			expect($GLOBALS['menu']['Management'])->toBe(['host.php' => 'Devices']);
		} finally {
			$GLOBALS['menu']                              = $previous_menu;
			$GLOBALS['menu_glyphs']                       = $previous_glyphs;
			$GLOBALS['alarmmanager_test_plugin_enabled']  = $previous_enabled;
		}
	});

it('disabled plugin does not inject the console menu', function () {
		// Cacti core never disables the config_arrays hook itself (so a disabled
		// plugin can still reach its settings); the menu gate has to live here.
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		$previous_menu    = $GLOBALS['menu'] ?? [];
		$previous_glyphs  = $GLOBALS['menu_glyphs'] ?? [];
		$previous_enabled = $GLOBALS['alarmmanager_test_plugin_enabled'] ?? null;

		try {
			$GLOBALS['menu']                              = ['Management' => ['host.php' => 'Devices'], 'Import/Export' => []];
			$GLOBALS['menu_glyphs']                       = [];
			$GLOBALS['alarmmanager_test_plugin_enabled']  = false;
			alarmmanager_config_arrays();
			expect($GLOBALS['menu'])->not->toHaveKey('Alarm Manager Settings');
			expect($GLOBALS['menu'])->toBe(['Management' => ['host.php' => 'Devices'], 'Import/Export' => []]);
		} finally {
			$GLOBALS['menu']                              = $previous_menu;
			$GLOBALS['menu_glyphs']                       = $previous_glyphs;
			$GLOBALS['alarmmanager_test_plugin_enabled']  = $previous_enabled;
		}
	});

it('device backfill avoids collation mix and logs failed steps', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_log']             = [];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn () => 1;
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql) use (&$writes) {
			$writes[] = $sql;

			return true;
		};
		expect(alarmmanager_schema_ui())->toBeTrue();
		expect($writes[0])->toContain("CAST(JSON_TYPE(JSON_EXTRACT(payload, '$.device.id')) AS BINARY) = 'INTEGER'");
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);

		$GLOBALS['alarmmanager_test_execute_handler'] = static function () {
			$GLOBALS['database_last_error'] = 'DB Execute Failed!, Error 1267: Illegal mix of collations';

			return false;
		};
		expect(alarmmanager_schema_ui())->toBeFalse();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['schema step v4 failed (storage_failure): DB Execute Failed!, Error 1267: Illegal mix of collations']);

		$GLOBALS['alarmmanager_test_log'] = [];
		expect(alarmmanager_schema_failed('v2', 'newer_schema'))->toBeFalse();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['schema step v2 failed (newer_schema)'], 'A stale database error is not blamed for a non-storage failure.');
		unset($GLOBALS['database_last_error']);
	});

it('schema install succeeds against the fake database', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		wm_test_setup_test_fakeSchemaDatabase([], null);

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			expect($GLOBALS['alarmmanager_test_log'])->toBe([], 'A healthy install logs no schema failure.');
			expect(preg_grep('/SET version = 14 WHERE id = 1/', $GLOBALS['alarmmanager_test_schema_writes']))->not->toBeEmpty();
		} finally {
			unset($GLOBALS['database_last_error'], $GLOBALS['alarmmanager_test_schema_writes']);
		}
	});

it('schema step failure is logged and does not advance the version', function (string $function, string $step, string $reason, array $cells, ?string $fail_on) {
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		wm_test_setup_test_fakeSchemaDatabase($cells, $fail_on);

		try {
			expect($function())->toBeFalse();
			$detail = in_array($reason, ['storage_failure', 'schema_failure'], true) ? ': ' . $GLOBALS['database_last_error'] : '';
			expect($GLOBALS['alarmmanager_test_log'])->toBe(["schema step $step failed ($reason)$detail"], 'Exactly one line names the failed step and reason.');
			expect(preg_grep('/plugin_alarmmanager_schema SET version|INSERT INTO plugin_alarmmanager_schema/', $GLOBALS['alarmmanager_test_schema_writes']))->toBe([], 'A failed step does not advance the schema version.');
		} finally {
			unset($GLOBALS['database_last_error'], $GLOBALS['alarmmanager_test_schema_writes']);
		}
	})->with(wm_test_setup_test_schemaStepFailures());

it('plugin metadata', function () {
		AlarmManagerTestCase::alarmmanager_test_load('setup.php');

		$info = plugin_alarmmanager_version();
		expect($info['name'])->toBe('alarmmanager', 'Metadata name is invalid.');
		expect($info['compat'])->toBe('1.2.29', 'Metadata compat is invalid.');
	});
