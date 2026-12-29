<?php
// Run: php tests/moved_price_test.php  (exit code 0 = all passed)
// Covers ParkingManagement\MovedPrice, the prices of a car park booked on parkingofficiel.fr, with a fake Supabase client.

namespace ParkingManagement {
	class Logger
	{
		public static array $lines = [];

		public static function __callStatic(string $level, array $args): mixed
		{
			if ($level === 'reason')
				return $args[0]::class;
			self::$lines[] = "$level $args[0]";
			return null;
		}
	}
	class Booked { public static function is(string $date, array $site): bool { return in_array($date, $site['full'] ?? [], true); } }
}

namespace Booking {
	class Order { public static function nbRealDay(string $start, string $end): int { return (int)(new \DateTime($start))->diff(new \DateTime($end))->days + 1; } }
}

namespace {
	const HOUR_IN_SECONDS = 3600;
	$transients = [];
	function get_transient(string $key): mixed { return $GLOBALS['transients'][$key] ?? false; }
	function set_transient(string $key, mixed $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; $GLOBALS['ttl'] = $ttl; return true; }

	foreach (['booking/types/parking_type', 'booking/types/vehicle_type', 'booking/includes/supabase_client', 'booking/includes/supabase_sync', 'booking/includes/moved_parking',
		'price/includes/option_lines', 'price/includes/supabase_price', 'price/includes/moved_price'] as $file) {
		require __DIR__ . "/../modules/$file.php";
	}

	use Booking\ParkingType;
	use Booking\SupabaseClient;
	use Booking\VehicleType;
	use ParkingManagement\Logger;
	use ParkingManagement\MovedPrice;

	class FakeClient extends SupabaseClient
	{
		public array $asked = [];

		public function __construct(private mixed $sold, private mixed $hasPrice = true, private mixed $price = null) { parent::__construct('https://example.test', 'key'); }

		public function rpc(string $name, array $args): mixed
		{
			$this->asked[$name] = $args;
			return $name === 'stay_has_price' ? $this->hasPrice : $this->price;
		}

		public function select(string $table, array $query = []): array
		{
			$this->asked[$table] = $query;
			return $this->sold instanceof Exception ? throw $this->sold : $this->sold;
		}
	}

