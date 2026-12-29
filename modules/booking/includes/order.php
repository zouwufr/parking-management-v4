<?php

namespace Booking;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use ParkingManagement\Booked;
use ParkingManagement\database\database;
use ParkingManagement\DatesRange;
use ParkingManagement\Logger;
use ParkingManagement\OptionLines;
use ParkingManagement\ParkingManagement;
use ParkingManagement\PaymentID;
use ParkingManagement\Price;
use wpdb;

class Order
{
	private string $airport;
	private int $site_id;
	private array $data;
	private ?array $site;
	private ?Price $tariff = null;
	private array $price = [];

	private ParkingManagement $pm;

	private bool|wpdb $conn;
	/**
	 * `annulation` of an order waiting for its payment. Everything that reads this column only
	 * tells 0 from the rest, and the staff write 1: a payment brings back this value only.
	 */
	private const ON_HOLD = 2;

	public const PhoneCountry = array(
		1 => array('id' => 1, 'initial' => 'FR', 'pays' => 'France', 'prefix' => '0033', 'size' => 13, 'min' => '0', 'before' => '0'),
		2 => array('id' => 2, 'initial' => 'BE', 'pays' => 'Belgium', 'prefix' => '0032', 'size' => 13, 'min' => '0', 'before' => ''),
		3 => array('id' => 3, 'initial' => 'CH', 'pays' => 'Switzerland', 'prefix' => '0041', 'size' => 13, 'min' => '0', 'before' => ''),
		4 => array('id' => 4, 'initial' => 'LU', 'pays' => 'Luxembourg', 'prefix' => '00352', 'size' => 11, 'min' => 0, 'before' => ''),
		5 => array('id' => 5, 'initial' => 'MC', 'pays' => 'Monaco', 'prefix' => '00377', 'size' => 13, 'min' => 0, 'before' => ''),
		6 => array('id' => 6, 'initial' => 'DE', 'pays' => 'Germany', 'prefix' => '0049', 'size' => 14, 'min' => 0, 'before' => ''),
		7 => array('id' => 7, 'initial' => 'NL', 'pays' => 'Netherlands', 'prefix' => '0031', 'size' => 13, 'min' => 0, 'before' => '')
	);

	/**
	 * @throws Exception
	 */
	public function __construct()
	{
		$pm = getParkingManagementInstance();
		$this->pm = $pm;
		$this->conn = database::connect();
		$this->data = latin1Text(wp_unslash($_POST));
		$site_id = $this->getData('site_id');
		$this->site = !empty($site_id) ? Site::find($site_id) : Site::defaultSite();
		if (empty($this->site)) {
			throw new Exception('No site is configured.');
		}
		$this->airport = $this->site['airport'];
		$this->site_id = self::resolveLegacySiteID($this->site)->value;
		date_default_timezone_set('Europe/Paris');
	}

