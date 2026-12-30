<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Service_Schedule;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * Names in the field service schedule that wait to be published: which ones
 * wait, who is told, and what Publish sends. On the plugin's own tables and SQL.
 *
 * Today is Thursday 10 January 2030. The carts are on Saturdays.
 */
final class ScheduleDraftsServiceTest extends TestCase {
	use DraftScheduleSite;

	private const LEAD      = Service_Schedule::WEEKDAY_GROUP_LEAD;
	private const AFTERNOON = Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD;
	private const CART      = Service_Schedule::CART_GROUP;

	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged  = array();
	private mixed $actions = null;

	protected function setUp(): void {
		$this->actions = $GLOBALS['clm_test_actions'] ?? null;
		$this->openSite( Capabilities::MANAGE_SERVICE_SCHEDULE );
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

	public function test_a_name_waits_until_its_month_is_published(): void {
		self::assertTrue( $this->choose( self::LEAD, '2030-02-06', 'ann' )['draft'] );
		self::assertTrue( $this->choose( self::CART, '2030-02-09' )['draft'] );
		self::assertSame( array(), $this->told() );

		$this->publishMonth( 'service', '2030-02' );
		self::assertArrayNotHasKey( 'draft', $this->choose( self::LEAD, '2030-02-13', 'ben' ) );
		self::assertSame( array( 'ben: Weekday group lead on Wed 13 Feb 2030.' ), $this->told() );

		// Another schedule, and the month after, have their own Publish.
		$this->publishMonth( 'midweek', '2030-03' );
		self::assertTrue( $this->choose( self::LEAD, '2030-03-06', 'cal' )['draft'] );
		self::assertSame( array(), $this->told() );

		// The console shows which names wait.
		self::assertSame( array( '2030-02-06' => true, '2030-02-09' => true, '2030-02-13' => false ), array_map( static fn( array $slot ): bool => $slot['draft'] ?? false, array_column( Service_Schedule::month( 2, 2030 )['assignments'], null, 'date' ) ) );
	}

	public function test_the_month_is_that_of_the_weeks_monday_but_the_first_afternoon_has_its_own(): void {
		self::assertSame( '2030-01', Service_Schedule::owner_month( self::LEAD, '2030-02-01' ) );
		self::assertSame( '2030-01', Service_Schedule::owner_month( self::CART, '2030-02-01' ) );
		self::assertSame( '2030-02', Service_Schedule::owner_month( self::AFTERNOON, '2030-02-01' ) );
		self::assertSame( '2030-02', Service_Schedule::owner_month( self::LEAD, '2030-02-04' ) );

		$this->publishMonth( 'service', '2030-02' );
		self::assertTrue( $this->choose( self::LEAD, '2030-02-01', 'ann' )['draft'] );
		self::assertArrayNotHasKey( 'draft', $this->choose( self::AFTERNOON, '2030-02-01', 'ben' ) );
		self::assertSame( array( 'ann' ), array_column( Service_Schedule::draft_picks( '2030-01', '2030-01' ), 'participantId' ) );
		self::assertSame( array(), Service_Schedule::draft_picks( '2030-02', '2030-02' ) );
		// A month that is over is not a draft any more, whether it was published or not.
		$this->choose( self::LEAD, '2029-12-19', 'cal' );
		self::assertSame( '0', $this->flag( '2029-12-19' ) );
	}

	public function test_nobody_is_told_of_a_waiting_name_that_changes_or_goes(): void {
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		self::assertTrue( $this->choose( self::LEAD, '2030-02-06', 'ben' )['draft'] );
		$this->clear( self::LEAD, '2030-02-06' );
		self::assertSame( array(), $this->told() );
		self::assertNull( $this->db->get_var( 'SELECT id FROM wp_clm_service_schedule_assignments' ) );
	}

	public function test_in_a_published_month_a_name_in_place_of_one_that_waits_goes_on_waiting(): void {
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::CART, '2030-02-09' );
		$this->publishMonth( 'service', '2030-02' );
		self::assertTrue( $this->choose( self::LEAD, '2030-02-06', 'ben' )['draft'] );
		// And the same one again.
		self::assertTrue( $this->choose( self::LEAD, '2030-02-06', 'ben' )['draft'] );
		self::assertTrue( $this->choose( self::CART, '2030-02-09' )['draft'] );
		self::assertSame( array(), $this->told() );
		// Once it is empty, the next name is like any other of that month.
		$this->clear( self::LEAD, '2030-02-06' );
		self::assertArrayNotHasKey( 'draft', $this->choose( self::LEAD, '2030-02-07', 'cal' ) );
		self::assertSame( array( 'cal: Weekday group lead on Thu 7 Feb 2030.' ), $this->told() );
	}

