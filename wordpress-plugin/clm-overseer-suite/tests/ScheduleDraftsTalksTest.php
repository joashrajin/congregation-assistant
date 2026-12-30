<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Domain\Weekend_Meetings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * Names in the weekend programme that wait to be published: the talks, their
 * chairman, reader and host, and the Watchtower conductor of one week. On the
 * plugin's own tables and SQL.
 *
 * Today is Thursday 10 January 2030; the weekend meetings are on Sundays.
 */
final class ScheduleDraftsTalksTest extends TestCase {
	use DraftScheduleSite;

	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged  = array();
	private mixed $actions = null;

	protected function setUp(): void {
		$this->actions = $GLOBALS['clm_test_actions'] ?? null;
		$this->openSite( Capabilities::MANAGE_PUBLIC_TALKS, 'clm_manage_meeting_program' );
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
		$this->closeSite();
		$GLOBALS['clm_test_actions'] = $this->actions;
	}

	/** A notice that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	// ----- Which names wait. -----

	public function test_a_new_talk_waits_with_everybody_in_it_until_the_month_is_published(): void {
		$talk = $this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben', 'hospitalityHostId' => 'cal' ) );
		self::assertSame( array( 'speaker', 'chairman', 'watchtowerReader', 'host' ), $talk['draftRoles'] );
		self::assertSame( 'speaker,chairman,watchtower_reader,hospitality_host', $this->roles( $talk ) );
		self::assertSame( $talk['draftRoles'], Public_Talks::list()[0]['draftRoles'] );
		self::assertSame( array(), $this->told() );

		$this->publishMonth( 'publicTalks', '2030-02' );
		$other = $this->local( '2030-02-17', 'dan', array( 'chairmanParticipantId' => 'ann', 'title' => 'Walk With God' ) );
		self::assertArrayNotHasKey( 'draftRoles', $other );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 17 Feb 2030.', 'dan: Public talk speaker on Sun 17 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	public function test_a_talk_belongs_to_the_month_of_its_weeks_monday(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		// Sunday 3 February is still in the week of 28 January.
		self::assertSame( array( 'speaker' ), $this->talk( '2030-02-03' )['draftRoles'] );
		self::assertArrayNotHasKey( 'draftRoles', $this->talk( '2030-02-10' ) );
		self::assertSame( array( '2030-01' ), array_column( Public_Talks::draft_picks( '2030-01', '2030-01' ), 'month' ) );
		self::assertSame( array(), Public_Talks::draft_picks( '2030-02', '2030-02' ) );
		// Nothing new waits in a month that is over.
		self::assertArrayNotHasKey( 'draftRoles', $this->talk( '2029-12-23' ) );
	}

	public function test_a_talk_without_a_speaker_waits_too_and_so_does_the_speaker_chosen_later(): void {
		$talk = $this->talk( '2030-02-10', array( 'speakerName' => '', 'speakerCongregation' => '' ) );
		self::assertSame( array( 'speaker' ), $talk['draftRoles'] );
		self::assertSame( array( 'No speaker yet' ), array_column( Public_Talks::draft_picks( '2030-02', '2030-02' ), 'name' ) );
		$this->publishMonth( 'publicTalks', '2030-02' );
		self::assertSame( array( 'speaker' ), Public_Talks::update( $talk['id'], array( 'speakerName' => 'Vic Visitor' ) )['draftRoles'] );
	}

	public function test_a_name_in_place_of_one_that_waits_goes_on_waiting_in_a_published_month(): void {
		$talk = $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben' ) );
		$this->publishMonth( 'publicTalks', '2030-02' );
		$saved = Public_Talks::update( $talk['id'], array( 'speakerParticipantId' => 'eli', 'chairmanParticipantId' => 'cal' ) );
		self::assertSame( array( 'speaker', 'chairman', 'watchtowerReader' ), $saved['draftRoles'] );
		self::assertSame( array(), $this->told() );
		// An empty place does not wait, and the next name in it is like any other of that month.
		self::assertSame( array( 'speaker', 'watchtowerReader' ), Public_Talks::update( $talk['id'], array( 'chairmanParticipantId' => null ) )['draftRoles'] );
		self::assertSame( array( 'speaker', 'watchtowerReader' ), Public_Talks::update( $talk['id'], array( 'chairmanParticipantId' => 'ann' ) )['draftRoles'] );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_somebody_new_in_place_of_a_name_everybody_sees_waits_until_the_month_is_published(): void {
		$talk = $this->seen( $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben' ) ) );
		self::assertSame( array( 'chairman' ), Public_Talks::update( $talk['id'], array( 'chairmanParticipantId' => 'cal' ) )['draftRoles'] );
		self::assertSame( array( 'ann: You are no longer assigned to Weekend meeting chairman on Sun 10 Feb 2030.' ), $this->told() );
		self::assertSame( array( 'speaker', 'chairman' ), Public_Talks::update( $talk['id'], array( 'speakerParticipantId' => 'eli' ) )['draftRoles'] );
		self::assertSame( array( 'dan: You are no longer assigned to Public talk speaker on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	/** @return iterable<string,array{bool}> */
	public static function publishedOrNot(): iterable {
		yield 'in a month that is not published' => array( false );
		yield 'in a published month' => array( true );
	}

