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
use ParkingManagement\ParkingManagement;
use ParkingManagement\Payment;
use ParkingManagement\PaymentID;
use ParkingManagement\Price;
use wpdb;

class Order
{
	private string $airport;
	private int $site_id;
	private array $data;
	private ?array $site;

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
		$this->data = latin1Text($_POST);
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
		if ($order_id = $this->isExists($member_id))
			return $order_id;
		$billing = implode(" ", array(ucwords($this->getData('nom')), ucwords($this->getData('prenom')))) . "\n";
		$billing .=
			implode(
				" ",
				array(
					ucwords(
						$this->getData('code_postal')
					),
					ucwords(
						$this->getData('ville')
					)
				)
			);
		$billing .= ',  ' . mb_strtoupper(self::PhoneCountry[$this->getData('pays')]['pays'], 'UTF-8');
		$start_date = substr($this->getData('depart'), 0, 10);
		$end_date = substr($this->getData('retour'), 0, 10);
		if (Booked::is($start_date, $this->site)) {
			Logger::info("order.create", "car park is full on " . DatesRange::convertDate($start_date));
			throw new Exception(__("Car park is full on ", 'parking-management') . DatesRange::convertDate($start_date));
		}
		$start = DateTime::createFromFormat('Y-m-d', $start_date);
		$end = DateTime::createFromFormat('Y-m-d', $end_date);
		$start_hour = substr($this->getData('depart'), 11, 5);
		$end_hour = substr($this->getData('retour'), 11, 5);
		if (Booked::is($start_date, $this->site) || Booked::is($end_date, $this->site)) {
			Logger::info("order.create", "car park is full");
			return 0;
		}

		$search = implode(" ",
			array(ucwords($this->getData('prenom')), ucwords($this->getData('nom')), ucwords($this->getData('email')),
				str_replace('+', '00', $this->getData('tel_port'))
			)
		);
		$referer = parse_url($_SERVER['HTTP_REFERER']);
		$referer_host = array_key_exists('host', $referer) ? $referer['host'] : NULL;
		$priceInstance = new Price($this->pm);
		$price = $priceInstance->getPrice($this->data);
		if (!isset($price['total'], $price['nb_jour'])) {
			// getPrice() returns [] (no 'total'/'nb_jour' keys) when no tariff grid
			// covers these dates - parkineo's own tbl_remplissage grid is now the only
			// source of pricing, with no plugin-side fallback to fall back to. Refuse
			// the booking instead of inserting an order with a NULL total/nb_jour.
			Logger::error("order.create", ['message' => 'no price available for this site/vehicle/parking type/dates']);
			throw new Exception(__("Pricing is currently unavailable for these dates. Please contact us.", 'parking-management'));
		}

