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

beforeAll(function () {
	if (!defined('MONITOR_PING_NOTIFICATION_SUBJECT')) {
		define('MONITOR_PING_NOTIFICATION_SUBJECT', 'Cacti Monitor Plugin Ping Threshold Notification');
	}

	require_once __DIR__ . '/../../poller_functions.php';
});

it('reports a failed rebooted host or notification list query as null', function () {
	monitor_test_reset_db_mocks();
	monitor_test_mock_db('db_fetch_assoc', 'plugin_monitor_uptime', false);
	monitor_test_mock_db('db_fetch_assoc', 'plugin_notification_lists', false);

	expect(getRebootedHosts())->toBeNull()
		->and(getNotificationListsMap())->toBeNull();
});

it('builds HTML and plain-text ping threshold notification intros', function () {
	[$html, $text] = buildPingNotificationIntro(0);

	expect($html)->toContain('ping latency thresholds')
		->and($text)->toContain('ping latency thresholds')
		->and($html)->toContain('every time the Device is above its threshold');

	[$htmlFreq, $textFreq] = buildPingNotificationIntro(15);

	expect($htmlFreq)->toContain('every 15 minutes')
		->and($textFreq)->toContain('every 15 minutes');
});
