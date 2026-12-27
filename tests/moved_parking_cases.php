<?php
// The cases of moved_parking_test.php.

use Booking\LatePayment;
use Booking\MovedParking;
use Booking\Order;
use Booking\OrderLink;
use Booking\WebsiteVersion;
use ParkingManagement\API\PayplugAPI;
use ParkingManagement\API\StripeAPI;
use ParkingManagement\Booking;
use ParkingManagement\Logger;
use ParkingManagement\Notification;
use ParkingManagement\ParkingManagement;
use ParkingManagement\Payment;
use ParkingManagement\PaymentID;

$failures = $checks = 0;
$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
	$checks++;
	if ($got !== $expected) {
		$failures++;
		printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got, JSON_UNESCAPED_SLASHES), json_encode($expected, JSON_UNESCAPED_SLASHES));
	}
};

// parkineo's tables (sql/08-parking-deplace.sql, sql/10-sites-wordpress.sql)
$tables = [
	'tbl_parking_deplace' => "(`site_id` INT NOT NULL PRIMARY KEY, `etat` VARCHAR(20) NOT NULL, `depuis` DATETIME NOT NULL, `slug` VARCHAR(100) NOT NULL DEFAULT '')",
	'tbl_supabase_commande' => '(`booking_id` CHAR(36) NOT NULL PRIMARY KEY, `id_commande` INT NULL)',
	'tbl_site_wordpress' => '(`site` VARCHAR(255) NOT NULL PRIMARY KEY, `version` VARCHAR(20) NOT NULL, `vu` DATETIME NOT NULL)',
	'tbl_supabase_paiement' => "(`cle` VARCHAR(100) NOT NULL PRIMARY KEY, `id_commande` INT NOT NULL, `montant` INT NOT NULL, `date_paiement` DATETIME NOT NULL, `moyen` VARCHAR(20) NOT NULL, `etat` VARCHAR(20) NOT NULL DEFAULT 'attente')",
];
$create = function (string ...$names) use ($wpdb, $tables): void {
	foreach ($names as $name)
		$wpdb->pdo->exec("CREATE TABLE `$name` $tables[$name]");
};
$drop = function (string ...$names) use ($wpdb): void {
	foreach ($names as $name)
		$wpdb->pdo->exec("DROP TABLE IF EXISTS `$name`");
};
$drop(...array_keys($tables));

$home = 'https://www.example.com';
$site = function (string $provider = 'stripe', bool $redirect = true): array {
	$pages = ['secret_key' => ['value' => 'k'], 'webhook_secret_key' => ['value' => 'w'], 'notification_url' => ['value' => ''],
		'success_page' => ['value' => 'https://www.example.com/paid/'], 'cancel_page' => ['value' => 'https://www.example.com/pending/']];
	return ['active' => '1', 'name' => 'Parking', 'airport' => 'orly', 'info' => ['mobile' => '01 23 45 67 89'], 'form' => ['validation_page' => ['value' => 'https://www.example.com/booked/']],
		'payment' => ['enabled' => '1', 'name' => $provider, 'active-test' => '0', 'redirect-to-provider' => $redirect ? '1' : '0', 'valid-on-payment' => '0', 'properties' => [$provider => $pages]],
		'notification' => ['mail' => array_fill_keys(['host', 'login', 'password', 'sender'], ['value' => 'x']), 'sms' => ['type' => 'AWS', 'user' => 'u', 'password' => 'p']],
		'mail_templates' => ['confirmation' => ['value' => 'Order {order_id}'], 'cancellation' => ['value' => 'order_id={order_id}']], 'sms_template' => 'Order {order_id}'];
};
$sites = [7 => $site(), 8 => ['airport' => 'roissy', 'name' => 'Other'] + $site()];
$sessions = $sent = $paid_at = [];

const WAIT = 'The bookings of this car park are being updated. Please try again in a few minutes.';
const MOVED = 'This car park is now booked on parkingofficiel.fr.';
const ON_ARRIVAL = 'Your booking is valid. You will pay at the car park when you arrive. Phone: 01 23 45 67 89';
const RECEIVED = 'We have received your payment. Our team will contact you to confirm your booking.';
const HANDLED = 'You already have a booking for this vehicle on these dates, paid or handled by our team. Nothing was changed: please contact us.';