	/**
	 * @throws Exception
	 */
	public function create(string $member_id): int
	{
		if (!$member_id)
			throw new Exception("order creation failed");
		$this->refuseWhenFull();
		$referer = parse_url($_SERVER['HTTP_REFERER']);
		$referer_host = array_key_exists('host', $referer) ? $referer['host'] : NULL;
		$order = array(
			'resauuid' => uniqid(),
			'site_id' => $this->site_id,
			// Must match site_id: in the legacy grid these are the same identity
			// (Airport::value, see resolveLegacySiteID() below) - $this->site['id']
			// (this plugin's own site config key) is a different value space and
			// does not belong here. Site::findByLegacySiteId() is how notification/
			// payment flows recover the plugin site from this column afterwards.
			'parking_id' => $this->site_id,
			'date' => date('Y-m-d H:i:s'),
			'nb_jour_offert' => '0',
			'remarque' => '',
			'tva' => $this->site['tva'] ?? 20,
			'tva_transport' => $this->site['tva_transport'] ?? 10,
			'coupon_id' => 0,
			'status' => OrderStatus::CONFIRMED->value,
			'nb_retard' => 0,
			'ip' => $_SERVER['REMOTE_ADDR'],
			'host' => $_SERVER['HTTP_USER_AGENT'],
			'referer' => $referer_host
		) + $this->fields($member_id);
		if (database::hasColumn($this->conn, 'tbl_commande', 'source')) {
			$order['source'] = wp_parse_url(home_url(), PHP_URL_HOST);
		}
		$summary = $this->summary($order);
		Logger::info("order.create", $summary);

		$parking = $this->openParking();
		$inserted = $this->withFreeSecond($order, fn(array $order) => $parking->table ? $this->insertIfOpen($order) : $this->conn->insert('tbl_commande', $order));
		if ($inserted === false) {
			Logger::error("order.create", ['message' => Logger::reason($this->conn)] + $summary);
			if ( str_contains($this->conn->last_error, 'Duplicate entry')) {
				throw new Exception(__("Order already exist", 'parking-management'));
			}
			throw new Exception(__("order creation failed in database insertion", 'parking-management'));
		}

		if ($inserted === 0) {
			// The car park closed between the two
			$this->openParking();
			throw new Exception(__("fail to create order", 'parking-management'));
		}

		$id = $this->conn->insert_id;
		if (!$id) {
			Logger::error("order.create", ['message' => 'Order id is null']);
			throw new Exception(__("fail to create order", 'parking-management'));
		}
		Logger::info("order.create", ['id' => $id]);
		OrderLink::allow($id);
		$bill_id = $this->getBillID($id);
		if ($this->conn->update('tbl_commande', ['remarque' => $this->remark($id), 'facture_id' => $bill_id], ['id_commande' => $id]) === false)
			Logger::error("order.create", ["message" => "error during order update with remarque and facture_id", "order_id" => $id, "facture_id" => $bill_id, "error" => Logger::reason($this->conn)]);

		return $id;
	}

	/**
	 * Read just before an order is written.
	 *
	 * @throws BookingsClosed when the car park no longer takes its bookings here
	 */
	private function openParking(): MovedParking
	{
		$parking = MovedParking::of($this->site_id, $this->conn);
		return $parking->isOpen() ? $parking : throw new BookingsClosed($parking);
	}

	/**
	 * The query of wpdb::insert(), with its checks of the values, on condition that the car park
	 * still takes its bookings here when the row is written.
	 *
	 * @return int|false 0 when it doesn't
	 */
	private function insertIfOpen(array $order): int|false
	{
		$condition = function (string $sql): string {
			// The names of the columns come first: this is never inside a value
			$values = str_starts_with($sql, 'INSERT INTO `tbl_commande` (') ? strpos($sql, ') VALUES (') : false;
			return $values === false ? $sql
				: substr($sql, 0, $values) . ') SELECT ' . substr($sql, $values + 10, -1) . ' FROM DUAL WHERE ' . MovedParking::open((string)$this->site_id);
		};
		add_filter('query', $condition);
		try {
			return $this->conn->insert('tbl_commande', $order);
		} finally {
			remove_filter('query', $condition);
		}
	}

	/**
	 * Gives an order that still waits for its payment what the form asks for now, with its price
	 * worked out again. It keeps its number, and is live again if it was on hold.
	 *
	 * @return bool false when it no longer waits: nothing is then changed
	 * @throws Exception
	 */
	public function correct(int $order_id, string $member_id): bool
	{
		$order = ['remarque' => $this->remark($order_id)] + $this->fields($member_id);
		$summary = $this->summary($order);
		Logger::info("order.correct", ['order_id' => $order_id] + $summary);
		return $this->change($order_id, $order);
	}

	/**
	 * Goes on with an order as it is, live again if it was on hold.
	 *
	 * @return bool false when it no longer waits for its payment: nothing is then changed
	 * @throws Exception
	 */
	public function resume(int $order_id): bool
	{
		return $this->change($order_id, []);
	}

	/**
	 * Refuses what the form asks for when the car park is full or has no price, before anything
	 * is changed. An order that is live has its place already, on the same days.
	 *
	 * @throws Exception
	 */
	public function check(int $order_id): void
	{
		$order = $this->read($order_id);
		if ((int)$order['annulation'] !== 0 || [$order['depart'], $order['arrivee']] !== [substr($this->getData('depart'), 0, 10), substr($this->getData('retour'), 0, 10)])
			$this->refuseWhenFull();
		$this->total();
	}

