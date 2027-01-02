<?php
/**
 * Service-overseer weekly and monthly assignment schedule.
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
 * Manage privacy-minimized service schedule assignments.
 *
 * @phpstan-import-type Pick from Schedule_Drafts
 */
final class Service_Schedule {
	public const CART_GROUP                = 'cart_group';
	public const WEEKDAY_GROUP_LEAD        = 'weekday_group_lead';
	public const FIRST_WEEK_AFTERNOON_LEAD = 'first_week_afternoon_lead';

	/** Why a change meets an archived month, as the write refuses it and the apps explain it. */
	private const ARCHIVED_MONTH_MESSAGE = 'The service schedule for this month is archived, so nobody can change it. To open it again, go to Service Schedule in WordPress, choose View archived months, then Restore month.';

	/** Maximum active groups returned to one console request. */
	private const MAX_GROUPS = 200;

	/** Maximum eligible candidates returned to one console request. */
	private const MAX_CANDIDATES = 2000;

	/** Maximum assignments returned for one calendar month. */
	private const MAX_ASSIGNMENTS = 200;

	/** Current authenticated service-schedule checkpoint format. */
	private const REVISION_FORMAT_VERSION = 1;

	/** Maximum revision headers retained and displayed for one month. */
	private const MONTH_REVISION_LIMIT = 30;

	/** Hard bound for revision-detail and privacy-cleanup reads. */
	private const REVISION_ROW_LIMIT = 3000;

	/** Participant-revision references processed per privacy-cleanup pass. */
	private const REVISION_SCRUB_BATCH = 100;

	/** Reasons for saving a complete service-schedule month checkpoint. */
	private const REVISION_ACTIONS = array(
		'before_create',
		'before_update',
		'before_clear',
		'before_restore',
	);

	/**
	 * Return one bounded month plus only the data needed by its controls.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array<string,mixed> Schedule, groups, and minimal eligible candidates.
	 * @throws Domain_Error When authorization, period, or result bounds are invalid.
	 * @throws \RuntimeException When a database read or mandatory audit fails.
	 */
	public static function month( int $month, int $year ): array {
		Security::require_fresh_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
		$payload              = Db::read_snapshot(
			static fn(): array => self::month_authorized( $month, $year )
		);
		$assignments          = $payload['assignments'];
		$adjacent_assignments = $payload['adjacentAssignments'];
		Security::require_audit(
			'service_schedule.view',
			'service_schedule',
			sprintf( '%04d-%02d', (int) $payload['year'], (int) $payload['month'] ),
			null,
			'success',
			array(
				'count'          => count( $assignments ),
				'adjacent_count' => count( $adjacent_assignments ),
				'archived'       => (bool) $payload['archived'],
			)
		);
		return $payload;
	}

	/**
	 * Return privacy-minimized participant candidates eligible on one exact date.
	 *
	 * Availability is decrypted only for the domain decision. No away period,
	 * membership boundary, private note, or encrypted value enters the result.
	 *
	 * @param string $kind       Participant-backed service assignment kind.
	 * @param mixed  $date_input Exact assignment date.
	 * @return list<array{id:string,groupId:int,name:string}>
	 * @throws Domain_Error When the kind, date, authorization, or result bound is invalid.
	 */
	public static function eligible_candidates_for_date( string $kind, mixed $date_input ): array {
		$kind = Input::enum(
			$kind,
			array( self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ),
			'kind'
		);
		$date = Input::date( $date_input, 'date' );
		if ( null === $date ) {
			throw new Domain_Error( 'A service assignment date is required.' );
		}
		Security::require_fresh_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
		return Db::read_snapshot(
			static fn(): array => self::eligible_candidates_for_date_authorized( $kind, $date )
		);
	}

