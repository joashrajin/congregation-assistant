<?php
/**
 * Capability catalogue and least-privilege role lifecycle.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability catalogue and role lifecycle.
 *
 * WordPress roles are only coarse defaults. Every data access path must still
 * call Access::user_can_group() for records carrying a group_id.
 */
final class Capabilities {
	public const ROLE_COORDINATOR           = 'clm_coordinator';
	public const ROLE_SERVICE_OVERSEER      = 'clm_service_overseer';
	public const ROLE_SECRETARY             = 'clm_secretary';
	public const ROLE_GROUP_OVERSEER        = 'clm_group_overseer';
	public const ROLE_OVERSEER              = self::ROLE_GROUP_OVERSEER;
	private const ROLE_POLICY_VERSION       = '1.0.20';
	private const SECRETARY_PROFILE_VERSION = '1.0.45';
	private const SHEPHERDING_KEY_VERSION   = '1.0.64';
	private const ROLE_POLICY_USER_META     = 'clm_role_policy_version';
	private const ROLE_POLICY_PENDING_META  = 'clm_role_policy_pending';

	// Canonical domain capabilities used by the WordPress admin and REST layers.
	public const ACCESS_CONSOLE          = 'clm_access_console';
	public const VIEW_GROUP_MEMBERS      = 'clm_view_group_members';
	public const MANAGE_GROUP_MEMBERS    = 'clm_manage_group_members';
	public const EXPORT_GROUP_DATA       = 'clm_export_group_data';
	public const EXPORT_EMERGENCY        = 'clm_export_emergency';
	public const MANAGE_MEETING_PROGRAM  = 'clm_manage_meeting_program';
	public const MANAGE_SUPPORT_ROSTER   = 'clm_manage_support_roster';
	public const MANAGE_PUBLIC_TALKS     = 'clm_manage_public_talks';
	public const MANAGE_TERRITORIES      = 'clm_manage_territories';
	public const MANAGE_SERVICE_SCHEDULE = 'clm_manage_service_schedule';
	public const MANAGE_SHEPHERDING      = 'clm_manage_shepherding';
	public const MANAGE_SECURITY         = 'clm_manage_security';

	// Legacy/internal aliases retained while the original application is ported.
	public const ACCESS               = 'clm_access';
	public const VIEW_DASHBOARD       = 'clm_view_dashboard';
	public const MANAGE_ACCESS        = 'clm_manage_access';
	public const MANAGE_PARTICIPANTS  = 'clm_manage_participants';
	public const MANAGE_SCHEDULE      = 'clm_manage_schedule';
	public const MANAGE_SUPPORT       = 'clm_manage_support';
	public const MANAGE_FIELD_SERVICE = 'clm_manage_field_service';
	public const VIEW_GROUPS          = 'clm_view_groups';
	public const MANAGE_GROUPS        = 'clm_manage_groups';
	public const VIEW_TERRITORY       = 'clm_view_territory';
	public const MANAGE_TERRITORY     = 'clm_manage_territory';
	public const VIEW_TALKS           = 'clm_view_talks';
	public const MANAGE_TALKS         = 'clm_manage_talks';
	public const VIEW_ANALYSIS        = 'clm_view_analysis';
	public const MANAGE_SETTINGS      = 'clm_manage_settings';
	public const MANAGE_INTEGRATIONS  = 'clm_manage_integrations';
	public const VIEW_EMERGENCY       = 'clm_view_emergency';
	public const MANAGE_EMERGENCY     = 'clm_manage_emergency';
	public const EXPORT_SENSITIVE     = 'clm_export_sensitive';
	public const MANAGE_BACKUPS       = 'clm_manage_backups';
	public const VIEW_AUDIT           = 'clm_view_audit';
	public const MANAGE_PRIVACY       = 'clm_manage_privacy';

	/** Canonical capability mapped to temporary legacy aliases. */
	private const CAPABILITY_ALIASES = array(
		self::ACCESS_CONSOLE         => array( self::ACCESS ),
		self::VIEW_GROUP_MEMBERS     => array( self::VIEW_GROUPS ),
		self::MANAGE_GROUP_MEMBERS   => array( self::MANAGE_PARTICIPANTS ),
		self::EXPORT_GROUP_DATA      => array( self::EXPORT_SENSITIVE ),
		self::EXPORT_EMERGENCY       => array( self::EXPORT_SENSITIVE ),
		self::MANAGE_MEETING_PROGRAM => array( self::MANAGE_SCHEDULE ),
		self::MANAGE_SUPPORT_ROSTER  => array( self::MANAGE_SUPPORT ),
		self::MANAGE_PUBLIC_TALKS    => array( self::MANAGE_TALKS ),
		self::MANAGE_TERRITORIES     => array( self::MANAGE_TERRITORY ),
		self::MANAGE_SECURITY        => array( self::MANAGE_SETTINGS, self::MANAGE_PRIVACY ),
	);

