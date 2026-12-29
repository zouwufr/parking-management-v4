<?php
// Run: php tests/price_refusal_test.php  (exit code 0 = all passed)
// Covers ParkingManagement\Price::getPrice(): no parking price in parkineo's grid, no quote,
// whatever the price source; and Price::answer(), whose price comes from parkingofficiel.fr once the
// car park has moved there, like those of the price table. The database, Supabase and the other modules are fakes.

namespace ParkingManagement {
	class Logger
	{
		public static array $lines = [];

		public static function __callStatic(string $level, array $args): void
		{
			if ($level === 'error') {
				self::$lines[] = $args[0] . ': ' . ($args[1]['message'] ?? '');
			}
		}
	}

	class ParkingManagement
	{
		public int $supabaseAsked = 0;

		/** Supabase isn't configured at first: a priced stay falls back to parkineo's price. */
		public function prop(string $name): array
		{
			$this->supabaseAsked++;
			return $GLOBALS['supabase'] ?? [];
		}
	}

	class Booked
	{
		public static function getMaxLot(): array { return [100]; }
		public static function usedLot(): array { return [1]; }
		public static function is(string $date): bool { return $date === ($GLOBALS['full'] ?? ''); }
	}

	class HighSeason
	{
		public static function is(): bool { return false; }
	}
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object
		{
			return new class extends \wpdb {
				public bool $ready = true;
				public string $last_error = '';
				public function get_results(string $sql, string $output): array { return $GLOBALS['moved'] ?? []; }
				public function prepare(string $sql, array $args): string { return $sql; }
				public function get_col(string $sql): array { return [serialize($GLOBALS['grid'])]; }
				public function get_row(string $sql, string $output): ?array { return null; }
			};
		}
		public static function failure(): ?int { return null; }
	}
}

namespace ParkingManagement\API {
	class API {}
}

namespace Booking {
	class Order
	{
		public static function nbRealDay(string $start, string $end): int
		{
			return (new \DateTime($start))->diff(new \DateTime($end))->days + 1;
		}

		public static function resolveLegacySiteID(array $site): Airport { return Airport::ORLY; }
	}

	class Site
	{
		public static function find(string $id): ?array { return $GLOBALS['site']; }
		public static function isValetOnly(): bool { return false; }
	}
}

namespace {
	const DS = '/';
	const ARRAY_A = 'ARRAY_A';
	const PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';
	class wpdb {}
	class WP_REST_Request
	{
		public function __construct(private array $params = []) {}
		public function has_param(string $name): bool { return isset($this->params[$name]); }
		public function get_param(string $name): mixed { return $this->params[$name] ?? null; }
	}
	function __(string $text, string $domain): string { return $text; }
	function home_url(): string { return 'https://www.example.com'; }
	function wp_parse_url(string $url, int $part): mixed { return parse_url($url, $part); }
	function wp_json_encode(mixed $value): string { return json_encode($value); }
	function wp_remote_request(string $url, array $args): string
	{
		$GLOBALS['asked'][] = basename((string)parse_url($url, PHP_URL_PATH));
		return json_encode(match (end($GLOBALS['asked'])) {
			'sites' => [['slot_types' => [['id' => 'out', 'category' => 'outside'], ['id' => 'in', 'category' => 'inside']], 'site_options' => []]],
			'stay_has_price' => true,
			'calculate_booking_price' => ['success' => true, 'pricing' => ['base_price' => 60, 'total' => 60 + json_decode($args['body'], true)['p_passenger_count'] / 2]],
		});
	}
	function is_wp_error(mixed $answer): bool { return false; }
	function wp_remote_retrieve_response_code(string $answer): int { return 200; }
	function wp_remote_retrieve_body(string $answer): string { return $answer; }
	function add_action(string $hook, callable $callback): void {}
	function esc_html(mixed $text): string { return (string)$text; }
	function esc_attr(mixed $text): string { return (string)$text; }
	function esc_html__(string $text, string $domain): string { return $text; }
	function remove_accents(string $text): string { return $text; }
	function current_time(string $format): string { return date($format); }
	function get_transient(string $name): array { return ['tariffs' => ['car' => ['ext' => [1 => 61.5]]], 'options' => [['name' => 'Car wash', 'price' => 15, 'per_day' => false]]]; }
	$pm = new ParkingManagement\ParkingManagement();
	function getParkingManagementInstance(): object { return $GLOBALS['pm']; }

