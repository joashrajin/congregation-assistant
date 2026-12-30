<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Away_Self_Service;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';
require_once __DIR__ . '/support/RestRouteHarness.php';

/**
 * What phones, the web app and the WordPress console get of a schedule that is
 * not published yet, through the real routes and the plugin's own SQL
 * (contracts/fixtures/mobile-schedule-drafts-v1.json).
 *
 * Today is Thursday 10 January 2030. In February names wait in all four
 * schedules, all of them people called Hiddenname with an id that starts with
 * "hidden", so that one look at an answer shows whether it gives any away.
 */
final class ScheduleDraftsMobileTest extends TestCase {
	use DraftScheduleSite;

	private const MOBILE  = '/clm-mobile/v1';
	private const CONSOLE = '/clm/v1';
	private const RANGE   = array( 'from' => '2030-02-01', 'to' => '2030-02-28', 'classrooms' => '1', 'slips' => '1', 'meetings' => '1', 'drafts' => '1' );

	/** Plans the midweek meeting and the field service schedule; and an administrator whose phone plans nothing. */
	private const SECRETARY = 993318;
	private const VIEWER    = 993319;

	private SignedDeviceWpdb $signed;
	private mixed $actions  = null;
	private mixed $timezone = null;
	private mixed $routes   = null;
	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged = array();

	protected function setUp(): void {
		$this->actions  = $GLOBALS['clm_test_actions'] ?? null;
		$this->routes   = $GLOBALS['clm_test_registered_rest_routes'] ?? null;
		$this->timezone = $GLOBALS['clm_test_timezone'] ?? null;
		$this->openSite( Capabilities::MANAGE_MEETING_PROGRAM );
		$GLOBALS['clm_test_timezone'] = 'UTC';
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
		$_SERVER['REMOTE_ADDR'] = '192.0.2.93';
		$this->signed           = new SignedDeviceWpdb( $this->db );
		$GLOBALS['wpdb']        = $this->signed;
		$this->account( self::SITE_USER, Capabilities::ROLE_COORDINATOR, 'fay' );
		$this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY, 'eli' );
		$this->account( self::VIEWER, Capabilities::ROLE_SERVICE_OVERSEER, 'dan' );
		foreach ( array( 'chairman', 'reader', 'guard', 'lead', 'speaker', 'host', 'conductor' ) as $name ) {
			$this->person( 'hidden-' . $name, array( 'first_name' => ucfirst( $name ), 'last_name' => 'Hiddenname' ) );
			// The guard has no phone.
			if ( 'guard' !== $name ) {
				$this->app( 'hidden-' . $name );
			}
		}
		$this->signed->currentPublishers = array( 'ann', 'ben', 'dan', 'eli', 'fay', 'hidden-reader', 'hidden-chairman', 'hidden-host' );