	/**
	 * Price of what the form asks for.
	 *
	 * @throws Exception
	 */
	public function total(): float
	{
		if ($this->tariff === null) {
			$this->tariff = new Price($this->pm);
			$this->price = $this->tariff->getPrice($this->data);
		}
		if (!isset($this->price['total'], $this->price['nb_jour'])) {
			// getPrice() returns [] (no 'total'/'nb_jour' keys) when no tariff grid
			// covers these dates - parkineo's own tbl_remplissage grid is now the only
			// source of pricing, with no plugin-side fallback to fall back to. Refuse
			// the booking instead of inserting an order with a NULL total/nb_jour.
			Logger::error("order.create", ['message' => 'no price available for this site/vehicle/parking type/dates']);
			throw new Exception(__("Pricing is currently unavailable for these dates. Please contact us.", 'parking-management'));
		}
		return round((float)$this->price['total'], 2);
	}

	/**
	 * Columns that come from the form.
	 *
	 * @throws Exception
	 */
	private function fields(string $member_id): array
	{
		$this->total();
		$billing = implode(" ", array(ucwords($this->getData('nom')), ucwords($this->getData('prenom')))) . "\n";
		$billing .= implode(" ", array(ucwords($this->getData('code_postal')), ucwords($this->getData('ville'))));
		$billing .= ',  ' . mb_strtoupper(self::PhoneCountry[$this->getData('pays')]['pays'], 'UTF-8');
		$search = implode(" ",
			array(ucwords($this->getData('prenom')), ucwords($this->getData('nom')), ucwords($this->getData('email')),
				str_replace('+', '00', $this->getData('tel_port'))
			)
		);
		$passengers = $this->tariff->usedPassengers();
		$fields = array(
			'membre_id' => $member_id,
			'telephone' => $this->formatPhone($this->getData('tel_port')),
			'facturation' => $billing,
			'depart' => DateTime::createFromFormat('Y-m-d', substr($this->getData('depart'), 0, 10))->format('Y-m-d'),
			'depart_heure' => substr($this->getData('depart'), 11, 5),
			'arrivee' => DateTime::createFromFormat('Y-m-d', substr($this->getData('retour'), 0, 10))->format('Y-m-d'),
			'arrivee_heure' => substr($this->getData('retour'), 11, 5),
			'nb_jour' => $this->price['nb_jour'],
			'nb_personne' => serialize(array(
					'aller' => $passengers,
					'retour' => $passengers
				)
			),
			'destination_id' => !empty($this->getData('destination_id')) ? $this->getData('destination_id') : 0,
			'terminal' => serialize($this->getData('terminal')),
			'total' => $this->price['total'],
			// The tariff grid, not this order's price breakdown: the parkineo admin
			// recalculates edited orders from this column. Empty makes it fall back
			// to its own grid of the day instead of pricing the parking at 0.
			'grille_tarifaire' => empty($grid = $this->tariff->usedLegacyGrid()) ? '' : serialize($grid),
			'recherche' => sansAccent($search),
		);
		// Column added by parkineo sql/03-commande-source-detail-prix.sql, only
		// written once that migration has run on this booking database.
		if (database::hasColumn($this->conn, 'tbl_commande', 'detail_prix')) {
			$fields['detail_prix'] = serialize($this->price);
		}
		// Same, by parkineo sql/02-commande-options.sql
		if (database::hasColumn($this->conn, 'tbl_commande', 'options')) {
			$options = OptionLines::of($this->price);
			$fields['options'] = $options === null ? null : serialize($options);
			$fields['assurance_annulation'] = (int)in_array('cancellation_insurance', array_column($options ?? [], 'code'), true);
		}
		return $fields;
	}

	private function remark(int $order_id): string
	{
		return sansAccent("Commande Parking " . $this->airport . " / Destination : " . $this->getData('destination') . " / Reference : " . $order_id);
	}

	/** What the log says of an order. */
	private function summary(array $order): array
	{
		return array_intersect_key($order, array_flip(['site_id', 'membre_id', 'depart', 'depart_heure', 'arrivee', 'arrivee_heure', 'nb_jour', 'total']));
	}

