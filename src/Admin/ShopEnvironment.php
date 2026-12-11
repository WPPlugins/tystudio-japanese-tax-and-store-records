<?php
/** Read-only WordPress Site Health checks for the shop’s local environment. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;

final class ShopEnvironment {
	private const COMPONENTS     = array( 'tystudio-japanese-tax-and-store-records/tystudio-japanese-tax-and-store-records.php', 'ty-tax-jp-postcodes/ty-tax-jp-postcodes.php', 'woocommerce/woocommerce.php', 'usc-e-shop/usc-e-shop.php' );
	private const UPLOAD_ENTRIES = 1000;
	private const UPLOAD_DEPTH   = 6;
	private const UPLOAD_TIME_NS = 350000000;

	private static function allowed( string $key ): bool {
		return current_user_can( 'view_site_health_checks' ) && ( 'uploads' !== $key || current_user_can( 'manage_options' ) ) &&
			( ! is_multisite() || ! in_array( $key, array( 'records', 'upkeep', 'uploads' ), true ) || current_user_can( 'manage_network_options' ) );
	}

	public static function register( array $tests ): array {
		$labels = array(
			'records' => __( 'Local backup and debug files', 'tystudio-japanese-tax-and-store-records' ),
			'account' => __( 'Conventional store administrator login', 'tystudio-japanese-tax-and-store-records' ),
			'editors' => __( 'Dashboard file editor permissions', 'tystudio-japanese-tax-and-store-records' ),
			'upkeep'  => __( 'Shop plugin update preferences', 'tystudio-japanese-tax-and-store-records' ),
			'uploads' => __( 'PHP-related filenames in uploads', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( $labels as $key => $label ) {
			if ( self::allowed( $key ) ) {
				$tests['direct'][ 'tytj_environment_' . $key ] = array(
					'label' => $label,
					'test'  => static fn() => self::inspect( $key ),
				);
			}
		}
		return $tests;
	}

	public static function inspect( string $key ): array {
		$check = self::allowed( $key ) ? match ( $key ) {
			'records' => self::records(), 'account' => self::account(), 'editors' => self::editors(), 'upkeep' => self::upkeep(),
			'uploads' => self::uploads(), default => array(),
		} : array();
		return array(
			'test'        => 'tytj_environment_' . $key,
			'status'      => $check[0] ?? 'recommended',
			'label'       => $check[1] ?? '',
			'badge'       => array(
				'label' => __( 'Shop security', 'tystudio-japanese-tax-and-store-records' ),
				'color' => 'blue',
			),
			'description' => isset( $check[2] ) ? '<p>' . esc_html( $check[2] ) . '</p>' : '',
			'actions'     => '',
		);
	}

	private static function uploads(): array {
		$deadline = hrtime( true ) + self::UPLOAD_TIME_NS;
		try {
			$uploads = CheckedRead::run( static fn(): array => wp_get_upload_dir() );
			$base    = $uploads['basedir'] ?? null;
			$found   = empty( $uploads['error'] ) && is_string( $base ) ? self::upload_names( $base, $deadline, array( ABSPATH, WP_CONTENT_DIR ) ) : null;
		} catch ( RuntimeException $error ) {
			$found = null; }
		if ( null === $found ) {
			return array( 'recommended', __( 'The upload directory check is incomplete', 'tystudio-japanese-tax-and-store-records' ), __( 'A local directory could not be verified, a symbolic link was skipped, or the scan limit was reached. Ask the host to review the configured upload directory.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		if ( $found ) {
			return array( 'recommended', __( 'An upload filename has a PHP-related extension', 'tystudio-japanese-tax-and-store-records' ), __( 'Ask the host to review the file’s purpose and whether the server allows PHP execution in uploads. Only filenames and file types were checked.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		return array( 'good', __( 'No PHP-related filenames were found in the checked upload directory', 'tystudio-japanese-tax-and-store-records' ), __( 'Checks local regular filenames ending in .php, .php0–.php9, .phtml or .phar. File contents and the web server’s execution rules need separate verification.', 'tystudio-japanese-tax-and-store-records' ) );
	}

	/** Only directly named local directories are eligible. Windows junctions can differ from symbolic links. */
	private static function upload_directory_identity( string $path ): ?array {
		// An ancestor may have been replaced. Clear all cached path resolutions before verifying this directory.
		clearstatcache( true );
		if ( @is_link( $path ) ) {
			return null; }
		$resolved = @realpath( $path );
		$stat     = @lstat( $path );
		if ( false === $resolved || false === $stat || 0040000 !== ( $stat['mode'] & 0170000 ) || 0 === $stat['ino'] ) {
			return null; }
		$direct = '\\' === DIRECTORY_SEPARATOR ? 0 === strcasecmp( str_replace( '\\', '/', $resolved ), $path ) : $resolved === $path;
		return $direct ? array( $stat['dev'], $stat['ino'] ) : null;
	}

	/** Filesystem identities can change between observations, including while a directory stream is open.
	 * @phpstan-impure
	 */
	private static function same_upload_directories( string $base, array $base_id, string $dir, array $dir_id ): bool {
		return self::upload_directory_identity( $base ) === $base_id &&
			( $base === $dir ? $base_id === $dir_id : self::upload_directory_identity( $dir ) === $dir_id );
	}

	/** Return null when any part is unknown. Never open uploaded files or resolve a stream/UNC upload URL. */
	private static function upload_names( string $base, int|float $deadline, array $system_directories ): ?bool {
		$base = rtrim( str_replace( DIRECTORY_SEPARATOR, '/', $base ), '/' );
		if ( '' === $base || str_contains( $base, "\0" ) || str_contains( $base, '\\' ) || str_starts_with( $base, '//' ) ||
			( '\\' === DIRECTORY_SEPARATOR ? ! preg_match( '~^[A-Za-z]:/.+~D', $base ) : '/' !== $base[0] ) ) {
			return null; }
		// A misconfigured upload root must never expand the check to WordPress itself or a parent directory.
		$base_id = self::upload_directory_identity( $base );
		if ( null === $base_id ) {
			return null; }
		foreach ( $system_directories as $system ) {
			$physical = @realpath( $system );
			if ( false === $physical ) {
				return null; }
			foreach ( array( $system, $physical ) as $location ) {
				$location = trailingslashit( wp_normalize_path( $location ) );
				if ( 0 === strncasecmp( $location, $base . '/', strlen( $base ) + 1 ) ) {
					return null; }
			}
		}
		$stack    = array( array( $base, 0 ) );
		$seen     = 0;
		$complete = true;
		while ( $stack ) {
			[ $dir, $depth ] = array_pop( $stack );
			if ( hrtime( true ) >= $deadline ) {
				return null; }
			$dir_id = self::upload_directory_identity( $dir );
			if ( null === $dir_id ) {
				$complete = false;
				continue; }
			$handle = @opendir( $dir );
			if ( false === $handle ) {
				$complete = false;
				continue; }
			try {
				if ( ! self::same_upload_directories( $base, $base_id, $dir, $dir_id ) ) {
					return null; }
				for ( $name = readdir( $handle ); false !== $name; $name = readdir( $handle ) ) {
					if ( '.' === $name || '..' === $name ) {
						continue; }
					if ( ++$seen >= self::UPLOAD_ENTRIES || hrtime( true ) >= $deadline ) {
						return null; }
					$path = $dir . '/' . $name;
					clearstatcache( true, $path );
					$stat = @lstat( $path );
					$type = false === $stat ? 0 : ( $stat['mode'] & 0170000 );
					if ( 0100000 === $type ) {
						if ( preg_match( '/\.(?:php[0-9]?|phtml|phar)$/iD', $name ) ) {
							return self::same_upload_directories( $base, $base_id, $dir, $dir_id ) ? true : null;
						}
					} elseif ( 0040000 === $type && $depth < self::UPLOAD_DEPTH ) {
						$stack[] = array( $path, $depth + 1 );
					} else {
						$complete = false; }
				}
				if ( ! self::same_upload_directories( $base, $base_id, $dir, $dir_id ) ) {
					return null; }
			} finally {
				closedir( $handle ); }
		}
		return $complete && hrtime( true ) < $deadline ? false : null;
	}

	private static function records(): array {
		$locations = array(
			array( ABSPATH, array( 'wp-config.php.bak', 'wp-config.php.old', 'wp-config.php~', 'backup.sql', 'error_log' ) ),
			array( WP_CONTENT_DIR, array( 'debug.log', 'error_log', 'backup.sql' ) ),
		);
		foreach ( $locations as [ $dir, $names ] ) {
			if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
				return array( 'recommended', __( 'A local shop directory could not be inspected', 'tystudio-japanese-tax-and-store-records' ), __( 'Ask the host to check access rules for configuration copies and debug logs.', 'tystudio-japanese-tax-and-store-records' ) );
			}
			foreach ( $names as $name ) {
				$path = trailingslashit( $dir ) . $name;
				if ( is_link( $path ) || is_file( $path ) ) {
					return array( 'recommended', __( 'A common backup or log filename is present', 'tystudio-japanese-tax-and-store-records' ), __( 'Review copies of configuration, database backups and debug logs in the WordPress and content directories. Only local file metadata was checked. The web server’s access rules need separate verification.', 'tystudio-japanese-tax-and-store-records' ) );
				}
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			return array( 'recommended', __( 'WordPress debug logging is configured', 'tystudio-japanese-tax-and-store-records' ), __( 'Check who can read the configured log destination. The log contents and public URL are not inspected.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		return array( 'good', __( 'No files matched the local backup and log checklist', 'tystudio-japanese-tax-and-store-records' ), __( 'Checks common filenames in the WordPress and content directories. Other names, upload folders and public visibility need separate verification.', 'tystudio-japanese-tax-and-store-records' ) );
	}

	private static function account(): array {
		try {
			$privileged = CheckedRead::run(
				static function (): bool {
					$user = get_user_by( 'login', 'admin' );
					return $user && ( user_can( $user, 'manage_options' ) || user_can( $user, 'manage_woocommerce' ) );
				}
			);
		} catch ( RuntimeException $error ) {
			return array( 'recommended', __( 'The administrator login check could not be completed', 'tystudio-japanese-tax-and-store-records' ), __( 'Check database availability and reopen Site Health.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		return array(
			$privileged ? 'recommended' : 'good',
			$privileged
				? __( 'The conventional admin login can manage this shop', 'tystudio-japanese-tax-and-store-records' )
				: __( 'The conventional admin login has no shop management access', 'tystudio-japanese-tax-and-store-records' ),
			__( 'Checks the login “admin” for site or store management privileges. Review sign-in protection for privileged accounts with your authentication provider.', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function editors(): array {
		$can = current_user_can( 'edit_plugins' ) || current_user_can( 'edit_themes' );
		return array(
			$can ? 'recommended' : 'good',
			$can
				? __( 'This account can edit plugin or theme files from the dashboard', 'tystudio-japanese-tax-and-store-records' )
				: __( 'Dashboard file editors are restricted for this account', 'tystudio-japanese-tax-and-store-records' ),
			__( 'Uses the permissions WordPress currently grants to the signed-in account. Review file editing for other administrators separately.', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function upkeep(): array {
		try {
			// WordPress loads its update API before it runs Site Health tests, on the screen and in the weekly check.
			// Any other caller still receives the saved selection, without a statement about the global switch.
			$enabled = function_exists( 'wp_is_auto_update_enabled_for_type' ) ? CheckedRead::run( static fn(): bool => (bool) wp_is_auto_update_enabled_for_type( 'plugin' ) ) : null;
			if ( false === $enabled ) {
				return array( 'recommended', __( 'WordPress plugin auto-updates are disabled', 'tystudio-japanese-tax-and-store-records' ), __( 'Confirm who installs updates for the shop components, including any schedule managed by the host.', 'tystudio-japanese-tax-and-store-records' ) );
			}
			[ $active, $network, $selected ] = CheckedRead::run(
				static fn(): array => array(
					get_option( 'active_plugins', array() ),
					is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array(),
					get_site_option( 'auto_update_plugins', array() ),
				)
			);
			if ( ! is_array( $active ) || ! is_array( $network ) || ! is_array( $selected ) ) {
				throw new RuntimeException( 'The shop update preferences are unreadable.' );
			}
		} catch ( RuntimeException $error ) {
			// WordPress can cache a failed database lookup as a missing option. Allow a fresh lookup on retry.
			wp_cache_delete( 'notoptions', 'options' );
			if ( is_multisite() ) {
				wp_cache_delete( get_current_network_id() . ':notoptions', 'site-options' ); }
			return array( 'recommended', __( 'Shop update preferences could not be read', 'tystudio-japanese-tax-and-store-records' ), __( 'Review the selected items on the WordPress Plugins screen.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		$components = array_filter( self::COMPONENTS, static fn( string $file ): bool => in_array( $file, $active, true ) || isset( $network[ $file ] ) );
		$on         = count( array_filter( $components, static fn( string $file ): bool => in_array( $file, $selected, true ) ) );
		$total      = count( $components );
		return array(
			true === $enabled && $total && $on === $total ? 'good' : 'recommended',
			/* translators: 1: selected shop plugins, 2: active shop plugins checked. */
			sprintf( __( '%1$d of %2$d active shop plugins are selected for automatic updates', 'tystudio-japanese-tax-and-store-records' ), $on, $total ),
			__( 'Checks the saved selection for active WooCommerce, Welcart, this plugin and its postcode dictionary. Host schedules, per-update overrides and successful installation are separate checks.', 'tystudio-japanese-tax-and-store-records' ),
		);
	}
}
