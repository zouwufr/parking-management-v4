<?php
// Run: php tests/logs_test.php  (exit code 0 = all passed)
// Covers the logs: no line holds a customer's details, a password, a session or a key, at any
// level, and no old log is deleted unless the settings say after how many days.
// Each case runs in its own process, with the real Logger and its files in a temporary folder.

namespace {
	const CUSTOMER = ['email' => 'zoe.martin@example.com', 'nom' => 'martinez', 'prenom' => 'zoélie', 'code_postal' => '99123', 'ville' => 'testville',
		'tel_port' => '+33639981234', 'immatriculation' => 'TT-000-TT', 'password' => 'typed-password', 'modele' => 'Clio'];
	// What must never be found in a log, whatever its case. The last ones come from the settings.
	const SECRET = ['zoe.martin', 'martinez', 'zoélie', '99123', 'testville', '639981234', 'TT-000-TT', 'typed-password', '203.0.113.7',
		'smtp-password', 'aws-secret', 'web_website-key', 'public-key', 'database-password'];
}

namespace ParkingManagement {
	class ParkingManagement
	{
		const post_type = 'test';
		public string $title = 'Test';
		public static function get_instance(): self { return new self(); }
		public function prop(string $name): array { return $GLOBALS['config'][$name] ?? []; }
	}
	class Price
	{
		public function getPrice(): array { return ['total' => 42, 'nb_jour' => 4]; }
		public function answer(): array { return $this->getPrice(); }
		public function usedPassengers(): int { return 2; }
		public function usedLegacyGrid(): array { return []; }
		public function allSitesTariffs(): array { throw new \Exception('no tariff'); }
	}
	class SupabasePrice {}
	class Booked { public static function is(): bool { return false; } }
	class Payment
	{
		public function setSite(): void {}
		public function setOrderId(): void {}
	}
	enum PaymentID: int { case STRIPE = 12; }
}

namespace Booking {
	class Site { public static function find(): array { return ['airport' => 'orly']; } }
	class OrderLink { public static function allow(): void {} }
}

namespace ParkingManagement\API {
	class API { protected $namespace = 'pkmgmt/v1'; }
}

namespace PHPMailer\PHPMailer {
	class Exception extends \Exception {}
	class PHPMailer
	{
		public string $ErrorInfo = 'SMTP Error: The following recipients failed: ' . CUSTOMER['email'];
		public function __call(string $name, array $args): bool
		{
			return $name !== 'send' || !$GLOBALS['fail'] ?: throw new Exception("$this->ErrorInfo: 550 5.1.1 <" . CUSTOMER['email'] . '>: unknown');
		}
	}
}

namespace Aws\Exception {
	class AwsException extends \Exception
	{
		public function getAwsErrorCode(): string { return 'InvalidParameter'; }
		public function getStatusCode(): int { return 400; }
	}
}

namespace Aws\Sns {
	class SnsClient
	{
		public function publish(): array
		{
			return $GLOBALS['fail'] ? throw new \Aws\Exception\AwsException('Invalid parameter: PhoneNumber Reason: ' . CUSTOMER['tel_port'] . ' is not valid') : ['MessageId' => 'message-1'];
		}
	}
}

namespace {
	define('WP_CONTENT_DIR', $argv[2] ?? '/nowhere');
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_DEBUG = true, PKMGMT_PLUGIN_DIR = __DIR__ . '/..', PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';

