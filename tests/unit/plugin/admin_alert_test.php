<?php
// SPDX-License-Identifier: GPL-2.0-or-later

function wm_test_admin_alert_test_alert() {
		return ['contract_version' => 1, 'status' => 'unhandled', 'event_id' => 'admin-test-1',
			'occurred_at'             => '2026-10-25T12:00:00Z', 'collector_id' => 3,
			'subject'                 => 'Cacti System Warning', 'message' => 'Poller output not empty'];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('submission ownership fallback and recursion', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_alert.php');
		$config                         = $GLOBALS['config'];
		$GLOBALS['config']['poller_id'] = 3;
		$alert                          = wm_test_admin_alert_test_alert();
		$events                         = [];

		$GLOBALS['alarmmanager_test_query_handler'] = function ($sql, $params) {
			expect($sql)->toBe('SELECT name FROM poller WHERE id = ?');
			expect($params)->toBe([3]);

			return [['name' => 'Main Poller']];
		};

		try {
			foreach (['accepted', 'already_accepted', 'unhandled', 'failed', 'throw', 'invalid'] as $reply) {
				$GLOBALS['alarmmanager_test_hook_handler'] = function ($hook, $envelope) use ($reply, $alert, &$events) {
					expect($hook)->toBe('alarmmanager_submit');
					expect($envelope['contract_version'])->toBe(1);
					expect($envelope['status'])->toBe('unhandled');
					expect(alarmmanager_admin_alert($alert))->toBe($alert, 'Recursive notifications must fall back.');
					$events[] = $envelope['event'];

					if ($reply === 'throw') {
						throw new RuntimeException('storage unavailable');
					}

					return $reply === 'invalid' ? null : ['status' => $reply];
				};
				$expected = array_replace($alert, ['status' => in_array($reply, ['accepted', 'already_accepted'], true) ? $reply : 'unhandled']);
				expect(alarmmanager_admin_alert($alert))->toBe($expected);
			}
			expect($events)->toHaveCount(6);
			expect(array_unique(array_map('serialize', $events)))->toHaveCount(1);
			$event = $events[0];
			expect($event['source'])->toBe('cacti');
			expect($event['source_instance'])->toBe('poller:3');
			expect($event['resource_id'])->toBe('poller:3');
			expect($event['alarm_key'])->toBe('admin_alert:' . $alert['event_id']);
			expect($event['transition'])->toBe('occurrence');
			expect($event['severity'])->toBe('warning');
			expect($event['collector_id'])->toBe(3);
			expect($event['device']['id'])->toBeNull();
			expect($event['device']['hostname'])->toBe(gethostname());
			expect($event['device']['description'])->toBe('Main Poller');
			expect($event['device']['collector_name'])->toBe('Main Poller');
			expect($event['device']['location'])->toBe('');
			expect($event['device']['contact'])->toBe('');
			expect($event['summary'])->toBe($alert['subject']);
			expect($event['details'])->toBe($alert['message']);
			expect($event['event_id'])->toBe($alert['event_id']);
			expect($event['episode_id'])->toBe($alert['event_id']);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

it('independent occurrences are delivered and retries stay stale', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_alert.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/lifecycle.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$states                                    = [];
		$dispositions                              = [];
		$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $envelope) use (&$states, &$dispositions) {
			$event                           = $envelope['event'];
			$key                             = alarmmanager_stream_key($event, 'centralized');
			[$states[$key], $dispositions[]] = alarmmanager_transition($states[$key] ?? ['last_sequence' => 0], $event);

			return ['status' => 'accepted'];
		};

		try {
			$first  = wm_test_admin_alert_test_alert();
			$second = array_replace($first, ['event_id' => 'admin-test-2']);
			expect(alarmmanager_admin_alert($first)['status'])->toBe('accepted');
			expect(alarmmanager_admin_alert($second)['status'])->toBe('accepted');
			expect(alarmmanager_admin_alert($first)['status'])->toBe('accepted');
			expect($dispositions)->toBe(['occurrence', 'occurrence', 'stale']);
			expect($states)->toHaveCount(2);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

it('collector name falls back without inventing device identity', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_alert.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$event                                     = null;
		$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $envelope) use (&$event) {
			$event = $envelope['event'];

			return ['status' => 'accepted'];
		};

		try {
			expect(alarmmanager_admin_alert(wm_test_admin_alert_test_alert())['status'])->toBe('accepted');
			expect($event['device']['description'])->toBe('Poller #3');
			expect($event['device']['collector_name'])->toBe('Poller #3');
			expect($event['device']['id'])->toBeNull();
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

it('invalid and already handled alerts do not submit', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_alert.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$GLOBALS['alarmmanager_test_hook_handler'] = function () {
			$this->fail('Invalid or already handled input must not reach ingestion.');
		};

		try {
			foreach (['collector_id' => 1, 'subject' => str_repeat('x', 513), 'message' => [],
				'occurred_at'           => 'invalid', 'event_id' => '', 'contract_version' => 2, 'status' => 'accepted'] as $key => $value) {
				$bad = array_replace(wm_test_admin_alert_test_alert(), [$key => $value]);
				expect(alarmmanager_admin_alert($bad))->toBe($bad);
			}
			expect(alarmmanager_admin_alert(null))->toBeNull();
			expect(alarmmanager_admin_alert([]))->toBe([]);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});
