<?php
// SPDX-License-Identifier: GPL-2.0-or-later

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('poller comparison captures spine changes and deduplicates php events', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Disposable database creation must be enabled.');
		}
		require_once dirname(__DIR__, 2) . '/setup.php';
		require_once dirname(__DIR__, 2) . '/includes/polling.php';
		require_once dirname(__DIR__, 2) . '/includes/processor.php';
		require_once dirname(__DIR__, 2) . '/includes/queue.php';
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$GLOBALS['config']               = ['poller_id' => 1];
		$database                        = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");

		try {
			$db->exec("USE `$database`");
			$db->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
			$db->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY(user_id,name))');
			$db->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY, version VARCHAR(32), status INT)');
			$db->exec("INSERT INTO plugin_config VALUES ('alarmmanager','0.10.1',1)");
			$db->exec("CREATE TABLE host (id INT PRIMARY KEY,poller_id INT,status INT,deleted VARCHAR(2) DEFAULT '',disabled VARCHAR(2) DEFAULT '',availability_method INT DEFAULT 1,hostname VARCHAR(255) DEFAULT 'fixture.test',description VARCHAR(255) DEFAULT 'Fixture',status_fail_date DATETIME NULL,status_rec_date DATETIME NULL) ENGINE=InnoDB");
			require_once __DIR__ . '/../fixtures/device_metadata_schema.php';
			alarmmanager_test_device_metadata_schema($db);
			expect(plugin_alarmmanager_install())->toBeTrue();
			expect(alarmmanager_schema_install())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();
			expect((int) $db->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='host'")->fetchColumn())->toBe(0, 'No host triggers required');
			alarmmanager_apply_configuration(['version' => 1, 'endpoints' => [['id' => 1, 'name' => 'Fixture', 'type' => 'webhook', 'transport' => ['url' => 'https://example.test']]], 'rules' => [['id' => 1, 'name' => 'Device alarms', 'endpoints' => [1], 'policy' => []]]]);
			$db->exec('INSERT INTO host (id,poller_id,status) VALUES (42,1,3), (43,2,1), (44,1,3), (45,1,3), (46,1,3)');
			$db->exec("UPDATE host SET disabled='on' WHERE id=44");
			$db->exec("UPDATE host SET deleted='on' WHERE id=45");
			$db->exec('UPDATE host SET availability_method=0 WHERE id=46');
			expect(alarmmanager_device_status_check())->toBe(0, 'Initial up is a baseline, not recovery');
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_device_status')->fetchColumn())->toBe(1, 'Other collectors, disabled/deleted/unmonitored devices excluded');
			$fail = time() - 100;
			$db->exec("UPDATE host SET status=1,status_fail_date=FROM_UNIXTIME($fail) WHERE id=42");
			$GLOBALS['alarmmanager_fail_commit'] = true;
			expect(alarmmanager_device_status_check())->toBe(0, 'Failure is contained for poller');
			unset($GLOBALS['alarmmanager_fail_commit']);
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_events')->fetchColumn())->toBe(0);
			expect((int) $db->query('SELECT status FROM plugin_alarmmanager_device_status WHERE device_id=42')->fetchColumn())->toBe(3, 'Failed event cannot advance comparison state');
			expect(alarmmanager_device_status_check())->toBe(1, 'Retry captures direct Spine-style SQL down');
			expect(alarmmanager_device_status_check())->toBe(0, 'Repeated poll does not duplicate');
			$db->exec('UPDATE host SET status=2,status_rec_date=UTC_TIMESTAMP() WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1, 'Recovering emits an update, not a recovery');
			expect(alarmmanager_device_status_check())->toBe(0, 'Repeated recovering samples do not duplicate updates');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(1, 'Recovering leaves the outage active');
			expect($db->query('SELECT summary FROM plugin_alarmmanager_states')->fetchColumn())->toBe('Device Recovering');
			expect((int) $db->query('SELECT status FROM plugin_alarmmanager_device_status WHERE device_id=42')->fetchColumn())->toBe(2);
			$db->exec('UPDATE host SET status=3 WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1, 'Confirmed recovery captured');
			expect(alarmmanager_device_status_check())->toBe(0);
			$events = $db->query('SELECT transition,episode_id,sequence,payload FROM plugin_alarmmanager_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
			expect(array_column($events, 'transition'))->toBe(['raised', 'updated', 'recovered']);
			expect(array_map(static fn (array $event): string => json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR)['summary'], $events))->toBe(['Device Offline', 'Device Recovering', 'Device Online']);
			expect($events[1]['episode_id'])->toBe($events[0]['episode_id']);
			expect($events[2]['episode_id'])->toBe($events[0]['episode_id']);
			expect((int) $events[1]['sequence'])->toBeGreaterThan((int) $events[0]['sequence']);

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries')->fetchColumn())->toBe(3, 'All three transitions route');

			// Saved wording applies to subsequent events without rewriting history.
			foreach (['offline' => 'Device is Offline', 'recovering' => 'Device is Recovering', 'online' => 'Device is Online'] as $state => $text) {
				$db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(['alarmmanager_summary_' . $state, $text]);
			}
			alarmmanager_apply_configuration(['version' => 1, 'endpoints' => [['id' => 1, 'name' => 'Fixture', 'type' => 'webhook', 'transport' => ['url' => 'https://example.test']]], 'rules' => [['id' => 1, 'name' => 'Device alarms', 'endpoints' => [1], 'policy' => []]]]);
			// Existing PHP integration remains synchronous and comparison reuses its receipt.
			$fail += 20;
			$host  = ['id' => 42, 'hostname' => 'fixture.test', 'description' => 'Fixture', 'status' => 1, 'status_fail_date' => $fail, 'status_rec_date' => time()];
			$write = static fn (): bool => db_execute_prepared('UPDATE host SET status=1,status_fail_date=FROM_UNIXTIME(?) WHERE id=42', [$fail]);
			expect(alarmmanager_device_core_commit($host, 3, $write))->toBeTrue();
			expect(alarmmanager_device_status_check())->toBe(0, 'No duplicate PHP raise');
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_events')->fetchColumn())->toBe(4);
			$db->exec('UPDATE host SET status=2 WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1, 'Custom recovering text is captured');
			$db->exec('UPDATE host SET status=3,status_rec_date=UTC_TIMESTAMP() WHERE id=42');
			// Device comparison also runs before daemon mode returns from poller hook.
			$root = sys_get_temp_dir() . '/alarmmanager_status_' . bin2hex(random_bytes(5));
			mkdir($root . '/cache/alarmmanager', 0700, true);
			$db->exec("REPLACE INTO settings (name, value) VALUES ('alarmmanager_daemon_enabled', 'on')");
			$GLOBALS['config']['base_path'] = $root;

			try {
				alarmmanager_poller_bottom();
			} finally {
				unlink($root . '/cache/alarmmanager/workers.json');
				rmdir($root . '/cache/alarmmanager');
				rmdir($root . '/cache');
				rmdir($root);
				unset($GLOBALS['config']['base_path']);
			}
			expect((int) $db->query('SELECT COUNT(*) FROM plugin_alarmmanager_events')->fetchColumn())->toBe(6, 'Daemon mode still captures recovery');
			$payloads = $db->query('SELECT payload FROM plugin_alarmmanager_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
			expect(array_map(static fn (string $payload): string => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['summary'], $payloads))->toBe(['Device Offline', 'Device Recovering', 'Device Online', 'Device is Offline', 'Device is Recovering', 'Device is Online']);
			expect(alarmmanager_device_status_check())->toBe(0);
			// Repair a stranded UP snapshot whose recovery timestamp predates its open outage.
			$fail += 20;
			$host['status_fail_date'] = $fail;
			$write                    = static fn (): bool => db_execute_prepared('UPDATE host SET status=1,status_fail_date=FROM_UNIXTIME(?) WHERE id=42', [$fail]);
			expect(alarmmanager_device_core_commit($host, 3, $write))->toBeTrue();

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(1);
			expect((int) $db->query('SELECT acknowledged FROM plugin_alarmmanager_states')->fetchColumn())->toBe(0);
			$db->exec("UPDATE host SET status=3,status_rec_date=FROM_UNIXTIME($fail-1) WHERE id=42");
			$db->exec('REPLACE INTO plugin_alarmmanager_device_status (device_id,poller_id,epoch,status,fail_epoch,rec_epoch,updated_at)
				SELECT h.id,h.poller_id,g.epoch,h.status,UNIX_TIMESTAMP(h.status_fail_date),UNIX_TIMESTAMP(h.status_rec_date),UTC_TIMESTAMP(6)
				FROM host h JOIN plugin_alarmmanager_device_owners g ON g.device_id=h.id WHERE h.id=42');
			$GLOBALS['alarmmanager_fail_commit'] = true;
			expect(alarmmanager_device_status_check())->toBe(0, 'Failed repair retries even when the comparison snapshot already says UP');
			unset($GLOBALS['alarmmanager_fail_commit']);
			expect(alarmmanager_device_status_check())->toBe(1, 'Confirmed UP repairs the tracked episode despite a stale recovery timestamp');
			expect(alarmmanager_device_status_check())->toBe(0, 'Repair queues recovery only once');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(0, 'Recovery clears the active condition without acknowledgment');
			expect((int) $db->query('SELECT acknowledged FROM plugin_alarmmanager_states')->fetchColumn())->toBe(0, 'No acknowledgment is created or required');
			expect((int) $db->query('SELECT UNIX_TIMESTAMP(status_rec_date) FROM host WHERE id=42')->fetchColumn())->toBe($fail - 1, 'Repair never changes Cacti host data');
			// A missing recovery timestamp also uses the confirmed-UP observation.
			$fail += 20;
			$host['status_fail_date'] = $fail;
			expect(alarmmanager_device_core_commit($host, 3, static fn (): bool => db_execute_prepared('UPDATE host SET status=1,status_fail_date=FROM_UNIXTIME(?) WHERE id=42', [$fail])))->toBeTrue();
			$db->exec('UPDATE host SET status=3,status_fail_date=NULL,status_rec_date=NULL WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1);
			expect(alarmmanager_device_status_check())->toBe(0);
			// Even inconsistent future failure metadata cannot override a confirmed-UP status.
			$fail += 20;
			$host['status_fail_date'] = $fail;
			expect(alarmmanager_device_core_commit($host, 3, static fn (): bool => db_execute_prepared('UPDATE host SET status=1,status_fail_date=FROM_UNIXTIME(?) WHERE id=42', [$fail])))->toBeTrue();
			$db->exec('UPDATE host SET status=3,status_fail_date=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY),status_rec_date=NULL WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1, 'Confirmed-UP host status wins over timestamp ordering');
			expect(alarmmanager_device_status_check())->toBe(0);

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(0);
			// A device moved to another poller must not strand the old local outage.
			$db->exec('UPDATE host SET poller_id=1,status=1,status_fail_date=UTC_TIMESTAMP() WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1);

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(1);
			alarmmanager_acknowledge($db->query('SELECT stream_key FROM plugin_alarmmanager_states')->fetchColumn(), true);
			$db->exec('UPDATE host SET poller_id=3 WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(0, 'Main does not detect new remote-owned outages');
			$db->exec('UPDATE host SET status=2 WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(0, 'Recovering is not UP after reassignment');
			$db->exec('UPDATE host SET status=3,status_rec_date=UTC_TIMESTAMP() WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1, 'Confirmed host UP recovers the old locally raised outage');
			expect(alarmmanager_device_status_check())->toBe(0, 'Reassigned recovery is emitted once');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			expect((int) $db->query('SELECT active FROM plugin_alarmmanager_states')->fetchColumn())->toBe(0);
			expect((int) $db->query('SELECT acknowledged FROM plugin_alarmmanager_states')->fetchColumn())->toBe(1, 'Recovery is independent of prior acknowledgment');
			expect((int) $db->query('SELECT poller_id FROM host WHERE id=42')->fetchColumn())->toBe(3, 'Host ownership stays with the remote poller');
			// Initial down creates an episode, so a later recovery has a matching raise.
			$db->exec("INSERT INTO host (id,poller_id,status,status_fail_date) VALUES (47,1,1,FROM_UNIXTIME($fail))");
			expect(alarmmanager_device_status_check())->toBe(1);
			$db->exec("UPDATE host SET status_fail_date=FROM_UNIXTIME($fail+60) WHERE id=47");
			expect(alarmmanager_device_status_check())->toBe(1, 'New outage timestamp is detected even if final status is still down');
			$db->exec("UPDATE plugin_alarmmanager_device_owners SET owner='thold' WHERE device_id=47");
			$db->exec('UPDATE host SET status=3,status_rec_date=UTC_TIMESTAMP() WHERE id=47');
			expect(alarmmanager_device_status_check())->toBe(0, 'Explicit thold owner retains control');
			$seed = $db->query("SELECT payload FROM plugin_alarmmanager_events WHERE device_id=47 AND transition='raised' ORDER BY id DESC LIMIT 1")->fetchColumn();
			$db->prepare("UPDATE plugin_alarmmanager_device_owners SET owner='core',epoch=2,seed_event=? WHERE device_id=47")->execute([$seed]);
			$db->exec('UPDATE host SET status=1 WHERE id=47');
			expect(alarmmanager_device_status_check())->toBe(0, 'Ownership handoff seed is not resent as a new outage');
			// Failed recovery returns to offline within the same episode.
			$db->exec('UPDATE host SET poller_id=1,status=1,status_fail_date=UTC_TIMESTAMP() WHERE id=42');
			expect(alarmmanager_device_status_check())->toBe(1);
			$episode = $db->query('SELECT episode_id FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1')->fetchColumn();

			foreach ([2, 1, 2, 3] as $status) {
				$db->exec("UPDATE host SET status=$status WHERE id=42");
				expect(alarmmanager_device_status_check())->toBe(1);
				expect(alarmmanager_device_status_check())->toBe(0);
				expect($db->query('SELECT episode_id FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1')->fetchColumn())->toBe($episode, 'Recovering, relapse and online retain the original outage');
			}
		} finally {
			unset($GLOBALS['alarmmanager_fail_commit']);
			$db->exec("DROP DATABASE `$database`");
		}
	});
