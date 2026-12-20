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

function wm_test_snmp_syslog_test_sampleEvent(array $changes = []) {
		return array_replace_recursive(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR), $changes);
	}

function wm_test_snmp_syslog_test_reject(callable $call, string $code) {
		try {
			$call();
			test()->fail('Expected ' . $code);
		} catch (InvalidArgumentException $error) {
			expect($error->getMessage())->toBe($code);
		}
	}

function wm_test_snmp_syslog_test_template(string $key, array $changes = []) {
		return array_replace(alarmmanager_integration_templates()[$key]['transport'], $changes);
	}

function wm_test_snmp_syslog_test_storeEndpoint(string $type, array $transport, ?string $cipher = null, ?string $key = null) {
		$definition                                 = json_encode(alarmmanager_transport_configuration($type, $transport));
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'settings_user') ? base64_encode($key ?? random_bytes(32)) : (str_contains($sql, '@@in_transaction') ? 0 : 2);
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($definition, $cipher) {
			if (str_contains($sql, 'SELECT definition FROM plugin_alarmmanager_transports')) {
				return [['definition' => $definition]];
			}

			if (str_contains($sql, 'SELECT ciphertext') && $cipher !== null) {
				return [['ciphertext' => $cipher]];
			}

			return [];
		};
	}

function wm_test_snmp_syslog_test_expectExceptionSafe(callable $call) {
		try {
			$call();
			test()->fail('Expected invalid SNMP credentials');
		} catch (InvalidArgumentException $error) {
			expect(['invalid_snmp_credentials', 'Unknown event fields.'])->toContain($error->getMessage());
		}
	}

function wm_test_snmp_syslog_test_queueMarkup(bool $paused, int $waiting) {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'fixture';
			}
		}

		$GLOBALS['alarmmanager_test_boxes']         = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => match (true) {
			str_contains($sql, 'alarmmanager_notifications_paused') => $paused ? [['value' => '1']] : [],
			str_contains($sql, 'COUNT(*)')                          => [['waiting' => $waiting, 'oldest' => $waiting ? '2026-10-27 02:14:07.000000' : null]],
			str_contains($sql, 'LIMIT 100')                         => [['id' => 412, 'endpoint' => 'Ops SMS', 'summary' => 'core01 down', 'created_at' => '2026-10-27 02:14:07', 'attempts' => 1, 'available_at' => '2026-10-27 02:15:07']],
			default                                                 => [],
		};
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'queue');

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('settings validate strictly', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$trap = alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap'));
		expect(array_diff_key($trap, ['mapping' => true]))->toBe(['credential' => true, 'version' => '2c', 'host' => 'trap-receiver.example.invalid', 'port' => 162, 'transport' => 'udp', 'notification' => 'trap']);
		expect(alarmmanager_transport_configuration('snmptrap', json_decode(json_encode($trap), true)))->toBe($trap);
		$v3 = alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['version' => '3', 'host' => '2001:db8::1', 'security_name' => 'nms', 'engine_id' => '0x80001f8880aabbccdd']));
		expect([$v3['security_level'], $v3['auth_protocol'], $v3['priv_protocol'], $v3['engine_id']])->toBe(['authPriv', 'SHA', 'AES', '0x80001f8880aabbccdd']);
		$syslog = alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', ['protocol' => 'tls', 'ca_bundle' => '/etc/ssl/ca.pem']));
		expect([$syslog['port'], $syslog['format'], $syslog['facility'], $syslog['app_name']])->toBe([6514, 'rfc5424', 'local0', 'cacti-alarmmanager']);
		expect(alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog'))['port'])->toBe(514);

		foreach ([['host' => 'https://receiver'], ['host' => 'bad host'], ['host' => null], ['host' => '-bad.example']] as $bad) {
			wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', $bad)), $bad['host'] === null ? 'Invalid event text.' : 'invalid_transport_host');
		}

		foreach ([['version' => '1'], ['transport' => 'sctp'], ['notification' => 'ack'], ['version' => '3'], ['version' => '3', 'security_name' => 'has space'], ['version' => '3', 'security_name' => 'nms', 'engine_id' => '80001f'], ['version' => '3', 'security_name' => 'nms', 'auth_protocol' => 'MD5']] as $bad) {
			wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', $bad)), 'invalid_snmp_settings');
		}
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['port' => 70000])), 'invalid_configuration');
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['mapping' => alarmmanager_integration_templates()['webhook']['transport']['mapping']])), 'invalid_snmp_mapping');
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['base_oid' => '1.3.6.1.4.1.9'])), 'Unknown event fields.');
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', ['mapping' => ['default' => [['to' => 'text', 'source' => 'alarm.summary']]]])), 'invalid_syslog_mapping');

		foreach ([['protocol' => 'relp'], ['format' => 'cef'], ['facility' => 'kern'], ['app_name' => 'has space'], ['app_name' => str_repeat('a', 49)]] as $bad) {
			wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', $bad)), 'invalid_syslog_settings');
		}

		foreach (['relative.pem', '/etc/ssl/ca.pem'] as $ca) {
			wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', ['ca_bundle' => $ca])), 'invalid_ca_bundle');
		}
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', ['credential' => true])), 'Unknown event fields.');
	});

