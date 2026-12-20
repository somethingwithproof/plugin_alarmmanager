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


function wm_test_ingestion_test_alarmmanager_db_sample(string $id, string $mode = 'centralized') {
		$event                 = json_decode(file_get_contents(__DIR__ . '/../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$event['event_id']     = $id;
		$event['collector_id'] = 2;

		return ['contract_version' => 1] + ($mode === 'centralized' ? [] : ['mode' => $mode]) + [ 'status' => 'unhandled', 'event' => $event, 'producer_marker' => 'preserve'];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('durable ingestion lifecycle and concurrency', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN. This creates a new temporary database.');
		}

		if (!function_exists('pcntl_fork')) {
			\PHPUnit\Framework\Assert::markTestSkipped('pcntl is required for the competing-process fixtures.');
		}

		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/ingestion.php');
		$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$database                        = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$GLOBALS['alarmmanager_test_db']->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
		$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
		$GLOBALS['config'] = ['poller_id' => 2];

		try {
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT NOT NULL, name VARCHAR(255) NOT NULL, value TEXT, PRIMARY KEY (user_id, name)) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY, version VARCHAR(32), status INT) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager', '0.1.0', 1)");
			expect(plugin_alarmmanager_install())->toBeTrue();
			expect(plugin_alarmmanager_install())->toBeTrue();
			expect(plugin_alarmmanager_upgrade())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();
			$first = alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('first'));
			expect($first['status'] === 'accepted')->toBeTrue();
			expect($first['producer_marker'])->toBe('preserve', 'Envelope was not preserved.');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_jobs'))->toBe(1, 'Processing job missing.');
			expect((int) db_fetch_cell_prepared('SELECT processing_poller_id FROM plugin_alarmmanager_events'))->toBe(2, 'Local processing owner missing.');
			expect((int) db_fetch_cell_prepared('SELECT @@in_transaction'))->toBe(0, 'Acceptance preceded commit.');
			$foreign                          = wm_test_ingestion_test_alarmmanager_db_sample('foreign-collector');
			$foreign['event']['collector_id'] = 3;
			expect(alarmmanager_submit($foreign)['error'])->toBe('invalid_event', 'Collectors may only submit their own events.');
			$again = alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('first'));
			expect($again['status'] === 'already_accepted' && $again['event_row_id'] === $first['event_row_id'])->toBeTrue();
			$conflict                     = wm_test_ingestion_test_alarmmanager_db_sample('first');
			$conflict['event']['summary'] = 'Different data under same ID';
			$result                       = alarmmanager_submit($conflict);
			expect($result['status'] === 'failed' && $result['error'] === 'event_identity_conflict')->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec("UPDATE plugin_alarmmanager_jobs SET status = 'completed'");
			alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('first'));
			expect(db_fetch_cell_prepared('SELECT status FROM plugin_alarmmanager_jobs'))->toBe('completed', 'Duplicate reopened a completed job.');
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('mode-switch', 'observe'))['status'] === 'failed')->toBeTrue();
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('mode-switch'))['status'] === 'accepted')->toBeTrue();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_events WHERE event_id = 'mode-switch'"))->toBe(1, 'One local event identity.');
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE plugin_config SET status = 4');
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('disabled'))['status'] === 'unhandled')->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec('DELETE FROM plugin_config');
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('missing'))['status'] === 'unhandled')->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager', '0.2.0', 1)");
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_config TO plugin_config_unavailable');
			$availability_failure = alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('availability-failure'));
			expect($availability_failure['status'] === 'failed')->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_config_unavailable TO plugin_config');
			$invalid                     = wm_test_ingestion_test_alarmmanager_db_sample('invalid');
			$invalid['event']['summary'] = "\xff";
			expect(alarmmanager_submit($invalid)['error'] === 'invalid_event')->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_alarmmanager_jobs TO plugin_alarmmanager_jobs_unavailable');
			$result = alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('rollback'));
			expect($result['status'] === 'failed')->toBeTrue();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_events WHERE event_id = 'rollback'"))->toBe(0, 'Partial insertion did not roll back.');
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_alarmmanager_jobs_unavailable TO plugin_alarmmanager_jobs');
			$GLOBALS['alarmmanager_fail_commit'] = true;
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('commit-fault'))['status'] === 'failed')->toBeTrue();
			$GLOBALS['alarmmanager_fail_commit'] = false;
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_events WHERE event_id = 'commit-fault'"))->toBe(0, 'Commit fault did not roll back.');
			$GLOBALS['alarmmanager_test_db']->beginTransaction();
			expect(alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('outer-transaction'))['error'] === 'transaction_unavailable')->toBeTrue();
			expect($GLOBALS['alarmmanager_test_db']->inTransaction())->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->rollBack();

			// Close the parent connection before forking; each child opens its own.
			$GLOBALS['alarmmanager_test_db'] = null;
			$children                        = [];

			for ($i = 0; $i < 8; $i++) {
				$pid = pcntl_fork();

				if ($pid === -1) {
					throw new RuntimeException('Fork failed.');
				}

				if ($pid === 0) {
					$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
					$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
					$status = alarmmanager_submit(wm_test_ingestion_test_alarmmanager_db_sample('concurrent'))['status'];
					exit($status === 'accepted' ? 10 : ($status === 'already_accepted' ? 11 : 12));
				}
				$children[] = $pid;
			}
			$accepted   = 0;
			$duplicates = 0;

			foreach ($children as $pid) {
				pcntl_waitpid($pid, $status);
				$code = pcntl_wexitstatus($status);
				$accepted   += $code === 10 ? 1 : 0;
				$duplicates += $code === 11 ? 1 : 0;
			}
			$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
			expect($accepted === 1 && $duplicates === 7)->toBeTrue();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_events WHERE event_id = 'concurrent'"))->toBe(1, 'Concurrent event duplication.');
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_jobs AS j INNER JOIN plugin_alarmmanager_events AS e ON e.id = j.event_row_id WHERE e.event_id = 'concurrent'"))->toBe(1, 'Concurrent job duplication.');
			$event_count = db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events');
			$key         = db_fetch_cell_prepared("SELECT value FROM settings_user WHERE name = 'alarmmanager_key'");
			plugin_alarmmanager_uninstall();
			expect(db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events') === $event_count)->toBeTrue();
			expect(db_fetch_cell_prepared("SELECT value FROM settings_user WHERE name = 'alarmmanager_key'") === $key)->toBeTrue();
		} finally {
			if (!$GLOBALS['alarmmanager_test_db']) {
				$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			}

			if ($GLOBALS['alarmmanager_test_db']->inTransaction()) {
				$GLOBALS['alarmmanager_test_db']->rollBack();
			}
			$GLOBALS['alarmmanager_test_db']->exec("DROP DATABASE `$database`");
		}
	})->group('db');
