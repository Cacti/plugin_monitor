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
	unset($_SESSION['monitor_muted_hosts'], $_SESSION['sess_user_id'], $GLOBALS['__test_allowed_devices']);
	monitor_test_reset_db_mocks();
});

/**
 * Make the settings_user compare-and-swap UPDATE act on the stubbed user
 * settings, optionally letting a concurrent request change the stored list
 * just before each swap.
 *
 * @param callable|null $concurrent Called with the attempt number before each swap.
 */
function monitor_test_swap_muted_hosts(?callable $concurrent = null): void {
	$attempt = 0;

	monitor_test_mock_db('db_affected_rows', 'UPDATE settings_user', function ($sql, $params) use (&$attempt, $concurrent) {
		if ($concurrent !== null) {
			$concurrent(++$attempt);
		}

		if (($GLOBALS['__test_user_settings'][$params[2]] ?? null) !== $params[3]) {
			return 0;
		}

		$GLOBALS['__test_user_settings'][$params[2]] = $params[0];

		return 1;
	});
}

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

it('prunes a list kept only in the session from the session copy', function () {
	$hosts = range(100000, 100000 + intdiv(MONITOR_MUTED_HOSTS_MAX_LENGTH, 6));

	saveMutedHosts($hosts);
	unmuteUpNonTriggeredHosts([100000, 100001]);

	expect($_SESSION['monitor_muted_hosts'])->toBe([100000, 100001])
		->and($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('100000,100001');
});

it('does not let an older refresh overwrite a newer mute when hosts recover', function () {
	$_SESSION['sess_user_id'] = 1;
	monitor_test_swap_muted_hosts();

	// This refresh loaded [3, 7]; another browser then muted [7, 12].
	saveMutedHosts([3, 7]);
	$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '7,12';

	unmuteUpNonTriggeredHosts([7, 12]);

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7,12')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7, 12]);
});

it('prunes again from the newer list when the swap loses a race', function () {
	$_SESSION['sess_user_id'] = 1;
	saveMutedHosts([3, 7, 12]);

	monitor_test_swap_muted_hosts(function ($attempt) {
		if ($attempt === 1) {
			$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '3,7,8';
		}
	});

	unmuteUpNonTriggeredHosts([7, 8]);

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7,8')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7, 8]);
});

it('reloads the stored list without writing after repeated conflicts', function () {
	$_SESSION['sess_user_id'] = 1;
	saveMutedHosts([3, 7]);

	monitor_test_swap_muted_hosts(function ($attempt) {
		$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '3,7,' . (100 + $attempt);
	});

	unmuteUpNonTriggeredHosts([7]);

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('3,7,' . (100 + MONITOR_MUTED_HOSTS_SWAP_ATTEMPTS))
		->and($_SESSION['monitor_muted_hosts'])->toBe([3, 7, 100 + MONITOR_MUTED_HOSTS_SWAP_ATTEMPTS]);
});

it('uses the stored mute flag when every down host is already muted', function ($stored) {
	test_set_request(['crit' => '0', 'grouping' => 'default', 'status' => '0', 'mute' => 'false']);
	$GLOBALS['__test_allowed_devices'] = [['id' => '7'], ['id' => '12']];

	saveMutedHosts([7, 12]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = $stored;

	findDownHosts();

	expect(get_request_var('mute'))->toBe($stored);
})->with(['muted in another browser' => 'true', 'not muted' => 'false']);

it('un-mutes when a down host is not in the muted list', function () {
	test_set_request(['crit' => '0', 'grouping' => 'default', 'status' => '0', 'mute' => 'true']);
	$GLOBALS['__test_allowed_devices'] = [['id' => '7'], ['id' => '12']];

	saveMutedHosts([7]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = 'true';

	findDownHosts();

	expect(get_request_var('mute'))->toBe('false')
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('false');
});
