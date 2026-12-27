<?php

namespace ParkingManagement\database;

use mysqli;
use ParkingManagement\Logger;
use wpdb;

class database {

	/** The server takes no more connections: in all, of this login, or by its quota. */
	private const FULL = [1040, 1203, 1226];
	/** The connection was cut: 4031 is MySQL's own number, since 8.0.24. */
	private const LOST = [2006, 2013, 4031];

	private static array $error = [];
	/** Connection of this request, and the settings that it was opened with. */
	private static ?wpdb $shared = null;
	private static array $shared_settings = [];
	/** Whether this request has already waited for a full server. */
	private static bool $waited = false;

	// TODO: Add a test connection
	/**
	 * The connection that all the steps of a request share: a server only takes so many. Another
	 * step may use it next, so what a query leaves on it (`last_error`, `insert_id`) is read at once.
	 * One that was refused or lost is replaced.
	 */
	public static function connect(): bool|wpdb
	{
		$settings = self::settings();
		if ($settings === null)
			return false;
		if (self::$shared !== null && self::isConnected(self::$shared) && self::$shared_settings === $settings)
			return self::$shared;
		self::$shared = self::open($settings);
		self::$shared_settings = $settings;
		// Asked again once per request. No query has left yet, so nothing can be written twice
		if (!self::$waited && !self::isConnected(self::$shared) && in_array(self::errno(self::$shared), self::FULL, true)) {
			self::$waited = true;
			usleep(200000);
			self::$shared = self::open($settings);
		}
		return self::$shared;
	}

	/** A connection of its own, for what must leave no trace on the shared one. */
	public static function connectApart(): bool|wpdb
	{
		$settings = self::settings();
		return $settings === null ? false : self::open($settings);
	}

	/** The settings, null when one is missing. */
	private static function settings(): ?array
	{
		$pm = getParkingManagementInstance();
		if (!$pm) {
			self::$error = array(
				'code' => '0001',
				'message' => 'fail to get Parking management instance'
			);
			Logger::error("database.connect", self::$error);
			return null;
		}
		$database = $pm->prop('database');
		if (empty($database)
			|| (!array_key_exists('host', $database)) || empty($database['host'])
			|| (!array_key_exists('port', $database)) || empty($database['port'])
			|| (!array_key_exists('name', $database)) || empty($database['name'])
			|| (!array_key_exists('user', $database)) || empty($database['user'])
			|| (!array_key_exists('password', $database)) || empty($database['password'])
		)
		{
			self::$error = array(
				'code' => '0002',
				'message' => 'Database configuration error',
			);
			Logger::error("database.connect", self::$error);
			return null;
		}
		return $database;
	}

	private static function open(array $database): wpdb
	{
		$dsn = new wpdb($database['user'], $database['password'], $database['name'], "{$database['host']}:{$database['port']}" );
		$dsn->hide_errors();
		// WordPress would write the whole refused query to the server's log
		$dsn->suppress_errors();

		return $dsn;
	}

	/** WordPress gives an object even when the server refused, and drops its `dbh` when it can't connect again. */
	private static function isConnected(wpdb $conn): bool
	{
		return $conn->ready && !empty($conn->dbh);
	}

	/**
	 * Whether $table has $column, cached per request. Lets new columns be written
	 * only once the matching SQL migration has run on that booking database, so a
	 * plugin deployed ahead of the migration keeps taking bookings.
	 */
	public static function hasColumn(wpdb $conn, string $table, string $column): bool
	{
		static $cache = [];
		$key = $conn->dbname . '.' . $table . '.' . $column;
		if (!array_key_exists($key, $cache)) {
			$cache[$key] = (bool)$conn->get_var($conn->prepare("SHOW COLUMNS FROM `$table` LIKE %s", [$column]));
		}
		return $cache[$key];
	}

	/**
	 * Name of a MySQL lock, the same for every website that books in these tables. A checksum:
	 * the server's lists show these names.
	 */
	public static function lockName(string $subject): string
	{
		return 'pkmgmt_' . substr(hash('sha256', $subject), 0, 40);
	}

	/** MySQL's number of the last failure: of the query, or of the connection when there is none. */
	public static function errno(wpdb $conn): int
	{
		return $conn->dbh instanceof mysqli ? mysqli_errno($conn->dbh) : mysqli_connect_errno();
	}

	/** MySQL's number when the last query failed or never left, null when it worked. */
	public static function failure(wpdb $conn): ?int
	{
		return self::isConnected($conn) && $conn->last_error === '' ? null : self::errno($conn);
	}

	/** Whether there is no connection any more, or never was: any other failure leaves it working. */
	public static function isGone(wpdb $conn): bool
	{
		return !self::isConnected($conn) || in_array(self::errno($conn), self::LOST, true);
	}

	public static function getError(): array
	{
		return self::$error;
	}


}
