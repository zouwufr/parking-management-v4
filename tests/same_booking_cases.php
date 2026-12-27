<?php
// The cases of same_booking_test.php. The table refuses two orders of a customer with the same hours.

use Booking\Order;
use Booking\OrderLink;
use Booking\RecentOrders;
use Booking\SameBooking;
use ParkingManagement\Booking;
use ParkingManagement\Logger;
use ParkingManagement\Notification;
use ParkingManagement\OptionLines;
use ParkingManagement\ParkingManagement;
use ParkingManagement\PaymentID;

$failures = $checks = 0;
$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
	$checks++;
	if ($got !== $expected) {
		$failures++;
		printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got), json_encode($expected));
	}
};
$home = 'https://www.example.com';
$site = function (string $provider = 'stripe', bool $redirect = true): array {
	$pages = ['secret_key' => ['value' => 'k'], 'webhook_secret_key' => ['value' => 'w'], 'notification_url' => ['value' => ''], 'configuration_package' => ['value' => ''],
		'success_page' => ['value' => 'https://www.example.com/paid/'], 'cancel_page' => ['value' => 'https://www.example.com/pending/']];
	return ['active' => '1', 'name' => 'Parking', 'airport' => 'orly', 'form' => ['validation_page' => ['value' => 'https://www.example.com/booked/']],
		'payment' => ['enabled' => '1', 'name' => $provider, 'active-test' => '0', 'redirect-to-provider' => $redirect ? '1' : '0', 'valid-on-payment' => '0', 'properties' => [$provider => $pages]],
		'notification' => ['mail' => array_fill_keys(['host', 'login', 'password', 'sender'], ['value' => 'x']), 'sms' => ['type' => 'AWS', 'user' => 'u', 'password' => 'p']],
		'mail_templates' => ['confirmation' => ['value' => '{order_id} {member_email} {order_depart_heure} {order_total}'], 'cancellation' => ['value' => 'order_id={order_id}']],
		'sms_template' => 'Order {order_id}'];
};
$sites = [7 => $site(), 8 => ['airport' => 'roissy'] + $site()];
$sessions = $sent = [];
$price = function (array $data): array {
	$price = ['total_reel' => 40 + (int)substr($data['retour'], 11, 2), 'nb_jour' => 3, 'options' => []];
	foreach (['keep_keys' => 10, 'ev_charging' => 25, 'cancellation_insurance' => 12] as $code => $amount) {
		if (($data[$code] ?? '') === '1')
			$price['options'] = OptionLines::add($price['options'], $code, $amount);
	}
	return ['total' => $price['total_reel'] + array_sum(array_column($price['options'], 'prix'))] + $price;
};

