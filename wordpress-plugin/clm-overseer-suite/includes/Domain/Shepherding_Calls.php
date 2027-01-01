<?php
/**
 * Shepherding calls: who visits which household, and when.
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
 * Shepherding calls. In WordPress only accounts holding
 * clm_manage_shepherding (the Coordinator role; roles fix their
 * capabilities, so no one else holds it) manage them. Since 0.1.235 every
 * current active elder may also read, add and change calls from a connected
 * phone or the web app (Mobile runs those through as_mobile_device()), but
 * never a call that visits him, and only the Coordinator deletes a call.
 *
 * A call names a visit date or none (Date TBD), one to MAX_HOUSEHOLDS visited
 * publishers (any who have not left by that date, or today when TBD; the
 * first is the primary publisher older clients read), a status, and exactly
 * two visiting brothers when its visitor list is sent: active elders or
 * ministerial servants, at least one of them an elder (calls saved before
 * 0.1.232 may keep one to six). The visitors' eligibility is checked only
 * when the date or the visitor list changes, so a past call of an elder who
 * later stepped down can still be marked completed; the household is never
 * one of the visitors, checked on every save. A call with no date can only be
 * planned or postponed (400 date_required). A visit date must lie in the
 * window the screens list (DEFAULT_PAST_DAYS before to DEFAULT_FUTURE_DAYS
 * after the congregation's today) when a call is added or its date changes,
 * so no dated call is ever saved where no screen can reach it; Date TBD calls
 * are listed only to clients that ask for them (undated=1), since older
 * clients cannot read a call with no date.
 * Notes are encrypted bound to the call id with no group and are returned
 * only in the managing bundle. Each visiting brother sees his own coming
 * planned or postponed visits, without notes, through GET /assignments; the
 * household sees nothing (an elder's bundle leaves out the calls that visit
 * him, and he cannot save one). Every write increases the call's row version, and a change or
 * removal must name the version it read (409 stale_row otherwise). Contract:
 * contracts/fixtures/mobile-shepherding-v1.json.
 */
final class Shepherding_Calls {
	public const STATUS_PLANNED   = 'planned';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_POSTPONED = 'postponed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUSES         = array( self::STATUS_PLANNED, self::STATUS_COMPLETED, self::STATUS_POSTPONED, self::STATUS_CANCELLED );

	/** Statuses a visiting brother sees on his Overview. */
	public const OVERVIEW_STATUSES = array( self::STATUS_PLANNED, self::STATUS_POSTPONED );

	/** Statuses a call with no date (Date TBD) may have. */
	public const UNDATED_STATUSES = array( self::STATUS_PLANNED, self::STATUS_POSTPONED );

	public const MAX_RANGE_DAYS      = 550;
	public const DEFAULT_PAST_DAYS   = 365;
	public const DEFAULT_FUTURE_DAYS = 180;
	public const MAX_CALLS           = 800;
	public const MIN_VISITORS        = 2;
	public const MAX_VISITORS        = 2;
	public const MAX_STORED_VISITORS = 6;
	public const MAX_HOUSEHOLDS      = 20;
	/** Longest householdName: older clients drop a call whose name is longer than 201. */
	public const HOUSEHOLD_NAME_MAX  = 200;
	public const NOTES_MAX           = 4000;
	public const OVERVIEW_MAX_VISITS = 20;
	/** A publisher last visited more than this many months ago is due for a visit. */
	public const DUE_AFTER_MONTHS = 12;

	/** Keys a saved call may carry. */
	public const SAVE_KEYS = array( 'id', 'rowVersion', 'visitDate', 'householdParticipantId', 'householdParticipantIds', 'status', 'visitorParticipantIds', 'notes' );

	/** Keys of a request to skip a publisher who is due, or to undo that. */
	public const SKIP_KEYS = array( 'skip', 'skippedUntil' );

	private const NOTES_PURPOSE   = 'shepherding.notes';
	private const MAX_PEOPLE      = 2000;
	private const MAX_ROW_VERSION = 4294967295;

	/**
	 * Authenticated elder mobile device id inside as_mobile_device().
	 *
	 * @var ?string
	 */
	private static ?string $authorized_device_id = null;

	/**
	 * The elder's own publisher id inside as_mobile_device(): calls that visit
	 * him or his Emergency family (own_ids()) are left out of his bundle and
	 * refused on save.
	 *
	 * @var ?string
	 */
	private static ?string $authorized_participant_id = null;

	/**
	 * Run a Shepherding bundle or overview read, call save or skip for a verified current active
	 * elder's mobile device (checked by the caller under the access lock). The
	 * bundle leaves out the calls that visit $participant_id or his Emergency
	 * family and says canDelete false; a save that would touch such a call is
	 * refused.
	 * Deletion always still requires the Coordinator capability.
	 *
	 * @template T
	 * @param string        $device_id      Authenticated mobile device id.
	 * @param string        $participant_id The elder's own publisher id.
	 * @param callable(): T $operation      Operation to run while authorized.
	 * @return T The callback return value.
	 * @throws \InvalidArgumentException When an id is empty.
	 */
	public static function as_mobile_device( string $device_id, string $participant_id, callable $operation ): mixed {
		if ( '' === $device_id || '' === $participant_id ) {
			throw new \InvalidArgumentException( 'A mobile device ID and publisher ID are required.' );
		}
		$previous_device                 = self::$authorized_device_id;
		$previous_participant            = self::$authorized_participant_id;
		self::$authorized_device_id      = $device_id;
		self::$authorized_participant_id = $participant_id;
		try {
			return $operation();
		} finally {
			self::$authorized_device_id      = $previous_device;
			self::$authorized_participant_id = $previous_participant;
		}
	}

