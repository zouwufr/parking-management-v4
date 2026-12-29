<?php

namespace ParkingManagement;

use Booking\MovedParking;
use Booking\Order;
use Booking\ParkingType;
use Booking\Site;
use Booking\VehicleType;
use Exception;
use InvalidArgumentException;
use ParkingManagement\API\PriceAPI;
use ParkingManagement\database\database;
use ParkingManagement\interfaces\IParkingmanagement;
use ParkingManagement\interfaces\IShortcode;
use Price\Page;
use WP_REST_Request;

require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "page.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "api.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "tariff_grid.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "option_lines.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "supabase_price.php";
require_once PKMGMT_PLUGIN_MODULES_DIR . DS . "price" . DS . "includes" . DS . "moved_price.php";


class Price implements IShortcode, IParkingmanagement
{
	/** What getPrice() reads. The forms send these fields only, and take only these from an address. */
	public const FIELDS = ['site_id', 'depart', 'retour', 'type_id', 'parking_type', 'nb_pax', 'keep_keys', 'ev_charging', 'cancellation_insurance'];

	/** Tariffs the last getPrice() priced with, see usedLegacyGrid(). */
	private array $usedTariffs = [];

	/** Passengers the last getPrice() priced with, see usedPassengers(). */
	private mixed $usedPassengers = null;

	private ParkingManagement $pm;

	public function __construct(ParkingManagement $pm)
	{
		$this->pm = $pm;
	}

	public function shortcode(string $type): string
	{
		try {
			$this->enqueue();
			$sites = Site::activeOnly();
			if (empty($sites)) {
				return '';
			}
			$page = new Page($this->pm);
			$page->setSites($sites);
			return Html::_div(array('class' => 'container-md mt-5'),
				$page->table(),
			);
		} catch (Exception $e) {
			Logger::error("price.shortcode", Logger::reason($e));
			return '';
		}
	}

	/**
	 * What the forms ask for: the price of a stay and, when the car park doesn't take its bookings
	 * here, `parking`, which says what to do instead. The price is then the one that
	 * parkingofficiel.fr asks, without the paid options of this website, which it doesn't sell.
	 */
	public function answer(WP_REST_Request $request): array
	{
		$site_id = $this->getData($request, 'site_id');
		$site = !empty($site_id) ? Site::find($site_id) : Site::defaultSite();
		$parking = $site === null ? null : MovedParking::of(Order::resolveLegacySiteID($site)->value);
		if ($parking === null || $parking->isOpen())
			return $this->getPrice($request);
		$type_id = VehicleType::fromSubmitted($this->getData($request, 'type_id'));
		$parking_type = $this->resolveParkingType($request, $site, $type_id);
		$stay = [
			'depart' => str_replace('T', ' ', (string)$this->getData($request, 'depart')),
			'retour' => str_replace('T', ' ', (string)$this->getData($request, 'retour')),
			'type_id' => $type_id->value,
			'parking_type' => $parking_type->value,
			'nb_pax' => $parking_type === ParkingType::VALET ? 0 : (int)$this->getData($request, 'nb_pax'),
		];
		if (!$parking->hasMoved())
			$price = $this->getPrice($request);
		elseif (SupabasePrice::localTime($stay['depart']) === null || SupabasePrice::localTime($stay['retour']) === null)
			$price = [];
		else
			$price = MovedPrice::answer($site, $type_id, $parking_type, $stay['depart'], $stay['retour'], $stay['nb_pax']);
		return $price + ['parking' => $parking->forForm($site, $stay)];
	}

