<?php
// Run: php tests/form_address_test.php  (exit code 0 = all passed)
// Covers what the forms send and what they start with: price requests hold what the price needs, a
// refused booking comes back filled in, in the same answer, and an address fills in the stay. The
// database and WordPress are fakes; the scripts of the forms are read, not run.

namespace ParkingManagement {
	class Logger { public static function __callStatic(string $level, array $args): void {} }
	class ParkingManagement
	{
		public string $title = 'Parking', $locale = 'fr_FR';

		public function prop(string $name): array { return $name === 'sites' ? $GLOBALS['sites'] : []; }
	}
	class DatesRange { public static function convertDate(string $date): string { return $date; } }
	class Booked { public static function is(string $day): bool { return in_array($GLOBALS['refuse'], [true, $day], true); } }
	class Payment { public function __construct() {} public function setSite(): void {} }
	class Notification { public function __construct() {} }
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object { return new \wpdb(); }
		public static function getError(): string { return ''; }
		public static function hasColumn(): bool { return true; }
		public static function lockName(string $subject): string { return 'pkmgmt_' . sha1($subject); }
		public static function errno(): int { return 1146; }
		public static function failure(\wpdb $conn): ?int { return $conn->last_error === '' ? null : 1146; }
	}
}

namespace ParkingManagement\API { class API {} }

namespace {
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_VERSION = 'test', PKMGMT_PLUGIN_DIR = __DIR__ . '/..', PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';

	class Redirect extends Error {}
	class WP_REST_Server { const READABLE = 'GET', CREATABLE = 'POST'; }
	class wpdb
	{
		public string $last_error = '';
		public int $insert_id = 5;
		public bool $ready = true;

		public function prepare(string $sql): string { return $sql; }
		public function get_row(): ?array { return null; }
		/** No table: no car park has moved. */
		public function get_results(): array { $this->last_error = 'no such table'; return []; }
		public function get_var(): ?string { return '1'; }
		public function insert(string $table): int { $GLOBALS['written'][] = $table; return 1; }
	}