	foreach (glob(__DIR__ . '/../includes/interfaces/*.php') as $file) {
		require_once $file;
	}
	require __DIR__ . '/../includes/html.php';
	require __DIR__ . '/../modules/booking/types/airport.php';
	require __DIR__ . '/../modules/booking/types/parking_type.php';
	require __DIR__ . '/../modules/booking/types/vehicle_type.php';
	require __DIR__ . '/../modules/booking/includes/moved_parking.php';
	require __DIR__ . '/../modules/booking/includes/supabase_client.php';
	require __DIR__ . '/../modules/booking/includes/supabase_sync.php';
	require __DIR__ . '/../modules/price/price.php';

	use Booking\Airport;
	use Booking\ParkingType;
	use Booking\VehicleType;
	use ParkingManagement\Logger;
	use ParkingManagement\Price;

	[$car, $motorcycle, $van] = [VehicleType::CAR->value, VehicleType::MOTORCYCLE->value, VehicleType::TRUCK->value];
	[$outdoor, $indoor] = [ParkingType::OUTSIDE->value, ParkingType::INSIDE->value];
	// Same shape as production: indoor motorcycles have only an extra-day price, outdoor ones nothing.
	$grid = [Airport::ORLY->value => [
		$car => [
			$outdoor => [1 => 39, 2 => 42, 3 => 45, 'jour_supplementaire' => 6],
			$indoor => [1 => 49, 2 => 52, 3 => 55, 'jour_supplementaire' => 7],
		],
		$motorcycle => [$indoor => [1 => 0, 2 => 0, 3 => 0, 'jour_supplementaire' => 7]],
		$van => [$outdoor => [1 => 47, 2 => 50, 3 => 53, 'jour_supplementaire' => 6]],
	]];
	$option = ['enabled' => '1', 'price' => 10];

