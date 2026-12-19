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

function wm_test_device_replication_test_loadDoubles() {
		require_once __DIR__ . '/../../helpers/ProducersDoubles.php';
	}

function wm_test_device_replication_test_loadDeviceBridge() {
		wm_test_device_replication_test_loadDoubles();

		if (!function_exists('AlarmManagerReplication\alarmmanager_device_bridge_replicate_hosts')) {
			eval(alarmmanager_test_producer_namespaced_code(dirname(__DIR__, 3) . '/integrations/device_bridge.php', 'AlarmManagerReplication'));
		}
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('replication and ownership caching', function () {
		wm_test_device_replication_test_loadDeviceBridge();
		$saved_config                              = $GLOBALS['config'];
		$GLOBALS['config']                         = ['poller_id' => 2];
		$GLOBALS['alarmmanager_test_queries']      = [];
		$GLOBALS['alarmmanager_test_replications'] = [];
		$GLOBALS['alarmmanager_test_peers']        = [['poller_id' => 2]];
		$data                                      = [['id' => 42], ['id' => 43]];

		try {
			expect(\AlarmManagerReplication\alarmmanager_device_bridge_replicate_hosts('fixture', $data, 2))->toBeTrue();
			expect($GLOBALS['alarmmanager_test_replications'][0][2])->toBe(false, 'no host truncation');

			foreach (['status', 'status_event_count', 'status_fail_date', 'status_rec_date', 'failed_polls', 'availability'] as $field) {
				expect(in_array($field, $GLOBALS['alarmmanager_test_replications'][0][3], true))->toBeTrue();
			}

			expect((bool) array_filter($GLOBALS['alarmmanager_test_queries'], fn ($q) => str_contains($q, "SET h.deleted = 'on'")))->toBeTrue();
			$GLOBALS['alarmmanager_test_peers'] = [];
			expect(\AlarmManagerReplication\alarmmanager_device_bridge_replicate_hosts('fixture', $data, 3))->toBeFalse();
			$before = count($GLOBALS['alarmmanager_test_queries']);
			expect(\AlarmManagerReplication\alarmmanager_device_bridge_poll_allowed(42))->toBeTrue();
			$first = count($GLOBALS['alarmmanager_test_queries']);
			expect(\AlarmManagerReplication\alarmmanager_device_bridge_poll_allowed(42) && count($GLOBALS['alarmmanager_test_queries']) === $first)->toBeTrue();
			expect($first)->toBe($before + 1, 'one bounded ownership cache query');
			$GLOBALS['config']['poller_id'] = 3;
			expect(\AlarmManagerReplication\alarmmanager_device_bridge_poll_allowed(42))->toBeFalse();
		} finally {
			$GLOBALS['config'] = $saved_config;
		}
	});