	/**
	 * @throws Exception
	 */
	private function refuseWhenFull(): void
	{
		foreach (['depart', 'retour'] as $field) {
			$day = substr($this->getData($field), 0, 10);
			if (Booked::is($day, $this->site)) {
				Logger::info("order.create", "car park is full on " . DatesRange::convertDate($day));
				throw new Exception(__("Car park is full on ", 'parking-management') . DatesRange::convertDate($day));
			}
		}
	}

	/**
	 * Writes an order. The table refuses two orders of a customer with the same hours (two cars, or
	 * one cancelled): the return then gets a second more, which no page shows.
	 */
	private function withFreeSecond(array $order, callable $write): int|false
	{
		$hour = $order['arrivee_heure'] ?? '';
		for ($second = 1; ($written = $write($order)) === false && $hour !== '' && $second < 60 && str_contains($this->conn->last_error, 'Duplicate entry'); $second++)
			$order['arrivee_heure'] = sprintf('%s:%02d', $hour, $second);
		return $written;
	}

	/**
	 * Changes an order as long as it waits for its payment, which is part of the condition: a
	 * payment or a change by the staff at this moment is never undone.
	 *
	 * @throws Exception
	 */
	private function change(int $order_id, array $order): bool
	{
		$parking = $this->openParking();
		$changed = $this->withFreeSecond(['annulation' => 0] + $order, fn(array $order) => $this->conn->query($this->conn->prepare(
			"UPDATE `tbl_commande` SET " . implode(', ', array_map(static fn(string $column): string => "`$column` = " . ($order[$column] === null ? 'NULL' : '%s'), array_keys($order))) . "
			WHERE `id_commande` = %d AND `annulation` IN (0, %d) AND `status` < %d AND `paye` = 0 AND `paiement_id` = 0
				AND CONCAT(`depart`, ' ', `depart_heure`) > %s" . ($parking->table ? ' AND ' . MovedParking::open('`tbl_commande`.`site_id`') : ''),
			[...array_values(array_filter($order, static fn(mixed $value): bool => $value !== null)), $order_id, self::ON_HOLD, OrderStatus::PAID->value, date('Y-m-d H:i:s')]
		)));
		if ($changed === false) {
			Logger::error("order.change", ['message' => Logger::reason($this->conn), 'order_id' => $order_id]);
			throw new Exception(__("order creation failed in database insertion", 'parking-management'));
		}
		if ($changed > 0)
			return true;
		// 0 also when the order already held these values
		$this->openParking();
		return self::isWaiting($this->read($order_id));
	}

	/**
	 * @throws Exception
	 */
	public function read(int $order_id): array
	{
		$query = 'SELECT `resauuid`, `site_id`, `parking_id`,  `date`, `membre_id`
		    , `telephone`, `facture_id`, `facturation`, `depart`, `depart_heure`, `arrivee`
		    , `arrivee_heure`, `nb_jour`, `nb_jour_offert`, `nb_personne`
		    , `destination_id`, `terminal`, `remarque`, `total`, `paye`, `date_paiement`, `paiement_id`
		    , `grille_tarifaire`, `tva`
		    , `tva_transport`, `coupon_id`, `recherche`, `status`, `annulation`
		    , `nb_retard`
		    , `ip`, `host`, `referer`' . (database::hasColumn($this->conn, 'tbl_commande', 'options') ? ', `options`, `assurance_annulation`' : '') . '
		    FROM `tbl_commande` WHERE `id_commande` = %d';
		$result = $this->conn->get_row($this->conn->prepare($query, [$order_id]), ARRAY_A);
		if ($result === null) {
			$error = database::failure($this->conn);
			throw new Exception($error === null ? "Order not found with id: $order_id" : "Order $order_id could not be read: MySQL error $error");
		}
		return $result;
	}

	/** Same as read(), null when the order no longer exists. */
	public function find(int $order_id): ?array
	{
		try {
			return $this->read($order_id);
		} catch (Exception) {
			return null;
		}
	}