/** Puts the car park 1 (Orly) in a state, '' for none. */
$move = function (string $state = '', string $since = '-1 hour', string $slug = 'parking-orly') use ($wpdb): void {
	$wpdb->pdo->exec('DELETE FROM `tbl_parking_deplace`');
	if ($state !== '')
		$wpdb->pdo->exec("INSERT INTO `tbl_parking_deplace` (`site_id`, `etat`, `depuis`, `slug`) VALUES (1, '$state', '" . date('Y-m-d H:i:s', strtotime($since)) . "', '$slug')");
};
$count = fn(string $table): int => (int)$wpdb->get_var("SELECT COUNT(*) FROM `$table`");
$forget = function (): void {
	(new ReflectionProperty(OrderLink::class, 'known'))->setValue(null, []);
	(new ReflectionProperty(\Payment\Stripe::class, 'open'))->setValue(null, null);
	(new ReflectionProperty(Booking::class, 'refusal'))->setValue(null, null);
	(new ReflectionProperty(MovedParking::class, 'shown'))->setValue(null, null);
	Logger::$errors = $GLOBALS['sent'] = $_GET = $_POST = $_REQUEST = $_COOKIE = [];
};
/** A message with its button: [text, address]. */
$notice = function (string $html): array {
	preg_match('#^(.*?)(?:<p[^>]*><a class="btn btn-primary" href="([^"]*)">Book on parkingofficiel.fr</a></p>)?$#s', $html, $m);
	return [html_entity_decode($m[1]), html_entity_decode($m[2] ?? '')];
};
/** Sends the form. Gives where the browser goes, or what the form says; the orders, customers and cars written; what was sent. */
$send = function (array $form, string $browser = 'a') use ($count, $forget, $notice): array {
	$forget();
	$_COOKIE = ['pkmgmt_browser' => str_repeat($browser, 32)];
	$_REQUEST = $_POST = $form;
	$before = [$count('tbl_commande'), $count('tbl_membre'), $count('tbl_vehicule')];
	try {
		(new Booking(new ParkingManagement()))->record();
		$to = $notice((string)(new ReflectionProperty(Booking::class, 'refusal'))->getValue());
	} catch (Redirect $r) {
		$to = preg_replace(['/pkmgmt_code=\w+/', '#https://www.example.com#'], ['CODE', ''], $r->getMessage());
	}
	return [$to, array_map(fn(int $now, int $then): int => $now - $then, [$count('tbl_commande'), $count('tbl_membre'), $count('tbl_vehicule')], $before), $GLOBALS['sent']];
};
$n = 0;
$form = function (array $more = []) use (&$n): array {
	$n++;
	$day = fn(int $d): string => date('Y-m-d', strtotime('+' . (10 + $d) . ' days'));
	return $more + ['site_id' => '7', 'email' => "c$n@example.com", 'nom' => 'Client', 'prenom' => 'Test', 'code_postal' => '75001', 'ville' => 'Paris', 'pays' => '1', 'tel_port' => '+33600000000', 'type_id' => '1', 'parking_type' => '0', 'nb_pax' => '2',
		'marque' => 'Brand', 'modele' => 'Model', 'immatriculation' => sprintf('AA-%03d-AA', $n), 'terminal' => ['depart' => '1', 'arrivee' => '1'], 'destination' => 'Rome', 'depart' => $day(0) . ' 08:00', 'retour' => $day(3) . ' 18:00'];
};
$address = fn(array $f, string $place = 'outside'): string => 'https://parkingofficiel.fr/parking/parking-orly/reservation?depart=' . urlencode(str_replace(' ', 'T', $f['depart']))
	. '&retour=' . urlencode(str_replace(' ', 'T', $f['retour'])) . "&vehicule=car&place=$place&personnes={$f['nb_pax']}&site=www.example.com";
