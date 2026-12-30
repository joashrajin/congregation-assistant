<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * What the four schedules share while they wait to be published: which month
 * owns a date, whether the next name waits, what Publish shows and refuses, who
 * is reminded and when, and which months the upgrade counts as published.
 *
 * Today is Thursday 10 January 2030. What each schedule does with its own names
 * is in the tests of that schedule.
 */
final class ScheduleDraftsTest extends TestCase {
	use DraftScheduleSite;

	/** Plans the midweek meeting only, a group overseer who plans nothing, and a planner without a publisher. */
	private const MIDWEEK_ONLY = 993318;
	private const OVERSEER     = 993319;
	private const UNLINKED     = 993320;

	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged = array();
	private mixed $actions  = null;
	private mixed $timezone = null;

	protected function setUp(): void {
		$this->actions  = $GLOBALS['clm_test_actions'] ?? null;
		$this->timezone = $GLOBALS['clm_test_timezone'] ?? null;
		$this->openSite( Capabilities::MANAGE_MEETING_PROGRAM );
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$this->account( self::SITE_USER, Capabilities::ROLE_COORDINATOR, array_values( Schedule_Drafts::CAPABILITIES ), 'fay' );
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
		$this->part( 'reading', self::FIRST, 'Bible Reading', 'bibleReading' );
		$this->part( 'gems', self::FIRST, 'Spiritual Gems', 'gems' );
		$this->part( 'talk', self::SECOND, 'Talk', 'talk' );
		$this->part( 'march', self::MARCH, 'Talk', 'talk' );
	}