	/**
	 * Gets the price calculation for a parking booking
	 * @param array|WP_REST_Request $data Request data containing booking details
	 * @return array Price calculation results or empty array on error
	 */
	public function getPrice(array|WP_REST_Request $data): array
	{
		try {
			$site_id = $this->getData($data, 'site_id');
			$site = !empty($site_id) ? Site::find($site_id) : Site::defaultSite();
			if ($site === null) {
				Logger::error("price.getPrice", ['message' => 'no site configured']);
				return array();
			}

			$form = $site['form'];
			$high_season = $site['high_season'];

			// Extract and validate dates
			$start = substr($this->getData($data, 'depart'), 0, 10);
			$start_hour = substr($this->getData($data, 'depart'), 11, 5);
			$end = substr($this->getData($data, 'retour'), 0, 10);
			$end_hour = substr($this->getData($data, 'retour'), 11, 5);

			if (!$start || !$end || "$start" == " 00:00" || "$end" == " 00:00") {
				Logger::error("price.getPrice.dates", [
					'start' => $start,
					'end' => $end,
					'error' => 'Invalid dates provided'
				]);
				return array();
			}

			Logger::info("price.getPrice.dates", [
				'start' => $start,
				'start_hour' => $start_hour,
				'end' => $end,
				'end_hour' => $end_hour,
			]);


			$realNumberOfDay = $numberOfDay = Order::nbRealDay($start, $end);
			// Get lot availability
			$siteId = Order::resolveLegacySiteID($site);
			$maxLot = Booked::getMaxLot($start, $end, $siteId);
			$usedLot = Booked::usedLot($start, $end, $siteId);
			$maxUsedLot = max($usedLot);

			Logger::info("price.getPrice.lots", [
				'max_lot' => $maxLot,
				'used_lot' => $usedLot,
				'max_used_lot' => $maxUsedLot
			]);

			$percentage = array();
			foreach ($maxLot as $k => $v) {
				$percentage[] = !empty($usedLot[$k]) ? $v / $usedLot[$k] : 0;
			}

			$price = array(
				'du' => !empty($start) ? $start : NULL,
				'au' => !empty($end) ? $end : NULL,
				'complet' => 0,
				'toolong' => 0,
				'holiday' => 0,
				'high_season' => 0,
				'total' => 0,
				'total_reel' => 0,
				'timing' => 0,
				'max' => (int)max($maxLot),
				'utilise' => $maxUsedLot,
				'nb_jour_reel' => $realNumberOfDay,
				'nb_jour' => $numberOfDay,
				'pourcentage' => max($percentage),
				'nb_vehicule' => 1,
				'promo' => 0,
				'options' => array(),
			);

			if (Booked::is($start, $site) || Booked::is($end, $site)) {
				Logger::info("price.getPrice.booked", [
					'start_booked' => Booked::is($start),
					'end_booked' => Booked::is($end)
				]);
				$price['complet'] = 1;
				return $price;
			}

			// Process vehicle type
			$type_id = VehicleType::fromSubmitted($this->getData($data, 'type_id'));

			$parking_type = $this->resolveParkingType($data, $site, $type_id);
			$vehicleKey = strtolower($type_id->name);
			$parkingKey = self::parkingTypeKey($parking_type);
			$this->usedTariffs = TariffGrid::forStay($site, $start, $end, $vehicleKey, $parkingKey, $numberOfDay);
			$tariff = $this->usedTariffs[$vehicleKey][$parkingKey] ?? [];

			Logger::info("price.getPrice.types", [
				'site_id' => $site['id'],
				'vehicle_type' => $type_id->name,
				'parking_type' => $parking_type->name,
			]);

			if (empty($tariff)) {
				Logger::error("price.getPrice.tariff", [
					'site_id' => $site['id'],
					'vehicle_type' => $vehicleKey,
					'parking_type' => $parkingKey,
					'message' => 'no tariff configured for this combination',
				]);
				return [];
			}

			// Calculate base price. No parking price means this stay isn't sold (parkineo's
			// indoor motorcycle grid is all zeros): refuse it like a missing tariff, before
			// any fee or Supabase price is added to it.
			$total = TariffGrid::price($tariff, $numberOfDay);
			if ($total <= 0) {
				Logger::error("price.getPrice.tariff", [
					'site_id' => $site['id'],
					'vehicle_type' => $vehicleKey,
					'parking_type' => $parkingKey,
					'days' => $numberOfDay,
					'message' => 'tariff gives a 0 parking price',
				]);
				return [];
			}

			$price['total'] = $price['total_reel'] = (int)$total;

			// Apply holiday surcharge
			try {
				$holiday = $this->get_extra_price($form['options']['holiday']);
				if ($this->isHoliday($start)) {
					$price['holiday'] = 1;
					$price['total'] += $holiday;
					$price['options'] = OptionLines::add($price['options'], 'holiday', $holiday);
					Logger::info("price.getPrice.holiday", ['start_date' => $start]);
				}
				if ($this->isHoliday($end)) {
					$price['holiday'] = 1;
					$price['total'] += $holiday;
					$price['options'] = OptionLines::add($price['options'], 'holiday', $holiday);
					Logger::info("price.getPrice.holiday", ['end_date' => $end]);
				}
			} catch (Exception $e) {
				Logger::error("price.getPrice.holiday", ['error' => Logger::reason($e)]);
				// Continue without holiday pricing if check fails
			}

			if (HighSeason::is($start, $site) || HighSeason::is($end, $site)) {
				$price['high_season'] = 1;
				$price['total'] += $high_season['price'];
				$price['options'] = OptionLines::add($price['options'], 'high_season', (float)$high_season['price']);
				Logger::info("price.getPrice.highSeason", [
					'start_high_season' => HighSeason::is($start),
					'end_high_season' => HighSeason::is($end)
				]);
			}

			$nb_pax = $this->usedPassengers = $parking_type === ParkingType::VALET ? '1' : $this->getData($data, 'nb_pax');
			if (!empty($nb_pax) && $nb_pax > 4) {
				$shuttle = $this->get_extra_price($form['options']['shuttle']);
				$extra = ($nb_pax - 4) * $shuttle;
				$price['total'] += $extra;
				$price['options'] = OptionLines::add($price['options'], 'shuttle', $shuttle, (int)$nb_pax - 4);
				Logger::info("price.getPrice.passengers", [
					'passengers' => $nb_pax,
					'extra_charge' => $extra
				]);
			}

			$night_start = $this->night_extra($start_hour, $form['options']['night_extra_charge']);
			$night_end = $this->night_extra($end_hour, $form['options']['night_extra_charge']);
			$price['total'] += $night_start + $night_end;
			$price['options'] = OptionLines::add($price['options'], 'night_extra_charge', $night_start);
			$price['options'] = OptionLines::add($price['options'], 'night_extra_charge', $night_end);

			if ($night_start || $night_end) {
				Logger::info("price.getPrice.nightCharge", [
					'start_hour' => $start_hour,
					'end_hour' => $end_hour,
					'start_charge' => $night_start,
					'end_charge' => $night_end
				]);
			}

			$price = SupabasePrice::apply($price, $site, $type_id, $parking_type, trim("$start $start_hour"), trim("$end $end_hour"), (int)$nb_pax);

			$cancellation_insurance = $this->getData($data, 'cancellation_insurance');
			if (!empty($cancellation_insurance) && ($cancellation_insurance == '1')) {
				$insurance_price = $this->ticked_option_price($form['options']['cancellation_insurance'] ?? []);
				$price['total'] += $insurance_price;
				$price['options'] = OptionLines::add($price['options'], 'cancellation_insurance', $insurance_price);
				Logger::info("price.getPrice.insurance", ['price' => $insurance_price]);
			}

			$keep_keys = $this->getData($data, 'keep_keys');
			if (!empty($keep_keys) && ($keep_keys == '1')) {
				$keep_keys = $this->ticked_option_price($form['options']['keep_keys'] ?? []);
				$price['total'] += $keep_keys;
				$price['options'] = OptionLines::add($price['options'], 'keep_keys', $keep_keys);
				Logger::info("price.getPrice.keep_keys", ['price' => $keep_keys]);
			}

			$ev_charging = $this->getData($data, 'ev_charging');
			if (!empty($ev_charging) && ($ev_charging == '1')) {
				$ev_charging = $this->ticked_option_price($form['options']['ev_charging'] ?? []);
				$price['total'] += $ev_charging;
				$price['options'] = OptionLines::add($price['options'], 'ev_charging', $ev_charging);
				Logger::info("price.getPrice.ev_charging", ['price' => $ev_charging]);
			}

			$price['timing'] = microtime(true) - $_SERVER["REQUEST_TIME_FLOAT"];

			Logger::info("price.getPrice.complete", [
				'final_price' => $price['total'],
				'calculation_time' => $price['timing']
			]);

			return $price;

		} catch (Exception $e) {
			Logger::error("price.getPrice.error", ['error' => Logger::reason($e)]);
			return [];
		}
	}

