<?php

namespace ParkingManagement;

class controller
{
	/** Fields of the form that have no place in an address. */
	private const CUSTOMER = ['email', 'nom', 'prenom', 'code_postal', 'ville', 'tel_port', 'mobile', 'immatriculation'];

	public function __construct()
	{
		add_action('init', array($this, 'init'));
		add_action('template_redirect', array($this, 'clean_address'), 1); // pages only
	}

	public function init(): void
	{
		$post = array_merge($_GET, $_POST);

		if (!empty($post) && array_key_exists('pkmgmt_action', $post) && (!str_starts_with($_SERVER['REQUEST_URI'], '/wp-json/pkmgmt')) ) {
			Logger::info("controller.init", ['action' => $post['pkmgmt_action'], 'site_id' => $post['site_id'] ?? null]);
			switch ($post['pkmgmt_action']) {
				case 'booking':
					// Only as a form that was sent: an address can't book
					if (isset($_POST['pkmgmt_action']))
						$this->booking_record();
					break;
				case 'home-form':
					$this->home_form_redirect();
					break;
			}
		}
	}

	private function booking_record(): void
	{
		$pm = getParkingManagementInstance();
		if (!$pm) {
			Logger::error("controller.booking_record", "failed to find parking management instance");
			return;
		}
		$booking = new Booking($pm);
		$booking->record();
	}

	/**
	 * An old bookmark can hold more than a stay: the same page opens with the stay only. The new
	 * address has none of the CUSTOMER fields, so it isn't replaced again.
	 */
	public function clean_address(): void
	{
		if ($_POST || !isset($_GET['depart']) || !array_intersect_key($_GET, array_flip(self::CUSTOMER)))
			return;
		$stay = http_build_query(\Booking\Form::address());
		nocache_headers();
		wp_redirect('/' . ltrim(strtok($_SERVER['REQUEST_URI'], '?'), '/\\') . ($stay === '' ? '' : "?$stay"));
		exit(0);
	}

	private function home_form_redirect(): void
	{
		$post = array_merge($_GET, $_POST);
		$site = \Booking\Site::current();
		$page = $site['form']['booking_page']['value'] ?? '';
		$url = sprintf($page."?parking_type=0&depart=%s 00:00&retour=%s 00:00", $post['depart'], $post['retour']);
		wp_redirect($url);
		exit(0);
	}
}

new controller();