	/**
	 * Return every capability owned by the plugin.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			self::MANAGE_GROUP_MEMBERS,
			self::EXPORT_GROUP_DATA,
			self::EXPORT_EMERGENCY,
			self::MANAGE_MEETING_PROGRAM,
			self::MANAGE_SUPPORT_ROSTER,
			self::MANAGE_PUBLIC_TALKS,
			self::MANAGE_TERRITORIES,
			self::MANAGE_SERVICE_SCHEDULE,
			self::MANAGE_SHEPHERDING,
			self::MANAGE_SECURITY,
			self::ACCESS,
			self::VIEW_DASHBOARD,
			self::MANAGE_ACCESS,
			self::MANAGE_PARTICIPANTS,
			self::MANAGE_SCHEDULE,
			self::MANAGE_SUPPORT,
			self::MANAGE_FIELD_SERVICE,
			self::VIEW_GROUPS,
			self::MANAGE_GROUPS,
			self::VIEW_TERRITORY,
			self::MANAGE_TERRITORY,
			self::VIEW_TALKS,
			self::MANAGE_TALKS,
			self::VIEW_ANALYSIS,
			self::MANAGE_SETTINGS,
			self::MANAGE_INTEGRATIONS,
			self::VIEW_EMERGENCY,
			self::MANAGE_EMERGENCY,
			self::EXPORT_SENSITIVE,
			self::MANAGE_BACKUPS,
			self::VIEW_AUDIT,
			self::MANAGE_PRIVACY,
		);
	}

	/**
	 * Return the active capability catalogue exposed by the role policy.
	 *
	 * Legacy aliases remain in all() so upgrades can deny and remove them
	 * explicitly, but no new role profile grants those retired identifiers.
	 *
	 * @return list<string>
	 */
	public static function assignable(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			self::MANAGE_GROUP_MEMBERS,
			self::MANAGE_FIELD_SERVICE,
			self::EXPORT_GROUP_DATA,
			self::VIEW_EMERGENCY,
			self::MANAGE_EMERGENCY,
			self::EXPORT_EMERGENCY,
			self::MANAGE_MEETING_PROGRAM,
			self::MANAGE_SUPPORT_ROSTER,
			self::MANAGE_PUBLIC_TALKS,
			self::MANAGE_TERRITORIES,
			self::MANAGE_SERVICE_SCHEDULE,
			self::MANAGE_SHEPHERDING,
			self::MANAGE_SECURITY,
			self::VIEW_AUDIT,
			self::MANAGE_ACCESS,
		);
	}

	/**
	 * Return legacy aliases accepted temporarily for one canonical capability.
	 *
	 * @param string $capability Canonical plugin capability.
	 *
	 * @return list<string>
	 */
	public static function aliases_for( string $capability ): array {
		return self::CAPABILITY_ALIASES[ $capability ] ?? array();
	}

	/**
	 * Coordinators receive every active Congregation Assistant capability.
	 *
	 * This never includes WordPress core administration capabilities. The
	 * authoritative all-groups scope remains a separate mandatory boundary.
	 *
	 * @return list<string>
	 */
	public static function coordinator_defaults(): array {
		return self::assignable();
	}

	/**
	 * Group overseers receive group-roster visibility and field-report access
	 * only within their authoritative group assignments.
	 *
	 * @return list<string>
	 */
	public static function overseer_defaults(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			// Field-service writes are still constrained to an authoritative
			// Access::user_can_group() scope check by every caller.
			self::MANAGE_FIELD_SERVICE,
		);
	}

	/**
	 * Service overseers receive group, field-service, territory, and service
	 * schedule access, but never meeting-program or support-roster access.
	 *
	 * @return list<string>
	 */
	public static function service_overseer_defaults(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			self::MANAGE_FIELD_SERVICE,
			self::MANAGE_TERRITORIES,
			self::MANAGE_SERVICE_SCHEDULE,
		);
	}

	/**
	 * Secretaries receive group-roster maintenance, field reports, emergency
	 * management and export, and the congregation-wide meeting and service
	 * schedules, but not support-roster, public-talk, territory, security,
	 * or access administration.
	 *
	 * @return list<string>
	 */
	public static function secretary_defaults(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			self::MANAGE_GROUP_MEMBERS,
			self::MANAGE_FIELD_SERVICE,
			self::EXPORT_GROUP_DATA,
			self::VIEW_EMERGENCY,
			self::MANAGE_EMERGENCY,
			self::EXPORT_EMERGENCY,
			self::MANAGE_MEETING_PROGRAM,
			self::MANAGE_SERVICE_SCHEDULE,
		);
	}

	/**
	 * The Secretary profile persisted before schema 1.0.45 expanded it.
	 *
	 * Migration recognizes Secretaries by this narrower set so existing holders
	 * are upgraded to the current profile instead of falling through to a
	 * lesser role.
	 *
	 * @return list<string>
	 */
	private static function legacy_secretary_defaults(): array {
		return array(
			self::ACCESS_CONSOLE,
			self::VIEW_GROUP_MEMBERS,
			self::MANAGE_GROUP_MEMBERS,
			self::MANAGE_FIELD_SERVICE,
			self::MANAGE_MEETING_PROGRAM,
		);
	}

	/**
	 * Return the stable plugin-owned role slugs.
	 *
	 * @return list<string>
	 */
	public static function plugin_roles(): array {
		return array(
			self::ROLE_COORDINATOR,
			self::ROLE_SERVICE_OVERSEER,
			self::ROLE_SECRETARY,
			self::ROLE_GROUP_OVERSEER,
		);
	}

	/**
	 * Keep plugin roles out of WordPress's generic user-role assignment flows.
	 *
	 * Congregation Assistant provisions these roles together with authoritative
	 * group scope, session revocation, and audit writes through its own screen.
	 *
	 * @param array<string,array<string,mixed>> $roles Editable WordPress roles.
	 * @return array<string,array<string,mixed>>
	 */
	public static function filter_editable_roles( array $roles ): array {
		foreach ( self::plugin_roles() as $role ) {
			unset( $roles[ $role ] );
		}
		return $roles;
	}

	/**
	 * Keep generic WordPress role updates from detaching a managed plugin role.
	 *
	 * WordPress's single-role editor would otherwise replace every role on an
	 * account and leave its direct plugin capabilities/group scope behind. The
	 * dedicated Roles & Access flow does not use promote_user and remains the
	 * sole audited writer for these role contracts.
	 *
	 * @param array<int,string> $required  Primitive capabilities WordPress resolved.
	 * @param string            $capability Requested meta capability.
	 * @param int               $actor_id  WordPress user requesting the change.
	 * @param array<int,mixed>  $arguments Meta-capability arguments.
	 *
	 * @return array<int,string>
	 */
	public static function protect_managed_user_role_changes(
		array $required,
		string $capability,
		int $actor_id,
		array $arguments
	): array {
		unset( $actor_id );
		if ( 'promote_user' !== $capability ) {
			return $required;
		}
		$target_id = absint( $arguments[0] ?? 0 );
		$target    = $target_id > 0 ? get_user_by( 'id', $target_id ) : false;
		if (
			$target instanceof \WP_User
			&& self::user_plugin_roles( $target )
		) {
			return array( 'do_not_allow' );
		}
		return $required;
	}

	/**
	 * Return the canonical direct capabilities implied by one plugin role.
	 *
	 * @param string $role Plugin-owned role slug.
	 * @return list<string>
	 */
	public static function role_defaults( string $role ): array {
		return match ( $role ) {
			self::ROLE_COORDINATOR => self::coordinator_defaults(),
			self::ROLE_SERVICE_OVERSEER => self::service_overseer_defaults(),
			self::ROLE_SECRETARY => self::secretary_defaults(),
			self::ROLE_GROUP_OVERSEER => self::overseer_defaults(),
			default => array(),
		};
	}

	/**
	 * Whether one role requires an explicit assignment to every active group.
	 *
	 * @param string $role Plugin-owned role slug.
	 */
	public static function role_requires_all_groups( string $role ): bool {
		return in_array(
			$role,
			array( self::ROLE_COORDINATOR, self::ROLE_SERVICE_OVERSEER, self::ROLE_SECRETARY ),
			true
		);
	}

	/**
	 * Return one healthy congregation-wide role for automatic scope continuity.
	 *
	 * Group lifecycle changes may extend scope only for an account that already
	 * has exactly one fixed-profile role whose policy requires every group. A
	 * partial, ambiguous, or drifted account must still be repaired deliberately
	 * through Roles & Access.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact congregation-wide role, or null when ineligible.
	 */
	public static function exact_congregation_wide_role( \WP_User $user ): ?string {
		$roles = self::user_plugin_roles( $user );
		if ( 1 !== count( $roles ) ) {
			return null;
		}
		$role = $roles[0];
		if ( ! self::role_requires_all_groups( $role ) || ! self::user_has_exact_profile( $user, $role ) ) {
			return null;
		}
		return $role;
	}

	/**
	 * Return one exact role eligible for read-only mobile territory cards.
	 *
	 * A role slug alone is never sufficient for connected-device access. The
	 * account must still match the complete fixed capability profile so drifted
	 * or externally modified accounts fail closed until Roles & Access repairs
	 * them.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact eligible role, or null when ineligible.
	 */
	public static function exact_mobile_territory_role( \WP_User $user ): ?string {
		$roles = self::user_plugin_roles( $user );
		if ( 1 !== count( $roles ) ) {
			return null;
		}
		$role = $roles[0];
		if (
			! in_array(
				$role,
				array( self::ROLE_COORDINATOR, self::ROLE_SERVICE_OVERSEER, self::ROLE_GROUP_OVERSEER ),
				true
			)
			|| ! self::user_has_exact_profile( $user, $role )
		) {
			return null;
		}
		return $role;
	}

	/**
	 * Return the exact role that opens the Notice Board page and answers
	 * auxiliary pioneer applications.
	 *
	 * Coordinators, Secretaries and Service Overseers do. Who posts a notice is
	 * exact_notice_board_role(). Like territory access, the account must also
	 * match the role's complete fixed profile, so a drifted account cannot until
	 * Roles & Access repairs it.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact eligible role, or null when ineligible.
	 */
	public static function exact_messaging_role( \WP_User $user ): ?string {
		$roles = self::user_plugin_roles( $user );
		if ( 1 !== count( $roles ) ) {
			return null;
		}
		$role = $roles[0];
		if (
			! in_array(
				$role,
				array( self::ROLE_COORDINATOR, self::ROLE_SECRETARY, self::ROLE_SERVICE_OVERSEER ),
				true
			)
			|| ! self::user_has_exact_profile( $user, $role )
		) {
			return null;
		}
		return $role;
	}

	/**
	 * Return the exact role that runs the Notice Board: it posts, pins and turns
	 * off notices, and approves those of the elders.
	 *
	 * Only the Coordinator and the Secretary do. Every other elder, the Service
	 * Overseer among them, sends a notice for their approval. As with messages,
	 * the account must match the role's complete fixed profile; a drifted
	 * account cannot until Roles & Access repairs it.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact eligible role, or null when ineligible.
	 */
	public static function exact_notice_board_role( \WP_User $user ): ?string {
		$role = self::exact_plugin_role( $user );
		return in_array( $role, array( self::ROLE_COORDINATOR, self::ROLE_SECRETARY ), true ) ? $role : null;
	}

	/**
	 * Return the exact role allowed to create and revoke connect links.
	 *
	 * A connect link lets a participant's phone connect for 24 hours without
	 * the issuer standing by, so only the Coordinator and the Secretary may
	 * make one. As with messages, the account must match the role's complete
	 * fixed profile; a drifted account cannot until Roles & Access repairs it.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact eligible role, or null when ineligible.
	 */
	public static function exact_connect_link_role( \WP_User $user ): ?string {
		$roles = self::user_plugin_roles( $user );
		if ( 1 !== count( $roles ) ) {
			return null;
		}
		$role = $roles[0];
		if (
			! in_array( $role, array( self::ROLE_COORDINATOR, self::ROLE_SECRETARY ), true )
			|| ! self::user_has_exact_profile( $user, $role )
		) {
			return null;
		}
		return $role;
	}

	/**
	 * Return the exact role allowed to manage Service Overseer group visits.
	 *
	 * Coordinators and Service Overseers schedule and export group visits,
	 * without granting Service Overseers access to individual confidential
	 * shepherding calls. As with messaging and connect links, the account must
	 * match the role's complete fixed profile; a drifted account fails closed.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact eligible role, or null when ineligible.
	 */
	public static function exact_group_visit_role( \WP_User $user ): ?string {
		$role = self::exact_plugin_role( $user );
		if ( ! in_array( $role, array( self::ROLE_COORDINATOR, self::ROLE_SERVICE_OVERSEER ), true ) ) {
			return null;
		}
		return $role;
	}

	/**
	 * Return the account's single plugin role when it matches that role's exact
	 * fixed capability profile, or null for unmanaged, multi-role, or drifted accounts.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return string|null Exact plugin role slug, or null when ineligible.
	 */
	public static function exact_plugin_role( \WP_User $user ): ?string {
		$roles = self::user_plugin_roles( $user );
		if ( 1 !== count( $roles ) ) {
			return null;
		}
		$role = $roles[0];
		return self::user_has_exact_profile( $user, $role ) ? $role : null;
	}

	/**
	 * Preserve WordPress Administrator access recovery outside operational roles.
	 *
	 * Administrator recovery is deliberately orthogonal to the selected
	 * Congregation Assistant role. It grants no congregation-record access and
	 * plugin-managed persistence removes direct overrides so recovery follows
	 * the WordPress Administrator role's lifecycle.
	 *
	 * @param array<int,string> $wordpress_roles WordPress and plugin role slugs.
	 * @param array<int,string> $capabilities    Operational profile capabilities.
	 *
	 * @return list<string>
	 */
	public static function with_administrator_recovery( array $wordpress_roles, array $capabilities ): array {
		$capabilities = array_values( array_unique( array_map( 'strval', $capabilities ) ) );
		if ( in_array( 'administrator', array_map( 'strval', $wordpress_roles ), true ) ) {
			$capabilities[] = self::MANAGE_ACCESS;
		}
		return array_values( array_unique( $capabilities ) );
	}

	/**
	 * Determine whether an account may be selected as a territory overseer.
	 *
	 * Assignment-holder eligibility is narrower than access to the Territories
	 * module. Coordinators, Service Overseers, and Group Overseers may be named
	 * inside an authoritative group scope; Secretaries and malformed multi-role
	 * accounts remain excluded.
	 *
	 * @param \WP_User $user WordPress account.
	 */
	public static function is_territory_overseer( \WP_User $user ): bool {
		$eligible_roles = array(
			self::ROLE_COORDINATOR,
			self::ROLE_SERVICE_OVERSEER,
			self::ROLE_GROUP_OVERSEER,
		);
		$managed_roles  = self::user_plugin_roles( $user );
		return user_can( $user, self::ACCESS_CONSOLE )
			&& 1 === count( $managed_roles )
			&& in_array( $managed_roles[0], $eligible_roles, true );
	}

	/**
	 * Install roles and migrate affected users as one serialized policy step.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a new empty installation.
	 * @phpstan-impure Migrates persistent user and role policy state.
	 */
	public static function install_and_migrate_role_policy( string $installed, bool $fresh_install ): bool {
		try {
			return Access::with_provisioning_lock(
				static function () use ( $installed, $fresh_install ): bool {
					$current = (string) get_option( Installer::DB_VERSION_OPTION, $installed );
					if ( version_compare( $current, self::ROLE_POLICY_VERSION, '>=' ) ) {
						// The shepherding key comes first: the legacy Secretary
						// match walks all(), which now includes it, so a
						// pre-1.0.45 Secretary is only recognized once he has it.
						return self::install()
							&& self::add_shepherding_capability_keys( $current, $fresh_install )
							&& self::expand_legacy_secretary_profiles( $current, $fresh_install );
					}

					if ( ! self::prepare_role_policy_migration_roles() ) {
						return false;
					}
					$plan = self::role_policy_migration_plan( $current, $fresh_install );
					if (
						! self::prepare_legacy_role_policy_roles()
						|| ! self::apply_role_policy_migration( $plan )
						|| ! self::role_policy_users_are_reconciled()
						|| ! self::install()
						|| ! self::add_shepherding_capability_keys( $current, $fresh_install )
					) {
						return false;
					}

					return self::role_policy_users_are_reconciled();
				}
			);
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Upgrade Secretaries still holding the pre-1.0.45 profile to the current one.
	 *
	 * Managed accounts store an explicit direct false for every capability they
	 * lack, which overrides the updated role definition, so the new Secretary
	 * capabilities must be written per user. Only accounts that exactly match
	 * the legacy Secretary profile are touched. The change only adds access, so
	 * sessions and devices are kept. Runs under the provisioning lock held by
	 * install_and_migrate_role_policy().
	 *
	 * @param string $current       Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a new empty installation.
	 * @phpstan-impure Persists per-user capability state.
	 */
	private static function expand_legacy_secretary_profiles( string $current, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $current, self::SECRETARY_PROFILE_VERSION, '>=' ) ) {
			return true;
		}

		try {
			foreach ( array_chunk( self::site_user_id_snapshot(), 200 ) as $batch ) {
				foreach ( self::site_users_for_ids( $batch ) as $user ) {
					if (
						array( self::ROLE_SECRETARY ) !== self::user_plugin_roles( $user )
						|| ! self::user_capability_profile_matches( $user, self::legacy_secretary_defaults() )
					) {
						continue;
					}
					$user_id         = (int) $user->ID;
					$preserved_roles = array_values(
						array_filter(
							array_map( 'strval', $user->roles ),
							static fn ( string $role ): bool => ! in_array( $role, self::plugin_roles(), true )
						)
					);
					if ( ! Access::persist_exact_user_access_state( $user_id, $preserved_roles, array( self::ROLE_SECRETARY ), self::secretary_defaults() ) ) {
						return self::role_policy_migration_failed( $user_id, 'secretary_profile_expansion', self::ROLE_SECRETARY );
					}
					$verified_user = get_user_by( 'id', $user_id );
					if ( ! $verified_user instanceof \WP_User || ! self::user_has_exact_profile( $verified_user, self::ROLE_SECRETARY ) ) {
						return self::role_policy_migration_failed( $user_id, 'secretary_profile_verify', self::ROLE_SECRETARY );
					}
					if ( false === Audit::log(
						'access.secretary_profile_expanded',
						'wp_user',
						(string) $user_id,
						null,
						'success',
						array(
							'added_count' => count( array_diff( self::secretary_defaults(), self::legacy_secretary_defaults() ) ),
						)
					) ) {
						return self::role_policy_migration_failed( $user_id, 'secretary_profile_audit', self::ROLE_SECRETARY );
					}
				}
			}
		} catch ( \Throwable ) {
			return self::role_policy_migration_failed( 0, 'secretary_profile_exception', self::ROLE_SECRETARY );
		}
		return true;
	}

	/**
	 * Give every managed account a direct clm_manage_shepherding key (schema 1.0.64).
	 *
	 * A managed account stores an explicit direct true or false for every
	 * capability in all(), and user_capability_profile_matches() requires one,
	 * so an account persisted before the capability existed would stop
	 * matching its exact profile. Each account that already has persisted CLM
	 * capability keys gets the new key: true when its one plugin role's
	 * defaults include it (Coordinator), false otherwise. Accounts without any
	 * key (unmanaged users, Administrator recovery) are left alone. Nothing
	 * else changes, so sessions and devices are kept. Runs under the
	 * provisioning lock held by install_and_migrate_role_policy(), after the
	 * role definitions are installed and before the 1.0.45 Secretary
	 * expansion, whose exact legacy match needs a key for every capability.
	 *
	 * @param string $current       Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a new empty installation.
	 * @phpstan-impure Persists per-user capability state.
	 */
	private static function add_shepherding_capability_keys( string $current, bool $fresh_install ): bool {
		if ( $fresh_install || version_compare( $current, self::SHEPHERDING_KEY_VERSION, '>=' ) ) {
			return true;
		}

		$existing_keys = array_values( array_diff( self::all(), array( self::MANAGE_SHEPHERDING ) ) );
		try {
			foreach ( array_chunk( self::site_user_id_snapshot(), 200 ) as $batch ) {
				foreach ( self::site_users_for_ids( $batch ) as $user ) {
					if (
						array_key_exists( self::MANAGE_SHEPHERDING, $user->caps )
						|| array() === array_intersect( $existing_keys, array_map( 'strval', array_keys( $user->caps ) ) )
					) {
						continue;
					}
					$user_id = (int) $user->ID;
					$roles   = self::user_plugin_roles( $user );
					$role    = 1 === count( $roles ) ? $roles[0] : '';
					$grant   = in_array( self::MANAGE_SHEPHERDING, self::role_defaults( $role ), true );
					$user->add_cap( self::MANAGE_SHEPHERDING, $grant );
					clean_user_cache( $user_id );
					$verified = get_user_by( 'id', $user_id );
					if (
						! $verified instanceof \WP_User
						|| ! array_key_exists( self::MANAGE_SHEPHERDING, $verified->caps )
						|| ( true === $verified->caps[ self::MANAGE_SHEPHERDING ] ) !== $grant
					) {
						return self::role_policy_migration_failed( $user_id, 'shepherding_key', $role );
					}
					if ( $grant && false === Audit::log(
						'access.shepherding_capability_added',
						'wp_user',
						(string) $user_id,
						null,
						'success',
						array( 'target_role' => $role )
					) ) {
						return self::role_policy_migration_failed( $user_id, 'shepherding_key_audit', $role );
					}
				}
			}
		} catch ( \Throwable ) {
			return self::role_policy_migration_failed( 0, 'shepherding_key_exception', '' );
		}
		return true;
	}

	/**
	 * Make the two new role slugs recognizable and restore only the independent
	 * Administrator recovery capability before reading or applying a user plan.
	 *
	 * Existing Group Overseer and Service Overseer definitions are deliberately
	 * left untouched until every user has been reconciled. New role definitions
	 * start with read only; migrated users receive an explicit direct true/false
	 * map before the shared definitions are installed last. Administrator
	 * recovery must exist before the plan snapshot so external role definitions
	 * cannot make an otherwise exact migration fail its source-state recheck.
	 */
	private static function prepare_role_policy_migration_roles(): bool {
		$roles = array(
			self::ROLE_COORDINATOR => __( 'Congregation Assistant Coordinator', 'clm-overseer-suite' ),
			self::ROLE_SECRETARY   => __( 'Congregation Assistant Secretary', 'clm-overseer-suite' ),
		);
		foreach ( $roles as $role_slug => $display_name ) {
			add_role( $role_slug, $display_name, array( 'read' => true ) );
			$role = get_role( $role_slug );
			if ( ! $role instanceof \WP_Role ) {
				return false;
			}
			$role->add_cap( 'read' );
			foreach ( array_keys( $role->capabilities ) as $capability ) {
				if ( 'read' !== (string) $capability ) {
					$role->remove_cap( (string) $capability );
				}
			}
			if ( array( 'read' => true ) !== $role->capabilities ) {
				return false;
			}
		}

		$administrator = get_role( 'administrator' );
		if ( ! $administrator instanceof \WP_Role ) {
			return false;
		}
		foreach ( self::all() as $capability ) {
			if ( self::MANAGE_ACCESS === $capability ) {
				$administrator->add_cap( $capability );
			} elseif ( array_key_exists( $capability, $administrator->capabilities ) ) {
				$administrator->remove_cap( $capability );
			}
			if ( ( ! empty( $administrator->capabilities[ $capability ] ) ) !== ( self::MANAGE_ACCESS === $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Make missing legacy role slugs recognizable after the source snapshot.
	 *
	 * An external $wp_user_roles definition may omit role slugs that still exist
	 * as true keys in usermeta. Adding only a missing read-only definition lets
	 * WordPress expose that stored role during the exact write. Existing legacy
	 * definitions are never changed here, because their capabilities are part of
	 * the migration source snapshot and the no-expansion decision.
	 */
	private static function prepare_legacy_role_policy_roles(): bool {
		$roles = array(
			self::ROLE_SERVICE_OVERSEER => __( 'Congregation Assistant Service Overseer', 'clm-overseer-suite' ),
			self::ROLE_GROUP_OVERSEER   => __( 'Congregation Assistant Group Overseer', 'clm-overseer-suite' ),
		);
		foreach ( $roles as $role_slug => $display_name ) {
			if ( ! get_role( $role_slug ) instanceof \WP_Role ) {
				add_role( $role_slug, $display_name, array( 'read' => true ) );
			}
			if ( ! get_role( $role_slug ) instanceof \WP_Role ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Create and exactly reconcile the plugin-owned roles, then grant site
	 * administrators access-management recovery only.
	 *
	 * @return bool Whether every role contract was persisted and verified.
	 * @phpstan-impure Persists and verifies WordPress role state.
	 */
	public static function install(): bool {
		$installed = self::install_role(
			self::ROLE_COORDINATOR,
			__( 'Congregation Assistant Coordinator', 'clm-overseer-suite' ),
			self::coordinator_defaults()
		);
		$installed = self::install_role(
			self::ROLE_SERVICE_OVERSEER,
			__( 'Congregation Assistant Service Overseer', 'clm-overseer-suite' ),
			self::service_overseer_defaults()
		) && $installed;
		$installed = self::install_role(
			self::ROLE_SECRETARY,
			__( 'Congregation Assistant Secretary', 'clm-overseer-suite' ),
			self::secretary_defaults()
		) && $installed;
		$installed = self::install_role(
			self::ROLE_GROUP_OVERSEER,
			__( 'Congregation Assistant Group Overseer', 'clm-overseer-suite' ),
			self::overseer_defaults()
		) && $installed;

		$wordpress_roles = wp_roles();
		foreach ( array_keys( $wordpress_roles->roles ) as $role_slug ) {
			$role_slug = (string) $role_slug;
			if ( in_array( $role_slug, self::plugin_roles(), true ) ) {
				continue;
			}
			$stored_role = get_role( $role_slug );
			if ( ! $stored_role instanceof \WP_Role ) {
				return false;
			}
			foreach ( self::all() as $capability ) {
				$expected = 'administrator' === $role_slug && self::MANAGE_ACCESS === $capability;
				if ( $expected && empty( $stored_role->capabilities[ $capability ] ) ) {
					$stored_role->add_cap( $capability );
				} elseif ( ! $expected && array_key_exists( $capability, $stored_role->capabilities ) ) {
					$stored_role->remove_cap( $capability );
				}
				if ( ( ! empty( $stored_role->capabilities[ $capability ] ) ) !== $expected ) {
					return false;
				}
			}
		}
		return $installed && self::persisted_role_policy_matches();
	}

	/**
	 * Reapply externally configured WordPress roles for the current request.
	 *
	 * When WP_Roles::$use_db is false, WordPress rebuilds roles from the
	 * $wp_user_roles configuration on every request. The fixed plugin policy
	 * must therefore be enforced before any plugin route or service is exposed,
	 * rather than trusting an in-memory mutation from the upgrade request.
	 *
	 * @phpstan-impure Reconciles persistent roles and refreshes the current user.
	 */
	public static function ensure_runtime_role_policy(): bool {
		$roles = wp_roles();
		if ( $roles->use_db ) {
			return true;
		}
		if ( ! self::install() ) {
			return false;
		}

		$current_user = wp_get_current_user();
		if ( $current_user instanceof \WP_User && $current_user->exists() ) {
			$current_user->for_site( get_current_blog_id() );
		}
		return true;
	}

	/**
	 * Create or reconcile one plugin-owned least-privilege role.
	 *
	 * @param string            $role         Stable role slug.
	 * @param string            $display_name Translated display name.
	 * @param array<int,string> $capabilities Canonical default capabilities.
	 */
	private static function install_role( string $role, string $display_name, array $capabilities ): bool {
		$defaults = array( 'read' => true );
		foreach ( $capabilities as $capability ) {
			$defaults[ $capability ] = true;
		}
		add_role( $role, $display_name, $defaults );

		$stored_role = get_role( $role );
		if ( ! $stored_role instanceof \WP_Role ) {
			return false;
		}
		$stored_role->add_cap( 'read' );
		$allowed = array_fill_keys( array_merge( array( 'read' ), $capabilities ), true );
		foreach ( array_keys( $stored_role->capabilities ) as $capability ) {
			if ( ! isset( $allowed[ (string) $capability ] ) ) {
				$stored_role->remove_cap( (string) $capability );
			}
		}
		foreach ( $capabilities as $capability ) {
			$stored_role->add_cap( $capability );
		}
		$actual   = array_keys(
			array_filter(
				$stored_role->capabilities,
				static fn ( mixed $granted ): bool => true === $granted
			)
		);
		$expected = array_keys( $allowed );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $expected === $actual;
	}

	/**
	 * Verify the role policy from the raw persisted WordPress option.
	 *
	 * WP_Role mutators update their in-memory object even when update_option()
	 * fails, and they do not return the write result. Reading the option table
	 * directly ensures an in-memory success cannot advance the schema version.
	 */
	private static function persisted_role_policy_matches(): bool {
		global $wpdb;

		$roles = wp_roles();
		if ( $roles->use_db ) {
			$raw       = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
					$wpdb->options,
					$roles->role_key
				)
			);
			$persisted = is_string( $raw ) ? maybe_unserialize( $raw ) : null;
		} else {
			$persisted = $roles->roles;
		}
		if ( ! is_array( $persisted ) ) {
			return false;
		}

		foreach ( self::plugin_roles() as $role ) {
			$stored = $persisted[ $role ]['capabilities'] ?? null;
			if ( ! is_array( $stored ) ) {
				return false;
			}
			$expected = array_fill_keys( array_merge( array( 'read' ), self::role_defaults( $role ) ), true );
			ksort( $stored, SORT_STRING );
			ksort( $expected, SORT_STRING );
			if ( $expected !== $stored ) {
				return false;
			}
		}

		foreach ( $persisted as $role_slug => $definition ) {
			$role_slug = (string) $role_slug;
			if ( in_array( $role_slug, self::plugin_roles(), true ) ) {
				continue;
			}
			$stored = is_array( $definition ) ? ( $definition['capabilities'] ?? null ) : null;
			if ( ! is_array( $stored ) ) {
				return false;
			}
			foreach ( self::all() as $capability ) {
				$expected = 'administrator' === $role_slug && self::MANAGE_ACCESS === $capability;
				if (
					( $expected && ( ! array_key_exists( $capability, $stored ) || true !== $stored[ $capability ] ) )
					|| ( ! $expected && array_key_exists( $capability, $stored ) )
				) {
					return false;
				}
			}
		}
		return isset( $persisted['administrator'] );
	}

	/**
	 * Build a deterministic migration plan before role definitions are changed.
	 *
	 * Existing managed accounts store explicit direct true/false capability
	 * values, so updating a WordPress role alone would leave the UI label and
	 * effective access out of sync. The plan derives one of the four fixed role
	 * profiles from the old role and effective capability state. Accounts with
	 * an arbitrary partial profile and no plugin role are scrubbed fail closed.
	 *
	 * @param string $installed     Previously installed schema version.
	 * @param bool   $fresh_install Whether this is a new empty installation.
	 *
	 * @return list<array{userId:int,role:string,rewrite:bool,preservedRoles:list<string>,sourceRoles:list<string>,sourceCapabilities:list<string>,sourceEffectiveCapabilities:list<string>,sourceGroups:list<int>,activeGroups:list<int>}>
	 * @throws \RuntimeException When the WordPress user snapshot cannot be verified.
	 */
	public static function role_policy_migration_plan( string $installed, bool $fresh_install ): array {
		if ( $fresh_install || version_compare( $installed, self::ROLE_POLICY_VERSION, '>=' ) ) {
			return array();
		}

		$plan          = array();
		$active_groups = Access::verified_active_group_ids();
		$user_ids      = self::site_user_id_snapshot();

		foreach ( array_chunk( $user_ids, 200 ) as $batch ) {
			$users = self::site_users_for_ids( $batch );
			foreach ( $users as $user ) {
				$plugin_roles  = self::user_plugin_roles( $user );
				$source_groups = Access::verified_user_groups( (int) $user->ID );
				if (
					self::ROLE_POLICY_VERSION === (string) get_user_meta( (int) $user->ID, self::ROLE_POLICY_USER_META, true )
					&& self::user_has_current_role_policy( $user, $source_groups, $active_groups )
				) {
					continue;
				}
				$direct                = self::direct_canonical_capabilities( $user );
				$direct_keys           = array_values(
					array_intersect(
						array_merge( self::all(), self::plugin_roles() ),
						array_map( 'strval', array_keys( $user->caps ) )
					)
				);
				$effective             = self::effective_canonical_capabilities( $user );
				$pending               = (string) get_user_meta( (int) $user->ID, self::ROLE_POLICY_PENDING_META, true );
				$administrator         = in_array( 'administrator', array_map( 'strval', $user->roles ), true );
				$needs_recovery_repair = $administrator
					&& ! in_array( self::ROLE_COORDINATOR, $plugin_roles, true )
					&& array_key_exists( self::MANAGE_ACCESS, $user->caps );
				$is_recovery           = array() === $plugin_roles
					&& array( self::MANAGE_ACCESS ) === $effective
					&& $administrator;
				if ( 'none' === $pending ) {
					$target_role = '';
				} elseif ( in_array( $pending, self::plugin_roles(), true ) ) {
					$target_role = self::profile_is_covered( $pending, $effective ) ? $pending : '';
				} elseif ( '' !== $pending ) {
					$target_role = '';
				} elseif ( $is_recovery ) {
					if ( ! $needs_recovery_repair ) {
						continue;
					}
					$target_role = '';
				} else {
					$target_role = self::migration_target_role(
						$plugin_roles,
						$effective,
						$administrator && ! in_array( self::ROLE_COORDINATOR, $plugin_roles, true )
					);
					if ( null === $target_role ) {
						if (
							array() === $plugin_roles
							&& array() === $direct_keys
							&& array() === $effective
							&& ! $needs_recovery_repair
						) {
							continue;
						}
						$target_role = '';
					}
				}
				if (
					'' !== $target_role
					&& ! self::role_scope_satisfies_policy(
						$target_role,
						(int) $user->ID,
						$source_groups,
						$active_groups
					)
				) {
					$group_fallback = array() !== $plugin_roles
						&& self::profile_is_covered( self::ROLE_GROUP_OVERSEER, $effective )
						&& self::role_scope_satisfies_policy(
							self::ROLE_GROUP_OVERSEER,
							(int) $user->ID,
							$source_groups,
							$active_groups
						);
					$target_role    = $group_fallback ? self::ROLE_GROUP_OVERSEER : '';
				}
				$plan[] = array(
					'userId'                      => (int) $user->ID,
					'role'                        => $target_role,
					'rewrite'                     => '' === $target_role
						? ! self::user_has_exact_deactivated_profile( $user )
						: ! self::user_has_exact_profile( $user, $target_role ),
					'preservedRoles'              => array_values(
						array_filter(
							array_map( 'strval', $user->roles ),
							static fn ( string $role ): bool => ! in_array( $role, self::plugin_roles(), true )
						)
					),
					'sourceRoles'                 => $plugin_roles,
					'sourceCapabilities'          => $direct,
					'sourceEffectiveCapabilities' => $effective,
					'sourceGroups'                => $source_groups,
					'activeGroups'                => $active_groups,
				);
			}
		}

		return $plan;
	}

	/**
	 * Capture a stable, sorted snapshot of every current-site WordPress user ID.
	 *
	 * A snapshot prevents offset shifts when an unrelated core user deletion
	 * races a one-time role migration or an explicitly armed uninstall purge.
	 *
	 * @return list<int>
	 * @throws \RuntimeException When the WordPress user snapshot cannot be verified.
	 */
	private static function site_user_id_snapshot(): array {
		global $wpdb;

		$wpdb->last_error = '';
		$rows             = get_users(
			array(
				'blog_id'       => get_current_blog_id(),
				'fields'        => 'ID',
				'number'        => -1,
				'orderby'       => 'ID',
				'order'         => 'ASC',
				'count_total'   => false,
				'cache_results' => false,
			)
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'WordPress users could not be read for role-policy migration.' );
		}

		$user_ids = array();
		foreach ( $rows as $row ) {
			if ( ! is_int( $row ) && ( ! is_string( $row ) || ! ctype_digit( $row ) ) ) {
				throw new \RuntimeException( 'An invalid WordPress user was returned during role-policy migration.' );
			}
			$user_id = absint( $row );
			if ( $user_id <= 0 ) {
				throw new \RuntimeException( 'An invalid WordPress user was returned during role-policy migration.' );
			}
			$user_ids[ $user_id ] = true;
		}
		$user_ids = array_map( 'intval', array_keys( $user_ids ) );
		sort( $user_ids, SORT_NUMERIC );
		return $user_ids;
	}

	/**
	 * Read one bounded batch from a previously captured site-user snapshot.
	 *
	 * Missing IDs are tolerated because a core user may be deleted after the
	 * snapshot. Unexpected IDs, malformed rows, duplicates, and database errors
	 * fail closed.
	 *
	 * @param array<int> $user_ids Snapshot IDs to read.
	 *
	 * @return list<\WP_User>
	 * @throws \RuntimeException When the requested batch cannot be verified.
	 * @phpstan-param list<int> $user_ids
	 */
	private static function site_users_for_ids( array $user_ids ): array {
		global $wpdb;

		$wpdb->last_error = '';
		$users            = get_users(
			array(
				'blog_id'       => get_current_blog_id(),
				'include'       => $user_ids,
				'number'        => count( $user_ids ),
				'orderby'       => 'ID',
				'order'         => 'ASC',
				'count_total'   => false,
				'cache_results' => false,
			)
		);
		if ( ! is_array( $users ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'WordPress users could not be read for role-policy migration.' );
		}

		$expected = array_fill_keys( $user_ids, true );
		$seen     = array();
		foreach ( $users as $user ) {
			if (
				! $user instanceof \WP_User
				|| ! isset( $expected[ (int) $user->ID ] )
				|| isset( $seen[ (int) $user->ID ] )
			) {
				throw new \RuntimeException( 'An invalid WordPress user was returned during role-policy migration.' );
			}
			$seen[ (int) $user->ID ] = true;
		}
		return array_values( $users );
	}

	/**
	 * Apply a precomputed role-policy plan under the access-provisioning lock.
	 *
	 * Every changed account loses browser and administrator-device sessions
	 * before its exact role profile is written. A failed write or audit leaves
	 * the schema version unchanged so the idempotent migration can retry.
	 *
	 * @param list<array{userId:int,role:string,rewrite:bool,preservedRoles:list<string>,sourceRoles:list<string>,sourceCapabilities:list<string>,sourceEffectiveCapabilities:list<string>,sourceGroups:list<int>,activeGroups:list<int>}> $plan Migration plan.
	 */
	public static function apply_role_policy_migration( array $plan ): bool {
		if ( array() === $plan ) {
			return true;
		}

		try {
			return Access::with_provisioning_lock(
				static function () use ( $plan ): bool {
					foreach ( $plan as $item ) {
						$user_id = (int) ( $item['userId'] ?? 0 );
						$role    = (string) ( $item['role'] ?? '' );
						$rewrite = true === ( $item['rewrite'] ?? null );
						$user    = get_user_by( 'id', $user_id );
						if ( ! $user instanceof \WP_User || ( '' !== $role && ! in_array( $role, self::plugin_roles(), true ) ) ) {
							return self::role_policy_migration_failed( $user_id, 'invalid_plan', $role );
						}
						$preserved_roles = array_values(
							array_filter(
								array_map( 'strval', $user->roles ),
								static fn ( string $stored_role ): bool => ! in_array( $stored_role, self::plugin_roles(), true )
							)
						);
						if ( array_values( $item['preservedRoles'] ?? array() ) !== $preserved_roles ) {
							return self::role_policy_migration_failed( $user_id, 'roles_changed', $role );
						}
						$current_plugin_roles = self::user_plugin_roles( $user );
						$current_direct       = self::direct_canonical_capabilities( $user );
						$current_effective    = self::effective_canonical_capabilities( $user );
						$current_groups       = Access::verified_user_groups( $user_id );
						$current_active       = Access::verified_active_group_ids();
						$source_effective     = array_values(
							array_map( 'strval', $item['sourceEffectiveCapabilities'] ?? array() )
						);
						if (
							array_values( $item['sourceRoles'] ?? array() ) !== $current_plugin_roles
							|| array_values( $item['sourceCapabilities'] ?? array() ) !== $current_direct
							|| $source_effective !== $current_effective
							|| array_values( $item['sourceGroups'] ?? array() ) !== $current_groups
							|| array_values( $item['activeGroups'] ?? array() ) !== $current_active
							|| array_diff( $source_effective, self::assignable() )
						) {
							return self::role_policy_migration_failed( $user_id, 'source_changed', $role );
						}
						if (
							'' !== $role
							&& ! self::role_scope_satisfies_policy(
								$role,
								$user_id,
								$current_groups,
								$current_active
							)
						) {
							return self::role_policy_migration_failed( $user_id, 'scope_mismatch', $role );
						}

						$administrator_recovery = in_array( 'administrator', $preserved_roles, true )
							&& ! in_array( self::ROLE_COORDINATOR, $current_plugin_roles, true );
						$authorized_expansion   = self::ROLE_COORDINATOR === $role
							&& ! $administrator_recovery
							&& in_array( self::MANAGE_ACCESS, $source_effective, true );
						if (
							'' !== $role
							&& ! self::profile_is_covered( $role, $source_effective )
							&& ! $authorized_expansion
						) {
							return self::role_policy_migration_failed( $user_id, 'profile_expansion', $role );
						}

						$role_capabilities = '' === $role ? array() : self::role_defaults( $role );
						$capabilities      = self::with_administrator_recovery( $preserved_roles, $role_capabilities );
						$plugin_roles      = '' === $role ? array() : array( $role );
						$added_count       = count( array_diff( $capabilities, $source_effective ) );
						$removed_count     = count( array_diff( $source_effective, $capabilities ) );
						if (
							$rewrite
							&& ! in_array( self::MANAGE_ACCESS, $capabilities, true )
							&& user_can( $user, self::MANAGE_ACCESS )
							&& ! Access::has_other_effective_access_manager( $user_id )
						) {
							return self::role_policy_migration_failed( $user_id, 'last_access_manager', $role );
						}
						$pending = '' === $role ? 'none' : $role;
						update_user_meta( $user_id, self::ROLE_POLICY_PENDING_META, $pending );
						if ( (string) get_user_meta( $user_id, self::ROLE_POLICY_PENDING_META, true ) !== $pending ) {
							return self::role_policy_migration_failed( $user_id, 'pending_marker', $role );
						}
						if ( false === Audit::log(
							'access.role_policy_migration_started',
							'wp_user',
							(string) $user_id,
							null,
							'started',
							array(
								'added_count'             => $added_count,
								'group_count'             => count( $current_groups ),
								'removed_count'           => $removed_count,
								'role_count'              => count( $plugin_roles ),
								'source_capability_count' => count( $source_effective ),
								'source_role_count'       => count( $current_plugin_roles ),
								'target_role'             => '' === $role ? 'none' : $role,
							)
						) ) {
							return self::role_policy_migration_failed( $user_id, 'start_audit', $role );
						}
						if ( $rewrite ) {
							Mobile::revoke_user_devices( $user_id );
							\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
							if ( ! Access::persist_exact_user_access_state( $user_id, $preserved_roles, $plugin_roles, $role_capabilities ) ) {
								return self::role_policy_migration_failed( $user_id, 'persist_profile', $role );
							}
						}
						$verified_user   = get_user_by( 'id', $user_id );
						$verified_groups = Access::verified_user_groups( $user_id );
						if (
							! $verified_user instanceof \WP_User
							|| ! self::user_has_current_role_policy( $verified_user, $verified_groups, $current_active )
						) {
							return self::role_policy_migration_failed( $user_id, 'verify_profile', $role );
						}
						if ( false === Audit::log(
							'access.role_policy_migrated',
							'wp_user',
							(string) $user_id,
							null,
							'success',
							array(
								'added_count'             => $added_count,
								'group_count'             => count( $verified_groups ),
								'removed_count'           => $removed_count,
								'role_count'              => count( $plugin_roles ),
								'source_capability_count' => count( $source_effective ),
								'source_role_count'       => count( $current_plugin_roles ),
								'target_role'             => '' === $role ? 'none' : $role,
							)
						) ) {
							return self::role_policy_migration_failed( $user_id, 'completion_audit', $role );
						}
						if (
							! delete_user_meta( $user_id, self::ROLE_POLICY_PENDING_META )
							|| metadata_exists( 'user', $user_id, self::ROLE_POLICY_PENDING_META )
						) {
							return self::role_policy_migration_failed( $user_id, 'clear_pending_marker', $role );
						}
						update_user_meta( $user_id, self::ROLE_POLICY_USER_META, self::ROLE_POLICY_VERSION );
						if ( self::ROLE_POLICY_VERSION !== (string) get_user_meta( $user_id, self::ROLE_POLICY_USER_META, true ) ) {
							return self::role_policy_migration_failed( $user_id, 'completion_marker', $role );
						}
					}
					return true;
				}
			);
		} catch ( \Throwable ) {
			return self::role_policy_migration_failed( 0, 'exception', '' );
		}
	}

	/**
	 * Record a fail-closed role-policy migration abort without personal data.
	 *
	 * If the audit table itself is unavailable, emit the existing internal-error
	 * signal so site health still exposes the failed migration.
	 *
	 * @param int    $user_id Affected WordPress user, or zero before resolution.
	 * @param string $stage   Stable failure stage identifier.
	 * @param string $role    Intended fixed role, or an empty deactivation.
	 */
	private static function role_policy_migration_failed( int $user_id, string $stage, string $role ): bool {
		try {
			$logged = Audit::log(
				'access.role_policy_migration_failed',
				'wp_user',
				$user_id > 0 ? (string) $user_id : null,
				null,
				'failure',
				array(
					'error_code'  => 'migration_aborted',
					'stage'       => $stage,
					'target_role' => '' === $role ? 'none' : $role,
				)
			);
		} catch ( \Throwable ) {
			$logged = false;
		}
		if ( false === $logged ) {
			do_action( 'clm_overseer_internal_error', 'role_policy_migration', $stage );
		}
		return false;
	}

	/**
	 * Canonical capabilities explicitly granted in one user's direct cap map.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 *
	 * @return list<string>
	 */
	private static function direct_canonical_capabilities( \WP_User $user ): array {
		$enabled = array();
		foreach ( self::assignable() as $capability ) {
			if ( true === ( $user->caps[ $capability ] ?? false ) ) {
				$enabled[] = $capability;
				continue;
			}
			foreach ( self::aliases_for( $capability ) as $legacy ) {
				if ( true === ( $user->caps[ $legacy ] ?? false ) ) {
					$enabled[] = $capability;
					break;
				}
			}
		}
		return array_values( array_unique( $enabled ) );
	}

	/**
	 * Canonical capabilities effectively granted through direct or role state.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 *
	 * @return list<string>
	 */
	private static function effective_canonical_capabilities( \WP_User $user ): array {
		$enabled = array();
		foreach ( self::assignable() as $capability ) {
			if ( user_can( $user, $capability ) ) {
				$enabled[] = $capability;
				continue;
			}
			foreach ( self::aliases_for( $capability ) as $legacy ) {
				if ( user_can( $user, $legacy ) ) {
					$enabled[] = $capability;
					break;
				}
			}
		}
		return array_values( array_unique( $enabled ) );
	}

	/**
	 * Resolve a fixed role from legacy role keys and effective capabilities.
	 *
	 * A complete historical administration grant, or access-management
	 * authority that already permits self-provisioning, maps to Coordinator.
	 * Other no-role profiles return null so the caller can scrub them rather
	 * than inventing a broader operational role.
	 *
	 * @param array<int,string> $plugin_roles         Existing plugin role keys.
	 * @param array<int,string> $effective            Canonical effective capabilities.
	 * @param bool              $administrator_recovery Whether MANAGE_ACCESS comes from WordPress Administrator recovery.
	 *
	 * @phpstan-param list<string> $plugin_roles
	 * @phpstan-param list<string> $effective
	 */
	private static function migration_target_role(
		array $plugin_roles,
		array $effective,
		bool $administrator_recovery = false
	): ?string {
		if (
			in_array( self::ROLE_COORDINATOR, $plugin_roles, true )
			&& self::profile_is_covered( self::ROLE_COORDINATOR, $effective )
		) {
			return self::ROLE_COORDINATOR;
		}
		if (
			in_array( self::ROLE_SECRETARY, $plugin_roles, true )
			&& self::profile_is_covered( self::ROLE_SECRETARY, $effective )
		) {
			return self::ROLE_SECRETARY;
		}

		if ( self::profile_is_covered( self::ROLE_COORDINATOR, $effective ) ) {
			return self::ROLE_COORDINATOR;
		}
		if ( ! $administrator_recovery && in_array( self::MANAGE_ACCESS, $effective, true ) ) {
			// Access management already permits the holder to provision the full
			// profile, so Coordinator preserves rather than expands authority.
			return self::ROLE_COORDINATOR;
		}
		if ( array() === $plugin_roles ) {
			return null;
		}

		if (
			in_array( self::MANAGE_MEETING_PROGRAM, $effective, true )
			&& self::profile_is_covered( self::ROLE_SECRETARY, $effective )
		) {
			return self::ROLE_SECRETARY;
		}
		if (
			(
				in_array( self::ROLE_SERVICE_OVERSEER, $plugin_roles, true )
				|| in_array( self::MANAGE_TERRITORIES, $effective, true )
				|| in_array( self::MANAGE_SERVICE_SCHEDULE, $effective, true )
			)
			&& self::profile_is_covered( self::ROLE_SERVICE_OVERSEER, $effective )
		) {
			return self::ROLE_SERVICE_OVERSEER;
		}
		return self::profile_is_covered( self::ROLE_GROUP_OVERSEER, $effective )
			? self::ROLE_GROUP_OVERSEER
			: null;
	}

	/**
	 * Determine whether a source capability set already covers a fixed profile.
	 *
	 * Migration may preserve or reduce operational authority, but it must never
	 * add a profile capability merely because a legacy role slug or one signal
	 * capability resembles the target role. The one deliberate exception is the
	 * 1.0.45 Secretary expansion: a source covering the legacy Secretary profile
	 * qualifies, so existing Secretaries gain the current profile rather than
	 * being demoted.
	 *
	 * @param string            $role      Fixed plugin role.
	 * @param array<int,string> $effective Canonical source capabilities.
	 */
	private static function profile_is_covered( string $role, array $effective ): bool {
		$defaults = self::ROLE_SECRETARY === $role
			? self::legacy_secretary_defaults()
			: self::role_defaults( $role );
		return array() !== $defaults && array() === array_diff( $defaults, $effective );
	}

	/**
	 * Whether one account currently satisfies an exact fixed or deactivated policy.
	 *
	 * @param \WP_User       $user          WordPress account to inspect.
	 * @param array<int,int> $groups        Verified authoritative active scopes.
	 * @param array<int,int> $active_groups Verified complete active-group set.
	 */
	private static function user_has_current_role_policy(
		\WP_User $user,
		array $groups,
		array $active_groups
	): bool {
		$plugin_roles = self::user_plugin_roles( $user );
		if ( array() === $plugin_roles ) {
			return self::user_has_exact_deactivated_profile( $user );
		}
		if (
			1 !== count( $plugin_roles )
			|| ! self::role_scope_satisfies_policy(
				$plugin_roles[0],
				(int) $user->ID,
				$groups,
				$active_groups
			)
		) {
			return false;
		}

		$role = $plugin_roles[0];
		return self::user_has_exact_profile( $user, $role );
	}

	/**
	 * Verify one role's authoritative scope contract during policy migration.
	 *
	 * Ordinary operational accounts require at least one real active group.
	 * The only empty-site exception is the exact Coordinator authority already
	 * held by the accountable first-run operator. The marker grants nothing; it
	 * merely identifies whose existing full administration may survive migration
	 * while the access tables remain verifiably unconfigured.
	 *
	 * @param string         $role          Fixed plugin role.
	 * @param int            $user_id       WordPress user identifier.
	 * @param array<int,int> $groups        Verified authoritative active scopes.
	 * @param array<int,int> $active_groups Verified complete active-group set.
	 */
	private static function role_scope_satisfies_policy(
		string $role,
		int $user_id,
		array $groups,
		array $active_groups
	): bool {
		if ( array() === $groups ) {
			return self::ROLE_COORDINATOR === $role
				&& self::is_unconfigured_bootstrap_operator( $user_id );
		}
		if ( array() === $active_groups ) {
			return false;
		}
		return ! self::role_requires_all_groups( $role ) || $groups === $active_groups;
	}

	/**
	 * Match the accountable operator recorded for unconfigured first-run setup.
	 *
	 * Both CLI and browser marker shapes are validated exactly. Expired browser
	 * setup windows still identify the same operator because recovery continues
	 * through a new authenticated WordPress session. Consumed, malformed, or
	 * mismatched markers fail closed.
	 *
	 * @param int $user_id WordPress user identifier.
	 */
	private static function is_unconfigured_bootstrap_operator( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$state = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null );
		if ( ! is_array( $state ) || ! is_int( $state['user_id'] ?? null ) || $user_id !== $state['user_id'] ) {
			return false;
		}

		$keys = array_keys( $state );
		if ( array( 'user_id', 'status' ) === $keys ) {
			$valid = 'awaiting_actor' === $state['status'];
		} else {
			$valid = array( 'user_id', 'status', 'session', 'expires_at' ) === $keys
				&& in_array( $state['status'], array( 'pending', 'in_progress' ), true )
				&& is_string( $state['session'] )
				&& 1 === preg_match( '/\A[0-9a-f]{64}\z/', $state['session'] )
				&& is_int( $state['expires_at'] )
				&& $state['expires_at'] > 0;
		}

		return $valid && Installer::bootstrap_access_is_unconfigured();
	}

	/**
	 * Verify every user after migration, including accounts created concurrently.
	 *
	 * Unmanaged WordPress users remain valid when they have no plugin role,
	 * direct plugin capability key, or effective operational capability.
	 * Administrator recovery is the sole effective-capability exception.
	 */
	private static function role_policy_users_are_reconciled(): bool {
		try {
			$active_groups = Access::verified_active_group_ids();
			$user_ids      = self::site_user_id_snapshot();
			foreach ( array_chunk( $user_ids, 200 ) as $batch ) {
				foreach ( self::site_users_for_ids( $batch ) as $user ) {
					$user_id = (int) $user->ID;
					$groups  = Access::verified_user_groups( $user_id );
					if (
						self::ROLE_POLICY_VERSION === (string) get_user_meta( $user_id, self::ROLE_POLICY_USER_META, true )
						&& self::user_has_current_role_policy( $user, $groups, $active_groups )
					) {
						continue;
					}

					$plugin_roles = self::user_plugin_roles( $user );
					$direct_keys  = array_intersect(
						array_merge( self::all(), self::plugin_roles() ),
						array_map( 'strval', array_keys( $user->caps ) )
					);
					$effective    = self::effective_canonical_capabilities( $user );
					if ( in_array( 'administrator', array_map( 'strval', $user->roles ), true ) ) {
						$effective = array_values(
							array_diff( $effective, array( self::MANAGE_ACCESS ) )
						);
					}
					if ( array() === $plugin_roles && array() === $direct_keys && array() === $effective ) {
						continue;
					}
					return false;
				}
			}
			return self::site_user_id_snapshot() === $user_ids
				&& Access::verified_active_group_ids() === $active_groups;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Whether an account has a fully explicit, fail-closed deactivated profile.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 */
	private static function user_has_exact_deactivated_profile( \WP_User $user ): bool {
		if (
			self::user_plugin_roles( $user )
			|| array_intersect( self::plugin_roles(), array_map( 'strval', array_keys( $user->caps ) ) )
		) {
			return false;
		}
		return self::user_capability_profile_matches( $user, array() );
	}

	/**
	 * Whether one user's stored plugin role and every direct cap match a profile.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @param string   $role Expected fixed plugin role.
	 */
	private static function user_has_exact_profile( \WP_User $user, string $role ): bool {
		$actual_roles = self::user_plugin_roles( $user );
		if ( array( $role ) !== $actual_roles ) {
			return false;
		}
		return self::user_capability_profile_matches( $user, self::role_defaults( $role ) );
	}

	/**
	 * Read fixed role signals from both recognized roles and raw usermeta keys.
	 *
	 * WordPress omits a true stored role key from WP_User::$roles when an
	 * external $wp_user_roles configuration does not define that slug. The raw
	 * true key remains an intentional migration signal; a present false key is
	 * malformed state to scrub, never a role grant. Fixed-profile coverage and
	 * exact persistence checks still prevent a true signal from expanding access.
	 *
	 * @param \WP_User $user WordPress account to inspect.
	 * @return list<string> Plugin role signals in fixed policy order.
	 */
	private static function user_plugin_roles( \WP_User $user ): array {
		$recognized = array_fill_keys( array_map( 'strval', $user->roles ), true );
		return array_values(
			array_filter(
				self::plugin_roles(),
				static function ( string $role ) use ( $recognized, $user ): bool {
					if ( array_key_exists( $role, $user->caps ) ) {
						return true === $user->caps[ $role ];
					}
					return isset( $recognized[ $role ] );
				}
			)
		);
	}

	/**
	 * Verify one user's direct and effective capabilities against an operational profile.
	 *
	 * Administrator recovery is expected only through the WordPress role. Its
	 * direct MANAGE_ACCESS key must be absent so changing the WordPress role also
	 * removes recovery and a stale direct false cannot mask it.
	 *
	 * @param \WP_User          $user    WordPress account to inspect.
	 * @param array<int,string> $enabled Operational direct capabilities.
	 */
	private static function user_capability_profile_matches( \WP_User $user, array $enabled ): bool {
		$enabled                = array_values( array_unique( array_map( 'strval', $enabled ) ) );
		$effective              = array_fill_keys( self::with_administrator_recovery( $user->roles, $enabled ), true );
		$direct                 = array_fill_keys( $enabled, true );
		$administrator_recovery = in_array( 'administrator', array_map( 'strval', $user->roles ), true )
			&& ! isset( $direct[ self::MANAGE_ACCESS ] );
		foreach ( self::all() as $capability ) {
			$direct_expected = isset( $direct[ $capability ] );
			if ( $administrator_recovery && self::MANAGE_ACCESS === $capability ) {
				if ( array_key_exists( $capability, $user->caps ) ) {
					return false;
				}
			} elseif (
				! array_key_exists( $capability, $user->caps )
				|| ( true === $user->caps[ $capability ] ) !== $direct_expected
			) {
				return false;
			}
			if ( user_can( $user, $capability ) !== isset( $effective[ $capability ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Migrate the legacy role's visible name without replacing its stable slug.
	 *
	 * WordPress ignores a new display name when add_role() receives an existing
	 * role. Only the known legacy default is changed so a customized role name is
	 * preserved. This runs on init so translations are available safely.
	 */
	public static function migrate_legacy_role_display_name(): void {
		$roles = wp_roles();
		$role  = $roles->roles[ self::ROLE_OVERSEER ] ?? null;

		if ( ! is_array( $role ) || ! is_string( $role['name'] ?? null ) || ! self::is_legacy_role_display_name( $role['name'] ) ) {
			return;
		}

		$display_name = __( 'Congregation Assistant Group Overseer', 'clm-overseer-suite' );

		$roles->roles[ self::ROLE_OVERSEER ]['name'] = $display_name;
		$roles->role_names[ self::ROLE_OVERSEER ]    = $display_name;
		if ( $roles->use_db ) {
			update_option( $roles->role_key, $roles->roles );
		}
	}

	/**
	 * Return whether a stored role name is the plugin's legacy default.
	 *
	 * @param string $display_name Stored role display name.
	 * @return bool Whether the name should be migrated.
	 */
	private static function is_legacy_role_display_name( string $display_name ): bool {
		return in_array(
			$display_name,
			array_unique( array( 'CLM Group Overseer', __( 'CLM Group Overseer', 'clm-overseer-suite' ) ) ),
			true
		);
	}

	/**
	 * Activation must leave one exact Coordinator rather than an untyped bundle
	 * of direct capabilities. WordPress Administrator remains an independent
	 * recovery path and receives no operational profile by itself.
	 *
	 * @param int $user_id Activating WordPress user ID.
	 */
	public static function grant_bootstrap_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		$preserved_roles = array_values(
			array_filter(
				array_map( 'strval', $user->roles ),
				static fn ( string $role ): bool => ! in_array( $role, self::plugin_roles(), true )
			)
		);
		try {
			$stored = Access::with_provisioning_lock(
				static fn (): bool => Access::persist_exact_user_access_state(
					$user_id,
					$preserved_roles,
					array( self::ROLE_COORDINATOR ),
					self::coordinator_defaults()
				)
			);
		} catch ( \Throwable ) {
			return false;
		}
		if ( ! $stored ) {
			return false;
		}
		update_user_meta( $user_id, self::ROLE_POLICY_USER_META, self::ROLE_POLICY_VERSION );
		return self::ROLE_POLICY_VERSION === (string) get_user_meta( $user_id, self::ROLE_POLICY_USER_META, true );
	}

	/**
	 * Remove plugin capabilities only during an explicitly requested purge.
	 *
	 * @throws \RuntimeException When the current-site user snapshot cannot be verified.
	 */
	public static function uninstall(): void {
		$roles = wp_roles();

		foreach ( array_keys( $roles->roles ) as $role_name ) {
			$role = get_role( (string) $role_name );
			if ( ! $role instanceof \WP_Role ) {
				continue;
			}
			foreach ( self::all() as $capability ) {
				$role->remove_cap( $capability );
			}
		}

		// Direct capabilities were granted to the activating user. Snapshot IDs
		// before bounded reads so concurrent deletion cannot shift an offset and
		// leave a later user's direct capability or stale role key behind.
		foreach ( array_chunk( self::site_user_id_snapshot(), 200 ) as $batch ) {
			foreach ( self::site_users_for_ids( $batch ) as $user ) {
				$user_id = (int) $user->ID;
				foreach ( self::all() as $capability ) {
					$user->remove_cap( $capability );
				}
				delete_user_meta( $user_id, self::ROLE_POLICY_USER_META );
				delete_user_meta( $user_id, self::ROLE_POLICY_PENDING_META );
				// remove_role() only deletes the role definition; it does not clear
				// role keys already stored on user accounts. Remove those keys first
				// so a later reinstall cannot silently restore purged plugin access.
				foreach ( self::plugin_roles() as $plugin_role ) {
					$user->remove_role( $plugin_role );
				}
			}
		}

		foreach ( self::plugin_roles() as $role ) {
			remove_role( $role );
		}
	}
}