it('snmp secrets use the encrypted credential record', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$record = ['snmp' => ['community' => 'c0mmunity!', 'auth_passphrase' => 'authpass1', 'priv_passphrase' => 'privpass1']];
		expect(alarmmanager_credential_validate($record)['snmp'])->toBe($record['snmp']);
		$key = random_bytes(32);
		expect(alarmmanager_decrypt_credential(alarmmanager_encrypt_credential($record, 3, $key), 3, $key)['snmp'])->toBe($record['snmp']);
		expect(alarmmanager_credential_types())->toContain('snmptrap');
		expect(alarmmanager_credential_types())->not->toContain('syslog');

		foreach ([[], ['community' => 'with space'], ['community' => 'quo"te'], ['community' => 'hash#'], ['community' => 'back\\slash'], ['auth_passphrase' => 'short'], ['other' => 'value'], ['community' => 7]] as $bad) {
			wm_test_snmp_syslog_test_expectExceptionSafe(fn () => alarmmanager_credential_validate(['snmp' => $bad]));
		}
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_credential_validate(['snmp' => ['community' => 'public'], 'basic' => ['username' => 'a', 'password' => 'b']]), 'invalid_snmp_credentials');
		expect(alarmmanager_admin_snmp_credential(['snmp_community' => '', 'snmp_auth_passphrase' => '']))->toBeNull();
		expect(alarmmanager_admin_snmp_credential(['snmp_community' => 'public'])['snmp'])->toBe(['community' => 'public']);
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_admin_snmp_credential(['snmp_community' => ['public']]), 'invalid_snmp_credentials');
	});

it('trap description carries state and correlation', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$event = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['severity' => 'critical']));
		expect(alarmmanager_snmptrap_description($event, "Down\r\n Host: r1\x07"))->toBe('CRITICAL raised router.example.test: Down | Host: r1 | key=device:42:reachability episode=sample-outage-0001 source=sample event=sample-event-0001');
		$recovered = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['severity' => 'clear', 'transition' => 'recovered', 'device' => ['hostname' => '']]));
		expect(alarmmanager_snmptrap_description($recovered, 'Back'))->toStartWith('CLEAR recovered Back | key=device:42:reachability ');
		$long = alarmmanager_snmptrap_description($event, str_repeat('é', 800));
		expect(strlen($long))->toBeLessThanOrEqual(1000);
		expect(mb_check_encoding($long, 'UTF-8'))->toBeTrue();
		expect($long)->toEndWith(' event=sample-event-0001');
	});