	$failures = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures): void {
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s: got %s, expected %s\n", $label, json_encode($got), json_encode($expected));
		}
	};
	$quote = function (int $vehicle, int $parking, string $return = '2027-01-14 10:00', int $passengers = 2) use ($pm): array {
		Logger::$lines = [];
		$pm->supabaseAsked = 0;
		return (new Price($pm))->getPrice(['site_id' => 'x', 'depart' => '2027-01-12 10:00', 'retour' => $return,
			'type_id' => $vehicle, 'parking_type' => $parking, 'nb_pax' => $passengers, 'cancellation_insurance' => '1']);
	};

	foreach (['parkineo', 'compare', 'supabase'] as $source) {
		// Its own id: Supabase quotes are kept per site for the whole request.
		$site = ['id' => "x-$source", 'supabase_site_id' => 'site-x', 'price_source' => $source, 'type' => ['ext' => '1', 'int' => '1', 'valet' => '0'], 'high_season' => ['price' => '0'],
			'form' => ['options' => ['holiday' => $option, 'shuttle' => $option, 'cancellation_insurance' => $option + ['label' => 'For %s'], 'night_extra_charge' => $option + ['start' => '21:00', 'end' => '07:00']]]];

		$check("$source: indoor motorcycle refused", $quote($motorcycle, $indoor), []);
		$check("$source: reason logged", Logger::$lines, ['price.getPrice.tariff: tariff gives a 0 parking price']);
		$check("$source: Supabase not asked", $pm->supabaseAsked, 0);
		$check("$source: fees don't make it a price", $quote($motorcycle, $indoor, '2027-01-14 23:00', 6), []);
		$check("$source: extra days don't make it a price", $quote($motorcycle, $indoor, '2027-03-27 10:00'), []);
		$check("$source: outdoor motorcycle refused", $quote($motorcycle, $outdoor), []);

		foreach ([['car outdoor', $car, $outdoor, 45], ['car indoor', $car, $indoor, 55], ['van outdoor', $van, $outdoor, 53]] as [$label, $vehicle, $parking, $parkingPrice]) {
			$price = $quote($vehicle, $parking);
			$check("$source: $label priced", [$price['total_reel'] ?? null, $price['total'] ?? null], [$parkingPrice, $parkingPrice + 10]);
			$check("$source: $label, Supabase asked only when chosen", $pm->supabaseAsked > 0, $source !== 'parkineo');
		}
		$check("$source: 75 days, last price plus extra days", $quote($car, $outdoor, '2027-03-27 10:00')['total_reel'] ?? null, 45 + 72 * 6);
	}

	// --- What the forms are told, also when the car park isn't booked here
	$site = ['price_source' => 'parkineo'] + $site;
	$supabase = ['url' => 'https://example.test', 'key' => 'key'];
	$answer = function (string $state, array $more = []) use ($pm): array {
		$GLOBALS['moved'] = $state === '' ? [] : [['site_id' => (string)Airport::ORLY->value, 'etat' => $state, 'slug' => 'parking-orly', 'depuis' => '2027-01-01 00:00:00']];
		$GLOBALS['asked'] = [];
		$stay = $more + ['site_id' => 'x', 'depart' => '2027-01-12 10:00', 'retour' => '2027-01-14 10:00', 'type_id' => '1', 'parking_type' => '0', 'nb_pax' => '3', 'cancellation_insurance' => '1'];
		$got = (new Price($pm))->answer(new WP_REST_Request($stay));
		return [$got['total'] ?? null, $got['total_reel'] ?? null, $got['complet'] ?? null, $got['parking']['state'] ?? null, $got['parking']['url'] ?? null, count($GLOBALS['asked'])];
	};
	$url = 'https://parkingofficiel.fr/parking/parking-orly/reservation?';
	$check('booked here: as always', $answer(''), [55, 45, 0, null, null, 0]);
	$check('being moved: the usual price, and no booking', [$answer('preparation'), $answer('retour')], array_fill(0, 2, [55, 45, 0, 'wait', '', 0]));
	$check('moved: the price of parkingofficiel.fr, without the options of this website', $answer('deplace'), [61.5, 60, 0, 'moved', $url . 'depart=2027-01-12T10%3A00&retour=2027-01-14T10%3A00&vehicule=car&place=outside&personnes=3&site=www.example.com', 3]);
	$full = '2027-01-14';
	$check('moved, day closed here: full, no price', array_slice($answer('deplace'), 0, 4), [0, 0, 1, 'moved']);
	$full = '';
	$check('moved, no usable dates: the button alone', $answer('deplace', ['retour' => 'x']), [null, null, null, 'moved', $url . 'site=www.example.com', 0]);

	// --- The price table
	$site = ['name' => 'Orly', 'high_season' => ['price' => '9']] + $site;
	$table = function (string $state) use ($answer, $pm, $site): array {
		$answer($state);
		(new ReflectionProperty(Booking\MovedParking::class, 'shown'))->setValue(null, null);
		$page = new \Price\Page($pm);
		$page->setSites([$site]);
		$html = $page->table();
		return array_map(static fn(string $text): bool => str_contains($html, $text), ['<td class="align-middle text-center">61.5€</td>', '+9€ high season', 'Cancellation insurance', 'Car wash']);
	};
	$check('table, booked here or being moved: as always', [$table(''), $table('preparation')], array_fill(0, 2, [false, true, true, false]));
	$check('table, moved: the prices and the options of parkingofficiel.fr, no high season fee', $table('deplace'), [true, false, false, true]);

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