	// As WordPress does: what is already encoded is not encoded again
	function esc_html(mixed $text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false); }
	function esc_attr(mixed $text): string { return esc_html($text); }
	function __(string $text, string $domain = ''): string { return $text; }
	function esc_html__(string $text, string $domain = ''): string { return esc_html($text); }
	function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value); }
	function slashed(mixed $value): mixed { return is_array($value) ? array_map('slashed', $value) : addslashes($value); }
	function add_action(): void {}
	function get_option(): string { return ''; }
	function update_option(): void {}
	function wp_enqueue_style(): void {}
	function wp_enqueue_script(): void {}
	function wp_localize_script(): void {}
	function pkmgmt_plugin_url(): string { return ''; }
	function inline_svg(): string { return ''; }
	function home_url(): string { return 'https://www.example.com'; }
	function nocache_headers(): void {}
	function wp_get_referer(): string { return home_url() . '/book/'; }
	function wp_redirect(string $url): void { throw new Redirect($url); }
	function sansAccent(string $text): string { return $text; }
	function latin1Text(mixed $text): mixed { return $text; }
	function generatePassword(): string { return 'x'; }
	function slug(string $text): string { return $text; }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }

	foreach (['../includes/interfaces', '../includes/html', '../includes/controller', 'booking/booking', 'price/price'] as $file) {
		require_once PKMGMT_PLUGIN_MODULES_DIR . "/$file.php";
	}

	$option = fn(string $label): array => ['enabled' => '1', 'price' => '5', 'label' => $label, 'checked' => '0'];
	$site = ['active' => '1', 'name' => 'Orly', 'airport' => 'orly', 'type' => ['ext' => '1', 'int' => '1', 'valet' => '1'], 'vehicle_types' => ['car' => '1', 'motorcycle' => '1'],
		'form' => ['terms_and_conditions' => '1', 'booking_page' => ['value' => 'https://www.example.com/book/'],
			'options' => ['keep_keys' => $option('Keys %s'), 'ev_charging' => $option('Charge %s'), 'cancellation_insurance' => $option('Cancel %s')]]];
	$sites = ['a7' => $site, 'b8' => ['name' => 'Second'] + $site];
	$refuse = true;
	$written = [];

	$failures = $checks = 0;
	$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
		$checks++;
		if ($got !== $expected) {
			$failures++;
			printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got, JSON_UNESCAPED_SLASHES), json_encode($expected, JSON_UNESCAPED_SLASHES));
		}
	};
	/** A request as WordPress gives it to the plugin, whose controller answers first. Gives the address it redirects to, or null. */
	$request = function (array $get, array $post = [], string $path = '/book/'): ?string {
		[$_GET, $_POST, $_SERVER['REQUEST_URI']] = [slashed($get), slashed($post), $path . ($get ? '?' . http_build_query($get) : '')];
		$_REQUEST = array_merge($_GET, $_POST);
		foreach ((new ReflectionClass(ParkingManagement\Booking::class))->getProperties(ReflectionProperty::IS_STATIC) as $property) {
			$property->setValue(null, null);
		}
		try {
			$controller = new ParkingManagement\controller();
			$controller->init();
			$controller->clean_address();
		} catch (Redirect $redirect) {
			return $redirect->getMessage();
		}
		return null;
	};
	/** The page of a form: its HTML, and the values it holds by field name. */
	$page = function (string $type) : array {
		$html = (new ParkingManagement\Booking(getParkingManagementInstance()))->shortcode($type);
		$dom = new DOMDocument();
		@$dom->loadHTML('<?xml encoding="utf-8">' . $html);
		$fields = [];
		foreach ((new DOMXPath($dom))->query("//form[@id='reservation' or @id='quote']//*[@name]") as $field) {
			if ($field->tagName === 'select') {
				$chosen = (new DOMXPath($dom))->query('.//option[@selected]', $field);
				$fields[$field->getAttribute('name')] = $chosen->length ? $chosen->item($chosen->length - 1)->getAttribute('value') : '';
			} elseif (!in_array($field->getAttribute('type'), ['radio', 'checkbox'], true) || $field->hasAttribute('checked')) {
				$fields[$field->getAttribute('name')] = $field->getAttribute('value');
			}
		}
		$alert = (new DOMXPath($dom))->query("//*[contains(@class, 'alert')]//*[@class='message']")->item(0);
		return [$html, $fields, $alert === null ? null : trim($alert->textContent), $dom];
	};

	$personal = ['nom' => 'Personname', 'prenom' => "Zoé d'Arc", 'code_postal' => '99123', 'ville' => 'Testville', 'pays' => '3', 'tel_port' => '+33639981234', 'mobile' => '0639981234',
		'email' => 'person@example.invalid', 'modele' => 'Testmodel', 'marque' => 'Testbrand', 'immatriculation' => 'TT-000-TT', 'destination' => 'Testtown', 'destination_id' => '77'];
	$stay = ['site_id' => 'b8', 'depart' => '2031-03-02 08:00', 'retour' => '2031-03-05 18:30', 'type_id' => '2', 'parking_type' => '1', 'nb_pax' => '6', 'keep_keys' => '1', 'ev_charging' => '1', 'cancellation_insurance' => '1'];

	// --- An address fills in the stay, never the customer's details, and shows no text of its own
	$request($personal + $stay + ['message' => ['error' => 'Call 0899000000'], 'total_amount' => '1', 'terminal' => ['depart' => '2']]);
	[$html, $fields, $alert] = $page('form');
	$check('address: the stay is filled in', array_intersect_key($fields, $stay), array_replace(array_intersect_key($fields, $stay), $stay));
	foreach ($personal as $name => $value) {
		$check("address: $name stays empty", $fields[$name] ?? '', '');
	}
	$check('address: no message', $alert, null);
	$check('address: none of its text in the page', array_values(array_filter([...array_values($personal), 'Call 0899'], fn($text) => strlen($text) > 2 && str_contains($html, $text))), []);

	// The link of the home page form, which adds an hour to a date that may have one
	$check('quote: only the dates go to the booking page', $request([], ['pkmgmt_action' => 'home-form', 'depart' => '2031-03-02', 'retour' => '2031-03-05', 'type_id' => '1'] + $personal),
		'https://www.example.com/book/?parking_type=0&depart=2031-03-02 00:00&retour=2031-03-05 00:00');
	$request(['parking_type' => '0', 'depart' => '2031-03-02 12:00 00:00', 'retour' => '2031-03-05 12:00 00:00']);
	[, $fields] = $page('form');
	$check('quote: its dates are filled in', [$fields['depart'], $fields['retour'], $fields['parking_type']], ['2031-03-02 12:00 00:00', '2031-03-05 12:00 00:00', '0']);
	$request(['site_id' => 'nowhere']);
	$check('address: an unknown car park is ignored', $page('form')[1]['site_id'], 'a7');

	// --- An address can't write in the page
	$code = '"><script>alert(1)</script>';
	foreach (['form', 'home-form'] as $type) {
		foreach ([...array_keys($personal), ...array_keys($stay), 'total_amount', 'aeroport', 'cgv_reservation'] as $name) {
			$request([$name => $code]);
			$check("$type: code in $name", str_contains($page($type)[0], '<script>'), false);
			$request([$name => [$code]]);
			$check("$type: list in $name", str_contains($page($type)[0], '<script>'), false);
		}
		foreach (['error', 'info'] as $kind) {
			$request(['message' => [$kind => $code]]);
			$check("$type: code in the message ($kind)", str_contains($page($type)[0], '<script>'), false);
		}
	}

	// --- A refused booking comes back in the same answer, as it was sent
	$booking = ['pkmgmt_action' => 'booking', 'terminal' => ['depart' => '2', 'arrivee' => '1'], 'cgv_reservation' => '1'] + $personal + $stay;
	$check('refused: no redirection', $request([], $booking), null);
	[$html, $fields, $alert, $dom] = $page('form');
	$check('refused: the reason is shown', $alert, 'Car park is full on 2031-03-02');
	$refuse = '2031-03-05';
	$check('full on the return day: said too', [$request([], $booking), $page('form')[2]], [null, 'Car park is full on 2031-03-05']);
	$refuse = true;
	$request([], $booking);
	$sent = array_diff_key($booking, ['mobile' => 1, 'terminal' => 1]) + ['terminal[depart]' => '2', 'terminal[arrivee]' => '1'];
	foreach ($sent as $name => $value) {
		$check("refused: $name comes back", $fields[$name] ?? null, $value);
	}
	$check('refused: the phone comes back', $fields['mobile'], $personal['tel_port']);
	$check('refused: the confirmation window too', $dom->getElementById('email2')->getAttribute('value'), $personal['email']);
	$request([], ['nom' => $code, 'email' => $code, 'depart' => $code] + $booking);
	$check('refused: code in a field', str_contains($page('form')[0], '<script>'), false);
	$request([]);
	[, $fields, $alert] = $page('form');
	$check('next visitor: nothing is left', [$fields['nom'], $fields['email'], $fields['depart'], $alert], ['', '', '', null]);

	// --- A booking is a form that is sent, never an address: an old one that holds more than a stay is replaced
	$written = [];
	$clean = '/book/?' . http_build_query($stay);
	$old = array_diff_key($booking, ['pkmgmt_action' => 1]) + ['total_amount' => '1', 'message' => ['error' => 'x']]; // as 5.7 made them
	$check('old address: only the stay is left', [$request($old), $request($booking), $written], [$clean, $clean, []]);
	parse_str(substr($clean, 7), $left);
	$check('.. which stays, the form filled in', [$request($left), array_intersect_key($page('form')[1], $stay)], [null, array_replace(array_intersect_key($fields, $stay), $stay)]);
	foreach (array_diff_key($personal, array_flip(['pays', 'modele', 'marque', 'destination', 'destination_id'])) as $name => $value) {
		$check(".. $name alone", $request([$name => $value] + $stay), $clean);
	}
	$check('.. without a stay that can be read', $request(['site_id' => 'nowhere', 'depart' => $code, 'email' => $personal['email']]), '/book/');
	foreach (['//other.example/book/', '/\\other.example/book/', '///other.example/book/'] as $path) {
		$check(".. on this website only: $path", $request($old, [], $path), '/other.example/book/?' . http_build_query($stay));
	}
	$check('.. a form sent from it keeps its content', $request($old, ['other' => '1']), null);
	$check('address of something else: left as it is', [$request(['email' => 'x@example.invalid', 'nom' => 'x']), $request(['pkmgmt_action' => 'booking'])], [null, null]);
	$check('address that follows a booking or a payment: left as it is', $request(['order_id' => '12', 'pkmgmt_code' => 'abc', 'from' => 'provider', 'session_id' => 'cs_1']), null);

	// --- What the price needs is one list, the same everywhere, without any detail of the customer
	$source = fn(string $file): string => file_get_contents(PKMGMT_PLUGIN_MODULES_DIR . "/$file");
	$list = defined('ParkingManagement\Price::FIELDS') ? ParkingManagement\Price::FIELDS : [];
	preg_match_all('/getData\(\$data, \'(\w+)\'\)/', $source('price/price.php'), $read);
	$sorted = function (array $names): array { $names = array_values(array_unique($names)); sort($names); return $names; };
	$check('price: the list is what it reads', $sorted($list), $sorted($read[1]));
	$check('price: nothing of the customer', array_values(array_intersect($list, array_keys($personal))), []);
	foreach (['form.js', 'home_form.js'] as $file) {
		$script = $source("booking/js/$file");
		preg_match('/priceFields = \[(.*?)]/s', $script, $match);
		$check("$file: the same list", preg_match_all("/'(\w+)'/", $match[1] ?? '', $names) ? $names[1] : [], $list);
		$check("$file: a price that comes late is not shown", str_contains($script, 'if (request !== lastPriceRequest)') || preg_match('/v1\/prices.*?async: false/s', $script) === 1, true);
		$check("$file: never the whole form", str_contains($script, '.serialize()'), false);
		preg_match_all('/data: (.+),?$/m', $script, $data);
		$check("$file: what the requests hold", array_values(array_diff(array_map(fn($d) => rtrim($d, ','), $data[1]), ['{site_id: siteId}', "priceRequest('#reservation')", "priceRequest('#quote')"])), []);
	}

	// --- Where the plugin sends the browser: every redirection is known here
	$redirects = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PKMGMT_PLUGIN_DIR, FilesystemIterator::SKIP_DOTS)) as $file) {
		$path = substr($file->getPathname(), strlen(PKMGMT_PLUGIN_DIR) + 1);
		if (preg_match('#^(includes|modules|load|wp-)[^.]*\.php$#', $path) && preg_match_all('/(?:wp_redirect|wp_safe_redirect|http_build_query|(?<!get_)header)\((?!\'(?:Content-Length|Connection)).*/', file_get_contents($file->getPathname()), $match)) {
			foreach ($match[0] as $call) {
				$redirects[] = "$path: $call";
			}
		}
	}
	sort($redirects);
	$check('redirections of the plugin', $redirects, [
		'includes/controller.php: http_build_query(\\Booking\\Form::address());', // the stay only, above
		'includes/controller.php: wp_redirect($url);', // home page form, above
		'includes/controller.php: wp_redirect(\'/\' . ltrim(strtok($_SERVER[\'REQUEST_URI\'], \'?\'), \'/\\\\\') . ($stay === \'\' ? \'\' : "?$stay"));',
		'modules/booking/booking.php: wp_redirect($paid_page ?: $this->confirmationPage($order_id, $site));',
		'modules/booking/booking.php: wp_redirect($paid_page ?: $this->confirmationPage($order_id, $site));', // same, once the car park has moved
		'modules/booking/booking.php: wp_redirect($this->confirmationPage($order_id, $site));',
		'modules/booking/includes/moved_parking.php: http_build_query($address + [\'site\' => (string)wp_parse_url(home_url(), PHP_URL_HOST)]);', // the stay only, see moved_parking_test.php
		'modules/booking/includes/supabase_client.php: http_build_query($query);', // asks Supabase for a car park or an option
		'modules/payment/includes/payplug.php: wp_redirect($this->payment_url);',
		'modules/payment/includes/stripe.php: wp_redirect($this->payment_url);',
	]);

	echo $failures ? "$failures of $checks checks failed\n" : "All tests passed ($checks checks)\n";
	exit($failures ? 1 : 0);
}
