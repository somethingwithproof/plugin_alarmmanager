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

function wm_test_integration_template_test_sampleEvent() {
		return json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
	}

function wm_test_integration_template_test_assertRejects(callable $action, string $message, string $label) {
		$caught = null;

		try {
			$action();
		} catch (InvalidArgumentException $error) {
			$caught = $error->getMessage();
		}
		expect($caught)->toBe($message, $label);
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('templates are disabled draft inputs without secrets', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/integrations.php');

		foreach (alarmmanager_integration_templates() as $key => $template) {
			expect($template)->not->toHaveKey('id');
			expect($template)->not->toHaveKey('enabled');
			$transport = alarmmanager_transport_configuration($template['type'], $template['transport']);
			expect((bool) ($transport['credential'] ?? false))->toBe(in_array($key, ['slack', 'teams', 'twilio', 'twilio_whatsapp', 'servicenow', 'servicenow_events', 'snmptrap'], true));
			expect($template['transport'])->not->toHaveKey('headers');
			expect($template['transport'])->not->toHaveKey('basic');

			if (isset($template['auth'])) {
				expect($template['auth'])->toBe(['twilio' => 'basic', 'twilio_whatsapp' => 'basic', 'teams' => 'teams', 'slack' => 'bearer', 'servicenow' => 'basic', 'servicenow_events' => 'basic'][$key]);
			} else {
				expect($template)->not->toHaveKey('auth');
			}
		}
		expect(alarmmanager_transport_configuration('webhook', ['url' => 'https://x.example.invalid/a']))->not->toHaveKey('transition_overrides');
	});

it('twilio presets preserve messages credentials and configuration', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$event            = wm_test_integration_template_test_sampleEvent();
		$event['summary'] = "Link \"down\" & café\ncheck\tport";

		foreach (['twilio', 'twilio_whatsapp'] as $key) {
			$template = alarmmanager_integration_templates()[$key];
			$settings = alarmmanager_transport_configuration($template['type'], $template['transport']);
			expect($settings['body_encoding'])->toBe('form');
			expect(alarmmanager_transport_configuration('restapi', json_decode(json_encode($settings, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR)))->toBe($settings);
			$saved = alarmmanager_admin_transport_fields('restapi', $settings, ['endpoint_fields' => 'yes']);
			expect($saved['body_encoding'])->toBe('form');
			expect($saved['twilio_whatsapp'] ?? false)->toBe($key === 'twilio_whatsapp');

			foreach (['raised', 'recovered'] as $transition) {
				$event['transition'] = $transition;
				$payload             = alarmmanager_notification_payload($settings, $event);

				if ($key === 'twilio') {
					expect($payload->Body)->toContain($event['summary']);
					expect($payload->Body)->toContain($transition);
				} else {
					expect(property_exists($payload, 'text'))->toBeFalse();
					expect(property_exists($payload, 'Body'))->toBeFalse();
					$variables = json_decode($payload->ContentVariables, true, 8, JSON_THROW_ON_ERROR);
					expect($variables[1])->toBe('router.example.test: Link "down" & café check port (major, ' . $transition . ')');
				}
			}
			$result = alarmmanager_http_result(201, '{"sid":"SMfixture","status":"queued"}', $settings);
			expect($result['outcome'])->toBe('success');
			expect($result['external_reference']['id'])->toBe('SMfixture');
			expect(alarmmanager_http_result(201, '{}', $settings)['code'])->toBe('external_reference_invalid');
			expect(alarmmanager_http_result(400, 'secret', $settings)['outcome'])->toBe('failure');
			expect(alarmmanager_http_result(429, '', $settings, '30')['retry_after'])->toBe(30);
			expect(alarmmanager_http_result(503, '', $settings)['outcome'])->toBe('retry');
		}
		$credential = alarmmanager_admin_credential(['auth_type' => 'basic', 'basic_username' => 'SKfixture', 'basic_password' => 'fixture-secret']);
		$key        = random_bytes(32);
		$cipher     = alarmmanager_encrypt_credential($credential, 42, $key);
		expect(alarmmanager_decrypt_credential($cipher, 42, $key))->toBe($credential);
		expect($cipher)->not->toContain('fixture-secret');
	});

