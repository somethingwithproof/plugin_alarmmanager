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


function wm_test_runtime_test_am_fixture(string $id, int $seq = 1, string $kind = 'raised', string $episode = 'outage-1', string $key = 'device:42') {
		$event                 = json_decode(file_get_contents(__DIR__ . '/../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$event['event_id']     = $id;
		$event['collector_id'] = 2;
		$event['sequence']     = $seq;
		$event['transition']   = $kind;
		$event['episode_id']   = $episode;
		$event['alarm_key']    = $key;

		return ['contract_version' => 1, 'status' => 'unhandled', 'event' => $event];
	}

function wm_test_runtime_test_am_submit(array $envelope) {
		$response = alarmmanager_submit($envelope);

		if ($response['status'] !== 'accepted') {
			throw new RuntimeException('Fixture ingestion failed: ' . ($response['error'] ?? $response['status']));
		}

		return $response['event_row_id'];
	}

function wm_test_runtime_test_am_process_all() {
		$count = 0;

		while ($claim = alarmmanager_claim_processing()) {
			if (!alarmmanager_process_job($claim)) {
				throw new RuntimeException('Processing ownership lost.');
			}

			if (++$count > 10000) {
				throw new RuntimeException('Unbounded processing test.');
			}
		}

		return $count;
	}

function wm_test_runtime_test_am_routes(array $policy = [], bool $overlap = false, bool $stop = false) {
		$routes                       = json_decode(file_get_contents(__DIR__ . '/../fixtures/routing.json'), true, 32, JSON_THROW_ON_ERROR);
		$routes['rules'][0]['policy'] = $policy;
		$routes['rules'][0]['stop']   = $stop;

		foreach ($routes['endpoints'] as &$endpoint) {
			$endpoint['max_concurrency'] = 1;
			$endpoint['timeout_seconds'] = 1;
		} unset($endpoint);

		if ($overlap) {
			$routes['rules'][] = ['id' => 2, 'name' => 'Overlap', 'endpoints' => [1, 2], 'priority' => 200, 'policy' => $policy];
		}
		alarmmanager_apply_configuration($routes);
	}

function wm_test_runtime_test_am_reset() {
		alarmmanager_transaction(function (): void {
			foreach (['attempts', 'deliveries', 'decisions', 'notification_state', 'episodes', 'states', 'failed_jobs', 'workers', 'jobs', 'events'] as $table) {
				alarmmanager_db_write('DELETE FROM plugin_alarmmanager_' . $table);
			}
			alarmmanager_db_write("UPDATE plugin_alarmmanager_endpoints SET last_claim_at = '1970-01-01', next_start_at = '1970-01-01'");
		});
	}

function wm_test_runtime_test_am_count(string $table) {
		return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_' . $table);
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('runtime lifecycle queue fencing and shutdown', function () {
		AlarmManagerTestCase::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			\PHPUnit\Framework\Assert::markTestSkipped('Dedicated test-server DSN and create opt-in required.');
		}

		if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !defined('SIGKILL') || !defined('SIGTERM')) {
			\PHPUnit\Framework\Assert::markTestSkipped('pcntl and posix are required for the worker lifecycle fixtures.');
		}

		AlarmManagerTestCase::alarmmanager_test_load('setup.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/ingestion.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/workers.php');
		$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$database                        = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$GLOBALS['alarmmanager_test_db']->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
		$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
		$GLOBALS['config'] = ['poller_id' => 2];

		try {
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT NOT NULL, name VARCHAR(255) NOT NULL, value TEXT, PRIMARY KEY (user_id, name)) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY, version VARCHAR(32), status INT) ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager', '0.2.0', 1)");
			expect(plugin_alarmmanager_install() && plugin_alarmmanager_upgrade())->toBeTrue();
			expect(alarmmanager_schema_ready())->toBeTrue();
			wm_test_runtime_test_am_routes([], true);
			$raise = wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('raise'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(2, 'REST API/webhook fan-out failed.');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_decisions AS d INNER JOIN plugin_alarmmanager_configuration_history AS h ON h.revision = d.config_revision'))->toBe(4, 'Routing decisions lost their configuration snapshot.');
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'duplicate_route'"))->toBe(2, 'Overlap was not recorded.');
			expect((int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states'))->toBe(1, 'Raise did not activate condition.');
			expect(wm_test_runtime_test_am_process_all() === 0 && wm_test_runtime_test_am_count('deliveries') === 2)->toBeTrue();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('recover', 2, 'recovered'));
			wm_test_runtime_test_am_process_all();
			expect((int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states'))->toBe(0, 'Recovery did not clear condition.');
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('new-raise', 3, 'raised', 'outage-2'));
			wm_test_runtime_test_am_process_all();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('wrong-recover', 4, 'recovered', 'outage-1'));
			wm_test_runtime_test_am_process_all();
			expect((int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states'))->toBe(1, 'Old recovery closed new episode.');
			expect((int) db_fetch_cell_prepared('SELECT last_sequence FROM plugin_alarmmanager_states'))->toBe(3, 'Wrong episode advanced current sequence.');
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('stale', 2, 'updated', 'outage-2'));
			wm_test_runtime_test_am_process_all();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'stale'"))->toBe(1, 'Stale event was not rejected.');
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('closed-reopen', 5, 'raised', 'outage-1'));
			wm_test_runtime_test_am_process_all();
			expect(db_fetch_cell_prepared('SELECT episode_id FROM plugin_alarmmanager_states'))->toBe('outage-2', 'Closed episode reopened.');
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(6, 'Ignored/stale events created delivery jobs.');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('occurrence', 1, 'occurrence'));
			wm_test_runtime_test_am_process_all();
			expect((int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states') === 0 && wm_test_runtime_test_am_count('episodes') === 0)->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes([], true, true);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('stop'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('decisions'))->toBe(2, 'Stop rule continued processing.');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes(['match' => ['sources' => ['other']]]);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('no-match'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 0 && db_fetch_cell_prepared('SELECT reason FROM plugin_alarmmanager_decisions') === 'no_route')->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes(['maintenance_schedule' => ['timezone' => 'UTC', 'days' => [2], 'start' => '00:00', 'end' => '00:00']]);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('maintenance'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 0 && (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'maintenance'") === 2)->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			$suppressed                                            = wm_test_runtime_test_am_fixture('source-suppressed');
			$suppressed['event']['context']['source_suppressed']   = true;
			wm_test_runtime_test_am_submit($suppressed);
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 0 && (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'source_suppressed'") === 2)->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			$sample = wm_test_runtime_test_am_fixture('ack-raise');
			wm_test_runtime_test_am_submit($sample);
			wm_test_runtime_test_am_process_all();
			$stream = alarmmanager_stream_key($sample['event'], 'centralized');
			alarmmanager_acknowledge($stream, true);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('ack-reminder', 2, 'reminder'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 2 && (int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states') === 1)->toBeTrue();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('ack-recovery', 3, 'recovered'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(4, 'Acknowledgment silently suppressed recovery.');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes(['cooldown_seconds' => 10]);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('cool-raise'));
			wm_test_runtime_test_am_process_all();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('cool-reminder', 2, 'reminder'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(2, 'Cooldown failed.');
			alarmmanager_db_write('UPDATE plugin_alarmmanager_notification_state SET queued_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 10 SECOND)');
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('cool-boundary', 3, 'reminder'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(4, 'Cooldown boundary was not inclusive.');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes(['duplicate_seconds' => 60]);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('dup-one', 1, 'occurrence'));
			wm_test_runtime_test_am_process_all();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('dup-two', 2, 'occurrence'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 2 && (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'duplicate'") === 2)->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			$archived = wm_test_runtime_test_am_fixture('archived-observation');
			alarmmanager_transaction(fn () => alarmmanager_persist_event(alarmmanager_validate_event($archived['event']), 'observe', 2));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries'))->toBe(0, 'Archived observations must never dispatch after upgrade.');
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'historical_only'"))->toBe(1);
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('local-delivery'));
			wm_test_runtime_test_am_process_all();
			expect(wm_test_runtime_test_am_count('deliveries') === 2 && wm_test_runtime_test_am_count('states') === 2)->toBeTrue();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('out-of-order-recovery', 2, 'recovered'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('out-of-order-raise', 1));
			$claim = alarmmanager_claim_processing();
			expect((int) db_fetch_cell_prepared('SELECT sequence FROM plugin_alarmmanager_events WHERE id = ?', [$claim['event_row_id']]))->toBe(1, 'Processing violated stream sequence.');
			alarmmanager_process_job($claim);
			wm_test_runtime_test_am_process_all();
			expect((int) db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states'))->toBe(0, 'Out-of-order arrival produced wrong final state.');

			// A bounded transaction retry must not duplicate partially applied decisions.
			$revision                                        = (int) db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema WHERE id = 1');
			$sql                                             = 'UPDATE plugin_alarmmanager_schema SET config_revision = config_revision + 1 WHERE id = 1';
			$GLOBALS['alarmmanager_test_failure_plan'][$sql] = [1213];
			alarmmanager_transaction(function () use ($sql): void {
				alarmmanager_decision(999999, 999999, 0, 'contention_fixture');
				alarmmanager_db_write($sql);
			});
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_decisions WHERE reason = 'contention_fixture'"))->toBe(1, 'Transaction retry duplicated decisions.');
			expect((int) db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema WHERE id = 1'))->toBe($revision + 1, 'Transaction retry duplicated revision update.');

			// Independent retries and per-destination raise/recovery order.
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('delivery-raise'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('delivery-recover', 2, 'recovered'));
			wm_test_runtime_test_am_process_all();
			$first = alarmmanager_claim_delivery(['restapi', 'webhook']);
			expect((int) $first['endpoint']['id'])->toBe(1, 'Unexpected first destination.');
			alarmmanager_finish_delivery($first, ['outcome' => 'retry', 'code' => 'fixture_down', 'retry_after' => 30]);
			$healthy = alarmmanager_claim_delivery(['restapi', 'webhook']);
			expect((int) $healthy['endpoint']['id'])->toBe(2, 'Failed destination monopolized capacity.');
			alarmmanager_finish_delivery($healthy, ['outcome' => 'success', 'code' => 'ok']);
			$healthy_recover = alarmmanager_claim_delivery(['restapi', 'webhook']);
			expect((int) $healthy_recover['endpoint']['id'])->toBe(2, 'Recovery bypassed retrying raise on same endpoint.');
			alarmmanager_finish_delivery($healthy_recover, ['outcome' => 'success', 'code' => 'ok']);
			expect(alarmmanager_claim_delivery(['restapi', 'webhook']))->toBeNull();
			alarmmanager_db_write('UPDATE plugin_alarmmanager_deliveries SET available_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id = ?', [$first['id']]);
			$retry = alarmmanager_claim_delivery(['restapi', 'webhook']);
			expect($retry['id'] === $first['id'] && $retry['idempotency_key'] === $first['idempotency_key'] && $retry['lease_token'] !== $first['lease_token'])->toBeTrue();
			expect(alarmmanager_finish_delivery($first, ['outcome' => 'success', 'code' => 'ok']))->toBeFalse();
			alarmmanager_finish_delivery($retry, ['outcome' => 'success', 'code' => 'ok']);
			$recover = alarmmanager_claim_delivery(['restapi']);
			alarmmanager_finish_delivery($recover, ['outcome' => 'success', 'code' => 'ok']);
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE status = 'completed'") === 4 && wm_test_runtime_test_am_count('attempts') === 5)->toBeTrue();

			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('capacity-1', 1, 'raised', 'outage-1', 'device:1'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('capacity-2', 1, 'raised', 'outage-1', 'device:2'));
			wm_test_runtime_test_am_process_all();
			$one = alarmmanager_claim_delivery(['restapi']);
			expect($one !== null && alarmmanager_claim_delivery(['restapi']) === null)->toBeTrue();
			alarmmanager_db_write('UPDATE plugin_alarmmanager_deliveries SET lease_until = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id = ?', [$one['id']]);
			expect(alarmmanager_reclaim('delivery'))->toBe(1, 'Delivery lease recovery failed.');
			expect(alarmmanager_finish_delivery($one, ['outcome' => 'success', 'code' => 'ok']))->toBeFalse();
			expect(db_fetch_cell_prepared('SELECT outcome FROM plugin_alarmmanager_attempts'))->toBe('abandoned', 'Expired attempt not recorded.');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET max_concurrency = 2, min_interval_ms = 10000 WHERE id = 1');
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('rate-1', 1, 'raised', 'outage-1', 'device:1'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('rate-2', 1, 'raised', 'outage-1', 'device:2'));
			wm_test_runtime_test_am_process_all();
			$rate_first = alarmmanager_claim_delivery(['restapi']);
			expect($rate_first !== null && alarmmanager_claim_delivery(['restapi']) === null)->toBeTrue();
			alarmmanager_db_write("UPDATE plugin_alarmmanager_endpoints SET next_start_at = '1970-01-01' WHERE id = 1");
			expect(alarmmanager_claim_delivery(['restapi']))->not->toBeNull();

			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('terminal'));
			wm_test_runtime_test_am_process_all();
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET max_attempts = 1 WHERE id = 1');
			$terminal = alarmmanager_claim_delivery(['restapi']);
			alarmmanager_finish_delivery($terminal, ['outcome' => 'retry', 'code' => 'fixture_failure']);
			expect(db_fetch_cell_prepared('SELECT status FROM plugin_alarmmanager_deliveries WHERE id = ?', [$terminal['id']]) === 'failed' && wm_test_runtime_test_am_count('failed_jobs') === 1)->toBeTrue();
			expect(alarmmanager_claim_delivery([]))->toBeNull();

			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			$aged                          = wm_test_runtime_test_am_fixture('aged-low', 1, 'raised', 'outage-1', 'device:1');
			$aged['event']['severity']     = 'info';
			$aged_id                       = wm_test_runtime_test_am_submit($aged);
			$critical                      = wm_test_runtime_test_am_fixture('new-critical', 1, 'raised', 'outage-1', 'device:2');
			$critical['event']['severity'] = 'critical';
			wm_test_runtime_test_am_submit($critical);
			alarmmanager_db_write('UPDATE plugin_alarmmanager_jobs SET created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 120 SECOND) WHERE event_row_id = ?', [$aged_id]);
			$aged_claim = alarmmanager_claim_processing();
			expect($aged_claim['event_row_id'])->toBe($aged_id, 'Aging did not prevent low-priority starvation.');
			alarmmanager_process_job($aged_claim);
			wm_test_runtime_test_am_process_all();
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			$broken_id = wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('failed-predecessor'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('blocked-recovery', 2, 'recovered'));
			alarmmanager_db_write('UPDATE plugin_alarmmanager_jobs SET attempts = 4 WHERE event_row_id = ?', [$broken_id]);
			$broken = alarmmanager_claim_processing();
			alarmmanager_fail_processing($broken, 'fixture_failure');
			expect(alarmmanager_claim_processing())->toBeNull();
			$other     = wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('unrelated-stream', 1, 'raised', 'outage-1', 'device:99'));
			$unrelated = alarmmanager_claim_processing();
			expect($unrelated['event_row_id'] === $other && alarmmanager_process_job($unrelated))->toBeTrue();
			expect(alarmmanager_metrics()['processing_blocked_by_failed_predecessor'])->toBe(1, 'Blocked processing health metric missing.');
			// Competing database connections must share the same endpoint semaphore.
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();

			for ($i = 0; $i < 4; $i++) {
				wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('parallel-cap-' . $i, 1, 'raised', 'outage-1', 'device:' . $i));
			} wm_test_runtime_test_am_process_all();
			$prefix                          = sys_get_temp_dir() . '/alarmmanager-cap-' . bin2hex(random_bytes(6));
			$GLOBALS['alarmmanager_test_db'] = null;
			$children                        = [];

			for ($i = 0; $i < 4; $i++) {
				$child = pcntl_fork();

				if ($child < 0) {
					throw new RuntimeException('capacity_fork_failure');
				}

				if ($child === 0) {
					$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
					$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
					file_put_contents($prefix . '-' . $i, json_encode(alarmmanager_claim_delivery(['restapi']), JSON_THROW_ON_ERROR));
					exit(0);
				}
				$children[$i] = $child;
			}
			$claimed = 0;

			foreach ($children as $i => $child) {
				pcntl_waitpid($child, $status);

				if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
					throw new RuntimeException('capacity_child_failure');
				}
				$claimed += json_decode(file_get_contents($prefix . '-' . $i), true, 16, JSON_THROW_ON_ERROR) !== null ? 1 : 0;
				unlink($prefix . '-' . $i);
			}
			$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
			expect($claimed === 1 && (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE endpoint_id = 1 AND status = 'leased'") === 1)->toBeTrue();

			// Kill a real process after claiming; connections are opened after fork.
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('killed-worker'));
			$claim_file                      = sys_get_temp_dir() . '/alarmmanager-claim-' . bin2hex(random_bytes(6));
			$GLOBALS['alarmmanager_test_db'] = null;
			$victim                          = pcntl_fork();

			if ($victim === 0) {
				$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
				$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
				file_put_contents($claim_file, json_encode(alarmmanager_claim_processing(2), JSON_THROW_ON_ERROR));
				sleep(30);
				exit(0);
			}

			if ($victim < 0) {
				throw new RuntimeException('Fork failed.');
			}

			for ($i = 0; $i < 100 && !file_exists($claim_file); $i++) {
				usleep(10000);
			}
			$old = json_decode(file_get_contents($claim_file), true, 16, JSON_THROW_ON_ERROR);
			posix_kill($victim, SIGKILL);
			pcntl_waitpid($victim, $status);
			$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
			expect(pcntl_wifsignaled($status))->toBeTrue();
			alarmmanager_db_write('UPDATE plugin_alarmmanager_jobs SET lease_until = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id = ?', [$old['id']]);
			expect(alarmmanager_reclaim('processing'))->toBe(1, 'Killed processing job not reclaimed.');
			$new = alarmmanager_claim_processing();
			expect($new['lease_token'] !== $old['lease_token'] && !alarmmanager_process_job($old))->toBeTrue();
			expect(alarmmanager_process_job($new) && wm_test_runtime_test_am_count('deliveries') === 2)->toBeTrue();
			unlink($claim_file);

			// Registered fixture transport: timeout and redacted attempt result.
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('slow'));
			wm_test_runtime_test_am_process_all();
			$GLOBALS['alarmmanager_transport_handlers'] = ['restapi' => static function (): array {
				sleep(5);

				return ['outcome' => 'success', 'code' => 'ok'];
			}];
			$slow    = alarmmanager_claim_delivery(['restapi']);
			$started = microtime(true);
			alarmmanager_run_delivery($slow);
			expect(microtime(true) - $started < 2.5 && db_fetch_cell_prepared('SELECT code FROM plugin_alarmmanager_attempts') === 'transport_timeout')->toBeTrue();
			$fast = alarmmanager_claim_delivery(['webhook']);
			expect($fast)->not->toBeNull();
			alarmmanager_finish_delivery($fast, ['outcome' => 'success', 'code' => 'ok']);
			$GLOBALS['alarmmanager_transport_handlers'] = [];
			$metrics                                    = alarmmanager_metrics();
			expect(isset($metrics['queues']['processing'], $metrics['queues']['delivery']) && !$metrics['blocked_destination_types'])->toBeTrue();
			alarmmanager_db_write('UPDATE plugin_config SET status = 4');
			expect(alarmmanager_claim_processing() === null && alarmmanager_claim_delivery(['webhook']) === null)->toBeTrue();
			alarmmanager_db_write('UPDATE plugin_config SET status = 1');
			wm_test_runtime_test_am_reset();
			wm_test_runtime_test_am_routes();
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('shutdown-one', 1, 'raised', 'outage-1', 'device:1'));
			wm_test_runtime_test_am_submit(wm_test_runtime_test_am_fixture('shutdown-two', 1, 'raised', 'outage-1', 'device:2'));
			wm_test_runtime_test_am_process_all();
			$GLOBALS['alarmmanager_test_db'] = null;
			$child                           = pcntl_fork();

			if ($child === 0) {
				$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
				$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
				$stop = false;
				pcntl_async_signals(true);
				pcntl_signal(SIGTERM, function () use (&$stop): void { $stop = true; });
				$GLOBALS['alarmmanager_transport_handlers'] = ['restapi' => static function (): array {
					$end = microtime(true) + 0.5;

					while (microtime(true) < $end) {
						usleep(10000);
					}

					return ['outcome' => 'success', 'code' => 'fixture_ok'];
				}];
				alarmmanager_worker_loop('delivery', ['once' => false, 'max_jobs' => 100, 'max_seconds' => 5, 'lease_seconds' => 180, 'idle_ms' => 20], static function () use (&$stop): bool { return $stop; });
				exit(0);
			}

			if ($child < 0) {
				throw new RuntimeException('shutdown_fork_failure');
			}
			$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");

			for ($i = 0; $i < 100; $i++) {
				if ((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_workers WHERE status = 'busy'") > 0) {
					break;
				}
				usleep(10000);
			}
			posix_kill($child, SIGTERM);
			pcntl_waitpid($child, $status);
			expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE status = 'completed'"))->toBe(1, 'Shutdown did not finish exactly the in-flight job.');
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_workers WHERE status = 'stopped'"))->toBe(1, 'Worker stopped heartbeat missing.');
			expect(wm_test_runtime_test_am_count('attempts'))->toBe(1, 'Shutdown claimed another job.');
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
