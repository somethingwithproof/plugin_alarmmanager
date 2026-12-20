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

function wm_test_email_html_test_send(bool $html) {
		$before                         = $GLOBALS['config'];
		$event                          = alarmmanager_validate_event(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true));
		$event['device']['description'] = '<img src=x onerror=1>';
		$definition                     = ['to' => [['email' => 'one@example.test', 'name' => 'One']], 'from' => [['email' => 'alarm@example.test', 'name' => 'Alarm']], 'html' => $html,
			'mapping'                              => ['default' => [['to' => 'subject', 'source' => 'device.description'], ['to' => 'body', 'template' => '<b>Device</b> {{device.description}}']]], 'attachments' => []];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => [['definition' => json_encode($definition)]];
		$GLOBALS['config']['base_path']             = test()->root;

		try {
			$result = alarmmanager_email_transport($event, ['id' => 1, 'type' => 'email', 'timeout_seconds' => 5], str_repeat('6', 64));
		} finally {
			$GLOBALS['config'] = $before;
		}
		expect($result)->toBe(['outcome' => 'success', 'code' => 'email_sent']);

		return json_decode(file_get_contents(test()->root . '/captured.json'), true);
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
		if (!is_executable('/usr/bin/setsid') || !function_exists('posix_getpgid')) {
			\PHPUnit\Framework\Assert::markTestSkipped('Subprocess transports need /usr/bin/setsid and the posix extension.');
		}
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/mapping.php');
		$this->root = sys_get_temp_dir() . '/alarmmanager_mail_' . bin2hex(random_bytes(5));
		mkdir($this->root . '/plugins/alarmmanager/includes', 0700, true);
		// A stand-in for the mail child: record what the transport hands it and report success.
		file_put_contents($this->root . '/plugins/alarmmanager/includes/mail_child.php', '<?php file_put_contents(__DIR__ . "/../../../captured.json", stream_get_contents(STDIN)); echo json_encode(["outcome" => "success", "code" => "email_sent"]);');
	});

afterEach(function () {
		if (!isset($this->root)) {
			return;
		}

		foreach (['/captured.json', '/plugins/alarmmanager/includes/mail_child.php'] as $file) {
			@unlink($this->root . $file);
		}
		@rmdir($this->root . '/plugins/alarmmanager/includes');
		@rmdir($this->root . '/plugins/alarmmanager');
		@rmdir($this->root . '/plugins');
		@rmdir($this->root);
		unset($GLOBALS['alarmmanager_test_query_handler']);
});

it('html email encodes event values in the body only', function () {
		$message = wm_test_email_html_test_send(true);
		expect($message['html'])->toBeTrue();
		expect($message['body'])->toBe('<b>Device</b> &lt;img src=x onerror=1&gt;', 'Device text is encoded; the administrator markup around it is kept.');
		expect($message['subject'])->toBe('<img src=x onerror=1>', 'The subject is a header, not HTML.');
	});

it('plain text email is unchanged', function () {
		$message = wm_test_email_html_test_send(false);
		expect($message['html'])->toBeFalse();
		expect($message['body'])->toBe('<b>Device</b> <img src=x onerror=1>');
	});
