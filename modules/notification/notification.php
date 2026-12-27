<?php

namespace ParkingManagement;

use Booking\Member;
use Booking\MovedParking;
use Booking\Order;
use Booking\OrderLink;
use Booking\Site;
use Booking\Vehicle;
use Exception;
use Notification\Mail;
use Notification\RefusedMails;
use ParkingManagement\interfaces\IShortcode;
use Notification\SMS;

require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "notification" . DS . "includes" . DS . "mail.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "notification" . DS . "includes" . DS . "refused_mails.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "notification" . DS . "includes" . DS . "sms.php";

class Notification implements IShortcode
{
	private ParkingManagement $pm;

	public function __construct(ParkingManagement $pm)
	{
		$this->pm = $pm;

	}

	public function shortcode(string $type): string
	{
		if (!array_key_exists('order_id', $_GET) || !is_numeric($_GET['order_id']))
			return '';
		$order_id = (int)$_GET['order_id'];
		try {
			return match ($type) {
				'confirmation' => $this->confirmationPage($order_id),
				'cancellation' => $this->cancellationPage($order_id),
				default => ''
			};
		} catch (Exception $e) {
			Logger::error("notification.shortcode", ['order_id' => $order_id, 'error' => Logger::reason($e)]);
			return '';
		}
	}

	/**
	 * Reached after the booking, with a signed address, or on the way back from the payment. Never
	 * changes the order, except to record the payment that Stripe confirms.
	 *
	 * @throws Exception
	 */
	private function confirmationPage(int $order_id): string
	{
		$order = new Order();
		$site = $this->siteOf($order->read($order_id));
		$payment = new Payment($this->pm);
		$payment->setSite($site);
		$payment->setOrderId($order_id);
		$paid_amount = null;
		$return = ($_GET['from'] ?? '') === 'provider';
		if (!($return ? $payment->isReturn($paid_amount) : OrderLink::isValid($order_id, 'confirmation') && !Payment::validateOnPayment($site))) {
			Logger::info("notification.confirmation", ['message' => 'address not accepted, nothing done', 'order_id' => $order_id]);
			return '';
		}
		$row = $order->read($order_id);
		if ($return && Order::isOnHold($row) && !MovedParking::of((int)$row['site_id'])->isOpen())
			return MovedParking::notice(MovedParking::paymentToCheck());
		$data = $this->getData($order_id, $row, $site);
		if (!$this->isCurrent($row) || !self::once($order_id, $return ? 'paid' : 'confirmation'))
			return '';
		$this->confirmation($data, $site);
		return $paid_amount > 0 ? $this->purchaseTracking($order_id, $paid_amount, $data['info_name']) : '';
	}

	/**
	 * Reached with a signed address, from the provider's "back" link: the order waits for its payment.
	 *
	 * @throws Exception
	 */
	private function cancellationPage(int $order_id): string
	{
		if (!OrderLink::isValid($order_id, 'cancellation')) {
			Logger::info("notification.cancellation", ['message' => 'address not accepted, nothing done', 'order_id' => $order_id]);
			return '';
		}
		$order = new Order();
		$row = $order->read($order_id);
		$site = $this->siteOf($row);
		$parking = MovedParking::of((int)$row['site_id']);
		if (!$parking->isOpen())
			return Order::isWaiting($row) ? $parking->unpaidNotice($row, $order_id, $site, true) : '';
		// Once per order: the page left open must not undo what the staff did since
		if (Payment::validateOnPayment($site) || !self::once($order_id, 'cancellation') || !$order->hold($order_id, $parking))
			return '';
		$template = str_replace(
			'order_id={order_id}',
			str_replace('&', '&amp;', OrderLink::query($order_id, 'payment')),
			$site['mail_templates']['cancellation']['value']
		);
		$this->mail($site, $this->getData($order_id, $row, $site), esc_html__('Pending payment', 'parking-management'), $template, RefusedMails::PAYMENT);
		return '';
	}

	/**
	 * Sends the summary of a booking just made, once. With $again, sends it once more, by email only:
	 * somebody else asked for the same booking.
	 *
	 * @throws Exception
	 */
	public function booked(int $order_id, array $site, bool $again = false): void
	{
		if (self::once($order_id, $again ? 'again' : 'confirmation'))
			$this->confirmation($this->getData($order_id, (new Order())->read($order_id), $site), $again ? ['sms_template' => ''] + $site : $site);
	}

	/** The next summary, or the next time the payment is left, counts as the first one again. */
	public static function forget(int $order_id, string ...$events): void
	{
		global $wpdb;
		foreach ($events as $event)
			$wpdb->query($wpdb->prepare("DELETE FROM `$wpdb->options` WHERE `option_name` = %s", ["pkmgmt_{$event}_{$order_id}"]));
	}

