<?php

namespace ParkingManagement;

use Booking\BookingsClosed;
use Booking\Form;
use Booking\HomeForm;
use Booking\Member;
use Booking\MovedParking;
use Booking\Order;
use Booking\OrderLink;
use Booking\RecentOrders;
use Booking\SameBooking;
use Booking\Site;
use Booking\SupabaseSync;
use Booking\Vehicle;
use Exception;
use ParkingManagement\interfaces\IParkingmanagement;
use ParkingManagement\interfaces\IShortcode;

require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "parking_type.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "vehicle_type.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "iata.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "airport.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "terminal.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "types" . DS . "order_status.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "site.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "moved_parking.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "late_payment.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "website_version.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "form.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "home_form.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "member.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "order_link.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "order.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "vehicle.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "recent_orders.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "same_booking.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "supabase_client.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "booking" . DS . "includes" . DS . "supabase_sync.php";

class Booking implements IShortcode, IParkingManagement
{

	private ParkingManagement $pm;

	/** Why this request's booking was refused, for the form that it shows again. HTML. */
	private static ?string $refusal = null;

	public function __construct(ParkingManagement $pm)
	{
		$this->pm = $pm;
	}

	public function shortcode($type): string
	{
		return match ($type) {
			'form' => $this->shortcode_form(),
			'home-form' => $this->shortcode_home_form(),
			default => '',
		};
	}

	private function shortcode_form(): string
	{
		$form = new Form($this->pm);
		return $this->message() .
			Html::_div(array('class' => 'form container-md col mt-5'),
				Html::_div(array('class' => 'row'),
					Html::_div(array('class' => 'col-12'),
						Html::_form('reservation', 'reservation', 'post', '', array(),
							Html::_div(array('class' => 'row'),
								Html::_div(array('class' => 'col-12'),
									$form->section_location_and_dates(),
									$form->section_vehicle_and_parking(),
									$form->section_your_details(),
									$form->total(),
									$form->cgv(),
									$form->submit(),
								),
							)
						)
					)
				),
				$form->dialog_booking_confirmation(),
			)
			. $form->spinner();
	}

	private function message(): string
	{
		return self::$refusal ?? '';
	}


	private function shortcode_home_form(): string
	{
		$home_form = new HomeForm($this->pm);
		return Html::_div(array('class' => 'home-form container-md col-xl-6 my-4'),
			Html::_div(array('class' => 'row'),
				Html::_div(array('class' => 'col-12'),
					Html::_form('quote', 'quote', 'post', '', array(),
						$home_form->hidden($this->pm),
						Html::_div(array('class' => 'row row-cols-3'),
							$home_form->quote($this->pm),
						)
					)
				)
			)
		);
	}

	/**
	 * Books, and sends the browser to the next page. A refused booking returns: WordPress then shows
	 * the page of the form, filled in from this same request (see Form::submitted()). Nothing is
	 * kept anywhere, and nothing goes to an address.
	 */
	public function record(): void
	{
		// When a form is sent twice, the browser leaves the first request: it ends all the same
		ignore_user_abort(true);
		$site = Site::current() ?? [];
		$payment = new Payment($this->pm);
		$payment->setSite($site);
		$notification = new Notification($this->pm);
		$same = new SameBooking($site);

		try {
			$same->lock();
			$order = new Order();
			$parking = MovedParking::of(Order::resolveLegacySiteID($site)->value);
			$same->find($order, $parking->isOpen());
			if ($same->order_id) {
				$order_id = $same->order_id;
				$payment->setOrderId($order_id);
				try {
					if ($parking->isOpen())
						$this->goOn($same, $order, $payment, $site);
				} catch (BookingsClosed $e) {
					$parking = $e->parking;
				}
				if (!$parking->isOpen()) {
					$this->goOnClosed($same, $payment, $parking, $site);
					return;
				}
			} elseif ($order_id = $same->elsewhere($order)) {
				$notification->booked($order_id, $site, true);
				throw new Exception(__('This booking already exists. Its confirmation was sent to this email address.', 'parking-management'));
			} elseif (!$parking->isOpen()) {
				throw new BookingsClosed($parking);
			} else {
				$order_id = $order->create((new Member())->fromForm());
				(new Vehicle())->create($order_id);
				RecentOrders::remember($order_id, SameBooking::form(), $order->written($order_id));
				// Best-effort mirror to Supabase - never fails the booking itself, see
				// SupabaseSync::pushOrder().
				SupabaseSync::pushOrder($order_id, $site);
				$payment->setOrderId($order_id);
			}

			if ($payment->isEnabled() && $payment->doRedirect()) {
				Logger::debug('booking.record', ["order_id" => $order_id]);
				$notification->booked($order_id, $site);
				$payment->redirect();
			}
			wp_redirect($this->confirmationPage($order_id, $site));
			exit(0);

		} catch (BookingsClosed $e) {
			$same->unlock();
			Logger::info("booking.record", Logger::reason($e));
			self::$refusal = MovedParking::notice($e->parking->message($site), $e->parking->url(Form::submitted()));
		} catch (Exception $e) {
			$same->unlock();
			Logger::error("booking.record", Logger::reason($e));
			self::$refusal = Html::_alert('danger', esc_html($e->getMessage()));
		}
	}