it('trap command keeps secrets out of argv', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$settings      = alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap'));
		[$argv, $conf] = alarmmanager_snmptrap_command('/usr/bin/snmptrap', $settings, ['snmp' => ['community' => 'topsecret']], '-v looks like an option', 4);
		expect($conf)->toBe("defCommunity topsecret\n");
		expect($argv)->not->toContain('topsecret');
		expect($argv)->toBe(['/usr/bin/snmptrap', '-v', '2c', '-m', '', '-M', '/nonexistent', '--', 'udp:trap-receiver.example.invalid:162', '', '.1.3.6.1.4.1.23925.3.2.1', '.1.3.6.1.4.1.23925.3.1.1.0', 's', '-v looks like an option'], 'CACTI-MIB cactiNotify with cactiEventDescription, as Cacti\'s own agent sends it');

		$v3            = alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['version' => '3', 'host' => '2001:db8::1', 'notification' => 'inform', 'security_name' => 'nms', 'auth_protocol' => 'SHA-256', 'priv_protocol' => 'AES-256', 'engine_id' => '0x80001f8880aabbccdd']));
		[$argv, $conf] = alarmmanager_snmptrap_command('/usr/bin/snmptrap', $v3, ['snmp' => ['auth_passphrase' => 'authsecret', 'priv_passphrase' => 'privsecret']], 'x', 3);
		expect($conf)->toBe("defAuthPassphrase authsecret\ndefPrivPassphrase privsecret\n");
		expect(array_values(array_filter($argv, static fn ($arg) => str_contains($arg, 'secret'))))->toBe([]);
		expect(array_slice($argv, 7, 16))->toBe(['-u', 'nms', '-l', 'authPriv', '-a', 'SHA-256', '-x', 'AES-256', '-Ci', '-r', '0', '-t', '3', '--', 'udp6:[2001:db8::1]:162', ''], 'INFORM skips the trap engine ID');
		[$argv, $conf] = alarmmanager_snmptrap_command('/usr/bin/snmptrap', ['notification' => 'trap', 'security_level' => 'noAuthNoPriv'] + $v3, [], 'x', 3);
		expect($conf)->toBe('');
		expect(array_slice($argv, 7, 7))->toBe(['-u', 'nms', '-l', 'noAuthNoPriv', '-e', '0x80001f8880aabbccdd', '--']);

		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_snmptrap_command('/usr/bin/snmptrap', $settings, [], 'x', 3), 'snmp_credentials_missing');
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_snmptrap_command('/usr/bin/snmptrap', ['security_level' => 'authNoPriv'] + $v3, ['snmp' => ['priv_passphrase' => 'privsecret']], 'x', 3), 'snmp_credentials_missing');
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_snmptrap_command('/usr/bin/snmptrap', $v3, ['snmp' => ['auth_passphrase' => 'authsecret']], 'x', 3), 'snmp_credentials_missing');
	});

it('trap transport sends through net snmp and cleans up', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$server = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
		$port   = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
		$key    = random_bytes(32);
		wm_test_snmp_syslog_test_storeEndpoint('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['host' => '127.0.0.1', 'port' => $port]), alarmmanager_encrypt_credential(['snmp' => ['community' => 'trap-community']], 5, $key), $key);
		$endpoint = ['id' => 5, 'type' => 'snmptrap', 'timeout_seconds' => 5];
		$event    = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent());

		$GLOBALS['alarmmanager_test_config_options']['path_snmptrap'] = 'snmptrap';
		expect(alarmmanager_snmptrap_transport($event, $endpoint, 'key'))->toBe(['outcome' => 'failure', 'code' => 'snmptrap_unavailable']);

		if (!is_executable('/usr/bin/snmptrap') || !function_exists('posix_kill') || !is_executable('/usr/bin/setsid')) {
			\PHPUnit\Framework\Assert::markTestSkipped('net-snmp snmptrap is not installed.');
		}
		$GLOBALS['alarmmanager_test_config_options']['path_snmptrap']  = '/usr/bin/snmptrap';
		$before                                                        = glob(sys_get_temp_dir() . '/alarmmanager-snmp-*') ?: [];
		expect(alarmmanager_snmptrap_transport($event, $endpoint, 'key'))->toBe(['outcome' => 'success', 'code' => 'snmp_trap_sent']);
		expect(glob(sys_get_temp_dir() . '/alarmmanager-snmp-*') ?: [])->toBe($before, 'private snmp.conf directory removed');
		stream_set_timeout($server, 2);
		$packet = stream_socket_recvfrom($server, 65535);
		fclose($server);
		expect($packet)->toContain('trap-community');
		expect($packet)->toContain('MAJOR raised router.example.test: Sample device down | key=device:42:reachability');
		expect($packet)->toContain(hex2bin('2b0601040181ba75030201'));

		wm_test_snmp_syslog_test_storeEndpoint('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['host' => '127.0.0.1', 'port' => $port, 'mapping' => ['default' => [['to' => 'message', 'source' => 'context.rule_name']]]]), alarmmanager_encrypt_credential(['snmp' => ['community' => 'trap-community']], 5, $key), $key);
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_snmptrap_transport($event, $endpoint, 'key'), 'snmp_message_required');

		wm_test_snmp_syslog_test_storeEndpoint('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['host' => '127.0.0.1', 'port' => $port]), null);
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_snmptrap_transport($event, $endpoint, 'key'), 'snmp_credentials_missing');
	});

