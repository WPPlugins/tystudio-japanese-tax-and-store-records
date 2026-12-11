<?php
/** Review and maintain the purchase tax calendar of this store. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\RatePeriods;
use TYStudio\TaxJP\Adapters\WooCommerce\TaxRateTable;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Http\Request;

/**
 * Every change takes two steps. "Review changes" validates the entry and shows it in words; only the
 * confirmation, bound by its nonce to the calendar revision and to the reviewed values, saves it. The
 * adapter validates the values again and refuses a revision that changed after the review.
 */
final class RatePeriodsPage {
	private const PAGE = 'tytj-purchase-rates';

	/** Values of an entry, in the order the review digest binds them. */
	private const ENTRY = array( 'rate_row', 'from_day', 'until_day', 'percent' );

	public static function menu(): void {
		$title = __( 'Purchase tax calendar', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, 'manage_woocommerce', self::PAGE, array( self::class, 'screen' ) );
	}

	/** The nonce action of the forms that open a review: the entry form and each period's remove button. */
	private static function action( string $revision ): string {
		return 'tytj_purchase_calendar_' . get_current_blog_id() . '_' . $revision;
	}

	/** The nonce action of a confirmation: the reviewed step, the calendar revision and the reviewed values. */
	private static function confirm_action( string $step, string $revision, string $digest ): string {
		return 'tytj_purchase_calendar_' . $step . '_' . get_current_blog_id() . '_' . $revision . '_' . $digest;
	}

	/** @param array<string,string> $entry */
	private static function digest( string $revision, array $entry ): string {
		$values = array( get_current_blog_id(), $revision );
		foreach ( self::ENTRY as $key ) {
			$values[] = $entry[ $key ] ?? '';
		}
		return hash( 'sha256', (string) wp_json_encode( $values ) );
	}

	private static function form( string $revision ): void {
		echo '<form method="post"><input type="hidden" name="revision" value="' . esc_attr( $revision ) . '">';
		wp_nonce_field( self::action( $revision ) );
	}

	/** The values of an entry, read only after the nonce was verified. */
	private static function entry(): array {
		$entry = array();
		foreach ( self::ENTRY as $key ) {
			$entry[ $key ] = Request::token( $key );
		}
		return $entry;
	}