const ME = '0123456789abcdef0123456789abcdef', OTHER = 'ffffffffffffffffffffffffffffffff';
/** Sends the form and gives [where the browser goes, or what the form says; what was sent; new orders]. */
$newest = fn(): int => (int)$wpdb->get_var('SELECT COALESCE(MAX(`id_commande`), 0) FROM `tbl_commande`');
$send = function (array $form, ?string $browser = ME) use ($newest, &$sent): array {
	(new ReflectionProperty(OrderLink::class, 'known'))->setValue(null, []);
	(new ReflectionProperty(Payment\Stripe::class, 'open'))->setValue(null, null);
	(new ReflectionProperty(Booking::class, 'refusal'))->setValue(null, null);
	$_GET = $sent = [];
	$_COOKIE = $browser === null ? [] : ['pkmgmt_browser' => $browser];
	// As WordPress gives it: with a backslash before each quote
	array_walk_recursive($form, function (mixed &$value): void { $value = addslashes($value); });
	$_REQUEST = $_POST = $form;
	$before = $newest();
	try {
		(new Booking(new ParkingManagement()))->record();
		$to = (new ReflectionProperty(Booking::class, 'refusal'))->getValue();
	} catch (Redirect $r) {
		$to = preg_replace(['/pkmgmt_code=\w+/', '#https://www.example.com#'], ['CODE', ''], $r->getMessage());
	}
	array_map(fn(callable $do) => $do(), $GLOBALS['at_the_end'] ?? []);
	$GLOBALS['at_the_end'] = [];
	$_POST = $_REQUEST = $_COOKIE = [];
	return [$to, $sent, $newest() - $before];
};
$n = 0;
/** A form of its own: another customer, another car, other days. */
$form = function (array $more = []) use (&$n): array {
	$n++;
	$day = fn(int $d): string => date('Y-m-d', strtotime('+' . (10 + $d) . ' days'));
	return $more + ['site_id' => '7', 'email' => "c$n@example.com", 'nom' => 'Client', 'prenom' => 'Test', 'code_postal' => '75001', 'ville' => 'Paris', 'pays' => '1', 'tel_port' => '+33600000000', 'type_id' => '1', 'parking_type' => '0', 'nb_pax' => '1',
		'marque' => 'Brand', 'modele' => 'Model', 'immatriculation' => sprintf('AA-%03d-AA', $n), 'terminal' => ['depart' => '1', 'arrivee' => '1'], 'destination' => 'Rome', 'depart' => $day(0) . ' 08:00', 'retour' => $day(3) . ' 18:00'];
};
$order = fn(int $id): array => $wpdb->get_row("SELECT * FROM `tbl_commande` WHERE `id_commande` = $id");
$state = fn(int $id): array => array_map('intval', array_slice(array_values($wpdb->get_row("SELECT `annulation`, `status`, `paye`, `paiement_id`, `total` FROM `tbl_commande` WHERE `id_commande` = $id")), 0));
$hours = fn(int $id): array => [substr($order($id)['depart_heure'], 0, 5), substr($order($id)['arrivee_heure'], 0, 5)];
$second = fn(int $id): int => (int)substr($order($id)['arrivee_heure'], 6, 2);
$set = fn(int $id, array $values): int => $wpdb->update('tbl_commande', $values, ['id_commande' => $id]);
$page = fn(): object => end($GLOBALS['sessions']);
$open = function (string $url): array {
	(new ReflectionProperty(OrderLink::class, 'known'))->setValue(null, []);
	parse_str((string)parse_url($url, PHP_URL_QUERY), $_GET);
	$GLOBALS['sent'] = [];
	(new Notification(new ParkingManagement()))->shortcode(str_contains($url, '/pending/') ? 'cancellation' : 'confirmation');
	return $GLOBALS['sent'];
};
$later = fn(string $time, int $hours): string => date('Y-m-d H:i', strtotime("$time +$hours hours"));
$both = ['Summary of your order', 'SMS'];
$exists = 'This booking already exists. Its confirmation was sent to this email address.';
$handled = 'You already have a booking for this vehicle on these dates, paid or handled by our team. Nothing was changed: please contact us.';

// Only SQLite tells which locks are taken; a real server keeps them
$sqlite = !getenv('PKMGMT_TEST_DSN');
$locks = $unlocked = [];

// --- Same browser, nothing changed: the same order, the same payment page, no email
$a = $form();
$check('first time', $send($a), ['https://checkout.example/cs_live_1', $both, 1]);
$id = $newest();
$check('sent again: same payment page', $send($a), ['https://checkout.example/cs_live_1', [], 0]);
$check('.. five times', array_map(fn() => $send($a), range(1, 5)), array_fill(0, 5, ['https://checkout.example/cs_live_1', [], 0]));
$check('.. one order, waiting', $state($id), [0, 1, 0, 0, 58]);
if ($sqlite) $check('.. the locks: one for the car, one for the new customer; nothing readable in them', [count(array_unique($locks)), count(preg_grep('/^pkmgmt_[0-9a-f]{40}$/', $locks)) === count($locks)], [2, true]);
$sessions['cs_live_1']->status = 'expired';
$check('payment page expired: a new one', $send($a), ['https://checkout.example/cs_live_2', [], 0]);