$newest = fn(): int => (int)$wpdb->get_var('SELECT MAX(`id_commande`) FROM `tbl_commande`');
$row = fn(int $id): array => $wpdb->get_row("SELECT * FROM `tbl_commande` WHERE `id_commande` = $id");
$state = fn(int $id): array => array_map('intval', array_values($wpdb->get_row("SELECT `annulation`, `status`, `paye`, `paiement_id` FROM `tbl_commande` WHERE `id_commande` = $id")));
$set = fn(int $id, array $values): int => $wpdb->update('tbl_commande', $values, ['id_commande' => $id]);
/** Books while the car park is still here. Gives [order, its form, its payment page]. */
$book = function (array $more = []) use ($send, $form, $newest, $move): array {
	$move();
	$f = $form($more);
	$got = $send($f);
	if ($got[1] !== [1, 1, 1])
		throw new LogicException('not booked: ' . json_encode($got));
	return [$newest(), $f, end($GLOBALS['sessions'])];
};
/** Opens an address: what the page says, and what was sent. */
$open = function (string $url) use ($forget, $notice): array {
	$forget();
	parse_str((string)parse_url($url, PHP_URL_QUERY), $_GET);
	$pm = new ParkingManagement();
	$html = match (parse_url($url, PHP_URL_PATH)) {
		'/paid/', '/booked/' => (new Notification($pm))->shortcode('confirmation'),
		'/pending/' => (new Notification($pm))->shortcode('cancellation'),
		'/payment/' => (new Payment($pm))->shortcode('stripe'),
	};
	return [str_contains($html, '"purchase"') ? 'purchase' : $notice($html), $GLOBALS['sent']];
};
$link = function (int $id, string $page): string { OrderLink::allow($id); return "https://www.example.com/$page/?" . OrderLink::query($id, $page === 'payment' ? 'payment' : 'confirmation'); };
$success = fn(object $s): string => str_replace('{CHECKOUT_SESSION_ID}', $s->id, $s->success_url);
$webhook = function (object $s, int $time) use ($forget): void { $forget(); (new StripeAPI())->create_item(new WP_REST_Request('7', json_encode([$s->id, $time]))); };
$late = fn(): array => array_map(fn(array $r): array => [$r['cle'], (int)$r['id_commande'], (int)$r['montant'], $r['date_paiement'], $r['moyen']], $wpdb->get_results('SELECT * FROM `tbl_supabase_paiement` ORDER BY `cle`'));
$both = ['Summary of your order', 'SMS'];
$same = ['resauuid' => 0, 'id_commande' => 0, 'facture_id' => 0, 'membre_id' => 0, 'date' => 0, 'remarque' => 0];

// --- Not moved: nothing changes, with the table or without it
$_SERVER += ['HTTP_REFERER' => 'https://www.example.com/book/', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'test'];
$n = 1;
$f = $form();
$without = $send($f);
$row_without = array_diff_key($row($newest()), $same);
$create('tbl_parking_deplace', 'tbl_supabase_commande', 'tbl_supabase_paiement');
$wpdb->pdo->exec('DELETE FROM `tbl_commande`');
$wpdb->pdo->exec('DELETE FROM `tbl_vehicule`');
$wpdb->pdo->exec("DELETE FROM `tbl_membre` WHERE `email` = 'c2@example.com'");
$sessions = [];
$wpdb->pdo->exec('DELETE FROM `wp_options`');
$check('no table, then an empty table: same answer', $send($f), $without);
$check('.. booked', $without, ['https://checkout.example/cs_live_1', [1, 1, 1], $both]);
$check('.. same order written', array_diff_key($row($newest()), $same), $row_without);
$wpdb->pdo->exec("INSERT INTO `tbl_parking_deplace` (`site_id`, `etat`, `depuis`, `slug`) VALUES (1, 'parkineo', '2026-01-01', 'parking-orly')");
$check('came back to parkineo: booked', $send($form())[1], [1, 1, 1]);

// --- Moved, or being moved: no order, no customer, no car, no message sent
foreach (['preparation' => WAIT, 'retour' => WAIT, 'deplace' => MOVED] as $etat => $text) {
	$move($etat);
	$f = $form();
	$check("$etat: refused", $send($f), [[$text, $etat === 'deplace' ? $address($f) : ''], [0, 0, 0], []]);
	$check("$etat: the other car park still sells", $send($form(['site_id' => '8']))[1], [1, 1, 1]);
}
$check('moved: nothing in the error log', Logger::$errors, []);
$move('deplace', slug: '');
$check('moved without an address: its phone number', $send($form())[0], ['This car park is no longer booked on this website. Please contact us. Phone: 01 23 45 67 89', '']);

