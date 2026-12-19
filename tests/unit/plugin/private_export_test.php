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

function wm_test_private_export_test_reject(string $path, string $code) {
		try {
			alarmmanager_remote_private_write($path, '{"credentials":"DUMMY"}');
			test()->fail('Expected ' . $code);
		} catch (RuntimeException $error) {
			expect($error->getMessage())->toBe($code);
		}
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
		AlarmManagerTestCase::alarmmanager_test_load('includes/remote.php');
		$this->root = sys_get_temp_dir() . '/alarmmanager_export_' . bin2hex(random_bytes(5));
		mkdir($this->root, 0700);
		chmod($this->root, 0700);
	});

afterEach(function () {
		foreach (glob($this->root . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
			if (basename($entry) !== '.' && basename($entry) !== '..') {
				is_dir($entry) && !is_link($entry) ? rmdir($entry) : unlink($entry);
			}
		}
		@rmdir($this->root);
});

it('writes anew owner only file', function () {
		alarmmanager_remote_private_write($this->root . '/bundle.json', '{"credentials":"DUMMY"}');
		expect(file_get_contents($this->root . '/bundle.json'))->toBe('{"credentials":"DUMMY"}');
		expect(fileperms($this->root . '/bundle.json') & 0777)->toBe(0600);
	});

it('refuses aplanted symlink and creates nothing through it', function () {
		$target = $this->root . '/planted-target.json';
		symlink($target, $this->root . '/bundle.json');
		wm_test_private_export_test_reject($this->root . '/bundle.json', 'private_output_invalid');
		expect($target)->not->toBeFile();
	});

it('never overwrites an existing file', function () {
		file_put_contents($this->root . '/bundle.json', 'original');

		// Count every diagnostic, including ones silenced with @, because a strict runner fails on them.
		$seen = [];
		set_error_handler(static function (int $number, string $message) use (&$seen): bool {
			$seen[] = $message;

			return true;
		});

		try {
			wm_test_private_export_test_reject($this->root . '/bundle.json', 'private_output_invalid');
		} finally {
			restore_error_handler();
		}
		expect($seen)->toBe([], 'An existing file is refused before any open is attempted.');
		expect(file_get_contents($this->root . '/bundle.json'))->toBe('original');
	});

it('refuses adirectory other accounts can modify', function () {
		// Group write is enough to plant a link, and it shares the mask test with the world bit. The test never grants access to others.
		foreach ([0770, 0720] as $mode) {
			chmod($this->root, $mode);
			wm_test_private_export_test_reject($this->root . '/bundle.json', 'private_output_directory_required');
		}
		expect($this->root . '/bundle.json')->not->toBeFile();
	});

it('open handle must be the file named at the path', function () {
		file_put_contents($this->root . '/named.json', 'a');
		file_put_contents($this->root . '/other.json', 'b');
		$other = fopen($this->root . '/other.json', 'rb');

		try {
			alarmmanager_remote_private_verify($other, $this->root . '/other.json');
			$this->addToAssertionCount(1);

			foreach ([$this->root . '/named.json', $this->root . '/missing.json'] as $path) {
				try {
					alarmmanager_remote_private_verify($other, $path);
					$this->fail('A handle for a different file must be refused: ' . basename($path));
				} catch (RuntimeException $error) {
					expect($error->getMessage())->toBe('private_output_invalid');
				}
			}
			link($this->root . '/other.json', $this->root . '/linked.json');
			$this->expectException(RuntimeException::class);
			alarmmanager_remote_private_verify($other, $this->root . '/other.json');
		} finally {
			fclose($other);
		}
	});

it('refuses relative paths and the plugin tree', function () {
		wm_test_private_export_test_reject('bundle.json', 'private_output_outside_plugin_required');
		wm_test_private_export_test_reject(dirname(__DIR__, 3) . '/bundle.json', 'private_output_outside_plugin_required');
		expect(dirname(__DIR__, 3) . '/bundle.json')->not->toBeFile();
	});