// --- Left the payment page, then the form again
$check('left the payment: on hold', [$open($page()->cancel_url), $state($id)[0]], [['Pending payment'], 2]);
$check('form again: live again, same order, no email', [$send($a), $state($id)], [['https://checkout.example/cs_live_2', [], 0], [0, 1, 0, 0, 58]]);
$check('left a second time: on hold again', [$open($page()->cancel_url), $state($id)[0]], [['Pending payment'], 2]);
$b = ['nb_pax' => '4'] + $a;
$check('form changed after leaving: corrected and live', [$send($b)[2], $state($id)], [0, [0, 1, 0, 0, 58]]);
$open($page()->cancel_url);
$full = [substr($a['depart'], 0, 10)];
$check('on hold and the car park is full since: refused, still on hold', [$send($b), $state($id)[0]], [['Car park is full on ' . $full[0], [], 0], 2]);
$full = [];

// --- Same browser, something changed: the same order, corrected
$a = $form();
$send($a);
$id = $newest();
$old = $page();
$number = $order($id)['facture_id'];
$b = ['retour' => $later($a['retour'], 2), 'tel_port' => '+33611111111', 'modele' => 'Other', 'parking_type' => '2', 'destination' => 'Oslo'] + $a;
$got = $send($b);
$check('changed: new payment page, new summary, same order', $got, [$page()->url, $both, 0]);
$check('.. the old page is closed, the new one has the new price', [$old->status, $page()->amount_total, $page() !== $old], ['expired', 6000, true]);
$check('.. the order', [$hours($id), $state($id), $order($id)['facture_id'] === $number, $order($id)['telephone'], str_contains($order($id)['remarque'], 'Oslo')], [['08:00', '20:00'], [0, 1, 0, 0, 60], true, '0033611111111', true]);
$check('.. its vehicle', array_values($wpdb->get_row("SELECT `modele`, `parking_type`, `tarif` FROM `tbl_vehicule` WHERE `commande_id` = $id")) == ['Other', 2, 60], true);
$check('.. one vehicle', (int)$wpdb->get_var("SELECT COUNT(*) FROM `tbl_vehicule` WHERE `commande_id` = $id"), 1);
$check('.. the summary has the new hours and price', $body, "$id {$a['email']} {$order($id)['depart_heure']} {$order($id)['total']}");
$check('.. sent again: nothing', $send($b), [$page()->url, [], 0]);
$check('.. back to the first form: corrected back', [$send($a)[1], $hours($id), $state($id)[4]], [$both, ['08:00', '18:00'], 58]);
$check('dates moved, still overlapping: same order', [$send(['depart' => $later($a['depart'], 24), 'retour' => $later($a['retour'], 24)] + $a)[2], $order($id)['depart']], [0, substr($later($a['depart'], 24), 0, 10)]);
$price_before = $price;
$price = fn(array $data): array => ['total' => 99, 'total_reel' => 99, 'nb_jour' => 3];
$c = ['depart' => $later($a['depart'], 24), 'retour' => $later($a['retour'], 24)] + $a;
$check('same form, new price list: corrected', [$send($c)[1], $state($id)[4], $page()->amount_total], [$both, 99, 9900]);
$price = fn(): array => [];
$before = $order($id);
$check('no price any more: refused, nothing changed, page still open', [$send(['nb_pax' => '3'] + $c), $order($id), $page()->status], [['Pricing is currently unavailable for these dates. Please contact us.', [], 0], $before, 'open']);
$price = $price_before;
$send($c);
$before = $order($id);
$full = [substr($later($a['retour'], 48), 0, 10)];
$check('new return day full: refused, nothing changed, page still open', [$send(['retour' => $later($a['retour'], 48)] + $c), $order($id), $page()->status], [['Car park is full on ' . $full[0], [], 0], $before, 'open']);
$full = [substr($c['depart'], 0, 10)];
$check('its own day full since: it has its place', $send(['nb_pax' => '2'] + $c)[2], 0);
$full = [];