it('twilio rejects invalid encoding and template payloads', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$templates = alarmmanager_integration_templates();

		foreach ([[], false, 'xml'] as $encoding) {
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_transport_configuration('restapi', array_replace($templates['twilio']['transport'], ['body_encoding' => $encoding])), 'invalid_body_encoding', 'Invalid encoding');
		}
		expect(alarmmanager_transport_configuration('restapi', array_replace($templates['twilio']['transport'], ['body_encoding' => 'json']))['body_encoding'])->toBe('json');
		wm_test_integration_template_test_assertRejects(fn () => alarmmanager_transport_configuration('webhook', array_replace($templates['teams']['transport'], ['body_encoding' => 'form'])), 'invalid_body_encoding', 'Teams remains JSON');

		foreach (['invalid_body_encoding', 'invalid_twilio_transport', 'invalid_twilio_message'] as $code) {
			expect(alarmmanager_admin_error_message(new InvalidArgumentException($code)))->not->toContain('Action failed:');
		}
		$settings = $templates['twilio_whatsapp']['transport'];

		foreach ([['body_encoding' => 'json'], ['method' => 'PATCH'], ['allow_http' => true], ['credential' => false]] as $invalid) {
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_transport_configuration('restapi', array_replace($settings, $invalid)), 'invalid_twilio_transport', 'Invalid WhatsApp transport');
		}

		foreach ([[], [['to' => 'text', 'constant' => ' ']], [['to' => 'text', 'constant' => 1]], [['to' => 'text', 'constant' => 'Alarm'], ['to' => 'Body', 'constant' => 'conflict']], [['to' => 'text', 'constant' => 'Alarm'], ['to' => 'ContentVariables', 'constant' => '{}']]] as $mapping) {
			$settings['mapping'] = ['default' => $mapping];
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_notification_payload($settings, wm_test_integration_template_test_sampleEvent()), 'invalid_twilio_message', 'Invalid WhatsApp message');
		}
	});

it('generic templates map external references', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/integrations.php');
		$event = wm_test_integration_template_test_sampleEvent();

		foreach (['webhook', 'restapi', 'script'] as $key) {
			$template  = alarmmanager_integration_templates()[$key];
			$transport = alarmmanager_transport_configuration($template['type'], $template['transport']);
			$payload   = alarmmanager_map_payload($transport['mapping'], alarmmanager_validate_event($event));
			expect($payload->message)->toContain('Hostname: router.example.test');
			expect($payload->location)->toBe('');
			$withLocation                       = $event;
			$withLocation['device']['location'] = 'Toronto DC';
			$payload                            = alarmmanager_map_payload($transport['mapping'], alarmmanager_validate_event($withLocation));
			expect($payload->location)->toBe('Toronto DC');
			expect($payload->message)->toContain('Location: Toronto DC');
			expect(alarmmanager_map_payload($transport['mapping'], $event, ['id' => 'CASE-42'])->external_id)->toBe('CASE-42');
			$event['transition'] = 'recovered';
			expect(alarmmanager_map_payload($transport['mapping'], $event)->state)->toBe('recovered');
			expect(alarmmanager_map_payload($transport['mapping'], $event)->external_id)->toBeNull();
			$event['transition'] = 'raised';
		}
	});