	/**
	 * Checksum of an order and its vehicle as they are now, to know later whether somebody else
	 * changed them. Not of `annulation`, which the pages of the payment change, nor of the options
	 * of an order that has none written: 5.8.1 didn't read them.
	 *
	 * @throws Exception
	 */
	public function written(int $order_id): string
	{
		$order = array_diff_key($this->read($order_id), ['annulation' => 0]);
		if (!isset($order['options']))
			unset($order['options'], $order['assurance_annulation']);
		return hash_hmac('sha256', serialize([$order, (new Vehicle())->details($order_id)]), wp_salt());
	}

	/** Live orders of a customer in this car park with the hours of the form. */
	public function withSameHours(int $member_id): array
	{
		$end_hour = substr($this->getData('retour'), 11, 5);
		return $this->conn->get_col($this->conn->prepare(
			"SELECT `id_commande` FROM `tbl_commande` WHERE `membre_id` = %d AND `depart` = %s AND `depart_heure` = %s AND `arrivee` = %s
				AND `arrivee_heure` BETWEEN %s AND %s AND `site_id` = %d AND `annulation` = 0 ORDER BY `id_commande` DESC",
			[$member_id, substr($this->getData('depart'), 0, 10), substr($this->getData('depart'), 11, 5), substr($this->getData('retour'), 0, 10), $end_hour, "$end_hour:59", $this->site_id]
		));
	}

	/** Not paid at all, no way of paying recorded by the staff, stay not begun, not cancelled by the staff. */
	public static function isWaiting(array $order): bool
	{
		return !self::isCancelled($order) && (int)$order['status'] < OrderStatus::PAID->value && (float)$order['paye'] == 0 && (int)$order['paiement_id'] === 0
			&& "{$order['depart']} {$order['depart_heure']}" > date('Y-m-d H:i:s');
	}

	/** Same rule as parkineo's own Stripe page: paid or over, whatever part of the total was paid on site before. */
	public static function isPaid(array $order, PaymentID $payment_id): bool
	{
		return (int)$order['status'] >= OrderStatus::PAID->value
			|| ((float)$order['paye'] > 0
				&& ((int)$order['paiement_id'] === $payment_id->value || (float)$order['paye'] >= (float)$order['total']));
	}

	/** Cancelled for good, by the staff: not merely waiting for its payment, see hold(). */
	public static function isCancelled(array $order): bool
	{
		return !in_array((int)$order['annulation'], [0, self::ON_HOLD], true);
	}

	/** Waits for its payment, or lost its place before it was paid: shown as cancelled. */
	public static function isOnHold(array $order): bool
	{
		return (int)$order['annulation'] === self::ON_HOLD;
	}

