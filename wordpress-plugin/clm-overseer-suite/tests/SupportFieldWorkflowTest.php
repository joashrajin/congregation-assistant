<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Admin;
use PHPUnit\Framework\TestCase;

final class SupportFieldWorkflowWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();
	/** @var list<array<int,array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<list<mixed>> */
	public array $column_sets = array();
	/** @var list<array<string,mixed>|null> */
	public array $row_sets = array();
	/** @var (Closure(array{query:string,args:list<mixed>}): (array<string,mixed>|null))|null Answers row reads from their prepared arguments. */
	public ?Closure $row_resolver = null;
	/** @var list<mixed> */
	public array $var_sets = array();
	public int $fail_result_call = 0;
	public int $fail_column_call = 0;
	public int $fail_row_call = 0;
	public bool $fail_audit_insert = false;
	public int $insert_id = 1;
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,where:array<string,mixed>}> */
	public array $deletes = array();
	private int $result_calls = 0;
	private int $column_calls = 0;
	private int $row_calls = 0;

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared[] = compact( 'query', 'args' );
		return $query;
	}

	/** @return array<int,array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		++$this->result_calls;
		if ( $this->result_calls === $this->fail_result_call ) {
			$this->last_error = 'forced result-set read failure';
			return null;
		}
		return array_shift( $this->result_sets ) ?? array();
	}

	/** @return list<mixed>|null */
	public function get_col( string $query ): ?array {
		$this->queries[] = $query;
		++$this->column_calls;
		if ( $this->column_calls === $this->fail_column_call ) {
			$this->last_error = 'forced column read failure';
			return null;
		}
		return array_shift( $this->column_sets ) ?? array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		++$this->row_calls;
		if ( $this->row_calls === $this->fail_row_call ) {
			$this->last_error = 'forced row read failure';
			return null;
		}
		if ( null !== $this->row_resolver ) {
			return ( $this->row_resolver )( $this->prepared[ count( $this->prepared ) - 1 ] );
		}
		return array_shift( $this->row_sets );
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( 'SELECT DATABASE()' === $query ) {
			return 'support_field_workflow_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return array_shift( $this->var_sets );
	}

	public function query( string $query ): int {
		$this->queries[] = $query;
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		$this->inserts[] = compact( 'table', 'data' );
		if ( $this->fail_audit_insert && str_ends_with( $table, 'audit_log' ) ) {
			$this->last_error = 'forced audit insert failure';
			return false;
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		$this->deletes[] = compact( 'table', 'where' );
		return 1;
	}
}

final class SupportFieldWorkflowTest extends TestCase {
	private string $client;
	private string $support;
	private string $routes;
	private string $settings;
	private string $schedule;
	private string $styles;
	private object $original_wpdb;

	protected function setUp(): void {
		$plugin              = dirname( __DIR__ );
		$this->client        = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->support       = (string) file_get_contents( $plugin . '/includes/Domain/Support_Roster.php' );
		$this->routes        = (string) file_get_contents( $plugin . '/includes/Rest/Routes.php' );
		$this->settings      = (string) file_get_contents( $plugin . '/includes/Domain/Settings.php' );
		$this->schedule      = (string) file_get_contents( $plugin . '/includes/Domain/Schedule.php' );
		$this->styles        = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_congregation_profile'] = array();
		Support_Digests::reset_operational_week_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['clm_test_congregation_profile'] = array();
		Support_Digests::reset_operational_week_cache();
	}

	public function test_support_rotation_matches_the_local_two_week_rule_and_score_order(): void {
		$history = array(
			'total' => array(
				'fresh'     => 100,
				'two-weeks' => 0,
				'last-week' => 0,
			),
			'role'  => array(),
			'prior' => array( 'current' => array( 'prior-1', 'prior-2', 'prior-3' ) ),
			'kinds' => array(
				'prior-1' => array( 'last-week' => array( 'parking' => true ) ),
				'prior-2' => array( 'two-weeks' => array( 'parking' => true ) ),
			),
		);
		$strict_pool = array(
			array( 'id' => 'fresh', 'recommendation_percentage' => 100 ),
			array( 'id' => 'two-weeks', 'recommendation_percentage' => 100 ),
			array( 'id' => 'last-week', 'recommendation_percentage' => 100 ),
		);
		$without_recent = new ReflectionMethod( Support_Roster::class, 'without_recent_kind' );
		$weeks_since    = new ReflectionMethod( Support_Roster::class, 'weeks_since_kind' );
		$compare        = new ReflectionMethod( Support_Roster::class, 'compare_rotation_candidates' );
		$hash           = new ReflectionMethod( Support_Roster::class, 'rotation_hash' );

		self::assertSame(
			array( 'fresh' ),
			array_column( $without_recent->invoke( null, $strict_pool, 'current', 'parking', 2, $history ), 'id' )
		);
		$fallback_pool = array_slice( $strict_pool, 1 );
		self::assertSame(
			array( 'two-weeks' ),
			array_column( $without_recent->invoke( null, $fallback_pool, 'current', 'parking', 1, $history ), 'id' )
		);
		self::assertSame( 7, $weeks_since->invoke( null, 'current', 'fresh', 'parking', $history ) );
		self::assertSame( 2, $weeks_since->invoke( null, 'current', 'two-weeks', 'parking', $history ) );
		self::assertSame( 1, $weeks_since->invoke( null, 'current', 'last-week', 'parking', $history ) );
		self::assertLessThan(
			0,
			$compare->invoke( null, $strict_pool[0], $strict_pool[1], 'current', 'parkingAttendant1', 'parking', $history )
		);
		self::assertSame( 1183502728, $hash->invoke( null, 'participant-aweek-3' ) );
	}

	public function test_support_rotation_uses_total_then_exact_role_after_recency(): void {
		$compare = new ReflectionMethod( Support_Roster::class, 'compare_rotation_candidates' );
		$a       = array( 'id' => 'a', 'recommendation_percentage' => 100 );
		$b       = array( 'id' => 'b', 'recommendation_percentage' => 100 );
		$history = array(
			'total' => array( 'a' => 1, 'b' => 2 ),
			'role'  => array( 'a|soundControl1' => 9, 'b|soundControl1' => 0 ),
			'prior' => array( 'current' => array() ),
			'kinds' => array(),
		);

		self::assertLessThan( 0, $compare->invoke( null, $a, $b, 'current', 'soundControl1', 'sound', $history ) );
		$history['total']['b'] = 1;
		self::assertGreaterThan( 0, $compare->invoke( null, $a, $b, 'current', 'soundControl1', 'sound', $history ) );
	}

	public function test_rotation_history_uses_resolved_week_dates_and_complete_assignment_counts(): void {
		$db = new SupportFieldWorkflowWpdb();
		$db->result_sets = array(
			array(
				array(
					'id'        => 'week-july',
					'week_date' => 'JULY 1-7',
					'month'     => 6,
					'year'      => 2030,
				),
				array(
					'id'        => 'week-june',
					'week_date' => 'JUNE 24-30',
					'month'     => 6,
					'year'      => 2030,
				),
			),
			array(),
			array(
				array(
					'participant_id' => 'participant-1',
					'role'           => 'parkingAttendant1',
					'assignment_count' => 1,
				),
				array(
					'participant_id' => 'participant-1',
					'role'           => 'parkingAttendant2',
					'assignment_count' => 1,
				),
				array(
					'participant_id'  => 'participant-2',
					'role'            => 'removedCustomRole',
					'assignment_count' => 3,
				),
			),
			array(
				array(
					'participant_id' => 'participant-1',
					'role'           => 'parkingAttendant1',
					'meeting_week_id' => 'week-june',
				),
				array(
					'participant_id' => 'participant-1',
					'role'           => 'parkingAttendant2',
					'meeting_week_id' => 'week-july',
				),
				array(
					'participant_id'  => 'participant-2',
					'role'            => 'removedCustomRole',
					'meeting_week_id' => 'week-june',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$history = ( new ReflectionMethod( Support_Roster::class, 'rotation_history' ) )->invoke( null, array( 'week-july' ) );

		self::assertSame( array( 'week-june' ), $history['prior']['week-july'] );
		self::assertSame( 2, $history['total']['participant-1'] );
		self::assertSame( 3, $history['total']['participant-2'] );
		self::assertSame( 1, $history['role']['participant-1|parkingAttendant1'] );
		self::assertTrue( $history['kinds']['week-june']['participant-1']['parking'] );
		self::assertTrue( $history['kinds']['week-june']['participant-2']['*'] );
		self::assertStringContainsString( 'SELECT id,type,label,start_date,end_date', $db->queries[1] );
		self::assertStringContainsString( 'COUNT(*) assignment_count', $db->queries[2] );
		self::assertStringNotContainsString( 'role IN', $db->queries[2] );
		self::assertStringContainsString( 'meeting_week_id IN', $db->queries[3] );
		self::assertSame( array( 'wp_clm_support_assignments' ), $db->prepared[2]['args'] );
		self::assertSame( array( 'week-june', 'week-july' ), array_slice( $db->prepared[3]['args'], 1 ) );
		self::assertTrue(
			( new ReflectionMethod( Support_Roster::class, 'did_kind_recently' ) )->invoke(
				null,
				'week-july',
				'participant-2',
				'sound',
				1,
				$history
			)
		);
	}

	public function test_cancelled_special_week_preserves_the_previous_active_rotation_neighbor(): void {
		$db = new SupportFieldWorkflowWpdb();
		$db->result_sets = array(
			array(
				array( 'id' => 'week-aug20', 'week_date' => 'AUGUST 20', 'month' => 8, 'year' => 2026 ),
				array( 'id' => 'week-aug27', 'week_date' => 'AUGUST 27', 'month' => 8, 'year' => 2026 ),
				array( 'id' => 'week-sep3', 'week_date' => 'SEPTEMBER 3', 'month' => 8, 'year' => 2026 ),
			),
			array(
				array(
					'id'         => 'event-convention',
					'type'       => 'convention',
					'label'      => 'Regional convention',
					'start_date' => '2026-08-24',
					'end_date'   => '2026-08-30',
				),
			),
			array(
				array(
					'participant_id'  => 'tim',
					'role'            => 'hallAttendant',
					'assignment_count' => 2,
				),
			),
			array(
				array(
					'participant_id'  => 'tim',
					'role'            => 'hallAttendant',
					'assignment_count' => 1,
				),
			),
			array(
				array(
					'participant_id'  => 'tim',
					'role'            => 'hallAttendant',
					'meeting_week_id' => 'week-aug20',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$history = ( new ReflectionMethod( Support_Roster::class, 'rotation_history' ) )->invoke( null, array( 'week-sep3' ) );

		self::assertSame( array( 'week-aug20' ), $history['prior']['week-sep3'] );
		self::assertSame( array( 'week-aug20' ), $history['adjacent']['week-sep3'] );
		self::assertSame( 1, $history['total']['tim'] );
		self::assertSame( 1, $history['role']['tim|hallAttendant'] );
		self::assertTrue(
			( new ReflectionMethod( Support_Roster::class, 'did_kind_adjacent' ) )->invoke(
				null,
				'week-sep3',
				'tim',
				'hall',
				$history
			)
		);
		self::assertSame(
			array(),
			( new ReflectionMethod( Support_Roster::class, 'without_recent_kind' ) )->invoke(
				null,
				array( array( 'id' => 'tim', 'recommendation_percentage' => 100 ) ),
				'week-sep3',
				'hall',
				1,
				$history
			)
		);

		$connected = new ReflectionMethod( Support_Roster::class, 'rotation_neighbor_connected' );
		self::assertTrue( $connected->invoke( null, '2026-08-31', '2026-08-17', array( '2026-08-24' => true ) ) );
		self::assertFalse( $connected->invoke( null, '2026-08-31', '2026-08-17', array() ) );
	}

	public function test_rotation_history_rejects_an_incomplete_overflow_window(): void {
		$db = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array_fill(
			0,
			12001,
			array(
				'id'        => 'week-overflow',
				'week_date' => 'JANUARY 7-13',
				'month'     => 1,
				'year'      => 2030,
			)
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'meeting history is too large' );
		( new ReflectionMethod( Support_Roster::class, 'rotation_history' ) )->invoke( null, array( 'week-overflow' ) );
	}

	public function test_support_rotation_history_and_eligibility_reads_fail_closed(): void {
		$db = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array(
			array(
				'id'        => 'week-1',
				'week_date' => 'JANUARY 7-13',
				'month'     => 1,
				'year'      => 2030,
			),
		);
		$db->fail_result_call = 3;
		$GLOBALS['wpdb']       = $db;

		try {
			( new ReflectionMethod( Support_Roster::class, 'rotation_history' ) )->invoke( null, array( 'week-1' ) );
			self::fail( 'Expected a failed support-history read to abort rotation.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'rotation history', strtolower( $error->getMessage() ) );
		}

		$db                   = new SupportFieldWorkflowWpdb();
		$db->fail_result_call = 1;
		$GLOBALS['wpdb']      = $db;
		try {
			( new ReflectionMethod( Support_Roster::class, 'meeting_assignment_context' ) )->invoke( null, 'week-1' );
			self::fail( 'Expected a failed duty read to abort eligibility.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'meeting-program', strtolower( $error->getMessage() ) );
		}

		$db                 = new SupportFieldWorkflowWpdb();
		$db->fail_row_call  = 1;
		$GLOBALS['wpdb']    = $db;
		try {
			( new ReflectionMethod( Support_Roster::class, 'locked_week_row' ) )->invoke( null, 'week-1' );
			self::fail( 'Expected a failed locked-week read to abort eligibility.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'eligibility', strtolower( $error->getMessage() ) );
		}
	}

	public function test_support_auto_assignment_distinguishes_chairman_from_other_meeting_assignees(): void {
		$db                = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array(
			array( 'meeting_week_id' => 'week-1', 'participant_id' => 'chairman-id', 'role' => 'chairman', 'part_type' => 'chairman' ),
			array( 'meeting_week_id' => 'week-1', 'participant_id' => 'chairman-id', 'role' => 'chairman', 'part_type' => 'openingComments' ),
			array( 'meeting_week_id' => 'week-1', 'participant_id' => 'ordinary-meeting-assignee', 'role' => 'speaker', 'part_type' => 'talk' ),
		);
		$GLOBALS['wpdb'] = $db;

		$context = ( new ReflectionMethod( Support_Roster::class, 'meeting_assignment_context' ) )->invoke( null, 'week-1' );

		self::assertTrue( $context['all']['chairman-id'] );
		self::assertTrue( $context['all']['ordinary-meeting-assignee'] );
		self::assertTrue( $context['chairmen']['chairman-id'] );
		self::assertArrayNotHasKey( 'ordinary-meeting-assignee', $context['chairmen'] );
		// One week reads through the same query as a batch of weeks, without row locks.
		self::assertCount( 1, $db->queries );
		self::assertStringContainsString( 'a.participant_id,a.role,mp.part_type', $db->queries[0] );
		self::assertStringContainsString( 'WHERE mp.meeting_week_id IN (%s)', $db->queries[0] );
		self::assertStringContainsString( 'LIMIT 10001', $db->queries[0] );
		self::assertStringNotContainsString( 'FOR UPDATE', $db->queries[0] );
	}

	public function test_circuit_visit_support_context_ignores_dormant_cbs_assignments(): void {
		$db                = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array(
			array(
				'meeting_week_id' => 'week-1',
				'participant_id'  => 'dormant-conductor',
				'role'            => 'conductor',
				'part_type'       => 'cbs',
			),
			array(
				'meeting_week_id' => 'week-1',
				'participant_id'  => 'ordinary-assignee',
				'role'            => 'speaker',
				'part_type'       => 'talk',
			),
		);
		$GLOBALS['wpdb']   = $db;

		$context = ( new ReflectionMethod( Support_Roster::class, 'meeting_assignment_context' ) )->invoke( null, 'week-1', true );

		self::assertArrayNotHasKey( 'dormant-conductor', $context['all'] );
		self::assertTrue( $context['all']['ordinary-assignee'] );
	}

	public function test_support_candidate_tiers_prefer_free_people_then_allow_non_chairman_fallbacks(): void {
		$tiers = new ReflectionMethod( Support_Roster::class, 'meeting_assignment_candidate_tiers' );
		$candidates = array(
			array( 'id' => 'ordinary-assignee' ),
			array( 'id' => 'free-person' ),
			array( 'id' => 'chairman-id' ),
		);
		$context = array(
			'all' => array(
				'ordinary-assignee' => true,
				'chairman-id'       => true,
			),
			'chairmen' => array( 'chairman-id' => true ),
		);

		$midweek = $tiers->invoke( null, $candidates, 'midweek', $context );
		self::assertSame( array( 'free-person' ), array_column( $midweek['preferred'], 'id' ) );
		self::assertSame( array( 'ordinary-assignee' ), array_column( $midweek['meetingFallback'], 'id' ) );

		$weekend = $tiers->invoke( null, $candidates, 'weekend', $context );
		self::assertSame(
			array( 'ordinary-assignee', 'free-person', 'chairman-id' ),
			array_column( $weekend['preferred'], 'id' )
		);
		self::assertSame( array(), $weekend['meetingFallback'] );
	}

	public function test_meeting_assignment_participant_read_is_bounded_and_rejects_overflow(): void {
		$db                = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array_fill(
			0,
			10001,
			array( 'meeting_week_id' => 'week-1', 'participant_id' => 'participant-id', 'role' => 'speaker', 'part_type' => 'talk' )
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'assignee set is too large' );
		try {
			( new ReflectionMethod( Support_Roster::class, 'meeting_assignment_context' ) )->invoke( null, 'week-1' );
		} finally {
			self::assertStringContainsString( 'LIMIT 10001', $db->queries[0] );
		}
	}

	public function test_support_adjacent_kind_rule_checks_previous_and_next_without_quadratic_search(): void {
		$method  = new ReflectionMethod( Support_Roster::class, 'did_kind_adjacent' );
		$history = array(
			'total'    => array(),
			'role'     => array(),
			'prior'    => array( 'current' => array( 'previous' ) ),
			'adjacent' => array( 'current' => array( 'previous', 'next' ) ),
			'kinds'    => array(
				'previous' => array( 'previous-person' => array( 'parking' => true ) ),
				'next'     => array( 'next-person' => array( 'parking' => true ) ),
			),
		);

		self::assertTrue( $method->invoke( null, 'current', 'previous-person', 'parking', $history ) );
		self::assertTrue( $method->invoke( null, 'current', 'next-person', 'parking', $history ) );
		self::assertFalse( $method->invoke( null, 'current', 'free-person', 'parking', $history ) );
		self::assertFalse( $method->invoke( null, 'current', 'next-person', 'sound', $history ) );
		self::assertStringNotContainsString( 'array_search(', $this->support );
	}

	public function test_removed_roles_remain_in_both_weekend_conflict_boundaries(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9873;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_public_talks' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'welcomehost' => array(
					'label'         => 'Welcome host',
					'enabled'       => true,
					'approvalField' => 'is_approved_hall_attendant',
					'kind'          => 'hospitality',
					'section'       => 'security',
					'genders'       => array( 'M', 'F' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 1,
				),
			),
		);

		try {
			$db = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'participant_id' => 'midweek-only', 'role' => 'welcomehost' ),
					array( 'participant_id' => 'removed-role', 'role' => 'removedCustomRole' ),
				),
			);
			$GLOBALS['wpdb'] = $db;

			self::assertSame(
				array( 'removed-role' ),
				Support_Roster::participant_ids_for_sunday_date( '2030-07-07' )
			);
			$weekend_query = (string) end( $db->queries );
			self::assertStringContainsString( 'SELECT participant_id,role', $weekend_query );
			self::assertStringNotContainsString( 'role IN', $weekend_query );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_manual_slot_queries_compare_role_ids_with_exact_case(): void {
		self::assertSame( 1, substr_count( $this->support, 'BINARY role = BINARY %s FOR UPDATE' ) );
		self::assertStringContainsString( 'BINARY role <> BINARY %s LIMIT 1 FOR UPDATE', $this->support );
	}

	public function test_manual_support_assignment_rejects_the_meeting_chairman(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9876;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array(
			array( 'id' => 'week-1', 'week_date' => 'JULY 6-12', 'month' => 7, 'year' => 2030 ),
			null,
			array(
				'id'                        => 'participant-1',
				'group_id'                  => 1,
				'first_name'                => 'Able',
				'last_name'                 => 'Brother',
				'active'                    => 1,
				'gender'                    => 'M',
				'is_approved_platform'      => 1,
				'away_periods'              => '[]',
				'private_payload_encrypted' => null,
				'join_date'                 => null,
				'leave_date'                => null,
			),
		);
		$db->result_sets = array(
			array(),
			array(),
			array(
				array(
					'id'        => 'meeting-assignment-id',
					'role'      => 'chairman',
					'part_type' => 'chairman',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			Support_Roster::set( array( 'meetingWeekId' => 'week-1', 'role' => 'platform', 'participantId' => 'participant-1' ) );
			self::fail( 'Expected a chairman conflict.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 'meeting_assignment_conflict', $error->error_code() );
			self::assertSame( array(), $db->inserts );
			$all_queries = implode( "\n", $db->queries );
			self::assertStringContainsString( 'AND mp.part_type = %s', $all_queries );
			self::assertStringContainsString( 'AND a.role = %s', $all_queries );
			self::assertStringNotContainsString( 'BINARY mp.part_type', $all_queries );
			self::assertStringNotContainsString( 'BINARY a.role', $all_queries );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_manual_support_assignment_rejects_a_cancelled_week(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9877;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array(
			array( 'id' => 'week-cancelled', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 ),
			null,
		);
		$db->result_sets                         = array(
			array(),
			array(
				array(
					'id'         => 'event-assembly',
					'type'       => 'assembly',
					'label'      => 'Circuit assembly',
					'start_date' => '2030-07-01',
					'end_date'   => '2030-07-07',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			Support_Roster::set( array( 'meetingWeekId' => 'week-cancelled', 'role' => 'platform', 'participantId' => 'participant-1' ) );
			self::fail( 'Expected a cancelled week to reject a manual assignment.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 'support_week_cancelled', $error->error_code() );
			self::assertSame( array(), $db->inserts );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_manual_support_assignment_rejects_a_female_participant(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9882;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array(
			array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 ),
			null,
			array(
				'id'                        => 'participant-1',
				'group_id'                  => 1,
				'active'                    => 1,
				'gender'                    => 'F',
				'is_approved_platform'      => 1,
				'join_date'                 => null,
				'leave_date'                => null,
				'away_periods'              => '[]',
				'private_payload_encrypted' => null,
			),
		);
		$db->result_sets                         = array(
			array(),
			array(),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			Support_Roster::set( array( 'meetingWeekId' => 'week-1', 'role' => 'platform', 'participantId' => 'participant-1' ) );
			self::fail( 'Expected a female participant to reject a manual support assignment.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 'support_male_only', $error->error_code() );
			self::assertSame( array(), $db->inserts );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_cancelled_week_allows_a_retained_support_assignment_to_be_cleared(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9883;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$week = array( 'id' => 'week-cancelled', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$assignment = array(
			'id'                => 'support-1',
			'meeting_week_id'   => 'week-cancelled',
			'role'              => 'platform',
			'participant_id'    => 'participant-1',
			'group_id'          => 1,
			'assignment_source' => 'manual',
			'created_by'        => $user_id,
			'created_at'        => '2030-06-01 12:00:00',
			'updated_at'        => '2030-06-01 12:00:00',
		);
		$participant = array(
			'id'                        => 'participant-1',
			'group_id'                  => 1,
			'first_name'                => 'Able',
			'last_name'                 => 'Brother',
			'active'                    => 1,
			'gender'                    => 'M',
			'is_approved_platform'      => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
		$db              = new SupportFieldWorkflowWpdb();
		$db->column_sets = array( array( 1 ), array( 1 ) );
		$db->row_sets    = array( $week, $assignment, $participant );
		$db->result_sets = array(
			array(),
			array( $week ),
			array( $assignment ),
			array( $participant ),
			array(
				array(
					'id'         => 'event-assembly',
					'type'       => 'assembly',
					'label'      => 'Circuit assembly',
					'start_date' => '2030-07-01',
					'end_date'   => '2030-07-07',
				),
			),
			array( $week ),
			array(),
			array(),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$result = Support_Roster::set(
				array( 'meetingWeekId' => 'week-cancelled', 'role' => 'platform', 'participantId' => null )
			);

			self::assertTrue( $result['success'] );
			self::assertNull( $result['assignment'] );
			self::assertNotNull( $result['revisionId'] );
			self::assertTrue(
				(bool) array_filter(
					$db->deletes,
					static fn( array $delete ): bool => str_ends_with( $delete['table'], 'support_assignments' )
						&& array( 'id' => 'support-1' ) === $delete['where']
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'support_revisions' )
						&& 'before_clear' === ( $insert['data']['action'] ?? null )
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'audit_log' )
						&& 'support.assignment.delete' === ( $insert['data']['action_name'] ?? null )
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->queries,
					static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_revision_restore_rejects_cancelled_weeks_and_female_participants_before_duty_reads(): void {
		$db              = new SupportFieldWorkflowWpdb();
		$GLOBALS['wpdb'] = $db;
		$validate        = new ReflectionMethod( Support_Roster::class, 'validate_revision_assignments' );
		$week            = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$assignment      = array(
			'meeting_week_id'       => 'week-1',
			'role'                  => 'platform',
			'participant_id'        => 'participant-1',
			'group_id'              => 1,
			'assignment_source'     => 'manual',
			'assignment_created_at' => '2030-06-01 12:00:00',
			'assignment_updated_at' => null,
		);
		$participant = array(
			'id'                        => 'participant-1',
			'group_id'                  => 1,
			'active'                    => 1,
			'gender'                    => 'M',
			'is_approved_platform'      => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);

		foreach (
			array(
				'cancelled week'     => array( 'gender' => 'M', 'cancelled' => true ),
				'female participant' => array( 'gender' => 'F', 'cancelled' => false ),
			) as $case => $policy
		) {
			$participant['gender'] = $policy['gender'];
			$state = array(
				'weeks'        => array( $week ),
				'participants' => array( 'participant-1' => $participant ),
				// He has the duty now: only his away dates are then left aside.
				'assignments'  => array( $assignment ),
				'calendars'    => array(
					'week-1' => array(
						'nominalMeeting'   => '2030-07-04',
						'effectiveMeeting' => $policy['cancelled'] ? null : '2030-07-04',
						'weekend'           => '2030-07-07',
						'cancelled'         => $policy['cancelled'],
						'midweekCancelled'  => $policy['cancelled'],
						'weekendCancelled'  => $policy['cancelled'],
					),
				),
			);

			try {
				$validate->invoke( null, array( $assignment ), $state, array( 1 ) );
				self::fail( "Expected revision restore to reject the {$case}." );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'support_revision_participant_unavailable', $error->error_code() );
			}
		}
		self::assertSame( array(), $db->queries );
	}

	public function test_non_chairman_support_overlap_is_valid_in_either_write_order_and_revision_restore(): void {
		self::assertStringContainsString(
			"( isset( \$support[ \$participant['id'] ] ) && self::is_primary_chairman_slot( \$part, \$role ) )",
			$this->schedule
		);
		self::assertStringContainsString(
			'if ( self::is_primary_chairman_slot( $part, $role ) && self::has_support_duty( $participant_id, $week_id ) )',
			$this->schedule
		);
		self::assertStringContainsString(
			"if ( self::is_primary_chairman_slot( \$part, (string) \$locked['role'] ) && self::has_support_duty( \$participant_id, \$week_id ) )",
			$this->schedule
		);
		self::assertStringContainsString(
			'( self::is_primary_chairman_slot( $part, $role ) && self::has_support_duty( $participant_id, $week_id ) )',
			$this->schedule
		);
		self::assertStringContainsString(
			"isset( \$meeting_contexts[ \$week_id ]['chairmen'][ \$participant_id ] )",
			$this->support
		);
		self::assertStringNotContainsString(
			"isset( \$meeting_duties[ \$week_id ][ \$participant_id ] )",
			$this->support
		);
	}

	public function test_manual_support_slot_read_failure_aborts_before_any_write(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9875;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array(
			array( 'id' => 'week-1', 'week_date' => 'JULY 6-12', 'month' => 7, 'year' => 2030 ),
		);
		$db->fail_row_call                       = 2;
		$GLOBALS['wpdb']                         = $db;

		try {
			Support_Roster::set( array( 'meetingWeekId' => 'week-1', 'role' => 'platform', 'participantId' => null ) );
			self::fail( 'Expected the failed manual slot read to abort.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'existing support-assignment slot', strtolower( $error->getMessage() ) );
			self::assertSame( array(), $db->inserts );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_disabled_support_role_can_be_cleared_but_cannot_receive_a_new_assignment(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9874;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'platform' => array(
					'label'         => 'Stage',
					'enabled'       => false,
					'approvalField' => 'is_approved_platform',
					'kind'          => 'platform',
					'section'       => 'sound',
					'genders'       => array( 'M', 'F' ),
					'meetingScope'  => 'both',
					'cooldownWeeks' => 3,
				),
			),
		);

		try {
			$set_start = strpos( $this->support, 'public static function set(' );
			$set_end   = strpos( $this->support, 'public static function revisioned_auto_assign(', false === $set_start ? 0 : $set_start );
			self::assertNotFalse( $set_start );
			self::assertNotFalse( $set_end );
			$set = substr( $this->support, (int) $set_start, (int) $set_end - (int) $set_start );
			self::assertStringContainsString( 'if ( null !== $participant_id ) {', $set );
			self::assertStringContainsString( 'if ( ! Support_Roles::is_enabled( $role ) ) {', $set );
			self::assertStringContainsString( 'if ( null === $participant_id ) {', $set );

			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array( array() );
			$db->row_sets    = array(
				array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 ),
				null,
			);
			$GLOBALS['wpdb'] = $db;

			try {
				Support_Roster::set( array( 'meetingWeekId' => 'week-1', 'role' => 'platform', 'participantId' => 'participant-1' ) );
				self::fail( 'Expected a disabled support role to reject a new assignment.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'role_disabled', $error->error_code() );
				self::assertSame( array(), $db->inserts );
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_role_is_male_only_and_controls_approval_and_meeting_scope(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'welcomehost' => array(
					'label'         => 'Welcome host',
					'enabled'       => true,
					'approvalField' => 'is_approved_hall_attendant',
					'kind'          => 'hospitality',
					'section'       => 'security',
					'genders'       => array( 'M', 'F' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 4,
				),
			),
		);
		$eligible = new ReflectionMethod( Support_Roster::class, 'eligible' );
		$week     = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$calendar = array(
			'nominalMeeting'   => '2030-07-04',
			'effectiveMeeting' => '2030-07-04',
			'weekend'           => '2030-07-07',
		);
		$person   = array(
			'id'                          => 'participant-1',
			'active'                      => 1,
			'gender'                      => 'F',
			'is_approved_hall_attendant'  => 1,
			'join_date'                   => null,
			'leave_date'                  => null,
			'away_periods'                => '[{"start":"2030-07-07","end":"2030-07-07","days":"sunday","note":""}]',
		);

		self::assertFalse( $eligible->invoke( null, $person, 'welcomehost', $week, $calendar ) );
		$person['gender'] = 'M';
		self::assertTrue( $eligible->invoke( null, $person, 'welcomehost', $week, $calendar ) );
		$person['is_approved_hall_attendant'] = 0;
		self::assertFalse( $eligible->invoke( null, $person, 'welcomehost', $week, $calendar ) );
		$person['is_approved_hall_attendant'] = 1;
		$person['away_periods']               = '[{"start":"2030-07-04","end":"2030-07-04","days":"thursday","note":""}]';
		self::assertFalse( $eligible->invoke( null, $person, 'welcomehost', $week, $calendar ) );
	}

	public function test_circuit_week_support_availability_uses_tuesday_but_weekend_stays_nominal(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'midweekhost' => array(
					'label'         => 'Midweek host',
					'enabled'       => true,
					'approvalField' => 'is_approved_hall_attendant',
					'kind'          => 'hospitality',
					'section'       => 'security',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 1,
				),
				'weekendhost' => array(
					'label'         => 'Weekend host',
					'enabled'       => true,
					'approvalField' => 'is_approved_hall_attendant',
					'kind'          => 'hospitality',
					'section'       => 'security',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'weekend',
					'cooldownWeeks' => 1,
				),
			),
		);
		$eligible = new ReflectionMethod( Support_Roster::class, 'eligible' );
		$week     = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$db       = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-07',
			),
		);
		$GLOBALS['wpdb'] = $db;
		$dates           = Support_Digests::resolved_dates( $week );
		self::assertNotNull( $dates );
		$calendar = Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];
		self::assertTrue( $calendar['rescheduled'] );
		self::assertSame( '2030-07-02', $calendar['effectiveMeeting'] );
		$person   = array(
			'id'                         => 'participant-1',
			'active'                     => 1,
			'gender'                     => 'M',
			'is_approved_hall_attendant' => 1,
			'join_date'                  => '2030-07-03',
			'leave_date'                 => null,
			'away_periods'               => '[]',
		);

		self::assertFalse( $eligible->invoke( null, $person, 'midweekhost', $week, $calendar ) );
		self::assertTrue( $eligible->invoke( null, $person, 'weekendhost', $week, $calendar ) );

		$person['join_date']    = null;
		$person['away_periods'] = '[{"start":"2030-07-02","end":"2030-07-02","days":"thursday","note":"Circuit visit"}]';
		self::assertFalse( $eligible->invoke( null, $person, 'midweekhost', $week, $calendar ) );
		self::assertTrue( $eligible->invoke( null, $person, 'weekendhost', $week, $calendar ) );
		self::assertSame(
			1,
			count(
				array_filter(
					$db->queries,
					static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' )
				)
			)
		);
	}

	public function test_previous_month_activity_is_scoped_sorted_and_fail_closed(): void {
		$db = new SupportFieldWorkflowWpdb();
		$db->result_sets[] = array(
			array(
				'participant_id' => 'participant-1',
				'role'           => 'speaker',
				'part_type'      => 'talk',
				'title'          => 'Later assignment',
				'part_number'    => 2,
				'meeting_week_id' => 'week-later',
				'week_date'      => 'JUNE 17-23',
				'month'          => 6,
				'year'           => 2030,
			),
			array(
				'participant_id' => 'participant-1',
				'role'           => 'reader',
				'part_type'      => 'bibleReading',
				'title'          => 'Earlier assignment',
				'part_number'    => 1,
				'meeting_week_id' => 'week-earlier',
				'week_date'      => 'JUNE 3-9',
				'month'          => 6,
				'year'           => 2030,
			),
			array(
				'participant_id' => 'participant-1',
				'role'           => 'counselor',
				'part_type'      => 'chairman',
				'title'          => 'Chairman',
				'part_number'    => 0,
				'meeting_week_id' => 'week-last',
				'week_date'      => 'JUNE 24-30',
				'month'          => 6,
				'year'           => 2030,
			),
		);
		$GLOBALS['wpdb'] = $db;
		$method          = new ReflectionMethod( Schedule::class, 'previous_month_activity' );
		$result          = $method->invoke(
			null,
			array( 'month' => 7, 'year' => 2030 ),
			array( 2, 5 )
		);

		self::assertSame( '2030-06', $result['period'] );
		self::assertSame(
			array( 'Earlier assignment', 'Later assignment', 'Auxiliary Classroom Counselor' ),
			array_column( $result['byParticipant']['participant-1'], 'title' )
		);
		self::assertStringContainsString( 'a.group_id IN (%d,%d)', $db->queries[0] );

		$db              = new SupportFieldWorkflowWpdb();
		$GLOBALS['wpdb'] = $db;
		$result          = $method->invoke( null, array( 'month' => 1, 'year' => 2030 ), array() );
		self::assertSame( '2029-12', $result['period'] );
		self::assertSame( array(), $result['byParticipant'] );
		self::assertSame( array(), $db->queries );

		$db                   = new SupportFieldWorkflowWpdb();
		$db->fail_result_call = 1;
		$GLOBALS['wpdb']      = $db;
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Previous-month assignment activity could not be read safely.' );
		$method->invoke( null, array( 'month' => 7, 'year' => 2030 ), array( 2 ) );
	}

	public function test_support_screen_loads_only_one_preferred_navigable_month(): void {
		self::assertStringContainsString( "String(config.locale || '').trim().replace(/_/g, '-')", $this->client );
		self::assertStringContainsString( 'Intl.getCanonicalLocales(candidate)', $this->client );
		self::assertStringNotContainsString( 'toLocaleString(config.locale', $this->client );
		self::assertStringContainsString( 'const preferences = await getUiPreferences()', $this->client );
		self::assertStringContainsString( 'if (!supportPeriod) supportPeriod = preferredPeriod(preferences)', $this->client );
		self::assertStringContainsString( 'api(`support?month=${displayPeriod.month}&year=${displayPeriod.year}`)', $this->client );
		self::assertStringContainsString( 'previousButton.disabled = periodKey(previousPeriod) === periodKey(supportPeriod)', $this->client );
		self::assertStringContainsString( 'nextButton.disabled = periodKey(nextPeriod) === periodKey(supportPeriod)', $this->client );
	}

	public function test_support_roster_august_view_owns_september_third_and_sorts_chronologically(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9892;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->result_sets                         = array(
			array(
				array( 'id' => 'august-13', 'week_date' => 'AUGUST 13', 'month' => 8, 'year' => 2026 ),
				array( 'id' => 'september-10', 'week_date' => 'SEPTEMBER 10', 'month' => 9, 'year' => 2026 ),
				array( 'id' => 'august-6', 'week_date' => 'AUGUST 6', 'month' => 8, 'year' => 2026 ),
				array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
				array( 'id' => 'august-27', 'week_date' => 'AUGUST 27', 'month' => 8, 'year' => 2026 ),
				array( 'id' => 'august-20', 'week_date' => 'AUGUST 20', 'month' => 8, 'year' => 2026 ),
			),
			array(),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$august = Support_Roster::list( 8, 2026 );
			self::assertSame(
				array( 'august-6', 'august-13', 'august-20', 'august-27', 'september-3' ),
				array_column( $august, 'id' )
			);
			self::assertNotContains( 'september-10', array_column( $august, 'id' ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_roster_maps_one_batched_event_to_only_its_overlapping_week(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9896;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->result_sets                         = array(
			array(
				array( 'id' => 'week-a', 'week_date' => 'JULY 1-7', 'month' => 7, 'year' => 2030 ),
				array( 'id' => 'week-b', 'week_date' => 'JULY 8-14', 'month' => 7, 'year' => 2030 ),
			),
			array(),
			array(
				array(
					'id'         => 'event-circuit',
					'type'       => 'circuit-visit',
					'label'      => 'Circuit overseer visit',
					'start_date' => '2030-07-01',
					'end_date'   => '2030-07-07',
				),
				array(
					'id'         => 'event-1',
					'type'       => 'convention',
					'label'      => 'Regional convention',
					'start_date' => '2030-07-13',
					'end_date'   => '2030-07-13',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$weeks   = Support_Roster::list( 7, 2030 );
			$by_week = array_column( $weeks, null, 'id' );
			$queries = array_values(
					array_filter(
						$db->queries,
						static fn( string $query ): bool => str_contains( $query, 'WHERE (type IN (' )
					)
				);

			self::assertFalse( $by_week['week-a']['cancelled'] );
			self::assertSame( '2030-07-04', $by_week['week-a']['nominalMeetingDate'] );
			self::assertSame( '2030-07-02', $by_week['week-a']['meetingDate'] );
			self::assertSame( '2030-07-07', $by_week['week-a']['weekendDate'] );
			self::assertTrue( $by_week['week-a']['circuitVisit'] );
			self::assertTrue( $by_week['week-a']['rescheduled'] );
			self::assertSame( array( 'Circuit overseer visit' ), $by_week['week-a']['circuitVisitLabels'] );
			self::assertTrue( $by_week['week-b']['cancelled'] );
			self::assertNull( $by_week['week-b']['meetingDate'] );
			self::assertSame( array( 'Regional convention' ), $by_week['week-b']['cancellingEventLabels'] );
			self::assertCount( 1, $queries );
			$event_query = array_values(
				array_filter(
					$db->prepared,
					static fn( array $prepared ): bool => str_contains( $prepared['query'], 'SELECT id,type,label,start_date,end_date' )
				)
			);
			self::assertCount( 1, $event_query );
			self::assertSame(
				array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit', '2030-07-01', '2030-07-14' ),
				$event_query[0]['args']
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_roster_period_ownership_is_unique_across_month_and_year_boundaries(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9893;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ), array( 1 ) );
		$db->result_sets                         = array(
			array(
				array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
				array( 'id' => 'september-10', 'week_date' => 'SEPTEMBER 10', 'month' => 9, 'year' => 2026 ),
				array( 'id' => 'october-1', 'week_date' => 'OCTOBER 1', 'month' => 10, 'year' => 2026 ),
			),
			array(),
			array(),
			array(
				array( 'id' => 'december-25', 'week_date' => 'DECEMBER 25', 'month' => 12, 'year' => 2025 ),
				array( 'id' => 'january-1', 'week_date' => 'JANUARY 1', 'month' => 1, 'year' => 2026 ),
				array( 'id' => 'january-8', 'week_date' => 'JANUARY 8', 'month' => 1, 'year' => 2026 ),
			),
			array(),
			array(),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$september = Support_Roster::list( 9, 2026 );
			self::assertSame( array( 'september-10', 'october-1' ), array_column( $september, 'id' ) );

			$december = Support_Roster::list( 12, 2025 );
			self::assertSame( array( 'december-25', 'january-1' ), array_column( $december, 'id' ) );
			self::assertNotContains( 'january-8', array_column( $december, 'id' ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_roster_rejects_partial_period_filters(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9895;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ), array( 1 ) );
		$GLOBALS['wpdb']                         = $db;

		try {
			foreach ( array( array( 8, null ), array( null, 2026 ) ) as [ $month, $year ] ) {
				try {
					Support_Roster::list( $month, $year );
					self::fail( 'Expected a partial support-roster period filter to be rejected.' );
				} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
					self::assertStringContainsString( 'Month and year must be supplied together', $error->getMessage() );
				}
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_archive_ui_is_read_only_navigable_and_concise(): void {
		self::assertStringContainsString( 'preferences.supportArchivedMonths', $this->client );
		self::assertStringContainsString( 'if (!supportArchiveView && archivedMonths.has(periodKey(supportPeriod)))', $this->client );
		self::assertStringContainsString( 'firstUnarchivedPeriod(shiftPeriod(supportPeriod, -1), archivedMonths, -1)', $this->client );
		self::assertStringContainsString( 'firstUnarchivedPeriod(shiftPeriod(supportPeriod, 1), archivedMonths, 1)', $this->client );
		self::assertStringContainsString( "button('View archived months'", $this->client );
		self::assertStringContainsString( "button('View active roster'", $this->client );
		self::assertStringContainsString( "button('Restore month'", $this->client );
		self::assertStringContainsString( "button('Archive completed month'", $this->client );
		self::assertStringContainsString( "api('support/archive'", $this->client );
		self::assertStringContainsString( 'const readOnly = supportArchiveView;', $this->client );
		self::assertStringContainsString( 'clm-support-assignee${assignedName ?', $this->client );
		self::assertStringContainsString( 'autoAssign = !readOnly &&', $this->client );
		self::assertStringContainsString( 'Archived rosters are read-only. Messages and PDF export remain available.', $this->client );
		self::assertStringContainsString( "button('Prepare message'", $this->client );
		self::assertStringContainsString( "button('Export PDF roster'", $this->client );
		self::assertStringNotContainsString( 'Only the selected month is loaded. Auto-assignment normally changes future', $this->client );
		self::assertStringNotContainsString( 'Weekly messages are limited to the site name, meeting dates', $this->client );
		self::assertStringContainsString( '.clm-support-header-main', $this->styles );
		self::assertStringContainsString( '.clm-support-table-wrap .clm-table th', $this->styles );
	}

	public function test_support_month_options_open_as_an_aligned_desktop_popover(): void {
		$report_start = strpos( $this->client, 'function showSupportAutoFillReport' );
		$render_start = strpos( $this->client, 'async function renderSupport' );
		$render_end   = strpos( $this->client, 'function talkAssigneeBaseLabel', $render_start );
		self::assertIsInt( $report_start );
		self::assertIsInt( $render_start );
		self::assertIsInt( $render_end );
		$report  = substr( $this->client, $report_start, $render_start - $report_start );
		$support = substr( $this->client, $render_start, $render_end - $render_start );

		self::assertMatchesRegularExpression(
			'/\.clm-support-actions\s*>\s*label\s*\{[^}]*display:\s*inline-flex;[^}]*align-items:\s*center;[^}]*min-height:\s*40px;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media\s*\(min-width:\s*783px\)\s*\{.*?\.clm-support-month-options\s*>\s*\.clm-schedule-month-option-buttons\s*\{[^}]*position:\s*absolute;[^}]*top:\s*100%;[^}]*right:\s*0;/s',
			$this->styles
		);
		self::assertStringContainsString(
			'...(revisionWarning ? [revisionWarning] : [])',
			$support
		);
		self::assertStringContainsString( '...(meetingProgramFallbacks ? [p(', $report );
		self::assertStringContainsString( '...(details.length ? [node(', $report );
		self::assertStringContainsString( '...(excludedDetails.length ? [', $report );
		self::assertStringContainsString( '...(needsAttention ? [p(', $report );
	}

	public function test_saved_disabled_support_roles_remain_visible_and_clear_only(): void {
		$start = strpos( $this->client, 'async function renderSupport' );
		$end   = strpos( $this->client, 'function talkAssigneeBaseLabel', $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$support = substr( $this->client, $start, $end - $start );

		self::assertStringContainsString( 'const savedRoles = new Map()', $support );
		self::assertStringContainsString( 'const rosterRoles = supportRoles.map', $support );
		self::assertStringContainsString( "badge('Role disabled'", $support );
		self::assertStringContainsString( 'participantId: null', $support );
		self::assertStringContainsString( 'Clear disabled ${roleLabel} assignment', $support );
		self::assertStringContainsString( 'if (!roleEnabled)', $support );
	}

	public function test_support_settings_use_configured_section_labels_and_fresh_install_copy(): void {
		self::assertStringContainsString( 'supportSectionLabels', $this->client );
		self::assertStringContainsString( "supportSectionDescription('security')", $this->client );
		self::assertStringContainsString( "supportSectionDescription('sound')", $this->client );
		self::assertStringContainsString( 'any existing or duplicate reminder job', $this->client );
		self::assertStringNotContainsString( 'the old reminder job', $this->client );
		self::assertStringNotContainsString( 'Security — hall and parking attendants', $this->client );
	}

	public function test_support_auto_assignment_is_explicit_for_history_and_reports_results(): void {
		$render_start = (int) strpos( $this->client, 'async function renderSupport' );
		$render_end   = (int) strpos( $this->client, 'function talkAssigneeBaseLabel', $render_start );
		$render       = substr( $this->client, $render_start, $render_end - $render_start );
		self::assertStringContainsString( 'const standardWeeks = weeks.filter', $render );
		self::assertStringContainsString( "const historicalWeeks = weeks.filter((week) => Boolean(supportWeekDate(week)) && !week.cancelled && supportWeekDate(week) < today);", $render );
		self::assertStringContainsString( "const assignableWeeks = weeks.filter((week) => Boolean(supportWeekDate(week)) && !week.cancelled);", $render );
		self::assertStringContainsString( "checkbox('includeHistoricalSupport'", $render );
		self::assertStringContainsString( 'including past weeks?', $render );
		self::assertStringContainsString( "button('Auto-fill'", $render );
		self::assertStringNotContainsString( 'Auto-assign future empty slots', $render );
		self::assertStringNotContainsString( 'Auto-assign including history', $render );
		self::assertStringContainsString( '? assignableWeeks', $render );
		self::assertStringContainsString( "const malePeople = people.filter((person) => String(person?.gender || '').toUpperCase() === 'M');", $render );
		// Each role offers only the brothers still in the congregation on the meetings
		// it serves at that week (the leave date is the inclusive last day).
		self::assertStringContainsString( 'const roleScope = congregationProfile.supportRoles?.[role]?.meetingScope;', $render );
		self::assertStringContainsString( 'const rolePeople = malePeople.filter((person) => {', $render );
		self::assertStringContainsString( 'const leaveDate = participantSiteDate(person?.leaveDate);', $render );
		self::assertStringContainsString( 'return roleDates.length ? roleDates.every((date) => date <= leaveDate) : !today || leaveDate >= today;', $render );
		self::assertStringContainsString( "const roleOptions = [['', 'Unassigned'], ...rolePeople.map", $render );
		self::assertStringContainsString( 'if (!held.midweek && !held.weekend) {', $render );
		self::assertStringContainsString( "class: 'clm-support-cancelled-placeholder'", $render );
		self::assertStringContainsString( "text: '—'", $render );
		self::assertStringContainsString( 'if (readOnly || !savedAssignment) return placeholder;', $render );
		self::assertStringContainsString( 'Clear retained ${roleLabel} assignment for cancelled week ${weekLabel}', $render );
		self::assertStringContainsString( 'Assignments are unavailable because this meeting week is cancelled.', $render );
		self::assertStringContainsString( '.clm-support-cancelled-placeholder {', $this->styles );
		self::assertStringContainsString( 'weekIds: targetWeeks.map((week) => week.id)', $render );
		self::assertStringContainsString( 'allowHistorical,', $render );
		self::assertStringContainsString( 'expectedToken: revisionState.stateToken', $render );
		self::assertStringContainsString( 'showSupportAutoFillReport(result, excludedWeeks)', $render );
		self::assertStringContainsString( 'clearSupportAutoFillReport();', $render );
		self::assertStringContainsString( 'Auto-fill completed (', $render );
		self::assertStringNotContainsString( 'Auto-assign empty roles', $render );
		self::assertStringNotContainsString( 'could not be auto-assigned', $render );
		self::assertStringContainsString( "class: `clm-card clm-support-auto-fill-report", $this->client );
		self::assertStringContainsString( "'aria-live': 'polite'", $this->client );
		self::assertStringContainsString( 'No eligible participant remained under the current support-role rules.', $this->client );
		self::assertStringContainsString( 'used someone with a non-chairman Meeting Schedule assignment', $this->client );
		self::assertStringContainsString( "array( 'month', 'year', 'weekIds', 'allowHistorical', 'expectedToken' )", $this->routes );
		self::assertStringContainsString( 'ORDER BY BINARY id FOR UPDATE', $this->support );
		self::assertStringNotContainsString( 'ORDER BY year, month, id FOR UPDATE', $this->support );
		self::assertMatchesRegularExpression( '/\'meetingProgramFallbacks\'\s*=>\s*\$meeting_program_fallbacks/', $this->support );
		self::assertMatchesRegularExpression( '/\'unassigned\'\s*=>\s*\$unassigned/', $this->support );
		self::assertStringContainsString( "'reasonCodes'   => \$diagnostic['reasonCodes']", $this->support );
		$batch_start = (int) strpos( $this->support, 'public static function auto_assign' );
		$week_start  = (int) strpos( $this->support, 'private static function auto_assign_week', $batch_start );
		$eligible_start = (int) strpos( $this->support, 'private static function eligible', $week_start );
		$batch_source = substr( $this->support, $batch_start, $week_start - $batch_start );
		$week_source  = substr( $this->support, $week_start, $eligible_start - $week_start );
		self::assertSame( 1, substr_count( $batch_source, 'Support_Digests::operational_week_states( $dates_by_week )' ) );
		self::assertStringContainsString( '$calendars[ $week_id ]', $batch_source );
		self::assertStringContainsString( 'AND gender = %s', $batch_source );
		self::assertStringNotContainsString( 'AND BINARY gender = BINARY %s', $batch_source );
		self::assertStringContainsString( 'ORDER BY BINARY id', $batch_source );
		self::assertStringContainsString( 'self::batch_meeting_assignment_contexts(', $batch_source );
		self::assertStringContainsString( 'self::batch_public_talk_participants(', $batch_source );
		self::assertStringNotContainsString( 'Support_Digests::operational_week_states', $week_source );
		self::assertSame( 2, substr_count( $week_source, 'self::eligible(' ) );
		self::assertStringContainsString( 'self::eligible( $p, $role, $week, $calendar )', $week_source );
		self::assertStringContainsString( 'self::eligible( $locked_candidate, $role, $week, $calendar )', $week_source );
		self::assertStringContainsString( 'self::locked_participant_row_or_null( $candidate_id )', $week_source );
		self::assertStringContainsString( 'self::meeting_assignment_candidate_tiers(', $week_source );
		self::assertStringContainsString( '$tier_recent_block = $cooldown_weeks;', $week_source );
		self::assertStringContainsString( "\$used_meeting_fallback = 'meetingFallback' === \$tier_name;", $week_source );
		self::assertStringContainsString( "isset( \$meeting_context['chairmen'][ \$candidate_id ] )", $week_source );
		// Only the selected weeks and their support rows are locked as a batch.
		self::assertSame( 2, substr_count( $batch_source, 'FOR UPDATE' ) );
		self::assertStringNotContainsString( 'FOR UPDATE', $week_source );
		self::assertStringNotContainsString( 'self::has_chairman_duty(', $week_source );
		self::assertStringNotContainsString( 'self::has_public_talk_duty(', $week_source );
		self::assertStringNotContainsString( 'self::has_meeting_assignment_duty(', $this->support );
	}

	/**
	 * A saved name that is no longer in the picker (for example someone past
	 * their last day) is labelled history once every meeting of the week is
	 * before the site's today; a week meeting today or later still invites
	 * clearing it.
	 */
	public function test_support_retained_name_stops_inviting_a_clear_once_the_week_has_passed(): void {
		$render_start = strpos( $this->client, 'async function renderSupport' );
		$render_end   = strpos( $this->client, 'function talkAssigneeBaseLabel', false === $render_start ? 0 : $render_start );
		self::assertNotFalse( $render_start );
		self::assertNotFalse( $render_end );
		$render = substr( $this->client, (int) $render_start, (int) $render_end - (int) $render_start );

		self::assertStringContainsString( "const today = String(preferences.siteDate || '');", $render );
		self::assertStringContainsString( 'const retainedCurrent = current && !rolePersonIds.has(String(current));', $render );
		self::assertStringContainsString( "const roleDates = [held.midweek ? week.meetingDate : '', held.weekend ? week.weekendDate : '']", $render );
		self::assertStringContainsString( 'const rolePast = Boolean(today) && roleDates.length > 0 && roleDates.every((date) => date < today);', $render );
		self::assertStringContainsString( "const retainedLabel = rolePast ? 'retained' : 'retained; clear to remove';", $render );
		self::assertStringContainsString(
			'? [...roleOptions, [current, `${fullName(savedAssignment?.participant) || \'Current assignee\'} — ${retainedLabel}`]]',
			$render
		);
		self::assertStringNotContainsString( "|| 'Current assignee'} — retained; clear to remove`", $render );
		// The label is worked out per role and week, after `today`, and before the picker's options.
		$today_at    = strpos( $render, "const today = String(preferences.siteDate || '');" );
		$dates_at    = strpos( $render, 'const roleDates = [held.midweek' );
		$past_at     = strpos( $render, 'const rolePast = Boolean(today)' );
		$label_at    = strpos( $render, 'const retainedLabel = rolePast' );
		$options_at  = strpos( $render, 'const pickerOptions = retainedCurrent' );
		$template_at = strpos( $render, '— ${retainedLabel}`]]' );
		foreach ( array( $today_at, $dates_at, $past_at, $label_at, $options_at, $template_at ) as $position ) {
			self::assertIsInt( $position );
		}
		self::assertLessThan( $dates_at, $today_at );
		self::assertLessThan( $past_at, $dates_at );
		self::assertLessThan( $label_at, $past_at );
		self::assertLessThan( $options_at, $label_at );
		self::assertLessThan( $template_at, $options_at );
		// Only meetings that are all strictly before today count as past.
		self::assertStringNotContainsString( 'date <= today', $render );
		self::assertStringNotContainsString( 'roleDates.some(', $render );
	}

	public function test_support_revision_ui_is_attributed_reversible_and_accessible(): void {
		$dialog_start = strpos( $this->client, 'function openRevisionHistoryDialog' );
		$dialog_end   = strpos( $this->client, 'function scheduleRevisionHistoryDialog', false === $dialog_start ? 0 : $dialog_start );
		self::assertNotFalse( $dialog_start );
		self::assertNotFalse( $dialog_end );
		$dialog_helper = substr( $this->client, (int) $dialog_start, (int) $dialog_end - (int) $dialog_start );

		$start = strpos( $this->client, 'function supportRevisionHistoryDialog' );
		$end   = strpos( $this->client, 'async function updateSupportArchive', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$history = substr( $this->client, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( 'function supportRevisionHistoryDialog(period, revisionState, readOnly = false)', $history );
		self::assertStringContainsString( 'async function openSupportRevisionHistory(period, revisionState, trigger, readOnly = false)', $history );
		self::assertStringContainsString( 'openRevisionHistoryDialog({', $history );
		self::assertStringContainsString( "title: 'Support roster revision history'", $history );
		self::assertStringContainsString( 'showActor: true', $history );
		self::assertStringContainsString( 'checkRestorable: true', $history );
		self::assertStringContainsString( 'lockDuringRestore: true', $history );
		self::assertStringContainsString( 'const actor = showActor ? scheduleRevisionActor(revision) : null;', $dialog_helper );
		self::assertStringContainsString( 'p(`Change made by ${actor}`, \'clm-muted\')', $dialog_helper );
		self::assertStringContainsString( 'scheduleRevisionDate(revision.createdAt)', $history );
		self::assertStringContainsString( 'const structureMatches = checkRestorable ? revision?.restorable !== false : true;', $dialog_helper );
		self::assertStringContainsString( 'const restorable = checkRestorable ? (!readOnly && structureMatches) : true;', $dialog_helper );
		self::assertStringContainsString( 'if (checkRestorable) restoreButton.disabled = !restorable;', $dialog_helper );
		self::assertStringContainsString( 'This month is archived, so its versions are read-only until the month is restored.', $history );
		self::assertStringContainsString( 'Restore this archived month to make rollback available.', $history );
		self::assertStringContainsString( "'aria-labelledby': headingId", $dialog_helper );
		self::assertStringContainsString( "history.setAttribute('aria-busy', 'true');", $dialog_helper );
		self::assertStringContainsString( 'if (lockDuringRestore && (!restorable || restorePending)) return;', $dialog_helper );
		self::assertStringContainsString(
			'api(`support/revisions/${encodeURIComponent(revisionId)}/restore`',
			$history
		);
		self::assertStringContainsString( 'body: JSON.stringify({ expectedToken: revisionState.stateToken })', $history );
		self::assertStringContainsString( 'The current roster will be saved first. Other months will not change.', $history );
		self::assertStringContainsString(
			'It cannot update PDF files, copied messages, emails, printed copies, or screenshots already shared.',
			$history
		);
		self::assertStringContainsString( '{ hideCancel: true, initialFocus: intro, trackChanges: false }', $dialog_helper );
	}

	public function test_support_reset_auto_fill_and_history_are_month_scoped_and_stale_safe(): void {
		$render_start = strpos( $this->client, 'async function renderSupport' );
		$render_end   = strpos( $this->client, 'function talkAssigneeBaseLabel', false === $render_start ? 0 : $render_start );
		self::assertNotFalse( $render_start );
		self::assertNotFalse( $render_end );
		$render = substr( $this->client, (int) $render_start, (int) $render_end - (int) $render_start );

		self::assertStringContainsString(
			'api(`support/revisions?month=${encodeURIComponent(displayPeriod.month)}&year=${encodeURIComponent(displayPeriod.year)}`)',
			$render
		);
		self::assertStringContainsString( '.catch((error) => ({ data: null, error }))', $render );
		self::assertStringContainsString( 'const revisionStateError = revisionResult.error;', $render );
		self::assertStringContainsString( "button('Reset auto-fill'", $render );
		self::assertStringContainsString( '`Revision history (${revisionState.revisions.length})`', $render );
		self::assertStringContainsString( 'Number(revisionState.autoFillCount) > 0', $render );
		self::assertStringContainsString( 'historyButton.disabled = !revisionState.available;', $render );
		self::assertStringContainsString( "autoAssign.disabled = !revisionState.available;", $render );
		self::assertStringContainsString( "class: 'clm-schedule-month-options clm-support-month-options'", $render );
		self::assertStringContainsString( 'if (!readOnly) {', $render );
		self::assertStringContainsString( 'openSupportRevisionHistory(displayPeriod, revisionState, historyButton, true)', $render );
		self::assertStringContainsString( 'Saved-version protection is temporarily unavailable.', $render );
		self::assertStringContainsString( 'The roster remains visible and manual assignments can still be changed', $render );

		self::assertStringContainsString( "api('support/reset-auto-fill'", $this->client );
		self::assertStringContainsString( 'Only assignments still identified as Auto-fill choices in this month will be removed.', $this->client );
		self::assertStringContainsString( 'Manually chosen assignments will be kept.', $this->client );
		self::assertStringContainsString( 'this reset can be undone in Revision history', $this->client );
		self::assertStringContainsString( 'Other months will not change.', $this->client );
		self::assertStringContainsString( "'clm_stale_support_month'", $this->client );
		self::assertStringContainsString( "'clm_stale_support_revision'", $this->client );
		self::assertStringContainsString( "'stale_support_month'", $this->client );
		self::assertStringContainsString( "'stale_support_revision'", $this->client );
		self::assertStringContainsString( 'if (supportActionWasStale(error))', $this->client );
		self::assertStringContainsString( 'runSupportMonthAction(activeButton, \'Resetting…\'', $this->client );
		self::assertStringContainsString( "mount.setAttribute('inert', '')", $this->client );
		self::assertStringContainsString( "mount.setAttribute('aria-busy', 'true')", $this->client );
	}

	public function test_support_auto_fill_sends_revision_protection_and_manual_edits_advance_it(): void {
		$render_start = strpos( $this->client, 'async function renderSupport' );
		$render_end   = strpos( $this->client, 'function talkAssigneeBaseLabel', false === $render_start ? 0 : $render_start );
		self::assertNotFalse( $render_start );
		self::assertNotFalse( $render_end );
		$render = substr( $this->client, (int) $render_start, (int) $render_end - (int) $render_start );

		self::assertStringContainsString( 'month: displayPeriod.month', $render );
		self::assertStringContainsString( 'year: displayPeriod.year', $render );
		self::assertStringContainsString( 'expectedToken: revisionState.stateToken', $render );
		self::assertStringContainsString( 'if (saveResult?.stateToken) revisionState.stateToken = saveResult.stateToken;', $render );
		self::assertStringContainsString( "runSupportMonthAction(autoAssign, 'Auto-filling…'", $render );
		self::assertStringContainsString( 'supportMonthActionPending ||', $render );
		self::assertStringContainsString( "autoAssign.dataset.clmSupportMonthAction = 'true';", $render );
	}

	public function test_support_month_actions_lock_navigation_and_discard_stale_history_views(): void {
		$reset_start = strpos( $this->client, 'async function resetSupportAutoFill' );
		$reset_end   = strpos( $this->client, 'function supportRevisionHistoryDialog', false === $reset_start ? 0 : $reset_start );
		self::assertNotFalse( $reset_start );
		self::assertNotFalse( $reset_end );
		$reset = substr( $this->client, (int) $reset_start, (int) $reset_end - (int) $reset_start );
		self::assertStringContainsString( 'async function resetSupportAutoFill(period, revisionState, saveStates, draft)', $reset );
		self::assertLessThan(
			strpos( $reset, 'await Promise.all([...saveStates.values()]' ),
			strpos( $reset, "runSupportMonthAction(activeButton, 'Resetting…'" )
		);
		self::assertStringContainsString( 'supportViewMatchesPeriod(period)', $reset );

		$history_start = strpos( $this->client, 'async function openSupportRevisionHistory' );
		$history_end   = strpos( $this->client, 'async function updateSupportArchive', false === $history_start ? 0 : $history_start );
		self::assertNotFalse( $history_start );
		self::assertNotFalse( $history_end );
		$history = substr( $this->client, (int) $history_start, (int) $history_end - (int) $history_start );
		self::assertStringContainsString( 'supportHistoryRequestPending = true;', $history );
		self::assertStringContainsString( 'supportHistoryRequestPending = false;', $history );
		self::assertGreaterThanOrEqual( 2, substr_count( $history, '!trigger.isConnected' ) );
		self::assertGreaterThanOrEqual( 2, substr_count( $history, '!supportViewMatchesPeriod(period, readOnly)' ) );
		self::assertGreaterThanOrEqual( 2, substr_count( $history, 'supportMonthActionPending' ) );

		$lock_start = strpos( $this->client, 'async function runScopedMonthAction' );
		$lock_end   = strpos( $this->client, 'async function runScheduleMonthAction', false === $lock_start ? 0 : $lock_start );
		self::assertNotFalse( $lock_start );
		self::assertNotFalse( $lock_end );
		$lock_helper = substr( $this->client, (int) $lock_start, (int) $lock_end - (int) $lock_start );
		self::assertStringContainsString( 'if (isHistoryPending && isHistoryPending())', $lock_helper );

		$month_action_start = strpos( $this->client, 'async function runSupportMonthAction' );
		$month_action_end   = strpos( $this->client, 'async function resetSupportAutoFill', false === $month_action_start ? 0 : $month_action_start );
		self::assertNotFalse( $month_action_start );
		self::assertNotFalse( $month_action_end );
		$month_action = substr( $this->client, (int) $month_action_start, (int) $month_action_end - (int) $month_action_start );
		self::assertStringContainsString( 'runScopedMonthAction({', $month_action );
		self::assertStringContainsString( 'isHistoryPending: () => supportHistoryRequestPending', $month_action );
		self::assertStringContainsString( 'pendingCode: supportMonthActionPendingCode', $month_action );
		self::assertStringContainsString( "pendingClass: 'clm-support-month-pending'", $month_action );
		self::assertStringContainsString( "controlSelector: '[data-clm-support-month-action=\"true\"]'", $month_action );

		$archive_start = strpos( $this->client, 'async function updateSupportArchive' );
		$archive_end   = strpos( $this->client, 'function clearSupportAutoFillReport', false === $archive_start ? 0 : $archive_start );
		self::assertNotFalse( $archive_start );
		self::assertNotFalse( $archive_end );
		$archive = substr( $this->client, (int) $archive_start, (int) $archive_end - (int) $archive_start );
		self::assertLessThan(
			strpos( $archive, 'await Promise.all([...saveStates.values()]' ),
			strpos( $archive, "runSupportMonthAction(activeButton, archived ? 'Archiving…' : 'Restoring…'" )
		);
		self::assertStringContainsString( 'supportViewMatchesPeriod(period, !archived)', $archive );

		$render_start = strpos( $this->client, 'async function renderSupport' );
		$render_end   = strpos( $this->client, 'function talkAssigneeBaseLabel', false === $render_start ? 0 : $render_start );
		self::assertNotFalse( $render_start );
		self::assertNotFalse( $render_end );
		$render = substr( $this->client, (int) $render_start, (int) $render_end - (int) $render_start );
		$auto_start = strpos( $render, "runSupportMonthAction(autoAssign, 'Auto-filling…'" );
		self::assertNotFalse( $auto_start );
		self::assertLessThan(
			strpos( $render, 'await Promise.all([...saveStates.values()]', (int) $auto_start ),
			$auto_start
		);
		self::assertStringContainsString( 'updateSupportArchive(displayPeriod, true, saveStates)', $render );

		$dialog_start = strpos( $this->client, 'function openDialog' );
		$dialog_end   = strpos( $this->client, 'function formJson', false === $dialog_start ? 0 : $dialog_start );
		self::assertNotFalse( $dialog_start );
		self::assertNotFalse( $dialog_end );
		$dialog = substr( $this->client, (int) $dialog_start, (int) $dialog_end - (int) $dialog_start );
		self::assertStringContainsString( 'if (closed || (cancelled && (submitting || options.dismissible === false))) return;', $dialog );

		$report_start = strpos( $this->client, 'function showSupportAutoFillReport' );
		$report_end   = strpos( $this->client, 'async function renderSupport', false === $report_start ? 0 : $report_start );
		self::assertNotFalse( $report_start );
		self::assertNotFalse( $report_end );
		$report = substr( $this->client, (int) $report_start, (int) $report_end - (int) $report_start );
		self::assertStringContainsString( 'report.focus();', $report );
		self::assertStringNotContainsString( 'if (needsAttention) report.focus();', $report );
	}

	public function test_support_auto_fill_diagnostics_are_coarse_and_non_identifying(): void {
		$diagnostic = new ReflectionMethod( Support_Roster::class, 'auto_assign_skip_diagnostic' );
		$definition = array(
			'label'         => 'Platform',
			'approvalField' => 'is_approved_platform',
			'kind'          => 'platform',
			'genders'       => array( 'M' ),
			'meetingScope'  => 'both',
			'cooldownWeeks' => 2,
		);
		$week       = array(
			'id'        => 'week-current',
			'week_date' => 'AUGUST 20',
		);
		$calendar   = array(
			'nominalMeeting'   => '2026-08-20',
			'effectiveMeeting' => '2026-08-20',
			'weekend'          => '2026-08-23',
		);
		$participant = static fn( string $id ): array => array(
			'id'                        => $id,
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'gender'                    => 'M',
			'is_approved_platform'      => 1,
			'join_date'                 => '',
			'leave_date'                => '',
			'away_periods'              => '[]',
		);
		$role_blocked = $participant( 'private-role-id' );
		$role_blocked['is_approved_platform'] = 0;
		$unavailable = $participant( 'private-away-id' );
		$unavailable['away_periods'] = '[{"start":"2026-08-20","end":"2026-08-20","days":"midweek","note":"private note"}]';
		$participants = array(
			$role_blocked,
			$unavailable,
			$participant( 'private-support-id' ),
			$participant( 'private-meeting-id' ),
			$participant( 'private-talk-id' ),
			$participant( 'private-rotation-id' ),
		);
		$history = array(
			'total'    => array(),
			'role'     => array(),
			'prior'    => array( 'week-current' => array( 'week-prior' ) ),
			'adjacent' => array( 'week-current' => array( 'week-prior' ) ),
			'kinds'    => array(
				'week-prior' => array(
					'private-rotation-id' => array( 'platform' => true ),
				),
			),
		);
		$result = $diagnostic->invoke(
			null,
			$participants,
			$definition,
			$week,
			$calendar,
			'week-current',
			'platform',
			2,
			1,
			array( 'private-support-id' => true ),
			array( 'private-meeting-id' => true ),
			array( 'private-talk-id' => true ),
			$history
		);

		self::assertSame( 'mixed_constraints', $result['reasonCode'] );
		self::assertSame(
			array(
				'unavailable',
				'other_support_duty',
				'chairman_duty',
				'public_talk_duty',
				'rotation_cooldown',
			),
			$result['reasonCodes']
		);
		self::assertStringContainsString( 'does not rearrange other roles', $result['reason'] );
		$encoded = wp_json_encode( $result );
		self::assertIsString( $encoded );
		self::assertStringNotContainsString( 'private-', $encoded );
		self::assertStringNotContainsString( 'private note', $encoded );

		$unapproved_away = $participant( 'private-unapproved-away-id' );
		$unapproved_away['is_approved_platform'] = 0;
		$unapproved_away['away_periods'] = '[{"start":"2026-08-20","end":"2026-08-20","days":"midweek","note":"private note"}]';
		$causal = $diagnostic->invoke(
			null,
			array( $unapproved_away, $participant( 'private-busy-id' ) ),
			$definition,
			$week,
			$calendar,
			'week-current',
			'platform',
			2,
			1,
			array( 'private-busy-id' => true ),
			array(),
			array(),
			$history
		);
		self::assertSame( array( 'other_support_duty' ), $causal['reasonCodes'] );
		self::assertStringNotContainsString( 'availability', $causal['reason'] );
		self::assertStringNotContainsString( 'approval', $causal['reason'] );

		$changed = $diagnostic->invoke(
			null,
			array( $participant( 'private-changed-id' ) ),
			$definition,
			$week,
			$calendar,
			'week-current',
			'platform',
			2,
			1,
			array(),
			array(),
			array(),
			array(
				'total'    => array(),
				'role'     => array(),
				'prior'    => array( 'week-current' => array() ),
				'adjacent' => array( 'week-current' => array() ),
				'kinds'    => array(),
			)
		);
		self::assertSame( 'candidate_changed', $changed['reasonCode'] );
		self::assertSame( array( 'candidate_changed' ), $changed['reasonCodes'] );

		$empty = $diagnostic->invoke(
			null,
			array(),
			$definition,
			$week,
			$calendar,
			'week-current',
			'platform',
			2,
			1,
			array(),
			array(),
			array(),
			$history
		);
		self::assertSame( 'no_auto_fill_candidates', $empty['reasonCode'] );
		self::assertSame( array( 'no_auto_fill_candidates' ), $empty['reasonCodes'] );
	}

	public function test_support_auto_fill_returns_one_non_identifying_diagnostic_for_each_skipped_slot(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9897;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'firstrole' => array(
					'label'         => 'First role',
					'enabled'       => true,
					'approvalField' => 'is_approved_platform',
					'kind'          => 'first',
					'section'       => 'sound',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 0,
				),
				'secondrole' => array(
					'label'         => 'Second role',
					'enabled'       => true,
					'approvalField' => 'is_approved_platform',
					'kind'          => 'second',
					'section'       => 'sound',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 0,
				),
			),
		);
		$week = array(
			'id'        => 'week-active',
			'week_date' => 'AUGUST 22',
			'month'     => 8,
			'year'      => 2030,
		);
		$participant = array(
			'id'                        => 'private-participant-id',
			'group_id'                  => 1,
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'gender'                    => 'M',
			'is_approved_platform'      => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => '',
		);

		try {
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				array( $week ),
				array(),
				array(),
				array( $participant ),
				array(),
				array(),
				array( $week ),
				array(),
				array(),
			);
			$db->row_sets    = array( $participant );
			$GLOBALS['wpdb'] = $db;
			Support_Digests::reset_operational_week_cache();

			$result = Support_Roster::auto_assign( array( 'week-active' ), false );
			self::assertSame( 1, $result['assigned'] );
			self::assertSame( 1, $result['skipped'] );
			self::assertCount( $result['skipped'], $result['unassigned'] );
			self::assertSame( 'week-active', $result['unassigned'][0]['meetingWeekId'] );
			self::assertSame( 'AUGUST 22', $result['unassigned'][0]['weekDate'] );
			self::assertSame( 'secondrole', $result['unassigned'][0]['role'] );
			self::assertSame( 'Second role', $result['unassigned'][0]['roleLabel'] );
			self::assertSame( array( 'other_support_duty' ), $result['unassigned'][0]['reasonCodes'] );
			$encoded = wp_json_encode( $result['unassigned'] );
			self::assertIsString( $encoded );
			self::assertStringNotContainsString( 'private-participant-id', $encoded );
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'support_assignments' )
						&& 'firstrole' === ( $insert['data']['role'] ?? null )
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'audit_log' )
						&& 'support.auto_assign' === ( $insert['data']['action_name'] ?? null )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_auto_fill_rejects_cancelled_weeks_even_when_past_weeks_are_allowed(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9896;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$week = array(
			'id'        => 'week-cancelled',
			'week_date' => 'AUGUST 19-25',
			'month'     => 8,
			'year'      => 2030,
		);
		$event = array(
			'id'         => 'event-assembly',
			'type'       => 'assembly',
			'label'      => 'Circuit assembly',
			'start_date' => '2030-08-19',
			'end_date'   => '2030-08-25',
		);

		try {
			foreach ( array( false, true ) as $allow_historical ) {
				$db              = new SupportFieldWorkflowWpdb();
				$db->column_sets = array( array( 1 ), array( 1 ) );
				$db->result_sets = array(
					array( $week ),
					array(),
					array( $event ),
				);
				$GLOBALS['wpdb'] = $db;
				Support_Digests::reset_operational_week_cache();

				try {
					Support_Roster::auto_assign( array( 'week-cancelled' ), $allow_historical );
					self::fail( 'Expected a cancelled week to reject Auto-fill.' );
				} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
					self::assertSame( 'support_week_cancelled', $error->error_code() );
					self::assertSame( array(), $db->inserts );
				}
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_roster_uses_the_available_admin_width_without_removing_scroll_fallbacks(): void {
		$render = new ReflectionMethod( Admin::class, 'render_mount' );
		ob_start();
		$render->invoke( null, 'support', 'Support Roster' );
		$support = (string) ob_get_clean();
		ob_start();
		$render->invoke( null, 'schedule', 'Meeting Schedule' );
		$schedule = (string) ob_get_clean();
		self::assertStringContainsString( 'class="wrap clm-overseer-wrap clm-overseer-wrap-support"', $support );
		self::assertStringNotContainsString( 'clm-overseer-wrap-support', $schedule );
		self::assertStringContainsString( ".clm-overseer-wrap {\n\tmax-width: 1480px;", $this->styles );
		self::assertStringContainsString( ".clm-overseer-wrap-support {\n\tmax-width: none;", $this->styles );
		self::assertStringContainsString( ".clm-table-wrap {\n\tposition: relative;\n\toverflow-x: auto;", $this->styles );
		self::assertStringContainsString( '@media (max-width: 782px)', $this->styles );
	}

	public function test_admin_mount_omits_root_aria_live_and_renders_sibling_live_announcer(): void {
		$modules = ( new ReflectionClass( Admin::class ) )->getConstant( 'MODULES' );
		self::assertIsArray( $modules );
		self::assertNotEmpty( $modules );

		$screens = array();
		foreach ( $modules as $slug => $config ) {
			$screens[ $slug ] = (string) ( $config['title'] ?? $slug );
		}
		$screens['access'] = 'Roles & Access';

		$render = new ReflectionMethod( Admin::class, 'render_mount' );
		foreach ( $screens as $slug => $title ) {
			ob_start();
			$render->invoke( null, $slug, $title );
			$markup = (string) ob_get_clean();

			self::assertStringContainsString(
				'<div id="clm-overseer-app" data-module="' . $slug . '"></div>',
				$markup,
				'Expected #clm-overseer-app without aria-live for module ' . $slug
			);
			self::assertDoesNotMatchRegularExpression(
				'/id="clm-overseer-app"[^>]*aria-live=/',
				$markup,
				'#clm-overseer-app must not carry aria-live for module ' . $slug
			);
			self::assertStringContainsString(
				'<div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>',
				$markup,
				'Expected empty sibling visually-hidden live announcer for module ' . $slug
			);
			self::assertMatchesRegularExpression(
				'/<div id="clm-overseer-app" data-module="' . preg_quote( $slug, '/' ) . '"><\/div>\s*<div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"><\/div>/',
				$markup,
				'Expected live announcer outside #clm-overseer-app as a sibling for module ' . $slug
			);
		}
		self::assertStringContainsString( '.clm-sr-only {', $this->styles );
	}

	public function test_status_lines_that_change_in_place_are_spoken_without_the_root_live_region(): void {
		// These lines start empty and are filled later, so each is its own status region.
		self::assertStringContainsString( "const editingLabel = node('p', { class: 'clm-muted clm-service-edit-state', role: 'status', 'aria-live': 'polite', text: '' });", $this->client );
		self::assertStringContainsString( "const eligibilityLabel = node('p', { class: 'clm-muted clm-service-eligibility', role: 'status', 'aria-live': 'polite', text: '' });", $this->client );
		self::assertStringContainsString( "const copyStatus = node('p', { class: 'clm-muted', role: 'status', 'aria-live': 'polite', text: '' });", $this->client );
		// The road counts are spoken by the checklist's own count line; the summary repeats the same words, so it stays silent.
		self::assertStringNotContainsString( "progressText.setAttribute('role', 'status');", $this->client );
		self::assertStringContainsString( 'clm-territory-progress-count', $this->client );
		// The candidate count is said once the typing pauses, through the drawer's own region.
		self::assertStringNotContainsString( "search.addEventListener('input', renderCandidates);", $this->client );
		self::assertStringContainsString( 'if (board.isConnected && selectedSlot) announce(candidateStatus.textContent);', $this->client );
		// A month label that is drawn again with each screen cannot be a live region; the announcer names the month.
		self::assertStringNotContainsString( "periodLabel(schedulePeriod), 'aria-live'", $this->client );
		self::assertStringNotContainsString( "periodLabel(serviceSchedulePeriod), 'aria-live'", $this->client );
		self::assertStringNotContainsString( "periodLabel(supportPeriod), 'aria-live'", $this->client );
		self::assertSame( 3, substr_count( $this->client, "'data-clm-view-label': ''" ) );
		self::assertSame( 3, substr_count( $this->client, "previousButton.dataset.clmRefocus = 'previous-month';" ) );
	}

	public function test_field_service_uses_the_site_period_and_sends_only_changed_rows(): void {
		self::assertStringContainsString( 'const preferences = await getUiPreferences()', $this->client );
		// The site's latest month whose reports are due (see test_field_service_opens_on_the_latest_month_whose_reports_are_due).
		self::assertStringContainsString( 'const query = fieldServiceOpeningPeriod(preferences);', $this->client );
		self::assertStringContainsString( 'let selectedGroupId = null', $this->client );
		self::assertStringContainsString( "['', 'All authorized groups']", $this->client );
		self::assertStringContainsString( "select('fieldServiceGroupFilter'", $this->client );
		self::assertStringContainsString( '&groupId=${encodeURIComponent(String(selectedGroupId))}', $this->client );
		self::assertStringContainsString( '{ month: query.month, year: query.year, groupId: selectedGroupId }', $this->client );
		self::assertStringContainsString( 'let reportDirty = false', $this->client );
		self::assertStringContainsString( 'Discard unsaved field-service changes and load another group or reporting period?', $this->client );
		self::assertStringContainsString( "event.target.value = String(selectedGroupId ?? '')", $this->client );
		self::assertStringContainsString( 'focusTarget?.focus()', $this->client );
		self::assertStringContainsString( 'function normalizeFieldServiceValues(source)', $this->client );
		self::assertStringContainsString( 'function fieldServiceValuesMatch(left, right)', $this->client );
		self::assertStringContainsString( 'const payload = reports.flatMap', $this->client );
		self::assertStringContainsString( 'if (fieldServiceValuesMatch(normalizeFieldServiceValues(row), values)) return []', $this->client );
		self::assertStringContainsString( 'if (!hasData && !row.id) return []', $this->client );
		self::assertStringContainsString( 'clear: !hasData && Boolean(row.id)', $this->client );
		self::assertStringContainsString( "form.setAttribute('aria-busy', String(busy))", $this->client );
		self::assertStringContainsString( "status.setAttribute('role', 'alert')", $this->client );
	}

	public function test_schedule_uses_one_archive_month_and_previous_month_candidate_hints(): void {
		self::assertStringContainsString( 'api(`weeks?month=${schedulePeriod.month}&year=${schedulePeriod.year}`)', $this->client );
		self::assertStringContainsString( 'api(`weeks?month=${scheduleArchivePeriod.month}&year=${scheduleArchivePeriod.year}`)', $this->client );
		self::assertStringContainsString( '{ month: displayPeriod.month, year: displayPeriod.year, congregationWide: true }', $this->client );
		self::assertStringContainsString( "weekDialog(null, renderSchedule, displayPeriod)", $this->client );
		self::assertStringContainsString( 'previousButton.disabled = periodKey(previousPeriod) === periodKey(schedulePeriod)', $this->client );
		self::assertStringContainsString( 'nextButton.disabled = periodKey(nextPeriod) === periodKey(schedulePeriod)', $this->client );
		self::assertStringContainsString( 'createScheduleAssignmentBoard(week, id, preferences.showPreviousMonthInline === true)', $this->client );
		self::assertStringContainsString( 'const priorMonth = previousMonthHint(candidate.id)', $this->client );
		self::assertStringContainsString( "class: 'clm-schedule-previous-month'", $this->client );
		self::assertStringContainsString( 'const candidateHint = [assignmentContextHint, priorMonth].filter(Boolean).join', $this->client );
		self::assertStringContainsString( "text: 'Previous-month display'", $this->client );
		self::assertStringContainsString( 'Show prior-calendar-month assignments beside participant names while editing a week', $this->client );
		self::assertStringContainsString( 'data.showPreviousMonthInline !== false', $this->client );
		self::assertStringContainsString( "self::route( '/ui-preferences', 'GET', 'clm_access_console'", $this->routes );
		self::assertStringContainsString( "self::route(\n\t\t\t'/schedule/archive',", $this->routes );
		self::assertStringContainsString( "self::route(\n\t\t\t'/support/archive',", $this->routes );
		self::assertStringContainsString( 'Settings::update_support_archive(', $this->routes );
		self::assertStringContainsString( "array( 'month', 'archived' )", $this->routes );
		self::assertStringContainsString( "self::required_boolean( \$body, 'archived' )", $this->routes );
		self::assertStringContainsString( "'/schedule/revisions',", $this->routes );
		self::assertStringContainsString( 'Schedule::month_revisions(', $this->routes );
		self::assertStringContainsString( "'/schedule/auto-assign',", $this->routes );
		self::assertStringContainsString( "array( 'month', 'year', 'expectedToken' )", $this->routes );
		self::assertStringContainsString( "'/schedule/reset',", $this->routes );
		self::assertStringContainsString( 'Schedule::reset_month_assignments(', $this->routes );
		self::assertStringContainsString( "'/schedule/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore',", $this->routes );
		self::assertStringContainsString( "array( 'expectedToken' )", $this->routes );
		self::assertStringContainsString( "array( 'meetingPartId', 'participantId', 'role', 'classroom', 'expectedAssignmentId', 'expectedParticipantId', 'allowSameWeekConflict', 'sameWeekConflictToken' )", $this->routes );
		self::assertStringContainsString( 'if (!schedulePeriod) schedulePeriod = sitePeriod(preferences?.siteDate)', $this->client );
		self::assertStringContainsString( 'archivedMonths.has(periodKey(schedulePeriod))', $this->client );
		self::assertStringContainsString( "button('Restore month'", $this->client );
		self::assertStringContainsString( "monthActions.push(button('Add a missing week'", $this->client );

		$start       = (int) strpos( $this->settings, 'public static function ui_preferences' );
		$end         = (int) strpos( $this->settings, 'public static function assignment_orders_for_rules', $start );
		$preferences = substr( $this->settings, $start, $end - $start );
		self::assertStringContainsString( "'supportDefaultMonth'", $preferences );
		self::assertStringContainsString( "'showPreviousMonthInline'", $preferences );
		self::assertStringContainsString( "'scheduleArchivedMonths'", $preferences );
		self::assertStringContainsString( "'supportArchivedMonths'", $preferences );
		self::assertStringContainsString( "'serviceScheduleArchivedMonths'", $preferences );
		self::assertStringNotContainsString( 'supportSecurityPhone', $preferences );
		self::assertStringNotContainsString( 'supportSoundPhone', $preferences );

		$general_keys_start = (int) strpos( $this->settings, 'private const GENERAL_WRITE_KEYS' );
		$private_keys_start = (int) strpos( $this->settings, 'private const PRIVATE_KEYS', $general_keys_start );
		$general_keys       = substr( $this->settings, $general_keys_start, $private_keys_start - $general_keys_start );
		self::assertStringNotContainsString( "'supportArchivedMonths'", $general_keys );
		self::assertStringNotContainsString( "'serviceScheduleArchivedMonths'", $general_keys );
	}

	public function test_service_schedule_archive_and_revision_routes_use_the_narrow_module_capability(): void {
		$archive_path  = "'/service-schedule/archive',";
		$history_path  = "'/service-schedule/revisions',";
		$restore_path  = "'/service-schedule/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore',";
		$archive_start = strpos( $this->routes, $archive_path );
		$history_start = strpos( $this->routes, $history_path, false === $archive_start ? 0 : $archive_start );
		$restore_start = strpos( $this->routes, $restore_path, false === $history_start ? 0 : $history_start );
		$next_route    = strpos( $this->routes, "self::route( '/field-service'", false === $restore_start ? 0 : $restore_start );

		self::assertNotFalse( $archive_start );
		self::assertNotFalse( $history_start );
		self::assertNotFalse( $restore_start );
		self::assertNotFalse( $next_route );

		$archive = substr( $this->routes, (int) $archive_start, (int) $history_start - (int) $archive_start );
		self::assertStringContainsString( "'PUT'", $archive );
		self::assertStringContainsString( 'Capabilities::MANAGE_SERVICE_SCHEDULE', $archive );
		self::assertStringContainsString( 'Settings::update_service_schedule_archive(', $archive );
		self::assertStringContainsString( "array( 'month', 'archived' )", $archive );
		self::assertStringContainsString( "self::required_boolean( \$body, 'archived' )", $archive );

		$history = substr( $this->routes, (int) $history_start, (int) $restore_start - (int) $history_start );
		self::assertStringContainsString( "'GET'", $history );
		self::assertStringContainsString( 'Capabilities::MANAGE_SERVICE_SCHEDULE', $history );
		self::assertStringContainsString( 'Service_Schedule::month_revisions(', $history );

		$restore = substr( $this->routes, (int) $restore_start, (int) $next_route - (int) $restore_start );
		self::assertStringContainsString( "'POST'", $restore );
		self::assertStringContainsString( 'Capabilities::MANAGE_SERVICE_SCHEDULE', $restore );
		self::assertStringContainsString( 'Service_Schedule::restore_month_revision(', $restore );
		self::assertStringContainsString( "Controller::body( \$r, array( 'expectedToken' ), 2048 )", $restore );
	}

	public function test_week_assignment_history_routes_are_nested_and_restore_is_state_token_protected(): void {
		$get_path      = "'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions',";
		$restore_path  = "'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',";
		$get_start     = strpos( $this->routes, $get_path );
		$restore_start = strpos( $this->routes, $restore_path, false === $get_start ? 0 : $get_start );
		$patch_start   = strpos(
			$this->routes,
			"self::route( '/weeks/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH'",
			false === $restore_start ? 0 : $restore_start
		);
		self::assertNotFalse( $get_start );
		self::assertNotFalse( $restore_start );
		self::assertNotFalse( $patch_start );

		$get_route = substr( $this->routes, (int) $get_start, (int) $restore_start - (int) $get_start );
		self::assertStringContainsString( "'GET'", $get_route );
		self::assertStringContainsString( "Schedule::week_revisions( (string) \$r['id'] )", $get_route );

		$restore_route = substr( $this->routes, (int) $restore_start, (int) $patch_start - (int) $restore_start );
		self::assertStringContainsString( "'POST'", $restore_route );
		self::assertStringContainsString( 'Schedule::restore_week_revision(', $restore_route );
		self::assertStringContainsString( "(string) \$r['id']", $restore_route );
		self::assertStringContainsString( "(string) \$r['revision_id']", $restore_route );
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'expectedToken' ), 2048 )",
			$restore_route
		);
	}

	public function test_previous_month_display_defaults_on_and_preserves_an_explicit_opt_out(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9881;
		$user           = new WP_User( $user_id, array(), array( 'clm_access_console' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;

		try {
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ) );
			$db->result_sets = array( array() );
			$GLOBALS['wpdb'] = $db;
			$defaults = Settings::ui_preferences();
			self::assertTrue( $defaults['showPreviousMonthInline'] );
			self::assertSame( array(), $defaults['serviceScheduleArchivedMonths'] );

			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ) );
			$db->result_sets = array(
				array(
					array(
						'setting_key'   => 'showPreviousMonthInline',
						'setting_value' => 'false',
						'is_encrypted'  => 0,
					),
					array(
						'setting_key'   => 'serviceScheduleArchivedMonths',
						'setting_value' => '["2030-07"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			$preferences = Settings::ui_preferences();
			self::assertFalse( $preferences['showPreviousMonthInline'] );
			self::assertSame( array( '2030-07' ), $preferences['serviceScheduleArchivedMonths'] );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_field_service_opens_on_the_latest_month_whose_reports_are_due(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$original_now  = $GLOBALS['clm_test_now'];
		$user_id       = 9882;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array(), array( 'clm_access_console' => true ) );
		$GLOBALS['clm_test_current_user_id']    = $user_id;

		try {
			// The site's own date: the running month is not due until it is over.
			$expected = array(
				'2030-07-15 09:00:00' => '2030-06',
				'2030-07-31 23:59:00' => '2030-06',
				'2030-08-01 00:05:00' => '2030-07',
				'2031-01-01 00:00:00' => '2030-12',
			);
			foreach ( $expected as $now => $month ) {
				$GLOBALS['clm_test_now'] = $now;
				$db                      = new SupportFieldWorkflowWpdb();
				$db->column_sets         = array( array( 1 ) );
				$db->result_sets         = array( array() );
				$GLOBALS['wpdb']         = $db;
				$preferences             = Settings::ui_preferences();
				self::assertSame( $month, $preferences['latestDueReportMonth'], $now );
				self::assertSame( substr( $now, 0, 10 ), $preferences['siteDate'], $now );
			}
		} finally {
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}

		// The Field Service screen opens on it (this month only when WordPress does not say)
		// and keeps Month and Year for every other month.
		self::assertStringContainsString( 'return periodFromKey(preferences?.latestDueReportMonth) || sitePeriod(preferences?.siteDate);', $this->client );
		self::assertStringContainsString( "const monthSelect = select('month', monthOptions, query.month,", $this->client );
		self::assertStringContainsString( "const yearInput = input('year', query.year, 'number',", $this->client );
	}

	public function test_support_archive_mutation_is_authorized_narrow_and_audited(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9890;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array( null );
		$GLOBALS['wpdb']                         = $db;

		try {
			$result = Settings::update_support_archive( '2030-07', true );
			self::assertSame( array( '2030-07' ), $result['supportArchivedMonths'] );
			self::assertTrue( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'FOR UPDATE' ) ) );
			self::assertTrue( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' ) ) );
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'audit_log' )
						&& 'support.month.archive' === ( $insert['data']['action_name'] ?? null )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_service_schedule_archive_mutation_is_authorized_narrow_and_audited(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9895;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_service_schedule' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array( null );
		$GLOBALS['wpdb']                         = $db;

		try {
			$result = Settings::update_service_schedule_archive( '2030-07', true );
			self::assertSame( array( '2030-07' ), $result['serviceScheduleArchivedMonths'] );
			self::assertTrue(
				(bool) array_filter(
					$db->prepared,
					static fn( array $prepared ): bool => in_array( 'serviceScheduleArchivedMonths', $prepared['args'], true )
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'audit_log' )
						&& 'service_schedule.month.archive' === ( $insert['data']['action_name'] ?? null )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_service_schedule_archive_rejects_a_121st_month_before_persisting(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9896;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_service_schedule' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$months                                 = array();
		for ( $offset = 0; $offset < 120; ++$offset ) {
			$months[] = sprintf( '%04d-%02d', 2000 + intdiv( $offset, 12 ), 1 + ( $offset % 12 ) );
		}
		$db              = new SupportFieldWorkflowWpdb();
		$db->column_sets = array( array( 1 ), array( 1 ) );
		$db->row_sets    = array(
			array(
				'setting_value' => wp_json_encode( $months ),
				'is_encrypted'  => 0,
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			Settings::update_service_schedule_archive( '2010-01', true );
			self::fail( 'Expected the service-schedule archive limit to reject a 121st distinct month.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertStringContainsString( 'serviceScheduleArchivedMonths', $error->getMessage() );
			self::assertFalse(
				(bool) array_filter(
					$db->queries,
					static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_manual_and_batch_support_writers_reject_archived_months_before_writing(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9891;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;

		try {
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->row_sets    = array(
				array( 'id' => 'week-1', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
			);
			$db->result_sets = array(
				array(
					array(
						'setting_value' => '["2026-08"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			try {
				Support_Roster::set( array( 'meetingWeekId' => 'week-1', 'role' => 'platform', 'participantId' => null ) );
				self::fail( 'Expected an archived roster month to reject a manual change.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'support_month_archived', $error->error_code() );
				self::assertSame( array(), $db->inserts );
				self::assertContains( 'ROLLBACK', $db->queries );
			}

			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JANUARY 1', 'month' => 1, 'year' => 2026 ),
				),
				array(
					array(
						'setting_value' => '["2025-12"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			try {
				Support_Roster::auto_assign( array( 'week-1' ), true );
				self::fail( 'Expected an archived roster month to reject batch auto-assignment.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'support_month_archived', $error->error_code() );
				self::assertSame( array(), $db->inserts );
				self::assertContains( 'ROLLBACK', $db->queries );
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_schedule_week_structure_cannot_change_an_archived_support_roster(): void {
		$create = substr(
			$this->schedule,
			(int) strpos( $this->schedule, 'public static function create_week' ),
			(int) strpos( $this->schedule, 'public static function update_week' ) - (int) strpos( $this->schedule, 'public static function create_week' )
		);
		$update = substr(
			$this->schedule,
			(int) strpos( $this->schedule, 'public static function update_week' ),
			(int) strpos( $this->schedule, 'public static function delete_week' ) - (int) strpos( $this->schedule, 'public static function update_week' )
		);
		$delete = substr(
			$this->schedule,
			(int) strpos( $this->schedule, 'public static function delete_week' ),
			(int) strpos( $this->schedule, 'public static function create_part' ) - (int) strpos( $this->schedule, 'public static function delete_week' )
		);
		self::assertStringContainsString( 'assert_active_support_roster_period', $create );
		self::assertSame( 2, substr_count( $update, 'assert_active_support_roster_period' ) );
		self::assertStringContainsString( 'assert_active_support_roster_period', $delete );
		self::assertStringContainsString( 'assert_active_support_roster_period( $data )', $create );
		self::assertStringContainsString( 'assert_active_support_roster_period( $current_preview )', $update );
		self::assertStringContainsString( 'assert_active_support_roster_period( $prospective_preview )', $update );
		self::assertStringContainsString( 'assert_active_support_roster_period( $week )', $delete );
		self::assertStringContainsString( "'support_month_archived'", $this->schedule );
	}

	public function test_schedule_structure_guard_uses_monday_start_support_archive_owner(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9894;
		$user           = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'        => true,
				'clm_manage_support_roster' => true,
			)
		);
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$guard = new ReflectionMethod( Schedule::class, 'assert_active_support_roster_period' );

		try {
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				array(
					array(
						'setting_key'   => 'supportArchivedMonths',
						'setting_value' => '["2026-08"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			try {
				$guard->invoke(
					null,
					array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 )
				);
				self::fail( 'Expected the August support archive to protect September 3.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'support_month_archived', $error->error_code() );
			}

			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ) );
			$db->result_sets = array(
				array(
					array(
						'setting_key'   => 'supportArchivedMonths',
						'setting_value' => '["2026-09"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			$guard->invoke(
				null,
				array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 )
			);

			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ) );
			$db->result_sets = array(
				array(
					array(
						'setting_key'   => 'supportArchivedMonths',
						'setting_value' => '["2025-12"]',
						'is_encrypted'  => 0,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;
			try {
				$guard->invoke(
					null,
					array( 'id' => 'january-1', 'week_date' => 'JANUARY 1', 'month' => 1, 'year' => 2026 )
				);
				self::fail( 'Expected the December support archive to protect January 1.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 'support_month_archived', $error->error_code() );
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_schedule_archive_mutation_is_authorized_narrow_and_fail_closed(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9876;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_meeting_program' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array( null );
		$GLOBALS['wpdb']                         = $db;

		try {
			$result = Settings::update_schedule_archive( '2030-07', true );
			self::assertSame( array( '2030-07' ), $result['scheduleArchivedMonths'] );
			self::assertTrue( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, "setting_key = %s" ) && str_contains( $query, 'FOR UPDATE' ) ) );
			self::assertTrue( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' ) ) );

			$GLOBALS['clm_test_current_user_id'] = 0;
			$this->expectException( \CLM\OverseerSuite\Domain\Domain_Error::class );
			Settings::update_schedule_archive( '2030-08', true );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_ui_preferences_fail_closed_when_archive_state_cannot_be_read(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9877;
		$user           = new WP_User( $user_id, array(), array( 'clm_access_console' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ) );
		$db->fail_result_call                    = 1;
		$GLOBALS['wpdb']                         = $db;
		try {
			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'preferences could not be read safely' );
			Settings::ui_preferences();
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_schedule_archive_rolls_back_when_mandatory_audit_fails(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9880;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_meeting_program' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->row_sets                            = array( null );
		$db->fail_audit_insert                   = true;
		$GLOBALS['wpdb']                         = $db;

		try {
			Settings::update_schedule_archive( '2030-09', true );
			self::fail( 'Expected the archive mutation to roll back when audit storage fails.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'audit trail is unavailable', $error->getMessage() );
			self::assertContains( 'ROLLBACK', $db->queries );
			self::assertTrue(
				(bool) array_filter(
					$db->queries,
					static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' )
				)
			);
			self::assertTrue(
				(bool) array_filter(
					$db->inserts,
					static fn( array $insert ): bool => str_ends_with( $insert['table'], 'audit_log' )
				)
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_schedule_archive_rejects_a_121st_month_before_persisting(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9878;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_meeting_program' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$months                                 = array();
		for ( $offset = 0; $offset < 120; ++$offset ) {
			$months[] = sprintf( '%04d-%02d', 2000 + intdiv( $offset, 12 ), 1 + ( $offset % 12 ) );
		}
		$db              = new SupportFieldWorkflowWpdb();
		$db->column_sets = array( array( 1 ), array( 1 ) );
		$db->row_sets    = array( array( 'setting_value' => wp_json_encode( $months ), 'is_encrypted' => 0 ) );
		$GLOBALS['wpdb'] = $db;

		try {
			Settings::update_schedule_archive( '2010-01', true );
			self::fail( 'Expected the archive limit to reject a 121st distinct month.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertStringContainsString( 'scheduleArchivedMonths', $error->getMessage() );
			self::assertFalse( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' ) ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_schedule_archive_lock_read_failure_aborts_before_persisting(): void {
		$original_user = $GLOBALS['clm_test_current_user_id'];
		$user_id       = 9879;
		$user           = new WP_User( $user_id, array(), array( 'clm_manage_meeting_program' => true ) );
		$GLOBALS['clm_test_users'][ $user_id ] = $user;
		$GLOBALS['clm_test_current_user_id']    = $user_id;
		$db                                      = new SupportFieldWorkflowWpdb();
		$db->column_sets                         = array( array( 1 ), array( 1 ) );
		$db->fail_row_call                       = 1;
		$GLOBALS['wpdb']                         = $db;

		try {
			Settings::update_schedule_archive( '2030-07', true );
			self::fail( 'Expected the archive lock read to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'could not be locked safely', $error->getMessage() );
			self::assertSame( array(), $db->inserts );
			self::assertFalse( (bool) array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' ) ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_congregation_wide_exports_explain_the_hidden_scope(): void {
		self::assertStringContainsString( "type: 'hidden', name: 'groupId'", $this->client );
		self::assertStringContainsString( 'The hidden group scope only binds authorization and auditing', $this->client );
		self::assertStringContainsString( 'congregationWide: true', $this->client );
	}

	public function test_has_chairman_duty_enforces_exact_case_in_php_without_binary_sql_wrapper(): void {
		$method = new ReflectionMethod( Support_Roster::class, 'has_chairman_duty' );
		$db     = new SupportFieldWorkflowWpdb();
		$db->result_sets = array(
			array(
				array(
					'id'        => 'assign-wrong-case',
					'role'      => 'Chairman',
					'part_type' => 'chairman',
				),
			),
			array(
				array(
					'id'        => 'assign-wrong-case',
					'role'      => 'Chairman',
					'part_type' => 'chairman',
				),
				array(
					'id'        => 'assign-exact',
					'role'      => 'chairman',
					'part_type' => 'chairman',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		self::assertFalse( $method->invoke( null, 'participant-1', 'week-1' ) );
		self::assertTrue( $method->invoke( null, 'participant-1', 'week-1' ) );
		self::assertStringContainsString( 'AND mp.part_type = %s', $db->queries[0] );
		self::assertStringContainsString( 'AND a.role = %s', $db->queries[0] );
		self::assertStringNotContainsString( 'BINARY mp.part_type', $db->queries[0] );
		self::assertStringNotContainsString( 'BINARY a.role', $db->queries[0] );
	}

	public function test_public_talk_away_participant_ids_by_dates_groups_and_locks_bounded_batch(): void {
		$db              = new SupportFieldWorkflowWpdb();
		$db->result_sets = array(
			array(
				array( 'date' => '2030-07-07', 'participant_id' => 'p-2' ),
				array( 'date' => '2030-07-07', 'participant_id' => 'p-1' ),
				array( 'date' => '2030-07-07', 'participant_id' => 'p-1' ),
				array( 'date' => '2030-07-14', 'participant_id' => 'p-3' ),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$grouped = Public_Talk_Away::participant_ids_by_dates( array( '2030-07-14', '2030-07-07', '2030-07-07' ), true );
		self::assertSame(
			array(
				'2030-07-07' => array( 'p-2', 'p-1' ),
				'2030-07-14' => array( 'p-3' ),
			),
			$grouped
		);
		self::assertCount( 1, $db->queries );
		self::assertStringContainsString( 'WHERE date IN (%s,%s)', $db->queries[0] );
		self::assertStringContainsString( 'LIMIT 2001 FOR UPDATE', $db->queries[0] );
		self::assertSame( array(), Public_Talk_Away::participant_ids_by_dates( array(), true ) );
		// Without the flag it is a plain read: the support roster uses it that way.
		Public_Talk_Away::participant_ids_by_dates( array( '2030-07-07' ) );
		self::assertCount( 2, $db->queries );
		self::assertStringContainsString( 'WHERE date IN (%s)', $db->queries[1] );
		self::assertStringNotContainsString( 'FOR UPDATE', $db->queries[1] );
	}

	public function test_support_auto_assign_reads_twelve_weeks_in_one_batch_and_locks_only_the_chosen_brothers(): void {
		$original_user                         = $GLOBALS['clm_test_current_user_id'];
		$user_id                               = 9898;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_current_user_id']   = $user_id;

		$start               = new DateTimeImmutable( '2030-07-01', new DateTimeZone( 'UTC' ) );
		$weeks               = array();
		$week_ids            = array();
		$meeting_assignments = array();
		$public_talks        = array();
		$public_talk_away    = array();
		for ( $w = 0; $w < 12; $w++ ) {
			$mon       = $start->modify( '+' . ( $w * 7 ) . ' days' );
			$sun       = $mon->modify( '+6 days' );
			$id        = sprintf( 'week-%02d', $w + 1 );
			$week_ids[] = $id;
			$week_date = $mon->format( 'n' ) === $sun->format( 'n' )
				? strtoupper( $mon->format( 'F' ) ) . ' ' . $mon->format( 'j' ) . '-' . $sun->format( 'j' )
				: strtoupper( $mon->format( 'F' ) ) . ' ' . $mon->format( 'j' ) . '-' . strtoupper( $sun->format( 'F' ) ) . ' ' . $sun->format( 'j' );
			$weeks[] = array(
				'id'        => $id,
				'week_date' => $week_date,
				'month'     => (int) $mon->format( 'n' ),
				'year'      => (int) $mon->format( 'Y' ),
			);
			$meeting_assignments[] = array(
				'meeting_week_id' => $id,
				'participant_id'  => sprintf( 'p-%02d', ( $w % 20 ) + 1 ),
				'role'            => 'chairman',
				'part_type'       => 'chairman',
			);
			$meeting_assignments[] = array(
				'meeting_week_id' => $id,
				'participant_id'  => sprintf( 'p-%02d', ( ( $w + 1 ) % 20 ) + 1 ),
				'role'            => 'student',
				'part_type'       => 'talk',
			);
			$public_talks[] = array(
				'date'                             => $sun->format( 'Y-m-d' ),
				'is_local'                         => 1,
				'speaker_participant_id'           => sprintf( 'p-%02d', ( ( $w + 2 ) % 20 ) + 1 ),
				'chairman_participant_id'          => sprintf( 'p-%02d', ( ( $w + 3 ) % 20 ) + 1 ),
				'watchtower_reader_participant_id' => sprintf( 'p-%02d', ( ( $w + 4 ) % 20 ) + 1 ),
			);
			$public_talk_away[] = array(
				'date'           => $sun->format( 'Y-m-d' ),
				'participant_id' => sprintf( 'p-%02d', ( ( $w + 5 ) % 20 ) + 1 ),
			);
		}

		$participants = array(
			array(
				'id'                            => 'p-lowercase-gender',
				'group_id'                      => 1,
				'active'                        => 1,
				'recommendation_percentage'     => 100,
				'gender'                        => 'm',
				'is_approved_platform'          => 1,
				'is_approved_roving_mic'        => 1,
				'is_approved_sound_control'     => 1,
				'is_approved_hall_attendant'    => 1,
				'is_approved_parking_attendant' => 1,
				'join_date'                     => null,
				'leave_date'                    => null,
				'away_periods'                  => '[]',
				'private_payload_encrypted'     => '',
			),
		);
		for ( $i = 1; $i <= 20; $i++ ) {
			$participants[] = array(
				'id'                            => sprintf( 'p-%02d', $i ),
				'group_id'                      => 1,
				'active'                        => 1,
				'recommendation_percentage'     => 100,
				'gender'                        => 'M',
				'is_approved_platform'          => 1,
				'is_approved_roving_mic'        => 1,
				'is_approved_sound_control'     => 1,
				'is_approved_hall_attendant'    => 1,
				'is_approved_parking_attendant' => 1,
				'join_date'                     => null,
				'leave_date'                    => null,
				'away_periods'                  => '[]',
				'private_payload_encrypted'     => '',
			);
		}

		try {
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				$weeks,
				array(),
				array(),
				$participants,
				array(),
				$meeting_assignments,
				$public_talks,
				$public_talk_away,
				// No regular Watchtower conductor.
				array(),
				$weeks,
				array(),
				array(),
			);
			$rows_by_id       = array_column( $participants, null, 'id' );
			$db->row_resolver = static fn( array $prepared ): ?array => $rows_by_id[ (string) ( $prepared['args'][1] ?? '' ) ] ?? null;
			$GLOBALS['wpdb']  = $db;
			Support_Digests::reset_operational_week_cache();

			$result = Support_Roster::auto_assign( $week_ids, false );
			self::assertSame( 96, $result['assigned'] );
			self::assertSame( 0, $result['skipped'] );
			self::assertSame( array(), $result['unassigned'] );

			$for_update_queries = array_values(
				array_filter(
					$db->queries,
					static fn( string $query ): bool => str_contains( $query, 'FOR UPDATE' )
				)
			);
			// Two batch locks (the selected weeks and their support rows), then one
			// primary-key lock for each brother chosen: 12 weeks x 8 roles.
			self::assertCount( 2 + 96, $for_update_queries );
			self::assertStringContainsString( 'WHERE id IN', $for_update_queries[0] );
			self::assertStringContainsString( 'WHERE meeting_week_id IN', $for_update_queries[1] );
			self::assertSame(
				array( 'SELECT * FROM %i WHERE id = %s FOR UPDATE' ),
				array_values( array_unique( array_slice( $for_update_queries, 2 ) ) )
			);
			// The brothers and their other duties are each read once for all twelve
			// weeks, without row locks.
			$batch_reads = array();
			foreach (
				array(
					'participants' => 'AND gender = %s',
					'meeting'      => 'WHERE mp.meeting_week_id IN',
					'talks'        => 'chairman_participant_id IS NOT NULL',
					'away'         => 'SELECT date, participant_id FROM %i WHERE date IN',
				) as $name => $needle
			) {
				$batch_reads[ $name ] = array_values(
					array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, $needle ) )
				);
				self::assertCount( 1, $batch_reads[ $name ], $name );
				self::assertStringNotContainsString( 'FOR UPDATE', $batch_reads[ $name ][0], $name );
			}
			// No per-candidate conflict reads.
			self::assertSame(
				array(),
				array_values(
					array_filter(
						$db->queries,
						static fn( string $query ): bool => str_contains( $query, 'AND participant_id = %s' )
							|| str_contains( $query, 'AND a.participant_id = %s' )
							|| str_contains( $query, 'speaker_participant_id = %s' )
					)
				)
			);
			// Nobody is given a duty the batch said he already has, or two support duties in a week.
			$chairman_by_week = array();
			$talk_ids_by_week = array();
			foreach ( $week_ids as $index => $id ) {
				$chairman_by_week[ $id ] = sprintf( 'p-%02d', ( $index % 20 ) + 1 );
				$talk_ids_by_week[ $id ] = array(
					$public_talks[ $index ]['speaker_participant_id'],
					$public_talks[ $index ]['chairman_participant_id'],
					$public_talks[ $index ]['watchtower_reader_participant_id'],
					$public_talk_away[ $index ]['participant_id'],
				);
			}
			$seen = array();
			foreach ( $db->inserts as $insert ) {
				if ( ! str_ends_with( $insert['table'], 'support_assignments' ) ) {
					continue;
				}
				$row_week = (string) $insert['data']['meeting_week_id'];
				$row_who  = (string) $insert['data']['participant_id'];
				$row_role = (string) $insert['data']['role'];
				self::assertArrayNotHasKey( $row_week . '|' . $row_who, $seen );
				$seen[ $row_week . '|' . $row_who ] = true;
				if ( \CLM\OverseerSuite\Domain\Support_Roles::applies_to( $row_role, 'midweek' ) ) {
					self::assertNotSame( $chairman_by_week[ $row_week ], $row_who, $row_week . ' ' . $row_role );
				}
				if ( \CLM\OverseerSuite\Domain\Support_Roles::applies_to( $row_role, 'weekend' ) ) {
					self::assertNotContains( $row_who, $talk_ids_by_week[ $row_week ], $row_week . ' ' . $row_role );
				}
			}
			self::assertCount( 96, $seen );
			// Lowercase 'm' participant must be excluded by exact-case PHP check.
			$assigned_ids = array_column(
				array_column(
					array_filter(
						$db->inserts,
						static fn( array $insert ): bool => str_ends_with( $insert['table'], 'support_assignments' )
					),
					'data'
				),
				'participant_id'
			);
			self::assertNotContains( 'p-lowercase-gender', $assigned_ids );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_auto_assign_skips_unneeded_weekend_and_empty_role_batch_queries(): void {
		$original_user                         = $GLOBALS['clm_test_current_user_id'];
		$user_id                               = 9899;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_current_user_id']   = $user_id;
		$week                                  = array(
			'id'        => 'week-midweek-only',
			'week_date' => 'AUGUST 19-25',
			'month'     => 8,
			'year'      => 2030,
		);

		try {
			// Empty enabled_roles skips participant and all conflict batch queries.
			$GLOBALS['clm_test_congregation_profile'] = array(
				'supportRoles' => array(
					'platform' => array(
						'label'         => 'Platform',
						'enabled'       => false,
						'approvalField' => 'is_approved_platform',
						'kind'          => 'platform',
						'section'       => 'sound',
						'genders'       => array( 'M' ),
						'meetingScope'  => 'midweek',
						'cooldownWeeks' => 0,
					),
				),
			);
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array( array( $week ), array(), array() );
			$GLOBALS['wpdb'] = $db;
			Support_Digests::reset_operational_week_cache();

			$empty_result = Support_Roster::auto_assign( array( 'week-midweek-only' ), false );
			self::assertSame( 0, $empty_result['assigned'] );
			self::assertSame( 0, $empty_result['skipped'] );
			$empty_for_updates = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'FOR UPDATE' ) ) );
			self::assertCount( 1, $empty_for_updates );

			// Midweek-only enabled roles skip public_talks and public_talk_away batch queries.
			$GLOBALS['clm_test_congregation_profile']['supportRoles']['platform']['enabled'] = true;
			$db              = new SupportFieldWorkflowWpdb();
			$db->column_sets = array( array( 1 ), array( 1 ) );
			$db->result_sets = array(
				array( $week ),
				array(),
				array(),
				array(),
				array(),
				array(),
				array( $week ),
				array(),
				array(),
			);
			$GLOBALS['wpdb'] = $db;
			Support_Digests::reset_operational_week_cache();

			$midweek_result = Support_Roster::auto_assign( array( 'week-midweek-only' ), false );
			self::assertSame( 0, $midweek_result['assigned'] );
			self::assertSame( 1, $midweek_result['skipped'] );
			$midweek_for_updates = array_values( array_filter( $db->queries, static fn( string $q ): bool => str_contains( $q, 'FOR UPDATE' ) ) );
			// The weeks and their support rows are locked; the other reads are plain.
			self::assertCount( 2, $midweek_for_updates );
			self::assertStringContainsString( 'WHERE mp.meeting_week_id IN', implode( "\n", $db->queries ) );
			self::assertStringNotContainsString( 'WHERE date IN', implode( "\n", $db->queries ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_support_auto_assign_checks_the_chosen_brother_again_under_a_row_lock(): void {
		$original_user                         = $GLOBALS['clm_test_current_user_id'];
		$user_id                               = 9897;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array(), array( 'clm_manage_support_roster' => true ) );
		$GLOBALS['clm_test_current_user_id']   = $user_id;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'platform' => array(
					'label'         => 'Platform',
					'enabled'       => true,
					'approvalField' => 'is_approved_platform',
					'kind'          => 'platform',
					'section'       => 'sound',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 0,
				),
			),
		);
		$week   = array(
			'id'        => 'week-recheck',
			'week_date' => 'AUGUST 19-25',
			'month'     => 8,
			'year'      => 2030,
		);
		$person = static fn( string $id ): array => array(
			'id'                        => $id,
			'group_id'                  => 1,
			'active'                    => 1,
			'recommendation_percentage' => 100,
			'gender'                    => 'M',
			'is_approved_platform'      => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => '',
		);
		// What a change made between the list read and the row lock can look like.
		$changes = array(
			'deleted'       => static fn( array $row ): ?array => null,
			'inactive'      => static fn( array $row ): ?array => array( 'active' => 0 ) + $row,
			'no auto-fill'  => static fn( array $row ): ?array => array( 'recommendation_percentage' => 0 ) + $row,
			'other group'   => static fn( array $row ): ?array => array( 'group_id' => 2 ) + $row,
			'not approved'  => static fn( array $row ): ?array => array( 'is_approved_platform' => 0 ) + $row,
			'not a brother' => static fn( array $row ): ?array => array( 'gender' => 'F' ) + $row,
		);

		try {
			foreach ( $changes as $label => $change ) {
				$db              = new SupportFieldWorkflowWpdb();
				$db->column_sets = array( array( 1 ), array( 1 ) );
				$db->result_sets = array(
					array( $week ),
					array(),
					array(),
					array( $person( 'brother-a' ), $person( 'brother-b' ) ),
					array(),
					array(),
					array( $week ),
					array(),
					array(),
				);
				$locked           = array();
				$db->row_resolver = static function ( array $prepared ) use ( &$locked, $person, $change ): ?array {
					$id       = (string) ( $prepared['args'][1] ?? '' );
					$locked[] = $id;
					return 1 === count( $locked ) ? $change( $person( $id ) ) : $person( $id );
				};
				$GLOBALS['wpdb']  = $db;
				Support_Digests::reset_operational_week_cache();

				$result = Support_Roster::auto_assign( array( 'week-recheck' ), false );

				self::assertSame( 1, $result['assigned'], $label );
				self::assertCount( 2, $locked, $label );
				self::assertNotSame( $locked[0], $locked[1], $label );
				$assigned = array_values(
					array_filter(
						$db->inserts,
						static fn( array $insert ): bool => str_ends_with( $insert['table'], 'support_assignments' )
					)
				);
				self::assertCount( 1, $assigned, $label );
				// The first choice had changed, so the next brother got the duty.
				self::assertSame( $locked[1], $assigned[0]['data']['participant_id'], $label );
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}
}