// --- Options: listed with the order, corrected with its total
/** [codes of the lines, or what the column holds; insurance; total] */
$lines = function (int $id) use ($order): array {
	$o = $order($id);
	return [is_string($o['options']) ? implode(' ', array_column(unserialize($o['options']), 'code')) : $o['options'], (int)$o['assurance_annulation'], (float)$o['total']];
};
$a = $form(['keep_keys' => '1']);
$check('one option: its line', [$send($a)[2], $lines($id = $newest())], [1, ['keep_keys', 0, 68.0]]);
$check('.. as parkineo writes it', unserialize($order($id)['options']), [['code' => 'keep_keys', 'titre' => 'Clés conservées', 'prix' => 10.0, 'quantite' => 1, 'source' => 'client']]);
$check('.. sent again: same order, same line', [$send($a), $lines($id)], [[$page()->url, [], 0], ['keep_keys', 0, 68.0]]);
$check('insurance added: same order, both lines', [$send(['cancellation_insurance' => '1'] + $a)[2], $lines($id)], [0, ['keep_keys cancellation_insurance', 1, 80.0]]);
$check('keys removed', [$send(['keep_keys' => '', 'cancellation_insurance' => '1'] + $a)[2], $lines($id)], [0, ['cancellation_insurance', 1, 70.0]]);
$check('nothing ticked any more: an empty list', [$send(['keep_keys' => ''] + $a)[2], $lines($id), $order($id)['options']], [0, ['', 0, 58.0], 'a:0:{}']);
$right = $price;
$price = fn(array $data): array => ['total' => $right($data)['total'] + 1] + $right($data);
Logger::$errors = [];
$check('lines that do not make the total: the order goes on, its columns are empty', [$send(['cancellation_insurance' => '1'] + $a)[1], $lines($id)], [$both, [null, 0, 81.0]]);
$check('.. logged', Logger::$errors, ['price.options: the lines do not make the total']);
$check('.. a new order too', [$send($form(['keep_keys' => '1']))[2], $lines($newest())], [1, [null, 0, 69.0]]);
$price = $right;
$check('the right price again: the lines are back', [$send(['cancellation_insurance' => '1'] + $a)[2], $lines($id)], [0, ['keep_keys cancellation_insurance', 1, 80.0]]);
$set($id, ['options' => serialize([])]);
$before = $order($id);
$check('line removed by the staff, form changed: told that nothing changed', [$send($a), $order($id)], [[$handled, [], 0], $before]);
$missing = ['options'];
$a = $form(['keep_keys' => '1']);
$check('database without this column: the order goes on', [$send($a)[2], $lines($id = $newest())], [1, [null, 0, 68.0]]);
$check('.. and is corrected', [$send(['cancellation_insurance' => '1'] + $a)[2], $lines($id)], [0, [null, 0, 80.0]]);
$missing = [];
$check('order made by 5.8.1, form changed after the update: corrected, with its lines', [$send($a)[2], $lines($id)], [0, ['keep_keys', 0, 68.0]]);

// --- The customer corrects the email address or the name
$a = $form(['nom' => 'Tpyo']);
$send($a);
$id = $newest();
$member = $order($id)['membre_id'];
$send(['nom' => 'Typo'] + $a);
$check('name corrected, for a customer with one order', $wpdb->get_var("SELECT `nom` FROM `tbl_membre` WHERE `id_membre` = $member"), 'Typo');
$check('email corrected: same order, summary to the new address', [$send(['email' => 'right@example.com'] + $a), $wpdb->get_var("SELECT `email` FROM `tbl_membre` WHERE `id_membre` = {$order($id)['membre_id']}"), str_contains($body, 'right@example.com')], [[$page()->url, $both, 0], 'right@example.com', true]);
$b = ['email' => 'right@example.com', 'nom' => 'Else'] + $form();
$check('customer with two orders: the name stays', [$send($b)[2], $send(['nom' => 'Again'] + $b)[2], $wpdb->get_var("SELECT `nom` FROM `tbl_membre` WHERE `email` = 'right@example.com'")], [1, 0, 'Tpyo']);

