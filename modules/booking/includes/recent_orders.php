<?php

namespace Booking;

/**
 * What this website remembers of its bookings, for 24 hours and in its own database: which browser
 * made each order, and the payment pages opened for it. The script of the form gives the browser a
 * random number, in a cookie; only its fingerprint is kept here.
 */
class RecentOrders
{
	private const COOKIE = 'pkmgmt_browser';
	private const HOURS = 24;
	// Names of options. No underscore: it stands for any character in a LIKE.
	private const BOOKED = 'pkmgmt-booked-';
	private const PAYMENT = 'pkmgmt-payment-';

	/** Keeps that this browser booked the order, with a checksum of its form and one of what was written. */
	public static function remember(int $order_id, string $form, string $written): void
	{
		global $wpdb;
		foreach ([self::BOOKED, self::PAYMENT] as $kind) {
			$wpdb->query($wpdb->prepare("DELETE FROM `$wpdb->options` WHERE `option_name` LIKE %s AND `option_value` < %s", ["$kind%", self::limit()]));
		}
		if ($browser = self::browser()) {
			self::write(self::BOOKED . "$browser-$order_id", "$form $written");
		}
	}

	/** @return array<int, string[]> the orders of this browser, the last one first: [checksum of the form, checksum of what was written] */
	public static function ofThisBrowser(): array
	{
		$orders = [];
		if ($browser = self::browser()) {
			foreach (self::read(self::BOOKED . "$browser-") as $order_id => $value) {
				$orders[(int)$order_id] = explode(' ', $value);
			}
		}
		krsort($orders);
		return $orders;
	}

	public static function addPaymentPage(int $order_id, string $page): void
	{
		self::write(self::PAYMENT . "$order_id-" . substr(hash('sha256', $page), 0, 16), $page);
	}

	/** @return string[] */
	public static function paymentPages(int $order_id): array
	{
		return array_values(self::read(self::PAYMENT . "$order_id-"));
	}

	private static function browser(): string
	{
		$number = $_COOKIE[self::COOKIE] ?? '';
		return is_string($number) && preg_match('/^[0-9a-f]{32}$/', $number) ? substr(hash('sha256', $number), 0, 40) : '';
	}

	private static function write(string $name, string $value): void
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare("REPLACE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", [$name, gmdate('Y-m-d H:i:s') . " $value"]));
	}

	/** @return array<string, string> end of the name => value, without those of more than 24 hours */
	private static function read(string $prefix): array
	{
		global $wpdb;
		$values = [];
		foreach ($wpdb->get_results($wpdb->prepare("SELECT `option_name`, `option_value` FROM `$wpdb->options` WHERE `option_name` LIKE %s AND `option_value` >= %s", ["$prefix%", self::limit()]), ARRAY_A) as $row) {
			$values[substr($row['option_name'], strlen($prefix))] = substr($row['option_value'], 20);
		}
		return $values;
	}

	private static function limit(): string
	{
		return gmdate('Y-m-d H:i:s', time() - self::HOURS * 3600);
	}
}
