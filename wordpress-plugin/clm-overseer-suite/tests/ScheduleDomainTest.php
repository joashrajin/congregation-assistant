<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Analysis;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Support_Digests;
use PHPUnit\Framework\TestCase;

final class ScheduleReadWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<array<int,array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<array<int,array<string,mixed>>> */
	public array $event_result_sets = array();
	/** @var list<array<string,mixed>> */
	public array $meeting_week_rows = array();
	/** @var list<array<string,mixed>|null> */
	public array $row_sets = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<int,mixed>> */
	public array $prepared_args  = array();
	public mixed $var_result     = null;
	public int $fail_result_call = 0;
	public int $fail_event_result_call = 0;
	public int $fail_query_call  = 0;
	private int $result_calls    = 0;
	private int $event_result_calls = 0;
	private int $query_calls     = 0;

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args[] = $args;
		return $query;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		return $this->var_result;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		return array_shift( $this->row_sets );
	}

	/** @return array<int,array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, 'SELECT id,type,label,start_date,end_date' ) ) {
			++$this->event_result_calls;
			if ( $this->event_result_calls === $this->fail_event_result_call ) {
				$this->last_error = 'forced congregation-event read failure';
				return null;
			}
			return array_shift( $this->event_result_sets ) ?? array();
		}
		if (
			str_contains( $query, 'SELECT id,week_date,month,year FROM' )
			&& str_contains( $query, 'ORDER BY year,month,id LIMIT 3001' )
			&& ! str_contains( $query, 'WHERE' )
		) {
			return $this->meeting_week_rows;
		}
		++$this->result_calls;
		if ( $this->result_calls === $this->fail_result_call ) {
			$this->last_error = 'forced schedule read failure';
			return null;
		}
		$rows = array_shift( $this->result_sets ) ?? array();
		if ( str_contains( $query, 'SELECT id,week_date,month,year FROM' ) && str_contains( $query, 'WHERE year BETWEEN' ) ) {
			$this->meeting_week_rows = $rows;
		}
		return $rows;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		++$this->query_calls;
		if ( $this->query_calls === $this->fail_query_call ) {
			$this->last_error = 'forced schedule write failure';
			return false;
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int {
		unset( $formats );
		$this->inserts[] = compact( 'table', 'data' );
		return 1;
	}

	/**
	 * @param array<string,mixed> $data  Updated values.
	 * @param array<string,mixed> $where Row selector.
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = compact( 'table', 'data', 'where' );
		return 1;
	}
}

final class ScheduleDomainTest extends TestCase {
	public function test_schedule_period_uses_the_resolved_monday_across_month_and_year_boundaries(): void {
		self::assertSame(
			array(
				'key'     => '2026-08',
				'month'   => 8,
				'year'    => 2026,
				'start'   => '2026-08-31',
				'end'     => '2026-09-06',
				'meeting' => '2026-09-03',
				'weekend' => '2026-09-06',
				'sunday'  => '2026-09-06',
			),
			Schedule_Period::for_week(
				array(
					'week_date' => 'SEPTEMBER 3',
					'month'     => 9,
					'year'      => 2026,
				)
			)
		);
		self::assertSame(
			'2025-12',
			Schedule_Period::for_week(
				array(
					'weekDate' => 'JANUARY 1',
					'month'    => 1,
					'year'     => 2026,
				)
			)['key']
		);
		self::assertSame(
			array(
				'min' => 2024,
				'max' => 2026,
			),
			Schedule_Period::storage_year_window( 2025 )
		);
	}

	public function test_week_storage_normalizes_to_thursday_and_rejects_out_of_range_boundaries(): void {
		$normalize = new ReflectionMethod( Schedule::class, 'normalize_week_storage_period' );
		$week      = $normalize->invoke(
			null,
			array(
				'week_date' => 'JANUARY 1',
				'month'     => 12,
				'year'      => 2025,
			)
		);

		self::assertIsArray( $week );
		self::assertSame( 1, $week['month'] );
		self::assertSame( 2026, $week['year'] );

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'outside the supported year range' );
		$normalize->invoke(
			null,
			array(
				'week_date' => 'JANUARY 1',
				'month'     => 12,
				'year'      => 2200,
			)
		);
	}

	public function test_month_state_tokens_are_order_independent_and_track_logical_changes(): void {
		$weeks       = array(
			array(
				'id'            => 'week-b',
				'week_date'     => 'JULY 13-19',
				'bible_reading' => 'JEREMIAH 16-17',
				'month'         => 7,
				'year'          => 2026,
			),
			array(
				'id'            => 'week-a',
				'week_date'     => 'JULY 6-12',
				'bible_reading' => 'JEREMIAH 13-15',
				'month'         => 7,
				'year'          => 2026,
			),
		);
		$parts       = array(
			array(
				'id'                  => 'part-b',
				'meeting_week_id'     => 'week-b',
				'section'             => 'ministry',
				'part_number'         => 8,
				'title'               => 'Following Up',
				'duration'            => 4,
				'part_type'           => 'followUp',
				'requires_assistant'  => 1,
				'min_rating'          => 1,
				'song_number'         => null,
				'delegated'           => 0,
				'start_time_override' => null,
				'is_placeholder'      => 0,
			),
			array(
				'id'                  => 'part-a',
				'meeting_week_id'     => 'week-a',
				'section'             => 'treasures',
				'part_number'         => 3,
				'title'               => 'Bible Reading',
				'duration'            => 4,
				'part_type'           => 'bibleReading',
				'requires_assistant'  => 0,
				'min_rating'          => 1,
				'song_number'         => null,
				'delegated'           => 0,
				'start_time_override' => null,
				'is_placeholder'      => 0,
			),
		);
		$assignments = array(
			array(
				'id'              => 'assignment-b',
				'meeting_part_id' => 'part-b',
				'participant_id'  => 'person-b',
				'group_id'        => 2,
				'role'            => 'student',
				'created_at'      => '2026-01-01 00:00:00',
			),
			array(
				'id'              => 'assignment-a',
				'meeting_part_id' => 'part-a',
				'participant_id'  => 'person-a',
				'group_id'        => 1,
				'role'            => 'student',
				'created_at'      => '2026-01-02 00:00:00',
			),
		);
		$method      = new ReflectionMethod( Schedule::class, 'month_state_hashes' );

		$original  = $method->invoke( null, $weeks, $parts, $assignments );
		$reordered = $method->invoke( null, array_reverse( $weeks ), array_reverse( $parts ), array_reverse( $assignments ) );
		self::assertSame( $original, $reordered );

		$new_row_identity          = $assignments;
		$new_row_identity[0]['id'] = 'fresh-opaque-id';
		self::assertSame( $original, $method->invoke( null, $weeks, $parts, $new_row_identity ) );

		$with_override                                          = $assignments;
		$with_override[0]['same_week_conflict_override']        = 1;
		$without_override                                       = $assignments;
		$without_override[0]['same_week_conflict_override']     = 0;
		$format_one_without_override                            = $method->invoke( null, $weeks, $parts, $without_override, false, false );
		$format_one_with_override                               = $method->invoke( null, $weeks, $parts, $with_override, false, false );
		$format_two_without_override                            = $method->invoke( null, $weeks, $parts, $without_override, true );
		$format_two_with_override                               = $method->invoke( null, $weeks, $parts, $with_override, true );
		self::assertSame( $format_one_without_override, $format_one_with_override );
		self::assertSame( $format_two_without_override['structureHash'], $format_two_with_override['structureHash'] );
		self::assertNotSame( $format_two_without_override['stateToken'], $format_two_with_override['stateToken'] );

		foreach (
			array(
				'created_by' => 41,
				'updated_at' => '2026-07-25 12:00:00',
			) as $field => $value
		) {
			$changed_metadata              = $assignments;
			$changed_metadata[0][ $field ] = $value;
			$changed_metadata_hashes       = $method->invoke( null, $weeks, $parts, $changed_metadata );
			self::assertSame( $original['structureHash'], $changed_metadata_hashes['structureHash'] );
			self::assertNotSame( $original['stateToken'], $changed_metadata_hashes['stateToken'] );
		}

		$changed_fairness_time                  = $assignments;
		$changed_fairness_time[0]['created_at'] = '2026-07-25 12:00:00';
		$changed_fairness_hashes                = $method->invoke( null, $weeks, $parts, $changed_fairness_time );
		self::assertSame( $original['structureHash'], $changed_fairness_hashes['structureHash'] );
		self::assertNotSame( $original['stateToken'], $changed_fairness_hashes['stateToken'] );

		$changed_person                      = $assignments;
		$changed_person[0]['participant_id'] = 'person-c';
		$changed_person_hashes               = $method->invoke( null, $weeks, $parts, $changed_person );
		self::assertSame( $original['structureHash'], $changed_person_hashes['structureHash'] );
		self::assertNotSame( $original['stateToken'], $changed_person_hashes['stateToken'] );

		$changed_part             = $parts;
		$changed_part[0]['title'] = 'Updated workbook title';
		$changed_part_hashes      = $method->invoke( null, $weeks, $changed_part, $assignments );
		self::assertNotSame( $original['structureHash'], $changed_part_hashes['structureHash'] );
		self::assertNotSame( $original['stateToken'], $changed_part_hashes['stateToken'] );
	}

	public function test_expected_month_token_is_strict_and_case_normalized(): void {
		$method = new ReflectionMethod( Schedule::class, 'expected_state_token' );
		self::assertSame( str_repeat( 'a', 64 ), $method->invoke( null, array( 'expectedToken' => str_repeat( 'A', 64 ) ) ) );

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'Invalid expectedToken.' );
		$method->invoke( null, array( 'expectedToken' => str_repeat( 'g', 64 ) ) );
	}

	public function test_revision_projection_does_not_expose_actor_identity(): void {
		$method = new ReflectionMethod( Schedule::class, 'shape_revision' );
		$shaped = $method->invoke(
			null,
			array(
				'id'                        => 'revision-a',
				'action'                    => 'before_reset',
				'assignment_count'          => 12,
				'created_by'                => 42,
				'created_at'                => '2026-07-25 12:00:00',
				'restored_from_revision_id' => null,
			)
		);

		self::assertArrayNotHasKey( 'createdBy', $shaped );
		self::assertSame(
			array( 'id', 'action', 'assignmentCount', 'createdAt', 'restoredFromRevisionId' ),
			array_keys( $shaped )
		);

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$start  = (int) strpos( $source, 'public static function month_revisions' );
		$end    = (int) strpos( $source, 'public static function week_revisions', $start );
		self::assertStringNotContainsString( 'created_by', substr( $source, $start, $end - $start ) );
	}

	public function test_week_helpers_resolve_true_chronological_neighbors(): void {
		$current    = array(
			'id'        => 'week-15',
			'week_date' => 'JUNE 15-21',
			'month'     => 6,
			'year'      => 2026,
		);
		$candidates = array(
			array(
				'id'        => 'week-22',
				'week_date' => 'JUNE 22-28',
				'month'     => 6,
				'year'      => 2026,
			),
			array(
				'id'        => 'week-1',
				'week_date' => 'JUNE 1-7',
				'month'     => 6,
				'year'      => 2026,
			),
			array(
				'id'        => 'week-8',
				'week_date' => 'JUNE 8-14',
				'month'     => 6,
				'year'      => 2026,
			),
			$current,
			array(
				'id'        => 'malformed',
				'week_date' => 'unknown',
				'month'     => 6,
				'year'      => 2026,
			),
		);
		$method     = new ReflectionMethod( Schedule::class, 'prior_week_ids' );

		self::assertSame( array( 'week-8', 'week-1' ), $method->invoke( null, $current, $candidates, 2 ) );
		$adjacent = new ReflectionMethod( Schedule::class, 'adjacent_week_ids' );
		self::assertSame(
			array(
				'previous' => 'week-8',
				'next'     => 'week-22',
			),
			$adjacent->invoke( null, $current, $candidates )
		);

		$schedule = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		self::assertStringContainsString( 'WHERE year BETWEEN %d AND %d', $schedule );
	}

	public function test_week_rows_sort_by_resolved_date_not_human_label(): void {
		$rows = array(
			array(
				'id'        => 'later',
				'week_date' => 'JANUARY 10-16',
				'month'     => 1,
				'year'      => 2027,
			),
			array(
				'id'        => 'earlier',
				'week_date' => 'JANUARY 2-8',
				'month'     => 1,
				'year'      => 2027,
			),
		);

		self::assertSame( array( 'earlier', 'later' ), array_column( Schedule::sort_week_rows( $rows ), 'id' ) );
	}

	public function test_archived_months_accept_the_domain_year_range(): void {
		$method = new ReflectionMethod( Settings::class, 'months' );

		self::assertSame( array( '2101-01', '2200-12' ), $method->invoke( null, array( '2101-01', '2200-12' ) ) );
		$this->expectException( RuntimeException::class );
		$method->invoke( null, array( '2201-01' ) );
	}

	public function test_deliberate_overseer_assignments_clear_setup_provenance(): void {
		$access = (string) file_get_contents( dirname( __DIR__ ) . '/src/Access.php' );
		$groups = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' );

		self::assertStringContainsString( 'SET setup_placeholder = 0, updated_at = %s', $access );
		self::assertStringContainsString( "'setup_placeholder' => 0", $groups );
	}

	public function test_week_deletion_retains_notification_history_for_retention_purge(): void {
		$source     = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$start      = (int) strpos( $source, 'public static function delete_week' );
		$end        = (int) strpos( $source, 'public static function create_part', $start );
		$deleteWeek = substr( $source, $start, $end - $start );

		self::assertStringNotContainsString( "Tables::name( 'notification_log' )", $deleteWeek );
	}

	public function test_destructive_schedule_edits_recompute_locked_participant_caches(): void {
		$source    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$weekStart = (int) strpos( $source, 'public static function delete_week' );
		$weekEnd   = (int) strpos( $source, 'public static function create_part', $weekStart );
		$partStart = (int) strpos( $source, 'public static function delete_part' );
		$partEnd   = (int) strpos( $source, 'public static function create_assignment', $partStart );
		$lockStart = (int) strpos( $source, 'private static function lock_week_assignment_participants' );
		$lockEnd   = (int) strpos( $source, 'private static function week_row', $lockStart );

		self::assertStringContainsString( 'lock_week_assignment_participants( $id )', substr( $source, $weekStart, $weekEnd - $weekStart ) );
		self::assertStringContainsString( 'lock_part_assignment_participants( $id )', substr( $source, $partStart, $partEnd - $partStart ) );
		self::assertGreaterThanOrEqual( 2, substr_count( substr( $source, $weekStart, $partEnd - $weekStart ), 'self::recompute_last_assigned_batch( $affected_participant_ids )' ) );
		$locks = substr( $source, $lockStart, $lockEnd - $lockStart );
		self::assertStringContainsString( 'FOR UPDATE', $locks );
		self::assertStringContainsString( 'self::participant_row( $participant_id, true )', $locks );
		$weekHelperStart = (int) strpos( $locks, 'private static function lock_week_assignment_participants' );
		$weekHelperEnd   = (int) strpos( $locks, 'private static function lock_part_assignment_participants', $weekHelperStart );
		$weekHelper      = substr( $locks, $weekHelperStart, $weekHelperEnd - $weekHelperStart );
		self::assertLessThan(
			strpos( $weekHelper, 'self::week_assignment_participant_rows( $week_id, true )' ),
			strpos( $weekHelper, 'self::lock_assignment_participant_rows( $preview )' )
		);
		$partHelperStart = (int) strpos( $locks, 'private static function lock_part_assignment_participants' );
		$partHelperEnd   = (int) strpos( $locks, 'private static function week_assignment_participant_rows', $partHelperStart );
		$partHelper      = substr( $locks, $partHelperStart, $partHelperEnd - $partHelperStart );
		self::assertLessThan(
			strpos( $partHelper, 'self::part_assignment_participant_rows( $part_id, true )' ),
			strpos( $partHelper, 'self::lock_assignment_participant_rows( $preview )' )
		);
	}

	public function test_last_assigned_recompute_excludes_derived_chairman_rows(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$db->var_result  = '2026-06-01 10:00:00';
		$GLOBALS['wpdb'] = $db;
		try {
			( new ReflectionMethod( Schedule::class, 'recompute_last_assigned' ) )->invoke( null, 'participant-a' );

			self::assertCount( 1, $db->queries );
			self::assertStringContainsString( 'INNER JOIN %i p ON p.id = a.meeting_part_id', $db->queries[0] );
			self::assertStringContainsString( 'NOT (a.role = %s AND p.part_type IN (%s,%s,%s))', $db->queries[0] );
			self::assertSame(
				array( 'wp_clm_assignments', 'wp_clm_meeting_parts', 'participant-a', 'chairman', 'openingComments', 'concludingComments', 'chairmanTalk' ),
				$db->prepared_args[0]
			);
			self::assertSame(
				array(
					'table' => 'wp_clm_participants',
					'data'  => array( 'last_assigned_date' => '2026-06-01 10:00:00' ),
					'where' => array( 'id' => 'participant-a' ),
				),
				$db->updates[0]
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_analysis_frequency_uses_worked_meeting_dates_and_excludes_future_schedules(): void {
		$method       = new ReflectionMethod( Analysis::class, 'assignment_frequency_rows' );
		$participants = array(
			array(
				'participant_id' => 'participant-a',
				'group_id'       => 1,
				'first_name'     => 'Alpha',
				'last_name'      => 'Worker',
				'gender'         => 'M',
				'is_elder'       => 1,
				'active'         => 1,
				'recommendation_percentage' => 100,
				'is_excluded_from_meeting_parts' => 0,
				'join_date'      => '2025-01-01',
				'leave_date'     => null,
				'created_at'     => '2025-01-01 09:00:00',
			),
			array(
				'participant_id' => 'participant-b',
				'group_id'       => 1,
				'first_name'     => 'Beta',
				'last_name'      => 'Worker',
				'gender'                  => 'M',
				'is_ministerial_servant' => 1,
				'active'                  => 1,
				'recommendation_percentage' => 50,
				'is_excluded_from_meeting_parts' => 0,
				'join_date'               => null,
				'leave_date'              => '2027-01-01',
				'created_at'              => '2026-01-01 09:00:00',
			),
		);
		$assignments  = array(
			array(
				'participant_id' => 'participant-a',
				'section'        => 'treasures',
				'week_date'      => 'JULY 6-12',
				'month'          => 7,
				'year'           => 2026,
				'created_at'     => '2025-01-01 10:00:00',
			),
			array(
				'participant_id' => 'participant-a',
				'section'        => 'living',
				'week_date'      => 'JULY 20-26',
				'month'          => 7,
				'year'           => 2026,
				'created_at'     => '2026-07-01 10:00:00',
			),
			array(
				'participant_id' => 'participant-a',
				'section'        => 'ministry',
				'week_date'      => 'JANUARY 1-7',
				'month'          => 1,
				'year'           => 2026,
				'created_at'     => '2026-07-01 10:00:00',
			),
		);

		$result = $method->invoke( null, $participants, $assignments, '2026-02-01', '2026-07-15' );

		self::assertSame( array( 'participant-a', 'participant-b' ), array_column( $result, 'participant_id' ) );
		self::assertSame( 1, $result[0]['total'] );
		self::assertSame( 1, $result[0]['usage_total'] );
		self::assertSame( 1, $result[0]['treasures'] );
		self::assertSame( 0, $result[0]['living'] );
		self::assertSame( '2026-07-09', $result[0]['last_assigned_at'] );
		self::assertTrue( $result[0]['is_elder'] );
		self::assertFalse( $result[0]['is_ministerial_servant'] );
		self::assertTrue( $result[0]['active'] );
		self::assertSame( 100, $result[0]['recommendation_percentage'] );
		self::assertFalse( $result[0]['is_excluded_from_meeting_parts'] );
		self::assertSame( '2025-01-01', $result[0]['join_date'] );
		self::assertSame( 0, $result[1]['total'] );
		self::assertFalse( $result[1]['is_elder'] );
		self::assertTrue( $result[1]['is_ministerial_servant'] );
		self::assertSame( 50, $result[1]['recommendation_percentage'] );
		self::assertSame( '2027-01-01', $result[1]['leave_date'] );
	}

	public function test_analysis_frequency_uses_the_circuit_visit_meeting_date(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$db->event_result_sets = array(
			array(
				array(
					'id'         => 'visit-1',
					'type'       => 'circuit-visit',
					'label'      => 'Circuit visit',
					'start_date' => '2026-08-31',
					'end_date'   => '2026-09-06',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;
		try {
			$result = ( new ReflectionMethod( Analysis::class, 'assignment_frequency_rows' ) )->invoke(
				null,
				array(
					array(
						'participant_id' => 'participant-a',
						'group_id'       => 1,
						'first_name'     => 'Alpha',
						'last_name'      => 'Worker',
						'active'         => 1,
					),
				),
				array(
					array(
						'meeting_week_id' => 'week-1',
						'participant_id'  => 'participant-a',
						'section'         => 'treasures',
						'week_date'       => 'SEPTEMBER 3',
						'month'           => 9,
						'year'            => 2026,
					),
				),
				'2026-08-01',
				'2026-09-02'
			);

			self::assertSame( 1, $result[0]['total'] );
			self::assertSame( '2026-09-01', $result[0]['last_assigned_at'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_circuit_visit_rejects_new_assignments_to_the_dormant_cbs_slots(): void {
		$original_db      = $GLOBALS['wpdb'];
		$original_profile = $GLOBALS['clm_test_congregation_profile'];
		$db               = new ScheduleReadWpdb();
		$db->event_result_sets = array(
			array(
				array(
					'id'                     => 'visit-1',
					'type'                   => 'circuit-visit',
					'label'                  => 'Circuit visit',
					'start_date'             => '2026-09-28',
					'end_date'               => '2026-10-04',
					'notes'                  => null,
					'circuit_overseer_name' => 'Visiting Overseer',
					'service_talk_title'     => 'Remain Spiritually Awake',
					'closing_song_number'    => null,
				),
			),
		);
		$GLOBALS['wpdb']                         = $db;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'circuitVisitMeetingDay' => 'tuesday',
			'cancellingEventTypes'   => array( 'assembly', 'convention' ),
		);
		Support_Digests::reset_operational_week_cache();

		try {
			( new ReflectionMethod( Schedule::class, 'assert_part_accepts_assignment' ) )->invoke(
				null,
				array(
					'id'              => 'cbs',
					'meeting_week_id' => 'october-1',
					'part_type'       => 'cbs',
				),
				array(
					'id'        => 'october-1',
					'week_date' => 'OCTOBER 1',
					'month'     => 10,
					'year'      => 2026,
				)
			);
			self::fail( 'Expected the projected service-talk anchor to reject local participant assignments.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'circuit_visit_cbs_unavailable', $error->error_code() );
		} finally {
			$GLOBALS['wpdb']                         = $original_db;
			$GLOBALS['clm_test_congregation_profile'] = $original_profile;
			Support_Digests::reset_operational_week_cache();
		}
	}

	public function test_analysis_historical_owner_projection_redacts_current_group_metadata_and_is_not_assessed(): void {
		$frequency = ( new ReflectionMethod( Analysis::class, 'assignment_frequency_rows' ) )->invoke(
			null,
			array(),
			array(
				array(
					'participant_id'                  => 'participant-moved',
					'assignment_group_id'             => 1,
					'participant_current_group_id'    => 2,
					'first_name'                      => 'Moved',
					'last_name'                       => 'Publisher',
					'gender'                          => 'M',
					'is_elder'                        => 1,
					'is_ministerial_servant'          => 1,
					'active'                          => 1,
					'recommendation_percentage'       => 75,
					'is_excluded_from_meeting_parts'  => 1,
					'join_date'                       => '2025-01-01',
					'leave_date'                      => '2027-01-01',
					'created_at'                      => '2025-01-01 09:00:00',
					'meeting_week_id'                 => 'week-1',
					'section'                         => 'treasures',
					'week_date'                       => 'JULY 6-12',
					'month'                           => 7,
					'year'                            => 2026,
				)
			),
			'2026-01-01',
			'2026-12-31'
		);

		self::assertCount( 1, $frequency );
		$row = $frequency[0];
		self::assertSame( 'participant-moved', $row['participant_id'] );
		self::assertSame( 1, $row['group_id'] );
		self::assertSame( 'Moved', $row['first_name'] );
		self::assertSame( 'Publisher', $row['last_name'] );
		self::assertFalse( $row['is_current_group_member'] );
		self::assertSame( '', $row['gender'] );
		self::assertFalse( $row['is_elder'] );
		self::assertFalse( $row['is_ministerial_servant'] );
		self::assertFalse( $row['active'] );
		self::assertSame( 0, $row['recommendation_percentage'] );
		self::assertFalse( $row['is_excluded_from_meeting_parts'] );
		self::assertNull( $row['join_date'] );
		self::assertNull( $row['leave_date'] );
		self::assertNull( $row['created_at'] );
		self::assertSame( 1, $row['total'] );

		$usage = ( new ReflectionMethod( Analysis::class, 'participant_usage_rows' ) )->invoke(
			null,
			$frequency,
			'2026-01-01',
			'2026-12-31'
		);
		self::assertSame( 'not-assessed', $usage[0]['usage_status'] );
		self::assertSame( 'Historical group ownership', $usage[0]['usage_reason'] );
	}

	public function test_analysis_frequency_bounds_usage_totals_to_recorded_membership_dates(): void {
		$method       = new ReflectionMethod( Analysis::class, 'assignment_frequency_rows' );
		$participants = array(
			array(
				'participant_id'                 => 'participant-a',
				'group_id'                       => 1,
				'first_name'                     => 'Alpha',
				'last_name'                      => 'Worker',
				'gender'                         => 'M',
				'active'                         => 1,
				'recommendation_percentage'      => 100,
				'is_excluded_from_meeting_parts' => 0,
				'join_date'                      => '2026-06-15',
				'leave_date'                     => '2026-07-10',
				'created_at'                     => '2025-01-01 09:00:00',
			),
		);
		$assignments  = array(
			array(
				'participant_id' => 'participant-a',
				'section'        => 'ministry',
				'week_date'      => 'MAY 4-10',
				'month'          => 5,
				'year'           => 2026,
			),
			array(
				'participant_id' => 'participant-a',
				'section'        => 'ministry',
				'week_date'      => 'JULY 6-12',
				'month'          => 7,
				'year'           => 2026,
			),
			array(
				'participant_id' => 'participant-a',
				'section'        => 'ministry',
				'week_date'      => 'JULY 13-19',
				'month'          => 7,
				'year'           => 2026,
			),
		);

		$result = $method->invoke( null, $participants, $assignments, '2026-02-01', '2026-07-20' );

		self::assertSame( 3, $result[0]['total'] );
		self::assertSame( 1, $result[0]['usage_total'] );
	}

	public function test_analysis_usage_classifies_exact_thresholds_and_uses_elder_precedence(): void {
		$method       = new ReflectionMethod( Analysis::class, 'participant_usage_rows' );
		$participants = array(
			$this->analysis_participant(
				'elder-high',
				array(
					'is_elder'                 => true,
					'is_ministerial_servant'   => true,
					'usage_total'              => 6,
					'recommendation_percentage' => 100,
				)
			),
			$this->analysis_participant( 'elder-low-a', array( 'is_elder' => true, 'usage_total' => 0 ) ),
			$this->analysis_participant( 'elder-low-b', array( 'is_elder' => true, 'usage_total' => 0 ) ),
		);

		$result = $method->invoke( null, $participants, '2026-01-01', '2026-07-01' );
		$by_id  = array_column( $result, null, 'participant_id' );

		self::assertSame( 'above-share', $by_id['elder-high']['usage_status'] );
		self::assertSame( 'below-share', $by_id['elder-low-a']['usage_status'] );
		self::assertSame( 'below-share', $by_id['elder-low-b']['usage_status'] );
		self::assertSame( 2.0, $by_id['elder-high']['usage_expected'] );
		self::assertSame( 4.0, $by_id['elder-high']['usage_difference'] );
		self::assertSame( -2.0, $by_id['elder-low-a']['usage_difference'] );
	}

	public function test_analysis_usage_includes_fractional_exact_thresholds(): void {
		$method       = new ReflectionMethod( Analysis::class, 'participant_usage_rows' );
		$participants = array(
			$this->analysis_participant(
				'participant-high',
				array(
					'recommendation_percentage' => 40,
					'usage_total'               => 11,
				)
			),
			$this->analysis_participant(
				'participant-middle',
				array(
					'recommendation_percentage' => 30,
					'usage_total'               => 6,
				)
			),
			$this->analysis_participant(
				'participant-low',
				array(
					'recommendation_percentage' => 30,
					'usage_total'               => 5,
				)
			),
		);

		$result = $method->invoke( null, $participants, '2026-01-01', '2026-07-01' );
		$by_id  = array_column( $result, null, 'participant_id' );

		self::assertEqualsWithDelta( 8.8, $by_id['participant-high']['usage_expected'], 0.0000001 );
		self::assertEqualsWithDelta( 2.2, $by_id['participant-high']['usage_difference'], 0.0000001 );
		self::assertSame( 'above-share', $by_id['participant-high']['usage_status'] );
	}

	public function test_analysis_usage_does_not_assess_recent_or_unknown_membership_starts(): void {
		$method       = new ReflectionMethod( Analysis::class, 'participant_usage_rows' );
		$participants = array(
			$this->analysis_participant(
				'recent',
				array(
					'join_date'  => null,
					'created_at' => '2026-06-15 09:00:00',
				)
			),
			$this->analysis_participant(
				'unknown',
				array(
					'join_date'  => null,
					'created_at' => null,
				)
			),
		);

		$result = $method->invoke( null, $participants, '2026-01-01', '2026-07-01' );
		$by_id  = array_column( $result, null, 'participant_id' );

		self::assertSame( 'not-assessed', $by_id['recent']['usage_status'] );
		self::assertSame( 'Less than 8 weeks in window', $by_id['recent']['usage_reason'] );
		self::assertSame( 'not-assessed', $by_id['unknown']['usage_status'] );
		self::assertSame( 'Membership start is unknown', $by_id['unknown']['usage_reason'] );
	}

	/**
	 * @param array<string,mixed> $overrides Participant field overrides.
	 * @return array<string,mixed>
	 */
	private function analysis_participant( string $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'participant_id'                 => $id,
				'gender'                         => 'M',
				'is_elder'                       => false,
				'is_ministerial_servant'         => false,
				'active'                         => true,
				'recommendation_percentage'      => 100,
				'is_excluded_from_meeting_parts' => false,
				'join_date'                      => '2025-01-01',
				'leave_date'                     => null,
				'created_at'                     => '2025-01-01 09:00:00',
				'usage_total'                    => 2,
			),
			$overrides
		);
	}

	public function test_analysis_frequency_excludes_only_genuine_chairman_cascades(): void {
		$method       = new ReflectionMethod( Analysis::class, 'assignment_frequency_rows' );
		$participants = array(
			array(
				'participant_id' => 'chair',
				'group_id'       => 1,
				'first_name'     => 'Actual',
				'last_name'      => 'Chair',
			),
			array(
				'participant_id' => 'other',
				'group_id'       => 1,
				'first_name'     => 'Other',
				'last_name'      => 'Person',
			),
		);
		$base         = array(
			'meeting_week_id' => 'week-1',
			'week_date'       => 'JULY 6-12',
			'month'           => 7,
			'year'            => 2026,
			'section'         => 'treasures',
		);
		$assignments  = array(
			array_merge(
				$base,
				array(
					'participant_id' => 'chair',
					'role'           => 'chairman',
					'part_type'      => 'chairman',
				)
			),
			array_merge(
				$base,
				array(
					'participant_id' => 'chair',
					'role'           => 'chairman',
					'part_type'      => 'openingComments',
				)
			),
			array_merge(
				$base,
				array(
					'participant_id' => 'chair',
					'role'           => 'speaker',
					'part_type'      => 'talk',
				)
			),
			array_merge(
				$base,
				array(
					'participant_id' => 'other',
					'role'           => 'chairman',
					'part_type'      => 'concludingComments',
				)
			),
		);

		$result = $method->invoke( null, $participants, $assignments, '2026-01-01', '2026-12-31' );
		$by_id  = array_column( $result, null, 'participant_id' );

		self::assertSame( 2, $by_id['chair']['total'] );
		self::assertSame( 1, $by_id['other']['total'] );
	}

	public function test_fairness_window_is_symmetric_on_resolved_calendar_months(): void {
		$method = new ReflectionMethod( Schedule::class, 'within_month_window' );

		self::assertTrue( $method->invoke( null, '2026-07-02', '2026-01-29', 6 ) );
		self::assertTrue( $method->invoke( null, '2026-07-02', '2027-01-07', 6 ) );
		self::assertFalse( $method->invoke( null, '2026-07-02', '2025-12-25', 6 ) );
		self::assertFalse( $method->invoke( null, '2026-07-02', '2027-02-04', 6 ) );
	}

	public function test_chairman_rotation_starts_after_the_last_chairman_and_keeps_fallbacks(): void {
		$method     = new ReflectionMethod( Schedule::class, 'prioritize_chairman_candidates' );
		$candidates = array(
			array( 'id' => 'outside' ),
			array( 'id' => 'chair-c' ),
			array( 'id' => 'chair-a' ),
		);

		$result = $method->invoke( null, $candidates, array( 'chair-a', 'chair-b', 'chair-c' ), 'chair-a' );

		self::assertSame( array( 'chair-c', 'chair-a', 'outside' ), array_column( $result, 'id' ) );
	}

	public function test_rotation_keeps_its_place_when_the_last_assignee_has_left_the_order(): void {
		$anchor     = new ReflectionMethod( Schedule::class, 'rotation_anchor' );
		$prioritize = new ReflectionMethod( Schedule::class, 'prioritize_chairman_candidates' );
		// C chaired last, B before. C departed and was removed from [A,B,C,D].
		$order = array( 'chair-a', 'chair-b', 'chair-d' );

		self::assertSame( 'chair-b', $anchor->invoke( null, $order, array( 'chair-c', 'chair-b', 'chair-a' ) ) );
		self::assertNull( $anchor->invoke( null, $order, array( 'chair-c' ) ) );
		self::assertNull( $anchor->invoke( null, $order, array() ) );
		// D comes next, as it would have after C, instead of restarting at A.
		$result = $prioritize->invoke(
			null,
			array( array( 'id' => 'chair-a' ), array( 'id' => 'chair-b' ), array( 'id' => 'chair-d' ) ),
			$order,
			$anchor->invoke( null, $order, array( 'chair-c', 'chair-b', 'chair-a' ) )
		);
		self::assertSame( array( 'chair-d', 'chair-a', 'chair-b' ), array_column( $result, 'id' ) );
	}

	public function test_chairman_rotation_strictly_follows_the_configured_order(): void {
		$method     = new ReflectionMethod( Schedule::class, 'prioritize_chairman_candidates' );
		$candidates = array(
			array( 'id' => 'chair-b' ),
			array( 'id' => 'chair-c' ),
			array( 'id' => 'chair-a' ),
		);

		$result = $method->invoke(
			null,
			$candidates,
			array( 'chair-a', 'chair-b', 'chair-c' ),
			'chair-a'
		);

		self::assertSame( array( 'chair-b', 'chair-c', 'chair-a' ), array_column( $result, 'id' ) );
	}

	public function test_cbs_conductor_rotation_starts_after_the_last_conductor_and_keeps_unlisted_fallbacks(): void {
		$method     = new ReflectionMethod( Schedule::class, 'prioritize_rotation_candidates' );
		$candidates = array(
			array( 'id' => 'unlisted' ),
			array( 'id' => 'conductor-c' ),
			array( 'id' => 'conductor-a' ),
		);

		$result = $method->invoke(
			null,
			$candidates,
			array( 'conductor-a', 'conductor-b', 'conductor-c' ),
			'conductor-a'
		);

		self::assertSame( array( 'conductor-c', 'conductor-a', 'unlisted' ), array_column( $result, 'id' ) );
	}

	public function test_cbs_conductor_rotation_keeps_previous_week_workers_in_the_fallback_bucket(): void {
		$method     = new ReflectionMethod( Schedule::class, 'prioritize_rotation_candidates' );
		$candidates = array(
			array( 'id' => 'conductor-b' ),
			array( 'id' => 'conductor-c' ),
			array( 'id' => 'conductor-a' ),
		);

		$result = $method->invoke(
			null,
			$candidates,
			array( 'conductor-a', 'conductor-b', 'conductor-c' ),
			'conductor-a',
			array( 'conductor-b' => true )
		);

		self::assertSame( array( 'conductor-c', 'conductor-a', 'conductor-b' ), array_column( $result, 'id' ) );
	}

	public function test_cbs_conductor_order_cannot_reintroduce_an_unavailable_participant(): void {
		$eligible    = new ReflectionMethod( Schedule::class, 'eligible' );
		$prioritize  = new ReflectionMethod( Schedule::class, 'prioritize_rotation_candidates' );
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'cbs',
			'section'            => 'living',
			'min_rating'         => 3,
			'requires_assistant' => 1,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array( 'adjacentTypes' => array() );
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);
		$participants = array(
			array(
				'id'                             => 'away-first',
				'active'                         => 1,
				'is_excluded_from_meeting_parts' => 0,
				'recommendation_percentage'      => 100,
				'rating'                         => 5,
				'gender'                         => 'M',
				'is_approved_cbs'                => 1,
				'away_periods'                   => '[{"start":"2026-07-16","end":"2026-07-16","days":"thursday"}]',
				'join_date'                      => null,
				'leave_date'                     => null,
			),
			array(
				'id'                             => 'available-second',
				'active'                         => 1,
				'is_excluded_from_meeting_parts' => 0,
				'recommendation_percentage'      => 100,
				'rating'                         => 5,
				'gender'                         => 'M',
				'is_approved_cbs'                => 1,
				'away_periods'                   => '[]',
				'join_date'                      => null,
				'leave_date'                     => null,
			),
		);
		$candidates   = array_values(
			array_filter(
				$participants,
				static fn( array $participant ): bool => $eligible->invoke( null, $participant, $part, 'conductor', $week, true, null, $history, $context )
			)
		);
		$prioritized = $prioritize->invoke(
			null,
			$candidates,
			array( 'away-first', 'available-second' ),
			null
		);

		self::assertSame( array( 'available-second' ), array_column( $prioritized, 'id' ) );
	}

	public function test_assignment_history_tracks_chairman_and_cbs_conductor_rotations_independently(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$db->result_sets = array(
			array(
				array( 'id' => 'week-old', 'week_date' => 'JULY 2', 'month' => 7, 'year' => 2026 ),
				array( 'id' => 'week-recent', 'week_date' => 'JULY 9', 'month' => 7, 'year' => 2026 ),
				array( 'id' => 'week-current', 'week_date' => 'JULY 16', 'month' => 7, 'year' => 2026 ),
			),
			array(
				array(
					'participant_id' => 'chair-old',
					'role'           => 'chairman',
					'part_type'      => 'chairman',
					'section'        => 'treasures',
					'meeting_week_id' => 'week-old',
				),
				array(
					'participant_id' => 'conductor-recent',
					'role'           => 'conductor',
					'part_type'      => 'cbs',
					'section'        => 'living',
					'meeting_week_id' => 'week-recent',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
				null,
				array(
					'id'        => 'week-current',
					'week_date' => 'JULY 16',
					'month'     => 7,
					'year'      => 2026,
				)
			);

			self::assertSame( 'chair-old', $history['lastChairmanId'] );
			self::assertSame( 'conductor-recent', $history['lastCbsConductorId'] );
			self::assertSame( array( 'chair-old' ), $history['recentChairmanIds'] );
			self::assertSame( array( 'conductor-recent' ), $history['recentCbsConductorIds'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_auto_assignment_applies_cbs_rotation_only_after_eligibility_and_only_to_conductors(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$start  = (int) strpos( $source, 'public static function auto_assign(' );
		$end    = (int) strpos( $source, 'private static function part_assignment_shape_changed', $start );
		$auto   = substr( $source, $start, $end - $start );

		$eligibility = (int) strpos( $auto, '! self::eligible( $participant, $part, $role' );
		$ranking     = (int) strpos( $auto, 'self::rank_candidates(' );
		$rotation    = (int) strpos( $auto, 'self::prioritize_rotation_candidates(' );

		self::assertTrue( $eligibility < $ranking && $ranking < $rotation );
		self::assertStringContainsString( "'conductor' === \$role && 'cbs' === \$part['part_type']", $auto );
		self::assertStringNotContainsString( "'reader' === \$role && 'cbs' === \$part['part_type'] && array() !== \$cbs_conductor_order", $auto );
	}

	public function test_repeat_exemptions_match_the_local_scheduler(): void {
		$method = new ReflectionMethod( Schedule::class, 'repeat_exempt_values' );

		self::assertTrue( $method->invoke( null, 'prayer', 'prayer' ) );
		self::assertTrue( $method->invoke( null, 'song', 'speaker' ) );
		self::assertTrue( $method->invoke( null, 'openingComments', 'chairman' ) );
		self::assertTrue( $method->invoke( null, 'concludingComments', 'chairman' ) );
		self::assertTrue( $method->invoke( null, 'chairmanTalk', 'chairman' ) );
		self::assertFalse( $method->invoke( null, 'talk', 'speaker' ) );
	}

	public function test_chairman_cascade_counts_only_when_it_matches_the_week_chairman(): void {
		$method = new ReflectionMethod( Schedule::class, 'is_valid_chairman_cascade' );
		$row    = array(
			'participant_id' => 'chair-a',
			'role'           => 'chairman',
			'part_type'      => 'openingComments',
		);

		self::assertTrue( $method->invoke( null, $row, 'chair-a' ) );
		self::assertFalse( $method->invoke( null, $row, 'chair-b' ) );
		self::assertTrue( $method->invoke( null, array( 'part_type' => 'chairmanTalk' ) + $row, 'chair-a' ) );
		$row['role'] = 'speaker';
		self::assertFalse( $method->invoke( null, $row, 'chair-a' ) );
	}

	public function test_shape_edits_reconcile_only_authoritative_derived_chairman_rows(): void {
		$method = new ReflectionMethod( Schedule::class, 'classify_shape_change_assignments' );
		$part   = array(
			'part_type' => 'openingComments',
			'delegated' => 0,
		);
		$rows   = array(
			array(
				'id'             => 'derived',
				'participant_id' => 'chair',
				'role'           => 'chairman',
			),
			array(
				'id'             => 'ordinary',
				'participant_id' => 'speaker',
				'role'           => 'speaker',
			),
		);

		self::assertSame(
			array(
				'derived'  => array( 'derived' ),
				'blocking' => array( 'ordinary' ),
			),
			$method->invoke( null, $part, $rows, 'chair' )
		);
	}

	public function test_schedule_slot_tiebreak_and_recency_match_the_local_scheduler(): void {
		$tiebreak = new ReflectionMethod( Schedule::class, 'schedule_tiebreak_key' );
		$score    = new ReflectionMethod( Schedule::class, 'score' );
		$rank     = new ReflectionMethod( Schedule::class, 'rank_candidates' );
		$compare  = new ReflectionMethod( Schedule::class, 'compare_score' );
		$record   = new ReflectionMethod( Schedule::class, 'record_in_memory_assignment_recency' );
		$part     = array(
			'id'         => 'part-prayer',
			'part_type'  => 'prayer',
			'section'    => 'living',
			'min_rating' => 1,
		);
		$history  = array(
			'month' => array(),
			'type'  => array(),
			'total' => array(),
		);
		$pool     = array(
			array(
				'id'                        => 'a',
				'first_name'                => 'Alpha',
				'last_name'                 => 'Anderson',
				'rating'                    => 3,
				'recommendation_percentage' => 100,
				'last_assigned_date'        => '2026-01-01 00:00:00',
			),
			array(
				'id'                        => 'b',
				'rating'                    => 3,
				'recommendation_percentage' => 100,
				'last_assigned_date'        => '2026-02-01 00:00:00',
			),
		);

		self::assertSame(
			'5e4d0292fe958b76dc686ac39d51063326ed3e00bbf00abaceada93805435ea9',
			$tiebreak->invoke( null, 'week-2026-07-09', 'part-conversation', 'student', 'participant-a' )
		);
		$key = $tiebreak->invoke( null, 'week-1', 'part-prayer', 'prayer', 'a' );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $key );
		self::assertSame( $key, $tiebreak->invoke( null, 'week-1', 'part-prayer', 'prayer', 'a' ) );
		self::assertNotSame( $key, $tiebreak->invoke( null, 'week-1', 'part-prayer', 'chairman', 'a' ) );
		self::assertNotSame( $key, $tiebreak->invoke( null, 'week-1', 'part-other', 'prayer', 'a' ) );
		self::assertNotSame(
			$tiebreak->invoke( null, 'ab', 'c', 'prayer', 'a' ),
			$tiebreak->invoke( null, 'a', 'bc', 'prayer', 'a' )
		);

		$renamed               = $pool[0];
		$renamed['first_name'] = 'Zed';
		$renamed['last_name']  = 'Zimmerman';
		self::assertSame(
			$score->invoke( null, $pool[0], $part, 'prayer', $history, 'week-1' ),
			$score->invoke( null, $renamed, $part, 'prayer', $history, 'week-1' )
		);
		self::assertLessThan( 0, $compare->invoke( null, $score->invoke( null, $pool[0], $part, 'prayer', $history, 'week-1' ), $score->invoke( null, $pool[1], $part, 'prayer', $history, 'week-1' ) ) );
		$effectiveHistory = array(
			'lastAssigned' => array( 'a' => '2025-12-01 00:00:00' ),
		);
		$arguments = array( &$pool, 'a', '2026-03-01 00:00:00', &$effectiveHistory );
		$record->invokeArgs( null, $arguments );
		self::assertSame( '2026-03-01 00:00:00', $effectiveHistory['lastAssigned']['a'] );
		self::assertGreaterThan(
			0,
			$compare->invoke(
				null,
				$score->invoke( null, $pool[0], $part, 'prayer', $effectiveHistory, 'week-1' ),
				$score->invoke( null, $pool[1], $part, 'prayer', $effectiveHistory, 'week-1' )
			)
		);
		self::assertGreaterThan( 0, $compare->invoke( null, $score->invoke( null, $pool[0], $part, 'prayer', $history, 'week-1' ), $score->invoke( null, $pool[1], $part, 'prayer', $history, 'week-1' ) ) );

		$equal_pool = array();
		foreach ( array( 'a', 'b', 'c', 'd', 'e' ) as $id ) {
			$equal_pool[] = array(
				'id'                        => $id,
				'first_name'                => 'Name ' . $id,
				'last_name'                 => 'Surname ' . $id,
				'rating'                    => 3,
				'recommendation_percentage' => 100,
				'last_assigned_date'        => '0000-00-00',
			);
		}
		$slot_one = $part;
		$slot_two = $part;
		$slot_one['id'] = 'part-one';
		$slot_two['id'] = 'part-two';
		$rank_history   = array_merge( $history, array( 'previousWeek' => array() ) );
		$first_order    = array_column( $rank->invoke( null, $equal_pool, $slot_one, 'prayer', $rank_history, 'week-1' ), 'id' );
		$second_order   = array_column( $rank->invoke( null, $equal_pool, $slot_two, 'prayer', $rank_history, 'week-1' ), 'id' );
		self::assertSame( array( 'c', 'a', 'b', 'd', 'e' ), $first_order );
		self::assertSame( array( 'd', 'b', 'c', 'a', 'e' ), $second_order );
		self::assertNotSame( $first_order, $second_order );

		foreach ( $equal_pool as &$candidate ) {
			$candidate['first_name'] = 'Renamed ' . $candidate['id'];
			$candidate['last_name']  = 'Changed ' . $candidate['id'];
		}
		unset( $candidate );
		self::assertSame(
			$first_order,
			array_column( $rank->invoke( null, $equal_pool, $slot_one, 'prayer', $rank_history, 'week-1' ), 'id' )
		);

		$rank_history['previousWeek'][ $first_order[0] ] = true;
		$previous_week_order = array_column(
			$rank->invoke( null, $equal_pool, $slot_one, 'prayer', $rank_history, 'week-1' ),
			'id'
		);
		self::assertSame(
			$first_order[0],
			$previous_week_order[ count( $previous_week_order ) - 1 ]
		);
	}

	public function test_unresolved_week_dates_fail_closed_for_assignment_rules(): void {
		$week = array(
			'id'        => 'bad-week',
			'week_date' => 'not a week',
			'month'     => 7,
			'year'      => 2026,
		);
		self::assertFalse( Schedule::available_for_rules( array( 'away_periods' => '[]' ), $week, false ) );

		$this->expectException( \CLM\OverseerSuite\Domain\Domain_Error::class );
		$this->expectExceptionMessage( 'could not be resolved' );
		( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke( null, $week );
	}

	public function test_schedule_cancellation_uses_the_full_week_overlap(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$db->event_result_sets = array(
			array(
				array(
					'id'         => 'event-on-saturday',
					'type'       => 'convention',
					'label'      => 'Weekend convention',
					'start_date' => '2026-07-11',
					'end_date'   => '2026-07-11',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;
		try {
			$cancelled = ( new ReflectionMethod( Schedule::class, 'week_is_cancelled' ) )->invoke(
				null,
				array(
					'id'        => 'week-1',
					'week_date' => 'JULY 6-12',
					'month'     => 7,
					'year'      => 2026,
				)
			);
			self::assertTrue( $cancelled );
			self::assertSame(
				array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit', '2026-07-06', '2026-07-12' ),
				$db->prepared_args[0]
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_assignment_history_event_filter_chunks_bounded_cancellation_reads(): void {
		$original                    = $GLOBALS['wpdb'];
		$db                          = new ScheduleReadWpdb();
		$db->event_result_sets       = array( array(), array() );
		$GLOBALS['wpdb']             = $db;
		$weeks                        = array();
		$first_meeting               = new DateTimeImmutable( '2026-01-01', new DateTimeZone( 'UTC' ) );
		for ( $index = 0; $index < 1001; ++$index ) {
			$meeting = $first_meeting->modify( '+' . ( $index * 7 ) . ' days' );
			$weeks[] = array(
				'id'        => 'week-' . $index,
				'week_date' => strtoupper( $meeting->format( 'F j' ) ),
				'month'     => (int) $meeting->format( 'n' ),
				'year'      => (int) $meeting->format( 'Y' ),
			);
		}
		try {
			$history = ( new ReflectionMethod( Schedule::class, 'event_filtered_week_history' ) )->invoke( null, $weeks );

			self::assertCount( 1001, $history['weeks'] );
			self::assertSame( array(), $history['cancelledDates'] );
			self::assertCount( 2, $db->queries );
			self::assertSame( array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit' ), array_slice( $db->prepared_args[0], 0, 4 ) );
			self::assertSame( array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit' ), array_slice( $db->prepared_args[1], 0, 4 ) );
			self::assertSame( '2025-12-29', $db->prepared_args[0][4] );
			self::assertLessThan( $db->prepared_args[1][4], $db->prepared_args[0][5] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_assignment_history_projects_cancelled_dates_without_a_stored_event_week(): void {
		$original              = $GLOBALS['wpdb'];
		$db                    = new ScheduleReadWpdb();
		$db->event_result_sets = array(
			array(
				array(
					'id'         => 'event-convention',
					'type'       => 'convention',
					'label'      => 'Eternal Happiness Convention',
					'start_date' => '2026-08-28',
					'end_date'   => '2026-08-30',
				),
			),
		);
		$GLOBALS['wpdb']       = $db;
		try {
			$history = ( new ReflectionMethod( Schedule::class, 'event_filtered_week_history' ) )->invoke(
				null,
				array(
					array(
						'id'        => 'week-august-20',
						'week_date' => 'AUGUST 20',
						'month'     => 8,
						'year'      => 2026,
					),
					array(
						'id'        => 'week-september-3',
						'week_date' => 'SEPTEMBER 3',
						'month'     => 9,
						'year'      => 2026,
					),
				)
			);

			self::assertSame( array( 'week-august-20', 'week-september-3' ), array_column( $history['weeks'], 'id' ) );
			self::assertSame( array( '2026-08-24' => true ), $history['cancelledDates'] );
			self::assertSame(
				array( 'previous' => 'week-august-20', 'next' => null ),
				( new ReflectionMethod( Schedule::class, 'connected_adjacent_week_ids' ) )->invoke(
					null,
					$history['weeks'][1],
					$history['weeks'],
					$history['cancelledDates']
				)
			);
			self::assertSame(
				array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit', '2026-08-17', '2026-09-06' ),
				$db->prepared_args[0]
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_assignment_history_event_filter_fails_closed_on_event_read_error(): void {
		$original                   = $GLOBALS['wpdb'];
		$db                         = new ScheduleReadWpdb();
		$db->fail_event_result_call = 1;
		$GLOBALS['wpdb']            = $db;
		try {
			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'Congregation events could not be checked safely.' );
			( new ReflectionMethod( Schedule::class, 'event_filtered_week_history' ) )->invoke(
				null,
				array(
					array(
						'id'        => 'week-july-9',
						'week_date' => 'JULY 9',
						'month'     => 7,
						'year'      => 2026,
					),
				)
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_connected_schedule_neighbors_require_direct_or_fully_cancelled_weekly_gaps(): void {
		$method     = new ReflectionMethod( Schedule::class, 'connected_adjacent_week_ids' );
		$august_20  = array(
			'id'        => 'week-august-20',
			'week_date' => 'AUGUST 20',
			'month'     => 8,
			'year'      => 2026,
		);
		$september_3 = array(
			'id'        => 'week-september-3',
			'week_date' => 'SEPTEMBER 3',
			'month'     => 9,
			'year'      => 2026,
		);
		$september_10 = array(
			'id'        => 'week-september-10',
			'week_date' => 'SEPTEMBER 10',
			'month'     => 9,
			'year'      => 2026,
		);

		self::assertSame(
			array( 'previous' => 'week-september-3', 'next' => null ),
			$method->invoke( null, $september_10, array( $august_20, $september_3, $september_10 ), array() )
		);
		self::assertSame(
			array( 'previous' => null, 'next' => null ),
			$method->invoke( null, $september_10, array( $august_20, $september_10 ), array( '2026-08-24' => true ) )
		);
		self::assertSame(
			array( 'previous' => 'week-august-20', 'next' => null ),
			$method->invoke(
				null,
				$september_10,
				array( $august_20, $september_10 ),
				array(
					'2026-08-24' => true,
					'2026-08-31' => true,
				)
			)
		);
		self::assertSame(
			array( 'previous' => null, 'next' => 'week-september-10' ),
			$method->invoke(
				null,
				$august_20,
				array( $august_20, $september_10 ),
				array(
					'2026-08-24' => true,
					'2026-08-31' => true,
				)
			)
		);
	}

	public function test_schedule_context_and_history_reads_fail_closed_on_error_and_overflow(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db                   = new ScheduleReadWpdb();
			$db->fail_result_call = 1;
			$GLOBALS['wpdb']      = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'week_assignment_context' ) )->invoke( null, 'week-1' );
				self::fail( 'Expected the failed assignment-context read to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'context', strtolower( $error->getMessage() ) );
			}

			$db                = new ScheduleReadWpdb();
			$db->result_sets[] = array_fill(
				0,
				3001,
				array(
					'id'             => 'a',
					'participant_id' => 'p',
					'role'           => 'speaker',
					'part_type'      => 'talk',
				)
			);
			$GLOBALS['wpdb']   = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'week_assignment_context' ) )->invoke( null, 'week-1' );
				self::fail( 'Expected the overflowing assignment-context read to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'too large', strtolower( $error->getMessage() ) );
			}

			$db                   = new ScheduleReadWpdb();
			$db->fail_result_call = 1;
			$GLOBALS['wpdb']      = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
					null,
					array(
						'id'        => 'week-1',
						'week_date' => 'JULY 6-12',
						'month'     => 7,
						'year'      => 2026,
					)
				);
				self::fail( 'Expected the failed history-week read to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'candidate meeting weeks', strtolower( $error->getMessage() ) );
			}

			$db                = new ScheduleReadWpdb();
			$db->result_sets[] = array_fill(
				0,
				3001,
				array(
					'id'        => 'week-old',
					'week_date' => 'JUNE 1-7',
					'month'     => 6,
					'year'      => 2026,
				)
			);
			$GLOBALS['wpdb']   = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
					null,
					array(
						'id'        => 'week-1',
						'week_date' => 'JULY 6-12',
						'month'     => 7,
						'year'      => 2026,
					)
				);
				self::fail( 'Expected the overflowing history-week read to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'too large', strtolower( $error->getMessage() ) );
			}
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_chairman_cascade_reads_fail_closed_and_new_slots_are_created(): void {
		$original = $GLOBALS['wpdb'];
		$part     = array(
			'id'        => 'opening',
			'part_type' => 'openingComments',
			'delegated' => 0,
		);
		try {
			$db                   = new ScheduleReadWpdb();
			$db->fail_result_call = 1;
			$GLOBALS['wpdb']      = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'chairman_for_week' ) )->invoke( null, 'week-1' );
				self::fail( 'Expected a failed chairman-part read to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'chairman meeting parts', strtolower( $error->getMessage() ) );
			}

			$db                   = new ScheduleReadWpdb();
			$db->fail_result_call = 1;
			$GLOBALS['wpdb']      = $db;
			try {
				( new ReflectionMethod( Schedule::class, 'sync_chairman_cascades' ) )->invoke( null, 'week-1', 'chair', array( $part ) );
				self::fail( 'Expected a failed derived-slot read to abort before writes.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( array(), $db->inserts );
			}

			$db                = new ScheduleReadWpdb();
			$db->result_sets[] = array();
			$db->row_sets[]    = array(
				'id'           => 'chair',
				'group_id'     => 1,
				'away_periods' => '[]',
			);
			$db->row_sets[]    = array(
				'id'        => 'week-1',
				'week_date' => 'JULY 9',
				'month'     => 7,
				'year'      => 2026,
			);
			$GLOBALS['wpdb']   = $db;
			$result            = ( new ReflectionMethod( Schedule::class, 'sync_chairman_cascades' ) )->invoke( null, 'week-1', 'chair', array( $part ) );
			self::assertSame( 1, $result['created'] );
			self::assertSame( 'chair', $db->inserts[0]['data']['participant_id'] );
			self::assertSame( 'opening', $db->inserts[0]['data']['meeting_part_id'] );

			$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
			$start  = (int) strpos( $source, 'public static function create_part' );
			$end    = (int) strpos( $source, 'public static function part(', $start );
			self::assertStringContainsString( 'self::sync_chairman_cascades( $week_id, $chairman_id )', substr( $source, $start, $end - $start ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_cbs_reader_uses_the_role_specific_rating_floor(): void {
		$method = new ReflectionMethod( Schedule::class, 'effective_min_rating' );
		$part   = array(
			'part_type'  => 'cbs',
			'min_rating' => 5,
		);

		self::assertSame( 2, $method->invoke( null, $part, 'reader' ) );
		self::assertSame( 5, $method->invoke( null, $part, 'conductor' ) );
	}

	public function test_weekly_conflicts_allow_only_the_configured_chairman_companions(): void {
		$method = new ReflectionMethod( Schedule::class, 'weekly_role_conflict' );
		$chair  = array(
			'id'                              => 'chair-a',
			'gender'                          => 'M',
			'is_elder'                        => 1,
			'is_ministerial_servant'          => 0,
			'is_approved_chairman'            => 1,
			'is_approved_local_needs'         => 1,
			'is_approved_what_would_you_say' => 1,
		);

		self::assertFalse( $method->invoke( null, array( 'chairman' ), 'chairman', array( 'part_type' => 'openingComments' ), $chair, 'chair-a' ) );
		self::assertFalse( $method->invoke( null, array( 'chairman' ), 'speaker', array( 'part_type' => 'localNeeds' ), $chair, 'chair-a' ) );
		self::assertFalse( $method->invoke( null, array( 'chairman' ), 'speaker', array( 'part_type' => 'whatWouldYouSay' ), $chair, 'chair-a' ) );
		self::assertTrue( $method->invoke( null, array( 'speaker' ), 'speaker', array( 'part_type' => 'localNeeds' ), $chair, 'chair-a' ) );
		self::assertTrue( $method->invoke( null, array( 'speaker' ), 'speaker', array( 'part_type' => 'whatWouldYouSay' ), $chair, 'chair-a' ) );
		self::assertTrue( $method->invoke( null, array( 'chairman' ), 'speaker', array( 'part_type' => 'talk' ), $chair, 'chair-a' ) );
		self::assertFalse(
			$method->invoke(
				null,
				array( 'speaker' ),
				'chairman',
				array( 'part_type' => 'chairman' ),
				$chair,
				null,
				array( array( 'role' => 'speaker', 'partType' => 'whatWouldYouSay' ) )
			)
		);
		self::assertTrue(
			$method->invoke(
				null,
				array( 'speaker' ),
				'chairman',
				array( 'part_type' => 'chairman' ),
				$chair,
				null,
				array( array( 'role' => 'speaker', 'partType' => 'talk' ) )
			)
		);
		self::assertTrue(
			$method->invoke(
				null,
				array( 'speaker', 'speaker' ),
				'chairman',
				array( 'part_type' => 'chairman' ),
				$chair,
				null,
				array(
					array( 'role' => 'speaker', 'partType' => 'localNeeds' ),
					array( 'role' => 'speaker', 'partType' => 'whatWouldYouSay' ),
				)
			)
		);
	}

	public function test_prohibited_same_week_conflicts_block_major_teaching_parts_with_cbs_even_with_override(): void {
		$eligible_method   = new ReflectionMethod( Schedule::class, 'eligible' );
		$prohibited_method = new ReflectionMethod( Schedule::class, 'prohibited_same_week_conflict' );
		$brother           = array(
			'id'                              => 'brother-a',
			'active'                          => 1,
			'is_excluded_from_meeting_parts'  => 0,
			'recommendation_percentage'       => 100,
			'rating'                          => 5,
			'gender'                          => 'M',
			'is_elder'                        => 1,
			'is_ministerial_servant'          => 0,
			'is_approved_chairman'            => 1,
			'is_approved_treasures'           => 1,
			'is_approved_gems'                => 1,
			'is_approved_bible_reading'       => 1,
			'is_approved_talk'                => 1,
			'is_approved_what_would_you_say'  => 1,
			'is_approved_local_needs'         => 1,
			'is_approved_cbs'                 => 1,
			'is_approved_reader'              => 1,
			'is_approved_prayer'              => 1,
			'away_periods'                    => '[]',
			'join_date'                       => null,
			'leave_date'                      => null,
		);
		$week              = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history           = array( 'adjacentTypes' => array() );
		$cbs_part          = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'cbs',
			'section'            => 'living',
			'min_rating'         => 3,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);

		$major_teaching_parts = array(
			'treasures talk'    => array( 'part_type' => 'talk', 'section' => 'treasures', 'role' => 'speaker' ),
			'spiritual gems'    => array( 'part_type' => 'gems', 'section' => 'treasures', 'role' => 'speaker' ),
			'living discussion' => array( 'part_type' => 'discussion', 'section' => 'living', 'role' => 'speaker' ),
			'living talk'       => array( 'part_type' => 'talk', 'section' => 'living', 'role' => 'speaker' ),
			'local needs'       => array( 'part_type' => 'localNeeds', 'section' => 'living', 'role' => 'speaker' ),
		);

		foreach ( $major_teaching_parts as $label => $teaching ) {
			$teaching_part = array(
				'meeting_week_id'    => 'week-1',
				'part_type'          => $teaching['part_type'],
				'section'            => $teaching['section'],
				'min_rating'         => 3,
				'requires_assistant' => 0,
				'delegated'          => 0,
			);
			foreach ( array( 'conductor', 'reader' ) as $cbs_role ) {
				$holding_teaching = array(
					'roles'      => array( 'brother-a' => array( $teaching['role'] ) ),
					'duties'     => array(
						'brother-a' => array(
							array(
								'role'     => $teaching['role'],
								'partType' => $teaching['part_type'],
								'section'  => $teaching['section'],
							),
						),
					),
					'chairmanId' => null,
				);
				self::assertFalse(
					$eligible_method->invoke( null, $brother, $cbs_part, $cbs_role, $week, false, null, $history, $holding_teaching, true ),
					"Expected {$label} to hard-block CBS {$cbs_role} even with same-week override."
				);

				$holding_cbs = array(
					'roles'      => array( 'brother-a' => array( $cbs_role ) ),
					'duties'     => array(
						'brother-a' => array(
							array(
								'role'     => $cbs_role,
								'partType' => 'cbs',
								'section'  => 'living',
							),
						),
					),
					'chairmanId' => null,
				);
				self::assertFalse(
					$eligible_method->invoke( null, $brother, $teaching_part, $teaching['role'], $week, false, null, $history, $holding_cbs, true ),
					"Expected CBS {$cbs_role} to hard-block {$label} even with same-week override."
				);
			}
		}

		// Conducting and reading the same Congregation Bible Study cannot be combined.
		$holding_cbs_conductor = array(
			'roles'      => array( 'brother-a' => array( 'conductor' ) ),
			'duties'     => array(
				'brother-a' => array(
					array( 'role' => 'conductor', 'partType' => 'cbs', 'section' => 'living' ),
				),
			),
			'chairmanId' => null,
		);
		$holding_cbs_reader    = array(
			'roles'      => array( 'brother-a' => array( 'reader' ) ),
			'duties'     => array(
				'brother-a' => array(
					array( 'role' => 'reader', 'partType' => 'cbs', 'section' => 'living' ),
				),
			),
			'chairmanId' => null,
		);
		self::assertFalse( $eligible_method->invoke( null, $brother, $cbs_part, 'reader', $week, false, null, $history, $holding_cbs_conductor, true ) );
		self::assertFalse( $eligible_method->invoke( null, $brother, $cbs_part, 'conductor', $week, false, null, $history, $holding_cbs_reader, true ) );

		// Chairman, prayers, student readings, ministry parts, and video introductions remain permitted with CBS (normally or via manual override).
		$allowed_with_cbs = array(
			'chairman'      => array( 'part_type' => 'chairman', 'section' => 'treasures', 'role' => 'chairman', 'override' => true ),
			'prayer'        => array( 'part_type' => 'prayer', 'section' => 'living', 'role' => 'prayer', 'override' => false ),
			'bible reading' => array( 'part_type' => 'bibleReading', 'section' => 'treasures', 'role' => 'student', 'override' => true ),
			'ministry talk' => array( 'part_type' => 'talk', 'section' => 'ministry', 'role' => 'speaker', 'override' => true ),
			'living video'  => array( 'part_type' => 'livingVideo', 'section' => 'living', 'role' => 'speaker', 'override' => true ),
		);
		foreach ( $allowed_with_cbs as $label => $allowed ) {
			$duties = array(
				array(
					'role'     => $allowed['role'],
					'partType' => $allowed['part_type'],
					'section'  => $allowed['section'],
				),
			);
			self::assertFalse(
				$prohibited_method->invoke( null, $cbs_part, 'conductor', $duties ),
				"Expected {$label} + CBS conductor not to be hard-blocked."
			);
			$context = array(
				'roles'      => array( 'brother-a' => array( $allowed['role'] ) ),
				'duties'     => array( 'brother-a' => $duties ),
				'chairmanId' => 'chairman' === $allowed['role'] ? 'brother-a' : null,
			);
			self::assertTrue(
				$eligible_method->invoke( null, $brother, $cbs_part, 'conductor', $week, false, null, $history, $context, $allowed['override'] ),
				"Expected {$label} + CBS conductor to remain eligible."
			);
		}
	}

	public function test_chairman_cascade_requires_the_actual_week_chairman(): void {
		$method      = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                        => 'chair-a',
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'rating'                    => 5,
			'gender'                    => 'M',
			'is_approved_chairman'      => 1,
			'away_periods'              => '[]',
			'join_date'                 => null,
			'leave_date'                => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'openingComments',
			'subsection'         => 'living',
			'section'            => 'living',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 2',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array( 'recentTypes' => array() );

		self::assertTrue(
			$method->invoke(
				null,
				$participant,
				$part,
				'chairman',
				$week,
				false,
				null,
				$history,
				array(
					'roles'      => array( 'chair-a' => array( 'chairman' ) ),
					'chairmanId' => 'chair-a',
				)
			)
		);
		self::assertFalse(
			$method->invoke(
				null,
				$participant,
				$part,
				'chairman',
				$week,
				false,
				null,
				$history,
				array(
					'roles'      => array(),
					'chairmanId' => 'chair-b',
				)
			)
		);
		self::assertFalse(
			$method->invoke(
				null,
				$participant,
				$part,
				'chairman',
				$week,
				false,
				null,
				$history,
				array(
					'roles'      => array(),
					'chairmanId' => null,
				)
			)
		);
	}

	public function test_repeat_rule_uses_both_adjacent_weeks_for_auto_and_manual_assignment(): void {
		$method          = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant     = array(
			'id'                        => 'speaker-a',
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'rating'                    => 5,
			'gender'                    => 'M',
			'is_approved_treasures'     => 1,
			'away_periods'              => '[]',
			'join_date'                 => null,
			'leave_date'                => null,
		);
		$part            = array(
			'meeting_week_id'    => 'week-3',
			'part_type'          => 'talk',
			'section'            => 'treasures',
			'min_rating'         => 3,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week            = array(
			'id'        => 'week-3',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$context         = array(
			'roles'      => array(),
			'chairmanId' => null,
		);
		$adjacent_repeat = array(
			'adjacentTypes' => array( 'speaker-a' => array( 'talk' => true ) ),
		);

		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, true, null, $adjacent_repeat, $context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $adjacent_repeat, $context ) );
		self::assertTrue( $method->invoke( null, $participant, $part, 'speaker', $week, true, null, array( 'adjacentTypes' => array() ), $context ) );
		self::assertTrue( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, array( 'adjacentTypes' => array() ), $context ) );
	}

	public function test_adjacent_repeat_key_separates_the_cbs_conductor_from_the_cbs_reader(): void {
		$method = new ReflectionMethod( Schedule::class, 'adjacent_repeat_key' );

		self::assertSame( 'cbs:conductor', $method->invoke( null, 'cbs', 'conductor' ) );
		self::assertSame( 'cbs:reader', $method->invoke( null, 'cbs', 'reader' ) );
		self::assertSame( 'talk', $method->invoke( null, 'talk', 'speaker' ) );
		self::assertSame( 'localNeeds', $method->invoke( null, 'localNeeds', 'speaker' ) );
		// One ministry demonstration keeps a single key on purpose, so the
		// student and assistant halves still block each other week to week.
		self::assertSame( 'conversation', $method->invoke( null, 'conversation', 'student' ) );
		self::assertSame( 'conversation', $method->invoke( null, 'conversation', 'assistant' ) );
	}

	public function test_adjacent_week_cbs_duty_blocks_only_the_same_cbs_role(): void {
		$method      = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                        => 'brother-a',
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'rating'                    => 3,
			'gender'                    => 'M',
			'is_approved_cbs'           => 1,
			'is_approved_reader'        => 1,
			'away_periods'              => '[]',
			'join_date'                 => null,
			'leave_date'                => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-3',
			'part_type'          => 'cbs',
			'section'            => 'living',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-3',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);
		$conducted   = array( 'adjacentTypes' => array( 'brother-a' => array( 'cbs:conductor' => true ) ) );
		$read        = array( 'adjacentTypes' => array( 'brother-a' => array( 'cbs:reader' => true ) ) );

		// Conducting in an adjacent week leaves the reader slot open, for both
		// auto-fill and manual assignment.
		self::assertTrue( $method->invoke( null, $participant, $part, 'reader', $week, true, null, $conducted, $context ) );
		self::assertTrue( $method->invoke( null, $participant, $part, 'reader', $week, false, null, $conducted, $context ) );
		// Reading in an adjacent week leaves the conductor slot open.
		self::assertTrue( $method->invoke( null, $participant, $part, 'conductor', $week, true, null, $read, $context ) );
		self::assertTrue( $method->invoke( null, $participant, $part, 'conductor', $week, false, null, $read, $context ) );
		// Each role still blocks a consecutive repeat of itself.
		self::assertFalse( $method->invoke( null, $participant, $part, 'conductor', $week, true, null, $conducted, $context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'conductor', $week, false, null, $conducted, $context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'reader', $week, true, null, $read, $context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'reader', $week, false, null, $read, $context ) );
	}

	public function test_rating_floor_and_meeting_part_exclusion_are_authoritative(): void {
		$method      = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                             => 'speaker-a',
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'recommendation_percentage'      => 100,
			'rating'                         => 3,
			'gender'                         => 'M',
			'is_approved_treasures'          => 1,
			'away_periods'                   => '[]',
			'join_date'                      => null,
			'leave_date'                     => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'talk',
			'section'            => 'treasures',
			'min_rating'         => 4,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array( 'adjacentTypes' => array() );
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);

		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		$participant['rating'] = 4;
		self::assertTrue( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		$participant['is_excluded_from_meeting_parts'] = 1;
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, true, null, $history, $context ) );
	}

	public function test_bible_reading_and_student_talk_assignments_are_male_only(): void {
		$eligible    = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                             => 'student-a',
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'recommendation_percentage'      => 100,
			'rating'                         => 5,
			'gender'                         => 'F',
			'is_approved_bible_reading'      => 1,
			'is_approved_talk'               => 1,
			'away_periods'                   => '[]',
			'join_date'                      => null,
			'leave_date'                     => null,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array( 'adjacentTypes' => array() );
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);
		$bible       = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'bibleReading',
			'section'            => 'treasures',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$talk        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'talk',
			'section'            => 'ministry',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);

		self::assertFalse( $eligible->invoke( null, $participant, $bible, 'student', $week, false, null, $history, $context ) );
		self::assertFalse( $eligible->invoke( null, $participant, $talk, 'student', $week, false, null, $history, $context ) );
		$participant['gender'] = 'M';
		self::assertTrue( $eligible->invoke( null, $participant, $bible, 'student', $week, false, null, $history, $context ) );
		self::assertTrue( $eligible->invoke( null, $participant, $talk, 'student', $week, false, null, $history, $context ) );
	}

	public function test_the_study_point_is_for_student_parts_and_leaves_saved_versions_alone(): void {
		$part_values = new ReflectionMethod( Schedule::class, 'part_values' );
		$values      = static fn( array $input, bool $creating = true ): array => $part_values->invoke(
			null,
			$input + ( $creating ? array(
				'section'    => 'ministry',
				'partNumber' => 4,
				'title'      => 'Talk',
				'partType'   => 'talk',
			) : array() ),
			$creating
		);
		self::assertSame( 'th study 10', $values( array( 'studyPoint' => ' th study 10 ' ) )['study_point'] );
		self::assertNull( $values( array( 'studyPoint' => '' ) )['study_point'] );
		self::assertNull( $values( array( 'studyPoint' => null ) )['study_point'] );
		// A talk in Living as Christians is not a student's.
		self::assertNull(
			$values(
				array(
					'studyPoint' => 'th study 10',
					'section'    => 'living',
				)
			)['study_point']
		);
		// An older page that does not send it changes nothing.
		self::assertArrayNotHasKey( 'study_point', $values( array() ) );
		self::assertArrayNotHasKey( 'study_point', $values( array( 'title' => 'New title' ), false ) );
		try {
			$values( array( 'studyPoint' => str_repeat( 'x', 121 ) ) );
			self::fail( 'A study point over 120 characters was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}

		// Versions saved before a study point was typed in can still be restored.
		$part = array(
			'id'                  => 'part-a',
			'meeting_week_id'     => 'week-a',
			'section'             => 'treasures',
			'part_number'         => 3,
			'title'               => 'Bible Reading',
			'duration'            => 4,
			'part_type'           => 'bibleReading',
			'requires_assistant'  => 0,
			'min_rating'          => 1,
			'song_number'         => null,
			'delegated'           => 0,
			'start_time_override' => null,
			'is_placeholder'      => 0,
		);
		$week = array(
			'id'            => 'week-a',
			'week_date'     => 'JULY 2',
			'bible_reading' => 'PSALMS 1',
			'month'         => 7,
			'year'          => 2026,
		);
		$hash = new ReflectionMethod( Schedule::class, 'month_state_hashes' );
		self::assertSame(
			$hash->invoke( null, array( $week ), array( $part ), array() )['structureHash'],
			$hash->invoke( null, array( $week ), array( $part + array( 'study_point' => 'th study 10' ) ), array() )['structureHash']
		);

		$shape = new ReflectionMethod( Schedule::class, 'shape_part' );
		self::assertNull( $shape->invoke( null, $part )['studyPoint'] );
		self::assertSame( 'th study 10', $shape->invoke( null, $part + array( 'study_point' => 'th study 10' ) )['studyPoint'] );
	}

	public function test_living_video_parts_have_an_optional_presenter_and_stay_in_living(): void {
		$part_values = new ReflectionMethod( Schedule::class, 'part_values' );
		$stored      = $part_values->invoke(
			null,
			array(
				'section'    => 'living',
				'partNumber' => 13,
				'title'      => 'Governing Body Update No.6',
				'partType'   => 'livingVideo',
				'duration'   => 16,
			),
			true
		);
		self::assertSame( 'livingVideo', $stored['part_type'] );
		self::assertSame( 'living', $stored['section'] );
		$roles_for_part = new ReflectionMethod( Schedule::class, 'roles_for_part' );
		self::assertSame(
			array( 'speaker' ),
			$roles_for_part->invoke(
				null,
				array(
					'part_type'          => 'livingVideo',
					'requires_assistant' => 0,
				)
			)
		);

		$role_valid = new ReflectionMethod( Schedule::class, 'role_valid_for_part' );
		self::assertTrue(
			$role_valid->invoke(
				null,
				array( 'part_type' => 'livingVideo' ),
				'speaker'
			)
		);
		self::assertFalse(
			$role_valid->invoke(
				null,
				array( 'part_type' => 'livingVideo' ),
				'student'
			)
		);

		try {
			$part_values->invoke(
				null,
				array(
					'section'    => 'ministry',
					'partNumber' => 6,
					'title'      => 'Misplaced video',
					'partType'   => 'livingVideo',
				),
				true
			);
			self::fail( 'A video part outside Living as Christians was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'video_section_required', $error->error_code() );
		}

		// Exports fall back to the chairman when no presenter is assigned via the shared resolver.
		$export = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Schedule_Export.php' );
		self::assertSame( 1, substr_count( $export, "case 'livingVideo':" ) );
		self::assertSame( 1, substr_count( $export, 'self::assignment_name( $part, \'speaker\', false );' ) );
		self::assertSame( 3, substr_count( $export, 'self::resolve_part_assignee(' ) );

		// Auto-fill leaves video parts to the chairman default.
		$schedule = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		self::assertStringContainsString( '\'livingVideo\' !== ( $part[\'part_type\'] ?? null )', $schedule );
	}

	public function test_what_would_you_say_uses_a_speaker_slot_and_requires_its_appointed_approval(): void {
		$part_values = new ReflectionMethod( Schedule::class, 'part_values' );
		$stored      = $part_values->invoke(
			null,
			array(
				'section'    => 'ministry',
				'partNumber' => 6,
				'title'      => 'What Would You Say?',
				'partType'   => 'whatWouldYouSay',
				'duration'   => 6,
			),
			true
		);
		self::assertSame( 'whatWouldYouSay', $stored['part_type'] );
		self::assertSame( 0, $stored['requires_assistant'] );
		self::assertSame( 1, $stored['min_rating'] );
		$roles_for_part = new ReflectionMethod( Schedule::class, 'roles_for_part' );
		self::assertSame(
			array( 'speaker' ),
			$roles_for_part->invoke(
				null,
				array(
					'part_type'          => 'whatWouldYouSay',
					'requires_assistant' => 0,
				)
			)
		);

		$eligible    = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                                  => 'appointed-brother',
			'active'                              => 1,
			'is_excluded_from_meeting_parts'      => 0,
			'recommendation_percentage'           => 100,
			'rating'                              => 1,
			'gender'                              => 'M',
			'is_elder'                            => 1,
			'is_ministerial_servant'              => 0,
			'is_approved_what_would_you_say'      => 1,
			'away_periods'                        => '[]',
			'join_date'                           => null,
			'leave_date'                          => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'whatWouldYouSay',
			'section'            => 'ministry',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'SEPTEMBER 24',
			'month'     => 9,
			'year'      => 2026,
		);
		$history     = array( 'adjacentTypes' => array() );
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);

		self::assertTrue( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		self::assertTrue( $eligible->invoke( null, $participant, $part, 'speaker', $week, true, null, $history, $context ) );
		$participant['is_elder']               = 0;
		$participant['is_ministerial_servant'] = 1;
		self::assertTrue( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		$participant['is_ministerial_servant'] = 0;
		self::assertFalse( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		$participant['is_elder']                       = 1;
		$participant['is_approved_what_would_you_say'] = 0;
		self::assertFalse( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		$participant['is_approved_what_would_you_say'] = 1;
		$participant['gender']                         = 'F';
		self::assertFalse( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
	}

	public function test_auto_ministry_demonstrations_require_pairable_same_gender_candidates_and_prefer_sisters(): void {
		$counterpart = new ReflectionMethod( Schedule::class, 'auto_ministry_counterpart_gender' );
		$allowed     = new ReflectionMethod( Schedule::class, 'auto_ministry_gender_allowed' );
		$pairable    = new ReflectionMethod( Schedule::class, 'pairable_auto_ministry_students' );
		$prioritize  = new ReflectionMethod( Schedule::class, 'prioritize_auto_ministry_pair_candidates' );
		$part        = array(
			'id'                 => 'part-conversation',
			'section'            => 'ministry',
			'part_type'          => 'conversation',
			'requires_assistant' => 1,
		);
		$participants = array(
			'female-a' => array(
				'id'     => 'female-a',
				'gender' => 'F',
			),
			'female-b' => array(
				'id'     => 'female-b',
				'gender' => 'F',
			),
			'male-a'   => array(
				'id'     => 'male-a',
				'gender' => 'M',
			),
			'male-b'   => array(
				'id'     => 'male-b',
				'gender' => 'M',
			),
		);

		self::assertNull( $counterpart->invoke( null, $part, 'student', array(), $participants ) );
		self::assertTrue( $allowed->invoke( null, $participants['female-a'], $part, 'student', null ) );
		self::assertFalse( $allowed->invoke( null, $participants['male-a'], $part, 'student', null ) );
		self::assertFalse( $allowed->invoke( null, $participants['female-a'], $part, 'assistant', null ) );

		$student_map = array(
			'part-conversation' => array( 'student' => 'female-a' ),
		);
		$student_gender = $counterpart->invoke( null, $part, 'assistant', $student_map, $participants );
		self::assertSame( 'F', $student_gender );
		self::assertTrue( $allowed->invoke( null, $participants['female-b'], $part, 'assistant', $student_gender ) );
		self::assertFalse( $allowed->invoke( null, $participants['male-a'], $part, 'assistant', $student_gender ) );

		$assistant_map = array(
			'part-conversation' => array( 'assistant' => 'male-a' ),
		);
		$assistant_gender = $counterpart->invoke( null, $part, 'student', $assistant_map, $participants );
		self::assertSame( 'M', $assistant_gender );
		self::assertTrue( $allowed->invoke( null, $participants['male-b'], $part, 'student', $assistant_gender ) );
		self::assertFalse( $allowed->invoke( null, $participants['female-a'], $part, 'student', $assistant_gender ) );

		$explaining              = $part;
		$explaining['part_type'] = 'explainingBeliefs';
		self::assertTrue( $allowed->invoke( null, $participants['male-a'], $explaining, 'student', null ) );
		$fair_order = array(
			$participants['female-a'],
			$participants['male-a'],
			$participants['male-b'],
			$participants['female-b'],
		);
		self::assertSame(
			array( 'male-a', 'male-b', 'female-a', 'female-b' ),
			array_column(
				$prioritize->invoke(
					null,
					$fair_order,
					array( 'previousWeek' => array( 'female-b' => true ) )
				),
				'id'
			)
		);
		self::assertSame(
			array( 'male-a', 'male-b' ),
			array_column(
				$pairable->invoke(
					null,
					array(
						$participants['female-a'],
						$participants['male-a'],
						$participants['male-b'],
					)
				),
				'id'
			)
		);
	}

	public function test_explaining_beliefs_demonstrations_allow_both_genders_but_solo_talks_remain_male_only(): void {
		$eligible = new ReflectionMethod( Schedule::class, 'eligible' );
		$week     = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history  = array( 'adjacentTypes' => array() );
		$context  = array(
			'roles'      => array(),
			'chairmanId' => null,
		);
		$demo     = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'explainingBeliefs',
			'section'            => 'ministry',
			'min_rating'         => 1,
			'requires_assistant' => 1,
			'delegated'          => 0,
		);
		$talk     = $demo;
		$talk['requires_assistant'] = 0;
		$participant = array(
			'id'                              => 'student-a',
			'active'                          => 1,
			'is_excluded_from_meeting_parts'  => 0,
			'recommendation_percentage'       => 100,
			'rating'                          => 5,
			'gender'                          => 'F',
			'is_approved_explaining_beliefs'  => 1,
			'away_periods'                    => '[]',
			'join_date'                       => null,
			'leave_date'                      => null,
		);

		self::assertTrue( $eligible->invoke( null, $participant, $demo, 'student', $week, true, null, $history, $context ) );
		self::assertTrue( $eligible->invoke( null, $participant, $demo, 'assistant', $week, false, null, $history, $context ) );
		self::assertFalse( $eligible->invoke( null, $participant, $talk, 'student', $week, false, null, $history, $context ) );

		$participant['gender'] = 'M';
		self::assertTrue( $eligible->invoke( null, $participant, $demo, 'student', $week, true, null, $history, $context ) );
		self::assertTrue( $eligible->invoke( null, $participant, $talk, 'student', $week, false, null, $history, $context ) );
	}

	public function test_auto_assign_applies_ministry_pair_policy_before_and_after_locked_revalidation(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$start  = (int) strpos( $source, 'public static function auto_assign( string $week_id )' );
		$end    = (int) strpos( $source, 'private static function part_assignment_shape_changed', $start );
		$method = substr( $source, $start, $end - $start );

		self::assertSame( 2, substr_count( $method, 'self::auto_ministry_gender_allowed(' ) );
		self::assertStringContainsString( 'self::pairable_auto_ministry_students( $candidates )', $method );
		self::assertStringContainsString( 'self::prioritize_auto_ministry_pair_candidates( $candidates, $history )', $method );
		self::assertStringContainsString( '$pending_ministry_students', $method );
		self::assertStringContainsString( '$assignment_participant_by_slot', $method );
	}

	public function test_zero_frequency_blocks_only_auto_and_weighting_reduces_selection_rate(): void {
		$eligible    = new ReflectionMethod( Schedule::class, 'eligible' );
		$score       = new ReflectionMethod( Schedule::class, 'score' );
		$participant = array(
			'id'                             => 'speaker-a',
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'recommendation_percentage'      => 0,
			'rating'                         => 5,
			'gender'                         => 'M',
			'is_approved_treasures'          => 1,
			'away_periods'                   => '[]',
			'join_date'                      => null,
			'leave_date'                     => null,
			'last_assigned_date'             => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'talk',
			'section'            => 'treasures',
			'min_rating'         => 3,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array(
			'month'         => array( 'speaker-a' => 1 ),
			'type'          => array( 'speaker-a|talk:treasures' => 1 ),
			'total'         => array( 'speaker-a' => 1 ),
			'adjacentTypes' => array(),
		);
		$context     = array(
			'roles'      => array(),
			'chairmanId' => null,
		);

		self::assertTrue( $eligible->invoke( null, $participant, $part, 'speaker', $week, false, null, $history, $context ) );
		self::assertFalse( $eligible->invoke( null, $participant, $part, 'speaker', $week, true, null, $history, $context ) );
		$participant['recommendation_percentage'] = 100;
		$full                                     = $score->invoke( null, $participant, $part, 'speaker', $history, 'week-1' );
		$participant['recommendation_percentage'] = 25;
		$rare                                     = $score->invoke( null, $participant, $part, 'speaker', $history, 'week-1' );
		self::assertGreaterThan( $full[0], $rare[0] );
		self::assertGreaterThan( $full[1], $rare[1] );
		self::assertGreaterThan( $full[2], $rare[2] );
	}

	public function test_local_needs_requires_the_approval_flag_including_for_chairmen(): void {
		// Per the maintainer decision recorded in the #87 review, Local Needs
		// always requires is_approved_local_needs; there is no chairman waiver and
		// no week-chairman repeat exemption.
		$method      = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'id'                             => 'chair-a',
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'recommendation_percentage'      => 100,
			'rating'                         => 5,
			'gender'                         => 'M',
			'is_approved_chairman'           => 1,
			'is_approved_local_needs'        => 0,
			'away_periods'                   => '[]',
			'join_date'                      => null,
			'leave_date'                     => null,
		);
		$part        = array(
			'meeting_week_id'    => 'week-1',
			'part_type'          => 'localNeeds',
			'section'            => 'living',
			'min_rating'         => 1,
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 16',
			'month'     => 7,
			'year'      => 2026,
		);
		$history     = array( 'adjacentTypes' => array( 'chair-a' => array( 'localNeeds' => true ) ) );
		$empty       = array( 'adjacentTypes' => array() );
		$own_context = array(
			'roles'      => array( 'chair-a' => array( 'chairman' ) ),
			'chairmanId' => 'chair-a',
		);
		$other       = array(
			'roles'      => array(),
			'chairmanId' => 'chair-b',
		);

		// Approved chairman without the local-needs flag is never eligible, even
		// as this week's chairman, manual or automatic.
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $empty, $own_context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $empty, $other ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, true, null, $empty, $own_context ) );

		// With the flag, eligibility follows the normal approval + repeat rules —
		// the week chairman gets no repeat exemption.
		$participant['is_approved_local_needs'] = 1;
		self::assertTrue( $method->invoke( null, $participant, $part, 'speaker', $week, false, null, $empty, $own_context ) );
		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', $week, true, null, $history, $own_context ) );
	}

	public function test_manual_candidate_order_matches_frequency_then_oldest_assignment(): void {
		$method = new ReflectionMethod( Schedule::class, 'compare_eligible_candidates' );
		$rows   = array(
			array(
				'id'                       => 'rare',
				'firstName'                => 'Rare',
				'lastName'                 => 'Person',
				'recommendationPercentage' => 25,
				'lastAssignedDate'         => null,
			),
			array(
				'id'                       => 'recent',
				'firstName'                => 'Recent',
				'lastName'                 => 'Person',
				'recommendationPercentage' => 100,
				'lastAssignedDate'         => '2026-07-01 00:00:00',
			),
			array(
				'id'                       => 'never',
				'firstName'                => 'Never',
				'lastName'                 => 'Person',
				'recommendationPercentage' => 100,
				'lastAssignedDate'         => null,
			),
			array(
				'id'                       => 'old',
				'firstName'                => 'Old',
				'lastName'                 => 'Person',
				'recommendationPercentage' => 100,
				'lastAssignedDate'         => '2026-01-01 00:00:00',
			),
		);
		usort( $rows, static fn ( array $left, array $right ): int => $method->invoke( null, $left, $right ) );
		self::assertSame( array( 'never', 'old', 'recent', 'rare' ), array_column( $rows, 'id' ) );
	}

	public function test_delegated_parts_are_authoritatively_ineligible(): void {
		$method      = new ReflectionMethod( Schedule::class, 'eligible' );
		$participant = array(
			'active'                    => 1,
			'recommendation_percentage' => 100,
		);
		$part        = array( 'delegated' => 1 );

		self::assertFalse( $method->invoke( null, $participant, $part, 'speaker', array(), false ) );
	}

	public function test_schedule_parity_contracts_are_wired_to_routes_and_mutations(): void {
		$schedule = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$settings = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Settings.php' );
		$routes   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );

		self::assertStringContainsString( 'Settings::assignment_orders_for_rules()', $schedule );
		self::assertStringContainsString( "\$assignment_orders['chairman']", $schedule );
		self::assertStringContainsString( "\$assignment_orders['cbsConductor']", $schedule );
		self::assertStringContainsString( "'conductor' === \$role && 'cbs' === \$part['part_type']", $schedule );
		self::assertStringNotContainsString( "'reader' === \$role && 'cbs' === \$part['part_type'] && array() !== \$cbs_conductor_order", $schedule );
		self::assertStringContainsString( "'lastCbsConductorId'", $schedule );
		self::assertStringContainsString( "Security::require_cap( 'clm_manage_meeting_program' );", $settings );
		self::assertStringContainsString( "! empty( \$part['delegated'] )", $schedule );
		self::assertStringContainsString( "'/parts/(?P<id>[A-Za-z0-9_-]{1,64})/eligible'", $routes );
		self::assertStringContainsString( "'candidates' => Schedule::eligible_candidates", $routes );
		self::assertStringContainsString( "get_param( 'includeSameWeekConflicts' )", $routes );
		self::assertStringContainsString( "'allowSameWeekConflict'", $routes );
		self::assertStringContainsString( "'sameWeekConflictToken'", $routes );
		self::assertStringContainsString( "'consecutiveFallbacks'", $schedule );
	}

	public function test_chairman_cascade_action_repairs_and_clears_derived_slots(): void {
		$method = new ReflectionMethod( Schedule::class, 'chairman_cascade_action' );

		self::assertSame( 'create', $method->invoke( null, null, 'chair-b', false ) );
		self::assertSame( 'update', $method->invoke( null, array( 'participant_id' => 'chair-a' ), 'chair-b', false ) );
		self::assertSame( 'none', $method->invoke( null, array( 'participant_id' => 'chair-b' ), 'chair-b', false ) );
		self::assertSame( 'delete', $method->invoke( null, array( 'participant_id' => 'chair-a' ), null, false ) );
		self::assertSame( 'none', $method->invoke( null, null, null, false ) );
	}

	public function test_chairman_cascade_action_follows_what_the_chairman_row_waits_for(): void {
		$method  = new ReflectionMethod( Schedule::class, 'chairman_cascade_action' );
		$waiting = array(
			'participant_id' => 'chair-b',
			'is_draft'       => '1',
		);
		$visible = array( 'is_draft' => '0' ) + $waiting;

		self::assertSame( 'none', $method->invoke( null, $waiting, 'chair-b', true ) );
		self::assertSame( 'mark', $method->invoke( null, $waiting, 'chair-b', false ) );
		self::assertSame( 'mark', $method->invoke( null, $visible, 'chair-b', true ) );
		self::assertSame( 'update', $method->invoke( null, $waiting, 'chair-a', true ) );
		self::assertSame( 'delete', $method->invoke( null, $waiting, null, false ) );
	}

	public function test_conflicting_primary_chairmen_fail_closed(): void {
		$method = new ReflectionMethod( Schedule::class, 'chairman_from_assignments' );
		$parts  = array(
			array(
				'id'        => 'chair-part-a',
				'part_type' => 'chairman',
			),
			array(
				'id'        => 'chair-part-b',
				'part_type' => 'chairman',
			),
		);

		self::assertSame(
			'chair-a',
			$method->invoke(
				null,
				$parts,
				array(
					array(
						'meeting_part_id' => 'chair-part-a',
						'participant_id'  => 'chair-a',
						'role'            => 'chairman',
					),
					array(
						'meeting_part_id' => 'chair-part-b',
						'participant_id'  => 'chair-a',
						'role'            => 'chairman',
					),
				)
			)
		);
		self::assertNull(
			$method->invoke(
				null,
				$parts,
				array(
					array(
						'meeting_part_id' => 'chair-part-a',
						'participant_id'  => 'chair-a',
						'role'            => 'chairman',
					),
					array(
						'meeting_part_id' => 'chair-part-b',
						'participant_id'  => 'chair-b',
						'role'            => 'chairman',
					),
				)
			)
		);
	}

	public function test_assignment_mutations_share_the_week_lock_and_atomic_slot_setter(): void {
		$schedule    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$oversight   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Oversight.php' );
		$methodSlice = static function ( string $source, string $method, string $next ): string {
			$start = (int) strpos( $source, "public static function {$method}" );
			$end   = (int) strpos( $source, "public static function {$next}", $start );
			return substr( $source, $start, $end - $start );
		};

		$create = $methodSlice( $schedule, 'create_assignment', 'assignment' );
		$update = $methodSlice( $schedule, 'update_assignment', 'delete_assignment' );
		$delete = $methodSlice( $schedule, 'delete_assignment', 'set_assignment_slot' );
		$setter = $methodSlice( $schedule, 'set_assignment_slot', 'auto_assign' );
		foreach ( array( $create, $update, $delete, $setter ) as $mutation ) {
			self::assertStringContainsString( 'self::week_row( $week_id, true )', $mutation );
			self::assertStringContainsString( 'self::part_row(', $mutation );
		}
		self::assertLessThan( strpos( $create, 'self::participant_row(' ), strpos( $create, 'self::week_row( $week_id, true )' ) );
		self::assertLessThan( strpos( $update, 'self::assignment_row( $id, true )' ), strpos( $update, 'self::participant_row( $locked_participant_id, true )' ) );
		self::assertLessThan( strpos( $delete, 'self::assignment_row( $id, true )' ), strpos( $delete, 'self::participant_row( (string) $row_snapshot[\'participant_id\'], true )' ) );
		self::assertLessThan( strpos( $setter, 'self::assignment_slot_row( $part_id, $role, true, $classroom )' ), strpos( $setter, 'self::participant_row( $locked_participant_id, true )' ) );
		self::assertStringContainsString( 'self::assert_assignment_snapshot(', $update );
		self::assertStringContainsString( 'self::assert_assignment_snapshot(', $delete );
		self::assertStringContainsString( 'self::assert_expected_assignment_slot(', $setter );
		foreach ( array( $create, $update, $delete, $setter ) as $mutation ) {
			self::assertStringContainsString( 'self::assert_assignment_slot_mutable(', $mutation );
		}

		$upsert = $methodSlice( $oversight, 'upsert_assignment', 'talks' );
		self::assertStringContainsString( 'Schedule::revisioned_set_assignment_slot( $input )', $upsert );
		self::assertStringNotContainsString( "Installer::table( 'assignments' )", $upsert );
		self::assertStringNotContainsString( 'SELECT id FROM %i', $upsert );
	}

	public function test_chairman_mutations_sync_cascades_and_auto_refreshes_after_lock(): void {
		$source      = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$createStart = (int) strpos( $source, 'public static function create_assignment' );
		$updateStart = (int) strpos( $source, 'public static function update_assignment' );
		$deleteStart = (int) strpos( $source, 'public static function delete_assignment' );
		$setterStart = (int) strpos( $source, 'public static function set_assignment_slot' );
		$autoStart   = (int) strpos( $source, 'public static function auto_assign( string $week_id )' );
		$autoEnd     = (int) strpos( $source, 'private static function part_values', $autoStart );
		$syncStart   = (int) strpos( $source, 'private static function sync_chairman_cascades' );
		$syncEnd     = (int) strpos( $source, 'private static function chairman_cascade_action', $syncStart );
		$guardStart  = (int) strpos( $source, 'private static function locked_auto_assign_candidate_states' );
		$guardEnd    = (int) strpos( $source, 'public static function available_for_rules', $guardStart );
		$create      = substr( $source, $createStart, $updateStart - $createStart );
		$update      = substr( $source, $updateStart, $deleteStart - $updateStart );
		$delete      = substr( $source, $deleteStart, $setterStart - $deleteStart );
		$auto        = substr( $source, $autoStart, $autoEnd - $autoStart );
		$sync        = substr( $source, $syncStart, $syncEnd - $syncStart );
		$guard       = substr( $source, $guardStart, $guardEnd - $guardStart );

		self::assertStringContainsString( 'self::sync_chairman_cascades(', $create );
		self::assertStringContainsString( 'self::sync_chairman_cascades(', $update );
		self::assertStringContainsString( 'self::sync_chairman_cascades(', $delete );
		self::assertGreaterThanOrEqual( 2, substr_count( $auto, 'self::sync_chairman_cascades(' ) );
		self::assertLessThan( strpos( $auto, '$weekly_roles' ), strpos( $auto, '$cascade_changes   = $can_sync_chairman' ) );
		$lockedCandidate = (int) strpos( $auto, 'self::participant_rows_for_ids( $lock_ids, true, true, true )' );
		$assignmentBulk = (int) strpos( $auto, 'self::locked_auto_assign_candidate_states(', $lockedCandidate );
		$supportBulk    = (int) strpos( $auto, 'self::locked_auto_assign_support_participants(', $assignmentBulk );
		$slotLoop       = (int) strpos( $auto, 'foreach ( $assignment_parts as $part )', $supportBulk );
		self::assertTrue( $lockedCandidate < $assignmentBulk && $assignmentBulk < $supportBulk && $supportBulk < $slotLoop );
		self::assertSame( 1, substr_count( $auto, 'self::locked_auto_assign_candidate_states(' ) );
		self::assertSame( 1, substr_count( $auto, 'self::locked_auto_assign_support_participants(' ) );
		self::assertStringNotContainsString( 'self::locked_participant_assignment_state(', $auto );
		self::assertStringNotContainsString( 'self::has_support_duty(', substr( $auto, $slotLoop ) );
		self::assertStringContainsString( 'FOR UPDATE', $guard );
		self::assertStringContainsString( 'ORDER BY BINARY a.id', $guard );
		self::assertStringContainsString( "'adjacentWeekIds'", $source );
		self::assertStringContainsString( 'in_array( (int) $locked_participant[\'group_id\'], $groups, true )', $auto );
		self::assertSame( 1, substr_count( $auto, 'self::participant_rows_for_ids( $lock_ids, true, true, true )' ) );
		self::assertStringNotContainsString( 'self::locked_participant_row_or_null(', $auto );
		self::assertStringContainsString( '$recent_fallbacks[]', $auto );
		self::assertStringContainsString( 'if ( ! $chosen && array() !== $recent_fallbacks )', $auto );
		$displacedLock = (int) strpos( $sync, '$participant = self::participant_row( $participant_id, true )' );
		$scopeCheck    = (int) strpos( $sync, 'Security::require_group( self::stored_assignment_group_id( $assignment )', $displacedLock );
		$assignmentLock = (int) strpos( $sync, "self::assignment_slot_row( \$part_id, 'chairman', true )" );
		$writeLoop     = (int) strpos( $sync, 'foreach ( $operations as $operation )' );
		self::assertGreaterThan( $displacedLock, $scopeCheck );
		self::assertGreaterThan( $scopeCheck, $assignmentLock );
		self::assertGreaterThan( $assignmentLock, $writeLoop );
	}

	public function test_week_and_part_mutations_serialize_with_auto_assignment(): void {
		$source      = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		$methodSlice = static function ( string $method, string $next ) use ( $source ): string {
			$start = (int) strpos( $source, "public static function {$method}" );
			$end   = (int) strpos( $source, "public static function {$next}", $start );
			return substr( $source, $start, $end - $start );
		};

		foreach (
			array(
				$methodSlice( 'update_week', 'delete_week' ),
				$methodSlice( 'delete_week', 'create_part' ),
				$methodSlice( 'create_part', 'part' ),
				$methodSlice( 'update_part', 'delete_part' ),
				$methodSlice( 'delete_part', 'create_assignment' ),
			) as $mutation
		) {
			self::assertStringContainsString( 'Db::transaction(', $mutation );
			self::assertStringContainsString( 'self::week_row(', $mutation );
			self::assertStringContainsString( ', true )', $mutation );
		}

		$shape = new ReflectionMethod( Schedule::class, 'part_assignment_shape_changed' );
		self::assertFalse(
			$shape->invoke(
				null,
				array(
					'part_type' => 'talk',
					'section'   => 'living',
				),
				array( 'title' => 'New title' )
			)
		);
		self::assertTrue(
			$shape->invoke(
				null,
				array(
					'part_type' => 'chairman',
					'section'   => 'living',
				),
				array( 'part_type' => 'talk' )
			)
		);
		$update_part = $methodSlice( 'update_part', 'delete_part' );
		self::assertStringContainsString( 'part_has_assignments', $update_part );
		self::assertStringContainsString( 'self::part_assignment_participant_rows( $id, false )', $update_part );
		self::assertStringContainsString( 'self::part_assignment_participant_rows( $id, true )', $update_part );
		self::assertLessThan(
			strpos( $update_part, 'self::part_assignment_participant_rows( $id, true )' ),
			strpos( $update_part, 'self::participant_row( $participant_id, true )' )
		);
		self::assertStringContainsString( 'self::sync_chairman_cascades(', $update_part );
	}

	public function test_every_schedule_writer_revalidates_access_and_archived_state_under_one_mutex(): void {
		$source = file( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' );
		self::assertIsArray( $source );
		$method_source = static function ( string $method ) use ( $source ): string {
			$reflection = new ReflectionMethod( Schedule::class, $method );
			return implode(
				'',
				array_slice(
					$source,
					$reflection->getStartLine() - 1,
					$reflection->getEndLine() - $reflection->getStartLine() + 1
				)
			);
		};

		$lock = $method_source( 'with_schedule_write_lock' );
		self::assertLessThan(
			strpos( $lock, 'Security::require_fresh_cap(' ),
			strpos( $lock, 'Access::with_provisioning_lock(' )
		);
		self::assertLessThan(
			strpos( $lock, 'Support_Digest_Lock::with(' ),
			strpos( $lock, 'Security::require_fresh_cap(' )
		);
		$event_transaction = $method_source( 'with_event_stable_transaction' );
		self::assertLessThan(
			strpos( $event_transaction, 'Db::transaction(' ),
			strpos( $event_transaction, 'Support_Digest_Lock::with(' )
		);
		foreach ( array( 'auto_assign_month', 'restore_month_revision' ) as $method ) {
			self::assertStringContainsString( 'self::with_event_stable_transaction(', $method_source( $method ), $method );
		}
		foreach (
			array(
				'create_week',
				'update_week',
				'delete_week',
				'create_part',
				'update_part',
				'delete_part',
				'create_assignment',
				'update_assignment',
			) as $method
		) {
			$body = $method_source( $method );
			self::assertStringContainsString( 'self::with_schedule_write_lock(', $body, $method );
			self::assertStringContainsString( 'self::assert_active_week_period(', $body, $method );
		}
		foreach (
			array(
				'auto_assign'         => array(
					'helper' => 'auto_assign_with_history',
					'call'   => 'self::auto_assign_with_history( $week_id, null )',
				),
				'delete_assignment'   => array(
					'helper' => 'delete_assignment_authorized',
					'call'   => 'self::delete_assignment_authorized( $id, true );',
				),
				'set_assignment_slot' => array(
					'helper' => 'set_assignment_slot_authorized',
					'call'   => 'self::set_assignment_slot_authorized( $input, true )',
				),
			) as $method => $delegation
		) {
			self::assertStringContainsString( $delegation['call'], $method_source( $method ), $method );
			$helper = $method_source( $delegation['helper'] );
			self::assertStringContainsString( 'self::with_schedule_write_lock(', $helper, $delegation['helper'] );
			self::assertStringContainsString( 'self::assert_active_week_period(', $helper, $delegation['helper'] );
		}
		self::assertStringContainsString(
			'Security::require_browser_session();',
			$method_source( 'delete_assignment_authorized' )
		);
		self::assertStringContainsString(
			'delete_assignment_authorized( (string) $row[\'id\'], $require_browser_session )',
			$method_source( 'set_assignment_slot_authorized' )
		);
	}

	public function test_settings_write_rechecks_authorization_and_browser_session_inside_provisioning_mutex(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Settings.php' );
		$start  = (int) strpos( $source, 'public static function put(' );
		$put    = substr( $source, $start );

		$mutex   = (int) strpos( $put, 'Access::with_provisioning_lock(' );
		$fresh   = (int) strpos( $put, 'Security::require_fresh_cap(', $mutex );
		$session = (int) strpos( $put, 'Security::require_browser_session()', $fresh );
		$write   = (int) strpos( $put, 'Support_Digest_Lock::with(', $session );
		self::assertTrue( $mutex < $fresh && $fresh < $session && $session < $write );
	}

	public function test_bulk_locked_candidate_states_use_current_rows_and_ignore_dormant_circuit_cbs_slots(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public string $query      = '';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}

			public function get_results( string $query, mixed $output ): array {
				unset( $output );
				$this->query = $query;
				return array(
					array(
						'id'              => 'assignment-current-a',
						'participant_id'  => 'participant-a',
						'role'            => 'speaker',
						'part_type'       => 'talk',
						'meeting_week_id' => 'current',
					),
					array(
						'id'              => 'assignment-previous-a',
						'participant_id'  => 'participant-a',
						'role'            => 'speaker',
						'part_type'       => 'talk',
						'meeting_week_id' => 'previous',
					),
					array(
						'id'              => 'assignment-prayer-a',
						'participant_id'  => 'participant-a',
						'role'            => 'prayer',
						'part_type'       => 'prayer',
						'meeting_week_id' => 'previous',
					),
					array(
						'id'              => 'assignment-cascade-a',
						'participant_id'  => 'participant-a',
						'role'            => 'chairman',
						'part_type'       => 'openingComments',
						'meeting_week_id' => 'previous',
					),
					array(
						'id'              => 'assignment-next-a',
						'participant_id'  => 'participant-a',
						'role'            => 'speaker',
						'part_type'       => 'discussion',
						'meeting_week_id' => 'next',
					),
					array(
						'id'              => 'assignment-current-b',
						'participant_id'  => 'participant-b',
						'role'            => 'reader',
						'part_type'       => 'cbs',
						'meeting_week_id' => 'current',
					),
				);
			}
		};
		$GLOBALS['wpdb'] = $db;

		try {
			$method = new ReflectionMethod( Schedule::class, 'locked_auto_assign_candidate_states' );
			$states = $method->invoke( null, array( 'participant-b', 'participant-a' ), 'current', array( 'previous', 'next' ), 'previous', array( 'current' ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertStringContainsString( 'FOR UPDATE', $db->query );
		self::assertStringContainsString( 'ORDER BY BINARY a.id', $db->query );
		self::assertSame( array( 'speaker' ), $states['participant-a']['roles'] );
		self::assertTrue( $states['participant-a']['previousWeek'] );
		self::assertSame(
			array(
				'talk'       => true,
				'discussion' => true,
			),
			$states['participant-a']['adjacentTypes']
		);
		self::assertSame( array(), $states['participant-b']['roles'] );
		self::assertFalse( $states['participant-b']['previousWeek'] );
		self::assertSame( array(), $states['participant-b']['adjacentTypes'] );
	}

	public function test_bulk_locked_candidate_states_key_adjacent_cbs_duties_per_role(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public string $query      = '';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}

			public function get_results( string $query, mixed $output ): array {
				unset( $output );
				$this->query = $query;
				return array(
					array(
						'id'              => 'assignment-previous-conductor',
						'participant_id'  => 'participant-a',
						'role'            => 'conductor',
						'part_type'       => 'cbs',
						'meeting_week_id' => 'previous',
					),
					array(
						'id'              => 'assignment-next-reader',
						'participant_id'  => 'participant-b',
						'role'            => 'reader',
						'part_type'       => 'cbs',
						'meeting_week_id' => 'next',
					),
				);
			}
		};
		$GLOBALS['wpdb'] = $db;

		try {
			$method = new ReflectionMethod( Schedule::class, 'locked_auto_assign_candidate_states' );
			$states = $method->invoke( null, array( 'participant-a', 'participant-b' ), 'current', array( 'previous', 'next' ), 'previous', array() );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertSame( array( 'cbs:conductor' => true ), $states['participant-a']['adjacentTypes'] );
		self::assertSame( array( 'cbs:reader' => true ), $states['participant-b']['adjacentTypes'] );
	}

	public function test_bulk_locked_candidate_states_fail_closed_on_database_error(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = 'stale error';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}

			public function get_results( string $query, mixed $output ): null {
				unset( $query, $output );
				$this->last_error = 'Lock wait timeout exceeded';
				return null;
			}
		};
		$GLOBALS['wpdb'] = $db;

		try {
			$method = new ReflectionMethod( Schedule::class, 'locked_auto_assign_candidate_states' );
			$method->invoke( null, array( 'participant-a' ), 'current', array( 'previous' ), 'previous', array() );
			self::fail( 'Expected the current conflict read to fail closed.' );
		} catch ( ReflectionException $error ) {
			self::assertInstanceOf( RuntimeException::class, $error->getPrevious() );
			self::assertStringContainsString( 'conflicts', (string) $error->getPrevious()?->getMessage() );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'conflicts', $error->getMessage() );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_bulk_locked_support_state_uses_one_canonical_current_read(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public string $query      = '';
			/** @var list<mixed> */
			public array $args = array();

			public function prepare( string $query, mixed ...$args ): string {
				$this->query = $query;
				$this->args  = $args;
				return $query;
			}

			public function get_results( string $query, mixed $output ): array {
				unset( $query, $output );
				return array();
			}
		};
		$GLOBALS['wpdb'] = $db;

		try {
			$method = new ReflectionMethod( Schedule::class, 'locked_auto_assign_support_participants' );
			$result = $method->invoke( null, 'current', array( 'participant-b', 'participant-a' ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertSame( array(), $result );
		self::assertStringContainsString( 'FOR UPDATE', $db->query );
		self::assertStringContainsString( 'ORDER BY BINARY id', $db->query );
		self::assertSame( array( 'participant-a', 'participant-b' ), array_slice( $db->args, 2 ) );
	}

	public function test_rules_row_attaches_parsed_absence_periods_and_availability_falls_back_and_fails_closed(): void {
		$raw = array(
			'id'                        => 'person-parsed',
			'group_id'                  => 1,
			'away_periods'              => wp_json_encode(
				array(
					array(
						'start' => '2026-08-10',
						'end'   => '2026-08-14',
						'days'  => 'midweek',
						'note'  => 'Away',
					),
				)
			),
			'private_payload_encrypted' => null,
		);

		$rules = \CLM\OverseerSuite\Domain\Participants::rules_row( $raw );
		self::assertTrue( $rules['availabilityReadable'] );
		self::assertIsArray( $rules['away_periods_parsed'] );
		self::assertIsString( $rules['away_periods'] );
		self::assertFalse( Schedule::available_on_date_for_rules( $rules, '2026-08-13', 'midweek' ) );
		self::assertTrue( Schedule::available_on_date_for_rules( $rules, '2026-08-13', 'weekend' ) );
		self::assertTrue( Schedule::available_on_date_for_rules( $rules, '2026-08-20', 'midweek' ) );

		// Parsed periods take precedence without requiring away_periods JSON.
		$parsed_only = array(
			'away_periods_parsed' => $rules['away_periods_parsed'],
		);
		self::assertFalse( Schedule::available_on_date_for_rules( $parsed_only, '2026-08-13', 'midweek' ) );
		self::assertTrue( Schedule::available_on_date_for_rules( $parsed_only, '2026-08-20', 'midweek' ) );

		// Raw row without away_periods_parsed falls back to decoding away_periods JSON.
		self::assertFalse( Schedule::available_on_date_for_rules( $raw, '2026-08-13', 'midweek' ) );
		self::assertTrue( Schedule::available_on_date_for_rules( $raw, '2026-08-20', 'midweek' ) );

		// Fail-closed cases: unreadable flag, non-array parsed key, invalid scope.
		self::assertFalse( Schedule::available_on_date_for_rules( array( 'availabilityReadable' => false, 'away_periods_parsed' => array() ), '2026-08-20', 'midweek' ) );
		self::assertFalse( Schedule::available_on_date_for_rules( array( 'away_periods_parsed' => 'invalid' ), '2026-08-20', 'midweek' ) );
		self::assertFalse(
			Schedule::available_on_date_for_rules(
				array(
					'away_periods_parsed' => array(
						array(
							'start' => '2026-08-01',
							'end'   => '2026-08-31',
							'days'  => 'not-a-valid-scope',
						),
					),
				),
				'2026-08-20',
				'midweek'
			)
		);
	}

	public function test_available_for_rules_uses_pre_resolved_operational_state_without_re_querying(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$GLOBALS['wpdb'] = $db;
		$week            = array(
			'id'        => 'week-1',
			'week_date' => 'AUGUST 27',
			'month'     => 8,
			'year'      => 2026,
		);
		$away_midweek    = array(
			'away_periods_parsed' => array(
				array(
					'start' => '2026-08-27',
					'end'   => '2026-08-27',
					'days'  => 'midweek',
					'note'  => '',
				),
			),
		);
		$available_row   = array(
			'away_periods_parsed' => array(),
		);

		try {
			$state       = Schedule::operational_week_state_for_rules( $week );
			$db->queries = array();

			self::assertIsArray( $state );
			self::assertFalse( Schedule::available_for_rules( $away_midweek, $week, false, $state ) );
			self::assertTrue( Schedule::available_for_rules( $available_row, $week, false, $state ) );
			self::assertSame( array(), $db->queries );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_cancelled_assignment_recency_overrides_reads_every_week_and_only_events_in_their_date_range(): void {
		$original              = $GLOBALS['wpdb'];
		$db                    = new ScheduleReadWpdb();
		$db->event_result_sets = array( array() );
		$db->meeting_week_rows = array(
			array(
				'id'        => 'week-far-past',
				'week_date' => 'JUNE 2',
				'month'     => 6,
				'year'      => 2022,
			),
			array(
				'id'        => 'week-current',
				'week_date' => 'AUGUST 27',
				'month'     => 8,
				'year'      => 2026,
			),
		);
		$GLOBALS['wpdb']       = $db;

		try {
			$overrides = ( new ReflectionMethod( Schedule::class, 'cancelled_assignment_recency_overrides' ) )->invoke( null );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertSame( array(), $overrides );
		self::assertCount( 2, $db->queries );
		self::assertSame( 'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 3001', $db->queries[0] );
		self::assertSame( array( 'wp_clm_meeting_weeks' ), $db->prepared_args[0] );
		self::assertStringContainsString( 'AND end_date >= %s', $db->queries[1] );
		self::assertStringContainsString( 'AND start_date <= %s', $db->queries[1] );
		self::assertSame(
			array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit', '2022-05-30', '2026-08-30' ),
			$db->prepared_args[1]
		);
	}

	public function test_cancelled_assignment_recency_overrides_fails_closed_on_an_unresolved_week_without_any_event(): void {
		$original              = $GLOBALS['wpdb'];
		$db                    = new ScheduleReadWpdb();
		$db->event_result_sets = array( array() );
		$db->meeting_week_rows = array(
			array(
				'id'        => 'week-unresolved',
				'week_date' => 'NOT A MEETING WEEK',
				'month'     => 6,
				'year'      => 2023,
			),
		);
		$GLOBALS['wpdb']       = $db;

		try {
			( new ReflectionMethod( Schedule::class, 'cancelled_assignment_recency_overrides' ) )->invoke( null );
			self::fail( 'Expected an unresolved stored week to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'A stored meeting-week date could not be resolved for participant recency.', $error->getMessage() );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_recompute_last_assigned_batch_chunks_excludes_derived_chairman_and_clears_nulls(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$db->result_sets = array(
			array(
				array(
					'participant_id'     => 'participant-a',
					'last_assigned_date' => '2026-06-01 10:00:00',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;
		$method          = new ReflectionMethod( Schedule::class, 'recompute_last_assigned_batch' );
		try {
			$method->invoke( null, array() );
			self::assertCount( 0, $db->queries );

			$method->invoke( null, array( 'participant-b', 'participant-a', 'participant-b', '' ) );

			self::assertCount( 2, $db->queries );
			self::assertStringContainsString( 'SELECT a.participant_id, MAX(a.created_at) AS last_assigned_date', $db->queries[0] );
			self::assertStringContainsString( 'NOT (a.role = %s AND p.part_type IN (%s,%s,%s))', $db->queries[0] );
			self::assertStringContainsString( 'GROUP BY a.participant_id', $db->queries[0] );
			self::assertSame(
				array( 'wp_clm_assignments', 'wp_clm_meeting_parts', 'participant-a', 'participant-b', 'chairman', 'openingComments', 'concludingComments', 'chairmanTalk' ),
				$db->prepared_args[0]
			);
			self::assertSame(
				'UPDATE %i SET last_assigned_date = CASE id WHEN %s THEN %s WHEN %s THEN NULL END WHERE id IN (%s,%s)',
				$db->queries[1]
			);
			self::assertSame(
				array( 'wp_clm_participants', 'participant-a', '2026-06-01 10:00:00', 'participant-b', 'participant-a', 'participant-b' ),
				$db->prepared_args[1]
			);

			$db->queries       = array();
			$db->prepared_args = array();
			$db->result_sets   = array( array(), array() );
			$many_ids          = array();
			for ( $i = 1; $i <= 105; $i++ ) {
				$many_ids[] = sprintf( 'participant-%03d', $i );
			}
			$method->invoke( null, $many_ids );
			// 105 participants -> 2 chunks -> 2 grouped SELECTs + 2 CASE UPDATEs.
			self::assertCount( 4, $db->queries );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_insert_restored_assignments_batch_chunks_and_emits_literal_nulls(): void {
		$original        = $GLOBALS['wpdb'];
		$db              = new ScheduleReadWpdb();
		$GLOBALS['wpdb'] = $db;
		$method          = new ReflectionMethod( Schedule::class, 'insert_restored_assignments_batch' );
		try {
			$method->invoke( null, array(), 'Restore failed.' );
			self::assertCount( 0, $db->queries );

			$rows = array(
				array(
					'id'                          => 'assign-1',
					'meeting_part_id'             => 'part-1',
					'participant_id'              => 'participant-a',
					'group_id'                    => 1,
					'classroom'                   => 'main',
					'role'                        => 'student',
					'same_week_conflict_override' => 0,
					'is_draft'                    => 1,
					'created_by'                  => null,
					'created_at'                  => '2026-06-01 10:00:00',
					'updated_at'                  => null,
				),
				array(
					'id'                          => 'assign-2',
					'meeting_part_id'             => 'part-2',
					'participant_id'              => 'participant-b',
					'group_id'                    => 2,
					'classroom'                   => 'aux_1',
					'role'                        => 'speaker',
					'same_week_conflict_override' => 1,
					'is_draft'                    => 0,
					'created_by'                  => 42,
					'created_at'                  => '2026-06-01 11:00:00',
					'updated_at'                  => '2026-06-02 12:00:00',
				),
			);
			$method->invoke( null, $rows, 'Restore failed.' );

			self::assertCount( 1, $db->queries );
			self::assertSame(
				'INSERT INTO %i (id, meeting_part_id, participant_id, group_id, classroom, role, same_week_conflict_override, is_draft, created_by, created_at, updated_at) VALUES (%s, %s, %s, %d, %s, %s, %d, %d, NULL, %s, NULL), (%s, %s, %s, %d, %s, %s, %d, %d, %d, %s, %s)',
				$db->queries[0]
			);
			self::assertSame(
				array(
					'wp_clm_assignments',
					'assign-1',
					'part-1',
					'participant-a',
					1,
					'main',
					'student',
					0,
					1,
					'2026-06-01 10:00:00',
					'assign-2',
					'part-2',
					'participant-b',
					2,
					'aux_1',
					'speaker',
					1,
					0,
					42,
					'2026-06-01 11:00:00',
					'2026-06-02 12:00:00',
				),
				$db->prepared_args[0]
			);

			$db->queries       = array();
			$db->prepared_args = array();
			$many_rows         = array();
			for ( $i = 1; $i <= 105; $i++ ) {
				$many_rows[] = array(
					'id'                          => sprintf( 'assign-%03d', $i ),
					'meeting_part_id'             => sprintf( 'part-%03d', $i ),
					'participant_id'              => sprintf( 'participant-%03d', $i ),
					'group_id'                    => 1,
					'classroom'                   => 'main',
					'role'                        => 'student',
					'same_week_conflict_override' => 0,
					'is_draft'                    => 0,
					'created_by'                  => null,
					'created_at'                  => '2026-06-01 10:00:00',
					'updated_at'                  => null,
				);
			}
			$method->invoke( null, $many_rows, 'Restore failed.' );
			// 105 rows -> 2 multi-row INSERT chunks (100 + 5).
			self::assertCount( 2, $db->queries );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}
}