// --- Never touched: paid, a way of paying recorded by the staff, begun, changed by the staff
foreach (['paid online' => ['status' => 2, 'paye' => 58, 'paiement_id' => 12], 'partly paid' => ['paye' => 10], 'way of paying recorded by the staff' => ['paiement_id' => 4], 'begun' => null,
	'over' => ['status' => 3], 'hours changed by the staff' => ['arrivee_heure' => '19:00:00'], 'price changed by the staff' => ['total' => 12]] as $label => $values) {
	$a = $form($values === null ? ['depart' => date('Y-m-d H:i', time() + 60)] : []);
	$send($a);
	$id = $newest();
	if ($values === null) {
		// The stay begins a minute later: the order is written as if that minute had passed
		$set($id, ['depart_heure' => date('H:i', time() - 60) . ':00', 'depart' => date('Y-m-d', time() - 60)]);
		$a['depart'] = date('Y-m-d H:i', time() - 60);
		$_COOKIE = ['pkmgmt_browser' => ME];
		$_POST = $a;
		RecentOrders::remember($id, SameBooking::form(), (new Order())->written($id));
	} else {
		$set($id, $values);
	}
	$before = $order($id);
	$vehicle = $wpdb->get_row("SELECT * FROM `tbl_vehicule` WHERE `commande_id` = $id");
	$b = ['retour' => $later($a['retour'], 1), 'immatriculation' => $a['immatriculation'], 'nb_pax' => '5'] + $a;
	$check("$label, form changed: told that nothing changed", $send($b), [$handled, [], 0]);
	$check("$label: order, vehicle and payment page as they were", [$order($id), $wpdb->get_row("SELECT * FROM `tbl_vehicule` WHERE `commande_id` = $id"), $page()->status], [$before, $vehicle, 'open']);
	$check("$label, same form: its confirmation page", $send($a), ["/booked/?order_id=$id&CODE", [], 0]);
	$check("$label: still as it was", $order($id), $before);

}
$check('the confirmation page sends no second summary', $open("$home/booked/?" . (function () use ($id) { OrderLink::allow($id); return OrderLink::query($id, 'confirmation'); })()), []);

// --- Paid at Stripe, and this website doesn't know it yet
foreach (['same form' => [], 'form changed' => ['nb_pax' => '6']] as $label => $more) {
	$a = $form();
	$send($a);
	$id = $newest();
	$page()->payment_status = 'paid';
	$s = $page();
	$check("paid at Stripe, $label", $send($more + $a), [$more ? $handled : "/paid/?from=provider&order_id=$id&session_id=$s->id", [], 0]);
	$check(".. recorded, never a second page", [$state($id), $page() === $s], [[0, 2, 58, 12, 58], true]);
	$check('.. its return page: summary once', [$open(str_replace('{CHECKOUT_SESSION_ID}', $s->id, $s->success_url)), $open(str_replace('{CHECKOUT_SESSION_ID}', $s->id, $s->success_url))], [$both, []]);
}
$a = $form();
$send($a);
$id = $newest();
$asked = 0;
$at_stripe = function (object $session) use (&$asked): void { if (++$asked === 2) $session->payment_status = 'paid'; };
$check('paid while the page is being closed: recorded, nothing changed', [$send(['nb_pax' => '6'] + $a), $state($id)], [[$handled, [], 0], [0, 2, 58, 12, 58]]);
$at_stripe = null;
$a = $form();
$send($a);
$page()->status = 'complete';
$check('payment in progress at Stripe: no second page', $send($a)[0], "/paid/?from=provider&order_id={$newest()}&session_id={$page()->id}");

// --- Stripe doesn't answer: nothing changes. Another account: its pages are unknown
$a = $form();
$send($a);
$id = $newest();
$before = $order($id);
$at_stripe = fn() => throw new Stripe\Exception\ApiErrorException('api_error');
$busy = 'Your booking is saved, but its payment can not be checked for now. Please try again in a few minutes.';
$check('Stripe down, form changed', [$send(['nb_pax' => '6'] + $a), $order($id)], [[$busy, [], 0], $before]);
$check('Stripe down, same form: no second page either', [$send($a), $order($id)], [[$busy, [], 0], $before]);
$set($id, ['status' => 2, 'paye' => 58, 'paiement_id' => 12]);
$check('Stripe down, order paid: its confirmation page', $send($a), ["/booked/?order_id=$id&CODE", [], 0]);
$at_stripe = null;
$a = $form();
$send($a);
$gone = $page()->id;
unset($sessions[$gone]);
$sessions['cs_live_other'] = (object)['id' => 'x', 'status' => 'open'];
$check('page of another account: goes on', $send($a)[2], 0);

