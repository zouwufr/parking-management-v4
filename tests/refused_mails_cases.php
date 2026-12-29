<?php
// The cases of refused_mails_test.php. order_pages_test.php prepares the fakes and the database.

use Notification\RefusedMails;
use ParkingManagement\Admin\RefusedMailsNotice;
use ParkingManagement\Booking;
use ParkingManagement\Logger;
use ParkingManagement\Notification;
use ParkingManagement\ParkingManagement;

require_once dirname(__DIR__) . '/admin/includes/refused_mails_notice.php';

$failures = $checks = 0;
$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
	$checks++;
	if ($got !== $expected) {
		$failures++;
		printf("FAIL %s\n     got      %s\n     expected %s\n", $label, json_encode($got), json_encode($expected));
	}
};
$home = 'https://www.example.com';
$options = $saved = [];
$pages = ['secret_key' => ['value' => 'k'], 'webhook_secret_key' => ['value' => 'w'], 'notification_url' => ['value' => ''],
	'success_page' => ['value' => "$home/paid/"], 'cancel_page' => ['value' => "$home/pending/"]];
$sites = [7 => ['active' => '1', 'name' => 'Parking', 'airport' => 'orly',
	'form' => ['validation_page' => ['value' => "$home/payment/"]],
	'payment' => ['enabled' => '1', 'name' => 'stripe', 'active-test' => '0', 'redirect-to-provider' => '1', 'valid-on-payment' => '0', 'properties' => ['stripe' => $pages]],
	'notification' => ['mail' => ['host' => ['value' => 'smtp.example.com'], 'login' => ['value' => 'smtp-login'], 'password' => ['value' => 'smtp-password'], 'sender' => ['value' => 'x@example.com']],
		'sms' => ['type' => 'AWS', 'user' => 'u', 'password' => 'p']],
	'mail_templates' => ['confirmation' => ['value' => 'Order {order_id}'], 'cancellation' => ['value' => 'Pay order {order_id}']],
	'sms_template' => 'Order {order_id}']];
$sessions = [];

const LOGIN = 'SMTP Error: Could not authenticate.';
$stay = 0;
/** Books, with the mail server's refusal if any, and gives the order's number. */
$book = function (string $answer = '') use (&$stay): int {
	[$GLOBALS['sent'], $GLOBALS['refusal'], $_GET] = [[], $answer, []];
	Logger::$errors = [];
	$_POST = ['site_id' => '7', 'email' => 'zoe.martin@example.com', 'nom' => 'Martinez', 'prenom' => 'Zoelie', 'code_postal' => '99123', 'ville' => 'Testville', 'pays' => '1', 'tel_port' => '+33639981234',
		'type_id' => '1', 'parking_type' => '0', 'immatriculation' => 'TT-000-TT', 'depart' => date('Y-m-d', strtotime('+10 days')) . sprintf(' %02d:%02d', 6 + intdiv(++$stay, 60), $stay % 60), 'retour' => date('Y-m-d', strtotime('+13 days')) . ' 23:00'];
	try {
		(new Booking(new ParkingManagement()))->record();
	} catch (Redirect $r) {
		$_POST = [];
		$GLOBALS['way'] = $r->getMessage() === end($GLOBALS['sessions'])->url ? 'payment' : $r->getMessage();
		return (int)$GLOBALS['wpdb']->get_var('SELECT MAX(`id_commande`) FROM `tbl_commande`');
	}
	throw new LogicException('no redirection');
};
/** The customer leaves the payment of the last order. */
$leave = function (string $answer = ''): void {
	$GLOBALS['refusal'] = $answer;
	parse_str((string)parse_url(end($GLOBALS['sessions'])->cancel_url, PHP_URL_QUERY), $_GET);
	(new Notification(new ParkingManagement()))->shortcode('cancellation');
};
$kept = fn(): mixed => $GLOBALS['options']['pkmgmt_refused_mails'] ?? null;
$notice = function (): string {
	ob_start();
	RefusedMailsNotice::show();
	return ob_get_clean();
};
/** What the notice says, one line per paragraph or break. */
$says = fn(): array => array_values(array_filter(array_map('trim', explode("\n", html_entity_decode(strip_tags(preg_replace('#</p>|<br>#', "\n", $notice())))))));
$press = function (array $post): string {
	$_POST = $post;
	try {
		RefusedMailsNotice::settle();
	} catch (Redirect $r) {
		return $r->getMessage();
	}
};
/** The button of the notice, as shown now. */
$button = function () use ($notice): array {
	preg_match_all('#name="(until|_wpnonce)" value="([^"]*)"#', $notice(), $fields);
	return array_combine($fields[1], $fields[2]);
};
$at = fn(int $time): string => date('d/m/Y H:i', $time);
$both = ['Summary of your order', 'SMS'];