	public function test_in_a_month_that_is_not_published_a_name_everybody_sees_stays_until_another_takes_its_place(): void {
		$this->seen( self::LEAD, '2030-02-06', 'ann' );
		$this->seen( self::LEAD, '2030-02-13', 'ann' );
		// Saved again without a change: an older app sends the whole form.
		self::assertArrayNotHasKey( 'draft', $this->choose( self::LEAD, '2030-02-06', 'ann' ) );
		self::assertSame( array(), $this->told() );
		// Everybody saw ann there, and nobody sees ben yet.
		self::assertTrue( $this->choose( self::LEAD, '2030-02-06', 'ben' )['draft'] );
		self::assertSame( array( 'ann: You are no longer assigned to Weekday group lead on Wed 6 Feb 2030.' ), $this->told() );
		$this->clear( self::LEAD, '2030-02-13' );
		self::assertSame( array( 'ann: You are no longer assigned to Weekday group lead on Wed 13 Feb 2030.' ), $this->told() );
	}

	public function test_a_restored_version_brings_no_name_out_that_waits_and_hides_none_that_stays(): void {
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::LEAD, '2030-02-13', 'ben' );
		$this->choose( self::LEAD, '2030-02-20', 'cal' );
		$version = Service_Schedule::month( 2, 2030 )['stateToken'];
		$this->db->query( "UPDATE wp_clm_service_schedule_assignments SET is_draft = 0 WHERE assignment_date <> '2030-02-06'" );
		// Nobody has to load the schedule again because a name was published.
		self::assertSame( $version, Service_Schedule::month( 2, 2030 )['stateToken'] );
		$this->clear( self::LEAD, '2030-02-13' );
		$this->choose( self::LEAD, '2030-02-20', 'dan' );
		self::assertSame( array( 'ben: You are no longer assigned to Weekday group lead on Wed 13 Feb 2030.', 'cal: You are no longer assigned to Weekday group lead on Wed 20 Feb 2030.' ), $this->told() );
		$this->db->query( "UPDATE wp_clm_service_schedule_assignments SET is_draft = 0 WHERE assignment_date = '2030-02-20'" );