	class PKMGMT { public static function load_modules(): void {} }
	class WP_REST_Server { const READABLE = 'GET'; }
	class WP_REST_Response {}
	class WP_Error { public function get_error_message(): string { return 'cURL error 28: Operation timed out'; } }
	class WP_REST_Request extends ArrayObject
	{
		public function get_params(): array { return (array)$this; }
		public function get_method(): string { return 'GET'; }
		public function has_param(string $name): bool { return isset($this[$name]); }
		public function get_param(string $name): mixed { return $this[$name] ?? null; }
	}
	/** The booking database. When it fails, its messages repeat what it was given, as MySQL's do. */
	class wpdb
	{
		public string $last_error = '', $dbname = 'test';
		public int $insert_id = 7;
		public ?object $dbh;
		public function __construct() { $this->dbh = new stdClass(); }
		public bool $quiet = false, $ready = true;
		public function hide_errors(): void {}
		public function suppress_errors(): void { $this->quiet = true; }
		public function prepare(string $sql, array $values): string { return $GLOBALS['fail'] === 'exception' ? throw new Exception("refused: " . implode(' ', $values)) : $sql; }
		public function get_row(): ?array { return $GLOBALS['row']; }
		public function get_results(): array { return []; }
		public function get_var(): ?string { return null; }
		public function query(string $sql): int { event('query', $sql); return 0; }
		public function insert(string $table, array $values): int|false { return $table === 'tbl_logs' ? event('row', json_encode($values)) : $this->write($values); }
		public function update(string $table, array $values): int|false { return $this->write($values); }
		private function write(array $values): int|false
		{
			$this->last_error = $GLOBALS['fail'] ? "Duplicate entry '" . implode("' '", $values) . "' for key 'email'" : '';
			if (!$this->quiet && $GLOBALS['fail']) {
				event('server log', $this->last_error); // as wpdb::print_error() does
			}
			return $GLOBALS['fail'] ? false : 1;
		}
	}

	function event(string $what, string $text): int { echo json_encode([$what, $text]), "\n"; return 1; }
	function get_posts(): array { return [1]; }
	function __(string $text): string { return $text; }
	function wp_unslash(mixed $value): mixed { return $value; }
	function esc_html__(string $text): string { return $text; }
	function home_url(): string { return 'https://example.com'; }
	function wp_parse_url(string $url, int $part): string { return parse_url($url, $part); }
	function add_action(): void {}
	function add_filter(): void {}
	function remove_filter(): void {}
	function get_option(): string { return ''; }
	function update_option(): bool { return true; }
	function rest_ensure_response(mixed $data): WP_REST_Response { return new WP_REST_Response(); }
	function wp_json_encode(mixed $data): string { return json_encode($data); }
	function is_wp_error(mixed $answer): bool { return $answer instanceof WP_Error; }
	function wp_remote_retrieve_response_code(array $answer): int { return $answer[0]; }
	function wp_remote_retrieve_body(array $answer): string { return $answer[1]; }
	function wp_remote_request(string $url): array|WP_Error { return $GLOBALS['answers'][basename(strtok($url, '?'))] ?? [200, '[{"id":"id-1"}]']; }

	// As the plugin does with an order: around midnight, the log of the day must be the same one
	date_default_timezone_set('Europe/Paris');

	require_once PKMGMT_PLUGIN_DIR . '/includes/functions.php';
	foreach (['/includes/logs.php', '/includes/interfaces/IShortcode.php', '/includes/controller.php', '/modules/database/database.php', '/modules/booking/types/parking_type.php',
		'/modules/booking/types/vehicle_type.php', '/modules/booking/types/iata.php', '/modules/booking/types/airport.php', '/modules/booking/types/terminal.php', '/modules/booking/types/order_status.php',
		'/modules/booking/includes/member.php', '/modules/booking/includes/moved_parking.php', '/modules/booking/includes/website_version.php', '/modules/booking/includes/order.php', '/modules/booking/includes/vehicle.php', '/modules/booking/includes/supabase_client.php', '/modules/booking/includes/supabase_sync.php',
		'/modules/notification/notification.php', '/modules/api/includes/destination.php', '/modules/api/includes/vehicle.php', '/modules/api/includes/zipcode.php', '/modules/price/includes/api.php'] as $file) {
		require_once PKMGMT_PLUGIN_DIR . $file;
	}

