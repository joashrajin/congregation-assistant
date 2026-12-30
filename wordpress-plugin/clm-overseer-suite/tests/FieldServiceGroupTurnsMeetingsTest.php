<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Field_Service_Meeting_Schedule_Export;
use CLM\OverseerSuite\Jobs;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * Groups that take turns on a Cart Witnessing meeting, on the plugin's own
 * tables and SQL (SqliteWpdb). The state and the answers are the "groupTurns"
 * section of contracts/fixtures/mobile-field-service-meetings-v1.json; the
 * counting alone is tested in FieldServiceGroupTurnsTest.
 *
 * The site's clock stands at Monday 11 January 2027, 09:00.
 */
final class FieldServiceGroupTurnsMeetingsTest extends TestCase {
	private const SECRETARY      = 731;
	private const GROUP_OVERSEER = 732;
	private const ADMINISTRATOR  = 733;
	private const MEETING        = 'fsm-arr-turns-1';
	private const STAMP          = '2027-01-01 00:00:00';
	private const GLOBALS        = array( 'wpdb', 'clm_test_now', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_uuid_counter', 'clm_test_congregation_profile', 'clm_test_options', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_invalid_session_tokens', 'clm_test_session_destructions' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();
	/** @var array<string,mixed> The whole contract. */
	private array $contract;
	/** @var array<string,mixed> Its "groupTurns" section. */
	private array $fixture;

	protected function setUp(): void {
		foreach ( self::GLOBALS as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->contract                           = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$this->fixture                            = $this->contract['groupTurns'];
		$this->db                                 = new SqliteWpdb();
		$GLOBALS['wpdb']                          = $this->db;
		$GLOBALS['clm_test_uuid_counter']         = 1;
		$GLOBALS['clm_test_now']                  = $this->contract['bundle']['today'] . ' 09:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array( 'cancellingEventTypes' => array( 'assembly', 'convention' ) );
		$GLOBALS['clm_test_users']                = array(
			self::SECRETARY      => $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY ),
			self::GROUP_OVERSEER => $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER ),
		);
		foreach ( array( 1, 2, 3, 4 ) as $id ) {
			$this->group( $id );
		}
		$this->looksAfter( self::GROUP_OVERSEER, 1 );
		$this->signIn( self::SECRETARY );
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	// ----- What is sent. -----

	public function test_the_limits_and_every_sentence_are_the_contracts(): void {
		$limits  = $this->contract['limits'];
		$wording = $this->contract['wording']['groupTurns'];
		self::assertSame( array( $limits['minGroupTurns'], $limits['maxGroupTurns'] ), array( Field_Service_Meetings::MIN_GROUP_TURNS, Field_Service_Meetings::MAX_GROUP_TURNS ) );
		self::assertSame( $this->fixture['dateCounts'], Field_Service_Meetings::GROUP_TURN_DATES );
		self::assertSame( array( $this->fixture['groupName'], $wording['takeTurns'] ), array( Field_Service_Meetings::GROUP_TURNS_NAME, Field_Service_Meetings::GROUP_TURNS_NAME ) );
		self::assertSame( $wording['listProblem'], Field_Service_Meetings::GROUP_TURNS_PROBLEM );
		self::assertSame( $wording['readOnly'], Field_Service_Meetings::GROUP_TURNS_READ_ONLY );
		self::assertSame( $this->fixture['requests']['dateIsOver']['message'], Field_Service_Meetings::GROUP_TURN_OVER );
		self::assertSame( $this->fixture['schedulePdf']['notHeld'], Field_Service_Meetings::NOT_HELD );
		self::assertSame( str_replace( '{events}', '%s', $this->fixture['schedulePdf']['notHeldEvent'] ), Field_Service_Meetings::NOT_HELD_EVENT );
	}

	public function test_a_manager_gets_the_contracts_meeting_and_dates(): void {
		$this->seed();
		$bundle = $this->bundle();
		self::assertTrue( $bundle['groupTurnsSupported'] );
		self::assertSame( $this->fixture['now'], $bundle['now'] );
		self::assertSame( array( 'now', 'groupTurnsSupported' ), array_slice( array_keys( $bundle ), -2 ) );
		self::assertTrue( $bundle['canManageAllGroups'] );
		self::assertSame( array( $this->fixture['arrangement'] ), $bundle['arrangements'] );
		self::assertSame( $this->datesOf( $this->fixture['meetingsInBundle'] ), $bundle['meetings'] );
	}

	public function test_a_group_overseer_gets_every_date_and_name_and_can_change_nothing(): void {
		$this->seed();
		$this->signIn( self::GROUP_OVERSEER );
		$bundle   = $this->bundle();
		$overseer = $this->fixture['groupOverseer'];
		self::assertSame( array( $overseer['canManageAllGroups'], $overseer['groups'] ), array( $bundle['canManageAllGroups'], $bundle['groups'] ) );
		self::assertSame( array( $this->fixture['arrangement'] ), $bundle['arrangements'] );
		self::assertSame( $this->datesOf( $this->fixture['meetingsInBundle'] ), $bundle['meetings'] );

		// His own group was chosen for the 23rd: the date is still not his to change.
		$this->db->update( 'wp_clm_field_service_meeting_occurrences', array( 'group_id' => 1 ), array( 'id' => 'fsm-turns-date-1' ) );
		$requests = $this->fixture['requests'];
		$before   = $this->state();
		foreach ( array( 'create', 'changeTimeOnly', 'reorder', 'turnOff' ) as $name ) {
			$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( $requests[ $name ]['request'] ), Field_Service_Meetings::GROUP_TURNS_READ_ONLY );
		}
		foreach ( array( 'skipMovesOn', 'skipStoredDate', 'hold', 'undoSkipKeeping', 'chooseGroup', 'whoeversTurn' ) as $name ) {
			$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_date( $requests[ $name ]['request'] ), Field_Service_Meetings::GROUP_TURNS_READ_ONLY );
		}
		foreach (
			array(
				static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 1, 'startTime' => '10:00' ) ),
				static fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-1', array( 'rowVersion' => 1 ) ),
				static fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-2', array( 'rowVersion' => 2 ) ),
				static fn() => Field_Service_Meetings::retire_arrangement( self::MEETING, array( 'rowVersion' => 4 ) ),
			) as $request
		) {
			$this->assertRefused( 403, 'group_forbidden', $request, Field_Service_Meetings::GROUP_TURNS_READ_ONLY );
		}
		// Nor can he make his own group's meeting everyone's.
		$own = $this->cart( 'own', array( 'group_id' => 1 ) );
		$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $own, 'rowVersion' => 1, 'groupTurns' => array( 1, 2 ) ) ) );
		$this->db->delete( 'wp_clm_field_service_meeting_arrangements', array( 'id' => $own ) );
		self::assertSame( $before, $this->state(), 'Nothing was saved.' );
	}

	public function test_a_client_that_does_not_ask_gets_nothing_of_it(): void {
		$this->seed();
		$own = $this->cart( 'own', array( 'group_id' => 4, 'weekday' => 3 ) );
		foreach ( array( null, '0' ) as $asked ) {
			foreach ( array( array( null, null ), array( '1', null ), array( '1', '1' ) ) as [ $whole, $monthly ] ) {
				$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', $whole, $monthly, $asked );
				self::assertArrayNotHasKey( 'groupTurnsSupported', $bundle );
				self::assertArrayNotHasKey( 'now', $bundle );
				self::assertSame( array( $own ), array_column( $bundle['arrangements'], 'id' ) );
				self::assertSame( array( $own ), array_values( array_unique( array_column( $bundle['meetings'], 'arrangementId' ) ) ), '23 January is not Group 4’s own meeting.' );
				self::assertStringNotContainsString( 'turns-', (string) wp_json_encode( $bundle ) );
				self::assertSame( array( null ), array_unique( array_column( $bundle['meetings'], 'groupTurn' ) ) );
				self::assertSame( array( null ), array_column( $bundle['arrangements'], 'groupTurns' ) );
			}
		}
		// Nor does the overseer of the group that was chosen: to an older app that date would be a meeting of its own.
		$this->looksAfter( self::GROUP_OVERSEER, 4 );
		$this->signIn( self::GROUP_OVERSEER );
		foreach ( array( null, '1' ) as $whole ) {
			self::assertSame( array( $own ), array_values( array_unique( array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', $whole, $whole )['meetings'], 'arrangementId' ) ) ) );
		}
		$this->signIn( self::SECRETARY );
		// Asked without the whole congregation's meetings it is left out too, with its chosen date.
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', null, '1', '1' );
		self::assertTrue( $bundle['groupTurnsSupported'] );
		self::assertSame( array( $own ), array_column( $bundle['arrangements'], 'id' ) );
		self::assertStringNotContainsString( 'turns-', (string) wp_json_encode( $bundle ) );
		// A monthly one needs both flags.
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'repeat_kind' => 'monthly', 'month_week' => 4 ), array( 'id' => self::MEETING ) );
		self::assertSame( array( $own ), array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1', null, '1' )['arrangements'], 'id' ) );
		self::assertCount( 2, Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1', '1', '1' )['arrangements'] );
	}

	public function test_the_dates_are_the_same_whatever_range_is_asked(): void {
		$this->seed();
		$turns = $this->fixture['arrangement']['groupTurns'];
		// A week, one day without a meeting, a range that begins late and one that is over.
		foreach ( array( array( '2027-01-11', '2027-01-17' ), array( '2027-01-12', '2027-01-12' ), array( '2027-03-01', '2027-03-07' ), array( '2026-12-01', '2026-12-31' ) ) as [ $from, $to ] ) {
			$bundle = $this->bundle( $from, $to );
			self::assertSame( $turns, $bundle['arrangements'][0]['groupTurns'], $from );
			self::assertSame(
				array_values( array_filter( $turns['dates'], static fn( array $date ): bool => $date['date'] >= $from && $date['date'] <= $to ) ),
				$bundle['meetings'],
				$from
			);
		}
		// Beyond the next dates the count goes on: 17 April is one more turn, Group 1's.
		self::assertSame( array( '2027-04-10' => 4, '2027-04-17' => 1, '2027-04-24' => 2 ), array_column( $this->bundle( '2027-04-10', '2027-04-24' )['meetings'], 'groupId', 'date' ) );
	}

	public function test_a_monthly_meeting_has_its_next_six_dates(): void {
		$this->seed();
		$this->db->query( "DELETE FROM wp_clm_field_service_meeting_occurrences" );
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'repeat_kind' => 'monthly', 'month_week' => 1, 'group_turns_start_date' => '2027-01-02' ), array( 'id' => self::MEETING ) );
		$turns = $this->bundle()['arrangements'][0]['groupTurns'];
		self::assertSame( '2027-02-06', $turns['startDate'], '2 January is over: Group 2 went.' );
		self::assertSame( array( 3, 4, 1, 2 ), array_column( $turns['groups'], 'id' ) );
		self::assertSame(
			array( '2027-02-06|3|special_week', '2027-03-06|3|none', '2027-04-03|4|none', '2027-05-01|1|none', '2027-06-05|2|none', '2027-07-03|3|none' ),
			array_map( static fn( array $date ): string => $date['date'] . '|' . $date['groupId'] . '|' . $date['groupTurn']['skipped'], $turns['dates'] )
		);
	}

	public function test_a_weekday_meeting_looks_at_the_midweek_meeting(): void {
		$this->seed();
		$this->db->query( "DELETE FROM wp_clm_field_service_meeting_occurrences" );
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'weekday' => 3, 'group_turns_start_date' => '2027-01-13' ), array( 'id' => self::MEETING ) );
		// The assembly now cancels only the weekend meeting, and a talk week only the midweek one.
		$this->db->update( 'wp_clm_congregation_events', array( 'cancels_midweek' => 0, 'cancels_weekend' => 1 ), array( 'id' => 'event-assembly' ) );
		$this->event( 'event-other', 'other', 'Hall cleaning', '2027-01-24', '2027-01-24', array( 'cancels_midweek' => 1, 'cancels_weekend' => 0 ) );
		$dates = array_column( $this->bundle()['arrangements'][0]['groupTurns']['dates'], null, 'date' );
		self::assertSame( array( 'special_week', true, array( 'Hall cleaning' ) ), $this->week( $dates['2027-01-20'] ) );
		self::assertSame( array( 'none', false, array( 'Assembly with Branch Representative' ) ), $this->week( $dates['2027-02-03'] ) );
		// The other way round on Saturdays.
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'weekday' => 6, 'group_turns_start_date' => '2027-01-16' ), array( 'id' => self::MEETING ) );
		$dates = array_column( $this->bundle()['arrangements'][0]['groupTurns']['dates'], null, 'date' );
		self::assertSame( array( 'none', false, array( 'Hall cleaning' ) ), $this->week( $dates['2027-01-23'] ) );
		self::assertSame( array( 'special_week', true, array( 'Assembly with Branch Representative' ) ), $this->week( $dates['2027-02-06'] ) );
	}

	// ----- Every request of the contract. -----

	public function test_the_contracts_requests_for_the_meeting(): void {
		$requests = $this->fixture['requests'];
		$created  = Field_Service_Meetings::save_arrangement( $requests['create']['request'] );
		self::assertSame( array( 0, 'Groups take turns', 1, '2027-01-16', array( 2, 3, 4, 1 ) ), array( $created['groupId'], $created['groupName'], $created['rowVersion'], $created['groupTurns']['startDate'], array_column( $created['groupTurns']['groups'], 'id' ) ) );
		self::assertSame( array_keys( $this->fixture['arrangement'] ), array_keys( $created ) );
		self::assertSame( array_keys( $this->fixture['arrangement']['groupTurns']['dates'][0] ), array_keys( $created['groupTurns']['dates'][0] ) );
		self::assertCount( 13, $created['groupTurns']['dates'] );
		$other = Field_Service_Meetings::save_arrangement( $requests['createWithoutStart']['request'] );
		self::assertSame( $requests['createWithoutStart']['responseStartDate'], $other['groupTurns']['startDate'] );
		self::assertSame( array( '0', '1' ), array_values( (array) $this->db->get_row( "SELECT group_id, row_version FROM wp_clm_field_service_meeting_arrangements WHERE id = '{$other['id']}'" ) ) );

		$this->seed();
		$before = $this->state();
		foreach ( array( 'reorderWithoutStart', 'turnOffWithoutGroup', 'withRealGroup', 'tooFew', 'twice', 'otherType', 'wrongDay' ) as $name ) {
			$this->assertRefused( $requests[ $name ]['status'], $requests[ $name ]['code'], static fn() => Field_Service_Meetings::save_arrangement( $requests[ $name ]['request'] ), null, $name );
		}
		$this->group( 5, 0 );
		$this->assertRefused( $requests['inactiveGroup']['status'], $requests['inactiveGroup']['code'], static fn() => Field_Service_Meetings::save_arrangement( array( 'groupTurns' => array( 2, 5 ) ) + $requests['create']['request'] ) );
		foreach ( array( array( 2 ), array( 2, 3, 2 ), range( 1, 13 ) ) as $list ) {
			$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupTurns' => $list ) + $requests['create']['request'] ), Field_Service_Meetings::GROUP_TURNS_PROBLEM );
		}
		foreach ( array( 'all', array( 'a' => 1, 'b' => 2 ), array( 0, 1 ), array( 1, 'two' ) ) as $list ) {
			$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupTurns' => $list ) + $requests['create']['request'] ) );
		}
		$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurnsStartDate' => '2027-01-23' ) ), Field_Service_Meetings::GROUP_TURNS_PROBLEM );
		self::assertSame( $before, $this->state() );

		// The list is not sent, so it stays as it is, and so does every turn.
		$timed = Field_Service_Meetings::save_arrangement( $requests['changeTimeOnly']['request'] );
		self::assertSame( array( '08:30', 5, 0 ), array( $timed['startTime'], $timed['rowVersion'], $timed['groupId'] ) );
		self::assertSame( $this->turnsOf( $this->fixture['arrangement'] ), $this->turnsOf( $timed ) );
		self::assertSame( array( '08:30' ), array_values( array_unique( array_column( $timed['groupTurns']['dates'], 'startTime' ) ) ), 'The chosen date and the cancelled one follow.' );

		$reorder = Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 5 ) + $requests['reorder']['request'] );
		self::assertSame( array( 3, 2, 4, 1 ), array_column( $reorder['groupTurns']['groups'], 'id' ) );
		self::assertSame( array( '2027-01-16' => 3, '2027-01-23' => 4, '2027-01-30' => 4, '2027-02-06' => 1, '2027-02-13' => 1 ), array_slice( array_column( $reorder['groupTurns']['dates'], 'groupId', 'date' ), 0, 5 ) );
		self::assertSame( array( '3', '2', '4', '1' ), $this->storedList() );

		$off = Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 6 ) + $requests['turnOff']['request'] );
		self::assertSame( array( 2, 'Group 2', null, 7 ), array( $off['groupId'], $off['groupName'], $off['groupTurns'], $off['rowVersion'] ) );
	}

	public function test_the_contracts_requests_for_a_date(): void {
		$requests = $this->fixture['requests'];
		$this->seed();
		$moved = Field_Service_Meetings::save_date( $requests['skipMovesOn']['request'] );
		self::assertSame( array( 'cancelled', true, false, 4, 1 ), array( $moved['status'], $moved['changed'], $moved['detailsChanged'], $moved['groupId'], $moved['rowVersion'] ) );
		self::assertSame( array( 'turnGroupId' => 4, 'turnGroupName' => 'Group 4', 'chosen' => false, 'skipped' => 'cancelled', 'movesOn' => true, 'specialWeek' => false, 'events' => array() ), $moved['groupTurn'] );
		self::assertSame( array( '2027-01-30' => 4, '2027-02-06' => 4, '2027-02-13' => 4, '2027-02-20' => 1, '2027-02-27' => 1 ), array_slice( $this->goes(), 2, 5 ), 'Every later turn comes one week later.' );
		self::assertSame( $moved, $this->bundle()['meetings'][2] );

		$this->seed();
		$missed = Field_Service_Meetings::save_date( $requests['skipMissesTurn']['request'] );
		self::assertSame( array( 'cancelled', false, 'cancelled' ), array( $missed['status'], $missed['groupTurn']['movesOn'], $missed['groupTurn']['skipped'] ) );
		self::assertSame( array( '2027-01-30' => 4, '2027-02-06' => 1, '2027-02-13' => 1, '2027-02-20' => 2 ), array_slice( $this->goes(), 2, 4 ), 'The later turns stay as they are.' );

		$this->seed();
		self::assertSame( $requests['skipDefault']['responseMovesOn'], Field_Service_Meetings::save_date( $requests['skipDefault']['request'] )['groupTurn']['movesOn'] );

		// A date with a chosen group, skipped: it is Group 3's turn next time, and publishers of Group 4 see it cancelled.
		$this->seed();
		$chosen = Field_Service_Meetings::save_date( $requests['skipStoredDate']['request'] );
		self::assertSame( array( 'cancelled', 4, true, 2 ), array( $chosen['status'], $chosen['groupId'], $chosen['detailsChanged'], $chosen['rowVersion'] ) );
		self::assertSame( array( 3, true, 'cancelled', true ), array( $chosen['groupTurn']['turnGroupId'], $chosen['groupTurn']['chosen'], $chosen['groupTurn']['skipped'], $chosen['groupTurn']['movesOn'] ) );
		self::assertSame( 3, $this->goes()['2027-01-30'] );

		$this->seed();
		$held = Field_Service_Meetings::save_date( $requests['hold']['request'] );
		self::assertSame( array( 'scheduled', true, false, 1, 'none', false, true ), array( $held['status'], $held['changed'], $held['detailsChanged'], $held['groupId'], $held['groupTurn']['skipped'], $held['groupTurn']['movesOn'], $held['groupTurn']['specialWeek'] ) );
		self::assertSame( array( '2027-02-06' => 1, '2027-02-13' => 2, '2027-02-20' => 3 ), array_slice( $this->goes(), 3, 3 ), 'Every later turn comes one week earlier.' );

		$this->seed();
		$kept = Field_Service_Meetings::save_date( $requests['undoSkipKeeping']['request'] );
		self::assertSame( array( 'scheduled', 3, 2, 'none' ), array( $kept['status'], $kept['rowVersion'], $kept['groupId'], $kept['groupTurn']['skipped'] ) );
		self::assertSame( '0', $this->date( 'fsm-turns-date-2' )['turn_moves_on'] );
		self::assertSame( 3, $this->goes()['2027-02-27'] );

		$this->seed();
		self::assertStringContainsString( 'fsm-turns-date-2/delete', $requests['undoSkip']['path'] );
		Field_Service_Meetings::remove_date( 'fsm-turns-date-2', $requests['undoSkip']['request'] );
		self::assertSame( 3, $this->goes()['2027-02-27'] );

		$this->seed();
		$given = Field_Service_Meetings::save_date( $requests['chooseGroup']['request'] );
		self::assertSame( array( 1, 'Group 1', true, 4, 'Group 4', true ), array( $given['groupId'], $given['groupName'], $given['detailsChanged'], $given['groupTurn']['turnGroupId'], $given['groupTurn']['turnGroupName'], $given['groupTurn']['chosen'] ) );
		self::assertSame( array( '2027-01-30' => 1, '2027-02-06' => 1, '2027-02-13' => 1 ), array_slice( $this->goes(), 2, 3 ), 'Nobody else’s turn moves.' );

		// Given back, nothing of its own is left, so it is a date like any other again: an assembly entered later skips it.
		$this->seed();
		$whoever = $requests['whoeversTurn'];
		$back    = Field_Service_Meetings::save_date( $whoever['request'] );
		self::assertSame( array( $whoever['responseDetailsChanged'], $whoever['responseChanged'], 3, false, null, null ), array( $back['detailsChanged'], $back['changed'], $back['groupId'], $back['groupTurn']['chosen'], $back['overrideId'], $back['rowVersion'] ) );
		self::assertSame( $back, $this->bundle()['meetings'][1] );
		self::assertNull( $this->db->get_var( "SELECT id FROM wp_clm_field_service_meeting_occurrences WHERE id = 'fsm-turns-date-1'" ) );
		self::assertSame( array( 'field_service_meeting.date_update', 'fsm-turns-date-1' ), array_slice( $this->audit(), 0, 2 ) );
		$this->event( 'event-late', 'assembly', 'Circuit assembly', '2027-01-24', '2027-01-24' );
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3, '2027-01-30' => 3 ), array_slice( $this->goes(), 0, 3 ) );
		// In a special week the stored date is what holds the meeting, so there it stays.
		$this->seed();
		$this->event( 'event-late', 'assembly', 'Circuit assembly', '2027-01-24', '2027-01-24' );
		$held = Field_Service_Meetings::save_date( $whoever['request'] );
		self::assertSame( array( false, true, 'none', 2 ), array( $held['detailsChanged'], $held['changed'], $held['groupTurn']['skipped'], $held['rowVersion'] ) );

		$this->seed();
		$before = $this->state( array( 'audit' ) );
		$over   = $requests['dateIsOver'];
		$this->assertRefused( $over['status'], $over['code'], static fn() => Field_Service_Meetings::save_date( $over['request'] ), $over['message'] );
		$other = $requests['turnMovesOnElsewhere'];
		$cart  = $this->cart( 'own', array( 'group_id' => 1 ) );
		$one   = Field_Service_Meetings::save_date( array( 'date' => '2027-01-20', 'groupId' => 1, 'startTime' => '09:00', 'locationLabel' => 'Hall' ) );
		foreach (
			array(
				'an ordinary meeting'      => array( 'arrangementId' => $cart, 'date' => '2027-01-16', 'status' => 'cancelled', 'turnMovesOn' => true ),
				'a one-off'                => array( 'overrideId' => $one['overrideId'], 'rowVersion' => 1, 'status' => 'cancelled', 'turnMovesOn' => true ),
				'no status'                => array( 'arrangementId' => self::MEETING, 'date' => '2027-01-30', 'turnMovesOn' => true ),
				'held'                     => array( 'arrangementId' => self::MEETING, 'date' => '2027-01-30', 'status' => 'scheduled', 'turnMovesOn' => false ),
				'cancelled, but no status' => array( 'overrideId' => 'fsm-turns-date-2', 'rowVersion' => 2, 'turnMovesOn' => false ),
				'not a yes or no'          => array( 'arrangementId' => self::MEETING, 'date' => '2027-01-30', 'status' => 'cancelled', 'turnMovesOn' => 'later' ),
			) as $case => $request
		) {
			$this->assertRefused( $other['status'], $other['code'], static fn() => Field_Service_Meetings::save_date( $request ), null, $case );
		}
		$this->db->delete( 'wp_clm_field_service_meeting_arrangements', array( 'id' => $cart ) );
		$this->db->delete( 'wp_clm_field_service_meeting_occurrences', array( 'id' => $one['overrideId'] ) );
		self::assertSame( $before, $this->state( array( 'audit' ) ) );
	}

	// ----- Saving a date. -----

	public function test_whether_a_skip_moves_the_turns_on_is_kept_until_it_is_said_again(): void {
		$this->seed();
		$save  = static fn( int $version, array $input ): array => Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-2', 'rowVersion' => $version ) + $input );
		$moves = fn(): string => $this->date( 'fsm-turns-date-2' )['turn_moves_on'];
		self::assertTrue( $save( 2, array( 'startTime' => '10:00' ) )['groupTurn']['movesOn'] );
		self::assertFalse( $save( 3, array( 'status' => 'cancelled', 'turnMovesOn' => false ) )['groupTurn']['movesOn'] );
		self::assertFalse( $save( 4, array( 'startTime' => '09:00' ) )['groupTurn']['movesOn'], 'It stays cancelled, so nothing is decided anew.' );
		self::assertFalse( $save( 5, array( 'status' => 'cancelled', 'turnMovesOn' => null ) )['groupTurn']['movesOn'] );
		self::assertSame( '0', $moves() );
		self::assertSame( 'none', $save( 6, array( 'status' => 'scheduled' ) )['groupTurn']['skipped'] );
		self::assertTrue( $save( 7, array( 'status' => 'cancelled' ) )['groupTurn']['movesOn'], 'Cancelled anew, it moves on unless it is said.' );
		self::assertSame( '1', $moves() );
	}

	public function test_whether_a_date_is_changed_is_worked_out_afresh(): void {
		$this->seed();
		$save = static fn( int $version, array $input ): array => Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => $version ) + $input );
		self::assertTrue( $save( 1, array( 'groupId' => 0, 'locationNotes' => 'Meet at the clock' ) )['detailsChanged'] );
		self::assertTrue( $save( 2, array( 'startTime' => '09:30' ) )['detailsChanged'] );
		self::assertTrue( $save( 3, array( 'status' => 'cancelled', 'locationNotes' => '' ) )['detailsChanged'], 'Cancelled, it still has a time of its own.' );
		self::assertFalse( $save( 4, array( 'startTime' => '09:00' ) )['detailsChanged'] );
		// The group whose turn it is, chosen on purpose, is a change: the date keeps it when the turns move.
		$fixed = $save( 5, array( 'status' => 'scheduled', 'groupId' => 3 ) );
		self::assertSame( array( true, 3, 3, true ), array( $fixed['detailsChanged'], $fixed['groupId'], $fixed['groupTurn']['turnGroupId'], $fixed['groupTurn']['chosen'] ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3, '2027-01-30' => 3 ), array_slice( $this->goes(), 0, 3 ) );
		// A stored date whose details cannot be read keeps what was said of it.
		$this->db->update( 'wp_clm_field_service_meeting_occurrences', array( 'details_encrypted' => 'broken', 'group_id' => 0 ), array( 'id' => 'fsm-turns-date-1' ) );
		self::assertTrue( $save( 6, array( 'status' => 'cancelled' ) )['detailsChanged'] );
	}

	public function test_a_date_that_is_over_or_before_the_first_turn_cannot_be_changed(): void {
		$this->seed();
		// The first turn is three weeks ahead: the 16th and the 23rd are not dates of the turns.
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => '2027-01-30' ), array( 'id' => self::MEETING ) );
		$ahead  = $this->fixture['requests']['dateBeforeFirstTurn'];
		$before = $this->state();
		foreach (
			array(
				static fn() => Field_Service_Meetings::save_date( $ahead['request'] ),
				static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 1, 'status' => 'cancelled' ) ),
				static fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-1', array( 'rowVersion' => 1 ) ),
			) as $request
		) {
			$this->assertRefused( $ahead['status'], $ahead['code'], $request, $ahead['message'] );
		}
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-09', 'status' => 'cancelled' ) ), Field_Service_Meetings::GROUP_TURN_OVER );
		self::assertSame( $before, $this->state() );
		// A stored date that is over, while the stored first turn is still before it.
		$this->seed();
		$this->longAgo();
		$before = $this->state();
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => 'long-ago', 'rowVersion' => 1, 'status' => 'scheduled' ) ), Field_Service_Meetings::GROUP_TURN_OVER );
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::remove_date( 'long-ago', array( 'rowVersion' => 1 ) ), Field_Service_Meetings::GROUP_TURN_OVER );
		self::assertSame( $before, $this->state() );
		// Today's own meeting can still be cancelled after it began, as every meeting's can.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 15:00:00';
		$today = Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertSame( array( true, 'cancelled' ), array( $today['started'], $today['status'] ) );
		// The day after it is over, and the save of another date has moved the first turn on.
		$GLOBALS['clm_test_now'] = '2027-01-17 08:00:00';
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-16', 'status' => 'scheduled' ) ), Field_Service_Meetings::GROUP_TURN_OVER );
		Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-30', 'status' => 'cancelled' ) );
		self::assertSame( array( '2027-01-23', array( '2', '3', '4', '1' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ), 'The 16th was skipped, so Group 2 is still first.' );
	}

	public function test_a_save_from_a_list_that_shows_another_groups_turn_is_refused(): void {
		$seen = $this->fixture['requests']['turnSeenHasChanged'];
		$this->seed();
		$before = $this->state();
		$this->assertRefused( $seen['status'], $seen['code'], static fn() => Field_Service_Meetings::save_date( $seen['request'] ) );
		self::assertSame( $before, $this->state() );
		foreach ( array( 'skipMovesOn', 'skipMissesTurn', 'skipStoredDate', 'hold', 'undoSkipKeeping' ) as $name ) {
			// The 16th was skipped since the list was loaded, so every later date is another group's by now.
			$this->seed();
			Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-16', 'status' => 'cancelled' ) );
			$before = $this->state();
			$this->assertRefused( $seen['status'], $seen['code'], fn() => Field_Service_Meetings::save_date( $this->fixture['requests'][ $name ]['request'] ), null, $name );
			$this->assertRefused( $seen['status'], $seen['code'], fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-2', $this->fixture['requests']['undoSkip']['request'] ), null, $name );
			self::assertSame( $before, $this->state(), $name );
		}
		// Someone ended the turns meanwhile: also a stale list, not a wrong request.
		foreach ( array( 'skipMovesOn', 'skipStoredDate' ) as $name ) {
			$this->seed();
			Field_Service_Meetings::save_arrangement( $this->fixture['requests']['turnOff']['request'] );
			$version = $this->fixture['requests'][ $name ]['request'];
			if ( isset( $version['rowVersion'] ) ) {
				$version['rowVersion'] = (int) $this->date( 'fsm-turns-date-1' )['row_version'];
			}
			$this->assertRefused( $seen['status'], $seen['code'], static fn() => Field_Service_Meetings::save_date( $version ), null, $name );
		}
		$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_date( array( 'turnGroupId' => 'one' ) + $seen['request'] ) );
	}

	public function test_a_skip_or_undo_of_a_date_the_meeting_no_longer_has_is_from_a_stale_list(): void {
		$seen     = $this->fixture['requests']['turnSeenHasChanged'];
		$requests = $this->fixture['requests'];
		$skip     = $requests['skipMovesOn']['request'];
		$ways     = array(
			'given back'      => static fn() => Field_Service_Meetings::save_date( $requests['whoeversTurn']['request'] ),
			'another day'     => static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'weekday' => 7 ) ),
			'first turn off'  => static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => array( 2, 3, 4, 1 ), 'groupTurnsStartDate' => '2027-03-06' ) ),
			'meeting retired' => static fn() => Field_Service_Meetings::retire_arrangement( self::MEETING, array( 'rowVersion' => 4 ) ),
		);
		foreach ( $ways as $name => $someone_else ) {
			$this->seed();
			$someone_else();
			$before = $this->state();
			if ( 'given back' !== $name ) {
				$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::save_date( $skip ), null, $name );
			}
			$stored = array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 1, 'status' => 'cancelled', 'turnGroupId' => 3 );
			$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::save_date( $stored ), null, $name );
			$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-1', array( 'rowVersion' => 1, 'turnGroupId' => 3 ) ), null, $name );
			// Without turnGroupId the answer says what is wrong with the date, as for every other meeting.
			$plain = array( 'another day' => array( 400, 'invalid_weekday' ), 'first turn off' => array( 400, 'invalid_weekday' ), 'meeting retired' => array( 404, 'not_found' ) );
			if ( isset( $plain[ $name ] ) ) {
				$this->assertRefused( $plain[ $name ][0], $plain[ $name ][1], static fn() => Field_Service_Meetings::save_date( array_diff_key( $skip, array( 'turnGroupId' => 1 ) ) ), null, $name );
			}
			self::assertSame( $before, $this->state(), $name );
		}
		// A date that is over is said to be over, also from an older list.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-17 08:00:00';
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::save_date( array( 'date' => '2027-01-16' ) + $skip ), Field_Service_Meetings::GROUP_TURN_OVER );
	}

	public function test_undoing_a_skip_leaves_nothing_stored_once_nothing_of_the_change_is_left(): void {
		$ways = array(
			'its chosen group is inactive now' => function (): void {
				$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 4 ) );
				return;
			},
			'its own time is the meeting\'s now' => function (): void {
				$this->db->update( 'wp_clm_field_service_meeting_occurrences', array( 'group_id' => 0, 'start_time' => '10:00' ), array( 'id' => 'fsm-turns-date-1' ) );
				$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'start_time' => '10:00' ), array( 'id' => self::MEETING ) );
			},
		);
		foreach ( $ways as $name => $change ) {
			$this->seed();
			Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 1, 'status' => 'cancelled' ) );
			$change();
			$saved = Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 2, 'status' => 'scheduled', 'turnGroupId' => 3 ) );
			self::assertSame( array( '2027-01-23', 'scheduled', false, false ), array( $saved['date'], $saved['status'], $saved['changed'], $saved['detailsChanged'] ), $name );
			self::assertSame( array(), $this->date( 'fsm-turns-date-1' ), $name );
			// So an assembly that is entered later skips the week.
			$this->event( 'event-later', 'assembly', 'Assembly', '2027-01-24', '2027-01-24' );
			self::assertSame( 'special_week', $this->bundle()['arrangements'][0]['groupTurns']['dates'][1]['groupTurn']['skipped'], $name );
			$this->db->update( 'wp_clm_groups', array( 'active' => 1 ), array( 'id' => 4 ) );
		}
	}

	// ----- On the day itself. -----

	public function test_once_todays_meeting_has_begun_the_form_starts_from_the_next_date(): void {
		$this->seed();
		$begun                   = $this->fixture['arrangementOnceBegun'];
		$GLOBALS['clm_test_now'] = $begun['today'] . ' ' . $begun['now'] . ':00';
		$bundle                  = $this->bundle( $begun['today'], '2027-02-21' );
		$turns                   = $bundle['arrangements'][0]['groupTurns'];
		self::assertSame( array( $begun['today'], $begun['now'] ), array( $bundle['today'], $bundle['now'] ) );
		self::assertSame( array( $begun['startDate'], $begun['groups'] ), $this->turnsOf( $bundle['arrangements'][0] ) );
		self::assertSame( array( $begun['firstDate'], 2, true ), array( $turns['dates'][0]['date'], $turns['dates'][0]['groupId'], $turns['dates'][0]['started'] ) );
		// Nothing is stored: a minute before it began it is still today's.
		self::assertSame( array( '2027-01-16', array( '2', '3', '4', '1' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ) );
		$GLOBALS['clm_test_now'] = '2027-01-16 08:59:00';
		self::assertSame( array( '2027-01-16', array( 2, 3, 4, 1 ) ), $this->turnsOf( $this->bundle( '2027-01-16', '2027-02-21' )['arrangements'][0] ) );
		// Held later today, it has not begun at its usual time.
		$this->storeDate( 'later', '2027-01-16', array( 'start_time' => '15:00', 'details_changed' => 1 ) );
		$GLOBALS['clm_test_now'] = '2027-01-16 14:00:00';
		self::assertSame( '2027-01-16', $this->bundle( '2027-01-16', '2027-02-21' )['arrangements'][0]['groupTurns']['startDate'] );
	}

	public function test_a_list_saved_after_todays_meeting_began_starts_at_the_next_date(): void {
		$reorder = $this->fixture['requests']['reorderOnceBegun'];
		foreach ( $reorder['cases'] as $case ) {
			$list = array( 'groupTurns' => $case['groupTurns'], 'groupTurnsStartDate' => $case['groupTurnsStartDate'] );
			$name = implode( ',', $case['groupTurns'] );
			$this->seed();
			$GLOBALS['clm_test_now'] = $reorder['today'] . ' ' . $reorder['now'] . ':00';
			$saved                   = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4 ) + $list );
			self::assertSame( array( $case['responseStartDate'], $case['responseGroups'] ), $this->turnsOf( $saved ), $name );
		}
		// A new meeting and one that starts to take turns: nobody has gone today, so the list is kept as it was sent.
		$list = array( 'groupTurns' => array( 1, 2, 3 ), 'groupTurnsStartDate' => '2027-01-16' );
		$new  = Field_Service_Meetings::save_arrangement( $list + $this->fixture['requests']['create']['request'] );
		self::assertSame( array( '2027-01-23', array( 1, 2, 3 ) ), $this->turnsOf( $new ) );
		$own   = $this->cart( 'own', array( 'group_id' => 1 ) );
		$turns = Field_Service_Meetings::save_arrangement( array( 'id' => $own, 'rowVersion' => 1 ) + $list );
		self::assertSame( array( '2027-01-23', array( 1, 2, 3 ) ), $this->turnsOf( $turns ) );
	}

	public function test_a_list_from_a_page_opened_before_the_meeting_counts_no_turn_twice_days_later(): void {
		foreach ( $this->fixture['requests']['reorderDaysLater']['cases'] as $case ) {
			foreach ( array( 'the job ran', 'the job did not run' ) as $job ) {
				$this->seed();
				$GLOBALS['clm_test_now'] = $case['today'] . ' 10:00:00';
				if ( 'the job ran' === $job ) {
					self::assertSame( 1, Field_Service_Meetings::roll_group_turns() );
				}
				$saved = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => $case['groupTurns'], 'groupTurnsStartDate' => $case['groupTurnsStartDate'] ) );
				self::assertSame( array( $case['responseStartDate'], $case['responseGroups'] ), $this->turnsOf( $saved ), $case['today'] . ' ' . implode( ',', $case['groupTurns'] ) . ', ' . $job );
			}
		}
		// Nobody went for a new meeting, for one that starts to take turns, or before turns that begin later.
		$GLOBALS['clm_test_now'] = '2027-01-18 10:00:00';
		$list                    = array( 'groupTurns' => array( 1, 2, 3 ), 'groupTurnsStartDate' => '2027-01-16' );
		self::assertSame( array( '2027-01-23', array( 1, 2, 3 ) ), $this->turnsOf( Field_Service_Meetings::save_arrangement( $list + $this->fixture['requests']['create']['request'] ) ) );
		$own = $this->cart( 'own', array( 'group_id' => 1 ) );
		self::assertSame( array( '2027-01-23', array( 1, 2, 3 ) ), $this->turnsOf( Field_Service_Meetings::save_arrangement( array( 'id' => $own, 'rowVersion' => 1 ) + $list ) ) );
		$ahead = $this->cart( 'ahead', array( 'group_id' => 0, 'group_turns_start_date' => '2027-02-13' ), array( 1, 2, 3 ) );
		self::assertSame( array( '2027-01-23', array( 3, 1, 2 ) ), $this->turnsOf( Field_Service_Meetings::save_arrangement( array( 'id' => $ahead, 'rowVersion' => 1, 'groupTurns' => array( 3, 1, 2 ) ) + $list ) ) );
		// On another pattern too, the list goes on after Group 2.
		$this->seed();
		$monthly = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'repeat' => 'monthly', 'monthWeek' => 3, 'groupTurns' => array( 2, 4, 1 ), 'groupTurnsStartDate' => '2027-01-16' ) );
		self::assertSame( array( '2027-02-20', array( 4, 1, 2 ) ), $this->turnsOf( $monthly ) );
		// Also when the first date of the new pattern is after the meeting that was held since: from
		// Saturday to Sunday or Wednesday, and from the third Saturday of the month to the fourth.
		$third = array( 'repeat_kind' => 'monthly', 'month_week' => 3 );
		foreach ( array(
			array( '2027-01-18', array(), array( 'weekday' => 7 ), '2027-01-17', '2027-01-24' ),
			array( '2027-01-21', array(), array( 'weekday' => 3 ), '2027-01-20', '2027-01-27' ),
			array( '2027-01-25', $third, array( 'monthWeek' => 4 ), '2027-01-23', '2027-02-27' ),
			array( '2027-01-25', $third, array( 'weekday' => 7, 'repeat' => 'weekly' ), '2027-01-17', '2027-01-31' ),
		) as list( $day, $held, $moved, $sent, $starts ) ) {
			foreach ( array( array( 2, 4, 3, 1 ), array( 4, 2, 3, 1 ) ) as $typed ) {
				$this->seed();
				$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => '2027-01-16' ) + $held, array( 'id' => self::MEETING ) );
				$GLOBALS['clm_test_now'] = $day . ' 10:00:00';
				Field_Service_Meetings::roll_group_turns();
				$saved = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => $typed, 'groupTurnsStartDate' => $sent ) + $moved );
				self::assertSame( array( $starts, 2 === $typed[0] ? array( 4, 3, 1, 2 ) : $typed ), $this->turnsOf( $saved ), $day . ' ' . implode( ',', $typed ) );
			}
		}
		// Set up on Wednesday the 13th for Saturdays, and moved to Wednesdays that morning: nobody went on the 9th.
		$this->seed();
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'updated_at' => '2027-01-13 06:00:00' ), array( 'id' => self::MEETING ) );
		$GLOBALS['clm_test_now'] = '2027-01-13 10:00:00';
		$wednesday               = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'weekday' => 3, 'groupTurns' => array( 1, 2, 3, 4 ), 'groupTurnsStartDate' => '2027-01-13' ) );
		self::assertSame( array( '2027-01-20', array( 1, 2, 3, 4 ) ), $this->turnsOf( $wednesday ) );
		// A day that was skipped used nobody's turn, and stays listed on the day itself.
		foreach ( array( '2027-01-16 14:00:00' => array( '2027-01-16', '2027-01-23' ), '2027-01-18 10:00:00' => array( '2027-01-23', '2027-01-30' ) ) as $now => $dates ) {
			$this->seed();
			$this->storeDate( 'rained', '2027-01-16', array( 'status' => 'cancelled', 'turn_moves_on' => 1 ) );
			$GLOBALS['clm_test_now'] = $now;
			$saved                   = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4 ) + $list );
			self::assertSame( array( '2027-01-23', array( 1, 2, 3 ) ), $this->turnsOf( $saved ), $now );
			self::assertSame( $dates, array_slice( array_keys( $this->goes() ), 0, 2 ), $now );
		}
		// None of the groups is active any more, so nobody went today and a new list starts at the next date.
		$this->seed();
		$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_group_turns' );
		$this->listGroups( self::MEETING, array( 1, 2 ) );
		foreach ( array( 1, 2 ) as $group ) {
			$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => $group ) );
		}
		$GLOBALS['clm_test_now'] = '2027-01-16 14:00:00';
		$anew                    = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => array( 3, 4 ), 'groupTurnsStartDate' => '2027-01-16' ) );
		self::assertSame( array( '2027-01-23', array( 3, 4 ) ), $this->turnsOf( $anew ) );
	}

	public function test_without_a_first_turn_the_server_takes_the_one_a_form_shows(): void {
		$checked = 0;
		foreach ( $this->fixture['formFirstTurn']['cases'] as $case ) {
			$form   = $case['form'];
			$stored = $case['stored'];
			if ( null === $case['now'] || '' === $form['startTime'] ) {
				continue; // Nothing that can be saved, or that this server sends.
			}
			$this->seed();
			$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_occurrences' );
			$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_arrangements' );
			$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_group_turns' );
			$GLOBALS['clm_test_now'] = $this->fixture['formFirstTurn']['today'] . ' ' . $case['now'] . ':00';
			$request                 = array( 'type' => 'cart_witnessing', 'weekday' => $form['weekday'], 'repeat' => $form['repeat'], 'startTime' => $form['startTime'], 'locationLabel' => 'Main Road shops' )
				+ ( null === $form['monthWeek'] ? array() : array( 'monthWeek' => $form['monthWeek'] ) );
			$turning                 = null !== ( $stored['groupTurnsStartDate'] ?? null );
			if ( null !== $stored ) {
				$columns = array( 'weekday' => $stored['weekday'], 'start_time' => $stored['startTime'], 'group_id' => $turning ? 0 : 1 );
				if ( $turning ) {
					// What the bundle shows as the first turn once today's is over is stored as today's.
					$columns['group_turns_start_date'] = true === $stored['todayStarted'] ? '2027-01-16' : $stored['groupTurnsStartDate'];
				}
				$this->cart( self::MEETING, $columns, $turning ? array( 1, 2, 3 ) : array() );
				if ( false === $stored['todayStarted'] && $case['now'] >= $stored['startTime'] ) {
					$this->storeDate( 'later', '2027-01-16', array( 'group_id' => 1, 'start_time' => '15:00', 'details_changed' => 1 ) );
				}
				$request += array( 'id' => self::MEETING, 'rowVersion' => 1 );
			}
			$saved = Field_Service_Meetings::save_arrangement( $request + ( $turning ? array() : array( 'groupTurns' => array( 1, 2, 3 ) ) ) );
			self::assertSame( $case['shows'], $saved['groupTurns']['startDate'], $case['name'] );
			++$checked;
		}
		self::assertSame( count( $this->fixture['formFirstTurn']['cases'] ) - 2, $checked );
	}

	public function test_rows_before_the_first_turn_or_off_the_pattern_are_never_listed_and_never_count(): void {
		$this->seed();
		foreach ( array( '2027-01-02' => 0, '2027-01-14' => 1, '2027-01-28' => 2 ) as $date => $group ) {
			$this->storeDate( 'stray-' . $date, $date, array( 'group_id' => $group ) );
		}
		self::assertSame( array( $this->fixture['arrangement'] ), $this->bundle()['arrangements'] );
		self::assertSame( $this->datesOf( $this->fixture['meetingsInBundle'] ), $this->bundle( '2026-12-20', '2027-02-21' )['meetings'] );
		self::assertSame( array( '2027-01-16' ), array_column( Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'p-2' ), 'date' ) );
		self::assertSame( array(), Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'p-1' ) );
		self::assertSame( array(), Field_Service_Meetings::cart_meetings_for_groups( array( 1 ), '2027-01-01', '2027-01-31' ) );
		self::assertStringNotContainsString( '2027-01-14', (string) wp_json_encode( Field_Service_Meetings::for_export( '2027-01-01', '2027-01-31' )['rows'] ) );
		self::assertStringNotContainsString( 'stray', (string) wp_json_encode( Field_Service_Meetings::bundle( '2026-12-20', '2027-02-21', '1', '1' ) ) );
	}

	// ----- Other readers. -----

	public function test_a_publishers_overview_has_the_dates_his_group_goes(): void {
		$this->seed();
		foreach ( array( 1, 2, 3, 4 ) as $group ) {
			$items = Field_Service_Meetings::overview_for_group( $group, '2027-01-11', 'p-' . $group );
			self::assertSame( $this->fixture['overview'][ 'group' . $group ], array_column( $items, 'date' ), 'Group ' . $group );
		}
		$item = Field_Service_Meetings::overview_for_group( 4, '2027-01-11', 'p-4' )[0];
		self::assertSame( array_keys( $this->contract['types']['assignmentsCart'] ), array_keys( $item ) );
		self::assertSame( 'Group 4', $item['groupName'] );
		// Two weeks on: the assembly week is nobody's, and a date cancelled by hand is cancelled to the group that would have gone.
		$GLOBALS['clm_test_now'] = '2027-02-01 09:00:00';
		self::assertSame( array( '2027-02-13|scheduled' ), $this->overview( 1 ) );
		$GLOBALS['clm_test_now'] = '2027-02-08 09:00:00';
		self::assertSame( array( '2027-02-20|cancelled' ), $this->overview( 2 ) );
		self::assertSame( array(), $this->overview( 3 ) );
		self::assertSame( array(), $this->overview( 4 ) );
	}

	public function test_public_witnessing_is_told_only_of_dates_the_group_goes(): void {
		$this->seed();
		$own  = $this->cart( 'own', array( 'group_id' => 4, 'weekday' => 3, 'location_label' => 'Station' ) );
		$cart = static fn( array $groups ): array => array_map( static fn( array $meeting ): string => $meeting['date'] . '|' . $meeting['groupId'], Field_Service_Meetings::cart_meetings_for_groups( $groups, '2027-01-11', '2027-02-28' ) );
		self::assertSame( array( '2027-01-16|2', '2027-02-27|2' ), $cart( array( 2 ) ), '20 February is skipped.' );
		self::assertSame( array( '2027-02-13|1' ), $cart( array( 1 ) ), '6 February is a special week.' );
		self::assertSame( array(), $cart( array( 3 ) ) );
		self::assertSame( array( '2027-01-23|4', '2027-01-30|4' ), array_values( array_filter( $cart( array( 4 ) ), static fn( string $date ): bool => in_array( substr( $date, 0, 10 ), array( '2027-01-23', '2027-01-30' ), true ) ) ) );
		self::assertSame( array(), $cart( array() ) );
		// Without turns the answer is what it was.
		$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_group_turns' );
		$this->db->delete( 'wp_clm_field_service_meeting_arrangements', array( 'id' => self::MEETING ) );
		$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_occurrences' );
		self::assertSame( array( '2027-01-13|4', '2027-01-20|4', '2027-01-27|4', '2027-02-03|4', '2027-02-10|4', '2027-02-17|4', '2027-02-24|4' ), $cart( array( 1, 2, 3, 4 ) ) );
		self::assertSame( 'own', $own );
	}

	public function test_conductor_notices_see_a_skipped_date_as_cancelled(): void {
		$this->seed();
		$dates = Field_Service_Meetings::conductors_between( '2027-01-11', '2027-02-21' );
		self::assertCount( 6, $dates );
		self::assertSame( array( '' ), array_values( array_unique( array_column( $dates, 'participantId' ) ) ), 'Cart Witnessing has no conductor, so nobody gets a notice.' );
		self::assertSame( array( false, false, false, true, false, true ), array_column( $dates, 'cancelled' ) );
	}

	public function test_the_pdf_has_the_group_that_goes_and_says_when_the_turn_moved_on(): void {
		$this->seed();
		Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-02-27', 'status' => 'cancelled', 'turnMovesOn' => false ) );
		$pdf  = $this->fixture['schedulePdf'];
		$rows = array_column( Field_Service_Meetings::for_export( '2027-01-11', '2027-03-06' )['rows'], null, 'date' );
		$held = array( 'type' => 'cart_witnessing', 'startTime' => '09:00', 'locationLabel' => 'Main Road shops', 'conductorName' => null );
		$pick = static function ( array $row ) use ( $held ): array {
			self::assertSame( $held['startTime'], $row['startTime'] );
			return array_diff_key( $row, $held, array( 'date' => 1 ) );
		};
		self::assertSame( array( 'groupName' => 'Group 2', 'cancelled' => false ), $pick( $rows['2027-01-16'] ) );
		self::assertSame( array( 'groupName' => 'Group 4', 'cancelled' => false ), $pick( $rows['2027-01-23'] ) );
		self::assertSame( array( 'groupName' => '', 'cancelled' => true, 'notHeld' => str_replace( '{events}', 'Assembly with Branch Representative', $pdf['notHeldEvent'] ) ), $pick( $rows['2027-02-06'] ) );
		self::assertSame( array( 'groupName' => '', 'cancelled' => true, 'notHeld' => $pdf['notHeld'] ), $pick( $rows['2027-02-20'] ) );
		self::assertSame( array( 'groupName' => 'Group 2', 'cancelled' => true ), $pick( $rows['2027-02-27'] ), 'A group that misses its turn is printed like any cancelled date.' );
		self::assertSame( array( 'groupName' => 'Group 3', 'cancelled' => false ), $pick( $rows['2027-03-06'] ) );

		$text = (string) preg_replace( '/\s+/u', ' ', $this->pdf( 1, 3 ) );
		self::assertStringContainsString( 'Sat 6 Feb 09:00 Not held: Assembly with Branch Representative Sat 13 Feb 09:00 Group 1 Main Road shops', $text );
		self::assertStringContainsString( 'Sat 20 Feb 09:00 Not held Sat 27 Feb 09:00 Group 2 Cancelled', $text );
		self::assertSame( 1, substr_count( $text, 'Cancelled' ) );
		// A Group Overseer's sheet has the same dates: it is everyone's meeting.
		$this->signIn( self::GROUP_OVERSEER );
		self::assertSame( $rows, array_column( Field_Service_Meetings::for_export( '2027-01-11', '2027-03-06' )['rows'], null, 'date' ) );
	}

	// ----- What is over. -----

	public function test_the_hourly_job_moves_the_first_turn_on_and_nobody_sees_a_difference(): void {
		$this->seed();
		$this->longAgo();
		$history = $this->state( array( 'group_turns', 'arrangements' ) );
		$shown   = array( $this->bundle(), $this->overview( 2 ), Field_Service_Meetings::for_export( '2027-01-11', '2027-03-06' ) );
		self::assertSame( array( $this->fixture['arrangement'] ), $shown[0]['arrangements'], 'Read before the job ran, it is the contract’s answer already.' );
		$ordinary = $this->cart( 'own', array( 'group_id' => 1 ) );
		$ahead    = $this->cart( 'ahead', array( 'group_id' => 0, 'group_turns_start_date' => '2027-01-23' ), array( 1, 2 ) );
		$others   = array( $this->meeting( $ordinary ), $this->meeting( $ahead ) );

		Jobs::run_hourly();
		self::assertSame( array( '2027-01-16', '4', self::STAMP ), array_values( array_intersect_key( $this->meeting(), array( 'group_turns_start_date' => 1, 'row_version' => 1, 'updated_at' => 1 ) ) ) );
		self::assertSame( array( '2', '3', '4', '1' ), $this->storedList() );
		self::assertSame( $history, $this->state( array( 'group_turns', 'arrangements' ) ), 'No stored date and no audit entry.' );
		self::assertSame( $others, array( $this->meeting( $ordinary ), $this->meeting( $ahead ) ) );
		$this->db->delete( 'wp_clm_field_service_meeting_arrangements', array( 'id' => $ordinary ) );
		$this->db->delete( 'wp_clm_field_service_meeting_arrangements', array( 'id' => $ahead ) );
		self::assertSame( $shown, array( $this->bundle(), $this->overview( 2 ), Field_Service_Meetings::for_export( '2027-01-11', '2027-03-06' ) ) );
		self::assertSame( 0, Field_Service_Meetings::roll_group_turns(), 'Nothing more to do.' );

		// From now on what happened in those weeks moves nothing.
		$this->db->query( "DELETE FROM wp_clm_field_service_meeting_occurrences WHERE occurrence_date < '2027-01-11'" );
		$this->event( 'event-late', 'assembly', 'Regional convention', '2027-01-08', '2027-01-10' );
		self::assertSame( array( $this->fixture['arrangement'] ), $this->bundle()['arrangements'] );
	}

	public function test_the_job_does_one_meeting_at_a_time_and_waits_for_the_table(): void {
		$this->seed();
		$this->longAgo();
		$this->cart( 'aaa-broken', array( 'group_id' => 0, 'group_turns_start_date' => '2026-12-26' ), array( 1, 2 ) );
		// More stored dates than can be counted: this one cannot be moved, the other one is.
		for ( $day = 0; $day <= Field_Service_Meetings::MAX_MEETINGS; $day++ ) {
			$this->storeDate( 'many-' . $day, gmdate( 'Y-m-d', strtotime( '2023-01-07 +' . $day . ' days' ) ), array( 'arrangement_id' => 'aaa-broken' ) );
		}
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => '2023-01-07' ), array( 'id' => 'aaa-broken' ) );
		$this->assertRefused( 400, 'range_too_long', static fn() => Field_Service_Meetings::roll_group_turns() );
		self::assertSame( array( '2023-01-07', '2027-01-16' ), array( $this->meeting( 'aaa-broken' )['group_turns_start_date'], $this->meeting()['group_turns_start_date'] ) );
		// Reading never counts from some of the dates either.
		$this->assertRefused( 400, 'range_too_long', fn() => $this->bundle() );

		$this->db->query( 'DROP TABLE wp_clm_field_service_meeting_group_turns' );
		$this->db->statements = array();
		Jobs::run_hourly();
		self::assertStringNotContainsString( 'group_turns_start_date', implode( "\n", $this->db->statements ), 'Before the upgrade made the table, the job leaves the meetings alone.' );
	}

	public function test_turns_are_never_counted_from_some_of_the_events(): void {
		$this->seed();
		for ( $index = 0; $index < 198; $index++ ) {
			$this->event( 'event-' . $index, 'other', 'Event ' . $index, '2027-01-12', '2027-01-12' );
		}
		$this->assertRefused( 400, 'range_too_long', fn() => $this->bundle() );
		$this->db->delete( 'wp_clm_congregation_events', array( 'id' => 'event-0' ) );
		self::assertCount( 6, $this->bundle()['meetings'] );
	}

	public function test_a_save_of_the_meeting_moves_the_first_turn_on(): void {
		$this->seed();
		$this->longAgo();
		$saved = Field_Service_Meetings::save_arrangement( $this->fixture['requests']['changeTimeOnly']['request'] );
		self::assertSame( $this->turnsOf( $this->fixture['arrangement'] ), $this->turnsOf( $saved ) );
		self::assertSame( array( '2027-01-16', array( '2', '3', '4', '1' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ) );
		// So does a list with a first turn that is over: Group 4 went on the 26th and Group 1 last, on the 9th.
		$again = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 5, 'groupTurns' => array( 1, 2, 3 ), 'groupTurnsStartDate' => '2026-12-26' ) );
		self::assertSame( array( '2027-01-16', array( 2, 3, 1 ) ), array( $again['groupTurns']['startDate'], array_column( $again['groupTurns']['groups'], 'id' ) ) );
	}

	// ----- Starting and ending the turns. -----

	public function test_turning_turns_on_takes_the_coming_dates_along(): void {
		$cart = $this->cart( self::MEETING, array( 'group_id' => 1 ) );
		$this->storeDate( 'past', '2027-01-09', array( 'group_id' => 1, 'status' => 'cancelled' ) );
		$this->storeDate( 'cancelled', '2027-01-16', array( 'group_id' => 1, 'status' => 'cancelled' ) );
		$this->storeDate( 'timed', '2027-01-23', array( 'group_id' => 1, 'start_time' => '10:00', 'details_changed' => 1 ) );
		$this->storeDate( 'theirs', '2027-01-30', array( 'group_id' => 3, 'details_changed' => 1 ) );
		$this->storeDate( 'theirs-cancelled', '2027-02-06', array( 'group_id' => 3, 'status' => 'cancelled', 'details_changed' => 1 ) );

		$saved = Field_Service_Meetings::save_arrangement( array( 'id' => $cart, 'rowVersion' => 1, 'groupTurns' => array( 1, 2, 3, 4 ) ) );
		self::assertSame( array( 0, 2, '2027-01-16' ), array( $saved['groupId'], $saved['rowVersion'], $saved['groupTurns']['startDate'] ) );
		self::assertSame(
			array(
				'past'             => '1|0|1',
				'cancelled'        => '0|1|2',
				'timed'            => '0|0|2',
				'theirs'           => '3|0|1',
				'theirs-cancelled' => '3|1|1',
			),
			$this->dateRows()
		);
		self::assertSame( array( 1, 1, 3, 3, 3 ), array_slice( array_values( array_column( $saved['groupTurns']['dates'], 'groupId', 'date' ) ), 0, 5 ), 'Skipped, Group 1, Group 3 for Group 2, skipped, Group 3.' );
		self::assertSame( array( 1, 1, 2, 3, 3 ), array_map( static fn( array $date ): int => $date['groupTurn']['turnGroupId'], array_slice( $saved['groupTurns']['dates'], 0, 5 ) ) );

		// From an ordinary meeting for the whole congregation, whose dates have group 0 already: Cart Witnessing with a list.
		$whole = Field_Service_Meetings::save_arrangement( array( 'groupId' => 0, 'weekday' => 7, 'startTime' => '09:30', 'locationLabel' => 'Hall', 'type' => 'afternoon_witnessing' ) );
		$skip  = Field_Service_Meetings::save_date( array( 'arrangementId' => $whole['id'], 'date' => '2027-01-17', 'status' => 'cancelled' ) );
		$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $whole['id'], 'rowVersion' => 1, 'type' => 'cart_witnessing' ) ), 'Cart Witnessing is for one group. Choose a group, not the whole congregation.' );
		$cart = Field_Service_Meetings::save_arrangement( array( 'id' => $whole['id'], 'rowVersion' => 1, 'type' => 'cart_witnessing', 'groupTurns' => array( 2, 1 ), 'groupTurnsStartDate' => null ) );
		self::assertSame( array( 'cancelled', true, 2 ), array( $cart['groupTurns']['dates'][0]['groupTurn']['skipped'], $cart['groupTurns']['dates'][0]['groupTurn']['movesOn'], $cart['groupTurns']['dates'][1]['groupId'] ) );
		self::assertSame( 'cart_witnessing', $this->date( (string) $skip['overrideId'] )['meeting_type'] );
	}

	public function test_turning_turns_off_gives_every_date_to_one_group(): void {
		$this->seed();
		$this->storeDate( 'past', '2027-01-02', array( 'group_id' => 0, 'status' => 'cancelled', 'turn_moves_on' => 1 ) );
		$off = Field_Service_Meetings::save_arrangement( $this->fixture['requests']['turnOff']['request'] );
		self::assertSame( array( 2, null, 'cart_witnessing' ), array( $off['groupId'], $off['groupTurns'], $off['type'] ) );
		self::assertSame( array( array(), null ), array( $this->storedList(), $this->meeting()['group_turns_start_date'] ) );
		self::assertSame( array( 'fsm-turns-date-1' => '4|0|1', 'fsm-turns-date-2' => '2|0|3', 'past' => '2|0|2' ), $this->dateRows(), 'Past dates too: one left for group 0 would keep Group 2’s overseer from retiring his meeting.' );
		// Now it is an ordinary meeting of Group 2 again, for older apps too.
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21' );
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 4, '2027-01-30' => 2, '2027-02-06' => 2, '2027-02-13' => 2, '2027-02-20' => 2 ), array_column( $bundle['meetings'], 'groupId', 'date' ) );
		self::assertSame( array( null ), array_unique( array_column( $bundle['meetings'], 'groupTurn' ) ) );
		$this->db->update( 'wp_clm_field_service_meeting_occurrences', array( 'group_id' => 2 ), array( 'id' => 'fsm-turns-date-1' ) );
		$this->looksAfter( self::GROUP_OVERSEER, 2 );
		$this->signIn( self::GROUP_OVERSEER );
		Field_Service_Meetings::retire_arrangement( self::MEETING, array( 'rowVersion' => 5 ) );
		self::assertSame( array(), $this->dateRows() );
	}

	public function test_a_date_chosen_for_a_group_that_is_inactive_now_keeps_its_change_when_the_turns_end(): void {
		$this->seed();
		$this->db->update( 'wp_clm_field_service_meeting_occurrences', array( 'status' => 'cancelled', 'turn_moves_on' => 1 ), array( 'id' => 'fsm-turns-date-1' ) );
		$this->storeDate( 'timed', '2027-01-30', array( 'group_id' => 4, 'start_time' => '15:00', 'details_changed' => 1 ) );
		$this->storeDate( 'past', '2027-01-09', array( 'group_id' => 4, 'details_changed' => 1 ) );
		$this->storeDate( 'theirs', '2027-02-13', array( 'group_id' => 3, 'details_changed' => 1 ) );
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 4 ) );
		$shown = static fn( array $bundle ): array => array_map( static fn( array $meeting ): string => $meeting['startTime'] . ' ' . $meeting['status'], array_column( $bundle['meetings'], null, 'date' ) );
		$before = $shown( $this->bundle() );
		self::assertSame( array( '09:00 cancelled', '15:00 scheduled' ), array( $before['2027-01-23'], $before['2027-01-30'] ) );
		Field_Service_Meetings::save_arrangement( $this->fixture['requests']['turnOff']['request'] );
		$after = $shown( $this->bundle() );
		self::assertSame( array( '09:00 cancelled', '15:00 scheduled' ), array( $after['2027-01-23'], $after['2027-01-30'] ) );
		self::assertSame( array( 'fsm-turns-date-1' => '2|0|2', 'fsm-turns-date-2' => '2|0|3', 'timed' => '2|0|2', 'past' => '4|0|1', 'theirs' => '3|0|1' ), $this->dateRows() );
	}

	public function test_another_type_ends_the_turns_and_needs_a_group(): void {
		$this->seed();
		$request = array( 'id' => self::MEETING, 'rowVersion' => 4, 'type' => 'afternoon_witnessing' );
		$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( $request ) );
		$this->assertRefused( 400, 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( $request + array( 'groupId' => 1, 'groupTurns' => array( 1, 2 ), 'groupTurnsStartDate' => '2027-01-16' ) ) );
		// Another type may be for the whole congregation, Cart Witnessing may not.
		$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => null, 'groupId' => 0 ) ) );
		$whole = Field_Service_Meetings::save_arrangement( $request + array( 'groupId' => 0 ) );
		self::assertSame( array( 0, 'Whole congregation', null, 'afternoon_witnessing' ), array( $whole['groupId'], $whole['groupName'], $whole['groupTurns'], $whole['type'] ) );
		self::assertSame( array( 'fsm-turns-date-1' => '4|0|2', 'fsm-turns-date-2' => '0|0|3' ), $this->dateRows() );
		self::assertSame( array(), $this->storedList() );
		self::assertNull( $this->meeting()['group_turns_start_date'] );
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1' );
		self::assertSame( array( 0, 4, 0, 0, 0, 0 ), array_column( $bundle['meetings'], 'groupId' ) );
	}

	public function test_an_ordinary_cart_meeting_and_a_one_off_are_still_for_one_group(): void {
		$sentence = 'Cart Witnessing is for one group. Choose a group, not the whole congregation.';
		$meeting  = array( 'groupId' => 0, 'type' => 'cart_witnessing', 'weekday' => 6, 'startTime' => '09:00', 'locationLabel' => 'Main Road shops' );
		foreach ( array( $meeting, $meeting + array( 'groupTurns' => null ), $meeting + array( 'groupTurns' => array(), 'groupTurnsStartDate' => null ) ) as $request ) {
			$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( $request ), $sentence );
		}
		$own = $this->cart( 'own', array( 'group_id' => 1 ) );
		$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $own, 'date' => '2027-01-16', 'groupId' => 0 ) ), $sentence );
		$this->assertRefused( 403, 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'date' => '2027-01-16', 'groupId' => 0, 'type' => 'cart_witnessing', 'startTime' => '09:00', 'locationLabel' => 'Main Road shops' ) ), $sentence );
		// An empty list says nothing new about a meeting that has no turns.
		$same = Field_Service_Meetings::save_arrangement( array( 'id' => $own, 'rowVersion' => 1, 'groupTurns' => array(), 'startTime' => '10:00' ) );
		self::assertSame( array( 1, null, '10:00' ), array( $same['groupId'], $same['groupTurns'], $same['startTime'] ) );
	}

	public function test_a_retired_meeting_leaves_no_turns(): void {
		$this->seed();
		$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::retire_arrangement( self::MEETING, array( 'rowVersion' => 3 ) ) );
		Field_Service_Meetings::retire_arrangement( self::MEETING, array( 'rowVersion' => 4 ) );
		self::assertSame( array( array(), array(), '0' ), array( $this->storedList(), $this->dateRows(), $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_field_service_meeting_arrangements' ) ) );
	}

	// ----- Another day. -----

	public function test_on_another_day_the_group_due_next_stays_next(): void {
		$save = fn( array $input ): array => $this->turnsOf( Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4 ) + $input ) );
		// Another weekday: Group 2 is due on Saturday the 16th, so it goes on Sunday the 17th.
		$this->seed();
		self::assertSame( array( '2027-01-17', array( 2, 3, 4, 1 ) ), $save( array( 'weekday' => 7 ) ) );
		self::assertSame( array(), $this->dateRows(), 'The stored Saturdays are gone, as for every meeting.' );
		// Thursday is sooner than the Saturday that was next: the turns go on at once.
		$this->seed();
		$other = $this->fixture['requests']['otherDay'];
		self::assertSame( array( $other['responseStartDate'], array( 2, 3, 4, 1 ) ), $save( $other['request'] ) );
		// Stored since Christmas: two groups have gone since then, and Group 2 is due.
		$this->seed();
		$this->longAgo();
		self::assertSame( array( '2027-01-12', array( 2, 3, 4, 1 ) ), $save( array( 'weekday' => 2 ) ) );
		// Weekly to monthly, the second Saturday: 9 January is over, so 13 February. Stored dates that still fit stay.
		$this->seed();
		self::assertSame( array( '2027-02-13', array( 2, 3, 4, 1 ) ), $save( array( 'repeat' => 'monthly', 'monthWeek' => 2 ) ) );
		// And back.
		self::assertSame( array( '2027-01-16', array( 2, 3, 4, 1 ) ), $this->turnsOf( Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 5, 'repeat' => 'weekly' ) ) ) );

		// Today is a Saturday, and the meeting began at 09:00: Group 2 has gone, so Group 3 is next.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 09:30:00';
		self::assertSame( array( '2027-01-17', array( 3, 4, 1, 2 ) ), $save( array( 'weekday' => 7 ) ) );
		// Before it begins Group 2 is still next.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 08:30:00';
		self::assertSame( array( '2027-01-17', array( 2, 3, 4, 1 ) ), $save( array( 'weekday' => 7 ) ) );
	}

	public function test_a_first_turn_still_ahead_stays_ahead_on_another_day(): void {
		$this->seed();
		$other = $this->fixture['requests']['otherDay'];
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => $other['firstTurnAhead']['stored'] ), array( 'id' => self::MEETING ) );
		self::assertSame( array( $other['firstTurnAhead']['responseStartDate'], array( 2, 3, 4, 1 ) ), $this->turnsOf( Field_Service_Meetings::save_arrangement( $other['request'] ) ) );
		$this->seed();
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => '2027-03-06' ), array( 'id' => self::MEETING ) );
		$turns = $this->turnsOf( Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'weekday' => 3 ) ) );
		self::assertSame( array( '2027-03-10', array( 2, 3, 4, 1 ) ), $turns );
		self::assertSame( array(), $this->bundle( '2027-01-11', '2027-03-09' )['meetings'], 'There is no meeting before the first turn.' );
		// With a list and a first turn in the request, those count.
		$sent = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 5, 'weekday' => 5, 'groupTurns' => array( 4, 1 ), 'groupTurnsStartDate' => '2027-02-05' ) );
		self::assertSame( array( '2027-02-05', array( 4, 1 ) ), $this->turnsOf( $sent ) );
		$this->assertRefused( 400, 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 6, 'weekday' => 6, 'groupTurns' => array( 4, 1 ), 'groupTurnsStartDate' => '2027-02-05' ) ), 'The first turn must be on a day the meeting is held.' );
	}

	public function test_a_date_with_a_chosen_group_follows_the_meeting(): void {
		$this->seed();
		$saved = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'startTime' => '10:00', 'locationLabel' => 'Station', 'zoomUrl' => 'https://zoom.example/j/1', 'locationNotes' => 'At the clock' ) );
		foreach ( array( '2027-01-23', '2027-02-20' ) as $date ) {
			$row = array_column( $saved['groupTurns']['dates'], null, 'date' )[ $date ];
			self::assertSame( array( '10:00', 'Station', 'https://zoom.example/j/1', 'At the clock' ), array( $row['startTime'], $row['locationLabel'], $row['zoomUrl'], $row['locationNotes'] ), $date );
		}
		// One that has a time of its own keeps it.
		Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => (int) $this->date( 'fsm-turns-date-1' )['row_version'], 'startTime' => '11:00' ) );
		$later = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 5, 'startTime' => '12:00' ) );
		self::assertSame( array( '12:00', '11:00', '12:00' ), array_slice( array_column( $later['groupTurns']['dates'], 'startTime' ), 0, 3 ) );
	}

	// ----- Groups that change. -----

	public function test_a_group_that_is_no_longer_active_has_no_turn_and_keeps_its_place(): void {
		$this->seed();
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 3 ) );
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 4 ) );
		$bundle = $this->bundle();
		self::assertSame( array( 2, 1 ), array_column( $bundle['arrangements'][0]['groupTurns']['groups'], 'id' ) );
		$chosen = $bundle['meetings'][1];
		self::assertSame( array( '2027-01-23', 1, 'Group 1', false, 'fsm-turns-date-1' ), array( $chosen['date'], $chosen['groupId'], $chosen['groupName'], $chosen['groupTurn']['chosen'], $chosen['overrideId'] ), 'Group 4 was chosen, but whoever’s turn it is goes now.' );
		self::assertSame( array( '2027-01-16', '2027-01-30', '2027-02-20', '2027-02-27' ), array_keys( $this->goes( 2 ) ) );
		// Another change to that date says the same.
		$saved = Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-1', 'rowVersion' => 1, 'status' => 'cancelled', 'turnMovesOn' => false ) );
		self::assertSame( array( 1, false, '0' ), array( $saved['groupId'], $saved['detailsChanged'], $this->date( 'fsm-turns-date-1' )['group_id'] ) );
		// Weeks later the job moves the first turn on and keeps their places.
		$GLOBALS['clm_test_now'] = '2027-01-31 09:00:00';
		self::assertSame( 1, Field_Service_Meetings::roll_group_turns() );
		self::assertSame( array( '2027-02-06', array( '1', '2', '3', '4' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ) );
		$this->db->update( 'wp_clm_groups', array( 'active' => 1 ), array( 'id' => 3 ) );
		self::assertSame( array( 1, 2, 3 ), array_column( $this->bundle()['arrangements'][0]['groupTurns']['groups'], 'id' ) );
		// One left goes every time; with none there is no date.
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 2 ) );
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 3 ) );
		self::assertSame( array( 1 ), array_values( array_unique( $this->goes() ) ) );
		$timed = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'startTime' => '08:00' ) );
		self::assertSame( array( 1 ), array_column( $timed['groupTurns']['groups'], 'id' ), 'A list of one survives a change of the time.' );
		self::assertCount( 4, $this->storedList() );
		$this->group( 5 );
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 1 ) );
		self::assertSame( array( array(), array() ), array( $this->bundle()['arrangements'][0]['groupTurns']['groups'], $this->bundle()['meetings'] ) );
	}

	public function test_a_group_that_becomes_active_or_inactive_moves_no_turn_that_is_over(): void {
		$this->signInAsAdministrator();
		foreach ( array( 'update', 'delete' ) as $way ) {
			// Last hour's job has not run yet: Group 2 went on the 16th, and it is Sunday the 17th.
			$this->seed();
			$GLOBALS['clm_test_now'] = '2027-01-17 08:00:00';
			$before                  = $this->goes();
			$this->switchOff( $way, 2 );
			self::assertSame( array( '2027-01-23', '5', array( '3', '4', '1', '2' ) ), array( $this->meeting()['group_turns_start_date'], $this->meeting()['row_version'], $this->storedList() ), $way );
			// A list from a page of before no longer says who went last.
			try {
				Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 4, 'groupTurns' => array( 3, 1, 4 ), 'groupTurnsStartDate' => '2027-01-16' ) );
				self::fail( 'An older page saved its list.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
			}
			self::assertSame( array( '2027-01-23' => 4, '2027-01-30' => 4, '2027-02-06' => 1, '2027-02-13' => 1 ), array_slice( $before, 0, 4 ) );
			self::assertSame( array_slice( $before, 0, 4 ), array_slice( $this->goes(), 0, 4 ), 'Group 3, 4 and 1 go on as before.' );
			// Active again, it is back in its place, and nothing that is over is counted anew.
			$GLOBALS['clm_test_now'] = '2027-01-31 08:00:00';
			$due                     = $this->goes()['2027-02-13'];
			Groups::update( 'g2', array( 'active' => true ) );
			self::assertSame( array( 1, 1, 2 ), array( $due, $this->goes()['2027-02-13'], $this->goes()['2027-02-27'] ), $way );
		}
		// On the day itself, after the meeting: the group that went has had its turn.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 14:00:00';
		$this->switchOff( 'update', 2 );
		self::assertSame( array( '2027-01-23', array( '3', '4', '1', '2' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ) );
		Groups::update( 'g2', array( 'active' => true ) );
		// Another group's change leaves today's meeting where it is: still listed, and it can still be skipped.
		foreach ( array( 'update', 'delete' ) as $way ) {
			$this->seed();
			$GLOBALS['clm_test_now'] = '2027-01-16 14:00:00';
			$this->switchOff( $way, 4 );
			self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3, '2027-01-30' => 1 ), array_slice( $this->goes(), 0, 3 ), $way );
			self::assertContains( '2027-01-16|scheduled', $this->overview( 2 ) );
			// A form with this morning's first turn goes on after Group 2.
			$saved = Field_Service_Meetings::save_arrangement( array( 'id' => self::MEETING, 'rowVersion' => 5, 'groupTurns' => array( 2, 1, 3 ), 'groupTurnsStartDate' => '2027-01-16' ) );
			self::assertSame( array( '2027-01-23', array( 1, 3, 2 ) ), $this->turnsOf( $saved ) );
			$rained = Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-01-16', 'status' => 'cancelled', 'turnGroupId' => 2 ) );
			self::assertSame( array( 'cancelled', 2, 2 ), array( $rained['status'], $rained['groupId'], $this->goes()['2027-01-23'] ) );
			Groups::update( 'g4', array( 'active' => true ) );
		}
		// A group at the top that was passed over today does not take today's place when it is active again.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 08:00:00';
		$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_group_turns' );
		$this->listGroups( self::MEETING, array( 4, 2, 3, 1 ) );
		Groups::update( 'g4', array( 'active' => false ) );
		$GLOBALS['clm_test_now'] = '2027-01-16 14:00:00';
		self::assertSame( array( 2, 3 ), array( $this->goes()['2027-01-16'], $this->goes()['2027-01-23'] ) );
		Groups::update( 'g4', array( 'active' => true ) );
		self::assertSame( array( '2027-01-23', array( '3', '1', '4', '2' ) ), array( $this->meeting()['group_turns_start_date'], $this->storedList() ) );
		// Before it, the turn has not been taken, and the next group goes today.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-16 08:00:00';
		self::assertSame( 2, $this->goes()['2027-01-16'] );
		$this->switchOff( 'update', 2 );
		self::assertSame( array( '2027-01-16', 3 ), array( $this->meeting()['group_turns_start_date'], $this->goes()['2027-01-16'] ) );
		// Another change to a group counts nothing on.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-17 08:00:00';
		Groups::update( 'g2', array( 'label' => 'Northern group' ) );
		self::assertSame( '2027-01-16', $this->meeting()['group_turns_start_date'] );
		$this->expectException( LogicException::class );
		Field_Service_Meetings::leave_past_turns( 2 );
	}

	public function test_turns_an_older_plugin_left_behind_are_cleared_away(): void {
		$this->signInAsAdministrator();
		// A plugin from before 0.1.334 retires a meeting, or gives it to one group, and knows nothing of its turns.
		$orphans = function (): void {
			$this->seed();
			$this->listGroups( 'fsm-gone', array( 1, 2 ) );
			$this->listGroups( $this->cart( 'own', array( 'group_id' => 1 ) ), array( 3, 4 ) );
			$this->listGroups( $this->cart( 'midweek', array( 'group_id' => 0, 'meeting_type' => 'midweek' ) ), array( 1, 4 ) );
		};
		$left = fn(): array => $this->db->get_col( 'SELECT DISTINCT arrangement_id FROM wp_clm_field_service_meeting_group_turns ORDER BY arrangement_id' );
		$orphans();
		self::assertCount( 4, $left() );
		self::assertSame( 0, Field_Service_Meetings::roll_group_turns(), 'No meeting was moved on.' );
		self::assertSame( array( self::MEETING ), $left() );
		self::assertSame( array( '2', '3', '4', '1' ), $this->storedList() );
		// They keep nobody from combining two groups or switching one off.
		$orphans();
		self::assertSame( 2, $this->combine( 1, 2 ), 'The turns, and the meeting that is Group 1’s own.' );
		self::assertSame( array( self::MEETING, 'own' ), $left(), 'Group 1 was not in that list.' );
		$this->db->update( 'wp_clm_groups', array( 'active' => 1 ), array( 'id' => 1 ) );
		$orphans();
		$this->switchOff( 'update', 4 );
		self::assertSame( array( self::MEETING, 'fsm-gone' ), $left() );
		// A meeting that is retired takes them along, also when it is for one group by now.
		$orphans();
		Field_Service_Meetings::retire_arrangement( 'own', array( 'rowVersion' => 1 ) );
		self::assertSame( array( self::MEETING, 'fsm-gone', 'midweek' ), $left() );
	}

	public function test_combining_two_groups_gives_the_turns_to_the_one_that_stays(): void {
		$this->seed();
		$this->longAgo();
		// Group 4, chosen for the 23rd, is combined into Group 3; both are listed.
		$this->storeDate( 'theirs', '2027-01-30', array( 'group_id' => 3, 'details_changed' => 1 ) );
		$moved = $this->combine( 4, 3 );
		self::assertSame( 1, $moved );
		self::assertSame( array( '2027-01-16', '5', array( '2', '3', '1' ) ), array( $this->meeting()['group_turns_start_date'], $this->meeting()['row_version'], $this->storedList() ), 'Counted first as it was, then combined at the earlier place.' );
		self::assertSame( '3', $this->date( 'fsm-turns-date-1' )['group_id'] );
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3, '2027-01-30' => 3, '2027-02-06' => 2, '2027-02-13' => 2 ), array_slice( $this->goes(), 0, 5 ) );
		$this->assertRefused( 409, 'stale_row', fn() => Field_Service_Meetings::save_arrangement( $this->fixture['requests']['changeTimeOnly']['request'] ) );

		// Not both listed: the old one's place is the new one's.
		$this->group( 5 );
		self::assertSame( 1, $this->combine( 1, 5 ) );
		self::assertSame( array( '2', '3', '5' ), $this->storedList() );
		// One left stays a list, and a group that is not listed changes nothing.
		self::assertSame( 1, $this->combine( 5, 3 ) );
		self::assertSame( 1, $this->combine( 3, 2 ) );
		self::assertSame( array( array( '2' ), '8' ), array( $this->storedList(), $this->meeting()['row_version'] ) );
		$this->group( 6 );
		self::assertSame( 0, $this->combine( 6, 2 ) );
		self::assertSame( '8', $this->meeting()['row_version'] );
		self::assertSame( array( 2 ), array_values( array_unique( $this->goes() ) ) );
		$this->expectException( LogicException::class );
		Field_Service_Meetings::combine_group_turns( 1, 2, self::STAMP );
	}

	// ----- Two people at once, and what is written down. -----

	public function test_a_save_from_an_older_list_is_refused(): void {
		$this->seed();
		$before = $this->state();
		$this->assertRefused( 409, 'stale_row', fn() => Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 3 ) + $this->fixture['requests']['reorder']['request'] ) );
		$this->assertRefused( 409, 'stale_row', fn() => Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 3 ) + $this->fixture['requests']['turnOff']['request'] ) );
		$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => 'fsm-turns-date-2', 'rowVersion' => 1, 'status' => 'scheduled' ) ) );
		$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::remove_date( 'fsm-turns-date-2', array( 'rowVersion' => 1 ) ) );
		// Someone else has already skipped or changed that date.
		$this->assertRefused( 409, 'stale_row', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => self::MEETING, 'date' => '2027-02-20', 'status' => 'cancelled' ) ) );
		self::assertSame( $before, $this->state() );
	}

	public function test_a_write_that_fails_leaves_nothing_half_done(): void {
		$this->seed();
		$this->longAgo();
		$before = $this->state();
		foreach ( array( '_group_turns', '_occurrences', '_audit_log' ) as $table ) {
			$this->db->failWritesTo = $table;
			try {
				Field_Service_Meetings::save_arrangement( $this->fixture['requests']['turnOff']['request'] );
				self::fail( 'A failed write was accepted: ' . $table );
			} catch ( RuntimeException ) {
				$this->db->failWritesTo = '';
				$this->db->last_error   = '';
			}
			self::assertSame( $before, $this->state(), $table );
		}
	}

	public function test_the_groups_of_a_new_list_are_locked_in_ascending_order_after_the_meeting(): void {
		$this->seed();
		$this->db->statements = array();
		Field_Service_Meetings::save_arrangement( $this->fixture['requests']['reorder']['request'] );
		$locks = array_values( array_filter( $this->db->statements, static fn( string $sql ): bool => str_contains( $sql, 'FOR UPDATE' ) ) );
		self::assertStringContainsString( 'wp_clm_field_service_meeting_arrangements', $locks[0] );
		$groups = array();
		foreach ( $locks as $sql ) {
			if ( 1 === preg_match( '/FROM wp_clm_groups WHERE id = (\d+)/', $sql, $match ) ) {
				$groups[] = (int) $match[1];
			}
		}
		self::assertSame( array( 1, 2, 3, 4 ), $groups );
	}

	public function test_the_audit_entries_say_what_changed_without_a_name(): void {
		$this->seed();
		$requests = $this->fixture['requests'];
		$created  = Field_Service_Meetings::save_arrangement( $requests['create']['request'] );
		self::assertSame( array( 'field_service_meeting.arrangement_create', $created['id'], array( 'kind' => 'weekly', 'group_count' => 4 ) ), $this->audit() );
		Field_Service_Meetings::save_arrangement( $requests['reorder']['request'] );
		self::assertSame( array( 'field_service_meeting.arrangement_update', self::MEETING, array( 'fromGroupId' => 0, 'kind' => 'weekly', 'group_count' => 4 ) ), $this->audit() );
		$skipped = Field_Service_Meetings::save_date( $requests['skipMissesTurn']['request'] );
		self::assertSame( array( 'field_service_meeting.date_create', $skipped['overrideId'], 'turn_missed' ), array( $this->audit()[0], $this->audit()[1], $this->audit()[2]['decision'] ) );
		Field_Service_Meetings::save_date( array( 'turnGroupId' => 2 ) + $requests['skipStoredDate']['request'] );
		self::assertSame( array( 'field_service_meeting.date_update', 'fsm-turns-date-1', 'turn_moves_on' ), array( $this->audit()[0], $this->audit()[1], $this->audit()[2]['decision'] ) );
		Field_Service_Meetings::save_date( array( 'rowVersion' => 2 ) + $requests['whoeversTurn']['request'] + array( 'status' => 'scheduled' ) );
		self::assertArrayNotHasKey( 'decision', $this->audit()[2] );
		Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 5 ) + $requests['turnOff']['request'] );
		self::assertArrayNotHasKey( 'group_count', $this->audit()[2] );
		self::assertStringNotContainsString( 'Group ', (string) wp_json_encode( $this->db->get_results( 'SELECT metadata FROM wp_clm_audit_log' ) ) );
		self::assertStringNotContainsString( 'Main Road', (string) wp_json_encode( $this->db->get_results( 'SELECT metadata FROM wp_clm_audit_log' ) ) );
	}

	// ----- Helpers. -----

	/** The stored state of the contract's example, in place of what was there. */
	private function seed(): void {
		foreach ( array( 'field_service_meeting_arrangements', 'field_service_meeting_occurrences', 'field_service_meeting_group_turns', 'congregation_events', 'audit_log' ) as $table ) {
			$this->db->query( 'DELETE FROM wp_clm_' . $table );
		}
		$this->cart( self::MEETING, array( 'group_id' => 0, 'group_turns_start_date' => '2027-01-16', 'row_version' => 4 ), array( 2, 3, 4, 1 ) );
		$this->storeDate( 'fsm-turns-date-1', '2027-01-23', array( 'group_id' => 4, 'details_changed' => 1 ) );
		$this->storeDate( 'fsm-turns-date-2', '2027-02-20', array( 'group_id' => 0, 'status' => 'cancelled', 'turn_moves_on' => 1, 'row_version' => 2 ) );
		$this->event( 'event-assembly', 'assembly', 'Assembly with Branch Representative', '2027-02-07', '2027-02-07' );
		$this->event( 'event-visit', 'circuit-visit', 'Circuit Visit Week', '2027-03-02', '2027-03-07' );
	}

	/**
	 * The same turns, stored since the week of Christmas and not moved on:
	 * Group 4 went on the 26th, the 2nd was skipped and Group 1 went on the 9th.
	 */
	private function longAgo(): void {
		$this->db->update( 'wp_clm_field_service_meeting_arrangements', array( 'group_turns_start_date' => '2026-12-26' ), array( 'id' => self::MEETING ) );
		$this->db->query( 'DELETE FROM wp_clm_field_service_meeting_group_turns' );
		$this->listGroups( self::MEETING, array( 4, 1, 2, 3 ) );
		$this->storeDate( 'long-ago', '2027-01-02', array( 'group_id' => 0, 'status' => 'cancelled', 'turn_moves_on' => 1 ) );
	}

	/**
	 * Store a weekly Cart Witnessing meeting on Saturdays at 09:00.
	 *
	 * @param array<string,mixed> $columns
	 * @param list<int>           $groups  The groups that take turns.
	 */
	private function cart( string $id, array $columns, array $groups = array() ): string {
		$this->db->insert(
			'wp_clm_field_service_meeting_arrangements',
			$columns + array(
				'id'             => $id,
				'weekday'        => 6,
				'meeting_type'   => 'cart_witnessing',
				'start_time'     => '09:00',
				'location_label' => 'Main Road shops',
				'created_at'     => self::STAMP,
				'updated_at'     => self::STAMP,
			)
		);
		$this->listGroups( $id, $groups );
		return $id;
	}

	/** @param list<int> $groups */
	private function listGroups( string $id, array $groups ): void {
		foreach ( $groups as $position => $group ) {
			$this->db->insert( 'wp_clm_field_service_meeting_group_turns', array( 'arrangement_id' => $id, 'position' => $position, 'group_id' => $group ) );
		}
	}

	/** @param array<string,mixed> $columns */
	private function storeDate( string $id, string $date, array $columns = array() ): void {
		$this->db->insert(
			'wp_clm_field_service_meeting_occurrences',
			$columns + array(
				'id'              => $id,
				'arrangement_id'  => self::MEETING,
				'occurrence_date' => $date,
				'meeting_type'    => 'cart_witnessing',
				'group_id'        => 0,
				'start_time'      => '09:00',
				'location_label'  => 'Main Road shops',
				'created_at'      => self::STAMP,
				'updated_at'      => self::STAMP,
			)
		);
	}

	/** @param array<string,mixed> $columns */
	private function event( string $id, string $type, string $label, string $from, string $to, array $columns = array() ): void {
		$this->db->insert(
			'wp_clm_congregation_events',
			$columns + array(
				'id'         => $id,
				'type'       => $type,
				'label'      => $label,
				'start_date' => $from,
				'end_date'   => $to,
				'created_at' => self::STAMP,
				'updated_at' => self::STAMP,
			)
		);
	}

	/** Who may change the groups themselves. */
	private function signInAsAdministrator(): void {
		$administrator       = $this->account( self::ADMINISTRATOR, Capabilities::ROLE_COORDINATOR );
		$administrator->caps = array( Capabilities::MANAGE_ACCESS => true ) + $administrator->caps;

		$administrator->allcaps                           = $administrator->caps;
		$GLOBALS['clm_test_users'][ self::ADMINISTRATOR ] = $administrator;
		foreach ( array( 1, 2, 3, 4 ) as $id ) {
			$this->looksAfter( self::ADMINISTRATOR, $id );
		}
		$this->signIn( self::ADMINISTRATOR );
		$GLOBALS['clm_test_session_token'] = 'group-turns-session';
	}

	/** Make a group inactive, on the Group form or with its Deactivate button. */
	private function switchOff( string $way, int $group ): void {
		if ( 'delete' === $way ) {
			Groups::delete( 'g' . $group );
		} else {
			Groups::update( 'g' . $group, array( 'active' => false ) );
		}
		self::assertSame( '0', (string) $this->db->get_var( "SELECT active FROM wp_clm_groups WHERE id = {$group}" ) );
	}

	/** A group that the Secretary looks after. */
	private function group( int $id, int $active = 1 ): void {
		$this->db->insert(
			'wp_clm_groups',
			array(
				'id'         => $id,
				'public_id'  => 'g' . $id,
				'label'      => 'Group ' . $id,
				'active'     => $active,
				'created_at' => self::STAMP,
				'updated_at' => self::STAMP,
			)
		);
		$this->looksAfter( self::SECRETARY, $id );
	}

	private function looksAfter( int $user, int $group ): void {
		$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => $user, 'group_id' => $group, 'created_at' => self::STAMP ) );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::role_defaults( $role ) as $capability ) {
			$caps[ $capability ] = true;
		}
		return new WP_User( $id, array( $role ), $caps + array( $role => true ) );
	}

	private function signIn( int $user ): void {
		$GLOBALS['clm_test_current_user_id'] = $user;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	/** @return array<string,mixed> The bundle as the contract asks for it. */
	private function bundle( ?string $from = null, ?string $to = null ): array {
		$query = $this->fixture['bundleQuery'];
		return Field_Service_Meetings::bundle( $from ?? $query['from'], $to ?? $query['to'], $query['wholeCongregation'], $query['monthly'], $query['groupTurns'] );
	}

	/**
	 * The contract's dates with these keys.
	 *
	 * @param list<string> $keys
	 * @return list<array<string,mixed>>
	 */
	private function datesOf( array $keys ): array {
		$dates = array_column( $this->fixture['arrangement']['groupTurns']['dates'], null, 'key' );
		return array_map( static fn( string $key ): array => $dates[ $key ], $keys );
	}

	/** @return array<string,int> Who goes on each of the next dates, or the dates of one group. */
	private function goes( ?int $group = null ): array {
		$goes = array_column( $this->bundle()['arrangements'][0]['groupTurns']['dates'], 'groupId', 'date' );
		return null === $group ? $goes : array_slice( array_filter( $goes, static fn( int $id ): bool => $id === $group ), 0, 4 );
	}

	/**
	 * @param array<string,mixed> $arrangement
	 * @return array{0:string,1:list<int>} The first turn and the groups in order.
	 */
	private function turnsOf( array $arrangement ): array {
		return array( $arrangement['groupTurns']['startDate'], array_column( $arrangement['groupTurns']['groups'], 'id' ) );
	}

	/**
	 * @param array<string,mixed> $date
	 * @return array{0:string,1:bool,2:list<string>}
	 */
	private function week( array $date ): array {
		return array( $date['groupTurn']['skipped'], $date['groupTurn']['specialWeek'], array_column( $date['groupTurn']['events'], 'label' ) );
	}

	/** @return list<string> A publisher's meetings, date and status. */
	private function overview( int $group ): array {
		return array_map( static fn( array $item ): string => $item['date'] . '|' . $item['status'], Field_Service_Meetings::overview_for_group( $group, substr( (string) $GLOBALS['clm_test_now'], 0, 10 ), 'p-' . $group ) );
	}

	/** @return array<string,string|null> */
	private function meeting( string $id = self::MEETING ): array {
		return (array) $this->db->get_row( "SELECT * FROM wp_clm_field_service_meeting_arrangements WHERE id = '{$id}'" );
	}

	/** @return array<string,string|null> */
	private function date( string $id ): array {
		return (array) $this->db->get_row( "SELECT * FROM wp_clm_field_service_meeting_occurrences WHERE id = '{$id}'" );
	}

	/** @return list<string|null> */
	private function storedList( string $id = self::MEETING ): array {
		return $this->db->get_col( "SELECT group_id FROM wp_clm_field_service_meeting_group_turns WHERE arrangement_id = '{$id}' ORDER BY position" );
	}

	/** @return array<string,string> Group, turn_moves_on and row version of each stored date of the meeting. */
	private function dateRows(): array {
		$rows = array();
		foreach ( $this->db->get_results( "SELECT * FROM wp_clm_field_service_meeting_occurrences WHERE arrangement_id = '" . self::MEETING . "' ORDER BY rowid" ) as $row ) {
			$rows[ (string) $row['id'] ] = $row['group_id'] . '|' . $row['turn_moves_on'] . '|' . $row['row_version'];
		}
		return $rows;
	}

	/**
	 * Everything stored for the meetings and the audit trail.
	 *
	 * @param list<string> $without
	 * @return array<string,mixed>
	 */
	private function state( array $without = array() ): array {
		$state = array();
		foreach ( array( 'arrangements' => 'field_service_meeting_arrangements', 'dates' => 'field_service_meeting_occurrences', 'group_turns' => 'field_service_meeting_group_turns', 'audit' => 'audit_log' ) as $name => $table ) {
			if ( ! in_array( $name, $without, true ) ) {
				$state[ $name ] = $this->db->get_results( 'SELECT * FROM wp_clm_' . $table . ' ORDER BY 1, 2' );
			}
		}
		return $state;
	}

	/** @return array{0:string,1:string,2:array<string,mixed>} The last audit entry. */
	private function audit(): array {
		$row = (array) $this->db->get_row( 'SELECT action_name, object_id, metadata FROM wp_clm_audit_log ORDER BY id DESC LIMIT 1' );
		return array( (string) $row['action_name'], (string) $row['object_id'], (array) json_decode( (string) $row['metadata'], true ) );
	}

	/** Move everything of one group to another as Groups::combine() does, and retire the first. */
	private function combine( int $source, int $target ): int {
		$moved = Db::transaction(
			static function () use ( $source, $target ): int {
				$people = array();
				return ( new ReflectionMethod( Groups::class, 'move_group_owned_records' ) )->invokeArgs( null, array( $source, $target, '2027-01-11 09:00:00', &$people ) )['fieldServiceMeetings'];
			}
		);
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => $source ) );
		return $moved;
	}

	/** The text of the schedule PDF from January 2027. */
	private function pdf( int $month, int $months ): string {
		$built = Field_Service_Meeting_Schedule_Export::build( $month, 2027, $months );
		return ( new Parser() )->parseContent( $built['bytes'] )->getText();
	}

	private function assertRefused( int $status, string $code, callable $callback, ?string $message = null, string $case = '' ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( array( $status, $code ), array( $error->status(), $error->error_code() ), $case . ' ' . $error->getMessage() );
			if ( null !== $message ) {
				self::assertSame( $message, $error->getMessage(), $case );
			}
			return;
		}
		self::fail( 'Expected ' . $code . ' ' . $case );
	}
}
