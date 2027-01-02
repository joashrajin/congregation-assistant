<?php
/**
 * Support-roster service.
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
 * Assigns eligible participants to congregation support roles.
 *
 * @phpstan-import-type Pick from Schedule_Drafts
 * @phpstan-type RotationHistory array{total:array<string,int>,role:array<string,int>,prior:array<string,list<string>>,adjacent:array<string,list<string>>,kinds:array<string,array<string,array<string,bool>>>}
 */
final class Support_Roster {
	private const RECENCY_LOOKBACK        = 6;
	private const REVISION_FORMAT_VERSION = 2;
	private const MONTH_REVISION_LIMIT    = 30;
	private const REVISION_ROW_LIMIT      = 3000;
	private const DRAFT_ROW_LIMIT         = 12000;
	private const REVISION_SCRUB_BATCH    = 100;
	private const REVISION_ACTIONS        = array(
		'before_assign',
		'before_reassign',
		'before_clear',
		'before_auto_fill',
		'before_reset_auto_fill',
		'before_restore',
	);
	private const ASSIGNMENT_SOURCES      = array( 'manual', 'auto_fill' );
	/** Why a support write meets an archived roster month, as the write refuses it and the apps explain it. */
	private const ARCHIVED_MONTH_MESSAGE = 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.';

