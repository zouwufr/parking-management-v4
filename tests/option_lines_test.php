<?php
// Run: php tests/option_lines_test.php  (exit code 0 = all passed)
// Covers the fees and options that a price lists, and what is written of them with an order: the
// plugin's own price calculation, with fakes for the tariff, the holidays, WordPress and Supabase.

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

	class ParkingManagement
	{
		public function prop(string $name): array { return $name === 'supabase' ? ['url' => 'https://supabase.example', 'key' => 'k'] : []; }
	}

	class Booked
	{
		public static function getMaxLot(): array { return [100]; }
		public static function usedLot(): array { return [1]; }
		public static function is(): bool { return false; }
	}

	class HighSeason { public static function is(): bool { return $GLOBALS['season']; } }

	class DatesRange {}
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object
		{
			return new class {
				public string $last_error = '';
				public function prepare(string $sql, ...$args): string { return implode(' ', [$sql, ...array_map(fn($a) => implode(' ', (array)$a), $args)]); }
				public function get_col(string $sql): array { return [serialize($GLOBALS['grid'])]; }
				public function get_row(string $sql): ?array { return array_filter($GLOBALS['holidays'], fn(string $day): bool => str_ends_with($sql, $day)) ? ['date' => 'x'] : null; }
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
		public static function nbRealDay(string $start, string $end): int { return (new \DateTime($start))->diff(new \DateTime($end))->days + 1; }
		public static function resolveLegacySiteID(array $site): Airport { return Airport::ORLY; }
	}

	class Site { public static function find(string $id): ?array { return $GLOBALS['site']; } }
}

namespace {
	const DS = '/', ARRAY_A = 'ARRAY_A', HOUR_IN_SECONDS = 3600, PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';
	set_error_handler(fn(int $level, string $message) => throw new ErrorException($message));
	class WP_REST_Request {}
	function add_action(string $hook, callable $callback): void {}
	function get_transient(string $key): string { return 'slot-1'; }
	function wp_json_encode(mixed $data): string { return json_encode($data); }
	function wp_remote_request(string $url, array $args): array { return $GLOBALS['supabase'](json_decode($args['body'], true)); }
	function is_wp_error(): bool { return false; }
	function wp_remote_retrieve_response_code(array $answer): int { return $answer === [] ? 500 : 200; }
	function wp_remote_retrieve_body(array $answer): string { return json_encode($answer); }
	function getParkingManagementInstance(): object { return $GLOBALS['pm']; }

	foreach (glob(__DIR__ . '/../includes/interfaces/*.php') as $file) {
		require_once $file;
	}
	foreach (['types/airport', 'types/parking_type', 'types/vehicle_type', 'includes/supabase_client', 'includes/supabase_sync'] as $file) {
		require __DIR__ . "/../modules/booking/$file.php";
	}
	require __DIR__ . '/../modules/price/price.php';

	use Booking\Airport;
	use Booking\ParkingType;
	use Booking\VehicleType;
	use ParkingManagement\Logger;
	use ParkingManagement\OptionLines;
	use ParkingManagement\ParkingManagement;
	use ParkingManagement\Price;

