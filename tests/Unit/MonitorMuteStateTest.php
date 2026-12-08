<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The muted-host list must survive a stale session write: Cacti's database
 * session handler does not lock, so an overlapping monitor request can
 * replace the session with one that has no muted hosts.
 */

require_once dirname(__DIR__, 2) . '/includes/controller.php';

afterEach(function () {
	unset($_SESSION['monitor_muted_hosts']);
});

it('restores the muted hosts from the user setting when the session copy was lost', function () {
	saveMutedHosts(['12', 3, '7']);

	$_SESSION['monitor_muted_hosts'] = [];

	loadMutedHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([3, 7, 12]);
});

it('keeps the alarm muted while the same hosts stay down', function () {
	saveMutedHosts([3, 7]);
	$_SESSION['monitor_muted_hosts'] = [];
	loadMutedHosts();

	unmuteUpNonTriggeredHosts([3, 7]);

	expect(array_diff([3, 7], $_SESSION['monitor_muted_hosts']))->toBe([]);
});

it('forgets recovered hosts so they alarm again if they go back down', function () {
	saveMutedHosts([3, 7, 12]);

	unmuteUpNonTriggeredHosts([7]);
	$_SESSION['monitor_muted_hosts'] = [];
	loadMutedHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([7]);
});

it('clears the stored list on un-mute', function () {
	saveMutedHosts([3]);

	unmuteAllHosts();
	loadMutedHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([])
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('false');
});

it('falls back to the session when the list is too long for the user setting', function () {
	$hosts = range(100000, 100000 + intdiv(MONITOR_MUTED_HOSTS_MAX_LENGTH, 6));

	saveMutedHosts($hosts);
	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe(MONITOR_MUTED_HOSTS_IN_SESSION)
		->and($_SESSION['monitor_muted_hosts'])->toBe($hosts);
});