	$failures = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures): void {
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s: got %s, expected %s\n", $label, json_encode($got), json_encode($expected));
		}
	};
	$places = [['id' => 'out-1', 'category' => 'outside'], ['id' => 'out-2', 'category' => 'outside'], ['id' => 'in-1', 'category' => 'inside']];
	$sold = [['slot_types' => $places, 'site_options' => [['id' => 'mandatory'], ['id' => 'ticked']]]];
	$price = fn(mixed $total, mixed $base = '30.00'): array => ['success' => true, 'pricing' => ['base_price' => $base, 'total' => $total]];
	$quote = function (FakeClient $client, ParkingType $parking = ParkingType::OUTSIDE, VehicleType $vehicle = VehicleType::CAR, string $from = '2027-01-07 10:00', string $to = '2027-07-09 22:30', int $people = 2, array $site = ['id' => '1', 'supabase_site_id' => ' site-1 ']): ?array {
		Logger::$lines = [];
		return MovedPrice::quote($site, $vehicle, $parking, $from, $to, $people, $client);
	};

	// --- The price of a stay: asked as the booking page does
	$client = new FakeClient($sold, true, $price('47.50', '38.00'));
	$check('price', $quote($client), ['base' => 38, 'total' => 47.5]);
	$check('.. asked for that stay, in Paris time, with the options ticked from the start', $client->asked['calculate_booking_price'], ['p_slot_type_id' => 'out-1', 'p_vehicle_category' => 'car', 'p_departure_at' => '2027-01-07T10:00:00+01:00', 'p_return_at' => '2027-07-09T22:30:00+02:00',
		'p_site_id' => 'site-1', 'p_option_ids' => ['mandatory', 'ticked'], 'p_passenger_count' => 2]);
	$check('.. sold at all, asked first', $client->asked['stay_has_price'], array_slice($client->asked['calculate_booking_price'], 0, 4));
	$check('.. its places in the order of the booking page, active options that are ticked', array_diff_key($client->asked['sites'], ['select' => 0]),
		['id' => 'eq.site-1', 'slot_types.is_active' => 'is.true', 'slot_types.order' => 'display_order,category,name', 'site_options.is_active' => 'is.true', 'site_options.or' => '(is_default.is.true,is_mandatory.is.true)']);
	$quote($client, ParkingType::INSIDE, VehicleType::TRUCK, '2027-01-07 10:07', '2027-07-09 22:59', 0);
	$check('inside, van, hours at the quarter before, one person at least', array_values(array_diff_key($client->asked['calculate_booking_price'], ['p_site_id' => 0, 'p_option_ids' => 0])), ['in-1', 'van', '2027-01-07T10:00:00+01:00', '2027-07-09T22:45:00+02:00', 1]);
	foreach ([[ParkingType::VALET, $places, 'in-1'], [ParkingType::VALET, [$places[0]], 'out-1'], [ParkingType::VALET, [$places[0], $places[1]], null], [ParkingType::INSIDE, [$places[0]], null], [ParkingType::OUTSIDE, [], null]] as [$parking, $list, $id]) {
		$client = new FakeClient([['slot_types' => $list, 'site_options' => []]], true, $price(10));
		$check("{$parking->name} among " . count($list), [$quote($client, $parking) !== null, $client->asked['calculate_booking_price']['p_slot_type_id'] ?? null, count(Logger::$lines)], [$id !== null, $id, $id === null ? 1 : 0]);
	}

	// --- No price: none is invented, and parkineo's is not shown instead
	$client = new FakeClient($sold, false, $price(10));
	$check('stay not sold: no price, not asked, not a fault', [$quote($client), isset($client->asked['calculate_booking_price']), Logger::$lines], [null, false, []]);
	foreach (['no answer' => new FakeClient(new Exception('down')), 'unknown car park' => new FakeClient([]), 'refused' => new FakeClient($sold, true, ['success' => false, 'error' => 'x']), 'zero' => new FakeClient($sold, true, $price(0)), 'not a number' => new FakeClient($sold, true, $price('x'))] as $why => $client)
		$check("$why: no price, one line in the log", [$quote($client), count(Logger::$lines)], [null, 1]);
	$check('no Supabase id: no price', [$quote(new FakeClient($sold, true, $price(10)), site: ['id' => '1']), count(Logger::$lines)], [null, 1]);
	$check('wrong date: no price', $quote(new FakeClient($sold, true, $price(10)), from: '2027-02-30 10:00'), null);

	// --- The price table
	$day = fn(string $vehicle, int $days, string $total): array => ['vehicle_category' => $vehicle, 'days' => $days, 'total_price' => $total];
	$period = fn(string $vehicle, ?string $extra, array $prices): array => ['vehicle_category' => $vehicle, 'extra_day_price' => $extra, 'slot_type_period_prices' => $prices];
	$place = ['category' => 'outside', 'extra_day_price' => '5.00', 'slot_type_prices' => [$day('car', 2, '30.50'), $day('car', 1, '20.00'), $day('moto', 1, '9.00')], 'slot_type_price_periods' => []];
	$table = function (array $place, array $options = []) use (&$transients): array { $transients = []; return MovedPrice::table(['id' => '1', 'supabase_site_id' => 'site-1'], '2027-08-15', new FakeClient([['slot_types' => [$place], 'site_options' => $options]])); };
	$got = $table($place, [['name' => 'Wash', 'price' => '25.00', 'price_type' => 'per_booking'], ['name' => 'Cover', 'price' => '2.50', 'price_type' => 'per_day']]);
	$check('table: prices per day, in order, then the next days', $got['tariffs']['car']['ext'], [1 => 20, 2 => 30.5, 'jour_supplementaire' => 5]);
	$check('table: the only place is also the valet\'s, not an inside one', [array_keys($got['tariffs']['car']), array_keys($got['tariffs'])], [['ext', 'valet'], ['car', 'motorcycle']]);
	$check('table: its paid options', $got['options'], [['name' => 'Wash', 'price' => 25, 'per_day' => false], ['name' => 'Cover', 'price' => 2.5, 'per_day' => true]]);
	$check('table: kept five minutes', [$ttl, MovedPrice::table(['supabase_site_id' => 'site-1'], '2027-08-15', new FakeClient([])) === $got], [300, true]);
	$summer = [['days' => 1, 'total_price' => '40.00']];
	$check('period: its prices and its next day', $table(['slot_type_price_periods' => [$period('car', '9.00', $summer)]] + $place)['tariffs']['car']['ext'], [1 => 40, 'jour_supplementaire' => 9]);
	$check('period without a next day: the usual one', $table(['slot_type_price_periods' => [$period('car', null, $summer)]] + $place)['tariffs']['car']['ext'], [1 => 40, 'jour_supplementaire' => 5]);
	$check('period of motorcycles, or empty: usual prices', $table(['slot_type_price_periods' => [$period('moto', '9.00', $summer), $period('car', '9.00', [])]] + $place)['tariffs']['car']['ext'], [1 => 20, 2 => 30.5, 'jour_supplementaire' => 5]);
	$transients = [];
	$check('table: no answer, nothing shown and not kept', [MovedPrice::table(['supabase_site_id' => 'site-1'], '2027-08-15', new FakeClient(new Exception('down'))), $transients], [['tariffs' => [], 'options' => []], []]);

	// --- The answer to the forms
	$answer = MovedPrice::answer(['id' => '1', 'full' => ['2027-01-09']], VehicleType::CAR, ParkingType::OUTSIDE, '2027-01-07 10:00', '2027-01-09 22:30', 2);
	$check('day closed on this website: full, no price', array_intersect_key($answer, ['complet' => 0, 'total' => 0, 'nb_jour' => 0]), ['complet' => 1, 'total' => 0, 'nb_jour' => 3]);

	echo $failures ? "$failures failed\n" : "All tests passed\n";
	exit($failures ? 1 : 0);
}
