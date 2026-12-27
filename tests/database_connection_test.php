<?php
// Run: php tests/database_connection_test.php  (exit code 0 = all passed)
// Covers the connection to parkineo's database: one for all the steps of a request, replaced when it
// was refused or lost, asked again once when the server is full, and a second one only for the log,
// which must not disturb the first.

namespace ParkingManagement {
	class ParkingManagement
	{
		public function prop(string $name): array { return $GLOBALS['config'][$name] ?? []; }
	}
}

namespace ParkingManagement\database {
	// MySQL's number for the last connection, and the waits
	function mysqli_connect_errno(): int { return $GLOBALS['errno']; }
	function usleep(int $time): void { $GLOBALS['waits'][] = $time; ($GLOBALS['meanwhile'] ?? fn() => null)(); }
}

namespace {
	[$errno, $waits] = [0, []];
	$folder = sys_get_temp_dir() . '/pkmgmt-connection-' . getmypid();
	define('WP_CONTENT_DIR', $folder);
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_DEBUG = false;

	class PKMGMT { public static function load_modules(): void {} }
	/** WordPress's, as far as a connection goes: what a query leaves on it is wiped by the next one. */
	class wpdb
	{
		public static array $opened = [];
		public static bool $refused = false;
		public bool $ready, $quiet = false;
		public ?object $dbh;
		public string $last_error = '';
		public int $insert_id = 0;
		public array $written = [];

		public function __construct(public string $user, public string $password, public string $dbname, public string $host)
		{
			$this->ready = !self::$refused;
			$this->dbh = self::$refused ? null : new stdClass();
			self::$opened[] = $this;
		}
		public function hide_errors(): void {}
		public function suppress_errors(): void { $this->quiet = true; }
		public function insert(string $table, array $row): int|false
		{
			$this->written[] = $table;
			$this->last_error = $table === 'tbl_refused' ? "Duplicate entry 'x'" : '';
			$this->insert_id = $table === 'tbl_refused' ? 0 : count($this->written) + 100;
			return $table === 'tbl_refused' ? false : 1;
		}
	}
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }

	require_once __DIR__ . '/../includes/logs.php';
	require_once __DIR__ . '/../modules/database/database.php';

	use ParkingManagement\database\database;
	use ParkingManagement\Logger;

	$n = $failed = 0;
	$check = function (string $name, mixed $got, mixed $want) use (&$n, &$failed): void {
		$n++;
		if ($got === $want)
			return;
		$failed++;
		echo "FAIL $name\n   got  ", json_encode($got), "\n   want ", json_encode($want), "\n";
	};
	$opened = function (): int {
		$count = count(wpdb::$opened);
		wpdb::$opened = [];
		return $count;
	};
	$config = [
		'info' => ['logs' => ['database' => '0', 'file' => '1']],
		'database' => ['host' => 'db', 'port' => '3306', 'name' => 'orders', 'user' => 'site', 'password' => 'one'],
	];

	// Shared by all the steps
	$first = database::connect();
	$check('opened with the settings', [$first->user, $first->password, $first->dbname, $first->host, $first->quiet], ['site', 'one', 'orders', 'db:3306', true]);
	for ($i = 0; $i < 20; $i++)
		$check('same connection', database::connect() === $first, true);
	$check('opened once', $opened(), 1);

	// A failed query is not a lost connection
	$first->insert('tbl_refused', []);
	$check('kept after a refused query', [database::connect() === $first, $first->last_error], [true, "Duplicate entry 'x'"]);

	// The log
	Logger::info('test', 'a line');
	$check('log in files only: no connection', $opened(), 0);
	$config['info']['logs']['database'] = '1';
	(new ReflectionProperty(Logger::class, 'info'))->setValue(null, []); // read once per request
	$first->insert('tbl_refused', []);
	Logger::error('test', 'after a refused query');
	Logger::error('test', 'again');
	$check('the error is still there', $first->last_error, "Duplicate entry 'x'");
	$first->insert('tbl_order', []);
	$id = $first->insert_id;
	Logger::info('test', 'after a new row');
	$check('the new id is still there', $first->insert_id, $id);
	$log = wpdb::$opened[0] ?? null;
	$check('log in the database: one connection of its own', [$opened(), $log === $first, $log?->written], [1, false, ['tbl_logs', 'tbl_logs', 'tbl_logs']]);
	$check('the shared one is not replaced', database::connect() === $first, true);

	// Lost, then refused, then back
	$first->dbh = null;
	$check('lost: not taken for an answer', [is_int(database::failure($first)), database::isGone($first)], [true, true]);
	wpdb::$refused = true;
	$second = database::connect();
	$check('lost: replaced', [$second === $first, $second->ready, is_int(database::failure($second))], [false, false, true]);
	$check('refused: asked again', database::connect() === $second, false);
	wpdb::$refused = false;
	$third = database::connect();
	$check('back: shared again', [$third->ready, database::failure($third), database::connect() === $third], [true, null, true]);
	foreach ([0 => false, 1062 => false, 1317 => false, 3024 => false, 2006 => true, 2013 => true, 4031 => true] as $errno => $gone)
		$check("error $errno: " . ($gone ? 'cut' : 'still there'), database::isGone($third), $gone);
	$errno = 0;
	$check('no other connection', $opened(), 3);

	// Full: asked again once per request, and only then
	$check('no wait until now', $waits, []);
	foreach ([1045, 2002, 1040] as $errno) {
		wpdb::$refused = true;
		$first->dbh = $second->dbh = $third->dbh = null;
		$opened();
		$tries = [];
		foreach ([1, 2, 3] as $i) {
			database::connect();
			$tries[] = $opened();
		}
		$check("refused with $errno", [$tries, $waits], $errno === 1040 ? [[2, 1, 1], [200000]] : [[1, 1, 1], []]);
	}
	(new ReflectionProperty(database::class, 'waited'))->setValue(null, false); // another request
	$meanwhile = function (): void { wpdb::$refused = false; };
	$check('a place is free the second time', [database::connect()->ready, database::connect() === database::connect(), $opened()], [true, true, 2]);

	// Other settings, as after saving the settings page
	$config['database']['password'] = 'two';
	$check('new settings: new connection', [database::connect()->password, database::connect() === database::connect(), $opened()], ['two', true, 1]);
	$config['database']['password'] = '';
	$check('a setting is missing', [database::connect(), database::connectApart(), database::getError()['code'], $opened()], [false, false, '0002', 0]);

	foreach (array_reverse(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST), false)) as $file)
		$file->isDir() ? rmdir($file) : unlink($file);
	rmdir($folder);
	echo $failed ? "$failed of $n failed\n" : "All tests passed ($n checks)\n";
	exit($failed ? 1 : 0);
}
