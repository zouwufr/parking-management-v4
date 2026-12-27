<?php
// The cases of order_pages_test.php, which prepares the fakes and the database.

use Booking\Order;
use Booking\OrderLink;
use ParkingManagement\API\PayplugAPI;
use ParkingManagement\API\StripeAPI;
use ParkingManagement\Booking;
use ParkingManagement\Logger;
use ParkingManagement\Notification;
use ParkingManagement\Payment;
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
$mail = ['host', 'login', 'password', 'sender'];
$site = function (string $provider = 'stripe', bool $redirect = true, bool $valid_on_payment = false) use ($mail): void {
	$pages = ['secret_key' => ['value' => 'k'], 'webhook_secret_key' => ['value' => 'w'], 'notification_url' => ['value' => ''],
		'success_page' => ['value' => 'https://www.example.com/paid/'], 'cancel_page' => ['value' => 'https://www.example.com/pending/']];
	$GLOBALS['sites'] = [7 => ['active' => '1', 'name' => 'Parking', 'airport' => 'orly',
		'form' => ['validation_page' => ['value' => 'https://www.example.com/payment/']],
		'payment' => ['enabled' => '1', 'name' => $provider, 'active-test' => '0', 'redirect-to-provider' => $redirect ? '1' : '0', 'valid-on-payment' => $valid_on_payment ? '1' : '0', 'properties' => [$provider => $pages]],
		'notification' => ['mail' => array_fill_keys($mail, ['value' => 'x']), 'sms' => ['type' => 'AWS', 'user' => 'u', 'password' => 'p']],
		'mail_templates' => ['confirmation' => ['value' => 'Order {order_id}'], 'cancellation' => ['value' => 'Pay <a href="https://www.example.com/payment/?kind=booking&amp;order_id={order_id}">order {order_id}</a>']],
		'sms_template' => 'Order {order_id}']];
	$GLOBALS['sessions'] = $GLOBALS['sent'] = [];
	Logger::$errors = [];
};
/** What a request knows ends with it. */
$new_request = fn() => (new ReflectionProperty(OrderLink::class, 'known'))->setValue(null, []);
/** Books and gives [order id, address the browser is sent to]. */
$stay = 0;
$book = function (string $start = '+10 days') use (&$stay, $new_request): array {
	$new_request();
	$_GET = [];
	$hour = sprintf('%02d:%02d', 6 + intdiv(++$stay, 60), $stay % 60);
	$_POST = ['site_id' => '7', 'email' => 'client@example.com', 'nom' => 'Client', 'prenom' => 'Test', 'code_postal' => '75001', 'ville' => 'Paris', 'pays' => '1', 'tel_port' => '+33600000000', 'type_id' => '1', 'parking_type' => '0',
		'depart' => date('Y-m-d', strtotime($start)) . " $hour", 'retour' => date('Y-m-d', strtotime("$start +3 days")) . ' 23:00'];
	try {
		(new Booking(new ParkingManagement()))->record();
	} catch (Redirect $r) {
		$_POST = [];
		return [(int)$GLOBALS['wpdb']->get_var('SELECT MAX(`id_commande`) FROM `tbl_commande`'), $r->getMessage()];
	}
	throw new LogicException('no redirection');
};
/** Opens an address and gives what the page shows and what was sent meanwhile. */
$open = function (string $url) use ($new_request): array {
	$new_request();
	parse_str((string)parse_url($url, PHP_URL_QUERY), $_GET);
	$_POST = $GLOBALS['sent'] = [];
	$pm = new ParkingManagement();
	$html = match (parse_url($url, PHP_URL_PATH)) {
		'/paid/' => (new Notification($pm))->shortcode('confirmation'),
		'/pending/' => (new Notification($pm))->shortcode('cancellation'),
		// One of the live payment pages also holds the confirmation
		'/payment/' => (new Payment($pm))->shortcode('stripe') . (new Notification($pm))->shortcode('confirmation'),
	};
	return [str_contains($html, '"purchase"') ? 'purchase' : $html, $GLOBALS['sent']];
};
$row = fn(int $id): array => array_map(fn($v) => is_numeric($v) ? (float)$v : $v, $wpdb->get_row("SELECT `annulation`, `status`, `paye`, `paiement_id`, `date`, `date_paiement`, `facture_id` FROM `tbl_commande` WHERE `id_commande` = $id"));
$state = fn(int $id): array => array_map('intval', array_slice(array_values($row($id)), 0, 4));
$set = fn(int $id, array $values): int => $wpdb->update('tbl_commande', $values, ['id_commande' => $id]);
$session = fn(): object => end($GLOBALS['sessions']);
$success = fn(object $s): string => str_replace('{CHECKOUT_SESSION_ID}', $s->id, $s->success_url);
$webhook = fn(object $s, int $time) => (new StripeAPI())->create_item(new WP_REST_Request('7', json_encode([$s->id, $time])));
$waiting = [0, 1, 0, 0];
$held = [2, 1, 0, 0];
$paid = [0, 2, 45, 12];
$both = ['Summary of your order', 'SMS'];

