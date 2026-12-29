<?php

namespace Notification;

use ParkingManagement\Logger;
use Throwable;

/**
 * The booking emails that did not leave, for the notice in the WordPress admin. Of each: when, which
 * order, which email and why, in our own words. Nothing of the customer, nor of what the mail server
 * answered. Never stops a booking.
 */
class RefusedMails
{
	public const CONFIRMATION = 'confirmation', PAYMENT = 'payment';
	private const OPTION = 'pkmgmt_refused_mails';
	private const KEPT = 50;
	private const DAYS = 90;
	private const NONE = ['mails' => [], 'count' => 0, 'since' => 0, 'sent' => 0];
	/** How the message of Mail begins, and what it means. */
	private const REASONS = [
		'mail is not configured' => 'settings',
		'SMTP Error: Could not authenticate' => 'login',
		'SMTP Error: Could not connect' => 'connection',
		'SMTP connect() failed' => 'connection',
		'The following From address failed' => 'sender',
		'Invalid address:  (From)' => 'sender',
		'Invalid address' => 'recipient',
		'SMTP Error: The following recipients failed' => 'recipient',
		'SMTP Error: data not accepted' => 'content',
	];

	/**
	 * What is still to be dealt with: the last emails, each as [time, order, email, reason], how many
	 * did not leave in all, since when, and when an email last left after them (0: none did).
	 *
	 * @return array{mails: array, count: int, since: int, sent: int}
	 */
	public static function read(): array
	{
		return self::change(fn(array $record): array => $record);
	}

	public static function add(int $order_id, string $email, string $error): void
	{
		$now = time();
		self::change(fn(array $record): array => [
			'mails' => array_slice([...$record['mails'], [$now, $order_id, $email, self::reason($error)]], -self::KEPT),
			'count' => $record['count'] + 1,
			'since' => $record['since'] ?: $now,
			'sent' => 0,
		]);
	}

	/** An email has left: only kept when others did not before. */
	public static function sent(): void
	{
		self::change(fn(array $record): array => $record['mails'] ? array_replace($record, ['sent' => time()]) : $record);
	}

	/** Dealt with, up to the last one that the notice showed: the next ones stay. */
	public static function settle(int $until): void
	{
		self::change(fn(array $record): array => self::after($record, $until));
	}

	private static function change(callable $change): array
	{
		$record = self::NONE;
		try {
			$saved = get_option(self::OPTION);
			$record = $change(self::after(is_array($saved) ? $saved + self::NONE : self::NONE, time() - self::DAYS * 86400));
			if ($record['mails'] ? $record !== $saved && !update_option(self::OPTION, $record, false) : is_array($saved) && !delete_option(self::OPTION))
				Logger::error('refused_mails.save', 'the emails that did not leave could not be saved');
		} catch (Throwable $e) {
			Logger::error('refused_mails.save', Logger::reason($e));
		}
		return $record;
	}

	/** The record without what is not later than $time. */
	private static function after(array $record, int $time): array
	{
		if ($record['since'] > $time)
			return $record;
		$mails = array_values(array_filter($record['mails'], fn(array $mail): bool => $mail[0] > $time));
		return $mails ? ['mails' => $mails, 'count' => count($mails), 'since' => $mails[0][0], 'sent' => $record['sent']] : self::NONE;
	}

	private static function reason(string $error): string
	{
		foreach (self::REASONS as $start => $reason) {
			if (str_starts_with($error, $start))
				return $reason;
		}
		return 'other';
	}
}
