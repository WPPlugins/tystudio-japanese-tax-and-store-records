<?php
/**
 * Autoload classes bundled with the active plugin.
 *
 * @package TYStudio\TaxJP
 */

namespace TYStudio\TaxJP;

final class Autoloader {
	/**
	 * Register a PSR-4 prefix with its packaged class directory.
	 *
	 * @param string $namespace Namespace without the trailing separator.
	 * @param string $directory Absolute class directory.
	 */
	public static function register( string $namespace, string $directory ): void {
		$prefix = $namespace . '\\';
		spl_autoload_register(
			static function ( string $class_name ) use ( $prefix, $directory ): void {
				if ( 0 !== strpos( $class_name, $prefix ) ) {
					return;
				}

				$relative = substr( $class_name, strlen( $prefix ) );
				$parts    = explode( '\\', $relative );
				foreach ( $parts as $part ) {
					if ( ! preg_match( '/\A[A-Za-z_][A-Za-z0-9_]*\z/', $part ) ) {
						return;
					}
				}

				$file = $directory . '/' . implode( '/', $parts ) . '.php';
				if ( is_file( $file ) ) {
					require_once $file;
				}
			}
		);
	}
}
