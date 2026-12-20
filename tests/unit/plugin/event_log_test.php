<?php
// SPDX-License-Identifier: GPL-2.0-or-later

function wm_test_event_log_test_sampleEvent() {
		return ['occurred_at'  => '2026-10-27 03:00:00', 'event_id' => 42, 'source' => 'poller', 'transition' => 'raised', 'severity' => 'critical',
			'episode_id'          => 'ep-1', 'alarm_key' => 'disk', 'resource_id' => 'sda1', 'collector_id' => 1, 'summary' => 'disk /var 92%',
			'device'              => ['id' => 7, 'hostname' => 'core01', 'description' => 'Core switch', 'location' => 'Rack 7']];
	}

function wm_test_event_log_test_withEventLog(array $event_log) {
		return static fn ($sql, $params = []) => str_contains($sql, 'configuration_history')
			? [['definition' => json_encode(['event_log' => $event_log])]] : [];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('record maps fixed fields and fills missing ones with null', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$record = alarmmanager_event_log_record(wm_test_event_log_test_sampleEvent());
		expect($record['occurred_at'])->toBe('2026-10-27 03:00:00');
		expect($record['event_id'])->toBe(42);
		expect($record['transition'])->toBe('raised');
		expect($record['severity'])->toBe('critical');
		expect($record['episode_id'])->toBe('ep-1');
		expect($record['alarm_key'])->toBe('disk');
		expect($record['device'])->toBe(['id' => 7, 'hostname' => 'core01', 'description' => 'Core switch', 'location' => 'Rack 7']);
		expect($record['logged_at'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D');
		expect(alarmmanager_event_log_record([]))->toBe(['logged_at'  => $record['logged_at'], 'occurred_at' => null, 'event_id' => null, 'source' => null, 'transition' => null, 'severity' => null,
			'episode_id'                   => null, 'alarm_key' => null, 'resource_id' => null, 'collector_id' => null, 'summary' => null,
			'device'                       => ['id' => null, 'hostname' => null, 'description' => null, 'location' => null]]);
	});

it('path validation rejects unsafe targets and accepts agood one', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');

		foreach (['relative/events.jsonl', '/nonexistent-am-test-root-xyz/events.jsonl'] as $bad) {
			try {
				alarmmanager_event_log_path_validate($bad);
				$this->fail("Accepted an unsafe path: $bad");
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('invalid_event_log_path');
			}
		}
		$plugin_root = dirname(__DIR__, 3);

		try {
			alarmmanager_event_log_path_validate($plugin_root . '/includes/should-not-be-writable.jsonl');
			$this->fail('Accepted a path inside the plugin directory.');
		} catch (RuntimeException $error) {
			expect($error->getMessage())->toBe('invalid_event_log_path');
		}
		$directory = sys_get_temp_dir() . '/am-eventlog-test-' . bin2hex(random_bytes(8));
		mkdir($directory);

		try {
			$real = $directory . '/real.jsonl';
			file_put_contents($real, '');
			$link = $directory . '/link.jsonl';
			symlink($real, $link);

			try {
				alarmmanager_event_log_path_validate($link);
				$this->fail('Accepted a symlink target.');
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('invalid_event_log_path');
			}

			// A trailing separator makes is_link() follow a symlink-to-file, so it must be rejected.
			$linkdir = $directory . '/linkdir';
			symlink($real, $linkdir);

			foreach ([$linkdir . '/', $directory . '/'] as $trailing) {
				try {
					alarmmanager_event_log_path_validate($trailing);
					$this->fail("Accepted a trailing-separator path: $trailing");
				} catch (RuntimeException $error) {
					expect($error->getMessage())->toBe('invalid_event_log_path');
				}
			}

			// An existing non-regular target (here a directory) would block or corrupt an append.
			mkdir($directory . '/nested');

			try {
				alarmmanager_event_log_path_validate($directory . '/nested');
				$this->fail('Accepted an existing non-regular target.');
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('invalid_event_log_path');
			}

			// The forbidden Cacti root is the running base_path, not the plugin's ancestors.
			$before_base                    = $GLOBALS['config']['base_path'] ?? null;
			$GLOBALS['config']['base_path'] = $directory;

			try {
				alarmmanager_event_log_path_validate($directory . '/inside-web-root.jsonl');
				$this->fail('Accepted a path inside the Cacti base_path.');
			} catch (RuntimeException $error) {
				expect($error->getMessage())->toBe('invalid_event_log_path');
			} finally {
				$GLOBALS['config']['base_path'] = $before_base;
			}
			expect(alarmmanager_event_log_path_validate($directory . '/events.jsonl'))->toBe($directory . '/events.jsonl');
		} finally {
			foreach (glob($directory . '/*') ?: [] as $entry) {
				if (is_dir($entry) && !is_link($entry)) {
					rmdir($entry);
				} else {
					unlink($entry);
				}
			}
			rmdir($directory);
		}
	});

it('disabled writes nothing', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => false, 'target' => 'cacti_log']);
		alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
	});

