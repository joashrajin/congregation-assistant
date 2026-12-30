<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Import_Export;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * Names in the midweek schedule that wait to be published: which ones wait,
 * who is told, and what Publish sends. On the plugin's own tables and SQL.
 *
 * In each week the parts are one-chairman, one-opening, one-reading, one-cbs
 * and one-closing; two-… in the second week and march-… in March.
 */
final class ScheduleDraftsMidweekTest extends TestCase {
	use DraftScheduleSite;

	protected function setUp(): void {
		$this->openSite( Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::MANAGE_SUPPORT_ROSTER );
		foreach ( array( self::FIRST => 'one', self::SECOND => 'two', self::MARCH => 'march' ) as $week => $key ) {
			$this->part( $key . '-chairman', $week, 0, 'Chairman', 'chairman', 'treasures' );
			$this->part( $key . '-opening', $week, 1, 'Opening Comments', 'openingComments', 'treasures' );
			$this->part( $key . '-reading', $week, 4, 'Bible Reading', 'bibleReading', 'treasures' );
			$this->part( $key . '-cbs', $week, 9, 'Congregation Bible Study', 'cbs', 'living' );
			$this->part( $key . '-closing', $week, 10, 'Concluding Comments', 'concludingComments', 'living' );
		}
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	public function test_a_name_chosen_by_hand_waits_until_the_month_is_published(): void {
		$waiting = $this->choose( 'one-reading', 'student', 'ann' );
		self::assertTrue( $waiting['draft'] );
		self::assertSame( array( 'one-reading/student/main' => 'ann waits' ), $this->names() );
		self::assertSame( array(), $this->told() );

		$this->publishMonth( 'midweek', '2030-02' );
		$visible = $this->choose( 'two-reading', 'student', 'ben' );
		self::assertArrayNotHasKey( 'draft', $visible );
		self::assertSame( array( 'ben: Bible Reading on Thu 14 Feb 2030.' ), $this->told() );

		// Another schedule, and the month after, have their own Publish.
		$this->publishMonth( 'support', '2030-03' );
		self::assertTrue( $this->choose( 'march-reading', 'student', 'cal' )['draft'] );
		self::assertSame( array(), $this->told() );

		// The console shows which names wait.
		$drafts = array();
		foreach ( array( self::FIRST, self::SECOND ) as $week ) {
			foreach ( Schedule::week( $week )['parts'] as $part ) {
				foreach ( $part['assignments'] as $assignment ) {
					$drafts[ $assignment['participantId'] ] = $assignment['draft'] ?? null;
				}
			}
		}
		self::assertSame( array( 'ann' => true, 'ben' => null ), $drafts );
	}

	public function test_a_month_that_is_over_needs_no_publishing(): void {
		$GLOBALS['clm_test_now'] = '2030-03-04 09:00:00';
		$this->choose( 'one-reading', 'student', 'ann' );
		$this->choose( 'march-reading', 'student', 'ben' );
		self::assertSame( array( 'march-reading/student/main' => 'ben waits', 'one-reading/student/main' => 'ann' ), $this->names() );
	}

	public function test_whoever_takes_the_place_of_a_waiting_name_waits_too_and_nobody_is_told(): void {
		$row = $this->choose( 'one-reading', 'student', 'ann' );
		$this->publishMonth( 'midweek', '2030-02' );
		self::assertTrue( Schedule::update_assignment( $row['id'], array( 'participantId' => 'ben' ) )['draft'] );
		self::assertTrue( Schedule::set_assignment_slot( array( 'meetingPartId' => 'one-reading', 'role' => 'student', 'participantId' => 'cal' ) )['draft'] );
		self::assertSame( array( 'one-reading/student/main' => 'cal waits' ), $this->names() );
		Schedule::delete_assignment( $row['id'] );
		self::assertSame( array(), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_published_name_that_is_replaced_is_told_at_once_and_the_new_one_when_he_may_be_seen(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$row = $this->choose( 'one-reading', 'student', 'ann' );
		$this->told();
		Schedule::update_assignment( $row['id'], array( 'participantId' => 'ben' ) );
		self::assertSame( array( 'ann: You are no longer assigned to Bible Reading on Thu 7 Feb 2030.', 'ben: Bible Reading on Thu 7 Feb 2030.' ), $this->told() );

		// The same place in a month that is a draft: a week that was moved there, for example.
		$this->db->query( 'DELETE FROM wp_clm_schedule_publications' );
		Schedule::update_assignment( $row['id'], array( 'participantId' => 'cal' ) );
		self::assertSame( array( 'ben: You are no longer assigned to Bible Reading on Thu 7 Feb 2030.' ), $this->told() );
		self::assertSame( array( 'one-reading/student/main' => 'cal waits' ), $this->names() );
	}

	public function test_saving_the_same_name_again_changes_nothing(): void {
		$waits = $this->choose( 'one-reading', 'student', 'ann' );
		$this->publishMonth( 'midweek', '2030-02' );
		Schedule::update_assignment( $waits['id'], array( 'participantId' => 'ann' ) );
		$seen = $this->choose( 'two-reading', 'student', 'ben' );
		$this->told();
		$this->db->query( 'DELETE FROM wp_clm_schedule_publications' );
		Schedule::update_assignment( $seen['id'], array( 'participantId' => 'ben' ) );
		self::assertSame( array( 'one-reading/student/main' => 'ann waits', 'two-reading/student/main' => 'ben' ), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_the_comments_wait_with_the_chairman_and_are_no_names_of_their_own(): void {
		$chairman = $this->choose( 'one-chairman', 'chairman', 'ann' );
		self::assertSame(
			array( 'one-chairman/chairman/main' => 'ann waits', 'one-closing/chairman/main' => 'ann waits', 'one-opening/chairman/main' => 'ann waits' ),
			$this->names()
		);
		self::assertSame( array( 'Chairman' ), array_column( Schedule::draft_picks( '2030-02', '2030-02' ), 'label' ) );

		$this->publishMonth( 'midweek', '2030-02' );
		Schedule::update_assignment( $chairman['id'], array( 'participantId' => 'ben' ) );
		self::assertSame(
			array( 'one-chairman/chairman/main' => 'ben waits', 'one-closing/chairman/main' => 'ben waits', 'one-opening/chairman/main' => 'ben waits' ),
			$this->names()
		);
		Schedule::delete_assignment( $chairman['id'] );
		self::assertSame( array(), $this->names() );

		$this->choose( 'one-chairman', 'chairman', 'cal' );
		self::assertSame(
			array( 'one-chairman/chairman/main' => 'cal', 'one-closing/chairman/main' => 'cal', 'one-opening/chairman/main' => 'cal' ),
			$this->names()
		);
		self::assertSame( array( 'cal: Chairman on Thu 7 Feb 2030.' ), $this->told() );

		// A row that says something else than the chairman's is put right the next time they are compared.
		$this->db->query( "UPDATE wp_clm_assignments SET is_draft = 1 WHERE meeting_part_id = 'one-closing'" );
		Schedule::auto_assign( self::FIRST );
		self::assertSame( 'cal', $this->names()['one-closing/chairman/main'] );
		self::assertSame( array(), $this->told() );
	}

	public function test_auto_fill_waits_in_a_published_month_and_keeps_the_names_that_are_there(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->choose( 'one-chairman', 'chairman', 'ann' );
		$this->choose( 'two-reading', 'student', 'ben' );
		$this->told();
		$before = Schedule::month_revisions( 2, 2030 )['stateToken'];
		$result = Schedule::auto_assign_month( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $before ) );
		self::assertGreaterThan( 0, $result['assigned'] );

		$names = $this->names();
		self::assertCount( 12, $names );
		$seen = array_filter( $names, static fn ( string $name ): bool => ! str_ends_with( $name, ' waits' ) );
		self::assertSame(
			array( 'one-chairman/chairman/main' => 'ann', 'one-closing/chairman/main' => 'ann', 'one-opening/chairman/main' => 'ann', 'two-reading/student/main' => 'ben' ),
			$seen
		);
		self::assertSame( $names['two-chairman/chairman/main'], $names['two-opening/chairman/main'] );
		self::assertSame( array(), $this->told() );

		// Undo takes the waiting names away again, and nobody hears of either.
		Schedule::restore_month_revision( $result['revisionId'], array( 'expectedToken' => $result['stateToken'] ) );
		self::assertSame( $seen, $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_auto_fill_of_one_week_waits(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		Schedule::revisioned_auto_assign( self::FIRST );
		$names = $this->names();
		self::assertCount( 6, $names );
		self::assertSame( $names, preg_grep( '/ waits$/', $names ) );
		self::assertSame( array(), $this->told() );
	}

	public function test_replacing_everything_tells_only_those_who_were_seen(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->choose( 'one-reading', 'student', 'ann' );
		Schedule::revisioned_auto_assign( self::SECOND );
		$this->told();
		$reset = Schedule::reset_month_assignments( array( 'month' => 2, 'year' => 2030, 'expectedToken' => Schedule::month_revisions( 2, 2030 )['stateToken'] ) );
		self::assertSame( 7, $reset['removed'] );
		self::assertSame( array( 'ann: You are no longer assigned to Bible Reading on Thu 7 Feb 2030.' ), $this->told() );

		Schedule::auto_assign_month( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $reset['stateToken'] ) );
		self::assertCount( 12, preg_grep( '/ waits$/', $this->names() ) );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_version_put_back_keeps_the_mark_of_whoever_still_has_the_place(): void {
		$this->choose( 'one-reading', 'student', 'ann' );
		$row = $this->choose( 'two-reading', 'student', 'ben' );
		Schedule::revisioned_update_assignment( $row['id'], array( 'participantId' => 'cal' ) );
		$version = Schedule::week_revisions( self::SECOND )['revisions'][0]['id'];

		// In a draft month the old name waits again.
		Schedule::restore_week_revision( self::SECOND, $version, array( 'expectedToken' => Schedule::week_revisions( self::SECOND )['stateToken'] ) );
		self::assertSame( array( 'one-reading/student/main' => 'ann waits', 'two-reading/student/main' => 'ben waits' ), $this->names() );
		self::assertSame( array(), $this->told() );

		// In a published month Ann goes on waiting; Dan, who comes back, is seen and told.
		$this->publishMonth( 'midweek', '2030-02' );
		$dan   = $this->choose( 'one-cbs', 'reader', 'dan' );
		$first = Schedule::auto_assign_month( array( 'month' => 2, 'year' => 2030, 'expectedToken' => Schedule::month_revisions( 2, 2030 )['stateToken'] ) );
		Schedule::update_assignment( $dan['id'], array( 'participantId' => 'eli' ) + $this->conflictToken( 'one-cbs', 'reader', 'eli' ) );
		$this->told();
		Schedule::restore_month_revision( $first['revisionId'], array( 'expectedToken' => Schedule::month_revisions( 2, 2030 )['stateToken'] ) );
		self::assertSame( array( 'one-cbs/reader/main' => 'dan', 'one-reading/student/main' => 'ann waits', 'two-reading/student/main' => 'ben waits' ), $this->names() );
		self::assertSame(
			array( 'dan: Congregation Bible Study (Reader) on Thu 7 Feb 2030.', 'eli: You are no longer assigned to Congregation Bible Study (Reader) on Thu 7 Feb 2030.' ),
			$this->told()
		);
	}

	public function test_a_version_put_back_in_a_published_month_publishes_no_name_that_waited(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->choose( 'one-reading', 'student', 'ann' );
		$token = static fn (): string => Schedule::month_revisions( 2, 2030 )['stateToken'];
		Schedule::auto_assign_month( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $token() ) );
		$filled = $this->names();
		self::assertCount( 11, preg_grep( '/ waits$/', $filled ) );

		// Cleared to start over, and then put back after all.
		$reset = Schedule::reset_month_assignments( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $token() ) );
		$this->told();
		Schedule::restore_month_revision( $reset['revisionId'], array( 'expectedToken' => $token() ) );
		self::assertSame( $filled, $this->names() );
		self::assertSame( array( 'ann: Bible Reading on Thu 7 Feb 2030.' ), $this->told() );

		// The same for one week.
		$waiting = array_values( preg_grep( '/^two-reading/', array_keys( $filled ) ) )[0];
		$version = $this->db->get_var( "SELECT id FROM wp_clm_assignments WHERE meeting_part_id = 'two-reading'" );
		Schedule::revisioned_delete_assignment( $version );
		self::assertArrayNotHasKey( $waiting, $this->names() );
		$week = Schedule::week_revisions( self::SECOND );
		Schedule::restore_week_revision( self::SECOND, $week['revisions'][0]['id'], array( 'expectedToken' => $week['stateToken'] ) );
		self::assertSame( $filled, $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_version_from_before_the_update_waits_when_it_is_put_back_in_a_draft_month(): void {
		$this->choose( 'one-reading', 'student', 'ann' );
		$token = static fn (): string => Schedule::month_revisions( 2, 2030 )['stateToken'];
		$reset = Schedule::reset_month_assignments( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $token() ) );
		// Such a version has the column's default: it does not say what waited.
		$this->db->query( 'UPDATE wp_clm_schedule_revision_assignments SET is_draft = 0' );
		Schedule::restore_month_revision( $reset['revisionId'], array( 'expectedToken' => $token() ) );
		self::assertSame( array( 'one-reading/student/main' => 'ann waits' ), $this->names() );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_part_or_a_week_that_is_deleted_tells_only_those_who_were_seen(): void {
		$this->two_names( 'one-cbs' );
		$this->put( 'support_assignments', array( 'id' => 's-waits', 'meeting_week_id' => self::FIRST, 'role' => 'platform', 'participant_id' => 'eli', 'group_id' => 1, 'is_draft' => 1 ) );
		$this->put( 'support_assignments', array( 'id' => 's-seen', 'meeting_week_id' => self::FIRST, 'role' => 'hallAttendant', 'participant_id' => 'fay', 'group_id' => 1 ) );
		$this->two_names( 'two-cbs', 'cal', 'dan' );
		$this->told();
		Schedule::delete_part( 'two-cbs' );
		self::assertSame( array( 'dan: You are no longer assigned to Congregation Bible Study (Reader) on Thu 14 Feb 2030.' ), $this->told() );
		Schedule::delete_week( self::FIRST );
		self::assertSame(
			array( 'ben: You are no longer assigned to Congregation Bible Study (Reader) on Thu 7 Feb 2030.', 'fay: You are no longer assigned to Hall attendant on Thu 7 Feb 2030.' ),
			$this->told()
		);
	}

	public function test_a_week_that_moves_keeps_what_waits(): void {
		$this->two_names( 'one-cbs' );
		$this->told();
		Schedule::update_week( self::FIRST, array( 'weekDate' => 'FEBRUARY 18-24' ) );
		self::assertSame( array( 'ben: Congregation Bible Study (Reader) moved from Thu 7 Feb 2030 to Thu 21 Feb 2030.' ), $this->told() );

		// March is a draft: who was seen stays seen, and Ann's name now waits in March.
		Schedule::update_week( self::FIRST, array( 'weekDate' => 'MARCH 11-17', 'month' => 3 ) );
		self::assertSame( array( 'ben: Congregation Bible Study (Reader) moved from Thu 21 Feb 2030 to Thu 14 Mar 2030.' ), $this->told() );
		self::assertSame( array( 'one-cbs/conductor/main' => 'ann waits', 'one-cbs/reader/main' => 'ben' ), $this->names() );
		self::assertSame( array(), Schedule::draft_picks( '2030-02', '2030-02' ) );
		self::assertSame( array( array( '2030-03', '2030-03-14', 'ann' ) ), array_map( static fn ( array $pick ): array => array( $pick['month'], $pick['date'], $pick['participantId'] ), Schedule::draft_picks( '2030-02', '2030-03' ) ) );
	}

	public function test_a_week_does_not_move_to_a_weekend_whose_waiting_conductor_has_its_support_duty(): void {
		$this->put( 'support_assignments', array( 'id' => 'platform', 'meeting_week_id' => self::SECOND, 'role' => 'platform', 'participant_id' => 'ann', 'group_id' => 1 ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'regular', 'kind' => 'regular', 'starts_on' => '2030-01-01', 'participant_id' => 'fay', 'switched_off' => 0 ) );
		$this->put( 'watchtower_conductors', array( 'id' => 'week', 'kind' => 'week', 'starts_on' => '2030-02-18', 'participant_id' => 'ann', 'switched_off' => 0, 'is_draft' => 1 ) );
		$move = array( 'weekDate' => 'FEBRUARY 18-24', 'month' => 2, 'year' => 2030 );
		try {
			Schedule::update_week( self::SECOND, $move );
			self::fail( 'He got two duties on one weekend.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'public_talk_conflict', $error->error_code() );
		}
		$this->db->query( "DELETE FROM wp_clm_watchtower_conductors WHERE id = 'week'" );
		self::assertSame( 'FEBRUARY 18-24', Schedule::update_week( self::SECOND, $move )['weekDate'] );
	}

	public function test_two_months_side_by_side_say_which_names_wait(): void {
		$this->publishMonth( 'midweek', '2030-02' );
		$this->choose( 'one-reading', 'student', 'ann' );
		$this->choose( 'march-reading', 'student', 'ann' );
		$ann = Schedule::compare_months( '2030-02', '2030-03' )['participants'][0];
		self::assertSame( array( 'date', 'weekLabel', 'partTitle', 'role' ), array_keys( $ann['left'][0] ) );
		self::assertSame( array( 'date' => '2030-03-07', 'weekLabel' => 'MARCH 4-10', 'partTitle' => 'Bible Reading', 'role' => 'student', 'draft' => true ), $ann['right'][0] );
	}

	public function test_what_waits_is_listed_with_what_a_notice_would_say(): void {
		self::assertNotFalse( $this->db->insert( 'wp_clm_settings', array( 'setting_key' => 'classroomCount', 'setting_value' => '2', 'is_encrypted' => 0, 'updated_at' => '2030-01-01 00:00:00' ) ), $this->db->last_error );
		$this->part( 'one-follow', self::FIRST, 6, 'Following Up', 'followUp', 'ministry', true );
		$this->choose( 'one-reading', 'student', 'ann' );
		$this->choose( 'one-reading', 'student', 'ben', 'aux_1' );
		$this->choose( 'one-chairman', 'counselor', 'cal', 'aux_1' );
		$this->choose( 'one-follow', 'student', 'dan', 'aux_1' );
		$this->choose( 'one-follow', 'assistant', 'eli', 'aux_1' );
		$this->choose( 'march-reading', 'student', 'fay' );
		$picks = Schedule::draft_picks( '2030-01', '2030-02' );
		self::assertSame(
			array(
				'ann' => 'Bible Reading',
				'ben' => 'Bible Reading — Auxiliary classroom 1',
				'cal' => 'Auxiliary Classroom Counselor (Auxiliary classroom 1)',
				'dan' => 'Following Up — Auxiliary classroom 1',
				'eli' => 'Following Up (Assistant) — Auxiliary classroom 1',
			),
			$this->sorted( array_column( $picks, 'label', 'participantId' ) )
		);
		$ann = array_column( $picks, null, 'participantId' )['ann'];
		$row = $this->db->get_row( "SELECT id,created_at FROM wp_clm_assignments WHERE participant_id = 'ann'" );
		self::assertSame(
			array( 'key' => $row['id'], 'month' => '2030-02', 'date' => '2030-02-07', 'held' => true, 'meeting' => 'midweek', 'participantId' => 'ann', 'name' => 'Ann Example', 'label' => 'Bible Reading', 'context' => '', 'changedAt' => $row['created_at'] ),
			$ann
		);

		// Publishing says the same, and each of them hears of it once.
		$this->publish( '2030-02' );
		self::assertSame(
			array(
				'ann: Bible Reading on Thu 7 Feb 2030.',
				'ben: Bible Reading — Auxiliary classroom 1 on Thu 7 Feb 2030.',
				'cal: Auxiliary Classroom Counselor (Auxiliary classroom 1) on Thu 7 Feb 2030.',
				'dan: Following Up — Auxiliary classroom 1 on Thu 7 Feb 2030.',
				'eli: Following Up (Assistant) — Auxiliary classroom 1 on Thu 7 Feb 2030.',
			),
			$this->told()
		);
	}

	public function test_a_week_belongs_to_the_month_of_its_monday(): void {
		// Monday 29 April; its midweek meeting is on 2 May, which is the month the week is stored with.
		$this->week( 'week-apr-29', 'APRIL 29-MAY 5', 5 );
		$this->part( 'april-reading', 'week-apr-29', 4, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->publishMonth( 'midweek', '2030-05' );
		self::assertTrue( $this->choose( 'april-reading', 'student', 'ann' )['draft'] );
		self::assertSame( array( '2030-04|2030-05-02' ), array_map( static fn ( array $pick ): string => $pick['month'] . '|' . $pick['date'], Schedule::draft_picks( '2030-04', '2030-04' ) ) );
		self::assertSame( array(), Schedule::draft_picks( '2030-05', '2030-05' ) );
	}

	public function test_publishing_shows_the_names_and_tells_them_as_one_chosen_by_hand(): void {
		$this->choose( 'one-chairman', 'chairman', 'ann' );
		$this->choose( 'one-reading', 'student', 'ben' );
		$this->choose( 'two-cbs', 'conductor', 'ben' );
		$this->choose( 'march-reading', 'student', 'cal' );
		$row = $this->choose( 'two-cbs', 'reader', 'dan' );
		Schedule::update_assignment( $row['id'], array( 'participantId' => 'eli' ) );
		$token = Schedule::month_revisions( 2, 2030 )['stateToken'];
		$rows  = $this->db->get_results( 'SELECT id,created_at,updated_at FROM wp_clm_assignments ORDER BY id' );

		$result = $this->publish( '2030-02' );
		self::assertSame( array( 3, 0, array() ), array( $result['told'], $result['waiting'], $result['picks'] ) );
		self::assertSame(
			array( 'ann: Chairman on Thu 7 Feb 2030.', 'ben: Bible Reading on Thu 7 Feb 2030.', 'ben: Congregation Bible Study on Thu 14 Feb 2030.', 'eli: Congregation Bible Study (Reader) on Thu 14 Feb 2030.' ),
			$this->told()
		);
		self::assertSame(
			array( 'march-reading/student/main' => 'cal waits', 'one-chairman/chairman/main' => 'ann', 'one-closing/chairman/main' => 'ann', 'one-opening/chairman/main' => 'ann', 'one-reading/student/main' => 'ben', 'two-cbs/conductor/main' => 'ben', 'two-cbs/reader/main' => 'eli' ),
			$this->names()
		);

		// What a saved version or an open screen compares with is the same as before.
		self::assertSame( $token, Schedule::month_revisions( 2, 2030 )['stateToken'] );
		self::assertSame( $rows, $this->db->get_results( 'SELECT id,created_at,updated_at FROM wp_clm_assignments ORDER BY id' ) );

		// Later names are seen at once; what auto-fill adds waits for the next Publish.
		$this->choose( 'two-reading', 'student', 'fay' );
		self::assertSame( array( 'fay: Bible Reading on Thu 14 Feb 2030.' ), $this->told() );
		Schedule::revisioned_auto_assign( self::SECOND );
		self::assertSame( array(), $this->told() );
		$chairman = $this->names()['two-chairman/chairman/main'];
		self::assertStringEndsWith( ' waits', $chairman );
		$this->publish( '2030-02' );
		self::assertSame( array( str_replace( ' waits', '', $chairman ) . ': Chairman on Thu 14 Feb 2030.' ), $this->told() );
	}

	public function test_a_meeting_that_is_not_held_is_listed_but_nobody_is_told(): void {
		$this->choose( 'one-chairman', 'chairman', 'ann' );
		$this->choose( 'two-cbs', 'conductor', 'ben' );
		$this->choose( 'two-reading', 'student', 'cal' );
		// Both were there before the events: the calendar refuses one over chosen names.
		$this->event( 'assembly', '2030-02-07', '2030-02-09' );
		$this->event( 'circuit-visit', '2030-02-12', '2030-02-17' );
		$held = array_column( Schedule::draft_picks( '2030-02', '2030-02' ), 'held', 'participantId' );
		self::assertSame( array( 'ann' => false, 'ben' => false, 'cal' => true ), $this->sorted( $held ) );
		self::assertSame( '2030-02-12', array_column( Schedule::draft_picks( '2030-02', '2030-02' ), 'date', 'participantId' )['cal'] );

		self::assertSame( 1, $this->publish( '2030-02' )['told'] );
		self::assertSame( array( 'cal: Bible Reading on Tue 12 Feb 2030.' ), $this->told() );
		self::assertSame( array(), preg_grep( '/ waits$/', $this->names() ) );
	}

	public function test_imported_names_wait_like_names_chosen_by_hand(): void {
		$this->choose( 'one-chairman', 'chairman', 'ann' );
		$this->publishMonth( 'midweek', '2030-02' );
		$waits = $this->db->get_row( "SELECT id FROM wp_clm_assignments WHERE meeting_part_id = 'one-chairman'" )['id'];
		$seen  = $this->choose( 'one-reading', 'student', 'ben' )['id'];
		$this->told();
		$source = new SQLite3( ':memory:' );
		$source->exec( 'CREATE TABLE meeting_weeks (id TEXT, week_date TEXT, bible_reading TEXT, month INTEGER, year INTEGER, created_at TEXT)' );
		$source->exec( 'CREATE TABLE meeting_parts (id TEXT, meeting_week_id TEXT, section TEXT, part_number INTEGER, title TEXT, duration INTEGER, part_type TEXT, requires_assistant INTEGER, min_rating INTEGER, song_number INTEGER, delegated INTEGER, start_time_override TEXT, is_placeholder INTEGER)' );
		$source->exec( 'CREATE TABLE assignments (id TEXT, meeting_part_id TEXT, participant_id TEXT, role TEXT, created_at TEXT)' );
		$source->exec( 'CREATE TABLE support_assignments (id TEXT, meeting_week_id TEXT, role TEXT, participant_id TEXT, created_at TEXT)' );
		foreach ( array( array( $waits, 'one-chairman', 'cal', 'chairman' ), array( $seen, 'one-reading', 'ben', 'student' ), array( 'old-1', 'two-reading', 'dan', 'student' ), array( 'old-2', 'march-reading', 'eli', 'student' ) ) as $row ) {
			$source->exec( "INSERT INTO assignments VALUES ('" . implode( "','", $row ) . "','2029-12-01 00:00:00')" );
		}
		$source->exec( "INSERT INTO support_assignments VALUES ('old-3','" . self::SECOND . "','platform','fay','2029-12-01 00:00:00')" );

		$importer = new ReflectionClass( Import_Export::class );
		$state    = $importer->getStaticProperties();
		try {
			$importer->setStaticPropertyValue( 'authorized_groups', array( 1 ) );
			$importer->getMethod( 'import_schedule' )->invoke( null, $source, 'update', false );
		} finally {
			foreach ( $state as $property => $value ) {
				$importer->setStaticPropertyValue( $property, $value );
			}
			$source->close();
		}
		$names = $this->names();
		self::assertSame(
			array( 'march-reading/student/main' => 'eli waits', 'one-chairman/chairman/main' => 'cal waits', 'one-reading/student/main' => 'ben', 'two-reading/student/main' => 'dan' ),
			array_diff_key( $names, array( 'one-opening/chairman/main' => 1, 'one-closing/chairman/main' => 1 ) )
		);
		self::assertSame( array( array( 'participant_id' => 'fay', 'is_draft' => '1' ) ), $this->db->get_results( 'SELECT participant_id,is_draft FROM wp_clm_support_assignments' ) );
		self::assertSame( array(), $this->told() );
	}

	public function test_what_cannot_be_read_or_published_completely_is_refused(): void {
		$this->choose( 'one-chairman', 'chairman', 'ann' );
		$token                  = Schedule_Drafts::detail( 'midweek', '2030-02' )['stateToken'];
		$this->db->failWritesTo = 'clm_assignments';
		try {
			Schedule_Drafts::publish( array( 'kind' => 'midweek', 'month' => '2030-02', 'expectedToken' => $token ) );
			self::fail( 'A month was published although its names could not be changed.' );
		} catch ( RuntimeException $error ) {
			self::assertNotInstanceOf( Domain_Error::class, $error );
		}
		$this->db->failWritesTo = '';
		self::assertSame( array(), $this->told() );
		self::assertSame( array(), $this->db->get_results( 'SELECT * FROM wp_clm_schedule_publications' ) );
		self::assertCount( 3, preg_grep( '/ waits$/', $this->names() ) );

		$this->db->query( 'ALTER TABLE wp_clm_assignments RENAME COLUMN is_draft TO something_else' );
		$this->expectException( RuntimeException::class );
		Schedule::draft_picks( '2030-02', '2030-02' );
	}

	/** One conducts and waits; the other reads and was seen. */
	private function two_names( string $cbs, string $conductor = 'ann', string $reader = 'ben' ): void {
		$this->db->query( "DELETE FROM wp_clm_schedule_publications WHERE kind = 'midweek'" );
		$this->choose( $cbs, 'conductor', $conductor );
		$this->publishMonth( 'midweek', '2030-02' );
		$this->choose( $cbs, 'reader', $reader );
	}

	/** @return array<string,mixed> */
	private function choose( string $part, string $role, string $person, string $classroom = 'main' ): array {
		return Schedule::create_assignment( array( 'meetingPartId' => $part, 'participantId' => $person, 'role' => $role, 'classroom' => $classroom ) + $this->conflictToken( $part, $role, $person, $classroom ) );
	}

	/**
	 * What says that somebody may have a second part in a week, when he has one already.
	 *
	 * @return array<string,mixed>
	 */
	private function conflictToken( string $part, string $role, string $person, string $classroom = 'main' ): array {
		$token = array_column( Schedule::eligible_candidates( $part, $role, true, $classroom ), 'sameWeekConflictToken', 'id' )[ $person ] ?? null;
		return null === $token ? array() : array( 'allowSameWeekConflict' => true, 'sameWeekConflictToken' => $token );
	}

	/** @return array<string,mixed> */
	private function publish( string $month ): array {
		return Schedule_Drafts::publish( array( 'kind' => 'midweek', 'month' => $month, 'expectedToken' => Schedule_Drafts::detail( 'midweek', $month )['stateToken'] ) );
	}

	private function part( string $id, string $week, int $number, string $title, string $type, string $section, bool $assistant = false ): void {
		$this->put( 'meeting_parts', array( 'id' => $id, 'meeting_week_id' => $week, 'section' => $section, 'part_number' => $number, 'title' => $title, 'part_type' => $type, 'requires_assistant' => $assistant ) );
	}

	/** @return array<string,string> Who has each place, with " waits" when only the planners see it. */
	private function names(): array {
		return array_column( $this->db->get_results( "SELECT meeting_part_id || '/' || role || '/' || classroom place, participant_id || CASE is_draft WHEN 1 THEN ' waits' ELSE '' END name FROM wp_clm_assignments ORDER BY 1" ), 'name', 'place' );
	}

	/**
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	private function sorted( array $values ): array {
		ksort( $values );
		return $values;
	}
}