it('trap transport reports process outcomes', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');

		if (!function_exists('posix_kill') || !is_executable('/usr/bin/setsid')) {
			\PHPUnit\Framework\Assert::markTestSkipped('posix and setsid are required for the process runner.');
		}
		$tmp = sys_get_temp_dir() . '/alarmmanager-fake-snmptrap-' . bin2hex(random_bytes(6));
		mkdir($tmp, 0700);
		$event    = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent());
		$endpoint = ['id' => 5, 'type' => 'snmptrap', 'timeout_seconds' => 2];
		$key      = random_bytes(32);

		try {
			foreach (['fail' => "#!/bin/sh\nexit 3\n", 'slow' => "#!/bin/sh\nexec sleep 5\n"] as $name => $script) {
				file_put_contents($tmp . '/' . $name, $script);
				chmod($tmp . '/' . $name, 0700);
			}
			wm_test_snmp_syslog_test_storeEndpoint('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['notification' => 'inform']), alarmmanager_encrypt_credential(['snmp' => ['community' => 'public']], 5, $key), $key);
			$GLOBALS['alarmmanager_test_config_options']['path_snmptrap'] = $tmp . '/fail';
			expect(alarmmanager_snmptrap_transport($event, $endpoint, 'key'))->toBe(['outcome' => 'retry', 'code' => 'snmptrap_failed']);
			$GLOBALS['alarmmanager_test_config_options']['path_snmptrap'] = $tmp . '/slow';
			expect(alarmmanager_snmptrap_transport($event, $endpoint, 'key'))->toBe(['outcome' => 'retry', 'code' => 'snmptrap_timeout'], 'bounded below the worker deadline');

			// A damaged credential key is not the same as an endpoint without secrets.
			wm_test_snmp_syslog_test_storeEndpoint('snmptrap', wm_test_snmp_syslog_test_template('snmptrap'), alarmmanager_encrypt_credential(['snmp' => ['community' => 'public']], 5, $key), random_bytes(32));
			$this->expectException(RuntimeException::class);
			alarmmanager_snmptrap_transport($event, $endpoint, 'key');
		} finally {
			array_map('unlink', glob($tmp . '/*') ?: []);
			rmdir($tmp);
		}
	});

