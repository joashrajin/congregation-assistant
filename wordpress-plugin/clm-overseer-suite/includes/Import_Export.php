<?php
/**
 * Bounded WP-CLI migration and private CSV export commands.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Migration_State;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roles;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Allocation_Cycles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Exception messages in this class are CLI/domain text, never HTML output. The
// command boundary strips control characters before displaying caught errors.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
/**
 * One-time legacy migration and bounded CSV export tools.
 *
 * This class is loaded only by WP-CLI. Source files are opened read-only from
 * a private local path. Password hashes, bearer/session/invite tokens, remote
 * URLs, sync credentials, media paths, and raw databases are never imported or
 * exported.
 */
final class Import_Export {
	private const BATCH_SIZE                  = 250;
	private const MAX_ROWS_PER_TABLE          = 250000;
	private const MAX_EXPORT_ROWS             = 250000;
	private const MAX_SOURCE_BYTES            = 1073741824;
	private const MAX_JSON_BYTES              = 524288;
	private const MAX_LEGACY_ENVELOPE_BYTES   = 704512;
	private const MAX_LEGACY_KEY_BYTES        = 4096;
	private const MAX_BASE64URL_IV_CHARS      = 16;
	private const MAX_BASE64URL_TAG_CHARS     = 24;
	private const MAX_BASE64URL_PAYLOAD_CHARS = 699052;
	private const MAX_SUPPORT_INTEGRITY_ROWS  = 50000;

	private const PARTICIPANT_BOOLEAN_COLUMNS = array(
		'is_approved_prayer',
		'is_approved_chairman',
		'is_approved_sunday_chairman',
		'is_approved_treasures',
		'is_approved_gems',
		'is_approved_reader',
		'is_approved_watchtower_reader',
		'is_approved_bible_reading',
		'is_approved_conversation',
		'is_approved_follow_up',
		'is_approved_what_would_you_say',
		'is_approved_counselor',
		'is_approved_talk',
		'is_approved_explaining_beliefs',
		'is_approved_making_disciples',
		'is_approved_local_needs',
		'is_approved_cbs',
		'is_approved_hall_attendant',
		'is_approved_parking_attendant',
		'is_approved_sound_control',
		'is_approved_platform',
		'is_approved_roving_mic',
		'is_elder',
		'is_ministerial_servant',
		'is_baptized',
	);

	/**
	 * Per-table migration counters.
	 *
	 * @var array<string,array{read:int,inserted:int,updated:int,skipped:int,excluded:int}>
	 */
	private static array $stats = array();

	/**
	 * Source identifiers validated during the current import.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static array $known_ids = array();

	/**
	 * Owning groups for validated source identifiers.
	 *
	 * @var array<string,array<string,int>>
	 */
	private static array $known_groups = array();

	/**
	 * Authorized active groups captured at the command boundary.
	 *
	 * @var list<int>
	 */
	private static array $authorized_groups = array();

	/**
	 * Groups whose data was inserted or updated during this import transaction.
	 *
	 * @var array<int,bool>
	 */
	private static array $affected_groups = array();

	/**
	 * Destination schedule rows inserted or updated by the current full import.
	 *
	 * Skipped rows are deliberately absent so an unrelated pre-existing defect
	 * does not block a safe import.
	 *
	 * @var array{weeks:array<string,bool>,parts:array<string,bool>,assignments:array<string,bool>,support:array<string,bool>,talks:array<string,bool>}
	 */
	private static array $support_import_touches = array(
		'weeks'       => array(),
		'parts'       => array(),
		'assignments' => array(),
		'support'     => array(),
		'talks'       => array(),
	);

	/** Tables whose owning group is stored directly on each row. */
	private const DIRECT_GROUP_TABLES = array(
		'participants',
		'field_service_reports',
		'assignments',
		'support_assignments',
		'emergency_families',
		'emergency_records',
		'emergency_deletion_requests',
		'territories',
		'territory_assignments',
	);

	/**
	 * ## OPTIONS
	 *
	 * --clm-db=<path>
	 * : Filename or absolute path to a frozen CLM Tool SQLite database that is a
	 *   direct child of CLM_PRIVATE_MIGRATION_DIR.
	 *
	 * [--territory-db=<path>]
	 * : Filename or absolute path to a frozen SERVICE-OVERSEER SQLite database
	 *   that is a direct child of CLM_PRIVATE_MIGRATION_DIR.
	 *
	 * --default-group=<id>
	 * : Group used for unassigned legacy participants and emergency families.
	 *
	 * [--territory-group=<id>]
	 * : Group for Territory Assistant data. Defaults to --default-group.
	 *
	 * [--source-groups=<ids>]
	 * : Optional comma-separated legacy group IDs to retain or provision. When
	 *   omitted, the importer derives the set from participant assignments,
	 *   meaningful group configuration, --default-group, and --territory-group.
	 *   Use this option to retain a real but currently empty legacy group.
	 *   Required with --participants-only so the staging pass never guesses how
	 *   many groups the congregation uses.
	 *
	 * [--participants-only]
	 * : Stage only groups and participants for manual group assignment. Schedule,
	 *   service, talk, emergency, settings, and territory history is excluded.
	 *   After assigning groups, repeat the full import with the same
	 *   --source-groups list and --conflict=skip.
	 *
	 * [--conflict=<mode>]
	 * : Existing-row behavior: skip (default) or update.
	 *
	 * [--legacy-key-env=<name>]
	 * : Environment variable containing the old EMERGENCY_DATA_KEY. The secret
	 *   itself must never be put on the command line. Required only when legacy
	 *   emergency records or deletion requests exist.
	 *
	 * [--skip-emergency]
	 * : Exclude all legacy emergency tables.
	 *
	 * [--dry-run]
	 * : Exercise the real destination writes and constraints inside a transaction,
	 *   then require and verify a rollback before reporting success.
	 *
	 * [--commit]
	 * : Commit the import. Without this flag the command is a dry-run.
	 *
	 * @param array<int,string>   $args       Positional WP-CLI arguments; unused.
	 * @param array<string,mixed> $assoc_args Named WP-CLI command options.
	 * @throws \RuntimeException When the destination transaction cannot be finalized safely.
	 * @when after_wp_load
	 */
	public static function import_command( array $args, array $assoc_args ): void {
		unset( $args );
		self::require_import_identity();
		self::$stats             = array();
		self::$known_ids         = array();
		self::$known_groups      = array();
		self::$affected_groups   = array();
		self::$authorized_groups = array();
		self::reset_support_import_touches();

		$commit = isset( $assoc_args['commit'] );
		if ( $commit && isset( $assoc_args['dry-run'] ) ) {
			self::cli_error( 'Choose either --dry-run or --commit, not both.' );
		}
		$conflict = strtolower( (string) ( $assoc_args['conflict'] ?? 'skip' ) );
		if ( ! in_array( $conflict, array( 'skip', 'update' ), true ) ) {
			self::cli_error( '--conflict must be skip or update.' );
		}
		$participants_only = isset( $assoc_args['participants-only'] );
		if ( $participants_only && 'skip' !== $conflict ) {
			self::cli_error( '--participants-only requires --conflict=skip.' );
		}
		if ( $participants_only && ! array_key_exists( 'source-groups', $assoc_args ) ) {
			self::cli_error( '--participants-only requires an explicit, comma-separated --source-groups list.' );
		}
		if ( $participants_only && ( isset( $assoc_args['territory-db'] ) || isset( $assoc_args['territory-group'] ) ) ) {
			self::cli_error( '--participants-only cannot be combined with territory import options.' );
		}

		$default_group   = self::option_group( $assoc_args, 'default-group' );
		$territory_group = isset( $assoc_args['territory-group'] )
			? self::option_group( $assoc_args, 'territory-group' )
			: $default_group;

		$clm_path       = self::source_path( (string) ( $assoc_args['clm-db'] ?? '' ), '--clm-db' );
		$territory_path = isset( $assoc_args['territory-db'] )
			? self::source_path( (string) $assoc_args['territory-db'], '--territory-db' )
			: null;
		$legacy_env     = (string) ( $assoc_args['legacy-key-env'] ?? 'EMERGENCY_DATA_KEY' );
		if ( ! preg_match( '/^[A-Z][A-Z0-9_]{1,63}$/', $legacy_env ) ) {
			self::cli_error( '--legacy-key-env must name an uppercase environment variable.' );
		}

		// Validate the destination key before reading PII. Dry-run deliberately
		// performs real in-memory encryption so a missing/wrong deployment key is
		// caught before cutover.
		try {
			Crypto::key_id();
		} catch ( \Throwable $error ) {
			self::cli_error( 'CLM_DATA_KEY is not correctly configured.' );
		}

		$clm       = null;
		$territory = null;
		try {
			$source_fingerprint = self::source_fingerprint( $clm_path );
			$clm                = self::open_source( $clm_path );
			self::require_unchanged_source_fingerprint( $clm_path, $source_fingerprint );
			if ( null !== $territory_path ) {
				$territory = self::open_source( $territory_path );
			}
			$source_groups          = self::source_group_plan(
				$clm,
				$default_group,
				null !== $territory_path ? $territory_group : null,
				$assoc_args['source-groups'] ?? null
			);
			$source_group_ids       = array_keys( $source_groups );
			$source_participant_ids = self::source_participant_ids( $clm );
			if ( ! $participants_only ) {
				// The immutable source is validated before mutex acquisition. Malformed
				// source rows are never accepted, even when their destination IDs would
				// later be skipped by the selected collision policy.
				self::preflight_legacy_support_conflicts( $clm );
			}
			self::require_unchanged_source_fingerprint( $clm_path, $source_fingerprint );
			$ambiguous_participants = self::source_unassigned_participant_ids( $clm );
			if ( ! $participants_only && array() !== $ambiguous_participants && 'skip' !== $conflict ) {
				throw new \RuntimeException( 'Participants without legacy groups require --participants-only staging followed by a full --conflict=skip import.' );
			}
			Access::with_provisioning_lock(
				static function () use ( $source_groups, $source_group_ids, $source_participant_ids, $ambiguous_participants, $source_fingerprint, $clm_path, $clm, $territory, $assoc_args, $default_group, $legacy_env, $conflict, $territory_group, $commit, $participants_only ): void {
					$original_scope_groups = self::refresh_importer_authorization_boundary();
					Support_Digest_Lock::with(
						static function () use ( $source_groups, $source_group_ids, $source_participant_ids, $ambiguous_participants, $source_fingerprint, $clm_path, $clm, $territory, $assoc_args, $default_group, $legacy_env, $conflict, $territory_group, $commit, $participants_only, $original_scope_groups ): void {
							$new_scope_groups = self::authorize_import_groups( $source_group_ids );

							self::assert_transactional_destination();
							self::begin_destination_transaction();
							$transaction_open    = true;
							$scope_cache_touched = false;
							try {
								self::lock_existing_import_groups( $new_scope_groups );
								// Dry-runs intentionally execute the same writes as commits. The only
								// difference is the verified transaction finalization below.
								$checkpoint_status          = null;
								$allow_missing_participants = false;
								if ( array() !== $ambiguous_participants ) {
									$checkpoint = Migration_State::inspect( $source_fingerprint, $source_group_ids, $default_group, $ambiguous_participants );
									if ( $participants_only ) {
										$allow_missing_participants = self::participant_stage_allows_missing( $checkpoint );
									} elseif ( 'missing' === ( $checkpoint['status'] ?? null ) ) {
										throw new \RuntimeException( 'The participant grouping checkpoint is missing. Run and commit --participants-only before the full import.' );
									} elseif ( ! in_array( $checkpoint['status'] ?? null, array( 'pending', 'complete' ), true ) ) {
										throw new \RuntimeException( 'The participant migration checkpoint returned an invalid state.' );
									} elseif ( (int) ( $checkpoint['pending'] ?? -1 ) !== 0 ) {
										throw new \RuntimeException( 'Participant grouping is not confirmed. Move each pending participant or use Confirm current group before the full import.' );
									}
								}
								$group_states = self::import_groups( $source_groups, $conflict, false );
								self::grant_import_group_scopes( $new_scope_groups, get_current_user_id(), $group_states );
								$retired_placeholders = self::retire_unused_setup_placeholders( $source_group_ids );
								if ( array() !== $new_scope_groups || $retired_placeholders ) {
									$scope_cache_touched = true;
									self::refresh_importer_scope_cache( self::$authorized_groups );
								}
								$locked_groups = self::lock_ambiguous_participant_groups(
									$ambiguous_participants,
									$source_group_ids,
									$allow_missing_participants,
									$source_participant_ids
								);
								if ( array() !== $ambiguous_participants ) {
									if ( ! $participants_only ) {
										$ready             = Migration_State::require_ready( $source_fingerprint, $source_group_ids, $default_group, $ambiguous_participants );
										$checkpoint_status = $ready['status'] ?? null;
										if ( ! in_array( $checkpoint_status, array( 'pending', 'complete' ), true ) || 0 !== ( $ready['pending'] ?? -1 ) ) {
											throw new \RuntimeException( 'The participant migration checkpoint returned an invalid state.' );
										}
									}
								}
								$participant_groups = self::import_participants( $clm, $default_group, $conflict, false, $locked_groups, $allow_missing_participants );
								if ( $participants_only && array() !== $ambiguous_participants ) {
									Migration_State::stage( $source_fingerprint, $source_group_ids, $default_group, $ambiguous_participants );
								}
								self::apply_group_leadership(
									$source_groups,
									$group_states,
									$participant_groups,
									false,
									array_fill_keys( $ambiguous_participants, true ),
									'pending' === $checkpoint_status
								);
								if ( $participants_only ) {
									self::exclude_participant_stage_tables( $clm );
								} else {
									self::import_field_service( $clm, $participant_groups, $conflict, false );
									$assignment_participants = self::import_schedule( $clm, $conflict, false );
									self::recompute_participant_assignment_caches( array_merge( array_keys( $participant_groups ), $assignment_participants ) );
									self::import_events( $clm, $conflict, false );
									self::assert_destination_circuit_visit_integrity();
									self::import_talks( $clm, $conflict, false );
									// Merged validation remains inside Access -> support mutex -> transaction,
									// and scopes defects to rows this transaction actually changed.
									self::assert_touched_destination_support_integrity();
									if ( isset( $assoc_args['skip-emergency'] ) ) {
										self::exclude_table( $clm, 'emergency_families' );
										self::exclude_table( $clm, 'emergency_family_members' );
										self::exclude_table( $clm, 'emergency_records' );
										self::exclude_table( $clm, 'emergency_deletion_requests' );
									} else {
										self::import_emergency( $clm, $participant_groups, $default_group, $legacy_env, $conflict, false );
									}
									self::import_settings( $clm, $conflict, false );
									self::exclude_table( $clm, 'users' );
									self::exclude_table( $clm, 'emergency_invites' );
									self::exclude_table( $clm, 'public_talk_invites' );

									if ( $territory instanceof \SQLite3 ) {
										self::import_territory( $territory, $territory_group, $conflict, false );
									}
								}
								self::require_unchanged_source_fingerprint( $clm_path, $source_fingerprint );

								if ( $commit ) {
									$changed         = array_sum( array_map( static fn( array $item ): int => $item['inserted'] + $item['updated'], self::$stats ) );
									$affected_groups = self::affected_group_ids();
									if ( Audit::log(
										'migration.import',
										'migration',
										'legacy-sqlite',
										null,
										'success',
										array(
											'source'       => 'sqlite',
											'format'       => 'sqlite',
											'kind'         => $participants_only ? 'participant-stage' : 'full',
											'record_count' => $changed,
											'group_count'  => count( $affected_groups ),
											'groups'       => $affected_groups,
										)
									) === false ) {
										throw new \RuntimeException( 'The required migration audit event could not be written.' );
									}
									foreach ( $affected_groups as $affected_group ) {
										if ( Audit::log(
											'migration.import.group',
											'group',
											(string) $affected_group,
											$affected_group,
											'success',
											array(
												'source' => 'sqlite',
												'format' => 'sqlite',
											)
										) === false ) {
											throw new \RuntimeException( 'A required group migration audit event could not be written.' );
										}
									}
									if ( 'pending' === $checkpoint_status ) {
										Migration_State::complete( $source_fingerprint, $source_group_ids, $default_group, $ambiguous_participants );
									}
									self::commit_destination_transaction();
									$transaction_open    = false;
									$scope_cache_touched = false;
									if ( array() !== $new_scope_groups || $retired_placeholders ) {
										try {
											$committed_groups          = self::normalize_group_ids( Access::refresh_user_groups_verified( get_current_user_id() ) );
											$expected_committed_groups = self::normalize_group_ids( self::$authorized_groups );
											if ( $expected_committed_groups !== $committed_groups ) {
												throw new \RuntimeException( 'Committed importer scopes could not be refreshed exactly.' );
											}
										} catch ( \Throwable ) {
											do_action( 'clm_overseer_internal_error', 'migration_import_scope_mirror', 'refresh_failed' );
											\WP_CLI::warning( 'The import committed, but the request-local group-scope mirror could not be refreshed. Start a new WP-CLI process before another operation.' );
										}
									}
								} else {
									self::rollback_destination_transaction();
									$transaction_open = false;
									if ( $scope_cache_touched ) {
										self::refresh_importer_scope_cache( $original_scope_groups );
										$scope_cache_touched = false;
									}
								}
							} catch ( \Throwable $error ) {
								if ( $transaction_open ) {
									try {
										self::rollback_destination_transaction();
										$transaction_open = false;
									} catch ( \Throwable ) {
										throw new \RuntimeException( 'Import failed and the destination rollback could not be verified.', 0, $error );
									}
								}
								if ( $scope_cache_touched ) {
									try {
										self::refresh_importer_scope_cache( $original_scope_groups );
									} catch ( \Throwable ) {
										throw new \RuntimeException( 'Import rolled back, but the request-local group scope could not be restored safely.', 0, $error );
									}
								}
								throw $error;
							}
						}
					);
				}
			);
		} catch ( \Throwable $error ) {
			self::close_source( $territory );
			self::close_source( $clm );
			self::cli_error( 'Import stopped safely: ' . self::safe_error( $error ) );
		}

		self::close_source( $territory );
		self::close_source( $clm );
		self::render_stats();
		$total = array_sum( array_map( static fn( array $row ): int => $row['inserted'] + $row['updated'], self::$stats ) );
		if ( $commit && $participants_only ) {
			\WP_CLI::success( sprintf( 'Staged %d inserted/updated group and participant records. Move each participant to the correct group or use Confirm current group, then run the full import with the same --source-groups list and --conflict=skip.', $total ) );
		} elseif ( $commit ) {
			\WP_CLI::success( sprintf( 'Committed %d inserted/updated records. Legacy credentials and sessions were excluded.', $total ) );
		} elseif ( $participants_only ) {
			\WP_CLI::success( sprintf( 'Participant-stage dry-run complete. %d group and participant records would be inserted/updated; no destination rows changed.', $total ) );
		} else {
			\WP_CLI::success( sprintf( 'Dry-run complete. %d records would be inserted/updated; no destination rows changed.', $total ) );
		}
	}