	$config = [
		'info' => ['logs' => ['database' => '0', 'file' => '1', 'retention' => '30']],
		'database' => ['host' => 'db', 'port' => '3306', 'name' => 'test', 'user' => 'test', 'password' => 'database-password'],
		'supabase' => ['url' => 'https://supabase.example', 'key' => 'public-key', 'website_key' => 'web_website-key'],
	];
	$site = ['supabase_site_id' => '11111111-1111-4111-8111-111111111111', 'airport' => 'orly', 'mail_templates' => ['confirmation' => ['value' => 'Hello {member_nom}']], 'sms_template' => 'Hello {member_nom}',
		'notification' => ['mail' => ['host' => ['value' => 'smtp'], 'login' => ['value' => 'login'], 'password' => ['value' => 'smtp-password'], 'sender' => ['value' => 'sender@example.com']],
			'sms' => ['type' => 'AWS', 'user' => 'user', 'password' => 'aws-secret']]];
	$row = null;
	$quietly = function (callable $do): void {
		try {
			$do();
		} catch (Exception) { // the page shows it, the logs are what is tested
		}
	};
	$write = fn() => ParkingManagement\Logger::info('test', 'a line');
	$push = function (array $order = []) use (&$row, $site): void {
		// One row for the order, its vehicle and its customer
		$row = $order + ['membre_id' => 3, 'facture_id' => 'ORY20310101001', 'depart' => '2031-01-10', 'depart_heure' => '08:00:00', 'arrivee' => '2031-01-13', 'arrivee_heure' => '18:30:00',
			'telephone' => CUSTOMER['tel_port'], 'type_id' => '1', 'parking_type' => '0', 'status' => 1] + CUSTOMER;
		Booking\SupabaseSync::pushOrder(12, $site);
	};
	$refusal = '{"code":"23505","message":"refused ' . CUSTOMER['email'] . '","details":"Key (email)=(' . CUSTOMER['email'] . ') already exists."}';

