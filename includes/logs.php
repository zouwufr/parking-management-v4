<?php

namespace ParkingManagement;

use ParkingManagement\database\database;
use mysqli;
use PKMGMT;
use Throwable;
use wpdb;

/**
 * Logs hold what an investigation needs (time, action, order number, car park, amount, error code),
 * never a customer's details, a password, a session or a key: tests/logs_test.php checks it.
 */
class Logger
{
	private const logDirectory = WP_CONTENT_DIR . DS . 'logs' . DS . 'parking-management';
	private static bool|wpdb $conn = false;
	private static bool $useDatabase;
	private static bool $useFile;

	private static array $info;
	private static bool $configuring = false;

	public static function log(string $type, string $action, mixed $message): void
	{
		$date = date('Y-m-d H:i:s');
		$serializedMessage = self::serializeMessage($message);
		$logEntry = "[$date] [$type] [$action] - $serializedMessage";

		$firstOfTheDay = self::logToFile($logEntry);
		self::config();
		if (self::$useDatabase)
			self::logToDatabase($date, $type, $action, $serializedMessage);
		if ($firstOfTheDay)
			self::cleanOldLogs();
	}

	/**
	 * What went wrong and where, without the values: the messages of MySQL, AWS and the payment
	 * providers repeat what they refuse (a name, an email address). The ones of this plugin don't.
	 */
	public static function reason(Throwable|wpdb $failure): string
	{
		if ($failure instanceof wpdb) {
			$code = $failure->dbh instanceof mysqli ? mysqli_errno($failure->dbh) : 'unknown';
			// Without a code, WordPress refused before MySQL did: its message only names the columns
			return $code === 0 ? $failure->last_error : "MySQL error $code";
		}
		$own = preg_match('#^' . preg_quote(dirname(__DIR__), '#') . '/(includes|modules)/#', $failure->getFile());
		return ($own ? $failure->getMessage() : $failure::class . ' ' . $failure->getCode())
			. ' (' . basename($failure->getFile()) . ':' . $failure->getLine() . ')';
	}

	public static function error(string $action, mixed $message): void
	{
		self::log('error', $action, $message);
	}

	public static function info(string $action, mixed $message): void
	{
		self::log('info', $action, $message);
	}

	public static function debug(string $action, mixed $message): void
	{
		if (PKMGMT_DEBUG)
			self::log('debug', $action, $message);
	}

	public static function warning(string $action, mixed $message): void
	{
		self::log('warning', $action, $message);
	}

	private static function config(): void
	{
		// Re-entrancy guard: database::connect() logs an error on failure, which
		// re-enters this method - without this guard an unconfigured database causes
		// unbounded recursion (Logger::log -> config -> connect -> Logger::error -> log -> ...).
		if (self::$configuring) {
			return;
		}
		self::$configuring = true;

		PKMGMT::load_modules();
		if (empty(self::$info)) {
			$pm = getParkingManagementInstance();
			self::$info = $pm->prop('info');
		}
		if (empty(self::$useDatabase))
			self::$useDatabase = self::$info['logs']['database'] == '1';
		if (empty(self::$useFile))
			self::$useFile = self::$info['logs']['file'] == '1';
		// Apart: a line is often written between a query and the reading of its error or its new id
		if (self::$useDatabase && !self::$conn)
			self::$conn = database::connectApart();
		if (self::$useFile && !is_dir(self::logDirectory)) {
			mkdir(self::logDirectory, 0755, true);
		}
		if (self::$useFile && !file_exists(self::logDirectory . DS . 'index.php')) {
			// Add index.php file to prevent directory listing
			$fileContent = "<?php\n// Silence is golden.";
			file_put_contents(self::logDirectory . DS . 'index.php', $fileContent);
		}
		if (self::$useFile && !file_exists(self::logDirectory . DS . '.htaccess')) {
			// Add .htaccess file to prevent reading file from directory
			$fileContent = "order deny,allow\ndeny from all";
			file_put_contents(self::logDirectory . DS . '.htaccess', $fileContent);
		}

		self::$configuring = false;
	}

	private static function serializeMessage($message): string
	{
		if (is_string($message)) {
			return $message;
		} else {
			return print_r($message, true);
		}
	}

	/** @return bool whether this is the first line of the day */
	private static function logToFile($logEntry): bool
	{
		if (!is_dir(self::logDirectory))
			mkdir(self::logDirectory, 0755, true);

		$filename = self::logDirectory . DS . date('Y-m-d') . '.log';
		$firstOfTheDay = !file_exists($filename);
		return file_put_contents($filename, $logEntry . PHP_EOL, FILE_APPEND) !== false && $firstOfTheDay;
	}

	private static function logToDatabase($date, $type, $action, $message): void
	{
		self::$conn->insert('tbl_logs', ['date'=>$date, 'ip'=>'', 'type'=>$type, 'action'=>$action, 'message'=>$message]);
	}

	/**
	 * Deletes nothing unless the settings say after how many days, in "keep_days". The older
	 * "retention" setting is not read: every website has one, from when it did nothing.
	 */
	private static function cleanOldLogs(): void
	{
		$days = self::$info['logs']['keep_days'] ?? '';
		if (!ctype_digit((string)$days) || (int)$days < 1) {
			return;
		}
		$oldest = date('Y-m-d', strtotime("-$days days"));
		foreach (glob(self::logDirectory . DS . '????-??-??.log') ?: [] as $file) {
			if (basename($file, '.log') < $oldest) {
				unlink($file);
			}
		}
		if (self::$useDatabase) {
			self::$conn->query(self::$conn->prepare("DELETE FROM `tbl_logs` WHERE `date` < %s", [$oldest]));
		}
	}
}
