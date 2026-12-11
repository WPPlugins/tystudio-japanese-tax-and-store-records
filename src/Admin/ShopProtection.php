<?php
/** Optional, site-local login and access restrictions for the shop owner. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Japan\SetupStore;
use TYStudio\TaxJP\Http\Request;

final class ShopProtection {
	private const KEY      = 'shop_protection';
	private const DEFAULTS = array(
		'users'       => false,
		'editors'     => false,
		'xmlrpc'      => false,
		'pingbacks'   => false,
		'login_limit' => false,
		'author_ids'  => false,
	);

	public static function register(): void {
		// After the plugin's top-level menu exists. A submenu added before its parent gets a screen WordPress refuses to open.
		add_action( 'admin_menu', array( self::class, 'menu' ), 11 );
		add_action( 'admin_post_tytj_shop_protection', array( self::class, 'submit' ) );
		add_filter( 'rest_endpoints', array( self::class, 'routes' ), 99 );
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				if ( ! is_multisite() && in_array( $cap, array( 'edit_plugins', 'edit_themes', 'edit_files' ), true ) && self::read()['editors'] ) {
					$caps[] = 'do_not_allow';
				}
				return $caps;
			},
			10,
			2
		);
		add_filter( 'xmlrpc_enabled', static fn( $enabled ) => self::read()['xmlrpc'] ? false : $enabled );
		add_filter(
			'xmlrpc_methods',
			static function ( $methods ) {
				if ( self::read()['pingbacks'] ) {
					unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] ); }
				return $methods;
			}
		);
		add_filter(
			'wp_headers',
			static function ( $headers ) {
				if ( isset( $headers['X-Pingback'] ) && self::read()['pingbacks'] ) {
					unset( $headers['X-Pingback'] ); }
				return $headers;
			}
		);
	}

	/** Verified shop choices, or null if the saved section cannot be read. */
	public static function stored(): ?array {
		global $wpdb;
		try {
			$all = CheckedRead::run(
				static function () use ( $wpdb ) {
					$cached = get_option( 'tytj_settings', null );
					if ( null !== $cached ) {
						return $cached; }
					// A previous interrupted option read may have cached a missing row.
					$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'tytj_settings' ) );
					return null === $value ? array() : maybe_unserialize( $value );
				}
			);
		} catch ( RuntimeException $error ) {
			foreach ( array( 'alloptions', 'notoptions', 'tytj_settings' ) as $cache_key ) {
				wp_cache_delete( $cache_key, 'options' ); }
			return null;
		}
		if ( ! is_array( $all ) ) {
			return null; }
		if ( ! array_key_exists( self::KEY, $all ) ) {
			return self::DEFAULTS; }
		$values = $all[ self::KEY ];
		if ( ! is_array( $values ) || array_diff_key( $values, self::DEFAULTS ) || array_filter( $values, static fn( $flag ) => ! is_bool( $flag ) ) ) {
			return null; }
		return array_replace( self::DEFAULTS, $values );
	}

	/** Keep public access restrictions in force while the store's choices cannot be verified. */
	public static function read(): array {
		return self::stored() ?? array_fill_keys( array_keys( self::DEFAULTS ), true );
	}

	public static function routes( array $routes ): array {
		if ( is_user_logged_in() || ! self::read()['users'] ) {
			return $routes; }
		foreach ( array_keys( $routes ) as $name ) {
			if ( '/wp/v2/users' === $name || str_starts_with( $name, '/wp/v2/users/' ) ) {
				unset( $routes[ $name ] ); }
		}
		return $routes;
	}

	public static function action( array $old ): string {
		return 'tytj_shop_protection|' . get_current_blog_id() . '|' . hash( 'sha256', wp_json_encode( $old, JSON_THROW_ON_ERROR ) );
	}

	public static function save( array $next, string $token ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			throw new DomainException( 'permission' ); }
		$old = self::stored();
		if ( null === $old ) {
			throw new DomainException( 'unreadable_section' ); }
		if ( ! wp_verify_nonce( sanitize_text_field( $token ), self::action( $old ) ) || array_keys( $next ) !== array_keys( self::DEFAULTS ) ||
			array_filter( $next, static fn( $value ) => ! is_bool( $value ) ) || ( is_multisite() && $next['editors'] ) ) {
			throw new DomainException( 'review' ); }
		SetupStore::saveSection( self::KEY, self::DEFAULTS, $old, $next );
	}

	public static function menu(): void {
		$title = __( 'Login and access restrictions', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, 'manage_options', 'tytj-shop-protection', array( self::class, 'screen' ) );
	}

	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) ); }
		$old    = self::stored();
		$labels = array(
			'users'       => __( 'Require sign-in to access WordPress user profiles via the REST API', 'tystudio-japanese-tax-and-store-records' ),
			'editors'     => __( 'Disable plugin and theme file editing in the dashboard', 'tystudio-japanese-tax-and-store-records' ),
			'xmlrpc'      => __( 'Disable XML-RPC sign-in for publishing apps', 'tystudio-japanese-tax-and-store-records' ),
			'pingbacks'   => __( 'Disable XML-RPC pingbacks', 'tystudio-japanese-tax-and-store-records' ),
			'login_limit' => __( 'Limit repeated password failures for each login and connection', 'tystudio-japanese-tax-and-store-records' ),
			'author_ids'  => __( 'Hide numeric author lookups and use generic password sign-in errors', 'tystudio-japanese-tax-and-store-records' ),
		);
		// What stops working when each control is on, as the filters above and ShopLogin apply it.
		$effects = array(
			'users'       => __( 'Visitors and services that are not logged in can no longer read user information through the REST API (/wp-json/wp/v2/users).', 'tystudio-japanese-tax-and-store-records' ),
			'editors'     => __( 'The plugin and theme file editors are no longer available. Edit files with FTP or the file manager of your host instead.', 'tystudio-japanese-tax-and-store-records' ),
			'xmlrpc'      => __( 'Apps and services that sign in through XML-RPC can no longer post or edit.', 'tystudio-japanese-tax-and-store-records' ),
			'pingbacks'   => __( 'This site no longer receives pingbacks, the notices other sites send when they link to it.', 'tystudio-japanese-tax-and-store-records' ),
			'login_limit' => __( 'After five wrong passwords for an account from the same connection, sign-in from that connection is refused for 15 minutes, even with the correct password. A password reset lifts it.', 'tystudio-japanese-tax-and-store-records' ),
			'author_ids'  => __( 'Visitors who are not logged in get a not-found page for addresses such as ?author=1, and a failed sign-in no longer says whether the user name or the password was wrong.', 'tystudio-japanese-tax-and-store-records' ),
		);
		if ( is_multisite() ) {
			unset( $labels['editors'] ); }
		echo '<div class="wrap"><h1>' . esc_html__( 'Login and access restrictions', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Every control is optional. Choose only the ones you need. When you disable XML-RPC sign-in, the WordPress app for smartphones and external services that post through XML-RPC stop working.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( null === $old ) {
			echo '<p role="alert">' . esc_html__( 'The saved login and access restrictions are unreadable. Restore the shop settings from a verified backup.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		if ( Request::verify( 'saved|' . self::action( $old ), 'saved', Request::QUERY ) ) {
			echo '<p role="status">' . esc_html__( 'Login and access restrictions saved.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tytj_shop_protection">';
		wp_nonce_field( self::action( $old ) );
		foreach ( $labels as $key => $label ) {
			$help = 'tytj-protection-' . $key . '-help';
			echo '<p><label><input type="checkbox" value="1" name="' . esc_attr( $key ) . '" aria-describedby="' . esc_attr( $help ) . '"' . checked( $old[ $key ], true, false ) . '> ' . esc_html( $label ) . '</label>';
			echo '<br><span class="description" id="' . esc_attr( $help ) . '">' . esc_html( $effects[ $key ] ) . '</span></p>';
		}
		submit_button();
		echo '</form></div>';
	}

	public static function submit(): void {
		if ( ! Request::posted() ) {
			wp_die( '', '', array( 'response' => 405 ) );
			return; }
		try {
			$next = self::DEFAULTS;
			foreach ( $next as $key => $value ) {
				if ( ! Request::has( $key ) ) {
					continue; }
				if ( '1' !== Request::token( $key ) ) {
					throw new DomainException( 'review' ); }
				$next[ $key ] = true;
			}
			$token = Request::nonce();
			self::save( $next, $token );
		} catch ( Throwable $error ) {
			wp_die(
				esc_html__( 'Reopen Login and access restrictions and review the current values.', 'tystudio-japanese-tax-and-store-records' ),
				'',
				array(
					'response'  => current_user_can( 'manage_options' ) ? 409 : 403,
					'back_link' => true,
				)
			);
			return;
		}
		wp_safe_redirect( add_query_arg( 'saved', wp_create_nonce( 'saved|' . self::action( $next ) ), admin_url( 'admin.php?page=tytj-shop-protection' ) ), 303 );
		exit;
	}
}
