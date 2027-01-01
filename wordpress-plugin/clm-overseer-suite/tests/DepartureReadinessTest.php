<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Publisher_Record_Export;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Publisher_Records;
use CLM\OverseerSuite\Domain\Support_Digests;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The checklist shown before a publisher is marked as departed, and the PDF of
 * the last two service years, on the plugin's own tables and SQL (SqliteWpdb).
 *
 * Today is Thursday 10 January 2030, in service year 2030.
 */
final class DepartureReadinessTest extends TestCase {
	private const USER  = 993301;
	private const GROUP = 4;
	private const TODAY = '2030-01-10';

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions', 'clm_test_options', 'clm_test_transients', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_congregation_profile' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();
	/** @var list<string> */
	private array $logged = array();

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->db                         = new SqliteWpdb();
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_now']          = self::TODAY . ' 12:00:00';
		$GLOBALS['clm_test_users']        = array();
		$this->forget();
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
		$this->put( 'groups', array( 'id' => self::GROUP, 'public_id' => 'g4', 'label' => 'Group 3', 'display_order' => 4 ) );
		$this->person( 'p-leo', 'Leo', 'Leaver' );
		$this->person( 'p-ann', 'Ann', 'Other', array( 'gender' => 'F' ) );
		$this->signIn( Capabilities::coordinator_defaults() );
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forget();
	}

	public function test_somebody_without_duties_may_leave_and_every_check_says_what_it_looked_at(): void {
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		self::assertSame( array(), $result['blockers'] );
		self::assertSame( self::TODAY, $result['leaveDate'] );
		self::assertSame( Support_Digests::format_date( self::TODAY ), $result['leaveDateText'] );
		self::assertSame( array( 'none' ), array_values( array_unique( array_column( $result['reminders']['items'], 'state' ) ) ) );
		self::assertSame(
			array( 'watchtower_conductor', 'talks_away', 'field_service_meetings', 'responsibilities', 'public_witnessing', 'maintenance', 'territories', 'shepherding', 'report_permissions', 'emergency', 'login', 'devices' ),
			array_column( $result['reminders']['items'], 'key' )
		);
		self::assertSame( array(), $result['reminders']['hidden'] );
		self::assertSame( array(), $this->logged );
	}

	public function test_the_duties_that_refuse_a_departure_are_listed_by_name_and_refuse_it(): void {
		$this->db->update( 'wp_clm_groups', array( 'assistant_participant_id' => 'p-leo' ), array( 'id' => self::GROUP ) );
		$this->put( 'service_schedule_assignments', array( 'id' => 's1', 'kind' => 'weekday_group_lead', 'slot_key' => 'x', 'assignment_date' => '2030-01-16', 'group_id' => self::GROUP, 'participant_id' => 'p-leo' ) );
		$this->put( 'service_schedule_assignments', array( 'id' => 's0', 'kind' => 'cart_group', 'slot_key' => 'y', 'assignment_date' => self::TODAY, 'group_id' => self::GROUP, 'participant_id' => 'p-leo' ) );
		$this->put( 'public_talks', array( 'id' => 't1', 'date' => '2030-01-13', 'title' => 'A talk', 'status' => 'planned', 'chairman_participant_id' => 'p-leo', 'watchtower_reader_participant_id' => 'p-leo' ) );

		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertFalse( $result['canDepart'] );
		$kind = Congregation_Profile::service_schedule_kinds()['weekday_group_lead']['label'];
		self::assertSame(
			array(
				'Group assistant — Group 3',
				'Weekend chairman — ' . Support_Digests::format_date( '2030-01-13' ),
				'Watchtower reader — ' . Support_Digests::format_date( '2030-01-13' ),
				'Service schedule — ' . Support_Digests::format_date( '2030-01-16' ) . ' (' . $kind . ')',
			),
			array_column( $result['blockers'], 'label' )
		);
		self::assertSame( array( 'groups', 'talks', 'talks', 'service-schedule' ), array_column( $result['blockers'], 'routeKey' ) );

		$this->db->update( 'wp_clm_groups', array( 'assistant_participant_id' => null ), array( 'id' => self::GROUP ) );
		try {
			Participants::update( 'p-leo', array( 'active' => false, 'leaveDate' => self::TODAY ) );
			self::fail( 'The departure was not refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( array( 409, 'participant_has_future_assignments' ), array( $error->status(), $error->error_code() ) );
			self::assertSame( array( 'talks', 'talks', 'service-schedule' ), array_column( $error->data()['blockers'], 'routeKey' ) );
		}
	}

	public function test_a_duty_that_cannot_be_checked_never_reads_as_free_to_leave(): void {
		$this->db->query( 'DROP TABLE wp_clm_service_schedule_assignments' );
		$this->expectException( RuntimeException::class );
		Participants::departure_readiness( 'p-leo', self::TODAY );
	}

	public function test_meeting_and_support_weeks_batch_event_lookups_with_identical_readiness_and_save_blockers(): void {
		// Week 1: midweek on TODAY (not a blocker), weekend on 2030-01-13 (blocker).
		$this->put( 'meeting_weeks', array( 'id' => 'mw1', 'week_date' => 'JANUARY 7-13', 'bible_reading' => 'Genesis 1-2', 'month' => 1, 'year' => 2030 ) );
		// Week 2: circuit visit moves midweek from Thu 2030-01-17 to Tue 2030-01-15; weekend stays 2030-01-20.
		$this->put( 'meeting_weeks', array( 'id' => 'mw2', 'week_date' => 'JANUARY 14-20', 'bible_reading' => 'Genesis 3-5', 'month' => 1, 'year' => 2030 ) );
		// Week 3: cancelling assembly cancels both midweek (2030-01-24) and weekend (2030-01-27).
		$this->put( 'meeting_weeks', array( 'id' => 'mw3', 'week_date' => 'JANUARY 21-27', 'bible_reading' => 'Genesis 6-8', 'month' => 1, 'year' => 2030 ) );
		// Week 4: normal future week crossing month boundary (midweek 2030-01-31).
		$this->put( 'meeting_weeks', array( 'id' => 'mw4', 'week_date' => 'JANUARY 28-FEBRUARY 3', 'bible_reading' => 'Genesis 9-11', 'month' => 1, 'year' => 2030 ) );

		$this->put( 'meeting_parts', array( 'id' => 'mp2', 'meeting_week_id' => 'mw2', 'section' => 'treasures', 'part_number' => 1, 'title' => 'Treasures Talk', 'part_type' => 'talk' ) );
		$this->put( 'meeting_parts', array( 'id' => 'mp3', 'meeting_week_id' => 'mw3', 'section' => 'treasures', 'part_number' => 2, 'title' => 'Cancelled Reading', 'part_type' => 'reading' ) );
		$this->put( 'meeting_parts', array( 'id' => 'mp4', 'meeting_week_id' => 'mw4', 'section' => 'treasures', 'part_number' => 2, 'title' => 'Bible Reading', 'part_type' => 'reading' ) );

		$this->put( 'assignments', array( 'id' => 'ma2', 'meeting_part_id' => 'mp2', 'participant_id' => 'p-leo', 'group_id' => self::GROUP, 'role' => 'main' ) );
		$this->put( 'assignments', array( 'id' => 'ma3', 'meeting_part_id' => 'mp3', 'participant_id' => 'p-leo', 'group_id' => self::GROUP, 'role' => 'main' ) );
		$this->put( 'assignments', array( 'id' => 'ma4', 'meeting_part_id' => 'mp4', 'participant_id' => 'p-leo', 'group_id' => self::GROUP, 'role' => 'main' ) );

		$this->put( 'support_assignments', array( 'id' => 'sa1', 'meeting_week_id' => 'mw1', 'role' => 'hallAttendant', 'participant_id' => 'p-leo', 'group_id' => self::GROUP ) );
		$this->put( 'support_assignments', array( 'id' => 'sa2', 'meeting_week_id' => 'mw2', 'role' => 'platform', 'participant_id' => 'p-leo', 'group_id' => self::GROUP ) );
		$this->put( 'support_assignments', array( 'id' => 'sa3', 'meeting_week_id' => 'mw3', 'role' => 'soundControl1', 'participant_id' => 'p-leo', 'group_id' => self::GROUP ) );

		$this->put(
			'congregation_events',
			array(
				'id'         => 'ev-visit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit Overseer Visit',
				'start_date' => '2030-01-15',
				'end_date'   => '2030-01-20',
			)
		);
		$this->put(
			'congregation_events',
			array(
				'id'              => 'ev-assembly',
				'type'            => 'assembly',
				'label'           => 'Circuit Assembly',
				'start_date'      => '2030-01-24',
				'end_date'        => '2030-01-27',
				'cancels_midweek' => 1,
				'cancels_weekend' => 1,
			)
		);

		$countEventQueries = static fn( array $statements ): int => count(
			array_filter(
				$statements,
				static fn( string $sql ): bool => str_contains( $sql, 'congregation_events' )
			)
		);

		Support_Digests::reset_operational_week_cache();
		$this->db->statements = array();
		$readiness            = Participants::departure_readiness( 'p-leo', self::TODAY );

		self::assertFalse( $readiness['canDepart'] );
		self::assertSame( 1, $countEventQueries( $this->db->statements ) );
		self::assertSame(
			array(
				'Support roster — ' . Support_Digests::format_date( '2030-01-13' ) . ' (Hall attendant)',
				'Midweek meeting part — ' . Support_Digests::format_date( '2030-01-15' ) . ' (Treasures Talk)',
				'Support roster — ' . Support_Digests::format_date( '2030-01-15' ) . ' (Platform)',
				'Support roster — ' . Support_Digests::format_date( '2030-01-20' ) . ' (Platform)',
				'Midweek meeting part — ' . Support_Digests::format_date( '2030-01-31' ) . ' (Bible Reading)',
			),
			array_column( $readiness['blockers'], 'label' )
		);

		Support_Digests::reset_operational_week_cache();
		$this->db->statements = array();
		try {
			Participants::update( 'p-leo', array( 'active' => false, 'leaveDate' => self::TODAY ) );
			self::fail( 'The departure was not refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( array( 409, 'participant_has_future_assignments' ), array( $error->status(), $error->error_code() ) );
			self::assertSame( $readiness['blockers'], $error->data()['blockers'] );
			self::assertSame( 1, $countEventQueries( $this->db->statements ) );
		}
	}

	public function test_departure_check_skips_event_queries_when_no_meeting_or_support_rows_exist_and_fails_closed_on_unresolvable_week(): void {
		$countEventQueries = static fn( array $statements ): int => count(
			array_filter(
				$statements,
				static fn( string $sql ): bool => str_contains( $sql, 'congregation_events' )
			)
		);

		Support_Digests::reset_operational_week_cache();
		$this->db->statements = array();
		$result               = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		self::assertSame( 0, $countEventQueries( $this->db->statements ) );

		$this->put( 'meeting_weeks', array( 'id' => 'mw-bad', 'week_date' => 'NOT A VALID WEEK', 'bible_reading' => 'Genesis 1', 'month' => 1, 'year' => 2030 ) );
		$this->put( 'support_assignments', array( 'id' => 'sa-bad', 'meeting_week_id' => 'mw-bad', 'role' => 'platform', 'participant_id' => 'p-leo', 'group_id' => self::GROUP ) );

		Support_Digests::reset_operational_week_cache();
		$this->db->statements = array();
		try {
			Participants::departure_readiness( 'p-leo', self::TODAY );
			self::fail( 'An unresolvable assigned week must fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'An assigned meeting week could not be resolved before recording departure.', $error->getMessage() );
			self::assertSame( 0, $countEventQueries( $this->db->statements ) );
		}
	}

	public function test_the_watchtower_conductor_is_a_reminder_and_does_not_refuse_the_departure(): void {
		$this->put( 'watchtower_conductors', array( 'id' => 'w1', 'kind' => 'regular', 'starts_on' => '2029-09-01', 'participant_id' => 'p-leo' ) );
		// The weeks of 31 December (over), 7 January (its Sunday is still to come) and 21 January.
		foreach ( array( '2029-12-31', '2030-01-07', '2030-01-21' ) as $monday ) {
			$this->put( 'watchtower_conductors', array( 'id' => 'w' . $monday, 'kind' => 'week', 'starts_on' => $monday, 'participant_id' => 'p-leo' ) );
		}
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		$item = $this->item( $result, 'watchtower_conductor' );
		self::assertSame( 'found', $item['state'] );
		self::assertSame(
			array( 'Regular conductor', 'Chosen for the week of ' . Support_Digests::format_date( '2030-01-07' ), 'Chosen for the week of ' . Support_Digests::format_date( '2030-01-21' ) ),
			$item['lines']
		);
		self::assertSame( 'settings', $item['routeKey'] );

		// Somebody else is the regular conductor by then; only the week is left.
		$this->put( 'watchtower_conductors', array( 'id' => 'w9', 'kind' => 'regular', 'starts_on' => '2030-01-08', 'participant_id' => 'p-ann' ) );
		$item = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'watchtower_conductor' );
		self::assertCount( 2, $item['lines'] );
		self::assertSame( 'talks', $item['routeKey'] );
	}

	public function test_field_service_meetings_he_conducts_or_takes_turns_at_are_reminders(): void {
		$meeting = array( 'location_label' => 'Hall', 'start_time' => '09:30' );
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a1', 'group_id' => self::GROUP, 'weekday' => 6, 'conductor_participant_id' => 'p-leo' ) );
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a2', 'group_id' => 0, 'weekday' => 3, 'repeat_kind' => 'monthly', 'month_week' => 1, 'conductor_participant_id' => 'p-ann' ) );
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a3', 'group_id' => 0, 'weekday' => 5, 'conductor_participant_id' => 'p-ann' ) );
		foreach ( array( 'p-ann', 'p-leo' ) as $position => $id ) {
			self::assertNotFalse( $this->db->insert( 'wp_clm_field_service_meeting_rotations', array( 'arrangement_id' => 'a2', 'position' => $position + 1, 'participant_id' => $id ) ) );
		}
		foreach ( array( 'o1' => self::TODAY, 'o2' => '2030-01-19', 'o3' => '2030-01-26' ) as $id => $date ) {
			$this->put( 'field_service_meeting_occurrences', $meeting + array( 'id' => $id, 'occurrence_date' => $date, 'group_id' => self::GROUP, 'conductor_participant_id' => 'p-leo', 'status' => 'o3' === $id ? 'cancelled' : 'scheduled' ) );
		}
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		self::assertSame(
			array(
				'First Wednesday of the month, 09:30 (whole congregation): takes turns to conduct',
				'Every Saturday, 09:30 (Group 3): conductor',
				Support_Digests::format_date( '2030-01-19' ) . ', 09:30 (Group 3): conductor',
			),
			$this->item( $result, 'field_service_meetings' )['lines']
		);
	}

	public function test_the_other_reminders_say_what_is_there_and_what_happens_by_itself(): void {
		$this->db->update( 'wp_clm_participants', array( 'is_territory_servant' => 1, 'is_cleaning_coordinator' => 1 ), array( 'id' => 'p-leo' ) );
		foreach ( array( self::TODAY, '2030-01-12', '2030-01-19' ) as $index => $date ) {
			$this->put( 'public_witnessing_reservations', array( 'id' => 'r' . $index, 'shift_id' => 'shift', 'shift_date' => $date, 'start_time' => '08:00', 'end_time' => '10:00', 'participant_id' => 'p-leo' ), false );
		}
		$this->put( 'territories', array( 'id' => 't14', 'number' => 14, 'locality' => 'Northside' ) );
		$this->put( 'territory_assignments', array( 'id' => 'ta1', 'territory_id' => 't14', 'service_year' => '2030', 'date_assigned' => '2029-11-04', 'assignee_type' => 'publisher', 'participant_id' => 'p-leo' ) );
		$this->put( 'emergency_families', array( 'id' => 'f1', 'name' => 'Leaver household' ) );
		foreach ( array( 'p-leo' => 1, 'p-ann' => 0 ) as $id => $main ) {
			$this->put( 'emergency_family_members', array( 'id' => 'm-' . $id, 'family_id' => 'f1', 'participant_id' => $id, 'is_primary_contact' => $main, 'can_report_for_family' => $main ), false );
		}
		$this->put( 'user_links', array( 'id' => 'l1', 'wp_user_id' => self::USER, 'participant_id' => 'p-leo' ) );

		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		$lines = array_column( $result['reminders']['items'], 'lines', 'key' );
		self::assertSame( array( 'Cleaning coordinator', 'Territory servant' ), $lines['responsibilities'] );
		self::assertSame( array( '2 shifts booked' ), $lines['public_witnessing'] );
		self::assertSame( array( 'Territory 14 (Northside), since ' . Support_Digests::format_date( '2029-11-04' ) ), $lines['territories'] );
		self::assertSame( array( 'May send the report of 1 other publisher' ), $lines['report_permissions'] );
		self::assertSame( array( 'Leaver household (main contact)' ), $lines['emergency'] );
		self::assertSame( array( 'Has a WordPress login' ), $lines['login'] );
		$territories = $this->item( $result, 'territories' );
		self::assertSame( array( 'The territory servant is told automatically.', 'Open Territories' ), array( $territories['note'], $territories['linkLabel'] ) );
		self::assertSame( array(), $this->logged );
	}

	public function test_open_shepherding_visits_are_listed_also_postponed_ones(): void {
		foreach ( array( 'c1' => 'p-ann', 'c2' => 'p-ann', 'c3' => 'p-leo' ) as $call => $household ) {
			$this->put( 'shepherding_calls', array( 'id' => $call, 'household_participant_id' => $household, 'status' => array( 'c1' => 'planned', 'c2' => 'completed', 'c3' => 'postponed' )[ $call ], 'visit_date' => 'c3' === $call ? null : '2030-01-20' ) );
			self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_households', array( 'id' => 'h' . $call, 'call_id' => $call, 'participant_id' => $household ) ) );
		}
		self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_visitors', array( 'id' => 'v1', 'call_id' => 'c1', 'participant_id' => 'p-leo' ) ) );
		self::assertSame(
			array( 'Visiting brother on 1 open visit', '1 open visit to this publisher' ),
			$this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'shepherding' )['lines']
		);
	}

	public function test_a_talk_at_another_congregation_is_a_reminder(): void {
		foreach ( array( 'a0' => '2030-01-06', 'a1' => '2030-02-03' ) as $id => $date ) {
			$this->put( 'public_talk_away', array( 'id' => $id, 'date' => $date, 'participant_id' => 'p-leo', 'destination' => 'Hillside' ) );
		}
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		self::assertSame( array( Support_Digests::format_date( '2030-02-03' ) . ': Hillside' ), $this->item( $result, 'talks_away' )['lines'] );
	}

	public function test_a_card_held_as_an_overseer_is_listed_and_not_said_to_be_told_automatically(): void {
		$this->put( 'user_links', array( 'id' => 'l1', 'wp_user_id' => 77, 'participant_id' => 'p-leo' ) );
		$this->put( 'territories', array( 'id' => 't15', 'number' => 15, 'locality' => '' ) );
		foreach ( array( 'ta2' => 77, 'ta3' => 78 ) as $id => $user ) {
			$this->put( 'territory_assignments', array( 'id' => $id, 'territory_id' => 't15', 'service_year' => '2030', 'date_assigned' => '2029-11-04', 'assignee_type' => 'overseer', 'overseer_user_id' => $user ) );
		}
		$item = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'territories' );
		self::assertSame( array( 'Territory 15, since ' . Support_Digests::format_date( '2029-11-04' ) ), $item['lines'] );
		self::assertSame( 'Mark these as returned, or give them to somebody else.', $item['note'] );
	}

	public function test_a_last_day_before_the_first_one_is_refused_as_when_saving(): void {
		$this->db->update( 'wp_clm_participants', array( 'join_date' => '2030-01-08' ), array( 'id' => 'p-leo' ) );
		self::assertTrue( Participants::departure_readiness( 'p-leo', '2030-01-08' )['canDepart'] );
		$this->expectExceptionMessage( 'A participant cannot leave before they join.' );
		Participants::departure_readiness( 'p-leo', '2030-01-05' );
	}

	public function test_open_maintenance_task_cards_are_listed(): void {
		$task = static fn ( string $id, string $status, string $main, string $title ): array => array( 'id' => $id, 'card_id' => 'c1', 'card_snapshot_json' => (string) json_encode( array( 'title' => $title ) ), 'main_assignee_id' => $main, 'helper_ids_json' => '["p-leo"]', 'status' => $status, 'checklist_state_json' => '{}' );
		$this->put( 'maintenance_assignments', $task( 'm1', 'in_progress', 'p-leo', 'Example gate check' ) );
		$this->put( 'maintenance_assignments', $task( 'm2', 'assigned', 'p-other', 'Garden tap check' ) );
		$this->put( 'maintenance_assignments', $task( 'm3', 'recorded', 'p-leo', 'Example frame dusting' ) );
		$lines = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'maintenance' )['lines'];
		sort( $lines );
		self::assertSame( array( 'Example gate check', 'Garden tap check (helper)' ), $lines );
	}

	public function test_a_reminder_that_cannot_be_read_says_so_and_the_others_are_still_there(): void {
		$this->db->query( 'DROP TABLE wp_clm_territory_assignments' );
		$this->db->query( 'DROP TABLE wp_clm_mobile_devices' );
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertTrue( $result['canDepart'] );
		foreach ( array( 'territories', 'devices' ) as $key ) {
			$item = $this->item( $result, $key );
			self::assertSame( array( 'unknown', array(), 'This could not be checked.' ), array( $item['state'], $item['lines'], $item['note'] ) );
		}
		self::assertSame( 'none', $this->item( $result, 'emergency' )['state'] );
		self::assertCount( 2, $this->logged );
		self::assertStringNotContainsString( 'p-leo', implode( ' ', $this->logged ) );
	}

	public function test_what_the_reader_may_not_see_is_named_and_not_read(): void {
		$this->signIn( Capabilities::secretary_defaults() );
		$this->db->statements = array();
		$result               = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertSame( array( 'territory cards', 'shepherding visits', 'WordPress logins' ), $result['reminders']['hidden'] );
		self::assertStringNotContainsString( 'shepherding_calls', implode( "\n", $this->db->statements ) );
		self::assertStringNotContainsString( 'territory_assignments', implode( "\n", $this->db->statements ) );
		self::assertTrue( $result['s21']['canExport'] );

		$this->signIn( array( Capabilities::ACCESS_CONSOLE, Capabilities::VIEW_GROUP_MEMBERS, Capabilities::MANAGE_GROUP_MEMBERS ) );
		$result = Participants::departure_readiness( 'p-leo', self::TODAY );
		self::assertSame( array( 'territory cards', 'shepherding visits', 'reporting for others', 'emergency records', 'WordPress logins' ), $result['reminders']['hidden'] );
		self::assertSame( array( 'canExport' => false, 'serviceYears' => array() ), $result['s21'] );
	}

	public function test_a_publisher_of_another_group_is_refused(): void {
		$this->put( 'groups', array( 'id' => 5, 'public_id' => 'g5', 'label' => 'Group 4', 'display_order' => 5 ) );
		$this->person( 'p-far', 'Fay', 'Far', array( 'group_id' => 5 ) );
		Access::refresh_user_group_cache( self::USER );
		$this->expectException( Domain_Error::class );
		Participants::departure_readiness( 'p-far', self::TODAY );
	}

	public function test_the_pdf_has_the_year_of_the_last_day_and_the_one_before(): void {
		self::assertSame( array( 2029, 2030 ), Participants::departure_readiness( 'p-leo', self::TODAY )['s21']['serviceYears'] );
		self::assertSame( array( 2028, 2029 ), Participants::departure_readiness( 'p-leo', '2029-08-31' )['s21']['serviceYears'] );
		self::assertSame( array( 2029, 2030 ), Participants::departure_readiness( 'p-leo', '2029-09-01' )['s21']['serviceYears'] );
		$pdf = Publisher_Record_Export::build_two_year( 'p-leo', 2030 );
		self::assertSame( array( 'application/pdf', 'clm-s21-service-year-2029-2030.pdf', 2 ), array( $pdf['mime'], $pdf['filename'], $pdf['count'] ) );
		self::assertStringStartsWith( '%PDF-', $pdf['bytes'] );
	}

	public function test_a_year_before_the_publisher_joined_has_no_empty_page(): void {
		$join = fn( string $date ) => $this->db->update( 'wp_clm_participants', array( 'join_date' => $date ), array( 'id' => 'p-leo' ) );
		$join( '2029-08-31' );
		self::assertSame( array( 2029, 2030 ), Publisher_Records::transfer_years( 'p-leo', 2030 ) );
		$join( '2029-09-01' );
		self::assertSame( array( 2030 ), Publisher_Records::transfer_years( 'p-leo', 2030 ) );
		$pdf = Publisher_Record_Export::build_two_year( 'p-leo', 2030 );
		self::assertSame( array( 'clm-s21-service-year-2030.pdf', 1 ), array( $pdf['filename'], $pdf['count'] ) );
		// Reports brought along from the former congregation are kept.
		$this->put( 'field_service_reports', array( 'id' => 'fr1', 'participant_id' => 'p-leo', 'month' => 9, 'year' => 2028 ) );
		self::assertSame( array( 2029, 2030 ), Publisher_Records::transfer_years( 'p-leo', 2030 ) );
	}

	public function test_the_two_year_pdf_needs_its_own_authorization_for_one_publisher(): void {
		$nonce = new ReflectionMethod( Exports::class, 'nonce_action' );
		$context = new ReflectionMethod( Exports::class, 'authorize_context' );
		$ask     = static fn( array $input ) => $context->invoke( null, $input + array( 'type' => 'publisher-record-pdf', 'serviceYear' => 2030, 'includePriorYear' => true ) );

		$two = $ask( array( 'participantId' => 'p-leo' ) );
		self::assertIsArray( $two );
		self::assertTrue( $two['include_prior_year'] );
		$one = $ask( array( 'participantId' => 'p-leo', 'includePriorYear' => false ) );
		self::assertIsArray( $one );
		self::assertNotSame( $nonce->invoke( null, $one ), $nonce->invoke( null, $two ) );

		self::assertSame( 'clm_invalid_export', $ask( array() )->get_error_code() );
		self::assertSame( 'clm_invalid_export', $ask( array( 'participantId' => 'p-leo', 'includePriorYear' => 'yes' ) )->get_error_code() );
		self::assertSame( 'clm_invalid_export_period', $ask( array( 'participantId' => 'p-leo', 'serviceYear' => 2000 ) )->get_error_code() );
		$this->signIn( array( Capabilities::ACCESS_CONSOLE, Capabilities::VIEW_GROUP_MEMBERS, Capabilities::MANAGE_GROUP_MEMBERS ) );
		self::assertInstanceOf( WP_Error::class, $ask( array( 'participantId' => 'p-leo' ) ) );
	}

	public function test_field_service_meetings_deduplicates_dual_role_sorts_and_caps_at_max_rows(): void {
		$meeting = array( 'location_label' => 'Hall' );
		// Dual-role: conductor AND in rotation -> deduplicated once as "takes turns to conduct".
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a-dual', 'group_id' => self::GROUP, 'weekday' => 2, 'start_time' => '10:00', 'conductor_participant_id' => 'p-leo' ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_field_service_meeting_rotations', array( 'arrangement_id' => 'a-dual', 'position' => 1, 'participant_id' => 'p-leo' ) ) );
		// Earlier time on same group & weekday, conductor only.
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a-early', 'group_id' => self::GROUP, 'weekday' => 2, 'start_time' => '08:30', 'conductor_participant_id' => 'p-leo' ) );
		// Whole congregation (group_id 0) comes first, rotation only.
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a-cong', 'group_id' => 0, 'weekday' => 5, 'start_time' => '09:00', 'conductor_participant_id' => 'p-ann' ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_field_service_meeting_rotations', array( 'arrangement_id' => 'a-cong', 'position' => 1, 'participant_id' => 'p-leo' ) ) );
		// Cart witnessing must be excluded in both branches.
		$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => 'a-cart', 'group_id' => 0, 'weekday' => 1, 'start_time' => '07:00', 'meeting_type' => 'cart_witnessing', 'conductor_participant_id' => 'p-leo' ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_field_service_meeting_rotations', array( 'arrangement_id' => 'a-cart', 'position' => 1, 'participant_id' => 'p-leo' ) ) );

		$item = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'field_service_meetings' );
		self::assertSame(
			array(
				'Every Friday, 09:00 (whole congregation): takes turns to conduct',
				'Every Tuesday, 08:30 (Group 3): conductor',
				'Every Tuesday, 10:00 (Group 3): takes turns to conduct',
			),
			$item['lines']
		);

		// Verify MAX_ROWS (100) cap across combined conductor + rotation branches.
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => sprintf( 'ac-%03d', $i ), 'group_id' => self::GROUP, 'weekday' => 3, 'start_time' => sprintf( '%02d:%02d', 10 + intdiv( $i, 60 ), $i % 60 ), 'conductor_participant_id' => 'p-leo' ) );
			$rot_id = sprintf( 'ar-%03d', $i );
			$this->put( 'field_service_meeting_arrangements', $meeting + array( 'id' => $rot_id, 'group_id' => self::GROUP, 'weekday' => 4, 'start_time' => sprintf( '%02d:%02d', 10 + intdiv( $i, 60 ), $i % 60 ), 'conductor_participant_id' => 'p-ann' ) );
			self::assertNotFalse( $this->db->insert( 'wp_clm_field_service_meeting_rotations', array( 'arrangement_id' => $rot_id, 'position' => 1, 'participant_id' => 'p-leo' ) ) );
		}
		$capped = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'field_service_meetings' );
		self::assertCount( 7, $capped['lines'] );
		self::assertSame( 'and 94 more', $capped['lines'][6] );
	}

	public function test_territories_merges_publisher_and_overseer_cards_in_order_and_caps_at_max_rows(): void {
		$this->put( 'user_links', array( 'id' => 'l1', 'wp_user_id' => 77, 'participant_id' => 'p-leo' ) );
		foreach ( array( 10 => 'East', 20 => 'West', 30 => 'South', 40 => 'Done' ) as $num => $loc ) {
			$this->put( 'territories', array( 'id' => 't-' . $num, 'number' => $num, 'locality' => $loc ) );
		}
		// Interleaved dates + same-date tie broken by assignment id (ta-b < ta-c).
		$this->put( 'territory_assignments', array( 'id' => 'ta-c', 'territory_id' => 't-30', 'service_year' => '2030', 'date_assigned' => '2029-11-10', 'assignee_type' => 'publisher', 'participant_id' => 'p-leo' ) );
		$this->put( 'territory_assignments', array( 'id' => 'ta-b', 'territory_id' => 't-20', 'service_year' => '2030', 'date_assigned' => '2029-11-10', 'assignee_type' => 'overseer', 'overseer_user_id' => 77 ) );
		$this->put( 'territory_assignments', array( 'id' => 'ta-a', 'territory_id' => 't-10', 'service_year' => '2030', 'date_assigned' => '2029-10-01', 'assignee_type' => 'publisher', 'participant_id' => 'p-leo' ) );
		// Completed card must be excluded.
		$this->put( 'territory_assignments', array( 'id' => 'ta-done', 'territory_id' => 't-40', 'service_year' => '2030', 'date_assigned' => '2029-09-01', 'date_completed' => '2029-12-01', 'assignee_type' => 'overseer', 'overseer_user_id' => 77 ) );

		$item = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'territories' );
		self::assertSame(
			array(
				'Territory 10 (East), since ' . Support_Digests::format_date( '2029-10-01' ),
				'Territory 20 (West), since ' . Support_Digests::format_date( '2029-11-10' ),
				'Territory 30 (South), since ' . Support_Digests::format_date( '2029-11-10' ),
			),
			$item['lines']
		);
		self::assertSame( 'Mark these as returned, or give them to somebody else.', $item['note'] );

		// Verify MAX_ROWS (100) cap across combined publisher + overseer branches.
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->put( 'territory_assignments', array( 'id' => sprintf( 'tp-%03d', $i ), 'territory_id' => 't-10', 'service_year' => '2030', 'date_assigned' => '2029-12-01', 'assignee_type' => 'publisher', 'participant_id' => 'p-leo' ) );
			$this->put( 'territory_assignments', array( 'id' => sprintf( 'to-%03d', $i ), 'territory_id' => 't-20', 'service_year' => '2030', 'date_assigned' => '2029-12-02', 'assignee_type' => 'overseer', 'overseer_user_id' => 77 ) );
		}
		$capped = $this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'territories' );
		self::assertCount( 7, $capped['lines'] );
		self::assertSame( 'and 94 more', $capped['lines'][6] );
	}

	public function test_shepherding_deduplicates_dual_role_with_visitor_precedence_and_caps_at_max_rows(): void {
		// Dual-role: visitor AND household member AND household_participant_id -> counted once as visiting.
		$this->put( 'shepherding_calls', array( 'id' => 'c-001', 'household_participant_id' => 'p-leo', 'status' => 'planned', 'visit_date' => '2030-01-20' ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_visitors', array( 'id' => 'v-001', 'call_id' => 'c-001', 'participant_id' => 'p-leo' ) ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_households', array( 'id' => 'h-001', 'call_id' => 'c-001', 'participant_id' => 'p-leo' ) ) );
		// Household join table only (household_participant_id is someone else).
		$this->put( 'shepherding_calls', array( 'id' => 'c-002', 'household_participant_id' => 'p-ann', 'status' => 'postponed', 'visit_date' => null ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_households', array( 'id' => 'h-002', 'call_id' => 'c-002', 'participant_id' => 'p-leo' ) ) );
		// Direct household_participant_id column only (no row in shepherding_call_households).
		$this->put( 'shepherding_calls', array( 'id' => 'c-003', 'household_participant_id' => 'p-leo', 'status' => 'planned', 'visit_date' => '2030-01-25' ) );
		// Past visit_date (<= leaveDate) must be excluded.
		$this->put( 'shepherding_calls', array( 'id' => 'c-004', 'household_participant_id' => 'p-leo', 'status' => 'planned', 'visit_date' => self::TODAY ) );

		self::assertSame(
			array( 'Visiting brother on 1 open visit', '2 open visits to this publisher' ),
			$this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'shepherding' )['lines']
		);

		// Verify sort by c.id and MAX_ROWS (100) cap across branches: 59 more visitor calls (c-010..c-068) + 60 household calls (c-100..c-159).
		// Ordered by c.id: c-001 (V), c-002 (H), c-003 (H), c-010..c-068 (59 V), then first 38 of c-100..c-159 (38 H) -> 60 visiting, 40 visited.
		for ( $i = 10; $i <= 68; $i++ ) {
			$call = sprintf( 'c-%03d', $i );
			$this->put( 'shepherding_calls', array( 'id' => $call, 'household_participant_id' => 'p-ann', 'status' => 'planned', 'visit_date' => '2030-02-01' ) );
			self::assertNotFalse( $this->db->insert( 'wp_clm_shepherding_call_visitors', array( 'id' => 'v-' . $i, 'call_id' => $call, 'participant_id' => 'p-leo' ) ) );
		}
		for ( $i = 100; $i <= 159; $i++ ) {
			$call = sprintf( 'c-%03d', $i );
			$this->put( 'shepherding_calls', array( 'id' => $call, 'household_participant_id' => 'p-leo', 'status' => 'planned', 'visit_date' => '2030-02-01' ) );
		}
		self::assertSame(
			array( 'Visiting brother on 60 open visits', '40 open visits to this publisher' ),
			$this->item( Participants::departure_readiness( 'p-leo', self::TODAY ), 'shepherding' )['lines']
		);
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function item( array $result, string $key ): array {
		return array_column( $result['reminders']['items'], null, 'key' )[ $key ];
	}

	/** @param list<string> $capabilities */
	private function signIn( array $capabilities ): void {
		$caps                                        = array_merge( array_fill_keys( Capabilities::all(), false ), array_fill_keys( $capabilities, true ) );
		$GLOBALS['clm_test_users'][ self::USER ]     = new WP_User( self::USER, array( Capabilities::ROLE_COORDINATOR ), $caps );
		$GLOBALS['clm_test_current_user_id']         = self::USER;
		$GLOBALS['clm_test_ssl']                     = true;
		$GLOBALS['clm_test_session_token']           = 'departure-session';
		$GLOBALS['clm_test_sessions']                = array( self::USER => array( 'departure-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		$this->db->delete( 'wp_clm_overseer_groups', array( 'user_id' => self::USER ) );
		$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => self::USER, 'group_id' => self::GROUP, 'created_at' => '2030-01-01 00:00:00' ) );
		Access::refresh_user_group_cache( self::USER );
	}

	/** @param array<string,mixed> $columns */
	private function person( string $id, string $first, string $last, array $columns = array() ): void {
		$this->put( 'participants', $columns + array( 'id' => $id, 'group_id' => self::GROUP, 'first_name' => $first, 'last_name' => $last, 'gender' => 'M' ) );
	}

	/** @param array<string,mixed> $row */
	private function put( string $table, array $row, bool $updated = true ): void {
		$row += array( 'created_at' => '2030-01-01 00:00:00' ) + ( $updated ? array( 'updated_at' => '2030-01-01 00:00:00' ) : array() );
		self::assertNotFalse( $this->db->insert( 'wp_clm_' . $table, $row ), $this->db->last_error );
	}

	private function forget(): void {
		Support_Digests::reset_operational_week_cache();
		Congregation_Profile::reset();
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array( self::USER => true ) ) );
	}
}
