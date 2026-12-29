<?php

namespace ParkingManagement;

use Booking\MovedParking;
use Booking\Order;
use Booking\ParkingType;
use Booking\SupabaseClient;
use Booking\SupabaseSync;
use Booking\VehicleType;
use Throwable;

/**
 * Prices of a car park that is booked on parkingofficiel.fr, exactly as its booking page works them
 * out: same kind of place, same options ticked from the start. Whatever `price_source`, and never
 * parkineo's prices instead: the customer would be asked for another one.
 */
class MovedPrice
{
	/** Seconds that the price table keeps what it read. */
	private const KEEP = 300;

	/**
	 * What parkingofficiel.fr asks for a stay, null when it doesn't sell it or doesn't answer.
	 *
	 * @param string $departure Y-m-d H:i, Paris time, like $return
	 * @return array{base: int|float, total: int|float}|null
	 */
	public static function quote(array $site, VehicleType $vehicle, ParkingType $parking, string $departure, string $return, int $passengers, ?SupabaseClient $client = null): ?array
	{
		$context = ['site_id' => $site['id'] ?? null, 'departure' => $departure, 'return' => $return];
		try {
			$siteId = trim((string)($site['supabase_site_id'] ?? ''));
			$client ??= SupabasePrice::client();
			$from = SupabasePrice::localTime(MovedParking::quarter($departure));
			$to = SupabasePrice::localTime(MovedParking::quarter($return));
			if ($siteId === '' || $client === null || $from === null || $to === null) {
				Logger::error('price.moved', $context + ['message' => 'Supabase, this site\'s Supabase id or the dates are missing']);
				return null;
			}
			$sold = $client->select('sites', [
				'id' => "eq.$siteId",
				'select' => 'slot_types(id,category),site_options(id)',
				'slot_types.is_active' => 'is.true',
				'slot_types.order' => 'display_order,category,name',
				'site_options.is_active' => 'is.true',
				'site_options.or' => '(is_default.is.true,is_mandatory.is.true)',
			])[0] ?? [];
			$place = self::place($sold['slot_types'] ?? [], $parking);
			if ($place === null) {
				Logger::error('price.moved', $context + ['message' => 'no such place on parkingofficiel.fr', 'parking_type' => $parking->name]);
				return null;
			}
			$stay = [
				'p_slot_type_id' => $place['id'],
				'p_vehicle_category' => SupabaseSync::vehicleCategory($vehicle),
				'p_departure_at' => $from,
				'p_return_at' => $to,
			];
			// calculate_booking_price also answers for a stay that is not sold
			if ($client->rpc('stay_has_price', $stay) !== true)
				return null;
			$result = $client->rpc('calculate_booking_price', $stay + [
				'p_site_id' => $siteId,
				'p_option_ids' => array_column($sold['site_options'] ?? [], 'id'),
				'p_passenger_count' => max(1, $passengers),
			]);
			$pricing = ($result['success'] ?? false) === true ? ($result['pricing'] ?? []) : [];
			if (!is_numeric($pricing['total'] ?? null) || $pricing['total'] <= 0) {
				Logger::error('price.moved', $context + ['message' => 'no usable price']);
				return null;
			}
			return ['base' => SupabasePrice::amount($pricing['base_price'] ?? 0), 'total' => SupabasePrice::amount($pricing['total'])];
		} catch (Throwable $e) {
			Logger::error('price.moved', $context + ['error' => Logger::reason($e)]);
			return null;
		}
	}

	/** The place that the booking page chooses for the address given by MovedParking::url(). */
	private static function place(array $places, ParkingType $parking): ?array
	{
		$category = $parking === ParkingType::OUTSIDE ? 'outside' : 'inside';
		foreach ($places as $place) {
			if ($place['category'] === $category)
				return $place;
		}
		// Its only place is the valet's, whatever its category
		return $parking === ParkingType::VALET && count($places) === 1 ? $places[0] : null;
	}