it('snmp credentials restore provision and replicate', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/replication.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/remote.php');
		$GLOBALS['config']['poller_id']               = 1;
		$key                                          = random_bytes(32);
		$record                                       = ['snmp' => ['community' => 'replicated']];
		$cipher                                       = alarmmanager_encrypt_credential($record, 5, $key);
		$configuration                                = ['version' => 1, 'endpoints' => [['id' => 5, 'name' => 'NMS', 'type' => 'snmptrap', 'transport' => wm_test_snmp_syslog_test_template('snmptrap')], ['id' => 6, 'name' => 'Log', 'type' => 'syslog', 'transport' => wm_test_snmp_syslog_test_template('syslog')]], 'rules' => []];
		$checked                                      = [];
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => str_contains($sql, 'settings_user') ? base64_encode($key) : (str_contains($sql, '@@in_transaction') ? 0 : 2);
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$checked, $cipher, $configuration) {
			if (str_contains($sql, 'SELECT id FROM plugin_alarmmanager_endpoints')) {
				$checked[] = $params;

				return [['id' => 5]];
			}

			if (str_contains($sql, 'SELECT endpoint_id, ciphertext')) {
				return [['endpoint_id' => 5, 'ciphertext' => $cipher]];
			}

			if (str_contains($sql, 'configuration_history')) {
				return [['definition' => json_encode($configuration)]];
			}

			if (str_contains($sql, 'config_revision')) {
				return [['config_revision' => 1]];
			}

			return [];
		};

		alarmmanager_credential_restore(['version' => 1, 'credentials' => [['endpoint_id' => 5, 'ciphertext' => $cipher]]], base64_encode($key));
		expect($checked[0])->toBe([5, 'restapi', 'webhook', 'snmptrap'], 'restore accepts SNMP trap credentials');
		expect(alarmmanager_replication_configuration()['credentials'][5]['snmp'])->toBe($record['snmp'], 'collectors receive SNMP secrets');

		$bundle = ['version' => 2, 'poller_id' => 1, 'configuration' => $configuration, 'producers' => [], 'grants' => [], 'credentials' => [['endpoint_id' => 5, 'record' => $record]]];
		alarmmanager_remote_provision($bundle);
		expect(array_filter($writes, static fn ($write) => str_starts_with($write[0], 'INSERT INTO plugin_alarmmanager_credentials') && $write[1][0] === 5))->not->toBeEmpty();
		$bundle['credentials'][0]['endpoint_id'] = 6;
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_remote_provision($bundle), 'provision_credential_invalid');
	});

it('syslog messages carry correlation in structured data', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$settings = alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog'));
		$event    = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['severity' => 'critical', 'device' => ['hostname' => 'r"1]\\x']]));
		expect(alarmmanager_syslog_message($settings, $event, "Down\r\n  Host: r1\x07", 'cacti.example'))->toBe('<130>1 2026-10-13T03:00:00.000000Z cacti.example cacti-alarmmanager - raised [alarm@23925 key="device:42:reachability" episode="sample-outage-0001" event="sample-event-0001" severity="critical" transition="raised" source="sample" device="r\\"1\\]\\\\x"] Down | Host: r1');
		expect(alarmmanager_syslog_message($settings, alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['severity' => 'clear', 'transition' => 'recovered'])), 'ok', 'host'))->toStartWith('<133>1 ');
		expect(alarmmanager_syslog_message(['app_name' => '-'] + $settings, $event, 'x', " \t"))->toContain(' - - raised ');
		$legacy = alarmmanager_transport_configuration('syslog', wm_test_snmp_syslog_test_template('syslog', ['format' => 'rfc3164', 'facility' => 'user', 'app_name' => 'cacti/alarm[1]']));
		expect(alarmmanager_syslog_message($legacy, $event, 'Down', 'cacti'))->toBe('<10>Oct 13 03:00:00 cacti cactialarm1: Down');
		expect(alarmmanager_syslog_message(['app_name' => '[]'] + $legacy, alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['occurred_at' => '2026-10-03T03:00:00Z'])), 'x', 'cacti'))->toContain(' alarmmanager: ');
		expect(alarmmanager_syslog_message($legacy, alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['occurred_at' => '2026-10-03T03:00:00Z'])), 'x', 'cacti'))->toContain('Oct  3 ');
	});

