<?php

namespace ParkingManagement;

/**
 * Fees and options of an order, as parkineo writes them in `tbl_commande.options` (its
 * include/options.php): its staff pages, its invoices and its copy to Supabase read these lines.
 */
class OptionLines
{
	/** Titles and sources of parkineo's catalogue, in its order. */
	private const CATALOGUE = [
		'night_extra_charge' => ['Arrivée de nuit', 'auto'],
		'holiday' => ['Jour férié', 'auto'],
		'shuttle' => ['Passager supplémentaire', 'auto'],
		'keep_keys' => ['Clés conservées', 'client'],
		'ev_charging' => ['Recharge véhicule électrique', 'client'],
		'cancellation_insurance' => ['Assurance annulation', 'client'],
		self::SEASON => ['Haute saison', 'auto'],
	];

	/** Part of the parking price for parkineo, which has no line for it: see of(). */
	private const SEASON = 'high_season';

	private const SUPABASE_FEES = [
		'night_departure' => 'night_extra_charge',
		'night_return' => 'night_extra_charge',
		'holiday_departure' => 'holiday',
		'holiday_return' => 'holiday',
		'passenger_fee' => 'shuttle',
		'seasonal_departure' => self::SEASON,
		'seasonal_return' => self::SEASON,
	];

	/** Adds a fee or an option. The same one at the same price counts in the quantity of its line. */
	public static function add(array $lines, string $code, float $price, int $quantity = 1): array
	{
		if ($price <= 0 && $code !== self::SEASON)
			return $lines;
		$price = round($price, 2);
		foreach ($lines as $i => $line) {
			if ($line['code'] === $code && $line['prix'] === $price) {
				$lines[$i]['quantite'] += $quantity;
				return $lines;
			}
		}
		[$title, $source] = self::CATALOGUE[$code];
		$lines[] = ['code' => $code, 'titre' => $title, 'prix' => $price, 'quantite' => $quantity, 'source' => $source];
		return $lines;
	}

	/** Lines of the `fee_details` of Supabase's price. A fee this plugin doesn't know is left out: see of(). */
	public static function fromSupabase(mixed $fees, int $extra_passengers): array
	{
		$lines = [];
		foreach (is_array($fees) ? $fees : [] as $fee) {
			$code = self::SUPABASE_FEES[$fee['type'] ?? ''] ?? null;
			if ($code === null || !is_numeric($fee['amount'] ?? null))
				continue;
			$quantity = $code === 'shuttle' ? max(1, $extra_passengers) : 1;
			$lines = self::add($lines, $code, $fee['amount'] / $quantity, $quantity);
		}
		return $lines;
	}

	/**
	 * What to write with an order for a price of getPrice(). Null when the lines and the parking
	 * price don't make its total: no detail is better than a wrong one.
	 */
	public static function of(array $price): ?array
	{
		$lines = $price['options'] ?? [];
		$sum = ($price['total_reel'] ?? 0) + array_sum(array_map(static fn(array $line): float => $line['prix'] * $line['quantite'], $lines));
		if (abs($sum - $price['total']) >= 0.005) {
			Logger::error('price.options', ['message' => 'the lines do not make the total', 'total' => $price['total'], 'parking' => $price['total_reel'] ?? null, 'lines' => $lines]);
			return null;
		}
		$lines = array_filter($lines, static fn(array $line): bool => $line['code'] !== self::SEASON);
		$order = array_flip(array_keys(self::CATALOGUE));
		usort($lines, static fn(array $a, array $b): int => $order[$a['code']] <=> $order[$b['code']]);
		return $lines;
	}
}
