<?php
// SPDX-License-Identifier: GPL-2.0-or-later

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('failures remain inside the hook and requeue after cacti finishes', function () {
		$bootstrap   = var_export(dirname(__DIR__, 2) . '/bootstrap-unit.php', true);
		$replication = var_export(dirname(__DIR__, 3) . '/includes/replication.php', true);

		foreach (['remote_read', 'invalid_connection', 'retry_write'] as $scenario) {
			$script = '<?php $scenario = ' . var_export($scenario, true) . '; require ' . $bootstrap . '; require ' . $replication . ';' . <<<'CODE'
			function db_fetch_cell_prepared($sql, $params = [], $column = '', $log = true, $connection = null) {
				throw new RuntimeException('PASSWORD_MUST_NOT_BE_LOGGED');
			}
			function db_execute_prepared($sql, $params = [], $log = true, $connection = null) {
				if ($GLOBALS['scenario'] === 'retry_write') { throw new RuntimeException('PASSWORD_MUST_NOT_BE_LOGGED'); }
				$GLOBALS['retry'] = [$sql, $params];
				return true;
			}
			$config['poller_id'] = 1;
			$data = ['class' => 'all', 'remote_poller_id' => 3, 'rcnn_id' => $scenario === 'invalid_connection' ? null : (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor()];
			$returned = alarmmanager_replicate_out($data) === $data;
			// Simulate poller_replicate.php clearing its flag after the hook returns.
			$GLOBALS['retry'] = null;
			register_shutdown_function(static function () use ($returned): void {
				echo json_encode(['returned' => $returned, 'retry' => $GLOBALS['retry'], 'logs' => $GLOBALS['alarmmanager_test_log']]);
			});
			CODE;
			$process = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			expect($process)->toBeResource();
			fwrite($pipes[0], $script);
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			$error  = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			expect(proc_close($process))->toBe(0, $error);
			expect($error)->toBe('');
			$result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
			expect($result['returned'])->toBeTrue();
			expect($result['logs'][0])->toContain('configuration replication failed for collector 3');
			expect($output)->not->toContain('PASSWORD_MUST_NOT_BE_LOGGED');

			if ($scenario === 'retry_write') {
				expect($result['retry'])->toBeNull();
				expect($result['logs'][1])->toContain('retry could not be queued');
			} else {
				expect($result['retry'])->toBe(["UPDATE poller SET requires_sync = 'on' WHERE id = ? AND disabled = ''", [3]]);
			}
		}
	});
