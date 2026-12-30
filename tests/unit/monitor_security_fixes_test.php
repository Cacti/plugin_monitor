<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

beforeAll(function () {
	foreach (['MONITOR_ALERT_PING_LABEL' => 'Alert Ping', 'MONITOR_CURRENT_PING_LABEL' => 'Current Ping'] as $name => $value) {
		if (!defined($name)) {
			define($name, $value);
		}
	}

	if (!function_exists('number_format_i18n')) {
		function number_format_i18n($value, $decimals = 0) {
			return number_format((float) $value, $decimals);
		}
	}

	if (!function_exists('draw_edit_form')) {
		function draw_edit_form($array) {
			$GLOBALS['__test_edit_form'] = $array;
		}
	}

	require_once dirname(__DIR__, 2) . '/includes/functions.php';
	require_once dirname(__DIR__, 2) . '/includes/controller.php';
	require_once dirname(__DIR__, 2) . '/includes/render.php';
	require_once dirname(__DIR__, 2) . '/poller_functions.php';
	require_once dirname(__DIR__, 2) . '/setup.php';
});

beforeEach(function () {
	monitor_test_reset_db_mocks();
	monitorDevicePermissionSql(true);
	$GLOBALS['__test_config_options'] = [];
	$GLOBALS['__test_messages']       = [];
	$_SESSION['sess_user_id']         = 5;
});

afterEach(function () {
	monitorDevicePermissionSql(true);
	unset($GLOBALS['__test_simple_device_perms'], $GLOBALS['__test_allowed_devices'], $_SESSION['sess_user_id']);
});

function monitorTestCaptureSql(string $fn): void {
	$GLOBALS['__test_captured_sql'] = [];

	monitor_test_mock_db($fn, function ($sql) {
		$GLOBALS['__test_captured_sql'][] = $sql;

		return true;
	}, []);
}

it('does not put the raw template request value into the Template grouping query', function () {
	test_set_request(['grouping' => 'template', 'view' => 'default', 'template' => '0 OR h.id LIKE 7', 'crit' => '-1', 'status' => '-1', 'rows' => '30', 'page' => '1']);
	monitorTestCaptureSql('db_fetch_assoc');

	renderTemplate();

	expect($GLOBALS['__test_captured_sql'])->not->toBeEmpty()
		->and(implode("\n", $GLOBALS['__test_captured_sql']))->not->toContain('h.id LIKE 7');
});

it('quotes the description/location regex filter', function () {
	test_set_request(['rfilter' => "x' OR 1=1 OR h.description RLIKE '", 'crit' => '-1', 'status' => '-1']);
	$where = '';
	$join  = '';

	renderWhereJoin($where, $join);

	expect($where)->toContain("h.description RLIKE 'x\\' OR 1=1 OR h.description RLIKE \\''");
});

it('adds no device permission predicate without authentication', function () {
	$GLOBALS['__test_config_options']['auth_method'] = '0';
	$GLOBALS['__test_simple_device_perms']           = false;

	expect(monitorDevicePermissionSql())->toBe('');
});

it('adds no device permission predicate for a user who may see every device', function () {
	$GLOBALS['__test_config_options']['auth_method'] = '1';
	$GLOBALS['__test_simple_device_perms']           = true;

	expect(monitorDevicePermissionSql())->toBe('');
});

it('limits the monitor queries to the devices a restricted user may see', function () {
	$GLOBALS['__test_config_options']['auth_method'] = '1';
	$GLOBALS['__test_simple_device_perms']           = false;
	$GLOBALS['__test_allowed_devices']               = [['id' => '9'], ['id' => '3']];
	test_set_request(['crit' => '-1', 'status' => '-2', 'view' => 'list']);
	$where = '';
	$join  = '';

	renderWhereJoin($where, $join);

	expect($where)->toContain('h.id IN (9,3)');
});

it('loads a restricted user\'s devices once per request however many branches render', function () {
	$GLOBALS['__test_config_options']['auth_method'] = '1';
	$GLOBALS['__test_simple_device_perms']           = false;
	$GLOBALS['__test_allowed_devices']               = [['id' => '9'], ['id' => '3']];

	expect(monitorDevicePermissionSql())->toBe('h.id IN (9,3)');

	// A second branch must not reload the list.
	$GLOBALS['__test_allowed_devices'] = [['id' => '4']];

	expect(monitorDevicePermissionSql())->toBe('h.id IN (9,3)');

	monitorDevicePermissionSql(true);

	expect(monitorDevicePermissionSql())->toBe('h.id IN (4)');
});

it('keeps the active regex filter unchanged when switching to a dashboard without one', function ($rfilter) {
	monitor_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_monitor_dashboards', json_encode(['vars' => ['view' => 'list']]));
	test_set_request(['dashboard' => '42', 'rfilter' => $rfilter]);

	loadDashboardSettings();

	expect(get_request_var('rfilter'))->toBe($rfilter);
})->with(['base64-looking literal' => 'c3cx', 'regex' => 'core.*', 'empty' => '']);