	/**
	 * ## OPTIONS
	 *
	 * --type=<type>
	 * : participants, field-service, territories, or territory-assignments.
	 *
	 * --group=<id>
	 * : The single authorized group to export.
	 *
	 * --output=<filename>
	 * : New .csv filename, without directory components, created directly in
	 *   the owner-only CLM_PRIVATE_MIGRATION_DIR configured in wp-config.php.
	 *
	 * [--month=<1-12>]
	 * : Required with --type=field-service.
	 *
	 * [--year=<year>]
	 * : Required with --type=field-service.
	 *
	 * [--include-private]
	 * : Include encrypted-at-rest notes/availability/geometry. This remains
	 *   Coordinator-only through the canonical clm_export_group_data capability.
	 *   Never applies to emergency records.
	 *
	 * @param array<int,string>   $args       Positional WP-CLI arguments; unused.
	 * @param array<string,mixed> $assoc_args Named WP-CLI command options.
	 * @throws \RuntimeException When the private export cannot be flushed or closed.
	 * @when after_wp_load
	 */
	public static function export_command( array $args, array $assoc_args ): void {
		unset( $args );
		self::require_operator( Capabilities::EXPORT_GROUP_DATA );
		self::$authorized_groups = self::normalize_group_ids( Access::current_user_groups() );
		$group_id                = self::option_group( $assoc_args, 'group' );
		self::require_group_scope( $group_id );
		self::assert_group_exists( $group_id );
		$include_private = isset( $assoc_args['include-private'] );
		if ( $include_private && ! self::current_operator_can_include_private_export() ) {
			self::cli_error( '--include-private requires the Coordinator export capability clm_export_group_data.' );
		}
		$type    = strtolower( (string) ( $assoc_args['type'] ?? '' ) );
		$allowed = array( 'participants', 'field-service', 'territories', 'territory-assignments' );
		if ( ! in_array( $type, $allowed, true ) ) {
			self::cli_error( '--type must be one of: ' . implode( ', ', $allowed ) . '.' );
		}
		$path = self::export_path( (string) ( $assoc_args['output'] ?? '' ) );

		try {
			[$headers, $rows] = match ( $type ) {
				'participants' => self::export_participants( $group_id, $include_private ),
				'field-service' => self::export_field_service(
					$group_id,
					self::bounded_int( $assoc_args['month'] ?? null, 1, 12, '--month' ),
					self::bounded_int( $assoc_args['year'] ?? null, 2000, 2200, '--year' ),
					$include_private
				),
				'territories' => self::export_territories( $group_id, $include_private ),
				'territory-assignments' => self::export_territory_assignments( $group_id ),
			};
		} catch ( \Throwable $error ) {
			self::cli_error( self::safe_error( $error ) );
		}

		$handle   = self::open_private_export( $path );
		$identity = self::export_identity( $handle );
		$count    = 0;
		try {
			self::write_csv_row( $handle, $headers );
			foreach ( $rows as $row ) {
				self::write_csv_row( $handle, $row );
				++$count;
			}
			if ( ! fflush( $handle ) ) {
				throw new \RuntimeException( 'Could not flush the CSV file.' );
			}
			// WP_Filesystem cannot preserve this exclusively created local handle.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! fclose( $handle ) ) {
				throw new \RuntimeException( 'Could not close the CSV file safely.' );
			}
		} catch ( \Throwable $error ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}
			$removed = self::remove_private_export( $path, $identity );
			self::cli_error(
				( $removed ? 'Export stopped safely and its partial file was removed: ' : 'Export stopped, but its partial file could not be removed; delete it securely: ' )
				. self::safe_error( $error )
			);
		}

		if ( Audit::log(
			'group.export',
			'group',
			(string) $group_id,
			$group_id,
			'success',
			array(
				'format' => 'csv',
				'kind'   => $type,
				'count'  => $count,
				'groups' => array( $group_id ),
			)
		) === false ) {
			$removed = self::remove_private_export( $path, $identity );
			self::cli_error(
				$removed
				? 'The export was removed because its required audit event could not be written.'
				: 'The audit event failed and the export could not be removed automatically; securely delete the reported output path.'
			);
		}
		\WP_CLI::success( sprintf( 'Wrote %d spreadsheet-safe rows to %s.', $count, $path ) );
	}

	/**
	 * Build the exact group set represented by the legacy source.
	 *
	 * The old application always serialized five blank configuration entries, so
	 * configuration length is not group-count evidence. A group is selected when
	 * it is used by a participant, has a meaningful label/primary assignment, is
	 * selected as a migration fallback, or is explicitly named by --source-groups.
	 *
	 * @param \SQLite3 $db              Read-only legacy database.
	 * @param int      $default_group   Fallback for unassigned source rows.
	 * @param int|null $territory_group Territory group when that source is present.
	 * @param mixed    $explicit        Optional comma-separated source group IDs.
	 * @return array<int,array{id:int,label:string,primary_participant_id:?string,assistant_participant_id:?string,updated_at:string}>
	 * @throws \RuntimeException When source group evidence is malformed or contradictory.
	 */
	private static function source_group_plan( \SQLite3 $db, int $default_group, ?int $territory_group, mixed $explicit ): array {
		$config = array();
		foreach ( self::setting_rows( $db, array( 'serviceGroups.config' ) ) as $row ) {
			if ( (string) ( $row['key'] ?? '' ) !== 'serviceGroups.config' ) {
				continue;
			}
			$groups = self::json_array( $row['value'] ?? null, 'serviceGroups.config', 10000 );
			if ( count( $groups ) > 100 ) {
				throw new \RuntimeException( 'serviceGroups.config contains too many groups.' );
			}
			foreach ( $groups as $group ) {
				if ( ! is_array( $group ) ) {
					throw new \RuntimeException( 'serviceGroups.config contains an invalid group.' );
				}
				$id = self::bounded_int( $group['group'] ?? null, 1, 65535, 'service group' );
				if ( isset( $config[ $id ] ) ) {
					throw new \RuntimeException( sprintf( 'serviceGroups.config contains duplicate group %d.', $id ) );
				}
				$label = null;
				if ( isset( $group['label'] ) && '' !== trim( (string) $group['label'] ) ) {
					$label = self::text( $group['label'], 120, true, 'group label' );
				}
				$primary = null;
				if ( isset( $group['overseerParticipantId'] ) && '' !== trim( (string) $group['overseerParticipantId'] ) ) {
					$primary = self::source_id( $group['overseerParticipantId'], 'group overseer participant' );
				}
				$assistant = null;
				if ( isset( $group['assistantParticipantId'] ) && '' !== trim( (string) $group['assistantParticipantId'] ) ) {
					$assistant = self::source_id( $group['assistantParticipantId'], 'group assistant participant' );
				}
				$config[ $id ] = array(
					'label'                    => $label,
					'primary_participant_id'   => $primary,
					'assistant_participant_id' => $assistant,
					'updated_at'               => self::sql_datetime( $row['updated_at'] ?? null ),
				);
			}
		}

		$used     = self::source_participant_group_ids( $db );
		$selected = self::parse_source_group_ids( $explicit );
		if ( null === $selected ) {
			$selected = array( $default_group );
			if ( null !== $territory_group ) {
				$selected[] = $territory_group;
			}
			$selected = array_merge( $selected, $used );
			foreach ( $config as $group_id => $metadata ) {
				if ( null !== $metadata['label'] || null !== $metadata['primary_participant_id'] || null !== $metadata['assistant_participant_id'] ) {
					$selected[] = (int) $group_id;
				}
			}
			$selected = self::normalize_group_ids( $selected );
		} else {
			$required = array_merge( array( $default_group ), $used );
			if ( null !== $territory_group ) {
				$required[] = $territory_group;
			}
			$missing = array_diff( self::normalize_group_ids( $required ), $selected );
			if ( array() !== $missing ) {
				throw new \RuntimeException( '--source-groups omits a group required by participant, default, or territory data.' );
			}
		}

		$plan = array();
		foreach ( $selected as $group_id ) {
			$metadata          = $config[ $group_id ] ?? array(
				'label'                    => null,
				'primary_participant_id'   => null,
				'assistant_participant_id' => null,
				'updated_at'               => self::sql_datetime( null ),
			);
			$plan[ $group_id ] = array(
				'id'                       => $group_id,
				'label'                    => $metadata['label'] ?? sprintf( 'Group %d', $group_id ),
				'primary_participant_id'   => $metadata['primary_participant_id'],
				'assistant_participant_id' => $metadata['assistant_participant_id'],
				'updated_at'               => (string) $metadata['updated_at'],
			);
		}
		return $plan;
	}

	/**
	 * Read distinct participant group assignments without loading participant PII.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @return list<int> Sorted distinct group IDs.
	 * @throws \RuntimeException When participant group evidence cannot be read or validated.
	 */
	private static function source_participant_group_ids( \SQLite3 $db ): array {
		if ( ! self::table_exists( $db, 'participants' ) || ! isset( self::table_columns( $db, 'participants' )['service_group'] ) ) {
			return array();
		}
		self::table_count( $db, 'participants' );
		$result = $db->query( 'SELECT DISTINCT "service_group" FROM "participants" WHERE "service_group" IS NOT NULL AND TRIM(CAST("service_group" AS TEXT), \' \' || CHAR(9) || CHAR(10) || CHAR(11) || CHAR(12) || CHAR(13)) != \'\' ORDER BY "service_group"' );
		if ( ! $result ) {
			throw new \RuntimeException( 'Participant group assignments could not be inspected safely.' );
		}
		$groups = array();
		while ( true ) {
			$row = $result->fetchArray( SQLITE3_NUM );
			if ( false === $row ) {
				break;
			}
			$groups[] = self::bounded_int( $row[0] ?? null, 1, 65535, 'participant service group' );
		}
		$result->finalize();
		return self::normalize_group_ids( $groups );
	}

	/**
	 * Parse an optional explicit source-group selection.
	 *
	 * @param mixed $value CLI option value.
	 * @return list<int>|null Sorted IDs, or null when automatic derivation applies.
	 * @throws \RuntimeException When the explicit group list is empty, invalid, or duplicated.
	 */
	private static function parse_source_group_ids( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			throw new \RuntimeException( '--source-groups must be a comma-separated list of group IDs.' );
		}
		$parts = explode( ',', $value );
		if ( count( $parts ) > 100 ) {
			throw new \RuntimeException( '--source-groups contains too many group IDs.' );
		}
		$groups = array();
		foreach ( $parts as $part ) {
			$group_id = self::bounded_int( trim( $part ), 1, 65535, '--source-groups' );
			if ( isset( $groups[ $group_id ] ) ) {
				throw new \RuntimeException( sprintf( '--source-groups contains duplicate group %d.', $group_id ) );
			}
			$groups[ $group_id ] = true;
		}
		return self::normalize_group_ids( array_keys( $groups ) );
	}

	/**
	 * Normalize group identifiers without imposing a fixed number of groups.
	 *
	 * @param array<mixed> $values Candidate group IDs.
	 * @return list<int> Sorted unique IDs.
	 */
	private static function normalize_group_ids( array $values ): array {
		$groups = array();
		foreach ( $values as $value ) {
			$group_id = filter_var( $value, FILTER_VALIDATE_INT );
			if ( is_int( $group_id ) && $group_id > 0 && $group_id <= 65535 ) {
				$groups[ $group_id ] = true;
			}
		}
		$ids = array_map( 'intval', array_keys( $groups ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Import complete group rows and report each collision outcome.
	 *
	 * @param array<int,array{id:int,label:string,primary_participant_id:?string,assistant_participant_id:?string,updated_at:string}> $groups Group plan.
	 * @param string                                                                                                                  $conflict Existing-row conflict policy.
	 * @param bool                                                                                                                    $dry_run  Whether to validate without writing.
	 * @return array<int,string> Group IDs mapped to inserted, updated, or skipped.
	 * @throws \RuntimeException When ordering, authorization, or persistence fails.
	 */
	private static function import_groups( array $groups, string $conflict, bool $dry_run ): array {
		global $wpdb;
		$table = Installer::table( 'groups' );
		Db::clear_error();
		$last_order = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(display_order) FROM %i WHERE deleted_at IS NULL', $table ) );
		if (
			Db::has_error()
			|| ( null !== $last_order && ( ! is_numeric( $last_order ) || (int) $last_order < 0 || (int) $last_order >= 4294967295 ) )
		) {
			throw new \RuntimeException( 'Destination group order could not be read.' );
		}
		$next_order = null === $last_order ? 1 : (int) $last_order + 1;
		$states     = array();
		foreach ( $groups as $group_id => $group ) {
			self::require_group_scope( $group_id );
			$updated_at          = self::sql_datetime( $group['updated_at'] );
			$states[ $group_id ] = self::write_import_group(
				$group_id,
				array(
					'public_id'         => 'group-' . $group_id,
					'label'             => $group['label'],
					'setup_placeholder' => 0,
					'display_order'     => $next_order,
					'active'            => 1,
					'created_at'        => $updated_at,
					'updated_at'        => $updated_at,
				),
				$conflict,
				$dry_run
			);
			if ( 'inserted' === $states[ $group_id ] ) {
				++$next_order;
			}
		}
		return $states;
	}

	/**
	 * Apply source group leadership only after participant rows are effective.
	 *
	 * @param array<int,array{id:int,label:string,primary_participant_id:?string,assistant_participant_id:?string,updated_at:string}> $groups Source group plan.
	 * @param array<int,string>                                                                                                       $states             Group collision outcomes.
	 * @param array<string,int>                                                                                                       $participant_groups Imported participant ownership.
	 * @param bool                                                                                                                    $dry_run            Whether to validate without writing.
	 * @param array<string,bool>                                                                                                      $staged_participants Unassigned source participants governed by the review checkpoint.
	 * @param bool                                                                                                                    $fill_staged_primary Whether a verified staged resume may fill missing leadership.
	 * @throws \RuntimeException When group leadership is missing, duplicated, or ineligible.
	 */
	private static function apply_group_leadership( array $groups, array $states, array $participant_groups, bool $dry_run, array $staged_participants = array(), bool $fill_staged_primary = false ): void {
		global $wpdb;
		$table = Installer::table( 'groups' );
		foreach ( $groups as $group_id => $group ) {
			$skipped_group = 'skipped' === ( $states[ $group_id ] ?? 'skipped' );
			$current       = null;
			$updates       = array();
			$leadership    = array(
				'primary_participant_id'   => 'overseer',
				'assistant_participant_id' => 'assistant',
			);
			foreach ( $leadership as $field => $role ) {
				$participant_id = $group[ $field ] ?? null;
				if ( null === $participant_id ) {
					// An omitted or blank legacy assignment never clears destination
					// leadership during reconciliation.
					continue;
				}
				$staged_leader = isset( $staged_participants[ $participant_id ] );
				if ( $staged_leader && ! $fill_staged_primary ) {
					continue;
				}
				if ( $skipped_group ) {
					if ( ! $fill_staged_primary || ! $staged_leader ) {
						// A normal skip retry must preserve every configured field.
						continue;
					}
					$current ??= self::locked_group_leadership( $group_id );
					if ( null !== $current[ $field ] ) {
						// A verified staging resume may fill only a genuinely empty field.
						continue;
					}
				}

				$participant_group = $participant_groups[ $participant_id ] ?? self::target_participant_group( $participant_id );
				if ( null === $participant_group ) {
					throw new \RuntimeException( sprintf( 'Group leadership participant for group %d does not exist.', $group_id ) );
				}
				if ( $participant_group !== $group_id ) {
					throw new \RuntimeException( sprintf( 'Group leadership participant for group %d belongs to a different group.', $group_id ) );
				}
				self::assert_effective_group_leader( $participant_id, $group_id, $role );
				$updates[ $field ] = $participant_id;
			}
			if ( array() === $updates ) {
				continue;
			}

			$current ??= self::locked_group_leadership( $group_id );
			$primary   = $updates['primary_participant_id'] ?? $current['primary_participant_id'];
			$assistant = $updates['assistant_participant_id'] ?? $current['assistant_participant_id'];
			if ( null !== $primary && null !== $assistant && $primary === $assistant ) {
				throw new \RuntimeException( sprintf( 'Group %d cannot use the same participant as overseer and assistant.', $group_id ) );
			}
			if ( $dry_run ) {
				continue;
			}
			$updates['updated_at'] = $group['updated_at'];
			$result                = $wpdb->update(
				$table,
				$updates,
				array( 'id' => $group_id ),
				array_fill( 0, count( $updates ), '%s' ),
				array( '%d' )
			);
			if ( false === $result ) {
				throw new \RuntimeException( sprintf( 'Group leadership for group %d could not be stored.', $group_id ) );
			}
			if ( $skipped_group ) {
				self::mark_affected_scope( 'groups', $group_id );
				if ( ( self::$stats['groups']['skipped'] ?? 0 ) > 0 ) {
					--self::$stats['groups']['skipped'];
				}
				self::bump( 'groups', 'updated' );
			}
		}
	}

	/**
	 * Read both leadership fields from an already locked import group.
	 *
	 * @param int $group_id Internal group identifier.
	 * @return array{primary_participant_id:?string,assistant_participant_id:?string}
	 * @throws \RuntimeException When the effective leadership row is unreadable.
	 */
	private static function locked_group_leadership( int $group_id ): array {
		global $wpdb;
		$table = Installer::table( 'groups' );
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT primary_participant_id,assistant_participant_id FROM %i WHERE id = %d LIMIT 1 FOR UPDATE', $table, $group_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Leadership state for group %d could not be read.', $group_id ) );
		}
		$primary   = null;
		$assistant = null;
		if ( null !== ( $row['primary_participant_id'] ?? null ) && '' !== trim( (string) $row['primary_participant_id'] ) ) {
			$primary = self::source_id( $row['primary_participant_id'], 'destination group primary participant' );
		}
		if ( null !== ( $row['assistant_participant_id'] ?? null ) && '' !== trim( (string) $row['assistant_participant_id'] ) ) {
			$assistant = self::source_id( $row['assistant_participant_id'], 'destination group assistant participant' );
		}
		return array(
			'primary_participant_id'   => $primary,
			'assistant_participant_id' => $assistant,
		);
	}

	/**
	 * Require a post-import participant to be eligible for one leadership role.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $group_id       Expected owning group.
	 * @param string $role           Group leadership role.
	 * @throws \LogicException When an unknown internal role is supplied.
	 * @throws \RuntimeException When the participant cannot be verified or is ineligible.
	 */
	private static function assert_effective_group_leader( string $participant_id, int $group_id, string $role ): void {
		global $wpdb;
		if ( ! in_array( $role, array( 'overseer', 'assistant' ), true ) ) {
			throw new \LogicException( 'Unknown imported group leadership role.' );
		}
		$table = Installer::table( 'participants' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id,active,is_elder,is_ministerial_servant FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				$table,
				$participant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Imported group leadership could not be verified.' );
		}
		$qualified = self::source_id( $row['id'] ?? null, 'destination leadership participant' ) === $participant_id
			&& (int) ( $row['group_id'] ?? 0 ) === $group_id
			&& 1 === (int) ( $row['active'] ?? 0 )
			&& ( 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) );
		if ( ! $qualified ) {
			throw new \RuntimeException(
				'overseer' === $role
					? 'An imported group overseer must be an active elder or ministerial servant in the same group.'
					: 'An imported group assistant must be an active elder or ministerial servant in the same group.'
			);
		}
	}

	/**
	 * Find every source participant whose group is absent or blank.
	 *
	 * This preflight reads identifiers and group presence only. It never loads
	 * names, notes, contact details, or encrypted payloads.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @return list<string> Sorted participant identifiers.
	 * @throws \RuntimeException When the source schema or identifier set is unsafe.
	 */
	private static function source_unassigned_participant_ids( \SQLite3 $db ): array {
		if ( ! self::table_exists( $db, 'participants' ) ) {
			return array();
		}
		$participant_columns = self::table_columns( $db, 'participants' );
		if ( ! isset( $participant_columns['id'] ) ) {
			throw new \RuntimeException( 'Required source column participants.id is missing.' );
		}
		$count      = self::table_count( $db, 'participants' );
		$unassigned = isset( $participant_columns['service_group'] )
			? '("service_group" IS NULL OR TRIM(CAST("service_group" AS TEXT), \' \' || CHAR(9) || CHAR(10) || CHAR(11) || CHAR(12) || CHAR(13)) = \'\')'
			: '1=1';
		$result     = $db->query( 'SELECT "id" FROM "participants" WHERE ' . $unassigned . ' ORDER BY "id"' );
		if ( ! $result ) {
			throw new \RuntimeException( 'Unassigned participants could not be inspected safely.' );
		}
		$ids = array();
		while ( true ) {
			$row = $result->fetchArray( SQLITE3_ASSOC );
			if ( false === $row ) {
				break;
			}
			$id         = self::source_id( $row['id'] ?? null, 'unassigned participant' );
			$ids[ $id ] = true;
			if ( count( $ids ) > $count ) {
				$result->finalize();
				throw new \RuntimeException( 'Unassigned participant identifiers are inconsistent.' );
			}
		}
		$result->finalize();
		$ids = array_keys( $ids );
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/**
	 * Read every source participant identifier without loading participant PII.
	 *
	 * The complete, sorted identifier set lets the destination importer acquire
	 * every existing participant lock in the same order used by bulk operations.
	 * Missing destination rows are inserted later and cannot yet be targeted by
	 * a concurrent bulk request.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @return list<string> Sorted source participant identifiers.
	 * @throws \RuntimeException When the source schema or identifier set is unsafe.
	 */
	private static function source_participant_ids( \SQLite3 $db ): array {
		if ( ! self::table_exists( $db, 'participants' ) ) {
			return array();
		}
		$participant_columns = self::table_columns( $db, 'participants' );
		if ( ! isset( $participant_columns['id'] ) ) {
			throw new \RuntimeException( 'Required source column participants.id is missing.' );
		}
		$count  = self::table_count( $db, 'participants' );
		$result = $db->query( 'SELECT "id" FROM "participants" ORDER BY "id"' );
		if ( ! $result ) {
			throw new \RuntimeException( 'Participant identifiers could not be inspected safely.' );
		}
		$ids = array();
		while ( true ) {
			$row = $result->fetchArray( SQLITE3_ASSOC );
			if ( false === $row ) {
				break;
			}
			$id = self::source_id( $row['id'] ?? null, 'participant' );
			if ( isset( $ids[ $id ] ) ) {
				$result->finalize();
				throw new \RuntimeException( 'Source participant identifiers are duplicated.' );
			}
			$ids[ $id ] = true;
		}
		$result->finalize();
		if ( count( $ids ) !== $count ) {
			throw new \RuntimeException( 'Source participant identifiers are inconsistent.' );
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/**
	 * Allow fallback inserts only while creating the first participant checkpoint.
	 *
	 * A matching retry must preserve the rows whose group choices were already
	 * reviewed. If one was deleted, recreating it in the default group could pair
	 * a prior confirmation with a different destination assignment.
	 *
	 * @param array<string,mixed> $checkpoint Inspected checkpoint status.
	 * @return bool Whether the initial stage may insert missing participants.
	 * @throws \RuntimeException When the checkpoint status is malformed.
	 */
	private static function participant_stage_allows_missing( array $checkpoint ): bool {
		$status  = $checkpoint['status'] ?? null;
		$pending = $checkpoint['pending'] ?? null;
		if ( ! is_string( $status ) || ! is_int( $pending ) || $pending < 0 ) {
			throw new \RuntimeException( 'The participant migration checkpoint returned an invalid state.' );
		}
		if ( 'missing' === $status ) {
			if ( 0 !== $pending ) {
				throw new \RuntimeException( 'The participant migration checkpoint returned an invalid state.' );
			}
			return true;
		}
		if ( 'pending' === $status || ( 'complete' === $status && 0 === $pending ) ) {
			return false;
		}
		throw new \RuntimeException( 'The participant migration checkpoint returned an invalid state.' );
	}

	/**
	 * Lock staged participant rows and return their authoritative groups.
	 *
	 * All source IDs and query batches are sorted so imports and bulk operations
	 * acquire every existing participant lock in the same order. Only the first
	 * participant stage may encounter missing ambiguous rows, which are inserted
	 * into the fallback group later in the transaction. A stage retry and full
	 * resume require every checkpoint participant to exist.
	 *
	 * @param array<string> $participant_ids     Sorted ambiguous participant IDs.
	 * @param array<int>    $planned_groups      Exact migration group plan.
	 * @param bool          $allow_missing       Whether missing rows may use the fallback during staging.
	 * @param array<string> $source_participants Complete source ID set; defaults to the ambiguous set for compatibility.
	 * @return array<string,int> Locked participant IDs mapped to groups.
	 * @throws \RuntimeException When a row is missing, duplicated, unscoped, or outside the plan.
	 */
	private static function lock_ambiguous_participant_groups( array $participant_ids, array $planned_groups, bool $allow_missing, array $source_participants = array() ): array {
		global $wpdb;
		$participant_ids = array_values( array_unique( $participant_ids ) );
		sort( $participant_ids, SORT_STRING );
		if ( array() === $source_participants ) {
			$source_participants = $participant_ids;
		} else {
			$source_participants = array_values( array_unique( $source_participants ) );
			sort( $source_participants, SORT_STRING );
			if ( array() !== array_diff( $participant_ids, $source_participants ) ) {
				throw new \RuntimeException( 'The source participant lock set omits a staged participant.' );
			}
		}
		$planned_groups = self::normalize_group_ids( $planned_groups );
		$expected       = array_fill_keys( $participant_ids, true );
		$lock_set       = array_fill_keys( $source_participants, true );
		$seen           = array();
		$groups         = array();
		$table          = Installer::table( 'participants' );
		foreach ( array_chunk( $source_participants, self::BATCH_SIZE ) as $batch ) {
			$in   = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
			$args = array_merge( array( $table ), $batch );
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
					"SELECT id,group_id FROM %i WHERE id IN ($in) ORDER BY BINARY id FOR UPDATE",
					...$args
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				throw new \RuntimeException( 'Participant rows could not be locked safely.' );
			}
			foreach ( $rows as $row ) {
				$id = self::source_id( $row['id'] ?? null, 'destination participant' );
				if ( ! isset( $lock_set[ $id ] ) || isset( $seen[ $id ] ) ) {
					throw new \RuntimeException( 'The participant lock returned an unexpected identifier.' );
				}
				$seen[ $id ] = true;
				if ( ! isset( $expected[ $id ] ) ) {
					continue;
				}
				$group_id = self::bounded_int( $row['group_id'] ?? null, 1, 65535, 'destination participant group' );
				if ( ! in_array( $group_id, $planned_groups, true ) ) {
					throw new \RuntimeException( 'A staged participant belongs to a group outside the exact migration plan.' );
				}
				self::require_group_scope( $group_id );
				self::assert_group_exists( $group_id );
				$groups[ $id ] = $group_id;
			}
		}
		$missing = array_diff_key( $expected, $groups );
		if ( ! $allow_missing && array() !== $missing ) {
			throw new \RuntimeException( 'A staged participant was deleted or is missing; the full import cannot use a fallback group.' );
		}
		ksort( $groups, SORT_STRING );
		return $groups;
	}

	/**
	 * Import participants and return their owning groups.
	 *
	 * @param \SQLite3          $db                 Read-only legacy database.
	 * @param int               $default_group      Fallback group for first-stage inserts.
	 * @param string            $conflict           Existing-row conflict policy.
	 * @param bool              $dry_run            Whether to validate without writing.
	 * @param array<string,int> $locked_groups      Locked groups for existing ambiguous participants.
	 * @param bool              $allow_fallback     Whether missing ambiguous rows may use the fallback.
	 * @return array<string,int> Participant IDs mapped to group IDs.
	 * @throws \RuntimeException When an ambiguous full import has no locked authoritative group.
	 */
	private static function import_participants( \SQLite3 $db, int $default_group, string $conflict, bool $dry_run, array $locked_groups, bool $allow_fallback ): array {
		$columns = array_merge(
			array( 'id', 'first_name', 'last_name', 'gender', 'rating', 'last_assigned_date', 'notes', 'active', 'recommendation_percentage', 'join_date', 'leave_date', 'away_periods', 'service_group', 'created_at', 'is_approved_sound', 'is_approved_attendant' ),
			self::PARTICIPANT_BOOLEAN_COLUMNS
		);

		$groups = array();
		foreach ( self::source_rows( $db, 'participants', $columns, array( 'id', 'first_name', 'last_name', 'gender' ) ) as $row ) {
			$id               = self::source_id( $row['id'] ?? null, 'participant' );
			$raw_source_group = $row['service_group'] ?? null;
			$source_group     = null;
			if ( null !== $raw_source_group && ( ! is_string( $raw_source_group ) || '' !== trim( $raw_source_group ) ) ) {
				$source_group = self::nullable_int( $raw_source_group, 1, 65535 );
			}
			if ( null !== $source_group ) {
				$group_id = $source_group;
			} elseif ( isset( $locked_groups[ $id ] ) ) {
				$group_id = $locked_groups[ $id ];
			} elseif ( $allow_fallback ) {
				$group_id = $default_group;
			} else {
				throw new \RuntimeException( 'An unassigned participant has no locked destination group; fallback is prohibited during full import.' );
			}
			self::require_group_scope( $group_id );
			self::assert_group_exists( $group_id );
			$groups[ $id ] = $group_id;
			$away          = Participants::validate_availability_periods(
				self::json_array( $row['away_periods'] ?? '[]', 'participant away periods', 100000 )
			);
			$private       = self::encrypt_json(
				array(
					'notes'       => self::text( $row['notes'] ?? '', 1000, false, 'participant notes' ),
					'awayPeriods' => $away,
				),
				'participant.private',
				$id,
				$group_id
			);
			$values        = array(
				'group_id'                  => $group_id,
				'first_name'                => self::text( $row['first_name'] ?? null, 100, true, 'participant first name' ),
				'last_name'                 => self::text( $row['last_name'] ?? null, 100, true, 'participant last name' ),
				'gender'                    => self::enum( $row['gender'] ?? null, array( 'M', 'F' ), 'participant gender' ),
				'rating'                    => self::bounded_int( $row['rating'] ?? 1, 1, 5, 'participant rating' ),
				'last_assigned_date'        => self::nullable_datetime( $row['last_assigned_date'] ?? null ),
				'notes'                     => null,
				'away_periods'              => null,
				'private_payload_encrypted' => $private,
				'private_payload_key_id'    => Crypto::key_id(),
				'recommendation_percentage' => self::bounded_int( $row['recommendation_percentage'] ?? 100, 0, 100, 'recommendation percentage' ),
				'join_date'                 => self::nullable_date( $row['join_date'] ?? null ),
				'leave_date'                => self::nullable_date( $row['leave_date'] ?? null ),
				'created_at'                => self::sql_datetime( $row['created_at'] ?? null ),
				'updated_at'                => self::sql_datetime( null ),
			);
			if ( array_key_exists( 'active', $row ) ) {
				$values['active'] = self::boolean_int( $row['active'], 'participant active' );
			}
			$values = array_merge( $values, self::participant_boolean_values( $row ) );
			self::assert_imported_participant_baptism_state( $values );
			self::write_row(
				'participants',
				$id,
				$values,
				$conflict,
				$dry_run,
				static function ( array $existing ) use ( $id, $values, $conflict ): ?array {
					$candidate = 'skip' === $conflict ? $existing : array_replace( $existing, $values );
					self::assert_imported_participant_baptism_state( $candidate );
					if ( 'update' === $conflict ) {
						self::assert_imported_participant_leadership_state( $id, $candidate );
					}
					// The old database does not know "Do not use for meeting parts": who has it here stays at 0%.
					return empty( $existing['is_excluded_from_meeting_parts'] ) ? null : array( 'recommendation_percentage' => 0 );
				}
			);
		}
		return $groups;
	}

	/**
	 * Keep reconciliation imports inside the same publisher-status invariant as
	 * browser writes. A missing baptism column means the schema default (true)
	 * for inserts; update callers merge preserved destination values first.
	 *
	 * @param array<string,mixed> $row Effective imported participant values.
	 * @throws \RuntimeException When an appointment is paired with UBP status.
	 */
	private static function assert_imported_participant_baptism_state( array $row ): void {
		$baptized  = array_key_exists( 'is_baptized', $row ) ? 1 === (int) $row['is_baptized'] : true;
		$appointed = 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 );
		if ( ! $baptized && $appointed ) {
			throw new \RuntimeException( 'An imported elder or ministerial servant must be a baptized publisher.' );
		}
	}

	/**
	 * Prevent reconciliation updates from invalidating current group leadership.
	 *
	 * Existing import groups are locked before participant updates. This fresh
	 * reference read therefore sees the exact leadership pointers whose effective
	 * participant state would be changed by the candidate update; any mismatch
	 * aborts the enclosing destination transaction.
	 *
	 * @param string              $participant_id Participant being reconciled.
	 * @param array<string,mixed> $candidate      Effective destination values after omitted fields are preserved.
	 * @throws \RuntimeException When leadership references are unreadable or the candidate is ineligible.
	 */
	private static function assert_imported_participant_leadership_state( string $participant_id, array $candidate ): void {
		global $wpdb;
		$table = Installer::table( 'groups' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,primary_participant_id,assistant_participant_id FROM %i'
				. ' WHERE deleted_at IS NULL AND merged_into_group_id IS NULL'
				. ' AND (primary_participant_id = %s OR assistant_participant_id = %s)'
				. ' ORDER BY id FOR UPDATE',
				$table,
				$participant_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Current group leadership could not be verified before participant reconciliation.' );
		}

		$candidate_group = filter_var( $candidate['group_id'] ?? null, FILTER_VALIDATE_INT );
		$active          = 1 === (int) ( $candidate['active'] ?? 0 );
		$elder           = 1 === (int) ( $candidate['is_elder'] ?? 0 );
		$servant         = 1 === (int) ( $candidate['is_ministerial_servant'] ?? 0 );
		foreach ( $rows as $row ) {
			$group_id     = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
			$is_primary   = (string) ( $row['primary_participant_id'] ?? '' ) === $participant_id;
			$is_assistant = (string) ( $row['assistant_participant_id'] ?? '' ) === $participant_id;
			if ( ! is_int( $group_id ) || $group_id <= 0 || ( ! $is_primary && ! $is_assistant ) ) {
				throw new \RuntimeException( 'Current group leadership returned an invalid reference.' );
			}
			if ( $is_primary && ( $candidate_group !== $group_id || ! $active || ( ! $elder && ! $servant ) ) ) {
				throw new \RuntimeException( 'A reconciliation import cannot deactivate, move, or demote a current group overseer.' );
			}
			if ( $is_assistant && ( $candidate_group !== $group_id || ! $active || ( ! $elder && ! $servant ) ) ) {
				throw new \RuntimeException( 'A reconciliation import cannot deactivate, move, or demote a current group assistant.' );
			}
		}
	}

	/**
	 * Normalize participant eligibility while preserving frozen legacy flags.
	 *
	 * Existing granular values always win. Deprecated combined values are used
	 * only when the corresponding granular source column did not yet exist.
	 *
	 * @param array<string,mixed> $row Source participant row.
	 * @return array<string,int> Normalized participant boolean columns.
	 */
	private static function participant_boolean_values( array $row ): array {
		$legacy_sound      = self::boolean_int( $row['is_approved_sound'] ?? 0, 'is_approved_sound' );
		$legacy_attendant  = self::boolean_int( $row['is_approved_attendant'] ?? 0, 'is_approved_attendant' );
		$sound_columns     = array( 'is_approved_sound_control', 'is_approved_platform', 'is_approved_roving_mic' );
		$attendant_columns = array( 'is_approved_hall_attendant', 'is_approved_parking_attendant' );
		$defaulted_columns = array( 'is_approved_sunday_chairman', 'is_approved_watchtower_reader', 'is_approved_what_would_you_say', 'is_approved_counselor', 'is_elder', 'is_ministerial_servant', 'is_baptized' );
		$values            = array();
		foreach ( self::PARTICIPANT_BOOLEAN_COLUMNS as $column ) {
			$value = $row[ $column ] ?? 0;
			if ( ! array_key_exists( $column, $row ) ) {
				// An older source may omit these independently defaulted status fields.
				// Let schema defaults cover inserts and preserve destination values on update.
				if ( in_array( $column, $defaulted_columns, true ) ) {
					continue;
				}
				if ( 1 === $legacy_sound && in_array( $column, $sound_columns, true ) ) {
					$value = 1;
				} elseif ( 1 === $legacy_attendant && in_array( $column, $attendant_columns, true ) ) {
					$value = 1;
				}
			}
			$values[ $column ] = self::boolean_int( $value, $column );
		}
		return $values;
	}

	/**
	 * Import field-service reports.
	 *
	 * @param \SQLite3          $db                 Read-only legacy database.
	 * @param array<string,int> $participant_groups Participant IDs mapped to group IDs.
	 * @param string            $conflict           Existing-row conflict policy.
	 * @param bool              $dry_run            Whether to validate without writing.
	 * @throws \RuntimeException When a report references an unknown participant.
	 */
	private static function import_field_service( \SQLite3 $db, array $participant_groups, string $conflict, bool $dry_run ): void {
		if ( ! self::table_exists( $db, 'field_service_reports' ) ) {
			return;
		}
		foreach ( self::source_rows( $db, 'field_service_reports', array( 'id', 'participant_id', 'month', 'year', 'ministry', 'bible_studies', 'hours', 'pioneer_aux', 'remarks', 'created_at', 'updated_at' ) ) as $row ) {
			$id             = self::source_id( $row['id'] ?? null, 'field service report' );
			$participant_id = self::source_id( $row['participant_id'] ?? null, 'field service participant' );
			$group_id       = $participant_groups[ $participant_id ] ?? self::target_participant_group( $participant_id );
			if ( null === $group_id ) {
				throw new \RuntimeException( 'A field-service report references an unknown participant.' );
			}
			self::require_group_scope( $group_id );
			$values = array(
				'participant_id'            => $participant_id,
				'group_id'                  => $group_id,
				'month'                     => self::bounded_int( $row['month'] ?? null, 1, 12, 'report month' ),
				'year'                      => self::bounded_int( $row['year'] ?? null, 2000, 2200, 'report year' ),
				'ministry'                  => self::boolean_int( $row['ministry'] ?? 0, 'report ministry' ),
				'bible_studies'             => self::bounded_int( $row['bible_studies'] ?? 0, 0, 999, 'Bible studies' ),
				'hours'                     => self::nullable_decimal( $row['hours'] ?? null, 0, 9999, 'hours' ),
				'pioneer_aux'               => self::boolean_int( $row['pioneer_aux'] ?? 0, 'pioneer status' ),
				'remarks'                   => null,
				'private_payload_encrypted' => self::encrypt_json( array( 'remarks' => self::text( $row['remarks'] ?? '', 1000, false, 'report remarks' ) ), 'field_service.private', $id, $group_id ),
				'private_payload_key_id'    => Crypto::key_id(),
				'created_at'                => self::sql_datetime( $row['created_at'] ?? null ),
				'updated_at'                => self::sql_datetime( $row['updated_at'] ?? null ),
			);
			self::write_row( 'field_service_reports', $id, $values, $conflict, $dry_run );
		}
	}

	/**
	 * Import meeting schedules and assignments.
	 *
	 * @param \SQLite3 $db       Read-only legacy database.
	 * @param string   $conflict Existing-row conflict policy.
	 * @param bool     $dry_run  Whether to validate without writing.
	 * @return list<string> Participants whose assignment cache may have changed.
	 * @throws \RuntimeException When legacy schedule data is malformed or cannot be imported.
	 */
	private static function import_schedule( \SQLite3 $db, string $conflict, bool $dry_run ): array {
		$cache_participants       = array();
		$archived_support_periods = self::support_archive_periods();
		foreach ( self::source_rows( $db, 'meeting_weeks', array( 'id', 'week_date', 'bible_reading', 'month', 'year', 'created_at' ), array( 'id', 'week_date', 'bible_reading', 'month', 'year' ) ) as $row ) {
			$id     = self::source_id( $row['id'] ?? null, 'meeting week' );
			$values = array(
				'week_date'     => self::text( $row['week_date'] ?? null, 100, true, 'week date' ),
				'bible_reading' => self::text( $row['bible_reading'] ?? null, 200, true, 'Bible reading' ),
				'month'         => self::bounded_int( $row['month'] ?? null, 1, 12, 'meeting month' ),
				'year'          => self::bounded_int( $row['year'] ?? null, 2000, 2200, 'meeting year' ),
				'row_version'   => 1,
				'created_at'    => self::sql_datetime( $row['created_at'] ?? null ),
				'updated_at'    => self::sql_datetime( null ),
			);
			$period = Schedule_Period::for_week( $values );
			if ( null === $period ) {
				throw new \RuntimeException( 'A legacy meeting week has an unresolved date label; correct the source week before migration.' );
			}
			if ( isset( $archived_support_periods[ $period['key'] ] ) ) {
				throw new \RuntimeException( 'Restore the archived support roster month before importing meeting weeks or support assignments into it.' );
			}
			$outcome = self::write_row(
				'meeting_weeks',
				$id,
				$values,
				$conflict,
				$dry_run
			);
			self::record_support_import_touch( 'weeks', $id, $outcome );
		}

		foreach ( self::source_rows( $db, 'meeting_parts', array( 'id', 'meeting_week_id', 'section', 'part_number', 'title', 'duration', 'part_type', 'requires_assistant', 'min_rating', 'song_number', 'delegated', 'start_time_override', 'is_placeholder' ) ) as $row ) {
			$id      = self::source_id( $row['id'] ?? null, 'meeting part' );
			$week_id = self::source_id( $row['meeting_week_id'] ?? null, 'meeting part week' );
			self::require_known_or_target( 'meeting_weeks', $week_id, 'meeting part' );
			$values  = self::normalize_legacy_what_would_you_say_part(
				array(
					'meeting_week_id'     => $week_id,
					'section'             => self::enum( $row['section'] ?? null, array( 'treasures', 'ministry', 'living' ), 'meeting section' ),
					'part_number'         => self::bounded_int( $row['part_number'] ?? null, 0, 1000, 'part number' ),
					'title'               => self::text( $row['title'] ?? null, 500, true, 'part title' ),
					'duration'            => self::nullable_int( $row['duration'] ?? null, 0, 300 ),
					'part_type'           => self::text( $row['part_type'] ?? null, 64, true, 'part type' ),
					'requires_assistant'  => self::boolean_int( $row['requires_assistant'] ?? 0, 'requires assistant' ),
					'min_rating'          => self::bounded_int( $row['min_rating'] ?? 1, 1, 5, 'minimum rating' ),
					'song_number'         => self::nullable_int( $row['song_number'] ?? null, 1, 999 ),
					'delegated'           => self::boolean_int( $row['delegated'] ?? 0, 'delegated' ),
					'start_time_override' => self::nullable_time( $row['start_time_override'] ?? null ),
					'is_placeholder'      => self::boolean_int( $row['is_placeholder'] ?? 0, 'placeholder' ),
					'row_version'         => 1,
					'created_at'          => self::sql_datetime( null ),
					'updated_at'          => self::sql_datetime( null ),
				)
			);
			$outcome = self::write_row(
				'meeting_parts',
				$id,
				$values,
				$conflict,
				$dry_run
			);
			self::record_support_import_touch( 'parts', $id, $outcome );
		}

		foreach ( self::source_rows( $db, 'assignments', array( 'id', 'meeting_part_id', 'participant_id', 'role', 'created_at' ) ) as $row ) {
			$id             = self::source_id( $row['id'] ?? null, 'assignment' );
			$part_id        = self::source_id( $row['meeting_part_id'] ?? null, 'assignment part' );
			$participant_id = self::source_id( $row['participant_id'] ?? null, 'assignment participant' );
			self::require_known_or_target( 'meeting_parts', $part_id, 'assignment' );
			self::require_known_or_target( 'participants', $participant_id, 'assignment' );
			$participant_group = self::$known_groups['participants'][ $participant_id ] ?? self::target_participant_group( $participant_id );
			if ( ! is_int( $participant_group ) || $participant_group <= 0 ) {
				throw new \RuntimeException( 'An imported assignment participant has no authoritative group.' );
			}
			$previous_participant_id = self::locked_destination_assignment_participant( $id );
			if ( null !== $previous_participant_id ) {
				$cache_participants[ $previous_participant_id ] = true;
			}
			$cache_participants[ $participant_id ] = true;
			$outcome                               = self::write_row(
				'assignments',
				$id,
				array(
					'meeting_part_id'             => $part_id,
					'participant_id'              => $participant_id,
					'group_id'                    => $participant_group,
					'role'                        => self::enum( $row['role'] ?? null, array( 'speaker', 'student', 'assistant', 'reader', 'conductor', 'chairman', 'prayer' ), 'assignment role' ),
					'same_week_conflict_override' => 0,
					'is_draft'                    => $dry_run ? 0 : self::imported_name_waits( Schedule_Drafts::MIDWEEK, $part_id ),
					'created_by'                  => get_current_user_id(),
					'created_at'                  => self::sql_datetime( $row['created_at'] ?? null ),
					'updated_at'                  => self::sql_datetime( null ),
				),
				$conflict,
				$dry_run,
				self::keep_waiting_name( $participant_id )
			);
			self::record_support_import_touch( 'assignments', $id, $outcome );
		}

		if ( self::table_exists( $db, 'support_assignments' ) ) {
			foreach ( self::source_rows( $db, 'support_assignments', array( 'id', 'meeting_week_id', 'role', 'participant_id', 'created_at' ) ) as $row ) {
				$id             = self::source_id( $row['id'] ?? null, 'support assignment' );
				$week_id        = self::source_id( $row['meeting_week_id'] ?? null, 'support week' );
				$participant_id = self::source_id( $row['participant_id'] ?? null, 'support participant' );
				self::require_known_or_target( 'meeting_weeks', $week_id, 'support assignment' );
				self::require_known_or_target( 'participants', $participant_id, 'support assignment' );
				$participant_group = self::$known_groups['participants'][ $participant_id ] ?? self::target_participant_group( $participant_id );
				if ( ! is_int( $participant_group ) || $participant_group <= 0 ) {
					throw new \RuntimeException( 'An imported support participant has no authoritative group.' );
				}
				$outcome = self::write_row(
					'support_assignments',
					$id,
					array(
						'meeting_week_id' => $week_id,
						'role'            => self::support_role( $row['role'] ?? null ),
						'participant_id'  => $participant_id,
						'group_id'        => $participant_group,
						'is_draft'        => $dry_run ? 0 : self::imported_name_waits( Schedule_Drafts::SUPPORT, $week_id ),
						'created_by'      => get_current_user_id(),
						'created_at'      => self::sql_datetime( $row['created_at'] ?? null ),
						'updated_at'      => self::sql_datetime( null ),
					),
					$conflict,
					$dry_run,
					self::keep_waiting_name( $participant_id )
				);
				self::record_support_import_touch( 'support', $id, $outcome );
			}
		}

		if ( self::table_exists( $db, 'uploaded_schedules' ) ) {
			foreach ( self::source_rows( $db, 'uploaded_schedules', array( 'id', 'filename', 'month', 'year', 'uploaded_at' ) ) as $row ) {
				$id       = self::source_id( $row['id'] ?? null, 'uploaded schedule' );
				$filename = basename( str_replace( '\\', '/', (string) ( $row['filename'] ?? 'schedule' ) ) );
				self::write_row(
					'uploaded_schedules',
					$id,
					array(
						'filename'    => self::text( $filename, 255, true, 'schedule filename' ),
						'file_sha256' => null,
						'month'       => self::bounded_int( $row['month'] ?? null, 1, 12, 'schedule month' ),
						'year'        => self::bounded_int( $row['year'] ?? null, 2000, 2200, 'schedule year' ),
						'uploaded_by' => get_current_user_id(),
						'uploaded_at' => self::sql_datetime( $row['uploaded_at'] ?? null ),
					),
					$conflict,
					$dry_run
				);
			}
		}

		$participant_ids = array_keys( $cache_participants );
		sort( $participant_ids, SORT_STRING );
		return $participant_ids;
	}

	/**
	 * Whether an imported name waits to be published, like one chosen by hand.
	 *
	 * @param string $kind      Schedule_Drafts::MIDWEEK or Schedule_Drafts::SUPPORT.
	 * @param string $parent_id Its meeting part, or its meeting week for a support duty. Already written.
	 * @return int 1 when it waits, 0 when everybody sees it.
	 * @throws \RuntimeException When the month of its week cannot be read or resolved.
	 */
	private static function imported_name_waits( string $kind, string $parent_id ): int {
		global $wpdb;
		$weeks  = Installer::table( 'meeting_weeks' );
		$week   = Schedule_Drafts::SUPPORT === $kind
			? $wpdb->get_row( $wpdb->prepare( 'SELECT week_date,month,year FROM %i WHERE id = %s', $weeks, $parent_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT w.week_date,w.month,w.year FROM %i w INNER JOIN %i p ON p.meeting_week_id = w.id WHERE p.id = %s', $weeks, Installer::table( 'meeting_parts' ), $parent_id ), ARRAY_A );
		$period = is_array( $week ) ? Schedule_Period::for_week( $week ) : null;
		if ( null === $period ) {
			throw new \RuntimeException( 'The month of an imported assignment could not be resolved.' );
		}
		return (int) Schedule_Drafts::waits( $kind, $period['key'] );
	}

	/**
	 * Keep the mark of a name that is there already: the same person is waiting or
	 * seen as before, and whoever takes the place of a name that waits goes on waiting.
	 *
	 * @param string $participant_id Imported person.
	 * @return callable(array<string,mixed>):array<string,mixed> What write_row() keeps of the existing row.
	 */
	private static function keep_waiting_name( string $participant_id ): callable {
		return static fn( array $existing ): array => ! empty( $existing['is_draft'] ) || (string) ( $existing['participant_id'] ?? '' ) === $participant_id
			? array( 'is_draft' => (int) ! empty( $existing['is_draft'] ) )
			: array();
	}

	/**
	 * Reclassify the exact frozen shape emitted before this part type existed.
	 *
	 * @param array<string,mixed> $values Normalized legacy meeting-part values.
	 * @return array<string,mixed> Import-safe meeting-part values.
	 */
	private static function normalize_legacy_what_would_you_say_part( array $values ): array {
		$title = strtolower( preg_replace( '/\s+/u', ' ', trim( (string) ( $values['title'] ?? '' ) ) ) ?? '' );
		if (
			'ministry' === ( $values['section'] ?? null )
			&& 'talk' === ( $values['part_type'] ?? null )
			&& 6 === ( $values['duration'] ?? null )
			&& 0 === ( $values['requires_assistant'] ?? null )
			&& 0 === ( $values['is_placeholder'] ?? null )
			&& in_array( $title, array( 'what would you say?', 'what would you say' ), true )
		) {
			$values['title']     = 'What Would You Say?';
			$values['part_type'] = 'whatWouldYouSay';
			if ( 4 === ( $values['min_rating'] ?? null ) ) {
				$values['min_rating'] = 1;
			}
		}
		return $values;
	}

	/**
	 * Read current support-roster archive keys for the already-authorized CLI import.
	 *
	 * @return array<string,true> Archived YYYY-MM periods.
	 * @throws \RuntimeException When the setting cannot be read safely.
	 */
	private static function support_archive_periods(): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1',
				Installer::table( 'settings' ),
				'supportArchivedMonths'
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Support roster archive state could not be read safely before import.' );
		}
		if ( null === $row ) {
			return array();
		}
		if ( ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			throw new \RuntimeException( 'Support roster archive state is not readable safely before import.' );
		}
		try {
			$months = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'Support roster archive state is invalid before import.', 0, $error );
		}
		if ( ! is_array( $months ) || count( $months ) > 120 ) {
			throw new \RuntimeException( 'Support roster archive state is invalid before import.' );
		}
		$out = array();
		foreach ( $months as $month ) {
			$matches = array();
			if (
				! is_string( $month )
				|| 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $matches )
				|| (int) $matches[1] < 2000
				|| (int) $matches[1] > 2200
			) {
				throw new \RuntimeException( 'Support roster archive state is invalid before import.' );
			}
			$out[ $month ] = true;
		}
		return $out;
	}

	/**
	 * Reject contradictory legacy scheduling rows before any destination write.
	 *
	 * The read counters are restored because the authoritative import routines
	 * read these rows again; preflight must not inflate the migration report.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @throws \RuntimeException When the frozen source violates a runtime invariant.
	 */
	private static function preflight_legacy_support_conflicts( \SQLite3 $db ): void {
		$stats = self::$stats;
		try {
			self::assert_support_integrity_source_bounds( $db );
			$week_dates = self::preflight_legacy_week_dates( $db );
			self::preflight_legacy_public_talk_conflicts( $db );
			self::preflight_legacy_circuit_visit_conflicts( $db );

			if ( ! self::table_exists( $db, 'support_assignments' ) || 0 === self::table_count( $db, 'support_assignments' ) ) {
				return;
			}

			$support_by_week_participant         = array();
			$midweek_support_by_week_participant = array();
			$weekend_support_rows                = array();
			foreach ( self::source_rows( $db, 'support_assignments', array( 'id', 'meeting_week_id', 'role', 'participant_id' ), array( 'id', 'meeting_week_id', 'role', 'participant_id' ) ) as $row ) {
				self::source_id( $row['id'] ?? null, 'support assignment' );
				$week_id        = self::source_id( $row['meeting_week_id'] ?? null, 'support week' );
				$participant_id = self::source_id( $row['participant_id'] ?? null, 'support participant' );
				$role           = self::support_role( $row['role'] ?? null );
				if ( ! isset( $week_dates[ $week_id ] ) ) {
					throw new \RuntimeException( 'A legacy support assignment references a meeting week absent from the frozen source; include the complete schedule before import.' );
				}
				$key = $week_id . '|' . $participant_id;
				if ( isset( $support_by_week_participant[ $key ] ) ) {
					throw new \RuntimeException( sprintf( 'The legacy roster gives one participant more than one support role for the meeting on %s; reconcile that week before import.', $week_dates[ $week_id ]['meeting'] ) );
				}
				$support_by_week_participant[ $key ] = true;
				if ( Support_Roles::applies_to( $role, 'midweek' ) ) {
					$midweek_support_by_week_participant[ $key ] = true;
				}
				if ( Support_Roles::applies_to( $role, 'weekend' ) ) {
					$weekend_support_rows[] = array(
						'week_id'        => $week_id,
						'participant_id' => $participant_id,
					);
				}
			}

			$part_contexts = array();
			if ( self::table_exists( $db, 'meeting_parts' ) ) {
				foreach ( self::source_rows( $db, 'meeting_parts', array( 'id', 'meeting_week_id', 'part_type' ), array( 'id', 'meeting_week_id', 'part_type' ) ) as $row ) {
					$part_id                   = self::source_id( $row['id'] ?? null, 'meeting part' );
					$part_contexts[ $part_id ] = array(
						'week_id'   => self::source_id( $row['meeting_week_id'] ?? null, 'meeting part week' ),
						'part_type' => self::text( $row['part_type'] ?? null, 64, true, 'meeting part type' ),
					);
				}
			}
			if ( self::table_exists( $db, 'assignments' ) ) {
				foreach ( self::source_rows( $db, 'assignments', array( 'meeting_part_id', 'participant_id', 'role' ), array( 'meeting_part_id', 'participant_id', 'role' ) ) as $row ) {
					$part_id        = self::source_id( $row['meeting_part_id'] ?? null, 'assignment part' );
					$participant_id = self::source_id( $row['participant_id'] ?? null, 'assignment participant' );
					$part_context   = $part_contexts[ $part_id ] ?? null;
					$week_id        = is_array( $part_context ) ? (string) $part_context['week_id'] : null;
					$is_chairman    = is_array( $part_context )
						&& 'chairman' === (string) $part_context['part_type']
						&& 'chairman' === (string) ( $row['role'] ?? '' );
					if ( $is_chairman && null !== $week_id && isset( $midweek_support_by_week_participant[ $week_id . '|' . $participant_id ] ) ) {
						throw new \RuntimeException( sprintf( 'The legacy schedule gives the meeting chairman a support duty for the meeting on %s; reconcile that week before import.', $week_dates[ $week_id ]['meeting'] ) );
					}
				}
			}

			$support_by_sunday_participant = array();
			foreach ( $weekend_support_rows as $support_row ) {
				$support_by_sunday_participant[ $week_dates[ $support_row['week_id'] ]['sunday'] . '|' . $support_row['participant_id'] ] = true;
			}

			$talk_columns = self::table_exists( $db, 'public_talks' ) ? self::table_columns( $db, 'public_talks' ) : array();
			$duty_columns = array_values(
				array_filter(
					array( 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id' ),
					static fn( string $column ): bool => isset( $talk_columns[ $column ] )
				)
			);
			if ( array() !== $duty_columns ) {
				$fields = array_merge( array( 'date', 'status' ), $duty_columns );
				if ( isset( $talk_columns['is_local'] ) ) {
					$fields[] = 'is_local';
				}
				foreach ( self::source_rows( $db, 'public_talks', $fields, array( 'date' ) ) as $row ) {
					$status = self::enum( $row['status'] ?? 'planned', array( 'planned', 'invited', 'confirmed', 'cancelled' ), 'talk status' );
					if ( 'cancelled' === $status ) {
						continue;
					}
					$date = self::date( $row['date'] ?? null, 'talk date' );
					foreach ( self::public_talk_duty_participant_ids( $row, true ) as $participant_id ) {
						if ( isset( $support_by_sunday_participant[ $date . '|' . $participant_id ] ) ) {
							throw new \RuntimeException( sprintf( 'The legacy schedule gives a public-talk duty participant a support duty on the weekend meeting date %s; reconcile that date before import.', $date ) );
						}
					}
				}
			}
		} finally {
			self::$stats = $stats;
		}
	}

	/**
	 * Reject ambiguous circuit-program snapshots before any destination write.
	 *
	 * Older SQLite sources could contain more than one circuit visit starting in
	 * the same Monday-to-Sunday week. Runtime reads keep those sites accessible so
	 * an administrator can reconcile them, but a fresh import must never recreate
	 * that ambiguity.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @throws \RuntimeException When two circuit visits own the same meeting week.
	 */
	private static function preflight_legacy_circuit_visit_conflicts( \SQLite3 $db ): void {
		if ( ! self::table_exists( $db, 'congregation_events' ) ) {
			return;
		}

		$by_week = array();
		foreach ( self::source_rows( $db, 'congregation_events', array( 'id', 'type', 'start_date', 'end_date' ), array( 'id', 'type', 'start_date', 'end_date' ) ) as $row ) {
			self::source_id( $row['id'] ?? null, 'event' );
			$type = self::enum( $row['type'] ?? null, Events::TYPES, 'event type' );
			if ( 'circuit-visit' !== $type ) {
				continue;
			}
			$start = self::date( $row['start_date'] ?? null, 'event start' );
			$end   = self::date( $row['end_date'] ?? null, 'event end' );
			if ( $end < $start ) {
				throw new \RuntimeException( 'An event ends before it starts.' );
			}
			$calendar = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start, new \DateTimeZone( 'UTC' ) );
			if ( false === $calendar ) {
				throw new \RuntimeException( 'A circuit-visit date could not be evaluated safely.' );
			}
			$week_start = $calendar
				->modify( sprintf( '-%d days', (int) $calendar->format( 'N' ) - 1 ) )
				->format( 'Y-m-d' );
			if ( isset( $by_week[ $week_start ] ) ) {
				throw new \RuntimeException( sprintf( 'More than one legacy circuit visit starts in the meeting week of %s; reconcile the duplicate events before import.', $week_start ) );
			}
			$by_week[ $week_start ] = true;
		}
	}

	/**
	 * Validate the merged destination event set while the import transaction holds.
	 *
	 * Source preflight alone cannot detect a different destination ID that already
	 * owns the source event's Monday-start week. Locking and checking the complete
	 * bounded set after event writes makes both insert and update collision modes
	 * roll back instead of committing an ambiguous schedule.
	 *
	 * @throws \RuntimeException When destination events cannot be read or conflict.
	 */
	private static function assert_destination_circuit_visit_integrity(): void {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,start_date FROM %i WHERE type = %s ORDER BY start_date,id LIMIT 1001 FOR UPDATE',
				Installer::table( 'congregation_events' ),
				'circuit-visit'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Destination circuit-visit events could not be checked safely.' );
		}
		if ( count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The destination circuit-visit history exceeds the migration safety bound.' );
		}

		$by_week = array();
		foreach ( $rows as $row ) {
			self::source_id( $row['id'] ?? null, 'destination event' );
			$start    = self::date( $row['start_date'] ?? null, 'destination circuit-visit start' );
			$calendar = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start, new \DateTimeZone( 'UTC' ) );
			if ( false === $calendar ) {
				throw new \RuntimeException( 'A destination circuit-visit date could not be evaluated safely.' );
			}
			$week_start = $calendar
				->modify( sprintf( '-%d days', (int) $calendar->format( 'N' ) - 1 ) )
				->format( 'Y-m-d' );
			if ( isset( $by_week[ $week_start ] ) ) {
				throw new \RuntimeException( sprintf( 'More than one destination circuit visit owns the meeting week of %s; reconcile the duplicate events before import.', $week_start ) );
			}
			$by_week[ $week_start ] = true;
		}
	}

	/**
	 * Resolve every source week and reject duplicate midweek or weekend dates.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @return array<string,array{start:string,end:string,meeting:string,weekend:string,sunday:string}> Resolved dates keyed by week ID.
	 * @throws \RuntimeException When a source week is malformed or resolves to a duplicate date.
	 */
	private static function preflight_legacy_week_dates( \SQLite3 $db ): array {
		if ( ! self::table_exists( $db, 'meeting_weeks' ) ) {
			return array();
		}
		$week_dates = array();
		$by_meeting = array();
		$by_sunday  = array();
		foreach ( self::source_rows( $db, 'meeting_weeks', array( 'id', 'week_date', 'month', 'year' ), array( 'id', 'week_date', 'month', 'year' ) ) as $row ) {
			$week_id = self::source_id( $row['id'] ?? null, 'meeting week' );
			$week    = array(
				'week_date' => self::text( $row['week_date'] ?? null, 100, true, 'week date' ),
				'month'     => self::bounded_int( $row['month'] ?? null, 1, 12, 'meeting month' ),
				'year'      => self::bounded_int( $row['year'] ?? null, 2000, 2200, 'meeting year' ),
			);
			$dates   = Support_Digests::resolved_dates( $week );
			if ( null === $dates ) {
				throw new \RuntimeException( 'A legacy meeting-week date cannot be resolved; correct the source schedule before migration.' );
			}
			if ( isset( $by_meeting[ $dates['meeting'] ] ) || isset( $by_sunday[ $dates['sunday'] ] ) ) {
				throw new \RuntimeException( sprintf( 'The legacy schedule resolves more than one meeting week to a midweek or weekend meeting date %s; reconcile the source schedule before import.', isset( $by_meeting[ $dates['meeting'] ] ) ? $dates['meeting'] : $dates['sunday'] ) );
			}
			$by_meeting[ $dates['meeting'] ] = $week_id;
			$by_sunday[ $dates['sunday'] ]   = $week_id;
			$week_dates[ $week_id ]          = $dates;
		}
		return $week_dates;
	}

	/**
	 * Reject structurally invalid or overlapping public-talk duties in source.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @throws \RuntimeException When a source public-talk duty is structurally invalid or overlaps.
	 */
	private static function preflight_legacy_public_talk_conflicts( \SQLite3 $db ): void {
		if ( ! self::table_exists( $db, 'public_talks' ) || 0 === self::table_count( $db, 'public_talks' ) ) {
			return;
		}
		$columns      = self::table_columns( $db, 'public_talks' );
		$duty_columns = array_values(
			array_filter(
				array( 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id' ),
				static fn( string $column ): bool => isset( $columns[ $column ] )
			)
		);
		if ( array() === $duty_columns ) {
			return;
		}
		$fields = array_merge( array( 'date', 'status' ), $duty_columns );
		if ( isset( $columns['is_local'] ) ) {
			$fields[] = 'is_local';
		}
		$by_date_participant = array();
		foreach ( self::source_rows( $db, 'public_talks', $fields, array( 'date' ) ) as $row ) {
			$date   = self::date( $row['date'] ?? null, 'talk date' );
			$status = self::enum( $row['status'] ?? 'planned', array( 'planned', 'invited', 'confirmed', 'cancelled' ), 'talk status' );
			self::assert_public_talk_import_structure( $row, $date, true );
			$duties = self::public_talk_duty_participant_values( $row, true );
			if ( 'cancelled' === $status ) {
				continue;
			}
			foreach ( $duties as $participant_id ) {
				$key = $date . '|' . $participant_id;
				if ( isset( $by_date_participant[ $key ] ) ) {
					throw new \RuntimeException( sprintf( 'The legacy schedule gives one participant public-talk duties in more than one record on weekend meeting date %s; reconcile that date before import.', $date ) );
				}
				$by_date_participant[ $key ] = true;
			}
		}
	}

	/**
	 * Return unique participant IDs for internal public-talk duties.
	 *
	 * @param array<string,mixed> $row    Public-talk row.
	 * @param bool                $strict Whether source values require strict validation.
	 * @return list<string> Unique duty participant IDs.
	 */
	private static function public_talk_duty_participant_ids( array $row, bool $strict ): array {
		return array_values( array_unique( self::public_talk_duty_participant_values( $row, $strict ) ) );
	}

	/**
	 * Return public-talk duty IDs while preserving within-record duplicates.
	 *
	 * @param array<string,mixed> $row    Public-talk row.
	 * @param bool                $strict Whether source values require strict validation.
	 * @return list<string> Duty participant IDs, including duplicates.
	 * @throws \RuntimeException When a strict source value is malformed.
	 */
	private static function public_talk_duty_participant_values( array $row, bool $strict ): array {
		$is_local = $strict
			? 1 === self::boolean_int( $row['is_local'] ?? 1, 'talk locality' )
			: 1 === (int) ( $row['is_local'] ?? 0 );
		$values   = array(
			$is_local ? $row['speaker_participant_id'] ?? null : null,
			$row['chairman_participant_id'] ?? null,
			$row['watchtower_reader_participant_id'] ?? null,
		);
		$ids      = array();
		foreach ( $values as $value ) {
			if ( null === $value || '' === trim( (string) $value ) ) {
				continue;
			}
			$ids[] = $strict ? self::source_id( $value, 'public talk duty participant' ) : trim( (string) $value );
		}
		return $ids;
	}

	/**
	 * Enforce locality-independent weekend-role and same-record structure.
	 *
	 * @param array<string,mixed> $row    Public-talk row.
	 * @param string              $date   Validated public-talk date.
	 * @param bool                $strict Whether source values require strict validation.
	 * @throws \RuntimeException When the role structure cannot be imported safely.
	 */
	private static function assert_public_talk_import_structure( array $row, string $date, bool $strict ): void {
		$duties = self::public_talk_duty_participant_values( $row, $strict );
		if ( count( $duties ) !== count( array_unique( $duties ) ) ) {
			throw new \RuntimeException( sprintf( 'A public talk gives one participant more than one duty on %s; reconcile that talk before import.', $date ) );
		}
		$has_sunday_role = '' !== trim( (string) ( $row['chairman_participant_id'] ?? '' ) )
			|| '' !== trim( (string) ( $row['watchtower_reader_participant_id'] ?? '' ) );
		if ( $has_sunday_role && ! self::is_weekend_date( $date ) ) {
			throw new \RuntimeException( sprintf( 'A public talk assigns a weekend chairman or Watchtower reader on date %s, which is not the configured weekend meeting day; reconcile that talk before import.', $date ) );
		}
	}

	/**
	 * Determine whether a validated ISO date is the configured weekend meeting day.
	 *
	 * @param string $date Validated ISO calendar date.
	 */
	private static function is_weekend_date( string $date ): bool {
		$calendar = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $calendar || $calendar->format( 'Y-m-d' ) !== $date ) {
			return false;
		}
		$profile = Congregation_Profile::values();
		return (string) Congregation_Profile::weekday_iso( (string) $profile['weekendMeetingDay'] ) === $calendar->format( 'N' );
	}

	/**
	 * Keep integrity maps within a predictable WP-CLI memory envelope.
	 *
	 * Fifty thousand rows per relevant table covers long normal histories while
	 * keeping the several identifier-only maps within a controlled memory bound.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 * @throws \RuntimeException When a relevant source table exceeds the bound.
	 */
	private static function assert_support_integrity_source_bounds( \SQLite3 $db ): void {
		foreach ( array( 'meeting_weeks', 'meeting_parts', 'assignments', 'support_assignments', 'public_talks' ) as $table ) {
			if ( self::table_exists( $db, $table ) && self::table_count( $db, $table ) > self::MAX_SUPPORT_INTEGRITY_ROWS ) {
				throw new \RuntimeException( sprintf( 'Source table %s exceeds the %d-row support-integrity memory bound; split or archive old history before import.', $table, self::MAX_SUPPORT_INTEGRITY_ROWS ) );
			}
		}
	}

	/** Reset destination-row scope for a new import command. */
	private static function reset_support_import_touches(): void {
		self::$support_import_touches = array(
			'weeks'       => array(),
			'parts'       => array(),
			'assignments' => array(),
			'support'     => array(),
			'talks'       => array(),
		);
	}

	/**
	 * Remember a row actually inserted or updated by the import transaction.
	 *
	 * @param string $kind    Touch category.
	 * @param string $id      Destination row identifier.
	 * @param string $outcome Import write outcome.
	 * @throws \RuntimeException When the internal touch category is invalid.
	 */
	private static function record_support_import_touch( string $kind, string $id, string $outcome ): void {
		if ( 'skipped' === $outcome ) {
			return;
		}
		if ( ! isset( self::$support_import_touches[ $kind ] ) ) {
			throw new \RuntimeException( 'An internal import touch category is invalid.' );
		}
		self::$support_import_touches[ $kind ][ $id ] = true;
	}

	/**
	 * Validate the merged destination state before the import may commit.
	 *
	 * Only a touched row, or a date relationship changed by a touched week, can
	 * trigger a rejection. Unrelated destination defects remain outside scope.
	 *
	 * @throws \RuntimeException When the bounded merged destination state is unsafe.
	 */
	private static function assert_touched_destination_support_integrity(): void {
		global $wpdb;
		$touches = self::$support_import_touches;
		if ( ! array_filter( $touches, static fn( array $ids ): bool => array() !== $ids ) ) {
			return;
		}

		$limit   = self::MAX_SUPPORT_INTEGRITY_ROWS + 1;
		$weeks   = self::destination_import_rows(
			$wpdb->prepare( 'SELECT id,week_date,month,year FROM %i ORDER BY id LIMIT %d', Installer::table( 'meeting_weeks' ), $limit ),
			'meeting weeks'
		);
		$support = self::destination_import_rows(
			$wpdb->prepare( 'SELECT id,meeting_week_id,role,participant_id FROM %i ORDER BY id LIMIT %d', Installer::table( 'support_assignments' ), $limit ),
			'support assignments'
		);
		$meeting = self::destination_import_rows(
			$wpdb->prepare(
				'SELECT a.id,a.meeting_part_id,mp.meeting_week_id,a.participant_id,a.role,mp.part_type FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id ORDER BY a.id LIMIT %d',
				Installer::table( 'assignments' ),
				Installer::table( 'meeting_parts' ),
				$limit
			),
			'meeting assignments'
		);
		$talks   = self::destination_import_rows(
			$wpdb->prepare( 'SELECT id,date,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,status,is_local FROM %i ORDER BY id LIMIT %d', Installer::table( 'public_talks' ), $limit ),
			'public talks'
		);

		$week_dates = array();
		foreach ( $weeks as $week ) {
			$week_id = (string) ( $week['id'] ?? '' );
			if ( '' !== $week_id ) {
				$week_dates[ $week_id ] = Support_Digests::resolved_dates( $week );
			}
		}

		$support_rows        = array();
		$by_week_participant = array();
		foreach ( $support as $row ) {
			$id             = (string) ( $row['id'] ?? '' );
			$week_id        = (string) ( $row['meeting_week_id'] ?? '' );
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( '' === $id || '' === $week_id || '' === $participant_id ) {
				continue;
			}
			$normalized = array(
				'id'             => $id,
				'week_id'        => $week_id,
				'role'           => (string) ( $row['role'] ?? '' ),
				'participant_id' => $participant_id,
			);
			$key        = $week_id . '|' . $participant_id;
			foreach ( $by_week_participant[ $key ] ?? array() as $peer ) {
				if ( isset( $touches['support'][ $id ] ) || isset( $touches['support'][ $peer['id'] ] ) ) {
					throw new \RuntimeException( 'The merged roster gives one participant more than one support role in a meeting week; the import was rolled back.' );
				}
			}
			$by_week_participant[ $key ][] = $normalized;
			$support_rows[]                = $normalized;
		}

		$meeting_rows                = array();
		$meeting_by_week_participant = array();
		foreach ( $meeting as $row ) {
			$week_id        = (string) ( $row['meeting_week_id'] ?? '' );
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( '' === $week_id || '' === $participant_id ) {
				continue;
			}
			$normalized = array(
				'id'             => (string) ( $row['id'] ?? '' ),
				'part_id'        => (string) ( $row['meeting_part_id'] ?? '' ),
				'week_id'        => $week_id,
				'participant_id' => $participant_id,
				'is_chairman'    => 'chairman' === (string) ( $row['role'] ?? '' )
					&& 'chairman' === (string) ( $row['part_type'] ?? '' ),
			);
			$meeting_by_week_participant[ $week_id . '|' . $participant_id ][] = $normalized;
			$meeting_rows[] = $normalized;
		}
		foreach ( $support_rows as $row ) {
			if ( ! Support_Roles::applies_to( $row['role'], 'midweek' ) ) {
				continue;
			}
			$key = $row['week_id'] . '|' . $row['participant_id'];
			foreach ( $meeting_by_week_participant[ $key ] ?? array() as $assignment ) {
				if (
					true === $assignment['is_chairman']
					&& ( isset( $touches['support'][ $row['id'] ] ) || isset( $touches['assignments'][ $assignment['id'] ] ) || isset( $touches['parts'][ $assignment['part_id'] ] ) )
				) {
					throw new \RuntimeException( 'The merged schedule gives the meeting chairman a support duty in the same meeting week; the import was rolled back.' );
				}
			}
		}

		$context_weeks = $touches['weeks'];
		foreach ( $support_rows as $row ) {
			if ( isset( $touches['support'][ $row['id'] ] ) ) {
				$context_weeks[ $row['week_id'] ] = true;
			}
		}
		foreach ( $meeting_rows as $row ) {
			if ( isset( $touches['assignments'][ $row['id'] ] ) || isset( $touches['parts'][ $row['part_id'] ] ) ) {
				$context_weeks[ $row['week_id'] ] = true;
			}
		}

		foreach ( $talks as $talk ) {
			$talk_id = (string) ( $talk['id'] ?? '' );
			if ( ! isset( $touches['talks'][ $talk_id ] ) ) {
				continue;
			}
			$date = self::date( $talk['date'] ?? null, 'talk date' );
			self::assert_public_talk_import_structure( $talk, $date, false );
			if ( 'cancelled' === (string) ( $talk['status'] ?? '' ) ) {
				continue;
			}
			$duties = self::public_talk_duty_participant_ids( $talk, false );
			if ( array() === $duties ) {
				continue;
			}
			foreach ( $week_dates as $week_id => $dates ) {
				if ( is_array( $dates ) && $date === $dates['sunday'] ) {
					$context_weeks[ $week_id ] = true;
				}
			}
		}
		foreach ( array_keys( $context_weeks ) as $week_id ) {
			if ( ! array_key_exists( $week_id, $week_dates ) ) {
				throw new \RuntimeException( 'An imported relationship references a destination meeting week that does not exist; the import was rolled back.' );
			}
		}

		$weeks_by_meeting = array();
		$weeks_by_sunday  = array();
		foreach ( $week_dates as $week_id => $dates ) {
			if ( ! is_array( $dates ) ) {
				if ( isset( $context_weeks[ $week_id ] ) ) {
					throw new \RuntimeException( 'An imported relationship uses a destination week whose date cannot be resolved; the import was rolled back.' );
				}
				continue;
			}
			$weeks_by_meeting[ $dates['meeting'] ][] = $week_id;
			$weeks_by_sunday[ $dates['sunday'] ][]   = $week_id;
		}
		foreach ( array( $weeks_by_meeting, $weeks_by_sunday ) as $weeks_by_date ) {
			foreach ( $weeks_by_date as $date => $week_ids ) {
				if ( count( $week_ids ) < 2 ) {
					continue;
				}
				foreach ( $week_ids as $week_id ) {
					if ( isset( $context_weeks[ $week_id ] ) ) {
						throw new \RuntimeException( sprintf( 'The merged schedule resolves more than one meeting week to date %s; the import was rolled back.', $date ) );
					}
				}
			}
		}

		$talks_by_date_participant = array();
		foreach ( $talks as $talk ) {
			$talk_id = (string) ( $talk['id'] ?? '' );
			$date    = (string) ( $talk['date'] ?? '' );
			if ( '' === $date || 'cancelled' === (string) ( $talk['status'] ?? '' ) ) {
				continue;
			}
			foreach ( self::public_talk_duty_participant_values( $talk, false ) as $participant_id ) {
				$key = $date . '|' . $participant_id;
				foreach ( $talks_by_date_participant[ $key ] ?? array() as $peer_id ) {
					if ( isset( $touches['talks'][ $talk_id ] ) || isset( $touches['talks'][ $peer_id ] ) ) {
						throw new \RuntimeException( sprintf( 'The merged schedule gives one participant more than one public-talk duty on weekend meeting date %s; the import was rolled back.', $date ) );
					}
				}
				$talks_by_date_participant[ $key ][] = $talk_id;
			}
		}
		foreach ( $support_rows as $row ) {
			if ( ! Support_Roles::applies_to( $row['role'], 'weekend' ) ) {
				continue;
			}
			$dates = $week_dates[ $row['week_id'] ] ?? null;
			if ( ! is_array( $dates ) ) {
				if ( isset( $touches['support'][ $row['id'] ] ) || isset( $touches['weeks'][ $row['week_id'] ] ) ) {
					throw new \RuntimeException( 'An imported support duty belongs to a destination week whose date cannot be resolved; the import was rolled back.' );
				}
				continue;
			}
			foreach ( $talks_by_date_participant[ $dates['sunday'] . '|' . $row['participant_id'] ] ?? array() as $talk_id ) {
				if ( isset( $touches['support'][ $row['id'] ] ) || isset( $touches['talks'][ $talk_id ] ) || isset( $touches['weeks'][ $row['week_id'] ] ) ) {
					throw new \RuntimeException( sprintf( 'The merged schedule gives a public-talk duty participant a support duty on weekend meeting date %s; the import was rolled back.', $dates['sunday'] ) );
				}
			}
		}
	}

	/**
	 * Read a bounded destination row set and fail closed on read errors.
	 *
	 * @param string $query   Prepared destination query.
	 * @param string $context Generic row-set name for diagnostics.
	 * @return list<array<string,mixed>> Destination rows.
	 * @throws \RuntimeException When the read fails or exceeds the safety bound.
	 */
	private static function destination_import_rows( string $query, string $context ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The caller supplies a fixed prepared query.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( sprintf( 'Destination %s could not be inspected safely.', $context ) );
		}
		if ( count( $rows ) > self::MAX_SUPPORT_INTEGRITY_ROWS ) {
			throw new \RuntimeException( sprintf( 'Destination %s exceeds the migration safety bound.', $context ) );
		}
		return array_values( $rows );
	}

	/**
	 * Lock an existing destination assignment and return its current participant.
	 *
	 * Capturing the displaced participant before conflict=update is required so
	 * both sides of a reassignment receive a correct denormalized cache value.
	 *
	 * @param string $assignment_id Assignment identifier.
	 * @return string|null Existing participant identifier, when present.
	 * @throws \RuntimeException When the destination row cannot be inspected safely.
	 */
	private static function locked_destination_assignment_participant( string $assignment_id ): ?string {
		global $wpdb;
		Db::clear_error();
		$participant_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT participant_id FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				Installer::table( 'assignments' ),
				$assignment_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'A destination assignment could not be locked for cache reconciliation.' );
		}
		return is_string( $participant_id ) && '' !== $participant_id
			? self::source_id( $participant_id, 'destination assignment participant' )
			: null;
	}

	/**
	 * Recompute participant assignment caches from complete destination history.
	 *
	 * The destination assignment table is authoritative after the merge. Taking
	 * MAX across all destination rows preserves newer destination-only assignments
	 * instead of replacing the cache with an older value from the legacy source.
	 * Participant rows are locked in deterministic batches before they are updated.
	 *
	 * @param array<int|string> $participant_ids Participant identifiers to reconcile.
	 * @throws \RuntimeException When rows cannot be locked or caches cannot be updated.
	 */
	private static function recompute_participant_assignment_caches( array $participant_ids ): void {
		global $wpdb;
		$participant_ids = array_values( array_unique( array_map( static fn( mixed $id ): string => self::source_id( $id, 'assignment cache participant' ), $participant_ids ) ) );
		sort( $participant_ids, SORT_STRING );
		$participants_table = Installer::table( 'participants' );
		$assignments_table  = Installer::table( 'assignments' );
		foreach ( array_chunk( $participant_ids, self::BATCH_SIZE ) as $batch ) {
			$in   = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
			$args = array_merge( array( $participants_table ), $batch );
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
					"SELECT id FROM %i WHERE id IN ($in) ORDER BY BINARY id FOR UPDATE",
					...$args
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || Db::has_error() ) {
				throw new \RuntimeException( 'Participant rows could not be locked for assignment cache reconciliation.' );
			}
			$locked_ids = array_map( static fn( array $row ): string => self::source_id( $row['id'] ?? null, 'locked cache participant' ), $rows );
			sort( $locked_ids, SORT_STRING );
			if ( $locked_ids !== $batch ) {
				throw new \RuntimeException( 'A participant disappeared before assignment cache reconciliation.' );
			}

			$args = array_merge( array( $assignments_table ), $batch );
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
					"SELECT participant_id,MAX(created_at) last_assigned_date FROM %i WHERE participant_id IN ($in) GROUP BY participant_id",
					...$args
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || Db::has_error() ) {
				throw new \RuntimeException( 'Assignment history could not be read for cache reconciliation.' );
			}
			$last_assigned = array();
			foreach ( $rows as $row ) {
				$participant_id                   = self::source_id( $row['participant_id'] ?? null, 'assignment cache history participant' );
				$last_assigned[ $participant_id ] = self::nullable_datetime( $row['last_assigned_date'] ?? null );
			}
			foreach ( $batch as $participant_id ) {
				$result = $wpdb->update(
					$participants_table,
					array( 'last_assigned_date' => $last_assigned[ $participant_id ] ?? null ),
					array( 'id' => $participant_id )
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'A participant assignment cache could not be reconciled.' );
				}
			}
		}
	}

	/**
	 * Import congregation events.
	 *
	 * @param \SQLite3 $db       Read-only legacy database.
	 * @param string   $conflict Existing-row conflict policy.
	 * @param bool     $dry_run  Whether to validate without writing.
	 * @throws \RuntimeException When an event date range is invalid.
	 */
	private static function import_events( \SQLite3 $db, string $conflict, bool $dry_run ): void {
		if ( ! self::table_exists( $db, 'congregation_events' ) ) {
			return;
		}
		foreach ( self::source_rows( $db, 'congregation_events', array( 'id', 'type', 'label', 'start_date', 'end_date', 'notes', 'circuit_overseer_name', 'service_talk_title', 'closing_song_number', 'created_at' ) ) as $row ) {
			$id    = self::source_id( $row['id'] ?? null, 'event' );
			$type  = self::enum( $row['type'] ?? null, Events::TYPES, 'event type' );
			$start = self::date( $row['start_date'] ?? null, 'event start' );
			$end   = self::date( $row['end_date'] ?? null, 'event end' );
			if ( $end < $start ) {
				throw new \RuntimeException( 'An event ends before it starts.' );
			}
			self::write_row(
				'congregation_events',
				$id,
				array(
					'type'                  => $type,
					'label'                 => self::text( $row['label'] ?? null, 190, true, 'event label' ),
					'start_date'            => $start,
					'end_date'              => $end,
					'notes'                 => self::text( $row['notes'] ?? '', Events::NOTES_MAX, false, 'event notes' ),
					'circuit_overseer_name' => 'circuit-visit' === $type ? self::nullable_text( $row['circuit_overseer_name'] ?? null, 190 ) : null,
					'service_talk_title'    => 'circuit-visit' === $type ? self::nullable_text( $row['service_talk_title'] ?? null, 500 ) : null,
					'closing_song_number'   => 'circuit-visit' === $type ? self::nullable_int( $row['closing_song_number'] ?? null, 1, 999 ) : null,
					'created_by'            => get_current_user_id(),
					'created_at'            => self::sql_datetime( $row['created_at'] ?? null ),
					'updated_at'            => self::sql_datetime( null ),
				),
				$conflict,
				$dry_run
			);
		}
	}

	/**
	 * Import public-talk records without legacy media paths.
	 *
	 * @param \SQLite3 $db       Read-only legacy database.
	 * @param string   $conflict Existing-row conflict policy.
	 * @param bool     $dry_run  Whether to validate without writing.
	 * @throws \RuntimeException When a speaker email is invalid.
	 */
	private static function import_talks( \SQLite3 $db, string $conflict, bool $dry_run ): void {
		if ( ! self::table_exists( $db, 'public_talks' ) ) {
			return;
		}
		$source_columns = self::table_columns( $db, 'public_talks' );
		$source_fields  = array( 'id', 'date', 'talk_number', 'title', 'speaker_name', 'speaker_congregation', 'is_local', 'speaker_participant_id', 'song_number', 'has_media', 'media_notes', 'hospitality', 'status', 'notes', 'speaker_email', 'reminded7_at', 'reminded1_at', 'created_at', 'updated_at' );
		foreach ( array( 'chairman_participant_id', 'watchtower_reader_participant_id' ) as $optional_column ) {
			if ( isset( $source_columns[ $optional_column ] ) ) {
				$source_fields[] = $optional_column;
			}
		}
		foreach ( self::source_rows( $db, 'public_talks', $source_fields ) as $row ) {
			$id              = self::source_id( $row['id'] ?? null, 'public talk' );
			$date            = self::date( $row['date'] ?? null, 'talk date' );
			$status          = self::enum( $row['status'] ?? 'planned', array( 'planned', 'invited', 'confirmed', 'cancelled' ), 'talk status' );
			$is_local        = self::boolean_int( $row['is_local'] ?? 1, 'local speaker' );
			$participant_id  = 1 === $is_local && isset( $row['speaker_participant_id'] ) && '' !== trim( (string) $row['speaker_participant_id'] )
				? self::source_id( $row['speaker_participant_id'], 'talk participant' )
				: null;
			$chairman_id     = isset( $row['chairman_participant_id'] ) && '' !== trim( (string) $row['chairman_participant_id'] )
				? self::source_id( $row['chairman_participant_id'], 'public talk chairman' )
				: null;
			$reader_id       = isset( $row['watchtower_reader_participant_id'] ) && '' !== trim( (string) $row['watchtower_reader_participant_id'] )
				? self::source_id( $row['watchtower_reader_participant_id'], 'Watchtower reader' )
				: null;
			$structural_talk = array(
				'is_local'                         => $is_local,
				'speaker_participant_id'           => $participant_id,
				'chairman_participant_id'          => $chairman_id,
				'watchtower_reader_participant_id' => $reader_id,
			);
			self::assert_public_talk_import_structure( $structural_talk, $date, true );
			foreach ( array( $participant_id, $chairman_id, $reader_id ) as $duty_participant_id ) {
				if ( null !== $duty_participant_id ) {
					self::require_known_or_target( 'participants', $duty_participant_id, 'public talk' );
				}
			}
			$email = strtolower( self::text( $row['speaker_email'] ?? '', 254, false, 'speaker email' ) );
			if ( '' !== $email && ! is_email( $email ) ) {
				throw new \RuntimeException( 'A public talk contains an invalid speaker email.' );
			}
			$private = array(
				'speakerName'         => self::text( $row['speaker_name'] ?? '', 120, false, 'speaker name' ),
				'speakerCongregation' => self::text( $row['speaker_congregation'] ?? '', 120, false, 'speaker congregation' ),
				'speakerEmail'        => $email,
				'mediaNotes'          => self::text( $row['media_notes'] ?? '', 1000, false, 'media notes' ),
				'notes'               => self::text( $row['notes'] ?? '', 2000, false, 'talk notes' ),
			);
			$values  = array(
				'date'                          => $date,
				'talk_number'                   => self::nullable_int( $row['talk_number'] ?? null, 1, 999 ),
				'title'                         => self::text( $row['title'] ?? '', 200, false, 'talk title' ),
				'speaker_name'                  => '',
				'speaker_congregation'          => '',
				'is_local'                      => $is_local,
				'speaker_participant_id'        => $participant_id,
				'song_number'                   => self::nullable_int( $row['song_number'] ?? null, 1, 999 ),
				'has_media'                     => self::boolean_int( $row['has_media'] ?? 0, 'has media' ),
				'media_notes'                   => '',
				'hospitality'                   => self::boolean_int( $row['hospitality'] ?? 0, 'hospitality' ),
				'status'                        => $status,
				'notes'                         => '',
				'speaker_payload_encrypted'     => self::encrypt_json( $private, 'talk.speaker', $id, null ),
				'speaker_payload_key_id'        => Crypto::key_id(),
				'speaker_email'                 => '',
				'speaker_email_encrypted'       => null,
				'reminded7_at'                  => self::nullable_datetime( $row['reminded7_at'] ?? null ),
				'reminded1_at'                  => self::nullable_datetime( $row['reminded1_at'] ?? null ),
				'media_id'                      => null,
				'row_version'                   => 1,
				'created_at'                    => self::sql_datetime( $row['created_at'] ?? null ),
				'updated_at'                    => self::sql_datetime( $row['updated_at'] ?? null ),
				// The older source knows no livestreams.
				'kind'                          => Public_Talks::TALK,
				'opening_prayer_participant_id' => null,
				'closing_prayer_participant_id' => null,
			);
			if ( isset( $source_columns['chairman_participant_id'] ) ) {
				$values['chairman_participant_id'] = $chairman_id;
			}
			if ( isset( $source_columns['watchtower_reader_participant_id'] ) ) {
				$values['watchtower_reader_participant_id'] = $reader_id;
			}
			// Imported names wait to be published like names chosen by hand; one that is there already stays as it is.
			$draft_roles = static fn( ?array $existing ): string => Public_Talks::imported_draft_roles( array( 'id' => $id ) + $values, $existing );
			$outcome     = self::write_row(
				'public_talks',
				$id,
				$values + ( $dry_run ? array() : array( 'draft_roles' => $draft_roles( null ) ) ),
				$conflict,
				$dry_run,
				$dry_run ? null : static fn( array $existing ): array => array( 'draft_roles' => $draft_roles( $existing ) )
			);
			self::record_support_import_touch( 'talks', $id, $outcome );
		}
		self::bump_by( 'legacy_media_paths', 'excluded', self::count_nonempty( $db, 'public_talks', 'media_file' ) );
	}

	/**
	 * Import and re-encrypt emergency-planning records.
	 *
	 * @param \SQLite3          $db                 Read-only legacy database.
	 * @param array<string,int> $participant_groups Participant IDs mapped to group IDs.
	 * @param int               $default_group      Fallback group for unassigned records.
	 * @param string            $legacy_env         Environment variable holding the legacy key.
	 * @param string            $conflict           Existing-row conflict policy.
	 * @param bool              $dry_run            Whether to validate without writing.
	 * @throws \RuntimeException When ownership or legacy ciphertext is invalid.
	 */
	private static function import_emergency( \SQLite3 $db, array $participant_groups, int $default_group, string $legacy_env, string $conflict, bool $dry_run ): void {
		if ( ! self::table_exists( $db, 'emergency_families' ) ) {
			return;
		}
		$members_by_family = array();
		if ( self::table_exists( $db, 'emergency_family_members' ) ) {
			foreach ( self::source_rows( $db, 'emergency_family_members', array( 'id', 'family_id', 'participant_id', 'relationship', 'is_primary_contact', 'created_at' ) ) as $member ) {
				$family_id                         = self::source_id( $member['family_id'] ?? null, 'emergency family member family' );
				$members_by_family[ $family_id ][] = $member;
			}
		}

		$family_groups = array();
		foreach ( self::source_rows( $db, 'emergency_families', array( 'id', 'name', 'notes', 'created_at', 'updated_at' ) ) as $row ) {
			$id               = self::source_id( $row['id'] ?? null, 'emergency family' );
			$member_groups    = array();
			$primary_contacts = 0;
			foreach ( $members_by_family[ $id ] ?? array() as $member ) {
				$participant_id    = self::source_id( $member['participant_id'] ?? null, 'emergency family participant' );
				$participant_group = $participant_groups[ $participant_id ] ?? self::target_participant_group( $participant_id );
				if ( null === $participant_group ) {
					throw new \RuntimeException( 'An emergency family references an unknown participant.' );
				}
				$member_groups[ $participant_group ] = true;
				$primary_contacts                   += self::boolean_int( $member['is_primary_contact'] ?? 0, 'primary contact' );
			}
			if ( $primary_contacts > 1 ) {
				throw new \RuntimeException( 'An emergency family has more than one primary contact.' );
			}
			if ( count( $member_groups ) > 1 ) {
				throw new \RuntimeException( 'An emergency family spans multiple groups; reconcile it before import.' );
			}
			$group_id = array() === $member_groups ? $default_group : (int) array_key_first( $member_groups );
			self::require_group_scope( $group_id );
			$family_groups[ $id ] = $group_id;
			self::write_row(
				'emergency_families',
				$id,
				array(
					'group_id'                  => $group_id,
					'name'                      => self::text( $row['name'] ?? null, 190, true, 'family name' ),
					'display_code'              => null,
					'notes'                     => null,
					'private_payload_encrypted' => self::encrypt_json( array( 'notes' => self::text( $row['notes'] ?? '', 1000, false, 'family notes' ) ), 'emergency.family', $id, $group_id ),
					'private_payload_key_id'    => Crypto::key_id(),
					'created_at'                => self::sql_datetime( $row['created_at'] ?? null ),
					'updated_at'                => self::sql_datetime( $row['updated_at'] ?? null ),
				),
				$conflict,
				$dry_run
			);
		}

		foreach ( $members_by_family as $family_id => $members ) {
			if ( ! isset( $family_groups[ $family_id ] ) ) {
				throw new \RuntimeException( 'An emergency family member references an unknown family.' );
			}
			foreach ( $members as $row ) {
				$id             = self::source_id( $row['id'] ?? null, 'emergency family member' );
				$participant_id = self::source_id( $row['participant_id'] ?? null, 'emergency family participant' );
				self::write_row(
					'emergency_family_members',
					$id,
					array(
						'family_id'          => $family_id,
						'participant_id'     => $participant_id,
						'relationship'       => self::text( $row['relationship'] ?? '', 100, false, 'family relationship' ),
						'is_primary_contact' => self::boolean_int( $row['is_primary_contact'] ?? 0, 'primary contact' ),
						'created_at'         => self::sql_datetime( $row['created_at'] ?? null ),
					),
					$conflict,
					$dry_run
				);
			}
		}

		$record_count    = self::table_exists( $db, 'emergency_records' ) ? self::table_count( $db, 'emergency_records' ) : 0;
		$request_count   = self::table_exists( $db, 'emergency_deletion_requests' ) ? self::table_count( $db, 'emergency_deletion_requests' ) : 0;
		$legacy_material = null;
		if ( $record_count + $request_count > 0 ) {
			if ( $record_count > 0 ) {
				self::assert_source_column_bytes( $db, 'emergency_records', 'encrypted_payload', self::MAX_LEGACY_ENVELOPE_BYTES );
			}
			if ( $request_count > 0 ) {
				self::assert_source_column_bytes( $db, 'emergency_deletion_requests', 'encrypted_payload', self::MAX_LEGACY_ENVELOPE_BYTES );
			}
			$legacy_material = getenv( $legacy_env );
			if ( ! is_string( $legacy_material ) || trim( $legacy_material ) === '' ) {
				throw new \RuntimeException( sprintf( 'Legacy emergency rows require the secret in environment variable %s (or use --skip-emergency).', $legacy_env ) );
			}
		}

		$record_groups   = array();
		$record_families = array();
		if ( $record_count > 0 ) {
			foreach ( self::source_rows( $db, 'emergency_records', array( 'id', 'family_id', 'encrypted_payload', 'encryption_version', 'source', 'cloud_submission_id', 'consent_version', 'consented_at', 'submitted_at', 'deletion_requested_at', 'deleted_at', 'created_at', 'updated_at' ) ) as $row ) {
				$id        = self::source_id( $row['id'] ?? null, 'emergency record' );
				$family_id = self::source_id( $row['family_id'] ?? null, 'emergency record family' );
				$group_id  = $family_groups[ $family_id ] ?? self::target_family_group( $family_id );
				if ( null === $group_id ) {
					throw new \RuntimeException( 'An emergency record references an unknown family.' );
				}
				$payload                = self::legacy_decrypt_json( (string) ( $row['encrypted_payload'] ?? '' ), (string) $legacy_material );
				$consent_version        = self::text( $row['consent_version'] ?? 'legacy-import', 80, true, 'consent version' );
				$record_groups[ $id ]   = $group_id;
				$record_families[ $id ] = $family_id;
				self::write_row(
					'emergency_records',
					$id,
					array(
						'family_id'             => $family_id,
						'group_id'              => $group_id,
						'encrypted_payload'     => self::encrypt_json( $payload, 'emergency_record', $id, $group_id ),
						'encryption_version'    => 1,
						'key_id'                => Crypto::key_id(),
						'source'                => 'legacy_' . self::enum( $row['source'] ?? 'local', array( 'local', 'cloud' ), 'emergency source' ),
						'cloud_submission_id'   => self::nullable_text( $row['cloud_submission_id'] ?? null, 120 ),
						'consent_version'       => $consent_version,
						// The legacy local schema retained version/time but not the exact
						// rendered notice hash. Null is honest evidence; never fabricate it.
						'consent_hash'          => null,
						'consented_at'          => self::sql_datetime( $row['consented_at'] ?? null ),
						'submitted_at'          => self::nullable_datetime( $row['submitted_at'] ?? null ),
						'deletion_requested_at' => self::nullable_datetime( $row['deletion_requested_at'] ?? null ),
						'deleted_at'            => self::nullable_datetime( $row['deleted_at'] ?? null ),
						'created_at'            => self::sql_datetime( $row['created_at'] ?? null ),
						'updated_at'            => self::sql_datetime( $row['updated_at'] ?? null ),
					),
					$conflict,
					$dry_run
				);
			}
		}

		if ( $request_count > 0 ) {
			foreach ( self::source_rows( $db, 'emergency_deletion_requests', array( 'id', 'family_id', 'record_id', 'encrypted_payload', 'source', 'cloud_request_id', 'status', 'created_at', 'resolved_at' ) ) as $row ) {
				$id             = self::source_id( $row['id'] ?? null, 'deletion request' );
				$family_id      = isset( $row['family_id'] ) && trim( (string) $row['family_id'] ) !== '' ? self::source_id( $row['family_id'], 'deletion request family' ) : null;
				$record_id      = isset( $row['record_id'] ) && trim( (string) $row['record_id'] ) !== '' ? self::source_id( $row['record_id'], 'deletion request record' ) : null;
				$family_group   = null !== $family_id ? ( $family_groups[ $family_id ] ?? self::target_family_group( $family_id ) ) : null;
				$record_context = null !== $record_id ? self::target_record_context( $record_id ) : null;
				$record_group   = $record_context['group_id'] ?? ( $dry_run && null !== $record_id ? ( $record_groups[ $record_id ] ?? null ) : null );
				$record_family  = $record_context['family_id'] ?? ( $dry_run && null !== $record_id ? ( $record_families[ $record_id ] ?? null ) : null );
				$group_id       = self::validated_deletion_request_group( $family_id, $family_group, $record_id, $record_group, $record_family, $default_group );
				self::require_group_scope( $group_id );
				$payload = self::legacy_decrypt_json( (string) ( $row['encrypted_payload'] ?? '' ), (string) $legacy_material );
				self::write_row(
					'emergency_deletion_requests',
					$id,
					array(
						'family_id'         => $family_id,
						'record_id'         => $record_id,
						'group_id'          => $group_id,
						'encrypted_payload' => self::encrypt_json( $payload, 'emergency_deletion_request', $id, $group_id ),
						'key_id'            => Crypto::key_id(),
						'source'            => 'legacy_' . self::enum( $row['source'] ?? 'local', array( 'local', 'cloud' ), 'deletion request source' ),
						'cloud_request_id'  => self::nullable_text( $row['cloud_request_id'] ?? null, 120 ),
						'status'            => self::enum( $row['status'] ?? 'open', array( 'open', 'resolved' ), 'deletion request status' ),
						'requested_at'      => self::nullable_datetime( $row['created_at'] ?? null ),
						'created_at'        => self::sql_datetime( $row['created_at'] ?? null ),
						'resolved_at'       => self::nullable_datetime( $row['resolved_at'] ?? null ),
						'resolved_by'       => null,
					),
					$conflict,
					$dry_run
				);
			}
		}
	}

	/**
	 * Import the allowlisted non-secret application settings.
	 *
	 * @param \SQLite3 $db       Read-only legacy database.
	 * @param string   $conflict Existing-row conflict policy.
	 * @param bool     $dry_run  Whether to validate without writing.
	 */
	private static function import_settings( \SQLite3 $db, string $conflict, bool $dry_run ): void {
		if ( ! self::table_exists( $db, 'app_settings' ) ) {
			return;
		}
		$allow = array( 'classroomCount', 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder', 'partTypeMinRatings', 'supportDefaultMonth', 'showPreviousMonthInline', 'scheduleArchivedMonths' );
		foreach ( self::setting_rows( $db, $allow ) as $row ) {
			$key = (string) ( $row['key'] ?? '' );
			if ( 'serviceGroups.config' === $key ) {
				continue;
			}
			if ( ! in_array( $key, $allow, true ) ) {
				self::bump( 'app_settings', 'excluded' );
				continue;
			}
			$value = self::safe_setting_value( $key, (string) ( $row['value'] ?? '' ) );
			self::write_keyed(
				'app_settings',
				'setting_key',
				$key,
				array(
					'setting_value' => wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
					'is_encrypted'  => 0,
					'key_id'        => null,
					'updated_by'    => get_current_user_id(),
					'updated_at'    => self::sql_datetime( $row['updated_at'] ?? null ),
				),
				$conflict,
				$dry_run
			);
		}
		self::bump_by( 'app_settings', 'excluded', self::count_settings_except( $db, array_merge( $allow, array( 'serviceGroups.config' ) ) ) );
	}

	/**
	 * Import territory data into one authorized group.
	 *
	 * @param \SQLite3 $db       Read-only legacy territory database.
	 * @param int      $group_id Destination group ID.
	 * @param string   $conflict Existing-row conflict policy.
	 * @param bool     $dry_run  Whether to validate without writing.
	 * @throws \RuntimeException When territory references or dates are invalid.
	 */
	private static function import_territory( \SQLite3 $db, int $group_id, string $conflict, bool $dry_run ): void {
		self::register_source_blank_predicate( $db );
		self::assert_unambiguous_open_territory_assignments( $db );
		$has_boundary_table = self::authorize_congregation_boundary_import( $db );
		if ( ! $dry_run ) {
			self::lock_territory_allocation_groups();
		}
		$assignment_columns = array( 'id', 'territory_id', 'overseer_id', 'service_year', 'date_assigned', 'date_completed', 'created_at' );
		$open_allocation    = array(
			'allocation_type'     => 'service_group',
			'allocation_group_id' => $group_id,
			'allocation_purpose'  => 'field_service',
		);
		$open_territories   = array();
		// Retain the current issue's assigned date; full history is streamed after
		// territories exist, so the date must be known before a territory is written.
		foreach ( self::source_rows( $db, 'assignments', array( 'territory_id', 'date_assigned', 'date_completed' ) ) as $assignment_row ) {
			$legacy_territory_id = self::bounded_int( $assignment_row['territory_id'] ?? null, 1, PHP_INT_MAX, 'assigned territory id' );
			if ( null === self::nullable_date( $assignment_row['date_completed'] ?? null ) ) {
				$open_territories[ $legacy_territory_id ] = self::date( $assignment_row['date_assigned'] ?? null, 'territory assignment date' );
			}
		}

		$territory_ids   = array();
		$territory_plans = array();
		foreach ( self::source_rows( $db, 'territories', array( 'id', 'number', 'locality', 'coordinates', 'highlighted_roads', 'status', 'is_exception', 'exception_reason', 'notes', 'created_at', 'updated_at' ), array( 'id', 'number' ) ) as $row ) {
			$legacy_id                   = self::bounded_int( $row['id'] ?? null, 1, PHP_INT_MAX, 'territory id' );
			$id                          = self::namespaced_id( 'territory', $legacy_id );
			$territory_ids[ $legacy_id ] = $id;
			$coordinates                 = self::coordinates( self::json_array( $row['coordinates'] ?? '[]', 'territory coordinates', self::MAX_JSON_BYTES ), 'territory coordinates', 3 );
			$roads                       = self::roads( self::json_array( $row['highlighted_roads'] ?? '[]', 'highlighted roads', self::MAX_JSON_BYTES ) );
			$status                      = self::enum( $row['status'] ?? 'active', array( 'active', 'retired', 'transferred' ), 'territory status' );
			$is_exception                = self::boolean_int( $row['is_exception'] ?? 0, 'territory exception' );
			$source_allocation           = isset( $open_territories[ $legacy_id ] ) ? $open_allocation : array(
				'allocation_type'     => 'unassigned',
				'allocation_group_id' => null,
				'allocation_purpose'  => 'field_service',
			);
			$outcome                     = self::write_row(
				'territories',
				$id,
				array(
					'group_id'                  => $group_id,
					'allocation_type'           => $source_allocation['allocation_type'],
					'allocation_group_id'       => $source_allocation['allocation_group_id'],
					'allocation_purpose'        => $source_allocation['allocation_purpose'],
					'allocation_assigned_date'  => $open_territories[ $legacy_id ] ?? null,
					'external_id'               => 'service-overseer:' . $legacy_id,
					'number'                    => self::bounded_int( $row['number'] ?? null, 1, 9999, 'territory number' ),
					'locality'                  => self::text( $row['locality'] ?? '', 190, false, 'territory locality' ),
					'notes'                     => null,
					'coordinates'               => null,
					'highlighted_roads'         => null,
					'status'                    => $status,
					'is_exception'              => $is_exception,
					'exception_reason'          => null,
					'geometry_encrypted'        => self::encrypt_json(
						array(
							'coordinates'      => $coordinates,
							'highlightedRoads' => $roads,
						),
						'territory.geometry',
						$id,
						$group_id
					),
					'private_payload_encrypted' => self::encrypt_json(
						array(
							'notes'           => self::text( $row['notes'] ?? '', 1000, false, 'territory notes' ),
							'exceptionReason' => self::text( $row['exception_reason'] ?? '', 500, false, 'exception reason' ),
						),
						'territory.private',
						$id,
						$group_id
					),
					'key_id'                    => Crypto::key_id(),
					'created_at'                => self::sql_datetime( $row['created_at'] ?? null ),
					'updated_at'                => self::sql_datetime( $row['updated_at'] ?? null ),
				),
				$conflict,
				$dry_run,
				static fn( array $existing ): array => self::reconcile_imported_territory_allocation( $existing, $source_allocation, isset( $open_territories[ $legacy_id ] ), $conflict ),
				static function ( array $existing ) use ( $id, $group_id, $coordinates, $roads ): void {
					if ( self::imported_territory_geometry_changed( $existing, $id, $group_id, $coordinates, $roads ) ) {
						self::invalidate_imported_territory_map_card( $id, $group_id );
					}
				}
			);
			self::synchronize_imported_territory_cycle( $id, $dry_run );
			$territory_plans[ $legacy_id ] = array(
				'status'              => $status,
				'is_exception'        => $is_exception,
				'allocation_type'     => $source_allocation['allocation_type'],
				'allocation_group_id' => $source_allocation['allocation_group_id'],
				'allocation_purpose'  => $source_allocation['allocation_purpose'],
				'has_open_assignment' => isset( $open_territories[ $legacy_id ] ),
				'outcome'             => $outcome,
				'dry_run'             => $dry_run,
			);
		}

		$overseers = array();
		if ( self::table_exists( $db, 'overseers' ) ) {
			foreach ( self::source_rows( $db, 'overseers', array( 'id', 'name' ) ) as $row ) {
				$id               = self::bounded_int( $row['id'] ?? null, 1, PHP_INT_MAX, 'legacy overseer id' );
				$overseers[ $id ] = self::text( $row['name'] ?? '', 190, false, 'legacy overseer name' );
				self::bump( 'territory_overseer_credentials', 'excluded' );
			}
		}

		foreach ( self::source_rows( $db, 'assignments', $assignment_columns, array(), true, false ) as $row ) {
			$legacy_id           = self::bounded_int( $row['id'] ?? null, 1, PHP_INT_MAX, 'territory assignment id' );
			$legacy_territory_id = self::bounded_int( $row['territory_id'] ?? null, 1, PHP_INT_MAX, 'assigned territory id' );
			$legacy_overseer_id  = self::bounded_int( $row['overseer_id'] ?? null, 1, PHP_INT_MAX, 'assigned overseer id' );
			if ( ! isset( $territory_ids[ $legacy_territory_id ] ) ) {
				throw new \RuntimeException( 'A territory assignment references an unknown territory.' );
			}
			$id             = self::namespaced_id( 'territory-assignment', $legacy_id );
			$date_assigned  = self::date( $row['date_assigned'] ?? null, 'territory assignment date' );
			$date_completed = self::nullable_date( $row['date_completed'] ?? null );
			if ( null !== $date_completed && $date_completed < $date_assigned ) {
				throw new \RuntimeException( 'A territory assignment was completed before it was assigned.' );
			}
			self::assert_destination_open_assignment_slot(
				$territory_ids[ $legacy_territory_id ],
				$id,
				$date_completed,
				$conflict,
				$territory_plans[ $legacy_territory_id ],
				null === $date_completed ? $open_allocation : null
			);
			self::write_row(
				'territory_assignments',
				$id,
				array(
					'territory_id'       => $territory_ids[ $legacy_territory_id ],
					'group_id'           => $group_id,
					'allocation_purpose' => 'field_service',
					'participant_id'     => null,
					'assignee_type'      => 'overseer',
					'overseer_user_id'   => null,
					'overseer_name'      => $overseers[ $legacy_overseer_id ] ?? ( 'Legacy overseer ' . $legacy_overseer_id ),
					'service_year'       => self::service_year( $row['service_year'] ?? null ),
					'date_assigned'      => $date_assigned,
					'date_completed'     => $date_completed,
					'external_id'        => 'service-overseer-assignment:' . $legacy_id,
					'created_at'         => self::sql_datetime( $row['created_at'] ?? null ),
					'updated_at'         => self::sql_datetime( null ),
				),
				$conflict,
				$dry_run,
				static fn( array $existing ): array => self::validate_imported_assignment_purpose( $existing )
			);
		}

		if ( $has_boundary_table ) {
			foreach ( self::source_rows( $db, 'congregation_boundaries', array( 'id', 'name', 'coordinates', 'created_at' ) ) as $row ) {
				$legacy_id   = self::bounded_int( $row['id'] ?? null, 1, PHP_INT_MAX, 'boundary id' );
				$id          = self::namespaced_id( 'territory-boundary', $legacy_id );
				$coordinates = self::coordinates( self::json_array( $row['coordinates'] ?? '[]', 'boundary coordinates', self::MAX_JSON_BYTES ), 'boundary coordinates', 3 );
				self::write_congregation_boundary(
					$id,
					self::text( $row['name'] ?? '', 190, true, 'boundary name' ),
					$coordinates,
					self::sql_datetime( $row['created_at'] ?? null ),
					$conflict,
					$dry_run
				);
			}
		}
		self::exclude_table( $db, 'settings' );
		self::exclude_table( $db, 'admin_users' );
		self::exclude_table( $db, 'sessions' );
	}

	/**
	 * Lock every authorized active allocation group before any territory row.
	 *
	 * Repeat imports can preserve a manager-selected allocation group that is not
	 * present in the frozen source plan. Locking the complete authorized set in
	 * numeric order keeps those cycle writes in the canonical group-first order.
	 *
	 * @throws \RuntimeException When the transaction or lock set is incomplete.
	 */
	private static function lock_territory_allocation_groups(): void {
		global $wpdb;
		Db::require_transaction();
		$groups = self::normalize_group_ids( self::$authorized_groups );
		if ( array() === $groups ) {
			throw new \RuntimeException( 'Territory allocation import requires an authorized group lock set.' );
		}
		$tokens = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args   = array_merge( array( Installer::table( 'groups' ) ), $groups );
		$rows   = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id FROM %i WHERE id IN ({$tokens}) AND active = 1 AND deleted_at IS NULL ORDER BY id FOR UPDATE",
				...$args
			)
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Territory allocation groups could not be locked safely.' );
		}
		$locked = self::normalize_group_ids( $rows );
		if ( $locked !== $groups ) {
			throw new \RuntimeException( 'An authorized territory allocation group is no longer active.' );
		}
	}

	/**
	 * Lock every authorized group that existed when the import was authorized.
	 *
	 * Group authorization runs under the access-provisioning mutex before the
	 * outer destination transaction begins. Missing source groups cannot be row
	 * locked until this transaction inserts them, but every existing authorized
	 * group must be locked in canonical numeric order before import_groups()
	 * touches an individual source group. This also locks setup placeholders
	 * before the later retirement pass and prevents a preserved lower group from
	 * being acquired after a higher source group.
	 *
	 * @param array<int|string> $new_group_ids Groups confirmed absent during authorization.
	 * @throws \RuntimeException When the transaction, authorization, or lock set is incomplete.
	 */
	private static function lock_existing_import_groups( array $new_group_ids ): void {
		global $wpdb;
		Db::require_transaction();
		$authorized = self::normalize_group_ids( self::$authorized_groups );
		$new_groups = self::normalize_group_ids( $new_group_ids );
		if ( array() !== array_diff( $new_groups, $authorized ) ) {
			throw new \RuntimeException( 'New import groups fall outside the authorized group set.' );
		}
		$existing = array_values( array_diff( $authorized, $new_groups ) );
		if ( array() === $existing ) {
			return;
		}

		$tokens = implode( ',', array_fill( 0, count( $existing ), '%d' ) );
		$args   = array_merge( array( Installer::table( 'groups' ) ), $existing );
		$rows   = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id FROM %i WHERE id IN ({$tokens}) AND active = 1 AND deleted_at IS NULL ORDER BY id FOR UPDATE",
				...$args
			)
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Existing import groups could not be locked safely.' );
		}
		if ( self::normalize_group_ids( $rows ) !== $existing ) {
			throw new \RuntimeException( 'An authorized import group is no longer active.' );
		}
	}

	/**
	 * Refresh and verify the importer's request-local scope against one exact set.
	 *
	 * Newly inserted scopes are visible on this connection before commit, while a
	 * successful rollback exposes the original durable set again. The strict
	 * cache-only Access hook avoids publishing the compatibility usermeta mirror
	 * until the import commits.
	 *
	 * @param array<int|string> $expected_group_ids Exact active groups expected in the current transaction state.
	 * @throws \RuntimeException When authoritative scope state differs or is unreadable.
	 */
	private static function refresh_importer_scope_cache( array $expected_group_ids ): void {
		$actual   = self::refresh_importer_scope_cache_from_database();
		$expected = self::normalize_group_ids( $expected_group_ids );
		if ( $actual !== $expected ) {
			throw new \RuntimeException( 'The importer group scope changed during the transaction.' );
		}
	}

	/**
	 * Re-read the current importer identity and authoritative scope under mutex.
	 *
	 * The capability-only refresh preserves the empty-destination bootstrap
	 * exception. authorize_import_groups() applies operational scope policy and,
	 * whenever a missing group would be provisioned, checks MANAGE_ACCESS against
	 * the freshly installed request user.
	 *
	 * @return list<int> Exact active scopes visible on the current connection.
	 * @throws \RuntimeException When identity or scope state cannot be verified.
	 */
	private static function refresh_importer_authorization_boundary(): array {
		$permission = Access::refresh_current_user_capability( Capabilities::MANAGE_SECURITY );
		if ( is_wp_error( $permission ) ) {
			throw new \RuntimeException( 'The selected WordPress user no longer has permission to import Congregation Assistant data.' );
		}
		return self::refresh_importer_scope_cache_from_database();
	}

	/**
	 * Strictly replace the request-local importer scope from authoritative rows.
	 *
	 * @return list<int> Exact active scopes visible on the current connection.
	 * @throws \RuntimeException When the importer or scope query is invalid.
	 */
	private static function refresh_importer_scope_cache_from_database(): array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			throw new \RuntimeException( 'The accountable importer identity is unavailable.' );
		}
		return self::normalize_group_ids( Access::refresh_user_group_cache( $user_id ) );
	}

	/**
	 * Re-read and synchronize one imported territory inside the outer CLI transaction.
	 *
	 * The private validation-only path intentionally makes no destination writes.
	 * Command dry-runs pass false here and therefore exercise the real cycle path
	 * before the outer transaction is rolled back.
	 *
	 * @param string $territory_id Imported territory identifier.
	 * @param bool   $dry_run      Whether this is the private no-write validator.
	 * @throws \RuntimeException When authoritative state cannot be synchronized.
	 */
	private static function synchronize_imported_territory_cycle( string $territory_id, bool $dry_run ): void {
		if ( $dry_run ) {
			return;
		}
		global $wpdb;
		Db::require_transaction();
		$table = Installer::table( 'territories' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id,allocation_type,allocation_group_id,allocation_purpose,'
				. 'allocation_assigned_date,allocation_estimated_completion_date,number,locality,status,is_exception'
				. ' FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				$table,
				$territory_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) || (string) ( $row['id'] ?? '' ) !== $territory_id ) {
			throw new \RuntimeException( 'The imported territory could not be reloaded for allocation-cycle synchronization.' );
		}
		$territory_group = self::bounded_int( $row['group_id'] ?? null, 1, 65535, 'imported territory group' );
		self::require_group_scope( $territory_group );
		if ( null !== ( $row['allocation_group_id'] ?? null ) ) {
			self::require_group_scope( self::bounded_int( $row['allocation_group_id'], 1, 65535, 'imported allocation group' ) );
		}
		Territory_Allocation_Cycles::synchronize_locked( $row );
	}

	/**
	 * Preserve destination-only allocation metadata during repeat legacy imports.
	 *
	 * The frozen SQLite source predates these fields, so an update must not
	 * replace a manager's explicit choices with import defaults.
	 *
	 * @param array<string,mixed> $existing Locked destination territory row.
	 * @return array{allocation_type:string,allocation_group_id:?int,allocation_purpose:string} Canonical allocation overrides.
	 * @throws \RuntimeException When the stored allocation state is invalid.
	 */
	private static function existing_territory_allocation( array $existing ): array {
		$type = (string) ( $existing['allocation_type'] ?? 'unassigned' );
		if ( ! in_array( $type, array( 'unassigned', 'service_group', 'circuit_overseer', 'midweek_group' ), true ) ) {
			throw new \RuntimeException( 'The existing territory allocation is invalid.' );
		}
		$group_id = null;
		if ( null !== ( $existing['allocation_group_id'] ?? null ) ) {
			$group_id = self::bounded_int( $existing['allocation_group_id'], 1, 65535, 'existing territory allocation group' );
		}
		if ( ( 'service_group' === $type ) !== ( null !== $group_id ) ) {
			throw new \RuntimeException( 'The existing territory allocation group is inconsistent.' );
		}
		$purpose = (string) ( $existing['allocation_purpose'] ?? 'field_service' );
		if ( ! in_array( $purpose, array( 'field_service', 'convention_campaign', 'memorial_campaign' ), true ) ) {
			throw new \RuntimeException( 'The existing territory allocation purpose is invalid.' );
		}
		return array(
			'allocation_type'     => $type,
			'allocation_group_id' => $group_id,
			'allocation_purpose'  => $purpose,
		);
	}

	/**
	 * Reconcile destination responsibility with one imported current issue.
	 *
	 * Completed source history passes has_open_assignment=false and therefore
	 * never changes responsibility. A neutral destination may adopt an open
	 * source issue during an update import, while an explicit conflicting choice
	 * fails closed. Skip mode cannot repair neutral metadata, so it also fails
	 * instead of importing an open issue that would disagree with its territory.
	 *
	 * @param array<string,mixed>                                                              $existing           Locked destination territory.
	 * @param array{allocation_type:string,allocation_group_id:?int,allocation_purpose:string} $source_allocation Canonical source-derived allocation.
	 * @param bool                                                                             $has_open_assignment Whether the source has a current issue.
	 * @param string                                                                           $conflict           Import collision policy.
	 * @return array<string,mixed> Allocation overrides with any retained assigned date.
	 * @throws \RuntimeException When an open source issue conflicts with explicit destination responsibility.
	 */
	private static function reconcile_imported_territory_allocation( array $existing, array $source_allocation, bool $has_open_assignment, string $conflict ): array {
		$current = self::existing_territory_allocation( $existing );
		if ( ! $has_open_assignment || $current === $source_allocation ) {
			// A date a manager already recorded outlives a repeat import, while a
			// still-empty column stays open to the source-derived assigned date.
			$retained = self::nullable_date( $existing['allocation_assigned_date'] ?? null );
			if ( null !== $retained ) {
				$current['allocation_assigned_date'] = $retained;
			}
			return $current;
		}

		$neutral = array(
			'allocation_type'     => 'unassigned',
			'allocation_group_id' => null,
			'allocation_purpose'  => 'field_service',
		);
		if ( $current !== $neutral ) {
			throw new \RuntimeException( 'An imported open assignment conflicts with explicit destination territory responsibility; reconcile it before import.' );
		}
		if ( 'skip' === $conflict ) {
			throw new \RuntimeException( 'An imported open assignment requires responsibility metadata to be updated; rerun with --conflict=update.' );
		}
		return $source_allocation;
	}

	/**
	 * Keep a repeat legacy import from rewriting a frozen assignment purpose.
	 *
	 * Legacy territory assignments are regular field-service history. Rows that
	 * predate the snapshot column receive the same database default. A conflicting
	 * stored value therefore indicates that this is no longer the same historical
	 * issue and must be reconciled explicitly instead of overwritten by import.
	 *
	 * @param array<string,mixed> $existing Existing assignment row.
	 * @return array{allocation_purpose:string} Validated import override.
	 * @throws \RuntimeException When the stored snapshot conflicts with the legacy issue.
	 */
	private static function validate_imported_assignment_purpose( array $existing ): array {
		$purpose = (string) ( $existing['allocation_purpose'] ?? 'field_service' );
		if ( 'field_service' !== $purpose ) {
			throw new \RuntimeException( 'An imported territory assignment conflicts with its stored purpose snapshot; reconcile it before import.' );
		}
		return array( 'allocation_purpose' => 'field_service' );
	}

	/**
	 * Authorize the optional congregation-wide boundary before territory writes.
	 *
	 * Ordinary legacy territory rows remain scoped to the selected destination
	 * group. A populated boundary table is different: importing its singleton
	 * changes a resource shared by every app group, so the accountable operator
	 * must hold the security capability and an explicit assignment to every
	 * active group. Authoritative readers fail closed on database errors.
	 *
	 * @param \SQLite3 $db Read-only legacy territory database.
	 * @return bool Whether the optional legacy boundary table exists.
	 * @throws \RuntimeException When the source is ambiguous or global access is incomplete.
	 */
	private static function authorize_congregation_boundary_import( \SQLite3 $db ): bool {
		$has_boundary_table = self::table_exists( $db, 'congregation_boundaries' );
		if ( ! $has_boundary_table ) {
			return false;
		}

		$count = self::table_count( $db, 'congregation_boundaries' );
		if ( $count > 1 ) {
			throw new \RuntimeException( 'The legacy data contains more than one congregation boundary and cannot be mapped to the single congregation-wide boundary automatically.' );
		}
		if ( 0 === $count ) {
			return true;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! current_user_can( Capabilities::MANAGE_SECURITY ) ) {
			throw new \RuntimeException( 'Importing the congregation-wide boundary requires the congregation security capability.' );
		}
		$assigned = Access::verified_user_groups( $user_id );
		$active   = Access::verified_active_group_ids();
		if ( array() === $active || array() !== array_diff( $active, $assigned ) ) {
			throw new \RuntimeException( 'Importing the congregation-wide boundary requires access to every active group.' );
		}
		return true;
	}

	/**
	 * Write the congregation-wide boundary by its semantic singleton scope.
	 *
	 * Legacy boundary identifiers are source-local and cannot be used to decide
	 * whether the destination already has the one congregation-wide boundary.
	 * Locking the unique scope also closes the empty-scope insertion race. When an
	 * update targets an existing singleton with a different ID, its encrypted
	 * geometry must use that retained destination ID as authenticated context.
	 *
	 * @param string                           $source_id   Validated namespaced legacy ID, used only for a new singleton.
	 * @param string                           $name        Validated boundary name.
	 * @param list<array{lat:float,lng:float}> $coordinates Validated boundary coordinates.
	 * @param string                           $created_at  Normalized legacy creation time.
	 * @param string                           $conflict    Existing-row conflict policy.
	 * @param bool                             $dry_run     Whether to validate without writing.
	 * @return string One of inserted, updated, or skipped.
	 * @throws \RuntimeException When the singleton scope is ambiguous or a destination write fails.
	 */
	private static function write_congregation_boundary( string $source_id, string $name, array $coordinates, string $created_at, string $conflict, bool $dry_run ): string {
		global $wpdb;
		$table = Installer::table( 'congregation_boundaries' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE scope_key = %s ORDER BY id LIMIT 2 FOR UPDATE',
				$table,
				'congregation'
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Destination congregation boundary lookup failed.' );
		}
		if ( count( $rows ) > 1 ) {
			throw new \RuntimeException( 'The destination contains more than one congregation-wide boundary; reconcile it before import.' );
		}

		$existing       = $rows[0] ?? null;
		$destination_id = is_array( $existing )
			? self::source_id( $existing['id'] ?? null, 'destination congregation boundary' )
			: $source_id;

		if ( is_array( $existing ) && 'skip' === $conflict ) {
			self::remember_known_row( 'congregation_boundaries', 'id', $destination_id, null );
			self::bump( 'congregation_boundaries', 'skipped' );
			return 'skipped';
		}

		$values  = array(
			'group_id'           => null,
			'scope_key'          => 'congregation',
			'name'               => $name,
			'geometry_encrypted' => self::encrypt_json( array( 'coordinates' => $coordinates ), 'territory.geometry', $destination_id, null ),
			'coordinates'        => null,
			'key_id'             => Crypto::key_id(),
			'created_by'         => get_current_user_id(),
			'created_at'         => $created_at,
			'updated_at'         => self::sql_datetime( null ),
		);
		$outcome = is_array( $existing ) ? 'updated' : 'inserted';
		if ( ! $dry_run ) {
			if ( is_array( $existing ) ) {
				$result = $wpdb->update(
					$table,
					$values,
					array(
						'id'        => $destination_id,
						'scope_key' => 'congregation',
					)
				);
			} else {
				$result = $wpdb->insert( $table, array_merge( array( 'id' => $destination_id ), $values ) );
			}
			if ( false === $result ) {
				throw new \RuntimeException( 'Destination write failed for congregation_boundaries.' );
			}
		}

		self::remember_known_row( 'congregation_boundaries', 'id', $destination_id, null );
		self::mark_affected_scope( 'congregation_boundaries', null );
		self::bump( 'congregation_boundaries', $outcome );
		return $outcome;
	}

	/**
	 * Detect whether an imported update changes the map geometry behind a saved card.
	 *
	 * Existing legacy cleartext geometry is normalized through the same bounded
	 * validators as the source. Corrupt or undecryptable destination geometry is
	 * conservatively treated as changed so the replacement cannot retain a stale
	 * rendered card.
	 *
	 * @param array<string,mixed>                                                   $existing    Locked destination territory row.
	 * @param string                                                                $territory_id Destination territory identifier.
	 * @param int                                                                   $group_id     Authoritative destination group.
	 * @param list<array{lat:float,lng:float}>                                      $coordinates  Validated imported boundary.
	 * @param list<array{name:string,coordinates:list<array{lat:float,lng:float}>}> $roads Validated imported roads.
	 */
	private static function imported_territory_geometry_changed( array $existing, string $territory_id, int $group_id, array $coordinates, array $roads ): bool {
		try {
			$envelope = trim( (string) ( $existing['geometry_encrypted'] ?? '' ) );
			if ( '' !== $envelope ) {
				$current = self::decrypt_json( $envelope, 'territory.geometry', $territory_id, $group_id, array() );
			} else {
				$current = array(
					'coordinates'      => self::json_array( $existing['coordinates'] ?? '[]', 'legacy territory coordinates', self::MAX_JSON_BYTES ),
					'highlightedRoads' => self::json_array( $existing['highlighted_roads'] ?? '[]', 'legacy highlighted roads', self::MAX_JSON_BYTES ),
				);
			}

			$current_coordinates = self::coordinates(
				is_array( $current['coordinates'] ?? null ) ? $current['coordinates'] : array(),
				'territory coordinates',
				3
			);
			$current_roads       = self::roads( is_array( $current['highlightedRoads'] ?? null ) ? $current['highlightedRoads'] : array() );
		} catch ( \Throwable ) {
			return true;
		}

		return $coordinates !== $current_coordinates || $roads !== $current_roads;
	}

	/**
	 * Remove a stale rendered map card inside the importer's existing transaction.
	 *
	 * The import command owns and verifies the surrounding InnoDB transaction.
	 * This mirrors Territory_Map_Cards::delete_for_territory(), including its
	 * ownership check and mandatory reason-specific audit event, without starting
	 * a nested domain transaction inside the migration transaction.
	 *
	 * @param string $territory_id Destination territory identifier.
	 * @param int    $group_id     Authoritative destination group.
	 * @throws \RuntimeException When the saved card cannot be safely invalidated or audited.
	 */
	private static function invalidate_imported_territory_map_card( string $territory_id, int $group_id ): void {
		global $wpdb;
		$table            = Installer::table( 'territory_map_cards' );
		$wpdb->last_error = '';
		$row              = $wpdb->get_row(
			$wpdb->prepare( 'SELECT territory_id, group_id FROM %i WHERE territory_id = %s FOR UPDATE', $table, $territory_id ),
			ARRAY_A
		);
		if ( '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'The imported territory map card could not be locked for invalidation.' );
		}

		$deleted = is_array( $row );
		if ( $deleted ) {
			if ( (int) ( $row['group_id'] ?? 0 ) !== $group_id ) {
				throw new \RuntimeException( 'The imported territory map card has invalid ownership.' );
			}
			if ( false === $wpdb->delete(
				$table,
				array(
					'territory_id' => $territory_id,
					'group_id'     => $group_id,
				)
			) ) {
				throw new \RuntimeException( 'The imported territory map card could not be invalidated.' );
			}
		}

		if ( false === Audit::log(
			'territory.map_card.invalidate_geometry',
			'territory_map_card',
			$territory_id,
			$group_id,
			'success',
			array( 'deleted' => $deleted )
		) ) {
			throw new \RuntimeException( 'The required territory map-card invalidation audit event could not be written.' );
		}
	}

	/**
	 * Reject a legacy territory database with more than one open assignment.
	 *
	 * This preflight runs before any destination territory row is written. Blank
	 * completion dates have the same meaning here as nullable_date() in the row
	 * importer, and numeric territory identifiers are grouped by their normalized
	 * value so alternate integer spellings cannot evade the invariant.
	 *
	 * @param \SQLite3 $db Read-only legacy territory database.
	 * @throws \RuntimeException When the source is unsafe or contains ambiguous assignments.
	 */
	private static function assert_unambiguous_open_territory_assignments( \SQLite3 $db ): void {
		if ( ! self::table_exists( $db, 'assignments' ) ) {
			return;
		}

		$columns = self::table_columns( $db, 'assignments' );
		if ( ! isset( $columns['territory_id'] ) ) {
			return;
		}

		self::table_count( $db, 'assignments' );
		$open   = isset( $columns['date_completed'] )
			? 'clm_migration_is_blank("date_completed") = 1'
			: '1=1';
		$result = $db->query(
			'SELECT CAST("territory_id" AS INTEGER) FROM "assignments" WHERE ' . $open
			. ' GROUP BY CAST("territory_id" AS INTEGER) HAVING COUNT(*) > 1 LIMIT 1'
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not validate legacy territory assignment state.' );
		}
		$ambiguous = $result->fetchArray( SQLITE3_NUM );
		$result->finalize();

		if ( is_array( $ambiguous ) ) {
			throw new \RuntimeException( 'A legacy territory has more than one open assignment; reconcile its assignment history before import.' );
		}
	}

	/**
	 * Register the source-only blank predicate used by assignment SQL.
	 *
	 * SQLite TRIM() removes spaces by default, while nullable_date() uses PHP's
	 * complete default trim character set. Keeping this predicate in PHP makes
	 * source preflight and ordering agree exactly with row validation, including
	 * tabs, line endings, vertical tabs, and NUL bytes.
	 *
	 * @param \SQLite3 $db Read-only legacy territory database.
	 * @throws \RuntimeException When the safe source predicate cannot be registered.
	 */
	private static function register_source_blank_predicate( \SQLite3 $db ): void {
		$registered = $db->createFunction(
			'clm_migration_is_blank',
			static fn( mixed $value ): int => null === $value || '' === trim( (string) $value ) ? 1 : 0,
			1
		);
		if ( ! $registered ) {
			throw new \RuntimeException( 'Could not register the safe legacy completion-date predicate.' );
		}
	}

	/**
	 * Lock and require an available destination slot for an incoming open row.
	 *
	 * Destination visibility is authoritative even for skipped assignments. A
	 * hidden destination territory or a second open slot must be reconciled before
	 * normal conflict handling can continue.
	 *
	 * @param string                                                                                $territory_id  Destination territory identifier.
	 * @param string                                                                                $assignment_id Destination assignment identifier.
	 * @param string|null                                                                           $completed_at  Completion date, or null for an open row.
	 * @param string                                                                                $conflict      Existing-row conflict policy.
	 * @param array<string,mixed>|null                                                              $plan                Dry-run territory write outcome and planned visibility.
	 * @param array{allocation_type:string,allocation_group_id:?int,allocation_purpose:string}|null $expected_allocation Allocation required by an open source issue.
	 * @throws \RuntimeException When the destination lookup fails, the territory is hidden, or an open peer exists.
	 */
	private static function assert_destination_open_assignment_slot( string $territory_id, string $assignment_id, ?string $completed_at, string $conflict, ?array $plan = null, ?array $expected_allocation = null ): void {
		if ( null !== $completed_at ) {
			return;
		}

		global $wpdb;
		$territories = Installer::table( 'territories' );
		$territory   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id,status,is_exception,allocation_type,allocation_group_id,allocation_purpose FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', $territories, $territory_id ),
			ARRAY_A
		);
		self::assert_destination_query_succeeded( 'Destination territory lookup failed for an open assignment.' );
		$planned_write = is_array( $plan )
			&& ! empty( $plan['dry_run'] )
			&& in_array( $plan['outcome'] ?? null, array( 'inserted', 'updated' ), true );
		$effective     = $planned_write ? $plan : $territory;
		if ( ! is_array( $effective ) ) {
			throw new \RuntimeException( 'The destination territory for an open assignment was not found.' );
		}
		if ( 'active' !== (string) ( $effective['status'] ?? '' ) || ! empty( $effective['is_exception'] ) ) {
			throw new \RuntimeException( 'An open assignment cannot be imported for a retired, transferred, or exception destination territory; reconcile it before import.' );
		}
		if ( null !== $expected_allocation && self::existing_territory_allocation( $effective ) !== $expected_allocation ) {
			throw new \RuntimeException( 'The destination territory responsibility does not match its imported open assignment.' );
		}

		$table    = Installer::table( 'territory_assignments' );
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', $table, $assignment_id ),
			ARRAY_A
		);
		self::assert_destination_query_succeeded( 'Destination lookup failed for a territory assignment.' );
		if ( is_array( $existing ) && 'skip' === $conflict ) {
			return;
		}

		$peer = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE territory_id = %s AND id <> %s AND date_completed IS NULL LIMIT 1 FOR UPDATE',
				$table,
				$territory_id,
				$assignment_id
			)
		);
		self::assert_destination_query_succeeded( 'Destination open-assignment lookup failed.' );
		if ( null !== $peer ) {
			throw new \RuntimeException( 'A destination territory already has an open assignment; reconcile it before import.' );
		}
	}

	/**
	 * Fail closed after a destination query reports a database error.
	 *
	 * @param string $message Stable operator-facing failure message.
	 * @throws \RuntimeException When WordPress reports a database error.
	 */
	private static function assert_destination_query_succeeded( string $message ): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( $message );
		}
	}

	/**
	 * Build a participant export for one group.
	 *
	 * @param int  $group_id        Authorized group ID.
	 * @param bool $include_private Whether to decrypt private fields.
	 * @return array{0:list<string>,1:iterable<int,list<mixed>>} Headers and rows.
	 */
	private static function export_participants( int $group_id, bool $include_private ): array {
		global $wpdb;
		$table   = Installer::table( 'participants' );
		$sql     = $include_private
			? $wpdb->prepare(
				'SELECT id,first_name,last_name,gender,active,rating,recommendation_percentage,is_excluded_from_meeting_parts,is_elder,is_ministerial_servant,is_baptized,join_date,leave_date,notes,away_periods,private_payload_encrypted FROM %i WHERE group_id = %d ORDER BY last_name,first_name,id LIMIT %d',
				$table,
				$group_id,
				self::MAX_EXPORT_ROWS + 1
			)
			: $wpdb->prepare(
				'SELECT id,first_name,last_name,gender,active,rating,recommendation_percentage,is_excluded_from_meeting_parts,is_elder,is_ministerial_servant,is_baptized,join_date,leave_date FROM %i WHERE group_id = %d ORDER BY last_name,first_name,id LIMIT %d',
				$table,
				$group_id,
				self::MAX_EXPORT_ROWS + 1
			);
		$rows    = self::export_rows( $sql );
		$headers = array( 'id', 'first_name', 'last_name', 'gender', 'active', 'rating', 'recommendation_percentage', 'is_excluded_from_meeting_parts', 'is_elder', 'is_ministerial_servant', 'is_baptized', 'join_date', 'leave_date' );
		if ( $include_private ) {
			$headers = array_merge( $headers, array( 'notes', 'away_periods_json' ) );
		}
		$out = ( static function () use ( $rows, $include_private, $group_id ): \Generator {
			foreach ( $rows as $row ) {
				$line = array( $row['id'], $row['first_name'], $row['last_name'], $row['gender'], (int) $row['active'], (int) $row['rating'], (int) ( $row['recommendation_percentage'] ?? 100 ), (int) ( $row['is_excluded_from_meeting_parts'] ?? 0 ), (int) $row['is_elder'], (int) $row['is_ministerial_servant'], (int) ( $row['is_baptized'] ?? 1 ), $row['join_date'], $row['leave_date'] );
				if ( $include_private ) {
					$envelope = (string) ( $row['private_payload_encrypted'] ?? '' );
					$fallback = array(
						'notes'       => (string) ( $row['notes'] ?? '' ),
						'awayPeriods' => array(),
					);
					if ( '' === $envelope ) {
						$fallback['awayPeriods'] = self::json_array( $row['away_periods'] ?? '[]', 'legacy participant away periods', 100000 );
					}
					$payload = self::decrypt_json(
						$envelope,
						'participant.private',
						(string) $row['id'],
						$group_id,
						$fallback
					);
					$line[]  = $payload['notes'] ?? '';
					$line[]  = self::encode_export_json( $payload['awayPeriods'] ?? array() );
				}
				yield $line;
			}
		} )();
		return array( $headers, $out );
	}

	/**
	 * Build a monthly field-service export for one group.
	 *
	 * @param int  $group_id        Authorized group ID.
	 * @param int  $month           Report month.
	 * @param int  $year            Report year.
	 * @param bool $include_private Whether to decrypt private fields.
	 * @return array{0:list<string>,1:iterable<int,list<mixed>>} Headers and rows.
	 */
	private static function export_field_service( int $group_id, int $month, int $year, bool $include_private ): array {
		global $wpdb;
		$reports      = Installer::table( 'field_service_reports' );
		$participants = Installer::table( 'participants' );
		$sql          = $include_private
			? $wpdb->prepare(
				'SELECT r.id,r.participant_id,r.month,r.year,r.ministry,r.bible_studies,r.hours,r.credit_hours,r.pioneer_aux,r.remarks,r.private_payload_encrypted,p.first_name,p.last_name FROM %i r INNER JOIN %i p ON p.id = r.participant_id WHERE r.group_id = %d AND r.month = %d AND r.year = %d ORDER BY p.last_name,p.first_name,r.id LIMIT %d',
				$reports,
				$participants,
				$group_id,
				$month,
				$year,
				self::MAX_EXPORT_ROWS + 1
			)
			: $wpdb->prepare(
				'SELECT r.id,r.participant_id,r.month,r.year,r.ministry,r.bible_studies,r.hours,r.credit_hours,r.pioneer_aux,p.first_name,p.last_name FROM %i r INNER JOIN %i p ON p.id = r.participant_id WHERE r.group_id = %d AND r.month = %d AND r.year = %d ORDER BY p.last_name,p.first_name,r.id LIMIT %d',
				$reports,
				$participants,
				$group_id,
				$month,
				$year,
				self::MAX_EXPORT_ROWS + 1
			);
		$rows         = self::export_rows( $sql );
		$headers      = array( 'participant_id', 'first_name', 'last_name', 'month', 'year', 'ministry', 'bible_studies', 'hours', 'pioneer_aux' );
		if ( $include_private ) {
			$headers[] = 'remarks';
		}
		// Last, so that the columns from before credit hours keep their places.
		$headers[] = 'credit_hours';
		$out       = ( static function () use ( $rows, $include_private, $group_id ): \Generator {
			foreach ( $rows as $row ) {
				$line = array( $row['participant_id'], $row['first_name'], $row['last_name'], (int) $row['month'], (int) $row['year'], (int) $row['ministry'], (int) $row['bible_studies'], $row['hours'], (int) $row['pioneer_aux'] );
				if ( $include_private ) {
					$payload = self::decrypt_json( (string) ( $row['private_payload_encrypted'] ?? '' ), 'field_service.private', (string) $row['id'], $group_id, array( 'remarks' => (string) ( $row['remarks'] ?? '' ) ) );
					$line[]  = $payload['remarks'] ?? '';
				}
				$line[] = $row['credit_hours'] ?? null;
				yield $line;
			}
		} )();
		return array( $headers, $out );
	}

	/**
	 * Build a territory export for one group.
	 *
	 * @param int  $group_id        Authorized group ID.
	 * @param bool $include_private Whether to decrypt private fields.
	 * @return array{0:list<string>,1:iterable<int,list<mixed>>} Headers and rows.
	 */
	private static function export_territories( int $group_id, bool $include_private ): array {
		global $wpdb;
		$table   = Installer::table( 'territories' );
		$sql     = $include_private
			? $wpdb->prepare(
				'SELECT id,number,locality,territory_type,status,is_exception,boundaries_drawn,allocation_type,allocation_group_id,allocation_purpose,allocation_assigned_date,allocation_estimated_completion_date,notes,coordinates,highlighted_roads,exception_reason,geometry_encrypted,private_payload_encrypted FROM %i WHERE group_id = %d ORDER BY number,id LIMIT %d',
				$table,
				$group_id,
				self::MAX_EXPORT_ROWS + 1
			)
			: $wpdb->prepare(
				'SELECT id,number,locality,territory_type,status,is_exception,boundaries_drawn,allocation_type,allocation_group_id,allocation_purpose,allocation_assigned_date,allocation_estimated_completion_date FROM %i WHERE group_id = %d ORDER BY number,id LIMIT %d',
				$table,
				$group_id,
				self::MAX_EXPORT_ROWS + 1
			);
		$rows    = self::export_rows( $sql );
		$headers = array( 'id', 'number', 'locality', 'status', 'is_exception', 'boundaries_drawn', 'allocation_type', 'allocation_group_id', 'allocation_purpose', 'allocation_assigned_date', 'allocation_estimated_completion_date' );
		if ( $include_private ) {
			$headers = array_merge( $headers, array( 'coordinates_json', 'highlighted_roads_json', 'notes', 'exception_reason' ) );
		}
		// Last, so that the columns in front of it stay where they were.
		$headers[] = 'territory_type';
		$out       = ( static function () use ( $rows, $include_private, $group_id ): \Generator {
			foreach ( $rows as $row ) {
				$allocation_assigned_date             = $row['allocation_assigned_date'] ?? null;
				$allocation_estimated_completion_date = $row['allocation_estimated_completion_date'] ?? null;

				$line = array(
					$row['id'],
					(int) $row['number'],
					$row['locality'],
					$row['status'],
					(int) $row['is_exception'],
					(int) $row['boundaries_drawn'],
					(string) ( $row['allocation_type'] ?? 'unassigned' ),
					null === ( $row['allocation_group_id'] ?? null ) ? '' : (int) $row['allocation_group_id'],
					(string) ( $row['allocation_purpose'] ?? 'field_service' ),
					null === $allocation_assigned_date ? '' : (string) $allocation_assigned_date,
					null === $allocation_estimated_completion_date ? '' : (string) $allocation_estimated_completion_date,
				);
				if ( $include_private ) {
					$geometry_envelope = (string) ( $row['geometry_encrypted'] ?? '' );
					$geometry_fallback = array(
						'coordinates'      => array(),
						'highlightedRoads' => array(),
					);
					if ( '' === $geometry_envelope ) {
						$geometry_fallback['coordinates']      = self::json_array( $row['coordinates'] ?? '[]', 'legacy territory coordinates', self::MAX_JSON_BYTES );
						$geometry_fallback['highlightedRoads'] = self::json_array( $row['highlighted_roads'] ?? '[]', 'legacy highlighted roads', self::MAX_JSON_BYTES );
					}
					$geometry         = self::decrypt_json(
						$geometry_envelope,
						'territory.geometry',
						(string) $row['id'],
						$group_id,
						$geometry_fallback
					);
					$private_envelope = (string) ( $row['private_payload_encrypted'] ?? '' );
					$notes            = self::decrypt_json(
						$private_envelope,
						'territory.private',
						(string) $row['id'],
						$group_id,
						array(
							'notes'           => (string) ( $row['notes'] ?? '' ),
							'exceptionReason' => (string) ( $row['exception_reason'] ?? '' ),
						)
					);
					$line[]           = self::encode_export_json( $geometry['coordinates'] ?? array() );
					$line[]           = self::encode_export_json( $geometry['highlightedRoads'] ?? array() );
					$line[]           = $notes['notes'] ?? '';
					$line[]           = $notes['exceptionReason'] ?? '';
				}
				$line[] = Territories::stored_territory_type( $row );
				yield $line;
			}
		} )();
		return array( $headers, $out );
	}

	/**
	 * Build a territory-assignment export for one group.
	 *
	 * @param int $group_id Authorized group ID.
	 * @return array{0:list<string>,1:iterable<int,list<mixed>>} Headers and rows.
	 */
	private static function export_territory_assignments( int $group_id ): array {
		global $wpdb;
		$assignments = Installer::table( 'territory_assignments' );
		$territories = Installer::table( 'territories' );
		$rows        = self::export_rows(
			$wpdb->prepare(
				'SELECT a.id,a.territory_id,t.number,a.overseer_name,a.service_year,a.date_assigned,a.date_completed,a.assignee_type,a.allocation_purpose FROM %i a INNER JOIN %i t ON t.id = a.territory_id WHERE a.group_id = %d ORDER BY t.number,a.date_assigned,a.id LIMIT %d',
				$assignments,
				$territories,
				$group_id,
				self::MAX_EXPORT_ROWS + 1
			)
		);
		$out         = ( static function () use ( $rows ): \Generator {
			foreach ( $rows as $row ) {
				yield array( $row['id'], $row['territory_id'], (int) $row['number'], $row['overseer_name'], $row['service_year'], $row['date_assigned'], $row['date_completed'], (string) ( $row['assignee_type'] ?? 'overseer' ), (string) ( $row['allocation_purpose'] ?? 'field_service' ) );
			}
		} )();
		return array( array( 'id', 'territory_id', 'territory_number', 'overseer_name', 'service_year', 'date_assigned', 'date_completed', 'assignee_type', 'allocation_purpose' ), $out );
	}

	/**
	 * Execute a prepared export query without hiding failures or truncation.
	 *
	 * Every caller requests MAX_EXPORT_ROWS + 1 rows so this boundary can reject
	 * an incomplete export instead of silently presenting it as successful.
	 *
	 * @param string $sql Fully prepared bounded SELECT query.
	 * @return list<array<string,mixed>> Export rows.
	 * @throws \RuntimeException When the query fails or exceeds the row bound.
	 */
	private static function export_rows( string $sql ): array {
		global $wpdb;
		Db::clear_error();
		// The query is prepared by the group-scoped caller immediately above.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'The export query failed.' );
		}
		if ( count( $rows ) > self::MAX_EXPORT_ROWS ) {
			throw new \RuntimeException( sprintf( 'The export exceeds the %d-row safety bound.', self::MAX_EXPORT_ROWS ) );
		}
		return array_values( $rows );
	}

	/**
	 * Encode a structured export cell without silently converting failure to zero.
	 *
	 * @param mixed $value JSON-compatible cell value.
	 * @return string Encoded JSON.
	 * @throws \RuntimeException When encoding fails.
	 */
	private static function encode_export_json( mixed $value ): string {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'A structured export value could not be encoded.' );
		}
		return $encoded;
	}

	/**
	 * Yield validated legacy rows in bounded batches.
	 *
	 * @param \SQLite3      $db       Read-only legacy database.
	 * @param string        $table    Validated source table name.
	 * @param array<string> $wanted   Columns to read when present.
	 * @param array<string> $required  Columns that must exist.
	 * @param bool          $open_last  Whether blank completion dates must be yielded last.
	 * @param bool          $record_read Whether yielded rows should increment source-read statistics.
	 * @return \Generator<int,array<string,mixed>>
	 * @throws \RuntimeException When the source schema or query is unsafe.
	 */
	private static function source_rows( \SQLite3 $db, string $table, array $wanted, array $required = array(), bool $open_last = false, bool $record_read = true ): \Generator {
		if ( ! self::safe_identifier( $table ) || ! self::table_exists( $db, $table ) ) {
			if ( array() !== $required ) {
				throw new \RuntimeException( sprintf( 'Required source table %s is missing.', $table ) );
			}
			return;
		}
		$available = self::table_columns( $db, $table );
		foreach ( $required as $column ) {
			if ( ! isset( $available[ $column ] ) ) {
				throw new \RuntimeException( sprintf( 'Required source column %s.%s is missing.', $table, $column ) );
			}
		}
		$columns = array_values( array_filter( $wanted, static fn( string $column ): bool => isset( $available[ $column ] ) ) );
		if ( array() === $columns ) {
			return;
		}
		$count = self::table_count( $db, $table );
		if ( $count > self::MAX_ROWS_PER_TABLE ) {
			throw new \RuntimeException( sprintf( 'Source table %s exceeds the %d-row safety bound.', $table, self::MAX_ROWS_PER_TABLE ) );
		}
		$quoted   = implode( ',', array_map( static fn( string $column ): string => '"' . $column . '"', $columns ) );
		$order_by = $open_last && isset( $available['date_completed'] )
			? 'CASE WHEN clm_migration_is_blank("date_completed") = 1 THEN 1 ELSE 0 END, rowid'
			: 'rowid';
		for ( $offset = 0; $offset < $count; $offset += self::BATCH_SIZE ) {
			$stmt = $db->prepare( sprintf( 'SELECT %s FROM "%s" ORDER BY %s LIMIT :limit OFFSET :offset', $quoted, $table, $order_by ) );
			if ( ! $stmt ) {
				throw new \RuntimeException( 'Could not prepare a bounded source query.' );
			}
			$stmt->bindValue( ':limit', self::BATCH_SIZE, SQLITE3_INTEGER );
			$stmt->bindValue( ':offset', $offset, SQLITE3_INTEGER );
			$result = $stmt->execute();
			if ( ! $result ) {
				throw new \RuntimeException( 'Could not read a source batch.' );
			}
			while ( true ) {
				$row = $result->fetchArray( SQLITE3_ASSOC );
				if ( false === $row ) {
					break;
				}
				if ( $record_read ) {
					self::bump( $table, 'read' );
				}
				yield $row;
			}
			$result->finalize();
			$stmt->close();
		}
	}

	/**
	 * Read only named non-secret settings.
	 *
	 * Unsafe setting values never enter PHP memory merely so the importer can
	 * decide to discard them.
	 *
	 * @param \SQLite3      $db   Read-only legacy database.
	 * @param array<string> $keys Setting names to read.
	 * @return \Generator<int,array<string,mixed>> Matching setting rows.
	 * @throws \RuntimeException When the legacy settings schema is unsupported.
	 */
	private static function setting_rows( \SQLite3 $db, array $keys ): \Generator {
		if ( ! self::table_exists( $db, 'app_settings' ) ) {
			return;
		}
		$columns = self::table_columns( $db, 'app_settings' );
		foreach ( array( 'key', 'value' ) as $required ) {
			if ( ! isset( $columns[ $required ] ) ) {
				throw new \RuntimeException( 'The source app_settings schema is unsupported.' );
			}
		}
		$has_updated = isset( $columns['updated_at'] );
		foreach ( array_values( array_unique( $keys ) ) as $key ) {
			$stmt = $db->prepare( 'SELECT "key","value"' . ( $has_updated ? ',"updated_at"' : '' ) . ' FROM "app_settings" WHERE "key"=:key LIMIT 1' );
			$stmt->bindValue( ':key', $key, SQLITE3_TEXT );
			$result = $stmt->execute();
			$row    = $result ? $result->fetchArray( SQLITE3_ASSOC ) : false;
			if ( $result ) {
				$result->finalize();
			}
			$stmt->close();
			if ( is_array( $row ) ) {
				self::bump( 'app_settings', 'read' );
				yield $row;
			}
		}
	}

	/**
	 * Write an ID-keyed destination row.
	 *
	 * @param string                                                    $logical_table Internal destination table key.
	 * @param string                                                    $id            Validated row identifier.
	 * @param array<string,mixed>                                       $values        Validated destination values.
	 * @param string                                                    $conflict      Collision policy.
	 * @param bool                                                      $dry_run       Whether to validate without writing.
	 * @param null|callable(array<string,mixed>):(?array<string,mixed>) $update_overrides Pure destination-only validator and value overrides after the existing row is locked.
	 * @param null|callable(array<string,mixed>):void                   $before_update   Optional effect hook run only immediately before a real update.
	 * @return string One of inserted, updated, or skipped.
	 * @throws \RuntimeException When a collision or destination write is unsafe.
	 */
	private static function write_row( string $logical_table, string $id, array $values, string $conflict, bool $dry_run, ?callable $update_overrides = null, ?callable $before_update = null ): string {
		return self::write_keyed( $logical_table, 'id', $id, $values, $conflict, $dry_run, $update_overrides, $before_update );
	}

	/**
	 * Write one source group while preserving genuine destination configuration.
	 *
	 * Default skip may adopt only a setup row explicitly marked by the schema
	 * upgrade. Normal existing groups retain their public identifier, active state,
	 * creation time, label, and primary assignment under skip.
	 *
	 * @param int                 $group_id     Source group ID.
	 * @param array<string,mixed> $insert_values Complete values for a new group.
	 * @param string              $conflict     Collision policy.
	 * @param bool                $dry_run      Whether to validate without writing.
	 * @return string One of inserted, updated, or skipped.
	 * @throws \RuntimeException When destination state is unsafe or a write fails.
	 */
	private static function write_import_group( int $group_id, array $insert_values, string $conflict, bool $dry_run ): string {
		global $wpdb;
		$table    = Installer::table( 'groups' );
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id,setup_placeholder,deleted_at FROM %i WHERE id = %d LIMIT 1 FOR UPDATE', $table, $group_id ),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Destination group lookup failed.' );
		}
		if ( ! is_array( $existing ) ) {
			return self::write_keyed( 'groups', 'id', $group_id, $insert_values, $conflict, $dry_run );
		}
		if ( null !== ( $existing['deleted_at'] ?? null ) ) {
			throw new \RuntimeException( sprintf( 'Destination group %d was deleted and its audited identity cannot be reused.', $group_id ) );
		}

		$placeholder = 1 === (int) ( $existing['setup_placeholder'] ?? 0 );
		if ( $placeholder && self::destination_group_has_domain_data( $group_id ) ) {
			throw new \RuntimeException( sprintf( 'Setup group %d now owns data and must be reconciled before import.', $group_id ) );
		}
		$update_values = array(
			'label'             => $insert_values['label'],
			'setup_placeholder' => 0,
			'updated_at'        => $insert_values['updated_at'],
		);
		$mode          = $placeholder && 'skip' === $conflict ? 'update' : $conflict;
		return self::write_keyed( 'groups', 'id', $group_id, $update_values, $mode, $dry_run );
	}

	/**
	 * Lock, authorize, and write a destination row with an arbitrary key.
	 *
	 * @param string                                                    $logical_table Internal destination table key.
	 * @param string                                                    $key_column    Validated destination key column.
	 * @param string|int                                                $key           Validated destination key.
	 * @param array<string,mixed>                                       $values        Validated destination values.
	 * @param string                                                    $conflict      Collision policy.
	 * @param bool                                                      $dry_run       Whether to validate without writing.
	 * @param null|callable(array<string,mixed>):(?array<string,mixed>) $update_overrides Pure destination-only validator and value overrides after the existing row is locked.
	 * @param null|callable(array<string,mixed>):void                   $before_update   Optional effect hook run only immediately before a real update.
	 * @return string One of inserted, updated, or skipped.
	 * @throws \RuntimeException When ownership, collision, or writing is unsafe.
	 */
	private static function write_keyed( string $logical_table, string $key_column, string|int $key, array $values, string $conflict, bool $dry_run, ?callable $update_overrides = null, ?callable $before_update = null ): string {
		global $wpdb;
		$table    = Installer::table( $logical_table );
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s LIMIT 1 FOR UPDATE', $table, $key_column, (string) $key ),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Destination lookup failed for %s.', $logical_table ) );
		}
		$existing = is_array( $existing ) ? $existing : null;
		$exists   = null !== $existing;

		$candidate_group = self::candidate_row_group( $logical_table, $key, $values );
		if ( self::is_group_owned_table( $logical_table ) ) {
			if ( null === $candidate_group ) {
				throw new \RuntimeException( sprintf( 'The imported %s row has no authoritative group.', $logical_table ) );
			}
			self::require_group_scope( $candidate_group );
			if ( null !== $existing ) {
				$existing_group = self::existing_row_group( $logical_table, $existing );
				if ( null === $existing_group ) {
					throw new \RuntimeException( sprintf( 'The existing %s row has no authoritative group; reconcile it before import.', $logical_table ) );
				}
				self::require_group_scope( $existing_group );
				self::assert_same_group( $logical_table, $existing_group, $candidate_group );
			}
		}

		if ( $exists && null !== $update_overrides ) {
			$overrides = $update_overrides( $existing );
			if ( is_array( $overrides ) ) {
				$values = array_replace( $values, $overrides );
			}
		}
		if ( $exists && 'skip' === $conflict ) {
			self::remember_known_row( $logical_table, $key_column, $key, $candidate_group );
			self::bump( $logical_table, 'skipped' );
			return 'skipped';
		}
		if ( $dry_run ) {
			self::remember_known_row( $logical_table, $key_column, $key, $candidate_group );
			self::mark_affected_scope( $logical_table, $candidate_group );
			self::bump( $logical_table, $exists ? 'updated' : 'inserted' );
			return $exists ? 'updated' : 'inserted';
		}
		if ( $exists ) {
			if ( null !== $before_update ) {
				$before_update( $existing );
			}
			$result = $wpdb->update( $table, $values, array( $key_column => $key ) );
			if ( false === $result ) {
				throw new \RuntimeException( sprintf( 'Destination write failed for %s.', $logical_table ) );
			}
			self::remember_known_row( $logical_table, $key_column, $key, $candidate_group );
			self::mark_affected_scope( $logical_table, $candidate_group );
			self::bump( $logical_table, 'updated' );
			return 'updated';
		}
		$values = array_merge( array( $key_column => $key ), $values );
		$result = $wpdb->insert( $table, $values );
		if ( false === $result ) {
			throw new \RuntimeException( sprintf( 'Destination write failed for %s.', $logical_table ) );
		}
		self::remember_known_row( $logical_table, $key_column, $key, $candidate_group );
		self::mark_affected_scope( $logical_table, $candidate_group );
		self::bump( $logical_table, 'inserted' );
		return 'inserted';
	}

	/**
	 * Require a referenced row to exist within the authorized scope.
	 *
	 * @param string $logical_table Internal destination table key.
	 * @param string $id            Referenced row identifier.
	 * @param string $context       Human-readable reference context.
	 * @throws \RuntimeException When the referenced row is missing or unscoped.
	 */
	private static function require_known_or_target( string $logical_table, string $id, string $context ): void {
		global $wpdb;
		if ( isset( self::$known_ids[ $logical_table ][ $id ] ) ) {
			if ( self::is_group_owned_table( $logical_table ) ) {
				$group_id = self::$known_groups[ $logical_table ][ $id ] ?? null;
				if ( null === $group_id ) {
					throw new \RuntimeException( sprintf( '%s references an unscoped %s row.', ucfirst( $context ), $logical_table ) );
				}
				self::require_group_scope( $group_id );
			}
			return;
		}
		if ( self::is_group_owned_table( $logical_table ) ) {
			$group_id = self::target_row_group( $logical_table, $id );
			if ( null === $group_id ) {
				throw new \RuntimeException( sprintf( '%s references a missing or unscoped %s row.', ucfirst( $context ), $logical_table ) );
			}
			self::require_group_scope( $group_id );
			self::$known_ids[ $logical_table ][ $id ]    = true;
			self::$known_groups[ $logical_table ][ $id ] = $group_id;
			return;
		}
		$table = Installer::table( $logical_table );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %s LIMIT 1', $table, $id ) ) ) {
			throw new \RuntimeException( sprintf( '%s references a missing %s row.', ucfirst( $context ), $logical_table ) );
		}
		self::$known_ids[ $logical_table ][ $id ] = true;
	}

	/**
	 * Find a destination participant's group.
	 *
	 * @param string $id Participant identifier.
	 * @return int|null Owning group ID when the participant exists.
	 */
	private static function target_participant_group( string $id ): ?int {
		return self::target_row_group( 'participants', $id );
	}

	/**
	 * Find a destination emergency family's group.
	 *
	 * @param string $id Family identifier.
	 * @return int|null Owning group ID when the family exists.
	 */
	private static function target_family_group( string $id ): ?int {
		return self::target_row_group( 'emergency_families', $id );
	}

	/**
	 * Find a destination emergency record's authoritative family and group.
	 *
	 * @param string $id Record identifier.
	 * @return array{group_id:int,family_id:string}|null Record context when it exists.
	 * @throws \RuntimeException When the destination lookup or ownership is invalid.
	 */
	private static function target_record_context( string $id ): ?array {
		global $wpdb;
		$table = Installer::table( 'emergency_records' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT group_id,family_id FROM %i WHERE id = %s LIMIT 1', $table, $id ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Destination lookup failed for an emergency record reference.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$group_id  = filter_var( $row['group_id'] ?? null, FILTER_VALIDATE_INT );
		$family_id = self::source_id( $row['family_id'] ?? null, 'destination emergency record family' );
		if ( ! is_int( $group_id ) || $group_id <= 0 ) {
			throw new \RuntimeException( 'A destination emergency record has no authoritative group.' );
		}
		return array(
			'group_id'  => $group_id,
			'family_id' => $family_id,
		);
	}

	/**
	 * Resolve and cross-check deletion-request ownership references.
	 *
	 * @param string|null $family_id    Supplied family identifier.
	 * @param int|null    $family_group Resolved family group.
	 * @param string|null $record_id    Supplied record identifier.
	 * @param int|null    $record_group Resolved record group.
	 * @param string|null $record_family Resolved record family identifier.
	 * @param int         $default_group Fallback only when neither reference exists.
	 * @return int Authoritative request group.
	 * @throws \RuntimeException When a supplied reference is missing or crosses groups.
	 */
	private static function validated_deletion_request_group( ?string $family_id, ?int $family_group, ?string $record_id, ?int $record_group, ?string $record_family, int $default_group ): int {
		if ( null !== $family_id && null === $family_group ) {
			throw new \RuntimeException( 'A deletion request references an unknown emergency family.' );
		}
		if ( null !== $record_id && null === $record_group ) {
			throw new \RuntimeException( 'A deletion request references an unknown emergency record.' );
		}
		if ( null !== $family_group && null !== $record_group && $family_group !== $record_group ) {
			throw new \RuntimeException( 'A deletion request references family and record rows from different groups.' );
		}
		if ( null !== $family_id && null !== $record_id && $family_id !== $record_family ) {
			throw new \RuntimeException( 'A deletion request references an emergency record belonging to a different family.' );
		}
		return $family_group ?? $record_group ?? $default_group;
	}

	/**
	 * Record the complete authorized scope affected by a successful write.
	 *
	 * Congregation-wide rows affect every active group assigned to the importing
	 * security operator. Group-owned rows affect only their authoritative group.
	 *
	 * @param string   $logical_table Internal destination table key.
	 * @param int|null $group_id      Authoritative group for a group-owned row.
	 */
	private static function mark_affected_scope( string $logical_table, ?int $group_id ): void {
		if ( null !== $group_id ) {
			self::$affected_groups[ $group_id ] = true;
			return;
		}
		if ( self::is_group_owned_table( $logical_table ) ) {
			return;
		}
		foreach ( self::$authorized_groups as $authorized_group ) {
			self::$affected_groups[ $authorized_group ] = true;
		}
	}

	/**
	 * Return sorted group IDs represented by inserted or updated rows.
	 *
	 * @return list<int> Affected group IDs.
	 */
	private static function affected_group_ids(): array {
		$groups = array_map( 'intval', array_keys( self::$affected_groups ) );
		sort( $groups, SORT_NUMERIC );
		return $groups;
	}

	/**
	 * Determine whether every row in a table has authoritative group ownership.
	 *
	 * @param string $logical_table Internal destination table key.
	 * @return bool Whether the table is group owned.
	 */
	private static function is_group_owned_table( string $logical_table ): bool {
		return 'groups' === $logical_table
			|| in_array( $logical_table, self::DIRECT_GROUP_TABLES, true )
			|| 'emergency_family_members' === $logical_table;
	}

	/**
	 * Derive the authoritative group for an incoming row.
	 *
	 * @param string              $logical_table Internal destination table key.
	 * @param string|int          $key           Destination row key.
	 * @param array<string,mixed> $values        Incoming destination values.
	 * @return int|null Owning group, or null for congregation-wide data.
	 */
	private static function candidate_row_group( string $logical_table, string|int $key, array $values ): ?int {
		if ( 'groups' === $logical_table ) {
			$group_id = filter_var( $key, FILTER_VALIDATE_INT );
			return is_int( $group_id ) && $group_id > 0 ? $group_id : null;
		}
		if ( in_array( $logical_table, self::DIRECT_GROUP_TABLES, true ) ) {
			$group_id = filter_var( $values['group_id'] ?? null, FILTER_VALIDATE_INT );
			return is_int( $group_id ) && $group_id > 0 ? $group_id : null;
		}
		$reference = match ( $logical_table ) {
			'emergency_family_members' => array( 'emergency_families', $values['family_id'] ?? null ),
			default => null,
		};
		if ( ! is_array( $reference ) || ! is_string( $reference[1] ) || '' === $reference[1] ) {
			return null;
		}
		return self::$known_groups[ $reference[0] ][ $reference[1] ]
			?? self::target_row_group( $reference[0], $reference[1] );
	}

	/**
	 * Derive the authoritative group for a locked destination row.
	 *
	 * @param string              $logical_table Internal destination table key.
	 * @param array<string,mixed> $row           Existing destination row.
	 * @return int|null Owning group, or null for congregation-wide data.
	 */
	private static function existing_row_group( string $logical_table, array $row ): ?int {
		if ( 'groups' === $logical_table ) {
			$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
			return is_int( $group_id ) && $group_id > 0 ? $group_id : null;
		}
		if ( in_array( $logical_table, self::DIRECT_GROUP_TABLES, true ) ) {
			$group_id = filter_var( $row['group_id'] ?? null, FILTER_VALIDATE_INT );
			return is_int( $group_id ) && $group_id > 0 ? $group_id : null;
		}
		$reference = match ( $logical_table ) {
			'emergency_family_members' => array( 'emergency_families', $row['family_id'] ?? null ),
			default => null,
		};
		if ( ! is_array( $reference ) || ! is_string( $reference[1] ) || '' === $reference[1] ) {
			return null;
		}
		return self::target_row_group( $reference[0], $reference[1] );
	}

	/**
	 * Read the authoritative group for an existing destination row.
	 *
	 * @param string $logical_table Internal destination table key.
	 * @param string $id            Destination row identifier.
	 * @return int|null Owning group ID when the row exists and is scoped.
	 */
	private static function target_row_group( string $logical_table, string $id ): ?int {
		global $wpdb;
		$table = Installer::table( $logical_table );
		if ( 'groups' === $logical_table ) {
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s LIMIT 1', $table, $id ) );
		} elseif ( in_array( $logical_table, self::DIRECT_GROUP_TABLES, true ) ) {
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s LIMIT 1', $table, $id ) );
		} else {
			return null;
		}
		$group_id = filter_var( $value, FILTER_VALIDATE_INT );
		return is_int( $group_id ) && $group_id > 0 ? $group_id : null;
	}

	/**
	 * Remember a successfully validated ID-keyed row.
	 *
	 * @param string     $logical_table Internal destination table key.
	 * @param string     $key_column    Destination key column.
	 * @param string|int $key           Destination row key.
	 * @param int|null   $group_id      Authoritative group ID when applicable.
	 */
	private static function remember_known_row( string $logical_table, string $key_column, string|int $key, ?int $group_id ): void {
		if ( 'id' !== $key_column ) {
			return;
		}
		$id                                       = (string) $key;
		self::$known_ids[ $logical_table ][ $id ] = true;
		if ( null !== $group_id ) {
			self::$known_groups[ $logical_table ][ $id ] = $group_id;
		}
	}

	/**
	 * Prevent an import collision from moving data between groups.
	 *
	 * @param string $logical_table Internal destination table key.
	 * @param int    $existing_group Existing row group ID.
	 * @param int    $candidate_group Incoming row group ID.
	 * @throws \RuntimeException When the group IDs differ.
	 */
	private static function assert_same_group( string $logical_table, int $existing_group, int $candidate_group ): void {
		if ( $existing_group !== $candidate_group ) {
			throw new \RuntimeException( sprintf( 'A %s identifier collision would move data between groups; reconcile or re-key it before import.', $logical_table ) );
		}
	}

	/**
	 * Fingerprint an exact frozen CLM source without hashing its transient SHM.
	 *
	 * The validated main database and optional validated WAL are framed and
	 * streamed into one SHA-256 digest. File identity is checked on the open
	 * handle and again after hashing so replacement, truncation, and short reads
	 * fail closed.
	 *
	 * @param string $path Canonical source path returned by source_path().
	 * @return string Lowercase SHA-256 fingerprint.
	 * @throws \RuntimeException When any source byte cannot be hashed safely.
	 */
	private static function source_fingerprint( string $path ): string {
		$wal_present = file_exists( $path . '-wal' ) || is_link( $path . '-wal' );
		$files       = array( 'main' => $path );
		if ( $wal_present ) {
			$files['wal'] = $path . '-wal';
		}
		$context = hash_init( 'sha256' );
		hash_update( $context, "congregation-assistant-frozen-sqlite-v1\0" );
		$total = 0;
		foreach ( $files as $label => $file ) {
			$before = self::source_fingerprint_file_stat( $file );
			// The source is a canonical, owner-only path validated before this call.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $file, 'rb' );
			if ( ! is_resource( $handle ) ) {
				throw new \RuntimeException( 'The frozen migration source could not be opened for hashing.' );
			}
			try {
				$current = fstat( $handle );
				if ( ! self::source_fingerprint_stat_matches( $before, $current ) ) {
					throw new \RuntimeException( 'The frozen migration source changed before hashing.' );
				}
				$size   = (int) $before['size'];
				$total += $size;
				if ( $total > self::MAX_SOURCE_BYTES ) {
					throw new \RuntimeException( 'The migration source fingerprint exceeds the 1 GiB safety bound.' );
				}
				hash_update( $context, $label . "\0" . (string) $size . "\0" );
				$read = hash_update_stream( $context, $handle );
				if ( $read !== $size ) {
					throw new \RuntimeException( 'The frozen migration source could not be hashed completely.' );
				}
				$after = fstat( $handle );
				if ( ! self::source_fingerprint_stat_matches( $before, $after ) ) {
					throw new \RuntimeException( 'The frozen migration source changed while hashing.' );
				}
			} finally {
				// WP_Filesystem cannot preserve or inspect this already-open private handle.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				if ( ! fclose( $handle ) ) {
					throw new \RuntimeException( 'The frozen migration source hash handle could not be closed.' );
				}
			}
		}
		hash_update( $context, $wal_present ? "wal-present\0" : "wal-absent\0" );
		if ( ( file_exists( $path . '-wal' ) || is_link( $path . '-wal' ) ) !== $wal_present ) {
			throw new \RuntimeException( 'The frozen migration WAL changed while hashing.' );
		}
		$fingerprint = hash_final( $context );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			throw new \RuntimeException( 'The frozen migration source fingerprint is invalid.' );
		}
		return $fingerprint;
	}

	/**
	 * Validate and capture an owner-only fingerprint input file.
	 *
	 * @param string $path Main database or WAL path.
	 * @return array<string,int> Stable file identity and size fields.
	 * @throws \RuntimeException When the path is not the validated private file expected.
	 */
	private static function source_fingerprint_file_stat( string $path ): array {
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new \RuntimeException( 'The migration fingerprint input is not a safe readable file.' );
		}
		$stat = lstat( $path );
		if ( ! is_array( $stat )
			|| 0100000 !== ( (int) ( $stat['mode'] ?? 0 ) & 0170000 )
			|| 1 !== (int) ( $stat['nlink'] ?? 0 )
			|| posix_geteuid() !== (int) ( $stat['uid'] ?? -1 )
			|| ( (int) ( $stat['mode'] ?? 0 ) & 0077 ) !== 0
			|| ! isset( $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'] )
			|| (int) $stat['size'] < 0
		) {
			throw new \RuntimeException( 'The migration fingerprint input is not a stable owner-only regular file.' );
		}
		return array(
			'dev'   => (int) $stat['dev'],
			'ino'   => (int) $stat['ino'],
			'mode'  => (int) $stat['mode'],
			'nlink' => (int) $stat['nlink'],
			'uid'   => (int) $stat['uid'],
			'size'  => (int) $stat['size'],
			'mtime' => (int) $stat['mtime'],
			'ctime' => (int) $stat['ctime'],
		);
	}

	/**
	 * Compare an open-handle stat with the validated path identity.
	 *
	 * @param array<string,int>       $expected Captured path stat.
	 * @param array<string,int>|false $actual   Open-handle stat.
	 * @return bool Whether every security-relevant field is unchanged.
	 */
	private static function source_fingerprint_stat_matches( array $expected, array|false $actual ): bool {
		if ( ! is_array( $actual ) ) {
			return false;
		}
		foreach ( array_keys( $expected ) as $field ) {
			if ( ! isset( $actual[ $field ] ) || (int) $actual[ $field ] !== $expected[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Require the CLM main/WAL bytes to remain identical throughout the import.
	 *
	 * @param string $path        Canonical CLM database path.
	 * @param string $fingerprint Initial source fingerprint.
	 * @throws \RuntimeException When the frozen source changes.
	 */
	private static function require_unchanged_source_fingerprint( string $path, string $fingerprint ): void {
		if ( ! hash_equals( $fingerprint, self::source_fingerprint( $path ) ) ) {
			throw new \RuntimeException( 'The frozen CLM source changed during migration; create a new participant stage from a fresh frozen source.' );
		}
	}

	/**
	 * Open and integrity-check a legacy SQLite database read-only.
	 *
	 * @param string $path Validated source database path.
	 * @return \SQLite3 Open read-only database connection.
	 * @throws \RuntimeException When the database cannot be opened safely.
	 */
	private static function open_source( string $path ): \SQLite3 {
		if ( ! class_exists( 'SQLite3' ) ) {
			self::cli_error( 'The PHP SQLite3 extension is required for one-time migration.' );
		}
		try {
			// SQLite3 belongs to ext-sqlite3; the legacy compatibility sniff
			// mistakes the namespaced class for the removed ext-sqlite API.
			// phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.sqliteRemoved
			$db = new \SQLite3( $path, SQLITE3_OPEN_READONLY );
			$db->enableExceptions( true );
			$db->busyTimeout( 5000 );
			$db->exec( 'PRAGMA query_only=ON' );
			$db->exec( 'PRAGMA trusted_schema=OFF' );
			$db->exec( 'BEGIN' );
			$check = $db->querySingle( 'PRAGMA quick_check(1)' );
			if ( 'ok' !== $check ) {
				throw new \RuntimeException( 'SQLite quick_check did not pass.' );
			}
			return $db;
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'The source SQLite database could not be opened safely.', 0, $error );
		}
	}

	/**
	 * Roll back and close a legacy database connection.
	 *
	 * @param \SQLite3|null $db Source database connection.
	 */
	private static function close_source( ?\SQLite3 $db ): void {
		if ( ! $db instanceof \SQLite3 ) {
			return;
		}
		try {
			$db->exec( 'ROLLBACK' );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'migration_source_rollback', 'rollback_failed' );
		}
		try {
			$db->close();
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'migration_source_close', 'close_failed' );
		}
	}

	/**
	 * Validate a private legacy database path.
	 *
	 * @param string $input  Candidate source path.
	 * @param string $option WP-CLI option name for diagnostics.
	 * @return string Canonical validated path.
	 */
	private static function source_path( string $input, string $option ): string {
		if ( '' === $input ) {
			self::cli_error( $option . ' is required.' );
		}
		$root      = self::private_migration_directory();
		$candidate = basename( $input ) === $input ? $root . DIRECTORY_SEPARATOR . $input : $input;
		if ( is_link( $candidate ) ) {
			self::cli_error( $option . ' may not be a symbolic link.' );
		}
		$path = realpath( $candidate );
		if ( ! is_string( $path ) || dirname( $path ) !== $root || ! is_file( $path ) || ! is_readable( $path ) ) {
			self::cli_error( $option . ' must be a readable direct child of CLM_PRIVATE_MIGRATION_DIR.' );
		}
		$files = array( $path );
		foreach ( array( '-wal', '-shm' ) as $suffix ) {
			$sibling = $path . $suffix;
			if ( file_exists( $sibling ) || is_link( $sibling ) ) {
				if ( is_link( $sibling ) || ! is_file( $sibling ) || ! is_readable( $sibling ) ) {
					self::cli_error( $option . ' has an unsafe WAL/SHM companion file.' );
				}
				$files[] = $sibling;
			}
		}
		$bytes = 0;
		foreach ( $files as $file ) {
			$size  = filesize( $file );
			$perms = fileperms( $file );
			$owner = fileowner( $file );
			$stat  = lstat( $file );
			if ( ! is_int( $size )
				|| ! is_int( $perms )
				|| ! is_int( $owner )
				|| ! is_array( $stat )
				|| 0100000 !== ( (int) $stat['mode'] & 0170000 )
				|| 1 !== (int) $stat['nlink']
				|| ( $perms & 0077 ) !== 0
				|| posix_geteuid() !== $owner
			) {
				self::cli_error( $option . ' and its WAL/SHM companions must be regular owner-only files owned by the WP-CLI OS user.' );
			}
			$bytes += $size;
		}
		if ( $bytes <= 0 || $bytes > self::MAX_SOURCE_BYTES ) {
			self::cli_error( $option . ' exceeds the 1 GiB migration safety bound.' );
		}
		return $path;
	}

	/**
	 * Validate a new export filename inside the trusted migration directory.
	 *
	 * @param string $input Candidate output path.
	 * @return string Canonical validated output path.
	 */
	private static function export_path( string $input ): string {
		if ( '' === $input ) {
			self::cli_error( '--output is required.' );
		}
		$filename = trim( $input );
		if ( basename( $filename ) !== $filename || '' === $filename || '.' === $filename || '..' === $filename || str_contains( $filename, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $filename ) ) {
			self::cli_error( '--output must be a filename without directory components.' );
		}
		if ( ! str_ends_with( strtolower( $filename ), '.csv' ) ) {
			self::cli_error( '--output must use the .csv extension.' );
		}
		$path = self::private_migration_directory() . DIRECTORY_SEPARATOR . $filename;
		if ( file_exists( $path ) || is_link( $path ) ) {
			self::cli_error( '--output must name a new file; existing files are never overwritten.' );
		}
		return $path;
	}

	/**
	 * Return the configured owner-only migration/export directory.
	 *
	 * @return string Canonical trusted directory.
	 */
	private static function private_migration_directory(): string {
		if ( ! defined( 'CLM_PRIVATE_MIGRATION_DIR' ) || ! is_string( CLM_PRIVATE_MIGRATION_DIR ) || '' === trim( CLM_PRIVATE_MIGRATION_DIR ) ) {
			self::cli_error( 'Define CLM_PRIVATE_MIGRATION_DIR as an owner-only, non-web-served directory before using Congregation Assistant import/export.' );
		}
		try {
			$directory = self::validate_private_directory( CLM_PRIVATE_MIGRATION_DIR );
		} catch ( \Throwable $error ) {
			self::cli_error( self::safe_error( $error ) );
		}
		self::assert_outside_known_web_roots( $directory, 'CLM_PRIVATE_MIGRATION_DIR' );
		return $directory;
	}

	/**
	 * Validate POSIX ownership, mode, and ancestor replacement resistance.
	 *
	 * The configured leaf must be owned by the effective CLI user with mode 0700.
	 * Ancestors must be owned by that user or root and cannot be group/world
	 * writable unless the sticky bit protects their child entry.
	 *
	 * @param string $input Configured directory path.
	 * @return string Canonical trusted directory.
	 * @throws \RuntimeException When local filesystem guarantees are unavailable.
	 */
	private static function validate_private_directory( string $input ): string {
		$normalized = wp_normalize_path( trim( $input ) );
		if ( ! str_starts_with( $normalized, '/' ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must be an absolute POSIX path.' );
		}
		if ( is_link( $input ) || ! function_exists( 'posix_geteuid' ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR requires a non-symlink POSIX directory with ownership checks.' );
		}
		$directory = realpath( $input );
		// WP_Filesystem cannot provide the local POSIX guarantees required here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		if ( ! is_string( $directory ) || ! is_dir( $directory ) || ! is_writable( $directory ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must already exist and be writable.' );
		}

		$effective_user = posix_geteuid();
		$current        = $directory;
		$leaf           = true;
		while ( true ) {
			clearstatcache( true, $current );
			$stat = lstat( $current );
			if ( ! is_array( $stat ) || is_link( $current ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR has an unsafe path component.' );
			}
			$owner = (int) $stat['uid'];
			$mode  = (int) $stat['mode'];
			if ( ( $leaf && $owner !== $effective_user ) || ( ! $leaf && $owner !== $effective_user && 0 !== $owner ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR or an ancestor has an untrusted owner.' );
			}
			if ( $leaf && 0700 !== ( $mode & 0777 ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must have mode 0700.' );
			}
			if ( ! $leaf && 0 !== ( $mode & 0022 ) && 0 === ( $mode & 01000 ) ) {
				throw new \RuntimeException( 'An ancestor of CLM_PRIVATE_MIGRATION_DIR is replaceable by another system user.' );
			}
			$parent = dirname( $current );
			if ( $parent === $current ) {
				break;
			}
			$current = $parent;
			$leaf    = false;
		}
		return $directory;
	}

	/**
	 * Exclusively create an owner-only private export file.
	 *
	 * @param string $path Validated output path.
	 * @return resource Exclusive output handle.
	 */
	private static function open_private_export( string $path ) {
		$previous_umask = umask( 0077 );
		$handle         = false;
		try {
			// The warning is intentionally suppressed because an exclusive-create
			// race is expected; the return value is checked and no file is reused.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = @fopen( $path, 'xb' );
		} finally {
			umask( $previous_umask );
		}
		if ( ! is_resource( $handle ) ) {
			self::cli_error( 'The output file already exists or cannot be created in CLM_PRIVATE_MIGRATION_DIR.' );
		}

		clearstatcache( true, $path );
		$path_stat   = lstat( $path );
		$handle_stat = fstat( $handle );
		$identity    = is_array( $handle_stat )
			? array(
				'dev' => (int) $handle_stat['dev'],
				'ino' => (int) $handle_stat['ino'],
			)
			: null;
		$valid       = is_array( $path_stat )
			&& is_array( $handle_stat )
			&& is_array( $identity )
			&& ! is_link( $path )
			&& 0100000 === ( (int) $handle_stat['mode'] & 0170000 )
			&& 0600 === ( (int) $handle_stat['mode'] & 0777 )
			&& 1 === (int) $handle_stat['nlink']
			&& (int) $handle_stat['dev'] === (int) $path_stat['dev']
			&& (int) $handle_stat['ino'] === (int) $path_stat['ino']
			&& function_exists( 'posix_geteuid' )
			&& posix_geteuid() === (int) $handle_stat['uid'];
		if ( ! $valid ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			$removed = false;
			if ( is_array( $identity ) ) {
				$removed = self::remove_private_export( $path, $identity );
			}
			self::cli_error(
				$removed
					? 'The output file failed its ownership, mode, or regular-file safety check and was removed.'
					: 'The output file failed its safety check and could not be removed by verified inode; securely inspect CLM_PRIVATE_MIGRATION_DIR.'
			);
		}
		// PHP has no portable descriptor-level chmod primitive. The restrictive
		// umask creates mode 0600 atomically, and fstat above rejects any deviation;
		// a path-based chmod is deliberately never used.
		return $handle;
	}

	/**
	 * Capture the stable identity of an open private export.
	 *
	 * @param resource $handle Open export handle.
	 * @return array{dev:int,ino:int} Device and inode identity.
	 * @throws \RuntimeException When the handle cannot be inspected.
	 */
	private static function export_identity( $handle ): array {
		$stat = fstat( $handle );
		if ( ! is_array( $stat ) ) {
			throw new \RuntimeException( 'The private export identity could not be read.' );
		}
		return array(
			'dev' => (int) $stat['dev'],
			'ino' => (int) $stat['ino'],
		);
	}

	/**
	 * Remove a private export or confirm that it is already absent.
	 *
	 * @param string                 $path     Private export path.
	 * @param array{dev:int,ino:int} $identity Expected device and inode.
	 * @return bool Whether the file is absent after the attempt.
	 */
	private static function remove_private_export( string $path, array $identity ): bool {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		clearstatcache( true, $path );
		$stat = lstat( $path );
		if ( ! is_array( $stat )
			|| is_link( $path )
			|| 0100000 !== ( (int) $stat['mode'] & 0170000 )
			|| 1 !== (int) $stat['nlink']
			|| $identity['dev'] !== (int) $stat['dev']
			|| $identity['ino'] !== (int) $stat['ino']
		) {
			return false;
		}
		// This local file was exclusively created by open_private_export().
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		if ( ! unlink( $path ) ) {
			return false;
		}
		clearstatcache( true, $path );
		return ! file_exists( $path ) && ! is_link( $path );
	}

	/**
	 * Reject a configured private root inside known served roots.
	 *
	 * @param string $path   Canonical candidate path.
	 * @param string $option WP-CLI option name for diagnostics.
	 */
	private static function assert_outside_known_web_roots( string $path, string $option ): void {
		$path  = rtrim( wp_normalize_path( $path ), '/' );
		$roots = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) && '' !== trim( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = $_SERVER['DOCUMENT_ROOT'];
		}
		foreach ( $roots as $root ) {
			$real = realpath( (string) $root );
			if ( ! is_string( $real ) ) {
				continue;
			}
			$real = rtrim( wp_normalize_path( $real ), '/' );
			if ( $path === $real || str_starts_with( $path . '/', $real . '/' ) ) {
				self::cli_error( $option . ' must be outside ABSPATH, WP_CONTENT_DIR, and any detected DOCUMENT_ROOT.' );
			}
		}
	}

	/**
	 * Require an authenticated, authorized WP-CLI operator.
	 *
	 * @param string $capability Required CLM capability.
	 */
	private static function require_operator( string $capability ): void {
		if ( get_current_user_id() <= 0 ) {
			self::cli_error( 'Use the WP-CLI global --user=<login|id> option; anonymous/root-only execution is not authorized.' );
		}
		if ( ! current_user_can( $capability ) ) {
			self::cli_error( sprintf( 'The selected WordPress user lacks %s.', $capability ) );
		}
		$permission = Access::permission( $capability );
		if ( is_wp_error( $permission ) ) {
			self::cli_error( 'The selected WordPress user does not satisfy the active Congregation Assistant group-scope policy for this command.' );
		}
	}

	/**
	 * Whether the selected operator has the canonical private-export authority.
	 *
	 * The fixed role policy grants this capability only to Coordinators. Do not
	 * accept the retired clm_export_sensitive alias at this command boundary.
	 */
	private static function current_operator_can_include_private_export(): bool {
		return current_user_can( Capabilities::EXPORT_GROUP_DATA );
	}

	/** Require an authenticated import identity before opening a source database. */
	private static function require_import_identity(): void {
		if ( get_current_user_id() <= 0 ) {
			self::cli_error( 'Use the WP-CLI global --user=<login|id> option; anonymous/root-only execution is not authorized.' );
		}
		if ( ! current_user_can( Capabilities::MANAGE_SECURITY ) ) {
			self::cli_error( sprintf( 'The selected WordPress user lacks %s.', Capabilities::MANAGE_SECURITY ) );
		}
	}

	/**
	 * Authorize existing source groups and identify groups an access manager may
	 * provision atomically with the import.
	 *
	 * A newly activated, otherwise empty plugin has no operational scope yet. The
	 * activating recovery operator may bootstrap the source-derived group set only
	 * when they hold both security and access-management capabilities. Any existing
	 * plugin data disables that exception.
	 *
	 * @param array<int|string> $source_group_ids Planned source groups.
	 * @return list<int> Missing destination groups whose operator scope must be created.
	 * @throws \RuntimeException When destination scope or bootstrap state is unsafe.
	 */
	private static function authorize_import_groups( array $source_group_ids ): array {
		global $wpdb;
		$source_group_ids = self::normalize_group_ids( $source_group_ids );
		if ( array() === $source_group_ids ) {
			throw new \RuntimeException( 'The migration must select at least one group.' );
		}

		$table = Installer::table( 'groups' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id,active,deleted_at FROM %i ORDER BY id', $table ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Destination groups could not be inspected safely.' );
		}
		$existing = array();
		$active   = array();
		$deleted  = array();
		foreach ( $rows as $row ) {
			$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
			if ( ! is_int( $group_id ) || $group_id <= 0 ) {
				throw new \RuntimeException( 'A destination group identifier is invalid.' );
			}
			$existing[ $group_id ] = 1 === (int) ( $row['active'] ?? 0 );
			$deleted[ $group_id ]  = null !== ( $row['deleted_at'] ?? null );
			if ( $existing[ $group_id ] ) {
				$active[] = $group_id;
			}
		}

		$permission = Access::permission( Capabilities::MANAGE_SECURITY );
		$bootstrap  = is_wp_error( $permission );
		if ( $bootstrap ) {
			if ( array() !== $active || ! current_user_can( Capabilities::MANAGE_ACCESS ) || ! self::destination_is_empty_for_group_bootstrap() ) {
				throw new \RuntimeException( 'The selected WordPress user does not satisfy the active Congregation Assistant group-scope policy for this import.' );
			}
			$current = array();
		} else {
			$current = self::normalize_group_ids( Access::current_user_groups() );
		}

		$new_groups = array();
		foreach ( $source_group_ids as $group_id ) {
			if ( isset( $existing[ $group_id ] ) ) {
				if ( $deleted[ $group_id ] ) {
					throw new \RuntimeException( sprintf( 'Destination group %d was deleted and its audited identity cannot be reused.', $group_id ) );
				}
				if ( ! $existing[ $group_id ] ) {
					throw new \RuntimeException( sprintf( 'Destination group %d is inactive and must be reconciled before import.', $group_id ) );
				}
				if ( ! in_array( $group_id, $current, true ) ) {
					throw new \RuntimeException( sprintf( 'The selected WordPress user is not assigned to destination group %d.', $group_id ) );
				}
				continue;
			}
			if ( ! current_user_can( Capabilities::MANAGE_ACCESS ) ) {
				throw new \RuntimeException( sprintf( 'Destination group %d does not exist; an access manager must provision it.', $group_id ) );
			}
			$new_groups[] = $group_id;
		}

		self::$authorized_groups = self::normalize_group_ids( array_merge( $current, $new_groups ) );
		return $new_groups;
	}

	/**
	 * Verify that an unscoped bootstrap import cannot attach to existing data.
	 *
	 * @return bool Whether every non-audit destination table is empty.
	 * @throws \RuntimeException When destination table state cannot be verified.
	 */
	private static function destination_is_empty_for_group_bootstrap(): bool {
		global $wpdb;
		$ignored = array(
			Installer::table( 'audit_log' ),
			Installer::table( 'groups' ),
			Installer::table( 'overseer_groups' ),
		);
		foreach ( array_values( array_unique( Installer::tables() ) ) as $table ) {
			if ( in_array( $table, $ignored, true ) ) {
				continue;
			}
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			if ( '' !== (string) $wpdb->last_error || ! is_numeric( $count ) ) {
				throw new \RuntimeException( 'Destination bootstrap state could not be verified.' );
			}
			if ( (int) $count > 0 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Grant the importing access manager authoritative scope to newly created groups.
	 *
	 * @param array<int>        $group_ids    Newly provisioned group IDs.
	 * @param int               $user_id      Accountable importing WordPress user.
	 * @param array<int,string> $group_states Import collision outcomes.
	 * @throws \RuntimeException When accountable scope provisioning fails.
	 */
	private static function grant_import_group_scopes( array $group_ids, int $user_id, array $group_states ): void {
		if ( array() === $group_ids ) {
			return;
		}
		if ( $user_id <= 0 || ! current_user_can( Capabilities::MANAGE_ACCESS ) ) {
			throw new \RuntimeException( 'An accountable access manager is required to provision source groups.' );
		}

		global $wpdb;
		$table = Installer::table( 'overseer_groups' );
		$now   = current_time( 'mysql', true );
		foreach ( self::normalize_group_ids( $group_ids ) as $group_id ) {
			if ( 'inserted' !== ( $group_states[ $group_id ] ?? null ) ) {
				throw new \RuntimeException( sprintf( 'Destination group %d changed during import authorization; retry after reconciling access.', $group_id ) );
			}
			$result = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (user_id,group_id,assigned_at,revoked_at,assigned_by,created_at)
					 VALUES (%d,%d,%s,NULL,%d,%s)
					 ON DUPLICATE KEY UPDATE assigned_at=VALUES(assigned_at),revoked_at=NULL,assigned_by=VALUES(assigned_by)',
					$table,
					$user_id,
					$group_id,
					$now,
					$user_id,
					$now
				)
			);
			if ( false === $result ) {
				throw new \RuntimeException( sprintf( 'Importer scope for group %d could not be provisioned.', $group_id ) );
			}
		}
	}

	/**
	 * Retire untouched fixed-count setup rows absent from the source group plan.
	 *
	 * Only rows carrying explicit upgrade provenance are eligible. If one has
	 * acquired domain data since it was marked, migration stops instead of making
	 * an ownership decision.
	 *
	 * @param array<int|string> $selected_group_ids Source group IDs retained by import.
	 * @return bool Whether any placeholder was retired.
	 * @throws \RuntimeException When a placeholder owns data or cannot be retired atomically.
	 */
	private static function retire_unused_setup_placeholders( array $selected_group_ids ): bool {
		global $wpdb;
		$table    = Installer::table( 'groups' );
		$scope    = Installer::table( 'overseer_groups' );
		$selected = array_fill_keys( self::normalize_group_ids( $selected_group_ids ), true );
		$rows     = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id FROM %i WHERE setup_placeholder = 1 AND deleted_at IS NULL ORDER BY id FOR UPDATE', $table ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Setup groups could not be inspected safely.' );
		}

		$retired           = false;
		$retired_group_ids = array();
		$now               = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
			if ( ! is_int( $group_id ) || $group_id <= 0 || isset( $selected[ $group_id ] ) ) {
				continue;
			}
			if ( self::destination_group_has_domain_data( $group_id ) ) {
				throw new \RuntimeException( sprintf( 'Unused setup group %d now owns data and must be reconciled before import.', $group_id ) );
			}
			$result = $wpdb->update(
				$table,
				array(
					'setup_placeholder' => 0,
					'active'            => 0,
					'updated_at'        => $now,
				),
				array(
					'id'                => $group_id,
					'setup_placeholder' => 1,
				),
				array( '%d', '%d', '%s' ),
				array( '%d', '%d' )
			);
			if ( false === $result ) {
				throw new \RuntimeException( sprintf( 'Unused setup group %d could not be retired.', $group_id ) );
			}
			$revoked = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET revoked_at = %s WHERE group_id = %d AND revoked_at IS NULL',
					$scope,
					$now,
					$group_id
				)
			);
			if ( false === $revoked ) {
				throw new \RuntimeException( sprintf( 'Scopes for unused setup group %d could not be revoked.', $group_id ) );
			}
			self::mark_affected_scope( 'groups', $group_id );
			self::bump( 'groups', 'updated' );
			$retired_group_ids[] = $group_id;
			$retired             = true;
		}
		if ( array() !== $retired_group_ids ) {
			self::$authorized_groups = self::normalize_group_ids(
				array_values( array_diff( self::$authorized_groups, $retired_group_ids ) )
			);
		}
		return $retired;
	}

	/**
	 * Determine whether a destination group already owns domain or privacy data.
	 *
	 * @param int $group_id Group identifier.
	 * @return bool Whether a plugin row references the group.
	 * @throws \RuntimeException When ownership queries fail.
	 */
	private static function destination_group_has_domain_data( int $group_id ): bool {
		global $wpdb;
		foreach ( Installer::group_owned_tables() as $logical_table ) {
			$table = Installer::table( $logical_table );
			Db::clear_error();
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1', $table, $group_id ) );
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Destination group ownership could not be verified.' );
			}
			if ( null !== $value ) {
				return true;
			}
		}

		Db::clear_error();
		$allocated = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE allocation_group_id = %d LIMIT 1',
				Installer::table( 'territories' ),
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Destination group responsibility could not be verified.' );
		}
		if ( null !== $allocated ) {
			return true;
		}

		Db::clear_error();
		$cycle = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1',
				Installer::table( 'territory_allocation_cycles' ),
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Destination group allocation-cycle history could not be verified.' );
		}
		if ( null !== $cycle ) {
			return true;
		}
		return false;
	}

	/**
	 * Require rollback-capable custom tables before any import validation.
	 *
	 * @throws \RuntimeException When a destination table is not transactional.
	 */
	private static function assert_transactional_destination(): void {
		global $wpdb;
		foreach ( array_values( array_unique( Installer::tables() ) ) as $table ) {
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ),
				ARRAY_A
			);
			if ( ! is_array( $row ) || strtolower( (string) ( $row['Engine'] ?? '' ) ) !== 'innodb' ) {
				throw new \RuntimeException( 'All Congregation Assistant destination tables must use InnoDB before import or dry-run validation.' );
			}
		}
	}

	/**
	 * Start and verify the destination transaction used by commit and dry-run.
	 *
	 * @throws \RuntimeException When the transaction cannot be started or verified.
	 */
	private static function begin_destination_transaction(): void {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'Could not start and verify the destination transaction.' );
		}
		try {
			if ( self::destination_transaction_is_open() ) {
				return;
			}
		} catch ( \Throwable $error ) {
			try {
				self::rollback_destination_transaction();
			} catch ( \Throwable ) {
				throw new \RuntimeException( 'The destination transaction start and compensating rollback could not be verified.', 0, $error );
			}
			throw $error;
		}
		self::rollback_destination_transaction();
		throw new \RuntimeException( 'Could not start and verify the destination transaction.' );
	}

	/**
	 * Commit and verify that the destination transaction is closed.
	 *
	 * @throws \RuntimeException When commit cannot be confirmed.
	 */
	private static function commit_destination_transaction(): void {
		global $wpdb;
		if ( false === $wpdb->query( 'COMMIT' ) || self::destination_transaction_is_open() ) {
			throw new \RuntimeException( 'Could not commit and verify the destination transaction.' );
		}
	}

	/**
	 * Roll back and verify that the destination transaction is closed.
	 *
	 * @throws \RuntimeException When rollback cannot be confirmed.
	 */
	private static function rollback_destination_transaction(): void {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) || self::destination_transaction_is_open() ) {
			throw new \RuntimeException( 'Could not roll back and verify the destination transaction.' );
		}
	}

	/**
	 * Read MySQL/MariaDB's session transaction state without guessing.
	 *
	 * @return bool Whether the current connection has an open transaction.
	 * @throws \RuntimeException When the state query fails or is ambiguous.
	 */
	private static function destination_transaction_is_open(): bool {
		global $wpdb;
		$state = $wpdb->get_var( 'SELECT @@SESSION.in_transaction' );
		if ( '' !== (string) $wpdb->last_error || ! in_array( (string) $state, array( '0', '1' ), true ) ) {
			throw new \RuntimeException( 'Could not read the destination transaction state.' );
		}
		return '1' === (string) $state;
	}

	/**
	 * Require the current operator to oversee a group.
	 *
	 * @param int $group_id Group ID to authorize.
	 */
	private static function require_group_scope( int $group_id ): void {
		if ( ! in_array( $group_id, self::$authorized_groups, true ) ) {
			self::cli_error( 'The selected WordPress user is not assigned to group ' . $group_id . '.' );
		}
	}

	/**
	 * Require an active destination group.
	 *
	 * @param int $group_id Group ID to validate.
	 */
	private static function assert_group_exists( int $group_id ): void {
		global $wpdb;
		$table = Installer::table( 'groups' );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL', $table, $group_id ) ) ) {
			self::cli_error( 'Group ' . $group_id . ' does not exist or is inactive.' );
		}
	}

	/**
	 * Read a bounded group ID from WP-CLI options.
	 *
	 * @param array<string,mixed> $assoc Named WP-CLI options.
	 * @param string              $name  Option name without leading dashes.
	 * @return int Validated group ID.
	 */
	private static function option_group( array $assoc, string $name ): int {
		try {
			return self::bounded_int( $assoc[ $name ] ?? null, 1, 65535, '--' . $name );
		} catch ( \Throwable $error ) {
			self::cli_error( self::safe_error( $error ) );
		}
	}

	/**
	 * Determine whether a safe source table exists.
	 *
	 * @param \SQLite3 $db    Read-only legacy database.
	 * @param string   $table Validated source table name.
	 * @return bool Whether the source table exists.
	 */
	private static function table_exists( \SQLite3 $db, string $table ): bool {
		if ( ! self::safe_identifier( $table ) ) {
			return false;
		}
		$stmt = $db->prepare( "SELECT 1 FROM sqlite_master WHERE type='table' AND name=:name LIMIT 1" );
		$stmt->bindValue( ':name', $table, SQLITE3_TEXT );
		$result = $stmt->execute();
		$value  = $result ? $result->fetchArray( SQLITE3_NUM ) : false;
		if ( $result ) {
			$result->finalize();
		}
		$stmt->close();
		return is_array( $value );
	}

	/**
	 * Read the safe column names for a source table.
	 *
	 * @param \SQLite3 $db    Read-only legacy database.
	 * @param string   $table Validated source table name.
	 * @return array<string,bool> Column-name set.
	 */
	private static function table_columns( \SQLite3 $db, string $table ): array {
		if ( ! self::safe_identifier( $table ) ) {
			return array();
		}
		$result = $db->query( sprintf( 'PRAGMA table_info("%s")', $table ) );
		$out    = array();
		if ( $result ) {
			while ( true ) {
				$row = $result->fetchArray( SQLITE3_ASSOC );
				if ( false === $row ) {
					break;
				}
				if ( isset( $row['name'] ) && self::safe_identifier( (string) $row['name'] ) ) {
					$out[ (string) $row['name'] ] = true;
				}
			}
			$result->finalize();
		}
		return $out;
	}

	/**
	 * Count source rows within the migration safety bound.
	 *
	 * @param \SQLite3 $db    Read-only legacy database.
	 * @param string   $table Validated source table name.
	 * @return int Bounded row count.
	 * @throws \RuntimeException When the identifier or row count is unsafe.
	 */
	private static function table_count( \SQLite3 $db, string $table ): int {
		if ( ! self::safe_identifier( $table ) ) {
			throw new \RuntimeException( 'Unsafe source table identifier.' );
		}
		$count = $db->querySingle( sprintf( 'SELECT COUNT(*) FROM "%s"', $table ) );
		if ( ! is_int( $count ) ) {
			$count = (int) $count;
		}
		if ( $count < 0 || $count > self::MAX_ROWS_PER_TABLE ) {
			throw new \RuntimeException( sprintf( 'Source table %s exceeds the row safety bound.', $table ) );
		}
		return $count;
	}

	/**
	 * Reject an oversized source field before SQLite materializes it in PHP.
	 *
	 * @param \SQLite3 $db        Read-only source database.
	 * @param string   $table     Safe source table name.
	 * @param string   $column    Safe source column name.
	 * @param int      $max_bytes Maximum permitted byte length.
	 * @throws \RuntimeException When the schema, query, or bound is invalid.
	 */
	private static function assert_source_column_bytes( \SQLite3 $db, string $table, string $column, int $max_bytes ): void {
		if ( ! self::safe_identifier( $table ) || ! self::safe_identifier( $column ) || $max_bytes <= 0 ) {
			throw new \RuntimeException( 'An unsafe source byte-bound query was requested.' );
		}
		if ( ! self::table_exists( $db, $table ) || ! isset( self::table_columns( $db, $table )[ $column ] ) ) {
			throw new \RuntimeException( sprintf( 'Required source column %s.%s is missing.', $table, $column ) );
		}
		$length = $db->querySingle( sprintf( 'SELECT MAX(LENGTH("%s")) FROM "%s"', $column, $table ) );
		if ( null === $length ) {
			return;
		}
		if ( ! is_int( $length ) && ! ( is_string( $length ) && preg_match( '/^\d+$/', $length ) ) ) {
			throw new \RuntimeException( 'A source field length could not be measured safely.' );
		}
		if ( (int) $length > $max_bytes ) {
			throw new \RuntimeException( sprintf( 'Source column %s.%s exceeds its %d-byte safety bound.', $table, $column, $max_bytes ) );
		}
	}

	/**
	 * Record every row in a legacy table as intentionally excluded.
	 *
	 * @param \SQLite3 $db    Read-only legacy database.
	 * @param string   $table Source table name.
	 */
	private static function exclude_table( \SQLite3 $db, string $table ): void {
		if ( ! self::table_exists( $db, $table ) ) {
			return;
		}
		$count = self::table_count( $db, $table );
		for ( $i = 0; $i < $count; ++$i ) {
			self::bump( $table, 'excluded' );
		}
	}

	/**
	 * Mark every non-participant CLM source table as intentionally deferred.
	 *
	 * The participant staging pass must not create any relationship that would
	 * later prevent an overseer from moving a participant to the correct group.
	 * The full retry reads these tables again after manual group assignment.
	 *
	 * @param \SQLite3 $db Read-only legacy database.
	 */
	private static function exclude_participant_stage_tables( \SQLite3 $db ): void {
		$tables = array(
			'field_service_reports',
			'meeting_weeks',
			'meeting_parts',
			'assignments',
			'support_assignments',
			'uploaded_schedules',
			'congregation_events',
			'public_talks',
			'emergency_families',
			'emergency_family_members',
			'emergency_records',
			'emergency_deletion_requests',
			'users',
			'emergency_invites',
			'public_talk_invites',
		);
		foreach ( $tables as $table ) {
			self::exclude_table( $db, $table );
		}
		self::bump_by( 'app_settings', 'excluded', self::count_settings_except( $db, array( 'serviceGroups.config' ) ) );
	}

	/**
	 * Count non-empty values in a safe legacy column.
	 *
	 * @param \SQLite3 $db     Read-only legacy database.
	 * @param string   $table  Source table name.
	 * @param string   $column Source column name.
	 * @return int Matching row count.
	 */
	private static function count_nonempty( \SQLite3 $db, string $table, string $column ): int {
		if ( ! self::safe_identifier( $table ) || ! self::safe_identifier( $column ) || ! self::table_exists( $db, $table ) ) {
			return 0;
		}
		if ( ! isset( self::table_columns( $db, $table )[ $column ] ) ) {
			return 0;
		}
		return (int) $db->querySingle( sprintf( 'SELECT COUNT(*) FROM "%s" WHERE "%s" IS NOT NULL AND TRIM("%s") != \'\'', $table, $column, $column ) );
	}

	/**
	 * Count settings outside an explicit allowlist.
	 *
	 * @param \SQLite3      $db      Read-only legacy database.
	 * @param array<string> $allowed Setting names allowed for import.
	 * @return int Excluded setting count.
	 */
	private static function count_settings_except( \SQLite3 $db, array $allowed ): int {
		if ( ! self::table_exists( $db, 'app_settings' ) ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $allowed ), '?' ) );
		$stmt         = $db->prepare( 'SELECT COUNT(*) FROM "app_settings" WHERE "key" NOT IN (' . $placeholders . ')' );
		foreach ( array_values( $allowed ) as $index => $key ) {
			$stmt->bindValue( $index + 1, $key, SQLITE3_TEXT );
		}
		$result = $stmt->execute();
		$row    = $result ? $result->fetchArray( SQLITE3_NUM ) : false;
		if ( $result ) {
			$result->finalize();
		}
		$stmt->close();
		return is_array( $row ) ? (int) $row[0] : 0;
	}

	/**
	 * Increment one migration statistic.
	 *
	 * @param string $table Logical source or destination table.
	 * @param string $field Statistic field name.
	 */
	private static function bump( string $table, string $field ): void {
		self::$stats[ $table ] ??= array(
			'read'     => 0,
			'inserted' => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'excluded' => 0,
		);
		if ( isset( self::$stats[ $table ][ $field ] ) ) {
			++self::$stats[ $table ][ $field ];
		}
	}

	/**
	 * Add a positive amount to one migration statistic.
	 *
	 * @param string $table Logical source or destination table.
	 * @param string $field Statistic field name.
	 * @param int    $count Positive increment.
	 */
	private static function bump_by( string $table, string $field, int $count ): void {
		if ( $count <= 0 ) {
			return;
		}
		self::$stats[ $table ] ??= array(
			'read'     => 0,
			'inserted' => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'excluded' => 0,
		);
		if ( isset( self::$stats[ $table ][ $field ] ) ) {
			self::$stats[ $table ][ $field ] += $count;
		}
	}

	/** Render migration statistics in WP-CLI. */
	private static function render_stats(): void {
		$rows = array();
		foreach ( self::$stats as $table => $values ) {
			$rows[] = array_merge( array( 'table' => $table ), $values );
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'table', 'read', 'inserted', 'updated', 'skipped', 'excluded' ) );
	}

	/**
	 * Write one spreadsheet-safe CSV row.
	 *
	 * @param resource     $handle Exclusive private output handle.
	 * @param array<mixed> $row    Scalar or serializable cell values.
	 * @throws \RuntimeException When a cell is invalid or cannot be written.
	 */
	private static function write_csv_row( $handle, array $row ): void {
		$clean = array_map(
			static function ( mixed $value ): string {
				if ( null === $value ) {
					return '';
				}
				if ( is_bool( $value ) ) {
					$value = $value ? '1' : '0';
				}
				if ( ! is_scalar( $value ) ) {
					$value = self::encode_export_json( $value );
				}
				$text = str_replace( "\0", '', (string) $value );
				if ( preg_match( '//u', $text ) !== 1 ) {
					throw new \RuntimeException( 'A CSV value is not valid UTF-8.' );
				}
				// Spreadsheet programs can ignore a BOM, Unicode separators, and
				// ordinary whitespace before deciding that a cell is a formula.
					$formula = preg_match( '/^[\x{FEFF}\p{Z}\s]*[=+\-@]/u', $text );
				if ( false === $formula ) {
					throw new \RuntimeException( 'A CSV value could not be checked for formula injection.' );
				}
				if ( 1 === $formula ) {
					$text = "'" . $text;
				}
				return $text;
			},
			$row
		);
		if ( fputcsv( $handle, $clean, ',', '"', '' ) === false ) {
			throw new \RuntimeException( 'Could not write a CSV row.' );
		}
	}

	/**
	 * Encode and encrypt a private migration payload.
	 *
	 * @param array<string,mixed> $payload  Validated private values.
	 * @param string              $purpose  Cryptographic context.
	 * @param string              $id       Destination record ID.
	 * @param int|null            $group_id Owning group, when applicable.
	 * @return string Authenticated encryption envelope.
	 * @throws \JsonException When payload encoding fails.
	 */
	private static function encrypt_json( array $payload, string $purpose, string $id, ?int $group_id ): string {
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		return Crypto::encrypt( $json, $purpose, $id, $group_id );
	}

	/**
	 * Decrypt a private payload or return a legacy fallback.
	 *
	 * @param string              $envelope Encrypted payload, when present.
	 * @param string              $purpose  Cryptographic context.
	 * @param string              $id       Destination record ID.
	 * @param int|null            $group_id Owning group, when applicable.
	 * @param array<string,mixed> $fallback Legacy cleartext fallback.
	 * @return array<string,mixed> Decrypted private values.
	 * @throws \RuntimeException When decrypted JSON is not an object.
	 */
	private static function decrypt_json( string $envelope, string $purpose, string $id, ?int $group_id, array $fallback ): array {
		if ( '' === $envelope ) {
			return $fallback;
		}
		$decoded = json_decode( Crypto::decrypt( $envelope, $purpose, $id, $group_id ), true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException( 'An encrypted export field is not an object.' );
		}
		return $decoded;
	}

	/**
	 * Decrypt and validate a legacy emergency payload.
	 *
	 * @param string $envelope   Legacy authenticated encryption envelope.
	 * @param string $configured Legacy key material.
	 * @return array<string,mixed> Decrypted legacy payload.
	 * @throws \RuntimeException When the envelope cannot be authenticated.
	 */
	private static function legacy_decrypt_json( string $envelope, string $configured ): array {
		if ( strlen( $envelope ) > self::MAX_LEGACY_ENVELOPE_BYTES ) {
			throw new \RuntimeException( 'A legacy emergency envelope exceeds its byte bound.' );
		}
		if ( strlen( $configured ) > self::MAX_LEGACY_KEY_BYTES ) {
			throw new \RuntimeException( 'The legacy emergency key material exceeds its byte bound.' );
		}
		$parsed = json_decode( $envelope, true, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $parsed ) || ( $parsed['v'] ?? null ) !== 1 || ( $parsed['alg'] ?? null ) !== 'A256GCM' ) {
			throw new \RuntimeException( 'A legacy emergency envelope has an unsupported format.' );
		}
		foreach ( array( 'iv', 'tag', 'data' ) as $key ) {
			if ( ! is_string( $parsed[ $key ] ?? null ) ) {
				throw new \RuntimeException( 'A legacy emergency envelope is incomplete.' );
			}
		}
		if ( strlen( $parsed['iv'] ) > self::MAX_BASE64URL_IV_CHARS
			|| strlen( $parsed['tag'] ) > self::MAX_BASE64URL_TAG_CHARS
			|| strlen( $parsed['data'] ) > self::MAX_BASE64URL_PAYLOAD_CHARS
		) {
			throw new \RuntimeException( 'A legacy emergency envelope contains an oversized encoded field.' );
		}
		$material = trim( $configured );
		if ( preg_match( '/^[a-f0-9]{64}$/i', $material ) ) {
			$raw = hex2bin( $material );
		} else {
			$candidate  = strtr( $material, '-_', '+/' );
			$candidate .= str_repeat( '=', ( 4 - strlen( $candidate ) % 4 ) % 4 );
			// Decoding a validated migration key is cryptographic input handling,
			// not executable-code obfuscation.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$b64 = base64_decode( $candidate, true );
			$raw = is_string( $b64 ) && strlen( $b64 ) >= 32 ? $b64 : $material;
		}
		$key        = hash( 'sha256', 'clm-tool/emergency' . $raw, true );
		$iv         = self::base64url_decode( $parsed['iv'], self::MAX_BASE64URL_IV_CHARS );
		$tag        = self::base64url_decode( $parsed['tag'], self::MAX_BASE64URL_TAG_CHARS );
		$ciphertext = self::base64url_decode( $parsed['data'], self::MAX_BASE64URL_PAYLOAD_CHARS );
		if ( strlen( $iv ) !== 12 || strlen( $tag ) !== 16 ) {
			throw new \RuntimeException( 'A legacy emergency envelope has invalid parameters.' );
		}
		if ( strlen( $ciphertext ) > self::MAX_JSON_BYTES ) {
			throw new \RuntimeException( 'A legacy emergency ciphertext exceeds its byte bound.' );
		}
		$plain = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'clm-tool-emergency-v1' );
		if ( ! is_string( $plain ) ) {
			throw new \RuntimeException( 'A legacy emergency envelope could not be authenticated. Check the legacy key.' );
		}
		if ( strlen( $plain ) > self::MAX_JSON_BYTES ) {
			throw new \RuntimeException( 'A legacy emergency payload exceeds its byte bound.' );
		}
		$decoded = json_decode( $plain, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new \RuntimeException( 'A legacy emergency payload is not a JSON object.' );
		}
		return $decoded;
	}

	/**
	 * Strictly decode an unpadded base64url value.
	 *
	 * @param string $value     Encoded value.
	 * @param int    $max_chars Maximum encoded character count.
	 * @return string Decoded bytes.
	 * @throws \RuntimeException When the encoding is invalid.
	 */
	private static function base64url_decode( string $value, int $max_chars ): string {
		if ( strlen( $value ) > $max_chars ) {
			throw new \RuntimeException( 'Invalid base64url data.' );
		}
		$decoded = Base64Url::decode( $value );
		if ( false === $decoded ) {
			throw new \RuntimeException( 'Invalid base64url data.' );
		}
		return $decoded;
	}

	/**
	 * Validate a legacy identifier for safe destination use.
	 *
	 * @param mixed  $value Source identifier value.
	 * @param string $field Diagnostic field name.
	 * @return string Validated identifier.
	 * @throws \RuntimeException When the identifier is invalid.
	 */
	private static function source_id( mixed $value, string $field ): string {
		$id = trim( (string) ( $value ?? '' ) );
		if ( '' === $id || strlen( $id ) > 64 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) {
			throw new \RuntimeException( sprintf( 'Invalid %s id.', $field ) );
		}
		return $id;
	}

	/**
	 * Build a bounded namespaced identifier.
	 *
	 * @param string $prefix Identifier namespace.
	 * @param int    $id     Positive legacy identifier.
	 * @return string Namespaced identifier.
	 * @throws \RuntimeException When the result exceeds the identifier bound.
	 */
	private static function namespaced_id( string $prefix, int $id ): string {
		$value = $prefix . '-' . $id;
		if ( strlen( $value ) > 64 ) {
			throw new \RuntimeException( 'A namespaced legacy id is too long.' );
		}
		return $value;
	}

	/**
	 * Sanitize and validate bounded migration text.
	 *
	 * @param mixed  $value    Source value.
	 * @param int    $max      Maximum character count.
	 * @param bool   $required Whether blank text is prohibited.
	 * @param string $field    Diagnostic field name.
	 * @return string Sanitized text.
	 * @throws \RuntimeException When the value is invalid or overlong.
	 */
	private static function text( mixed $value, int $max, bool $required, string $field ): string {
		if ( ! is_scalar( $value ) && null !== $value ) {
			throw new \RuntimeException( $field . ' must be text.' );
		}
		$text   = sanitize_textarea_field( (string) ( $value ?? '' ) );
		$length = mb_strlen( $text );
		if ( $length > $max ) {
			throw new \RuntimeException( sprintf( '%s exceeds the %d-character limit.', $field, $max ) );
		}
		if ( $required && trim( $text ) === '' ) {
			throw new \RuntimeException( $field . ' is required.' );
		}
		return $text;
	}

	/**
	 * Sanitize optional bounded migration text.
	 *
	 * @param mixed $value Source value.
	 * @param int   $max   Maximum character count.
	 * @return string|null Sanitized text, or null when blank.
	 */
	private static function nullable_text( mixed $value, int $max ): ?string {
		$text = self::text( $value, $max, false, 'optional text' );
		return '' === $text ? null : $text;
	}

	/**
	 * Validate an integer inside inclusive bounds.
	 *
	 * @param mixed  $value Source value.
	 * @param int    $min   Minimum allowed value.
	 * @param int    $max   Maximum allowed value.
	 * @param string $field Diagnostic field name.
	 * @return int Validated integer.
	 * @throws \RuntimeException When the value is not within bounds.
	 */
	private static function bounded_int( mixed $value, int $min, int $max, string $field ): int {
		if ( is_string( $value ) && ! preg_match( '/^-?\d+$/', $value ) ) {
			throw new \RuntimeException( $field . ' must be an integer.' );
		}
		$number = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $number || $number < $min || $number > $max ) {
			throw new \RuntimeException( sprintf( '%s must be between %d and %d.', $field, $min, $max ) );
		}
		return (int) $number;
	}

	/**
	 * Validate an optional integer inside inclusive bounds.
	 *
	 * @param mixed $value Source value.
	 * @param int   $min   Minimum allowed value.
	 * @param int   $max   Maximum allowed value.
	 * @return int|null Validated integer, or null when blank.
	 * @throws \RuntimeException When the value is not within bounds.
	 */
	private static function nullable_int( mixed $value, int $min, int $max ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d+$/', $value ) ) ) && (int) $value >= $min && (int) $value <= $max ) {
			return (int) $value;
		}
		throw new \RuntimeException( 'A bounded integer is invalid.' );
	}

	/**
	 * Validate an optional decimal inside inclusive bounds.
	 *
	 * @param mixed  $value Source value.
	 * @param float  $min   Minimum allowed value.
	 * @param float  $max   Maximum allowed value.
	 * @param string $field Diagnostic field name.
	 * @return float|null Rounded decimal, or null when blank.
	 * @throws \RuntimeException When the value is not within bounds.
	 */
	private static function nullable_decimal( mixed $value, float $min, float $max, string $field ): ?float {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (float) $value < $min || (float) $value > $max ) {
			throw new \RuntimeException( $field . ' is invalid.' );
		}
		return round( (float) $value, 2 );
	}

	/**
	 * Normalize a strict Boolean value to zero or one.
	 *
	 * @param mixed  $value Source value.
	 * @param string $field Diagnostic field name.
	 * @return int Zero or one.
	 * @throws \RuntimeException When the value is not a strict Boolean.
	 */
	private static function boolean_int( mixed $value, string $field ): int {
		if ( in_array( $value, array( true, 1, '1' ), true ) ) {
			return 1;
		}
		if ( in_array( $value, array( false, 0, '0' ), true ) ) {
			return 0;
		}
		throw new \RuntimeException( $field . ' is not a Boolean.' );
	}

	/**
	 * Validate a string against an explicit allowlist.
	 *
	 * @param mixed         $value   Source value.
	 * @param array<string> $allowed Permitted values.
	 * @param string        $field   Diagnostic field name.
	 * @return string Validated value.
	 * @throws \RuntimeException When the value is not allowed.
	 */
	private static function enum( mixed $value, array $allowed, string $field ): string {
		$value = (string) $value;
		if ( ! in_array( $value, $allowed, true ) ) {
			throw new \RuntimeException( $field . ' has an unsupported value.' );
		}
		return $value;
	}

	/**
	 * Validate a configurable support-role identifier from a frozen source.
	 *
	 * Unknown-but-well-formed IDs remain importable as disabled historical
	 * duties, while malformed identifiers are rejected before any write.
	 *
	 * @param mixed $value Source value.
	 * @return string Validated stable role ID.
	 * @throws \RuntimeException When the role ID is malformed.
	 */
	private static function support_role( mixed $value ): string {
		try {
			return Support_Roles::stored_id( $value );
		} catch ( Domain\Domain_Error $error ) {
			throw new \RuntimeException( 'Support role has an unsupported value.', 0, $error );
		}
	}

	/**
	 * Require a valid ISO calendar date.
	 *
	 * @param mixed  $value Source value.
	 * @param string $field Diagnostic field name.
	 * @return string Validated ISO date.
	 * @throws \RuntimeException When the date is missing or invalid.
	 */
	private static function date( mixed $value, string $field ): string {
		$date = self::nullable_date( $value );
		if ( null === $date ) {
			throw new \RuntimeException( $field . ' is required.' );
		}
		return $date;
	}

	/**
	 * Validate an optional ISO calendar date.
	 *
	 * @param mixed $value Source value.
	 * @return string|null Validated ISO date, or null when blank.
	 * @throws \RuntimeException When the date is invalid.
	 */
	private static function nullable_date( mixed $value ): ?string {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text ) ) {
			throw new \RuntimeException( 'An ISO date is invalid.' );
		}
		$date   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $text, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) || $date->format( 'Y-m-d' ) !== $text ) {
			throw new \RuntimeException( 'An ISO date is invalid.' );
		}
		return $date->format( 'Y-m-d' );
	}

	/**
	 * Normalize a timestamp or supply the current UTC database time.
	 *
	 * @param mixed $value Source timestamp.
	 * @return string UTC MySQL datetime.
	 */
	private static function sql_datetime( mixed $value ): string {
		return self::nullable_datetime( $value ) ?? current_time( 'mysql', true );
	}

	/**
	 * Validate and normalize an optional source timestamp.
	 *
	 * @param mixed $value Source timestamp.
	 * @return string|null UTC MySQL datetime, or null when blank.
	 * @throws \RuntimeException When the timestamp is invalid.
	 */
	private static function nullable_datetime( mixed $value ): ?string {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}(?:[T ][0-2]\d:[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:Z|[+\-]\d{2}:\d{2})?)?$/', $text ) ) {
			throw new \RuntimeException( 'A source timestamp is invalid.' );
		}
		try {
			$date = new \DateTimeImmutable( $text, new \DateTimeZone( 'UTC' ) );
			if ( $date->format( 'Y-m-d' ) !== substr( $text, 0, 10 ) ) {
				throw new \RuntimeException( 'A source timestamp is invalid.' );
			}
			return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'A source timestamp is invalid.' );
		}
	}

	/**
	 * Validate an optional 24-hour time.
	 *
	 * @param mixed $value Source time.
	 * @return string|null Validated HH:MM time, or null when blank.
	 * @throws \RuntimeException When the time is invalid.
	 */
	private static function nullable_time( mixed $value ): ?string {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
			throw new \RuntimeException( 'A start-time override is invalid.' );
		}
		return $value;
	}

	/**
	 * Validate a territory service year.
	 *
	 * @param mixed $value Source year.
	 * @return string Four-digit service year.
	 * @throws \RuntimeException When the year is invalid.
	 */
	private static function service_year( mixed $value ): string {
		$value = trim( (string) ( $value ?? '' ) );
		if ( ! preg_match( '/^20\d{2}$/', $value ) ) {
			throw new \RuntimeException( 'A territory service year must use YYYY.' );
		}
		return $value;
	}

	/**
	 * Decode and validate a bounded JSON list.
	 *
	 * @param mixed  $value Source array or encoded JSON.
	 * @param string $field Diagnostic field name.
	 * @param int    $max   Maximum encoded byte count.
	 * @return list<mixed> Decoded JSON list.
	 * @throws \RuntimeException When the value is oversized or not a list.
	 */
	private static function json_array( mixed $value, string $field, int $max ): array {
		if ( null === $value || '' === $value ) {
			return array();
		}
		if ( is_array( $value ) ) {
			$decoded = $value;
		} else {
			$text = (string) $value;
			if ( strlen( $text ) > $max ) {
				throw new \RuntimeException( $field . ' exceeds its size bound.' );
			}
			$decoded = json_decode( $text, true, 64, JSON_THROW_ON_ERROR );
		}
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			throw new \RuntimeException( $field . ' must be a JSON array.' );
		}
		return $decoded;
	}

	/**
	 * Decode and validate a bounded JSON object.
	 *
	 * @param mixed  $value Encoded JSON object.
	 * @param string $field Diagnostic field name.
	 * @param int    $max   Maximum encoded byte count.
	 * @return array<string,mixed> Decoded JSON object.
	 * @throws \RuntimeException When the value is oversized or not an object.
	 */
	private static function json_object( mixed $value, string $field, int $max ): array {
		$text = (string) $value;
		if ( strlen( $text ) > $max ) {
			throw new \RuntimeException( $field . ' exceeds its size bound.' );
		}
		$decoded = json_decode( $text, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) || ( array_is_list( $decoded ) && trim( $text ) !== '{}' ) ) {
			throw new \RuntimeException( $field . ' must be a JSON object.' );
		}
		return $decoded;
	}

	/**
	 * Validate an allowlisted legacy setting value.
	 *
	 * @param string $key Setting name.
	 * @param string $raw Raw legacy value.
	 * @return mixed Validated setting value.
	 * @throws \RuntimeException When the setting or value is unsupported.
	 */
	private static function safe_setting_value( string $key, string $raw ): mixed {
		if ( in_array( $key, array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' ), true ) ) {
			$items = self::json_array( $raw, $key, 100000 );
			if ( count( $items ) > 100 ) {
				throw new \RuntimeException( $key . ' contains too many participants.' );
			}
			$out = array();
			foreach ( $items as $item ) {
				$id = self::source_id( $item, $key . ' participant' );
				self::require_known_or_target( 'participants', $id, $key );
				$out[] = $id;
			}
			return array_values( array_unique( $out ) );
		}
		if ( 'partTypeMinRatings' === $key ) {
			$items   = self::json_object( $raw, $key, 100000 );
			$allowed = array( 'talk', 'gems', 'bibleReading', 'conversation', 'followUp', 'whatWouldYouSay', 'makingDisciples', 'explainingBeliefs', 'discussion', 'cbs', 'localNeeds', 'prayer', 'chairman' );
			$out     = array();
			foreach ( $items as $type => $rating ) {
				if ( ! in_array( $type, $allowed, true ) ) {
					throw new \RuntimeException( 'partTypeMinRatings contains an unknown part type.' );
				}
				$out[ $type ] = self::bounded_int( $rating, 1, 5, 'partTypeMinRatings rating' );
			}
			return $out;
		}
		if ( 'supportDefaultMonth' === $key ) {
			return self::enum( $raw, array( 'current', 'next' ), $key );
		}
		if ( 'showPreviousMonthInline' === $key ) {
			$value = strtolower( trim( $raw ) );
			if ( ! in_array( $value, array( 'true', 'false', '1', '0' ), true ) ) {
				throw new \RuntimeException( 'showPreviousMonthInline is not Boolean.' );
			}
			return in_array( $value, array( 'true', '1' ), true );
		}
		if ( 'scheduleArchivedMonths' === $key ) {
			$months = self::json_array( $raw, $key, 100000 );
			if ( count( $months ) > 120 ) {
				throw new \RuntimeException( 'scheduleArchivedMonths contains too many months.' );
			}
			$out = array();
			foreach ( $months as $month ) {
				if ( ! is_string( $month ) || ! preg_match( '/^20\d{2}-(?:0[1-9]|1[0-2])$/', $month ) ) {
					throw new \RuntimeException( 'scheduleArchivedMonths contains an invalid month.' );
				}
				$out[] = $month;
			}
			return array_values( array_unique( $out ) );
		}
		throw new \RuntimeException( 'An unsupported setting reached the safe importer.' );
	}

	/**
	 * Validate a bounded coordinate list.
	 *
	 * @param array<mixed> $items   Source coordinate values.
	 * @param string       $field   Diagnostic field name.
	 * @param int          $minimum Minimum number of points.
	 * @return list<array{lat:float,lng:float}> Validated points.
	 * @throws \RuntimeException When a point or bound is invalid.
	 */
	private static function coordinates( array $items, string $field, int $minimum = 0 ): array {
		if ( count( $items ) < $minimum ) {
			throw new \RuntimeException( $field . ' contains too few points.' );
		}
		if ( count( $items ) > 5000 ) {
			throw new \RuntimeException( $field . ' contains too many points.' );
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['lat'], $item['lng'] ) || ! is_numeric( $item['lat'] ) || ! is_numeric( $item['lng'] ) ) {
				throw new \RuntimeException( $field . ' contains an invalid point.' );
			}
			$lat = (float) $item['lat'];
			$lng = (float) $item['lng'];
			if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
				throw new \RuntimeException( $field . ' contains an out-of-range point.' );
			}
			$out[] = array(
				'lat' => $lat,
				'lng' => $lng,
			);
		}
		return $out;
	}

	/**
	 * Validate highlighted-road geometry.
	 *
	 * @param array<mixed> $items Source road values.
	 * @return list<array{name:string,coordinates:list<array{lat:float,lng:float}>}> Validated roads.
	 * @throws \RuntimeException When a road is invalid or exceeds a bound.
	 */
	private static function roads( array $items ): array {
		if ( count( $items ) > 500 ) {
			throw new \RuntimeException( 'Highlighted roads contains too many roads.' );
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				throw new \RuntimeException( 'A highlighted road is invalid.' );
			}
			$out[] = array(
				'name'        => self::text( $item['name'] ?? '', 300, true, 'road name' ),
				'coordinates' => self::coordinates( is_array( $item['coordinates'] ?? null ) ? $item['coordinates'] : array(), 'road coordinates' ),
			);
		}
		return $out;
	}

	/**
	 * Check a legacy SQL identifier against a strict grammar.
	 *
	 * @param string $value Candidate identifier.
	 * @return bool Whether the identifier is safe.
	 */
	private static function safe_identifier( string $value ): bool {
		return (bool) preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $value );
	}

	/**
	 * Convert an internal error to bounded single-line CLI text.
	 *
	 * @param \Throwable $error Internal error.
	 * @return string Sanitized diagnostic text.
	 */
	private static function safe_error( \Throwable $error ): string {
		$message = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $error->getMessage() ) ?? 'migration error';
		return mb_substr( $message, 0, 240 );
	}

	/**
	 * Stop a WP-CLI command with an operator-safe message.
	 *
	 * @param string $message Error message.
	 */
	private static function cli_error( string $message ): never {
		\WP_CLI::error( $message );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
