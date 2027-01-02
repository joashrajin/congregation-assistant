<?php
/**
 * Capability and row-scope enforcement.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Special_Assignments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability and row-scope enforcement.
 *
 * The clm_overseer_groups table is authoritative. Usermeta is only a compatibility/cache
 * mirror and is never consulted to grant access. This prevents a stale or
 * manually edited meta value from expanding an overseer's data scope.
 */
final class Access {
	/** Usermeta key used for the non-authoritative group-scope mirror. */
	public const USER_META_GROUPS = 'clm_overseer_group_scopes';

	/**
	 * Request-local authoritative group-scope cache, keyed by user ID.
	 *
	 * @var array<int,list<int>>
	 */
	private static array $group_cache = array();

	/**
	 * Whether this request already holds the database provisioning lock.
	 *
	 * @var bool
	 */
	private static bool $provisioning_lock_held = false;

	/** Capabilities whose operational modules require every active group scope. */
	private const CONGREGATION_WIDE_CAPABILITIES = array(
		'clm_manage_meeting_program',
		'clm_manage_support_roster',
		'clm_manage_public_talks',
		'clm_manage_service_schedule',
		'clm_manage_shepherding',
		'clm_manage_security',
	);

	/**
	 * Return the current user's authoritative active group scopes.
	 *
	 * @return list<int> Active group IDs.
	 */
	public static function current_user_groups(): array {
		return self::user_groups( get_current_user_id() );
	}

	/**
	 * Serialize capability, role, and authoritative-scope changes as one policy
	 * operation across WordPress usermeta and plugin tables.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback Provisioning operation to serialize.
	 *
	 * @return T Callback result.
	 * @throws \RuntimeException When the database lock cannot be acquired.
	 */
	public static function with_provisioning_lock( callable $callback ): mixed {
		if ( self::$provisioning_lock_held ) {
			return $callback();
		}
		try {
			$name = Db::advisory_lock_name( 'clm_access_', 40, 'access-provisioning' );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is chained for internal diagnostics and is never rendered.
			throw new \RuntimeException( 'The access-provisioning lock is unavailable. Retry safely.', 0, $error );
		}

		return Db::with_advisory_lock(
			$name,
			5,
			static function () use ( $callback ): mixed {
				self::$provisioning_lock_held = true;
				// Duty changes commit under this lock. Validity read before it (for
				// example while a phone request authenticated) may be stale now.
				Special_Assignments::clear_cache();
				try {
					return $callback();
				} finally {
					self::$provisioning_lock_held = false;
				}
			},
			static function ( ?\Throwable $error ): never {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is chained for internal diagnostics and is never rendered.
				throw new \RuntimeException( 'The access-provisioning lock is unavailable. Retry safely.', 0, $error );
			},
			static function (): void {
				do_action( 'clm_overseer_internal_error', 'access_lock_release', 'release_failed' );
			}
		);
	}

	/**
	 * Determine whether another account is an effective access manager.
	 *
	 * Capability queries are deliberately not used here: WordPress can match a
	 * serialized direct-capability key whose stored value is false. Enumerating
	 * site users in bounded pages and applying user_can() is slower, but this is
	 * a rare recovery-path check and it reflects the effective authorization
	 * decision. The provisioning mutex serializes this check with every CLM
	 * access mutation.
	 *
	 * @param int $excluded_user_id User ID to exclude from the search.
	 *
	 * @return bool Whether another effective access manager exists.
	 */
	public static function has_other_effective_access_manager( int $excluded_user_id ): bool {
		return self::with_provisioning_lock(
			static function () use ( $excluded_user_id ): bool {
				$page       = 1;
				$batch_size = 100;
				do {
					$candidate_ids = get_users(
						array(
							'blog_id'     => get_current_blog_id(),
							'fields'      => 'ID',
							'number'      => $batch_size,
							'paged'       => $page,
							'orderby'     => 'ID',
							'order'       => 'ASC',
							'count_total' => false,
						)
					);
					$candidate_ids = is_array( $candidate_ids ) ? $candidate_ids : array();
					foreach ( $candidate_ids as $candidate_id ) {
						$candidate_id = absint( $candidate_id );
						if ( $candidate_id <= 0 || $candidate_id === $excluded_user_id ) {
							continue;
						}
						$candidate = get_user_by( 'id', $candidate_id );
						if ( $candidate instanceof \WP_User && user_can( $candidate, Capabilities::MANAGE_ACCESS ) ) {
							return true;
						}
					}
					$candidate_count = count( $candidate_ids );
					++$page;
				} while ( $batch_size === $candidate_count );

				return false;
			}
		);
	}

	/**
	 * Determine whether a user is the sole effective access manager.
	 *
	 * @param int $user_id User ID to inspect.
	 *
	 * @return bool Whether the user is the sole effective manager.
	 */
	public static function is_only_effective_access_manager( int $user_id ): bool {
		return self::with_provisioning_lock(
			static function () use ( $user_id ): bool {
				$user = get_user_by( 'id', $user_id );
				return $user instanceof \WP_User
					&& user_can( $user, Capabilities::MANAGE_ACCESS )
					&& ! self::has_other_effective_access_manager( $user_id );
			}
		);
	}