	/**
	 * The tariff grid the last getPrice() used, in the legacy single-site shape the
	 * parkineo admin stores in `tbl_commande.grille_tarifaire` and reprices from.
	 */
	public function usedLegacyGrid(): array
	{
		return empty($this->usedTariffs) ? [] : TariffGrid::toLegacySiteGrid($this->usedTariffs);
	}

	/**
	 * The number of passengers the last getPrice() used, to store with the order. Always 1
	 * for valet, whatever was submitted: the car is collected at the airport, so there is
	 * no shuttle and no extra passenger to charge.
	 */
	public function usedPassengers(): mixed
	{
		return $this->usedPassengers;
	}

	/**
	 * Picks the parking type (ext/int/valet) to price against: the submitted value
	 * when it is one the site actually enables, otherwise the site's first enabled
	 * type.
	 */
	/**
	 * Picks ext/int/valet to price against. Valet is only ever offered for cars,
	 * regardless of what the site enables, so it's excluded from the candidate
	 * list entirely for any other vehicle type.
	 */
	private function resolveParkingType(array|WP_REST_Request $data, array $site, VehicleType $type_id): ParkingType
	{
		$isCar = $type_id === VehicleType::CAR;
		$submitted = $this->getData($data, 'parking_type');
		if ($submitted !== '' && is_numeric($submitted)) {
			try {
				$candidate = ParkingType::fromInt((int)$submitted);
				$key = self::parkingTypeKey($candidate);
				if (($key !== 'valet' || $isCar) && ($site['type'][$key] ?? '0') === '1') {
					return $candidate;
				}
			} catch (InvalidArgumentException $e) {
				// fall through to the site's default below
			}
		}
		foreach (['ext' => ParkingType::OUTSIDE, 'int' => ParkingType::INSIDE, 'valet' => ParkingType::VALET] as $key => $case) {
			if ($key === 'valet' && !$isCar) {
				continue;
			}
			if (($site['type'][$key] ?? '0') === '1') {
				return $case;
			}
		}
		return ParkingType::OUTSIDE;
	}

