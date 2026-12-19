<?php
// SPDX-License-Identifier: GPL-2.0-or-later

function wm_test_operational_logging_test_withDeliveryHarness(?array $job, ?array $eventPayload) {
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => 0;
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = static function ($sql, $params = []) use ($job, $eventPayload) {
			if (str_contains($sql, 'FROM plugin_alarmmanager_deliveries WHERE id')) {
				return $job ? [$job] : [];
			}

			if (str_contains($sql, 'SELECT payload FROM plugin_alarmmanager_events')) {
				return $eventPayload === null ? [] : [['payload' => json_encode($eventPayload)]];
			}

			return [];
		};
	}

function wm_test_operational_logging_test_claim(int $attempts = 1) {
		return ['id'                       => 1, 'event_row_id' => 7, 'lease_token' => 'tok', 'attempts' => $attempts, 'idempotency_key' => 'k',
			'endpoint'                        => ['id' => 5, 'name' => 'Ops SMS', 'type' => 'restapi', 'max_attempts' => 3]];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('successful delivery logs aplain language line', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log']         = [];
		$GLOBALS['alarmmanager_test_log_modules'] = [];
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for core01. Alarm sent to Ops SMS.']);
		expect($GLOBALS['alarmmanager_test_log_modules'])->toBe(['Alarm Manager']);
	});

it('terminal failure logs an error', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(), ['outcome' => 'failure', 'code' => 'http_502']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['ERROR: Alarm delivery failed for core01 to Ops SMS: http_502']);
	});

it('exhausted retries also log an error', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		// attempts already at max_attempts (3): one more retry outcome is terminal.
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 3], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(3), ['outcome' => 'retry', 'code' => 'transport_timeout']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['ERROR: Alarm delivery failed for core01 to Ops SMS: transport_timeout']);
	});

it('aretry that can still be attempted again stays quiet', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(1), ['outcome' => 'retry', 'code' => 'transport_timeout']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe([], 'A transient retry is not yet a failure worth an operator-facing line.');
	});

it('an already handled job logs nothing', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		// No row: another worker (or an expired lease) already finished this delivery.
		wm_test_operational_logging_test_withDeliveryHarness(null, ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeFalse();
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
	});

it('missing device context falls back to readable placeholders', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 1], null);
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for an unknown device. Alarm sent to Ops SMS.']);
	});

it('control characters in device and destination cannot forge log lines', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		$claim                            = wm_test_operational_logging_test_claim();
		$claim['endpoint']['name']        = "Ops SMS\r\nWARNING: forged line";
		wm_test_operational_logging_test_withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => "core01\nINFO: injected"]]);
		expect(alarmmanager_finish_delivery($claim, ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for core01 INFO: injected. Alarm sent to Ops SMS WARNING: forged line.']);
		expect($GLOBALS['alarmmanager_test_log'])->toHaveCount(1);
	});

it('acourtesy log failure never risks the delivery outcome it describes', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => 0;
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = static function ($sql) {
			if (str_contains($sql, 'FROM plugin_alarmmanager_deliveries WHERE id')) {
				return [['id' => 1, 'attempts' => 1]];
			}

			if (str_contains($sql, 'SELECT payload FROM plugin_alarmmanager_events')) {
				throw new RuntimeException('storage_failure');
			}

			return [];
		};
		expect(alarmmanager_finish_delivery(wm_test_operational_logging_test_claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
	});

it('queue waiting count reflects the pending row count', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, "status = 'pending'") ? [['waiting' => 4]] : [];
		expect(alarmmanager_queue_waiting_count())->toBe(4);
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => [];
		expect(alarmmanager_queue_waiting_count())->toBe(0, 'No row at all still reads as zero waiting.');
	});

it('queue pause logs awarning and resume does not', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$before = [$_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null, $GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];

		try {
			$_SESSION['sess_user_id']                     = 9;
			$_SERVER['REQUEST_METHOD']                    = 'POST';
			$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
			$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
			$GLOBALS['alarmmanager_test_csrf_valid']      = true;
			$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
			$GLOBALS['alarmmanager_test_query_handler']   = static fn ($sql) => str_contains($sql, 'plugin_realms') ? [['id' => 1]] : [];
			$GLOBALS['alarmmanager_test_log']             = [];
			alarmmanager_admin_action(['action' => 'queue_pause', 'revision' => 0]);
			alarmmanager_admin_action(['action' => 'queue_resume', 'revision' => 0]);
			expect($GLOBALS['alarmmanager_test_log'])->toBe(['WARNING: Alarm Queue paused by user user9', 'Alarm Queue resumed by user user9']);
		} finally {
			[$_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);
		}
	});

it('queue section markup shows the waiting count', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}

		// Not stubbed globally on this branch: the 'queue' section is otherwise untested.
		if (!function_exists('html_start_box')) {
			function html_start_box(...$args) {
				print '<table>';
			}
			function html_end_box(...$args) {
				print '</table>';
			}
			function html_header(...$args) {
			}
		}
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'COUNT(*) AS waiting') ? [['waiting' => 3, 'oldest' => '2026-10-27 03:00:00']] : [];
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'queue');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		expect($html)->toContain('<div class="alarmmanagerQueueCounter"><strong>3</strong>');
		expect($html)->toContain('waiting messages');
	});