it('provider presets map provider payloads', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/integrations.php');
		$event     = wm_test_integration_template_test_sampleEvent();
		$templates = alarmmanager_integration_templates();

		$slack = alarmmanager_transport_configuration('webhook', $templates['slack']['transport']);
		expect($slack['response_match'])->toBe(['path' => 'ok', 'equals' => true]);
		expect(alarmmanager_map_payload($slack['mapping'], $event)->channel)->toBe('REPLACE-WITH-CHANNEL');
		$event['device'] += ['location' => 'Toronto DC', 'contact' => 'Network team', 'sysname' => 'edge-01'];
		$event = alarmmanager_validate_event($event);
		$text  = alarmmanager_map_payload($slack['mapping'], $event)->text;

		foreach (['Sample device down', 'Hostname: router.example.test', 'Location: Toronto DC', 'Contact: Network team', 'System name: edge-01', 'State: raised'] as $value) {
			expect($text)->toContain($value);
		}
		$legacy = wm_test_integration_template_test_sampleEvent();
		expect(alarmmanager_map_payload($slack['mapping'], $legacy)->text)->toContain("Location: \nContact: ");
		$event['transition'] = 'recovered';
		expect(alarmmanager_map_payload($slack['mapping'], $event)->text)->toContain('State: recovered');
		$event['transition'] = 'raised';

		$event    = wm_test_integration_template_test_sampleEvent();
		$telegram = alarmmanager_transport_configuration('webhook', $templates['telegram']['transport']);
		expect($telegram['response_match'])->toBe(['path' => 'ok', 'equals' => true]);
		expect(alarmmanager_map_payload($telegram['mapping'], $event)->chat_id)->toBe('REPLACE-WITH-CHAT-ID');
		expect(alarmmanager_map_payload($telegram['mapping'], $event)->text)->toContain('Hostname: router.example.test');

		$pagerduty = alarmmanager_transport_configuration('webhook', $templates['pagerduty']['transport']);
		expect($pagerduty['response_match'])->toBe(['path' => 'status', 'equals' => 'ok']);
		$raised = alarmmanager_map_payload($pagerduty['mapping'], $event);
		expect($raised->routing_key)->toBe('REPLACE-WITH-INTEGRATION-KEY');
		expect($raised->event_action)->toBe('trigger');
		expect($raised->dedup_key)->toBe('sample-outage-0001');
		expect($raised->payload->summary)->toBe('Sample device down');
		expect($raised->payload->source)->toBe('router.example.test');
		expect($raised->payload->severity)->toBe('error');
		expect($raised->payload->timestamp)->toBe('2026-10-13T03:00:00Z');
		$event['transition'] = 'recovered';
		$resolved            = alarmmanager_map_payload($pagerduty['mapping'], $event);
		expect($resolved->event_action)->toBe('resolve');
		expect(property_exists($resolved, 'payload'))->toBeFalse();
		$event['transition'] = 'updated';
		expect(alarmmanager_map_payload($pagerduty['mapping'], $event)->event_action)->toBe('trigger');

		$servicenow = alarmmanager_transport_configuration('webhook', $templates['servicenow']['transport']);
		expect($servicenow['response_reference'])->toBe(['id' => 'result.sys_id']);
		$event['transition'] = 'raised';
		$raised              = alarmmanager_map_payload($servicenow['mapping'], $event);
		expect($raised->short_description)->toBe('Sample device down');
		expect($raised->description)->toBe('Synthetic event for local ingestion checks.');
		expect($raised->urgency)->toBe(2);
		$event['transition'] = 'recovered';
		$resolved            = alarmmanager_map_payload($servicenow['mapping'], $event);
		expect($resolved->state)->toBe(6);
		expect($resolved->close_code)->toBe('Solved (Permanently)');
		expect($resolved->work_notes)->toBe('Sample device down');
		expect($resolved->urgency)->toBe(2);
		$event['transition'] = 'updated';
		$updated             = alarmmanager_map_payload($servicenow['mapping'], $event);
		expect($updated->work_notes)->toBe('Sample device down');
		expect($updated->urgency)->toBe(2);
		expect(property_exists($updated, 'short_description'))->toBeFalse();

		foreach ($servicenow['transition_overrides'] as $transition => $target) {
			expect($target['method'])->toBe('PATCH');
			expect($target['url'])->toContain('{{integration.id}}');
		}
		expect($servicenow['transition_overrides'])->not->toHaveKey('raised');

		foreach (['critical' => ['critical', 1], 'major' => ['error', 2], 'minor' => ['warning', 3], 'warning' => ['warning', 3], 'info' => ['info', 3], 'clear' => ['info', 3]] as $severity => [$pagerduty_severity, $urgency]) {
			$event['transition'] = 'raised';
			$event['severity']   = $severity;
			expect(alarmmanager_map_payload($pagerduty['mapping'], $event)->payload->severity)->toBe($pagerduty_severity);
			$event['transition'] = 'updated';
			expect(alarmmanager_map_payload($servicenow['mapping'], $event)->urgency)->toBe($urgency);
		}
	});

