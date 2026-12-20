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

it('upgrade preserves record identities and allocates new ids', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Dedicated database create opt-in required.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			$db->exec('CREATE TABLE poller (id INT PRIMARY KEY, requires_sync VARCHAR(3), disabled CHAR(2))');
			alarmmanager_apply_configuration(['version' => 1,
				'endpoints'                                => [['id' => 37, 'name' => 'Preserved endpoint', 'type' => 'restapi']],
				'rules'                                    => [['id' => 53, 'name' => 'Preserved rule', 'endpoints' => [37]]]
			]);

			foreach (['endpoints', 'rules'] as $section) {
				$db->exec("ALTER TABLE plugin_alarmmanager_$section MODIFY id INT UNSIGNED NOT NULL");
			}
			$db->exec('CREATE TABLE plugin_alarmmanager_profiles (id INT PRIMARY KEY)');

			foreach (['api_clients', 'audit', 'sync_batches'] as $retired) {
				$db->exec("CREATE TABLE plugin_alarmmanager_$retired (id INT PRIMARY KEY)");
			}
			$db->exec('ALTER TABLE plugin_alarmmanager_rules ADD COLUMN profile_id INT');
			$db->exec('ALTER TABLE plugin_alarmmanager_device_owners ADD COLUMN profile_id INT');
			$db->exec('UPDATE plugin_alarmmanager_schema SET version = 6 WHERE id = 1');
			expect(alarmmanager_schema_install())->toBeTrue();
			expect(alarmmanager_schema_install())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('plugin_alarmmanager_profiles', 'plugin_alarmmanager_api_clients', 'plugin_alarmmanager_audit', 'plugin_alarmmanager_sync_batches')"))->toBe(0, 'Retired tables are dropped');
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('plugin_alarmmanager_rules', 'plugin_alarmmanager_device_owners') AND COLUMN_NAME = 'profile_id'"))->toBe(0);
			expect(db_fetch_cell_prepared('SELECT endpoints_json FROM plugin_alarmmanager_rules WHERE id = 53'))->toBe('[37]');

			foreach (['endpoints' => 37, 'rules' => 53] as $section => $id) {
				expect((int) db_fetch_cell_prepared("SELECT id FROM plugin_alarmmanager_$section"))->toBe($id);
				expect(db_fetch_cell_prepared("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'", ['plugin_alarmmanager_' . $section]))->toBe('auto_increment');
			}
			$db->exec("INSERT INTO plugin_alarmmanager_endpoints (name, type) VALUES ('Automatic endpoint', 'restapi')");
			expect((int) $db->lastInsertId())->toBeGreaterThan(37);
			$db->exec("INSERT INTO plugin_alarmmanager_rules (name, priority, endpoints_json, definition) VALUES ('Automatic rule', 100, '[37]', '{}')");
			expect((int) $db->lastInsertId())->toBeGreaterThan(53);
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	})->group('db');

it('upgrade from v10 adds zero touch sync columns in place', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Dedicated database create opt-in required.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/schema.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			// A pre-upgrade v10 install: file-era pairs only, no zero-touch columns.
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (2, 'legacy-pair-row', 'legacy.key')");
			$db->exec('ALTER TABLE plugin_alarmmanager_sync_peers DROP COLUMN pair_secret, DROP COLUMN allow_http, DROP COLUMN ca_pem');
			$db->exec('UPDATE plugin_alarmmanager_schema SET version = 10 WHERE id = 1');
			expect(alarmmanager_schema_install())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();

			$type = static fn (string $column): string => strtolower((string) db_fetch_cell_prepared('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['plugin_alarmmanager_sync_peers', $column]));
			expect($type('pair_secret'))->toBe('varchar(64)', 're-created pair_secret');
			expect(in_array($type('allow_http'), ['tinyint', 'tinyint(4)'], true))->toBeTrue();
			expect($type('ca_pem'))->toBe('mediumtext', 're-created ca_pem');
			$row = $db->query('SELECT * FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetch(PDO::FETCH_ASSOC);
			expect($row['instance_uuid'])->toBe('legacy-pair-row', 'Unprovisioned legacy pair preserved on upgrade');
			expect($row['key_file'])->toBe('legacy.key', 'File-era key reference preserved on upgrade');
			expect($row['pair_secret'])->toBeNull();
			expect((int) $row['allow_http'])->toBe(0);
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (3, 'another-pair-row', 'other.key')");
			expect(alarmmanager_schema_install())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	})->group('db');
