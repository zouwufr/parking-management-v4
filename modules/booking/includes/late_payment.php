<?php

namespace Booking;

use ParkingManagement\Logger;
use ParkingManagement\PaymentID;
use wpdb;

/**
 * Payments that arrive here for the order of a car park that has moved, or is moving: the page of
 * the provider was opened before. They wait in `tbl_supabase_paiement`, from which parkineo sends
 * them to the new back office, once each.
 */
class LatePayment
{
	private const TABLE = 'tbl_supabase_paiement';

	/**
	 * To be called before the order is changed: if this stops between the two, a payment has to be
	 * checked, and none is forgotten.
	 *
	 * @param string $key number of the payment at its provider: the same payment twice counts once
	 * @param string $date Paris time
	 */
	public static function keep(wpdb $conn, MovedParking $parking, int $order_id, array $order, string $key, float $amount, string $date, PaymentID $provider): void
	{
		if ($parking->isBlocked() && !self::hasMoved($conn, $parking, $order_id, $order))
			return;
		$kept = $conn->query($conn->prepare(
			'INSERT IGNORE INTO `' . self::TABLE . '` (`cle`, `id_commande`, `montant`, `date_paiement`, `moyen`) VALUES (%s, %d, %d, %s, %s)',
			[$key, $order_id, (int)round($amount * 100), $date, match ($provider) {
				PaymentID::STRIPE => 'Stripe',
				PaymentID::PAYPLUG => 'PayPlug',
				default => 'MyPos',
			}]
		));
		if ($kept === false)
			Logger::error('late_payment.keep', ['message' => 'payment of a car park that has moved not kept for the new back office: record it there', 'order_id' => $order_id, 'amount' => $amount, 'error' => Logger::reason($conn)]);
	}

	/** Orders over before the move stayed here, unless the new back office has them all the same. */
	private static function hasMoved(wpdb $conn, MovedParking $parking, int $order_id, array $order): bool
	{
		return $order['arrivee'] >= substr($parking->since, 0, 10)
			|| $conn->get_var($conn->prepare('SELECT 1 FROM `tbl_supabase_commande` WHERE `id_commande` = %d', [$order_id])) !== null;
	}

	/** MySQL's number when this website may not add a payment, null when it may. Adds none. */
	public static function error(wpdb $conn): ?int
	{
		return MovedParking::errorOf($conn, 'INSERT INTO `' . self::TABLE . "` (`cle`, `id_commande`, `montant`, `date_paiement`, `moyen`)
			SELECT '', 0, 0, '2000-01-01', '' FROM DUAL WHERE 1 = 0");
	}
}
