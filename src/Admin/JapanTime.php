<?php
/**
 * Display of stored UTC times and calendar days in Japan time.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;

final class JapanTime {
	/**
	 * A stored UTC time ('Y-m-d H:i:s') as Japan time for a screen, for example "2026年12月6日 18:55" in
	 * Japanese and "2026-12-06 18:55" in an untranslated language. Stored values, hashes and exports
	 * keep UTC; this is for display only. A value in another form is returned unchanged.
	 */
	public static function format( mixed $utc ): string {
		$text = is_scalar( $utc ) ? (string) $utc : '';
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $text, new DateTimeZone( 'UTC' ) );
		if ( false === $time || $time->format( 'Y-m-d H:i:s' ) !== $text ) {
			return $text;
		}
		$local = $time->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) );
		$day   = self::pattern();
		return ( null === $day ? $local->format( 'Y-m-d' ) : sprintf( $day, $local->format( 'Y' ), $local->format( 'n' ), $local->format( 'j' ) ) ) . ' ' . $local->format( 'H:i' );
	}

	/**
	 * A calendar day in Japan ('Y-m-d') for a screen. A language that translates the date pattern of
	 * documents writes it with that pattern, for example "2027年4月1日" in Japanese, whatever date format
	 * the site was installed with; otherwise the site's date format is used. A value in another form is
	 * returned unchanged.
	 */
	public static function day( mixed $day ): string {
		$text = is_scalar( $day ) ? (string) $day : '';
		$zone = new DateTimeZone( 'Asia/Tokyo' );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $text, $zone );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $text ) {
			return $text;
		}
		$pattern = self::pattern();
		if ( null !== $pattern ) {
			return sprintf( $pattern, $date->format( 'Y' ), $date->format( 'n' ), $date->format( 'j' ) );
		}
		$format = get_option( 'date_format' );
		$local  = wp_date( is_string( $format ) && '' !== $format ? $format : 'Y-m-d', $date->getTimestamp(), $zone );
		return is_string( $local ) ? $local : $text;
	}

	/**
	 * A calendar month in Japan ('Y-m') for a screen, for example "2026年12月" in Japanese and "2026-12"
	 * in an untranslated language. A value in another form is returned unchanged.
	 */
	public static function month( mixed $month ): string {
		$text = is_scalar( $month ) ? (string) $month : '';
		if ( 1 !== preg_match( '/\A([1-9][0-9]{3})-(0[1-9]|1[0-2])\z/', $text, $parts ) ) {
			return $text;
		}
		/* translators: A month shown on screens. 1: year, 2: month, each as a number. */
		$pattern = _x( '%1$s-%2$s', 'screen month', 'tystudio-japanese-tax-and-store-records' );
		// A translation with other placeholders than the two supplied would stop the screen, so it is not used.
		if ( '%1$s-%2$s' === $pattern || 1 !== preg_match( '/\A(?:[^%]|%%|%[12]\$s)*\z/', $pattern ) ) {
			return $text;
		}
		return sprintf( $pattern, $parts[1], (string) (int) $parts[2] );
	}

	/**
	 * The translated date pattern of documents, with year, month and day as numbers, or null when the
	 * site language does not translate it. A translation with other placeholders than year, month and
	 * day would stop the screen, so it counts as not translated.
	 */
	private static function pattern(): ?string {
		/* translators: A date printed on documents. 1: year, 2: month, 3: day of the month, each as a number. */
		$pattern = _x( '%1$s-%2$s-%3$s', 'document date', 'tystudio-japanese-tax-and-store-records' );
		return '%1$s-%2$s-%3$s' === $pattern || 1 !== preg_match( '/\A(?:[^%]|%%|%[1-3]\$s)*\z/', $pattern ) ? null : $pattern;
	}
}
