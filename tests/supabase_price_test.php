<?php
// Run: php tests/supabase_price_test.php  (exit code 0 = all passed)
// Covers ParkingManagement\SupabasePrice::apply() with a fake Supabase client.

namespace ParkingManagement {
	class Logger
	{
		public static array $lines = [];

		public static function __callStatic(string $level, array $args): void
		{
			self::$lines[] = $level . ' ' . $args[0];
		}
	}
}

namespace {
	const HOUR_IN_SECONDS = 3600;
	$transients = [];
	function get_transient(string $key): mixed { return $GLOBALS['transients'][$key] ?? false; }
	function set_transient(string $key, mixed $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; return true; }

	require __DIR__ . '/../modules/booking/types/parking_type.php';
	require __DIR__ . '/../modules/booking/types/vehicle_type.php';
	require __DIR__ . '/../modules/booking/includes/supabase_client.php';
	require __DIR__ . '/../modules/booking/includes/supabase_sync.php';
	require __DIR__ . '/../modules/price/includes/option_lines.php';
	require __DIR__ . '/../modules/price/includes/supabase_price.php';

	use Booking\ParkingType;
	use Booking\SupabaseClient;
	use Booking\VehicleType;
	use ParkingManagement\Logger;
	use ParkingManagement\SupabasePrice;

	class FakeClient extends SupabaseClient
	{
		public array $rpc = [];
		public int $selects = 0;

		public function __construct(private mixed $answer, private array $slotTypes = [['id' => 'slot-1']]) { parent::__construct('https://example.test', 'key'); }

		public function rpc(string $name, array $args): mixed
		{
			$this->rpc[] = [$name, $args];
			if ($this->answer instanceof Exception) {
				throw $this->answer;
			}
			return $this->answer;
		}

		public function select(string $table, array $query = []): array { $this->selects++; return $this->slotTypes; }
	}

	$failures = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures): void {
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s: got %s, expected %s\n", $label, json_encode($got), json_encode($expected));
		}
	};
	$answer = fn(float $base, float $subtotal) => ['success' => true, 'pricing' => ['base_price' => $base, 'subtotal' => $subtotal, 'total' => $subtotal], 'fee_details' => []];
	$n = 0;
	// A new site id each time: quotes are kept for the whole request.
	$run = function (?string $source, FakeClient $client, array $price = ['total_reel' => 45, 'total' => 55], string $from = '2027-01-07 10:00', string $to = '2027-01-09 22:30', int $pax = 2, array $more = []) use (&$n): array {
		Logger::$lines = [];
		$site = $more + ['id' => (string)++$n, 'supabase_site_id' => "site-$n"] + ($source === null ? [] : ['price_source' => $source]);
		return SupabasePrice::apply($price, $site, VehicleType::CAR, ParkingType::OUTSIDE, $from, $to, $pax, $client);
	};
	$same = ['total_reel' => 45, 'total' => 55];

	foreach ([null, '', 'parkineo', 'unknown'] as $source) {
		$client = new FakeClient($answer(1, 1));
		$check('no source: price kept ' . json_encode($source), $run($source, $client), $same);
		$check('no source: Supabase not called ' . json_encode($source), [$client->rpc, $client->selects], [[], 0]);
	}

	$check('compare: parkineo price charged', $run('compare', new FakeClient($answer(49, 59))), $same);
	$check('compare: difference logged', Logger::$lines, ['warning price.supabase.difference']);
	$check('compare: same price', $run('compare', new FakeClient($answer(45, 55))), $same);
	$check('compare: nothing logged', Logger::$lines, []);
	$run('compare', new FakeClient($answer(40, 55)));
	$check('compare: same total, other parking price', Logger::$lines, ['warning price.supabase.difference']);

	$client = new FakeClient($answer(49, 59));
	$check('supabase: its price charged', $run('supabase', $client, $same + ['nb_jour' => 3]), ['total_reel' => 49, 'total' => 59, 'nb_jour' => 3, 'options' => []]);
	$check('request sent', $client->rpc, [['calculate_booking_price', [
		'p_site_id' => "site-$n", 'p_slot_type_id' => 'slot-1', 'p_vehicle_category' => 'car',
		'p_departure_at' => '2027-01-07T10:00:00+01:00', 'p_return_at' => '2027-01-09T22:30:00+01:00',
		'p_option_ids' => [], 'p_passenger_count' => 2]]]);
	$check('cents kept', $run('supabase', new FakeClient($answer(45, 55.5)))['total'], 55.5);

	$client = new FakeClient($answer(45, 55));
	$run('supabase', $client, $same, '2027-07-07', '2027-07-09 08:00', 0);
	$check('summer time, no departure time, no passengers', [$client->rpc[0][1]['p_departure_at'], $client->rpc[0][1]['p_return_at'], $client->rpc[0][1]['p_passenger_count']], ['2027-07-07T00:00:00+02:00', '2027-07-09T08:00:00+02:00', 1]);

	foreach ([
		'timeout' => new FakeClient(new Exception('timed out')),
		'refused' => new FakeClient(['success' => false, 'error' => 'Site not found']),
		'no parking price' => new FakeClient($answer(0, 10)),
		'odd answer' => new FakeClient('nope'),
		'no slot type' => new FakeClient($answer(49, 59), []),
	] as $label => $client) {
		$check("fallback, $label", $run('supabase', $client), $same);
		$check("fallback logged, $label", Logger::$lines, ['error price.supabase']);
	}
	$check('fallback, bad date', $run('supabase', new FakeClient($answer(49, 59)), $same, '2027-02-31 10:00'), $same);
	$check('fallback, site not linked', $run('supabase', new FakeClient($answer(49, 59)), $same, more: ['supabase_site_id' => '']), $same);

	$client = new FakeClient($answer(49, 59));
	$site = ['id' => 'x', 'supabase_site_id' => 'site-x', 'price_source' => 'supabase'];
	for ($i = 0; $i < 3; $i++) {
		SupabasePrice::apply($same, $site, VehicleType::CAR, ParkingType::OUTSIDE, '2027-01-07 10:00', '2027-01-09 10:00', 1, $client);
	}
	$check('asked once per request', count($client->rpc), 1);
	SupabasePrice::apply($same, $site, VehicleType::TRUCK, ParkingType::OUTSIDE, '2027-01-07 10:00', '2027-01-09 10:00', 1, $client);
	$check('van priced as a van, slot type remembered', [$client->rpc[1][1]['p_vehicle_category'], $client->selects], ['van', 1]);

	echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
	exit($failures === 0 ? 0 : 1);
}
