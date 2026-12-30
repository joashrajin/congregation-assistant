<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Branch_Report_Export;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Branch_Report;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/** Minimal REST response, as MobileBackendTest declares it, for running this file alone. */
	class WP_REST_Response {
		/** @var array<string,string> */
		private array $headers = array();

		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function header( string $name, string $value ): void {
			$this->headers[ $name ] = $value;
		}
	}
}

/** The S-1: what it counts, what it does with late reports, and who marks it as sent. */
final class BranchReportTest extends TestCase {
	private const COORDINATOR = 987101;
	private const SECRETARY   = 987102;
	private const SERVICE     = 987103;
	private const DRIFTED     = 987104;

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_users', 'clm_test_current_user_id', 'clm_test_ssl', 'clm_test_session_token', 'clm_test_uuid_counter' );

	/** @var array<string,mixed> */
	private array $before = array();
	private SqliteWpdb $db;

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->db                          = new SqliteWpdb();
		$GLOBALS['wpdb']                   = $this->db;
		$GLOBALS['clm_test_now']           = '2030-04-05 12:00:00';
		$GLOBALS['clm_test_users']         = array();
		$GLOBALS['clm_test_ssl']           = true;
		$GLOBALS['clm_test_uuid_counter']  = 1;
		$GLOBALS['clm_test_session_token'] = 'branch-report-session';
		$this->put( 'groups', array( 'id' => 3, 'public_id' => 'g3', 'label' => 'Group 3', 'active' => 1, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00' ) );
		foreach ( array(
			array( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'Cora Coordinator' ),
			array( self::SECRETARY, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Sam Secretary' ),
			array( self::SERVICE, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults(), 'Sol Overseer' ),
			array( self::DRIFTED, Capabilities::ROLE_SECRETARY, array_merge( Capabilities::secretary_defaults(), array( Capabilities::MANAGE_TERRITORIES ) ), 'Dee Drifted' ),
		) as [ $id, $role, $defaults, $name ] ) {
			$GLOBALS['clm_test_users'][ $id ]               = new WP_User( $id, array( $role ), array_replace( array_fill_keys( Capabilities::all(), false ), array_fill_keys( $defaults, true ) ) );
			$GLOBALS['clm_test_users'][ $id ]->display_name = $name;
			$this->put( 'overseer_groups', array( 'user_id' => $id, 'group_id' => 3, 'assigned_at' => '2020-01-01 00:00:00', 'created_at' => '2020-01-01 00:00:00' ) );
		}
		$this->signIn( self::SECRETARY );

		$this->person( 'reg', 'Rita', 'Regular', array( 'pioneer_status' => 'regular' ) );
		$this->person( 'spec', 'Spiro', 'Special', array( 'pioneer_status' => 'special' ) );
		$this->person( 'field', 'Fia', 'Field', array( 'pioneer_status' => 'field_missionary' ) );
		$this->person( 'aux', 'Axel', 'Auxiliary' );
		$this->person( 'pub', 'Paula', 'Publisher' );
		$this->person( 'late', 'Lars', 'Late' );
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array_flip( array( self::COORDINATOR, self::SECRETARY, self::SERVICE, self::DRIFTED ) ) ) );
	}

	public function test_the_numbers_follow_the_apps_card(): void {
		$this->march();
		$this->db->insert( Installer::table( 'meeting_attendance' ), array( 'id' => 'a1', 'meeting_kind' => 'weekend', 'week_start' => '2030-03-04', 'meeting_date' => '2030-03-10', 'attendance' => 91, 'created_at' => '2030-03-10 00:00:00', 'updated_at' => '2030-03-10 00:00:00' ) );

		$page = Branch_Report::get();

		self::assertSame( array( 3, 2030, 'open' ), array( $page['month'], $page['year'], $page['state'] ), 'It opens on last month.' );
		$numbers = $page['numbers'];
		self::assertSame( array( 'reports' => 2, 'bibleStudies' => 5, 'hours' => 150.5 ), $numbers['regularPioneers'], 'Regular and special pioneers.' );
		self::assertSame( array( 'reports' => 1, 'bibleStudies' => 1, 'hours' => 30.0 ), $numbers['auxiliaryPioneers'] );
		self::assertSame( array( 'reports' => 2, 'bibleStudies' => 1, 'hours' => 90.0 ), $numbers['publishers'], 'A field missionary is a publisher on the card.' );
		self::assertSame( array( 'reports' => 5, 'bibleStudies' => 7, 'hours' => 270.5 ), $numbers['total'] );
		self::assertSame( 12.5, $numbers['creditHours'], 'Credit hours are never ministry hours.' );
		self::assertSame( 1, $numbers['notShared'] );
		self::assertSame( 1, $numbers['fieldMissionaries'] );
		self::assertSame( 5, $numbers['activePublishers'] );
		self::assertSame( 91, $numbers['weekendAttendance'] );
		self::assertSame( 0, $numbers['missing'] );
		self::assertCount( 5, $page['countedReports'] );
		self::assertTrue( $page['canMarkSent'] );
		self::assertNull( $page['start'] );
	}