	/**
	 * Whether the current user may open the WordPress Shepherding screen:
	 * Coordinators manage both shepherding calls and Service Overseer group
	 * visits; Service Overseers manage group visits alone.
	 */
	public static function screen_permission(): bool|\WP_Error {
		if ( true === Access::permission( Capabilities::MANAGE_SHEPHERDING ) ) {
			return true;
		}
		if ( Group_Visits::can_manage_current_user() ) {
			return true;
		}
		return new \WP_Error(
			'clm_shepherding_forbidden',
			__( 'Only the Coordinator or Service Overseer can open Shepherding.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The calls from $from to $to with their visitors and notes, plus the
	 * households and brothers that can be picked. Calls with no date (Date
	 * TBD) are added only when $undated_input is exactly '1': clients from
	 * before 0.1.232 cannot read a call with no date (an iPhone/iPad page
	 * fails the whole list), and they never send it.
	 *
	 * @param mixed $from_input    First date (Y-m-d), 365 days before today when absent.
	 * @param mixed $to_input      Last date (Y-m-d), 180 days after today when absent.
	 * @param mixed $undated_input '1' to include the Date TBD calls too.
	 * @return array<string,mixed> The bundle in the contract shape.
	 * @throws Domain_Error When the range is invalid or holds too many calls.
	 */
	public static function bundle( mixed $from_input = null, mixed $to_input = null, mixed $undated_input = null ): array {
		$include_undated = '1' === $undated_input;
		self::require_manager();
		$can_delete = null === self::$authorized_device_id
			&& true === Access::refresh_current_user_permission( Capabilities::MANAGE_SHEPHERDING );
		return Db::read_snapshot(
			static function () use ( $from_input, $to_input, $include_undated, $can_delete ): array {
				$today         = Input::today();
				[ $from, $to ] = self::range( $from_input, $to_input, $today );
				$rows          = self::call_rows_between( $from, $to, $include_undated );
				$call_ids      = self::row_ids( $rows );
				$calls_by_id   = array_combine( $call_ids, $rows );
				$households    = self::households_for( $call_ids, $calls_by_id );
				$own_ids       = self::own_ids();
				$choices       = self::households( $today );
				if ( array() !== $own_ids ) {
					// The visited household never sees the call: an elder's own and his family's calls stay out.
					$rows     = array_values(
						array_filter(
							$rows,
							static fn( array $row ): bool => ! self::call_visits( $households[ (string) $row['id'] ] ?? array(), $row, $own_ids )
						)
					);
					$call_ids = self::row_ids( $rows );
					$choices  = array_values( array_filter( $choices, static fn( array $person ): bool => ! in_array( $person['id'], $own_ids, true ) ) );
				}
				$visitors = self::visitors_for( $call_ids );
				return array(
					'today'      => $today,
					'from'       => $from,
					'to'         => $to,
					'canDelete'  => $can_delete,
					'calls'      => array_map(
						static function ( array $row ) use ( $visitors, $households ): array {
							$id = (string) $row['id'];
							return self::shape_call(
								$row,
								$visitors[ $id ] ?? array(),
								$households[ $id ] ?? array()
							);
						},
						$rows
					),
					'households' => $choices,
					'visitors'   => self::visitor_choices( $today ),
				);
			}
		);
	}

	/**
	 * When each current publisher was last visited, for the overview beside
	 * the calls (since 0.1.323). The same people may read it as the calls,
	 * checked the same way, and it never holds notes or who went.
	 *
	 * A visit counts for every publisher of a completed call with a date up
	 * to today, however old. A planned call still to come (or with no date)
	 * is only shown as planned. A publisher is due when the last visit was
	 * more than DUE_AFTER_MONTHS months ago, and also when no visit is
	 * recorded; lastVisitDate tells the two apart. Whoever would be due but
	 * is skipped (set_skip()) is not due until the day after skippedUntil;
	 * skippedUntil is null for everybody else, also when a completed call has
	 * since made a skip needless. Those due come first, then those skipped,
	 * in each no record and the oldest visits first. skipUntil is the day a
	 * publisher skipped today is skipped until.
	 *
	 * An elder on a phone or the web app is left out with his Emergency
	 * family, and a call that visits any of them counts for nobody, so the
	 * answer never says that such a call exists.
	 *
	 * @return array{today:string,dueAfterMonths:int,ownFamilyLeftOut:bool,skipUntil:string,publishers:list<array{id:string,displayName:string,firstName:string,lastName:string,groupName:string,lastVisitDate:?string,due:bool,skippedUntil:?string,visitPlanned:bool,plannedVisitDate:?string}>}
	 */
	public static function overview(): array {
		self::require_manager();
		return Db::read_snapshot(
			static function (): array {
				$today      = Input::today();
				$own_ids    = self::own_ids();
				$people     = self::overview_people( $today, $own_ids );
				$visits     = self::last_visits( $today, $own_ids );
				$skips      = self::skips( $today );
				$publishers = array();
				foreach ( $people as $row ) {
					$id           = (string) $row['id'];
					$last         = $visits[ $id ]['last'] ?? null;
					$due          = self::visit_due( $last, $today );
					$skipped      = $due ? ( $skips[ $id ]['until'] ?? null ) : null;
					$publishers[] = array(
						'id'               => $id,
						'displayName'      => self::full_name( $row ),
						'firstName'        => (string) ( $row['first_name'] ?? '' ),
						'lastName'         => (string) ( $row['last_name'] ?? '' ),
						'groupName'        => (string) ( $row['group_label'] ?? '' ),
						'lastVisitDate'    => $last,
						'due'              => $due && null === $skipped,
						'skippedUntil'     => $skipped,
						'visitPlanned'     => $visits[ $id ]['planned'] ?? false,
						'plannedVisitDate' => $visits[ $id ]['next'] ?? null,
					);
				}
				// Stable: people with the same date (or none) keep the order by surname.
				// Whoever is neither due nor skipped was visited later than all of those.
				usort( $publishers, static fn( array $a, array $b ): int => array( $b['due'], (string) $a['lastVisitDate'] ) <=> array( $a['due'], (string) $b['lastVisitDate'] ) );
				return array(
					'today'            => $today,
					'dueAfterMonths'   => self::DUE_AFTER_MONTHS,
					'ownFamilyLeftOut' => null !== self::$authorized_participant_id,
					'skipUntil'        => self::skip_until( $today ),
					'publishers'       => $publishers,
				);
			}
		);
	}

	/**
	 * Skip a publisher who is due for DUE_AFTER_MONTHS months, or undo that
	 * (since 0.1.323). The same people may do it as read overview(), and only
	 * for a publisher overview() lists for them. One answer for the whole
	 * congregation; it never writes or stands for a visit.
	 *
	 * The day named (skippedUntil) is the one the person was shown: skipUntil
	 * when skipping, the publisher's skippedUntil when undoing. A request that
	 * finds its result already there (a second elder, or an answer that was
	 * lost) changes nothing and succeeds; one that no longer fits is refused.
	 *
	 * @param string              $participant_id Publisher id.
	 * @param array<string,mixed> $input          Request body (SKIP_KEYS).
	 * @return array<string,mixed> The overview after it.
	 * @throws Domain_Error When the publisher is not listed (404 not_found), is not due, or is skipped until another day (409 stale_row).
	 */
	public static function set_skip( string $participant_id, array $input ): array {
		Input::assert_exact_keys( $input, self::SKIP_KEYS, 'request' );
		$id    = Input::id( $participant_id, 'participantId' );
		$skip  = Input::boolean( $input['skip'] ?? null, 'skip' );
		$until = (string) Input::date( $input['skippedUntil'] ?? null, 'skippedUntil' );
		return Access::with_provisioning_lock(
			static function () use ( $id, $skip, $until ): array {
				Db::transaction(
					static function () use ( $id, $skip, $until ): void {
						// Authorizes as every read of the list, and holds only whom this caller may see.
						$overview = self::overview();
						$person   = array_column( $overview['publishers'], null, 'id' )[ $id ] ?? null;
						if ( null === $person ) {
							throw new Domain_Error( 'That publisher is no longer listed.', 404, 'not_found' );
						}
						$stored = self::skips( $overview['today'] )[ $id ] ?? null;
						if ( ( $stored['until'] ?? null ) === ( $skip ? $until : null ) ) {
							return;
						}
						if ( $skip ? ( ! $person['due'] || $until !== $overview['skipUntil'] ) : $stored['until'] !== $until ) {
							throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
						}
						if ( $skip ) {
							self::add_skip( $id, $until, $overview['today'] );
						} else {
							self::remove_skip( $id );
							self::audit_skip( 'shepherding.visit_skip_undo', $stored['id'] );
						}
					}
				);
				return self::overview();
			}
		);
	}

	/**
	 * Store a skip inside the caller's transaction, in place of one that is over.
	 *
	 * @param string $participant_id Publisher id.
	 * @param string $until          Last day of the skip.
	 * @param string $today          The congregation's today.
	 */
	private static function add_skip( string $participant_id, string $until, string $today ): void {
		global $wpdb;
		// Locks the publisher, so a skip is never left behind by a deletion at the same moment.
		self::assert_households( array( $participant_id ), $today );
		self::remove_skip( $participant_id );
		$skip_id = Input::uuid();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'shepherding_visit_skips' ),
				array(
					'id'             => $skip_id,
					'participant_id' => $participant_id,
					'skipped_until'  => $until,
					'created_by'     => self::actor(),
					'created_at'     => Input::now(),
				)
			),
			'The publisher could not be skipped.'
		);
		self::audit_skip( 'shepherding.visit_skip', $skip_id );
	}

