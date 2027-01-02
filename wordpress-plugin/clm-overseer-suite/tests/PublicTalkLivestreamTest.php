<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Away_Self_Service;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Domain\Weekend_Meetings;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Public_Talk_Schedule_Export;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';
require_once __DIR__ . '/support/RestRouteHarness.php';

/**
 * A weekend with a livestream from the branch office instead of a public talk
 * and the Watchtower study: a title and two prayers, and nothing else. On the
 * plugin's own tables, SQL and mobile routes, and as
 * contracts/fixtures/mobile-livestream-weekend-v1.json has it for the apps.
 *
 * Today is Thursday 10 January 2030; the weekend meetings are on Sundays.
 */
final class PublicTalkLivestreamTest extends TestCase {
	use DraftScheduleSite;

	private const SUNDAY = '2030-02-10';
	private const NEXT   = '2030-02-17';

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
		$this->openSite( ...Capabilities::coordinator_defaults() );
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$_SERVER['REMOTE_ADDR']       = '192.0.2.94';
		$this->signed                 = new SignedDeviceWpdb( $this->db );
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
	}

	protected function tearDown(): void {
		$this->newRequest();
		$this->closeSite();
		$GLOBALS['clm_test_actions']                = $this->actions;
		$GLOBALS['clm_test_registered_rest_routes'] = $this->routes;
		$GLOBALS['clm_test_timezone']               = $this->timezone;
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/** A notice that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	// ----- What the apps get. -----

	/** @return iterable<string,array{string,bool}> */
	public static function readers(): iterable {
		yield 'whoever plans the talks' => array( 'planner', true );
		yield 'everybody else' => array( 'publisher', false );
	}

	#[DataProvider( 'readers' )]
	public function test_the_apps_get_the_row_of_the_fixture( string $who, bool $plans ): void {
		$this->fixtureWeekend();
		self::assertSame( self::fixture()[ $who ], Public_Talks::mobile_projection( $this->row( array( 'id' => 'talk-livestream' ) ), $plans, $plans ) );
	}

	#[DataProvider( 'readers' )]
	public function test_the_schedule_route_sends_that_row_and_nothing_else_of_the_weekend( string $who, bool $plans ): void {
		$this->fixtureWeekend();
		$answer = $this->send( $plans ? $this->planner() : $this->publisher( 'ann' ), 'GET', '/schedule', null, array( 'from' => '2027-01-04', 'to' => '2027-01-31', 'meetings' => '1', 'drafts' => '1' ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage );
		self::assertCount( 1, $answer->json['publicTalks'] );
		$sent = $answer->json['publicTalks'][0];
		// The route adds to every row its hospitality, which nobody can offer here, and for whoever plans whether it is held.
		self::assertSame( array( 'canOffer' => false, 'arranged' => false, 'mine' => false ), array_intersect_key( $sent['hospitality'], array_flip( array( 'canOffer', 'arranged', 'mine' ) ) ) );
		self::assertNull( $sent['hospitalityHostId'] ?? null );
		self::assertSame( Public_Talks::mobile_projection( $this->row( array( 'id' => 'talk-livestream' ) ), $plans, $plans ), array_diff_key( $sent, array_flip( array( 'hospitality', 'hospitalityHostId', 'weekendCancelled', 'displacedByVisit' ) ) ), $who );
		self::assertSame( array( false, false ), array( $sent['weekendCancelled'] ?? false, $sent['displacedByVisit'] ?? false ) );
		self::assertSame( array(), $answer->json['weekends'] );
		self::assertSame( $plans, str_contains( self::json( $answer->json ), 'Ben Sample' ) );
	}

	/** The web app and older phones take 200 characters, and who prays matters most. */
	public function test_after_a_long_title_both_names_are_still_whole(): void {
		$long = str_repeat( 'Long title ', 18 ) . 'to';
		self::assertSame( 200, mb_strlen( $long ) );
		$this->person( 'gus', array( 'first_name' => 'Bartholomew-Maximilian', 'last_name' => 'Example-Featherstone' ) );
		$this->person( 'hal', array( 'first_name' => 'Constantine-Alexander', 'last_name' => 'Example-Montgomery' ) );
		$row = $this->row( $this->stream( self::SUNDAY, 'gus', 'hal', array( 'title' => $long ) ) );
		foreach ( array( '' => '', 'opening_prayer,closing_prayer' => ' (draft)' ) as $waits => $mark ) {
			$sent  = Public_Talks::mobile_projection( array( 'draft_roles' => $waits ) + $row, true, true );
			$names = " · Opening prayer: Bartholomew-Maximilian Example-Featherstone$mark · Closing prayer: Constantine-Alexander Example-Montgomery$mark";
			self::assertSame( 200, mb_strlen( $sent['title'] ) );
			self::assertStringEndsWith( $names, $sent['title'] );
			self::assertStringStartsWith( 'Long title Long title ', $sent['title'] );
			self::assertSame( $long, $sent['livestream']['title'] );
		}
	}

	public function test_a_prayer_nobody_has_yet_says_so_and_nobody_else_is_missing(): void {
		$sent = Public_Talks::mobile_projection( $this->row( $this->stream( self::SUNDAY, null, 'ben' ) ), true, true );
		self::assertSame( 'Programme from the branch office · Opening prayer: not assigned · Closing prayer: Ben Example (draft)', $sent['title'] );
		self::assertSame( array( null, null, 'ben', 'Ben Example' ), array_slice( array_values( $sent['livestream'] ), 1 ) );
		self::assertSame( array( 'Branch programme', 'Not needed', 'Not needed' ), array( $sent['speakerName'], $sent['chairmanName'], $sent['watchtowerReaderName'] ) );
	}

	public function test_an_ordinary_talk_is_sent_as_before(): void {
		$row    = $this->row( $this->talk( self::SUNDAY, array( 'talkNumber' => 12, 'title' => 'Example title', 'songNumber' => 40, 'hasMedia' => true, 'hospitality' => true, 'chairmanParticipantId' => 'ann' ) ) );
		$public = array(
			'id'                            => $row['id'],
			'date'                          => self::SUNDAY,
			'talkNumber'                    => 12,
			'title'                         => 'Example title',
			'speakerName'                   => 'Vic Visitor',
			'isLocal'                       => false,
			'speakerParticipantId'          => null,
			'chairmanParticipantId'         => 'ann',
			'chairmanName'                  => 'Ann Example',
			'watchtowerReaderParticipantId' => null,
			'watchtowerReaderName'          => null,
			'songNumber'                    => 40,
			'status'                        => 'planned',
			'rowVersion'                    => 1,
		);
		$more   = array(
			'speakerCongregation' => 'Hollybank',
			'hasMedia'            => true,
			'speakerStays'        => true,
			'hospitalityGroupIds' => array(),
			'outlineId'           => null,
			'customOutline'       => false,
			'assignmentLocked'    => true,
			'assignmentSource'    => 'manual',
		);
		$row['draft_roles'] = '';
		self::assertSame( $public, Public_Talks::mobile_projection( $row ) );
		self::assertSame( $public + $more, Public_Talks::mobile_projection( $row, true, true ) );
		// A row from before the column is a talk.
		self::assertSame( $public, Public_Talks::mobile_projection( array_diff_key( $row, array( 'kind' => 1, 'opening_prayer_participant_id' => 1, 'closing_prayer_participant_id' => 1 ) ) ) );
	}

	// ----- From a talk to a livestream, and back. -----

	public function test_a_talk_that_becomes_a_livestream_keeps_only_its_date_and_notes(): void {
		$outline = Public_Talk_Outlines::create_outline( array( 'number' => 902, 'title' => 'Outline of a talk' ) );
		$visitor = $this->talk( self::SUNDAY, array( 'outlineId' => $outline['id'], 'songNumber' => 40, 'speakerEmail' => 'vic@example.test', 'hasMedia' => true, 'mediaNotes' => 'Two pictures', 'hospitality' => true, 'hospitalityGroupIds' => array( 1 ), 'hospitalityHostId' => 'cal', 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben', 'notes' => 'Bring the long cable' ) );
		$this->db->query( "UPDATE wp_clm_public_talks SET status = 'confirmed'" );
		$local = $this->local( self::NEXT, 'dan', array( 'chairmanParticipantId' => 'eli' ) );
		foreach ( array( $visitor, $local ) as $talk ) {
			$before = $this->stored( $talk );
			$saved  = Public_Talks::update( $talk['id'], array( 'kind' => 'livestream', 'openingPrayerParticipantId' => 'fay' ) );
			$after  = $this->stored( $talk );
			self::assertSame( array( $talk['id'], $before['date'], 'livestream', 'planned' ), array( $after['id'], $after['date'], $after['kind'], $after['status'] ) );
			self::assertSame( 'Programme from the branch office', $after['title'] );
			self::assertSame( array( 'fay', null ), array( $after['opening_prayer_participant_id'], $after['closing_prayer_participant_id'] ) );
			$empty = array( 'talk_number', 'song_number', 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'outline_id', 'visiting_speaker_id' );
			self::assertSame( array_fill_keys( $empty, null ), array_intersect_key( array_replace( array_flip( $empty ), $after ), array_flip( $empty ) ) );
			self::assertSame( array( '0', '0', '0', '0', '' ), array( $after['is_local'], $after['has_media'], $after['hospitality'], $after['custom_outline'], $after['hospitality_group_ids'] ) );
			self::assertSame( array( '', '', '', '', null ), array( $saved['speakerName'], $saved['speakerCongregation'], $saved['speakerEmail'], $saved['mediaNotes'], $saved['hospitalityHostId'] ) );
			self::assertSame( array( 'livestream', 'fay', 'Fay Example', null, null ), array( $saved['kind'], $saved['openingPrayerParticipantId'], $saved['openingPrayerName'], $saved['closingPrayerParticipantId'], $saved['closingPrayerName'] ) );
			self::assertSame( (int) $before['row_version'] + 1, $saved['rowVersion'] );
			self::assertStringNotContainsString( 'Vic', self::json( $saved ) );
		}
		self::assertSame( 'Bring the long cable', Public_Talks::get( $visitor['id'] )['notes'] );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_public_talk_hosts' ) );
	}

	public function test_a_confirmed_talk_without_a_speaker_is_not_confirmed_as_a_livestream(): void {
		$talk = $this->talk( self::SUNDAY, array( 'speakerName' => '', 'speakerCongregation' => '', 'status' => 'confirmed' ) );
		self::assertSame( 'confirmed', $this->stored( $talk )['status'] );
		self::assertSame( 'planned', Public_Talks::update( $talk['id'], array( 'kind' => 'livestream' ) )['status'] );
		self::assertSame( 'planned', Public_Talks::update( $talk['id'], array( 'status' => 'invited' ) )['status'] );
		self::assertSame( 'planned', $this->stored( $talk )['status'] );
	}

	/** An edit screen sends the fields of the talk it had along with the choice. */
	public function test_what_is_sent_of_a_talk_with_the_choice_is_left_out(): void {
		$fields = array( 'title' => 'Special program', 'talkNumber' => 12, 'songNumber' => 40, 'isLocal' => true, 'speakerParticipantId' => 'dan', 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben', 'conductorParticipantId' => 'cal', 'hospitality' => true, 'hospitalityHostId' => 'eli', 'hasMedia' => true );
		$talk   = $this->stream( self::SUNDAY, 'ann', 'ben', $fields );
		$row    = $this->stored( $talk );
		self::assertSame( array( 'Special program', null, null, null, null, null, 'ann', 'ben' ), array_map( static fn( string $column ): ?string => $row[ $column ], array( 'title', 'talk_number', 'song_number', 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) ) );
		self::assertSame( array( '0', '0' ), array( $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_public_talk_hosts' ), $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_watchtower_conductors' ) ) );
	}

	public function test_without_a_title_it_is_called_like_the_special_event_of_that_day(): void {
		self::assertSame( 'Programme from the branch office', $this->stream( self::SUNDAY )['title'] );
		self::assertSame( 'Our own title', $this->stream( self::NEXT, null, null, array( 'title' => 'Our own title' ) )['title'] );
		$this->event( 'other', '2030-02-23', '2030-02-24', array( 'label' => 'Special program' ) );
		$stream = $this->stream( '2030-02-24' );
		self::assertSame( 'Special program', $stream['title'] );
		// A title that is taken out is found again, and one that is not sent stays.
		self::assertSame( 'Another one', Public_Talks::update( $stream['id'], array( 'title' => 'Another one' ) )['title'] );
		self::assertSame( 'Another one', Public_Talks::update( $stream['id'], array( 'openingPrayerParticipantId' => 'ann' ) )['title'] );
		self::assertSame( 'Special program', Public_Talks::update( $stream['id'], array( 'title' => ' ' ) )['title'] );
		// A circuit visit is not what a livestream is about.
		$this->event( 'circuit-visit', '2030-03-05', '2030-03-10', array( 'label' => 'Visit of the circuit overseer' ) );
		self::assertSame( 'Programme from the branch office', $this->stream( '2030-03-10' )['title'] );
	}

	public function test_of_several_events_the_shortest_names_the_livestream(): void {
		$this->event( 'other', '2030-02-02', '2030-02-28', array( 'label' => 'Invitation campaign' ) );
		$this->event( 'other', '2030-02-23', '2030-02-24', array( 'label' => 'Special program' ) );
		$this->event( 'other', '2030-02-18', '2030-02-24', array( 'label' => 'Week of activity' ) );
		$this->event( 'circuit-visit', '2030-02-24', '2030-02-24', array( 'label' => 'Visit of the circuit overseer' ) );
		self::assertSame( 'Special program', $this->stream( '2030-02-24' )['title'] );
		// The only one there is still names it.
		self::assertSame( 'Invitation campaign', $this->stream( self::SUNDAY )['title'] );
	}

	public function test_on_another_date_it_gets_the_name_of_that_date_and_keeps_a_title_of_its_own(): void {
		$this->event( 'other', '2030-02-23', '2030-02-24', array( 'label' => 'Special program' ) );
		$this->event( 'other', '2030-03-10', '2030-03-10', array( 'label' => 'Special talk' ) );
		$id   = $this->stream( '2030-02-24' )['id'];
		$move = static fn( string $date, array $more = array() ): string => Public_Talks::update( $id, array( 'date' => $date ) + $more )['title'];
		self::assertSame( 'Special talk', $move( '2030-03-10' ) );
		// The form sends the title it shows along.
		self::assertSame( 'Programme from the branch office', $move( self::NEXT, array( 'kind' => 'livestream', 'title' => 'Special talk' ) ) );
		self::assertSame( 'Special program', $move( '2030-02-24' ) );
		// A title that somebody chose stays, whether it is written with the new date or was there before.
		self::assertSame( 'Our own title', $move( self::NEXT, array( 'title' => 'Our own title' ) ) );
		self::assertSame( 'Our own title', $move( '2030-03-10' ) );
		// So does the name of an event that is written on another date.
		self::assertSame( 'Special program', $move( self::NEXT, array( 'title' => 'Special program' ) ) );
		self::assertSame( 'Special program', $move( '2030-03-10', array( 'title' => 'Special program' ) ) );
		// Without another date nothing is looked up.
		self::assertSame( 'Special program', $move( '2030-03-10', array( 'openingPrayerParticipantId' => 'ann' ) ) );
	}

	public function test_a_livestream_that_becomes_a_talk_keeps_only_its_date_and_notes(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben', array( 'title' => 'Special program', 'notes' => 'Bring the long cable' ) );
		$saved  = Public_Talks::update( $stream['id'], array( 'kind' => 'talk', 'isLocal' => true, 'speakerParticipantId' => 'dan', 'chairmanParticipantId' => 'ann' ) );
		self::assertSame( array( 'talk', '', 'dan', 'ann', null, null, 'Bring the long cable' ), array( $saved['kind'], $saved['title'], $saved['speakerParticipantId'], $saved['chairmanParticipantId'], $saved['openingPrayerParticipantId'], $saved['closingPrayerParticipantId'], $saved['notes'] ) );
		self::assertArrayNotHasKey( 'livestream', Public_Talks::mobile_projection( $this->row( $stream ), true, true ) );

		$other = Public_Talks::update( $this->stream( self::NEXT, 'ann' )['id'], array( 'kind' => 'talk', 'isLocal' => false, 'speakerName' => 'Vic Visitor', 'title' => 'Walk With God' ) );
		self::assertSame( array( 'talk', 'Walk With God', 'Vic Visitor', null ), array( $other['kind'], $other['title'], $other['speakerName'], $other['openingPrayerParticipantId'] ) );
		// Nobody prays at a talk.
		self::assertNull( Public_Talks::update( $other['id'], array( 'openingPrayerParticipantId' => 'cal' ) )['openingPrayerParticipantId'] );
	}

	/** @return iterable<string,array{array<string,mixed>}> */
	public static function fieldsOfATalk(): iterable {
		yield 'a chairman' => array( array( 'chairmanParticipantId' => 'ann' ) );
		yield 'a reader' => array( array( 'watchtowerReaderParticipantId' => 'ann' ) );
		yield 'a local speaker' => array( array( 'isLocal' => true, 'speakerParticipantId' => 'dan' ) );
		yield 'a visiting speaker' => array( array( 'isLocal' => false, 'speakerName' => 'Vic Visitor' ) );
	}

	/** @param array<string,mixed> $fields */
	#[DataProvider( 'fieldsOfATalk' )]
	public function test_a_page_that_does_not_know_livestreams_cannot_make_a_talk_of_one( array $fields ): void {
		$stream = $this->stream( self::SUNDAY, 'cal', 'ben' );
		$before = $this->stored( $stream );
		$error  = $this->refusal( static fn() => Public_Talks::update( $stream['id'], $fields ) );
		self::assertSame( array( 409, 'talk_assignment_conflict', Public_Talks::LIVESTREAM_HAS_PRAYERS_ONLY ), array( $error->status(), $error->error_code(), $error->getMessage() ) );
		self::assertSame( $before, $this->stored( $stream ) );
	}

	public function test_a_page_that_does_not_know_livestreams_and_sends_it_back_changes_nothing(): void {
		$stream = $this->stream( self::SUNDAY, 'cal', 'ben', array( 'title' => 'Special program' ) );
		$form   = array_intersect_key( Public_Talks::get( $stream['id'] ), array_flip( array( 'date', 'talkNumber', 'title', 'isLocal', 'speakerName', 'speakerCongregation', 'speakerEmail', 'songNumber', 'hasMedia', 'mediaNotes', 'hospitality', 'status', 'notes', 'chairmanParticipantId', 'watchtowerReaderParticipantId', 'hospitalityHostId' ) ) );
		$keep   = array_diff_key( $this->stored( $stream ), array( 'row_version' => 1, 'updated_at' => 1, 'speaker_payload_encrypted' => 1, 'speaker_payload_key_id' => 1 ) );
		Public_Talks::update( $stream['id'], $form );
		self::assertSame( $keep, array_intersect_key( $this->stored( $stream ), $keep ) );
	}

	// ----- One weekend, one programme. -----

	public function test_it_is_only_on_the_weekend_meeting_day(): void {
		$error = $this->refusal( fn() => $this->stream( '2030-02-09' ) );
		self::assertSame( array( 409, 'talk_assignment_not_sunday' ), array( $error->status(), $error->error_code() ) );
		self::assertStringContainsString( 'Sunday', $error->getMessage() );
		$stream = $this->stream( self::SUNDAY );
		self::assertSame( 'talk_assignment_not_sunday', $this->refusal( static fn() => Public_Talks::update( $stream['id'], array( 'date' => '2030-02-13' ) ) )->error_code() );
		// A talk on another day cannot become one there.
		$talk = $this->talk( '2030-02-16' );
		self::assertSame( 'talk_assignment_not_sunday', $this->refusal( static fn() => Public_Talks::update( $talk['id'], array( 'kind' => 'livestream' ) ) )->error_code() );
	}

	public function test_two_different_brothers_pray(): void {
		self::assertSame( 'talk_assignment_conflict', $this->refusal( fn() => $this->stream( self::SUNDAY, 'ann', 'ann' ) )->error_code() );
		$stream = $this->stream( self::SUNDAY, 'ann' );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Public_Talks::update( $stream['id'], array( 'closingPrayerParticipantId' => 'ann' ) ) )->error_code() );
		// They may change places in one save.
		Public_Talks::update( $stream['id'], array( 'closingPrayerParticipantId' => 'ben' ) );
		$saved = Public_Talks::update( $stream['id'], array( 'openingPrayerParticipantId' => 'ben', 'closingPrayerParticipantId' => 'ann' ) );
		self::assertSame( array( 'ben', 'ann' ), array( $saved['openingPrayerParticipantId'], $saved['closingPrayerParticipantId'] ) );
	}

	public function test_a_talk_and_a_livestream_never_share_a_date(): void {
		$talk   = $this->talk( self::SUNDAY );
		$stream = $this->stream( self::NEXT );
		$taken  = fn( callable $do ): array => array( $this->refusal( $do )->status(), $this->refusal( $do )->error_code() );
		$no     = array( 409, 'talk_date_taken' );
		self::assertSame( $no, $taken( fn() => $this->stream( self::SUNDAY ) ) );
		self::assertSame( $no, $taken( fn() => $this->talk( self::NEXT ) ) );
		self::assertSame( $no, $taken( fn() => $this->stream( self::NEXT ) ) );
		self::assertSame( $no, $taken( static fn() => Public_Talks::update( $stream['id'], array( 'date' => self::SUNDAY ) ) ) );
		self::assertSame( $no, $taken( static fn() => Public_Talks::update( $talk['id'], array( 'date' => self::NEXT ) ) ) );
		self::assertStringContainsString( 'branch programme', $this->refusal( fn() => $this->talk( self::NEXT ) )->getMessage() );
		// Two talks on one date were possible before, but then neither can become a livestream.
		$second = $this->talk( self::SUNDAY, array( 'speakerName' => 'Will Visitor' ) );
		self::assertSame( $no, $taken( static fn() => Public_Talks::update( $second['id'], array( 'kind' => 'livestream' ) ) ) );
		self::assertSame( '3', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_public_talks' ) );
	}

	public function test_a_cancelled_one_leaves_its_date_free_until_it_is_planned_again(): void {
		$talk = $this->talk( self::SUNDAY );
		Public_Talks::update( $talk['id'], array( 'status' => 'cancelled' ) );
		$stream = $this->stream( self::SUNDAY );
		self::assertSame( 'talk_date_taken', $this->refusal( static fn() => Public_Talks::update( $talk['id'], array( 'status' => 'planned' ) ) )->error_code() );
		Public_Talks::update( $stream['id'], array( 'status' => 'cancelled' ) );
		self::assertSame( 'planned', Public_Talks::update( $talk['id'], array( 'status' => 'planned' ) )['status'] );
		self::assertSame( 'talk_date_taken', $this->refusal( static fn() => Public_Talks::update( $stream['id'], array( 'status' => 'planned' ) ) )->error_code() );
	}

	// ----- Who may pray. -----

	/** @return iterable<string,array{array<string,mixed>,bool}> */
	public static function brothers(): iterable {
		$none = array( 'is_elder' => 0, 'is_approved_prayer' => 0, 'is_approved_sunday_chairman' => 0, 'is_approved_watchtower_reader' => 0 );
		yield 'approved for prayer, with no other approval' => array( array( 'is_approved_prayer' => 1 ) + $none, true );
		yield 'an elder approved as chairman and reader, not for prayer' => array( array( 'is_elder' => 1, 'is_approved_sunday_chairman' => 1, 'is_approved_watchtower_reader' => 1 ) + $none, false );
		yield 'a sister' => array( array( 'gender' => 'F', 'is_approved_prayer' => 1 ) + $none, false );
		yield 'marked do not use' => array( array( 'is_excluded_from_meeting_parts' => 1 ), false );
		yield 'not active' => array( array( 'active' => 0 ), false );
		yield 'gone by then' => array( array( 'leave_date' => '2030-02-09' ), false );
		yield 'there on his last day' => array( array( 'leave_date' => self::SUNDAY ), true );
		yield 'away that week' => array( array( 'away_periods' => '[{"start":"2030-02-08","end":"2030-02-12","days":"both","note":""}]' ), false );
		yield 'away only for the midweek meeting' => array( array( 'away_periods' => '[{"start":"2030-02-08","end":"2030-02-12","days":"midweek","note":""}]' ), true );
	}

	/** @param array<string,mixed> $columns */
	#[DataProvider( 'brothers' )]
	public function test_a_prayer_is_given_by_a_brother_who_is_approved_for_it_and_there( array $columns, bool $may ): void {
		$this->person( 'gus', $columns );
		self::assertSame( $may, in_array( 'gus', array_column( Public_Talks::assignment_candidates( self::SUNDAY )['weekendPrayers'], 'id' ), true ) );
		foreach ( array( array( 'gus', null ), array( null, 'gus' ) ) as [ $opening, $closing ] ) {
			if ( ! $may ) {
				$error = $this->refusal( fn() => $this->stream( self::SUNDAY, $opening, $closing ) );
				self::assertSame( array( 409, 'talk_assignee_ineligible' ), array( $error->status(), $error->error_code() ) );
				continue;
			}
			$stream = $this->stream( self::SUNDAY, $opening, $closing );
			self::assertSame( array( $opening, $closing ), array( $stream['openingPrayerParticipantId'], $stream['closingPrayerParticipantId'] ) );
			Public_Talks::delete( $stream['id'] );
		}
	}

	public function test_nobody_prays_who_speaks_in_another_congregation_that_day(): void {
		$this->put( 'public_talk_away', array( 'id' => 'away-1', 'date' => self::SUNDAY, 'participant_id' => 'ann', 'destination' => 'Riverside' ) );
		self::assertSame( array( 'ben', 'cal', 'dan', 'eli', 'fay' ), array_column( Public_Talks::assignment_candidates( self::SUNDAY )['weekendPrayers'], 'id' ) );
		self::assertSame( 409, $this->refusal( fn() => $this->stream( self::SUNDAY, 'ann' ) )->status() );
		// And on a day without a weekend meeting there is nobody to choose.
		self::assertSame( array(), Public_Talks::assignment_candidates( '2030-02-13' )['weekendPrayers'] );
	}

	// ----- Drafts. -----

	public function test_a_new_livestream_waits_with_its_prayers_until_the_month_is_published(): void {
		$waits = $this->stream( self::SUNDAY, 'ann' );
		self::assertSame( array( 'speaker', 'openingPrayer' ), $waits['draftRoles'] );
		self::assertSame( 'speaker,opening_prayer', $this->stored( $waits )['draft_roles'] );
		self::assertSame( array( 'speaker', 'openingPrayer', 'closingPrayer' ), Public_Talks::update( $waits['id'], array( 'closingPrayerParticipantId' => 'ben' ) )['draftRoles'] );
		self::assertSame( array(), $this->told() );

		$this->publishMonth( 'publicTalks', '2030-02' );
		self::assertArrayNotHasKey( 'draftRoles', $this->stream( self::NEXT, 'cal', 'dan', array( 'title' => 'Special program' ) ) );
		self::assertSame( array( 'cal: Opening prayer (Special program) on Sun 17 Feb 2030.', 'dan: Closing prayer (Special program) on Sun 17 Feb 2030.' ), $this->told() );
		// Whoever comes in place of a name that waits goes on waiting.
		self::assertSame( array( 'speaker', 'openingPrayer', 'closingPrayer' ), Public_Talks::update( $waits['id'], array( 'openingPrayerParticipantId' => 'eli' ) )['draftRoles'] );
		self::assertSame( array(), $this->told() );
	}

	public function test_what_waits_after_a_change_from_a_talk_and_back(): void {
		$people = array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben' );
		// Everybody knows of the talk: that there is a livestream shows at once, and the new names wait.
		$seen = $this->seen( $this->talk( self::SUNDAY, $people ) );
		self::assertSame( array( 'openingPrayer' ), Public_Talks::update( $seen['id'], array( 'kind' => 'livestream', 'openingPrayerParticipantId' => 'cal' ) )['draftRoles'] );
		self::assertFalse( Public_Talks::is_hidden_from_publishers( $this->row( $seen ) ) );
		// The talk waits, and so does the livestream; the chairman and the reader leave nothing behind.
		$waits = $this->talk( self::NEXT, $people );
		self::assertSame( array( 'speaker', 'closingPrayer' ), Public_Talks::update( $waits['id'], array( 'kind' => 'livestream', 'closingPrayerParticipantId' => 'cal' ) )['draftRoles'] );
		self::assertSame( array( 'speaker', 'chairman' ), Public_Talks::update( $waits['id'], array( 'kind' => 'talk', 'speakerName' => 'Will Visitor', 'chairmanParticipantId' => 'dan' ) )['draftRoles'] );

		// In a published month a speaker chosen by auto-fill waits; the livestream in his place does not.
		$this->publishMonth( 'publicTalks', '2030-03' );
		$filled = $this->local( '2030-03-10', 'dan' );
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker' WHERE id = '{$filled['id']}'" );
		self::assertArrayNotHasKey( 'draftRoles', Public_Talks::update( $filled['id'], array( 'kind' => 'livestream', 'openingPrayerParticipantId' => 'ann' ) ) );
	}

	public function test_a_livestream_that_waits_does_not_exist_for_publishers(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben' );
		self::assertTrue( Public_Talks::is_hidden_from_publishers( $this->row( $stream ) ) );
		// Also when only the livestream itself waits: its prayers would say that there is no talk.
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker'" );
		self::assertTrue( Public_Talks::is_hidden_from_publishers( $this->row( $stream ) ) );
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'opening_prayer'" );
		self::assertFalse( Public_Talks::is_hidden_from_publishers( $this->row( $stream ) ) );
		foreach ( array( false, true ) as $manager ) {
			$sent = Public_Talks::mobile_projection( $this->row( $stream ), $manager );
			self::assertSame( array( null, null, 'ben', 'Ben Example' ), array_slice( array_values( $sent['livestream'] ), 1 ) );
			self::assertSame( array( 'openingPrayer' ), $sent['draftRoles'] );
			self::assertStringNotContainsString( 'Ann Example', self::json( $sent ) );
			self::assertStringNotContainsString( '"ann"', self::json( $sent ) );
		}
	}

	public function test_what_waits_is_listed_with_the_words_of_the_notice(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben', array( 'title' => 'Special program' ) );
		$picks  = Public_Talks::draft_picks( '2030-02', '2030-02' );
		self::assertSame( array( $stream['id'] . ':speaker', $stream['id'] . ':opening_prayer', $stream['id'] . ':closing_prayer' ), array_column( $picks, 'key' ) );
		self::assertSame(
			array(
				array( self::SUNDAY, true, '', 'Special program', 'Branch programme', '' ),
				array( self::SUNDAY, true, 'ann', 'Ann Example', 'Opening prayer', 'Special program' ),
				array( self::SUNDAY, true, 'ben', 'Ben Example', 'Closing prayer', 'Special program' ),
			),
			array_map( static fn( array $pick ): array => array_map( static fn( string $key ): mixed => $pick[ $key ], array( 'date', 'held', 'participantId', 'name', 'label', 'context' ) ), $picks )
		);
	}

	/** Moved into a published month a livestream goes on waiting, and nobody hears of a prayer that nobody can see. */
	public function test_a_prayer_waits_for_as_long_as_its_livestream(): void {
		$stream = $this->stream( '2030-03-10', 'ann' );
		$this->publishMonth( 'publicTalks', '2030-02' );
		$this->told();
		self::assertSame( array( 'speaker', 'openingPrayer' ), Public_Talks::update( $stream['id'], array( 'date' => self::NEXT ) )['draftRoles'] );
		self::assertSame( array( 'speaker', 'openingPrayer', 'closingPrayer' ), Public_Talks::update( $stream['id'], array( 'closingPrayerParticipantId' => 'ben' ) )['draftRoles'] );
		self::assertSame( array(), $this->told() );
		$this->publish( '2030-02' );
		self::assertSame( array( 'ann: Opening prayer on Sun 17 Feb 2030.', 'ben: Closing prayer on Sun 17 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	/** Publish tells the regular conductor that he has no part that day, so he is counted, and somebody tells him when he has no app. */
	public function test_the_conductor_whose_part_a_waiting_livestream_takes_is_counted(): void {
		$this->regular( 'fay' );
		$this->stream( self::SUNDAY, 'ann' );
		$draft = static function (): array {
			$detail = Schedule_Drafts::detail( 'publicTalks', '2030-02' );
			$line   = array_column( $detail['picks'], null, 'label' )['Branch programme'];
			return array( $detail['people'], $detail['withoutApp'], $line['context'], $line['noApp'] );
		};
		self::assertSame( array( 2, 0, 'Fay Example does not conduct that day', false ), $draft() );
		$token = Schedule_Drafts::detail( 'publicTalks', '2030-02' )['stateToken'];
		$this->db->query( "DELETE FROM wp_clm_mobile_devices WHERE participant_id = 'fay'" );
		self::assertSame( array( 2, 1, 'Fay Example does not conduct that day (no app)', false ), $draft() );
		$detail = Schedule_Drafts::detail( 'publicTalks', '2030-02' );
		self::assertSame( $token, $detail['stateToken'] );
		self::assertSame( array( array( 'Fay Example', 'Watchtower conductor', 'no longer assigned' ) ), array_map( static fn( array $line ): array => array( $line['name'], $line['label'], $line['context'] ), $detail['offlineFollowUp'] ) );
		$published = $this->publish( '2030-02' );
		self::assertSame( array( 1, 1, $detail['offlineFollowUp'] ), array( $published['told'], $published['withoutApp'], $published['offlineFollowUp'] ) );
		self::assertContains( 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.', $this->told() );
	}

	/** Also when another brother was chosen for that week and waits as well: he hears nothing. */
	public function test_a_waiting_conductor_beside_a_waiting_livestream_hears_nothing(): void {
		$this->regular( 'fay' );
		$talk = $this->talk( self::SUNDAY, array( 'conductorParticipantId' => 'ben' ) );
		Public_Talks::update( $talk['id'], array( 'kind' => 'livestream', 'openingPrayerParticipantId' => 'ann' ) );
		self::assertSame( 2, Schedule_Drafts::detail( 'publicTalks', '2030-02' )['people'] );
		self::assertSame( 2, $this->publish( '2030-02' )['told'] );
		self::assertSame( array( 'ann: Opening prayer on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	// ----- Notices. -----

	public function test_whoever_gets_or_loses_a_prayer_is_told(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben', array( 'title' => 'Special program' ) );
		self::assertSame( array( 'ann: Opening prayer (Special program) on Sun 10 Feb 2030.', 'ben: Closing prayer (Special program) on Sun 10 Feb 2030.' ), $this->told() );
		Public_Talks::update( $stream['id'], array( 'openingPrayerParticipantId' => 'cal' ) );
		self::assertSame( array( 'ann: You are no longer assigned to Opening prayer (Special program) on Sun 10 Feb 2030.', 'cal: Opening prayer (Special program) on Sun 10 Feb 2030.' ), $this->told() );
		// Another title is no news for them.
		Public_Talks::update( $stream['id'], array( 'title' => 'Another title' ) );
		self::assertSame( array(), $this->told() );
		Public_Talks::update( $stream['id'], array( 'date' => self::NEXT ) );
		$moved = $this->told();
		self::assertCount( 2, $moved );
		foreach ( array( 'ben: Closing prayer', 'cal: Opening prayer' ) as $index => $who ) {
			self::assertStringStartsWith( $who, $moved[ $index ] );
			self::assertStringContainsString( '10 Feb', $moved[ $index ] );
			self::assertStringContainsString( '17 Feb', $moved[ $index ] );
		}
		Public_Talks::update( $stream['id'], array( 'closingPrayerParticipantId' => null ) );
		self::assertSame( array( 'ben: You are no longer assigned to Closing prayer (Another title) on Sun 17 Feb 2030.' ), $this->told() );
		Public_Talks::update( $stream['id'], array( 'status' => 'cancelled' ) );
		self::assertSame( array( 'cal: You are no longer assigned to Opening prayer (Another title) on Sun 17 Feb 2030.' ), $this->told() );
	}

	public function test_when_a_talk_becomes_a_livestream_everybody_who_loses_his_part_is_told(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$this->regular( 'fay' );
		$talk = $this->local( self::SUNDAY, 'dan', array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben' ) );
		$this->told();
		Public_Talks::update( $talk['id'], array( 'kind' => 'livestream', 'title' => 'Special program', 'openingPrayerParticipantId' => 'ann' ) );
		self::assertSame(
			array( 'ann: Opening prayer on Sun 10 Feb 2030.', 'ann: You are no longer assigned to Weekend meeting chairman on Sun 10 Feb 2030.', 'ben: You are no longer assigned to Watchtower reader on Sun 10 Feb 2030.', 'dan: You are no longer assigned to Public talk speaker on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ),
			$this->withoutTitles( $this->told() )
		);
		// And back.
		Public_Talks::update( $talk['id'], array( 'kind' => 'talk', 'speakerName' => 'Vic Visitor' ) );
		self::assertSame( array( 'ann: You are no longer assigned to Opening prayer on Sun 10 Feb 2030.', 'fay: Watchtower conductor on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	public function test_the_conductor_is_told_that_he_has_no_part_and_that_he_has_one_again(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$this->regular( 'fay' );
		$not   = static fn( string $day ): string => "fay: You are no longer assigned to Watchtower conductor on Sun $day Feb 2030.";
		$again = static fn( string $day ): string => "fay: Watchtower conductor on Sun $day Feb 2030.";
		$id    = $this->stream( self::SUNDAY )['id'];
		self::assertSame( array( $not( '10' ) ), $this->told() );
		Public_Talks::update( $id, array( 'title' => 'Another title' ) );
		self::assertSame( array(), $this->told() );
		Public_Talks::update( $id, array( 'date' => self::NEXT ) );
		self::assertSame( array( $again( '10' ), $not( '17' ) ), $this->told() );
		Public_Talks::update( $id, array( 'status' => 'cancelled' ) );
		self::assertSame( array( $again( '17' ) ), $this->told() );
		Public_Talks::update( $id, array( 'status' => 'planned' ) );
		self::assertSame( array( $not( '17' ) ), $this->told() );
		Public_Talks::delete( $id );
		self::assertSame( array( $again( '17' ) ), $this->told() );
	}

	public function test_publish_tells_the_conductor_once_and_not_before(): void {
		$this->regular( 'fay' );
		// Everybody sees Eli in that week, and Fay in the next, where somebody else waits.
		Watchtower_Conductors::choose( self::SUNDAY, 'eli', null );
		$this->db->query( 'UPDATE wp_clm_watchtower_conductors SET is_draft = 0' );
		Watchtower_Conductors::choose( self::NEXT, 'dan', null );
		$this->stream( self::SUNDAY, 'ann' );
		$this->stream( self::NEXT, 'ben' );
		self::assertSame( array(), $this->told() );
		$this->publish( '2030-02' );
		self::assertSame(
			array( 'ann: Opening prayer on Sun 10 Feb 2030.', 'ben: Opening prayer on Sun 17 Feb 2030.', 'eli: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 17 Feb 2030.' ),
			$this->withoutTitles( $this->told() )
		);
		self::assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM wp_clm_public_talks WHERE draft_roles <> ''" ) );
	}

	// ----- Nobody conducts, and the circuit overseer gives no talk. -----

	public function test_a_weekend_with_a_livestream_has_no_conductor(): void {
		$this->regular( 'fay' );
		$this->talk( self::NEXT );
		$stream = $this->stream( self::SUNDAY );
		$dates  = static fn( bool $with_drafts ): array => array_keys( Watchtower_Conductors::for_dates( array( self::SUNDAY, self::NEXT ), true, $with_drafts ) );
		// It waits: whoever plans sees it, and everybody else still sees the conductor.
		self::assertSame( array( array( self::SUNDAY, self::NEXT ), array( self::NEXT ) ), array( $dates( false ), $dates( true ) ) );
		self::assertSame( array( array(), array( self::SUNDAY => true ) ), array( Public_Talks::livestream_dates( array( self::SUNDAY, self::NEXT ) ), Public_Talks::livestream_dates( array( self::SUNDAY, self::NEXT ), true ) ) );
		self::assertSame( array( 409, 'conductor_no_meeting' ), array( $this->refusal( static fn() => Watchtower_Conductors::choose( self::SUNDAY, 'ann', null ) )->status(), $this->refusal( static fn() => Watchtower_Conductors::candidates( self::SUNDAY ) )->error_code() ) );
		$this->seen( $stream );
		self::assertSame( array( array( self::NEXT ), array( self::NEXT ) ), array( $dates( false ), $dates( true ) ) );
		self::assertNotContains( self::SUNDAY, array_column( Weekend_Meetings::between( '2030-02-01', '2030-02-28', true, true ), 'date' ) );
		self::assertNotContains( self::SUNDAY, Watchtower_Conductors::dates_for( 'fay', '2030-02-01', '2030-02-28' ) );
		// The regular conductor may pray there.
		self::assertSame( 'fay', Public_Talks::update( $stream['id'], array( 'openingPrayerParticipantId' => 'fay' ) )['openingPrayerParticipantId'] );
		// Cancelled, it is a weekend like any other.
		Public_Talks::update( $stream['id'], array( 'status' => 'cancelled' ) );
		self::assertSame( array( self::SUNDAY, self::NEXT ), $dates( false ) );
	}

	public function test_a_brother_chosen_to_conduct_that_week_is_checked_again_when_the_talk_is_back(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$this->regular( 'fay' );
		$talk = $this->talk( self::SUNDAY );
		Watchtower_Conductors::choose( self::SUNDAY, 'ann', null );
		Public_Talks::update( $talk['id'], array( 'kind' => 'livestream' ) );
		$error = $this->refusal( static fn() => Public_Talks::update( $talk['id'], array( 'kind' => 'talk', 'speakerName' => 'Vic Visitor', 'chairmanParticipantId' => 'ann' ) ) );
		self::assertSame( 'talk_assignment_conflict', $error->error_code() );
		self::assertStringContainsString( 'Ann Example conducts the Watchtower study', $error->getMessage() );
		self::assertSame( 'livestream', $this->stored( $talk )['kind'] );
		Public_Talks::update( $talk['id'], array( 'kind' => 'talk', 'speakerName' => 'Vic Visitor' ) );
		self::assertSame( 'ann', Watchtower_Conductors::for_dates( array( self::SUNDAY ) )[ self::SUNDAY ]['participantId'] );
	}

	public function test_in_a_circuit_visit_a_livestream_takes_the_place_of_his_talk(): void {
		$this->event( 'circuit-visit', '2030-02-05', self::SUNDAY, array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$stream = $this->stream( self::SUNDAY, 'ann' );
		$talk   = array( 'id' => $stream['id'], 'date' => self::SUNDAY, 'status' => 'planned' );
		self::assertSame( array( array( self::SUNDAY ), array() ), array( array_keys( Weekend_Meetings::visits( array( self::SUNDAY ) ) ), array_keys( Weekend_Meetings::visits( array( self::SUNDAY ), true ) ) ) );
		// It is held as planned.
		self::assertSame( array( array(), array() ), array( Weekend_Meetings::talks_not_held( array( $talk ) ), Weekend_Meetings::parts_not_held( array( self::SUNDAY ) ) ) );
		self::assertFalse( Weekend_Meetings::displaces( Weekend_Meetings::visits( array( self::SUNDAY ), true )[ self::SUNDAY ] ?? null, $talk ) );
		$this->publish( '2030-02' );
		self::assertSame( array( 'ann: Opening prayer on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
		self::assertSame( array(), Weekend_Meetings::visits( array( self::SUNDAY ) ) );
	}

	public function test_saving_an_event_says_that_a_livestream_is_planned_then(): void {
		$this->stream( self::SUNDAY, 'ann' );
		$this->stream( self::NEXT, 'ben' );
		$visit = Events::create( array( 'type' => 'circuit-visit', 'label' => 'Visit', 'startDate' => '2030-02-05', 'endDate' => self::SUNDAY, 'cancelsMidweek' => false, 'cancelsWeekend' => false ) );
		self::assertStringContainsString( 'A branch programme is planned for', $visit['talkNotice'] );
		self::assertStringContainsString( 'gives no public talk that day', $visit['talkNotice'] );
		$assembly = Events::create( array( 'type' => 'other', 'label' => 'Hall closed', 'startDate' => '2030-02-16', 'endDate' => self::NEXT, 'cancelsMidweek' => false, 'cancelsWeekend' => true ) );
		self::assertStringContainsString( 'its two prayers fall away', $assembly['talkNotice'] );
		// Then nobody has to come.
		self::assertSame( array( Weekend_Meetings::WHOLE_MEETING ), array_values( Weekend_Meetings::talks_not_held( array( array( 'id' => 'x', 'date' => self::NEXT ) ) ) ) );
		self::assertSame( array( 'ann' => true, 'ben' => false ), array_diff_key( array_column( Public_Talks::draft_picks( '2030-02', '2030-02' ), 'held', 'participantId' ), array( '' => 1 ) ) );
	}

	// ----- Phones. -----

	public function test_his_own_prayer_has_its_role_and_the_plain_title(): void {
		$fixture = self::fixture();
		$this->fixtureWeekend( array( 'draft_roles' => '' ) );
		$phone  = $this->publisher( 'p-adam' );
		$answer = $this->send( $phone, 'GET', '/assignments', null, array( 'from' => '2027-01-04', 'to' => '2027-01-31' ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage );
		$item = $answer->json['overview']['items'][0];
		self::assertCount( 1, $answer->json['overview']['items'] );
		self::assertSame( $fixture['ownPart'], array_intersect_key( array_replace( $fixture['ownPart'], $item ), $fixture['ownPart'] ) );
		self::assertSame( array( '2027-01-10', null ), array( $item['occurrenceDate'], $item['needsReviewReason'] ?? null ) );
		self::assertSame( array( array( 'talkId' => 'talk-livestream', 'date' => '2027-01-10', 'talkNumber' => null, 'title' => 'Special program', 'status' => 'planned', 'role' => 'opening_prayer', 'roleLabel' => 'Opening prayer' ) ), $answer->json['publicTalkAssignments'] );
		// It is also the congregation's next weekend programme, for whoever has no part in it.
		$others = $this->send( $this->publisher( 'cal' ), 'GET', '/assignments', null, array( 'from' => '2027-01-04', 'to' => '2027-01-31' ) )->json;
		self::assertSame( array(), $others['overview']['items'] );
		self::assertSame( array( 'talk-livestream', array( 'title' => 'Special program', 'openingPrayerParticipantId' => 'p-adam', 'openingPrayerName' => 'Adam Example', 'closingPrayerParticipantId' => 'p-ben', 'closingPrayerName' => 'Ben Sample' ) ), array( $others['nextPublicTalk']['id'], $others['nextPublicTalk']['livestream'] ) );
	}

	public function test_a_prayer_that_waits_is_on_nobodys_phone(): void {
		$this->fixtureWeekend();
		$range  = array( 'from' => '2027-01-04', 'to' => '2027-01-31' );
		$answer = $this->send( $this->publisher( 'p-ben' ), 'GET', '/assignments', null, $range )->json;
		self::assertSame( array(), $answer['overview']['items'] );
		self::assertNull( $answer['nextPublicTalk']['livestream']['closingPrayerParticipantId'] );
		// Of a livestream that waits itself, nothing at all is sent.
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker,closing_prayer'" );
		$answer = $this->send( $this->publisher( 'p-adam' ), 'GET', '/assignments', null, $range )->json;
		self::assertSame( array( array(), null ), array( $answer['overview']['items'], $answer['nextPublicTalk'] ) );
		self::assertSame( array(), $this->send( $this->publisher( 'p-adam' ), 'GET', '/schedule', null, $range )->json['publicTalks'] );
	}

	public function test_a_phone_adds_changes_and_makes_a_livestream_with_exactly_its_keys(): void {
		$change = self::fixture()['change'];
		$this->today( '2027-01-04' );
		$this->person( 'p-adam', array( 'first_name' => 'Adam' ) );
		$this->person( 'p-ben', array( 'first_name' => 'Ben', 'last_name' => 'Sample' ) );
		$phone = $this->planner();
		$added = $this->send( $phone, 'POST', '/public-talks', $change['create'] );
		self::assertSame( 201, $added->status, $added->errorMessage );
		self::assertSame( array( 'title' => 'Programme from the branch office', 'openingPrayerParticipantId' => 'p-adam', 'openingPrayerName' => 'Adam Example', 'closingPrayerParticipantId' => 'p-ben', 'closingPrayerName' => 'Ben Sample' ), $added->json['talk']['livestream'] );
		$id = $added->json['talk']['id'];

		$changed = $this->send( $phone, 'PUT', "/public-talks/$id/details", array( 'expectedVersion' => 1 ) + $change['details'] );
		self::assertSame( 200, $changed->status, $changed->errorMessage );
		$sent = $changed->json['talk'] ?? $changed->json;
		self::assertSame( array( 'Special program', 'p-adam', null, 2 ), array( $sent['livestream']['title'], $sent['livestream']['openingPrayerParticipantId'], $sent['livestream']['closingPrayerParticipantId'], $sent['rowVersion'] ) );

		$slot = $this->send( $phone, 'PUT', "/public-talks/$id/assignment-slot", array( 'expectedVersion' => 2 ) + $change['slot'] );
		self::assertSame( 200, $slot->status, $slot->errorMessage );
		self::assertSame( array( 'p-adam', 'p-ben' ), array_values( array_intersect_key( $this->stored( array( 'id' => $id ) ), array_flip( array( 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) ) ) ) );
		// Another phone has the version before.
		self::assertSame( 409, $this->send( $phone, 'PUT', "/public-talks/$id/assignment-slot", array( 'expectedVersion' => 2, 'participantId' => null ) + $change['slot'] )->status );

		// A talk becomes one with the same body.
		$this->signedIn();
		$talk = $this->talk( '2027-01-17', array( 'chairmanParticipantId' => 'ann' ) );
		$made = $this->send( $phone, 'PUT', "/public-talks/{$talk['id']}/details", array( 'expectedVersion' => $talk['rowVersion'] ) + $change['details'] );
		self::assertSame( 200, $made->status, $made->errorMessage );
		self::assertSame( array( 'livestream', null, 'p-adam' ), array( $this->stored( $talk )['kind'], $this->stored( $talk )['chairman_participant_id'], $this->stored( $talk )['opening_prayer_participant_id'] ) );
	}

	/** @return iterable<string,array{string,array<string,mixed>,list<string>}> */
	public static function wrongBodies(): iterable {
		foreach ( array( 'create', 'details' ) as $change ) {
			yield "$change without the closing prayer" => array( $change, array(), array( 'closingPrayerParticipantId' ) );
			yield "$change without a title" => array( $change, array(), array( 'title' ) );
			yield "$change with a chairman" => array( $change, array( 'chairmanParticipantId' => null ), array() );
			yield "$change with a song" => array( $change, array( 'songNumber' => 40 ), array() );
			yield "$change as a talk" => array( $change, array( 'kind' => 'talk' ), array() );
			yield "$change as something else" => array( $change, array( 'kind' => 'broadcast' ), array() );
		}
		yield 'create in the past' => array( 'create', array( 'date' => '2027-01-03' ), array() );
	}

	/**
	 * @param array<string,mixed> $with
	 * @param list<string>        $without
	 */
	#[DataProvider( 'wrongBodies' )]
	public function test_a_phone_that_sends_anything_else_is_refused( string $change, array $with, array $without ): void {
		$body = array_diff_key( $with + self::fixture()['change'][ $change ], array_flip( $without ) );
		$this->fixtureWeekend( array( 'date' => '2027-01-17' ) );
		$before = $this->db->get_results( 'SELECT * FROM wp_clm_public_talks' );
		$answer = $this->send( $this->planner(), 'create' === $change ? 'POST' : 'PUT', 'create' === $change ? '/public-talks' : '/public-talks/talk-livestream/details', $body );
		self::assertSame( 400, $answer->status, $answer->errorMessage );
		self::assertSame( $before, $this->db->get_results( 'SELECT * FROM wp_clm_public_talks' ) );
	}

	public function test_an_app_older_than_livestreams_cannot_change_one_and_is_told_why(): void {
		$this->fixtureWeekend( array( 'date' => '2027-01-10', 'draft_roles' => '' ) );
		$phone  = $this->planner();
		$before = $this->db->get_results( 'SELECT * FROM wp_clm_public_talks' );
		$talk   = array( 'talkNumber' => null, 'title' => 'Special program · Opening prayer: Adam Example · Closing prayer: Ben Sample', 'songNumber' => null, 'speaker' => null, 'hasMedia' => false, 'speakerStays' => false, 'hospitalityGroupIds' => array(), 'hospitalityHostId' => null, 'expectedVersion' => 4 );
		$tries  = array( array( 'PUT', '/public-talks/talk-livestream/details', $talk ), array( 'PUT', '/public-talks/talk-livestream/details', array( 'speaker' => array( 'name' => 'Vic Visitor', 'congregation' => '' ) ) + $talk ) );
		foreach ( array( 'speaker', 'chairman', 'watchtower_reader' ) as $role ) {
			$tries[] = array( 'PUT', '/public-talks/talk-livestream/assignment-slot', array( 'role' => $role, 'participantId' => 'ann', 'expectedVersion' => 4 ) );
			$tries[] = array( 'GET', '/public-talks/talk-livestream/candidates', null, array( 'role' => $role ) );
		}
		foreach ( $tries as $try ) {
			$answer = $this->send( $phone, ...$try );
			self::assertSame( array( 409, 'clm_talk_assignment_conflict', Public_Talks::LIVESTREAM_HAS_PRAYERS_ONLY ), array( $answer->status, $answer->errorCode, $answer->errorMessage ), self::json( $try ) );
		}
		$taken = $this->send( $phone, 'POST', '/public-talks', array( 'date' => '2027-01-10', 'talkNumber' => null, 'title' => '', 'songNumber' => null, 'speakerParticipantId' => 'ann', 'speaker' => null, 'hasMedia' => false, 'speakerStays' => false ) );
		self::assertSame( array( 409, 'clm_talk_date_taken' ), array( $taken->status, $taken->errorCode ) );
		self::assertSame( $before, $this->db->get_results( 'SELECT * FROM wp_clm_public_talks' ) );
	}

	public function test_a_talk_has_no_prayers_to_choose_on_a_phone(): void {
		$talk  = $this->talk( self::SUNDAY );
		$phone = $this->planner();
		$one   = $this->send( $phone, 'PUT', "/public-talks/{$talk['id']}/assignment-slot", array( 'role' => 'opening_prayer', 'participantId' => 'ann', 'expectedVersion' => 1 ) );
		$two   = $this->send( $phone, 'GET', "/public-talks/{$talk['id']}/candidates", null, array( 'role' => 'closing_prayer' ) );
		self::assertSame( array( 409, 'clm_talk_assignment_conflict', 409, 'clm_talk_assignment_conflict' ), array( $one->status, $one->errorCode, $two->status, $two->errorCode ) );
	}

	public function test_a_phone_is_offered_who_may_pray(): void {
		$this->db->query( "UPDATE wp_clm_participants SET is_approved_prayer = 0 WHERE id IN ('eli', 'fay')" );
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben' );
		$phone  = $this->planner();
		$ids    = fn( string $role ): array => array_column( $this->send( $phone, 'GET', "/public-talks/{$stream['id']}/candidates", null, array( 'role' => $role ) )->json['candidates'], 'id' );
		// Whoever has the prayer now, and not whoever has the other one.
		self::assertSame( array( array( 'ann', 'cal', 'dan' ), array( 'ben', 'cal', 'dan' ) ), array( $ids( 'opening_prayer' ), $ids( 'closing_prayer' ) ) );
		$people = $this->send( $phone, 'GET', '/public-talks/speakers', null, array( 'date' => self::NEXT ) )->json;
		// Never-assigned cal and dan sort ahead of ann and ben, who just prayed on self::SUNDAY.
		self::assertSame( array( 'cal', 'dan', 'ann', 'ben' ), array_column( $people['prayers'], 'id' ) );
		self::assertSame( array_keys( $people['readers'][0] ), array_keys( $people['prayers'][0] + array( 'conductsWatchtower' => 1 ) ) );
	}

	/** The parts of the talk go when a livestream takes its place, so they keep nobody from praying. */
	public function test_whoever_has_a_part_in_the_talk_may_pray_at_the_livestream_in_its_place(): void {
		$talk   = $this->talk( self::SUNDAY, array( 'chairmanParticipantId' => 'ann' ) );
		$prayer = fn( array $query ): array => array_column( $this->send( $this->planner(), 'GET', '/public-talks/speakers', null, array( 'date' => self::SUNDAY ) + $query )->json['prayers'], 'id' );
		self::assertNotContains( 'ann', $prayer( array() ) );
		self::assertContains( 'ann', $prayer( array( 'talkId' => $talk['id'] ) ) );
	}

	// ----- A prayer is a part as any other. -----

	public function test_he_can_say_that_he_cannot_pray_and_only_he(): void {
		$this->fixtureWeekend( array( 'draft_roles' => '' ) );
		foreach ( array_combine( array( 'p-adam', 'p-ben' ), self::fixture()['noticeTargets'] ) as $id => $target ) {
			self::assertSame( 'notice_part_not_found', $this->refusal( static fn() => Assignment_Notices::send( 'ann', array( 'target' => $target, 'reason' => '' ) ) )->error_code() );
			Assignment_Notices::send( $id, array( 'target' => $target, 'reason' => 'Night shift' ) );
		}
		$open = Assignment_Notices::open_for( static fn(): bool => true );
		self::assertSame( self::fixture()['noticeTargets'], array_column( $open, 'target' ) );
		self::assertSame( array( 'Opening prayer', 'Closing prayer' ), array_column( $open, 'role' ) );
		self::assertSame( array( 'Special program', 'Special program' ), array_column( $open, 'part' ) );
		// Somebody else has the closing prayer now.
		$this->db->query( "UPDATE wp_clm_public_talks SET closing_prayer_participant_id = 'cal'" );
		self::assertSame( array( 'p-adam' ), array_column( Assignment_Notices::open_for( static fn(): bool => true ), 'participantId' ) );
	}

	public function test_the_two_brothers_are_reminded_and_asked_before_they_are_away(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben', array( 'title' => 'Special program' ) );
		$due    = static function (): array {
			Web_Push::reset_runtime_caches_for_tests();
			$ids = array_keys( ( new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, '2030-02-09', self::SUNDAY ) );
			sort( $ids );
			return $ids;
		};
		$clashes = static fn( string $id, string $scope = 'both' ): array => Away_Self_Service::clashes( $id, '2030-02-08', '2030-02-12', $scope );
		self::assertSame( array( array(), array(), array() ), array( $due(), $clashes( 'ann' ), $clashes( 'ben' ) ) );
		$this->seen( $stream );
		self::assertSame( array( 'ann', 'ben' ), $due() );
		self::assertStringContainsString( 'Opening prayer', self::json( $clashes( 'ann' ) ) );
		self::assertStringContainsString( 'Closing prayer', self::json( $clashes( 'ben' ) ) );
		self::assertSame( array( array(), array() ), array( $clashes( 'cal' ), $clashes( 'ann', 'midweek' ) ) );
	}

	public function test_he_cannot_speak_elsewhere_that_day_before_somebody_else_prays(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben' );
		$away   = static fn( string $id ): array => Public_Talk_Away::create( array( 'date' => self::SUNDAY, 'participantId' => $id, 'destination' => 'Riverside' ) );
		foreach ( array( 'ann', 'ben' ) as $id ) {
			$error = $this->refusal( static fn() => $away( $id ) );
			self::assertSame( array( 409, 'This brother has a prayer at the branch programme on that date. Choose another brother for the prayer first, then save the away talk.' ), array( $error->status(), $error->getMessage() ) );
		}
		Public_Talks::update( $stream['id'], array( 'closingPrayerParticipantId' => 'cal' ) );
		self::assertSame( 'ben', $away( 'ben' )['participantId'] );
	}

	public function test_the_csv_import_knows_that_the_date_and_both_brothers_are_taken(): void {
		$this->stream( self::SUNDAY, 'ann', 'ben' );
		$csv = "type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\n"
			. 'visiting,' . self::SUNDAY . ",Vic Visitor,Hollybank,,Walk With God,,,,\n"
			. 'away,' . self::SUNDAY . ",Ann Example,,,Walk With God,Riverside,,,\n"
			. 'away,' . self::SUNDAY . ",Ben Example,,,Walk With God,Riverside,,,\n"
			. 'away,' . self::SUNDAY . ",Cal Example,,,Walk With God,Riverside,,,\n";
		$rows = Public_Talk_Import::handle( array( 'mode' => 'preview', 'csv' => $csv ) )['rows'];
		self::assertSame( array( 'conflict', 'conflict', 'conflict', 'ready' ), array_column( $rows, 'status' ) );
		self::assertSame( array( 'This brother already has a local public-talk duty on that date.' ), $rows[1]['errors'] );
		self::assertSame( array( 'This brother already has a local public-talk duty on that date.' ), $rows[2]['errors'] );
	}

	public function test_he_cannot_leave_be_moved_or_be_deleted_while_he_has_a_prayer(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben' );
		$date   = Support_Digests::format_date( self::SUNDAY );
		foreach ( array( 'ann' => 'Opening', 'ben' => 'Closing' ) as $id => $which ) {
			$ready = Participants::departure_readiness( $id, '2030-01-10' );
			self::assertSame( array( false, array( "$which prayer at the branch programme — $date" ), array( 'talks' ) ), array( $ready['canDepart'], array_column( $ready['blockers'], 'label' ), array_column( $ready['blockers'], 'routeKey' ) ) );
			self::assertSame( 'participant_has_future_assignments', $this->refusal( static fn() => Participants::update( $id, array( 'active' => false, 'leaveDate' => '2030-01-10' ) ) )->error_code() );
			self::assertSame( 'participant_has_history', $this->refusal( static fn() => Participants::delete( $id ) )->error_code() );
		}
		$this->put( 'groups', array( 'id' => 2, 'public_id' => 'g2', 'label' => 'Group 2', 'display_order' => 2 ) );
		$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => self::SITE_USER, 'group_id' => 2, 'created_at' => '2030-01-01 00:00:00' ) );
		$this->forget();
		self::assertSame( 'participant_has_history', $this->refusal( static fn() => Participants::update( 'ben', array( 'groupId' => 2 ) ) )->error_code() );
		Public_Talks::delete( $stream['id'] );
		self::assertTrue( Participants::departure_readiness( 'ann', '2030-01-10' )['canDepart'] );
		Participants::delete( 'ben' );
		self::assertNull( $this->db->get_var( "SELECT id FROM wp_clm_participants WHERE id = 'ben'" ) );
	}

	public function test_nobody_hosts_and_auto_fill_leaves_the_date_alone(): void {
		$stream = $this->seen( $this->stream( self::SUNDAY, 'ann' ) );
		self::assertSame( array( 'canOffer' => false, 'arranged' => false, 'mine' => false ), Public_Talk_Hospitality::state_for_talk( $stream['id'], 'cal', false ) );
		self::assertSame( 'hospitality_unavailable', $this->refusal( static fn() => Public_Talk_Hospitality::offer( 'cal', $stream['id'] ) )->error_code() );
		$this->refusal( static fn() => Public_Talk_Hospitality::assign( $stream['id'], 'cal' ) );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_public_talk_hosts' ) );
		$outline = Public_Talk_Outlines::create_outline( array( 'number' => 901, 'title' => 'Outline of auto-fill' ) );
		Public_Talk_Outlines::save_speaker( 'eli', array( 'outlineIds' => array( $outline['id'] ) ) );
		$proposals = Public_Talk_Autofill::preview( array( 'from' => self::SUNDAY, 'weeks' => 2, 'replaceUnlocked' => true ) )['preview']['proposals'];
		self::assertSame( array( self::NEXT ), array_column( $proposals, 'date' ) );
	}

	// ----- The schedule on paper. -----

	public function test_the_pdf_has_the_title_and_the_two_prayers_and_nobody_else(): void {
		$this->regular( 'fay' );
		$this->seen( $this->stream( self::SUNDAY, 'ann', 'ben', array( 'title' => 'Special program' ) ) );
		$this->seen( $this->talk( self::NEXT, array( 'title' => 'Walk With God', 'chairmanParticipantId' => 'cal' ) ) );
		$rows = $this->pdfRows();
		self::assertSame( array( 'Sun 10 Feb', "Special program\nOpening prayer: Ann Example\nClosing prayer: Ben Example", 'Branch programme', '', '', '' ), $rows[ self::SUNDAY ]['cells'] );
		// The conductor has a column, which stays empty that day.
		self::assertSame( array( '', 'Fay Example' ), array( $rows[ self::SUNDAY ]['conductor'], $rows[ self::NEXT ]['conductor'] ) );
		self::assertArrayNotHasKey( 'draft', $rows[ self::SUNDAY ] );
		$html = Public_Talk_Schedule_Export::html( '', 'February 2030', array( $rows[ self::SUNDAY ] ) );
		self::assertStringContainsString( 'Opening prayer: Ann Example', $html );
		self::assertStringContainsString( 'Closing prayer: Ben Example', $html );
		self::assertStringNotContainsString( Exports::DRAFT_LINE, $html );
		foreach ( array( 'Fay', 'Not needed', 'Vic' ) as $nobody ) {
			self::assertStringNotContainsString( $nobody, $html );
		}
	}

	public function test_the_pdf_leaves_room_for_a_prayer_nobody_has_yet(): void {
		$this->seen( $this->stream( self::SUNDAY, 'ann' ) );
		self::assertSame( "Programme from the branch office\nOpening prayer: Ann Example\nClosing prayer:", $this->pdfRows()[ self::SUNDAY ]['cells'][1] );
	}

	/** Only whoever plans the talks makes this PDF: it has the names that wait, as of a talk, and says so on every page. */
	public function test_the_pdf_with_a_prayer_that_waits_says_that_it_is_a_draft(): void {
		$stream = $this->stream( self::SUNDAY, 'ann', 'ben' );
		foreach ( array( 'speaker,opening_prayer,closing_prayer', 'speaker', 'opening_prayer', 'closing_prayer' ) as $waits ) {
			$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = '$waits' WHERE id = '{$stream['id']}'" );
			self::assertTrue( $this->pdfRows()[ self::SUNDAY ]['draft'] ?? false, $waits );
		}
		self::assertStringContainsString( Exports::DRAFT_LINE, Public_Talk_Schedule_Export::html( '', 'February 2030', array_values( $this->pdfRows() ) ) );
	}

	// ----- The database. -----

	public function test_the_table_has_the_kind_and_both_prayers(): void {
		self::assertSame( '1.0.95', Installer::SCHEMA_VERSION );
		$statements = ( new ReflectionMethod( Installer::class, 'schema_statements' ) )->invoke( null );
		$talks      = ( new ReflectionMethod( Installer::class, 'schema_manifest_from_statements' ) )->invoke( null, $statements )['wp_clm_public_talks'];
		self::assertSame( array( 'talk', false ), array( $talks['columnContracts']['kind']['default'], $talks['columnContracts']['kind']['nullable'] ) );
		foreach ( array( 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) as $column ) {
			self::assertTrue( $talks['columnContracts'][ $column ]['nullable'] );
			self::assertSame( array( 'unique' => false, 'columns' => array( $column ) ), $talks['indexes'][ $column ] );
		}
		// A row of an older plugin is a talk without prayers.
		$this->put( 'public_talks', array( 'id' => 'older', 'date' => self::SUNDAY, 'title' => 'A talk' ) );
		$row = $this->stored( array( 'id' => 'older' ) );
		self::assertSame( array( 'talk', null, null ), array( $row['kind'], $row['opening_prayer_participant_id'], $row['closing_prayer_participant_id'] ) );
		self::assertFalse( Public_Talks::is_livestream( $row ) );
	}

	// ----- Helpers. -----

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed> A livestream, as the console gets it.
	 */
	private function stream( string $date, ?string $opening = null, ?string $closing = null, array $fields = array() ): array {
		return Public_Talks::create( $fields + array( 'kind' => 'livestream', 'date' => $date, 'openingPrayerParticipantId' => $opening, 'closingPrayerParticipantId' => $closing ) );
	}

	/**
	 * A talk by Vic Visitor.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function talk( string $date, array $fields = array() ): array {
		return Public_Talks::create( $fields + array( 'date' => $date, 'title' => 'A talk', 'isLocal' => false, 'speakerName' => 'Vic Visitor', 'speakerCongregation' => 'Hollybank', 'status' => 'planned' ) );
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function local( string $date, string $speaker, array $fields = array() ): array {
		return Public_Talks::create( $fields + array( 'date' => $date, 'title' => 'A talk', 'isLocal' => true, 'speakerParticipantId' => $speaker, 'status' => 'planned' ) );
	}

	/**
	 * One that everybody sees already, in a month that is not published.
	 *
	 * @param array<string,mixed> $talk
	 * @return array<string,mixed>
	 */
	private function seen( array $talk ): array {
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = '' WHERE id = '{$talk['id']}'" );
		return $talk;
	}

	/**
	 * The livestream of the fixture, in the week before it.
	 *
	 * @param array<string,mixed> $columns
	 */
	private function fixtureWeekend( array $columns = array() ): void {
		$this->today( '2027-01-04' );
		$this->person( 'p-adam', array( 'first_name' => 'Adam' ) );
		$this->person( 'p-ben', array( 'first_name' => 'Ben', 'last_name' => 'Sample' ) );
		$this->put( 'public_talks', $columns + array( 'id' => 'talk-livestream', 'kind' => 'livestream', 'date' => '2027-01-10', 'title' => 'Special program', 'is_local' => 0, 'row_version' => 4, 'opening_prayer_participant_id' => 'p-adam', 'closing_prayer_participant_id' => 'p-ben', 'draft_roles' => 'closing_prayer' ) );
	}

	private function today( string $date ): void {
		$GLOBALS['clm_test_now'] = $date . ' 12:00:00';
		Support_Digests::reset_operational_week_cache();
	}

	/**
	 * @param array<string,mixed> $talk
	 * @return array<string,?string> The row itself.
	 */
	private function stored( array $talk ): array {
		return (array) $this->db->get_row( "SELECT * FROM wp_clm_public_talks WHERE id = '{$talk['id']}'" );
	}

	/**
	 * The row as the mobile schedule reads it.
	 *
	 * @param array<string,mixed> $talk
	 * @return array<string,mixed>
	 */
	private function row( array $talk ): array {
		return $this->rows( "t.id = '{$talk['id']}'" )[0];
	}

	/** @return list<array<string,mixed>> */
	private function rows( string $where ): array {
		return $this->db->get_results(
			"SELECT t.*, speaker.first_name AS linked_speaker_first_name, speaker.last_name AS linked_speaker_last_name,
			 chairman.first_name AS chairman_first_name, chairman.last_name AS chairman_last_name,
			 reader.first_name AS watchtower_reader_first_name, reader.last_name AS watchtower_reader_last_name,
			 opening.first_name AS opening_prayer_first_name, opening.last_name AS opening_prayer_last_name,
			 closing.first_name AS closing_prayer_first_name, closing.last_name AS closing_prayer_last_name
			 FROM wp_clm_public_talks t
			 LEFT JOIN wp_clm_participants speaker ON speaker.id = t.speaker_participant_id
			 LEFT JOIN wp_clm_participants chairman ON chairman.id = t.chairman_participant_id
			 LEFT JOIN wp_clm_participants reader ON reader.id = t.watchtower_reader_participant_id
			 LEFT JOIN wp_clm_participants opening ON opening.id = t.opening_prayer_participant_id
			 LEFT JOIN wp_clm_participants closing ON closing.id = t.closing_prayer_participant_id
			 WHERE {$where} ORDER BY t.date, t.id"
		);
	}

	private function regular( string $id ): void {
		$this->put( 'watchtower_conductors', array( 'id' => 'regular-' . $id, 'kind' => 'regular', 'starts_on' => '2030-01-01', 'participant_id' => $id, 'switched_off' => 0 ) );
	}

	/** @return array<string,mixed> */
	private function publish( string $month ): array {
		return Schedule_Drafts::publish( array( 'kind' => 'publicTalks', 'month' => $month, 'expectedToken' => Schedule_Drafts::detail( 'publicTalks', $month )['stateToken'] ) );
	}

	/** @return array<string,array<string,mixed>> The rows of the PDF for February, by date. */
	private function pdfRows(): array {
		return array_column( Public_Talk_Schedule_Export::rows( '2030-02-01', '2030-02-28', 'sunday', Public_Talks::list(), array(), array_column( Weekend_Meetings::between( '2030-02-01', '2030-02-28', true, true ), null, 'date' ) ), null, 'date' );
	}

	/**
	 * The notices without what they say of the talk or livestream itself.
	 *
	 * @param list<string> $told
	 * @return list<string>
	 */
	private function withoutTitles( array $told ): array {
		return (array) preg_replace( '/ \([^)]*\)| — .*$/u', '', $told );
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	/** @return array<string,mixed> */
	private static function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-livestream-weekend-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
	}

	private static function json( mixed $value ): string {
		return (string) json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	}

	/** Nothing a request left behind may answer the next one. */
	private function newRequest(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$this->forget();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	/** The Coordinator is at his computer again. */
	private function signedIn(): void {
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['clm_test_current_user_id'] = self::SITE_USER;
		$this->forget();
		Access::refresh_user_group_cache( self::SITE_USER );
	}

	/** The Coordinator's phone, with everything his account may do. */
	private function planner(): SignedDevice {
		$GLOBALS['clm_test_users'][ self::SITE_USER ] = new WP_User( self::SITE_USER, array( Capabilities::ROLE_COORDINATOR ), array_merge( array( Capabilities::ROLE_COORDINATOR => true ), array_fill_keys( Capabilities::all(), false ), array_fill_keys( Capabilities::role_defaults( Capabilities::ROLE_COORDINATOR ), true ) ) );
		if ( ! isset( $this->signed->links[ self::SITE_USER ] ) ) {
			$this->put( 'user_links', array( 'id' => 'link-1', 'wp_user_id' => self::SITE_USER, 'participant_id' => 'fay' ) );
		}
		$this->signed->userGroups[ self::SITE_USER ] = array( 1 );
		$this->signed->links[ self::SITE_USER ]      = array( 'participant_id' => 'fay', 'group_id' => 1, 'first_name' => 'Fay', 'last_name' => 'Example' );
		$this->signed->currentPublishers[]           = 'fay';
		$scopes                                      = ( new ReflectionMethod( Mobile::class, 'admin_scopes' ) )->invoke( null, true );
		return RestRouteHarness::connect( $this->signed, 'device-planner', array( 'mode' => 'admin', 'wp_user_id' => self::SITE_USER, 'participant_id' => 'fay', 'scopes' => implode( ' ', $scopes ) ) );
	}

	private function publisher( string $participant_id ): SignedDevice {
		$this->signed->currentPublishers[] = $participant_id;
		return RestRouteHarness::connect( $this->signed, 'device-' . $participant_id, array( 'mode' => 'participant', 'participant_id' => $participant_id, 'scopes' => 'schedule:read assignments:self' ) );
	}

	/**
	 * A request from a phone, through the real route.
	 *
	 * @param array<string,mixed>|null $body
	 * @param array<string,string>     $query
	 */
	private function send( SignedDevice $phone, string $method, string $route, ?array $body = null, array $query = array() ): RouteAnswer {
		RestRouteHarness::register();
		$this->newRequest();
		$GLOBALS['wpdb'] = $this->signed;
		$answer          = RestRouteHarness::dispatch( RestRouteHarness::signed( $phone, $method, '/clm-mobile/v1' . $route, null === $body ? null : self::json( $body ), $query ) );
		$this->newRequest();
		$this->signedIn();
		return $answer;
	}
}
