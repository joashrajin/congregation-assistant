<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Away_Self_Service;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roles;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Domain\Weekend_Meetings;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Public_Talk_Schedule_Export;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The Watchtower conductor and the weekend programme of a circuit overseer's
 * visit, on the plugin's own tables and SQL (SqliteWpdb).
 *
 * Today is Thursday 10 January 2030; the weekend meetings are on Sundays.
 */
final class WatchtowerConductorsTest extends TestCase {
	private const COORDINATOR = 993001;
	private const GROUP       = 4;

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions', 'clm_test_options', 'clm_test_transients', 'clm_test_scheduled', 'clm_test_single_events', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_congregation_profile' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();
	/** @var list<string> Failures the plugin caught and only logged. */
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
		$GLOBALS['clm_test_now']          = '2030-01-10 12:00:00';
		$GLOBALS['clm_test_users']        = array();
		$this->addAccount( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'Cora Coordinator' );
		$this->forgetRequests();
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
		$this->addGroup( self::GROUP, 'Group 3' );
		foreach ( array( 'ray' => 'Regular', 'sam' => 'Substitute', 'carl' => 'Chairman' ) as $id => $last ) {
			$this->addPerson( 'p-' . $id, ucfirst( $id ), $last, array( 'is_elder' => 1, 'is_approved_sunday_chairman' => 1, 'is_approved_watchtower_reader' => 1 ) );
		}
		foreach ( array( 'rob' => 'Reader', 'dan' => 'Speaker' ) as $id => $last ) {
			$this->addPerson( 'p-' . $id, ucfirst( $id ), $last, array( 'is_ministerial_servant' => 1, 'is_approved_watchtower_reader' => 1 ) );
		}
		$this->addPerson( 'p-wanda', 'Wanda', 'Publisher', array( 'gender' => 'F' ) );
		// These months are published, so what is chosen by hand is seen and told at once; ScheduleDraftsTalksTest has the drafts.
		foreach ( array( '2030-01', '2030-02' ) as $month ) {
			$this->put( 'schedule_publications', array( 'kind' => Schedule_Drafts::PUBLIC_TALKS, 'month' => $month, 'published_at' => '2030-01-01 00:00:00' ) );
		}
		$this->signInToWordPress();
	}

	/** A push or an Inbox item that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forgetRequests();
	}

	// ----- The regular conductor. -----

	public function test_without_a_regular_conductor_there_are_none_anywhere(): void {
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl' ) );
		self::assertFalse( Watchtower_Conductors::enabled() );
		self::assertSame( array(), Watchtower_Conductors::for_dates( array( '2030-01-13', '2030-01-20' ) ) );
		self::assertSame( array( 'conductorsEnabled' => false, 'weekends' => array() ), Weekend_Meetings::console( null, null ) );
		self::assertSame( 'conductor_not_set', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', 'p-sam', null ) )->error_code() );
		self::assertSame( 'conductor_not_set', $this->refusal( static fn() => Watchtower_Conductors::candidates( '2030-01-13' ) )->error_code() );
		self::assertSame( array( 'participantId' => null, 'name' => null, 'enabled' => false, 'note' => null ), array_slice( Watchtower_Conductors::settings(), 0, 4 ) );
	}

	public function test_the_regular_conductor_stands_on_every_planned_weekend_by_himself(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-20' );
		// A weekend with nothing planned does not show a conductor alone.
		self::assertSame( array( '2030-01-20' ), array_column( Weekend_Meetings::between( '2030-01-10', '2030-03-01', true ), 'date' ) );
		$conductor = Weekend_Meetings::between( '2030-01-10', '2030-03-01', true )[0]['conductor'];
		self::assertSame( array( 'p-ray', 'Ray Regular', true, false, null ), array( $conductor['participantId'], $conductor['name'], $conductor['regular'], $conductor['needed'], $conductor['reason'] ) );
		// Publishers see his name and nothing else.
		self::assertSame( array( 'participantId' => 'p-ray', 'name' => 'Ray Regular' ), Weekend_Meetings::between( '2030-01-10', '2030-03-01', false )[0]['conductor'] );
		// Before the day he was chosen nobody conducted, as far as anybody knows.
		self::assertSame( array(), Watchtower_Conductors::for_dates( array( '2030-01-06' ) ) );
	}

	public function test_the_regular_conductor_must_be_an_active_elder(): void {
		$this->addPerson( 'p-gone', 'Gus', 'Gone', array( 'is_elder' => 1, 'leave_date' => '2030-01-05' ) );
		$this->addPerson( 'p-idle', 'Ian', 'Idle', array( 'is_elder' => 1, 'active' => 0 ) );
		self::assertSame( array( 'p-carl', 'p-ray', 'p-sam' ), array_column( Watchtower_Conductors::settings()['candidates'], 'id' ) );
		foreach ( array( 'p-rob', 'p-wanda', 'p-gone', 'p-idle', 'p-nobody' ) as $id ) {
			self::assertSame( 'conductor_ineligible', $this->refusal( fn() => $this->regular( $id ) )->error_code(), $id );
		}
		self::assertFalse( Watchtower_Conductors::enabled() );
	}

	public function test_a_new_regular_conductor_leaves_past_weekends_as_they_were_and_nobody_ends_them(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		$this->talk( '2030-01-20' );
		$this->today( '2030-01-14' );
		$this->regular( 'p-sam' );
		self::assertSame( array( '2030-01-13' => 'p-ray', '2030-01-20' => 'p-sam' ), $this->conductors( array( '2030-01-13', '2030-01-20' ) ) );
		self::assertSame( 'version_conflict', $this->refusal( static fn() => Watchtower_Conductors::save_regular( array( 'participantId' => 'p-carl', 'expectedParticipantId' => 'p-ray' ) ) )->error_code() );
		$this->regular( null );
		self::assertFalse( Watchtower_Conductors::enabled() );
		self::assertSame( array( '2030-01-13' => 'p-ray' ), $this->conductors( array( '2030-01-13', '2030-01-20' ) ) );
		// One row for one day, however often it changes.
		self::assertSame( '2', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_watchtower_conductors' ) );
	}

	public function test_a_regular_conductor_who_is_already_chairman_is_refused_until_the_weekends_may_need_one(): void {
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-ray' ) );
		$this->talk( '2030-01-20', array( 'chairmanParticipantId' => 'p-carl' ) );
		$refused = $this->refusal( fn() => $this->regular( 'p-ray' ) );
		self::assertSame( array( 409, 'conductor_is_chairman' ), array( $refused->status(), $refused->error_code() ) );
		self::assertStringContainsString( 'Ray Regular is already the weekend chairman or the Watchtower reader on Sunday 13 January 2030.', $refused->getMessage() );
		self::assertFalse( Watchtower_Conductors::enabled() );

		Watchtower_Conductors::save_regular( array( 'participantId' => 'p-ray', 'expectedParticipantId' => null, 'allowNeeded' => true ) );
		$found = Watchtower_Conductors::for_dates( array( '2030-01-13', '2030-01-20' ) );
		self::assertSame( array( null, true, 'Ray Regular is the weekend chairman on that date.' ), array( $found['2030-01-13']['participantId'], $found['2030-01-13']['needed'], $found['2030-01-13']['reason'] ) );
		self::assertSame( 'p-ray', $found['2030-01-20']['participantId'] );
	}

	// ----- Never blocked, shown as needed. -----

	public function test_an_absent_departed_or_former_elder_leaves_the_weekend_needing_a_conductor(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		$this->talk( '2030-01-20' );
		$reason = static fn(): ?string => Watchtower_Conductors::for_dates( array( '2030-01-20' ) )['2030-01-20']['reason'];

		$this->db->update( 'wp_clm_participants', array( 'away_periods' => '[{"start":"2030-01-18","end":"2030-01-22","days":"both","note":""}]' ), array( 'id' => 'p-ray' ) );
		self::assertSame( 'Ray Regular is away on that date.', $reason() );
		self::assertSame( 'p-ray', Watchtower_Conductors::for_dates( array( '2030-01-13' ) )['2030-01-13']['participantId'] );
		$this->db->update( 'wp_clm_participants', array( 'away_periods' => '[]', 'leave_date' => '2030-01-15' ), array( 'id' => 'p-ray' ) );
		self::assertSame( 'Ray Regular is not with the congregation on that date.', $reason() );
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => null, 'is_elder' => 0 ), array( 'id' => 'p-ray' ) );
		self::assertSame( 'Ray Regular is not an elder.', $reason() );
		self::assertSame( 'Ray Regular is not an elder.', Watchtower_Conductors::settings()['note'] );
		$this->db->update( 'wp_clm_participants', array( 'is_elder' => 1, 'active' => 0 ), array( 'id' => 'p-ray' ) );
		self::assertSame( 'Ray Regular is no longer active.', $reason() );
		$this->db->update( 'wp_clm_participants', array( 'active' => 1 ), array( 'id' => 'p-ray' ) );
		Watchtower_Conductors::release( 'p-ray' );
		self::assertSame( 'Nobody is chosen.', $reason() );
		self::assertTrue( Watchtower_Conductors::enabled() );

		// Publishers are never told that a part is open.
		self::assertSame( array(), Weekend_Meetings::between( '2030-01-10', '2030-01-31', false ) );
		// Another brother may still be chosen, and the talk may still be saved.
		Watchtower_Conductors::choose( '2030-01-20', 'p-sam', null );
		self::assertNull( $reason() );
		$talk = Public_Talks::update( $this->talkId( '2030-01-13' ), array( 'title' => 'Another title' ) );
		self::assertSame( 'Another title', $talk['title'] );
	}

	// ----- Never the chairman too. -----

	public function test_the_conductor_is_refused_as_chairman_and_the_chairman_as_conductor(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl' ) );
		$id = $this->talkId( '2030-01-13' );

		$refused = $this->refusal( static fn() => Public_Talks::update( $id, array( 'chairmanParticipantId' => 'p-ray' ) ) );
		self::assertSame( 'talk_assignment_conflict', $refused->error_code() );
		self::assertSame( 'Ray Regular conducts the Watchtower study on Sunday 13 January 2030, so he cannot also be the weekend chairman. Choose another chairman, or first choose another conductor for that weekend.', $refused->getMessage() );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( fn() => $this->talk( '2030-01-20', array( 'watchtowerReaderParticipantId' => 'p-ray' ) ) )->error_code() );

		$refused = $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', 'p-carl', null ) );
		self::assertSame( 'talk_assignment_conflict', $refused->error_code() );
		self::assertSame( 'Carl Chairman is the weekend chairman on Sunday 13 January 2030, so he cannot also conduct the Watchtower study. Choose another conductor, or first choose another chairman.', $refused->getMessage() );

		// Both at once: he becomes the chairman because somebody else conducts.
		Public_Talks::update( $id, array( 'chairmanParticipantId' => 'p-ray', 'conductorParticipantId' => 'p-sam' ) );
		self::assertSame( array( '2030-01-13' => 'p-sam' ), $this->conductors( array( '2030-01-13' ) ) );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Public_Talks::update( $id, array( 'conductorParticipantId' => null ) ) )->error_code() );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', null, null ) )->error_code() );
		Public_Talks::update( $id, array( 'chairmanParticipantId' => 'p-carl', 'conductorParticipantId' => null ) );
		self::assertSame( array( '2030-01-13' => 'p-ray' ), $this->conductors( array( '2030-01-13' ) ) );
	}

	public function test_moving_or_restoring_a_talk_does_not_put_the_conductor_in_the_chair(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl' ) );
		$id = $this->talkId( '2030-01-13' );
		Watchtower_Conductors::choose( '2030-01-20', 'p-carl', null );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Public_Talks::update( $id, array( 'date' => '2030-01-20' ) ) )->error_code() );
		Public_Talks::update( $id, array( 'status' => 'cancelled' ) );
		Watchtower_Conductors::choose( '2030-01-13', 'p-carl', null );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Public_Talks::update( $id, array( 'status' => 'planned' ) ) )->error_code() );
		// The conductor belongs to the weekend: a talk that moves away leaves him there.
		Public_Talks::update( $id, array( 'date' => '2030-01-27' ) );
		self::assertSame( 'p-carl', $this->conductors( array( '2030-01-13' ) )['2030-01-13'] );
	}

	// ----- Two brothers who are away. -----

	public function test_each_of_two_brothers_who_are_away_can_be_replaced_or_cleared_by_himself(): void {
		$speaks = array( 'isLocal' => true, 'speakerParticipantId' => 'p-dan' );
		$this->talk( '2030-01-13', $speaks + array( 'chairmanParticipantId' => 'p-carl', 'watchtowerReaderParticipantId' => 'p-rob' ) );
		$id     = $this->talkId( '2030-01-13' );
		$stored = $this->db->get_row( "SELECT * FROM wp_clm_public_talks WHERE id = '{$id}'", ARRAY_A );
		foreach ( array( 'p-carl', 'p-rob', 'p-dan' ) as $away ) {
			$this->awayOn( $away, '2030-01-13' );
		}
		$changes = array(
			array( 'chairmanParticipantId' => 'p-ray' ),
			array( 'chairmanParticipantId' => null ),
			array( 'watchtowerReaderParticipantId' => 'p-sam' ),
			array( 'watchtowerReaderParticipantId' => null ),
			array( 'speakerParticipantId' => 'p-ray' ),
			array( 'isLocal' => false, 'speakerName' => 'Vic Visitor' ),
		);
		foreach ( $changes as $change ) {
			$after = Public_Talks::update( $id, $change );
			foreach ( $change as $field => $value ) {
				self::assertSame( $value, $after[ $field ] );
			}
			$this->db->update( 'wp_clm_public_talks', $stored, array( 'id' => $id ) );
		}
	}

	public function test_whoever_gets_a_role_must_be_there_and_another_date_is_checked_for_everybody(): void {
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl', 'watchtowerReaderParticipantId' => 'p-rob' ) );
		$id = $this->talkId( '2030-01-13' );
		$this->awayOn( 'p-rob', '2030-01-13' );
		$this->awayOn( 'p-sam', '2030-01-13' );
		$this->awayOn( 'p-carl', '2030-01-20' );
		$refused = array(
			'Weekend meeting chairman must be an active, available approved elder or ministerial servant.' => array( array( 'chairmanParticipantId' => 'p-sam' ), array( 'date' => '2030-01-20' ) ),
			'Watchtower reader must be active, available, and approved for that assignment.' => array( array( 'watchtowerReaderParticipantId' => 'p-sam' ) ),
			// The reader has a part that day already, but not this one.
			'Local speaker must be an active, available elder or ministerial servant in an authorized group.' => array( array( 'isLocal' => true, 'speakerParticipantId' => 'p-sam' ), array( 'isLocal' => true, 'speakerParticipantId' => 'p-rob', 'watchtowerReaderParticipantId' => null ) ),
		);
		foreach ( $refused as $message => $changes ) {
			foreach ( $changes as $change ) {
				self::assertSame( $message, $this->refusal( static fn() => Public_Talks::update( $id, $change ) )->getMessage() );
			}
		}
		// Planned again after it was cancelled, everybody is checked.
		Public_Talks::update( $id, array( 'status' => 'cancelled' ) );
		self::assertSame( 'talk_assignee_ineligible', $this->refusal( static fn() => Public_Talks::update( $id, array( 'status' => 'planned' ) ) )->error_code() );
	}

	public function test_an_older_app_that_saves_a_talk_or_its_parts_leaves_the_conductor(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		Watchtower_Conductors::choose( '2030-01-13', 'p-sam', null );
		Public_Talks::update( $this->talkId( '2030-01-13' ), array( 'title' => 'New title', 'chairmanParticipantId' => 'p-carl', 'watchtowerReaderParticipantId' => 'p-rob' ) );
		self::assertSame( array( '2030-01-13' => 'p-sam' ), $this->conductors( array( '2030-01-13' ) ) );
	}

	public function test_a_week_choice_needs_the_version_seen_and_an_elder_who_is_there(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl' ) );
		$choices = Watchtower_Conductors::candidates( '2030-01-13' );
		self::assertSame( 'Ray Regular', $choices['regularName'] );
		self::assertSame( array( 'p-carl' => 'chairman', 'p-ray' => null, 'p-sam' => null ), array_column( $choices['candidates'], 'duty', 'id' ) );
		$first = Watchtower_Conductors::choose( '2030-01-13', 'p-sam', $choices['conductor']['version'] );
		self::assertSame( array( 'p-sam', false ), array( $first['participantId'], $first['regular'] ) );
		self::assertSame( 'version_conflict', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', null, $choices['conductor']['version'] ) )->error_code() );
		self::assertSame( 'talk_assignee_ineligible', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', 'p-rob', null ) )->error_code() );
		self::assertSame( 'conductor_date_past', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-06', 'p-sam', null ) )->error_code() );
		self::assertSame( 'conductor_no_meeting', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-14', 'p-sam', null ) )->error_code() );
		// Choosing the regular conductor by name is the same as choosing nobody else.
		self::assertTrue( Watchtower_Conductors::choose( '2030-01-13', 'p-ray', null )['regular'] );
		self::assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM wp_clm_watchtower_conductors WHERE kind = 'week'" ) );
	}

	public function test_the_brothers_a_change_is_about_are_told(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		$this->db->query( 'DELETE FROM wp_clm_notifications' );
		Watchtower_Conductors::choose( '2030-01-13', 'p-sam', null );
		self::assertSame( array( 'p-ray' => 'assignment_removed', 'p-sam' => 'assignment_assigned' ), $this->told() );
	}

	// ----- Other places that know the reader. -----

	public function test_he_has_no_support_duty_that_weekend_and_auto_fill_does_not_make_him_chairman(): void {
		$this->regular( 'p-ray' );
		$this->week( 'w2', 'JANUARY 7-13' );
		$conducts = new ReflectionMethod( Support_Roster::class, 'conducts_watchtower' );
		$week     = $this->db->get_row( "SELECT * FROM wp_clm_meeting_weeks WHERE id = 'w2'" );
		self::assertTrue( $conducts->invoke( null, 'p-ray', $week ) );
		self::assertFalse( $conducts->invoke( null, 'p-sam', $week ) );
		$candidates = Public_Talks::assignment_candidates( '2030-01-13' );
		self::assertSame( array( 'p-ray' ), array_column( array_filter( $candidates['sundayChairmen'], static fn( array $row ): bool => $row['conductsWatchtower'] ), 'id' ) );
	}

	public function test_deleting_him_never_stops_and_a_substitute_may_leave_too(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		Watchtower_Conductors::choose( '2030-01-13', 'p-sam', null );
		Watchtower_Conductors::release( 'p-sam' );
		$now = Watchtower_Conductors::for_dates( array( '2030-01-13' ) )['2030-01-13'];
		self::assertTrue( $now['needed'] );
		self::assertSame( 'p-ray', Watchtower_Conductors::choose( '2030-01-13', null, $now['version'] )['participantId'] );
	}

	public function test_he_can_say_that_he_cannot_conduct_and_only_he(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-20' );
		Assignment_Notices::send( 'p-ray', array( 'target' => 'talk:2030-01-20:watchtower_conductor', 'reason' => 'Night shift' ) );
		$open = Assignment_Notices::open_for( static fn(): bool => true );
		self::assertCount( 1, $open );
		self::assertSame( array( 'talk:2030-01-20:watchtower_conductor', '2030-01-20', 'Ray Regular' ), array( $open[0]['target'], $open[0]['date'], $open[0]['participantName'] ) );
		self::assertSame( 'notice_part_not_found', $this->refusal( static fn() => Assignment_Notices::send( 'p-sam', array( 'target' => 'talk:2030-01-20:watchtower_conductor', 'reason' => '' ) ) )->error_code() );
		// Once somebody else conducts, nothing is open any more.
		Watchtower_Conductors::choose( '2030-01-20', 'p-sam', null );
		self::assertSame( array(), Assignment_Notices::open_for( static fn(): bool => true ) );
	}

	public function test_the_day_before_he_is_reminded_but_not_of_a_cancelled_weekend(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl', 'watchtowerReaderParticipantId' => 'p-rob' ) );
		$due = static function (): array {
			$ids = array_keys( ( new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, '2030-01-12', '2030-01-13' ) );
			sort( $ids );
			return $ids;
		};
		self::assertSame( array( 'p-carl', 'p-ray', 'p-rob' ), $due() );
		$this->event( 'assembly', '2030-01-12', '2030-01-13', array( 'cancels_weekend' => 1 ) );
		self::assertSame( array(), $due() );
		self::assertSame( array(), Weekend_Meetings::between( '2030-01-10', '2030-01-14', true ) );
		self::assertSame( 'conductor_no_meeting', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-01-13', 'p-sam', null ) )->error_code() );
	}

	public function test_an_import_does_not_make_the_conductor_the_chairman(): void {
		$this->regular( 'p-ray' );
		$preview = Public_Talk_Import::handle( array( 'csv' => "type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\nvisiting,2030-01-13,Vic Visitor,Hollybank,,Walk With God,,,Ray Regular,\n" ) );
		self::assertStringContainsString( 'already conducts the Watchtower study', (string) wp_json_encode( $preview, JSON_UNESCAPED_UNICODE ) );
	}

	// ----- The weekend of a circuit overseer's visit. -----

	public function test_a_visit_has_its_programme_and_titles_are_announced_later(): void {
		$this->regular( 'p-ray' );
		$event = Events::create( array( 'type' => 'circuit-visit', 'label' => 'Visit', 'startDate' => '2030-01-15', 'endDate' => '2030-01-20', 'circuitOverseerName' => 'Cole Overseer', 'concludingTalkTitle' => '  Keep   on the Watch ', 'weekendClosingSongNumber' => 54 ) );
		self::assertSame( array( null, 'Keep on the Watch', 54 ), array( $event['publicTalkTitle'], $event['concludingTalkTitle'], $event['weekendClosingSongNumber'] ) );
		$weekend = Weekend_Meetings::between( '2030-01-10', '2030-01-31', false );
		self::assertSame(
			array(
				array(
					'date'         => '2030-01-20',
					'circuitVisit' => array(
						'eventId'             => $event['id'],
						'label'               => 'Visit',
						'overseerName'        => 'Cole Overseer',
						'publicTalkTitle'     => null,
						'concludingTalkTitle' => 'Keep on the Watch',
						'closingSongNumber'   => 54,
						'watchtowerMinutes'   => 30,
						'talkId'              => null,
					),
					// The regular conductor still conducts, for 30 minutes.
					'conductor'    => array( 'participantId' => 'p-ray', 'name' => 'Ray Regular' ),
				),
			),
			$weekend
		);
		$changed = Events::update( $event['id'], array( 'publicTalkTitle' => 'Is There Life After Death?' ) );
		self::assertSame( array( 'Is There Life After Death?', 'Keep on the Watch', 54 ), array( $changed['publicTalkTitle'], $changed['concludingTalkTitle'], $changed['weekendClosingSongNumber'] ) );
		// Another kind of event has no such programme.
		$other = Events::update( $event['id'], array( 'type' => 'other' ) );
		self::assertSame( array( null, null, null ), array( $other['publicTalkTitle'], $other['concludingTalkTitle'], $other['weekendClosingSongNumber'] ) );
	}

	public function test_a_talk_on_that_weekend_is_kept_with_a_warning_and_its_speaker_is_not_reminded(): void {
		$this->talk( '2030-01-13', array( 'isLocal' => true, 'speakerParticipantId' => 'p-dan', 'chairmanParticipantId' => 'p-carl' ) );
		$id    = $this->talkId( '2030-01-13' );
		$event = Events::create( array( 'type' => 'circuit-visit', 'label' => 'Visit', 'startDate' => '2030-01-08', 'endDate' => '2030-01-13', 'circuitOverseerName' => 'Cole Overseer' ) );
		self::assertSame( 'A public talk is planned for Sunday 13 January 2030. The circuit overseer gives the talk that weekend, so move the planned talk to another date. Its chairman and reader move with it, so choose them again for the visit weekend.', $event['talkNotice'] );
		$listed = array_column( Public_Talks::list(), null, 'id' )[ $id ];
		self::assertSame( array( 'planned', false, true ), array( $listed['status'], $listed['weekendCancelled'], $listed['displacedByVisit'] ) );
		self::assertSame( array( '2030-01-13' => 'speaker' ), Weekend_Meetings::parts_not_held( array( '2030-01-13', '2030-01-20' ) ) );
		self::assertSame( array( 'p-carl' ), array_keys( ( new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, '2030-01-12', '2030-01-13' ) ) );
		// Moving it is enough: the warning is gone, and the speaker has his part again.
		Public_Talks::update( $id, array( 'date' => '2030-01-20' ) );
		self::assertFalse( array_column( Public_Talks::list(), null, 'id' )[ $id ]['displacedByVisit'] );
	}

	public function test_a_talk_with_the_circuit_overseer_as_its_speaker_is_his_talk(): void {
		$this->talk( '2030-01-13', array( 'isLocal' => false, 'speakerName' => 'cole  overseer', 'speakerCongregation' => 'Circuit', 'title' => 'Walk With God', 'chairmanParticipantId' => 'p-carl' ) );
		$event = Events::create( array( 'type' => 'circuit-visit', 'label' => 'Visit', 'startDate' => '2030-01-08', 'endDate' => '2030-01-13', 'circuitOverseerName' => 'Cole Overseer' ) );
		self::assertArrayNotHasKey( 'talkNotice', $event );
		$id    = $this->talkId( '2030-01-13' );
		$visit = Weekend_Meetings::visits( array( '2030-01-13' ) )['2030-01-13'];
		self::assertSame( array( $id, 'Walk With God' ), array( $visit['talkId'], $visit['publicTalkTitle'] ) );
		self::assertSame( array(), Weekend_Meetings::parts_not_held( array( '2030-01-13' ) ) );
		self::assertFalse( Public_Talks::list()[0]['displacedByVisit'] );
	}

	public function test_his_talk_is_known_by_the_events_name_the_settings_or_the_words_circuit_overseer(): void {
		$own = function ( string $speaker, ?string $event_name, string $settings = '' ): bool {
			foreach ( array( 'public_talks', 'congregation_events' ) as $table ) {
				$this->db->query( 'DELETE FROM wp_clm_' . $table );
			}
			$GLOBALS['clm_test_congregation_profile'] = array( 'circuitOverseerName' => $settings );
			Congregation_Profile::reset();
			$this->talk( '2030-01-13', array( 'speakerName' => $speaker ) );
			$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => $event_name ) );
			return null !== Weekend_Meetings::visits( array( '2030-01-13' ) )['2030-01-13']['talkId'];
		};
		self::assertTrue( $own( 'Circuit overseer', null ) );
		self::assertTrue( $own( 'the circuit  OVERSEER', 'Cole Overseer' ) );
		self::assertTrue( $own( 'Cole Overseer', null, 'Cole Overseer' ) );
		// The event's own name counts, not the older one in Settings, and nothing that is only alike.
		self::assertFalse( $own( 'Cole Overseer', 'Nat New', 'Cole Overseer' ) );
		self::assertFalse( $own( 'C. Overseer', 'Cole Overseer' ) );
		self::assertFalse( $own( 'Vic Visitor', null ) );
		// Settings only recognise him: the programme still says that no name was typed.
		$own( 'Cole Overseer', null, 'Cole Overseer' );
		self::assertNull( Weekend_Meetings::visits( array( '2030-01-13' ) )['2030-01-13']['overseerName'] );
	}

	public function test_a_weekend_that_is_over_keeps_what_was_true_that_day(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13' );
		$this->talk( '2030-01-20' );
		$this->talk( '2030-01-27' );
		$this->db->update( 'wp_clm_participants', array( 'away_periods' => '[{"start":"2030-01-11","end":"2030-01-14","days":"both","note":""}]', 'leave_date' => '2030-01-22' ), array( 'id' => 'p-ray' ) );
		$this->today( '2030-02-01' );
		$this->db->update( 'wp_clm_participants', array( 'is_elder' => 0, 'active' => 0 ), array( 'id' => 'p-ray' ) );
		// Away on the 13th and gone on the 27th; on the 20th he conducted, whatever he is now.
		self::assertSame( array( '2030-01-20' => 'p-ray' ), $this->conductors( array( '2030-01-13', '2030-01-20', '2030-01-27' ) ) );
	}

	public function test_a_regular_conductor_on_the_support_roster_is_saved_with_a_note(): void {
		$this->week( 'w1', 'JANUARY 7-13' );
		$this->week( 'w2', 'JANUARY 14-20' );
		$role = array_key_first( array_filter( Support_Roles::all(), static fn( array $definition ): bool => 'midweek' !== $definition['meetingScope'] ) );
		$this->put( 'support_assignments', array( 'id' => 's1', 'meeting_week_id' => 'w1', 'role' => $role, 'participant_id' => 'p-ray' ) );
		$this->put( 'support_assignments', array( 'id' => 's2', 'meeting_week_id' => 'w2', 'role' => $role, 'participant_id' => 'p-sam' ) );
		$saved = Watchtower_Conductors::save_regular( array( 'participantId' => 'p-ray', 'expectedParticipantId' => null ) );
		self::assertSame( 'p-ray', $saved['participantId'] );
		self::assertSame( 'Ray Regular is also on the support roster on Sunday 13 January 2030. Change the support roster if he should not do both.', $saved['supportNote'] );
		self::assertArrayNotHasKey( 'supportNote', Watchtower_Conductors::save_regular( array( 'participantId' => 'p-carl', 'expectedParticipantId' => 'p-ray' ) ) );
		self::assertArrayNotHasKey( 'supportNote', Watchtower_Conductors::save_regular( array( 'participantId' => null, 'expectedParticipantId' => 'p-carl' ) ) );
	}

	public function test_moving_a_meeting_week_does_not_give_the_conductor_a_support_duty(): void {
		$this->regular( 'p-ray' );
		$role  = array_key_first( array_filter( Support_Roles::all(), static fn( array $definition ): bool => 'midweek' !== $definition['meetingScope'] ) );
		$check = new ReflectionMethod( Schedule::class, 'assert_support_public_talk_compatible' );
		$rows  = static fn( string $id ): array => array( array( 'meeting_week_id' => 'w1', 'role' => $role, 'participant_id' => $id ) );
		$check->invoke( null, 'w1', '2030-01-20', $rows( 'p-sam' ) );
		$refused = $this->refusal( static fn() => $check->invoke( null, 'w1', '2030-01-20', $rows( 'p-ray' ) ) );
		self::assertSame( 'public_talk_conflict', $refused->error_code() );
		self::assertStringContainsString( 'Watchtower conductor', $refused->getMessage() );
		// Nobody conducts when the weekend meeting is cancelled.
		$this->event( 'assembly', '2030-01-20', '2030-01-20', array( 'cancels_weekend' => 1 ) );
		$check->invoke( null, 'w1', '2030-01-20', $rows( 'p-ray' ) );
	}

	public function test_the_conductor_may_give_the_local_talk_and_both_choosers_say_so(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'isLocal' => true, 'speakerParticipantId' => 'p-ray' ) );
		self::assertSame( array( '2030-01-13' => 'p-ray' ), $this->conductors( array( '2030-01-13' ) ) );
		$choices = array_column( Watchtower_Conductors::candidates( '2030-01-13' )['candidates'], null, 'id' );
		self::assertSame( array( null, true, false ), array( $choices['p-ray']['duty'], $choices['p-ray']['givesPublicTalk'], $choices['p-sam']['givesPublicTalk'] ) );
		$speakers = array_column( Public_Talks::assignment_candidates( '2030-01-20' )['localSpeakers'], 'alsoConductsWatchtower', 'id' );
		self::assertSame( array( true, false ), array( $speakers['p-ray'], $speakers['p-sam'] ) );
		// Published apps take conductsWatchtower for "cannot be chosen".
		self::assertArrayNotHasKey( 'conductsWatchtower', Public_Talks::assignment_candidates( '2030-01-20' )['localSpeakers'][0] );
		// On a visit weekend the circuit overseer speaks, not he.
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		self::assertFalse( array_column( Watchtower_Conductors::candidates( '2030-01-13' )['candidates'], null, 'id' )['p-ray']['givesPublicTalk'] );
	}

	public function test_auto_fill_says_when_the_speaker_also_conducts(): void {
		$context = array(
			'today' => '2030-01-10', 'dates' => array( '2030-01-13' ), 'repeatWeeks' => 26, 'replaceUnlocked' => false, 'talks' => array(), 'away' => array(),
			'speakers' => array( array( 'id' => 'p-ray', 'name' => 'Ray Regular', 'outlineNumbers' => array( 8 ), 'unavailable' => array() ) ),
			'outlines' => array( 8 => array( 'id' => 'o-8', 'number' => 8, 'title' => 'Outline eight' ) ),
		);
		self::assertNull( Public_Talk_Autofill::propose( $context )['proposals'][0]['note'] );
		$note = Public_Talk_Autofill::propose( $context + array( 'conductors' => array( '2030-01-13' => 'p-ray' ) ) )['proposals'][0]['note'];
		self::assertSame( 'Also conducts the Watchtower study that day. You may want another conductor.', $note );
	}

	public function test_beside_his_own_talk_one_to_move_does_not_show_him_twice(): void {
		$this->talk( '2030-01-13', array( 'title' => 'To be moved', 'chairmanParticipantId' => 'p-carl', 'watchtowerReaderParticipantId' => 'p-rob' ) );
		$this->talk( '2030-01-13', array( 'title' => 'Walk With God', 'speakerName' => 'Cole Overseer', 'chairmanParticipantId' => 'p-sam' ) );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$schedule = new ReflectionMethod( Mobile::class, 'public_talk_schedule' );
		$seen     = $schedule->invoke( null, '2030-01-10', '2030-01-20', false );
		self::assertSame( array( 'Sam Substitute' ), array_column( $seen, 'chairmanName' ) );
		self::assertSame( array( 'Walk With God' ), array_column( $schedule->invoke( null, '2030-01-10', '2030-01-20', true, null, true ), 'title' ) );
		self::assertCount( 2, $schedule->invoke( null, '2030-01-10', '2030-01-20', true ) );
		$row = Public_Talk_Schedule_Export::rows( '2030-01-13', '2030-01-13', 'sunday', Public_Talks::list(), array(), array_column( Weekend_Meetings::between( '2030-01-13', '2030-01-13', true ), null, 'date' ) )[0];
		// His own talk's chairman; the other talk only fills the empty reader.
		self::assertSame( array( 'Sam Substitute', 'Rob Reader' ), array_slice( $row['cells'], 4, 2 ) );
	}

	public function test_nobody_hosts_on_the_circuit_overseers_talk_for_a_speaker_who_has_to_move(): void {
		$this->talk( '2030-01-13' );
		$this->db->insert( 'wp_clm_public_talk_hosts', array( 'talk_id' => $this->talkId( '2030-01-13' ), 'participant_id' => 'p-sam', 'created_at' => '2030-01-01 00:00:00' ) );
		$this->on( 'p-sam' );
		$hospitality = static fn(): array => Mobile::schedule( '2030-01-10', '2030-01-20' )['publicTalks'][0]['hospitality'];
		self::assertSame( array( 'canOffer' => false, 'arranged' => true, 'mine' => true ), array_merge( $hospitality(), array( 'canOffer' => false ) ) );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$none = array( 'canOffer' => false, 'arranged' => false, 'mine' => false );
		self::assertSame( $none, $hospitality() );
		self::assertSame( $none, Mobile::self_assignments( '2030-01-10', '2030-01-31' )['nextPublicTalk']['hospitality'] );
	}

	/** The circuit overseer's own talk is there already, and the one planned before it has not been moved yet. */
	public function test_beside_his_own_talk_the_other_speaker_and_host_have_nothing_to_do(): void {
		$this->talk( '2030-01-13', array( 'title' => 'Local', 'isLocal' => true, 'speakerParticipantId' => 'p-dan', 'chairmanParticipantId' => 'p-carl', 'status' => 'confirmed' ) );
		$this->talk( '2030-01-13', array( 'title' => 'Visiting' ) );
		$this->talk( '2030-01-13', array( 'title' => 'His own', 'speakerName' => 'Circuit overseer' ) );
		$id = array_column( Public_Talks::list(), 'id', 'title' );
		$this->db->insert( 'wp_clm_public_talk_hosts', array( 'talk_id' => $id['Visiting'], 'participant_id' => 'p-sam', 'created_at' => '2030-01-01 00:00:00' ) );
		$email = static fn(): ?array => ( new ReflectionMethod( Jobs::class, 'current_due_talk' ) )->invoke( null, 'wp_clm_public_talks', $id['Local'], array( '1d' => '2030-01-13', '7d' => '2030-01-19' ), array( 'start' => '2030-01-10 00:00:00', 'end' => '2030-01-10 23:59:59' ) );
		self::assertNotNull( $email() );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer' ) );

		// The date itself has a talk that is held; two of its talks are not.
		self::assertSame( array(), Weekend_Meetings::parts_not_held( array( '2030-01-13' ) ) );
		$rows     = static fn( string ...$titles ): array => array_map( static fn( string $title ): array => array( 'id' => $id[ $title ], 'date' => '2030-01-13' ), $titles );
		$not_held = Weekend_Meetings::talks_not_held( $rows( 'Local', 'Visiting', 'His own' ) );
		self::assertEquals( array( $id['Local'] => 'speaker', $id['Visiting'] => 'speaker' ), $not_held );

		$due = static fn(): array => array_keys( ( new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, '2030-01-12', '2030-01-13' ) );
		self::assertSame( array( 'p-carl' ), $due() );
		self::assertNull( $email() );
		self::assertSame( array(), Away_Self_Service::clashes( 'p-dan', '2030-01-12', '2030-01-14', 'both' ) );
		self::assertSame( array(), Away_Self_Service::clashes( 'p-sam', '2030-01-12', '2030-01-14', 'both' ) );
		$cannot = $this->refusal( static fn() => ( new ReflectionMethod( Assignment_Notices::class, 'own_part' ) )->invoke( null, 'p-dan', array( 'kind' => 'talk', 'assignmentId' => $id['Local'], 'occurrence' => 'speaker' ) ) );
		self::assertSame( 'notice_part_cancelled', $cannot->error_code() );

		// Saving the visit still says which talk has to be moved, and nobody is asked to choose the people twice.
		self::assertSame(
			'A public talk is planned for Sunday 13 January 2030. The circuit overseer gives the talk that weekend, so move the planned talk to another date. Its chairman and reader move with it.',
			Events::update( 'event-2030-01-08', array( 'label' => 'Visit' ) )['talkNotice']
		);

		// His own talk may have a host, the other visiting speaker's may not.
		self::assertSame( 'hospitality_unavailable', $this->refusal( static fn() => Public_Talk_Hospitality::assign( $id['Visiting'], 'p-rob' ) )->error_code() );
		$offers = array_map( static fn( array $state ): bool => $state['canOffer'], Public_Talk_Hospitality::states( array_map( static fn( array $row ): array => $row + array( 'isLocal' => false, 'status' => 'planned' ), $rows( 'Visiting', 'His own' ) ), 'p-rob', false ) );
		self::assertSame( array( false, true ), array_values( $offers ) );
		Public_Talk_Hospitality::assign( $id['His own'], 'p-rob' );
		self::assertSame( array( 'p-carl', 'p-rob' ), $due() );

		// News of the other speaker's part waits until the visit is gone.
		$this->db->query( 'DELETE FROM wp_clm_notifications' );
		Public_Talks::update( $id['Local'], array( 'speakerParticipantId' => 'p-ray' ) );
		self::assertSame( array( 'p-dan' => 'assignment_removed' ), $this->told() );
		$this->db->query( 'DELETE FROM wp_clm_notifications' );
		Events::delete( 'event-2030-01-08' );
		self::assertSame( array( 'p-ray' => 'assignment_assigned', 'p-sam' => 'assignment_assigned' ), $this->told() );
	}

	public function test_his_host_and_the_outline_history_read_special_events(): void {
		$outline = Public_Talk_Outlines::create_outline( array( 'number' => 901, 'title' => 'An outline' ) );
		$this->talk( '2030-01-13', array( 'title' => 'Old title', 'outlineId' => $outline['id'], 'speakerName' => 'Circuit overseer', 'chairmanParticipantId' => 'p-carl' ) );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer', 'public_talk_title' => 'New title' ) );
		Public_Talk_Hospitality::assign( $this->talkId( '2030-01-13' ), 'p-rob' );
		$user = $GLOBALS['clm_test_current_user_id'];
		foreach ( array( 'p-carl' => 'chairman', 'p-rob' => 'hospitality_host' ) as $person => $role ) {
			$this->on( $person );
			$mine = Mobile::self_assignments( '2030-01-10', '2030-01-31' )['publicTalkAssignments'];
			self::assertSame( array( array( $role, 'New title' ) ), array_map( static fn( array $talk ): array => array( $talk['role'], $talk['title'] ), $mine ) );
		}
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$GLOBALS['clm_test_current_user_id'] = $user;
		$this->today( '2030-02-01' );
		$listed = array_column( Public_Talk_Outlines::list_outlines_with_uses(), null, 'number' );
		self::assertSame( array( 'Cole Overseer' ), array_column( $listed[901]['uses'], 'speakerName' ) );
	}

	public function test_a_talk_typed_by_hand_that_is_no_longer_recognised_says_what_to_do(): void {
		$this->talk( '2030-01-13', array( 'speakerName' => 'Cole Overseer' ) );
		$event = Events::create( array( 'type' => 'circuit-visit', 'label' => 'Visit', 'startDate' => '2030-01-08', 'endDate' => '2030-01-13', 'circuitOverseerName' => 'Cole Overseer' ) );
		self::assertArrayNotHasKey( 'talkNotice', $event );
		$notice = Events::update( $event['id'], array( 'circuitOverseerName' => 'Nat New' ) )['talkNotice'];
		self::assertStringEndsWith( 'choose them again for the visit weekend. If it is the circuit overseer’s own talk, change its speaker to “Circuit overseer” instead.', $notice );
		// That name stays right, whoever the event names; publishers and the PDF still get the event's name.
		$id = $this->talkId( '2030-01-13' );
		Public_Talks::update( $id, array( 'speakerName' => 'Circuit overseer' ) );
		self::assertArrayNotHasKey( 'talkNotice', Events::update( $event['id'], array( 'circuitOverseerName' => 'Cole Overseer' ) ) );
		self::assertSame( $id, Weekend_Meetings::visits( array( '2030-01-13' ) )['2030-01-13']['talkId'] );
		$schedule = new ReflectionMethod( Mobile::class, 'public_talk_schedule' );
		self::assertSame( array( 'Cole Overseer' ), array_column( $schedule->invoke( null, '2030-01-10', '2030-01-20', false ), 'speakerName' ) );
		self::assertSame( array( 'Cole Overseer' ), array_column( $schedule->invoke( null, '2030-01-10', '2030-01-20', true, null, true ), 'speakerName' ) );
		$row = Public_Talk_Schedule_Export::rows( '2030-01-13', '2030-01-13', 'sunday', Public_Talks::list(), array(), array_column( Weekend_Meetings::between( '2030-01-13', '2030-01-13', true ), null, 'date' ) )[0];
		self::assertSame( 'Cole Overseer (circuit overseer)', $row['cells'][2] );
	}

	public function test_a_second_talk_of_the_circuit_overseer_is_refused_on_the_visit_weekend(): void {
		$own = array( 'speakerName' => 'Circuit overseer' );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$this->talk( '2030-01-13', $own );
		foreach ( array( 'Circuit overseer', 'cole overseer' ) as $name ) {
			$refused = $this->refusal( fn() => $this->talk( '2030-01-13', array( 'speakerName' => $name ) ) );
			self::assertSame( array( 409, 'talk_date_taken' ), array( $refused->status(), $refused->error_code() ) );
		}
		// Anybody else's talk is taken as before, and so is his on another weekend.
		$this->talk( '2030-01-13' );
		$this->talk( '2030-01-20', $own );
		$this->talk( '2030-01-20', $own );
		self::assertCount( 4, Public_Talks::list() );
	}

	public function test_auto_fill_leaves_that_weekend_alone(): void {
		$this->event( 'circuit-visit', '2030-01-15', '2030-01-20', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$closed = ( new ReflectionMethod( Public_Talk_Autofill::class, 'closed_dates' ) )->invoke( null, array( '2030-01-13', '2030-01-20' ) );
		self::assertSame( array( '2030-01-20' ), array_keys( $closed ) );
	}

	public function test_the_pdf_has_the_visit_and_the_conductor_column_only_with_conductors(): void {
		$this->talk( '2030-01-13', array( 'isLocal' => true, 'speakerParticipantId' => 'p-dan', 'chairmanParticipantId' => 'p-carl' ) );
		$this->talk( '2030-01-20', array( 'isLocal' => true, 'speakerParticipantId' => 'p-dan', 'title' => 'Walk With God', 'chairmanParticipantId' => 'p-carl' ) );
		$this->event( 'circuit-visit', '2030-01-15', '2030-01-20', array( 'circuit_overseer_name' => 'Cole Overseer', 'weekend_closing_song_number' => 54 ) );
		$rows = static fn(): array => Public_Talk_Schedule_Export::rows( '2030-01-01', '2030-01-31', 'sunday', Public_Talks::list(), array(), array_column( Weekend_Meetings::between( '2030-01-01', '2030-01-31', true ), null, 'date' ) );
		$plain = array_column( $rows(), null, 'date' );
		// The talk that has to be moved is not printed: the page may hang in the hall.
		self::assertSame(
			array( 'Sun 20 Jan', "Public talk: Title to be announced\nWatchtower study: 30 minutes\nConcluding talk: Title to be announced\nClosing song: 54", 'Cole Overseer (circuit overseer)', '', 'Carl Chairman', '' ),
			$plain['2030-01-20']['cells']
		);
		self::assertArrayNotHasKey( 'conductor', $plain['2030-01-13'] );
		self::assertStringNotContainsString( 'conductor', Public_Talk_Schedule_Export::html( '', 'January 2030', array_values( $plain ) ) );
		$this->regular( 'p-ray' );
		Watchtower_Conductors::choose( '2030-01-20', 'p-sam', null );
		self::assertSame( array( '2030-01-13' => 'Ray Regular', '2030-01-20' => 'Sam Substitute' ), array_filter( array_column( $rows(), 'conductor', 'date' ) ) );
		$html = Public_Talk_Schedule_Export::html( '', 'January 2030', $rows() );
		self::assertStringContainsString( '>Watchtower conductor</th>', $html );
		self::assertStringContainsString( 'Watchtower study: 30 minutes<br>Concluding talk', $html );
	}

	public function test_publishers_see_the_circuit_overseers_talk_and_a_coordinator_the_planned_one(): void {
		$this->talk( '2030-01-13', array( 'isLocal' => true, 'speakerParticipantId' => 'p-dan', 'title' => 'Walk With God', 'chairmanParticipantId' => 'p-carl' ) );
		$this->event( 'circuit-visit', '2030-01-08', '2030-01-13', array( 'circuit_overseer_name' => 'Cole Overseer', 'public_talk_title' => 'His own talk' ) );
		$schedule = new ReflectionMethod( Mobile::class, 'public_talk_schedule' );
		$seen     = $schedule->invoke( null, '2030-01-10', '2030-01-20', false );
		self::assertCount( 1, $seen );
		self::assertSame( array( 'His own talk', 'Cole Overseer', null, 'Carl Chairman', false ), array( $seen[0]['title'], $seen[0]['speakerName'], $seen[0]['speakerParticipantId'], $seen[0]['chairmanName'], $seen[0]['isLocal'] ) );
		$managed = $schedule->invoke( null, '2030-01-10', '2030-01-20', true );
		self::assertSame( array( 'Walk With God', 'Dan Speaker', true ), array( $managed[0]['title'], $managed[0]['speakerName'], $managed[0]['displacedByVisit'] ) );
	}

	public function test_his_phone_shows_the_part_and_the_schedule_the_weekends(): void {
		$this->regular( 'p-ray' );
		$this->talk( '2030-01-13', array( 'chairmanParticipantId' => 'p-carl' ) );
		$this->talk( '2030-01-20' );
		$this->event( 'circuit-visit', '2030-01-15', '2030-01-20', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$this->on( 'p-ray' );
		$items = array_column( Mobile::self_assignments( '2030-01-10', '2030-01-31' )['overview']['items'], null, 'id' );
		self::assertSame( array( 'talk:2030-01-13:watchtower_conductor', 'talk:2030-01-20:watchtower_conductor' ), array_keys( $items ) );
		self::assertSame( array( 'public_talk', 'Watchtower study', 'watchtower_conductor', 'Watchtower conductor' ), array_map( static fn( string $key ): string => $items['talk:2030-01-13:watchtower_conductor'][ $key ], array( 'type', 'title', 'role', 'roleLabel' ) ) );
		self::assertSame( 'Watchtower study (30 minutes)', $items['talk:2030-01-20:watchtower_conductor']['title'] );

		$schedule = Mobile::schedule( '2030-01-10', '2030-01-31' );
		self::assertSame( array( '2030-01-13', '2030-01-20' ), array_column( $schedule['weekends'], 'date' ) );
		self::assertSame( array( 'participantId', 'name' ), array_keys( $schedule['weekends'][0]['conductor'] ) );
		$this->on( 'p-carl' );
		self::assertSame( array( 'talk:' . $this->talkId( '2030-01-13' ) . ':chairman' ), array_column( Mobile::self_assignments( '2030-01-10', '2030-01-31' )['overview']['items'], 'id' ) );
	}

	// ----- Helpers. -----

	/** One publisher's own phone. */
	private function on( string $participant_id ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array( 'id' => 'phone-' . $participant_id, 'mode' => 'participant', 'participant_id' => $participant_id, 'wp_user_id' => null, 'scopes' => 'schedule:read assignments:self' )
		);
	}

	private function awayOn( string $participant_id, string $date ): void {
		$this->db->update( 'wp_clm_participants', array( 'away_periods' => json_encode( array( array( 'start' => $date, 'end' => $date, 'days' => 'both', 'note' => '' ) ) ) ), array( 'id' => $participant_id ) );
	}

	private function today( string $date ): void {
		$GLOBALS['clm_test_now'] = $date . ' 12:00:00';
		Support_Digests::reset_operational_week_cache();
	}

	private function regular( ?string $id ): void {
		$now = Watchtower_Conductors::settings()['participantId'];
		Watchtower_Conductors::save_regular( array( 'participantId' => $id, 'expectedParticipantId' => $now ) );
	}

	/** @param array<string,mixed> $fields */
	private function talk( string $date, array $fields = array() ): void {
		Public_Talks::create( $fields + array( 'date' => $date, 'title' => 'A talk', 'isLocal' => false, 'speakerName' => 'Vic Visitor', 'speakerCongregation' => 'Hollybank', 'status' => 'planned' ) );
	}

	private function talkId( string $date ): string {
		return (string) $this->db->get_var( "SELECT id FROM wp_clm_public_talks WHERE date = '{$date}'" );
	}

	/** @param array<string,mixed> $columns */
	private function event( string $type, string $start, string $end, array $columns = array() ): void {
		$this->put( 'congregation_events', $columns + array( 'id' => 'event-' . $start, 'type' => $type, 'label' => 'Event', 'start_date' => $start, 'end_date' => $end ) );
		Support_Digests::reset_operational_week_cache();
	}

	private function week( string $id, string $week_date ): void {
		$this->put( 'meeting_weeks', array( 'id' => $id, 'week_date' => $week_date, 'month' => 1, 'year' => 2030, 'bible_reading' => 'GENESIS 1' ) );
	}

	/**
	 * @param list<string> $dates
	 * @return array<string,?string>
	 */
	private function conductors( array $dates ): array {
		return array_map( static fn( array $conductor ): ?string => $conductor['participantId'], Watchtower_Conductors::for_dates( $dates ) );
	}

	/** @return array<string,string> */
	private function told(): array {
		return array_column( $this->db->get_results( 'SELECT recipient_participant_id, kind FROM wp_clm_notifications ORDER BY recipient_participant_id' ), 'kind', 'recipient_participant_id' );
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	/** The Coordinator's own browser, with every group assigned. */
	private function signInToWordPress(): void {
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_session_token']   = 'conductor-session';
		$GLOBALS['clm_test_sessions']        = array( self::COORDINATOR => array( 'conductor-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => self::COORDINATOR, 'group_id' => self::GROUP, 'created_at' => '2030-01-01 00:00:00' ) );
		Access::refresh_user_group_cache( self::COORDINATOR );
	}

	/** Nothing a request left behind may answer the next one. */
	private function forgetRequests(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		Support_Digests::reset_operational_week_cache();
		Congregation_Profile::reset();
		$cache  = new ReflectionProperty( Access::class, 'group_cache' );
		$groups = array_diff_key( (array) $cache->getValue(), array( self::COORDINATOR => true ) );
		$cache->setValue( null, $groups );
	}

	/** @param list<string> $defaults The role's exact profile. */
	private function addAccount( int $user_id, string $role, array $defaults, string $name ): void {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( $defaults as $capability ) {
			$caps[ $capability ] = true;
		}
		$GLOBALS['clm_test_users'][ $user_id ]               = new WP_User( $user_id, array( $role ), $caps );
		$GLOBALS['clm_test_users'][ $user_id ]->display_name = $name;
	}

	private function addGroup( int $id, string $label ): void {
		$this->put( 'groups', array( 'id' => $id, 'public_id' => 'g' . $id, 'label' => $label, 'display_order' => $id ) );
	}

	/** @param array<string,mixed> $columns */
	private function addPerson( string $id, string $first, string $last, array $columns = array() ): void {
		$this->put( 'participants', $columns + array( 'id' => $id, 'group_id' => self::GROUP, 'first_name' => $first, 'last_name' => $last, 'gender' => 'M' ) );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function put( string $table, array $row ): void {
		$row += array( 'created_at' => '2030-01-01 00:00:00', 'updated_at' => '2030-01-01 00:00:00' );
		self::assertNotFalse( $this->db->insert( 'wp_clm_' . $table, $row ), $this->db->last_error );
	}
}