// --- The staff act at the very moment of the correction
$a = $form();
$send($a);
$id = $newest();
$wpdb->meanwhile = fn() => $set($id, ['paiement_id' => 4]);
$check('staff record a payment meanwhile: nothing changed', [$send(['retour' => $later($a['retour'], 1)] + $a), $hours($id), $state($id)], [[$handled, [], 0], ['08:00', '18:00'], [0, 1, 0, 4, 58]]);

// --- Another booking: a new order
$a = $form();
$send($a);
$id = $newest();
$check('other car, same hours: two orders', [$send(['immatriculation' => 'ZZ-999-ZZ'] + $a)[2], $hours($id + 1), $second($id), $second($id + 1)], [1, ['08:00', '18:00'], 0, 1]);
$check('third car: two more seconds', [$send(['immatriculation' => 'YY-999-YY'] + $a)[2], $second($id + 2)], [1, 2]);
$check('.. each found again', [$send($a)[2], $send(['immatriculation' => 'ZZ-999-ZZ'] + $a)[2], $send(['immatriculation' => 'YY-999-YY'] + $a)[2]], [0, 0, 0]);
$check('.. the second one corrected: keeps clear of the others', [$send(['immatriculation' => 'ZZ-999-ZZ', 'nb_pax' => '2'] + $a)[2], $hours($id + 1), $second($id + 1)], [0, ['08:00', '18:00'], 1]);
$check('plate written differently: same car', $send(['immatriculation' => strtolower(str_replace('-', ' ', $a['immatriculation']))] + $a)[2], 0);
$check('other car park: a new order', $send(['site_id' => '8'] + $a)[2], 1);
$check('stay after the first: a new order', $send(['depart' => $later($a['retour'], 24), 'retour' => $later($a['retour'], 48)] + $a)[2], 1);
$check('no plate: never the same car', [$send(['immatriculation' => ' '] + ($c = $form()))[2], $send(['immatriculation' => ' '] + $c)[2]], [1, 1]);

// --- Cancelled by the staff: a new booking with the same hours
$a = $form();
$send($a);
$id = $newest();
$set($id, ['annulation' => 1]);
$check('cancelled by the staff: a new order', [$send($a)[1], $newest(), $second($id + 1), $state($id)[0]], [$both, $id + 1, 1, 1]);
$check('.. sent again: that one', $send($a)[2], 0);

// --- Another browser
$a = $form();
$send($a);
$id = $newest();
$before = $order($id);
$member = $wpdb->get_row("SELECT * FROM `tbl_membre` WHERE `id_membre` = {$before['membre_id']}");
$stranger = ['tel_port' => '+33699999999', 'ville' => 'Elsewhere', 'nb_pax' => '8'] + $a;
$check('same email, car and hours: told so, summary by email only', $send($stranger, OTHER), [$exists, ['Summary of your order'], 0]);
$check('.. again, or without a number: no email', [$send($stranger, OTHER), $send($stranger, null), $send($stranger, 'not a number')], array_fill(0, 3, [$exists, [], 0]));
$check('.. order and customer untouched', [$order($id), $wpdb->get_row("SELECT * FROM `tbl_membre` WHERE `id_membre` = {$before['membre_id']}")], [$before, $member]);
$check('.. the first browser still goes on', $send($a), [$page()->url, [], 0]);
$check('one minute later: a new order, no hint', [($got = $send(['retour' => $later($a['retour'], 1)] + $a, OTHER))[2], $got[0] === $page()->url], [1, true]);
$check('other plate: a new order', $send(['immatriculation' => 'XX-111-XX'] + $a, OTHER)[2], 1);
$a = $form();
$send($a);
$id = $newest();
$open($page()->cancel_url);
$check('first order on hold: a new one', [$send($a, OTHER)[2], $second($id + 1), $state($id)[0]], [1, 1, 2]);