// --- The address holds the stay and this website, nothing about the customer
$move('deplace');
$url = fn(array $stay): string => str_replace('https://parkingofficiel.fr/parking/parking-orly/reservation?', '', (string)MovedParking::of(1)->url($stay));
$check('address: motorcycle, inside', $url(['depart' => '2031-03-02 08:00', 'retour' => '2031-03-05T18:30:07', 'type_id' => '2', 'parking_type' => '1', 'nb_pax' => '4', 'email' => 'c@example.com', 'immatriculation' => 'AA']),
	'depart=2031-03-02T08%3A00&retour=2031-03-05T18%3A30&vehicule=moto&place=inside&personnes=4&site=www.example.com');
$check('address: van, valet, passengers not asked', $url(['depart' => '2031-03-02 08:00', 'retour' => '2031-03-05 18:30', 'type_id' => '3', 'parking_type' => '2']), 'depart=2031-03-02T08%3A00&retour=2031-03-05T18%3A30&vehicule=van&place=inside&site=www.example.com');
$check('address: hours at the quarter before', $url(['depart' => '2031-03-02 08:05', 'retour' => '2031-03-05 23:59:03']), 'depart=2031-03-02T08%3A00&retour=2031-03-05T23%3A45&vehicule=car&place=outside&site=www.example.com');
foreach ([[], ['depart' => '2031-03-02 08:00'], ['depart' => '"><script>', 'retour' => '2031-03-05 18:30'], ['depart' => ['x'], 'retour' => ['y']]] as $stay)
	$check('address: no stay ' . json_encode($stay), $url($stay), 'site=www.example.com');
$check('no address before the move', (function () use ($move) { $move('preparation'); return MovedParking::of(1)->url([]); })(), null);

// --- The state can't be read: no order either, except when the table doesn't exist
$move();
foreach ([1142 => 'no right on the table', 1045 => 'login refused', 2006 => 'connection lost'] as $number => $why) {
	$refused = ['tbl_parking_deplace' => $number];
	$start = microtime(true);
	$check("$why: refused", $send($form()), [[WAIT, ''], [0, 0, 0], []]);
	$check("$why: said once in the log, asked twice only when it can come back", [preg_grep('/state of the car parks/', Logger::$errors) !== [], microtime(true) - $start > 0.2], [true, $number === 2006]);
}
foreach (['connection lost once: booked' => [2006, [1, 1, 1]], 'refused once: not asked again' => [1142, [0, 0, 0]]] as $what => [$number, $written]) {
	$refused = ['tbl_parking_deplace' => [$number]];
	$check($what, $send($form())[1], $written);
}
$refused = [];
$drop('tbl_parking_deplace');
$check('table missing: booked', $send($form())[1], [1, 1, 1]);
$create('tbl_parking_deplace');

// --- The move begins between the first look and the order
foreach (['preparation' => WAIT, 'deplace' => MOVED] as $etat => $text) {
	$move();
	$f = $form();
	$before_insert = ['tbl_commande' => fn() => $move($etat)];
	$got = $send($f);
	$before_insert = [];
	$check("$etat at the last moment: no order, no car", [$got[0], $got[1][0], $got[1][2], $got[2]], [[$text, $etat === 'deplace' ? $address($f) : ''], 0, 0, []]);
}
[$id, $f] = $book();
$before = $row($id);
$wpdb->meanwhile = fn() => $move('deplace');
$check('corrected at that moment: the order stays as it was', [$send(['retour' => substr($f['retour'], 0, 11) . '20:00'] + $f), $row($id)], [[[HANDLED, ''], [0, 0, 0], []], $before]);
[$id, $f, $s] = $book();
$wpdb->meanwhile = fn() => $move('preparation');
$check('left its payment at that moment: not put on hold', [$open($s->cancel_url), $state($id)], [[['', ''], []], [0, 1, 0, 0]]);

