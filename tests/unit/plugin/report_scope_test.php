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

if (!defined('wm_test_report_scope_test_MARKER')) {
	define('wm_test_report_scope_test_MARKER', '/*VIEWER_SCOPE*/');
}

function wm_test_report_scope_test_unionQuery(string $kind, array $scope, array $input) {
		$captured                                   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use (&$captured): array {
			$captured[] = [$sql, $params];

			return [];
		};

		try {
			alarmmanager_report_list($kind, $scope, alarmmanager_report_filters(['tab' => $kind] + $input));
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}
		$union = array_values(array_filter($captured, static fn (array $call): bool => str_contains($call[0], 'UNION ALL')));
		expect($union)->toHaveCount(1);

		return $union[0];
	}

function wm_test_report_scope_test_viewer() {
		return ['admin' => false, 'device_sql' => 'e.device_id IS NOT NULL AND EXISTS (SELECT 1 FROM host AS h WHERE h.id = e.device_id AND h.id IN (5) ' . wm_test_report_scope_test_MARKER . ')'];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('mirrored collector rows honour the viewer scope', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');

		foreach (['events', 'conditions'] as $kind) {
			[$sql, $params]   = wm_test_report_scope_test_unionQuery($kind, wm_test_report_scope_test_viewer(), ['severity' => 'critical', 'device_id' => 5, 'source' => 'thold']);
			[$local, $mirror] = explode(' UNION ALL ', $sql, 2);

			expect(substr_count($local, wm_test_report_scope_test_MARKER))->toBe(1, "Local $kind rows are scoped.");
			expect(substr_count($mirror, wm_test_report_scope_test_MARKER))->toBe(1, "Mirrored collector $kind rows are scoped by the same device policy.");

			foreach (['e.device_id = ?', 'e.severity = ?', 'e.source = ?'] as $predicate) {
				expect($mirror)->toContain($predicate);
			}
			expect(count($params))->toBe(substr_count($sql, '?'), "Every $kind placeholder is bound exactly once.");
		}
	});

it('acknowledged filter applies to mirrored conditions', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');

		foreach (['1' => 1, '0' => 0] as $acknowledged => $bound) {
			[$sql, $params] = wm_test_report_scope_test_unionQuery('conditions', wm_test_report_scope_test_viewer(), ['acknowledged' => (string) $acknowledged]);
			expect(explode(' UNION ALL ', $sql, 2)[1])->toContain(' AND 0 = ?');
			expect($params[array_key_last($params)])->toBe($bound);
			expect(count($params))->toBe(substr_count($sql, '?'));
		}
		[$sql] = wm_test_report_scope_test_unionQuery('conditions', wm_test_report_scope_test_viewer(), []);
		expect($sql)->not->toContain(' AND 0 = ?');
	});

it('administrators stay unrestricted on mirrored rows', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		[$sql] = wm_test_report_scope_test_unionQuery('events', ['admin' => true, 'device_sql' => '1 = 1'], []);
		expect($sql)->not->toContain(wm_test_report_scope_test_MARKER);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain('(1 = 1)');
	});

it('search conditions reach mirrored rows', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$query = static fn (string $field, string $value): string => json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => $value]]]);

		[$sql, $params] = wm_test_report_scope_test_unionQuery('events', wm_test_report_scope_test_viewer(), ['query' => $query('decision_reason', 'cooldown')]);
		$mirror         = explode(' UNION ALL ', $sql, 2)[1];
		expect($mirror)->toContain("r.entity = 'decision' AND r.poller_id = e.collector_id");
		expect(count($params))->toBe(substr_count($sql, '?'));

		[$sql, $params] = wm_test_report_scope_test_unionQuery('events', wm_test_report_scope_test_viewer(), ['query' => json_encode(['version' => 1, 'conditions' => [['field' => 'summary', 'operator' => 'contains', 'value' => 'disk']]])]);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain("JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.summary'))");
		expect(count($params))->toBe(substr_count($sql, '?'));

		[$sql, $params] = wm_test_report_scope_test_unionQuery('conditions', wm_test_report_scope_test_viewer(), ['query' => $query('acknowledged', '1')]);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain('0 = ?');
		expect(count($params))->toBe(substr_count($sql, '?'));
	});
