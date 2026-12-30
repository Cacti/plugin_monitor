<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/functions.php';
	require_once dirname(__DIR__, 2) . '/includes/controller.php';
	require_once dirname(__DIR__, 2) . '/includes/render.php';
});

it('shows the SNMP uptime in the device detail', function (int $uptime, bool $shown) {
	monitor_test_reset_db_mocks();
	$GLOBALS['icolorsdisplay'] = [3 => 'Up'];

	$html = monitorPanelHostInfo([
		'status'                 => 3,
		'real_status'            => 3,
		'site_id'                => 0,
		'host_template_id'       => 0,
		'description'            => 'core1',
		'hostname'               => 'core1.example.com',
		'location'               => '',
		'snmp_sysUpTimeInstance' => $uptime,
	], [3 => 'deviceUp']);

	expect(str_contains($html, 'SNMP Uptime'))->toBe($shown);
})->with(['known' => [8640000, true], 'unknown' => [0, false]]);
