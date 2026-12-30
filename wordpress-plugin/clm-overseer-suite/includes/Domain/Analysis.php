<?php
/**
 * Privacy-bounded analysis for the current overseer's groups.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/** Produces aggregate-only operational analysis within explicit group scope. */
final class Analysis {
	/**
	 * Build an aggregate summary for an authorized rolling window.
	 *
	 * @param int $window_months Number of months to include.
	 * @return array<string,mixed> Aggregate analysis projection.
	 * @throws Domain_Error When the bounded assignment result is too large.
	 * @throws \RuntimeException When an analysis query fails.
	 */
	public static function summary( int $window_months = 6 ): array {
		global $wpdb;
		Security::require_cap( 'clm_access_console' );
		$window_months = Input::integer( $window_months, 1, 24, 'windowMonths' );
		$now           = current_datetime();
		$today         = $now->format( 'Y-m-d' );
		$cutoff        = $now->modify( '-' . $window_months . ' months' )->format( 'Y-m-d' );
		$cutoff_year   = (int) substr( $cutoff, 0, 4 );
		$cutoff_month  = (int) substr( $cutoff, 5, 2 );
		$groups        = Security::current_user_groups();
		if ( ! $groups ) {
			return array(
				'windowMonths'      => $window_months,
				'windowStart'       => $cutoff,
				'windowEnd'         => $today,
				'groups'            => array(),
				'participants'      => array(),
				'assignments'       => array(),
				'fieldService'      => array(),
				'emergencyCoverage' => array(),
			);
		}
		foreach ( $groups as $id ) {
			Security::require_group( $id, 'clm_view_group_members' );
		}
		$in           = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$participants = Tables::name( 'participants' );
		$groups_table = Tables::name( 'groups' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
		Db::clear_error();
		// "active" counts current participants: active and not past the last day
		// (the leave date is inclusive, in site time).
		$group_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, g.public_id, g.label, COUNT(p.id) total,
			 SUM(CASE WHEN p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) THEN 1 ELSE 0 END) active,
			 SUM(CASE WHEN p.is_elder = 1 THEN 1 ELSE 0 END) elders,
			 SUM(CASE WHEN p.is_ministerial_servant = 1 THEN 1 ELSE 0 END) ministerial_servants
				 FROM %i g LEFT JOIN %i p ON p.group_id = g.id
				 WHERE g.deleted_at IS NULL AND g.id IN ({$in}) GROUP BY g.id ORDER BY g.display_order,g.id",
				$today,
				$groups_table,
				$participants,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $group_rows ) ) {
			throw new \RuntimeException( 'Analysis groups could not be read.' );
		}
		$a     = Tables::name( 'assignments' );
		$parts = Tables::name( 'meeting_parts' );
		$weeks = Tables::name( 'meeting_weeks' );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
		$participant_rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				"SELECT id participant_id,group_id,first_name,last_name,gender,is_elder,is_ministerial_servant,
				 active,recommendation_percentage,is_excluded_from_meeting_parts,join_date,leave_date,created_at
				 FROM %i WHERE group_id IN ({$in}) ORDER BY last_name,first_name,id LIMIT 2001",
				$participants,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'Analysis participants could not be read.' );
		}
		if ( count( $participant_rows ) > 2000 ) {
			throw new Domain_Error( 'The selected analysis scope contains too many participants.', 409, 'analysis_scope_too_large' );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
		Db::clear_error();
		$assignment_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id,a.group_id assignment_group_id,a.participant_id,a.role,mp.part_type,mp.section,w.id meeting_week_id,w.week_date,w.month,w.year,
				 p.group_id participant_current_group_id,p.first_name,p.last_name,p.gender,p.is_elder,p.is_ministerial_servant,
				 p.active,p.recommendation_percentage,p.is_excluded_from_meeting_parts,p.join_date,p.leave_date,p.created_at
				 FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 INNER JOIN %i w ON w.id = mp.meeting_week_id
				 INNER JOIN %i p ON p.id = a.participant_id
				 WHERE a.group_id IN ({$in}) AND w.year BETWEEN %d AND %d
				 ORDER BY w.year,w.month,w.id,a.id LIMIT 50001",
				$a,
				$parts,
				$weeks,
				$participants,
				...array_merge( $groups, array( (int) substr( $cutoff, 0, 4 ) - 1, (int) substr( $today, 0, 4 ) + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $assignment_rows ) ) {
			throw new \RuntimeException( 'Analysis assignments could not be read.' );
		}
		if ( count( $assignment_rows ) > 50000 ) {
			throw new Domain_Error( 'The selected analysis window contains too many assignments.', 409, 'analysis_window_too_large' );
		}
		$frequency_rows = self::assignment_frequency_rows( $participant_rows, $assignment_rows, $cutoff, $today );
		if ( count( $frequency_rows ) > 2000 ) {
			throw new Domain_Error( 'The selected analysis scope contains too many participant histories.', 409, 'analysis_scope_too_large' );
		}
		$frequency = self::participant_usage_rows(
			$frequency_rows,
			$cutoff,
			$today
		);
		$fs        = array();
		if ( Security::can( 'clm_manage_field_service' ) ) {
			$reports = Tables::name( 'field_service_reports' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
			Db::clear_error();
			$fs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT group_id, COUNT(*) reports, SUM(ministry) ministry_yes, SUM(bible_studies) bible_studies,
				 SUM(COALESCE(hours,0)) hours, SUM(pioneer_aux) pioneer_aux
				 FROM %i
				 WHERE group_id IN ({$in})
				   AND (year > %d OR (year = %d AND month >= %d))
				 GROUP BY group_id",
					$reports,
					...array_merge( $groups, array( $cutoff_year, $cutoff_year, $cutoff_month ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $fs ) ) {
				throw new \RuntimeException( 'Field-service analysis could not be read.' );
			}
		}
		$emergency        = array();
		$emergency_groups = array();
		foreach ( $groups as $group_id ) {
			if ( Security::can_group( $group_id, 'clm_view_emergency' ) ) {
				$emergency_groups[] = $group_id;
			}
		}
		if ( array() !== $emergency_groups ) {
			$emergency_in = implode( ',', array_fill( 0, count( $emergency_groups ), '%d' ) );
			$family_table = Tables::name( 'emergency_families' );
			$record_table = Tables::name( 'emergency_records' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $emergency_in is generated solely from %d tokens and values remain prepare arguments.
			Db::clear_error();
			$family_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN ({$emergency_in}) GROUP BY group_id",
					$family_table,
					...$emergency_groups
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $family_rows ) ) {
				throw new \RuntimeException( 'Emergency-family analysis could not be read.' );
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $emergency_in is generated solely from %d tokens and values remain prepare arguments.
			Db::clear_error();
			$record_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN ({$emergency_in}) GROUP BY group_id",
					$record_table,
					...$emergency_groups
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $record_rows ) ) {
				throw new \RuntimeException( 'Emergency-record analysis could not be read.' );
			}
			$family_counts = array();
			foreach ( $family_rows as $row ) {
				$family_counts[ (int) $row['group_id'] ] = (int) $row['total'];
			}
			$record_counts = array();
			foreach ( $record_rows as $row ) {
				$record_counts[ (int) $row['group_id'] ] = (int) $row['total'];
			}
			foreach ( $emergency_groups as $group_id ) {
				$emergency[ $group_id ] = array(
					'families' => $family_counts[ $group_id ] ?? 0,
					'records'  => $record_counts[ $group_id ] ?? 0,
				);
			}
		}
		return array(
			'windowMonths'      => $window_months,
			'windowStart'       => $cutoff,
			'windowEnd'         => $today,
			'groups'            => array_map(
				static fn( array $r ): array => array(
					'id'                  => (int) $r['id'],
					'publicId'            => $r['public_id'],
					'label'               => $r['label'],
					'total'               => (int) $r['total'],
					'active'              => (int) $r['active'],
					'elders'              => (int) $r['elders'],
					'ministerialServants' => (int) $r['ministerial_servants'],
				),
				$group_rows
			),
			'participants'      => array_map(
				static fn( array $r ): array => array(
					'id'                   => $r['participant_id'],
					'groupId'              => (int) $r['group_id'],
					'isCurrentGroupMember' => ! empty( $r['is_current_group_member'] ),
					'firstName'            => $r['first_name'],
					'lastName'             => $r['last_name'],
					'gender'               => $r['gender'],
					'isElder'              => (bool) $r['is_elder'],
					'isMinisterialServant' => (bool) $r['is_ministerial_servant'],
					'total'                => (int) $r['total'],
					'bySection'            => array(
						'treasures' => (int) $r['treasures'],
						'ministry'  => (int) $r['ministry'],
						'living'    => (int) $r['living'],
					),
					'lastAssignedAt'       => $r['last_assigned_at'],
					'usage'                => array(
						'status'     => (string) $r['usage_status'],
						'reason'     => $r['usage_reason'],
						'observed'   => (int) $r['usage_total'],
						'expected'   => $r['usage_expected'],
						'difference' => $r['usage_difference'],
					),
				),
				$frequency
			),
			'fieldService'      => array_map(
				static fn( array $r ): array => array(
					'groupId'      => (int) $r['group_id'],
					'reports'      => (int) $r['reports'],
					'ministryYes'  => (int) $r['ministry_yes'],
					'bibleStudies' => (int) $r['bible_studies'],
					'hours'        => (float) $r['hours'],
					'pioneerAux'   => (int) $r['pioneer_aux'],
				),
				$fs
			),
			'emergencyCoverage' => $emergency,
		);
	}

	/**
	 * Aggregate assignment frequency using resolved meeting dates.
	 *
	 * Assignment creation time describes when an overseer edited the schedule,
	 * not when the assignment is worked. Future prepared schedules are therefore
	 * excluded, and malformed week labels fail closed instead of entering a window.
	 *
	 * @param array<int,array<string,mixed>> $participants Participant projections.
	 * @param array<int,array<string,mixed>> $assignments  Assignment/week projections.
	 * @param string                         $cutoff       Inclusive ISO window start.
	 * @param string                         $today        Inclusive ISO window end.
	 * @return list<array<string,mixed>> Aggregated participant frequency rows.
	 */
	private static function assignment_frequency_rows( array $participants, array $assignments, string $cutoff, string $today ): array {
		$frequency                = array();
		$participant_defaults     = array();
		$participant_default_keys = array();
		foreach ( $participants as $participant ) {
			$id       = (string) ( $participant['participant_id'] ?? '' );
			$group_id = (int) ( $participant['group_id'] ?? 0 );
			if ( '' === $id || $group_id <= 0 ) {
				continue;
			}
			$key                             = self::assignment_owner_key( $group_id, $id );
			$participant_defaults[ $id ]     = $participant;
			$participant_default_keys[ $id ] = $key;
			$frequency[ $key ]               = self::frequency_seed( $participant, $group_id, true );
		}

		$assignment_frequency_keys = array();
		$assignment_group_ids      = array();
		foreach ( $assignments as $assignment_index => $assignment ) {
			$participant_id = (string) ( $assignment['participant_id'] ?? '' );
			if ( '' === $participant_id ) {
				continue;
			}
			$owner_group_id = (int) ( $assignment['assignment_group_id'] ?? $assignment['group_id'] ?? 0 );
			if ( $owner_group_id <= 0 ) {
				$default_key = $participant_default_keys[ $participant_id ] ?? null;
				if ( ! is_string( $default_key ) || ! isset( $frequency[ $default_key ] ) ) {
					continue;
				}
				$owner_group_id = (int) $frequency[ $default_key ]['group_id'];
			}
			$key = self::assignment_owner_key( $owner_group_id, $participant_id );
			if ( ! isset( $frequency[ $key ] ) ) {
				$projection        = array_merge( $participant_defaults[ $participant_id ] ?? array(), $assignment );
				$current_group_id  = (int) ( $assignment['participant_current_group_id'] ?? $participant_defaults[ $participant_id ]['group_id'] ?? 0 );
				$frequency[ $key ] = self::frequency_seed( $projection, $owner_group_id, $current_group_id === $owner_group_id );
			}
			$assignment_frequency_keys[ $assignment_index ] = $key;
			$assignment_group_ids[ $assignment_index ]      = $owner_group_id;
		}

		$chairman_candidates = array();
		foreach ( $assignments as $assignment_index => $assignment ) {
			$week_id  = (string) ( $assignment['meeting_week_id'] ?? '' );
			$group_id = $assignment_group_ids[ $assignment_index ] ?? 0;
			if ( '' !== $week_id && $group_id > 0 && 'chairman' === (string) ( $assignment['part_type'] ?? '' ) && 'chairman' === (string) ( $assignment['role'] ?? '' ) ) {
				$scope_key = self::assignment_owner_key( $group_id, $week_id );
				$chairman_candidates[ $scope_key ][ (string) ( $assignment['participant_id'] ?? '' ) ] = true;
			}
		}
		$chairmen = array();
		foreach ( $chairman_candidates as $scope_key => $candidates ) {
			$candidate_ids = array_values( array_filter( array_keys( $candidates ), static fn( string $id ): bool => '' !== $id ) );
			if ( 1 === count( $candidate_ids ) ) {
				$chairmen[ $scope_key ] = $candidate_ids[0];
			}
		}

		$nominal_dates        = array();
		$assignment_week_keys = array();
		foreach ( $assignments as $assignment_index => $assignment ) {
			$week_id = (string) ( $assignment['meeting_week_id'] ?? '' );
			$dates   = Support_Digests::resolved_dates( $assignment );
			if ( null === $dates ) {
				continue;
			}
			$key                                       = '' === $week_id ? 'assignment-' . $assignment_index : $week_id;
			$assignment_week_keys[ $assignment_index ] = $key;
			$nominal_dates[ $key ]                     = $dates;
		}
		$meeting_dates       = array();
		$circuit_visit_weeks = array();
		foreach ( array_chunk( $nominal_dates, 1000, true ) as $date_chunk ) {
			foreach ( Support_Digests::operational_week_states( $date_chunk ) as $week_id => $calendar ) {
				if ( null !== $calendar['effectiveMeeting'] ) {
					$meeting_dates[ $week_id ] = $calendar['effectiveMeeting'];
				}
				if ( true === ( $calendar['circuitVisit'] ?? false ) ) {
					$circuit_visit_weeks[ $week_id ] = true;
				}
			}
		}

		foreach ( $assignments as $assignment_index => $assignment ) {
			$participant_id = (string) ( $assignment['participant_id'] ?? '' );
			$frequency_key  = $assignment_frequency_keys[ $assignment_index ] ?? '';
			if ( '' === $frequency_key || ! isset( $frequency[ $frequency_key ] ) ) {
				continue;
			}
			$assignment_week_key = $assignment_week_keys[ $assignment_index ] ?? '';
			$meeting_date        = $meeting_dates[ $assignment_week_key ] ?? null;
			if ( ! is_string( $meeting_date ) || $meeting_date < $cutoff || $meeting_date > $today ) {
				continue;
			}
			if (
				isset( $circuit_visit_weeks[ $assignment_week_key ] )
				&& 'cbs' === (string) ( $assignment['part_type'] ?? '' )
			) {
				continue;
			}
			$week_id   = (string) ( $assignment['meeting_week_id'] ?? '' );
			$scope_key = self::assignment_owner_key( (int) ( $assignment_group_ids[ $assignment_index ] ?? 0 ), $week_id );
			if (
				'chairman' === (string) ( $assignment['role'] ?? '' )
				&& in_array( (string) ( $assignment['part_type'] ?? '' ), Schedule::CHAIRMAN_DERIVED_TYPES, true )
				&& ( $chairmen[ $scope_key ] ?? null ) === $participant_id
			) {
				continue;
			}
			++$frequency[ $frequency_key ]['total'];
			$usage_start = self::participant_usage_start_date( $frequency[ $frequency_key ] );
			$usage_end   = self::normalized_iso_date( $frequency[ $frequency_key ]['leave_date'] ?? null );
			if (
				( null === $usage_start || $meeting_date >= $usage_start )
				&& ( null === $usage_end || $meeting_date <= $usage_end )
			) {
				++$frequency[ $frequency_key ]['usage_total'];
			}
			$section = (string) ( $assignment['section'] ?? '' );
			if ( in_array( $section, array( 'treasures', 'ministry', 'living' ), true ) ) {
				++$frequency[ $frequency_key ][ $section ];
			}
			if ( null === $frequency[ $frequency_key ]['last_assigned_at'] || $meeting_date > $frequency[ $frequency_key ]['last_assigned_at'] ) {
				$frequency[ $frequency_key ]['last_assigned_at'] = $meeting_date;
			}
		}

		$frequency = array_values( $frequency );
		usort(
			$frequency,
			static function ( array $a, array $b ): int {
				$total = (int) $b['total'] <=> (int) $a['total'];
				if ( 0 !== $total ) {
					return $total;
				}
				$name = strcasecmp( (string) $a['last_name'] . "\0" . (string) $a['first_name'], (string) $b['last_name'] . "\0" . (string) $b['first_name'] );
				if ( 0 !== $name ) {
					return $name;
				}
				$id = strcmp( (string) $a['participant_id'], (string) $b['participant_id'] );
				return 0 !== $id ? $id : (int) $a['group_id'] <=> (int) $b['group_id'];
			}
		);
		return $frequency;
	}

	/**
	 * Build an owner-qualified key without exposing it in the response.
	 *
	 * @param int    $group_id  Historical assignment owner.
	 * @param string $record_id Participant or meeting-week identifier.
	 */
	private static function assignment_owner_key( int $group_id, string $record_id ): string {
		return $group_id . "\0" . $record_id;
	}

	/**
	 * Seed one current or historical assignment-owner projection.
	 *
	 * @param array<string,mixed> $projection             Participant metadata.
	 * @param int                 $group_id               Historical assignment owner.
	 * @param bool                $is_current_group_member Whether this is also current membership.
	 * @return array<string,mixed>
	 */
	private static function frequency_seed( array $projection, int $group_id, bool $is_current_group_member ): array {
		return array(
			'participant_id'                 => (string) ( $projection['participant_id'] ?? '' ),
			'group_id'                       => $group_id,
			'first_name'                     => (string) ( $projection['first_name'] ?? '' ),
			'last_name'                      => (string) ( $projection['last_name'] ?? '' ),
			// Current appointment, gender, eligibility, and membership dates are not
			// historically versioned. Do not disclose or mislabel those current-group
			// attributes in a projection retained solely by an earlier group owner.
			'gender'                         => $is_current_group_member ? (string) ( $projection['gender'] ?? '' ) : '',
			'is_elder'                       => $is_current_group_member && ! empty( $projection['is_elder'] ),
			'is_ministerial_servant'         => $is_current_group_member && ! empty( $projection['is_ministerial_servant'] ),
			'active'                         => $is_current_group_member && ! empty( $projection['active'] ),
			'is_current_group_member'        => $is_current_group_member,
			'recommendation_percentage'      => $is_current_group_member ? (int) ( $projection['recommendation_percentage'] ?? 100 ) : 0,
			'is_excluded_from_meeting_parts' => $is_current_group_member && ! empty( $projection['is_excluded_from_meeting_parts'] ),
			'join_date'                      => $is_current_group_member ? ( $projection['join_date'] ?? null ) : null,
			'leave_date'                     => $is_current_group_member ? ( $projection['leave_date'] ?? null ) : null,
			'created_at'                     => $is_current_group_member ? ( $projection['created_at'] ?? null ) : null,
			'total'                          => 0,
			'usage_total'                    => 0,
			'treasures'                      => 0,
			'ministry'                       => 0,
			'living'                         => 0,
			'last_assigned_at'               => null,
		);
	}

	/**
	 * Add a conservative current-share comparison to participant rows.
	 *
	 * This deliberately does not call the result "overused" or "underused":
	 * eligibility, availability, and participant settings are not historically
	 * versioned. The signal only identifies totals worth reviewing.
	 *
	 * @param list<array<string,mixed>> $participants Aggregated participant rows.
	 * @param string                    $cutoff       Inclusive ISO window start.
	 * @param string                    $today        Inclusive ISO window end.
	 * @return list<array<string,mixed>> Rows with usage comparison fields.
	 */
	private static function participant_usage_rows( array $participants, string $cutoff, string $today ): array {
		$window_start = self::iso_day( $cutoff );
		$window_end   = self::iso_day( $today );
		$cohorts      = array();

		foreach ( $participants as $index => $participant ) {
			$participants[ $index ]['usage_status']     = 'not-assessed';
			$participants[ $index ]['usage_reason']     = null;
			$participants[ $index ]['usage_expected']   = null;
			$participants[ $index ]['usage_difference'] = null;

			$reason = self::participant_usage_reason( $participant );
			if ( null !== $reason ) {
				$participants[ $index ]['usage_reason'] = $reason;
				continue;
			}
			$usage_start = self::participant_usage_start_date( $participant );
			$leave_raw   = trim( (string) ( $participant['leave_date'] ?? '' ) );
			$usage_end   = self::normalized_iso_date( $leave_raw );
			if ( null === $window_start || null === $window_end || $window_end < $window_start ) {
				$participants[ $index ]['usage_reason'] = 'Analysis window is unavailable';
				continue;
			}
			if ( null === $usage_start ) {
				$participants[ $index ]['usage_reason'] = 'Membership start is unknown';
				continue;
			}
			if ( '' !== $leave_raw && null === $usage_end ) {
				$participants[ $index ]['usage_reason'] = 'Membership dates are invalid';
				continue;
			}

			$active_start = max( $window_start, (int) self::iso_day( $usage_start ) );
			$active_end   = null === $usage_end ? $window_end : min( $window_end, (int) self::iso_day( $usage_end ) );
			$window_days  = $window_end - $window_start + 1;
			$active_days  = max( 0, $active_end - $active_start + 1 );
			if ( $active_days < 56 ) {
				$participants[ $index ]['usage_reason'] = 'Less than 8 weeks in window';
				continue;
			}

			$appointment              = ! empty( $participant['is_elder'] )
				? 'elder'
				: ( ! empty( $participant['is_ministerial_servant'] ) ? 'ministerial-servant' : 'unappointed' );
			$gender                   = strtoupper( trim( (string) ( $participant['gender'] ?? 'unknown' ) ) );
			$cohort_key               = $appointment . ':' . ( '' === $gender ? 'UNKNOWN' : $gender );
			$cohorts[ $cohort_key ][] = array(
				'index'    => $index,
				'fraction' => min( 1.0, $active_days / $window_days ),
			);
		}

		foreach ( $cohorts as $cohort ) {
			$total_assignments = 0;
			$total_weight      = 0.0;
			foreach ( $cohort as $item ) {
				$participant        = $participants[ $item['index'] ];
				$total_assignments += max( 0, (int) ( $participant['usage_total'] ?? 0 ) );
				$total_weight      += max( 0, min( 100, (int) ( $participant['recommendation_percentage'] ?? 100 ) ) ) * $item['fraction'];
			}
			$minimum_assignments = max( 6, 2 * count( $cohort ) );
			if ( count( $cohort ) < 3 || $total_assignments < $minimum_assignments || $total_weight <= 0.0 ) {
				$reason = count( $cohort ) < 3 ? 'Needs at least 3 comparable people' : 'Not enough assignment history';
				foreach ( $cohort as $item ) {
					$participants[ $item['index'] ]['usage_reason'] = $reason;
				}
				continue;
			}

			foreach ( $cohort as $item ) {
				$index      = $item['index'];
				$total      = max( 0, (int) ( $participants[ $index ]['usage_total'] ?? 0 ) );
				$percentage = max( 0, min( 100, (int) ( $participants[ $index ]['recommendation_percentage'] ?? 100 ) ) );
				$weight     = $percentage * $item['fraction'];
				$expected   = $total_assignments * $weight / $total_weight;
				$difference = $total - $expected;
				$threshold  = max( 2.0, $expected * 0.25 );
				$epsilon    = max( 1.0, abs( $expected ), abs( $difference ) ) * 1.0e-9;
				$status     = $difference + $epsilon >= $threshold
					? 'above-share'
					: ( $difference - $epsilon <= -$threshold ? 'below-share' : 'within-share' );

				$participants[ $index ]['usage_status']     = $status;
				$participants[ $index ]['usage_reason']     = null;
				$participants[ $index ]['usage_expected']   = $expected;
				$participants[ $index ]['usage_difference'] = $difference;
			}
		}

		return $participants;
	}

	/**
	 * Explain why a participant cannot receive a current-share comparison.
	 *
	 * @param array<string,mixed> $participant Participant analysis row.
	 */
	private static function participant_usage_reason( array $participant ): ?string {
		if ( array_key_exists( 'is_current_group_member', $participant ) && empty( $participant['is_current_group_member'] ) ) {
			return 'Historical group ownership';
		}
		if ( empty( $participant['active'] ) ) {
			return 'Inactive';
		}
		if ( ! empty( $participant['is_excluded_from_meeting_parts'] ) ) {
			return 'Excluded from meeting parts';
		}
		if ( (int) ( $participant['recommendation_percentage'] ?? 100 ) <= 0 ) {
			return '0% auto-assignment';
		}
		return null;
	}

	/**
	 * Resolve the recorded date from which usage can be compared.
	 *
	 * @param array<string,mixed> $participant Participant analysis row.
	 */
	private static function participant_usage_start_date( array $participant ): ?string {
		$join_date = trim( (string) ( $participant['join_date'] ?? '' ) );
		if ( '' !== $join_date ) {
			return self::normalized_iso_date( $join_date );
		}
		$created_at = trim( (string) ( $participant['created_at'] ?? '' ) );
		return self::normalized_iso_date( substr( $created_at, 0, 10 ) );
	}

	/**
	 * Return a valid ISO date without normalizing malformed calendar dates.
	 *
	 * @param mixed $value Candidate date value.
	 */
	private static function normalized_iso_date( mixed $value ): ?string {
		$date = trim( (string) $value );
		return null === self::iso_day( $date ) ? null : $date;
	}

	/**
	 * Convert a valid ISO date to an integer UTC day.
	 *
	 * @param mixed $value Candidate date value.
	 */
	private static function iso_day( mixed $value ): ?int {
		$date = trim( (string) $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if (
			false === $parsed
			|| ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) )
			|| $parsed->format( 'Y-m-d' ) !== $date
		) {
			return null;
		}
		return intdiv( $parsed->getTimestamp(), 86400 );
	}
}