it('syslog sends over udp and framed tcp', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$udp  = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
		$port = (int) substr(strrchr(stream_socket_get_name($udp, false), ':'), 1);
		wm_test_snmp_syslog_test_storeEndpoint('syslog', wm_test_snmp_syslog_test_template('syslog', ['host' => '127.0.0.1', 'port' => $port, 'mapping' => ['default' => [['to' => 'message', 'source' => 'alarm.details', 'type' => 'string']]]]));
		$event = alarmmanager_validate_event(wm_test_snmp_syslog_test_sampleEvent(['details' => str_repeat('é', 1500)]));
		expect(alarmmanager_syslog_transport($event, ['id' => 1, 'type' => 'syslog', 'timeout_seconds' => 3], 'key'))->toBe(['outcome' => 'success', 'code' => 'syslog_sent']);
		$datagram = stream_socket_recvfrom($udp, 65535);
		fclose($udp);
		expect(strlen($datagram))->toBeLessThanOrEqual(2048);
		expect(mb_check_encoding($datagram, 'UTF-8'))->toBeTrue();
		expect($datagram)->toStartWith('<131>1 ');

		$tcp  = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int) substr(strrchr(stream_socket_get_name($tcp, false), ':'), 1);
		expect(alarmmanager_syslog_send(['protocol' => 'tcp', 'host' => '127.0.0.1', 'port' => $port, 'ca_bundle' => null], 'hello world', 2))->toBe(['outcome' => 'success', 'code' => 'syslog_sent']);
		$client = stream_socket_accept($tcp, 2);
		expect(stream_get_contents($client))->toBe('11 hello world');
		fclose($client);
		fclose($tcp);
		expect(alarmmanager_syslog_send(['protocol' => 'tcp', 'host' => '127.0.0.1', 'port' => $port, 'ca_bundle' => null], 'closed', 1))->toBe(['outcome' => 'retry', 'code' => 'syslog_connect_failed']);

		wm_test_snmp_syslog_test_storeEndpoint('syslog', wm_test_snmp_syslog_test_template('syslog', ['host' => '127.0.0.1', 'mapping' => ['default' => [['to' => 'message', 'source' => 'context.rule_name']]]]));
		wm_test_snmp_syslog_test_reject(fn () => alarmmanager_syslog_transport($event, ['id' => 1, 'type' => 'syslog', 'timeout_seconds' => 3], 'key'), 'syslog_message_required');
	});