	/**
	 * Read one month while the access-provisioning mutex is held.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array<string,mixed> Schedule, groups, and minimal eligible candidates.
	 * @throws Domain_Error When authorization, period, or result bounds are invalid.
	 * @throws \RuntimeException When a database read or mandatory audit fails.
	 */
	private static function month_authorized( int $month, int $year ): array {
		global $wpdb;
		$month            = Input::integer( $month, 1, 12, 'month' );
		$year             = Input::integer( $year, 2000, 2200, 'year' );
		$period           = self::period( $month, $year );
		$archived_months  = self::archived_months();
		$archived         = in_array( $period['key'], $archived_months, true );
		$kind_definitions = Congregation_Profile::service_schedule_kinds();
		$profile          = Congregation_Profile::values();
		$cart_day         = (string) $profile['serviceCartDay'];
		$start            = $period['start'];
		$start_value      = new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) );
		$end_value        = $start_value->modify( '+1 month' );
		$end              = $period['end'];
		$weekly_start     = $start_value
			->modify( sprintf( '-%d days', (int) $start_value->format( 'N' ) - 1 ) )
			->format( 'Y-m-d' );
		$last_month_day   = $end_value->modify( '-1 day' );
		$weekly_end       = $last_month_day
			->modify( sprintf( '+%d days', 8 - (int) $last_month_day->format( 'N' ) ) )
			->format( 'Y-m-d' );
		$context_start    = ( new \DateTimeImmutable( $weekly_start, new \DateTimeZone( 'UTC' ) ) )->modify( '-7 days' )->format( 'Y-m-d' );
		$context_end      = ( new \DateTimeImmutable( $weekly_end, new \DateTimeZone( 'UTC' ) ) )->modify( '+7 days' )->format( 'Y-m-d' );

		$groups_table = Tables::name( 'groups' );
		Db::clear_error();
		$group_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,label FROM %i WHERE active = 1 AND deleted_at IS NULL ORDER BY display_order,id LIMIT %d',
				$groups_table,
				self::MAX_GROUPS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $group_rows ) ) {
			throw new \RuntimeException( 'The active service groups could not be read.' );
		}
		if ( count( $group_rows ) > self::MAX_GROUPS ) {
			throw new Domain_Error( 'There are too many active groups to display safely.', 413, 'too_many_groups' );
		}
		$groups = array_map(
			static fn ( array $row ): array => array(
				'id'    => (int) $row['id'],
				'label' => (string) $row['label'],
			),
			$group_rows
		);

		$participants_table = Tables::name( 'participants' );
		Db::clear_error();
		$candidate_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id,p.group_id,p.first_name,p.last_name,p.is_elder,p.is_ministerial_servant,p.join_date,p.leave_date
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE p.active = 1 AND (p.is_elder = 1 OR p.is_ministerial_servant = 1)
				   AND (p.join_date IS NULL OR p.join_date < %s)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name,p.first_name,p.id LIMIT %d',
				$participants_table,
				$groups_table,
				$weekly_end,
				$weekly_start,
				self::MAX_CANDIDATES + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $candidate_rows ) ) {
			throw new \RuntimeException( 'The eligible service schedule directory could not be read.' );
		}
		if ( count( $candidate_rows ) > self::MAX_CANDIDATES ) {
			throw new Domain_Error( 'There are too many eligible participants to display safely.', 413, 'too_many_candidates' );
		}
		$weekday_candidates = array();
		$elder_candidates   = array();
		foreach ( $candidate_rows as $row ) {
			$eligibility = self::candidate_eligibility_window( $row, $weekly_start, $weekly_end );
			if ( null === $eligibility ) {
				continue;
			}
			$candidate            = array(
				'id'              => (string) $row['id'],
				'groupId'         => (int) $row['group_id'],
				'name'            => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'eligibleFrom'    => $eligibility['from'],
				'eligibleThrough' => $eligibility['through'],
			);
			$weekday_candidates[] = $candidate;
			if ( 1 === (int) $row['is_elder'] ) {
				$elder_candidates[] = $candidate;
			}
		}

		$assignments_table = Tables::name( 'service_schedule_assignments' );
		Db::clear_error();
		$assignment_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id,a.kind,a.slot_key,a.assignment_date,a.group_id,a.participant_id,a.is_draft,a.row_version,
				        a.created_by,a.updated_by,a.created_at,a.updated_at,
				        g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at,
				        p.group_id AS participant_group_id,p.first_name,p.last_name,p.active AS participant_active,p.is_elder,p.is_ministerial_servant,
				        p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted
				 FROM %i a
				 INNER JOIN %i g ON g.id = a.group_id
				 LEFT JOIN %i p ON p.id = a.participant_id
				 WHERE (
				   (a.kind = %s AND a.assignment_date >= %s AND a.assignment_date < %s)
				   OR (a.kind IN (%s,%s) AND a.assignment_date >= %s AND a.assignment_date < %s)
				 )
				 ORDER BY a.assignment_date,a.kind,a.id LIMIT %d',
				$assignments_table,
				$groups_table,
				$participants_table,
				self::FIRST_WEEK_AFTERNOON_LEAD,
				$start,
				$end,
				self::CART_GROUP,
				self::WEEKDAY_GROUP_LEAD,
				$context_start,
				$context_end,
				self::MAX_ASSIGNMENTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $assignment_rows ) ) {
			throw new \RuntimeException( 'The service schedule could not be read.' );
		}
		if ( count( $assignment_rows ) > self::MAX_ASSIGNMENTS ) {
			throw new Domain_Error( 'The requested month contains too many assignments.', 413, 'too_many_assignments' );
		}
		$assignments          = array();
		$adjacent_assignments = array();
		foreach ( $assignment_rows as $row ) {
			$assignment                  = self::shape( $row );
			$owner                       = self::assignment_period(
				(string) $assignment['kind'],
				new \DateTimeImmutable( (string) $assignment['date'], new \DateTimeZone( 'UTC' ) )
			);
			$owner_archived              = in_array( $owner['key'], $archived_months, true );
			$adjacent_owner              = $owner['key'] !== $period['key'];
			$assignment['ownerMonth']    = $owner['key'];
			$assignment['ownerArchived'] = $owner_archived;
			$assignment['readOnly']      = $archived || $owner_archived || $adjacent_owner;
			$assignment['canClear']      = ! $assignment['readOnly'];
			$assignment['canEdit']       = true === $assignment['canEdit'] && ! $assignment['readOnly'];
			$is_visible                  = self::FIRST_WEEK_AFTERNOON_LEAD === $assignment['kind']
				|| ( $assignment['date'] >= $weekly_start && $assignment['date'] < $weekly_end );
			if ( $is_visible ) {
				$assignments[] = $assignment;
			} else {
				$adjacent_assignments[] = $assignment;
			}
		}
		$state          = self::month_state( $month, $year, false );
		$revision_count = self::revision_count( $month, $year );

		return array(
			'month'               => $month,
			'year'                => $year,
			'kinds'               => $kind_definitions,
			'cartDay'             => $cart_day,
			'groups'              => $groups,
			'candidates'          => array(
				self::WEEKDAY_GROUP_LEAD        => $weekday_candidates,
				self::FIRST_WEEK_AFTERNOON_LEAD => $elder_candidates,
			),
			'assignments'         => $assignments,
			'adjacentAssignments' => $adjacent_assignments,
			'archived'            => $archived,
			'readOnly'            => $archived,
			'stateToken'          => $state['stateToken'],
			'revisionCount'       => $revision_count,
		);
	}

	/**
	 * Return privacy-minimized revision metadata and current month state.
	 *
	 * Saved assignment details remain server-side. The opaque state token is
	 * required when restoring a checkpoint so another browser cannot be
	 * overwritten silently.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{
	 *   month:int,
	 *   year:int,
	 *   assignmentCount:int,
	 *   stateToken:string,
	 *   archived:bool,
	 *   readOnly:bool,
	 *   revisions:list<array<string,mixed>>
	 * }
	 * @throws Domain_Error When authorization or the period is invalid.
	 * @throws \RuntimeException When complete month state or history cannot be read safely.
	 */
	public static function month_revisions( int $month, int $year ): array {
		Security::require_fresh_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
		return Db::read_snapshot(
			static function () use ( $month, $year ): array {
				global $wpdb;
				$month    = Input::integer( $month, 1, 12, 'month' );
				$year     = Input::integer( $year, 2000, 2200, 'year' );
				$period   = self::period( $month, $year );
				$archived = in_array( $period['key'], self::archived_months(), true );
				$state    = self::month_state( $month, $year, false );

				Db::clear_error();
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id,month,year,action,assignment_count,structure_hash,
						        restored_from_revision_id,created_by,created_at
						 FROM %i
						 WHERE month = %d AND year = %d
						 ORDER BY created_at DESC,BINARY id DESC
						 LIMIT 31',
						Tables::name( 'service_schedule_revisions' ),
						$month,
						$year
					),
					ARRAY_A
				);
				if ( Db::has_error() || ! is_array( $rows ) ) {
					throw new \RuntimeException( 'Service schedule revision history could not be read safely.' );
				}
				if ( count( $rows ) > self::MONTH_REVISION_LIMIT ) {
					throw new \RuntimeException( 'Service schedule revision history exceeds its safe display limit.' );
				}

				$available_revision_ids = array_fill_keys(
					array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
					true
				);
				$revisions              = array_map(
					static function ( array $row ) use ( $available_revision_ids, $state ): array {
						$restored_from = $row['restored_from_revision_id'] ?? null;
						if ( null !== $restored_from && ! isset( $available_revision_ids[ (string) $restored_from ] ) ) {
							$row['restored_from_revision_id'] = null;
						}
						return self::shape_revision( $row, (string) $state['structureHash'] );
					},
					$rows
				);

				return array(
					'month'           => $month,
					'year'            => $year,
					'assignmentCount' => count( $state['assignments'] ),
					'stateToken'      => $state['stateToken'],
					'archived'        => $archived,
					'readOnly'        => $archived,
					'revisions'       => $revisions,
				);
			}
		);
	}

	/**
	 * Remove one participant from every saved service-schedule checkpoint.
	 *
	 * Participant deletion invokes this while the shared provisioning mutex and
	 * a database transaction are already held. Revision headers remain, while
	 * their counts and authenticated state tokens are recomputed exactly.
	 *
	 * @param string $participant_id Participant identifier being deleted.
	 * @return list<string> Saved-version identifiers scrubbed.
	 * @throws \RuntimeException When bounded privacy cleanup cannot finish exactly.
	 */
	public static function scrub_participant_revisions_for_delete( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! Db::in_transaction() ) {
			throw new \RuntimeException( 'Service schedule revision privacy cleanup requires an active transaction.' );
		}

		$scrubbed = array();
		do {
			$references   = self::read_results(
				$wpdb->prepare(
					'SELECT id,revision_id FROM %i
					 WHERE participant_id = %s
					 ORDER BY BINARY revision_id,BINARY id
					 LIMIT %d FOR UPDATE',
					Tables::name( 'service_schedule_revision_assignments' ),
					$participant_id,
					self::REVISION_SCRUB_BATCH
				),
				'Saved service-schedule versions could not be checked for participant deletion.'
			);
			$revision_ids = array_values(
				array_unique(
					array_map(
						static fn( array $row ): string => Input::id( $row['revision_id'] ?? '', 'revisionId' ),
						$references
					)
				)
			);
			sort( $revision_ids, SORT_STRING );
			foreach ( $revision_ids as $revision_id ) {
				$revision    = self::revision_row( $revision_id, true );
				$assignments = self::revision_assignment_rows( $revision_id, true );
				$removed     = array_values(
					array_filter(
						$assignments,
						static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) === $participant_id
					)
				);
				if ( array() === $removed ) {
					throw new \RuntimeException( 'A saved service-schedule version changed during participant privacy cleanup.' );
				}
				$remaining = array_values(
					array_filter(
						$assignments,
						static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) !== $participant_id
					)
				);
				$deleted   = Db::assert_write(
					$wpdb->delete(
						Tables::name( 'service_schedule_revision_assignments' ),
						array(
							'revision_id'    => $revision_id,
							'participant_id' => $participant_id,
						),
						array( '%s', '%s' )
					),
					'Saved service-schedule participant rows could not be scrubbed.'
				);
				if ( count( $removed ) !== $deleted ) {
					throw new \RuntimeException( 'Saved service-schedule participant rows were not scrubbed completely.' );
				}

				$remaining_state_rows = array_map( array( self::class, 'revision_assignment_state_row' ), $remaining );
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'service_schedule_revisions' ),
						array(
							'assignment_count' => count( $remaining ),
							'state_token'      => self::assignment_state_token(
								(string) $revision['structure_hash'],
								$remaining_state_rows
							),
						),
						array( 'id' => $revision_id ),
						array( '%d', '%s' ),
						array( '%s' )
					),
					'Saved service-schedule version metadata could not be updated after participant privacy cleanup.'
				);
				$scrubbed[ $revision_id ] = true;
			}
		} while ( array() !== $references );

		$revision_ids = array_keys( $scrubbed );
		sort( $revision_ids, SORT_STRING );
		return $revision_ids;
	}

	/**
	 * Create, replace, or clear one versioned schedule slot.
	 *
	 * The submitted group is an authorization and stale-form hint. For a person
	 * assignment, the persisted group always comes from the locked participant.
	 *
	 * @param array<string,mixed> $input Exact REST request object.
	 * @return array<string,mixed> Updated slot projection.
	 * @throws Domain_Error When authorization, input, eligibility, record version, locking, persistence, or auditing fails.
	 * @throws \RuntimeException When locking, persistence, or mandatory auditing fails.
	 */
	public static function put( array $input ): array {
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
				return self::put_authorized( $input );
			}
		);
	}

	/**
	 * Shape one already-bounded row for the signed mobile schedule projection.
	 *
	 * This deliberately reuses the console's integrity checks while returning
	 * only the non-private assignment fields produced by shape(). Authorization
	 * remains with the isolated mobile trust boundary.
	 *
	 * @param array<string,mixed>            $row                Database projection.
	 * @param bool                           $can_manage         Whether the authenticated mobile binding may mutate service assignments.
	 * @param string[]                       $archived_months    Preloaded archived owner months.
	 * @param string|null                    $state_token        Preloaded owner-month state token for an authorized manager.
	 * @param array<string,list<mixed>>|null $away_periods_cache Optional request-local cache of decoded participant away periods.
	 * @return array<string,mixed> Privacy-minimized service assignment.
	 * @throws \RuntimeException When stored state or configuration cannot be projected safely.
	 */
	private static function mobile_projection( array $row, bool $can_manage, array $archived_months, ?string $state_token, ?array &$away_periods_cache = null ): array {
		$assignment  = self::shape( $row, $away_periods_cache );
		$definitions = Congregation_Profile::service_schedule_kinds();
		$definition  = $definitions[ (string) $assignment['kind'] ] ?? null;
		if ( ! is_array( $definition ) || ! isset( $definition['label'], $definition['enabled'] ) ) {
			throw new \RuntimeException( 'The service schedule kind configuration is invalid.' );
		}
		$date_value     = new \DateTimeImmutable( (string) $assignment['date'], new \DateTimeZone( 'UTC' ) );
		$owner          = self::assignment_period( (string) $assignment['kind'], $date_value );
		$owner_archived = in_array( $owner['key'], $archived_months, true );
		if ( $can_manage && ( ! is_string( $state_token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $state_token ) ) ) {
			throw new \RuntimeException( 'The service schedule state token is invalid.' );
		}
		$kind_enabled     = true === $definition['enabled'];
		$group_deleted    = null !== ( $row['group_deleted_at'] ?? null );
		$group_is_active  = 1 === (int) ( $row['group_active'] ?? 0 );
		$group_is_current = $group_is_active && ! $group_deleted;
		$read_only        = ! $can_manage || $owner_archived;
		$can_clear        = ! $read_only;
		$can_edit         = ! $read_only && $group_is_current && $kind_enabled && true === $assignment['canEdit'];
		$reason_code      = null;
		$reason           = null;
		if ( ! $can_manage ) {
			$reason_code = 'device_read_only';
			$reason      = 'This connected device has view-only access to the service schedule.';
		} elseif ( $owner_archived ) {
			$reason_code = 'service_schedule_month_archived';
			$reason      = self::ARCHIVED_MONTH_MESSAGE;
		} elseif ( ! $group_is_current ) {
			$reason_code = $group_deleted ? 'group_unavailable' : 'group_inactive';
			$reason      = $group_deleted
				? 'This saved assignment belongs to a removed group and can only be cleared.'
				: 'This saved assignment belongs to an inactive group and can only be cleared.';
		} elseif ( ! $kind_enabled ) {
			$reason_code = 'kind_disabled';
			$reason      = sprintf( '%s is disabled in congregation settings. The saved assignment can only be cleared.', (string) $definition['label'] );
		} elseif ( true !== $assignment['canEdit'] ) {
			$reason_code = 'service_schedule_slot_stale';
			$reason      = 'This saved slot no longer matches the configured service day and can only be cleared.';
		}
		$assignment['kindLabel']        = (string) $definition['label'];
		$assignment['kindEnabled']      = $kind_enabled;
		$assignment['ownerMonth']       = $owner['key'];
		$assignment['ownerArchived']    = $owner_archived;
		$assignment['expectedToken']    = $can_manage ? $state_token : null;
		$assignment['readOnly']         = $read_only;
		$assignment['canEdit']          = $can_edit;
		$assignment['canClear']         = $can_clear;
		$assignment['actionReasonCode'] = $reason_code;
		$assignment['actionReason']     = $reason;
		return $assignment;
	}

	/**
	 * Shape one privacy-safe export row without mobile action-policy state.
	 *
	 * Exports need the same validated public assignment fields as mobile reads,
	 * but must not trigger archive or complete owner-month token queries per row.
	 *
	 * @param array<string,mixed> $row Database projection.
	 * @return array<string,mixed> Privacy-minimized service assignment.
	 * @throws \RuntimeException When stored state cannot be projected safely.
	 */
	public static function export_projection( array $row ): array {
		return self::shape( $row );
	}

	/**
	 * Shape a bounded mobile row set while reading archive configuration once.
	 *
	 * @param array<int,array<string,mixed>> $rows       Database projections.
	 * @param bool                           $can_manage Whether the authenticated mobile binding may mutate service assignments.
	 * @return list<array<string,mixed>> Privacy-minimized service assignments.
	 * @throws \RuntimeException When complete owner-month state cannot be projected safely.
	 */
	public static function mobile_projections( array $rows, bool $can_manage ): array {
		$archived_months = self::archived_months();
		$state_tokens    = array();
		if ( $can_manage ) {
			foreach ( $rows as $row ) {
				try {
					$kind = Input::enum(
						$row['kind'] ?? null,
						array( self::CART_GROUP, self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ),
						'stored assignment kind'
					);
					$date = Input::date( $row['assignment_date'] ?? null, 'stored assignment date' );
				} catch ( Domain_Error $error ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Prior validation detail is retained for internal diagnostics only.
					throw new \RuntimeException( 'A stored service schedule assignment is invalid.', 0, $error );
				}
				if ( null === $date ) {
					throw new \RuntimeException( 'A stored service schedule assignment date is invalid.' );
				}
				$owner = self::assignment_period( $kind, new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) );
				if ( ! isset( $state_tokens[ $owner['key'] ] ) ) {
					$state_tokens[ $owner['key'] ] = (string) self::month_state( $owner['month'], $owner['year'], false )['stateToken'];
				}
			}
		}
		$away_periods_cache = array();
		$projected          = array();
		foreach ( $rows as $row ) {
			$date  = new \DateTimeImmutable( (string) $row['assignment_date'], new \DateTimeZone( 'UTC' ) );
			$owner = self::assignment_period( (string) $row['kind'], $date );
			if ( $can_manage && ! isset( $state_tokens[ $owner['key'] ] ) ) {
				throw new \RuntimeException( 'The service schedule state token is unavailable.' );
			}
			$state_token = $can_manage ? $state_tokens[ $owner['key'] ] : null;
			$projected[] = self::mobile_projection( $row, $can_manage, $archived_months, $state_token, $away_periods_cache );
		}
		return $projected;
	}

	/**
	 * Mutate one slot while the access-provisioning mutex is held.
	 *
	 * @param array<string,mixed> $input Exact REST request object.
	 * @return array<string,mixed> Updated slot projection.
	 * @throws Domain_Error When input, eligibility, record version, or authorization is invalid.
	 * @throws \RuntimeException When configured kinds, locking, persistence, or mandatory auditing fail.
	 */
	private static function put_authorized( array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'kind', 'date', 'groupId', 'participantId', 'expectedVersion', 'expectedToken', 'clear' ), 'service schedule request' );

		$kind             = Input::enum(
			$input['kind'] ?? null,
			array( self::CART_GROUP, self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ),
			'kind'
		);
		$date             = (string) Input::date( $input['date'] ?? null, 'date' );
		$group_id         = Input::integer( $input['groupId'] ?? null, 1, 65535, 'groupId' );
		$expected_version = Input::integer( $input['expectedVersion'] ?? null, 0, 4294967295, 'expectedVersion' );
		$expected_token   = array_key_exists( 'expectedToken', $input )
			? self::expected_state_token( $input )
			: null;
		$clear            = array_key_exists( 'clear', $input ) ? Input::boolean( $input['clear'], 'clear' ) : false;
		$participant_id   = null;
		if ( array_key_exists( 'participantId', $input ) && null !== $input['participantId'] && '' !== $input['participantId'] ) {
			$participant_id = Input::id( $input['participantId'], 'participantId' );
		}
		if ( ! $clear ) {
			$definition = Congregation_Profile::service_schedule_kinds()[ $kind ] ?? null;
			if ( ! is_array( $definition ) || ! isset( $definition['label'], $definition['enabled'] ) ) {
				throw new \RuntimeException( 'The service schedule kind configuration is invalid.' );
			}
			if ( true !== $definition['enabled'] ) {
				throw new Domain_Error(
					sprintf( '%s is disabled in congregation settings.', (string) $definition['label'] ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Strict validated plain text returned as REST data, not HTML.
					409,
					'kind_disabled'
				);
			}
		}
		if ( self::CART_GROUP === $kind && null !== $participant_id ) {
			throw new Domain_Error( 'Cart assignments select a group, not a participant.', 400, 'participant_not_allowed' );
		}
		if ( ! $clear && self::CART_GROUP !== $kind && null === $participant_id ) {
			throw new Domain_Error( 'An eligible participant is required for this assignment.', 400, 'participant_required' );
		}
		if ( $clear && null !== $participant_id ) {
			throw new Domain_Error( 'A clear request must not include a participant.', 400, 'participant_not_allowed' );
		}

		$date_value = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		$date_year  = (int) $date_value->format( 'Y' );
		if ( $date_year < 2000 || $date_year > 2200 ) {
			throw new Domain_Error( 'The assignment date must be between 2000 and 2200.', 400, 'date_out_of_range' );
		}
		if ( self::WEEKDAY_GROUP_LEAD === $kind && (int) $date_value->format( 'N' ) > 5 ) {
			throw new Domain_Error( 'The weekday group lead must be scheduled Monday through Friday.', 400, 'weekday_required' );
		}
		if ( ! $clear && self::CART_GROUP === $kind ) {
			$profile          = Congregation_Profile::values();
			$configured_day   = (string) $profile['serviceCartDay'];
			$configured_index = Congregation_Profile::weekday_iso( $configured_day );
			if ( $configured_index !== (int) $date_value->format( 'N' ) ) {
				$day_label = Congregation_Profile::weekday_label( $configured_day );
				throw new Domain_Error(
					sprintf( 'Cart assignments must use the configured %s schedule day.', $day_label ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Allowlisted weekday label is serialized as REST data, not HTML.
					400,
					'cart_day_required'
				);
			}
		}
		if ( self::FIRST_WEEK_AFTERNOON_LEAD === $kind && (int) $date_value->format( 'j' ) > 7 ) {
			throw new Domain_Error( 'The first-week afternoon lead must be dated from the 1st through the 7th.', 400, 'first_week_required' );
		}
		$slot_key = self::slot_key( $kind, $date_value );
		$period   = self::assignment_period( $kind, $date_value );
		self::assert_active_month( $period['month'], $period['year'] );
		$notify_events = array();

		$result = Db::transaction(
			static function () use ( $wpdb, $kind, $date, $group_id, $expected_version, $expected_token, $clear, $participant_id, $slot_key, $period, &$notify_events ): array {
				$group_is_active = true;
				if ( $clear ) {
					$group_is_active = self::lock_group_for_clear( $group_id );
				} else {
					Security::lock_active_group_for_write( $group_id, Capabilities::MANAGE_SERVICE_SCHEDULE );
				}

				$participant         = null;
				$assignment_group_id = $group_id;
				if ( ! $clear && self::CART_GROUP !== $kind && null !== $participant_id ) {
					$participant         = self::lock_eligible_participant( $participant_id, $kind, $date );
					$assignment_group_id = (int) $participant['group_id'];
					if ( $group_id !== $assignment_group_id ) {
						throw new Domain_Error( 'The participant belongs to a different active group. Refresh and try again.', 409, 'participant_group_changed' );
					}
				}

				$table = Tables::name( 'service_schedule_assignments' );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id,kind,slot_key,assignment_date,group_id,participant_id,is_draft,row_version FROM %i WHERE kind = %s AND slot_key = %s LIMIT 1 FOR UPDATE',
						$table,
						$kind,
						$slot_key
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The service schedule slot could not be locked.' );
				}
				if ( null !== $existing && ! is_array( $existing ) ) {
					throw new \RuntimeException( 'The service schedule slot has an invalid database shape.' );
				}
				if ( is_array( $existing ) && (string) $existing['assignment_date'] !== $date ) {
					throw new Domain_Error(
						'This weekly slot is stored on a different date. Clear it before creating a replacement.',
						409,
						'slot_date_conflict'
					);
				}
				$current_version = is_array( $existing ) ? (int) $existing['row_version'] : 0;
				if ( $expected_version !== $current_version ) {
					throw new Domain_Error( 'This assignment changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
				}

				$state = self::month_state( $period['month'], $period['year'], true );
				if ( null !== $expected_token ) {
					self::assert_expected_month_state( $state, $expected_token );
				}
				$state_existing = self::state_assignment( $state['assignments'], $kind, $slot_key );
				if (
					(bool) $existing !== (bool) $state_existing
					|| (
						is_array( $existing )
						&& is_array( $state_existing )
						&& (
							(string) $existing['id'] !== (string) $state_existing['id']
							|| (int) $existing['row_version'] !== (int) $state_existing['row_version']
						)
					)
				) {
					throw new \RuntimeException( 'The service schedule slot changed while its month was being checkpointed.' );
				}

				if ( $clear ) {
					if ( ! is_array( $existing ) ) {
						if ( ! $group_is_active ) {
							throw new Domain_Error( 'No assignment exists in this inactive group slot.', 409, 'group_inactive' );
						}
						Security::require_audit( 'service_schedule.clear_noop', 'service_schedule', $kind . ':' . $slot_key, $group_id );
						return array(
							'success'    => true,
							'assignment' => null,
							'slotKey'    => $slot_key,
							'revisionId' => null,
							'stateToken' => $state['stateToken'],
						);
					}
					if ( $group_id !== (int) $existing['group_id'] ) {
						throw new Domain_Error( 'This assignment moved to another group. Refresh and try again.', 409, 'group_conflict' );
					}
					$revision_id = self::create_month_revision( $state, 'before_clear' );
					$deleted     = $wpdb->delete(
						$table,
						array(
							'id'          => (string) $existing['id'],
							'row_version' => $current_version,
						),
						array( '%s', '%d' )
					);
					if ( 1 !== Db::assert_write( $deleted, 'The service schedule assignment could not be cleared.' ) ) {
						throw new Domain_Error( 'This assignment changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
					}
					$new_state = self::month_state( $period['month'], $period['year'], true );
					self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
					// Nobody else saw a name that waits, so nobody is told that it is gone.
					$old_pid = self::CART_GROUP !== $kind && empty( $existing['is_draft'] ) ? (string) ( $existing['participant_id'] ?? '' ) : '';
					if ( '' !== $old_pid ) {
						$notify_events[] = array(
							'recipientId'    => $old_pid,
							'kind'           => 'assignment_removed',
							'category'       => 'field_service_meeting',
							'label'          => self::kind_notification_label( $kind ),
							'occurrenceDate' => (string) ( $existing['assignment_date'] ?? $date ),
							'previousDate'   => null,
						);
					}
					Security::require_audit(
						'service_schedule.clear',
						'service_schedule_revision',
						$revision_id,
						$group_id,
						'success',
						array(
							'kind'         => $kind,
							'assignmentId' => (string) $existing['id'],
							'month'        => $period['month'],
							'year'         => $period['year'],
						)
					);
					return array(
						'success'    => true,
						'assignment' => null,
						'slotKey'    => $slot_key,
						'revisionId' => $revision_id,
						'stateToken' => $new_state['stateToken'],
					);
				}

				$now         = Input::now();
				$actor_id    = get_current_user_id();
				$action      = is_array( $existing ) ? 'before_update' : 'before_create';
				$revision_id = self::create_month_revision( $state, $action );
				// A name that waits goes on waiting, whoever is chosen in its place; the same one stays as it was.
				$keeps_mark = is_array( $existing ) && ( ! empty( $existing['is_draft'] ) || self::is_same_assignee( $existing, $participant_id, $assignment_group_id ) );
				$is_draft   = $keeps_mark ? ! empty( $existing['is_draft'] ) : Schedule_Drafts::waits( Schedule_Drafts::SERVICE, $period['key'] );
				if ( ! is_array( $existing ) ) {
					$id = Input::uuid();
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'              => $id,
								'kind'            => $kind,
								'slot_key'        => $slot_key,
								'assignment_date' => $date,
								'group_id'        => $assignment_group_id,
								'participant_id'  => $participant_id,
								'is_draft'        => $is_draft ? 1 : 0,
								'row_version'     => 1,
								'created_by'      => $actor_id > 0 ? $actor_id : null,
								'updated_by'      => $actor_id > 0 ? $actor_id : null,
								'created_at'      => $now,
								'updated_at'      => $now,
							),
							array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
						),
						'The service schedule assignment could not be created.'
					);
					$version      = 1;
					$audit_action = 'service_schedule.create';
				} else {
					if ( $current_version >= 4294967295 ) {
						throw new Domain_Error( 'This assignment can no longer be versioned safely.', 409, 'version_exhausted' );
					}
					$id      = (string) $existing['id'];
					$version = $current_version + 1;
					$updated = $wpdb->update(
						$table,
						array(
							'assignment_date' => $date,
							'group_id'        => $assignment_group_id,
							'participant_id'  => $participant_id,
							'is_draft'        => $is_draft ? 1 : 0,
							'row_version'     => $version,
							'updated_by'      => $actor_id > 0 ? $actor_id : null,
							'updated_at'      => $now,
						),
						array(
							'id'          => $id,
							'row_version' => $current_version,
						),
						array( '%s', '%d', '%s', '%d', '%d', '%d', '%s' ),
						array( '%s', '%d' )
					);
					if ( 1 !== Db::assert_write( $updated, 'The service schedule assignment could not be updated.' ) ) {
						throw new Domain_Error( 'This assignment changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
					}
					$audit_action = 'service_schedule.update';
				}

				$new_state = self::month_state( $period['month'], $period['year'], true );
				self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
				if ( self::CART_GROUP !== $kind ) {
					// For notices a name that waits is no name.
					$old_pid = is_array( $existing ) && empty( $existing['is_draft'] ) ? (string) ( $existing['participant_id'] ?? '' ) : '';
					$new_pid = $is_draft ? '' : (string) ( $participant_id ?? '' );
					$label   = self::kind_notification_label( $kind );
					if ( $old_pid !== $new_pid ) {
						if ( '' !== $old_pid ) {
							$notify_events[] = array(
								'recipientId'    => $old_pid,
								'kind'           => 'assignment_removed',
								'category'       => 'field_service_meeting',
								'label'          => $label,
								'occurrenceDate' => (string) ( $existing['assignment_date'] ?? $date ),
								'previousDate'   => null,
							);
						}
						if ( '' !== $new_pid ) {
							$notify_events[] = array(
								'recipientId'    => $new_pid,
								'kind'           => 'assignment_assigned',
								'category'       => 'field_service_meeting',
								'label'          => $label,
								'occurrenceDate' => $date,
								'previousDate'   => null,
							);
						}
					}
				}
				Security::require_audit(
					$audit_action,
					'service_schedule_revision',
					$revision_id,
					$assignment_group_id,
					'success',
					array(
						'kind'         => $kind,
						'assignmentId' => $id,
						'month'        => $period['month'],
						'year'         => $period['year'],
					)
				);
				$participant_name = is_array( $participant )
					? trim( (string) $participant['first_name'] . ' ' . (string) $participant['last_name'] )
					: null;
				return array(
					'success'    => true,
					'assignment' => array(
						'id'              => $id,
						'kind'            => $kind,
						'slotKey'         => $slot_key,
						'date'            => $date,
						'groupId'         => $assignment_group_id,
						'participantId'   => $participant_id,
						'participantName' => $participant_name,
						'version'         => $version,
					) + ( $is_draft ? array( 'draft' => true ) : array() ),
					'revisionId' => $revision_id,
					'stateToken' => $new_state['stateToken'],
				);
			}
		);
		Notifications::queue_assignment_events( $notify_events );
		return $result;
	}

	/**
	 * Restore one complete server-owned calendar-month checkpoint.
	 *
	 * The current month is checkpointed first whenever it differs, so restoring
	 * a saved version is itself reversible. Assignment snapshots are never
	 * accepted from the client.
	 *
	 * @param string              $revision_id Saved revision identifier.
	 * @param array<string,mixed> $input       Expected current month token.
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 * @throws Domain_Error When authorization, concurrency, archive, structure, or current eligibility checks fail.
	 * @throws \RuntimeException When revision integrity, persistence, or mandatory auditing fails.
	 */
	public static function restore_month_revision( string $revision_id, array $input ): array {
		return self::restore_month_revision_authorized( $revision_id, $input, true );
	}

	/**
	 * Restore one month checkpoint for an already authenticated signed mobile route.
	 *
	 * The mobile trust boundary authenticates the administrator device, fixed
	 * service-schedule scope, request signature, timestamp, and nonce before reaching
	 * this method; that signed request stands in for the WordPress browser
	 * cookie. Every other guard is unchanged: fresh capability, active month,
	 * the caller's expected state token, the month structure, and revision
	 * integrity. The ordinary WordPress restore above still requires its cookie.
	 *
	 * @param string              $revision_id Saved revision identifier.
	 * @param array<string,mixed> $input       Expected current month token.
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	public static function restore_mobile_month_revision( string $revision_id, array $input ): array {
		return self::restore_month_revision_authorized( $revision_id, $input, false );
	}

	/**
	 * Restore one month checkpoint with an explicit transport-session policy.
	 *
	 * @param string              $revision_id             Saved revision identifier.
	 * @param array<string,mixed> $input                   Expected current month token.
	 * @param bool                $require_browser_session Whether the WordPress cookie session must be proven.
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	private static function restore_month_revision_authorized( string $revision_id, array $input, bool $require_browser_session ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'expectedToken' ), 'service schedule revision restore request' );
		$revision_id    = Input::id( $revision_id, 'revisionId' );
		$expected_token = self::expected_state_token( $input );

		$notify_events = array();
		$result        = Access::with_provisioning_lock(
			static function () use ( $wpdb, $revision_id, $expected_token, $require_browser_session, &$notify_events ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
				if ( $require_browser_session ) {
					Security::require_browser_session();
				}
				$revision_hint = self::revision_row( $revision_id, false );
				$month         = Input::integer( $revision_hint['month'] ?? 0, 1, 12, 'month' );
				$year          = Input::integer( $revision_hint['year'] ?? 0, 2000, 2200, 'year' );
				self::assert_active_month( $month, $year );

				return Db::transaction(
					static function () use ( $wpdb, $revision_id, $expected_token, $month, $year, $require_browser_session, &$notify_events ): array {
						$revision_preview = self::revision_row( $revision_id, false );
						if ( (int) $revision_preview['month'] !== $month || (int) $revision_preview['year'] !== $year ) {
							throw new Domain_Error(
								'The selected service-schedule version changed while it was being opened. Reload and try again.',
								409,
								'stale_service_schedule_revision'
							);
						}

						$state = self::month_state( $month, $year, true );
						self::assert_expected_month_state( $state, $expected_token );
						$revision = self::revision_row( $revision_id, true );
						if ( (int) $revision['month'] !== $month || (int) $revision['year'] !== $year ) {
							throw new Domain_Error(
								'The selected service-schedule version changed while it was being opened. Reload and try again.',
								409,
								'stale_service_schedule_revision'
							);
						}
						if ( ! hash_equals( (string) $revision['structure_hash'], (string) $state['structureHash'] ) ) {
							throw new Domain_Error(
								'This version no longer matches the month’s service-schedule configuration and cannot be restored safely.',
								409,
								'service_schedule_revision_structure_changed'
							);
						}

						$revision_assignments = self::revision_assignment_rows( $revision_id, true );
						self::assert_revision_integrity( $revision, $revision_assignments, $state );
						if ( hash_equals( (string) $revision['state_token'], (string) $state['stateToken'] ) ) {
							return array(
								'restored'             => count( $revision_assignments ),
								'revisionId'           => $revision_id,
								'checkpointRevisionId' => null,
								'stateToken'           => $state['stateToken'],
							);
						}

						self::validate_revision_assignments( $revision_assignments, $state );
						$checkpoint_id = self::create_month_revision( $state, 'before_restore', $revision_id );
						$deleted       = self::delete_month_assignments( $state['assignments'] );
						if ( count( $state['assignments'] ) !== $deleted ) {
							throw new \RuntimeException( 'The current service schedule month could not be replaced completely.' );
						}

						// Rows keep their ids, so open notices still name their duties.
						$revision_assignments = array_values( $revision_assignments );
						$restored_ids         = Db::restored_ids(
							Tables::name( 'service_schedule_assignments' ),
							array_map( static fn( array $assignment ): string => (string) ( $assignment['assignment_id'] ?? '' ), $revision_assignments )
						);
						foreach ( $revision_assignments as $index => $assignment ) {
							$participant_id = null === ( $assignment['participant_id'] ?? null ) ? null : (string) $assignment['participant_id'];
							// Who is in the slot now stays seen or waiting. Another name waits when it waited
							// as the version was saved: putting one back publishes nothing. Otherwise it is
							// like one chosen now.
							$now_there = self::state_assignment( $state['assignments'], (string) $assignment['kind'], (string) $assignment['slot_key'] );
							$is_draft  = null !== $now_there && self::is_same_assignee( $now_there, $participant_id, (int) $assignment['group_id'] )
								? ! empty( $now_there['is_draft'] )
								: ! empty( $assignment['is_draft'] ) || Schedule_Drafts::waits( Schedule_Drafts::SERVICE, sprintf( '%04d-%02d', $year, $month ) );
							$data      = array(
								'id'              => $restored_ids[ $index ],
								'kind'            => (string) $assignment['kind'],
								'slot_key'        => (string) $assignment['slot_key'],
								'assignment_date' => (string) $assignment['assignment_date'],
								'group_id'        => (int) $assignment['group_id'],
								'participant_id'  => $participant_id,
								'is_draft'        => $is_draft ? 1 : 0,
								'row_version'     => (int) $assignment['row_version'],
								'created_by'      => null === ( $assignment['assignment_created_by'] ?? null )
									? null
									: (int) $assignment['assignment_created_by'],
								'updated_by'      => null === ( $assignment['assignment_updated_by'] ?? null )
									? null
									: (int) $assignment['assignment_updated_by'],
								'created_at'      => (string) $assignment['assignment_created_at'],
								'updated_at'      => (string) $assignment['assignment_updated_at'],
							);
							Db::assert_write(
								$wpdb->insert(
									Tables::name( 'service_schedule_assignments' ),
									$data,
									array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
								),
								'Service schedule revision assignments could not be restored.'
							);
						}

						$new_state = self::month_state( $month, $year, true );
						if ( ! hash_equals( (string) $revision['state_token'], (string) $new_state['stateToken'] ) ) {
							throw new \RuntimeException( 'The selected service-schedule version could not be restored exactly.' );
						}
						$notify_events = self::diff_notification_events( $state['assignments'], $new_state['assignments'] );
						self::prune_month_revisions( $month, $year, array( $checkpoint_id, $revision_id ) );
						Security::require_audit(
							'service_schedule.month.revision.restore',
							'service_schedule_revision',
							$revision_id,
							null,
							'success',
							array(
								'month'      => $month,
								'year'       => $year,
								'restored'   => count( $revision_assignments ),
								'checkpoint' => $checkpoint_id,
								'source'     => $require_browser_session ? 'browser' : 'mobile',
							)
						);
						return array(
							'restored'             => count( $revision_assignments ),
							'revisionId'           => $revision_id,
							'checkpointRevisionId' => $checkpoint_id,
							'stateToken'           => $new_state['stateToken'],
						);
					}
				);
			}
		);
		Notifications::queue_assignment_events( $notify_events );
		return $result;
	}

	/**
	 * Whether a slot already has this publisher, or this group for the carts.
	 *
	 * @param array<string,mixed> $slot           Stored slot.
	 * @param string|null         $participant_id Publisher; null for the carts.
	 * @param int                 $group_id       Group.
	 */
	private static function is_same_assignee( array $slot, ?string $participant_id, int $group_id ): bool {
		return null === $participant_id
			? (int) ( $slot['group_id'] ?? 0 ) === $group_id
			: (string) ( $slot['participant_id'] ?? '' ) === $participant_id;
	}

	/**
	 * The month that owns an assignment, by its date: the month of its week's
	 * Monday, and for the first-week afternoon lead the month of the date itself.
	 *
	 * @param string $kind Assignment kind.
	 * @param string $date Assignment date (Y-m-d).
	 * @return string YYYY-MM.
	 */
	public static function owner_month( string $kind, string $date ): string {
		return self::assignment_period( $kind, new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )['key'];
	}

	/**
	 * The names that wait to be published, for Schedule_Drafts, which checks who asks.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array<int,array<string,mixed>>
	 * @phpstan-return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function draft_picks( string $from_month, string $to_month ): array {
		$picks = array();
		foreach ( self::waiting_rows( $from_month, $to_month, false ) as $row ) {
			$kind    = (string) $row['kind'];
			$is_cart = self::CART_GROUP === $kind;
			$picks[] = array(
				'key'           => (string) $row['id'],
				'month'         => self::owner_month( $kind, (string) $row['assignment_date'] ),
				'date'          => (string) $row['assignment_date'],
				'held'          => true,
				'meeting'       => '',
				'participantId' => $is_cart ? '' : (string) ( $row['participant_id'] ?? '' ),
				'name'          => $is_cart ? (string) ( $row['group_label'] ?? '' ) : trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'label'         => self::kind_notification_label( $kind ),
				'context'       => '',
				'changedAt'     => (string) ( empty( $row['updated_at'] ) ? $row['created_at'] ?? '' : $row['updated_at'] ),
			);
		}
		return $picks;
	}

	/**
	 * Let everyone see the names of a month that wait. Schedule_Drafts::publish()
	 * calls it under its locks and sends the notices it returns.
	 *
	 * The version of a row stays: nobody has to open the schedule again because
	 * it was published.
	 *
	 * @param string $month Month (YYYY-MM).
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string}>
	 * @throws \RuntimeException When the names cannot be read or saved safely.
	 */
	public static function publish_drafts( string $month ): array {
		global $wpdb;
		$rows = self::waiting_rows( $month, $month, true );
		foreach ( $rows as $row ) {
			Db::assert_write(
				$wpdb->update( Tables::name( 'service_schedule_assignments' ), array( 'is_draft' => 0 ), array( 'id' => (string) $row['id'] ), array( '%d' ), array( '%s' ) ),
				'The service schedule could not be published.'
			);
		}
		return self::diff_notification_events( array(), array_map( static fn( array $row ): array => array( 'is_draft' => 0 ) + $row, $rows ) );
	}

	/**
	 * The assignments of some months that wait to be published.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @param bool   $for_update Whether to lock them, inside a transaction.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function waiting_rows( string $from_month, string $to_month, bool $for_update ): array {
		global $wpdb;
		$zone = new \DateTimeZone( 'UTC' );
		// A weekly slot may have its date in the first days of the next month.
		$end    = ( new \DateTimeImmutable( $to_month . '-01', $zone ) )->modify( '+1 month' )->modify( '+7 days' )->format( 'Y-m-d' );
		$tables = $for_update
			? array( Tables::name( 'service_schedule_assignments' ) )
			: array( Tables::name( 'service_schedule_assignments' ), Tables::name( 'groups' ), Tables::name( 'participants' ) );
		$select = $for_update
			? 'SELECT a.* FROM %i a'
			: 'SELECT a.*,g.label AS group_label,p.first_name,p.last_name FROM %i a LEFT JOIN %i g ON g.id = a.group_id LEFT JOIN %i p ON p.id = a.participant_id';
		$rows   = self::read_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One table for each %i of the chosen clause.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clauses chosen above.
				$select . ' WHERE a.is_draft = 1 AND a.assignment_date >= %s AND a.assignment_date < %s ORDER BY a.assignment_date,a.kind,a.id LIMIT %d' . ( $for_update ? ' FOR UPDATE' : '' ),
				...array( ...$tables, $from_month . '-01', $end, self::REVISION_ROW_LIMIT + 1 )
			),
			'The draft of the service schedule could not be read safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The draft of the service schedule is too large to read safely.' );
		}
		return array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $from_month, $to_month ): bool {
					$owner = self::owner_month( (string) $row['kind'], (string) $row['assignment_date'] );
					return $owner >= $from_month && $owner <= $to_month;
				}
			)
		);
	}

	/**
	 * Resolve a plain-language label for a personal service-schedule kind.
	 *
	 * @param string $kind Service-schedule kind slug.
	 */
	private static function kind_notification_label( string $kind ): string {
		$kinds = Congregation_Profile::service_schedule_kinds();
		$label = trim( (string) ( $kinds[ $kind ]['label'] ?? '' ) );
		return '' !== $label ? $label : 'Field service conductor';
	}

	/**
	 * Diff two service-schedule month assignment lists into inbox notification events.
	 *
	 * A name that waits to be published is no name, before and after.
	 *
	 * @param list<array<string,mixed>> $before Assignments before restore.
	 * @param list<array<string,mixed>> $after  Assignments after restore.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string}>
	 */
	private static function diff_notification_events( array $before, array $after ): array {
		$index   = static function ( array $rows ): array {
			$map = array();
			foreach ( $rows as $row ) {
				$kind = (string) ( $row['kind'] ?? '' );
				$pid  = trim( (string) ( $row['participant_id'] ?? '' ) );
				if ( self::CART_GROUP === $kind || '' === $pid || ! empty( $row['is_draft'] ) ) {
					continue;
				}
				$key         = $kind . '|' . (string) ( $row['slot_key'] ?? '' );
				$map[ $key ] = array(
					'kind'          => $kind,
					'participantId' => $pid,
					'date'          => (string) ( $row['assignment_date'] ?? '' ),
				);
			}
			return $map;
		};
		$old_map = $index( $before );
		$new_map = $index( $after );
		$events  = array();
		foreach ( $old_map as $key => $old ) {
			$new = $new_map[ $key ] ?? null;
			if ( null === $new || $new['participantId'] !== $old['participantId'] ) {
				$events[] = array(
					'recipientId'    => $old['participantId'],
					'kind'           => 'assignment_removed',
					'category'       => 'field_service_meeting',
					'label'          => self::kind_notification_label( $old['kind'] ),
					'occurrenceDate' => $old['date'],
					'previousDate'   => null,
				);
			}
		}
		foreach ( $new_map as $key => $new ) {
			$old = $old_map[ $key ] ?? null;
			if ( null === $old || $old['participantId'] !== $new['participantId'] ) {
				$events[] = array(
					'recipientId'    => $new['participantId'],
					'kind'           => 'assignment_assigned',
					'category'       => 'field_service_meeting',
					'label'          => self::kind_notification_label( $new['kind'] ),
					'occurrenceDate' => $new['date'],
					'previousDate'   => null,
				);
			}
		}
		return $events;
	}

	/**
	 * Lock a stored group for an exact existing-slot clear.
	 *
	 * The service capability is congregation-wide, so rechecking it after the group
	 * lock proves that the actor still covers every active group without requiring
	 * an impossible active scope for an inactive or soft-deleted historical group.
	 *
	 * @param int $group_id Submitted group identifier.
	 * @return bool Whether the locked group is currently active.
	 * @throws \LogicException When called outside a managed transaction.
	 * @throws Domain_Error When congregation-wide authorization or the group is invalid.
	 * @throws \RuntimeException When the authoritative group lock cannot be verified.
	 */
	private static function lock_group_for_clear( int $group_id ): bool {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'The service schedule group clear lock requires a managed transaction.' );
		}
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$active = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT active FROM %i WHERE id = %d LIMIT 1 FOR UPDATE',
				$table,
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The service schedule group could not be locked.' );
		}
		if ( ! is_numeric( $active ) || ! in_array( (int) $active, array( 0, 1 ), true ) ) {
			throw new Domain_Error( 'The service schedule group is no longer available.', 409, 'group_unavailable' );
		}
		Security::require_cap( Capabilities::MANAGE_SERVICE_SCHEDULE );
		return 1 === (int) $active;
	}

	/**
	 * Lock and validate one participant for an assignment kind.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param string $kind           Assignment kind.
	 * @param string $date           Exact validated assignment date.
	 * @return array<string,mixed> Locked minimal participant row.
	 * @throws Domain_Error When the participant is inactive or ineligible.
	 * @throws \RuntimeException When the authoritative participant read fails.
	 */
	private static function lock_eligible_participant( string $participant_id, string $kind, string $date ): array {
		global $wpdb;
		$table = Tables::name( 'participants' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id,first_name,last_name,active,is_elder,is_ministerial_servant,join_date,leave_date,away_periods,private_payload_encrypted FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				$table,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The selected participant could not be locked.' );
		}
		if ( ! is_array( $row ) || 1 !== (int) $row['active'] || (int) $row['group_id'] <= 0 ) {
			throw new Domain_Error( 'The selected participant is no longer active.', 409, 'participant_inactive' );
		}
		$is_elder   = 1 === (int) $row['is_elder'];
		$is_servant = 1 === (int) $row['is_ministerial_servant'];
		if ( self::FIRST_WEEK_AFTERNOON_LEAD === $kind && ! $is_elder ) {
			throw new Domain_Error( 'The first-week afternoon lead must be an active elder.', 400, 'elder_required' );
		}
		if ( self::WEEKDAY_GROUP_LEAD === $kind && ! $is_elder && ! $is_servant ) {
			throw new Domain_Error( 'The weekday group lead must be an active elder or ministerial servant.', 400, 'appointed_brother_required' );
		}
		if ( ! self::membership_covers_date( $row, $date ) ) {
			throw new Domain_Error( 'The selected participant is not a congregation member on that assignment date.', 409, 'participant_membership_date' );
		}
		if ( self::is_away_on_date( $row, $date ) ) {
			throw new Domain_Error( 'The selected participant is recorded as away on that assignment date.', 409, 'participant_away' );
		}
		return $row;
	}

	/**
	 * Whether a participant has a full-absence away period covering one date.
	 *
	 * Only whole-week (days = "both") absences are consulted: the midweek/weekend
	 * away scopes are meeting-day specific and do not bear on weekday service-group
	 * assignments. Away periods normally live in the encrypted private payload,
	 * but the legacy column is also selected until every participant is migrated.
	 * Field_Service_Meetings reads a conductor's absence with the same rule.
	 *
	 * @param array<string,mixed> $row  Participant row including encrypted and legacy availability storage.
	 * @param string              $date Validated assignment date.
	 */
	public static function is_away_on_date( array $row, string $date ): bool {
		return array() !== self::away_dates_among( $row, array( $date ) );
	}

	/**
	 * The dates of a list a participant is away on, by the rule of is_away_on_date().
	 *
	 * The away periods are decrypted once, however many dates are asked about.
	 *
	 * @param array<string,mixed> $row   Participant row including encrypted and legacy availability storage.
	 * @param string[]            $dates Validated dates.
	 * @return list<string>
	 */
	public static function away_dates_among( array $row, array $dates ): array {
		$away_periods_cache = null;
		return self::away_dates_among_cached( $row, $dates, $away_periods_cache );
	}

	/**
	 * The dates of a list a participant is away on, optionally reusing a request-local away-period cache.
	 *
	 * @param array<string,mixed>            $row                Participant row including encrypted and legacy availability storage.
	 * @param string[]                       $dates              Validated dates.
	 * @param array<string,list<mixed>>|null $away_periods_cache Optional request-local cache keyed by participant ID and group ID.
	 * @return list<string>
	 */
	private static function away_dates_among_cached( array $row, array $dates, ?array &$away_periods_cache = null ): array {
		$periods = self::decoded_away_periods( $row, $away_periods_cache );
		$away    = array();
		foreach ( $dates as $date ) {
			foreach ( $periods as $period ) {
				if ( is_array( $period )
					&& 'both' === ( $period['days'] ?? 'both' )
					&& $date >= (string) ( $period['start'] ?? '' )
					&& $date <= (string) ( $period['end'] ?? '' ) ) {
					$away[] = $date;
					break;
				}
			}
		}
		return $away;
	}

	/**
	 * Decrypt and decode a participant's away periods, reusing a request-local cache when provided.
	 *
	 * @param array<string,mixed>            $row                Participant row including encrypted and legacy availability storage.
	 * @param array<string,list<mixed>>|null $away_periods_cache Optional request-local cache keyed by participant ID and group ID.
	 * @return list<mixed>
	 */
	private static function decoded_away_periods( array $row, ?array &$away_periods_cache = null ): array {
		$rules_row = $row;
		$cache_key = null;
		if ( ! empty( $row['participant_id'] ) ) {
			// Joined assignment rows use id for the assignment; participant
			// encryption is authenticated against the participant identifier and
			// its current group, independently of the assignment's historical owner.
			$participant_id       = (string) $row['participant_id'];
			$participant_group_id = (int) ( $row['participant_group_id'] ?? 0 );
			$rules_row['id']      = $participant_id;
			if ( $participant_group_id > 0 ) {
				$rules_row['group_id'] = $participant_group_id;
			}
			if ( null !== $away_periods_cache ) {
				$effective_group_id = $participant_group_id > 0 ? $participant_group_id : (int) ( $row['group_id'] ?? 0 );
				$cache_key          = $participant_id . "\0" . (string) $effective_group_id;
				if ( array_key_exists( $cache_key, $away_periods_cache ) ) {
					return $away_periods_cache[ $cache_key ];
				}
			}
		}
		$decoded = json_decode( (string) ( Participants::rules_row( $rules_row )['away_periods'] ?? '[]' ), true );
		$periods = is_array( $decoded ) ? array_values( $decoded ) : array();
		if ( null !== $cache_key && null !== $away_periods_cache ) {
			$away_periods_cache[ $cache_key ] = $periods;
		}
		return $periods;
	}

	/**
	 * Read appointed candidates and apply the same exact-date rules as a write.
	 *
	 * @param string $kind Validated participant-backed assignment kind.
	 * @param string $date Validated exact assignment date.
	 * @return list<array{id:string,groupId:int,name:string}>
	 * @throws Domain_Error When the candidate result exceeds its safe bound.
	 * @throws \RuntimeException When the authoritative candidate read cannot be completed.
	 */
	private static function eligible_candidates_for_date_authorized( string $kind, string $date ): array {
		global $wpdb;
		$participants_table = Tables::name( 'participants' );
		$groups_table       = Tables::name( 'groups' );
		$role_clause        = self::FIRST_WEEK_AFTERNOON_LEAD === $kind
			? 'p.is_elder = 1'
			: '(p.is_elder = 1 OR p.is_ministerial_servant = 1)';
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The role clause is selected only from the two fixed strings above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id,p.group_id,p.first_name,p.last_name,p.active,p.is_elder,p.is_ministerial_servant,p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE p.active = 1 AND $role_clause
				   AND (p.join_date IS NULL OR p.join_date <= %s)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name,p.first_name,p.id LIMIT %d",
				$participants_table,
				$groups_table,
				$date,
				$date,
				self::MAX_CANDIDATES + 1
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The exact-date service candidate directory could not be read.' );
		}
		if ( count( $rows ) > self::MAX_CANDIDATES ) {
			throw new Domain_Error( 'There are too many eligible participants to display safely.', 413, 'too_many_candidates' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$candidate = self::exact_date_candidate_projection( $row, $date );
			if ( null !== $candidate ) {
				$out[] = $candidate;
			}
		}
		return $out;
	}

	/**
	 * Return a minimized projection only when exact-date write rules allow it.
	 *
	 * @param array<string,mixed> $row  Internal participant rules row.
	 * @param string              $date Validated exact assignment date.
	 * @return array{id:string,groupId:int,name:string}|null
	 */
	private static function exact_date_candidate_projection( array $row, string $date ): ?array {
		if ( ! self::membership_covers_date( $row, $date ) || self::is_away_on_date( $row, $date ) ) {
			return null;
		}
		return array(
			'id'      => (string) $row['id'],
			'groupId' => (int) $row['group_id'],
			'name'    => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
		);
	}

	/**
	 * Check whether stored membership dates cover one exact date.
	 *
	 * @param array<string,mixed> $row  Participant row containing join/leave dates.
	 * @param string              $date Validated assignment date.
	 * @throws \RuntimeException When a stored membership date is malformed.
	 */
	public static function membership_covers_date( array $row, string $date ): bool {
		try {
			$join  = Input::date( $row['join_date'] ?? null, 'stored participant join date', true );
			$leave = Input::date( $row['leave_date'] ?? null, 'stored participant leave date', true );
		} catch ( Domain_Error $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integrity failure; never rendered directly.
			throw new \RuntimeException( 'A stored participant membership date is invalid.', 0, $error );
		}
		return ( null === $join || $join <= $date )
			&& ( null === $leave || $leave >= $date );
	}

	/**
	 * Return the minimum date window needed by the month controls.
	 *
	 * The values are clipped to the requested ISO-week window so the console can
	 * filter exact assignment dates without disclosing membership dates outside
	 * the schedule currently being viewed.
	 *
	 * @param array<string,mixed> $row          Participant row containing join/leave dates.
	 * @param string              $window_start Inclusive validated window start.
	 * @param string              $window_end   Exclusive validated window end.
	 * @return array{from:string,through:string}|null Clipped inclusive eligibility window,
	 *         or null when the stored membership range is invalid (the participant is
	 *         then omitted from the directory rather than failing the whole month read).
	 */
	private static function candidate_eligibility_window( array $row, string $window_start, string $window_end ): ?array {
		try {
			$join  = Input::date( $row['join_date'] ?? null, 'stored participant join date', true );
			$leave = Input::date( $row['leave_date'] ?? null, 'stored participant leave date', true );
		} catch ( Domain_Error $error ) {
			unset( $error );
			return null;
		}

		$last_date = ( new \DateTimeImmutable( $window_end, new \DateTimeZone( 'UTC' ) ) )
			->modify( '-1 day' )
			->format( 'Y-m-d' );
		$from      = null === $join || $join < $window_start ? $window_start : $join;
		$through   = null === $leave || $leave > $last_date ? $last_date : $leave;
		if ( $from > $through ) {
			// A single inverted membership range must not 500 the whole console;
			// exclude the participant instead. Writes now reject join > leave, so
			// this only ever fires for legacy/imported rows.
			return null;
		}

		return array(
			'from'    => $from,
			'through' => $through,
		);
	}

	/**
	 * Return a validated calendar-month range.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{month:int,year:int,key:string,start:string,end:string}
	 */
	private static function period( int $month, int $year ): array {
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );
		$start = sprintf( '%04d-%02d-01', $year, $month );
		return array(
			'month' => $month,
			'year'  => $year,
			'key'   => sprintf( '%04d-%02d', $year, $month ),
			'start' => $start,
			'end'   => ( new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) ) )
				->modify( '+1 month' )
				->format( 'Y-m-d' ),
		);
	}

	/**
	 * Resolve the single revision/archive month that owns one service slot.
	 *
	 * Weekly kinds belong to the calendar month containing their ISO-week
	 * Monday. The first-week monthly slot belongs to its exact date month.
	 * This keeps an overlapping ISO week out of two revision histories.
	 *
	 * @param string             $kind Assignment kind.
	 * @param \DateTimeImmutable $date Exact UTC assignment date.
	 * @return array{month:int,year:int,key:string,start:string,end:string}
	 */
	private static function assignment_period( string $kind, \DateTimeImmutable $date ): array {
		$owner_date = self::FIRST_WEEK_AFTERNOON_LEAD === $kind
			? $date
			: $date->modify( sprintf( '-%d days', (int) $date->format( 'N' ) - 1 ) );
		return self::period( (int) $owner_date->format( 'n' ), (int) $owner_date->format( 'Y' ) );
	}

	/**
	 * Read one complete bounded owner-month state, optionally locking live rows.
	 *
	 * Rows are queried through six days beyond month-end because a weekly slot
	 * owned by the month may retain an exact Saturday or Sunday date in the next
	 * calendar month. PHP then applies the authoritative ownership function.
	 *
	 * @param int  $month      Owner month.
	 * @param int  $year       Owner year.
	 * @param bool $for_update Whether returned live rows must be locked.
	 * @return array{
	 *   month:int,
	 *   year:int,
	 *   assignments:list<array<string,mixed>>,
	 *   structureHash:string,
	 *   stateToken:string
	 * }
	 * @throws \RuntimeException When complete state cannot be read or validated.
	 */
	private static function month_state( int $month, int $year, bool $for_update ): array {
		global $wpdb;
		$period    = self::period( $month, $year );
		$query_end = ( new \DateTimeImmutable( $period['end'], new \DateTimeZone( 'UTC' ) ) )
			->modify( '+7 days' )
			->format( 'Y-m-d' );
		$query     = $for_update
			? 'SELECT * FROM %i
			   WHERE assignment_date >= %s AND assignment_date < %s
			   ORDER BY BINARY id LIMIT 3001 FOR UPDATE'
			: 'SELECT * FROM %i
			   WHERE assignment_date >= %s AND assignment_date < %s
			   ORDER BY BINARY id LIMIT 3001';
		$rows      = self::read_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
				$query,
				Tables::name( 'service_schedule_assignments' ),
				$period['start'],
				$query_end
			),
			'The complete service schedule month could not be read safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The service schedule month is too large to read safely.' );
		}

		$assignments = array();
		foreach ( $rows as $row ) {
			$assignment = self::normalize_assignment_state_row( $row );
			$date       = new \DateTimeImmutable( (string) $assignment['assignment_date'], new \DateTimeZone( 'UTC' ) );
			$owner      = self::assignment_period( (string) $assignment['kind'], $date );
			if ( $owner['key'] === $period['key'] ) {
				$assignments[] = $assignment;
			}
		}
		if ( count( $assignments ) > self::MAX_ASSIGNMENTS ) {
			throw new \RuntimeException( 'The service schedule month exceeds its safe assignment limit.' );
		}

		$hashes = self::month_state_hashes( $month, $year, $assignments );
		return array(
			'month'         => $month,
			'year'          => $year,
			'assignments'   => $assignments,
			'structureHash' => $hashes['structureHash'],
			'stateToken'    => $hashes['stateToken'],
		);
	}

	/**
	 * Normalize and validate all fields authenticated by a live state token.
	 *
	 * With them comes is_draft, which no token holds.
	 *
	 * @param array<string,mixed> $row Live-shaped assignment row.
	 * @return array<string,mixed> Canonical assignment state row.
	 * @throws \RuntimeException When a stored assignment is malformed.
	 */
	private static function normalize_assignment_state_row( array $row ): array {
		try {
			$id       = Input::id( $row['id'] ?? null, 'stored assignment id' );
			$kind     = Input::enum(
				$row['kind'] ?? null,
				array( self::CART_GROUP, self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ),
				'stored assignment kind'
			);
			$slot_key = Input::id( $row['slot_key'] ?? null, 'stored slot key' );
			$date     = Input::date( $row['assignment_date'] ?? null, 'stored assignment date' );
		} catch ( Domain_Error $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Prior validation detail is retained for internal diagnostics only.
			throw new \RuntimeException( 'A stored service schedule assignment is invalid.', 0, $error );
		}
		if ( null === $date ) {
			throw new \RuntimeException( 'A stored service schedule assignment date is invalid.' );
		}
		$date_value = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		if ( self::slot_key( $kind, $date_value ) !== $slot_key ) {
			throw new \RuntimeException( 'A stored service schedule slot key is inconsistent.' );
		}
		if ( self::WEEKDAY_GROUP_LEAD === $kind && (int) $date_value->format( 'N' ) > 5 ) {
			throw new \RuntimeException( 'A stored weekday service assignment has a weekend date.' );
		}
		if ( self::FIRST_WEEK_AFTERNOON_LEAD === $kind && (int) $date_value->format( 'j' ) > 7 ) {
			throw new \RuntimeException( 'A stored first-week service assignment is outside the first seven days.' );
		}

		$participant_id = null;
		if ( null !== ( $row['participant_id'] ?? null ) ) {
			try {
				$participant_id = Input::id( $row['participant_id'], 'stored participant id' );
			} catch ( Domain_Error $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Prior validation detail is retained for internal diagnostics only.
				throw new \RuntimeException( 'A stored service schedule participant identifier is invalid.', 0, $error );
			}
		}
		if ( self::CART_GROUP === $kind ? null !== $participant_id : null === $participant_id ) {
			throw new \RuntimeException( 'A stored service schedule assignee relationship is invalid.' );
		}

		$group_id    = self::stored_positive_integer( $row['group_id'] ?? null, 65535, 'group identifier' );
		$row_version = self::stored_positive_integer( $row['row_version'] ?? null, 4294967295, 'row version' );
		$created_by  = self::stored_optional_user_id( $row['created_by'] ?? null );
		$updated_by  = self::stored_optional_user_id( $row['updated_by'] ?? null );
		$created_at  = self::stored_timestamp( $row['created_at'] ?? null, 'creation timestamp' );
		$updated_at  = self::stored_timestamp( $row['updated_at'] ?? null, 'update timestamp' );

		return array(
			'id'              => $id,
			'kind'            => $kind,
			'slot_key'        => $slot_key,
			'assignment_date' => $date,
			'group_id'        => $group_id,
			'participant_id'  => $participant_id,
			'is_draft'        => empty( $row['is_draft'] ) ? 0 : 1,
			'row_version'     => $row_version,
			'created_by'      => $created_by,
			'updated_by'      => $updated_by,
			'created_at'      => $created_at,
			'updated_at'      => $updated_at,
		);
	}

	/**
	 * Validate a positive integer read from plugin-owned storage.
	 *
	 * @param mixed  $value Stored value.
	 * @param int    $max   Maximum accepted value.
	 * @param string $field Internal field label.
	 * @throws \RuntimeException When the stored value is not a bounded positive integer.
	 */
	private static function stored_positive_integer( mixed $value, int $max, string $field ): int {
		if ( ! is_numeric( $value ) || (string) (int) $value !== (string) $value ) {
			// Some database drivers return unsigned integers as integers, while
			// wpdb normally returns strings. Normalize both representations.
			if ( ! is_int( $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller-owned internal label.
				throw new \RuntimeException( sprintf( 'A stored service schedule %s is invalid.', $field ) );
			}
		}
		$integer = (int) $value;
		if ( $integer < 1 || $integer > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller-owned internal label.
			throw new \RuntimeException( sprintf( 'A stored service schedule %s is invalid.', $field ) );
		}
		return $integer;
	}

	/**
	 * Validate an optional WordPress user ID from plugin-owned storage.
	 *
	 * @param mixed $value Stored user ID.
	 * @throws \RuntimeException When a non-null stored ID is invalid.
	 */
	private static function stored_optional_user_id( mixed $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		return self::stored_positive_integer( $value, PHP_INT_MAX, 'user identifier' );
	}

	/**
	 * Validate a UTC database timestamp from plugin-owned storage.
	 *
	 * @param mixed  $value Stored timestamp.
	 * @param string $field Internal field label.
	 * @throws \RuntimeException When the stored timestamp is malformed.
	 */
	private static function stored_timestamp( mixed $value, string $field ): string {
		$timestamp = is_string( $value ) ? $value : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $timestamp ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller-owned internal label.
			throw new \RuntimeException( sprintf( 'A stored service schedule %s is invalid.', $field ) );
		}
		return $timestamp;
	}

	/**
	 * Produce the logical month structure hash and assignment state token.
	 *
	 * @param int                       $month       Owner month.
	 * @param int                       $year        Owner year.
	 * @param list<array<string,mixed>> $assignments Canonical live assignments.
	 * @return array{structureHash:string,stateToken:string}
	 * @throws \RuntimeException When configuration or canonical encoding is invalid.
	 */
	private static function month_state_hashes( int $month, int $year, array $assignments ): array {
		$definitions = Congregation_Profile::service_schedule_kinds();
		$kinds       = array();
		foreach ( array( self::CART_GROUP, self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ) as $kind ) {
			$definition = $definitions[ $kind ] ?? null;
			if ( ! is_array( $definition ) || ! array_key_exists( 'enabled', $definition ) ) {
				throw new \RuntimeException( 'The service schedule kind configuration is invalid.' );
			}
			$kinds[] = array(
				'id'      => $kind,
				'enabled' => true === $definition['enabled'],
			);
		}
		$profile        = Congregation_Profile::values();
		$structure_hash = self::canonical_hash(
			array(
				'formatVersion' => self::REVISION_FORMAT_VERSION,
				'month'         => $month,
				'year'          => $year,
				'cartDay'       => (string) $profile['serviceCartDay'],
				'kinds'         => $kinds,
			)
		);
		return array(
			'structureHash' => $structure_hash,
			'stateToken'    => self::assignment_state_token( $structure_hash, $assignments ),
		);
	}

	/**
	 * Hash one complete service-schedule assignment set.
	 *
	 * Assignment IDs are excluded because restoration intentionally creates
	 * fresh UUIDs. Every other persisted field is authenticated.
	 *
	 * @param string                    $structure_hash Owner-month structure digest.
	 * @param list<array<string,mixed>> $assignments   Canonical assignment rows.
	 */
	private static function assignment_state_token( string $structure_hash, array $assignments ): string {
		usort(
			$assignments,
			static function ( array $left, array $right ): int {
				return strcmp(
					(string) ( $left['kind'] ?? '' ) . "\0" . (string) ( $left['slot_key'] ?? '' ),
					(string) ( $right['kind'] ?? '' ) . "\0" . (string) ( $right['slot_key'] ?? '' )
				);
			}
		);
		$slots = array_map(
			static fn( array $row ): array => array(
				'kind'            => (string) ( $row['kind'] ?? '' ),
				'slot_key'        => (string) ( $row['slot_key'] ?? '' ),
				'assignment_date' => (string) ( $row['assignment_date'] ?? '' ),
				'group_id'        => (int) ( $row['group_id'] ?? 0 ),
				'participant_id'  => null === ( $row['participant_id'] ?? null ) ? null : (string) $row['participant_id'],
				'row_version'     => (int) ( $row['row_version'] ?? 0 ),
				'created_by'      => null === ( $row['created_by'] ?? null ) ? null : (int) $row['created_by'],
				'updated_by'      => null === ( $row['updated_by'] ?? null ) ? null : (int) $row['updated_by'],
				'created_at'      => (string) ( $row['created_at'] ?? '' ),
				'updated_at'      => (string) ( $row['updated_at'] ?? '' ),
			),
			$assignments
		);
		return self::canonical_hash(
			array(
				'structureHash' => $structure_hash,
				'assignments'   => $slots,
			)
		);
	}

	/**
	 * Canonically hash a scalar/list structure.
	 *
	 * @param array<string,mixed> $value Canonical value.
	 * @throws \RuntimeException When canonical JSON encoding fails.
	 */
	private static function canonical_hash( array $value ): string {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new \RuntimeException( 'Service schedule state could not be encoded safely.' );
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Validate an opaque month token from a destructive request.
	 *
	 * @param array<string,mixed> $input Request object.
	 * @throws Domain_Error When the token is absent or malformed.
	 */
	private static function expected_state_token( array $input ): string {
		$token = $input['expectedToken'] ?? null;
		if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new Domain_Error( 'A valid service schedule state token is required.', 400, 'invalid_state_token' );
		}
		return $token;
	}

	/**
	 * Reject a mutation based on stale month state.
	 *
	 * @param array<string,mixed> $state          Locked current state.
	 * @param string              $expected_token Submitted token.
	 * @throws Domain_Error When the submitted token is stale.
	 */
	private static function assert_expected_month_state( array $state, string $expected_token ): void {
		if ( ! hash_equals( (string) $state['stateToken'], $expected_token ) ) {
			throw new Domain_Error(
				'This service schedule month changed after you opened it. Reload and try again.',
				409,
				'service_schedule_state_conflict'
			);
		}
	}

	/**
	 * Find one exact slot in an authenticated month state.
	 *
	 * @param list<array<string,mixed>> $assignments Assignment rows.
	 * @param string                    $kind        Assignment kind.
	 * @param string                    $slot_key    Stored slot key.
	 * @return array<string,mixed>|null
	 */
	private static function state_assignment( array $assignments, string $kind, string $slot_key ): ?array {
		foreach ( $assignments as $assignment ) {
			if (
				(string) ( $assignment['kind'] ?? '' ) === $kind
				&& (string) ( $assignment['slot_key'] ?? '' ) === $slot_key
			) {
				return $assignment;
			}
		}
		return null;
	}

	/**
	 * Save one complete server-owned month checkpoint.
	 *
	 * @param array<string,mixed> $state                     Locked current state.
	 * @param string              $action                    Checkpoint reason.
	 * @param string|null         $restored_from_revision_id Revision being restored.
	 * @throws Domain_Error|\RuntimeException When action validation, transaction state, or persistence fails.
	 */
	private static function create_month_revision( array $state, string $action, ?string $restored_from_revision_id = null ): string {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \RuntimeException( 'A service schedule checkpoint requires an active transaction.' );
		}
		$action      = Input::enum( $action, self::REVISION_ACTIONS, 'service schedule revision action' );
		$revision_id = Input::uuid();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'service_schedule_revisions' ),
				array(
					'id'                        => $revision_id,
					'month'                     => (int) $state['month'],
					'year'                      => (int) $state['year'],
					'action'                    => $action,
					'format_version'            => self::REVISION_FORMAT_VERSION,
					'assignment_count'          => count( $state['assignments'] ),
					'structure_hash'            => (string) $state['structureHash'],
					'state_token'               => (string) $state['stateToken'],
					'restored_from_revision_id' => $restored_from_revision_id,
					'created_by'                => self::current_actor_id(),
					'created_at'                => Input::now(),
				)
			),
			'The service schedule revision could not be saved.'
		);
		foreach ( $state['assignments'] as $assignment ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'service_schedule_revision_assignments' ),
					array(
						'id'                    => Input::uuid(),
						'revision_id'           => $revision_id,
						'assignment_id'         => (string) $assignment['id'],
						'kind'                  => (string) $assignment['kind'],
						'slot_key'              => (string) $assignment['slot_key'],
						'assignment_date'       => (string) $assignment['assignment_date'],
						'group_id'              => (int) $assignment['group_id'],
						'participant_id'        => $assignment['participant_id'],
						'is_draft'              => empty( $assignment['is_draft'] ) ? 0 : 1,
						'row_version'           => (int) $assignment['row_version'],
						'assignment_created_by' => $assignment['created_by'],
						'assignment_updated_by' => $assignment['updated_by'],
						'assignment_created_at' => (string) $assignment['created_at'],
						'assignment_updated_at' => (string) $assignment['updated_at'],
					)
				),
				'The service schedule revision details could not be saved.'
			);
		}
		return $revision_id;
	}

	/**
	 * Read one revision header, optionally locking it.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock the row.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the revision does not exist.
	 * @throws \RuntimeException When the header cannot be read safely.
	 */
	private static function revision_row( string $revision_id, bool $for_update ): array {
		global $wpdb;
		$query = $for_update
			? 'SELECT * FROM %i WHERE id = %s FOR UPDATE'
			: 'SELECT * FROM %i WHERE id = %s';
		Db::clear_error();
		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'service_schedule_revisions' ), $revision_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The selected service-schedule revision could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Service schedule revision not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Read a complete bounded revision detail set.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock the rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the complete bounded detail set cannot be read safely.
	 */
	private static function revision_assignment_rows( string $revision_id, bool $for_update ): array {
		global $wpdb;
		$query = $for_update
			? 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001 FOR UPDATE'
			: 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001';
		$rows  = self::read_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'service_schedule_revision_assignments' ), $revision_id ),
			'The selected service-schedule revision details could not be read safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The selected service-schedule revision is too large to restore safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Convert a saved detail row to canonical live state shape.
	 *
	 * @param array<string,mixed> $row Revision detail.
	 * @return array<string,mixed>
	 */
	private static function revision_assignment_state_row( array $row ): array {
		return self::normalize_assignment_state_row(
			array(
				'id'              => $row['assignment_id'] ?? null,
				'kind'            => $row['kind'] ?? null,
				'slot_key'        => $row['slot_key'] ?? null,
				'assignment_date' => $row['assignment_date'] ?? null,
				'group_id'        => $row['group_id'] ?? null,
				'participant_id'  => $row['participant_id'] ?? null,
				'row_version'     => $row['row_version'] ?? null,
				'created_by'      => $row['assignment_created_by'] ?? null,
				'updated_by'      => $row['assignment_updated_by'] ?? null,
				'created_at'      => $row['assignment_created_at'] ?? null,
				'updated_at'      => $row['assignment_updated_at'] ?? null,
			)
		);
	}

	/**
	 * Verify that a revision header authenticates its complete detail set.
	 *
	 * @param array<string,mixed>       $revision    Locked revision header.
	 * @param list<array<string,mixed>> $assignments Locked detail rows.
	 * @param array<string,mixed>       $state       Current owner-month structure.
	 * @throws \RuntimeException When the saved checkpoint fails its integrity checks.
	 */
	private static function assert_revision_integrity( array $revision, array $assignments, array $state ): void {
		if ( self::REVISION_FORMAT_VERSION !== (int) ( $revision['format_version'] ?? 0 ) ) {
			throw new \RuntimeException( 'The selected service-schedule revision format is unsupported.' );
		}
		if ( count( $assignments ) !== (int) ( $revision['assignment_count'] ?? -1 ) ) {
			throw new \RuntimeException( 'The selected service-schedule revision is incomplete.' );
		}
		if ( ! hash_equals( (string) $revision['structure_hash'], (string) $state['structureHash'] ) ) {
			throw new \RuntimeException( 'The selected service-schedule revision structure failed its integrity check.' );
		}
		$saved_rows = array_map( array( self::class, 'revision_assignment_state_row' ), $assignments );
		$token      = self::assignment_state_token( (string) $revision['structure_hash'], $saved_rows );
		if ( ! hash_equals( (string) $revision['state_token'], $token ) ) {
			throw new \RuntimeException( 'The selected service-schedule revision failed its integrity check.' );
		}
	}

	/**
	 * Validate a saved month against current groups, people, and configuration.
	 *
	 * @param list<array<string,mixed>> $assignments Saved detail rows.
	 * @param array<string,mixed>       $state       Current locked owner-month state.
	 * @throws Domain_Error When a saved assignment is no longer safe to restore.
	 */
	private static function validate_revision_assignments( array $assignments, array $state ): void {
		$normalized       = array_map( array( self::class, 'revision_assignment_state_row' ), $assignments );
		$period           = self::period( (int) $state['month'], (int) $state['year'] );
		$definitions      = Congregation_Profile::service_schedule_kinds();
		$used_slots       = array();
		$group_ids        = array();
		$participant_jobs = array();

		foreach ( $normalized as $assignment ) {
			$kind       = (string) $assignment['kind'];
			$date_value = new \DateTimeImmutable( (string) $assignment['assignment_date'], new \DateTimeZone( 'UTC' ) );
			$owner      = self::assignment_period( $kind, $date_value );
			if ( $owner['key'] !== $period['key'] ) {
				throw new Domain_Error(
					'A saved assignment no longer belongs to this service schedule month.',
					409,
					'service_schedule_revision_structure_changed'
				);
			}
			$slot = $kind . "\0" . (string) $assignment['slot_key'];
			if ( isset( $used_slots[ $slot ] ) ) {
				throw new Domain_Error(
					'A saved service-schedule version contains duplicate slots.',
					409,
					'service_schedule_revision_conflict'
				);
			}
			$used_slots[ $slot ] = true;

			$definition = $definitions[ $kind ] ?? null;
			if ( ! is_array( $definition ) || true !== ( $definition['enabled'] ?? null ) ) {
				throw new Domain_Error(
					'A schedule type in this version is no longer enabled.',
					409,
					'service_schedule_revision_structure_changed'
				);
			}
			if ( self::CART_GROUP === $kind ) {
				$profile        = Congregation_Profile::values();
				$configured_day = Congregation_Profile::weekday_iso( (string) $profile['serviceCartDay'] );
				if ( $configured_day !== (int) $date_value->format( 'N' ) ) {
					throw new Domain_Error(
						'A cart slot in this version no longer uses the configured schedule day.',
						409,
						'service_schedule_revision_structure_changed'
					);
				}
			}

			$group_ids[ (int) $assignment['group_id'] ] = true;
			if ( null !== $assignment['participant_id'] ) {
				$participant_jobs[] = $assignment;
			}
		}

		$locked_group_ids = array_keys( $group_ids );
		sort( $locked_group_ids, SORT_NUMERIC );
		foreach ( $locked_group_ids as $group_id ) {
			Security::lock_active_group_for_write( (int) $group_id, Capabilities::MANAGE_SERVICE_SCHEDULE );
		}

		usort(
			$participant_jobs,
			static function ( array $left, array $right ): int {
				return strcmp(
					(string) $left['participant_id'] . "\0" . (string) $left['assignment_date'] . "\0" . (string) $left['kind'],
					(string) $right['participant_id'] . "\0" . (string) $right['assignment_date'] . "\0" . (string) $right['kind']
				);
			}
		);
		foreach ( $participant_jobs as $assignment ) {
			$participant = self::lock_eligible_participant(
				(string) $assignment['participant_id'],
				(string) $assignment['kind'],
				(string) $assignment['assignment_date']
			);
			if ( (int) $participant['group_id'] !== (int) $assignment['group_id'] ) {
				throw new Domain_Error(
					'A person in this version no longer belongs to its saved active group.',
					409,
					'service_schedule_revision_participant_unavailable'
				);
			}
		}
	}

	/**
	 * Delete an exact locked owner-month assignment set.
	 *
	 * @param list<array<string,mixed>> $assignments Locked live assignment rows.
	 * @throws Domain_Error|\RuntimeException When an ID is invalid or the bounded exact delete fails.
	 */
	private static function delete_month_assignments( array $assignments ): int {
		global $wpdb;
		$ids = array_values(
			array_unique(
				array_map(
					static fn( array $row ): string => Input::id( $row['id'] ?? '', 'assignmentId' ),
					$assignments
				)
			)
		);
		sort( $ids, SORT_STRING );
		if ( array() === $ids ) {
			return 0;
		}
		if ( count( $ids ) > self::MAX_ASSIGNMENTS ) {
			throw new \RuntimeException( 'The service schedule month is too large to replace safely.' );
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'service_schedule_assignments' ) ), $ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated list contains only %s placeholders and all values remain prepare arguments.
		return Db::assert_write(
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in)", ...$args ) ),
			'The current service schedule month could not be removed.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Delete one revision header and all of its detail rows.
	 *
	 * @param string $revision_id Revision identifier.
	 */
	private static function delete_revision( string $revision_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'service_schedule_revisions' ),
				array( 'restored_from_revision_id' => null ),
				array( 'restored_from_revision_id' => $revision_id ),
				array( '%s' ),
				array( '%s' )
			),
			'Service schedule revision lineage could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete(
				Tables::name( 'service_schedule_revision_assignments' ),
				array( 'revision_id' => $revision_id ),
				array( '%s' )
			),
			'Service schedule revision details could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete(
				Tables::name( 'service_schedule_revisions' ),
				array( 'id' => $revision_id ),
				array( '%s' )
			),
			'Service schedule revision metadata could not be pruned.'
		);
	}

	/**
	 * Retain at most the latest 30 revisions for one owner month.
	 *
	 * Explicitly preserved revision IDs survive timestamp ties and restoration
	 * of the oldest currently displayed checkpoint.
	 *
	 * @param int      $month        Owner month.
	 * @param int      $year         Owner year.
	 * @param string[] $preserve_ids Revision IDs that must survive this prune.
	 * @throws Domain_Error|\RuntimeException When an ID is invalid or bounded retention cannot be completed.
	 */
	private static function prune_month_revisions( int $month, int $year, array $preserve_ids ): void {
		global $wpdb;
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE month = %d AND year = %d
				 ORDER BY created_at DESC,BINARY id DESC LIMIT 3001 FOR UPDATE',
				Tables::name( 'service_schedule_revisions' ),
				$month,
				$year
			),
			'Service schedule revision retention could not be evaluated safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'Service schedule revision history is too large to prune safely.' );
		}
		$available = array_fill_keys(
			array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
			true
		);
		$keep      = array();
		foreach ( $preserve_ids as $revision_id ) {
			$revision_id = Input::id( $revision_id, 'revisionId' );
			if ( isset( $available[ $revision_id ] ) ) {
				$keep[ $revision_id ] = true;
			}
		}
		foreach ( $rows as $row ) {
			$id = (string) $row['id'];
			if ( count( $keep ) >= self::MONTH_REVISION_LIMIT ) {
				break;
			}
			$keep[ $id ] = true;
		}
		foreach ( $rows as $row ) {
			$id = (string) $row['id'];
			if ( ! isset( $keep[ $id ] ) ) {
				self::delete_revision( $id );
			}
		}
	}

	/**
	 * Count retained revision headers for one month.
	 *
	 * @param int $month Owner month.
	 * @param int $year  Owner year.
	 * @throws \RuntimeException When the count cannot be read within its bound.
	 */
	private static function revision_count( int $month, int $year ): int {
		global $wpdb;
		Db::clear_error();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE month = %d AND year = %d',
				Tables::name( 'service_schedule_revisions' ),
				$month,
				$year
			)
		);
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'Service schedule revision count could not be read safely.' );
		}
		$count = (int) $count;
		if ( $count < 0 || $count > self::MONTH_REVISION_LIMIT ) {
			throw new \RuntimeException( 'Service schedule revision count is outside its safe bound.' );
		}
		return $count;
	}

	/**
	 * Shape privacy-minimized revision metadata for the console.
	 *
	 * @param array<string,mixed> $row                    Revision header.
	 * @param string              $current_structure_hash Current owner-month structure.
	 * @return array<string,mixed>
	 */
	private static function shape_revision( array $row, string $current_structure_hash ): array {
		return array(
			'id'                     => (string) $row['id'],
			'action'                 => (string) $row['action'],
			'assignmentCount'        => (int) $row['assignment_count'],
			'actorName'              => User_Display_Names::revision_actor_name( $row ),
			'createdAt'              => (string) $row['created_at'],
			'restorable'             => hash_equals( (string) ( $row['structure_hash'] ?? '' ), $current_structure_hash ),
			'restoredFromRevisionId' => null === ( $row['restored_from_revision_id'] ?? null )
				? null
				: (string) $row['restored_from_revision_id'],
		);
	}

	/** Return the current actor ID, or null for a system mutation. */
	private static function current_actor_id(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}

	/**
	 * Read and strictly validate service-schedule archive state.
	 *
	 * @return list<string> Archived YYYY-MM owner-month identifiers.
	 * @throws \RuntimeException When archive state is unreadable or invalid.
	 */
	private static function archived_months(): array {
		return Settings::archived_months( 'serviceScheduleArchivedMonths' );
	}

	/**
	 * Reject writes to an archived service-schedule owner month.
	 *
	 * @param int $month Owner month.
	 * @param int $year  Owner year.
	 * @throws Domain_Error When the owner month is archived.
	 */
	private static function assert_active_month( int $month, int $year ): void {
		$period = self::period( $month, $year );
		if ( in_array( $period['key'], self::archived_months(), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message constant; Domain_Error is serialized as JSON, not rendered as HTML.
			throw new Domain_Error( self::ARCHIVED_MONTH_MESSAGE, 409, 'service_schedule_month_archived' );
		}
	}

	/**
	 * Execute a row-set read that distinguishes an empty set from failure.
	 *
	 * @param string $query   Prepared internal query.
	 * @param string $message Fixed internal failure message.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException When the database read fails.
	 */
	private static function read_results( string $query, string $message ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass prepared SQL composed only from fixed internal clauses.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller-owned internal failure text.
			throw new \RuntimeException( $message );
		}
		return $rows;
	}

	/**
	 * Derive the database slot key from an exact assignment date.
	 *
	 * @param string             $kind Assignment kind.
	 * @param \DateTimeImmutable $date Exact UTC assignment date.
	 */
	private static function slot_key( string $kind, \DateTimeImmutable $date ): string {
		return self::FIRST_WEEK_AFTERNOON_LEAD === $kind
			? $date->format( 'Y-m' )
			: $date->format( 'o-\WW' );
	}

	/**
	 * Shape and validate one schedule row without exposing account metadata.
	 *
	 * @param array<string,mixed>            $row                Database projection.
	 * @param array<string,list<mixed>>|null $away_periods_cache Optional request-local cache of decoded participant away periods.
	 * @return array<string,mixed> REST projection.
	 * @throws \RuntimeException When stored schedule relationships are inconsistent.
	 */
	private static function shape( array $row, ?array &$away_periods_cache = null ): array {
		$kind = (string) ( $row['kind'] ?? '' );
		if ( ! in_array( $kind, array( self::CART_GROUP, self::WEEKDAY_GROUP_LEAD, self::FIRST_WEEK_AFTERNOON_LEAD ), true ) ) {
			throw new \RuntimeException( 'A service schedule assignment kind is invalid.' );
		}
		try {
			$date           = Input::date( $row['assignment_date'] ?? null, 'stored assignment date' );
			$id             = Input::id( $row['id'] ?? null, 'stored assignment id' );
			$slot_key       = Input::id( $row['slot_key'] ?? null, 'stored slot key' );
			$participant_id = null === ( $row['participant_id'] ?? null )
				? null
				: Input::id( $row['participant_id'], 'stored participant id' );
		} catch ( Domain_Error $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The prior exception is chained for internal diagnostics, not rendered.
			throw new \RuntimeException( 'A stored service schedule identifier or date is invalid.', 0, $error );
		}
		if ( null === $date ) {
			throw new \RuntimeException( 'A service schedule assignment date is invalid.' );
		}
		$date_value = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		if ( self::slot_key( $kind, $date_value ) !== $slot_key ) {
			throw new \RuntimeException( 'A service schedule slot key does not match its kind and date.' );
		}
		if ( self::WEEKDAY_GROUP_LEAD === $kind && (int) $date_value->format( 'N' ) > 5 ) {
			throw new \RuntimeException( 'A stored weekday service assignment has a weekend date.' );
		}
		if ( self::FIRST_WEEK_AFTERNOON_LEAD === $kind && (int) $date_value->format( 'j' ) > 7 ) {
			throw new \RuntimeException( 'A stored first-week service assignment is outside the first seven days.' );
		}
		if ( self::CART_GROUP === $kind ? null !== $participant_id : null === $participant_id ) {
			throw new \RuntimeException( 'A service schedule assignment has an invalid assignee relationship.' );
		}
		$group_id = (int) ( $row['group_id'] ?? 0 );
		$version  = (int) ( $row['row_version'] ?? 0 );
		if ( $group_id <= 0 || $version <= 0 ) {
			throw new \RuntimeException( 'A service schedule assignment relationship is invalid.' );
		}
		$participant_name = null;
		if ( null !== $participant_id && null !== ( $row['first_name'] ?? null ) && null !== ( $row['last_name'] ?? null ) ) {
			$participant_name = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
		}
		if (
			null !== $participant_id
			&& (
				! array_key_exists( 'away_periods', $row )
				|| ! array_key_exists( 'private_payload_encrypted', $row )
			)
		) {
			throw new \RuntimeException( 'A service schedule participant availability projection is incomplete.' );
		}
		$group_is_current       = 1 === (int) ( $row['group_active'] ?? 0 )
			&& null === ( $row['group_deleted_at'] ?? null );
		$participant_group_id   = (int) ( $row['participant_group_id'] ?? $group_id );
		$participant_is_current = null !== $participant_id
			&& 1 === (int) ( $row['participant_active'] ?? 0 )
			&& $participant_group_id === $group_id
			&& self::membership_covers_date( $row, $date )
			&& array() === self::away_dates_among_cached( $row, array( $date ), $away_periods_cache );
		if ( self::WEEKDAY_GROUP_LEAD === $kind ) {
			$participant_is_current = $participant_is_current
				&& ( 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) );
		} elseif ( self::FIRST_WEEK_AFTERNOON_LEAD === $kind ) {
			$participant_is_current = $participant_is_current
				&& 1 === (int) ( $row['is_elder'] ?? 0 );
		}
		$cart_date_is_current = true;
		if ( self::CART_GROUP === $kind ) {
			$profile              = Congregation_Profile::values();
			$configured_cart_day  = Congregation_Profile::weekday_iso( (string) $profile['serviceCartDay'] );
			$cart_date_is_current = $configured_cart_day === (int) $date_value->format( 'N' );
		}
		$needs_review = ! $group_is_current
			|| ! $cart_date_is_current
			|| ( self::CART_GROUP === $kind ? null !== $participant_id : ! $participant_is_current );
		return array(
			'id'              => $id,
			'kind'            => $kind,
			'slotKey'         => $slot_key,
			'date'            => $date,
			'groupId'         => $group_id,
			'groupLabel'      => (string) $row['group_label'],
			'participantId'   => $participant_id,
			'participantName' => $participant_name,
			'version'         => $version,
			'needsReview'     => $needs_review,
			'canEdit'         => $cart_date_is_current,
		) + ( empty( $row['is_draft'] ) ? array() : array( 'draft' => true ) );
	}
}