	public function test_the_missing_are_the_active_publishers_who_belonged_then(): void {
		$this->person( 'gone', 'Gus', 'Gone', array( 'leave_date' => '2030-02-20' ) );
		$this->person( 'new', 'Nia', 'New', array( 'join_date' => '2030-04-01' ) );
		$this->person( 'off', 'Otto', 'Off', array( 'active' => 0 ) );
		$this->march();
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'pub' ) );

		$page = Branch_Report::get( 3, 2030 );

		self::assertSame( array( array( 'participantId' => 'pub', 'firstName' => 'Paula', 'lastName' => 'Publisher', 'group' => 'Group 3' ) ), $page['missing'] );
		self::assertSame( 1, $page['numbers']['missing'] );
	}

	public function test_a_late_report_is_counted_once_in_the_next_s1(): void {
		$this->report( 'late', 2, 2030 );
		$this->march();
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'pub' ) );
		$sent = $this->send( 3 );
		self::assertSame( 'sent', $sent['state'] );
		self::assertSame( 'Sam Secretary', $sent['sentBy'] );
		self::assertSame( array( 'month' => 3, 'year' => 2030 ), $sent['start'] );
		self::assertSame( 4, $sent['numbers']['total']['reports'], 'February counts as sent and is not added.' );

		// Paula reports for March, and Lars says after all that he shared.
		$this->report( 'pub', 3, 2030, array( 'bible_studies' => 2 ) );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'ministry' => 1 ), array( 'participant_id' => 'late', 'month' => 3 ) );
		$this->report( 'pub', 4, 2030 );

		$march = Branch_Report::get( 3, 2030 );
		self::assertSame( $sent['numbers'], $march['numbers'], 'What was sent stays.' );
		self::assertSame( array( 'late', 'pub' ), array_column( $march['cameLater'], 'participantId' ) );
		self::assertSame( array( 'Late', 'Publisher' ), array_column( $march['cameLater'], 'lastName' ) );
		self::assertSame( array( null, null ), array_column( $march['cameLater'], 'countedIn' ) );

		// April still runs, but already lists them.
		$april = Branch_Report::get( 4, 2030 );
		self::assertSame( 'running', $april['state'] );
		self::assertFalse( $april['canMarkSent'] );
		self::assertSame( array( 'late', 'pub' ), array_column( $april['late'], 'participantId' ) );
		self::assertSame( array( 'Late', 'Publisher' ), array_column( $april['late'], 'lastName' ) );
		self::assertSame( array( 3, 3 ), array_column( $april['late'], 'month' ) );
		self::assertSame( 3, $april['numbers']['total']['reports'] );
		self::assertSame( 2, $april['numbers']['lateReports'] );
		self::assertSame( array(), Branch_Report::get( 5, 2030 )['late'], 'Only the next S-1 takes them.' );

		$GLOBALS['clm_test_now'] = '2030-06-02 12:00:00';
		$april                   = $this->send( 4 );
		self::assertSame( array( 'late', 'pub' ), array_column( $april['late'], 'participantId' ) );
		self::assertSame( array( 'Late', 'Publisher' ), array_column( $april['late'], 'lastName' ) );
		self::assertSame( array( array( 'month' => 4, 'year' => 2030 ), array( 'month' => 4, 'year' => 2030 ) ), array_column( Branch_Report::get( 3, 2030 )['cameLater'], 'countedIn' ) );
		self::assertSame( 0, Branch_Report::get( 5, 2030 )['numbers']['total']['reports'] );

		// Deleted and typed in again under a new id: still counted once.
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'pub', 'month' => 3 ) );
		$this->report( 'pub', 3, 2030, array( 'bible_studies' => 2 ) );
		self::assertSame( array(), Branch_Report::get( 5, 2030 )['late'] );
		self::assertSame( array(), Branch_Report::get( 4, 2030 )['changed'] );
	}

	public function test_the_months_before_the_first_s1_count_as_sent(): void {
		foreach ( array( array( 9, 2029 ), array( 1, 2030 ), array( 2, 2030 ) ) as [ $month, $year ] ) {
			$this->report( 'pub', $month, $year );
		}
		$this->march();
		self::assertSame( 'open', Branch_Report::get( 2, 2030 )['state'], 'The first one may be the month before last.' );
		self::assertSame( 'before', Branch_Report::get( 1, 2030 )['state'] );
		self::assertRefused( 'branch_report_not_open', fn () => $this->send( 1 ) );
		$this->send( 3 );
		$february = Branch_Report::get( 2, 2030 );
		self::assertSame( array( 'before', 1 ), array( $february['state'], $february['numbers']['total']['reports'] ), 'Its own numbers can still be read.' );
		self::assertRefused( 'branch_report_not_open', fn () => $this->send( 2 ) );

		$this->person( 'moved', 'Mona', 'Moved', array( 'join_date' => '2030-03-15' ) );
		$this->report( 'late', 9, 2029, array( 'created_at' => '2099-01-01 00:00:00' ) );
		$this->report( 'late', 8, 2029, array( 'created_at' => '2099-01-01 00:00:00' ) );
		$this->report( 'moved', 1, 2030, array( 'created_at' => '2099-01-01 00:00:00' ) );
		$this->report( 'moved', 2, 2030, array( 'created_at' => '2099-01-01 00:00:00' ) );

		$april = Branch_Report::get( 4, 2030 );
		self::assertSame( array( array( 9, 2029, 'Late' ) ), array_map( static fn ( array $row ): array => array( $row['month'], $row['year'], $row['lastName'] ), $april['late'] ), 'Six months back is late; the reports held then are not.' );
		self::assertSame(
			array(
				array( 'late', 'Late', 1, 8, 8 ),
				array( 'moved', 'Moved', 2, 1, 2 ),
			),
			array_map( static fn ( array $row ): array => array( $row['participantId'], $row['lastName'], $row['reports'], $row['from']['month'], $row['to']['month'] ), $april['leftOut'] ),
			'Older months, and months before somebody joined, are only mentioned.'
		);
	}

	public function test_a_change_after_sending_is_shown_and_not_carried_over(): void {
		$this->march();
		$this->send( 3 );
		$reports = Installer::table( 'field_service_reports' );
		$this->db->update( $reports, array( 'hours' => 72, 'remarks' => 'typed', 'credit_hours' => 3 ), array( 'participant_id' => 'reg' ) );
		$this->db->update( $reports, array( 'pioneer_aux' => 0 ), array( 'participant_id' => 'aux' ) );
		$this->db->update( $reports, array( 'ministry' => 0 ), array( 'participant_id' => 'field' ) );
		$this->db->delete( $reports, array( 'participant_id' => 'pub' ) );
		// Neither a remark nor a new pioneer status changes the report.
		$this->db->update( $reports, array( 'remarks' => 'typed' ), array( 'participant_id' => 'spec' ) );
		$this->db->update( Installer::table( 'participants' ), array( 'pioneer_status' => 'none' ), array( 'id' => 'spec' ) );

		$march   = Branch_Report::get( 3, 2030 );
		$changed = array_column( $march['changed'], null, 'lastName' );
		self::assertSame( array( 'Auxiliary', 'Field', 'Publisher', 'Regular' ), array_keys( $changed ) );
		self::assertSame( array( 'aux', 'field', 'pub', 'reg' ), array_values( array_column( $changed, 'participantId' ) ) );
		self::assertSame( array( 70.5, 72.0 ), array( $changed['Regular']['sent']['hours'], $changed['Regular']['now']['hours'] ) );
		self::assertSame( array( 'auxiliaryPioneers', 'publishers' ), array( $changed['Auxiliary']['sent']['category'], $changed['Auxiliary']['now']['category'] ) );
		self::assertSame( array( null, false ), array( $changed['Field']['now'], $changed['Field']['deleted'] ) );
		self::assertSame( array( null, true ), array( $changed['Publisher']['now'], $changed['Publisher']['deleted'] ) );
		self::assertSame( 270.5, (float) $march['numbers']['total']['hours'] );
		self::assertSame( array(), Branch_Report::get( 4, 2030 )['late'] );
		self::assertSame( 0, Branch_Report::get( 4, 2030 )['numbers']['total']['reports'] );
	}

	public function test_only_what_the_page_showed_is_counted(): void {
		$this->march();
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'pub' ) );
		$shown = Branch_Report::get( 3, 2030 )['countedReports'];

		$this->report( 'pub', 3, 2030 );
		$sent = Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => $shown ) );
		self::assertSame( 4, $sent['numbers']['total']['reports'] );
		self::assertSame( array( 'Publisher' ), array_column( Branch_Report::get( 4, 2030 )['late'], 'lastName' ), 'It came in while the page was open: late, not lost.' );
		self::assertRefused( 'branch_report_sent', fn () => Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => $shown ) ) );

		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'hours' => 1 ), array( 'participant_id' => 'reg' ) );
		self::assertRefused( 'branch_report_changed', fn () => Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => $shown ) ) );
		self::assertSame( array(), $this->rows( 'branch_reports' ) );
		self::assertSame( array(), $this->counted() );
	}

	public function test_only_the_last_s1_can_be_opened_again(): void {
		$this->report( 'pub', 2, 2030 );
		$this->march();
		$this->send( 3 );
		$GLOBALS['clm_test_now'] = '2030-05-02 12:00:00';
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'late' ) );
		$this->report( 'late', 3, 2030, array( 'bible_studies' => 4 ) );
		$this->send( 4 );

		self::assertFalse( Branch_Report::get( 3, 2030 )['canReopen'] );
		self::assertRefused( 'branch_report_not_last', static fn () => Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) ) );
		self::assertRefused( 'branch_report_not_last', static fn () => Branch_Report::reopen( array( 'month' => 5, 'year' => 2030 ) ) );

		$april = Branch_Report::reopen( array( 'month' => 4, 'year' => 2030 ) );
		self::assertSame( 'open', $april['state'] );
		self::assertSame( array( 'Late' ), array_column( $april['late'], 'lastName' ), 'The late report waits again.' );

		$march = Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
		self::assertSame( array( 'open', null ), array( $march['state'], $march['start'] ) );
		self::assertSame( array(), $this->counted(), 'Nothing is counted in an S-1 now.' );

		// A first S-1 that could not be marked anew stays: its late reports would be lost.
		$this->send( 3 );
		$GLOBALS['clm_test_now'] = '2030-06-02 12:00:00';
		self::assertFalse( Branch_Report::get( 3, 2030 )['canReopen'] );
		self::assertRefused( 'branch_report_first_too_old', static fn () => Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) ) );
	}

	public function test_a_late_report_survives_a_first_s1_that_is_marked_anew(): void {
		$this->march();
		$this->report( 'reg', 2, 2030, array( 'hours' => 50 ) );
		$first = $this->send( 3 );
		// Between the two: one for the month before, and one for a month without any report until then.
		$this->report( 'late', 2, 2030, array( 'bible_studies' => 2 ) );
		$this->report( 'late', 12, 2029 );
		$late = array( array( 12, 2029, 'Late' ), array( 2, 2030, 'Late' ) );
		self::assertSame( $late, $this->lateIn( 4 ) );

		foreach ( array( 'once', 'twice' ) as $time ) {
			Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
			$again = $this->send( 3 );
			self::assertSame( $first['numbers']['total'], $again['numbers']['total'], $time );
			self::assertSame( $late, $this->lateIn( 4 ), 'Marked anew ' . $time . ': late in the next S-1.' );
		}
		$GLOBALS['clm_test_now'] = '2030-05-02 12:00:00';
		$this->send( 4 );
		self::assertSame( array(), $this->lateIn( 5 ), 'And only there.' );
	}

	public function test_an_earlier_start_after_opening_again_keeps_the_late_reports(): void {
		$this->march();
		foreach ( array( array( 'reg', 2 ), array( 'pub', 2 ), array( 'reg', 1 ) ) as [ $person, $month ] ) {
			$this->report( $person, $month, 2030 );
		}
		$this->report( 'reg', 8, 2029 );
		$this->send( 3 );
		$this->report( 'late', 2, 2030 );
		$this->report( 'late', 1, 2030 );
		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );

		$february = $this->send( 2 );
		self::assertSame( 3, $february['numbers']['total']['reports'], 'The month before: held then and late ones alike.' );
		self::assertSame( array( array( 1, 2030, 'Late' ) ), $this->lateIn( 3 ), 'August, held before, is not late.' );
		$march = $this->send( 3 );
		self::assertSame( array( 6, 1 ), array( $march['numbers']['total']['reports'], $march['numbers']['lateReports'] ) );
	}

	public function test_a_later_start_after_opening_again_keeps_the_late_reports(): void {
		$this->march();
		$this->report( 'reg', 9, 2029 );
		$this->send( 3 );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'ministry' => 1 ), array( 'participant_id' => 'late' ) );
		$this->report( 'late', 9, 2029 );
		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
		$entries = array_filter( $this->rows( 'branch_report_entries' ), static fn ( array $row ): bool => '3' === (string) $row['report_month'] && '' !== $row['participant_id'] );
		self::assertCount( 5, $entries );
		self::assertSame( array( '' ), array_values( array_unique( array_column( $entries, 'category' ) ) ), 'What they counted is forgotten.' );
		self::assertSame( array( null ), array_values( array_unique( array_column( $entries, 'hours' ) ) ) );

		$GLOBALS['clm_test_now'] = '2030-05-02 12:00:00';
		$this->report( 'pub', 4, 2030 );
		self::assertSame( 1, $this->send( 4 )['numbers']['total']['reports'] );
		self::assertSame( array( array( 9, 2029, 'Late' ), array( 3, 2030, 'Late' ) ), $this->lateIn( 5 ), 'The five that March counted are not late, the two that came in since are.' );
		self::assertSame( array( 'Late' ), array_column( Branch_Report::get( 9, 2029 )['cameLater'], 'lastName' ) );
	}

	public function test_old_months_of_somebody_who_moved_in_are_not_late(): void {
		$this->march();
		$this->send( 3 );
		$GLOBALS['clm_test_now'] = '2030-06-10 12:00:00';
		$added = array( 'created_at' => '2030-06-09 22:30:00' );
		$this->person( 'new', 'Nia', 'New', $added );
		foreach ( array( 2, 3, 4, 5 ) as $month ) {
			$this->report( 'new', $month, 2030, array( 'created_at' => '2099-01-01 00:00:00' ) );
		}
		$this->report( 'late', 2, 2030, array( 'created_at' => '2099-01-01 00:00:00' ) );

		$april = Branch_Report::get( 4, 2030 );
		self::assertSame( array( array( 2, 2030, 'Late' ) ), $this->lateIn( 4 ), 'Somebody who was here all along has no Join date either, and is late.' );
		self::assertSame( array( array( 'New', 2 ) ), array_map( static fn ( array $row ): array => array( $row['lastName'], $row['reports'] ), $april['leftOut'] ) );
		self::assertSame( array(), Branch_Report::get( 3, 2030 )['cameLater'] );
		self::assertSame( 1, $april['numbers']['publishers']['reports'] - $april['numbers']['lateReports'], 'The month\'s own report is typed for this month and counts.' );

		// The Join date wins, either way.
		$this->db->update( Installer::table( 'participants' ), array( 'join_date' => '2030-03-01' ), array( 'id' => 'new' ) );
		self::assertSame( array( array( 2, 2030, 'Late' ), array( 3, 2030, 'New' ) ), $this->lateIn( 4 ) );
		self::assertSame( array( 'New' ), array_column( Branch_Report::get( 3, 2030 )['cameLater'], 'lastName' ) );
	}

	public function test_the_month_before_somebody_was_added_still_counts_as_late(): void {
		$this->march();
		$this->send( 3 );
		$GLOBALS['clm_test_now'] = '2030-04-20 12:00:00';
		$this->person( 'new', 'Nia', 'New', array( 'created_at' => '2030-04-19 08:00:00' ) );
		$this->report( 'new', 3, 2030 );
		$this->report( 'new', 2, 2030 );
		self::assertSame( array( array( 3, 2030, 'New' ) ), $this->lateIn( 4 ) );
	}

	public function test_the_months_between_a_first_try_and_the_real_start_count_as_sent(): void {
		$this->march();
		$this->send( 3 );
		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
		foreach ( range( 4, 12 ) as $month ) {
			$this->report( 'pub', $month, 2030 );
			$this->report( 'reg', $month, 2030, array( 'hours' => 50 ) );
		}
		$GLOBALS['clm_test_now'] = '2031-01-03 12:00:00';
		foreach ( array( 'marked', 'marked anew' ) as $time ) {
			self::assertSame( 2, $this->send( 12 )['numbers']['total']['reports'], $time );
			$GLOBALS['clm_test_now'] = '2031-02-02 12:00:00';
			self::assertSame( array(), Branch_Report::get( 1, 2031 )['late'], $time . ': April to November came in before the start.' );
			Branch_Report::reopen( array( 'month' => 12, 'year' => 2030 ) );
		}
	}

	public function test_somebody_added_around_a_first_s1_that_is_marked_anew_has_no_old_late_reports(): void {
		$this->march();
		$this->send( 3 );
		$sent_at = fn ( string $time ) => $this->db->update( Installer::table( 'branch_reports' ), array( 'sent_at' => $time ), array( 'report_month' => 3 ) );
		$sent_at( '2030-04-02 08:00:00' );
		$add = function ( string $id, string $time ): void {
			$this->person( $id, 'Nia', ucfirst( $id ), array( 'created_at' => $time ) );
			foreach ( array( array( 11, 2029 ), array( 1, 2030 ), array( 2, 2030 ) ) as [ $month, $year ] ) {
				$this->report( $id, $month, $year, array( 'created_at' => $time ) );
			}
		};
		$add( 'before', '2030-04-03 08:00:00' );
		foreach ( array( '2030-04-05 08:00:00', '2030-04-07 08:00:00' ) as $time ) {
			Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
			if ( '2030-04-05 08:00:00' === $time ) {
				$add( 'while', '2030-04-04 08:00:00' );
			}
			$this->send( 3 );
			$sent_at( $time );
			self::assertSame( array(), $this->lateIn( 4 ) );
			self::assertSame( 0, Branch_Report::get( 4, 2030 )['numbers']['total']['reports'] );
			self::assertSame( array(), Branch_Report::get( 2, 2030 )['cameLater'] );
		}
		$this->report( 'before', 12, 2029, array( 'created_at' => '2030-04-08 08:00:00' ) );
		self::assertSame( array( 'Before' ), array_column( Branch_Report::get( 4, 2030 )['leftOut'], 'lastName' ) );
	}

	public function test_a_join_date_after_the_month_takes_a_report_out_of_its_own_s1(): void {
		$this->march();
		$this->person( 'new', 'Nia', 'New' );
		$this->report( 'new', 3, 2030, array( 'bible_studies' => 4, 'credit_hours' => 2 ) );
		$look = static function (): array {
			$page = Branch_Report::get( 3, 2030 );
			return array( $page['numbers']['total']['reports'], $page['numbers']['creditHours'], $page['numbers']['activePublishers'], array_column( $page['leftOut'], 'lastName' ) );
		};
		self::assertSame( array( 6, 14.5, 6, array() ), $look(), 'Without a Join date it counts.' );
		$join = fn ( string $date ) => $this->db->update( Installer::table( 'participants' ), array( 'join_date' => $date ), array( 'id' => 'new' ) );
		$join( '2030-03-31' );
		self::assertSame( array( 6, 14.5, 6, array() ), $look(), 'As one inside the month does.' );
		$join( '2030-04-01' );
		self::assertSame( array( 5, 12.5, 5, array( 'New' ) ), $look(), 'The former congregation reported it: it is named, not counted.' );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'ministry' => 0 ), array( 'participant_id' => 'new' ) );
		self::assertSame( array( 5, 12.5, 5, array() ), $look(), 'A report without a share is no question.' );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'ministry' => 1 ), array( 'participant_id' => 'new' ) );

		$this->send( 3 );
		self::assertSame( array(), Branch_Report::get( 3, 2030 )['leftOut'] );
		self::assertSame( array(), $this->lateIn( 4 ) );
		$join( '2030-03-01' );
		self::assertSame( array( array( 3, 2030, 'New' ) ), $this->lateIn( 4 ), 'A corrected Join date brings it into the next one.' );
		$join( '2030-04-05' );
		self::assertSame( 6, Branch_Report::get( 4, 2030 )['numbers']['activePublishers'], 'From the month of joining on, the former congregation\'s months make somebody active.' );
	}

	public function test_credit_hours_belong_to_the_report_that_is_counted(): void {
		$this->march();
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'spec' ) );
		$shown = $this->shown( 3 );
		$this->report( 'spec', 3, 2030, array( 'hours' => 60, 'credit_hours' => 10 ) );
		$sent = Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => $shown ) );
		self::assertSame( 12.5, (float) $sent['numbers']['creditHours'], 'Not those of the report that is left for the next S-1.' );
		self::assertSame( 10.0, (float) Branch_Report::get( 4, 2030 )['numbers']['creditHours'] );

		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );
		$shown = $this->shown( 3 );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'credit_hours' => 9 ), array( 'participant_id' => 'reg' ) );
		self::assertRefused( 'branch_report_changed', static fn () => Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => $shown ) ) );
	}

	public function test_it_names_reports_that_do_not_fit_the_pioneer_status_of_today(): void {
		$this->march();
		$this->person( 'fresh', 'Fred', 'Fresh', array( 'pioneer_status' => 'regular' ) );
		$this->person( 'stopped', 'Stan', 'Stopped' );
		$this->report( 'fresh', 3, 2030 );
		$this->report( 'stopped', 3, 2030, array( 'hours' => 45 ) );
		$check = static fn ( array $page ): array => array_map( static fn ( array $row ): array => array( $row['participantId'], $row['lastName'], $row['category'], $row['reason'] ), $page['checkStatus'] );

		$page = Branch_Report::get( 3, 2030 );
		self::assertSame(
			array(
				array( 'fresh', 'Fresh', 'regularPioneers', 'noHours' ),
				array( 'spec', 'Special', 'regularPioneers', 'auxiliary' ),
				array( 'stopped', 'Stopped', 'publishers', 'hours' ),
			),
			$check( $page ),
			'Not the field missionary, whose report has hours, and not an auxiliary pioneer.'
		);
		self::assertTrue( $page['canMarkSent'] );
		self::assertSame( 'sent', $this->send( 3 )['state'], 'It never stops the S-1.' );
		self::assertSame( array(), Branch_Report::get( 3, 2030 )['checkStatus'] );
	}

	public function test_only_the_coordinator_and_the_secretary_mark_it_as_sent(): void {
		$this->march();
		$this->signIn( self::COORDINATOR );
		self::assertTrue( Branch_Report::get( 3, 2030 )['canMarkSent'] );

		$this->signIn( self::DRIFTED );
		$page = Branch_Report::get( 3, 2030 );
		self::assertSame( array( false, array() ), array( $page['canMarkSent'], $page['countedReports'] ) );
		self::assertRefused( 'branch_report_forbidden', static fn () => Branch_Report::send( array( 'month' => 3, 'year' => 2030, 'reports' => array() ) ) );
		self::assertRefused( 'branch_report_forbidden', static fn () => Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) ) );

		// The Service Overseer does not manage the roster: not even the page.
		$this->signIn( self::SERVICE );
		try {
			Branch_Report::get( 3, 2030 );
			self::fail( 'The Service Overseer read the S-1 page.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertSame( array(), $this->rows( 'branch_reports' ) );
	}

	public function test_the_audit_log_names_nobody(): void {
		$this->march();
		Branch_Report::get( 3, 2030 );
		$this->send( 3 );
		Branch_Report::reopen( array( 'month' => 3, 'year' => 2030 ) );

		$events = $this->rows( 'audit_log' );
		self::assertSame( array( 'branch_report.view', 'branch_report.sent', 'branch_report.reopened' ), array_column( $events, 'action_name' ) );
		self::assertSame( array( '2030-03', '2030-03', '2030-03' ), array_column( $events, 'object_id' ) );
		$text = (string) wp_json_encode( $events );
		foreach ( array( 'Rita', 'Regular', '"reg"', '150.5' ) as $private ) {
			self::assertStringNotContainsString( $private, $text );
		}
	}

	public function test_a_deleted_person_leaves_the_numbers(): void {
		$this->march();
		$this->send( 3 );
		Branch_Report::delete_for_participant( 'pub' );
		self::assertNotContains( 'pub', array_column( $this->rows( 'branch_report_entries' ), 'participant_id' ) );
		self::assertStringNotContainsString( 'pub"', (string) $this->rows( 'branch_reports' )[0]['numbers'] );
		self::assertSame( 5, Branch_Report::summary( 3, 2030 )['numbers']['total']['reports'] );
		self::assertStringContainsString( 'Branch_Report::delete_for_participant( $id );', (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' ) );
	}

	public function test_the_card_of_the_apps_gets_one_sentence(): void {
		$this->march();
		self::assertNull( Branch_Report::card( 3, 2030 ), 'Nothing to say: the answer stays as it was.' );
		$this->db->update( Installer::table( 'field_service_reports' ), array( 'ministry' => 1, 'bible_studies' => 1 ), array( 'participant_id' => 'late' ) );
		$this->db->delete( Installer::table( 'field_service_reports' ), array( 'participant_id' => 'late' ) );
		$this->send( 3 );
		$this->db->update( Installer::table( 'branch_reports' ), array( 'sent_at' => '2030-04-05 12:00:00' ), array( 'report_month' => 3 ) );
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-branch-report-v1.json' ), true );
		self::assertSame( $fixture['sent'], Branch_Report::card( 3, 2030 ), 'It says what was sent.' );

		$this->report( 'late', 3, 2030, array( 'bible_studies' => 1 ) );
		self::assertSame( $fixture['sent'], Branch_Report::card( 3, 2030 ), 'Also when the month has more reports now.' );
		self::assertSame( $fixture['late']['branchReport'], Branch_Report::card( 4, 2030 ) );
		$GLOBALS['clm_test_now'] = '2030-05-02 12:00:00';
		$this->report( 'pub', 4, 2030 );
		$this->send( 4 );
		$this->db->update( Installer::table( 'branch_reports' ), array( 'sent_at' => '2030-05-02 12:00:00' ), array( 'report_month' => 4 ) );
		self::assertSame( $fixture['sentWithLate'], Branch_Report::card( 4, 2030 ) );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "\$answer['branchReport'] = \$branch_report;", $mobile );
	}

	public function test_the_pdf_has_the_numbers_and_no_name(): void {
		$this->march();
		$this->send( 3 );
		$html = Branch_Report_Export::html( Branch_Report::summary( 3, 2030 ) );
		foreach ( array( 'March 2030', '<td class="num">5</td><td class="num">7</td><td class="num">270.5</td>', 'Marked as sent on', 'Credit hours, not in the hours above: 12.5.' ) as $text ) {
			self::assertStringContainsString( $text, $html );
		}
		foreach ( array( 'Rita', 'Regular,', 'Publisher,', 'Paula' ) as $name ) {
			self::assertStringNotContainsString( $name, $html );
		}
		self::assertStringStartsWith( '%PDF-', Form_Pdf::render( $html ) );
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame( array( 'branch-report', 'pdf', 'clm_manage_group_members', true ), array_values( $types['branch-report-pdf'] ) );
	}

	public function test_the_pdf_button_gets_fields_the_download_accepts(): void {
		$request = new WP_REST_Request();
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( '{"type":"branch-report-pdf","month":3,"year":2030}' );
		$answer = Exports::authorize( $request );
		self::assertInstanceOf( WP_REST_Response::class, $answer );
		$fields = ( new ReflectionProperty( $answer, 'data' ) )->getValue( $answer )['fields'];
		self::assertSame( array( 'action', 'export_type', '_wpnonce', 'month', 'year' ), array_keys( $fields ) );

		$before = $_POST;
		$_POST  = $fields;
		try {
			$posted = ( new ReflectionMethod( Exports::class, 'post_input' ) )->invoke( null );
		} finally {
			$_POST = $before;
		}
		$context = ( new ReflectionMethod( Exports::class, 'authorize_context' ) )->invoke( null, $posted );
		self::assertIsArray( $context, 'The download takes what the button was given.' );
		self::assertSame( array( 3, 2030, null ), array( $context['month'], $context['year'], $context['group_id'] ) );
	}

	/** SQLite stores any length and compares any text with a date; MySQL refuses both. */
	public function test_what_is_stored_and_compared_fits_a_strict_database(): void {
		self::assertSame( 1, preg_match( '/category varchar\((\d+)\)/', (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ), $width ) );
		self::assertGreaterThanOrEqual( strlen( 'auxiliaryPioneers' ), (int) $width[1] );
		self::assertStringNotContainsString( "null === \$last ? ''", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Branch_Report.php' ) );
	}

	/** March: a report of everyone, and Lars did not share. */
	private function march(): void {
		$this->report( 'reg', 3, 2030, array( 'bible_studies' => 3, 'hours' => 70.5, 'credit_hours' => 12.5 ) );
		$this->report( 'spec', 3, 2030, array( 'bible_studies' => 2, 'hours' => 80, 'pioneer_aux' => 1 ) );
		$this->report( 'field', 3, 2030, array( 'hours' => 90 ) );
		$this->report( 'aux', 3, 2030, array( 'bible_studies' => 1, 'hours' => 30, 'pioneer_aux' => 1 ) );
		$this->report( 'pub', 3, 2030, array( 'bible_studies' => 1 ) );
		$this->report( 'late', 3, 2030, array( 'ministry' => 0 ) );
	}

	/** @return array<string,mixed> */
	private function send( int $month ): array {
		return Branch_Report::send( array( 'month' => $month, 'year' => 2030, 'reports' => $this->shown( $month ) ) );
	}

	/** Entries of reports that an S-1 counted. @return list<array<string,string|null>> */
	private function counted(): array {
		return array_values( array_filter( $this->rows( 'branch_report_entries' ), static fn ( array $row ): bool => (int) $row['sent_year'] > 0 ) );
	}

	/** Month, year and last name of the late reports in a month of 2030. @return list<array{int,int,string}> */
	private function lateIn( int $month ): array {
		return array_map( static fn ( array $row ): array => array( $row['month'], $row['year'], $row['lastName'] ), Branch_Report::get( $month, 2030 )['late'] );
	}

	/** The refs the page would post, without another audit event. @return list<string> */
	private function shown( int $month ): array {
		return ( new ReflectionMethod( Branch_Report::class, 'answer' ) )->invoke( null, 2030 * 12 + $month - 1 )['countedReports'];
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		Access::refresh_user_groups( $user_id );
	}

	/** @param array<string,mixed> $values */
	private function person( string $id, string $first, string $last, array $values = array() ): void {
		$this->put( 'participants', $values + array( 'id' => $id, 'group_id' => 3, 'first_name' => $first, 'last_name' => $last, 'gender' => 'M', 'active' => 1, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00' ) );
	}

	/** @param array<string,mixed> $values */
	private function report( string $person, int $month, int $year, array $values = array() ): void {
		static $number = 0;
		$this->put( 'field_service_reports', $values + array( 'id' => 'r' . ( ++$number ), 'participant_id' => $person, 'group_id' => 3, 'month' => $month, 'year' => $year, 'ministry' => 1, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00' ) );
	}

	/** @param array<string,mixed> $values */
	private function put( string $table, array $values ): void {
		self::assertSame( 1, $this->db->insert( Installer::table( $table ), $values ), $this->db->last_error );
	}

	/** @return list<array<string,string|null>> */
	private function rows( string $table ): array {
		return $this->db->get_results( 'SELECT * FROM ' . Installer::table( $table ) );
	}

	private static function assertRefused( string $code, callable $request ): void {
		try {
			$request();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code() );
			return;
		}
		self::fail( 'Not refused: ' . $code );
	}
}
