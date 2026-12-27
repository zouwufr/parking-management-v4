<?php
// Run: php tests/valet_passengers_test.php  (exit code 0 = all passed)
// Valet has no shuttle: passengers are never priced nor stored for it, whatever is submitted,
// and a site that only sells valet neither asks for them nor lists the fee. Parking keeps it.
// The database and the other modules are fakes.

namespace ParkingManagement {
	class Logger
	{
		public static function __callStatic(string $level, array $args): void {}
	}

	class ParkingManagement
	{
		public string $locale = 'fr_FR';

		public function prop(string $name): array { return $name === 'sites' ? $GLOBALS['sites'] : []; }
	}

	class Booked
	{
		public static function getMaxLot(): array { return [100]; }
		public static function usedLot(): array { return [1]; }
		public static function is(): bool { return false; }
	}

	class HighSeason
	{
		public static function is(): bool { return false; }
	}

	class DatesRange {}

	class Payment
	{
		public function __construct(ParkingManagement $pm) {}
		public function setSite(array $site): void {}
		public function setOrderId(int $id): void {}
	}
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object { return $GLOBALS['conn']; }
		public static function hasColumn(): bool { return true; }
	}
}

namespace ParkingManagement\API {
	class API {}
}

namespace {
	const DS = '/';
	const ARRAY_A = 'ARRAY_A';
	const PKMGMT_VERSION = 'test';
	const PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';
	class WP_REST_Request {}
	class wpdb
	{
		public string $last_error = '';
		public int $insert_id = 7;
		/** Rows written, by table. */
		public array $rows = [];

		public function prepare(string $sql, ...$args): string { return $sql; }
		public function get_col(string $sql): array { return [serialize($GLOBALS['grid'])]; }
		public function get_row(string $sql, string $output = ''): ?array { return null; }
		public function get_var(string $sql): ?string { return $sql === 'SELECT LAST_INSERT_ID()' ? '1' : null; }
		public function query(string $sql): int { return 1; }
		public function insert(string $table, array $row): int { $this->rows[$table] = $row; return 1; }
		public function update(): int { return 1; }
	}
	function wp_enqueue_style(mixed ...$args): void {}
	function wp_enqueue_script(mixed ...$args): void {}
	function wp_localize_script(mixed ...$args): void {}
	function pkmgmt_plugin_url(string $path): string { return $path; }
	function add_action(string $hook, callable $callback): void {}
	function esc_html__(string $text, string $domain = ''): string { return $text; }
	function esc_attr(mixed $text): string { return (string)$text; }
	function wp_unslash(mixed $value): mixed { return $value; }
	function esc_html(mixed $text): string { return (string)$text; }
	function __(string $text, string $domain = ''): string { return $text; }
	function remove_accents(mixed $text): string { return (string)$text; }
	function current_time(string $format): string { return date($format); }
	function home_url(): string { return 'https://example.com'; }
	function wp_parse_url(string $url, int $part): mixed { return parse_url($url, $part); }
	function sansAccent(string $text): string { return $text; }
	function latin1Text(mixed $text): mixed { return $text; }
	function getParkingManagementInstance(): object { return $GLOBALS['pm']; }

	foreach (glob(__DIR__ . '/../includes/interfaces/*.php') as $file) {
		require_once $file;
	}
	require __DIR__ . '/../includes/html.php';
	foreach (glob(__DIR__ . '/../modules/booking/types/*.php') as $file) {
		require_once $file;
	}
	eval('namespace Booking; class MovedParking { public string $state = ""; public bool $table = false; public static function of(): self { return new self(); } public static function shown(): self { return new self(); } public function isOpen(): bool { return true; } public function hasMoved(): bool { return false; } public function isBlocked(): bool { return false; } } class WebsiteVersion { public static function tell(): void {} }');
	foreach (['site', 'order_link', 'order', 'vehicle', 'form'] as $file) {
		require __DIR__ . "/../modules/booking/includes/$file.php";
	}
	require __DIR__ . '/../modules/price/price.php';

	use Booking\Airport;
	use Booking\Form;
	use Booking\Order;
	use Booking\ParkingType;
	use Booking\Site;
	use Booking\Vehicle;
	use Booking\VehicleType;
	use ParkingManagement\ParkingManagement;
	use ParkingManagement\Price;
	use Price\Page;

