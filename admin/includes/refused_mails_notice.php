<?php

namespace ParkingManagement\Admin;

use DateTimeZone;
use Notification\RefusedMails;

/** Tells the people who manage the plugin which booking emails did not leave, until one of them has dealt with it. */
class RefusedMailsNotice
{
	public const ACTION = 'pkmgmt_refused_mails';

	public static function show(): void
	{
		if (!current_user_can('pkmgmt_edit'))
			return;
		['mails' => $mails, 'count' => $count, 'since' => $since, 'sent' => $sent] = RefusedMails::read();
		if (!$mails)
			return;
		$lines = ['<strong>' . esc_html(sprintf(__('Booking emails that were not sent: %1$d, since %2$s.', 'parking-management'), $count, self::date($since))) . '</strong>'];
		if ($count > count($mails))
			$lines[] = esc_html(sprintf(__('Only the last %d are listed here.', 'parking-management'), count($mails)));
		$confirmations = self::orders($mails, RefusedMails::CONFIRMATION);
		$payments = self::orders($mails, RefusedMails::PAYMENT);
		if ($confirmations)
			$lines[] = esc_html(sprintf(__('Confirmation not received, orders: %s.', 'parking-management'), $confirmations)) . '<br>'
				. esc_html__('To do: in parkineo, edit each of these orders, tick "Renvoyer Mail" and save. The customer then gets the confirmation.', 'parking-management');
		if ($payments)
			$lines[] = esc_html(sprintf(__('Email to finish the payment not received, orders: %s.', 'parking-management'), $payments)) . '<br>'
				. esc_html__('Check in parkineo whether they are paid before sending a confirmation.', 'parking-management');
		$reasons = [];
		foreach (array_count_values(array_column($mails, 3)) as $reason => $times)
			$reasons[] = esc_html(self::reason($reason) . " ($times)");
		$lines[] = esc_html__('Why:', 'parking-management') . '<br>' . implode('<br>', $reasons);
		$lines[] = esc_html($sent
			? sprintf(__('An email was sent since the last failure, on %s: sending works again.', 'parking-management'), self::date($sent))
			: sprintf(__('No email was sent since the last failure, on %s: the next ones may fail too.', 'parking-management'), self::date(end($mails)[0])));
		$lines[] = sprintf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=pkmgmt')), esc_html__('Then check the email settings, in the Notification tab of the car park.', 'parking-management'));
		printf(
			'<div class="notice notice-error"><p>%s</p><form method="post" action="%s"><p><input type="hidden" name="action" value="%s"><input type="hidden" name="until" value="%d">%s<button type="submit" class="button">%s</button></p></form></div>',
			implode('</p><p>', $lines),
			esc_url(admin_url('admin-post.php')),
			esc_attr(self::ACTION),
			end($mails)[0],
			wp_nonce_field(self::ACTION, '_wpnonce', true, false),
			esc_html__('Dealt with', 'parking-management')
		);
	}

	/** The button of the notice. */
	public static function settle(): void
	{
		if (!current_user_can('pkmgmt_edit'))
			wp_die(esc_html__('You are not allowed to edit this page.', 'parking-management'), '', ['response' => 403]);
		check_admin_referer(self::ACTION);
		RefusedMails::settle((int)($_POST['until'] ?? 0));
		wp_safe_redirect(wp_get_referer() ?: admin_url());
		exit;
	}

	private static function orders(array $mails, string $email): string
	{
		return implode(', ', array_unique(array_column(array_filter($mails, fn(array $mail): bool => $mail[2] === $email), 1)));
	}

	/** In the time of parkineo, whatever the one of this website. */
	private static function date(int $time): string
	{
		return wp_date('d/m/Y H:i', $time, new DateTimeZone('Europe/Paris'));
	}

	private static function reason(string $reason): string
	{
		return match ($reason) {
			'settings' => __('the email settings of this website are not complete', 'parking-management'),
			'login' => __('the mail server refused the login or the password', 'parking-management'),
			'connection' => __('the mail server could not be reached', 'parking-management'),
			'sender' => __('the mail server refused the address of the sender', 'parking-management'),
			'recipient' => __('the address of the customer was refused, check it in parkineo', 'parking-management'),
			'content' => __('the mail server refused the message', 'parking-management'),
			default => __('unknown reason, see the log of the plugin', 'parking-management'),
		};
	}
}
