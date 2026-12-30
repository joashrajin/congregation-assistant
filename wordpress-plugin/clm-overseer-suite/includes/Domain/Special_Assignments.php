<?php
/**
 * Supplementary servant assignments for public talks and territories.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Congregation-wide servant duties granted on top of the fixed role policy.
 *
 * WordPress roles stay exactly one per user with exact capability profiles. A
 * supplementary duty extends two congregation-wide responsibilities without
 * rewriting that contract and without migrating existing users:
 *
 * - public_talk_coordinator: inputs Sunday public-talk information, speaker
 *   names, and visiting-speaker details. The Coordinator holds this duty
 *   implicitly; any other holder must stay linked to an active elder or
 *   ministerial servant. It is a stored row, granted in Roles & Access.
 * - territory_servant: coordinates territory cards (giving out, marking
 *   returned, answering requests) and opens the S-13 territory record and its
 *   PDF. Since schema 1.0.61 it is no longer a stored row: it is derived from
 *   the "Territory servant" tick on the account's active linked publisher
 *   (Territory_Servants), which the Coordinator or Service Overseer sets on
 *   the publisher record. assign() and unassign() refuse it.
 *
 * Both duties require every active group and an active participant link.
 * Every validity check below reads only raw database state and never consults
 * WordPress capabilities, so the capability choke points in Access may safely
 * delegate here without recursion. Database failures fail closed to "no
 * assignment".
 */
final class Special_Assignments {
	/** Inputs Sunday public-talk information and speaker names. */
	public const TALK_COORDINATOR = 'public_talk_coordinator';
	/** Coordinates territory cards and the S-13; derived from the publisher tick. */
	public const TERRITORY_SERVANT = 'territory_servant';

	/**
	 * Per-request validity cache, keyed by user ID then assignment.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private static array $validity_cache = array();

	/**
	 * Return the stable supplementary assignment slugs.
	 *
	 * @return list<string>
	 */
	public static function assignments(): array {
		return array( self::TALK_COORDINATOR, self::TERRITORY_SERVANT );
	}

	/**
	 * Return the duties still granted in Roles & Access as stored rows.
	 *
	 * @return list<string>
	 */
	public static function editable_assignments(): array {
		return array( self::TALK_COORDINATOR );
	}

	/**
	 * Whether one user holds a stored assignment row.
	 *
	 * This reports the stored row only; use user_has_valid_assignment() for
	 * the enforced combination of row, scope, link, and office. A territory
	 * servant has no row: it reports whether the account's active linked
	 * publisher is ticked.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 */
	public static function is_assigned( int $user_id, string $assignment ): bool {
		if ( $user_id <= 0 || ! in_array( $assignment, self::assignments(), true ) ) {
			return false;
		}
		if ( self::TERRITORY_SERVANT === $assignment ) {
			try {
				return Territory_Servants::linked_participant_is_servant( $user_id );
			} catch ( \Throwable ) {
				return false;
			}
		}
		try {
			foreach ( self::read_rows( $user_id ) as $row ) {
				if ( (string) ( $row['assignment'] ?? '' ) === $assignment ) {
					return true;
				}
			}
		} catch ( \Throwable ) {
			return false;
		}
		return false;
	}

	/**
	 * Whether one user currently satisfies every condition of one assignment.
	 *
	 * The stored row (for territory servants, the tick on the linked
	 * publisher), every active group, an active participant link in an active
	 * group, and (for talk coordinators) the elder or ministerial servant
	 * office are all rechecked live. Anything unreadable fails closed.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 */
	public static function user_has_valid_assignment( int $user_id, string $assignment ): bool {
		if ( $user_id <= 0 || ! in_array( $assignment, self::assignments(), true ) ) {
			return false;
		}
		if ( array_key_exists( $assignment, self::$validity_cache[ $user_id ] ?? array() ) ) {
			return self::$validity_cache[ $user_id ][ $assignment ];
		}
		$valid = false;
		try {
			$valid = self::check_validity( $user_id, $assignment );
		} catch ( \Throwable ) {
			$valid = false;
		}
		self::$validity_cache[ $user_id ][ $assignment ] = $valid;
		return $valid;
	}

