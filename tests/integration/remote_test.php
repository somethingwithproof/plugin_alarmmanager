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


function wm_test_remote_test_rreject(callable $action, string $label) {
		try {
			$action();
		} catch (Throwable $error) {
			expect(true)->toBeTrue();

			return;
		}

		test()->fail($label);
	}

function wm_test_remote_test_ruse(int $poller) {
		$GLOBALS['config']               = ['poller_id' => $poller];
		$GLOBALS['alarmmanager_test_db'] = test()->connections[$poller];
		$GLOBALS['remote_db_cnn_id']     = test()->connections[1] ?? null;
		unset($GLOBALS['alarmmanager_route_cache']);
	}

function wm_test_remote_test_rgrant(int $poller, string $owner = 'core', int $epoch = 1) {
		return ['device_id' => 42, 'deployment_uuid' => str_repeat('d', 32), 'poller_id' => $poller, 'epoch' => $epoch, 'owner' => $owner, 'mode' => 'centralized', 'channels' => ['email', 'script'], 'valid_from' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200)];
	}

function wm_test_remote_test_rhost(string $kind, int $fail, int $recover = 0) {
		return ['id'=>42, 'hostname'=>'router.test', 'description'=>'Fixture router', 'status'=>$kind === 'raised' ? 1 : 3, 'status_fail_date'=>$fail, 'status_rec_date'=>$recover];
	}

