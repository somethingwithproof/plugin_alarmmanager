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

function wm_test_lifecycle_test_sampleEvent() {
		return json_decode(
			file_get_contents(__DIR__ . '/../../../examples/event.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

function wm_test_lifecycle_test_routingConfiguration() {
		return json_decode(
			file_get_contents(__DIR__ . '/../../fixtures/routing.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

function wm_test_lifecycle_test_invalidSchedules() {
		return [
			['timezone' => 'Bad/Zone', 'days' => [1], 'start' => '00:00', 'end' => '01:00'],
			['timezone' => 'UTC', 'days' => [8], 'start' => '00:00', 'end' => '01:00'],
			['timezone' => 'UTC', 'days' => [1], 'start' => '24:00', 'end' => '01:00']
		];
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('episode transition chain', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/lifecycle.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');

		$state             = ['episode_id' => '', 'last_sequence' => 0, 'active' => 0, 'acknowledged' => 0, 'severity' => 'info', 'summary' => ''];
		$event             = alarmmanager_validate_event(wm_test_lifecycle_test_sampleEvent());
		[$raised, $reason] = alarmmanager_transition($state, $event);
		expect($reason === 'applied' && $raised['active'] === 1)->toBeTrue();
		[$again, $reason] = alarmmanager_transition($raised, $event);
		expect($reason === 'stale' && $again === $raised)->toBeTrue();
		$event['sequence']    = 2;
		$event['transition']  = 'recovered';
		[$recovered, $reason] = alarmmanager_transition($raised, $event);
		expect($reason === 'applied' && $recovered['active'] === 0)->toBeTrue();
		$event['sequence']   = 3;
		$event['transition'] = 'raised';
		[$closed, $reason]   = alarmmanager_transition($recovered, $event);
		expect($reason === 'closed_episode' && $closed === $recovered)->toBeTrue();
		$event['episode_id']       = 'episode-2';
		$recovered['acknowledged'] = 1;
		[$new, $reason]            = alarmmanager_transition($recovered, $event);
		expect($new['active'] === 1 && $new['acknowledged'] === 0)->toBeTrue();
		$event['sequence']    = 4;
		$event['transition']  = 'recovered';
		$event['episode_id']  = 'old-episode';
		[$unchanged, $reason] = alarmmanager_transition($new, $event);
		expect($reason === 'ignored_episode' && $unchanged === $new)->toBeTrue();
		$event['transition']   = 'occurrence';
		[$occurrence, $reason] = alarmmanager_transition($state, $event);
		expect($reason === 'occurrence' && $occurrence['active'] === 0 && $occurrence['episode_id'] === '')->toBeTrue();
		[$with_condition, $reason] = alarmmanager_transition($new, $event);
		expect($with_condition['active'] === 1 && $with_condition['episode_id'] === 'episode-2')->toBeTrue();
	});

it('schedules validate and match', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/lifecycle.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');

		$schedule = alarmmanager_validate_schedule(['timezone' => 'America/Toronto', 'days' => [1], 'start' => '22:00', 'end' => '02:00']);
		expect(alarmmanager_schedule_matches($schedule, '2026-10-13T03:00:00Z'))->toBeTrue();
		expect(alarmmanager_schedule_matches($schedule, '2026-10-13T05:59:00Z'))->toBeTrue();
		expect(!alarmmanager_schedule_matches($schedule, '2026-10-13T06:00:00Z'))->toBeTrue();
		expect(!alarmmanager_schedule_matches($schedule, '2026-10-14T03:00:00Z'))->toBeTrue();
		$dst = alarmmanager_validate_schedule(['timezone' => 'America/Toronto', 'days' => [7], 'start' => '01:00', 'end' => '02:00']);
		expect(alarmmanager_schedule_matches($dst, '2026-11-01T05:30:00Z'))->toBeTrue();
		expect(alarmmanager_schedule_matches($dst, '2026-11-01T06:30:00Z'))->toBeTrue();

		foreach (wm_test_lifecycle_test_invalidSchedules() as $invalid) {
			$failed = false;

			try {
				alarmmanager_validate_schedule($invalid);
			} catch (InvalidArgumentException $error) {
				$failed = true;
			}
			expect($failed)->toBeTrue();
		}
	});

it('rules match by policy fields', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/lifecycle.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');

		$event  = alarmmanager_validate_event(wm_test_lifecycle_test_sampleEvent());
		$policy = alarmmanager_validate_rule_definition(['match' => ['sources' => ['sample'], 'severities' => ['major'], 'transitions' => ['raised'], 'device_ids' => [42], 'collector_ids' => [1], 'tags' => ['network']], 'schedule' => ['timezone' => 'UTC', 'days' => [2], 'start' => '01:00', 'end' => '04:00']]);
		expect(alarmmanager_rule_matches($policy, $event))->toBeTrue();
		$event['device']['id'] = 99;
		expect(!alarmmanager_rule_matches($policy, $event))->toBeTrue();
		$event['device']['id']   = 42;
		$event['device']['tags'] = [];
		expect(!alarmmanager_rule_matches($policy, $event))->toBeTrue();
	});

it('routing configuration validation', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/lifecycle.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/routing.php');

		$config    = wm_test_lifecycle_test_routingConfiguration();
		$validated = alarmmanager_configuration($config);
		expect($validated['rules'][1]['endpoints'] === [1, 2])->toBeTrue();

		foreach (['missing_endpoint', 'duplicate_id', 'invalid_type', 'invalid_bool', 'retired_profiles', 'empty_destinations', 'ambiguous_fields'] as $kind) {
			$bad = $config;

			if ($kind === 'missing_endpoint') {
				$bad['rules'][0]['endpoints'][] = 99;
			} elseif ($kind === 'retired_profiles') {
				$bad['profiles'] = [];
			} elseif ($kind === 'empty_destinations') {
				$bad['rules'][0]['endpoints'] = [];
			} elseif ($kind === 'duplicate_id') {
				$bad['endpoints'][] = $bad['endpoints'][0];
			} elseif ($kind === 'invalid_type') {
				$bad['endpoints'][0]['type'] = 'eval';
			} elseif ($kind === 'invalid_bool') {
				$bad['endpoints'][0]['enabled'] = 'yes';
			} else {
				$bad['rules'][0]['policy']['php'] = 'callback';
			}
			$failed = false;

			try {
				alarmmanager_configuration($bad);
			} catch (InvalidArgumentException $error) {
				$failed = true;
			}
			expect($failed)->toBeTrue();
		}
	});
