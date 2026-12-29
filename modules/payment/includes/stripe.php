<?php

namespace Payment;

use Booking\Member;
use Booking\Order;
use Booking\OrderLink;
use Booking\RecentOrders;
use Exception;
use ParkingManagement\API\StripeAPI;
use ParkingManagement\interfaces\IPayment;
use ParkingManagement\Logger;
use ParkingManagement\PaymentID;
use Stripe\Customer;
use Stripe\Exception\ApiErrorException;
use Stripe\Page;
use Stripe\StripeClient;

require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "includes" . DS . "stripe" . DS . "page.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "includes" . DS . "stripe" . DS . "api.php";

class Stripe implements IPayment
{
	private int $order_id;
	private array $config;
	private array $properties;
	private string $payment_url;
	private float $amount;
	/** Payment page of this request's order that can still be paid, see settledPage(). */
	private static ?object $open = null;

	public function __construct(array $config, int $order_id)
	{
		$this->order_id = $order_id;
		$this->config = $config;
		$this->properties = $config['properties']['stripe'];
		$this->payment_url = $this->initPayment();
	}

	public function pay(): string
	{
		if ($this->payment_url === '')
			return '';
		return Page::form($this->amount, $this->payment_url);
	}

	public function redirect(): void
	{
		if ($this->payment_url === '')
			return;
		wp_redirect($this->payment_url);
		exit(0);
	}

	/**
	 * Looks at the payment pages already opened for an order, before the customer goes on with it:
	 * a paid one is recorded, and one that is still open is used again.
	 *
	 * @param bool $close whether nothing must be paid on them any more, because the order changes
	 * @return string address that follows the payment, when it was made; '' otherwise
	 * @throws ApiErrorException|Exception when Stripe doesn't say: a payment could be missed
	 */
	public static function settledPage(array $config, int $order_id, bool $close): string
	{
		$stripe = new StripeClient(self::secretKey($config));
		foreach (RecentOrders::paymentPages($order_id) as $session_id) {
			try {
				$session = $stripe->checkout->sessions->retrieve($session_id);
			} catch (ApiErrorException $e) {
				if ($e->getStripeCode() === 'resource_missing') // the site now uses another account
					continue;
				throw $e;
			}
			if ($close && $session->status === 'open') {
				try {
					$session = $stripe->checkout->sessions->expire($session_id);
				} catch (ApiErrorException) { // paid at this moment
					$session = $stripe->checkout->sessions->retrieve($session_id);
				}
				if ($session->status === 'open')
					throw new Exception('the payment page could not be closed');
			}
			if ($session->status === 'complete') {
				if ($session->payment_status === 'paid')
					self::recordPayment($stripe, $session, $order_id);
				return str_replace('{CHECKOUT_SESSION_ID}', $session->id, $session->success_url);
			}
			if ($session->status === 'open')
				self::$open = $session;
		}
		return '';
	}

	/**
	 * Records the payment of the Stripe session named in the address, when Stripe says that it was
	 * made for this order, by this site, and paid.
	 *
	 * @param float|null $paid_amount set to the amount Stripe confirmed as paid, null when not paid
	 * @return bool whether Stripe confirmed the payment, already recorded or not
	 */
	public static function updatePaymentStatus($config, $order_id, ?float &$paid_amount = null): bool
	{
		$paid_amount = null;
		try {
			$properties = $config['properties']['stripe'];
			$session_id = isset($_GET['session_id']) ? sanitize_text_field($_GET['session_id']) : '';
			if (empty($session_id) || !preg_match('/^cs_(test|live)_[a-zA-Z0-9]+$/', $session_id)) {
				Logger::warning("stripe.updatePaymentStatus", ["message" => "invalid session_id format"]);
				return false;
			}
			$stripe = new StripeClient(self::secretKey($config));
			$session = $stripe->checkout->sessions->retrieve($session_id);

			// Verify that the session was made for this order and brings back to this site
			if (
				!isset($session->metadata['id_commande']) ||
				(int)$session->metadata['id_commande'] !== (int)$order_id ||
				wp_parse_url((string)$session->success_url, PHP_URL_HOST) !== wp_parse_url($properties['success_page']['value'], PHP_URL_HOST)
			) {
				Logger::warning("stripe.updatePaymentStatus", ["message" => "session metadata mismatch", "order_id" => $order_id]);
				return false;
			}

			$amount = $session->amount_total / 100;
			Logger::debug('stripe.updatePaymentStatus', [
				'order_id' => $order_id,
				'payment_status' => $session->payment_status,
				'amount' => $amount,
			]);
			if ($session->payment_status != 'paid')
				return false;
			self::recordPayment($stripe, $session, (int)$order_id);
			$paid_amount = (float)$amount;
			return true;
		} catch (Exception|ApiErrorException $e) {
			$message = [
				'exception' => 'Stripe payment status update failed',
				'order_id' => $order_id,
				'error' => Logger::reason($e)
			];
			if ($e instanceof ApiErrorException) {
				$message["request_id"] = $e->getRequestId();
				$message["http_status"] = $e->getHttpStatus();
				$message["stripe_code"] = $e->getStripeCode();
			}
			Logger::error("stripe.updatePaymentStatus", $message);
		}
		return false;
	}