// --- Same booking sent again after the move
[$id, $f, $s] = $book();
$move('deplace');
$before = $row($id);
$check('not paid, still counts: to be paid on arrival', [$send($f), $row($id), $s->status], [[[ON_ARRIVAL, ''], [0, 0, 0], []], $before, 'open']);
$check('.. changed: nothing changed, call us', [$send(['nb_pax' => '4'] + $f), $row($id)], [[[HANDLED, ''], [0, 0, 0], []], $before]);
$price = fn(array $data): array => ['total' => 99, 'total_reel' => 99, 'nb_jour' => 3];
$check('.. prices changed since: still valid', $send($f)[0], [ON_ARRIVAL, '']);
$price = null;
$check('.. from another browser: exists already, its summary again', $send($f, 'b'), [['This booking already exists. Its confirmation was sent to this email address.', ''], [0, 0, 0], ['Summary of your order']]);
foreach (['preparation' => WAIT, 'deplace' => MOVED] as $etat => $text) {
	[$id, $f, $s] = $book();
	$open($s->cancel_url);
	$check("on hold, then $etat", [$state($id)[0], $move($etat)], [2, null]);
	$check('.. book again there, with the same dates', [$send($f), $state($id)], [[[$text, $etat === 'deplace' ? $address($f) : ''], [0, 0, 0], []], [2, 1, 0, 0]]);
	$check('.. its payment page is closed once it is booked there', $s->status, $etat === 'deplace' ? 'expired' : 'open');
	$move();
	$check('.. and goes on as before if the car park comes back', [$send($f)[1], $state($id)], [[0, 0, 0], [0, 1, 0, 0]]);
}
[$id, $f, $s] = $book();
$s->payment_status = 'paid';
$webhook($s, time());
$move('deplace');
$check('paid before the move: its confirmation, as always', $send($f), ["/booked/?order_id=$id&CODE", [0, 0, 0], []]);
[$id, $f, $s] = $book();
$open($s->cancel_url);
$move('deplace');
$s->payment_status = 'paid';
$check('on hold, paid meanwhile, sent again: goes to the page of the payment', $send($f)[0], str_replace('https://www.example.com', '', $success($s)));
$check('.. which says that it was received', $open($success($s)), [[RECEIVED, ''], []]);
$check('.. and so does the form', $send($f)[0], [RECEIVED, '']);

// --- Pages of an order that is not paid
foreach (['preparation' => WAIT, 'deplace' => MOVED, 'retour' => WAIT] as $etat => $text) {
	[$id, $f, $s] = $book();
	$move($etat);
	$before = [$row($id), count($sessions)];
	$payment = $link($id, 'payment');
	$check("$etat, back from the payment: valid, no email", $open($s->cancel_url), [[ON_ARRIVAL, ''], []]);
	$check("$etat, payment page: valid, nothing to pay here", $open($payment), [[ON_ARRIVAL, ''], []]);
	$check("$etat: nothing changed", [$row($id), count($sessions)], $before);
	[$id, $f, $s] = $book(['nb_pax' => '1']);
	$payment = $link($id, 'payment');
	$open($s->cancel_url);
	$move($etat);
	$expected = [[$text, $etat === 'deplace' ? $address($f) : ''], []];
	$pages = count($sessions);
	$check("$etat, on hold, back from the payment again", $open($s->cancel_url), $expected);
	$check("$etat, on hold, payment page", $open($payment), $expected);
	$check("$etat, on hold, address without its code: no dates", $open("https://www.example.com/payment/?order_id=$id"), [[$text, $etat === 'deplace' ? 'https://parkingofficiel.fr/parking/parking-orly/reservation?site=www.example.com' : ''], []]);
	$check("$etat, on hold: no new payment", [count($sessions), $state($id)], [$pages, [2, 1, 0, 0]]);
	$set($id, ['annulation' => 1]);
	$check("$etat, cancelled by the staff: as always", [$open($s->cancel_url)[0], $open($payment)[0][0]], [['', ''], 'This booking can no longer be paid online. Please contact us.']);
}
[$id, , $s] = $book(['site_id' => '8']);
$move('deplace');
$check('the other car park: on hold as always', [$open($s->cancel_url), $state($id)], [[['', ''], ['Pending payment']], [2, 1, 0, 0]]);

