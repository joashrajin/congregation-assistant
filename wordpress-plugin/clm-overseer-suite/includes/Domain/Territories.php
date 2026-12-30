<?php
/**
 * Consolidated Territory Assistant domain service.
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


/** Manages encrypted territory geometry, assignments, and coverage reporting. */
final class Territories {
	public const DEFAULT_TYPE         = 'house_to_house';
	public const TYPES                = array( 'house_to_house', 'business', 'letter_writing' );
	private const STATUSES            = array( 'active', 'retired', 'transferred' );
	private const ASSIGNEE_TYPES      = array( 'group', 'overseer', 'circuit_overseer', 'publisher' );
	private const ALLOCATION_TYPES    = array( 'unassigned', 'service_group', 'midweek_group', 'circuit_overseer' );
	private const ALLOCATION_PURPOSES = array( 'field_service', 'convention_campaign', 'memorial_campaign' );
	private const MAX_COORDS          = 5000;
	private const MAX_POLYGON_COORDS  = 1000;
	private const MAX_ROADS           = 500;
	private const MAX_ROAD_COORDS     = 5000;
	private const MAX_JSON            = 512000;
	private const LIST_LIMIT          = 5000;
	private const BOUNDARY_SCOPE      = 'congregation';

	/** Who a territory servant's phone may give a card to; a named overseer is chosen in WordPress. */
	private const SERVANT_ASSIGNEE_TYPES = array( 'group', 'circuit_overseer', 'publisher' );

	/** Resolved requests the servant tools show, newest first, and for how long. */
	private const SERVANT_RESOLVED_REQUEST_LIMIT = 50;
	private const SERVANT_RESOLVED_REQUEST_DAYS  = 30;

	/** The most requests, open and resolved together, the servant tools are sent; the apps refuse more. */
	private const SERVANT_REQUEST_LIMIT = 500;

	/**
	 * Due cards the hourly reminder job claims and records together. A run
	 * that stops part-way leaves at most this many cards marked as sent with
	 * nobody told.
	 */
	private const REMINDER_GROUP_SIZE = 10;

	/**
	 * The connected device acting as a territory servant while
	 * as_device_servant() runs, or null.
	 *
	 * @var string|null
	 */
	private static ?string $device_servant = null;

	/**
	 * Run territory work for a phone or web app that Mobile has verified as a
	 * territory servant's device.
	 *
	 * A participant device has no WordPress account, so the capability and
	 * group-scope checks below would refuse it. While the callback runs, the
	 * few functions the servant tools use (create_assignment(), assignment(),
	 * approve_request(), decline_request(), request(), and the servant_*()
	 * functions) accept the device instead of a WordPress capability. Every
	 * integrity check stays: active-group write locks, the card's allocation,
	 * one open assignment per card, the request still open, and the request's
	 * group. Nothing else changes, and the flag is cleared when the callback
	 * returns or throws. Their audit events carry the device ID, because the
	 * audit actor is empty for a phone without a WordPress account.
	 *
	 * Only Mobile calls this, after Mobile::device_is_territory_servant() and,
	 * for writes, again under the access-provisioning lock.
	 *
	 * @template T
	 * @param string        $device_id Verified device identifier.
	 * @param callable(): T $callback  Territory work.
	 * @return T
	 * @throws \InvalidArgumentException When the device identifier is empty.
	 */
	public static function as_device_servant( string $device_id, callable $callback ): mixed {
		if ( '' === $device_id ) {
			throw new \InvalidArgumentException( 'A territory servant device is required.' );
		}
		$previous             = self::$device_servant;
		self::$device_servant = $device_id;
		try {
			return $callback();
		} finally {
			self::$device_servant = $previous;
		}
	}