	/**
	 * Remove a publisher's skip inside the caller's transaction: undone, over,
	 * or because the publisher's record is deleted.
	 *
	 * @param string $participant_id Publisher id.
	 */
	public static function remove_skip( string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$removed = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE participant_id = %s', Tables::name( 'shepherding_visit_skips' ), $participant_id )
		);
		Db::assert_write( false === $removed ? false : (int) $removed, 'The skipped visit could not be removed.' );
	}

	/**
	 * Delete the skips that are over (daily job).
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_skips(): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE skipped_until < %s', Tables::name( 'shepherding_visit_skips' ), Input::today() )
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Old skipped visits could not be removed.' );
		}
	}

	/**
	 * Audit a skip or its undoing by the row's own id: never who was skipped, or until when.
	 *
	 * @param string $action  Audit action.
	 * @param string $skip_id Skip row id.
	 */
	private static function audit_skip( string $action, string $skip_id ): void {
		Security::require_audit(
			$action,
			'shepherding_visit_skip',
			$skip_id,
			null,
			'success',
			null === self::$authorized_device_id ? array() : array( 'deviceId' => self::$authorized_device_id )
		);
	}

	/**
	 * The skips in force, by publisher.
	 *
	 * @param string $today The congregation's today.
	 * @return array<string,array{id:string,until:string}>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function skips( string $today ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, participant_id, skipped_until FROM %i WHERE skipped_until >= %s', Tables::name( 'shepherding_visit_skips' ), $today ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The skipped visits could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['participant_id'] ] = array(
				'id'    => (string) $row['id'],
				'until' => (string) $row['skipped_until'],
			);
		}
		return $out;
	}

	/**
	 * The last day of a skip made today: the same day DUE_AFTER_MONTHS later,
	 * or the end of a shorter month.
	 *
	 * @param string $today The congregation's today (Y-m-d).
	 */
	private static function skip_until( string $today ): string {
		$month = 12 * (int) substr( $today, 0, 4 ) + (int) substr( $today, 5, 2 ) - 1 + self::DUE_AFTER_MONTHS;
		$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01', intdiv( $month, 12 ), $month % 12 + 1 ), new \DateTimeZone( 'UTC' ) );
		return $first->format( 'Y-m-' ) . sprintf( '%02d', min( (int) substr( $today, 8, 2 ), (int) $first->format( 't' ) ) );
	}

	/**
	 * Whether a publisher is due for a visit: nothing recorded, or the last
	 * visit more than DUE_AFTER_MONTHS calendar months ago. Exactly that many
	 * months ago is not due yet; after a visit on 29 February the months are
	 * over at the end of the shorter month.
	 *
	 * @param string|null $last  Last visit (Y-m-d), null when none is recorded.
	 * @param string      $today The congregation's today (Y-m-d).
	 */
	private static function visit_due( ?string $last, string $today ): bool {
		if ( null === $last ) {
			return true;
		}
		$month    = 12 * (int) substr( $last, 0, 4 ) + (int) substr( $last, 5, 2 ) - 1 + self::DUE_AFTER_MONTHS;
		$last_day = sprintf( '%04d-%02d-%s', intdiv( $month, 12 ), $month % 12 + 1, substr( $last, 8, 2 ) );
		// Compared as text, so a day the month does not have (29 February) still falls before the next month.
		return $today > $last_day;
	}

	/**
	 * Publishers in the congregation now (active and not left), by surname;
	 * for an elder's own phone, without him and his Emergency family.
	 *
	 * @param string   $today   The congregation's today.
	 * @param string[] $own_ids own_ids().
	 * @phpstan-param list<string> $own_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the list cannot be read safely.
	 * @throws Domain_Error When there are too many to list.
	 */
	private static function overview_people( string $today, array $own_ids ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.first_name, p.last_name, g.label AS group_label
				 FROM %i p
				 LEFT JOIN %i g ON g.id = p.group_id
				 WHERE p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name, p.first_name, p.id
				 LIMIT %d',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$today,
				self::MAX_PEOPLE + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The publishers could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_PEOPLE ) {
			throw new Domain_Error( 'There are too many publishers to list.', 413, 'too_many_people' );
		}
		return array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => ! in_array( (string) $row['id'], $own_ids, true )
			)
		);
	}

	/**
	 * The last completed visit and the next planned one of everyone visited,
	 * read in one query over all calls. A call with no rows of its own in
	 * shepherding_call_households counts for its primary publisher, as in
	 * households_for().
	 *
	 * @param string   $today   The congregation's today.
	 * @param string[] $own_ids own_ids(): whose calls are left out.
	 * @phpstan-param list<string> $own_ids
	 * @return array<string,array{last:?string,planned:bool,next:?string}>
	 * @throws \RuntimeException When the calls cannot be read safely.
	 */
	private static function last_visits( string $today, array $own_ids ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $own_ids ), '%s' ) );
		$own   = array() === $own_ids
			? ''
			: " AND c.household_participant_id NOT IN ($marks) AND NOT EXISTS (SELECT 1 FROM %i own WHERE own.call_id = c.id AND own.participant_id IN ($marks))";
		$args  = array(
			$today,
			$today,
			Tables::name( 'shepherding_calls' ),
			Tables::name( 'shepherding_call_households' ),
			$today,
			$today,
		);
		if ( array() !== $own_ids ) {
			array_push( $args, ...$own_ids, ...array( Tables::name( 'shepherding_call_households' ) ), ...$own_ids );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $own is a fixed fragment with generated %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(h.participant_id, c.household_participant_id) AS visited_id,
				   MAX(CASE WHEN c.status = 'completed' AND c.visit_date <= %s THEN c.visit_date END) AS last_visit_date,
				   MIN(CASE WHEN c.status = 'planned' AND c.visit_date >= %s THEN c.visit_date END) AS next_visit_date,
				   MAX(CASE WHEN c.status = 'planned' THEN 1 ELSE 0 END) AS visit_planned
				 FROM %i c
				 LEFT JOIN %i h ON h.call_id = c.id
				 WHERE ((c.status = 'completed' AND c.visit_date <= %s)
				   OR (c.status = 'planned' AND (c.visit_date IS NULL OR c.visit_date >= %s))){$own}
				 GROUP BY COALESCE(h.participant_id, c.household_participant_id)",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The last visits could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$last                               = (string) ( $row['last_visit_date'] ?? '' );
			$next                               = (string) ( $row['next_visit_date'] ?? '' );
			$out[ (string) $row['visited_id'] ] = array(
				'last'    => '' === $last ? null : $last,
				'planned' => 1 === (int) $row['visit_planned'],
				'next'    => '' === $next ? null : $next,
			);
		}
		return $out;
	}

	/**
	 * Add a call, or change one (id and rowVersion given). An absent key keeps
	 * the stored value; notes sent as null or '' clears them.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved call.
	 */
	public static function save( array $input ): array {
		Input::assert_exact_keys( $input, self::SAVE_KEYS, 'call' );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				self::require_manager();
				$value = $input['id'] ?? null;
				$id    = null === $value || '' === $value ? null : Input::id( $value, 'id' );
				$id    = Db::transaction(
					static fn(): string => null === $id ? self::create( $input ) : self::update( $id, $input )
				);
				$row   = self::call_row( $id, false );
				if ( null === $row ) {
					throw new \RuntimeException( 'The saved shepherding call could not be read back.' );
				}
				return self::shape_call(
					$row,
					self::visitors_for( array( $id ) )[ $id ] ?? array(),
					self::households_for( array( $id ), array( $id => $row ) )[ $id ] ?? array()
				);
			}
		);
	}

	/**
	 * Delete a call and its visitor list.
	 *
	 * @param string              $id    Call id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 */
	public static function delete( string $id, array $input ): void {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'rowVersion' ), 'request' );
		$id = Input::id( $id, 'id' );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $input ): void {
				self::require_coordinator();
				Db::transaction(
					static function () use ( $wpdb, $id, $input ): void {
						$row = self::call_row( $id, true );
						if ( null === $row ) {
							throw new Domain_Error( 'That shepherding call no longer exists.', 404, 'not_found' );
						}
						self::assert_row_version( $row, $input );
						Db::clear_error();
						$removed_households = $wpdb->query(
							$wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Tables::name( 'shepherding_call_households' ), $id )
						);
						Db::assert_write( false === $removed_households ? false : (int) $removed_households, 'The shepherding call could not be removed.' );
						Db::clear_error();
						$removed = $wpdb->query(
							$wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Tables::name( 'shepherding_call_visitors' ), $id )
						);
						Db::assert_write( false === $removed ? false : (int) $removed, 'The shepherding call could not be removed.' );
						Db::assert_write(
							$wpdb->delete( Tables::name( 'shepherding_calls' ), array( 'id' => $id ), array( '%s' ) ),
							'The shepherding call could not be removed.'
						);
						Security::require_audit( 'shepherding.call_delete', 'shepherding_call', $id );
					}
				);
			}
		);
	}

	/**
	 * A visiting brother's coming planned or postponed visits for his
	 * Overview: at most OVERVIEW_MAX_VISITS, never the notes or the
	 * household's id. The caller has authorized the brother; every read here
	 * is bounded.
	 *
	 * Visits with no date (Date TBD) are added only with $include_undated
	 * (GET /assignments with undated=1): Android before 0.65.0 and
	 * iPhone/iPad pages from before 0.1.232 cannot read a visit with no date.
	 * With them, the limit keeps the dated visits first (a long list of Date
	 * TBD calls never pushes out a visit that has a date), and the list is
	 * then shown Date TBD first, then by date and id.
	 *
	 * @param string $participant_id  The visiting brother.
	 * @param string $today           The congregation's today (Y-m-d).
	 * @param string $to              Last date to include (Y-m-d).
	 * @param bool   $include_undated Whether to add the visits with no date.
	 * @return list<array{id:string,visitDate:?string,status:string,householdName:string,otherVisitors:list<string>}>
	 * @throws \RuntimeException When the visits cannot be read safely.
	 */
	public static function visits_for_visitor( string $participant_id, string $today, string $to, bool $include_undated = false ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$today          = (string) Input::date( $today, 'today' );
		$to             = (string) Input::date( $to, 'to' );
		if ( $to < $today ) {
			return array();
		}
		Db::clear_error();
		// The dated visits come first under the limit; Date TBD visits fill what is left.
		$query = $include_undated
			? $wpdb->prepare(
				"SELECT c.id, c.visit_date, c.status, c.household_participant_id, p.first_name, p.last_name
				 FROM %i v
				 INNER JOIN %i c ON c.id = v.call_id
				 LEFT JOIN %i p ON p.id = c.household_participant_id
				 WHERE v.participant_id = %s AND c.status IN ('planned','postponed') AND (c.visit_date IS NULL OR c.visit_date BETWEEN %s AND %s)
				 ORDER BY (c.visit_date IS NULL), c.visit_date, c.id
				 LIMIT %d",
				Tables::name( 'shepherding_call_visitors' ),
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$participant_id,
				$today,
				$to,
				self::OVERVIEW_MAX_VISITS
			)
			: $wpdb->prepare(
				"SELECT c.id, c.visit_date, c.status, c.household_participant_id, p.first_name, p.last_name
				 FROM %i v
				 INNER JOIN %i c ON c.id = v.call_id
				 LEFT JOIN %i p ON p.id = c.household_participant_id
				 WHERE v.participant_id = %s AND c.status IN ('planned','postponed') AND c.visit_date BETWEEN %s AND %s
				 ORDER BY c.visit_date, c.id
				 LIMIT %d",
				Tables::name( 'shepherding_call_visitors' ),
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$participant_id,
				$today,
				$to,
				self::OVERVIEW_MAX_VISITS
			);
		$rows  = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches are prepared above.
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Shepherding visits could not be read safely.' );
		}
		// Shown Date TBD first (by id), then by date and id: both keep the query's order.
		$undated_rows = array();
		$dated_rows   = array();
		foreach ( $rows as $row ) {
			if ( null === ( $row['visit_date'] ?? null ) || '' === (string) $row['visit_date'] ) {
				$undated_rows[] = $row;
			} else {
				$dated_rows[] = $row;
			}
		}
		$rows        = array_merge( $undated_rows, $dated_rows );
		$call_ids    = self::row_ids( $rows );
		$calls_by_id = array_combine( $call_ids, $rows );
		$visitors    = self::visitors_for( $call_ids );
		$households  = self::households_for( $call_ids, $calls_by_id );
		$out         = array();
		foreach ( $rows as $row ) {
			$call_id = (string) $row['id'];
			$others  = array();
			foreach ( $visitors[ $call_id ] ?? array() as $visitor ) {
				if ( $visitor['participantId'] !== $participant_id ) {
					$others[] = $visitor['name'];
				}
			}
			$visit_date = null === ( $row['visit_date'] ?? null ) || '' === (string) $row['visit_date']
				? null
				: (string) $row['visit_date'];
			$out[]      = array(
				'id'            => $call_id,
				'visitDate'     => $visit_date,
				'status'        => (string) $row['status'],
				'householdName' => self::households_summary( $households[ $call_id ] ?? array(), $row ),
				'otherVisitors' => $others,
			);
		}
		return $out;
	}

	/**
	 * Insert a new call inside the caller's transaction.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return string The new call id.
	 * @throws Domain_Error When a value is missing or invalid.
	 */
	private static function create( array $input ): string {
		global $wpdb;
		if ( array_key_exists( 'rowVersion', $input ) && null !== $input['rowVersion'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
		$date       = self::nullable_date( $input['visitDate'] ?? null );
		$households = self::household_ids( $input );
		$status     = array_key_exists( 'status', $input ) ? self::status( $input['status'] ) : self::STATUS_PLANNED;
		$visitors   = self::visitor_ids( $input['visitorParticipantIds'] ?? null );
		$notes      = self::notes( $input['notes'] ?? null );
		self::assert_not_own_call( $households, self::own_ids() );
		self::assert_date_for_status( $date, $status );
		if ( null !== $date ) {
			self::assert_date_in_window( $date );
		}
		$check_date = $date ?? Input::today();
		self::assert_households( $households, $check_date );
		self::assert_visitors( $visitors, $households, $check_date );
		self::assert_room();
		$id   = Input::uuid();
		$now  = Input::now();
		$user = self::actor();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'shepherding_calls' ),
				array(
					'id'                       => $id,
					'visit_date'               => $date,
					'household_participant_id' => $households[0],
					'status'                   => $status,
					'notes_encrypted'          => self::encrypt_notes( $notes, $id ),
					'row_version'              => 1,
					'created_by'               => $user,
					'updated_by'               => $user,
					'created_at'               => $now,
					'updated_at'               => $now,
				)
			),
			'The shepherding call could not be saved.'
		);
		self::write_households( $id, $households );
		self::write_visitors( $id, $visitors );
		$audit_meta = array( 'count' => count( $visitors ) );
		if ( null !== self::$authorized_device_id ) {
			$audit_meta['deviceId'] = self::$authorized_device_id;
		}
		Security::require_audit( 'shepherding.call_create', 'shepherding_call', $id, null, 'success', $audit_meta );
		return $id;
	}

	/**
	 * Change a stored call inside the caller's transaction.
	 *
	 * @param string              $id    Call id.
	 * @param array<string,mixed> $input Request body.
	 * @return string The call id.
	 * @throws Domain_Error When the call is gone, stale, or a value is invalid.
	 */
	private static function update( string $id, array $input ): string {
		global $wpdb;
		$row = self::call_row( $id, true );
		if ( null === $row ) {
			throw new Domain_Error( 'That shepherding call no longer exists.', 404, 'not_found' );
		}
		$stored_households = self::households_for( array( $id ), array( $id => $row ) )[ $id ] ?? array();
		$own_ids           = self::own_ids();
		if ( self::call_visits( $stored_households, $row, $own_ids ) ) {
			self::refuse_own_call();
		}
		self::assert_row_version( $row, $input );
		$stored_visitors = array_map(
			static fn( array $visitor ): string => $visitor['participantId'],
			self::visitors_for( array( $id ) )[ $id ] ?? array()
		);
		// The stored primary first: a save that leaves the publishers alone keeps him primary.
		$stored_households  = self::primary_first(
			array_map(
				static fn( array $person ): string => $person['participantId'],
				$stored_households
			),
			(string) ( $row['household_participant_id'] ?? '' )
		);
		$stored_date        = null === ( $row['visit_date'] ?? null ) || '' === (string) $row['visit_date'] ? null : (string) $row['visit_date'];
		$date               = array_key_exists( 'visitDate', $input ) ? self::nullable_date( $input['visitDate'] ) : $stored_date;
		$households_touched = array_key_exists( 'householdParticipantIds', $input ) || array_key_exists( 'householdParticipantId', $input );
		$households         = $households_touched ? self::household_ids( $input ) : $stored_households;
		if ( $households_touched && self::replaces_primary_only( $input, $stored_households ) ) {
			// An older client knows only the primary publisher: it replaces him alone.
			$households = self::with_primary_replaced( $households[0], $stored_households, (string) $row['household_participant_id'] );
		}
		self::assert_not_own_call( $households, $own_ids );
		$visitors_touched = array_key_exists( 'visitorParticipantIds', $input );
		$visitors         = $visitors_touched ? self::visitor_ids( $input['visitorParticipantIds'] ) : $stored_visitors;
		$data             = array(
			'visit_date'               => $date,
			'household_participant_id' => $households[0],
		);
		if ( array_key_exists( 'status', $input ) ) {
			$data['status'] = self::status( $input['status'] );
		}
		self::assert_date_for_status( $date, $data['status'] ?? (string) $row['status'] );
		if ( array_key_exists( 'notes', $input ) ) {
			$data['notes_encrypted'] = self::encrypt_notes( self::notes( $input['notes'] ), $id );
		}
		$date_changed       = $date !== $stored_date;
		$sorted_stored_h    = $stored_households;
		$sorted_requested_h = $households;
		sort( $sorted_stored_h, SORT_STRING );
		sort( $sorted_requested_h, SORT_STRING );
		$households_changed = $sorted_stored_h !== $sorted_requested_h;
		$sorted_stored_v    = $stored_visitors;
		$sorted_requested_v = $visitors;
		sort( $sorted_stored_v, SORT_STRING );
		sort( $sorted_requested_v, SORT_STRING );
		$visitors_changed = $sorted_stored_v !== $sorted_requested_v;
		if ( $date_changed && null !== $date ) {
			self::assert_date_in_window( $date );
		}
		$check_date = $date ?? Input::today();
		// No visited publisher ever sees the call as a visitor, whatever else changes.
		self::assert_household_not_visiting( $households, $visitors );
		if ( $date_changed || $households_changed ) {
			self::assert_households( $households, $check_date );
		}
		if ( $date_changed || $visitors_changed ) {
			self::assert_visitors( $visitors, $households, $check_date );
		}
		if ( $date_changed && null !== $stored_date && ! self::in_default_window( $stored_date ) ) {
			// Moving a call into the window (or making it TBD) adds it to the default count.
			self::assert_room();
		}
		$data['row_version'] = self::next_row_version( $row );
		$data['updated_by']  = self::actor();
		$data['updated_at']  = Input::now();
		Db::assert_write(
			$wpdb->update( Tables::name( 'shepherding_calls' ), $data, array( 'id' => $id ) ),
			'The shepherding call could not be saved.'
		);
		if ( $households_changed || ( $households_touched && array() !== $households ) ) {
			Db::clear_error();
			$removed_h = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Tables::name( 'shepherding_call_households' ), $id )
			);
			Db::assert_write( false === $removed_h ? false : (int) $removed_h, 'The visited publishers could not be saved.' );
			self::write_households( $id, $households );
		}
		if ( $visitors_changed ) {
			Db::clear_error();
			$removed = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Tables::name( 'shepherding_call_visitors' ), $id )
			);
			Db::assert_write( false === $removed ? false : (int) $removed, 'The visiting brothers could not be saved.' );
			self::write_visitors( $id, $visitors );
		}
		$audit_meta = array( 'count' => count( $visitors ) );
		if ( null !== self::$authorized_device_id ) {
			$audit_meta['deviceId'] = self::$authorized_device_id;
		}
		Security::require_audit( 'shepherding.call_update', 'shepherding_call', $id, null, 'success', $audit_meta );
		return $id;
	}

	/**
	 * Store one row per visited publisher.
	 *
	 * @param string   $call_id    Call id.
	 * @param string[] $households Visited publishers.
	 * @phpstan-param list<string> $households
	 */
	private static function write_households( string $call_id, array $households ): void {
		global $wpdb;
		foreach ( $households as $participant_id ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'shepherding_call_households' ),
					array(
						'id'             => Input::uuid(),
						'call_id'        => $call_id,
						'participant_id' => $participant_id,
					)
				),
				'The visited publishers could not be saved.'
			);
		}
	}

	/**
	 * Store one row per visiting brother.
	 *
	 * @param string   $call_id  Call id.
	 * @param string[] $visitors Visiting brothers.
	 * @phpstan-param list<string> $visitors
	 */
	private static function write_visitors( string $call_id, array $visitors ): void {
		global $wpdb;
		foreach ( $visitors as $participant_id ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'shepherding_call_visitors' ),
					array(
						'id'             => Input::uuid(),
						'call_id'        => $call_id,
						'participant_id' => $participant_id,
					)
				),
				'The visiting brothers could not be saved.'
			);
		}
	}

	/**
	 * Require a Coordinator account, read fresh, unless Mobile has already
	 * verified an active elder's device under the access lock.
	 *
	 * @throws Domain_Error When neither holds (403 shepherding_forbidden).
	 */
	private static function require_manager(): void {
		if ( null !== self::$authorized_device_id ) {
			return;
		}
		if ( true !== Access::refresh_current_user_permission( Capabilities::MANAGE_SHEPHERDING ) ) {
			// WordPress (clm/v1) and the Coordinator phone path reach here: only the Coordinator role is accepted.
			throw new Domain_Error( 'Only the Coordinator can manage shepherding calls.', 403, 'shepherding_forbidden' );
		}
	}

	/**
	 * Whether a call visits any of these publishers.
	 *
	 * @param list<array{participantId:string,name:string}> $households The call's visited publishers.
	 * @param array<string,mixed>                           $row        Call row (household_participant_id as fallback).
	 * @param string[]                                      $participant_ids Publisher ids.
	 * @phpstan-param list<string> $participant_ids
	 */
	private static function call_visits( array $households, array $row, array $participant_ids ): bool {
		$visited = array( ...array_column( $households, 'participantId' ), (string) ( $row['household_participant_id'] ?? '' ) );
		return array() !== array_intersect( $participant_ids, $visited );
	}

	/**
	 * Whose calls the elder making this request never sees, adds or changes:
	 * himself and his Emergency family, read fresh. Empty for the Coordinator,
	 * who sees every call. An elder in no family has only himself.
	 *
	 * @return list<string>
	 * @throws \RuntimeException When the family cannot be read safely.
	 */
	private static function own_ids(): array {
		global $wpdb;
		$self_id = self::$authorized_participant_id;
		if ( null === $self_id ) {
			return array();
		}
		Db::clear_error();
		$family = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT other.participant_id FROM %i me INNER JOIN %i other ON other.family_id = me.family_id WHERE me.participant_id = %s',
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_family_members' ),
				$self_id
			)
		);
		if ( Db::has_error() || ! is_array( $family ) ) {
			throw new \RuntimeException( 'The elder\'s family could not be read safely.' );
		}
		return array_values( array_unique( array( $self_id, ...array_map( 'strval', $family ) ) ) );
	}

	/**
	 * Refuse an elder's save when the call would visit him or his family.
	 *
	 * @param string[] $households Visited publishers the call will have.
	 * @param string[] $own_ids    own_ids().
	 * @phpstan-param list<string> $households
	 * @phpstan-param list<string> $own_ids
	 * @throws Domain_Error When one of them is visited (409 shepherding_own_call).
	 */
	private static function assert_not_own_call( array $households, array $own_ids ): void {
		if ( array() !== array_intersect( $own_ids, $households ) ) {
			self::refuse_own_call();
		}
	}

	/**
	 * Refuse a call that visits the elder making the change or his family. A conflict, not
	 * 403: clients read shepherding_forbidden as access lost, while this elder
	 * keeps Shepherding and only this call is not his to arrange.
	 *
	 * @throws Domain_Error Always (409 shepherding_own_call).
	 */
	private static function refuse_own_call(): never {
		throw new Domain_Error( 'Another elder must arrange a call that visits you or your family.', 409, 'shepherding_own_call' );
	}

	/**
	 * Require the Coordinator capability on delete operations.
	 *
	 * @throws Domain_Error When the caller cannot delete shepherding calls (403 shepherding_forbidden).
	 */
	private static function require_coordinator(): void {
		if ( true !== Access::refresh_current_user_permission( Capabilities::MANAGE_SHEPHERDING ) ) {
			throw new Domain_Error( 'Only the Coordinator can delete shepherding calls.', 403, 'shepherding_forbidden' );
		}
	}

	/**
	 * Require all visited publishers to exist and not have left before $date.
	 *
	 * @param string[] $households Visited publishers.
	 * @param string   $date       Visit date or today when TBD.
	 * @phpstan-param list<string> $households
	 * @throws \RuntimeException When publishers cannot be read safely.
	 * @throws Domain_Error When any publisher is unknown or has left.
	 */
	private static function assert_households( array $households, string $date ): void {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $households ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, leave_date FROM %i WHERE id IN ({$in}) ORDER BY id FOR UPDATE",
				Tables::name( 'participants' ),
				...$households
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The household could not be read safely.' );
		}
		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (string) $row['id'] ] = $row;
		}
		foreach ( $households as $participant_id ) {
			if ( ! isset( $by_id[ $participant_id ] ) ) {
				throw new Domain_Error( 'That publisher is no longer listed.', 404, 'household_not_found' );
			}
			$leave = (string) ( $by_id[ $participant_id ]['leave_date'] ?? '' );
			if ( '' !== $leave && $leave < $date ) {
				throw new Domain_Error( 'That publisher has left the congregation by the visit date.', 409, 'household_unavailable' );
			}
		}
	}

	/**
	 * Require visiting brothers who may go on the visit date: active elders or
	 * ministerial servants who have not left by then, at least one an elder,
	 * and none of them among the visited publishers.
	 *
	 * @param string[] $visitors   Visiting brothers.
	 * @param string[] $households Visited publishers.
	 * @param string   $date       Visit date or today when TBD.
	 * @phpstan-param list<string> $visitors
	 * @phpstan-param list<string> $households
	 * @throws \RuntimeException When the brothers cannot be read safely.
	 * @throws Domain_Error When a brother may not go or no elder is listed.
	 */
	private static function assert_visitors( array $visitors, array $households, string $date ): void {
		global $wpdb;
		self::assert_household_not_visiting( $households, $visitors );
		$in = implode( ',', array_fill( 0, count( $visitors ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, gender, active, is_elder, is_ministerial_servant, leave_date FROM %i WHERE id IN ({$in}) ORDER BY id FOR UPDATE",
				Tables::name( 'participants' ),
				...$visitors
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The visiting brothers could not be read safely.' );
		}
		$found = array();
		$elder = false;
		foreach ( $rows as $row ) {
			$leave = (string) ( $row['leave_date'] ?? '' );
			if (
				1 !== (int) $row['active']
				|| 'M' !== (string) $row['gender']
				|| ( 1 !== (int) $row['is_elder'] && 1 !== (int) $row['is_ministerial_servant'] )
				|| ( '' !== $leave && $leave < $date )
			) {
				throw new Domain_Error( 'Each visitor must be an active elder or ministerial servant in the congregation on the visit date.', 409, 'visitor_not_eligible' );
			}
			$found[ (string) $row['id'] ] = true;
			$elder                        = $elder || 1 === (int) $row['is_elder'];
		}
		if ( count( $found ) !== count( $visitors ) ) {
			throw new Domain_Error( 'Each visitor must be an active elder or ministerial servant in the congregation on the visit date.', 409, 'visitor_not_eligible' );
		}
		if ( ! $elder ) {
			throw new Domain_Error( 'At least one visiting brother must be an elder.', 409, 'elder_required' );
		}
	}

	/**
	 * Require no visited publisher to also be listed as a visitor.
	 *
	 * @param string[] $households Visited publishers.
	 * @param string[] $visitors   Visiting brothers.
	 * @phpstan-param list<string> $households
	 * @phpstan-param list<string> $visitors
	 * @throws Domain_Error When any visited publisher is also a visitor.
	 */
	private static function assert_household_not_visiting( array $households, array $visitors ): void {
		if ( array() !== array_intersect( $households, $visitors ) ) {
			throw new Domain_Error( 'A brother cannot be listed to visit his own household.', 409, 'visitor_not_eligible' );
		}
	}

	/**
	 * Require a visit date before a call is marked completed or cancelled: a
	 * call with no date stays planned or postponed, so it never sits finished
	 * at the top of the coming calls and never ages out of every list.
	 *
	 * @param string|null $date   Visit date, null when TBD.
	 * @param string      $status Status the call will have.
	 * @throws Domain_Error When a call with no date would be done or cancelled.
	 */
	private static function assert_date_for_status( ?string $date, string $status ): void {
		if ( null === $date && ! in_array( $status, self::UNDATED_STATUSES, true ) ) {
			throw new Domain_Error( 'Choose the visit date before marking the call done or cancelled.', 400, 'date_required' );
		}
	}

	/**
	 * Require a visit date inside the window the screens list by default, so
	 * a new or moved call can always be seen, changed and deleted.
	 *
	 * @param string $date Visit date.
	 * @throws Domain_Error When the date is outside the window.
	 */
	private static function assert_date_in_window( string $date ): void {
		[ $from, $to ] = self::default_window( Input::today() );
		if ( $date < $from || $date > $to ) {
			throw new Domain_Error( 'Choose a visit date from a year ago to six months from now.', 400, 'date_out_of_range' );
		}
	}

	/**
	 * Keep the default bundle readable: refuse a call when the window the
	 * screens show around today, with every Date TBD call, already holds the
	 * most calls. Every visit date is in that window when it is saved, so the
	 * default bundle never holds more than MAX_CALLS, with or without the
	 * Date TBD calls.
	 *
	 * @throws \RuntimeException When the calls cannot be counted safely.
	 * @throws Domain_Error When there is no room.
	 */
	private static function assert_room(): void {
		global $wpdb;
		[ $from, $to ] = self::default_window( Input::today() );
		Db::clear_error();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE visit_date IS NULL OR visit_date BETWEEN %s AND %s',
				Tables::name( 'shepherding_calls' ),
				$from,
				$to
			)
		);
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'Shepherding calls could not be counted safely.' );
		}
		if ( (int) $count >= self::MAX_CALLS ) {
			throw new Domain_Error( 'There are too many shepherding calls from a year ago to six months from now. Delete old ones first.', 409, 'too_many_calls' );
		}
	}

	/**
	 * Calls in a range, in date order; with $include_undated the Date TBD
	 * calls too, first.
	 *
	 * @param string $from            First date.
	 * @param string $to              Last date.
	 * @param bool   $include_undated Whether to add the calls with no date.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the calls cannot be read safely.
	 * @throws Domain_Error When the range holds too many calls.
	 */
	private static function call_rows_between( string $from, string $to, bool $include_undated ): array {
		global $wpdb;
		Db::clear_error();
		$query = $include_undated
			? $wpdb->prepare(
				'SELECT c.*, p.first_name, p.last_name
				 FROM %i c
				 LEFT JOIN %i p ON p.id = c.household_participant_id
				 WHERE c.visit_date IS NULL OR c.visit_date BETWEEN %s AND %s
				 ORDER BY (c.visit_date IS NOT NULL), c.visit_date, c.id
				 LIMIT %d',
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$from,
				$to,
				self::MAX_CALLS + 1
			)
			: $wpdb->prepare(
				'SELECT c.*, p.first_name, p.last_name
				 FROM %i c
				 LEFT JOIN %i p ON p.id = c.household_participant_id
				 WHERE c.visit_date BETWEEN %s AND %s
				 ORDER BY c.visit_date, c.id
				 LIMIT %d',
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$from,
				$to,
				self::MAX_CALLS + 1
			);
		$rows  = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches are prepared above.
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Shepherding calls could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_CALLS ) {
			throw new Domain_Error( 'There are too many shepherding calls in this range. Choose a shorter range.', 409, 'too_many_calls' );
		}
		return array_values( $rows );
	}

	/**
	 * One call with its household's name.
	 *
	 * @param string $id   Call id.
	 * @param bool   $lock Whether to lock the call (inside a transaction).
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the call cannot be read safely.
	 */
	private static function call_row( string $id, bool $lock ): ?array {
		global $wpdb;
		Db::clear_error();
		$query = $lock
			? $wpdb->prepare(
				'SELECT c.*, p.first_name, p.last_name FROM %i c LEFT JOIN %i p ON p.id = c.household_participant_id WHERE c.id = %s LIMIT 1 FOR UPDATE',
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$id
			)
			: $wpdb->prepare(
				'SELECT c.*, p.first_name, p.last_name FROM %i c LEFT JOIN %i p ON p.id = c.household_participant_id WHERE c.id = %s LIMIT 1',
				Tables::name( 'shepherding_calls' ),
				Tables::name( 'participants' ),
				$id
			);
		$row   = $wpdb->get_row( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches are prepared above.
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The shepherding call could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Visiting brothers of the given calls, keyed by call id, by name.
	 *
	 * @param string[] $call_ids Call ids.
	 * @phpstan-param list<string> $call_ids
	 * @return array<string,list<array{participantId:string,name:string,appointment:string}>>
	 * @throws \RuntimeException When the brothers cannot be read safely.
	 */
	private static function visitors_for( array $call_ids ): array {
		global $wpdb;
		if ( array() === $call_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $call_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.call_id, v.participant_id, p.first_name, p.last_name, p.is_elder, p.is_ministerial_servant
				 FROM %i v
				 LEFT JOIN %i p ON p.id = v.participant_id
				 WHERE v.call_id IN ({$in})
				 ORDER BY v.call_id, p.last_name, p.first_name, v.participant_id
				 LIMIT %d",
				Tables::name( 'shepherding_call_visitors' ),
				Tables::name( 'participants' ),
				...array_merge( $call_ids, array( count( $call_ids ) * self::MAX_STORED_VISITORS ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The visiting brothers could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['call_id'] ][] = array(
				'participantId' => (string) $row['participant_id'],
				'name'          => self::full_name( $row ),
				'appointment'   => self::appointment( $row ),
			);
		}
		return $out;
	}

	/**
	 * Visited publishers of the given calls, keyed by call id, sorted by surname.
	 * Falls back to shepherding_calls.household_participant_id when a legacy row has no join rows.
	 *
	 * @param string[]                          $call_ids Call ids.
	 * @param array<string,array<string,mixed>> $fallback_rows Call rows keyed by call id.
	 * @phpstan-param list<string> $call_ids
	 * @return array<string,list<array{participantId:string,name:string}>>
	 * @throws \RuntimeException When the publishers cannot be read safely.
	 */
	private static function households_for( array $call_ids, array $fallback_rows = array() ): array {
		global $wpdb;
		if ( array() === $call_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $call_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.call_id, h.participant_id, p.first_name, p.last_name
				 FROM %i h
				 LEFT JOIN %i p ON p.id = h.participant_id
				 WHERE h.call_id IN ({$in})
				 ORDER BY h.call_id, p.last_name, p.first_name, h.participant_id
				 LIMIT %d",
				Tables::name( 'shepherding_call_households' ),
				Tables::name( 'participants' ),
				...array_merge( $call_ids, array( count( $call_ids ) * self::MAX_HOUSEHOLDS ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The visited publishers could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['call_id'] ][] = array(
				'participantId' => (string) $row['participant_id'],
				'name'          => self::full_name( $row ),
			);
		}
		foreach ( $call_ids as $call_id ) {
			if ( empty( $out[ $call_id ] ) && isset( $fallback_rows[ $call_id ] ) ) {
				$fallback_id = (string) ( $fallback_rows[ $call_id ]['household_participant_id'] ?? '' );
				if ( '' !== $fallback_id ) {
					$out[ $call_id ] = array(
						array(
							'participantId' => $fallback_id,
							'name'          => self::full_name( $fallback_rows[ $call_id ] ),
						),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Publishers who can be visited: everyone who has not left by today,
	 * sorted by surname with optional Emergency family metadata.
	 *
	 * @param string $today The congregation's today.
	 * @return list<array{id:string,displayName:string,firstName:string,lastName:string,groupName:string,familyId:?string,familyName:?string}>
	 * @throws \RuntimeException When the list cannot be read safely.
	 * @throws Domain_Error When there are too many to list.
	 */
	private static function households( string $today ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.first_name, p.last_name, g.label AS group_label, fm.family_id, ef.name AS family_name
				 FROM %i p
				 LEFT JOIN %i g ON g.id = p.group_id
				 LEFT JOIN %i fm ON fm.participant_id = p.id
				 LEFT JOIN %i ef ON ef.id = fm.family_id
				 WHERE p.leave_date IS NULL OR p.leave_date >= %s
				 ORDER BY p.last_name, p.first_name, p.id
				 LIMIT %d',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_families' ),
				$today,
				self::MAX_PEOPLE + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The publishers could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_PEOPLE ) {
			throw new Domain_Error( 'There are too many publishers to list.', 413, 'too_many_people' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'          => (string) $row['id'],
				'displayName' => self::full_name( $row ),
				'firstName'   => (string) ( $row['first_name'] ?? '' ),
				'lastName'    => (string) ( $row['last_name'] ?? '' ),
				'groupName'   => (string) ( $row['group_label'] ?? '' ),
				'familyId'    => ! empty( $row['family_id'] ) ? (string) $row['family_id'] : null,
				'familyName'  => ! empty( $row['family_name'] ) ? (string) $row['family_name'] : null,
			),
			$rows
		);
	}

	/**
	 * Brothers who can be picked to visit: active elders and ministerial
	 * servants who have not left by today.
	 *
	 * @param string $today The congregation's today.
	 * @return list<array{id:string,displayName:string,appointment:string}>
	 * @throws \RuntimeException When the list cannot be read safely.
	 * @throws Domain_Error When there are too many to list.
	 */
	private static function visitor_choices( string $today ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name, is_elder, is_ministerial_servant
				 FROM %i
				 WHERE active = 1 AND gender = 'M' AND (is_elder = 1 OR is_ministerial_servant = 1)
				   AND (leave_date IS NULL OR leave_date >= %s)
				 ORDER BY last_name, first_name, id
				 LIMIT %d",
				Tables::name( 'participants' ),
				$today,
				self::MAX_PEOPLE + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The visiting brothers could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_PEOPLE ) {
			throw new Domain_Error( 'There are too many brothers to list.', 413, 'too_many_people' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'          => (string) $row['id'],
				'displayName' => self::full_name( $row ),
				'appointment' => self::appointment( $row ),
			),
			$rows
		);
	}

	/**
	 * One call in the contract shape.
	 *
	 * @param array<string,mixed>                                              $row        Call row with the primary publisher's name.
	 * @param list<array{participantId:string,name:string,appointment:string}> $visitors   Visiting brothers.
	 * @param list<array{participantId:string,name:string}>                    $households Visited publishers.
	 * @return array<string,mixed>
	 */
	private static function shape_call( array $row, array $visitors, array $households = array() ): array {
		$primary_id = (string) $row['household_participant_id'];
		if ( array() === $households && '' !== $primary_id ) {
			$households = array(
				array(
					'participantId' => $primary_id,
					'name'          => self::full_name( $row ),
				),
			);
		}
		$visit_date = null === ( $row['visit_date'] ?? null ) || '' === (string) $row['visit_date']
			? null
			: (string) $row['visit_date'];
		return array(
			'id'                     => (string) $row['id'],
			'rowVersion'             => (int) $row['row_version'],
			'visitDate'              => $visit_date,
			'status'                 => (string) $row['status'],
			'householdParticipantId' => $primary_id,
			'householdName'          => self::households_summary( $households, $row ),
			'households'             => $households,
			'visitors'               => $visitors,
			'notes'                  => self::decrypt_notes( $row ),
		);
	}

	/**
	 * Combined display label for one or more visited publishers, at most
	 * HOUSEHOLD_NAME_MAX characters: whole names in order while "A, B and N
	 * others" fits ("A, B and C" when all fit); one name as it is. The full
	 * list is in households.
	 *
	 * @param list<array{participantId:string,name:string}> $households Visited publishers.
	 * @param array<string,mixed>                           $row        Fallback call row.
	 */
	private static function households_summary( array $households, array $row ): string {
		$names = array();
		foreach ( $households as $person ) {
			$name = trim( (string) ( $person['name'] ?? '' ) );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		if ( array() === $names ) {
			return self::full_name( $row );
		}
		if ( 1 === count( $names ) ) {
			return $names[0];
		}
		for ( $shown = count( $names ); $shown >= 1; $shown-- ) {
			$text = self::summary_text( $names, $shown );
			if ( mb_strlen( $text, 'UTF-8' ) <= self::HOUSEHOLD_NAME_MAX ) {
				return $text;
			}
		}
		// Even the first name with the count is too long: shorten that name.
		$rest = self::others_text( count( $names ) - 1 );
		$room = self::HOUSEHOLD_NAME_MAX - mb_strlen( ' and ' . $rest, 'UTF-8' ) - 1;
		return rtrim( mb_substr( $names[0], 0, $room, 'UTF-8' ) ) . "\u{2026} and " . $rest;
	}

	/**
	 * The first $shown names joined, and how many more there are.
	 *
	 * @param string[] $names Two or more names.
	 * @param int      $shown How many to show whole (1 to all).
	 * @phpstan-param list<string> $names
	 */
	private static function summary_text( array $names, int $shown ): string {
		$rest = count( $names ) - $shown;
		if ( 0 === $rest ) {
			$last = (string) array_pop( $names );
			return implode( ', ', $names ) . ' and ' . $last;
		}
		return implode( ', ', array_slice( $names, 0, $shown ) ) . ' and ' . self::others_text( $rest );
	}

	/**
	 * "1 other" or "N others".
	 *
	 * @param int $count How many names are not shown.
	 */
	private static function others_text( int $count ): string {
		return 1 === $count ? '1 other' : $count . ' others';
	}

	/**
	 * A call's notes for the managing bundle. Notes that cannot be read are
	 * shown as empty and reported, so one bad call never hides the others.
	 *
	 * @param array<string,mixed> $row Call row.
	 */
	private static function decrypt_notes( array $row ): ?string {
		$envelope = $row['notes_encrypted'] ?? null;
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			return null;
		}
		try {
			$notes = Security::decrypt_json( $envelope, self::NOTES_PURPOSE, (string) $row['id'], null )['notes'] ?? null;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'shepherding_calls', 'notes_unreadable' );
			return null;
		}
		return is_string( $notes ) && '' !== $notes ? $notes : null;
	}

	/**
	 * Notes encrypted bound to the call id with no group, or null when empty.
	 *
	 * @param string|null $notes Plain notes.
	 * @param string      $id    Call id.
	 */
	private static function encrypt_notes( ?string $notes, string $id ): ?string {
		return null === $notes ? null : Security::encrypt_json( array( 'notes' => $notes ), self::NOTES_PURPOSE, $id, null );
	}

	/**
	 * Require the row version the client read.
	 *
	 * @param array<string,mixed> $row   Stored call.
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When rowVersion is missing or no longer current.
	 */
	private static function assert_row_version( array $row, array $input ): void {
		if ( ! array_key_exists( 'rowVersion', $input ) || null === $input['rowVersion'] ) {
			throw new Domain_Error( 'rowVersion is required to change a saved shepherding call.', 400, 'invalid_request' );
		}
		$version = Input::integer( $input['rowVersion'], 1, self::MAX_ROW_VERSION, 'rowVersion' );
		if ( $version !== (int) $row['row_version'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * The row version after one more write.
	 *
	 * @param array<string,mixed> $row Stored call.
	 * @throws \RuntimeException When the version cannot grow.
	 */
	private static function next_row_version( array $row ): int {
		$version = (int) $row['row_version'];
		if ( $version < 1 || $version >= self::MAX_ROW_VERSION ) {
			throw new \RuntimeException( 'A shepherding call can no longer be versioned safely.' );
		}
		return $version + 1;
	}

	/**
	 * Whether a stored visit date is in the window the screens list.
	 *
	 * @param string $date Visit date (Y-m-d).
	 */
	private static function in_default_window( string $date ): bool {
		[ $from, $to ] = self::default_window( Input::today() );
		return $date >= $from && $date <= $to;
	}

	/**
	 * The window the screens list by default: DEFAULT_PAST_DAYS before today
	 * to DEFAULT_FUTURE_DAYS after it.
	 *
	 * @param string $today The congregation's today.
	 * @return array{0:string,1:string}
	 */
	private static function default_window( string $today ): array {
		return array( self::add_days( $today, -self::DEFAULT_PAST_DAYS ), self::add_days( $today, self::DEFAULT_FUTURE_DAYS ) );
	}

	/**
	 * The requested range, defaulting to the window the screens list.
	 *
	 * @param mixed  $from_input Requested first date.
	 * @param mixed  $to_input   Requested last date.
	 * @param string $today      The congregation's today.
	 * @return array{0:string,1:string}
	 * @throws Domain_Error When the range is reversed or too long.
	 */
	private static function range( mixed $from_input, mixed $to_input, string $today ): array {
		[ $default_from, $default_to ] = self::default_window( $today );
		$from                          = null === $from_input || '' === $from_input ? $default_from : self::date( $from_input, 'from' );
		$to                            = null === $to_input || '' === $to_input ? $default_to : self::date( $to_input, 'to' );
		if ( $to < $from ) {
			throw new Domain_Error( 'The last date must not be before the first.', 400, 'invalid_request' );
		}
		if ( $to > self::add_days( $from, self::MAX_RANGE_DAYS ) ) {
			throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
		}
		return array( $from, $to );
	}

	/**
	 * A validated Y-m-d date.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field name.
	 */
	private static function date( mixed $value, string $field = 'visitDate' ): string {
		return (string) Input::date( is_string( $value ) ? $value : '', $field );
	}

	/**
	 * An optional validated Y-m-d date: null or '' means Date TBD.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field name.
	 */
	private static function nullable_date( mixed $value, string $field = 'visitDate' ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return (string) Input::date( is_string( $value ) ? $value : '', $field );
	}

	/**
	 * One to twenty distinct visited publishers: prefers householdParticipantIds
	 * and falls back to householdParticipantId for older clients.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return list<string>
	 * @throws Domain_Error When missing or malformed.
	 */
	private static function household_ids( array $input ): array {
		if ( array_key_exists( 'householdParticipantIds', $input ) && null !== $input['householdParticipantIds'] ) {
			$raw = $input['householdParticipantIds'];
			if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw ) {
				throw new Domain_Error( 'Choose at least one publisher to visit.', 400, 'invalid_request' );
			}
			$ids = array();
			foreach ( $raw as $id ) {
				$ids[ Input::id( $id, 'householdParticipantIds' ) ] = true;
			}
			if ( count( $ids ) > self::MAX_HOUSEHOLDS ) {
				throw new Domain_Error( 'Choose at most twenty publishers for one call.', 400, 'invalid_request' );
			}
			return array_map( 'strval', array_keys( $ids ) );
		}
		return array( Input::id( $input['householdParticipantId'] ?? null, 'householdParticipantId' ) );
	}

	/**
	 * Whether an update names only the primary publisher (householdParticipantId
	 * without householdParticipantIds, as clients from before 0.1.232 send) of
	 * a call that visits more than one: such a client knows nothing of the
	 * others, so only the primary is replaced.
	 *
	 * @param array<string,mixed> $input             Request body.
	 * @param string[]            $stored_households The call's visited publishers.
	 * @phpstan-param list<string> $stored_households
	 */
	private static function replaces_primary_only( array $input, array $stored_households ): bool {
		$ids_sent = array_key_exists( 'householdParticipantIds', $input ) && null !== $input['householdParticipantIds'];
		return ! $ids_sent && array_key_exists( 'householdParticipantId', $input ) && count( $stored_households ) > 1;
	}

	/**
	 * The stored publishers with the primary replaced by $new_id, which comes
	 * first (it is the new primary); the others keep their order, and a copy
	 * of $new_id among them is dropped.
	 *
	 * @param string   $new_id            The new primary publisher.
	 * @param string[] $stored_households The call's visited publishers.
	 * @param string   $stored_primary    The call's primary publisher.
	 * @phpstan-param list<string> $stored_households
	 * @return list<string>
	 * @throws Domain_Error When that would be too many publishers.
	 */
	private static function with_primary_replaced( string $new_id, array $stored_households, string $stored_primary ): array {
		$households = array( $new_id );
		foreach ( $stored_households as $participant_id ) {
			if ( $participant_id !== $stored_primary && $participant_id !== $new_id ) {
				$households[] = $participant_id;
			}
		}
		if ( count( $households ) > self::MAX_HOUSEHOLDS ) {
			throw new Domain_Error( 'Choose at most twenty publishers for one call.', 400, 'invalid_request' );
		}
		return $households;
	}

	/**
	 * The visited publishers with the stored primary first and the others in
	 * their order. households_for() sorts by surname, so without this a save
	 * that does not touch the publishers (Mark done, notes) would make the
	 * surname-first publisher primary instead of the one a client chose.
	 *
	 * @param string[] $households The call's visited publishers.
	 * @param string   $primary    The call's stored primary publisher.
	 * @phpstan-param list<string> $households
	 * @return list<string>
	 */
	private static function primary_first( array $households, string $primary ): array {
		if ( ! in_array( $primary, $households, true ) ) {
			return $households;
		}
		return array_values( array_merge( array( $primary ), array_diff( $households, array( $primary ) ) ) );
	}

	/**
	 * A validated status.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not a known status.
	 */
	private static function status( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::STATUSES, true ) ) {
			throw new Domain_Error( 'The status must be planned, completed, postponed or cancelled.', 400, 'invalid_status' );
		}
		return $value;
	}

	/**
	 * Exactly two distinct visiting brothers. A wrong count keeps the codes
	 * of before 0.1.232 (visitors_required for fewer, too_many_visitors for
	 * more): Android 0.63/0.64 shows a generic text for a 400 code it does not
	 * know, never the message.
	 *
	 * @param mixed $value Untrusted value.
	 * @return list<string>
	 * @throws Domain_Error When the list does not contain exactly two visiting brothers.
	 */
	private static function visitor_ids( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'Choose two visiting brothers.', 400, 'visitors_required' );
		}
		$ids = array();
		foreach ( $value as $id ) {
			$ids[ Input::id( $id, 'visitorParticipantIds' ) ] = true;
		}
		if ( count( $ids ) < self::MIN_VISITORS ) {
			throw new Domain_Error( 'Choose two visiting brothers.', 400, 'visitors_required' );
		}
		if ( count( $ids ) > self::MAX_VISITORS ) {
			throw new Domain_Error( 'Choose two visiting brothers.', 400, 'too_many_visitors' );
		}
		return array_map( 'strval', array_keys( $ids ) );
	}

	/**
	 * Optional notes: null or '' means none.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When the notes are not text or too long.
	 */
	private static function notes( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new Domain_Error( 'The notes must be text.', 400, 'invalid_request' );
		}
		if ( mb_strlen( trim( $value ), 'UTF-8' ) > self::NOTES_MAX ) {
			throw new Domain_Error( 'The notes must be at most 4000 characters.', 400, 'notes_too_long' );
		}
		$notes = Input::textarea( trim( $value ), self::NOTES_MAX, 'notes' );
		return '' === $notes ? null : $notes;
	}

	/**
	 * A brother's appointment: "elder", "ministerial_servant", or "publisher"
	 * for one listed on an older call who no longer holds either.
	 *
	 * @param array<string,mixed> $row Row with is_elder and is_ministerial_servant.
	 */
	private static function appointment( array $row ): string {
		if ( 1 === (int) ( $row['is_elder'] ?? 0 ) ) {
			return 'elder';
		}
		return 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) ? 'ministerial_servant' : 'publisher';
	}

	/**
	 * A date some days later (or earlier).
	 *
	 * @param string $date Y-m-d.
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Ids of the given rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return list<string>
	 */
	private static function row_ids( array $rows ): array {
		return array_values( array_map( static fn( array $row ): string => (string) $row['id'], $rows ) );
	}

	/**
	 * A participant's display name.
	 *
	 * @param array<string,mixed> $row Row with first_name and last_name.
	 */
	private static function full_name( array $row ): string {
		return trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
	}

	/** The WordPress account making the change, or null. */
	private static function actor(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}
}
