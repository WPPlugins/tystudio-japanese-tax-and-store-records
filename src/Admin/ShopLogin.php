<?php
/** Local, opt-in controls for password sign-in and public numeric author queries. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use TYStudio\TaxJP\Core\Clock;
use WP_Error;
use WP_User;
use TYStudio\TaxJP\Http\Request;

final class ShopLogin {
	private const PREFIX             = 'tytj_login_slot_';
	private const MAX_FAILURES       = 5;
	private const WINDOW             = 900;
	private const MAX_PER_SLOT       = 32;
	private const PASSWORD_ERRORS    = array( 'incorrect_password', 'invalid_username', 'invalid_email' );
	private static bool $form        = false;
	private static ?string $accepted = null;

	public static function register(): void {
		// wp_signon invokes this action for front-end and WordPress password forms.
		// REST application-password authentication and password-reset requests use separate entry points.
		add_action(
			'wp_authenticate',
			static function ( $login, $password ) {
				self::$accepted = null;
				self::$form     = is_string( $login ) && '' !== trim( $login ) && is_string( $password ) && '' !== $password
				&& Request::posted() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
				&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
			},
			PHP_INT_MAX,
			2
		);
		add_filter( 'authenticate', array( self::class, 'authenticate' ), PHP_INT_MAX, 2 );
		add_action(
			'wp_login',
			static function ( $login, WP_User $user ) {
				// A later sign-in filter can require a second factor. Clear failures only after WordPress accepts the login.
				$key            = self::$accepted;
				self::$accepted = null;
				if ( null !== $key && self::fingerprint( 'user:' . $user->ID ) === $key ) {
					self::change( $key, 'reset' ); }
			},
			10,
			2
		);
		add_action(
			'after_password_reset',
			static function ( WP_User $user ) {
				$key = self::fingerprint( 'user:' . $user->ID );
				if ( null !== $key && ShopProtection::read()['login_limit'] ) {
					self::change( $key, 'reset' ); }
			}
		);
		add_filter(
			'request',
			static function ( $query ) {
				if ( is_array( $query ) && isset( $query['author'] ) && empty( $query['rest_route'] ) && ! is_user_logged_in() &&
				ShopProtection::read()['author_ids'] ) {
					return array( 'error' => '404' );
				}
				return $query;
			}
		);
		add_action( 'delete_expired_transients', array( self::class, 'expire' ) );
	}

	public static function authenticate( mixed $result, string $login ): mixed {
		if ( ! self::$form ) {
			return $result; }
		self::$form = false;
		$failure    = $result instanceof WP_Error && ! array_diff( $result->get_error_codes(), self::PASSWORD_ERRORS ) && $result->has_errors();
		if ( ! $failure && ! $result instanceof WP_User ) {
			return $result; }
		$config = ShopProtection::stored();
		$limit  = $config['login_limit'] ?? null;
		if ( false !== $limit && ! wp_is_recovery_mode() && ! ( defined( 'TYTJ_DISABLE_LOGIN_LIMIT' ) && TYTJ_DISABLE_LOGIN_LIMIT ) ) {
			$user = $result instanceof WP_User ? $result : get_user_by( 'login', $login );
			if ( ! $user && is_email( $login ) ) {
				$user = get_user_by( 'email', $login ); }
			$key = self::fingerprint( $user ? 'user:' . $user->ID : 'login:' . strtolower( trim( $login ) ) );
			if ( null !== $key ) {
				// An unreadable setting can enforce existing cooldowns, but only confirmed opt-in records failures.
				$operation = $failure && true === $limit ? 'failure' : 'check';
				if ( self::change( $key, $operation ) ) {
					return new WP_Error( 'tytj_login_wait', __( 'Too many sign-in attempts for this login and connection. Try again in 15 minutes or reset your password.', 'tystudio-japanese-tax-and-store-records' ) );
				}
				if ( ! $failure && true === $limit ) {
					self::$accepted = $key; }
			}
		}
		if ( $failure && ( $config['author_ids'] ?? true ) ) {
			return new WP_Error( 'tytj_credentials', __( 'Check your login details and try again.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		return $result;
	}

	private static function fingerprint( string $account ): ?string {
		$address = Request::address();
		if ( null === $address ) {
			return null; }
		return hash_hmac( 'sha256', get_current_blog_id() . '|' . bin2hex( inet_pton( $address ) ) . '|' . $account, wp_salt( 'auth' ) );
	}

	/** Only shard names and opaque connection/account keys are stored. Concurrent failures use compare-and-swap. */
	private static function change( string $key, string $operation ): bool {
		global $wpdb;
		$name = self::PREFIX . substr( $key, 0, 2 );
		$now  = ( new Clock() )->now()->getTimestamp();
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $name ) );
			if ( $wpdb->last_error ) {
				return false; }
			$entries = self::live( $raw, $now );
			$entry   = $entries[ $key ] ?? null;
			if ( 'reset' !== $operation && $entry && $entry[0] >= self::MAX_FAILURES ) {
				return true; }
			if ( 'check' === $operation ) {
				return false; }
			if ( 'failure' === $operation ) {
				// A full shard retains existing cooldowns. Do not evict another connection or block a new account.
				if ( ! $entry && count( $entries ) >= self::MAX_PER_SLOT ) {
					return false; }
				$count           = $entry ? $entry[0] + 1 : 1;
				$expires         = ! $entry || self::MAX_FAILURES === $count ? $now + self::WINDOW : $entry[1];
				$entries[ $key ] = array( $count, $expires );
			} else {
				if ( ! $entry ) {
					return false; }
				unset( $entries[ $key ] );
			}
			$value = wp_json_encode( $entries, JSON_THROW_ON_ERROR );
			if ( null === $raw ) {
				$written = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",
						$wpdb->options,
						$name,
						$value
					)
				);
			} elseif ( ! $entries ) {
				$written = $wpdb->delete(
					$wpdb->options,
					array(
						'option_name'  => $name,
						'option_value' => $raw,
					)
				);
			} else {
				$written = $wpdb->update(
					$wpdb->options,
					array( 'option_value' => $value ),
					array(
						'option_name'  => $name,
						'option_value' => $raw,
					)
				);
			}
			if ( false === $written || 1 === $written ) {
				return false; }
		}
		return false;
	}

	private static function live( ?string $raw, int $now ): array {
		$decoded = null === $raw ? array() : json_decode( $raw, true );
		return is_array( $decoded ) ? array_filter(
			$decoded,
			static fn( $entry ) => is_array( $entry ) &&
			is_int( $entry[0] ?? null ) && is_int( $entry[1] ?? null ) && $entry[1] > $now
		) : array();
	}

	public static function expire(): void {
		global $wpdb;
		$now  = ( new Clock() )->now()->getTimestamp();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name,option_value FROM %i WHERE option_name LIKE %s LIMIT 256',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX ) . '__'
			),
			ARRAY_A
		);
		foreach ( $rows ?? array() as $row ) {
			if ( ! self::live( $row['option_value'], $now ) ) {
				$wpdb->delete(
					$wpdb->options,
					array(
						'option_name'  => $row['option_name'],
						'option_value' => $row['option_value'],
					)
				);
			}
		}
	}
}