		// Back to all three. In a month that is not published whoever comes back waits.
		$this->restoreOldest( 2 );
		self::assertSame( array( '1', '1', '1' ), array( $this->flag( '2030-02-06' ), $this->flag( '2030-02-13' ), $this->flag( '2030-02-20' ) ) );
		self::assertSame( array( 'dan: You are no longer assigned to Weekday group lead on Wed 20 Feb 2030.' ), $this->told() );
	}

	public function test_a_restored_version_of_a_published_month_tells_who_comes_back(): void {
		$this->publishMonth( 'service', '2030-02' );
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::LEAD, '2030-02-13', 'ben' );
		$this->clear( self::LEAD, '2030-02-13' );
		$this->told();
		$this->restoreOldest( 2 );
		self::assertSame( array( '0', '0' ), array( $this->flag( '2030-02-06' ), $this->flag( '2030-02-13' ) ) );
		self::assertSame( array( 'ben: Weekday group lead on Wed 13 Feb 2030.' ), $this->told() );
	}

	public function test_a_restored_version_of_a_published_month_publishes_no_name_that_waited(): void {
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::CART, '2030-02-09' );
		$this->publishMonth( 'service', '2030-02' );
		$this->choose( self::LEAD, '2030-02-13', 'ben' );
		$this->told();
		$this->clear( self::LEAD, '2030-02-06' );
		$this->clear( self::CART, '2030-02-09' );
		self::assertSame( array(), $this->told() );
		$this->restoreOldest( 2 );
		self::assertSame( array( '1', '1', '0' ), array( $this->flag( '2030-02-06' ), $this->flag( '2030-02-09' ), $this->flag( '2030-02-13' ) ) );
		self::assertSame( array(), $this->told() );
	}

	public function test_what_waits_is_listed_with_the_words_of_the_notice(): void {
		$this->choose( self::CART, '2030-02-09' );
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::LEAD, '2030-03-01', 'ben' );
		$this->choose( self::AFTERNOON, '2030-03-01', 'cal' );
		$this->seen( self::LEAD, '2030-02-13', 'dan' );
		self::assertSame(
			array(
				array( '2030-02', '2030-02-06', true, '', 'ann', 'Ann Example', 'Weekday group lead', '' ),
				array( '2030-02', '2030-02-09', true, '', '', 'Group 1', 'Cart group', '' ),
				// 1 March is still in the week, and so in the month, of 25 February.
				array( '2030-02', '2030-03-01', true, '', 'ben', 'Ben Example', 'Weekday group lead', '' ),
			),
			array_map( static fn( array $pick ): array => array_map( static fn( string $key ): mixed => $pick[ $key ], array( 'month', 'date', 'held', 'meeting', 'participantId', 'name', 'label', 'context' ) ), Service_Schedule::draft_picks( '2030-02', '2030-02' ) )
		);
		self::assertSame( array( 'cal' ), array_column( Service_Schedule::draft_picks( '2030-03', '2030-04' ), 'participantId' ) );
		self::assertSame( array( 'ann', '', 'cal', 'ben' ), array_column( Service_Schedule::draft_picks( '2030-01', '2030-12' ), 'participantId' ) );
	}

	public function test_publish_shows_the_month_and_tells_each_person_once(): void {
		$this->choose( self::CART, '2030-02-09' );
		$this->choose( self::LEAD, '2030-02-06', 'ann' );
		$this->choose( self::AFTERNOON, '2030-02-05', 'ann' );
		$this->choose( self::LEAD, '2030-03-06', 'ben' );
		$draft = Schedule_Drafts::detail( 'service', '2030-02' );
		// A cart group is a name too, but there is nobody to tell.
		self::assertSame( array( 3, 1, '2030-02-05' ), array( $draft['waiting'], $draft['people'], $draft['firstDate'] ) );
		$versions = $this->db->get_results( 'SELECT id, row_version FROM wp_clm_service_schedule_assignments ORDER BY id' );

		$after = Schedule_Drafts::publish( array( 'kind' => 'service', 'month' => '2030-02', 'expectedToken' => $draft['stateToken'] ) );
		self::assertSame( array( true, 0, 1 ), array( $after['published'], $after['waiting'], $after['told'] ) );
		self::assertSame( array( 'ann: First-week afternoon lead on Tue 5 Feb 2030.', 'ann: Weekday group lead on Wed 6 Feb 2030.' ), $this->told() );
		self::assertSame( array( '0', '0', '0', '1' ), array( $this->flag( '2030-02-05' ), $this->flag( '2030-02-06' ), $this->flag( '2030-02-09' ), $this->flag( '2030-03-06' ) ) );
		self::assertSame( $versions, $this->db->get_results( 'SELECT id, row_version FROM wp_clm_service_schedule_assignments ORDER BY id' ) );
		self::assertSame( 'nothing_to_publish', $this->refusal( static fn() => Schedule_Drafts::publish( array( 'kind' => 'service', 'month' => '2030-02', 'expectedToken' => $draft['stateToken'] ) ) )->error_code() );
	}

	public function test_a_name_is_not_saved_when_the_published_months_cannot_be_read(): void {
		$this->db->query( 'DROP TABLE wp_clm_schedule_publications' );
		try {
			$this->choose( self::LEAD, '2030-02-06', 'ann' );
			self::fail( 'The name was saved without knowing whether it waits.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The published schedule months could not be read safely.', $error->getMessage() );
		}
		$this->db->last_error = '';
		self::assertNull( $this->db->get_var( 'SELECT id FROM wp_clm_service_schedule_assignments' ) );
		self::assertSame( array(), $this->told() );
	}

	// ----- Helpers. -----

	/** @return array<string,mixed> The slot as the console gets it. */
	private function choose( string $kind, string $date, ?string $participant_id = null ): array {
		return $this->put_slot( $kind, $date, null === $participant_id ? array() : array( 'participantId' => $participant_id ) );
	}

	private function clear( string $kind, string $date ): void {
		$this->put_slot( $kind, $date, array( 'clear' => true ) );
	}

	/**
	 * @param array<string,mixed> $what
	 * @return array<string,mixed>
	 */
	private function put_slot( string $kind, string $date, array $what ): array {
		$month = Service_Schedule::owner_month( $kind, $date );
		$day   = new DateTimeImmutable( $date );
		$slot  = self::AFTERNOON === $kind ? $day->format( 'Y-m' ) : $day->format( 'o-\WW' );
		$answer = Service_Schedule::put(
			$what + array(
				'kind'            => $kind,
				'date'            => $date,
				'groupId'         => 1,
				'expectedVersion' => (int) $this->db->get_var( "SELECT row_version FROM wp_clm_service_schedule_assignments WHERE kind = '{$kind}' AND slot_key = '{$slot}'" ),
				'expectedToken'   => Service_Schedule::month( (int) substr( $month, 5 ), (int) $month )['stateToken'],
			)
		);
		return $answer['assignment'] ?? array();
	}

	/** A name that everybody sees already. */
	private function seen( string $kind, string $date, string $participant_id ): void {
		$this->choose( $kind, $date, $participant_id );
		$this->db->query( "UPDATE wp_clm_service_schedule_assignments SET is_draft = 0 WHERE assignment_date = '{$date}'" );
	}

	private function flag( string $date ): string {
		return (string) $this->db->get_var( "SELECT is_draft FROM wp_clm_service_schedule_assignments WHERE assignment_date = '{$date}'" );
	}

	/** Restore the version with the most names of the month. */
	private function restoreOldest( int $month ): void {
		$state = Service_Schedule::month_revisions( $month, 2030 );
		$best  = array_reduce( $state['revisions'], static fn( ?array $best, array $revision ): array => null === $best || $revision['assignmentCount'] > $best['assignmentCount'] ? $revision : $best );
		Service_Schedule::restore_month_revision( $best['id'], array( 'expectedToken' => $state['stateToken'] ) );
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
