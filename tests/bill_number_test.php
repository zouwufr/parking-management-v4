<?php
// Run: php tests/bill_number_test.php  (exit code 0 = all passed)
// Covers Booking\Order's bill numbers: one daily series per airport, shared with parkineo.com,
// never the same number twice, whatever is deleted or booked at the same moment. The database
// is a fake that knows the few queries used here.

namespace ParkingManagement {
	class Logger
	{
		public static array $errors = [];

		public static function __callStatic(string $level, array $args): void
		{
			if ($level === 'error') {
				self::$errors[] = $args[0];
			}
		}
	}
	class ParkingManagement {}
	class Booked { public static function is(): bool { return false; } }
	class Price
	{
		public function getPrice(): array { return ['total' => 45, 'nb_jour' => 3]; }
		public function usedPassengers(): int { return 1; }
		public function usedLegacyGrid(): array { return []; }
	}
	class Payment
	{
		public function setSite(): void {}
		public function setOrderId(): void {}
	}
	enum PaymentID: int { case STRIPE = 12; }
}

namespace Booking {
	/** The clock of the tests. */
	function time(): int { return $GLOBALS['now']; }
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object { return $GLOBALS['conn']; }
		public static function hasColumn(): bool { return false; }
	}
}

namespace {
	const DS = '/';
	const ARRAY_A = 'ARRAY_A';
	class wpdb
	{
		public string $last_error = '';
		public int $insert_id = 0;
		public array $orders = [];
		/** tbl_compteur_facture, null = no such table. */
		public ?array $counters = [];
		/** Called once, just before the next number is taken: another site booking at that moment. */
		public ?Closure $meanwhile = null;
		private int $lastId = 0;
		private int $lastInsertId = 0;

		public function prepare(string $sql, array $args = []): string
		{
			return vsprintf(str_replace('%s', "'%s'", $sql), $args);
		}

		public function query(string $sql): int|false
		{
			if (preg_match("/^UPDATE `tbl_commande` SET `facture_id` = '(\w+)', .* `id_commande` = (\d+) /s", $sql, $m)) {
				$this->orders[$m[2]] = ['facture_id' => $m[1], 'paye' => 45, 'status' => 2, 'paiement_id' => 12] + $this->orders[$m[2]];
				return 1;
			}
			$first = preg_match("/^INSERT IGNORE INTO `tbl_compteur_facture` \(`prefixe`, `dernier`\)\s+SELECT '(\w+)', .* WHERE LEFT\(`facture_id`, 11\) = '\\1' AND/s", $sql, $m);
			if (!$first && !preg_match("/^UPDATE `tbl_compteur_facture` SET `dernier` = LAST_INSERT_ID\(`dernier` \+ 1\) WHERE `prefixe` = '(\w+)'$/", $sql, $m)) {
				throw new LogicException("unexpected query: $sql");
			}
			if ($meanwhile = $this->meanwhile) {
				$this->meanwhile = null;
				$meanwhile($first ? 'first of the day' : 'next');
			}
			if ($this->counters === null) {
				$this->last_error = "Table 'tbl_compteur_facture' doesn't exist";
				return false;
			}
			if ($first) {
				if (isset($this->counters[$m[1]])) {
					return 0;
				}
				$given = array_filter(array_column($this->orders, 'facture_id'), static fn(string $n): bool => preg_match("/^$m[1]\d{3}$/", $n) === 1);
				$this->counters[$m[1]] = max([0, ...array_map(static fn(string $n): int => (int)substr($n, 11), $given)]);
				return 1;
			}
			if (!isset($this->counters[$m[1]])) {
				return 0;
			}
			$this->lastInsertId = ++$this->counters[$m[1]];
			return 1;
		}

		public function get_var(string $sql): ?string
		{
			return $sql === 'SELECT LAST_INSERT_ID()' ? (string)$this->lastInsertId : null;
		}

		public function get_row(string $sql, string $output = ''): ?array
		{
			return preg_match('/^SELECT `(?:facture_id|resauuid)` ?.* `id_commande` = (\d+)$/s', $sql, $m) ? $this->orders[$m[1]] ?? null : null;
		}

		public function insert(string $table, array $row): int
		{
			$this->insert_id = $this->lastInsertId = ++$this->lastId;
			$this->orders[$this->lastId] = $row + ['facture_id' => 'NUL000000000', 'paye' => 0, 'paiement_id' => 0, 'date_paiement' => '', 'annulation' => 0];
			return 1;
		}

