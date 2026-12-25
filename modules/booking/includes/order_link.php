<?php

namespace Booking;

/**
 * Addresses of the payment, confirmation and cancellation pages. Each carries a code made with
 * this site's own key for one order and one page: these pages only act on an order whose code
 * is right, so only on the orders booked here.
 */
class OrderLink
{
	private const PARAM = 'pkmgmt_code';

	/** Orders that this request booked, or whose code it has checked: codes are made for them only. */
	private static array $known = [];

	public static function allow(int $order_id): void
	{
		self::$known[$order_id] = true;
	}

	/** Query string of an order's page. Without a code when this request has not shown that the order is its own. */
	public static function query(int $order_id, string $page): string
	{
		$query = "order_id=$order_id";
		return isset(self::$known[$order_id]) ? $query . '&' . self::PARAM . '=' . self::code($order_id, $page) : $query;
	}

	/** Whether the current address was made here for this order and for one of these pages. */
	public static function isValid(int $order_id, string ...$pages): bool
	{
		$code = $_GET[self::PARAM] ?? '';
		foreach ($pages as $page) {
			if (is_string($code) && hash_equals(self::code($order_id, $page), $code)) {
				self::allow($order_id);
				return true;
			}
		}
		return false;
	}

	private static function code(int $order_id, string $page): string
	{
		$host = wp_parse_url(home_url(), PHP_URL_HOST);
		return substr(hash_hmac('sha256', "$host|$page|$order_id", wp_salt()), 0, 32);
	}
}