it('cacti log target writes one tagged json line', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_log_modules']   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'cacti_log']);
		alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'])->toHaveCount(1);
		expect($GLOBALS['alarmmanager_test_log_modules'][0])->toBe('ALARMMANAGER-EVENT');
		$decoded = json_decode($GLOBALS['alarmmanager_test_log'][0], true, 16, JSON_THROW_ON_ERROR);
		expect($decoded['alarm_key'])->toBe('disk');
	});

it('file target appends json lines and rotates past the size limit', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-test-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$path = $directory . '/events.jsonl';

		try {
			$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 1048576]);
			alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
			alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
			$lines = array_filter(explode("\n", (string) file_get_contents($path)));
			expect($lines)->toHaveCount(2);

			foreach ($lines as $line) {
				expect(json_decode($line, true, 16, JSON_THROW_ON_ERROR)['alarm_key'])->toBe('disk');
			}
			expect($path . '.1')->not->toBeFile();

			// A limit smaller than one line forces every write to rotate the previous content out.
			$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 10]);
			alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
			expect($path . '.1')->toBeFile();
			expect(array_filter(explode("\n", (string) file_get_contents($path))))->toHaveCount(1);
		} finally {
			array_map('unlink', glob($directory . '/*'));
			rmdir($directory);
		}
	});

it('write failure is swallowed and never stops alarm processing', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_log_modules']   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => '/nonexistent-am-test-root-xyz/events.jsonl', 'max_bytes' => 1048576]);
		alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
		expect($GLOBALS['alarmmanager_test_log_modules'])->toBe(['Alarm Manager']);
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('Event log write skipped');
	});

it('non string path is swallowed the same way as an unsafe one', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => null, 'max_bytes' => 1048576]);
		alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('event_log_path_unset');
	});

it('existing non regular target is rejected before opening', function () {
		if (!file_exists('/dev/full')) {
			\PHPUnit\Framework\Assert::markTestSkipped('/dev/full is required to exercise a non-regular target.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		// /dev/full is a character device: a valid path that is not a regular file. Opening it
		// for append could block or discard data, so validation must reject it up front rather
		// than letting the writer touch it while holding the event-log lock.
		$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => '/dev/full', 'max_bytes' => 1048576]);
		alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('invalid_event_log_path');
	});

it('short write at the primitive raises write failed', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');

		if (!in_array('amshortwrite', stream_get_wrappers(), true)) {
			stream_wrapper_register('amshortwrite', AlarmManagerShortWriteStream::class);
		}

		// The stream reports one byte short on every write without raising a warning, so the
		// write primitive must detect the partial write and raise event_log_write_failed.
		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('event_log_write_failed');
			alarmmanager_event_log_append('amshortwrite://log', 'one line', 1048576);
		} finally {
			stream_wrapper_unregister('amshortwrite');
		}
	});

it('rotation failure is reported and skips the append', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-rotate-' . bin2hex(random_bytes(8));
		mkdir($directory);

		try {
			$path = $directory . '/events.jsonl';
			file_put_contents($path, str_repeat('x', 4096));
			// An unreplaceable backup (a non-empty directory where path.1 would go) makes rename()
			// fail, so rotation must raise rather than keep appending past the size limit.
			mkdir($path . '.1');
			file_put_contents($path . '.1/blocker', 'x');
			$GLOBALS['alarmmanager_test_log']           = [];
			$GLOBALS['alarmmanager_test_query_handler'] = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 1024]);
			alarmmanager_event_log_write(wm_test_event_log_test_sampleEvent());
			expect($GLOBALS['alarmmanager_test_log'][0])->toContain('event_log_rotate_failed');
			expect(filesize($path))->toBe(4096, 'A failed rotation must not append to the over-limit file.');
		} finally {
			if (is_file($path . '.1/blocker')) {
				unlink($path . '.1/blocker');
			}

			if (is_dir($path . '.1')) {
				rmdir($path . '.1');
			}

			foreach (glob($directory . '/*') ?: [] as $entry) {
				if (is_dir($entry) && !is_link($entry)) {
					rmdir($entry);
				} else {
					unlink($entry);
				}
			}
			rmdir($directory);
		}
	});