// --- Booking, then payment
$site();
[$id, $url] = $book();
$s = $session();
$check('booking: sent to Stripe, one summary', [$url, $state($id), $GLOBALS['sent']], [$s->url, $waiting, $both]);
$check('its number is the first of the daily series', preg_match('/^ORY20\d{6}001$/', $row($id)['facture_id']), 1);
$check('back before paying, with the return address: nothing', [$open($success($s)), $state($id)], [['', []], $waiting]);
$s->payment_status = 'paid';
$webhook($s, time() - 5);
$check('notification: paid, nothing sent', [$state($id), $GLOBALS['sent']], [$paid, []]);
$check('return: summary and purchase', $open($success($s)), ['purchase', $both]);
$before = $row($id);
$check('return opened again: nothing', [$open($success($s)), $row($id)], [['', []], $before]);
$webhook($s, time() + 60);
$check('notification sent again: nothing changes', $row($id), $before);
$check('its cancellation address: nothing', [$open($s->cancel_url), $row($id)], [['', []], $before]);
$check('payment page of a paid order: empty', $open("$home/payment/?order_id=$id"), ['', []]);

[$id] = $book();
$s = $session();
$s->payment_status = 'paid';
$check('return before the notification: paid, summary', [$open($success($s)), $state($id)], [['purchase', $both], $paid]);
$check('its date is now', abs(strtotime($row($id)['date_paiement']) - time()) < 5, true);

[$id] = $book();
$s = $session();
$s->payment_status = 'paid';
$s->expires_at = time() - 30 * 86400;
$check('return a month later, never notified: paid then, nothing sent', [$open($success($s)), $state($id), $row($id)['date_paiement']], [['', []], $paid, date('Y-m-d H:i:s', $s->expires_at)]);

[$id] = $book();
$s = $session();
$s->payment_status = 'paid';
$wpdb->meanwhile = fn() => $webhook($s, time() - 7);
$open($success($s));
$check('return and notification at the same moment: recorded once', [$state($id), $row($id)['date_paiement']], [$paid, date('Y-m-d H:i:s', time() - 7)]);

// --- Payment left, then taken up again from the email
[$id] = $book();
$s = $session();
$check('left the payment: on hold, one email', [$open($s->cancel_url), $state($id)], [['', ['Pending payment']], $held]);
$check('opened again: nothing', [$open($s->cancel_url), $state($id)], [['', []], $held]);
preg_match('/href="([^"]+)"/', $GLOBALS['body'], $link);
$link = html_entity_decode($link[1]);
$check('the email shows the order and links to its payment', [str_contains($GLOBALS['body'], ">order $id<"), str_starts_with($link, "$home/payment/?kind=booking&order_id=$id&")], [true, true]);
$check('payment page from the email: payment only', $open($link), ['<_div>', []]);
$s = $session();
$s->payment_status = 'paid';
$webhook($s, time());
$check('paid after all: the order is live again', $state($id), $paid);
$check('its return: summary and purchase', $open($success($s)), ['purchase', $both]);

[$id] = $book();
$open($session()->cancel_url);
$check('payment page from an older email: still open, order unchanged', [$open("$home/payment/?kind=booking&order_id=$id"), $state($id)], [['<_div>', []], $held]);
$s = $session();
$check('its session has no cancellation code', $s->cancel_url, "$home/pending/?order_id=$id");
$s->payment_status = 'paid';
$check('and its payment is recorded', [$open($success($s)), $state($id)], [['purchase', $both], $paid]);

[$id] = $book();
$url = $session()->cancel_url;
$open($url);
$set($id, ['annulation' => 0]);
$check('restored by the staff, page opened again: still restored', [$open($url), $state($id)], [['', []], $waiting]);

// --- Addresses that this site did not make for this order
[$other] = $book();
$foreign = $session();
[$id] = $book();
$s = $session();
parse_str(parse_url($s->cancel_url, PHP_URL_QUERY), $q);
$code = $q['pkmgmt_code'];
foreach ([
	'no code' => '', 'wrong code' => '&pkmgmt_code=' . str_repeat('0', 32), 'not a text' => "&pkmgmt_code[]=$code", 'code of another order' => strstr($foreign->cancel_url, '&pkmgmt_code'),
	'return without its session' => '&from=provider', 'unknown session' => '&from=provider&session_id=cs_live_unknown', 'session of another order' => "&from=provider&session_id=$foreign->id",
	'unpaid session' => "&from=provider&session_id=$s->id", 'cancellation code' => "&pkmgmt_code=$code",
] as $label => $end) {
	$foreign->payment_status = 'paid';
	$check("confirmation, $label: nothing", [$open("$home/paid/?order_id=$id$end"), $state($id)], [['', []], $waiting]);
	if ($label !== 'cancellation code') {
		$check("cancellation, $label: nothing", [$open("$home/pending/?order_id=$id$end"), $state($id)], [['', []], $waiting]);
	}
}
$home = 'https://www.other.example';
$check('code of another site: nothing', [$open($s->cancel_url), $state($id)], [['', []], $waiting]);
$home = 'https://www.example.com';
$s->payment_status = 'paid';
$s->success_url = str_replace('www.example.com', 'www.other.example', $s->success_url);
$check('session of another site: nothing', [$open(str_replace('www.other.example', 'www.example.com', $success($s))), $state($id)], [['', []], $waiting]);
$check('the right address still works', [$open($s->cancel_url), $state($id)], [['', ['Pending payment']], $held]);

