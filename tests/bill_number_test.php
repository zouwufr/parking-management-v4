<?php
// Run: php tests/bill_number_test.php  (exit code 0 = all passed)
// Covers Booking\Order's bill numbers: never given twice, whatever is deleted or booked at
// the same moment. The database is a fake that knows the few queries used here.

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
		/** tbl_compteur_facture, null = migration not run. */
		public ?array $counters = ['ORY' => 50000, 'CDG' => 50000];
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
			if (!preg_match("/^UPDATE `tbl_compteur_facture` SET `dernier` = LAST_INSERT_ID\(`dernier` \+ 1\) WHERE `prefixe` = '(\w+)'$/", $sql, $m)) {
				throw new LogicException("unexpected query: $sql");
			}
			if ($meanwhile = $this->meanwhile) {
				$this->meanwhile = null;
				$meanwhile();
			}
			if ($this->counters === null) {
				$this->last_error = "Table 'tbl_compteur_facture' doesn't exist";
				return false;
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
	function current_time(string $format): string { return date($format); }
	function sansAccent(string $text): string { return $text; }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }

	foreach (glob(__DIR__ . '/../modules/booking/types/*.php') as $file) {
		require_once $file;
	}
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

	$conn = new wpdb();
	$first = $book();
	$second = $book();
	$check('two bookings follow each other', [$number($first), $number($second)], ['ORY000050001', 'ORY000050002']);
	$check('each airport has its own numbers', $number($book('roissy')), 'CDG000050001');

	unset($conn->orders[$second]);
	$check('last order deleted: its number is not given again', $number($book()), 'ORY000050003');
	unset($conn->orders[$first]);
	$check('older order deleted', $number($book()), 'ORY000050004');

	$other = null;
	$conn->meanwhile = function () use ($book, &$other): void { $other = $book(); };
	$mine = $book();
	$check('two bookings at the same moment', [$number($other), $number($mine)], ['ORY000050005', 'ORY000050006']);

	$paid = $book();
	$before = $conn->counters;
	(new Order())->update_payment($paid, '2026-12-25 10:00:00', 45, PaymentID::STRIPE);
	(new Order())->update_payment($paid, '2026-12-25 10:00:00', 45, PaymentID::STRIPE);
	$check('a payment keeps the number', [$number($paid), $conn->counters], ['ORY000050007', $before]);
	$conn->orders[$paid]['facture_id'] = 'ORY000016369';
	(new Order())->update_payment($paid, '2026-12-25 10:00:00', 45, PaymentID::STRIPE);
	$check('an old number is kept', $number($paid), 'ORY000016369');
	$check('no error so far', Logger::$errors, []);

	foreach (['table missing' => null, 'prefix missing' => []] as $label => $counters) {
		$conn->counters = $counters;
		Logger::$errors = [];
		$ids = [$book(), $book()];
		$check("$label: the order id is used", array_map($number, $ids), array_map(static fn(int $id): string => sprintf('ORY%09d', $id), $ids));
		$check("$label: logged", Logger::$errors, ['order.nextBillNumber', 'order.nextBillNumber']);
	}

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
