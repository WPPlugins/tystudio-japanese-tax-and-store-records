<?php
/**
 * Validated rules and source references for one Japanese tax law pack.
 *
 * Each base_rates category has a base_qa_refs entry. These and the qa_ref
 * fields on individual rules refer to identifiers listed in sources[].qa_refs.
 * A transitional rule applies only to the (category, period_from) pair it
 * names. Periods and display windows are sorted by their inclusive start.
 * All local timestamps use Asia/Tokyo; interval ends are exclusive.
 *
 * Before the first period a category uses its base rate. After a period it
 * uses that period's explicit after.rate and after.unconfirmed, including in
 * a gap before the next period. Categories without periods keep their base.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class LawPack {
	public const STATUSES = array( 'bill', 'enacted', 'in_force' );

	private const CATEGORIES = array( 'standard', 'reduced_food', 'newspaper' );
	private const CUTOFFS    = array(
		'mail_order'   => array( 'terms_before', 'applied_before' ),
		'subscription' => array( 'contract_before', 'paid_before' ),
		'early_hour'   => array( 'until' ),
		'cash_basis'   => array(),
	);

	public readonly string $version;
	public readonly string $status;
	public readonly string $fetchedAt;
	public readonly DateTimeZone $timezone;
	public readonly array $baseRates;
	public readonly array $baseQaRefs;
	public readonly array $periods;
	private readonly array $transitional;
	public readonly array $returns;
	public readonly array $displaySpecial;
	public readonly array $sources;

	/** Read only the file packaged with the plugin. */
	public static function bundled(): self {
		$file = dirname( __DIR__, 2 ) . '/law-packs/jp-ctax.json';
		// Suppress the native path-bearing warning; expose one controlled error to the admin.
		$json = @file_get_contents( $file );
		if ( false === $json ) {
			throw new InvalidArgumentException( 'The bundled law pack could not be read.' );
		}
		return self::fromJson( $json );
	}

	public static function fromJson( string $json ): self {
		try {
			$doc = json_decode( $json, false, 32, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			throw new InvalidArgumentException( 'Invalid law pack JSON.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable for diagnostics, never render it.
		}
		return new self(
			self::record(
				$doc,
				array( 'pack_id', 'version', 'status', 'timezone', 'fetched_at', 'base_rates', 'base_qa_refs', 'periods', 'transitional', 'returns', 'display_special', 'sources' )
			)
		);
	}

	private function __construct( array $doc ) {
		if ( 'jp-ctax' !== $doc['pack_id'] || 'Asia/Tokyo' !== $doc['timezone'] ) {
			throw new InvalidArgumentException( 'Unsupported law pack identity or timezone.' );
		}
		if ( ! is_string( $doc['version'] ) || ! preg_match( '/\A[0-9]{4}\.(?:0?[1-9]|1[0-2])\.(?:0|[1-9][0-9]*)\z/', $doc['version'] ) ) {
			throw new InvalidArgumentException( 'Invalid law pack version.' );
		}
		if ( ! in_array( $doc['status'], self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'Unknown law pack status.' );
		}
		$this->version   = $doc['version'];
		$this->status    = $doc['status'];
		$this->fetchedAt = self::date( $doc['fetched_at'], false );
		$this->timezone  = new DateTimeZone( $doc['timezone'] );

		$this->sources = self::sources( $doc['sources'] );
		$references    = array();
		foreach ( $this->sources as $source ) {
			foreach ( $source['qa_refs'] as $reference ) {
				$references[ $reference ] = true;
			}
		}
		$this->baseRates  = self::record( $doc['base_rates'], self::CATEGORIES );
		$this->baseQaRefs = self::record( $doc['base_qa_refs'], self::CATEGORIES );
		foreach ( self::CATEGORIES as $category ) {
			self::rate( $this->baseRates[ $category ] );
			self::reference( $this->baseQaRefs[ $category ], $references );
		}
		$this->periods        = self::windows( $doc['periods'], $references, true );
		$this->displaySpecial = self::windows( $doc['display_special'], $references, false );
		$this->transitional   = $this->transitions( $doc['transitional'], $references );
		$this->returns        = self::record( $doc['returns'], array( 'use_original_rate', 'qa_ref' ) );
		self::reference( $this->returns['qa_ref'], $references );
		if ( true !== $this->returns['use_original_rate'] ) {
			throw new InvalidArgumentException( 'Unsupported returns policy.' );
		}
	}

	private static function sources( mixed $input ): array {
		$sources = array();
		foreach ( self::items( $input ) as $item ) {
			$source = self::record( $item, array( 'title', 'url', 'qa_refs' ) );
			$url    = $source['url'];
			// The independent rule validator also runs before WordPress loads.
			$parts = is_string( $url ) ? parse_url( $url ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate an absolute URL in the standalone engine.
			if ( ! is_string( $source['title'] ) || '' === trim( $source['title'] ) ||
				! is_string( $url ) || false === filter_var( $url, FILTER_VALIDATE_URL ) ||
				! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? null ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				throw new InvalidArgumentException( 'Invalid source title or HTTPS URL.' );
			}
			$refs = self::items( $source['qa_refs'] );
			if ( array() === $refs ) {
				throw new InvalidArgumentException( 'A source must identify its references.' );
			}
			foreach ( $refs as $reference ) {
				if ( ! is_string( $reference ) || '' === trim( $reference ) ) {
					throw new InvalidArgumentException( 'Invalid source reference.' );
				}
			}
			$sources[] = $source;
		}
		if ( array() === $sources ) {
			throw new InvalidArgumentException( 'At least one source is required.' );
		}
		return $sources;
	}

	/** Intervals are half open. Between intervals the category has a defined base or after rate. */
	private static function windows( mixed $input, array $references, bool $tax_periods ): array {
		$keys = $tax_periods ? array( 'category', 'rate', 'after' ) : array( 'extra_rate' );
		$keys = array_merge( $keys, array( 'from', 'to', 'qa_ref' ) );
		$rows = array();
		foreach ( self::items( $input ) as $item ) {
			$row = self::record( $item, $keys );
			self::date( $row['from'] );
			self::date( $row['to'] );
			if ( $row['from'] >= $row['to'] ) {
				throw new InvalidArgumentException( 'Empty or inverted law pack interval.' );
			}
			self::reference( $row['qa_ref'], $references );
			self::rate( $row[ $tax_periods ? 'rate' : 'extra_rate' ] );
			if ( $tax_periods ) {
				if ( ! in_array( $row['category'], self::CATEGORIES, true ) ) {
					throw new InvalidArgumentException( 'Period category has no base rate.' );
				}
				$row['after'] = self::record( $row['after'], array( 'rate', 'unconfirmed' ) );
				self::rate( $row['after']['rate'] );
				if ( ! is_bool( $row['after']['unconfirmed'] ) ) {
					throw new InvalidArgumentException( 'Invalid post-period confirmation flag.' );
				}
			}
			$rows[] = $row;
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['from'], $b['from'] ) );
		$end = array();
		foreach ( $rows as $row ) {
			$key = $tax_periods ? $row['category'] : 'display';
			if ( isset( $end[ $key ] ) && $row['from'] < $end[ $key ] ) {
				throw new InvalidArgumentException( 'Overlapping law pack intervals.' );
			}
			$end[ $key ] = $row['to'];
		}
		return $rows;
	}

	private function transitions( mixed $input, array $references ): array {
		$ends = array();
		foreach ( $this->periods as $period ) {
			$ends[ $period['category'] ][ $period['from'] ] = $period['to'];
		}
		$rules = array();
		foreach ( self::items( $input ) as $item ) {
			$code = $item instanceof stdClass ? ( $item->code ?? null ) : null;
			if ( ! is_string( $code ) || ! isset( self::CUTOFFS[ $code ] ) ) {
				throw new InvalidArgumentException( 'Unknown transitional rule.' );
			}
			$cutoffs = self::CUTOFFS[ $code ];
			$row     = self::record( $item, array_merge( array( 'code', 'category', 'period_from', 'rate', 'qa_ref' ), $cutoffs ) );
			self::rate( $row['rate'] );
			self::reference( $row['qa_ref'], $references );
			$from = self::date( $row['period_from'] );
			if ( ! is_string( $row['category'] ) || ! isset( $ends[ $row['category'] ][ $from ] ) ) {
				throw new InvalidArgumentException( 'Transitional rule references an unknown tax period.' );
			}
			if ( isset( $rules[ $row['category'] ][ $from ][ $code ] ) ) {
				throw new InvalidArgumentException( 'Duplicate transitional rule for one tax period.' );
			}
			foreach ( $cutoffs as $key ) {
				self::date( $row[ $key ] );
			}
			if ( 2 === count( $cutoffs ) && ( $row[ $cutoffs[0] ] > $row[ $cutoffs[1] ] || $row[ $cutoffs[1] ] > $from ) ) {
				throw new InvalidArgumentException( 'Inverted transitional cutoffs.' );
			}
			if ( 'early_hour' === $code && ( $row['until'] <= $from || $row['until'] > $ends[ $row['category'] ][ $from ] ) ) {
				throw new InvalidArgumentException( 'Early-hour window falls outside its tax period.' );
			}
			$rules[ $row['category'] ][ $from ][ $code ] = $row;
		}
		return $rules;
	}

	/** Look up a rule for one of this pack's validated periods. */
	public function transitionFor( string $code, array $period ): ?array {
		return $this->transitional[ $period['category'] ][ $period['from'] ][ $code ] ?? null;
	}

	/** Keep JSON objects and lists distinct, including an empty object versus an empty list. */
	private static function record( mixed $value, array $keys ): array {
		if ( ! $value instanceof stdClass ) {
			throw new InvalidArgumentException( 'Expected a JSON object.' );
		}
		$fields = get_object_vars( $value );
		if ( count( $keys ) !== count( $fields ) || array_diff( $keys, array_keys( $fields ) ) ) {
			throw new InvalidArgumentException( 'Law pack fields do not match the schema.' );
		}
		return $fields;
	}

	private static function items( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( 'Expected a JSON list.' );
		}
		return $value;
	}

	private static function reference( mixed $value, array $references ): void {
		if ( ! is_string( $value ) || ! isset( $references[ $value ] ) ) {
			throw new InvalidArgumentException( 'Unknown source reference.' );
		}
	}

	private static function rate( mixed $value ): void {
		if ( ! is_int( $value ) || $value < 0 ) {
			throw new InvalidArgumentException( 'Expected a non-negative integer percentage.' );
		}
	}

	private static function date( mixed $value, bool $with_time = true ): string {
		$time = $with_time ? 'T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]' : '';
		if ( ! is_string( $value ) || ! preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})' . $time . '\z/', $value, $parts ) ||
			! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			throw new InvalidArgumentException( 'Invalid local calendar date.' );
		}
		return $value;
	}
}