	/**
	 * Whether the current user currently satisfies one assignment.
	 *
	 * @param string $assignment Supplementary assignment slug.
	 */
	public static function current_user_has_valid_assignment( string $assignment ): bool {
		$user_id = get_current_user_id();
		return $user_id > 0 && self::user_has_valid_assignment( $user_id, $assignment );
	}

	/**
	 * Whether the current user may manage Sunday public talks.
	 *
	 * Capability holders (the Coordinator) pass; assigned talk coordinators
	 * pass while their link, office, and scope remain valid.
	 */
	public static function can_manage_public_talks(): bool {
		return Security::can( Capabilities::MANAGE_PUBLIC_TALKS )
			|| self::current_user_has_valid_assignment( self::TALK_COORDINATOR );
	}

	/**
	 * Whether the current user may manage territories as a servant duty.
	 *
	 * Capability holders (Coordinator, Service Overseer) pass; assigned
	 * territory servants pass while their link and scope remain valid.
	 */
	public static function can_manage_territories(): bool {
		return Security::can( Capabilities::MANAGE_TERRITORIES )
			|| self::current_user_has_valid_assignment( self::TERRITORY_SERVANT );
	}

	/**
	 * Whether the current user may export with a servant-backed capability.
	 *
	 * Export authorization starts from a WordPress-level current_user_can()
	 * check that cannot see supplementary assignments; this is its OR branch.
	 *
	 * @param string $capability Export type capability.
	 */
	public static function current_user_can_export( string $capability ): bool {
		if ( Capabilities::MANAGE_PUBLIC_TALKS === $capability ) {
			return self::current_user_has_valid_assignment( self::TALK_COORDINATOR );
		}
		if ( Capabilities::MANAGE_TERRITORIES === $capability ) {
			return self::current_user_has_valid_assignment( self::TERRITORY_SERVANT );
		}
		return false;
	}

