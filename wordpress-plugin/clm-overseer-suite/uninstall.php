<?php
/**
 * Conservative uninstall entry point for Congregation Assistant.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The normal plugin bootstrap is not loaded during uninstall.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'CLM\\OverseerSuite\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( '' === $relative || preg_match( '/[^A-Za-z0-9_\\\\]/', $relative ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
			return;
		}
		$file = __DIR__ . '/includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Uninstall is intentionally conservative. Nothing is deleted unless the
 * exact site has explicitly set clm_overseer_suite_purge_on_uninstall to true
 * and wp-config.php defines CLM_ALLOW_DATA_PURGE as the boolean true.
 * Deactivation alone never invokes this file and never removes data.
 */
$purge_current_site = static function (): void {
	if ( ! \CLM\OverseerSuite\Installer::purge_requested() ) {
		return;
	}
	\CLM\OverseerSuite\Installer::purge_site();
};

// Uninstall always clears executable work, even when retained data is not
// authorized for deletion by the plugin's two explicit purge safeguards.
\CLM\OverseerSuite\Jobs::deactivate();

if ( is_multisite() ) {
	// Network activation is deliberately unsupported. Refuse destructive
	// network uninstall instead of risking a partially purged set of sites.
	return;
}

$purge_current_site();