	/** Emails and texts the summary of an order. */
	public function confirmation(array $data, array $site): void
	{
		try {
			$this->mail($site, $data, esc_html__('Summary of your order', 'parking-management'), $site['mail_templates']['confirmation']['value'], RefusedMails::CONFIRMATION);
			$this->sms($site, $data, $site['sms_template']);
		} catch (Exception $e) {
			Logger::error("notification.confirmation", ['order_id' => $data['order_id'], 'error' => Logger::reason($e)]);
		}
	}

	/**
	 * @throws Exception
	 */
	private function siteOf(array $order): array
	{
		return Site::findByLegacySiteId($order['parking_id']) ?? Site::defaultSite()
			?? throw new Exception("no site could be resolved for this order");
	}

	/** Not cancelled, stay not over, and not paid long ago: the summary is still worth sending. */
	private function isCurrent(array $order): bool
	{
		return (int)$order['annulation'] === 0
			&& strtotime($order['arrivee'] . ' ' . $order['arrivee_heure']) > time()
			&& ((float)$order['paye'] == 0 || strtotime($order['date_paiement']) > time() - 2 * 86400);
	}

	/** True the first time only, also when two visits arrive together: the name of an option is unique. */
	private static function once(int $order_id, string $event): bool
	{
		global $wpdb;
		return $wpdb->query($wpdb->prepare(
			"INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
			["pkmgmt_{$event}_{$order_id}", gmdate('Y-m-d H:i:s')]
		)) !== 0;
	}

	/**
	 * GTM purchase event (container loaded by the GTM4WP plugin), emitted once, when
	 * Stripe has confirmed the session as paid.
	 */
	private function purchaseTracking(int $order_id, float $amount, string $item_name): string
	{
		$value = round($amount, 2);
		$ecommerce = [
			'transaction_id' => (string)$order_id,
			'value' => $value,
			'currency' => 'EUR',
			'items' => [[
				'item_name' => $item_name,
				'price' => $value,
				'quantity' => 1,
			]],
		];
		$json = wp_json_encode($ecommerce, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION);
		if ($json === false)
			return '';
		return "<script>\nwindow.dataLayer = window.dataLayer || [];\ndataLayer.push({ ecommerce: null });\ndataLayer.push({ event: \"purchase\", ecommerce: {$json} });\n</script>";
	}

	private function mail(array $site, array $data, string $subject, $template, string $email): void
	{
		if (empty($template)) {
			Logger::warning("notification.mail", "mail not sent for order {$data['order_id']}: missing template");
			return;
		}
		$message = replacePlaceholders($template, $data);
		if (Mail::send(
			$site['notification']['mail'] ?? [],
			$data['member_email'],
			$subject,
			nl2br($message)
		)) {
			Logger::info("notification.mail", "mail sent for order {$data['order_id']}");
			RefusedMails::sent();
		} else {
			Logger::warning("notification.mail", "mail not sent for order {$data['order_id']}");
			RefusedMails::add((int)$data['order_id'], $email, Mail::$error);
		}
	}

	private function sms(array $site, array $data, $template): void
	{
		if (empty($template)) {
			return;
		}
		$message = replacePlaceholders($template, $data);
		if (SMS::send($site['notification']['sms'] ?? [], $data['order_telephone'], $message))
			Logger::info("notification.sms", "message sent for order {$data['order_id']}");
		else
			Logger::warning("notification.sms", "message not sent for order {$data['order_id']}");
	}

	/**
	 * @throws Exception
	 */
	private function getData(int $order_id, array $order, array $site): array
	{
		$memberInstance = new Member();
		$member = $memberInstance->read($order['membre_id']);
		$vehicleInstance = new Vehicle();
		$vehicle = $vehicleInstance->read($order_id);

		$info = $site['info'] ?? [];
		$data = replacementData('member', $member);
		$data = array_merge($data, replacementData('order', $order));
		$data = array_merge($data, replacementData('vehicle', $vehicle));
		$data['order_depart_formated'] = DatesRange::convertDate($data['order_depart'] . ' ' . $data['order_depart_heure'], 'Y-m-d H:i:s', 'd MMMM y H:mm');
		$data['order_arrivee_formated'] = DatesRange::convertDate($data['order_arrivee'] . ' ' . $data['order_arrivee_heure'], 'Y-m-d H:i:s', 'd MMMM y H:mm');
		$data['order_id'] = $order_id;
		$data['member_id'] = $order['membre_id'];
		$data['info_name'] = $site['name'] ?? $this->pm->title;
		$data['info_address'] = $info['address'] ?? '';
		$data['info_mobile'] = $info['mobile'] ?? '';
		$data['info_rcs'] = $info['RCS'] ?? '';
		$data['info_email'] = $info['email'] ?? '';
		$data['form_options_late_price'] = $site['form']['options']['late']['price'] ?? 0;
		$data['url_access'] = home_url();
		$data['home_url'] = home_url();
		return $data;
	}
}