// --- Emails that leave
$book();
$check('an email that leaves: nothing kept, nothing written, no notice', [$sent, $kept(), $saved, $notice()], [$both, null, [], '']);

// --- One refusal
$start = $clock;
$first = $book(LOGIN);
$check('refused: the booking goes on to its payment, with its text message', [$way, $sent], ['payment', ['SMS']]);
$check('.. kept: when, order, email, reason', $kept(), ['mails' => [[$start, $first, 'confirmation', 'login']], 'count' => 1, 'since' => $start, 'sent' => 0]);
$check('.. not loaded with every page of the website', $saved, [false]);
$check('.. the notice', $says(), [
	"Booking emails that were not sent: 1, since {$at($start)}.",
	"Confirmation not received, orders: $first.",
	'To do: in parkineo, edit each of these orders, tick "Renvoyer Mail" and save. The customer then gets the confirmation.',
	'Why:', 'the mail server refused the login or the password (1)',
	"No email was sent since the last failure, on {$at($start)}: the next ones may fail too.",
	'Then check the email settings, in the Notification tab of the car park.', 'Dealt with',
]);

// --- A second one, of the other kind
$clock += 3600;
$leave('SMTP Error: Could not connect to SMTP host.');
$check('the email to finish the payment is refused too', $kept(), ['mails' => [[$start, $first, 'confirmation', 'login'], [$clock, $first, 'payment', 'connection']], 'count' => 2, 'since' => $start, 'sent' => 0]);
$check('.. the notice', array_slice($says(), 0, 9), [
	"Booking emails that were not sent: 2, since {$at($start)}.",
	"Confirmation not received, orders: $first.",
	'To do: in parkineo, edit each of these orders, tick "Renvoyer Mail" and save. The customer then gets the confirmation.',
	"Email to finish the payment not received, orders: $first.",
	'Check in parkineo whether they are paid before sending a confirmation.',
	'Why:', 'the mail server refused the login or the password (1)', 'the mail server could not be reached (1)',
	"No email was sent since the last failure, on {$at($clock)}: the next ones may fail too.",
]);
$clock += 60;
$third = $book(LOGIN);
$check('several orders, each named once', $says()[1], "Confirmation not received, orders: $first, $third.");

// --- An email leaves after them
$clock += 60;
$book();
$check('a later email leaves: the notice stays and says it', [$sent, $says()[0], $says()[8]], [$both,
	"Booking emails that were not sent: 3, since {$at($start)}.", "An email was sent since the last failure, on {$at($clock)}: sending works again."]);
$clock += 60;
$last = $book(LOGIN);
$check('refused again: it no longer says it', [$kept()['sent'], $says()[8]], [0, "No email was sent since the last failure, on {$at($clock)}: the next ones may fail too."]);

// --- Who sees it, and the button
$before = $kept();
$shown = $button();
$check('the button carries the last refusal and a nonce', $shown, ['until' => (string)$clock, '_wpnonce' => 'nonce of pkmgmt_refused_mails']);
$may = false;
$check('without the right: no notice, no button', [$notice(), $press($shown), $kept()], ['', 'refused 403', $before]);
$may = true;
$check('without the nonce: nothing', [$press(['until' => $shown['until']]), $kept()], ['refused 403', $before]);
$check('with a wrong one: nothing', [$press(['_wpnonce' => 'x'] + $shown), $kept()], ['refused 403', $before]);
$check('without a date: nothing is dealt with', [$press(['_wpnonce' => $shown['_wpnonce']]), $kept()], [$home, $before]);
$clock += 60;
$late = $book(LOGIN);
$check('dealt with while another one was refused: only that one stays', [$press($shown), $kept()],
	[$home, ['mails' => [[$clock, $late, 'confirmation', 'login']], 'count' => 1, 'since' => $clock, 'sent' => 0]]);
$check('dealt with: gone', [$press($button()), $kept(), $notice()], [$home, null, '']);
$check('.. pressed twice: nothing more', [$press($shown), $kept()], [$home, null]);
$clock += 60;
$again = $book(LOGIN);
$check('refused after that: the notice is back, with that one only', array_slice($says(), 0, 2),
	["Booking emails that were not sent: 1, since {$at($clock)}.", "Confirmation not received, orders: $again."]);
RefusedMails::add($again, 'confirmation', LOGIN);
$check('the same order twice: two emails, named once', array_slice($says(), 0, 2),
	["Booking emails that were not sent: 2, since {$at($clock)}.", "Confirmation not received, orders: $again."]);