	/**
	 * Permission callback for the Public Talks admin module.
	 *
	 * @return true|\WP_Error
	 */
	public static function talks_module_permission(): bool|\WP_Error {
		if ( self::can_manage_public_talks() ) {
			return true;
		}
		return new \WP_Error(
			'clm_forbidden',
			__( 'You do not have permission to manage public talks.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Permission callback for the servant-backed Territory admin modules.
	 *
	 * @return true|\WP_Error
	 */
	public static function territory_module_permission(): bool|\WP_Error {
		if ( self::can_manage_territories() ) {
			return true;
		}
		return new \WP_Error(
			'clm_forbidden',
			__( 'You do not have permission to manage territories.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Return stored assignments for a bounded WordPress-user directory.
	 *
	 * Territory servants are reported from the tick on each account's active
	 * linked publisher, as is_assigned() does.
	 *
	 * @param array<int,int> $user_ids WordPress user IDs.
	 * @return array<int,list<string>> Assignment slugs keyed by user ID.
	 * @throws \RuntimeException When the directory cannot be read safely.
	 */
	public static function assignments_for_users( array $user_ids ): array {
		global $wpdb;

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $user_ids ),
					static fn ( int $user_id ): bool => $user_id > 0
				)
			)
		);
		$out      = array();
		if ( array() === $user_ids ) {
			return $out;
		}
		if ( count( $user_ids ) > 500 ) {
			throw new \RuntimeException( 'The special-assignment directory request is too large.' );
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment is a counted list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated user-ID list.
			$wpdb->prepare(
				"SELECT user_id, assignment FROM %i WHERE user_id IN ($placeholders) ORDER BY user_id, assignment LIMIT 1001",
				...array_merge( array( Tables::name( 'special_assignments' ) ), $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The special-assignment directory could not be read safely.' );
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user_id    = absint( $row['user_id'] ?? 0 );
			$assignment = (string) ( $row['assignment'] ?? '' );
			// A territory servant row left from before schema 1.0.61 grants nothing.
			if ( $user_id <= 0 || ! in_array( $assignment, self::editable_assignments(), true ) ) {
				continue;
			}
			$out[ $user_id ][] = $assignment;
		}
		foreach ( Territory_Servants::linked_servant_user_ids( $user_ids ) as $user_id ) {
			$out[ $user_id ][] = self::TERRITORY_SERVANT;
		}
		ksort( $out, SORT_NUMERIC );
		foreach ( $out as &$assignments ) {
			$assignments = array_values( array_unique( $assignments ) );
			sort( $assignments, SORT_STRING );
		}
		unset( $assignments );
		return $out;
	}

	/**
	 * Evaluate valid supplementary assignments for a bounded user directory in batch.
	 *
	 * Mirrors check_validity() for both TALK_COORDINATOR and TERRITORY_SERVANT
	 * using preloaded active groups, user groups, and participant links, plus
	 * bounded batch reads of special_assignments, territory servants, and
	 * linked participant offices.
	 *
	 * @param array<int,int>                 $user_ids      WordPress user IDs (at most 500).
	 * @param array<int,int>                 $active_groups Verified active group IDs.
	 * @param array<int,list<int>>           $user_groups   Verified active group IDs keyed by user ID.
	 * @param array<int,array<string,mixed>> $links         Stored participant links keyed by user ID.
	 * @return array<int,array{public_talk_coordinator:bool,territory_servant:bool}>
	 * @throws \RuntimeException When a batch directory read fails.
	 */
	public static function valid_assignments_for_users(
		array $user_ids,
		array $active_groups,
		array $user_groups,
		array $links
	): array {
		global $wpdb;

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $user_ids ),
					static fn ( int $user_id ): bool => $user_id > 0
				)
			)
		);
		$out      = array();
		if ( array() === $user_ids ) {
			return $out;
		}
		if ( count( $user_ids ) > 500 ) {
			throw new \RuntimeException( 'The special-assignment directory request is too large.' );
		}
		foreach ( $user_ids as $user_id ) {
			$out[ $user_id ] = array(
				self::TALK_COORDINATOR  => false,
				self::TERRITORY_SERVANT => false,
			);
		}

		$normalized_active = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $active_groups ),
					static fn ( int $group_id ): bool => $group_id > 0
				)
			)
		);
		sort( $normalized_active, SORT_NUMERIC );
		if ( array() === $normalized_active ) {
			return $out;
		}

		$eligible_user_ids    = array();
		$user_participant_ids = array();
		foreach ( $user_ids as $user_id ) {
			$assigned = array_values(
				array_unique(
					array_filter(
						array_map( 'absint', $user_groups[ $user_id ] ?? array() ),
						static fn ( int $group_id ): bool => $group_id > 0
					)
				)
			);
			sort( $assigned, SORT_NUMERIC );
			if ( $assigned !== $normalized_active ) {
				continue;
			}
			$link = $links[ $user_id ] ?? null;
			if ( ! is_array( $link ) || true !== ( $link['active'] ?? false ) ) {
				continue;
			}
			$participant_id = (string) ( $link['participantId'] ?? '' );
			if ( '' === $participant_id ) {
				continue;
			}
			$eligible_user_ids[]              = $user_id;
			$user_participant_ids[ $user_id ] = $participant_id;
		}
		if ( array() === $eligible_user_ids ) {
			return $out;
		}

		$assignments          = self::assignments_for_users( $eligible_user_ids );
		$talk_candidates      = array();
		$talk_participant_ids = array();
		foreach ( $eligible_user_ids as $user_id ) {
			$held = $assignments[ $user_id ] ?? array();
			if ( in_array( self::TERRITORY_SERVANT, $held, true ) ) {
				$out[ $user_id ][ self::TERRITORY_SERVANT ] = true;
			}
			if ( in_array( self::TALK_COORDINATOR, $held, true ) ) {
				$talk_candidates[] = $user_id;
				$talk_participant_ids[ $user_participant_ids[ $user_id ] ] = true;
			}
		}
		if ( array() === $talk_candidates ) {
			return $out;
		}

		$participant_ids = array_keys( $talk_participant_ids );
		$placeholders    = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment is a counted list of %s placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated participant-ID list.
			$wpdb->prepare(
				"SELECT p.id, p.active, p.is_elder, p.is_ministerial_servant, g.active AS group_active
				 FROM %i p INNER JOIN %i g ON g.id = p.group_id
				 WHERE p.id IN ($placeholders)",
				...array_merge(
					array( Tables::name( 'participants' ), Tables::name( 'groups' ) ),
					$participant_ids
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The publisher offices could not be verified safely.' );
		}

		$valid_office_participants = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$participant_id = (string) ( $row['id'] ?? '' );
			if (
				'' !== $participant_id
				&& 1 === (int) ( $row['active'] ?? 0 )
				&& 1 === (int) ( $row['group_active'] ?? 0 )
				&& ( 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) )
			) {
				$valid_office_participants[ $participant_id ] = true;
			}
		}

		foreach ( $talk_candidates as $user_id ) {
			$participant_id = $user_participant_ids[ $user_id ];
			if ( isset( $valid_office_participants[ $participant_id ] ) ) {
				$out[ $user_id ][ self::TALK_COORDINATOR ] = true;
			}
		}

		return $out;
	}

	/**
	 * Grant one supplementary assignment to one user.
	 *
	 * The caller must already hold access management; the target must hold
	 * exactly one plugin role, every active group, and an active participant
	 * link, plus the elder or ministerial servant office for talk duties.
	 * Territory servant is refused: it is a tick on the publisher record.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 * @return array{userId:int,assignment:string} Granted assignment.
	 * @throws Domain_Error When validation or persistence fails.
	 */
	public static function assign( int $user_id, string $assignment ): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_ACCESS );
		if ( ! in_array( $assignment, self::assignments(), true ) ) {
			throw new Domain_Error( 'The selected special assignment is unknown.', 400, 'invalid_assignment' );
		}
		self::refuse_moved_assignment( $assignment );
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			throw new Domain_Error( 'The selected WordPress user does not exist.', 404, 'not_found' );
		}
		$plugin_roles = array_values( array_intersect( Capabilities::plugin_roles(), array_map( 'strval', $user->roles ) ) );
		if ( 1 !== count( $plugin_roles ) ) {
			throw new Domain_Error( 'Special assignments require exactly one Congregation Assistant role.', 409, 'assignment_role_required' );
		}
		try {
			$assigned = Access::verified_user_groups( $user_id );
			$active   = Access::verified_active_group_ids();
		} catch ( \Throwable ) {
			throw new Domain_Error( 'The group scope could not be verified.', 503, 'assignment_unavailable' );
		}
		if ( array() === $active || $assigned !== $active ) {
			throw new Domain_Error( 'Special assignments require access to every active group.', 409, 'assignment_scope_required' );
		}
		self::require_assignment_link( $user_id, $assignment );

		$now = current_time( 'mysql', true );
		Db::clear_error();
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (user_id, assignment, assigned_by, created_at) VALUES (%d, %s, %d, %s)
				ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by)',
				Tables::name( 'special_assignments' ),
				$user_id,
				$assignment,
				get_current_user_id(),
				$now
			)
		);
		if ( Db::has_error() || false === $result ) {
			throw new Domain_Error( 'The special assignment could not be saved.', 503, 'assignment_unavailable' );
		}
		unset( self::$validity_cache[ $user_id ] );
		if ( ! self::is_assigned( $user_id, $assignment ) ) {
			throw new Domain_Error( 'The special assignment could not be verified.', 503, 'assignment_unavailable' );
		}
		Security::require_audit(
			'access.special_assignment_assigned',
			'wp_user',
			(string) $user_id,
			null,
			'success',
			array( 'assignment' => $assignment )
		);
		return array(
			'userId'     => $user_id,
			'assignment' => $assignment,
		);
	}

	/**
	 * Revoke one supplementary assignment from one user.
	 *
	 * Territory servant is refused: it is cleared on the publisher record.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 * @return array{userId:int,assignment:string} Revoked assignment.
	 * @throws Domain_Error When validation or persistence fails.
	 */
	public static function unassign( int $user_id, string $assignment ): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_ACCESS );
		if ( ! in_array( $assignment, self::assignments(), true ) ) {
			throw new Domain_Error( 'The selected special assignment is unknown.', 400, 'invalid_assignment' );
		}
		self::refuse_moved_assignment( $assignment );
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) instanceof \WP_User ) {
			throw new Domain_Error( 'The selected WordPress user does not exist.', 404, 'not_found' );
		}
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE user_id = %d AND assignment = %s',
				Tables::name( 'special_assignments' ),
				$user_id,
				$assignment
			)
		);
		if ( Db::has_error() || false === $deleted || 0 === (int) $deleted ) {
			throw new Domain_Error( 'The special assignment was not held by this user.', 404, 'assignment_not_found' );
		}
		unset( self::$validity_cache[ $user_id ] );
		Security::require_audit(
			'access.special_assignment_revoked',
			'wp_user',
			(string) $user_id,
			null,
			'success',
			array( 'assignment' => $assignment )
		);
		return array(
			'userId'     => $user_id,
			'assignment' => $assignment,
		);
	}

	/** Drop the per-request validity cache (tests and assignment writers). */
	public static function clear_cache(): void {
		self::$validity_cache = array();
	}

	/**
	 * Refuse a duty that is no longer granted in Roles & Access.
	 *
	 * @param string $assignment Supplementary assignment slug.
	 * @throws Domain_Error When the duty moved to the publisher record.
	 */
	private static function refuse_moved_assignment( string $assignment ): void {
		if ( self::TERRITORY_SERVANT === $assignment ) {
			throw new Domain_Error( 'Territory servant is now a tick on the publisher record.', 409, 'assignment_moved_to_publisher' );
		}
	}

	/**
	 * Require the target's participant link (and office) for one assignment.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 * @throws Domain_Error When the link or office requirement is unmet.
	 */
	private static function require_assignment_link( int $user_id, string $assignment ): void {
		try {
			$link = User_Links::active_for_user( $user_id );
		} catch ( \Throwable ) {
			throw new Domain_Error( 'The participant link could not be verified.', 503, 'assignment_unavailable' );
		}
		if ( ! is_array( $link ) ) {
			throw new Domain_Error( 'Special assignments require a linked active publisher.', 409, 'assignment_link_required' );
		}
		if ( self::TALK_COORDINATOR !== $assignment ) {
			return;
		}
		try {
			$office = self::read_office( (string) ( $link['participantId'] ?? '' ) );
		} catch ( \Throwable ) {
			throw new Domain_Error( 'The publisher office could not be verified.', 503, 'assignment_unavailable' );
		}
		if ( ! $office ) {
			throw new Domain_Error( 'Public-talk coordinators must be an elder or a ministerial servant.', 409, 'assignment_office_required' );
		}
	}

	/**
	 * Evaluate full assignment validity from raw database state.
	 *
	 * This must never consult WordPress capabilities: Access::user_has()
	 * delegates here, so any capability read would recurse.
	 *
	 * @param int    $user_id    WordPress user identifier.
	 * @param string $assignment Supplementary assignment slug.
	 */
	private static function check_validity( int $user_id, string $assignment ): bool {
		if ( self::TALK_COORDINATOR === $assignment ) {
			$held = false;
			foreach ( self::read_rows( $user_id ) as $row ) {
				if ( (string) ( $row['assignment'] ?? '' ) === $assignment ) {
					$held = true;
					break;
				}
			}
			if ( ! $held ) {
				return false;
			}
		}
		$assigned = Access::verified_user_groups( $user_id );
		$active   = Access::verified_active_group_ids();
		if ( array() === $active || $assigned !== $active ) {
			return false;
		}
		$link = User_Links::active_for_user( $user_id );
		if ( ! is_array( $link ) ) {
			return false;
		}
		$participant_id = (string) ( $link['participantId'] ?? '' );
		if ( self::TERRITORY_SERVANT === $assignment ) {
			// No stored row: the tick on the active linked publisher is the duty.
			return Territory_Servants::participant_is_servant( $participant_id );
		}
		return self::read_office( $participant_id );
	}

	/**
	 * Read stored assignment rows for one user.
	 *
	 * @param int $user_id WordPress user identifier.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the read cannot be verified.
	 */
	private static function read_rows( int $user_id ): array {
		global $wpdb;

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, assignment, assigned_by, created_at FROM %i WHERE user_id = %d ORDER BY assignment LIMIT 10',
				Tables::name( 'special_assignments' ),
				$user_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The special assignments could not be read safely.' );
		}
		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * Whether one participant is an active elder or ministerial servant in an
	 * active group.
	 *
	 * @param string $participant_id Participant identifier.
	 */
	private static function read_office( string $participant_id ): bool {
		global $wpdb;

		if ( '' === $participant_id ) {
			return false;
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.active, p.is_elder, p.is_ministerial_servant, g.active AS group_active
				FROM %i p INNER JOIN %i g ON g.id = p.group_id
				WHERE p.id = %s LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || 1 !== count( $rows ) || ! is_array( $rows[0] ) ) {
			return false;
		}
		$row = $rows[0];
		return 1 === (int) ( $row['active'] ?? 0 )
			&& 1 === (int) ( $row['group_active'] ?? 0 )
			&& ( 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) );
	}
}