		public function update(string $table, array $values, array $where): int
		{
			$this->orders[$where['id_commande']] = $values + $this->orders[$where['id_commande']];
			return 1;
		}
	}
	function __(string $text, string $domain = ''): string { return $text; }
	function wp_unslash(mixed $value): mixed { return $value; }
	function current_time(string $format): string { return date($format); }
	function sansAccent(string $text): string { return $text; }
	function latin1Text(mixed $text): mixed { return $text; }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }

	foreach (glob(__DIR__ . '/../modules/booking/types/*.php') as $file) {
		require_once $file;
	}
	eval('namespace Booking; class MovedParking { public string $state = ""; public bool $table = false; public static function of(): self { return new self(); } public function isOpen(): bool { return true; } public function isBlocked(): bool { return false; } }');
	require __DIR__ . '/../modules/booking/includes/order_link.php';
	require __DIR__ . '/../modules/booking/includes/order.php';

	use Booking\Order;
	use ParkingManagement\Logger;
	use ParkingManagement\PaymentID;

	eval('namespace Booking; class Site { public static function find($id): array { return ["airport" => $id]; } public static function defaultSite(): array { return ["airport" => "orly"]; } }');

	$_SERVER += ['HTTP_REFERER' => 'https://example.com/', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'test'];
	$failures = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures): void {
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s: got %s, expected %s\n", $label, json_encode($got), json_encode($expected));
		}
	};
	$book = static function (string $airport = 'orly'): int {
		$_POST = ['site_id' => $airport, 'depart' => '2027-01-12 10:00', 'retour' => '2027-01-14 10:00', 'pays' => '1'];
		return (new Order())->create('3');
	};
	$number = static fn(int $id): string => $GLOBALS['conn']->orders[$id]['facture_id'];

	/** What parkineo.com does for its own orders, with the same table. */
	$parkineo = static function (string $prefix) use (&$conn): string {
		$conn->counters[$prefix] = ($conn->counters[$prefix] ?? 0) + 1;
		$conn->insert('tbl_commande', ['facture_id' => $prefix . sprintf('%03d', $conn->counters[$prefix])]);
		return end($conn->orders)['facture_id'];
	};
	$at = static function (string $utc): void { $GLOBALS['now'] = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
	$at('2026-12-26 10:00:00');

	$conn = new wpdb();
	$first = $book();
	$second = $book();
	$check('the first booking of the day starts the series', [$number($first), $number($second)], ['ORY20261226001', 'ORY20261226002']);
	$check('each airport has its own series', $number($book('roissy')), 'CDG20261226001');
	$check('parkineo.com goes on with the same series', $parkineo('ORY20261226'), 'ORY20261226003');
	$check('and so does the next site', $number($book()), 'ORY20261226004');

	unset($conn->orders[$second]);
	$check('order deleted: its number is not given again', $number($book()), 'ORY20261226005');
	array_pop($conn->orders);
	$check('last order deleted', $number($book()), 'ORY20261226006');

	$other = null;
	$conn->meanwhile = function () use ($book, &$other): void { $other = $book(); };
	$mine = $book();
	$check('two bookings at the same moment', [$number($other), $number($mine)], ['ORY20261226007', 'ORY20261226008']);

	$paid = $book();
	$before = $conn->counters;
	(new Order())->update_payment($paid, '2026-12-26 10:00:00', 45, PaymentID::STRIPE, 'pi_1');
	(new Order())->update_payment($paid, '2026-12-26 10:00:00', 45, PaymentID::STRIPE, 'pi_1');
	$check('a payment keeps the number', [$number($paid), $conn->counters], ['ORY20261226009', $before]);
	$conn->orders[$paid]['facture_id'] = 'ORY000016369';
	(new Order())->update_payment($paid, '2026-12-26 10:00:00', 45, PaymentID::STRIPE, 'pi_1');
	$check('an old number is kept', $number($paid), 'ORY000016369');

	// The first number of the day, taken by two sites at the same moment
	foreach (['parkineo.com' => $parkineo, 'another WordPress site' => static fn(): string => $number($book())] as $who => $them) {
		$conn = new wpdb();
		$theirs = null;
		$conn->meanwhile = function () use (&$theirs, $them, $conn): void {
			// Our first UPDATE has found no row yet: they come in before we create it
			$conn->meanwhile = function (string $query) use (&$theirs, $them): void { $theirs = [$query, $them('ORY20261226')]; };
		};
		$mine = $book();
		$check("first of the day with $who", [$theirs, $number($mine)], [['first of the day', 'ORY20261226001'], 'ORY20261226002']);
	}

	// Numbers given today before the table was used
	$conn = new wpdb();
	foreach (['ORY20261226004', 'ORY20261225099', 'ORY000016369', 'CDG20261226050', 'NUL000000000'] as $old) {
		$conn->insert('tbl_commande', ['facture_id' => $old]);
	}
	$check('the series goes on after the numbers of the day', $number($book()), 'ORY20261226005');

	// The day is the one in Paris, in winter and in summer
	$conn = new wpdb();
	foreach (['2026-12-26 22:59:59' => 'ORY20261226001', '2026-12-26 23:00:00' => 'ORY20261227001', '2026-12-27 00:30:00' => 'ORY20261227002',
		'2027-07-14 21:59:59' => 'ORY20270714001', '2027-07-14 22:00:00' => 'ORY20270715001', '2026-12-31 23:00:00' => 'ORY20270101001'] as $utc => $expected) {
		$at($utc);
		$check("$utc UTC", $number($book()), $expected);
	}
	$at('2026-12-26 10:00:00');
	$check('no error so far', Logger::$errors, []);

	foreach (['no table' => null, '999 numbers given today' => ['ORY20261226' => 999]] as $label => $counters) {
		$conn->counters = $counters;
		Logger::$errors = [];
		$ids = [$book(), $book()];
		$check("$label: the order id is used", array_map($number, $ids), array_map(static fn(int $id): string => sprintf('ORY%09d', $id), $ids));
		$check("$label: logged", array_map(static fn($e) => is_array($e) ? 'array' : $e, Logger::$errors), ['order.nextBillNumber', 'order.nextBillNumber']);
	}

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
