<?php
/**
 * One-off changes to who conducts a meeting for field service, and the
 * conductor's own "I can't make it" notice (plugin 0.1.312).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MeetingsWpdb.php';

final class FieldServiceConductorNoticesTest extends TestCase {
	private const COORDINATOR    = 711;
	private const GROUP_OVERSEER = 712;
	private const PARTIAL        = 713;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MeetingsWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb  = $GLOBALS['wpdb'];
		$this->originalNow   = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		// Monday 11 January 2027, the fixture's today.
		$GLOBALS['clm_test_now']          = '2027-01-11 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db                         = new MeetingsWpdb();
		$this->db->groups                 = array(
			1 => MeetingsWpdb::group( 1, 'Group 1' ),
			2 => MeetingsWpdb::group( 2, 'Group 2' ),
		);
		$this->db->participants           = array(
			'participant-elder-1'   => MeetingsWpdb::person( 'participant-elder-1', 'Alan', 'Elder', 1, array( 'is_elder' => 1 ) ),
			'participant-servant-2' => MeetingsWpdb::person( 'participant-servant-2', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) ),
			'participant-elder-3'   => MeetingsWpdb::person( 'participant-elder-3', 'Carl', 'Elder', 2, array( 'is_elder' => 1 ) ),
			'participant-elder-6'   => MeetingsWpdb::person( 'participant-elder-6', 'Finn', 'Elder', 2, array( 'is_elder' => 1 ) ),
			'participant-pub-5'     => MeetingsWpdb::person( 'participant-pub-5', 'Evan', 'Publisher', 1 ),
		);
		$this->db->userGroups             = array(
			self::COORDINATOR    => array( 1, 2 ),
			self::GROUP_OVERSEER => array( 1 ),
			self::PARTIAL        => array( 1 ),
		);
		$GLOBALS['wpdb']                  = $this->db;
		$this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->account( self::PARTIAL, Capabilities::ROLE_SERVICE_OVERSEER );
		$this->signIn( self::COORDINATOR );
		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	public function test_changing_the_overseer_of_one_date_never_moves_anyones_turn(): void {
		$case  = $this->fixture['changeOverseer'];
		$order = $case['order'];
		$this->saturday( array( 'conductorRotation' => $order['rotation'], 'rotationStartDate' => $order['rotationStartDate'] ) );
		$last = (string) end( $order['dates'] );
		self::assertSame( array_combine( $order['dates'], $order['before'] ), $this->conductors( $last ) );
		$rotation = $this->db->tables['field_service_meeting_rotations'];
		$weekly   = $this->db->tables['field_service_meeting_arrangements'];

		$changed = Field_Service_Meetings::save_date( $case['request'] );
		self::assertSame( array( '08:30', 'Kingdom Hall', 'Use the back entrance', 'Carl Elder', false ), array( $changed['startTime'], $changed['locationLabel'], $changed['locationNotes'], $changed['conductorName'], $changed['conductorFromRotation'] ) );
		self::assertSame( array_combine( $order['dates'], $order['after'] ), $this->conductors( $last ) );

		// A second choice for the same date, and one for the next brother's date.
		Field_Service_Meetings::save_date(
			array(
				'overrideId'             => $changed['overrideId'],
				'rowVersion'             => $changed['rowVersion'],
				'conductorParticipantId' => 'participant-elder-1',
			)
		);
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-30', 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame(
			array( 'participant-elder-1', 'participant-elder-1', 'participant-elder-3', 'participant-elder-1', 'participant-servant-2', 'participant-elder-6' ),
			array_values( $this->conductors( $last ) )
		);
		// The order itself is untouched, for months ahead too.
		self::assertSame( $rotation, $this->db->tables['field_service_meeting_rotations'] );
		self::assertSame( $weekly, $this->db->tables['field_service_meeting_arrangements'] );
		$later = array_values( $this->conductors( '2027-05-01', '2027-02-27' ) );
		self::assertSame( array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-6', 'participant-elder-1' ), array_slice( $later, 0, 4 ) );

		// Taking the change back gives the date to the brother whose turn it is.
		foreach ( $this->db->tables['field_service_meeting_occurrences'] as $row ) {
			Field_Service_Meetings::remove_date( (string) $row['id'], array( 'rowVersion' => (int) $row['row_version'] ) );
		}
		self::assertSame( array_combine( $order['dates'], $order['before'] ), $this->conductors( $last ) );
	}

	public function test_a_brother_who_does_not_take_turns_is_flagged_as_away_too(): void {
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-1' ) );
		$one_off = Field_Service_Meetings::save_date( array( 'date' => '2027-01-20', 'groupId' => 1, 'startTime' => '18:00', 'locationLabel' => 'Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		self::assertFalse( $one_off['conductorAway'] );
		$this->away( 'participant-elder-1', '2027-01-18', '2027-01-24' );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-30' )['meetings'], null, 'date' );
		self::assertSame(
			array(
				'2027-01-16' => false,
				'2027-01-20' => true,
				'2027-01-23' => true,
				'2027-01-30' => false,
			),
			array_map( static fn( array $meeting ): bool => $meeting['conductorAway'], $listed )
		);
		self::assertSame( 'participant-elder-1', $listed['2027-01-23']['conductorParticipantId'], 'He is flagged, not replaced.' );
		self::assertFalse( $listed['2027-01-23']['conductorFromRotation'] );

		// Publishers see no name, and he is offered no "I can't make it": the managers see it already.
		$items = array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-elder-1' ), null, 'date' );
		self::assertSame( array( 'Alan Elder', null, null ), array_column( $items, 'conductorName' ) );
		self::assertSame( array( 'fsm:fsm-arr-sat-1:2027-01-16', null, null ), array_column( $items, 'noticeTarget' ) );

		// The PDF leaves him out as the Overview does.
		$rows = array_column( Field_Service_Meetings::for_export( '2027-01-11', '2027-01-30' )['rows'], 'conductorName', 'date' );
		self::assertSame( array( 'Alan Elder', null, null, 'Alan Elder' ), array_values( $rows ) );

		// Another brother for that date, and the flag is gone.
		$changed = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( array( 'Carl Elder', false ), array( $changed['conductorName'], $changed['conductorAway'] ) );
	}

	public function test_the_overview_adds_the_meetings_a_brother_conducts_in_other_groups(): void {
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-3' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 3, 'startTime' => '09:00', 'locationLabel' => 'Group 2 place' ) );
		// Carl is in Group 2 and conducts Group 1's Saturday.
		$carl = Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'participant-elder-3' );
		self::assertSame( array( '2027-01-13', '2027-01-16', '2027-01-20', '2027-01-23' ), array_column( $carl, 'date' ) );
		self::assertSame( array( 'Group 2', 'Group 1', 'Group 2', 'Group 1' ), array_column( $carl, 'groupName' ) );
		self::assertSame( array( null, 'fsm:fsm-arr-sat-1:2027-01-16', null, 'fsm:fsm-arr-sat-1:2027-01-23' ), array_column( $carl, 'noticeTarget' ) );
		// Someone else in Group 2 sees that group's meetings alone, and nobody else gets a target.
		$finn = Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'participant-elder-6' );
		self::assertSame( array( 'Group 2', 'Group 2' ), array_column( $finn, 'groupName' ) );
		self::assertSame( array( null, null ), array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-pub-5' ), 'noticeTarget' ) );

		// A cancelled one stays listed, with nothing to tell anyone.
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		$carl = array_column( Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'participant-elder-3' ), null, 'date' );
		self::assertSame( array( 'cancelled', null ), array( $carl['2027-01-16']['status'], $carl['2027-01-16']['noticeTarget'] ) );

		// With more than the Overview holds, his own are kept and the order stays by date.
		foreach ( array( 1, 2, 4, 5 ) as $weekday ) {
			Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => $weekday, 'startTime' => '10:00', 'locationLabel' => 'Group 2 place' ) );
		}
		$carl  = Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'participant-elder-3' );
		$dates = array_column( $carl, 'date' );
		self::assertCount( Field_Service_Meetings::OVERVIEW_MAX_MEETINGS, $carl );
		self::assertContains( '2027-01-23', $dates );
		$sorted = $dates;
		sort( $sorted );
		self::assertSame( $sorted, $dates );
	}

	public function test_a_meeting_of_another_group_is_left_out_on_a_day_its_conductor_is_away(): void {
		// Carl is in Group 2. He conducts Group 1's Saturday and Group 2's Wednesday, and is away in the first week.
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-3' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 3, 'startTime' => '09:00', 'locationLabel' => 'Group 2 place', 'conductorParticipantId' => 'participant-elder-3' ) );
		$this->away( 'participant-elder-3', '2027-01-11', '2027-01-17' );
		$carl = Field_Service_Meetings::overview_for_group( 2, '2027-01-11', 'participant-elder-3' );
		self::assertSame(
			array(
				// His own group's meeting that week goes on without him, as everyone in the group sees it.
				array( '2027-01-13', 'Group 2', null, false, null ),
				array( '2027-01-20', 'Group 2', 'Carl Elder', true ),
				array( '2027-01-23', 'Group 1', 'Carl Elder', true ),
			),
			array_map(
				static fn( array $item ): array => array_merge( array( $item['date'], $item['groupName'], $item['conductorName'], $item['youConduct'] ), null === $item['noticeTarget'] ? array( null ) : array() ),
				$carl
			)
		);
		// Group 1 still sees its own Saturday, with nobody named.
		$evan = array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-pub-5' ), 'conductorName', 'date' );
		self::assertSame( array( '2027-01-16' => null, '2027-01-23' => 'Carl Elder' ), $evan );
	}

	public function test_a_meeting_that_has_started_offers_and_takes_no_notice_and_says_so_to_those_who_plan(): void {
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-1' ) );
		$target  = 'fsm:fsm-arr-sat-1:2027-01-16';
		$offered = static fn(): array => array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-16', 'participant-elder-1' ), 'noticeTarget', 'date' );
		$started = static fn(): array => array_column( Field_Service_Meetings::bundle( '2027-01-16', '2027-01-23' )['meetings'], 'started', 'date' );
		$send    = static fn(): array => Assignment_Notices::send( 'participant-elder-1', array( 'target' => $target, 'reason' => '' ) );
		// A minute before, his button still says whom to tell.
		$GLOBALS['clm_test_now'] = '2027-01-16 08:29:59';
		self::assertSame( array( $target, 'fsm:fsm-arr-sat-1:2027-01-23' ), array_values( $offered() ) );
		self::assertSame( array( false, false ), array_values( $started() ) );
		// From its start, by the site's clock, there is nothing left to tell anyone about it.
		$held = $this->fixture['changeOverseer']['held'];
		foreach ( array( '2027-01-16 08:30:00', $held['now'] ) as $now ) {
			$GLOBALS['clm_test_now'] = $now;
			$items                   = $offered();
			self::assertSame( array( '2027-01-16' => null, '2027-01-23' => 'fsm:fsm-arr-sat-1:2027-01-23' ), $items, $now );
			self::assertSame( $held['started'], $started(), $now );
			self::assertArrayNotHasKey( $target, Assignment_Notices::field_service_targets( Field_Service_Meetings::overview_for_group( 1, '2027-01-16', 'participant-elder-1' ) ) );
			$this->refused( 'notice_too_late', $send );
		}
		// It is still listed, as his.
		self::assertSame( array( true, true ), array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-16', 'participant-elder-1' ), 'youConduct' ) );
	}

	public function test_a_conductor_says_he_cant_make_it_and_stays_until_another_brother_is_chosen(): void {
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-1' ) );
		$case     = $this->fixture['cannotMakeIt'];
		$meetings = Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-elder-1' );
		self::assertSame( $case['noticeTargets']['fsm:fsm-arr-sat-1:2027-01-16'], Assignment_Notices::field_service_targets( $meetings )['fsm:fsm-arr-sat-1:2027-01-16'] );

		$own = Assignment_Notices::send( 'participant-elder-1', $case['request'] )['notices'];
		self::assertSame( array( array( $case['request']['target'], '2027-01-16', 'sent' ) ), array_map( static fn( array $notice ): array => array( $notice['target'], $notice['date'], $notice['status'] ), $own ) );
		$this->refused( 'notice_exists', static fn() => Assignment_Notices::send( 'participant-elder-1', $case['request'] ) );

		$open = $this->open();
		self::assertCount( 1, $open );
		self::assertSame( $case['publisherNotice'], array_intersect_key( $open[0], $case['publisherNotice'] ) );
		self::assertSame( 'participant-elder-1', $this->conductors( '2027-01-16' )['2027-01-16'], 'A notice takes nobody off a meeting.' );
		self::assertSame( array( $own[0]['id'] => true ), Assignment_Notices::open_held_by_id( array( $own[0]['id'] ) ) );

		// Another brother for that date hides it; giving the date back shows it again.
		$changed = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( array(), $this->open() );
		self::assertSame( array( $own[0]['id'] => false ), Assignment_Notices::open_held_by_id( array( $own[0]['id'] ) ) );
		Field_Service_Meetings::remove_date( (string) $changed['overrideId'], array( 'rowVersion' => 1 ) );
		self::assertCount( 1, $this->open() );
		// So does cancelling the date.
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertSame( array(), $this->open() );

		// Handled, it is history with its name, and without the reason.
		Assignment_Notices::mark_handled( $own[0]['id'], static fn( string $kind ): bool => 'field_service' === $kind );
		$handled = Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => true );
		self::assertSame( array( 'field_service', 'Field service meeting — Group 1, 08:30' ), array( $handled[0]['kind'], $handled[0]['part'] ) );
		self::assertArrayNotHasKey( 'reason', $handled[0] );
	}

	public function test_only_the_conductor_of_a_coming_meeting_can_send_one(): void {
		$this->saturday( array( 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-16' ) );
		$send = static fn( string $who, string $target ): array => Assignment_Notices::send( $who, array( 'target' => $target, 'reason' => '' ) );
		$this->refused( 'notice_part_not_found', static fn() => $send( 'participant-servant-2', 'fsm:fsm-arr-sat-1:2027-01-16' ) );
		$this->refused( 'notice_part_not_found', static fn() => $send( 'participant-pub-5', 'fsm:fsm-arr-sat-1:2027-01-23' ) );
		// Not a day it is held, a meeting that does not exist, a past day, and a day beyond the Overview.
		foreach ( array( 'fsm:fsm-arr-sat-1:2027-01-17', 'fsm:nothing:2027-01-16', 'fsm:fsm-arr-sat-1:2027-01-09', 'fsm:fsm-arr-sat-1:2027-01-30' ) as $target ) {
			$this->refused( 'notice_part_not_found', static fn() => $send( 'participant-elder-1', $target ) );
		}
		foreach ( array( 'fsm:fsm-arr-sat-1', 'fsm:fsm-arr-sat-1:2027-02-30', 'fsm:fsm-arr-sat-1:weekend', 'fsm::2027-01-16', 'fsm:a:2027-01-16 ' ) as $target ) {
			self::assertNull( Assignment_Notices::parse_target( $target ), $target );
		}
		// Ben's turn is the 23rd. Three days before is the last day; after that he tells them himself.
		$GLOBALS['clm_test_now'] = '2027-01-21 00:30:00';
		$this->refused( 'notice_too_late', static fn() => $send( 'participant-servant-2', 'fsm:fsm-arr-sat-1:2027-01-23' ) );
		$GLOBALS['clm_test_now'] = '2027-01-20 23:30:00';
		self::assertCount( 1, $send( 'participant-servant-2', 'fsm:fsm-arr-sat-1:2027-01-23' )['notices'] );
		// A cancelled meeting has nothing to tell.
		$GLOBALS['clm_test_now'] = '2027-01-11 09:00:00';
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		$this->refused( 'notice_part_cancelled', static fn() => $send( 'participant-elder-1', 'fsm:fsm-arr-sat-1:2027-01-16' ) );
	}

	public function test_a_one_off_moved_to_another_day_leaves_the_old_days_notice_behind(): void {
		$one_off = Field_Service_Meetings::save_date( array( 'date' => '2027-01-20', 'groupId' => 1, 'startTime' => '18:00', 'locationLabel' => 'Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		$target  = static fn( string $date ): string => 'fsm:' . $one_off['overrideId'] . ':' . $date;
		Assignment_Notices::send( 'participant-elder-1', array( 'target' => $target( '2027-01-20' ), 'reason' => '' ) );
		self::assertCount( 1, $this->open() );
		Field_Service_Meetings::save_date( array( 'overrideId' => $one_off['overrideId'], 'rowVersion' => 1, 'date' => '2027-01-22' ) );
		self::assertSame( array(), $this->open(), 'He never said he can’t make the new day.' );
		Assignment_Notices::send( 'participant-elder-1', array( 'target' => $target( '2027-01-22' ), 'reason' => '' ) );
		self::assertSame( array( $target( '2027-01-22' ) ), array_column( $this->open(), 'target' ) );
	}

	public function test_only_those_who_plan_every_groups_meetings_see_the_notices(): void {
		self::assertTrue( Assignment_Notices::current_user_manages( Assignment_Notices::FIELD_SERVICE ) );
		// A Group Overseer's account changes its own group's meetings, but is not shown the reason.
		$this->signIn( self::GROUP_OVERSEER );
		self::assertTrue( Access::permission( Capabilities::MANAGE_FIELD_SERVICE ) );
		self::assertFalse( Assignment_Notices::current_user_manages( Assignment_Notices::FIELD_SERVICE ) );
		self::assertFalse( Assignment_Notices::current_user_manages_any() );
		// Nor is a Service Overseer's account that was given one group only.
		$this->signIn( self::PARTIAL );
		self::assertFalse( Assignment_Notices::current_user_manages( Assignment_Notices::FIELD_SERVICE ) );

		// On a phone: the existing scope that changes the meetings, and no new one.
		$scopes = ( new ReflectionClassConstant( Mobile::class, 'NOTICE_KIND_SCOPES' ) )->getValue();
		self::assertSame( 'field-service:write', $scopes['field_service'] );
		$manages = new ReflectionMethod( Mobile::class, 'device_manages_notice_kind' );
		$phone   = array(
			'mode'   => 'admin',
			'scopes' => 'schedule:read field-service:read field-service:write',
		);
		self::assertFalse( $manages->invoke( null, $phone, 'field_service' ) );
		$this->signIn( self::COORDINATOR );
		self::assertTrue( $manages->invoke( null, $phone, 'field_service' ) );
		self::assertFalse( $manages->invoke( null, array( 'mode' => 'participant' ) + $phone, 'field_service' ) );
		self::assertFalse( $manages->invoke( null, array( 'scopes' => 'schedule:read field-service:read' ) + $phone, 'field_service' ) );
	}

	public function test_candidates_include_only_window_meeting_away_dates_and_no_raw_away_data(): void {
		$this->saturday( array( 'conductorParticipantId' => 'participant-elder-1' ) );
		// Ben Servant is away on 2027-01-16 (a meeting date) and on 2027-01-19 (not a meeting date), plus outside the window (2027-03-06).
		$this->db->participants['participant-servant-2']['away_periods'] = (string) wp_json_encode(
			array(
				array(
					'start' => '2027-01-16',
					'end'   => '2027-01-16',
					'days'  => 'both',
					'note'  => 'Private family trip',
				),
				array(
					'start' => '2027-01-19',
					'end'   => '2027-01-19',
					'days'  => 'both',
					'note'  => 'Midweek only',
				),
				array(
					'start' => '2027-03-06',
					'end'   => '2027-03-06',
					'days'  => 'both',
					'note'  => 'Outside window',
				),
			)
		);
		// Carl Elder is away on 2027-01-23 only.
		$this->away( 'participant-elder-3', '2027-01-23', '2027-01-23' );

		$bundle     = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' );
		$candidates = array_column( $bundle['candidates'], null, 'id' );
		self::assertSame( array( '2027-01-16' ), $candidates['participant-servant-2']['awayDates'] );
		self::assertSame( array( '2027-01-23' ), $candidates['participant-elder-3']['awayDates'] );
		self::assertSame( array(), $candidates['participant-elder-1']['awayDates'] );

		// Never expose raw away_periods, encrypted payload, or personal notes.
		foreach ( $bundle['candidates'] as $candidate ) {
			self::assertSame( array( 'id', 'displayName', 'groupId', 'appointment', 'awayDates' ), array_keys( $candidate ) );
		}
		$encoded = (string) wp_json_encode( $bundle['candidates'] );
		self::assertStringNotContainsString( 'Private family trip', $encoded );
		self::assertStringNotContainsString( 'away_periods', $encoded );
		self::assertStringNotContainsString( 'private_payload_encrypted', $encoded );
		self::assertStringNotContainsString( '2027-01-19', $encoded );
		self::assertStringNotContainsString( '2027-03-06', $encoded );

		// Authoritative server-side check still refuses an away conductor with 409 conductor_away.
		$this->refused(
			'conductor_away',
			static function (): void {
				Field_Service_Meetings::save_date(
					array(
						'arrangementId'          => 'fsm-arr-sat-1',
						'date'                   => '2027-01-16',
						'conductorParticipantId' => 'participant-servant-2',
					)
				);
			}
		);
	}

	/** Group 1's Saturday meeting, under the id the fixture calls it by. */
	private function saturday( array $who ): void {
		$saved = Field_Service_Meetings::save_arrangement(
			$who + array(
				'groupId'       => 1,
				'weekday'       => 6,
				'startTime'     => '08:30',
				'locationLabel' => 'Kingdom Hall',
			)
		);
		$from  = (string) $saved['id'];
		$rows  = &$this->db->tables;
		$row   = $rows['field_service_meeting_arrangements'][ $from ];
		unset( $rows['field_service_meeting_arrangements'][ $from ] );
		$rows['field_service_meeting_arrangements']['fsm-arr-sat-1'] = array( 'id' => 'fsm-arr-sat-1' ) + $row;
		foreach ( $rows['field_service_meeting_rotations'] as $key => $turn ) {
			unset( $rows['field_service_meeting_rotations'][ $key ] );
			$rows['field_service_meeting_rotations'][ 'fsm-arr-sat-1|' . $turn['position'] ] = array( 'arrangement_id' => 'fsm-arr-sat-1' ) + $turn;
		}
		// The details are encrypted for the row's id, so they are saved again under the new one.
		Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 1, 'zoomUrl' => null, 'locationNotes' => 'Use the back entrance' ) );
	}

	private function away( string $id, string $start, string $end ): void {
		$this->db->participants[ $id ]['away_periods'] = (string) wp_json_encode(
			array(
				array(
					'start' => $start,
					'end'   => $end,
					'days'  => 'both',
					'note'  => '',
				),
			)
		);
	}

	/** @return array<string,?string> Conductor by date. */
	private function conductors( string $to, string $from = '2027-01-11' ): array {
		return array_column( Field_Service_Meetings::bundle( $from, $to )['meetings'], 'conductorParticipantId', 'date' );
	}

	/** @return list<array<string,mixed>> */
	private function open(): array {
		return Assignment_Notices::open_for( array( Assignment_Notices::class, 'current_user_manages' ) );
	}

	private function account( int $id, string $role ): void {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::role_defaults( $role ) as $capability ) {
			$caps[ $capability ] = true;
		}
		$GLOBALS['clm_test_users'][ $id ] = new WP_User( $id, array( $role ), $caps + array( $role => true ) );
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function refused( string $code, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			return;
		}
		self::fail( 'Expected ' . $code );
	}
}
