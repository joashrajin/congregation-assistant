<?php
/**
 * Meeting weeks, parts, assignments, and server-authoritative auto-assignment.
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
 * Manage the congregation meeting program and authoritative assignments.
 *
 * @phpstan-import-type Pick from Schedule_Drafts
 */
final class Schedule {
	/** Why a change meets an archived month, as the write refuses it and the apps explain it. */
	public const ARCHIVED_MONTH_MESSAGE = 'The meeting schedule for this month is archived, so nobody can change it. To open it again, go to Meeting Schedule in WordPress, choose View archived months, then Restore month.';

	private const SECTIONS                       = array( 'treasures', 'ministry', 'living' );
	private const ROLES                          = array( 'speaker', 'student', 'assistant', 'reader', 'conductor', 'chairman', 'prayer', 'counselor' );
	public const CLASSROOMS                      = array( 'main', 'aux_1', 'aux_2' );
	private const REVISION_ACTIONS               = array(
		'before_assign',
		'before_reassign',
		'before_clear',
		'before_auto_fill',
		'before_reset',
		'before_restore',
	);
	private const REVISION_FORMAT_VERSION        = 4;
	private const MONTH_REVISION_LIMIT           = 30;
	private const ROTATION_HISTORY_LIMIT         = 100;
	private const WEEK_REVISION_LIMIT            = 30;
	private const MONTH_ROW_LIMIT                = 3000;
	private const DRAFT_ROW_LIMIT                = 12000;
	private const AUTO_ASSIGN_CONFLICT_ROW_LIMIT = 9000;
	private const PERIOD_WEEK_LIMIT              = 1000;
	private const COMPARISON_WEEK_LIMIT          = 12000;
	private const REVISION_SCRUB_BATCH           = 100;
	private const RECOMPUTE_LAST_ASSIGNED_BATCH  = 100;
	private const RESTORE_ASSIGNMENT_BATCH       = 100;
	private const PART_TYPES                     = array(
		'talk',
		'gems',
		'bibleReading',
		'conversation',
		'followUp',
		'whatWouldYouSay',
		'makingDisciples',
		'explainingBeliefs',
		'discussion',
		'cbs',
		'localNeeds',
		'livingVideo',
		'song',
		'prayer',
		'openingComments',
		'concludingComments',
		'chairmanTalk',
		'chairman',
		'counselor',
	);

	/**
	 * Parts the week's chairman always has. Their name follows the chairman and
	 * they are no duty of their own: the comments that open and close the meeting,
	 * and a part the workbook marks "Talk by chairman".
	 */
	public const CHAIRMAN_DERIVED_TYPES = array( 'openingComments', 'concludingComments', 'chairmanTalk' );

	/**
	 * Return a bounded list of meeting weeks.
	 *
	 * @param int|null $month Optional schedule month; must be supplied with year.
	 * @param int|null $year  Optional schedule year; must be supplied with month.
	 *
	 * @return list<array<string,mixed>> Shaped meeting weeks.
	 * @throws Domain_Error When only one schedule-period component is supplied.
	 * @throws \RuntimeException When meeting-week storage cannot be read safely.
	 */
	public static function weeks( ?int $month = null, ?int $year = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$table = Tables::name( 'meeting_weeks' );
		if ( ( null === $month ) !== ( null === $year ) ) {
			throw new Domain_Error( 'Month and year must be supplied together for a schedule-period filter.' );
		}
		if ( null !== $month && null !== $year ) {
			$rows = self::period_week_rows(
				Input::integer( $month, 1, 12, 'month' ),
				Input::integer( $year, 2000, 2200, 'year' ),
				false
			);
		} else {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY year DESC,month DESC,week_date DESC,id DESC LIMIT 1000', $table ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Meeting weeks could not be read safely.' );
			}
		}
		return self::shape_weeks_with_cancellation( self::sort_week_rows( $rows ) );
	}

	/**
	 * Return every supported canonical schedule month that contains a meeting week.
	 *
	 * Stored month/year values follow the configured midweek meeting date, while
	 * the schedule board is owned by the Monday that starts the workbook week.
	 * Resolve each row through Schedule_Period so crossover weeks are offered in
	 * the same month everywhere in the application.
	 *
	 * @return array{months:list<string>} Sorted YYYY-MM schedule-period keys.
	 * @throws \RuntimeException When complete meeting-week history cannot be read or resolved.
	 */
	public static function comparison_months(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 12001',
				Tables::name( 'meeting_weeks' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule months could not be read safely.' );
		}
		if ( count( $rows ) > self::COMPARISON_WEEK_LIMIT ) {
			throw new \RuntimeException( 'Meeting-week history is too large to list schedule months safely.' );
		}

		$months = array();
		foreach ( $rows as $row ) {
			$period = Schedule_Period::for_week( $row );
			if ( null === $period ) {
				throw new \RuntimeException( 'A meeting week could not be assigned to a comparison month safely.' );
			}
			if ( $period['year'] >= 2000 && $period['year'] <= 2200 ) {
				$months[ $period['key'] ] = true;
			}
		}
		ksort( $months, SORT_STRING );
		return array( 'months' => array_keys( $months ) );
	}

	/**
	 * Compare privacy-minimized participant assignments across two schedule months.
	 *
	 * The comparison is read-only and follows the same complete congregation
	 * scope as the meeting-program board. Participant contact details, group
	 * metadata, assignment authorship, and private eligibility fields are not
	 * returned.
	 *
	 * @param string $left  Left YYYY-MM schedule period.
	 * @param string $right Right YYYY-MM schedule period.
	 *
	 * @return array{
	 *   left:array{key:string,label:string,archived:bool},
	 *   right:array{key:string,label:string,archived:bool},
	 *   participants:list<array{
	 *     id:string,
	 *     name:string,
	 *     left:list<array{date:?string,weekLabel:string,partTitle:string,role:string,draft?:true}>,
	 *     right:list<array{date:?string,weekLabel:string,partTitle:string,role:string,draft?:true}>
	 *   }>
	 * }
	 * @throws Domain_Error When either period or the caller's group scope is invalid.
	 */
	public static function compare_months( string $left, string $right ): array {
		Security::require_cap( 'clm_manage_meeting_program' );
		$left_period  = self::comparison_period( $left, 'left' );
		$right_period = self::comparison_period( $right, 'right' );
		if ( $left_period['key'] === $right_period['key'] ) {
			throw new Domain_Error( 'Select two different schedule months to compare.' );
		}

		$groups            = self::require_schedule_groups();
		$preferences       = Settings::ui_preferences();
		$archived_months   = array_fill_keys( $preferences['scheduleArchivedMonths'] ?? array(), true );
		$comparison_people = array();
		foreach (
			array(
				'left'  => self::comparison_period_assignments( $left_period, $groups ),
				'right' => self::comparison_period_assignments( $right_period, $groups ),
			) as $side => $rows
		) {
			foreach ( $rows as $row ) {
				$participant_id = (string) $row['participantId'];
				if ( ! isset( $comparison_people[ $participant_id ] ) ) {
					$comparison_people[ $participant_id ] = array(
						'id'    => $participant_id,
						'name'  => (string) $row['name'],
						'left'  => array(),
						'right' => array(),
					);
				}
				$comparison_people[ $participant_id ][ $side ][] = array(
					'date'      => $row['date'],
					'weekLabel' => (string) $row['weekLabel'],
					'partTitle' => (string) $row['partTitle'],
					'role'      => (string) $row['role'],
				) + ( $row['waits'] ? array( 'draft' => true ) : array() );
			}
		}

		$participants = array_values( $comparison_people );
		usort(
			$participants,
			static function ( array $a, array $b ): int {
				$name_order = strcasecmp( (string) $a['name'], (string) $b['name'] );
				return 0 !== $name_order ? $name_order : strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);

		return array(
			'left'         => self::comparison_period_metadata( $left_period, $archived_months ),
			'right'        => self::comparison_period_metadata( $right_period, $archived_months ),
			'participants' => $participants,
		);
	}

	/**
	 * Return privacy-minimized revision metadata and the current month state token.
	 *
	 * Snapshot assignment rows remain server-side and are never returned by this
	 * endpoint. The token lets destructive requests fail instead of overwriting a
	 * newer edit made in another browser.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 *
	 * @return array{month:int,year:int,assignmentCount:int,stateToken:string,revisions:list<array<string,mixed>>}
	 * @throws \RuntimeException When complete state or history cannot be read.
	 */
	public static function month_revisions( int $month, int $year ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );
		self::require_schedule_groups();
		$state = self::month_state( $month, $year, false );

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,month,year,action,assignment_count,restored_from_revision_id,created_at
				 FROM %i
				 WHERE meeting_week_id IS NULL AND month = %d AND year = %d
				 ORDER BY created_at DESC,BINARY id DESC
				 LIMIT 31',
				Tables::name( 'schedule_revisions' ),
				$month,
				$year
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule revision history could not be read safely.' );
		}
		if ( count( $rows ) > self::MONTH_REVISION_LIMIT ) {
			throw new \RuntimeException( 'Schedule revision history exceeds its safe display limit.' );
		}

		$available_revision_ids = array_fill_keys(
			array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
			true
		);
		$revisions              = array_map(
			static function ( array $row ) use ( $available_revision_ids ): array {
				$restored_from = $row['restored_from_revision_id'] ?? null;
				if ( null !== $restored_from && ! isset( $available_revision_ids[ (string) $restored_from ] ) ) {
					$row['restored_from_revision_id'] = null;
				}
				return self::shape_revision( $row );
			},
			$rows
		);

		return array(
			'month'           => $month,
			'year'            => $year,
			'assignmentCount' => count( $state['assignments'] ),
			'stateToken'      => $state['stateToken'],
			'revisions'       => $revisions,
		);
	}

	/**
	 * Return assignment checkpoints for one meeting week.
	 *
	 * Snapshot rows remain server-side. The opaque state token prevents a restore
	 * from overwriting an assignment edit made after this history was loaded.
	 *
	 * @param string $week_id Meeting-week identifier.
	 *
	 * @return array{weekId:string,assignmentCount:int,stateToken:string,archived:bool,readOnly:bool,revisions:list<array<string,mixed>>}
	 * @throws \RuntimeException When complete week state or history cannot be read.
	 */
	public static function week_revisions( string $week_id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$week_id = Input::id( $week_id, 'weekId' );
		self::require_schedule_groups();
		$state    = self::week_revision_state( $week_id, false );
		$archived = self::is_archived_schedule_period( $state['month'], $state['year'] );

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,meeting_week_id,action,assignment_count,structure_hash,restored_from_revision_id,created_by,created_at
				 FROM %i
				 WHERE meeting_week_id = %s
				 ORDER BY created_at DESC,BINARY id DESC
				 LIMIT 31',
				Tables::name( 'schedule_revisions' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Week assignment history could not be read safely.' );
		}
		if ( count( $rows ) > self::WEEK_REVISION_LIMIT ) {
			throw new \RuntimeException( 'Week assignment history exceeds its safe display limit.' );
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
				return self::shape_week_revision( $row, (string) $state['structureHash'] );
			},
			$rows
		);

		return array(
			'weekId'          => $week_id,
			'assignmentCount' => count( $state['assignments'] ),
			'stateToken'      => $state['stateToken'],
			'archived'        => $archived,
			'readOnly'        => $archived,
			'revisions'       => $revisions,
		);
	}

	/**
	 * The names that wait to be published in the midweek meetings of some months.
	 *
	 * Opening and concluding comments follow the chairman, so they are no names
	 * of their own. For whoever may read them: this checks nothing.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array One for each notice Publish would send, and for each part that is not held.
	 * @phpstan-return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function draft_picks( string $from_month, string $to_month ): array {
		$picks = array();
		foreach ( self::waiting_rows( $from_month, $to_month ) as $row ) {
			if ( self::is_derived_chairman_slot( (string) $row['part_type'], (string) $row['role'] ) ) {
				continue;
			}
			$picks[] = array(
				'key'           => (string) $row['id'],
				'month'         => (string) $row['schedule_month'],
				'date'          => (string) $row['date'],
				'held'          => $row['held'],
				'meeting'       => 'midweek',
				'participantId' => (string) $row['participant_id'],
				'name'          => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'label'         => self::midweek_notification_label( $row, (string) $row['role'], self::normalize_classroom( $row['classroom'] ?? 'main' ) ),
				'context'       => '',
				'changedAt'     => (string) ( empty( $row['updated_at'] ) ? $row['created_at'] : $row['updated_at'] ),
			);
		}
		return $picks;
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
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_draft = 0 WHERE is_draft = 1 AND id IN ($in)", Tables::name( 'assignments' ), ...$ids ) ),
				'The midweek schedule could not be published.'
			);
			if ( count( $ids ) !== $published ) {
				throw new \RuntimeException( 'The midweek schedule changed while it was being published.' );
			}
		}
		$events = array();
		foreach ( $rows as $row ) {
			if ( ! $row['held'] || self::is_derived_chairman_slot( (string) $row['part_type'], (string) $row['role'] ) ) {
				continue;
			}
			$events[] = array(
				'recipientId'    => (string) $row['participant_id'],
				'kind'           => 'assignment_assigned',
				'category'       => 'midweek_part',
				'label'          => self::midweek_notification_label( $row, (string) $row['role'], self::normalize_classroom( $row['classroom'] ?? 'main' ) ),
				'occurrenceDate' => (string) $row['date'],
				'previousDate'   => null,
			);
		}
		return $events;
	}

	/**
	 * Read the assignments that wait to be published in some months.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return list<array<string,mixed>> Assignment, part and person of each, with the
	 *                                   `schedule_month` that owns it, the `date` of its
	 *                                   meeting, and whether its part is `held`.
	 * @throws \RuntimeException When they cannot be read completely.
	 */
	private static function waiting_rows( string $from_month, string $to_month ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id,a.participant_id,a.classroom,a.role,a.created_at,a.updated_at,mp.part_type,mp.title,w.id week_id,w.week_date,w.month,w.year,p.first_name,p.last_name
				 FROM %i w
				 INNER JOIN %i mp ON mp.meeting_week_id = w.id
				 INNER JOIN %i a ON a.meeting_part_id = mp.id
				 INNER JOIN %i p ON p.id = a.participant_id
				 WHERE a.is_draft = 1 AND w.year BETWEEN %d AND %d
				 ORDER BY BINARY a.id LIMIT %d',
				Tables::name( 'meeting_weeks' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'assignments' ),
				Tables::name( 'participants' ),
				Schedule_Period::storage_year_window( (int) substr( $from_month, 0, 4 ) )['min'],
				Schedule_Period::storage_year_window( (int) substr( $to_month, 0, 4 ) )['max'],
				self::DRAFT_ROW_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The names that wait in the midweek schedule could not be read safely.' );
		}
		if ( count( $rows ) > self::DRAFT_ROW_LIMIT ) {
			throw new \RuntimeException( 'Too many names wait in the midweek schedule to read them safely.' );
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
			$calendar                  = $calendars[ (string) $row['week_id'] ];
			$waiting[ $index ]['date'] = (string) $calendar['meeting'];
			// During a circuit visit the service talk takes the place of the Bible study.
			$waiting[ $index ]['held'] = ! $calendar['midweekCancelled'] && ! ( $calendar['circuitVisit'] && 'cbs' === $row['part_type'] );
		}
		return $waiting;
	}

	/**
	 * Whether a name chosen by hand in this week waits to be published.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @throws Domain_Error When the week is unresolved.
	 */
	private static function waits_in_week( array $week ): bool {
		$period = Schedule_Period::for_week( $week );
		if ( null === $period ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		return Schedule_Drafts::waits( Schedule_Drafts::MIDWEEK, $period['key'] );
	}

	/**
	 * Remove one participant from every saved schedule version before hard deletion.
	 *
	 * Participant administration calls this only inside the shared provisioning
	 * mutex and an open database transaction. Complete revision rows are retained
	 * for other participants, while their authenticated counts and state tokens
	 * are recomputed so every surviving checkpoint remains restorable.
	 *
	 * @param string $participant_id Participant identifier being deleted.
	 *
	 * @return list<string> Saved-version identifiers scrubbed for audit aggregation.
	 * @throws \RuntimeException When a bounded scrub batch cannot be processed exactly.
	 */
	public static function scrub_participant_revisions_for_delete( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! Db::in_transaction() ) {
			throw new \RuntimeException( 'Schedule revision privacy cleanup requires an active transaction.' );
		}

		$scrubbed_revision_ids = array();
		do {
			Db::clear_error();
			$references = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id,revision_id FROM %i
					 WHERE participant_id = %s
					 ORDER BY BINARY revision_id,BINARY id
					 LIMIT %d FOR UPDATE',
					Tables::name( 'schedule_revision_assignments' ),
					$participant_id,
					self::REVISION_SCRUB_BATCH
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $references ) ) {
				throw new \RuntimeException( 'Saved schedule versions could not be checked for participant deletion.' );
			}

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
					throw new \RuntimeException( 'A saved schedule version changed during participant privacy cleanup.' );
				}
				$remaining = array_values(
					array_filter(
						$assignments,
						static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) !== $participant_id
					)
				);
				$deleted   = Db::assert_write(
					$wpdb->delete(
						Tables::name( 'schedule_revision_assignments' ),
						array(
							'revision_id'    => $revision_id,
							'participant_id' => $participant_id,
						),
						array( '%s', '%s' )
					),
					'Saved schedule participant rows could not be scrubbed.'
				);
				if ( count( $removed ) !== $deleted ) {
					throw new \RuntimeException( 'Saved schedule participant rows were not scrubbed completely.' );
				}

				$remaining_assignments = array_map(
					static fn( array $row ): array => array(
						'meeting_part_id'             => $row['meeting_part_id'] ?? '',
						'participant_id'              => $row['participant_id'] ?? '',
						'group_id'                    => $row['group_id'] ?? null,
						'classroom'                   => (string) ( $row['classroom'] ?? 'main' ),
						'role'                        => $row['role'] ?? '',
						'same_week_conflict_override' => (int) ( $row['same_week_conflict_override'] ?? 0 ),
						'created_by'                  => $row['assignment_created_by'] ?? null,
						'created_at'                  => $row['assignment_created_at'] ?? '',
						'updated_at'                  => $row['assignment_updated_at'] ?? null,
					),
					$remaining
				);
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'schedule_revisions' ),
						array(
							'assignment_count' => count( $remaining ),
							'state_token'      => self::assignment_state_token(
								(string) $revision['structure_hash'],
								$remaining_assignments,
								self::revision_uses_conflict_overrides( $revision ),
								self::revision_uses_group_ownership( $revision ),
								self::revision_uses_classroom( $revision )
							),
						),
						array( 'id' => $revision_id ),
						array( '%d', '%s' ),
						array( '%s' )
					),
					'Saved schedule version metadata could not be updated after participant privacy cleanup.'
				);
				$scrubbed_revision_ids[ $revision_id ] = true;
			}
		} while ( array() !== $references );

		$revision_ids = array_keys( $scrubbed_revision_ids );
		sort( $revision_ids, SORT_STRING );
		return $revision_ids;
	}

	/**
	 * Re-scope meeting assignments when one stable group identity is combined.
	 *
	 * A Group Builder move must leave this ownership untouched. Group combination
	 * is different: the source identity is retired and all of its history becomes
	 * part of the destination, so authenticated format-3 checkpoints must be
	 * rewritten together with their detail rows. The caller owns the group locks
	 * and transaction.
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
			'meeting',
			'assignments',
			'schedule_revision_assignments',
			'schedule_revisions',
			static fn( string $revision_id, bool $for_update ): array => self::revision_row( $revision_id, $for_update ),
			static fn( string $revision_id, bool $for_update ): array => self::revision_assignment_rows( $revision_id, $for_update ),
			static fn( array $revision ): bool => self::revision_uses_group_ownership( $revision ),
			static function ( array $revision, array $rows ) use ( $source_group_id, $target_group_id ): string {
				foreach ( $rows as $index => $row ) {
					if ( (int) ( $row['group_id'] ?? 0 ) === $source_group_id ) {
						$rows[ $index ]['group_id'] = $target_group_id;
					}
				}
				return self::group_owned_revision_token( $revision, $rows );
			}
		);
	}

	/**
	 * Give the meeting assignments of a retired or deactivated group to the groups of their people.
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
			'meeting',
			'assignments',
			'schedule_revision_assignments',
			'schedule_revisions',
			static fn( string $revision_id, bool $for_update ): array => self::revision_row( $revision_id, $for_update ),
			static fn( string $revision_id, bool $for_update ): array => self::revision_assignment_rows( $revision_id, $for_update ),
			static fn( array $revision ): bool => self::revision_uses_group_ownership( $revision ),
			static fn( array $revision, array $rows ): string => self::group_owned_revision_token( $revision, $rows )
		);
	}

	/**
	 * The state token of a saved version whose token covers the owning groups.
	 *
	 * @param array<string,mixed>       $revision Revision header.
	 * @param list<array<string,mixed>> $rows     Its detail rows, with the groups they have now.
	 */
	private static function group_owned_revision_token( array $revision, array $rows ): string {
		return self::assignment_state_token(
			(string) $revision['structure_hash'],
			array_map(
				static fn( array $row ): array => array(
					'meeting_part_id'             => $row['meeting_part_id'] ?? '',
					'participant_id'              => $row['participant_id'] ?? '',
					'group_id'                    => $row['group_id'],
					'classroom'                   => (string) ( $row['classroom'] ?? 'main' ),
					'role'                        => $row['role'] ?? '',
					'same_week_conflict_override' => (int) ( $row['same_week_conflict_override'] ?? 0 ),
					'created_by'                  => $row['assignment_created_by'] ?? null,
					'created_at'                  => $row['assignment_created_at'] ?? '',
					'updated_at'                  => $row['assignment_updated_at'] ?? null,
				),
				$rows
			),
			self::revision_uses_conflict_overrides( $revision ),
			true,
			self::revision_uses_classroom( $revision )
		);
	}

	/**
	 * Atomically auto-fill every meeting week in one month.
	 *
	 * A server-owned checkpoint is created before the first assignment. Wrapping
	 * the existing week service in one outer transaction also prevents a reset in
	 * another browser from interleaving with a browser-side sequence of requests.
	 *
	 * @param array<string,mixed> $input Month, year, and expected state token.
	 *
	 * @return array<string,mixed> Aggregate assignment counts and new state.
	 */
	public static function auto_assign_month( array $input ): array {
		$period         = self::revision_period_input( $input );
		$expected_token = self::expected_state_token( $input );

		return Access::with_provisioning_lock(
			static function () use ( $period, $expected_token ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				self::assert_active_schedule_period( $period['month'], $period['year'] );
				self::require_schedule_groups();

				return self::with_event_stable_transaction(
					static function () use ( $period, $expected_token ): array {
						$groups               = self::lock_schedule_groups_for_auto_assign();
						$pool_participant_ids = self::auto_assign_participant_ids( $groups );
						$state                = self::month_state( $period['month'], $period['year'], true, $pool_participant_ids );
						self::assert_expected_month_state( $state, $expected_token );
						if ( array() === $state['weeks'] ) {
							throw new Domain_Error( 'Import or add meeting weeks before auto-filling this month.', 409, 'schedule_month_empty' );
						}

						$revision_id          = self::create_month_revision( $state, 'before_auto_fill' );
						$aggregate            = array(
							'assigned'             => 0,
							'skipped'              => 0,
							'consecutiveFallbacks' => 0,
							'skippedEventWeeks'    => 0,
						);
						$week_history_by_year = array();
						foreach ( self::sort_week_rows( $state['weeks'] ) as $week ) {
							$week_year = (int) ( $week['year'] ?? $period['year'] );
							if ( ! isset( $week_history_by_year[ $week_year ] ) && ! self::week_is_cancelled( $week ) ) {
								$week_history_by_year[ $week_year ] = self::load_week_history_context( $week_year );
							}
							$result                             = self::revisioned_auto_assign_with_history(
								(string) $week['id'],
								$week_history_by_year[ $week_year ] ?? null
							);
							$aggregate['assigned']             += max( 0, (int) ( $result['assigned'] ?? 0 ) );
							$aggregate['skipped']              += max( 0, (int) ( $result['skipped'] ?? 0 ) );
							$aggregate['consecutiveFallbacks'] += max( 0, (int) ( $result['consecutiveFallbacks'] ?? 0 ) );
							if ( true === ( $result['skippedForEvent'] ?? false ) ) {
								++$aggregate['skippedEventWeeks'];
							}
						}

						$new_state = self::month_state( $period['month'], $period['year'], true, $pool_participant_ids );
						if ( hash_equals( $state['stateToken'], $new_state['stateToken'] ) ) {
							self::delete_revision( $revision_id );
							$revision_id = null;
						} else {
							self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
							Security::require_audit(
								'schedule.month.auto_assign',
								'schedule_revision',
								$revision_id,
								null,
								'success',
								array(
									'month'    => $period['month'],
									'year'     => $period['year'],
									'assigned' => $aggregate['assigned'],
								)
							);
						}

						$aggregate['revisionId'] = $revision_id;
						$aggregate['stateToken'] = $new_state['stateToken'];
						return $aggregate;
					}
				);
			}
		);
	}

	/**
	 * Clear all meeting-program assignments in a month after saving a checkpoint.
	 *
	 * Imported weeks and parts, congregation events, support assignments, service
	 * schedules, and public-talk records are not changed.
	 *
	 * @param array<string,mixed> $input Month, year, and expected state token.
	 *
	 * @return array{removed:int,revisionId:?string,stateToken:string}
	 */
	public static function reset_month_assignments( array $input ): array {
		$period         = self::revision_period_input( $input );
		$expected_token = self::expected_state_token( $input );

		return Access::with_provisioning_lock(
			static function () use ( $period, $expected_token ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				self::assert_active_schedule_period( $period['month'], $period['year'] );
				self::require_schedule_groups();
				Security::require_browser_session();

				return Db::transaction(
					static function () use ( $period, $expected_token ): array {
						$state = self::month_state( $period['month'], $period['year'], true );
						self::assert_expected_month_state( $state, $expected_token );
						$removed = count( $state['assignments'] );
						if ( 0 === $removed ) {
							return array(
								'removed'    => 0,
								'revisionId' => null,
								'stateToken' => $state['stateToken'],
							);
						}

						$revision_id       = self::create_month_revision( $state, 'before_reset' );
						$week_revision_ids = array();
						foreach ( $state['weeks'] as $week ) {
							$week_state = self::week_state_from_month_state( $state, (string) $week['id'] );
							if ( array() === $week_state['assignments'] ) {
								continue;
							}
							$week_revision_ids[ (string) $week['id'] ] = self::create_week_revision( $week_state, 'before_reset' );
						}
						self::delete_month_assignments( $state['parts'] );
						self::recompute_last_assigned_batch( array_keys( $state['participants'] ) );
						self::prune_month_revisions( $period['month'], $period['year'], array( $revision_id ) );
						foreach ( $week_revision_ids as $week_id => $week_revision_id ) {
							self::prune_week_revisions( $week_id, array( $week_revision_id ) );
						}
						Security::require_audit(
							'schedule.month.reset',
							'schedule_revision',
							$revision_id,
							null,
							'success',
							array(
								'month'   => $period['month'],
								'year'    => $period['year'],
								'removed' => $removed,
							)
						);
						$new_state     = self::month_state( $period['month'], $period['year'], true );
						$notify_events = self::diff_schedule_notification_events(
							$state,
							array_merge( $new_state, array( 'assignments' => array() ) )
						);
						if ( array() !== $notify_events ) {
							Db::after_commit(
								static function () use ( $notify_events ): void {
									Notifications::record_assignment_events( $notify_events );
								}
							);
						}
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

	/**
	 * Restore one server-owned month checkpoint.
	 *
	 * The current live state is checkpointed first so restoring a revision is
	 * itself reversible. Client-provided assignment snapshots are never accepted.
	 *
	 * @param string              $revision_id Revision identifier.
	 * @param array<string,mixed> $input       Expected current state token.
	 *
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	public static function restore_month_revision( string $revision_id, array $input ): array {
		$revision_id    = Input::id( $revision_id, 'revisionId' );
		$expected_token = self::expected_state_token( $input );

		return Access::with_provisioning_lock(
			static function () use ( $revision_id, $expected_token ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				$revision_hint = self::revision_row( $revision_id, false );
				if ( null !== ( $revision_hint['meeting_week_id'] ?? null ) ) {
					throw new Domain_Error( 'Schedule revision not found.', 404, 'not_found' );
				}
				$month = Input::integer( $revision_hint['month'] ?? 0, 1, 12, 'month' );
				$year  = Input::integer( $revision_hint['year'] ?? 0, 2000, 2200, 'year' );
				self::assert_active_schedule_period( $month, $year );
				self::require_schedule_groups();
				Security::require_browser_session();

				return self::with_event_stable_transaction(
					static function () use ( $revision_id, $expected_token, $month, $year ): array {
						$revision_preview = self::revision_row( $revision_id, false );
						if (
							null !== ( $revision_preview['meeting_week_id'] ?? null )
							|| (int) $revision_preview['month'] !== $month
							|| (int) $revision_preview['year'] !== $year
						) {
							throw new Domain_Error( 'The selected revision changed while it was being opened. Reload and try again.', 409, 'stale_revision' );
						}
						$revision_assignment_preview = self::revision_assignment_rows( $revision_id, false );
						$revision_participant_ids    = array_map(
							static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
							$revision_assignment_preview
						);
						$state                       = self::month_state( $month, $year, true, $revision_participant_ids );
						self::assert_expected_month_state( $state, $expected_token );
						$revision = self::revision_row( $revision_id, true );
						if (
							null !== ( $revision['meeting_week_id'] ?? null )
							|| (int) $revision['month'] !== $month
							|| (int) $revision['year'] !== $year
						) {
							throw new Domain_Error( 'The selected revision changed while it was being opened. Reload and try again.', 409, 'stale_revision' );
						}
						if ( ! hash_equals( (string) $revision['structure_hash'], $state['structureHash'] ) ) {
							throw new Domain_Error( 'This version no longer matches the month’s meeting parts and cannot be restored safely.', 409, 'revision_structure_changed' );
						}

						$revision_assignments = self::revision_assignment_rows( $revision_id, true );
						self::assert_revision_integrity( $revision, $revision_assignments, $state );
						$uses_conflict_overrides        = self::revision_uses_conflict_overrides( $revision );
						$uses_group_ownership           = self::revision_uses_group_ownership( $revision );
						$uses_classroom                 = self::revision_uses_classroom( $revision );
						$current_revision_token         = self::assignment_state_token(
							(string) $state['structureHash'],
							$state['assignments'],
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						$has_unauthenticated_overrides  = ! $uses_conflict_overrides
							&& self::assignments_have_conflict_overrides( $state['assignments'] );
						$has_unauthenticated_classrooms = ! $uses_classroom
							&& self::assignments_have_auxiliary_classrooms( $state['assignments'] );
						if (
							! $has_unauthenticated_overrides
							&& ! $has_unauthenticated_classrooms
							&& hash_equals( (string) $revision['state_token'], $current_revision_token )
						) {
							return array(
								'restored'             => count( $revision_assignments ),
								'revisionId'           => $revision_id,
								'checkpointRevisionId' => null,
								'stateToken'           => $state['stateToken'],
							);
						}

						$circuit_restore        = self::circuit_visit_revision_restore_projection(
							$revision_assignments,
							$state,
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						$restorable_assignments = $circuit_restore['assignments'];
						$dormant_part_ids       = $circuit_restore['dormantPartIds'];
						self::validate_revision_assignments( $restorable_assignments, $state, $uses_conflict_overrides );
						$checkpoint_id     = self::create_month_revision( $state, 'before_restore', $revision_id );
						$week_revision_ids = array();
						foreach ( $state['weeks'] as $week ) {
							$week_id                             = (string) $week['id'];
							$week_state                          = self::week_state_from_month_state( $state, $week_id );
							$part_ids                            = array_fill_keys(
								array_map( static fn( array $part ): string => (string) $part['id'], $week_state['parts'] ),
								true
							);
							$saved_week_assignments              = array_values(
								array_filter(
									$revision_assignments,
									static fn( array $assignment ): bool => isset( $part_ids[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] )
								)
							);
							$saved_week_state_rows               = array_map(
								static fn( array $assignment ): array => array(
									'meeting_part_id' => $assignment['meeting_part_id'] ?? '',
									'participant_id'  => $assignment['participant_id'] ?? '',
									'group_id'        => $assignment['group_id'] ?? null,
									'classroom'       => (string) ( $assignment['classroom'] ?? 'main' ),
									'role'            => $assignment['role'] ?? '',
									'same_week_conflict_override' => (int) ( $assignment['same_week_conflict_override'] ?? 0 ),
									'created_by'      => $assignment['assignment_created_by'] ?? null,
									'created_at'      => $assignment['assignment_created_at'] ?? '',
									'updated_at'      => $assignment['assignment_updated_at'] ?? null,
								),
								$saved_week_assignments
							);
							$current_week_token                  = self::assignment_state_token(
								(string) $week_state['structureHash'],
								$week_state['assignments'],
								$uses_conflict_overrides,
								$uses_group_ownership,
								$uses_classroom
							);
							$saved_week_token                    = self::assignment_state_token(
								(string) $week_state['structureHash'],
								$saved_week_state_rows,
								$uses_conflict_overrides,
								$uses_group_ownership,
								$uses_classroom
							);
							$has_unauthenticated_week_overrides  = ! $uses_conflict_overrides
								&& self::assignments_have_conflict_overrides( $week_state['assignments'] );
							$has_unauthenticated_week_classrooms = ! $uses_classroom
								&& self::assignments_have_auxiliary_classrooms( $week_state['assignments'] );
							if (
								! $has_unauthenticated_week_overrides
								&& ! $has_unauthenticated_week_classrooms
								&& hash_equals( $current_week_token, $saved_week_token )
							) {
								continue;
							}
							$week_revision_ids[ $week_id ] = self::create_week_revision( $week_state, 'before_restore' );
						}
						$restorable_parts = array_values(
							array_filter(
								$state['parts'],
								static fn( array $part ): bool => ! isset( $dormant_part_ids[ (string) ( $part['id'] ?? '' ) ] )
							)
						);
						self::delete_month_assignments( $restorable_parts );
						$affected = array_fill_keys( array_keys( $state['participants'] ), true );
						// Rows keep their ids, so open notices still name their parts.
						$restorable_assignments = array_values( $restorable_assignments );
						$restored_ids           = Db::restored_ids(
							Tables::name( 'assignments' ),
							array_map( static fn( array $assignment ): string => (string) ( $assignment['assignment_id'] ?? '' ), $restorable_assignments )
						);
						$draft_flags            = self::restored_draft_flags( $restorable_assignments, $state );
						$restored_rows          = array();
						foreach ( $restorable_assignments as $index => $assignment ) {
							$participant_id              = (string) $assignment['participant_id'];
							$affected[ $participant_id ] = true;
							$restored_rows[]             = array(
								'id'              => $restored_ids[ $index ],
								'meeting_part_id' => (string) $assignment['meeting_part_id'],
								'participant_id'  => $participant_id,
								'group_id'        => self::stored_assignment_group_id( $assignment ),
								'classroom'       => $uses_classroom
									? self::normalize_classroom( $assignment['classroom'] ?? 'main' )
									: 'main',
								'role'            => (string) $assignment['role'],
								'same_week_conflict_override' => $uses_conflict_overrides
									? (int) Input::boolean( $assignment['same_week_conflict_override'] ?? false, 'sameWeekConflictOverride' )
									: 0,
								'is_draft'        => $draft_flags[ $index ],
								'created_by'      => null !== $assignment['assignment_created_by']
									? (int) $assignment['assignment_created_by']
									: null,
								'created_at'      => (string) $assignment['assignment_created_at'],
								'updated_at'      => null !== $assignment['assignment_updated_at']
									? (string) $assignment['assignment_updated_at']
									: null,
							);
						}
						self::insert_restored_assignments_batch( $restored_rows, 'Schedule revision assignments could not be restored.' );

						$parts_by_week = array();
						foreach ( $state['parts'] as $part ) {
							$parts_by_week[ (string) $part['meeting_week_id'] ][] = $part;
						}
						foreach ( $state['weeks'] as $week ) {
							$week_id     = (string) $week['id'];
							$chairman_id = self::chairman_for_week( $week_id );
							self::sync_chairman_cascades( $week_id, $chairman_id, $parts_by_week[ $week_id ] ?? array() );
						}
						self::recompute_last_assigned_batch( array_keys( $affected ) );

						$new_state               = self::month_state( $month, $year, true, $revision_participant_ids );
						$restored_revision_token = self::assignment_state_token(
							(string) $new_state['structureHash'],
							$new_state['assignments'],
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						if ( ! hash_equals( (string) $revision['state_token'], $restored_revision_token ) ) {
							throw new \RuntimeException( 'The selected schedule revision could not be restored exactly.' );
						}
						$notify_events = self::diff_schedule_notification_events( $state, $new_state );
						if ( array() !== $notify_events ) {
							Db::after_commit(
								static function () use ( $notify_events ): void {
									Notifications::record_assignment_events( $notify_events );
								}
							);
						}
						self::prune_month_revisions( $month, $year, array( $checkpoint_id, $revision_id ) );
						foreach ( $week_revision_ids as $week_id => $week_revision_id ) {
							self::prune_week_revisions( $week_id, array( $week_revision_id ) );
						}
						Security::require_audit(
							'schedule.month.revision.restore',
							'schedule_revision',
							$revision_id,
							null,
							'success',
							array(
								'month'      => $month,
								'year'       => $year,
								'restored'   => count( $revision_assignments ),
								'checkpoint' => $checkpoint_id,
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

	/**
	 * Restore one server-owned checkpoint for exactly one meeting week.
	 *
	 * Other weeks are never deleted or rewritten. The current week is saved first
	 * when it differs, which makes a rollback itself reversible.
	 *
	 * @param string              $week_id    Meeting-week identifier from the route.
	 * @param string              $revision_id Saved revision identifier.
	 * @param array<string,mixed> $input       Expected current week state token.
	 *
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	public static function restore_week_revision( string $week_id, string $revision_id, array $input ): array {
		return self::restore_week_revision_authorized( $week_id, $revision_id, $input, true );
	}

	/**
	 * Restore one week checkpoint for an already authenticated signed mobile route.
	 *
	 * The mobile trust boundary authenticates the administrator device, fixed
	 * schedule scope, request signature, timestamp, and nonce before reaching
	 * this method; that signed request stands in for the WordPress browser
	 * cookie. Every other guard is unchanged: fresh capability, active period,
	 * the caller's expected state token, the week structure, and revision
	 * integrity. The ordinary WordPress restore above still requires its cookie.
	 *
	 * @param string              $week_id     Meeting-week identifier from the route.
	 * @param string              $revision_id Saved revision identifier.
	 * @param array<string,mixed> $input       Expected current week state token.
	 *
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	public static function restore_mobile_week_revision( string $week_id, string $revision_id, array $input ): array {
		return self::restore_week_revision_authorized( $week_id, $revision_id, $input, false );
	}

	/**
	 * Restore one week checkpoint with an explicit transport-session policy.
	 *
	 * @param string              $week_id                 Meeting-week identifier.
	 * @param string              $revision_id             Saved revision identifier.
	 * @param array<string,mixed> $input                   Expected current week state token.
	 * @param bool                $require_browser_session Whether the WordPress cookie session must be proven.
	 *
	 * @return array{restored:int,revisionId:string,checkpointRevisionId:?string,stateToken:string}
	 */
	private static function restore_week_revision_authorized( string $week_id, string $revision_id, array $input, bool $require_browser_session ): array {
		$week_id        = Input::id( $week_id, 'weekId' );
		$revision_id    = Input::id( $revision_id, 'revisionId' );
		$expected_token = self::expected_state_token( $input );

		return Access::with_provisioning_lock(
			static function () use ( $week_id, $revision_id, $expected_token, $require_browser_session ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				$revision_hint = self::revision_row( $revision_id, false );
				if ( (string) ( $revision_hint['meeting_week_id'] ?? '' ) !== $week_id ) {
					throw new Domain_Error( 'Week assignment version not found.', 404, 'not_found' );
				}
				$week_hint = self::week_row( $week_id );
				self::assert_active_week_period( $week_hint );
				self::require_schedule_groups();
				if ( $require_browser_session ) {
					Security::require_browser_session();
				}

				return self::with_event_stable_transaction(
					static function () use ( $week_id, $revision_id, $expected_token, $require_browser_session ): array {
						$revision_preview = self::revision_row( $revision_id, false );
						if ( (string) ( $revision_preview['meeting_week_id'] ?? '' ) !== $week_id ) {
							throw new Domain_Error( 'The selected week version changed while it was being opened. Reload and try again.', 409, 'stale_revision' );
						}
						$revision_assignment_preview = self::revision_assignment_rows( $revision_id, false );
						$revision_participant_ids    = array_map(
							static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
							$revision_assignment_preview
						);
						$state                       = self::week_revision_state( $week_id, true, $revision_participant_ids );
						self::assert_expected_week_state( $state, $expected_token );
						$revision = self::revision_row( $revision_id, true );
						if ( (string) ( $revision['meeting_week_id'] ?? '' ) !== $week_id ) {
							throw new Domain_Error( 'The selected week version changed while it was being opened. Reload and try again.', 409, 'stale_revision' );
						}
						if ( ! hash_equals( (string) $revision['structure_hash'], (string) $state['structureHash'] ) ) {
							throw new Domain_Error( 'This version no longer matches the week’s meeting parts and cannot be restored safely.', 409, 'revision_structure_changed' );
						}

						$revision_assignments = self::revision_assignment_rows( $revision_id, true );
						self::assert_revision_integrity( $revision, $revision_assignments, $state );
						$uses_conflict_overrides        = self::revision_uses_conflict_overrides( $revision );
						$uses_group_ownership           = self::revision_uses_group_ownership( $revision );
						$uses_classroom                 = self::revision_uses_classroom( $revision );
						$current_revision_token         = self::assignment_state_token(
							(string) $state['structureHash'],
							$state['assignments'],
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						$has_unauthenticated_overrides  = ! $uses_conflict_overrides
							&& self::assignments_have_conflict_overrides( $state['assignments'] );
						$has_unauthenticated_classrooms = ! $uses_classroom
							&& self::assignments_have_auxiliary_classrooms( $state['assignments'] );
						if (
							! $has_unauthenticated_overrides
							&& ! $has_unauthenticated_classrooms
							&& hash_equals( (string) $revision['state_token'], $current_revision_token )
						) {
							return array(
								'restored'             => count( $revision_assignments ),
								'revisionId'           => $revision_id,
								'checkpointRevisionId' => null,
								'stateToken'           => $state['stateToken'],
							);
						}

						$circuit_restore        = self::circuit_visit_revision_restore_projection(
							$revision_assignments,
							$state,
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						$restorable_assignments = $circuit_restore['assignments'];
						$dormant_part_ids       = $circuit_restore['dormantPartIds'];
						self::validate_revision_assignments( $restorable_assignments, $state, $uses_conflict_overrides );
						$checkpoint_id    = self::create_week_revision( $state, 'before_restore', $revision_id );
						$restorable_parts = array_values(
							array_filter(
								$state['parts'],
								static fn( array $part ): bool => ! isset( $dormant_part_ids[ (string) ( $part['id'] ?? '' ) ] )
							)
						);
						self::delete_month_assignments( $restorable_parts );
						$affected = array_fill_keys( array_keys( $state['participants'] ), true );
						// Rows keep their ids, so open notices still name their parts.
						$restorable_assignments = array_values( $restorable_assignments );
						$restored_ids           = Db::restored_ids(
							Tables::name( 'assignments' ),
							array_map( static fn( array $assignment ): string => (string) ( $assignment['assignment_id'] ?? '' ), $restorable_assignments )
						);
						$draft_flags            = self::restored_draft_flags( $restorable_assignments, $state );
						$restored_rows          = array();
						foreach ( $restorable_assignments as $index => $assignment ) {
							$participant_id              = (string) $assignment['participant_id'];
							$affected[ $participant_id ] = true;
							$restored_rows[]             = array(
								'id'              => $restored_ids[ $index ],
								'meeting_part_id' => (string) $assignment['meeting_part_id'],
								'participant_id'  => $participant_id,
								'group_id'        => self::stored_assignment_group_id( $assignment ),
								'classroom'       => $uses_classroom
									? self::normalize_classroom( $assignment['classroom'] ?? 'main' )
									: 'main',
								'role'            => (string) $assignment['role'],
								'same_week_conflict_override' => $uses_conflict_overrides
									? (int) Input::boolean( $assignment['same_week_conflict_override'] ?? false, 'sameWeekConflictOverride' )
									: 0,
								'is_draft'        => $draft_flags[ $index ],
								'created_by'      => null !== $assignment['assignment_created_by']
									? (int) $assignment['assignment_created_by']
									: null,
								'created_at'      => (string) $assignment['assignment_created_at'],
								'updated_at'      => null !== $assignment['assignment_updated_at']
									? (string) $assignment['assignment_updated_at']
									: null,
							);
						}
						self::insert_restored_assignments_batch( $restored_rows, 'Week revision assignments could not be restored.' );

						$chairman_id = self::chairman_for_week( $week_id );
						self::sync_chairman_cascades( $week_id, $chairman_id, $state['parts'] );
						self::recompute_last_assigned_batch( array_keys( $affected ) );

						$new_state               = self::week_revision_state( $week_id, true, $revision_participant_ids );
						$restored_revision_token = self::assignment_state_token(
							(string) $new_state['structureHash'],
							$new_state['assignments'],
							$uses_conflict_overrides,
							$uses_group_ownership,
							$uses_classroom
						);
						if ( ! hash_equals( (string) $revision['state_token'], $restored_revision_token ) ) {
							throw new \RuntimeException( 'The selected week assignment version could not be restored exactly.' );
						}
						$notify_events = self::diff_schedule_notification_events( $state, $new_state );
						if ( array() !== $notify_events ) {
							Db::after_commit(
								static function () use ( $notify_events ): void {
									Notifications::record_assignment_events( $notify_events );
								}
							);
						}
						self::prune_week_revisions( $week_id, array( $checkpoint_id, $revision_id ) );
						Security::require_audit(
							'schedule.week.revision.restore',
							'schedule_revision',
							$revision_id,
							null,
							'success',
							array(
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

	/**
	 * Create one assignment while preserving the affected week's prior state.
	 *
	 * @param array<string,mixed> $input Assignment fields.
	 * @return array<string,mixed> Shaped assignment.
	 */
	public static function revisioned_create_assignment( array $input ): array {
		$part_id        = Input::id( $input['meetingPartId'] ?? '', 'meetingPartId' );
		$participant_id = Input::id( $input['participantId'] ?? '', 'participantId' );
		$part           = self::part_row( $part_id );
		$week_id        = (string) $part['meeting_week_id'];
		return self::with_week_revision(
			$week_id,
			'before_assign',
			static fn(): array => self::create_assignment( $input ),
			array( $participant_id )
		);
	}

	/**
	 * Replace one assignment while preserving the affected week's prior state.
	 *
	 * @param string              $id    Assignment identifier.
	 * @param array<string,mixed> $input Assignment fields.
	 * @return array<string,mixed> Shaped assignment.
	 */
	public static function revisioned_update_assignment( string $id, array $input ): array {
		$id             = Input::id( $id );
		$current        = self::assignment_row( $id );
		$participant_id = Input::id( $input['participantId'] ?? $current['participant_id'], 'participantId' );
		$part           = self::part_row( (string) $current['meeting_part_id'] );
		$week_id        = (string) $part['meeting_week_id'];
		return self::with_week_revision(
			$week_id,
			'before_reassign',
			static fn(): array => self::update_assignment( $id, $input ),
			array( $participant_id )
		);
	}

	/**
	 * Clear one assignment while preserving the affected week's prior state.
	 *
	 * @param string $id Assignment identifier.
	 */
	public static function revisioned_delete_assignment( string $id ): void {
		$id      = Input::id( $id );
		$current = self::assignment_row( $id );
		$part    = self::part_row( (string) $current['meeting_part_id'] );
		$week_id = (string) $part['meeting_week_id'];
		self::with_week_revision(
			$week_id,
			'before_clear',
			static function () use ( $id ): void {
				self::delete_assignment( $id );
			}
		);
	}

	/**
	 * Set one assignment slot while preserving the affected week's prior state.
	 *
	 * @param array<string,mixed>      $input   Slot fields.
	 * @param array<string,mixed>|null $receipt Receives the undo checkpoint; see with_week_revision().
	 * @return array<string,mixed>|null Shaped assignment, or null after clearing.
	 */
	public static function revisioned_set_assignment_slot( array $input, ?array &$receipt = null ): ?array {
		return self::revisioned_set_assignment_slot_authorized( $input, true, $receipt );
	}

	/**
	 * Clear one assignment slot for an already authenticated signed mobile route.
	 *
	 * The mobile trust boundary authenticates the issuing WordPress session,
	 * current meeting-program capability, fixed device scope, request signature,
	 * timestamp, and nonce before reaching this method. The ordinary WordPress
	 * mutation path above still requires its current browser cookie.
	 *
	 * @param array<string,mixed>      $input   Mobile slot fields.
	 * @param array<string,mixed>|null $receipt Receives the undo checkpoint; see with_week_revision().
	 * @return null
	 * @throws Domain_Error When a non-clear request reaches this narrow entry point.
	 * @throws \RuntimeException When a clear unexpectedly produces an assignment.
	 */
	public static function revisioned_clear_mobile_assignment_slot( array $input, ?array &$receipt = null ): null {
		$participant = $input['participantId'] ?? null;
		if ( null !== $participant && '' !== $participant ) {
			throw new Domain_Error( 'The mobile clear path cannot assign a participant.', 400, 'participant_not_allowed' );
		}
		$result = self::revisioned_set_assignment_slot_authorized( $input, false, $receipt );
		if ( null !== $result ) {
			throw new \RuntimeException( 'The mobile clear path returned an assignment unexpectedly.' );
		}
		return null;
	}

	/**
	 * Preserve one slot revision with an explicit transport-session policy.
	 *
	 * @param array<string,mixed>      $input                   Slot fields.
	 * @param bool                     $require_browser_session Whether a clear must prove the WordPress cookie session.
	 * @param array<string,mixed>|null $receipt                 Receives the undo checkpoint; see with_week_revision().
	 * @return array<string,mixed>|null Shaped assignment, or null after clearing.
	 */
	private static function revisioned_set_assignment_slot_authorized( array $input, bool $require_browser_session, ?array &$receipt = null ): ?array {
		$part_id        = Input::id( $input['meetingPartId'] ?? '', 'meetingPartId' );
		$role           = Input::enum( $input['role'] ?? '', self::ROLES, 'role' );
		$classroom      = self::normalize_classroom( $input['classroom'] ?? null );
		$part           = self::part_row( $part_id );
		$week_id        = (string) $part['meeting_week_id'];
		$participant    = $input['participantId'] ?? null;
		$participant_id = null === $participant || '' === $participant
			? null
			: Input::id( $participant, 'participantId' );
		return self::with_week_revision(
			$week_id,
			static function ( array $state ) use ( $part_id, $role, $classroom, $participant_id ): string {
				if ( null === $participant_id ) {
					return 'before_clear';
				}
				foreach ( $state['assignments'] as $assignment ) {
					if (
						(string) ( $assignment['meeting_part_id'] ?? '' ) === $part_id
						&& (string) ( $assignment['classroom'] ?? 'main' ) === $classroom
						&& (string) ( $assignment['role'] ?? '' ) === $role
					) {
						return 'before_reassign';
					}
				}
				return 'before_assign';
			},
			static fn(): ?array => self::set_assignment_slot_authorized( $input, $require_browser_session ),
			null === $participant_id ? array() : array( $participant_id ),
			$receipt
		);
	}

	/**
	 * Auto-fill one week while preserving its prior assignment state.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @return array<string,mixed> Assignment and skip counts.
	 */
	public static function revisioned_auto_assign( string $week_id ): array {
		return self::revisioned_auto_assign_with_history( $week_id, null );
	}

	/**
	 * Auto-fill one week while preserving its prior assignment state, optionally
	 * reusing preloaded week-history metadata from an outer month transaction.
	 *
	 * @param string     $week_id      Meeting-week identifier.
	 * @param array|null $week_history Optional preloaded week-history context for the target year.
	 * @phpstan-param array{year:int,candidateRows:list<array<string,mixed>>,operationalWeeks:list<array<string,mixed>>,cancelledDates:array<string,bool>,circuitVisitIds:array<string,string>,operationalIds:array<string,bool>,inactiveRecencyWeekIds:array{cancelledIds:list<string>,circuitIds:list<string>}}|null $week_history
	 * @return array<string,mixed> Assignment and skip counts.
	 */
	private static function revisioned_auto_assign_with_history( string $week_id, ?array $week_history = null ): array {
		$week_id = Input::id( $week_id, 'weekId' );
		return self::with_week_revision(
			$week_id,
			'before_auto_fill',
			static fn(): array => self::auto_assign_with_history( $week_id, $week_history ),
			static function (): array {
				$groups = self::lock_schedule_groups_for_auto_assign();
				return self::auto_assign_participant_ids( $groups );
			}
		);
	}

	/**
	 * Sort meeting-week rows by their resolved calendar start date.
	 *
	 * @param array<int,array<string,mixed>> $rows Meeting-week rows.
	 * @return list<array<string,mixed>> Chronologically sorted rows.
	 */
	public static function sort_week_rows( array $rows ): array {
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$date_order = strcmp( self::week_sort_key( $a ), self::week_sort_key( $b ) );
				return 0 !== $date_order ? $date_order : strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
			}
		);
		return $rows;
	}

	/**
	 * Return one meeting week with scoped assignments grouped under its parts.
	 *
	 * @param string $id Meeting-week identifier.
	 *
	 * @return array<string,mixed> Shaped meeting week and its parts.
	 * @throws Domain_Error When the meeting week does not exist.
	 * @throws \RuntimeException When event or circuit-program state cannot be read or projected safely.
	 */
	public static function week( string $id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$id           = Input::id( $id );
		$weeks        = Tables::name( 'meeting_weeks' );
		$parts        = Tables::name( 'meeting_parts' );
		$assignments  = Tables::name( 'assignments' );
		$participants = Tables::name( 'participants' );
		$groups       = Security::current_user_groups();
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_meeting_program' );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $weeks, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Week not found.', 404, 'not_found' );
		}
		$part_rows       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY part_number, id', $parts, $id ), ARRAY_A );
		$assignment_rows = array();
		if ( array() !== $groups ) {
			$group_in        = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
			$args            = array_merge( array( $assignments, $parts, $participants, $id ), $groups );
			$assignment_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT a.*, p.first_name, p.last_name, p.gender, p.group_id current_group_id FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id INNER JOIN %i p ON p.id = a.participant_id WHERE mp.meeting_week_id = %s AND a.group_id IN ($group_in) ORDER BY a.created_at",
					...$args
				),
				ARRAY_A
			);
		}
		$connected_participants = self::connected_participant_map( is_array( $assignment_rows ) ? $assignment_rows : array() );
		$by_part                = array();
		foreach ( is_array( $assignment_rows ) ? $assignment_rows : array() as $assignment ) {
			$shaped = self::shape_assignment( $assignment );
			if ( is_array( $shaped['participant'] ?? null ) ) {
				$shaped['participant']['hasMobileApp'] = isset( $connected_participants[ (string) $assignment['participant_id'] ] );
			}
			$by_part[ $assignment['meeting_part_id'] ][] = $shaped;
		}
		$out                               = self::shape_weeks_with_cancellation( array( $row ) )[0];
		$out['parts']                      = array_map(
			static function ( array $part ) use ( $by_part ): array {
				$shaped                = self::shape_part( $part );
				$shaped['assignments'] = $by_part[ $part['id'] ] ?? array();
				return $shaped;
			},
			is_array( $part_rows ) ? $part_rows : array()
		);
		$out['circuitVisitProgramInvalid'] = false;
		$out['circuitVisitProgramError']   = null;
		$out['dormantCircuitAssignments']  = array();
		try {
			$dormant_circuit_assignments = array();
			if ( $out['circuitVisit'] ) {
				foreach ( $out['parts'] as $part ) {
					if ( 'cbs' !== ( $part['partType'] ?? null ) ) {
						continue;
					}
					foreach ( is_array( $part['assignments'] ?? null ) ? $part['assignments'] : array() as $assignment ) {
						$dormant_circuit_assignments[] = array(
							'part'       => array(
								'id'    => (string) ( $part['id'] ?? '' ),
								'title' => (string) ( $part['title'] ?? 'Congregation Bible Study' ),
							),
							'role'       => (string) ( $assignment['role'] ?? '' ),
							'assignment' => $assignment,
						);
					}
				}
			}
			$out['parts']                     = self::project_circuit_visit_parts(
				$out['parts'],
				is_array( $out['circuitVisitProgram'] ?? null ) ? $out['circuitVisitProgram'] : null
			);
			$out['dormantCircuitAssignments'] = $dormant_circuit_assignments;
		} catch ( \RuntimeException $error ) {
			if ( ! $out['circuitVisit'] ) {
				throw $error;
			}
			// Keep the administrative repair surface accessible while every
			// publication path continues to fail closed on the malformed template.
			$out['circuitVisitProgramInvalid'] = true;
			$out['circuitVisitProgramError']   = $error->getMessage();
		}
		$previous_month                = self::previous_month_activity( $row, $groups );
		$out['prevMonth']              = $previous_month['period'];
		$out['prevMonthByParticipant'] = $previous_month['byParticipant'];
		$out['classroomCount']         = Settings::classroom_count();
		return $out;
	}

	/**
	 * Create a meeting week.
	 *
	 * @param array<string,mixed> $input Candidate meeting-week fields.
	 *
	 * @return array<string,mixed> Shaped meeting week.
	 */
	public static function create_week( array $input ): array {
		global $wpdb;
		$id   = Input::uuid();
		$data = array(
			'id'            => $id,
			'week_date'     => Input::text( $input['weekDate'] ?? '', 80, 'weekDate', true ),
			'bible_reading' => Input::text( $input['bibleReading'] ?? '', 200, 'bibleReading', true ),
			'month'         => Input::integer( $input['month'] ?? 0, 1, 12, 'month' ),
			'year'          => Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' ),
			'created_at'    => Input::now(),
			'updated_at'    => Input::now(),
		);
		$data = self::normalize_week_storage_period( $data );
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $data, $id ): array {
				self::assert_active_week_period( $data );
				self::assert_active_support_roster_period( $data );
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $data, $id ): array {
						Db::transaction(
							static function () use ( $wpdb, $data ): void {
								$week_rows = self::locked_week_date_rows( (int) $data['year'] );
								self::assert_unique_resolved_week_dates( $data, $week_rows );
								Db::assert_write( $wpdb->insert( Tables::name( 'meeting_weeks' ), $data ) );
							}
						);
						Security::audit( 'schedule.week.create', 'meeting_week', $id );
						return self::week( $id );
					}
				);
			}
		);
	}

	/**
	 * Update a meeting week.
	 *
	 * @param string              $id    Meeting-week identifier.
	 * @param array<string,mixed> $input Candidate meeting-week fields.
	 *
	 * @return array<string,mixed> Shaped meeting week.
	 */
	public static function update_week( string $id, array $input ): array {
		global $wpdb;
		$id   = Input::id( $id );
		$data = array( 'updated_at' => Input::now() );
		if ( array_key_exists( 'weekDate', $input ) ) {
			$data['week_date'] = Input::text( $input['weekDate'], 80, 'weekDate', true );
		}
		if ( array_key_exists( 'bibleReading', $input ) ) {
			$data['bible_reading'] = Input::text( $input['bibleReading'], 200, 'bibleReading', true );
		}
		if ( array_key_exists( 'month', $input ) ) {
			$data['month'] = Input::integer( $input['month'], 1, 12, 'month' );
		}
		if ( array_key_exists( 'year', $input ) ) {
			$data['year'] = Input::integer( $input['year'], 2000, 2200, 'year' );
		}
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $id, $data ): array {
				$current_preview     = self::week_row( $id );
				$prospective_preview = self::normalize_week_storage_period( array_replace( $current_preview, $data ) );
				$data['month']       = $prospective_preview['month'];
				$data['year']        = $prospective_preview['year'];
				self::assert_active_week_period( $current_preview );
				self::assert_active_week_period( $prospective_preview );
				self::assert_active_support_roster_period( $current_preview );
				self::assert_active_support_roster_period( $prospective_preview );
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $id, $data ): array {
						Db::transaction(
							static function () use ( $wpdb, $id, $data ): void {
								$current = self::week_row( $id, true );
								self::assert_affected_assignment_ownership_scope( $id );
								$prospective = array_replace( $current, $data );
								$week_rows   = self::locked_week_date_rows( (int) $prospective['year'] );
								self::assert_resolved_week_date( $prospective );
								self::assert_unique_resolved_week_dates( $prospective, $week_rows );
								self::assert_week_date_mutation_compatible( $current, $prospective );
								$old_dates = self::operational_week_dates( $current );
								Db::assert_write( $wpdb->update( Tables::name( 'meeting_weeks' ), $data, array( 'id' => $id ) ) );
								$new_dates     = self::operational_week_dates( $prospective );
								$notify_events = self::week_notification_events_for_move( $id, $old_dates, $new_dates );
								if ( array() !== $notify_events ) {
									Db::after_commit(
										static function () use ( $notify_events ): void {
											Notifications::record_assignment_events( $notify_events );
										}
									);
								}
							}
						);
						Security::audit( 'schedule.week.update', 'meeting_week', $id );
						return self::week( $id );
					}
				);
			}
		);
	}

	/**
	 * Delete a meeting week and its dependent operational records.
	 *
	 * @param string $id Meeting-week identifier.
	 */
	public static function delete_week( string $id ): void {
		global $wpdb;
		$id = Input::id( $id );
		self::with_schedule_write_lock(
			static function () use ( $wpdb, $id ): void {
				$week = self::week_row( $id );
				self::assert_active_week_period( $week );
				self::assert_active_support_roster_period( $week );
				Security::require_browser_session();
				\CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $id ): void {
						Db::transaction(
							static function () use ( $wpdb, $id ): void {
								$week_row = self::week_row( $id, true );
								self::assert_affected_assignment_ownership_scope( $id );
								$parts                    = Tables::name( 'meeting_parts' );
								$assignments              = Tables::name( 'assignments' );
								$affected_participant_ids = self::lock_week_assignment_participants( $id );
								$notify_events            = self::week_notification_events_for_removal( $id, self::operational_week_dates( $week_row ) );
								self::delete_week_revisions( $id );
								Db::assert_write( $wpdb->query( $wpdb->prepare( 'DELETE a FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s', $assignments, $parts, $id ) ), 'Meeting assignments could not be removed.' );
								Db::assert_write( $wpdb->delete( Tables::name( 'support_assignments' ), array( 'meeting_week_id' => $id ), array( '%s' ) ), 'Support assignments could not be removed.' );
								Db::assert_write( $wpdb->delete( $parts, array( 'meeting_week_id' => $id ), array( '%s' ) ), 'Meeting parts could not be removed.' );
								Db::assert_write( $wpdb->delete( Tables::name( 'meeting_weeks' ), array( 'id' => $id ), array( '%s' ) ) );
								self::recompute_last_assigned_batch( $affected_participant_ids );
								if ( array() !== $notify_events ) {
									Db::after_commit(
										static function () use ( $notify_events ): void {
											Notifications::record_assignment_events( $notify_events );
										}
									);
								}
							}
						);
						Security::audit( 'schedule.week.delete', 'meeting_week', $id );
					}
				);
			}
		);
	}

	/**
	 * Create a meeting part.
	 *
	 * @param array<string,mixed> $input Candidate meeting-part fields.
	 *
	 * @return array<string,mixed> Shaped meeting part.
	 */
	public static function create_part( array $input ): array {
		global $wpdb;
		$week_id = Input::id( $input['meetingWeekId'] ?? '', 'meetingWeekId' );
		$id      = Input::uuid();
		$data    = self::part_values( $input, true );
		$data   += array(
			'id'              => $id,
			'meeting_week_id' => $week_id,
			'created_at'      => Input::now(),
			'updated_at'      => Input::now(),
		);
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $week_id, $data, $id ): array {
				$week = self::week_row( $week_id );
				self::assert_active_week_period( $week );
				Db::transaction(
					static function () use ( $wpdb, $week_id, $data ): void {
						$week = self::week_row( $week_id, true );
						self::assert_circuit_visit_reserved_part_creation_allowed( $data, $week );
						Db::assert_write( $wpdb->insert( Tables::name( 'meeting_parts' ), $data ) );
						if ( self::part_affects_chairman_cascade( $data ) ) {
							$chairman_id = self::chairman_for_week( $week_id );
							if ( null !== $chairman_id ) {
								$chairman = self::participant_row( $chairman_id, true );
								Security::require_group( (int) $chairman['group_id'], 'clm_manage_meeting_program' );
							}
							self::sync_chairman_cascades( $week_id, $chairman_id );
						}
					}
				);
				Security::audit( 'schedule.part.create', 'meeting_part', $id );
				return self::part( $id );
			}
		);
	}

	/**
	 * Return one meeting part.
	 *
	 * @param string $id Meeting-part identifier.
	 *
	 * @return array<string,mixed> Shaped meeting part.
	 */
	public static function part( string $id ): array {
		Security::require_cap( 'clm_manage_meeting_program' );
		return self::shape_part( self::part_row( $id ) );
	}

	/**
	 * Return scoped, privacy-minimized candidates for one assignment slot.
	 *
	 * @param string $id                          Meeting-part identifier.
	 * @param string $role                        Assignment role.
	 * @param bool   $include_same_week_conflicts Include otherwise-eligible candidates who need an explicit same-week override.
	 * @param string $classroom                   Classroom identifier (main, aux_1, aux_2).
	 *
	 * @return list<array{id:string,groupId:int,firstName:string,lastName:string,appointment:?string,sameWeekConflict:bool,sameWeekConflictToken:?string,workedPreviousWeek:bool,recommendationPercentage:int,lastAssignedDate:?string,lastAssignedForPartType:?string,lastPairedWithCounterpartDate:?string,counterpartPairCount:?int,counterpartName:?string,assignmentContext:array{currentWeek:list<array{title:string,role:string}>,previousWeek:list<array{title:string,role:string}>,nextWeek:list<array{title:string,role:string}>}}> Eligible candidates.
	 * @throws Domain_Error When the part, role, classroom, or group scope is invalid.
	 * @throws \RuntimeException When the complete candidate pool cannot be read.
	 */
	public static function eligible_candidates( string $id, string $role, bool $include_same_week_conflicts = false, string $classroom = 'main' ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$part      = self::part_row( $id );
		$role      = Input::enum( $role, self::ROLES, 'role' );
		$classroom = self::normalize_classroom( $classroom );
		if ( ! self::role_valid_for_part( $part, $role, $classroom ) ) {
			throw new Domain_Error( 'That role is not valid for this meeting part.' );
		}
		if ( ! in_array( $classroom, self::active_classrooms(), true ) ) {
			throw new Domain_Error( 'That classroom is not active in congregation settings.', 400, 'invalid_classroom' );
		}

		$groups = Security::current_user_groups();
		if ( array() === $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_meeting_program' );
		}
		$week = self::week_row( (string) $part['meeting_week_id'] );
		self::assert_week_accepts_assignment( $week );
		self::assert_part_accepts_assignment( $part, $week );

		$group_in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args     = array_merge( array( Tables::name( 'participants' ) ), $groups );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT * FROM %i WHERE active = 1 AND group_id IN ($group_in) ORDER BY last_name,first_name,id LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Eligible schedule participants could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The eligible schedule-participant pool is too large to evaluate safely.' );
		}
		$history           = self::assignment_history( $week );
		$context           = self::week_assignment_context( (string) $part['meeting_week_id'], null, $week );
		$support           = self::support_participants( (string) $part['meeting_week_id'] );
		$current           = self::assignment_slot_row( $id, $role, false, $classroom );
		$counterpart_role  = self::counterpart_role( $part, $role );
		$counterpart       = null === $counterpart_role ? null : self::assignment_slot_row( $id, $counterpart_role, false, $classroom );
		$counterpart_id    = is_array( $counterpart ) ? (string) $counterpart['participant_id'] : '';
		$operational_state = self::operational_week_state_for_rules( $week );
		// The partner is named only when this account may see that person here and they have not left.
		$counterpart_row  = '' === $counterpart_id ? null : ( array_column( $rows, null, 'id' )[ $counterpart_id ] ?? null );
		$counterpart_left = null !== $counterpart_row && ! empty( $counterpart_row['leave_date'] ) && (string) $counterpart_row['leave_date'] < Input::today();
		$counterpart_name = null === $counterpart_row || $counterpart_left ? '' : trim( (string) $counterpart_row['first_name'] . ' ' . (string) $counterpart_row['last_name'] );
		$out              = array();
		foreach ( $rows as $row ) {
			$participant = Participants::rules_row( $row );
			if (
				( is_array( $current ) && (string) $current['participant_id'] === (string) $participant['id'] )
				|| ( isset( $support[ $participant['id'] ] ) && self::is_primary_chairman_slot( $part, $role ) )
				|| ! self::eligible( $participant, $part, $role, $week, false, null, $history, $context, $include_same_week_conflicts, $operational_state, null, $classroom )
			) {
				continue;
			}
			$same_week_conflict = self::candidate_has_weekly_role_conflict( $participant, $part, $role, $context );
			$last_assigned      = array_key_exists( (string) $participant['id'], $history['lastAssigned'] )
				? $history['lastAssigned'][ (string) $participant['id'] ]
				: ( $participant['last_assigned_date'] ?? null );
			$recency_key        = self::part_recency_key( (string) $participant['id'], (string) $part['part_type'], (string) $part['section'], $role );
			$pairing            = '' === $counterpart_id ? null : self::pairing( $history, (string) $participant['id'], $counterpart_id );
			$out[]              = array(
				'id'                            => (string) $participant['id'],
				'groupId'                       => (int) $participant['group_id'],
				'firstName'                     => (string) $participant['first_name'],
				'lastName'                      => (string) $participant['last_name'],
				'appointment'                   => ! empty( $participant['is_elder'] )
					? 'elder'
					: ( ! empty( $participant['is_ministerial_servant'] ) ? 'ministerialServant' : null ),
				'sameWeekConflict'              => $same_week_conflict,
				'sameWeekConflictToken'         => $same_week_conflict
					? self::same_week_conflict_token( $history, $participant, $part, $role )
					: null,
				'workedPreviousWeek'            => isset( $history['previousWeek'][ $participant['id'] ] ),
				'recommendationPercentage'      => (int) ( $participant['recommendation_percentage'] ?? 100 ),
				'lastAssignedDate'              => empty( $last_assigned ) ? null : (string) $last_assigned,
				'lastAssignedForPartType'       => $history['partLastAssigned'][ $recency_key ] ?? null,
				'lastPairedWithCounterpartDate' => $pairing['lastDate'] ?? null,
				'counterpartPairCount'          => $pairing['count'] ?? null,
				'counterpartName'               => '' === $counterpart_name ? null : $counterpart_name,
				'assignmentContext'             => self::assignment_context_for_candidate( $history, (string) $participant['id'] ),
			);
		}
		usort( $out, array( self::class, 'compare_eligible_candidates' ) );
		return $out;
	}

	/**
	 * Match the local tool's manual-candidate order.
	 *
	 * Full-frequency participants appear first, then the least recently assigned
	 * person within that frequency. Names provide a stable final tie-breaker.
	 *
	 * @param array<string,mixed> $left  First candidate.
	 * @param array<string,mixed> $right Second candidate.
	 */
	private static function compare_eligible_candidates( array $left, array $right ): int {
		$conflict = (int) ! empty( $left['sameWeekConflict'] ) <=> (int) ! empty( $right['sameWeekConflict'] );
		if ( 0 !== $conflict ) {
			return $conflict;
		}

		$frequency = (int) ( $right['recommendationPercentage'] ?? 100 ) <=> (int) ( $left['recommendationPercentage'] ?? 100 );
		if ( 0 !== $frequency ) {
			return $frequency;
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

		return strcasecmp(
			(string) ( $left['lastName'] ?? '' ) . "\0" . (string) ( $left['firstName'] ?? '' ) . "\0" . (string) ( $left['id'] ?? '' ),
			(string) ( $right['lastName'] ?? '' ) . "\0" . (string) ( $right['firstName'] ?? '' ) . "\0" . (string) ( $right['id'] ?? '' )
		);
	}

	/**
	 * Update a meeting part.
	 *
	 * @param string              $id    Meeting-part identifier.
	 * @param array<string,mixed> $input Candidate meeting-part fields.
	 *
	 * @return array<string,mixed> Shaped meeting part.
	 */
	public static function update_part( string $id, array $input ): array {
		global $wpdb;
		$id                 = Input::id( $id );
		$data               = self::part_values( $input, false );
		$data['updated_at'] = Input::now();
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $id, $data ): array {
				$part_snapshot = self::part_row( $id );
				$week_id       = (string) $part_snapshot['meeting_week_id'];
				$week          = self::week_row( $week_id );
				self::assert_active_week_period( $week );
				Db::transaction(
					static function () use ( $wpdb, $id, $week_id, $data ): void {
						$week = self::week_row( $week_id, true );
						$part = self::part_row( $id, true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						self::assert_circuit_visit_part_mutable( $part, $week );
						self::assert_affected_assignment_ownership_scope( $week_id, $id );
						$updated_part = array_replace( $part, $data );
						if ( ! self::is_student_classroom_part( $updated_part ) && null !== ( $updated_part['study_point'] ?? null ) ) {
							$data['study_point'] = null;
						}
						if ( 'livingVideo' === ( $updated_part['part_type'] ?? null ) && 'living' !== ( $updated_part['section'] ?? null ) ) {
							throw new Domain_Error( 'Video parts belong in Living as Christians.', 400, 'video_section_required' );
						}
						self::assert_circuit_visit_reserved_part_creation_allowed( $updated_part, $week, $part );
						$shape_changed   = self::part_assignment_shape_changed( $part, $data );
						$sync_chairman   = self::part_affects_chairman_cascade( $part ) || self::part_affects_chairman_cascade( $updated_part );
						$chairman_id     = $sync_chairman ? self::chairman_for_week( $week_id ) : null;
						$assignment_rows = $shape_changed ? self::part_assignment_participant_rows( $id, false ) : array();
						$participant_ids = array_column( $assignment_rows, 'participant_id' );
						if ( null !== $chairman_id ) {
							$participant_ids[] = $chairman_id;
						}
						$participant_ids = array_values( array_unique( array_map( 'strval', $participant_ids ) ) );
						sort( $participant_ids, SORT_STRING );
						foreach ( $participant_ids as $participant_id ) {
							$participant = self::participant_row( $participant_id, true );
							Security::require_group( (int) $participant['group_id'], 'clm_manage_meeting_program' );
						}

						if ( $shape_changed ) {
							$locked_assignment_rows = self::part_assignment_participant_rows( $id, true );
							self::assert_assignment_row_set_snapshot(
								$assignment_rows,
								$locked_assignment_rows,
								$participant_ids,
								'Meeting-part assignments changed while their participants were being locked. Reload and try again.'
							);
							$context        = self::week_assignment_context( $week_id, null, $week );
							$classification = self::classify_shape_change_assignments( $part, $locked_assignment_rows, $context['chairmanId'] );
							if ( array() !== $classification['blocking'] ) {
								throw new Domain_Error( 'Clear this part\'s assignments before changing its assignment rules.', 409, 'part_has_assignments' );
							}
							foreach ( $classification['derived'] as $assignment_id ) {
								Db::assert_write(
									$wpdb->delete( Tables::name( 'assignments' ), array( 'id' => $assignment_id ), array( '%s' ) ),
									'Derived chairman assignment could not be reconciled.'
								);
							}
						}
						Db::assert_write( $wpdb->update( Tables::name( 'meeting_parts' ), $data, array( 'id' => $id ) ) );
						if ( $sync_chairman ) {
							self::sync_chairman_cascades( $week_id, $chairman_id );
						}
					}
				);
				Security::audit( 'schedule.part.update', 'meeting_part', $id );
				return self::part( $id );
			}
		);
	}

	/**
	 * Delete a meeting part and its assignments.
	 *
	 * @param string $id Meeting-part identifier.
	 */
	public static function delete_part( string $id ): void {
		global $wpdb;
		$id = Input::id( $id );
		self::with_schedule_write_lock(
			static function () use ( $wpdb, $id ): void {
				$part_snapshot = self::part_row( $id );
				$week_id       = (string) $part_snapshot['meeting_week_id'];
				$week          = self::week_row( $week_id );
				self::assert_active_week_period( $week );
				Security::require_browser_session();
				Db::transaction(
					static function () use ( $wpdb, $id, $week_id ): void {
						$week = self::week_row( $week_id, true );
						$part = self::part_row( $id, true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						self::assert_circuit_visit_part_mutable( $part, $week );
						self::assert_affected_assignment_ownership_scope( $week_id, $id );
						$affected_participant_ids = self::lock_part_assignment_participants( $id );
						$part_assignments         = self::part_assignment_participant_rows( $id, true );
						$week_dates               = self::operational_week_dates( $week );
						$notify_events            = array();
						if ( ! $week_dates['cancelled'] && '' !== $week_dates['meeting'] ) {
							foreach ( $part_assignments as $pa ) {
								$pa_role = (string) ( $pa['role'] ?? '' );
								$pa_pid  = (string) ( $pa['participant_id'] ?? '' );
								if ( '' === $pa_pid || ! empty( $pa['is_draft'] ) || self::is_derived_chairman_slot( (string) ( $part['part_type'] ?? '' ), $pa_role ) ) {
									continue;
								}
								$notify_events[] = array(
									'recipientId'    => $pa_pid,
									'kind'           => 'assignment_removed',
									'category'       => 'midweek_part',
									'label'          => self::midweek_notification_label( $part, $pa_role, self::normalize_classroom( $pa['classroom'] ?? 'main' ) ),
									'occurrenceDate' => $week_dates['meeting'],
									'previousDate'   => null,
								);
							}
						}
						Db::assert_write( $wpdb->delete( Tables::name( 'assignments' ), array( 'meeting_part_id' => $id ), array( '%s' ) ), 'Part assignments could not be removed.' );
						Db::assert_write( $wpdb->delete( Tables::name( 'meeting_parts' ), array( 'id' => $id ), array( '%s' ) ) );
						if ( 'chairman' === $part['part_type'] ) {
							self::sync_chairman_cascades( $week_id, self::chairman_for_week( $week_id ) );
						}
						self::recompute_last_assigned_batch( $affected_participant_ids );
						if ( array() !== $notify_events ) {
							Db::after_commit(
								static function () use ( $notify_events ): void {
									Notifications::record_assignment_events( $notify_events );
								}
							);
						}
					}
				);
				Security::audit( 'schedule.part.delete', 'meeting_part', $id );
			}
		);
	}

	/**
	 * Create a participant assignment for a meeting part.
	 *
	 * @param array<string,mixed> $input Candidate assignment fields.
	 *
	 * @return array<string,mixed> Shaped assignment record.
	 * @throws Domain_Error When the role or participant is ineligible.
	 */
	public static function create_assignment( array $input ): array {
		global $wpdb;
		$part_id                  = Input::id( $input['meetingPartId'] ?? '', 'meetingPartId' );
		$participant_id           = Input::id( $input['participantId'] ?? '', 'participantId' );
		$role                     = Input::enum( $input['role'] ?? '', self::ROLES, 'role' );
		$classroom                = self::normalize_classroom( $input['classroom'] ?? null );
		$allow_same_week_conflict = array_key_exists( 'allowSameWeekConflict', $input )
			? Input::boolean( $input['allowSameWeekConflict'], 'allowSameWeekConflict' )
			: false;
		$expected_conflict_token  = self::expected_same_week_conflict_token( $input, $allow_same_week_conflict );
		$id                       = Input::uuid();
		$same_week_override_used  = false;
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $part_id, $participant_id, $role, $classroom, $allow_same_week_conflict, $expected_conflict_token, $id, &$same_week_override_used ): array {
				$part_snapshot     = self::part_row( $part_id );
				$week_id           = (string) $part_snapshot['meeting_week_id'];
				$week_snapshot     = self::week_row( $week_id );
				$participant_group = 0;
				self::assert_active_week_period( $week_snapshot );
				Db::transaction(
					static function () use ( $wpdb, $id, $part_id, $participant_id, $role, $classroom, $allow_same_week_conflict, $expected_conflict_token, $week_id, &$participant_group, &$same_week_override_used ): void {
						$week = self::week_row( $week_id, true );
						self::assert_week_accepts_assignment( $week );
						$part = self::part_row( $part_id, true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						self::assert_part_accepts_assignment( $part, $week );
						if ( ! self::role_valid_for_part( $part, $role, $classroom ) ) {
							throw new Domain_Error( 'That role is not valid for this meeting part.' );
						}
						if ( ! in_array( $classroom, self::active_classrooms(), true ) ) {
							throw new Domain_Error( 'That classroom is not active in congregation settings.', 400, 'invalid_classroom' );
						}
						self::assert_assignment_slot_mutable( $part, $role );
						$participant       = self::participant_row( $participant_id, true );
						$participant_group = (int) $participant['group_id'];
						Security::require_group( $participant_group, 'clm_manage_meeting_program' );
						if ( self::is_primary_chairman_slot( $part, $role ) && self::has_support_duty( $participant_id, $week_id ) ) {
							throw new Domain_Error( 'A support assignee cannot also serve as meeting chairman that week.', 409, 'support_conflict' );
						}
						$history = self::assignment_history( $week );
						$context = self::week_assignment_context( $week_id, null, $week );
						if ( null !== $expected_conflict_token ) {
							self::assert_same_week_conflict_state( $expected_conflict_token, $history, $participant, $part, $role );
						}
						if ( ! self::eligible( $participant, $part, $role, $week, false, null, $history, $context, $allow_same_week_conflict, null, null, $classroom ) ) {
							if ( self::candidate_has_prohibited_same_week_conflict( $participant, $part, $role, $context, $classroom ) ) {
								self::throw_prohibited_same_week_conflict( $participant, $part, $role, $context, $classroom );
							}
							throw new Domain_Error( 'Participant is not eligible or available for this slot.', 409, 'not_eligible' );
						}
						$same_week_override_used = $allow_same_week_conflict
							&& self::candidate_has_weekly_role_conflict( $participant, $part, $role, $context );
						$is_draft                = self::waits_in_week( $week );
						Db::assert_write(
							$wpdb->insert(
								Tables::name( 'assignments' ),
								array(
									'id'              => $id,
									'meeting_part_id' => $part_id,
									'participant_id'  => $participant_id,
									'group_id'        => $participant_group,
									'classroom'       => $classroom,
									'role'            => $role,
									'same_week_conflict_override' => (int) $same_week_override_used,
									'is_draft'        => (int) $is_draft,
									'created_at'      => Input::now(),
								)
							)
						);
						Db::assert_write(
							$wpdb->update( Tables::name( 'participants' ), array( 'last_assigned_date' => Input::now() ), array( 'id' => $participant_id ) ),
							'Participant assignment cache could not be updated.'
						);
						if ( self::is_primary_chairman_slot( $part, $role ) ) {
							self::sync_chairman_cascades( $week_id, self::chairman_for_week( $week_id ) );
						}
						$week_dates = self::operational_week_dates( $week );
						if ( ! $is_draft && ! $week_dates['cancelled'] && '' !== $week_dates['meeting'] && ! self::is_derived_chairman_slot( (string) ( $part['part_type'] ?? '' ), $role ) ) {
							$notify_events = array(
								array(
									'recipientId'    => $participant_id,
									'kind'           => 'assignment_assigned',
									'category'       => 'midweek_part',
									'label'          => self::midweek_notification_label( $part, $role, $classroom ),
									'occurrenceDate' => $week_dates['meeting'],
									'previousDate'   => null,
								),
							);
							Db::after_commit(
								static function () use ( $notify_events ): void {
									Notifications::record_assignment_events( $notify_events );
								}
							);
						}
						if ( $same_week_override_used ) {
							Security::require_audit(
								'schedule.assignment.create',
								'assignment',
								$id,
								$participant_group,
								'success',
								array( 'same_week_conflict_override' => true )
							);
						}
					}
				);
				if ( ! $same_week_override_used ) {
					Security::audit( 'schedule.assignment.create', 'assignment', $id, $participant_group );
				}
				return self::assignment( $id );
			}
		);
	}

	/**
	 * Return one group-scoped assignment.
	 *
	 * @param string $id Assignment identifier.
	 *
	 * @return array<string,mixed> Shaped assignment record.
	 * @throws Domain_Error When the assignment does not exist.
	 */
	public static function assignment( string $id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$id  = Input::id( $id );
		$a   = Tables::name( 'assignments' );
		$p   = Tables::name( 'participants' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT a.*, p.first_name, p.last_name, p.gender, p.group_id current_group_id FROM %i a INNER JOIN %i p ON p.id = a.participant_id WHERE a.id = %s',
				$a,
				$p,
				$id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			throw new Domain_Error( 'Assignment not found.', 404, 'not_found' );
		}
		Security::require_group( (int) $row['group_id'], 'clm_manage_meeting_program' );
		return self::shape_assignment( $row );
	}

	/**
	 * Replace the participant assigned to an existing slot.
	 *
	 * @param string              $id    Assignment identifier.
	 * @param array<string,mixed> $input Candidate assignment fields.
	 *
	 * @return array<string,mixed> Shaped assignment record.
	 */
	public static function update_assignment( string $id, array $input ): array {
		global $wpdb;
		$id = Input::id( $id );
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $id, $input ): array {
				$current                  = self::assignment_row( $id );
				$participant_id           = Input::id( $input['participantId'] ?? $current['participant_id'], 'participantId' );
				$allow_same_week_conflict = array_key_exists( 'allowSameWeekConflict', $input )
					? Input::boolean( $input['allowSameWeekConflict'], 'allowSameWeekConflict' )
					: false;
				$expected_conflict_token  = self::expected_same_week_conflict_token( $input, $allow_same_week_conflict );
				$part_snapshot            = self::part_row( (string) $current['meeting_part_id'] );
				$week_id                  = (string) $part_snapshot['meeting_week_id'];
				$week_snapshot            = self::week_row( $week_id );
				$assignment_group         = 0;
				$same_week_override_used  = false;
				self::assert_active_week_period( $week_snapshot );
				Db::transaction(
					static function () use ( $wpdb, $id, $participant_id, $allow_same_week_conflict, $expected_conflict_token, $current, $week_id, &$assignment_group, &$same_week_override_used ): void {
						$week = self::week_row( $week_id, true );
						self::assert_week_accepts_assignment( $week );
						$part = self::part_row( (string) $current['meeting_part_id'], true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						self::assert_part_accepts_assignment( $part, $week );

						$participant_ids = array_values( array_unique( array( (string) $current['participant_id'], $participant_id ) ) );
						sort( $participant_ids, SORT_STRING );
						$locked_participants = array();
						foreach ( $participant_ids as $locked_participant_id ) {
							$locked_participants[ $locked_participant_id ] = self::participant_row( $locked_participant_id, true );
						}

						$locked = self::assignment_row( $id, true );
						self::assert_assignment_snapshot( $current, $locked );
						$locked_classroom = self::normalize_classroom( $locked['classroom'] ?? 'main' );
						if ( ! self::role_valid_for_part( $part, (string) $locked['role'], $locked_classroom ) ) {
							throw new Domain_Error( 'That role is not valid for this meeting part.' );
						}
						self::assert_assignment_slot_mutable( $part, (string) $locked['role'] );

						Security::require_group( self::stored_assignment_group_id( $locked ), 'clm_manage_meeting_program' );
						$participant               = $locked_participants[ $participant_id ];
						$current_participant_group = (int) $participant['group_id'];
						Security::require_group( $current_participant_group, 'clm_manage_meeting_program' );
						$assignment_group = $participant_id === (string) $locked['participant_id']
							? self::stored_assignment_group_id( $locked )
							: $current_participant_group;
						if ( self::is_primary_chairman_slot( $part, (string) $locked['role'] ) && self::has_support_duty( $participant_id, $week_id ) ) {
							throw new Domain_Error( 'A support assignee cannot also serve as meeting chairman that week.', 409, 'support_conflict' );
						}
						$history = self::assignment_history( $week );
						$context = self::week_assignment_context( $week_id, $id, $week );
						if ( null !== $expected_conflict_token ) {
							self::assert_same_week_conflict_state( $expected_conflict_token, $history, $participant, $part, (string) $locked['role'] );
						}
						if ( ! self::eligible( $participant, $part, (string) $locked['role'], $week, false, $id, $history, $context, $allow_same_week_conflict, null, null, $locked_classroom ) ) {
							if ( self::candidate_has_prohibited_same_week_conflict( $participant, $part, (string) $locked['role'], $context, $locked_classroom ) ) {
								self::throw_prohibited_same_week_conflict( $participant, $part, (string) $locked['role'], $context, $locked_classroom );
							}
							throw new Domain_Error( 'Participant is not eligible or available for this slot.', 409, 'not_eligible' );
						}
						$same_week_override_used = $allow_same_week_conflict
							&& self::candidate_has_weekly_role_conflict( $participant, $part, (string) $locked['role'], $context );
						// The same person keeps his mark, and whoever takes the place of a name that waits goes on waiting.
						$was_draft = ! empty( $locked['is_draft'] );
						$is_draft  = $was_draft || ( (string) $locked['participant_id'] !== $participant_id && self::waits_in_week( $week ) );

						Db::assert_write(
							$wpdb->update(
								Tables::name( 'assignments' ),
								array(
									'participant_id' => $participant_id,
									'group_id'       => $assignment_group,
									'same_week_conflict_override' => (int) $same_week_override_used,
									'is_draft'       => (int) $is_draft,
									'updated_at'     => Input::now(),
								),
								array( 'id' => $id )
							)
						);
						Db::assert_write(
							$wpdb->update( Tables::name( 'participants' ), array( 'last_assigned_date' => Input::now() ), array( 'id' => $participant_id ) ),
							'Participant assignment cache could not be updated.'
						);
						if ( self::is_primary_chairman_slot( $part, (string) $locked['role'] ) ) {
							self::sync_chairman_cascades( $week_id, self::chairman_for_week( $week_id ) );
						}
						self::recompute_last_assigned( (string) $locked['participant_id'] );
						$old_pid = (string) $locked['participant_id'];
						$role    = (string) $locked['role'];
						if ( $old_pid !== $participant_id && ! self::is_derived_chairman_slot( (string) ( $part['part_type'] ?? '' ), $role ) ) {
							$week_dates = self::operational_week_dates( $week );
							if ( ! $week_dates['cancelled'] && '' !== $week_dates['meeting'] ) {
								$label         = self::midweek_notification_label( $part, $role, $locked_classroom );
								$notify_events = array();
								if ( ! $was_draft ) {
									$notify_events[] = array(
										'recipientId'    => $old_pid,
										'kind'           => 'assignment_removed',
										'category'       => 'midweek_part',
										'label'          => $label,
										'occurrenceDate' => $week_dates['meeting'],
										'previousDate'   => null,
									);
								}
								if ( ! $is_draft ) {
									$notify_events[] = array(
										'recipientId'    => $participant_id,
										'kind'           => 'assignment_assigned',
										'category'       => 'midweek_part',
										'label'          => $label,
										'occurrenceDate' => $week_dates['meeting'],
										'previousDate'   => null,
									);
								}
								if ( array() !== $notify_events ) {
									Db::after_commit(
										static function () use ( $notify_events ): void {
											Notifications::record_assignment_events( $notify_events );
										}
									);
								}
							}
						}
						if ( $same_week_override_used ) {
							Security::require_audit(
								'schedule.assignment.update',
								'assignment',
								$id,
								$assignment_group,
								'success',
								array( 'same_week_conflict_override' => true )
							);
						}
					}
				);
				if ( ! $same_week_override_used ) {
					Security::audit( 'schedule.assignment.update', 'assignment', $id, $assignment_group );
				}
				return self::assignment( $id );
			}
		);
	}

	/**
	 * Delete an assignment and recompute its participant cache.
	 *
	 * @param string $id Assignment identifier.
	 */
	public static function delete_assignment( string $id ): void {
		self::delete_assignment_authorized( $id, true );
	}

	/**
	 * Delete an assignment under an explicit transport-session policy.
	 *
	 * @param string $id                      Assignment identifier.
	 * @param bool   $require_browser_session Whether to require the current WordPress cookie.
	 */
	private static function delete_assignment_authorized( string $id, bool $require_browser_session ): void {
		global $wpdb;
		$id = Input::id( $id );
		self::with_schedule_write_lock(
			static function () use ( $wpdb, $id, $require_browser_session ): void {
				$row_snapshot  = self::assignment_row( $id );
				$part_snapshot = self::part_row( (string) $row_snapshot['meeting_part_id'] );
				$week_id       = (string) $part_snapshot['meeting_week_id'];
				$week_snapshot = self::week_row( $week_id );
				$group_id      = 0;
				self::assert_active_week_period( $week_snapshot );
				if ( $require_browser_session ) {
					Security::require_browser_session();
				}
				Db::transaction(
					static function () use ( $wpdb, $id, $row_snapshot, $week_id, &$group_id ): void {
						$week = self::week_row( $week_id, true );
						$part = self::part_row( (string) $row_snapshot['meeting_part_id'], true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						self::participant_row( (string) $row_snapshot['participant_id'], true );
						$group_id = self::stored_assignment_group_id( $row_snapshot );
						Security::require_group( $group_id, 'clm_manage_meeting_program' );
						$row = self::assignment_row( $id, true );
						self::assert_assignment_snapshot( $row_snapshot, $row );
						self::assert_assignment_slot_mutable( $part, (string) $row['role'] );
						Db::assert_write( $wpdb->delete( Tables::name( 'assignments' ), array( 'id' => $id ), array( '%s' ) ) );
						if ( self::is_primary_chairman_slot( $part, (string) $row['role'] ) ) {
							self::sync_chairman_cascades( $week_id, self::chairman_for_week( $week_id ) );
						}
						self::recompute_last_assigned( (string) $row['participant_id'] );
						$role = (string) $row['role'];
						if ( empty( $row['is_draft'] ) && ! self::is_derived_chairman_slot( (string) ( $part['part_type'] ?? '' ), $role ) ) {
							$week_dates = self::operational_week_dates( $week );
							if ( ! $week_dates['cancelled'] && '' !== $week_dates['meeting'] ) {
								$notify_events = array(
									array(
										'recipientId'    => (string) $row['participant_id'],
										'kind'           => 'assignment_removed',
										'category'       => 'midweek_part',
										'label'          => self::midweek_notification_label( $part, $role, self::normalize_classroom( $row['classroom'] ?? 'main' ) ),
										'occurrenceDate' => $week_dates['meeting'],
										'previousDate'   => null,
									),
								);
								Db::after_commit(
									static function () use ( $notify_events ): void {
										Notifications::record_assignment_events( $notify_events );
									}
								);
							}
						}
					}
				);
				Security::audit( 'schedule.assignment.delete', 'assignment', $id, $group_id );
			}
		);
	}

	/**
	 * Atomically create, replace, or clear one assignment slot.
	 *
	 * The meeting-week row is locked before inspecting the slot so a concurrent
	 * auto-assignment or manual request cannot invalidate the create/update choice.
	 *
	 * @param array<string,mixed> $input Candidate slot fields.
	 *
	 * @return array<string,mixed>|null Shaped assignment, or null after clearing.
	 */
	public static function set_assignment_slot( array $input ): ?array {
		return self::set_assignment_slot_authorized( $input, true );
	}

	/**
	 * Atomically set one slot under an explicit transport-session policy.
	 *
	 * @param array<string,mixed> $input                   Candidate slot fields.
	 * @param bool                $require_browser_session Whether a clear must prove the WordPress cookie session.
	 * @return array<string,mixed>|null Shaped assignment, or null after clearing.
	 */
	private static function set_assignment_slot_authorized( array $input, bool $require_browser_session ): ?array {
		$part_id                  = Input::id( $input['meetingPartId'] ?? '', 'meetingPartId' );
		$role                     = Input::enum( $input['role'] ?? '', self::ROLES, 'role' );
		$classroom                = self::normalize_classroom( $input['classroom'] ?? null );
		$participant              = $input['participantId'] ?? null;
		$participant_id           = null === $participant || '' === $participant
			? null
			: Input::id( $participant, 'participantId' );
		$has_expected_assignment  = array_key_exists( 'expectedAssignmentId', $input );
		$expected_assignment      = $input['expectedAssignmentId'] ?? null;
		$expected_assignment_id   = null === $expected_assignment || '' === $expected_assignment
			? null
			: Input::id( $expected_assignment, 'expectedAssignmentId' );
		$has_expected_participant = array_key_exists( 'expectedParticipantId', $input );
		$expected_participant     = $input['expectedParticipantId'] ?? null;
		$expected_participant_id  = null === $expected_participant || '' === $expected_participant
			? null
			: Input::id( $expected_participant, 'expectedParticipantId' );
		$allow_same_week_conflict = array_key_exists( 'allowSameWeekConflict', $input )
			? Input::boolean( $input['allowSameWeekConflict'], 'allowSameWeekConflict' )
			: false;
		$same_week_conflict_token = $input['sameWeekConflictToken'] ?? null;
		return self::with_schedule_write_lock(
			static function () use ( $part_id, $role, $classroom, $participant_id, $has_expected_assignment, $expected_assignment_id, $has_expected_participant, $expected_participant_id, $allow_same_week_conflict, $same_week_conflict_token, $require_browser_session ): ?array {
				$part_snapshot = self::part_row( $part_id );
				$week_id       = (string) $part_snapshot['meeting_week_id'];
				$week_snapshot = self::week_row( $week_id );
				self::assert_active_week_period( $week_snapshot );
				$row_snapshot = self::assignment_slot_row( $part_id, $role, false, $classroom );
				// A stored name can always be cleared, also when the part no longer has that role.
				$clears_stored = null === $participant_id && is_array( $row_snapshot );
				if ( ! $clears_stored && ! self::role_valid_for_part( $part_snapshot, $role, $classroom ) ) {
					throw new Domain_Error( 'That role is not valid for this meeting part.' );
				}
				self::assert_assignment_slot_mutable( $part_snapshot, $role );
				self::assert_expected_assignment_slot(
					$row_snapshot,
					$has_expected_assignment,
					$expected_assignment_id,
					$has_expected_participant,
					$expected_participant_id
				);
				return Db::transaction(
					static function () use ( $part_id, $role, $classroom, $participant_id, $week_id, $row_snapshot, $clears_stored, $has_expected_assignment, $expected_assignment_id, $has_expected_participant, $expected_participant_id, $allow_same_week_conflict, $same_week_conflict_token, $require_browser_session ): ?array {
						$week = self::week_row( $week_id, true );
						if ( null !== $participant_id ) {
							self::assert_week_accepts_assignment( $week );
						}
						$part = self::part_row( $part_id, true );
						if ( (string) $part['meeting_week_id'] !== $week_id ) {
							throw new Domain_Error( 'Meeting part changed while it was being edited. Reload and try again.', 409, 'stale_part' );
						}
						if ( null !== $participant_id ) {
							self::assert_part_accepts_assignment( $part, $week );
						}
						if ( ! $clears_stored && ! self::role_valid_for_part( $part, $role, $classroom ) ) {
							throw new Domain_Error( 'That role is not valid for this meeting part.' );
						}
						self::assert_assignment_slot_mutable( $part, $role );

						$participant_ids = array();
						if ( is_array( $row_snapshot ) ) {
							$participant_ids[] = (string) $row_snapshot['participant_id'];
						}
						if ( null !== $participant_id ) {
							$participant_ids[] = $participant_id;
						}
						$participant_ids = array_values( array_unique( $participant_ids ) );
						sort( $participant_ids, SORT_STRING );
						foreach ( $participant_ids as $locked_participant_id ) {
							self::participant_row( $locked_participant_id, true );
						}

						$row = self::assignment_slot_row( $part_id, $role, true, $classroom );
						self::assert_assignment_snapshot(
							$row_snapshot,
							$row,
							'Assignment changed while its participants were being locked. Reload and try again.'
						);
						self::assert_expected_assignment_slot(
							$row,
							$has_expected_assignment,
							$expected_assignment_id,
							$has_expected_participant,
							$expected_participant_id
						);

						if ( null === $participant_id ) {
							if ( is_array( $row ) ) {
								self::delete_assignment_authorized( (string) $row['id'], $require_browser_session );
							}
							return null;
						}
						if ( is_array( $row ) ) {
							return self::update_assignment(
								(string) $row['id'],
								array(
									'participantId' => $participant_id,
									'allowSameWeekConflict' => $allow_same_week_conflict,
									'sameWeekConflictToken' => $same_week_conflict_token,
								)
							);
						}
						return self::create_assignment(
							array(
								'meetingPartId'         => $part_id,
								'participantId'         => $participant_id,
								'classroom'             => $classroom,
								'role'                  => $role,
								'allowSameWeekConflict' => $allow_same_week_conflict,
								'sameWeekConflictToken' => $same_week_conflict_token,
							)
						);
					}
				);
			}
		);
	}

	/**
	 * Fill unassigned meeting slots using server-authoritative eligibility rules.
	 * What it chooses waits to be published, also in a published month.
	 *
	 * @param string $week_id Meeting-week identifier.
	 *
	 * @return array<string,mixed> Assignment and skip counts.
	 * @throws Domain_Error When the week or group scope is unavailable.
	 */
	public static function auto_assign( string $week_id ): array {
		return self::auto_assign_with_history( $week_id, null );
	}

	/**
	 * Fill unassigned meeting slots using server-authoritative eligibility rules,
	 * optionally reusing preloaded week-history metadata from an outer month transaction.
	 *
	 * @param string     $week_id      Meeting-week identifier.
	 * @param array|null $week_history Optional preloaded week-history context for the target year.
	 * @phpstan-param array{year:int,candidateRows:list<array<string,mixed>>,operationalWeeks:list<array<string,mixed>>,cancelledDates:array<string,bool>,circuitVisitIds:array<string,string>,operationalIds:array<string,bool>,inactiveRecencyWeekIds:array{cancelledIds:list<string>,circuitIds:list<string>}}|null $week_history
	 *
	 * @return array<string,mixed> Assignment and skip counts.
	 * @throws Domain_Error When the week or group scope is unavailable.
	 */
	private static function auto_assign_with_history( string $week_id, ?array $week_history = null ): array {
		global $wpdb;
		$week_id = Input::id( $week_id, 'weekId' );
		return self::with_schedule_write_lock(
			static function () use ( $wpdb, $week_id, $week_history ): array {
				$week_preview = self::week_row( $week_id );
				self::assert_active_week_period( $week_preview );
				$groups = self::require_schedule_groups();
				return Db::transaction(
					static function () use ( $wpdb, $week_id, $groups, $week_history ): array {
						$parts_table        = Tables::name( 'meeting_parts' );
						$assignments_table  = Tables::name( 'assignments' );
						$participants_table = Tables::name( 'participants' );
						$week               = self::week_row( $week_id, true );
						self::assert_resolved_week_date( $week );
						if ( self::week_is_cancelled( $week ) ) {
							return array(
								'assigned'             => 0,
								'skipped'              => 0,
								'consecutiveFallbacks' => 0,
								'skippedForEvent'      => true,
							);
						}
						Db::clear_error();
						$part_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY part_number, id LIMIT 3001', $parts_table, $week_id ), ARRAY_A );
						if ( Db::has_error() || ! is_array( $part_rows ) ) {
							throw new \RuntimeException( 'Meeting parts could not be read safely for auto-assignment.' );
						}
						if ( count( $part_rows ) > 3000 ) {
							throw new \RuntimeException( 'The meeting part list is too large to auto-assign safely.' );
						}
						$circuit_visit = self::week_is_circuit_visit( $week );
						if ( $circuit_visit ) {
							self::circuit_visit_projection_anchors(
								array_map(
									static fn( array $part ): array => array(
										'partType'   => $part['part_type'] ?? null,
										'partNumber' => $part['part_number'] ?? null,
										'title'      => $part['title'] ?? null,
									),
									$part_rows
								)
							);
						}
						$parts = $circuit_visit
							? array_values( array_filter( $part_rows, static fn( array $part ): bool => 'cbs' !== ( $part['part_type'] ?? null ) ) )
							: $part_rows;
						// Video parts default to the chairman, so auto-fill leaves them empty.
						$parts            = array_values( array_filter( $parts, static fn( array $part ): bool => 'livingVideo' !== ( $part['part_type'] ?? null ) ) );
						$dormant_part_ids = $circuit_visit
							? array_fill_keys(
								array_map(
									static fn( array $part ): string => (string) ( $part['id'] ?? '' ),
									array_filter( $part_rows, static fn( array $part ): bool => 'cbs' === ( $part['part_type'] ?? null ) )
								),
								true
							)
							: array();
						Db::clear_error();
						$existing_rows = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT a.* FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s LIMIT 3001',
								$assignments_table,
								$parts_table,
								$week_id
							),
							ARRAY_A
						);
						if ( Db::has_error() || ! is_array( $existing_rows ) ) {
							throw new \RuntimeException( 'Existing schedule assignments could not be read safely.' );
						}
						if ( count( $existing_rows ) > 3000 ) {
							throw new \RuntimeException( 'The existing schedule assignment list is too large to evaluate safely.' );
						}
						$existing    = array_values(
							array_filter(
								$existing_rows,
								static fn( array $assignment ): bool => ! isset( $dormant_part_ids[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] )
							)
						);
						$chairman_id = self::chairman_from_assignments( $parts, $existing );
						$group_in    = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
						$group_args  = array_merge( array( $participants_table ), $groups );
						Db::clear_error();
						$participant_rows = $wpdb->get_results(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
							$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
								"SELECT * FROM %i WHERE active = 1 AND recommendation_percentage > 0 AND group_id IN ($group_in) LIMIT 3001",
								...$group_args
							),
							ARRAY_A
						);
						if ( Db::has_error() || ! is_array( $participant_rows ) ) {
							throw new \RuntimeException( 'Eligible schedule participants could not be read safely.' );
						}
						if ( count( $participant_rows ) > 3000 ) {
							throw new \RuntimeException( 'The eligible schedule-participant pool is too large to evaluate safely.' );
						}
						$pool_ids = array_fill_keys(
							array_map( static fn( array $row ): string => Input::id( $row['id'] ?? '', 'participantId' ), $participant_rows ),
							true
						);
						$lock_ids = $pool_ids;
						foreach ( $existing as $assignment ) {
							$lock_ids[ Input::id( $assignment['participant_id'] ?? '', 'participantId' ) ] = true;
						}
						if ( null !== $chairman_id ) {
							$lock_ids[ $chairman_id ] = true;
						}
						$lock_ids = array_keys( $lock_ids );
						sort( $lock_ids, SORT_STRING );
						$locked_rows         = self::participant_rows_for_ids( $lock_ids, true, true, true );
						$locked_participants = array();
						foreach ( $lock_ids as $participant_id ) {
							$locked_participant = $locked_rows[ $participant_id ] ?? null;
							if ( ! is_array( $locked_participant ) || ! in_array( (int) $locked_participant['group_id'], $groups, true ) ) {
								continue;
							}
							Security::require_group( (int) $locked_participant['group_id'], 'clm_manage_meeting_program' );
							$locked_participants[ $participant_id ] = Participants::rules_row( $locked_participant );
						}

						$can_sync_chairman = null !== $chairman_id && isset( $locked_participants[ $chairman_id ] );
						$cascade_changes   = $can_sync_chairman
						? self::sync_chairman_cascades( $week_id, $chairman_id, $parts )
						: array(
							'created' => 0,
							'updated' => 0,
							'deleted' => 0,
						);
						if ( 0 < array_sum( $cascade_changes ) ) {
							Db::clear_error();
							$existing_rows = $wpdb->get_results(
								$wpdb->prepare(
									'SELECT a.* FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s LIMIT 3001',
									$assignments_table,
									$parts_table,
									$week_id
								),
								ARRAY_A
							);
							if ( Db::has_error() || ! is_array( $existing_rows ) ) {
								throw new \RuntimeException( 'Reconciled schedule assignments could not be read safely.' );
							}
							if ( count( $existing_rows ) > 3000 ) {
								throw new \RuntimeException( 'The reconciled schedule assignment list is too large to evaluate safely.' );
							}
							$existing = array_values(
								array_filter(
									$existing_rows,
									static fn( array $assignment ): bool => ! isset( $dormant_part_ids[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] )
								)
							);
						}
						$participants                   = array_values(
							array_filter(
								$locked_participants,
								static fn( array $participant ): bool => isset( $pool_ids[ (string) $participant['id'] ] )
							)
						);
						$participant_ids                = array_map(
							static fn( array $participant ): string => (string) $participant['id'],
							$participants
						);
						$parts_by_id                    = array_column( $parts, null, 'id' );
						$weekly_roles                   = array();
						$weekly_duties                  = array();
						$assignment_participant_by_slot = array();
						foreach ( $existing as $assignment ) {
							$assignment_part = $parts_by_id[ (string) $assignment['meeting_part_id'] ] ?? null;
							if ( ! is_array( $assignment_part ) ) {
								throw new \RuntimeException( 'An existing assignment no longer matches its meeting part.' );
							}
							$assignment_classroom                             = self::normalize_classroom( $assignment['classroom'] ?? 'main' );
							$weekly_roles[ $assignment['participant_id'] ][]  = $assignment['role'];
							$weekly_duties[ $assignment['participant_id'] ][] = array(
								'role'      => (string) $assignment['role'],
								'partType'  => (string) $assignment_part['part_type'],
								'section'   => (string) ( $assignment_part['section'] ?? '' ),
								'classroom' => $assignment_classroom,
							);
							$assignment_participant_by_slot[ (string) $assignment['meeting_part_id'] ][ $assignment_classroom ][ (string) $assignment['role'] ] = (string) $assignment['participant_id'];
						}

						$history                 = self::assignment_history( $week, $week_history );
						$locked_candidate_states = self::locked_auto_assign_candidate_states(
							$participant_ids,
							$week_id,
							$history['adjacentWeekIds'],
							$history['previousWeekId'],
							$history['circuitVisitWeekIds']
						);
						// The current read above may see assignments committed while this
						// transaction was waiting for participant locks. Replace only the
						// candidate roles, then keep this map current as auto-fill writes.
						foreach ( $participant_ids as $participant_id ) {
							$roles  = $locked_candidate_states[ $participant_id ]['roles'] ?? array();
							$duties = $locked_candidate_states[ $participant_id ]['duties'] ?? array();
							if ( array() === $roles ) {
								unset( $weekly_roles[ $participant_id ] );
								unset( $weekly_duties[ $participant_id ] );
							} else {
								$weekly_roles[ $participant_id ]  = $roles;
								$weekly_duties[ $participant_id ] = $duties;
							}
						}
						// Preserve the shared participant -> assignment -> support row lock
						// order while reducing conflict checks to two bounded current reads.
						$support_participants     = self::locked_auto_assign_support_participants( $week_id, $participant_ids );
						$operational_state        = self::operational_week_state_for_rules( $week );
						$available_by_participant = array();
						foreach ( $locked_participants as $locked_id => $locked_participant ) {
							$available_by_participant[ (string) $locked_id ] = self::available_for_rules(
								$locked_participant,
								$week,
								false,
								$operational_state
							);
						}
						$assignment_orders         = Settings::assignment_orders_for_rules();
						$chairman_order            = $assignment_orders['chairman'] ?? array();
						$cbs_conductor_order       = $assignment_orders['cbsConductor'] ?? array();
						$counselor_order           = $assignment_orders['counselor'] ?? array();
						$classroom_count           = Settings::classroom_count();
						$week_has_counselor_part   = array() !== array_filter(
							$parts,
							static fn( array $part ): bool => 'counselor' === (string) ( $part['part_type'] ?? '' )
						);
						$assigned                  = $cascade_changes['created'];
						$skipped                   = 0;
						$consecutive_fallbacks     = 0;
						$pending_ministry_students = array();
						// Resolve the chairman and auxiliary counselors first, then
						// substantive assignments across active classrooms, and prayers last.
						$assignment_parts = array_merge(
							array_values( array_filter( $parts, static fn( array $part ): bool => 'chairman' === $part['part_type'] ) ),
							array_values( array_filter( $parts, static fn( array $part ): bool => 'counselor' === $part['part_type'] ) ),
							array_values( array_filter( $parts, static fn( array $part ): bool => ! in_array( $part['part_type'], array( 'chairman', 'counselor', 'prayer' ), true ) ) ),
							array_values( array_filter( $parts, static fn( array $part ): bool => 'prayer' === $part['part_type'] ) )
						);
						foreach ( $assignment_parts as $part ) {
							if ( ! empty( $part['delegated'] ) ) {
								continue;
							}
							foreach ( self::slots_for_part( $part, $classroom_count, $week_has_counselor_part ) as $slot ) {
								$classroom   = $slot['classroom'];
								$role        = $slot['role'];
								$pending_key = (string) $part['id'] . '|' . $classroom;
								if ( isset( $assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ][ $role ] ) ) {
									continue;
								}
								$ministry_counterpart_gender = self::auto_ministry_counterpart_gender(
									$part,
									$role,
									$assignment_participant_by_slot,
									$locked_participants,
									$classroom
								);
								$candidates                  = array_values(
									array_filter(
										$participants,
										static function ( array $participant ) use ( $part, $role, $classroom, $week, $weekly_roles, $weekly_duties, $history, $chairman_id, $support_participants, $ministry_counterpart_gender, $operational_state, $available_by_participant ): bool {
											if ( isset( $support_participants[ $participant['id'] ] ) ) {
												return false;
											}
											if ( ! self::auto_ministry_gender_allowed( $participant, $part, $role, $ministry_counterpart_gender ) ) {
												return false;
											}
											$context               = array(
												'roles'  => $weekly_roles,
												'duties' => $weekly_duties,
												'chairmanId' => $chairman_id,
											);
											$participant_available = $available_by_participant[ (string) $participant['id'] ] ?? null;
											if ( ! self::eligible( $participant, $part, $role, $week, true, null, $history, $context, false, $operational_state, $participant_available, $classroom ) ) {
												return false;
											}
											$used   = $weekly_roles[ $participant['id'] ] ?? array();
											$duties = $weekly_duties[ $participant['id'] ] ?? array();
											return ! self::weekly_role_conflict( $used, $role, $part, $participant, $chairman_id, $duties );
										}
									)
								);
								if (
									'student' === $role
									&& self::is_auto_ministry_demonstration( $part )
									&& null === $ministry_counterpart_gender
								) {
									$candidates = self::pairable_auto_ministry_students( $candidates );
								}
								$counterpart_role = self::counterpart_role( $part, $role );
								$counterpart_id   = null === $counterpart_role
									? ''
									: (string) ( $assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ][ $counterpart_role ] ?? '' );
								$candidates       = self::rank_candidates( $candidates, $part, $role, $history, $week_id, $counterpart_id );
								if (
									'student' === $role
									&& self::is_auto_ministry_demonstration( $part )
									&& null === $ministry_counterpart_gender
								) {
									$candidates = self::prioritize_auto_ministry_pair_candidates( $candidates, $history );
								}

								$strict_chairman_rotation = 'chairman' === $role
									&& 'chairman' === $part['part_type']
									&& array() !== $chairman_order;
								if ( $strict_chairman_rotation ) {
									$candidates = self::prioritize_chairman_candidates( $candidates, $chairman_order, self::rotation_anchor( $chairman_order, $history['recentChairmanIds'] ) );
								} elseif ( 'counselor' === $role && array() !== $counselor_order ) {
									$candidates = self::prioritize_rotation_candidates( $candidates, $counselor_order, self::rotation_anchor( $counselor_order, $history['recentCounselorIds'] ), $history['previousWeek'] );
								} elseif ( 'conductor' === $role && 'cbs' === $part['part_type'] && array() !== $cbs_conductor_order ) {
									$candidates = self::prioritize_rotation_candidates( $candidates, $cbs_conductor_order, self::rotation_anchor( $cbs_conductor_order, $history['recentCbsConductorIds'] ), $history['previousWeek'] );
								}
								$chosen                     = null;
								$recent_fallbacks           = array();
								$same_week_fallbacks        = array();
								$same_week_recent_fallbacks = array();
								$chairman_prayer_fallbacks  = array();
								foreach ( $candidates as $candidate ) {
									$locked_candidate = $locked_participants[ (string) $candidate['id'] ] ?? null;
									if ( ! $locked_candidate || ! in_array( (int) $locked_candidate['group_id'], $groups, true ) ) {
										continue;
									}
									Security::require_group( (int) $locked_candidate['group_id'], 'clm_manage_meeting_program' );
									$locked_state   = $locked_candidate_states[ (string) $locked_candidate['id'] ] ?? array(
										'roles'         => array(),
										'duties'        => array(),
										'adjacentTypes' => array(),
										'previousWeek'  => false,
									);
									$locked_history = $history;
									unset(
										$locked_history['adjacentTypes'][ $locked_candidate['id'] ],
										$locked_history['previousWeek'][ $locked_candidate['id'] ]
									);
									if ( array() !== $locked_state['adjacentTypes'] ) {
										$locked_history['adjacentTypes'][ $locked_candidate['id'] ] = $locked_state['adjacentTypes'];
									}
									if ( $locked_state['previousWeek'] ) {
										$locked_history['previousWeek'][ $locked_candidate['id'] ] = true;
									}
									$locked_roles   = $weekly_roles[ $locked_candidate['id'] ] ?? array();
									$locked_duties  = $weekly_duties[ $locked_candidate['id'] ] ?? array();
									$locked_context = array(
										'roles'      => array( $locked_candidate['id'] => $locked_roles ),
										'duties'     => array( $locked_candidate['id'] => $locked_duties ),
										'chairmanId' => $chairman_id,
									);
									if (
									isset( $support_participants[ (string) $locked_candidate['id'] ] )
									|| ! self::auto_ministry_gender_allowed(
										$locked_candidate,
										$part,
										$role,
										$ministry_counterpart_gender
									)
									|| ! self::eligible(
										$locked_candidate,
										$part,
										$role,
										$week,
										true,
										null,
										$locked_history,
										$locked_context,
										false,
										$operational_state,
										$available_by_participant[ (string) $locked_candidate['id'] ] ?? null,
										$classroom
									)
									|| self::weekly_role_conflict( $locked_roles, $role, $part, $locked_candidate, $locked_context['chairmanId'] ?? null, $locked_duties )
									) {
										continue;
									}
									$validated_candidate = array(
										'participant' => $locked_candidate,
										'history'     => $locked_history,
									);

									$configured_chairman_candidate = $strict_chairman_rotation
										&& in_array( (string) $locked_candidate['id'], $chairman_order, true );
									// Keep the chairman eligible, but defer him until every
									// other concurrency-validated prayer candidate is exhausted.
									if (
										'prayer' === $role
										&& null !== $chairman_id
										&& (string) $locked_candidate['id'] === $chairman_id
									) {
										$chairman_prayer_fallbacks[] = $validated_candidate;
										continue;
									}
									if (
										! $configured_chairman_candidate
										&& self::should_defer_auto_prayer_overlap( $locked_roles, $role )
									) {
										if ( $locked_state['previousWeek'] ) {
											$same_week_recent_fallbacks[] = $validated_candidate;
										} else {
											$same_week_fallbacks[] = $validated_candidate;
										}
										continue;
									}
									if ( $locked_state['previousWeek'] && ! $configured_chairman_candidate ) {
										$recent_fallbacks[] = $validated_candidate;
										continue;
									}
									$history = $locked_history;
									$chosen  = $locked_candidate;
									break;
								}
								if ( ! $chosen && array() !== $recent_fallbacks ) {
									$fallback = $recent_fallbacks[0];
									$chosen   = $fallback['participant'];
									$history  = $fallback['history'];
								}
								if ( ! $chosen && array() !== $same_week_fallbacks ) {
									$fallback = $same_week_fallbacks[0];
									$chosen   = $fallback['participant'];
									$history  = $fallback['history'];
								}
								if ( ! $chosen && array() !== $same_week_recent_fallbacks ) {
									$fallback = $same_week_recent_fallbacks[0];
									$chosen   = $fallback['participant'];
									$history  = $fallback['history'];
								}
								if ( ! $chosen && array() !== $chairman_prayer_fallbacks ) {
									$fallback = $chairman_prayer_fallbacks[0];
									$chosen   = $fallback['participant'];
									$history  = $fallback['history'];
								}
								if ( ! $chosen ) {
									$pending_student = $pending_ministry_students[ $pending_key ] ?? null;
									if ( 'assistant' === $role && is_array( $pending_student ) ) {
										$pending_participant_id = (string) $pending_student['participant']['id'];
										array_pop( $weekly_roles[ $pending_participant_id ] );
										array_pop( $weekly_duties[ $pending_participant_id ] );
										if ( array() === $weekly_roles[ $pending_participant_id ] ) {
											unset( $weekly_roles[ $pending_participant_id ] );
											unset( $weekly_duties[ $pending_participant_id ] );
										}
										unset(
											$assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ]['student'],
											$pending_ministry_students[ $pending_key ]
										);
										$skipped += 2;
									} else {
										++$skipped;
									}
									continue;
								}
								$defer_ministry_student = 'student' === $role
									&& self::is_auto_ministry_demonstration( $part )
									&& null === $ministry_counterpart_gender;
								if ( $defer_ministry_student ) {
									$pending_ministry_students[ $pending_key ] = array(
										'participant' => $chosen,
										'consecutiveFallback' => isset( $history['previousWeek'][ $chosen['id'] ] ),
									);
									$weekly_roles[ $chosen['id'] ][]           = $role;
									$weekly_duties[ $chosen['id'] ][]          = array(
										'role'      => $role,
										'partType'  => (string) $part['part_type'],
										'section'   => (string) ( $part['section'] ?? '' ),
										'classroom' => $classroom,
									);
									$assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ][ $role ] = (string) $chosen['id'];
									continue;
								}
								$pending_student = $pending_ministry_students[ $pending_key ] ?? null;
								if ( 'assistant' === $role && is_array( $pending_student ) ) {
									$pending_participant = $pending_student['participant'];
									$pending_id          = Input::uuid();
									$pending_now         = Input::now();
									Db::assert_write(
										$wpdb->insert(
											$assignments_table,
											array(
												'id'       => $pending_id,
												'meeting_part_id' => $part['id'],
												'participant_id' => $pending_participant['id'],
												'group_id' => (int) $pending_participant['group_id'],
												'classroom' => $classroom,
												'role'     => 'student',
												'is_draft' => 1,
												'created_at' => $pending_now,
											)
										)
									);
									Db::assert_write(
										$wpdb->update(
											$participants_table,
											array( 'last_assigned_date' => $pending_now ),
											array( 'id' => $pending_participant['id'] )
										),
										'Participant assignment cache could not be updated.'
									);
									self::record_in_memory_assignment_recency(
										$participants,
										(string) $pending_participant['id'],
										$pending_now,
										$history
									);
									if ( ! empty( $pending_student['consecutiveFallback'] ) ) {
										++$consecutive_fallbacks;
									}
									self::record_auto_assignment_history( $history, $pending_participant, $part );
									$assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ]['student'] = (string) $pending_participant['id'];
									++$assigned;
									unset( $pending_ministry_students[ $pending_key ] );
								}
								$id  = Input::uuid();
								$now = Input::now();
								Db::assert_write(
									$wpdb->insert(
										$assignments_table,
										array(
											'id'         => $id,
											'meeting_part_id' => $part['id'],
											'participant_id' => $chosen['id'],
											'group_id'   => (int) $chosen['group_id'],
											'classroom'  => $classroom,
											'role'       => $role,
											'is_draft'   => 1,
											'created_at' => $now,
										)
									)
								);
								Db::assert_write(
									$wpdb->update( $participants_table, array( 'last_assigned_date' => $now ), array( 'id' => $chosen['id'] ) ),
									'Participant assignment cache could not be updated.'
								);
								self::record_in_memory_assignment_recency( $participants, (string) $chosen['id'], $now, $history );
								$weekly_roles[ $chosen['id'] ][]  = $role;
								$weekly_duties[ $chosen['id'] ][] = array(
									'role'      => $role,
									'partType'  => (string) $part['part_type'],
									'section'   => (string) ( $part['section'] ?? '' ),
									'classroom' => $classroom,
								);
								$assignment_participant_by_slot[ (string) $part['id'] ][ $classroom ][ $role ] = (string) $chosen['id'];
								if ( 'chairman' === $role && 'chairman' === $part['part_type'] ) {
									$chairman_id       = (string) $chosen['id'];
									$can_sync_chairman = true;
								}
								if ( 'counselor' === $role ) {
									array_unshift( $history['recentCounselorIds'], (string) $chosen['id'] );
								}
								$chosen_is_configured_chairman = $strict_chairman_rotation
									&& in_array( (string) $chosen['id'], $chairman_order, true );
								if ( isset( $history['previousWeek'][ $chosen['id'] ] ) && ! $chosen_is_configured_chairman ) {
									++$consecutive_fallbacks;
								}
								self::record_auto_assignment_history( $history, $chosen, $part );
								++$assigned;
							}
						}

						$final_cascade_changes = $can_sync_chairman
						? self::sync_chairman_cascades( $week_id, $chairman_id, $parts )
						: array(
							'created' => 0,
							'updated' => 0,
							'deleted' => 0,
						);
						$assigned             += $final_cascade_changes['created'];
						// Only empty places were filled, with names that wait to be published: nobody is told.
						Security::audit(
							'schedule.auto_assign',
							'meeting_week',
							$week_id,
							null,
							'success',
							array(
								'assigned'             => $assigned,
								'skipped'              => $skipped,
								'consecutiveFallbacks' => $consecutive_fallbacks,
							)
						);
						return array(
							'assigned'             => $assigned,
							'skipped'              => $skipped,
							'consecutiveFallbacks' => $consecutive_fallbacks,
							'skippedForEvent'      => false,
						);
					}
				);
			}
		);
	}

	/**
	 * Whether an edit changes rules that existing assignments depend on.
	 *
	 * @param array<string,mixed> $part Current meeting-part row.
	 * @param array<string,mixed> $data Validated update columns.
	 */
	private static function part_assignment_shape_changed( array $part, array $data ): bool {
		foreach ( array( 'section', 'part_type', 'requires_assistant', 'min_rating', 'delegated' ) as $column ) {
			if ( array_key_exists( $column, $data ) && (string) ( $part[ $column ] ?? '' ) !== (string) $data[ $column ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Separate valid chairman-derived rows from assignments that block a shape edit.
	 *
	 * @param array<string,mixed>            $part         Current meeting-part row.
	 * @param array<int,array<string,mixed>> $assignments  Locked assignment rows for the part.
	 * @param string|null                    $chairman_id  Authoritative chairman for the week.
	 * @return array{derived:list<string>,blocking:list<string>} Assignment identifiers by disposition.
	 */
	private static function classify_shape_change_assignments( array $part, array $assignments, ?string $chairman_id ): array {
		$out            = array(
			'derived'  => array(),
			'blocking' => array(),
		);
		$may_be_derived = null !== $chairman_id
			&& empty( $part['delegated'] )
			&& in_array( $part['part_type'] ?? null, self::CHAIRMAN_DERIVED_TYPES, true );
		foreach ( $assignments as $assignment ) {
			$id = (string) ( $assignment['id'] ?? '' );
			if (
				'' !== $id
				&& $may_be_derived
				&& 'chairman' === (string) ( $assignment['role'] ?? '' )
				&& (string) ( $assignment['participant_id'] ?? '' ) === $chairman_id
			) {
				$out['derived'][] = $id;
			} else {
				$out['blocking'][] = $id;
			}
		}
		return $out;
	}

	/**
	 * Whether a part participates in the chairman-derived slot invariant.
	 *
	 * @param array<string,mixed> $part Meeting-part row.
	 */
	private static function part_affects_chairman_cascade( array $part ): bool {
		return in_array( $part['part_type'] ?? null, array( 'chairman', ...self::CHAIRMAN_DERIVED_TYPES ), true );
	}

	/**
	 * Validate a part that an import brings, by the rules of create_part().
	 *
	 * @param array<string,mixed> $input Candidate meeting-part fields.
	 * @return array<string,mixed> Columns to store.
	 */
	public static function prepare_import_part( array $input ): array {
		return self::part_values( $input, true );
	}

	/**
	 * Validate meeting-part values for persistence.
	 *
	 * @param array<string,mixed> $input    Candidate meeting-part fields.
	 * @param bool                $creating Whether required creation defaults apply.
	 *
	 * @return array<string,mixed> Validated database column values.
	 * @throws Domain_Error When a part value is invalid.
	 */
	private static function part_values( array $input, bool $creating ): array {
		$data     = array();
		$values   = array(
			'section'           => static fn( mixed $v ): string => Input::enum( $v, self::SECTIONS, 'section' ),
			'partNumber'        => static fn( mixed $v ): int => Input::integer( $v, 0, 100, 'partNumber' ),
			'title'             => static fn( mixed $v ): string => Input::text( $v, 500, 'title', true ),
			'partType'          => static fn( mixed $v ): string => Input::enum( $v, self::PART_TYPES, 'partType' ),
			'requiresAssistant' => static fn( mixed $v ): int => (int) Input::boolean( $v, 'requiresAssistant' ),
			'minRating'         => static fn( mixed $v ): int => Input::integer( $v, 1, 5, 'minRating' ),
			'delegated'         => static fn( mixed $v ): int => (int) Input::boolean( $v, 'delegated' ),
			'isPlaceholder'     => static fn( mixed $v ): int => (int) Input::boolean( $v, 'isPlaceholder' ),
		);
		$columns  = array(
			'section'           => 'section',
			'partNumber'        => 'part_number',
			'title'             => 'title',
			'partType'          => 'part_type',
			'requiresAssistant' => 'requires_assistant',
			'minRating'         => 'min_rating',
			'delegated'         => 'delegated',
			'isPlaceholder'     => 'is_placeholder',
		);
		$defaults = array(
			'requiresAssistant' => false,
			'minRating'         => 1,
			'delegated'         => false,
			'isPlaceholder'     => false,
		);
		foreach ( $values as $api => $validator ) {
			if ( array_key_exists( $api, $input ) || ( $creating && ( array_key_exists( $api, $defaults ) || in_array( $api, array( 'section', 'partNumber', 'title', 'partType' ), true ) ) ) ) {
				$data[ $columns[ $api ] ] = $validator( $input[ $api ] ?? $defaults[ $api ] ?? null );
			}
		}
		foreach ( array(
			'duration'   => array( 'duration', 0, 600 ),
			'songNumber' => array( 'song_number', 1, 999 ),
		) as $api => [$column, $min, $max] ) {
			if ( array_key_exists( $api, $input ) ) {
				$data[ $column ] = null === $input[ $api ] || '' === $input[ $api ] ? null : Input::integer( $input[ $api ], $min, $max, $api );
			}
		}
		if (
			'livingVideo' === ( $data['part_type'] ?? null )
			&& array_key_exists( 'section', $data )
			&& 'living' !== $data['section']
		) {
			throw new Domain_Error( 'Video parts belong in Living as Christians.', 400, 'video_section_required' );
		}
		if ( array_key_exists( 'startTimeOverride', $input ) ) {
			$value = (string) ( $input['startTimeOverride'] ?? '' );
			if ( '' !== $value && ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
				throw new Domain_Error( 'startTimeOverride must be HH:MM.' );
			}
			$data['start_time_override'] = '' === $value ? null : $value;
		}
		if ( array_key_exists( 'studyPoint', $input ) ) {
			$data['study_point'] = self::study_point_value( $input['studyPoint'] );
			// update_part() looks at the stored part too.
			if ( $creating && ! self::is_student_classroom_part( $data ) ) {
				$data['study_point'] = null;
			}
		}
		return $data;
	}

	/**
	 * Validate the study point of a student part: the workbook's own words, such
	 * as "th study 10", or null for none.
	 *
	 * @param mixed $value Candidate study point.
	 */
	public static function study_point_value( mixed $value ): ?string {
		$text = null === $value ? '' : Input::text( $value, 120, 'studyPoint' );
		return '' === $text ? null : $text;
	}

	/**
	 * Return active classroom identifiers for the configured classroom count.
	 *
	 * @param int|null $classroom_count Optional explicit count (1..3); defaults to congregation setting.
	 * @return list<string> Active classroom identifiers.
	 */
	public static function active_classrooms( ?int $classroom_count = null ): array {
		$count = max( 1, min( 3, $classroom_count ?? Settings::classroom_count() ) );
		return array_slice( self::CLASSROOMS, 0, $count );
	}

	/**
	 * Return a human-readable label for a classroom identifier.
	 *
	 * @param string $classroom Classroom identifier.
	 */
	public static function classroom_label( string $classroom ): string {
		return match ( $classroom ) {
			'aux_1' => 'Auxiliary classroom 1',
			'aux_2' => 'Auxiliary classroom 2',
			default => 'Main hall',
		};
	}

	/**
	 * Name one person's assignment.
	 *
	 * The counselor of an auxiliary classroom is stored on the chairman part, so
	 * the title of that part is not what this person does.
	 *
	 * @param string $role       Stored assignment role.
	 * @param string $part_title Title of the meeting part it is stored on.
	 */
	public static function assignment_title( string $role, string $part_title ): string {
		return 'counselor' === $role ? 'Auxiliary Classroom Counselor' : $part_title;
	}

	/**
	 * Whether a meeting part is a student part that runs across active classrooms.
	 *
	 * @param array<string,mixed> $part Meeting-part row (snake_case or camelCase).
	 */
	public static function is_student_classroom_part( array $part ): bool {
		$part_type = (string) ( $part['part_type'] ?? $part['partType'] ?? '' );
		$section   = (string) ( $part['section'] ?? '' );
		return in_array( $part_type, array( 'bibleReading', 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ), true )
			|| ( 'talk' === $part_type && 'ministry' === $section );
	}

	/**
	 * Return all (classroom, role) slots for one meeting part.
	 *
	 * @param array<string,mixed> $part                    Meeting-part row (snake_case or camelCase).
	 * @param int|null            $classroom_count         Optional explicit classroom count.
	 * @param bool                $week_has_counselor_part Whether the week already has a dedicated counselor part row.
	 * @return list<array{classroom:string,role:string}>
	 */
	public static function slots_for_part( array $part, ?int $classroom_count = null, bool $week_has_counselor_part = false ): array {
		$count     = max( 1, min( 3, $classroom_count ?? Settings::classroom_count() ) );
		$part_type = (string) ( $part['part_type'] ?? $part['partType'] ?? '' );
		if ( 'counselor' === $part_type ) {
			$slots = array();
			if ( $count >= 2 ) {
				$slots[] = array(
					'classroom' => 'aux_1',
					'role'      => 'counselor',
				);
			}
			if ( $count >= 3 ) {
				$slots[] = array(
					'classroom' => 'aux_2',
					'role'      => 'counselor',
				);
			}
			return $slots;
		}
		if ( 'chairman' === $part_type ) {
			$slots = array(
				array(
					'classroom' => 'main',
					'role'      => 'chairman',
				),
			);
			if ( ! $week_has_counselor_part && $count >= 2 ) {
				$slots[] = array(
					'classroom' => 'aux_1',
					'role'      => 'counselor',
				);
			}
			if ( ! $week_has_counselor_part && $count >= 3 ) {
				$slots[] = array(
					'classroom' => 'aux_2',
					'role'      => 'counselor',
				);
			}
			return $slots;
		}
		$roles = self::roles_for_part( $part );
		if ( array() === $roles ) {
			return array();
		}
		$classrooms = self::is_student_classroom_part( $part )
			? self::active_classrooms( $count )
			: array( 'main' );
		$slots      = array();
		foreach ( $classrooms as $classroom ) {
			foreach ( $roles as $role ) {
				$slots[] = array(
					'classroom' => $classroom,
					'role'      => $role,
				);
			}
		}
		return $slots;
	}

	/**
	 * Normalize an optional classroom value to a supported slug.
	 *
	 * @param mixed $value Candidate classroom slug.
	 */
	private static function normalize_classroom( mixed $value ): string {
		if ( null === $value || '' === $value ) {
			return 'main';
		}
		return Input::enum( $value, self::CLASSROOMS, 'classroom' );
	}

	/**
	 * Return required assignment roles for a meeting part.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 *
	 * @return list<string> Required assignment roles.
	 */
	private static function roles_for_part( array $part ): array {
		$part_type          = (string) ( $part['part_type'] ?? $part['partType'] ?? '' );
		$requires_assistant = ! empty( $part['requires_assistant'] ) || ! empty( $part['requiresAssistant'] );
		return match ( $part_type ) {
			'chairman' => array( 'chairman' ),
			'counselor' => array( 'counselor' ),
			'prayer' => array( 'prayer' ),
			'openingComments', 'concludingComments', 'chairmanTalk', 'song' => array(),
			'talk', 'gems', 'discussion', 'whatWouldYouSay', 'localNeeds', 'livingVideo' => array( 'speaker' ),
			'bibleReading' => array( 'student' ),
			'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' => $requires_assistant ? array( 'student', 'assistant' ) : array( 'student' ),
			'cbs' => array( 'conductor', 'reader' ),
			default => array( 'speaker' ),
		};
	}

	/**
	 * Project the circuit-visit midweek program without mutating stored parts.
	 *
	 * The workbook's CBS row provides a stable service-talk identity for clients,
	 * while its assignments remain persisted only so removing the event restores
	 * the ordinary schedule unchanged. They are deliberately absent from this
	 * projection because the circuit overseer is an external, snapshotted name.
	 *
	 * @param list<array<string,mixed>> $parts   Shaped camelCase meeting parts.
	 * @param array<string,mixed>|null  $program Circuit-visit event snapshot.
	 * @return list<array<string,mixed>> Projected shaped parts.
	 */
	public static function project_circuit_visit_parts( array $parts, ?array $program ): array {
		$parts = array_values( $parts );
		if ( null === $program ) {
			return $parts;
		}

		$anchors          = self::circuit_visit_projection_anchors( $parts );
		$cbs_index        = $anchors['cbs'];
		$concluding_index = $anchors['concluding'];
		$closing_index    = $anchors['closing'];
		$prayer_index     = $anchors['closingPrayer'];

		$cbs_number          = $parts[ $cbs_index ]['partNumber'];
		$cbs_start_time      = $parts[ $cbs_index ]['startTimeOverride'] ?? null;
		$concluding_number   = $parts[ $concluding_index ]['partNumber'];
		$title               = is_string( $program['serviceTalkTitle'] ?? null )
			? trim( $program['serviceTalkTitle'] )
			: '';
		$overseer_name       = is_string( $program['circuitOverseerName'] ?? null )
			? trim( $program['circuitOverseerName'] )
			: '';
		$service_talk        = $parts[ $cbs_index ];
		$service_talk        = array_replace(
			$service_talk,
			array(
				'section'             => 'living',
				'partNumber'          => $concluding_number,
				'title'               => '' === $title ? 'Service Talk — title TBD' : $title,
				'duration'            => 30,
				'partType'            => 'talk',
				'requiresAssistant'   => false,
				'songNumber'          => null,
				'startTimeOverride'   => null,
				'assignments'         => array(),
				'roles'               => array(),
				'externalSpeakerName' => $overseer_name,
				'circuitVisitManaged' => true,
				'circuitVisitRole'    => 'serviceTalk',
			)
		);
		$parts[ $cbs_index ] = $service_talk;

		$parts[ $concluding_index ]['section']             = 'living';
		$parts[ $concluding_index ]['partNumber']          = $cbs_number;
		$parts[ $concluding_index ]['title']               = 'Concluding Comments';
		$parts[ $concluding_index ]['duration']            = 3;
		$parts[ $concluding_index ]['startTimeOverride']   = $cbs_start_time;
		$parts[ $concluding_index ]['circuitVisitManaged'] = true;
		$parts[ $concluding_index ]['circuitVisitRole']    = 'concludingComments';

		$raw_song                                       = $program['closingSongNumber'] ?? null;
		$song_number                                    = filter_var( $raw_song, FILTER_VALIDATE_INT );
		$song_number                                    = false !== $song_number && $song_number >= 1 && $song_number <= 999
			? (int) $song_number
			: null;
		$parts[ $closing_index ]['section']             = 'living';
		$parts[ $closing_index ]['title']               = null === $song_number
			? 'Song TBD and Prayer'
			: sprintf( 'Song %d and Prayer', $song_number );
		$parts[ $closing_index ]['songNumber']          = $song_number;
		$parts[ $closing_index ]['circuitVisitManaged'] = true;
		$parts[ $closing_index ]['circuitVisitRole']    = 'closingSong';

		$parts[ $prayer_index ]['section']             = 'living';
		$parts[ $prayer_index ]['circuitVisitManaged'] = true;
		$parts[ $prayer_index ]['circuitVisitRole']    = 'closingPrayer';

		$indexed = array();
		foreach ( $parts as $index => $part ) {
			$indexed[] = array(
				'index' => $index,
				'part'  => $part,
			);
		}
		usort(
			$indexed,
			static function ( array $left, array $right ): int {
				$left_number  = filter_var( $left['part']['partNumber'] ?? null, FILTER_VALIDATE_INT );
				$right_number = filter_var( $right['part']['partNumber'] ?? null, FILTER_VALIDATE_INT );
				$order        = ( false === $left_number ? PHP_INT_MAX : (int) $left_number )
					<=> ( false === $right_number ? PHP_INT_MAX : (int) $right_number );
				return 0 !== $order ? $order : (int) $left['index'] <=> (int) $right['index'];
			}
		);
		return array_values( array_map( static fn( array $entry ): array => $entry['part'], $indexed ) );
	}

	/**
	 * Resolve the one unambiguous set of source rows required by a circuit visit.
	 *
	 * Imported templates can predate the circuit-program feature. Failing with a
	 * precise validation error is safer than publishing a schedule that silently
	 * omits the Service Talk, Concluding Comments, or closing song and prayer.
	 *
	 * @param list<array<string,mixed>> $parts Shaped camelCase meeting parts.
	 * @return array{cbs:int,concluding:int,closing:int,closingPrayer:int} Anchor indexes.
	 * @throws \RuntimeException When the stored program shape is ambiguous or incomplete.
	 */
	private static function circuit_visit_projection_anchors( array $parts ): array {
		$cbs_indexes        = array();
		$concluding_indexes = array();
		$part_numbers       = array();
		foreach ( $parts as $index => $part ) {
			$part_number = filter_var( $part['partNumber'] ?? null, FILTER_VALIDATE_INT );
			if ( false !== $part_number ) {
				$part_numbers[ $index ] = (int) $part_number;
			}
			if ( 'cbs' === ( $part['partType'] ?? null ) ) {
				$cbs_indexes[] = $index;
			}
			if ( 'concludingComments' === ( $part['partType'] ?? null ) ) {
				$concluding_indexes[] = $index;
			}
		}

		if ( 1 !== count( $cbs_indexes ) || 1 !== count( $concluding_indexes ) ) {
			throw new \RuntimeException( 'The circuit-visit program requires exactly one Bible Study row and one Concluding Comments row in the stored meeting template.' );
		}
		$cbs_index        = $cbs_indexes[0];
		$concluding_index = $concluding_indexes[0];
		if ( ! isset( $part_numbers[ $cbs_index ], $part_numbers[ $concluding_index ] ) ) {
			throw new \RuntimeException( 'The circuit-visit Bible Study and Concluding Comments rows require valid part numbers.' );
		}
		if ( $part_numbers[ $cbs_index ] >= $part_numbers[ $concluding_index ] ) {
			throw new \RuntimeException( 'The circuit-visit Bible Study row must come before Concluding Comments in the stored meeting template.' );
		}

		$threshold       = $part_numbers[ $concluding_index ];
		$closing_indexes = array();
		foreach ( $parts as $index => $part ) {
			if (
				'song' === ( $part['partType'] ?? null )
				&& 1 === preg_match( '/\bprayer\b/i', (string) ( $part['title'] ?? '' ) )
				&& isset( $part_numbers[ $index ] )
				&& $part_numbers[ $index ] > $threshold
			) {
				$closing_indexes[] = $index;
			}
		}
		if ( 1 !== count( $closing_indexes ) ) {
			throw new \RuntimeException( 'The circuit-visit program requires exactly one song-and-prayer row after Concluding Comments.' );
		}
		$closing_index          = $closing_indexes[0];
		$closing_prayer_indexes = array();
		foreach ( $parts as $index => $part ) {
			if (
				'prayer' === ( $part['partType'] ?? null )
				&& isset( $part_numbers[ $index ] )
				&& $part_numbers[ $index ] > $part_numbers[ $closing_index ]
			) {
				$closing_prayer_indexes[] = $index;
			}
		}
		if ( 1 !== count( $closing_prayer_indexes ) ) {
			throw new \RuntimeException( 'The circuit-visit program requires exactly one closing prayer row after the closing song.' );
		}

		return array(
			'cbs'           => $cbs_index,
			'concluding'    => $concluding_index,
			'closing'       => $closing_index,
			'closingPrayer' => $closing_prayer_indexes[0],
		);
	}

	/**
	 * Determine whether a role and classroom combination is valid for a meeting part.
	 *
	 * @param array<string,mixed> $part      Meeting-part database row.
	 * @param string              $role      Assignment role.
	 * @param string              $classroom Classroom identifier.
	 *
	 * @return bool Whether the role and classroom are valid.
	 */
	private static function role_valid_for_part( array $part, string $role, string $classroom = 'main' ): bool {
		$part_type = (string) ( $part['part_type'] ?? '' );
		if ( in_array( $part_type, self::CHAIRMAN_DERIVED_TYPES, true ) ) {
			return 'chairman' === $role && 'main' === $classroom;
		}
		if ( 'counselor' === $role ) {
			return in_array( $classroom, array( 'aux_1', 'aux_2' ), true )
				&& in_array( $part_type, array( 'counselor', 'chairman' ), true );
		}
		if ( 'main' !== $classroom ) {
			return self::is_student_classroom_part( $part )
				&& in_array( $role, self::roles_for_part( $part ), true );
		}
		return 'counselor' !== $part_type && in_array( $role, self::roles_for_part( $part ), true );
	}

	/**
	 * Whether an assignment is the authoritative chairman slot for its week.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 * @param string              $role Assignment role.
	 */
	private static function is_primary_chairman_slot( array $part, string $role ): bool {
		return 'chairman' === $part['part_type'] && 'chairman' === $role;
	}

	/**
	 * Reject direct writes to chairman-derived opening and concluding slots.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 * @param string              $role Assignment role.
	 *
	 * @throws Domain_Error When a caller tries to mutate a derived slot.
	 */
	private static function assert_assignment_slot_mutable( array $part, string $role ): void {
		if ( 'chairman' === $role && in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true ) ) {
			throw new Domain_Error( 'Opening and concluding comments and a talk by the chairman follow the assigned chairman automatically.', 409, 'derived_assignment' );
		}
	}

	/**
	 * Reconcile nondelegated opening and concluding comments with the chairman.
	 *
	 * These rows are derived from the primary chairman slot. They do not update
	 * the chairman's assignment cache because the three rows represent one duty,
	 * and they wait to be published as long as the chairman's own row does.
	 *
	 * @param string                              $week_id    Meeting-week identifier.
	 * @param string|null                         $chairman_id Actual chairman, or null when cleared.
	 * @param array<int,array<string,mixed>>|null $parts       Optional preloaded meeting parts.
	 *
	 * @return array{created:int,updated:int,deleted:int} Reconciliation counts.
	 * @throws \RuntimeException When the full cascade state cannot be read or saved.
	 */
	private static function sync_chairman_cascades( string $week_id, ?string $chairman_id, ?array $parts = null ): array {
		global $wpdb;
		$parts_table       = Tables::name( 'meeting_parts' );
		$assignments_table = Tables::name( 'assignments' );
		if ( null === $parts ) {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY part_number, id LIMIT 3001',
					$parts_table,
					$week_id
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Chairman-derived meeting parts could not be read safely.' );
			}
			$parts = $rows;
		}
		if ( count( $parts ) > 3000 ) {
			throw new \RuntimeException( 'The chairman-derived meeting part list is too large to reconcile safely.' );
		}
		$changes           = array(
			'created' => 0,
			'updated' => 0,
			'deleted' => 0,
		);
		$derived_parts     = array();
		$preview_by_part   = array();
		$participant_ids   = array();
		$chairman_group_id = null;
		if ( null !== $chairman_id ) {
			$participant_ids[ Input::id( $chairman_id, 'chairmanId' ) ] = true;
		}
		foreach ( $parts as $part ) {
			if (
				! in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true )
				|| ! empty( $part['delegated'] )
			) {
				continue;
			}
			$part_id                     = Input::id( $part['id'] ?? '', 'partId' );
			$assignment                  = self::assignment_slot_row( $part_id, 'chairman' );
			$derived_parts[ $part_id ]   = $part;
			$preview_by_part[ $part_id ] = $assignment;
			if ( is_array( $assignment ) ) {
				$assignment_participant_id                     = Input::id( $assignment['participant_id'] ?? '', 'participantId' );
				$participant_ids[ $assignment_participant_id ] = true;
			}
		}

		$participant_ids = array_keys( $participant_ids );
		sort( $participant_ids, SORT_STRING );
		foreach ( $participant_ids as $participant_id ) {
			$participant = self::participant_row( $participant_id, true );
			if ( null !== $chairman_id && $participant_id === $chairman_id ) {
				$chairman_group_id = (int) $participant['group_id'];
			}
		}
		foreach ( $preview_by_part as $assignment ) {
			if ( is_array( $assignment ) ) {
				Security::require_group( self::stored_assignment_group_id( $assignment ), 'clm_manage_meeting_program' );
			}
		}
		if ( null !== $chairman_id && ( null === $chairman_group_id || $chairman_group_id <= 0 ) ) {
			throw new \RuntimeException( 'The chairman current group could not be resolved safely.' );
		}
		$chairman_draft = null !== $chairman_id && array() !== $derived_parts && self::chairman_waits( $parts, $chairman_id );

		$operations              = array();
		$displaced               = array();
		$requires_assignee_write = false;
		foreach ( $derived_parts as $part_id => $part ) {
			$assignment = self::assignment_slot_row( $part_id, 'chairman', true );
			self::assert_assignment_snapshot(
				$preview_by_part[ $part_id ],
				$assignment,
				'A chairman-derived assignment changed while its participants were being locked. Reload and try again.'
			);
			$action = self::chairman_cascade_action( $assignment, $chairman_id, $chairman_draft );
			if ( in_array( $action, array( 'update', 'delete' ), true ) && null !== $assignment ) {
				$displaced[ (string) $assignment['participant_id'] ] = true;
			}
			if ( 'none' !== $action ) {
				$operations[] = array(
					'action'     => $action,
					'part'       => $part,
					'assignment' => $assignment,
				);
				if ( in_array( $action, array( 'create', 'update' ), true ) ) {
					$requires_assignee_write = true;
				}
			}
		}

		if ( $requires_assignee_write ) {
			$week = self::week_row( $week_id, true );
			self::assert_week_accepts_assignment( $week );
		}

		$displaced_ids = array_keys( $displaced );
		sort( $displaced_ids, SORT_STRING );

		foreach ( $operations as $operation ) {
			$action     = (string) $operation['action'];
			$part       = $operation['part'];
			$assignment = $operation['assignment'];
			if ( 'create' === $action ) {
				Db::assert_write(
					$wpdb->insert(
						$assignments_table,
						array(
							'id'              => Input::uuid(),
							'meeting_part_id' => $part['id'],
							'participant_id'  => $chairman_id,
							'group_id'        => $chairman_group_id,
							'role'            => 'chairman',
							'is_draft'        => (int) $chairman_draft,
							'created_at'      => Input::now(),
						)
					)
				);
				++$changes['created'];
				continue;
			}
			if ( 'update' === $action && is_array( $assignment ) ) {
				Db::assert_write(
					$wpdb->update(
						$assignments_table,
						array(
							'participant_id' => $chairman_id,
							'group_id'       => $chairman_group_id,
							'is_draft'       => (int) $chairman_draft,
						),
						array( 'id' => $assignment['id'] )
					)
				);
				++$changes['updated'];
				continue;
			}
			if ( 'mark' === $action && is_array( $assignment ) ) {
				Db::assert_write(
					$wpdb->update( $assignments_table, array( 'is_draft' => (int) $chairman_draft ), array( 'id' => $assignment['id'] ) )
				);
				++$changes['updated'];
				continue;
			}
			if ( 'delete' === $action && is_array( $assignment ) ) {
				Db::assert_write(
					$wpdb->delete( $assignments_table, array( 'id' => $assignment['id'] ), array( '%s' ) )
				);
				++$changes['deleted'];
			}
		}

		self::recompute_last_assigned_batch( $displaced_ids );
		return $changes;
	}

	/**
	 * Choose the write required for one derived chairman assignment.
	 *
	 * @param array<string,mixed>|null $assignment     Existing derived row.
	 * @param string|null              $chairman_id    Actual chairman, or null.
	 * @param bool                     $chairman_draft Whether the chairman's own row waits to be published.
	 *
	 * @return 'create'|'update'|'mark'|'delete'|'none' Required action.
	 */
	private static function chairman_cascade_action( ?array $assignment, ?string $chairman_id, bool $chairman_draft ): string {
		if ( null === $chairman_id ) {
			return null === $assignment ? 'none' : 'delete';
		}
		if ( null === $assignment ) {
			return 'create';
		}
		if ( (string) $assignment['participant_id'] !== $chairman_id ) {
			return 'update';
		}
		return empty( $assignment['is_draft'] ) === $chairman_draft ? 'mark' : 'none';
	}

	/**
	 * Whether the chairman's own row waits to be published.
	 *
	 * @param array<int,array<string,mixed>> $parts       Meeting parts of the week.
	 * @param string                         $chairman_id Actual chairman.
	 */
	private static function chairman_waits( array $parts, string $chairman_id ): bool {
		foreach ( $parts as $part ) {
			if ( 'chairman' !== ( $part['part_type'] ?? null ) ) {
				continue;
			}
			$assignment = self::assignment_slot_row( Input::id( $part['id'] ?? '', 'partId' ), 'chairman', true );
			if ( null !== $assignment && (string) $assignment['participant_id'] === $chairman_id ) {
				return ! empty( $assignment['is_draft'] );
			}
		}
		return false;
	}

	/**
	 * Apply authoritative eligibility and availability rules to a candidate.
	 *
	 * @param array<string,mixed>      $p                  Participant database row.
	 * @param array<string,mixed>      $part               Meeting-part database row.
	 * @param string                   $role               Assignment role.
	 * @param array<string,mixed>      $week               Meeting-week database row.
	 * @param bool                     $automatic          Whether automatic-assignment rules apply.
	 * @param string|null              $exclude_assignment Assignment ID excluded during an update.
	 * @param array<string,mixed>|null $history                    Preloaded assignment history.
	 * @param array<string,mixed>|null $context                    Preloaded current-week assignment context.
	 * @param bool                     $allow_same_week_conflict   Whether an explicit manual override may bypass only the weekly-role conflict.
	 * @param array<string,mixed>|null $operational_state          Optional pre-resolved operational week state.
	 * @param bool|null                $precomputed_available      Optional precomputed midweek availability for the participant.
	 * @param string                   $classroom                  Classroom of the proposed slot.
	 *
	 * @return bool Whether the participant is eligible.
	 */
	private static function eligible(
		array $p,
		array $part,
		string $role,
		array $week,
		bool $automatic,
		?string $exclude_assignment = null,
		?array $history = null,
		?array $context = null,
		bool $allow_same_week_conflict = false,
		?array $operational_state = null,
		?bool $precomputed_available = null,
		string $classroom = 'main'
	): bool {
		if (
			! empty( $part['delegated'] )
			|| empty( $p['active'] )
			|| ! empty( $p['is_excluded_from_meeting_parts'] )
			|| ( $automatic && (int) ( $p['recommendation_percentage'] ?? 100 ) <= 0 )
		) {
			return false;
		}
		$min       = self::effective_min_rating( $part, $role );
		$available = null !== $precomputed_available
			? $precomputed_available
			: self::available_for_rules( $p, $week, false, $operational_state );
		if ( (int) $p['rating'] < $min || ! $available ) {
			return false;
		}
		$male_only_assignment = in_array( $role, array( 'prayer', 'chairman', 'counselor' ), true )
			|| 'bibleReading' === $part['part_type']
			|| 'whatWouldYouSay' === $part['part_type']
			|| ( 'talk' === $part['part_type'] && 'ministry' === $part['section'] );
		if ( $male_only_assignment && 'M' !== $p['gender'] ) {
			return false;
		}
		if ( 'explainingBeliefs' === $part['part_type'] && empty( $part['requires_assistant'] ) && 'M' !== $p['gender'] ) {
			return false;
		}
		if ( ( 'whatWouldYouSay' === $part['part_type'] || 'counselor' === $role ) && empty( $p['is_elder'] ) && empty( $p['is_ministerial_servant'] ) ) {
			return false;
		}
		$approval = match ( true ) {
			'prayer' === $role => 'is_approved_prayer',
			'chairman' === $role => 'is_approved_chairman',
			'counselor' === $role => 'is_approved_counselor',
			'talk' === $part['part_type'] && 'treasures' === $part['section'] => 'is_approved_treasures',
			'gems' === $part['part_type'] => 'is_approved_gems',
			'bibleReading' === $part['part_type'] => 'is_approved_bible_reading',
			'conversation' === $part['part_type'] => 'is_approved_conversation',
			'followUp' === $part['part_type'] => 'is_approved_follow_up',
			'whatWouldYouSay' === $part['part_type'] => 'is_approved_what_would_you_say',
			'talk' === $part['part_type'] && 'ministry' === $part['section'] => 'is_approved_talk',
			'explainingBeliefs' === $part['part_type'] => 'is_approved_explaining_beliefs',
			'makingDisciples' === $part['part_type'] => 'is_approved_making_disciples',
			'cbs' === $part['part_type'] && 'conductor' === $role => 'is_approved_cbs',
			'cbs' === $part['part_type'] && 'reader' === $role => 'is_approved_reader',
			'localNeeds' === $part['part_type'] => 'is_approved_local_needs',
			'discussion' === $part['part_type'] && 'living' === $part['section'] => 'is_approved_treasures',
			'livingVideo' === $part['part_type'] => 'is_approved_treasures',
			default => null,
		};
		if ( null !== $approval && empty( $p[ $approval ] ) ) {
			return false;
		}

		$history           ??= self::assignment_history( $week );
		$context           ??= self::week_assignment_context( (string) $part['meeting_week_id'], $exclude_assignment, $week );
		$is_chairman_cascade = 'chairman' === $role && in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true );
		if ( $is_chairman_cascade && (string) ( $context['chairmanId'] ?? '' ) !== (string) $p['id'] ) {
			return false;
		}
		$repeat_types = $history['adjacentTypes'] ?? array();
		if (
			! self::repeat_exempt_values( (string) $part['part_type'], $role )
			&& isset( $repeat_types[ $p['id'] ][ self::adjacent_repeat_key( (string) $part['part_type'], $role ) ] )
		) {
			return false;
		}
		if ( self::candidate_has_prohibited_same_week_conflict( $p, $part, $role, $context, $classroom ) ) {
			return false;
		}
		if ( ! $automatic ) {
			if (
				! $allow_same_week_conflict
				&& self::candidate_has_weekly_role_conflict( $p, $part, $role, $context )
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Evaluate only the current-week role-conflict rule for one candidate.
	 *
	 * This is deliberately separate from availability, approval, rating,
	 * adjacent-week, support-duty, prohibited same-week pairing, and scope
	 * checks. The manual replacement override may bypass this one rule and no
	 * other eligibility rule.
	 *
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $part        Meeting-part row.
	 * @param string              $role        Proposed assignment role.
	 * @param array<string,mixed> $context     Preloaded current-week context.
	 */
	private static function candidate_has_weekly_role_conflict( array $participant, array $part, string $role, array $context ): bool {
		$roles  = is_array( $context['roles'][ $participant['id'] ] ?? null )
			? $context['roles'][ $participant['id'] ]
			: array();
		$duties = is_array( $context['duties'][ $participant['id'] ] ?? null )
			? $context['duties'][ $participant['id'] ]
			: array();
		return self::weekly_role_conflict( $roles, $role, $part, $participant, $context['chairmanId'] ?? null, $duties );
	}

	/**
	 * Evaluate non-overridable same-week pairing conflicts for one candidate.
	 *
	 * Even when an overseer enables the manual same-week override, someone on a
	 * major teaching part (Treasures talk, Spiritual Gems, or Living as
	 * Christians discussion/talk/Local Needs) may not also take the Congregation
	 * Bible Study (conductor or reader), and one person may not both conduct
	 * and read the Congregation Bible Study in the same week. The classrooms run
	 * at the same time, so nobody can have duties in two of them. The parts
	 * before and after the student parts are in the main hall for everyone, so a
	 * counselor may have one of those after a review, as the chairman may.
	 *
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $part        Meeting-part row.
	 * @param string              $role        Proposed assignment role.
	 * @param array<string,mixed> $context     Preloaded current-week context.
	 * @param string              $classroom   Classroom of the proposed slot.
	 */
	private static function candidate_has_prohibited_same_week_conflict( array $participant, array $part, string $role, array $context, string $classroom ): bool {
		$duties = is_array( $context['duties'][ $participant['id'] ] ?? null )
			? $context['duties'][ $participant['id'] ]
			: array();
		return self::prohibited_same_week_conflict( $part, $role, $duties, $classroom );
	}

	/**
	 * Whether a proposed part and role violate a hard same-week exclusion.
	 *
	 * @param array<string,mixed>                                                        $part      Proposed meeting-part row.
	 * @param string                                                                     $role      Proposed assignment role.
	 * @param list<array{role:string,partType:string,section?:string,classroom?:string}> $duties    Existing same-week duties.
	 * @param string                                                                     $classroom Classroom of the proposed slot.
	 */
	private static function prohibited_same_week_conflict( array $part, string $role, array $duties, string $classroom = 'main' ): bool {
		$proposed_type           = (string) ( $part['part_type'] ?? '' );
		$proposed_section        = (string) ( $part['section'] ?? '' );
		$proposed_is_cbs         = self::is_cbs_duty( $proposed_type, $role );
		$proposed_major_teaching = self::is_major_teaching_part( $proposed_type, $proposed_section );
		foreach ( $duties as $duty ) {
			$duty_type    = (string) ( $duty['partType'] ?? '' );
			$duty_role    = (string) ( $duty['role'] ?? '' );
			$duty_section = (string) ( $duty['section'] ?? '' );
			$duty_is_cbs  = self::is_cbs_duty( $duty_type, $duty_role );
			if ( self::is_in_another_classroom( $part, $role, $classroom, $duty ) ) {
				return true;
			}
			if ( self::is_counselor_with_second_post( $role, $duty_role ) ) {
				return true;
			}
			if ( $proposed_is_cbs && ( $duty_is_cbs || self::is_major_teaching_part( $duty_type, $duty_section ) ) ) {
				return true;
			}
			if ( $proposed_major_teaching && $duty_is_cbs ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Throw the conflict error when a hard same-week exclusion blocks a save.
	 *
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $part        Proposed meeting-part row.
	 * @param string              $role        Proposed assignment role.
	 * @param array<string,mixed> $context     Preloaded current-week context.
	 * @param string              $classroom   Classroom of the proposed slot.
	 * @throws Domain_Error Always throws with a non-overridable conflict explanation.
	 */
	private static function throw_prohibited_same_week_conflict( array $participant, array $part, string $role, array $context, string $classroom ): never {
		$proposed_is_cbs = self::is_cbs_duty( (string) ( $part['part_type'] ?? '' ), $role );
		$duties          = is_array( $context['duties'][ $participant['id'] ] ?? null )
			? $context['duties'][ $participant['id'] ]
			: array();
		foreach ( $duties as $duty ) {
			if ( self::is_counselor_with_second_post( $role, (string) ( $duty['role'] ?? '' ) ) ) {
				throw new Domain_Error( 'An Auxiliary Classroom Counselor cannot also be the chairman or the counselor of another classroom in the same week.', 409, 'not_eligible' );
			}
		}
		foreach ( $duties as $duty ) {
			if ( self::is_in_another_classroom( $part, $role, $classroom, $duty ) ) {
				throw new Domain_Error( 'A participant cannot be in two classrooms at the same time. During the student parts the chairman stays in the main hall and a counselor in his own classroom.', 409, 'not_eligible' );
			}
		}
		if ( $proposed_is_cbs ) {
			foreach ( $duties as $duty ) {
				if ( self::is_cbs_duty( (string) ( $duty['partType'] ?? '' ), (string) ( $duty['role'] ?? '' ) ) ) {
					throw new Domain_Error( 'A participant cannot both conduct and read for the Congregation Bible Study in the same week.', 409, 'not_eligible' );
				}
			}
		}
		throw new Domain_Error( 'A participant assigned to Treasures, Spiritual Gems, or a Living as Christians teaching part cannot also be assigned to the Congregation Bible Study in the same week.', 409, 'not_eligible' );
	}

	/**
	 * Whether a proposed slot and an existing duty put someone in two classrooms at the same time.
	 *
	 * @param array<string,mixed> $part      Proposed meeting-part row.
	 * @param string              $role      Proposed assignment role.
	 * @param string              $classroom Classroom of the proposed slot.
	 * @param array<string,mixed> $duty      Existing same-week duty.
	 */
	private static function is_in_another_classroom( array $part, string $role, string $classroom, array $duty ): bool {
		return (string) ( $duty['classroom'] ?? 'main' ) !== $classroom
			&& self::is_duty_during_student_parts( $part, $role )
			&& self::is_duty_during_student_parts( $duty, (string) ( $duty['role'] ?? '' ) );
	}

	/**
	 * Whether a duty keeps someone in its classroom while the classrooms run.
	 *
	 * That is every student part, by its type: the student of a ministry talk is
	 * stored as its speaker. The chairman in the main hall and the counselor of an
	 * auxiliary classroom stay for all student parts.
	 *
	 * @param array<string,mixed> $part Meeting-part row or same-week duty.
	 * @param string              $role Assignment role.
	 */
	private static function is_duty_during_student_parts( array $part, string $role ): bool {
		return in_array( $role, array( 'chairman', 'counselor' ), true ) || self::is_student_classroom_part( $part );
	}

	/**
	 * Whether two duties make one person a counselor and also the chairman or a second counselor.
	 *
	 * Each of them stays in one room for all student parts.
	 *
	 * @param string $role      Proposed assignment role.
	 * @param string $duty_role Role of an existing same-week duty.
	 */
	private static function is_counselor_with_second_post( string $role, string $duty_role ): bool {
		$posts = array( 'counselor', 'chairman' );
		return in_array( $role, $posts, true )
			&& in_array( $duty_role, $posts, true )
			&& ( 'counselor' === $role || 'counselor' === $duty_role );
	}

	/**
	 * Whether a part and role represent Congregation Bible Study conductor or reader.
	 *
	 * @param string $part_type Meeting-part type.
	 * @param string $role      Assignment role.
	 */
	private static function is_cbs_duty( string $part_type, string $role ): bool {
		return 'cbs' === $part_type && in_array( $role, array( 'conductor', 'reader' ), true );
	}

	/**
	 * Whether a midweek part is a major teaching part barred from pairing with CBS.
	 *
	 * Covers Treasures from God's Word talks, Spiritual Gems, and Living as
	 * Christians discussions, talks, and Local Needs. Excludes chairman,
	 * prayers, student Bible readings, ministry parts, and video introductions.
	 *
	 * @param string $part_type Meeting-part type.
	 * @param string $section   Meeting section.
	 */
	private static function is_major_teaching_part( string $part_type, string $section ): bool {
		return match ( $part_type ) {
			'gems', 'discussion', 'localNeeds' => true,
			'talk' => in_array( $section, array( 'treasures', 'living' ), true ),
			default => false,
		};
	}

	/**
	 * Bind a manual override to the exact same-week details shown to the editor.
	 *
	 * @param array<string,mixed> $history     Preloaded assignment history.
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $part        Proposed meeting part.
	 * @param string              $role        Proposed assignment role.
	 */
	private static function same_week_conflict_token( array $history, array $participant, array $part, string $role ): string {
		$assignment_context = self::assignment_context_for_candidate( $history, (string) $participant['id'] );
		return self::canonical_hash(
			array(
				'version'       => 1,
				'participantId' => (string) $participant['id'],
				'meetingWeekId' => (string) $part['meeting_week_id'],
				'meetingPartId' => (string) $part['id'],
				'role'          => $role,
				'assignments'   => $assignment_context['currentWeek'],
			)
		);
	}

	/**
	 * Reject an override when its reviewed same-week assignment set is stale.
	 *
	 * @param string              $expected    Client-observed state token.
	 * @param array<string,mixed> $history     Fresh assignment history.
	 * @param array<string,mixed> $participant Locked participant row.
	 * @param array<string,mixed> $part        Locked meeting-part row.
	 * @param string              $role        Proposed assignment role.
	 * @throws Domain_Error When another write changed the reviewed state.
	 */
	private static function assert_same_week_conflict_state(
		string $expected,
		array $history,
		array $participant,
		array $part,
		string $role
	): void {
		$current = self::same_week_conflict_token( $history, $participant, $part, $role );
		if ( ! hash_equals( $current, $expected ) ) {
			throw new Domain_Error(
				'This person’s same-week assignments changed. Reload potential replacements and review them again.',
				409,
				'same_week_conflict_changed'
			);
		}
	}

	/**
	 * Return the effective rating threshold for a role.
	 *
	 * @param array<string,mixed> $part Meeting-part row.
	 * @param string              $role Assignment role.
	 */
	private static function effective_min_rating( array $part, string $role ): int {
		if ( 'counselor' === $role ) {
			return 1;
		}
		return 'cbs' === $part['part_type'] && 'reader' === $role ? 2 : (int) $part['min_rating'];
	}

	/**
	 * Whether auto-fill should treat a part as a paired ministry demonstration.
	 *
	 * Manual assignment remains intentionally outside this policy so an overseer
	 * can make a deliberate exception without changing the imported part.
	 *
	 * @param array<string,mixed> $part Meeting-part row.
	 */
	private static function is_auto_ministry_demonstration( array $part ): bool {
		return 'ministry' === (string) ( $part['section'] ?? '' )
			&& ! empty( $part['requires_assistant'] )
			&& in_array(
				(string) ( $part['part_type'] ?? '' ),
				array( 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ),
				true
			);
	}

	/**
	 * Resolve the existing counterpart gender for a paired ministry demonstration.
	 *
	 * Fails closed when a counterpart references a participant whose locked row or
	 * gender cannot be trusted instead of creating a potentially mixed pair.
	 *
	 * @param array<string,mixed>                              $part                           Meeting-part row.
	 * @param string                                           $role                           Slot role being filled.
	 * @param array<string,array<string,array<string,string>>> $assignment_participant_by_slot Participant IDs keyed by part, classroom, and role.
	 * @param array<string,array<string,mixed>>                $participants_by_id             Locked participant rows keyed by ID.
	 * @param string                                           $classroom                      Classroom identifier.
	 *
	 * @return string|null M/F, an empty string for an invalid counterpart, or null when empty/not applicable.
	 */
	private static function auto_ministry_counterpart_gender( array $part, string $role, array $assignment_participant_by_slot, array $participants_by_id, string $classroom = 'main' ): ?string {
		if ( ! self::is_auto_ministry_demonstration( $part ) || ! in_array( $role, array( 'student', 'assistant' ), true ) ) {
			return null;
		}
		$counterpart_role = 'student' === $role ? 'assistant' : 'student';
		$part_slots       = $assignment_participant_by_slot[ (string) ( $part['id'] ?? '' ) ] ?? array();
		$participant_id   = '';
		if ( isset( $part_slots[ $classroom ] ) && is_array( $part_slots[ $classroom ] ) ) {
			$participant_id = (string) ( $part_slots[ $classroom ][ $counterpart_role ] ?? '' );
		} elseif ( 'main' === $classroom && isset( $part_slots[ $counterpart_role ] ) && is_string( $part_slots[ $counterpart_role ] ) ) {
			$participant_id = $part_slots[ $counterpart_role ];
		}
		if ( '' === $participant_id ) {
			return null;
		}
		$gender = (string) ( $participants_by_id[ $participant_id ]['gender'] ?? '' );
		return in_array( $gender, array( 'M', 'F' ), true ) ? $gender : '';
	}

	/**
	 * Enforce same-gender ministry pairs during auto-fill only.
	 *
	 * A student may start an empty pair. An assistant requires an assigned
	 * student, and either role must match an already assigned counterpart.
	 *
	 * @param array<string,mixed> $participant        Candidate participant row.
	 * @param array<string,mixed> $part               Meeting-part row.
	 * @param string              $role               Slot role being filled.
	 * @param string|null         $counterpart_gender  Existing counterpart gender, empty when invalid.
	 */
	private static function auto_ministry_gender_allowed( array $participant, array $part, string $role, ?string $counterpart_gender ): bool {
		if ( ! self::is_auto_ministry_demonstration( $part ) || ! in_array( $role, array( 'student', 'assistant' ), true ) ) {
			return true;
		}
		$gender = (string) ( $participant['gender'] ?? '' );
		if ( ! in_array( $gender, array( 'M', 'F' ), true ) ) {
			return false;
		}
		if ( null !== $counterpart_gender ) {
			return $gender === $counterpart_gender;
		}
		if ( 'student' !== $role ) {
			return false;
		}
		return 'explainingBeliefs' === (string) ( $part['part_type'] ?? '' ) || 'F' === $gender;
	}

	/**
	 * Remove starter candidates who cannot form a same-gender pair.
	 *
	 * Student and assistant eligibility is identical for these ministry parts,
	 * so two eligible unused candidates of one gender guarantee a distinct
	 * counterpart remains after the student is selected.
	 *
	 * @param array<int,array<string,mixed>> $candidates Eligible starter candidates.
	 * @return array<int,array<string,mixed>> Pairable starter candidates.
	 */
	private static function pairable_auto_ministry_students( array $candidates ): array {
		$gender_counts = array(
			'M' => 0,
			'F' => 0,
		);
		foreach ( $candidates as $candidate ) {
			$gender = (string) ( $candidate['gender'] ?? '' );
			if ( isset( $gender_counts[ $gender ] ) ) {
				++$gender_counts[ $gender ];
			}
		}
		return array_values(
			array_filter(
				$candidates,
				static fn( array $candidate ): bool => 2 <= ( $gender_counts[ (string) ( $candidate['gender'] ?? '' ) ] ?? 0 )
			)
		);
	}

	/**
	 * Choose the pair gender with the fewest previous-week fallbacks.
	 *
	 * Routine demonstrations already contain only sisters at this point.
	 * Explaining Beliefs can contain both genders, so compare the best two
	 * candidates in each group before retaining the existing fair-score order
	 * within the selected group.
	 *
	 * @param array<int,array<string,mixed>> $candidates Fair-score ordered candidates.
	 * @param array<string,mixed>            $history    Assignment history.
	 * @return array<int,array<string,mixed>> Pair-aware candidate order.
	 */
	private static function prioritize_auto_ministry_pair_candidates( array $candidates, array $history ): array {
		$by_gender = array(
			'F' => array(),
			'M' => array(),
		);
		$positions = array(
			'F' => array(),
			'M' => array(),
		);
		foreach ( $candidates as $position => $candidate ) {
			$gender = (string) ( $candidate['gender'] ?? '' );
			if ( isset( $by_gender[ $gender ] ) ) {
				$by_gender[ $gender ][] = $candidate;
				$positions[ $gender ][] = $position;
			}
		}

		$selected_gender = null;
		$selected_score  = null;
		foreach ( array( 'F', 'M' ) as $gender ) {
			if ( count( $by_gender[ $gender ] ) < 2 ) {
				continue;
			}
			$pair  = array_slice( $by_gender[ $gender ], 0, 2 );
			$score = array(
				( isset( $history['previousWeek'][ $pair[0]['id'] ] ) ? 1 : 0 )
					+ ( isset( $history['previousWeek'][ $pair[1]['id'] ] ) ? 1 : 0 ),
				$positions[ $gender ][0],
				$positions[ $gender ][1],
			);
			if (
				null === $selected_score
				|| $score[0] < $selected_score[0]
				|| ( $score[0] === $selected_score[0] && $score[1] < $selected_score[1] )
				|| ( $score[0] === $selected_score[0] && $score[1] === $selected_score[1] && $score[2] < $selected_score[2] )
			) {
				$selected_gender = $gender;
				$selected_score  = $score;
			}
		}
		if ( null === $selected_gender ) {
			return $candidates;
		}
		$other_gender = 'F' === $selected_gender ? 'M' : 'F';
		return array_merge( $by_gender[ $selected_gender ], $by_gender[ $other_gender ] );
	}

	/**
	 * Whether a part type is exempt from consecutive-type blocking.
	 *
	 * @param string $part_type Meeting-part type.
	 * @param string $role      Assignment role.
	 */
	private static function repeat_exempt_values( string $part_type, string $role ): bool {
		return in_array( $part_type, array( 'prayer', 'song' ), true )
			|| ( 'chairman' === $role && in_array( $part_type, self::CHAIRMAN_DERIVED_TYPES, true ) );
	}

	/**
	 * Return the consecutive-week repeat key for one assignment slot.
	 *
	 * The adjacent-week rule exists to stop someone carrying the same kind of
	 * part two meetings running. Congregation Bible Study is the one part type
	 * whose roles are separate duties with separate approvals: conducting the
	 * study is a teaching assignment and reading for it is not, so each role
	 * gets its own key. Conducting one week no longer blocks reading the next,
	 * while conductor-to-conductor and reader-to-reader repeats stay blocked.
	 *
	 * Every other part type keeps a single key, which deliberately keeps the
	 * student and assistant halves of one ministry demonstration blocking each
	 * other across adjacent weeks.
	 *
	 * @param string $part_type Meeting-part type.
	 * @param string $role      Assignment role.
	 *
	 * @return string Repeat key used for adjacent-week blocking.
	 */
	private static function adjacent_repeat_key( string $part_type, string $role ): string {
		if ( 'counselor' === $role ) {
			return 'counselor';
		}
		return 'cbs' === $part_type ? $part_type . ':' . $role : $part_type;
	}

	/**
	 * Determine whether current-week roles conflict with a proposed slot.
	 *
	 * @param array               $used        Roles already assigned to the participant.
	 * @param string              $role        Proposed role.
	 * @param array<string,mixed> $part        Proposed part.
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param string|null         $chairman_id Current week's chairman.
	 * @param array               $duties      Existing duties with their semantic part types.
	 * @phpstan-param list<string> $used
	 * @phpstan-param list<array{role:string,partType:string,section?:string}> $duties
	 */
	private static function weekly_role_conflict( array $used, string $role, array $part, array $participant, ?string $chairman_id, array $duties = array() ): bool {
		if ( 'chairman' === $role && in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true ) ) {
			return false;
		}
		if ( 'prayer' === $role ) {
			return in_array( 'prayer', $used, true );
		}
		$is_approved_chairman  = 'M' === $participant['gender']
			&& ! empty( $participant['is_approved_chairman'] );
		$is_chairman_companion = $is_approved_chairman
			&& self::chairman_companion_allowed_for_participant( (string) $part['part_type'], $participant )
			&& (string) $chairman_id === (string) $participant['id'];
		$is_primary_chairman   = $is_approved_chairman
			&& 'chairman' === $role
			&& 'chairman' === $part['part_type'];
		$companion_available   = $is_primary_chairman && array() !== array_filter(
			$duties,
			static fn( array $duty ): bool => 'speaker' === $duty['role']
				&& self::chairman_companion_allowed_for_participant( $duty['partType'], $participant )
		);
		foreach ( $used as $used_role ) {
			if ( 'prayer' === $used_role ) {
				continue;
			}
			if ( $is_chairman_companion && 'chairman' === $used_role ) {
				continue;
			}
			if ( $companion_available && 'speaker' === $used_role ) {
				$companion_available = false;
				continue;
			}
			return true;
		}
		return false;
	}

	/**
	 * Whether a duty may be paired with the same week's chairman.
	 *
	 * @param string              $part_type   Existing or proposed part type.
	 * @param array<string,mixed> $participant Participant rule row.
	 */
	private static function chairman_companion_allowed_for_participant( string $part_type, array $participant ): bool {
		return match ( $part_type ) {
			'localNeeds' => ! empty( $participant['is_approved_local_needs'] ),
			// Introducing a video is the chairman's default duty.
			'livingVideo' => true,
			'whatWouldYouSay' => ! empty( $participant['is_approved_what_would_you_say'] )
				&& ( ! empty( $participant['is_elder'] ) || ! empty( $participant['is_ministerial_servant'] ) ),
			default => false,
		};
	}

	/**
	 * Defer auto-fill combinations that would pair prayer with another weekly duty.
	 *
	 * This is a preference rather than an eligibility rule: manual assignment can
	 * still deliberately create the combination, and auto-fill can use it when no
	 * otherwise-unassigned eligible brother remains.
	 *
	 * @param array<int,string> $used_roles Roles already assigned this week.
	 * @param string            $role       Proposed assignment role.
	 */
	private static function should_defer_auto_prayer_overlap( array $used_roles, string $role ): bool {
		if ( 'prayer' === $role ) {
			return array() !== $used_roles;
		}

		return in_array( 'prayer', $used_roles, true );
	}

	/**
	 * Load current-week roles and the actual chairman in one bounded query.
	 *
	 * @param string                   $week_id            Meeting-week identifier.
	 * @param string|null              $exclude_assignment Assignment omitted while replacing a slot.
	 * @param array<string,mixed>|null $week               Already loaded meeting-week row.
	 *
	 * @return array{roles:array<string,list<string>>,duties:array<string,list<array{role:string,partType:string,section:string,classroom:string}>>,chairmanId:?string}
	 * @throws \RuntimeException When the complete assignment context cannot be read.
	 */
	private static function week_assignment_context( string $week_id, ?string $exclude_assignment = null, ?array $week = null ): array {
		global $wpdb;
		$assignments = Tables::name( 'assignments' );
		$parts       = Tables::name( 'meeting_parts' );
		Db::clear_error();
		if ( null === $exclude_assignment ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT a.id,a.participant_id,a.role,a.classroom,mp.part_type,mp.section FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id WHERE mp.meeting_week_id = %s LIMIT 3001', $assignments, $parts, $week_id ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT a.id,a.participant_id,a.role,a.classroom,mp.part_type,mp.section FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id WHERE mp.meeting_week_id = %s AND a.id <> %s LIMIT 3001', $assignments, $parts, $week_id, $exclude_assignment ), ARRAY_A );
		}
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The meeting-week assignment context could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The meeting-week assignment context is too large to evaluate safely.' );
		}
		$context       = array(
			'roles'      => array(),
			'duties'     => array(),
			'chairmanId' => null,
		);
		$week        ??= self::week_row( $week_id );
		$circuit_visit = self::week_is_circuit_visit( $week );
		foreach ( $rows as $row ) {
			if ( $circuit_visit && 'cbs' === ( $row['part_type'] ?? null ) ) {
				continue;
			}
			$context['roles'][ $row['participant_id'] ][]  = (string) $row['role'];
			$context['duties'][ $row['participant_id'] ][] = array(
				'role'      => (string) $row['role'],
				'partType'  => (string) $row['part_type'],
				'section'   => (string) ( $row['section'] ?? '' ),
				'classroom' => self::normalize_classroom( $row['classroom'] ?? 'main' ),
			);
			if ( 'chairman' === $row['part_type'] && 'chairman' === $row['role'] ) {
				$context['chairmanId'] = (string) $row['participant_id'];
			}
		}
		return $context;
	}

	/**
	 * Load participants with a support duty in the target meeting week.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @return array<string,bool> Participant-ID set.
	 * @throws \RuntimeException When the complete support-duty set cannot be read.
	 */
	private static function support_participants( string $week_id ): array {
		global $wpdb;
		$table = Tables::name( 'support_assignments' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id,role FROM %i WHERE meeting_week_id = %s ORDER BY participant_id,role LIMIT 3001',
				$table,
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The meeting-week support duties could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The meeting-week support duties are too large to evaluate safely.' );
		}
		$participants = array();
		foreach ( $rows as $row ) {
			if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'midweek' ) ) {
				$participants[ (string) ( $row['participant_id'] ?? '' ) ] = true;
			}
		}
		unset( $participants[''] );
		return $participants;
	}

	/**
	 * Current-read support duties for the complete auto-fill candidate pool.
	 *
	 * Candidate participant rows and relevant assignment rows are already locked in
	 * canonical order. One bounded locking read therefore preserves cross-domain
	 * conflict safety without querying once for every candidate and slot.
	 *
	 * @param string $week_id        Meeting-week identifier.
	 * @param array  $participant_ids Locked auto-fill candidate identifiers.
	 * @phpstan-param list<string> $participant_ids
	 * @return array<string,bool> Participant-ID set.
	 * @throws \RuntimeException When the complete support-duty set cannot be read.
	 */
	private static function locked_auto_assign_support_participants( string $week_id, array $participant_ids ): array {
		global $wpdb;
		$participant_ids = array_values(
			array_unique(
				array_map(
					static fn( mixed $participant_id ): string => Input::id( $participant_id, 'participantId' ),
					$participant_ids
				)
			)
		);
		sort( $participant_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The support-duty candidate list is too large to evaluate safely.' );
		}

		$table = Tables::name( 'support_assignments' );
		$in    = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args  = array_merge( array( $table, $week_id ), $participant_ids );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated participant IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,participant_id,role FROM %i WHERE meeting_week_id = %s AND participant_id IN ($in) ORDER BY BINARY id LIMIT 3001 FOR UPDATE",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The auto-fill support duties could not be locked safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The auto-fill support-duty set is too large to evaluate safely.' );
		}
		$participants = array();
		$known_ids    = array_fill_keys( $participant_ids, true );
		foreach ( $rows as $row ) {
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( ! isset( $known_ids[ $participant_id ] ) ) {
				throw new \RuntimeException( 'The locked support-duty set contains an unexpected participant.' );
			}
			if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'midweek' ) ) {
				$participants[ $participant_id ] = true;
			}
		}
		return $participants;
	}

	/**
	 * Current-read whether a locked participant already has a support duty.
	 *
	 * Meeting and support mutations both lock the meeting-week row before the
	 * participant row, so this locking read closes the cross-domain race safely.
	 *
	 * @param string $participant_id Participant identifier already locked by the caller.
	 * @param string $week_id        Meeting-week identifier already locked by the caller.
	 * @throws \RuntimeException When the support-duty read fails.
	 */
	private static function has_support_duty( string $participant_id, string $week_id ): bool {
		global $wpdb;
		$table = Tables::name( 'support_assignments' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT role FROM %i WHERE meeting_week_id = %s AND participant_id = %s ORDER BY role LIMIT 33 FOR UPDATE',
				$table,
				$week_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The participant support-duty conflict could not be checked safely.' );
		}
		if ( count( $rows ) > 32 ) {
			throw new \RuntimeException( 'The participant support-duty conflict set is too large to evaluate safely.' );
		}
		foreach ( $rows as $row ) {
			if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'midweek' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Current-read relevant assignment conflicts for every locked auto-fill candidate.
	 *
	 * Unlike a normal consistent read, FOR UPDATE sees assignments committed while
	 * auto-assignment was waiting for participant row locks. Reading the complete
	 * candidate union once keeps that concurrency guarantee without two database
	 * round trips for every candidate considered by every empty slot.
	 *
	 * @param array       $participant_ids       Participant identifiers already locked by the caller.
	 * @param string      $week_id               Current meeting-week identifier.
	 * @param array       $adjacent_week_ids     Chronologically adjacent week IDs.
	 * @param string|null $previous_week_id      Nearest chronologically previous week ID.
	 * @param array       $circuit_visit_week_ids Weeks whose stored CBS rows are dormant.
	 * @phpstan-param list<string> $participant_ids
	 * @phpstan-param list<string> $adjacent_week_ids
	 * @phpstan-param list<string> $circuit_visit_week_ids
	 *
	 * The `adjacentTypes` keys come from {@see self::adjacent_repeat_key()}.
	 *
	 * @return array<string,array{roles:list<string>,duties:list<array{role:string,partType:string,section:string,classroom:string}>,adjacentTypes:array<string,bool>,previousWeek:bool}> Current participant state keyed by ID.
	 * @throws \RuntimeException When the locking conflict read fails.
	 */
	private static function locked_auto_assign_candidate_states( array $participant_ids, string $week_id, array $adjacent_week_ids, ?string $previous_week_id, array $circuit_visit_week_ids = array() ): array {
		global $wpdb;
		$participant_ids = array_values(
			array_unique(
				array_map(
					static fn( mixed $participant_id ): string => Input::id( $participant_id, 'participantId' ),
					$participant_ids
				)
			)
		);
		sort( $participant_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The assignment-conflict candidate list is too large to evaluate safely.' );
		}

		$assignments = Tables::name( 'assignments' );
		$parts       = Tables::name( 'meeting_parts' );
		$week_ids    = array_values(
			array_unique(
				array_map(
					static fn( mixed $candidate_week_id ): string => Input::id( $candidate_week_id, 'weekId' ),
					array_merge( array( $week_id ), $adjacent_week_ids )
				)
			)
		);
		if ( count( $week_ids ) > 3 ) {
			throw new \RuntimeException( 'The adjacent assignment-conflict week list is too large to evaluate safely.' );
		}
		$week_in        = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$participant_in = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args           = array_merge( array( $assignments, $parts ), $week_ids, $participant_ids );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated week and participant IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated values are generated lists of %s placeholders.
				"SELECT a.id,a.participant_id,a.role,a.classroom,p.part_type,p.meeting_week_id,p.section FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id IN ($week_in) AND a.participant_id IN ($participant_in) ORDER BY BINARY a.id LIMIT 9001 FOR UPDATE",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Auto-fill participant assignment conflicts could not be locked safely.' );
		}
		if ( count( $rows ) > self::AUTO_ASSIGN_CONFLICT_ROW_LIMIT ) {
			throw new \RuntimeException( 'The auto-fill participant assignment-conflict set is too large to evaluate safely.' );
		}
		$states       = array();
		$known_ids    = array_fill_keys( $participant_ids, true );
		$adjacent_ids = array_fill_keys( $adjacent_week_ids, true );
		$circuit_ids  = array_fill_keys( array_map( 'strval', $circuit_visit_week_ids ), true );
		foreach ( $rows as $row ) {
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( ! isset( $known_ids[ $participant_id ] ) ) {
				throw new \RuntimeException( 'The locked assignment-conflict set contains an unexpected participant.' );
			}
			if ( ! isset( $states[ $participant_id ] ) ) {
				$states[ $participant_id ] = array(
					'roles'         => array(),
					'duties'        => array(),
					'adjacentTypes' => array(),
					'previousWeek'  => false,
				);
			}
			$row_week_id = (string) $row['meeting_week_id'];
			if ( 'cbs' === ( $row['part_type'] ?? null ) && isset( $circuit_ids[ $row_week_id ] ) ) {
				continue;
			}
			if ( $week_id === $row_week_id ) {
				$states[ $participant_id ]['roles'][]  = (string) $row['role'];
				$states[ $participant_id ]['duties'][] = array(
					'role'      => (string) $row['role'],
					'partType'  => (string) $row['part_type'],
					'section'   => (string) ( $row['section'] ?? '' ),
					'classroom' => self::normalize_classroom( $row['classroom'] ?? 'main' ),
				);
				continue;
			}
			if ( ! isset( $adjacent_ids[ $row_week_id ] ) ) {
				continue;
			}
			$is_cascade = 'chairman' === $row['role'] && in_array( $row['part_type'], self::CHAIRMAN_DERIVED_TYPES, true );
			if ( $row_week_id === $previous_week_id && ! $is_cascade ) {
				$states[ $participant_id ]['previousWeek'] = true;
			}
			if ( $is_cascade || self::repeat_exempt_values( (string) $row['part_type'], (string) $row['role'] ) ) {
				continue;
			}
			$states[ $participant_id ]['adjacentTypes'][ self::adjacent_repeat_key( (string) $row['part_type'], (string) $row['role'] ) ] = true;
		}
		return $states;
	}

	/**
	 * Determine whether a participant is available during a meeting week.
	 *
	 * @param array<string,mixed>      $p                 Participant rule row.
	 * @param array<string,mixed>      $week              Meeting-week database row.
	 * @param bool                     $include_sunday    Whether configured weekend availability is required.
	 * @param array<string,mixed>|null $operational_state Optional pre-resolved operational week state.
	 *
	 * @return bool Whether the participant is available.
	 */
	public static function available_for_rules( array $p, array $week, bool $include_sunday, ?array $operational_state = null ): bool {
		$dates = null !== $operational_state ? $operational_state : self::operational_week_state_for_rules( $week );
		if ( null === $dates || ! isset( $dates['effectiveMeeting'] ) ) {
			return false;
		}
		if ( ! self::available_on_date_for_rules( $p, (string) $dates['effectiveMeeting'], 'midweek' ) ) {
			return false;
		}
		return ! $include_sunday
			|| true === ( $dates['weekendCancelled'] ?? false )
			|| self::available_on_date_for_rules( $p, (string) ( $dates['weekend'] ?? '' ), 'weekend' );
	}

	/**
	 * Determine whether a participant is available on one exact meeting date.
	 *
	 * Weekend public-talk duties must not inherit the support roster's stricter
	 * midweek-and-weekend availability requirement. The legacy `thursday` and
	 * `sunday` scope aliases remain accepted. Invalid dates, stored scopes, and
	 * requested scopes fail closed so this helper is safe for authoritative rules.
	 *
	 * @param array<string,mixed> $p    Participant rule row.
	 * @param string              $date ISO calendar date.
	 * @param string              $day  Meeting-day availability scope.
	 */
	public static function available_on_date_for_rules( array $p, string $date, string $day ): bool {
		try {
			$day = Congregation_Profile::normalize_away_scope( $day );
		} catch ( \Throwable ) {
			return false;
		}
		$calendar = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $calendar || $calendar->format( 'Y-m-d' ) !== $date ) {
			return false;
		}
		if ( false === ( $p['availabilityReadable'] ?? null ) ) {
			return false;
		}
		if ( array_key_exists( 'away_periods_parsed', $p ) ) {
			if ( ! is_array( $p['away_periods_parsed'] ) ) {
				return false;
			}
			$periods = $p['away_periods_parsed'];
		} else {
			$periods = json_decode( (string) ( $p['away_periods'] ?? '[]' ), true );
		}
		if ( ! empty( $p['join_date'] ) && $date < $p['join_date'] ) {
			return false;
		}
		if ( ! empty( $p['leave_date'] ) && $date > $p['leave_date'] ) {
			return false;
		}
		foreach ( is_array( $periods ) ? $periods : array() as $period ) {
			if ( ! is_array( $period ) ) {
				return false;
			}
			try {
				$scope = Congregation_Profile::normalize_away_scope( (string) ( $period['days'] ?? 'both' ) );
			} catch ( \Throwable ) {
				return false;
			}
			if ( ( 'both' === $scope || $day === $scope ) && $date >= ( $period['start'] ?? '' ) && $date <= ( $period['end'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolve a workbook week label to its rules date in ISO format.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 *
	 * @return string|null ISO date, or null when the label cannot be parsed.
	 */
	public static function week_iso_for_rules( array $week ): ?string {
		$dates = Support_Digests::resolved_dates( $week );
		return null === $dates ? null : $dates['meeting'];
	}

	/**
	 * Resolve the stable Monday-start chronology key for a workbook week.
	 *
	 * Meeting dates can move inside their week for a circuit visit. Rotation,
	 * repeat, and missing-week rules therefore compare week starts rather than
	 * assuming every operational midweek date remains seven days apart.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 */
	public static function week_start_for_rules( array $week ): ?string {
		$dates = Support_Digests::resolved_dates( $week );
		return null === $dates ? null : $dates['start'];
	}

	/**
	 * Resolve an event-aware operational state without changing workbook identity.
	 *
	 * The underlying event projection caches its bounded read for the request, so
	 * repeated participant eligibility checks for one week do not query per
	 * candidate. Compound callers should still use the batch API directly.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 * @return array<string,mixed>|null Operational state, or null for an unresolved label.
	 */
	public static function operational_week_state_for_rules( array $week ): ?array {
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			return null;
		}
		return Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];
	}

	/**
	 * Require a meeting-week label whose stored month and year resolve safely.
	 *
	 * @param array<string,mixed> $week Meeting-week row or pending values.
	 * @throws Domain_Error When the week label cannot be resolved.
	 */
	private static function assert_resolved_week_date( array $week ): void {
		if ( null === self::week_iso_for_rules( $week ) ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved. Use a workbook-style label such as "July 13-19" that matches its month and year.', 409, 'week_date_unresolved' );
		}
	}

	/**
	 * Canonicalize stored month/year to the configured midweek meeting date.
	 *
	 * Month/year remain useful as the date resolver's year-boundary anchor on
	 * input. Persisting the resolved midweek period keeps indexed storage,
	 * schedule-period reads, imports, and exports consistent.
	 *
	 * @param array<string,mixed> $week Meeting-week row or pending values.
	 * @return array<string,mixed> Week with canonical meeting month/year.
	 * @throws Domain_Error When the week label cannot be resolved.
	 */
	private static function normalize_week_storage_period( array $week ): array {
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved. Use a workbook-style label such as "July 13-19" that matches its month and year.', 409, 'week_date_unresolved' );
		}
		$period       = Schedule_Period::for_week( $week );
		$meeting_year = (int) substr( $dates['meeting'], 0, 4 );
		if (
			null === $period
			|| $meeting_year < 2000
			|| $meeting_year > 2200
			|| $period['year'] < 2000
			|| $period['year'] > 2200
		) {
			throw new Domain_Error( 'The resolved meeting week is outside the supported year range.', 409, 'week_date_out_of_range' );
		}
		$week['month'] = (int) substr( $dates['meeting'], 5, 2 );
		$week['year']  = $meeting_year;
		return $week;
	}

	/**
	 * Lock the meeting-week order in the collision-relevant year window.
	 *
	 * @param int $year Prospective meeting-week year; the +/-2 window around it
	 *                  captures every week whose resolved dates could collide.
	 * @return list<array<string,mixed>> Locked meeting-week date rows.
	 * @throws \RuntimeException When the week order cannot be locked safely.
	 */
	private static function locked_week_date_rows( int $year ): array {
		global $wpdb;
		// A stored week's fuzzy label can only resolve into its own year +/-1, so a
		// prospective week in $year can only collide with weeks stored within +/-2
		// years. Locking that window (instead of the whole table) keeps the FOR
		// UPDATE scope and the PHP re-resolution bounded as history grows.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i WHERE year BETWEEN %d AND %d ORDER BY id LIMIT 1001 FOR UPDATE',
				Tables::name( 'meeting_weeks' ),
				$year - 2,
				$year + 2
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The meeting-week date order could not be locked safely.' );
		}
		if ( count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The meeting-week date order is too large to validate safely.' );
		}
		return $rows;
	}

	/**
	 * Reject another stored week resolving to the same midweek or weekend meeting date.
	 *
	 * @param array<string,mixed>            $prospective Prospective meeting-week row.
	 * @param array<int,array<string,mixed>> $week_rows  Locked stored meeting-week rows.
	 * @throws Domain_Error When another week resolves to the same operational dates.
	 */
	private static function assert_unique_resolved_week_dates( array $prospective, array $week_rows ): void {
		$dates = Support_Digests::resolved_dates( $prospective );
		if ( null === $dates ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$id = (string) ( $prospective['id'] ?? '' );
		foreach ( $week_rows as $week ) {
			if ( (string) ( $week['id'] ?? '' ) === $id ) {
				continue;
			}
			$other_dates = Support_Digests::resolved_dates( $week );
			if ( null !== $other_dates && ( $dates['meeting'] === $other_dates['meeting'] || $dates['sunday'] === $other_dates['sunday'] ) ) {
					throw new Domain_Error( 'Another meeting week resolves to the same midweek or weekend meeting date.', 409, 'duplicate_week_date' );
			}
		}
	}

	/**
	 * Reject moving saved duties outside participant congregation dates or onto a conflicting weekend duty.
	 *
	 * @param array<string,mixed> $current     Current meeting-week row.
	 * @param array<string,mixed> $prospective Prospective meeting-week row.
	 * @throws Domain_Error When the new date cannot be resolved or creates a conflict.
	 * @throws \RuntimeException When the operational dates or assignments cannot be read safely.
	 */
	private static function assert_week_date_mutation_compatible( array $current, array $prospective ): void {
		$current_dates     = Support_Digests::resolved_dates( $current );
		$prospective_dates = Support_Digests::resolved_dates( $prospective );
		if ( null === $prospective_dates ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}

		$dates_by_state = array( 'prospective' => $prospective_dates );
		if ( null !== $current_dates ) {
			$dates_by_state['current'] = $current_dates;
		}
		$states = Support_Digests::operational_week_states( $dates_by_state );
		if ( ! isset( $states['prospective'] ) || ! is_array( $states['prospective'] ) ) {
			throw new \RuntimeException( 'The prospective operational meeting dates could not be checked safely.' );
		}
		$prospective_state = $states['prospective'];
		if (
			! array_key_exists( 'effectiveMeeting', $prospective_state )
			|| ( null !== $prospective_state['effectiveMeeting'] && ! is_string( $prospective_state['effectiveMeeting'] ) )
			|| ! isset( $prospective_state['weekend'] )
			|| ! is_string( $prospective_state['weekend'] )
			|| ! array_key_exists( 'cancelled', $prospective_state )
			|| ! is_bool( $prospective_state['cancelled'] )
			|| ! is_bool( $prospective_state['weekendCancelled'] ?? null )
		) {
			throw new \RuntimeException( 'The prospective operational meeting dates could not be checked safely.' );
		}

		$current_state = $states['current'] ?? null;
		if (
			is_array( $current_state )
			&& ( $current_state['effectiveMeeting'] ?? null ) === $prospective_state['effectiveMeeting']
			&& ( $current_state['weekend'] ?? null ) === $prospective_state['weekend']
			&& ( $current_state['cancelled'] ?? null ) === $prospective_state['cancelled']
			&& ( $current_state['weekendCancelled'] ?? null ) === $prospective_state['weekendCancelled']
		) {
			return;
		}

		$week_id             = Input::id( $prospective['id'] ?? '', 'meetingWeekId' );
		$meeting_preview     = self::week_assignment_participant_rows( $week_id, false );
		$support_preview     = self::support_rows_for_weeks( array( $week_id ), false );
		$participant_id_keys = array();
		foreach ( array_merge( $meeting_preview, $support_preview ) as $row ) {
			$participant_id                         = Input::id( $row['participant_id'] ?? '', 'participantId' );
			$participant_id_keys[ $participant_id ] = true;
		}
		$participant_ids = array_keys( $participant_id_keys );
		sort( $participant_ids, SORT_STRING );
		$participants = self::participant_rows_for_ids( $participant_ids, true, true );

		$meeting_rows = self::week_assignment_participant_rows( $week_id, true );
		self::assert_assignment_row_set_snapshot(
			$meeting_preview,
			$meeting_rows,
			$participant_ids,
			'Meeting assignments changed while their participants were being locked. Reload and try again.'
		);
		$support_rows = self::support_rows_for_weeks( array( $week_id ), true );
		self::assert_assignment_row_set_snapshot(
			$support_preview,
			$support_rows,
			$participant_ids,
			'Support duties changed while their participants were being locked. Reload and try again.'
		);

		self::assert_week_date_mutation_participant_dates( $meeting_rows, $support_rows, $participants, $prospective_state );
		self::assert_support_public_talk_compatible( $week_id, $prospective_state['weekend'], $support_rows );
	}

	/**
	 * Read and optionally lock support rows for weeks involved in a cross-domain date check.
	 *
	 * @param string[] $week_ids Affected meeting-week IDs.
	 * @param bool     $for_update Whether to lock the support rows.
	 * @return list<array<string,mixed>> Support-assignment rows.
	 * @throws \RuntimeException When the bounded support rows cannot be read safely.
	 */
	private static function support_rows_for_weeks( array $week_ids, bool $for_update ): array {
		global $wpdb;
		$week_ids = array_values( array_unique( array_filter( array_map( 'strval', $week_ids ) ) ) );
		sort( $week_ids, SORT_STRING );
		if ( array() === $week_ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'support_assignments' ) ), $week_ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in contains generated %s placeholders and all identifiers remain prepare arguments.
		$query = $for_update
			? $wpdb->prepare( "SELECT id,meeting_week_id,participant_id,role FROM %i WHERE meeting_week_id IN ($in) ORDER BY meeting_week_id,id LIMIT 3001 FOR UPDATE", ...$args )
			: $wpdb->prepare( "SELECT id,meeting_week_id,participant_id,role FROM %i WHERE meeting_week_id IN ($in) ORDER BY meeting_week_id,id LIMIT 3001", ...$args );
		$rows  = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both conditional branches above return a prepared query.
			$query,
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( $for_update ? 'Support duties could not be locked for the meeting-week change.' : 'Support duties could not be checked for the meeting-week change.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The affected support-duty set is too large to validate safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Reject a date change that would move a saved duty outside an assignee's congregation dates.
	 *
	 * @param array<int,array<string,mixed>>    $meeting_rows Meeting-assignment projections.
	 * @param array<int,array<string,mixed>>    $support_rows Support-assignment projections.
	 * @param array<string,array<string,mixed>> $participants Locked participant rows keyed by ID.
	 * @param array<string,mixed>               $state        Prospective operational calendar state.
	 * @throws \RuntimeException When stored participant or calendar state is malformed.
	 */
	private static function assert_week_date_mutation_participant_dates( array $meeting_rows, array $support_rows, array $participants, array $state ): void {
		$membership_dates = array();
		foreach ( $participants as $participant_id => $participant ) {
			if ( ! is_array( $participant ) || ! array_key_exists( 'join_date', $participant ) || ! array_key_exists( 'leave_date', $participant ) ) {
				throw new \RuntimeException( 'An assigned participant congregation date could not be checked safely.' );
			}
			$membership_dates[ $participant_id ] = array();
			foreach ( array( 'join_date', 'leave_date' ) as $field ) {
				$raw = $participant[ $field ];
				if ( null === $raw || '' === $raw ) {
					$membership_dates[ $participant_id ][ $field ] = null;
					continue;
				}
				if ( ! is_string( $raw ) ) {
					throw new \RuntimeException( 'An assigned participant congregation date could not be checked safely.' );
				}
				$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, new \DateTimeZone( 'UTC' ) );
				if ( false === $date || $date->format( 'Y-m-d' ) !== $raw ) {
					throw new \RuntimeException( 'An assigned participant congregation date could not be checked safely.' );
				}
				$membership_dates[ $participant_id ][ $field ] = $raw;
			}
		}

		$meeting_date = $state['effectiveMeeting'];
		if ( is_string( $meeting_date ) ) {
			foreach ( $meeting_rows as $row ) {
				$participant_id = Input::id( $row['participant_id'] ?? '', 'participantId' );
				if ( ! array_key_exists( $participant_id, $membership_dates ) ) {
					throw new \RuntimeException( 'A meeting assignment references a participant who was not locked safely.' );
				}
				if ( self::date_outside_participant_membership( $meeting_date, $membership_dates[ $participant_id ] ) ) {
					self::throw_week_date_participant_conflict();
				}
			}
		}

		if ( true === $state['cancelled'] ) {
			return;
		}
		$weekend_date = $state['weekend'];
		foreach ( $support_rows as $row ) {
			$participant_id = Input::id( $row['participant_id'] ?? '', 'participantId' );
			if ( ! array_key_exists( $participant_id, $membership_dates ) ) {
				throw new \RuntimeException( 'A support duty references a participant who was not locked safely.' );
			}
			$dates = $membership_dates[ $participant_id ];
			$role  = (string) ( $row['role'] ?? '' );
			if (
				( Support_Roles::applies_to( $role, 'midweek' ) && is_string( $meeting_date ) && self::date_outside_participant_membership( $meeting_date, $dates ) )
				|| ( true !== ( $state['weekendCancelled'] ?? false ) && Support_Roles::applies_to( $role, 'weekend' ) && self::date_outside_participant_membership( $weekend_date, $dates ) )
			) {
				self::throw_week_date_participant_conflict();
			}
		}
	}

	/**
	 * Determine whether an operational duty falls outside inclusive congregation dates.
	 *
	 * @param string                                      $date  Operational duty date.
	 * @param array{join_date:?string,leave_date:?string} $bounds Participant congregation dates.
	 */
	private static function date_outside_participant_membership( string $date, array $bounds ): bool {
		return ( is_string( $bounds['join_date'] ) && $date < $bounds['join_date'] )
			|| ( is_string( $bounds['leave_date'] ) && $date > $bounds['leave_date'] );
	}

	/**
	 * Reject moving a saved duty outside its participant's congregation dates.
	 *
	 * @throws Domain_Error Always.
	 */
	private static function throw_week_date_participant_conflict(): never {
		throw new Domain_Error(
			'Reassign every meeting and support-roster duty that would fall outside a participant’s congregation dates before changing the meeting week.',
			409,
			'participant_assignment_outside_membership'
		);
	}

	/**
	 * Reject moving saved support duties onto any public-talk duty on the weekend meeting date.
	 *
	 * @param string                         $week_id      Mutated meeting-week ID.
	 * @param string                         $sunday       Prospective weekend meeting date (legacy alias).
	 * @param array<int,array<string,mixed>> $support_rows Locked affected support rows.
	 * @throws Domain_Error When a support assignee has a public-talk duty.
	 * @throws \RuntimeException When public-talk conflicts cannot be read safely.
	 */
	private static function assert_support_public_talk_compatible( string $week_id, string $sunday, array $support_rows ): void {
		global $wpdb;
		$participant_ids = array();
		foreach ( $support_rows as $row ) {
			if (
				(string) ( $row['meeting_week_id'] ?? '' ) === $week_id
				&& '' !== (string) ( $row['participant_id'] ?? '' )
				&& Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'weekend' )
			) {
				$participant_ids[] = (string) $row['participant_id'];
			}
		}
		$participant_ids = array_values( array_unique( $participant_ids ) );
		sort( $participant_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return;
		}
		$in   = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'public_talks' ), $sunday ), $participant_ids, $participant_ids, $participant_ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in contains generated %s placeholders and all identifiers remain prepare arguments.
		$conflict = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE date = %s AND status <> 'cancelled'
				 AND ((is_local = 1 AND speaker_participant_id IN ($in)) OR chairman_participant_id IN ($in) OR watchtower_reader_participant_id IN ($in))
				 ORDER BY id LIMIT 1 FOR UPDATE",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Public-talk conflicts could not be checked for the meeting-week date change.' );
		}
		if ( null !== $conflict && false !== $conflict ) {
			throw new Domain_Error( 'Moving this meeting week would overlap a participant\'s public-talk duty.', 409, 'public_talk_conflict' );
		}
		$conductor = Watchtower_Conductors::for_dates( array( $sunday ), true, true )[ $sunday ]['participantId'] ?? null;
		if ( null !== $conductor && in_array( $conductor, $participant_ids, true ) ) {
			throw new Domain_Error( 'Moving this meeting week would give the Watchtower conductor a support duty on the same weekend. Change the support roster or the conductor first.', 409, 'public_talk_conflict' );
		}
	}

	/**
	 * Load scoped assignments from the previous stored calendar month.
	 *
	 * This mirrors the local tool's optional inline history: the period is
	 * derived from the workbook month stored on the current week, while rows
	 * are ordered by their resolved meeting dates before reaching the UI.
	 *
	 * @param array<string,mixed> $week   Current meeting-week row.
	 * @param int[]               $groups Authorized group IDs.
	 * @return array{period:string,byParticipant:array<string,list<array{partType:string,title:string,role:string,weekDate:string}>>} Previous-month activity.
	 * @throws \RuntimeException When prior activity cannot be read completely.
	 */
	private static function previous_month_activity( array $week, array $groups ): array {
		global $wpdb;
		$month = (int) ( $week['month'] ?? 0 ) - 1;
		$year  = (int) ( $week['year'] ?? 0 );
		if ( $month < 1 ) {
			$month = 12;
			--$year;
		}
		$out = array(
			'period'        => sprintf( '%04d-%02d', $year, $month ),
			'byParticipant' => array(),
		);
		if ( array() === $groups || $year < 2000 || $year > 2200 ) {
			return $out;
		}

		$group_in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args     = array_merge(
			array(
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'meeting_weeks' ),
				Tables::name( 'participants' ),
				$month,
				$year,
			),
			$groups
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $group_in consists only of generated %d placeholders; values remain prepare arguments.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT a.participant_id,a.role,mp.part_type,mp.title,mp.part_number,
				 mw.id meeting_week_id,mw.week_date,mw.month,mw.year
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 INNER JOIN %i mw ON mw.id = mp.meeting_week_id
			 INNER JOIN %i p ON p.id = a.participant_id
			 WHERE mw.month = %d AND mw.year = %d AND a.group_id IN ($group_in)
				 ORDER BY mw.year,mw.month,mw.id,mp.part_number,a.role,a.id LIMIT 10001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Previous-month assignment activity could not be read safely.' );
		}
		if ( count( $rows ) > 10000 ) {
			throw new \RuntimeException( 'Previous-month assignment activity is too large to display safely.' );
		}
		$prior_weeks = array();
		foreach ( $rows as $row ) {
			$week_id = (string) ( $row['meeting_week_id'] ?? '' );
			if ( '' !== $week_id ) {
				$prior_weeks[ $week_id ] = array(
					'id'        => $week_id,
					'week_date' => $row['week_date'] ?? '',
					'month'     => $row['month'] ?? 0,
					'year'      => $row['year'] ?? 0,
				);
			}
		}
		$circuit_visit_ids = self::circuit_visit_week_ids( array_values( $prior_weeks ) );
		$rows              = array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => ! (
					'cbs' === ( $row['part_type'] ?? null )
					&& isset( $circuit_visit_ids[ (string) ( $row['meeting_week_id'] ?? '' ) ] )
				)
			)
		);
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$week_order = strcmp( self::week_sort_key( $a ), self::week_sort_key( $b ) );
				if ( 0 !== $week_order ) {
					return $week_order;
				}
				$part_order = (int) ( $a['part_number'] ?? 0 ) <=> (int) ( $b['part_number'] ?? 0 );
				return 0 !== $part_order ? $part_order : strcmp( (string) ( $a['role'] ?? '' ), (string) ( $b['role'] ?? '' ) );
			}
		);
		foreach ( $rows as $row ) {
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( '' === $participant_id ) {
				continue;
			}
			$out['byParticipant'][ $participant_id ][] = array(
				'partType' => (string) ( $row['part_type'] ?? '' ),
				'title'    => self::assignment_title( (string) ( $row['role'] ?? '' ), (string) ( $row['title'] ?? '' ) ),
				'role'     => (string) ( $row['role'] ?? '' ),
				'weekDate' => (string) ( $row['week_date'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Determine whether an event cancels a week's midweek meeting.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 *
	 * @return bool Whether the meeting this schedule is for is not held.
	 * @throws Domain_Error When the meeting-week date cannot be resolved.
	 */
	private static function week_is_cancelled( array $week ): bool {
		$state = self::operational_week_state_for_rules( $week );
		if ( null === $state ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		return true === $state['midweekCancelled'];
	}

	/**
	 * Determine whether one resolved week has a circuit-visit program.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 * @throws Domain_Error When the meeting-week date cannot be resolved.
	 */
	private static function week_is_circuit_visit( array $week ): bool {
		$state = self::operational_week_state_for_rules( $week );
		if ( null === $state ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		return true === ( $state['circuitVisit'] ?? false );
	}

	/**
	 * Reject adding or replacing a participant during a cancelled meeting week.
	 *
	 * Clearing an existing slot intentionally bypasses this guard so an operator
	 * can remove stale assignments after a cancelling event is added.
	 *
	 * @param array<string,mixed> $week Meeting-week database row.
	 * @throws Domain_Error When a configured cancelling event overlaps the week.
	 */
	private static function assert_week_accepts_assignment( array $week ): void {
		if ( self::week_is_cancelled( $week ) ) {
			throw new Domain_Error(
				'People cannot be assigned because a configured cancelling event overlaps this meeting week.',
				409,
				'schedule_week_cancelled'
			);
		}
	}

	/**
	 * Reject writes to the stored CBS slots repurposed as an external CO talk.
	 *
	 * Existing conductor and reader rows may still be cleared. They remain stored
	 * only to make removal of the circuit event non-destructive, but are never
	 * assignable or visible while its circuit program is active.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 * @param array<string,mixed> $week Meeting-week database row.
	 * @throws Domain_Error When the part is circuit-managed for this week.
	 */
	private static function assert_part_accepts_assignment( array $part, array $week ): void {
		if ( 'cbs' === ( $part['part_type'] ?? null ) && self::week_is_circuit_visit( $week ) ) {
			throw new Domain_Error(
				'The Congregation Bible Study slot is replaced by the circuit overseer service talk this week.',
				409,
				'circuit_visit_cbs_unavailable'
			);
		}
	}

	/**
	 * Prevent generic writes from introducing event-managed circuit anchors.
	 *
	 * Existing opening/closing prayer-song rows may retain their own category;
	 * the separate mutability guard decides whether the particular stored row is
	 * the managed closing anchor. What is forbidden here is creating a new anchor
	 * or changing an unrelated row into one while the circuit program is active.
	 *
	 * @param array<string,mixed>      $prospective Complete prospective part row.
	 * @param array<string,mixed>      $week        Meeting-week database row.
	 * @param array<string,mixed>|null $current     Current row during update, if any.
	 * @throws Domain_Error When the generic write would introduce a managed anchor.
	 */
	private static function assert_circuit_visit_reserved_part_creation_allowed( array $prospective, array $week, ?array $current = null ): void {
		if ( ! self::week_is_circuit_visit( $week ) ) {
			return;
		}

		$prospective_kind = self::circuit_visit_reserved_part_kind( $prospective );
		$current_kind     = null === $current ? null : self::circuit_visit_reserved_part_kind( $current );
		if ( null === $prospective_kind ) {
			return;
		}
		$state      = self::circuit_visit_raw_anchor_state( (string) $week['id'] );
		$current_id = (string) ( $current['id'] ?? '' );
		$conflict   = false;
		if ( in_array( $prospective_kind, array( 'cbs', 'concludingComments' ), true ) ) {
			$existing_ids = 'cbs' === $prospective_kind ? $state['cbs'] : $state['concluding'];
			$other_ids    = array_values( array_filter( $existing_ids, static fn( string $id ): bool => $id !== $current_id ) );
			$conflict     = $prospective_kind !== $current_kind && array() !== $other_ids;
		} elseif ( 'prayerSong' === $prospective_kind ) {
			$part_number = filter_var( $prospective['part_number'] ?? null, FILTER_VALIDATE_INT );
			if ( false === $part_number ) {
				throw new Domain_Error( 'A circuit-visit song-and-prayer row requires a valid part number.', 409, 'circuit_visit_template_invalid' );
			}
			if ( (int) $part_number <= $state['threshold'] ) {
				return;
			}
			if ( ! $state['anchorsOrdered'] ) {
				throw new Domain_Error(
					'Repair the Bible Study and Concluding Comments rows and their order before adding the circuit-visit closing song and prayer.',
					409,
					'circuit_visit_template_invalid'
				);
			}
			$other_ids = array_values( array_filter( $state['closing'], static fn( string $id ): bool => $id !== $current_id ) );
			$conflict  = array() !== $other_ids;
		} elseif ( 'prayer' === $prospective_kind ) {
			$part_number = filter_var( $prospective['part_number'] ?? null, FILTER_VALIDATE_INT );
			if ( false === $part_number ) {
				throw new Domain_Error( 'A circuit-visit prayer row requires a valid part number.', 409, 'circuit_visit_template_invalid' );
			}
			if ( null !== $state['closingNumber'] && (int) $part_number <= $state['closingNumber'] ) {
				return;
			}
			if ( null === $state['closingNumber'] ) {
				if ( (int) $part_number <= $state['threshold'] ) {
					return;
				}
				throw new Domain_Error(
					'Repair the circuit-visit closing song before adding its closing prayer.',
					409,
					'circuit_visit_template_invalid'
				);
			}
			$other_ids = array_values( array_filter( $state['closingPrayer'], static fn( string $id ): bool => $id !== $current_id ) );
			$conflict  = ! in_array( $current_id, $state['closingPrayer'], true ) && array() !== $other_ids;
		}

		if ( $conflict ) {
			throw new Domain_Error(
				'This circuit-visit template anchor already exists. Edit or remove the duplicate row instead.',
				409,
				'circuit_visit_part_managed'
			);
		}
	}

	/**
	 * Classify a raw database row that can anchor the circuit-visit projection.
	 *
	 * @param array<string,mixed> $part Complete or prospective part row.
	 */
	private static function circuit_visit_reserved_part_kind( array $part ): ?string {
		$part_type = (string) ( $part['part_type'] ?? '' );
		if ( in_array( $part_type, array( 'cbs', 'concludingComments' ), true ) ) {
			return $part_type;
		}
		if ( 'song' === $part_type && 1 === preg_match( '/\bprayer\b/i', (string) ( $part['title'] ?? '' ) ) ) {
			return 'prayerSong';
		}
		if ( 'prayer' === $part_type ) {
			return 'prayer';
		}
		return null;
	}

	/**
	 * Read and classify every raw circuit-program anchor in one bounded query.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @return array{cbs:list<string>,concluding:list<string>,closing:list<string>,closingPrayer:list<string>,threshold:int,anchorsOrdered:bool,closingNumber:?int}
	 * @throws \RuntimeException When the complete stored template cannot be read safely.
	 */
	private static function circuit_visit_raw_anchor_state( string $week_id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,part_type,title,part_number FROM %i WHERE meeting_week_id = %s ORDER BY part_number,id LIMIT 3001',
				Tables::name( 'meeting_parts' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Circuit-visit meeting parts could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The circuit-visit meeting part list is too large to evaluate safely.' );
		}

		$cbs        = array();
		$concluding = array();
		$numbers    = array();
		foreach ( $rows as $row ) {
			$id          = (string) ( $row['id'] ?? '' );
			$part_type   = (string) ( $row['part_type'] ?? '' );
			$part_number = filter_var( $row['part_number'] ?? null, FILTER_VALIDATE_INT );
			if ( false !== $part_number ) {
				$numbers[ $id ] = (int) $part_number;
			}
			if ( 'cbs' === $part_type ) {
				$cbs[] = $id;
			} elseif ( 'concludingComments' === $part_type ) {
				$concluding[] = $id;
			}
		}

		$threshold_numbers = array();
		foreach ( array_merge( $cbs, $concluding ) as $id ) {
			if ( isset( $numbers[ $id ] ) ) {
				$threshold_numbers[] = $numbers[ $id ];
			}
		}
		$threshold         = array() === $threshold_numbers ? PHP_INT_MIN : max( $threshold_numbers );
		$cbs_number        = 1 === count( $cbs ) && isset( $numbers[ $cbs[0] ] ) ? $numbers[ $cbs[0] ] : null;
		$concluding_number = 1 === count( $concluding ) && isset( $numbers[ $concluding[0] ] ) ? $numbers[ $concluding[0] ] : null;
		$anchors_ordered   = null !== $cbs_number && null !== $concluding_number && $cbs_number < $concluding_number;
		$closing           = array();
		if ( $anchors_ordered ) {
			foreach ( $rows as $row ) {
				$id = (string) ( $row['id'] ?? '' );
				if (
					'song' === ( $row['part_type'] ?? null )
					&& 1 === preg_match( '/\bprayer\b/i', (string) ( $row['title'] ?? '' ) )
					&& isset( $numbers[ $id ] )
					&& $numbers[ $id ] > $threshold
				) {
					$closing[] = $id;
				}
			}
		}
		$closing_number = 1 === count( $closing ) && isset( $numbers[ $closing[0] ] ) ? $numbers[ $closing[0] ] : null;
		$closing_prayer = array();
		if ( null !== $closing_number ) {
			foreach ( $rows as $row ) {
				$id = (string) ( $row['id'] ?? '' );
				if (
					'prayer' === ( $row['part_type'] ?? null )
					&& isset( $numbers[ $id ] )
					&& $numbers[ $id ] > $closing_number
				) {
					$closing_prayer[] = $id;
				}
			}
		}

		return array(
			'cbs'            => $cbs,
			'concluding'     => $concluding,
			'closing'        => $closing,
			'closingPrayer'  => $closing_prayer,
			'threshold'      => $threshold,
			'anchorsOrdered' => $anchors_ordered,
			'closingNumber'  => $closing_number,
		);
	}

	/**
	 * Reject generic edits to rows whose circuit-visit form is event-managed.
	 *
	 * The final song is identified from the complete bounded week rather than by
	 * title alone, because the opening song may also mention prayer. Editing the
	 * event snapshot remains the authorized way to change these projected rows.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 * @param array<string,mixed> $week Meeting-week database row.
	 * @throws Domain_Error When the row is managed by an active circuit visit.
	 */
	private static function assert_circuit_visit_part_mutable( array $part, array $week ): void {
		if ( ! self::week_is_circuit_visit( $week ) ) {
			return;
		}

		$part_type             = (string) ( $part['part_type'] ?? '' );
		$part_id               = (string) ( $part['id'] ?? '' );
		$state                 = self::circuit_visit_raw_anchor_state( (string) $part['meeting_week_id'] );
		$managed               = false;
		$order_requires_repair = 1 === count( $state['cbs'] )
			&& 1 === count( $state['concluding'] )
			&& ! $state['anchorsOrdered'];
		if ( 'cbs' === $part_type ) {
			$managed = ! $order_requires_repair && 1 === count( $state['cbs'] ) && in_array( $part_id, $state['cbs'], true );
		} elseif ( 'concludingComments' === $part_type ) {
			$managed = ! $order_requires_repair && 1 === count( $state['concluding'] ) && in_array( $part_id, $state['concluding'], true );
		} elseif ( 'song' === $part_type ) {
			$managed = 1 === count( $state['closing'] ) && in_array( $part_id, $state['closing'], true );
		} elseif ( 'prayer' === $part_type ) {
			$managed = 1 === count( $state['closingPrayer'] ) && in_array( $part_id, $state['closingPrayer'], true );
		}

		if ( $managed ) {
			throw new Domain_Error(
				'This meeting part is managed by the circuit-visit program. Update the circuit visit instead.',
				409,
				'circuit_visit_part_managed'
			);
		}
	}

	/**
	 * Resolve circuit-visit week IDs in bounded event queries.
	 *
	 * Callers pass week rows they already loaded, avoiding an event lookup for
	 * every assignment row while allowing dormant CBS history to be filtered from
	 * all current operational projections.
	 *
	 * @param array<int,array<string,mixed>> $weeks Meeting-week database rows.
	 * @return array<string,string> By circuit-visit week ID, the day its midweek meeting moves to.
	 * @throws \RuntimeException When a week or its event state cannot be resolved safely.
	 */
	private static function circuit_visit_week_ids( array $weeks ): array {
		if ( count( $weeks ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The meeting-week set is too large to evaluate circuit visits safely.' );
		}
		$dates_by_id = array();
		foreach ( $weeks as $week ) {
			$id = is_string( $week['id'] ?? null ) ? $week['id'] : '';
			if ( '' === $id ) {
				throw new \RuntimeException( 'A meeting week has no valid identifier for circuit-visit evaluation.' );
			}
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates ) {
				$dates_by_id[ $id ] = $dates;
			}
		}
		$out = array();
		foreach ( array_chunk( $dates_by_id, 1000, true ) as $chunk ) {
			foreach ( Support_Digests::operational_week_states( $chunk ) as $id => $state ) {
				if ( true === ( $state['circuitVisit'] ?? false ) ) {
					$out[ (string) $id ] = $state['meeting'];
				}
			}
		}
		return $out;
	}

	/**
	 * Remove weeks whose midweek meeting a congregation event cancels.
	 *
	 * Event matching is intentionally batched because the shared cancellation
	 * projection accepts at most 1,000 dates per call. Every weekly meeting date
	 * between the oldest and newest resolved rows is projected, so a configured
	 * no-meeting week remains visible even when no workbook row was imported for
	 * it. Unresolved rows remain in the result so the existing date resolver,
	 * rather than this helper, retains authority over chronological participation.
	 *
	 * @param array<int,array<string,mixed>> $weeks Candidate meeting-week rows.
	 * @return array{weeks:list<array<string,mixed>>,cancelledDates:array<string,bool>} Operational rows and cancelled Monday-start week dates.
	 * @throws \RuntimeException When event state or projected meeting dates cannot be read safely.
	 */
	private static function event_filtered_week_history( array $weeks ): array {
		$resolved_by_id = array();
		$first_start    = null;
		$last_start     = null;
		foreach ( $weeks as $week ) {
			$id    = isset( $week['id'] ) ? (string) $week['id'] : '';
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
				throw new \RuntimeException( 'Meeting-week history dates could not be projected safely.' );
			}
			while ( $cursor <= $last ) {
				$start                     = $cursor->format( 'Y-m-d' );
				$projected_dates[ $start ] = Congregation_Profile::week_dates( $start );
				$cursor                    = $cursor->modify( '+7 days' );
			}
		}

		$cancelled_dates = array();
		foreach ( array_chunk( $projected_dates, 1000, true ) as $chunk ) {
			$cancelled_dates += Support_Digests::cancelling_event_keys( $chunk, 'midweek' );
		}
		$available = array();
		foreach ( $weeks as $week ) {
			$id    = isset( $week['id'] ) ? (string) $week['id'] : '';
			$start = $resolved_by_id[ $id ]['start'] ?? null;
			if ( null === $start || ! isset( $cancelled_dates[ $start ] ) ) {
				$available[] = $week;
			}
		}

		return array(
			'weeks'          => $available,
			'cancelledDates' => $cancelled_dates,
		);
	}

	/**
	 * Load reusable meeting-week history metadata for one target year.
	 *
	 * Meeting weeks and congregation events remain stable within an outer
	 * event-stable transaction such as {@see self::auto_assign_month()}, while
	 * assignments are always read fresh per week.
	 *
	 * @param int $year Target calendar year.
	 *
	 * @return array{year:int,candidateRows:list<array<string,mixed>>,operationalWeeks:list<array<string,mixed>>,cancelledDates:array<string,bool>,circuitVisitIds:array<string,string>,operationalIds:array<string,bool>,inactiveRecencyWeekIds:array{cancelledIds:list<string>,circuitIds:list<string>}}
	 * @throws \RuntimeException When meeting-week history cannot be read safely.
	 */
	private static function load_week_history_context( int $year ): array {
		global $wpdb;
		$weeks = Tables::name( 'meeting_weeks' );
		Db::clear_error();
		$candidate_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i
				 WHERE year BETWEEN %d AND %d
				 ORDER BY year,month,id LIMIT 3001',
				$weeks,
				$year - 1,
				$year + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $candidate_rows ) ) {
			throw new \RuntimeException( 'Candidate meeting weeks could not be read for assignment history.' );
		}
		if ( count( $candidate_rows ) > 3000 ) {
			throw new \RuntimeException( 'Candidate meeting-week history is too large to evaluate safely.' );
		}
		$event_history     = self::event_filtered_week_history( $candidate_rows );
		$operational_weeks = $event_history['weeks'];
		$cancelled_dates   = $event_history['cancelledDates'];
		$circuit_visit_ids = self::circuit_visit_week_ids( $candidate_rows );
		$operational_ids   = array_fill_keys(
			array_map( static fn( array $candidate ): string => (string) ( $candidate['id'] ?? '' ), $operational_weeks ),
			true
		);
		unset( $operational_ids[''] );

		return array(
			'year'                   => $year,
			'candidateRows'          => array_values( $candidate_rows ),
			'operationalWeeks'       => $operational_weeks,
			'cancelledDates'         => $cancelled_dates,
			'circuitVisitIds'        => $circuit_visit_ids,
			'operationalIds'         => $operational_ids,
			'inactiveRecencyWeekIds' => self::inactive_recency_week_ids(),
		);
	}

	/**
	 * Build assignment-frequency history used for deterministic scoring.
	 *
	 * The `adjacentTypes` keys come from {@see self::adjacent_repeat_key()}.
	 *
	 * @param array<string,mixed> $week         Meeting-week database row.
	 * @param array|null          $week_history Optional preloaded week-history context for the target year.
	 * @phpstan-param array{year:int,candidateRows:list<array<string,mixed>>,operationalWeeks:list<array<string,mixed>>,cancelledDates:array<string,bool>,circuitVisitIds:array<string,string>,operationalIds:array<string,bool>,inactiveRecencyWeekIds:array{cancelledIds:list<string>,circuitIds:list<string>}}|null $week_history
	 *
	 * @return array{total:array<string,int>,month:array<string,int>,type:array<string,int>,partLastAssigned:array<string,string>,pairings:array<string,array{count:int,lastDate:string}>,lastAssigned:array<string,?string>,adjacentTypes:array<string,array<string,bool>>,previousWeek:array<string,bool>,assignmentContext:array<string,array<string,list<array<string,mixed>>>>,adjacentWeekIds:list<string>,circuitVisitWeekIds:list<string>,previousWeekId:?string,nextWeekId:?string,lastChairmanId:?string,lastCbsConductorId:?string,recentChairmanIds:list<string>,recentCbsConductorIds:list<string>} Assignment history.
	 * @throws Domain_Error When the meeting-week date cannot be resolved.
	 * @throws \RuntimeException When complete assignment history cannot be read.
	 */
	private static function assignment_history( array $week, ?array $week_history = null ): array {
		global $wpdb;
		$out            = array(
			'total'                 => array(),
			'month'                 => array(),
			'type'                  => array(),
			'partLastAssigned'      => array(),
			'pairings'              => array(),
			'lastAssigned'          => array(),
			'adjacentTypes'         => array(),
			'previousWeek'          => array(),
			'assignmentContext'     => array(),
			'adjacentWeekIds'       => array(),
			'circuitVisitWeekIds'   => array(),
			'previousWeekId'        => null,
			'nextWeekId'            => null,
			'lastChairmanId'        => null,
			'lastCbsConductorId'    => null,
			'lastCounselorId'       => null,
			'recentChairmanIds'     => array(),
			'recentCbsConductorIds' => array(),
			'recentCounselorIds'    => array(),
		);
		$current_period = Schedule_Period::for_week( $week );
		if ( null === $current_period ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$current_iso = $current_period['start'];

		$parts                      = Tables::name( 'meeting_parts' );
		$assignments                = Tables::name( 'assignments' );
		$target_year                = (int) $week['year'];
		$history_scope              = ( null !== $week_history && $week_history['year'] === $target_year )
			? $week_history
			: self::load_week_history_context( $target_year );
		$candidate_rows             = $history_scope['candidateRows'];
		$operational_weeks          = $history_scope['operationalWeeks'];
		$cancelled_dates            = $history_scope['cancelledDates'];
		$circuit_visit_ids          = $history_scope['circuitVisitIds'];
		$operational_ids            = $history_scope['operationalIds'];
		$inactive_recency_week_ids  = $history_scope['inactiveRecencyWeekIds'];
		$out['circuitVisitWeekIds'] = array_keys( $circuit_visit_ids );
		$adjacent                   = self::connected_adjacent_week_ids( $week, $operational_weeks, $cancelled_dates );
		$out['previousWeekId']      = $adjacent['previous'];
		$out['nextWeekId']          = $adjacent['next'];
		$out['adjacentWeekIds']     = array_values( array_filter( array( $adjacent['previous'], $adjacent['next'] ), static fn( ?string $id ): bool => null !== $id ) );
		$out['lastAssigned']        = self::cancelled_assignment_recency_overrides( $inactive_recency_week_ids );
		$window_dates               = array();
		$window_periods             = array();
		$earlier_meetings           = array();
		foreach ( $candidate_rows as $candidate ) {
			$period = Schedule_Period::for_week( $candidate );
			if ( null !== $period && self::within_month_window( $current_iso, $period['start'], 6 ) ) {
				$id                    = (string) $candidate['id'];
				$window_dates[ $id ]   = $period['start'];
				$window_periods[ $id ] = $period['key'];
				if ( $period['meeting'] < $current_period['meeting'] ) {
					// The day it was: a circuit overseer's visit moves the midweek meeting.
					$earlier_meetings[ $id ] = $circuit_visit_ids[ $id ] ?? $period['meeting'];
				}
			}
		}
		$fairness_ids = array_intersect_key( array_fill_keys( array_keys( $window_dates ), true ), $operational_ids );
		foreach ( $operational_weeks as $candidate ) {
			$id = isset( $candidate['id'] ) ? (string) $candidate['id'] : '';
			if ( '' === $id || ! in_array( $id, $out['adjacentWeekIds'], true ) || isset( $window_dates[ $id ] ) ) {
				continue;
			}
			$period = Schedule_Period::for_week( $candidate );
			if ( null !== $period ) {
				$window_dates[ $id ]   = $period['start'];
				$window_periods[ $id ] = $period['key'];
			}
		}
		if ( array() === $window_dates ) {
			return $out;
		}

		$window_ids = array_keys( $window_dates );
		$in         = implode( ',', array_fill( 0, count( $window_ids ), '%s' ) );
		$args       = array_merge( array( $assignments, $parts ), $window_ids );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT a.id AS assignment_id,a.meeting_part_id,a.classroom,a.participant_id,a.role,a.created_at,p.part_type,p.section,p.part_number,p.title,p.meeting_week_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id IN ($in) LIMIT 100001",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule assignments could not be read for assignment history.' );
		}
		if ( count( $rows ) > 100000 ) {
			throw new \RuntimeException( 'Schedule assignment history is too large to evaluate safely.' );
		}
		$rows           = array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => ! (
					'cbs' === ( $row['part_type'] ?? null )
					&& isset( $circuit_visit_ids[ (string) ( $row['meeting_week_id'] ?? '' ) ] )
				)
			)
		);
		$chairmen       = array();
		$cbs_conductors = array();
		$counselors     = array();
		foreach ( $rows as $row ) {
			if ( 'chairman' === $row['part_type'] && 'chairman' === $row['role'] ) {
				$chairmen[ $row['meeting_week_id'] ] = (string) $row['participant_id'];
			}
			if ( 'cbs' === $row['part_type'] && 'conductor' === $row['role'] ) {
				$cbs_conductors[ $row['meeting_week_id'] ] = (string) $row['participant_id'];
			}
			if ( 'counselor' === $row['role'] ) {
				$counselors[ $row['meeting_week_id'] ][] = (string) $row['participant_id'];
			}
		}

		$current_period_key = $current_period['key'];
		$adjacent_ids       = array_fill_keys( $out['adjacentWeekIds'], true );
		$context_weeks      = array(
			(string) $week['id'] => 'currentWeek',
		);
		if ( null !== $out['previousWeekId'] && isset( $window_dates[ $out['previousWeekId'] ] ) ) {
			$context_weeks[ $out['previousWeekId'] ] = 'previousWeek';
		}
		if ( null !== $out['nextWeekId'] && isset( $window_dates[ $out['nextWeekId'] ] ) ) {
			$context_weeks[ $out['nextWeekId'] ] = 'nextWeek';
		}
		$pairs = array();
		foreach ( $rows as $row ) {
			$id         = (string) $row['participant_id'];
			$week_id    = (string) $row['meeting_week_id'];
			$is_cascade = self::is_valid_chairman_cascade( $row, $chairmen[ $week_id ] ?? null );
			if ( ! $is_cascade && isset( $context_weeks[ $week_id ] ) ) {
				$out['assignmentContext'][ $id ][ $context_weeks[ $week_id ] ][] = array(
					'title'        => self::assignment_title( (string) ( $row['role'] ?? '' ), (string) ( $row['title'] ?? '' ) ),
					'role'         => (string) ( $row['role'] ?? '' ),
					'partNumber'   => (int) ( $row['part_number'] ?? 0 ),
					'assignmentId' => (string) ( $row['assignment_id'] ?? '' ),
				);
			}
			if ( ! $is_cascade && isset( $fairness_ids[ $week_id ] ) ) {
				$out['total'][ $id ] = ( $out['total'][ $id ] ?? 0 ) + 1;
				if ( ( $window_periods[ $week_id ] ?? null ) === $current_period_key ) {
					$out['month'][ $id ] = ( $out['month'][ $id ] ?? 0 ) + 1;
				}
				$key                 = self::assignment_type_history_key(
					$id,
					'counselor' === $row['role'] ? 'counselor' : (string) $row['part_type'],
					(string) $row['section']
				);
				$out['type'][ $key ] = ( $out['type'][ $key ] ?? 0 ) + 1;
				$meeting             = $earlier_meetings[ $week_id ] ?? null;
				if ( null !== $meeting ) {
					$recency_key                             = self::part_recency_key( $id, (string) $row['part_type'], (string) $row['section'], (string) $row['role'] );
					$out['partLastAssigned'][ $recency_key ] = max( $meeting, $out['partLastAssigned'][ $recency_key ] ?? '' );
					if ( in_array( $row['role'], array( 'student', 'assistant' ), true ) ) {
						$slot                                    = $row['meeting_part_id'] . '|' . $row['classroom'];
						$pairs[ $slot ][ (string) $row['role'] ] = $id;
						$pairs[ $slot ]['meeting']               = $meeting;
					}
				}
			}
			if ( $week_id === $out['previousWeekId'] && ! $is_cascade ) {
				$out['previousWeek'][ $id ] = true;
			}
			if ( isset( $adjacent_ids[ $week_id ] ) && ! self::repeat_exempt_values( (string) $row['part_type'], (string) $row['role'] ) && ! $is_cascade ) {
				$out['adjacentTypes'][ $id ][ self::adjacent_repeat_key( (string) $row['part_type'], (string) $row['role'] ) ] = true;
			}
		}
		foreach ( $pairs as $pair ) {
			if ( ! isset( $pair['student'], $pair['assistant'] ) ) {
				continue;
			}
			$pair_key                     = self::pairing_key( $pair['student'], $pair['assistant'] );
			$before                       = $out['pairings'][ $pair_key ] ?? array(
				'count'    => 0,
				'lastDate' => '',
			);
			$out['pairings'][ $pair_key ] = array(
				'count'    => $before['count'] + 1,
				'lastDate' => max( $pair['meeting'], $before['lastDate'] ),
			);
		}
		foreach ( $out['assignmentContext'] as &$context ) {
			foreach ( array( 'currentWeek', 'previousWeek', 'nextWeek' ) as $bucket ) {
				$assignments = is_array( $context[ $bucket ] ?? null ) ? $context[ $bucket ] : array();
				usort(
					$assignments,
					static function ( array $left, array $right ): int {
						$part_order = (int) ( $left['partNumber'] ?? 0 ) <=> (int) ( $right['partNumber'] ?? 0 );
						if ( 0 !== $part_order ) {
							return $part_order;
						}
						$role_order = strcmp( (string) ( $left['role'] ?? '' ), (string) ( $right['role'] ?? '' ) );
						return 0 !== $role_order
							? $role_order
							: strcmp( (string) ( $left['assignmentId'] ?? '' ), (string) ( $right['assignmentId'] ?? '' ) );
					}
				);
				$context[ $bucket ] = array_values(
					array_map(
						static fn( array $assignment ): array => array(
							'title' => (string) ( $assignment['title'] ?? '' ),
							'role'  => (string) ( $assignment['role'] ?? '' ),
						),
						$assignments
					)
				);
			}
		}
		unset( $context );

		// Recent assignees, nearest first, so a rotation keeps its place when the
		// latest one has since left it (see rotation_anchor()).
		foreach ( self::prior_week_ids( $week, $operational_weeks, 2000 ) as $prior_id ) {
			if ( isset( $chairmen[ $prior_id ] ) && count( $out['recentChairmanIds'] ) < self::ROTATION_HISTORY_LIMIT && ! in_array( $chairmen[ $prior_id ], $out['recentChairmanIds'], true ) ) {
				$out['recentChairmanIds'][] = $chairmen[ $prior_id ];
			}
			if ( isset( $cbs_conductors[ $prior_id ] ) && count( $out['recentCbsConductorIds'] ) < self::ROTATION_HISTORY_LIMIT && ! in_array( $cbs_conductors[ $prior_id ], $out['recentCbsConductorIds'], true ) ) {
				$out['recentCbsConductorIds'][] = $cbs_conductors[ $prior_id ];
			}
			if ( isset( $counselors[ $prior_id ] ) ) {
				foreach ( $counselors[ $prior_id ] as $counselor_pid ) {
					if ( count( $out['recentCounselorIds'] ) < self::ROTATION_HISTORY_LIMIT && ! in_array( $counselor_pid, $out['recentCounselorIds'], true ) ) {
						$out['recentCounselorIds'][] = $counselor_pid;
					}
				}
			}
			if (
				count( $out['recentChairmanIds'] ) >= self::ROTATION_HISTORY_LIMIT
				&& count( $out['recentCbsConductorIds'] ) >= self::ROTATION_HISTORY_LIMIT
				&& count( $out['recentCounselorIds'] ) >= self::ROTATION_HISTORY_LIMIT
			) {
				break;
			}
		}
		$out['lastChairmanId']     = $out['recentChairmanIds'][0] ?? null;
		$out['lastCbsConductorId'] = $out['recentCbsConductorIds'][0] ?? null;
		$out['lastCounselorId']    = $out['recentCounselorIds'][0] ?? null;
		return $out;
	}

	/**
	 * Resolve stored meeting weeks that are cancelled or circuit-visit weeks.
	 *
	 * @return array{cancelledIds:list<string>,circuitIds:list<string>}
	 * @throws \RuntimeException When complete week state cannot be read.
	 */
	private static function inactive_recency_week_ids(): array {
		global $wpdb;
		Db::clear_error();
		$week_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 3001',
				Tables::name( 'meeting_weeks' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $week_rows ) ) {
			throw new \RuntimeException( 'Meeting-week history could not be read for participant recency.' );
		}
		if ( count( $week_rows ) > 3000 ) {
			throw new \RuntimeException( 'Meeting-week history is too large to evaluate participant recency safely.' );
		}

		$stored_dates = array();
		foreach ( $week_rows as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			if ( '' === $id ) {
				throw new \RuntimeException( 'A stored meeting-week identifier could not be resolved for participant recency.' );
			}
			$dates = Support_Digests::resolved_dates( $row );
			if ( null === $dates ) {
				throw new \RuntimeException( 'A stored meeting-week date could not be resolved for participant recency.' );
			}
			$stored_dates[ $id ] = $dates;
		}
		$cancelled_set = array();
		$circuit_set   = array();
		foreach ( array_chunk( $stored_dates, 1000, true ) as $chunk ) {
			foreach ( Support_Digests::operational_week_states( $chunk ) as $id => $state ) {
				if ( true === ( $state['midweekCancelled'] ?? false ) ) {
					$cancelled_set[ (string) $id ] = true;
				}
				if ( true === ( $state['circuitVisit'] ?? false ) ) {
					$circuit_set[ (string) $id ] = true;
				}
			}
		}

		return array(
			'cancelledIds' => array_keys( $cancelled_set ),
			'circuitIds'   => array_keys( $circuit_set ),
		);
	}

	/**
	 * Find every cached participant whose history includes an inactive assignment.
	 *
	 * Fairness itself uses a six-month window, but cached assignment recency is
	 * all-time. The complete bounded week history must therefore drive this scan;
	 * otherwise an older cancelled assignment or a dormant circuit-visit CBS row
	 * can remain the apparent latest assignment indefinitely.
	 *
	 * Every stored week is read and must resolve to dates, with or without
	 * events, so a damaged week always stops the scan. Events are read only for
	 * the date range of those weeks (Support_Digests::operational_week_states()),
	 * so an event outside every stored week is never read or validated here.
	 *
	 * @param array{cancelledIds:list<string>,circuitIds:list<string>}|null $inactive_week_ids Preloaded inactive week IDs.
	 * @return array<string,?string> Effective latest assignment timestamps for participants touched by inactive rows.
	 * @throws \RuntimeException When complete week or assignment state cannot be read.
	 */
	private static function cancelled_assignment_recency_overrides( ?array $inactive_week_ids = null ): array {
		global $wpdb;
		$inactive_week_ids ??= self::inactive_recency_week_ids();
		$cancelled_ids       = $inactive_week_ids['cancelledIds'];
		$circuit_ids         = $inactive_week_ids['circuitIds'];
		if ( array() === $cancelled_ids && array() === $circuit_ids ) {
			return array();
		}

		$inactive_conditions = array();
		$args                = array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ) );
		if ( array() !== $cancelled_ids ) {
			$cancelled_in          = implode( ',', array_fill( 0, count( $cancelled_ids ), '%s' ) );
			$inactive_conditions[] = "p.meeting_week_id IN ($cancelled_in)";
			array_push( $args, ...$cancelled_ids );
		}
		if ( array() !== $circuit_ids ) {
			$circuit_in            = implode( ',', array_fill( 0, count( $circuit_ids ), '%s' ) );
			$inactive_conditions[] = "(p.meeting_week_id IN ($circuit_in) AND p.part_type = %s)";
			array_push( $args, ...$circuit_ids );
			$args[] = 'cbs';
		}
		$inactive_where = implode( ' OR ', $inactive_conditions );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated fragment is a generated %s placeholder list; every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT a.participant_id
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.meeting_part_id
				 WHERE ($inactive_where)
				 ORDER BY BINARY a.participant_id
				 LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Inactive event-week assignment participants could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The inactive event-week participant set is too large to evaluate safely.' );
		}
		$participant_ids = array_values(
			array_filter(
				array_map( static fn( array $row ): string => (string) ( $row['participant_id'] ?? '' ), $rows )
			)
		);
		return self::effective_last_assigned_dates( $participant_ids, $cancelled_ids, $circuit_ids );
	}

	/**
	 * Resolve recency while excluding cancelled weeks and dormant circuit CBS rows.
	 *
	 * @param array $participant_ids        Participant identifiers.
	 * @param array $cancelled_week_ids     Cancelled meeting-week identifiers to exclude.
	 * @param array $circuit_visit_week_ids Circuit weeks whose CBS rows are dormant.
	 * @phpstan-param list<string> $participant_ids
	 * @phpstan-param list<string> $cancelled_week_ids
	 * @phpstan-param list<string> $circuit_visit_week_ids
	 * @return array<string,?string> Effective latest assignment timestamp by requested participant.
	 * @throws \RuntimeException When complete assignment state cannot be read.
	 */
	private static function effective_last_assigned_dates( array $participant_ids, array $cancelled_week_ids, array $circuit_visit_week_ids ): array {
		global $wpdb;
		$participant_ids        = array_values( array_unique( array_filter( array_map( 'strval', $participant_ids ) ) ) );
		$cancelled_week_ids     = array_values( array_unique( array_filter( array_map( 'strval', $cancelled_week_ids ) ) ) );
		$circuit_visit_week_ids = array_values( array_unique( array_filter( array_map( 'strval', $circuit_visit_week_ids ) ) ) );
		sort( $participant_ids, SORT_STRING );
		sort( $cancelled_week_ids, SORT_STRING );
		sort( $circuit_visit_week_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > 3000 || count( $cancelled_week_ids ) > 3000 || count( $circuit_visit_week_ids ) > 3000 ) {
			throw new \RuntimeException( 'The participant recency set is too large to evaluate safely.' );
		}
		$out              = array_fill_keys( $participant_ids, null );
		$participant_in   = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$cancelled_filter = '';
		$circuit_filter   = '';
		$args             = array_merge(
			array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ), Tables::name( 'meeting_weeks' ) ),
			$participant_ids,
			array( 'chairman', ...self::CHAIRMAN_DERIVED_TYPES )
		);
		if ( array() !== $cancelled_week_ids ) {
			$cancelled_in     = implode( ',', array_fill( 0, count( $cancelled_week_ids ), '%s' ) );
			$cancelled_filter = " AND p.meeting_week_id NOT IN ($cancelled_in)";
			array_push( $args, ...$cancelled_week_ids );
		}
		if ( array() !== $circuit_visit_week_ids ) {
			$circuit_in     = implode( ',', array_fill( 0, count( $circuit_visit_week_ids ), '%s' ) );
			$circuit_filter = " AND NOT (p.part_type = %s AND p.meeting_week_id IN ($circuit_in))";
			$args[]         = 'cbs';
			array_push( $args, ...$circuit_visit_week_ids );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Interpolated fragments contain only generated %s placeholder lists; every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.participant_id,MAX(a.created_at) AS last_assigned_date
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.meeting_part_id
				 INNER JOIN %i w ON w.id = p.meeting_week_id
				 WHERE a.participant_id IN ($participant_in)
				   AND NOT (a.role = %s AND p.part_type IN (%s,%s,%s)){$cancelled_filter}{$circuit_filter}
				 GROUP BY a.participant_id
				 LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Effective participant assignment recency could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'Effective participant assignment recency is too large to evaluate safely.' );
		}
		foreach ( $rows as $row ) {
			$id = (string) ( $row['participant_id'] ?? '' );
			if ( isset( $out[ $id ] ) || array_key_exists( $id, $out ) ) {
				$value      = $row['last_assigned_date'] ?? null;
				$out[ $id ] = is_string( $value ) && '' !== $value ? $value : null;
			}
		}
		return $out;
	}

	/**
	 * Return compact adjacent-week assignment details for one eligible candidate.
	 *
	 * @param array<string,mixed> $history        Preloaded assignment history.
	 * @param string              $participant_id Participant identifier.
	 * @return array{currentWeek:list<array{title:string,role:string}>,previousWeek:list<array{title:string,role:string}>,nextWeek:list<array{title:string,role:string}>}
	 */
	private static function assignment_context_for_candidate( array $history, string $participant_id ): array {
		$stored = is_array( $history['assignmentContext'][ $participant_id ] ?? null )
			? $history['assignmentContext'][ $participant_id ]
			: array();
		$out    = array();
		foreach ( array( 'currentWeek', 'previousWeek', 'nextWeek' ) as $bucket ) {
			$rows           = is_array( $stored[ $bucket ] ?? null ) ? $stored[ $bucket ] : array();
			$out[ $bucket ] = array_values(
				array_map(
					static fn( array $row ): array => array(
						'title' => (string) ( $row['title'] ?? '' ),
						'role'  => (string) ( $row['role'] ?? '' ),
					),
					array_filter( $rows, 'is_array' )
				)
			);
		}
		return $out;
	}

	/**
	 * Whether two resolved dates fall within a symmetric calendar-month window.
	 *
	 * @param string $current_iso   Target resolved date.
	 * @param string $candidate_iso Candidate resolved date.
	 * @param int    $months       Inclusive month distance.
	 */
	private static function within_month_window( string $current_iso, string $candidate_iso, int $months ): bool {
		$current   = self::month_ordinal( $current_iso );
		$candidate = self::month_ordinal( $candidate_iso );
		return null !== $current && null !== $candidate && abs( $candidate - $current ) <= $months;
	}

	/**
	 * Convert a resolved ISO date to a zero-based calendar-month ordinal.
	 *
	 * @param string $iso Resolved ISO date.
	 */
	private static function month_ordinal( string $iso ): ?int {
		if ( 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])-\d{2}$/', $iso, $match ) ) {
			return null;
		}
		return ( (int) $match[1] * 12 ) + (int) $match[2] - 1;
	}

	/**
	 * Whether an assignment row is a valid derived chairman cascade.
	 *
	 * @param array<string,mixed> $row         Assignment/history row.
	 * @param string|null         $chairman_id Actual chairman for that week.
	 */
	private static function is_valid_chairman_cascade( array $row, ?string $chairman_id ): bool {
		return null !== $chairman_id
			&& (string) $row['participant_id'] === $chairman_id
			&& 'chairman' === $row['role']
				&& in_array( $row['part_type'], self::CHAIRMAN_DERIVED_TYPES, true );
	}

	/**
	 * Load the authoritative chairman for a locked meeting week.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @throws \RuntimeException When chairman state cannot be read completely.
	 */
	private static function chairman_for_week( string $week_id ): ?string {
		global $wpdb;
		$parts_table       = Tables::name( 'meeting_parts' );
		$assignments_table = Tables::name( 'assignments' );
		Db::clear_error();
		$part_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY part_number, id LIMIT 3001',
				$parts_table,
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $part_rows ) ) {
			throw new \RuntimeException( 'Chairman meeting parts could not be read safely.' );
		}
		if ( count( $part_rows ) > 3000 ) {
			throw new \RuntimeException( 'The chairman meeting part list is too large to evaluate safely.' );
		}
		Db::clear_error();
		$assignment_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.* FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s LIMIT 3001',
				$assignments_table,
				$parts_table,
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $assignment_rows ) ) {
			throw new \RuntimeException( 'Chairman assignments could not be read safely.' );
		}
		if ( count( $assignment_rows ) > 3000 ) {
			throw new \RuntimeException( 'The chairman assignment list is too large to evaluate safely.' );
		}
		return self::chairman_from_assignments( $part_rows, $assignment_rows );
	}

	/**
	 * Find the actual chairman among existing assignments for a week.
	 *
	 * @param array<int,array<string,mixed>> $parts       Meeting parts.
	 * @param array<int,array<string,mixed>> $assignments Existing assignments.
	 */
	private static function chairman_from_assignments( array $parts, array $assignments ): ?string {
		$chair_parts = array();
		foreach ( $parts as $part ) {
			if ( 'chairman' === $part['part_type'] ) {
				$chair_parts[ (string) $part['id'] ] = true;
			}
		}
		$chairman_id = null;
		foreach ( $assignments as $assignment ) {
			if ( 'chairman' === $assignment['role'] && isset( $chair_parts[ (string) $assignment['meeting_part_id'] ] ) ) {
				$candidate_id = (string) $assignment['participant_id'];
				if ( null !== $chairman_id && $chairman_id !== $candidate_id ) {
					return null;
				}
				$chairman_id = $candidate_id;
			}
		}
		return $chairman_id;
	}

	/**
	 * Put configured chairman candidates in next-in-rotation order.
	 *
	 * Candidates absent from the configured list retain their fair-score order
	 * as the fallback used when no configured chairman remains eligible.
	 *
	 * @param array<int,array<string,mixed>> $candidates    Eligible candidates in fair-score order.
	 * @param array                          $order         Configured chairman order.
	 * @param string|null                    $last_id       Most recent prior chairman.
	 * @phpstan-param list<array<string,mixed>> $candidates
	 * @phpstan-param list<string> $order
	 * @phpstan-return list<array<string,mixed>>
	 */
	private static function prioritize_chairman_candidates( array $candidates, array $order, ?string $last_id ): array {
		return self::rotate_rotation_partition( $candidates, $order, $last_id );
	}

	/**
	 * Put configured candidates in next-in-rotation order.
	 *
	 * Only candidates already admitted by the authoritative eligibility filter
	 * reach this helper. Configured participants absent from that candidate pool
	 * are therefore never reintroduced by a preferred order.
	 *
	 * @param array<int,array<string,mixed>> $candidates    Eligible candidates in fair-score order.
	 * @param array                          $order         Configured participant order.
	 * @param string|null                    $last_id       Most recent prior assignee for this rotation.
	 * @param array<string,bool>             $previous_week Participants who worked in the prior week.
	 * @phpstan-param list<array<string,mixed>> $candidates
	 * @phpstan-param list<string> $order
	 * @phpstan-return list<array<string,mixed>>
	 */
	private static function prioritize_rotation_candidates( array $candidates, array $order, ?string $last_id, array $previous_week = array() ): array {
		if ( array() === $order || array() === $candidates ) {
			return $candidates;
		}
		$fresh  = array_values( array_filter( $candidates, static fn( array $candidate ): bool => ! isset( $previous_week[ $candidate['id'] ] ) ) );
		$recent = array_values( array_filter( $candidates, static fn( array $candidate ): bool => isset( $previous_week[ $candidate['id'] ] ) ) );
		return array_merge( self::rotate_rotation_partition( $fresh, $order, $last_id ), self::rotate_rotation_partition( $recent, $order, $last_id ) );
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.IncorrectTypeHint -- Native PHP has no list type; PHPStan uses the narrower PHPDoc type.
	/**
	 * The most recent assignee who is still in the rotation's order.
	 *
	 * When the latest chairman or conductor has left the order (they departed or
	 * were removed), the one before them still marks the rotation's place: with
	 * [A,B,C,D] and C removed, the anchor becomes B and D is next, as it would
	 * have been. Without any such assignee the rotation starts at the top.
	 *
	 * @param list<string> $order  Configured participant order.
	 * @param list<string> $recent Recent assignees for this rotation, nearest first.
	 */
	private static function rotation_anchor( array $order, array $recent ): ?string {
		$in_order = array_fill_keys( $order, true );
		foreach ( $recent as $id ) {
			if ( isset( $in_order[ $id ] ) ) {
				return $id;
			}
		}
		return null;
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.IncorrectTypeHint

	/**
	 * Apply a configured rotation inside one consecutive-week preference bucket.
	 *
	 * @param array<int,array<string,mixed>> $candidates Candidate bucket.
	 * @param array                          $order      Configured participant order.
	 * @param string|null                    $last_id    Most recent prior assignee.
	 * @phpstan-param list<array<string,mixed>> $candidates
	 * @phpstan-param list<string> $order
	 * @phpstan-return list<array<string,mixed>>
	 */
	private static function rotate_rotation_partition( array $candidates, array $order, ?string $last_id ): array {
		$start       = null === $last_id ? -1 : array_search( $last_id, $order, true );
		$start       = false === $start ? -1 : (int) $start;
		$by_id       = array();
		$prioritized = array();
		foreach ( $candidates as $candidate ) {
			$by_id[ (string) $candidate['id'] ] = $candidate;
		}
		$count = count( $order );
		for ( $offset = 1; $offset <= $count; ++$offset ) {
			$id = (string) $order[ ( $start + $offset + $count ) % $count ];
			if ( isset( $by_id[ $id ] ) ) {
				$prioritized[] = $by_id[ $id ];
				unset( $by_id[ $id ] );
			}
		}
		foreach ( $candidates as $candidate ) {
			if ( isset( $by_id[ (string) $candidate['id'] ] ) ) {
				$prioritized[] = $candidate;
			}
		}
		return $prioritized;
	}

	/**
	 * Select chronologically preceding meeting weeks from human workbook labels.
	 *
	 * @param array<string,mixed>            $current    Current meeting-week row.
	 * @param array<int,array<string,mixed>> $candidates Candidate meeting weeks.
	 * @param int                            $limit      Maximum IDs to return.
	 * @return list<string> Prior week IDs, nearest first.
	 */
	private static function prior_week_ids( array $current, array $candidates, int $limit ): array {
		$current_iso = self::week_start_for_rules( $current );
		if ( null === $current_iso || $limit <= 0 ) {
			return array();
		}
		$prior = array();
		foreach ( $candidates as $candidate ) {
			$id  = isset( $candidate['id'] ) ? (string) $candidate['id'] : '';
			$iso = self::week_start_for_rules( $candidate );
			if ( '' === $id || null === $iso || $iso >= $current_iso ) {
				continue;
			}
			$prior[] = array(
				'id'  => $id,
				'iso' => $iso,
			);
		}
		usort(
			$prior,
			static function ( array $a, array $b ): int {
				$date_order = strcmp( (string) $b['iso'], (string) $a['iso'] );
				return 0 !== $date_order ? $date_order : strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		return array_values( array_map( static fn( array $row ): string => (string) $row['id'], array_slice( $prior, 0, $limit ) ) );
	}

	/**
	 * Select the rule neighbours connected only by cancelled meeting weeks.
	 *
	 * The nearest stored row is not necessarily an adjacent meeting: an ordinary
	 * missing import must not create a false repeat conflict. A wider gap becomes
	 * consecutive only when every intervening weekly date was explicitly cancelled.
	 *
	 * @param array<string,mixed>            $current         Current meeting week.
	 * @param array<int,array<string,mixed>> $candidates      Operational candidate weeks.
	 * @param array<string,bool>             $cancelled_dates Cancelled Monday-start week-date set.
	 * @return array{previous:?string,next:?string} Connected adjacent week IDs.
	 */
	private static function connected_adjacent_week_ids( array $current, array $candidates, array $cancelled_dates ): array {
		$adjacent    = self::adjacent_week_ids( $current, $candidates );
		$current_iso = self::week_start_for_rules( $current );
		if ( null === $current_iso ) {
			return array(
				'previous' => null,
				'next'     => null,
			);
		}

		$dates_by_id = array();
		foreach ( $candidates as $candidate ) {
			$id  = isset( $candidate['id'] ) ? (string) $candidate['id'] : '';
			$iso = self::week_start_for_rules( $candidate );
			if ( '' !== $id && null !== $iso ) {
				$dates_by_id[ $id ] = $iso;
			}
		}
		foreach ( array( 'previous', 'next' ) as $direction ) {
			$id = $adjacent[ $direction ];
			if (
				null !== $id
				&& ! self::meeting_neighbor_connected( $current_iso, $dates_by_id[ $id ] ?? null, $cancelled_dates )
			) {
				$adjacent[ $direction ] = null;
			}
		}
		return $adjacent;
	}

	/**
	 * Whether a chronological neighbour is connected only by cancelled weeks.
	 *
	 * Direct seven-day neighbours always qualify. A more distant row participates
	 * in repeat rules and replacement context only when every intervening weekly
	 * date belongs to a configured no-meeting event; ordinary gaps in imported
	 * schedule data must not be presented as the previous or next week.
	 *
	 * @param string             $current_iso     Current Monday-start week date.
	 * @param string|null        $neighbor_iso    Neighbouring Monday-start week date.
	 * @param array<string,bool> $cancelled_dates Cancelled Monday-start week-date set.
	 */
	private static function meeting_neighbor_connected( string $current_iso, ?string $neighbor_iso, array $cancelled_dates ): bool {
		if ( null === $neighbor_iso ) {
			return false;
		}
		$timezone = new \DateTimeZone( 'UTC' );
		$current  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $current_iso, $timezone );
		$neighbor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $neighbor_iso, $timezone );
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
	 * Select the true chronologically adjacent meeting weeks.
	 *
	 * The previous week remains separate because it drives the workload preference,
	 * while both neighbours enforce the symmetric consecutive-part-type rule when an
	 * older schedule is backfilled after a later week has already been assigned.
	 *
	 * @param array<string,mixed>            $current    Current meeting-week row.
	 * @param array<int,array<string,mixed>> $candidates Candidate meeting weeks.
	 * @return array{previous:?string,next:?string} Adjacent week IDs.
	 */
	private static function adjacent_week_ids( array $current, array $candidates ): array {
		$current_iso = self::week_start_for_rules( $current );
		$previous    = null;
		$next        = null;
		if ( null === $current_iso ) {
			return array(
				'previous' => null,
				'next'     => null,
			);
		}

		foreach ( $candidates as $candidate ) {
			$id  = isset( $candidate['id'] ) ? (string) $candidate['id'] : '';
			$iso = self::week_start_for_rules( $candidate );
			if ( '' === $id || null === $iso || $iso === $current_iso ) {
				continue;
			}
			$row = array(
				'id'  => $id,
				'iso' => $iso,
			);
			if ( $iso < $current_iso && ( null === $previous || $iso > $previous['iso'] || ( $iso === $previous['iso'] && $id < $previous['id'] ) ) ) {
				$previous = $row;
			}
			if ( $iso > $current_iso && ( null === $next || $iso < $next['iso'] || ( $iso === $next['iso'] && $id < $next['id'] ) ) ) {
				$next = $row;
			}
		}

		return array(
			'previous' => null === $previous ? null : (string) $previous['id'],
			'next'     => null === $next ? null : (string) $next['id'],
		);
	}

	/**
	 * Resolve a stable chronological key, placing malformed labels last in-month.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 */
	private static function week_sort_key( array $week ): string {
		$iso = self::week_iso_for_rules( $week );
		if ( null !== $iso ) {
			return $iso;
		}
		return sprintf( '%04d-%02d-99', (int) ( $week['year'] ?? 0 ), (int) ( $week['month'] ?? 0 ) );
	}

	/**
	 * Calculate a deterministic fairness score for a candidate.
	 *
	 * @param array<string,mixed> $p       Participant rule row.
	 * @param array<string,mixed> $part    Meeting-part database row.
	 * @param string              $role    Assignment role.
	 * @param array<string,mixed> $history Assignment history.
	 * @param string              $week_id Meeting-week identifier.
	 *
	 * @return array{int,int,int,string,int,string,string} Candidate score tuple.
	 */
	private static function score( array $p, array $part, string $role, array $history, string $week_id ): array {
		$pct           = max( 1, (int) ( $p['recommendation_percentage'] ?? 100 ) );
		$mult          = 100 / min( 100, $pct );
		$key           = self::assignment_type_history_key(
			(string) $p['id'],
			(string) $part['part_type'],
			(string) $part['section']
		);
		$last_assigned = array_key_exists( (string) $p['id'], $history['lastAssigned'] ?? array() )
			? $history['lastAssigned'][ (string) $p['id'] ]
			: ( $p['last_assigned_date'] ?? null );
		return array(
			(int) round( ( $history['month'][ $p['id'] ] ?? 0 ) * 100 * $mult ),
			(int) round( ( $history['type'][ $key ] ?? 0 ) * 100 * $mult ),
			(int) round( ( $history['total'][ $p['id'] ] ?? 0 ) * 100 * $mult ),
			empty( $last_assigned ) ? '0000-00-00' : (string) $last_assigned,
			max( 0, (int) $p['rating'] - self::effective_min_rating( $part, $role ) ),
			self::schedule_tiebreak_key( $week_id, (string) ( $part['id'] ?? '' ), $role, (string) $p['id'] ),
			(string) $p['id'],
		);
	}

	/**
	 * Rank one assignment slot while evaluating each candidate score once.
	 *
	 * The assignment history changes after every selected slot, so callers must
	 * rebuild this decorated list for each slot. Keeping the digest out of the
	 * comparison callback avoids repeatedly hashing the same participant while
	 * preserving previous-week priority, a new partner before a repeated one, and the score tuple's total ordering.
	 *
	 * @param array<int,array<string,mixed>> $candidates Eligible participants.
	 * @param array<string,mixed>            $part       Meeting-part database row.
	 * @param string                         $role       Assignment role.
	 * @param array<string,mixed>            $history    Assignment history.
	 * @param string                         $week_id    Meeting-week identifier.
	 * @param string                         $counterpart_id The other person on the part, or '' when there is none.
	 *
	 * @return array<int,array<string,mixed>> Ranked participants.
	 */
	private static function rank_candidates( array $candidates, array $part, string $role, array $history, string $week_id, string $counterpart_id = '' ): array {
		$ranked = array();
		foreach ( $candidates as $candidate ) {
			$score    = self::score( $candidate, $part, $role, $history, $week_id );
			$pairing  = self::pairing( $history, (string) $candidate['id'], $counterpart_id );
			$ranked[] = array(
				'participant' => $candidate,
				// How much each has done comes first (last week, this month, this kind of part, in all),
				// and only then who has not been with the same partner.
				'load'        => array( isset( $history['previousWeek'][ $candidate['id'] ] ) ? 1 : 0, $score[0], $score[1], $score[2] ),
				'pairing'     => array( $pairing['count'], (string) $pairing['lastDate'] ),
				'score'       => $score,
			);
		}
		usort(
			$ranked,
			static function ( array $left, array $right ): int {
				$first = array( $left['load'], $left['pairing'] ) <=> array( $right['load'], $right['pairing'] );
				return 0 !== $first ? $first : self::compare_score( $left['score'], $right['score'] );
			}
		);
		return array_values( array_column( $ranked, 'participant' ) );
	}

	/**
	 * Produce the local scheduler's slot-specific pseudorandom tiebreak.
	 *
	 * Names are deliberately excluded. Length-prefixed components prevent
	 * ambiguous concatenations, and the participant ID is retained separately
	 * in the score as a total-order fallback for a theoretical digest collision.
	 *
	 * @param string $week_id       Meeting-week identifier.
	 * @param string $part_id       Meeting-part identifier.
	 * @param string $role          Assignment role.
	 * @param string $participant_id Participant identifier.
	 */
	private static function schedule_tiebreak_key( string $week_id, string $part_id, string $role, string $participant_id ): string {
		$context = '';
		foreach ( array( 'clm-schedule-tiebreak-v2', $week_id, $part_id, $role, $participant_id ) as $value ) {
			$context .= strlen( $value ) . ':' . $value . '|';
		}
		return hash( 'sha256', $context );
	}

	/**
	 * Build the fairness-history key for one assignment type.
	 *
	 * Opening and closing prayer share a single rotation. Other part types retain
	 * their section-specific histories.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param string $part_type      Meeting-part type.
	 * @param string $section        Meeting-part section.
	 */
	private static function assignment_type_history_key( string $participant_id, string $part_type, string $section ): string {
		$type = 'prayer' === $part_type ? 'prayer' : $part_type . ':' . $section;

		return $participant_id . '|' . $type;
	}

	/**
	 * What "Last on this part" compares: the kind of part with the role on it, so a turn as assistant
	 * is not one as student, nor reading the Bible study one of conducting it. The prayers are one kind.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param string $part_type      Meeting-part type.
	 * @param string $section        Meeting-part section.
	 * @param string $role           Assignment role.
	 */
	private static function part_recency_key( string $participant_id, string $part_type, string $section, string $role ): string {
		return $participant_id . '|' . ( in_array( $role, array( 'counselor', 'prayer' ), true ) ? $role : $part_type . ':' . $section . ':' . $role );
	}

	/**
	 * The role of the other person on a part for two, or null.
	 *
	 * @param array<string,mixed> $part Meeting-part database row.
	 * @param string              $role Assignment role.
	 */
	private static function counterpart_role( array $part, string $role ): ?string {
		$others = array(
			'student'   => 'assistant',
			'assistant' => 'student',
		);
		return empty( $part['requires_assistant'] ) ? null : $others[ $role ] ?? null;
	}

	/**
	 * The same key whichever of the two was the student.
	 *
	 * @param string $one_id   One participant.
	 * @param string $other_id The other one.
	 */
	private static function pairing_key( string $one_id, string $other_id ): string {
		return strcmp( $one_id, $other_id ) <= 0 ? $one_id . '|' . $other_id : $other_id . '|' . $one_id;
	}

	/**
	 * How often two people had a part together in the six months before this meeting, either way round.
	 *
	 * @param array<string,mixed> $history  Assignment history.
	 * @param string              $one_id   One participant.
	 * @param string              $other_id The other one, or '' when there is none yet.
	 * @return array{count:int,lastDate:?string}
	 */
	private static function pairing( array $history, string $one_id, string $other_id ): array {
		return $history['pairings'][ self::pairing_key( $one_id, $other_id ) ] ?? array(
			'count'    => 0,
			'lastDate' => null,
		);
	}

	/**
	 * Keep the current auto-assignment pool synchronized with its persisted cache.
	 *
	 * @param array<int,array<string,mixed>> $participants Mutable candidate pool.
	 * @param string                         $participant_id Assigned participant identifier.
	 * @param string                         $assigned_at    Assignment timestamp.
	 * @param array<string,mixed>|null       $history        Mutable effective fairness history.
	 */
	private static function record_in_memory_assignment_recency(
		array &$participants,
		string $participant_id,
		string $assigned_at,
		?array &$history = null
	): void {
		foreach ( $participants as &$participant ) {
			if ( (string) $participant['id'] === $participant_id ) {
				$participant['last_assigned_date'] = $assigned_at;
				break;
			}
		}
		unset( $participant );
		if ( null !== $history ) {
			$history['lastAssigned'][ $participant_id ] = $assigned_at;
		}
	}

	/**
	 * Record one committed auto-assignment in the in-memory fairness history.
	 *
	 * @param array<string,mixed> $history     Mutable assignment history.
	 * @param array<string,mixed> $participant Assigned participant row.
	 * @param array<string,mixed> $part        Assigned meeting-part row.
	 */
	private static function record_auto_assignment_history( array &$history, array $participant, array $part ): void {
		$participant_id                      = (string) $participant['id'];
		$history['month'][ $participant_id ] = ( $history['month'][ $participant_id ] ?? 0 ) + 1;
		$history['total'][ $participant_id ] = ( $history['total'][ $participant_id ] ?? 0 ) + 1;
		$key                                 = self::assignment_type_history_key(
			$participant_id,
			(string) $part['part_type'],
			(string) $part['section']
		);
		$history['type'][ $key ]             = ( $history['type'][ $key ] ?? 0 ) + 1;
	}

	/**
	 * Compare two deterministic assignment score tuples.
	 *
	 * @param array{int,int,int,string,int,string,string} $a First score.
	 * @param array{int,int,int,string,int,string,string} $b Second score.
	 *
	 * @return int Sort comparison result.
	 */
	private static function compare_score( array $a, array $b ): int {
		foreach ( array( 0, 1, 2 ) as $index ) {
			if ( $a[ $index ] !== $b[ $index ] ) {
				return $a[ $index ] <=> $b[ $index ];
			}
		}
		if ( $a[3] !== $b[3] ) {
			return strcmp( (string) $a[3], (string) $b[3] );
		}
		$rating_comparison = $a[4] <=> $b[4];
		if ( 0 !== $rating_comparison ) {
			return $rating_comparison;
		}
		$tiebreak_comparison = strcmp( (string) $a[5], (string) $b[5] );
		return 0 !== $tiebreak_comparison ? $tiebreak_comparison : strcmp( (string) $a[6], (string) $b[6] );
	}

	/**
	 * Recompute a participant's denormalized last-assigned timestamp.
	 *
	 * Opening and concluding chairman rows are system-derived projections of the
	 * primary chairman duty. Their later creation time must not make that one duty
	 * look like a newer assignment or distort subsequent fairness scoring.
	 *
	 * @param string $participant_id Participant identifier.
	 * @throws \RuntimeException When assignment history cannot be read or saved.
	 */
	private static function recompute_last_assigned( string $participant_id ): void {
		global $wpdb;
		$assignments = Tables::name( 'assignments' );
		$parts       = Tables::name( 'meeting_parts' );
		Db::clear_error();
		$last = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(a.created_at)
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.meeting_part_id
				 WHERE a.participant_id = %s
				   AND NOT (a.role = %s AND p.part_type IN (%s,%s,%s))',
				$assignments,
				$parts,
				$participant_id,
				'chairman',
				'openingComments',
				'concludingComments',
				'chairmanTalk'
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Participant assignment cache history could not be read.' );
		}
		$last_assigned = is_string( $last ) && '' !== $last ? $last : null;
		Db::assert_write(
			$wpdb->update( Tables::name( 'participants' ), array( 'last_assigned_date' => $last_assigned ), array( 'id' => $participant_id ) ),
			'Participant assignment cache could not be recomputed.'
		);
	}

	/**
	 * Recompute cached assignment recency for a batch of participants.
	 *
	 * Chunks sorted unique participant identifiers, queries each chunk's latest
	 * qualifying assignment timestamp with one grouped SELECT excluding the
	 * parts that only follow the chairman, as recompute_last_assigned()
	 * does, and updates participants in one CASE UPDATE per chunk.
	 *
	 * @param array $participant_ids Affected participant identifiers.
	 * @phpstan-param array<int,int|string> $participant_ids
	 * @throws \RuntimeException When assignment history cannot be read or saved.
	 */
	private static function recompute_last_assigned_batch( array $participant_ids ): void {
		global $wpdb;
		$normalized = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $participant_ids ),
					static fn( string $id ): bool => '' !== $id
				)
			)
		);
		if ( array() === $normalized ) {
			return;
		}
		sort( $normalized, SORT_STRING );

		$assignments  = Tables::name( 'assignments' );
		$parts        = Tables::name( 'meeting_parts' );
		$participants = Tables::name( 'participants' );

		foreach ( array_chunk( $normalized, self::RECOMPUTE_LAST_ASSIGNED_BATCH ) as $chunk ) {
			$in_placeholders      = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$derived_placeholders = implode( ',', array_fill( 0, count( self::CHAIRMAN_DERIVED_TYPES ), '%s' ) );
			$select_args          = array_merge(
				array( $assignments, $parts ),
				$chunk,
				array( 'chairman' ),
				self::CHAIRMAN_DERIVED_TYPES
			);
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Interpolated fragments contain only generated %s placeholders; every value remains a prepare argument.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.participant_id, MAX(a.created_at) AS last_assigned_date
					 FROM %i a
					 INNER JOIN %i p ON p.id = a.meeting_part_id
					 WHERE a.participant_id IN ($in_placeholders)
					   AND NOT (a.role = %s AND p.part_type IN ($derived_placeholders))
					 GROUP BY a.participant_id",
					...$select_args
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Participant assignment cache history could not be read.' );
			}

			$latest_by_participant = array_fill_keys( $chunk, null );
			foreach ( $rows as $row ) {
				$id = (string) ( $row['participant_id'] ?? '' );
				if ( array_key_exists( $id, $latest_by_participant ) ) {
					$value                        = $row['last_assigned_date'] ?? null;
					$latest_by_participant[ $id ] = is_string( $value ) && '' !== $value ? $value : null;
				}
			}

			$case_clauses = array();
			$update_args  = array( $participants );
			foreach ( $chunk as $id ) {
				$value = $latest_by_participant[ $id ];
				if ( null === $value ) {
					$case_clauses[] = 'WHEN %s THEN NULL';
					$update_args[]  = $id;
				} else {
					$case_clauses[] = 'WHEN %s THEN %s';
					$update_args[]  = $id;
					$update_args[]  = $value;
				}
			}
			$case_sql = implode( ' ', $case_clauses );
			array_push( $update_args, ...$chunk );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Interpolated fragments contain only validated CASE/IN placeholders and literal NULL tokens; every value remains a prepare argument.
			Db::assert_write(
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET last_assigned_date = CASE id $case_sql END WHERE id IN ($in_placeholders)",
						...$update_args
					)
				),
				'Participant assignment cache could not be recomputed.'
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
	}

	/**
	 * Insert restored revision assignment rows in chunked multi-row batches.
	 *
	 * Nullable metadata columns (`created_by`, `updated_at`) emit literal SQL
	 * `NULL` tokens when absent so `$wpdb->prepare()` never coerces them to
	 * zero or empty strings.
	 *
	 * @param array  $rows          Normalized assignment rows to insert.
	 * @param string $error_message Error message if any chunk insert fails.
	 * @phpstan-param list<array{
	 *   id:string,
	 *   meeting_part_id:string,
	 *   participant_id:string,
	 *   group_id:int,
	 *   classroom:string,
	 *   role:string,
	 *   same_week_conflict_override:int,
	 *   is_draft:int,
	 *   created_by:?int,
	 *   created_at:string,
	 *   updated_at:?string
	 * }> $rows
	 * @throws \RuntimeException When a batch insert fails.
	 */
	private static function insert_restored_assignments_batch( array $rows, string $error_message ): void {
		global $wpdb;
		if ( array() === $rows ) {
			return;
		}
		$table = Tables::name( 'assignments' );
		foreach ( array_chunk( $rows, self::RESTORE_ASSIGNMENT_BATCH ) as $chunk ) {
			$value_groups = array();
			$args         = array( $table );
			foreach ( $chunk as $row ) {
				$created_by_sql = null === $row['created_by'] ? 'NULL' : '%d';
				$updated_at_sql = null === $row['updated_at'] ? 'NULL' : '%s';
				$value_groups[] = "(%s, %s, %s, %d, %s, %s, %d, %d, $created_by_sql, %s, $updated_at_sql)";
				$args[]         = $row['id'];
				$args[]         = $row['meeting_part_id'];
				$args[]         = $row['participant_id'];
				$args[]         = $row['group_id'];
				$args[]         = $row['classroom'];
				$args[]         = $row['role'];
				$args[]         = $row['same_week_conflict_override'];
				$args[]         = $row['is_draft'];
				if ( null !== $row['created_by'] ) {
					$args[] = $row['created_by'];
				}
				$args[] = $row['created_at'];
				if ( null !== $row['updated_at'] ) {
					$args[] = $row['updated_at'];
				}
			}
			$values_sql = implode( ', ', $value_groups );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic VALUES list of validated placeholders and literal NULL tokens; every value remains a prepare argument.
			Db::assert_write(
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO %i (id, meeting_part_id, participant_id, group_id, classroom, role, same_week_conflict_override, is_draft, created_by, created_at, updated_at) VALUES $values_sql",
						...$args
					)
				),
				$error_message
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
	}

	/**
	 * Lock assignments and participants affected by deleting a meeting week.
	 *
	 * The meeting-week row must already be locked by the caller. Participant rows
	 * are acquired in stable identifier order before any assignment is deleted so
	 * the denormalized cache can be recomputed without racing another edit.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @return list<string> Sorted affected participant identifiers.
	 * @throws \RuntimeException When affected assignment rows cannot be locked.
	 */
	private static function lock_week_assignment_participants( string $week_id ): array {
		$preview         = self::week_assignment_participant_rows( $week_id, false );
		$participant_ids = self::lock_assignment_participant_rows( $preview );
		$locked          = self::week_assignment_participant_rows( $week_id, true );
		self::assert_assignment_row_set_snapshot(
			$preview,
			$locked,
			$participant_ids,
			'Meeting assignments changed while their participants were being locked. Reload and try again.'
		);
		return $participant_ids;
	}

	/**
	 * Lock assignments and participants affected by deleting a meeting part.
	 *
	 * The meeting-week and part rows must already be locked by the caller.
	 *
	 * @param string $part_id Meeting-part identifier.
	 * @return list<string> Sorted affected participant identifiers.
	 * @throws \RuntimeException When affected assignment rows cannot be locked.
	 */
	private static function lock_part_assignment_participants( string $part_id ): array {
		$preview         = self::part_assignment_participant_rows( $part_id, false );
		$participant_ids = self::lock_assignment_participant_rows( $preview );
		$locked          = self::part_assignment_participant_rows( $part_id, true );
		self::assert_assignment_row_set_snapshot(
			$preview,
			$locked,
			$participant_ids,
			'Part assignments changed while their participants were being locked. Reload and try again.'
		);
		return $participant_ids;
	}

	/**
	 * Read the assignment/participant projection for one meeting week.
	 *
	 * The nonlocking preview must be read first, followed by participant locks and
	 * only then this helper's locking read. This matches participant-management
	 * writers, which lock participant rows before checking assignment references.
	 *
	 * @param string $week_id   Meeting-week identifier.
	 * @param bool   $for_update Whether to lock assignment rows.
	 * @return list<array<string,mixed>> Assignment projections.
	 * @throws \RuntimeException When the complete assignment set cannot be read.
	 */
	private static function week_assignment_participant_rows( string $week_id, bool $for_update ): array {
		global $wpdb;
		Db::clear_error();
		$query = $for_update
			? $wpdb->prepare(
				'SELECT a.id,a.participant_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s ORDER BY BINARY a.participant_id,BINARY a.id LIMIT 3001 FOR UPDATE',
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				$week_id
			)
			: $wpdb->prepare(
				'SELECT a.id,a.participant_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s ORDER BY BINARY a.participant_id,BINARY a.id LIMIT 3001',
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				$week_id
			);
		$rows  = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both conditional branches above return a prepared query.
			$query,
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( $for_update ? 'Meeting assignments could not be locked for deletion.' : 'Meeting assignments could not be checked for deletion.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Meeting assignments are too large to delete safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Read the assignment/participant projection for one meeting part.
	 *
	 * @param string $part_id    Meeting-part identifier.
	 * @param bool   $for_update Whether to lock assignment rows.
	 * @return list<array<string,mixed>> Assignment projections.
	 * @throws \RuntimeException When the complete assignment set cannot be read.
	 */
	private static function part_assignment_participant_rows( string $part_id, bool $for_update ): array {
		global $wpdb;
		Db::clear_error();
		$query = $for_update
			? $wpdb->prepare(
				'SELECT id,participant_id,role,classroom,is_draft FROM %i WHERE meeting_part_id = %s ORDER BY BINARY participant_id,BINARY id LIMIT 3001 FOR UPDATE',
				Tables::name( 'assignments' ),
				$part_id
			)
			: $wpdb->prepare(
				'SELECT id,participant_id,role,classroom,is_draft FROM %i WHERE meeting_part_id = %s ORDER BY BINARY participant_id,BINARY id LIMIT 3001',
				Tables::name( 'assignments' ),
				$part_id
			);
		$rows  = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both conditional branches above return a prepared query.
			$query,
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( $for_update ? 'Part assignments could not be locked for deletion.' : 'Part assignments could not be checked for deletion.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Part assignments are too large to delete safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Lock the unique participant rows referenced by locked assignments.
	 *
	 * @param array<int,array<string,mixed>> $rows Locked assignment projections.
	 * @return list<string> Sorted affected participant identifiers.
	 */
	private static function lock_assignment_participant_rows( array $rows ): array {
		$participant_ids = array();
		foreach ( $rows as $row ) {
			$participant_id                     = Input::id( $row['participant_id'] ?? '', 'participantId' );
			$participant_ids[ $participant_id ] = true;
		}
		$participant_ids = array_keys( $participant_ids );
		sort( $participant_ids, SORT_STRING );
		foreach ( $participant_ids as $participant_id ) {
			self::participant_row( $participant_id, true );
		}
		return $participant_ids;
	}

	/**
	 * Ensure assignment rows did not change between their preview and lock.
	 *
	 * @param array<int,array<string,mixed>> $preview         Nonlocking preview.
	 * @param array<int,array<string,mixed>> $locked          Locked rows.
	 * @param array                          $participant_ids Participant rows locked before the assignment rows.
	 * @param string                         $message         Safe conflict message.
	 * @phpstan-param list<string> $participant_ids
	 * @throws Domain_Error When the assignment set changed before it was locked.
	 */
	private static function assert_assignment_row_set_snapshot( array $preview, array $locked, array $participant_ids, string $message ): void {
		$signature = static function ( array $rows ): array {
			$values = array_map(
				static fn( array $row ): string =>
					(string) ( $row['id'] ?? '' ) . "\0" . (string) ( $row['participant_id'] ?? '' ),
				$rows
			);
			sort( $values, SORT_STRING );
			return $values;
		};
		if ( $signature( $preview ) !== $signature( $locked ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private callers supply fixed internal conflict messages only.
			throw new Domain_Error( $message, 409, 'stale_assignment' );
		}

		$participants = array_fill_keys( $participant_ids, true );
		foreach ( $locked as $row ) {
			if ( ! isset( $participants[ (string) ( $row['participant_id'] ?? '' ) ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private callers supply fixed internal conflict messages only.
				throw new Domain_Error( $message, 409, 'stale_assignment' );
			}
		}
	}

	/**
	 * Validate a month/year pair supplied to a revision operation.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array{month:int,year:int} Validated period.
	 */
	private static function revision_period_input( array $input ): array {
		return array(
			'month' => Input::integer( $input['month'] ?? 0, 1, 12, 'month' ),
			'year'  => Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' ),
		);
	}

	/**
	 * Validate the opaque state token supplied by a client.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When the token is absent or malformed.
	 */
	private static function expected_state_token( array $input ): string {
		$token = strtolower( Input::text( $input['expectedToken'] ?? '', 64, 'expectedToken', true ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new Domain_Error( 'Invalid expectedToken.' );
		}
		return $token;
	}

	/**
	 * Validate the reviewed same-week state token for an explicit override.
	 *
	 * @param array<string,mixed> $input    Assignment request body.
	 * @param bool                $required Whether the request asks for an override.
	 * @return string|null Valid token, or null for a normal assignment.
	 * @throws Domain_Error When an override token is absent or malformed.
	 */
	private static function expected_same_week_conflict_token( array $input, bool $required ): ?string {
		if ( ! $required ) {
			return null;
		}
		$token = strtolower( Input::text( $input['sameWeekConflictToken'] ?? '', 64, 'sameWeekConflictToken', true ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new Domain_Error( 'Invalid sameWeekConflictToken.' );
		}
		return $token;
	}

	/**
	 * Parse one strict schedule-comparison period.
	 *
	 * @param string $value Untrusted YYYY-MM value.
	 * @param string $field Query parameter label.
	 * @return array{key:string,label:string,month:int,year:int}
	 * @throws Domain_Error When the period is malformed or outside the domain range.
	 * @throws \RuntimeException When the validated period cannot be formatted.
	 */
	private static function comparison_period( string $value, string $field ): array {
		$value   = Input::text( $value, 7, $field, true );
		$matches = array();
		if ( 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $value, $matches ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field is selected from fixed internal labels.
			throw new Domain_Error( sprintf( '%s must use YYYY-MM.', ucfirst( $field ) ) );
		}
		$year  = Input::integer( (int) $matches[1], 2000, 2200, $field . ' year' );
		$month = Input::integer( (int) $matches[2], 1, 12, $field . ' month' );
		$date  = \DateTimeImmutable::createFromFormat(
			'!Y-n-j',
			sprintf( '%04d-%d-1', $year, $month ),
			new \DateTimeZone( 'UTC' )
		);
		if ( false === $date ) {
			throw new \RuntimeException( 'The schedule comparison period could not be formatted safely.' );
		}
		return array(
			'key'   => sprintf( '%04d-%02d', $year, $month ),
			'label' => wp_date( 'F Y', $date->getTimestamp(), new \DateTimeZone( 'UTC' ) ),
			'month' => $month,
			'year'  => $year,
		);
	}

	/**
	 * Return display metadata for one comparison period.
	 *
	 * @param array{key:string,label:string,month:int,year:int} $period           Validated period.
	 * @param array<string,bool>                                $archived_months Archived-period lookup.
	 * @return array{key:string,label:string,archived:bool}
	 */
	private static function comparison_period_metadata( array $period, array $archived_months ): array {
		return array(
			'key'      => $period['key'],
			'label'    => $period['label'],
			'archived' => isset( $archived_months[ $period['key'] ] ),
		);
	}

	/**
	 * Read one bounded, group-scoped side of a schedule comparison.
	 *
	 * @param array{key:string,label:string,month:int,year:int} $period Validated schedule period.
	 * @param array                                             $groups Authorized active group IDs.
	 * @phpstan-param list<int> $groups
	 * @return list<array{participantId:string,name:string,date:?string,weekLabel:string,partTitle:string,role:string,waits:bool}>
	 * @throws \RuntimeException When the complete assignment set cannot be read.
	 */
	private static function comparison_period_assignments( array $period, array $groups ): array {
		global $wpdb;
		$weeks = self::period_week_rows( $period['month'], $period['year'], false );
		if ( array() === $weeks ) {
			return array();
		}

		$weeks_by_id = array();
		foreach ( $weeks as $week ) {
			$week_id = (string) ( $week['id'] ?? '' );
			if ( '' !== $week_id ) {
				$weeks_by_id[ $week_id ] = $week;
			}
		}
		if ( array() === $weeks_by_id ) {
			return array();
		}

		$dates_by_week = array();
		foreach ( $weeks_by_id as $week_id => $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates ) {
				$dates_by_week[ $week_id ] = $dates;
			}
		}
		$calendars = Support_Digests::operational_week_states( $dates_by_week );

		$week_ids = array_keys( $weeks_by_id );
		$week_in  = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$group_in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args     = array_merge(
			array(
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'participants' ),
			),
			$week_ids,
			$groups
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated values are generated placeholder lists; identifiers and values remain prepare arguments.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain both generated IN-list value sets.
			$wpdb->prepare(
				"SELECT a.participant_id,a.role,mp.meeting_week_id,mp.title,mp.part_number,p.first_name,p.last_name,mp.part_type,a.is_draft
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 INNER JOIN %i p ON p.id = a.participant_id
				 WHERE mp.meeting_week_id IN ($week_in) AND a.group_id IN ($group_in)
				   AND NOT (a.role = 'chairman' AND mp.part_type IN ('openingComments','concludingComments','chairmanTalk'))
				 ORDER BY BINARY a.id LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule comparison assignments could not be read safely.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The schedule comparison is too large to display safely.' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$week = $weeks_by_id[ (string) ( $row['meeting_week_id'] ?? '' ) ] ?? null;
			if ( ! is_array( $week ) ) {
				throw new \RuntimeException( 'A schedule comparison assignment references an unexpected meeting week.' );
			}
			$calendar       = $calendars[ (string) ( $row['meeting_week_id'] ?? '' ) ] ?? null;
			$effective_date = null;
			if ( is_array( $calendar ) ) {
				if ( true === $calendar['midweekCancelled'] ) {
					continue;
				}
				if ( true === ( $calendar['circuitVisit'] ?? false ) && 'cbs' === ( $row['part_type'] ?? null ) ) {
					continue;
				}
				$effective_date = $calendar['effectiveMeeting'];
			}
			$out[] = array(
				'participantId' => (string) ( $row['participant_id'] ?? '' ),
				'name'          => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'date'          => $effective_date,
				'weekLabel'     => (string) ( $week['week_date'] ?? '' ),
				'partTitle'     => self::assignment_title( (string) ( $row['role'] ?? '' ), (string) ( $row['title'] ?? '' ) ),
				'role'          => (string) ( $row['role'] ?? '' ),
				'waits'         => ! empty( $row['is_draft'] ),
				'_partNumber'   => (int) ( $row['part_number'] ?? 0 ),
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				$date_order = strcmp( $a['date'] ?? '9999-99-99', $b['date'] ?? '9999-99-99' );
				if ( 0 !== $date_order ) {
					return $date_order;
				}
				$part_order = (int) $a['_partNumber'] <=> (int) $b['_partNumber'];
				if ( 0 !== $part_order ) {
					return $part_order;
				}
				$role_order = strcmp( (string) $a['role'], (string) $b['role'] );
				return 0 !== $role_order
					? $role_order
					: strcmp( (string) $a['participantId'], (string) $b['participantId'] );
			}
		);
		foreach ( $out as &$assignment ) {
			unset( $assignment['_partNumber'] );
		}
		unset( $assignment );
		return $out;
	}

	/**
	 * Require the caller's complete schedule-management group scope.
	 *
	 * @return list<int> Authorized active group identifiers.
	 * @throws Domain_Error When no complete authorized scope is available.
	 */
	private static function require_schedule_groups(): array {
		$groups = Security::current_user_groups();
		if ( array() === $groups ) {
			throw new Domain_Error( 'No active group scope is assigned.', 403, 'group_forbidden' );
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_meeting_program' );
		}
		return $groups;
	}

	/**
	 * Lock the complete authorized group scope before collecting auto-fill people.
	 *
	 * Participant creates and group moves use the same group-first lock. Holding
	 * every active group in numeric order therefore freezes membership of the
	 * congregation-wide candidate pool until the month transaction completes.
	 *
	 * @return list<int> Sorted active group identifiers.
	 * @throws \RuntimeException When the authorized group set is unreasonably large.
	 */
	private static function lock_schedule_groups_for_auto_assign(): array {
		$groups = array_values( array_unique( array_map( 'absint', self::require_schedule_groups() ) ) );
		sort( $groups, SORT_NUMERIC );
		if ( count( $groups ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The active group list is too large to auto-assign safely.' );
		}
		foreach ( $groups as $group_id ) {
			Security::lock_active_group_for_write( $group_id, Capabilities::MANAGE_MEETING_PROGRAM );
		}
		return $groups;
	}

	/**
	 * Collect the complete bounded schedule-participant pool without locking it.
	 *
	 * Group rows are already locked by the caller. The returned IDs are passed to
	 * month_state(), which acquires all week, part, participant, and assignment
	 * locks once in canonical order before any nested weekly auto-fill begins.
	 * Inactive and zero-frequency people are deliberately included so a concurrent
	 * eligibility edit cannot introduce a participant outside the locked union.
	 *
	 * @param array $groups Locked authorized group identifiers.
	 * @phpstan-param list<int> $groups
	 * @return list<string> Sorted schedule-participant identifiers.
	 * @throws Domain_Error When the locked scope unexpectedly becomes empty.
	 * @throws \RuntimeException When the complete candidate pool cannot be read.
	 */
	private static function auto_assign_participant_ids( array $groups ): array {
		global $wpdb;
		if ( array() === $groups ) {
			throw new Domain_Error( 'No active group scope is assigned.', 403, 'group_forbidden' );
		}

		$group_in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args     = array_merge( array( Tables::name( 'participants' ) ), $groups );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id FROM %i WHERE group_id IN ($group_in) ORDER BY BINARY id LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule participants could not be read safely for auto-assignment.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The schedule-participant pool is too large to auto-assign safely.' );
		}

		$participant_ids = array_values(
			array_unique(
				array_map(
					static fn( array $row ): string => Input::id( $row['id'] ?? '', 'participantId' ),
					array_values( $rows )
				)
			)
		);
		sort( $participant_ids, SORT_STRING );
		return $participant_ids;
	}

	/**
	 * Save one week's current assignments and run a mutation atomically.
	 *
	 * A no-op mutation removes its temporary checkpoint so history contains only
	 * changes that actually displaced a saved state.
	 *
	 * @template T
	 *
	 * @param string                        $week_id Meeting-week identifier.
	 * @param string|callable(array):string $action  Checkpoint reason or
	 *                                      locked-state resolver.
	 * @param callable(): T                 $callback Mutation to run.
	 * @param array|callable():list<string> $extra_participant_ids Prospective
	 *                                      participant rows to lock before the
	 *                                      current assignment rows.
	 * @param array<string,mixed>|null      $receipt Receives the kept checkpoint
	 *                                      ID (null after a no-op) and the
	 *                                      week's resulting state token, which
	 *                                      together let a client undo exactly
	 *                                      this change.
	 * @phpstan-param string|callable(array<string,mixed>):string $action
	 * @phpstan-param list<string>|callable():list<string> $extra_participant_ids
	 * @return T Mutation result.
	 */
	private static function with_week_revision(
		string $week_id,
		string|callable $action,
		callable $callback,
		array|callable $extra_participant_ids = array(),
		?array &$receipt = null
	): mixed {
		$week_id = Input::id( $week_id, 'weekId' );
		return self::with_schedule_write_lock(
			static function () use ( $week_id, $action, $callback, $extra_participant_ids, &$receipt ): mixed {
				return self::with_event_stable_transaction(
					static function () use ( $week_id, $action, $callback, $extra_participant_ids, &$receipt ): mixed {
						$participant_ids            = is_callable( $extra_participant_ids )
							? $extra_participant_ids()
							: $extra_participant_ids;
						$normalized_participant_ids = array_values(
							array_unique(
								array_map(
									static fn( mixed $participant_id ): string => Input::id( (string) $participant_id, 'participantId' ),
									$participant_ids
								)
							)
						);
						if ( array() !== $normalized_participant_ids ) {
							$existing_participants = self::participant_rows_for_ids( $normalized_participant_ids, false, false, true );
							if ( count( $existing_participants ) < count( $normalized_participant_ids ) ) {
								throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
							}
						}
						$state = self::week_revision_state( $week_id, true, $normalized_participant_ids );
						self::assert_active_week_period( $state['weeks'][0] );
						$resolved_action = is_callable( $action ) ? $action( $state ) : $action;
						$resolved_action = Input::enum( $resolved_action, self::REVISION_ACTIONS, 'revision action' );
						$revision_id     = self::create_week_revision( $state, $resolved_action );
						$result          = $callback();
						$new_state       = self::week_revision_state( $week_id, true, $participant_ids );
						$changed         = ! hash_equals( (string) $state['stateToken'], (string) $new_state['stateToken'] );
						if ( $changed ) {
							self::prune_week_revisions( $week_id, array( $revision_id ) );
						} else {
							self::delete_revision( $revision_id );
						}
						$receipt = array(
							'weekId'     => $week_id,
							'revisionId' => $changed ? $revision_id : null,
							'stateToken' => (string) $new_state['stateToken'],
						);
						return $result;
					}
				);
			}
		);
	}

	/**
	 * Serialize every schedule mutation with access provisioning and congregation
	 * event state, then revalidate the caller only after the mutex is acquired.
	 *
	 * The provisioning lock is reentrant, so compound operations such as month
	 * auto-fill and set-slot may safely call the ordinary mutation services.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback Schedule mutation.
	 *
	 * @return T Callback result.
	 */
	private static function with_schedule_write_lock( callable $callback ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $callback ): mixed {
				Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
				self::require_schedule_groups();
				return \CLM\OverseerSuite\Support_Digest_Lock::with( $callback );
			}
		);
	}

	/**
	 * Keep congregation-event state stable for a compound schedule transaction.
	 *
	 * Callers acquire the access-provisioning mutex before entering this helper,
	 * preserving the global provisioning, event, and database lock order.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback Transaction body.
	 *
	 * @return T Callback result.
	 */
	private static function with_event_stable_transaction( callable $callback ): mixed {
		return \CLM\OverseerSuite\Support_Digest_Lock::with(
			static fn(): mixed => Db::transaction( $callback )
		);
	}

	/**
	 * Whether a schedule period is in the archive, where nothing in it can be changed.
	 *
	 * @param int $month Schedule month.
	 * @param int $year  Schedule year.
	 */
	private static function is_archived_schedule_period( int $month, int $year ): bool {
		return in_array( sprintf( '%04d-%02d', $year, $month ), Settings::ui_preferences()['scheduleArchivedMonths'] ?? array(), true );
	}

	/**
	 * Reject destructive changes to a month marked as archived.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @throws Domain_Error When the selected period is archived.
	 */
	private static function assert_active_schedule_period( int $month, int $year ): void {
		if ( self::is_archived_schedule_period( $month, $year ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message constant; Domain_Error is serialized as JSON, not rendered as HTML.
			throw new Domain_Error( self::ARCHIVED_MONTH_MESSAGE, 409, 'schedule_month_archived' );
		}
	}

	/**
	 * Reject writes to the Monday-start schedule period that owns a week.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @throws Domain_Error When the week is unresolved or its schedule period is archived.
	 */
	private static function assert_active_week_period( array $week ): void {
		$period = Schedule_Period::for_week( $week );
		if ( null === $period ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		self::assert_active_schedule_period( $period['month'], $period['year'] );
	}

	/**
	 * Load the exact weeks owned by one Monday-start schedule period.
	 *
	 * Canonical rows are stored under their configured midweek meeting year. A bounded
	 * three-year window also keeps legacy manual rows visible when their stored
	 * month/year used the schedule period instead; editing normalizes them.
	 *
	 * @param int  $month      Schedule month.
	 * @param int  $year       Schedule year.
	 * @param bool $for_update Whether to lock candidate week rows.
	 * @return list<array<string,mixed>> Raw meeting-week rows.
	 * @throws \RuntimeException When complete period ownership cannot be resolved.
	 */
	public static function period_week_rows( int $month, int $year, bool $for_update ): array {
		global $wpdb;
		$window = Schedule_Period::storage_year_window( $year );
		$query  = $for_update
			? 'SELECT * FROM %i
			   WHERE year BETWEEN %d AND %d
			   ORDER BY BINARY id LIMIT 2001 FOR UPDATE'
			: 'SELECT * FROM %i
			   WHERE year BETWEEN %d AND %d
			   ORDER BY BINARY id LIMIT 2001';
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from two fixed internal literals.
				$query,
				Tables::name( 'meeting_weeks' ),
				$window['min'],
				$window['max']
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Meeting weeks could not be read safely for the month operation.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The candidate meeting-week list is too large for a month operation.' );
		}

		$period_rows = array();
		foreach ( $rows as $row ) {
			$resolved = Schedule_Period::for_week( $row );
			if ( null === $resolved ) {
				throw new \RuntimeException( 'A meeting week could not be assigned to a schedule period safely.' );
			}
			if ( $resolved['month'] === $month && $resolved['year'] === $year ) {
				$period_rows[] = $row;
			}
		}
		if ( count( $period_rows ) > self::PERIOD_WEEK_LIMIT ) {
			throw new \RuntimeException( 'The meeting-week list is too large for a month operation.' );
		}
		return self::sort_week_rows( $period_rows );
	}

	/**
	 * Prevent meeting-week structure changes from altering the Monday-start
	 * support roster period that owns the week.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @throws Domain_Error When the week is unresolved or its support-roster period is archived.
	 */
	private static function assert_active_support_roster_period( array $week ): void {
		$period = Schedule_Period::for_week( $week );
		if ( null === $period ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$settings = Settings::ui_preferences();
		if ( in_array( $period['key'], $settings['supportArchivedMonths'] ?? array(), true ) ) {
			throw new Domain_Error( 'Restore this support roster month before changing its meeting weeks.', 409, 'support_month_archived' );
		}
	}

	/**
	 * Require the historical owners of every record affected by a week or part mutation.
	 *
	 * Group deactivation revokes its active scope but intentionally retains owned
	 * assignments. A manager of the remaining active groups must not be able to
	 * alter or delete that inaccessible live/history state through a structural
	 * week or part operation. Reads stay nonlocking to preserve the established
	 * participant-before-assignment lock order; the surrounding provisioning and
	 * support-digest mutexes prevent supported assignment/group writers from
	 * changing ownership while this check and mutation run.
	 *
	 * @param string      $week_id Meeting-week identifier.
	 * @param string|null $part_id Optional single meeting-part identifier.
	 * @throws Domain_Error When an affected owner is outside the caller's scope.
	 * @throws \RuntimeException When complete ownership cannot be read safely.
	 */
	private static function assert_affected_assignment_ownership_scope( string $week_id, ?string $part_id = null ): void {
		global $wpdb;
		$week_id = Input::id( $week_id, 'weekId' );
		$part_id = null === $part_id ? null : Input::id( $part_id, 'partId' );
		$limit   = self::MONTH_ROW_LIMIT + 1;

		if ( null === $part_id ) {
			$meeting_queries = array(
				$wpdb->prepare(
					'SELECT DISTINCT a.group_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id = %s ORDER BY a.group_id LIMIT %d',
					Tables::name( 'assignments' ),
					Tables::name( 'meeting_parts' ),
					$week_id,
					$limit
				),
				$wpdb->prepare(
					'SELECT DISTINCT d.group_id FROM %i d INNER JOIN %i p ON p.id = d.meeting_part_id WHERE p.meeting_week_id = %s ORDER BY d.group_id LIMIT %d',
					Tables::name( 'schedule_revision_assignments' ),
					Tables::name( 'meeting_parts' ),
					$week_id,
					$limit
				),
				$wpdb->prepare(
					'SELECT DISTINCT d.group_id FROM %i d INNER JOIN %i r ON r.id = d.revision_id WHERE r.meeting_week_id = %s ORDER BY d.group_id LIMIT %d',
					Tables::name( 'schedule_revision_assignments' ),
					Tables::name( 'schedule_revisions' ),
					$week_id,
					$limit
				),
			);
		} else {
			$meeting_queries = array(
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE meeting_part_id = %s ORDER BY group_id LIMIT %d',
					Tables::name( 'assignments' ),
					$part_id,
					$limit
				),
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE meeting_part_id = %s ORDER BY group_id LIMIT %d',
					Tables::name( 'schedule_revision_assignments' ),
					$part_id,
					$limit
				),
			);
		}
		self::require_owner_groups_from_queries(
			$meeting_queries,
			Capabilities::MANAGE_MEETING_PROGRAM,
			'Meeting assignment ownership could not be verified for this structural change.'
		);

		if ( null !== $part_id ) {
			return;
		}
		self::require_owner_groups_from_queries(
			array(
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE meeting_week_id = %s ORDER BY group_id LIMIT %d',
					Tables::name( 'support_assignments' ),
					$week_id,
					$limit
				),
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE meeting_week_id = %s ORDER BY group_id LIMIT %d',
					Tables::name( 'support_revision_assignments' ),
					$week_id,
					$limit
				),
			),
			Capabilities::MANAGE_SUPPORT_ROSTER,
			'Support assignment ownership could not be verified for this meeting-week change.'
		);
	}

	/**
	 * Require every positive group returned by bounded prepared owner queries.
	 *
	 * @param array  $queries    Prepared ownership queries.
	 * @param string $capability Required group capability.
	 * @param string $error      Internal read-failure message.
	 * @phpstan-param list<string> $queries
	 * @throws \RuntimeException When stored ownership or a query is invalid.
	 */
	private static function require_owner_groups_from_queries( array $queries, string $capability, string $error ): void {
		global $wpdb;
		$owners = array();
		foreach ( $queries as $query ) {
			Db::clear_error();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller supplies a query returned directly by wpdb::prepare().
			$values = $wpdb->get_col( $query );
			if ( Db::has_error() || ! is_array( $values ) || count( $values ) > self::MONTH_ROW_LIMIT ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
				throw new \RuntimeException( $error );
			}
			foreach ( $values as $value ) {
				$group_id = filter_var( $value, FILTER_VALIDATE_INT );
				if ( ! is_int( $group_id ) || $group_id <= 0 ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception messages are fixed caller-owned strings, never rendered as HTML.
					throw new \RuntimeException( $error );
				}
				$owners[ $group_id ] = true;
			}
		}
		$group_ids = array_map( 'intval', array_keys( $owners ) );
		sort( $group_ids, SORT_NUMERIC );
		foreach ( $group_ids as $group_id ) {
			Security::require_group( $group_id, $capability );
		}
	}

	/**
	 * Require every historical owner before deleting one saved schedule revision.
	 *
	 * @param string $revision_id Revision identifier.
	 */
	private static function assert_revision_assignment_ownership_scope( string $revision_id ): void {
		global $wpdb;
		self::require_owner_groups_from_queries(
			array(
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE revision_id = %s ORDER BY group_id LIMIT %d',
					Tables::name( 'schedule_revision_assignments' ),
					Input::id( $revision_id, 'revisionId' ),
					self::MONTH_ROW_LIMIT + 1
				),
			),
			Capabilities::MANAGE_MEETING_PROGRAM,
			'Schedule revision ownership could not be verified before deletion.'
		);
	}

	/**
	 * Fail closed when a complete schedule state contains an assignment whose
	 * historical owner is outside the caller's active authorized group scope.
	 *
	 * Month and week checkpoints are whole-period operations. Silently omitting
	 * or deleting an inaccessible assignment would let a remaining-group manager
	 * mutate records still owned by a deactivated or otherwise unavailable group.
	 *
	 * @param list<array<string,mixed>> $assignments Live assignment rows.
	 * @throws Domain_Error When any assignment owner is outside the active scope.
	 */
	private static function assert_assignment_ownership_scope( array $assignments ): void {
		$authorized_group_set = array_fill_keys( array_map( 'intval', self::require_schedule_groups() ), true );
		foreach ( $assignments as $assignment ) {
			if ( ! isset( $authorized_group_set[ self::stored_assignment_group_id( $assignment ) ] ) ) {
				throw new Domain_Error(
					'The meeting schedule contains an assignment outside the active authorized group scope.',
					403,
					'group_forbidden'
				);
			}
		}
	}

	/**
	 * Read a complete, bounded month state, optionally with write locks.
	 *
	 * Lock order is weeks, parts, participants, then assignments. Every month
	 * mutation uses the same stable identifier ordering.
	 *
	 * @param int   $month                 Calendar month.
	 * @param int   $year                  Calendar year.
	 * @param bool  $for_update            Whether to lock all returned domain rows.
	 * @param array $extra_participant_ids Additional participant rows that must be
	 *                                     locked before assignment or revision rows.
	 *
	 * @phpstan-param list<string> $extra_participant_ids
	 *
	 * @return array{
	 *   month:int,
	 *   year:int,
	 *   weeks:list<array<string,mixed>>,
	 *   parts:list<array<string,mixed>>,
	 *   assignments:list<array<string,mixed>>,
	 *   participants:array<string,array<string,mixed>>,
	 *   structureHash:string,
	 *   stateToken:string
	 * }
	 * @throws \RuntimeException When the complete bounded state cannot be read.
	 */
	private static function month_state( int $month, int $year, bool $for_update, array $extra_participant_ids = array() ): array {
		global $wpdb;
		$parts_table       = Tables::name( 'meeting_parts' );
		$assignments_table = Tables::name( 'assignments' );

		$weeks    = self::period_week_rows( $month, $year, $for_update );
		$week_ids = array_map( static fn( array $row ): string => (string) $row['id'], $weeks );
		$parts    = array();
		if ( array() !== $week_ids ) {
			$week_in     = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
			$parts_args  = array_merge( array( $parts_table ), $week_ids );
			$parts_query = $for_update
				? "SELECT * FROM %i WHERE meeting_week_id IN ($week_in) ORDER BY BINARY id LIMIT 3001 FOR UPDATE"
				: "SELECT * FROM %i WHERE meeting_week_id IN ($week_in) ORDER BY BINARY id LIMIT 3001";
			Db::clear_error();
			$parts = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Generated placeholders retain their variadic values in a fixed query.
				$wpdb->prepare( $parts_query, ...$parts_args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $parts ) ) {
				throw new \RuntimeException( 'Meeting parts could not be read safely for the month operation.' );
			}
			if ( count( $parts ) > self::MONTH_ROW_LIMIT ) {
				throw new \RuntimeException( 'The meeting-part list is too large for a month operation.' );
			}
		}
		$parts    = array_values( $parts );
		$part_ids = array_map( static fn( array $row ): string => (string) $row['id'], $parts );

		$read_assignments = static function ( bool $lock ) use ( $wpdb, $assignments_table, $part_ids ): array {
			if ( array() === $part_ids ) {
				return array();
			}
			$part_in = implode( ',', array_fill( 0, count( $part_ids ), '%s' ) );
			$args    = array_merge( array( $assignments_table ), $part_ids );
			$query   = $lock
				? "SELECT * FROM %i WHERE meeting_part_id IN ($part_in) ORDER BY BINARY id LIMIT 3001 FOR UPDATE"
				: "SELECT * FROM %i WHERE meeting_part_id IN ($part_in) ORDER BY BINARY id LIMIT 3001";
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Generated placeholders retain their variadic values in a fixed query.
				$wpdb->prepare( $query, ...$args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Meeting assignments could not be read safely for the month operation.' );
			}
			if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
				throw new \RuntimeException( 'The assignment list is too large for a month operation.' );
			}
			return array_values( $rows );
		};

		$assignments = $read_assignments( false );
		self::assert_assignment_ownership_scope( $assignments );
		$participant_ids = array_map(
			static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
			$assignments
		);
		foreach ( $extra_participant_ids as $participant_id ) {
			$participant_ids[] = Input::id( $participant_id, 'participantId' );
		}
		$participants = self::participant_rows_for_ids( $participant_ids, $for_update );
		if ( $for_update ) {
			// Participant-first ordering matches participant administration and
			// week auto-fill. Re-read and lock the assignment set only after the
			// complete sorted participant union is locked.
			$assignments = $read_assignments( true );
			self::assert_assignment_ownership_scope( $assignments );
			foreach ( $assignments as $assignment ) {
				if ( ! isset( $participants[ (string) $assignment['participant_id'] ] ) ) {
					throw new \RuntimeException( 'The month assignments changed while their participants were being locked.' );
				}
			}
		}
		$hashes = self::month_state_hashes( $weeks, $parts, $assignments );
		return array(
			'month'         => $month,
			'year'          => $year,
			'weeks'         => $weeks,
			'parts'         => $parts,
			'assignments'   => $assignments,
			'participants'  => $participants,
			'structureHash' => $hashes['structureHash'],
			'stateToken'    => $hashes['stateToken'],
		);
	}

	/**
	 * Read a complete, bounded state for one meeting week.
	 *
	 * The returned shape deliberately matches month_state() so the same integrity,
	 * eligibility, adjacent-week, and restoration checks protect both scopes.
	 *
	 * @param string $week_id              Meeting-week identifier.
	 * @param bool   $for_update            Whether to lock returned domain rows.
	 * @param array  $extra_participant_ids Additional participant rows required by
	 *                                      a restore target.
	 *
	 * @phpstan-param list<string> $extra_participant_ids
	 *
	 * @return array{
	 *   month:int,
	 *   year:int,
	 *   weekId:string,
	 *   weeks:list<array<string,mixed>>,
	 *   parts:list<array<string,mixed>>,
	 *   assignments:list<array<string,mixed>>,
	 *   participants:array<string,array<string,mixed>>,
	 *   structureHash:string,
	 *   stateToken:string
	 * }
	 * @throws Domain_Error When the requested week cannot be resolved.
	 * @throws \RuntimeException When complete bounded week state cannot be read.
	 */
	private static function week_revision_state( string $week_id, bool $for_update, array $extra_participant_ids = array() ): array {
		global $wpdb;
		$week_id           = Input::id( $week_id, 'weekId' );
		$parts_table       = Tables::name( 'meeting_parts' );
		$assignments_table = Tables::name( 'assignments' );
		$week              = self::week_row( $week_id, $for_update );
		$period            = Schedule_Period::for_week( $week );
		if ( null === $period ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}

		$parts_query = $for_update
			? 'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY BINARY id LIMIT 3001 FOR UPDATE'
			: 'SELECT * FROM %i WHERE meeting_week_id = %s ORDER BY BINARY id LIMIT 3001';
		Db::clear_error();
		$parts = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from two fixed internal literals.
			$wpdb->prepare( $parts_query, $parts_table, $week_id ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $parts ) ) {
			throw new \RuntimeException( 'Meeting parts could not be read safely for the week operation.' );
		}
		if ( count( $parts ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The meeting-part list is too large for a week operation.' );
		}
		$parts    = array_values( $parts );
		$part_ids = array_map( static fn( array $row ): string => (string) $row['id'], $parts );

		$read_assignments = static function ( bool $lock ) use ( $wpdb, $assignments_table, $part_ids ): array {
			if ( array() === $part_ids ) {
				return array();
			}
			$part_in = implode( ',', array_fill( 0, count( $part_ids ), '%s' ) );
			$args    = array_merge( array( $assignments_table ), $part_ids );
			$query   = $lock
				? "SELECT * FROM %i WHERE meeting_part_id IN ($part_in) ORDER BY BINARY id LIMIT 3001 FOR UPDATE"
				: "SELECT * FROM %i WHERE meeting_part_id IN ($part_in) ORDER BY BINARY id LIMIT 3001";
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Generated placeholders retain their variadic values in a fixed query.
				$wpdb->prepare( $query, ...$args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Meeting assignments could not be read safely for the week operation.' );
			}
			if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
				throw new \RuntimeException( 'The assignment list is too large for a week operation.' );
			}
			return array_values( $rows );
		};

		$assignments = $read_assignments( false );
		self::assert_assignment_ownership_scope( $assignments );
		$participant_ids = array_map(
			static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
			$assignments
		);
		foreach ( $extra_participant_ids as $participant_id ) {
			$participant_ids[] = Input::id( $participant_id, 'participantId' );
		}
		$participants = self::participant_rows_for_ids( $participant_ids, $for_update );
		if ( $for_update ) {
			$assignments = $read_assignments( true );
			self::assert_assignment_ownership_scope( $assignments );
			foreach ( $assignments as $assignment ) {
				if ( ! isset( $participants[ (string) $assignment['participant_id'] ] ) ) {
					throw new \RuntimeException( 'The week assignments changed while their participants were being locked.' );
				}
			}
		}
		$hashes = self::month_state_hashes( array( $week ), $parts, $assignments );
		return array(
			'month'         => $period['month'],
			'year'          => $period['year'],
			'weekId'        => $week_id,
			'weeks'         => array( $week ),
			'parts'         => $parts,
			'assignments'   => $assignments,
			'participants'  => $participants,
			'structureHash' => $hashes['structureHash'],
			'stateToken'    => $hashes['stateToken'],
		);
	}

	/**
	 * Project one already-locked week from a complete month state.
	 *
	 * @param array<string,mixed> $state   Locked month state.
	 * @param string              $week_id Meeting-week identifier.
	 * @return array<string,mixed> Week state compatible with create_week_revision().
	 * @throws \RuntimeException When the requested week is absent or unresolved.
	 */
	private static function week_state_from_month_state( array $state, string $week_id ): array {
		$week_id = Input::id( $week_id, 'weekId' );
		$weeks   = array_values(
			array_filter(
				$state['weeks'],
				static fn( array $week ): bool => (string) ( $week['id'] ?? '' ) === $week_id
			)
		);
		if ( 1 !== count( $weeks ) ) {
			throw new \RuntimeException( 'The locked month state does not contain exactly one requested week.' );
		}
		$parts           = array_values(
			array_filter(
				$state['parts'],
				static fn( array $part ): bool => (string) ( $part['meeting_week_id'] ?? '' ) === $week_id
			)
		);
		$part_ids        = array_fill_keys(
			array_map( static fn( array $part ): string => (string) $part['id'], $parts ),
			true
		);
		$assignments     = array_values(
			array_filter(
				$state['assignments'],
				static fn( array $assignment ): bool => isset( $part_ids[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] )
			)
		);
		$participant_ids = array_fill_keys(
			array_map( static fn( array $assignment ): string => (string) $assignment['participant_id'], $assignments ),
			true
		);
		$participants    = array_filter(
			$state['participants'],
			static fn( string $participant_id ): bool => isset( $participant_ids[ $participant_id ] ),
			ARRAY_FILTER_USE_KEY
		);
		$period          = Schedule_Period::for_week( $weeks[0] );
		if ( null === $period ) {
			throw new \RuntimeException( 'The locked meeting week has no safe schedule period.' );
		}
		$hashes = self::month_state_hashes( $weeks, $parts, $assignments );
		return array(
			'month'         => $period['month'],
			'year'          => $period['year'],
			'weekId'        => $week_id,
			'weeks'         => $weeks,
			'parts'         => $parts,
			'assignments'   => $assignments,
			'participants'  => $participants,
			'structureHash' => $hashes['structureHash'],
			'stateToken'    => $hashes['stateToken'],
		);
	}

	/**
	 * Load and optionally lock participant rows in stable order.
	 *
	 * Existing month assignments are historical congregation-wide references.
	 * Their participants may belong to a group that has since been deactivated,
	 * so this loader deliberately does not apply current active-group scope or
	 * decrypt private rule fields. Restore targets are authorized and converted
	 * to rule rows separately immediately before they can be written.
	 *
	 * @param array $participant_ids   Participant identifiers.
	 * @param bool  $for_update        Whether to lock participant rows.
	 * @param bool  $include_rule_data Whether to load fields used by eligibility rules.
	 * @param bool  $allow_missing     Whether to omit missing participant rows instead of throwing.
	 *
	 * @phpstan-param list<string> $participant_ids
	 * @return array<string,array<string,mixed>> Raw rows keyed by participant ID.
	 * @throws \RuntimeException When the complete participant set cannot be read.
	 */
	private static function participant_rows_for_ids( array $participant_ids, bool $for_update, bool $include_rule_data = false, bool $allow_missing = false ): array {
		global $wpdb;
		$participant_ids = array_values( array_unique( $participant_ids ) );
		sort( $participant_ids, SORT_STRING );
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The participant list is too large for a month operation.' );
		}

		$in      = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$columns = $include_rule_data ? '*' : 'id,group_id';
		if ( $for_update ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Columns are selected from fixed internal literals and $in is a generated list of %s placeholders.
			$query = "SELECT $columns FROM %i WHERE id IN ($in) ORDER BY BINARY id FOR UPDATE";
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Columns are selected from fixed internal literals and $in is a generated list of %s placeholders.
			$query = "SELECT $columns FROM %i WHERE id IN ($in) ORDER BY BINARY id";
		}
		$args = array_merge( array( Tables::name( 'participants' ) ), $participant_ids );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared -- Variadic arguments contain a fixed query and generated IN-list values.
			$wpdb->prepare( $query, ...$args ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule participants could not be read safely for the month operation.' );
		}
		if ( ! $allow_missing && count( $rows ) !== count( $participant_ids ) ) {
			throw new \RuntimeException( 'A schedule assignment references a missing participant.' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Produce logical structure and assignment-state hashes.
	 *
	 * Assignment row IDs are excluded because restoring a revision creates fresh
	 * opaque row IDs. Creation authorship and timestamps remain authenticated so
	 * every metadata field restored from a checkpoint is covered by its digest.
	 *
	 * @param array<int,array<string,mixed>> $weeks       Meeting-week rows.
	 * @param array<int,array<string,mixed>> $parts       Meeting-part rows.
	 * @param array<int,array<string,mixed>> $assignments                Assignment rows.
	 * @param bool                           $include_conflict_overrides Include format-2 override metadata in the assignment token.
	 * @param bool                           $include_group_ownership    Include format-3 historical ownership.
	 * @param bool                           $include_classroom          Include format-4 classroom identity.
	 *
	 * @return array{structureHash:string,stateToken:string}
	 */
	private static function month_state_hashes( array $weeks, array $parts, array $assignments, bool $include_conflict_overrides = true, bool $include_group_ownership = true, bool $include_classroom = true ): array {
		usort( $weeks, static fn( array $a, array $b ): int => strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) ) );
		usort( $parts, static fn( array $a, array $b ): int => strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) ) );

		$structure      = array(
			'weeks' => array_map(
				static fn( array $row ): array => array(
					'id'            => (string) ( $row['id'] ?? '' ),
					'week_date'     => (string) ( $row['week_date'] ?? '' ),
					'bible_reading' => (string) ( $row['bible_reading'] ?? '' ),
					'month'         => (int) ( $row['month'] ?? 0 ),
					'year'          => (int) ( $row['year'] ?? 0 ),
				),
				$weeks
			),
			'parts' => array_map(
				static fn( array $row ): array => array(
					'id'                  => (string) ( $row['id'] ?? '' ),
					'meeting_week_id'     => (string) ( $row['meeting_week_id'] ?? '' ),
					'section'             => (string) ( $row['section'] ?? '' ),
					'part_number'         => (int) ( $row['part_number'] ?? 0 ),
					'title'               => (string) ( $row['title'] ?? '' ),
					'duration'            => null === ( $row['duration'] ?? null ) ? null : (int) $row['duration'],
					'part_type'           => (string) ( $row['part_type'] ?? '' ),
					'requires_assistant'  => (int) ( $row['requires_assistant'] ?? 0 ),
					'min_rating'          => (int) ( $row['min_rating'] ?? 0 ),
					'song_number'         => null === ( $row['song_number'] ?? null ) ? null : (int) $row['song_number'],
					'delegated'           => (int) ( $row['delegated'] ?? 0 ),
					'start_time_override' => null === ( $row['start_time_override'] ?? null ) ? null : (string) $row['start_time_override'],
					'is_placeholder'      => (int) ( $row['is_placeholder'] ?? 0 ),
				),
				$parts
			),
		);
		$structure_hash = self::canonical_hash( $structure );
		return array(
			'structureHash' => $structure_hash,
			'stateToken'    => self::assignment_state_token( $structure_hash, $assignments, $include_conflict_overrides, $include_group_ownership, $include_classroom ),
		);
	}

	/**
	 * Hash one assignment set against an already authenticated month structure.
	 *
	 * @param string                         $structure_hash             Month structure digest.
	 * @param array<int,array<string,mixed>> $assignments                Live-shaped assignment rows.
	 * @param bool                           $include_conflict_overrides Include format-2 override metadata.
	 * @param bool                           $include_group_ownership    Include format-3 historical ownership.
	 * @param bool                           $include_classroom          Include format-4 classroom identity.
	 */
	private static function assignment_state_token( string $structure_hash, array $assignments, bool $include_conflict_overrides = true, bool $include_group_ownership = true, bool $include_classroom = true ): string {
		usort(
			$assignments,
			static function ( array $a, array $b ) use ( $include_classroom ): int {
				$left  = implode(
					"\0",
					$include_classroom
						? array( $a['meeting_part_id'] ?? '', $a['classroom'] ?? 'main', $a['role'] ?? '', $a['participant_id'] ?? '' )
						: array( $a['meeting_part_id'] ?? '', $a['role'] ?? '', $a['participant_id'] ?? '' )
				);
				$right = implode(
					"\0",
					$include_classroom
						? array( $b['meeting_part_id'] ?? '', $b['classroom'] ?? 'main', $b['role'] ?? '', $b['participant_id'] ?? '' )
						: array( $b['meeting_part_id'] ?? '', $b['role'] ?? '', $b['participant_id'] ?? '' )
				);
				return strcmp( $left, $right );
			}
		);
		$slots = array_map(
			static function ( array $row ) use ( $include_conflict_overrides, $include_group_ownership, $include_classroom ): array {
				$slot = array(
					'meeting_part_id' => (string) ( $row['meeting_part_id'] ?? '' ),
					'participant_id'  => (string) ( $row['participant_id'] ?? '' ),
					'role'            => (string) ( $row['role'] ?? '' ),
					'created_by'      => null === ( $row['created_by'] ?? null ) ? null : (int) $row['created_by'],
					'created_at'      => (string) ( $row['created_at'] ?? '' ),
					'updated_at'      => null === ( $row['updated_at'] ?? null ) ? null : (string) $row['updated_at'],
				);
				if ( $include_conflict_overrides ) {
					$slot['same_week_conflict_override'] = (int) ( $row['same_week_conflict_override'] ?? 0 );
				}
				if ( $include_group_ownership ) {
					$slot['group_id'] = self::stored_assignment_group_id( $row );
				}
				if ( $include_classroom ) {
					$slot['classroom'] = (string) ( $row['classroom'] ?? 'main' );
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
	 * Whether live assignment state contains any explicit same-week override.
	 *
	 * @param array<int,array<string,mixed>> $assignments Assignment rows.
	 */
	private static function assignments_have_conflict_overrides( array $assignments ): bool {
		foreach ( $assignments as $assignment ) {
			if ( ! empty( $assignment['same_week_conflict_override'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether live assignment state contains any non-main auxiliary classroom row.
	 *
	 * @param array<int,array<string,mixed>> $assignments Assignment rows.
	 */
	private static function assignments_have_auxiliary_classrooms( array $assignments ): bool {
		foreach ( $assignments as $assignment ) {
			if ( 'main' !== (string) ( $assignment['classroom'] ?? 'main' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hash a canonical scalar/list structure.
	 *
	 * @param array<string,mixed> $value Canonical value.
	 * @throws \RuntimeException When the canonical value cannot be encoded.
	 */
	private static function canonical_hash( array $value ): string {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new \RuntimeException( 'Schedule state could not be encoded safely.' );
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Fail when another request changed the month after the client loaded it.
	 *
	 * @param array<string,mixed> $state          Current locked month state.
	 * @param string              $expected_token Client-observed state token.
	 * @throws Domain_Error When the client state is stale.
	 */
	private static function assert_expected_month_state( array $state, string $expected_token ): void {
		if ( ! hash_equals( (string) $state['stateToken'], $expected_token ) ) {
			throw new Domain_Error( 'The month changed in another window. Reload it before trying again.', 409, 'stale_schedule_month' );
		}
	}

	/**
	 * Fail when another request changed one week after the client loaded it.
	 *
	 * @param array<string,mixed> $state          Current locked week state.
	 * @param string              $expected_token Client-observed state token.
	 * @throws Domain_Error When the client state is stale.
	 */
	private static function assert_expected_week_state( array $state, string $expected_token ): void {
		if ( ! hash_equals( (string) $state['stateToken'], $expected_token ) ) {
			throw new Domain_Error( 'This week changed in another window. Reload it before trying again.', 409, 'stale_schedule_week' );
		}
	}

	/**
	 * Persist one server-owned month snapshot.
	 *
	 * @param array<string,mixed> $state                     Locked month state.
	 * @param string              $action                    Checkpoint reason.
	 * @param string|null         $restored_from_revision_id Revision being restored.
	 * @throws \RuntimeException When the complete checkpoint cannot be saved.
	 */
	private static function create_month_revision( array $state, string $action, ?string $restored_from_revision_id = null ): string {
		global $wpdb;
		$action      = Input::enum( $action, self::REVISION_ACTIONS, 'revision action' );
		$revision_id = Input::uuid();
		$user_id     = get_current_user_id();
		$now         = Input::now();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'schedule_revisions' ),
				array(
					'id'                        => $revision_id,
					'meeting_week_id'           => null,
					'month'                     => (int) $state['month'],
					'year'                      => (int) $state['year'],
					'action'                    => $action,
					'format_version'            => self::REVISION_FORMAT_VERSION,
					'assignment_count'          => count( $state['assignments'] ),
					'structure_hash'            => (string) $state['structureHash'],
					'state_token'               => (string) $state['stateToken'],
					'restored_from_revision_id' => $restored_from_revision_id,
					'created_by'                => $user_id > 0 ? $user_id : null,
					'created_at'                => $now,
				)
			),
			'The schedule revision could not be saved.'
		);

		foreach ( $state['assignments'] as $assignment ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'schedule_revision_assignments' ),
					array(
						'id'                          => Input::uuid(),
						'revision_id'                 => $revision_id,
						'assignment_id'               => (string) $assignment['id'],
						'meeting_part_id'             => (string) $assignment['meeting_part_id'],
						'participant_id'              => (string) $assignment['participant_id'],
						'group_id'                    => self::stored_assignment_group_id( $assignment ),
						'classroom'                   => self::normalize_classroom( $assignment['classroom'] ?? 'main' ),
						'role'                        => (string) $assignment['role'],
						'same_week_conflict_override' => (int) ( $assignment['same_week_conflict_override'] ?? 0 ),
						'is_draft'                    => empty( $assignment['is_draft'] ) ? 0 : 1,
						'assignment_created_by'       => $assignment['created_by'] ?? null,
						'assignment_created_at'       => (string) $assignment['created_at'],
						'assignment_updated_at'       => $assignment['updated_at'] ?? null,
					)
				),
				'The schedule revision details could not be saved.'
			);
		}
		return $revision_id;
	}

	/**
	 * Persist one server-owned assignment snapshot for a single week.
	 *
	 * @param array<string,mixed> $state                     Locked week state.
	 * @param string              $action                    Checkpoint reason.
	 * @param string|null         $restored_from_revision_id Revision being restored.
	 */
	private static function create_week_revision( array $state, string $action, ?string $restored_from_revision_id = null ): string {
		global $wpdb;
		$action      = Input::enum( $action, self::REVISION_ACTIONS, 'revision action' );
		$week_id     = Input::id( $state['weekId'] ?? '', 'weekId' );
		$revision_id = Input::uuid();
		$user_id     = get_current_user_id();
		$now         = Input::now();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'schedule_revisions' ),
				array(
					'id'                        => $revision_id,
					'meeting_week_id'           => $week_id,
					'month'                     => (int) $state['month'],
					'year'                      => (int) $state['year'],
					'action'                    => $action,
					'format_version'            => self::REVISION_FORMAT_VERSION,
					'assignment_count'          => count( $state['assignments'] ),
					'structure_hash'            => (string) $state['structureHash'],
					'state_token'               => (string) $state['stateToken'],
					'restored_from_revision_id' => $restored_from_revision_id,
					'created_by'                => $user_id > 0 ? $user_id : null,
					'created_at'                => $now,
				)
			),
			'The week assignment version could not be saved.'
		);

		foreach ( $state['assignments'] as $assignment ) {
			Db::assert_write(
				$wpdb->insert(
					Tables::name( 'schedule_revision_assignments' ),
					array(
						'id'                          => Input::uuid(),
						'revision_id'                 => $revision_id,
						'assignment_id'               => (string) $assignment['id'],
						'meeting_part_id'             => (string) $assignment['meeting_part_id'],
						'participant_id'              => (string) $assignment['participant_id'],
						'group_id'                    => self::stored_assignment_group_id( $assignment ),
						'classroom'                   => self::normalize_classroom( $assignment['classroom'] ?? 'main' ),
						'role'                        => (string) $assignment['role'],
						'same_week_conflict_override' => (int) ( $assignment['same_week_conflict_override'] ?? 0 ),
						'is_draft'                    => empty( $assignment['is_draft'] ) ? 0 : 1,
						'assignment_created_by'       => $assignment['created_by'] ?? null,
						'assignment_created_at'       => (string) $assignment['created_at'],
						'assignment_updated_at'       => $assignment['updated_at'] ?? null,
					)
				),
				'The week assignment version details could not be saved.'
			);
		}
		return $revision_id;
	}

	/**
	 * Load one revision header, optionally locked.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock the row.
	 *
	 * @return array<string,mixed> Revision header.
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
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from two fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'schedule_revisions' ), $revision_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The selected schedule revision could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Schedule revision not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Whether a saved revision authenticates explicit same-week override flags.
	 *
	 * Revisions created before format 2 retain their original state-token
	 * algorithm and cannot acquire an override merely because the schema gained
	 * a defaulted column during upgrade.
	 *
	 * @param array<string,mixed> $revision Saved revision header.
	 * @throws \RuntimeException When the stored revision format is unsupported.
	 */
	private static function revision_uses_conflict_overrides( array $revision ): bool {
		$format = $revision['format_version'] ?? 1;
		if ( ! is_int( $format ) && ! ( is_string( $format ) && ctype_digit( $format ) ) ) {
			throw new \RuntimeException( 'The selected schedule revision format is invalid.' );
		}
		$format = (int) $format;
		if ( $format < 1 || $format > self::REVISION_FORMAT_VERSION ) {
			throw new \RuntimeException( 'The selected schedule revision format is unsupported.' );
		}
		return $format >= 2;
	}

	/**
	 * Whether a saved revision authenticates its historical group ownership.
	 *
	 * @param array<string,mixed> $revision Saved revision header.
	 * @throws \RuntimeException When the stored revision format is unsupported.
	 */
	private static function revision_uses_group_ownership( array $revision ): bool {
		$format = $revision['format_version'] ?? 1;
		if ( ! is_int( $format ) && ! ( is_string( $format ) && ctype_digit( $format ) ) ) {
			throw new \RuntimeException( 'The selected schedule revision format is invalid.' );
		}
		$format = (int) $format;
		if ( $format < 1 || $format > self::REVISION_FORMAT_VERSION ) {
			throw new \RuntimeException( 'The selected schedule revision format is unsupported.' );
		}
		return $format >= 3;
	}

	/**
	 * Whether a saved revision authenticates classroom identity.
	 *
	 * @param array<string,mixed> $revision Saved revision header.
	 * @throws \RuntimeException When the stored revision format is unsupported.
	 */
	private static function revision_uses_classroom( array $revision ): bool {
		$format = $revision['format_version'] ?? 1;
		if ( ! is_int( $format ) && ! ( is_string( $format ) && ctype_digit( $format ) ) ) {
			throw new \RuntimeException( 'The selected schedule revision format is invalid.' );
		}
		$format = (int) $format;
		if ( $format < 1 || $format > self::REVISION_FORMAT_VERSION ) {
			throw new \RuntimeException( 'The selected schedule revision format is unsupported.' );
		}
		return $format >= 4;
	}

	/**
	 * Load a bounded revision snapshot, optionally locked.
	 *
	 * @param string $revision_id Revision identifier.
	 * @param bool   $for_update  Whether to lock returned rows.
	 *
	 * @return list<array<string,mixed>> Revision assignment rows.
	 * @throws \RuntimeException When the complete bounded snapshot cannot be read.
	 */
	private static function revision_assignment_rows( string $revision_id, bool $for_update ): array {
		global $wpdb;
		$query = $for_update
			? 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001 FOR UPDATE'
			: 'SELECT * FROM %i WHERE revision_id = %s ORDER BY BINARY id LIMIT 3001';
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query selected from two fixed internal literals.
			$wpdb->prepare( $query, Tables::name( 'schedule_revision_assignments' ), $revision_id ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The selected schedule revision details could not be read safely.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'The selected schedule revision is too large to restore safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Verify that a revision header still authenticates its complete detail set.
	 *
	 * @param array<string,mixed>       $revision   Locked revision header.
	 * @param list<array<string,mixed>> $assignments Locked revision assignment rows.
	 * @param array<string,mixed>       $state      Current locked month structure.
	 * @throws \RuntimeException When the saved revision is incomplete or inconsistent.
	 */
	private static function assert_revision_integrity( array $revision, array $assignments, array $state ): void {
		if ( count( $assignments ) !== (int) $revision['assignment_count'] ) {
			throw new \RuntimeException( 'The selected schedule revision is incomplete.' );
		}
		$saved_assignments = array_map(
			static fn( array $row ): array => array(
				'meeting_part_id'             => $row['meeting_part_id'] ?? '',
				'participant_id'              => $row['participant_id'] ?? '',
				'group_id'                    => $row['group_id'] ?? null,
				'classroom'                   => (string) ( $row['classroom'] ?? 'main' ),
				'role'                        => $row['role'] ?? '',
				'same_week_conflict_override' => (int) ( $row['same_week_conflict_override'] ?? 0 ),
				'created_by'                  => $row['assignment_created_by'] ?? null,
				'created_at'                  => $row['assignment_created_at'] ?? '',
				'updated_at'                  => $row['assignment_updated_at'] ?? null,
			),
			$assignments
		);
		$hashes            = self::month_state_hashes(
			$state['weeks'],
			$state['parts'],
			$saved_assignments,
			self::revision_uses_conflict_overrides( $revision ),
			self::revision_uses_group_ownership( $revision ),
			self::revision_uses_classroom( $revision )
		);
		if (
			! hash_equals( (string) $revision['structure_hash'], $hashes['structureHash'] )
			|| ! hash_equals( (string) $revision['state_token'], $hashes['stateToken'] )
		) {
			throw new \RuntimeException( 'The selected schedule revision failed its integrity check.' );
		}
	}

	/**
	 * Preserve dormant Bible Study rows while restoring the active circuit program.
	 *
	 * A circuit visit hides, but deliberately does not delete, stored CBS
	 * assignments. A revision may authenticate those rows, yet restoring must not
	 * recreate, replace, or remove them while the event is active. They can be
	 * ignored only when the saved target matches the current dormant state exactly.
	 *
	 * @param list<array<string,mixed>> $assignments            Saved revision rows.
	 * @param array<string,mixed>       $state                  Current locked schedule state.
	 * @param bool                      $uses_conflict_overrides Whether the revision authenticates override flags.
	 * @param bool                      $uses_group_ownership    Whether the revision authenticates owner groups.
	 * @param bool                      $uses_classroom          Whether the revision authenticates classroom identity.
	 * @return array{assignments:list<array<string,mixed>>,dormantPartIds:array<string,bool>}
	 * @throws Domain_Error When the saved dormant rows differ from current storage.
	 */
	private static function circuit_visit_revision_restore_projection( array $assignments, array $state, bool $uses_conflict_overrides, bool $uses_group_ownership, bool $uses_classroom = true ): array {
		$circuit_week_ids = self::circuit_visit_week_ids( $state['weeks'] );
		$dormant_part_ids = array();
		foreach ( $state['parts'] as $part ) {
			if (
				'cbs' === ( $part['part_type'] ?? null )
				&& isset( $circuit_week_ids[ (string) ( $part['meeting_week_id'] ?? '' ) ] )
			) {
				$dormant_part_ids[ (string) $part['id'] ] = true;
			}
		}
		if ( array() === $dormant_part_ids ) {
			return array(
				'assignments'    => $assignments,
				'dormantPartIds' => array(),
			);
		}

		$saved_dormant = array();
		$active_saved  = array();
		foreach ( $assignments as $assignment ) {
			$projected = self::revision_assignment_as_live_row( $assignment );
			if ( isset( $dormant_part_ids[ (string) $projected['meeting_part_id'] ] ) ) {
				$saved_dormant[] = $projected;
			} else {
				$active_saved[] = $assignment;
			}
		}
		$current_dormant = array_values(
			array_filter(
				$state['assignments'],
				static fn( array $assignment ): bool => isset( $dormant_part_ids[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] )
			)
		);
		$saved_token     = self::assignment_state_token(
			'circuit-visit-dormant-cbs',
			$saved_dormant,
			$uses_conflict_overrides,
			$uses_group_ownership,
			$uses_classroom
		);
		$current_token   = self::assignment_state_token(
			'circuit-visit-dormant-cbs',
			$current_dormant,
			$uses_conflict_overrides,
			$uses_group_ownership,
			$uses_classroom
		);
		if ( ! hash_equals( $saved_token, $current_token ) ) {
			throw new Domain_Error(
				'This version would change a Bible Study assignment preserved under the active circuit visit. Remove the circuit event before restoring that older state.',
				409,
				'circuit_visit_cbs_revision_changed'
			);
		}

		return array(
			'assignments'    => $active_saved,
			'dormantPartIds' => $dormant_part_ids,
		);
	}

	/**
	 * Shape one saved revision row like a live assignment for token comparison.
	 *
	 * @param array<string,mixed> $row Saved revision detail row.
	 * @return array<string,mixed> Live-shaped assignment fields.
	 */
	private static function revision_assignment_as_live_row( array $row ): array {
		return array(
			'meeting_part_id'             => $row['meeting_part_id'] ?? '',
			'participant_id'              => $row['participant_id'] ?? '',
			'group_id'                    => $row['group_id'] ?? null,
			'classroom'                   => (string) ( $row['classroom'] ?? 'main' ),
			'role'                        => $row['role'] ?? '',
			'same_week_conflict_override' => (int) ( $row['same_week_conflict_override'] ?? 0 ),
			'created_by'                  => $row['assignment_created_by'] ?? null,
			'created_at'                  => $row['assignment_created_at'] ?? '',
			'updated_at'                  => $row['assignment_updated_at'] ?? null,
		);
	}

	/**
	 * Which rows of a restored version wait to be published.
	 *
	 * Somebody who has the place now keeps his mark. Any other name waits when it
	 * waited as the version was saved, also in a published month: putting a version
	 * back publishes nothing. Otherwise it is like one chosen by hand now. A version
	 * from before schema 1.0.89 does not say what waited: nothing did.
	 *
	 * @param list<array<string,mixed>> $assignments Saved revision rows, in insert order.
	 * @param array<string,mixed>       $state       Locked schedule state before the restore.
	 * @return list<int> 1 for each row that waits, 0 for one that everybody sees.
	 */
	private static function restored_draft_flags( array $assignments, array $state ): array {
		$current = array();
		foreach ( $state['assignments'] as $row ) {
			$current[ self::revision_slot_key( $row ) ] = empty( $row['is_draft'] ) ? 0 : 1;
		}
		$waits = (int) Schedule_Drafts::waits( Schedule_Drafts::MIDWEEK, sprintf( '%04d-%02d', (int) $state['year'], (int) $state['month'] ) );
		return array_map( static fn( array $row ): int => $current[ self::revision_slot_key( $row ) ] ?? ( empty( $row['is_draft'] ) ? $waits : 1 ), $assignments );
	}

	/**
	 * Validate a saved snapshot against current month structure and participants.
	 *
	 * Whoever has the very same assignment now does not stop the restore with his
	 * away dates: nothing changes for him.
	 *
	 * @param list<array<string,mixed>> $assignments Saved revision rows.
	 * @param array<string,mixed>       $state       Current locked month state.
	 * @param bool                      $uses_conflict_overrides Whether the revision authenticates explicit overrides.
	 * @throws Domain_Error When a saved slot or participant is no longer valid.
	 * @throws \RuntimeException When the saved snapshot is malformed.
	 */
	private static function validate_revision_assignments( array $assignments, array $state, bool $uses_conflict_overrides ): void {
		$parts = array();
		foreach ( $state['parts'] as $part ) {
			$parts[ (string) $part['id'] ] = $part;
		}
		$weeks = array();
		foreach ( $state['weeks'] as $week ) {
			$weeks[ (string) $week['id'] ] = $week;
		}
		$participant_ids   = array_map(
			static fn( array $row ): string => Input::id( $row['participant_id'] ?? '', 'participantId' ),
			$assignments
		);
		$authorized_groups = array_fill_keys( self::require_schedule_groups(), true );
		foreach ( $assignments as $assignment ) {
			if ( ! isset( $authorized_groups[ self::stored_assignment_group_id( $assignment ) ] ) ) {
				throw new Domain_Error( 'A saved assignment belongs to a group you cannot manage.', 409, 'revision_group_unavailable' );
			}
		}
		$participant_scope_rows = self::participant_rows_for_ids( $participant_ids, true );
		foreach ( $participant_scope_rows as $row ) {
			if ( ! isset( $authorized_groups[ (int) ( $row['group_id'] ?? 0 ) ] ) ) {
				throw new Domain_Error( 'A person in this version no longer belongs to an active authorized group.', 409, 'revision_participant_unavailable' );
			}
		}
		$participant_rows = self::participant_rows_for_ids( $participant_ids, false, true );
		$participants     = array();
		foreach ( $participant_rows as $participant_id => $row ) {
			$participants[ $participant_id ] = Participants::rules_row( $row );
		}
		$kept = array_fill_keys( array_map( array( self::class, 'revision_slot_key' ), $state['assignments'] ), true );
		self::assert_revision_classrooms_in_use( $assignments, $kept );
		$contexts       = self::revision_week_contexts( $assignments, $parts );
		$base_rows      = $uses_conflict_overrides
			? array_values(
				array_filter(
					$assignments,
					static fn( array $assignment ): bool =>
						! Input::boolean( $assignment['same_week_conflict_override'] ?? false, 'sameWeekConflictOverride' )
				)
			)
			: $assignments;
		$base_contexts  = self::revision_week_contexts( $base_rows, $parts );
		$adjacent_types = self::revision_adjacent_types( $assignments, $state, $parts );
		foreach ( $contexts as $week_id => $context ) {
			$base_contexts[ $week_id ]             ??= array(
				'roles'      => array(),
				'duties'     => array(),
				'chairmanId' => null,
			);
			$base_contexts[ $week_id ]['chairmanId'] = $context['chairmanId'];
		}

		foreach ( $assignments as $assignment ) {
			$part_id        = Input::id( $assignment['meeting_part_id'] ?? '', 'meetingPartId' );
			$participant_id = Input::id( $assignment['participant_id'] ?? '', 'participantId' );
			$role           = Input::enum( $assignment['role'] ?? '', self::ROLES, 'role' );
			$classroom      = self::normalize_classroom( $assignment['classroom'] ?? 'main' );
			$part           = $parts[ $part_id ] ?? null;
			// Before auxiliary classrooms a Counselor part had a speaker in the main hall. Such
			// a name comes back as it was, and the schedule shows it with a Clear button.
			$was_counselor_speaker = is_array( $part ) && 'counselor' === (string) $part['part_type'] && 'speaker' === $role && 'main' === $classroom;
			if ( ! is_array( $part ) || ( ! $was_counselor_speaker && ! self::role_valid_for_part( $part, $role, $classroom ) ) ) {
				throw new Domain_Error( 'A saved assignment no longer matches its meeting part.', 409, 'revision_slot_changed' );
			}
			$participant = $participants[ $participant_id ] ?? null;
			if ( ! is_array( $participant ) || empty( $participant['active'] ) || ! empty( $participant['is_excluded_from_meeting_parts'] ) ) {
				throw new Domain_Error( 'A person in this version is no longer active or eligible for meeting assignments.', 409, 'revision_participant_unavailable' );
			}
			if ( isset( $kept[ self::revision_slot_key( $assignment ) ] ) ) {
				$participant['away_periods_parsed'] = array();
			}
			$week_id = (string) $part['meeting_week_id'];
			$week    = $weeks[ $week_id ] ?? null;
			if ( ! is_array( $week ) ) {
				throw new Domain_Error( 'A saved assignment no longer matches its meeting week.', 409, 'revision_slot_changed' );
			}
			self::assert_part_accepts_assignment( $part, $week );
			$has_conflict_override = $uses_conflict_overrides
				&& Input::boolean( $assignment['same_week_conflict_override'] ?? false, 'sameWeekConflictOverride' );
			$assignment_contexts   = $has_conflict_override ? $contexts : $base_contexts;
			$context               = $assignment_contexts[ $week_id ] ?? array(
				'roles'      => array(),
				'duties'     => array(),
				'chairmanId' => null,
			);
			$is_cascade            = 'chairman' === $role && in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true );
			if ( ! $is_cascade ) {
				$used_roles  = is_array( $context['roles'][ $participant_id ] ?? null )
					? $context['roles'][ $participant_id ]
					: array();
				$used_duties = is_array( $context['duties'][ $participant_id ] ?? null )
					? $context['duties'][ $participant_id ]
					: array();
				$index       = false;
				foreach ( $used_duties as $duty_index => $duty ) {
					if (
						$role === $duty['role']
						&& (string) $part['part_type'] === $duty['partType']
						&& (string) ( $part['section'] ?? '' ) === (string) ( $duty['section'] ?? '' )
						&& $classroom === $duty['classroom']
					) {
						$index = $duty_index;
						break;
					}
				}
				if ( false === $index ) {
					throw new \RuntimeException( 'A saved assignment is missing from its week context.' );
				}
				if ( ( $used_roles[ $index ] ?? null ) !== $role ) {
					throw new \RuntimeException( 'A saved assignment has inconsistent week context.' );
				}
				unset( $used_roles[ $index ] );
				unset( $used_duties[ $index ] );
				$context['roles'][ $participant_id ]  = array_values( $used_roles );
				$context['duties'][ $participant_id ] = array_values( $used_duties );
			}
			$history = array( 'adjacentTypes' => $adjacent_types[ $week_id ] ?? array() );
			if ( self::candidate_has_prohibited_same_week_conflict( $participant, $part, $role, $context, $classroom ) ) {
				self::throw_revision_prohibited_pairing( $participant, $part, $role, $week, $context, $classroom );
			}
			if (
				( self::is_primary_chairman_slot( $part, $role ) && self::has_support_duty( $participant_id, $week_id ) )
				|| ! self::eligible( $participant, $part, $role, $week, false, null, $history, $context, $has_conflict_override, null, null, $classroom )
			) {
				list( $week_label, $name ) = self::revision_refusal_labels( $participant, $week );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( sprintf( 'This version can’t be restored. In the week of %1$s, %2$s no longer meets the current eligibility, availability, or conflict rules.', $week_label, $name ), 409, 'revision_participant_unavailable' );
			}
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $assignment['assignment_created_at'] ?? '' ) ) ) {
				throw new \RuntimeException( 'A saved assignment timestamp is invalid.' );
			}
			if (
				null !== ( $assignment['assignment_updated_at'] ?? null )
				&& 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $assignment['assignment_updated_at'] )
			) {
				throw new \RuntimeException( 'A saved assignment update timestamp is invalid.' );
			}
		}
	}

	/**
	 * One person in one slot, to find out whether a saved row is also there now.
	 *
	 * @param array<string,mixed> $row Saved revision row or current assignment row.
	 */
	private static function revision_slot_key( array $row ): string {
		return implode( '|', array( (string) ( $row['meeting_part_id'] ?? '' ), (string) ( $row['classroom'] ?? 'main' ), (string) ( $row['role'] ?? '' ), (string) ( $row['participant_id'] ?? '' ) ) );
	}

	/**
	 * Refuse a version that puts people into a classroom that is no longer used.
	 *
	 * They would be told about a room that is not there. Someone who still has
	 * that very assignment now, as in a week that is over, does not stop the
	 * restore: nothing changes for him.
	 *
	 * @param list<array<string,mixed>> $assignments Saved revision rows.
	 * @param array<string,bool>        $kept        revision_slot_key() of the current assignment rows.
	 * @throws Domain_Error When the version needs more classrooms than are set now.
	 */
	private static function assert_revision_classrooms_in_use( array $assignments, array $kept ): void {
		$in_use = count( self::active_classrooms() );
		$needed = $in_use;
		foreach ( $assignments as $assignment ) {
			if ( ! isset( $kept[ self::revision_slot_key( $assignment ) ] ) ) {
				$needed = max( $needed, 1 + (int) array_search( self::normalize_classroom( $assignment['classroom'] ?? 'main' ), self::CLASSROOMS, true ) );
			}
		}
		if ( $needed > $in_use ) {
			$message = sprintf(
				'This version can’t be restored: it has people in %1$s, which is no longer used. First set “Midweek classrooms” to %2$d under Settings & Privacy in WordPress, or leave this version and assign people again.',
				self::classroom_label( self::CLASSROOMS[ $needed - 1 ] ),
				$needed
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $message, 409, 'revision_classroom_closed' );
		}
	}

	/**
	 * The week and the person that a refused restore names.
	 *
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $week        Meeting week row.
	 * @return array{0:string,1:string} Week label and name.
	 */
	private static function revision_refusal_labels( array $participant, array $week ): array {
		$name       = trim( (string) ( $participant['first_name'] ?? '' ) . ' ' . (string) ( $participant['last_name'] ?? '' ) );
		$week_label = trim( (string) ( $week['week_date'] ?? '' ) );
		return array( '' !== $week_label ? $week_label : (string) ( $week['id'] ?? '' ), '' !== $name ? $name : 'one person' );
	}

	/**
	 * Refuse a restore whose snapshot pairs a major teaching part with the CBS,
	 * or puts one person in two classrooms at the same time.
	 *
	 * Versions saved before plugin 0.1.211 could hold such a pairing through
	 * the manual same-week override; the rule cannot be overridden any more,
	 * so the message names the week, the person and both duties, and the
	 * overseer changes one of them in the schedule instead.
	 *
	 * @param array<string,mixed> $participant Participant rule row.
	 * @param array<string,mixed> $part        Saved assignment's meeting part.
	 * @param string              $role        Saved assignment role.
	 * @param array<string,mixed> $week        Meeting week row.
	 * @param array<string,mixed> $context     Same-week context without this assignment.
	 * @param string              $classroom   Classroom of the saved assignment.
	 * @throws Domain_Error Always.
	 */
	private static function throw_revision_prohibited_pairing( array $participant, array $part, string $role, array $week, array $context, string $classroom ): never {
		$proposed_is_cbs = self::is_cbs_duty( (string) ( $part['part_type'] ?? '' ), $role );
		$duties          = is_array( $context['duties'][ $participant['id'] ] ?? null )
			? $context['duties'][ $participant['id'] ]
			: array();
		$other           = 'another part';

		list( $week_label, $name ) = self::revision_refusal_labels( $participant, $week );
		foreach ( $duties as $duty ) {
			if ( self::is_in_another_classroom( $part, $role, $classroom, $duty ) ) {
				$rooms = array_intersect( self::CLASSROOMS, array( $classroom, $duty['classroom'] ?? 'main' ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( sprintf( 'This version can’t be restored. In the week of %1$s, %2$s is in two classrooms at the same time: %3$s.', $week_label, $name, implode( ' and ', array_map( array( self::class, 'classroom_label' ), $rooms ) ) ), 409, 'revision_participant_unavailable' );
			}
			$duty_type    = (string) ( $duty['partType'] ?? '' );
			$duty_role    = (string) ( $duty['role'] ?? '' );
			$duty_is_cbs  = self::is_cbs_duty( $duty_type, $duty_role );
			$duty_matches = $proposed_is_cbs
				? ( $duty_is_cbs || self::is_major_teaching_part( $duty_type, (string) ( $duty['section'] ?? '' ) ) )
				: $duty_is_cbs;
			if ( $duty_matches ) {
				$other = self::prohibited_pairing_label( $duty_type, (string) ( $duty['section'] ?? '' ), $duty_role );
				break;
			}
		}
		$this_duty = self::prohibited_pairing_label( (string) ( $part['part_type'] ?? '' ), (string) ( $part['section'] ?? '' ), $role );
		$message   = sprintf(
			'This version can’t be restored. In the week of %1$s, %2$s has both the %3$s and the %4$s, which is no longer allowed. Change one of them in the schedule first.',
			$week_label,
			$name,
			$this_duty,
			$other
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
		throw new Domain_Error( $message, 409, 'revision_participant_unavailable' );
	}

	/**
	 * Name a duty that takes part in a prohibited same-week pairing.
	 *
	 * @param string $part_type Meeting-part type.
	 * @param string $section   Meeting section.
	 * @param string $role      Assignment role.
	 */
	private static function prohibited_pairing_label( string $part_type, string $section, string $role ): string {
		if ( 'cbs' === $part_type ) {
			return 'reader' === $role ? 'Congregation Bible Study reading' : 'Congregation Bible Study';
		}
		return match ( $part_type ) {
			'gems' => 'Spiritual Gems',
			'localNeeds' => 'Local Needs part',
			'talk' => 'treasures' === $section ? 'Treasures talk' : 'Living as Christians talk',
			'discussion' => 'Living as Christians discussion',
			default => 'teaching part',
		};
	}

	/**
	 * Build authoritative same-week contexts from a complete saved snapshot.
	 *
	 * Derived opening/concluding chairman rows are not separate duties, so they
	 * are excluded from the conflict-role list while still being checked against
	 * the snapshot's primary chairman during eligibility validation.
	 *
	 * @param list<array<string,mixed>>         $assignments Saved revision rows.
	 * @param array<string,array<string,mixed>> $parts     Current parts keyed by ID.
	 * @return array<string,array{roles:array<string,list<string>>,duties:array<string,list<array{role:string,partType:string,section:string,classroom:string}>>,chairmanId:?string}>
	 * @throws Domain_Error When the saved week has conflicting chairman rows.
	 */
	private static function revision_week_contexts( array $assignments, array $parts ): array {
		$contexts = array();
		foreach ( $assignments as $assignment ) {
			$part_id = (string) ( $assignment['meeting_part_id'] ?? '' );
			$part    = $parts[ $part_id ] ?? null;
			if ( ! is_array( $part ) ) {
				continue;
			}
			$week_id                = (string) $part['meeting_week_id'];
			$participant_id         = (string) ( $assignment['participant_id'] ?? '' );
			$role                   = (string) ( $assignment['role'] ?? '' );
			$contexts[ $week_id ] ??= array(
				'roles'      => array(),
				'duties'     => array(),
				'chairmanId' => null,
			);
			if ( self::is_primary_chairman_slot( $part, $role ) ) {
				$current = $contexts[ $week_id ]['chairmanId'];
				if ( null !== $current && $current !== $participant_id ) {
					throw new Domain_Error( 'A saved version contains conflicting chairmen for one week.', 409, 'revision_slot_changed' );
				}
				$contexts[ $week_id ]['chairmanId'] = $participant_id;
			}
			if ( 'chairman' === $role && in_array( $part['part_type'], self::CHAIRMAN_DERIVED_TYPES, true ) ) {
				continue;
			}
			$contexts[ $week_id ]['roles'][ $participant_id ][]  = $role;
			$contexts[ $week_id ]['duties'][ $participant_id ][] = array(
				'role'      => $role,
				'partType'  => (string) $part['part_type'],
				'section'   => (string) ( $part['section'] ?? '' ),
				'classroom' => self::normalize_classroom( $assignment['classroom'] ?? 'main' ),
			);
		}
		return $contexts;
	}

	/**
	 * Rebuild adjacent-week repeat conflicts using the saved target month.
	 *
	 * Current assignments are used only for adjacent weeks outside the restored
	 * month; target-month live rows are replaced by the revision projection.
	 * Keys come from {@see self::adjacent_repeat_key()}, so they are part types
	 * except for Congregation Bible Study, which is keyed per role.
	 *
	 * @param list<array<string,mixed>>         $assignments Saved revision rows.
	 * @param array<string,mixed>               $state       Current locked month state.
	 * @param array<string,array<string,mixed>> $parts     Current parts keyed by ID.
	 * @return array<string,array<string,array<string,bool>>> Repeat keys by target week and participant.
	 * @throws Domain_Error When the revision assigns a participant in a now-cancelled week.
	 * @throws \RuntimeException When adjacent schedule state cannot be read completely.
	 */
	private static function revision_adjacent_types( array $assignments, array $state, array $parts ): array {
		global $wpdb;
		$target_week_ids = array_fill_keys(
			array_map( static fn( array $week ): string => (string) $week['id'], $state['weeks'] ),
			true
		);
		$types_by_week   = array();
		$chairmen        = array();
		foreach ( $assignments as $assignment ) {
			$part = $parts[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] ?? null;
			if ( ! is_array( $part ) ) {
				continue;
			}
			$week_id = (string) $part['meeting_week_id'];
			if ( self::is_primary_chairman_slot( $part, (string) ( $assignment['role'] ?? '' ) ) ) {
				$chairmen[ $week_id ] = (string) ( $assignment['participant_id'] ?? '' );
			}
		}
		foreach ( $assignments as $assignment ) {
			$part = $parts[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] ?? null;
			if ( ! is_array( $part ) ) {
				continue;
			}
			$row = array(
				'participant_id'  => (string) ( $assignment['participant_id'] ?? '' ),
				'role'            => (string) ( $assignment['role'] ?? '' ),
				'part_type'       => (string) $part['part_type'],
				'meeting_week_id' => (string) $part['meeting_week_id'],
			);
			if (
				! self::repeat_exempt_values( $row['part_type'], $row['role'] )
				&& ! self::is_valid_chairman_cascade( $row, $chairmen[ $row['meeting_week_id'] ] ?? null )
			) {
				$types_by_week[ $row['meeting_week_id'] ][ $row['participant_id'] ][ self::adjacent_repeat_key( $row['part_type'], $row['role'] ) ] = true;
			}
		}

		$years = array_map( static fn( array $week ): int => (int) $week['year'], $state['weeks'] );
		if ( array() === $years ) {
			return array();
		}
		Db::clear_error();
		$candidate_weeks = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i WHERE year BETWEEN %d AND %d ORDER BY year,month,BINARY id LIMIT 3001',
				Tables::name( 'meeting_weeks' ),
				min( $years ) - 1,
				max( $years ) + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $candidate_weeks ) || count( $candidate_weeks ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Adjacent meeting weeks could not be read safely for schedule restoration.' );
		}
		$circuit_visit_ids = self::circuit_visit_week_ids( $candidate_weeks );
		$event_history     = self::event_filtered_week_history( $candidate_weeks );
		$candidate_weeks   = $event_history['weeks'];
		$cancelled_dates   = $event_history['cancelledDates'];
		$operational_ids   = array_fill_keys(
			array_map( static fn( array $candidate ): string => (string) ( $candidate['id'] ?? '' ), $candidate_weeks ),
			true
		);
		foreach ( $assignments as $assignment ) {
			$part = $parts[ (string) ( $assignment['meeting_part_id'] ?? '' ) ] ?? null;
			if ( is_array( $part ) && ! isset( $operational_ids[ (string) $part['meeting_week_id'] ] ) ) {
				throw new Domain_Error( 'A meeting week in this version is now cancelled by a congregation event.', 409, 'revision_participant_unavailable' );
			}
		}
		$adjacent_by_week = array();
		$outside_ids      = array();
		foreach ( $state['weeks'] as $week ) {
			$week_id = (string) $week['id'];
			if ( ! isset( $operational_ids[ $week_id ] ) ) {
				$adjacent_by_week[ $week_id ] = array();
				continue;
			}
			$adjacent                     = self::connected_adjacent_week_ids( $week, $candidate_weeks, $cancelled_dates );
			$ids                          = array_values( array_filter( array( $adjacent['previous'], $adjacent['next'] ) ) );
			$adjacent_by_week[ $week_id ] = $ids;
			foreach ( $ids as $id ) {
				if ( ! isset( $target_week_ids[ $id ] ) ) {
					$outside_ids[ $id ] = true;
				}
			}
		}
		if ( array() !== $outside_ids ) {
			$ids = array_keys( $outside_ids );
			sort( $ids, SORT_STRING );
			$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$args = array_merge( array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ) ), $ids );
			Db::clear_error();
			$outside_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in contains generated %s placeholders and values remain prepare arguments.
				$wpdb->prepare( "SELECT a.participant_id,a.role,p.part_type,p.meeting_week_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id IN ($in) ORDER BY p.meeting_week_id,BINARY a.id LIMIT 3001", ...$args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $outside_rows ) || count( $outside_rows ) > self::MONTH_ROW_LIMIT ) {
				throw new \RuntimeException( 'Adjacent assignments could not be read safely for schedule restoration.' );
			}
			$outside_rows     = array_values(
				array_filter(
					$outside_rows,
					static fn( array $row ): bool => ! (
						'cbs' === ( $row['part_type'] ?? null )
						&& isset( $circuit_visit_ids[ (string) ( $row['meeting_week_id'] ?? '' ) ] )
					)
				)
			);
			$outside_chairmen = array();
			foreach ( $outside_rows as $row ) {
				if ( 'chairman' === $row['part_type'] && 'chairman' === $row['role'] ) {
					$outside_chairmen[ $row['meeting_week_id'] ] = (string) $row['participant_id'];
				}
			}
			foreach ( $outside_rows as $row ) {
				$week_id = (string) $row['meeting_week_id'];
				if (
					! self::repeat_exempt_values( (string) $row['part_type'], (string) $row['role'] )
					&& ! self::is_valid_chairman_cascade( $row, $outside_chairmen[ $week_id ] ?? null )
				) {
					$types_by_week[ $week_id ][ (string) $row['participant_id'] ][ self::adjacent_repeat_key( (string) $row['part_type'], (string) $row['role'] ) ] = true;
				}
			}
		}

		$out = array();
		foreach ( $adjacent_by_week as $week_id => $adjacent_ids ) {
			foreach ( $adjacent_ids as $adjacent_id ) {
				foreach ( $types_by_week[ $adjacent_id ] ?? array() as $participant_id => $types ) {
					foreach ( array_keys( $types ) as $repeat_key ) {
						$out[ $week_id ][ $participant_id ][ $repeat_key ] = true;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Delete all live meeting-program assignments in one month.
	 *
	 * @param array<int,array<string,mixed>> $parts Locked meeting parts owned by the schedule period.
	 */
	private static function delete_month_assignments( array $parts ): void {
		global $wpdb;
		$part_ids = array_values(
			array_unique(
				array_map( static fn( array $part ): string => Input::id( $part['id'] ?? '', 'partId' ), $parts )
			)
		);
		sort( $part_ids, SORT_STRING );
		if ( array() === $part_ids ) {
			return;
		}
		$part_in = implode( ',', array_fill( 0, count( $part_ids ), '%s' ) );
		$args    = array_merge( array( Tables::name( 'assignments' ) ), $part_ids );
		Db::assert_write(
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated placeholders retain their variadic values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $part_in is a generated placeholder list.
					"DELETE FROM %i WHERE meeting_part_id IN ($part_in)",
					...$args
				)
			),
			'Meeting assignments could not be cleared for the month.'
		);
	}

	/**
	 * Delete every checkpoint owned by a week that is being deleted.
	 *
	 * @param string $week_id Meeting-week identifier.
	 * @throws \RuntimeException When complete bounded history cannot be deleted.
	 */
	private static function delete_week_revisions( string $week_id ): void {
		global $wpdb;
		$week_id = Input::id( $week_id, 'weekId' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE meeting_week_id = %s ORDER BY BINARY id LIMIT 3001 FOR UPDATE',
				Tables::name( 'schedule_revisions' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Week assignment history could not be locked for deletion.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Week assignment history is too large to delete safely.' );
		}
		foreach ( $rows as $row ) {
			self::delete_revision( Input::id( $row['id'] ?? '', 'revisionId' ) );
		}
	}

	/**
	 * Remove one revision header and all of its detail rows.
	 *
	 * @param string $revision_id Revision identifier.
	 */
	private static function delete_revision( string $revision_id ): void {
		global $wpdb;
		self::assert_revision_assignment_ownership_scope( $revision_id );
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'schedule_revisions' ),
				array( 'restored_from_revision_id' => null ),
				array( 'restored_from_revision_id' => $revision_id ),
				array( '%s' ),
				array( '%s' )
			),
			'Schedule revision lineage could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete( Tables::name( 'schedule_revision_assignments' ), array( 'revision_id' => $revision_id ), array( '%s' ) ),
			'Schedule revision details could not be pruned.'
		);
		Db::assert_write(
			$wpdb->delete( Tables::name( 'schedule_revisions' ), array( 'id' => $revision_id ), array( '%s' ) ),
			'Schedule revision metadata could not be pruned.'
		);
	}

	/**
	 * Retain at most the latest 30 checkpoints for one month.
	 *
	 * Explicitly preserved IDs survive timestamp ties and a restore of the oldest
	 * visible checkpoint.
	 *
	 * @param int   $month        Calendar month.
	 * @param int   $year         Calendar year.
	 * @param array $preserve_ids Revision IDs that must remain.
	 * @phpstan-param list<string> $preserve_ids
	 * @throws \RuntimeException When revision retention cannot be applied safely.
	 */
	private static function prune_month_revisions( int $month, int $year, array $preserve_ids ): void {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE meeting_week_id IS NULL AND month = %d AND year = %d
				 ORDER BY created_at DESC,BINARY id DESC LIMIT 3001 FOR UPDATE',
				Tables::name( 'schedule_revisions' ),
				$month,
				$year
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Schedule revision retention could not be evaluated safely.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Schedule revision history is too large to prune safely.' );
		}

		$available = array_fill_keys(
			array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
			true
		);
		$keep      = array();
		foreach ( $preserve_ids as $revision_id ) {
			if ( isset( $available[ $revision_id ] ) ) {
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
	 * Retain at most the latest 30 checkpoints for one week.
	 *
	 * @param string $week_id      Meeting-week identifier.
	 * @param array  $preserve_ids Revision IDs that must remain.
	 * @phpstan-param list<string> $preserve_ids
	 * @throws \RuntimeException When revision retention cannot be applied safely.
	 */
	private static function prune_week_revisions( string $week_id, array $preserve_ids ): void {
		global $wpdb;
		$week_id = Input::id( $week_id, 'weekId' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE meeting_week_id = %s
				 ORDER BY created_at DESC,BINARY id DESC LIMIT 3001 FOR UPDATE',
				Tables::name( 'schedule_revisions' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Week assignment history retention could not be evaluated safely.' );
		}
		if ( count( $rows ) > self::MONTH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Week assignment history is too large to prune safely.' );
		}

		$available = array_fill_keys(
			array_map( static fn( array $row ): string => (string) $row['id'], $rows ),
			true
		);
		$keep      = array();
		foreach ( $preserve_ids as $revision_id ) {
			if ( isset( $available[ $revision_id ] ) ) {
				$keep[ $revision_id ] = true;
			}
		}
		foreach ( $rows as $row ) {
			if ( count( $keep ) >= self::WEEK_REVISION_LIMIT ) {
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
	 * Shape privacy-minimized revision metadata for the console.
	 *
	 * @param array<string,mixed> $row Revision header.
	 *
	 * @return array<string,mixed> API representation.
	 */
	private static function shape_revision( array $row ): array {
		return array(
			'id'                     => (string) $row['id'],
			'action'                 => (string) $row['action'],
			'assignmentCount'        => (int) $row['assignment_count'],
			'createdAt'              => (string) $row['created_at'],
			'restoredFromRevisionId' => null === $row['restored_from_revision_id'] ? null : (string) $row['restored_from_revision_id'],
		);
	}

	/**
	 * Shape privacy-minimized week revision metadata for the console.
	 *
	 * @param array<string,mixed> $row                    Revision header.
	 * @param string              $current_structure_hash Current week structure.
	 * @return array<string,mixed> API representation.
	 */
	private static function shape_week_revision( array $row, string $current_structure_hash ): array {
		return array(
			'id'                     => (string) $row['id'],
			'action'                 => (string) $row['action'],
			'assignmentCount'        => (int) $row['assignment_count'],
			'actorName'              => User_Display_Names::revision_actor_name( $row ),
			'createdAt'              => (string) $row['created_at'],
			'restorable'             => hash_equals( (string) ( $row['structure_hash'] ?? '' ), $current_structure_hash ),
			'restoredFromRevisionId' => null === $row['restored_from_revision_id'] ? null : (string) $row['restored_from_revision_id'],
		);
	}

	/**
	 * Load a meeting-week database row.
	 *
	 * @param string $id         Meeting-week identifier.
	 * @param bool   $for_update Whether to acquire a row lock.
	 *
	 * @return array<string,mixed> Meeting-week database row.
	 * @throws Domain_Error When the week does not exist.
	 */
	private static function week_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'meeting_weeks' );
		$row   = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Week not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Load a meeting-part database row.
	 *
	 * @param string $id         Meeting-part identifier.
	 * @param bool   $for_update Whether to acquire a row lock.
	 *
	 * @return array<string,mixed> Meeting-part database row.
	 * @throws Domain_Error When the part does not exist.
	 */
	private static function part_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'meeting_parts' );
		$row   = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Meeting part not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Load an assignment database row, optionally locked for update.
	 *
	 * @param string $id         Assignment identifier.
	 * @param bool   $for_update Whether to acquire a row lock.
	 *
	 * @return array<string,mixed> Assignment database row.
	 * @throws Domain_Error When the assignment does not exist.
	 */
	private static function assignment_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'assignments' );
		$row   = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Assignment not found.', 404, 'not_found' );
		}
		return $row;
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
			throw new \RuntimeException( 'A meeting assignment has no valid historical group owner.' );
		}
		return $value;
	}

	/**
	 * Load the single assignment occupying a meeting-part role.
	 *
	 * @param string $part_id    Meeting-part identifier.
	 * @param string $role       Assignment role.
	 * @param bool   $for_update Whether to acquire an assignment-row lock.
	 * @param string $classroom  Classroom identifier.
	 *
	 * @return array<string,mixed>|null Assignment row, or null when unassigned.
	 * @throws \RuntimeException When the complete slot cannot be read safely.
	 */
	private static function assignment_slot_row( string $part_id, string $role, bool $for_update = false, string $classroom = 'main' ): ?array {
		global $wpdb;
		Db::clear_error();
		$query = $for_update
			? $wpdb->prepare(
				'SELECT * FROM %i WHERE meeting_part_id = %s AND classroom = %s AND role = %s ORDER BY BINARY id LIMIT 2 FOR UPDATE',
				Tables::name( 'assignments' ),
				$part_id,
				$classroom,
				$role
			)
			: $wpdb->prepare(
				'SELECT * FROM %i WHERE meeting_part_id = %s AND classroom = %s AND role = %s ORDER BY BINARY id LIMIT 2',
				Tables::name( 'assignments' ),
				$part_id,
				$classroom,
				$role
			);
		$rows  = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both conditional branches above return a prepared query.
			$query,
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assignment slot could not be read safely.' );
		}
		if ( count( $rows ) > 1 ) {
			throw new \RuntimeException( 'Assignment slot contains conflicting rows.' );
		}
		return $rows[0] ?? null;
	}

	/**
	 * Reject an assignment row that changed after its nonlocking preview.
	 *
	 * @param array<string,mixed>|null $preview Nonlocking assignment preview.
	 * @param array<string,mixed>|null $locked  Locked assignment row.
	 * @param string                   $message Safe conflict message.
	 * @throws Domain_Error When the assignment changed before it was locked.
	 */
	private static function assert_assignment_snapshot(
		?array $preview,
		?array $locked,
		string $message = 'Assignment changed while it was being edited. Reload and try again.'
	): void {
		$identity = static fn( ?array $row ): ?array => null === $row
			? null
			: array(
				'id'              => (string) ( $row['id'] ?? '' ),
				'meeting_part_id' => (string) ( $row['meeting_part_id'] ?? '' ),
				'participant_id'  => (string) ( $row['participant_id'] ?? '' ),
				'group_id'        => $row['group_id'] ?? null,
				'classroom'       => (string) ( $row['classroom'] ?? 'main' ),
				'role'            => (string) ( $row['role'] ?? '' ),
			);
		if ( $identity( $preview ) !== $identity( $locked ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private callers supply fixed internal conflict messages only.
			throw new Domain_Error( $message, 409, 'stale_assignment' );
		}
	}

	/**
	 * Enforce compare-and-swap expectations for one assignment slot.
	 *
	 * @param array<string,mixed>|null $row                      Current assignment.
	 * @param bool                     $has_expected_assignment  Whether assignment identity was supplied.
	 * @param string|null              $expected_assignment_id   Expected assignment identifier.
	 * @param bool                     $has_expected_participant Whether participant identity was supplied.
	 * @param string|null              $expected_participant_id  Expected participant identifier.
	 * @throws Domain_Error When the client expectation is stale.
	 */
	private static function assert_expected_assignment_slot(
		?array $row,
		bool $has_expected_assignment,
		?string $expected_assignment_id,
		bool $has_expected_participant,
		?string $expected_participant_id
	): void {
		$current_assignment_id  = is_array( $row ) ? (string) $row['id'] : null;
		$current_participant_id = is_array( $row ) ? (string) $row['participant_id'] : null;
		if (
			( $has_expected_assignment && $expected_assignment_id !== $current_assignment_id )
			|| ( $has_expected_participant && $expected_participant_id !== $current_participant_id )
		) {
			throw new Domain_Error( 'Assignment changed while it was being edited. Reload and try again.', 409, 'stale_assignment' );
		}
	}

	/**
	 * Load a participant rule row, optionally locked for update.
	 *
	 * @param string $id         Participant identifier.
	 * @param bool   $for_update Whether to acquire a row lock.
	 *
	 * @return array<string,mixed> Participant rule row.
	 * @throws Domain_Error When the participant does not exist.
	 */
	private static function participant_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'participants' );
		$row   = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
		}
		return Participants::rules_row( $row );
	}

	/**
	 * Shape a meeting-week database row for API output.
	 *
	 * @param array<string,mixed> $row Meeting-week database row.
	 *
	 * @return array<string,mixed> Shaped meeting-week record.
	 */
	private static function shape_week( array $row ): array {
		return array(
			'id'           => $row['id'],
			'weekDate'     => $row['week_date'],
			'bibleReading' => $row['bible_reading'],
			'month'        => (int) $row['month'],
			'year'         => (int) $row['year'],
			'createdAt'    => $row['created_at'],
			'updatedAt'    => $row['updated_at'] ?? null,
		);
	}

	/**
	 * Shape a bounded week collection with authoritative cancellation state.
	 *
	 * Resolved week ranges are checked in one event query so the month board does
	 * not issue one cancellation query per card. An unresolved legacy row remains
	 * visible with a false cancellation flag; assignment services still reject it
	 * through their existing week-date validation.
	 *
	 * @param array<int,array<string,mixed>> $rows Meeting-week database rows.
	 * @return list<array<string,mixed>> Shaped meeting weeks.
	 * @throws \RuntimeException When the bounded cancellation read fails.
	 */
	private static function shape_weeks_with_cancellation( array $rows ): array {
		if ( count( $rows ) > self::PERIOD_WEEK_LIMIT ) {
			throw new \RuntimeException( 'The meeting week list is too large to evaluate cancellation safely.' );
		}
		$dates_by_index = array();
		foreach ( $rows as $index => $row ) {
			$dates = Support_Digests::resolved_dates( $row );
			if ( null !== $dates ) {
				$dates_by_index[ 'week-' . $index ] = $dates;
			}
		}
		$states = Support_Digests::operational_week_states( $dates_by_index );
		$out    = array();
		foreach ( $rows as $index => $row ) {
			$week                          = self::shape_week( $row );
			$state                         = $states[ 'week-' . $index ] ?? null;
			$week['weekStart']             = $state['start'] ?? null;
			$week['weekEnd']               = $state['end'] ?? null;
			$week['nominalMeetingDate']    = $state['nominalMeeting'] ?? null;
			$week['meetingDate']           = $state['effectiveMeeting'] ?? null;
			$week['weekendDate']           = $state['weekend'] ?? null;
			$week['cancelled']             = true === ( $state['cancelled'] ?? false );
			$week['midweekCancelled']      = true === ( $state['midweekCancelled'] ?? false );
			$week['weekendCancelled']      = true === ( $state['weekendCancelled'] ?? false );
			$week['circuitVisit']          = true === ( $state['circuitVisit'] ?? false );
			$week['circuitVisitConflict']  = true === ( $state['circuitVisitConflict'] ?? false );
			$week['rescheduled']           = true === ( $state['rescheduled'] ?? false );
			$week['circuitVisitLabels']    = is_array( $state['circuitVisitLabels'] ?? null ) ? $state['circuitVisitLabels'] : array();
			$week['circuitVisitProgram']   = is_array( $state['circuitVisitProgram'] ?? null ) ? $state['circuitVisitProgram'] : null;
			$week['cancellingEventLabels'] = is_array( $state['cancellingEventLabels'] ?? null ) ? $state['cancellingEventLabels'] : array();
			$out[]                         = $week;
		}
		return $out;
	}

	/**
	 * Shape a meeting-part database row for API output.
	 *
	 * @param array<string,mixed> $row Meeting-part database row.
	 *
	 * @return array<string,mixed> Shaped meeting-part record.
	 */
	private static function shape_part( array $row ): array {
		return array(
			'id'                => $row['id'],
			'meetingWeekId'     => $row['meeting_week_id'],
			'section'           => $row['section'],
			'partNumber'        => (int) $row['part_number'],
			'title'             => $row['title'],
			'duration'          => null === $row['duration'] ? null : (int) $row['duration'],
			'partType'          => $row['part_type'],
			'requiresAssistant' => (bool) $row['requires_assistant'],
			'minRating'         => (int) $row['min_rating'],
			'songNumber'        => null === $row['song_number'] ? null : (int) $row['song_number'],
			'delegated'         => (bool) $row['delegated'],
			'startTimeOverride' => $row['start_time_override'],
			'isPlaceholder'     => (bool) $row['is_placeholder'],
			'studyPoint'        => $row['study_point'] ?? null,
		);
	}

	/**
	 * Resolve which assigned participants currently hold an active participant
	 * mobile-app connection, returning only a boolean-membership map without
	 * exposing device IDs, tokens, or credentials.
	 *
	 * @param array<int,array<string,mixed>> $assignment_rows Loaded assignment rows.
	 * @return array<string,true> Map of participant ID to true when connected.
	 */
	public static function connected_participant_map( array $assignment_rows ): array {
		global $wpdb;
		$participant_ids = array();
		foreach ( $assignment_rows as $row ) {
			$pid = (string) ( $row['participant_id'] ?? '' );
			if ( '' !== $pid ) {
				$participant_ids[ $pid ] = true;
			}
		}
		if ( array() === $participant_ids ) {
			return array();
		}
		$ids          = array_keys( $participant_ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args         = array_merge( array( Tables::name( 'mobile_devices' ), Input::now() ), $ids, array( count( $ids ) ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated %s placeholders match validated participant IDs.
		$connected = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT participant_id FROM %i WHERE revoked_at IS NULL AND refresh_expires_at > %s AND participant_id IN ($placeholders) LIMIT %d",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $connected ) ) {
			return array();
		}
		$map = array();
		foreach ( $connected as $pid ) {
			$pid = (string) $pid;
			if ( '' !== $pid && isset( $participant_ids[ $pid ] ) ) {
				$map[ $pid ] = true;
			}
		}
		return $map;
	}

	/**
	 * Shape one joined assignment row into the API payload.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 * @return array<string,mixed> Shaped assignment record.
	 */
	private static function shape_assignment( array $row ): array {
		$group_id                = self::stored_assignment_group_id( $row );
		$current_group_id        = filter_var( $row['current_group_id'] ?? null, FILTER_VALIDATE_INT );
		$is_current_group_member = is_int( $current_group_id )
			&& $current_group_id > 0
			&& $current_group_id === $group_id;
		$out                     = array(
			'id'            => $row['id'],
			'meetingPartId' => $row['meeting_part_id'],
			'participantId' => $row['participant_id'],
			'classroom'     => (string) ( $row['classroom'] ?? 'main' ),
			'role'          => $row['role'],
			'createdAt'     => $row['created_at'],
			'participant'   => isset( $row['first_name'] ) ? array(
				'id'                   => $row['participant_id'],
				'groupId'              => $group_id,
				'currentGroupId'       => $is_current_group_member ? $current_group_id : null,
				'isCurrentGroupMember' => $is_current_group_member,
				'firstName'            => $row['first_name'],
				'lastName'             => $row['last_name'],
				'gender'               => $row['gender'],
			) : null,
		);
		if ( ! empty( $row['is_draft'] ) ) {
			$out['draft'] = true;
		}
		return $out;
	}

	/**
	 * Whether an assignment row is a derived chairman cascade on opening/concluding comments.
	 *
	 * @param string $part_type Part type slug.
	 * @param string $role      Stored assignment role.
	 */
	private static function is_derived_chairman_slot( string $part_type, string $role ): bool {
		return 'chairman' === $role && in_array( $part_type, self::CHAIRMAN_DERIVED_TYPES, true );
	}

	/**
	 * Build a readable part label for midweek assignment notifications.
	 *
	 * @param array<string,mixed> $part      Meeting-part row.
	 * @param string              $role      Stored assignment role.
	 * @param string              $classroom Stored classroom identifier.
	 */
	private static function midweek_notification_label( array $part, string $role, string $classroom ): string {
		if ( 'counselor' === $role ) {
			return 'Auxiliary Classroom Counselor (' . self::classroom_label( $classroom ) . ')';
		}
		$title = trim( (string) ( $part['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = 'Meeting part';
		}
		$label = match ( $role ) {
			'assistant' => $title . ' (Assistant)',
			'reader'    => $title . ' (Reader)',
			default     => $title,
		};
		if ( 'main' !== $classroom ) {
			$label .= ' — ' . self::classroom_label( $classroom );
		}
		return $label;
	}

	/**
	 * Resolve operational midweek/weekend dates and cancellation state for one week.
	 *
	 * A meeting that an event cancels has an empty date, so nobody is told of it.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @return array{meeting:string,weekend:string,cancelled:bool}
	 */
	private static function operational_week_dates( array $week ): array {
		$week_id = (string) ( $week['id'] ?? '' );
		$dates   = '' !== $week_id ? Support_Digests::resolved_dates( $week ) : null;
		if ( null === $dates ) {
			return array(
				'meeting'   => '',
				'weekend'   => '',
				'cancelled' => false,
			);
		}
		$states = Support_Digests::operational_week_states( array( $week_id => $dates ) );
		$cal    = $states[ $week_id ] ?? array();
		return array(
			'meeting'   => empty( $cal['midweekCancelled'] ) ? (string) ( $cal['meeting'] ?? '' ) : '',
			'weekend'   => empty( $cal['weekendCancelled'] ) ? (string) ( $cal['weekend'] ?? '' ) : '',
			'cancelled' => ! empty( $cal['cancelled'] ),
		);
	}

	/**
	 * Resolve the operational date for a support role from week dates: '' when none
	 * of its meetings is held.
	 *
	 * @param array{meeting:string,weekend:string,cancelled:bool} $dates Week dates.
	 * @param string                                              $role  Support role identifier.
	 */
	private static function support_date_for_role( array $dates, string $role ): string {
		$def   = Support_Roles::definition( $role );
		$scope = is_array( $def ) ? (string) ( $def['meetingScope'] ?? 'both' ) : 'both';
		if ( 'weekend' === $scope || ( 'both' === $scope && '' === $dates['meeting'] ) ) {
			return $dates['weekend'];
		}
		return $dates['meeting'];
	}

	/**
	 * Collect removal notifications for all non-derived midweek and support duties in a deleted week.
	 * Nobody is told of a name that waits to be published.
	 *
	 * @param string                                              $week_id Meeting-week identifier.
	 * @param array{meeting:string,weekend:string,cancelled:bool} $dates   Operational week dates.
	 * @return list<array<string,mixed>>
	 */
	private static function week_notification_events_for_removal( string $week_id, array $dates ): array {
		global $wpdb;
		if ( $dates['cancelled'] || ( '' === $dates['meeting'] && '' === $dates['weekend'] ) ) {
			return array();
		}
		$events = array();
		$rows   = '' === $dates['meeting'] ? array() : $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.participant_id, a.role, a.classroom, a.is_draft, mp.part_type, mp.title
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 WHERE mp.meeting_week_id = %s',
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				$week_id
			),
			ARRAY_A
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$pid  = (string) ( $row['participant_id'] ?? '' );
				$role = (string) ( $row['role'] ?? '' );
				if ( '' === $pid || ! empty( $row['is_draft'] ) || self::is_derived_chairman_slot( (string) ( $row['part_type'] ?? '' ), $role ) ) {
					continue;
				}
				$events[] = array(
					'recipientId'    => $pid,
					'kind'           => 'assignment_removed',
					'category'       => 'midweek_part',
					'label'          => self::midweek_notification_label( $row, $role, self::normalize_classroom( $row['classroom'] ?? 'main' ) ),
					'occurrenceDate' => $dates['meeting'],
					'previousDate'   => null,
				);
			}
		}
		$support_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, role, is_draft FROM %i WHERE meeting_week_id = %s',
				Tables::name( 'support_assignments' ),
				$week_id
			),
			ARRAY_A
		);
		if ( is_array( $support_rows ) ) {
			foreach ( $support_rows as $srow ) {
				$pid  = (string) ( $srow['participant_id'] ?? '' );
				$role = (string) ( $srow['role'] ?? '' );
				$date = self::support_date_for_role( $dates, $role );
				if ( '' === $pid || '' === $date || ! empty( $srow['is_draft'] ) ) {
					continue;
				}
				$def      = Support_Roles::definition( $role );
				$label    = is_array( $def ) && '' !== (string) ( $def['label'] ?? '' ) ? (string) $def['label'] : $role;
				$events[] = array(
					'recipientId'    => $pid,
					'kind'           => 'assignment_removed',
					'category'       => 'support_duty',
					'label'          => $label,
					'occurrenceDate' => $date,
					'previousDate'   => null,
				);
			}
		}
		return $events;
	}

	/**
	 * Collect move notifications when a meeting week's operational dates change.
	 * Nobody is told of a name that waits to be published.
	 *
	 * @param string                                              $week_id   Meeting-week identifier.
	 * @param array{meeting:string,weekend:string,cancelled:bool} $old_dates Dates before update.
	 * @param array{meeting:string,weekend:string,cancelled:bool} $new_dates Dates after update.
	 * @return list<array<string,mixed>>
	 */
	private static function week_notification_events_for_move( string $week_id, array $old_dates, array $new_dates ): array {
		global $wpdb;
		if ( $old_dates['cancelled'] || $new_dates['cancelled'] ) {
			return array();
		}
		$midweek_moved = '' !== $old_dates['meeting'] && '' !== $new_dates['meeting'] && $old_dates['meeting'] !== $new_dates['meeting'];
		$weekend_moved = '' !== $old_dates['weekend'] && '' !== $new_dates['weekend'] && $old_dates['weekend'] !== $new_dates['weekend'];
		if ( ! $midweek_moved && ! $weekend_moved ) {
			return array();
		}
		$events = array();
		if ( $midweek_moved ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.participant_id, a.role, a.classroom, a.is_draft, mp.part_type, mp.title
					 FROM %i a
					 INNER JOIN %i mp ON mp.id = a.meeting_part_id
					 WHERE mp.meeting_week_id = %s',
					Tables::name( 'assignments' ),
					Tables::name( 'meeting_parts' ),
					$week_id
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$pid  = (string) ( $row['participant_id'] ?? '' );
					$role = (string) ( $row['role'] ?? '' );
					if ( '' === $pid || ! empty( $row['is_draft'] ) || self::is_derived_chairman_slot( (string) ( $row['part_type'] ?? '' ), $role ) ) {
						continue;
					}
					$events[] = array(
						'recipientId'    => $pid,
						'kind'           => 'assignment_moved',
						'category'       => 'midweek_part',
						'label'          => self::midweek_notification_label( $row, $role, self::normalize_classroom( $row['classroom'] ?? 'main' ) ),
						'occurrenceDate' => $new_dates['meeting'],
						'previousDate'   => $old_dates['meeting'],
					);
				}
			}
		}
		$support_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, role, is_draft FROM %i WHERE meeting_week_id = %s',
				Tables::name( 'support_assignments' ),
				$week_id
			),
			ARRAY_A
		);
		if ( is_array( $support_rows ) ) {
			foreach ( $support_rows as $srow ) {
				$pid  = (string) ( $srow['participant_id'] ?? '' );
				$role = (string) ( $srow['role'] ?? '' );
				if ( '' === $pid || ! empty( $srow['is_draft'] ) ) {
					continue;
				}
				$from_date = self::support_date_for_role( $old_dates, $role );
				$to_date   = self::support_date_for_role( $new_dates, $role );
				if ( '' === $from_date || '' === $to_date || $from_date === $to_date ) {
					continue;
				}
				$def      = Support_Roles::definition( $role );
				$label    = is_array( $def ) && '' !== (string) ( $def['label'] ?? '' ) ? (string) $def['label'] : $role;
				$events[] = array(
					'recipientId'    => $pid,
					'kind'           => 'assignment_moved',
					'category'       => 'support_duty',
					'label'          => $label,
					'occurrenceDate' => $to_date,
					'previousDate'   => $from_date,
				);
			}
		}
		return $events;
	}

	/**
	 * Diff two schedule states (week or month) into assignment_removed / assignment_assigned events.
	 * A name that waits to be published counts as no name in both.
	 *
	 * @param array<string,mixed> $before State before write.
	 * @param array<string,mixed> $after  State after write.
	 * @return list<array<string,mixed>>
	 */
	private static function diff_schedule_notification_events( array $before, array $after ): array {
		$parts_by_id = array();
		foreach ( $before['parts'] ?? array() as $part ) {
			$parts_by_id[ (string) $part['id'] ] = $part;
		}
		foreach ( $after['parts'] ?? array() as $part ) {
			$parts_by_id[ (string) $part['id'] ] = $part;
		}
		$dates_by_week = array();
		foreach ( $after['weeks'] ?? ( $before['weeks'] ?? array() ) as $week ) {
			$dates_by_week[ (string) $week['id'] ] = self::operational_week_dates( $week );
		}

		$index = static function ( array $state ) use ( $parts_by_id, $dates_by_week ): array {
			$map = array();
			foreach ( $state['assignments'] ?? array() as $row ) {
				$part_id   = (string) ( $row['meeting_part_id'] ?? '' );
				$classroom = (string) ( $row['classroom'] ?? 'main' );
				$role      = (string) ( $row['role'] ?? '' );
				$pid       = (string) ( $row['participant_id'] ?? '' );
				$part      = $parts_by_id[ $part_id ] ?? null;
				if ( '' === $pid || ! empty( $row['is_draft'] ) || ! is_array( $part ) || self::is_derived_chairman_slot( (string) ( $part['part_type'] ?? '' ), $role ) ) {
					continue;
				}
				$week_id = (string) ( $part['meeting_week_id'] ?? '' );
				$dates   = $dates_by_week[ $week_id ] ?? array(
					'meeting'   => '',
					'cancelled' => false,
				);
				if ( ! empty( $dates['cancelled'] ) || '' === (string) ( $dates['meeting'] ?? '' ) ) {
					continue;
				}
				$map[ $part_id . '|' . $classroom . '|' . $role ] = array(
					'participantId' => $pid,
					'label'         => self::midweek_notification_label( $part, $role, $classroom ),
					'date'          => (string) $dates['meeting'],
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
					'category'       => 'midweek_part',
					'label'          => $old['label'],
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
					'category'       => 'midweek_part',
					'label'          => $new['label'],
					'occurrenceDate' => $new['date'],
					'previousDate'   => null,
				);
			}
		}
		return $events;
	}
}