it('service now events use event fields and post recovery with the same key', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/integrations.php');
		$template  = alarmmanager_integration_templates()['servicenow_events'];
		$transport = alarmmanager_transport_configuration('webhook', $template['transport']);
		expect($transport['url'])->toEndWith('/api/now/table/em_event');
		expect($transport)->not->toHaveKey('transition_overrides');
		expect($transport['response_reference'])->toBeNull();
		$event = wm_test_integration_template_test_sampleEvent();

		foreach (['critical' => 1, 'major' => 2, 'minor' => 3, 'warning' => 4, 'info' => 5, 'clear' => 0] as $severity => $expected) {
			$event['severity'] = $severity;
			expect(alarmmanager_map_payload($transport['mapping'], $event)->severity)->toBe($expected);
		}
		$event['severity'] = 'major';

		foreach (['raised', 'updated', 'reminder', 'occurrence', 'recovered'] as $transition) {
			$event['transition'] = $transition;
			$payload             = alarmmanager_map_payload($transport['mapping'], $event);
			expect($payload->source)->toBe('Cacti Alarm Manager');
			expect($payload->node)->toBe('router.example.test');
			expect($payload->type)->toBe('sample');
			expect($payload->resource)->toBe('device:42');
			expect($payload->metric_name)->toBe('device:42:reachability');
			expect($payload->message_key)->toBe('sample-outage-0001');
			expect($payload->description)->toBe('Sample device down');
			expect($payload->severity)->toBe($transition === 'recovered' ? 0 : 2);
			expect(property_exists($payload, 'short_description'))->toBeFalse();
			expect(property_exists($payload, 'urgency'))->toBeFalse();
			expect(property_exists($payload, 'state'))->toBeFalse();
			expect(alarmmanager_transition_target($transport, $event, []))->toBe(['url' => $transport['url'], 'method' => 'POST']);
		}
	});

it('teams workflow payload and response classification', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$settings = alarmmanager_transport_configuration('webhook', alarmmanager_integration_templates()['teams']['transport']);
		$event    = wm_test_integration_template_test_sampleEvent();
		unset($event['device']);
		$event = alarmmanager_validate_event($event);

		foreach (['raised', 'updated', 'reminder', 'occurrence', 'recovered'] as $transition) {
			$event['transition'] = $transition;
			$card                = alarmmanager_notification_payload($settings, $event);
			expect($card->type)->toBe('message');
			expect($card->attachments[0]['contentType'])->toBe('application/vnd.microsoft.card.adaptive');
			expect($card->attachments[0]['contentUrl'])->toBeNull();
			expect($card->attachments[0]['content']['type'])->toBe('AdaptiveCard');
			expect($card->attachments[0]['content']['version'])->toBe('1.2');
			expect($card->attachments[0]['content'])->not->toHaveKey('$schema');
			$text = $card->attachments[0]['content']['body'][0]['text'];

			foreach (['State: ' . $transition, 'Episode: sample-outage-0001', 'Alarm key: device:42:reachability', 'Source: sample', 'Collector: 1', 'Location: ', 'Description: '] as $value) {
				expect($text)->toContain($value);
			}
			expect($text)->not->toContain('duration');
			expect($settings)->not->toHaveKey('transition_overrides');
		}

		foreach ([200, 202, 204] as $status) {
			expect(alarmmanager_http_result($status, '', $settings))->toBe(['outcome' => 'success', 'code' => 'teams_workflow_accepted']);
		}
		expect(alarmmanager_http_result(403, 'secret response', $settings)['outcome'])->toBe('failure');
		expect(alarmmanager_http_result(429, '', $settings, '30'))->toBe(['outcome' => 'retry', 'code' => 'http_429', 'retry_after' => 30]);
	});

