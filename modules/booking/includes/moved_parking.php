<?php

namespace Booking;

use Exception;
use ParkingManagement\database\database;
use ParkingManagement\Html;
use ParkingManagement\Logger;
use wpdb;

/**
 * Where a car park is booked: here, in parkineo's tables, or on parkingofficiel.fr once it has moved
 * there. parkineo says it in `tbl_parking_deplace`; without this table no car park can have moved.
 * When this can't be read, no order is written: one written by mistake would never reach the staff.
 */
class MovedParking
{
	private const TABLE = 'tbl_parking_deplace';
	private const QUERY = 'SELECT `site_id`, `etat`, `slug`, `depuis` FROM `' . self::TABLE . "` WHERE `etat` <> 'parkineo'";
	private const WEBSITE = 'https://parkingofficiel.fr/parking/';
	public const NO_TABLE = 1146;
	/** Access denied to the database, the login, the table or one of its columns. */
	public const REFUSED = [1044, 1045, 1142, 1143];
	private const PLACES = ['outside', 'inside', 'inside'];

	/** State that the pages of this request show, read once for all the car parks. */
	private static ?array $shown = null;

	/**
	 * @param string $state parkineo's word (preparation, deplace, retour), '' when bookings are taken here, 'inconnu' when it can't be read
	 * @param string $since when the bookings stopped here, Paris time
	 * @param bool $table whether the table exists: the orders are then written on condition, see open()
	 * @param int $error MySQL's number, when the state can't be read
	 */
	private function __construct(
		public readonly string $state = '',
		public readonly string $slug = '',
		public readonly string $since = '',
		public readonly bool $table = true,
		public readonly int $error = 0,
	) {}

	/**
	 * The state now, for a car park of parkineo. Asked again once when the answer doesn't come;
	 * a missing right doesn't come back by itself.
	 */
	public static function of(int $site_id, ?wpdb $conn = null): self
	{
		$start = microtime(true);
		$all = self::read($conn ?? (database::connect() ?: null));
		if (is_int($all) && !in_array($all, self::REFUSED, true) && microtime(true) - $start < 2) {
			usleep(200000);
			$all = self::read(database::connect() ?: null);
		}
		if (is_int($all))
			Logger::error('moved_parking.read', ['message' => 'the state of the car parks can not be read, no booking is taken', 'error' => "MySQL error $all"]);
		return self::in($all, $site_id);
	}

	/** The state for a page to show. Not asked twice, and never to be trusted to write an order. */
	public static function shown(int $site_id): self
	{
		return self::in((self::$shown ??= [self::read(database::connect() ?: null)])[0], $site_id);
	}

	/**
	 * @return array|int|null car parks that are not booked here, null without the table, MySQL's number when it can't be read
	 */
	private static function read(?wpdb $conn): array|int|null
	{
		$rows = $conn?->get_results(self::QUERY, ARRAY_A);
		$error = $conn === null ? 0 : self::lastError($conn);
		if ($error === null)
			return array_column($rows ?? [], null, 'site_id');
		return $error === self::NO_TABLE ? null : $error;
	}

	/** MySQL's number when the state can't be read, the table missing included; null when it can. */
	public static function error(wpdb $conn): ?int
	{
		return self::errorOf($conn, self::QUERY);
	}

	/** MySQL's number when a query fails, null when it works. */
	public static function errorOf(wpdb $conn, string $sql): ?int
	{
		$conn->query($sql);
		return self::lastError($conn);
	}

	/** Without a connection, WordPress sends no query and says nothing of it. */
	private static function lastError(wpdb $conn): ?int
	{
		return $conn->ready && $conn->last_error === '' ? null : database::errno($conn);
	}

	private static function in(array|int|null $all, int $site_id): self
	{
		if (is_int($all))
			return new self('inconnu', error: $all);
		$row = $all[$site_id] ?? null;
		return $row === null ? new self(table: $all !== null) : new self((string)$row['etat'], (string)$row['slug'], (string)$row['depuis']);
	}

	/** Bookings are taken here, as always. */
	public function isOpen(): bool
	{
		return $this->state === '';
	}

	/** Booked on parkingofficiel.fr now. In the other states, it is being moved or the state is not known. */
	public function hasMoved(): bool
	{
		return $this->state === 'deplace';
	}

	/** Known not to be booked here. */
	public function isBlocked(): bool
	{
		return !in_array($this->state, ['', 'inconnu'], true);
	}

	public function isRefused(): bool
	{
		return in_array($this->error, self::REFUSED, true);
	}

	/**
	 * Condition for the query that writes an order, when the table exists: the move of a car park
	 * can begin at any moment, also after of().
	 *
	 * @param string $site_id column or number of the car park
	 */
	public static function open(string $site_id): string
	{
		return 'NOT EXISTS (SELECT 1 FROM `' . self::TABLE . '` WHERE `' . self::TABLE . "`.`site_id` = $site_id AND `etat` <> 'parkineo')";
	}