// --- Late payments. Date of the order: kept once the car park has moved
$day = fn(int $time): string => date('Y-m-d H:i:s', $time);
$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
foreach (['preparation', 'deplace', 'retour'] as $etat) {
	[$id, $f, $s] = $book();
	$ordered = $row($id)['date'];
	$set($id, ['date' => '2026-01-02 03:04:05']);
	$move($etat);
	$s->payment_status = 'paid';
	$now = time();
	$at = $paid_at[$s->payment_intent] = $now - 7;
	$webhook($s, $now - 2);
	$kept = [[$s->payment_intent, $id, 4500, $day($at), 'Stripe']];
	$check("$etat: paid here, and kept for the new back office", [$state($id), $row($id)['date'], $row($id)['date_paiement'], $late()], [[0, 2, 45, 12], '2026-01-02 03:04:05', $day($at), $kept]);
	$check('.. its return page: summary and purchase, once', [$open($success($s)), $late()], [['purchase', $both], $kept]);
	$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');

	[$id, $f, $s] = $book();
	$open($s->cancel_url);
	$move($etat);
	$s->payment_status = 'paid';
	$at = $paid_at[$s->payment_intent] = $now - 60;
	$got = $open($success($s));
	$check("$etat, on hold: money kept, place gone except before the copy", [$got[0] === 'purchase' ? 'purchase' : $got[0][0], $state($id), $late()],
		[$etat === 'preparation' ? 'purchase' : RECEIVED, [$etat === 'preparation' ? 0 : 2, 2, 45, 12], [[$s->payment_intent, $id, 4500, $day($at), 'Stripe']]]);
	$check('.. in the log for the staff', count(preg_grep('/without a place/', Logger::$errors)), $etat === 'preparation' ? 0 : 1);
	$before = $row($id);
	$webhook($s, time());
	$check('.. its notification after the page: once', [$row($id), count($late())], [$before, 1]);
	$check('.. the page again', $open($success($s))[0], [$etat === 'preparation' ? '' : RECEIVED, '']);
	$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
}
[$id, , $s] = $book();
$set($id, ['date' => '2026-01-02 03:04:05']);
$s->payment_status = 'paid';
$at = time() - 7;
$webhook($s, $at);
$check('not moved: the order takes the date of its payment, nothing kept', [$row($id)['date'], $late()], [$day($at), []]);
$move('deplace', '-5 seconds');
$paid_at[$s->payment_intent] = time() - 7;
$webhook($s, time());
$check('paid before the move, notified again after it: nothing', [$late(), $state($id)], [[], [0, 2, 45, 12]]);
$open($success($s));
$check('.. its return page either', $late(), []);
[$id, , $s] = $book();
$set($id, ['paye' => 45, 'status' => 2, 'paiement_id' => 4]);
$move('deplace');
$s->payment_status = 'paid';
$webhook($s, time());
$check('paid on site before, then online after the move: kept too, for a refund', [array_column($late(), 1), $state($id)], [[$id], [0, 2, 45, 4]]);
$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');

// The copy knows a payment by its date: one second apart, it would count twice. The clock moves between the two writes
$apart = fn() => usleep(1100000);
foreach (['preparation', 'deplace', 'retour', 'not known'] as $etat) {
	foreach (['Stripe', 'Stripe, return page first', 'PayPlug', 'myPOS'] as $way) {
		$sites[7] = $way === 'PayPlug' ? $site('payplug') : $site();
		[$id, , $s] = $book();
		$etat === 'not known' ? $refused = ['tbl_parking_deplace' => 1142] : $move($etat);
		$number = "number-$id";
		if (str_starts_with($way, 'Stripe')) {
			$s->payment_status = 'paid';
			$paid_at[$number = $s->payment_intent] = time() - 3;
		}
		$notify = function () use ($way, $id, $s, $number, $webhook, $forget): void {
			if (str_starts_with($way, 'Stripe')) {
				$webhook($s, time());
				return;
			}
			$forget();
			if ($way === 'myPOS') {
				(new Order())->update_payment($id, date('Y-m-d H:i:s'), 45, PaymentID::MYPOS, $number);
				return;
			}
			Payplug\Notification::$answer = new Payplug\Resource\APIResource($number, $id, 4500, $GLOBALS['paid_at'][$number] ??= time() - 3);
			(new PayplugAPI())->create_item(new WP_REST_Request('7', '{}'));
		};
		$wpdb->meanwhile = $apart;
		$way === 'Stripe, return page first' ? $open($success($s)) : $notify();
		$first = [$late(), $row($id)['date_paiement']];
		$check("$way, $etat: one payment, the same date in both tables, not more than the order", [count($first[0]), $first[0][0][3], $first[0][0][2] <= $row($id)['paye'] * 100], [1, $first[1], true]);
		usleep(1100000);
		$notify();
		if ($way === 'Stripe')
			$open($success($s));
		$check('.. announced again: nothing changes', [$late(), $row($id)['date_paiement']], $first);
		$wpdb->meanwhile = null;
		$refused = [];
		$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
	}
}
$sites[7] = $site();

