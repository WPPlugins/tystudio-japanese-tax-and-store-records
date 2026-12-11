<?php
/** Site settings for Japanese checkout and onboarding. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Japan;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Core\Clock;

final class Settings {
	public const INDUSTRIES       = array( 'retail', 'dining', 'mail_order', 'subscription', 'no_ec' );
	public const VIRTUAL_FIELDS   = array( 'postcode', 'state', 'city', 'address_1', 'address_2', 'phone' );
	public const CHECKOUT_CHOICES = array( 'require_delivery_date', 'require_delivery_time', 'japanese_date_labels', 'split_furigana' );

	public static function defaults(): array {
		return array(
			'step'                  => 1,
			'industry'              => 'retail',
			'checkout'              => false,
			'delivery'              => false,
			'closed'                => array(),
			'slots'                 => array(),
			'notice'                => false,
			'mail'                  => false,
			'lead_days'             => 0,
			'window_days'           => 0,
			'cutoff'                => '',
			'closed_weekdays'       => array(),
			'virtual_fields'        => array(),
			'require_delivery_date' => false,
			'require_delivery_time' => false,
			'japanese_date_labels'  => false,
			'split_furigana'        => false,
			'seen'                  => '',
			'pending'               => '',
			'complete'              => false,
			'intro_closed'          => false,
		);
	}

	public static function propose( array $state, int $step, array $form ): array {
		if ( 1 === $step ) {
			if ( ! in_array( $form['industry'] ?? null, self::INDUSTRIES, true ) ) {
				throw new DomainException( 'industry' );
			}
			$state['industry'] = $form['industry'];
		} elseif ( 2 === $step ) {
			if ( isset( $form['checkout_choices'] ) ) {
				foreach ( self::CHECKOUT_CHOICES as $key ) {
					$state[ $key ] = self::enabled( $form, $key ); }
			}
			if ( isset( $form['virtual_controls'] ) ) {
				$selected = $form['virtual_fields'] ?? array();
				if ( ! is_array( $selected ) || count( $selected ) > count( self::VIRTUAL_FIELDS ) ) {
					throw new DomainException( 'virtual_fields' ); }
				foreach ( $selected as $key ) {
					if ( ! in_array( $key, self::VIRTUAL_FIELDS, true ) ) {
						throw new DomainException( 'virtual_fields' ); }
				}
				$state['virtual_fields'] = array_values( array_intersect( self::VIRTUAL_FIELDS, $selected ) );
			}
			$state['checkout'] = self::enabled( $form, 'checkout' );
			$state['delivery'] = self::enabled( $form, 'delivery' );
			$state['closed']   = self::closure_days( self::lines( $form, 'closed', 366 ) );
			$state['slots']    = self::lines( $form, 'slots', 24 );
			foreach ( $state['slots'] as $slot ) {
				if ( ! preg_match( '/\A[^<>\p{C}]{1,48}\z/u', $slot ) ) {
					throw new DomainException( 'slot' ); }
			}
			if ( isset( $form['delivery_calendar'] ) || array_intersect_key( $form, array_flip( array( 'lead_days', 'window_days', 'cutoff' ) ) ) ) {
				foreach ( array( 'lead_days', 'window_days' ) as $key ) {
					$value = $form[ $key ] ?? '';
					if ( ! is_string( $value ) || ( '' !== $value && ( ! preg_match( '/\A(?:0|[1-9][0-9]{0,2})\z/D', $value ) || (int) $value > 366 ) ) ) {
						throw new DomainException( 'date' );
					}
					$state[ $key ] = (int) $value;
				}
				$cutoff = $form['cutoff'] ?? '';
				if ( ! is_string( $cutoff ) || ( '' !== $cutoff && ! preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $cutoff ) ) ) {
					throw new DomainException( 'date' ); }
				$state['cutoff']          = $cutoff;
				$state['closed_weekdays'] = array();
				for ( $n = 0; $n < 7; ++$n ) {
					if ( self::enabled( $form, 'closed_weekday_' . $n ) ) {
						$state['closed_weekdays'][] = $n; }
				}
				if ( 7 === count( $state['closed_weekdays'] ) ) {
					throw new DomainException( 'date' ); }
			}
		} elseif ( 3 === $step ) {
			$state['notice']   = self::enabled( $form, 'notice' );
			$state['mail']     = self::enabled( $form, 'mail' );
			$state['complete'] = true;
			if ( ! $state['notice'] ) {
				$state['pending'] = ''; }
		} else {
			throw new DomainException( 'step' );
		}
		$state['step'] = min( 3, $step + 1 );
		return $state;
	}

	private static function first_delivery_day( array $state, Clock $clock ): \DateTimeImmutable {
		$now    = $clock->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) );
		$days   = (int) ( $state['lead_days'] ?? 0 );
		$cutoff = $state['cutoff'] ?? '';
		if ( '' !== $cutoff && $now->format( 'H:i' ) >= $cutoff ) {
			++$days; }
		return $now->setTime( 0, 0 )->modify( '+' . $days . ' days' );
	}

	/** The earliest date a customer can request, Y-m-d in Japan time. Closed days are checked separately. */
	public static function firstDeliveryDay( array $state, Clock $clock ): string {
		return self::first_delivery_day( $state, $clock )->format( 'Y-m-d' );
	}

	public static function availableDate( string $day, array $closed, Clock $clock, array $state = array() ): bool {
		if ( ! self::date( $day ) || in_array( $day, $closed, true ) ) {
			return false; }
		$first     = self::first_delivery_day( $state, $clock );
		$requested = new \DateTimeImmutable( $day, $first->getTimezone() );
		$window    = (int) ( $state['window_days'] ?? 0 );
		return $requested >= $first && ( 0 === $window || $requested < $first->modify( '+' . $window . ' days' ) ) &&
			! in_array( (int) $requested->format( 'w' ), $state['closed_weekdays'] ?? array(), true );
	}

	/** An unrestricted end date keeps the date input. A bounded window offers only eligible dates. */
	public static function deliveryDates( array $state, Clock $clock ): ?array {
		$window = (int) ( $state['window_days'] ?? 0 );
		if ( $window < 1 || $window > 366 ) {
			return null; }
		$dates = array();
		$day   = self::first_delivery_day( $state, $clock );
		for ( $i = 0; $i < $window; ++$i ) {
			$value = $day->format( 'Y-m-d' );
			if ( ! in_array( $value, $state['closed'] ?? array(), true ) && ! in_array( (int) $day->format( 'w' ), $state['closed_weekdays'] ?? array(), true ) ) {
				$dates[] = $value; }
			$day = $day->modify( '+1 day' );
		}
		return $dates;
	}

	private static function date( string $value ): bool {
		return 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/** Keep the published checkout calendar compatible with existing single-date lists. */
	private static function closure_days( array $lines ): array {
		sort( $lines, SORT_STRING );
		$zone = new DateTimeZone( 'Asia/Tokyo' );
		$days = array();
		$last = '';
		foreach ( $lines as $line ) {
			$bounds = preg_split( '/\h*[~～〜]\h*/u', $line );
			if ( false === $bounds || count( $bounds ) > 2 ) {
				throw new DomainException( 'closed' ); }
			$start = $bounds[0];
			$end   = $bounds[1] ?? $start;
			if ( ! self::date( $start ) || ! self::date( $end ) || $end < $start ) {
				throw new DomainException( 'closed' ); }
			if ( $end <= $last ) {
				continue; }
			$day = $start <= $last ? ( new DateTimeImmutable( $last, $zone ) )->modify( '+1 day' ) : new DateTimeImmutable( $start, $zone );
			while ( true ) {
				if ( count( $days ) >= 366 ) {
					throw new DomainException( 'closed' ); }
				$last   = $day->format( 'Y-m-d' );
				$days[] = $last;
				if ( $last === $end ) {
					break; }
				$day = $day->modify( '+1 day' );
			}
		}
		return $days;
	}

	/** Show consecutive stored dates as one editable line in the setup and its preview. */
	public static function closureLines( array $days ): array {
		$zone     = new DateTimeZone( 'Asia/Tokyo' );
		$lines    = array();
		$start    = '';
		$expected = null;
		foreach ( $days as $day ) {
			if ( $day !== $expected ) {
				$start   = $day;
				$lines[] = $day;
			} else {
				$lines[ array_key_last( $lines ) ] = $start . ' ～ ' . $day;
			}
			$expected = self::date( $day ) ? ( new DateTimeImmutable( $day, $zone ) )->modify( '+1 day' )->format( 'Y-m-d' ) : null;
		}
		return $lines;
	}

	private static function enabled( array $form, string $key ): bool {
		if ( ! isset( $form[ $key ] ) ) {
			return false; }
		if ( '1' !== $form[ $key ] ) {
			throw new DomainException( 'checkbox' ); }
		return true;
	}

	private static function lines( array $form, string $key, int $max ): array {
		$raw = $form[ $key ] ?? '';
		if ( is_string( $raw ) && strlen( $raw ) <= 8192 ) {
			$lines = array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) );
			$items = array_values( array_unique( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) ) );
			if ( count( $items ) <= $max ) {
				return $items; }
		}
		if ( 'closed' === $key ) {
			throw new DomainException( 'closed' ); }
		throw new DomainException( 'list' );
	}
}
