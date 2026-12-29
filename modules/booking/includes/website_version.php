<?php

namespace Booking;

use ParkingManagement\database\database;
use ParkingManagement\Logger;
use Throwable;
use wpdb;

/**
 * Tells parkineo that this website knows how to stop taking bookings for a car park that moves:
 * a car park only moves once every website that sells it has said so, with its version.
 */
class WebsiteVersion
{
	private const TABLE = 'tbl_site_wordpress';
	private const OPTION = 'pkmgmt_version_told';

	/**
	 * Called when a form opens or asks for a price: once a day, and when the version changes. After
	 * a failure, again an hour later. Only once the state of the car parks has really been read.
	 */
	public static function tell(): void
	{
		try {
			[$version, $next] = explode('|', (string)get_option(self::OPTION, '') . '|0');
			if ($version === PKMGMT_VERSION && time() < (int)$next)
				return;
			// Before the rest, for the visits of the same moment
			update_option(self::OPTION, PKMGMT_VERSION . '|' . (time() + 3600));
			$conn = database::connect();
			$error = $conn ? MovedParking::error($conn) : 0;
			if ($error === null) {
				$told = $conn->query($conn->prepare(
					'INSERT INTO `' . self::TABLE . '` (`site`, `version`, `vu`) VALUES (%s, %s, UTC_TIMESTAMP())
					ON DUPLICATE KEY UPDATE `version` = VALUES(`version`), `vu` = VALUES(`vu`)',
					[(string)wp_parse_url(home_url(), PHP_URL_HOST), PKMGMT_VERSION]
				));
				if ($told !== false) {
					update_option(self::OPTION, PKMGMT_VERSION . '|' . (time() + 86400));
					return;
				}
				$error = database::errno($conn);
			}
			if ($error !== MovedParking::NO_TABLE)
				Logger::error('website_version.tell', "this website could not tell its version to parkineo: MySQL error $error");
		} catch (Throwable $e) {
			Logger::error('website_version.tell', Logger::reason($e));
		}
	}

	/** MySQL's number when this website may not write its version, null when it may. Writes nothing. */
	public static function error(wpdb $conn): ?int
	{
		return MovedParking::errorOf($conn, 'INSERT INTO `' . self::TABLE . "` (`site`, `version`, `vu`) SELECT '', '', '2000-01-01' FROM DUAL WHERE 1 = 0
			ON DUPLICATE KEY UPDATE `version` = VALUES(`version`), `vu` = VALUES(`vu`)");
	}
}
