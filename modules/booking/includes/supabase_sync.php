<?php

namespace Booking;

use Exception;
use ParkingManagement\database\database;
use ParkingManagement\Logger;
use Throwable;

/**
 * Mirrors a just-created reservation into the shared booking-api Supabase project,
 * in addition to (never instead of) the legacy MySQL write, which stays the source
 * of truth. Best-effort: any failure here (missing config, unprovisioned site,
 * network error, Supabase-side validation error) is logged and swallowed - it must
 * never affect the customer's booking. Call this only after Order::create() and
 * Vehicle::create() have both already succeeded.
 */
class SupabaseSync
{
	/**
	 * With a website key, the order is sent once the browser has its answer: the customer
	 * doesn't wait for Supabase. The key itself never goes to the logs.
	 */
	public static function pushOrder(int $order_id, array $site): void
	{
		$website_key = self::websiteKey();
		if ($website_key === '') {
			self::tryPush($order_id, $site, '');
			return;
		}
		register_shutdown_function(static function () use ($order_id, $site, $website_key): void {
			self::finishResponse();
			self::tryPush($order_id, $site, $website_key);
		});
	}

	private static function websiteKey(): string
	{
		return trim((string)(getParkingManagementInstance()->prop('supabase')['website_key'] ?? ''));
	}