	/**
	 * Persist and then re-read the exact plugin-owned role/direct-cap state.
	 *
	 * Non-CLM roles are preserved and must still match the caller's snapshot.
	 * Every known CLM capability is written explicitly true or false so another
	 * ordinary role cannot expand it, except Administrator access recovery:
	 * MANAGE_ACCESS is inherited only from the WordPress role and its direct key
	 * is removed. Unknown direct capabilities in the CLM namespace are removed.
	 * Both the stored map and effective user_can() result must agree before
	 * authoritative group scope may be expanded.
	 *
	 * @param int                    $user_id             User ID to update.
	 * @param array<int,string>      $preserved_roles      Non-plugin role slugs to preserve.
	 * @param bool|array<int,string> $plugin_roles         Explicit plugin roles. A legacy true value means the group-overseer role only.
	 * @param array<int,string>      $enabled_capabilities Canonical plugin capabilities to enable.
	 *
	 * @return bool Whether the persisted state exactly matches the request.
	 */
	public static function persist_exact_user_access_state(
		int $user_id,
		array $preserved_roles,
		bool|array $plugin_roles,
		array $enabled_capabilities
	): bool {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		$known_plugin_roles = Capabilities::plugin_roles();
		if ( is_bool( $plugin_roles ) ) {
			// Backward compatibility is intentionally one-way: an old true flag can
			// restore only the historical group-overseer role, never the new role.
			$plugin_roles = $plugin_roles ? array( Capabilities::ROLE_OVERSEER ) : array();
		} else {
			$requested_roles = array_values( array_unique( array_map( 'strval', $plugin_roles ) ) );
			if ( array_diff( $requested_roles, $known_plugin_roles ) ) {
				return false;
			}
			$plugin_roles = $requested_roles;
		}

		$preserved_roles      = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $preserved_roles ),
					static fn ( string $role ): bool => '' !== $role && ! in_array( $role, Capabilities::plugin_roles(), true )
				)
			)
		);
		$enabled_capabilities = array_values( array_unique( array_map( 'strval', $enabled_capabilities ) ) );
		$administrator        = in_array( 'administrator', $preserved_roles, true );
		$coordinator          = in_array( Capabilities::ROLE_COORDINATOR, $plugin_roles, true );
		if ( $administrator && ! $coordinator ) {
			// A direct true grant would survive Administrator -> Subscriber, while
			// a direct false deny would mask the Administrator role grant. Removing
			// either form makes recovery follow the WordPress role lifecycle.
			$enabled_capabilities = array_values(
				array_diff( $enabled_capabilities, array( Capabilities::MANAGE_ACCESS ) )
			);
		}
		$known_capabilities = Capabilities::all();

		foreach ( $known_plugin_roles as $role ) {
			if ( in_array( $role, $plugin_roles, true ) ) {
				$user->add_role( $role );
			} else {
				$user->remove_role( $role );
				// Also remove a stale raw role key if WordPress no longer recognizes
				// the plugin role and remove_role() therefore cannot see it.
				$user->remove_cap( $role );
			}
		}

		$expected_roles = array_merge( $preserved_roles, $plugin_roles );
		foreach ( array_keys( $user->caps ) as $direct_key ) {
			$direct_key = (string) $direct_key;
			if (
				str_starts_with( $direct_key, 'clm_' )
				&& ! in_array( $direct_key, $known_plugin_roles, true )
				&& ! in_array( $direct_key, $known_capabilities, true )
				&& ! in_array( $direct_key, $expected_roles, true )
			) {
				$user->remove_cap( $direct_key );
			}
		}
		foreach ( $known_capabilities as $capability ) {
			if ( $administrator && ! $coordinator && Capabilities::MANAGE_ACCESS === $capability ) {
				$user->remove_cap( $capability );
			} else {
				$user->add_cap( $capability, in_array( $capability, $enabled_capabilities, true ) );
			}
		}

		clean_user_cache( $user_id );
		return self::user_access_state_matches( $user_id, $expected_roles, $enabled_capabilities );
	}

	/**
	 * Revoke every authoritative group scope without consulting current caps.
	 * This is reserved for compensation after WordPress usermeta persistence
	 * diverges; the caller already holds (or acquires) the provisioning mutex.
	 *
	 * @param int $user_id User ID whose scopes should be revoked.
	 *
	 * @return bool Whether all scopes were revoked and verified.
	 */
	public static function revoke_user_groups_fail_closed( int $user_id ): bool {
		return self::with_provisioning_lock(
			static function () use ( $user_id ): bool {
				global $wpdb;
				if ( $user_id <= 0 || false === $wpdb->query( 'START TRANSACTION' ) ) {
					return false;
				}
				$table = Installer::table( 'overseer_groups' );
				try {
					$result = $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL',
							$table,
							current_time( 'mysql', true ),
							$user_id
						)
					);
					if ( false === $result ) {
						throw new \RuntimeException( 'Unable to revoke group scopes.' );
					}
					$remaining = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked_at IS NULL',
							$table,
							$user_id
						)
					);
					if ( ! is_numeric( $remaining ) || 0 !== (int) $remaining || false === $wpdb->query( 'COMMIT' ) ) {
						throw new \RuntimeException( 'Unable to verify revoked group scopes.' );
					}
				} catch ( \Throwable $error ) {
					$wpdb->query( 'ROLLBACK' );
					return false;
				}

				unset( self::$group_cache[ $user_id ] );
				update_user_meta( $user_id, self::USER_META_GROUPS, array() );
				return true;
			}
		);
	}

	/**
	 * Remove only revoked scope rows created by a failed first-run finalization.
	 *
	 * The caller must have established before the attempt that this user had no
	 * prior scope history. Active rows fail closed and are never deleted here.
	 *
	 * @param int $user_id Bootstrap operator whose failed rows should be cleared.
	 * @return bool Whether no scope history remains.
	 */
	public static function clear_failed_bootstrap_scope_history( int $user_id ): bool {
		return self::with_provisioning_lock(
			static function () use ( $user_id ): bool {
				global $wpdb;
				if ( $user_id <= 0 || false === $wpdb->query( 'START TRANSACTION' ) ) {
					return false;
				}
				$table = Installer::table( 'overseer_groups' );
				try {
					$active = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked_at IS NULL',
							$table,
							$user_id
						)
					);
					if ( ! is_numeric( $active ) || 0 !== (int) $active ) {
						throw new \RuntimeException( 'Active bootstrap scopes cannot be cleared.' );
					}
					$deleted   = $wpdb->query(
						$wpdb->prepare(
							'DELETE FROM %i WHERE user_id = %d AND revoked_at IS NOT NULL',
							$table,
							$user_id
						)
					);
					$remaining = $wpdb->get_var(
						$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $table, $user_id )
					);
					if ( false === $deleted || ! is_numeric( $remaining ) || 0 !== (int) $remaining || false === $wpdb->query( 'COMMIT' ) ) {
						throw new \RuntimeException( 'Failed bootstrap scope history could not be cleared.' );
					}
				} catch ( \Throwable $error ) {
					$wpdb->query( 'ROLLBACK' );
					return false;
				}

				unset( self::$group_cache[ $user_id ] );
				update_user_meta( $user_id, self::USER_META_GROUPS, array() );
				return array() === (array) get_user_meta( $user_id, self::USER_META_GROUPS, true );
			}
		);
	}

	/**
	 * Return a user's authoritative active group scopes.
	 *
	 * @param int $user_id User ID to inspect.
	 *
	 * @return list<int> Active group IDs.
	 */
	public static function user_groups( int $user_id ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}
		if ( isset( self::$group_cache[ $user_id ] ) ) {
			return self::$group_cache[ $user_id ];
		}

		$table        = Installer::table( 'overseer_groups' );
		$groups_table = Installer::table( 'groups' );

		$wpdb->last_error = '';

		$rows   = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT og.group_id
				 FROM %i og
				 INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE og.user_id = %d AND og.revoked_at IS NULL
				 ORDER BY og.group_id',
				$table,
				$groups_table,
				$user_id
			)
		);
		$groups = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', is_array( $rows ) ? $rows : array() ),
					static fn ( int $group_id ): bool => $group_id > 0
				)
			)
		);
		if ( array() === $groups && '' !== trim( (string) $wpdb->last_error ) ) {
			// No access on a failed read, but don't remember that answer either:
			// the next question in this request reads again, and the mirror
			// keeps the groups it had.
			return $groups;
		}

		self::$group_cache[ $user_id ] = $groups;
		// Compatibility mirror only. Authorization never reads this value.
		$mirror = get_user_meta( $user_id, self::USER_META_GROUPS, true );
		if ( ! is_array( $mirror ) || $mirror !== $groups ) {
			update_user_meta( $user_id, self::USER_META_GROUPS, $groups );
		}
		return $groups;
	}

	/**
	 * Read one user's authoritative active scopes with database-error detection.
	 *
	 * One-time security migrations use this stricter reader instead of the
	 * request cache so a failed or malformed scope query cannot be mistaken for
	 * a valid empty assignment.
	 *
	 * @param int $user_id User ID to inspect.
	 *
	 * @return list<int> Verified active group IDs.
	 * @throws \RuntimeException When the authoritative scope query fails.
	 */
	public static function verified_user_groups( int $user_id ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			throw new \RuntimeException( 'An invalid user was requested for scope verification.' );
		}

		$table            = Installer::table( 'overseer_groups' );
		$groups_table     = Installer::table( 'groups' );
		$wpdb->last_error = '';
		$rows             = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT og.group_id
				 FROM %i og
				 INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE og.user_id = %d AND og.revoked_at IS NULL
				 ORDER BY og.group_id',
				$table,
				$groups_table,
				$user_id
			)
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Authoritative user scopes could not be read for role-policy migration.' );
		}

		$groups = array();
		foreach ( $rows as $row ) {
			if ( ! is_int( $row ) && ( ! is_string( $row ) || ! ctype_digit( $row ) ) ) {
				throw new \RuntimeException( 'An invalid group scope was returned for role-policy migration.' );
			}
			$group_id = absint( $row );
			if ( $group_id <= 0 ) {
				throw new \RuntimeException( 'An invalid group scope was returned for role-policy migration.' );
			}
			$groups[ $group_id ] = true;
		}
		$groups = array_map( 'intval', array_keys( $groups ) );
		sort( $groups, SORT_NUMERIC );
		return $groups;
	}

	/**
	 * Read authoritative active scopes for a bounded user directory with database-error detection.
	 *
	 * Mirrors verified_user_groups() in one IN query without reading or writing
	 * the request-local cache or compatibility usermeta mirror.
	 *
	 * @param array<int,int> $user_ids WordPress user IDs (at most 500).
	 *
	 * @return array<int,list<int>> Verified active group IDs keyed by user ID.
	 * @throws \RuntimeException When the authoritative scope directory query fails or returns invalid data.
	 */
	public static function verified_user_groups_for_users( array $user_ids ): array {
		global $wpdb;

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $user_ids ),
					static fn ( int $user_id ): bool => $user_id > 0
				)
			)
		);
		if ( array() === $user_ids ) {
			return array();
		}
		if ( count( $user_ids ) > 500 ) {
			throw new \RuntimeException( 'The authoritative user-scope directory request is too large.' );
		}

		$table            = Installer::table( 'overseer_groups' );
		$groups_table     = Installer::table( 'groups' );
		$placeholders     = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$wpdb->last_error = '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment is a counted list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated user-ID list.
			$wpdb->prepare(
				"SELECT og.user_id, og.group_id
				 FROM %i og
				 INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE og.user_id IN ($placeholders) AND og.revoked_at IS NULL
				 ORDER BY og.user_id, og.group_id",
				...array_merge( array( $table, $groups_table ), $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Authoritative user scopes could not be read for these accounts.' );
		}

		$buckets = array();
		foreach ( $user_ids as $user_id ) {
			$buckets[ $user_id ] = array();
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'An invalid group scope was returned for these accounts.' );
			}
			$raw_user  = $row['user_id'] ?? null;
			$raw_group = $row['group_id'] ?? null;
			if (
				( ! is_int( $raw_user ) && ( ! is_string( $raw_user ) || ! ctype_digit( $raw_user ) ) )
				|| ( ! is_int( $raw_group ) && ( ! is_string( $raw_group ) || ! ctype_digit( $raw_group ) ) )
			) {
				throw new \RuntimeException( 'An invalid group scope was returned for these accounts.' );
			}
			$user_id  = absint( $raw_user );
			$group_id = absint( $raw_group );
			if ( $user_id <= 0 || $group_id <= 0 ) {
				throw new \RuntimeException( 'An invalid group scope was returned for these accounts.' );
			}
			$buckets[ $user_id ][ $group_id ] = true;
		}

		$out = array();
		foreach ( $buckets as $user_id => $group_map ) {
			$groups = array_map( 'intval', array_keys( $group_map ) );
			sort( $groups, SORT_NUMERIC );
			$out[ $user_id ] = $groups;
		}
		ksort( $out, SORT_NUMERIC );
		return $out;
	}

	/**
	 * Whether a canonical capability requires explicit assignment to every active group.
	 *
	 * @param string $capability Canonical plugin capability.
	 */
	public static function is_congregation_wide_capability( string $capability ): bool {
		return in_array( $capability, self::CONGREGATION_WIDE_CAPABILITIES, true );
	}

	/**
	 * Read the complete active-group set with database-error detection.
	 *
	 * @return list<int> Verified active group IDs.
	 * @throws \RuntimeException When the active-group query fails.
	 */
	public static function verified_active_group_ids(): array {
		global $wpdb;

		$table            = Installer::table( 'groups' );
		$wpdb->last_error = '';
		$rows             = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id', $table )
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Active groups could not be read for role-policy migration.' );
		}

		$groups = array();
		foreach ( $rows as $row ) {
			if ( ! is_int( $row ) && ( ! is_string( $row ) || ! ctype_digit( $row ) ) ) {
				throw new \RuntimeException( 'An invalid active group was returned for role-policy migration.' );
			}
			$group_id = absint( $row );
			if ( $group_id <= 0 ) {
				throw new \RuntimeException( 'An invalid active group was returned for role-policy migration.' );
			}
			$groups[ $group_id ] = true;
		}
		$groups = array_map( 'intval', array_keys( $groups ) );
		sort( $groups, SORT_NUMERIC );
		return $groups;
	}

	/**
	 * Drop one request-local scope cache entry and rebuild its compatibility mirror.
	 *
	 * Authorization continues to come exclusively from the authoritative scope
	 * table. This is used after an atomic CLI migration provisions or retires
	 * groups in the same long-running process.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return list<int> Refreshed active group IDs.
	 */
	public static function refresh_user_groups( int $user_id ): array {
		unset( self::$group_cache[ $user_id ] );
		return self::user_groups( $user_id );
	}

	/**
	 * Drop what this request remembers about one account, and WordPress's cached
	 * copy of it, so that the next permission check reads the database again.
	 *
	 * A failed read elsewhere can leave an account without its roles in a
	 * persistent object cache. The account must be set as the current user
	 * again afterwards.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function forget_cached_account( int $user_id ): void {
		unset( self::$group_cache[ $user_id ] );
		Special_Assignments::clear_cache();
		clean_user_cache( $user_id );
		wp_cache_delete( $user_id, 'user_meta' );
		if ( get_current_user_id() === $user_id ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_set_current_user() keeps the object it has for the same ID, with the capabilities read before.
			$GLOBALS['current_user'] = null;
		}
	}

	/**
	 * Strictly refresh only one request-local authoritative scope cache entry.
	 *
	 * The legacy importer provisions group rows and overseer scopes inside its
	 * rollback-capable transaction. It must authorize later writes against that
	 * same transactional view without publishing the compatibility usermeta
	 * mirror before commit. Rollback callers invoke this method again after the
	 * transaction closes, restoring the cache from durable state.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return list<int> Refreshed active group IDs.
	 * @throws \RuntimeException When authoritative scope state cannot be read.
	 */
	public static function refresh_user_group_cache( int $user_id ): array {
		$groups                        = self::verified_user_groups( $user_id );
		self::$group_cache[ $user_id ] = $groups;
		return $groups;
	}

	/**
	 * Strictly refresh authoritative scopes and their compatibility mirror.
	 *
	 * The verified database read completes before either request cache or usermeta
	 * is changed. A transient read failure therefore leaves both previously known
	 * values intact instead of publishing an empty scope mirror.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return list<int> Refreshed active group IDs.
	 * @throws \RuntimeException When authoritative state cannot be read or mirrored.
	 */
	public static function refresh_user_groups_verified( int $user_id ): array {
		$groups = self::verified_user_groups( $user_id );
		$mirror = get_user_meta( $user_id, self::USER_META_GROUPS, true );
		if ( ! is_array( $mirror ) || $mirror !== $groups ) {
			if ( false === update_user_meta( $user_id, self::USER_META_GROUPS, $groups ) ) {
				throw new \RuntimeException( 'The verified user scope compatibility mirror could not be updated.' );
			}
		}
		self::$group_cache[ $user_id ] = $groups;
		return $groups;
	}

	/**
	 * Re-read only the current user's persisted capability state.
	 *
	 * Scope policy is deliberately left to the caller. The legacy importer uses
	 * this boundary while holding the provisioning mutex because an empty,
	 * otherwise pristine destination has a documented unscoped bootstrap path.
	 * Replacing the request user still makes later MANAGE_ACCESS checks consult
	 * the same freshly loaded identity.
	 *
	 * @param string $capability Canonical plugin capability.
	 * @return true|\WP_Error True when the freshly persisted capability is present.
	 */
	public static function refresh_current_user_capability( string $capability ): bool|\WP_Error {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new \WP_Error(
				'clm_authentication_required',
				__( 'Authentication is required.', 'clm-overseer-suite' ),
				array( 'status' => 401 )
			);
		}

		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User || ! self::user_has( $user, $capability ) ) {
			return new \WP_Error(
				'clm_forbidden',
				__( 'You do not have permission to perform this Congregation Assistant action.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replacing the authenticated user with the same user's freshly persisted capability state is the purpose of this security boundary.
		$GLOBALS['current_user'] = $user;
		return true;
	}

	/**
	 * Re-read the current user's capability and authoritative scope from durable
	 * storage before accessing protected data.
	 *
	 * A request may have loaded WordPress's global user object before an access
	 * update committed. Reading a fresh WP_User after clearing its object cache
	 * and special-assignment cache prevents a just-revoked capability or scope
	 * from surviving. Safe both under the provisioning mutex (writes) and without
	 * the lock (read-only endpoints and export snapshots).
	 *
	 * @param string $capability Canonical plugin capability.
	 * @return true|\WP_Error True when the freshly persisted state permits access.
	 */
	public static function refresh_current_user_permission( string $capability ): bool|\WP_Error {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new \WP_Error(
				'clm_authentication_required',
				__( 'Authentication is required.', 'clm-overseer-suite' ),
				array( 'status' => 401 )
			);
		}

		clean_user_cache( $user_id );
		// Servant duties are capabilities too; read them again with the user.
		Special_Assignments::clear_cache();
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error(
				'clm_forbidden',
				__( 'You do not have permission to perform this Congregation Assistant action.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		// WordPress keeps the request's current WP_User object separately from
		// the object cache. Replace that object with the freshly loaded instance
		// so capability checks performed later in the protected callback cannot
		// continue consulting pre-revocation role or direct-capability state.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replacing the authenticated user with the same user's freshly persisted capability state is the purpose of this security boundary.
		$GLOBALS['current_user'] = $user;
		if ( ! self::user_has( $user, $capability ) ) {
			return new \WP_Error(
				'clm_forbidden',
				__( 'You do not have permission to perform this Congregation Assistant action.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}

		$groups = self::refresh_user_groups( $user_id );
		if ( Capabilities::MANAGE_ACCESS !== $capability && array() === $groups ) {
			return new \WP_Error(
				'clm_group_scope_required',
				__( 'An active Congregation Assistant group assignment is required.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		if ( in_array( $capability, self::CONGREGATION_WIDE_CAPABILITIES, true ) && ! self::scopes_cover_all_active_groups( $groups ) ) {
			return new \WP_Error(
				'clm_congregation_scope_required',
				__( 'This congregation-wide responsibility requires an explicit assignment to every active group.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Run a read-only operation after re-reading the current user's capability,
	 * special-assignment, and authoritative group-scope state from the database,
	 * without acquiring the global access-provisioning lock.
	 *
	 * @template T
	 *
	 * @param string        $capability Canonical plugin capability.
	 * @param callable(): T $callback   Read-only callback to run when authorized.
	 *
	 * @return T|\WP_Error Callback result, or the fresh authorization error.
	 */
	public static function with_fresh_read_permission( string $capability, callable $callback ): mixed {
		$permission = self::refresh_current_user_permission( $capability );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		return $callback();
	}

	/**
	 * Determine whether the current user has a capability for a group.
	 *
	 * @param int    $group_id   Group ID to authorize.
	 * @param string $capability Canonical plugin capability.
	 *
	 * @return bool Whether the current user is authorized for the group.
	 */
	public static function user_can_group( int $group_id, string $capability ): bool {
		if ( $group_id <= 0 || ! self::current_user_has( $capability ) ) {
			return false;
		}
		return in_array( $group_id, self::current_user_groups(), true );
	}

	/**
	 * Permission callback suitable for REST/admin callers.
	 *
	 * @param string $capability Canonical plugin capability.
	 *
	 * @return true|\WP_Error True when permitted, otherwise an authorization error.
	 */
	public static function permission( string $capability ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'clm_authentication_required',
				__( 'Authentication is required.', 'clm-overseer-suite' ),
				array( 'status' => 401 )
			);
		}
		if ( ! self::current_user_has( $capability ) ) {
			return new \WP_Error(
				'clm_forbidden',
				__( 'You do not have permission to perform this Congregation Assistant action.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		// Access administration is the only recovery capability allowed without
		// an operational group. Every data/global-module capability still belongs
		// to an explicitly scoped group overseer; stale direct caps alone must not
		// preserve access after the last scope is revoked or a group is disabled.
		if ( Capabilities::MANAGE_ACCESS !== $capability && array() === self::current_user_groups() ) {
			return new \WP_Error(
				'clm_group_scope_required',
				__( 'An active Congregation Assistant group assignment is required.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		if ( in_array( $capability, self::CONGREGATION_WIDE_CAPABILITIES, true ) && ! self::current_user_has_all_active_groups() ) {
			return new \WP_Error(
				'clm_congregation_scope_required',
				__( 'This congregation-wide responsibility requires an explicit assignment to every active group.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Which of some accounts may do something now: permission() and
	 * user_can_group() for accounts other than the signed-in one.
	 *
	 * The same rule, read from the same places: one of the capabilities (a
	 * servant duty counts), at least one active group, every active group for
	 * a congregation-wide capability, and the group in question when there is
	 * one. For telling the people who can answer a request, where nobody who
	 * can answer it is signed in.
	 *
	 * @param array<int,\WP_User> $users        Accounts to check (at most 500).
	 * @param array<int,string>   $capabilities Canonical capabilities; any one of them is enough.
	 * @param int|null            $group_id     Group the account must hold as well, or null.
	 * @param bool                $every_group  Whether the account must hold every active group, whatever the capability.
	 * @return list<int> User IDs, in the order given.
	 * @throws \RuntimeException When active groups or scopes cannot be read safely.
	 */
	public static function accounts_permitted( array $users, array $capabilities, ?int $group_id = null, bool $every_group = false ): array {
		$held = array();
		foreach ( $users as $user ) {
			$user_id = (int) $user->ID;
			if ( $user_id <= 0 ) {
				continue;
			}
			foreach ( $capabilities as $capability ) {
				if ( self::user_has( $user, $capability ) ) {
					$held[ $user_id ][] = $capability;
				}
			}
		}
		if ( array() === $held ) {
			return array();
		}
		$active = self::verified_active_group_ids();
		$scopes = self::verified_user_groups_for_users( array_keys( $held ) );
		$out    = array();
		foreach ( $held as $user_id => $user_capabilities ) {
			$groups = $scopes[ $user_id ] ?? array();
			if ( array() === $groups || ( null !== $group_id && ! in_array( $group_id, $groups, true ) ) ) {
				continue;
			}
			$covers_all = array() !== $active && array() === array_diff( $active, $groups );
			foreach ( $user_capabilities as $capability ) {
				if ( $covers_all || ( ! $every_group && ! self::is_congregation_wide_capability( $capability ) ) ) {
					$out[] = $user_id;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Replace a user's active group scopes while retaining revocation history.
	 *
	 * @param int              $user_id   User ID whose scopes should be replaced.
	 * @param array<int,mixed> $group_ids Candidate group IDs from the request.
	 *
	 * @return true|\WP_Error True on success, otherwise a validation or persistence error.
	 * @throws \RuntimeException Internally when persistence fails; converted to a WP_Error.
	 */
	public static function set_user_groups( int $user_id, array $group_ids ): bool|\WP_Error {
		global $wpdb;

		$permission = self::permission( Capabilities::MANAGE_ACCESS );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			return new \WP_Error( 'clm_invalid_user', __( 'The selected user does not exist.', 'clm-overseer-suite' ) );
		}

		$groups = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $group_ids ),
					static fn ( int $group_id ): bool => $group_id > 0 && $group_id <= 65535
				)
			)
		);
		sort( $groups, SORT_NUMERIC );
		foreach ( $groups as $group_id ) {
			if ( ! self::group_exists( $group_id ) ) {
				return new \WP_Error( 'clm_invalid_group', __( 'One or more selected groups do not exist.', 'clm-overseer-suite' ) );
			}
		}

		$table = Installer::table( 'overseer_groups' );
		$now   = current_time( 'mysql', true );
		$actor = get_current_user_id();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new \WP_Error( 'clm_scope_write_failed', __( 'Group access could not be updated.', 'clm-overseer-suite' ) );
		}
		try {
			if ( array() !== $groups ) {
				$group_table  = Installer::table( 'groups' );
				$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
				$args         = array_merge( array( $group_table, $now ), $groups );
				$configured   = $wpdb->query(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The variadic arguments contain the complete generated IN list.
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
						"UPDATE %i SET setup_placeholder = 0, updated_at = %s WHERE setup_placeholder = 1 AND id IN ($placeholders)",
						...$args
					)
				);
				if ( false === $configured ) {
					throw new \RuntimeException( 'Unable to mark deliberately assigned groups as configured.' );
				}
			}
			if ( array() === $groups ) {
				$result = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL',
						$table,
						$now,
						$user_id
					)
				);
			} else {
				$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
				$args         = array_merge( array( $table, $now, $user_id ), $groups );
				$result       = $wpdb->query(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The variadic arguments contain the complete generated IN list.
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
						"UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL AND group_id NOT IN ($placeholders)",
						...$args
					)
				);
			}
			if ( false === $result ) {
				throw new \RuntimeException( 'Unable to revoke previous group scopes.' );
			}

			foreach ( $groups as $group_id ) {
				$result = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (user_id,group_id,assigned_at,revoked_at,assigned_by,created_at)
						VALUES (%d,%d,%s,NULL,%d,%s)
						ON DUPLICATE KEY UPDATE assigned_at=VALUES(assigned_at),revoked_at=NULL,assigned_by=VALUES(assigned_by)',
						$table,
						$user_id,
						$group_id,
						$now,
						$actor,
						$now
					)
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Unable to assign a group scope.' );
				}
			}
			if ( false === Audit::log(
				'access.groups_updated',
				'wp_user',
				(string) $user_id,
				null,
				'success',
				array( 'group_count' => count( $groups ) )
			) ) {
				throw new \RuntimeException( 'Unable to audit group scopes.' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'Unable to commit group scopes.' );
			}
		} catch ( \Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'clm_scope_write_failed', __( 'Group access could not be updated.', 'clm-overseer-suite' ) );
		}

		unset( self::$group_cache[ $user_id ] );
		update_user_meta( $user_id, self::USER_META_GROUPS, $groups );
		$cached_groups = array_map( 'absint', (array) get_user_meta( $user_id, self::USER_META_GROUPS, true ) );
		sort( $cached_groups, SORT_NUMERIC );
		if ( $cached_groups !== $groups ) {
			return new \WP_Error( 'clm_scope_cache_failed', __( 'Group access was stored authoritatively but its cache could not be updated; the account remains denied until repaired.', 'clm-overseer-suite' ) );
		}
		return true;
	}

	/**
	 * Check a canonical capability and any temporary legacy aliases.
	 *
	 * @param string $capability Canonical plugin capability.
	 *
	 * @return bool Whether the current user has the capability.
	 */
	private static function current_user_has( string $capability ): bool {
		$user = wp_get_current_user();
		return $user instanceof \WP_User && self::user_has( $user, $capability );
	}

	/**
	 * Check a capability and its temporary aliases on one explicit user object.
	 *
	 * Supplementary servant assignments extend public-talk and territory
	 * management without changing stored capabilities: a valid talk
	 * coordinator reads as clm_manage_public_talks and a valid territory
	 * servant as clm_manage_territories. The assignment check reads only raw
	 * database state and never consults capabilities, so this cannot recurse.
	 *
	 * @param \WP_User $user       Fresh or request-current WordPress user.
	 * @param string   $capability Canonical plugin capability.
	 */
	private static function user_has( \WP_User $user, string $capability ): bool {
		if ( user_can( $user, $capability ) ) {
			return true;
		}
		foreach ( Capabilities::aliases_for( $capability ) as $legacy ) {
			if ( user_can( $user, $legacy ) ) {
				return true;
			}
		}
		$assignment = Capabilities::MANAGE_PUBLIC_TALKS === $capability
			? Special_Assignments::TALK_COORDINATOR
			: ( Capabilities::MANAGE_TERRITORIES === $capability ? Special_Assignments::TERRITORY_SERVANT : null );
		return null !== $assignment && Special_Assignments::user_has_valid_assignment( (int) $user->ID, $assignment );
	}

	/**
	 * Verify the complete persisted and effective plugin access state.
	 *
	 * @param int               $user_id              User ID to inspect.
	 * @param array<int,string> $expected_roles        Expected role slugs.
	 * @param array<int,string> $enabled_capabilities  Canonical capabilities expected to be enabled.
	 *
	 * @return bool Whether stored and effective access both match.
	 */
	private static function user_access_state_matches(
		int $user_id,
		array $expected_roles,
		array $enabled_capabilities
	): bool {
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		$actual_roles   = array_values( array_unique( array_map( 'strval', $user->roles ) ) );
		$expected_roles = array_values( array_unique( array_map( 'strval', $expected_roles ) ) );
		sort( $actual_roles, SORT_STRING );
		sort( $expected_roles, SORT_STRING );
		if ( $actual_roles !== $expected_roles ) {
			return false;
		}
		foreach ( $expected_roles as $expected_role ) {
			if ( ! array_key_exists( $expected_role, $user->caps ) || true !== $user->caps[ $expected_role ] ) {
				return false;
			}
		}

		$plugin_roles = Capabilities::plugin_roles();
		foreach ( $plugin_roles as $plugin_role ) {
			$expected = in_array( $plugin_role, $expected_roles, true );
			if ( $expected ) {
				if ( ! array_key_exists( $plugin_role, $user->caps ) || true !== $user->caps[ $plugin_role ] ) {
					return false;
				}
			} elseif ( array_key_exists( $plugin_role, $user->caps ) ) {
				return false;
			}
		}

		$known_capabilities = Capabilities::all();
		$effective          = Capabilities::with_administrator_recovery( $expected_roles, $enabled_capabilities );
		$administrator      = in_array( 'administrator', $expected_roles, true );
		$coordinator        = in_array( Capabilities::ROLE_COORDINATOR, $expected_roles, true );
		foreach ( $known_capabilities as $capability ) {
			$direct_expected = in_array( $capability, $enabled_capabilities, true );
			if ( $administrator && ! $coordinator && Capabilities::MANAGE_ACCESS === $capability ) {
				if ( array_key_exists( $capability, $user->caps ) ) {
					return false;
				}
			} elseif ( ! array_key_exists( $capability, $user->caps ) || $direct_expected !== $user->caps[ $capability ] ) {
				return false;
			}
			if ( user_can( $user, $capability ) !== in_array( $capability, $effective, true ) ) {
				return false;
			}
		}
		foreach ( array_keys( $user->caps ) as $direct_key ) {
			$direct_key = (string) $direct_key;
			if (
				str_starts_with( $direct_key, 'clm_' )
				&& ! in_array( $direct_key, $plugin_roles, true )
				&& ! in_array( $direct_key, $known_capabilities, true )
				&& ! in_array( $direct_key, $expected_roles, true )
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Determine whether an active group exists.
	 *
	 * @param int $group_id Group ID to inspect.
	 *
	 * @return bool Whether the active group exists.
	 */
	private static function group_exists( int $group_id ): bool {
		global $wpdb;

		$table = Installer::table( 'groups' );
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $table, $group_id )
		);
	}

	/**
	 * Determine whether the current user is assigned to every active group.
	 *
	 * @return bool Whether all active group scopes are assigned.
	 */
	private static function current_user_has_all_active_groups(): bool {
		return self::scopes_cover_all_active_groups( self::current_user_groups() );
	}

	/**
	 * Compare one authoritative scope list with every current active group.
	 *
	 * @param array<int,int> $assigned Active group IDs assigned to one user.
	 */
	private static function scopes_cover_all_active_groups( array $assigned ): bool {
		global $wpdb;

		$table  = Installer::table( 'groups' );
		$rows   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id', $table ) );
		$active = array_map(
			'absint',
			is_array( $rows ) ? $rows : array()
		);
		return array() !== $active && array() === array_diff( $active, $assigned );
	}
}