	$prices = [1 => 39, 2 => 42, 3 => 45, 'jour_supplementaire' => 6];
	$car = VehicleType::CAR->value;
	$grid = [];
	foreach (Airport::cases() as $airport) {
		$grid[$airport->value] = [$car => array_fill_keys([ParkingType::OUTSIDE->value, ParkingType::INSIDE->value, ParkingType::VALET->value], $prices)];
	}
	$option = ['enabled' => '1', 'price' => 7];
	$site = static fn(string $name, string $ext, string $int, string $valet): array => [
		'active' => '1', 'name' => $name, 'airport' => 'orly', 'price_source' => 'parkineo', 'high_season' => ['price' => '0'],
		'type' => ['ext' => $ext, 'int' => $int, 'valet' => $valet], 'vehicle_types' => ['car' => '1'],
		'form' => ['options' => array_fill_keys(['holiday', 'shuttle', 'cancellation_insurance'], $option)
			+ ['night_extra_charge' => $option + ['start' => '21:00', 'end' => '07:00']]],
	];
	$sites = ['10' => $site('Outdoor', '1', '0', '0'), '20' => $site('Valet only', '0', '0', '1'), '30' => $site('Outdoor and valet', '1', '0', '1')];
	$conn = new wpdb();
	$pm = new ParkingManagement();
	$_SERVER += ['HTTP_REFERER' => 'https://example.com/', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'test'];

	$failures = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures): void {
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s: got %s, expected %s\n", $label, json_encode($got), json_encode($expected));
		}
	};
	$request = static fn(string $siteId, string $parking, ?string $passengers): array => [
		'site_id' => $siteId, 'depart' => '2027-01-12 10:00', 'retour' => '2027-01-14 10:00', 'type_id' => '1', 'parking_type' => $parking, 'pays' => '1',
	] + ($passengers === null ? [] : ['nb_pax' => $passengers]);

	foreach ([['ext', 1], ['int', 1], ['valet', 0], ['ext,valet', 1], ['', 1]] as [$types, $asked]) {
		$type = array_fill_keys(array_filter(explode(',', $types)), '1');
		$check("rule for '$types'", Site::isValetOnly(['type' => $type]), $asked === 0);
	}

	// site, parking type, passengers sent, total, passengers stored
	foreach ([
		['20', '2', '1', 45, '1'], ['20', '2', '4', 45, '1'], ['20', '2', '5', 45, '1'], ['20', '2', '10', 45, '1'], ['20', '2', null, 45, '1'], ['20', '2', '', 45, '1'],
		['10', '0', '1', 45, '1'], ['10', '0', '4', 45, '4'], ['10', '0', '5', 52, '5'], ['10', '0', '10', 87, '10'],
		// Sells parking and valet: follows what the customer picks
		['30', '0', '6', 59, '6'], ['30', '2', '6', 45, '1'], ['30', '2', null, 45, '1'], ['30', '', '6', 59, '6'],
		// Valet sent to a site that doesn't sell it: priced as parking, with the fee
		['10', '2', '6', 59, '6'],
	] as [$siteId, $parking, $passengers, $total, $stored]) {
		$_POST = $_REQUEST = $request($siteId, $parking, $passengers);
		$label = "site $siteId, parking $parking, " . var_export($passengers, true) . ' sent';
		$check("$label: price", (new Price($pm))->getPrice($_POST)['total'] ?? null, $total);
		$conn->rows = [];
		(new Order())->create('3');
		(new Vehicle())->create(7);
		$people = serialize(['aller' => $stored, 'retour' => $stored]);
		$check("$label: order", [$conn->rows['tbl_commande']['total'], $conn->rows['tbl_commande']['nb_personne']], [$total, $people]);
		$check("$label: vehicle", [$conn->rows['tbl_vehicule']['tarif'], $conn->rows['tbl_vehicule']['nb_personne']], [$total, $people]);
	}

	$_POST = $_REQUEST = [];
	$all = $sites;
	$form = static function (string ...$ids) use ($all, $pm): string {
		$GLOBALS['sites'] = array_intersect_key($all, array_flip($ids));
		return (new Form($pm))->section_location_and_dates();
	};
	$check('form, valet-only site alone: no field', str_contains($form('20'), 'nb_pax'), false);
	$check('form, other site alone: field', str_contains($form('10'), 'name="nb_pax"'), true);
	$check('form, both sites: field, hidden by form.js', str_contains($form('10', '20'), 'name="nb_pax"'), true);

	$fee = static function (string $id) use ($all, $pm): bool {
		$page = new Page($pm);
		$page->setSites([['id' => $id] + $all[$id]]);
		return str_contains($page->table(), 'Shuffle with more than 4 persons');
	};
	$sites = $all;
	$check('price page lists the fee', [$fee('10'), $fee('20'), $fee('30')], [true, false, true]);

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