	/** Gives the browser its whole answer now, whatever this request still has to do. */
	private static function finishResponse(): void
	{
		ignore_user_abort(true);
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
			return;
		}
		// Apache: a redirection, which has no content, is complete once its length is known.
		if (!headers_sent() && !ob_get_length()) {
			if (function_exists('apache_setenv')) {
				apache_setenv('no-gzip', '1');
			}
			header('Content-Length: 0');
			header('Connection: close');
		}
		while (ob_get_level() > 0 && @ob_end_flush()) ;
		flush();
	}

	private static function tryPush(int $order_id, array $site, string $website_key): void
	{
		try {
			self::push($order_id, $site, $website_key);
		} catch (Throwable $e) {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'error' => $e->getMessage()]);
		}
	}

	private static function push(int $order_id, array $site, string $website_key): void
	{
		$supabase_site_id = trim((string)($site['supabase_site_id'] ?? ''));
		if ($supabase_site_id === '') {
			Logger::info('supabase_sync.push', ['order_id' => $order_id, 'message' => 'site has no supabase_site_id configured, skipping']);
			return;
		}

		$config = getParkingManagementInstance()->prop('supabase');
		$url = trim((string)($config['url'] ?? ''));
		$key = trim((string)($config['key'] ?? ''));
		if ($url === '' || $key === '') {
			Logger::info('supabase_sync.push', ['order_id' => $order_id, 'message' => 'Supabase is not configured, skipping']);
			return;
		}

		$order = (new Order())->read($order_id);
		$vehicle = self::readVehicle($order_id);
		if (empty($vehicle)) {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'message' => 'no tbl_vehicule row for this order']);
			return;
		}
		$member = (new Member())->read((int)($order['membre_id'] ?? 0));

		$client = new SupabaseClient($url, $key);

		$reference_code = (string)($order['facture_id'] ?? ('PKMGMT-' . $order_id));

		$customer = [
			'first_name' => ucwords(self::repairText($member['prenom'] ?? '')),
			'last_name' => ucwords(self::repairText($member['nom'] ?? '')),
			'email' => strtolower((string)($member['email'] ?? '')),
			'phone' => (string)($member['tel_port'] ?? ''),
			'postal_code' => (string)($member['code_postal'] ?? ''),
		];
		$customer_id = $website_key === '' ? self::customerId($client, $customer, $order_id) : null;
		if ($website_key === '' && $customer_id === null) {
			return;
		}

		$parking_type = (int)($vehicle['parking_type'] ?? 0);
		$slot_type_id = self::slotTypeId($client, $supabase_site_id, $parking_type);
		if (empty($slot_type_id)) {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'message' => "no slot_type provisioned for site {$supabase_site_id} / parking type {$parking_type}"]);
			return;
		}

		$type_id = VehicleType::fromSubmitted($vehicle['type_id'] ?? null);
		$vehicle_category = self::vehicleCategory($type_id);

		$airport = Terminal::fromKey($site['airport'] ?? 'orly');
		$destination_airport = IATA::fromAirPort($airport)->name;

		$terminal = self::safeUnserialize((string)($order['terminal'] ?? ''));
		$terminal_options = Terminal::forAirport($airport);
		$departure_terminal = self::terminalLabel($terminal_options, $terminal['depart'] ?? null);
		$return_terminal = self::terminalLabel($terminal_options, $terminal['arrivee'] ?? null);

		$passengers = self::safeUnserialize((string)($order['nb_personne'] ?? ''));
		$passenger_count = max(1, (int)($passengers['aller'] ?? 1));

		$tz = new \DateTimeZone('Europe/Paris');
		// depart/arrivee are DATE columns (Y-m-d) and depart_heure/arrivee_heure are TIME
		// columns, which MySQL always round-trips as H:i:s regardless of what was inserted.
		$departure_at = \DateTime::createFromFormat('Y-m-d H:i:s', trim(($order['depart'] ?? '') . ' ' . ($order['depart_heure'] ?? '00:00:00')), $tz);
		$return_at = \DateTime::createFromFormat('Y-m-d H:i:s', trim(($order['arrivee'] ?? '') . ' ' . ($order['arrivee_heure'] ?? '00:00:00')), $tz);
		if (!$departure_at || !$return_at) {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'message' => 'could not parse departure/return dates', 'order' => $order]);
			return;
		}

		$status = match ((int)($order['status'] ?? 0)) {
			OrderStatus::PENDING->value => 'pending',
			OrderStatus::PAID->value, OrderStatus::CONFIRMED->value => 'confirmed',
			OrderStatus::COMPLETED->value => 'checked_out',
			default => 'pending',
		};

		// create_booking is SECURITY DEFINER: the anon/publishable key cannot insert into
		// bookings or booking_options directly (RLS requires a company member). It also
		// prices the booking from Supabase's own slot_type_prices grid, so no price is sent.
		$payload = [
			'reference_code' => $reference_code,
			'site_id' => $supabase_site_id,
			'slot_type_id' => $slot_type_id,
			'customer_id' => $customer_id,
			'vehicle_category' => $vehicle_category,
			'license_plate' => self::repairText($vehicle['immatriculation'] ?? ''),
			'destination_airport' => $destination_airport,
			'passenger_count' => $passenger_count,
			'departure_at' => $departure_at->format(DATE_ATOM),
			'return_at' => $return_at->format(DATE_ATOM),
			'departure_terminal' => $departure_terminal,
			'return_terminal' => $return_terminal,
			'currency' => 'EUR',
			'status' => $status,
		];

		if ($parking_type === 2) {
			$valet_option_id = self::valetOptionId($client, $supabase_site_id, $order_id);
			if ($valet_option_id !== null) {
				$payload['options'] = [['site_option_id' => $valet_option_id, 'quantity' => 1]];
			}
		}

		if ($website_key !== '') {
			if (self::sendWithKey($client, $website_key, $order_id, $payload, $customer)) {
				return;
			}
			$payload['customer_id'] = self::customerId($client, $customer, $order_id);
			if ($payload['customer_id'] === null) {
				return;
			}
		}

		try {
			$booking_id = $client->rpc('create_booking', ['payload' => $payload]);
		} catch (Exception $e) {
			// bookings.reference_code is unique: a retry of an already-mirrored order lands here.
			if ($e->getCode() === 409) {
				Logger::info('supabase_sync.push', ['order_id' => $order_id, 'reference_code' => $reference_code, 'message' => 'already mirrored, skipping']);
				return;
			}
			throw $e;
		}

		if (!is_string($booking_id) || $booking_id === '') {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'message' => 'create_booking returned no id', 'response' => $booking_id]);
			return;
		}

		Logger::info('supabase_sync.push', ['order_id' => $order_id, 'supabase_booking_id' => $booking_id, 'message' => 'mirrored to Supabase']);
	}

	private static function customerId(SupabaseClient $client, array $customer, int $order_id): ?string
	{
		$answer = $client->rpc('get_or_create_customer', array_combine(
			array_map(static fn(string $field): string => "p_$field", array_keys($customer)), $customer));
		if (empty($answer['id'])) {
			Logger::error('supabase_sync.push', ['order_id' => $order_id, 'message' => 'get_or_create_customer returned no id', 'response' => $answer]);
			return null;
		}
		return (string)$answer['id'];
	}

	/**
	 * Sends the order and its customer in one call. Sending the same order again changes nothing.
	 * False when the key is the problem and not the order: it is then sent without the key.
	 */
	private static function sendWithKey(SupabaseClient $client, string $website_key, int $order_id, array $payload, array $customer): bool
	{
		unset($payload['customer_id']);
		try {
			$answer = $client->rpc('create_website_booking', ['p_key' => $website_key,
				'p_order' => $payload + ['parkineo_order_id' => $order_id, 'customer' => $customer]]);
		} catch (Exception $e) {
			if ($e->getCode() !== 404) {
				throw $e;
			}
			$answer = ['code' => 'keys_not_available'];
		}
		$log = ['order_id' => $order_id, 'reference_code' => $payload['reference_code']];
		if (($answer['result'] ?? '') === 'saved') {
			Logger::info('supabase_sync.push', $log + ['saved_as' => $answer['saved_as'] ?? '', 'message' => 'mirrored to Supabase with the website key']);
			return true;
		}
		$code = (string)($answer['code'] ?? '');
		Logger::error('supabase_sync.push', $log + ['message' => 'refused with the website key', 'code' => $code, 'detail' => $answer['detail'] ?? '']);
		return !in_array($code, ['invalid_key', 'site_not_allowed', 'keys_not_available'], true);
	}

	/**
	 * What Supabase says of the website key, for the settings page. Creates nothing there.
	 *
	 * @return array{status: string, hint: string, allowed: string[], missing: string[]}|null null without a key.
	 *         status: accepted, refused or unknown (no answer). missing: this website's car parks that the key can't sell.
	 */
	public static function checkKey(): ?array
	{
		$website_key = self::websiteKey();
		if ($website_key === '') {
			return null;
		}
		$pm = getParkingManagementInstance();
		$check = ['status' => 'unknown', 'hint' => substr($website_key, -4), 'allowed' => [], 'missing' => []];
		try {
			$config = $pm->prop('supabase');
			$answer = (new SupabaseClient(trim((string)$config['url']), trim((string)$config['key']), 3))->rpc('check_website_key', ['p_key' => $website_key]);
		} catch (Throwable $e) {
			Logger::error('supabase_sync.checkKey', $e->getMessage());
			return $check;
		}
		if (($answer['result'] ?? '') !== 'accepted') {
			return ['status' => 'refused'] + $check;
		}
		$allowed = array_column($answer['sites'] ?? [], 'name', 'id');
		foreach ((array)$pm->prop('sites') as $site) {
			$id = strtolower(trim((string)($site['supabase_site_id'] ?? '')));
			if ($id !== '' && ($site['active'] ?? '0') == '1' && !isset($allowed[$id])) {
				$check['missing'][] = (string)($site['name'] ?? $id);
			}
		}
		return ['status' => 'accepted', 'allowed' => array_values($allowed)] + $check;
	}

	/** The Supabase slot type a parking type (ext 0, int 1, valet 2) is sold as, or null. */
	public static function slotTypeId(SupabaseClient $client, string $supabase_site_id, int $parking_type): ?string
	{
		// ext(0) -> outside, int(1) -> valet(2) -> inside. Valet has no dedicated
		// slot_category on the Supabase side (inside/outside only) - treated as
		// inside since it's attended/secure parking; the "Valet" booking_option line
		// item below is what actually records that it was a valet booking.
		$category = $parking_type === 0 ? 'outside' : 'inside';

		$slot_types = $client->select('slot_types', [
			'site_id' => 'eq.' . $supabase_site_id,
			'category' => 'eq.' . $category,
			'select' => 'id',
			'limit' => '1',
		]);
		$slot_type_id = $slot_types[0]['id'] ?? null;
		if (empty($slot_type_id) && $parking_type === 2) {
			// A valet-only site (e.g. Barry valet) may have its one slot_type under any
			// category: use it when it is the site's only active slot_type.
			$site_slot_types = $client->select('slot_types', [
				'site_id' => 'eq.' . $supabase_site_id,
				'is_active' => 'eq.true',
				'select' => 'id',
				'limit' => '2',
			]);
			if (count($site_slot_types) === 1) {
				$slot_type_id = $site_slot_types[0]['id'] ?? null;
			}
		}
		return empty($slot_type_id) ? null : (string)$slot_type_id;
	}

	public static function vehicleCategory(VehicleType $type): string
	{
		return match ($type) {
			VehicleType::CAR => 'car',
			VehicleType::MOTORCYCLE => 'moto',
			// booking-api's vehicle_category enum has no truck - van is the nearest fit.
			VehicleType::TRUCK => 'van',
		};
	}

	/**
	 * Valet is a booking_options line item on the Supabase side, not a slot_category -
	 * looked up by this project's own "valet" site_options.code convention per site.
	 */
	private static function valetOptionId(SupabaseClient $client, string $supabase_site_id, int $order_id): ?string
	{
		$options = $client->select('site_options', [
			'site_id' => 'eq.' . $supabase_site_id,
			'code' => 'eq.valet',
			'is_active' => 'eq.true',
			'select' => 'id',
			'limit' => '1',
		]);
		$id = $options[0]['id'] ?? null;
		if (empty($id)) {
			Logger::info('supabase_sync.push', ['order_id' => $order_id, 'message' => "no 'valet' site_option provisioned for site {$supabase_site_id}, skipping option line"]);
			return null;
		}
		return (string)$id;
	}

	private static function readVehicle(int $order_id): array
	{
		$conn = database::connect();
		if (!$conn) {
			return [];
		}
		$row = $conn->get_row(
			$conn->prepare(
				'SELECT `type_id`, `parking_type`, `modele`, `immatriculation` FROM `tbl_vehicule` WHERE `commande_id` = %d',
				[$order_id]
			),
			ARRAY_A
		);
		return $row ?: [];
	}

	private static function terminalLabel(array $terminal_options, mixed $value): ?string
	{
		if (empty($value)) {
			return null;
		}
		foreach ($terminal_options as $option) {
			if ((string)$option['value'] === (string)$value) {
				return $option['label'];
			}
		}
		return null;
	}

	private static function safeUnserialize(string $data): array
	{
		if ($data === '') {
			return [];
		}
		$result = @unserialize($data, ['allowed_classes' => false]);
		return is_array($result) ? $result : [];
	}

	/**
	 * Undoes the double encoding of legacy text, and only that. tbl_membre's text
	 * columns are latin1, but older rows (members created before ~2025) hold UTF-8
	 * bytes in them, so read over a utf8mb4 connection "é" arrives as "Ã©". The text
	 * is converted only when it round-trips UTF-8 -> Windows-1252 (MySQL's "latin1")
	 * losslessly and the result is valid UTF-8 containing a non-ASCII byte. A correct
	 * "é" gives the lone byte E9, which is not valid UTF-8, so it is left alone.
	 * Same rule as parkineo's supabaseSyncTexte(): both mirrors must send the same
	 * name, since get_or_create_customer overwrites it on every call.
	 */
	public static function repairText(mixed $text): string
	{
		$text = (string)$text;
		if (!preg_match('/[\x{00C2}-\x{00F4}]/u', $text)) {
			return $text;
		}
		$bytes = @mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
		if (!is_string($bytes) || mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252') !== $text) {
			return $text; // holds a character outside Windows-1252: not double encoding
		}
		if (!preg_match('/[\x80-\xFF]/', $bytes) || !mb_check_encoding($bytes, 'UTF-8')) {
			return $text;
		}
		return $bytes;
	}
}