	/**
	 * Records a payment, once: when its notification or its return page comes again, the order
	 * keeps its dates, its number and its payment. An order on hold is live again; one that the
	 * staff cancelled stays cancelled.
	 *
	 * When its car park has moved, the payment also goes to the new back office. The date of the
	 * order stays, and an order on hold too: its place is gone, the staff decide there.
	 *
	 * @param string $key number of the payment at its provider
	 * @param callable|null $paid_at gives the date of the payment when $payment_date is not exact
	 * @return bool whether this call recorded the payment
	 * @throws Exception
	 */
	public function update_payment(int $order_id, string $payment_date, float $amount, PaymentID $payment_id, string $key, ?callable $paid_at = null): bool
	{
		$order = $this->read($order_id);
		$parking = MovedParking::of((int)$order['site_id'], $this->conn);
		if ($amount > 0 && !$parking->isOpen()) {
			$payment_date = $paid_at === null ? $payment_date : $paid_at();
			// Already paid: the same payment again, unless it was made after the order moved
			if (!self::isPaid($order, $payment_id) || ($parking->isBlocked() && $payment_date >= $parking->since))
				LatePayment::keep($this->conn, $parking, $order_id, $order, $key, $amount, $payment_date, $payment_id);
			if (!$parking->isBlocked())
				Logger::error("order.update_payment", ['message' => 'payment received while the state of its car park could not be read: if it has moved, check that the new back office has it', 'order_id' => $order_id]);
		}
		if ($amount <= 0 || self::isPaid($order, $payment_id)) {
			if ($amount > 0 && (int)$order['paiement_id'] !== $payment_id->value)
				Logger::error("order.update_payment", ['message' => 'online payment received for an order already paid another way, or over: check for a double payment', 'order_id' => $order_id]);
			return false;
		}
		$bill_id = $this->getBillID($order_id);
		$lost_place = in_array($parking->state, ['deplace', 'retour'], true);
		// The state just read is part of the condition: of two simultaneous calls, only one records
		$recorded = $this->conn->query($this->conn->prepare(
			"UPDATE `tbl_commande` SET `facture_id` = %s, `paye` = %f, `date_paiement` = %s, `paiement_id` = %d, `status` = %d, `date` = %s,
				`annulation` = CASE WHEN `annulation` = %d THEN %d ELSE `annulation` END
			WHERE `id_commande` = %d AND `status` = %d AND `paiement_id` = %d AND `date_paiement` = %s",
			[
				$bill_id, $amount, $payment_date, $payment_id->value, OrderStatus::PAID->value, $parking->isBlocked() ? $order['date'] : $payment_date,
				self::ON_HOLD, $lost_place ? self::ON_HOLD : 0,
				$order_id, $order['status'], $order['paiement_id'], $order['date_paiement'],
			]
		));
		if ($recorded === false) {
			Logger::error("order.update_payment", ['message' => Logger::reason($this->conn), 'order_id' => $order_id]);
			throw new Exception("payment order update failed");
		}
		if ($recorded && round($amount - (float)$order['total'], 2) !== 0.0) {
			Logger::error("order.update_payment", ['message' => 'the amount paid is not the total of the order: check it', 'order_id' => $order_id, 'paid' => $amount, 'total' => $order['total']]);
		}
		if ($recorded && self::isCancelled($order)) {
			Logger::error("order.update_payment", ['message' => 'payment received for a cancelled order, which stays cancelled: refund it or restore the order', 'order_id' => $order_id]);
		}
		if ($recorded && $lost_place && self::isOnHold($order)) {
			Logger::error("order.update_payment", ['message' => 'payment received for an order without a place in a car park that has moved: confirm it or refund it in the new back office', 'order_id' => $order_id]);
		}
		return $recorded > 0;
	}

	/**
	 * Puts on hold an order that still waits for its payment: nothing paid, no way of paying
	 * recorded by the staff, stay not started. It shows as cancelled until it is paid.
	 *
	 * @param MovedParking $parking state of its car park, which must be open
	 * @return bool whether the order was put on hold
	 * @throws Exception
	 */
	public function hold(int $order_id, MovedParking $parking): bool
	{
		$held = $this->conn->query($this->conn->prepare(
			"UPDATE `tbl_commande` SET `annulation` = %d
			WHERE `id_commande` = %d AND `annulation` = 0 AND `status` < %d AND `paye` = 0 AND `paiement_id` = 0
				AND CONCAT(`depart`, ' ', `depart_heure`) > %s" . ($parking->table ? ' AND ' . MovedParking::open('`tbl_commande`.`site_id`') : ''),
			[self::ON_HOLD, $order_id, OrderStatus::PAID->value, date('Y-m-d H:i:s')]
		));
		if ($held === false)
			throw new Exception("order cancellation failed: " . Logger::reason($this->conn));
		return $held > 0;
	}

	private function getData($field = null)
	{
		if (is_null($field) || !array_key_exists($field, $this->data))
			return '';
		return $this->data[$field];
	}

	private function getBillID(int $id)
	{

		if ($row = $this->conn->get_row(
			$this->conn->prepare(
				"SELECT `facture_id` FROM `tbl_commande` WHERE `id_commande` = %d",
				[$id]
			), ARRAY_A)) {
			if ($row['facture_id'] != '' && $row['facture_id'] != 'NUL000000000')
				return $row['facture_id'];
		}

		$site = self::getIATAbyAirport(self::getSiteID(strtolower($this->airport)));
		$aita = $site->name;

		return $this->nextBillNumber($aita) ?? $aita . str_pad((string)$id, 9, '0', STR_PAD_LEFT);
	}