it('syslog tls verifies the receiver certificate', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');

		foreach (['openssl', 'python3'] as $tool) {
			if (trim((string) shell_exec('command -v ' . $tool)) === '') {
				\PHPUnit\Framework\Assert::markTestSkipped("$tool is required for the TLS syslog fixture.");
			}
		}
		$tmp = sys_get_temp_dir() . '/alarmmanager-syslog-' . bin2hex(random_bytes(6));
		mkdir($tmp, 0700);
		$server = null;

		try {
			$openssl = proc_open(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', $tmp . '/key.pem', '-out', $tmp . '/cert.pem', '-days', '1', '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $unused);
			expect(is_resource($openssl) && proc_close($openssl) === 0)->toBeTrue();
			$server = proc_open(['python3', '-I', __DIR__ . '/../../fixtures/syslog_server.py', $tmp . '/cert.pem', $tmp . '/key.pem'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
			stream_set_timeout($pipes[1], 10);
			$settings = ['protocol' => 'tls', 'host' => 'localhost', 'port' => (int) fgets($pipes[1]), 'ca_bundle' => $tmp . '/cert.pem'];
			expect(alarmmanager_syslog_send($settings, '<131>1 - - - - - - tls', 5))->toBe(['outcome' => 'success', 'code' => 'syslog_sent']);
			expect(base64_decode(trim(fgets($pipes[1])), true))->toBe('22 <131>1 - - - - - - tls', 'octet-counted frame over TLS');
			expect(alarmmanager_syslog_send(['ca_bundle' => null] + $settings, 'untrusted', 5))->toBe(['outcome' => 'retry', 'code' => 'syslog_connect_failed'], 'self-signed certificate rejected without its CA');
			expect(base64_decode(trim(fgets($pipes[1])), true))->toBe('');
			expect(alarmmanager_syslog_send(['host' => '127.0.0.1'] + $settings, 'wrong name', 5))->toBe(['outcome' => 'retry', 'code' => 'syslog_connect_failed'], 'certificate name must match the receiver');
		} finally {
			if (is_resource($server)) {
				proc_terminate($server);
				proc_close($server);
			}

			foreach (glob($tmp . '/*') ?: [] as $file) {
				unlink($file);
			}
			rmdir($tmp);
		}
	});

it('admin saves and renders trap and syslog destinations', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'fixture';
			}
		}
		$trap = alarmmanager_admin_transport_fields('snmptrap', ['base_oid' => '1.3.6.1.4.1.9', 'url' => 'https://dropped'], ['endpoint_fields' => 'yes', 'snmp_host' => 'nms.example', 'snmp_port' => '1162', 'snmp_version' => '3', 'snmp_transport' => 'tcp', 'snmp_notification' => 'inform', 'snmp_security_name' => 'nms', 'snmp_security_level' => 'authNoPriv', 'snmp_auth_protocol' => 'SHA-512', 'snmp_priv_protocol' => 'AES', 'snmp_engine_id' => '', 'snmp_community' => 'ignored']);
		expect($trap)->toBe(['host' => 'nms.example', 'port' => 1162, 'version' => '3', 'transport' => 'tcp', 'notification' => 'inform', 'security_name' => 'nms', 'security_level' => 'authNoPriv', 'auth_protocol' => 'SHA-512', 'priv_protocol' => 'AES']);
		expect(alarmmanager_admin_transport_fields('snmptrap', [], ['endpoint_fields' => 'yes', 'snmp_version' => '2c', 'snmp_security_name' => 'x', 'snmp_engine_id' => '0x80001f8880aa']))->not->toHaveKey('security_name');
		expect(alarmmanager_admin_transport_fields('snmptrap', [], ['endpoint_fields' => 'yes', 'snmp_version' => '3', 'snmp_engine_id' => '0x80001f8880aa'])['engine_id'])->toBe('0x80001f8880aa');
		$syslog = alarmmanager_admin_transport_fields('syslog', ['host' => 'dropped'], ['endpoint_fields' => 'yes', 'syslog_host' => 'log.example', 'syslog_port' => '6514', 'syslog_protocol' => 'tls', 'syslog_format' => 'rfc5424', 'syslog_facility' => 'local3', 'syslog_app_name' => 'cacti', 'syslog_ca_bundle' => '/etc/ca.pem']);
		expect($syslog)->toBe(['host' => 'log.example', 'protocol' => 'tls', 'format' => 'rfc5424', 'facility' => 'local3', 'app_name' => 'cacti', 'port' => 6514, 'ca_bundle' => '/etc/ca.pem']);
		expect(alarmmanager_admin_transport_fields('syslog', [], ['endpoint_fields' => 'yes', 'syslog_ca_bundle' => '']))->not->toHaveKey('ca_bundle');

		ob_start();

		try {
			alarmmanager_endpoint_editor(['id' => 4, 'name' => 'NMS', 'type' => 'snmptrap', 'transport' => alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap', ['version' => '3', 'security_name' => 'nms', 'priv_protocol' => 'AES-256']))], 1);
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		expect($html)->toContain('<option value="snmptrap" selected>');
		expect($html)->toContain('<label hidden data-fixed-type>Send using');
		expect($html)->toContain('<label hidden>Integration provider');
		expect($html)->toContain('<option value="3" selected>');
		expect($html)->toContain('<option value="AES-256" selected>');
		expect($html)->toContain('name="snmp_community" type="password" value=""');
		expect($html)->toContain('data-endpoint-types="syslog"');
		expect($html)->toContain('<option value="local0" selected>');

		foreach (['invalid_transport_host', 'invalid_snmp_settings', 'invalid_snmp_credentials', 'invalid_snmp_mapping', 'invalid_syslog_settings', 'invalid_syslog_mapping', 'invalid_ca_bundle'] as $code) {
			expect(alarmmanager_admin_error_message(new InvalidArgumentException($code)))->not->toContain('could not be completed');
		}
	});

it('admin pages use gallery divider and primary actions', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'fixture';
			}
		}

		if (!function_exists('get_filter_request_var')) {
			function get_filter_request_var($name, $filter, $options) {
				return $options['options']($_REQUEST[$name] ?? '') ?: ($options['default'] ?? '');
			}
		}
		$before   = $_REQUEST;
		$_REQUEST = [];
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'endpoints');
			$html = ob_get_contents();
			ob_clean();
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'rules');
			$rules = ob_get_contents();
		} finally {
			ob_end_clean();
			$_REQUEST = $before;
		}
		expect($html)->toContain('<details class="alarmmanagerTemplateGallery" open>');
		expect($html)->not->toContain('name="integration_template"');
		expect($html)->toContain('href="alarmmanager_admin.php?section=endpoints&amp;add=1&amp;integration_template=syslog"');
		expect($html)->toContain('Configured integrations <span class="alarmmanagerBadge">0</span>');
		expect($html)->toContain('No integrations yet.');
		expect(strpos($html, 'alarmmanagerTemplateGallery'))->toBeLessThan(strpos($html, 'alarmmanagerSectionDivider'));
		expect($rules)->toContain('<a class="alarmmanagerPrimaryAction" data-icon="add" href="#alarmmanager_new_rule">Create a rule</a>');
		expect($rules)->not->toContain('Local configuration revision');
		expect(substr_count($rules, '<h2>'))->toBe(1);
	});

