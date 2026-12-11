<?php
/**
 * The one place where the plugin reads the request superglobals.
 *
 * Every reader takes a single named field, requires the PHP type the form sends, removes the slashes
 * WordPress adds and applies a WordPress sanitizer in the same expression. The kind of a field names
 * its sanitizer:
 *
 * - TOKEN: sanitize_text_field(). IDs, dates, times, amounts, fixed choices, flags, UUIDs, digests and
 *   SKUs, each validated afterwards against its strict format.
 * - KEY: sanitize_key(). Lowercase machine keys such as an operation name or a hexadecimal digest.
 * - TEXT: sanitize_text_field() for a single line typed by the shop: an issuer, a recipient, a branch,
 *   an account holder, a note or a filter name. These are printed on documents and must not be changed
 *   silently, so the field is refused (null) when sanitizing would change more than surrounding
 *   whitespace and runs of whitespace, for example by removing a tag, "<" or "%e8".
 * - LINES: sanitize_textarea_field() for several lines, refused in the same way when it changes more
 *   than surrounding whitespace.
 * - SLUG: sanitize_title() for a tax class, category or tag slug. It keeps percent-encoded octets such
 *   as "%e8%bb%bd", and a value it would change is refused. Callers then accept only a registered slug.
 *
 * Text, line and slug readers also refuse a value that is not one string, is longer than its limit,
 * contains a NUL byte or is not valid UTF-8.
 *
 * Only private raw() returns a value before a sanitizer. Its callers are the readers that compare the
 * sanitized value with the original and these named exceptions, whose content a sanitizer would destroy:
 * pattern() for a search pattern or regular expression, payload() for JSON or Base64 that is decoded and
 * then validated field by field, and slugLines() for a list of WooCommerce fee IDs, each line of which
 * must equal its sanitize_title(). choice() returns a raw value only when it is identical to one of
 * the options the server built for the request. redisplay() also reads raw(), but returns it only through
 * sanitize_textarea_field(), for showing a refused value again in its form and never for saving, and
 * refusedMarks() reads it only to tell whether "<", ">" or a percent-encoded octet is present.
 *
 * Screens and handlers check the capability and the nonce before any effect, then validate each value
 * against its own format and escape it on output.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Http;

final class Request {
	public const POST  = 'post';
	public const QUERY = 'query';

	public const TOKEN = 'token';
	public const KEY   = 'key';
	public const TEXT  = 'text';
	public const LINES = 'lines';
	public const SLUG  = 'slug';

	/** Default byte limits of the kinds that are compared with the original value. */
	private const LIMITS = array(
		self::TEXT  => 640,
		self::LINES => 8192,
		self::SLUG  => 800,
	);

	/** The request method when it is one this plugin handles, otherwise an empty string (WP-CLI, cron). */
	public static function method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		return in_array( $method, array( 'GET', 'HEAD', 'POST' ), true ) ? $method : '';
	}

	public static function posted(): bool {
		return 'POST' === self::method();
	}

	/**
	 * Whether PHP parsed form fields from the request body, which it does only for a POST.
	 * An upload above post_max_size arrives without any field and is treated as an ordinary page view.
	 */
	public static function submitted(): bool {
		return array() !== $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only tests whether any field was sent; nothing is read.
	}

	/** Whether the field was sent at all. A checkbox or a submit button is present or absent. */
	public static function has( string $key, string $source = self::POST ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- Only tests presence; each handler verifies its nonce before acting.
		return self::QUERY === $source ? isset( $_GET[ $key ] ) : isset( $_POST[ $key ] );
	}

	/** A nonce in the form WordPress issued it. */
	public static function nonce( string $key = '_wpnonce', string $source = self::POST ): string {
		// phpcs:disable WordPress.Security.NonceVerification -- Reads the nonce itself; verify() passes it to wp_verify_nonce().
		if ( self::QUERY === $source ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		// phpcs:enable
	}

	public static function verify( string $action, string $key = '_wpnonce', string $source = self::POST ): bool {
		$nonce = self::nonce( $key, $source );
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * A TOKEN field through sanitize_text_field(). Returns an empty string when the field is absent or
	 * is not one string. The caller validates the result against its strict format.
	 */
	public static function token( string $key, string $source = self::POST ): string {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( self::QUERY === $source ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		// phpcs:enable
	}

	/** A KEY field through sanitize_key(), or an empty string. */
	public static function key( string $key, string $source = self::POST ): string {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( self::QUERY === $source ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
		// phpcs:enable
	}

	/** A TEXT field: one line, refused (null) when absent or when sanitize_text_field() would alter it. */
	public static function text( string $key, string $source = self::POST, int $limit = self::LIMITS[ self::TEXT ] ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( self::QUERY === $source ) {
			$clean = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : null;
		} else {
			$clean = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : null;
		}
		// phpcs:enable
		return self::kept( $clean, self::raw( $key, $source ), self::TEXT, $limit );
	}

	/** A LINES field: several lines, refused (null) when absent or when sanitize_textarea_field() would alter it. */
	public static function lines( string $key, string $source = self::POST, int $limit = self::LIMITS[ self::LINES ] ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( self::QUERY === $source ) {
			$clean = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_GET[ $key ] ) ) : null;
		} else {
			$clean = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : null;
		}
		// phpcs:enable
		return self::kept( $clean, self::raw( $key, $source ), self::LINES, $limit );
	}

	/** A SLUG field: refused (null) when absent or when sanitize_title() would alter it. */
	public static function slug( string $key, string $source = self::POST, int $limit = self::LIMITS[ self::SLUG ] ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( self::QUERY === $source ) {
			$clean = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_title( wp_unslash( $_GET[ $key ] ) ) : null;
		} else {
			$clean = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_title( wp_unslash( $_POST[ $key ] ) ) : null;
		}
		// phpcs:enable
		return self::kept( $clean, self::raw( $key, $source ), self::SLUG, $limit );
	}

	/** One field of the given kind. TOKEN and KEY return null only for an absent field or one that is not a string. */
	public static function read( string $key, string $kind, string $source = self::POST, ?int $limit = null ): ?string {
		if ( ! is_string( self::raw( $key, $source ) ) ) {
			return null;
		}
		return match ( $kind ) {
			self::TOKEN => self::token( $key, $source ),
			self::KEY => self::key( $key, $source ),
			self::TEXT => self::text( $key, $source, $limit ?? self::LIMITS[ self::TEXT ] ),
			self::LINES => self::lines( $key, $source, $limit ?? self::LIMITS[ self::LINES ] ),
			self::SLUG => self::slug( $key, $source, $limit ?? self::LIMITS[ self::SLUG ] ),
			default => null,
		};
	}

	/**
	 * The listed fields that were sent, each read by the kind named for it. A field outside the list is
	 * never read. Returns null when any listed field that was sent is refused, so the handler refuses the
	 * whole request with its own validation error.
	 *
	 * @param array<string,string|array{0:string,1:int}> $schema Field name => kind, or kind and byte limit.
	 * @return array<string,string>|null
	 */
	public static function fields( array $schema, string $source = self::POST ): ?array {
		$fields = array();
		foreach ( $schema as $key => $kind ) {
			if ( ! self::has( $key, $source ) ) {
				continue;
			}
			$value = is_array( $kind ) ? self::read( $key, $kind[0], $source, $kind[1] ) : self::read( $key, $kind, $source );
			if ( null === $value ) {
				return null;
			}
			$fields[ $key ] = $value;
		}
		return $fields;
	}

	/**
	 * The listed fields of one form with its sanitized nonce under '_wpnonce'. Returns an empty array
	 * when a field is refused, so no nonce can match and nothing is saved.
	 *
	 * @param array<string,string|array{0:string,1:int}> $schema Field name => kind.
	 * @return array<string,string>
	 */
	public static function form( array $schema ): array {
		$fields = self::fields( $schema );
		return null === $fields ? array() : $fields + array( '_wpnonce' => self::nonce() );
	}

	/**
	 * A repeated POST field such as name[] or name[key], each value through the sanitizer of a TOKEN or
	 * KEY. Returns an empty array when it is absent and null when it is not a flat array within $max
	 * entries, when a key would be changed by sanitize_text_field() or when an entry is not a string.
	 *
	 * @return array<int|string,string>|null
	 */
	public static function strings( string $key, int $max, string $kind = self::TOKEN ): ?array {
		// phpcs:disable WordPress.Security.NonceVerification -- A reader; each handler verifies its nonce before acting.
		if ( ! isset( $_POST[ $key ] ) ) {
			return array();
		}
		if ( ! is_array( $_POST[ $key ] ) ) {
			return null;
		}
		$clean = self::KEY === $kind ? array_map( 'sanitize_key', wp_unslash( $_POST[ $key ] ) ) : array_map( 'sanitize_text_field', wp_unslash( $_POST[ $key ] ) );
		// phpcs:enable
		$raw = self::raw( $key, self::POST );
		if ( count( $raw ) > $max ) {
			return null;
		}
		foreach ( $raw as $name => $value ) {
			if ( ! is_string( $value ) || ( is_string( $name ) && sanitize_text_field( $name ) !== $name ) ) {
				return null;
			}
		}
		return $clean;
	}

	/**
	 * A search pattern or regular expression, unchanged: sanitize_text_field() would remove "<" from a
	 * lookbehind and "%" followed by two hexadecimal digits. The caller accepts it only through the
	 * search syntax validator, never stores it and escapes it on output.
	 */
	public static function pattern( string $key, string $source = self::POST, int $limit = 160 ): ?string {
		return self::checked( self::raw( $key, $source ), $limit );
	}

	/**
	 * JSON or Base64 data the plugin itself wrote into a confirmation form, unchanged: a sanitizer would
	 * corrupt its encoding. The caller decodes it strictly and validates every decoded field again.
	 */
	public static function payload( string $key, int $limit ): ?string {
		return self::checked( self::raw( $key, self::POST ), $limit );
	}

	/**
	 * The value of a select whose options the plugin built itself, such as "class:" followed by a
	 * percent-encoded tax class slug, which sanitize_text_field() would empty. Only an exact member of
	 * $options is returned; anything else, including a missing field, is null.
	 *
	 * @param list<string> $options Allowed values, built on the server for this request.
	 */
	public static function choice( string $key, array $options, string $source = self::POST ): ?string {
		$value = self::checked( self::raw( $key, $source ), 800 );
		return null !== $value && in_array( $value, $options, true ) ? $value : null;
	}

	/**
	 * A list of WooCommerce fee IDs, one per line. sanitize_textarea_field() would delete the octets of
	 * a percent-encoded Japanese fee ID, so each non-empty line is compared with its sanitize_title()
	 * instead, the form WooCommerce gives a fee ID made from its name. Returns null unless every line
	 * matches exactly.
	 */
	public static function slugLines( string $key, int $limit = self::LIMITS[ self::LINES ] ): ?string {
		$text = self::checked( self::raw( $key, self::POST ), $limit );
		if ( null === $text ) {
			return null;
		}
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			if ( '' !== $line && sanitize_title( $line ) !== $line ) {
				return null;
			}
		}
		return $text;
	}

	/**
	 * Text to show again in its form after the reader of its kind refused it, so that the person can
	 * correct the one line that was refused instead of typing everything again. The unslashed POST value
	 * is cut to $limit bytes, passed through sanitize_textarea_field() and entity-decoded once, so that a
	 * typed "<", which the sanitizer writes as "&lt;", is shown as "<" again. Returns an empty string
	 * when the field is absent or is not one string.
	 *
	 * The result is never stored, saved, compared or used for anything but re-display. Call it only
	 * after the nonce of the form was verified, and print it with esc_textarea().
	 */
	public static function redisplay( string $key, int $limit = self::LIMITS[ self::LINES ] ): string {
		$raw = self::raw( $key, self::POST );
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$text = sanitize_textarea_field( str_replace( "\0", '', mb_strcut( $raw, 0, max( 0, $limit ), 'UTF-8' ) ) );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Which characters of a refused POST field the sanitizer removes or changes, so that the message of the
	 * field can name only those: 'markup' when it contains "<" or ">", 'octet' when it contains a percent
	 * sign followed by two hexadecimal digits. Returns these names only, never any of the text, and an
	 * empty array when the field is absent or is not one string. Call it only after the nonce of the form
	 * was verified.
	 *
	 * @return list<'markup'|'octet'>
	 */
	public static function refusedMarks( string $key ): array {
		$raw = self::raw( $key, self::POST );
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$marks = array();
		if ( 1 === preg_match( '/[<>]/', $raw ) ) {
			$marks[] = 'markup';
		}
		if ( 1 === preg_match( '/%[0-9A-Fa-f]{2}/', $raw ) ) {
			$marks[] = 'octet';
		}
		return $marks;
	}

	/** The contents of a completed upload, read from the temporary file PHP itself created. */
	public static function upload( string $key, int $limit ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The upload screen verifies its nonce before calling this reader.
		$error = isset( $_FILES[ $key ]['error'] ) ? absint( $_FILES[ $key ]['error'] ) : -1;
		$path  = isset( $_FILES[ $key ]['tmp_name'] ) && is_string( $_FILES[ $key ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ $key ]['tmp_name'] ) : '';
		// phpcs:enable
		if ( UPLOAD_ERR_OK !== $error || '' === $path || ! is_uploaded_file( $path ) ) {
			return null;
		}
		$contents = file_get_contents( $path, false, null, 0, $limit + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file created by PHP for this upload.
		return false === $contents ? null : $contents;
	}

	/** The connecting address reported by the web server, when it is a literal IP address. */
	public static function address(): ?string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false === filter_var( $address, FILTER_VALIDATE_IP ) ? null : $address;
	}

	/**
	 * The single raw read. Its callers are: the readers that compare a sanitized value with what was
	 * sent (read(), strings() and the kinds they serve); pattern(), payload() and slugLines(), whose
	 * callers validate the value before any use; choice(), which returns the value only when it equals
	 * an option built on the server; redisplay(), which returns it only through
	 * sanitize_textarea_field(); and refusedMarks(), which returns only the names of two marks.
	 */
	private static function raw( string $key, string $source ): mixed {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See the method comment.
		if ( self::QUERY === $source ) {
			return isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : null;
		}
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null;
		// phpcs:enable
	}

	/** A string within the limit, valid UTF-8 and without a NUL byte, otherwise null. */
	private static function checked( mixed $value, int $limit ): ?string {
		return is_string( $value ) && strlen( $value ) <= $limit && ! str_contains( $value, "\0" ) && 1 === preg_match( '//u', $value ) ? $value : null;
	}

	/**
	 * The sanitized value when the sanitizer changed nothing but whitespace the kind normalizes:
	 * surrounding whitespace and runs of spaces, tabs and line breaks for TEXT, surrounding whitespace
	 * for LINES and nothing for SLUG.
	 */
	private static function kept( ?string $clean, mixed $raw, string $kind, int $limit ): ?string {
		$raw = self::checked( $raw, $limit );
		if ( null === $clean || null === $raw ) {
			return null;
		}
		$expected = match ( $kind ) {
			self::TEXT => trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $raw ) ),
			self::LINES => trim( $raw ),
			default => $raw,
		};
		return $clean === $expected ? $clean : null;
	}

	/**
	 * The same rules for values that did not come from a superglobal, such as a REST body or a form
	 * decoded from a payload: each listed string through the sanitizer of its kind, so that a value is
	 * treated alike whichever way it arrived. Unlisted keys are dropped, except a sanitized '_wpnonce'.
	 * A value of another type is kept for the caller's own type check. Returns null when a TEXT, LINES
	 * or SLUG value is refused.
	 *
	 * @param array<array-key,mixed>                     $values Decoded values.
	 * @param array<string,string|array{0:string,1:int}> $schema Field name => kind.
	 * @return array<string,mixed>|null
	 */
	public static function clean( array $values, array $schema ): ?array {
		$clean = array();
		foreach ( $schema as $key => $kind ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$value = $values[ $key ];
			if ( is_string( $value ) ) {
				$value = is_array( $kind ) ? self::sanitized( $value, $kind[0], $kind[1] ) : self::sanitized( $value, $kind, null );
				if ( null === $value ) {
					return null;
				}
			}
			$clean[ $key ] = $value;
		}
		if ( array_key_exists( '_wpnonce', $values ) ) {
			$clean['_wpnonce'] = is_string( $values['_wpnonce'] ) ? sanitize_text_field( $values['_wpnonce'] ) : $values['_wpnonce'];
		}
		return $clean;
	}

	/** One value of a kind that did not come from a superglobal, or null when it is refused. */
	public static function sanitized( string $value, string $kind, ?int $limit = null ): ?string {
		return match ( $kind ) {
			self::TOKEN => sanitize_text_field( $value ),
			self::KEY => sanitize_key( $value ),
			self::TEXT => self::kept( sanitize_text_field( $value ), $value, self::TEXT, $limit ?? self::LIMITS[ self::TEXT ] ),
			self::LINES => self::kept( sanitize_textarea_field( $value ), $value, self::LINES, $limit ?? self::LIMITS[ self::LINES ] ),
			self::SLUG => self::kept( sanitize_title( $value ), $value, self::SLUG, $limit ?? self::LIMITS[ self::SLUG ] ),
			default => null,
		};
	}
}
