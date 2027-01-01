<?php
/**
 * Plugin Name: Congregation Assistant
 * Description: Privacy-focused congregation scheduling and group-overseer operations.
 * Version: 0.1.346
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Author: Joash Rajin
 * License: GPL-2.0-or-later
 * Text Domain: clm-overseer-suite
 * Update URI: https://github.com/joashrajin/congregation-assistant/tree/main/wordpress-plugin/clm-overseer-suite
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Fail closed before loading dependencies or registering the PHP 8 autoloader.
if (
	version_compare( PHP_VERSION, '8.2.0', '<' )
	|| ! isset( $GLOBALS['wp_version'] )
	|| version_compare( (string) $GLOBALS['wp_version'], '6.9', '<' )
) {
	return;
}

define( 'CLM_OVERSEER_SUITE_VERSION', '0.1.346' );
define( 'CLM_OVERSEER_SUITE_FILE', __FILE__ );
define( 'CLM_OVERSEER_SUITE_DIR', plugin_dir_path( __FILE__ ) );
define( 'CLM_OVERSEER_SUITE_URL', plugin_dir_url( __FILE__ ) );

$vendor_autoload = CLM_OVERSEER_SUITE_DIR . 'vendor/autoload.php';
if ( is_readable( $vendor_autoload ) ) {
	require_once $vendor_autoload;
}

/**
 * Small PSR-4-style loader kept inside the plugin so production installs do not
 * require Composer. Only this plugin's namespace can resolve through it.
 */
spl_autoload_register(
	static function ( string $class_name ) {
		$prefix = 'CLM\\OverseerSuite\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		if ( '' === $relative || preg_match( '/[^A-Za-z0-9_\\\\]/', $relative ) ) {
			return;
		}

		$file = CLM_OVERSEER_SUITE_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
			return;
		}

		// Application modules are supplied as plain plugin files under includes/.
		$file = CLM_OVERSEER_SUITE_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

// Leave a privacy-safe trace of internal errors, including installer ones.
\CLM\OverseerSuite\Internal_Error_Log::register();

register_activation_hook( __FILE__, array( \CLM\OverseerSuite\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \CLM\OverseerSuite\Installer::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \CLM\OverseerSuite\Plugin::class, 'boot' ) );
