<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The stored uptimes are what the next poll compares against, so they must not
 * advance past a reboot that this poll failed to read or to address.
 */

beforeAll(function () {
	if (!defined('MONITOR_DATE_TIME_FORMAT')) {
		define('MONITOR_DATE_TIME_FORMAT', 'Y-m-d H:i:s');
	}

	require_once __DIR__ . '/../../poller_functions.php';
});

beforeEach(function () {
	monitor_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']       = [];
	$GLOBALS['__test_cacti_log']      = [];
	$GLOBALS['__test_config_options'] = [];
});

function monitor_test_reboot_state_writes(string $fragment): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], static function ($call) use ($fragment) {
		return str_contains($call['sql'], $fragment);
	}));
}

it('keeps the stored uptimes when the rebooted device query fails', function () {
	monitor_test_mock_db('db_fetch_assoc', 'LEFT JOIN plugin_monitor_uptime', false);

	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(0)
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toBe([])
		->and(monitor_test_reboot_state_writes('INSERT IGNORE INTO plugin_monitor_notify_history'))->toHaveCount(1)
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('WARNING: Stored uptimes were not refreshed');
});

it('keeps the stored uptimes when the notification list query fails', function (string $option, string $value) {
	$GLOBALS['__test_config_options'][$option] = $value;
	monitor_test_mock_db('db_fetch_assoc', 'LEFT JOIN plugin_monitor_uptime', [
		['id' => 4, 'snmp_sysUpTimeInstance' => 100],
	]);
	monitor_test_mock_db('db_fetch_assoc', 'FROM plugin_notification_lists', false);

	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(0)
		->and(monitor_test_reboot_state_writes('INSERT INTO plugin_monitor_reboot_history'))->toBe([])
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toBe([])
		->and(monitor_test_reboot_state_writes('INSERT IGNORE INTO plugin_monitor_notify_history'))->toHaveCount(1)
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('WARNING: Stored uptimes were not refreshed');
})->with([
	'a configured list'       => ['monitor_list', '3'],
	'the thold recipient use' => ['monitor_reboot_thold', 'on'],
]);

it('refreshes the stored uptimes when the failed list query is not needed', function () {
	monitor_test_mock_db('db_fetch_assoc', 'LEFT JOIN plugin_monitor_uptime', [
		['id' => 4, 'snmp_sysUpTimeInstance' => 100],
	]);
	monitor_test_mock_db('db_fetch_assoc', 'FROM plugin_notification_lists', false);

	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(1)
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toHaveCount(1);
});

it('refreshes the stored uptimes when no device rebooted', function () {
	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(0)
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toHaveCount(1);
});

it('keeps the stored uptimes when a device recipient read fails', function () {
	$GLOBALS['__test_config_options']['monitor_reboot_thold'] = 'on';

	monitor_test_mock_db('db_fetch_assoc', 'LEFT JOIN plugin_monitor_uptime', [
		['id' => 4, 'snmp_sysUpTimeInstance' => 100],
		['id' => 5, 'snmp_sysUpTimeInstance' => 100],
	]);
	monitor_test_mock_db('db_fetch_row_prepared', 'thold_send_email', static function ($sql, $params) {
		return $params === [5] ? false : ['thold_send_email' => '1', 'thold_host_email' => 0];
	});

	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(0)
		->and(monitor_test_reboot_state_writes('INSERT INTO plugin_monitor_reboot_history'))->toBe([])
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toBe([])
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('WARNING: Stored uptimes were not refreshed');
});

it('refreshes the stored uptimes when a rebooted device has no recipient row', function () {
	$GLOBALS['__test_config_options']['monitor_reboot_thold'] = 'on';

	monitor_test_mock_db('db_fetch_assoc', 'LEFT JOIN plugin_monitor_uptime', [
		['id' => 4, 'snmp_sysUpTimeInstance' => 100],
	]);
	monitor_test_mock_db('db_fetch_row_prepared', 'thold_send_email', []);

	[$reboots] = monitorUptimeChecker();

	expect($reboots)->toBe(1)
		->and(monitor_test_reboot_state_writes('INSERT INTO plugin_monitor_reboot_history'))->toHaveCount(1)
		->and(monitor_test_reboot_state_writes('REPLACE INTO plugin_monitor_uptime'))->toHaveCount(1);
});

it('purges the history by its age, and never when it is kept indefinitely', function (string $days, array $expected) {
	$GLOBALS['__test_config_options'] = ['monitor_log_storage' => $days];
	monitor_test_mock_db('db_affected_rows', '', 3);

	$purged = purgeEventRecords();
	$calls  = array_values(array_filter($GLOBALS['__test_db_calls'], static fn ($call) => str_contains($call['sql'], 'DELETE FROM plugin_monitor_')));

	expect(array_column($calls, 'params'))->toEqual($expected)
		->and($purged)->toBe($expected === [] ? [0, 0] : [3, 3]);
})->with([
	'indefinitely' => ['-1', []],
	'31 days'      => ['31', [[31], [31]]],
	'not set'      => ['', [[120], [120]]],
]);