		$this->part( 'one-chairman', self::FIRST, 0, 'Chairman', 'chairman' );
		$this->part( 'one-gems', self::FIRST, 3, 'Spiritual Gems', 'gems' );
		$this->part( 'one-reading', self::FIRST, 4, 'Bible Reading', 'bibleReading' );
		$this->part( 'one-cbs', self::FIRST, 9, 'Congregation Bible Study', 'cbs' );
		$this->part( 'one-closing', self::FIRST, 10, 'Concluding Comments', 'concludingComments' );
		$this->part( 'one-song', self::FIRST, 11, 'Song 5 and Prayer', 'song' );
		$this->part( 'one-prayer', self::FIRST, 12, 'Closing Prayer', 'prayer' );
		$this->midweek( 'hidden-a-1', 'one-chairman', 'hidden-chairman', 'chairman' );
		$this->midweek( 'hidden-a-2', 'one-reading', 'hidden-reader', 'student' );
		$this->midweek( 'seen-a-3', 'one-gems', 'ben', 'student', 0 );
		$this->support( 'hidden-s-1', 'hallAttendant', 'hidden-guard' );
		$this->support( 'seen-s-2', 'platform', 'cal', 0 );
		$this->service( 'hidden-c-1', '2030-02-06', 'hidden-lead' );
		$this->service( 'seen-c-2', '2030-02-13', 'cal', 0 );
		// Auto-fill chose another speaker for a talk whose chairman everybody knows.
		$this->talk( 'talk-1', '2030-02-10', array( 'talk_number' => 77, 'title' => 'Hiddenname title', 'speaker_name' => 'Speaker Hiddenname', 'speaker_participant_id' => 'hidden-speaker', 'chairman_participant_id' => 'cal', 'draft_roles' => 'speaker' ) );
		// Of the other nothing is published, and it needs a host.
		$this->talk( 'hidden-talk-2', '2030-02-17', array( 'talk_number' => 78, 'title' => 'Hiddenname title', 'speaker_name' => 'Vic Hiddenname', 'speaker_congregation' => 'Hiddenname Hill', 'is_local' => 0, 'hospitality' => 1, 'chairman_participant_id' => 'hidden-chairman', 'draft_roles' => 'speaker,chairman,hospitality_host' ) );
		$this->put( 'public_talk_hosts', array( 'talk_id' => 'hidden-talk-2', 'participant_id' => 'hidden-host' ), false );
		// Eli conducts the Watchtower study every week; somebody else in the first one, once it is published.
		$this->put( 'watchtower_conductors', array( 'id' => 'w-1', 'kind' => 'regular', 'starts_on' => '2030-01-07', 'participant_id' => 'eli' ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'w-2', 'kind' => 'week', 'starts_on' => '2030-02-04', 'participant_id' => 'hidden-conductor', 'is_draft' => 1 ) );
		$this->publishMonth( 'service', '2030-02' );
		RestRouteHarness::register();
		$this->newRequest();
	}

	protected function tearDown(): void {
		$this->newRequest();
		$this->closeSite();
		$GLOBALS['clm_test_actions']                = $this->actions;
		$GLOBALS['clm_test_registered_rest_routes'] = $this->routes;
		$GLOBALS['clm_test_timezone']               = $this->timezone;
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/** A push or an Inbox item that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	// ----- GET /schedule, for whoever plans a schedule. -----

	public function test_a_planner_gets_every_name_marked_as_the_fixture_says(): void {
		$fixture = self::fixture();
		$answer  = $this->schedule( $this->planner() );
		$week    = $answer['weeks'][0];

		self::assertSame( array( 'midweek' => array( '2030-01', '2030-02' ), 'support' => array( '2030-01', '2030-02' ), 'service' => array( '2030-01' ), 'publicTalks' => array( '2030-01', '2030-02' ) ), $answer['unpublishedMonths'] );
		self::assertSame( array_keys( $fixture['unpublishedMonths'] ), array_keys( $answer['unpublishedMonths'] ) );
		$chairman = $this->names( $week )['one-chairman'][0];
		self::assertSame( array( 'id' => 'hidden-a-1', 'role' => 'chairman', 'classroom' => 'main', 'participantId' => 'hidden-chairman', 'displayName' => 'Chairman Hiddenname', 'draft' => true ), $chairman );
		self::assertSame( array_keys( $fixture['plannerMidweekAssignment'] ), array_keys( $chairman ) );
		self::assertArrayNotHasKey( 'draft', $this->names( $week )['one-gems'][0] );
		self::assertSame( array( true, null ), array_map( static fn( array $row ): ?bool => $row['draft'] ?? null, $week['supportAssignments'] ) );
		self::assertSame( array( 'hidden-c-1' => true, 'seen-c-2' => null ), array_map( static fn( array $row ): ?bool => $row['draft'] ?? null, array_column( $answer['serviceAssignments'], null, 'id' ) ) );
		$talks = array_column( $answer['publicTalks'], null, 'id' );
		self::assertSame( array( 'talk-1' => array( 'speaker' ), 'hidden-talk-2' => array( 'speaker', 'chairman', 'host' ) ), array_map( static fn( array $talk ): array => $talk['draftRoles'], $talks ) );
		self::assertSame( array( 77, 'Hiddenname title', 'Speaker Hiddenname', 'hidden-speaker' ), array( $talks['talk-1']['talkNumber'], $talks['talk-1']['title'], $talks['talk-1']['speakerName'], $talks['talk-1']['speakerParticipantId'] ) );
		self::assertSame( array( 'hidden-host', 'Host Hiddenname' ), array( $talks['hidden-talk-2']['hospitalityHostId'], $talks['hidden-talk-2']['hospitality']['hostName'] ) );
		$conductors = array_column( $answer['weekends'], 'conductor', 'date' );
		self::assertSame( array( 'hidden-conductor', true ), array( $conductors['2030-02-10']['participantId'], $conductors['2030-02-10']['draft'] ) );
		self::assertArrayNotHasKey( 'draft', $conductors['2030-02-17'] );
	}

	public function test_a_planner_gets_one_summary_for_each_month_and_each_schedule_he_plans(): void {
		$drafts = $this->schedule( $this->planner() )['drafts'];
		self::assertSame( array_keys( self::fixture()['drafts'][0] ), array_keys( $drafts[0] ) );
		self::assertSame(
			array(
				array( '2030-01', 'midweek', false, 0, null ),
				array( '2030-01', 'support', false, 0, null ),
				array( '2030-01', 'service', false, 0, null ),
				array( '2030-01', 'publicTalks', false, 0, null ),
				array( '2030-02', 'midweek', false, 2, '2030-02-07' ),
				array( '2030-02', 'support', false, 1, '2030-02-07' ),
				array( '2030-02', 'service', true, 1, '2030-02-06' ),
				// The speaker; then speaker, chairman and host of the other; and the conductor.
				array( '2030-02', 'publicTalks', false, 5, '2030-02-10' ),
			),
			array_map( static fn( array $month ): array => array( $month['month'], $month['kind'], $month['published'], $month['waiting'], $month['firstDate'] ), $drafts )
		);
	}

	public function test_whoever_plans_one_schedule_sees_the_names_of_all_four_but_the_summaries_of_his_own(): void {
		$answer = $this->schedule( $this->phone( self::SECRETARY ) );
		self::assertSame( array( 'midweek', 'service' ), array_values( array_unique( array_column( $answer['drafts'], 'kind' ) ) ) );
		self::assertSame( 'Guard Hiddenname', $answer['weeks'][0]['supportAssignments'][0]['displayName'] );
		self::assertTrue( $answer['weeks'][0]['supportAssignments'][0]['draft'] );
		self::assertSame( array( 'speaker' ), $answer['publicTalks'][0]['draftRoles'] );
		self::assertSame( 'Speaker Hiddenname', $answer['publicTalks'][0]['speakerName'] );
		self::assertTrue( $answer['weekends'][0]['conductor']['draft'] );
		// The text to copy is for whoever plans the support roster.
		self::assertNull( $answer['weeks'][0]['supportCopy'] );
	}

	public function test_the_support_text_says_first_that_it_is_a_draft(): void {
		$copy = static fn( array $answer ): string => $answer['weeks'][0]['supportCopy']['message'];
		$text = $copy( $this->schedule( $this->planner() ) );
		self::assertStringStartsWith( "Draft, not published yet\n", $text );
		self::assertStringContainsString( 'Guard Hiddenname', $text );
		$this->db->query( 'UPDATE wp_clm_support_assignments SET is_draft = 0' );
		self::assertStringNotContainsString( 'Draft', $copy( $this->schedule( $this->planner() ) ) );
	}

	public function test_the_student_slips_say_which_name_is_a_draft_on_every_phone(): void {
		foreach ( array( self::RANGE, array( 'drafts' => null ) + self::RANGE ) as $query ) {
			$slips = array_column( $this->schedule( $this->planner(), array_filter( $query ) )['weeks'][0]['studentSlips'], null, 'partId' );
			self::assertSame( array( 'one-reading' ), array_keys( $slips ) );
			self::assertStringEndsWith( 'Reader Hiddenname (draft)', $slips['one-reading']['studentName'] );
			self::assertStringStartsWith( "Draft, not published yet\n\n", $slips['one-reading']['message'] );
			self::assertStringNotContainsString( '(draft)', $slips['one-reading']['message'] );
		}
		$this->db->query( 'UPDATE wp_clm_assignments SET is_draft = 0' );
		self::assertStringNotContainsStringIgnoringCase( 'draft', (string) wp_json_encode( $this->schedule( $this->planner() )['weeks'][0]['studentSlips'] ) );
	}

	public function test_the_version_of_a_week_is_the_same_before_and_after_publishing(): void {
		$version = fn( SignedDevice $phone ): string => $this->schedule( $phone )['weeks'][0]['rowVersion'];
		$planner = $version( $this->planner() );
		$others  = $version( $this->publisher() );
		self::assertNotSame( $planner, $others );
		// An older app reads other words, but the same version.
		self::assertSame( $planner, $this->schedule( $this->planner(), array_diff_key( self::RANGE, array( 'drafts' => true ) ) )['weeks'][0]['rowVersion'] );
		$this->publish( 'midweek' );
		self::assertSame( $planner, $version( $this->planner() ) );
		self::assertSame( $planner, $version( $this->publisher() ) );
	}

	// ----- GET /schedule, for everyone else. -----

	public function test_nobody_else_learns_a_name_that_waits_in_any_field(): void {
		foreach ( array( $this->publisher(), $this->publisher( 'ann', 'web' ), $this->publisher( 'hidden-reader' ), $this->viewer() ) as $phone ) {
			$answer = $this->schedule( $phone );
			self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $answer ), $phone->id );
			self::assertArrayNotHasKey( 'drafts', $answer );
			self::assertSame( array( '2030-01', '2030-02' ), $answer['unpublishedMonths']['midweek'] );
			$names = $this->names( $answer['weeks'][0] );
			self::assertSame( array( array(), array() ), array( $names['one-chairman'], $names['one-reading'] ) );
			self::assertSame( 'Ben Example', $names['one-gems'][0]['displayName'] );
			self::assertSame( array( 'seen-s-2' ), array_column( $answer['weeks'][0]['supportAssignments'], 'id' ) );
			self::assertSame( array( 'seen-c-2' ), array_column( $answer['serviceAssignments'], 'id' ) );
			// The regular conductor stands there until the other choice is published.
			self::assertSame( array( 'participantId' => 'eli', 'name' => 'Eli Example' ), $answer['weekends'][0]['conductor'] );
		}
	}

	public function test_a_talk_with_a_published_chairman_is_sent_without_its_speaker_and_title(): void {
		$talks   = $this->schedule( $this->publisher() )['publicTalks'];
		$fixture = self::fixture()['publisherTalk'];
		self::assertSame( array( 'talk-1' ), array_column( $talks, 'id' ) );
		$shown = array_intersect_key( $talks[0], $fixture );
		self::assertEquals( array( 'id' => 'talk-1', 'date' => '2030-02-10', 'chairmanName' => 'Cal Example', 'chairmanParticipantId' => 'cal' ) + array_diff_key( $fixture, array( '_comment' => true ) ), $shown );
		self::assertNull( $talks[0]['songNumber'] );
		self::assertFalse( $talks[0]['hospitality']['canOffer'] );
	}

	public function test_a_talk_with_a_published_host_is_sent_to_him_without_its_speaker(): void {
		$this->talk( 'talk-3', '2030-02-24', array( 'talk_number' => 79, 'title' => 'Hiddenname title', 'speaker_name' => 'Lou Hiddenname', 'speaker_congregation' => 'Hiddenname Hill', 'is_local' => 0, 'hospitality' => 1, 'draft_roles' => 'speaker' ) );
		$this->put( 'public_talk_hosts', array( 'talk_id' => 'talk-3', 'participant_id' => 'ben' ), false );
		foreach ( array( 'ben' => true, 'ann' => false ) as $id => $mine ) {
			$answer = $this->schedule( $this->publisher( $id ) );
			$talk   = array_column( $answer['publicTalks'], null, 'id' )['talk-3'];
			self::assertSame( array( null, '', '', $mine ), array( $talk['talkNumber'], $talk['title'], $talk['speakerName'], $talk['hospitality']['mine'] ), $id );
			self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $answer ), $id );
		}
		$own = $this->assignments( $this->publisher( 'ben' ) );
		self::assertSame( array( 'talk-3' ), array_column( $own['publicTalkAssignments'], 'talkId' ) );
		self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $own ) );
	}

	public function test_on_a_visit_weekend_the_circuit_overseers_waiting_talk_is_not_named(): void {
		$this->db->query( "DELETE FROM wp_clm_public_talks WHERE id = 'talk-1'" );
		$this->event( 'circuit-visit', '2030-02-05', '2030-02-10', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$this->talk( 'hidden-own', '2030-02-10', array( 'title' => 'Hiddenname visit title', 'speaker_name' => 'Cole Overseer', 'is_local' => 0, 'draft_roles' => 'speaker' ) );
		$answer = $this->schedule( $this->publisher() );
		self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $answer ) );
		self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $this->assignments( $this->publisher() ) ) );
		self::assertNull( $answer['weekends'][0]['circuitVisit']['publicTalkTitle'] );
		$planned = $this->schedule( $this->planner() );
		self::assertSame( 'Hiddenname visit title', $planned['weekends'][0]['circuitVisit']['publicTalkTitle'] );
	}

	public function test_after_publish_everybody_gets_the_name_without_a_mark(): void {
		$told = $this->publish( 'midweek' )['told'];
		self::assertSame( 2, $told );
		$answer = $this->schedule( $this->publisher() );
		self::assertSame( array( 'id' => 'hidden-a-1', 'role' => 'chairman', 'classroom' => 'main', 'participantId' => 'hidden-chairman', 'displayName' => 'Chairman Hiddenname' ), $this->names( $answer['weeks'][0] )['one-chairman'][0] );
		self::assertSame( array( '2030-01' ), $answer['unpublishedMonths']['midweek'] );
		// The others still wait.
		self::assertStringNotContainsString( 'hidden-guard', self::json( $answer ) );
		self::assertStringNotContainsString( 'hidden-speaker', self::json( $answer ) );
	}

	// ----- Apps from before the drafts. -----

	public function test_an_older_app_of_a_planner_reads_draft_behind_each_waiting_name(): void {
		$suffix = self::fixture()['olderApps']['plannerNameSuffix'];
		foreach ( array( null, '0', 'true' ) as $drafts ) {
			$answer = $this->schedule( $this->planner(), array_filter( array( 'drafts' => $drafts ) + self::RANGE, 'is_string' ) );
			$names  = $this->names( $answer['weeks'][0] );
			self::assertSame( array( 'Chairman Hiddenname' . $suffix, 'Ben Example' ), array( $names['one-chairman'][0]['displayName'], $names['one-gems'][0]['displayName'] ) );
			foreach ( $answer['weeks'][0]['parts'] as $part ) {
				foreach ( $part['assignmentSlots'] as $slot ) {
					self::assertSame( str_contains( $slot['assignment']['displayName'] ?? '', 'Hiddenname' ), str_ends_with( $slot['assignment']['displayName'] ?? '', $suffix ) );
				}
			}
			self::assertSame( array( 'Guard Hiddenname' . $suffix, 'Cal Example' ), array_column( $answer['weeks'][0]['supportAssignments'], 'displayName' ) );
			self::assertSame( array( 'Lead Hiddenname' . $suffix, 'Cal Example' ), array_column( $answer['serviceAssignments'], 'participantName' ) );
			self::assertSame( array( 'Speaker Hiddenname' . $suffix, 'Vic Hiddenname' . $suffix ), array_column( $answer['publicTalks'], 'speakerName' ) );
			self::assertSame( array( 'Cal Example', 'Chairman Hiddenname' . $suffix ), array_column( $answer['publicTalks'], 'chairmanName' ) );
			self::assertSame( 'Host Hiddenname' . $suffix, $answer['publicTalks'][1]['hospitality']['hostName'] );
			self::assertSame( 'Conductor Hiddenname' . $suffix, $answer['weekends'][0]['conductor']['name'] );
			// Under the date of a week he reads the same as before.
			self::assertSame( 'PSALM ' . self::FIRST, $answer['weeks'][0]['bibleReading'] );
		}
	}

	public function test_an_older_app_of_a_publisher_reads_under_the_week_that_names_are_not_published(): void {
		$older   = array_diff_key( self::RANGE, array( 'drafts' => true ) );
		$suffix  = self::fixture()['olderApps']['publisherWeekSuffix'];
		$reading = fn( array $query ): array => array_column( $this->schedule( $this->publisher(), $query )['weeks'], 'bibleReading' );
		// The second week has no programme yet, so there is nothing to explain.
		self::assertSame( array( 'PSALM ' . self::FIRST . $suffix, 'PSALM ' . self::SECOND ), $reading( $older ) );
		self::assertSame( array( 'PSALM ' . self::FIRST, 'PSALM ' . self::SECOND ), $reading( self::RANGE ) );
		self::assertStringNotContainsStringIgnoringCase( 'hidden', self::json( $this->schedule( $this->publisher(), $older ) ) );
		$this->event( 'assembly', '2030-02-07', '2030-02-07', array( 'cancels_midweek' => 1 ) );
		self::assertSame( 'PSALM ' . self::FIRST, $reading( $older )[0] );
		$this->db->query( 'DELETE FROM wp_clm_congregation_events' );
		$this->publish( 'midweek' );
		self::assertSame( 'PSALM ' . self::FIRST, $reading( $older )[0] );
	}

	public function test_an_older_app_that_sends_a_name_back_with_the_word_draft_saves_the_name_alone(): void {
		$fields = new ReflectionMethod( Mobile::class, 'visiting_speaker_fields' );
		self::assertSame( 'Vic Hiddenname', $fields->invoke( null, array( 'name' => 'Vic Hiddenname (draft)', 'congregation' => 'Hill' ) )['speakerName'] );
		self::assertSame( 'Vic (Draft) Hiddenname', $fields->invoke( null, array( 'name' => 'Vic (Draft) Hiddenname', 'congregation' => 'Hill' ) )['speakerName'] );
	}

	// ----- GET /assignments, reminders and what a publisher is asked about. -----

	public function test_nobodys_own_list_has_a_part_that_waits_not_even_a_planners(): void {
		$this->midweek( 'hidden-a-4', 'one-gems', 'fay', 'assistant' );
		$this->talk( 'talk-0', '2030-01-13', array( 'title' => 'This Sunday', 'chairman_participant_id' => 'fay' ) );
		foreach ( array( $this->planner(), $this->publisher( 'hidden-reader' ), $this->publisher( 'hidden-chairman' ), $this->publisher( 'hidden-host' ) ) as $phone ) {
			$answer = $this->assignments( $phone );
			self::assertStringNotContainsString( 'hidden-a-', self::json( $answer ), $phone->id );
			self::assertSame( array( array(), array(), array() ), array( $answer['assignments'], $answer['supportAssignments'], $answer['serviceAssignments'] ), $phone->id );
			self::assertStringNotContainsString( 'hidden-talk-2', self::json( $answer ), $phone->id );
		}
		self::assertSame( array( 'talk-0' ), array_column( $this->assignments( $this->planner() )['publicTalkAssignments'], 'talkId' ) );
		$this->publish( 'midweek' );
		self::assertSame( array( 'hidden-a-4' ), array_column( $this->assignments( $this->planner() )['assignments'], 'assignmentId' ) );
		self::assertSame( array( 'hidden-a-2' ), array_column( $this->assignments( $this->publisher( 'hidden-reader' ) )['assignments'], 'assignmentId' ) );
	}

	public function test_the_next_talk_is_nobodys_while_it_waits_and_never_a_later_one(): void {
		$this->talk( 'later', '2030-02-24', array( 'title' => 'A later talk', 'speaker_name' => 'Vera Visitor', 'is_local' => 0 ) );
		foreach ( array( $this->planner(), $this->publisher() ) as $phone ) {
			self::assertNull( $this->assignments( $phone )['nextPublicTalk'], $phone->id );
		}
		$this->talk( 'talk-0', '2030-01-13', array( 'title' => 'This Sunday', 'speaker_name' => 'Vera Visitor', 'is_local' => 0 ) );
		self::assertSame( 'This Sunday', $this->assignments( $this->publisher() )['nextPublicTalk']['title'] );
		$this->db->query( "DELETE FROM wp_clm_public_talks WHERE id = 'talk-0'" );
		$this->publish( 'publicTalks' );
		self::assertSame( 'Hiddenname title', $this->assignments( $this->publisher() )['nextPublicTalk']['title'] );
	}

	public function test_nobody_is_reminded_of_a_part_that_waits(): void {
		$due = static function ( string $today, string $tomorrow ): array {
			Web_Push::reset_runtime_caches_for_tests();
			$ids = array_keys( ( new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, $today, $tomorrow ) );
			sort( $ids );
			return $ids;
		};
		// The field service lead of the 6th waits; on the 7th the support roster and one midweek part are known.
		self::assertSame( array( 'ben', 'cal' ), $due( '2030-02-06', '2030-02-07' ) );
		// The Sunday: Cal chairs and is on the platform, and Eli conducts, as everybody knows.
		self::assertSame( array( 'cal', 'eli' ), $due( '2030-02-09', '2030-02-10' ) );
		self::assertSame( array( 'eli' ), $due( '2030-02-16', '2030-02-17' ) );
		foreach ( array( 'midweek', 'support', 'service', 'publicTalks' ) as $kind ) {
			$this->publish( $kind );
		}
		self::assertSame( array( 'ben', 'cal', 'hidden-chairman', 'hidden-guard', 'hidden-lead', 'hidden-reader' ), $due( '2030-02-06', '2030-02-07' ) );
		self::assertSame( array( 'cal', 'hidden-conductor', 'hidden-guard', 'hidden-speaker' ), $due( '2030-02-09', '2030-02-10' ) );
		self::assertSame( array( 'eli', 'hidden-chairman', 'hidden-host' ), $due( '2030-02-16', '2030-02-17' ) );
	}

	public function test_away_dates_do_not_give_a_waiting_part_away(): void {
		$clashes = static fn( string $id ): array => Away_Self_Service::clashes( $id, '2030-02-01', '2030-02-28', 'both' );
		foreach ( array( 'hidden-chairman', 'hidden-reader', 'hidden-guard', 'hidden-lead', 'hidden-speaker', 'hidden-host', 'hidden-conductor' ) as $id ) {
			self::assertSame( array(), $clashes( $id ), $id );
		}
		self::assertNotSame( array(), $clashes( 'ben' ) );
		foreach ( array( 'midweek', 'support', 'service', 'publicTalks' ) as $kind ) {
			$this->publish( $kind );
		}
		foreach ( array( 'hidden-chairman', 'hidden-reader', 'hidden-guard', 'hidden-lead', 'hidden-speaker', 'hidden-host' ) as $id ) {
			self::assertNotSame( array(), $clashes( $id ), $id );
		}
	}

	public function test_a_notice_about_a_waiting_part_is_refused_like_one_that_is_no_longer_his(): void {
		$targets = array(
			'hidden-reader'    => 'meeting:hidden-a-2',
			'hidden-guard'     => 'support:hidden-s-1:midweek',
			'hidden-lead'      => 'service:hidden-c-1',
			'hidden-speaker'   => 'talk:talk-1:speaker',
			'hidden-conductor' => 'talk:2030-02-10:watchtower_conductor',
		);
		foreach ( $targets as $id => $target ) {
			try {
				Assignment_Notices::send( $id, array( 'target' => $target, 'reason' => 'I am away' ) );
				self::fail( 'A waiting part was answered: ' . $target );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( array( 404, 'notice_part_not_found' ), array( $error->status(), $error->error_code() ), $target );
				self::assertStringNotContainsStringIgnoringCase( 'publish', $error->getMessage() );
			}
		}
	}

	public function test_nobody_can_offer_to_host_a_speaker_who_waits(): void {
		$answer = $this->send( $this->publisher(), 'POST', '/public-talks/hidden-talk-2/hospitality', array( 'offer' => true ) );
		self::assertSame( array( 409, 'clm_hospitality_unavailable' ), array( $answer->status, $answer->errorCode ) );
		self::assertStringNotContainsStringIgnoringCase( 'hidden', $answer->errorMessage );
		// Taking an offer back tells no more about a talk he should not know of.
		$back = $this->send( $this->publisher(), 'POST', '/public-talks/hidden-talk-2/hospitality', array( 'offer' => false ) );
		self::assertSame( array( 'canOffer' => false, 'arranged' => false, 'mine' => false ), $back->json['hospitality'] );
	}

	// ----- The two routes, on a phone. -----

	public function test_a_planners_phone_lists_the_drafts_and_opens_one(): void {
		$fixture = self::fixture();
		$list    = $this->send( $this->planner(), 'GET', '/schedule-drafts' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertSame( array( 'drafts' ), array_keys( $list->json ) );
		self::assertSame( array( 'midweek', 'support', 'service', 'publicTalks' ), array_column( $list->json['drafts'], 'kind' ) );
		self::assertSame( array_keys( $fixture['drafts'][0] ), array_keys( $list->json['drafts'][0] ) );

		$detail = $this->send( $this->planner(), 'GET', '/schedule-drafts', null, array( 'kind' => 'support', 'month' => '2030-02' ) );
		self::assertSame( 200, $detail->status, $detail->errorMessage );
		self::assertSame( array_keys( $fixture['detail'] ), array_keys( $detail->json ) );
		self::assertSame( array( array( 'date' => '2030-02-07', 'held' => true, 'participantId' => 'hidden-guard', 'name' => 'Guard Hiddenname', 'label' => 'Hall attendant', 'context' => '', 'problem' => null, 'noApp' => true ) ), $detail->json['picks'] );
		self::assertSame( 1, $detail->json['withoutApp'] );
		self::assertSame( array_keys( $fixture['detail']['picks'][0] ), array_keys( $detail->json['picks'][0] ) );

		$talks = $this->send( $this->planner(), 'GET', '/schedule-drafts', null, array( 'kind' => 'publicTalks', 'month' => '2030-02' ) )->json['picks'];
		self::assertSame( array_keys( $fixture['talkPicks'][0] ), array_keys( $talks[0] ) );
		self::assertSame( array( null ), array_column( array_filter( $talks, static fn( array $pick ): bool => 'Vic Hiddenname' === $pick['name'] ), 'participantId' ) );
	}

	public function test_a_planners_phone_publishes_what_it_was_shown_and_nothing_else(): void {
		$fixture = self::fixture()['publish'];
		$shown   = $this->send( $this->planner(), 'GET', '/schedule-drafts', null, array( 'kind' => 'support', 'month' => '2030-02' ) )->json;
		$body    = array( 'kind' => 'support', 'month' => '2030-02', 'expectedToken' => $shown['stateToken'] );
		self::assertSame( array_keys( $fixture['request'] ), array_keys( $body ) );

		$this->db->update( 'wp_clm_support_assignments', array( 'participant_id' => 'ann' ), array( 'id' => 'hidden-s-1' ) );
		$changed = $this->send( $this->planner(), 'POST', '/schedule-drafts/publish', $body );
		self::assertSame( array( 409, 'clm_draft_changed' ), array( $changed->status, $changed->errorCode ) );
		self::assertSame( array(), $this->told() );

		$body['expectedToken'] = $this->send( $this->planner(), 'GET', '/schedule-drafts', null, array( 'kind' => 'support', 'month' => '2030-02' ) )->json['stateToken'];
		$done                  = $this->send( $this->planner(), 'POST', '/schedule-drafts/publish', $body );
		self::assertSame( 200, $done->status, $done->errorMessage );
		self::assertSame( array_keys( $fixture['response'] ), array_keys( $done->json ) );
		self::assertSame( array( true, 0, array(), 1 ), array( $done->json['published'], $done->json['waiting'], $done->json['picks'], $done->json['told'] ) );
		self::assertSame( array( 'ann' ), array_map( static fn( string $line ): string => strstr( $line, ':', true ), $this->told() ) );

		$again = $this->send( $this->planner(), 'POST', '/schedule-drafts/publish', $body );
		self::assertSame( array( 409, 'clm_nothing_to_publish' ), array( $again->status, $again->errorCode ) );
	}

	public function test_a_phone_publishes_only_what_its_account_plans_and_a_publishers_phone_nothing(): void {
		$body   = array( 'kind' => 'support', 'month' => '2030-02', 'expectedToken' => str_repeat( 'a', 64 ) );
		$detail = array( 'kind' => 'support', 'month' => '2030-02' );
		foreach ( array( $this->publisher(), $this->publisher( 'ann', 'web' ), $this->viewer(), $this->phone( self::SECRETARY ) ) as $phone ) {
			$read = $this->send( $phone, 'GET', '/schedule-drafts', null, $detail );
			self::assertSame( 403, $read->status, $phone->id );
			self::assertStringNotContainsStringIgnoringCase( 'hidden', $read->errorMessage );
			self::assertSame( 403, $this->send( $phone, 'POST', '/schedule-drafts/publish', $body )->status, $phone->id );
		}
		self::assertSame( 403, $this->send( $this->publisher(), 'GET', '/schedule-drafts' )->status );
		self::assertSame( array( 'drafts' => array() ), $this->send( $this->viewer(), 'GET', '/schedule-drafts' )->json );
		self::assertSame( array( 'service', 'midweek' ), array_reverse( array_column( $this->send( $this->phone( self::SECRETARY ), 'GET', '/schedule-drafts' )->json['drafts'], 'kind' ) ) );
		self::assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM wp_clm_schedule_publications WHERE kind <> 'service'" ) );
	}

	public function test_a_wrong_request_from_a_phone_is_refused(): void {
		$token = str_repeat( 'a', 64 );
		foreach ( array(
			array( 'kind' => 'territory', 'month' => '2030-02', 'expectedToken' => $token ),
			array( 'kind' => 'midweek', 'month' => '2030-2', 'expectedToken' => $token ),
			array( 'kind' => 'midweek', 'month' => '2030-02' ),
			array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $token, 'force' => true ),
		) as $body ) {
			self::assertSame( 400, $this->send( $this->planner(), 'POST', '/schedule-drafts/publish', $body )->status, self::json( $body ) );
		}
		foreach ( array( array( 'kind' => 'midweek' ), array( 'month' => '2030-02' ), array( 'kind' => 'territory', 'month' => '2030-02' ) ) as $query ) {
			self::assertSame( 400, $this->send( $this->planner(), 'GET', '/schedule-drafts', null, $query )->status, self::json( $query ) );
		}
	}

	public function test_the_routes_and_scopes_are_those_of_the_fixture(): void {
		$routes = self::fixture()['routes'];
		$scopes = ( new ReflectionClass( Mobile::class ) )->getConstant( 'SCHEDULE_DRAFT_SCOPES' );
		self::assertSame( $routes['publish']['scopes'], $scopes );
		self::assertSame( array_keys( Schedule_Drafts::CAPABILITIES ), array_keys( $scopes ) );
		$found = array_column( array_filter( $GLOBALS['clm_test_registered_rest_routes'], static fn( array $route ): bool => 'clm-mobile/v1' === $route['namespace'] && str_starts_with( $route['route'], '/schedule-drafts' ) ), 'route' );
		self::assertSame( array( $routes['drafts']['path'], $routes['publish']['path'] ), array_map( static fn( string $route ): string => self::MOBILE . $route, $found ) );
		// A phone paired before this version has every scope it takes.
		$phone = RestRouteHarness::connect( $this->signed, 'narrow', array( 'mode' => 'admin', 'wp_user_id' => self::SITE_USER, 'participant_id' => 'fay', 'scopes' => 'schedule:read assignments:self support-roster:candidates support-roster:swap' ) );
		self::assertSame( 200, $this->send( $phone, 'GET', '/schedule-drafts', null, array( 'kind' => 'support', 'month' => '2030-02' ) )->status );
		self::assertSame( 403, $this->send( $phone, 'GET', '/schedule-drafts', null, array( 'kind' => 'midweek', 'month' => '2030-02' ) )->status );
	}

	// ----- The two routes, in WordPress. -----

	public function test_the_console_lists_opens_and_publishes_what_the_account_plans(): void {
		$fixture = self::fixture();
		$list    = $this->browse( self::SITE_USER, 'GET', '/schedule-drafts' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertSame( array( 'midweek', 'support', 'service', 'publicTalks' ), array_column( $list->json['drafts'], 'kind' ) );
		$detail = $this->browse( self::SITE_USER, 'GET', '/schedule-drafts', null, array( 'kind' => 'midweek', 'month' => '2030-02' ) );
		self::assertSame( array_keys( $fixture['detail'] ), array_keys( $detail->json ) );
		$done = $this->browse( self::SITE_USER, 'POST', '/schedule-drafts/publish', array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $detail->json['stateToken'] ) );
		self::assertSame( 200, $done->status, $done->errorMessage );
		self::assertSame( array_keys( $fixture['publish']['response'] ), array_keys( $done->json ) );
		self::assertSame( 2, $done->json['told'] );
		$again = $this->browse( self::SITE_USER, 'POST', '/schedule-drafts/publish', array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $detail->json['stateToken'] ) );
		self::assertSame( array( 409, 'clm_nothing_to_publish' ), array( $again->status, $again->errorCode ) );
	}

	public function test_the_console_refuses_a_schedule_the_account_does_not_plan(): void {
		self::assertSame( array( 'midweek', 'service' ), array_column( $this->browse( self::SECRETARY, 'GET', '/schedule-drafts' )->json['drafts'], 'kind' ) );
		self::assertSame( 403, $this->browse( self::SECRETARY, 'GET', '/schedule-drafts', null, array( 'kind' => 'support', 'month' => '2030-02' ) )->status );
		self::assertSame( 403, $this->browse( self::SECRETARY, 'POST', '/schedule-drafts/publish', array( 'kind' => 'support', 'month' => '2030-02', 'expectedToken' => str_repeat( 'a', 64 ) ) )->status );
		$GLOBALS['clm_test_users'][ self::VIEWER ] = new WP_User( self::VIEWER, array( Capabilities::ROLE_GROUP_OVERSEER ), array_merge( array_fill_keys( Capabilities::all(), false ), array( Capabilities::ACCESS_CONSOLE => true ) ) );
		self::assertSame( 403, $this->browse( self::VIEWER, 'GET', '/schedule-drafts' )->status );
		$nobody = $this->browse( 0, 'GET', '/schedule-drafts' );
		self::assertContains( $nobody->status, array( 401, 403 ) );
	}

	// ----- Helpers. -----

	/** @return array<string,mixed> */
	private static function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-drafts-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
	}

	private static function json( mixed $value ): string {
		return (string) json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	}

	/** Nothing a request left behind may answer the next one. */
	private function newRequest(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array( self::SITE_USER => true, self::SECRETARY => true, self::VIEWER => true ) ) );
		$this->forget();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	private function account( int $user_id, string $role, string $participant_id ): void {
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), array_merge( array( $role => true ), array_fill_keys( Capabilities::all(), false ), array_fill_keys( Capabilities::role_defaults( $role ), true ) ) );
		$this->signed->userGroups[ $user_id ]  = array( 1 );
		$this->signed->links[ $user_id ]       = array( 'participant_id' => $participant_id, 'group_id' => 1, 'first_name' => ucfirst( $participant_id ), 'last_name' => 'Example' );
		$this->put( 'user_links', array( 'id' => 'link-' . $user_id, 'wp_user_id' => $user_id, 'participant_id' => $participant_id ) );
	}

	/** An administrator's phone with everything its account may do. */
	private function phone( int $user_id ): SignedDevice {
		$this->newRequest();
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$scopes                              = ( new ReflectionMethod( Mobile::class, 'admin_scopes' ) )->invoke( null, true );
		$this->newRequest();
		return RestRouteHarness::connect( $this->signed, 'device-' . $user_id, array( 'mode' => 'admin', 'wp_user_id' => $user_id, 'participant_id' => $this->signed->links[ $user_id ]['participant_id'], 'scopes' => implode( ' ', $scopes ) ) );
	}

	private function planner(): SignedDevice {
		return $this->phone( self::SITE_USER );
	}

	/** An administrator's phone that only reads the schedule. */
	private function viewer(): SignedDevice {
		return RestRouteHarness::connect( $this->signed, 'device-viewer', array( 'mode' => 'admin', 'wp_user_id' => self::VIEWER, 'participant_id' => 'dan', 'scopes' => 'schedule:read assignments:self' ) );
	}

	private function publisher( string $participant_id = 'ann', string $platform = 'android' ): SignedDevice {
		return RestRouteHarness::connect( $this->signed, "device-$platform-$participant_id", array( 'mode' => 'participant', 'participant_id' => $participant_id, 'platform' => $platform, 'scopes' => 'web' === $platform ? 'session:self assignments:self' : 'schedule:read assignments:self' ) );
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @param array<string,string>     $query
	 */
	private function send( SignedDevice $phone, string $method, string $route, ?array $body = null, array $query = array() ): RouteAnswer {
		$this->newRequest();
		$answer = RestRouteHarness::dispatch( RestRouteHarness::signed( $phone, $method, self::MOBILE . $route, null === $body ? null : self::json( $body ), $query ) );
		$this->newRequest();
		return $answer;
	}

	/**
	 * @param array<string,string> $query
	 * @return array<string,mixed>
	 */
	private function schedule( SignedDevice $phone, array $query = self::RANGE ): array {
		$answer = $this->send( $phone, 'GET', '/schedule', null, $query );
		self::assertSame( 200, $answer->status, $answer->errorMessage . implode( ', ', $this->logged ) );
		return $answer->json;
	}

	/** @return array<string,mixed> */
	private function assignments( SignedDevice $phone ): array {
		$answer = $this->send( $phone, 'GET', '/assignments', null, array( 'from' => '2030-01-10', 'to' => '2030-03-15' ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage . implode( ', ', $this->logged ) );
		return $answer->json;
	}

	/**
	 * A request from a browser that is signed in to WordPress.
	 *
	 * @param array<string,mixed>|null $body
	 * @param array<string,string>     $query
	 */
	private function browse( int $user_id, string $method, string $route, ?array $body = null, array $query = array() ): RouteAnswer {
		$this->newRequest();
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_sessions']        = array( $user_id => array( 'draft-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		$answer                              = RestRouteHarness::dispatch( RestRouteHarness::request( $method, self::CONSOLE . $route, null === $body ? null : self::json( $body ), $query ) );
		$this->newRequest();
		return $answer;
	}

	/** @return array<string,mixed> What the Coordinator's phone gets when it publishes February. */
	private function publish( string $kind ): array {
		$phone  = $this->planner();
		$detail = $this->send( $phone, 'GET', '/schedule-drafts', null, array( 'kind' => $kind, 'month' => '2030-02' ) );
		self::assertSame( 200, $detail->status, $detail->errorMessage );
		$answer = $this->send( $phone, 'POST', '/schedule-drafts/publish', array( 'kind' => $kind, 'month' => '2030-02', 'expectedToken' => $detail->json['stateToken'] ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage . implode( ', ', $this->logged ) );
		return $answer->json;
	}

	/**
	 * @param array<string,mixed> $week
	 * @return array<string,list<array<string,mixed>>> The assignments of each part.
	 */
	private function names( array $week ): array {
		return array_column( $week['parts'], 'assignments', 'id' );
	}

	private function part( string $id, string $week, int $number, string $title, string $type ): void {
		$this->put( 'meeting_parts', array( 'id' => $id, 'meeting_week_id' => $week, 'section' => 'treasures', 'part_number' => $number, 'title' => $title, 'part_type' => $type ) );
	}

	private function midweek( string $id, string $part, string $participant_id, string $role, int $draft = 1 ): void {
		$this->put( 'assignments', array( 'id' => $id, 'meeting_part_id' => $part, 'participant_id' => $participant_id, 'role' => $role, 'classroom' => 'main', 'is_draft' => $draft ) );
	}

	private function support( string $id, string $role, string $participant_id, int $draft = 1 ): void {
		$this->put( 'support_assignments', array( 'id' => $id, 'meeting_week_id' => self::FIRST, 'role' => $role, 'participant_id' => $participant_id, 'is_draft' => $draft ) );
	}

	private function service( string $id, string $date, string $participant_id, int $draft = 1 ): void {
		$this->put( 'service_schedule_assignments', array( 'id' => $id, 'kind' => 'weekday_group_lead', 'slot_key' => ( new DateTimeImmutable( $date ) )->format( 'o-\WW' ), 'assignment_date' => $date, 'group_id' => 1, 'participant_id' => $participant_id, 'is_draft' => $draft ) );
	}

	/** @param array<string,mixed> $columns */
	private function talk( string $id, string $date, array $columns ): void {
		$this->put( 'public_talks', $columns + array( 'id' => $id, 'date' => $date ) );
	}
}