	/**
	 * Prices per day on $date (Y-m-d), in the shape of TariffGrid::onDate(), and the paid options
	 * that customers can take there. Empty when Supabase doesn't answer.
	 *
	 * @return array{tariffs: array, options: array<array{name: string, price: int|float, per_day: bool}>}
	 */
	public static function table(array $site, string $date, ?SupabaseClient $client = null): array
	{
		$siteId = trim((string)($site['supabase_site_id'] ?? ''));
		$transient = 'pkmgmt_moved_prices_' . md5("$siteId|$date");
		$known = get_transient($transient);
		if (is_array($known))
			return $known;
		try {
			$client ??= SupabasePrice::client();
			if ($siteId === '' || $client === null) {
				Logger::error('price.moved.table', ['site_id' => $site['id'] ?? null, 'message' => 'Supabase or this site\'s Supabase id is not configured']);
				return ['tariffs' => [], 'options' => []];
			}
			$sold = $client->select('sites', [
				'id' => "eq.$siteId",
				'select' => 'slot_types(category,extra_day_price,slot_type_prices(vehicle_category,days,total_price),'
					. 'slot_type_price_periods(vehicle_category,extra_day_price,slot_type_period_prices(days,total_price))),site_options(name,price,price_type)',
				'slot_types.is_active' => 'is.true',
				'slot_types.order' => 'display_order,category,name',
				'slot_types.slot_type_price_periods.start_date' => "lte.$date",
				'slot_types.slot_type_price_periods.end_date' => "gte.$date",
				'slot_types.slot_type_price_periods.order' => 'start_date.desc,created_at.desc',
				'site_options.is_active' => 'is.true',
				'site_options.price' => 'gt.0',
				'site_options.order' => 'display_order,name',
			])[0] ?? [];
		} catch (Throwable $e) {
			Logger::error('price.moved.table', ['site_id' => $site['id'] ?? null, 'error' => Logger::reason($e)]);
			return ['tariffs' => [], 'options' => []];
		}
		$tariffs = [];
		foreach (['ext' => ParkingType::OUTSIDE, 'int' => ParkingType::INSIDE, 'valet' => ParkingType::VALET] as $parkingKey => $parking) {
			$place = self::place($sold['slot_types'] ?? [], $parking);
			foreach ($place === null ? [] : VehicleType::cases() as $vehicle) {
				$tariff = self::tariff($place, SupabaseSync::vehicleCategory($vehicle));
				if ($tariff !== [])
					$tariffs[strtolower($vehicle->name)][$parkingKey] = $tariff;
			}
		}
		$options = array_map(static fn(array $option): array => [
			'name' => $option['name'], 'price' => SupabasePrice::amount($option['price']), 'per_day' => $option['price_type'] === 'per_day',
		], $sold['site_options'] ?? []);
		$table = ['tariffs' => $tariffs, 'options' => $options];
		set_transient($transient, $table, self::KEEP);
		return $table;
	}

	/** Prices per day of a place: those of the latest period that has some, otherwise the usual ones. */
	private static function tariff(array $place, string $vehicle): array
	{
		$extra_day = $place['extra_day_price'];
		$prices = array_filter($place['slot_type_prices'], static fn(array $price): bool => $price['vehicle_category'] === $vehicle);
		foreach ($place['slot_type_price_periods'] as $period) {
			if ($period['vehicle_category'] === $vehicle && $period['slot_type_period_prices'] !== []) {
				$prices = $period['slot_type_period_prices'];
				$extra_day = $period['extra_day_price'] ?? $extra_day;
				break;
			}
		}
		if ($prices === [])
			return [];
		$tariff = array_map(SupabasePrice::amount(...), array_column($prices, 'total_price', 'days'));
		ksort($tariff);
		return $tariff + ['jour_supplementaire' => SupabasePrice::amount($extra_day ?? 0)];
	}

	/** The answer of Price::getPrice() for a stay in such a car park: 0 when there is no price. */
	public static function answer(array $site, VehicleType $vehicle, ParkingType $parking, string $departure, string $return, int $passengers): array
	{
		$start = substr($departure, 0, 10);
		$end = substr($return, 0, 10);
		$days = Order::nbRealDay($start, $end);
		$full = Booked::is($start, $site) || Booked::is($end, $site);
		$quote = $full ? null : self::quote($site, $vehicle, $parking, $departure, $return, $passengers);
		return [
			'du' => $start,
			'au' => $end,
			'complet' => $full ? 1 : 0,
			'toolong' => 0,
			'holiday' => 0,
			'high_season' => 0,
			'total' => $quote['total'] ?? 0,
			'total_reel' => $quote['base'] ?? 0,
			'timing' => microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'],
			'max' => 0,
			'utilise' => 0,
			'nb_jour_reel' => $days,
			'nb_jour' => $days,
			'pourcentage' => 0,
			'nb_vehicule' => 1,
			'promo' => 0,
			'options' => [],
		];
	}
}
