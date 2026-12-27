<?php
// Run: php tests/website_key_test.php  (exit code 0 = all passed)
// Covers the website key: what is sent to Supabase with and without it, when it is sent, what
// happens when it is refused or when Supabase doesn't answer, and the settings page.
// Each case of an order runs in its own process, because the order leaves at its very end.

namespace ParkingManagement {
	class Logger
	{
		public static function __callStatic(string $level, array $args): void { event($level, json_encode($args, JSON_UNESCAPED_UNICODE)); }
	}
	class ParkingManagement
	{
		public function prop(string $name): array { return $GLOBALS['config'][$name] ?? []; }
	}
	class Template {}
	class SupabasePrice {}
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object
		{
			return new class {
				public function prepare(): string { return ''; }
				public function get_row(): array { return ['type_id' => '1', 'parking_type' => $GLOBALS['parking_type'] ?? '0', 'modele' => 'Clio', 'immatriculation' => 'AB-123-CD']; }
			};
		}
	}
}

namespace Booking {
	class Member { public function read(): array { return ['prenom' => 'zoé', 'nom' => 'client', 'email' => 'Client@Example.com', 'tel_port' => '+33600000000', 'code_postal' => '75001']; } }
	class Order
	{
		public function read(): array
		{
			return ['membre_id' => 3, 'facture_id' => 'ORY20310101001', 'depart' => '2031-01-10', 'depart_heure' => '08:00:00', 'arrivee' => '2031-01-13', 'arrivee_heure' => '18:30:00',
				'nb_personne' => serialize(['aller' => 2, 'retour' => 2]), 'terminal' => serialize([]), 'status' => 1];
		}
	}
}

namespace {
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_PLUGIN_DIR = __DIR__ . '/..', PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules', PKMGMT_VERSION = 'test';
	const KEY = 'web_a-secret-key-that-nobody-may-see-wxyz', SITE = '11111111-1111-4111-8111-111111111111', OTHER = '22222222-2222-4222-8222-222222222222';

	class WP_Error { public function get_error_message(): string { return 'cURL error 28: Operation timed out'; } }