it('teams secrets use existing encrypted credential envelope', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');
		$url    = 'https://prod-01.westus.logic.azure.com/workflows/fixture/triggers/manual/paths/invoke?api-version=2016-06-01&sig=fixture-secret';
		$record = alarmmanager_admin_credential(['auth_type' => 'teams', 'teams_webhook_url' => $url]);
		$key    = random_bytes(32);
		$cipher = alarmmanager_encrypt_credential($record, 42, $key);
		expect($cipher)->not->toContain('fixture-secret');
		expect(alarmmanager_decrypt_credential($cipher, 42, $key))->toBe($record);
		expect(alarmmanager_admin_credential(['auth_type' => 'teams'], true))->toBeNull();
		expect(alarmmanager_teams_webhook_url($record))->toBe($url);

		foreach ([null, ['headers' => []]] as $missing) {
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_teams_webhook_url($missing), 'teams_webhook_missing', 'Enabling or sending requires the protected URL');
		}

		foreach (['', 'http://prod.logic.azure.com/workflows/f?sig=x', 'https://evil.test/workflows/f?sig=x', 'https://prod.logic.azure.com/workflows/f', $url . '#fragment', $url . "\n"] as $bad) {
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_credential_validate(['teams_webhook_url' => $bad]), 'invalid_teams_webhook_url', 'Invalid URL rejected without echoing it');
		}
		$settings = alarmmanager_integration_templates()['teams']['transport'];
		expect(json_encode($settings))->not->toContain('fixture-secret');
		wm_test_integration_template_test_assertRejects(fn () => alarmmanager_transport_configuration('webhook', array_replace($settings, ['allow_http' => true])), 'invalid_teams_workflow', 'TLS required');
		$modern = str_replace('prod-01.westus.logic.azure.com', 'default-fixture.environment.api.powerplatform.com', $url);
		expect(alarmmanager_credential_validate(['teams_webhook_url' => $modern])['teams_webhook_url'])->toBe($modern);
		wm_test_integration_template_test_assertRejects(fn () => alarmmanager_credential_validate(['teams_webhook_url' => $url, 'headers' => ['Authorization' => 'Bearer fixture']]), 'invalid_teams_webhook_url', 'Anyone workflow must not receive Authorization');
		expect(alarmmanager_admin_error_message(new InvalidArgumentException('invalid_teams_webhook_url')))->not->toContain('fixture-secret');
	});

it('teams reject invalid signatures and messages', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/admin.php');

		foreach (['', 'sig=', 'sig[]=secret'] as $query) {
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_credential_validate(['teams_webhook_url' => 'https://prod.logic.azure.com/workflows/f?' . ($query ?: 'api-version=1')]), 'invalid_teams_webhook_url', 'A scalar signature is required');
		}

		foreach (['teams_webhook_missing', 'invalid_teams_workflow', 'teams_message_too_large', 'teams_message_required'] as $code) {
			expect(alarmmanager_admin_error_message(new InvalidArgumentException($code)))->not->toBe('Action failed. Check the submitted values and try again.');
			expect(alarmmanager_admin_error_message(new InvalidArgumentException($code)))->toMatch('/Teams|Combined text/');
		}

		foreach (['' => 'teams_message_required', str_repeat('{{alarm.summary}}', 100) => 'teams_message_too_large'] as $text => $code) {
			$settings         = ['teams_workflow' => true, 'mapping' => ['default' => [['to' => 'text', 'template' => $text]]]];
			$event            = wm_test_integration_template_test_sampleEvent();
			$event['summary'] = str_repeat('x', 512);
			wm_test_integration_template_test_assertRejects(fn () => alarmmanager_notification_payload($settings, $event), $code, 'Invalid cards cannot be sent');
		}
	});

it('preview redacts credentials and http loads protected credentials', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$key                                                      = random_bytes(32);
		$GLOBALS['alarmmanager_test_store']['1:alarmmanager_key'] = base64_encode($key);
		$endpoint                                                 = ['id' => 7, 'type' => 'webhook', 'timeout_seconds' => 1];
		$settings                                                 = alarmmanager_integration_templates()['teams']['transport'];
		$cipher                                                   = alarmmanager_encrypt_credential(['headers' => []], 7, $key);
		$GLOBALS['alarmmanager_test_query_handler']               = static function ($sql) use (&$settings, &$cipher) {
			return str_contains($sql, 'plugin_alarmmanager_transports') ? [['definition' => json_encode($settings)]] : (str_contains($sql, 'SELECT ciphertext') ? [['ciphertext' => $cipher]] : []);
		};
		$event   = alarmmanager_validate_event(wm_test_integration_template_test_sampleEvent());
		$preview = alarmmanager_delivery_preview($event, $endpoint);
		expect($preview['credentials'])->toBe('[REDACTED]');
		expect($preview['payload']->type)->toBe('message');
		wm_test_integration_template_test_assertRejects(fn () => alarmmanager_http_transport($event, $endpoint, 'fixture'), 'teams_webhook_missing', 'Missing Teams credentials stop delivery before curl');

		// A closed loopback port exercises curl setup without contacting a provider.
		$settings = ['url' => 'https://127.0.0.1:1/alerts', 'credential' => true];
		$cipher   = alarmmanager_encrypt_credential(['basic' => ['username' => 'fixture', 'password' => 'fixture']], 7, $key);
		expect(alarmmanager_http_transport($event, $endpoint, 'fixture')['code'])->toBe('http_network_error');
	});