		$payment = new Payment($this->pm);
		$payment->setSite($this->site);
		$passengers = $priceInstance->usedPassengers();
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
			'membre_id' => $member_id,
			'telephone' => $this->formatPhone($this->getData('tel_port')),
			'facturation' => $billing,
			'depart' => $start->format('Y-m-d'),
			'depart_heure' => $start_hour,
			'arrivee' => $end->format('Y-m-d'),
			'arrivee_heure' => $end_hour,
			'nb_jour' => $price['nb_jour'],
			'nb_jour_offert' => '0',
			'nb_personne' => serialize(array(
					'aller' => $passengers,
					'retour' => $passengers
				)
			),
			'destination_id' => !empty($this->getData('destination_id')) ? $this->getData('destination_id') : 0,
			'terminal' => serialize($this->getData('terminal')),
			'remarque' => '',
			'total' => $price['total'],
			// The tariff grid, not this order's price breakdown: the parkineo admin
			// recalculates edited orders from this column. Empty makes it fall back
			// to its own grid of the day instead of pricing the parking at 0.
			'grille_tarifaire' => empty($grid = $priceInstance->usedLegacyGrid()) ? '' : serialize($grid),
			'tva' => $this->site['tva'] ?? 20,
			'tva_transport' => $this->site['tva_transport'] ?? 10,
			'coupon_id' => 0,
			'recherche' => sansAccent($search),
			'status' => OrderStatus::CONFIRMED->value,
			'nb_retard' => 0,
			'ip' => $_SERVER['REMOTE_ADDR'],
			'host' => $_SERVER['HTTP_USER_AGENT'],
			'referer' => $referer_host
		);
		// Columns added by parkineo sql/03-commande-source-detail-prix.sql, only
		// written once that migration has run on this booking database.
		if (database::hasColumn($this->conn, 'tbl_commande', 'detail_prix')) {
			$order['detail_prix'] = serialize($price);
		}
		if (database::hasColumn($this->conn, 'tbl_commande', 'source')) {
			$order['source'] = wp_parse_url(home_url(), PHP_URL_HOST);
		}
		$summary = array_intersect_key($order, array_flip(['site_id', 'membre_id', 'depart', 'depart_heure', 'arrivee', 'arrivee_heure', 'nb_jour', 'total']));
		Logger::info("order.create", $summary);

		if ($this->conn->insert(
			'tbl_commande',
			$order) === false) {
			Logger::error("order.create", ['message' => Logger::reason($this->conn)] + $summary);
			if ( str_contains($this->conn->last_error, 'Duplicate entry')) {
				throw new Exception(__("Order already exist", 'parking-management'));
			}
			throw new Exception(__("order creation failed in database insertion", 'parking-management'));
		}

		$id = $this->conn->insert_id;
		if (!$id) {
			Logger::error("order.create", ['message' => 'Order id is null']);
			throw new Exception(__("fail to create order", 'parking-management'));
		}
		Logger::info("order.create", ['id' => $id]);
		OrderLink::allow($id);
		// may be useless
		$payment->setOrderId($id);
		$order['remarque'] = sansAccent("Commande Parking " . $this->airport . " / Destination : " . $this->getData('destination') . " / Reference : " . $id);
		$order['facture_id'] = $this->getBillID($id);
		if ($this->conn->update(
			'tbl_commande',
			[
				'remarque' => $order['remarque'],
				'facture_id' => $order['facture_id']
			],
			['id_commande' => $id]
		) === false)
			Logger::error("order.create", ["message" => "error during order update with remarque and facture_id", "order_id" => $id, "facture_id" => $order['facture_id'], "error" => Logger::reason($this->conn)]);

		return $id;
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
		    , `ip`, `host`, `referer` FROM `tbl_commande` WHERE `id_commande` = %d';
		$result = $this->conn->get_row($this->conn->prepare($query, [$order_id]), ARRAY_A);
		if ($result === null) {
			throw new Exception("Order not found with id: " . $order_id);
		}
		return $result;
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

	/**
	 * Records a payment, once: when its notification or its return page comes again, the order
	 * keeps its dates, its number and its payment. An order on hold is live again; one that the
	 * staff cancelled stays cancelled.
	 *
	 * @return bool whether this call recorded the payment
	 * @throws Exception
	 */
	public function update_payment(int $order_id, string $payment_date, float $amount, PaymentID $payment_id): bool
	{
		$order = $this->read($order_id);
		if ($amount <= 0 || self::isPaid($order, $payment_id)) {
			if ($amount > 0 && (int)$order['paiement_id'] !== $payment_id->value)
				Logger::error("order.update_payment", ['message' => 'online payment received for an order already paid another way, or over: check for a double payment', 'order_id' => $order_id]);
			return false;
		}
		$bill_id = $this->getBillID($order_id);
		// The state just read is part of the condition: of two simultaneous calls, only one records
		$recorded = $this->conn->query($this->conn->prepare(
			"UPDATE `tbl_commande` SET `facture_id` = %s, `paye` = %f, `date_paiement` = %s, `paiement_id` = %d, `status` = %d, `date` = %s,
				`annulation` = CASE WHEN `annulation` = %d THEN 0 ELSE `annulation` END
			WHERE `id_commande` = %d AND `status` = %d AND `paiement_id` = %d AND `date_paiement` = %s",
			[
				$bill_id, $amount, $payment_date, $payment_id->value, OrderStatus::PAID->value, $payment_date,
				self::ON_HOLD,
				$order_id, $order['status'], $order['paiement_id'], $order['date_paiement'],
			]
		));
		if ($recorded === false) {
			Logger::error("order.update_payment", ['message' => Logger::reason($this->conn), 'order_id' => $order_id]);
			throw new Exception("payment order update failed");
		}
		if ($recorded && self::isCancelled($order)) {
			Logger::error("order.update_payment", ['message' => 'payment received for a cancelled order, which stays cancelled: refund it or restore the order', 'order_id' => $order_id]);
		}
		return $recorded > 0;
	}

	/**
	 * Puts on hold an order that still waits for its payment: nothing paid, no way of paying
	 * recorded by the staff, stay not started. It shows as cancelled until it is paid.
	 *
	 * @return bool whether the order was put on hold
	 * @throws Exception
	 */
	public function hold(int $order_id): bool
	{
		$held = $this->conn->query($this->conn->prepare(
			"UPDATE `tbl_commande` SET `annulation` = %d
			WHERE `id_commande` = %d AND `annulation` = 0 AND `status` < %d AND `paye` = 0 AND `paiement_id` = 0
				AND CONCAT(`depart`, ' ', `depart_heure`) > %s",
			[self::ON_HOLD, $order_id, OrderStatus::PAID->value, date('Y-m-d H:i:s')]
		));
		if ($held === false)
			throw new Exception("order cancellation failed: " . Logger::reason($this->conn));
		return $held > 0;
	}

	/**
	 * @param int $member_id
	 * @return int
	 */
	public function isExists(int $member_id): int
	{
		try {
			$start = substr($this->getData('depart'), 0, 10);
			$start_hour = substr($this->getData('depart'), 11, 5);
			$end = substr($this->getData('retour'), 0, 10);
			$end_hour = substr($this->getData('retour'), 11, 5);

			$start_date = DateTime::createFromFormat('Y-m-d', $start);
			$end_date = DateTime::createFromFormat('Y-m-d', $end);

			if ($start_date === false || $end_date === false) {
				Logger::warning("order.isExists", ["message" => "Invalid date format ", "start" => $start, "end" => $end, "start_hour" => $start_hour, "end_hour" => $end_hour]);
				throw new InvalidArgumentException("Invalid date format provided");
			}

			if ($row = $this->conn->get_row(
				$this->conn->prepare(
					"SELECT `id_commande` FROM `tbl_commande` WHERE `membre_id` = %d AND `depart` = %s AND `depart_heure` = %s AND `arrivee` = %s AND `arrivee_heure` = %s",
					[
						$member_id,
						$start_date->format('Y-m-d'),
						$start_hour,
						$end_date->format('Y-m-d'),
						$end_hour
					]
				),
				ARRAY_A) === null) {
				return 0;
			}

			if (!empty($row['id_commande'])) {
				return (int)$row['id_commande'];
			}

			return 0;

		} catch (InvalidArgumentException|Exception $e) {
			Logger::error("order.isExists", ["message" => Logger::reason($e), "member_id" => $member_id]);
			return 0;
		}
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
