<?php
/**
 * Versioned database schema lifecycle and uninstall purge service.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versioned, dbDelta-compatible schema lifecycle.
 *
 * Custom tables are intentional: the data is relational, privacy-sensitive,
 * and unsuitable for public posts/postmeta. No foreign keys are declared
 * because WordPress must support varied MySQL/MariaDB configurations; service
 * code is responsible for transactional cascades and integrity checks.
 */
final class Installer {
	public const SCHEMA_VERSION          = '1.0.95';
	public const DB_VERSION_OPTION       = 'clm_overseer_suite_db_version';
	public const REWRITE_VERSION         = '5';
	public const REWRITE_VERSION_OPTION  = 'clm_overseer_suite_rewrite_version';
	public const PURGE_OPTION            = 'clm_overseer_suite_purge_on_uninstall';
	public const INSTALLED_AT_OPTION     = 'clm_overseer_suite_installed_at';
	public const SITE_UUID_OPTION        = 'clm_overseer_suite_site_uuid';
	public const BOOTSTRAP_ACCESS_OPTION = 'clm_overseer_suite_bootstrap_access';

	/**
	 * Whether this request already has a deferred rewrite verification.
	 *
	 * @var bool
	 */
	private static bool $rewrite_refresh_scheduled = false;

	/**
	 * Whether this request already owns the site-specific schema mutex.
	 *
	 * @var bool
	 */
	private static bool $schema_lock_held = false;

	/**
	 * Name of the advisory mutex currently held by this request.
	 *
	 * @var string|null
	 */
	private static ?string $schema_lock_name = null;

	/** Maximum time to wait for another request's schema lifecycle. */
	private const SCHEMA_LOCK_TIMEOUT_SECONDS = 10;

	/**
	 * Map stable domain names to site-prefixed tables.
	 *
	 * @return array<string,string>
	 */
	public static function tables(): array {
		global $wpdb;

		$base = $wpdb->prefix . 'clm_';
		return array(
			'user_links'                            => $base . 'user_links',
			'groups'                                => $base . 'groups',
			'group_builder_plans'                   => $base . 'group_builder_plans',
			'overseer_groups'                       => $base . 'overseer_groups',
			'participants'                          => $base . 'participants',
			'field_service_reports'                 => $base . 'field_service_reports',
			'emergency_families'                    => $base . 'emergency_families',
			'emergency_family_members'              => $base . 'emergency_family_members',
			'emergency_invites'                     => $base . 'emergency_invites',
			'emergency_records'                     => $base . 'emergency_records',
			'emergency_deletion_requests'           => $base . 'emergency_deletion_requests',
			'support_assignments'                   => $base . 'support_assignments',
			'support_revisions'                     => $base . 'support_revisions',
			'support_revision_assignments'          => $base . 'support_revision_assignments',
			'service_schedule_assignments'          => $base . 'service_schedule_assignments',
			'service_schedule_revisions'            => $base . 'service_schedule_revisions',
			'service_schedule_revision_assignments' => $base . 'service_schedule_revision_assignments',
			'field_service_meeting_arrangements'    => $base . 'field_service_meeting_arrangements',
			'field_service_meeting_occurrences'     => $base . 'field_service_meeting_occurrences',
			'field_service_meeting_rotations'       => $base . 'field_service_meeting_rotations',
			'field_service_meeting_group_turns'     => $base . 'field_service_meeting_group_turns',
			'shepherding_calls'                     => $base . 'shepherding_calls',
			'shepherding_call_households'           => $base . 'shepherding_call_households',
			'shepherding_call_visitors'             => $base . 'shepherding_call_visitors',
			'shepherding_visit_skips'               => $base . 'shepherding_visit_skips',
			'service_overseer_group_visits'         => $base . 'service_overseer_group_visits',
			'meeting_weeks'                         => $base . 'meeting_weeks',
			'meeting_parts'                         => $base . 'meeting_parts',
			'assignments'                           => $base . 'assignments',
			'schedule_revisions'                    => $base . 'schedule_revisions',
			'schedule_revision_assignments'         => $base . 'schedule_revision_assignments',
			'schedule_publications'                 => $base . 'schedule_publications',
			'uploaded_schedules'                    => $base . 'uploaded_schedules',
			'congregation_events'                   => $base . 'congregation_events',
			'public_talks'                          => $base . 'public_talks',
			'public_talk_invites'                   => $base . 'public_talk_invites',
			// The original SQLite app called this app_settings; the WordPress
			// domain layer uses the shorter clm_settings physical name.
			'app_settings'                          => $base . 'settings',
			'settings'                              => $base . 'settings',
			'territories'                           => $base . 'territories',
			'territory_map_cards'                   => $base . 'territory_map_cards',
			'territory_assignments'                 => $base . 'territory_assignments',
			'territory_requests'                    => $base . 'territory_requests',
			'meeting_attendance'                    => $base . 'meeting_attendance',
			'memorial_attendance'                   => $base . 'memorial_attendance',
			'analysis_reports'                      => $base . 'analysis_reports',
			'branch_reports'                        => $base . 'branch_reports',
			'branch_report_entries'                 => $base . 'branch_report_entries',
			'report_delegates'                      => $base . 'report_delegates',
			'announcements'                         => $base . 'announcements',
			'announcement_proposals'                => $base . 'announcement_proposals',
			'public_talk_hosts'                     => $base . 'public_talk_hosts',
			'public_talk_outlines'                  => $base . 'public_talk_outlines',
			'public_talk_speaker_outlines'          => $base . 'public_talk_speaker_outlines',
			'public_talk_visiting_speakers'         => $base . 'public_talk_visiting_speakers',
			'public_talk_visiting_outlines'         => $base . 'public_talk_visiting_outlines',
			'public_talk_away'                      => $base . 'public_talk_away',
			'watchtower_conductors'                 => $base . 'watchtower_conductors',
			'public_talk_outline_suggestions'       => $base . 'public_talk_outline_suggestions',
			'assignment_notices'                    => $base . 'assignment_notices',
			'notifications'                         => $base . 'notifications',
			'hall_duties'                           => $base . 'hall_duties',
			'special_assignments'                   => $base . 'special_assignments',
			'territory_allocation_cycles'           => $base . 'territory_allocation_cycles',
			'territory_sync_runs'                   => $base . 'territory_sync_runs',
			'congregation_boundaries'               => $base . 'congregation_boundaries',
			'audit_log'                             => $base . 'audit_log',
			'public_sessions'                       => $base . 'public_sessions',
			'mobile_pairing_grants'                 => $base . 'mobile_pairing_grants',
			'mobile_devices'                        => $base . 'mobile_devices',
			'mobile_refresh_tokens'                 => $base . 'mobile_refresh_tokens',
			'mobile_request_nonces'                 => $base . 'mobile_request_nonces',
			'web_push_subscriptions'                => $base . 'web_push_subscriptions',
			'private_media'                         => $base . 'private_media',
			'private_media_parts'                   => $base . 'private_media_parts',
			'message_log'                           => $base . 'message_log',
			'notification_log'                      => $base . 'notification_log',
			'privacy_requests'                      => $base . 'privacy_requests',
			'privacy_notice_reads'                  => $base . 'privacy_notice_reads',
			'pioneer_hours'                         => $base . 'pioneer_hours',
			'pioneer_hours_goals'                   => $base . 'pioneer_hours_goals',
			'auxiliary_pioneer_applications'        => $base . 'auxiliary_pioneer_applications',
			'public_witnessing_locations'           => $base . 'public_witnessing_locations',
			'public_witnessing_shifts'              => $base . 'public_witnessing_shifts',
			'public_witnessing_reservations'        => $base . 'public_witnessing_reservations',
			'maintenance_cards'                     => $base . 'maintenance_cards',
			'maintenance_assignments'               => $base . 'maintenance_assignments',
			'maintenance_helper_requests'           => $base . 'maintenance_helper_requests',
		);
	}

	/**
	 * Resolve a stable domain name to its site-prefixed table name.
	 *
	 * @param string $name Allowlisted domain table name.
	 *
	 * @return string Site-prefixed table name.
	 * @throws \InvalidArgumentException When the domain table name is unknown.
	 */
	public static function table( string $name ): string {
		$tables = self::tables();
		if ( ! isset( $tables[ $name ] ) ) {
			throw new \InvalidArgumentException( 'Unknown Congregation Assistant table name.' );
		}
		return $tables[ $name ];
	}

	/**
	 * Tables whose rows carry a direct congregation-group ownership column.
	 *
	 * Keep this list canonical because setup migration, legacy import, and safe
	 * group deletion must agree. Audit rows are deliberately excluded: their
	 * actor_group_id is immutable historical context rather than owned data. The
	 * congregation boundary is also excluded: schema 1.0.30 retains a nullable
	 * group_id only as a migration bridge and stores the live record globally.
	 *
	 * @return list<string> Logical table names with a group_id column.
	 */
	public static function group_owned_tables(): array {
		return array(
			'participants',
			'field_service_reports',
			'assignments',
			'schedule_revision_assignments',
			'support_assignments',
			'support_revision_assignments',
			'emergency_families',
			'emergency_invites',
			'emergency_records',
			'emergency_deletion_requests',
			'territories',
			'territory_map_cards',
			'territory_assignments',
			'territory_requests',
			'public_sessions',
			'private_media',
			'message_log',
			'privacy_requests',
			'service_schedule_assignments',
			'service_schedule_revision_assignments',
			'field_service_meeting_arrangements',
			'field_service_meeting_occurrences',
			'field_service_meeting_group_turns',
			'service_overseer_group_visits',
			'hall_duties',
			'public_witnessing_shifts',
		);
	}

	/**
	 * Whether first-run access tables are verifiably empty.
	 *
	 * Both current groups and historical scopes must be absent. Database errors
	 * fail closed because a missing or malformed count is never treated as zero.
	 */
	public static function bootstrap_tables_are_empty(): bool {
		global $wpdb;

		foreach ( array( 'groups', 'overseer_groups' ) as $logical_table ) {
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( $logical_table ) ) );
			if ( ! is_numeric( $count ) || 0 !== (int) $count ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether access setup has no real congregation groups or scope history.
	 *
	 * Pre-1.0.7 releases created an arbitrary number of pristine setup groups.
	 * The upgrade marks only rows whose generated shape and lack of domain data
	 * were verified. Those marked rows are not configured congregation groups and
	 * must not prevent the accountable operator from completing first-run setup.
	 * Database errors fail closed.
	 */
	public static function bootstrap_access_is_unconfigured(): bool {
		global $wpdb;

		$real_groups = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE setup_placeholder = 0 AND deleted_at IS NULL',
				self::table( 'groups' )
			)
		);
		if ( ! is_numeric( $real_groups ) || 0 !== (int) $real_groups ) {
			return false;
		}

