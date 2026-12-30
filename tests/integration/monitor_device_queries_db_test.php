<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Device queries of the Monitor page against a real database. Skipped unless
 * the CACTI_E2E_DB_* variables that CI sets are present.
 */

beforeAll(function () {
	if (!function_exists('syslog_db_fetch_assoc_prepared')) {
		// The syslog plugin's reader, with the result that it gives for a failed query.
		function syslog_db_fetch_assoc_prepared($sql, $params = []) {
			try {
				return monitor_test_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
			} catch (PDOException $e) {
				return [];
			}
		}
	}

	require_once dirname(__DIR__, 2) . '/includes/functions.php';
	require_once dirname(__DIR__, 2) . '/includes/controller.php';
	require_once dirname(__DIR__, 2) . '/includes/render.php';
});

/**
 * Runs a statement on one connection to the database that CI prepares.
 *
 * @param string            $sql    SQL text
 * @param array<int, mixed> $params Bound values
 *
 * @return PDOStatement
 */
function monitor_test_query(string $sql, array $params = []): PDOStatement {
	static $pdo = null;

	$pdo ??= new PDO(
		'mysql:host=' . getenv('CACTI_E2E_DB_HOST') . ';port=' . (getenv('CACTI_E2E_DB_PORT') ?: '3306') . ';dbname=' . getenv('CACTI_E2E_DB_NAME'),
		(string) getenv('CACTI_E2E_DB_USER'),
		(string) getenv('CACTI_E2E_DB_PASS'),
		[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
	);

	$statement = $pdo->prepare($sql);
	$statement->execute($params);

	return $statement;
}

beforeEach(function () {
	if (getenv('CACTI_E2E_DB_HOST') === false) {
		$this->markTestSkipped('Set CACTI_E2E_DB_HOST to run the database tests.');
	}

	monitor_test_reset_db_mocks();
	$GLOBALS['__test_config_options'] = ['auth_method' => '0'];

	// Temporary tables hide the real ones on this connection only.
	foreach ([
		'host'             => "id INT PRIMARY KEY, description VARCHAR(150) NOT NULL, location VARCHAR(40) NOT NULL DEFAULT '', status TINYINT NOT NULL DEFAULT 3, disabled CHAR(2) NOT NULL DEFAULT '', deleted CHAR(2) NOT NULL DEFAULT '',
			monitor CHAR(3) NOT NULL DEFAULT 'on', monitor_criticality TINYINT NOT NULL DEFAULT 0, availability_method SMALLINT NOT NULL DEFAULT 2, snmp_version TINYINT NOT NULL DEFAULT 2, host_template_id INT NOT NULL DEFAULT 0",
		'host_template'    => 'id INT PRIMARY KEY, name VARCHAR(100) NOT NULL',
		'thold_data'       => "id INT PRIMARY KEY, host_id INT NOT NULL, thold_enabled CHAR(3) NOT NULL DEFAULT 'on', thold_alert INT NOT NULL DEFAULT 0, thold_fail_count INT NOT NULL DEFAULT 0, thold_fail_trigger INT NOT NULL DEFAULT 1,
			bl_alert INT NOT NULL DEFAULT 0, bl_fail_count INT NOT NULL DEFAULT 0, bl_fail_trigger INT NOT NULL DEFAULT 1",
		'graph_tree_items' => 'id INT PRIMARY KEY, graph_tree_id INT NOT NULL, host_id INT NOT NULL',
		'syslog_logs'      => 'seq INT AUTO_INCREMENT PRIMARY KEY, logtime TIMESTAMP NOT NULL, logmsg VARCHAR(1024) NOT NULL, host VARCHAR(64) NOT NULL',
	] as $name => $columns) {
		monitor_test_query("CREATE OR REPLACE TEMPORARY TABLE $name ($columns)");
	}
});

afterEach(function () {
	monitor_test_reset_db_mocks();
	unset($GLOBALS['__test_allowed_devices']);
	$GLOBALS['__test_config_options'] = [];
});

it('counts only down or triggered devices of the chosen criticality', function (array $filter, array $expected) {
	// 1 up/high, 2 down/high, 3 down/low, 4 up and triggered/high, 5 up and triggered/low
	monitor_test_query("INSERT INTO host (id, description, status, monitor_criticality) VALUES (1,'a',3,3), (2,'b',1,3), (3,'c',1,1), (4,'d',3,3), (5,'e',3,1)");
	monitor_test_query('INSERT INTO thold_data (id, host_id, thold_alert, thold_fail_count) VALUES (1, 4, 1, 1), (2, 5, 1, 1)');

	$fetch = static fn ($sql, $params = []) => monitor_test_query($sql, $params ?? []);

	monitor_test_mock_db('db_fetch_cell', '', static fn ($sql) => (string) $fetch($sql)->fetchColumn());
	monitor_test_mock_db('db_fetch_assoc', '', static fn ($sql) => $fetch($sql)->fetchAll(PDO::FETCH_ASSOC));
	$GLOBALS['__test_allowed_devices'] = static fn ($sql_where) => $fetch("SELECT h.id FROM host AS h WHERE $sql_where")->fetchAll(PDO::FETCH_ASSOC);

	test_set_request($filter + ['crit' => '-1', 'grouping' => 'site', 'status' => '-1']);

	expect(getHostsDownOrTriggeredByPermission(false))->toBe($expected);
})->with([
	'any criticality'                 => [[], [2, 3]],
	'high and above'                  => [['crit' => '3'], [2]],
	'mission critical'                => [['crit' => '4'], []],
	'any criticality, triggered too'  => [['status' => '1'], [2, 3, 4, 5]],
	'high and above, triggered too'   => [['crit' => '3', 'status' => '1'], [2, 4]],
]);

it('finds no device for a tree filter or a threshold filter that matches none', function (array $filter, array $listed, array $down) {
	// 1 up and 2 down on tree 3, no threshold is triggered
	monitor_test_query("INSERT INTO host (id, description, status) VALUES (1,'a',3), (2,'b',1)");
	monitor_test_query('INSERT INTO graph_tree_items (id, graph_tree_id, host_id) VALUES (1, 3, 1), (2, 3, 2), (3, 4, 0)');

	// Like core, the readers return NULL when GROUP_CONCAT() has no rows.
	$cell = static fn ($sql, $params = []) => monitor_test_query($sql, $params ?? [])->fetchColumn();
	monitor_test_mock_db('db_fetch_cell', '', $cell);
	monitor_test_mock_db('db_fetch_cell_prepared', '', $cell);
	$GLOBALS['__test_allowed_devices'] = static fn ($sql_where) => monitor_test_query("SELECT h.id FROM host AS h WHERE $sql_where")->fetchAll(PDO::FETCH_ASSOC);

	test_set_request($filter + ['grouping' => 'tree', 'tree' => '-1', 'crit' => '-1', 'status' => '-1', 'rfilter' => '', 'events' => '']);

	$sql_where = $sql_join = '';
	renderWhereJoin($sql_where, $sql_join);

	expect(monitor_test_query("SELECT DISTINCT h.id FROM host AS h $sql_join $sql_where ORDER BY h.id")->fetchAll(PDO::FETCH_COLUMN))->toEqual($listed)
		->and(getHostsDownOrTriggeredByPermission(false))->toBe($down);
})->with([
	'tree with devices'                          => [['tree' => '3'], [1, 2], [2]],
	'tree without devices'                       => [['tree' => '4'], [], [2]],
	'Non-Tree Devices, every device on a tree'   => [['tree' => '-2'], [], [2]],
	'status filter, no threshold is triggered'   => [['grouping' => 'site', 'status' => '1'], [1, 2], [2]],
]);

it('lists devices without a template when grouping by template', function (string $template, array $expected) {
	monitor_test_query("INSERT INTO host_template VALUES (5, 'Router')");
	monitor_test_query("INSERT INTO host (id, description, host_template_id) VALUES (1,'a',5), (2,'b',0), (3,'c',77)");

	$ids = null;
	monitor_test_mock_db('db_fetch_assoc', 'host_template_name', static function ($sql) use (&$ids) {
		$ids = monitor_test_query($sql)->fetchAll(PDO::FETCH_COLUMN);
		sort($ids);

		return [];
	});

	test_set_request(['grouping' => 'template', 'template' => $template, 'view' => 'default', 'rows' => '50', 'page' => '1', 'crit' => '-1', 'status' => '-1']);
	renderTemplate();

	expect($ids)->toEqual($expected);
})->with([
	'all templates'         => ['', [1, 2, 3]],
	'non-templated devices' => ['0', [2]],
	'one template'          => ['5', [1]],
	'both'                  => ['0,5', [1, 2]],
]);

it('keeps the meaning of a template choice that an older release saved', function (string $template, array $expected, array $selected) {
	monitor_test_query("INSERT INTO host_template VALUES (5, 'Router')");
	monitor_test_query("INSERT INTO host (id, description, host_template_id) VALUES (1,'a',5), (2,'b',0)");

	$ids = null;
	monitor_test_mock_db('db_fetch_assoc', 'host_template_name', static function ($sql) use (&$ids) {
		$ids = monitor_test_query($sql)->fetchAll(PDO::FETCH_COLUMN);
		sort($ids);

		return [];
	});
	monitor_test_mock_db('db_fetch_cell_prepared', 'properties', json_encode(['vars' => ['grouping' => 'template', 'template' => $template]]));

	test_set_request(['dashboard' => '7', 'view' => 'default', 'rows' => '50', 'page' => '1', 'crit' => '-1', 'status' => '-1', 'rfilter' => '']);
	loadDashboardSettings();
	renderTemplate();

	expect($ids)->toEqual($expected)
		->and(monitorGetSelectedTemplates())->toBe($selected);
})->with([
	'-2, Non-Templated Devices' => ['-2', [2], ['0']],
	'-1, All Templates'         => ['-1', [1, 2], []],
	'one template'              => ['5', [1], ['5']],
]);

it('shows the syslog messages of the last hour', function () {
	$base = sys_get_temp_dir() . '/monitor-syslog-' . uniqid();
	mkdir($base . '/plugins/syslog/includes', 0777, true);
	touch($base . '/plugins/syslog/includes/database.php');
	touch($base . '/plugins/syslog/setup.php');

	monitor_test_query("INSERT INTO syslog_logs (logtime, logmsg, host) VALUES
		(NOW() - INTERVAL 5 MINUTE, 'link down', 'sw1'), (NOW() - INTERVAL 2 HOUR, 'old', 'sw1'), (NOW(), 'other', 'sw2')");

	$rows = monitorSyslogRecentForHost(['hostname' => 'sw1'], ['base_path' => $base]);

	expect(array_column($rows, 'message'))->toBe(['link down']);
});
