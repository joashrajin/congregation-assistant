<?php
/**
 * Main service bootstrap for Congregation Assistant.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers plugin services after WordPress has loaded all plugins. */
final class Plugin {
	/**
	 * Whether service registration has already completed.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/** Register every available plugin service exactly once. */
	public static function boot(): void {
		if ( self::$booted || ! self::runtime_supported() ) {
			return;
		}
		self::$booted = true;

		if ( ! Installer::maybe_upgrade() ) {
			Installer::register_upgrade_deferred_status();
			return;
		}
		if ( ! Capabilities::ensure_runtime_role_policy() ) {
			do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'runtime_role_policy' );
			Installer::register_upgrade_deferred_status();
			return;
		}
		Sensitive_Access::maybe_bind_legacy_bootstrap();
		add_action( 'init', array( Capabilities::class, 'migrate_legacy_role_display_name' ) );
		add_filter( 'editable_roles', array( Capabilities::class, 'filter_editable_roles' ) );
		add_filter( 'map_meta_cap', array( Capabilities::class, 'protect_managed_user_role_changes' ), 10, 4 );

		foreach (
			array(
				Admin::class,
				Private_Media::class,
				Jobs::class,
				Privacy::class,
				Security_Hardening::class,
				Sensitive_Access::class,
				Mobile::class,
				Exports::class,
				Rest\Routes::class,
				Rest\Mobile_Routes::class,
				Rest\Hall_Bridge_Routes::class,
				Rest\Hall_Bridge_Admin_Routes::class,
			) as $service
		) {
			if ( is_callable( array( $service, 'register' ) ) ) {
				$service::register();
			}
		}
		Public_Forms::register( new Crypto() );
		Participant_Web_App::register();
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			CLI::register();
		}
	}

	/** Return whether the current process satisfies the declared plugin floor. */
	private static function runtime_supported(): bool {
		global $wp_version;

		return version_compare( PHP_VERSION, '8.2.0', '>=' )
			&& isset( $wp_version )
			&& version_compare( (string) $wp_version, '6.9', '>=' )
			&& Installer::runtime_extensions_available();
	}
}
