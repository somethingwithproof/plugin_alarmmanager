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
*/

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('dashboard markup uses shared card chrome', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/web_view.php');

		ob_start();
		alarmmanager_dashboard_markup();
		$html = (string) ob_get_clean();

		expect($html)->toContain('<div class="alarmmanagerDashboardGrid">');
		expect($html)->toContain('class="ccCard"');
		expect($html)->toContain('class="ccCardHeader"');
		expect($html)->toContain('class="ccTitle"');
		expect($html)->toContain('data-severity="none"');
		expect($html)->toContain('class="ccTool alarmmanagerCardToggle"');
		expect($html)->toContain('class="ccCardBody alarmmanagerCardBody"');

		// One card per configured statistic panel, all on the shared chrome.
		expect(substr_count($html, 'class="ccCard"'))->toBe(9);

		// The retired dashboard-only chrome classes are gone from this surface.
		expect($html)->not->toContain('alarmmanagerDashboardCardHeader');
		expect($html)->not->toContain('alarmmanagerDashboardCardTitle');
	});
