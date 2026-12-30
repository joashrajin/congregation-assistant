<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Support_Roster;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * Names in the support roster that wait to be published: which ones wait, who
 * is told, and what Publish sends. On the plugin's own tables and SQL.
 *
 * Three roles are in use: a hall attendant for both meetings, a sound operator
 * for the midweek meeting and the platform for the weekend.
 */
final class ScheduleDraftsSupportTest extends TestCase {
	use DraftScheduleSite;

	private const HALL     = 'hallAttendant';
	private const SOUND    = 'soundControl1';
	private const PLATFORM = 'platform';

	protected function setUp(): void {
		$this->openSite( Capabilities::MANAGE_SUPPORT_ROSTER );
		$scopes = array( self::HALL => 'both', self::SOUND => 'midweek', self::PLATFORM => 'weekend' );
		$roles  = Congregation_Profile::support_roles();
		foreach ( $roles as $role => $definition ) {
			$roles[ $role ] = array( 'enabled' => isset( $scopes[ $role ] ), 'meetingScope' => $scopes[ $role ] ?? 'both' ) + $definition;
		}
		$GLOBALS['clm_test_congregation_profile'] = array( 'supportRoles' => $roles );
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	public function test_a_name_chosen_by_hand_waits_until_the_month_is_published(): void {
		self::assertTrue( $this->choose( self::FIRST, self::HALL, 'ann' )['assignment']['draft'] );
		self::assertSame( array(), $this->told() );

		$this->publishMonth( 'support', '2030-02' );
		self::assertArrayNotHasKey( 'draft', $this->choose( self::FIRST, self::PLATFORM, 'ben' )['assignment'] );
		self::assertSame( array( 'ben: Platform on Sun 10 Feb 2030.' ), $this->told() );

		// Another schedule, and the month after, have their own Publish.
		$this->publishMonth( 'midweek', '2030-03' );
		self::assertTrue( $this->choose( self::MARCH, self::HALL, 'cal' )['assignment']['draft'] );
		self::assertSame( array(), $this->told() );

		// The console shows which names wait.
		$first = Support_Roster::list( 2, 2030 )[0]['assignments'];
		self::assertTrue( $first[ self::HALL ]['draft'] );
		self::assertArrayNotHasKey( 'draft', $first[ self::PLATFORM ] );
	}

	public function test_a_month_that_is_over_needs_no_publishing(): void {
		$GLOBALS['clm_test_now'] = '2030-03-04 09:00:00';
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->choose( self::MARCH, self::HALL, 'ben' );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann', self::MARCH . '/hallAttendant' => 'ben waits' ), $this->names() );
	}

	public function test_whoever_takes_the_place_of_a_waiting_name_waits_too_and_nobody_is_told(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->publishMonth( 'support', '2030-02' );
		self::assertTrue( $this->choose( self::FIRST, self::HALL, 'ben' )['assignment']['draft'] );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ben waits' ), $this->names() );
		$this->choose( self::FIRST, self::HALL, null );
		self::assertSame( array(), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_published_name_that_is_replaced_is_told_at_once_and_the_new_one_when_he_may_be_seen(): void {
		$this->publishMonth( 'support', '2030-02' );
		$this->choose( self::FIRST, self::SOUND, 'ann' );
		$this->told();
		$this->choose( self::FIRST, self::SOUND, 'ben' );
		self::assertSame( array( 'ann: You are no longer assigned to Sound operator 1 on Thu 7 Feb 2030.', 'ben: Sound operator 1 on Thu 7 Feb 2030.' ), $this->told() );

		$this->db->query( 'DELETE FROM wp_clm_schedule_publications' );
		self::assertTrue( $this->choose( self::FIRST, self::SOUND, 'cal' )['assignment']['draft'] );
		self::assertSame( array( 'ben: You are no longer assigned to Sound operator 1 on Thu 7 Feb 2030.' ), $this->told() );
	}

	public function test_auto_fill_waits_in_a_published_month_and_keeps_the_names_that_are_there(): void {
		$this->publishMonth( 'support', '2030-02' );
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->told();
		$result = $this->fill( array( self::FIRST, self::SECOND ) );
		self::assertSame( 5, $result['assigned'] );
		$names = $this->names();
		self::assertCount( 6, $names );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann' ), array_diff_key( $names, (array) preg_grep( '/ waits$/', $names ) ) );
		self::assertSame( array(), $this->told() );

		// To choose the same person by hand is to agree with auto-fill, not to publish him.
		$sound = str_replace( ' waits', '', $names[ self::SECOND . '/soundControl1' ] );
		self::assertTrue( $this->choose( self::SECOND, self::SOUND, $sound )['assignment']['draft'] );
		self::assertSame( $names, $this->names() );

		// Undo takes the waiting names away again, and nobody hears of either.
		Support_Roster::restore_month_revision( $result['revisionId'], array( 'expectedToken' => $this->token() ) );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann' ), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_whoever_waits_to_conduct_gets_no_support_duty_that_weekend(): void {
		$conductor = fn ( string $id, string $kind, string $starts_on, string $person ) => $this->put( 'watchtower_conductors', array( 'id' => $id, 'kind' => $kind, 'starts_on' => $starts_on, 'participant_id' => $person, 'switched_off' => 0, 'is_draft' => (int) ( 'week' === $kind ) ) );
		$conductor( 'regular', 'regular', '2030-01-01', 'fay' );
		$conductor( 'first', 'week', '2030-02-04', 'ann' );
		$conductor( 'second', 'week', '2030-02-11', 'ann' );
		try {
			$this->choose( self::FIRST, self::PLATFORM, 'ann' );
			self::fail( 'He got two duties on one weekend.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'public_talk_conflict', $error->error_code() );
		}
		// The regular conductor is free that weekend.
		self::assertSame( 'fay', $this->choose( self::FIRST, self::PLATFORM, 'fay' )['assignment']['participantId'] );
		// Auto-fill gives him the midweek duty only, although nobody else is left.
		$this->db->query( "UPDATE wp_clm_participants SET active = 0 WHERE id <> 'ann'" );
		$this->fill( array( self::SECOND ) );
		self::assertSame( array( self::FIRST . '/platform' => 'fay waits', self::SECOND . '/soundControl1' => 'ann waits' ), $this->names() );
	}

	public function test_clearing_what_auto_fill_chose_tells_only_those_who_were_seen(): void {
		$this->fill( array( self::FIRST ) );
		$this->publish( '2030-02' );
		$seen = array_values( $this->names() );
		$this->fill( array( self::SECOND ) );
		$this->told();
		$reset = Support_Roster::reset_auto_fill( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $this->token() ) );
		self::assertSame( 6, $reset['removed'] );
		$told = array_map( static fn ( string $line ): string => strtok( $line, ':' ), $this->told() );
		sort( $seen );
		self::assertSame( $seen, $told );
	}

	public function test_a_version_put_back_keeps_the_mark_of_whoever_still_has_the_duty(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->publishMonth( 'support', '2030-02' );
		$this->choose( self::FIRST, self::PLATFORM, 'ben' );
		$changed = $this->choose( self::FIRST, self::PLATFORM, 'cal' );
		$this->told();
		Support_Roster::restore_month_revision( $changed['revisionId'], array( 'expectedToken' => $changed['stateToken'] ) );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann waits', self::FIRST . '/platform' => 'ben' ), $this->names() );
		self::assertSame( array( 'ben: Platform on Sun 10 Feb 2030.', 'cal: You are no longer assigned to Platform on Sun 10 Feb 2030.' ), $this->told() );

		// In a month that is a draft, a name that comes back waits.
		$cleared = $this->choose( self::FIRST, self::PLATFORM, null );
		$this->told();
		$this->db->query( 'DELETE FROM wp_clm_schedule_publications' );
		Support_Roster::restore_month_revision( $cleared['revisionId'], array( 'expectedToken' => $cleared['stateToken'] ) );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann waits', self::FIRST . '/platform' => 'ben waits' ), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_version_put_back_in_a_published_month_publishes_no_name_that_waited(): void {
		$this->publishMonth( 'support', '2030-02' );
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->fill( array( self::FIRST, self::SECOND ) );
		$filled = $this->names();
		$this->told();

		$reset = Support_Roster::reset_auto_fill( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $this->token() ) );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann' ), $this->names() );
		// Somebody else was chosen meanwhile, and everybody sees him.
		$other = 'ben waits' === $filled[ self::FIRST . '/platform' ] ? 'cal' : 'ben';
		$this->choose( self::FIRST, self::PLATFORM, $other );
		$this->told();
		Support_Roster::restore_month_revision( $reset['revisionId'], array( 'expectedToken' => $this->token() ) );
		self::assertSame( $filled, $this->names() );
		self::assertCount( 5, preg_grep( '/ waits$/', $this->names() ) );
		self::assertSame( array( $other . ': You are no longer assigned to Platform on Sun 10 Feb 2030.' ), $this->told() );
	}

	public function test_what_waits_is_listed_with_what_a_notice_would_say(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->choose( self::FIRST, self::SOUND, 'ben' );
		$this->choose( self::FIRST, self::PLATFORM, 'cal' );
		$this->choose( self::MARCH, self::HALL, 'dan' );
		$picks = array_column( Support_Roster::draft_picks( '2030-01', '2030-02' ), null, 'participantId' );
		$row   = $this->db->get_row( "SELECT id,updated_at FROM wp_clm_support_assignments WHERE participant_id = 'cal'" );
		self::assertSame(
			array( 'key' => $row['id'], 'month' => '2030-02', 'date' => '2030-02-10', 'held' => true, 'meeting' => 'weekend', 'participantId' => 'cal', 'name' => 'Cal Example', 'label' => 'Platform', 'context' => '', 'changedAt' => $row['updated_at'] ),
			$picks['cal']
		);
		self::assertSame( array( 'Hall attendant', '2030-02-07', 'midweek' ), array( $picks['ann']['label'], $picks['ann']['date'], $picks['ann']['meeting'] ) );
		self::assertSame( array( 'Sound operator 1', '2030-02-07', 'midweek' ), array( $picks['ben']['label'], $picks['ben']['date'], $picks['ben']['meeting'] ) );
		self::assertCount( 3, $picks );
		self::assertSame( array( 'dan' ), array_column( Support_Roster::draft_picks( '2030-03', '2030-04' ), 'participantId' ) );
	}

	public function test_publishing_shows_the_names_and_tells_them_as_one_chosen_by_hand(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->choose( self::FIRST, self::PLATFORM, 'ben' );
		$this->choose( self::SECOND, self::SOUND, 'cal' );
		$this->choose( self::MARCH, self::HALL, 'dan' );
		$token = $this->token();
		$rows  = $this->db->get_results( 'SELECT id,created_at,updated_at FROM wp_clm_support_assignments ORDER BY id' );

		$result = $this->publish( '2030-02' );
		self::assertSame( array( 3, 0, array() ), array( $result['told'], $result['waiting'], $result['picks'] ) );
		self::assertSame( array( 'ann: Hall attendant on Thu 7 Feb 2030.', 'ben: Platform on Sun 10 Feb 2030.', 'cal: Sound operator 1 on Thu 14 Feb 2030.' ), $this->told() );
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann', self::FIRST . '/platform' => 'ben', self::SECOND . '/soundControl1' => 'cal', self::MARCH . '/hallAttendant' => 'dan waits' ), $this->names() );

		// What a saved version or an open screen compares with is the same as before.
		self::assertSame( $token, $this->token() );
		self::assertSame( $rows, $this->db->get_results( 'SELECT id,created_at,updated_at FROM wp_clm_support_assignments ORDER BY id' ) );

		$this->choose( self::SECOND, self::HALL, 'eli' );
		self::assertSame( array( 'eli: Hall attendant on Thu 14 Feb 2030.' ), $this->told() );
	}

	public function test_a_meeting_that_is_not_held_is_listed_but_nobody_is_told(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$this->choose( self::FIRST, self::SOUND, 'ben' );
		$this->choose( self::FIRST, self::PLATFORM, 'cal' );
		$this->choose( self::SECOND, self::HALL, 'dan' );
		// The names were there before the events: the calendar refuses one over chosen names.
		$this->event( 'other', '2030-02-07', '2030-02-07', array( 'cancels_midweek' => 1, 'cancels_weekend' => 0 ) );
		$this->event( 'assembly', '2030-02-16', '2030-02-17' );
		$picks = array_column( Support_Roster::draft_picks( '2030-02', '2030-02' ), null, 'participantId' );
		// The hall attendant serves at the meeting that is left.
		self::assertSame( array( true, '2030-02-10', 'weekend' ), array( $picks['ann']['held'], $picks['ann']['date'], $picks['ann']['meeting'] ) );
		self::assertSame( array( false, '2030-02-07', 'midweek' ), array( $picks['ben']['held'], $picks['ben']['date'], $picks['ben']['meeting'] ) );
		self::assertTrue( $picks['cal']['held'] );
		self::assertFalse( $picks['dan']['held'] );

		self::assertSame( 2, $this->publish( '2030-02' )['told'] );
		self::assertSame( array( 'ann: Hall attendant on Sun 10 Feb 2030.', 'cal: Platform on Sun 10 Feb 2030.' ), $this->told() );
		self::assertSame( array(), preg_grep( '/ waits$/', $this->names() ) );
	}

	public function test_what_cannot_be_read_or_published_completely_is_refused(): void {
		$this->choose( self::FIRST, self::HALL, 'ann' );
		$token                  = Schedule_Drafts::detail( 'support', '2030-02' )['stateToken'];
		$this->db->failWritesTo = 'clm_support_assignments';
		try {
			Schedule_Drafts::publish( array( 'kind' => 'support', 'month' => '2030-02', 'expectedToken' => $token ) );
			self::fail( 'A month was published although its names could not be changed.' );
		} catch ( RuntimeException $error ) {
			self::assertNotInstanceOf( Domain_Error::class, $error );
		}
		$this->db->failWritesTo = '';
		self::assertSame( array( self::FIRST . '/hallAttendant' => 'ann waits' ), $this->names() );
		self::assertSame( array(), $this->told() );

		$this->db->query( 'ALTER TABLE wp_clm_support_assignments RENAME COLUMN is_draft TO something_else' );
		$this->expectException( RuntimeException::class );
		Support_Roster::draft_picks( '2030-02', '2030-02' );
	}

	/** @return array<string,mixed> */
	private function choose( string $week, string $role, ?string $person ): array {
		return Support_Roster::set( array( 'meetingWeekId' => $week, 'role' => $role, 'participantId' => $person ) );
	}

	/**
	 * @param list<string> $weeks
	 * @return array<string,mixed>
	 */
	private function fill( array $weeks ): array {
		return Support_Roster::revisioned_auto_assign( array( 'month' => 2, 'year' => 2030, 'weekIds' => $weeks, 'expectedToken' => $this->token() ) );
	}

	private function token(): string {
		return Support_Roster::month_revisions( 2, 2030 )['stateToken'];
	}

	/** @return array<string,mixed> */
	private function publish( string $month ): array {
		return Schedule_Drafts::publish( array( 'kind' => 'support', 'month' => $month, 'expectedToken' => Schedule_Drafts::detail( 'support', $month )['stateToken'] ) );
	}

	/** @return array<string,string> Who has each duty, with " waits" when only the planners see it. */
	private function names(): array {
		return array_column( $this->db->get_results( "SELECT sa.meeting_week_id || '/' || sa.role place, sa.participant_id || CASE sa.is_draft WHEN 1 THEN ' waits' ELSE '' END name FROM wp_clm_support_assignments sa INNER JOIN wp_clm_meeting_weeks w ON w.id = sa.meeting_week_id ORDER BY w.month, length(w.id), w.id, sa.role" ), 'name', 'place' );
	}
}