it('route event logs every event regardless of disposition or rule match', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/processor.php');
		$GLOBALS['alarmmanager_test_log']             = [];
		$GLOBALS['alarmmanager_test_log_modules']     = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = wm_test_event_log_test_withEventLog(['enabled' => true, 'target' => 'cacti_log']);
		// Archived/historical events return immediately after this call, so this also
		// confirms logging happens independently of rule matching and routing disposition.
		alarmmanager_route_event(['id' => 1, 'mode' => 'historical_only'], wm_test_event_log_test_sampleEvent(), [], 'applied');
		expect($GLOBALS['alarmmanager_test_log_modules'])->toContain('ALARMMANAGER-EVENT');
	});

it('configuration validates event log with file and cacti log targets', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');
		expect(alarmmanager_configuration(['version' => 1])['event_log'])->toBe(['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800], 'Defaults to disabled when omitted.');
		expect(alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'cacti_log']])['event_log'])->toBe(['enabled' => true, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]);
		expect(alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]])['event_log'])->toBe(['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]);

		foreach ([['target' => 'file'], ['target' => 'file', 'path' => 'relative.jsonl'], ['target' => 'file', 'path' => " /var/log/x\n.jsonl"]] as $bad) {
			try {
				alarmmanager_configuration(['version' => 1, 'event_log' => $bad]);
				$this->fail('Accepted an invalid file target: ' . json_encode($bad));
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->toBe('invalid_event_log_path');
			}
		}

		foreach (['not-an-array', ['target' => 'syslog']] as $bad) {
			try {
				alarmmanager_configuration(['version' => 1, 'event_log' => $bad]);
				$this->fail('Accepted invalid event_log shape: ' . json_encode($bad));
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->toBe('invalid_event_log');
			}
		}
		$this->expectException(InvalidArgumentException::class);
		alarmmanager_configuration(['version' => 1, 'event_log' => ['max_bytes' => 999]]);
	});

it('configuration event log survives ajson round trip', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');
		$configured = alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 2097152]]);
		$stored     = json_decode(json_encode($configured, JSON_THROW_ON_ERROR), true);
		expect(alarmmanager_configuration($stored)['event_log'])->toBe($configured['event_log']);
	});

it('admin action saves event log settings into configuration history', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$before = [$_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null, $GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];

		try {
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
					return [['definition' => json_encode(['version' => 1, 'endpoints' => [], 'rules' => []])]];
				}

				return [];
			};
			expect(alarmmanager_admin_action(['action' => 'event_log_save', 'revision' => 1,
				'event_log_enabled'                                                          => 'yes', 'event_log_target' => 'file', 'event_log_path' => '/var/log/alarmmanager/events.jsonl', 'event_log_max_mb' => '25']))->toBe('Configuration saved.');
			$history = array_values(array_filter($writes, static fn ($write): bool => str_contains($write[0], 'configuration_history')));
			expect($history)->not->toBeEmpty();
			$saved = json_decode(end($history)[1][1], true, 16, JSON_THROW_ON_ERROR);
			expect($saved['event_log'])->toBe(['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 26214400]);
		} finally {
			[$_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);
		}
	});

it('configuration page has an event log form with the file only fields grouped', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => [],
				'event_log'                                                              => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]]], 'configuration');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$document = new DOMDocument();
		$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new DOMXPath($document);
		expect($xpath->query('//form[input[@name="action" and @value="event_log_save"]]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//input[@name="event_log_enabled" and @checked]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//select[@name="event_log_target"]/option[@value="file" and @selected]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//*[@data-event-log-targets="file"]//input[@name="event_log_path" and @value="/var/log/alarmmanager/events.jsonl"]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//*[@data-event-log-targets="file"]//input[@name="event_log_max_mb" and @value="10"]')->length)->toBe(1);
	});

/** Test double: a writable stream that always reports one byte short, with no warning. */
final class AlarmManagerShortWriteStream {
	/** @var resource */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		return true;
	}

	public function stream_write(string $data): int {
		return max(0, strlen($data) - 1);
	}

	public function stream_lock(int $operation): bool {
		return true;
	}

	public function stream_eof(): bool {
		return true;
	}

	public function stream_close(): void {
	}

	/** @return array<int|string, int> */
	public function url_stat(string $path, int $flags): array {
		return ['mode' => 0100644, 'size' => 0];
	}
}