	protected function tearDown(): void {
		$this->closeSite();
		$GLOBALS['clm_test_actions']  = $this->actions;
		$GLOBALS['clm_test_timezone'] = $this->timezone;
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array_flip( array( self::MIDWEEK_ONLY, self::OVERSEER, self::UNLINKED ) ) ) );
	}

	/** A notice that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	// ----- Months. -----

	public function test_a_week_belongs_to_the_month_of_its_monday(): void {
		self::assertSame( '2030-01', Schedule_Drafts::month_of( '2030-01-28' ) );
		self::assertSame( '2030-01', Schedule_Drafts::month_of( '2030-02-03' ) );
		self::assertSame( '2030-02', Schedule_Drafts::month_of( '2030-02-04' ) );
		self::assertSame( '2029-12', Schedule_Drafts::month_of( '2030-01-01' ) );
		self::assertSame( '2030-01', Schedule_Drafts::current_month() );
		// Friday 1 February is still in the week, and the month, of Monday 28 January.
		$GLOBALS['clm_test_now'] = '2030-02-01 12:00:00';
		self::assertSame( '2030-01', Schedule_Drafts::current_month() );
	}

	public function test_a_name_waits_until_its_month_is_published_and_one_from_auto_fill_always(): void {
		foreach ( array_keys( Schedule_Drafts::CAPABILITIES ) as $kind ) {
			self::assertTrue( Schedule_Drafts::waits( $kind, '2030-02' ), $kind );
			self::assertFalse( Schedule_Drafts::is_published( $kind, '2030-02' ), $kind );
		}
		$this->publishMonth( 'midweek', '2030-02' );
		self::assertFalse( Schedule_Drafts::waits( 'midweek', '2030-02' ) );
		self::assertTrue( Schedule_Drafts::waits( 'midweek', '2030-02', true ) );
		// Each schedule and each month is published by itself.
		self::assertTrue( Schedule_Drafts::waits( 'support', '2030-02' ) );
		self::assertTrue( Schedule_Drafts::waits( 'midweek', '2030-03' ) );
		// Nothing new waits in a month that is over, whether it was published or not.
		self::assertFalse( Schedule_Drafts::waits( 'support', '2029-12' ) );
		// A month that was only reminded of is not published.
		$this->put( 'schedule_publications', array( 'kind' => 'support', 'month' => '2030-02', 'reminded_for' => '2030-02-07', 'reminded_step' => 14 ) );
		self::assertTrue( Schedule_Drafts::waits( 'support', '2030-02' ) );
	}

	public function test_the_unpublished_months_of_a_range_leave_out_what_is_over(): void {
		$this->publishMonth( 'midweek', '2030-01' );
		$this->publishMonth( 'service', '2030-02' );
		self::assertSame(
			array( 'midweek' => array( '2030-02' ), 'support' => array( '2030-01', '2030-02' ), 'service' => array( '2030-01' ), 'publicTalks' => array( '2030-01', '2030-02' ) ),
			Schedule_Drafts::unpublished_months( '2029-11-01', '2030-02-28' )
		);
		// 1 February belongs to the week, and so to the month, of 28 January.
		self::assertSame( array( '2030-01', '2030-02' ), Schedule_Drafts::unpublished_months( '2030-02-01', '2030-02-28' )['support'] );
		self::assertSame( array( 'midweek' => array(), 'support' => array(), 'service' => array(), 'publicTalks' => array() ), Schedule_Drafts::unpublished_months( '2029-10-01', '2029-12-31' ) );
	}

	public function test_months_that_cannot_be_read_are_not_taken_for_published_or_unpublished(): void {
		$this->db->query( 'DROP TABLE wp_clm_schedule_publications' );
		foreach ( array(
			static fn(): bool => Schedule_Drafts::waits( 'midweek', '2030-02' ),
			static fn(): array => Schedule_Drafts::unpublished_months( '2030-02-01', '2030-02-28' ),
			static fn(): array => Schedule_Drafts::overview( array( 'midweek' ) ),
		) as $read ) {
			try {
				$read();
				self::fail( 'The months were taken as read.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The published schedule months could not be read safely.', $error->getMessage() );
			}
		}
		$this->db->last_error = '';
	}

	// ----- What Publish shows. -----

	public function test_the_overview_has_the_months_in_which_names_wait_soonest_first(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'gems', 'ben' );
		$this->midweek( 'a-3', 'talk', 'ann' );
		$this->midweek( 'a-4', 'march', 'cal' );
		$this->midweek( 'a-5', 'talk', 'dan', 0, 'assistant' );
		$this->support( 's-1', self::SECOND, 'hallAttendant', 'eli' );
		self::assertSame(
			array(
				array( 'kind' => 'midweek', 'month' => '2030-02', 'published' => true, 'publishedAt' => '2030-01-02 08:00:00', 'waiting' => 3, 'people' => 2, 'firstDate' => '2030-02-07', 'daysLeft' => 28, 'urgent' => false ),
				array( 'kind' => 'support', 'month' => '2030-02', 'published' => false, 'publishedAt' => null, 'waiting' => 1, 'people' => 1, 'firstDate' => '2030-02-14', 'daysLeft' => 35, 'urgent' => false ),
				array( 'kind' => 'midweek', 'month' => '2030-03', 'published' => false, 'publishedAt' => null, 'waiting' => 1, 'people' => 1, 'firstDate' => '2030-03-07', 'daysLeft' => 56, 'urgent' => false ),
			),
			Schedule_Drafts::overview( array( 'midweek', 'support' ) )
		);
		self::assertSame( array( '2030-02' ), array_column( Schedule_Drafts::overview( array( 'support' ) ), 'month' ) );
		self::assertSame( array(), Schedule_Drafts::overview( array() ) );
		// With every month of a range, also one in which nothing waits.
		$all = Schedule_Drafts::overview( array( 'midweek', 'service' ), '2030-01', '2030-02', true );
		self::assertSame( array( array( 'midweek', '2030-01', 0 ), array( 'service', '2030-01', 0 ), array( 'midweek', '2030-02', 3 ), array( 'service', '2030-02', 0 ) ), array_map( static fn( array $month ): array => array( $month['kind'], $month['month'], $month['waiting'] ), $all ) );
	}

	public function test_a_draft_is_urgent_from_fourteen_days_before_its_first_coming_date(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'talk', 'ben' );
		$first = static fn(): array => array_intersect_key( Schedule_Drafts::overview( array( 'midweek' ) )[0], array_flip( array( 'firstDate', 'daysLeft', 'urgent' ) ) );
		$GLOBALS['clm_test_now'] = '2030-01-23 12:00:00';
		self::assertSame( array( 'firstDate' => '2030-02-07', 'daysLeft' => 15, 'urgent' => false ), $first() );
		$GLOBALS['clm_test_now'] = '2030-01-24 00:05:00';
		self::assertSame( array( 'firstDate' => '2030-02-07', 'daysLeft' => 14, 'urgent' => true ), $first() );
		$GLOBALS['clm_test_now'] = '2030-02-07 23:00:00';
		self::assertSame( 0, $first()['daysLeft'] );
		// The first week is over: the next date counts.
		$GLOBALS['clm_test_now'] = '2030-02-08 06:00:00';
		self::assertSame( array( 'firstDate' => '2030-02-14', 'daysLeft' => 6, 'urgent' => true ), $first() );
		$GLOBALS['clm_test_now'] = '2030-02-15 06:00:00';
		self::assertSame( array( 'firstDate' => null, 'daysLeft' => null, 'urgent' => false ), $first() );
	}

	public function test_a_cancelled_meeting_does_not_count_for_the_first_date(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'talk', 'ben' );
		$this->event( 'assembly', '2030-02-07', '2030-02-07', array( 'cancels_midweek' => 1 ) );
		$detail = Schedule_Drafts::detail( 'midweek', '2030-02' );
		self::assertSame( array( false, true ), array_column( $detail['picks'], 'held' ) );
		self::assertSame( array( 2, 1, '2030-02-14' ), array( $detail['waiting'], $detail['people'], $detail['firstDate'] ) );
		self::assertSame( 1, $this->publish( 'midweek', '2030-02' )['told'] );
		self::assertSame( array( 'ben: Talk on Thu 14 Feb 2030.' ), $this->told() );
	}

	public function test_the_detail_lists_every_waiting_name_by_date_and_who_can_no_longer_do_it(): void {
		$this->person( 'gus', array( 'leave_date' => '2030-02-10' ) );
		$this->person( 'hal', array( 'away_periods' => '[{"start":"2030-02-13","end":"2030-02-15","days":"both","note":"Private reason"}]' ) );
		$this->midweek( 'z-1', 'reading', 'gus' );
		$this->midweek( 'a-2', 'gems', 'hal' );
		$this->midweek( 'a-3', 'talk', 'hal' );
		$this->midweek( 'a-4', 'talk', 'gus', 1, 'assistant' );
		$this->midweek( 'published', 'gems', 'ben', 0, 'assistant' );
		$detail = Schedule_Drafts::detail( 'midweek', '2030-02' );
		self::assertSame( array( 'kind', 'month', 'published', 'publishedAt', 'waiting', 'people', 'firstDate', 'daysLeft', 'urgent', 'archived', 'stateToken', 'withoutApp', 'offlineFollowUp', 'picks' ), array_keys( $detail ) );
		self::assertSame( array( 4, 2, false ), array( $detail['waiting'], $detail['people'], $detail['archived'] ) );
		self::assertSame( array( 'date', 'held', 'participantId', 'name', 'label', 'context', 'problem', 'noApp' ), array_keys( $detail['picks'][0] ) );
		self::assertSame(
			array( array( '2030-02-07', 'Hal Example', null ), array( '2030-02-07', 'Gus Example', null ), array( '2030-02-14', 'Hal Example', 'away' ), array( '2030-02-14', 'Gus Example', 'left' ) ),
			array_map( static fn( array $pick ): array => array( $pick['date'], $pick['name'], $pick['problem'] ), $detail['picks'] )
		);
		self::assertStringNotContainsString( 'Private reason', (string) wp_json_encode( $detail ) );
		// A problem does not stop publishing. Neither has the app, so nobody gets a notice.
		self::assertSame( array( 0, 0 ), array_values( array_intersect_key( $this->publish( 'midweek', '2030-02' ), array_flip( array( 'waiting', 'told' ) ) ) ) );
	}

	// ----- The state token, and what Publish refuses. -----

	public function test_the_state_token_changes_with_what_publish_would_send_and_with_nothing_else(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$token = static fn(): string => Schedule_Drafts::detail( 'midweek', '2030-02' )['stateToken'];
		$first = $token();
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $first );
		self::assertSame( $first, $token() );
		$this->midweek( 'seen', 'gems', 'ben', 0 );
		$this->midweek( 'march', 'march', 'ben' );
		$this->support( 's-1', self::FIRST, 'hallAttendant', 'ben' );
		$this->db->update( 'wp_clm_assignments', array( 'updated_at' => '2030-01-09 09:00:00' ), array( 'id' => 'a-1' ) );
		self::assertSame( $first, $token() );

		$this->db->update( 'wp_clm_assignments', array( 'participant_id' => 'cal' ), array( 'id' => 'a-1' ) );
		$second = $token();
		self::assertNotSame( $first, $second );
		$this->midweek( 'a-2', 'talk', 'ann' );
		$third = $token();
		self::assertNotContains( $third, array( $first, $second ) );
		// The meeting of that week moves to Tuesday: another date would be told.
		$this->event( 'circuit-visit', '2030-02-05', '2030-02-10' );
		self::assertNotContains( $token(), array( $first, $second, $third ) );
	}

	public function test_a_draft_that_changed_since_it_was_shown_is_not_published(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$shown = Schedule_Drafts::detail( 'midweek', '2030-02' );
		$this->midweek( 'a-2', 'gems', 'ben' );
		$refused = $this->refusal( static fn() => Schedule_Drafts::publish( array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $shown['stateToken'] ) ) );
		self::assertSame( array( 409, 'draft_changed' ), array( $refused->status(), $refused->error_code() ) );
		$this->assertNothingPublished( 2 );
		self::assertSame( 2, $this->publish( 'midweek', '2030-02' )['told'] );
	}

	public function test_when_nothing_waits_nothing_is_published(): void {
		$this->midweek( 'seen', 'gems', 'ben', 0 );
		$token   = Schedule_Drafts::detail( 'midweek', '2030-02' )['stateToken'];
		$refused = $this->refusal( static fn() => Schedule_Drafts::publish( array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $token ) ) );
		self::assertSame( array( 409, 'nothing_to_publish' ), array( $refused->status(), $refused->error_code() ) );
		$this->assertNothingPublished( 0 );
		self::assertTrue( Schedule_Drafts::waits( 'midweek', '2030-02' ) );
	}

	public function test_an_archived_month_is_not_published(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->db->insert( 'wp_clm_settings', array( 'setting_key' => 'scheduleArchivedMonths', 'setting_value' => '["2030-02"]', 'is_encrypted' => 0, 'updated_at' => '2030-01-01 00:00:00' ) );
		$detail = Schedule_Drafts::detail( 'midweek', '2030-02' );
		self::assertTrue( $detail['archived'] );
		$refused = $this->refusal( static fn() => Schedule_Drafts::publish( array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $detail['stateToken'] ) ) );
		self::assertSame( array( 409, 'month_archived' ), array( $refused->status(), $refused->error_code() ) );
		$this->assertNothingPublished( 1 );
		self::assertFalse( Schedule_Drafts::detail( 'support', '2030-02' )['archived'] );
	}

	public function test_a_wrong_request_is_refused_before_anything_is_read(): void {
		$token = str_repeat( 'a', 64 );
		foreach ( array(
			array( 'kind' => 'territory', 'month' => '2030-02', 'expectedToken' => $token ),
			array( 'kind' => 'midweek', 'month' => '2030-13', 'expectedToken' => $token ),
			array( 'kind' => 'midweek', 'month' => array( '2030-02' ), 'expectedToken' => $token ),
			array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => '' ),
			array( 'kind' => 'midweek', 'month' => '2030-02' ),
			array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $token, 'silent' => true ),
		) as $input ) {
			self::assertSame( 400, $this->refusal( static fn() => Schedule_Drafts::publish( $input ) )->status(), (string) wp_json_encode( $input ) );
		}
		self::assertSame( 400, $this->refusal( static fn() => Schedule_Drafts::detail( null, '2030-02' ) )->status() );
		self::assertSame( 400, $this->refusal( static fn() => Schedule_Drafts::detail( 'midweek', null ) )->status() );
	}

	public function test_only_who_plans_a_schedule_sees_and_publishes_its_draft(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->support( 's-1', self::FIRST, 'hallAttendant', 'ben' );
		$token = Schedule_Drafts::detail( 'support', '2030-02' )['stateToken'];
		$this->account( self::MIDWEEK_ONLY, Capabilities::ROLE_SECRETARY, array( Capabilities::MANAGE_MEETING_PROGRAM ), 'eli' );
		$this->signIn( self::MIDWEEK_ONLY );
		self::assertSame( array( 'midweek' ), Schedule_Drafts::manageable_kinds() );
		self::assertSame( 1, Schedule_Drafts::detail( 'midweek', '2030-02' )['waiting'] );
		self::assertSame( 403, $this->refusal( static fn() => Schedule_Drafts::detail( 'support', '2030-02' ) )->status() );
		self::assertSame( 403, $this->refusal( static fn() => Schedule_Drafts::publish( array( 'kind' => 'support', 'month' => '2030-02', 'expectedToken' => $token ) ) )->status() );
		// Planning is for the whole congregation: one group of two is not enough.
		$this->put( 'groups', array( 'id' => 2, 'public_id' => 'g2', 'label' => 'Group 2', 'display_order' => 2 ) );
		self::assertSame( array(), Schedule_Drafts::manageable_kinds() );
		self::assertSame( 403, $this->refusal( static fn() => Schedule_Drafts::detail( 'midweek', '2030-02' ) )->status() );
		$this->assertNothingPublished( 1 );
	}

	// ----- Publish. -----

	public function test_publish_shows_the_month_and_tells_each_person_of_each_part_once(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'talk', 'ann' );
		$this->midweek( 'a-3', 'gems', 'ben' );
		$this->midweek( 'march', 'march', 'cal' );
		$after = $this->publish( 'midweek', '2030-02' );
		self::assertSame( array( true, 0, array(), 2 ), array( $after['published'], $after['waiting'], $after['picks'], $after['told'] ) );
		self::assertNotNull( $after['publishedAt'] );
		self::assertSame( array( 'ann: Bible Reading on Thu 7 Feb 2030.', 'ann: Talk on Thu 14 Feb 2030.', 'ben: Spiritual Gems on Thu 7 Feb 2030.' ), $this->told() );
		// Only that month of that schedule.
		self::assertSame( array( 'march' ), array_column( $this->db->get_results( 'SELECT id FROM wp_clm_assignments WHERE is_draft = 1' ), 'id' ) );
		self::assertSame( array( array( 'kind' => 'midweek', 'month' => '2030-02', 'published_by' => (string) self::SITE_USER ) ), $this->db->get_results( 'SELECT kind, month, published_by FROM wp_clm_schedule_publications' ) );
		self::assertFalse( Schedule_Drafts::waits( 'midweek', '2030-02' ) );
		self::assertSame( array( array( 'action_name' => 'schedule_draft.publish', 'object_id' => 'midweek:2030-02' ) ), $this->db->get_results( "SELECT action_name, object_id FROM wp_clm_audit_log WHERE object_type = 'schedule_draft'" ) );
		self::assertStringContainsString( '"count":3', (string) $this->db->get_var( "SELECT metadata FROM wp_clm_audit_log WHERE object_type = 'schedule_draft'" ) );
		self::assertSame( 0, $after['withoutApp'] );
		self::assertSame( array(), $after['offlineFollowUp'] );
	}

	public function test_publish_returns_offline_follow_up_and_without_app_for_unconnected_publishers(): void {
		$this->person( 'gus' );
		$this->person( 'hal' );
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'gems', 'gus' );
		$this->midweek( 'a-3', 'talk', 'gus' );
		$this->midweek( 'a-4', 'talk', 'hal', 1, 'assistant' );
		// Cancelled meeting is excluded from offline follow-up just as nobody is told.
		$this->event( 'assembly', '2030-02-14', '2030-02-14', array( 'cancels_midweek' => 1 ) );
		$after = $this->publish( 'midweek', '2030-02' );
		self::assertSame( 1, $after['told'] );
		self::assertSame( 1, $after['withoutApp'] );
		self::assertSame(
			array(
				array(
					'date'          => '2030-02-07',
					'participantId' => 'gus',
					'name'          => 'Gus Example',
					'label'         => 'Spiritual Gems',
					'context'       => '',
				),
			),
			$after['offlineFollowUp']
		);
		self::assertSame( array(), $after['picks'] );
	}

	public function test_publishing_again_keeps_the_first_day_and_forgets_the_reminder(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->db->update( 'wp_clm_schedule_publications', array( 'reminded_for' => '2030-02-07', 'reminded_step' => 14 ), array( 'kind' => 'midweek' ) );
		$this->midweek( 'a-1', 'reading', 'ann' );
		$after = $this->publish( 'midweek', '2030-02' );
		self::assertSame( array( '2030-01-02 08:00:00', 1 ), array( $after['publishedAt'], $after['told'] ) );
		self::assertSame( array( 'reminded_for' => null, 'reminded_step' => null ), $this->db->get_row( 'SELECT reminded_for, reminded_step FROM wp_clm_schedule_publications' ) );
	}

	public function test_whoever_has_no_app_is_marked_and_not_counted_as_told(): void {
		$this->person( 'gus' );
		$this->person( 'hal' );
		$this->app( 'hal' );
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'gems', 'gus' );
		$this->midweek( 'a-3', 'talk', 'gus' );
		$this->midweek( 'a-4', 'talk', 'hal', 1, 'assistant' );
		$who = static function (): array {
			$detail = Schedule_Drafts::detail( 'midweek', '2030-02' );
			$marked = array_filter( $detail['picks'], static fn( array $pick ): bool => $pick['noApp'] );
			return array( $detail['people'], $detail['withoutApp'], array_map( static fn( array $pick ): string => $pick['name'] . ' ' . $pick['date'], array_values( $marked ) ) );
		};
		self::assertSame( array( 3, 1, array( 'Gus Example 2030-02-07', 'Gus Example 2030-02-14' ) ), $who() );
		// A phone that was disconnected, or that nobody used for so long that its login is over, is none.
		$this->db->query( "UPDATE wp_clm_mobile_devices SET revoked_at = '2030-01-01 00:00:00' WHERE id = 'phone-hal'" );
		self::assertSame( array( 3, 2 ), array_slice( $who(), 0, 2 ) );
		$this->db->query( "UPDATE wp_clm_mobile_devices SET revoked_at = NULL, refresh_expires_at = '2020-01-01 00:00:00' WHERE id = 'phone-hal'" );
		self::assertSame( array( 3, 2 ), array_slice( $who(), 0, 2 ) );
		// Nobody has to be told of a meeting that is not held.
		$this->event( 'assembly', '2030-02-07', '2030-02-07', array( 'cancels_midweek' => 1 ) );
		self::assertSame( array( 2, 2, array( 'Gus Example 2030-02-14', 'Hal Example 2030-02-14' ) ), array( $who()[0], $who()[1], ( static function ( array $names ): array { sort( $names ); return $names; } )( $who()[2] ) ) );
		$this->db->query( "UPDATE wp_clm_mobile_devices SET refresh_expires_at = '2099-01-01 00:00:00' WHERE id = 'phone-hal'" );
		self::assertSame( 1, $this->publish( 'midweek', '2030-02' )['told'] );
		// The Inbox has it all the same, for when Gus connects.
		self::assertSame( array( 'gus: Talk on Thu 14 Feb 2030.', 'hal: Talk (Assistant) on Thu 14 Feb 2030.' ), $this->told() );
	}

	public function test_a_draft_is_not_shown_while_it_cannot_be_read_who_has_the_app(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->db->query( 'ALTER TABLE wp_clm_mobile_devices RENAME TO wp_clm_mobile_devices_gone' );
		$this->expectException( RuntimeException::class );
		Schedule_Drafts::detail( 'midweek', '2030-02' );
	}

	public function test_nobody_is_told_of_a_date_that_is_over(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'talk', 'ben' );
		$GLOBALS['clm_test_now'] = '2030-02-08 12:00:00';
		$shown = Schedule_Drafts::detail( 'midweek', '2030-02' );
		self::assertSame( array( 2, 1 ), array( $shown['waiting'], $shown['people'] ) );
		self::assertSame( 1, $this->publish( 'midweek', '2030-02' )['told'] );
		self::assertSame( array( 'ben: Talk on Thu 14 Feb 2030.' ), $this->told() );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_assignments WHERE is_draft = 1' ) );
	}

	public function test_a_publication_that_cannot_be_saved_publishes_no_name(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->db->failWritesTo = 'clm_schedule_publications';
		try {
			$this->publish( 'midweek', '2030-02' );
			self::fail( 'It counted as published.' );
		} catch ( RuntimeException $error ) {
			self::assertNotInstanceOf( Domain_Error::class, $error );
		}
		$this->db->failWritesTo = '';
		$this->db->last_error   = '';
		$this->assertNothingPublished( 1 );
	}

	// ----- Reminders. -----

	public function test_a_planner_is_reminded_once_at_each_step_and_told_the_month_but_no_name(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->midweek( 'a-2', 'gems', 'ben' );
		$sent = array();
		// Every hour from 20 January until the meeting on Thursday 7 February is over.
		for ( $at = new DateTimeImmutable( '2030-01-20 00:20:00' ); $at < new DateTimeImmutable( '2030-02-09 00:00:00' ); $at = $at->modify( '+1 hour' ) ) {
			$GLOBALS['clm_test_now'] = $at->format( 'Y-m-d H:i:s' );
			Schedule_Drafts::send_due_reminders();
			foreach ( $this->told() as $told ) {
				$sent[ $at->format( 'Y-m-d H:i' ) ] = $told;
			}
		}
		$reminder = 'fay: The midweek meeting schedule for February 2030 has 2 names that nobody else can see yet. The first is for Thursday 7 February. Publish it in WordPress or in the newest version of the app when it is ready.';
		self::assertSame( array( '2030-01-24 08:20' => $reminder, '2030-01-31 08:20' => $reminder, '2030-02-04 08:20' => $reminder, '2030-02-06 08:20' => $reminder ), $sent );
	}

	public function test_a_reminder_missed_on_its_day_goes_out_later_and_only_the_last_one(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		self::assertCount( 1, $this->remindedAt( '2030-02-03 15:00:00' ) );
		self::assertSame( array( 'reminded_for' => '2030-02-07', 'reminded_step' => '7', 'published_at' => null ), $this->db->get_row( 'SELECT reminded_for, reminded_step, published_at FROM wp_clm_schedule_publications' ) );
		self::assertSame( array(), $this->remindedAt( '2030-02-03 16:00:00' ) );
		self::assertCount( 1, $this->remindedAt( '2030-02-04 08:00:00' ) );
	}

	public function test_reminders_keep_to_the_day_and_leave_whoever_is_still_working_alone(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		foreach ( array( '2030-01-23 12:00:00', '2030-01-24 07:59:00', '2030-01-24 20:00:00' ) as $not_yet ) {
			self::assertSame( array(), $this->remindedAt( $not_yet ), $not_yet );
		}
		// A name was changed at 16:00 the day before: quiet for twenty hours.
		$this->db->update( 'wp_clm_assignments', array( 'updated_at' => '2030-01-23 16:00:00' ), array( 'id' => 'a-1' ) );
		self::assertSame( array(), $this->remindedAt( '2030-01-24 11:59:00' ) );
		self::assertCount( 1, $this->remindedAt( '2030-01-24 12:00:00' ) );
		// The day before the meeting there is no quiet time left.
		$this->db->update( 'wp_clm_assignments', array( 'updated_at' => '2030-02-06 07:30:00' ), array( 'id' => 'a-1' ) );
		self::assertCount( 1, $this->remindedAt( '2030-02-06 08:00:00' ) );
	}

	public function test_an_earlier_first_date_is_reminded_of_again_and_a_published_month_never(): void {
		$this->midweek( 'a-2', 'talk', 'ben' );
		self::assertCount( 1, $this->remindedAt( '2030-02-01 09:00:00' ) );
		self::assertSame( array(), $this->remindedAt( '2030-02-01 10:00:00' ) );
		$this->midweek( 'a-1', 'reading', 'ann' );
		self::assertCount( 1, $this->remindedAt( '2030-02-01 11:00:00' ) );
		$this->publish( 'midweek', '2030-02' );
		$this->told();
		self::assertSame( array(), $this->remindedAt( '2030-02-06 11:00:00' ) );
	}

	public function test_nobody_is_reminded_of_a_month_that_is_archived_until_it_is_restored(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->support( 's-1', self::FIRST, 'hallAttendant', 'ben' );
		$this->db->insert( 'wp_clm_settings', array( 'setting_key' => 'scheduleArchivedMonths', 'setting_value' => '["2030-02"]', 'is_encrypted' => 0, 'updated_at' => '2030-01-01 00:00:00' ) );
		$told = $this->remindedAt( '2030-01-24 09:00:00' );
		self::assertCount( 1, $told );
		self::assertStringContainsString( 'The support roster for February 2030', $told[0] );
		// Nor is it shown as urgent, although the names are still counted.
		$urgent = array_column( Schedule_Drafts::overview( array( 'midweek', 'support' ) ), null, 'kind' );
		self::assertSame( array( false, 1, 14 ), array( $urgent['midweek']['urgent'], $urgent['midweek']['waiting'], $urgent['midweek']['daysLeft'] ) );
		self::assertTrue( $urgent['support']['urgent'] );

		$this->db->update( 'wp_clm_settings', array( 'setting_value' => '[]' ), array( 'setting_key' => 'scheduleArchivedMonths' ) );
		self::assertCount( 1, $this->remindedAt( '2030-01-24 10:00:00' ) );
		self::assertTrue( Schedule_Drafts::overview( array( 'midweek' ) )[0]['urgent'] );
	}

	public function test_every_publisher_who_plans_that_schedule_is_reminded_and_nobody_else(): void {
		$this->midweek( 'a-1', 'reading', 'ann' );
		$this->support( 's-1', self::FIRST, 'hallAttendant', 'ben' );
		$this->account( self::MIDWEEK_ONLY, Capabilities::ROLE_SECRETARY, array( Capabilities::MANAGE_MEETING_PROGRAM ), 'eli' );
		$this->account( self::OVERSEER, Capabilities::ROLE_GROUP_OVERSEER, array(), 'dan' );
		$this->account( self::UNLINKED, Capabilities::ROLE_SERVICE_OVERSEER, array_values( Schedule_Drafts::CAPABILITIES ), null );
		$told = $this->remindedAt( '2030-01-24 09:00:00' );
		self::assertSame( array( 'eli', 'fay', 'fay' ), array_map( static fn( string $line ): string => strstr( $line, ':', true ), $told ) );
		self::assertStringContainsString( 'The midweek meeting schedule for February 2030 has 1 name that nobody else can see yet. It is for Thursday 7 February.', $told[0] );
		self::assertStringContainsString( 'The support roster for February 2030', $told[2] );
		// A planner who left the congregation is not reminded any more.
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => '2030-01-30' ), array( 'id' => 'eli' ) );
		self::assertSame( array( 'fay', 'fay' ), array_map( static fn( string $line ): string => strstr( $line, ':', true ), $this->remindedAt( '2030-01-31 09:00:00' ) ) );
	}

	public function test_one_schedule_that_cannot_be_read_keeps_no_other_from_being_reminded_of(): void {
		$this->support( 's-1', self::FIRST, 'hallAttendant', 'ben' );
		$this->db->query( 'ALTER TABLE wp_clm_meeting_parts RENAME TO gone' );
		$GLOBALS['clm_test_now'] = '2030-01-24 09:00:00';
		try {
			Schedule_Drafts::send_due_reminders();
			self::fail( 'The failure was hidden.' );
		} catch ( RuntimeException ) {
			$this->db->last_error = '';
		}
		self::assertCount( 1, $this->told() );
	}

	// ----- The upgrade. -----

	public function test_every_coming_month_that_already_has_names_counts_as_published(): void {
		$this->week( 'week-dec', 'DECEMBER 24-30', 12 );
		$this->part( 'dec', 'week-dec', 'Talk', 'talk' );
		$this->midweek( 'old', 'dec', 'ann', 0 );
		$this->db->update( 'wp_clm_meeting_weeks', array( 'year' => 2029 ), array( 'id' => 'week-dec' ) );
		$this->midweek( 'a-1', 'reading', 'ann', 0 );
		$this->support( 's-1', self::MARCH, 'hallAttendant', 'ben', 0 );
		// Friday 1 February: a weekly slot belongs to January, the first-week afternoon to February.
		$this->put( 'service_schedule_assignments', array( 'id' => 'c-1', 'kind' => 'weekday_group_lead', 'slot_key' => 'weekday', 'assignment_date' => '2030-02-01', 'group_id' => 1, 'participant_id' => 'cal' ) );
		$this->put( 'service_schedule_assignments', array( 'id' => 'c-2', 'kind' => 'first_week_afternoon_lead', 'slot_key' => 'afternoon', 'assignment_date' => '2030-02-01', 'group_id' => 1, 'participant_id' => 'cal' ) );
		$this->put( 'public_talks', array( 'id' => 't-1', 'date' => '2030-03-03', 'title' => 'A talk' ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'w-1', 'kind' => 'week', 'starts_on' => '2030-04-01', 'participant_id' => 'dan' ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'w-2', 'kind' => 'regular', 'starts_on' => '2030-05-06', 'participant_id' => 'dan' ) );
		$this->publishMonth( 'publicTalks', '2030-02' );

		Schedule_Drafts::publish_existing_months();
		Schedule_Drafts::publish_existing_months();

		$rows = $this->db->get_results( 'SELECT kind, month, published_at, published_by FROM wp_clm_schedule_publications ORDER BY kind, month' );
		self::assertSame(
			array( 'midweek 2030-02', 'publicTalks 2030-02', 'publicTalks 2030-04', 'service 2030-01', 'service 2030-02', 'support 2030-03' ),
			array_map( static fn( array $row ): string => $row['kind'] . ' ' . $row['month'], $rows )
		);
		self::assertSame( array(), array_filter( $rows, static fn( array $row ): bool => null === $row['published_at'] ) );
		// One that was published keeps its day and who did it; the upgrade itself is nobody.
		self::assertSame( array( '2030-01-02 08:00:00', (string) self::SITE_USER ), array( $rows[1]['published_at'], $rows[1]['published_by'] ) );
		self::assertNull( $rows[0]['published_by'] );
		// What was there stays seen, and nobody hears of it again.
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_assignments WHERE is_draft = 1' ) );
		self::assertSame( array(), $this->told() );
	}

	/** An older version was put back, and this one came again: its upgrade step runs a second time. */
	public function test_the_upgrade_publishes_no_month_in_which_a_name_waits(): void {
		$this->midweek( 'a-1', 'reading', 'ann', 0 );
		$this->midweek( 'a-2', 'reading', 'ben', 1, 'assistant' );
		$this->support( 's-1', self::MARCH, 'hallAttendant', 'ben' );
		$this->put( 'service_schedule_assignments', array( 'id' => 'c-1', 'kind' => 'weekday_group_lead', 'slot_key' => 'weekday', 'assignment_date' => '2030-02-08', 'group_id' => 1, 'participant_id' => 'cal', 'is_draft' => 1 ) );
		$this->put( 'public_talks', array( 'id' => 't-1', 'date' => '2030-03-10', 'title' => 'A talk', 'draft_roles' => 'speaker' ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'w-1', 'kind' => 'week', 'starts_on' => '2030-04-01', 'participant_id' => 'dan', 'is_draft' => 1 ) );
		// Published, and auto-fill has chosen somebody since.
		$this->put( 'public_talks', array( 'id' => 't-2', 'date' => '2030-05-12', 'title' => 'A talk', 'draft_roles' => 'speaker' ) );
		$this->publishMonth( 'publicTalks', '2030-05' );

		Schedule_Drafts::publish_existing_months();

		self::assertSame( array( array( 'kind' => 'publicTalks', 'month' => '2030-05', 'published_at' => '2030-01-02 08:00:00' ) ), $this->db->get_results( 'SELECT kind, month, published_at FROM wp_clm_schedule_publications WHERE published_at IS NOT NULL' ) );
	}

	// ----- Helpers. -----

	private function part( string $id, string $week, string $title, string $type ): void {
		$this->put( 'meeting_parts', array( 'id' => $id, 'meeting_week_id' => $week, 'section' => 'treasures', 'part_number' => 3, 'title' => $title, 'part_type' => $type ) );
	}

	private function midweek( string $id, string $part, string $participant_id, int $draft = 1, string $role = 'student' ): void {
		$this->put( 'assignments', array( 'id' => $id, 'meeting_part_id' => $part, 'participant_id' => $participant_id, 'role' => $role, 'classroom' => 'main', 'is_draft' => $draft ) );
	}

	private function support( string $id, string $week, string $role, string $participant_id, int $draft = 1 ): void {
		$this->put( 'support_assignments', array( 'id' => $id, 'meeting_week_id' => $week, 'role' => $role, 'participant_id' => $participant_id, 'is_draft' => $draft ) );
	}

	/** @return array<string,mixed> */
	private function publish( string $kind, string $month ): array {
		return Schedule_Drafts::publish( array( 'kind' => $kind, 'month' => $month, 'expectedToken' => Schedule_Drafts::detail( $kind, $month )['stateToken'] ) );
	}

	/** @return list<string> The reminders the hourly job sends at that time. */
	private function remindedAt( string $now ): array {
		$GLOBALS['clm_test_now'] = $now;
		Schedule_Drafts::send_due_reminders();
		return $this->told();
	}

	private function assertNothingPublished( int $waiting ): void {
		self::assertSame( (string) $waiting, $this->db->get_var( "SELECT COUNT(*) FROM wp_clm_assignments a INNER JOIN wp_clm_meeting_parts p ON p.id = a.meeting_part_id WHERE is_draft = 1 AND p.meeting_week_id <> '" . self::MARCH . "'" ) );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_schedule_publications WHERE published_at IS NOT NULL' ) );
		self::assertSame( array(), $this->told() );
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	/** @param list<string> $capabilities */
	private function account( int $user_id, string $role, array $capabilities, ?string $participant_id ): void {
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), array_merge( array_fill_keys( Capabilities::all(), false ), array_fill_keys( array( Capabilities::ACCESS_CONSOLE, ...$capabilities ), true ) ) );
		if ( self::SITE_USER !== $user_id ) {
			$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => $user_id, 'group_id' => 1, 'created_at' => '2030-01-01 00:00:00' ) );
		}
		if ( null !== $participant_id ) {
			$this->put( 'user_links', array( 'id' => 'link-' . $user_id, 'wp_user_id' => $user_id, 'participant_id' => $participant_id ) );
		}
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_sessions']        = array( $user_id => array( 'draft-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		Access::refresh_user_group_cache( $user_id );
	}
}
