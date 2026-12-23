<?php
// Run: php tests/price_refusal_test.php  (exit code 0 = all passed)
// Covers ParkingManagement\Price::getPrice(): no parking price in parkineo's grid, no quote,
// whatever the price source. The database and the other modules are fakes.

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

		/** Supabase isn't configured: a priced stay falls back to parkineo's price. */
		public function prop(string $name): array
		{
			$this->supabaseAsked++;
			return [];
		}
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
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object
		{
			return new class {
				public string $last_error = '';
				public function prepare(string $sql, array $args): string { return $sql; }
				public function get_col(string $sql): array { return [serialize($GLOBALS['grid'])]; }
				public function get_row(string $sql, string $output): ?array { return null; }
			};
		}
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
		public static function passengers(?array $site, mixed $submitted): mixed { return $submitted; }
	}
}

namespace {
	const DS = '/';
	const ARRAY_A = 'ARRAY_A';
	const PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';
	class WP_REST_Request {}
	function add_action(string $hook, callable $callback): void {}
	$pm = new ParkingManagement\ParkingManagement();
	function getParkingManagementInstance(): object { return $GLOBALS['pm']; }

	foreach (glob(__DIR__ . '/../includes/interfaces/*.php') as $file) {
		require_once $file;
	}
	require __DIR__ . '/../modules/booking/types/airport.php';
	require __DIR__ . '/../modules/booking/types/parking_type.php';
	require __DIR__ . '/../modules/booking/types/vehicle_type.php';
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
			'form' => ['options' => ['holiday' => $option, 'shuttle' => $option, 'cancellation_insurance' => $option, 'night_extra_charge' => $option + ['start' => '21:00', 'end' => '07:00']]]];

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

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