	private static function parkingTypeKey(ParkingType $type): string
	{
		return match ($type) {
			ParkingType::INSIDE => 'int',
			ParkingType::VALET => 'valet',
			default => 'ext',
		};
	}

	/**
	 * @throws Exception
	 */
	public function isHoliday(string $date): bool
	{
		$conn = database::connect();
		if ($conn === false)
			throw new Exception("Database connection failed");
		// %% escapes the literal MySQL DATE_FORMAT() tokens below from wpdb::prepare()'s
		// own placeholder parsing - unescaped, "%d" is indistinguishable from a real %d
		// value placeholder, miscounting this query's placeholders against the single
		// %s argument actually passed.
		if ($row = $conn->get_row(
			$conn->prepare("SELECT DATE_FORMAT(`date`, '%%d/%%m/%%Y') as `date`, `titre` FROM `tbl_ferie` WHERE `date` = %s", [$date]),
			ARRAY_A
		)) {
			return !empty($row);
		}
		return false;
	}

	/**
	 * Returns every active site's own tariff table, keyed by site id, used by the
	 * price REST endpoint when no specific dates are requested.
	 */
	public function allSitesTariffs(): array
	{
		$price = [];
		$today = current_time('Y-m-d');
		foreach (Site::activeOnly() as $id => $site) {
			$tariffs = MovedParking::shown(Order::resolveLegacySiteID($site)->value)->hasMoved()
				? MovedPrice::table($site, $today)['tariffs'] : TariffGrid::onDate($site, $today);
			foreach ($site['vehicle_types'] ?? [] as $vehicleKey => $enabled) {
				if ($enabled !== '1') {
					continue;
				}
				foreach (['ext', 'int', 'valet'] as $parkingKey) {
					if (($site['type'][$parkingKey] ?? '0') !== '1') {
						continue;
					}
					$tariff = $tariffs[$vehicleKey][$parkingKey] ?? [];
					$days = [];
					foreach ($tariff as $day => $value) {
						if (is_numeric($day) && !empty($value)) {
							$days[$day] = (int)$value;
						}
					}
					if (empty($days)) {
						continue;
					}
					$price[$id][$parkingKey][$vehicleKey] = [
						'prices' => $days,
						'extra_day' => (int)($tariff['jour_supplementaire'] ?? 0),
					];
				}
			}
		}
		return $price;
	}

	public static function latestPrice($grid): int
	{
		$day = 0;
		foreach ($grid as $k => $v) {
			if (!is_numeric($k)) {
				continue;
			}
			if (empty($v)) {
				break;
			}
			$day = (int)$k;
		}
		return $day;
	}

	private function night_extra($hour, $night_extra_charge): int
	{
		if ($night_extra_charge['enabled'] === '1') {
			$hour = (int)str_replace(":", "", $hour);
			$start = (int)str_replace(":", "", $night_extra_charge['start'] ?? '21:00');
			$end = (int)str_replace(":", "", $night_extra_charge['end'] ?? '07:00');
			if (($hour < $end) || ($hour > $start))
				return $night_extra_charge['price'];
		}
		return 0;
	}

	/** Nothing for a fee or an option that is switched off for the site. */
	private function get_extra_price($option): int
	{
		if (($option['enabled'] ?? '0') === '1') {
			return (int)$option['price'];
		}
		return 0;
	}

	/** An option counts only when the form shows it: same rule as refreshOptions() in form.js. */
	private function ticked_option_price(array $option): int
	{
		return empty($option['label']) ? 0 : $this->get_extra_price($option);
	}

	private function getData(WP_REST_Request|array $data, $field = null)
	{
		if (($data instanceof WP_REST_Request)) {
			if ($data->has_param($field))
				return $data->get_param($field);
			return '';
		}
		if (is_null($field) || !array_key_exists($field, $data))
			return '';
		return $data[$field];
	}

	private function enqueue(): void
	{
		// Distinct handle from Form's 'parking-management-booking' - reusing it would make
		// only one of the two stylesheets register if both shortcodes land on the same page.
		wp_enqueue_style('parking-management-price', pkmgmt_plugin_url('modules/price/css/price.css'), array(), PKMGMT_VERSION);
		wp_enqueue_style('bootstrap', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css', array(), '5.3.3');
	}
}

new PriceAPI();