	// name => [what must be in the log, what happens]
	$cases = [
		'form received' => [['booking-page', '101'], fn() => (new ParkingManagement\controller())->init()],
		'customer created' => [['member.create', '7'], fn() => $quietly(fn() => (new Booking\Member())->create())],
		'customer refused by the database' => [['member.create'], function () use ($quietly) { $GLOBALS['fail'] = true; $quietly(fn() => (new Booking\Member())->create()); }],
		'customer without a name' => [['Required field missing: nom'], function () use ($quietly) { $_POST['nom'] = ''; $quietly(fn() => (new Booking\Member())->create()); }],
		'customer changed' => [['member.patch', '3'], fn() => (new Booking\Member())->patch(3, $_POST)],
		'customer not changed' => [['member.patch', '3'], function () { $GLOBALS['fail'] = true; (new Booking\Member())->patch(3, $_POST); }],
		'customer: nothing to change' => [['member.patch', '3'], fn() => (new Booking\Member())->patch(3, ['email' => CUSTOMER['email']])],
		'customer: search fails' => [['member.isMemberExists'], function () { $GLOBALS['fail'] = 'exception'; (new Booking\Member())->isMemberExists(CUSTOMER['email']); }],
		'order created' => [['order.create', '2031-01-10', '42', '[id] => 7'], fn() => (new Booking\Order())->create('3')],
		'order refused by the database' => [['order.create', '[membre_id] => 3'], function () use ($quietly) { $GLOBALS['fail'] = true; $quietly(fn() => (new Booking\Order())->create('3')); }],
		'vehicle created' => [['vehicule.create', '12', '42'], fn() => (new Booking\Vehicle())->create(12)],
		'vehicle refused by the database' => [['vehicule.create', '12'], function () use ($quietly) { $GLOBALS['fail'] = true; $quietly(fn() => (new Booking\Vehicle())->create(12)); }],
		'email and SMS sent' => [['notification.mail', 'notification.sms', '12'], fn() => (new ParkingManagement\Notification(getParkingManagementInstance()))->confirmation(['order_id' => 12, 'member_email' => CUSTOMER['email'], 'member_nom' => CUSTOMER['nom'], 'order_telephone' => CUSTOMER['tel_port']], $site)],
		'email and SMS refused' => [['550 5.1.1', 'InvalidParameter', '12'], function () use ($site) { $GLOBALS['fail'] = true; (new ParkingManagement\Notification(getParkingManagementInstance()))->confirmation(['order_id' => 12, 'member_email' => CUSTOMER['email'], 'member_nom' => CUSTOMER['nom'], 'order_telephone' => CUSTOMER['tel_port']], $site); }],
		'no email template' => [['missing template', '12'], fn() => (new ParkingManagement\Notification(getParkingManagementInstance()))->confirmation(['order_id' => 12, 'member_email' => CUSTOMER['email'], 'order_telephone' => ''], ['mail_templates' => ['confirmation' => ['value' => '']], 'sms_template' => ''])],
		'destination search fails' => [['destination.get_item'], function () { $GLOBALS['fail'] = 'exception'; (new ParkingManagement\API\Destination())->get_item(new WP_REST_Request(['term' => CUSTOMER['ville']] + CUSTOMER)); }],
		'vehicle search fails' => [['vehicle.get_item'], function () { $GLOBALS['fail'] = 'exception'; (new ParkingManagement\API\Vehicle())->get_item(new WP_REST_Request(['term' => CUSTOMER['ville']] + CUSTOMER)); }],
		'postal code search fails' => [['zipcode.get_item'], function () { $GLOBALS['fail'] = 'exception'; (new ParkingManagement\API\Zipcode())->get_item(new WP_REST_Request(['term' => CUSTOMER['code_postal']] + CUSTOMER)); }],
		'price asked' => [['price.api.get_item', '2031-01-10', '101'], fn() => (new ParkingManagement\API\PriceAPI())->get_item(new WP_REST_Request($_POST))],
		'sent to Supabase' => [['supabase_sync.push', '12', 'id-1'], function () use ($push) { $GLOBALS['config']['supabase']['website_key'] = ''; $GLOBALS['answers']['create_booking'] = [200, '"id-1"']; $GLOBALS['answers']['get_or_create_customer'] = [200, '{"id":"customer-1"}']; $push(); }],
		'refused by Supabase' => [['HTTP 400', '23505', '12'], function () use ($push, $refusal) { $GLOBALS['config']['supabase']['website_key'] = ''; $GLOBALS['answers']['create_booking'] = [400, $refusal]; $GLOBALS['answers']['get_or_create_customer'] = [200, '{"id":"customer-1"}']; $push(); }],
		'strange answers of Supabase' => [['returned no id', '12'], function () use ($push) { $GLOBALS['config']['supabase']['website_key'] = ''; $GLOBALS['answers']['get_or_create_customer'] = [200, json_encode(['email' => CUSTOMER['email']])]; $push(); }],
		'no booking number from Supabase' => [['create_booking returned no id', '12'], function () use ($push) { $GLOBALS['config']['supabase']['website_key'] = ''; $GLOBALS['answers']['get_or_create_customer'] = [200, '{"id":"customer-1"}']; $GLOBALS['answers']['create_booking'] = [200, json_encode(['email' => CUSTOMER['email']])]; $push(); }],
		'refused with the website key' => [['invalid_order', '12', 'ORY20310101001'], function () use ($push) { $GLOBALS['answers']['create_website_booking'] = [200, json_encode(['result' => 'refused', 'code' => 'invalid_order', 'detail' => 'invalid value: "' . CUSTOMER['immatriculation'] . '"'])]; $push(); }],
		'Supabase does not answer' => [['timed out', '12'], function () use ($push) { $GLOBALS['answers']['slot_types'] = new WP_Error(); $push(); }],
		'order with a broken date' => [['could not parse', '12'], fn() => $push(['depart' => 'x'])],
		// Old logs
		'logs kept: setting of today' => [[], $write],
		'logs kept: box ticked before' => [[], function () use ($write) { $GLOBALS['config']['info']['logs']['retention'] = '1'; $write(); }],
		'logs kept: box unticked' => [[], function () use ($write) { $GLOBALS['config']['info']['logs']['retention'] = '0'; $write(); }],
		'logs kept: number of days empty' => [[], function () use ($write) { $GLOBALS['config']['info']['logs']['keep_days'] = ''; $write(); }],
		'logs kept: not a number of days' => [[], function () use ($write) { $GLOBALS['config']['info']['logs']['keep_days'] = '-3 days'; $write(); }],
		'logs kept: not the first line of the day' => [[], function () use ($write) { $GLOBALS['config']['info']['logs'] = ['database' => '1', 'file' => '1', 'keep_days' => '30']; touch(WP_CONTENT_DIR . '/logs/parking-management/' . date('Y-m-d') . '.log'); $write(); $write(); }],
		'logs older than 30 days deleted' => [[], function () use ($write) { $GLOBALS['config']['info']['logs'] = ['database' => '1', 'file' => '1', 'keep_days' => '30']; $write(); $write(); }],
	];

	if (isset($argv[1])) {
		$fail = false;
		$answers = [];
		$_POST = CUSTOMER + ['pkmgmt_action' => 'booking-page', 'site_id' => '101', 'type_id' => '1', 'parking_type' => '0', 'depart' => '2031-01-10 08:00', 'retour' => '2031-01-13 18:30', 'pays' => '1', 'tel_fixe' => ''];
		$_SERVER += ['REMOTE_ADDR' => '203.0.113.7', 'REQUEST_URI' => '/', 'HTTP_REFERER' => 'https://example.com/', 'HTTP_USER_AGENT' => 'test'];
		$cases[$argv[1]][1]();
		exit(0);
	}