	$failures = $checks = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
		$checks++;
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got, JSON_UNESCAPED_UNICODE), json_encode($expected, JSON_UNESCAPED_UNICODE));
		}
	};

	$pm = new ParkingManagement();
	$grid = [Airport::ORLY->value => [VehicleType::CAR->value => [ParkingType::OUTSIDE->value => [1 => 39, 2 => 42, 3 => 45, 'jour_supplementaire' => 6]]]];
	$option = static fn(int $price): array => ['enabled' => '1', 'price' => $price];
	$shown = static fn(int $price): array => $option($price) + ['label' => 'For %s'];
	$options = ['holiday' => $option(9), 'shuttle' => $option(6), 'night_extra_charge' => $option(8) + ['start' => '21:00', 'end' => '07:00'],
		'keep_keys' => $shown(10), 'ev_charging' => $shown(25), 'cancellation_insurance' => $shown(12)];
	$n = 0;
	/** The price of a stay. The website's own fees are 9, 6, 8 and 15, those of Supabase 10, 7, 10 and 20. */
	$price = function (string $source, array $more = []) use (&$n, $pm, &$options): array {
		$n++; // a site of its own: the answers of Supabase are kept for the whole request
		$GLOBALS['site'] = ['id' => "$n", 'supabase_site_id' => 's', 'price_source' => $source, 'type' => ['ext' => '1'], 'high_season' => ['price' => '15'], 'form' => ['options' => $options]];
		Logger::$errors = [];
		return (new Price($pm))->getPrice($more + ['site_id' => 'x', 'depart' => '2027-01-12 10:00', 'retour' => '2027-01-14 10:00', 'type_id' => '1', 'parking_type' => '0', 'nb_pax' => '2']);
	};
	/** Lines in short: code, price, quantity, source. */
	$short = static fn(?array $lines): ?array => $lines === null ? null : array_map(static fn(array $l): string => "{$l['code']} {$l['prix']}x{$l['quantite']} {$l['source']}", $lines);
	/** calculate_booking_price of booking-api: same names, same sums. */
	$answer = static function (array $asked) use (&$season, &$holidays): array {
		$fees = [];
		if ($season)
			$fees[] = ['type' => 'seasonal_departure', 'name' => 'Summer', 'amount' => 20.00];
		foreach (['departure' => $asked['p_departure_at'], 'return' => $asked['p_return_at']] as $way => $at) {
			if (substr($at, 11, 5) >= '21:01' || substr($at, 11, 5) < '07:00')
				$fees[] = ['type' => "night_$way", 'time' => substr($at, 11, 5), 'amount' => 10.00];
			if (in_array(substr($at, 0, 10), $holidays, true))
				$fees[] = ['type' => "holiday_$way", 'name' => 'A holiday', 'amount' => 10.00];
		}
		$extra = max(0, $asked['p_passenger_count'] - 4);
		if ($extra)
			$fees[] = ['type' => 'passenger_fee', 'name' => "Extra passengers ($extra)", 'amount' => 7.00 * $extra];
		$subtotal = 50 + array_sum(array_column($fees, 'amount'));
		return ['success' => true, 'pricing' => ['base_price' => 50.00, 'subtotal' => $subtotal, 'extra_passengers' => $extra], 'fee_details' => $fees];
	};

	// --- Every group of options with every group of fees, priced by the website or by Supabase
	$own = ['night_extra_charge' => 8, 'holiday' => 9, 'shuttle' => 6, 'season' => 15, 'parking' => 45];
	$theirs = ['night_extra_charge' => 10, 'holiday' => 10, 'shuttle' => 7, 'season' => 20, 'parking' => 50];
	$ticked = ['keep_keys' => 10, 'ev_charging' => 25, 'cancellation_insurance' => 12];
	$down = static fn(): array => [];
	foreach (['parkineo' => [$answer, $own], 'compare' => [$answer, $own], 'supabase' => [$answer, $theirs], 'supabase, no answer' => [$down, $own]] as $label => [$supabase, $amounts]) {
		foreach (range(0, 8 * 3 * 3 * 2 * 2 - 1) as $case) {
			$bits = $case % 8;
			[$nights, $days, $extra, $season] = [intdiv($case, 8) % 3, intdiv($case, 24) % 3, 3 * (intdiv($case, 72) % 2), (bool)intdiv($case, 144)];
			$holidays = array_slice(['2027-01-12', '2027-01-14'], 0, $days);
			$sent = ['depart' => '2027-01-12 ' . ($nights > 0 ? '05:30' : '10:00'), 'retour' => '2027-01-14 ' . ($nights > 1 ? '23:15' : '10:00'), 'nb_pax' => (string)($extra ? 4 + $extra : 2)];
			$expected = [];
			$total = $amounts['parking'] + ($season ? $amounts['season'] : 0);
			foreach (['night_extra_charge' => $nights, 'holiday' => $days, 'shuttle' => $extra] as $code => $quantity) {
				if ($quantity)
					$expected[] = "$code {$amounts[$code]}x$quantity auto";
				$total += $quantity * $amounts[$code];
			}
			foreach (array_keys($ticked) as $i => $code) {
				if ($bits & (1 << $i)) {
					$sent[$code] = '1';
					$expected[] = "$code {$ticked[$code]}x1 client";
					$total += $ticked[$code];
				}
			}
			$got = $price(explode(',', $label)[0], $sent);
			$check("$label: options $bits, nights $nights, holidays $days, extra passengers $extra, season " . (int)$season, [(float)$got['total'], $short(OptionLines::of($got))], [(float)$total, $expected]);
		}
	}
	[$season, $holidays] = [false, []];

	// --- The exact text that parkineo.com writes for the same choices (its include/options.php)
	$supabase = $answer;
	$holidays = ['2027-01-12'];
	$got = $price('supabase', ['depart' => '2027-01-12 05:30', 'retour' => '2027-01-14 23:15', 'nb_pax' => '6', 'keep_keys' => '1', 'ev_charging' => '1', 'cancellation_insurance' => '1']);
	$check('same text as parkineo', serialize(OptionLines::of($got)), 'a:6:{'
		. 'i:0;a:5:{s:4:"code";s:18:"night_extra_charge";s:5:"titre";s:16:"Arrivée de nuit";s:4:"prix";d:10;s:8:"quantite";i:2;s:6:"source";s:4:"auto";}'
		. 'i:1;a:5:{s:4:"code";s:7:"holiday";s:5:"titre";s:12:"Jour férié";s:4:"prix";d:10;s:8:"quantite";i:1;s:6:"source";s:4:"auto";}'
		. 'i:2;a:5:{s:4:"code";s:7:"shuttle";s:5:"titre";s:24:"Passager supplémentaire";s:4:"prix";d:7;s:8:"quantite";i:2;s:6:"source";s:4:"auto";}'
		. 'i:3;a:5:{s:4:"code";s:9:"keep_keys";s:5:"titre";s:17:"Clés conservées";s:4:"prix";d:10;s:8:"quantite";i:1;s:6:"source";s:6:"client";}'
		. 'i:4;a:5:{s:4:"code";s:11:"ev_charging";s:5:"titre";s:30:"Recharge véhicule électrique";s:4:"prix";d:25;s:8:"quantite";i:1;s:6:"source";s:6:"client";}'
		. 'i:5;a:5:{s:4:"code";s:22:"cancellation_insurance";s:5:"titre";s:20:"Assurance annulation";s:4:"prix";d:12;s:8:"quantite";i:1;s:6:"source";s:6:"client";}}');
	$holidays = [];
	$check('nothing to list: an empty list, as parkineo', serialize(OptionLines::of($price('supabase'))), 'a:0:{}');
	$check('.. no error', Logger::$errors, []);

	// --- The lines don't make the total: nothing is written, and it is logged. The price doesn't change
	$changed = static fn(callable $change): Closure => static function (array $asked) use ($answer, $change): array { $a = $answer($asked); $change($a); return $a; };
	foreach ([
		'a fee this plugin does not know' => static function (array &$a): void { $a['fee_details'][] = ['type' => 'cleaning', 'amount' => 5.0]; $a['pricing']['subtotal'] += 5; },
		'a fee without its detail' => static function (array &$a): void { $a['pricing']['subtotal'] += 5; },
		'a cent more' => static function (array &$a): void { $a['pricing']['subtotal'] += 0.01; },
		'a cent less' => static function (array &$a): void { $a['pricing']['subtotal'] -= 0.01; },
		'no detail at all' => static function (array &$a): void { $a['fee_details'] = null; },
		'a detail that is not a list' => static function (array &$a): void { $a['fee_details'] = 'x'; },
		'odd fees' => static function (array &$a): void { $a['fee_details'] = ['x', 5, null, ['type' => 'night_return'], ['amount' => 3], ['type' => 'night_return', 'amount' => 'x']]; },
	] as $label => $change) {
		$sent = ['retour' => '2027-01-14 23:15', 'keep_keys' => '1'];
		$supabase = $changed($change);
		$got = $price('supabase', $sent);
		$check("$label: same price as before", (float)$got['total'], (float)$supabase(['p_departure_at' => '2027-01-12T10:00', 'p_return_at' => '2027-01-14T23:15', 'p_passenger_count' => 2])['pricing']['subtotal'] + 10.0);
		$check("$label: nothing logged by the price", Logger::$errors, []);
		$check("$label: no lines", OptionLines::of($got), null);
		$check("$label: logged", Logger::$errors, ['price.options']);
	}

	// --- Cents
	$supabase = $changed(static function (array &$a): void {
		$a = ['success' => true, 'pricing' => ['base_price' => 47.35, 'subtotal' => 47.35 + 2 * 4.74 + 3 * 7.1, 'extra_passengers' => 3],
			'fee_details' => [['type' => 'holiday_departure', 'amount' => 4.74], ['type' => 'holiday_return', 'amount' => 4.74], ['type' => 'passenger_fee', 'amount' => 21.3]]];
	});
	$check('fees with cents', $short(OptionLines::of($price('supabase', ['nb_pax' => '7', 'cancellation_insurance' => '1']))), ['holiday 4.74x2 auto', 'shuttle 7.1x3 auto', 'cancellation_insurance 12x1 client']);
	$supabase = $changed(static function (array &$a): void {
		$a['fee_details'] = [['type' => 'night_departure', 'amount' => 10], ['type' => 'night_return', 'amount' => 12]];
		$a['pricing']['subtotal'] = 72;
	});
	$check('two prices for the same fee: two lines', $short(OptionLines::of($price('supabase'))), ['night_extra_charge 10x1 auto', 'night_extra_charge 12x1 auto']);
	$supabase = $changed(static function (array &$a): void {
		$a['fee_details'] = [['type' => 'seasonal_return', 'amount' => -5]];
		$a['pricing']['subtotal'] = 45;
	});
	$check('a season that costs less', $short(OptionLines::of($price('supabase'))), []);

	// --- An option that the form doesn't show costs and lists nothing, even when it is ticked by default and sent
	$supabase = $answer;
	$all = $options;
	foreach (['parkineo' => 45, 'supabase' => 50] as $source => $parking) {
		foreach (array_keys($ticked) as $off) {
			foreach (['switched off' => ['enabled' => '0'], 'without a price' => ['price' => ''], 'at 0' => ['price' => '0'], 'without a label' => ['label' => ''], 'unknown' => null] as $label => $change) {
				$options = array_filter([$off => $change === null ? null : $change + ['checked' => '1'] + $all[$off]] + $all);
				$got = $price($source, [$off => '1']);
				$check("$source, $off $label: the parking price", [(float)$got['total'], OptionLines::of($got), Logger::$errors], [(float)$parking, [], []]);
				$got = $price($source, array_fill_keys(array_keys($ticked), '1'));
				$check("$source, $off $label: the two others stay", [(float)$got['total'], array_column(OptionLines::of($got), 'code')], [(float)$parking + 47 - $ticked[$off], array_values(array_diff(array_keys($ticked), [$off]))]);
			}
			// Shown and ticked by default: it counts when it is sent, not when the customer unticks it
			$options = [$off => ['checked' => '1'] + $all[$off]] + $all;
			foreach (['1' => $ticked[$off], '0' => 0] as $sent => $cost) {
				$got = $price($source, [$off => (string)$sent]);
				$check("$source, $off shown, sent as $sent", [(float)$got['total'], array_column(OptionLines::of($got), 'code')], [(float)$parking + $cost, $cost ? [$off] : []]);
			}
		}
	}
	$options = ['holiday' => ['enabled' => '0', 'price' => 9]] + $all;
	$holidays = ['2027-01-12'];
	$got = $price('parkineo');
	$check('fee switched off', [$got['total'], OptionLines::of($got)], [45, []]);

	echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
	exit($failures === 0 ? 0 : 1);
}