		$scope_history = $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( 'overseer_groups' ) )
		);
		return is_numeric( $scope_history ) && 0 === (int) $scope_history;
	}

	/**
	 * Whether one operator has never had an authoritative overseer scope.
	 *
	 * @param int $user_id WordPress user identifier.
	 */
	public static function bootstrap_user_has_no_scope_history( int $user_id ): bool {
		return 0 === self::bootstrap_user_scope_history_count( $user_id );
	}

	/**
	 * Whether an authoritative scope row exists for one assigned overseer.
	 *
	 * @param int $user_id WordPress user identifier.
	 */
	public static function bootstrap_user_has_scope_history( int $user_id ): bool {
		$count = self::bootstrap_user_scope_history_count( $user_id );
		return null !== $count && $count > 0;
	}

	/**
	 * Count one operator's authoritative scope history, or return null on error.
	 *
	 * @param int $user_id WordPress user identifier.
	 */
	public static function bootstrap_user_scope_history_count( int $user_id ): ?int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return null;
		}
		$count     = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_id = %d',
				self::table( 'overseer_groups' ),
				$user_id
			)
		);
		$validated = filter_var(
			$count,
			FILTER_VALIDATE_INT,
			array( 'options' => array( 'min_range' => 0 ) )
		);
		return is_int( $validated ) ? $validated : null;
	}

	/**
	 * Install and verify plugin state during activation.
	 *
	 * @param bool $network_wide Whether WordPress requested network activation.
	 */
	public static function activate( bool $network_wide = false ): void {
		unset( $network_wide );
		self::assert_requirements();
		$activating_user_id = get_current_user_id();
		$activation_phase   = (object) array( 'armed' => false );

		// Migration helpers intentionally stop unsafe requests with wp_die(). PHP
		// exits do not execute catch/finally blocks, so arm a shutdown compensation
		// before with_schema_lock() registers its release callback. FIFO shutdown
		// ordering then clears failed activation work while the schema lock is held.
		register_shutdown_function(
			static function () use ( $activation_phase, $activating_user_id ): void {
				if ( true !== $activation_phase->armed ) {
					return;
				}
				$activation_phase->armed = false;
				self::compensate_failed_activation( $activating_user_id );
			}
		);

		$outcome = self::with_schema_lock(
			static function () use ( $activation_phase, $activating_user_id ): void {
				$activation_phase->armed = true;
				try {
					self::run_activation_phase(
						static function () use ( $activating_user_id ): void {
							// Remove any orphaned events from an earlier failed activation
							// attempt. Scheduling is restored only after every install
							// verification succeeds, while the same lifecycle mutex still
							// excludes an uninstall purge.
							Jobs::deactivate();
							self::install_site( $activating_user_id );
							Jobs::activate();
							if ( false === Audit::log( 'plugin.activated', 'plugin', null, null, 'success', array( 'status' => 'installed' ), $activating_user_id ) ) {
								// The WordPress fatal-response helper exits in production and
								// would bypass activation-phase compensation.
								throw new \RuntimeException( esc_html__( 'Activation could not be recorded in the Congregation Assistant security audit trail.', 'clm-overseer-suite' ) );
							}
							// The uninstall barrier is cleared last. A failure before this
							// point leaves stale loaded requests unable to recreate limiter
							// state, and any failure here is followed by a compensating audit.
							Abuse_Control_Store::activate();
						},
						$activating_user_id
					);
				} finally {
					$activation_phase->armed = false;
				}
			}
		);
		if ( ! $outcome['acquired'] ) {
			wp_die( esc_html__( 'Congregation Assistant could not acquire its schema-upgrade lock; activation was stopped safely. Retry after other requests finish.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Run schema-locked activation work with fail-safe cron cleanup.
	 *
	 * @param callable():void $phase              Verified installation, scheduling, audit, and barrier work.
	 * @param int             $activating_user_id Accountable activation actor.
	 * @throws \Throwable When an activation phase fails after cleanup is attempted.
	 */
	private static function run_activation_phase( callable $phase, int $activating_user_id ): void {
		try {
			$phase();
		} catch ( \Throwable $error ) {
			self::compensate_failed_activation( $activating_user_id );
			throw $error;
		}
	}

	/**
	 * Best-effort compensation for any failed activation phase.
	 *
	 * @param int $activating_user_id Accountable activation actor.
	 */
	private static function compensate_failed_activation( int $activating_user_id ): void {
		// If the required success audit was already written and clearing the
		// uninstall barrier then failed, this fixed failure event explicitly
		// supersedes it. Audit faults must never mask the activation failure.
		try {
			if ( false === Audit::log( 'plugin.activation_failed', 'plugin', null, null, 'failure', array( 'error_code' => 'activation_phase_failed' ), $activating_user_id ) ) {
				self::report_internal_error( 'activation_cleanup', 'failure_audit_failed' );
			}
		} catch ( \Throwable ) {
			self::report_internal_error( 'activation_cleanup', 'failure_audit_failed' );
		}
		// Scheduling can itself be extended by WordPress callbacks. If any
		// activation phase aborts, make a final best effort to leave no
		// executable hooks against an incomplete schema.
		try {
			Jobs::deactivate();
		} catch ( \Throwable ) {
			self::report_internal_error( 'activation_cleanup', 'cron_deactivation_failed' );
		}
	}

	/**
	 * Stop scheduled services without removing persisted data.
	 *
	 * @param bool $network_wide Whether WordPress requested network deactivation.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		unset( $network_wide );

		// Deactivation is deliberately non-destructive. Tables, roles, encryption
		// metadata, and audit history remain available for safe reactivation.
		Audit::log( 'plugin.deactivated', 'plugin', null, null, 'success' );
		Jobs::deactivate();
		flush_rewrite_rules( false );
	}

	/**
	 * Install a newer verified schema when the stored version is outdated.
	 *
	 * @return bool Whether the verified schema and role policy are ready for
	 *              plugin service registration in this request.
	 * @phpstan-impure Reads, migrates, and verifies persistent site state.
	 */
	public static function maybe_upgrade(): bool {
		global $wp_version;

		if ( version_compare( PHP_VERSION, '8.2.0', '<' )
			|| ! isset( $wp_version )
			|| version_compare( (string) $wp_version, '6.9', '<' )
			|| ! self::runtime_extensions_available()
		) {
			return false;
		}
		$observed = (string) get_option( self::DB_VERSION_OPTION, '0' );
		if ( version_compare( $observed, self::SCHEMA_VERSION, '>' ) ) {
			do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'schema_downgrade_blocked' );
			return false;
		}
		if ( self::SCHEMA_VERSION === $observed ) {
			self::refresh_rewrite_rules();
			return true;
		}

		$outcome = self::with_schema_lock(
			static function (): bool {
				// Re-read the durable row only after acquiring the cross-request mutex.
				// get_option() may retain this request's pre-lock cached value after a
				// different worker completes the upgrade while this one is waiting.
				$installed = self::persisted_schema_version();
				if ( null === $installed ) {
					do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'schema_marker_unreadable' );
					return false;
				}
				if ( version_compare( $installed, self::SCHEMA_VERSION, '>' ) ) {
					do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'schema_downgrade_blocked' );
					return false;
				}
				$fresh_install = '0' === $installed && ! self::existing_schema_detected();
				if ( version_compare( $installed, self::SCHEMA_VERSION, '<' ) ) {
					if ( $fresh_install ) {
						self::ensure_site_uuid();
					} else {
						self::assert_site_uuid();
					}
					self::assert_user_link_uniqueness( $installed, $fresh_install );
					// Reached on every request through plugins_loaded, so a boundary an
					// operator must reconcile by hand defers the upgrade instead of ending
					// the request. Stopping here would take the whole site down, including
					// the admin screens needed to resolve it.
					if ( ! self::assert_global_boundary_uniqueness( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'boundary_uniqueness' );
						return false;
					}
					if ( ! self::prepare_assignment_classroom_keys( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'assignment_classroom_keys' );
						return false;
					}
					self::install_schema();
					try {
						\CLM\OverseerSuite\Domain\Public_Talk_Outline_Seed::seed();
					} catch ( \Throwable ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'public_talk_outline_seed' );
						return false;
					}
					if ( ! self::migrate_what_would_you_say_parts( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'what_would_you_say_parts' );
						return false;
					}
					if ( ! self::migrate_assignment_group_ownership( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'assignment_group_ownership' );
						return false;
					}
					if ( ! self::migrate_territory_allocations( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'territory_allocations' );
						return false;
					}
					if ( ! self::migrate_territory_allocation_cycles( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'territory_allocation_cycles' );
						return false;
					}
					if ( ! self::migrate_global_congregation_boundary( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'boundary_migration' );
						return false;
					}
					if ( ! self::revoke_unbound_mobile_access( $installed, $fresh_install ) ) {
						wp_die( esc_html__( 'Legacy mobile access could not be revoked safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
					}
					if ( ! self::migrate_group_overseer_device_scopes( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'group_overseer_device_scopes' );
						return false;
					}
					if ( ! self::extend_mobile_logins( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'mobile_logins' );
						return false;
					}
					if ( ! self::copy_inbox_push_choice( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'inbox_push_choice' );
						return false;
					}
					if ( ! self::migrate_shepherding_call_households( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'shepherding_call_households' );
						return false;
					}
					if ( ! self::backfill_continuous_auxiliary_since( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'continuous_auxiliary_since' );
						return false;
					}
					if ( ! self::backfill_notification_request_ids( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'notification_request_ids' );
						return false;
					}
					if ( ! self::move_territory_servant_duty( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'territory_servant_duty' );
						return false;
					}
					if ( ! self::migrate_hall_congregations( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'hall_congregations' );
						return false;
					}
					if ( ! self::copy_reports_push_choice( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'reports_push_choice' );
						return false;
					}
					if ( ! self::migrate_assignment_classrooms( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'assignment_classrooms' );
						return false;
					}
					if ( ! self::publish_existing_schedule_months( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'schedule_publications' );
						return false;
					}
					if ( ! self::stop_auto_fill_for_excluded( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'excluded_frequency' );
						return false;
					}
					self::migrate_group_display_order( $installed );
					self::mark_legacy_group_placeholders( $installed );
					if ( ! self::remove_legacy_sensitive_unlock_state( $installed ) ) {
						wp_die( esc_html__( 'Retired Congregation Assistant login-prompt metadata could not be removed; the schema version was not advanced.', 'clm-overseer-suite' ) );
					}
					if ( ! Capabilities::install_and_migrate_role_policy( $installed, $fresh_install ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'role_policy' );
						return false;
					}
					if ( ! self::maybe_initialize_legacy_bootstrap_access( $installed ) ) {
						do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'bootstrap_access' );
						return false;
					}
					update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION, false );
					if ( self::SCHEMA_VERSION !== self::persisted_schema_version() ) {
						wp_die( esc_html__( 'The verified Congregation Assistant schema version could not be persisted.', 'clm-overseer-suite' ) );
					}
				}
				return true;
			}
		);
		if ( ! $outcome['acquired'] || true !== $outcome['result'] ) {
			return false;
		}
		self::refresh_rewrite_rules();
		return true;
	}

	/**
	 * Keep WordPress available while exposing a fail-closed upgrade status.
	 *
	 * Plugin routes and domain services are deliberately not registered by the
	 * caller. Only a generic administrator notice and Site Health result remain.
	 */
	public static function register_upgrade_deferred_status(): void {
		add_action( 'admin_notices', array( self::class, 'upgrade_deferred_notice' ) );
		add_filter( 'site_status_tests', array( self::class, 'upgrade_deferred_site_health' ) );
	}

	/** Show an actionable generic notice to WordPress administrators only. */
	public static function upgrade_deferred_notice(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( Capabilities::MANAGE_ACCESS ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>'
			. esc_html__( 'Congregation Assistant is temporarily unavailable.', 'clm-overseer-suite' )
			. '</strong> '
			. esc_html__( 'A security-sensitive upgrade could not be completed safely. WordPress remains available and Congregation Assistant will retry automatically on a later request. If this persists, review Site Health and the server error log.', 'clm-overseer-suite' )
			. '</p></div>';
	}

	/**
	 * Add one direct Site Health test while normal plugin services are disabled.
	 *
	 * @param array<string,mixed> $tests Existing Site Health tests.
	 * @return array<string,mixed>
	 */
	public static function upgrade_deferred_site_health( array $tests ): array {
		$tests['direct']['clm_overseer_upgrade_deferred'] = array(
			'label' => __( 'Congregation Assistant security upgrade', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'upgrade_deferred_health_result' ),
		);
		return $tests;
	}

	/**
	 * Return the fail-closed upgrade status for WordPress Site Health.
	 *
	 * @return array<string,mixed>
	 */
	public static function upgrade_deferred_health_result(): array {
		return array(
			'label'       => __( 'Congregation Assistant services are paused', 'clm-overseer-suite' ),
			'status'      => 'critical',
			'badge'       => array(
				'label' => __( 'Security', 'clm-overseer-suite' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__(
				'A security-sensitive Congregation Assistant upgrade is incomplete. WordPress remains available, but plugin routes stay disabled until a later request completes and verifies the upgrade.',
				'clm-overseer-suite'
			) . '</p>',
			'actions'     => '',
			'test'        => 'clm_overseer_upgrade_deferred',
		);
	}

	/**
	 * Install and verify one WordPress site's plugin state.
	 *
	 * @param int $activating_user_id Accountable activating WordPress user ID.
	 */
	private static function install_site( int $activating_user_id ): void {
		if ( $activating_user_id <= 0 || ! get_user_by( 'id', $activating_user_id ) ) {
			wp_die( esc_html__( 'Activate Congregation Assistant while signed in as the initial accountable operator.', 'clm-overseer-suite' ) );
		}
		$installed = self::persisted_schema_version();
		if ( null === $installed ) {
			wp_die( esc_html__( 'The Congregation Assistant database schema marker could not be read safely.', 'clm-overseer-suite' ) );
		}
		if ( version_compare( $installed, self::SCHEMA_VERSION, '>' ) ) {
			wp_die( esc_html__( 'This Congregation Assistant package is older than the installed database schema. Activation was stopped to prevent a destructive downgrade.', 'clm-overseer-suite' ) );
		}
		$fresh_install = '0' === $installed && ! self::existing_schema_detected();
		if ( $fresh_install ) {
			self::ensure_site_uuid();
		} else {
			self::assert_site_uuid();
		}
		self::assert_user_link_uniqueness( $installed, $fresh_install );
		// Explicit activation is an operator action WordPress reports back, so the
		// refusal is stated directly here rather than deferred.
		if ( ! self::assert_global_boundary_uniqueness( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'More than one legacy congregation boundary exists, or the existing boundary could not be inspected safely. Reconcile the boundary records before retrying; no boundary was deleted.', 'clm-overseer-suite' ) );
		}
		if ( ! self::prepare_assignment_classroom_keys( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing meeting assignments could not be prepared for auxiliary classrooms; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		self::install_schema();
		\CLM\OverseerSuite\Domain\Public_Talk_Outline_Seed::seed();
		if ( ! self::migrate_what_would_you_say_parts( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing What Would You Say? parts could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_assignment_group_ownership( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing meeting and support assignments could not be given stable historical group ownership; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_territory_allocations( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Territory allocations could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_territory_allocation_cycles( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Territory allocation tracking could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_global_congregation_boundary( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The congregation boundary could not be migrated to congregation-wide scope; its existing geometry was retained and the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::revoke_unbound_mobile_access( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Legacy mobile access could not be revoked safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_group_overseer_device_scopes( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Group Overseer mobile devices could not be upgraded safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::extend_mobile_logins( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Connected phone logins could not be changed to last until they are disconnected; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::copy_inbox_push_choice( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing push notification choices could not be copied to the new inbox setting; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_shepherding_call_households( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing shepherding calls could not be migrated to multi-publisher households; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::backfill_continuous_auxiliary_since( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The start month of continuous auxiliary pioneers could not be recorded; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::backfill_notification_request_ids( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing unread request notifications could not be indexed safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::move_territory_servant_duty( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The Territory servant duty could not be moved to the publisher record; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::copy_reports_push_choice( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing push notification choices could not be copied to the new monthly report reminder setting; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::migrate_assignment_classrooms( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'Existing meeting assignments could not be migrated to multi-classroom storage safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::publish_existing_schedule_months( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The schedule months that already have names could not be marked as published; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! self::stop_auto_fill_for_excluded( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The auto-assignment frequency of publishers who are not used for meeting parts could not be set to 0%; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		self::migrate_group_display_order( $installed );
		self::mark_legacy_group_placeholders( $installed );
		if ( ! self::remove_legacy_sensitive_unlock_state( $installed ) ) {
			wp_die( esc_html__( 'Retired Congregation Assistant login-prompt metadata could not be removed; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! Capabilities::install_and_migrate_role_policy( $installed, $fresh_install ) ) {
			wp_die( esc_html__( 'The Congregation Assistant roles or existing access profiles could not be migrated and verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( $fresh_install ) {
			if ( ! Capabilities::grant_bootstrap_user( $activating_user_id ) ) {
				wp_die( esc_html__( 'The activating operator could not be provisioned with the exact Coordinator role profile.', 'clm-overseer-suite' ) );
			}
			foreach ( Capabilities::coordinator_defaults() as $capability ) {
				if ( ! user_can( $activating_user_id, $capability ) ) {
					wp_die( esc_html__( 'The activating operator capabilities could not be verified.', 'clm-overseer-suite' ) );
				}
			}
			$activating_user = get_user_by( 'id', $activating_user_id );
			if (
				! $activating_user instanceof \WP_User
				|| array( Capabilities::ROLE_COORDINATOR ) !== array_values(
					array_intersect( Capabilities::plugin_roles(), array_map( 'strval', $activating_user->roles ) )
				)
			) {
				wp_die( esc_html__( 'The activating operator Coordinator role could not be verified.', 'clm-overseer-suite' ) );
			}
			self::initialize_bootstrap_access( $activating_user_id, true );
			self::grant_bootstrap_groups( $activating_user_id );
		} elseif ( ! self::maybe_initialize_legacy_bootstrap_access( $installed ) ) {
			wp_die( esc_html__( 'The recoverable first-run access marker could not be persisted during upgrade.', 'clm-overseer-suite' ) );
		}
		update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION, false );
		if ( self::SCHEMA_VERSION !== self::persisted_schema_version() ) {
			wp_die( esc_html__( 'The Congregation Assistant schema version could not be persisted.', 'clm-overseer-suite' ) );
		}
		if ( get_option( self::PURGE_OPTION, null ) === null ) {
			add_option( self::PURGE_OPTION, false, '', false );
		}
		if ( get_option( self::INSTALLED_AT_OPTION, '' ) === '' ) {
			add_option( self::INSTALLED_AT_OPTION, current_time( 'mysql', true ), '', false );
		}
		self::refresh_rewrite_rules( true );
	}

	/**
	 * Register and flush public rewrite rules once per rewrite contract version.
	 *
	 * This version is deliberately independent of the database schema: adding a
	 * public shell must not imply a data migration, while existing sites still
	 * need the new routes immediately after updating.
	 *
	 * @param bool $force Whether activation should refresh even when current.
	 */
	private static function refresh_rewrite_rules( bool $force = false ): void {
		if ( '' === trim( (string) get_option( 'permalink_structure', '' ) ) ) {
			return;
		}
		if (
			! $force
			&& self::REWRITE_VERSION === (string) get_option( self::REWRITE_VERSION_OPTION, '' )
			&& self::participant_rewrite_rules_ready()
		) {
			return;
		}
		// Never touch the rewrite API before WordPress has built $wp_rewrite. This
		// runs from Plugin::boot() on plugins_loaded, and WordPress instantiates
		// $GLOBALS['wp_rewrite'] only after that action, so calling
		// add_rewrite_rule() here would be a fatal on every request. Registration
		// is finalize_rewrite_rules()' first step, so deferring loses nothing.
		if ( did_action( 'wp_loaded' ) ) {
			self::finalize_rewrite_rules();
			return;
		}
		if ( self::$rewrite_refresh_scheduled ) {
			return;
		}
		self::$rewrite_refresh_scheduled = true;
		add_action( 'wp_loaded', array( self::class, 'finalize_rewrite_rules' ), PHP_INT_MAX );
	}

	/** Flush, verify, and only then persist the current rewrite contract. */
	public static function finalize_rewrite_rules(): void {
		self::$rewrite_refresh_scheduled = false;
		if ( '' === trim( (string) get_option( 'permalink_structure', '' ) ) ) {
			return;
		}
		self::register_public_rewrite_rules();
		flush_rewrite_rules( false );
		if ( ! self::participant_rewrite_rules_ready() ) {
			delete_option( self::REWRITE_VERSION_OPTION );
			do_action( 'clm_overseer_internal_error', 'rewrite_upgrade_deferred', self::REWRITE_VERSION );
			return;
		}
		update_option( self::REWRITE_VERSION_OPTION, self::REWRITE_VERSION, false );
		if ( self::REWRITE_VERSION !== (string) get_option( self::REWRITE_VERSION_OPTION, '' ) ) {
			do_action( 'clm_overseer_internal_error', 'rewrite_upgrade_deferred', self::REWRITE_VERSION );
		}
	}

	/** Register every plugin-owned public rewrite before a verified flush. */
	private static function register_public_rewrite_rules(): void {
		Public_Forms::add_rewrite_rules();
		Participant_Web_App::add_rewrite_rules();
	}

	/** Return whether WordPress persisted every exact participant-app rule. */
	private static function participant_rewrite_rules_ready(): bool {
		$rules = get_option( 'rewrite_rules', array() );
		if ( ! is_array( $rules ) ) {
			return false;
		}
		$expected = array(
			'^clm/app/?$'                      => 'index.php?clm_participant_web_app=app',
			'^clm/app/manifest$'               => 'index.php?clm_participant_web_app=manifest',
			'^clm/app/service-worker$'         => 'index.php?clm_participant_web_app=service-worker',
			'^clm/app/app$'                    => 'index.php?clm_participant_web_app=script',
			'^clm/app/core$'                   => 'index.php?clm_participant_web_app=core',
			'^clm/app/admin$'                  => 'index.php?clm_participant_web_app=admin',
			'^clm/app/admin-ops$'              => 'index.php?clm_participant_web_app=admin-ops',
			'^clm/app/manifest\\.webmanifest$' => 'index.php?clm_participant_web_app=manifest',
			'^clm/app/service-worker\\.js$'    => 'index.php?clm_participant_web_app=service-worker',
			'^clm/app/app\\.js$'               => 'index.php?clm_participant_web_app=script',
			'^clm/app/core-v1\\.js$'           => 'index.php?clm_participant_web_app=core',
			'^clm/app/admin\\.js$'             => 'index.php?clm_participant_web_app=admin',
			'^clm/app/admin-ops\\.js$'         => 'index.php?clm_participant_web_app=admin-ops',
			'^clm/connect/?$'                  => 'index.php?clm_participant_web_app=connect',
			'^clm/hall-rota/?$'                => 'index.php?clm_participant_web_app=hall-rota',
		);
		foreach ( $expected as $pattern => $target ) {
			if ( ! isset( $rules[ $pattern ] ) || $target !== $rules[ $pattern ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Recover the accountable bootstrap marker for pre-1.0.8 empty installs.
	 *
	 * The activation audit identifies the original operator without trusting the
	 * user running this upgrade. A storage failure leaves the schema version
	 * unchanged so a later request can safely retry.
	 *
	 * @param string $installed Previously installed schema version.
	 */
	private static function maybe_initialize_legacy_bootstrap_access( string $installed ): bool {
		global $wpdb;

		if ( version_compare( $installed, '1.0.8', '>=' ) || null !== self::bootstrap_access_state() ) {
			return true;
		}
		$actor = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT actor_user_id FROM %i WHERE action_name = %s AND outcome = %s AND actor_user_id IS NOT NULL ORDER BY id DESC LIMIT 1',
				self::table( 'audit_log' ),
				'plugin.activated',
				'success'
			)
		);
		if ( '' !== (string) $wpdb->last_error ) {
			return false;
		}
		$user_id = filter_var( $actor, FILTER_VALIDATE_INT );
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return true;
		}
		$user = get_user_by( 'id', $user_id );
		if (
			! $user instanceof \WP_User ||
			true !== ( $user->caps[ Capabilities::MANAGE_ACCESS ] ?? false ) ||
			true !== ( $user->caps[ Capabilities::MANAGE_SECURITY ] ?? false )
		) {
			return true;
		}
		$scopes_ready = self::retire_verified_legacy_bootstrap_scopes( $user_id );
		if ( false === $scopes_ready ) {
			return false;
		}
		if ( null === $scopes_ready || ! self::bootstrap_access_is_unconfigured() ) {
			return true;
		}
		$state = array(
			'user_id' => $user_id,
			'status'  => 'awaiting_actor',
		);
		add_option( self::BOOTSTRAP_ACCESS_OPTION, $state, '', false );
		return self::bootstrap_access_state() === $state;
	}

	/**
	 * Retire only the exact scope batch created for pristine legacy placeholders.
	 *
	 * Old releases created one active scope for every generated setup group. A
	 * reactivation refreshed the common assignment timestamp but retained the
	 * common creation timestamp. Complete set equality and batch invariants keep
	 * this cleanup from classifying an edited or real assignment as installer
	 * state. Inspection and deletion are serialized and transactional.
	 *
	 * @param int $user_id Audited activating operator.
	 * @return bool|null True when ready, null when configured/non-applicable, or
	 *                   false when safe verification or persistence failed.
	 */
	private static function retire_verified_legacy_bootstrap_scopes( int $user_id ): ?bool {
		if ( $user_id <= 0 ) {
			return null;
		}

		try {
			return Access::with_provisioning_lock(
				static function () use ( $user_id ): ?bool {
					global $wpdb;

					if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
						return false;
					}

					try {
						$group_rows = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT id,setup_placeholder FROM %i ORDER BY id FOR UPDATE',
								self::table( 'groups' )
							),
							ARRAY_A
						);
						if ( ! is_array( $group_rows ) ) {
							throw new \RuntimeException( 'Legacy setup groups could not be locked.' );
						}

						$placeholder_ids = array();
						foreach ( $group_rows as $row ) {
							$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
							if ( ! is_int( $group_id ) || $group_id <= 0 || isset( $placeholder_ids[ $group_id ] ) ) {
								throw new \RuntimeException( 'Legacy setup group identifiers are invalid.' );
							}
							if ( 1 !== (int) ( $row['setup_placeholder'] ?? 0 ) ) {
								if ( false === $wpdb->query( 'ROLLBACK' ) ) {
									return false;
								}
								return null;
							}
							$placeholder_ids[ $group_id ] = true;
						}

						$scope_table = self::table( 'overseer_groups' );
						$scope_rows  = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT id,user_id,group_id,assigned_at,revoked_at,assigned_by,created_at FROM %i ORDER BY id FOR UPDATE',
								$scope_table
							),
							ARRAY_A
						);
						if ( ! is_array( $scope_rows ) ) {
							throw new \RuntimeException( 'Legacy setup scopes could not be locked.' );
						}
						if ( array() === $scope_rows ) {
							if ( false === $wpdb->query( 'COMMIT' ) ) {
								throw new \RuntimeException( 'Legacy setup inspection could not be committed.' );
							}
						} else {
							if ( count( $scope_rows ) !== count( $placeholder_ids ) ) {
								if ( false === $wpdb->query( 'ROLLBACK' ) ) {
									return false;
								}
								return null;
							}

							$scope_group_ids = array();
							$assigned_batch  = null;
							$created_batch   = null;
							foreach ( $scope_rows as $row ) {
								$scope_id    = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
								$scope_user  = filter_var( $row['user_id'] ?? null, FILTER_VALIDATE_INT );
								$group_id    = filter_var( $row['group_id'] ?? null, FILTER_VALIDATE_INT );
								$assigned_by = filter_var( $row['assigned_by'] ?? null, FILTER_VALIDATE_INT );
								$assigned_at = $row['assigned_at'] ?? null;
								$created_at  = $row['created_at'] ?? null;
								if (
									! is_int( $scope_id )
									|| $scope_id <= 0
									|| $scope_user !== $user_id
									|| $assigned_by !== $user_id
									|| ! is_int( $group_id )
									|| ! isset( $placeholder_ids[ $group_id ] )
									|| isset( $scope_group_ids[ $group_id ] )
									|| null !== ( $row['revoked_at'] ?? null )
									|| ! is_string( $assigned_at )
									|| ! is_string( $created_at )
									|| 1 !== preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $assigned_at )
									|| 1 !== preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $created_at )
									|| strcmp( $assigned_at, $created_at ) < 0
								) {
									if ( false === $wpdb->query( 'ROLLBACK' ) ) {
										return false;
									}
									return null;
								}
								$assigned_batch ??= $assigned_at;
								$created_batch  ??= $created_at;
								if ( $assigned_batch !== $assigned_at || $created_batch !== $created_at ) {
									if ( false === $wpdb->query( 'ROLLBACK' ) ) {
										return false;
									}
									return null;
								}
								$scope_group_ids[ $group_id ] = true;
							}
							$expected_group_ids = array_map( 'intval', array_keys( $placeholder_ids ) );
							$actual_group_ids   = array_map( 'intval', array_keys( $scope_group_ids ) );
							sort( $expected_group_ids, SORT_NUMERIC );
							sort( $actual_group_ids, SORT_NUMERIC );
							if ( $expected_group_ids !== $actual_group_ids ) {
								if ( false === $wpdb->query( 'ROLLBACK' ) ) {
									return false;
								}
								return null;
							}
							$deleted   = $wpdb->query(
								$wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', $scope_table, $user_id )
							);
							$remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $scope_table ) );
							if (
								count( $scope_rows ) !== $deleted
								|| ! is_numeric( $remaining )
								|| 0 !== (int) $remaining
							) {
								throw new \RuntimeException( 'Legacy setup scope cleanup could not be verified.' );
							}
							if (
								false === Audit::log(
									'access.legacy_bootstrap_scopes_retired',
									'wp_user',
									(string) $user_id,
									null,
									'success',
									array( 'count' => count( $scope_rows ) ),
									$user_id
								)
							) {
								throw new \RuntimeException( 'Legacy setup scope cleanup could not be audited.' );
							}
							if ( false === $wpdb->query( 'COMMIT' ) ) {
								throw new \RuntimeException( 'Legacy setup scope cleanup could not be committed.' );
							}
						}
					} catch ( \Throwable $error ) {
						$wpdb->query( 'ROLLBACK' );
						return false;
					}

					$stored = update_user_meta( $user_id, Access::USER_META_GROUPS, array() );
					if ( false === $stored && array() !== get_user_meta( $user_id, Access::USER_META_GROUPS, true ) ) {
						return false;
					}
					return true;
				}
			);
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Store a browser grant or non-authorizing CLI marker only while no groups or
	 * scope history exists.
	 *
	 * @param int  $user_id Accountable activating user.
	 * @param bool $required Whether persistence failure must abort activation.
	 */
	private static function initialize_bootstrap_access( int $user_id, bool $required ): bool {
		if ( null !== self::bootstrap_access_state() || ! self::bootstrap_tables_are_empty() ) {
			return true;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// WP-CLI has no browser cookie to bind. This exact-shape marker grants
			// nothing until the same operator returns in a real HTTPS session.
			$state = array(
				'user_id' => $user_id,
				'status'  => 'awaiting_actor',
			);
		} else {
			try {
				$state = Sensitive_Access::first_run_bootstrap_state( $user_id );
			} catch ( \Throwable $error ) {
				if ( $required ) {
					wp_die( esc_html__( 'The one-time Congregation Assistant setup grant requires HTTPS and the activating operator\'s current WordPress browser session.', 'clm-overseer-suite' ) );
				}
				return false;
			}
		}
		add_option( self::BOOTSTRAP_ACCESS_OPTION, $state, '', false );
		$stored = self::bootstrap_access_state() === $state;
		if ( $required && ! $stored ) {
			wp_die( esc_html__( 'The one-time Congregation Assistant setup grant could not be persisted.', 'clm-overseer-suite' ) );
		}
		return $stored;
	}

	/**
	 * Read the durable first-run state after any immediately preceding write.
	 *
	 * @phpstan-impure WordPress options are mutable database state.
	 */
	private static function bootstrap_access_state(): mixed {
		return get_option( self::BOOTSTRAP_ACCESS_OPTION, null );
	}

	/** Whether every PHP extension required by production dependencies is available. */
	public static function runtime_extensions_available(): bool {
		return extension_loaded( 'dom' )
			&& extension_loaded( 'fileinfo' )
			&& extension_loaded( 'iconv' )
			&& extension_loaded( 'json' )
			&& extension_loaded( 'openssl' )
			&& extension_loaded( 'simplexml' )
			&& extension_loaded( 'zip' )
			&& class_exists( \DOMDocument::class )
			&& class_exists( \SimpleXMLElement::class )
			&& class_exists( \ZipArchive::class )
			&& function_exists( 'iconv' );
	}

	/**
	 * Read and validate the durable schema marker without the WordPress option cache.
	 *
	 * The absent marker is the canonical fresh-install value. Any database error,
	 * non-string row, or unexpected version grammar is indeterminate and must fail
	 * closed rather than selecting a migration path from malformed state.
	 */
	private static function persisted_schema_version(): ?string {
		global $wpdb;

		try {
			Db::clear_error();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cross-request lifecycle correctness requires the durable row, not this request's option cache.
			$value = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
					$wpdb->options,
					self::DB_VERSION_OPTION
				)
			);
		} catch ( \Throwable ) {
			return null;
		}
		if ( Db::has_error() ) {
			return null;
		}
		if ( null === $value ) {
			return '0';
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[0-9]+\.[0-9]+\.[0-9]+)\z/', $value ) ) {
			return null;
		}
		return $value;
	}

	/**
	 * Recheck the destructive-purge safeguard against its durable option row.
	 *
	 * WordPress's option cache is request-local and can remain stale while a
	 * worker waits for the schema mutex. Only the exact serialized true value is
	 * authorized; missing or malformed rows and database failures fail closed.
	 */
	private static function persisted_purge_requested(): bool {
		global $wpdb;

		if ( ! defined( 'CLM_ALLOW_DATA_PURGE' ) || true !== CLM_ALLOW_DATA_PURGE ) {
			return false;
		}
		try {
			Db::clear_error();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cross-request destructive authorization must bypass this request's stale option cache.
			$value = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
					$wpdb->options,
					self::PURGE_OPTION
				)
			);
		} catch ( \Throwable ) {
			return false;
		}
		return ! Db::has_error() && is_string( $value ) && '1' === $value;
	}

	/**
	 * Serialize schema inspection, DDL, migrations, and marker persistence.
	 *
	 * The advisory lock is scoped to the selected database, site table prefix,
	 * and blog ID because MySQL lock names are shared across every database on one
	 * server. MySQL also releases it when the request connection closes, while
	 * finally handles ordinary returns and exceptions explicitly.
	 *
	 * @template T
	 * @param callable():T $callback Schema lifecycle work.
	 * @return array{acquired:bool,result:mixed}
	 * @phpstan-return array{acquired:bool,result:T|null}
	 * @throws \RuntimeException Internally when the selected database identity is unavailable.
	 */
	private static function with_schema_lock( callable $callback ): array {
		global $wpdb;

		if ( self::$schema_lock_held ) {
			return array(
				'acquired' => true,
				'result'   => $callback(),
			);
		}
		if ( null !== self::$schema_lock_name ) {
			self::report_internal_error( 'schema_lock_acquire', 'release_pending' );
			return array(
				'acquired' => false,
				'result'   => null,
			);
		}

		try {
			Db::clear_error();
			// MySQL advisory-lock names are server-wide rather than database-local.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The selected database is connection state and must scope this server-wide mutex.
			$database = $wpdb->get_var( 'SELECT DATABASE()' );
			if ( Db::has_error() || ! is_string( $database ) || '' === trim( $database ) ) {
				throw new \RuntimeException( 'The active database identity is unavailable.' );
			}
			$context   = $database . "\0" . (string) $wpdb->prefix . "\0" . (string) get_current_blog_id();
			$lock_name = 'clm_schema_' . substr( hash( 'sha256', $context ), 0, 43 );
			Db::clear_error();
			$acquired = $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, self::SCHEMA_LOCK_TIMEOUT_SECONDS )
			);
		} catch ( \Throwable ) {
			self::report_internal_error( 'schema_lock_acquire', 'database_error' );
			return array(
				'acquired' => false,
				'result'   => null,
			);
		}
		if ( Db::has_error() || '1' !== (string) $acquired ) {
			self::report_internal_error( 'schema_lock_acquire', 'unavailable' );
			return array(
				'acquired' => false,
				'result'   => null,
			);
		}

		self::$schema_lock_held = true;
		self::$schema_lock_name = $lock_name;
		register_shutdown_function(
			static function () use ( $lock_name ): void {
				// PHP finally blocks do not run after wp_die()/exit. Release before a
				// persistent database connection could be returned to its pool.
				self::release_schema_lock( $lock_name );
			}
		);
		try {
			return array(
				'acquired' => true,
				'result'   => $callback(),
			);
		} finally {
			self::release_schema_lock( $lock_name );
		}
	}

	/**
	 * Release the active schema mutex once during normal or shutdown cleanup.
	 *
	 * @param string $lock_name Site-specific advisory lock name.
	 */
	private static function release_schema_lock( string $lock_name ): void {
		global $wpdb;

		if ( $lock_name !== self::$schema_lock_name ) {
			return;
		}
		self::$schema_lock_held = false;
		try {
			Db::clear_error();
			$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			if ( ! Db::has_error() && '1' === (string) $released ) {
				self::$schema_lock_name = null;
				return;
			}
			self::report_internal_error( 'schema_lock_release', 'release_failed' );
		} catch ( \Throwable ) {
			self::report_internal_error( 'schema_lock_release', 'database_error' );
		}
	}

	/**
	 * Emit a fixed internal lifecycle code without allowing listeners to alter it.
	 *
	 * @param string $category Fixed internal category.
	 * @param string $code     Fixed internal failure code.
	 */
	private static function report_internal_error( string $category, string $code ): void {
		try {
			do_action( 'clm_overseer_internal_error', $category, $code );
		} catch ( \Throwable ) {
			return;
		}
	}

	/** Verify the runtime and cryptographic requirements for activation. */
	private static function assert_requirements(): void {
		global $wp_version;

		if ( is_multisite() ) {
			wp_die( esc_html__( 'Congregation Assistant supports dedicated single-site WordPress installations only; multisite activation is disabled.', 'clm-overseer-suite' ) );
		}

		if ( version_compare( PHP_VERSION, '8.2.0', '<' ) ) {
			wp_die( esc_html__( 'Congregation Assistant requires PHP 8.2 or newer.', 'clm-overseer-suite' ) );
		}
		if ( ! isset( $wp_version ) || version_compare( (string) $wp_version, '6.9', '<' ) ) {
			wp_die( esc_html__( 'Congregation Assistant requires WordPress 6.9 or newer.', 'clm-overseer-suite' ) );
		}
		if ( ! extension_loaded( 'openssl' ) ) {
			wp_die( esc_html__( 'Congregation Assistant requires the PHP OpenSSL extension.', 'clm-overseer-suite' ) );
		}
		if (
			! extension_loaded( 'fileinfo' )
			|| ! extension_loaded( 'iconv' )
			|| ! function_exists( 'iconv' )
			|| ! extension_loaded( 'zip' )
			|| ! class_exists( \ZipArchive::class )
		) {
			wp_die( esc_html__( 'Congregation Assistant requires the PHP Fileinfo, Iconv, and Zip extensions.', 'clm-overseer-suite' ) );
		}
		if (
			! extension_loaded( 'dom' )
			|| ! extension_loaded( 'json' )
			|| ! extension_loaded( 'simplexml' )
			|| ! class_exists( \DOMDocument::class )
			|| ! class_exists( \SimpleXMLElement::class )
		) {
			wp_die( esc_html__( 'Congregation Assistant requires the PHP DOM, JSON, and SimpleXML extensions.', 'clm-overseer-suite' ) );
		}
		try {
			$data_key  = Crypto::configured_key( 'CLM_DATA_KEY' );
			$token_key = Crypto::configured_key( 'CLM_TOKEN_KEY' );
		} catch ( \Throwable $error ) {
			wp_die( esc_html__( 'Define two different random 32-byte CLM_DATA_KEY and CLM_TOKEN_KEY values before activation.', 'clm-overseer-suite' ) );
		}
		if ( hash_equals( $data_key, $token_key ) ) {
			wp_die( esc_html__( 'Define two different random 32-byte CLM_DATA_KEY and CLM_TOKEN_KEY values before activation.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Create site identity only during an explicit install/upgrade lifecycle.
	 * Crypto never regenerates a missing value because doing so would orphan all
	 * existing envelopes in the same way as replacing CLM_DATA_KEY.
	 */
	private static function ensure_site_uuid(): void {
		$value = get_option( self::SITE_UUID_OPTION, null );
		if ( null === $value ) {
			if ( add_option( self::SITE_UUID_OPTION, wp_generate_uuid4(), '', false ) ) {
				return;
			}
			// Another request may have installed the option concurrently.
			$value = get_option( self::SITE_UUID_OPTION, null );
		}
		if ( ! is_string( $value ) || ! wp_is_uuid( $value ) ) {
			wp_die( esc_html__( 'The Congregation Assistant site UUID is invalid; restore it from backup before continuing.', 'clm-overseer-suite' ) );
		}
	}

	/** Never generate a replacement identity for an existing installation. */
	private static function assert_site_uuid(): void {
		$value = get_option( self::SITE_UUID_OPTION, null );
		if ( ! is_string( $value ) || ! wp_is_uuid( $value ) ) {
			wp_die( esc_html__( 'The Congregation Assistant site UUID is missing or invalid; restore it from backup before upgrading.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Treat orphaned CLM tables as an existing encrypted installation. This
	 * prevents a deleted version/UUID option from causing a new site identity to
	 * be generated over data that can only authenticate with the original UUID.
	 */
	private static function existing_schema_detected(): bool {
		global $wpdb;

		foreach ( array_unique( self::tables() ) as $table ) {
			$found = $wpdb->get_var(
				$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
			);
			if ( is_string( $found ) && hash_equals( $table, $found ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse to guess between ambiguous legacy account links.
	 *
	 * Schema 1.0.27 makes participant_id unique. Existing installations must
	 * already satisfy that invariant before dbDelta adds the database constraint;
	 * choosing one duplicate by name, date, or row order would silently attach a
	 * login to the wrong congregation identity.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed.
	 */
	private static function assert_user_link_uniqueness( string $installed, bool $fresh_install ): void {
		global $wpdb;
		if ( $fresh_install || version_compare( $installed, '1.0.27', '>=' ) ) {
			return;
		}

		$table = self::table( 'user_links' );
		Db::clear_error();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( Db::has_error() ) {
			wp_die( esc_html__( 'Existing account links could not be checked safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( ! is_string( $found ) || ! hash_equals( $table, $found ) ) {
			return;
		}

		Db::clear_error();
		$duplicate = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT participant_id FROM %i
				 WHERE participant_id IS NOT NULL
				 GROUP BY participant_id
				 HAVING COUNT(*) > 1
				 LIMIT 1',
				$table
			)
		);
		if ( Db::has_error() ) {
			wp_die( esc_html__( 'Existing account links could not be checked safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( null !== $duplicate ) {
			wp_die( esc_html__( 'Existing account links are ambiguous. Unlink duplicate participant mappings before retrying the Congregation Assistant upgrade.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Refuse to guess which legacy group boundary represents the congregation.
	 *
	 * Schema 1.0.30 makes the boundary congregation-wide and adds a unique scope
	 * key. The uniqueness preflight must run before dbDelta attempts to create
	 * that index so an ambiguous installation remains untouched and retryable.
	 *
	 * A site that used the 1.0.29 model as designed -- one boundary per service
	 * group -- is ambiguous here, and the operator needs the boundary screens to
	 * reconcile it. Report the refusal instead of stopping the request so
	 * WordPress stays reachable and the deferred notice can explain the situation.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed.
	 *
	 * @return bool Whether exactly one legacy boundary was found.
	 */
	private static function assert_global_boundary_uniqueness( string $installed, bool $fresh_install ): bool {
		global $wpdb;
		if ( $fresh_install || version_compare( $installed, '1.0.30', '>=' ) ) {
			return true;
		}

		$table = self::table( 'congregation_boundaries' );
		Db::clear_error();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( Db::has_error() ) {
			return false;
		}
		if ( ! is_string( $found ) || ! hash_equals( $table, $found ) ) {
			return true;
		}

		Db::clear_error();
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		if ( Db::has_error() || ! is_numeric( $count ) || (int) $count < 0 ) {
			return false;
		}
		return (int) $count <= 1;
	}

	/**
	 * Decode a retained legacy congregation-boundary coordinate list.
	 *
	 * Blank legacy columns represent an empty list. Any populated recovery copy
	 * must be a JSON list; accepting an object here could silently change the
	 * geometry before the cleartext column is discarded.
	 *
	 * @param mixed $raw Legacy cleartext column value.
	 * @return list<mixed> Decoded coordinate values.
	 * @throws \RuntimeException When the recovery copy is malformed or not a list.
	 */
	private static function legacy_boundary_coordinate_list( mixed $raw ): array {
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			return array();
		}
		try {
			$list_shape = json_decode( (string) $raw, false, 64, JSON_THROW_ON_ERROR );
			$value      = json_decode( (string) $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence exception is never rendered directly and retains its parse cause for diagnostics.
			throw new \RuntimeException( 'The existing congregation boundary cleartext geometry is malformed.', 0, $error );
		}
		if ( ! is_array( $list_shape ) || ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new \RuntimeException( 'The existing congregation boundary cleartext geometry is not a JSON list.' );
		}
		return $value;
	}

	/**
	 * Remove legacy service-group ownership from the one congregation boundary.
	 *
	 * The encrypted geometry was authenticated with the old group identifier, so
	 * migration decrypts that exact envelope and re-encrypts it with global AAD in
	 * the same transaction that clears group_id. A partially completed retry can
	 * authenticate the already-global envelope before attempting the legacy AAD.
	 *
	 * The stored row is its own completion marker, because the schema version is
	 * only written once every later upgrade step has also succeeded. Without that
	 * check a deferred upgrade would re-encrypt the geometry and append an audit
	 * row on every request until the deferral clears.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed.
	 *
	 * @return bool Whether the boundary is congregation-wide and audited.
	 */
	private static function migrate_global_congregation_boundary( string $installed, bool $fresh_install ): bool {
		global $wpdb;
		if ( $fresh_install || version_compare( $installed, '1.0.30', '>=' ) ) {
			return true;
		}

		$table = self::table( 'congregation_boundaries' );
		try {
			Db::transaction(
				static function () use ( $wpdb, $table ): void {
					Db::clear_error();
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT id,group_id,scope_key,geometry_encrypted,coordinates FROM %i ORDER BY id LIMIT 2 FOR UPDATE',
							$table
						),
						ARRAY_A
					);
					if ( Db::has_error() || ! is_array( $rows ) ) {
						throw new \RuntimeException( 'The existing congregation boundary could not be locked.' );
					}
					if ( count( $rows ) > 1 ) {
						throw new \RuntimeException( 'More than one legacy congregation boundary exists.' );
					}
					if ( array() === $rows ) {
						return;
					}

					$row          = $rows[0];
					$id           = (string) ( $row['id'] ?? '' );
					$legacy_group = filter_var( $row['group_id'] ?? null, FILTER_VALIDATE_INT );
					if ( '' === $id || strlen( $id ) > 64 || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) {
						throw new \RuntimeException( 'The existing congregation boundary identifier is invalid.' );
					}
					if (
						null === $row['group_id']
						&& 'congregation' === (string) ( $row['scope_key'] ?? '' )
						&& null === $row['coordinates']
					) {
						return;
					}

					$envelope = (string) ( $row['geometry_encrypted'] ?? '' );
					if ( '' !== $envelope ) {
						try {
							$plain = Crypto::decrypt( $envelope, 'territory.geometry', $id, null );
						} catch ( \Throwable $global_error ) {
							if ( ! is_int( $legacy_group ) || $legacy_group <= 0 ) {
								throw $global_error;
							}
							$plain = Crypto::decrypt( $envelope, 'territory.geometry', $id, $legacy_group );
						}
						$geometry = json_decode( $plain, true, 64, JSON_THROW_ON_ERROR );
					} else {
						$coordinates = self::legacy_boundary_coordinate_list( $row['coordinates'] ?? null );
						$geometry    = array( 'coordinates' => $coordinates );
					}
					if ( ! is_array( $geometry ) || ! is_array( $geometry['coordinates'] ?? null ) ) {
						throw new \RuntimeException( 'The existing congregation boundary geometry is invalid.' );
					}

					$encoded = wp_json_encode( $geometry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
					if ( ! is_string( $encoded ) ) {
						throw new \RuntimeException( 'The congregation boundary geometry could not be encoded.' );
					}
					$global_envelope = Crypto::encrypt( $encoded, 'territory.geometry', $id, null );
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'group_id'           => null,
								'scope_key'          => 'congregation',
								'geometry_encrypted' => $global_envelope,
								'coordinates'        => null,
								'key_id'             => Crypto::key_id(),
							),
							array( 'id' => $id )
						),
						'The congregation boundary could not be migrated.'
					);

					Db::clear_error();
					$stored = $wpdb->get_row(
						$wpdb->prepare( 'SELECT group_id,scope_key,geometry_encrypted,coordinates FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', $table, $id ),
						ARRAY_A
					);
					if ( Db::has_error() || ! is_array( $stored )
						|| null !== $stored['group_id']
						|| 'congregation' !== (string) $stored['scope_key']
						|| null !== $stored['coordinates']
					) {
						throw new \RuntimeException( 'The congregation boundary migration could not be verified.' );
					}
					$verified = json_decode(
						Crypto::decrypt( (string) $stored['geometry_encrypted'], 'territory.geometry', $id, null ),
						true,
						64,
						JSON_THROW_ON_ERROR
					);
					if ( $geometry !== $verified ) {
						throw new \RuntimeException( 'The migrated congregation boundary geometry changed unexpectedly.' );
					}
					// Audited inside the transaction so a failed audit rolls the
					// re-encryption back instead of stranding an unrecorded rewrite.
					if ( false === Audit::log( 'territory.boundary.global_scope_migrate', 'congregation_boundary', $id, null, 'success' ) ) {
						throw new \RuntimeException( 'The congregation boundary migration could not be audited.' );
					}
				}
			);
		} catch ( \Throwable $error ) {
			return false;
		}

		return true;
	}

	/**
	 * Reclassify the exact six-minute ministry shape imported by older releases.
	 *
	 * Existing assignments remain attached to the same part and participant. The
	 * new eligibility policy applies when a future assignment is made or changed.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function migrate_what_would_you_say_parts( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.42', '>=' ) ) {
			return true;
		}

		$table = self::table( 'meeting_parts' );
		try {
			Access::with_provisioning_lock(
				static function () use ( $wpdb, $table ): void {
					Db::transaction(
						static function () use ( $wpdb, $table ): void {
							Db::clear_error();
							$updated = $wpdb->query(
								$wpdb->prepare(
									'UPDATE %i SET title = %s, part_type = %s, requires_assistant = 0,'
									. ' min_rating = CASE WHEN min_rating = 4 THEN 1 ELSE min_rating END,'
									. ' row_version = row_version + 1, updated_at = %s'
									. ' WHERE section = %s AND part_type = %s AND duration = 6'
									. ' AND requires_assistant = 0 AND is_placeholder = 0'
									. ' AND LOWER(TRIM(title)) IN (%s,%s)',
									$table,
									'What Would You Say?',
									'whatWouldYouSay',
									current_time( 'mysql', true ),
									'ministry',
									'talk',
									'what would you say?',
									'what would you say'
								)
							);
							if ( false === $updated || Db::has_error() ) {
								throw new \RuntimeException( 'Existing What Would You Say? parts could not be reclassified.' );
							}

							Db::clear_error();
							$remaining = $wpdb->get_var(
								$wpdb->prepare(
									'SELECT COUNT(*) FROM %i WHERE section = %s AND part_type = %s AND duration = 6'
									. ' AND requires_assistant = 0 AND is_placeholder = 0'
									. ' AND LOWER(TRIM(title)) IN (%s,%s)',
									$table,
									'ministry',
									'talk',
									'what would you say?',
									'what would you say'
								)
							);
							if ( Db::has_error() || ! is_numeric( $remaining ) || 0 !== (int) $remaining ) {
								throw new \RuntimeException( 'The What Would You Say? migration could not be verified.' );
							}
						}
					);
				}
			);
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Give meeting and support assignments immutable historical group ownership.
	 *
	 * Before schema 1.0.41 those domains inferred ownership from the participant's
	 * current group. Group Builder deliberately permits current membership to move,
	 * so both live assignments and saved revision details must first capture the
	 * group that effectively owned them at upgrade time. Pre-1.0.41 authorization
	 * resolved both live and saved assignment ownership through the participant's
	 * current group, so freezing that same value preserves the established access
	 * boundary. A missing participant, mismatched owner, or missing group fails
	 * closed rather than inventing historical ownership.
	 *
	 * The nullable declaration lets dbDelta add the columns without coercing legacy
	 * rows to group 0. Application writes require a positive group, and this upgrade
	 * verifies that no legacy row remains unowned before advancing the marker.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function migrate_assignment_group_ownership( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.41', '>=' ) ) {
			return true;
		}

		$participants = self::table( 'participants' );
		$groups       = self::table( 'groups' );
		$tables       = array(
			self::table( 'assignments' ),
			self::table( 'schedule_revision_assignments' ),
			self::table( 'support_assignments' ),
			self::table( 'support_revision_assignments' ),
		);
		try {
			Db::transaction(
				static function () use ( $wpdb, $participants, $groups, $tables ): void {
					foreach ( $tables as $table ) {
						Db::clear_error();
						$updated = $wpdb->query(
							$wpdb->prepare(
								'UPDATE %i owned INNER JOIN %i p ON BINARY p.id = BINARY owned.participant_id'
								. ' SET owned.group_id = p.group_id'
								. ' WHERE owned.group_id IS NULL AND p.group_id IS NOT NULL AND p.group_id > 0',
								$table,
								$participants
							)
						);
						if ( false === $updated || Db::has_error() ) {
							throw new \RuntimeException( 'Historical assignment ownership could not be backfilled.' );
						}

						Db::clear_error();
						$invalid = $wpdb->get_var(
							$wpdb->prepare(
								'SELECT COUNT(*) FROM %i owned'
								. ' LEFT JOIN %i p ON BINARY p.id = BINARY owned.participant_id'
								. ' LEFT JOIN %i g ON g.id = owned.group_id'
								. ' WHERE p.id IS NULL OR p.group_id IS NULL OR p.group_id < 1'
								. ' OR owned.group_id IS NULL OR owned.group_id < 1 OR g.id IS NULL'
								. ' OR owned.group_id <> p.group_id',
								$table,
								$participants,
								$groups
							)
						);
						if ( Db::has_error() || ! is_numeric( $invalid ) || 0 !== (int) $invalid ) {
							throw new \RuntimeException( 'Historical assignment ownership remains incomplete.' );
						}
					}
				}
			);
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Backfill and verify durable territory allocation metadata.
	 *
	 * Legacy group_id values identify the static geometry/security owner, not the
	 * territory's current allocation. Some historical installations populated
	 * that column with one hardcoded group, so inferring a service-group target
	 * from it would silently misassign territory cards. Reset every existing row
	 * to the neutral allocation defaults while leaving group_id byte-for-byte
	 * untouched, then recover responsibility only from an explicit open dated
	 * assignment. Completed history never influences the current allocation.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function migrate_territory_allocations( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.34', '>=' ) ) {
			return true;
		}

		$table       = self::table( 'territories' );
		$assignments = self::table( 'territory_assignments' );
		$groups      = self::table( 'groups' );
		try {
			Db::transaction(
				static function () use ( $wpdb, $table, $assignments, $groups ): void {
					Db::clear_error();
					$invalid_open = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COUNT(*) FROM %i a LEFT JOIN %i t ON t.id = a.territory_id'
							. ' LEFT JOIN %i g ON g.id = a.group_id'
							. ' WHERE a.date_completed IS NULL AND ('
							. 't.id IS NULL OR a.assignee_type NOT IN (%s,%s,%s)'
							. ' OR a.group_id IS NULL OR a.group_id < 1'
							. ' OR g.id IS NULL OR g.active <> 1'
							. ' OR g.deleted_at IS NOT NULL OR g.setup_placeholder <> 0'
							. ' OR EXISTS (SELECT 1 FROM %i peer WHERE peer.territory_id = a.territory_id'
							. ' AND peer.date_completed IS NULL AND peer.id <> a.id))',
							$assignments,
							$table,
							$groups,
							'group',
							'overseer',
							'circuit_overseer',
							$assignments
						)
					);
					if ( Db::has_error() || ! is_numeric( $invalid_open ) || 0 !== (int) $invalid_open ) {
						throw new \RuntimeException( 'Open territory assignments cannot be migrated safely.' );
					}

					Db::clear_error();
					$reset = $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET allocation_type = %s, allocation_group_id = NULL, allocation_purpose = %s',
							$table,
							'unassigned',
							'field_service'
						)
					);
					if ( false === $reset || Db::has_error() ) {
						throw new \RuntimeException( 'Territory allocation defaults could not be migrated.' );
					}

					Db::clear_error();
					$service_groups = $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i t INNER JOIN %i a ON a.territory_id = t.id'
							. ' INNER JOIN %i g ON g.id = a.group_id AND g.active = 1'
							. ' AND g.deleted_at IS NULL AND g.setup_placeholder = 0'
							. ' SET t.allocation_type = %s, t.allocation_group_id = a.group_id'
							. ' WHERE a.date_completed IS NULL AND a.assignee_type IN (%s,%s)',
							$table,
							$assignments,
							$groups,
							'service_group',
							'group',
							'overseer'
						)
					);
					if ( false === $service_groups || Db::has_error() ) {
						throw new \RuntimeException( 'Open service-group assignments could not be migrated.' );
					}

					Db::clear_error();
					$circuit_overseers = $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i t INNER JOIN %i a ON a.territory_id = t.id'
							. ' SET t.allocation_type = %s, t.allocation_group_id = NULL'
							. ' WHERE a.date_completed IS NULL AND a.assignee_type = %s',
							$table,
							$assignments,
							'circuit_overseer',
							'circuit_overseer'
						)
					);
					if ( false === $circuit_overseers || Db::has_error() ) {
						throw new \RuntimeException( 'Open circuit-overseer assignments could not be migrated.' );
					}

					Db::clear_error();
					$invalid = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COUNT(*) FROM %i t LEFT JOIN %i a'
							. ' ON a.territory_id = t.id AND a.date_completed IS NULL'
							. ' LEFT JOIN %i g ON g.id = a.group_id'
							. ' WHERE t.allocation_type NOT IN (%s,%s,%s,%s)'
							. ' OR t.allocation_purpose <> %s'
							. ' OR (a.id IS NOT NULL AND (g.id IS NULL OR g.active <> 1'
							. ' OR g.deleted_at IS NOT NULL OR g.setup_placeholder <> 0))'
							. ' OR (t.allocation_type = %s AND (t.allocation_group_id IS NULL OR t.allocation_group_id < 1'
							. ' OR g.id IS NULL OR g.active <> 1 OR g.deleted_at IS NOT NULL OR g.setup_placeholder <> 0))'
							. ' OR (t.allocation_type <> %s AND t.allocation_group_id IS NOT NULL)'
							. ' OR (a.id IS NULL AND t.allocation_type <> %s)'
							. ' OR (a.assignee_type IN (%s,%s) AND (t.allocation_type <> %s'
							. ' OR t.allocation_group_id IS NULL OR t.allocation_group_id <> a.group_id))'
							. ' OR (a.assignee_type = %s AND (t.allocation_type <> %s OR t.allocation_group_id IS NOT NULL))',
							$table,
							$assignments,
							$groups,
							'unassigned',
							'service_group',
							'midweek_group',
							'circuit_overseer',
							'field_service',
							'service_group',
							'service_group',
							'unassigned',
							'group',
							'overseer',
							'service_group',
							'circuit_overseer',
							'circuit_overseer'
						)
					);
					if ( Db::has_error() || ! is_numeric( $invalid ) || 0 !== (int) $invalid ) {
						throw new \RuntimeException( 'Territory allocations could not be verified after migration.' );
					}
				}
			);
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Create a durable current work cycle for every existing allocated territory.
	 *
	 * Allocation dates were added after allocation responsibility, so a legacy
	 * allocated row may legitimately have no assigned date. Preserve that unknown
	 * value instead of inventing history. New allocations continue to require an
	 * assigned date in the domain service.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function migrate_territory_allocation_cycles( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.38', '>=' ) ) {
			return true;
		}

		$territories = self::table( 'territories' );
		$cycles      = self::table( 'territory_allocation_cycles' );
		try {
			Db::transaction(
				static function () use ( $wpdb, $territories, $cycles ): void {
					Db::clear_error();
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT id,allocation_type,allocation_group_id,allocation_purpose,'
							. 'allocation_assigned_date,allocation_estimated_completion_date'
							. ' FROM %i WHERE allocation_type <> %s AND status = %s AND is_exception = 0'
							. ' ORDER BY id LIMIT 5001 FOR UPDATE',
							$territories,
							'unassigned',
							'active'
						),
						ARRAY_A
					);
					if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 5000 ) {
						throw new \RuntimeException( 'Territory allocation cycles cannot be backfilled safely.' );
					}

					foreach ( $rows as $row ) {
						$territory_id = is_string( $row['id'] ?? null ) ? (string) $row['id'] : '';
						$type         = (string) ( $row['allocation_type'] ?? '' );
						$purpose      = (string) ( $row['allocation_purpose'] ?? '' );
						$group_id     = null;
						if ( null !== ( $row['allocation_group_id'] ?? null ) ) {
							$validated_group = filter_var( $row['allocation_group_id'], FILTER_VALIDATE_INT );
							$group_id        = is_int( $validated_group ) && $validated_group > 0 ? $validated_group : null;
						}
						if (
							1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $territory_id )
							|| ! in_array( $type, array( 'service_group', 'midweek_group', 'circuit_overseer' ), true )
							|| ! in_array( $purpose, array( 'field_service', 'convention_campaign', 'memorial_campaign' ), true )
							|| ( 'service_group' === $type ) !== ( null !== $group_id )
						) {
							throw new \RuntimeException( 'A territory allocation is invalid and cannot be backfilled.' );
						}

						$assigned_date = self::stored_upgrade_date( $row['allocation_assigned_date'] ?? null );
						$estimated     = self::stored_upgrade_date( $row['allocation_estimated_completion_date'] ?? null );
						if ( null !== $estimated && ( null === $assigned_date || $estimated < $assigned_date ) ) {
							throw new \RuntimeException( 'A territory allocation schedule is invalid and cannot be backfilled.' );
						}

						Db::clear_error();
						$existing = $wpdb->get_row(
							$wpdb->prepare( 'SELECT * FROM %i WHERE territory_id = %s AND current_slot = 1 LIMIT 1 FOR UPDATE', $cycles, $territory_id ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'A territory allocation cycle could not be inspected.' );
						}
						if ( is_array( $existing ) ) {
							if (
								(string) ( $existing['allocation_type'] ?? '' ) !== $type
								|| (string) ( $existing['allocation_purpose'] ?? '' ) !== $purpose
								|| ( null === ( $existing['group_id'] ?? null ) ? null : (int) $existing['group_id'] ) !== $group_id
								|| self::stored_upgrade_date( $existing['assigned_date'] ?? null ) !== $assigned_date
								|| self::stored_upgrade_date( $existing['estimated_completion_date'] ?? null ) !== $estimated
							) {
								throw new \RuntimeException( 'An existing territory allocation cycle conflicts with its territory.' );
							}
							continue;
						}

						$cycle_id = wp_generate_uuid4();
						$now      = current_time( 'mysql', true );
						$user_id  = get_current_user_id();
						Db::assert_write(
							$wpdb->insert(
								$cycles,
								array(
									'id'                 => $cycle_id,
									'territory_id'       => $territory_id,
									'group_id'           => $group_id,
									'allocation_type'    => $type,
									'allocation_purpose' => $purpose,
									'assigned_date'      => $assigned_date,
									'estimated_completion_date' => $estimated,
									'status'             => 'in_progress',
									'date_completed'     => null,
									'current_slot'       => 1,
									'source_revision'    => null,
									'progress_payload_encrypted' => null,
									'road_count'         => 0,
									'worked_road_count'  => 0,
									'partial_road_count' => 0,
									'row_version'        => 1,
									'key_id'             => null,
									'created_by'         => $user_id > 0 ? $user_id : null,
									'updated_by'         => $user_id > 0 ? $user_id : null,
									'completed_by'       => null,
									'created_at'         => $now,
									'updated_at'         => $now,
								)
							)
						);
						if ( false === Audit::log( 'territory.allocation_cycle.migrate', 'territory_allocation_cycle', $cycle_id, $group_id, 'success' ) ) {
							throw new \RuntimeException( 'A migrated territory allocation cycle could not be audited.' );
						}
					}
				}
			);
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Normalize one nullable date while upgrading persisted allocation state.
	 *
	 * @param mixed $value Persisted date value.
	 * @throws \RuntimeException When a non-null date is not exact ISO format.
	 */
	private static function stored_upgrade_date( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d' ) !== (string) $value ) {
			throw new \RuntimeException( 'A stored allocation date is invalid.' );
		}
		return (string) $value;
	}

	/** Create, migrate, and verify all plugin-owned database tables. */
	private static function install_schema(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$tables = self::tables();
		$sql    = self::schema_statements();

		// dbDelta is a migration helper, not a proof that every statement
		// succeeded. Clear a stale error before it runs, reject a malformed return,
		// and then compare the live database with the complete declaration.
		$wpdb->last_error = '';
		$db_delta_result  = dbDelta( $sql );
		if ( ! is_array( $db_delta_result ) || '' !== trim( (string) $wpdb->last_error ) ) {
			wp_die( esc_html__( 'The Congregation Assistant database migration did not complete; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		self::ensure_global_boundary_scope_column();
		self::ensure_territory_map_card_scope_column();
		self::ensure_transactional_tables( $tables );
		self::ensure_exact_identifier_columns( $tables );
		self::ensure_exact_support_role_column( $tables );
		self::ensure_schema_manifest( $sql );
	}

	/**
	 * Build the single reviewed schema declaration.
	 *
	 * Separated from install_schema() so the same trusted statements can drive a
	 * read-only comparison against the live database without running dbDelta.
	 *
	 * @return string[] Complete CREATE TABLE declarations.
	 */
	private static function schema_statements(): array {
		global $wpdb;

		$tables  = self::tables();
		$collate = trim( $wpdb->get_charset_collate() . ' ENGINE=InnoDB' );
		$sql     = array();

		$sql[] = "CREATE TABLE {$tables['user_links']} (
			id varchar(64) NOT NULL,
			wp_user_id bigint(20) unsigned NOT NULL,
			participant_id varchar(64) NULL,
			legacy_email varchar(190) NULL,
			legacy_name varchar(190) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_wp_user (wp_user_id),
			UNIQUE KEY uniq_participant (participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['groups']} (
			id smallint(5) unsigned NOT NULL AUTO_INCREMENT,
			public_id varchar(64) NOT NULL,
			label varchar(120) NOT NULL,
			primary_participant_id varchar(64) NULL,
			assistant_participant_id varchar(64) NULL,
			merged_into_group_id smallint(5) unsigned NULL,
			merged_at datetime NULL,
			merged_by bigint(20) unsigned NULL,
			setup_placeholder tinyint(1) unsigned NOT NULL DEFAULT 0,
			display_order int(10) unsigned NOT NULL DEFAULT 0,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			deleted_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_public_id (public_id),
			KEY primary_participant_id (primary_participant_id),
			KEY assistant_participant_id (assistant_participant_id),
			KEY merged_into_group_id (merged_into_group_id),
			KEY display_order (display_order,id),
			KEY active (active)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['group_builder_plans']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			public_id varchar(64) NOT NULL,
			status varchar(16) NOT NULL,
			payload_encrypted longtext NOT NULL,
			key_id varchar(64) NOT NULL,
			version int(10) unsigned NOT NULL DEFAULT 1,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_public_id (public_id),
			UNIQUE KEY uniq_status (status)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['overseer_groups']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			group_id smallint(5) unsigned NOT NULL,
			assigned_at datetime NULL,
			revoked_at datetime NULL,
			assigned_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_user_group (user_id,group_id),
			KEY active_scope (user_id,revoked_at),
			KEY group_scope (group_id,revoked_at),
			KEY assigned_by (assigned_by)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['participants']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			first_name varchar(100) NOT NULL,
			last_name varchar(100) NOT NULL,
			gender char(1) NOT NULL,
			rating tinyint(3) unsigned NOT NULL DEFAULT 1,
			is_approved_prayer tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_chairman tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_sunday_chairman tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_treasures tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_gems tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_reader tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_watchtower_reader tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_bible_reading tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_conversation tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_follow_up tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_what_would_you_say tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_counselor tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_talk tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_explaining_beliefs tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_making_disciples tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_local_needs tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_cbs tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_hall_attendant tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_parking_attendant tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_sound_control tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_platform tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_roving_mic tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_public_witnessing tinyint(1) unsigned NOT NULL DEFAULT 0,
			last_assigned_date datetime NULL,
			notes text NULL,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			is_excluded_from_meeting_parts tinyint(1) unsigned NOT NULL DEFAULT 0,
			recommendation_percentage smallint(5) unsigned NOT NULL DEFAULT 100,
			is_elder tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_ministerial_servant tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_approved_public_speaker tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_baptized tinyint(1) unsigned NOT NULL DEFAULT 1,
			pioneer_status varchar(32) NOT NULL DEFAULT 'none',
			is_continuous_auxiliary tinyint(1) unsigned NOT NULL DEFAULT 0,
			continuous_auxiliary_since mediumint(8) unsigned NULL,
			is_cleaning_coordinator tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_territory_servant tinyint(1) unsigned NOT NULL DEFAULT 0,
			join_date date NULL,
			leave_date date NULL,
			away_periods longtext NULL,
			private_payload_encrypted longtext NULL,
			private_payload_key_id varchar(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY group_active (group_id,active),
			KEY person_name (last_name,first_name),
			KEY last_assigned_date (last_assigned_date)
		) $collate;";

		// credit_hours (schema 1.0.86) is never part of hours, and NULL means
		// none: also for every report from before the column.
		$sql[] = "CREATE TABLE {$tables['field_service_reports']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			ministry tinyint(1) unsigned NOT NULL DEFAULT 0,
			bible_studies smallint(5) unsigned NOT NULL DEFAULT 0,
			hours decimal(8,2) NULL,
			credit_hours decimal(8,2) NULL,
			pioneer_aux tinyint(1) unsigned NOT NULL DEFAULT 0,
			remarks text NULL,
			private_payload_encrypted longtext NULL,
			private_payload_key_id varchar(64) NULL,
			submitted_by_participant_id varchar(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_participant_period (participant_id,month,year),
			KEY report_period (year,month),
			KEY group_period (group_id,year,month),
			KEY submitted_by (submitted_by_participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['emergency_families']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			name varchar(190) NOT NULL,
			display_code varchar(64) NULL,
			notes text NULL,
			private_payload_encrypted longtext NULL,
			private_payload_key_id varchar(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY family_name (name)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['emergency_family_members']} (
			id varchar(64) NOT NULL,
			family_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			relationship varchar(100) NULL,
			is_primary_contact tinyint(1) unsigned NOT NULL DEFAULT 0,
			can_report_for_family tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_participant (participant_id),
			KEY family_id (family_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['emergency_invites']} (
			id varchar(64) NOT NULL,
			family_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			token_hash char(64) NOT NULL,
			token_hint varchar(12) NULL,
			label varchar(190) NULL,
			expires_at datetime NULL,
			disabled tinyint(1) unsigned NOT NULL DEFAULT 0,
			revoked_at datetime NULL,
			max_uses smallint(5) unsigned NOT NULL DEFAULT 1,
			use_count smallint(5) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			last_used_at datetime NULL,
			last_ip_hash char(64) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_token_hash (token_hash),
			KEY family_status (family_id,disabled),
			KEY group_status (group_id,disabled),
			KEY expires_at (expires_at),
			KEY retention_time (updated_at,id),
			KEY consumed_retention (last_used_at,id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['emergency_records']} (
			id varchar(64) NOT NULL,
			family_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			encrypted_payload longtext NOT NULL,
			encryption_version smallint(5) unsigned NOT NULL DEFAULT 1,
			key_id varchar(64) NULL,
			source varchar(32) NOT NULL DEFAULT 'overseer_entry',
			cloud_submission_id varchar(120) NULL,
			consent_version varchar(80) NULL,
			consent_hash char(64) NULL,
			consented_at datetime NULL,
			submitted_at datetime NULL,
			deletion_requested_at datetime NULL,
			deleted_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_family (family_id),
			UNIQUE KEY uniq_cloud_submission (cloud_submission_id),
			KEY group_deleted (group_id,deleted_at),
			KEY key_id (key_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['emergency_deletion_requests']} (
			id varchar(64) NOT NULL,
			family_id varchar(64) NULL,
			record_id varchar(64) NULL,
			group_id smallint(5) unsigned NULL,
			encrypted_payload longtext NOT NULL,
			key_id varchar(64) NULL,
			source varchar(32) NOT NULL DEFAULT 'public_form',
			cloud_request_id varchar(120) NULL,
			status varchar(32) NOT NULL DEFAULT 'open',
			requested_at datetime NULL,
			created_at datetime NOT NULL,
			resolved_at datetime NULL,
			resolved_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_cloud_request (cloud_request_id),
			KEY family_status (family_id,status),
			KEY group_status (group_id,status),
			KEY record_id (record_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['support_assignments']} (
			id varchar(64) NOT NULL,
			meeting_week_id varchar(64) NOT NULL,
			role varchar(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			participant_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			assignment_source varchar(20) NOT NULL DEFAULT 'manual',
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_week_role (meeting_week_id,role),
			KEY participant_id (participant_id),
			KEY group_id (group_id),
			KEY meeting_week_id (meeting_week_id),
			KEY rotation_counts (role,participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['support_revisions']} (
			id varchar(64) NOT NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			action varchar(32) NOT NULL,
			format_version tinyint(3) unsigned NOT NULL DEFAULT 1,
			assignment_count smallint(5) unsigned NOT NULL DEFAULT 0,
			structure_hash char(64) NOT NULL,
			state_token char(64) NOT NULL,
			restored_from_revision_id varchar(64) NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY period_created (year,month,created_at),
			KEY period_state (year,month,state_token),
			KEY restored_from_revision_id (restored_from_revision_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['support_revision_assignments']} (
			id varchar(64) NOT NULL,
			revision_id varchar(64) NOT NULL,
			assignment_id varchar(64) NOT NULL,
			meeting_week_id varchar(64) NOT NULL,
			role varchar(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			participant_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			assignment_source varchar(20) NOT NULL DEFAULT 'manual',
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			assignment_created_by bigint(20) unsigned NULL,
			assignment_created_at datetime NOT NULL,
			assignment_updated_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_revision_slot (revision_id,meeting_week_id,role),
			KEY revision_id (revision_id),
			KEY assignment_id (assignment_id),
			KEY meeting_week_id (meeting_week_id),
			KEY participant_id (participant_id),
			KEY group_id (group_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['service_schedule_assignments']} (
			id varchar(64) NOT NULL,
			kind varchar(32) NOT NULL,
			slot_key varchar(64) NOT NULL,
			assignment_date date NOT NULL,
			group_id smallint(5) unsigned NOT NULL,
			participant_id varchar(64) NULL,
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_kind_slot (kind,slot_key),
			KEY assignment_date (assignment_date,kind),
			KEY group_date (group_id,assignment_date),
			KEY participant_id (participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['service_schedule_revisions']} (
			id varchar(64) NOT NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			action varchar(32) NOT NULL,
			format_version tinyint(3) unsigned NOT NULL DEFAULT 1,
			assignment_count smallint(5) unsigned NOT NULL DEFAULT 0,
			structure_hash char(64) NOT NULL,
			state_token char(64) NOT NULL,
			restored_from_revision_id varchar(64) NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY period_created (year,month,created_at),
			KEY period_state (year,month,state_token),
			KEY restored_from_revision_id (restored_from_revision_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['service_schedule_revision_assignments']} (
			id varchar(64) NOT NULL,
			revision_id varchar(64) NOT NULL,
			assignment_id varchar(64) NOT NULL,
			kind varchar(32) NOT NULL,
			slot_key varchar(64) NOT NULL,
			assignment_date date NOT NULL,
			group_id smallint(5) unsigned NOT NULL,
			participant_id varchar(64) NULL,
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			assignment_created_by bigint(20) unsigned NULL,
			assignment_updated_by bigint(20) unsigned NULL,
			assignment_created_at datetime NOT NULL,
			assignment_updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_revision_slot (revision_id,kind,slot_key),
			KEY revision_id (revision_id),
			KEY assignment_id (assignment_id),
			KEY group_date (group_id,assignment_date),
			KEY participant_id (participant_id)
		) $collate;";

		// Meetings for field service (schema 1.0.64). An arrangement is one
		// group's repeating meeting (ISO weekday 1-7, site-local HH:MM). Since
		// schema 1.0.68 it has a meeting_type (midweek, cart_witnessing or
		// afternoon_witnessing) and a repeat_kind: weekly (every such weekday,
		// month_week 0) or monthly (once a month on the month_week-th such
		// weekday, 1 first to 4 fourth, 5 last). The column is not called
		// "repeat", which MySQL reserves. Rows from before 1.0.68 read as
		// midweek and weekly through the column defaults. A dated row
		// is either a change to one date of an arrangement (arrangement_id set,
		// unique per date; status cancelled cancels that date) or a one-off
		// meeting (arrangement_id NULL). Each dated row holds its own complete
		// values; details_changed says it changes more than the status (a
		// repeating meeting's date that is only cancelled has 0 and follows its
		// meeting). A dated row's meeting_type is its own for a one-off and a
		// copy of its meeting's otherwise, kept equal to it from today on. Its
		// turn_moves_on (schema 1.0.93) is read only where groups take turns: 1
		// on a cancelled date moves the turn on to the next date, 0 means its
		// group misses the turn. The Zoom link and location notes are encrypted
		// bound to the row id with no group, so a group move never needs a
		// rewrap.
		$sql[] = "CREATE TABLE {$tables['field_service_meeting_arrangements']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NOT NULL,
			weekday tinyint(3) unsigned NOT NULL,
			meeting_type varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'midweek',
			repeat_kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'weekly',
			month_week tinyint(3) unsigned NOT NULL DEFAULT 0,
			start_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			location_label varchar(120) NOT NULL,
			details_encrypted longtext NULL,
			conductor_participant_id varchar(64) NULL,
			rotation_start_date date NULL,
			group_turns_start_date date NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY group_weekday (group_id,weekday),
			KEY conductor_participant_id (conductor_participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['field_service_meeting_occurrences']} (
			id varchar(64) NOT NULL,
			arrangement_id varchar(64) NULL,
			occurrence_date date NOT NULL,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'scheduled',
			turn_moves_on tinyint(1) unsigned NOT NULL DEFAULT 0,
			details_changed tinyint(1) unsigned NOT NULL DEFAULT 0,
			meeting_type varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'midweek',
			group_id smallint(5) unsigned NOT NULL,
			start_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			location_label varchar(120) NOT NULL,
			details_encrypted longtext NULL,
			conductor_participant_id varchar(64) NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_arrangement_date (arrangement_id,occurrence_date),
			KEY date_group (occurrence_date,group_id),
			KEY group_date (group_id,occurrence_date),
			KEY conductor_participant_id (conductor_participant_id)
		) $collate;";

		// Conductor rotations of repeating meetings for field service (schema
		// 1.0.66): 2 to 12 brothers in order, taking turns meeting by meeting
		// (week by week, or month by month for a monthly meeting) from the
		// arrangement's rotation_start_date. Retiring the arrangement removes
		// them. A whole-congregation meeting is stored with group_id 0.
		$sql[] = "CREATE TABLE {$tables['field_service_meeting_rotations']} (
			arrangement_id varchar(64) NOT NULL,
			position tinyint(3) unsigned NOT NULL,
			participant_id varchar(64) NOT NULL,
			PRIMARY KEY  (arrangement_id,position),
			KEY participant_id (participant_id)
		) $collate;";

		// Groups that take turns on a repeating Cart Witnessing meeting (schema
		// 1.0.93): 2 to 12 groups in order from the arrangement's
		// group_turns_start_date. The turns are counted, not stored, and the
		// first turn moves forward as weeks go by. The arrangement has group_id
		// 0 while it has rows here, and so has a dated row unless a group was
		// chosen for its date.
		$sql[] = "CREATE TABLE {$tables['field_service_meeting_group_turns']} (
			arrangement_id varchar(64) NOT NULL,
			position tinyint(3) unsigned NOT NULL,
			group_id smallint(5) unsigned NOT NULL,
			PRIMARY KEY  (arrangement_id,position),
			KEY group_id (group_id)
		) $collate;";

		// Shepherding calls (schema 1.0.64, updated 1.0.70 for nullable TBD
		// visit_date and multi-publisher households), managed by holders of
		// clm_manage_shepherding. Notes are encrypted bound to the call id with
		// no group. One row per visited publisher in shepherding_call_households
		// and one row per visiting brother in shepherding_call_visitors.
		$sql[] = "CREATE TABLE {$tables['shepherding_calls']} (
			id varchar(64) NOT NULL,
			visit_date date NULL,
			household_participant_id varchar(64) NOT NULL,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'planned',
			notes_encrypted longtext NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY visit_date (visit_date),
			KEY household_participant_id (household_participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['shepherding_call_households']} (
			id varchar(64) NOT NULL,
			call_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_call_household (call_id,participant_id),
			KEY participant_id (participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['shepherding_call_visitors']} (
			id varchar(64) NOT NULL,
			call_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_call_visitor (call_id,participant_id),
			KEY participant_id (participant_id)
		) $collate;";

		// Publishers who are not due for a visit up to and including a day,
		// whatever their last visit (schema 1.0.86): one answer for the whole
		// congregation, so one row a publisher. It never stands for a visit.
		$sql[] = "CREATE TABLE {$tables['shepherding_visit_skips']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			skipped_until date NOT NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY participant_id (participant_id)
		) $collate;";

		// Service Overseer group visits (schema 1.0.65), managed by exact
		// Coordinators and Service Overseers. Notes are encrypted bound to the
		// visit id with no group, so combining groups never needs a rewrap.
		$sql[] = "CREATE TABLE {$tables['service_overseer_group_visits']} (
			id varchar(64) NOT NULL,
			group_id bigint(20) unsigned NOT NULL,
			start_date date NOT NULL,
			end_date date NOT NULL,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'planned',
			notes_encrypted longtext NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY group_start (group_id,start_date),
			KEY start_date (start_date),
			KEY end_date (end_date)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['meeting_weeks']} (
			id varchar(64) NOT NULL,
			week_date varchar(100) NOT NULL,
			bible_reading varchar(200) NOT NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY period (year,month),
			KEY newest_window (year,month,week_date,id),
			UNIQUE KEY uniq_year_week_date (year,week_date)
		) $collate;";

		// study_point: the student's study point as the workbook prints it
		// ("th study 10"), NULL for a part without one (schema 1.0.87).
		$sql[] = "CREATE TABLE {$tables['meeting_parts']} (
			id varchar(64) NOT NULL,
			meeting_week_id varchar(64) NOT NULL,
			section varchar(32) NOT NULL,
			part_number smallint(5) unsigned NOT NULL,
			title varchar(500) NOT NULL,
			duration smallint(5) unsigned NULL,
			part_type varchar(64) NOT NULL,
			requires_assistant tinyint(1) unsigned NOT NULL DEFAULT 0,
			min_rating tinyint(3) unsigned NOT NULL DEFAULT 1,
			song_number smallint(5) unsigned NULL,
			delegated tinyint(1) unsigned NOT NULL DEFAULT 0,
			start_time_override varchar(8) NULL,
			is_placeholder tinyint(1) unsigned NOT NULL DEFAULT 0,
			study_point varchar(120) NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY week_order (meeting_week_id,part_number),
			KEY part_type (part_type)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['assignments']} (
			id varchar(64) NOT NULL,
			meeting_part_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			classroom varchar(16) NOT NULL DEFAULT 'main',
			role varchar(32) NOT NULL,
			same_week_conflict_override tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_part_role (meeting_part_id,classroom,role),
			KEY participant_id (participant_id),
			KEY group_id (group_id),
			KEY meeting_part_id (meeting_part_id)
		) $collate;";

		// The months of the four schedules that were published (since schema
		// 1.0.89; see Schedule_Drafts). A month without a row, or without a
		// published_at, is still a draft: a name chosen in it waits. Whether a
		// name waits is kept with the name: is_draft, and draft_roles on a
		// public talk. A saved version has is_draft too, so a name that waited
		// waits again when that version is put back. reminded_for and
		// reminded_step say which reminder went out last to whoever plans the
		// schedule.
		$sql[] = "CREATE TABLE {$tables['schedule_publications']} (
			kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			month varchar(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			published_at datetime NULL,
			published_by bigint(20) unsigned NULL,
			reminded_for date NULL,
			reminded_step tinyint(3) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (kind,month)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['schedule_revisions']} (
			id varchar(64) NOT NULL,
			meeting_week_id varchar(64) NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			action varchar(32) NOT NULL,
			format_version tinyint(3) unsigned NOT NULL DEFAULT 1,
			assignment_count smallint(5) unsigned NOT NULL DEFAULT 0,
			structure_hash char(64) NOT NULL,
			state_token char(64) NOT NULL,
			restored_from_revision_id varchar(64) NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY period_created (year,month,created_at),
			KEY period_state (year,month,state_token),
			KEY week_created (meeting_week_id,created_at,id),
			KEY restored_from_revision_id (restored_from_revision_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['schedule_revision_assignments']} (
			id varchar(64) NOT NULL,
			revision_id varchar(64) NOT NULL,
			assignment_id varchar(64) NOT NULL,
			meeting_part_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			classroom varchar(16) NOT NULL DEFAULT 'main',
			role varchar(32) NOT NULL,
			same_week_conflict_override tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			assignment_created_by bigint(20) unsigned NULL,
			assignment_created_at datetime NOT NULL,
			assignment_updated_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_revision_slot (revision_id,meeting_part_id,classroom,role),
			KEY revision_id (revision_id),
			KEY assignment_id (assignment_id),
			KEY meeting_part_id (meeting_part_id),
			KEY participant_id (participant_id),
			KEY group_id (group_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['uploaded_schedules']} (
			id varchar(64) NOT NULL,
			filename varchar(255) NOT NULL,
			file_sha256 char(64) NULL,
			month tinyint(3) unsigned NOT NULL,
			year smallint(5) unsigned NOT NULL,
			uploaded_by bigint(20) unsigned NULL,
			uploaded_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY period (year,month),
			KEY retention_time (uploaded_at,id),
			UNIQUE KEY uniq_file_sha256 (file_sha256)
		) $collate;";

		// cancels_midweek and cancels_weekend (since schema 1.0.85) are the choice
		// made for one event. NULL, as on every event from before, follows the
		// cancellingEventTypes setting for its type, so an upgrade changes no week.
		// public_talk_title, concluding_talk_title and weekend_closing_song_number
		// (since schema 1.0.87) are the weekend programme of a circuit visit.
		$sql[] = "CREATE TABLE {$tables['congregation_events']} (
			id varchar(64) NOT NULL,
			type varchar(32) NOT NULL,
			label varchar(190) NOT NULL,
			start_date date NOT NULL,
			end_date date NOT NULL,
			notes text NULL,
			circuit_overseer_name varchar(190) NULL,
			service_talk_title varchar(500) NULL,
			closing_song_number smallint(5) unsigned NULL,
			public_talk_title varchar(500) NULL,
			concluding_talk_title varchar(500) NULL,
			weekend_closing_song_number smallint(5) unsigned NULL,
			cancels_midweek tinyint(1) unsigned NULL,
			cancels_weekend tinyint(1) unsigned NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_dates (start_date,end_date),
			KEY event_type (type),
			KEY cancellation_window (type,end_date,start_date)
		) $collate;";

		// hospitality_group_ids (since schema 1.0.62) lists the groups, as
		// ascending internal ids joined by commas, whose publishers may offer
		// hospitality for a visiting speaker; empty lets anyone offer.
		// kind (since schema 1.0.94) is talk, or livestream for a weekend whose
		// programme comes from the branch office: then nobody of the other
		// columns has a part, only the two brothers who pray.
		$sql[] = "CREATE TABLE {$tables['public_talks']} (
			id varchar(64) NOT NULL,
			date date NOT NULL,
			kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'talk',
			talk_number smallint(5) unsigned NULL,
			title varchar(200) NOT NULL DEFAULT '',
			speaker_name varchar(190) NOT NULL DEFAULT '',
			speaker_congregation varchar(190) NOT NULL DEFAULT '',
			is_local tinyint(1) unsigned NOT NULL DEFAULT 1,
			speaker_participant_id varchar(64) NULL,
			chairman_participant_id varchar(64) NULL,
			watchtower_reader_participant_id varchar(64) NULL,
			opening_prayer_participant_id varchar(64) NULL,
			closing_prayer_participant_id varchar(64) NULL,
			song_number smallint(5) unsigned NULL,
			has_media tinyint(1) unsigned NOT NULL DEFAULT 0,
			media_notes text NULL,
			hospitality tinyint(1) unsigned NOT NULL DEFAULT 0,
			hospitality_group_ids varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			outline_id varchar(64) NULL,
			custom_outline tinyint(1) unsigned NOT NULL DEFAULT 0,
			assignment_source varchar(16) NOT NULL DEFAULT 'manual',
			assignment_locked tinyint(1) unsigned NOT NULL DEFAULT 1,
			draft_roles varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			visiting_speaker_id varchar(64) NULL,
			status varchar(32) NOT NULL DEFAULT 'planned',
			notes text NULL,
			speaker_payload_encrypted longtext NULL,
			speaker_payload_key_id varchar(64) NULL,
			speaker_email varchar(190) NOT NULL DEFAULT '',
			speaker_email_encrypted longtext NULL,
			reminded7_at datetime NULL,
			reminded1_at datetime NULL,
			media_id varchar(64) NULL,
			confirmation_encrypted longtext NULL,
			confirmation_key_id varchar(64) NULL,
			confirmation_received_at datetime NULL,
			confirmed_at datetime NULL,
			confirmation_review_status varchar(32) NULL,
			confirmation_reviewed_at datetime NULL,
			confirmation_reviewed_by bigint(20) unsigned NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY talk_date (date),
			KEY newest_window (date,created_at,id),
			KEY status_date (status,date),
			KEY speaker_participant_id (speaker_participant_id),
			KEY chairman_participant_id (chairman_participant_id),
			KEY watchtower_reader_participant_id (watchtower_reader_participant_id),
			KEY opening_prayer_participant_id (opening_prayer_participant_id),
			KEY closing_prayer_participant_id (closing_prayer_participant_id),
			KEY media_id (media_id),
			KEY outline_id (outline_id),
			KEY visiting_speaker_id (visiting_speaker_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_talk_invites']} (
			id varchar(64) NOT NULL,
			talk_id varchar(64) NOT NULL,
			token_hash char(64) NOT NULL,
			token_hint varchar(12) NULL,
			expires_at datetime NULL,
			disabled tinyint(1) unsigned NOT NULL DEFAULT 0,
			revoked_at datetime NULL,
			max_uses smallint(5) unsigned NOT NULL DEFAULT 1,
			use_count smallint(5) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			last_used_at datetime NULL,
			last_ip_hash char(64) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_token_hash (token_hash),
			KEY talk_status (talk_id,disabled),
			KEY expires_at (expires_at),
			KEY retention_time (updated_at,id),
			KEY consumed_retention (last_used_at,id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['app_settings']} (
			setting_key varchar(190) NOT NULL,
			setting_value longtext NOT NULL,
			is_encrypted tinyint(1) unsigned NOT NULL DEFAULT 0,
			key_id varchar(64) NULL,
			updated_by bigint(20) unsigned NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (setting_key),
			KEY encrypted_key (is_encrypted,key_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territories']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			allocation_type varchar(32) NOT NULL DEFAULT 'unassigned',
			allocation_group_id smallint(5) unsigned NULL,
			allocation_purpose varchar(32) NOT NULL DEFAULT 'field_service',
			allocation_assigned_date date NULL,
			allocation_estimated_completion_date date NULL,
			external_id varchar(100) NULL,
			number int(10) unsigned NOT NULL,
			locality varchar(190) NOT NULL DEFAULT '',
			territory_type varchar(32) NOT NULL DEFAULT 'house_to_house',
			notes text NULL,
			coordinates longtext NULL,
			highlighted_roads longtext NULL,
			status varchar(32) NOT NULL DEFAULT 'active',
			is_exception tinyint(1) unsigned NOT NULL DEFAULT 0,
			boundaries_drawn tinyint(1) unsigned NOT NULL DEFAULT 0,
			exception_reason text NULL,
			geometry_encrypted longtext NULL,
			private_payload_encrypted longtext NULL,
			key_id varchar(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_external_id (external_id),
			UNIQUE KEY uniq_group_number (group_id,number),
			KEY territory_number (number),
			KEY group_status (group_id,status),
			KEY allocation_group_id (allocation_group_id),
			KEY allocation_group_status (allocation_type,allocation_group_id,status)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territory_map_cards']} (
			territory_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			rendered_image_encrypted longtext NOT NULL,
			card_payload_encrypted longtext NOT NULL,
			renderer_provenance varchar(100) NULL,
			byte_size int(10) unsigned NOT NULL,
			width smallint(5) unsigned NOT NULL DEFAULT 1600,
			height smallint(5) unsigned NOT NULL DEFAULT 800,
			key_id varchar(64) NOT NULL,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (territory_id),
			KEY group_updated (group_id,updated_at,territory_id),
			KEY updated_order (updated_at,territory_id),
			KEY key_id (key_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territory_assignments']} (
			id varchar(64) NOT NULL,
			territory_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			participant_id varchar(64) NULL,
			assignee_type varchar(32) NOT NULL DEFAULT 'overseer',
			allocation_purpose varchar(32) NOT NULL DEFAULT 'field_service',
			overseer_user_id bigint(20) unsigned NULL,
			overseer_name varchar(190) NOT NULL DEFAULT '',
			service_year varchar(16) NOT NULL,
			date_assigned date NOT NULL,
			date_completed date NULL,
			reminder_90d_sent_at datetime NULL,
			reminder_120d_sent_at datetime NULL,
			holder_left_notice_sent_at datetime NULL,
			external_id varchar(100) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_external_id (external_id),
			KEY territory_dates (territory_id,date_assigned),
			KEY territory_open (territory_id,date_completed),
			KEY group_service_year (group_id,service_year),
			KEY group_open (group_id,date_completed),
			KEY participant_id (participant_id),
			KEY overseer_user_id (overseer_user_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territory_requests']} (
			id varchar(64) NOT NULL,
			territory_id varchar(64) NULL,
			group_id smallint(5) unsigned NULL,
			participant_id varchar(64) NULL,
			requested_by bigint(20) unsigned NULL,
			note varchar(500) NULL,
			status varchar(32) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			resolved_at datetime NULL,
			resolved_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY territory_status (territory_id,status),
			KEY group_status (group_id,status),
			KEY participant_id (participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['meeting_attendance']} (
			id varchar(64) NOT NULL,
			meeting_kind varchar(16) NOT NULL,
			week_start date NOT NULL,
			meeting_date date NOT NULL,
			attendance smallint(5) unsigned NULL,
			in_person_attendance smallint(5) unsigned NULL,
			online_attendance smallint(5) unsigned NULL,
			in_person_participant_id varchar(64) NULL,
			online_participant_id varchar(64) NULL,
			skipped tinyint(1) unsigned NOT NULL DEFAULT 0,
			skip_reason varchar(200) NULL,
			recorded_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_week (meeting_kind,week_start),
			KEY meeting_date (meeting_date)
		) $collate;";

		// Apart from meeting_attendance, so the Memorial never counts as a midweek
		// or weekend meeting (since schema 1.0.85).
		$sql[] = "CREATE TABLE {$tables['memorial_attendance']} (
			id varchar(64) NOT NULL,
			memorial_year smallint(5) unsigned NOT NULL,
			memorial_date date NOT NULL,
			in_person_attendance smallint(5) unsigned NULL,
			online_attendance smallint(5) unsigned NULL,
			partakers smallint(5) unsigned NULL,
			in_person_participant_id varchar(64) NULL,
			online_participant_id varchar(64) NULL,
			partakers_participant_id varchar(64) NULL,
			recorded_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY memorial_year (memorial_year)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['analysis_reports']} (
			service_year smallint(5) unsigned NOT NULL,
			congregation_number varchar(32) NULL,
			congregation_name varchar(190) NULL,
			overrides text NULL,
			accept_assistance varchar(8) NULL,
			secretary_name varchar(190) NULL,
			date_submitted date NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (service_year)
		) $collate;";

		// The months whose branch report (S-1) was marked as sent (schema 1.0.87).
		// numbers is a JSON object with the congregation's totals as they were
		// sent; it names nobody. There is no row for a month not sent yet.
		$sql[] = "CREATE TABLE {$tables['branch_reports']} (
			report_year smallint(5) unsigned NOT NULL,
			report_month tinyint(3) unsigned NOT NULL,
			numbers text NOT NULL,
			sent_by bigint(20) unsigned NULL,
			sent_at datetime NOT NULL,
			PRIMARY KEY  (report_year,report_month)
		) $collate;";

		// Which field service reports an S-1 has counted, and as what (schema
		// 1.0.87). The key is the publisher and the month of service, not the
		// report's id: a report that is deleted and typed in again was still
		// counted. sent_year and sent_month name the S-1 that counted it, and are
		// 0 for a report from before the first S-1 marked here. Rows go when the
		// S-1 is opened again and when the publisher is deleted.
		$sql[] = "CREATE TABLE {$tables['branch_report_entries']} (
			participant_id varchar(64) NOT NULL,
			report_year smallint(5) unsigned NOT NULL,
			report_month tinyint(3) unsigned NOT NULL,
			sent_year smallint(5) unsigned NOT NULL DEFAULT 0,
			sent_month tinyint(3) unsigned NOT NULL DEFAULT 0,
			category varchar(32) NOT NULL DEFAULT '',
			bible_studies smallint(5) unsigned NOT NULL DEFAULT 0,
			hours decimal(8,2) NULL,
			PRIMARY KEY  (participant_id,report_year,report_month),
			KEY sent_period (sent_year,sent_month)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['report_delegates']} (
			id varchar(64) NOT NULL,
			delegate_participant_id varchar(64) NOT NULL,
			subject_participant_id varchar(64) NOT NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (id),
			KEY delegate_active (delegate_participant_id,revoked_at),
			KEY subject_participant (subject_participant_id)
		) $collate;";

		// Who offered to host a visiting public-talk speaker. One host per talk:
		// the first offer wins, and withdrawing reopens it.
		$sql[] = "CREATE TABLE {$tables['public_talk_hosts']} (
			talk_id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (talk_id),
			KEY participant (participant_id)
		) $collate;";

		// Outline catalogue (schema 1.0.63). seed_number marks an official
		// outline so upgrades can insert new numbers without rewriting edits.
		// Retiring sets active = 0; talks keep outline_id.
		$sql[] = "CREATE TABLE {$tables['public_talk_outlines']} (
			id varchar(64) NOT NULL,
			outline_number smallint(5) unsigned NOT NULL,
			title varchar(200) NOT NULL,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			origin varchar(16) NOT NULL DEFAULT 'custom',
			seed_number smallint(5) unsigned NULL,
			title_edited tinyint(1) unsigned NOT NULL DEFAULT 0,
			number_edited tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY outline_number (outline_number),
			UNIQUE KEY seed_number (seed_number),
			KEY active_number (active,outline_number)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_talk_speaker_outlines']} (
			participant_id varchar(64) NOT NULL,
			outline_id varchar(64) NOT NULL,
			PRIMARY KEY  (participant_id,outline_id),
			KEY outline_id (outline_id)
		) $collate;";

		// Speakers from other congregations. Contact is encrypted; the name and
		// congregation stay readable so the overseer can schedule them.
		$sql[] = "CREATE TABLE {$tables['public_talk_visiting_speakers']} (
			id varchar(64) NOT NULL,
			name varchar(120) NOT NULL,
			congregation varchar(120) NOT NULL,
			contact_encrypted longtext NULL,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY active_name (active,name)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_talk_visiting_outlines']} (
			visiting_speaker_id varchar(64) NOT NULL,
			outline_id varchar(64) NOT NULL,
			PRIMARY KEY  (visiting_speaker_id,outline_id),
			KEY outline_id (outline_id)
		) $collate;";

		// Our brothers giving a talk at another congregation. A row blocks that
		// brother from a local public-talk duty on the same date.
		$sql[] = "CREATE TABLE {$tables['public_talk_away']} (
			id varchar(64) NOT NULL,
			date date NOT NULL,
			participant_id varchar(64) NOT NULL,
			outline_id varchar(64) NULL,
			talk_number smallint(5) unsigned NULL,
			title varchar(200) NOT NULL DEFAULT '',
			custom_outline tinyint(1) unsigned NOT NULL DEFAULT 0,
			destination varchar(120) NOT NULL,
			notes_encrypted longtext NULL,
			assignment_source varchar(16) NOT NULL DEFAULT 'manual',
			assignment_locked tinyint(1) unsigned NOT NULL DEFAULT 1,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY away_date (date),
			KEY away_participant (participant_id,date)
		) $collate;";

		// Who conducts the Watchtower study (since schema 1.0.87). A 'regular'
		// row is the conductor of every weekend from starts_on, until the next
		// one; switched_off ends the feature from that day. A 'week' row is
		// another brother for the one week that starts on that Monday. Nothing is
		// kept on a public talk: an older app that saves one cannot erase him.
		// Only a 'week' row can wait to be published (is_draft): until then the
		// regular conductor is the one publishers see.
		$sql[] = "CREATE TABLE {$tables['watchtower_conductors']} (
			id varchar(64) NOT NULL,
			kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			starts_on date NOT NULL,
			participant_id varchar(64) NULL,
			switched_off tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_draft tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_kind_start (kind,starts_on),
			KEY participant_id (participant_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_talk_outline_suggestions']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			status varchar(16) NOT NULL DEFAULT 'pending',
			outline_ids text NOT NULL,
			created_at datetime NOT NULL,
			reviewed_at datetime NULL,
			reviewed_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY suggestion_participant (participant_id,status),
			KEY suggestion_status (status,created_at)
		) $collate;";

		// "I can't do this part" notices a publisher sends from the app to
		// whoever schedules the part. target is kind + assignment_id +
		// occurrence (support: midweek/weekend; public talk: the role). The
		// reason is encrypted; a row goes 30 days after occurrence_date.
		$sql[] = "CREATE TABLE {$tables['assignment_notices']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			assignment_id varchar(64) NOT NULL,
			occurrence varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			occurrence_date date NOT NULL,
			reason_encrypted text NULL,
			created_at datetime NOT NULL,
			withdrawn_at datetime NULL,
			handled_at datetime NULL,
			handled_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY participant_part (participant_id,kind,assignment_id),
			KEY open_by_date (occurrence_date,kind)
		) $collate;";

		// Personal notification inbox items for linked participants and
		// group leaders. Payloads are encrypted per row id and retained
		// for 30 days.
		$sql[] = "CREATE TABLE {$tables['notifications']} (
			id varchar(64) NOT NULL,
			recipient_participant_id varchar(64) NOT NULL,
			kind varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			category varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			subject_participant_id varchar(64) NULL,
			occurrence_date date NULL,
			request_id varchar(64) NULL,
			payload_encrypted longtext NOT NULL,
			created_at datetime NOT NULL,
			read_at datetime NULL,
			PRIMARY KEY  (id),
			KEY recipient_created (recipient_participant_id,created_at,id),
			KEY recipient_unread (recipient_participant_id,read_at,created_at),
			KEY kind_request_unread (kind,request_id,read_at),
			KEY subject_participant (subject_participant_id),
			KEY created_at (created_at)
		) $collate;";

		// Weekly hall cleaning and gardening. week_start is the week's Monday.
		// Exactly one holder per week and duty: one of our groups (group_id),
		// or another congregation at the hall (congregation_id, the stable ID
		// of an entry in the hallCongregations setting). A duty with no row is
		// not planned yet.
		$sql[] = "CREATE TABLE {$tables['hall_duties']} (
			week_start date NOT NULL,
			duty varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			group_id smallint(5) unsigned NULL,
			congregation_id tinyint(3) unsigned NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (week_start,duty),
			KEY group_week (group_id,week_start),
			KEY congregation_week (congregation_id,week_start)
		) $collate;";

		// Supplementary servant duties assigned by the Coordinator. A
		// public-talk coordinator inputs Sunday public-talk information and a
		// territory servant coordinates territory cards and the S-13 record.
		// Both duties are congregation-wide: holders must keep every active
		// group, and talk coordinators must stay linked to an active elder or
		// ministerial servant. Coordinators hold both duties implicitly.
		$sql[] = "CREATE TABLE {$tables['special_assignments']} (
			user_id bigint(20) unsigned NOT NULL,
			assignment varchar(32) NOT NULL,
			assigned_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (user_id,assignment),
			KEY assignment (assignment)
		) $collate;";

		// Congregation Notice Board notices. A notice shows until it is
		// turned off or expires_at passes (NULL means standing until turned off);
		// author_name keeps the sender's name as it was when the notice was sent,
		// and author_participant_id (schema 1.0.84) is their publisher, so that
		// their own phones know the notice is theirs.
		// The title is four times as wide as the 120 characters it may have
		// (schema 1.0.83): in a latin1 table a width counts bytes, and a curly
		// apostrophe takes three.
		$sql[] = "CREATE TABLE {$tables['announcements']} (
			id varchar(64) NOT NULL,
			title varchar(480) NOT NULL DEFAULT '',
			body text NOT NULL,
			category varchar(32) NOT NULL DEFAULT 'general',
			is_pinned tinyint(1) unsigned NOT NULL DEFAULT 0,
			audience_type varchar(32) NOT NULL DEFAULT 'all',
			audience_group_id smallint(5) unsigned NULL,
			author_user_id bigint(20) unsigned NULL,
			author_participant_id varchar(64) NULL,
			author_name varchar(190) NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			expires_at datetime NULL,
			disabled_at datetime NULL,
			disabled_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY active_until (disabled_at,expires_at),
			KEY created_at (created_at),
			KEY pinned_created (is_pinned,created_at),
			KEY audience_scope (audience_type,audience_group_id)
		) $collate;";

		// Notices the other elders wrote, waiting for the Coordinator or
		// Secretary (schema 1.0.84): a new one, or a change to one that is up,
		// with the revision it was written on. They are apart from the notices
		// so that nothing can show one before it is approved. What was sent is
		// never edited. announcement_id is the notice a change is for, or the
		// one that an approved new notice became. Rows go 30 days after the
		// answer, 90 days without one, and with their author. decision_note is
		// why one was not approved, for its author, and revises the one that was
		// not approved whose text was sent again as this one (both schema 1.0.88).
		$sql[] = "CREATE TABLE {$tables['announcement_proposals']} (
			id varchar(64) NOT NULL,
			kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			announcement_id varchar(64) NULL,
			base_revision varchar(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
			author_participant_id varchar(64) NULL,
			author_user_id bigint(20) unsigned NULL,
			author_name varchar(190) NOT NULL,
			title varchar(480) NOT NULL,
			body text NOT NULL,
			category varchar(32) NOT NULL,
			audience_type varchar(32) NOT NULL,
			audience_group_id smallint(5) unsigned NULL,
			is_standing tinyint(1) unsigned NOT NULL DEFAULT 0,
			expiry_days smallint(5) unsigned NULL,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			resolved_at datetime NULL,
			resolved_by bigint(20) unsigned NULL,
			decision_note varchar(1200) NULL,
			revises varchar(64) NULL,
			PRIMARY KEY  (id),
			KEY status_created (status,created_at),
			KEY author_status (author_participant_id,status),
			KEY revises (revises)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territory_allocation_cycles']} (
			id varchar(64) NOT NULL,
			territory_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			allocation_type varchar(32) NOT NULL,
			allocation_purpose varchar(32) NOT NULL,
			assigned_date date NULL,
			estimated_completion_date date NULL,
			status varchar(16) NOT NULL DEFAULT 'in_progress',
			date_completed date NULL,
			current_slot tinyint(1) unsigned NULL DEFAULT 1,
			source_revision varchar(64) NULL,
			progress_payload_encrypted longtext NULL,
			road_count smallint(5) unsigned NOT NULL DEFAULT 0,
			worked_road_count smallint(5) unsigned NOT NULL DEFAULT 0,
			partial_road_count smallint(5) unsigned NOT NULL DEFAULT 0,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			key_id varchar(64) NULL,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			completed_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_territory_current (territory_id,current_slot),
			KEY territory_history (territory_id,assigned_date,id),
			KEY group_status (group_id,status,assigned_date),
			KEY status_due (status,estimated_completion_date),
			KEY completion_date (date_completed,id),
			KEY key_id (key_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['territory_sync_runs']} (
			id varchar(64) NOT NULL,
			started_by bigint(20) unsigned NULL,
			status varchar(32) NOT NULL,
			remote_host_hash char(64) NULL,
			record_count int(10) unsigned NOT NULL DEFAULT 0,
			byte_count bigint(20) unsigned NOT NULL DEFAULT 0,
			error_code varchar(100) NULL,
			started_at datetime NOT NULL,
			finished_at datetime NULL,
			PRIMARY KEY  (id),
			KEY status_started (status,started_at),
			KEY started_by (started_by)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['congregation_boundaries']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			scope_key varchar(32) NOT NULL DEFAULT 'congregation',
			name varchar(190) NOT NULL,
			geometry_encrypted longtext NOT NULL,
			coordinates longtext NULL,
			key_id varchar(64) NULL,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_scope (scope_key),
			KEY boundary_name (name),
			KEY key_id (key_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['audit_log']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_uuid char(36) NOT NULL,
			occurred_at datetime NOT NULL,
			actor_user_id bigint(20) unsigned NULL,
			actor_group_id smallint(5) unsigned NULL,
			action_name varchar(100) NOT NULL,
			object_type varchar(64) NULL,
			object_id varchar(100) NULL,
			outcome varchar(32) NOT NULL DEFAULT 'success',
			ip_hash char(64) NULL,
			request_id varchar(64) NOT NULL,
			metadata longtext NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_event_uuid (event_uuid),
			KEY actor_time (actor_user_id,occurred_at),
			KEY group_time (actor_group_id,occurred_at),
			KEY action_time (action_name,occurred_at),
			KEY object_lookup (object_type,object_id),
			KEY retention_time (occurred_at,id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_sessions']} (
			id varchar(64) NOT NULL,
			session_hash char(64) NOT NULL,
			purpose varchar(32) NOT NULL,
			invite_id varchar(64) NOT NULL,
			target_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			transport_key_encrypted longtext NOT NULL,
			csrf_hash char(64) NOT NULL,
			notice_version varchar(80) NULL,
			notice_hash char(64) NULL,
			expires_at datetime NOT NULL,
			consumed_at datetime NULL,
			created_at datetime NOT NULL,
			last_seen_at datetime NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			ip_hash char(64) NULL,
			user_agent_hash char(64) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_session_token (session_hash),
			KEY invite_lookup (purpose,invite_id),
			KEY target_lookup (purpose,target_id),
			KEY expiry_used (expires_at,consumed_at),
			KEY expiry_cleanup (expires_at,id),
			KEY group_id (group_id)
		) $collate;";

		// One-time pairing grants. source 'account_code' is a 24-hour code or QR
		// made in WordPress (since plugin 0.1.220); 'link' is a 24-hour connect
		// link for one participant, or (client_type 'web', since plugin 0.1.230)
		// a participant code for the iPhone/iPad web app made on the
		// Coordinator's or Secretary's phone. For both sources,
		// issuer_session_hash binds the issuer's account and password instead of
		// a browser session (see Mobile::issuer_account_hash). 'code' is a
		// 10-minute code made before plugin 0.1.220, bound to its issuer's
		// browser session.
		$sql[] = "CREATE TABLE {$tables['mobile_pairing_grants']} (
			id varchar(64) NOT NULL,
			token_hash char(64) NOT NULL,
			participant_id varchar(64) NULL,
			wp_user_id bigint(20) unsigned NULL,
			issuer_session_hash char(64) NULL,
			mode varchar(16) NOT NULL,
			client_type varchar(16) NOT NULL DEFAULT 'android',
			source varchar(16) NOT NULL DEFAULT 'code',
			scopes varchar(1024) NOT NULL,
			expires_at datetime NOT NULL,
			consumed_at datetime NULL,
			consumed_by_device_id varchar(64) NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			revoked_at datetime NULL,
			revoked_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_pairing_token (token_hash),
			KEY participant_status (participant_id,revoked_at,consumed_at),
			KEY user_status (wp_user_id,revoked_at,consumed_at),
			KEY creator_status (created_by,revoked_at,consumed_at),
			KEY expiry_status (expires_at,revoked_at,consumed_at),
			KEY expiry_cleanup (expires_at,id),
			KEY consumed_device (consumed_by_device_id),
			KEY source_created (source,created_at)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['mobile_devices']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NULL,
			wp_user_id bigint(20) unsigned NULL,
			issuer_session_hash char(64) NULL,
			mode varchar(16) NOT NULL,
			scopes varchar(1024) NOT NULL,
			public_key_der longtext NOT NULL,
			public_key_fingerprint char(64) NOT NULL,
			access_token_hash char(64) NOT NULL,
			access_expires_at datetime NOT NULL,
			refresh_token_hash char(64) NOT NULL,
			refresh_expires_at datetime NOT NULL,
			previous_refresh_token_hash char(64) NULL,
			refresh_recovery_until datetime NULL,
			device_name varchar(120) NOT NULL,
			platform varchar(32) NOT NULL,
			app_version varchar(40) NOT NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			last_seen_at datetime NULL,
			revoked_at datetime NULL,
			revoked_by bigint(20) unsigned NULL,
			inbox_check_token char(64) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_public_key (public_key_fingerprint),
			UNIQUE KEY uniq_access_token (access_token_hash),
			UNIQUE KEY uniq_refresh_token (refresh_token_hash),
			KEY participant_status (participant_id,revoked_at),
			KEY user_status (wp_user_id,revoked_at),
			KEY access_expiry (access_expires_at,revoked_at),
			KEY refresh_expiry (refresh_expires_at,revoked_at),
			KEY refresh_cleanup (revoked_at,refresh_expires_at,updated_at,id),
			KEY revoked_cleanup (revoked_at,updated_at,id),
			KEY inbox_check_token (inbox_check_token)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['mobile_refresh_tokens']} (
			token_hash char(64) NOT NULL,
			device_id varchar(64) NOT NULL,
			expires_at datetime NOT NULL,
			retired_at datetime NOT NULL,
			PRIMARY KEY  (token_hash),
			KEY device_expiry (device_id,expires_at),
			KEY expires_at (expires_at)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['mobile_request_nonces']} (
			nonce_hash char(64) NOT NULL,
			device_id varchar(64) NOT NULL,
			expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (nonce_hash),
			KEY device_expiry (device_id,expires_at),
			KEY expires_at (expires_at)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['web_push_subscriptions']} (
			device_id varchar(64) NOT NULL,
			endpoint_hash char(64) NOT NULL,
			subscription_ciphertext longtext NOT NULL,
			notify_messages tinyint(1) unsigned NOT NULL DEFAULT 1,
			notify_assignments tinyint(1) unsigned NOT NULL DEFAULT 1,
			notify_inbox tinyint(1) unsigned NOT NULL DEFAULT 1,
			notify_reports tinyint(1) unsigned NOT NULL DEFAULT 1,
			last_assignment_reminder_date char(10) NULL,
			last_report_reminder_key varchar(16) NULL,
			message_pending tinyint(1) unsigned NOT NULL DEFAULT 0,
			inbox_pending tinyint(1) unsigned NOT NULL DEFAULT 0,
			failed_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (device_id),
			KEY endpoint_hash (endpoint_hash),
			KEY notify_messages (notify_messages,device_id),
			KEY notify_assignments (notify_assignments,last_assignment_reminder_date,device_id),
			KEY inbox_pending (inbox_pending,device_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['private_media']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			owner_type varchar(32) NOT NULL,
			owner_id varchar(64) NOT NULL,
			storage_ref_encrypted longtext NOT NULL,
			metadata_encrypted longtext NOT NULL,
			encryption_key_id varchar(64) NOT NULL,
			content_encrypted tinyint(1) unsigned NOT NULL DEFAULT 1,
			content_key_id varchar(64) NULL,
			mime_type varchar(100) NOT NULL,
			byte_size bigint(20) unsigned NOT NULL DEFAULT 0,
			sha256 char(64) NOT NULL,
			status varchar(32) NOT NULL DEFAULT 'pending',
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			deleted_at datetime NULL,
			PRIMARY KEY  (id),
			KEY owner_lookup (owner_type,owner_id),
			KEY group_status (group_id,status),
			KEY status_created (status,created_at),
			KEY cleanup_retry (updated_at,id),
			KEY sha256 (sha256),
			KEY deleted_at (deleted_at)
		) $collate;";

		// The encrypted files of the notice board, in pieces that fit any host's
		// max_allowed_packet (schema 1.0.90). Their private_media row has an empty
		// storage_ref_encrypted; see Private_Media.
		$sql[] = "CREATE TABLE {$tables['private_media_parts']} (
			media_id varchar(64) NOT NULL,
			part smallint(5) unsigned NOT NULL,
			content longtext NOT NULL,
			PRIMARY KEY  (media_id,part)
		) $collate;";

		// Keep state_retry during the additive 1.0.17 migration. WordPress
		// dbDelta cannot portably replace a same-named index whose columns changed,
		// so state_updated supplies the query-correct shape without risking an
		// upgrade failure on an existing site.
		$sql[] = "CREATE TABLE {$tables['message_log']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			talk_id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			reminder_kind varchar(16) NOT NULL,
			state varchar(32) NOT NULL DEFAULT 'pending',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			provider_message_id varchar(190) NULL,
			sent_at datetime NULL,
			last_error_code varchar(100) NULL,
			next_attempt_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_talk_reminder (talk_id,reminder_kind),
			KEY state_retry (state,next_attempt_at),
			KEY state_updated (state,updated_at,id),
			KEY retention_time (updated_at,id),
			KEY group_id (group_id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['notification_log']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_kind varchar(32) NOT NULL,
			object_id varchar(64) NOT NULL,
			occurrence_date date NOT NULL,
			recipient_user_id bigint(20) unsigned NOT NULL,
			section_keys varchar(64) NOT NULL,
			content_hash char(64) NOT NULL,
			state varchar(32) NOT NULL DEFAULT 'pending',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			sent_at datetime NULL,
			last_error_code varchar(100) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_kind_object_date (notification_kind,object_id,occurrence_date),
			KEY state_retry (state,updated_at),
			KEY recipient_user_id (recipient_user_id),
			KEY retention_time (updated_at,id)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['privacy_requests']} (
			id varchar(64) NOT NULL,
			group_id smallint(5) unsigned NULL,
			request_type varchar(32) NOT NULL,
			subject_type varchar(32) NOT NULL,
			subject_id varchar(64) NULL,
			requester_encrypted longtext NOT NULL,
			resolution_encrypted longtext NULL,
			key_id varchar(64) NOT NULL,
			verification_token_hash char(64) NULL,
			status varchar(32) NOT NULL DEFAULT 'received',
			assigned_to bigint(20) unsigned NULL,
			received_at datetime NOT NULL,
			verified_at datetime NULL,
			due_at datetime NULL,
			resolved_at datetime NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_verification_token (verification_token_hash),
			KEY group_status (group_id,status),
			KEY subject_lookup (subject_type,subject_id),
			KEY due_status (due_at,status)
		) $collate;";

		// Who confirmed they have read the congregation's privacy notice (schema
		// 1.0.71). One row per person and notice revision, for all their
		// devices; earlier revisions stay as history. This is a record that a
		// notice was read, not a permission. No free text is kept here:
		// text_hash is the SHA-256 of the text WordPress held for that revision
		// at that moment (a device that loaded the notice just before a typo
		// fix confirms the corrected text's hash), and the device is named only
		// by its id and platform.
		$sql[] = "CREATE TABLE {$tables['privacy_notice_reads']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			revision int(10) unsigned NOT NULL,
			text_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			acknowledged_at datetime NOT NULL,
			device_id varchar(64) NULL,
			platform varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_participant_revision (participant_id,revision),
			KEY revision_read (revision,acknowledged_at)
		) $collate;";

		// A regular pioneer's own day-by-day hours (since plugin 0.1.240, schema
		// 1.0.72). One row per person and day, written only from that person's
		// own connected device and shown to nobody else. minutes and
		// credit_minutes are each 0 to 1440 and never both 0. credit_kind names
		// the approved assignment the credit time is for (a token from
		// Pioneer_Hours::CREDIT_KINDS) and is NULL when there is no credit time.
		// The optional note is encrypted for the row. Rows go when the person is
		// deleted, and once their day is before the previous service year.
		$sql[] = "CREATE TABLE {$tables['pioneer_hours']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			service_date date NOT NULL,
			minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			credit_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			credit_kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
			note_encrypted text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_participant_day (participant_id,service_date),
			KEY service_date (service_date)
		) $collate;";

		// An auxiliary pioneer's chosen monthly hour goal (15 or 30 hours,
		// since plugin 0.1.269, schema 1.0.73). One row per person and
		// approved calendar month; absent means the default 30 hours. Rows go
		// when the person is deleted, and once older than the previous service
		// year.
		$sql[] = "CREATE TABLE {$tables['pioneer_hours_goals']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			year smallint(5) unsigned NOT NULL,
			month tinyint(3) unsigned NOT NULL,
			goal_hours tinyint(3) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_participant_period (participant_id,year,month),
			KEY period (year,month)
		) $collate;";

		// Applications for auxiliary pioneer service (the S-205b, since plugin
		// 0.1.240, schema 1.0.72). A publisher applies for one month from their
		// own device; the Coordinator, Secretary or Service Overseer answers.
		// status is open, approved, declined or withdrawn, and only an open row
		// is ever answered. resolved_by is the WordPress account that answered
		// (null when the publisher withdrew, or the daily job closed one whose
		// month was over). continuous_applied_at is when an approved
		// application's wish to serve continuously was dealt with: at approval
		// when the month had begun, otherwise by the daily job on the first day
		// of that month (null until then). No free text is kept. Rows go when
		// the person is deleted, and two years after they were answered.
		$sql[] = "CREATE TABLE {$tables['auxiliary_pioneer_applications']} (
			id varchar(64) NOT NULL,
			participant_id varchar(64) NOT NULL,
			year smallint(5) unsigned NOT NULL,
			month tinyint(3) unsigned NOT NULL,
			continuous tinyint(1) unsigned NOT NULL DEFAULT 0,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			resolved_at datetime NULL,
			resolved_by bigint(20) unsigned NULL,
			continuous_applied_at datetime NULL,
			PRIMARY KEY  (id),
			KEY participant_period (participant_id,year,month),
			KEY status_created (status,created_at),
			KEY period_status (year,month,status)
		) $collate;";

		// Public witnessing locations, recurring/one-off shifts, and atomic
		// publisher self-reservations (schema 1.0.82). Location and shift
		// notes are encrypted at rest bound to the row id with no group. The name
		// and address are as wide as a notice's title for the same reason, and
		// so wide a name is not indexed (schema 1.0.83). A table from before that
		// keeps its index over the name, which nothing uses.
		$sql[] = "CREATE TABLE {$tables['public_witnessing_locations']} (
			id varchar(64) NOT NULL,
			name varchar(480) NOT NULL,
			address varchar(800) NOT NULL DEFAULT '',
			notes_encrypted longtext NULL,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			archived_at datetime NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY active (active)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_witnessing_shifts']} (
			id varchar(64) NOT NULL,
			location_id varchar(64) NOT NULL,
			parent_shift_id varchar(64) NULL,
			recurrence varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'one_off',
			weekday tinyint(3) unsigned NOT NULL DEFAULT 0,
			shift_date date NULL,
			start_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			end_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			capacity tinyint(3) unsigned NOT NULL DEFAULT 2,
			group_id smallint(5) unsigned NULL,
			status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'scheduled',
			notes_encrypted longtext NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			updated_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_parent_date (parent_shift_id,shift_date),
			KEY group_id (group_id),
			KEY location_status (location_id,status),
			KEY shift_date_status (shift_date,status),
			KEY recurrence_weekday (recurrence,weekday)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['public_witnessing_reservations']} (
			id varchar(64) NOT NULL,
			shift_id varchar(64) NOT NULL,
			shift_date date NOT NULL,
			start_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			end_time varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			participant_id varchar(64) NOT NULL,
			assigned_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_shift_date_participant (shift_id,shift_date,participant_id),
			KEY participant_date (participant_id,shift_date),
			KEY shift_date (shift_date)
		) $collate;";

		// Maintenance task cards (schema 1.0.95). plan_settled_month is the last month a card needs nothing more for; skipped_months lists the months (YYYY-MM) a manager skipped.
		$sql[] = "CREATE TABLE {$tables['maintenance_cards']} (
			id varchar(64) NOT NULL,
			code varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			title varchar(800) NOT NULL,
			category varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'general',
			frequency_months smallint(5) unsigned NOT NULL DEFAULT 12,
			scheduled_months varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			plan_settled_month char(7) CHARACTER SET ascii COLLATE ascii_bin NULL,
			skipped_months varchar(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			is_high_risk tinyint(1) unsigned NOT NULL DEFAULT 0,
			congregation_id tinyint(3) unsigned NULL,
			reminders_json longtext NULL,
			checklist_json longtext NULL,
			source_media_id varchar(64) NULL,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY active_category (active,category),
			KEY congregation_active (congregation_id,active),
			KEY code (code)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['maintenance_assignments']} (
			id varchar(64) NOT NULL,
			card_id varchar(64) NOT NULL,
			card_snapshot_json longtext NOT NULL,
			main_assignee_id varchar(64) NOT NULL,
			congregation_id tinyint(3) unsigned NULL,
			helper_ids_json longtext NULL,
			due_date date NULL,
			scheduled_month char(7) CHARACTER SET ascii COLLATE ascii_bin NULL,
			instructions_note longtext NULL,
			status varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'assigned',
			checklist_state_json longtext NULL,
			completed_date date NULL,
			duration_minutes int(10) unsigned NULL,
			volunteer_count smallint(5) unsigned NULL,
			repair_notes longtext NULL,
			completed_by_participant_id varchar(64) NULL,
			completed_at datetime NULL,
			recorded_by bigint(20) unsigned NULL,
			recorded_by_participant_id varchar(64) NULL,
			recorded_at datetime NULL,
			row_version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NULL,
			created_by_participant_id varchar(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY card_status (card_id,status),
			KEY main_assignee_status (main_assignee_id,status),
			KEY congregation_month (congregation_id,scheduled_month),
			KEY status_due (status,due_date),
			KEY scheduled_month (scheduled_month)
		) $collate;";

		$sql[] = "CREATE TABLE {$tables['maintenance_helper_requests']} (
			id varchar(64) NOT NULL,
			assignment_id varchar(64) NOT NULL,
			requested_by_participant_id varchar(64) NOT NULL,
			requested_participant_ids_json longtext NULL,
			request_note longtext NULL,
			status varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
			handled_by bigint(20) unsigned NULL,
			handled_by_participant_id varchar(64) NULL,
			handled_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY assignment_status (assignment_id,status),
			KEY status_created (status,created_at)
		) $collate;";

		// IDs and other 64-character protocol identifiers are byte-exact inputs
		// to AEAD context. A case-insensitive site collation would let a route ID
		// with different casing match a row and then authenticate under different
		// AAD, corrupting or locking its encrypted fields. Keep these bounded
		// protocol columns ASCII/binary while ordinary human text uses the site's
		// WordPress charset and collation.
		foreach ( $sql as &$statement ) {
			$statement = str_replace(
				'varchar(64)',
				'varchar(64) CHARACTER SET ascii COLLATE ascii_bin',
				$statement
			);
		}
		unset( $statement );

		return $sql;
	}

	/**
	 * Make the retired boundary owner nullable on existing installations.
	 *
	 * Core's dbDelta compares the underlying smallint type but does not reliably
	 * remove an existing NOT NULL constraint. The 1.0.30 data migration must set
	 * group_id to NULL before the boundary becomes congregation-wide, so perform
	 * and verify that one compatibility alteration explicitly.
	 */
	private static function ensure_global_boundary_scope_column(): void {
		global $wpdb;

		$table = self::table( 'congregation_boundaries' );
		$read  = static function () use ( $wpdb, $table ): ?array {
			Db::clear_error();
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
					$table,
					'group_id'
				),
				ARRAY_A
			);
			return ! Db::has_error() && is_array( $row ) ? $row : null;
		};

		$column = $read();
		if (
			! is_array( $column )
			|| 'smallint' !== strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) )
			|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) )
		) {
			wp_die( esc_html__( 'The congregation boundary scope column has an unsafe definition; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( 'YES' === strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) ) ) {
			return;
		}

		Db::clear_error();
		$altered = $wpdb->query(
			$wpdb->prepare(
				'ALTER TABLE %i MODIFY COLUMN group_id smallint(5) unsigned NULL',
				$table
			)
		);
		if ( false === $altered || Db::has_error() ) {
			wp_die( esc_html__( 'The congregation boundary scope column could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}

		$column = $read();
		if (
			! is_array( $column )
			|| 'smallint' !== strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) )
			|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) )
			|| 'YES' !== strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) )
		) {
			wp_die( esc_html__( 'The congregation boundary scope column migration could not be verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Make the map-card owner nullable on existing installations.
	 *
	 * Core's dbDelta compares the underlying smallint type but does not reliably
	 * remove an existing NOT NULL constraint. Universal territories bind their
	 * encrypted card payloads to a null group scope, so explicitly relax and
	 * verify this one compatibility alteration before schema 1.0.32 advances.
	 */
	private static function ensure_territory_map_card_scope_column(): void {
		global $wpdb;

		$table = self::table( 'territory_map_cards' );
		$read  = static function () use ( $wpdb, $table ): ?array {
			Db::clear_error();
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
					$table,
					'group_id'
				),
				ARRAY_A
			);
			return ! Db::has_error() && is_array( $row ) ? $row : null;
		};

		$column = $read();
		if (
			! is_array( $column )
			|| 'smallint' !== strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) )
			|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) )
		) {
			wp_die( esc_html__( 'The territory map-card scope column has an unsafe definition; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( 'YES' === strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) ) ) {
			return;
		}

		Db::clear_error();
		$altered = $wpdb->query(
			$wpdb->prepare(
				'ALTER TABLE %i MODIFY COLUMN group_id smallint(5) unsigned NULL',
				$table
			)
		);
		if ( false === $altered || Db::has_error() ) {
			wp_die( esc_html__( 'The territory map-card scope column could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}

		$column = $read();
		if (
			! is_array( $column )
			|| 'smallint' !== strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) )
			|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) )
			|| 'YES' !== strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) )
		) {
			wp_die( esc_html__( 'The territory map-card scope column migration could not be verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Give every pre-ordering group a stable dense position.
	 *
	 * The old console displayed groups by label, then database ID for equal
	 * labels. Preserving that effective order avoids a surprising reshuffle on
	 * upgrade. No group count or identifier range is assumed.
	 *
	 * @param string $installed Previously installed schema version.
	 */
	private static function migrate_group_display_order( string $installed ): void {
		if ( version_compare( $installed, '1.0.9', '>=' ) ) {
			return;
		}

		try {
			Access::with_provisioning_lock(
				static function (): void {
					global $wpdb;

					if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
						throw new \RuntimeException( 'Group ordering migration could not start.' );
					}
					try {
						$table = self::table( 'groups' );
						Db::clear_error();
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT id,display_order FROM %i WHERE deleted_at IS NULL ORDER BY label,id FOR UPDATE',
								$table
							),
							ARRAY_A
						);
						if ( ! is_array( $rows ) || Db::has_error() ) {
							throw new \RuntimeException( 'Existing groups could not be ordered safely.' );
						}

						$expected_ids = array();
						foreach ( $rows as $index => $row ) {
							$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
							if ( ! is_int( $group_id ) || $group_id <= 0 ) {
								throw new \RuntimeException( 'An existing group identifier is invalid.' );
							}
							$position       = $index + 1;
							$expected_ids[] = $group_id;
							if ( (int) ( $row['display_order'] ?? 0 ) === $position ) {
								continue;
							}
							$result = $wpdb->update(
								$table,
								array( 'display_order' => $position ),
								array( 'id' => $group_id ),
								array( '%d' ),
								array( '%d' )
							);
							if ( false === $result ) {
								throw new \RuntimeException( 'An existing group order could not be stored.' );
							}
						}

						Db::clear_error();
						$stored_ids = $wpdb->get_col(
							$wpdb->prepare(
								'SELECT id FROM %i WHERE deleted_at IS NULL ORDER BY display_order,id FOR UPDATE',
								$table
							)
						);
						if ( Db::has_error() || ! is_array( $stored_ids ) || array_map( 'intval', $stored_ids ) !== $expected_ids ) {
							throw new \RuntimeException( 'The migrated group order could not be verified.' );
						}
						if ( false === $wpdb->query( 'COMMIT' ) ) {
							throw new \RuntimeException( 'Group ordering migration could not commit.' );
						}
					} catch ( \Throwable $error ) {
						$wpdb->query( 'ROLLBACK' );
						throw $error;
					}
				}
			);
		} catch ( \Throwable $error ) {
			wp_die( esc_html__( 'Existing Congregation Assistant groups could not be ordered safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Remove durable attempt counters left by the retired local-password prompt.
	 *
	 * @param string $installed Previously installed schema version.
	 * @return bool Whether the retired metadata is absent and verified.
	 */
	private static function remove_legacy_sensitive_unlock_state( string $installed ): bool {
		if ( version_compare( $installed, '1.0.19', '>=' ) ) {
			return true;
		}
		try {
			global $wpdb;
			Db::clear_error();
			$deleted = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE meta_key = %s',
					$wpdb->usermeta,
					'clm_sensitive_failure_state'
				)
			);
			if ( false === $deleted || Db::has_error() ) {
				return false;
			}
			Db::clear_error();
			$remaining = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE meta_key = %s',
					$wpdb->usermeta,
					'clm_sensitive_failure_state'
				)
			);
			return ! Db::has_error() && is_numeric( $remaining ) && 0 === (int) $remaining;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Widen Group Overseer devices and pending pairings to the 1.0.46 scope set.
	 *
	 * Before 1.0.46 a Group Overseer device carried exactly session:self and
	 * territories:cards:read. Binding checks compare scope lists exactly, so
	 * those rows would otherwise fail every request until re-paired. Only rows
	 * holding that exact legacy set are rewritten; each request still re-verifies
	 * the holder's current territory role.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a verifiably empty install.
	 */
	private static function migrate_group_overseer_device_scopes( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.46', '>=' ) ) {
			return true;
		}
		global $wpdb;
		$legacy  = 'session:self territories:cards:read';
		$current = 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write';
		$now     = current_time( 'mysql', true );
		Db::clear_error();
		$grants = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET scopes = %s WHERE mode = %s AND scopes = %s AND consumed_at IS NULL AND revoked_at IS NULL',
				self::table( 'mobile_pairing_grants' ),
				$current,
				'admin',
				$legacy
			)
		);
		if ( false === $grants || Db::has_error() ) {
			return false;
		}
		Db::clear_error();
		$devices = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET scopes = %s, updated_at = %s WHERE mode = %s AND scopes = %s AND revoked_at IS NULL',
				self::table( 'mobile_devices' ),
				$current,
				$now,
				'admin',
				$legacy
			)
		);
		return false !== $devices && ! Db::has_error();
	}

	/**
	 * Stop the logins of phones and web apps that are already connected from expiring.
	 *
	 * Before schema 1.0.60 a login ended 30 days after its last renewal. Logins
	 * now last until they are disconnected (Mobile::LOGIN_NEVER_EXPIRES), so
	 * every live login gets that expiry, and so does an open window in which a
	 * phone that lost a renewal's answer may renew again. Disconnected and
	 * already expired logins stay as they are.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a verifiably empty install.
	 */
	private static function extend_mobile_logins( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.60', '>=' ) ) {
			return true;
		}
		global $wpdb;
		$now = current_time( 'mysql', true );
		Db::clear_error();
		$logins = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET refresh_expires_at = %s, updated_at = %s WHERE revoked_at IS NULL AND refresh_expires_at >= %s',
				self::table( 'mobile_devices' ),
				Mobile::LOGIN_NEVER_EXPIRES,
				$now,
				$now
			)
		);
		if ( false === $logins || Db::has_error() ) {
			return false;
		}
		Db::clear_error();
		$recoveries = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET refresh_recovery_until = %s WHERE revoked_at IS NULL AND refresh_recovery_until >= %s',
				self::table( 'mobile_devices' ),
				Mobile::LOGIN_NEVER_EXPIRES,
				$now
			)
		);
		return false !== $recoveries && ! Db::has_error();
	}

	/**
	 * Schema 1.0.69: existing Web Push subscriptions keep their assignment choice for the inbox.
	 *
	 * The notify_inbox column arrives with DEFAULT 1, which would start inbox
	 * pushes for someone who had turned assignment alerts off. Every row that
	 * exists at this step predates the column (plugin services stay paused
	 * until the upgrade finishes), so the inbox choice is copied from the
	 * assignment choice once, in the 1.0.69 step only. A retry of an
	 * unfinished upgrade copies the same values again.
	 *
	 * @param string $installed     Persisted schema version before this upgrade.
	 * @param bool   $fresh_install Whether this is a new installation.
	 */
	private static function copy_inbox_push_choice( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.69', '>=' ) ) {
			return true;
		}
		global $wpdb;
		Db::clear_error();
		$copied = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET notify_inbox = notify_assignments',
				self::table( 'web_push_subscriptions' )
			)
		);
		return false !== $copied && ! Db::has_error();
	}

	/**
	 * Schema 1.0.74: initialize notify_reports from each existing subscription's
	 * notify_assignments choice once on upgrade.
	 *
	 * @param string $installed     Persisted schema version before this upgrade.
	 * @param bool   $fresh_install Whether this is a new installation.
	 */
	private static function copy_reports_push_choice( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.74', '>=' ) ) {
			return true;
		}
		global $wpdb;
		Db::clear_error();
		$copied = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET notify_reports = notify_assignments',
				self::table( 'web_push_subscriptions' )
			)
		);
		return false !== $copied && ! Db::has_error();
	}

	/**
	 * Schema 1.0.70: backfill shepherding_call_households for pre-1.0.70 calls.
	 *
	 * @param string $installed     Persisted schema version before this upgrade.
	 * @param bool   $fresh_install Whether this is a new installation.
	 */
	private static function migrate_shepherding_call_households( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.70', '>=' ) ) {
			return true;
		}
		global $wpdb;
		Db::clear_error();
		$migrated = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (id, call_id, participant_id) SELECT UUID(), c.id, c.household_participant_id FROM %i c LEFT JOIN %i h ON h.call_id = c.id WHERE h.id IS NULL AND c.household_participant_id <> ''",
				self::table( 'shepherding_call_households' ),
				self::table( 'shepherding_calls' ),
				self::table( 'shepherding_call_households' )
			)
		);
		return false !== $migrated && ! Db::has_error();
	}

	/**
	 * Schema 1.0.73: give continuous auxiliary pioneers already ticked a start month.
	 *
	 * Pioneer hours opens a continuous auxiliary pioneer's months from the
	 * month the service began, kept in participants.continuous_auxiliary_since
	 * from this version on. Someone ticked earlier through an approved
	 * application gets the month of the latest such application (never later
	 * than this month): the application itself is deleted two years after it
	 * was answered, and the start must outlive it. Someone ticked by hand in
	 * WordPress has no recorded start, so they get the month of this upgrade,
	 * in the congregation's time: months before it are not opened. Only rows
	 * without a start are written, so a retry of an unfinished upgrade
	 * changes nothing that was set.
	 *
	 * @param string $installed     Persisted schema version before this upgrade.
	 * @param bool   $fresh_install Whether this is a new installation.
	 */
	private static function backfill_continuous_auxiliary_since( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.73', '>=' ) ) {
			return true;
		}
		global $wpdb;
		Db::clear_error();
		$this_month   = (int) current_datetime()->format( 'Ym' );
		$participants = self::table( 'participants' );
		$applications = self::table( 'auxiliary_pioneer_applications' );
		$applied      = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i AS p SET p.continuous_auxiliary_since = (SELECT LEAST(MAX(a.year * 100 + a.month), %d) FROM %i AS a WHERE a.participant_id = p.id AND a.status = 'approved' AND a.continuous = 1 AND a.continuous_applied_at IS NOT NULL) WHERE p.is_continuous_auxiliary = 1 AND p.continuous_auxiliary_since IS NULL AND EXISTS (SELECT 1 FROM %i AS b WHERE b.participant_id = p.id AND b.status = 'approved' AND b.continuous = 1 AND b.continuous_applied_at IS NOT NULL)",
				$participants,
				$this_month,
				$applications,
				$applications
			)
		);
		if ( false === $applied || Db::has_error() ) {
			return false;
		}
		$filled = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET continuous_auxiliary_since = %d WHERE is_continuous_auxiliary = 1 AND continuous_auxiliary_since IS NULL',
				$participants,
				$this_month
			)
		);
		return false !== $filled && ! Db::has_error();
	}

	/**
	 * Schema 1.0.76: backfill opaque request_id on existing unread request notifications.
	 *
	 * Unread publisher_request and territory_request rows written before 1.0.76
	 * stored requestId only inside payload_encrypted. Copying the opaque UUID
	 * into the indexed request_id column avoids decrypting unread rows on every
	 * background inbox version poll. Only rows with request_id IS NULL are
	 * updated, so rerunning an interrupted upgrade is idempotent.
	 *
	 * @param string $installed     Persisted schema version before this upgrade.
	 * @param bool   $fresh_install Whether this is a new installation.
	 */
	private static function backfill_notification_request_ids( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.76', '>=' ) || ! Crypto::is_configured() ) {
			return true;
		}
		global $wpdb;
		$table    = self::table( 'notifications' );
		$after_id = '';
		do {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, payload_encrypted FROM %i WHERE read_at IS NULL AND request_id IS NULL AND kind IN (%s, %s) AND id > %s ORDER BY id ASC LIMIT 500',
					$table,
					\CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST,
					\CLM\OverseerSuite\Domain\Notifications::TERRITORY_REQUEST,
					$after_id
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				return false;
			}
			$batch_count = count( $rows );
			foreach ( $rows as $row ) {
				$id = (string) ( $row['id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}
				$after_id = $id;
				$envelope = (string) ( $row['payload_encrypted'] ?? '' );
				if ( '' === $envelope ) {
					continue;
				}
				try {
					$payload = \CLM\OverseerSuite\Domain\Security::decrypt_json(
						$envelope,
						\CLM\OverseerSuite\Domain\Notifications::AEAD_PURPOSE,
						$id,
						null
					);
				} catch ( \Throwable ) {
					continue;
				}
				$request_id = $payload['requestId'] ?? null;
				if ( ! is_string( $request_id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $request_id ) ) {
					continue;
				}
				Db::clear_error();
				$updated = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET request_id = %s WHERE id = %s AND request_id IS NULL',
						$table,
						$request_id,
						$id
					)
				);
				if ( false === $updated || Db::has_error() ) {
					return false;
				}
			}
		} while ( 500 === $batch_count );
		return true;
	}

	/**
	 * Turn the single "congregation sharing the hall" into the hall's list.
	 *
	 * Before schema 1.0.63 the hall rota knew one other congregation: its
	 * name was the hallSharedCongregation setting, and a hall_duties row with
	 * group_id NULL meant that congregation's week. Now the
	 * hallCongregations setting lists up to four, each with a stable ID, and
	 * a row names its congregation in congregation_id. The old name becomes
	 * the first entry (ID 1), or "Other congregation" when weeks were saved
	 * without a name, and those rows become its weeks; rows with a group stay
	 * that group's. The old setting is then removed. It can run again safely:
	 * an existing list is kept and only rows with neither holder are moved.
	 * An existing empty list (a Settings save while this upgrade was deferred
	 * for another reason) gets the same entry when such rows remain, with an
	 * ID above every one given out, so the upgrade is never stuck.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a verifiably empty install.
	 */
	private static function migrate_hall_congregations( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.63', '>=' ) ) {
			return true;
		}
		global $wpdb;
		$settings = self::table( 'settings' );
		$duties   = self::table( 'hall_duties' );
		try {
			Db::transaction(
				static function () use ( $wpdb, $settings, $duties ): void {
					Db::clear_error();
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT setting_key, setting_value FROM %i WHERE setting_key IN (%s, %s, %s) FOR UPDATE',
							$settings,
							'hallSharedCongregation',
							'hallCongregations',
							'hallCongregationLastId'
						),
						ARRAY_A
					);
					if ( ! is_array( $rows ) || Db::has_error() ) {
						throw new \RuntimeException( 'The hall settings could not be read.' );
					}
					$stored = array_column( $rows, 'setting_value', 'setting_key' );
					Db::clear_error();
					$orphans = $wpdb->get_var(
						$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_id IS NULL AND congregation_id IS NULL', $duties )
					);
					if ( null === $orphans || Db::has_error() ) {
						throw new \RuntimeException( 'The hall cleaning plan could not be read.' );
					}
					$list = null;
					if ( isset( $stored['hallCongregations'] ) ) {
						$list = json_decode( (string) $stored['hallCongregations'], true );
						if ( ! is_array( $list ) ) {
							throw new \RuntimeException( 'The hall congregations setting is unreadable.' );
						}
					}
					if ( null === $list || ( array() === $list && (int) $orphans > 0 ) ) {
						$name = isset( $stored['hallSharedCongregation'] ) ? json_decode( (string) $stored['hallSharedCongregation'], true ) : '';
						$name = trim( is_string( $name ) ? $name : '' );
						if ( '' === $name && (int) $orphans > 0 ) {
							$name = 'Other congregation';
						}
						$last    = isset( $stored['hallCongregationLastId'] ) ? json_decode( (string) $stored['hallCongregationLastId'], true ) : 0;
						$list    = '' === $name ? array() : array(
							array(
								'id'   => min( ( is_int( $last ) && $last > 0 ? $last : 0 ) + 1, \CLM\OverseerSuite\Domain\Congregation_Profile::MAX_HALL_CONGREGATION_ID ),
								'name' => $name,
							),
						);
						$encoded = Settings::stored_json( $list );
						Db::clear_error();
						$saved = $wpdb->query(
							$wpdb->prepare(
								'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by) VALUES (%s, %s, 0, NULL, %s, 0) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
								$settings,
								'hallCongregations',
								$encoded,
								gmdate( 'Y-m-d H:i:s' )
							)
						);
						if ( ! in_array( $saved, array( 1, 2 ), true ) || Db::has_error() ) {
							throw new \RuntimeException( 'The hall congregations could not be saved.' );
						}
					}
					$first = $list[0]['id'] ?? null;
					if ( (int) $orphans > 0 ) {
						if ( ! is_int( $first ) ) {
							throw new \RuntimeException( 'The shared weeks have no congregation to move to.' );
						}
						Db::clear_error();
						$moved = $wpdb->query(
							$wpdb->prepare(
								'UPDATE %i SET congregation_id = %d WHERE group_id IS NULL AND congregation_id IS NULL',
								$duties,
								$first
							)
						);
						if ( false === $moved || Db::has_error() ) {
							throw new \RuntimeException( 'The shared weeks could not be moved.' );
						}
					}
					Db::clear_error();
					$removed = $wpdb->query(
						$wpdb->prepare( 'DELETE FROM %i WHERE setting_key = %s', $settings, 'hallSharedCongregation' )
					);
					if ( false === $removed || Db::has_error() ) {
						throw new \RuntimeException( 'The old hall setting could not be removed.' );
					}
					if (
						false === Audit::log(
							'hall_duties.congregations_migrated',
							'hall_duties',
							'congregations',
							null,
							'success',
							array(
								'congregations' => count( $list ),
								'sharedDuties'  => (int) $orphans,
							)
						)
					) {
						throw new \RuntimeException( 'The hall migration could not be audited.' );
					}
				}
			);
		} catch ( \Throwable ) {
			return false;
		}
		return true;
	}

	/**
	 * Move the Territory servant special duty to the publisher record.
	 *
	 * Before schema 1.0.61 a territory servant was a special-duty row on a
	 * WordPress account. It is now a tick on the publisher (participant)
	 * record. A duty row granted nothing unless the account also held exactly
	 * one Congregation Assistant role, every active group and an active
	 * publisher link, and rows were not removed when that stopped, so only
	 * rows that were valid at upgrade time tick the linked publisher (active,
	 * not past their last day, in an active group); each tick is audited so
	 * the Coordinator can review it. Then every duty row is removed. Public
	 * Talk Coordinator rows are left alone. It can run again safely: a ticked
	 * publisher is skipped and the rows are gone afterwards.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a verifiably empty install.
	 */
	private static function move_territory_servant_duty( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.61', '>=' ) ) {
			return true;
		}
		global $wpdb;
		try {
			Db::clear_error();
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT s.user_id, p.id participant_id, p.group_id, p.is_territory_servant
					 FROM %i s
					 INNER JOIN %i l ON l.wp_user_id = s.user_id
					 INNER JOIN %i p ON p.id = l.participant_id
					 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
					 WHERE s.assignment = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					 ORDER BY s.user_id',
					self::table( 'special_assignments' ),
					self::table( 'user_links' ),
					self::table( 'participants' ),
					self::table( 'groups' ),
					'territory_servant',
					current_datetime()->format( 'Y-m-d' )
				),
				ARRAY_A
			);
			if ( ! is_array( $candidates ) || Db::has_error() ) {
				return false;
			}
			$active = Access::verified_active_group_ids();
			foreach ( $candidates as $candidate ) {
				if ( ! is_array( $candidate ) || 1 === (int) ( $candidate['is_territory_servant'] ?? 0 ) ) {
					continue;
				}
				$user_id        = (int) ( $candidate['user_id'] ?? 0 );
				$participant_id = (string) ( $candidate['participant_id'] ?? '' );
				$group_id       = (int) ( $candidate['group_id'] ?? 0 );
				if ( ! self::territory_servant_duty_was_valid( $user_id, $participant_id, $active ) ) {
					continue;
				}
				Db::transaction(
					static function () use ( $wpdb, $user_id, $participant_id, $group_id ): void {
						$ticked = Db::assert_write(
							$wpdb->query(
								$wpdb->prepare(
									'UPDATE %i SET is_territory_servant = 1 WHERE id = %s AND is_territory_servant = 0',
									self::table( 'participants' ),
									$participant_id
								)
							),
							'A territory servant could not be ticked.'
						);
						if (
							1 === $ticked
							&& false === Audit::log(
								'participant.territory_servant_migrated',
								'participant',
								$participant_id,
								$group_id,
								'success',
								array(
									'assigned' => true,
									'userId'   => $user_id,
								)
							)
						) {
							throw new \RuntimeException( 'A migrated territory servant could not be audited.' );
						}
					}
				);
			}
		} catch ( \Throwable ) {
			return false;
		}
		Db::clear_error();
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE assignment = %s',
				self::table( 'special_assignments' ),
				'territory_servant'
			)
		);
		return false !== $removed && ! Db::has_error();
	}

	/**
	 * Whether an account's old Territory servant duty was in force at upgrade time.
	 *
	 * The rule the duty used: exactly one Congregation Assistant role, every
	 * active group, and an active link to this publisher.
	 *
	 * @param int    $user_id        WordPress user ID holding the duty row.
	 * @param string $participant_id The publisher linked to it.
	 * @param int[]  $active         Every active group, ascending.
	 * @throws \RuntimeException When the account's groups or link cannot be read safely.
	 */
	private static function territory_servant_duty_was_valid( int $user_id, string $participant_id, array $active ): bool {
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User || '' === $participant_id || array() === $active ) {
			return false;
		}
		$roles = array_intersect( Capabilities::plugin_roles(), array_map( 'strval', $user->roles ) );
		if ( 1 !== count( $roles ) || Access::verified_user_groups( $user_id ) !== $active ) {
			return false;
		}
		$link = \CLM\OverseerSuite\Domain\User_Links::active_for_user( $user_id );
		return is_array( $link ) && (string) ( $link['participantId'] ?? '' ) === $participant_id;
	}

	/**
	 * Revoke credentials that cannot satisfy the current mobile pairing policy.
	 *
	 * Version 1.0.19 revoked unbound grants and unbound administrator devices. The
	 * version 1.0.25 mode-bound v2 pairing migration also revoked legacy
	 * administrator devices and requires participant devices to carry the
	 * issuer-session fingerprint. Rows already upgraded to 1.0.25 satisfy that
	 * reviewed contract and must not be revoked again by later upgrades.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a verifiably empty install.
	 */
	private static function revoke_unbound_mobile_access( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.25', '>=' ) ) {
			return true;
		}
		try {
			global $wpdb;
			$now = current_time( 'mysql', true );
			Db::clear_error();
			$grants = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET revoked_at = %s WHERE issuer_session_hash IS NULL AND consumed_at IS NULL AND revoked_at IS NULL',
					self::table( 'mobile_pairing_grants' ),
					$now
				)
			);
			if ( false === $grants || Db::has_error() ) {
				return false;
			}
			Db::clear_error();
			$devices = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET revoked_at = %s, updated_at = %s WHERE (mode = %s OR issuer_session_hash IS NULL) AND revoked_at IS NULL',
					self::table( 'mobile_devices' ),
					$now,
					$now,
					'admin'
				)
			);
			if ( false === $devices || Db::has_error() ) {
				return false;
			}
			Db::clear_error();
			$pending = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE issuer_session_hash IS NULL AND consumed_at IS NULL AND revoked_at IS NULL',
					self::table( 'mobile_pairing_grants' )
				)
			);
			if ( Db::has_error() || ! is_numeric( $pending ) || 0 !== (int) $pending ) {
				return false;
			}
			Db::clear_error();
			$active_incompatible = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE (mode = %s OR issuer_session_hash IS NULL) AND revoked_at IS NULL',
					self::table( 'mobile_devices' ),
					'admin'
				)
			);
			return ! Db::has_error() && is_numeric( $active_incompatible ) && 0 === (int) $active_incompatible;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Repair what dbDelta cannot, then verify every declared table contract.
	 *
	 * Core's dbDelta compares only a column's declared type token, so a change
	 * that leaves the type byte-identical -- relaxing NOT NULL, altering a
	 * DEFAULT, or converting a column-level charset or collation -- is silently
	 * skipped on an existing table while a fresh install gets the correct
	 * definition. Detecting that and stopping is not enough: it turns every such
	 * release into a production outage. Where the live column already agrees on
	 * type, length, sign and auto-increment, the difference is exactly the class
	 * an in-place MODIFY COLUMN can settle, so apply the reviewed contract and
	 * re-read before deciding to stop. Missing normal indexes are checked as well
	 * as unique indexes because they are part of the reviewed operational schema
	 * and a partial migration must remain retryable.
	 *
	 * @param string[] $statements Complete, trusted CREATE TABLE declarations.
	 */
	private static function ensure_schema_manifest( array $statements ): void {
		$manifest = self::schema_manifest_from_statements( $statements );
		if ( count( $manifest ) !== count( $statements ) ) {
			wp_die( esc_html__( 'The internal Congregation Assistant schema manifest is incomplete; activation or upgrade was stopped.', 'clm-overseer-suite' ) );
		}

		$report = self::compare_schema_manifest( $manifest );
		if ( null === $report ) {
			wp_die( esc_html__( 'The Congregation Assistant database schema could not be verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( array() !== $report['tables'] ) {
			wp_die( esc_html__( 'A required Congregation Assistant database table is missing or is not using InnoDB; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}

		if ( array() !== $report['repairable'] ) {
			self::repair_schema_columns( $report['repairable'] );
			$report = self::compare_schema_manifest( $manifest );
			if ( null === $report ) {
				wp_die( esc_html__( 'The Congregation Assistant database schema could not be verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
			}
			if ( array() !== $report['tables'] ) {
				wp_die( esc_html__( 'A required Congregation Assistant database table is missing or is not using InnoDB; the schema version was not advanced.', 'clm-overseer-suite' ) );
			}
		}

		if ( array() !== $report['columns'] ) {
			wp_die( esc_html__( 'A required Congregation Assistant database column is missing or has an invalid definition; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
		if ( array() !== $report['indexes'] ) {
			wp_die( esc_html__( 'A required Congregation Assistant database index is missing or invalid; the schema version was not advanced.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Report how the live database differs from the reviewed declaration.
	 *
	 * Read-only and side-effect free, so an operator or release pipeline can ask
	 * whether the next upgrade will apply before installing it on a live site.
	 *
	 * @return list<string> Human-readable mismatches; empty when the schema agrees.
	 */
	public static function schema_mismatches(): array {
		$statements = self::schema_statements();
		$manifest   = self::schema_manifest_from_statements( $statements );
		if ( count( $manifest ) !== count( $statements ) ) {
			return array( 'The internal schema manifest is incomplete; a declared table could not be parsed.' );
		}

		$report = self::compare_schema_manifest( $manifest );
		if ( null === $report ) {
			return array( 'The live database schema could not be read.' );
		}
		return array_merge( $report['tables'], $report['columns'], $report['indexes'] );
	}

	/**
	 * Compare the parsed contract against live information-schema metadata.
	 *
	 * @param array<string,array{engine:string,columns:string[],columnContracts:array<string,array<string,mixed>>,indexes:array<string,array{unique:bool,columns:string[]}>}> $manifest Parsed schema manifest.
	 *
	 * @return array{tables:list<string>,columns:list<string>,indexes:list<string>,repairable:list<array{table:string,column:string,columnType:string,contract:array<string,mixed>}>}|null
	 *         Mismatch report, or null when the metadata could not be read.
	 */
	private static function compare_schema_manifest( array $manifest ): ?array {
		global $wpdb;

		$mariadb_column_defaults = self::information_schema_uses_mariadb_column_defaults();
		$report                  = array(
			'tables'     => array(),
			'columns'    => array(),
			'indexes'    => array(),
			'repairable' => array(),
		);

		foreach ( $manifest as $table => $requirements ) {
			Db::clear_error();
			$table_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
					$table
				),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				return null;
			}
			if ( null === $table_row ) {
				$report['tables'][] = $table . ' is missing.';
				continue;
			}
			if (
				! is_array( $table_row )
				|| ! array_key_exists( 'TABLE_NAME', $table_row )
				|| ! array_key_exists( 'ENGINE', $table_row )
				|| ! is_string( $table_row['TABLE_NAME'] )
				|| $table !== $table_row['TABLE_NAME']
				|| ( null !== $table_row['ENGINE'] && ( ! is_string( $table_row['ENGINE'] ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table_row['ENGINE'] ) ) )
			) {
				return null;
			}
			if ( ! is_string( $table_row['ENGINE'] ) || 0 !== strcasecmp( $requirements['engine'], $table_row['ENGINE'] ) ) {
				$report['tables'][] = $table . ' is not using the required InnoDB storage engine.';
				continue;
			}

			Db::clear_error();
			$column_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
					$table
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $column_rows ) || array() === $column_rows ) {
				return null;
			}
			$actual_columns = array();
			foreach ( $column_rows as $row ) {
				if ( ! is_array( $row ) || ! self::schema_column_metadata_is_valid( $row ) ) {
					return null;
				}
				$name = $row['COLUMN_NAME'];
				if ( isset( $actual_columns[ $name ] ) ) {
					return null;
				}
				$actual_columns[ $name ] = $row;
			}

			foreach ( $requirements['columnContracts'] as $name => $expected ) {
				$actual = $actual_columns[ $name ] ?? null;
				if ( ! is_array( $actual ) ) {
					$report['columns'][] = $table . '.' . $name . ' is missing.';
					continue;
				}
				if ( self::column_contract_matches( $actual, $expected, $mariadb_column_defaults ) ) {
					continue;
				}
				$report['columns'][] = $table . '.' . $name . ' does not match its declared definition.';
				$column_type         = self::repairable_column_type( $actual, $expected );
				if ( null !== $column_type ) {
					$report['repairable'][] = array(
						'table'      => $table,
						'column'     => $name,
						'columnType' => $column_type,
						'contract'   => $expected,
					);
				}
			}

			Db::clear_error();
			$index_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, COLLATION, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX',
					$table
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $index_rows ) ) {
				return null;
			}
			$expected_index_names = array_fill_keys( array_map( 'strtolower', array_keys( $requirements['indexes'] ) ), true );
			$actual_indexes       = array();
			foreach ( $index_rows as $row ) {
				if (
					! is_array( $row )
					|| ! array_key_exists( 'INDEX_NAME', $row )
					|| ! is_string( $row['INDEX_NAME'] )
					|| '' === $row['INDEX_NAME']
				) {
					return null;
				}
				$name = strtolower( $row['INDEX_NAME'] );
				if ( ! isset( $expected_index_names[ $name ] ) ) {
					continue;
				}
				if ( ! self::schema_index_metadata_is_valid( $row ) ) {
					return null;
				}
				if ( ! isset( $actual_indexes[ $name ] ) ) {
					$actual_indexes[ $name ] = array(
						'unique'  => 0 === (int) $row['NON_UNIQUE'],
						'columns' => array(),
						'valid'   => true,
					);
				}
				if (
					( 0 === (int) $row['NON_UNIQUE'] ) !== $actual_indexes[ $name ]['unique']
					|| count( $actual_indexes[ $name ]['columns'] ) + 1 !== (int) $row['SEQ_IN_INDEX']
				) {
					return null;
				}
				if (
					null !== $row['SUB_PART']
					|| 'A' !== strtoupper( (string) $row['COLLATION'] )
					|| 'BTREE' !== strtoupper( $row['INDEX_TYPE'] )
				) {
					$actual_indexes[ $name ]['valid'] = false;
				}
				$actual_indexes[ $name ]['columns'][] = $row['COLUMN_NAME'];
			}

			foreach ( $requirements['indexes'] as $name => $expected ) {
				$actual = $actual_indexes[ strtolower( $name ) ] ?? null;
				if (
					! is_array( $actual )
					|| true !== $actual['valid']
					|| $expected['unique'] !== $actual['unique']
					|| $expected['columns'] !== $actual['columns']
				) {
					$report['indexes'][] = $table . '.' . $name . ' is missing or has an invalid definition.';
				}
			}
		}

		return $report;
	}

	/**
	 * Validate one information-schema column row before using it as evidence.
	 *
	 * @param array<string,mixed> $row Selected information-schema column fields.
	 * @return bool Whether the metadata row has the complete expected shape.
	 */
	private static function schema_column_metadata_is_valid( array $row ): bool {
		$required = array(
			'COLUMN_NAME',
			'DATA_TYPE',
			'COLUMN_TYPE',
			'CHARACTER_MAXIMUM_LENGTH',
			'NUMERIC_PRECISION',
			'NUMERIC_SCALE',
			'IS_NULLABLE',
			'COLUMN_DEFAULT',
			'CHARACTER_SET_NAME',
			'COLLATION_NAME',
			'EXTRA',
		);
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return false;
			}
		}
		if (
			! is_string( $row['COLUMN_NAME'] )
			|| '' === $row['COLUMN_NAME']
			|| ! is_string( $row['DATA_TYPE'] )
			|| '' === $row['DATA_TYPE']
			|| ! is_string( $row['COLUMN_TYPE'] )
			|| '' === $row['COLUMN_TYPE']
			|| ! is_string( $row['IS_NULLABLE'] )
			|| ! in_array( strtoupper( $row['IS_NULLABLE'] ), array( 'YES', 'NO' ), true )
			|| ! is_string( $row['EXTRA'] )
			|| ( null !== $row['COLUMN_DEFAULT'] && ! is_string( $row['COLUMN_DEFAULT'] ) )
		) {
			return false;
		}
		foreach ( array( 'CHARACTER_MAXIMUM_LENGTH', 'NUMERIC_PRECISION', 'NUMERIC_SCALE' ) as $field ) {
			if ( ! self::schema_metadata_integer_is_valid( $row[ $field ] ) ) {
				return false;
			}
		}
		foreach ( array( 'CHARACTER_SET_NAME', 'COLLATION_NAME' ) as $field ) {
			if ( null !== $row[ $field ] && ( ! is_string( $row[ $field ] ) || '' === $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate one expected information-schema index row.
	 *
	 * @param array<string,mixed> $row Selected information-schema index fields.
	 * @return bool Whether the metadata row has the complete expected shape.
	 */
	private static function schema_index_metadata_is_valid( array $row ): bool {
		foreach ( array( 'INDEX_NAME', 'NON_UNIQUE', 'SEQ_IN_INDEX', 'COLUMN_NAME', 'SUB_PART', 'COLLATION', 'INDEX_TYPE' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return false;
			}
		}
		return is_string( $row['INDEX_NAME'] )
			&& '' !== $row['INDEX_NAME']
			&& in_array( $row['NON_UNIQUE'], array( 0, 1, '0', '1' ), true )
			&& self::schema_metadata_integer_is_valid( $row['SEQ_IN_INDEX'], false )
			&& is_string( $row['COLUMN_NAME'] )
			&& '' !== $row['COLUMN_NAME']
			&& self::schema_metadata_integer_is_valid( $row['SUB_PART'] )
			&& ( null === $row['COLLATION'] || ( is_string( $row['COLLATION'] ) && in_array( strtoupper( $row['COLLATION'] ), array( 'A', 'D' ), true ) ) )
			&& is_string( $row['INDEX_TYPE'] )
			&& 1 === preg_match( '/^[A-Za-z0-9_]+$/', $row['INDEX_TYPE'] );
	}

	/**
	 * Validate an integer-shaped information-schema scalar.
	 *
	 * @param mixed $value          Metadata scalar.
	 * @param bool  $nullable       Whether null is accepted.
	 * @return bool Whether the scalar is a non-negative integer, or positive when required.
	 */
	private static function schema_metadata_integer_is_valid( mixed $value, bool $nullable = true ): bool {
		if ( null === $value ) {
			return $nullable;
		}
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return false;
		}
		if ( is_string( $value ) && ( 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/', $value ) || (string) (int) $value !== $value ) ) {
			return false;
		}
		$integer = (int) $value;
		return $nullable ? $integer >= 0 : $integer > 0;
	}

	/**
	 * Decide whether one column difference is safe to settle with MODIFY COLUMN.
	 *
	 * Only the attributes dbDelta never compares may differ. Everything that
	 * changes the stored representation -- data type, length, precision, sign,
	 * auto-increment -- must already agree, because dbDelta does emit a full
	 * CHANGE COLUMN whenever the declared type token moves, and rewriting a
	 * populated column here would be an unreviewed data conversion.
	 *
	 * @param array<string,mixed> $actual   Information-schema row.
	 * @param array<string,mixed> $expected Parsed column contract.
	 *
	 * @return string|null The live column type to preserve, or null when unsafe.
	 */
	private static function repairable_column_type( array $actual, array $expected ): ?string {
		if ( true === $expected['autoIncrement'] || '' !== (string) ( $actual['EXTRA'] ?? '' ) ) {
			return null;
		}
		if ( strtolower( (string) ( $actual['DATA_TYPE'] ?? '' ) ) !== $expected['dataType'] ) {
			return null;
		}
		if ( ( 1 === preg_match( '/\bunsigned\b/i', (string) ( $actual['COLUMN_TYPE'] ?? '' ) ) ) !== $expected['unsigned'] ) {
			return null;
		}
		if ( null !== $expected['characterLength'] && (int) ( $actual['CHARACTER_MAXIMUM_LENGTH'] ?? -1 ) !== $expected['characterLength'] ) {
			return null;
		}
		if ( null !== $expected['numericPrecision'] && (int) ( $actual['NUMERIC_PRECISION'] ?? -1 ) !== $expected['numericPrecision'] ) {
			return null;
		}
		if ( null !== $expected['numericScale'] && (int) ( $actual['NUMERIC_SCALE'] ?? -1 ) !== $expected['numericScale'] ) {
			return null;
		}

		// The live type is reused verbatim so the repair never reintroduces an
		// integer display width that a newer MySQL has already dropped.
		$column_type = strtolower( trim( (string) ( $actual['COLUMN_TYPE'] ?? '' ) ) );
		if ( 1 !== preg_match( '/^[a-z]+(?:\(\d+(?:,\d+)?\))?(?: unsigned)?(?: zerofill)?$/', $column_type ) ) {
			return null;
		}
		if ( null !== $expected['characterSet'] && 1 !== preg_match( '/^[a-z0-9_]+$/', $expected['characterSet'] ) ) {
			return null;
		}
		if ( null !== $expected['collation'] && 1 !== preg_match( '/^[a-z0-9_]+$/', $expected['collation'] ) ) {
			return null;
		}
		if ( null !== $expected['defaultSql'] && 1 !== preg_match( '/^(?:\'(?:\'\'|[^\'])*\'|-?\d+(?:\.\d+)?)$/', $expected['defaultSql'] ) ) {
			return null;
		}
		return $column_type;
	}

	/**
	 * Apply the reviewed contract to columns dbDelta declined to change.
	 *
	 * @param list<array{table:string,column:string,columnType:string,contract:array<string,mixed>}> $repairs Verified-safe column repairs.
	 */
	private static function repair_schema_columns( array $repairs ): void {
		global $wpdb;

		foreach ( $repairs as $repair ) {
			$contract   = $repair['contract'];
			$definition = $repair['columnType'];
			if ( null !== $contract['characterSet'] ) {
				$definition .= ' CHARACTER SET ' . $contract['characterSet'];
			}
			if ( null !== $contract['collation'] ) {
				$definition .= ' COLLATE ' . $contract['collation'];
			}
			$definition .= true === $contract['nullable'] ? ' NULL' : ' NOT NULL';
			if ( null !== $contract['defaultSql'] ) {
				$definition .= ' DEFAULT ' . $contract['defaultSql'];
			}

			// The table and column names are identifier placeholders. The trailing
			// definition cannot be a placeholder because MySQL parses a column type
			// at prepare time, so it is rebuilt only from the reviewed declaration
			// and the live column type, each matched against a strict pattern in
			// repairable_column_type() before it reaches this point.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Definition assembled from validated schema metadata, never from request input.
			$statement = $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN %i ' . $definition, $repair['table'], $repair['column'] );

			Db::clear_error();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$altered = $wpdb->query( $statement );
			if ( false === $altered || Db::has_error() ) {
				wp_die( esc_html__( 'A Congregation Assistant database column could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
			}
		}
	}

	/**
	 * Build a deterministic verification manifest from the same reviewed SQL
	 * declarations passed to dbDelta, avoiding a second hand-maintained schema.
	 *
	 * @param string[] $statements Reviewed dbDelta CREATE TABLE statements.
	 *
	 * @return array<string,array{engine:string,columns:string[],columnContracts:array<string,array{dataType:string,characterLength:?int,numericPrecision:?int,numericScale:?int,nullable:bool,default:?string,defaultSql:?string,unsigned:bool,autoIncrement:bool,characterSet:?string,collation:?string}>,indexes:array<string,array{unique:bool,columns:string[]}>}>
	 */
	private static function schema_manifest_from_statements( array $statements ): array {
		$manifest = array();
		foreach ( $statements as $statement ) {
			if ( 1 !== preg_match( '/^CREATE TABLE\s+([A-Za-z0-9_]+)\s*\(/i', trim( $statement ), $table_match ) ) {
				continue;
			}
			$table = $table_match[1];
			$open  = strpos( $statement, '(' );
			$close = strrpos( $statement, ')' );
			if ( false === $open || false === $close || $close <= $open ) {
				continue;
			}
			$body            = substr( $statement, $open + 1, $close - $open - 1 );
			$table_options   = substr( $statement, $close + 1 );
			$table_engine    = null;
			$table_charset   = null;
			$table_collation = null;
			if ( 1 === preg_match( '/\bENGINE\s*=\s*([A-Za-z0-9_]+)/i', $table_options, $engine_match ) ) {
				$table_engine = $engine_match[1];
			}
			if ( 1 === preg_match( '/(?:DEFAULT\s+)?CHARACTER\s+SET\s+([A-Za-z0-9_]+)/i', $table_options, $charset_match ) ) {
				$table_charset = strtolower( $charset_match[1] );
			}
			if ( 1 === preg_match( '/\bCOLLATE\s+([A-Za-z0-9_]+)/i', $table_options, $collation_match ) ) {
				$table_collation = strtolower( $collation_match[1] );
			}
			$columns          = array();
			$column_contracts = array();
			$unparsed         = array();
			$body_lines       = preg_split( '/\R/', $body );
			foreach ( is_array( $body_lines ) ? $body_lines : array() as $line ) {
				$trimmed = trim( $line );
				if ( '' === $trimmed ) {
					continue;
				}
				// Index declarations are collected separately below. A column whose
				// name merely starts with one of these words, such as key_id, is not
				// matched because the word boundary requires a non-word character.
				if ( 1 === preg_match( '/^(?:PRIMARY\s+KEY|UNIQUE\s+KEY|KEY|CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $trimmed ) ) {
					continue;
				}
				// A back-quoted name is valid in a dbDelta declaration and is required
				// for a reserved word, so an unverifiable column can never be created
				// by quoting it. Anything left unrecognised drops the whole table out
				// of the manifest and stops activation rather than going unchecked.
				if ( 1 !== preg_match( '/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+([A-Za-z]+)(?:\(([^)]*)\))?(.*?)(?:,\s*)?$/', $line, $column_match ) ) {
					$unparsed[] = $trimmed;
					continue;
				}
				$name              = $column_match[1];
				$data_type         = strtolower( $column_match[2] );
				$type_arguments    = array_values( array_map( 'trim', explode( ',', (string) $column_match[3] ) ) );
				$attributes        = (string) $column_match[4];
				$character_length  = in_array( $data_type, array( 'char', 'varchar' ), true ) && isset( $type_arguments[0] ) && is_numeric( $type_arguments[0] )
					? (int) $type_arguments[0]
					: null;
				$numeric_precision = 'decimal' === $data_type && isset( $type_arguments[0] ) && is_numeric( $type_arguments[0] )
					? (int) $type_arguments[0]
					: null;
				$numeric_scale     = 'decimal' === $data_type && isset( $type_arguments[1] ) && is_numeric( $type_arguments[1] )
					? (int) $type_arguments[1]
					: null;
				$default           = null;
				$default_sql       = null;
				if ( 1 === preg_match( '/\bDEFAULT\s+(\'(?:\'\'|[^\'])*\'|[^\s,]+)(?=\s|,|$)/i', $attributes, $default_match ) ) {
					// Keep the declared literal verbatim so a repair can replay it
					// without re-quoting. An explicit DEFAULT NULL carries no literal
					// because omitting the clause is what actually clears a default.
					$default_sql = trim( $default_match[1] );
					$default     = self::normalize_column_default( $default_sql, true );
					if ( null === $default ) {
						$default_sql = null;
					}
				}
				$is_character  = in_array( $data_type, array( 'char', 'varchar', 'text', 'longtext' ), true );
				$character_set = $is_character ? $table_charset : null;
				$collation     = $is_character ? $table_collation : null;
				if ( 1 === preg_match( '/\bCHARACTER\s+SET\s+([A-Za-z0-9_]+)/i', $attributes, $column_charset_match ) ) {
					$character_set = strtolower( $column_charset_match[1] );
				}
				if ( 1 === preg_match( '/\bCOLLATE\s+([A-Za-z0-9_]+)/i', $attributes, $column_collation_match ) ) {
					$collation = strtolower( $column_collation_match[1] );
				}

				$columns[]                 = $name;
				$column_contracts[ $name ] = array(
					'dataType'         => $data_type,
					'characterLength'  => $character_length,
					'numericPrecision' => $numeric_precision,
					'numericScale'     => $numeric_scale,
					'nullable'         => 1 !== preg_match( '/\bNOT\s+NULL\b/i', $attributes ),
					'default'          => $default,
					'defaultSql'       => $default_sql,
					'unsigned'         => 1 === preg_match( '/\bUNSIGNED\b/i', $attributes ),
					'autoIncrement'    => 1 === preg_match( '/\bAUTO_INCREMENT\b/i', $attributes ),
					'characterSet'     => $character_set,
					'collation'        => $collation,
				);
			}

			$indexes = array();
			preg_match_all(
				'/^\s*(PRIMARY\s+KEY|UNIQUE\s+KEY|KEY)\s*(?:([A-Za-z0-9_]+)\s*)?\(([^)]+)\)/mi',
				$body,
				$index_matches,
				PREG_SET_ORDER
			);
			foreach ( $index_matches as $index_match ) {
				$kind = strtoupper( preg_replace( '/\s+/', ' ', trim( $index_match[1] ) ) ?? '' );
				$name = 'PRIMARY KEY' === $kind ? 'PRIMARY' : (string) $index_match[2];
				if ( '' === $name ) {
					continue;
				}
				$index_columns    = array_values(
					array_filter(
						array_map(
							static fn( string $column ): string => preg_replace( '/[^A-Za-z0-9_].*$/', '', trim( $column, " `\t\n\r\0\x0B" ) ) ?? '',
							explode( ',', $index_match[3] )
						)
					)
				);
				$indexes[ $name ] = array(
					'unique'  => in_array( $kind, array( 'PRIMARY KEY', 'UNIQUE KEY' ), true ),
					'columns' => $index_columns,
				);
			}

			if (
				$columns
				&& count( $column_contracts ) === count( $columns )
				&& $indexes
				&& array() === $unparsed
				&& is_string( $table_engine )
				&& 0 === strcasecmp( $table_engine, 'InnoDB' )
			) {
				$manifest[ $table ] = array(
					'engine'          => 'InnoDB',
					'columns'         => $columns,
					'columnContracts' => $column_contracts,
					'indexes'         => $indexes,
				);
			}
		}
		return $manifest;
	}

	/**
	 * Compare an information-schema column with its parsed contract.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                          $actual                  Information-schema row.
	 * @param array{dataType:string,characterLength:?int,numericPrecision:?int,numericScale:?int,nullable:bool,default:?string,defaultSql:?string,unsigned:bool,autoIncrement:bool,characterSet:?string,collation:?string} $expected                Parsed column contract.
	 * @param bool                                                                                                                                                                                                         $mariadb_column_defaults Whether MariaDB metadata quoting applies.
	 *
	 * @return bool Whether the actual column satisfies the contract.
	 */
	private static function column_contract_matches( array $actual, array $expected, bool $mariadb_column_defaults = false ): bool {
		if ( strtolower( (string) ( $actual['DATA_TYPE'] ?? '' ) ) !== $expected['dataType'] ) {
			return false;
		}
		if ( ( 'YES' === strtoupper( (string) ( $actual['IS_NULLABLE'] ?? '' ) ) ) !== $expected['nullable'] ) {
			return false;
		}
		if ( self::normalize_column_default( $actual['COLUMN_DEFAULT'] ?? null, false, $mariadb_column_defaults ) !== $expected['default'] ) {
			return false;
		}
		if ( ( 1 === preg_match( '/\bunsigned\b/i', (string) ( $actual['COLUMN_TYPE'] ?? '' ) ) ) !== $expected['unsigned'] ) {
			return false;
		}
		$actual_extra   = strtolower( trim( preg_replace( '/\s+/', ' ', (string) ( $actual['EXTRA'] ?? '' ) ) ?? '' ) );
		$expected_extra = $expected['autoIncrement'] ? 'auto_increment' : '';
		if ( $actual_extra !== $expected_extra ) {
			return false;
		}
		if ( null !== $expected['characterLength'] && (int) ( $actual['CHARACTER_MAXIMUM_LENGTH'] ?? -1 ) !== $expected['characterLength'] ) {
			return false;
		}
		if ( null !== $expected['numericPrecision'] && (int) ( $actual['NUMERIC_PRECISION'] ?? -1 ) !== $expected['numericPrecision'] ) {
			return false;
		}
		if ( null !== $expected['numericScale'] && (int) ( $actual['NUMERIC_SCALE'] ?? -1 ) !== $expected['numericScale'] ) {
			return false;
		}
		if ( null !== $expected['characterSet'] && strtolower( (string) ( $actual['CHARACTER_SET_NAME'] ?? '' ) ) !== $expected['characterSet'] ) {
			return false;
		}
		if ( null !== $expected['collation'] && strtolower( (string) ( $actual['COLLATION_NAME'] ?? '' ) ) !== $expected['collation'] ) {
			return false;
		}
		return true;
	}

	/**
	 * Detect MariaDB's quoted information-schema default representation.
	 *
	 * MariaDB exposes SQL NULL as the bare string "NULL" in COLUMN_DEFAULT and
	 * wraps literal string defaults in quotes. MySQL exposes SQL NULL as a real
	 * null value and literal strings without those wrapper quotes. The server
	 * identity therefore has to accompany the otherwise ambiguous bare value.
	 */
	private static function information_schema_uses_mariadb_column_defaults(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'db_server_info' ) ) {
			return false;
		}
		$server_info = $wpdb->db_server_info();
		return is_string( $server_info ) && false !== stripos( $server_info, 'mariadb' );
	}

	/**
	 * Normalize an information-schema or SQL declaration default value.
	 *
	 * @param mixed $value                   Raw column default.
	 * @param bool  $declaration             Whether the value came from a SQL declaration.
	 * @param bool  $mariadb_column_defaults Whether MariaDB metadata quoting applies.
	 *
	 * @return string|null Normalized default value.
	 */
	private static function normalize_column_default( mixed $value, bool $declaration = false, bool $mariadb_column_defaults = false ): ?string {
		if ( null === $value ) {
			return null;
		}
		$value = (string) $value;
		if ( $declaration && 0 === strcasecmp( $value, 'NULL' ) ) {
			return null;
		}
		if ( ! $declaration && $mariadb_column_defaults && 0 === strcasecmp( $value, 'NULL' ) ) {
			return null;
		}
		if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === $value[ strlen( $value ) - 1 ] ) {
			$value = str_replace( "''", "'", substr( $value, 1, -1 ) );
		}
		return $value;
	}

	/**
	 * Verify that every identifier used in joins or AEAD context is byte-exact.
	 * dbDelta is helpful for migrations but must not be trusted as proof that a
	 * collation alteration actually reached an existing table.
	 *
	 * @param array<string,string> $tables Plugin-owned table names.
	 */
	private static function ensure_exact_identifier_columns( array $tables ): void {
		global $wpdb;

		$columns = array(
			'user_links'                            => array( 'id', 'participant_id' ),
			'groups'                                => array( 'public_id', 'primary_participant_id', 'assistant_participant_id' ),
			'group_builder_plans'                   => array( 'public_id', 'key_id' ),
			'participants'                          => array( 'id', 'private_payload_key_id' ),
			'field_service_reports'                 => array( 'id', 'participant_id', 'private_payload_key_id', 'submitted_by_participant_id' ),
			'emergency_families'                    => array( 'id', 'private_payload_key_id' ),
			'emergency_family_members'              => array( 'id', 'family_id', 'participant_id' ),
			'emergency_invites'                     => array( 'id', 'family_id' ),
			'emergency_records'                     => array( 'id', 'family_id', 'key_id' ),
			'emergency_deletion_requests'           => array( 'id', 'family_id', 'record_id', 'key_id' ),
			'support_assignments'                   => array( 'id', 'meeting_week_id', 'participant_id' ),
			'support_revisions'                     => array( 'id', 'restored_from_revision_id' ),
			'support_revision_assignments'          => array( 'id', 'revision_id', 'assignment_id', 'meeting_week_id', 'participant_id' ),
			'service_schedule_assignments'          => array( 'id', 'slot_key', 'participant_id' ),
			'service_schedule_revisions'            => array( 'id', 'restored_from_revision_id' ),
			'service_schedule_revision_assignments' => array( 'id', 'revision_id', 'assignment_id', 'slot_key', 'participant_id' ),
			'field_service_meeting_arrangements'    => array( 'id', 'conductor_participant_id' ),
			'field_service_meeting_occurrences'     => array( 'id', 'arrangement_id', 'conductor_participant_id' ),
			'field_service_meeting_rotations'       => array( 'arrangement_id', 'participant_id' ),
			'field_service_meeting_group_turns'     => array( 'arrangement_id' ),
			'shepherding_calls'                     => array( 'id', 'household_participant_id' ),
			'shepherding_call_households'           => array( 'id', 'call_id', 'participant_id' ),
			'shepherding_call_visitors'             => array( 'id', 'call_id', 'participant_id' ),
			'shepherding_visit_skips'               => array( 'id', 'participant_id' ),
			'service_overseer_group_visits'         => array( 'id' ),
			'meeting_weeks'                         => array( 'id' ),
			'meeting_parts'                         => array( 'id', 'meeting_week_id' ),
			'assignments'                           => array( 'id', 'meeting_part_id', 'participant_id' ),
			'schedule_revisions'                    => array( 'id', 'meeting_week_id', 'restored_from_revision_id' ),
			'schedule_revision_assignments'         => array( 'id', 'revision_id', 'assignment_id', 'meeting_part_id', 'participant_id' ),
			'uploaded_schedules'                    => array( 'id' ),
			'congregation_events'                   => array( 'id' ),
			'public_talks'                          => array( 'id', 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id', 'speaker_payload_key_id', 'media_id', 'confirmation_key_id', 'outline_id', 'visiting_speaker_id' ),
			'public_talk_invites'                   => array( 'id', 'talk_id' ),
			'public_talk_outlines'                  => array( 'id' ),
			'public_talk_speaker_outlines'          => array( 'participant_id', 'outline_id' ),
			'public_talk_visiting_speakers'         => array( 'id' ),
			'public_talk_visiting_outlines'         => array( 'visiting_speaker_id', 'outline_id' ),
			'public_talk_away'                      => array( 'id', 'participant_id', 'outline_id' ),
			'watchtower_conductors'                 => array( 'id', 'participant_id' ),
			'public_talk_outline_suggestions'       => array( 'id', 'participant_id' ),
			'app_settings'                          => array( 'key_id' ),
			'territories'                           => array( 'id', 'key_id' ),
			'territory_map_cards'                   => array( 'territory_id', 'key_id' ),
			'territory_assignments'                 => array( 'id', 'territory_id', 'participant_id' ),
			'territory_requests'                    => array( 'id', 'territory_id', 'participant_id' ),
			'meeting_attendance'                    => array( 'id', 'in_person_participant_id', 'online_participant_id' ),
			'memorial_attendance'                   => array( 'id', 'in_person_participant_id', 'online_participant_id', 'partakers_participant_id' ),
			'branch_report_entries'                 => array( 'participant_id' ),
			'report_delegates'                      => array( 'id', 'delegate_participant_id', 'subject_participant_id' ),
			'announcements'                         => array( 'id', 'author_participant_id' ),
			'announcement_proposals'                => array( 'id', 'announcement_id', 'author_participant_id', 'revises' ),
			'public_talk_hosts'                     => array( 'talk_id', 'participant_id' ),
			'assignment_notices'                    => array( 'id', 'participant_id', 'assignment_id' ),
			'notifications'                         => array( 'id', 'recipient_participant_id', 'subject_participant_id', 'request_id' ),
			'territory_allocation_cycles'           => array( 'id', 'territory_id', 'source_revision', 'key_id' ),
			'territory_sync_runs'                   => array( 'id' ),
			'congregation_boundaries'               => array( 'id', 'key_id' ),
			'audit_log'                             => array( 'request_id' ),
			'public_sessions'                       => array( 'id', 'invite_id', 'target_id' ),
			'mobile_pairing_grants'                 => array( 'id', 'participant_id', 'consumed_by_device_id' ),
			'mobile_devices'                        => array( 'id', 'participant_id' ),
			'mobile_refresh_tokens'                 => array( 'device_id' ),
			'mobile_request_nonces'                 => array( 'device_id' ),
			'web_push_subscriptions'                => array( 'device_id' ),
			'private_media'                         => array( 'id', 'owner_id', 'encryption_key_id', 'content_key_id' ),
			'private_media_parts'                   => array( 'media_id' ),
			'message_log'                           => array( 'talk_id' ),
			'notification_log'                      => array( 'object_id' ),
			'privacy_requests'                      => array( 'id', 'subject_id', 'key_id' ),
			'privacy_notice_reads'                  => array( 'id', 'participant_id', 'device_id' ),
			'pioneer_hours'                         => array( 'id', 'participant_id' ),
			'pioneer_hours_goals'                   => array( 'id', 'participant_id' ),
			'auxiliary_pioneer_applications'        => array( 'id', 'participant_id' ),
			'public_witnessing_locations'           => array( 'id' ),
			'public_witnessing_shifts'              => array( 'id', 'location_id', 'parent_shift_id' ),
			'public_witnessing_reservations'        => array( 'id', 'shift_id', 'participant_id' ),
			'maintenance_cards'                     => array( 'id', 'source_media_id' ),
			'maintenance_assignments'               => array( 'id', 'card_id', 'main_assignee_id', 'completed_by_participant_id', 'recorded_by_participant_id', 'created_by_participant_id' ),
			'maintenance_helper_requests'           => array( 'id', 'assignment_id', 'requested_by_participant_id', 'handled_by_participant_id' ),
		);

		foreach ( $columns as $table_key => $column_names ) {
			$table = $tables[ $table_key ];
			foreach ( $column_names as $column_name ) {
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
						$table,
						$column_name
					),
					ARRAY_A
				);
				if (
					! is_array( $row )
					|| 'varchar' !== strtolower( (string) $row['DATA_TYPE'] )
					|| 64 !== (int) $row['CHARACTER_MAXIMUM_LENGTH']
					|| 'ascii' !== strtolower( (string) $row['CHARACTER_SET_NAME'] )
					|| 'ascii_bin' !== strtolower( (string) $row['COLLATION_NAME'] )
				) {
					wp_die( esc_html__( 'A Congregation Assistant identifier column is not using the required byte-exact database collation; activation or upgrade was stopped.', 'clm-overseer-suite' ) );
				}
			}
		}
	}

	/**
	 * Make configurable support-role IDs byte-exact at the uniqueness boundary.
	 *
	 * Earlier schemas inherited the site's case-insensitive collation for this
	 * column. dbDelta does not reliably apply column-only collation changes to an
	 * existing table, so perform and verify the narrow alteration explicitly.
	 * The application has always constrained stored role IDs to ASCII
	 * alphanumerics, making this conversion lossless for supported data.
	 *
	 * @param array<string,string> $tables Plugin-owned table names.
	 */
	private static function ensure_exact_support_role_column( array $tables ): void {
		global $wpdb;

		foreach ( array( 'support_assignments', 'support_revision_assignments' ) as $table_key ) {
			$table = $tables[ $table_key ];
			Db::clear_error();
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					$table,
					'role'
				),
				ARRAY_A
			);
			if (
				Db::has_error()
				|| ! is_array( $row )
				|| 'varchar' !== strtolower( (string) ( $row['DATA_TYPE'] ?? '' ) )
				|| 50 !== (int) ( $row['CHARACTER_MAXIMUM_LENGTH'] ?? 0 )
				|| 'NO' !== strtoupper( (string) ( $row['IS_NULLABLE'] ?? '' ) )
			) {
				wp_die( esc_html__( 'A Congregation Assistant support-role column has an unsafe definition; activation or upgrade was stopped.', 'clm-overseer-suite' ) );
			}

			if (
				'ascii' !== strtolower( (string) ( $row['CHARACTER_SET_NAME'] ?? '' ) )
				|| 'ascii_bin' !== strtolower( (string) ( $row['COLLATION_NAME'] ?? '' ) )
			) {
				Db::clear_error();
				$unconvertible_role = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT role FROM %i WHERE HEX(role) <> HEX(CONVERT(role USING ascii)) LIMIT 1',
						$table
					)
				);
				if ( Db::has_error() || null !== $unconvertible_role ) {
					wp_die( esc_html__( 'An existing Congregation Assistant support-role ID cannot be converted safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
				}

				Db::clear_error();
				$altered = $wpdb->query(
					$wpdb->prepare(
						'ALTER TABLE %i MODIFY COLUMN role varchar(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						$table
					)
				);
				if ( false === $altered || Db::has_error() ) {
					wp_die( esc_html__( 'A Congregation Assistant support-role collation could not be migrated safely; the schema version was not advanced.', 'clm-overseer-suite' ) );
				}

				Db::clear_error();
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
						$table,
						'role'
					),
					ARRAY_A
				);
			}

			if (
				Db::has_error()
				|| ! is_array( $row )
				|| 'varchar' !== strtolower( (string) ( $row['DATA_TYPE'] ?? '' ) )
				|| 50 !== (int) ( $row['CHARACTER_MAXIMUM_LENGTH'] ?? 0 )
				|| 'NO' !== strtoupper( (string) ( $row['IS_NULLABLE'] ?? '' ) )
				|| 'ascii' !== strtolower( (string) ( $row['CHARACTER_SET_NAME'] ?? '' ) )
				|| 'ascii_bin' !== strtolower( (string) ( $row['COLLATION_NAME'] ?? '' ) )
			) {
				wp_die( esc_html__( 'A Congregation Assistant support-role collation could not be verified; the schema version was not advanced.', 'clm-overseer-suite' ) );
			}
		}
	}

	/**
	 * Backfill assignment classroom identifiers to 'main' on pre-1.0.77 upgrades.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function migrate_assignment_classrooms( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.77', '>=' ) ) {
			return true;
		}

		$tables = array(
			self::table( 'assignments' ),
			self::table( 'schedule_revision_assignments' ),
		);
		try {
			Db::transaction(
				static function () use ( $wpdb, $tables ): void {
					foreach ( $tables as $table ) {
						Db::clear_error();
						$updated = $wpdb->query(
							$wpdb->prepare(
								"UPDATE %i SET classroom = 'main' WHERE classroom IS NULL OR classroom = ''",
								$table
							)
						);
						if ( false === $updated || Db::has_error() ) {
							throw new \RuntimeException( 'Assignment classroom defaults could not be backfilled.' );
						}
					}
				}
			);
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Schema 1.0.89: mark the schedule months that already have names as
	 * published, once on upgrade, so nothing people see now disappears. Of
	 * several pinned notices the newest stays pinned: one at a time from now on.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function publish_existing_schedule_months( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.89', '>=' ) ) {
			return true;
		}
		try {
			Db::transaction(
				static function (): void {
					\CLM\OverseerSuite\Domain\Schedule_Drafts::publish_existing_months();
					\CLM\OverseerSuite\Domain\Announcements::keep_newest_pin();
				}
			);
		} catch ( \Throwable ) {
			return false;
		}
		return true;
	}

	/**
	 * Schema 1.0.91: set the auto-assignment frequency of everyone who already
	 * has "Do not use for meeting parts" to 0%. Participants keeps the two
	 * together from this version on.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 */
	private static function stop_auto_fill_for_excluded( string $installed, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $installed, '1.0.91', '>=' ) ) {
			return true;
		}
		global $wpdb;
		Db::clear_error();
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET recommendation_percentage = 0 WHERE is_excluded_from_meeting_parts = 1 AND recommendation_percentage <> 0',
				self::table( 'participants' )
			)
		);
		return false !== $updated && ! Db::has_error();
	}

	/**
	 * Add the classroom column and its unique keys to existing assignment tables.
	 *
	 * This must run before dbDelta. The two keys kept their names while their
	 * columns changed, and dbDelta answers that with ADD UNIQUE KEY, which the
	 * database refuses as a duplicate key name. Here one ALTER TABLE per table
	 * adds the column, drops the old key and adds the new one, so the table is
	 * never without a unique key and dbDelta finds nothing left to do. What is
	 * done is read from the tables themselves, so an upgrade that stopped at any
	 * point, also one that only added the column, is completed on the next run.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether no plugin schema existed before this run.
	 *
	 * @return bool Whether dbDelta can run over both tables.
	 */
	private static function prepare_assignment_classroom_keys( string $installed, bool $fresh_install ): bool {
		global $wpdb;

		if ( $fresh_install || version_compare( $installed, '1.0.77', '>=' ) ) {
			return true;
		}

		$definitions = array(
			array( self::table( 'assignments' ), 'uniq_part_role', array( 'meeting_part_id', 'classroom', 'role' ) ),
			array( self::table( 'schedule_revision_assignments' ), 'uniq_revision_slot', array( 'revision_id', 'meeting_part_id', 'classroom', 'role' ) ),
		);
		foreach ( $definitions as list( $table, $index, $key_columns ) ) {
			Db::clear_error();
			$column_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $column_rows ) ) {
				return false;
			}
			if ( array() === $column_rows ) {
				// The table does not exist yet; dbDelta creates it complete.
				continue;
			}

			Db::clear_error();
			$index_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s ORDER BY SEQ_IN_INDEX',
					$table,
					$index
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $index_rows ) ) {
				return false;
			}
			if (
				array_column( $index_rows, 'COLUMN_NAME' ) === $key_columns
				&& 0 === (int) $index_rows[0]['NON_UNIQUE']
			) {
				continue;
			}

			$changes = array();
			if ( ! in_array( 'classroom', array_column( $column_rows, 'COLUMN_NAME' ), true ) ) {
				$changes[] = "ADD COLUMN classroom varchar(16) NOT NULL DEFAULT 'main'";
			}
			if ( array() !== $index_rows ) {
				$changes[] = 'DROP INDEX ' . $index;
			}
			$changes[] = 'ADD UNIQUE KEY ' . $index . ' (' . implode( ',', $key_columns ) . ')';
			Db::clear_error();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every clause is fixed text from this method; only the table name is a value.
			$altered = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ' . implode( ', ', $changes ), $table ) );
			if ( false === $altered || Db::has_error() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Public invitation use limits and one-time sessions require real row locks.
	 * Convert plugin-owned tables and fail closed if InnoDB is unavailable.
	 *
	 * @param array<string,string> $tables Plugin-owned table names.
	 */
	private static function ensure_transactional_tables( array $tables ): void {
		global $wpdb;

		foreach ( array_unique( $tables ) as $table ) {
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);
			if ( is_string( $engine ) && 0 === strcasecmp( $engine, 'InnoDB' ) ) {
				continue;
			}

			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table ) );
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);
			if ( ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) {
				wp_die(
					esc_html__( 'Congregation Assistant requires InnoDB tables so invitation and privacy writes remain atomic.', 'clm-overseer-suite' )
				);
			}
		}
	}

	/**
	 * Mark untouched groups created by the pre-1.0.7 fixed-five installer.
	 *
	 * New installations deliberately start with no congregation groups. The
	 * access-only recovery screen can create the exact number required. This
	 * one-time upgrade marker lets the importer replace or retire only rows whose
	 * provenance and pristine state can be established; ordinary groups are never
	 * inferred to be placeholders merely from their label.
	 *
	 * @param string $installed Previously installed schema version.
	 */
	private static function mark_legacy_group_placeholders( string $installed ): void {
		if ( version_compare( $installed, '1.0.7', '>=' ) ) {
			return;
		}

		global $wpdb;
		$table = self::table( 'groups' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,public_id,label,primary_participant_id,active,created_at,updated_at
				 FROM %i
				 WHERE setup_placeholder = 0 AND deleted_at IS NULL
				 ORDER BY id',
				$table
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			wp_die( esc_html__( 'Existing Congregation Assistant groups could not be inspected safely during upgrade.', 'clm-overseer-suite' ) );
		}

		foreach ( $rows as $row ) {
			$group_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( ! self::is_pristine_legacy_group_placeholder( $row ) || self::group_has_domain_data( $group_id ) ) {
				continue;
			}
			$result = $wpdb->update(
				$table,
				array( 'setup_placeholder' => 1 ),
				array(
					'id'                => $group_id,
					'setup_placeholder' => 0,
				),
				array( '%d' ),
				array( '%d', '%d' )
			);
			if ( false === $result ) {
				wp_die( esc_html__( 'A legacy Congregation Assistant setup group could not be marked safely during upgrade.', 'clm-overseer-suite' ) );
			}
		}
	}

	/**
	 * Recognize the exact row shape written by the old installer.
	 *
	 * The group identifier is intentionally not range-limited here; the test is
	 * based on exact generated values and is not another fixed group-count rule.
	 * Domain references are checked separately before a row can be marked.
	 *
	 * @param array<string,mixed> $row Candidate group row.
	 * @return bool Whether the row still has the old installer's pristine shape.
	 */
	private static function is_pristine_legacy_group_placeholder( array $row ): bool {
		$group_id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
		return is_int( $group_id )
			&& $group_id > 0
			&& (string) ( $row['public_id'] ?? '' ) === 'group-' . $group_id
			&& (string) ( $row['label'] ?? '' ) === sprintf( 'Group %d', $group_id )
			&& ( null === ( $row['primary_participant_id'] ?? null ) || '' === (string) $row['primary_participant_id'] )
			&& 1 === (int) ( $row['active'] ?? 0 )
			&& '' !== (string) ( $row['created_at'] ?? '' )
			&& 0 === strcmp( (string) $row['created_at'], (string) ( $row['updated_at'] ?? '' ) );
	}

	/**
	 * Determine whether a group already owns operational or privacy data.
	 *
	 * @param int $group_id Group identifier.
	 * @return bool Whether any plugin-owned domain row references the group.
	 */
	private static function group_has_domain_data( int $group_id ): bool {
		if ( $group_id <= 0 ) {
			return true;
		}

		global $wpdb;
		foreach ( self::group_owned_tables() as $logical_table ) {
			$table = self::table( $logical_table );
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1', $table, $group_id ) );
			if ( '' !== (string) $wpdb->last_error ) {
				wp_die( esc_html__( 'Existing Congregation Assistant group ownership could not be verified safely during upgrade.', 'clm-overseer-suite' ) );
			}
			if ( null !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Give the activating operator an explicit, auditable all-group bootstrap.
	 *
	 * @param int $user_id Activating WordPress user ID.
	 */
	private static function grant_bootstrap_groups( int $user_id ): void {
		global $wpdb;

		if ( $user_id <= 0 ) {
			wp_die( esc_html__( 'An accountable bootstrap operator is required.', 'clm-overseer-suite' ) );
		}
		$table        = self::table( 'overseer_groups' );
		$groups_table = self::table( 'groups' );
		$group_rows   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id', $groups_table ) );
		if ( ! is_array( $group_rows ) ) {
			wp_die( esc_html__( 'The active Congregation Assistant groups could not be read for bootstrap assignment.', 'clm-overseer-suite' ) );
		}
		$group_ids = self::normalize_group_ids( $group_rows );
		$now       = current_time( 'mysql', true );
		foreach ( $group_ids as $group_id ) {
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
				wp_die( esc_html__( 'The bootstrap group assignments could not be provisioned.', 'clm-overseer-suite' ) );
			}
		}
		update_user_meta( $user_id, Access::USER_META_GROUPS, $group_ids );
		$stored_groups = array_map( 'intval', (array) get_user_meta( $user_id, Access::USER_META_GROUPS, true ) );
		sort( $stored_groups, SORT_NUMERIC );
		if ( $group_ids !== $stored_groups ) {
			wp_die( esc_html__( 'The bootstrap group assignment cache could not be verified.', 'clm-overseer-suite' ) );
		}
		$active_scope_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT og.group_id) FROM %i og INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL WHERE og.user_id = %d AND og.revoked_at IS NULL',
				$table,
				$groups_table,
				$user_id
			)
		);
		$active_group_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $groups_table ) );
		if ( $active_scope_count !== $active_group_count ) {
			wp_die( esc_html__( 'The bootstrap operator group scopes could not be verified.', 'clm-overseer-suite' ) );
		}
	}

	/**
	 * Normalize database group identifiers without assuming a fixed count.
	 *
	 * @param array<mixed> $rows Raw group identifier values.
	 * @return list<int> Sorted unique valid group IDs.
	 */
	private static function normalize_group_ids( array $rows ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$group_id = filter_var( $row, FILTER_VALIDATE_INT );
			if ( is_int( $group_id ) && $group_id > 0 && $group_id <= 65535 ) {
				$groups[ $group_id ] = true;
			}
		}
		$ids = array_map( 'intval', array_keys( $groups ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/** Determine whether both explicit uninstall-purge safeguards are enabled. */
	public static function purge_requested(): bool {
		$value          = get_option( self::PURGE_OPTION, false );
		$option_enabled = true === $value || 1 === $value || '1' === $value;
		return $option_enabled && defined( 'CLM_ALLOW_DATA_PURGE' ) && true === CLM_ALLOW_DATA_PURGE;
	}

	/**
	 * Purge one site's plugin data after both explicit safeguards are verified.
	 *
	 * @throws \RuntimeException When private data or a plugin table cannot be removed.
	 */
	public static function purge_site(): void {
		if ( ! self::purge_requested() ) {
			return;
		}

		$outcome = self::with_schema_lock(
			static function (): void {
				// A second authorized purge can wait behind the first worker. Recheck
				// durable state after acquisition so stale request-local caches cannot
				// authorize destructive work after the safeguard changes.
				if ( ! self::persisted_purge_requested() ) {
					return;
				}
				self::purge_site_under_schema_lock();
			}
		);
		if ( ! $outcome['acquired'] ) {
			throw new \RuntimeException( 'The Congregation Assistant schema lifecycle is busy; no plugin data was removed.' );
		}
	}

	/**
	 * Perform the destructive purge while the caller owns the schema mutex.
	 *
	 * The schema mutex is always outermost. Purge acquires and releases the fixed
	 * abuse-store mutex before entering the private-media mutex, so uploads stay
	 * excluded from ciphertext preflight through table drop while lifecycle work
	 * cannot overlap or invert the lock order.
	 *
	 * @throws \RuntimeException When media, tables, roles, or metadata cannot be removed safely.
	 */
	private static function purge_site_under_schema_lock(): void {
		global $wpdb;

		// Uninstall clears cron before attempting the mutex, but an activation
		// that already owned it may have rescheduled while this worker waited.
		// Clear again under the schema lock before deleting any backing tables.
		Jobs::deactivate();

		// Set the persistent uninstall barrier and remove all limiter buckets
		// before private media or tables are touched. The barrier deliberately
		// survives successful purge until a later verified activation.
		Abuse_Control_Store::purge_all();

		$drop_tables = static function () use ( $wpdb ): void {
			foreach ( array_reverse( array_values( array_unique( self::tables() ) ) ) as $table ) {
				// Table identifiers come exclusively from self::tables(), never input.
				$result    = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
				$remaining = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				if ( false === $result || is_string( $remaining ) ) {
					throw new \RuntimeException( 'A Congregation Assistant table could not be removed. Site identity and capability metadata were retained for a safe retry.' );
				}
			}
		};

		// Private media metadata supplies the AAD and encrypted storage
		// references needed to find and verify ciphertext. The same site mutex used
		// by uploads remains held from filesystem preflight through the final table
		// verification, so an already-running request cannot recreate ciphertext
		// between directory removal and DROP TABLE.
		Private_Media::with_site_storage_lock(
			static function () use ( $drop_tables ): void {
				Private_Media::purge_for_uninstall();
				$drop_tables();
			}
		);

		delete_metadata( 'user', 0, Access::USER_META_GROUPS, '', true );
		delete_metadata( 'user', 0, 'clm_sensitive_failure_state', '', true );
		Capabilities::uninstall();
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::REWRITE_VERSION_OPTION );
		delete_option( self::INSTALLED_AT_OPTION );
		delete_option( self::SITE_UUID_OPTION );
		delete_option( self::PURGE_OPTION );
		delete_option( self::BOOTSTRAP_ACCESS_OPTION );
		delete_option( Jobs::HOURLY_HEALTH_OPTION );
		delete_option( Jobs::DAILY_HEALTH_OPTION );
		delete_option( Jobs::MONITOR_START_OPTION );
		delete_option( Web_Push::VAPID_OPTION );
		delete_option( Web_Push::STATS_OPTION );
	}
}
