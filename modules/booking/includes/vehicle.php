<?php

namespace Booking;

use Exception;
use ParkingManagement\database\database;
use ParkingManagement\Logger;
use ParkingManagement\Price;
use wpdb;

class Vehicle
{

	private array $data;
	private wpdb $conn;

	public function __construct()
	{
		if (!$conn = database::connect()) {
			Logger::error("member.database.connect", database::getError());
			return;
		}
		$this->conn = $conn;
		$this->data = latin1Text(wp_unslash(array_merge($_GET, $_POST)));
	}

	/**
	 * @throws Exception
	 */
	public function create(int $order_id = 0): int
	{
		if (!$order_id)
			throw new Exception("vehicle creation failed: order_id required");
		if ($vehicule_id = $this->isExists($order_id))
			return $vehicule_id;

		$params = $this->fields('vehicule.create') + array(
			'commande_id' => $order_id
		, 'options' => serialize(array())
		, 'commentaire' => ''
		, 'status' => serialize(array(
				0 => array('encours' => '00:00', 'fait' => '00:00')
			, 1 => array('encours' => '00:00', 'fait' => '00:00')
			))
		);
		Logger::info("vehicule.create", ['order_id' => $order_id, 'type_id' => $params['type_id'], 'parking_type' => $params['parking_type'], 'tarif' => $params['tarif']]);
		if (!$this->conn->insert(
			'tbl_vehicule',
			$params
		)) {
			Logger::error("vehicule.create", ['order_id' => $order_id, 'error' => Logger::reason($this->conn)]);
			throw new Exception(esc_html__("vehicle creation failed", 'parking-management'));
		}
		return $this->conn->insert_id;
	}

	/**
	 * Gives the vehicle of an order what the form asks for now.
	 *
	 * @throws Exception
	 */
	public function correct(int $order_id): void
	{
		if ($this->conn->update('tbl_vehicule', $this->fields('vehicule.correct'), ['commande_id' => $order_id]) === false) {
			Logger::error("vehicule.correct", ['order_id' => $order_id, 'error' => Logger::reason($this->conn)]);
			throw new Exception(esc_html__("vehicle creation failed", 'parking-management'));
		}
	}

	/**
	 * Columns that come from the form.
	 *
	 * @throws Exception
	 */
	private function fields(string $step): array
	{
		$priceInstance = new Price(getParkingManagementInstance());
		$price = $priceInstance->getPrice($this->data);
		if (!isset($price['total'])) {
			// Order refuses these first.
			Logger::error($step, ['message' => 'no price available for this site/vehicle/parking type/dates']);
			throw new Exception(__("Pricing is currently unavailable for these dates. Please contact us.", 'parking-management'));
		}
		$passengers = $priceInstance->usedPassengers();
		return array(
			'type_id' => VehicleType::fromSubmitted($this->getData('type_id'))->value
		, 'parking_type' => $this->getData('parking_type')
		, 'marque' => $this->getData('marque') ?? 'Unknown'
		, 'modele' => $this->getData('modele')
		, 'immatriculation' => $this->getData('immatriculation')
		, 'nb_personne' => serialize(
				array(
					'aller' => $passengers,
					'retour' => $passengers
				)
			)
		, 'tarif' => $price['total']
		);
	}

	/** What tells the vehicle of an order from another, empty when it has none. */
	public function details(int $order_id): array
	{
		return $this->conn->get_row($this->conn->prepare(
			"SELECT `type_id`, `parking_type`, `marque`, `modele`, `immatriculation`, `nb_personne`, `tarif` FROM `tbl_vehicule` WHERE `commande_id` = %d",
			[$order_id]), ARRAY_A) ?? [];
	}

	public function isExists(int $order_id): int
	{
		if ($row = $this->conn->get_row(
			$this->conn->prepare("SELECT `id_vehicule` FROM `tbl_vehicule`
                     WHERE
                	`commande_id` = %d",
				[$order_id]
			), ARRAY_A)) {
			if ($row['id_vehicule'] != '')
				return (int)$row['id_vehicule'];
		}
		return 0;
	}

	public function read(int $order_id): array
	{
		$row = $this->conn->get_row($this->conn->prepare(
			"SELECT `id_vehicule` FROM `tbl_vehicule` WHERE `commande_id` = %d",
			[$order_id]),
			ARRAY_A
		);
		if (!$row) {
			Logger::error("vehicle.read", ['order_id' => $order_id, 'error' => Logger::reason($this->conn)]);
			return [];
		}
		return $row;

	}

	private function getData(string|null $field = null)
	{
		if (is_null($field) || !array_key_exists($field, $this->data))
			return '';
		return $this->data[$field];
	}

}