	/**
	 * @throws Exception
	 */
	private static function recordPayment(StripeClient $stripe, object $session, int $order_id): void
	{
		// Normally recorded within seconds. An older link that comes back was paid before its session expired
		(new Order())->update_payment($order_id, date('Y-m-d H:i:s', min(time(), $session->expires_at)), $session->amount_total / 100, PaymentID::STRIPE, self::paymentKey($session),
			static fn(): string => self::paidAt($stripe, $session));
	}

	/** Number of the payment, the same for its notification and its return page. */
	public static function paymentKey(object $session): string
	{
		return (string)($session->payment_intent ?: $session->id);
	}

	/**
	 * Date of a payment, the same each time Stripe announces it. Asked for only once a car park has
	 * moved, or is moving: it says whether the payment was made before.
	 */
	public static function paidAt(StripeClient $stripe, object $session): string
	{
		$date = $session->created;
		try {
			if (!empty($session->payment_intent))
				$date = $stripe->paymentIntents->retrieve($session->payment_intent)->created;
		} catch (ApiErrorException $e) {
			Logger::warning('stripe.paidAt', Logger::reason($e));
		}
		return date('Y-m-d H:i:s', $date);
	}

	private static function secretKey(array $config): string
	{
		return $config['properties']['stripe'][$config['active-test'] === '1' ? 'secret_key_test' : 'secret_key']['value'];
	}

	private function initPayment(): string
	{
		$data = [];
		try {
			$member = new Member();
			$order = new Order();
			$data['post'] = $_POST;
			$data['order'] = $order->read($this->order_id);
			if ($data['order']['paye'] == $data['order']['total'])
				return '';
			$data['member'] = $member->read($data['order']['membre_id']);
			$this->amount = $data['order']['total'];
			if (self::$open && (int)self::$open->metadata['id_commande'] === $this->order_id && self::$open->amount_total === (int)round($this->amount * 100))
				return self::$open->url;
			$secretKey = self::secretKey($this->config);
			$customer = $this->getOrCreateClient($secretKey, $data);
			$success_url = $this->properties['success_page']['value'] . "?from=provider&order_id={$this->order_id}" . '&session_id={CHECKOUT_SESSION_ID}';
			$cancel_url = $this->properties['cancel_page']['value'] . "?" . OrderLink::query($this->order_id, 'cancellation');
			$stripe = new StripeClient($secretKey);
			$checkout_session = $stripe->checkout->sessions->create([
				'customer' => $customer->id,
				'customer_update' => ['address' => 'auto'],
				'line_items' => [[
					'price_data' => [
						'currency' => 'eur',
						'tax_behavior' => 'inclusive',
						'product_data' => [
							'name' => "Reservation du {$data['order']['depart']} au {$data['order']['arrivee']}",
							'tax_code' => 'txcd_20030000',
						],
						'unit_amount' => $data['order']['total'] * 100,
					],
					'quantity' => 1,
				]],
				'mode' => 'payment',
				'success_url' => $success_url,
				'cancel_url' => $cancel_url,
				'automatic_tax' => ['enabled' => true],
				'metadata' => [
					'id_commande' => $this->order_id,
				]
			]);
			RecentOrders::addPaymentPage($this->order_id, $checkout_session->id);
			return $checkout_session->url;
		} catch (Exception|ApiErrorException $e) {
			$message = [
				'order_id' => $this->order_id,
				'error' => Logger::reason($e)
			];
			if ($e instanceof ApiErrorException) {
				$error = $e->getError(); // Using getError() instead of getStripeError()
				$message["http_status"] = $e->getHttpStatus();
				$message["request_id"] = $e->getRequestId();
				$message["stripe_code"] = $e->getStripeCode();

				if ($error) {
					$message["Error Type"] = $error->type;
					$message["Error Code"] = $error->code;
				}
			}
			Logger::error("stripe.initPayment", $message);
			return '';
		}

	}

	/**
	 * @throws ApiErrorException
	 */
	private function getOrCreateClient($secret_key, $data): Customer
	{
		$stripe = new StripeClient($secret_key);
		$customers = $stripe->customers->all([
			'email' => $data['member']['email'],
			'limit' => 1
		]);
		if (!empty($customers->data)) {
			return $customers->data[0];
		} else {
			$customerData = [
				'email' => $data['member']['email'],
				'name' => $data['member']['nom'] . " " . $data['member']['prenom'],
				'preferred_locales' => ['fr-FR'],
				'address' => [
					'country' => 'FR',
					'postal_code' => $data['member']['code_postal'],
				]
			];
			return $stripe->customers->create($customerData);
		}
	}

}

new StripeAPI();
