<?php

namespace ParkingManagement;

use Booking\ParkingType;
use Booking\SupabaseClient;
use Booking\SupabaseSync;
use Booking\VehicleType;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Prices a stay with Supabase's calculate_booking_price instead of parkineo's grid and
 * this plugin's own fee settings (migration step 2). Chosen per site with `price_source`:
 *
 * - parkineo (default): Supabase is not called.
 * - compare:            the customer pays parkineo's price, differences are logged.
 * - supabase:           the customer pays Supabase's price. If Supabase can't answer,
 *                       parkineo's price is used, so a booking is never blocked.
 *
 * Covers the parking price and the automatic fees (season, night, holiday, passengers).
 * Options the customer ticks keep the plugin's prices.
 */
class SupabasePrice
{
	public const SOURCE_PARKINEO = 'parkineo';
	public const SOURCE_COMPARE = 'compare';
	public const SOURCE_SUPABASE = 'supabase';

	/** Seconds. A customer is waiting for the price. */
	private const TIMEOUT = 2;

	/** @var array<string, ?array> quotes already asked for during this request */
	private static array $quotes = [];

	public static function source(array $site): string
	{
		$source = $site['price_source'] ?? self::SOURCE_PARKINEO;
		return in_array($source, [self::SOURCE_COMPARE, self::SOURCE_SUPABASE], true) ? $source : self::SOURCE_PARKINEO;
	}

	/**
	 * Applies the site's price source to a price computed from parkineo's grid, before
	 * options: `total_reel` is the parking price, `total` adds the automatic fees, which
	 * `options` lists.
	 */
	public static function apply(array $price, array $site, VehicleType $vehicle, ParkingType $parking, string $departure, string $return, int $passengers, ?SupabaseClient $client = null): array
	{
		$source = self::source($site);
		if ($source === self::SOURCE_PARKINEO) {
			return $price;
		}
		$quote = self::quote($site, $vehicle, $parking, $departure, $return, max(1, $passengers), $client);
		if ($quote === null) {
			return $price;
		}
		if ($quote['base'] != $price['total_reel'] || $quote['subtotal'] != $price['total']) {
			Logger::warning('price.supabase.difference', [
				'site_id' => $site['id'] ?? null,
				'source' => $source,
				'vehicle_type' => $vehicle->name,
				'parking_type' => $parking->name,
				'departure' => $departure,
				'return' => $return,
				'passengers' => $passengers,
				'parkineo' => ['base' => $price['total_reel'], 'subtotal' => $price['total']],
				'supabase' => $quote,
			]);
		}
		if ($source === self::SOURCE_SUPABASE) {
			$price['total_reel'] = $quote['base'];
			$price['total'] = $quote['subtotal'];
			$price['options'] = OptionLines::fromSupabase($quote['fees'], $quote['extra_passengers']);
		}
		return $price;
	}

	/** Supabase's parking price and subtotal with automatic fees, or null if it can't price the stay. */
	private static function quote(array $site, VehicleType $vehicle, ParkingType $parking, string $departure, string $return, int $passengers, ?SupabaseClient $client): ?array
	{
		$context = ['site_id' => $site['id'] ?? null, 'departure' => $departure, 'return' => $return];
		$cacheKey = implode('|', [$context['site_id'], $vehicle->name, $parking->name, $departure, $return, $passengers]);
		if (array_key_exists($cacheKey, self::$quotes)) {
			return self::$quotes[$cacheKey];
		}
		self::$quotes[$cacheKey] = null;
		try {
			$siteId = trim((string)($site['supabase_site_id'] ?? ''));
			$client ??= self::client();
			if ($siteId === '' || $client === null) {
				Logger::error('price.supabase', $context + ['message' => 'Supabase or this site\'s Supabase id is not configured']);
				return null;
			}
			$departureAt = self::localTime($departure);
			$returnAt = self::localTime($return);
			if ($departureAt === null || $returnAt === null) {
				Logger::error('price.supabase', $context + ['message' => 'could not parse the dates']);
				return null;
			}
			$slotTypeId = self::slotTypeId($client, $siteId, $parking);
			if ($slotTypeId === null) {
				Logger::error('price.supabase', $context + ['message' => 'no slot type for this parking type', 'parking_type' => $parking->name]);
				return null;
			}
			// p_passenger_count is always sent: without it the call matches two versions of the function.
			$result = $client->rpc('calculate_booking_price', [
				'p_site_id' => $siteId,
				'p_slot_type_id' => $slotTypeId,
				'p_vehicle_category' => SupabaseSync::vehicleCategory($vehicle),
				'p_departure_at' => $departureAt,
				'p_return_at' => $returnAt,
				'p_option_ids' => [],
				'p_passenger_count' => $passengers,
			]);
			$pricing = is_array($result) && ($result['success'] ?? false) === true ? ($result['pricing'] ?? null) : null;
			if (!is_array($pricing) || !is_numeric($pricing['subtotal'] ?? null) || !is_numeric($pricing['base_price'] ?? null) || $pricing['base_price'] <= 0) {
				Logger::error('price.supabase', $context + ['message' => 'no usable price', 'error' => is_array($result) ? ($result['error'] ?? null) : null]);
				return null;
			}
			return self::$quotes[$cacheKey] = [
				'base' => self::amount($pricing['base_price']),
				'subtotal' => self::amount($pricing['subtotal']),
				'fees' => $result['fee_details'] ?? [],
				'extra_passengers' => (int)($pricing['extra_passengers'] ?? 0),
			];
		} catch (Throwable $e) {
			Logger::error('price.supabase', $context + ['error' => $e->getMessage()]);
			return null;
		}
	}

	private static function client(): ?SupabaseClient
	{
		$config = getParkingManagementInstance()->prop('supabase');
		$url = trim((string)($config['url'] ?? ''));
		$key = trim((string)($config['key'] ?? ''));
		return $url === '' || $key === '' ? null : new SupabaseClient($url, $key, self::TIMEOUT);
	}

	private static function slotTypeId(SupabaseClient $client, string $siteId, ParkingType $parking): ?string
	{
		$transient = 'pkmgmt_slot_type_' . md5($siteId . '|' . $parking->value);
		$id = get_transient($transient);
		if (is_string($id) && $id !== '') {
			return $id;
		}
		$id = SupabaseSync::slotTypeId($client, $siteId, $parking->value);
		if ($id !== null) {
			set_transient($transient, $id, HOUR_IN_SECONDS);
		}
		return $id;
	}

	/** The form sends local dates without a time zone; no time counts as midnight, as in Price. */
	private static function localTime(string $date): ?string
	{
		$date = trim($date);
		$date = strlen($date) === 10 ? $date . ' 00:00' : $date;
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date, new DateTimeZone('Europe/Paris'));
		return $parsed && $parsed->format('Y-m-d H:i') === $date ? $parsed->format(DATE_ATOM) : null;
	}

	/** Whole euros stay integers, as everywhere else in the plugin. */
	private static function amount(mixed $value): int|float
	{
		$value = round((float)$value, 2);
		return $value == (int)$value ? (int)$value : $value;
	}
}