	/**
	 * Authorize the read-only assigned-card view.
	 *
	 * This is deliberately role-aware instead of granting Group Overseers the
	 * full territory-management capability. Coordinators and Service Overseers
	 * retain their existing management access, while a Group Overseer can see
	 * direct open assignments for their WordPress account plus open group
	 * allocations in the groups explicitly assigned to that account. Cards
	 * assigned to another overseer or to a circuit overseer remain closed; the
	 * request picker shows only their holder and assignment date.
	 *
	 * @return true|\WP_Error True when the current account may use the view.
	 */
	public static function assigned_cards_permission(): bool|\WP_Error {
		$permission = Access::permission( Capabilities::ACCESS_CONSOLE );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error(
				'clm_forbidden',
				__( 'You do not have permission to view assigned territory cards.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		// Territory servants who are not assignment-holder overseers (for
		// example secretaries) still open Territory Admin to coordinate cards.
		if ( Capabilities::is_territory_overseer( $user ) ) {
			return true;
		}
		if ( Special_Assignments::user_has_valid_assignment( (int) $user->ID, Special_Assignments::TERRITORY_SERVANT ) ) {
			return true;
		}
		return new \WP_Error(
			'clm_forbidden',
			__( 'You do not have permission to view assigned territory cards.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * List the current user's eligible open territory-card assignments.
	 *
	 * Geometry and private territory fields remain excluded until the user
	 * explicitly reveals one assigned card through assigned_card().
	 *
	 * @return list<array<string,mixed>> Minimal assigned-card summaries.
	 * @throws \RuntimeException When the authoritative list cannot be read.
	 */
	public static function assigned_cards(): array {
		global $wpdb;
		self::require_assigned_cards_access();
		$user_id = get_current_user_id();
		$groups  = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}

		$assignments  = Tables::name( 'territory_assignments' );
		$territories  = Tables::name( 'territories' );
		$groups_table = Tables::name( 'groups' );
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains counted %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id assignment_id, a.territory_id, a.group_id, a.allocation_purpose, a.assignee_type, a.service_year, a.date_assigned,
					t.number territory_number, t.locality territory_locality, t.territory_type, g.label group_label
				 FROM %i a
				 INNER JOIN %i t ON t.id = a.territory_id
				 INNER JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE ((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')
					AND a.date_completed IS NULL
					AND t.status = 'active' AND t.is_exception = 0
					AND a.group_id IN ({$placeholders})
				 ORDER BY t.number, a.date_assigned, a.id LIMIT 5001",
				$assignments,
				$territories,
				$groups_table,
				$user_id,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assigned territory cards could not be read.' );
		}
		self::assert_list_within_limit( $rows, 'Assigned territory card list' );
		return array_map( array( self::class, 'shape_assigned_card_summary' ), $rows );
	}

	/**
	 * Reveal one currently assigned territory card without private notes.
	 *
	 * @param string $assignment_id Assignment identifier from assigned_cards().
	 * @return array<string,mixed> Read-only assignment and territory geometry.
	 * @throws Domain_Error When capability, scope, or assignment ownership is denied.
	 * @throws \RuntimeException When the card or mandatory audit cannot be read.
	 */
	public static function assigned_card( string $assignment_id ): array {
		global $wpdb;
		self::require_assigned_cards_access();
		Security::require_browser_session();
		$assignment_id = Input::id( $assignment_id, 'assignmentId' );
		$user_id       = get_current_user_id();
		$groups        = Security::current_user_groups();
		if ( ! $groups ) {
			throw new Domain_Error( 'Assigned territory card not found.', 404, 'not_found' );
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}

		$assignments  = Tables::name( 'territory_assignments' );
		$territories  = Tables::name( 'territories' );
		$groups_table = Tables::name( 'groups' );
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains counted %d tokens and every value remains a prepare argument.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.id, t.group_id, t.number, t.locality, t.territory_type, t.geometry_encrypted,
					t.coordinates, t.highlighted_roads,
					a.id assignment_id, a.group_id assignment_group_id, a.allocation_purpose, a.assignee_type, a.service_year, a.date_assigned, g.label group_label
				 FROM %i a
				 INNER JOIN %i t ON t.id = a.territory_id
				 INNER JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE a.id = %s
					AND ((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')
					AND a.date_completed IS NULL
					AND t.status = 'active' AND t.is_exception = 0
					AND a.group_id IN ({$placeholders})
				 LIMIT 1",
				$assignments,
				$territories,
				$groups_table,
				$assignment_id,
				$user_id,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The assigned territory card could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Assigned territory card not found.', 404, 'not_found' );
		}
		$assignment_group_id = Input::integer( $row['assignment_group_id'] ?? null, 1, PHP_INT_MAX, 'assignment group' );
		Security::require_group( $assignment_group_id, Capabilities::ACCESS_CONSOLE );
		$card = self::shape_assigned_card( $row ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- Keep the reveal projection assignment explicit before enriching it with minimized map-card data.
		$card['mapCard'] = Territory_Map_Cards::assigned_card_image( $assignment_id, (string) $row['id'], $assignment_group_id );
		Security::require_audit(
			'territory.assigned_card.reveal',
			'territory',
			(string) $row['id'],
			$assignment_group_id,
			'success',
			array( 'assignmentId' => $assignment_id )
		);
		return $card;
	}

	/**
	 * List the caller's group territory requests for the mobile app.
	 *
	 * Read-only managers use list_requests() instead. Signed-device callers
	 * prove key possession with a per-request capability recheck, so no
	 * browser cookie session is required. Group scope checks still apply.
	 * A publisher's own request stays between the publisher and the territory
	 * servants: it carries the publisher's group but is not the group's request.
	 *
	 * @return list<array<string,mixed>> Request projections for own groups.
	 * @throws Domain_Error When the caller has no authorized group.
	 * @throws \RuntimeException When requests cannot be read safely.
	 */
	public static function mobile_requests(): array {
		global $wpdb;
		self::require_assigned_cards_access();
		$user_id = get_current_user_id();
		$groups  = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}
		$table        = Tables::name( 'territory_requests' );
		$territories  = Tables::name( 'territories' );
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains counted %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.territory_id, r.group_id, r.requested_by, r.note, r.status, r.created_at, r.updated_at, r.resolved_at,
					t.number territory_number, t.locality territory_locality, t.territory_type
				 FROM %i r LEFT JOIN %i t ON t.id = r.territory_id
				 WHERE r.group_id IN ({$placeholders}) AND r.participant_id IS NULL
				 ORDER BY CASE WHEN r.status = 'open' THEN 0 ELSE 1 END, r.updated_at DESC, r.id DESC LIMIT 201",
				$table,
				$territories,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory requests could not be read.' );
		}
		if ( count( $rows ) > 200 ) {
			throw new Domain_Error( 'There are too many territory requests to display safely.', 413, 'too_many_territory_requests' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territory requests could not be read.' );
			}
			$out[] = self::shape_request( $row );
		}
		unset( $user_id );
		return $out;
	}

	/**
	 * File one territory-card request from the mobile app.
	 *
	 * A null territory asks for any available card for the group; otherwise
	 * the named card must exist, be active, and have no open assignment.
	 * Approval stays with territory managers through approve_request().
	 *
	 * @param array<string,mixed> $input Exact request values.
	 * @return array<string,mixed> Created open request.
	 * @throws Domain_Error When validation, scope, or uniqueness fails.
	 */
	public static function mobile_create_request( array $input ): array {
		global $wpdb;
		self::require_assigned_cards_access();
		Input::assert_exact_keys( $input, array( 'territoryId', 'groupId', 'note' ), 'territory request' );
		$user_id = get_current_user_id();
		$groups  = Security::current_user_groups();
		if ( ! $groups ) {
			throw new Domain_Error( 'No authorized group is available for this request.', 403, 'group_scope_required' );
		}
		$group_id = Input::integer( $input['groupId'] ?? 0, 1, 65535, 'groupId' );
		if ( ! in_array( $group_id, $groups, true ) ) {
			throw new Domain_Error( 'This group is outside the authorized scope.', 403, 'group_scope_required' );
		}
		Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		Security::require_group( $group_id, Capabilities::MANAGE_FIELD_SERVICE );
		$territory_id = null;
		if ( null !== ( $input['territoryId'] ?? null ) && '' !== ( $input['territoryId'] ?? '' ) ) {
			$territory_id = Input::id( $input['territoryId'], 'territoryId' );
			self::assert_requestable_for_group( self::row( $territory_id ), $group_id );
		}
		$note        = Input::textarea( $input['note'] ?? '', 500, 'note' );
		$id          = Input::uuid();
		$now         = Input::now();
		$table       = Tables::name( 'territory_requests' );
		$assignments = Tables::name( 'territory_assignments' );
		Db::transaction(
			static function () use ( $wpdb, $table, $assignments, $id, $territory_id, $group_id, $user_id, $note, $now ): void {
				if ( null !== $territory_id ) {
					// Recheck under lock so a concurrent reallocation cannot slip a
					// card from another group into this group's queue.
					Db::clear_error();
					$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'territories' ), $territory_id ), ARRAY_A );
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory could not be read safely.' );
					}
					if ( ! is_array( $locked ) ) {
						throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
					}
					self::assert_requestable_for_group( $locked, $group_id );
					Db::clear_error();
					$open_assignment = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE territory_id = %s AND date_completed IS NULL FOR UPDATE', $assignments, $territory_id ) );
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory assignment state could not be read safely.' );
					}
					if ( is_string( $open_assignment ) ) {
						throw new Domain_Error( 'Territory is already assigned.', 409, 'slot_conflict' );
					}
					Db::clear_error();
					$open_request = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE territory_id = %s AND group_id = %d AND status = %s FOR UPDATE', $table, $territory_id, $group_id, 'open' ) );
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'Existing territory requests could not be read safely.' );
					}
					if ( is_string( $open_request ) ) {
						throw new Domain_Error( 'An open request already exists for this territory and group.', 409, 'duplicate_request' );
					}
				} else {
					Db::clear_error();
					$open_any = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE territory_id IS NULL AND participant_id IS NULL AND group_id = %d AND status = %s FOR UPDATE', $table, $group_id, 'open' ) );
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'Existing territory requests could not be read safely.' );
					}
					if ( is_string( $open_any ) ) {
						throw new Domain_Error( 'An open request already exists for this group.', 409, 'duplicate_request' );
					}
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'           => $id,
							'territory_id' => $territory_id,
							'group_id'     => $group_id,
							'requested_by' => $user_id > 0 ? $user_id : null,
							'note'         => '' === $note ? null : $note,
							'status'       => 'open',
							'created_at'   => $now,
							'updated_at'   => $now,
						)
					)
				);
				Request_Notices::territory_request_sent( $id );
			}
		);
		Security::require_audit(
			'territory.request.create',
			'territory_request',
			$id,
			$group_id,
			'success',
			array( 'territoryId' => $territory_id )
		);
		return self::request( $id );
	}

	/**
	 * List the cards each of the caller's groups may request, with current holders.
	 *
	 * Only active, non-exception cards whose current responsibility is one of
	 * the caller's service groups are listed. A checked-out card shows who holds
	 * it and since when, so the requester can see why it is unavailable; notes,
	 * geometry, and assignment history stay excluded.
	 *
	 * @return list<array<string,mixed>> Requestable-card projections.
	 * @throws Domain_Error When the result exceeds its safety bound.
	 * @throws \RuntimeException When cards cannot be read safely.
	 */
	public static function mobile_request_cards(): array {
		global $wpdb;
		self::require_assigned_cards_access();
		$user_id = get_current_user_id();
		$groups  = array_values(
			array_filter(
				Security::current_user_groups(),
				static fn( int $group_id ): bool => Security::can_group( $group_id, Capabilities::MANAGE_FIELD_SERVICE )
			)
		);
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains counted %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id territory_id, t.number territory_number, t.locality territory_locality, t.territory_type, t.allocation_group_id group_id,
					a.assignee_type, a.overseer_user_id, a.overseer_name, a.date_assigned,
					(SELECT COUNT(*) FROM %i r WHERE r.territory_id = t.id AND r.group_id = t.allocation_group_id AND r.status = 'open') open_requests
				 FROM %i t
				 INNER JOIN %i g ON g.id = t.allocation_group_id AND g.active = 1 AND g.deleted_at IS NULL
				 LEFT JOIN %i a ON a.territory_id = t.id AND a.date_completed IS NULL
				 WHERE t.allocation_type = 'service_group'
					AND t.allocation_group_id IN ({$placeholders})
					AND t.status = 'active' AND t.is_exception = 0
				 ORDER BY t.number, t.id LIMIT 2001",
				Tables::name( 'territory_requests' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'territory_assignments' ),
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Requestable territory cards could not be read.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new Domain_Error( 'There are too many territory cards to display safely.', 413, 'too_many_territory_cards' );
		}
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Requestable territory cards could not be read.' );
			}
			$territory_id = (string) $row['territory_id'];
			if ( isset( $seen[ $territory_id ] ) ) {
				// Two open assignments on one card break the slot invariant.
				throw new \RuntimeException( 'A territory card has more than one open assignment.' );
			}
			$seen[ $territory_id ] = true;
			$holder                = null;
			if ( null !== ( $row['assignee_type'] ?? null ) ) {
				$type = (string) $row['assignee_type'];
				if ( ! in_array( $type, self::ASSIGNEE_TYPES, true ) ) {
					throw new \RuntimeException( 'A stored territory assignment has an invalid assignee type.' );
				}
				$type  = self::mobile_holder_type( $type );
				$name  = trim( (string) ( $row['overseer_name'] ?? '' ) );
				$since = (string) ( $row['date_assigned'] ?? '' );
				$valid = \DateTimeImmutable::createFromFormat( '!Y-m-d', $since, new \DateTimeZone( 'UTC' ) );
				// A damaged stored date (for example a MySQL zero date) hides the
				// date instead of making the whole card list unreadable on phones.
				$holder = array(
					'type'  => $type,
					'name'  => '' === $name ? null : $name,
					'since' => $valid && $valid->format( 'Y-m-d' ) === $since ? $since : null,
					'isYou' => 'overseer' === $type && $user_id > 0 && (int) ( $row['overseer_user_id'] ?? 0 ) === $user_id,
				);
			}
			$out[] = array(
				'territoryId'       => $territory_id,
				'territoryNumber'   => (int) $row['territory_number'],
				'territoryLocality' => null === ( $row['territory_locality'] ?? null ) || '' === trim( (string) $row['territory_locality'] ) ? null : (string) $row['territory_locality'],
				'territoryType'     => self::stored_territory_type( $row ),
				'groupId'           => (int) $row['group_id'],
				'holder'            => $holder,
				'requestPending'    => (int) ( $row['open_requests'] ?? 0 ) > 0,
			);
		}
		return $out;
	}

	/**
	 * The holder type phones are told. A publisher holding a card is a named
	 * person, sent as `overseer`: apps installed before plugin 0.1.290 refuse the
	 * whole card list when it carries a type they don't know.
	 *
	 * @param string $type Stored assignee type.
	 */
	public static function mobile_holder_type( string $type ): string {
		return 'publisher' === $type ? 'overseer' : $type;
	}

	/**
	 * Require a named card to be active and currently issued by the requesting group.
	 *
	 * @param array<string,mixed> $territory Territory persistence row.
	 * @param int                 $group_id  Requesting group.
	 * @throws Domain_Error When the card is inactive or belongs to another group.
	 */
	private static function assert_requestable_for_group( array $territory, int $group_id ): void {
		if ( 'active' !== (string) ( $territory['status'] ?? '' ) || 0 !== (int) ( $territory['is_exception'] ?? 0 ) ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		}
		try {
			$owner_group = self::assignment_group_for_territory( $territory );
		} catch ( Domain_Error ) {
			$owner_group = null;
		}
		if ( $owner_group !== $group_id ) {
			throw new Domain_Error( 'This card is not issued by the selected group.', 409, 'territory_not_in_group' );
		}
	}

	/**
	 * Complete the caller's open assignment for one territory from mobile.
	 *
	 * Managers keep the full allocation-cycle completion flow; this narrow
	 * path only stamps date_completed on an assignment the caller may already
	 * view, within their field-service group scope.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        Exact completion values.
	 * @return array<string,mixed> Completed assignment projection.
	 * @throws Domain_Error When validation, scope, or ownership fails.
	 * @throws \RuntimeException When the assignment cannot be completed safely.
	 */
	public static function mobile_complete_assignment( string $territory_id, array $input ): array {
		global $wpdb;
		self::require_assigned_cards_access();
		Input::assert_exact_keys( $input, array( 'dateCompleted' ), 'territory completion' );
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$user_id      = get_current_user_id();
		$groups       = Security::current_user_groups();
		if ( ! $groups ) {
			throw new Domain_Error( 'Assigned territory card not found.', 404, 'not_found' );
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}
		// The phone sends the congregation's local date, so default and compare in site time.
		$today            = current_datetime()->format( 'Y-m-d' );
		$completed        = null === ( $input['dateCompleted'] ?? null ) || '' === ( $input['dateCompleted'] ?? '' )
			? $today
			: Input::date( $input['dateCompleted'], 'dateCompleted' );
		$table            = Tables::name( 'territory_assignments' );
		$territories      = Tables::name( 'territories' );
		$groups_table     = Tables::name( 'groups' );
		$placeholders     = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$assignment_id    = null;
		$assignment_group = 0;
		$now              = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $table, $territories, $groups_table, $placeholders, $groups, $territory_id, $user_id, $completed, $today, $now, &$assignment_id, &$assignment_group ): void {
				Db::clear_error();
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains counted %d tokens and every value remains a prepare argument.
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT a.id, a.group_id, a.date_assigned
						 FROM %i a
						 INNER JOIN %i t ON t.id = a.territory_id
						 INNER JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL
						 WHERE a.territory_id = %s
							AND ((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')
							AND a.date_completed IS NULL
							AND t.status = 'active' AND t.is_exception = 0
							AND a.group_id IN ({$placeholders})
						 LIMIT 1 FOR UPDATE",
						$table,
						$territories,
						$groups_table,
						$territory_id,
						$user_id,
						...$groups
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( Db::has_error() || ! is_array( $row ) ) {
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory assignment could not be read safely.' );
					}
					throw new Domain_Error( 'Assigned territory card not found.', 404, 'not_found' );
				}
				$assignment_group = (int) $row['group_id'];
				Security::require_group( $assignment_group, Capabilities::MANAGE_FIELD_SERVICE );
				$assigned = (string) $row['date_assigned'];
				if ( $completed > $today ) {
					throw new Domain_Error( 'The completion date cannot be in the future.', 422, 'invalid_completion_date' );
				}
				if ( $completed < $assigned ) {
					throw new Domain_Error( 'The completion date cannot precede the assignment date.', 422, 'invalid_completion_date' );
				}
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'date_completed' => $completed,
							'updated_at'     => $now,
						),
						array( 'id' => (string) $row['id'] )
					)
				);
				$assignment_id = (string) $row['id'];
			}
		);
		if ( ! is_string( $assignment_id ) ) {
			throw new \RuntimeException( 'The territory assignment could not be completed safely.' );
		}
		Security::require_audit(
			'mobile.territory_assignment.complete',
			'territory_assignment',
			$assignment_id,
			$assignment_group,
			'success',
			array(
				'territoryId'   => $territory_id,
				'dateCompleted' => $completed,
			)
		);
		Db::clear_error();
		$completed_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT a.*, t.number territory_number, t.locality territory_locality, t.territory_type, a.overseer_name overseer_name FROM %i a INNER JOIN %i t ON t.id = a.territory_id WHERE a.id = %s',
				$table,
				$territories,
				$assignment_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $completed_row ) ) {
			throw new \RuntimeException( 'The completed territory assignment could not be read safely.' );
		}
		if ( (int) ( $completed_row['group_id'] ?? 0 ) !== $assignment_group ) {
			throw new \RuntimeException( 'The territory assignment changed while it was being completed.' );
		}
		return self::shape_assignment( $completed_row );
	}

	/**
	 * Reveal one territory request the caller may view.
	 *
	 * @param string $id Request identifier.
	 * @return array<string,mixed> Request projection.
	 * @throws Domain_Error When the request is not visible.
	 * @throws \RuntimeException When the request cannot be read safely.
	 */
	public static function request( string $id ): array {
		global $wpdb;
		$id          = Input::id( $id, 'requestId' );
		$table       = Tables::name( 'territory_requests' );
		$territories = Tables::name( 'territories' );
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT r.*, t.number territory_number, t.locality territory_locality, t.territory_type FROM %i r LEFT JOIN %i t ON t.id = r.territory_id WHERE r.id = %s', $table, $territories, $id ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $row ) ) {
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The territory request could not be read safely.' );
			}
			throw new Domain_Error( 'Territory request not found.', 404, 'not_found' );
		}
		$group_id = (int) ( $row['group_id'] ?? 0 );
		if ( $group_id <= 0 ) {
			throw new \RuntimeException( 'The territory request has invalid group ownership.' );
		}
		if ( null === self::$device_servant ) {
			self::require_assigned_cards_access();
			Security::require_group( $group_id, Capabilities::ACCESS_CONSOLE );
		}
		return self::shape_request( $row );
	}

	/**
	 * List territory requests for territory managers.
	 *
	 * @param int|null    $group_id Optional group filter.
	 * @param string|null $status   Optional open/approved/declined filter.
	 * @return list<array<string,mixed>> Request projections.
	 * @throws Domain_Error When filters or scope are invalid.
	 * @throws \RuntimeException When requests cannot be read safely.
	 */
	public static function list_requests( ?int $group_id = null, ?string $status = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$groups = Security::current_user_groups();
		if ( null !== $group_id ) {
			Security::require_group( $group_id, 'clm_manage_territories' );
			$groups = array( $group_id );
		}
		if ( ! $groups && ! Security::can_all_active_groups( 'clm_manage_territories' ) ) {
			return array();
		}
		foreach ( $groups as $id ) {
			Security::require_group( $id, 'clm_manage_territories' );
		}
		if ( null !== $status && ! in_array( $status, array( 'open', 'approved', 'declined' ), true ) ) {
			throw new Domain_Error( 'Unknown request status.', 422, 'invalid_status' );
		}
		$table       = Tables::name( 'territory_requests' );
		$territories = Tables::name( 'territories' );
		$status_sql  = null === $status ? '' : ' AND r.status = %s';
		if ( $groups ) {
			$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
			$where        = "r.group_id IN ({$placeholders}){$status_sql}";
			$args         = array_merge( array( $table, $territories ), $groups, null === $status ? array() : array( $status ) );
		} else {
			$where = "1 = 1{$status_sql}";
			$args  = array_merge( array( $table, $territories ), null === $status ? array() : array( $status ) );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; fragments contain counted placeholders and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, t.number territory_number, t.locality territory_locality, t.territory_type FROM %i r LEFT JOIN %i t ON t.id = r.territory_id WHERE {$where} ORDER BY CASE WHEN r.status = 'open' THEN 0 ELSE 1 END, r.updated_at DESC, r.id DESC LIMIT 501",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory requests could not be read.' );
		}
		if ( count( $rows ) > 500 ) {
			throw new Domain_Error( 'There are too many territory requests to display safely.', 413, 'too_many_territory_requests' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territory requests could not be read.' );
			}
			$out[] = self::shape_request( $row );
		}
		return $out;
	}

	/**
	 * Approve one open request from the mobile app with server-side defaults.
	 *
	 * Signed-device callers cannot be expected to know the congregation's
	 * service-year convention, so serviceYear and dateAssigned default to the
	 * current service year and today unless the manager overrides them. Only
	 * requests naming a specific card can be approved here; open-ended
	 * requests need a card chosen in WordPress.
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input Optional assignee and date overrides.
	 * @return array<string,mixed> Created assignment.
	 * @throws Domain_Error When validation, scope, or ownership fails.
	 * @throws \RuntimeException When the approval cannot be stored safely.
	 */
	public static function mobile_approve_request( string $id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Input::assert_exact_keys( $input, array( 'assigneeType', 'overseerUserId', 'circuitOverseerName', 'serviceYear', 'dateAssigned' ), 'request approval' );
		$id    = Input::id( $id, 'requestId' );
		$clock = self::overview_clock();
		if ( ! array_key_exists( 'serviceYear', $input ) || null === $input['serviceYear'] || '' === $input['serviceYear'] ) {
			$input['serviceYear'] = $clock['serviceYear'];
		}
		if ( ! array_key_exists( 'dateAssigned', $input ) || null === $input['dateAssigned'] || '' === $input['dateAssigned'] ) {
			$input['dateAssigned'] = $clock['today'];
		}
		return self::approve_request( $id, $input, true );
	}

	/**
	 * Approve one open request by creating its assignment and marking it approved.
	 *
	 * Both writes run in one transaction with the request row locked, so a
	 * concurrent approve or decline cannot leave an assignment without an
	 * approved request. A group's request must be given a card allocated to
	 * that group; otherwise the whole approval rolls back. A publisher's own
	 * request takes a free card of any group the approver may manage.
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input                 Assignment values for create_assignment().
	 * @param bool                $require_specific_card Reject open-ended requests (mobile callers cannot choose a card).
	 * @return array<string,mixed> Created assignment.
	 * @throws Domain_Error When validation, scope, or ownership fails.
	 * @throws \RuntimeException When the approval cannot be stored safely.
	 */
	public static function approve_request( string $id, array $input, bool $require_specific_card = false ): array {
		global $wpdb;
		self::require_manager();
		$id    = Input::id( $id, 'requestId' );
		$table = Tables::name( 'territory_requests' );
		return Db::transaction(
			static function () use ( $wpdb, $id, $input, $table, $require_specific_card ): array {
				Db::clear_error();
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
				if ( Db::has_error() || ! is_array( $row ) ) {
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory request could not be read safely.' );
					}
					throw new Domain_Error( 'Territory request not found.', 404, 'not_found' );
				}
				if ( 'open' !== (string) ( $row['status'] ?? '' ) ) {
					throw new Domain_Error( 'Only open requests can be approved.', 409, 'request_not_open' );
				}
				$group_id = (int) ( $row['group_id'] ?? 0 );
				if ( $group_id <= 0 ) {
					throw new \RuntimeException( 'The territory request has invalid group ownership.' );
				}
				if ( $require_specific_card && null === $row['territory_id'] ) {
					throw new Domain_Error( 'Choose a specific card in WordPress before approving this request.', 422, 'territory_required' );
				}
				self::require_manager_group( $group_id );
				if ( null !== $row['territory_id'] ) {
					$input['territoryId'] = (string) $row['territory_id'];
				}
				$requester  = (string) ( $row['participant_id'] ?? '' );
				$input      = self::assignee_for_request( $requester, $input );
				$assignment = self::create_assignment( $input );
				// A group's request is answered with one of that group's cards. A
				// publisher's own request may be answered with a free card of any
				// group, as giving that publisher a card directly may:
				// create_assignment() has already checked the card's own group.
				if ( '' === $requester && (int) ( $assignment['groupId'] ?? 0 ) !== $group_id ) {
					throw new Domain_Error( 'This territory is not allocated to the requesting group.', 409, 'request_group_mismatch' );
				}
				$now = Input::now();
				Db::clear_error();
				$updated = $wpdb->update(
					$table,
					array(
						'status'      => 'approved',
						'updated_at'  => $now,
						'resolved_at' => $now,
						'resolved_by' => get_current_user_id() > 0 ? get_current_user_id() : null,
					),
					array(
						'id'     => $id,
						'status' => 'open',
					)
				);
				if ( Db::has_error() || 1 !== $updated ) {
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory request could not be resolved safely.' );
					}
					throw new Domain_Error( 'The request changed while it was being approved.', 409, 'request_changed' );
				}
				Request_Notices::request_closed( Notifications::TERRITORY_REQUEST, $id );
				Security::require_audit( 'territory.request.approve', 'territory_request', $id, $group_id, 'success', self::device_audit_metadata() );
				return $assignment;
			}
		);
	}

	/**
	 * Decline one open territory request.
	 *
	 * The request row is locked and the decline and its audit event are saved
	 * in one transaction, so a decline whose audit cannot be saved (a phone
	 * without a WordPress account leaves no other trace) is undone and can be
	 * tried again.
	 *
	 * @param string $id Request identifier.
	 * @return array<string,mixed> Declined request.
	 * @throws Domain_Error When validation, scope, or ownership fails.
	 * @throws \RuntimeException When the request cannot be resolved safely.
	 */
	public static function decline_request( string $id ): array {
		global $wpdb;
		self::require_manager();
		$id    = Input::id( $id, 'requestId' );
		$table = Tables::name( 'territory_requests' );
		Db::transaction(
			static function () use ( $wpdb, $id, $table ): void {
				Db::clear_error();
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
				if ( Db::has_error() || ! is_array( $row ) ) {
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory request could not be read safely.' );
					}
					throw new Domain_Error( 'Territory request not found.', 404, 'not_found' );
				}
				if ( 'open' !== (string) ( $row['status'] ?? '' ) ) {
					throw new Domain_Error( 'Only open requests can be declined.', 409, 'request_not_open' );
				}
				$group_id = (int) ( $row['group_id'] ?? 0 );
				if ( $group_id <= 0 ) {
					throw new \RuntimeException( 'The territory request has invalid group ownership.' );
				}
				self::require_manager_group( $group_id );
				$now = Input::now();
				Db::clear_error();
				$updated = $wpdb->update(
					$table,
					array(
						'status'      => 'declined',
						'updated_at'  => $now,
						'resolved_at' => $now,
						'resolved_by' => get_current_user_id() > 0 ? get_current_user_id() : null,
					),
					array(
						'id'     => $id,
						'status' => 'open',
					)
				);
				if ( Db::has_error() || 1 !== $updated ) {
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The territory request could not be resolved safely.' );
					}
					throw new Domain_Error( 'The request changed while it was being declined.', 409, 'request_changed' );
				}
				Request_Notices::request_closed( Notifications::TERRITORY_REQUEST, $id );
				Security::require_audit( 'territory.request.decline', 'territory_request', $id, $group_id, 'success', self::device_audit_metadata() );
			}
		);
		return self::request( $id );
	}

	/**
	 * A publisher's own request can only give the card to that publisher. Apps
	 * installed before plugin 0.1.290 approve every request "to the group", so
	 * that choice is read as "to whoever asked"; any other holder is refused
	 * rather than leaving the publisher with an approved request and no card.
	 *
	 * @param string              $participant_id Requesting publisher, or '' for a group's request.
	 * @param array<string,mixed> $input          Approval values.
	 * @return array<string,mixed> Values for create_assignment().
	 * @throws Domain_Error When another holder was chosen.
	 */
	private static function assignee_for_request( string $participant_id, array $input ): array {
		if ( '' === $participant_id ) {
			return $input;
		}
		$type  = (string) ( $input['assigneeType'] ?? '' );
		$other = (string) ( $input['participantId'] ?? '' );
		if ( ! in_array( $type, array( '', 'group', 'publisher' ), true ) || ( '' !== $other && $other !== $participant_id ) ) {
			throw new Domain_Error( 'A publisher asked for this card, so it can only be given to that publisher. Decline the request to do something else.', 422, 'request_for_publisher' );
		}
		unset( $input['overseerUserId'], $input['circuitOverseerName'] );
		$input['assigneeType']  = 'publisher';
		$input['participantId'] = $participant_id;
		return $input;
	}

	/**
	 * The display name of the publisher who made a request; '' when unknown.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	private static function requester_name( string $participant_id ): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT first_name, last_name FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ), ARRAY_A );
		return is_array( $row ) ? trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ) : '';
	}

	/**
	 * One open request as its Inbox item names it; null once it is answered.
	 *
	 * For the people who can answer it (Request_Notices), so no permission is
	 * asked here: the caller has decided who may know. The note is left out.
	 *
	 * @param string $id Request identifier.
	 * @return array{groupId:int,groupLabel:string,participantId:string,requestedBy:int,requesterName:string,territoryNumber:int|null,territoryLocality:string}|null
	 * @throws \RuntimeException When the request cannot be read safely.
	 */
	public static function open_request_for_notice( string $id ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT r.group_id, r.participant_id, r.requested_by, g.label group_label, t.number territory_number, t.locality territory_locality
				 FROM %i r
				 LEFT JOIN %i g ON g.id = r.group_id
				 LEFT JOIN %i t ON t.id = r.territory_id
				 WHERE r.id = %s AND r.status = 'open'",
				Tables::name( 'territory_requests' ),
				Tables::name( 'groups' ),
				Tables::name( 'territories' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory request could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$participant_id = (string) ( $row['participant_id'] ?? '' );
		return array(
			'groupId'           => self::required_group_id( $row, 'territory request' ),
			'groupLabel'        => (string) ( $row['group_label'] ?? '' ),
			'participantId'     => $participant_id,
			'requestedBy'       => (int) ( $row['requested_by'] ?? 0 ),
			'requesterName'     => '' === $participant_id ? '' : self::requester_name( $participant_id ),
			'territoryNumber'   => null === ( $row['territory_number'] ?? null ) ? null : (int) $row['territory_number'],
			'territoryLocality' => (string) ( $row['territory_locality'] ?? '' ),
		);
	}

	/**
	 * Which of some requests still wait for an answer.
	 *
	 * @param string[] $ids Request identifiers.
	 * @return list<string>
	 * @throws \RuntimeException When the requests cannot be read safely.
	 */
	public static function open_request_ids( array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"SELECT id FROM %i WHERE status = 'open' AND id IN ($placeholders)",
				Tables::name( 'territory_requests' ),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory requests could not be read safely.' );
		}
		return array_map( static fn ( array $row ): string => (string) ( $row['id'] ?? '' ), array_values( $rows ) );
	}

	/**
	 * Shape one territory request for REST output.
	 *
	 * @param array<string,mixed> $row Stored request row with optional territory join.
	 * @return array<string,mixed> Request projection.
	 * @throws \RuntimeException When stored request data is invalid.
	 */
	private static function shape_request( array $row ): array {
		$status = (string) ( $row['status'] ?? '' );
		if ( ! in_array( $status, array( 'open', 'approved', 'declined' ), true ) ) {
			throw new \RuntimeException( 'A stored territory request has an invalid status.' );
		}
		$shaped         = array(
			'id'                => (string) $row['id'],
			'territoryId'       => null === $row['territory_id'] ? null : (string) $row['territory_id'],
			'territoryNumber'   => null === ( $row['territory_number'] ?? null ) ? null : (int) $row['territory_number'],
			'territoryLocality' => null === ( $row['territory_locality'] ?? null ) ? null : (string) $row['territory_locality'],
			'territoryType'     => null === $row['territory_id'] ? null : self::stored_territory_type( $row ),
			'groupId'           => (int) $row['group_id'],
			'status'            => $status,
			'note'              => null === $row['note'] || '' === (string) $row['note'] ? null : (string) $row['note'],
			'createdAt'         => (string) $row['created_at'],
			'updatedAt'         => (string) $row['updated_at'],
			'resolvedAt'        => null === $row['resolved_at'] ? null : (string) $row['resolved_at'],
		);
		$participant_id = null === ( $row['participant_id'] ?? null ) || '' === (string) $row['participant_id'] ? null : (string) $row['participant_id'];
		if ( null !== $participant_id ) {
			$shaped['participantId'] = $participant_id;
			$shaped['requesterName'] = self::requester_name( $participant_id );
		}
		return $shaped;
	}

	/**
	 * List territories in the current user's group scope.
	 *
	 * @return list<array<string,mixed>> Territory summaries.
	 * @throws \RuntimeException When the authorized territory list cannot be read safely.
	 */
	public static function list(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$table              = Tables::name( 'territories' );
		$groups             = Security::current_user_groups();
		$include_unassigned = Security::can_all_active_groups( 'clm_manage_territories' );
		if ( ! $groups && ! $include_unassigned ) {
			return array();
		} foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_territories' );
		}
		$in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		if ( ! $groups ) {
			$where = 't.group_id IS NULL';
		} else {
			$where = $include_unassigned
				? "(t.group_id IN ({$in}) OR t.group_id IS NULL)"
				: "t.group_id IN ({$in})";
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains generated %d tokens and values remain prepare arguments.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id,t.group_id,t.allocation_type,t.allocation_group_id,t.allocation_purpose,
					t.allocation_assigned_date,t.allocation_estimated_completion_date,
					t.number,t.locality,t.territory_type,t.status,t.is_exception,t.boundaries_drawn,t.created_at,t.updated_at
				 FROM %i t WHERE {$where} ORDER BY t.number,t.id LIMIT 5001",
				$table,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The authorized territory list could not be read safely.' );
		}
		self::assert_list_within_limit( $rows, 'Territory list' );
		return array_map( array( self::class, 'shape_summary' ), $rows );
	}

	/**
	 * Return one territory with decrypted protected fields.
	 *
	 * @param string $id Territory identifier.
	 * @return array<string,mixed> Territory projection.
	 */
	public static function get( string $id ): array {
		Security::require_cap( 'clm_manage_territories' );
		$row = self::row( $id );
		Security::require_scope( self::stored_group_id( $row ), 'clm_manage_territories' );
		return self::shape( $row ); }

	/**
	 * Require access to one territory without loading or decrypting its payload.
	 *
	 * @param string $id Territory identifier.
	 * @throws Domain_Error When the territory does not exist or is outside the manager's scope.
	 * @throws \RuntimeException When the minimal access row cannot be read safely.
	 */
	public static function require_access( string $id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$id    = Input::id( $id );
		$table = Tables::name( 'territories' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s', $table, $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Territory access could not be verified safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		}
		Security::require_scope( self::stored_group_id( $row ), 'clm_manage_territories' );
	}

	/**
	 * Create a territory.
	 *
	 * @param array<string,mixed> $input Territory values.
	 * @return array<string,mixed> Created territory.
	 */
	public static function create( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$group_id   = self::input_group_id( $input['groupId'] ?? null );
		$allocation = self::allocation_request( $input, null );
		$schedule   = self::allocation_schedule_request( $input, null, $allocation, 'unassigned' !== $allocation['type'] );
		Security::require_scope( $group_id, 'clm_manage_territories' );
		self::require_allocation_scope( $allocation );
		$id                     = Input::uuid();
		$now                    = Input::now();
		$data                   = self::values( $input, true, $id, $group_id, array(), $allocation, $schedule, true );
		$data['group_id']       = $group_id;
		$data                  += array(
			'id'         => $id,
			'created_at' => $now,
			'updated_at' => $now,
		);
		$allocation_cycle_token = null;
		Db::transaction(
			static function () use ( $wpdb, $data, $id, $group_id, $allocation, &$allocation_cycle_token ): void {
				if ( null === $group_id ) {
					Security::require_scope( null, 'clm_manage_territories' );
					self::lock_unassigned_number_namespace();
					self::assert_unassigned_number_available( (int) $data['number'], $id );
				}
				self::lock_active_territory_groups( array( $group_id, $allocation['groupId'] ) );
				Db::assert_write( $wpdb->insert( Tables::name( 'territories' ), $data ) );
				$allocation_cycle_token = Territory_Allocation_Cycles::synchronize_locked( $data );
				Security::require_audit( 'territory.create', 'territory', $id, $group_id );
			}
		);
		$result                         = self::get( $id );
		$result['allocationCycleToken'] = $allocation_cycle_token;
		return $result;
	}

	/**
	 * Update a territory.
	 *
	 * @param string              $id    Territory identifier.
	 * @param array<string,mixed> $input Changed values.
	 * @return array<string,mixed> Updated territory.
	 * @throws Domain_Error When validation, authorization, or concurrency checks fail.
	 */
	public static function update( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$id        = Input::id( $id );
		$row       = self::row( $id );
		$old_group = self::stored_group_id( $row );
		Security::require_scope( $old_group, 'clm_manage_territories' );
		$group_supplied          = array_key_exists( 'groupId', $input );
		$requested_group         = $group_supplied ? self::input_group_id( $input['groupId'] ) : $old_group;
		$allocation_supplied     = self::allocation_fields_supplied( $input );
		$schedule_supplied       = self::allocation_schedule_fields_supplied( $input );
		$expected_allocation     = self::stored_allocation( $row );
		$expected_trackable      = self::trackable_state( $row );
		$trackability_transition = self::trackability_transition( $row, $input );
		$expected_revision       = null;
		if ( $allocation_supplied || $schedule_supplied ) {
			$expected_revision = self::expected_allocation_revision( $input );
			if ( ! hash_equals( $expected_revision, self::allocation_revision( $row ) ) ) {
				throw new Domain_Error( 'The territory allocation or its dates changed while it was being edited. Reopen it and try again.', 409, 'territory_allocation_changed' );
			}
		}
		$requested_allocation   = self::allocation_request( $input, $row );
		$allocation_changed     = $allocation_supplied && $expected_allocation !== $requested_allocation;
		$responsibility_changed = self::allocation_responsibility_changed( $expected_allocation, $requested_allocation );
		self::allocation_schedule_request( $input, $row, $requested_allocation, $responsibility_changed );
		if ( $group_supplied ) {
			Security::require_scope( $requested_group, 'clm_manage_territories' );
		}
		if ( $allocation_supplied ) {
			self::require_allocation_change_scope( $row, $requested_allocation );
		}
		if ( $schedule_supplied && ! $allocation_changed ) {
			self::require_allocation_scope( $requested_allocation );
		}
		if ( 'none' !== $trackability_transition && 'unassigned' !== $expected_allocation['type'] ) {
			self::require_allocation_scope( $expected_allocation );
		}
		$expected_group         = $old_group;
		$group_id               = $old_group;
		$allocation_cycle_token = null;
		Db::transaction(
			static function () use ( $wpdb, $id, $input, $group_supplied, $requested_group, $allocation_supplied, $schedule_supplied, $expected_allocation, $expected_trackable, $expected_revision, $requested_allocation, $allocation_changed, $trackability_transition, $expected_group, &$old_group, &$group_id, &$allocation_cycle_token ): void {
				$planned_group = $group_supplied ? $requested_group : $expected_group;
				if ( null === $planned_group ) {
					self::lock_unassigned_number_namespace();
				}
				// A date-only edit still authorizes the current responsible group
				// below, so that group has to be locked here too or the check can
				// pass against a group this transaction then deactivates.
				self::lock_active_territory_groups(
					array(
						$group_supplied ? $planned_group : null,
						$allocation_changed ? $requested_allocation['groupId'] : null,
						$schedule_supplied && ! $allocation_changed ? $expected_allocation['groupId'] : null,
						'none' !== $trackability_transition && 'unassigned' !== $expected_allocation['type'] ? $expected_allocation['groupId'] : null,
					)
				);
				$table  = Tables::name( 'territories' );
				$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
				if ( ! $locked ) {
					throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
				}
				$locked_group = self::stored_group_id( $locked );
				if ( $locked_group !== $expected_group ) {
					throw new Domain_Error( 'The territory group changed while it was being edited. Retry the update.', 409, 'territory_group_changed' );
				}
				$old_group = $locked_group;
				Security::require_scope( $old_group, 'clm_manage_territories' );
				if ( null !== $expected_revision && ! hash_equals( $expected_revision, self::allocation_revision( $locked ) ) ) {
					throw new Domain_Error( 'The territory allocation or its dates changed while it was being edited. Reopen it and try again.', 409, 'territory_allocation_changed' );
				}
				if ( self::trackability_fields_supplied( $input ) ) {
					$locked_transition = self::trackability_transition( $locked, $input );
					if ( self::trackable_state( $locked ) !== $expected_trackable || $locked_transition !== $trackability_transition ) {
						throw new Domain_Error( 'The territory visibility changed while it was being edited. Reopen it and try again.', 409, 'territory_visibility_changed' );
					}
				}
				if ( 'none' !== $trackability_transition ) {
					$locked_allocation = self::stored_allocation( $locked );
					if ( $locked_allocation !== $expected_allocation ) {
						throw new Domain_Error( 'The territory allocation changed while it was being edited. Reopen it and try again.', 409, 'territory_allocation_changed' );
					}
					if ( 'unassigned' !== $locked_allocation['type'] ) {
						self::require_allocation_scope( $locked_allocation );
					}
				}
				$allocation                  = self::allocation_request( $input, $locked );
				$allocation_identity_changed = self::stored_allocation( $locked ) !== $allocation;
				$locked_responsibility_moved = self::allocation_responsibility_changed( self::stored_allocation( $locked ), $allocation );
				$schedule                    = self::allocation_schedule_request( $input, $locked, $allocation, $locked_responsibility_moved );
				$group_id                    = $group_supplied ? $requested_group : $old_group;
				Security::require_scope( $group_id, 'clm_manage_territories' );
				if ( $allocation_supplied ) {
					self::require_allocation_change_scope( $locked, $allocation );
				}
				if ( $schedule_supplied && ! $allocation_identity_changed ) {
					self::require_allocation_scope( $allocation );
				}
				self::assert_no_open_assignment_when_allocation_changes( $locked, $allocation, $allocation_supplied, $id );
				self::assert_no_open_assignment_when_hiding( $locked, $input, $id );
				if ( $group_id !== $old_group ) {
					if ( self::locked_assignment_history_exists( $id ) ) {
						throw new Domain_Error( 'Territory assignment history must be removed before moving groups.', 409, 'territory_has_history' );
					}
				}
				$geometry_changed = self::geometry_input_changed( $locked, $input );
				$data             = self::values( $input, false, $id, $group_id, $locked, $allocation, $schedule, $allocation_identity_changed );
				if ( $group_supplied ) {
					$data['group_id'] = $group_id;
				}
				$data['updated_at'] = Input::now();
				if ( null === $group_id ) {
					self::assert_unassigned_number_available( (int) ( $data['number'] ?? $locked['number'] ), $id );
				}
				if ( $geometry_changed ) {
					Territory_Map_Cards::delete_for_territory( $id, $old_group, 'territory.map_card.invalidate_geometry' );
				} elseif ( $group_id !== $old_group ) {
					Territory_Map_Cards::rewrap_for_group_move( $id, $old_group, $group_id );
				}
				Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
				$allocation_cycle_token = Territory_Allocation_Cycles::synchronize_locked( array_merge( $locked, $data ) );
				Security::require_audit( 'territory.update', 'territory', $id, $group_id );
			}
		);
		$result                         = self::get( $id );
		$result['allocationCycleToken'] = $allocation_cycle_token;
		return $result;
	}

	/**
	 * Delete a territory without assignment history.
	 *
	 * @param string $id Territory identifier.
	 */
	public static function delete( string $id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$id       = Input::id( $id );
		$row      = self::row( $id );
		$group_id = self::stored_group_id( $row );
		Security::require_scope( $group_id, 'clm_manage_territories' );
		Db::transaction(
			static function () use ( $wpdb, $id, &$group_id ): void {
				$table  = Tables::name( 'territories' );
				$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
				if ( ! $locked ) {
					throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
				}
				$group_id = self::stored_group_id( $locked );
				Security::require_scope( $group_id, 'clm_manage_territories' );
				if ( self::locked_assignment_history_exists( $id ) ) {
					throw new Domain_Error( 'Territory has assignment history and cannot be deleted.', 409, 'territory_has_history' );
				}
				if ( Territory_Allocation_Cycles::locked_history_exists( $id ) ) {
					throw new Domain_Error( 'Territory has allocation progress history and cannot be deleted.', 409, 'territory_has_history' );
				}
				Territory_Map_Cards::delete_for_territory( $id, $group_id, 'territory.map_card.delete_cascade' );
				Db::assert_write( $wpdb->delete( $table, array( 'id' => $id ), array( '%s' ) ) );
			}
		);
		Security::audit( 'territory.delete', 'territory', $id, $group_id );
	}

	/**
	 * Replace an already-locked territory's geometry with its saved map card.
	 *
	 * A saved S-12 card is the authoritative map source, so its geometry is
	 * mirrored onto the territory inside the caller's transaction and every
	 * reader of the stored coordinates stays consistent with the card. The
	 * territory stores exactly one boundary ring, so a multi-section card
	 * boundary cannot be represented: an empty ring leaves the stored boundary
	 * untouched while the highlighted roads still follow the card.
	 *
	 * @param string                                                                $id          Territory identifier.
	 * @param int|null                                                              $group_id    Authoritative territory group, or null while unassigned.
	 * @param list<array{lat:float,lng:float}>                                      $coordinates Card boundary ring, or an empty list to keep the stored ring.
	 * @param list<array{name:string,coordinates:list<array{lat:float,lng:float}>}> $roads       Card highlighted roads.
	 * @throws \LogicException When no managed transaction holds the territory lock.
	 * @throws \RuntimeException When the locked territory is missing or has changed group.
	 */
	public static function apply_map_card_geometry( string $id, ?int $group_id, array $coordinates, array $roads ): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Territory map-card geometry synchronization requires a managed transaction.' );
		}
		$table = Tables::name( 'territories' );
		Db::clear_error();
		$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $locked ) ) {
			throw new \RuntimeException( 'The territory geometry could not be locked.' );
		}
		if ( self::stored_group_id( $locked ) !== $group_id ) {
			throw new \RuntimeException( 'The territory group changed while its map card was being saved.' );
		}
		$geometry = self::geometry_from_row( $locked );
		if ( $coordinates ) {
			$geometry['coordinates'] = json_decode( self::polygon( $coordinates, 'coordinates' ), true );
		}
		$geometry['highlightedRoads'] = json_decode( self::roads( $roads ), true );
		Db::assert_write(
			$wpdb->update(
				$table,
				array(
					'geometry_encrypted' => Security::encrypt_json( $geometry, 'territory.geometry', $id, $group_id ),
					'coordinates'        => null,
					'highlighted_roads'  => null,
					'updated_at'         => Input::now(),
				),
				array( 'id' => $id )
			)
		);
	}

	/**
	 * Check assignment history under a row lock before move or deletion.
	 *
	 * @param string $id Territory identifier.
	 * @throws \RuntimeException When reference absence cannot be proven.
	 */
	private static function locked_assignment_history_exists( string $id ): bool {
		global $wpdb;

		$assignments = Tables::name( 'territory_assignments' );
		Db::clear_error();
		$reference = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE territory_id = %s LIMIT 1 FOR UPDATE', $assignments, $id )
		);
		if ( Db::has_error() || false === $reference ) {
			throw new \RuntimeException( 'Territory assignment history could not be verified safely.' );
		}
		return null !== $reference;
	}

	/**
	 * List territory assignment history in the current group scope.
	 *
	 * @param string|null $service_year Optional service-year filter.
	 * @param string|null $territory_id Optional territory filter.
	 * @return list<array<string,mixed>> Assignment projections.
	 * @throws \RuntimeException When assignment history cannot be read.
	 */
	public static function assignments( ?string $service_year = null, ?string $territory_id = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$a      = Tables::name( 'territory_assignments' );
		$t      = Tables::name( 'territories' );
		$u      = $wpdb->users;
		$groups = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		} foreach ( $groups as $gid ) {
			Security::require_group( $gid, 'clm_manage_territories' );
		} $in    = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$where   = array(
			"a.group_id IN ({$in})",
		);
		$args    = array_merge( array( $a, $t, $u ), $groups );
		$filters = self::assignment_filters( $service_year, $territory_id );
		$where   = array_merge( $where, $filters['where'] );
		$args    = array_merge( $args, $filters['args'] );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder or composable query API; identifiers use %i, filters are fixed fragments, and all values remain prepare arguments.
		$sql = 'SELECT a.*, t.number territory_number, t.locality territory_locality, t.territory_type, COALESCE(u.display_name,a.overseer_name) overseer_name FROM %i a INNER JOIN %i t ON t.id = a.territory_id LEFT JOIN %i u ON u.ID = a.overseer_user_id WHERE ' . implode( ' AND ', $where ) . ' ORDER BY t.number, a.date_assigned DESC LIMIT 5001';
		$sql = $wpdb->prepare( $sql, ...$args );
		Db::clear_error();
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory assignment history could not be read.' );
		}
		self::assert_list_within_limit( $rows, 'Territory assignment list' );
		return array_map( array( self::class, 'shape_assignment' ), $rows );
	}

	/**
	 * Create an open territory assignment.
	 *
	 * The territory's own group is the default assignee. An assignment may
	 * instead name a platform territory overseer or a circuit overseer who has
	 * no platform account and is recorded by name only.
	 *
	 * @param array<string,mixed> $input Assignment values.
	 * @return array<string,mixed> Created assignment.
	 * @throws Domain_Error When the assignee or assignment slot is invalid.
	 */
	public static function create_assignment( array $input ): array {
		global $wpdb;
		self::require_manager();
		$territory_id = Input::id( $input['territoryId'] ?? '', 'territoryId' );
		$territory    = self::row( $territory_id );
		$owner_group  = self::stored_group_id( $territory );
		$group_id     = self::assignment_group_for_territory( $territory );
		$purpose      = self::stored_allocation_purpose( $territory );
		self::require_manager_scope( $owner_group );
		self::require_manager_group( $group_id );
		$type           = self::assignee_type( $input );
		$user_id        = 'overseer' === $type ? Input::integer( $input['overseerUserId'] ?? 0, 1, PHP_INT_MAX, 'overseerUserId' ) : null;
		$co_name        = 'circuit_overseer' === $type ? Input::text( $input['circuitOverseerName'] ?? '', 190, 'circuitOverseerName', true ) : '';
		$participant_id = 'publisher' === $type ? Input::id( $input['participantId'] ?? '', 'participantId' ) : null;
		$year           = self::service_year( (string) ( $input['serviceYear'] ?? '' ) );
		$date           = Input::date( $input['dateAssigned'] ?? '', 'dateAssigned' );
		$id             = Input::uuid();
		Db::transaction(
			static function () use ( $wpdb, $territory_id, $owner_group, &$group_id, $purpose, $type, $user_id, $co_name, $participant_id, $year, $date, $id ): void {
				$territories       = Tables::name( 'territories' );
				$table             = Tables::name( 'territory_assignments' );
				$expected_group_id = $group_id;
				self::lock_manager_group_for_write( $expected_group_id );
				$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id, allocation_type, allocation_group_id, allocation_purpose, status, is_exception FROM %i WHERE id = %s FOR UPDATE', $territories, $territory_id ), ARRAY_A );
				if ( ! $locked ) {
					throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
				}
				$locked_owner_group = self::stored_group_id( $locked );
				if ( $locked_owner_group !== $owner_group ) {
					throw new Domain_Error( 'The territory security scope changed while the assignment was being created.', 409, 'territory_group_changed' );
				}
				self::require_manager_scope( $locked_owner_group );
				$group_id = self::assignment_group_for_territory( $locked );
				if ( $expected_group_id !== $group_id ) {
					throw new Domain_Error( 'The territory allocation changed while the assignment was being created.', 409, 'territory_allocation_changed' );
				}
				$locked_purpose = self::stored_allocation_purpose( $locked );
				if ( $purpose !== $locked_purpose ) {
					throw new Domain_Error( 'The territory allocation changed while the assignment was being created.', 409, 'territory_allocation_changed' );
				}
				self::require_manager_group( $group_id );
				self::assert_assignable_territory( $locked );
				$assignee = self::resolve_assignee( $type, $user_id, $co_name, $group_id, $participant_id );
				if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE territory_id = %s AND date_completed IS NULL FOR UPDATE', $table, $territory_id ) ) ) {
					throw new Domain_Error( 'Territory is already assigned.', 409, 'slot_conflict' );
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'                 => $id,
							'territory_id'       => $territory_id,
							'group_id'           => $group_id,
							'participant_id'     => $assignee['participant_id'],
							'allocation_purpose' => $locked_purpose,
							'assignee_type'      => $type,
							'overseer_user_id'   => $assignee['user_id'],
							'overseer_name'      => $assignee['name'],
							'service_year'       => $year,
							'date_assigned'      => $date,
							'date_completed'     => null,
							'created_at'         => Input::now(),
							'updated_at'         => Input::now(),
						)
					)
				);
				if ( null !== self::$device_servant ) {
					// A phone without a WordPress account leaves no other trace of
					// who gave the card out, so the card stays in unless this is saved.
					Security::require_audit( 'territory.assignment.create', 'territory_assignment', $id, $group_id, 'success', self::device_audit_metadata() );
				}
			}
		);
		if ( null === self::$device_servant ) {
			Security::audit( 'territory.assignment.create', 'territory_assignment', $id, $group_id );
		}
		return self::assignment( $id );
	}

	/**
	 * Update a territory assignment while preserving open-slot invariants.
	 *
	 * @param string              $id    Assignment identifier.
	 * @param array<string,mixed> $input Changed values.
	 * @return array<string,mixed> Updated assignment.
	 */
	public static function update_assignment( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		$id           = Input::id( $id );
		$row          = self::assignment_row( $id );
		$group_id     = self::required_group_id( $row, 'territory assignment' );
		$territory_id = (string) $row['territory_id'];
		Security::require_group( $group_id, 'clm_manage_territories' );
		Db::transaction(
			static function () use ( $wpdb, $id, $input, $territory_id, &$group_id ): void {
				$expected_group_id = $group_id;
				Security::lock_active_group_for_write( $expected_group_id, 'clm_manage_territories' );
				$table     = Tables::name( 'territory_assignments' );
				$context   = self::locked_assignment_context( $territory_id, $id );
				$territory = $context[0];
				$locked    = $context[1];
				$group_id  = self::required_group_id( $locked, 'territory assignment' );
				if ( $expected_group_id !== $group_id ) {
					throw new Domain_Error( 'The assignment group changed while it was being updated.', 409, 'assignment_group_changed' );
				}
				Security::require_group( $group_id, 'clm_manage_territories' );

				$data = array( 'updated_at' => Input::now() );
				if ( array_key_exists( 'dateAssigned', $input ) ) {
					$data['date_assigned'] = Input::date( $input['dateAssigned'], 'dateAssigned' );
				}
				if ( array_key_exists( 'dateCompleted', $input ) ) {
					$data['date_completed'] = Input::date( $input['dateCompleted'], 'dateCompleted', true );
				}
				$date_assigned  = (string) ( $data['date_assigned'] ?? $locked['date_assigned'] );
				$date_completed = array_key_exists( 'date_completed', $data ) ? $data['date_completed'] : $locked['date_completed'];
				self::assert_assignment_dates( $date_assigned, null === $date_completed ? null : (string) $date_completed );
				$assignee_changed  = array_key_exists( 'assigneeType', $input )
					|| array_key_exists( 'overseerUserId', $input )
					|| array_key_exists( 'circuitOverseerName', $input )
					|| array_key_exists( 'participantId', $input );
				$current_type      = Input::enum( (string) ( $locked['assignee_type'] ?? 'overseer' ), self::ASSIGNEE_TYPES, 'storedAssigneeType' );
				$type              = self::assignee_type( $input, $current_type );
				$uid               = null;
				$co_name           = '';
				$participant_id    = null;
				$validate_assignee = $assignee_changed || null === $date_completed;
				if ( $validate_assignee ) {
					if ( 'overseer' === $type ) {
						$uid_source = array_key_exists( 'overseerUserId', $input )
							? $input['overseerUserId']
							: ( 'overseer' === $current_type ? ( $locked['overseer_user_id'] ?? 0 ) : 0 );
						$uid        = Input::integer( $uid_source, 1, PHP_INT_MAX, 'overseerUserId' );
					} elseif ( 'circuit_overseer' === $type ) {
						$co_name_source = array_key_exists( 'circuitOverseerName', $input )
							? $input['circuitOverseerName']
							: ( 'circuit_overseer' === $current_type ? ( $locked['overseer_name'] ?? '' ) : '' );
						$co_name        = Input::text( $co_name_source, 190, 'circuitOverseerName', true );
					} elseif ( 'publisher' === $type ) {
						$pid_source     = array_key_exists( 'participantId', $input )
							? $input['participantId']
							: ( 'publisher' === $current_type ? ( $locked['participant_id'] ?? '' ) : '' );
						$participant_id = Input::id( $pid_source, 'participantId' );
					}
					$assignee = self::resolve_assignee( $type, $uid, $co_name, $group_id, $participant_id );
					if ( $assignee_changed ) {
						$data['assignee_type']    = $type;
						$data['overseer_user_id'] = $assignee['user_id'];
						$data['participant_id']   = $assignee['participant_id'];
						$data['overseer_name']    = $assignee['name'];
					}
				}
				if ( array_key_exists( 'dateCompleted', $input ) && null === $data['date_completed'] ) {
					self::assert_assignment_matches_current_allocation( $territory, $group_id, self::stored_allocation_purpose( $locked ) );
					self::assert_assignable_territory( $territory );
					self::assert_reopen_slot_available( $territory_id, $id );
				}
				$previous_holder = (string) ( $locked['participant_id'] ?? '' );
				$previous_date   = (string) ( $locked['date_assigned'] ?? '' );
				$holder_changed  = isset( $data['participant_id'] ) && $previous_holder !== (string) $data['participant_id'];
				$date_changed    = $previous_date !== (string) $date_assigned;
				if ( $holder_changed || $date_changed ) {
					$data['reminder_90d_sent_at']  = null;
					$data['reminder_120d_sent_at'] = null;
				}
				if ( $holder_changed ) {
					$data['holder_left_notice_sent_at'] = null;
				}
				Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
			}
		);
		Security::audit( 'territory.assignment.update', 'territory_assignment', $id, $group_id );
		return self::assignment( $id );
	}

	/**
	 * Return one territory assignment.
	 *
	 * @param string $id Assignment identifier.
	 * @return array<string,mixed> Assignment projection.
	 * @throws Domain_Error When the assignment does not exist.
	 */
	public static function assignment( string $id ): array {
		global $wpdb;
		self::require_manager();
		$id  = Input::id( $id );
		$a   = Tables::name( 'territory_assignments' );
		$t   = Tables::name( 'territories' );
		$u   = $wpdb->users;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT a.*, t.number territory_number, t.locality territory_locality, t.territory_type, COALESCE(u.display_name,a.overseer_name) overseer_name FROM %i a INNER JOIN %i t ON t.id = a.territory_id LEFT JOIN %i u ON u.ID = a.overseer_user_id WHERE a.id = %s', $a, $t, $u, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Territory assignment not found.', 404, 'not_found' );
		} self::require_manager_group( self::required_group_id( $row, 'territory assignment' ) );
		return self::shape_assignment( $row );
	}

	/**
	 * Delete territory assignment history after sensitive confirmation.
	 *
	 * @param string $id Assignment identifier.
	 */
	public static function delete_assignment( string $id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$row      = self::assignment_row( $id );
		$group_id = self::required_group_id( $row, 'territory assignment' );
		Security::require_group( $group_id, 'clm_manage_territories' );
		Db::assert_write( $wpdb->delete( Tables::name( 'territory_assignments' ), array( 'id' => $id ), array( '%s' ) ) );
		Security::audit( 'territory.assignment.delete', 'territory_assignment', $id, $group_id ); }

	/**
	 * Give out one card from the territory servant tools.
	 *
	 * The card goes to the group responsible for it, or to the circuit
	 * overseer by name; giving a card to a named overseer stays in WordPress.
	 * The date defaults to today (site time) and cannot be in the future; the
	 * service year follows from the date, as the congregation counts it.
	 * create_assignment() does the rest, with every check WordPress makes.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        assigneeType, circuitOverseerName and dateAssigned.
	 * @return array<string,mixed> The new assignment.
	 * @throws Domain_Error When validation, allocation or the card's state refuses it.
	 */
	public static function issue_card( string $territory_id, array $input ): array {
		self::require_manager();
		Input::assert_exact_keys( $input, array( 'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned' ), 'territory issue' );
		$territory_id = Input::id( $territory_id, 'territoryId' );
		return self::create_assignment( array( 'territoryId' => $territory_id ) + self::servant_assignment_values( $input ) );
	}

	/**
	 * Mark a card returned from the territory servant tools.
	 *
	 * Completes the card's open assignment, whoever holds it. The date
	 * defaults to today (site time), cannot be in the future, and cannot be
	 * before the card was given out.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        dateCompleted.
	 * @return array<string,mixed> The completed assignment.
	 * @throws Domain_Error When the card is not given out or the date is refused.
	 * @throws \RuntimeException When the assignment cannot be read or written safely.
	 */
	public static function return_card( string $territory_id, array $input ): array {
		global $wpdb;
		self::require_manager();
		Input::assert_exact_keys( $input, array( 'dateCompleted' ), 'territory return' );
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$today        = current_datetime()->format( 'Y-m-d' );
		$completed    = null === ( $input['dateCompleted'] ?? null ) || '' === ( $input['dateCompleted'] ?? '' )
			? $today
			: (string) Input::date( $input['dateCompleted'], 'dateCompleted' );
		if ( $completed > $today ) {
			throw new Domain_Error( 'The return date cannot be in the future.', 422, 'invalid_completion_date' );
		}
		$table       = Tables::name( 'territory_assignments' );
		$territories = Tables::name( 'territories' );
		Db::clear_error();
		$open = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, group_id FROM %i WHERE territory_id = %s AND date_completed IS NULL LIMIT 1', $table, $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory assignment could not be read safely.' );
		}
		if ( ! is_array( $open ) ) {
			throw new Domain_Error( 'This card is not given out.', 409, 'territory_not_issued' );
		}
		$assignment_id = (string) $open['id'];
		$group_id      = self::required_group_id( $open, 'territory assignment' );
		self::require_manager_group( $group_id );
		Db::transaction(
			static function () use ( $wpdb, $table, $territories, $territory_id, $assignment_id, $group_id, $completed ): void {
				// The same order as every other assignment write: group, card, assignment.
				self::lock_manager_group_for_write( $group_id );
				Db::clear_error();
				$territory = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s FOR UPDATE', $territories, $territory_id ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The territory could not be locked safely.' );
				}
				if ( ! is_string( $territory ) ) {
					throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
				}
				Db::clear_error();
				$locked = $wpdb->get_row(
					$wpdb->prepare( 'SELECT id, group_id, date_assigned FROM %i WHERE territory_id = %s AND date_completed IS NULL LIMIT 1 FOR UPDATE', $table, $territory_id ),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The territory assignment could not be locked safely.' );
				}
				if ( ! is_array( $locked ) ) {
					throw new Domain_Error( 'This card is not given out.', 409, 'territory_not_issued' );
				}
				if ( (string) $locked['id'] !== $assignment_id || self::required_group_id( $locked, 'territory assignment' ) !== $group_id ) {
					throw new Domain_Error( 'The card changed while it was being returned. Try again.', 409, 'stale_assignment' );
				}
				if ( $completed < (string) $locked['date_assigned'] ) {
					throw new Domain_Error( 'The return date cannot be before the card was given out.', 422, 'invalid_completion_date' );
				}
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'date_completed' => $completed,
							'updated_at'     => Input::now(),
						),
						array( 'id' => $assignment_id )
					)
				);
				// In the same transaction: a card is not marked returned unless this is saved.
				Security::require_audit( 'territory.assignment.return', 'territory_assignment', $assignment_id, $group_id, 'success', self::device_audit_metadata() );
			}
		);
		return self::assignment( $assignment_id );
	}

	/**
	 * Approve one open request from the territory servant tools.
	 *
	 * A request for any card is approved by choosing a free card
	 * (territoryId): one of that group's for a group's request, any group's
	 * for a publisher's own request. A request that names a card gives out
	 * that card, so territoryId may be left out or must name the same card.
	 * approve_request() then gives the card out, with every check WordPress
	 * makes, and marks the request approved.
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input assigneeType, circuitOverseerName, dateAssigned and territoryId.
	 * @return array<string,mixed> The new assignment.
	 * @throws Domain_Error When validation, scope, or the request's state refuses it.
	 * @throws \RuntimeException When the request cannot be read safely.
	 */
	public static function servant_approve_request( string $id, array $input ): array {
		global $wpdb;
		self::require_manager();
		Input::assert_exact_keys( $input, array( 'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned', 'territoryId' ), 'request approval' );
		$id     = Input::id( $id, 'requestId' );
		$chosen = null === ( $input['territoryId'] ?? null ) || '' === ( $input['territoryId'] ?? '' )
			? null
			: Input::id( $input['territoryId'], 'territoryId' );
		Db::clear_error();
		// A request's card never changes after it is made, so this read decides.
		$named = $wpdb->get_row( $wpdb->prepare( 'SELECT territory_id FROM %i WHERE id = %s', Tables::name( 'territory_requests' ), $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory request could not be read safely.' );
		}
		if ( ! is_array( $named ) ) {
			throw new Domain_Error( 'Territory request not found.', 404, 'not_found' );
		}
		$named_card = null === $named['territory_id'] ? null : (string) $named['territory_id'];
		if ( null === $named_card && null === $chosen ) {
			throw new Domain_Error( 'Choose a card to give out for this request.', 422, 'territory_required' );
		}
		if ( null !== $named_card && null !== $chosen && $chosen !== $named_card ) {
			throw new Domain_Error( 'This request is for another card.', 422, 'territory_not_allowed' );
		}
		unset( $input['territoryId'] );
		$values = self::servant_assignment_values( $input );
		if ( null === $named_card ) {
			$values['territoryId'] = $chosen;
		}
		return self::approve_request( $id, $values );
	}

	/**
	 * Who holds each card now, for the territory servant tools.
	 *
	 * One entry per given card, in the same order: the responsible group
	 * (when a service group in use is responsible), whether the card can be
	 * given out now, and who has it since when.
	 *
	 * @param array<int,string> $territory_ids Cards in the order the tools list them.
	 * @return list<array{territoryId:string,groupId:int|null,issuable:bool,holder:array{type:string,name:string|null,since:string|null,isYou:bool}|null}>
	 * @throws Domain_Error When the caller may not see every card.
	 * @throws \RuntimeException When the cards cannot be read safely.
	 */
	public static function servant_card_states( array $territory_ids ): array {
		global $wpdb;
		self::require_congregation_manager();
		$user_id = get_current_user_id();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id territory_id, t.allocation_type, t.allocation_group_id, allocation_group.id active_allocation_group_id,
					a.id assignment_id, a.assignee_type, a.overseer_user_id, a.overseer_name, a.date_assigned
				 FROM %i t
				 LEFT JOIN %i allocation_group ON allocation_group.id = t.allocation_group_id
					AND allocation_group.active = 1 AND allocation_group.deleted_at IS NULL
				 LEFT JOIN %i a ON a.territory_id = t.id AND a.date_completed IS NULL
				 WHERE t.status = 'active' AND t.is_exception = 0
				 ORDER BY t.number, t.id LIMIT 2001",
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'territory_assignments' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory card states could not be read.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new Domain_Error( 'There are too many territory cards to display safely.', 413, 'too_many_territory_cards' );
		}
		$states = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territory card states could not be read.' );
			}
			$territory_id = (string) $row['territory_id'];
			if ( isset( $states[ $territory_id ] ) ) {
				// Two open assignments on one card break the slot invariant.
				throw new \RuntimeException( 'A territory card has more than one open assignment.' );
			}
			$group_id = 'service_group' === (string) ( $row['allocation_type'] ?? '' ) && null !== ( $row['active_allocation_group_id'] ?? null )
				? (int) $row['allocation_group_id']
				: null;
			$holder   = null;
			if ( null !== ( $row['assignment_id'] ?? null ) ) {
				$type = (string) ( $row['assignee_type'] ?? '' );
				if ( ! in_array( $type, self::ASSIGNEE_TYPES, true ) ) {
					throw new \RuntimeException( 'A stored territory assignment has an invalid assignee type.' );
				}
				$type   = self::mobile_holder_type( $type );
				$name   = trim( (string) ( $row['overseer_name'] ?? '' ) );
				$since  = (string) ( $row['date_assigned'] ?? '' );
				$valid  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $since, new \DateTimeZone( 'UTC' ) );
				$holder = array(
					'type'  => $type,
					'name'  => '' === $name ? null : $name,
					'since' => $valid && $valid->format( 'Y-m-d' ) === $since ? $since : null,
					'isYou' => 'overseer' === $type && $user_id > 0 && (int) ( $row['overseer_user_id'] ?? 0 ) === $user_id,
				);
			}
			$states[ $territory_id ] = array(
				'territoryId' => $territory_id,
				'groupId'     => $group_id,
				'issuable'    => null !== $group_id && null === $holder,
				'holder'      => $holder,
			);
		}
		$out = array();
		foreach ( $territory_ids as $territory_id ) {
			$territory_id = (string) $territory_id;
			// A card added between the two reads shows as not given out until the next refresh.
			$out[] = $states[ $territory_id ] ?? array(
				'territoryId' => $territory_id,
				'groupId'     => null,
				'issuable'    => false,
				'holder'      => null,
			);
		}
		return $out;
	}

	/**
	 * Card requests for the territory servant tools.
	 *
	 * Every open request, oldest first, then requests answered in the last
	 * 30 days (at most 50), newest first. Never more than 500 in all, the
	 * most the apps accept: more than 500 open requests are refused, and the
	 * answered ones fill only the room left.
	 *
	 * @return list<array<string,mixed>> Request projections.
	 * @throws Domain_Error When the caller may not see every request or there are too many.
	 * @throws \RuntimeException When requests cannot be read safely.
	 */
	public static function servant_requests(): array {
		global $wpdb;
		self::require_congregation_manager();
		$table       = Tables::name( 'territory_requests' );
		$territories = Tables::name( 'territories' );
		Db::clear_error();
		$open = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.territory_id, r.group_id, r.participant_id, r.note, r.status, r.created_at, r.updated_at, r.resolved_at,
					t.number territory_number, t.locality territory_locality, t.territory_type
				 FROM %i r LEFT JOIN %i t ON t.id = r.territory_id
				 WHERE r.status = 'open'
				 ORDER BY r.created_at, r.id LIMIT 501",
				$table,
				$territories
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $open ) ) {
			throw new \RuntimeException( 'Territory requests could not be read.' );
		}
		if ( count( $open ) > self::SERVANT_REQUEST_LIMIT ) {
			throw new Domain_Error( 'There are too many territory requests to display safely.', 413, 'too_many_territory_requests' );
		}
		$room     = min( self::SERVANT_RESOLVED_REQUEST_LIMIT, self::SERVANT_REQUEST_LIMIT - count( $open ) );
		$resolved = array();
		if ( $room > 0 ) {
			$since = current_datetime()->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( '-' . self::SERVANT_RESOLVED_REQUEST_DAYS . ' days' )->format( 'Y-m-d H:i:s' );
			Db::clear_error();
			$resolved = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.id, r.territory_id, r.group_id, r.participant_id, r.note, r.status, r.created_at, r.updated_at, r.resolved_at,
						t.number territory_number, t.locality territory_locality, t.territory_type
					 FROM %i r LEFT JOIN %i t ON t.id = r.territory_id
					 WHERE r.status <> 'open' AND r.resolved_at >= %s
					 ORDER BY r.resolved_at DESC, r.id DESC LIMIT %d",
					$table,
					$territories,
					$since,
					$room
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $resolved ) ) {
				throw new \RuntimeException( 'Territory requests could not be read.' );
			}
		}
		$out = array();
		foreach ( array_merge( $open, array_slice( $resolved, 0, $room ) ) as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territory requests could not be read.' );
			}
			$out[] = self::shape_request( $row );
		}
		return $out;
	}

	/**
	 * Active, non-departed publishers available for a territory servant to
	 * issue a personal territory card to.
	 *
	 * @return list<array{id:string,name:string,groupId:int}>
	 * @throws \RuntimeException When publishers cannot be read safely.
	 */
	public static function servant_publishers(): array {
		global $wpdb;
		self::require_congregation_manager();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.first_name, p.last_name, p.group_id
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name, p.first_name, p.id LIMIT 1001',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				current_datetime()->format( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Active publishers could not be read safely.' );
		}
		$out = array();
		foreach ( array_slice( $rows, 0, 1000 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'id'      => (string) $row['id'],
				'name'    => $name,
				'groupId' => (int) $row['group_id'],
			);
		}
		return $out;
	}

	/**
	 * Whether this congregation gives cards to publishers: true once any card has
	 * been given to one. Until then publishers see nothing new in their apps.
	 */
	public static function personal_territories_in_use(): bool {
		global $wpdb;
		try {
			Db::clear_error();
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE assignee_type = %s LIMIT 1', Tables::name( 'territory_assignments' ), 'publisher' ) );
			return ! Db::has_error() && is_string( $found ) && '' !== $found;
		} catch ( \Throwable ) {
			// It only decides what is offered, so GET /me never fails on it.
			return false;
		}
	}

	/**
	 * List open personal territory cards assigned directly to an active publisher.
	 *
	 * Returns strictly minimized metadata: assignment date, 120-day due date,
	 * overdue/due-soon flags, number, locality, and preview availability. Never
	 * returns raw geometry, private notes, exception reasons, or other holders.
	 *
	 * @param string $participant_id Authenticated participant ID.
	 * @return array{groupId:int,cards:list<array<string,mixed>>}
	 * @throws \RuntimeException When cards cannot be read safely.
	 */
	public static function participant_cards( string $participant_id ): array {
		global $wpdb;
		$participant = self::require_active_publisher_row( $participant_id );
		$today_dt    = current_datetime()->setTime( 0, 0 );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id assignment_id, a.territory_id, a.group_id, a.allocation_purpose, a.date_assigned,
					t.number, t.locality, t.territory_type, g.label group_label,
					CASE WHEN c.territory_id IS NULL THEN 0 ELSE 1 END card_present
				 FROM %i a
				 INNER JOIN %i t ON t.id = a.territory_id AND t.status = 'active' AND t.is_exception = 0
				 INNER JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 LEFT JOIN %i c ON c.territory_id = t.id
				 WHERE a.participant_id = %s AND a.assignee_type = 'publisher' AND a.date_completed IS NULL
				 ORDER BY a.date_assigned ASC, t.number ASC, a.id ASC LIMIT 100",
				Tables::name( 'territory_assignments' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'territory_map_cards' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Personal territory cards could not be read safely.' );
		}
		$cards = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$date_assigned = Input::date( $row['date_assigned'] ?? '', 'dateAssigned' );
			$dates         = self::personal_assignment_dates( (string) $date_assigned, $today_dt );
			$cards[]       = array(
				'assignmentId'      => (string) $row['assignment_id'],
				'territoryId'       => (string) $row['territory_id'],
				'groupId'           => (int) $row['group_id'],
				'number'            => (int) $row['number'],
				'locality'          => (string) ( $row['locality'] ?? '' ),
				'territoryType'     => self::stored_territory_type( $row ),
				'groupLabel'        => (string) ( $row['group_label'] ?? '' ),
				'allocationPurpose' => self::stored_allocation_purpose( $row ),
				'dateAssigned'      => $dates['dateAssigned'],
				'dueDate'           => $dates['dueDate'],
				'daysOut'           => $dates['daysOut'],
				'isDueSoon'         => $dates['isDueSoon'],
				'isOverdue'         => $dates['isOverdue'],
				'hasPreview'        => 1 === (int) ( $row['card_present'] ?? 0 ),
			);
		}
		return array(
			'groupId' => (int) $participant['group_id'],
			'cards'   => $cards,
		);
	}

	/**
	 * Fetch minimized detail (saved S-12 metadata + highlighted road names) for
	 * one open personal territory card owned by the authenticated publisher.
	 *
	 * @param string $participant_id Authenticated participant ID.
	 * @param string $territory_id   Territory identifier.
	 * @return array{card:array<string,mixed>,groupId:int}
	 * @throws Domain_Error When the publisher does not currently hold this card.
	 */
	public static function participant_card( string $participant_id, string $territory_id ): array {
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$ownership    = self::require_owned_personal_assignment( $participant_id, $territory_id );
		$detail       = Territory_Map_Cards::mobile_card_for_territory( $territory_id );
		$dates        = self::personal_assignment_dates( (string) $ownership['date_assigned'], current_datetime()->setTime( 0, 0 ) );
		return array(
			'groupId' => (int) $ownership['group_id'],
			'card'    => $detail + array(
				'contractVersion' => 1,
				'assignmentId'    => (string) $ownership['assignment_id'],
				'dateAssigned'    => $dates['dateAssigned'],
				'dueDate'         => $dates['dueDate'],
				'daysOut'         => $dates['daysOut'],
				'isDueSoon'       => $dates['isDueSoon'],
				'isOverdue'       => $dates['isOverdue'],
			),
		);
	}

	/**
	 * Fetch decrypted S-12 JPEG preview bytes for one open personal territory
	 * card owned by the authenticated publisher.
	 *
	 * @param string $participant_id Authenticated participant ID.
	 * @param string $territory_id   Territory identifier.
	 * @return array{preview:array{bytes:string,revision:string,byteSize:int,width:int,height:int,capturedAt:string},groupId:int}
	 * @throws Domain_Error When the publisher does not currently hold this card.
	 */
	public static function participant_card_preview( string $participant_id, string $territory_id ): array {
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$ownership    = self::require_owned_personal_assignment( $participant_id, $territory_id );
		$preview      = Territory_Map_Cards::mobile_card_preview_for_territory( $territory_id );
		return array(
			'groupId' => (int) $ownership['group_id'],
			'preview' => $preview,
		);
	}

	/**
	 * List the authenticated publisher's own open and recently resolved personal territory requests.
	 *
	 * @param string $participant_id Authenticated participant ID.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When requests cannot be read safely.
	 */
	public static function participant_requests( string $participant_id ): array {
		global $wpdb;
		self::require_active_publisher_row( $participant_id );
		$table       = Tables::name( 'territory_requests' );
		$territories = Tables::name( 'territories' );
		$since       = current_datetime()->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( '-' . self::SERVANT_RESOLVED_REQUEST_DAYS . ' days' )->format( 'Y-m-d H:i:s' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.territory_id, r.group_id, r.participant_id, r.note, r.status, r.created_at, r.updated_at, r.resolved_at,
					t.number territory_number, t.locality territory_locality, t.territory_type
				 FROM %i r
				 LEFT JOIN %i t ON t.id = r.territory_id
				 WHERE r.participant_id = %s AND (r.status = 'open' OR r.resolved_at >= %s)
				 ORDER BY CASE WHEN r.status = 'open' THEN 0 ELSE 1 END, r.created_at DESC, r.id DESC
				 LIMIT 50",
				$table,
				$territories,
				$participant_id,
				$since
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Personal territory requests could not be read safely.' );
		}
		return array_map( array( self::class, 'shape_request' ), $rows );
	}

	/**
	 * Submit a personal territory request for an active publisher.
	 *
	 * @param string              $participant_id Authenticated participant ID.
	 * @param string              $device_id      Verified device ID for audit logging.
	 * @param array<string,mixed> $input          Optional note.
	 * @return array<string,mixed> Created request projection.
	 * @throws Domain_Error When the publisher already has an open personal request or input is invalid.
	 */
	public static function participant_create_request( string $participant_id, string $device_id, array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'note' ), 'personal territory request' );
		$participant = self::require_active_publisher_row( $participant_id );
		$group_id    = (int) $participant['group_id'];
		$note_raw    = $input['note'] ?? null;
		$note        = null === $note_raw || '' === trim( (string) $note_raw )
			? null
			: Input::text( $note_raw, 500, 'note', false );
		$id          = Input::uuid();
		$now         = Input::now();
		$table       = Tables::name( 'territory_requests' );

		Db::transaction(
			static function () use ( $wpdb, $table, $id, $group_id, $participant_id, $device_id, $note, $now ): void {
				Db::clear_error();
				$existing = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i WHERE participant_id = %s AND status = 'open' LIMIT 1 FOR UPDATE",
						$table,
						$participant_id
					)
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Existing territory requests could not be checked safely.' );
				}
				if ( is_string( $existing ) && '' !== $existing ) {
					throw new Domain_Error( 'You already have an open territory request waiting for approval.', 409, 'request_exists' );
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'             => $id,
							'territory_id'   => null,
							'group_id'       => $group_id,
							'participant_id' => $participant_id,
							'requested_by'   => null,
							'note'           => $note,
							'status'         => 'open',
							'created_at'     => $now,
							'updated_at'     => $now,
							'resolved_at'    => null,
							'resolved_by'    => null,
						)
					)
				);
				Request_Notices::territory_request_sent( $id );
				Security::require_audit(
					'territory.publisher.request.create',
					'territory_request',
					$id,
					$group_id,
					'success',
					array(
						'deviceId'      => $device_id,
						'participantId' => $participant_id,
					)
				);
			}
		);

		return array(
			'id'                => $id,
			'territoryId'       => null,
			'territoryNumber'   => null,
			'territoryLocality' => null,
			'territoryType'     => null,
			'groupId'           => $group_id,
			'participantId'     => $participant_id,
			'status'            => 'open',
			'note'              => $note,
			'createdAt'         => $now,
			'updatedAt'         => $now,
			'resolvedAt'        => null,
		);
	}

	/**
	 * Mark an owned personal territory card returned by its assigned publisher.
	 *
	 * @param string              $participant_id Authenticated participant ID.
	 * @param string              $device_id      Verified device ID for audit logging.
	 * @param string              $territory_id   Territory identifier.
	 * @param array<string,mixed> $input          Optional dateCompleted (defaults to site today).
	 * @return array<string,mixed> Completed assignment summary.
	 * @throws Domain_Error When the publisher does not hold the card or dateCompleted is invalid.
	 */
	public static function participant_return_card( string $participant_id, string $device_id, string $territory_id, array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'dateCompleted' ), 'personal territory return' );
		self::require_active_publisher_row( $participant_id );
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$today        = current_datetime()->format( 'Y-m-d' );
		$completed    = null === ( $input['dateCompleted'] ?? null ) || '' === ( $input['dateCompleted'] ?? '' )
			? $today
			: (string) Input::date( $input['dateCompleted'], 'dateCompleted' );
		if ( $completed > $today ) {
			throw new Domain_Error( 'The return date cannot be in the future.', 422, 'invalid_completion_date' );
		}
		$table       = Tables::name( 'territory_assignments' );
		$territories = Tables::name( 'territories' );
		$result      = Db::transaction(
			static function () use ( $wpdb, $table, $territories, $participant_id, $device_id, $territory_id, $completed ): array {
				Db::clear_error();
				$locked = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT a.id, a.group_id, a.date_assigned, t.number territory_number, t.locality territory_locality
						 FROM %i a
						 INNER JOIN %i t ON t.id = a.territory_id
						 WHERE a.territory_id = %s AND a.participant_id = %s AND a.assignee_type = 'publisher' AND a.date_completed IS NULL
						 LIMIT 1 FOR UPDATE",
						$table,
						$territories,
						$territory_id,
						$participant_id
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The personal territory assignment could not be locked safely.' );
				}
				if ( ! is_array( $locked ) ) {
					throw new Domain_Error( 'Territory card not found.', 404, 'not_found' );
				}
				if ( $completed < (string) $locked['date_assigned'] ) {
					throw new Domain_Error( 'The return date cannot be before the card was given out.', 422, 'invalid_completion_date' );
				}
				$assignment_id = (string) $locked['id'];
				$group_id      = self::required_group_id( $locked, 'territory assignment' );
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'date_completed' => $completed,
							'updated_at'     => Input::now(),
						),
						array( 'id' => $assignment_id )
					)
				);
				Security::require_audit(
					'territory.publisher.return',
					'territory_assignment',
					$assignment_id,
					$group_id,
					'success',
					array(
						'deviceId'      => $device_id,
						'participantId' => $participant_id,
						'territoryId'   => $territory_id,
						'dateCompleted' => $completed,
					)
				);
				return array(
					'id'                => $assignment_id,
					'territoryId'       => $territory_id,
					'groupId'           => $group_id,
					'territoryNumber'   => (int) $locked['territory_number'],
					'territoryLocality' => (string) ( $locked['territory_locality'] ?? '' ),
					'dateAssigned'      => (string) $locked['date_assigned'],
					'dateCompleted'     => $completed,
				);
			}
		);
		return $result;
	}

	/**
	 * Bounded daily check for open personal territory assignments reaching 90
	 * days (due soon) or 120 days (overdue).
	 *
	 * Atomically stamps `reminder_90d_sent_at` / `reminder_120d_sent_at` so at
	 * most one 90-day reminder and one 120-day overdue reminder are recorded per
	 * assignment cycle. Records encrypted in-app inbox notices for the publisher
	 * and active Territory Servants (or, when nobody is ticked, the Coordinator
	 * and Service Overseer: Territory_Servants::reminder_recipient_participant_ids())
	 * and queues generic RFC 8291 Web Push wake-up notices (no names, territory
	 * numbers, or addresses in push). Sent only between 07:00 and 20:59 site
	 * time; a card that comes due outside those hours waits for the next pass
	 * inside them.
	 *
	 * Each card is claimed with its own conditional UPDATE, and up to
	 * REMINDER_GROUP_SIZE claimed cards are recorded together before the next
	 * cards are claimed. Called inside a transaction, the whole pass runs after
	 * the commit and 0 is returned.
	 *
	 * @param int $limit Maximum reminders to process in one hourly pass.
	 * @return int Number of reminders sent.
	 */
	public static function send_due_personal_reminders( int $limit = 50 ): int {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'update' ) ) {
			return 0;
		}
		// Each group of cards is recorded before the next is claimed. Inside a
		// transaction the notices would wait for the commit while every claim
		// was already made, so the whole pass waits for the commit instead.
		if ( Db::in_transaction() ) {
			Db::after_commit(
				static function () use ( $limit ): void {
					self::send_due_personal_reminders( $limit );
				}
			);
			return 0;
		}
		try {
			$now = current_datetime();
			// Told in the daytime only, like the assignment and report reminders.
			// A card that comes due at night stays unstamped, so the first
			// daytime pass sends it.
			if ( ! self::is_reminder_daytime( $now ) ) {
				return 0;
			}
			$today      = $now->format( 'Y-m-d' );
			$cutoff_90  = $now->modify( '-90 days' )->format( 'Y-m-d' );
			$cutoff_120 = $now->modify( '-120 days' )->format( 'Y-m-d' );
			$utc_now    = Input::now();

			$assignments_table  = Tables::name( 'territory_assignments' );
			$territories_table  = Tables::name( 'territories' );
			$participants_table = Tables::name( 'participants' );
			$groups_table       = Tables::name( 'groups' );

			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.id, a.participant_id, a.date_assigned, a.overseer_name,
						a.reminder_90d_sent_at, a.reminder_120d_sent_at,
						t.number territory_number, t.locality territory_locality
					 FROM %i a
					 INNER JOIN %i t ON t.id = a.territory_id AND t.status = 'active' AND t.is_exception = 0
					 INNER JOIN %i p ON p.id = a.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
					 WHERE a.assignee_type = 'publisher'
					   AND a.participant_id IS NOT NULL
					   AND a.date_completed IS NULL
					   AND (
					     (a.date_assigned <= %s AND a.reminder_120d_sent_at IS NULL)
					     OR (a.date_assigned <= %s AND a.date_assigned > %s AND a.reminder_90d_sent_at IS NULL)
					   )
					 ORDER BY a.date_assigned ASC, a.id ASC
					 LIMIT %d",
					$assignments_table,
					$territories_table,
					$participants_table,
					$today,
					$groups_table,
					$cutoff_120,
					$cutoff_90,
					$cutoff_120,
					$limit
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) || array() === $rows ) {
				return 0;
			}

			$servants   = Territory_Servants::reminder_recipient_participant_ids();
			$candidates = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$assignment_id  = (string) ( $row['id'] ?? '' );
				$participant_id = (string) ( $row['participant_id'] ?? '' );
				$date_assigned  = (string) ( $row['date_assigned'] ?? '' );
				if ( '' === $assignment_id || '' === $participant_id || '' === $date_assigned ) {
					continue;
				}
				$is_overdue                   = $date_assigned <= $cutoff_120;
				$due_dt                       = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_assigned, new \DateTimeZone( 'UTC' ) );
				$due_date                     = false !== $due_dt ? $due_dt->modify( '+120 days' )->format( 'Y-m-d' ) : $today;
				$candidates[ $assignment_id ] = array(
					'assignmentId'           => $assignment_id,
					'publisherParticipantId' => $participant_id,
					'publisherName'          => (string) ( $row['overseer_name'] ?? '' ),
					'territoryNumber'        => (int) ( $row['territory_number'] ?? 0 ),
					'locality'               => (string) ( $row['territory_locality'] ?? '' ),
					'dateAssigned'           => $date_assigned,
					'dueDate'                => $due_date,
					'isOverdue'              => $is_overdue,
				);
			}
			if ( array() === $candidates ) {
				return 0;
			}

			$sent = 0;
			foreach ( array_chunk( array_values( $candidates ), self::REMINDER_GROUP_SIZE ) as $group ) {
				$claimed = array();
				foreach ( $group as $item ) {
					if ( self::claim_assignment_stamp( $assignments_table, self::reminder_stamp_column( $item['isOverdue'] ), $item['assignmentId'], $utc_now ) ) {
						$claimed[] = $item;
					}
				}
				if ( array() === $claimed ) {
					continue;
				}
				// Never inside a transaction (see above), so this runs at once: the
				// group is recorded, or given back, before the next one is claimed.
				Db::after_commit(
					static function () use ( $assignments_table, $utc_now, $claimed, $servants, &$sent ): void {
						$recorded = array_fill_keys( Notifications::record_territory_reminders_batch( $claimed, $servants ), true );
						$failed   = array(
							'reminder_90d_sent_at'  => array(),
							'reminder_120d_sent_at' => array(),
						);
						foreach ( $claimed as $item ) {
							if ( isset( $recorded[ $item['assignmentId'] ] ) ) {
								++$sent;
							} else {
								$failed[ self::reminder_stamp_column( $item['isOverdue'] ) ][] = $item['assignmentId'];
							}
						}
						// Nothing was recorded for these: give back this run's claims so the next pass tries again.
						foreach ( $failed as $stamp_col => $failed_ids ) {
							self::release_assignment_stamps( $assignments_table, $stamp_col, $failed_ids, $utc_now );
						}
					}
				);
			}
			return $sent;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'territory_reminders', 'send_failed' );
			return 0;
		}
	}

	/**
	 * Whether the congregation's clock is inside the hours a reminder may be
	 * sent: 07:00 to 20:59, as for the assignment and report reminders.
	 *
	 * @param \DateTimeImmutable $now Current time in the site's time zone.
	 */
	private static function is_reminder_daytime( \DateTimeImmutable $now ): bool {
		$hour = (int) $now->format( 'G' );
		return $hour >= 7 && $hour <= 20;
	}

	/**
	 * Tell the Territory Servants about personal cards whose holder is no longer
	 * a current publisher: made inactive, past their last day, or removed.
	 *
	 * Nobody is reminded about such a card, so the servants are told once (or,
	 * when nobody is ticked, the Coordinator and Service Overseer). It runs from
	 * the hourly job, which covers every way a publisher can leave, including a
	 * last day that was entered ahead of time. A holder who becomes current
	 * again is re-armed, at any hour; the notice itself is sent only between
	 * 07:00 and 20:59 site time. Cards are claimed and recorded in groups, as
	 * for send_due_personal_reminders().
	 *
	 * @param int $limit Maximum cards to process in one pass.
	 * @return int Number of cards the servants were told about.
	 */
	public static function send_holder_left_notices( int $limit = 50 ): int {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) ) {
			return 0;
		}
		// As for the reminders: a group at a time, so never inside a transaction.
		if ( Db::in_transaction() ) {
			Db::after_commit(
				static function () use ( $limit ): void {
					self::send_holder_left_notices( $limit );
				}
			);
			return 0;
		}
		try {
			$now                = current_datetime();
			$today              = $now->format( 'Y-m-d' );
			$utc_now            = Input::now();
			$assignments_table  = Tables::name( 'territory_assignments' );
			$territories_table  = Tables::name( 'territories' );
			$participants_table = Tables::name( 'participants' );

			// Re-arming tells nobody anything, so it runs at any hour.
			Db::clear_error();
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i a INNER JOIN %i p ON p.id = a.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					 SET a.holder_left_notice_sent_at = NULL
					 WHERE a.holder_left_notice_sent_at IS NOT NULL AND a.date_completed IS NULL',
					$assignments_table,
					$participants_table,
					$today
				)
			);
			// The notice itself waits for the daytime, like the reminders. The
			// card stays unstamped until then, so the first daytime pass sends it.
			if ( ! self::is_reminder_daytime( $now ) ) {
				return 0;
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.id, a.participant_id, a.date_assigned, a.overseer_name,
						t.number territory_number, t.locality territory_locality
					 FROM %i a
					 INNER JOIN %i t ON t.id = a.territory_id
					 LEFT JOIN %i p ON p.id = a.participant_id
					 WHERE a.assignee_type = 'publisher'
					   AND a.participant_id IS NOT NULL
					   AND a.date_completed IS NULL
					   AND a.holder_left_notice_sent_at IS NULL
					   AND (p.id IS NULL OR p.active = 0 OR p.leave_date < %s)
					 ORDER BY a.date_assigned ASC, a.id ASC
					 LIMIT %d",
					$assignments_table,
					$territories_table,
					$participants_table,
					$today,
					$limit
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) || array() === $rows ) {
				return 0;
			}
			// Nobody to tell: the card stays unstamped, so whoever is ticked
			// Territory servant or given the role later is still told.
			$servants = Territory_Servants::reminder_recipient_participant_ids();
			if ( array() === $servants ) {
				return 0;
			}

			$candidates = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$assignment_id  = (string) ( $row['id'] ?? '' );
				$participant_id = (string) ( $row['participant_id'] ?? '' );
				if ( '' === $assignment_id || '' === $participant_id ) {
					continue;
				}
				$candidates[ $assignment_id ] = array(
					'assignmentId'           => $assignment_id,
					'publisherParticipantId' => $participant_id,
					'publisherName'          => (string) ( $row['overseer_name'] ?? '' ),
					'territoryNumber'        => (int) ( $row['territory_number'] ?? 0 ),
					'locality'               => (string) ( $row['territory_locality'] ?? '' ),
					'dateAssigned'           => (string) ( $row['date_assigned'] ?? '' ),
				);
			}
			if ( array() === $candidates ) {
				return 0;
			}

			$sent = 0;
			foreach ( array_chunk( array_values( $candidates ), self::REMINDER_GROUP_SIZE ) as $group ) {
				$claimed = array();
				foreach ( $group as $item ) {
					if ( self::claim_assignment_stamp( $assignments_table, 'holder_left_notice_sent_at', $item['assignmentId'], $utc_now ) ) {
						$claimed[] = $item;
					}
				}
				if ( array() === $claimed ) {
					continue;
				}
				// Never inside a transaction (see above), so this runs at once: the
				// group is recorded, or given back, before the next one is claimed.
				Db::after_commit(
					static function () use ( $assignments_table, $utc_now, $claimed, $servants, &$sent ): void {
						$recorded = array_fill_keys( Notifications::record_territory_holder_left_batch( $claimed, $servants ), true );
						$failed   = array();
						foreach ( $claimed as $item ) {
							if ( isset( $recorded[ $item['assignmentId'] ] ) ) {
								++$sent;
							} else {
								$failed[] = $item['assignmentId'];
							}
						}
						// Nothing was recorded for these: give back this run's claims so the next pass tries again.
						self::release_assignment_stamps( $assignments_table, 'holder_left_notice_sent_at', $failed, $utc_now );
					}
				);
			}
			return $sent;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'territory_reminders', 'holder_left_failed' );
			return 0;
		}
	}

	/**
	 * The stamp column of a 90-day (due soon) or 120-day (overdue) reminder.
	 *
	 * @param bool $is_overdue True for the 120-day overdue reminder.
	 */
	private static function reminder_stamp_column( bool $is_overdue ): string {
		return $is_overdue ? 'reminder_120d_sent_at' : 'reminder_90d_sent_at';
	}

	/**
	 * Claim one open card's reminder stamp with its own conditional UPDATE.
	 *
	 * Only one run can change the stamp from NULL, so this run owns the card
	 * only when its UPDATE changed exactly one row without a database error.
	 * The stamp is never read back to decide: two runs that start in the same
	 * second write the same value.
	 *
	 * @param string $assignments_table Territory assignments table name.
	 * @param string $stamp_col         Allowlisted timestamp column.
	 * @param string $assignment_id     Assignment ID.
	 * @param string $utc_now           UTC MySQL datetime written as the claim stamp.
	 * @return bool Whether this run claimed the card.
	 */
	private static function claim_assignment_stamp( string $assignments_table, string $stamp_col, string $assignment_id, string $utc_now ): bool {
		global $wpdb;
		if ( '' === $assignment_id ) {
			return false;
		}
		Db::clear_error();
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET %i = %s WHERE id = %s AND date_completed IS NULL AND %i IS NULL',
				$assignments_table,
				$stamp_col,
				$utc_now,
				$assignment_id,
				$stamp_col
			)
		);
		return ! Db::has_error() && 1 === (int) $updated;
	}

	/**
	 * Give back reminder stamps this run claimed when nothing was recorded for them.
	 *
	 * Only cards this run claimed (claim_assignment_stamp() returned true) are
	 * passed, so no other run owns them.
	 *
	 * @param string   $assignments_table Territory assignments table name.
	 * @param string   $stamp_col         Allowlisted timestamp column.
	 * @param string[] $ids               Assignment IDs whose stamps should be cleared.
	 * @param string   $utc_now           UTC MySQL datetime written by this run.
	 * @phpstan-param list<string> $ids
	 */
	private static function release_assignment_stamps( string $assignments_table, string $stamp_col, array $ids, string $utc_now ): void {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( $ids, static fn( string $id ): bool => '' !== $id ) ) );
		if ( array() === $ids ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args         = array_merge( array( $assignments_table, $stamp_col ), $ids, array( $stamp_col, $utc_now ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET %i = NULL WHERE id IN ($placeholders) AND %i = %s",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Verify an active, non-departed publisher row in an active group.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array<string,mixed> Publisher row.
	 * @throws Domain_Error When the publisher is not active.
	 * @throws \RuntimeException When the publisher record cannot be read safely.
	 */
	private static function require_active_publisher_row( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.id, p.first_name, p.last_name, p.group_id
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id,
				current_datetime()->format( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher record could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Your publisher record is no longer active.', 403, 'publisher_inactive' );
		}
		return $row;
	}

	/**
	 * Verify the authenticated active publisher holds an open personal assignment for $territory_id.
	 *
	 * @param string $participant_id Authenticated participant ID.
	 * @param string $territory_id   Territory identifier.
	 * @return array<string,mixed> Open assignment ownership row.
	 * @throws Domain_Error When not owned or territory is inactive/exception.
	 * @throws \RuntimeException When ownership cannot be verified safely.
	 */
	private static function require_owned_personal_assignment( string $participant_id, string $territory_id ): array {
		global $wpdb;
		self::require_active_publisher_row( $participant_id );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT a.id assignment_id, a.group_id, a.date_assigned
				 FROM %i a
				 INNER JOIN %i t ON t.id = a.territory_id AND t.status = 'active' AND t.is_exception = 0
				 WHERE a.territory_id = %s AND a.participant_id = %s AND a.assignee_type = 'publisher' AND a.date_completed IS NULL
				 LIMIT 1",
				Tables::name( 'territory_assignments' ),
				Tables::name( 'territories' ),
				$territory_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Personal territory ownership could not be verified safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Territory card not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Compute 120-day due date and 90/120-day status flags for an open personal assignment.
	 *
	 * @param string             $date_assigned YYYY-MM-DD assignment date.
	 * @param \DateTimeImmutable $today_dt      Site midnight today.
	 * @return array{dateAssigned:string,dueDate:string,daysOut:int,isDueSoon:bool,isOverdue:bool}
	 */
	private static function personal_assignment_dates( string $date_assigned, \DateTimeImmutable $today_dt ): array {
		$assigned_dt = new \DateTimeImmutable( $date_assigned, $today_dt->getTimezone() );
		$due_date    = $assigned_dt->modify( '+120 days' )->format( 'Y-m-d' );
		$days        = max( 0, (int) $assigned_dt->diff( $today_dt )->format( '%r%a' ) );
		return array(
			'dateAssigned' => $date_assigned,
			'dueDate'      => $due_date,
			'daysOut'      => $days,
			'isDueSoon'    => $days >= 90 && $days < 120,
			'isOverdue'    => $days >= 120,
		);
	}

	/**
	 * The service year a date falls in, by the congregation's territory start month.
	 *
	 * The same rule as overview_clock() and the S-13.
	 *
	 * @param string $date Validated YYYY-MM-DD date.
	 */
	public static function service_year_for_date( string $date ): string {
		$start_month = (int) Congregation_Profile::values()['territoryServiceYearStartMonth'];
		$year        = (int) substr( $date, 0, 4 );
		if ( $start_month > 1 && (int) substr( $date, 5, 2 ) >= $start_month ) {
			++$year;
		}
		return (string) $year;
	}

	/**
	 * Validate who gets a card and when, from the territory servant tools.
	 *
	 * @param array<string,mixed> $input assigneeType, circuitOverseerName and dateAssigned.
	 * @return array<string,string> create_assignment() values without the card.
	 * @throws Domain_Error When the assignee or date is refused.
	 */
	private static function servant_assignment_values( array $input ): array {
		$type = Input::enum( $input['assigneeType'] ?? '', self::ASSIGNEE_TYPES, 'assigneeType' );
		if ( ! in_array( $type, self::SERVANT_ASSIGNEE_TYPES, true ) ) {
			throw new Domain_Error( 'Giving a card to a named overseer is done in WordPress.', 422, 'overseer_in_wordpress' );
		}
		$name           = $input['circuitOverseerName'] ?? null;
		$participant_id = $input['participantId'] ?? null;
		if ( 'group' === $type && ( ( null !== $name && '' !== $name ) || ( null !== $participant_id && '' !== $participant_id ) ) ) {
			throw new Domain_Error( 'A card given to a group has no circuit overseer name or publisher.', 400, 'assignee_fields_conflict' );
		}
		if ( 'circuit_overseer' === $type && null !== $participant_id && '' !== $participant_id ) {
			throw new Domain_Error( 'A card given to a circuit overseer has no publisher.', 400, 'assignee_fields_conflict' );
		}
		if ( 'publisher' === $type && null !== $name && '' !== $name ) {
			throw new Domain_Error( 'A card given to a publisher has no circuit overseer name.', 400, 'assignee_fields_conflict' );
		}
		$today = current_datetime()->format( 'Y-m-d' );
		$date  = null === ( $input['dateAssigned'] ?? null ) || '' === ( $input['dateAssigned'] ?? '' )
			? $today
			: (string) Input::date( $input['dateAssigned'], 'dateAssigned' );
		if ( $date > $today ) {
			throw new Domain_Error( 'The date given out cannot be in the future.', 422, 'invalid_assignment_date' );
		}
		$service_year = self::service_year_for_date( $date );
		// Assignments are kept for service years 2000 to 2099 (self::service_year()).
		if ( 1 !== preg_match( '/^20\d{2}$/', $service_year ) ) {
			throw new Domain_Error( 'The date given out is too far in the past.', 422, 'invalid_assignment_date' );
		}
		$values = array(
			'assigneeType' => $type,
			'serviceYear'  => $service_year,
			'dateAssigned' => $date,
		);
		if ( 'circuit_overseer' === $type ) {
			$values['circuitOverseerName'] = Input::text( $name ?? '', 190, 'circuitOverseerName', true );
		} elseif ( 'publisher' === $type ) {
			$values['participantId'] = Input::id( $participant_id ?? '', 'participantId' );
		}
		return $values;
	}

	/**
	 * Require territory management, or a verified territory servant device.
	 *
	 * @throws Domain_Error When access is denied.
	 */
	private static function require_manager(): void {
		if ( null === self::$device_servant ) {
			Security::require_cap( 'clm_manage_territories' );
		}
	}

	/**
	 * Require territory management in one group, or a verified territory servant device.
	 *
	 * A servant coordinates every group, so a device passes for any group;
	 * writes still lock the group and require it to be active.
	 *
	 * @param int $group_id Group identifier.
	 * @throws Domain_Error When access is denied.
	 */
	private static function require_manager_group( int $group_id ): void {
		if ( null === self::$device_servant ) {
			Security::require_group( $group_id, 'clm_manage_territories' );
			return;
		}
		if ( $group_id <= 0 ) {
			throw new Domain_Error( 'You are not allowed to access this group.', 403, 'group_forbidden' );
		}
	}

	/**
	 * Require territory management for a card's owner scope, or a verified territory servant device.
	 *
	 * @param int|null $group_id Owner group, or null for congregation-wide.
	 * @throws Domain_Error When access is denied.
	 */
	private static function require_manager_scope( ?int $group_id ): void {
		if ( null === self::$device_servant ) {
			Security::require_scope( $group_id, 'clm_manage_territories' );
		}
	}

	/**
	 * Require territory management in every active group, or a verified territory servant device.
	 *
	 * @throws Domain_Error When access is denied.
	 */
	private static function require_congregation_manager(): void {
		if ( null === self::$device_servant ) {
			Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		}
	}

	/**
	 * Lock an active group before an assignment write, with the caller's authority.
	 *
	 * @param int $group_id Group identifier.
	 * @throws Domain_Error When the group is inactive or the caller is not allowed.
	 */
	private static function lock_manager_group_for_write( int $group_id ): void {
		if ( null === self::$device_servant ) {
			Security::lock_active_group_for_write( $group_id, 'clm_manage_territories' );
			return;
		}
		Security::lock_active_group( $group_id );
	}

	/**
	 * Audit metadata naming the servant device, when one is acting.
	 *
	 * @return array<string,string>
	 */
	private static function device_audit_metadata(): array {
		return null === self::$device_servant ? array() : array( 'deviceId' => self::$device_servant );
	}

	/**
	 * Build territory coverage and attention metrics.
	 *
	 * @param bool $include_recently_completed Include the dashboard-only recent completion projection.
	 * @return array<string,mixed> Coverage overview.
	 */
	public static function overview( bool $include_recently_completed = false ): array {
		Security::require_cap( 'clm_manage_territories' );
		$territories       = self::list();
		$clock             = self::overview_clock();
		$now               = $clock['now'];
		$today             = $clock['today'];
		$day               = $now->setTime( 0, 0 );
		$groups            = Security::current_user_groups();
		$assignment_state  = self::overview_assignment_state( $groups, $clock['serviceYear'] );
		$statuses          = array();
		$covered           = array();
		$coverage_eligible = 0;
		foreach ( $territories as $territory ) {
			if ( 'active' !== $territory['status'] || $territory['isException'] ) {
				continue;
			}
			$tracks_coverage = 'service_group' === $territory['allocationType'] && 'field_service' === $territory['allocationPurpose'];
			if ( $tracks_coverage ) {
				++$coverage_eligible;
			}
			$state          = $assignment_state[ $territory['id'] ] ?? self::empty_overview_assignment_state();
			$last_completed = $state['lastCompleted'];
			$last_assigned  = $state['lastAssigned'];
			$days_completed = null !== $last_completed ? (int) ( new \DateTimeImmutable( $last_completed, $now->getTimezone() ) )->diff( $day )->format( '%r%a' ) : null;
			$days_assigned  = null !== $last_assigned ? (int) ( new \DateTimeImmutable( $last_assigned, $now->getTimezone() ) )->diff( $day )->format( '%r%a' ) : null;
			$current        = $state['isCurrentlyAssigned'];
			$status         = $tracks_coverage
				? ( $current ? 'in-progress' : ( null === $last_completed ? 'never-worked' : ( ( $days_completed ?? 0 ) > 120 ? 'overdue' : ( ( $days_completed ?? 0 ) > 90 ? 'due-soon' : 'ok' ) ) ) )
				: 'not-tracked';
			if ( $tracks_coverage && $state['coveredThisServiceYear'] ) {
				$covered[ $territory['id'] ] = true;
			}
			$statuses[] = array(
				'territory'           => $territory,
				'coverageEligible'    => $tracks_coverage,
				'lastCompleted'       => $last_completed,
				'lastAssigned'        => $last_assigned,
				'lastOverseer'        => $state['lastOverseer'],
				'daysSinceCompleted'  => $days_completed,
				'daysSinceAssigned'   => $days_assigned,
				'totalTimesWorked'    => $state['totalTimesWorked'],
				'isCurrentlyAssigned' => $current,
				'status'              => $status,
			);
		}
		$overview = array(
			'serviceYear' => $clock['serviceYear'],
			'today'       => $today,
			'stats'       => array(
				'active'                 => count( $statuses ),
				'coverageEligible'       => $coverage_eligible,
				'unassigned'             => count(
					array_filter(
						$territories,
						static fn( array $t ): bool => 'unassigned' === $t['allocationType'] && 'active' === $t['status'] && ! $t['isException']
					)
				),
				'exceptions'             => count( array_filter( $territories, static fn( array $t ): bool => $t['isException'] ) ),
				'inProgress'             => count( array_filter( $statuses, static fn( array $s ): bool => $s['isCurrentlyAssigned'] ) ),
				'needsAttention'         => count( array_filter( $statuses, static fn( array $s ): bool => in_array( $s['status'], array( 'overdue', 'never-worked' ), true ) ) ),
				'dueSoon'                => count( array_filter( $statuses, static fn( array $s ): bool => 'due-soon' === $s['status'] ) ),
				'coveredThisServiceYear' => count( $covered ),
				'coveragePercent'        => $coverage_eligible ? (int) round( count( $covered ) * 100 / $coverage_eligible ) : 0,
			),
			'territories' => $statuses,
		);
		if ( $include_recently_completed ) {
			$overview['recentlyCompleted'] = self::overview_recent_completions( $groups );
		}
		return $overview;
	}

	/**
	 * List the congregation-wide boundary polygon.
	 *
	 * The boundary describes the whole congregation territory and is therefore
	 * authorized by capability plus explicit access to every active app group,
	 * rather than by ownership through one service-group row.
	 *
	 * @return list<array<string,mixed>> Boundary projections.
	 * @throws \RuntimeException When the singleton boundary cannot be read or its invariant is broken.
	 */
	public static function boundaries(): array {
		global $wpdb;
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		$table = Tables::name( 'congregation_boundaries' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE scope_key = %s ORDER BY name LIMIT 2', $table, self::BOUNDARY_SCOPE ),
			ARRAY_A
		) ?? array();
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The congregation boundary could not be read.' );
		}
		if ( count( $rows ) > 1 ) {
			throw new \RuntimeException( 'More than one congregation boundary is stored.' );
		}
		return array_map( array( self::class, 'shape_boundary' ), $rows );
	}

	/**
	 * Only the Coordinator and Service Overseer change the congregation boundary.
	 *
	 * A Territory Servant passes MANAGE_TERRITORIES through a supplementary
	 * assignment to coordinate cards; the boundary needs the stored capability.
	 *
	 * @throws Domain_Error When the account only holds the servant duty.
	 */
	private static function require_boundary_editor(): void {
		if ( ! current_user_can( Capabilities::MANAGE_TERRITORIES ) ) {
			throw new Domain_Error( 'Only the Coordinator or Service Overseer can change the congregation boundary.', 403, 'forbidden' );
		}
	}

	/**
	 * Create a congregation boundary.
	 *
	 * @param array<string,mixed> $input Boundary values.
	 * @return array<string,mixed> Created boundary.
	 */
	public static function create_boundary( array $input ): array {
		global $wpdb;
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		self::require_boundary_editor();
		$id       = Input::uuid();
		$geometry = array( 'coordinates' => json_decode( self::polygon( $input['coordinates'] ?? array(), 'coordinates' ), true ) );
		$now      = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $id, $input, $geometry, $now ): void {
				$table = Tables::name( 'congregation_boundaries' );
				Db::clear_error();
				$existing = $wpdb->get_var(
					$wpdb->prepare( 'SELECT id FROM %i WHERE scope_key = %s LIMIT 1 FOR UPDATE', $table, self::BOUNDARY_SCOPE )
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The congregation boundary could not be locked.' );
				}
				if ( null !== $existing ) {
					throw new Domain_Error( 'A congregation boundary already exists. Edit the existing boundary instead.', 409, 'boundary_exists' );
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'                 => $id,
							'group_id'           => null,
							'scope_key'          => self::BOUNDARY_SCOPE,
							'name'               => Input::text( $input['name'] ?? '', 160, 'name', true ),
							'geometry_encrypted' => Security::encrypt_json( $geometry, 'territory.geometry', $id, null ),
							'coordinates'        => null,
							'created_at'         => $now,
							'updated_at'         => $now,
						)
					)
				);
				Security::require_audit( 'territory.boundary.create', 'congregation_boundary', $id, null );
			}
		);
		return self::boundary( $id );
	}

	/**
	 * Update a congregation boundary.
	 *
	 * @param string              $id    Boundary identifier.
	 * @param array<string,mixed> $input Changed values.
	 * @return array<string,mixed> Updated boundary.
	 */
	public static function update_boundary( string $id, array $input ): array {
		global $wpdb;
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		self::require_boundary_editor();
		$id = Input::id( $id );
		self::boundary_row( $id );
		Db::transaction(
			static function () use ( $wpdb, $id, $input ): void {
				$table  = Tables::name( 'congregation_boundaries' );
				$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s AND scope_key = %s FOR UPDATE', $table, $id, self::BOUNDARY_SCOPE ), ARRAY_A );
				if ( ! $locked ) {
					throw new Domain_Error( 'Congregation boundary not found.', 404, 'not_found' );
				}
				$data = self::boundary_update_values( $locked, $input, $id );
				Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
				Security::require_audit( 'territory.boundary.update', 'congregation_boundary', $id, null );
			}
		);
		return self::boundary( $id );
	}

	/**
	 * Return one congregation boundary.
	 *
	 * @param string $id Boundary identifier.
	 * @return array<string,mixed> Boundary projection.
	 */
	public static function boundary( string $id ): array {
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		$row = self::boundary_row( $id );
		return self::shape_boundary( $row );
	}

	/**
	 * Delete a congregation boundary after sensitive confirmation.
	 *
	 * @param string $id Boundary identifier.
	 */
	public static function delete_boundary( string $id ): void {
		global $wpdb;
		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		self::require_boundary_editor();
		$id = Input::id( $id );
		self::boundary_row( $id );
		Security::require_browser_session();
		Db::transaction(
			static function () use ( $wpdb, $id ): void {
				$table  = Tables::name( 'congregation_boundaries' );
				$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s AND scope_key = %s FOR UPDATE', $table, $id, self::BOUNDARY_SCOPE ), ARRAY_A );
				if ( ! $locked ) {
					throw new Domain_Error( 'Congregation boundary not found.', 404, 'not_found' );
				}
				Db::assert_write( $wpdb->delete( $table, array( 'id' => $id ), array( '%s' ) ) );
			}
		);
		Security::audit( 'territory.boundary.delete', 'congregation_boundary', $id, null );
	}

	/**
	 * Refuse to return a silently truncated operational data set.
	 *
	 * @param list<array<string,mixed>> $rows  Rows fetched with one overflow sentinel.
	 * @param string                    $label Human-readable list label.
	 * @throws Domain_Error When the supported list size is exceeded.
	 */
	private static function assert_list_within_limit( array $rows, string $label ): void {
		if ( count( $rows ) > self::LIST_LIMIT ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $label . ' exceeds the 5,000-record safety limit. Narrow the request or archive older records.', 409, 'list_limit_exceeded' );
		}
	}

	/**
	 * Build assignment-history filters without weakening explicit API filters.
	 *
	 * The unfiltered operational view is intentionally limited to the current
	 * service year plus any older assignment that still needs completion.
	 *
	 * @param string|null $service_year Optional explicit service-year filter.
	 * @param string|null $territory_id Optional explicit territory filter.
	 * @return array{where:list<string>,args:list<string>}
	 */
	private static function assignment_filters( ?string $service_year, ?string $territory_id ): array {
		$where = array();
		$args  = array();
		if ( null === $service_year && null === $territory_id ) {
			$where[] = '(a.service_year = %s OR a.date_completed IS NULL)';
			$args[]  = self::overview_clock()['serviceYear'];
			return array(
				'where' => $where,
				'args'  => $args,
			);
		}
		if ( null !== $service_year ) {
			$where[] = 'a.service_year = %s';
			$args[]  = self::service_year( $service_year );
		}
		if ( null !== $territory_id ) {
			$where[] = 'a.territory_id = %s';
			$args[]  = Input::id( $territory_id, 'territoryId' );
		}
		return array(
			'where' => $where,
			'args'  => $args,
		);
	}

	/**
	 * Return site-local date context for coverage and assignment defaults.
	 *
	 * @return array{now:\DateTimeImmutable,today:string,serviceYear:string} Site-local context.
	 */
	private static function overview_clock(): array {
		$now         = current_datetime();
		$profile     = Congregation_Profile::values();
		$start_month = (int) $profile['territoryServiceYearStartMonth'];
		$year        = (int) $now->format( 'Y' );
		if ( $start_month > 1 && (int) $now->format( 'n' ) >= $start_month ) {
			++$year;
		}
		return array(
			'now'         => $now,
			'today'       => $now->format( 'Y-m-d' ),
			'serviceYear' => (string) $year,
		);
	}

	/**
	 * Build safe boundary update values, migrating legacy cleartext on write.
	 *
	 * @param array<string,mixed> $current   Locked existing boundary row.
	 * @param array<string,mixed> $input     Changed boundary values.
	 * @param string              $id        Boundary identifier.
	 * @return array<string,mixed> Database update values.
	 */
	private static function boundary_update_values( array $current, array $input, string $id ): array {
		// Verify the canonical envelope before discarding any retained cleartext
		// recovery copy. boundary_geometry() also recognizes a legacy group-bound
		// envelope that an in-flight pre-upgrade request may have written after the
		// schema migration committed. Every update re-encrypts the verified geometry
		// with global AAD before clearing that legacy group identifier.
		$geometry = self::boundary_geometry( $current );
		$data     = array(
			'group_id'           => null,
			'scope_key'          => self::BOUNDARY_SCOPE,
			'geometry_encrypted' => '',
			'coordinates'        => null,
			'updated_at'         => Input::now(),
		);
		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = Input::text( $input['name'], 160, 'name', true );
		}
		if ( array_key_exists( 'coordinates', $input ) ) {
			$existing_coordinates    = is_array( $geometry['coordinates'] ?? null ) ? $geometry['coordinates'] : array();
			$geometry['coordinates'] = json_decode( self::polygon( $input['coordinates'], 'coordinates', $existing_coordinates ), true );
		}
		$data['geometry_encrypted'] = Security::encrypt_json( $geometry, 'territory.geometry', $id, null );
		return $data;
	}

	/**
	 * Read bounded assignment aggregates and latest-row state for the overview.
	 *
	 * Historical rows are aggregated by SQL and never materialized in PHP. The
	 * second query returns at most one latest assignment per eligible territory.
	 *
	 * @param array<int> $groups       Authorized group identifiers.
	 * @param string     $service_year Current service year.
	 * @return array<string,array{lastCompleted:?string,lastAssigned:?string,lastOverseer:?string,totalTimesWorked:int,isCurrentlyAssigned:bool,coveredThisServiceYear:bool}>
	 * @throws \RuntimeException When aggregate or latest-row state cannot be read.
	 */
	private static function overview_assignment_state( array $groups, string $service_year ): array {
		global $wpdb;
		if ( ! $groups ) {
			return array();
		}
		$a  = Tables::name( 'territory_assignments' );
		$t  = Tables::name( 'territories' );
		$u  = $wpdb->users;
		$in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; identifiers use %i, $in contains generated %d tokens, and all values remain prepare arguments.
		$aggregate_sql = "SELECT a.territory_id, COUNT(CASE WHEN a.allocation_purpose = 'field_service' THEN a.date_completed END) total_times_worked, MAX(CASE WHEN a.allocation_purpose = 'field_service' THEN a.date_completed END) last_completed, MAX(CASE WHEN a.date_completed IS NULL THEN 1 ELSE 0 END) is_currently_assigned, MAX(CASE WHEN a.allocation_purpose = 'field_service' AND a.service_year = %s AND a.date_completed IS NOT NULL THEN 1 ELSE 0 END) covered_this_service_year FROM %i a INNER JOIN %i t ON t.id = a.territory_id WHERE a.group_id IN ({$in}) AND t.status = 'active' AND t.is_exception = 0 GROUP BY a.territory_id ORDER BY a.territory_id LIMIT 5001";
		Db::clear_error();
		$aggregate_rows = $wpdb->get_results(
			$wpdb->prepare( $aggregate_sql, $service_year, $a, $t, ...$groups ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $aggregate_rows ) ) {
			throw new \RuntimeException( 'Territory coverage aggregates could not be read.' );
		}
		self::assert_list_within_limit( $aggregate_rows, 'Territory coverage aggregate' );

		// The newest assignment per territory is one backward read of territory_dates, which InnoDB
		// extends with the primary key. territory_id leads the ORDER BY because MySQL 8.0 otherwise
		// sorts each territory's history.
		$latest_sql = "SELECT a.territory_id, a.date_assigned, COALESCE(u.display_name,a.overseer_name) overseer_name FROM %i t INNER JOIN %i a ON a.id = (SELECT latest.id FROM %i latest WHERE latest.territory_id = t.id ORDER BY latest.territory_id DESC, latest.date_assigned DESC, latest.id DESC LIMIT 1) LEFT JOIN %i u ON u.ID = a.overseer_user_id WHERE a.group_id IN ({$in}) AND t.status = 'active' AND t.is_exception = 0 ORDER BY a.territory_id LIMIT 5001";
		Db::clear_error();
		$latest_rows = $wpdb->get_results(
			$wpdb->prepare( $latest_sql, $t, $a, $a, $u, ...$groups ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $latest_rows ) ) {
			throw new \RuntimeException( 'Latest territory assignment state could not be read.' );
		}
		self::assert_list_within_limit( $latest_rows, 'Latest territory assignment state' );

		$state = array();
		foreach ( $aggregate_rows as $row ) {
			$id = (string) ( $row['territory_id'] ?? '' );
			if ( '' === $id ) {
				throw new \RuntimeException( 'Territory coverage state is invalid.' );
			}
			$item                           = self::empty_overview_assignment_state();
			$item['lastCompleted']          = null === ( $row['last_completed'] ?? null ) ? null : (string) $row['last_completed'];
			$item['totalTimesWorked']       = max( 0, (int) ( $row['total_times_worked'] ?? 0 ) );
			$item['isCurrentlyAssigned']    = ! empty( $row['is_currently_assigned'] );
			$item['coveredThisServiceYear'] = ! empty( $row['covered_this_service_year'] );
			$state[ $id ]                   = $item;
		}
		foreach ( $latest_rows as $row ) {
			$id = (string) ( $row['territory_id'] ?? '' );
			if ( '' === $id || empty( $row['date_assigned'] ) ) {
				throw new \RuntimeException( 'Latest territory assignment state is invalid.' );
			}
			$item                 = $state[ $id ] ?? self::empty_overview_assignment_state();
			$item['lastAssigned'] = (string) $row['date_assigned'];
			$item['lastOverseer'] = (string) ( $row['overseer_name'] ?? '' );
			$state[ $id ]         = $item;
		}
		return $state;
	}

	/**
	 * Return a small, service-year-independent list of the latest completions.
	 *
	 * The management history defaults to the current service year plus older open
	 * work. A dashboard must not lose a recent completion merely because the
	 * configured service year rolled over, so this projection is independently
	 * bounded and ordered by the actual completion date.
	 *
	 * @param array<int> $groups Authorized group identifiers.
	 * @return list<array<string,mixed>> Recent assignment projections.
	 * @throws \RuntimeException When recent assignment history cannot be read.
	 */
	private static function overview_recent_completions( array $groups ): array {
		global $wpdb;
		if ( ! $groups ) {
			return array();
		}
		$a  = Tables::name( 'territory_assignments' );
		$t  = Tables::name( 'territories' );
		$u  = $wpdb->users;
		$in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; identifiers use %i, $in contains generated %d tokens, and all values remain prepare arguments.
		$sql = "SELECT a.*, t.number territory_number, t.locality territory_locality, t.territory_type, COALESCE(u.display_name,a.overseer_name) overseer_name FROM %i a INNER JOIN %i t ON t.id = a.territory_id LEFT JOIN %i u ON u.ID = a.overseer_user_id WHERE a.group_id IN ({$in}) AND t.status = 'active' AND t.is_exception = 0 AND a.date_completed IS NOT NULL ORDER BY a.date_completed DESC, a.date_assigned DESC, a.id DESC LIMIT 6";
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $a, $t, $u, ...$groups ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Recent territory completions could not be read.' );
		}
		return array_map( array( self::class, 'shape_assignment' ), $rows );
	}

	/**
	 * Return an empty overview assignment-state projection.
	 *
	 * @return array{lastCompleted:?string,lastAssigned:?string,lastOverseer:?string,totalTimesWorked:int,isCurrentlyAssigned:bool,coveredThisServiceYear:bool}
	 */
	private static function empty_overview_assignment_state(): array {
		return array(
			'lastCompleted'          => null,
			'lastAssigned'           => null,
			'lastOverseer'           => null,
			'totalTimesWorked'       => 0,
			'isCurrentlyAssigned'    => false,
			'coveredThisServiceYear' => false,
		);
	}

	/**
	 * Lock a territory before its assignment to match assignment-creation lock order.
	 *
	 * @param string $territory_id  Territory identifier.
	 * @param string $assignment_id Assignment identifier.
	 * @return array{0:array<string,mixed>,1:array<string,mixed>} Territory and assignment rows.
	 * @throws Domain_Error When either row is missing or the assignment moved.
	 */
	private static function locked_assignment_context( string $territory_id, string $assignment_id ): array {
		global $wpdb;
		$territories = Tables::name( 'territories' );
		$assignments = Tables::name( 'territory_assignments' );
		$territory   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, group_id, allocation_type, allocation_group_id, allocation_purpose, status, is_exception FROM %i WHERE id = %s FOR UPDATE', $territories, $territory_id ),
			ARRAY_A
		);
		if ( ! $territory ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		}
		$assignment = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $assignments, $assignment_id ),
			ARRAY_A
		);
		if ( ! $assignment ) {
			throw new Domain_Error( 'Territory assignment not found.', 404, 'not_found' );
		}
		if ( $territory_id !== (string) $assignment['territory_id'] ) {
			throw new Domain_Error( 'Territory assignment changed while it was being updated.', 409, 'stale_assignment' );
		}
		return array( $territory, $assignment );
	}

	/**
	 * Resolve the requested assignee type with group allocation as the default.
	 *
	 * Identity fields infer their corresponding type when assigneeType is
	 * omitted. Conflicting identity fields, or identity fields incompatible
	 * with an explicit type, are rejected instead of being silently discarded.
	 *
	 * @param array<string,mixed> $input        Assignment values.
	 * @param string              $default_type Type to preserve when no assignee field is supplied.
	 * @return string One of the supported assignee types.
	 * @throws Domain_Error When the type or identity fields conflict.
	 */
	private static function assignee_type( array $input, string $default_type = 'group' ): string {
		$has_overseer    = array_key_exists( 'overseerUserId', $input );
		$has_circuit     = array_key_exists( 'circuitOverseerName', $input );
		$has_participant = array_key_exists( 'participantId', $input );
		$identity_count  = ( $has_overseer ? 1 : 0 ) + ( $has_circuit ? 1 : 0 ) + ( $has_participant ? 1 : 0 );
		if ( $identity_count > 1 ) {
			throw new Domain_Error( 'Choose only one assignee identity (overseer, circuit overseer, or publisher).', 400, 'assignee_fields_conflict' );
		}
		if ( array_key_exists( 'assigneeType', $input ) ) {
			$type = Input::enum( $input['assigneeType'], self::ASSIGNEE_TYPES, 'assigneeType' );
			if (
				( $has_overseer && 'overseer' !== $type )
				|| ( $has_circuit && 'circuit_overseer' !== $type )
				|| ( $has_participant && 'publisher' !== $type )
			) {
				throw new Domain_Error( 'The assignee identity field does not match assigneeType.', 400, 'assignee_fields_conflict' );
			}
			return $type;
		}
		if ( $has_overseer ) {
			return 'overseer';
		}
		if ( $has_circuit ) {
			return 'circuit_overseer';
		}
		if ( $has_participant ) {
			return 'publisher';
		}
		return Input::enum( $default_type, self::ASSIGNEE_TYPES, 'defaultAssigneeType' );
	}

	/**
	 * Validate an assignee and return its persisted identity snapshot.
	 *
	 * Platform overseers must hold the territory-overseer capability and an
	 * unrevoked scope on the territory's group. Active publishers are linked by
	 * participant_id and snapshot their display name. Group assignments snapshot
	 * the active group label, and circuit overseers are recorded by name only.
	 *
	 * @param string      $type           Assignee type.
	 * @param int|null    $user_id        Overseer user for overseer assignments.
	 * @param string      $co_name        Circuit overseer name for circuit assignments.
	 * @param int         $group_id       Territory group identifier.
	 * @param string|null $participant_id Active publisher ID for publisher assignments.
	 * @return array{user_id:?int,participant_id:?string,name:string} Persisted assignee identity.
	 * @throws Domain_Error When the assignee is not eligible.
	 * @throws \RuntimeException When the active group label cannot be read.
	 */
	private static function resolve_assignee( string $type, ?int $user_id, string $co_name, int $group_id, ?string $participant_id = null ): array {
		global $wpdb;
		if ( 'overseer' === $type ) {
			$user = get_user_by( 'id', (int) $user_id );
			if ( ! $user instanceof \WP_User || ! Capabilities::is_territory_overseer( $user ) ) {
				throw new Domain_Error( 'The selected user is not a territory overseer.', 409, 'overseer_not_eligible' );
			}
			$scope_table = Tables::name( 'overseer_groups' );
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE user_id = %d AND group_id = %d AND revoked_at IS NULL', $scope_table, $user_id, $group_id ) ) ) {
				throw new Domain_Error( 'The selected overseer is not assigned to this group.', 409, 'overseer_group_mismatch' );
			}
			return array(
				'user_id'        => (int) $user_id,
				'participant_id' => null,
				'name'           => $user->display_name,
			);
		}
		if ( 'circuit_overseer' === $type ) {
			return array(
				'user_id'        => null,
				'participant_id' => null,
				'name'           => $co_name,
			);
		}
		if ( 'publisher' === $type ) {
			if ( null === $participant_id || '' === $participant_id ) {
				throw new Domain_Error( 'Select an active publisher for this assignment.', 422, 'publisher_required' );
			}
			Db::clear_error();
			$publisher = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT p.id, p.first_name, p.last_name
					 FROM %i p
					 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
					 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					 LIMIT 1',
					Tables::name( 'participants' ),
					Tables::name( 'groups' ),
					$participant_id,
					current_datetime()->format( 'Y-m-d' )
				),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The selected publisher could not be read safely.' );
			}
			if ( ! is_array( $publisher ) ) {
				throw new Domain_Error( 'The selected publisher is not active.', 409, 'publisher_not_eligible' );
			}
			$name = trim( (string) ( $publisher['first_name'] ?? '' ) . ' ' . (string) ( $publisher['last_name'] ?? '' ) );
			if ( '' === $name ) {
				throw new Domain_Error( 'The selected publisher has no display name.', 409, 'publisher_not_eligible' );
			}
			return array(
				'user_id'        => null,
				'participant_id' => (string) $publisher['id'],
				'name'           => $name,
			);
		}
		$groups_table = Tables::name( 'groups' );
		Db::clear_error();
		$label = $wpdb->get_var( $wpdb->prepare( 'SELECT label FROM %i WHERE id = %d LIMIT 1', $groups_table, $group_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The active territory group label could not be read.' );
		}
		if ( ! is_string( $label ) || '' === trim( $label ) ) {
			throw new Domain_Error( 'The territory group is not active and cannot hold an assignment.', 409, 'group_not_assignable' );
		}
		return array(
			'user_id'        => null,
			'participant_id' => null,
			'name'           => $label,
		);
	}

	/**
	 * Require a territory to remain visible before opening an assignment.
	 *
	 * @param array<string,mixed> $territory Locked territory row.
	 * @throws Domain_Error When the territory is not assignable.
	 */
	private static function assert_assignable_territory( array $territory ): void {
		if ( 'active' !== (string) ( $territory['status'] ?? '' ) ) {
			throw new Domain_Error( 'Only an active territory may be assigned.', 409, 'territory_inactive' );
		}
		if ( ! empty( $territory['is_exception'] ) ) {
			throw new Domain_Error( 'An exception territory may not be assigned.', 409, 'territory_exception' );
		}
	}

	/**
	 * Reject reopening when another assignment already occupies the territory.
	 *
	 * @param string $territory_id  Territory identifier.
	 * @param string $assignment_id Assignment identifier to exclude.
	 * @throws Domain_Error When another assignment is open.
	 */
	private static function assert_reopen_slot_available( string $territory_id, string $assignment_id ): void {
		global $wpdb;
		$table      = Tables::name( 'territory_assignments' );
		$other_open = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE territory_id = %s AND id <> %s AND date_completed IS NULL LIMIT 1 FOR UPDATE',
				$table,
				$territory_id,
				$assignment_id
			)
		);
		if ( $other_open ) {
			throw new Domain_Error( 'Territory is already assigned.', 409, 'slot_conflict' );
		}
	}

	/**
	 * Prevent an assigned territory from disappearing from the active coverage view.
	 *
	 * The territory row is already locked by the caller. Locking the matching open
	 * assignment in the same transaction closes the race with assignment creation.
	 *
	 * @param array<string,mixed> $current Locked territory row.
	 * @param array<string,mixed> $input   Requested territory changes.
	 * @param string              $id      Territory identifier.
	 * @throws Domain_Error When a requested hidden state conflicts with an open assignment.
	 * @throws \RuntimeException When the authoritative assignment read fails.
	 */
	private static function assert_no_open_assignment_when_hiding( array $current, array $input, string $id ): void {
		if ( 'hide' !== self::trackability_transition( $current, $input ) ) {
			return;
		}

		global $wpdb;
		$assignments = Tables::name( 'territory_assignments' );
		Db::clear_error();
		$open = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE territory_id = %s AND date_completed IS NULL LIMIT 1 FOR UPDATE',
				$assignments,
				$id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The open territory assignment check could not be completed.' );
		}
		if ( $open ) {
			throw new Domain_Error(
				'Complete the open assignment before retiring, transferring, or hiding this territory.',
				409,
				'territory_open_assignment'
			);
		}
	}

	/**
	 * Resolve the progress-tracking transition requested by visibility fields.
	 *
	 * Both hiding and reactivating an allocated territory mutate its durable cycle.
	 * A canonical no-op must not acquire responsibility scope merely because the
	 * edit form resubmitted unchanged visibility fields.
	 *
	 * @param array<string,mixed> $current Current territory row.
	 * @param array<string,mixed> $input   Requested territory changes.
	 * @return 'activate'|'hide'|'none' Requested transition.
	 */
	private static function trackability_transition( array $current, array $input ): string {
		if ( ! self::trackability_fields_supplied( $input ) ) {
			return 'none';
		}
		$status              = array_key_exists( 'status', $input )
			? Input::enum( $input['status'], self::STATUSES, 'status' )
			: (string) $current['status'];
		$is_exception        = array_key_exists( 'isException', $input )
			? Input::boolean( $input['isException'], 'isException' )
			: (bool) $current['is_exception'];
		$requested_trackable = 'active' === $status && ! $is_exception;
		$current_trackable   = self::trackable_state( $current );
		if ( $requested_trackable === $current_trackable ) {
			return 'none';
		}
		return $requested_trackable ? 'activate' : 'hide';
	}

	/**
	 * Whether a request explicitly carries either visibility field.
	 *
	 * @param array<string,mixed> $input Requested territory changes.
	 */
	private static function trackability_fields_supplied( array $input ): bool {
		return array_key_exists( 'status', $input ) || array_key_exists( 'isException', $input );
	}

	/**
	 * Whether a persisted territory state participates in progress tracking.
	 *
	 * @param array<string,mixed> $row Territory row.
	 */
	private static function trackable_state( array $row ): bool {
		return 'active' === (string) ( $row['status'] ?? '' ) && 0 === (int) ( $row['is_exception'] ?? 0 );
	}

	/**
	 * Keep an open issue aligned with its current responsibility and purpose.
	 *
	 * Completed rows are historical snapshots and never block reallocation. An
	 * open row still grants assignment-scoped card access, so responsibility or
	 * purpose must not diverge until that row is completed. Explicit no-op
	 * allocation submissions return before reading assignment history.
	 *
	 * @param array<string,mixed>                            $current             Locked territory row.
	 * @param array{type:string,groupId:?int,purpose:string} $allocation         Canonical requested allocation.
	 * @param bool                                           $allocation_supplied Whether allocation fields were submitted.
	 * @param string                                         $id                  Territory identifier.
	 * @throws Domain_Error When a changed allocation conflicts with an open issue.
	 * @throws \RuntimeException When the authoritative open-row read fails.
	 */
	private static function assert_no_open_assignment_when_allocation_changes( array $current, array $allocation, bool $allocation_supplied, string $id ): void {
		if (
			! $allocation_supplied
			|| (
				self::stored_allocation_type( $current ) === $allocation['type']
				&& self::stored_allocation_group_id( $current ) === $allocation['groupId']
				&& self::stored_allocation_purpose( $current ) === $allocation['purpose']
			)
		) {
			return;
		}

		global $wpdb;
		$assignments = Tables::name( 'territory_assignments' );
		Db::clear_error();
		$open = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE territory_id = %s AND date_completed IS NULL LIMIT 1 FOR UPDATE',
				$assignments,
				$id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The open territory assignment check could not be completed.' );
		}
		if ( $open ) {
			throw new Domain_Error(
				'Complete the open assignment before changing territory responsibility or purpose.',
				409,
				'territory_open_assignment'
			);
		}
	}

	/**
	 * Keep assignment completion on or after its assignment date.
	 *
	 * @param string      $date_assigned  Assignment date.
	 * @param string|null $date_completed Completion date, or null while open.
	 * @throws Domain_Error When completion precedes assignment.
	 */
	private static function assert_assignment_dates( string $date_assigned, ?string $date_completed ): void {
		if ( null !== $date_completed && $date_completed < $date_assigned ) {
			throw new Domain_Error( 'dateCompleted cannot precede dateAssigned.' );
		}
	}

	/**
	 * Validate and encrypt territory persistence values.
	 *
	 * @param array<string,mixed>                                              $input    Territory values.
	 * @param bool                                                             $creating Whether create requirements apply.
	 * @param string                                                           $id       Territory identifier.
	 * @param int|null                                                         $group_id   Static geometry/security group, or null for congregation scope.
	 * @param array<string,mixed>                                              $current    Existing territory row.
	 * @param array{type:string,groupId:?int,purpose:string}|null              $allocation         Canonical responsibility and purpose, or null to derive it.
	 * @param array{assignedDate:?string,estimatedCompletionDate:?string}|null $schedule          Canonical allocation dates, or null to derive them.
	 * @param bool                                                             $allocation_changed Whether responsibility or purpose changed.
	 * @return array<string,mixed> Database values.
	 */
	private static function values( array $input, bool $creating, string $id, ?int $group_id, array $current, ?array $allocation = null, ?array $schedule = null, bool $allocation_changed = false ): array {
		$allocation ??= self::allocation_request( $input, $creating ? null : $current );
		$schedule   ??= self::allocation_schedule_request(
			$input,
			$creating ? null : $current,
			$allocation,
			$creating || self::allocation_responsibility_changed( self::stored_allocation( $current ), $allocation )
		);
		$data         = array();
		if ( $creating || self::allocation_fields_supplied( $input ) ) {
			$data['allocation_type']     = $allocation['type'];
			$data['allocation_group_id'] = $allocation['groupId'];
			$data['allocation_purpose']  = $allocation['purpose'];
		}
		if ( $creating || $allocation_changed || self::allocation_schedule_fields_supplied( $input ) ) {
			$data['allocation_assigned_date']             = $schedule['assignedDate'];
			$data['allocation_estimated_completion_date'] = $schedule['estimatedCompletionDate'];
		}
		if ( $creating || array_key_exists( 'number', $input ) ) {
			$data['number'] = Input::integer( $input['number'] ?? 0, 1, 9999, 'number' );
		}
		if ( $creating || array_key_exists( 'locality', $input ) ) {
			$data['locality'] = Input::text( $input['locality'] ?? '', 190, 'locality' );
		}
		if ( $creating || array_key_exists( 'territoryType', $input ) ) {
			$data['territory_type'] = Input::enum( array_key_exists( 'territoryType', $input ) ? $input['territoryType'] : self::DEFAULT_TYPE, self::TYPES, 'territoryType' );
		}
		if ( $creating || array_key_exists( 'status', $input ) ) {
			$data['status'] = Input::enum( $input['status'] ?? 'active', self::STATUSES, 'status' );
		}
		if ( $creating || array_key_exists( 'isException', $input ) ) {
			$data['is_exception'] = (int) Input::boolean( $input['isException'] ?? false, 'isException' );
		}
		if ( $creating || array_key_exists( 'boundariesDrawn', $input ) ) {
			$data['boundaries_drawn'] = (int) Input::boolean( $input['boundariesDrawn'] ?? false, 'boundariesDrawn' );
		}
		$geometry = self::geometry_from_row( $current );
		if ( $creating || array_key_exists( 'coordinates', $input ) ) {
			$existing_coordinates    = ! $creating && is_array( $geometry['coordinates'] ?? null ) ? $geometry['coordinates'] : null;
			$geometry['coordinates'] = json_decode( self::polygon( $input['coordinates'] ?? array(), 'coordinates', $existing_coordinates ), true );
		}
		if ( $creating || array_key_exists( 'highlightedRoads', $input ) ) {
			$geometry['highlightedRoads'] = json_decode( self::roads( $input['highlightedRoads'] ?? array() ), true );
		}
		$private = self::private_from_row( $current );
		if ( array_key_exists( 'notes', $input ) ) {
			$private['notes'] = Input::textarea( $input['notes'], 1000, 'notes' );
		}
		if ( array_key_exists( 'exceptionReason', $input ) ) {
			$private['exceptionReason'] = Input::textarea( $input['exceptionReason'], 500, 'exceptionReason' );
		}
		if ( $creating || array_key_exists( 'coordinates', $input ) || array_key_exists( 'highlightedRoads', $input ) || ( $current && ( self::stored_group_id( $current ) !== $group_id || empty( $current['geometry_encrypted'] ) ) ) ) {
			$data['geometry_encrypted'] = Security::encrypt_json( $geometry, 'territory.geometry', $id, $group_id );
		}
		if ( $creating || array_key_exists( 'notes', $input ) || array_key_exists( 'exceptionReason', $input ) || ( $current && ( self::stored_group_id( $current ) !== $group_id || empty( $current['private_payload_encrypted'] ) ) ) ) {
			$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'territory.private', $id, $group_id );
		}
		$data += array(
			'coordinates'       => null,
			'highlighted_roads' => null,
			'notes'             => null,
			'exception_reason'  => null,
		);
		return $data;
	}

	/**
	 * Detect a semantic geometry edit without invalidating a card for unchanged form values.
	 *
	 * @param array<string,mixed> $current Existing locked territory row.
	 * @param array<string,mixed> $input   Submitted territory changes.
	 */
	private static function geometry_input_changed( array $current, array $input ): bool {
		if ( ! array_key_exists( 'coordinates', $input ) && ! array_key_exists( 'highlightedRoads', $input ) ) {
			return false;
		}
		$geometry = self::geometry_from_row( $current );
		if ( array_key_exists( 'coordinates', $input ) ) {
			$existing = is_array( $geometry['coordinates'] ?? null ) ? $geometry['coordinates'] : array();
			$next     = json_decode( self::polygon( $input['coordinates'], 'coordinates', $existing ), true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $next ) || ! self::same_coordinate_list( $next, $existing ) ) {
				return true;
			}
		}
		if ( array_key_exists( 'highlightedRoads', $input ) ) {
			$next     = json_decode( self::roads( $input['highlightedRoads'] ), true, 64, JSON_THROW_ON_ERROR );
			$existing = is_array( $geometry['highlightedRoads'] ?? null ) ? $geometry['highlightedRoads'] : array();
			if ( ! is_array( $next )
				|| wp_json_encode( $next, JSON_PRESERVE_ZERO_FRACTION ) !== wp_json_encode( $existing, JSON_PRESERVE_ZERO_FRACTION )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validate a drawable simple polygon and encode its coordinates.
	 *
	 * @param mixed                          $raw       Untrusted coordinate list.
	 * @param string                         $field     Field label.
	 * @param list<array<string,mixed>>|null $unchanged Existing coordinates allowed unchanged for compatibility.
	 * @throws Domain_Error When the polygon is invalid or too large.
	 * @throws \RuntimeException When validated coordinates cannot be decoded.
	 */
	private static function polygon( mixed $raw, string $field, ?array $unchanged = null ): string {
		$json   = self::coordinates( $raw, 3, $field );
		$points = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $points ) ) {
			throw new \RuntimeException( 'Validated polygon coordinates could not be decoded.' );
		}
		if ( null !== $unchanged && self::same_coordinate_list( $points, $unchanged ) ) {
			return $json;
		}
		if ( count( $points ) > self::MAX_POLYGON_COORDS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $field . ' may contain at most 1,000 points when creating or changing a polygon.', 413, 'too_large' );
		}
		Polygon_Geometry::assert_simple_polygon( $points, $field );
		return $json;
	}

	/**
	 * Compare normalized input with stored geometry without revalidating legacy data.
	 *
	 * @param list<array{lat:float,lng:float}> $points   Normalized submitted points.
	 * @param list<array<string,mixed>>        $existing Existing stored points.
	 */
	private static function same_coordinate_list( array $points, array $existing ): bool {
		if ( count( $points ) !== count( $existing ) ) {
			return false;
		}
		foreach ( $points as $index => $point ) {
			$candidate = $existing[ $index ] ?? null;
			if (
				! is_array( $candidate )
				|| ! isset( $candidate['lat'], $candidate['lng'] )
				|| ! is_numeric( $candidate['lat'] )
				|| ! is_numeric( $candidate['lng'] )
				|| (float) $point['lat'] !== (float) $candidate['lat']
				|| (float) $point['lng'] !== (float) $candidate['lng']
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate and encode a coordinate list.
	 *
	 * @param mixed  $raw   Untrusted coordinate list.
	 * @param int    $min   Minimum point count.
	 * @param string $field Field label.
	 * @throws Domain_Error When coordinates are invalid or oversized.
	 */
	private static function coordinates( mixed $raw, int $min, string $field ): string {
		$items = Input::array( $raw, self::MAX_COORDS, $field );
		if ( count( $items ) < $min ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $field . ' requires at least ' . $min . ' points.' );
		} $clean = array();
		foreach ( $items as $c ) {
			if ( ! is_array( $c ) ) {
				throw new Domain_Error( 'Invalid coordinate.' );
			} Input::assert_exact_keys( $c, array( 'lat', 'lng' ), $field . ' coordinate' );
			if ( ! isset( $c['lat'], $c['lng'] ) || ! is_numeric( $c['lat'] ) || ! is_numeric( $c['lng'] ) || (float) $c['lat'] < -90 || (float) $c['lat'] > 90 || (float) $c['lng'] < -180 || (float) $c['lng'] > 180 ) {
				throw new Domain_Error( 'Invalid coordinate.' );
			} $clean[] = array(
				'lat' => (float) $c['lat'],
				'lng' => (float) $c['lng'],
			);
		} $json = wp_json_encode( $clean );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_JSON ) {
			throw new Domain_Error( 'Coordinate payload is too large.', 413, 'too_large' );
		} return $json; }
	/**
	 * Validate and encode highlighted roads.
	 *
	 * @param mixed $raw Untrusted road list.
	 * @throws Domain_Error When roads are invalid or oversized.
	 */
	private static function roads( mixed $raw ): string {
		$roads = Input::array( $raw, self::MAX_ROADS, 'highlightedRoads' );
		$clean = array();
		foreach ( $roads as $road ) {
			$r = Input::object( $road );
			Input::assert_exact_keys( $r, array( 'name', 'coordinates' ), 'road' );
			$coords = json_decode( self::coordinates( $r['coordinates'] ?? array(), 2, 'road.coordinates' ), true );
			if ( count( $coords ) > self::MAX_ROAD_COORDS ) {
				throw new Domain_Error( 'A road has too many points.', 413, 'too_large' );
			}
			$distinct = false;
			foreach ( array_slice( $coords, 1 ) as $point ) {
				if ( ! Polygon_Geometry::points_equal( $coords[0], $point ) ) {
					$distinct = true;
					break;
				}
			}
			if ( ! $distinct ) {
				throw new Domain_Error( 'road.coordinates requires at least 2 distinct points.' );
			}
			$clean[] = array(
				'name'        => Input::text( $r['name'] ?? '', 300, 'road.name', true ),
				'coordinates' => $coords,
			);
		} $json = wp_json_encode( $clean );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_JSON ) {
			throw new Domain_Error( 'Road payload is too large.', 413, 'too_large' );
		} return $json; }
	/**
	 * Validate a service year.
	 *
	 * @param string $year Four-digit service year.
	 * @throws Domain_Error When the year is malformed.
	 */
	private static function service_year( string $year ): string {
		if ( ! preg_match( '/^20\d{2}$/', $year ) ) {
			throw new Domain_Error( 'serviceYear must be YYYY.' );
		} return $year; }

	/**
	 * Normalize a request group used only as the static geometry/security scope.
	 *
	 * @param mixed $value Untrusted group value.
	 */
	private static function input_group_id( mixed $value ): ?int {
		return null === $value ? null : Input::integer( $value, 1, PHP_INT_MAX, 'groupId' );
	}

	/**
	 * Whether a request explicitly changes responsibility or card purpose.
	 *
	 * The static groupId field is deliberately absent: changing responsibility
	 * must never move, re-encrypt, or invalidate territory geometry.
	 *
	 * @param array<string,mixed> $input Request values.
	 */
	private static function allocation_fields_supplied( array $input ): bool {
		return array_key_exists( 'allocationType', $input )
			|| array_key_exists( 'allocationGroupId', $input )
			|| array_key_exists( 'allocationPurpose', $input );
	}

	/**
	 * Whether a request explicitly supplies current-allocation tracking dates.
	 *
	 * These fields are deliberately separate from responsibility identity so a
	 * date correction does not conflict with an open Issue territory record.
	 *
	 * @param array<string,mixed> $input Request values.
	 */
	private static function allocation_schedule_fields_supplied( array $input ): bool {
		return array_key_exists( 'allocationAssignedDate', $input )
			|| array_key_exists( 'allocationEstimatedCompletionDate', $input );
	}

	/**
	 * Whether a request hands the card to a different responsible party.
	 *
	 * Only the responsible party resets the tracking dates. Purpose is a label on
	 * the same allocation, so relabelling a convention campaign must not discard
	 * the date that party actually received the territory.
	 *
	 * @param array{type:string,groupId:?int,purpose:string}|null $current   Stored allocation, or null on create.
	 * @param array{type:string,groupId:?int,purpose:string}      $requested Canonical requested allocation.
	 */
	private static function allocation_responsibility_changed( ?array $current, array $requested ): bool {
		if ( null === $current ) {
			return true;
		}
		return $current['type'] !== $requested['type'] || $current['groupId'] !== $requested['groupId'];
	}

	/**
	 * Resolve an allocation independently from static geometry ownership.
	 *
	 * @param array<string,mixed>      $input    Request values.
	 * @param array<string,mixed>|null $current  Existing row, or null on create.
	 * @return array{type:string,groupId:?int,purpose:string}
	 * @throws Domain_Error When the requested allocation is invalid.
	 */
	private static function allocation_request( array $input, ?array $current ): array {
		$group_supplied = array_key_exists( 'allocationGroupId', $input );
		$type_supplied  = array_key_exists( 'allocationType', $input );
		$current_type   = null === $current ? 'unassigned' : self::stored_allocation_type( $current );
		$current_group  = null === $current ? null : self::stored_allocation_group_id( $current );
		$group_id       = $group_supplied
			? ( null === $input['allocationGroupId'] ? null : Input::integer( $input['allocationGroupId'], 1, PHP_INT_MAX, 'allocationGroupId' ) )
			: $current_group;

		if ( $type_supplied ) {
			$type = Input::enum( $input['allocationType'], self::ALLOCATION_TYPES, 'allocationType' );
		} elseif ( $group_supplied && null !== $group_id ) {
			$type = 'service_group';
		} else {
			$type = $current_type;
		}

		if ( 'service_group' === $type ) {
			if ( null === $group_id ) {
				throw new Domain_Error( 'Choose a service group for a service-group allocation.', 400, 'allocation_group_required' );
			}
		} else {
			if ( $group_supplied && null !== $group_id ) {
				throw new Domain_Error( 'Only service-group allocations may include allocationGroupId.', 400, 'allocation_group_conflict' );
			}
			$group_id = null;
		}
		$purpose = array_key_exists( 'allocationPurpose', $input )
			? Input::enum( $input['allocationPurpose'], self::ALLOCATION_PURPOSES, 'allocationPurpose' )
			: ( null === $current ? 'field_service' : self::stored_allocation_purpose( $current ) );

		return array(
			'type'    => $type,
			'groupId' => $group_id,
			'purpose' => $purpose,
		);
	}

	/**
	 * Resolve the dates attached to the current durable allocation.
	 *
	 * Existing allocated rows may legitimately have no assigned date because the
	 * columns were introduced after allocation support. A new responsible party
	 * must start with an assigned date, and never inherits the previous target.
	 * Purpose is a label on the same allocation, so relabelling it keeps the dates
	 * that track how long the current responsible party has held the card.
	 *
	 * @param array<string,mixed>                            $input                   Request values.
	 * @param array<string,mixed>|null                       $current                 Existing row, or null on create.
	 * @param array{type:string,groupId:?int,purpose:string} $allocation    Canonical requested allocation.
	 * @param bool                                           $responsibility_changed  Whether the responsible party changed.
	 * @return array{assignedDate:?string,estimatedCompletionDate:?string}
	 * @throws Domain_Error When the allocation dates are missing or inconsistent.
	 */
	private static function allocation_schedule_request( array $input, ?array $current, array $allocation, bool $responsibility_changed ): array {
		$current_schedule  = null === $current
			? array(
				'assignedDate'            => null,
				'estimatedCompletionDate' => null,
			)
			: self::stored_allocation_schedule( $current );
		$assigned_supplied = array_key_exists( 'allocationAssignedDate', $input );
		$estimate_supplied = array_key_exists( 'allocationEstimatedCompletionDate', $input );
		$assigned_date     = $assigned_supplied
			? Input::date( $input['allocationAssignedDate'], 'allocationAssignedDate', true )
			: ( $responsibility_changed ? null : $current_schedule['assignedDate'] );
		$estimated_date    = $estimate_supplied
			? Input::date( $input['allocationEstimatedCompletionDate'], 'allocationEstimatedCompletionDate', true )
			: ( $responsibility_changed ? null : $current_schedule['estimatedCompletionDate'] );

		if ( 'unassigned' === $allocation['type'] ) {
			if ( null !== $assigned_date || null !== $estimated_date ) {
				throw new Domain_Error( 'Unassigned territories cannot have allocation dates.', 400, 'unassigned_allocation_dates' );
			}
			return array(
				'assignedDate'            => null,
				'estimatedCompletionDate' => null,
			);
		}
		if ( $responsibility_changed && null === $assigned_date ) {
			throw new Domain_Error( 'allocationAssignedDate is required when assigning or reallocating a territory.', 400, 'allocation_assigned_date_required' );
		}
		// Clearing both dates back to "not recorded" is legitimate; only a target
		// left dangling without a start date is rejected.
		if ( null !== $estimated_date && null === $assigned_date ) {
			throw new Domain_Error( 'Set allocationAssignedDate before adding an estimated completion date.', 400, 'allocation_assigned_date_required' );
		}
		if ( null !== $estimated_date && $estimated_date < $assigned_date ) {
			throw new Domain_Error( 'allocationEstimatedCompletionDate cannot precede allocationAssignedDate.' );
		}

		return array(
			'assignedDate'            => $assigned_date,
			'estimatedCompletionDate' => $estimated_date,
		);
	}

	/**
	 * Recheck the target allocation scope without treating it as geometry ownership.
	 *
	 * @param array{type:string,groupId:?int,purpose:string} $allocation Canonical allocation.
	 */
	private static function require_allocation_scope( array $allocation ): void {
		if ( 'service_group' === $allocation['type'] && null !== $allocation['groupId'] ) {
			Security::require_group( $allocation['groupId'], 'clm_manage_territories' );
			return;
		}
		Security::require_all_active_groups( 'clm_manage_territories' );
	}

	/**
	 * Authorize both sides of an actual responsibility or purpose change.
	 *
	 * Static geometry scope is checked separately. Requiring the current
	 * allocation prevents a manager from taking a card out of an inaccessible
	 * group or congregation-wide pool. Canonical no-op submissions return before
	 * either allocation authorization so ordinary edits do not gain a new scope
	 * dependency.
	 *
	 * @param array<string,mixed>                            $current   Current locked or authoritative territory row.
	 * @param array{type:string,groupId:?int,purpose:string} $requested Canonical requested allocation.
	 */
	private static function require_allocation_change_scope( array $current, array $requested ): void {
		$current_allocation = self::stored_allocation( $current );
		if ( $current_allocation === $requested ) {
			return;
		}
		self::require_allocation_scope( $current_allocation );
		self::require_allocation_scope( $requested );
	}

	/**
	 * Return one persisted responsibility tuple in the same shape as input.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @return array{type:string,groupId:?int,purpose:string} Canonical allocation.
	 */
	private static function stored_allocation( array $row ): array {
		return array(
			'type'    => self::stored_allocation_type( $row ),
			'groupId' => self::stored_allocation_group_id( $row ),
			'purpose' => self::stored_allocation_purpose( $row ),
		);
	}

	/**
	 * Return and validate the tracking dates for one persisted allocation.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @return array{assignedDate:?string,estimatedCompletionDate:?string}
	 * @throws \RuntimeException When persisted allocation dates are malformed.
	 */
	private static function stored_allocation_schedule( array $row ): array {
		if ( 'unassigned' === self::stored_allocation_type( $row ) ) {
			return array(
				'assignedDate'            => null,
				'estimatedCompletionDate' => null,
			);
		}
		$assigned_date  = self::stored_allocation_date( $row, 'allocation_assigned_date' );
		$estimated_date = self::stored_allocation_date( $row, 'allocation_estimated_completion_date' );
		if ( null !== $estimated_date && ( null === $assigned_date || $estimated_date < $assigned_date ) ) {
			throw new \RuntimeException( 'The stored territory allocation dates are inconsistent.' );
		}
		return array(
			'assignedDate'            => $assigned_date,
			'estimatedCompletionDate' => $estimated_date,
		);
	}

	/**
	 * Project the tracking dates for a read without letting one corrupt row take
	 * down an entire authorized list.
	 *
	 * Writes still resolve through stored_allocation_schedule(), so corruption is
	 * reported loudly on the territory it belongs to instead of blanking the
	 * Territories screen, the card toolbar, and every allocation dialog at once.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @return array{assignedDate:?string,estimatedCompletionDate:?string}
	 */
	private static function projected_allocation_schedule( array $row ): array {
		try {
			return self::stored_allocation_schedule( $row );
		} catch ( \RuntimeException ) {
			return array(
				'assignedDate'            => null,
				'estimatedCompletionDate' => null,
			);
		}
	}

	/**
	 * Hash only the durable allocation state that the assignment form edits.
	 *
	 * This revision prevents a stale date-only form from attaching its dates to
	 * a responsibility or purpose chosen in another browser window.
	 *
	 * Unreadable stored dates still have to move the revision. Hashing the raw
	 * columns in that case keeps a client that read the corrupt row from passing
	 * the concurrency check while the write path continues to reject the row.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 */
	private static function allocation_revision( array $row ): string {
		$allocation = self::stored_allocation( $row );
		try {
			$schedule = self::stored_allocation_schedule( $row );
			$dates    = array( $schedule['assignedDate'], $schedule['estimatedCompletionDate'] );
		} catch ( \RuntimeException ) {
			$dates = array(
				'unreadable',
				(string) ( $row['allocation_assigned_date'] ?? '' ),
				(string) ( $row['allocation_estimated_completion_date'] ?? '' ),
			);
		}
		return hash(
			'sha256',
			(string) wp_json_encode(
				array_merge(
					array(
						'allocation-v1',
						$allocation['type'],
						$allocation['groupId'],
						$allocation['purpose'],
					),
					$dates
				)
			)
		);
	}

	/**
	 * Read the mandatory allocation revision for an allocation-aware PATCH.
	 *
	 * @param array<string,mixed> $input Request values.
	 * @throws Domain_Error When the revision is absent or malformed.
	 */
	private static function expected_allocation_revision( array $input ): string {
		$revision = is_string( $input['expectedAllocationRevision'] ?? null )
			? strtolower( trim( (string) $input['expectedAllocationRevision'] ) )
			: '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $revision ) ) {
			throw new Domain_Error( 'This territory form is out of date. Reload the page, reopen the territory, and make the allocation change again.', 400, 'expected_allocation_revision_required' );
		}
		return $revision;
	}

	/**
	 * Normalize one nullable persisted allocation date without treating corrupt
	 * database state as a client validation error.
	 *
	 * @param array<string,mixed> $row    Territory persistence row.
	 * @param string              $column Date column name.
	 * @throws \RuntimeException When the stored date is invalid.
	 */
	private static function stored_allocation_date( array $row, string $column ): ?string {
		if ( ! array_key_exists( $column, $row ) || null === $row[ $column ] || '' === $row[ $column ] ) {
			return null;
		}
		$value = (string) $row[ $column ];
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			throw new \RuntimeException( 'The stored territory allocation date is invalid.' );
		}
		return $value;
	}

	/**
	 * Resolve the canonical allocation type of one persisted territory.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws \RuntimeException When the persisted allocation is malformed.
	 */
	private static function stored_allocation_type( array $row ): string {
		if ( ! array_key_exists( 'allocation_type', $row ) ) {
			return 'unassigned';
		}
		$type = (string) $row['allocation_type'];
		if ( ! in_array( $type, self::ALLOCATION_TYPES, true ) ) {
			throw new \RuntimeException( 'The stored territory allocation is invalid.' );
		}
		$group_id = self::stored_allocation_group_id( $row );
		if ( ( 'service_group' === $type ) !== ( null !== $group_id ) ) {
			throw new \RuntimeException( 'The stored territory allocation is inconsistent.' );
		}
		return $type;
	}

	/**
	 * Normalize the optional persisted responsibility group.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws \RuntimeException When the stored allocation group is malformed.
	 */
	private static function stored_allocation_group_id( array $row ): ?int {
		if ( ! array_key_exists( 'allocation_group_id', $row ) || null === $row['allocation_group_id'] ) {
			return null;
		}
		$group_id = filter_var( $row['allocation_group_id'], FILTER_VALIDATE_INT );
		if ( ! is_int( $group_id ) || $group_id <= 0 ) {
			throw new \RuntimeException( 'The stored territory allocation group is invalid.' );
		}
		return $group_id;
	}

	/**
	 * Return the words for a territory type.
	 *
	 * @param string $type One of TYPES.
	 */
	public static function type_label( string $type ): string {
		return match ( $type ) {
			'business' => 'Business',
			'letter_writing' => 'Letter writing',
			default => 'House-to-house',
		};
	}

	/**
	 * Read a territory's type from its stored row.
	 *
	 * A row without the column comes from a query that forgot it. Taking that for
	 * house-to-house would show a wrong type, so it is an error.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws \RuntimeException When the type is missing or malformed.
	 */
	public static function stored_territory_type( array $row ): string {
		$type = (string) ( $row['territory_type'] ?? '' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new \RuntimeException( 'The stored territory type is missing or invalid.' );
		}
		return $type;
	}

	/**
	 * Normalize the single persisted territory-card purpose.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws \RuntimeException When the stored allocation purpose is malformed.
	 */
	private static function stored_allocation_purpose( array $row ): string {
		$purpose = (string) ( $row['allocation_purpose'] ?? 'field_service' );
		if ( ! in_array( $purpose, self::ALLOCATION_PURPOSES, true ) ) {
			throw new \RuntimeException( 'The stored territory allocation purpose is invalid.' );
		}
		return $purpose;
	}

	/**
	 * Return the service group currently responsible for issuing a territory.
	 *
	 * Static geometry ownership is intentionally ignored. Special and unassigned
	 * responsibility pools do not create ordinary service-group assignments.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws Domain_Error When no service group is responsible.
	 */
	private static function assignment_group_for_territory( array $row ): int {
		$group_id = self::stored_allocation_group_id( $row );
		if ( 'service_group' !== self::stored_allocation_type( $row ) || null === $group_id ) {
			throw new Domain_Error( 'Choose a service group responsibility before assigning this territory.', 409, 'territory_unassigned' );
		}
		return $group_id;
	}

	/**
	 * Require a historical issue to match current responsibility before reopening.
	 *
	 * Reading and completing history remains allocation-neutral. Reopening is
	 * different because it restores assignment-scoped card access.
	 *
	 * @param array<string,mixed> $territory          Locked territory row.
	 * @param int                 $assignment_group_id Historical assignment group.
	 * @param string              $assignment_purpose  Historical assignment purpose.
	 * @throws Domain_Error When responsibility no longer matches the history row.
	 */
	private static function assert_assignment_matches_current_allocation( array $territory, int $assignment_group_id, string $assignment_purpose ): void {
		try {
			$current_group_id = self::assignment_group_for_territory( $territory );
		} catch ( Domain_Error ) {
			throw new Domain_Error(
				'The completed assignment cannot be reopened because territory responsibility has changed.',
				409,
				'assignment_allocation_changed'
			);
		}
		if ( $current_group_id !== $assignment_group_id || self::stored_allocation_purpose( $territory ) !== $assignment_purpose ) {
			throw new Domain_Error(
				'The completed assignment cannot be reopened because territory responsibility has changed.',
				409,
				'assignment_allocation_changed'
			);
		}
	}

	/**
	 * Normalize a stored nullable territory group without converting corruption to zero.
	 *
	 * @param array<string,mixed> $row Territory persistence row.
	 * @throws \RuntimeException When the stored group value is malformed.
	 */
	private static function stored_group_id( array $row ): ?int {
		if ( ! array_key_exists( 'group_id', $row ) ) {
			throw new \RuntimeException( 'The stored territory group is missing.' );
		}
		if ( null === $row['group_id'] ) {
			return null;
		}
		$group_id = filter_var( $row['group_id'], FILTER_VALIDATE_INT );
		if ( ! is_int( $group_id ) || $group_id <= 0 ) {
			throw new \RuntimeException( 'The stored territory group is invalid.' );
		}
		return $group_id;
	}

	/**
	 * Require a positive group on a row type that cannot be unassigned.
	 *
	 * @param array<string,mixed> $row   Persistence row.
	 * @param string              $label Internal row label.
	 * @throws \RuntimeException When the row has no positive group.
	 */
	private static function required_group_id( array $row, string $label ): int {
		$group_id = self::stored_group_id( $row );
		if ( null === $group_id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal labels are never rendered as HTML.
			throw new \RuntimeException( 'The stored ' . $label . ' group is invalid.' );
		}
		return $group_id;
	}

	/**
	 * Lock every positive group touched by one territory write in stable order.
	 *
	 * Static geometry ownership and service-group responsibility may point at
	 * different groups. Sorting the distinct identifiers keeps concurrent
	 * create and update requests from acquiring those two independent scopes in
	 * opposite orders.
	 *
	 * @param list<int|null> $group_ids Static and allocation group identifiers.
	 */
	private static function lock_active_territory_groups( array $group_ids ): void {
		$group_ids = array_values(
			array_unique(
				array_filter( $group_ids, static fn( mixed $group_id ): bool => is_int( $group_id ) && $group_id > 0 )
			)
		);
		sort( $group_ids, SORT_NUMERIC );
		foreach ( $group_ids as $group_id ) {
			Security::lock_active_group_for_write( $group_id, 'clm_manage_territories' );
		}
	}

	/**
	 * Lock the shared unassigned-number namespace.
	 *
	 * MySQL permits repeated NULL values in a unique composite index, and a
	 * missing-row range lock is isolation-level dependent. Group deletion keeps
	 * its original row as a permanent tombstone, and identifiers are never
	 * reused, so the lowest group row is an immutable shared anchor even when
	 * active groups change. Plugin-owned tables are verified as InnoDB during
	 * installation; competing unassigned writes therefore share a real mutex
	 * under READ COMMITTED. Callers acquire this before locking a territory row
	 * so every scope-changing workflow retains group-first order.
	 *
	 * @throws \LogicException When invoked outside the owning transaction.
	 * @throws \RuntimeException When the namespace cannot be locked.
	 */
	private static function lock_unassigned_number_namespace(): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'The unassigned territory number namespace requires a managed transaction.' );
		}
		$groups = Tables::name( 'groups' );
		Db::clear_error();
		$anchor = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i ORDER BY id LIMIT 1 FOR UPDATE',
				$groups
			)
		);
		if ( Db::has_error() || ! is_numeric( $anchor ) || (int) $anchor <= 0 ) {
			throw new \RuntimeException( 'The unassigned territory number namespace could not be locked.' );
		}
	}

	/**
	 * Check one number while the caller holds the unassigned namespace lock.
	 *
	 * The locking current read observes a competing writer after the guaranteed
	 * namespace mutex makes it wait, regardless of the transaction isolation
	 * level. This method remains separate so updates can preserve group-first,
	 * territory-second lock order before deriving the final number from the row.
	 *
	 * @param int    $number       Territory number.
	 * @param string $territory_id Territory being created or updated.
	 * @throws \LogicException When invoked outside the owning transaction.
	 * @throws \RuntimeException When uniqueness cannot be verified.
	 * @throws Domain_Error When the number is already used in the unassigned pool.
	 */
	private static function assert_unassigned_number_available( int $number, string $territory_id ): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Unassigned territory number validation requires a managed transaction.' );
		}
		$table = Tables::name( 'territories' );
		Db::clear_error();
		$duplicate = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_id IS NULL AND number = %d AND id <> %s LIMIT 1 FOR UPDATE',
				$table,
				$number,
				$territory_id
			)
		);
		if ( Db::has_error() || false === $duplicate ) {
			throw new \RuntimeException( 'Unassigned territory number availability could not be verified.' );
		}
		if ( null !== $duplicate ) {
			throw new Domain_Error( 'That territory number is already used by another unassigned territory.', 409, 'territory_number_conflict' );
		}
	}

	/**
	 * Load a territory row.
	 *
	 * @param string $id Territory identifier.
	 * @return array<string,mixed> Territory row.
	 * @throws Domain_Error When the territory does not exist.
	 */
	private static function row( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'territories' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		} return $row; }
	/**
	 * Load a territory assignment row.
	 *
	 * @param string $id Assignment identifier.
	 * @return array<string,mixed> Assignment row.
	 * @throws Domain_Error When the assignment does not exist.
	 */
	private static function assignment_row( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'territory_assignments' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Territory assignment not found.', 404, 'not_found' );
		} return $row; }
	/**
	 * Load a congregation boundary row.
	 *
	 * @param string $id Boundary identifier.
	 * @return array<string,mixed> Boundary row.
	 * @throws Domain_Error When the boundary does not exist.
	 */
	private static function boundary_row( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'congregation_boundaries' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s AND scope_key = %s', $table, $id, self::BOUNDARY_SCOPE ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Congregation boundary not found.', 404, 'not_found' );
		} return $row; }
	/**
	 * Return decrypted boundary geometry.
	 *
	 * @param array<string,mixed> $r Boundary row.
	 * @return array<string,mixed> Geometry object.
	 * @throws \Throwable When neither the global nor a valid legacy envelope can be opened.
	 */
	private static function boundary_geometry( array $r ): array {
		if ( ! empty( $r['geometry_encrypted'] ) ) {
			try {
				return Security::decrypt_json( $r['geometry_encrypted'], 'territory.geometry', $r['id'], null );
			} catch ( \Throwable $global_error ) {
				$legacy_group = filter_var( $r['group_id'] ?? null, FILTER_VALIDATE_INT );
				if ( ! is_int( $legacy_group ) || $legacy_group <= 0 ) {
					throw $global_error;
				}
				try {
					return Security::decrypt_json( $r['geometry_encrypted'], 'territory.geometry', $r['id'], $legacy_group );
				} catch ( \Throwable ) {
					throw $global_error;
				}
			}
		}
		return array( 'coordinates' => self::legacy_json_list( $r['coordinates'] ?? null, 'boundary coordinates' ) ); }
	/**
	 * Shape a boundary for REST output.
	 *
	 * @param array<string,mixed> $r Boundary row.
	 * @return array<string,mixed> Boundary projection.
	 */
	private static function shape_boundary( array $r ): array {
		$geometry = self::boundary_geometry( $r );
		return array(
			'id'          => $r['id'],
			'name'        => $r['name'],
			'coordinates' => $geometry['coordinates'] ?? array(),
			'createdAt'   => $r['created_at'],
			'updatedAt'   => $r['updated_at'],
		); }
	/**
	 * Return decrypted territory geometry with legacy fallback.
	 *
	 * @param array<string,mixed> $r Territory row.
	 * @return array<string,mixed> Geometry object.
	 */
	private static function geometry_from_row( array $r ): array {
		if ( $r && ! empty( $r['geometry_encrypted'] ) ) {
			return Security::decrypt_json( $r['geometry_encrypted'], 'territory.geometry', $r['id'], self::stored_group_id( $r ) );
		}
		$coordinates = $r ? self::legacy_json_list( $r['coordinates'] ?? null, 'territory coordinates' ) : array();
		$roads       = $r ? self::legacy_json_list( $r['highlighted_roads'] ?? null, 'highlighted roads' ) : array();
		return array(
			'coordinates'      => $coordinates,
			'highlightedRoads' => $roads,
		); }
	/**
	 * Decode a legacy cleartext JSON list without converting corruption to data loss.
	 *
	 * @param mixed  $raw   Legacy column value.
	 * @param string $field Internal field label.
	 * @return list<mixed> Decoded list.
	 * @throws \RuntimeException When stored legacy data is malformed.
	 */
	private static function legacy_json_list( mixed $raw, string $field ): array {
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			return array();
		}
		try {
			$value = json_decode( (string) $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence exception is logged or serialized, never rendered as HTML.
			throw new \RuntimeException( 'Stored legacy ' . $field . ' are malformed and were not changed.', 0, $error );
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence exception is logged or serialized, never rendered as HTML.
			throw new \RuntimeException( 'Stored legacy ' . $field . ' are malformed and were not changed.' );
		}
		return $value;
	}
	/**
	 * Return decrypted territory-private fields.
	 *
	 * @param array<string,mixed> $r Territory row.
	 * @return array<string,mixed> Private values.
	 */
	private static function private_from_row( array $r ): array {
		if ( $r && ! empty( $r['private_payload_encrypted'] ) ) {
			return Security::decrypt_json( $r['private_payload_encrypted'], 'territory.private', $r['id'], self::stored_group_id( $r ) );
		} return array(
			'notes'           => (string) ( $r['notes'] ?? '' ),
			'exceptionReason' => (string) ( $r['exception_reason'] ?? '' ),
		); }
	/**
	 * Shape a full territory for REST output.
	 *
	 * @param array<string,mixed> $r Territory row.
	 * @return array<string,mixed> Territory projection.
	 */
	private static function shape( array $r ): array {
		$geometry = self::geometry_from_row( $r );
		$private  = self::private_from_row( $r );
		$schedule = self::projected_allocation_schedule( $r );
		return array(
			'id'                                => $r['id'],
			'groupId'                           => self::stored_group_id( $r ),
			'allocationType'                    => self::stored_allocation_type( $r ),
			'allocationGroupId'                 => self::stored_allocation_group_id( $r ),
			'allocationPurpose'                 => self::stored_allocation_purpose( $r ),
			'allocationAssignedDate'            => $schedule['assignedDate'],
			'allocationEstimatedCompletionDate' => $schedule['estimatedCompletionDate'],
			'allocationRevision'                => self::allocation_revision( $r ),
			'number'                            => (int) $r['number'],
			'locality'                          => $r['locality'],
			'territoryType'                     => self::stored_territory_type( $r ),
			'coordinates'                       => $geometry['coordinates'],
			'highlightedRoads'                  => $geometry['highlightedRoads'],
			'status'                            => $r['status'],
			'isException'                       => (bool) $r['is_exception'],
			'boundariesDrawn'                   => (bool) ( $r['boundaries_drawn'] ?? false ),
			'exceptionReason'                   => $private['exceptionReason'],
			'notes'                             => $private['notes'],
			'createdAt'                         => $r['created_at'],
			'updatedAt'                         => $r['updated_at'],
		); }
	/**
	 * Shape a territory summary for REST output.
	 *
	 * @param array<string,mixed> $r Territory row.
	 * @return array<string,mixed> Territory summary.
	 */
	private static function shape_summary( array $r ): array {
		$schedule = self::projected_allocation_schedule( $r );
		return array(
			'id'                                => $r['id'],
			'groupId'                           => self::stored_group_id( $r ),
			'allocationType'                    => self::stored_allocation_type( $r ),
			'allocationGroupId'                 => self::stored_allocation_group_id( $r ),
			'allocationPurpose'                 => self::stored_allocation_purpose( $r ),
			'allocationAssignedDate'            => $schedule['assignedDate'],
			'allocationEstimatedCompletionDate' => $schedule['estimatedCompletionDate'],
			'allocationRevision'                => self::allocation_revision( $r ),
			'number'                            => (int) $r['number'],
			'locality'                          => $r['locality'],
			'territoryType'                     => self::stored_territory_type( $r ),
			'status'                            => $r['status'],
			'isException'                       => (bool) $r['is_exception'],
			'boundariesDrawn'                   => (bool) ( $r['boundaries_drawn'] ?? false ),
			'createdAt'                         => $r['created_at'],
			'updatedAt'                         => $r['updated_at'],
		); }

	/**
	 * Shape a minimized assigned-card list item.
	 *
	 * @param array<string,mixed> $r Joined assignment row.
	 * @return array<string,mixed> Assigned-card summary.
	 */
	private static function shape_assigned_card_summary( array $r ): array {
		return array(
			'assignmentId'      => (string) $r['assignment_id'],
			'territoryId'       => (string) $r['territory_id'],
			'groupId'           => (int) $r['group_id'],
			'allocationPurpose' => self::stored_allocation_purpose( $r ),
			'groupLabel'        => (string) $r['group_label'],
			'number'            => (int) $r['territory_number'],
			'locality'          => (string) $r['territory_locality'],
			'territoryType'     => self::stored_territory_type( $r ),
			'assigneeType'      => (string) $r['assignee_type'],
			'serviceYear'       => (string) $r['service_year'],
			'dateAssigned'      => (string) $r['date_assigned'],
		);
	}

	/**
	 * Shape a read-only assigned territory card.
	 *
	 * Private notes, exception details, assignment history, and edit metadata
	 * are intentionally absent from this assignment-holder projection.
	 *
	 * @param array<string,mixed> $r Joined territory and assignment row.
	 * @return array<string,mixed> Read-only territory-card detail.
	 */
	private static function shape_assigned_card( array $r ): array {
		$geometry = self::geometry_from_row( $r );
		return array(
			'assignmentId'      => (string) $r['assignment_id'],
			'territoryId'       => (string) $r['id'],
			'groupId'           => (int) $r['assignment_group_id'],
			'allocationPurpose' => self::stored_allocation_purpose( $r ),
			'groupLabel'        => (string) $r['group_label'],
			'number'            => (int) $r['number'],
			'locality'          => (string) $r['locality'],
			'territoryType'     => self::stored_territory_type( $r ),
			'assigneeType'      => (string) $r['assignee_type'],
			'serviceYear'       => (string) $r['service_year'],
			'dateAssigned'      => (string) $r['date_assigned'],
			'coordinates'       => $geometry['coordinates'],
			'highlightedRoads'  => $geometry['highlightedRoads'],
		);
	}

	/**
	 * Require the narrow assignment-holder access contract.
	 *
	 * @throws Domain_Error When the current account is not an eligible holder.
	 */
	private static function require_assigned_cards_access(): void {
		$permission = self::assigned_cards_permission();
		if ( is_wp_error( $permission ) ) {
			throw new Domain_Error(
				'You do not have permission to view assigned territory cards.',
				403,
				'forbidden'
			);
		}
	}

	/**
	 * Shape a territory assignment for REST output.
	 *
	 * @param array<string,mixed> $r Joined assignment row.
	 * @return array<string,mixed> Assignment projection.
	 */
	private static function shape_assignment( array $r ): array {
		$shaped         = array(
			'id'                => $r['id'],
			'territoryId'       => $r['territory_id'],
			'groupId'           => (int) $r['group_id'],
			'allocationPurpose' => self::stored_allocation_purpose( $r ),
			'territoryNumber'   => (int) $r['territory_number'],
			'territoryLocality' => $r['territory_locality'],
			'territoryType'     => self::stored_territory_type( $r ),
			'assigneeType'      => (string) ( $r['assignee_type'] ?? 'overseer' ),
			'overseerUserId'    => null === ( $r['overseer_user_id'] ?? null ) ? null : (int) $r['overseer_user_id'],
			'overseerName'      => $r['overseer_name'],
			'serviceYear'       => $r['service_year'],
			'dateAssigned'      => $r['date_assigned'],
			'dateCompleted'     => $r['date_completed'],
			'createdAt'         => $r['created_at'],
			'updatedAt'         => $r['updated_at'],
		);
		$participant_id = null === ( $r['participant_id'] ?? null ) || '' === (string) $r['participant_id'] ? null : (string) $r['participant_id'];
		if ( null !== $participant_id ) {
			$shaped['participantId'] = $participant_id;
		}
		return $shaped;
	}
}