	/**
	 * Next number of the daily series shared by parkineo.com and all the WordPress sites:
	 * airport + day in Paris + 3 digits (ORY20261226001). Same rules as parkineo's
	 * nouveauNumeroFacture(), which uses the same table (sql/07-compteur-factures.sql).
	 * The counter only goes up, so the number of a deleted order is never given again, and
	 * one statement both takes the number and remembers it for this connection, so two
	 * simultaneous bookings can't get the same. The first number of the day, on whichever
	 * site, creates the row, from the highest number already given that day.
	 *
	 * Null when the counter can't be used (no table, or 999 numbers given: facture_id holds
	 * 14 characters): the booking goes on with its order id, which is unique too.
	 */
	private function nextBillNumber(string $iata): ?string
	{
		$day = (new DateTimeImmutable('@' . time()))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Ymd');
		$prefix = $iata . $day;
		$next = $this->conn->prepare(
			"UPDATE `tbl_compteur_facture` SET `dernier` = LAST_INSERT_ID(`dernier` + 1) WHERE `prefixe` = %s",
			[$prefix]
		);
		$updated = $this->conn->query($next);
		if ($updated === 0) {
			$this->conn->query($this->conn->prepare(
				"INSERT IGNORE INTO `tbl_compteur_facture` (`prefixe`, `dernier`)
				SELECT %s, COALESCE(MAX(CAST(SUBSTR(`facture_id`, 12) AS UNSIGNED)), 0)
				  FROM `tbl_commande` WHERE LEFT(`facture_id`, 11) = %s AND `facture_id` REGEXP '^[A-Z]{3}[0-9]{11}$'",
				[$prefix, $prefix]
			));
			$updated = $this->conn->query($next);
		}
		$number = $updated === 1 ? (int)$this->conn->get_var("SELECT LAST_INSERT_ID()") : 0;
		if ($number > 0 && $number <= 999) {
			return $prefix . str_pad((string)$number, 3, '0', STR_PAD_LEFT);
		}
		Logger::error("order.nextBillNumber", ['message' => "no usable counter for $prefix in tbl_compteur_facture, using the order id", 'error' => Logger::reason($this->conn)]);
		return null;
	}

	public static function nbRealDay($start, $end): int
	{
		$start = DateTime::createFromFormat('Y-m-d', $start);
		$end = DateTime::createFromFormat('Y-m-d', $end);
		$interval = $start->diff($end);
		return ($interval->days + 1);

	}

	private function formatPhone(string $phone): string|null
	{
		return !empty($phone) ? str_replace('+', '00', str_replace('+330', '+33', $phone)) : NULL;
	}

	public static function getSiteID(string $terminal): Airport
	{
		return match (strtolower($terminal)) {
			"roissy" => Airport::ROISSY,
			"orly2" => Airport::ORLY2,
			"orly3" => Airport::ORLY3,
			"orly4" => Airport::ORLY4,
			default => Airport::ORLY,
		};
	}

	/**
	 * Resolves which legacy parking identity (tbl_remplissage/tbl_commande's parking_id,
	 * Airport::value here) this site's data actually lives under - used anywhere the legacy
	 * database is queried or written on this site's behalf (lot availability, Load-from-DB,
	 * the site_id recorded on a real booking). Not the same question as "which airport" -
	 * a site's `airport` field only ever holds 'orly'/'roissy' (see Terminal::airportOptions(),
	 * which deliberately excludes ORLY2/ORLY3/ORLY4), since multiple distinct legal parking
	 * businesses can share one physical airport (e.g. Orly also hosts "CoverPark").
	 * Falls back to the airport-based default for sites saved before this field existed.
	 */
	public static function resolveLegacySiteID(array $site): Airport
	{
		$explicit = $site['legacy_site_id'] ?? '';
		if ($explicit !== '' && is_numeric($explicit)) {
			try {
				return Airport::fromInt((int)$explicit);
			} catch (InvalidArgumentException) {
				// unknown id - fall through to the airport-based default below
			}
		}
		return self::getSiteID($site['airport'] ?? 'orly');
	}

	public static function getIATAbyAirport(Airport $airport): IATA
	{
		return match ($airport) {
			Airport::ROISSY => IATA::CDG,
			default => IATA::ORY
		};
	}
}