// --- After 24 hours the browser is no longer known, and the traces are deleted at the next booking
$a = $form();
$send($a);
$traces = fn(): int => (int)$wpdb->get_var("SELECT COUNT(*) FROM `wp_options` WHERE `option_name` LIKE 'pkmgmt-%'");
$check('kept: fingerprints and checksums, not the number of the browser', [$traces() > 0, (int)$wpdb->get_var("SELECT COUNT(*) FROM `wp_options` WHERE `option_name` LIKE '%" . ME . "%' OR `option_value` LIKE '%" . ME . "%' OR `option_value` LIKE '%example.com%'")], [true, 0]);
$wpdb->query("UPDATE `wp_options` SET `option_value` = REPLACE(`option_value`, SUBSTR(`option_value`, 1, 10), '" . gmdate('Y-m-d', time() - 2 * 86400) . "') WHERE `option_name` LIKE 'pkmgmt-%'");
$check('two days later: as another browser', $send($a)[0], $exists);
$send($form());
$check('.. and the old traces are gone', $traces(), 2);

// --- Quotes are saved as they were typed, for a new customer, a known one and a corrected order
$saved = fn(): array => array_values($wpdb->get_row("SELECT m.`nom`, m.`prenom`, m.`ville`, m.`email`, v.`marque`, v.`modele`, c.`facturation` FROM `tbl_commande` c JOIN `tbl_membre` m ON m.`id_membre` = c.`membre_id` JOIN `tbl_vehicule` v ON v.`commande_id` = c.`id_commande` WHERE c.`id_commande` = {$newest()}"));
$a = $form(['nom' => "O'Brien", 'prenom' => 'Zoé "Zaza"', 'ville' => "L'Isle", 'email' => "o'brien@example.com", 'marque' => "Cee'd", 'modele' => 'A\\B']);
$typed = ["O'Brien", 'Zoé "Zaza"', "L'Isle", "o'brien@example.com", "Cee'd", 'A\\B', "O'Brien Zoé \"Zaza\"\n75001 L'Isle,  FRANCE"];
$check('quotes: new customer', [$send($a)[2], $saved()], [1, $typed]);
$check('.. sent again: same order', $send($a), ["https://checkout.example/{$page()->id}", [], 0]);
$check('.. corrected', [$send(['nom' => "D'Arc"] + $a)[2], $saved()], [0, ["D'Arc", ...array_slice($typed, 1, 5), "D'Arc Zoé \"Zaza\"\n75001 L'Isle,  FRANCE"]]);
$check('.. another browser: found', $send(['nom' => "D'Arc"] + $a, OTHER)[0], $exists);
$check('.. known customer, other car', [$send(['immatriculation' => 'QU-001-OT', 'ville' => "Val d'Or"] + $a)[2], $saved()[2], $saved()[0]], [1, "Val D'Or", "D'Arc"]);

// --- The same booking is still being recorded
$lock = 0;
if ($sqlite) $check('waited in vain: says so', $send($form()), ['This booking is being recorded. Please wait a moment, then send the form again.', [], 0]);
$lock = null;

// --- No connection when the form arrives, and one just after: asked to try again, nothing saved
$wait = 'The bookings of this car park are being updated. Please try again in a few minutes.';
foreach ([1, 2, 3] as $times) {
	$a = $form();
	$no_connection = $times;
	$check("no connection $times times: says so", $send($a), [$wait, [], 0]);
	$no_connection = 0;
	$check('.. sent again: booked, then the same order', [$send($a)[2], $send($a)[2]], [1, 0]);
}
foreach (['the same browser' => ME, 'another browser' => OTHER] as $who => $browser) {
	$a = $form();
	$second = null;
	$before = $newest();
	$click = function () use ($send, $a, $browser, &$second, &$before_insert): void {
		$before_insert = [];
		$request = [$_POST, $_REQUEST, $_COOKIE];
		$second = $send($a, $browser);
		[$_POST, $_REQUEST, $_COOKIE] = $request;
	};
	$no_connection = 1;
	$before_insert = ['tbl_commande' => $click];
	$first = $send($a);
	if ($second === null)
		$click();
	$check("double click, no connection for the first, $who: one order", [$first, $second[2], $newest() - $before], [[$wait, [], 0], 1, 1]);
}
if ($sqlite) {
	$taken = [$locks, $unlocked];
	foreach ([2006, 2013, 4031] as $lock_error)
		$check("connection cut while waiting ($lock_error): says so", $send($form()), [$wait, [], 0]);
	foreach ([1317, 3024] as $lock_error)
		$check("other error ($lock_error): booked", $send($form())[2], 1);
	$lock_error = 0;
	// No lock was taken here
	[$locks, $unlocked] = $taken;
}