// --- Orders that the pages must leave alone
foreach (['paid' => ['status' => 2, 'paye' => 45, 'paiement_id' => 12], 'payment on site recorded' => ['paiement_id' => 4], 'partly paid' => ['paye' => 10], 'over' => ['status' => 3], 'cancelled by the staff' => ['annulation' => 1],
	'stay begun' => ['depart' => date('Y-m-d', time() - 86400)]] as $label => $values) {
	[$id] = $book();
	$set($id, $values);
	$before = $state($id);
	$check("cancellation, $label: nothing", [$open($session()->cancel_url), $state($id)], [['', []], $before]);
}
[$id] = $book();
$s = $session();
$set($id, ['annulation' => 1]);
$check('cancelled by the staff: no payment offered', $open("$home/payment/?order_id=$id"), ['This booking can no longer be paid online. Please contact us.', []]);
$s->payment_status = 'paid';
Logger::$errors = [];
$check('... paid just before: recorded, stays cancelled, nothing sent', [$open($success($s)), $state($id)], [['', []], [1, 2, 45, 12]]);
$check('... and logged', count(preg_grep('/stays cancelled/', Logger::$errors)), 1);
[$id] = $book();
$s = $session();
$set($id, ['paye' => 45, 'paiement_id' => 4]);
$s->payment_status = 'paid';
Logger::$errors = [];
$webhook($s, time());
$check('paid on site and online: the payment on site is kept, and logged', [$state($id), count(preg_grep('/double payment/', Logger::$errors))], [[0, 1, 45, 4], 1]);
[$id] = $book();
$s = $session();
$s->payment_status = 'paid';
$set($id, ['depart' => '2026-01-01', 'arrivee' => '2026-01-04']);
$check('paid after the stay: recorded, nothing sent', [$open($success($s)), $state($id)], [['', []], $paid]);

// --- Without redirection: the booking leads to the payment page, which also confirms
$site('stripe', false);
[$id, $url] = $book();
$check('sent to the payment page', [str_starts_with($url, "$home/payment/?order_id=$id&pkmgmt_code="), $GLOBALS['sent']], [true, []]);
$check('payment on site: one summary', [$open($url), $state($id)], [['<_div>', $both], $waiting]);
$check('page loaded again: payment only', $open($url), ['<_div>', []]);
$check('left the payment: on hold', [$open($session()->cancel_url), $state($id)], [['', ['Pending payment']], $held]);
$check('the summary page, once on hold: nothing', [$open($url)[1], $state($id)], [[], $held]);

// --- Only valid once paid
$site('stripe', false, true);
[$id, $url] = $book();
$check('valid on payment: no summary before', $open($url), ['<_div>', []]);
$check('... nor on a return without its session', $open(str_replace('/payment/', '/paid/', $url) . '&from=provider'), ['', []]);
$s = $session();
$s->payment_status = 'paid';
$check('... summary once paid', [$open($success($s)), $state($id)], [['purchase', $both], $paid]);

// --- PayPlug, which notifies its payments and only gets signed addresses
$site('payplug');
[$id, $url] = $book();
$hosted = $payplug['hosted_payment'];
$check('PayPlug: booking', [$url, $GLOBALS['sent']], ['https://payplug.example/1', $both]);
$check('PayPlug: return without code: nothing', $open("$home/paid/?from=provider&order_id=$id"), ['', []]);
(new Order())->update_payment($id, date('Y-m-d H:i:s'), 45, PaymentID::PAYPLUG, 'pay_1');
$check('PayPlug: return: summary, once', [$open($hosted['return_url']), $open($hosted['return_url']), $state($id)], [['', $both], ['', []], [0, 2, 45, 3]]);
[$id] = $book();
$check('PayPlug: left the payment', [$open($payplug['hosted_payment']['cancel_url']), $state($id)], [['', ['Pending payment']], $held]);
// --- An order that can't be read is not an order that doesn't exist
$read = function (int $id): string {
	try {
		return (new Order())->read($id)['facture_id'];
	} catch (Exception $e) {
		return $e->getMessage();
	}
};
$check('no such order', $read(987654), 'Order not found with id: 987654');
$refused = ['tbl_commande' => [1040]];
$check('refused by the server', $read($id), "Order $id could not be read: MySQL error 1040");
$refused = [];
$check('... then read', strlen($read($id)), 14);

$check('no other error', array_values(preg_grep('/stays cancelled|double payment/', Logger::$errors, PREG_GREP_INVERT)), []);

echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
exit($failures === 0 ? 0 : 1);