	/**
	 * List meeting weeks and their support assignments.
	 *
	 * When both period values are supplied, the roster follows the workbook's
	 * Monday-start month ownership rather than the stored midweek meeting month.
	 *
	 * @param int|null $month Optional roster month; must be supplied with year.
	 * @param int|null $year  Optional roster year; must be supplied with month.
	 * @return list<array<string,mixed>> Week projections.
	 * @throws Domain_Error When only one roster-period component is supplied.
	 * @throws \RuntimeException When roster storage cannot be read safely.
	 */
	public static function list( ?int $month = null, ?int $year = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_support_roster' );
		if ( ( null === $month ) !== ( null === $year ) ) {
			throw new Domain_Error( 'Month and year must be supplied together for a support-roster period filter.' );
		}
		$weeks        = Tables::name( 'meeting_weeks' );
		$assignments  = Tables::name( 'support_assignments' );
		$participants = Tables::name( 'participants' );
		$groups       = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_support_roster' );
		}
		if ( null !== $month && null !== $year ) {
			$week_rows = Schedule::period_week_rows(
				Input::integer( $month, 1, 12, 'month' ),
				Input::integer( $year, 2000, 2200, 'year' ),
				false
			);
		} else {
			Db::clear_error();
			$week_rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT w.* FROM %i w ORDER BY w.year DESC,w.month DESC,w.week_date DESC,w.id DESC LIMIT 1000', $weeks ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $week_rows ) ) {
				throw new \RuntimeException( 'Support roster weeks could not be read safely.' );
			}
		}
		$week_rows = Schedule::sort_week_rows( $week_rows );
		if ( ! $week_rows ) {
			return array();
		}
		$ids      = array_column( $week_rows, 'id' );
		$in       = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$group_in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; both lists contain generated typed placeholders and values remain prepare arguments.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sa.*, p.first_name, p.last_name, p.group_id current_group_id FROM %i sa
			 INNER JOIN %i p ON p.id = sa.participant_id WHERE sa.meeting_week_id IN ({$in}) AND sa.group_id IN ({$group_in})",
				$assignments,
				$participants,
				...array_merge( $ids, $groups )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Support roster assignments could not be read safely.' );
		}
		$by_week = array();
		foreach ( $rows as $row ) {
			$by_week[ $row['meeting_week_id'] ][ $row['role'] ] = self::shape_assignment( $row );
		}
		$dates_by_week = array();
		foreach ( $week_rows as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates ) {
				$dates_by_week[ (string) $week['id'] ] = $dates;
			}
		}
		$calendars = Support_Digests::operational_week_states( $dates_by_week );
		return array_map(
			static function ( array $week ) use ( $by_week, $calendars ): array {
				$week_id  = (string) $week['id'];
				$calendar = $calendars[ $week_id ] ?? null;
				return array(
					'id'                    => $week_id,
					'weekDate'              => $week['week_date'],
					'month'                 => (int) $week['month'],
					'year'                  => (int) $week['year'],
					'nominalMeetingDate'    => $calendar['nominalMeeting'] ?? null,
					'meetingDate'           => $calendar['effectiveMeeting'] ?? null,
					'weekendDate'           => $calendar['weekend'] ?? null,
					'cancelled'             => true === ( $calendar['cancelled'] ?? false ),
					'midweekCancelled'      => true === ( $calendar['midweekCancelled'] ?? false ),
					'weekendCancelled'      => true === ( $calendar['weekendCancelled'] ?? false ),
					'circuitVisit'          => true === ( $calendar['circuitVisit'] ?? false ),
					'rescheduled'           => true === ( $calendar['rescheduled'] ?? false ),
					'circuitVisitLabels'    => is_array( $calendar['circuitVisitLabels'] ?? null ) ? $calendar['circuitVisitLabels'] : array(),
					'cancellingEventLabels' => is_array( $calendar['cancellingEventLabels'] ?? null ) ? $calendar['cancellingEventLabels'] : array(),
					'assignments'           => $by_week[ $week_id ] ?? array(),
				);
			},
			$week_rows
		);
	}

	/**
	 * Return privacy-minimized revision metadata and the current month state.
	 *
	 * Saved assignment rows remain server-side. The opaque state token lets
	 * destructive requests reject a roster changed in another browser.
	 *
	 * @param int $month Support-roster month.
	 * @param int $year  Support-roster year.
	 * @return array{month:int,year:int,assignmentCount:int,autoFillCount:int,stateToken:string,archived:bool,readOnly:bool,revisions:list<array<string,mixed>>}
	 * @throws \RuntimeException When complete roster state or history cannot be read.
	 */
	public static function month_revisions( int $month, int $year ): array {
		global $wpdb;
		Security::require_cap( Capabilities::MANAGE_SUPPORT_ROSTER );
		$month    = Input::integer( $month, 1, 12, 'month' );
		$year     = Input::integer( $year, 2000, 2200, 'year' );
		$groups   = self::require_support_groups();
		$archived = in_array( sprintf( '%04d-%02d', $year, $month ), self::archived_support_months(), true );
		$state    = self::month_state( $month, $year, false, array(), $groups );

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.id,r.month,r.year,r.action,r.assignment_count,r.structure_hash,
				        r.restored_from_revision_id,r.created_by,r.created_at,
				        (SELECT COUNT(*) FROM %i d
				         WHERE d.revision_id = r.id AND d.assignment_source = %s) auto_fill_count
				 FROM %i r
				 WHERE r.month = %d AND r.year = %d
				 ORDER BY r.created_at DESC,BINARY r.id DESC
				 LIMIT 31',
				Tables::name( 'support_revision_assignments' ),
				'auto_fill',
				Tables::name( 'support_revisions' ),
				$month,
				$year
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Support roster revision history could not be read safely.' );
		}
		if ( count( $rows ) > self::MONTH_REVISION_LIMIT ) {
			throw new \RuntimeException( 'Support roster revision history exceeds its safe display limit.' );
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
			'autoFillCount'   => self::auto_fill_count( $state['assignments'] ),
			'stateToken'      => $state['stateToken'],
			'archived'        => $archived,
			'readOnly'        => $archived,
			'revisions'       => $revisions,
		);
	}

	/**
	 * The names that wait to be published in some months of the support roster.
	 *
	 * For whoever may read them: this checks nothing.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array One for each notice Publish would send, and for each duty of a meeting that is not held.
	 * @phpstan-return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function draft_picks( string $from_month, string $to_month ): array {
		return array_map(
			static fn( array $row ): array => array(
				'key'           => (string) $row['id'],
				'month'         => (string) $row['schedule_month'],
				'date'          => (string) $row['date'],
				'held'          => (bool) $row['held'],
				'meeting'       => (string) $row['meeting'],
				'participantId' => (string) $row['participant_id'],
				'name'          => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'label'         => self::notification_label( (string) $row['role'] ),
				'context'       => '',
				'changedAt'     => (string) ( empty( $row['updated_at'] ) ? $row['created_at'] : $row['updated_at'] ),
			),
			self::waiting_rows( $from_month, $to_month )
		);
	}

	/**
	 * Let everybody see the names that wait in one month.
	 *
	 * Schedule_Drafts::publish() calls it inside its locks and transaction, and
	 * records the notices itself. The rows keep their time of change, so saved
	 * versions and state tokens go on matching.
	 *
	 * @param string $month Month (YYYY-MM).
	 * @return list<array<string,mixed>> The notices, as Notifications::queue_assignment_events() takes them.
	 * @throws \RuntimeException When the names cannot be read or published completely.
	 */
	public static function publish_drafts( string $month ): array {
		global $wpdb;
		$rows = self::waiting_rows( $month, $month );
		foreach ( array_chunk( array_map( static fn( array $row ): string => Input::id( $row['id'] ?? '', 'assignmentId' ), $rows ), 500 ) as $ids ) {
			$in        = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$published = Db::assert_write(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is generated solely from %s tokens and values remain prepare arguments.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_draft = 0 WHERE is_draft = 1 AND id IN ($in)", Tables::name( 'support_assignments' ), ...$ids ) ),
				'The support roster could not be published.'
			);
			if ( count( $ids ) !== $published ) {
				throw new \RuntimeException( 'The support roster changed while it was being published.' );
			}
		}
		$events = array();
		foreach ( $rows as $row ) {
			if ( ! $row['held'] ) {
				continue;
			}
			$events[] = array(
				'recipientId'    => (string) $row['participant_id'],
				'kind'           => 'assignment_assigned',
				'category'       => 'support_duty',
				'label'          => self::notification_label( (string) $row['role'] ),
				'occurrenceDate' => (string) $row['date'],
				'previousDate'   => null,
			);
		}
		return $events;
	}

	/**
	 * Read the support assignments that wait to be published in some months.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return list<array<string,mixed>> Assignment and person of each, with the `schedule_month`
	 *                                   that owns it, the `date` and `meeting` a notice names,
	 *                                   and whether that meeting is `held`.
	 * @throws \RuntimeException When they cannot be read completely.
	 */
	private static function waiting_rows( string $from_month, string $to_month ): array {
		global $wpdb;
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT sa.id,sa.participant_id,sa.role,sa.created_at,sa.updated_at,w.id week_id,w.week_date,w.month,w.year,p.first_name,p.last_name
				 FROM %i w
				 INNER JOIN %i sa ON sa.meeting_week_id = w.id
				 INNER JOIN %i p ON p.id = sa.participant_id
				 WHERE sa.is_draft = 1 AND w.year BETWEEN %d AND %d
				 ORDER BY BINARY sa.id LIMIT %d',
				Tables::name( 'meeting_weeks' ),
				Tables::name( 'support_assignments' ),
				Tables::name( 'participants' ),
				Schedule_Period::storage_year_window( (int) substr( $from_month, 0, 4 ) )['min'],
				Schedule_Period::storage_year_window( (int) substr( $to_month, 0, 4 ) )['max'],
				self::DRAFT_ROW_LIMIT + 1
			),
			'The names that wait in the support roster could not be read safely.'
		);
		if ( count( $rows ) > self::DRAFT_ROW_LIMIT ) {
			throw new \RuntimeException( 'Too many names wait in the support roster to read them safely.' );
		}
		$waiting = array();
		$dates   = array();
		foreach ( $rows as $row ) {
			$period = Schedule_Period::for_week( $row );
			if ( null === $period || $period['key'] < $from_month || $period['key'] > $to_month ) {
				continue;
			}
			$row['schedule_month']             = $period['key'];
			$waiting[]                         = $row;
			$dates[ (string) $row['week_id'] ] = $period;
		}
		$calendars = Support_Digests::operational_week_states( $dates );
		foreach ( $waiting as $index => $row ) {
			$calendar                     = $calendars[ (string) $row['week_id'] ];
			$role                         = (string) $row['role'];
			$date                         = self::support_occurrence_date( $calendar, $role );
			$waiting[ $index ]['date']    = $date;
			$waiting[ $index ]['meeting'] = $date === $calendar['weekend'] ? 'weekend' : 'midweek';
			$waiting[ $index ]['held']    = null !== self::held_duty_scope( $role, $calendar );
		}
		return $waiting;
	}

	/**
	 * Remove a participant from every saved support-roster version.
	 *
	 * Participant deletion calls this while holding the shared provisioning
	 * mutex and an open transaction. Revision headers remain, but their counts
	 * and authenticated state tokens are recomputed after the detail scrub.
	 *
	 * @param string $participant_id Participant identifier being deleted.
	 * @return list<string> Saved-version identifiers scrubbed.
	 * @throws \RuntimeException When the bounded privacy scrub cannot be completed exactly.
	 */
	public static function scrub_participant_revisions_for_delete( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! Db::in_transaction() ) {
			throw new \RuntimeException( 'Support revision privacy cleanup requires an active transaction.' );
		}

		$scrubbed = array();
		do {
			$references   = self::read_results(
				$wpdb->prepare(
					'SELECT id,revision_id FROM %i
					 WHERE participant_id = %s
					 ORDER BY BINARY revision_id,BINARY id
					 LIMIT %d FOR UPDATE',
					Tables::name( 'support_revision_assignments' ),
					$participant_id,
					self::REVISION_SCRUB_BATCH
				),
				'Saved support-roster versions could not be checked for participant deletion.'
			);
			$revision_ids = array_values(
				array_unique(
					array_map( static fn( array $row ): string => Input::id( $row['revision_id'] ?? '', 'revisionId' ), $references )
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
					throw new \RuntimeException( 'A saved support-roster version changed during participant privacy cleanup.' );
				}
				$remaining = array_values(
					array_filter(
						$assignments,
						static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) !== $participant_id
					)
				);
				$deleted   = Db::assert_write(
					$wpdb->delete(
						Tables::name( 'support_revision_assignments' ),
						array(
							'revision_id'    => $revision_id,
							'participant_id' => $participant_id,
						),
						array( '%s', '%s' )
					),
					'Saved support-roster participant rows could not be scrubbed.'
				);
				if ( count( $removed ) !== $deleted ) {
					throw new \RuntimeException( 'Saved support-roster participant rows were not scrubbed completely.' );
				}

				$remaining_state_rows = array_map( array( self::class, 'revision_assignment_state_row' ), $remaining );
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'support_revisions' ),
						array(
							'assignment_count' => count( $remaining ),
							'state_token'      => self::assignment_state_token(
								(string) $revision['structure_hash'],
								$remaining_state_rows,
								self::revision_uses_group_ownership( $revision )
							),
						),
						array( 'id' => $revision_id ),
						array( '%d', '%s' ),
						array( '%s' )
					),
					'Saved support-roster version metadata could not be updated after participant privacy cleanup.'
				);
				$scrubbed[ $revision_id ] = true;
			}
		} while ( array() !== $references );

		$revision_ids = array_keys( $scrubbed );
		sort( $revision_ids, SORT_STRING );
		return $revision_ids;
	}

	/**
	 * Re-scope support assignments when a source group is permanently combined.
	 *
	 * Group Builder moves intentionally preserve the stored owner. A true group
	 * combination retires that owner, so live rows and authenticated format-2
	 * checkpoints are migrated together inside the caller's transaction.
	 *
	 * @param int $source_group_id Retiring group identifier.
	 * @param int $target_group_id Destination group identifier.
	 * @return array{assignments:int,revisions:int} Moved live and saved detail rows.
	 * @throws \RuntimeException When the migration cannot be completed safely.
	 */
	public static function reassign_group_ownership_for_combine( int $source_group_id, int $target_group_id ): array {
		return Group_Combine_Reassignment::reassign_ownership(
			$source_group_id,
			$target_group_id,
			'support',
			'support_assignments',
			'support_revision_assignments',
			'support_revisions',
			static fn( string $revision_id, bool $for_update ): array => self::revision_row( $revision_id, $for_update ),
			static fn( string $revision_id, bool $for_update ): array => self::revision_assignment_rows( $revision_id, $for_update ),
			static fn( array $revision ): bool => self::revision_uses_group_ownership( $revision ),
			static function ( array $revision, array $rows ) use ( $source_group_id, $target_group_id ): string {
				$state_rows = array_map(
					static function ( array $row ) use ( $source_group_id, $target_group_id ): array {
						$state             = self::revision_assignment_state_row( $row );
						$state['group_id'] = (int) ( $row['group_id'] ?? 0 ) === $source_group_id ? $target_group_id : $row['group_id'];
						return $state;
					},
					$rows
				);
				return self::assignment_state_token(
					(string) $revision['structure_hash'],
					$state_rows,
					true
				);
			}
		);
	}

	/**
	 * Give the support duties of a retired or deactivated group to the groups of their people.
	 *
	 * @param int      $source_group_id Group that is no longer active.
	 * @param callable $group_for       The active group for one participant identifier.
	 * @phpstan-param callable(string): int $group_for
	 * @return array{assignments:int,revisions:int} Moved live and saved detail rows.
	 */
	public static function reassign_group_ownership_to_people( int $source_group_id, callable $group_for ): array {
		return Group_Combine_Reassignment::reassign_to_people(
			$source_group_id,
			$group_for,
			'support',
			'support_assignments',
			'support_revision_assignments',
			'support_revisions',
			static fn( string $revision_id, bool $for_update ): array => self::revision_row( $revision_id, $for_update ),
			static fn( string $revision_id, bool $for_update ): array => self::revision_assignment_rows( $revision_id, $for_update ),
			static fn( array $revision ): bool => self::revision_uses_group_ownership( $revision ),
			static fn( array $revision, array $rows ): string => self::assignment_state_token(
				(string) $revision['structure_hash'],
				array_map( static fn( array $row ): array => self::revision_assignment_state_row( $row ), $rows ),
				true
			)
		);
	}

	/**
	 * List basic-eligible support candidates for one week and role.
	 *
	 * This is an advisory roster projection, not a rotation-ranked offer:
	 * active status, male-only roles, the role approval flag, availability,
	 * week-group scope and the conflicts set() refuses (that week's chairman
	 * for a midweek role, a public-talk duty or away talk for a weekend role,
	 * another support role that week) are checked here, and set() checks them
	 * all again fail-closed on write. Signed-device callers prove key possession with a per-request
	 * capability recheck, so no browser cookie session is required.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @param string $role    Configured support-role identifier.
	 * @return list<array{id:string,displayName:string,groupId:int,lastAssignedDate:?string,lastAssignedForRole:?string,recentCount:int}> Candidate projections.
	 * @throws Domain_Error When the week, role, or scope is invalid.
	 * @throws \RuntimeException When candidates cannot be read safely.
	 */
	public static function mobile_support_candidates( string $week_id, string $role ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_support_roster' );
		$week_id    = Input::id( $week_id, 'meetingWeekId' );
		$role       = Support_Roles::stored_id( $role );
		$definition = Support_Roles::enabled_definition( $role );
		if ( null === $definition ) {
			throw new Domain_Error( 'This support role is disabled and cannot receive a new assignment.', 409, 'role_disabled' );
		}
		$groups = Security::current_user_groups();
		if ( array() === $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_support_roster' );
		}
		$weeks = Tables::name( 'meeting_weeks' );
		Db::clear_error();
		$week = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $weeks, $week_id ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $week ) ) {
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The meeting week could not be read safely.' );
			}
			throw new Domain_Error( 'Week not found.', 404, 'not_found' );
		}
		$calendar     = self::assignment_calendar( $week, $role );
		$held_scope   = self::held_duty_scope( $role, $calendar );
		$participants = Tables::name( 'participants' );
		$support      = Tables::name( 'support_assignments' );
		$in           = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.* FROM %i p WHERE p.active = 1 AND p.group_id IN ({$in}) ORDER BY p.last_name, p.first_name, p.id LIMIT 2001",
				$participants,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Support candidates could not be read safely.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new Domain_Error( 'There are too many candidates to display safely.', 413, 'too_many_candidates' );
		}
		Db::clear_error();
		$busy = $wpdb->get_col(
			$wpdb->prepare( 'SELECT participant_id FROM %i WHERE meeting_week_id = %s', $support, $week_id )
		);
		if ( Db::has_error() || ! is_array( $busy ) ) {
			throw new \RuntimeException( 'Support candidates could not be read safely.' );
		}
		$busy_ids = array();
		foreach ( $busy as $participant_id ) {
			if ( is_string( $participant_id ) && '' !== $participant_id ) {
				$busy_ids[ $participant_id ] = true;
			}
		}
		// The same hard conflicts set() refuses, read once for the whole list, so
		// no name is offered that the save would then turn down.
		$chairmen       = 'weekend' !== $held_scope
			? self::meeting_assignment_context( $week_id )['chairmen']
			: array();
		$talk_duty      = 'midweek' !== $held_scope
			? self::public_talk_participants( $week )
			: array();
		$resolved_dates = Support_Digests::resolved_dates( $week );
		$target_start   = is_array( $resolved_dates ) ? (string) ( $resolved_dates['start'] ?? '' ) : '';
		$recency_by_wk  = '' !== $target_start
			? self::support_recency_history( array( $week_id => $target_start ) )
			: array();
		$recency        = $recency_by_wk[ $week_id ] ?? array(
			'lastAssigned'     => array(),
			'roleLastAssigned' => array(),
			'recentCount'      => array(),
		);
		$sort_names     = array();
		$out            = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Support candidates could not be read safely.' );
			}
			$rules          = Participants::rules_row( $row );
			$participant_id = (string) ( $rules['id'] ?? '' );
			if (
				! isset( $busy_ids[ $participant_id ] )
				&& ! isset( $chairmen[ $participant_id ] )
				&& ! isset( $talk_duty[ $participant_id ] )
				&& self::eligible( $rules, $role, $week, $calendar )
			) {
				$sort_names[ $participant_id ] = array(
					'last'  => (string) ( $rules['last_name'] ?? '' ),
					'first' => (string) ( $rules['first_name'] ?? '' ),
				);
				$out[]                         = array(
					'id'                  => $participant_id,
					'displayName'         => trim( (string) ( $rules['first_name'] ?? '' ) . ' ' . (string) ( $rules['last_name'] ?? '' ) ),
					'groupId'             => (int) $rules['group_id'],
					'lastAssignedDate'    => $recency['lastAssigned'][ $participant_id ] ?? null,
					'lastAssignedForRole' => $recency['roleLastAssigned'][ $participant_id . '|' . $role ] ?? null,
					'recentCount'         => (int) ( $recency['recentCount'][ $participant_id ] ?? 0 ),
				);
			}
		}
		usort(
			$out,
			static fn( array $left, array $right ): int => self::compare_support_candidates( $left, $right, $sort_names )
		);
		Security::require_audit(
			'support.candidates.list',
			'support_week',
			$week_id,
			null,
			'success',
			array( 'count' => count( $out ) )
		);
		return $out;
	}

	/**
	 * Return server-computed support candidate recency, away status, and same-week
	 * conflict cues for every week and enabled role in one WordPress admin month.
	 *
	 * @param int $month Support-roster month.
	 * @param int $year  Support-roster year.
	 * @return array{weeks:array<string,array<string,list<array{id:string,lastAssignedDate:?string,lastAssignedForRole:?string,recentCount:int,away:bool,sameWeekConflict:bool,conflictReason:?string}>>>}
	 * @throws Domain_Error When the candidate set exceeds the safe display limit.
	 * @throws \RuntimeException When roster candidates or history cannot be read safely.
	 */
	public static function admin_month_candidates( int $month, int $year ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_support_roster' );
		$month  = Input::integer( $month, 1, 12, 'month' );
		$year   = Input::integer( $year, 2000, 2200, 'year' );
		$groups = Security::current_user_groups();
		if ( array() === $groups ) {
			return array( 'weeks' => array() );
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_support_roster' );
		}
		$week_rows = Schedule::sort_week_rows( Schedule::period_week_rows( $month, $year, false ) );
		if ( array() === $week_rows ) {
			return array( 'weeks' => array() );
		}
		$participants = Tables::name( 'participants' );
		$support      = Tables::name( 'support_assignments' );
		$group_in     = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $group_in is generated solely from %d tokens and values remain prepare arguments.
		$participant_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.* FROM %i p WHERE p.active = 1 AND p.gender = 'M' AND p.group_id IN ({$group_in}) ORDER BY p.last_name, p.first_name, p.id LIMIT 2001",
				$participants,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'Support candidates could not be read safely.' );
		}
		if ( count( $participant_rows ) > 2000 ) {
			throw new Domain_Error( 'There are too many candidates to display safely.', 413, 'too_many_candidates' );
		}
		$week_ids = array_values( array_map( static fn( array $w ): string => (string) $w['id'], $week_rows ) );
		$week_in  = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $week_in is generated solely from %s tokens and values remain prepare arguments.
		$existing_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meeting_week_id, role, participant_id FROM %i WHERE meeting_week_id IN ({$week_in})",
				$support,
				...$week_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $existing_rows ) ) {
			throw new \RuntimeException( 'Support roster assignments could not be read safely.' );
		}
		$assigned_roles_by_week = array();
		foreach ( $existing_rows as $existing ) {
			$wid = (string) ( $existing['meeting_week_id'] ?? '' );
			$pid = (string) ( $existing['participant_id'] ?? '' );
			$r   = (string) ( $existing['role'] ?? '' );
			if ( '' !== $wid && '' !== $pid && '' !== $r ) {
				$assigned_roles_by_week[ $wid ][ $pid ][ $r ] = true;
			}
		}

		$dates_by_week      = array();
		$target_week_starts = array();
		foreach ( $week_rows as $week ) {
			$wid   = (string) $week['id'];
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates ) {
				$dates_by_week[ $wid ]      = $dates;
				$target_week_starts[ $wid ] = (string) $dates['start'];
			}
		}
		$calendars        = Support_Digests::operational_week_states( $dates_by_week );
		$meeting_contexts = self::batch_meeting_assignment_contexts( $week_ids, $calendars );
		$talk_by_week     = self::batch_public_talk_participants( $dates_by_week );
		$recency_by_week  = self::support_recency_history( $target_week_starts );
		$enabled_roles    = Support_Roles::enabled();

		$rules_rows = array();
		$sort_names = array();
		foreach ( $participant_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$rules              = Participants::rules_row( $row );
			$pid                = (string) ( $rules['id'] ?? '' );
			$rules_rows[ $pid ] = $rules;
			$sort_names[ $pid ] = array(
				'last'  => (string) ( $rules['last_name'] ?? '' ),
				'first' => (string) ( $rules['first_name'] ?? '' ),
			);
		}

		$out_weeks = array();
		foreach ( $week_rows as $week ) {
			$wid      = (string) $week['id'];
			$calendar = $calendars[ $wid ] ?? null;
			if ( null === $calendar || true === ( $calendar['cancelled'] ?? false ) ) {
				continue;
			}
			$recency           = $recency_by_week[ $wid ] ?? array(
				'lastAssigned'     => array(),
				'roleLastAssigned' => array(),
				'recentCount'      => array(),
			);
			$chairmen          = $meeting_contexts[ $wid ]['chairmen'] ?? array();
			$talk_duty         = $talk_by_week[ $wid ] ?? array();
			$week_assigned     = $assigned_roles_by_week[ $wid ] ?? array();
			$out_weeks[ $wid ] = array();

			foreach ( $enabled_roles as $role_id => $definition ) {
				$role_scope = (string) ( $definition['meetingScope'] ?? 'both' );
				$held_scope = Support_Digests::held_scope( $role_scope, $calendar );
				if ( null === $held_scope ) {
					continue;
				}
				$candidates = array();
				foreach ( $rules_rows as $pid => $rules ) {
					$away = ! self::available( $rules, $week, $role_scope, $calendar );
					// Same-week conflicts: another support role this week, midweek chairman, or weekend public talk duty.
					$other_support = false;
					if ( isset( $week_assigned[ $pid ] ) ) {
						foreach ( array_keys( $week_assigned[ $pid ] ) as $held_role ) {
							if ( $held_role !== $role_id ) {
								$other_support = true;
								break;
							}
						}
					}
					$is_chairman  = 'weekend' !== $held_scope && isset( $chairmen[ $pid ] );
					$is_talk_duty = 'midweek' !== $held_scope && isset( $talk_duty[ $pid ] );
					$conflict     = $other_support || $is_chairman || $is_talk_duty;
					$reason       = null;
					if ( $is_chairman ) {
						$reason = 'Midweek chairman this week';
					} elseif ( $is_talk_duty ) {
						$reason = 'Public talk duty this weekend';
					} elseif ( $other_support ) {
						$reason = 'Already assigned to another support role this week';
					}
					$candidates[] = array(
						'id'                  => $pid,
						'lastAssignedDate'    => $recency['lastAssigned'][ $pid ] ?? null,
						'lastAssignedForRole' => $recency['roleLastAssigned'][ $pid . '|' . $role_id ] ?? null,
						'recentCount'         => (int) ( $recency['recentCount'][ $pid ] ?? 0 ),
						'away'                => $away,
						'sameWeekConflict'    => $conflict,
						'conflictReason'      => $reason,
					);
				}
				usort(
					$candidates,
					static fn( array $left, array $right ): int => self::compare_support_candidates( $left, $right, $sort_names )
				);
				$out_weeks[ $wid ][ $role_id ] = $candidates;
			}
		}
		return array( 'weeks' => $out_weeks );
	}

	/**
	 * Compute six-month support recency history prior to each target week's Monday start.
	 *
	 * Reuses Schedule::sort_week_rows() and operational_rotation_history() so cancelled
	 * weeks never count toward recency. Gracefully returns empty maps when no prior weeks exist.
	 *
	 * @param array<string,string> $target_week_starts Map of target week ID => Monday ISO date.
	 * @return array<string,array{lastAssigned:array<string,string>,roleLastAssigned:array<string,string>,recentCount:array<string,int>}>
	 * @throws \RuntimeException When meeting or support assignment history exceeds safety bounds.
	 */
	private static function support_recency_history( array $target_week_starts ): array {
		global $wpdb;
		if ( array() === $target_week_starts ) {
			return array();
		}
		$week_rows = self::read_results(
			$wpdb->prepare( 'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 12001', Tables::name( 'meeting_weeks' ) ),
			'The support-rotation meeting history could not be read safely.'
		);
		if ( count( $week_rows ) > 12000 ) {
			throw new \RuntimeException( 'The support-rotation meeting history is too large to evaluate safely.' );
		}
		if ( array() === $week_rows ) {
			return array();
		}
		$operational = self::operational_rotation_history( Schedule::sort_week_rows( $week_rows ) );
		$starts      = $operational['starts'];
		if ( array() === $starts ) {
			return array();
		}

		$timezone = new \DateTimeZone( 'UTC' );
		$windows  = array();
		$min_date = null;
		$max_date = null;
		foreach ( $target_week_starts as $wid => $start_iso ) {
			$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start_iso, $timezone );
			if ( false === $dt ) {
				continue;
			}
			$from            = $dt->modify( '-6 months' )->format( 'Y-m-d' );
			$windows[ $wid ] = array(
				'from' => $from,
				'to'   => $start_iso,
			);
			if ( null === $min_date || $from < $min_date ) {
				$min_date = $from;
			}
			if ( null === $max_date || $start_iso > $max_date ) {
				$max_date = $start_iso;
			}
		}
		if ( array() === $windows || null === $min_date || null === $max_date ) {
			return array();
		}

		$relevant_week_ids = array();
		foreach ( $starts as $wid => $start_iso ) {
			if ( $start_iso >= $min_date && $start_iso < $max_date ) {
				$relevant_week_ids[] = $wid;
			}
		}
		if ( array() === $relevant_week_ids ) {
			return array();
		}

		$in = implode( ',', array_fill( 0, count( $relevant_week_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is generated solely from %s tokens and all values remain prepare arguments.
		$assignments = self::read_results(
			$wpdb->prepare(
				"SELECT participant_id, role, meeting_week_id
				 FROM %i
				 WHERE meeting_week_id IN ({$in})
				 ORDER BY meeting_week_id, id
				 LIMIT 10001",
				Tables::name( 'support_assignments' ),
				...$relevant_week_ids
			),
			'The recent support-assignment rotation history could not be read safely.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( count( $assignments ) > 10000 ) {
			throw new \RuntimeException( 'The recent support-assignment rotation history is too large to evaluate safely.' );
		}

		$out = array();
		foreach ( $windows as $target_wid => $window ) {
			$last_assigned      = array();
			$role_last_assigned = array();
			$recent_count       = array();
			foreach ( $assignments as $assignment ) {
				$awid = (string) ( $assignment['meeting_week_id'] ?? '' );
				$pid  = (string) ( $assignment['participant_id'] ?? '' );
				$role = (string) ( $assignment['role'] ?? '' );
				if ( '' === $awid || '' === $pid || '' === $role || ! isset( $starts[ $awid ] ) ) {
					continue;
				}
				$adate = $starts[ $awid ];
				if ( $adate < $window['from'] || $adate >= $window['to'] ) {
					continue;
				}
				if ( ! isset( $last_assigned[ $pid ] ) || $adate > $last_assigned[ $pid ] ) {
					$last_assigned[ $pid ] = $adate;
				}
				$compound = $pid . '|' . $role;
				if ( ! isset( $role_last_assigned[ $compound ] ) || $adate > $role_last_assigned[ $compound ] ) {
					$role_last_assigned[ $compound ] = $adate;
				}
				$recent_count[ $pid ] = ( $recent_count[ $pid ] ?? 0 ) + 1;
			}
			$out[ $target_wid ] = array(
				'lastAssigned'     => $last_assigned,
				'roleLastAssigned' => $role_last_assigned,
				'recentCount'      => $recent_count,
			);
		}
		return $out;
	}

	/**
	 * Order support candidates: conflict-free & available first, never-assigned / least-recently assigned next,
	 * then lowest recent count, and finally last name, first name, and ID.
	 *
	 * @param array<string,mixed>                           $left       First candidate.
	 * @param array<string,mixed>                           $right      Second candidate.
	 * @param array<string,array{last:string,first:string}> $sort_names Name lookup by participant ID.
	 */
	private static function compare_support_candidates( array $left, array $right, array $sort_names ): int {
		$rank     = static function ( array $candidate ): int {
			if ( ! empty( $candidate['away'] ) || ! empty( $candidate['sameWeekConflict'] ) ) {
				return 1;
			}
			return 0;
		};
		$conflict = $rank( $left ) <=> $rank( $right );
		if ( 0 !== $conflict ) {
			return $conflict;
		}

		$left_last  = (string) ( $left['lastAssignedDate'] ?? '' );
		$right_last = (string) ( $right['lastAssignedDate'] ?? '' );
		if ( '' === $left_last || '' === $right_last ) {
			if ( $left_last !== $right_last ) {
				return '' === $left_last ? -1 : 1;
			}
		} else {
			$recency = strcmp( $left_last, $right_last );
			if ( 0 !== $recency ) {
				return $recency;
			}
		}

		$count = (int) ( $left['recentCount'] ?? 0 ) <=> (int) ( $right['recentCount'] ?? 0 );
		if ( 0 !== $count ) {
			return $count;
		}

		$left_id    = (string) ( $left['id'] ?? '' );
		$right_id   = (string) ( $right['id'] ?? '' );
		$left_name  = $sort_names[ $left_id ] ?? array(
			'last'  => (string) ( $left['displayName'] ?? '' ),
			'first' => '',
		);
		$right_name = $sort_names[ $right_id ] ?? array(
			'last'  => (string) ( $right['displayName'] ?? '' ),
			'first' => '',
		);
		return strcasecmp(
			$left_name['last'] . "\0" . $left_name['first'] . "\0" . $left_id,
			$right_name['last'] . "\0" . $right_name['first'] . "\0" . $right_id
		);
	}

	/**
	 * Set or clear one support role.
	 *
	 * @param array<string,mixed> $input Assignment values.
	 * @return array<string,mixed> Assignment result.
	 * @throws Domain_Error When validation, scope, eligibility, or concurrency fails.
	 * @throws \RuntimeException When the assignment cannot be stored safely.
	 */
	public static function set( array $input ): array {
		global $wpdb;
		$week_id              = Input::id( $input['meetingWeekId'] ?? '', 'meetingWeekId' );
		$role                 = Support_Roles::stored_id( $input['role'] ?? '' );
		$participant_id       = null === ( $input['participantId'] ?? null ) || '' === ( $input['participantId'] ?? '' ) ? null : Input::id( $input['participantId'], 'participantId' );
		$expected_token       = array_key_exists( 'expectedToken', $input ) ? self::expected_state_token( $input ) : null;
		$expects_holder       = array_key_exists( 'expectedParticipantId', $input );
		$expected_participant = ! $expects_holder || null === $input['expectedParticipantId'] || '' === $input['expectedParticipantId']
			? null
			: Input::id( $input['expectedParticipantId'], 'expectedParticipantId' );
		$table                = Tables::name( 'support_assignments' );
		$notify_events        = array();
		$result               = self::with_support_write_lock(
			static function ( array $groups ) use ( $wpdb, $week_id, $role, $participant_id, $expected_token, $expects_holder, $expected_participant, $table, &$notify_events ): array {
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $week_id, $role, $participant_id, $expected_token, $expects_holder, $expected_participant, $table, $groups, &$notify_events ): array {
						return Db::transaction(
							static function () use ( $wpdb, $week_id, $role, $participant_id, $expected_token, $expects_holder, $expected_participant, $table, $groups, &$notify_events ): array {
								$week   = self::locked_week_row( $week_id );
								$period = Schedule_Period::for_week( $week );
								if ( null === $period ) {
									throw new Domain_Error( 'The selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
								}
								self::assert_active_support_month( $period['month'], $period['year'] );

								$existing_preview = self::read_row_or_null(
									$wpdb->prepare(
										'SELECT * FROM %i WHERE meeting_week_id = %s AND BINARY role = BINARY %s FOR UPDATE',
										$table,
										$week_id,
										$role
									),
									'The existing support-assignment slot could not be read safely.'
								);
								if ( $existing_preview ) {
									self::participant_row( (string) $existing_preview['participant_id'], true );
									Security::require_group( self::stored_assignment_group_id( $existing_preview ), Capabilities::MANAGE_SUPPORT_ROSTER );
								}
								if ( $expects_holder ) {
									$actual_participant = $existing_preview ? (string) $existing_preview['participant_id'] : null;
									if ( $expected_participant !== $actual_participant ) {
										throw new Domain_Error( 'The support assignment changed while it was being edited.', 409, 'stale_assignment' );
									}
								}

								$participant = null;
								if ( null !== $participant_id ) {
									if ( ! Support_Roles::is_enabled( $role ) ) {
										throw new Domain_Error( 'This support role is disabled and cannot receive a new assignment.', 409, 'role_disabled' );
									}
									$calendar    = self::assignment_calendar( $week, $role );
									$held_scope  = self::held_duty_scope( $role, $calendar );
									$participant = self::participant_row( $participant_id, true );
									Security::require_group( (int) $participant['group_id'], Capabilities::MANAGE_SUPPORT_ROSTER );
									if ( 'M' !== (string) ( $participant['gender'] ?? '' ) ) {
										throw new Domain_Error( 'Only male participants can receive support assignments.', 409, 'support_male_only' );
									}
									if ( ! self::eligible( $participant, $role, $week, $calendar ) ) {
										throw new Domain_Error( 'Participant is not eligible or available for this role.', 409, 'not_eligible' );
									}
									if ( 'weekend' !== $held_scope && self::has_chairman_duty( $participant_id, $week_id ) ) {
										throw new Domain_Error( 'The meeting chairman cannot also receive a support assignment that week.', 409, 'meeting_assignment_conflict' );
									}
									if ( 'midweek' !== $held_scope && self::has_public_talk_duty( $participant_id, $week ) ) {
										throw new Domain_Error( 'Participant already has a public-talk duty or an away talk that weekend.', 409, 'public_talk_conflict' );
									}
									if ( 'midweek' !== $held_scope && self::conducts_watchtower( $participant_id, $week ) ) {
										throw new Domain_Error( 'This brother conducts the Watchtower study that weekend. Choose somebody else, or first choose another conductor for that weekend.', 409, 'public_talk_conflict' );
									}
									$other = self::read_var(
										$wpdb->prepare(
											'SELECT id FROM %i WHERE meeting_week_id = %s AND participant_id = %s AND BINARY role <> BINARY %s LIMIT 1 FOR UPDATE',
											$table,
											$week_id,
											$participant_id,
											$role
										),
										'The participant support-role conflicts could not be checked safely.'
									);
									if ( $other ) {
										throw new Domain_Error( 'Participant already has a support role that week.', 409, 'slot_conflict' );
									}
								}

								$extra_participant_ids = null === $participant_id ? array() : array( $participant_id );
								$state                 = self::month_state(
									$period['month'],
									$period['year'],
									true,
									$extra_participant_ids,
									$groups
								);
								if ( null !== $expected_token ) {
									self::assert_expected_month_state( $state, $expected_token );
								}
								self::state_week( $state, $week_id );
								$existing = self::state_assignment( $state['assignments'], $week_id, $role );
								if (
								(bool) $existing_preview !== (bool) $existing
								|| (
								$existing_preview
								&& $existing
								&& (
									(string) $existing_preview['id'] !== (string) $existing['id']
									|| (string) $existing_preview['participant_id'] !== (string) $existing['participant_id']
								)
								)
								) {
									throw new \RuntimeException( 'The support-assignment slot changed while its month was being checkpointed.' );
								}

								if (
								$existing
								&& null !== $participant_id
								&& (string) $existing['participant_id'] === $participant_id
								&& 'manual' === self::assignment_source( $existing )
								) {
									return array(
										'success'    => true,
										'assignment' => self::shape_assignment(
											array_merge(
												$existing,
												array(
													'first_name' => $participant['first_name'],
													'last_name'  => $participant['last_name'],
													'current_group_id' => $participant['group_id'],
												)
											)
										),
										'revisionId' => null,
										'stateToken' => $state['stateToken'],
									);
								}

								if ( null === $participant_id ) {
									if ( ! $existing ) {
										return array(
											'success'    => true,
											'assignment' => null,
											'revisionId' => null,
											'stateToken' => $state['stateToken'],
										);
									}
									$revision_id = self::create_month_revision( $state, 'before_clear' );
									Db::assert_write(
										$wpdb->delete( $table, array( 'id' => $existing['id'] ), array( '%s' ) ),
										'Support assignment could not be removed.'
									);
									$new_state     = self::month_state( $period['month'], $period['year'], true, array(), $groups );
									$notify_events = self::diff_support_notification_events( $state['assignments'], $new_state['assignments'], $new_state['calendars'] );
									self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
									Security::require_audit(
										'support.assignment.delete',
										'support_revision',
										$revision_id,
										null,
										'success',
										array(
											'month'   => $period['month'],
											'year'    => $period['year'],
											'removed' => 1,
										)
									);
									return array(
										'success'    => true,
										'assignment' => null,
										'revisionId' => $revision_id,
										'stateToken' => $new_state['stateToken'],
									);
								}

								if ( ! is_array( $participant ) ) {
									throw new \RuntimeException( 'The selected support participant could not be read safely.' );
								}
								$action           = $existing ? 'before_reassign' : 'before_assign';
								$revision_id      = self::create_month_revision( $state, $action );
								$now              = Input::now();
								$assignment_group = $existing && (string) $existing['participant_id'] === $participant_id
								? self::stored_assignment_group_id( $existing )
								: (int) $participant['group_id'];
								// The same person keeps his mark, and whoever takes the place of a name that waits goes on waiting.
								$is_draft = $existing && ( ! empty( $existing['is_draft'] ) || (string) $existing['participant_id'] === $participant_id )
								? ! empty( $existing['is_draft'] )
								: Schedule_Drafts::waits( Schedule_Drafts::SUPPORT, $period['key'] );
								if ( $existing ) {
									Db::assert_write(
										$wpdb->update(
											$table,
											array(
												'participant_id' => $participant_id,
												'group_id' => $assignment_group,
												'assignment_source' => 'manual',
												'is_draft' => (int) $is_draft,
												'updated_at' => $now,
											),
											array( 'id' => $existing['id'] )
										)
									);
									$id = (string) $existing['id'];
								} else {
									$id = Input::uuid();
									Db::assert_write(
										$wpdb->insert(
											$table,
											array(
												'id'       => $id,
												'meeting_week_id' => $week_id,
												'role'     => $role,
												'participant_id' => $participant_id,
												'group_id' => $assignment_group,
												'assignment_source' => 'manual',
												'is_draft' => (int) $is_draft,
												'created_by' => self::current_actor_id(),
												'created_at' => $now,
												'updated_at' => $now,
											)
										)
									);
								}

								$new_state     = self::month_state( $period['month'], $period['year'], true, array(), $groups );
								$notify_events = self::diff_support_notification_events( $state['assignments'], $new_state['assignments'], $new_state['calendars'] );
								self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
								Security::require_audit(
									'support.assignment.write',
									'support_revision',
									$revision_id,
									$assignment_group,
									'success',
									array(
										'month' => $period['month'],
										'year'  => $period['year'],
									)
								);
								return array(
									'success'    => true,
									'assignment' => self::shape_assignment(
										array_merge(
											$existing ? $existing : array(),
											array(
												'id'       => $id,
												'meeting_week_id' => $week_id,
												'role'     => $role,
												'participant_id' => $participant_id,
												'assignment_source' => 'manual',
												'is_draft' => (int) $is_draft,
												'created_by' => $existing['created_by'] ?? self::current_actor_id(),
												'created_at' => $existing['created_at'] ?? $now,
												'updated_at' => $now,
												'first_name' => $participant['first_name'],
												'last_name' => $participant['last_name'],
												'group_id' => $assignment_group,
												'current_group_id' => $participant['group_id'],
											)
										)
									),
									'revisionId' => $revision_id,
									'stateToken' => $new_state['stateToken'],
								);
							}
						);
					}
				);
			}
		);
		Notifications::queue_assignment_events( $notify_events );
		return $result;
	}

	/**
	 * Atomically auto-fill selected weeks in one support-roster month.
	 *
	 * The complete month is checkpointed once before the selected-week writer
	 * runs. Every supplied week must belong to the declared Monday-start period.
	 *
	 * @param array<string,mixed> $input Period, selected weeks, historical confirmation, and expected token.
	 * @return array<string,mixed> Auto-fill result with the resulting month token.
	 * @throws Domain_Error When selected weeks do not belong to the requested period.
	 */
	public static function revisioned_auto_assign( array $input ): array {
		$period           = self::revision_period_input( $input );
		$expected_token   = self::expected_state_token( $input );
		$week_ids         = Input::array( $input['weekIds'] ?? null, 100, 'weekIds' );
		$week_ids         = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id, 'weekId' ), $week_ids ) ) );
		$allow_historical = Input::boolean( $input['allowHistorical'] ?? false, 'allowHistorical' );
		if ( array() === $week_ids ) {
			throw new Domain_Error( 'weekIds must not be empty.' );
		}

		return self::with_support_write_lock(
			static fn( array $groups ): array => \CLM\OverseerSuite\Support_Digest_Lock::with(
				static function () use ( $period, $expected_token, $week_ids, $allow_historical, $groups ): array {
					self::assert_active_support_month( $period['month'], $period['year'] );
					return Db::transaction(
						static function () use ( $period, $expected_token, $week_ids, $allow_historical, $groups ): array {
							$state = self::month_state( $period['month'], $period['year'], true, array(), $groups );
							self::assert_expected_month_state( $state, $expected_token );
							$period_week_ids = array_fill_keys(
								array_map( static fn( array $week ): string => (string) $week['id'], $state['weeks'] ),
								true
							);
							foreach ( $week_ids as $week_id ) {
								if ( ! isset( $period_week_ids[ $week_id ] ) ) {
									throw new Domain_Error(
										'Every selected week must belong to the requested support-roster month.',
										409,
										'support_week_period_mismatch'
									);
								}
							}

							$revision_id = self::create_month_revision( $state, 'before_auto_fill' );
							$result      = self::auto_assign( $week_ids, $allow_historical );
							$new_state   = self::month_state( $period['month'], $period['year'], true, array(), $groups );
							if ( hash_equals( (string) $state['stateToken'], (string) $new_state['stateToken'] ) ) {
								self::delete_revision( $revision_id );
								$revision_id = null;
							} else {
								self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
								Security::require_audit(
									'support.month.auto_fill',
									'support_revision',
									$revision_id,
									null,
									'success',
									array(
										'month'    => $period['month'],
										'year'     => $period['year'],
										'weeks'    => count( $week_ids ),
										'assigned' => max( 0, (int) ( $result['assigned'] ?? 0 ) ),
									)
								);
							}
							$result['revisionId'] = $revision_id;
							$result['stateToken'] = $new_state['stateToken'];
							return $result;
						}
					);
				}
			)
		);
	}

	/**
	 * Remove only assignments explicitly created by Auto-fill in one month.
	 *
	 * Legacy and manual rows are retained. The pre-reset roster is checkpointed
	 * first, making this action reversible through revision history.
	 *
	 * @param array<string,mixed> $input Period and expected current token.
	 * @return array{removed:int,revisionId:?string,stateToken:string}
	 */
	public static function reset_auto_fill( array $input ): array {
		$period         = self::revision_period_input( $input );
		$expected_token = self::expected_state_token( $input );
		$notify_events  = array();

		$result = self::with_support_write_lock(
			static function ( array $groups ) use ( $period, $expected_token, &$notify_events ): array {
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $period, $expected_token, $groups, &$notify_events ): array {
						self::assert_active_support_month( $period['month'], $period['year'] );
						Security::require_browser_session();
						return Db::transaction(
							static function () use ( $period, $expected_token, $groups, &$notify_events ): array {
								$state = self::month_state( $period['month'], $period['year'], true, array(), $groups );
								self::assert_expected_month_state( $state, $expected_token );
								$removed = self::auto_fill_count( $state['assignments'] );
								if ( 0 === $removed ) {
									return array(
										'removed'    => 0,
										'revisionId' => null,
										'stateToken' => $state['stateToken'],
									);
								}

								$revision_id = self::create_month_revision( $state, 'before_reset_auto_fill' );
								$week_ids    = array_map( static fn( array $week ): string => (string) $week['id'], $state['weeks'] );
								$deleted     = self::delete_assignments_for_weeks( $week_ids, 'auto_fill' );
								if ( $deleted !== $removed ) {
									throw new \RuntimeException( 'Auto-filled support assignments were not reset completely.' );
								}
								$new_state     = self::month_state( $period['month'], $period['year'], true, array(), $groups );
								$notify_events = self::diff_support_notification_events( $state['assignments'], $new_state['assignments'], $new_state['calendars'] );
								self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
								Security::require_audit(
									'support.month.reset_auto_fill',
									'support_revision',
									$revision_id,
									null,
									'success',
									array(
										'month'   => $period['month'],
										'year'    => $period['year'],
										'removed' => $removed,
									)
								);
								return array(
									'removed'    => $removed,
									'revisionId' => $revision_id,
									'stateToken' => $new_state['stateToken'],
								);
							}
						);
					}
				);
			}
		);
		Notifications::queue_assignment_events( $notify_events );
		return $result;
	}

	/**
	 * Restore one server-owned support-roster month checkpoint.
	 *
	 * The current state is checkpointed first whenever it differs, so restoring
	 * a saved version is itself reversible.
	 *
	 * @param string              $revision_id Saved revision identifier.
	 * @param array<string,mixed> $input       Expected current month token.
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	public static function restore_month_revision( string $revision_id, array $input ): array {
		return self::restore_month_revision_authorized( $revision_id, $input, true );
	}

	/**
	 * Restore one month checkpoint for an already authenticated signed mobile route.
	 *
	 * The mobile trust boundary authenticates the administrator device, fixed
	 * support-roster scope, request signature, timestamp, and nonce before reaching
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
		$revision_id    = Input::id( $revision_id, 'revisionId' );
		$expected_token = self::expected_state_token( $input );
		$notify_events  = array();

		$result = self::with_support_write_lock(
			static function ( array $groups ) use ( $wpdb, $revision_id, $expected_token, $require_browser_session, &$notify_events ): array {
				$revision_hint = self::revision_row( $revision_id, false );
				$month         = Input::integer( $revision_hint['month'] ?? 0, 1, 12, 'month' );
				$year          = Input::integer( $revision_hint['year'] ?? 0, 2000, 2200, 'year' );
				self::assert_active_support_month( $month, $year );
				if ( $require_browser_session ) {
					Security::require_browser_session();
				}

				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $revision_id, $expected_token, $month, $year, $groups, $require_browser_session, &$notify_events ): array {
						return Db::transaction(
							static function () use ( $wpdb, $revision_id, $expected_token, $month, $year, $groups, $require_browser_session, &$notify_events ): array {
								$revision_preview = self::revision_row( $revision_id, false );
								if ( (int) $revision_preview['month'] !== $month || (int) $revision_preview['year'] !== $year ) {
									throw new Domain_Error(
										'The selected support-roster version changed while it was being opened. Reload and try again.',
										409,
										'stale_support_revision'
									);
								}
								$detail_preview  = self::revision_assignment_rows( $revision_id, false );
								$participant_ids = array_values(
									array_unique(
										array_map(
											static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
											$detail_preview
										)
									)
								);
								$state           = self::month_state( $month, $year, true, $participant_ids, $groups );
								self::assert_expected_month_state( $state, $expected_token );

								$revision = self::revision_row( $revision_id, true );
								if ( (int) $revision['month'] !== $month || (int) $revision['year'] !== $year ) {
									throw new Domain_Error(
										'The selected support-roster version changed while it was being opened. Reload and try again.',
										409,
										'stale_support_revision'
									);
								}
								if ( ! hash_equals( (string) $revision['structure_hash'], (string) $state['structureHash'] ) ) {
									throw new Domain_Error(
										'This version no longer matches the month’s meeting weeks or support roles and cannot be restored safely.',
										409,
										'support_revision_structure_changed'
									);
								}
								$revision_assignments = self::revision_assignment_rows( $revision_id, true );
								self::assert_revision_integrity( $revision, $revision_assignments, $state );
								$uses_group_ownership   = self::revision_uses_group_ownership( $revision );
								$current_revision_token = self::assignment_state_token(
									(string) $state['structureHash'],
									$state['assignments'],
									$uses_group_ownership
								);
								if ( hash_equals( (string) $revision['state_token'], $current_revision_token ) ) {
									return array(
										'restored'   => count( $revision_assignments ),
										'revisionId' => $revision_id,
										'checkpointRevisionId' => null,
										'stateToken' => $state['stateToken'],
									);
								}

								self::validate_revision_assignments( $revision_assignments, $state, $groups );
								$checkpoint_id = self::create_month_revision( $state, 'before_restore', $revision_id );
								$week_ids      = array_map( static fn( array $week ): string => (string) $week['id'], $state['weeks'] );
								$deleted       = self::delete_assignments_for_weeks( $week_ids );
								if ( count( $state['assignments'] ) !== $deleted ) {
									throw new \RuntimeException( 'The current support roster month could not be replaced completely.' );
								}
								// Rows keep their ids, so open notices still name their duties.
								$revision_assignments = array_values( $revision_assignments );
								$restored_ids         = Db::restored_ids(
									Tables::name( 'support_assignments' ),
									array_map( static fn( array $assignment ): string => (string) ( $assignment['assignment_id'] ?? '' ), $revision_assignments )
								);
								// Somebody who has the duty now keeps his mark. Any other name waits when it
								// waited as the version was saved: putting one back publishes nothing.
								// Otherwise it is like one chosen by hand now.
								$waits = (int) Schedule_Drafts::waits( Schedule_Drafts::SUPPORT, sprintf( '%04d-%02d', $year, $month ) );
								foreach ( $revision_assignments as $index => $assignment ) {
									$current = self::state_assignment( $state['assignments'], (string) $assignment['meeting_week_id'], (string) $assignment['role'] );
									$data    = array(
										'id'              => $restored_ids[ $index ],
										'meeting_week_id' => (string) $assignment['meeting_week_id'],
										'role'            => (string) $assignment['role'],
										'participant_id'  => (string) $assignment['participant_id'],
										'group_id'        => self::stored_assignment_group_id( $assignment ),
										'assignment_source' => self::assignment_source( $assignment ),
										'is_draft'        => null !== $current && (string) $current['participant_id'] === (string) $assignment['participant_id']
											? (int) ! empty( $current['is_draft'] )
											: ( empty( $assignment['is_draft'] ) ? $waits : 1 ),
										'created_at'      => (string) $assignment['assignment_created_at'],
										'updated_at'      => null === ( $assignment['assignment_updated_at'] ?? null )
											? (string) $assignment['assignment_created_at']
											: (string) $assignment['assignment_updated_at'],
									);
									if ( null !== ( $assignment['assignment_created_by'] ?? null ) ) {
										$data['created_by'] = (int) $assignment['assignment_created_by'];
									}
									Db::assert_write(
										$wpdb->insert( Tables::name( 'support_assignments' ), $data ),
										'Support roster revision assignments could not be restored.'
									);
								}

								$new_state               = self::month_state( $month, $year, true, $participant_ids, $groups );
								$restored_revision_token = self::assignment_state_token(
									(string) $new_state['structureHash'],
									$new_state['assignments'],
									$uses_group_ownership
								);
								if ( ! hash_equals( (string) $revision['state_token'], $restored_revision_token ) ) {
									throw new \RuntimeException( 'The selected support-roster version could not be restored exactly.' );
								}
								$notify_events = self::diff_support_notification_events( $state['assignments'], $new_state['assignments'], $new_state['calendars'] );
								self::prune_month_revisions( $month, $year, array( $checkpoint_id, $revision_id ) );
								Security::require_audit(
									'support.month.revision.restore',
									'support_revision',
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
			}
		);
		Notifications::queue_assignment_events( $notify_events );
		return $result;
	}

	/**
	 * Fill unassigned support roles for selected weeks.
	 *
	 * What it chooses waits to be published, also in a published month, so
	 * nobody is told.
	 *
	 * @param string[] $week_ids        Meeting-week identifiers.
	 * @param bool     $allow_historical Whether an explicitly confirmed run may include past active weeks.
	 * @return array{assigned:int,skipped:int,meetingProgramFallbacks:int,unassigned:list<array<string,mixed>>} Assignment totals and coarse per-slot diagnostics.
	 * @throws Domain_Error When no valid weeks or group scope are supplied.
	 */
	public static function auto_assign( array $week_ids, bool $allow_historical = false ): array {
		global $wpdb;
		$week_ids = Input::array( $week_ids, 100, 'weekIds' );
		$week_ids = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id, 'weekId' ), $week_ids ) ) );
		if ( ! $week_ids ) {
			throw new Domain_Error( 'weekIds must not be empty.' );
		}
		$result                    = self::with_support_write_lock(
			static function ( array $groups ) use ( $wpdb, $week_ids, $allow_historical ): array {
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $week_ids, $groups, $allow_historical ): array {
						return Db::transaction(
							static function () use ( $wpdb, $week_ids, $groups, $allow_historical ): array {
								$week_table = Tables::name( 'meeting_weeks' );
								$in         = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
								$args       = array_merge( array( $week_table ), $week_ids );
						// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is generated solely from %s tokens and values remain prepare arguments.
								$weeks = self::read_results(
									$wpdb->prepare( "SELECT * FROM %i WHERE id IN ($in) ORDER BY BINARY id FOR UPDATE", ...$args ),
									'The selected meeting weeks could not be locked safely.'
								);
						// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
								$weeks = Schedule::sort_week_rows( $weeks );
								if ( count( $weeks ) !== count( $week_ids ) ) {
									throw new Domain_Error( 'One or more meeting weeks were not found.', 404, 'not_found' );
								}
								$today           = current_datetime()->format( 'Y-m-d' );
								$archived_months = self::archived_support_months();
								$dates_by_week   = array();
								foreach ( $weeks as $week ) {
									self::assert_active_support_period( $week, $archived_months );
									$dates = Support_Digests::resolved_dates( $week );
									if ( null === $dates ) {
										throw new Domain_Error( 'A selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
									}
									$dates_by_week[ (string) $week['id'] ] = $dates;
								}
								$calendars = Support_Digests::operational_week_states( $dates_by_week );
								foreach ( $weeks as $week ) {
									$week_id  = (string) $week['id'];
									$calendar = $calendars[ $week_id ];
									if ( true === $calendar['cancelled'] ) {
										throw new Domain_Error(
											'Support assignments are unavailable because a configured cancelling event overlaps this meeting week.',
											409,
											'support_week_cancelled'
										);
									}
									if ( ! $allow_historical && ( true === $calendar['midweekCancelled'] ? $calendar['weekend'] : $calendar['meeting'] ) < $today ) {
										throw new Domain_Error( 'Past weeks require an explicit historical auto-assignment confirmation.', 409, 'historical_confirmation_required' );
									}
								}
								$enabled_roles = Support_Roles::enabled();
								if ( array() === $enabled_roles ) {
									return array( 0, 0, 0, array() );
								}
								// The brothers and their other duties are read once for every
								// selected week, without row locks. Access::with_provisioning_lock
								// and Support_Digest_Lock, both held here, are what keep the
								// schedule, public-talk and support writers apart; the order of
								// these reads promises nothing about lock order. Only the brother
								// chosen for a slot is locked, by primary key, and checked again
								// just before his row is inserted (see auto_assign_week()).
								$sorted_week_ids    = array_map( static fn( array $week ): string => (string) $week['id'], $weeks );
								$participants_table = Tables::name( 'participants' );
								$group_in           = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
								// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $group_in contains generated %d tokens and values remain prepare arguments.
								$participant_rows = self::read_results(
									$wpdb->prepare(
										"SELECT * FROM %i
										 WHERE active = 1
										   AND recommendation_percentage > 0
										   AND gender = %s
										   AND group_id IN ({$group_in})
										 ORDER BY BINARY id
										 LIMIT 3001",
										$participants_table,
										'M',
										...$groups
									),
									'The eligible support participants could not be read safely.'
								);
								// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
								if ( count( $participant_rows ) > 3000 ) {
									throw new \RuntimeException( 'The eligible support-participant pool is too large to evaluate safely.' );
								}
								$participants = array();
								foreach ( $participant_rows as $participant_row ) {
									if (
										'M' !== (string) ( $participant_row['gender'] ?? '' )
										|| ! in_array( (int) ( $participant_row['group_id'] ?? 0 ), $groups, true )
									) {
										continue;
									}
									$participants[] = Participants::rules_row( $participant_row );
								}
								$support_in   = implode( ',', array_fill( 0, count( $sorted_week_ids ), '%s' ) );
								$support_args = array_merge( array( Tables::name( 'support_assignments' ) ), $sorted_week_ids );
								// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $support_in is generated solely from %s tokens and values remain prepare arguments.
								$existing_rows = self::read_results(
									$wpdb->prepare(
										"SELECT meeting_week_id,role,participant_id
										 FROM %i
										 WHERE meeting_week_id IN ({$support_in})
										 ORDER BY meeting_week_id,BINARY role,BINARY id
										 LIMIT 3001
										 FOR UPDATE",
										...$support_args
									),
									'The existing support roster could not be read safely.'
								);
								// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
								if ( count( $existing_rows ) > 3000 ) {
									throw new \RuntimeException( 'The existing support roster is too large to evaluate safely.' );
								}
								$used_by_week   = array();
								$filled_by_week = array();
								foreach ( $existing_rows as $existing_row ) {
									$row_week_id = (string) ( $existing_row['meeting_week_id'] ?? '' );
									if ( '' === $row_week_id ) {
										continue;
									}
									$row_participant_id = (string) ( $existing_row['participant_id'] ?? '' );
									if ( '' !== $row_participant_id ) {
										$used_by_week[ $row_week_id ][ $row_participant_id ] = true;
									}
									$row_role = (string) ( $existing_row['role'] ?? '' );
									if ( '' !== $row_role ) {
										$filled_by_week[ $row_week_id ][ $row_role ] = true;
									}
								}
								$requires_midweek          = (bool) array_filter(
									array_keys( $enabled_roles ),
									static fn( string $role ): bool => Support_Roles::applies_to( $role, 'midweek' )
								);
								$requires_weekend          = (bool) array_filter(
									array_keys( $enabled_roles ),
									static fn( string $role ): bool => Support_Roles::applies_to( $role, 'weekend' )
								);
								$meeting_contexts_by_week  = $requires_midweek
									? self::batch_meeting_assignment_contexts( $sorted_week_ids, $calendars )
									: array();
								$public_talk_by_week       = $requires_weekend
									? self::batch_public_talk_participants( $dates_by_week )
									: array();
								$assigned                  = 0;
								$skipped                   = 0;
								$meeting_program_fallbacks = 0;
								$unassigned                = array();
								$history                   = self::rotation_history( $sorted_week_ids );
								foreach ( $weeks as $week ) {
									$week_id                    = (string) $week['id'];
									$week_result                = self::auto_assign_week(
										$week,
										$groups,
										$history,
										$calendars[ $week_id ],
										$enabled_roles,
										$participants,
										$used_by_week[ $week_id ] ?? array(),
										$filled_by_week[ $week_id ] ?? array(),
										$meeting_contexts_by_week[ $week_id ] ?? array(
											'all'      => array(),
											'chairmen' => array(),
										),
										$public_talk_by_week[ $week_id ] ?? array()
									);
									$assigned                  += $week_result['assigned'];
									$skipped                   += $week_result['skipped'];
									$meeting_program_fallbacks += $week_result['meetingProgramFallbacks'];
									$unassigned                 = array_merge( $unassigned, $week_result['unassigned'] );
								}
								return array( $assigned, $skipped, $meeting_program_fallbacks, $unassigned );
							}
						);
					}
				);
			}
		);
		$assigned                  = $result[0];
		$skipped                   = $result[1];
		$meeting_program_fallbacks = $result[2];
		$unassigned                = $result[3];
		Security::audit(
			'support.auto_assign',
			'meeting_week_batch',
			hash( 'sha256', implode( '|', $week_ids ) ),
			null,
			'success',
			array(
				'weeks'                   => count( $week_ids ),
				'assigned'                => $assigned,
				'skipped'                 => $skipped,
				'meetingProgramFallbacks' => $meeting_program_fallbacks,
				'historicalConfirmation'  => $allow_historical,
			)
		);
		return array(
			'assigned'                => $assigned,
			'skipped'                 => $skipped,
			'meetingProgramFallbacks' => $meeting_program_fallbacks,
			'unassigned'              => $unassigned,
		);
	}

	/**
	 * Fill one already locked week inside the caller's batch transaction.
	 *
	 * @param array<string,mixed>                                       $week                     Meeting-week row.
	 * @param int[]                                                     $groups                   Authorized group IDs.
	 * @param array<string,mixed>                                       $history                  Mutable chronological rotation history.
	 * @param array<string,mixed>                                       $calendar                 Preloaded operational calendar state.
	 * @param array<string,array<string,mixed>>                         $enabled_roles            Enabled support-role definitions.
	 * @param list<array<string,mixed>>                                 $participants             Preloaded eligible male participants, read without locks.
	 * @param array<string,bool>                                        $used                     Participants already holding a support duty this week.
	 * @param array<string,bool>                                        $filled                   Support roles already filled this week.
	 * @param array{all:array<string,bool>,chairmen:array<string,bool>} $meeting_context          Preloaded midweek assignment context.
	 * @param array<string,bool>                                        $public_talk_participants Preloaded weekend public-talk duty set.
	 * @phpstan-param RotationHistory $history
	 * @return array{assigned:int,skipped:int,meetingProgramFallbacks:int,unassigned:list<array<string,mixed>>} Created and skipped slot results.
	 * @throws \RuntimeException When the chosen brother's row cannot be locked and read.
	 */
	private static function auto_assign_week(
		array $week,
		array $groups,
		array &$history,
		array $calendar,
		array $enabled_roles,
		array $participants,
		array $used,
		array $filled,
		array $meeting_context,
		array $public_talk_participants
	): array {
		global $wpdb;
		$week_id                   = (string) $week['id'];
		$support                   = Tables::name( 'support_assignments' );
		$created                   = 0;
		$missed                    = 0;
		$meeting_program_fallbacks = 0;
		$unassigned                = array();
		foreach ( $enabled_roles as $role => $definition ) {
			if ( isset( $filled[ $role ] ) ) {
				continue;
			}
			$role_kind     = (string) $definition['kind'];
			$meeting_scope = Support_Digests::held_scope( (string) $definition['meetingScope'], $calendar );
			if ( null === $meeting_scope ) {
				// An event cancels this duty's only meeting: nobody is missing.
				continue;
			}
			$cooldown_weeks        = (int) $definition['cooldownWeeks'];
			$basic_candidates      = array_values(
				array_filter(
					$participants,
					static function ( array $p ) use ( $role, $role_kind, $meeting_scope, $cooldown_weeks, $week, $week_id, $used, $public_talk_participants, $history, $calendar ): bool {
						return ! isset( $used[ $p['id'] ] )
							&& ( 'midweek' === $meeting_scope || ! isset( $public_talk_participants[ $p['id'] ] ) )
							&& ( 0 === $cooldown_weeks || ! self::did_kind_adjacent( $week_id, (string) $p['id'], $role_kind, $history ) )
							&& self::eligible( $p, $role, $week, $calendar );
					}
				)
			);
			$candidate_tiers       = self::meeting_assignment_candidate_tiers( $basic_candidates, $meeting_scope, $meeting_context );
			$recent_block          = $cooldown_weeks;
			$p                     = null;
			$used_meeting_fallback = false;
			foreach ( $candidate_tiers as $tier_name => $tier_candidates ) {
				if ( array() === $tier_candidates ) {
					continue;
				}
				$tier_recent_block = $cooldown_weeks;
				$candidates        = self::without_recent_kind( $tier_candidates, $week_id, $role_kind, $tier_recent_block, $history );
				while ( array() === $candidates && $tier_recent_block > 1 ) {
					--$tier_recent_block;
					$candidates = self::without_recent_kind( $tier_candidates, $week_id, $role_kind, $tier_recent_block, $history );
				}
				$recent_block = min( $recent_block, $tier_recent_block );
				usort(
					$candidates,
					static fn( array $a, array $b ): int => self::compare_rotation_candidates( $a, $b, $week_id, $role, $role_kind, $history )
				);
				foreach ( $candidates as $candidate ) {
					$candidate_id = (string) ( $candidate['id'] ?? '' );
					if (
						'' === $candidate_id
						|| isset( $used[ $candidate_id ] )
						|| ( 'weekend' !== $meeting_scope && isset( $meeting_context['chairmen'][ $candidate_id ] ) )
						|| ( 'midweek' !== $meeting_scope && isset( $public_talk_participants[ $candidate_id ] ) )
						|| ( $cooldown_weeks > 0 && self::did_kind_adjacent( $week_id, $candidate_id, $role_kind, $history ) )
						|| self::did_kind_recently( $week_id, $candidate_id, $role_kind, $tier_recent_block, $history )
					) {
						continue;
					}
					// The preloaded list was read without locks, so lock the one
					// brother about to be chosen and check his current row.
					$locked_candidate = self::locked_participant_row_or_null( $candidate_id );
					if (
						null === $locked_candidate
						|| 1 !== (int) ( $locked_candidate['active'] ?? 0 )
						|| (int) ( $locked_candidate['recommendation_percentage'] ?? 0 ) <= 0
						|| 'M' !== (string) ( $locked_candidate['gender'] ?? '' )
						|| ! in_array( (int) ( $locked_candidate['group_id'] ?? 0 ), $groups, true )
						|| ! self::eligible( $locked_candidate, $role, $week, $calendar )
					) {
						continue;
					}
					$p                     = $locked_candidate;
					$used_meeting_fallback = 'meetingFallback' === $tier_name;
					break 2;
				}
			}
			if ( ! $p ) {
				++$missed;
				$diagnostic   = self::auto_assign_skip_diagnostic(
					$participants,
					$definition,
					$week,
					$calendar,
					$week_id,
					$role_kind,
					$cooldown_weeks,
					$recent_block,
					$used,
					$meeting_context['chairmen'],
					$public_talk_participants,
					$history
				);
				$unassigned[] = array(
					'meetingWeekId' => $week_id,
					'weekDate'      => (string) ( $week['week_date'] ?? $week_id ),
					'role'          => $role,
					'roleLabel'     => (string) $definition['label'],
					'reasonCode'    => $diagnostic['reasonCode'],
					'reasonCodes'   => $diagnostic['reasonCodes'],
					'reason'        => $diagnostic['reason'],
				);
				continue;
			}
			$id  = Input::uuid();
			$now = Input::now();
			Db::assert_write(
				$wpdb->insert(
					$support,
					array(
						'id'                => $id,
						'meeting_week_id'   => $week_id,
						'role'              => $role,
						'participant_id'    => $p['id'],
						'group_id'          => (int) $p['group_id'],
						'assignment_source' => 'auto_fill',
						'is_draft'          => 1,
						'created_by'        => self::current_actor_id(),
						'created_at'        => $now,
						'updated_at'        => $now,
					)
				)
			);
			$used[ $p['id'] ] = true;
			$filled[ $role ]  = true;
			++$created;
			if ( $used_meeting_fallback ) {
				++$meeting_program_fallbacks;
			}
			$participant_id                                   = (string) $p['id'];
			$history['total'][ $participant_id ]              = ( $history['total'][ $participant_id ] ?? 0 ) + 1;
			$history['role'][ $participant_id . '|' . $role ] = ( $history['role'][ $participant_id . '|' . $role ] ?? 0 ) + 1;
			$history['kinds'][ $week_id ][ $participant_id ][ $role_kind ] = true;
		}
		return array(
			'assigned'                => $created,
			'skipped'                 => $missed,
			'meetingProgramFallbacks' => $meeting_program_fallbacks,
			'unassigned'              => $unassigned,
		);
	}

	/**
	 * Separate normal candidates from non-chairman meeting-program fallbacks.
	 *
	 * Weekend-only roles do not overlap the midweek Meeting Schedule. For
	 * midweek and both-meeting roles, the authoritative chairman is never a
	 * candidate; every other meeting-program assignee remains available only
	 * after the normal candidate tier is exhausted.
	 *
	 * @param list<array<string,mixed>>                                 $candidates      Otherwise eligible candidates.
	 * @param string                                                    $meeting_scope   Role meeting scope.
	 * @param array{all:array<string,bool>,chairmen:array<string,bool>} $meeting_context Meeting assignment sets.
	 * @return array{preferred:list<array<string,mixed>>,meetingFallback:list<array<string,mixed>>} Ordered candidate tiers.
	 */
	private static function meeting_assignment_candidate_tiers( array $candidates, string $meeting_scope, array $meeting_context ): array {
		if ( 'weekend' === $meeting_scope ) {
			return array(
				'preferred'       => $candidates,
				'meetingFallback' => array(),
			);
		}

		$preferred        = array();
		$meeting_fallback = array();
		foreach ( $candidates as $candidate ) {
			$participant_id = (string) ( $candidate['id'] ?? '' );
			if ( '' === $participant_id || isset( $meeting_context['chairmen'][ $participant_id ] ) ) {
				continue;
			}
			if ( isset( $meeting_context['all'][ $participant_id ] ) ) {
				$meeting_fallback[] = $candidate;
			} else {
				$preferred[] = $candidate;
			}
		}
		return array(
			'preferred'       => $preferred,
			'meetingFallback' => $meeting_fallback,
		);
	}

	/**
	 * Explain why an empty role could not be auto-filled without exposing people or private dates.
	 *
	 * @param list<array<string,mixed>> $participants             Active participants with Auto-fill enabled.
	 * @param array<string,mixed>       $definition               Configured role definition.
	 * @param array<string,mixed>       $week                     Meeting-week row.
	 * @param array<string,mixed>       $calendar                 Preloaded operational calendar state.
	 * @param string                    $week_id                  Meeting-week identifier.
	 * @param string                    $role_kind                Rotation family.
	 * @param int                       $cooldown_weeks           Configured cooldown.
	 * @param int                       $recent_block             Relaxed cooldown used by the assignment attempt.
	 * @param array<string,bool>        $used                     Participants already used in this support week.
	 * @param array<string,bool>        $meeting_chairmen         Participants serving as meeting chairman.
	 * @param array<string,bool>        $public_talk_participants Participants with a weekend public-talk duty.
	 * @param array<string,mixed>       $history                  Rotation history.
	 * @phpstan-param RotationHistory $history
	 * @return array{reasonCode:string,reasonCodes:list<string>,reason:string} Coarse, non-identifying diagnostic.
	 */
	private static function auto_assign_skip_diagnostic(
		array $participants,
		array $definition,
		array $week,
		array $calendar,
		string $week_id,
		string $role_kind,
		int $cooldown_weeks,
		int $recent_block,
		array $used,
		array $meeting_chairmen,
		array $public_talk_participants,
		array $history
	): array {
		if ( array() === $participants ) {
			return self::auto_assign_diagnostic_result( array( 'no_auto_fill_candidates' ) );
		}

		$meeting_scope   = Support_Digests::held_scope( (string) $definition['meetingScope'], $calendar );
		$approval        = (string) $definition['approvalField'];
		$role_candidates = array_values(
			array_filter(
				$participants,
				static fn( array $participant ): bool => ! empty( $participant['active'] )
					&& (int) ( $participant['recommendation_percentage'] ?? 0 ) > 0
					&& 'M' === (string) ( $participant['gender'] ?? '' )
					&& ! empty( $participant[ $approval ] )
			)
		);
		if ( array() === $role_candidates ) {
			return self::auto_assign_diagnostic_result( array( 'role_requirements' ) );
		}

		$reason_codes = array();
		$candidates   = array_values(
			array_filter(
				$role_candidates,
				static fn( array $participant ): bool => self::available( $participant, $week, (string) $definition['meetingScope'], $calendar )
			)
		);
		if ( count( $candidates ) < count( $role_candidates ) ) {
			$reason_codes[] = 'unavailable';
		}
		if ( array() === $candidates ) {
			return self::auto_assign_diagnostic_result( $reason_codes );
		}

		$remaining = array_values(
			array_filter(
				$candidates,
				static fn( array $participant ): bool => ! isset( $used[ (string) ( $participant['id'] ?? '' ) ] )
			)
		);
		if ( count( $remaining ) < count( $candidates ) ) {
			$reason_codes[] = 'other_support_duty';
		}
		$candidates = $remaining;
		if ( array() === $candidates ) {
			return self::auto_assign_diagnostic_result( $reason_codes );
		}

		if ( 'weekend' !== $meeting_scope ) {
			$remaining = array_values(
				array_filter(
					$candidates,
					static fn( array $participant ): bool => ! isset( $meeting_chairmen[ (string) ( $participant['id'] ?? '' ) ] )
				)
			);
			if ( count( $remaining ) < count( $candidates ) ) {
				$reason_codes[] = 'chairman_duty';
			}
			$candidates = $remaining;
			if ( array() === $candidates ) {
				return self::auto_assign_diagnostic_result( $reason_codes );
			}
		}

		if ( 'midweek' !== $meeting_scope ) {
			$remaining = array_values(
				array_filter(
					$candidates,
					static fn( array $participant ): bool => ! isset( $public_talk_participants[ (string) ( $participant['id'] ?? '' ) ] )
				)
			);
			if ( count( $remaining ) < count( $candidates ) ) {
				$reason_codes[] = 'public_talk_duty';
			}
			$candidates = $remaining;
			if ( array() === $candidates ) {
				return self::auto_assign_diagnostic_result( $reason_codes );
			}
		}

		$remaining = array_values(
			array_filter(
				$candidates,
				static function ( array $participant ) use ( $cooldown_weeks, $history, $recent_block, $role_kind, $week_id ): bool {
					$participant_id = (string) ( $participant['id'] ?? '' );
					return ( 0 === $cooldown_weeks || ! self::did_kind_adjacent( $week_id, $participant_id, $role_kind, $history ) )
						&& ! self::did_kind_recently( $week_id, $participant_id, $role_kind, $recent_block, $history );
				}
			)
		);
		if ( count( $remaining ) < count( $candidates ) ) {
			$reason_codes[] = 'rotation_cooldown';
		}
		if ( array() === $remaining ) {
			return self::auto_assign_diagnostic_result( $reason_codes );
		}

		return self::auto_assign_diagnostic_result( array( 'candidate_changed' ) );
	}

	/**
	 * Shape a stable support Auto-fill diagnostic from coarse causal codes.
	 *
	 * @param array $reason_codes Ordered non-identifying reason codes.
	 * @phpstan-param list<string> $reason_codes
	 * @return array{reasonCode:string,reasonCodes:list<string>,reason:string} REST-safe diagnostic.
	 */
	private static function auto_assign_diagnostic_result( array $reason_codes ): array {
		if ( array( 'no_auto_fill_candidates' ) === $reason_codes ) {
			return array(
				'reasonCode'  => 'no_auto_fill_candidates',
				'reasonCodes' => $reason_codes,
				'reason'      => 'No active male participant in the authorized groups has Auto-fill enabled.',
			);
		}

		$reason_map   = array(
			'role_requirements'  => 'the male-only role policy or approval requirements',
			'unavailable'        => 'availability on a required meeting date',
			'other_support_duty' => 'another support assignment this week',
			'chairman_duty'      => 'the chairman assignment for this meeting',
			'public_talk_duty'   => 'a public-talk duty this week',
			'rotation_cooldown'  => 'the configured rotation cooldown',
			'candidate_changed'  => 'a candidate change during the final safety check',
		);
		$reason_codes = array_values( array_intersect( array_keys( $reason_map ), $reason_codes ) );
		if ( array() === $reason_codes ) {
			$reason_codes = array( 'candidate_changed' );
		}
		$labels      = array_map( static fn( string $code ): string => $reason_map[ $code ], $reason_codes );
		$last_label  = array_pop( $labels );
		$reason_list = array() === $labels ? (string) $last_label : implode( ', ', $labels ) . ' or ' . $last_label;
		return array(
			'reasonCode'  => 1 === count( $reason_codes ) ? $reason_codes[0] : 'mixed_constraints',
			'reasonCodes' => $reason_codes,
			'reason'      => 'No eligible participant remained; people with Auto-fill enabled were blocked by ' . $reason_list . '. Auto-fill keeps existing assignments and does not rearrange other roles.',
		);
	}

	/**
	 * Determine whether a participant is eligible for a role and week.
	 *
	 * @param array<string,mixed>      $p    Participant rules row.
	 * @param string                   $role Support role.
	 * @param array<string,mixed>      $week Meeting-week row.
	 * @param array<string,mixed>|null $calendar Preloaded operational calendar state.
	 * @throws \RuntimeException When operational event state cannot be read safely.
	 */
	private static function eligible( array $p, string $role, array $week, ?array $calendar = null ): bool {
		$definition = Support_Roles::enabled_definition( $role );
		if ( null === $definition ) {
			return false;
		}
		$approval_field = (string) $definition['approvalField'];
		return ! empty( $p['active'] )
			&& 'M' === (string) ( $p['gender'] ?? '' )
			&& ! empty( $p[ $approval_field ] )
			&& self::available( $p, $week, (string) $definition['meetingScope'], $calendar );
	}

	/**
	 * Resolve one operational week and reject a new duty when no meeting of its role
	 * is held.
	 *
	 * Clearing an existing assignment intentionally bypasses this guard so a name
	 * retained from before the event was configured can still be removed.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @param string              $role Support role that is about to be filled.
	 * @return array<string,mixed> Operational calendar state.
	 * @throws Domain_Error When the week is unresolved or cancelled.
	 */
	private static function assignment_calendar( array $week, string $role ): array {
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			throw new Domain_Error( 'The selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$calendar = Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];
		if ( true === $calendar['cancelled'] ) {
			throw new Domain_Error(
				'Support assignments are unavailable because a configured cancelling event overlaps this meeting week.',
				409,
				'support_week_cancelled'
			);
		}
		if ( null === self::held_duty_scope( $role, $calendar ) ) {
			throw new Domain_Error(
				true === $calendar['midweekCancelled']
					? 'Nobody can be assigned to this duty because an event cancels the midweek meeting this week.'
					: 'Nobody can be assigned to this duty because an event cancels the weekend meeting this week.',
				409,
				'support_week_cancelled'
			);
		}
		return $calendar;
	}

	/**
	 * Which meetings of a stored role are held in one week; null when none is.
	 *
	 * @param string              $role     Stable stored role ID.
	 * @param array<string,mixed> $calendar Operational calendar state.
	 */
	private static function held_duty_scope( string $role, array $calendar ): ?string {
		$definition = Support_Roles::definition( $role );
		return Support_Digests::held_scope( is_array( $definition ) ? (string) ( $definition['meetingScope'] ?? 'both' ) : 'both', $calendar );
	}

	/**
	 * Determine participant availability for a meeting week.
	 *
	 * @param array<string,mixed>      $p     Participant rules row.
	 * @param array<string,mixed>      $week  Meeting-week row.
	 * @param string                   $scope Configured role meeting scope.
	 * @param array<string,mixed>|null $calendar Preloaded operational calendar state.
	 * @throws \RuntimeException When operational event state cannot be read safely.
	 */
	private static function available( array $p, array $week, string $scope, ?array $calendar = null ): bool {
		if ( ! in_array( $scope, array( 'midweek', 'weekend', 'both' ), true ) ) {
			return false;
		}
		if ( null === $calendar ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null === $dates ) {
				return false;
			}
			$calendar = Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];
		}
		$scope = Support_Digests::held_scope( $scope, $calendar );
		if ( null === $scope ) {
			return false;
		}
		$midweek_date = $calendar['effectiveMeeting'] ?? $calendar['nominalMeeting'] ?? null;
		if ( ! is_string( $midweek_date ) ) {
			return false;
		}
		if ( 'weekend' !== $scope && ! Schedule::available_on_date_for_rules( $p, $midweek_date, 'midweek' ) ) {
			return false;
		}
		$weekend_date = $calendar['weekend'] ?? null;
		return 'midweek' === $scope
			|| ( is_string( $weekend_date ) && Schedule::available_on_date_for_rules( $p, $weekend_date, 'weekend' ) );
	}

	/**
	 * Check whether a participant is the authoritative chairman that week.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param string $week_id        Meeting-week identifier.
	 */
	private static function has_chairman_duty( string $participant_id, string $week_id ): bool {
		global $wpdb;
		$a    = Tables::name( 'assignments' );
		$p    = Tables::name( 'meeting_parts' );
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT a.id, a.role, mp.part_type
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 WHERE mp.meeting_week_id = %s
				   AND a.participant_id = %s
				   AND mp.part_type = %s
				   AND a.role = %s
				 ORDER BY a.id LIMIT 50 FOR UPDATE',
				$a,
				$p,
				$week_id,
				$participant_id,
				'chairman',
				'chairman'
			),
			'The participant chairman duty could not be checked safely.'
		);
		foreach ( $rows as $row ) {
			if (
				'chairman' === (string) ( $row['role'] ?? '' )
				&& 'chairman' === (string) ( $row['part_type'] ?? '' )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Load all midweek meeting assignees and authoritative chairmen for the selected weeks in one read.
	 *
	 * The primary chairman slot is the assignment whose role and part type are
	 * both "chairman". Derived opening and concluding rows alone do not create a
	 * separate hard conflict. This is the one place that rule is applied to a
	 * week's rows; meeting_assignment_context() wraps it for a single week. It
	 * takes no row locks: the schedule writers that give a brother a part hold
	 * Access::with_provisioning_lock, as every support mutation does.
	 *
	 * @param string[]                          $week_ids  Meeting-week identifiers.
	 * @param array<string,array<string,mixed>> $calendars Preloaded operational calendar states keyed by week ID.
	 * @return array<string,array{all:array<string,bool>,chairmen:array<string,bool>}> Assignment participant sets keyed by week ID.
	 * @throws \RuntimeException When the complete assignment set exceeds the safety bound.
	 */
	private static function batch_meeting_assignment_contexts( array $week_ids, array $calendars ): array {
		global $wpdb;
		if ( array() === $week_ids ) {
			return array();
		}
		$assignments = Tables::name( 'assignments' );
		$parts       = Tables::name( 'meeting_parts' );
		$week_in     = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$args        = array_merge( array( $assignments, $parts ), $week_ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $week_in is generated solely from %s tokens and values remain prepare arguments.
		$rows = self::read_results(
			$wpdb->prepare(
				"SELECT mp.meeting_week_id,a.participant_id,a.role,mp.part_type
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 WHERE mp.meeting_week_id IN ({$week_in})
				 ORDER BY mp.meeting_week_id,a.participant_id,a.role,mp.part_type,BINARY a.id
				 LIMIT 10001",
				...$args
			),
			'The meeting-program assignment context could not be read safely.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( count( $rows ) > 10000 ) {
			throw new \RuntimeException( 'The meeting-program assignee set is too large to evaluate safely.' );
		}
		$contexts = array();
		foreach ( $rows as $row ) {
			$row_week_id = (string) ( $row['meeting_week_id'] ?? '' );
			if ( '' === $row_week_id ) {
				continue;
			}
			$circuit_visit = (bool) ( $calendars[ $row_week_id ]['circuitVisit'] ?? false );
			if ( $circuit_visit && 'cbs' === ( $row['part_type'] ?? null ) ) {
				continue;
			}
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( '' === $participant_id ) {
				continue;
			}
			if ( ! isset( $contexts[ $row_week_id ] ) ) {
				$contexts[ $row_week_id ] = array(
					'all'      => array(),
					'chairmen' => array(),
				);
			}
			$contexts[ $row_week_id ]['all'][ $participant_id ] = true;
			if ( 'chairman' === (string) ( $row['role'] ?? '' ) && 'chairman' === (string) ( $row['part_type'] ?? '' ) ) {
				$contexts[ $row_week_id ]['chairmen'][ $participant_id ] = true;
			}
		}
		return $contexts;
	}

	/**
	 * Load all meeting assignees and authoritative chairmen for one week.
	 *
	 * @param string $week_id       Meeting-week identifier.
	 * @param bool   $circuit_visit Whether the CBS rows are dormant this week.
	 * @return array{all:array<string,bool>,chairmen:array<string,bool>} Assignment participant sets.
	 * @throws \RuntimeException When the complete assignment set exceeds the safety bound.
	 */
	private static function meeting_assignment_context( string $week_id, bool $circuit_visit = false ): array {
		$contexts = self::batch_meeting_assignment_contexts(
			array( $week_id ),
			array( $week_id => array( 'circuitVisit' => $circuit_visit ) )
		);
		return $contexts[ $week_id ] ?? array(
			'all'      => array(),
			'chairmen' => array(),
		);
	}

	/**
	 * Return only participant IDs with support duty on a uniquely resolved weekend meeting date.
	 *
	 * This is an internal boundary for the public-talk module: it exposes neither
	 * support roles nor participant details. The talk candidates mark these
	 * brothers so a talk duty can be given to one with a note, not refused.
	 *
	 * @param string $date Weekend meeting calendar date.
	 * @return list<string> Participant identifiers, or an empty list when no meeting week matches.
	 * @throws \RuntimeException When the bounded support set cannot be read safely.
	 */
	public static function participant_ids_for_sunday_date( string $date ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$date = Input::date( $date, 'date' );
		$week = self::week_for_sunday_date( $date );
		if ( null === $week ) {
			return array();
		}
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT participant_id,role FROM %i WHERE meeting_week_id = %s ORDER BY participant_id,role LIMIT 3001',
				Tables::name( 'support_assignments' ),
				$week['id']
			),
			'The weekend support-duty filter could not be read safely.'
		);
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The weekend support-duty filter is too large to evaluate safely.' );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'weekend' ) ) {
				$ids[ (string) ( $row['participant_id'] ?? '' ) ] = true;
			}
		}
		unset( $ids[''] );
		return array_keys( $ids );
	}

	/**
	 * Check whether a participant has any non-cancelled public-talk duty that weekend.
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $week           Meeting-week row.
	 * @throws Domain_Error When the meeting-week date cannot be resolved.
	 */
	private static function has_public_talk_duty( string $participant_id, array $week ): bool {
		global $wpdb;
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			throw new Domain_Error( 'The selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$local = (bool) self::read_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE date = %s AND status <> 'cancelled'
				   AND (
				     (is_local = 1 AND speaker_participant_id = %s)
				     OR chairman_participant_id = %s
				     OR watchtower_reader_participant_id = %s
				   )
				 ORDER BY id LIMIT 1 FOR UPDATE",
				Tables::name( 'public_talks' ),
				$dates['sunday'],
				$participant_id,
				$participant_id,
				$participant_id
			),
			'The participant public-talk duty could not be checked safely.'
		);
		return $local || in_array( $participant_id, Public_Talk_Away::participant_ids_on( (string) $dates['sunday'] ), true );
	}

	/**
	 * The weekend meeting dates in a range on which a publisher has a weekend
	 * support duty, soonest first.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param string $from           First date (Y-m-d), inclusive.
	 * @param string $to             Last date (Y-m-d), inclusive.
	 * @return list<string>
	 * @throws \RuntimeException When the roster cannot be read safely.
	 */
	public static function weekend_duty_dates( string $participant_id, string $from, string $to ): array {
		global $wpdb;
		$rows  = self::read_results(
			$wpdb->prepare(
				'SELECT s.role,w.id,w.week_date,w.month,w.year FROM %i s INNER JOIN %i w ON w.id = s.meeting_week_id WHERE s.participant_id = %s AND w.year BETWEEN %d AND %d ORDER BY w.year,w.month,w.id LIMIT 3001',
				Tables::name( 'support_assignments' ),
				Tables::name( 'meeting_weeks' ),
				$participant_id,
				(int) substr( $from, 0, 4 ) - 1,
				(int) substr( $to, 0, 4 ) + 1
			),
			'The weekend support duties could not be read safely.'
		);
		$dates = array();
		foreach ( $rows as $row ) {
			$date = (string) ( Support_Digests::resolved_dates( $row )['weekend'] ?? '' );
			if ( $date >= $from && $date <= $to && Support_Roles::applies_to( (string) $row['role'], 'weekend' ) ) {
				$dates[ $date ] = true;
			}
		}
		ksort( $dates );
		return array_map( 'strval', array_keys( $dates ) );
	}

	/**
	 * Whether a participant conducts the Watchtower study that weekend, also
	 * when he waits to be published: nobody is given two duties.
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $week           Meeting-week row.
	 */
	private static function conducts_watchtower( string $participant_id, array $week ): bool {
		$date = (string) ( Support_Digests::resolved_dates( $week )['sunday'] ?? '' );
		return '' !== $date && ( Watchtower_Conductors::for_dates( array( $date ), true, true )[ $date ]['participantId'] ?? null ) === $participant_id;
	}

	/**
	 * Load linked local speakers and internal duties for the week's weekend meeting.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @return array<string,bool> Participant-ID set.
	 * @throws Domain_Error When the meeting-week date cannot be resolved.
	 */
	private static function public_talk_participants( array $week ): array {
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			throw new Domain_Error( 'The selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		return self::batch_public_talk_participants( array( 'week' => $dates ) )['week'] ?? array();
	}

	/**
	 * Load the weekend public-talk and away-talk duties for the selected weeks in two reads.
	 *
	 * A brother counts when he is the local speaker, the chairman or the
	 * Watchtower reader of a talk that is not cancelled, conducts the Watchtower
	 * study, or has an away talk that day. This is the one place that rule is applied to a list;
	 * public_talk_participants() wraps it for a single week. It takes no row
	 * locks: the writers that give a brother a talk duty or an away talk hold
	 * Support_Digest_Lock, as every support mutation does.
	 *
	 * @param array<string,array<string,mixed>> $dates_by_week Resolved week date arrays keyed by week ID.
	 * @return array<string,array<string,bool>> Participant-ID sets keyed by week ID.
	 * @throws \RuntimeException When the authoritative duty set exceeds the safety bound.
	 */
	private static function batch_public_talk_participants( array $dates_by_week ): array {
		global $wpdb;
		$sunday_by_week = array();
		$unique_sundays = array();
		foreach ( $dates_by_week as $week_id => $dates ) {
			$sunday = (string) ( $dates['sunday'] ?? '' );
			if ( '' !== $sunday ) {
				$sunday_by_week[ $week_id ] = $sunday;
				$unique_sundays[ $sunday ]  = true;
			}
		}
		$sundays = array_keys( $unique_sundays );
		if ( array() === $sundays ) {
			return array();
		}
		sort( $sundays, SORT_STRING );
		$date_in = implode( ',', array_fill( 0, count( $sundays ), '%s' ) );
		$args    = array_merge( array( Tables::name( 'public_talks' ) ), $sundays );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $date_in is generated solely from %s tokens and values remain prepare arguments.
		$rows = self::read_results(
			$wpdb->prepare(
				"SELECT date,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,is_local
				 FROM %i
				 WHERE date IN ({$date_in}) AND status <> 'cancelled'
				   AND (
				     (is_local = 1 AND speaker_participant_id IS NOT NULL)
				     OR chairman_participant_id IS NOT NULL
				     OR watchtower_reader_participant_id IS NOT NULL
				   )
				 ORDER BY date,BINARY id
				 LIMIT 2001",
				...$args
			),
			'The public-talk duties could not be read safely.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The public-talk duty set is too large to evaluate safely.' );
		}
		$by_date = array();
		foreach ( $rows as $row ) {
			$date = (string) ( $row['date'] ?? '' );
			if ( '' === $date ) {
				continue;
			}
			$ids = array(
				1 === (int) ( $row['is_local'] ?? 0 ) ? (string) ( $row['speaker_participant_id'] ?? '' ) : '',
				(string) ( $row['chairman_participant_id'] ?? '' ),
				(string) ( $row['watchtower_reader_participant_id'] ?? '' ),
			);
			foreach ( $ids as $id ) {
				if ( '' !== $id ) {
					$by_date[ $date ][ $id ] = true;
				}
			}
		}
		foreach ( Public_Talk_Away::participant_ids_by_dates( $sundays ) as $date => $away_ids ) {
			foreach ( $away_ids as $id ) {
				$by_date[ $date ][ $id ] = true;
			}
		}
		foreach ( Watchtower_Conductors::for_dates( array_map( 'strval', $sundays ), true, true ) as $date => $conductor ) {
			if ( null !== $conductor['participantId'] ) {
				$by_date[ $date ][ $conductor['participantId'] ] = true;
			}
		}
		$out = array();
		foreach ( $sunday_by_week as $week_id => $sunday ) {
			$out[ $week_id ] = $by_date[ $sunday ] ?? array();
		}
		return $out;
	}

	/**
	 * Resolve the unique meeting week whose weekend meeting matches a date.
	 *
	 * Callers that mutate data hold Support_Digest_Lock. Candidate reads use this
	 * only for filtering and repeat the conflict check during the authoritative save.
	 *
	 * @param string $date Weekend meeting date.
	 * @return array<string,mixed>|null Matching meeting-week row.
	 * @throws Domain_Error When more than one week resolves to the date.
	 * @throws \RuntimeException When the week set cannot be read safely.
	 */
	private static function week_for_sunday_date( string $date ): ?array {
		global $wpdb;
		$year = (int) substr( $date, 0, 4 );
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE year BETWEEN %d AND %d ORDER BY year,month,id LIMIT 1001',
				Tables::name( 'meeting_weeks' ),
				$year - 1,
				$year + 1
			),
			'The public-talk meeting week could not be read safely.'
		);
		if ( count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The public-talk meeting-week window is too large to evaluate safely.' );
		}
		$matches = array_values(
			array_filter(
				$rows,
				static function ( array $week ) use ( $date ): bool {
					$dates = Support_Digests::resolved_dates( $week );
					return null !== $dates && $date === $dates['sunday'];
				}
			)
		);
		if ( count( $matches ) > 1 ) {
			throw new Domain_Error( 'More than one meeting week resolves to that weekend meeting date.', 409, 'ambiguous_week_date' );
		}
		return array() === $matches ? null : $matches[0];
	}

	/**
	 * Build the local tool's chronological support-rotation state.
	 *
	 * Aggregate counts cover saved support history from operational meetings;
	 * assignments retained on cancelled weeks are excluded. Row-level assignments
	 * are loaded only for the selected weeks and their bounded
	 * recency/adjacency window, so ordinary history growth does not make every
	 * auto-fill read every saved assignment.
	 *
	 * @param array $target_week_ids Weeks being filled in this transaction.
	 * @phpstan-param list<string> $target_week_ids
	 * @return array{total:array<string,int>,role:array<string,int>,prior:array<string,list<string>>,adjacent:array<string,list<string>>,kinds:array<string,array<string,array<string,bool>>>} Rotation history.
	 * @throws \RuntimeException When history cannot be read completely.
	 */
	private static function rotation_history( array $target_week_ids ): array {
		global $wpdb;
		$week_rows = self::read_results(
			$wpdb->prepare( 'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 12001', Tables::name( 'meeting_weeks' ) ),
			'The support-rotation meeting history could not be read safely.'
		);
		if ( count( $week_rows ) > 12000 ) {
			throw new \RuntimeException( 'The support-rotation meeting history is too large to evaluate safely.' );
		}
		$history_lookback = max( self::RECENCY_LOOKBACK, Support_Roles::max_cooldown_weeks() );
		$role_definitions = Support_Roles::all();
		$operational      = self::operational_rotation_history( Schedule::sort_week_rows( $week_rows ) );
		$week_rows        = $operational['weeks'];
		$cancelled_dates  = $operational['cancelledDates'];
		$cancelled_ids    = $operational['cancelledWeekIds'];
		$week_starts      = $operational['starts'];
		$week_ids         = array_values( array_map( static fn( array $row ): string => (string) $row['id'], $week_rows ) );
		$week_indexes     = array_flip( $week_ids );
		$prior            = array();
		$adjacent         = array();
		$last_index       = count( $week_ids ) - 1;
		foreach ( $week_ids as $index => $week_id ) {
			$start                = max( 0, $index - $history_lookback );
			$prior[ $week_id ]    = array_reverse( array_slice( $week_ids, $start, $index - $start ) );
			$adjacent[ $week_id ] = array();
			if (
				$index > 0
				&& self::rotation_neighbor_connected(
					$week_starts[ $week_id ],
					$week_starts[ $week_ids[ $index - 1 ] ],
					$cancelled_dates
				)
			) {
				$adjacent[ $week_id ][] = $week_ids[ $index - 1 ];
			}
			if (
				isset( $week_ids[ $index + 1 ] )
				&& self::rotation_neighbor_connected(
					$week_starts[ $week_id ],
					$week_starts[ $week_ids[ $index + 1 ] ],
					$cancelled_dates
				)
			) {
				$adjacent[ $week_id ][] = $week_ids[ $index + 1 ];
			}
		}

		$relevant_week_ids = array();
		foreach ( $target_week_ids as $target_week_id ) {
			if ( ! isset( $week_indexes[ $target_week_id ] ) ) {
				throw new \RuntimeException( 'The selected support week disappeared while rotation history was being built.' );
			}
			$index = (int) $week_indexes[ $target_week_id ];
			$start = max( 0, $index - $history_lookback );
			$end   = min( $last_index, $index + 1 );
			for ( $cursor = $start; $cursor <= $end; ++$cursor ) {
				$relevant_week_ids[ $week_ids[ $cursor ] ] = true;
			}
		}

		$counts = self::read_results(
			$wpdb->prepare(
				'SELECT participant_id,role,COUNT(*) assignment_count
				 FROM %i
				 GROUP BY role,participant_id
				 ORDER BY role,participant_id
				 LIMIT 24001',
				Tables::name( 'support_assignments' )
			),
			'The support-assignment rotation history could not be read safely.'
		);
		if ( count( $counts ) > 24000 ) {
			throw new \RuntimeException( 'The support-assignment rotation history is too large to evaluate safely.' );
		}
		$cancelled_counts = array();
		foreach ( array_chunk( $cancelled_ids, 1000 ) as $cancelled_chunk ) {
			$cancelled_in = implode( ',', array_fill( 0, count( $cancelled_chunk ), '%s' ) );
			$args         = array_merge( array( Tables::name( 'support_assignments' ) ), $cancelled_chunk );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $cancelled_in contains generated %s tokens and all identifiers and values remain prepare arguments.
			$rows = self::read_results(
				$wpdb->prepare(
					"SELECT participant_id,role,COUNT(*) assignment_count
					 FROM %i
					 WHERE meeting_week_id IN ({$cancelled_in})
					 GROUP BY role,participant_id
					 ORDER BY role,participant_id
					 LIMIT 24001",
					...$args
				),
				'Cancelled support-assignment rotation history could not be read safely.'
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( count( $rows ) > 24000 ) {
				throw new \RuntimeException( 'Cancelled support-assignment rotation history is too large to evaluate safely.' );
			}
			foreach ( $rows as $row ) {
				$participant_id   = (string) ( $row['participant_id'] ?? '' );
				$role             = (string) ( $row['role'] ?? '' );
				$assignment_count = max( 0, (int) ( $row['assignment_count'] ?? 0 ) );
				if ( '' === $participant_id || '' === $role || 0 === $assignment_count ) {
					continue;
				}
				$key                      = $participant_id . '|' . $role;
				$cancelled_counts[ $key ] = ( $cancelled_counts[ $key ] ?? 0 ) + $assignment_count;
			}
			if ( count( $cancelled_counts ) > 24000 ) {
				throw new \RuntimeException( 'Cancelled support-assignment rotation history is too large to evaluate safely.' );
			}
		}
		$out = array(
			'total'    => array(),
			'role'     => array(),
			'prior'    => $prior,
			'adjacent' => $adjacent,
			'kinds'    => array(),
		);
		foreach ( $counts as $count ) {
			$role             = (string) ( $count['role'] ?? '' );
			$participant_id   = (string) ( $count['participant_id'] ?? '' );
			$key              = $participant_id . '|' . $role;
			$assignment_count = max(
				0,
				(int) ( $count['assignment_count'] ?? 0 ) - ( $cancelled_counts[ $key ] ?? 0 )
			);
			if ( '' === $participant_id || '' === $role || 0 === $assignment_count ) {
				continue;
			}
			$out['total'][ $participant_id ] = ( $out['total'][ $participant_id ] ?? 0 ) + $assignment_count;
			$out['role'][ $key ]             = $assignment_count;
		}

		if ( array() === $relevant_week_ids ) {
			return $out;
		}
		$recent_ids = array_keys( $relevant_week_ids );
		$recent_in  = implode( ',', array_fill( 0, count( $recent_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $recent_in is generated solely from %s tokens and all values remain prepare arguments.
		$assignments = self::read_results(
			$wpdb->prepare(
				"SELECT participant_id,role,meeting_week_id
				 FROM %i
				 WHERE meeting_week_id IN ({$recent_in})
				 ORDER BY meeting_week_id,id
				 LIMIT 10001",
				Tables::name( 'support_assignments' ),
				...$recent_ids
			),
			'The recent support-assignment rotation history could not be read safely.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( count( $assignments ) > 10000 ) {
			throw new \RuntimeException( 'The recent support-assignment rotation history is too large to evaluate safely.' );
		}
		foreach ( $assignments as $assignment ) {
			$role = (string) ( $assignment['role'] ?? '' );
			$id   = (string) ( $assignment['participant_id'] ?? '' );
			$week = (string) ( $assignment['meeting_week_id'] ?? '' );
			if ( '' === $role || '' === $id || '' === $week ) {
				continue;
			}
			$kind = isset( $role_definitions[ $role ] ) ? (string) $role_definitions[ $role ]['kind'] : '*';

			$out['kinds'][ $week ][ $id ][ $kind ] = true;
		}
		return $out;
	}

	/**
	 * Remove cancelled meetings from rotation while retaining explicit gap state.
	 *
	 * Every Monday-start date across the stored history is projected in bounded
	 * chunks. This lets an explicitly cancelled special week bridge two held
	 * meetings without treating an ordinary missing import as an adjacent meeting.
	 *
	 * @param array<int,array<string,mixed>> $week_rows Chronological meeting weeks.
	 * @return array{weeks:list<array<string,mixed>>,starts:array<string,string>,cancelledDates:array<string,bool>,cancelledWeekIds:list<string>} Operational rotation rows and dates.
	 * @throws \RuntimeException When meeting dates or cancellation state cannot be projected safely.
	 */
	private static function operational_rotation_history( array $week_rows ): array {
		$resolved_by_id = array();
		$first_start    = null;
		$last_start     = null;
		foreach ( $week_rows as $week ) {
			$id    = (string) ( $week['id'] ?? '' );
			$dates = Support_Digests::resolved_dates( $week );
			if ( '' === $id || null === $dates ) {
				continue;
			}
			$resolved_by_id[ $id ] = $dates;
			$start                 = $dates['start'];
			$first_start           = null === $first_start || $start < $first_start ? $start : $first_start;
			$last_start            = null === $last_start || $start > $last_start ? $start : $last_start;
		}

		$projected_dates = array();
		if ( null !== $first_start && null !== $last_start ) {
			$timezone = new \DateTimeZone( 'UTC' );
			$cursor   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $first_start, $timezone );
			$last     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $last_start, $timezone );
			if ( false === $cursor || false === $last ) {
				throw new \RuntimeException( 'Support-rotation meeting dates could not be projected safely.' );
			}
			while ( $cursor <= $last ) {
				$start                     = $cursor->format( 'Y-m-d' );
				$projected_dates[ $start ] = Congregation_Profile::week_dates( $start );
				$cursor                    = $cursor->modify( '+7 days' );
			}
		}

		$cancelled_dates = array();
		foreach ( array_chunk( $projected_dates, 1000, true ) as $chunk ) {
			$cancelled_dates += Support_Digests::cancelling_event_keys( $chunk );
		}

		$weeks         = array();
		$starts        = array();
		$cancelled_ids = array();
		foreach ( $week_rows as $week ) {
			$id    = (string) ( $week['id'] ?? '' );
			$start = $resolved_by_id[ $id ]['start'] ?? null;
			if ( null === $start ) {
				continue;
			}
			if ( isset( $cancelled_dates[ $start ] ) ) {
				$cancelled_ids[] = $id;
				continue;
			}
			$weeks[]       = $week;
			$starts[ $id ] = $start;
		}

		return array(
			'weeks'            => $weeks,
			'starts'           => $starts,
			'cancelledDates'   => $cancelled_dates,
			'cancelledWeekIds' => $cancelled_ids,
		);
	}

	/**
	 * Whether two stored operational meetings are connected through cancellations.
	 *
	 * @param string             $current_start    Current Monday-start date.
	 * @param string             $neighbor_start   Candidate-neighbour Monday-start date.
	 * @param array<string,bool> $cancelled_dates  Cancelled Monday-start date set.
	 */
	private static function rotation_neighbor_connected( string $current_start, string $neighbor_start, array $cancelled_dates ): bool {
		$timezone = new \DateTimeZone( 'UTC' );
		$current  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $current_start, $timezone );
		$neighbor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $neighbor_start, $timezone );
		if ( false === $current || false === $neighbor ) {
			return false;
		}
		$days = (int) $current->diff( $neighbor )->days;
		if ( 0 === $days || 0 !== $days % 7 ) {
			return false;
		}
		$modifier = $neighbor < $current ? '-7 days' : '+7 days';
		$cursor   = $current->modify( $modifier );
		$end_date = $neighbor->format( 'Y-m-d' );
		while ( $cursor->format( 'Y-m-d' ) !== $end_date ) {
			if ( ! isset( $cancelled_dates[ $cursor->format( 'Y-m-d' ) ] ) ) {
				return false;
			}
			$cursor = $cursor->modify( $modifier );
		}
		return true;
	}

	/**
	 * Remove candidates who covered the role family within a prior-week window.
	 *
	 * @param list<array<string,mixed>> $candidates Candidate participant rows.
	 * @param string                    $week_id   Target week ID.
	 * @param string                    $kind      Role family.
	 * @param int                       $lookback  Prior-week limit.
	 * @param array<string,mixed>       $history   Rotation history.
	 * @phpstan-param RotationHistory $history
	 * @return list<array<string,mixed>> Candidates outside the lookback window.
	 */
	private static function without_recent_kind( array $candidates, string $week_id, string $kind, int $lookback, array $history ): array {
		return array_values(
			array_filter(
				$candidates,
				static fn( array $participant ): bool => ! self::did_kind_recently( $week_id, (string) $participant['id'], $kind, $lookback, $history )
			)
		);
	}

	/**
	 * Whether a participant covered a role family in the nearest prior weeks.
	 *
	 * @param string              $week_id        Target week ID.
	 * @param string              $participant_id Participant ID.
	 * @param string              $kind           Role family.
	 * @param int                 $lookback       Prior-week limit.
	 * @param array<string,mixed> $history        Rotation history.
	 * @phpstan-param RotationHistory $history
	 */
	private static function did_kind_recently( string $week_id, string $participant_id, string $kind, int $lookback, array $history ): bool {
		$prior = array_slice( $history['prior'][ $week_id ] ?? array(), 0, max( 0, $lookback ) );
		foreach ( $prior as $prior_week_id ) {
			if (
				isset( $history['kinds'][ $prior_week_id ][ $participant_id ][ $kind ] )
				|| isset( $history['kinds'][ $prior_week_id ][ $participant_id ]['*'] )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a participant covers the same role family in either neighbouring week.
	 *
	 * @param string              $week_id        Target week ID.
	 * @param string              $participant_id Participant ID.
	 * @param string              $kind           Role family.
	 * @param array<string,mixed> $history        Rotation history.
	 * @phpstan-param RotationHistory $history
	 */
	private static function did_kind_adjacent( string $week_id, string $participant_id, string $kind, array $history ): bool {
		foreach ( $history['adjacent'][ $week_id ] ?? array() as $adjacent_week_id ) {
			if (
				isset( $history['kinds'][ $adjacent_week_id ][ $participant_id ][ $kind ] )
				|| isset( $history['kinds'][ $adjacent_week_id ][ $participant_id ]['*'] )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Number of scheduled weeks since the participant last covered a role family.
	 *
	 * @param string              $week_id        Target week ID.
	 * @param string              $participant_id Participant ID.
	 * @param string              $kind           Role family.
	 * @param array<string,mixed> $history        Rotation history.
	 * @phpstan-param RotationHistory $history
	 */
	private static function weeks_since_kind( string $week_id, string $participant_id, string $kind, array $history ): int {
		$prior = array_slice( $history['prior'][ $week_id ] ?? array(), 0, self::RECENCY_LOOKBACK );
		foreach ( $prior as $index => $prior_week_id ) {
			if (
				isset( $history['kinds'][ $prior_week_id ][ $participant_id ][ $kind ] )
				|| isset( $history['kinds'][ $prior_week_id ][ $participant_id ]['*'] )
			) {
				return $index + 1;
			}
		}
		return self::RECENCY_LOOKBACK + 1;
	}

	/**
	 * Compare two candidates using the local tool's support-rotation score.
	 *
	 * @param array<string,mixed> $a       First participant.
	 * @param array<string,mixed> $b       Second participant.
	 * @param string              $week_id Target week ID.
	 * @param string              $role    Exact support role.
	 * @param string              $kind    Role family.
	 * @param array<string,mixed> $history Rotation history.
	 * @phpstan-param RotationHistory $history
	 */
	private static function compare_rotation_candidates( array $a, array $b, string $week_id, string $role, string $kind, array $history ): int {
		$a_id     = (string) $a['id'];
		$b_id     = (string) $b['id'];
		$a_recent = self::weeks_since_kind( $week_id, $a_id, $kind, $history );
		$b_recent = self::weeks_since_kind( $week_id, $b_id, $kind, $history );
		if ( $a_recent !== $b_recent ) {
			return $b_recent <=> $a_recent;
		}
		$a_mult  = 100 / max( 1, min( 100, (int) ( $a['recommendation_percentage'] ?? 100 ) ) );
		$b_mult  = 100 / max( 1, min( 100, (int) ( $b['recommendation_percentage'] ?? 100 ) ) );
		$a_total = ( $history['total'][ $a_id ] ?? 0 ) * $a_mult;
		$b_total = ( $history['total'][ $b_id ] ?? 0 ) * $b_mult;
		if ( $a_total !== $b_total ) {
			return $a_total <=> $b_total;
		}
		$a_role = ( $history['role'][ $a_id . '|' . $role ] ?? 0 ) * $a_mult;
		$b_role = ( $history['role'][ $b_id . '|' . $role ] ?? 0 ) * $b_mult;
		if ( $a_role !== $b_role ) {
			return $a_role <=> $b_role;
		}
		return self::rotation_hash( $a_id . $week_id ) <=> self::rotation_hash( $b_id . $week_id );
	}

	/**
	 * Reproduce the local tool's unsigned 32-bit FNV-1a tiebreak.
	 *
	 * @param string $value Participant and week identifier seed.
	 */
	private static function rotation_hash( string $value ): int {
		$hash = 2166136261;
		for ( $index = 0, $length = strlen( $value ); $index < $length; ++$index ) {
			$hash ^= ord( $value[ $index ] );
			$hash  = ( $hash * 16777619 ) & 0xffffffff;
		}
		return $hash;
	}

	/**
	 * Require an active authorized group scope for congregation-wide support work.
	 *
	 * @return list<int> Authorized group IDs.
	 * @throws Domain_Error When no active authorized group scope is available.
	 */
	private static function require_support_groups(): array {
		$groups = Security::current_user_groups();
		if ( array() === $groups ) {
			throw new Domain_Error( 'No active group scope is assigned.', 403, 'group_forbidden' );
		}
		$groups = array_values( array_unique( array_map( 'intval', $groups ) ) );
		sort( $groups, SORT_NUMERIC );
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::MANAGE_SUPPORT_ROSTER );
		}
		return $groups;
	}

	/**
	 * Parse a support-roster revision month.
	 *
	 * @param array<string,mixed> $input Request values.
	 * @return array{month:int,year:int}
	 */
	private static function revision_period_input( array $input ): array {
		return array(
			'month' => Input::integer( $input['month'] ?? 0, 1, 12, 'month' ),
			'year'  => Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' ),
		);
	}

	/**
	 * Read one mandatory SHA-256 state token.
	 *
	 * @param array<string,mixed> $input Request values.
	 * @throws Domain_Error When the token is absent or malformed.
	 */
	private static function expected_state_token( array $input ): string {
		$token = is_string( $input['expectedToken'] ?? null ) ? strtolower( trim( (string) $input['expectedToken'] ) ) : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new Domain_Error( 'A valid expectedToken is required.' );
		}
		return $token;
	}

	/**
	 * Reject a destructive request loaded against an older roster state.
	 *
	 * @param array<string,mixed> $state          Locked month state.
	 * @param string              $expected_token Client-observed token.
	 * @throws Domain_Error When the month no longer matches the observed token.
	 */
	private static function assert_expected_month_state( array $state, string $expected_token ): void {
		if ( ! hash_equals( (string) $state['stateToken'], $expected_token ) ) {
			throw new Domain_Error(
				'The support roster changed in another window. Reload it before trying again.',
				409,
				'stale_support_month'
			);
		}
	}

	/**
	 * Reject support writes to an archived roster month.
	 *
	 * @param int $month Roster month.
	 * @param int $year  Roster year.
	 * @throws Domain_Error When the month is archived.
	 */
	private static function assert_active_support_month( int $month, int $year ): void {
		$key = sprintf( '%04d-%02d', $year, $month );
		if ( in_array( $key, self::archived_support_months(), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message constant; Domain_Error is serialized as JSON, not rendered as HTML.
			throw new Domain_Error( self::ARCHIVED_MONTH_MESSAGE, 409, 'support_month_archived' );
		}
	}

	/**
	 * What a device may do to each of these weeks' support teams, worked out as set() checks a
	 * change: the support roster's own month archive and support authority, not the meeting
	 * programme's. Nobody new can be assigned in a cancelled week, but a kept assignment can still
	 * be cleared, as on the Support Roster page. Whether one role can still take a new name (a
	 * disabled or removed role can't) is for each row to say.
	 *
	 * The archive is read only for a device that may change support, so nobody else's schedule
	 * depends on that setting.
	 *
	 * @param list<array<string,mixed>>         $weeks      Stored meeting-week rows.
	 * @param array<string,array<string,mixed>> $calendars  Operational calendar state by week ID.
	 * @param bool                              $can_manage Whether the device may change support assignments.
	 * @return array<string,array{canEdit:bool,canClear:bool,actionReasonCode:?string,actionReason:?string}> By week ID.
	 */
	public static function mobile_week_policies( array $weeks, array $calendars, bool $can_manage ): array {
		$archived = $can_manage && array() !== $weeks ? array_fill_keys( self::archived_support_months(), true ) : array();
		$policies = array();
		foreach ( $weeks as $week ) {
			$week_id     = (string) $week['id'];
			$period      = Schedule_Period::for_week( $week );
			$cancelled   = true === ( $calendars[ $week_id ]['cancelled'] ?? false );
			$reason_code = null;
			$reason      = null;
			if ( ! $can_manage ) {
				$reason_code = 'device_read_only';
				$reason      = 'This connected device has view-only access to support assignments.';
			} elseif ( null === $period ) {
				$reason_code = 'week_date_unresolved';
				$reason      = 'This meeting week cannot be changed until its date is resolved.';
			} elseif ( isset( $archived[ (string) $period['key'] ] ) ) {
				$reason_code = 'support_month_archived';
				$reason      = self::ARCHIVED_MONTH_MESSAGE;
			} elseif ( $cancelled ) {
				$reason_code = 'support_week_cancelled';
				$reason      = 'This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned.';
			}
			$can_clear            = null === $reason_code || 'support_week_cancelled' === $reason_code;
			$policies[ $week_id ] = array(
				'canEdit'          => null === $reason_code,
				'canClear'         => $can_clear,
				'actionReasonCode' => $reason_code,
				'actionReason'     => $reason,
			);
		}
		return $policies;
	}

	/**
	 * Read a complete bounded support-roster month and authenticate its state.
	 *
	 * @param int      $month                 Roster month.
	 * @param int      $year                  Roster year.
	 * @param bool     $for_update            Whether rows are locked.
	 * @param string[] $extra_participant_ids Saved participants to preload for restore.
	 * @param int[]    $authorized_groups     Authorized congregation groups.
	 * @return array<string,mixed> Complete state with hashes and participant rows.
	 * @throws Domain_Error When complete state falls outside the authorized scope.
	 * @throws \RuntimeException When the complete bounded state cannot be read.
	 */
	private static function month_state(
		int $month,
		int $year,
		bool $for_update,
		array $extra_participant_ids = array(),
		array $authorized_groups = array()
	): array {
		global $wpdb;
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );
		if ( array() === $authorized_groups ) {
			$authorized_groups = self::require_support_groups();
		}
		$authorized_group_set = array_fill_keys( array_map( 'intval', $authorized_groups ), true );
		$weeks                = Schedule::period_week_rows( $month, $year, $for_update );
		$week_ids             = array_map( static fn( array $week ): string => (string) $week['id'], $weeks );
		$assignments          = array();
		if ( array() !== $week_ids ) {
			$in    = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
			$args  = array_merge( array( Tables::name( 'support_assignments' ) ), $week_ids );
			$query = $for_update
				? "SELECT * FROM %i WHERE meeting_week_id IN ($in) ORDER BY meeting_week_id,BINARY role,BINARY id LIMIT 3001 FOR UPDATE"
				: "SELECT * FROM %i WHERE meeting_week_id IN ($in) ORDER BY meeting_week_id,BINARY role,BINARY id LIMIT 3001";
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared -- Fixed query variants and a generated placeholder list retain prepared values.
			$assignments = self::read_results(
				$wpdb->prepare( $query, ...$args ),
				'Support roster month assignments could not be read safely.'
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared
			if ( count( $assignments ) > self::REVISION_ROW_LIMIT ) {
				throw new \RuntimeException( 'The support roster month is too large to version safely.' );
			}
		}

		$live_participant_ids  = array_map( static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ), $assignments );
		$extra_participant_ids = array_map( static fn( mixed $id ): string => Input::id( $id, 'participantId' ), $extra_participant_ids );
		$participant_ids       = array_values( array_unique( array_merge( $live_participant_ids, $extra_participant_ids ) ) );
		sort( $participant_ids, SORT_STRING );
		$participants = self::participant_rows_for_ids( $participant_ids, $for_update );
		foreach ( $live_participant_ids as $participant_id ) {
			if ( ! isset( $participants[ $participant_id ] ) ) {
				throw new \RuntimeException( 'A support roster assignment references a missing participant.' );
			}
		}
		foreach ( $assignments as $assignment ) {
			if ( ! isset( $authorized_group_set[ self::stored_assignment_group_id( $assignment ) ] ) ) {
				throw new Domain_Error(
					'The support roster contains an assignment outside the active authorized group scope.',
					403,
					'group_forbidden'
				);
			}
		}

		$dates_by_week = array();
		foreach ( $weeks as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null === $dates ) {
				throw new \RuntimeException( 'A support roster meeting-week date could not be resolved safely.' );
			}
			$dates_by_week[ (string) $week['id'] ] = $dates;
		}
		$calendars = Support_Digests::operational_week_states( $dates_by_week );
		$hashes    = self::month_state_hashes( $weeks, $calendars, $assignments );
		return array(
			'month'         => $month,
			'year'          => $year,
			'weeks'         => $weeks,
			'calendars'     => $calendars,
			'assignments'   => $assignments,
			'participants'  => $participants,
			'structureHash' => $hashes['structureHash'],
			'stateToken'    => $hashes['stateToken'],
		);
	}

	/**
	 * Load bounded participant rows by exact IDs.
	 *
	 * Missing rows are omitted so revision validation can return a safe conflict
	 * instead of exposing which historical participant disappeared.
	 *
	 * @param string[] $participant_ids Participant identifiers.
	 * @param bool     $for_update       Whether to lock returned rows.
	 * @return array<string,array<string,mixed>> Participant rows keyed by ID.
	 * @throws \RuntimeException When the bounded participant set cannot be read.
	 */
	private static function participant_rows_for_ids( array $participant_ids, bool $for_update ): array {
		global $wpdb;
		$participant_ids = array_values( array_unique( array_map( 'strval', $participant_ids ) ) );
		sort( $participant_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The support revision participant set is too large to read safely.' );
		}
		$in    = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args  = array_merge( array( Tables::name( 'participants' ) ), $participant_ids );
		$query = $for_update
			? "SELECT * FROM %i WHERE id IN ($in) ORDER BY BINARY id LIMIT 3001 FOR UPDATE"
			: "SELECT * FROM %i WHERE id IN ($in) ORDER BY BINARY id LIMIT 3001";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared -- Fixed query variants and generated ID placeholders retain prepared values.
		$rows = self::read_results(
			$wpdb->prepare( $query, ...$args ),
			'Support revision participants could not be read safely.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The support revision participant set is too large to read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Produce the logical month structure hash and assignment state token.
	 *
	 * @param array<int,array<string,mixed>>    $weeks       Month weeks.
	 * @param array<string,array<string,mixed>> $calendars   Operational week states.
	 * @param array<int,array<string,mixed>>    $assignments Support assignments.
	 * @return array{structureHash:string,stateToken:string}
	 */
	private static function month_state_hashes( array $weeks, array $calendars, array $assignments ): array {
		usort( $weeks, static fn( array $a, array $b ): int => strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) ) );
		$role_structure = array();
		foreach ( Support_Roles::enabled() as $role => $definition ) {
			$genders = array_values( array_map( 'strval', (array) ( $definition['genders'] ?? array() ) ) );
			sort( $genders, SORT_STRING );
			$role_structure[] = array(
				'id'            => (string) $role,
				'approvalField' => (string) ( $definition['approvalField'] ?? '' ),
				'genders'       => $genders,
				'meetingScope'  => (string) ( $definition['meetingScope'] ?? '' ),
			);
		}
		usort( $role_structure, static fn( array $a, array $b ): int => strcmp( $a['id'], $b['id'] ) );

		$structure      = array(
			'weeks' => array_map(
				static function ( array $week ) use ( $calendars ): array {
					$week_id  = (string) ( $week['id'] ?? '' );
					$calendar = $calendars[ $week_id ] ?? array();
					$state    = array(
						'id'                => $week_id,
						'week_date'         => (string) ( $week['week_date'] ?? '' ),
						'month'             => (int) ( $week['month'] ?? 0 ),
						'year'              => (int) ( $week['year'] ?? 0 ),
						'nominal_meeting'   => $calendar['nominalMeeting'] ?? null,
						'effective_meeting' => $calendar['effectiveMeeting'] ?? null,
						'weekend'           => $calendar['weekend'] ?? null,
						'cancelled'         => true === ( $calendar['cancelled'] ?? false ),
						'rescheduled'       => true === ( $calendar['rescheduled'] ?? false ),
						'circuit_visit'     => true === ( $calendar['circuitVisit'] ?? false ),
					);
					// Named only when it is the one meeting cancelled (a cancelled midweek
					// meeting shows as no effective date), so every other week keeps the
					// hash its saved versions were made with.
					if ( true === ( $calendar['weekendCancelled'] ?? false ) && true !== ( $calendar['cancelled'] ?? false ) ) {
						$state['weekend_cancelled'] = true;
					}
					return $state;
				},
				$weeks
			),
			'roles' => $role_structure,
		);
		$structure_hash = self::canonical_hash( $structure );
		return array(
			'structureHash' => $structure_hash,
			'stateToken'    => self::assignment_state_token( $structure_hash, $assignments, true ),
		);
	}

	/**
	 * Hash one complete support-assignment set against a month structure.
	 *
	 * Assignment IDs are deliberately excluded because a restore uses fresh UUIDs.
	 *
	 * @param string                         $structure_hash Month structure digest.
	 * @param array<int,array<string,mixed>> $assignments   Live-shaped assignments.
	 * @param bool                           $include_group_ownership Include format-2 historical ownership.
	 */
	private static function assignment_state_token( string $structure_hash, array $assignments, bool $include_group_ownership = true ): string {
		usort(
			$assignments,
			static function ( array $a, array $b ): int {
				$left  = implode( "\0", array( $a['meeting_week_id'] ?? '', $a['role'] ?? '', $a['participant_id'] ?? '' ) );
				$right = implode( "\0", array( $b['meeting_week_id'] ?? '', $b['role'] ?? '', $b['participant_id'] ?? '' ) );
				return strcmp( $left, $right );
			}
		);
		$slots = array_map(
			static function ( array $row ) use ( $include_group_ownership ): array {
				$slot = array(
					'meeting_week_id'   => (string) ( $row['meeting_week_id'] ?? '' ),
					'role'              => (string) ( $row['role'] ?? '' ),
					'participant_id'    => (string) ( $row['participant_id'] ?? '' ),
					'assignment_source' => self::assignment_source( $row ),
					'created_by'        => null === ( $row['created_by'] ?? null ) ? null : (int) $row['created_by'],
					'created_at'        => (string) ( $row['created_at'] ?? '' ),
					'updated_at'        => null === ( $row['updated_at'] ?? null ) ? null : (string) $row['updated_at'],
				);
				if ( $include_group_ownership ) {
					$slot['group_id'] = self::stored_assignment_group_id( $row );
				}
				return $slot;
			},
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
	 * @throws \RuntimeException When the canonical state cannot be encoded.
	 */
	private static function canonical_hash( array $value ): string {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new \RuntimeException( 'Support roster state could not be encoded safely.' );
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Save one complete server-owned month checkpoint.
	 *
	 * @param array<string,mixed> $state                     Locked month state.
	 * @param string              $action                    Checkpoint reason.
	 * @param string|null         $restored_from_revision_id Revision being restored.
	 */
	private static function create_month_revision( array $state, string $action, ?string $restored_from_revision_id = null ): string {
		global $wpdb;
		$action      = Input::enum( $action, self::REVISION_ACTIONS, 'support revision action' );
		$revision_id = Input::uuid();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'support_revisions' ),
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
			'The support roster revision could not be saved.'
		);
		foreach ( $state['assignments'] as $assignment ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'support_revision_assignments' ),
					array(
						'id'                    => Input::uuid(),
						'revision_id'           => $revision_id,
						'assignment_id'         => (string) $assignment['id'],
						'meeting_week_id'       => (string) $assignment['meeting_week_id'],
						'role'                  => (string) $assignment['role'],
						'participant_id'        => (string) $assignment['participant_id'],
						'group_id'              => self::stored_assignment_group_id( $assignment ),
						'assignment_source'     => self::assignment_source( $assignment ),
						'is_draft'              => empty( $assignment['is_draft'] ) ? 0 : 1,
						'assignment_created_by' => $assignment['created_by'] ?? null,
						'assignment_created_at' => (string) $assignment['created_at'],
						'assignment_updated_at' => $assignment['updated_at'] ?? null,
					)
				),
				'The support roster revision details could not be saved.'
			);
		}
		return $revision_id;
	}

	/**
	 * Read one support revision header.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock the row.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the revision does not exist.
	 * @throws \RuntimeException When the revision cannot be read safely.
	 */
	private static function revision_row( string $revision_id, bool $for_update ): array {
		global $wpdb;
		$query = $for_update
			? 'SELECT * FROM %i WHERE id = %s FOR UPDATE'
			: 'SELECT * FROM %i WHERE id = %s';
		Db::clear_error();
		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'support_revisions' ), $revision_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The selected support-roster revision could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Support roster revision not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Read one complete bounded revision detail set.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock returned rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the complete bounded detail set cannot be read.
	 */
	private static function revision_assignment_rows( string $revision_id, bool $for_update ): array {
		global $wpdb;
		$query = $for_update
			? 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001 FOR UPDATE'
			: 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001';
		$rows  = self::read_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'support_revision_assignments' ), $revision_id ),
			'The selected support-roster revision details could not be read safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'The selected support-roster revision is too large to restore safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Convert a stored revision detail row to the live shape used by state hashes.
	 *
	 * @param array<string,mixed> $row Revision detail.
	 * @return array<string,mixed>
	 */
	private static function revision_assignment_state_row( array $row ): array {
		return array(
			'meeting_week_id'   => $row['meeting_week_id'] ?? '',
			'role'              => $row['role'] ?? '',
			'participant_id'    => $row['participant_id'] ?? '',
			'group_id'          => $row['group_id'] ?? null,
			'assignment_source' => $row['assignment_source'] ?? 'manual',
			'created_by'        => $row['assignment_created_by'] ?? null,
			'created_at'        => $row['assignment_created_at'] ?? '',
			'updated_at'        => $row['assignment_updated_at'] ?? null,
		);
	}

	/**
	 * Verify a revision header authenticates its complete detail set.
	 *
	 * @param array<string,mixed>       $revision   Revision header.
	 * @param list<array<string,mixed>> $assignments Revision detail rows.
	 * @param array<string,mixed>       $state      Current month structure.
	 * @throws \RuntimeException When the saved state is incomplete or unauthenticated.
	 */
	private static function assert_revision_integrity( array $revision, array $assignments, array $state ): void {
		$format = (int) ( $revision['format_version'] ?? 0 );
		if ( $format < 1 || $format > self::REVISION_FORMAT_VERSION ) {
			throw new \RuntimeException( 'The selected support-roster revision format is unsupported.' );
		}
		if ( count( $assignments ) !== (int) ( $revision['assignment_count'] ?? -1 ) ) {
			throw new \RuntimeException( 'The selected support-roster revision is incomplete.' );
		}
		if ( ! hash_equals( (string) $revision['structure_hash'], (string) $state['structureHash'] ) ) {
			throw new \RuntimeException( 'The selected support-roster revision structure failed its integrity check.' );
		}
		$saved_rows = array_map( array( self::class, 'revision_assignment_state_row' ), $assignments );
		$token      = self::assignment_state_token(
			(string) $revision['structure_hash'],
			$saved_rows,
			self::revision_uses_group_ownership( $revision )
		);
		if ( ! hash_equals( (string) $revision['state_token'], $token ) ) {
			throw new \RuntimeException( 'The selected support-roster revision failed its integrity check.' );
		}
	}

	/**
	 * Whether a saved support revision authenticates historical group ownership.
	 *
	 * @param array<string,mixed> $revision Saved revision header.
	 * @throws \RuntimeException When the stored revision format is unsupported.
	 */
	private static function revision_uses_group_ownership( array $revision ): bool {
		$format = $revision['format_version'] ?? 1;
		if ( ! is_int( $format ) && ! ( is_string( $format ) && ctype_digit( $format ) ) ) {
			throw new \RuntimeException( 'The selected support-roster revision format is invalid.' );
		}
		$format = (int) $format;
		if ( $format < 1 || $format > self::REVISION_FORMAT_VERSION ) {
			throw new \RuntimeException( 'The selected support-roster revision format is unsupported.' );
		}
		return $format >= 2;
	}

	/**
	 * Validate a saved roster against current roles, participants, and duties.
	 *
	 * Rotation cooldown is intentionally not applied: manual support assignment
	 * also treats cooldown as Auto-fill fairness rather than assignment validity.
	 *
	 * @param list<array<string,mixed>> $assignments Saved revision rows.
	 * @param array<string,mixed>       $state       Current locked month state.
	 * @param int[]                     $groups      Authorized groups.
	 * @throws Domain_Error When a saved assignment no longer meets current rules.
	 * @throws \RuntimeException When a saved assignment is no longer safe to restore.
	 */
	private static function validate_revision_assignments( array $assignments, array $state, array $groups ): void {
		$weeks = array();
		foreach ( $state['weeks'] as $week ) {
			$weeks[ (string) $week['id'] ] = $week;
		}
		$authorized_groups = array_fill_keys( array_map( 'intval', $groups ), true );
		$used_slots        = array();
		$used_people       = array();
		$meeting_contexts  = array();
		$public_duties     = array();
		foreach ( $assignments as $assignment ) {
			$week_id        = Input::id( $assignment['meeting_week_id'] ?? '', 'meetingWeekId' );
			$role           = Support_Roles::stored_id( $assignment['role'] ?? '' );
			$participant_id = Input::id( $assignment['participant_id'] ?? '', 'participantId' );
			if ( ! isset( $authorized_groups[ self::stored_assignment_group_id( $assignment ) ] ) ) {
				throw new Domain_Error( 'A saved support assignment belongs to a group you cannot manage.', 409, 'support_revision_group_unavailable' );
			}
			self::assignment_source( $assignment );
			$week = $weeks[ $week_id ] ?? null;
			if ( ! is_array( $week ) || ! Support_Roles::is_enabled( $role ) ) {
				throw new Domain_Error(
					'A saved support assignment no longer matches this month’s weeks or enabled roles.',
					409,
					'support_revision_structure_changed'
				);
			}
			$slot_key = $week_id . "\0" . $role;
			if ( isset( $used_slots[ $slot_key ] ) || isset( $used_people[ $week_id ][ $participant_id ] ) ) {
				throw new Domain_Error( 'A saved support-roster version contains conflicting weekly duties.', 409, 'support_revision_conflict' );
			}
			$used_slots[ $slot_key ]                    = true;
			$used_people[ $week_id ][ $participant_id ] = true;

			$participant_row = $state['participants'][ $participant_id ] ?? null;
			if ( ! is_array( $participant_row ) || ! isset( $authorized_groups[ (int) ( $participant_row['group_id'] ?? 0 ) ] ) ) {
				throw new Domain_Error(
					'A person in this version no longer belongs to an active authorized group.',
					409,
					'support_revision_participant_unavailable'
				);
			}
			$participant = Participants::rules_row( $participant_row );
			if (
				empty( $participant['active'] )
				|| ! self::eligible( $participant, $role, $week, $state['calendars'][ $week_id ] ?? null )
			) {
				throw new Domain_Error(
					'A person in this version no longer meets the current eligibility or availability rules.',
					409,
					'support_revision_participant_unavailable'
				);
			}
			if ( ! isset( $meeting_contexts[ $week_id ] ) ) {
				$meeting_contexts[ $week_id ] = self::meeting_assignment_context(
					$week_id,
					(bool) ( $state['calendars'][ $week_id ]['circuitVisit'] ?? false )
				);
			}
			if ( ! isset( $public_duties[ $week_id ] ) ) {
				$public_duties[ $week_id ] = self::public_talk_participants( $week );
			}
			$held_scope = self::held_duty_scope( $role, $state['calendars'][ $week_id ] ?? array() );
			if (
				( 'weekend' !== $held_scope && isset( $meeting_contexts[ $week_id ]['chairmen'][ $participant_id ] ) )
				|| ( 'midweek' !== $held_scope && isset( $public_duties[ $week_id ][ $participant_id ] ) )
			) {
				throw new Domain_Error(
					'A person in this version now has another assignment on the required meeting date.',
					409,
					'support_revision_participant_unavailable'
				);
			}
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $assignment['assignment_created_at'] ?? '' ) ) ) {
				throw new \RuntimeException( 'A saved support assignment timestamp is invalid.' );
			}
			if (
				null !== ( $assignment['assignment_updated_at'] ?? null )
				&& 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $assignment['assignment_updated_at'] )
			) {
				throw new \RuntimeException( 'A saved support assignment update timestamp is invalid.' );
			}
		}
	}

	/**
	 * Delete support assignments for exact weeks, optionally by source.
	 *
	 * @param string[]    $week_ids Meeting-week identifiers.
	 * @param string|null $source  Optional assignment source.
	 */
	private static function delete_assignments_for_weeks( array $week_ids, ?string $source = null ): int {
		global $wpdb;
		$week_ids = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id, 'weekId' ), $week_ids ) ) );
		sort( $week_ids, SORT_STRING );
		if ( array() === $week_ids ) {
			return 0;
		}
		$in   = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'support_assignments' ) ), $week_ids );
		if ( null === $source ) {
			$query = "DELETE FROM %i WHERE meeting_week_id IN ($in)";
		} else {
			$source = Input::enum( $source, self::ASSIGNMENT_SOURCES, 'assignment source' );
			$query  = "DELETE FROM %i WHERE meeting_week_id IN ($in) AND assignment_source = %s";
			$args[] = $source;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared -- Query is built from fixed clauses and generated placeholders.
		return Db::assert_write(
			$wpdb->query( $wpdb->prepare( $query, ...$args ) ),
			'Support roster assignments could not be removed.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Delete one revision header and every detail row.
	 *
	 * @param string $revision_id Revision identifier.
	 * @throws \RuntimeException When revision ownership cannot be verified safely.
	 */
	private static function delete_revision( string $revision_id ): void {
		global $wpdb;
		$revision_id = Input::id( $revision_id, 'revisionId' );
		$groups      = self::read_col(
			$wpdb->prepare(
				'SELECT DISTINCT group_id FROM %i WHERE revision_id = %s ORDER BY group_id LIMIT %d',
				Tables::name( 'support_revision_assignments' ),
				$revision_id,
				self::REVISION_ROW_LIMIT + 1
			),
			'Support revision ownership could not be verified before deletion.'
		);
		if ( count( $groups ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'Support revision ownership exceeds its safe bound.' );
		}
		$owners = array();
		foreach ( $groups as $value ) {
			$group_id = filter_var( $value, FILTER_VALIDATE_INT );
			if ( ! is_int( $group_id ) || $group_id <= 0 ) {
				throw new \RuntimeException( 'A saved support assignment has invalid group ownership.' );
			}
			$owners[ $group_id ] = true;
		}
		$group_ids = array_map( 'intval', array_keys( $owners ) );
		sort( $group_ids, SORT_NUMERIC );
		foreach ( $group_ids as $group_id ) {
			Security::require_group( $group_id, Capabilities::MANAGE_SUPPORT_ROSTER );
		}
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'support_revisions' ),
				array( 'restored_from_revision_id' => null ),
				array( 'restored_from_revision_id' => $revision_id ),
				array( '%s' ),
				array( '%s' )
			),
			'Support revision lineage could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete( Tables::name( 'support_revision_assignments' ), array( 'revision_id' => $revision_id ), array( '%s' ) ),
			'Support revision details could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete( Tables::name( 'support_revisions' ), array( 'id' => $revision_id ), array( '%s' ) ),
			'Support revision metadata could not be pruned.'
		);
	}

	/**
	 * Retain at most the latest 30 revisions for one roster month.
	 *
	 * @param int      $month        Roster month.
	 * @param int      $year         Roster year.
	 * @param string[] $preserve_ids Revisions that must survive this prune.
	 * @throws \RuntimeException When bounded revision retention cannot be completed.
	 */
	private static function prune_month_revisions( int $month, int $year, array $preserve_ids ): void {
		global $wpdb;
		$rows = self::read_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE month = %d AND year = %d
				 ORDER BY created_at DESC,BINARY id DESC LIMIT 3001 FOR UPDATE',
				Tables::name( 'support_revisions' ),
				$month,
				$year
			),
			'Support roster revision retention could not be evaluated safely.'
		);
		if ( count( $rows ) > self::REVISION_ROW_LIMIT ) {
			throw new \RuntimeException( 'Support roster revision history is too large to prune safely.' );
		}
		$available = array_fill_keys(
			array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
			true
		);
		$keep      = array();
		foreach ( $preserve_ids as $revision_id ) {
			if ( null !== $revision_id && isset( $available[ $revision_id ] ) ) {
				$keep[ $revision_id ] = true;
			}
		}
		foreach ( $rows as $row ) {
			if ( count( $keep ) >= self::MONTH_REVISION_LIMIT ) {
				break;
			}
			$keep[ (string) $row['id'] ] = true;
		}
		foreach ( $rows as $row ) {
			$revision_id = (string) $row['id'];
			if ( ! isset( $keep[ $revision_id ] ) ) {
				self::delete_revision( $revision_id );
			}
		}
	}

	/**
	 * Shape one privacy-minimized revision header for REST.
	 *
	 * @param array<string,mixed> $row                    Revision row.
	 * @param string              $current_structure_hash Current month structure.
	 * @return array<string,mixed>
	 */
	private static function shape_revision( array $row, string $current_structure_hash ): array {
		return array(
			'id'                     => (string) $row['id'],
			'action'                 => (string) $row['action'],
			'assignmentCount'        => (int) $row['assignment_count'],
			'autoFillCount'          => max( 0, (int) ( $row['auto_fill_count'] ?? 0 ) ),
			'actorName'              => User_Display_Names::revision_actor_name( $row ),
			'createdAt'              => (string) $row['created_at'],
			'restorable'             => hash_equals( (string) ( $row['structure_hash'] ?? '' ), $current_structure_hash ),
			'restoredFromRevisionId' => null === ( $row['restored_from_revision_id'] ?? null ) ? null : (string) $row['restored_from_revision_id'],
		);
	}

	/**
	 * Return the current actor for persisted assignment/revision attribution.
	 */
	private static function current_actor_id(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}

	/**
	 * Normalize the provenance marker on a live or saved assignment.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 * @throws \RuntimeException When the marker is invalid.
	 */
	private static function assignment_source( array $row ): string {
		$source = $row['assignment_source'] ?? 'manual';
		if ( ! is_string( $source ) || ! in_array( $source, self::ASSIGNMENT_SOURCES, true ) ) {
			throw new \RuntimeException( 'A support assignment source marker is invalid.' );
		}
		return $source;
	}

	/**
	 * Count exact current rows created by Auto-fill.
	 *
	 * @param array<int,array<string,mixed>> $assignments Support assignments.
	 */
	private static function auto_fill_count( array $assignments ): int {
		return count(
			array_filter(
				$assignments,
				static fn( array $row ): bool => 'auto_fill' === self::assignment_source( $row )
			)
		);
	}

	/**
	 * Find one week in an authenticated month state.
	 *
	 * @param array<string,mixed> $state   Month state.
	 * @param string              $week_id Week ID.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the week is not owned by the state.
	 */
	private static function state_week( array $state, string $week_id ): array {
		foreach ( $state['weeks'] as $week ) {
			if ( (string) ( $week['id'] ?? '' ) === $week_id ) {
				return $week;
			}
		}
		throw new Domain_Error( 'Week not found in this support-roster month.', 404, 'not_found' );
	}

	/**
	 * Find one assignment slot in a complete state.
	 *
	 * @param array<int,array<string,mixed>> $assignments Assignment rows.
	 * @param string                         $week_id    Meeting-week identifier.
	 * @param string                         $role       Support role identifier.
	 * @return array<string,mixed>|null
	 */
	private static function state_assignment( array $assignments, string $week_id, string $role ): ?array {
		foreach ( $assignments as $assignment ) {
			if (
				(string) ( $assignment['meeting_week_id'] ?? '' ) === $week_id
				&& (string) ( $assignment['role'] ?? '' ) === $role
			) {
				return $assignment;
			}
		}
		return null;
	}

	/**
	 * Acquire the common lock used by legacy eligibility callers.
	 *
	 * Single-slot writes now lock the complete revision month, but retaining
	 * this narrow helper keeps fail-closed eligibility probes available.
	 *
	 * @param string $id Meeting-week identifier.
	 * @return array<string,mixed> Locked meeting-week row.
	 * @throws Domain_Error When the week does not exist.
	 */
	private static function locked_week_row( string $id ): array {
		global $wpdb;
		$id  = Input::id( $id, 'meetingWeekId' );
		$row = self::read_row_or_null(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'meeting_weeks' ),
				$id
			),
			'The meeting-week eligibility row could not be locked safely.'
		);
		if ( ! $row ) {
			throw new Domain_Error( 'Week not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Load and normalize one participant rules row.
	 *
	 * @param string $id         Participant identifier.
	 * @param bool   $for_update Whether to lock the row.
	 * @return array<string,mixed> Participant rules row.
	 * @throws Domain_Error When the participant does not exist.
	 */
	private static function participant_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id, 'participantId' );
		$query = $for_update
			? 'SELECT * FROM %i WHERE id = %s FOR UPDATE'
			: 'SELECT * FROM %i WHERE id = %s';
		$row   = self::read_row_or_null(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'participants' ), $id ),
			'The participant eligibility row could not be read safely.'
		);
		if ( ! $row ) {
			throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
		}
		return Participants::rules_row( $row );
	}

	/**
	 * Execute a row-set read that must distinguish an empty result from failure.
	 *
	 * @param string $query   Prepared SQL query.
	 * @param string $message Internal failure message.
	 * @return array<int,array<string,mixed>> Database rows.
	 * @throws \RuntimeException When the database read fails.
	 */
	private static function read_results( string $query, string $message ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers supply a prepared query built only from fixed internal SQL.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
			throw new \RuntimeException( $message );
		}
		return $rows;
	}

	/**
	 * Execute a column read that must distinguish an empty result from failure.
	 *
	 * @param string $query   Prepared SQL query.
	 * @param string $message Internal failure message.
	 * @return list<mixed> Column values.
	 * @throws \RuntimeException When the database read fails.
	 */
	private static function read_col( string $query, string $message ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers supply a prepared query built only from fixed internal SQL.
		$values = $wpdb->get_col( $query );
		if ( Db::has_error() || ! is_array( $values ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
			throw new \RuntimeException( $message );
		}
		return array_values( $values );
	}

	/**
	 * Execute a scalar read for which null is a valid "not found" result.
	 *
	 * @param string $query   Prepared SQL query.
	 * @param string $message Internal failure message.
	 * @throws \RuntimeException When the database read fails.
	 */
	private static function read_var( string $query, string $message ): mixed {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers supply a prepared query built only from fixed internal SQL.
		$value = $wpdb->get_var( $query );
		if ( Db::has_error() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
			throw new \RuntimeException( $message );
		}
		return $value;
	}

	/**
	 * Execute a row read for which null is a valid "not found" result.
	 *
	 * @param string $query   Prepared SQL query.
	 * @param string $message Internal failure message.
	 * @return array<string,mixed>|null Database row.
	 * @throws \RuntimeException When the database read fails.
	 */
	private static function read_row_or_null( string $query, string $message ): ?array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers supply a prepared query built only from fixed internal SQL.
		$row = $wpdb->get_row( $query, ARRAY_A );
		if ( Db::has_error() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
			throw new \RuntimeException( $message );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Serialize support mutations with access provisioning and revalidate the
	 * caller's capability and congregation-wide group scope inside the mutex.
	 *
	 * @template T
	 *
	 * @param callable(list<int>): T $callback Support mutation.
	 * @return T Callback result.
	 */
	private static function with_support_write_lock( callable $callback ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $callback ): mixed {
				Security::require_fresh_cap( Capabilities::MANAGE_SUPPORT_ROSTER );
				$groups = Security::current_user_groups();
				if ( array() === $groups ) {
					throw new Domain_Error( 'No active group scope is assigned.', 403, 'group_forbidden' );
				}
				foreach ( $groups as $group_id ) {
					Security::require_group( $group_id, Capabilities::MANAGE_SUPPORT_ROSTER );
				}
				return $callback( $groups );
			}
		);
	}

	/**
	 * Read and validate the bounded support archive state inside an authorized
	 * support mutation, or for the mobile schedule of a device that may change
	 * support assignments (mobile_week_policies()).
	 *
	 * @return list<string> Archived YYYY-MM month identifiers.
	 * @throws \RuntimeException When archive state cannot be read safely.
	 */
	private static function archived_support_months(): array {
		return Settings::archived_months( 'supportArchivedMonths' );
	}

	/**
	 * Reject support-assignment writes to an archived roster month.
	 *
	 * @param array<string,mixed> $week            Meeting-week row.
	 * @param array<string>       $archived_months Archived roster months.
	 * @throws Domain_Error When the week is unresolved or its roster month is archived.
	 */
	private static function assert_active_support_period( array $week, array $archived_months ): void {
		$period = Schedule_Period::for_week( $week );
		if ( null === $period ) {
			throw new Domain_Error( 'The selected meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		if ( in_array( $period['key'], $archived_months, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message constant; Domain_Error is serialized as JSON, not rendered as HTML.
			throw new Domain_Error( self::ARCHIVED_MONTH_MESSAGE, 409, 'support_month_archived' );
		}
	}

	/**
	 * Lock a participant row when it still exists.
	 *
	 * @param string $id Participant identifier.
	 * @return array<string,mixed>|null Participant rules row.
	 */
	private static function locked_participant_row_or_null( string $id ): ?array {
		global $wpdb;
		$table = Tables::name( 'participants' );
		$row   = self::read_row_or_null(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ),
			'The participant eligibility row could not be locked safely.'
		);
		return $row ? Participants::rules_row( $row ) : null;
	}

	/**
	 * Read the immutable owning group from a live or revision assignment row.
	 *
	 * @param array<string,mixed> $row Assignment-shaped persistence row.
	 * @throws \RuntimeException When the stored owner is missing or invalid.
	 */
	private static function stored_assignment_group_id( array $row ): int {
		$value = filter_var( $row['group_id'] ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $value ) || $value <= 0 ) {
			throw new \RuntimeException( 'A support assignment has no valid historical group owner.' );
		}
		return $value;
	}

	/**
	 * Shape a support assignment for REST output.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 * @return array<string,mixed> Assignment projection.
	 */
	private static function shape_assignment( array $row ): array {
		$role                    = (string) $row['role'];
		$definition              = Support_Roles::definition( $role );
		$group_id                = self::stored_assignment_group_id( $row );
		$current_group_id        = filter_var( $row['current_group_id'] ?? null, FILTER_VALIDATE_INT );
		$is_current_group_member = is_int( $current_group_id )
			&& $current_group_id > 0
			&& $current_group_id === $group_id;
		$out                     = array(
			'id'            => $row['id'],
			'meetingWeekId' => $row['meeting_week_id'],
			'role'          => $role,
			'roleLabel'     => null === $definition ? $role : (string) $definition['label'],
			'roleEnabled'   => Support_Roles::is_enabled( $role ),
			'participantId' => $row['participant_id'],
			'participant'   => isset( $row['first_name'] ) ? array(
				'id'                   => $row['participant_id'],
				'groupId'              => $group_id,
				'currentGroupId'       => $is_current_group_member ? $current_group_id : null,
				'isCurrentGroupMember' => $is_current_group_member,
				'firstName'            => $row['first_name'],
				'lastName'             => $row['last_name'],
			) : null,
			'createdAt'     => $row['created_at'] ?? null,
		);
		if ( ! empty( $row['is_draft'] ) ) {
			$out['draft'] = true;
		}
		return $out;
	}

	/**
	 * Resolve the operational date for a support role in one week: the first of its
	 * meetings that is held.
	 *
	 * @param array<string,mixed> $calendar Operational week calendar state.
	 * @param string              $role     Support role identifier.
	 */
	private static function support_occurrence_date( array $calendar, string $role ): string {
		$def   = Support_Roles::definition( $role );
		$scope = is_array( $def ) ? (string) ( $def['meetingScope'] ?? 'both' ) : 'both';
		$scope = Support_Digests::held_scope( $scope, $calendar ) ?? $scope;
		return 'weekend' === $scope ? (string) ( $calendar['weekend'] ?? '' ) : (string) ( $calendar['meeting'] ?? '' );
	}

	/**
	 * What a notice calls one support role.
	 *
	 * @param string $role Support role identifier.
	 */
	private static function notification_label( string $role ): string {
		$def = Support_Roles::definition( $role );
		return is_array( $def ) && '' !== (string) ( $def['label'] ?? '' ) ? (string) $def['label'] : $role;
	}

	/**
	 * Diff two support-roster assignment lists into inbox notification events.
	 * A name that waits to be published counts as no name in both.
	 *
	 * @param list<array<string,mixed>>         $before    Assignments before write.
	 * @param list<array<string,mixed>>         $after     Assignments after write.
	 * @param array<string,array<string,mixed>> $calendars Operational week states keyed by week ID.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string}>
	 */
	private static function diff_support_notification_events( array $before, array $after, array $calendars ): array {
		$index   = static function ( array $rows ): array {
			$map = array();
			foreach ( $rows as $row ) {
				$pid = trim( (string) ( $row['participant_id'] ?? '' ) );
				if ( '' === $pid || ! empty( $row['is_draft'] ) ) {
					continue;
				}
				$week_id                       = (string) ( $row['meeting_week_id'] ?? '' );
				$role                          = (string) ( $row['role'] ?? '' );
				$map[ $week_id . '|' . $role ] = array(
					'weekId'        => $week_id,
					'role'          => $role,
					'participantId' => $pid,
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
				$calendar = $calendars[ $old['weekId'] ] ?? array();
				$events[] = array(
					'recipientId'    => $old['participantId'],
					'kind'           => 'assignment_removed',
					'category'       => 'support_duty',
					'label'          => self::notification_label( $old['role'] ),
					'occurrenceDate' => self::support_occurrence_date( $calendar, $old['role'] ),
					'previousDate'   => null,
				);
			}
		}
		foreach ( $new_map as $key => $new ) {
			$old = $old_map[ $key ] ?? null;
			if ( null === $old || $old['participantId'] !== $new['participantId'] ) {
				$calendar = $calendars[ $new['weekId'] ] ?? array();
				$events[] = array(
					'recipientId'    => $new['participantId'],
					'kind'           => 'assignment_assigned',
					'category'       => 'support_duty',
					'label'          => self::notification_label( $new['role'] ),
					'occurrenceDate' => self::support_occurrence_date( $calendar, $new['role'] ),
					'previousDate'   => null,
				);
			}
		}
		return $events;
	}
}