it('queue shows acounter and collapsed messages', function () {
		$html = wm_test_snmp_syslog_test_queueMarkup(true, 3);
		expect($html)->toContain('<span class="alarmmanagerBadge" data-state="paused">Paused</span>');
		expect($html)->toContain('<div class="alarmmanagerQueueCounter"><strong>3</strong>');
		expect($html)->toContain('oldest queued %s UTC');
		expect($html)->toContain('aria-controls="alarmmanager_queue_messages"');
		expect($html)->toContain('<div id="alarmmanager_queue_messages" class="alarmmanagerQueueMessages" hidden>');
		expect($html)->toContain('<td>412</td><td>Ops SMS</td>');
		expect($html)->toMatch('~value="queue_resume">(?:<input type="hidden"[^>]*>)*<button type="submit" class="alarmmanagerPrimaryAction">Resume delivery</button></form>~');
		expect($html)->toMatch('~<form[^>]*class="alarmmanagerEditor alarmmanagerConfirm">~');
		expect($html)->not->toContain('name="confirmed"');
		expect($html)->toContain('<button type="submit" class="alarmmanagerDangerAction">Clear queue…</button>');
		expect($GLOBALS['alarmmanager_test_boxes'])->toBe([], 'controls are no longer split across table boxes');
		expect($html)->not->toContain('Local configuration revision');
	});

it('empty queue hides messages and disables clear', function () {
		$html = wm_test_snmp_syslog_test_queueMarkup(false, 0);
		expect($html)->toContain('<span class="alarmmanagerBadge" data-state="running">Running</span>');
		expect($html)->toContain('everything has been delivered');
		expect($html)->not->toContain('alarmmanagerQueueToggle');
		expect($html)->not->toContain('alarmmanager_queue_messages');
		expect($html)->toContain('<button type="submit">Pause delivery</button>');
		expect($html)->toContain('<button type="submit" class="alarmmanagerDangerAction" disabled>');
	});

it('trap and syslog types are registered for delivery', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/delivery.php');
		$handlers = alarmmanager_delivery_handlers();
		expect($handlers['snmptrap'])->toBe('alarmmanager_snmptrap_transport');
		expect($handlers['syslog'])->toBe('alarmmanager_syslog_transport');
		$definition                                 = json_encode(alarmmanager_transport_configuration('snmptrap', wm_test_snmp_syslog_test_template('snmptrap')));
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'SELECT definition') ? [['definition' => $definition]] : [];
		$preview                                    = alarmmanager_delivery_preview(wm_test_snmp_syslog_test_sampleEvent(), ['id' => 2, 'type' => 'snmptrap']);
		expect($preview['credentials'])->toBe('[REDACTED]', 'preview never decrypts SNMP secrets');
		expect($preview['payload']->message)->toBe('Sample device down');
	});