	/** Why there is no booking here, for the customer. */
	public function message(array $site): string
	{
		if (!$this->hasMoved())
			return __('The bookings of this car park are being updated. Please try again in a few minutes.', 'parking-management');
		return $this->slug !== '' ? __('This car park is now booked on parkingofficiel.fr.', 'parking-management')
			: __('This car park is no longer booked on this website. Please contact us.', 'parking-management') . self::phone($site);
	}

	/** For an order that is not paid and still counts: it moved with its car park. */
	public static function toPayOnArrival(array $site): string
	{
		return __('Your booking is valid. You will pay at the car park when you arrive.', 'parking-management') . self::phone($site);
	}

	/** For an order that lost its place because it was not paid, and is paid all the same. */
	public static function paymentToCheck(): string
	{
		return __('We have received your payment. Our team will contact you to confirm your booking.', 'parking-management');
	}

	/**
	 * Instead of the payment of an order, once its car park no longer takes its bookings here: an
	 * order that still counts is paid on arrival, one on hold is booked again.
	 *
	 * @param bool $own whether the address shows that the customer booked it
	 */
	public function unpaidNotice(array $order, int $order_id, array $site, bool $own): string
	{
		wp_enqueue_style('bootstrap', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css', array(), '5.3.3');
		if (!Order::isOnHold($order))
			return self::notice(self::toPayOnArrival($site));
		$vehicle = $own ? (new Vehicle())->details($order_id) : [];
		return self::notice($this->message($site), $this->url(!$own ? [] : [
			'depart' => "{$order['depart']} {$order['depart_heure']}",
			'retour' => "{$order['arrivee']} {$order['arrivee_heure']}",
			'type_id' => $vehicle['type_id'] ?? null,
			'parking_type' => $vehicle['parking_type'] ?? null,
			'nb_pax' => @unserialize((string)$order['nb_personne'], ['allowed_classes' => false])['aller'] ?? null,
		]));
	}

	private static function phone(array $site): string
	{
		$phone = trim((string)($site['info']['mobile'] ?? ''));
		return $phone === '' ? '' : ' ' . sprintf(__('Phone: %s', 'parking-management'), $phone);
	}

	/** The same day and hour, at the quarter before: the booking page of parkingofficiel.fr offers no other minutes. */
	public static function quarter(string $hour): string
	{
		return preg_replace_callback('/(?<=\d\d:)[0-5]\d/', fn(array $m): string => sprintf('%02d', (int)$m[0] - (int)$m[0] % 15), $hour, 1);
	}

	/**
	 * Page where the car park is booked, null as long as it hasn't moved. With the stay, which fills
	 * in its form, and the name of this website. Nothing about the customer.
	 *
	 * @param array $stay `depart` and `retour` (Y-m-d H:i), `type_id`, `parking_type` and `nb_pax`, as in the form
	 */
	public function url(array $stay = []): ?string
	{
		if (!$this->hasMoved() || $this->slug === '')
			return null;
		$address = [];
		foreach (['depart', 'retour'] as $field) {
			if (is_string($stay[$field] ?? null) && preg_match('/^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d)/', $stay[$field], $m))
				$address[$field] = "$m[1]T" . self::quarter($m[2]);
		}
		if (count($address) === 2) {
			$address['vehicule'] = SupabaseSync::vehicleCategory(VehicleType::fromSubmitted($stay['type_id'] ?? 1));
			$address['place'] = self::PLACES[(int)($stay['parking_type'] ?? 0)] ?? self::PLACES[0];
			if ((int)($stay['nb_pax'] ?? 0) > 0)
				$address['personnes'] = (int)$stay['nb_pax'];
		} else {
			$address = [];
		}
		return self::WEBSITE . rawurlencode($this->slug) . '/reservation?' . http_build_query($address + ['site' => (string)wp_parse_url(home_url(), PHP_URL_HOST)]);
	}

	/** What the booking form needs to know. */
	public function forForm(array $site, array $stay = []): array
	{
		return [
			'state' => $this->hasMoved() ? 'moved' : 'wait',
			'message' => $this->message($site),
			'url' => (string)$this->url($stay),
			'button' => __('Book on parkingofficiel.fr', 'parking-management'),
		];
	}

	/** A message, with the button that goes to parkingofficiel.fr when there is one. */
	public static function notice(string $text, ?string $url = null): string
	{
		return Html::_alert('info', esc_html($text) . ($url === null ? ''
			: '<p class="mt-3 mb-0"><a class="btn btn-primary" href="' . esc_attr($url) . '">' . esc_html__('Book on parkingofficiel.fr', 'parking-management') . '</a></p>'));
	}
}

/** An order was not written because its car park is not booked here, or not now. */
class BookingsClosed extends Exception
{
	public function __construct(public readonly MovedParking $parking)
	{
		parent::__construct('no order written, state of the car park: ' . ($parking->state ?: 'just changed'));
	}
}