function wm_test_remote_test_rwrite(array $host) {
		return static function () use ($host): bool { return db_execute_prepared('UPDATE host SET status=?, status_fail_date=FROM_UNIXTIME(?), status_rec_date=FROM_UNIXTIME(?), status_event_count=0 WHERE id=?', [$host['status'], $host['status_fail_date'], $host['status_rec_date'], $host['id']], false); };
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('remote device pipeline across collectors', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the remote lane.');
		}

		require_once dirname(__DIR__, 2) . '/setup.php';
		require_once dirname(__DIR__, 2) . '/includes/remote.php';
		require_once dirname(__DIR__, 2) . '/includes/queue.php';
		require_once dirname(__DIR__, 2) . '/includes/processor.php';
		require_once dirname(__DIR__, 2) . '/includes/delivery.php';
		$databases                       = [];
		$this->connections               = [];
		$GLOBALS['config']               = ['poller_id' => 1];
		$server                          = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $server;

		try {
			foreach ([1, 2, 3] as $poller) {
				$database           = 'alarmmanager_test_' . bin2hex(random_bytes(6));
				$databases[$poller] = $database;
				$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
				$this->connections[$poller] = alarmmanager_test_connect();
				$this->connections[$poller]->exec("USE `$database`");
				wm_test_remote_test_ruse($poller);
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY (user_id,name)) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY,version VARCHAR(32),status INT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager','0.7.0',1)");
				$GLOBALS['alarmmanager_test_db']->exec("CREATE TABLE host (id INT PRIMARY KEY,poller_id INT,deleted VARCHAR(2) DEFAULT '',status INT,status_event_count INT DEFAULT 0,status_fail_date DATETIME NULL,status_rec_date DATETIME NULL) ENGINE=InnoDB");
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO host (id,poller_id,status) VALUES (42,$poller,3)");

				require_once __DIR__ . '/../fixtures/device_metadata_schema.php';
				alarmmanager_test_device_metadata_schema($GLOBALS['alarmmanager_test_db']);
				expect(plugin_alarmmanager_install())->toBeTrue();
				expect(plugin_alarmmanager_install())->toBeTrue();
				expect(plugin_alarmmanager_upgrade())->toBeTrue();
				$ids[$poller]  = alarmmanager_node_uuid();
				$keys[$poller] = alarmmanager_secret_key();
			}
			expect(count(array_unique($ids)))->toBe(3, 'independent durable node identities');
			expect($keys[1])->not->toBe($keys[2], 'remote setup key independent');
			wm_test_remote_test_ruse(1);
			$routes = json_decode(file_get_contents(__DIR__ . '/../fixtures/routing-delivery.json'), true);

			foreach ($routes['endpoints'] as &$endpoint) {
				$endpoint['transport']['credential'] = true;
				$endpoint['transport']['ca_bundle']  = null;
			}unset($endpoint);
			alarmmanager_apply_configuration($routes);
			alarmmanager_save_credential(1, ['headers' => ['Authorization' => 'Bearer remote-fixture']]);
			alarmmanager_save_credential(2, ['headers' => ['X-API-Key' => 'remote-fixture']]);
			$grant = alarmmanager_device_grant_validate(wm_test_remote_test_rgrant(2));
			alarmmanager_transaction(static function () use ($grant): void {alarmmanager_install_device_grant($grant); });
			$bundle = alarmmanager_remote_export_configuration(2, [1, 2]);
			expect(count($bundle['credentials']))->toBe(2, 'selected credentials exported');
			wm_test_remote_test_ruse(2);
			alarmmanager_remote_provision($bundle);
			expect(alarmmanager_secret_key() === $keys[2])->toBeTrue();
			expect(alarmmanager_load_credential(1)['headers']['Authorization'] === 'Bearer remote-fixture')->toBeTrue();
			$bad                                                         = $bundle;
			$bad['credentials'][0]['record']['headers']['Authorization'] = "invalid\r\nheader";
			$revision                                                    = (int)db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema');
			wm_test_remote_test_rreject(fn () => alarmmanager_remote_provision($bad), 'invalid provisioning rejected');
			expect((int)db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema'))->toBe($revision, 'invalid provisioning no partial config change');
			alarmmanager_remote_provision($bundle);
			expect(alarmmanager_node_uuid() === $ids[2])->toBeTrue();
			$fail = time() - 30;
			$down = wm_test_remote_test_rhost('raised', $fail);
			expect(alarmmanager_device_core_commit($down, 3, wm_test_remote_test_rwrite($down)))->toBeTrue();
			expect((int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'))->toBe(1, 'host status persisted');
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events'))->toBe(1, 'one device event');
			$decision = alarmmanager_device_thold_decision($down, 'raised');
			expect($decision['owned'])->toBeTrue();
			expect(alarmmanager_device_core_commit($down, 3, wm_test_remote_test_rwrite($down)))->toBeFalse();
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events'))->toBe(1, 'stale no second event');
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_alarmmanager_jobs TO jobs_unavailable');
			$up = wm_test_remote_test_rhost('recovered', $fail, time());
			expect(alarmmanager_device_core_commit($up, 1, wm_test_remote_test_rwrite($up)))->toBeFalse();
			expect((int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'))->toBe(1, 'status rolls back with event');
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE jobs_unavailable TO plugin_alarmmanager_jobs');
			$this->connections[1]->exec('UPDATE plugin_config SET status=4'); // Main disabled/unreachable is irrelevant to the local collector pipeline.

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			$sent                                       = [];
			$GLOBALS['alarmmanager_transport_handlers'] = ['restapi'=> static function ($event,$endpoint,$key) use (&$sent) {
				alarmmanager_load_credential((int)$endpoint['id']);
				$sent[] = $endpoint['id'] . ':' . $key;

				return ['outcome'=>'success', 'code'=>'fixture_sent', 'external_reference' => ['id' => 'CASE-' . $endpoint['id'], 'url' => 'https://tickets.example.invalid/case']];
			}, 'webhook'=>static function ($event,$endpoint,$key) use (&$sent) {
				alarmmanager_load_credential((int)$endpoint['id']);
				$sent[] = $endpoint['id'] . ':' . $key;

				return ['outcome'=>'success', 'code'=>'fixture_sent', 'external_reference' => ['id' => 'CASE-' . $endpoint['id'], 'url' => 'https://tickets.example.invalid/case']];
			}];

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			expect(count($sent))->toBe(2, 'disconnected local fanout delivered');
			expect((int)db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE status='completed'"))->toBe(2, 'remote outcomes durable');
			$remoteEvents = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events');
			wm_test_remote_test_ruse(1);
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE plugin_config SET status=1');
			wm_test_remote_test_ruse(2);
			$body = alarmmanager_sync_export(100);
			expect(is_string($body))->toBeTrue();
			expect(alarmmanager_sync_export(100) === $body)->toBeTrue();
			wm_test_remote_test_ruse(1);
			$ack = alarmmanager_sync_receive($body, 2);
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'))->toBeGreaterThan(0);
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_jobs'))->toBe(0, 'reconciliation creates no processing jobs');
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBe(0, 'reconciliation creates no delivery jobs');
			$reference_archive = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE entity = 'delivery' ORDER BY entity_id LIMIT 1");
			expect(json_decode(json_decode($reference_archive['definition'], true)['external_reference'], true)['id'])->toBe('CASE-1', 'Signed remote history retains external reference without redispatch');
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_normalize(['external_reference' => json_encode(['id' => 'CASE-1', 'url' => 'javascript:alert(1)'])]), 'Invalid remote reference link is rejected');
			$historyCount = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history');
			expect(alarmmanager_sync_receive($body, 2) === $ack)->toBeTrue();
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'))->toBe($historyCount, 'replay no history duplicates');
			$mirror   = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE entity='event' LIMIT 1");
			$original = json_decode($mirror['definition'], true);
			$seed     = alarmmanager_validate_event(json_decode($original['payload'], true));
			expect($seed['event_id'] === json_decode($body, true)['records'][0]['data']['event_id'])->toBeTrue();
			expect($seed['collector_id'])->toBe(2, 'original collector retained');
			wm_test_remote_test_ruse(2);
			$badAck           = json_decode($ack, true);
			$badAck['digest'] = str_repeat('0', 64);
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_acknowledge(json_encode($badAck)), 'wrong ack refused');
			expect(alarmmanager_sync_export(100) === $body)->toBeTrue();
			alarmmanager_sync_acknowledge($ack);
			expect(alarmmanager_sync_export(100))->toBeNull();
			expect(count($sent))->toBe(2, 'sync never resends successful delivery');
			$up = wm_test_remote_test_rhost('recovered', $fail, time());
			expect(alarmmanager_device_core_commit($up, 1, wm_test_remote_test_rwrite($up)))->toBeTrue();

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			expect(count($sent))->toBe(4, 'recovery delivered locally');
			$newBody = alarmmanager_sync_export(100);
			wm_test_remote_test_ruse(1);
			$newAck     = alarmmanager_sync_receive($newBody, 2);
			$finalCount = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history');
			alarmmanager_sync_receive($body, 2);
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'))->toBe($finalCount, 'older batch cannot rewind new history');
			wm_test_remote_test_ruse(2);
			alarmmanager_sync_acknowledge($newAck);
			$newFail = $fail + 60;
			$ongoing = wm_test_remote_test_rhost('raised', $newFail);
			expect(alarmmanager_device_core_commit($ongoing, 3, wm_test_remote_test_rwrite($ongoing)))->toBeTrue();
			expect(alarmmanager_device_core_commit($up, 1, wm_test_remote_test_rwrite($up)))->toBeFalse();

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			$ongoingBody = alarmmanager_sync_export(100);
			wm_test_remote_test_ruse(1);
			$ongoingAck = alarmmanager_sync_receive($ongoingBody, 2);
			$latest     = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE device_id=42 AND source='cacti_device' ORDER BY sequence DESC LIMIT 1");
			$seed       = alarmmanager_validate_event(json_decode(json_decode($latest['definition'], true)['payload'], true));
			wm_test_remote_test_ruse(2);
			alarmmanager_sync_acknowledge($ongoingAck);
			$fail = $newFail;
			$down = $ongoing;
			// Reassign after lease cutoff; preserve an ongoing episode without requeueing its raise.
			$grantOld             = alarmmanager_device_grant(42);
			$future               = wm_test_remote_test_rgrant(3, 'core', 2);
			$future['seed_event'] = $seed;
			wm_test_remote_test_rreject(fn () => alarmmanager_device_grant_validate(array_diff_key($future, ['seed_event'=>1])), 'handoff seed required');
			$future = alarmmanager_device_grant_validate($future);
			wm_test_remote_test_rreject(fn () => alarmmanager_transaction(fn () => alarmmanager_install_device_grant($future)), 'overlapping reassignment refused');
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE plugin_alarmmanager_device_owners SET valid_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 900 SECOND)');
			$this->connections[1]->exec('UPDATE plugin_alarmmanager_device_owners SET valid_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 900 SECOND)');
			expect(alarmmanager_device_event_authorized($seed, 10))->toBeFalse();
			expect(alarmmanager_device_thold_decision(wm_test_remote_test_rhost('raised', time()), 'raised')['owned'])->toBeTrue();
			wm_test_remote_test_ruse(1);
			$future               = wm_test_remote_test_rgrant(3, 'core', 2);
			$future['seed_event'] = $seed;
			$future               = alarmmanager_device_grant_validate($future);
			alarmmanager_transaction(fn () => alarmmanager_install_device_grant($future));
			$next = alarmmanager_remote_export_configuration(3, [1, 2]);
			wm_test_remote_test_ruse(3);
			alarmmanager_remote_provision($next);
			expect((int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'))->toBe(1, 'handoff restores current down state');
			expect((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_jobs'))->toBe(0, 'handoff seed creates no jobs');
			expect(alarmmanager_device_thold_decision($down, 'raised')['owned'])->toBeTrue();
			$newUp = wm_test_remote_test_rhost('recovered', $fail, time() + 1);
			expect(alarmmanager_device_core_commit($newUp, 1, wm_test_remote_test_rwrite($newUp)))->toBeTrue();

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int)db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states LIMIT 1'))->toBe(0, 'new collector closes same episode');
			$latest = alarmmanager_db_row('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1');
			$latest = json_decode($latest['payload'], true);
			expect($latest['episode_id'] === $seed['episode_id'] && $latest['sequence'] > $seed['sequence'])->toBeTrue();
			// Native Cacti dates have second resolution. Separate outages in the same second still need new episodes.
			wm_test_remote_test_ruse(3);
			$sameSecond = $fail + 120;
			$one        = wm_test_remote_test_rhost('raised', $sameSecond);
			expect(alarmmanager_device_core_commit($one, 3, wm_test_remote_test_rwrite($one)))->toBeTrue();
			$oneEvent = json_decode(db_fetch_cell_prepared('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1'), true);
			$oneUp    = wm_test_remote_test_rhost('recovered', $sameSecond, $sameSecond);
			expect(alarmmanager_device_core_commit($oneUp, 1, wm_test_remote_test_rwrite($oneUp)))->toBeTrue();
			expect(alarmmanager_device_core_commit($one, 3, wm_test_remote_test_rwrite($one)))->toBeTrue();
			$twoEvent = json_decode(db_fetch_cell_prepared('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1'), true);
			expect($oneEvent['event_id'] !== $twoEvent['event_id'] && $oneEvent['episode_id'] !== $twoEvent['episode_id'])->toBeTrue();
			$badMode = alarmmanager_submit(['contract_version'=>1, 'mode'=>'observe', 'event'=>$twoEvent]);
			expect($badMode['status'] === 'failed')->toBeTrue();
			$untrusted                                  = $twoEvent;
			$untrusted['context']['ownership_epoch']    = 999;
			expect(alarmmanager_device_event_authorized($untrusted))->toBeFalse();
			// AUTO_INCREMENT allocation order is not commit order. Prefix locking must not skip a late commit.
			wm_test_remote_test_ruse(2);
			$concurrentDir = sys_get_temp_dir() . '/alarmmanager_commit_' . bin2hex(random_bytes(6));
			mkdir($concurrentDir, 0700);
			$childFile = $concurrentDir . '/child.php';
			$ready     = $concurrentDir . '/ready';
			$childCode = '<?php require_once(' . var_export(__DIR__ . '/bootstrap.php', true) . '); $alarmmanager_test_db=alarmmanager_test_connect(); $alarmmanager_test_db->exec(' . var_export('USE `' . $databases[2] . '`', true) . "); \$alarmmanager_test_db->beginTransaction(); \$alarmmanager_test_db->exec(\"INSERT INTO plugin_alarmmanager_decisions (event_row_id,rule_id,endpoint_id,reason,created_at) VALUES (1,991,0,'commit-a',UTC_TIMESTAMP(6))\"); file_put_contents(" . var_export($ready, true) . ",'ready'); usleep(500000); \$alarmmanager_test_db->commit();";
			file_put_contents($childFile, $childCode);
			$command = [PHP_BINARY];

			$child = proc_open([...$command, $childFile], [0=>['file', '/dev/null', 'r'], 1=>['file', '/dev/null', 'w'], 2=>['file', $concurrentDir . '/child.log', 'w']], $pipes);

			for ($i = 0; $i < 100 && !is_file($ready); $i++) {
				usleep(10000);
			}
			expect(is_file($ready))->toBeTrue();
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id,rule_id,endpoint_id,reason,created_at) VALUES (1,992,0,'commit-b',UTC_TIMESTAMP(6))");
			$concurrentBody = alarmmanager_sync_export(100);
			$records        = json_decode($concurrentBody, true)['records'];
			$reasons        = [];

			foreach ($records as $record) {
				if ($record['entity'] === 'decision') {
					$reasons[] = $record['data']['reason'];
				}
			}
			expect(in_array('commit-a', $reasons, true) && in_array('commit-b', $reasons, true))->toBeTrue();
			expect(proc_close($child))->toBe(0, 'concurrent source committed');

			foreach (glob($concurrentDir . '/*') as $file) {
				unlink($file);
			}
			rmdir($concurrentDir);
			// Measure confirmed transition overhead against native status writes in this disposable DB.
			wm_test_remote_test_ruse(3);
			$timings     = [];
			$queryCounts = [];

			for ($i = 0; $i < 40; $i++) {
				$kind    = $i % 2 === 0 ? 'recovered' : 'raised';
				$status  = $kind  === 'raised' ? 1 : 3;
				$current = alarmmanager_db_row('SELECT status, UNIX_TIMESTAMP(status_fail_date) AS fail FROM host WHERE id=42');
				$sample  = wm_test_remote_test_rhost($kind, $kind === 'raised' ? time() : (int)$current['fail'], time());
				$q       = $GLOBALS['alarmmanager_test_queries'];
				$start   = hrtime(true);

				if (!alarmmanager_device_core_commit($sample, (int)$current['status'], wm_test_remote_test_rwrite($sample))) {
					throw new RuntimeException('measurement_transition');
				}
				$timings[]     = (hrtime(true) - $start) / 1e6;
				$queryCounts[] = $GLOBALS['alarmmanager_test_queries'] - $q;
			}
			sort($timings);
			$native = [];

			for ($i = 0; $i < 40; $i++) {
				$start = hrtime(true);
				wm_test_remote_test_rwrite($sample)();
				$native[] = (hrtime(true) - $start) / 1e6;
			}
			$measurement = ['fixture'=>'PHP 8.3.6 / MariaDB 10.11.14 / PDO adapters; no installed poller', 'confirmed_transitions'=>40, 'median_ms'=>$timings[20], 'p95_ms'=>$timings[37], 'queries_per_transition'=>array_sum($queryCounts) / 40, 'native_status_write_mean_ms'=>array_sum($native) / 40, 'php_peak_bytes'=>memory_get_peak_usage(true), 'normal_samples'=>'Source cache fixture verifies one grant lookup per cache window and zero per-sample configuration queries.'];

			if (getenv('ALARMMANAGER_DEVICE_MEASUREMENT')) {
				file_put_contents(getenv('ALARMMANAGER_DEVICE_MEASUREMENT'), json_encode($measurement, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
			}
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);

			foreach ($databases as $database) {
				$server->exec("DROP DATABASE IF EXISTS `$database`");
			}
		}
	})->group('db');

it('native cacti connection preserves history across failures', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the remote lane.');
		}
		require_once dirname(__DIR__, 2) . '/setup.php';
		require_once dirname(__DIR__, 2) . '/includes/replication.php';
		require_once dirname(__DIR__, 2) . '/includes/remote.php';
		require_once dirname(__DIR__, 2) . '/includes/ingestion.php';
		require_once dirname(__DIR__, 2) . '/tests/fixtures/device_metadata_schema.php';
		$databases                       = [];
		$this->connections               = [];
		$GLOBALS['config']               = ['poller_id' => 1];
		$server                          = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $server;

		try {
			foreach ([1, 2] as $poller) {
				$database                 = 'alarmmanager_test_' . bin2hex(random_bytes(6));
				$databases[$poller]       = $database;
				$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
				$this->connections[$poller] = alarmmanager_test_connect();
				$this->connections[$poller]->exec("USE `$database`");
				wm_test_remote_test_ruse($poller);
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY (user_id,name)) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY,version VARCHAR(32),status INT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager','0.7.0',1)");
				alarmmanager_test_device_metadata_schema($GLOBALS['alarmmanager_test_db']);
				expect(plugin_alarmmanager_install())->toBeTrue();
				$nodes[$poller] = (string) $this->connections[$poller]->query('SELECT instance_uuid FROM plugin_alarmmanager_node')->fetchColumn();
			}
			wm_test_remote_test_ruse(2);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_sync_peers'))->toBe(0, 'No collector pairing required.');
			expect(alarmmanager_sync_send())->toBeTrue();
			expect($this->connections[1]->query('SELECT instance_uuid FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetchColumn())->toBe($nodes[2]);
			expect($this->connections[1]->query('SELECT last_seen FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetchColumn())->not->toBeFalse();

			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (1, 0, 0, 'native-fixture', UTC_TIMESTAMP(6))");
			$body = alarmmanager_sync_export(100);
			expect($body)->toContain('native-fixture');
			unset($GLOBALS['remote_db_cnn_id']);
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_send(), 'Offline main preserves pending history.');
			expect(alarmmanager_sync_export(100))->toBe($body, 'Exact pending batch survives connection loss.');
			expect((int) db_fetch_cell_prepared('SELECT acked FROM plugin_alarmmanager_sync_sender'))->toBe(0);

			$GLOBALS['remote_db_cnn_id'] = $this->connections[1];
			$this->connections[1]->exec("UPDATE plugin_config SET status = 4 WHERE directory = 'alarmmanager'");
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_send(), 'Disabled main plugin refuses import.');
			expect(alarmmanager_sync_export(100))->toBe($body);
			$this->connections[1]->exec("UPDATE plugin_config SET status = 1 WHERE directory = 'alarmmanager'");

			// Failure after a history write rolls back main and leaves the collector cursor intact.
			$this->connections[1]->exec("CREATE TRIGGER reject_batch BEFORE INSERT ON plugin_alarmmanager_remote_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'");
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_send(), 'Main transaction failure preserves pending history.');
			expect((int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history')->fetchColumn())->toBe(0);
			expect(alarmmanager_sync_export(100))->toBe($body);
			$this->connections[1]->exec('DROP TRIGGER reject_batch');

			// Simulate main committing before the collector receives its acknowledgment.
			$ack = alarmmanager_sync_receive($body, 2, $this->connections[1]);
			expect(alarmmanager_sync_export(100))->toBe($body);
			expect(alarmmanager_sync_send())->toBeTrue();
			expect(alarmmanager_sync_export(100))->toBeNull();
			expect((int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history')->fetchColumn())->toBe(1);
			expect((int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries')->fetchColumn())->toBe(0, 'Mirroring creates no delivery jobs.');
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_acknowledge($ack), 'Stale acknowledgment cannot advance another batch.');
			$unknown              = json_decode($body, true);
			$unknown['poller_id'] = 9;
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_receive(json_encode($unknown), 9, $this->connections[1]), 'Unknown Cacti poller refused.');
			$wrong                  = json_decode($body, true);
			$wrong['receiver_uuid'] = $nodes[2];
			wm_test_remote_test_rreject(fn () => alarmmanager_sync_receive(json_encode($wrong), 2, $this->connections[1]), 'Wrong receiver refused.');
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);

			foreach ($databases as $database) {
				$server->exec("DROP DATABASE IF EXISTS `$database`");
			}
		}
	})->group('db');