// --- Recorded by another request while this one waits for the lock: what is read after the wait counts
foreach ($sqlite ? ['the same browser' => ME, 'another browser' => OTHER] : [] as $who => $browser) {
	$a = $form();
	$first = null;
	$while_waiting = function () use ($send, $a, $browser, &$first, &$while_waiting): void {
		$while_waiting = null;
		$request = [$_POST, $_REQUEST, $_COOKIE];
		$first = $send($a, $browser);
		[$_POST, $_REQUEST, $_COOKIE] = $request;
	};
	[$to, , $new] = $send($a);
	$check("two at the same moment, $who: one order", [$first[2], $new, $to], [1, 1, $browser === ME ? $first[0] : $exists]);
}

// --- Without redirection to the payment
$sites[7] = $site('stripe', false);
$a = $form();
$got = $send($a);
$id = $newest();
$check('no redirection: confirmation page, which sends the summary', $got, ["/booked/?order_id=$id&CODE", [], 1]);
$link = function (int $id): string { OrderLink::allow($id); return 'https://www.example.com/booked/?' . OrderLink::query($id, 'confirmation'); };
$check('.. once', [$open($link($id)), $send($a), $open($link($id))], [$both, $got = ["/booked/?order_id=$id&CODE", [], 0], []]);
$check('.. once more when corrected', [$send(['nb_pax' => '3'] + $a), $open($link($id)), $open($link($id))], [$got, $both, []]);

// --- The provider can't open a payment page: the order is saved, its confirmation page follows
foreach (['stripe', 'payplug'] as $provider) {
	$sites[7] = $site($provider);
	$a = $form();
	$no_page = true;
	$got = $send($a);
	$id = $newest();
	$check("$provider has no page: confirmation page, summary sent", $got, ["/booked/?order_id=$id&CODE", $both, 1]);
	$check('.. saved, not paid', $state($id), [0, 1, 0, 0, (int)$order($id)['total']]);
	$check('.. no second summary', [$open($link($id)), $send($a)], [[], ["/booked/?order_id=$id&CODE", [], 0]]);
	$no_page = false;
	$got = $send($a);
	$check('.. sent again later: pays the same order', [str_contains($got[0], '.example/'), $got[1], $got[2]], [true, [], 0]);
}

// --- The other providers: no page to close, the amount really paid is recorded
$sites[7] = $site('payplug');
$a = $form();
$check('PayPlug: again, corrected', [$send($a), $send($a), $send(['retour' => $later($a['retour'], 2)] + $a)], [['https://payplug.example/1', $both, 1], ['https://payplug.example/1', [], 0], ['https://payplug.example/1', $both, 0]]);
Logger::$errors = [];
(new Order())->update_payment($newest(), date('Y-m-d H:i:s'), 58, PaymentID::PAYPLUG, 'pay_1');
$check('.. the old page is paid: that amount, and it is logged', [$state($newest()), count(preg_grep('/not the total/', Logger::$errors))], [[0, 2, 58, 3, 60], 1]);
$check('.. then nothing changes any more', $send(['nb_pax' => '3'] + $a)[0], $handled);

// --- Each lock is released as many times as it was taken, whatever became of the form
if ($sqlite) {
	$count = function (array $names): array { $names = array_count_values($names); ksort($names); return $names; };
	$check('locks: all released', [count($locks) > 100, $count($unlocked)], [true, $count($locks)]);
}

echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
exit($failures === 0 ? 0 : 1);