$press($button());

// --- The answers of the mail server, and nothing of the customer
foreach ([
	'SMTP Error: Could not authenticate.' => 'login',
	'SMTP Error: Could not connect to SMTP host. Failed to connect to server smtp.example.com' => 'connection',
	'SMTP connect() failed.' => 'connection',
	'The following From address failed: x@example.com : MAIL FROM command failed,smtp-login not allowed,550' => 'sender',
	'Invalid address:  (From): x@' => 'sender',
	'SMTP Error: The following recipients failed: zoe.martin@example.com: <zoe.martin@example.com> Martinez unknown, +33639981234' => 'recipient',
	'Invalid address:  (to): zoe.martin' => 'recipient',
	'SMTP Error: data not accepted.' => 'content',
	'Quota of smtp-login <zoe.martin@example.com> reached by 203.0.113.7' => 'other',
] as $answer => $reason) {
	$id = $book($answer);
	$check("answer kept in our words: $reason", $kept(), ['mails' => [[$clock, $id, 'confirmation', $reason]], 'count' => 1, 'since' => $clock, 'sent' => 0]);
	$check('.. nothing else, kept or shown', preg_match('/martin|zoe|testville|99123|63998|TT-000|smtp-|203\.0|@/i', json_encode($kept()) . $notice()), 0);
	$press($button());
}
$sites[7]['notification']['mail']['password']['value'] = '';
$id = $book();
$check('settings not complete: kept too', [$way, $kept()['mails']], ['payment', [[$clock, $id, 'confirmation', 'settings']]]);
$sites[7]['notification']['mail']['password']['value'] = 'smtp-password';
$options = [];
$sites[7]['mail_templates']['confirmation']['value'] = '';
$book();
$check('no text for this email in the settings: none is expected, nothing kept', [$sent, $kept()], [['SMS'], null]);
$sites[7]['mail_templates']['confirmation']['value'] = 'Order {order_id}';

// --- Never more than 50, never older than 90 days
$start = $clock;
for ($i = 1; $i <= 60; $i++) {
	$clock = $start + $i;
	RefusedMails::add($i, 'confirmation', LOGIN);
}
$check('60 refused: 50 kept, the last ones, and all of them counted', [count($kept()['mails']), $kept()['mails'][0][1], $kept()['mails'][49][1], $kept()['count'], $kept()['since']], [50, 11, 60, 60, $start + 1]);
$check('.. the notice', array_slice($says(), 0, 3), ["Booking emails that were not sent: 60, since {$at($start + 1)}.", 'Only the last 50 are listed here.', 'Confirmation not received, orders: ' . implode(', ', range(11, 60)) . '.']);
$clock = $start + 90 * 86400 + 58;
$check('90 days later: the older ones go', [$says()[0], $kept()['mails'], $kept()['count']],
	["Booking emails that were not sent: 2, since {$at($start + 59)}.", [[$start + 59, 59, 'confirmation', 'login'], [$start + 60, 60, 'confirmation', 'login']], 2]);
$clock += 2;
$check('.. then all of them, and the record', [$notice(), $kept()], ['', null]);

// --- The record can not be saved, or not even read
$not_saved = true;
$id = $book(LOGIN);
$check('not saved: the booking goes on, and the log says it', [$way, $sent, $id > 0, Logger::$errors], ['payment', ['SMS'], true,
	['mail.send: ' . LOGIN, 'refused_mails.save: the emails that did not leave could not be saved']]);
$not_saved = false;
$no_options = true;
$book(LOGIN);
$check('not read: the same', [$way, $sent, count(preg_grep('/^refused_mails\.save: /', Logger::$errors))], ['payment', ['SMS'], 1]);
$book();
$check('.. nor does it stop an email that leaves', [$way, $sent, count(Logger::$errors)], ['payment', $both, 1]);
$check('.. nor the pages of the admin', $notice(), '');
$no_options = false;

// --- Whatever the record holds, the page stays safe
$options['pkmgmt_refused_mails'] = ['mails' => [[$clock, '<b>1</b>', 'confirmation', '<i>x</i>']], 'count' => 1, 'since' => $clock, 'sent' => 0];
$check('escaped', [preg_match('/<b>|<i>/', $notice()), str_contains($notice(), '&lt;b&gt;1&lt;/b&gt;'), $says()[4]], [0, true, 'unknown reason, see the log of the plugin (1)']);
$options['pkmgmt_refused_mails'] = ['mails' => 'x', 'count' => 'x'];
$book(LOGIN);
$check('a damaged record: the booking goes on', [$way, $sent], ['payment', ['SMS']]);

echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
exit($failures === 0 ? 0 : 1);