	#[DataProvider( 'publishedOrNot' )]
	public function test_an_older_app_that_sends_everything_back_publishes_and_hides_nothing( bool $published ): void {
		$waits = $this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'hospitalityHostId' => 'cal', 'speakerEmail' => 'vic@example.test' ) );
		$seen  = $this->seen( $this->local( '2030-02-17', 'dan', array( 'watchtowerReaderParticipantId' => 'ben' ) ) );
		if ( $published ) {
			$this->publishMonth( 'publicTalks', '2030-02' );
		}
		foreach ( array( $waits, $seen ) as $talk ) {
			$roles = $this->roles( $talk );
			$form  = array_intersect_key( Public_Talks::get( $talk['id'] ), array_flip( array( 'date', 'talkNumber', 'title', 'isLocal', 'speakerName', 'speakerCongregation', 'speakerEmail', 'songNumber', 'hasMedia', 'mediaNotes', 'hospitality', 'status', 'notes', 'chairmanParticipantId', 'watchtowerReaderParticipantId', 'hospitalityHostId' ) ) );
			$form += $talk['isLocal'] ? array( 'speakerParticipantId' => $talk['speakerParticipantId'] ) : array();
			Public_Talks::update( $talk['id'], $form );
			Public_Talks::update( $talk['id'], $form );
			self::assertSame( $roles, $this->roles( $talk ) );
		}
		self::assertSame( array(), $this->told() );
	}

	public function test_another_title_or_song_and_a_corrected_address_change_nothing_about_who_sees_it(): void {
		$seen  = $this->seen( $this->talk( '2030-02-10' ) );
		$waits = $this->talk( '2030-02-17' );
		$this->publishMonth( 'publicTalks', '2030-03' );
		foreach ( array( array( 'title' => 'Another title' ), array( 'talkNumber' => 12, 'songNumber' => 40 ), array( 'speakerEmail' => 'vic@example.test' ), array( 'speakerCongregation' => 'Riverside' ) ) as $change ) {
			self::assertArrayNotHasKey( 'draftRoles', Public_Talks::update( $seen['id'], $change ) );
			self::assertSame( array( 'speaker' ), Public_Talks::update( $waits['id'], $change )['draftRoles'] );
		}
		// A talk that only loses its speaker stays, and another visitor waits.
		self::assertArrayNotHasKey( 'draftRoles', Public_Talks::update( $seen['id'], array( 'speakerName' => '' ) ) );
		self::assertSame( array( 'speaker' ), Public_Talks::update( $seen['id'], array( 'speakerName' => 'Will Visitor' ) )['draftRoles'] );
	}

	// ----- Moving, cancelling, deleting. -----

	public function test_a_talk_keeps_its_state_on_another_date(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$seen  = $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) );
		$waits = $this->local( '2030-03-10', 'eli', array( 'chairmanParticipantId' => 'ben' ) );
		$this->told();
		// Out of a published month, and into one.
		self::assertArrayNotHasKey( 'draftRoles', Public_Talks::update( $seen['id'], array( 'date' => '2030-03-17' ) ) );
		self::assertCount( 2, $this->told() );
		self::assertSame( array( 'speaker', 'chairman' ), Public_Talks::update( $waits['id'], array( 'date' => '2030-02-17' ) )['draftRoles'] );
		self::assertSame( array(), $this->told() );
		self::assertSame( array( '2030-02', '2030-02' ), array_column( Public_Talks::draft_picks( '2030-01', '2030-12' ), 'month' ) );
		// Another chairman on the way out waits; the speaker is told of his new date.
		$again = $this->local( '2030-02-24', 'cal', array( 'chairmanParticipantId' => 'ann' ) );
		$this->told();
		self::assertSame( array( 'chairman' ), Public_Talks::update( $again['id'], array( 'date' => '2030-03-24', 'chairmanParticipantId' => 'fay' ) )['draftRoles'] );
		$told = $this->told();
		self::assertCount( 2, $told );
		self::assertStringStartsWith( 'ann: You are no longer assigned to Weekend meeting chairman on Sun 24 Feb 2030', $told[0] );
		self::assertStringStartsWith( 'cal: ', $told[1] );
	}

	public function test_a_cancelled_or_deleted_talk_tells_only_who_knew_of_it(): void {
		$waits = $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) );
		Public_Talks::update( $waits['id'], array( 'status' => 'cancelled' ) );
		// There is nothing to publish about a cancelled talk.
		self::assertSame( array(), Public_Talks::draft_picks( '2030-02', '2030-02' ) );
		self::assertSame( array( 'speaker', 'chairman' ), Public_Talks::update( $waits['id'], array( 'status' => 'planned' ) )['draftRoles'] );
		Public_Talks::delete( $waits['id'] );
		self::assertSame( array(), $this->told() );

		$part = $this->seen( $this->local( '2030-02-17', 'dan', array( 'chairmanParticipantId' => 'ann' ) ) );
		Public_Talks::update( $part['id'], array( 'speakerParticipantId' => 'eli' ) );
		$this->told();
		Public_Talks::delete( $part['id'] );
		self::assertSame( array( 'ann: You are no longer assigned to Weekend meeting chairman on Sun 17 Feb 2030.' ), $this->told() );
	}

	public function test_publish_leaves_a_talk_that_was_cancelled_while_it_waited_unseen(): void {
		$gone = $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) );
		Public_Talks::update( $gone['id'], array( 'status' => 'cancelled' ) );
		$this->local( '2030-02-17', 'eli' );
		// The list names only the other talk, so only that one comes out.
		self::assertSame( array( 'eli' ), array_column( Public_Talks::draft_picks( '2030-02', '2030-02' ), 'participantId' ) );
		$this->publish( '2030-02' );
		self::assertSame( array( 'eli: Public talk speaker on Sun 17 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
		self::assertSame( 'speaker,chairman', $this->roles( $gone ) );
		// The month says that all is published, so the planner reads no "Draft" on it.
		self::assertArrayNotHasKey( 'draftRoles', Public_Talks::get( $gone['id'] ) );
		self::assertSame( array( '2030-02-17' ), array_column( $this->publisherSees( '2030-02-01', '2030-02-28' ), 'date' ) );
		// Planned again, it waits for the next Publish.
		self::assertSame( array( 'speaker', 'chairman' ), Public_Talks::update( $gone['id'], array( 'status' => 'planned' ) )['draftRoles'] );
		self::assertSame( array( 'dan', 'ann' ), array_column( Public_Talks::draft_picks( '2030-02', '2030-02' ), 'participantId' ) );
		self::assertSame( array(), $this->told() );
	}

	// ----- Auto-fill and the CSV import. -----

	public function test_auto_fill_in_a_published_month_waits_and_leaves_the_chairman_and_reader(): void {
		$outline = Public_Talk_Outlines::create_outline( array( 'number' => 901, 'title' => 'Outline of auto-fill' ) );
		Public_Talk_Outlines::save_speaker( 'eli', array( 'outlineIds' => array( $outline['id'] ) ) );
		$this->publishMonth( 'publicTalks', '2030-01' );
		$this->publishMonth( 'publicTalks', '2030-02' );
		$options = array( 'from' => '2030-02-10', 'weeks' => 1, 'replaceUnlocked' => true );
		$fill    = static fn(): array => Public_Talk_Autofill::apply( $options + array( 'proposals' => Public_Talk_Autofill::preview( $options )['preview']['proposals'] ) )['talks'];
		// On a weekend without a talk.
		$new = $fill()[0];
		self::assertSame( array( 'eli', array( 'speaker' ) ), array( $new['speakerParticipantId'], $new['draftRoles'] ) );
		self::assertSame( array(), $this->told() );
		// In place of a speaker everybody sees.
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = '', speaker_participant_id = 'dan', chairman_participant_id = 'ann', watchtower_reader_participant_id = 'ben'" );
		$replaced = $fill()[0];
		self::assertSame( array( $new['id'], 'eli', array( 'speaker' ) ), array( $replaced['id'], $replaced['speakerParticipantId'], $replaced['draftRoles'] ) );
		self::assertSame( array( 'dan: You are no longer assigned to Public talk speaker on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
		$seen = $this->publisherSees( '2030-02-10' )[0];
		self::assertSame( array( '', '', null, 'Ann Example', 'Ben Example', array( 'speaker' ) ), array( $seen['speakerName'], $seen['title'], $seen['talkNumber'], $seen['chairmanName'], $seen['watchtowerReaderName'], $seen['draftRoles'] ) );
		// Whoever keeps that speaker by hand does not publish him.
		self::assertSame( array( 'speaker' ), Public_Talks::update( $new['id'], array( 'title' => 'Another title' ) )['draftRoles'] );
	}

	public function test_an_imported_talk_waits_like_one_that_is_entered(): void {
		$this->publishMonth( 'publicTalks', '2030-02' );
		$rows = "visiting,2030-02-10,Vic Visitor,Hollybank,,Walk With God,,,Ann Example,\nvisiting,2030-03-10,Will Visitor,Hollybank,,Walk With God,,,Ann Example,\n";
		self::assertSame( 2, Public_Talk_Import::handle( array( 'mode' => 'commit', 'csv' => "type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\n" . $rows ) )['saved'] );
		self::assertSame( array( '2030-02-10' => '', '2030-03-10' => 'speaker,chairman' ), array_column( $this->db->get_results( 'SELECT date, draft_roles FROM wp_clm_public_talks ORDER BY date' ), 'draft_roles', 'date' ) );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_the_migration_import_leaves_the_state_of_a_talk_that_is_there(): void {
		$seen = $this->seen( $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) ) );
		$row  = $this->db->get_row( "SELECT * FROM wp_clm_public_talks WHERE id = '{$seen['id']}'" );
		$next = static fn( array $change ): string => Public_Talks::imported_draft_roles( $change + array_diff_key( $row, array( 'draft_roles' => 1 ) ), $row );
		self::assertSame( '', $next( array() ) );
		self::assertSame( 'chairman', $next( array( 'chairman_participant_id' => 'ben' ) ) );
		self::assertSame( 'speaker', $next( array( 'speaker_participant_id' => 'eli' ) ) );
		self::assertSame( 'speaker,chairman', Public_Talks::imported_draft_roles( $row, null ) );
	}

	// ----- What everybody else sees. -----

	public function test_for_publishers_a_talk_of_which_nothing_is_published_does_not_exist(): void {
		$talk = $this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben', 'hospitalityHostId' => 'cal' ) );
		self::assertTrue( Public_Talks::is_hidden_from_publishers( $this->row( $talk ) ) );
		self::assertSame( array(), $this->publisherSees( '2030-02-10' ) );
		foreach ( array( 'chairman', 'watchtower_reader', 'hospitality_host' ) as $role ) {
			$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = '" . implode( ',', array_diff( array( 'speaker', 'chairman', 'watchtower_reader', 'hospitality_host' ), array( $role ) ) ) . "'" );
			self::assertFalse( Public_Talks::is_hidden_from_publishers( $this->row( $talk ) ), $role );
		}
		// Only its chairman waits.
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'chairman'" );
		self::assertFalse( Public_Talks::is_hidden_from_publishers( $this->row( $talk ) ) );
		// A waiting talk with nobody in it is hidden, and one that was published with nobody in it is not.
		self::assertTrue( Public_Talks::is_hidden_from_publishers( array( 'draft_roles' => 'speaker' ) ) );
		self::assertFalse( Public_Talks::is_hidden_from_publishers( array( 'draft_roles' => '' ) ) );
	}

	public function test_a_talk_is_sent_without_what_waits_and_to_a_planner_with_it(): void {
		$talk = $this->talk( '2030-02-10', array( 'talkNumber' => 12, 'title' => 'Example title', 'songNumber' => 40, 'hasMedia' => true, 'hospitality' => true, 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben' ) );
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker,watchtower_reader'" );
		$row     = $this->row( $talk );
		$planned = Public_Talks::mobile_projection( $row, true, true );
		self::assertSame( array( 'Vic Visitor', 'Hollybank', 12, 'Example title', 'Ben Example', array( 'speaker', 'watchtowerReader' ) ), array( $planned['speakerName'], $planned['speakerCongregation'], $planned['talkNumber'], $planned['title'], $planned['watchtowerReaderName'], $planned['draftRoles'] ) );
		foreach ( array( false, true ) as $manager ) {
			$seen = Public_Talks::mobile_projection( $row, $manager );
			self::assertSame( array( '', null, null, '', null ), array( $seen['speakerName'], $seen['speakerParticipantId'], $seen['talkNumber'], $seen['title'], $seen['songNumber'] ) );
			self::assertSame( array( 'ann', 'Ann Example', null, '' ), array( $seen['chairmanParticipantId'], $seen['chairmanName'], $seen['watchtowerReaderParticipantId'], (string) $seen['watchtowerReaderName'] ) );
			self::assertSame( array( 'speaker', 'watchtowerReader' ), $seen['draftRoles'] );
			self::assertStringNotContainsString( 'Vic', (string) wp_json_encode( $seen ) );
			self::assertStringNotContainsString( 'Hollybank', (string) wp_json_encode( $seen ) );
			self::assertStringNotContainsString( 'ben', strtolower( (string) wp_json_encode( $seen ) ) );
		}
		// The same shape as in the contract of the phones.
		$contract = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-drafts-v1.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Shared contract fixture.
		self::assertSame( array(), array_diff( array_keys( $contract['publisherTalk'] ), array( '_comment' ), array_keys( $seen ) ) );
		$empty = array_flip( array( 'talkNumber', 'title', 'speakerName', 'speakerParticipantId' ) );
		self::assertSame( array_intersect_key( $contract['publisherTalk'], $empty ), array_intersect_key( array_replace( $empty, array_intersect_key( $seen, $empty ) ), $empty ) );
	}

	public function test_a_weekend_of_which_nothing_is_published_is_not_planned_for_publishers(): void {
		$this->db->query( 'DELETE FROM wp_clm_meeting_weeks' );
		$this->regular( 'fay' );
		$this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann' ) );
		$dates = static fn( bool $with_drafts ): array => array_column( Weekend_Meetings::between( '2030-02-01', '2030-02-28', false, $with_drafts ), 'date' );
		self::assertSame( array(), $dates( false ) );
		self::assertSame( array( '2030-02-10' ), $dates( true ) );
		self::assertSame( array( '2030-02-10' ), array_column( Weekend_Meetings::console( '2030-02-01', '2030-02-28' )['weekends'], 'date' ) );
		self::assertSame( array(), Watchtower_Conductors::dates_for( 'fay', '2030-02-01', '2030-02-28' ) );
		self::assertSame( array( '2030-02-10' ), Watchtower_Conductors::dates_for( 'fay', '2030-02-01', '2030-02-28', true ) );
		// The chairman is published: there is a weekend meeting to show.
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker'" );
		self::assertSame( array( '2030-02-10' ), $dates( false ) );
	}

	public function test_the_circuit_overseers_own_waiting_talk_keeps_its_title(): void {
		$this->event( 'circuit-visit', '2030-02-05', '2030-02-10', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$talk = $this->talk( '2030-02-10', array( 'speakerName' => 'Cole Overseer', 'title' => 'His own talk' ) );
		$name = static fn( bool $with_drafts ): array => array_intersect_key( Weekend_Meetings::visits( array( '2030-02-10' ), $with_drafts )['2030-02-10'], array_flip( array( 'talkId', 'publicTalkTitle' ) ) );
		self::assertEquals( array( 'talkId' => null, 'publicTalkTitle' => null ), $name( false ) );
		self::assertEquals( array( 'talkId' => $talk['id'], 'publicTalkTitle' => 'His own talk' ), $name( true ) );
		self::assertStringNotContainsString( 'His own talk', (string) wp_json_encode( Weekend_Meetings::between( '2030-02-01', '2030-02-28', false ) ) );
		// Whoever plans still cannot enter his talk a second time.
		self::assertSame( 'talk_date_taken', $this->refusal( fn() => $this->talk( '2030-02-10', array( 'speakerName' => 'Cole Overseer' ) ) )->error_code() );
		$this->seen( $talk );
		self::assertSame( 'His own talk', $name( false )['publicTalkTitle'] );
	}

	public function test_a_name_that_waits_counts_for_who_can_do_what(): void {
		$this->regular( 'fay' );
		$this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann' ) );
		self::assertSame( 'talk_assignment_conflict', $this->refusal( static fn() => Watchtower_Conductors::choose( '2030-02-10', 'ann', null ) )->error_code() );
		Watchtower_Conductors::choose( '2030-02-10', 'ben', null );
		$refused = $this->refusal( fn() => Public_Talks::update( $this->talkId( '2030-02-10' ), array( 'chairmanParticipantId' => 'ben' ) ) );
		self::assertSame( 'talk_assignment_conflict', $refused->error_code() );
		self::assertStringContainsString( 'Ben Example conducts the Watchtower study', $refused->getMessage() );
		$chairmen = array_column( Public_Talks::assignment_candidates( '2030-02-10' )['sundayChairmen'], 'conductsWatchtower', 'id' );
		self::assertSame( array( 'ben' ), array_keys( array_filter( $chairmen ) ) );
	}

	// ----- The Watchtower conductor of one week. -----

	public function test_a_conductor_for_one_week_waits_and_everybody_else_sees_the_regular_one(): void {
		$this->regular( 'fay' );
		$this->seen( $this->talk( '2030-02-10' ) );
		$chosen = Watchtower_Conductors::choose( '2030-02-10', 'ann', null );
		self::assertSame( array( 'ann', true ), array( $chosen['participantId'], $chosen['draft'] ) );
		self::assertSame( array( 'fay', 'ann' ), $this->conductors() );
		self::assertSame( array( array( 'participantId' => 'fay', 'name' => 'Fay Example' ), array( 'participantId' => 'ann', 'name' => 'Ann Example', 'draft' => true ) ), array( $this->weekendConductor( false ), $this->weekendConductor( true ) ) );
		// Another one, also once the month is published, and nobody else after all.
		$this->publishMonth( 'publicTalks', '2030-02' );
		self::assertTrue( Watchtower_Conductors::choose( '2030-02-10', 'ben', null )['draft'] );
		self::assertTrue( Watchtower_Conductors::choose( '2030-02-10', 'ben', null )['draft'] );
		self::assertSame( array( 'fay', 'ben' ), $this->conductors() );
		self::assertArrayNotHasKey( 'draft', Watchtower_Conductors::choose( '2030-02-10', null, null ) );
		self::assertSame( array( 'fay', 'fay' ), $this->conductors() );
		self::assertSame( array(), $this->told() );
		// In a published month he is told at once.
		self::assertArrayNotHasKey( 'draft', Watchtower_Conductors::choose( '2030-02-10', 'cal', null ) );
		self::assertSame( array( 'cal: Watchtower conductor on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
	}

	/** MySQL finds no row at all up to a day that does not exist. */
	public function test_who_waits_to_conduct_is_found_up_to_the_real_last_day_of_the_month(): void {
		$this->regular( 'fay' );
		Watchtower_Conductors::choose( '2030-02-10', 'ann', null );
		$this->db->statements = array();
		self::assertSame( array( 'ann' ), array_column( Watchtower_Conductors::draft_picks( '2030-01', '2030-02' ), 'participantId' ) );
		self::assertStringContainsString( "BETWEEN '2030-01-01' AND '2030-02-28'", implode( "\n", $this->db->statements ) );
		Watchtower_Conductors::draft_picks( '2032-02', '2032-02' );
		self::assertStringContainsString( "BETWEEN '2032-02-01' AND '2032-02-29'", implode( "\n", $this->db->statements ) );
	}

	public function test_a_conductor_in_place_of_one_everybody_saw_tells_only_that_he_is_not_needed(): void {
		$this->regular( 'fay' );
		$this->talk( '2030-02-10' );
		Watchtower_Conductors::choose( '2030-02-10', 'ann', null );
		$this->db->query( 'UPDATE wp_clm_watchtower_conductors SET is_draft = 0' );
		// The same one again, as the edit screen of the talk sends him.
		Public_Talks::update( $this->talkId( '2030-02-10' ), array( 'title' => 'Another title', 'conductorParticipantId' => 'ann' ) );
		self::assertSame( array( 'ann', 'ann' ), $this->conductors() );
		self::assertSame( array(), $this->told() );
		self::assertTrue( Watchtower_Conductors::choose( '2030-02-10', 'ben', null )['draft'] );
		self::assertSame( array( 'ann: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
		// Who waited and is deleted leaves nothing behind.
		Watchtower_Conductors::release( 'ben' );
		self::assertSame( array( 'fay', 'fay' ), $this->conductors() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_conductor_chosen_with_the_talk_waits_with_it(): void {
		$this->regular( 'fay' );
		$talk = $this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'conductorParticipantId' => 'ben' ) );
		self::assertSame( array( 'fay', 'ben' ), $this->conductors() );
		self::assertSame( array(), $this->told() );
		$picks = Public_Talks::draft_picks( '2030-02', '2030-02' );
		self::assertSame( array( $talk['id'] . ':speaker', $talk['id'] . ':chairman' ), array_slice( array_column( $picks, 'key' ), 0, 2 ) );
		self::assertSame( array( '2030-02', '2030-02-10', true, 'weekend', 'ben', 'Ben Example', 'Watchtower conductor', 'In place of Fay Example' ), $this->pick( $picks[2] ) );
		self::assertSame( 3, $this->publish( '2030-02' )['told'] );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.', 'ben: Watchtower conductor on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
		self::assertSame( array( 'ben', 'ben' ), $this->conductors() );
	}

	/** Who has to be told by whoever publishes, and what. */
	private function offline( array $detail ): array {
		$out = array_map( static fn( array $item ): string => $item['name'] . ': ' . $item['label'] . ' (' . $item['context'] . ')', $detail['offlineFollowUp'] );
		sort( $out );
		return $out;
	}

	/** Publish tells him that he is not needed: without the app, somebody else has to. */
	public function test_whoever_a_waiting_conductor_replaces_is_counted_with_those_who_are_told(): void {
		$this->regular( 'fay' );
		$this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'conductorParticipantId' => 'ben' ) );
		$conductor = function (): array {
			$detail = Schedule_Drafts::detail( 'publicTalks', '2030-02' );
			$pick   = array_values( array_filter( $detail['picks'], static fn( array $pick ): bool => 'Watchtower conductor' === $pick['label'] ) )[0];
			return array( $detail['people'], $detail['withoutApp'], $pick['name'], $pick['context'], $pick['noApp'], $pick['problem'] );
		};
		self::assertSame( array( 3, 0, 'Ben Example', 'In place of Fay Example', false, null ), $conductor() );
		$this->db->query( "DELETE FROM wp_clm_mobile_devices WHERE participant_id = 'fay'" );
		self::assertSame( array( 3, 1, 'Ben Example', 'In place of Fay Example (no app)', false, null ), $conductor() );
		self::assertSame( array( 'Fay Example: Watchtower conductor (no longer assigned)' ), $this->offline( Schedule_Drafts::detail( 'publicTalks', '2030-02' ) ), 'Ben has the app, so nobody has to tell him' );
		$this->db->query( "DELETE FROM wp_clm_mobile_devices WHERE participant_id = 'ben'" );
		self::assertSame( array( 3, 2, 'Ben Example', 'In place of Fay Example (no app)', true, null ), $conductor() );
		$published = $this->publish( '2030-02' );
		self::assertSame( 1, $published['told'], 'Ann alone has the app' );
		self::assertSame( 2, $published['withoutApp'] );
		self::assertSame( array( 'Ben Example: Watchtower conductor (In place of Fay Example)', 'Fay Example: Watchtower conductor (no longer assigned)' ), $this->offline( $published ) );
	}

	/** Somebody else is needed that week then: only the regular conductor hears of it. */
	public function test_a_waiting_conductor_who_has_left_by_then_is_not_told(): void {
		$this->regular( 'fay' );
		$this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'conductorParticipantId' => 'ben' ) );
		$this->db->query( "UPDATE wp_clm_participants SET leave_date = '2030-01-31' WHERE id = 'ben'" );
		$detail = Schedule_Drafts::detail( 'publicTalks', '2030-02' );
		$pick   = array_values( array_filter( $detail['picks'], static fn( array $pick ): bool => 'Watchtower conductor' === $pick['label'] ) )[0];
		self::assertSame( array( 2, 0, 'In place of Fay Example', 'left', false ), array( $detail['people'], $detail['withoutApp'], $pick['context'], $pick['problem'], $pick['noApp'] ) );
		self::assertSame( 2, $this->publish( '2030-02' )['told'] );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
	}

	// ----- Hospitality. -----

	public function test_a_host_chosen_by_a_planner_waits_and_nobody_else_sees_that_there_is_one(): void {
		$talk = $this->seen( $this->talk( '2030-02-10' ) );
		Public_Talk_Hospitality::assign( $talk['id'], 'cal' );
		self::assertSame( 'hospitality_host', $this->roles( $talk ) );
		self::assertSame( array(), $this->told() );
		self::assertSame( array( array( 'canOffer' => false, 'arranged' => false, 'mine' => false ), array( 'canOffer' => false, 'arranged' => false, 'mine' => false ) ), array( $this->offer( $talk, 'ann' ), $this->offer( $talk, 'cal' ) ) );
		self::assertSame( 'Cal Example', Public_Talk_Hospitality::state_for_talk( $talk['id'], null, true, true )['hostName'] );
		self::assertNull( Public_Talk_Hospitality::state_for_talk( $talk['id'], null, true )['hostName'] );
		// Also when it is a planner's own name: he offered nothing.
		self::assertSame( array( true, false ), array_slice( array_values( Public_Talk_Hospitality::state_for_talk( $talk['id'], 'cal', false, true ) ), 1, 2 ) );
		self::assertSame( array( array(), array( $talk['id'] ) ), array( array_keys( Public_Talk_Hospitality::hosts_by_talk( array( $talk['id'] ) ) ), array_keys( Public_Talk_Hospitality::hosts_by_talk( array( $talk['id'] ), true ) ) ) );
		self::assertSame( 'Cal Example', Public_Talks::get( $talk['id'] )['hospitalityHost'] );
		self::assertSame( 'hospitality_unavailable', $this->refusal( static fn() => Public_Talk_Hospitality::offer( 'ann', $talk['id'] ) )->error_code() );
		// He cannot take back what he did not offer.
		Public_Talk_Hospitality::withdraw( 'cal', $talk['id'] );
		self::assertSame( 'cal', Public_Talk_Hospitality::host_participant_id( $talk['id'] ) );
		// Another one in his place goes on waiting, also in a published month.
		$this->publishMonth( 'publicTalks', '2030-02' );
		Public_Talk_Hospitality::assign( $talk['id'], 'dan' );
		self::assertSame( 'hospitality_host', $this->roles( $talk ) );
		Public_Talk_Hospitality::clear( $talk['id'] );
		self::assertSame( '', $this->roles( $talk ) );
		self::assertSame( array(), $this->told() );
		// And now it is a published month like any other.
		Public_Talk_Hospitality::assign( $talk['id'], 'ann' );
		self::assertSame( '', $this->roles( $talk ) );
		self::assertSame( array( 'ann: Hospitality host on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_a_publisher_who_offers_himself_never_waits(): void {
		$talk = $this->talk( '2030-02-10', array( 'hospitalityHostId' => 'cal' ) );
		// While the talk is not published, there is nothing to offer for.
		self::assertFalse( $this->offer( $talk, 'ann' )['canOffer'] );
		self::assertSame( 'hospitality_unavailable', $this->refusal( static fn() => Public_Talk_Hospitality::offer( 'cal', $talk['id'] ) )->error_code() );
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'hospitality_host'" );
		// He was chosen without knowing it.
		Public_Talk_Hospitality::offer( 'cal', $talk['id'] );
		self::assertSame( '', $this->roles( $talk ) );
		self::assertSame( array( 'canOffer' => true, 'arranged' => true, 'mine' => true ), $this->offer( $talk, 'cal' ) );
		Public_Talk_Hospitality::withdraw( 'cal', $talk['id'] );
		self::assertTrue( $this->offer( $talk, 'ann' )['canOffer'] );
		Public_Talk_Hospitality::offer( 'ann', $talk['id'] );
		self::assertSame( array( '', true ), array( $this->roles( $talk ), $this->offer( $talk, 'ann' )['mine'] ) );
		self::assertSame( array(), $this->told() );
		// Whoever plans the talks puts somebody else there: ann knew, and he does not yet.
		Public_Talk_Hospitality::assign( $talk['id'], 'ben' );
		self::assertSame( 'hospitality_host', $this->roles( $talk ) );
		self::assertSame( array( 'ann: You are no longer assigned to Hospitality host on Sun 10 Feb 2030.' ), $this->told() );
	}

	// ----- Publish. -----

	public function test_what_waits_is_listed_with_the_words_of_the_notice(): void {
		$visitor = $this->talk( '2030-02-10', array( 'talkNumber' => 12, 'title' => 'Example title', 'chairmanParticipantId' => 'ann', 'watchtowerReaderParticipantId' => 'ben', 'hospitalityHostId' => 'cal' ) );
		$local   = $this->local( '2030-02-17', 'dan', array( 'title' => 'Walk With God', 'chairmanParticipantId' => 'ann' ) );
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = 'speaker' WHERE id = '{$local['id']}'" );
		$picks = Public_Talks::draft_picks( '2030-02', '2030-02' );
		self::assertSame( array( $visitor['id'] . ':speaker', $visitor['id'] . ':chairman', $visitor['id'] . ':watchtower_reader', $visitor['id'] . ':hospitality_host', $local['id'] . ':speaker' ), array_column( $picks, 'key' ) );
		self::assertSame(
			array(
				array( '2030-02', '2030-02-10', true, 'weekend', '', 'Vic Visitor', 'Public talk', 'No. 12 — Example title' ),
				array( '2030-02', '2030-02-10', true, 'weekend', 'ann', 'Ann Example', 'Weekend meeting chairman', '' ),
				array( '2030-02', '2030-02-10', true, 'weekend', 'ben', 'Ben Example', 'Watchtower reader', '' ),
				array( '2030-02', '2030-02-10', true, 'weekend', 'cal', 'Cal Example', 'Hospitality host', '' ),
				array( '2030-02', '2030-02-17', true, 'weekend', 'dan', 'Dan Example', 'Public talk speaker', 'Walk With God' ),
			),
			array_map( array( $this, 'pick' ), $picks )
		);
	}

	public function test_publish_shows_the_month_and_tells_each_person_once(): void {
		$first  = $this->talk( '2030-02-10', array( 'chairmanParticipantId' => 'ann', 'hospitalityHostId' => 'cal' ) );
		$second = $this->local( '2030-02-10', 'dan', array( 'title' => 'Walk With God' ) );
		$part   = $this->seen( $this->local( '2030-02-17', 'eli', array( 'chairmanParticipantId' => 'ben' ) ) );
		Public_Talks::update( $part['id'], array( 'watchtowerReaderParticipantId' => 'dan' ) );
		$march = $this->talk( '2030-03-10', array( 'chairmanParticipantId' => 'ann' ) );
		$this->told();
		$version = Public_Talks::get( $first['id'] )['rowVersion'];
		self::assertCount( 1, $this->publisherSees( '2030-02-01', '2030-02-28' ) );

		// Vic Visitor waits too, but he gets no notice here.
		$draft = Schedule_Drafts::detail( 'publicTalks', '2030-02' );
		self::assertSame( array( 5, 3 ), array( $draft['waiting'], $draft['people'] ) );
		$after = $this->publish( '2030-02' );
		self::assertSame( array( true, 0, 3 ), array( $after['published'], $after['waiting'], $after['told'] ) );
		self::assertSame(
			array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.', 'cal: Hospitality host on Sun 10 Feb 2030.', 'dan: Public talk speaker on Sun 10 Feb 2030.', 'dan: Watchtower reader on Sun 17 Feb 2030.' ),
			$this->withoutTitles( $this->told() )
		);
		self::assertSame( array( '', '', '', 'speaker,chairman' ), array_map( array( $this, 'roles' ), array( $first, $second, $part, $march ) ) );
		self::assertCount( 3, $this->publisherSees( '2030-02-01', '2030-02-28' ) );
		// An edit screen that is open may still be saved.
		self::assertSame( $version, Public_Talks::get( $first['id'] )['rowVersion'] );
		self::assertArrayNotHasKey( 'draftRoles', Public_Talks::update( $first['id'], array( 'expectedVersion' => $version, 'chairmanParticipantId' => 'fay' ) ) );
		self::assertCount( 2, $this->told() );
	}

	public function test_nobody_is_told_of_a_part_on_a_cancelled_weekend(): void {
		$this->regular( 'fay' );
		$talk = $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) );
		Watchtower_Conductors::choose( '2030-02-10', 'ben', null );
		$this->event( 'assembly', '2030-02-09', '2030-02-10', array( 'cancels_weekend' => 1 ) );
		$picks = Public_Talks::draft_picks( '2030-02', '2030-02' );
		self::assertSame( array( array( false, false, false ), array( 'dan', 'ann', 'ben' ) ), array( array_column( $picks, 'held' ), array_column( $picks, 'participantId' ) ) );
		self::assertSame( 0, Schedule_Drafts::detail( 'publicTalks', '2030-02' )['people'] );
		self::assertSame( 0, $this->publish( '2030-02' )['told'] );
		self::assertSame( array(), $this->told() );
		self::assertSame( '', $this->roles( $talk ) );
	}

	public function test_in_a_circuit_visit_only_the_chairman_and_the_reader_are_told(): void {
		$this->event( 'circuit-visit', '2030-02-05', '2030-02-10', array( 'circuit_overseer_name' => 'Cole Overseer' ) );
		$this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) );
		$picks = Public_Talks::draft_picks( '2030-02', '2030-02' );
		self::assertSame( array( 'dan' => false, 'ann' => true ), array_column( $picks, 'held', 'participantId' ) );
		$this->publish( '2030-02' );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_when_a_cancelled_weekend_is_held_after_all_only_published_names_are_told(): void {
		$talk = $this->seen( $this->local( '2030-02-10', 'dan', array( 'chairmanParticipantId' => 'ann' ) ) );
		Public_Talks::update( $talk['id'], array( 'watchtowerReaderParticipantId' => 'ben' ) );
		$this->event( 'assembly', '2030-02-09', '2030-02-10', array( 'cancels_weekend' => 1 ) );
		$before = Weekend_Meetings::talks_not_held( array( array( 'id' => $talk['id'], 'date' => '2030-02-10' ) ) );
		$this->db->query( 'DELETE FROM wp_clm_congregation_events' );
		$this->forget();
		Public_Talks::announce_held_again( $before );
		self::assertSame( array( 'ann: Weekend meeting chairman on Sun 10 Feb 2030.', 'dan: Public talk speaker on Sun 10 Feb 2030.' ), $this->withoutTitles( $this->told() ) );
	}

	public function test_the_watchtower_conductor_of_a_cancelled_weekend_is_told_when_it_is_held_after_all(): void {
		$this->regular( 'fay' );
		Watchtower_Conductors::choose( '2030-02-10', 'ben', null );
		Watchtower_Conductors::choose( '2030-02-17', 'cal', null );
		$event = array( 'type' => 'other', 'label' => 'Hall closed', 'startDate' => '2030-02-09', 'endDate' => '2030-02-17', 'cancelsMidweek' => false, 'cancelsWeekend' => true );
		$id    = (string) Events::create( $event )['id'];
		$this->publish( '2030-02' );
		self::assertSame( array(), $this->told() );

		// Shortened: the second weekend is held. There is no talk on either.
		Events::update( $id, array( 'endDate' => '2030-02-10' ) );
		self::assertSame( array( 'cal: Watchtower conductor on Sun 17 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 17 Feb 2030.' ), $this->told() );
		Events::update( $id, array( 'label' => 'Hall repairs' ) );
		self::assertSame( array(), $this->told() );
		Events::delete( $id );
		self::assertSame( array( 'ben: Watchtower conductor on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_a_conductor_who_waits_is_not_told_when_a_cancelled_weekend_is_held_after_all(): void {
		$this->regular( 'fay' );
		Watchtower_Conductors::choose( '2030-02-10', 'ben', null );
		$id = (string) Events::create( array( 'type' => 'other', 'label' => 'Hall closed', 'startDate' => '2030-02-09', 'endDate' => '2030-02-10', 'cancelsMidweek' => false, 'cancelsWeekend' => true ) )['id'];
		Events::delete( $id );
		self::assertSame( array(), $this->told() );
		$this->publish( '2030-02' );
		self::assertSame( array( 'ben: Watchtower conductor on Sun 10 Feb 2030.', 'fay: You are no longer assigned to Watchtower conductor on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_a_talk_is_not_saved_when_the_published_months_cannot_be_read(): void {
		$this->db->query( 'DROP TABLE wp_clm_schedule_publications' );
		try {
			$this->talk( '2030-02-10' );
			self::fail( 'The talk was saved without knowing whether it waits.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The published schedule months could not be read safely.', $error->getMessage() );
		}
		$this->db->last_error = '';
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_public_talks' ) );
	}

	// ----- Helpers. -----

	/**
	 * A talk by Vic Visitor, as the console gets it.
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
	 * A talk that everybody sees already, in a month that is not published.
	 *
	 * @param array<string,mixed> $talk
	 * @return array<string,mixed>
	 */
	private function seen( array $talk ): array {
		$this->db->query( "UPDATE wp_clm_public_talks SET draft_roles = '' WHERE id = '{$talk['id']}'" );
		return $talk;
	}

	private function talkId( string $date ): string {
		return (string) $this->db->get_var( "SELECT id FROM wp_clm_public_talks WHERE date = '{$date}'" );
	}

	/** @param array<string,mixed> $talk */
	private function roles( array $talk ): string {
		return (string) $this->db->get_var( "SELECT draft_roles FROM wp_clm_public_talks WHERE id = '{$talk['id']}'" );
	}

	/**
	 * The talk as the mobile schedule reads it.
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
			 host.participant_id AS hospitality_host_participant_id
			 FROM wp_clm_public_talks t
			 LEFT JOIN wp_clm_participants speaker ON speaker.id = t.speaker_participant_id
			 LEFT JOIN wp_clm_participants chairman ON chairman.id = t.chairman_participant_id
			 LEFT JOIN wp_clm_participants reader ON reader.id = t.watchtower_reader_participant_id
			 LEFT JOIN wp_clm_public_talk_hosts host ON host.talk_id = t.id
			 WHERE {$where} ORDER BY t.date, t.id"
		);
	}

	/** @return list<array<string,mixed>> The talks of these dates for somebody who plans nothing. */
	private function publisherSees( string $from, ?string $to = null ): array {
		$rows = array_filter( $this->rows( "t.date BETWEEN '{$from}' AND '" . ( $to ?? $from ) . "'" ), static fn( array $row ): bool => ! Public_Talks::is_hidden_from_publishers( $row ) );
		return array_map( static fn( array $row ): array => Public_Talks::mobile_projection( $row ), array_values( $rows ) );
	}

	/**
	 * @param array<string,mixed> $talk
	 * @return array<string,mixed> What a publisher is told of its hospitality.
	 */
	private function offer( array $talk, string $participant_id ): array {
		return Public_Talk_Hospitality::state_for_talk( $talk['id'], $participant_id, false );
	}

	private function regular( string $id ): void {
		$this->put( 'watchtower_conductors', array( 'id' => 'regular-' . $id, 'kind' => 'regular', 'starts_on' => '2030-01-01', 'participant_id' => $id, 'switched_off' => 0 ) );
	}

	/** @return array{?string,?string} Who conducts on 10 February for everybody, and for whoever plans. */
	private function conductors(): array {
		return array_map( static fn( bool $with_drafts ): ?string => Watchtower_Conductors::for_dates( array( '2030-02-10' ), true, $with_drafts )['2030-02-10']['participantId'], array( false, true ) );
	}

	/** @return array<string,mixed> */
	private function weekendConductor( bool $with_drafts ): array {
		return Weekend_Meetings::between( '2030-02-10', '2030-02-10', false, $with_drafts )[0]['conductor'];
	}

	/** @return array<string,mixed> */
	private function publish( string $month ): array {
		return Schedule_Drafts::publish( array( 'kind' => 'publicTalks', 'month' => $month, 'expectedToken' => Schedule_Drafts::detail( 'publicTalks', $month )['stateToken'] ) );
	}

	/**
	 * @param array<string,mixed> $pick
	 * @return list<mixed>
	 */
	private function pick( array $pick ): array {
		return array_map( static fn( string $key ): mixed => $pick[ $key ], array( 'month', 'date', 'held', 'meeting', 'participantId', 'name', 'label', 'context' ) );
	}

	/**
	 * The notices without what they say of the talk itself.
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
}
