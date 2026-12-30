<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/includes/controller.php';

dataset('state_changing_actions', [
	'save',
	'saveDb',
	'remove',
	'ajax_mute_all',
	'ajax_unmute_all',
	'ajax_saveorder',
]);

afterEach(function () {
	unset($_SERVER['REQUEST_METHOD']);
});

it('drops a state-changing action sent by GET', function (string $action) {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	test_set_request(['action' => $action]);

	expect(monitorRequestAction())->toBe('');
})->with('state_changing_actions');

it('drops a state-changing action when there is no request method', function (string $action) {
	test_set_request(['action' => $action]);

	expect(monitorRequestAction())->toBe('');
})->with('state_changing_actions');

it('dispatches a state-changing action sent by POST', function (string $action) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	test_set_request(['action' => $action]);

	expect(monitorRequestAction())->toBe($action);
})->with('state_changing_actions');

it('still dispatches read-only actions sent by GET', function () {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	test_set_request(['action' => 'ajax_status']);

	expect(monitorRequestAction())->toBe('ajax_status');
});

it('ignores an action that is not a string', function () {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	test_set_request(['action' => ['remove']]);

	expect(monitorRequestAction())->toBe('');
});

it('routes the monitor.php dispatcher through the method check', function () {
	$contents = file_get_contents(dirname(__DIR__, 2) . '/monitor.php');

	expect($contents)->toContain('switch (monitorRequestAction()) {')
		->and($contents)->not->toContain("switch (get_nfilter_request_var('action'))");
});

it('keeps registered status filters in request order', function () {
	$previous = $GLOBALS['monitor_events'] ?? null;
	$GLOBALS['monitor_events'] = ['down' => 'Down', 'up' => 'Up'];
	try {
		test_set_request(['events' => ' up , unknown,down ']);
		expect(monitorGetSelectedEvents())->toBe(['up', 'down']);
	} finally {
		$GLOBALS['monitor_events'] = $previous;
	}
});

it('normalizes numeric device template filters', function ($raw, array $expected) {
	test_set_request(['template' => $raw]);
	expect(monitorGetSelectedTemplates())->toBe($expected);
})->with([
	'comma separated' => [' 03,none, 5, -1', ['3', '5']],
	'multiple selection' => [[' 1', '2 ', ''], ['1', '2']],
	'all templates' => ['', []],
]);

it('uses the default for a grouping or view that the page does not have', function (string $name, string $value, string $source) {
	monitor_test_reset_db_mocks();
	$GLOBALS['__test_user_settings'] = [];
	$_SESSION['sess_monitor_' . $name] = $value;
	test_set_request([]);

	if ($source === 'request') {
		test_set_request([$name => $value]);
		validateRequestVars();
	} elseif ($source === 'user setting') {
		$GLOBALS['__test_user_settings']['monitor_' . $name] = $value;
		validateRequestVars();
	} else {
		test_set_request(['dashboard' => '7']);
		monitor_test_mock_db('db_fetch_cell_prepared', 'properties', json_encode(['vars' => [$name => $value]]));
		loadDashboardSettings();
	}

	$found = [get_request_var($name), $_SESSION['sess_monitor_' . $name]];
	unset($_SESSION['sess_monitor_' . $name]);
	$GLOBALS['__test_user_settings'] = [];

	expect($found)->toBe(['default', 'default']);
})->with([
	['grouping', 'host'],
	['grouping', 'footerList'],
	['grouping', 'whereJoin'],
	['grouping', 'Tree'],
	['view', 'List'],
	['view', 'footerList'],
	['view', ''],
])->with(['request', 'user setting', 'dashboard']);

it('keeps every grouping and view that a user or an administrator can choose', function (string $name, array $values) {
	foreach ($values as $value) {
		test_set_request([$name => $value]);
		validateRequestVars();

		expect(get_request_var($name))->toBe($value);
	}
})->with([
	['grouping', ['default', 'tree', 'site', 'template']],
	'names is a choice in the Settings only' => ['view', ['default', 'list', 'names', 'tiles', 'tilesadt']],
]);
