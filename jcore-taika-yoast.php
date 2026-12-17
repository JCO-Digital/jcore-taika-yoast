<?php
/**
 * Plugin Name:       JCORE Taika Yoast
 * Plugin URI:        https://github.com/JCO-Digital/jcore-taika-yoast
 * Description:       Lets Taika's AI assistants read and edit Yoast SEO titles, descriptions and social previews on posts and pages.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Tested up to:      7.1
 * Requires PHP:      8.2
 * Requires Plugins:  jcore-taika
 * Author:            J&Co Digital Oy
 * Author URI:        https://jco.fi
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jcore-taika-yoast
 * Domain Path:       /languages
 *
 * @package Jcore\TaikaYoast
 */

namespace Jcore\TaikaYoast;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// foonver rewrites this along with the header on every release.
define( 'JCORE_TAIKA_YOAST_VERSION', '0.1.0' );
define( 'JCORE_TAIKA_YOAST_FILE', __FILE__ );
define( 'JCORE_TAIKA_YOAST_PATH', plugin_dir_path( __FILE__ ) );
define( 'JCORE_TAIKA_YOAST_URL', plugin_dir_url( __FILE__ ) );

// The update library is vendored into the release, but a source checkout has
// no vendor directory until `composer install` has run.
if ( is_readable( JCORE_TAIKA_YOAST_PATH . 'vendor/autoload.php' ) ) {
	require_once JCORE_TAIKA_YOAST_PATH . 'vendor/autoload.php';
}

/**
 * Autoloads classes from the Jcore\TaikaYoast namespace.
 *
 * Maps `Jcore\TaikaYoast\Foo\Bar_Baz` to `includes/foo/class-bar-baz.php`, the file
 * naming the WordPress coding standards ask for.
 *
 * @param string $class_name Fully qualified class name.
 *
 * @return void
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$parts = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$parts = array_map(
			static function ( string $part ): string {
				return strtolower( str_replace( '_', '-', $part ) );
			},
			$parts
		);

		$parts[ array_key_last( $parts ) ] = 'class-' . end( $parts );

		$file = JCORE_TAIKA_YOAST_PATH . 'includes/' . implode( '/', $parts ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		Plugin::instance()->boot();
	}
);

// Registered at file scope, not in Plugin::boot(): other JCORE components read
// this list while plugins are still loading.
add_filter(
	'jcore_plugins_loaded',
	static function ( array $plugins ): array {
		$plugins['jcore-taika-yoast'] = __DIR__;

		return $plugins;
	}
);