it('decodes an encoded regex filter stored with the dashboard', function () {
	monitor_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_monitor_dashboards', json_encode(['vars' => ['rfilter' => base64_encode('core.*')]]));
	test_set_request(['dashboard' => '42', 'rfilter' => 'c3cx']);

	loadDashboardSettings();

	expect(get_request_var('rfilter'))->toBe('core.*');
});

it('matches no devices when a restricted user may see none, or there is no user', function () {
	$GLOBALS['__test_config_options']['auth_method'] = '1';
	$GLOBALS['__test_simple_device_perms']           = false;

	expect(monitorDevicePermissionSql())->toBe('h.id IN (0)');

	unset($_SESSION['sess_user_id']);

	expect(monitorDevicePermissionSql())->toBe('h.id IN (0)');
});

it('escapes device fields in the reboot notification email', function () {
	monitor_test_mock_db('db_fetch_row_prepared', 'FROM host', ['description' => '<a href="https://evil">ack</a>', 'hostname' => "<img src=x>\r\nBcc: x@evil"]);

	[$body, , $last_host] = buildRebootDetails([7]);
	$subject              = buildRebootSubject([7], $last_host);

	expect($body)->not->toContain('<a href="https://evil">')
		->and($body)->toContain('&lt;a href=')
		->and($body)->not->toContain('<img src=x>')
		->and($subject)->not->toContain("\r")
		->and($subject)->not->toContain("\n");
});

it('only loads shared dashboards or the current user\'s own', function () {
	$GLOBALS['__test_captured_params'] = [];

	monitor_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		$GLOBALS['__test_captured_params'][] = [$sql, $params];

		return true;
	}, '');

	monitorGetDashboardProperties(42);

	expect($GLOBALS['__test_captured_params'][0][0])->toContain('user_id IN (0, ?)')
		->and($GLOBALS['__test_captured_params'][0][1])->toBe([42, 5]);
});

it('ignores dashboard variables that are not monitor filters', function () {
	monitor_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_monitor_dashboards', json_encode(['vars' => ['view' => 'list', 'action' => 'remove', 'dashboard' => '9', 'id' => '1']]));
	test_set_request(['dashboard' => '42']);

	loadDashboardSettings();

	expect(get_request_var('view'))->toBe('list')
		->and(get_request_var('action'))->toBe('')
		->and(get_request_var('dashboard'))->toBe('42')
		->and(get_request_var('id'))->toBe('-1');
});

it('does not name a dashboard the user cannot remove', function () {
	monitor_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_monitor_dashboards', '');
	test_set_request(['dashboard' => '42']);

	removeDashboard();

	expect($GLOBALS['__test_messages'][0]['text'])->toBe('The Dashboard is not owned by you.');
});

it('keeps line breaks out of the one-email reboot subject', function () {
	$GLOBALS['__test_config_options']['monitor_send_one_email'] = 'on';

	$subject = buildRebootSubject([7, 8], ['description' => "core\r\nBcc: x@evil", 'hostname' => '10.0.0.1']);

	expect($subject)->toContain('core  Bcc: x@evil (10.0.0.1)')
		->and($subject)->not->toContain("\n");
});

it('escapes device fields in the ping threshold notification email', function () {
	monitor_test_mock_db('db_fetch_assoc', 'FROM host', [['id' => 7, 'description' => '<b>core</b>', 'monitor_criticality' => 1, 'monitor_alert' => 10, 'cur_time' => 20]]);
	$body     = '';
	$body_txt = '';

	appendThresholdSection($body, $body_txt, [7], [1 => '<i>Low</i>'], 'Alert', 'monitor_alert');

	expect($body)->toContain('&lt;b&gt;core&lt;/b&gt;')
		->and($body)->toContain('&lt;i&gt;Low&lt;/i&gt;')
		->and($body)->not->toContain('<b>core</b>');
});

it('only offers the monitoring fields in the bulk settings form', function () {
	$GLOBALS['fields_host_edit'] = array_fill_keys(array_merge(monitor_device_settings_fields(), ['hostname']), ['method' => 'textbox']);

	ob_start();
	monitor_device_action_prepare(['drp_action' => 'monitor_settings', 'host_list' => '']);
	ob_end_clean();

	expect(array_keys($GLOBALS['__test_edit_form']['fields']))->toBe(monitor_device_settings_fields());

	unset($GLOBALS['fields_host_edit'], $GLOBALS['__test_edit_form']);
});

it('only updates monitoring columns from the bulk settings device action', function () {
	$GLOBALS['__test_db_calls'] = [];
	test_set_request(['selected_items' => serialize(['7']), 't_hostname' => 'on', 'hostname' => 'evil', 't_monitor_text' => 'on', 'monitor_text' => 'ok']);

	monitor_device_action_execute('monitor_settings');

	$updates = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect(implode("\n", $updates))->toContain('SET monitor_text = ?')
		->and(implode("\n", $updates))->not->toContain('SET hostname');
});
