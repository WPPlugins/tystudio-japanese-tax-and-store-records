<?php
/** Parse merchant arithmetic with exact integer fractions and bounded recursion. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Price;

use DomainException;

final class PriceFormula {
	private int $index    = 0;
	private array $tokens = array();

	private function __construct( string $formula, private int $price ) {
		$formula = trim( $formula );
		if ( '' === $formula || strlen( $formula ) > 256 ) {
			throw new DomainException( 'formula' );
		}
		$offset = 0;
		while ( $offset < strlen( $formula ) ) {
			if ( ! preg_match( '/\G\s*([0-9]+(?:\.[0-9]+)?|[a-z]+|[()+*\/-])/', $formula, $match, 0, $offset ) ) {
				throw new DomainException( 'formula' );
			}
			$this->tokens[] = $match[1];
			$offset        += strlen( $match[0] );
		}
	}

	/**
	 * Whether the text uses only the formula vocabulary: numbers, price, floor, round, ceil, brackets,
	 * the four operators and spaces, within 256 bytes. The grammar is checked later by calculate().
	 */
	public static function wellFormed( string $formula ): bool {
		if ( '' === trim( $formula ) || strlen( $formula ) > 256 ) {
			return false;
		}
		$offset = 0;
		while ( $offset < strlen( $formula ) ) {
			if ( ! preg_match( '/\G *([0-9]+(?:\.[0-9]+)?|[a-z]+|[()+*\/-]) */', $formula, $match, 0, $offset )
				|| ( ctype_alpha( $match[1] ) && ! in_array( $match[1], array( 'price', 'floor', 'round', 'ceil' ), true ) ) ) {
				return false;
			}
			$offset += strlen( $match[0] );
		}
		return true;
	}

	public static function calculate( string $formula, int $price, string $round, int $step ): int {
		if ( $price < 0 || ! in_array( $round, array( 'floor', 'half_up', 'ceil' ), true ) || ! in_array( $step, array( 1, 10, 100 ), true ) ) {
			throw new DomainException( 'formula' );
		}
		$parser = new self( $formula, $price );
		$value  = $parser->expression( 0, 0 );
		if ( count( $parser->tokens ) !== $parser->index || $value[0] < 0 ) {
			throw new DomainException( 'formula' );
		}
		$units  = self::multiply( $value, array( 1, $step ) );
		$result = self::product( self::rounded( $units, $round ), $step );
		if ( $result > 999999999999999 ) {
			throw new DomainException( 'formula' );
		}
		return $result;
	}

	/** @return array{int,int} Reduced numerator and positive denominator. */
	private function expression( int $precedence, int $depth ): array {
		if ( $depth > 24 ) {
			throw new DomainException( 'formula' ); }
		$token = $this->tokens[ $this->index++ ] ?? '';
		if ( '(' === $token ) {
			$left = $this->expression( 0, $depth + 1 );
			$this->consume( ')' );
		} elseif ( '+' === $token || '-' === $token ) {
			$left = $this->expression( 3, $depth + 1 );
			if ( '-' === $token ) {
				$left[0] = -$left[0]; }
		} elseif ( 'price' === $token ) {
			$left = array( $this->price, 1 );
		} elseif ( in_array( $token, array( 'floor', 'round', 'ceil' ), true ) ) {
			$this->consume( '(' );
			$arg = $this->expression( 0, $depth + 1 );
			$this->consume( ')' );
			$left = array( self::rounded( $arg, 'round' === $token ? 'half_up' : $token ), 1 );
		} else {
			$left = self::number( $token );
		}
		while ( isset( $this->tokens[ $this->index ] ) ) {
			$op       = $this->tokens[ $this->index ];
			$priority = match ( $op ) {
				'+', '-' => 1, '*', '/' => 2, default => -1 };
			if ( $priority < $precedence ) {
				break; }
			++$this->index;
			$right = $this->expression( $priority + 1, $depth + 1 );
			if ( '/' === $op ) {
				if ( 0 === $right[0] ) {
					throw new DomainException( 'formula' ); }
				$right = array( $right[0] < 0 ? -$right[1] : $right[1], abs( $right[0] ) );
			}
			if ( '*' === $op || '/' === $op ) {
				$left = self::multiply( $left, $right );
			} else {
				$gcd = self::gcd( $left[1], $right[1] );
				$a   = self::product( $left[0], intdiv( $right[1], $gcd ) );
				$b   = self::product( '-' === $op ? -$right[0] : $right[0], intdiv( $left[1], $gcd ) );
				if ( ( $b > 0 && $a > PHP_INT_MAX - $b ) || ( $b < 0 && $a < -PHP_INT_MAX - $b ) ) {
					throw new DomainException( 'formula' ); }
				$left = self::fraction( $a + $b, self::product( intdiv( $left[1], $gcd ), $right[1] ) );
			}
		}
		return $left;
	}

	private function consume( string $expected ): void {
		if ( ( $this->tokens[ $this->index++ ] ?? null ) !== $expected ) {
			throw new DomainException( 'formula' ); }
	}

	private static function number( string $token ): array {
		if ( ! preg_match( '/\A([0-9]+)(?:\.([0-9]+))?\z/', $token, $match ) ) {
			throw new DomainException( 'formula' ); }
		$decimals = rtrim( $match[2] ?? '', '0' );
		$digits   = str_pad( ltrim( $match[1] . $decimals, '0' ), 1, '0' );
		if ( (string) (int) $digits !== $digits || strlen( $decimals ) >= strlen( (string) PHP_INT_MAX ) ) {
			throw new DomainException( 'formula' ); }
		return self::fraction( (int) $digits, (int) ( '1' . str_repeat( '0', strlen( $decimals ) ) ) );
	}

	private static function gcd( int $a, int $b ): int {
		$a = abs( $a );
		while ( 0 !== $b ) {
			list( $a, $b ) = array( $b, $a % $b ); }
		return $a;
	}

	private static function fraction( int $n, int $d ): array {
		$gcd = self::gcd( $n, $d );
		return array( intdiv( $n, $gcd ), intdiv( $d, $gcd ) );
	}

	private static function product( int $a, int $b ): int {
		if ( 0 !== $b && abs( $a ) > intdiv( PHP_INT_MAX, abs( $b ) ) ) {
			throw new DomainException( 'formula' ); }
		return $a * $b;
	}

	private static function multiply( array $left, array $right ): array {
		$g = self::gcd( $left[0], $right[1] );
		$h = self::gcd( $right[0], $left[1] );
		return array( self::product( intdiv( $left[0], $g ), intdiv( $right[0], $h ) ), self::product( intdiv( $left[1], $h ), intdiv( $right[1], $g ) ) );
	}

	private static function rounded( array $value, string $mode ): int {
		list( $n, $d ) = $value;
		$integer       = intdiv( $n, $d );
		$rem           = abs( $n % $d );
		if ( 0 === $rem ) {
			return $integer; }
		$away = match ( $mode ) {
			'half_up' => $rem >= $d - $rem,
			'ceil' => $n > 0,
			'floor' => $n < 0,
			default => throw new \DomainException( 'rounding' ),
		};
		return $integer + ( $away ? ( $n < 0 ? -1 : 1 ) : 0 );
	}
}