$late_for = function (string $end, bool $known) use ($book, $move, $set, $wpdb, $late): array {
	[$id] = $book();
	$set($id, ['depart' => '2026-01-01', 'arrivee' => $end]);
	if ($known)
		$wpdb->pdo->exec("INSERT INTO `tbl_supabase_commande` VALUES ('booking-$id', $id)");
	$move('deplace', '2026-02-10 10:00:00');
	(new Order())->update_payment($id, date('Y-m-d H:i:s'), 45, PaymentID::PAYPLUG, "pay_$id");
	$kept = array_column($late(), 4);
	$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
	return $kept;
};
$check('order that ends on the day of the move: kept', $late_for('2026-02-10', false), ['PayPlug']);
$check('order over before, unknown to the new back office: stays here', $late_for('2026-02-09', false), []);
$check('order over before, known there: kept', $late_for('2026-02-09', true), ['PayPlug']);
$refused = ['tbl_supabase_commande' => 1142];
$check('known there can not be read: by the date alone', [$late_for('2026-02-09', true), $late_for('2026-02-10', false)], [[], ['PayPlug']]);
$refused = [];

$move();
foreach ([[PaymentID::STRIPE, 'Stripe'], [PaymentID::PAYPLUG, 'PayPlug'], [PaymentID::MYPOS, 'MyPos']] as [$provider, $name]) {
	[$id] = $book();
	$move('deplace');
	// 19.99 * 100 is a little less than 1999
	(new Order())->update_payment($id, '2026-12-27 10:00:00', 19.99, $provider, "number-$name");
	$check("$name: number, cents, name", $late(), [["number-$name", $id, 1999, '2026-12-27 10:00:00', $name]]);
	$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
}
$payplug = $site('payplug');
$sites[7] = $payplug;
[$id] = $book();
$move('deplace');
$at = time() - 90;
$paid = new Payplug\Resource\APIResource('pay_7', $id, 4500, $at);
foreach ([1, 2] as $_) {
	$forget();
	Payplug\Notification::$answer = $paid;
	// As WordPress leaves it
	date_default_timezone_set('UTC');
	(new PayplugAPI())->create_item(new WP_REST_Request('7', '{}'));
}
$check('PayPlug, its notification twice: the same date in both tables, in Paris time', [$row($id)['date_paiement'], $late()], [$day($at), [['pay_7', $id, 4500, $day($at), 'PayPlug']]]);
$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
$sites[7] = $site();
foreach (['refused' => ['tbl_supabase_paiement' => 1142], 'missing' => []] as $why => $refused) {
	[$id, , $s] = $book();
	$move('deplace');
	if ($why === 'missing')
		$drop('tbl_supabase_paiement');
	$s->payment_status = 'paid';
	$webhook($s, time());
	$check("list of payments $why: paid here all the same, and said in the log", [$state($id), count(preg_grep('/not kept for the new back office/', Logger::$errors))], [[0, 2, 45, 12], 1]);
}
$create('tbl_supabase_paiement');
$refused = ['tbl_parking_deplace' => 1142];
[$id, $s] = (function () use (&$refused, $book) { $keep = $refused; $refused = []; [$id, , $s] = $book(); $refused = $keep; return [$id, $s]; })();
$s->payment_status = 'paid';
$webhook($s, time());
$check('state not known: paid here, kept in case, and said in the log', [$state($id), array_column($late(), 1), count(preg_grep('/while the state of its car park/', Logger::$errors))], [[0, 2, 45, 12], [$id], 1]);
$webhook($s, time() + 5);
$check('.. notified again: once', count($late()), 1);
$refused = [];
[$id, , $s] = $book();
$s->payment_status = 'paid';
$webhook($s, time());
$wpdb->pdo->exec('DELETE FROM `tbl_supabase_paiement`');
$refused = ['tbl_parking_deplace' => 1142];
$webhook($s, time());
$check('.. already paid when it was still read: not kept', $late(), []);
$refused = [];