it('transition target resolves and validates overrides', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$settings = ['url' => 'https://base.example.invalid/api', 'method' => 'POST', 'transition_overrides' => ['recovered' => ['url' => 'https://base.example.invalid/api/{{integration.id}}', 'method' => 'PATCH']]];

		$raised = alarmmanager_transition_target($settings, ['transition' => 'raised'], []);
		expect($raised['url'])->toBe('https://base.example.invalid/api');
		expect($raised['method'])->toBe('POST');

		expect(alarmmanager_transition_target($settings, ['transition' => 'recovered'], []))->toBeNull();
		expect(alarmmanager_transition_target($settings, ['transition' => 'recovered'], ['id' => '']))->toBeNull();
		expect(alarmmanager_transition_target($settings, ['transition' => 'recovered'], ['id' => 6]))->toBeNull();

		expect(alarmmanager_transition_target(['url' => 'https://base.example.invalid/api'], ['transition' => 'raised'], [])['method'])->toBe('POST');

		$url_only = alarmmanager_transition_target(['url' => 'https://base.example.invalid/api', 'method' => 'POST', 'transition_overrides' => ['recovered' => ['url' => 'https://base.example.invalid/api/{{integration.id}}']]], ['transition' => 'recovered'], ['id' => 'SYSID-01']);
		expect($url_only['url'])->toBe('https://base.example.invalid/api/SYSID-01');
		expect($url_only['method'])->toBe('POST');

		foreach (['x?y', 'x#y'] as $id) {
			wm_test_integration_template_test_assertRejects(static fn () => alarmmanager_transition_target($settings, ['transition' => 'recovered'], ['id' => $id]), 'invalid_transport_url', 'reference id "' . $id . '" must not alter the URL structure');
		}
	});

it('malformed transition overrides are rejected', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/transports.php');
		$base = ['url' => 'https://x.example.invalid/api/incident'];

		foreach ([
			[['transition_overrides' => 'nope'], 'invalid_transport'],
			[['transition_overrides' => ['recovered_not_a_transition' => ['url' => 'https://x.example.invalid/a']]], 'Unknown event fields.'],
			[['transition_overrides' => ['recovered' => []]], 'invalid_transport'],
			[['transition_overrides' => ['recovered' => ['url' => 'https://x.example.invalid/a', 'extra' => 1]]], 'Unknown event fields.'],
			[['transition_overrides' => ['recovered' => ['method' => 'DELETE']]], 'invalid_transport_method'],
			[['transition_overrides' => ['recovered' => ['url' => 'https://x.example.invalid/a', 'method' => 'DELETE']]], 'invalid_transport_method'],
			[['transition_overrides' => ['recovered' => ['url' => 'http://x.example.invalid/a']]], 'invalid_transport_url'],
			[['transition_overrides' => ['recovered' => ['url' => 'https://x.example.invalid/a?b=1']]], 'invalid_transport_url'],
			[['transition_overrides' => ['recovered' => ['url' => 'https://x.example.invalid/a/{{instance}}']]], 'invalid_transport_url'],
			[['url' => 'https://x.example.invalid/a/{{integration.id}}'], 'invalid_transport_url'],
		] as [$settings, $message]) {
			wm_test_integration_template_test_assertRejects(static function () use ($base, $settings) {
				alarmmanager_transport_configuration('webhook', $settings + $base);
			}, $message, json_encode($settings));
		}

		$accepted = alarmmanager_transport_configuration('webhook', $base + ['transition_overrides' => ['recovered' => ['method' => 'PATCH', 'url' => 'https://x.example.invalid/api/incident/{{integration.id}}']]]);
		expect($accepted['transition_overrides'])->toBe(['recovered' => ['url' => 'https://x.example.invalid/api/incident/{{integration.id}}', 'method' => 'PATCH']]);
	});
