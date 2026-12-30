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

require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/controller.php';

beforeEach(function () {
	$GLOBALS['__test_user_settings'] = [];
	unset($_SESSION['monitor_muted_hosts']);
});

afterEach(function () {
	unset($_SESSION['monitor_muted_hosts'], $_SESSION['sess_user_id'], $GLOBALS['__test_allowed_devices']);
	monitor_test_reset_db_mocks();
});

/**
 * Make the settings_user compare-and-swap UPDATE act on the stubbed user
 * settings, optionally letting a concurrent request change the stored list
 * just before the swap.
 *
 * @param callable|null $concurrent Run before the swap compares the stored value.
 */
function monitor_test_swap_muted_hosts(?callable $concurrent = null): void {
	monitor_test_mock_db('db_affected_rows', 'UPDATE settings_user', function ($sql, $params) use ($concurrent) {
		if ($concurrent !== null) {
			$concurrent();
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
	saveMutedHosts([3, 7]);

	// This refresh read [3, 7] before its host query; another browser then muted [7, 12].
	$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '7,12';

	unmuteUpNonTriggeredHosts([7, 12], '3,7');

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7,12')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7, 12]);
});

it('does not prune a host muted after this refresh queried host status', function () {
	$_SESSION['sess_user_id'] = 1;
	monitor_test_swap_muted_hosts();
	saveMutedHosts([7]);

	// The query saw only host 7 down; host 12 then went down and was muted elsewhere.
	$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '7,12';

	unmuteUpNonTriggeredHosts([7], '7');

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7,12')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7, 12]);
});

it('keeps the newer list when it changes just before the swap', function () {
	$_SESSION['sess_user_id'] = 1;
	saveMutedHosts([3, 7]);

	monitor_test_swap_muted_hosts(function () {
		$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '3,7,8';
	});

	unmuteUpNonTriggeredHosts([7], '3,7');

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('3,7,8')
		->and($_SESSION['monitor_muted_hosts'])->toBe([3, 7, 8]);
});

it('clears the muted hosts once every host is back up', function () {
	$_SESSION['sess_user_id'] = 1;
	monitor_test_swap_muted_hosts();
	test_set_request(['crit' => '0', 'grouping' => 'default', 'status' => '0', 'mute' => 'true']);
	$GLOBALS['__test_allowed_devices'] = [];
	saveMutedHosts([7]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = 'true';

	findDownHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('')
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('false')
		->and(get_request_var('downhosts'))->toBe('false');
});

it('keeps a mute made after an all-up host query', function () {
	$_SESSION['sess_user_id'] = 1;
	monitor_test_swap_muted_hosts();
	saveMutedHosts([7]);
	$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '7,12';
	$GLOBALS['__test_user_settings']['monitor_mute']        = 'true';

	clearRecoveredMutedHosts('7');

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7,12')
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('true')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7, 12]);
});

it('clears a list kept only in the session once every host is back up', function () {
	saveMutedHosts(range(100000, 100000 + intdiv(MONITOR_MUTED_HOSTS_MAX_LENGTH, 6)));

	clearRecoveredMutedHosts(MONITOR_MUTED_HOSTS_IN_SESSION);

	expect($_SESSION['monitor_muted_hosts'])->toBe([])
		->and($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('');
});

it('stays muted when every down host is acknowledged, whatever the page sent', function () {
	test_set_request(['crit' => '0', 'grouping' => 'default', 'status' => '0', 'mute' => 'false']);
	$GLOBALS['__test_allowed_devices'] = [['id' => '7'], ['id' => '12']];

	saveMutedHosts([7, 12]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = 'false';

	findDownHosts();

	expect(get_request_var('mute'))->toBe('true')
		->and(get_request_var('downhosts'))->toBe('true');
});

it('un-mutes when a down host is not in the muted list', function () {
	test_set_request(['crit' => '0', 'grouping' => 'default', 'status' => '0', 'mute' => 'true']);
	$GLOBALS['__test_allowed_devices'] = [['id' => '7'], ['id' => '12']];

	saveMutedHosts([7]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = 'true';

	findDownHosts();

	expect(get_request_var('mute'))->toBe('false')
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('false');
});

it('keeps the session acknowledgments of a user upgrading from the session-only list', function () {
	$_SESSION['monitor_muted_hosts'] = [7, 3];

	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('3,7')
		->and($_SESSION['monitor_muted_hosts'])->toBe([3, 7]);
});

it('does not restore session acknowledgments over a saved Un-Mute', function () {
	$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '';
	$_SESSION['monitor_muted_hosts']                        = [3, 7];

	loadMutedHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([]);
});

it('records an empty list for a user who has none yet', function () {
	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('')
		->and($_SESSION['monitor_muted_hosts'])->toBe([]);
});

/**
 * Make the settings_user INSERT IGNORE act on the stubbed user settings,
 * optionally letting a concurrent request create the setting first.
 *
 * @param callable|null $concurrent Run before the insert checks for an existing row.
 */
function monitor_test_insert_muted_hosts(?callable $concurrent = null): void {
	monitor_test_mock_db('db_execute_prepared', 'INSERT IGNORE INTO settings_user', function ($sql, $params) use ($concurrent) {
		if ($concurrent !== null) {
			$concurrent();
		}

		$GLOBALS['__test_user_settings'][$params[1]] ??= $params[2];

		return true;
	});
}

it('saves the session list once when a logged-in user upgrades', function () {
	$_SESSION['sess_user_id']        = 1;
	$_SESSION['monitor_muted_hosts'] = [7, 3];
	monitor_test_insert_muted_hosts();

	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('3,7')
		->and($_SESSION['monitor_muted_hosts'])->toBe([3, 7]);
});

it('keeps a mute saved by an overlapping request during the upgrade', function () {
	$_SESSION['sess_user_id']        = 1;
	$_SESSION['monitor_muted_hosts'] = [];

	// Another request created the setting and muted host 7 after this one found it missing.
	monitor_test_insert_muted_hosts(function () {
		$GLOBALS['__test_user_settings']['monitor_muted_hosts'] = '7';
	});

	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe('7')
		->and($_SESSION['monitor_muted_hosts'])->toBe([7]);
});

it('keeps an upgraded list too long for the setting in the session', function () {
	$hosts = range(100000, 100000 + intdiv(MONITOR_MUTED_HOSTS_MAX_LENGTH, 6));

	$_SESSION['sess_user_id']        = 1;
	$_SESSION['monitor_muted_hosts'] = $hosts;
	monitor_test_insert_muted_hosts();

	loadMutedHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe(MONITOR_MUTED_HOSTS_IN_SESSION)
		->and($_SESSION['monitor_muted_hosts'])->toBe($hosts);
});

it('does not leave the missing-setting marker in the settings cache', function () {
	$_SESSION['sess_user_config_array'] = ['monitor_muted_hosts' => MONITOR_MUTED_HOSTS_UNSET];

	expect(monitorReadMutedHosts())->toBe(MONITOR_MUTED_HOSTS_UNSET)
		->and(isset($_SESSION['sess_user_config_array']))->toBeFalse();
});

/** Answers the device query from a list of down devices (id => criticality), with the criticality condition that it holds. */
function monitor_test_down_devices(array $down): void {
	$GLOBALS['__test_allowed_devices'] = static function ($sql_where) use ($down) {
		$minimum = preg_match('/monitor_criticality >= (\d+)/', $sql_where, $found) ? (int) $found[1] : 0;

		return array_map(static fn ($id) => ['id' => (string) $id], array_keys(array_filter($down, static fn ($criticality) => $criticality >= $minimum)));
	};
}

it('keeps the acknowledgment of a down device that the criticality filter hides', function (array $down, string $muted, string $downhosts, string $mute) {
	$_SESSION['sess_user_id'] = 1;
	monitor_test_swap_muted_hosts();
	monitor_test_down_devices($down);
	saveMutedHosts([3, 7, 9]);
	$GLOBALS['__test_user_settings']['monitor_mute'] = 'true';

	// 3 is high, 7 is low, and 9 is up again.
	test_set_request(['crit' => '3', 'grouping' => 'site', 'status' => '-1', 'mute' => 'true']);
	findDownHosts();

	expect($GLOBALS['__test_user_settings']['monitor_muted_hosts'])->toBe($muted)
		->and(get_request_var('downhosts'))->toBe($downhosts)
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe($mute);
})->with([
	'both are down'             => [[3 => 3, 7 => 1], '3,7', 'true', 'true'],
	'only the hidden one'       => [[7 => 1], '7', 'false', 'true'],
	'a new visible one is down' => [[3 => 3, 7 => 1, 12 => 4], '3,7', 'true', 'false'],
	'none is down'              => [[], '', 'false', 'false'],
]);

it('keeps earlier acknowledgments when all devices of one criticality are muted', function () {
	// 3 and 12 are high; 7 and 8 are low, and only 7 was acknowledged; 9 is up again.
	monitor_test_down_devices([3 => 3, 7 => 1, 8 => 1, 12 => 4]);
	saveMutedHosts([7, 9]);

	test_set_request(['crit' => '3', 'grouping' => 'site', 'status' => '-1']);
	muteAllHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([3, 7, 12])
		->and($GLOBALS['__test_user_settings']['monitor_mute'])->toBe('true');

	test_set_request(['crit' => '-1', 'grouping' => 'site', 'status' => '-1']);
	muteAllHosts();

	expect($_SESSION['monitor_muted_hosts'])->toBe([3, 7, 8, 12]);
});