	function event(string $what, string $text): void { echo json_encode([$what, $text]), "\n"; }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }
	function wp_json_encode(mixed $data): string { return json_encode($data); }
	function __(string $text, string $domain = ''): string { return $text; }
	function esc_html__(string $text, string $domain = ''): string { return $text; }
	function esc_html(string $text): string { return htmlspecialchars($text); }
	function esc_attr(string $text): string { return htmlspecialchars($text); }
	function add_action(): void {}
	function is_wp_error(mixed $answer): bool { return $answer instanceof WP_Error; }
	function wp_remote_retrieve_response_code(array $answer): int { return $answer[0]; }
	function wp_remote_retrieve_body(array $answer): string { return $answer[1]; }
	function wp_remote_request(string $url, array $args): array|WP_Error
	{
		$path = str_replace('https://supabase.example/rest/v1/', '', $url);
		event('request', "$path " . ($args['body'] ?? ''));
		$answers = $GLOBALS['answers'] + [
			'rpc/get_or_create_customer' => [200, '{"id":"customer-1"}'],
			'rpc/create_booking' => [200, '"booking-1"'],
			'rpc/create_website_booking' => [200, '{"result":"saved","number":"ORY20310101001","saved_as":"ORY20310101001","moved":false}'],
			'slot_types' => [200, '[{"id":"slot-1"}]'],
			'site_options' => [200, '[{"id":"valet-1"}]'],
		];
		return $answers[strtok($path, '?')] ?? new WP_Error();
	}

	foreach (['parking_type', 'vehicle_type', 'iata', 'airport', 'terminal', 'order_status'] as $type) {
		require_once PKMGMT_PLUGIN_MODULES_DIR . "/booking/types/$type.php";
	}
	require_once PKMGMT_PLUGIN_MODULES_DIR . '/booking/includes/supabase_client.php';
	require_once PKMGMT_PLUGIN_MODULES_DIR . '/booking/includes/supabase_sync.php';

	$config = ['supabase' => ['url' => 'https://supabase.example', 'key' => 'public', 'website_key' => KEY]];
	$cases = [
		'without a key' => ['key' => ''],
		'settings from before the key' => ['key' => null],
		'without a key, valet' => ['key' => '', 'parking_type' => '2'],
		'without a key, old way closed' => ['key' => '', 'answers' => ['rpc/create_booking' => [401, '{"code":"42501","details":null,"hint":null,"message":"This number needs a key"}']]],
		'with a key' => [],
		'with a key, valet' => ['parking_type' => '2'],
		'key refused' => ['answers' => ['rpc/create_website_booking' => [200, '{"result":"refused","code":"invalid_key"}']]],
		'car park not allowed' => ['answers' => ['rpc/create_website_booking' => [200, '{"result":"refused","code":"site_not_allowed"}']]],
		'keys not there yet' => ['answers' => ['rpc/create_website_booking' => [404, '{"code":"PGRST202"}']]],
		'key refused, old way closed' => ['answers' => ['rpc/create_website_booking' => [200, '{"result":"refused","code":"invalid_key"}'], 'rpc/create_booking' => [401, '{"code":"42501"}']]],
		'order refused' => ['answers' => ['rpc/create_website_booking' => [200, '{"result":"refused","code":"invalid_order","detail":"why"}']]],
		'no answer' => ['answers' => ['rpc/create_website_booking' => new WP_Error()]],
		'no answer at all' => ['answers' => ['slot_types' => new WP_Error()]],
		'error of Supabase' => ['answers' => ['rpc/create_website_booking' => [500, 'oops']]],
	];

	// One order, in its own process.
	if (isset($argv[1])) {
		$case = $cases[$argv[1]];
		$answers = $case['answers'] ?? [];
		$parking_type = $case['parking_type'] ?? '0';
		if (array_key_exists('key', $case)) {
			$config['supabase']['website_key'] = $case['key'];
		}
		if ($config['supabase']['website_key'] === null) {
			unset($config['supabase']['website_key']);
		}
		Booking\SupabaseSync::pushOrder(12, ['supabase_site_id' => SITE, 'airport' => 'orly']);
		event('redirect', '');
		exit(0);
	}

	$failures = $checks = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
		$checks++;
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got, JSON_UNESCAPED_SLASHES), json_encode($expected, JSON_UNESCAPED_SLASHES));
		}
	};
	$run = function (string $case): array {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case) . ' 2>&1', $lines, $status);
		return $status === 0 ? array_map(fn($line) => json_decode($line, true) ?? ['output', $line], $lines) : [['exit', (string)$status], ...$lines];
	};
	/** What happened, in order: the calls to Supabase, "redirect" and "error". */
	$steps = fn(array $events): array => array_values(array_filter(array_map(
		fn($e) => match ($e[0]) { 'request' => strtok($e[1], '? '), 'info' => null, default => $e[0] }, $events)));
	$sent = function (array $events, string $path): ?array {
		foreach ($events as [$what, $text]) {
			if ($what === 'request' && str_starts_with($text, "$path ")) {
				return json_decode(substr($text, strlen($path) + 1), true);
			}
		}
		return null;
	};

	$customer = ['first_name' => 'Zoé', 'last_name' => 'Client', 'email' => 'client@example.com', 'phone' => '+33600000000', 'postal_code' => '75001'];
	$order = ['reference_code' => 'ORY20310101001', 'site_id' => SITE, 'slot_type_id' => 'slot-1', 'vehicle_category' => 'car', 'license_plate' => 'AB-123-CD',
		'destination_airport' => 'ORY', 'passenger_count' => 2, 'departure_at' => '2031-01-10T08:00:00+01:00', 'return_at' => '2031-01-13T18:30:00+01:00',
		'departure_terminal' => null, 'return_terminal' => null, 'currency' => 'EUR', 'status' => 'confirmed'];
	$valet = ['options' => [['site_option_id' => 'valet-1', 'quantity' => 1]]];
	$sorted = function (?array $a): ?array { if ($a) ksort($a); return $a; };

	// --- Without a key: as in 5.7.4, before the redirection
	foreach (['without a key', 'settings from before the key'] as $case) {
		$events = $run($case);
		$check("$case: calls", $steps($events), ['rpc/get_or_create_customer', 'slot_types', 'rpc/create_booking', 'redirect']);
		$check("$case: customer", $sent($events, 'rpc/get_or_create_customer'), ['p_first_name' => 'Zoé', 'p_last_name' => 'Client', 'p_email' => 'client@example.com', 'p_phone' => '+33600000000', 'p_postal_code' => '75001']);
		$check("$case: order", $sorted($sent($events, 'rpc/create_booking')['payload']), $sorted($order + ['customer_id' => 'customer-1']));
	}
	$events = $run('without a key, valet');
	$check('without a key, valet', [$steps($events), $sorted($sent($events, 'rpc/create_booking')['payload'])],
		[['rpc/get_or_create_customer', 'slot_types', 'site_options', 'rpc/create_booking', 'redirect'], $sorted($order + $valet + ['customer_id' => 'customer-1'])]);

	$events = $run('without a key, old way closed');
	$errors = array_column(array_filter($events, fn($e) => $e[0] === 'error'), 1);
	$check('without a key, old way closed: the customer goes on', $steps($events), ['rpc/get_or_create_customer', 'slot_types', 'rpc/create_booking', 'error', 'redirect']);
	$check('without a key, old way closed: one short log line with the refusal', [count($errors), str_contains($errors[0], '42501'), strlen($errors[0]) < 200, str_contains($errors[0], 'client@example.com')], [1, true, true, false]);

	// --- With a key: one call, after the redirection
	$with_key = fn(array $more = []): array => $sorted($order + $more + ['parkineo_order_id' => 12, 'customer' => $customer]);
	$events = $run('with a key');
	$check('with a key: calls', $steps($events), ['redirect', 'slot_types', 'rpc/create_website_booking']);
	$check('with a key: sent', [$sent($events, 'rpc/create_website_booking')['p_key'], $sorted($sent($events, 'rpc/create_website_booking')['p_order'])], [KEY, $with_key()]);
	$check('with a key, valet', $sorted($sent($run('with a key, valet'), 'rpc/create_website_booking')['p_order']), $with_key($valet));

	// --- The key is the problem: the order goes the old way, and it is logged
	foreach (['key refused', 'car park not allowed', 'keys not there yet'] as $case) {
		$events = $run($case);
		$check("$case: calls", $steps($events), ['redirect', 'slot_types', 'rpc/create_website_booking', 'error', 'rpc/get_or_create_customer', 'rpc/create_booking']);
		$check("$case: order", $sorted($sent($events, 'rpc/create_booking')['payload']), $sorted($order + ['customer_id' => 'customer-1']));
	}
	$check('key refused, old way closed: logged', $steps($run('key refused, old way closed')), ['redirect', 'slot_types', 'rpc/create_website_booking', 'error', 'rpc/get_or_create_customer', 'rpc/create_booking', 'error']);

	// --- The order is the problem, or Supabase: logged, nothing else
	foreach (['order refused', 'no answer', 'error of Supabase'] as $case) {
		$check($case, $steps($run($case)), ['redirect', 'slot_types', 'rpc/create_website_booking', 'error']);
	}
	$check('no answer at all', $steps($run('no answer at all')), ['redirect', 'slot_types', 'error']);

	foreach (array_keys($cases) as $case) {
		$logs = implode("\n", array_column(array_filter($run($case), fn($e) => $e[0] !== 'request'), 1));
		$check("$case: the key is not in the logs", str_contains($logs, KEY), false);
	}

	// --- Settings page
	error_reporting(E_ALL & ~E_DEPRECATED);
	require_once __DIR__ . '/../includes/html.php';
	require_once __DIR__ . '/../admin/admin.php';
	$page = function (array $check_answer, string $key = KEY) use (&$config, &$answers): string {
		$config['supabase']['website_key'] = $key;
		$config['sites'] = [1 => ['active' => '1', 'name' => 'Orly', 'supabase_site_id' => strtoupper(SITE)], 2 => ['active' => '1', 'name' => 'CDG', 'supabase_site_id' => ''], 3 => ['active' => '0', 'name' => 'Old', 'supabase_site_id' => 'x']];
		$answers = ['rpc/check_website_key' => $check_answer];
		ob_start();
		ParkingManagement\Admin\Pages::supabase_box($config['supabase'], ['id' => 'supabase']);
		return implode("\n", preg_grep('/^\["request"/', explode("\n", ob_get_clean()), PREG_GREP_INVERT));
	};
	$sites = fn(string $id): array => [200, json_encode(['result' => 'accepted', 'website' => 'example.com', 'sites' => [['id' => $id, 'name' => 'Parking <Orly>']]])];
	$pages = ['accepted' => $page($sites(SITE)), 'other car park' => $page($sites(OTHER)), 'refused' => $page([200, '{"result":"refused","code":"invalid_key"}']), 'no answer' => $page([500, '']), 'no key' => $page([500, ''], '')];
	foreach (['accepted' => 'Key accepted, for: Parking &lt;Orly&gt;.', 'other car park' => 'This key does not work for: Orly.', 'refused' => 'Key refused.', 'no answer' => 'The key could not be checked', 'no key' => 'No key:'] as $case => $text) {
		$check("page, $case: text", str_contains($pages[$case], $text), true);
		$check("page, $case: the key is not shown", str_contains($pages[$case], KEY), false);
		$check("page, $case: its last 4 characters", str_contains($pages[$case], 'wxyz'), $case !== 'no key');
	}
	$check('page, accepted: no warning', str_contains($pages['accepted'], 'does not work'), false);

	$keep = fn(array $posted, array $current = ['website_key' => 'old']): array => ParkingManagement\Admin\Admin::keep_website_key(['url' => 'u'] + $posted, $current);
	$check('saved with an empty field: kept', $keep(['website_key' => '']), ['url' => 'u', 'website_key' => 'old']);
	$check('saved without the field: kept', $keep([]), ['url' => 'u', 'website_key' => 'old']);
	$check('another key typed: replaced', $keep(['website_key' => " new\n"]), ['url' => 'u', 'website_key' => 'new']);
	$check('removed', $keep(['website_key' => '', 'website_key_remove' => '1']), ['url' => 'u', 'website_key' => '']);
	$check('no key before, none typed', $keep(['website_key' => ''], []), ['url' => 'u', 'website_key' => '']);

	echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
	exit($failures === 0 ? 0 : 1);
}
