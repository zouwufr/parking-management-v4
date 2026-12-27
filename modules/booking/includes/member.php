<?php

namespace Booking;

use Exception;
use ParkingManagement\database\database;
use ParkingManagement\Logger;
use wpdb;

enum MemberStatus: int
{
	case ADMIN = 1;
	case SECRETARY = 2;
	case EMPLOYEE = 3;
	case AGENCY_PARTNER = 4;
	case AGENCY = 5;
	case CUSTOMER = 6;
}

class Member
{
	private wpdb $conn;

	private array $member;

	public function getMember(): array
	{
		return $this->member;
	}

	public function __construct()
	{
		if (!$conn = database::connect()) {
			Logger::error("member.database.connect", database::getError());
			return;
		}
		$this->conn = $conn;
	}

	public function isMemberExists($email): bool|string
	{
		try {
			$sql = "SELECT `id_membre` FROM `tbl_membre` WHERE `email` = %s";
			if (!$row = $this->conn->get_row($this->conn->prepare($sql, [latin1Text($email)]), ARRAY_A))
				return false;
			return $row["id_membre"];
		} catch (Exception $e) {
			Logger::error("member.isMemberExists", ['error' => Logger::reason($e)]);
			return false;
		}
	}

	/**
	 * The customer of the form: found by email address and brought up to date, or created.
	 *
	 * @param int $order_id order being corrected: if it is the customer's only one, the name is corrected too
	 * @throws Exception
	 */
	public function fromForm(int $order_id = 0): string
	{
		$sent = wp_unslash($_POST);
		// One request at a time for an email address: the customer of two cars booked together is created once
		$lock = database::lockName('customer|' . strtolower($sent['email']));
		$this->conn->get_var($this->conn->prepare('SELECT GET_LOCK(%s, %d)', [$lock, 10]));
		try {
			$member_id = $this->isMemberExists($sent['email']);
			if (!$member_id)
				return $this->create();
		} finally {
			$this->conn->get_var($this->conn->prepare('SELECT RELEASE_LOCK(%s)', [$lock]));
		}
		$fields = array_diff_key($sent, ['nom' => 0, 'prenom' => 0]);
		if ($order_id && $this->conn->get_col($this->conn->prepare("SELECT `id_commande` FROM `tbl_commande` WHERE `membre_id` = %d", [$member_id])) == [$order_id])
			$fields = $sent;
		$this->patch((int)$member_id, $fields);
		return $member_id;
	}

	/**
	 * Creates a new member record
	 * @return string
	 * @throws Exception
	 */
	public function create(): string
	{
		try {
			$post = latin1Text(wp_unslash(array_merge($_GET, $_POST)));

			$password = generatePassword(8);

			$this->member = [
				'status' => MemberStatus::CUSTOMER->value,
				'date' => date('Y-m-d'),
				'email' => strtolower($post['email']),
				'password' => strrev(md5($password)),
				'nom' => ucwords($post['nom']),
				'prenom' => ucwords($post['prenom']),
				'code_postal' => $post['code_postal'],
				'ville' => ucwords($post['ville']),
				'pays' => !empty($post['pays']) ? $post['pays'] : 'n/c',
				'tel_fixe' => NULL,
				'tel_port' => $post['tel_port'],
				'tva' => '',
				'url' => slug($post['prenom'] . ' ' . $post['nom'] . ' ' . $post['ville']),
				'afficher' => 1
			];

			// Validate required fields
			$requiredFields = ['email', 'nom', 'prenom', 'code_postal'];
			foreach ($requiredFields as $field) {
				if (empty($this->member[$field])) {
					Logger::error("member.create.validation", [
						'missing_field' => $field
					]);
					throw new Exception("Required field missing: $field");
				}
			}
			if ($this->conn->insert('tbl_membre', $this->member) === false ) {
				Logger::error("member.create.execute", [
					'error' => Logger::reason($this->conn)
				]);
				throw new Exception(__("Failed to create member", 'parking-management'));
			}

			$memberId = $this->conn->insert_id;

			// Log successful creation
			Logger::info("member.create.success", [
				'member_id' => $memberId
			]);

			return $memberId;

		} catch (Exception $e) {
			Logger::error("member.create.general", [
				'error' => Logger::reason($e)
			]);
			throw $e;
		}
	}

	/**
	 * @throws Exception
	 */
	public function read(int $member_id): array
	{
		$query = 'SELECT `id_membre`
     , `status`, `date`, `email`
     , `nom`, `prenom`
     , `code_postal`, `ville`, `pays`
     , `tel_fixe`, `tel_port`
		FROM `tbl_membre` WHERE id_membre = %d';
		if (!$row = $this->conn->get_row(
			$this->conn->prepare($query, [$member_id]),
			ARRAY_A
		)) {
			throw new Exception("failed to read member");
		}
		return $row;
	}

	/**
	 * Updates specific fields of a member record
	 * @param int $member_id The ID of the member to update
	 * @param array $fields Associative array of fields to update and their new values
	 * @return bool
	 */
	public function patch(int $member_id, array $fields): bool
	{
		// Define allowable fields for updating
		$allowedFields = [
			'code_postal', 'ville', 'pays',
			'tel_fixe', 'tel_port',
			'nom', 'prenom'
		];

		// Filter out any fields that aren't in the allowed list
		$updateFields = latin1Text(array_intersect_key($fields, array_flip($allowedFields)));

		if (empty($updateFields)) {
			Logger::error("member.patch", [
				"message" => "No valid fields provided for update",
				'member_id' => $member_id,
			]);
//			throw new Exception("No valid fields provided for update");
			return false;
		}

		try {
			// Format specific fields if needed
			if (isset($updateFields['email'])) {
				$updateFields['email'] = strtolower($updateFields['email']);
			}
			if (isset($updateFields['nom'])) {
				$updateFields['nom'] = ucwords($updateFields['nom']);
			}
			if (isset($updateFields['prenom'])) {
				$updateFields['prenom'] = ucwords($updateFields['prenom']);
			}
			if (isset($updateFields['ville'])) {
				$updateFields['ville'] = ucwords($updateFields['ville']);
			}

			$where = ['id_membre' => $member_id];
			$result = $this->conn->update(
				'tbl_membre',
				$updateFields,
				$where
			);


			if ($result === false) {
				Logger::error("member.patch", [
					'member_id' => $member_id,
					'error' => Logger::reason($this->conn)
				]);
				return false;
			}
			Logger::info("member.patch", ['message' => "Member updated", 'member_id' => $member_id]);
			return true;
		} catch (Exception $e) {
			Logger::error("member.patch", [
				'member_id' => $member_id,
				'error' => Logger::reason($e)
			]);
			return false;
		}
	}

}
