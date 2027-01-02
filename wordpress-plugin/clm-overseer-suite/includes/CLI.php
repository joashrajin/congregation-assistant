<?php
/**
 * WP-CLI command registration for migration and protected exports.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers the deliberately CLI-only migration and export surface. */
final class CLI {
	/**
	 * Whether the command namespace has already been registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/** Register CLI-only commands when WP-CLI is available. */
	public static function register(): void {
		if ( self::$registered || ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		self::$registered = true;

		\WP_CLI::add_command(
			'clm import',
			array( Import_Export::class, 'import_command' ),
			array(
				'shortdesc' => 'Dry-run or import the legacy CLM and Territory Assistant SQLite databases.',
			)
		);
		\WP_CLI::add_command(
			'clm export',
			array( Import_Export::class, 'export_command' ),
			array(
				'shortdesc' => 'Create a group-scoped, spreadsheet-safe CSV export outside the web root.',
			)
		);
		\WP_CLI::add_command(
			'clm schema-check',
			array( self::class, 'schema_check_command' ),
			array(
				'shortdesc' => 'Report how the live database differs from this release, without changing anything.',
			)
		);
		\WP_CLI::add_command(
			'clm export-migration',
			array( Migration_Export::class, 'export_command' ),
			array(
				'shortdesc' => 'Export an encrypted clm-migration-v1 bundle for Congregation Assistant Platform.',
			)
		);
		\WP_CLI::add_command(
			'clm import-migration',
			array( Migration_Import::class, 'import_command' ),
			array(
				'shortdesc' => 'Add people, groups and midweek weeks from an encrypted clm-migration-v1 bundle. Nothing WordPress already has is changed, and phones must be connected again.',
				'longdesc'  => "## OPTIONS\n\n--in=<file>\n: The bundle, outside the web roots.\n\n--key-file=<file>\n: File with the transfer key, mode 0600. Or --key-env=<name> for an environment variable.\n\n[--dry-run]\n: Show what would be added and what would stop the import. Nothing is changed.\n\n[--write-people-file=<csv>]\n: With --dry-run: write the list of new people, to mark each one brother or sister.\n\n[--people-file=<csv>]\n: That list, filled in. Mode 0600.\n\n[--default-group=<name>]\n: Group for new people without a group.\n\n[--allow-same-names]\n: Also add people who have the name of somebody WordPress has under another id.\n\n[--skip-unknown]\n: Leave out the weeks and parts WordPress does not know, and name each one.",
			)
		);
	}

	/**
	 * Compare the live database with this release without changing anything.
	 *
	 * Lets an operator rehearse an upgrade against a restored copy of production
	 * before installing it, instead of learning about a mismatch when activation
	 * refuses to advance the schema version on the live site.
	 *
	 * @param array<int,string>   $args       Positional WP-CLI arguments; unused.
	 * @param array<string,mixed> $assoc_args Named WP-CLI command options; unused.
	 * @when after_wp_load
	 */
	public static function schema_check_command( array $args = array(), array $assoc_args = array() ): void {
		unset( $args, $assoc_args );

		$mismatches = Installer::schema_mismatches();
		if ( array() === $mismatches ) {
			\WP_CLI::success( 'The live database matches the schema declared by this release.' );
			return;
		}

		foreach ( $mismatches as $mismatch ) {
			\WP_CLI::line( '- ' . $mismatch );
		}
		\WP_CLI::error(
			sprintf(
				'%d schema mismatch(es) found. Installing this release would not advance the schema version.',
				count( $mismatches )
			)
		);
	}
}
