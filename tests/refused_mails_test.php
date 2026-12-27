<?php
// Run: php tests/refused_mails_test.php  (exit code 0 = all passed)
// Covers the booking emails that did not leave: what is kept of them, the notice in the WordPress
// admin and its button. Same fakes and same database as order_pages_test.php.

namespace Notification {
	/** The clock of the record, moved on by the test. */
	function time(): int { return $GLOBALS['clock']; }
	/** `no_options`: WordPress can neither read nor write. `not_saved`: it refuses to write. */
	function get_option(string $name): mixed { return ($GLOBALS['no_options'] ?? false) ? throw new \Error('no options') : \get_option($name); }
	function update_option(string $name, mixed $value, mixed $autoload = null): bool
	{
		$GLOBALS['saved'][] = $autoload;
		return !($GLOBALS['not_saved'] ?? false) && \update_option($name, $value);
	}
	function delete_option(string $name): bool
	{
		$there = isset($GLOBALS['options'][$name]);
		unset($GLOBALS['options'][$name]);
		return $there;
	}
}

namespace {
	$clock = time();
	$may = true;
	function current_user_can(string $capability): bool { return $GLOBALS['may'] && $capability === 'pkmgmt_edit'; }
	function wp_nonce_field(string $action, string $name, bool $referer, bool $display): string { return "<input name=\"$name\" value=\"nonce of $action\">"; }
	function check_admin_referer(string $action): void { ($_POST['_wpnonce'] ?? '') === "nonce of $action" || wp_die('expired', '', ['response' => 403]); }
	function wp_die(string $message, string $title, array $args): never { throw new Redirect("refused {$args['response']}"); }
	function wp_safe_redirect(string $url): never { throw new Redirect($url); }
	function admin_url(string $page = ''): string { return "https://www.example.com/wp-admin/$page"; }
	function esc_url(string $url): string { return htmlspecialchars($url); }
	function wp_date(string $format, int $time, ?DateTimeZone $zone = null): string { return (new DateTime("@$time"))->setTimezone($zone ?? new DateTimeZone('UTC'))->format($format); }

	$cases = 'refused_mails_cases.php';
	require __DIR__ . '/order_pages_test.php';
}
