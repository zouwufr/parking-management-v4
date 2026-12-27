<?php

namespace ParkingManagement;

use Booking\MovedParking;
use Booking\Order;
use Booking\OrderLink;
use Booking\Site;
use Exception;
use ParkingManagement\interfaces\IParkingmanagement;
use ParkingManagement\interfaces\IPayment;
use ParkingManagement\interfaces\IShortcode;
use Payment\MyPos;
use Payment\Payplug;
use Payment\Stripe;

require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "payment_id.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "includes" . DS . "payplug.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "includes" . DS . "mypos.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "payment" . DS . "includes" . DS . "stripe.php";

class Payment implements IShortcode, IParkingManagement
{

	private ParkingManagement $pm;
	private string $provider = '';

	private array $config = [];

	private int $order_id = 0;

	public function __construct(ParkingManagement $pm)
	{
		$this->pm = $pm;
	}


	private function getInstanceProvider(): IPayment
	{
		Logger::debug('payment.getInstanceProvider', ["provider" => $this->provider]);
		return match ($this->provider) {
			'mypos' => new MyPos($this->config, $this->order_id),
			'stripe' => new Stripe($this->config, $this->order_id),
			default => new Payplug($this->config, $this->order_id),
		};
	}

	public function shortcode(string $type): string
	{
		if (!array_key_exists('order_id', $_GET) || !is_numeric($_GET['order_id'])
			|| (array_key_exists('from', $_GET) && $_GET['from'] === 'provider')
		)
			return '';
		$this->order_id = (int)$_GET['order_id'];
		// The links of the emails sent before these codes existed still open the payment, but its
		// cancellation address then carries no code either
		$own = OrderLink::isValid($this->order_id, 'payment', 'confirmation');
		$order = $this->resolveSiteFromOrder();
		if (!$this->isEnabled())
			return '';
		if ($order !== null && Order::isPaid($order, PaymentID::fromProvider($this->provider)))
			return '';
		if ($order !== null && Order::isCancelled($order))
			return esc_html__('This booking can no longer be paid online. Please contact us.', 'parking-management');
		if ($order !== null) {
			$parking = MovedParking::of((int)$order['site_id']);
			if (!$parking->isOpen())
				return $parking->unpaidNotice($order, $this->order_id, Site::findByLegacySiteId($order['parking_id']) ?? [], $own);
		}
		return match ($this->provider) {
			'payplug', 'mypos', 'stripe' => $this->run_provider(),
			default => sprintf('[parking-management type="payment" payment_provider="%s"]', $this->provider)
		};

	}
	public function run_provider(): string
	{
		$instance = $this->getInstanceProvider();
		return $instance->pay();
	}

	/** Sends the browser to the provider. Returns when the provider gives no page to pay on. */
	public function redirect(): void
	{
		$instance = $this->getInstanceProvider();
		$instance->redirect();
	}

	public function isEnabled(): bool
	{
		return ($this->config['enabled'] ?? '0') == '1';
	}

	public function doRedirect(): bool
	{
		return ($this->config['redirect-to-provider'] ?? '0') == '1';
	}

	public static function validateOnPayment(array $site): bool
	{
		return ($site['payment']['valid-on-payment'] ?? '0') === '1';
	}

	/**
	 * Configures this instance from an already-resolved site (used right after
	 * order creation, in the same request, where the site is already known).
	 */
	public function setSite(array $site): void
	{
		$this->config = $site['payment'] ?? [];
		$this->provider = $this->config['name'] ?? 'payplug';
	}

	public function setOrderId(int $order_id): void
	{
		$this->order_id = $order_id;
	}

	/**
	 * Resolves the site from the order's own `parking_id` - used whenever Payment
	 * is reached outside the original booking request (payment page, provider
	 * redirect back, webhook), where there is no `site_id` in the current request.
	 */
	private function resolveSiteFromOrder(): ?array
	{
		$site = $row = null;
		try {
			$order = new Order();
			$row = $order->read($this->order_id);
			$site = Site::findByLegacySiteId($row['parking_id']);
		} catch (Exception $e) {
			Logger::error('payment.resolveSiteFromOrder', ['order_id' => $this->order_id, 'error' => Logger::reason($e)]);
		}
		$this->setSite($site ?? Site::defaultSite() ?? []);
		return $row;
	}

	/**
	 * Before going on with an order: see Stripe::settledPage(). The other providers can't close a
	 * page: what is paid there is recorded, and a difference with the order is logged.
	 *
	 * @throws Exception
	 */
	public function settledPage(bool $close): string
	{
		if (!$this->isEnabled() || $this->provider !== 'stripe')
			return '';
		try {
			return Stripe::settledPage($this->config, $this->order_id, $close);
		} catch (Exception $e) {
			Logger::error('payment.settledPage', ['order_id' => $this->order_id, 'error' => Logger::reason($e)]);
			throw new Exception(__('Your booking is saved, but its payment can not be checked for now. Please try again in a few minutes.', 'parking-management'));
		}
	}

	/**
	 * Whether the customer really comes back from the provider with this order. Stripe is asked, and
	 * its payment recorded; the others notify the payment themselves and get a signed return address.
	 *
	 * @param float|null $paid_amount set to the amount the provider confirmed as paid, null otherwise
	 */
	public function isReturn(?float &$paid_amount = null): bool
	{
		$paid_amount = null;
		if ($this->provider === 'stripe')
			return !empty($_GET['session_id']) && Stripe::updatePaymentStatus($this->config, $this->order_id, $paid_amount);
		return OrderLink::isValid($this->order_id, 'provider');
	}
}