	/**
	 * Same, once the car park no longer takes its bookings here. An order that is paid or still
	 * counts moved with it, and the customer keeps it as it is; one that waited for its payment has
	 * no place any more, and is booked again. Nothing is written, except a payment already made.
	 *
	 * @throws Exception
	 */
	private function goOnClosed(SameBooking $same, Payment $payment, MovedParking $parking, array $site): void
	{
		$order_id = $same->order_id;
		OrderLink::allow($order_id);
		// Closed when the customer books it again: it must not be paid any more
		$paid_page = $same->waiting ? $payment->settledPage($same->on_hold && $parking->hasMoved()) : '';
		if ($paid_page === '' && $same->on_hold) {
			if ($same->waiting)
				throw new BookingsClosed($parking);
			$message = MovedParking::paymentToCheck();
		} elseif ($same->changed) {
			throw new Exception(__('You already have a booking for this vehicle on these dates, paid or handled by our team. Nothing was changed: please contact us.', 'parking-management'));
		} elseif ($paid_page === '' && $same->waiting) {
			$message = MovedParking::toPayOnArrival($site);
		} else {
			wp_redirect($paid_page ?: $this->confirmationPage($order_id, $site));
			exit(0);
		}
		$same->unlock();
		self::$refusal = MovedParking::notice($message);
	}

	/**
	 * Goes on with an order that this browser has already made, brought up to date with the form.
	 * An order that is paid, changed by the staff or begun is never touched: the browser then goes
	 * to the page that follows it, or is told that nothing changed.
	 *
	 * @throws Exception
	 */
	private function goOn(SameBooking $same, Order $order, Payment $payment, array $site): void
	{
		$order_id = $same->order_id;
		OrderLink::allow($order_id);
		$waiting = $same->waiting;
		if ($waiting)
			$order->check($order_id);
		try {
			$paid_page = $payment->settledPage($waiting && $same->changed);
		} catch (Exception $e) {
			if ($waiting)
				throw $e;
			$paid_page = '';
		}
		if ($waiting && $paid_page === '')
			$waiting = $same->changed ? $order->correct($order_id, (new Member())->fromForm($order_id)) : $order->resume($order_id);
		if (!$waiting || $paid_page !== '') {
			if ($same->changed)
				throw new Exception(__('You already have a booking for this vehicle on these dates, paid or handled by our team. Nothing was changed: please contact us.', 'parking-management'));
			wp_redirect($paid_page ?: $this->confirmationPage($order_id, $site));
			exit(0);
		}
		if ($same->changed) {
			(new Vehicle())->correct($order_id);
			RecentOrders::remember($order_id, SameBooking::form(), $order->written($order_id));
			Notification::forget($order_id, 'confirmation', 'cancellation');
		} elseif ($same->on_hold) {
			Notification::forget($order_id, 'cancellation');
		}
	}

	private function confirmationPage(int $order_id, array $site): string
	{
		return (($site['form']['validation_page']['value'] ?? '') ?: home_url()) . '?' . OrderLink::query($order_id, 'confirmation');
	}
}
