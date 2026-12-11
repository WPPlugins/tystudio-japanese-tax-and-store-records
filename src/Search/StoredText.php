<?php
/** Edit scalar text and inert PHP-serialized arrays without instantiating PHP objects. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Search;

use DomainException;

final class StoredText {
	private array $locations = array();
	private array $leaves    = array();
	private int $nodes       = 0;
	private int $cursor      = 0;

	public function __construct( private string $raw, private YenText $search, private string $source = '' ) {
		if ( strlen( $raw ) > 1048576 || ! preg_match( '//u', $raw ) || str_contains( $raw, "\0" ) ) {
			throw new DomainException( 'size' );
		}
		if ( self::encoded( $raw ) ) {
			$this->parse( array() );
			if ( strlen( $raw ) !== $this->cursor ) {
				throw new DomainException( 'structure' );
			}
		} elseif ( ! str_starts_with( $source, 'widget_' ) ) {
			$this->leaf( 0, strlen( $raw ), $raw, false );
		} else {
			throw new DomainException( 'structure' );
		}
	}

	public function matches(): array {
		return $this->locations;
	}

	private static function encoded( string $value ): bool {
		return 1 === preg_match( '/\A(?:[aOsibdCREr]:|N;)/', $value );
	}

	private function parse( array $path, bool $key = false ): int|string|null {
		if ( ++$this->nodes > 15000 || count( $path ) > 32 || ! isset( $this->raw[ $this->cursor ] ) ) {
			throw new DomainException( 'structure' );
		}
		$start = $this->cursor;
		if ( preg_match( '/\Gs:([0-9]{1,7}):"/', $this->raw, $match, 0, $start ) ) {
			$length       = (int) $match[1];
			$data         = $start + strlen( $match[0] );
			$this->cursor = $data + $length + 2;
			if ( $this->cursor > strlen( $this->raw ) || '";' !== substr( $this->raw, $data + $length, 2 ) ) {
				throw new DomainException( 'structure' );
			}
			$value = substr( $this->raw, $data, $length );
			if ( $key ) {
				return $value;
			}
			if ( $this->editable( $path ) ) {
				$this->leaf( $start, $this->cursor - $start, $value, true );
			}
			return null;
		}
		if ( preg_match( '/\Gi:(-?(?:0|[1-9][0-9]*));/', $this->raw, $match, 0, $start ) ) {
			if ( (string) (int) $match[1] !== $match[1] ) {
				throw new DomainException( 'structure' );
			}
			$this->cursor += strlen( $match[0] );
			return (int) $match[1];
		}
		if ( ! $key && preg_match( '/\Ga:([0-9]{1,5}):\{/', $this->raw, $match, 0, $start ) ) {
			$this->cursor += strlen( $match[0] );
			$keys          = array();
			for ( $i = 0; $i < (int) $match[1]; ++$i ) {
				$index = $this->parse( $path, true );
				if ( isset( $keys[ $index ] ) ) {
					throw new DomainException( 'structure' );
				}
				$keys[ $index ] = true;
				$this->parse( array_merge( $path, array( $index ) ) );
			}
			if ( '}' !== ( $this->raw[ $this->cursor++ ] ?? null ) ) {
				throw new DomainException( 'structure' );
			}
			return null;
		}
		if ( ! $key && preg_match( '/\G(?:N;|b:[01];|d:(?:-?(?:INF|[0-9]+(?:\.[0-9]+)?(?:E[+-]?[0-9]+)?)|NAN);)/', $this->raw, $match, 0, $start ) ) {
			$this->cursor += strlen( $match[0] );
			return null;
		}
		// Objects, references, enums and unsupported tokens are never evaluated or expanded.
		throw new DomainException( 'structure' );
	}

	private function editable( array $path ): bool {
		if ( in_array( $this->source, array( 'display_price', 'price_text' ), true ) ) {
			// Custom fields sometimes mix public captions with internal settings.
			foreach ( $path as $key ) {
				if ( ! is_int( $key ) && ! in_array( $key, array( 'label', 'labels', 'price', 'prices', 'title', 'text', 'value', 'amount', 'description' ), true ) ) {
					return false; }
			}
			return true;
		}
		if ( ! str_starts_with( $this->source, 'widget_' ) ) {
			return true;
		}
		$fields = 'widget_text' === $this->source ? array( 'title', 'text' ) : array( 'title', 'content' );
		return 2 === count( $path ) && is_int( $path[0] ) && in_array( $path[1], $fields, true );
	}

	private function leaf( int $start, int $length, string $value, bool $serialized ): void {
		if ( self::encoded( $value ) || preg_match( '/\A\s*(?:\{|\[\s*[{"\[])/', $value ) ) {
			throw new DomainException( 'structure' );
		}
		$matches = $this->search->find( $value );
		if ( ! $matches ) {
			return;
		}
		$first = count( $this->locations );
		if ( $first + count( $matches ) > 1000 ) {
			throw new DomainException( 'size' );
		}
		foreach ( $matches as $match ) {
			$this->locations[] = array_intersect_key(
				$match,
				array(
					'amount'  => true,
					'tax'     => true,
					'context' => true,
				)
			);
		}
		$this->leaves[] = array( $start, $length, $value, $serialized, $first, count( $matches ) );
	}

	public function replace( array $changes ): string {
		foreach ( $changes as $index => $amount ) {
			if ( ! is_int( $index ) || ! isset( $this->locations[ $index ] ) ) {
				throw new DomainException( 'amount' );
			}
		}
		$parts  = array();
		$offset = 0;
		foreach ( $this->leaves as list( $start, $len, $value, $serialized, $first, $count ) ) {
			$local = array();
			for ( $i = 0; $i < $count; ++$i ) {
				if ( array_key_exists( $first + $i, $changes ) ) {
					$local[ $i ] = $changes[ $first + $i ];
				}
			}
			if ( $local ) {
				$updated = $this->search->replace( $value, $local );
				$parts[] = substr( $this->raw, $offset, $start - $offset );
				$parts[] = $serialized ? serialize( $updated ) : $updated;
				$offset  = $start + $len;
			}
		}
		$parts[] = substr( $this->raw, $offset );
		return implode( '', $parts );
	}
}
