<?php
// SPDX-License-Identifier: GPL-2.0-or-later

function wm_test_query_builder_test_document(array $conditions) {
		return json_encode(['version' => 1, 'conditions' => $conditions], JSON_THROW_ON_ERROR);
	}

beforeEach(function () {
	AlarmManagerTestCase::resetAlarmManagerTestState();
});

it('groups and wildcard values remain bound within visibility', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$query = wm_test_query_builder_test_document([
			['field'=>'source', 'operator'=>'=', 'value'=>"x' OR 1=1 --"],
			['join'=> 'OR', 'negative'=>true, 'rows'=>[
				['field'=>'summary', 'operator'=>'contains', 'value'=>'50%_!'],
				['join'=>'AND', 'field'=>'device_id', 'operator'=>'>=', 'value'=>'42']
			]]
		]);
		$filters         = alarmmanager_report_filters(['query'=>$query]);
		[$where,$params] = alarmmanager_report_where(['device_sql'=> 'e.device_id = 42'],$filters);
		expect($where)->toStartWith('(e.device_id = 42) AND e.received_at >= ? AND e.received_at < ? AND (');
		expect($where)->not->toContain("x' OR");
		expect($where)->toContain(' OR (NOT (');
		expect($params)->toBe([$filters['from'], $filters['to'], "x' OR 1=1 --", '%50!%!_!!%', '42']);
	});

it('fields use the report aliases and current severity', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');

		foreach (['deliveries'=>'d.status', 'attempts'=>'a.outcome', 'processing'=>'j.status'] as $kind=>$column) {
			$query           = wm_test_query_builder_test_document([['field'=>'status', 'operator'=>'=', 'value'=>'failed']]);
			$filters         = alarmmanager_report_filters(['tab'=>$kind, 'query'=>$query]);
			[$where,$params] = alarmmanager_report_where(['device_sql'=> '1=1'],$filters,null,'e.severity',$kind);
			expect($where)->toContain('(' . $column . ' = ?)');
			expect($params)->toBe(['failed']);
		}
		$query   = wm_test_query_builder_test_document([['field'=>'severity', 'operator'=>'=', 'value'=>'critical']]);
		$filters = alarmmanager_report_filters(['query'=>$query]);
		[$where] = alarmmanager_report_where(['device_sql'=>'1=1'],$filters,null,'s.severity');
		expect($where)->toContain('(s.severity = ?)');
	});

it('rejects malformed unknown oversized and deep filters', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		$fields = alarmmanager_report_query_fields();
		$leaf   = ['field'=>'source', 'operator'=>'=', 'value'=>'cacti'];
		$deep   = $leaf;

		for ($i = 0; $i < 18; $i++) {
			$deep = ['rows'=>[$deep]];
		}
		$bad = ['', '{', str_repeat('x',8193), json_encode(['version'=>2, 'conditions'=>[$leaf]]), wm_test_query_builder_test_document([]), wm_test_query_builder_test_document([['field'=>'mode', 'operator'=>'=', 'value'=>'observe']]), wm_test_query_builder_test_document([['field'=>'source', 'operator'=>'like', 'value'=>'%']]), wm_test_query_builder_test_document([['field'=>'device_id', 'operator'=>'=', 'value'=>'42 OR 1=1']]), wm_test_query_builder_test_document([['field'=>'source', 'operator'=>'=', 'value'=>['x']]]), wm_test_query_builder_test_document([['join'=>['AND']] + $leaf]), wm_test_query_builder_test_document(array_fill(0,129,['join'=>'AND'] + $leaf)), wm_test_query_builder_test_document([$deep])];

		foreach ($bad as $query) {
			try {
				AlarmManager\QueryBuilder::compile($query,$fields);
				$this->fail('Invalid filter accepted');
			} catch (InvalidArgumentException $error) {
				expect($error->getMessage())->not->toBe('');
			}
		}
		$this->expectException(InvalidArgumentException::class);
		alarmmanager_report_filters(['tab'=>'events', 'query'=>wm_test_query_builder_test_document([['field'=>'status', 'operator'=>'=', 'value'=>'failed']])]);
	});

it('pagination keeps query but event details do not use another reports aliases', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/web_view.php');
		$query   = wm_test_query_builder_test_document([['field'=>'status', 'operator'=>'=', 'value'=>'failed']]);
		$filters = alarmmanager_report_filters(['tab'=>'deliveries', 'query'=>$query]);
		parse_str(parse_url(alarmmanager_report_url($filters,'deliveries',['page'=>2]),PHP_URL_QUERY),$params);
		expect($params['query'])->toBe($query);
		expect($params['page'])->toBe('2');
		parse_str(parse_url(alarmmanager_report_url($filters,'events',['event_id'=>12]),PHP_URL_QUERY),$params);
		expect($params)->not->toHaveKey('query');
	});

it('event selection cannot hide other reports', function () {
		AlarmManagerTestCase::alarmmanager_test_load('includes/reports.php');
		AlarmManagerTestCase::alarmmanager_test_load('includes/web_view.php');
		$filters = alarmmanager_report_filters(['event_id' => 94]);

		foreach (['dashboard', 'conditions', 'deliveries', 'attempts', 'decisions', 'processing'] as $kind) {
			[$where, $params] = alarmmanager_report_where(['device_sql' => 'e.device_id = 42'], $filters, null, 'e.severity', $kind);
			expect($where)->toBe('(e.device_id = 42)');
			expect($params)->toBe([]);
			parse_str(parse_url(alarmmanager_report_url($filters, $kind), PHP_URL_QUERY), $values);
			expect($values)->not->toHaveKey('event_id');
		}
		[$where, $params] = alarmmanager_report_where(['device_sql' => 'e.device_id = 42'], $filters, null, 'e.severity', 'events');
		expect($where)->toBe('(e.device_id = 42) AND e.id = ?');
		expect($params)->toBe([94]);
	});