	$failures = $checks = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
		$checks++;
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		}
	};
	$today = date('Y-m-d') . '.log';
	$old = array_map(fn($days) => date('Y-m-d', strtotime("-$days days")) . '.log', [400, 31, 30, 1]);
	$others = ['notes.log', 'index.php'];
	foreach ($cases as $name => [$expected]) {
		$folder = sys_get_temp_dir() . '/pkmgmt_logs_' . bin2hex(random_bytes(6));
		$logs = "$folder/logs/parking-management";
		mkdir($logs, 0700, true);
		foreach ([...$old, ...$others] as $file) {
			file_put_contents("$logs/$file", '');
		}
		exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, $name, $folder])) . ' 2>&1', $output, $status);
		$written = file_get_contents("$logs/$today") . implode("\n", preg_grep('/^\["query"/', $output, PREG_GREP_INVERT));
		$check("$name: no error", $status, 0);
		$check("$name: said in the log", array_values(array_filter($expected, fn($text) => !str_contains($written, $text))), []);
		$check("$name: nothing about the customer", array_values(array_filter(SECRET, fn($text) => mb_stripos($written, $text) !== false)), []);
		$left = array_values(array_diff(scandir($logs), ['.', '..', '.htaccess', $today]));
		$deletes = count(preg_grep('/DELETE/', $output));
		$cleaned = $name === 'logs older than 30 days deleted';
		$kept = [...array_slice($old, $cleaned ? 2 : 0), ...$others];
		sort($kept);
		$check("$name: old logs", [$left, $deletes], [$kept, $cleaned ? 1 : 0]);
		array_map('unlink', array_filter(glob("$logs/{,.}*", GLOB_BRACE), 'is_file'));
		rmdir($logs);
		rmdir("$folder/logs");
		rmdir($folder);
		unset($output);
	}

	// Every line of code that writes to the logs, also the ones not run above: it may name an order,
	// a car park or an amount, never a whole form, order, customer, answer or setting.
	$forbidden = [
		'a whole record' => '/\$(_[A-Z]+|request|post|data|fields|params|payload|customer|member|order|vehicle|resource|row|answer|response|event|session|config|phone|e)\b(?!\s*(\[|->|::))(?<!reason\(\$e)(?<!reason\(\$conn)/',
		'a whole record of the object' => '/\$this->(member|data|config|properties|site)\b(?!\s*\[)/',
		'a field of the customer or a secret' => '/(\[\s*[\'"]?|[\'"]|->)\w*(email|password|telephone|tel_port|tel_fixe|prenom|\bnom|_nom|code_postal|ville|immatriculation|license_plate|facturation|recherche|remarque|session_id|secret|website_key|REMOTE_ADDR)[\'"]?\s*(\]|=>|\}|,|\))/',
		'the text of an error, which repeats values' => '/getMessage|last_error|ErrorInfo|get_body|get_params|print_r|var_export|toArray/',
	];
	// Their texts hold dates, tariffs and settings only, or are written by this plugin.
	$own_texts = '#^(load|includes/dates_range|modules/(booked|high_season)/.*|modules/price/includes/(supabase_price|tariff_grid|api)|modules/booking/includes/supabase_sync)\.php$#';
	$root = realpath(PKMGMT_PLUGIN_DIR);
	$lines = 0;
	foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		fn($file) => !in_array($file->getFilename(), ['vendor', 'tests', 'node_modules', '.git'], true))) as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}
		$path = substr($file->getPathname(), strlen($root) + 1);
		preg_match_all('/Logger::(?:log|error|info|debug|warning)(\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(?1))*+\))/', file_get_contents($file->getPathname()), $calls);
		foreach ($calls[1] as $call) {
			$lines++;
			foreach ($forbidden as $what => $pattern) {
				if ($what !== array_key_last($forbidden) || !preg_match($own_texts, $path)) {
					$check("$path logs $what: " . preg_replace('/\s+/', ' ', $call), preg_match($pattern, $call), 0);
				}
			}
		}
	}
	$check('log lines read', $lines > 100, true);

	echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
	exit($failures === 0 ? 0 : 1);
}