// --- What the settings page asks. Writes nothing
$errors = fn(): array => [MovedParking::error($wpdb), LatePayment::error($wpdb), WebsiteVersion::error($wpdb)];
$counts = fn(): array => array_map($count, array_keys($tables));
$create('tbl_site_wordpress');
$before = $counts();
$check('settings: all right', $errors(), [null, null, null]);
$refused = ['tbl_parking_deplace' => 1142, 'tbl_supabase_paiement' => 1143, 'tbl_site_wordpress' => 1044];
$check('settings: no rights', $errors(), [1142, 1143, 1044]);
$refused = [];
$check('settings: nothing written', $counts(), $before);
$wpdb->ready = false;
$check('settings: no connection', in_array(null, $errors(), true), false);
$wpdb->ready = true;

// --- The version that parkineo waits for before a move
$tell = function () use ($wpdb, $forget): array {
	$forget();
	WebsiteVersion::tell();
	return [array_map(fn(array $r): array => [$r['site'], $r['version'], abs(strtotime($r['vu'] . ' UTC') - time()) < 5], $wpdb->get_results('SELECT * FROM `tbl_site_wordpress`')), count(Logger::$errors)];
};
$next = fn(): int => (int)round(((int)explode('|', $GLOBALS['options']['pkmgmt_version_told'])[1] - time()) / 3600);
$line = [['www.example.com', '5.9.0', true]];
$options = [];
$move();
$check('version: told', [$tell(), $next()], [[$line, 0], 24]);
$wpdb->pdo->exec('DELETE FROM `tbl_site_wordpress`');
$check('.. once a day', $tell(), [[], 0]);
$options['pkmgmt_version_told'] = '5.9.0|' . (time() - 1);
$check('.. the next day', $tell(), [$line, 0]);
$wpdb->pdo->exec("UPDATE `tbl_site_wordpress` SET `version` = '5.8.2', `vu` = '2026-01-01'");
$options['pkmgmt_version_told'] = '5.8.2|' . (time() + 80000);
$check('.. at once with a new version, on the same line', $tell(), [$line, 0]);
$move('deplace');
$options = [];
$check('.. also once a car park has moved', $tell(), [$line, 0]);
$wpdb->pdo->exec('DELETE FROM `tbl_site_wordpress`');
foreach (['tbl_parking_deplace' => 'state can not be read', 'tbl_site_wordpress' => 'line refused'] as $table => $why) {
	[$options, $refused] = [[], [$table => 1142]];
	$check("version, $why: not told, one line in the log", [$tell(), $next()], [[[], 1], 1]);
	$check('.. and quiet for an hour', $tell(), [[], 0]);
}
$refused = [];
foreach (['tbl_parking_deplace', 'tbl_site_wordpress'] as $table) {
	$options = [];
	$drop($table);
	$forget();
	WebsiteVersion::tell();
	$check("version, $table missing: not told, nothing in the log", [$next(), Logger::$errors], [1, []]);
	$create($table);
	$check('.. nor any line', $count('tbl_site_wordpress'), 0);
}

$options = [];
$forget();
[$kept, $wpdb] = [$wpdb, null];
WebsiteVersion::tell();
$wpdb = $kept;
$check('version, unexpected failure: the page goes on, one line in the log', count(Logger::$errors), 1);

$drop(...array_keys($tables));
echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
exit($failures === 0 ? 0 : 1);
