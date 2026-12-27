<?php

namespace Booking;

use Exception;
use ParkingManagement\database\database;
use ParkingManagement\Logger;
use ParkingManagement\Price;
use wpdb;

/**
 * Whether the form being sent is a booking already made: sent twice, or sent again from the page
 * of the payment. Same booking: same car, same car park, stays that overlap.
 */
class SameBooking
{
	private const WAIT = 20;
	private const FIELDS = [...Price::FIELDS, 'email', 'nom', 'prenom', 'code_postal', 'ville', 'pays', 'tel_port',
		'destination', 'destination_id', 'terminal', 'marque', 'modele', 'immatriculation'];

	/** Order that this browser made for the same booking, 0 when there is none. */
	public int $order_id = 0;
	/** Whether that order still waits for its payment, as this website wrote it. */
	public bool $waiting = false;
	/** Whether the form asks for something else than that order. */
	public bool $changed = false;
	/** Whether the customer had left its payment. */
	public bool $on_hold = false;

	private ?wpdb $conn = null;
	private int $site_id;
	private string $plate;
	private string $lock;

	public function __construct(array $site)
	{
		$this->site_id = Order::resolveLegacySiteID($site)->value;
		$this->plate = self::plate($_POST['immatriculation'] ?? '');
		$this->lock = database::lockName("$this->site_id|$this->plate");
	}

	/**
	 * One request at a time for a car and a car park: the next one then sees the order. The lock
	 * goes with the connection, so it never outlives this request. Member takes a second lock on the
	 * same connection meanwhile: MySQL keeps both since 5.7.5, MariaDB since 10.0.2.
	 *
	 * @throws Exception when the same booking is still being recorded, or when there is no connection
	 */
	public function lock(): void
	{
		$conn = database::connect() ?: null;
		$got = $conn?->get_var($conn->prepare('SELECT GET_LOCK(%s, %d)', [$this->lock, self::WAIT]));
		if ($got === null && ($conn === null || database::isGone($conn))) {
			Logger::error('same_booking.lock', ['message' => 'no connection', 'error' => $conn === null ? 0 : database::errno($conn)]);
			throw new Exception(__('The bookings of this car park are being updated. Please try again in a few minutes.', 'parking-management'));
		}
		$this->conn = $conn;
		if ($got === null) {
			Logger::error('same_booking.lock', ['message' => 'no lock, going on without']);
		} elseif ((int)$got !== 1) {
			throw new Exception(__('This booking is being recorded. Please wait a moment, then send the form again.', 'parking-management'));
		}
		// Before what is left to do once the browser has its answer
		register_shutdown_function([$this, 'unlock']);
	}

	public function unlock(): void
	{
		$this->conn?->get_var($this->conn->prepare('SELECT RELEASE_LOCK(%s)', [$this->lock]));
		$this->conn = null;
	}

	/**
	 * Looks for the same booking among the last orders of this browser: first with the same hours,
	 * then the last one.
	 *
	 * @param bool $open whether the car park still takes its bookings here: the price counts only then
	 * @throws Exception
	 */
	public function find(Order $order, bool $open = true): void
	{
		$found = null;
		foreach (RecentOrders::ofThisBrowser() as $order_id => $known) {
			$row = $order->find($order_id);
			if ($row === null || Order::isCancelled($row) || (int)$row['site_id'] !== $this->site_id || !$this->isSameCar($order_id))
				continue;
			$start = substr("{$row['depart']} {$row['depart_heure']}", 0, 16);
			$end = substr("{$row['arrivee']} {$row['arrivee_heure']}", 0, 16);
			$same_hours = [$start, $end] === [$_POST['depart'] ?? '', $_POST['retour'] ?? ''];
			if ($same_hours || ($found === null && $start < ($_POST['retour'] ?? '') && $end > ($_POST['depart'] ?? '')))
				$found = [$order_id, $known, $row];
			if ($same_hours)
				break;
		}
		if ($found === null)
			return;
		[$this->order_id, [$form, $written], $row] = $found;
		$this->waiting = Order::isWaiting($row) && (!$open || $written === $order->written($this->order_id));
		$this->on_hold = (int)$row['annulation'] !== 0;
		$this->changed = $form !== self::form() || ($open && $this->waiting && $order->total() !== round((float)$row['total'], 2));
	}

	/** Order of the same customer, car, car park and hours made by another browser, 0 when there is none. */
	public function elsewhere(Order $order): int
	{
		$member_id = (new Member())->isMemberExists(wp_unslash($_POST['email'] ?? ''));
		foreach ($member_id ? $order->withSameHours((int)$member_id) : [] as $order_id) {
			if ($this->isSameCar((int)$order_id))
				return (int)$order_id;
		}
		return 0;
	}

	/** Checksum of what the form asks for, to know whether it changes. */
	public static function form(): string
	{
		return hash_hmac('sha256', serialize(array_map(static fn(string $field): mixed => $_POST[$field] ?? '', self::FIELDS)), wp_salt());
	}

	private function isSameCar(int $order_id): bool
	{
		return $this->plate !== '' && $this->plate === self::plate((new Vehicle())->details($order_id)['immatriculation'] ?? '');
	}

	private static function plate(mixed $text): string
	{
		return is_string($text) ? strtoupper(preg_replace('/[^a-z0-9]/i', '', $text)) : '';
	}
}
