<?php
/** Locate visible whole-yen price expressions without rendering markup or shortcodes. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Search;

use DomainException;

final class YenText {
	private const DIGITS   = array(
		'０' => '0',
		'１' => '1',
		'２' => '2',
		'３' => '3',
		'４' => '4',
		'５' => '5',
		'６' => '6',
		'７' => '7',
		'８' => '8',
		'９' => '9',
		'，' => ',',
	);
	private ?string $regex = null;

	public function __construct( private string $mode = 'literal', private string $query = '' ) {
		if ( ! in_array( $mode, array( 'literal', 'regex' ), true ) || strlen( $query ) > 160 || ! preg_match( '//u', $query ) || preg_match( '/[\x00-\x1f\x7f]/', $query ) ) {
			throw new DomainException( 'query' );
		}
		if ( 'regex' === $mode && '' !== $query ) {
			// The pattern sees only the bounded price token. Inline verbs, special
			// groups, backreferences and the delimiter are outside this search syntax.
			if ( str_contains( $query, '~' ) || str_contains( $query, '(?' ) || str_contains( $query, '(*' ) || preg_match( '/\\\\[1-9gkC]/', $query ) ) {
				throw new DomainException( 'query' );
			}
			$this->regex = '~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=64)' . $query . '~u';
			if ( false === @preg_match( $this->regex, '' ) ) {
				throw new DomainException( 'query' );
			}
		}
	}

	public function find( string $text ): array {
		if ( strlen( $text ) > 1048576 || substr_count( $text, '<' ) + substr_count( $text, '[' ) > 10000 || ! preg_match( '//u', $text ) ) {
			throw new DomainException( 'size' );
		}
		// Skip comments, tag attributes, shortcode instructions and noneditorial containers.
		$markup   = '~<!--[\s\S]*?(?:-->|\z)|<(?P<tag>script|style|template|textarea|pre|code|noscript|svg|math)\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>[\s\S]*?(?:</(?P=tag)\s*>|\z)|<[!?/a-z](?:[^>"\']++|"[^"]*"|\'[^\']*\')*+(?:>|\z)|\[[^\]\r\n]*\]~iu';
		$segments = preg_split( $markup, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );
		if ( false === $segments ) {
			throw new DomainException( 'structure' );
		}
		$found = array();
		foreach ( $segments as list( $visible, $start ) ) {
			if ( preg_match( '~<[!?/a-z]~i', $visible ) ) {
				throw new DomainException( 'structure' );
			}
			$pattern = '~(?<![0-9０-９,，.．＋+\-−－万千百億兆¥￥])(?=[¥￥]|[0-9０-９,，]++\h*円)(?:[¥￥]\h*)?(?<digits>[0-9０-９]{1,3}(?:[,，][0-9０-９]{3})++|[0-9０-９]++)(?:\h*円)?+(?![0-9０-９,，.．万千百億兆銭]|[eE][+\-]?[0-9])~u';
			$next    = 0;
			while ( $next < strlen( $visible ) ) {
				$read = preg_match( $pattern, $visible, $price, PREG_OFFSET_CAPTURE, $next );
				if ( false === $read ) {
					throw new DomainException( 'size' );
				}
				if ( 0 === $read ) {
					break;
				}
				$next                    = $price[0][1] + strlen( $price[0][0] );
				list( $digits, $offset ) = $price['digits'];
				$amount                  = ltrim( str_replace( ',', '', strtr( $digits, self::DIGITS ) ), '0' );
				$amount                  = '' === $amount ? '0' : $amount;
				if ( strlen( $digits ) > 65 || strlen( $price[0][0] ) > 192 || strlen( $amount ) > 15 || ! $this->matches( $price[0][0], $amount ) ) {
					continue;
				}
				$begin = $price[0][1];
				$end   = $begin + strlen( $price[0][0] );
				// Clip on UTF-8 boundaries; no optional mbstring extension is required.
				$clip = self::boundary( $visible, $begin - 75 );
				preg_match( '/.{0,18}\z/us', substr( $visible, $clip, $begin - $clip ), $left );
				preg_match( '/\A.{0,18}/us', substr( $visible, $end, self::boundary( $visible, $end + 75 ) - $end ), $right );
				$before = $left[0] ?? '';
				$after  = $right[0] ?? '';
				if ( preg_match( '/[+＋\-−－]\h*\z/u', $before ) ) {
					continue; }
				$found[] = array(
					'offset'  => $start + $offset,
					'digits'  => $digits,
					'amount'  => $amount,
					'tax'     => self::tax( $before, $after ),
					'context' => trim( $before . $price[0][0] . $after ),
				);
				if ( count( $found ) > 1000 ) {
					throw new DomainException( 'size' );
				}
			}
		}
		return $found;
	}

	private static function boundary( string $text, int $offset ): int {
		$offset = min( strlen( $text ), max( 0, $offset ) );
		while ( $offset > 0 && $offset < strlen( $text ) && ( ord( $text[ $offset ] ) & 0xc0 ) === 0x80 ) {
			--$offset;
		}
		return $offset;
	}

	private static function tax( string $before, string $after ): string {
		preg_match( '/\A\h*[（(]?\h*(税込(?:み)?|税抜(?:き)?)/u', $after, $post );
		preg_match( '/(?:\A|[、。:：])\h*(税込(?:み)?|税抜(?:き)?)\h*[:：]?\h*\z/u', $before, $pre );
		$labels = array_unique( array_map( static fn( $word ) => str_starts_with( $word, '税込' ) ? 'inclusive' : 'exclusive', array_filter( array( $pre[1] ?? '', $post[1] ?? '' ) ) ) );
		return 1 === count( $labels ) ? reset( $labels ) : 'unknown';
	}

	private function matches( string $token, string $amount ): bool {
		if ( '' === $this->query ) {
			return true;
		}
		if ( null === $this->regex ) {
			return str_contains( $token, $this->query ) || str_contains( $amount, $this->query );
		}
		$result = @preg_match( $this->regex, $token );
		if ( false === $result ) {
			throw new DomainException( 'query' );
		}
		return 1 === $result;
	}

	public function replace( string $text, array $changes ): string {
		$matches = $this->find( $text );
		foreach ( $changes as $index => $value ) {
			if ( ! is_int( $index ) || ! isset( $matches[ $index ] ) || ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,14})\z/', $value ) ) {
				throw new DomainException( 'amount' );
			}
		}
		ksort( $changes, SORT_NUMERIC );
		$parts  = array();
		$offset = 0;
		foreach ( $changes as $index => $value ) {
			$m = $matches[ $index ];
			if ( str_contains( $m['digits'], ',' ) || str_contains( $m['digits'], '，' ) ) {
				$value = preg_replace( '/\B(?=(?:[0-9]{3})+\z)/', ',', $value );
			}
			if ( preg_match( '/[０-９]/u', $m['digits'] ) ) {
				$value = strtr( $value, array_flip( self::DIGITS ) );
			}
			$parts[] = substr( $text, $offset, $m['offset'] - $offset );
			$parts[] = $value;
			$offset  = $m['offset'] + strlen( $m['digits'] );
		}
		$parts[] = substr( $text, $offset );
		return implode( '', $parts );
	}
}