	private static function day( string $day ): bool {
		return 1 === preg_match( '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $day, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * The checks RatePeriods::add() applies, without saving, so the review shows only an entry that can
	 * be saved. Returns the WooCommerce rate ID.
	 */
	private static function validate( string $revision, array $entry ): int {
		$periods = RatePeriods::all();
		if ( ! hash_equals( RatePeriods::revision(), $revision ) ) {
			throw new DomainException( 'stale' );
		}
		if ( ! preg_match( '/\A([1-9][0-9]*)-([a-f0-9]{64})\z/', $entry['rate_row'], $row ) || ! RatePeriods::matches( (int) $row[1], $row[2] ) ) {
			throw new DomainException( 'rate_changed' );
		}
		$from  = $entry['from_day'];
		$until = $entry['until_day'];
		if ( ! self::day( $from ) || ( '' !== $until && ( ! self::day( $until ) || $until <= $from ) ) ) {
			throw new DomainException( 'date' );
		}
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]?|100)\z/', $entry['percent'] ) ) {
			throw new DomainException( 'percent' );
		}
		if ( count( $periods ) >= 200 ) {
			throw new DomainException( 'limit' );
		}
		$id = (int) $row[1];
		foreach ( $periods as $period ) {
			if ( $id === $period['id'] && ( '' === $until || $period['from'] < $until ) && ( '' === $period['until'] || $from < $period['until'] ) ) {
				throw new DomainException( 'overlap' );
			}
		}
		return $id;
	}

	/**
	 * Handle one submitted form. Returns what to show instead of the calendar: a review, or the saved
	 * step ('save' or 'remove'). The step and the revision name the nonce; the nonce is verified before
	 * any other field is read.
	 */
	private static function change(): array|string {
		$step     = Request::key( 'calendar_step' );
		$revision = Request::token( 'revision' );
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $revision ) ) {
			throw new DomainException( 'stale' );
		}
		if ( 'save' === $step || 'remove' === $step ) {
			$digest = Request::key( 'review_digest' );
			if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) || ! Request::verify( self::confirm_action( $step, $revision, $digest ) ) ) {
				throw new DomainException( 'stale' );
			}
			if ( 'remove' === $step ) {
				$key = Request::token( 'remove_period' );
				if ( ! hash_equals( $digest, hash( 'sha256', $revision . '|' . $key ) ) ) {
					throw new DomainException( 'stale' );
				}
				RatePeriods::remove( $key, $revision );
				return $step;
			}
			$entry = self::entry();
			if ( ! hash_equals( $digest, self::digest( $revision, $entry ) ) || ! preg_match( '/\A([1-9][0-9]*)-([a-f0-9]{64})\z/', $entry['rate_row'], $row ) ) {
				throw new DomainException( 'stale' );
			}
			RatePeriods::add( (int) $row[1], $row[2], $entry['from_day'], $entry['until_day'], $entry['percent'], $revision );
			return $step;
		}
		if ( ! Request::verify( self::action( $revision ) ) ) {
			throw new DomainException( 'stale' );
		}
		if ( Request::has( 'remove_period' ) ) {
			$key     = Request::token( 'remove_period' );
			$periods = RatePeriods::all();
			if ( ! hash_equals( RatePeriods::revision(), $revision ) || ! isset( $periods[ $key ] ) ) {
				throw new DomainException( 'stale' );
			}
			return array(
				'remove'   => $key,
				'period'   => $periods[ $key ],
				'revision' => $revision,
			);
		}
		$entry = self::entry();
		$id    = self::validate( $revision, $entry );
		return array(
			'id'       => $id,
			'entry'    => $entry,
			'revision' => $revision,
		);
	}

	private static function message( DomainException $error ): string {
		return match ( $error->getMessage() ) {
			'date' => __( 'Enter valid dates. The return date must follow the start date.', 'tystudio-japanese-tax-and-store-records' ),
			'percent' => __( 'Enter a whole percentage between 0 and 100.', 'tystudio-japanese-tax-and-store-records' ),
			'overlap' => __( 'This WooCommerce tax rate already has a period that overlaps these dates. Remove the overlapping period in the list below, or change the dates.', 'tystudio-japanese-tax-and-store-records' ),
			'limit' => __( 'The tax calendar holds up to 200 periods.', 'tystudio-japanese-tax-and-store-records' ),
			'rate_changed' => __( 'The selected WooCommerce rate or its locations changed. Review the current row.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Reload the calendar and review the current values before saving.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	public static function screen(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission, or this page has expired. Reopen the screen and try again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Purchase tax calendar', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Enter a rate confirmed by your store. New purchases use it from midnight in Japan. The original WooCommerce row and existing payments are preserved.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$kept = array();
		try {
			if ( Request::submitted() ) {
				try {
					if ( ! Request::posted() ) {
						throw new DomainException( 'stale' );
					}
					$result = self::change();
					if ( is_array( $result ) ) {
						self::review( $result );
						echo '</div>';
						return;
					}
					$saved = 'remove' === $result ? __( 'The period was removed from the purchase tax calendar.', 'tystudio-japanese-tax-and-store-records' ) : __( 'Purchase tax calendar saved.', 'tystudio-japanese-tax-and-store-records' );
					echo '<p role="status">' . esc_html( $saved ) . '</p>';
				} catch ( DomainException $error ) {
					echo '<p role="alert">' . esc_html( self::message( $error ) ) . '</p>';
					// A refused entry with a valid nonce is shown again in the form, so it can be corrected.
					if ( Request::verify( self::action( Request::token( 'revision' ) ) ) && ! Request::has( 'remove_period' ) ) {
						$kept = self::entry();
					}
				}
			}
			$revision = RatePeriods::revision();
			self::listing( $revision );
			$classes = TaxRateTable::classes();
			// A tax class slug is percent-encoded for Japanese names. It selects a class only by an exact match below.
			// Without the field the standard rates are shown; a refused value selects nothing.
			$slug = Request::has( 'tax_class', Request::QUERY ) ? Request::slug( 'tax_class', Request::QUERY ) : '';
			echo '<h2>' . esc_html__( 'Register a period', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
			echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><label>' . esc_html__( 'Tax class', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="tax_class">';
			foreach ( $classes as $value => $label ) {
				echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, (string) $slug, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label> <button class="button">' . esc_html__( 'Show tax rates', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
			if ( null !== $slug && isset( $classes[ $slug ] ) ) {
				self::editor( $revision, TaxRateTable::records( $wpdb, $slug, $classes[ $slug ] ), (string) $classes[ $slug ], $kept );
			}
		} catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The complete tax rate table could not be read. Check the store database and try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		echo '</div>';
	}

	/** The URL of this screen, keeping the selected tax class. */
	private static function url(): string {
		$url  = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		$slug = Request::has( 'tax_class', Request::QUERY ) ? Request::slug( 'tax_class', Request::QUERY ) : null;
		return null === $slug ? $url : add_query_arg( 'tax_class', rawurlencode( $slug ), $url );
	}

	/** A WooCommerce percentage without trailing zeros: "8.0000" becomes "8", "2.5000" becomes "2.5". */
	private static function percent( string $rate ): string {
		return str_contains( $rate, '.' ) ? rtrim( rtrim( $rate, '0' ), '.' ) : $rate;
	}

	/**
	 * The current rows of the given WooCommerce rates, read per tax class with their locations, and the
	 * class names. A rate that no longer exists is missing from the result.
	 *
	 * @param list<int> $ids
	 * @return array{0: array<int,array>, 1: array<string,string>}
	 */
	private static function rows( array $ids ): array {
		global $wpdb;
		$classes = TaxRateTable::classes();
		$groups  = array();
		$rows    = array();
		foreach ( array_unique( $ids ) as $id ) {
			$base = \WC_Tax::_get_tax_rate( $id );
			if ( ! is_array( $base ) || ! isset( $base['tax_rate_class'] ) ) {
				continue;
			}
			$groups[ (string) $base['tax_rate_class'] ][] = $id;
			// Without locations, used when the class cannot be read in full.
			$rows[ $id ] = array( (string) $base['tax_rate_country'], (string) $base['tax_rate_state'], '', '', (string) $base['tax_rate'], (string) $base['tax_rate_name'], '', '', '', (string) $base['tax_rate_class'] );
		}
		foreach ( $groups as $slug => $wanted ) {
			if ( ! isset( $classes[ $slug ] ) ) {
				continue;
			}
			try {
				$records = TaxRateTable::records( $wpdb, $slug, $classes[ $slug ] );
			} catch ( Throwable $error ) {
				continue;
			}
			foreach ( $wanted as $id ) {
				if ( isset( $records[ $id ]['row'] ) ) {
					$rows[ $id ] = $records[ $id ]['row'];
				}
			}
		}
		return array( $rows, $classes );
	}

	/** Where a WooCommerce rate applies: country, state, and any postcodes or cities, shortened. */
	private static function place( array $row ): string {
		$country = (string) $row[0];
		if ( '' === $country ) {
			$place = __( 'All countries', 'tystudio-japanese-tax-and-store-records' );
		} else {
			$countries = function_exists( 'WC' ) ? WC()->countries->get_countries() : array();
			$place     = (string) ( $countries[ $country ] ?? $country );
			if ( '' !== (string) $row[1] ) {
				$states = function_exists( 'WC' ) ? WC()->countries->get_states( $country ) : array();
				$place .= ' ' . ( is_array( $states ) && isset( $states[ $row[1] ] ) ? (string) $states[ $row[1] ] : (string) $row[1] );
			}
		}
		$areas = trim( implode( ' ', array_filter( array( (string) $row[2], (string) $row[3] ), static fn( string $area ): bool => '' !== $area ) ) );
		if ( '' !== $areas ) {
			$place .= ' ' . mb_strimwidth( $areas, 0, 40, '…', 'UTF-8' );
		}
		return $place;
	}

	private static function name( array $row ): string {
		return '' === (string) $row[5] ? __( 'Unnamed tax rate', 'tystudio-japanese-tax-and-store-records' ) : (string) $row[5];
	}

	/** A WooCommerce rate in words, for example "消費税 (軽減) 8% (日本・軽減税率)". */
	private static function describe( array $row, array $classes ): string {
		$class = (string) ( $classes[ (string) $row[9] ] ?? $row[9] );
		/* translators: 1: WooCommerce tax rate name, 2: its percentage, 3: country and state where it applies, 4: tax class name. */
		return sprintf( __( '%1$s %2$s%% (%3$s, %4$s)', 'tystudio-japanese-tax-and-store-records' ), self::name( $row ), self::percent( (string) $row[4] ), self::place( $row ), $class );
	}

	/** The days of a period as a range of local dates. The stored end is the first day back at the WooCommerce rate. */
	private static function range( string $from, string $until ): string {
		if ( '' === $until ) {
			/* translators: %s: first day of the period in the site's date format. */
			return sprintf( __( 'from %s', 'tystudio-japanese-tax-and-store-records' ), JapanTime::day( $from ) );
		}
		$last = ( new DateTimeImmutable( $until, new DateTimeZone( 'Asia/Tokyo' ) ) )->modify( '-1 day' )->format( 'Y-m-d' );
		/* translators: 1: first day of the period, 2: last day of the period, both in the site's date format. */
		return sprintf( __( '%1$s to %2$s', 'tystudio-japanese-tax-and-store-records' ), JapanTime::day( $from ), JapanTime::day( $last ) );
	}

	/** A registered period in words, for example "消費税 (軽減) 8% → 0% (2027年4月1日〜2029年3月31日)". */
	private static function period( array $period, ?array $row ): string {
		$range = self::range( (string) $period['from'], (string) $period['until'] );
		if ( null === $row ) {
			/* translators: 1: purchase percentage, 2: dates of the period. */
			return sprintf( __( 'Deleted WooCommerce tax rate → %1$d%% (%2$s)', 'tystudio-japanese-tax-and-store-records' ), (int) $period['percent'], $range );
		}
		/* translators: 1: WooCommerce tax rate name, 2: its WooCommerce percentage, 3: purchase percentage, 4: dates of the period. */
		return sprintf( __( '%1$s %2$s%% → %3$d%%, %4$s', 'tystudio-japanese-tax-and-store-records' ), self::name( $row ), self::percent( (string) $row[4] ), (int) $period['percent'], $range );
	}

	private static function listing( string $revision ): void {
		echo '<h2>' . esc_html__( 'Registered periods', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		$periods = RatePeriods::all();
		if ( ! $periods ) {
			echo '<p>' . esc_html__( 'No purchase tax periods are registered.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		uasort( $periods, static fn( $a, $b ) => $a['from'] <=> $b['from'] );
		list( $rows ) = self::rows( array_map( 'intval', array_column( $periods, 'id' ) ) );
		echo '<ul>';
		foreach ( $periods as $key => $period ) {
			echo '<li>';
			self::form( $revision );
			echo '<span>' . esc_html( self::period( $period, $rows[ (int) $period['id'] ] ?? null ) ) . '</span> ';
			if ( ! RatePeriods::matches( $period['id'], $period['signature'] ) ) {
				echo '<strong>' . esc_html__( 'Suspended because the WooCommerce row changed.', 'tystudio-japanese-tax-and-store-records' ) . '</strong> ';
			}
			echo '<button class="button" name="remove_period" value="' . esc_attr( $key ) . '">' . esc_html__( 'Remove period', 'tystudio-japanese-tax-and-store-records' ) . '</button></form></li>';
		}
		echo '</ul>';
	}

	/**
	 * What the shop must know before a change of the calendar is saved. $changes is false when the entry
	 * cannot change the tax at checkout: the same rate as the WooCommerce rate, or a period already over.
	 */
	private static function warnings( bool $changes ): void {
		if ( $changes ) {
			echo '<p><strong>' . esc_html__( 'Registering this period changes the tax charged to customers at checkout.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p>';
		}
		try {
			$bill = 'bill' === LawPack::bundled()->status;
		} catch ( \InvalidArgumentException $error ) {
			$bill = false; // LawPackNotice reports a bundled pack that cannot be read.
		}
		if ( $bill ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The rates in the bundled law pack are at the bill stage and have not been enacted. Register this period only after your store has confirmed the rate.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
		}
	}

	/** The review step: the validated entry in words, then the confirmation that saves it. */
	private static function review( array $review ): void {
		$revision = $review['revision'];
		echo '<h2>' . esc_html__( 'Review your changes', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		if ( isset( $review['remove'] ) ) {
			$period       = $review['period'];
			list( $rows ) = self::rows( array( (int) $period['id'] ) );
			$digest       = hash( 'sha256', $revision . '|' . $review['remove'] );
			echo '<p>' . esc_html( self::period( $period, $rows[ (int) $period['id'] ] ?? null ) ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Removing this period changes the tax charged to customers at checkout on those dates back to the WooCommerce rate.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p>';
			echo '<form method="post"><input type="hidden" name="calendar_step" value="remove"><input type="hidden" name="revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="review_digest" value="' . esc_attr( $digest ) . '"><input type="hidden" name="remove_period" value="' . esc_attr( $review['remove'] ) . '">';
			wp_nonce_field( self::confirm_action( 'remove', $revision, $digest ) );
			echo '<p><button class="button button-primary">' . esc_html__( 'Confirm and remove', 'tystudio-japanese-tax-and-store-records' ) . '</button> <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Return to the calendar', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></form>';
			return;
		}
		$entry                  = $review['entry'];
		list( $rows, $classes ) = self::rows( array( $review['id'] ) );
		$row                    = $rows[ $review['id'] ] ?? null;
		// The calendar accepts these entries; the review says plainly what they do at checkout.
		$same  = null !== $row && self::percent( (string) $row[4] ) === $entry['percent'];
		$today = ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
		$ended = '' !== $entry['until_day'] && $entry['until_day'] <= $today;
		echo '<dl>';
		if ( null !== $row ) {
			echo '<dt>' . esc_html__( 'WooCommerce tax rate', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( self::describe( $row, $classes ) ) . '</dd>';
			$rate = $same ? $entry['percent'] . '%' : self::percent( (string) $row[4] ) . '% → ' . $entry['percent'] . '%';
			echo '<dt>' . esc_html__( 'Purchase rate', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $rate ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'First day in Japan', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( JapanTime::day( $entry['from_day'] ) ) . '</dd>';
		$until = '' === $entry['until_day'] ? __( 'No end date', 'tystudio-japanese-tax-and-store-records' ) : JapanTime::day( $entry['until_day'] );
		echo '<dt>' . esc_html__( 'First day back at the original rate', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $until ) . '</dd></dl>';
		if ( $ended ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'This period has already ended. It does not change the tax of new purchases, and orders already paid are not changed.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p></div>';
		} elseif ( $entry['from_day'] <= $today ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'The first day is today or earlier. The rate applies to new purchases as soon as you save it. Orders already paid are not changed.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p></div>';
		}
		if ( $same ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'The purchase rate is the same as the WooCommerce rate. Purchases are taxed at the same rate as now, so nothing changes at checkout.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p></div>';
		}
		self::warnings( ! $same && ! $ended );
		$digest = self::digest( $revision, $entry );
		echo '<form method="post"><input type="hidden" name="calendar_step" value="save"><input type="hidden" name="revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="review_digest" value="' . esc_attr( $digest ) . '">';
		foreach ( self::ENTRY as $key ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $entry[ $key ] ) . '">';
		}
		wp_nonce_field( self::confirm_action( 'save', $revision, $digest ) );
		echo '<p><button class="button button-primary">' . esc_html__( 'Confirm and save', 'tystudio-japanese-tax-and-store-records' ) . '</button> <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Return to the calendar', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></form>';
	}

	/** @param array<string,string> $kept An entry that was refused, shown again for correction. */
	private static function editor( string $revision, array $records, string $class, array $kept ): void {
		if ( ! $records ) {
			echo '<p>' . esc_html__( 'Add a WooCommerce tax rate to this class before registering a period.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		$value = static fn( string $key ): string => $kept[ $key ] ?? '';
		self::form( $revision );
		echo '<p><label>' . esc_html__( 'WooCommerce tax rate', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="rate_row" required>';
		foreach ( $records as $id => $record ) {
			$row    = $record['row'];
			$option = $id . '-' . $record['signature'];
			echo '<option value="' . esc_attr( $option ) . '"' . selected( $option, $value( 'rate_row' ), false ) . '>' . esc_html( self::describe( $row, array( (string) $row[9] => $class ) ) ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html__( 'Purchase rate (%)', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="number" name="percent" min="0" max="100" step="1" required value="' . esc_attr( $value( 'percent' ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'First day in Japan', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="date" name="from_day" required value="' . esc_attr( $value( 'from_day' ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'First day back at the original rate (optional)', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="date" name="until_day" value="' . esc_attr( $value( 'until_day' ) ) . '"></label></p>';
		echo '<button class="button button-primary">' . esc_html__( 'Review changes', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}
}
