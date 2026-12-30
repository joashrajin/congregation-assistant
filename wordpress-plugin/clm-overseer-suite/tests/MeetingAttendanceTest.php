<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Attendance_Record_Export;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Analysis_Report;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Meeting_Attendance;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Support_Digests;
use PHPUnit\Framework\TestCase;

/** wpdb double for attendance, congregation events, and access reads. */
final class MeetingAttendanceWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<int> */
	public array $userGroups = array( 3 );
	/** @var list<int> */
	public array $activeGroups = array( 3 );
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var array<string,array<string,mixed>> Keyed by kind|week_start. */
	public array $rows = array();
	/** @var array<string,array<string,mixed>> Keyed by participant id. */
	public array $participants = array();
	/** @var array<int,array<string,mixed>> Keyed by group id. */
	public array $groups = array();
	/** @var array<int,string> Keyed by WP user id. */
	public array $userLinks = array();
	public bool $deviceRevoked = false;
	/** @var list<array{op:string,data:array<string,mixed>}> Changes to stored attendance, a new row's as 'insert'. */
	public array $writes = array();
	/** @var (callable(): void)|null Runs once, just before a save locks its first row. */
	public $beforeLock = null;
	/** @var array<string,true> Rows made by the current save and not filled yet. */
	private array $fresh = array();
	/** @var array{array<string,array<string,mixed>>,list<array{op:string,data:array<string,mixed>}>} Rows and writes when the transaction began. */
	private array $saved = array( array(), array() );
	/** @var list<array<string,mixed>> Audit log rows as written. */
	public array $audits = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'attendance_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int|string> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array( 'query' => $token, 'args' => array() );
		if ( str_contains( $prepared['query'], 'online_attendance > 0' ) ) {
			list( , $from, $to ) = $prepared['args'];
			$dates               = array();
			foreach ( $this->rows as $row ) {
				if ( (int) ( $row['online_attendance'] ?? 0 ) > 0 && $row['meeting_date'] >= $from && $row['meeting_date'] <= $to ) {
					$dates[] = $row['meeting_date'];
				}
			}
			sort( $dates );
			return $dates;
		}
		$haystack = $prepared['query'] . ' ' . implode( ' ', array_map( 'strval', $prepared['args'] ) );
		return str_contains( $haystack, 'overseer_groups' ) ? $this->userGroups : $this->activeGroups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$table = (string) ( $this->prepared[ $token ]['args'][0] ?? '' );
		if ( str_contains( $table, 'congregation_events' ) ) {
			return $this->events;
		}
		if ( str_contains( $table, 'meeting_attendance' ) && str_contains( $this->prepared[ $token ]['query'], 'GROUP BY meeting_kind' ) ) {
			$weeks = array();
			foreach ( $this->rows as $row ) {
				if ( null !== $row['attendance'] ) {
					$weeks[ $row['meeting_kind'] ][] = $row['week_start'];
				}
			}
			return array_map(
				static fn( string $kind, array $saved ): array => array(
					'meeting_kind' => $kind,
					'first_week'   => min( $saved ),
					'last_week'    => max( $saved ),
				),
				array_keys( $weeks ),
				$weeks
			);
		}
		if ( str_contains( $table, 'meeting_attendance' ) ) {
			return array_values( $this->rows );
		}
		return array();
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_test';
		}
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		$table = (string) ( $args[0] ?? '' );
		if ( str_contains( $table, 'user_links' ) ) {
			return $this->userLinks[ (int) ( $args[1] ?? 0 ) ] ?? null;
		}
		if ( str_contains( $table, 'participants' ) ) {
			$id    = (string) ( $args[2] ?? '' );
			$today = (string) ( $args[3] ?? '' );
			$row   = $this->participants[ $id ] ?? null;
			if ( null === $row || 1 !== (int) ( $row['active'] ?? 0 ) ) {
				return null;
			}
			$leave = $row['leave_date'] ?? null;
			if ( null !== $leave && $leave < $today ) {
				return null;
			}
			$group = $this->groups[ (int) ( $row['group_id'] ?? 0 ) ] ?? array(
				'active'               => 1,
				'deleted_at'           => null,
				'merged_into_group_id' => null,
			);
			if ( 1 !== (int) ( $group['active'] ?? 0 ) || null !== ( $group['deleted_at'] ?? null ) || null !== ( $group['merged_into_group_id'] ?? null ) ) {
				return null;
			}
			return str_contains( $query, 'is_approved_hall_attendant' )
				? (int) ( $row['is_approved_hall_attendant'] ?? 0 ) + (int) ( $row['is_approved_sound_control'] ?? 0 )
				: (int) ( $row['is_elder'] ?? 0 );
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		if ( str_contains( $prepared['query'], 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array( 'revoked_at' => $this->deviceRevoked ? '2030-01-01 11:00:00' : null );
		}
		if ( str_contains( $prepared['query'], 'FOR UPDATE' ) && str_contains( (string) $prepared['args'][0], 'meeting_attendance' ) ) {
			return $this->rows[ $prepared['args'][1] . '|' . $prepared['args'][2] ] ?? null;
		}
		if ( str_contains( $prepared['query'], 'AS counts' ) ) {
			$id    = $prepared['args'][0];
			$count = 0;
			$dates = array();
			foreach ( $this->rows as $row ) {
				$entered = ( $id === ( $row['in_person_participant_id'] ?? null ) ? 1 : 0 ) + ( $id === ( $row['online_participant_id'] ?? null ) ? 1 : 0 );
				$count  += $entered;
				if ( $entered > 0 ) {
					$dates[] = $row['meeting_date'];
				}
			}
			return array(
				'counts'     => (string) $count,
				'first_date' => array() === $dates ? null : min( $dates ),
				'last_date'  => array() === $dates ? null : max( $dates ),
			);
		}
		return null;
	}

	/** Runs the row-making INSERT of a save, and keeps the rows of a rolled back transaction. */
	public function query( string $query ): int {
		if ( 'START TRANSACTION' === $query ) {
			$this->saved = array( $this->rows, $this->writes );
		} elseif ( 'ROLLBACK' === $query ) {
			list( $this->rows, $this->writes ) = $this->saved;
			$this->fresh                       = array();
		}
		$prepared = $this->prepared[ $query ] ?? null;
		if ( null === $prepared || ! str_contains( $prepared['query'], 'ON DUPLICATE KEY UPDATE id = id' ) ) {
			return 1;
		}
		if ( null !== $this->beforeLock ) {
			$other            = $this->beforeLock;
			$this->beforeLock = null;
			$other();
			// What somebody else saved is not undone when this save is rolled back.
			$this->saved = array( $this->rows, $this->writes );
		}
		list( , $id, $kind, $week, $date ) = $prepared['args'];
		$key                               = "$kind|$week";
		if ( isset( $this->rows[ $key ] ) ) {
			return 0;
		}
		$this->fresh[ $key ] = true;
		$this->rows[ $key ]  = array(
			// The test build's UUIDs are all the same.
			'id'                       => $id . '-' . $key,
			'meeting_kind'             => $kind,
			'week_start'               => $week,
			'meeting_date'             => $date,
			'attendance'               => null,
			'in_person_attendance'     => null,
			'online_attendance'        => null,
			'in_person_participant_id' => null,
			'online_participant_id'    => null,
			'skipped'                  => 0,
			'skip_reason'              => null,
			'recorded_by'              => null,
		);
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit_log' ) ) {
			$this->audits[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( ! str_contains( $table, 'meeting_attendance' ) ) {
			return 1;
		}
		$changed = 0;
		foreach ( $this->rows as $key => $row ) {
			if ( ( $row[ array_key_first( $where ) ] ?? null ) !== $where[ array_key_first( $where ) ] ) {
				continue;
			}
			$this->rows[ $key ] = $data + $row;
			$this->writes[]     = array( 'op' => isset( $this->fresh[ $key ] ) ? 'insert' : 'update', 'data' => $this->rows[ $key ] );
			unset( $this->fresh[ $key ] );
			++$changed;
		}
		return $changed;
	}

	/**
	 * @param array<string,mixed> $where
	 * @param list<string>        $format
	 */
	public function delete( string $table, array $where, array $format = array() ): int {
		unset( $table, $format );
		foreach ( $this->rows as $key => $row ) {
			if ( $row['id'] !== $where['id'] ) {
				continue;
			}
			unset( $this->rows[ $key ] );
			// A row made and removed by one save never existed for anyone else.
			if ( ! isset( $this->fresh[ $key ] ) ) {
				$this->writes[] = array( 'op' => 'delete', 'data' => $where );
			}
			unset( $this->fresh[ $key ] );
			return 1;
		}
		return 0;
	}
}

final class MeetingAttendanceTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private string $originalNow;
	private MeetingAttendanceWpdb $db;
	private static int $nextUserId = 984600;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalSsl  = $GLOBALS['clm_test_ssl'] ?? null;
		$this->originalNow  = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_ssl'] = true;
		$this->db           = new MeetingAttendanceWpdb();
		$GLOBALS['wpdb']    = $this->db;
		$this->signIn();
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token']   = '';
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_timezone']        = 'UTC';
		self::signDevice( null );
	}

	public function test_month_lists_meetings_with_automatic_skips_and_moved_circuit_visit_midweek(): void {
		$this->db->events = array(
			self::event( 'event-convention', 'convention', 'Regional convention', '2030-10-14', '2030-10-20' ),
			self::event( 'event-co', 'circuit-visit', 'Circuit overseer visit', '2030-10-21', '2030-10-27' ),
		);
		$this->db->rows   = array(
			'weekend|2030-09-30' => self::row( 'row-1', 'weekend', '2030-09-30', '2030-10-06', 120, 0, null ),
			'midweek|2030-10-07' => self::row( 'row-2', 'midweek', '2030-10-07', '2030-10-10', null, 1, 'Hall maintenance' ),
		);

		$month    = Meeting_Attendance::month( 10, 2030 );
		$meetings = $month['meetings'];
		$by_date  = array();
		foreach ( $meetings as $meeting ) {
			$by_date[ $meeting['kind'] . ' ' . $meeting['date'] ] = $meeting;
		}

		self::assertSame(
			array(
				'midweek 2030-10-03', 'weekend 2030-10-06', 'midweek 2030-10-10', 'weekend 2030-10-13',
				'midweek 2030-10-17', 'weekend 2030-10-20', 'midweek 2030-10-22', 'weekend 2030-10-27', 'midweek 2030-10-31',
			),
			array_map( static fn( array $m ): string => $m['kind'] . ' ' . $m['date'], $meetings )
		);
		self::assertSame( 120, $by_date['weekend 2030-10-06']['attendance'] );
		self::assertTrue( $by_date['midweek 2030-10-10']['manualSkip'] );
		self::assertSame( 'Hall maintenance', $by_date['midweek 2030-10-10']['skipReason'] );
		self::assertTrue( $by_date['midweek 2030-10-17']['automaticSkip'] );
		self::assertTrue( $by_date['midweek 2030-10-17']['skipped'] );
		self::assertSame( 'Regional convention', $by_date['weekend 2030-10-20']['automaticReason'] );
		self::assertTrue( $by_date['midweek 2030-10-22']['circuitVisit'] );
		self::assertSame( '2030-10-21', $by_date['midweek 2030-10-22']['weekStart'] );
		self::assertFalse( $by_date['midweek 2030-10-03']['skipped'] );
	}

	public function test_summary_follows_the_s88_averages(): void {
		$this->db->rows = array(
			'midweek|2030-09-30' => self::row( 'r1', 'midweek', '2030-09-30', '2030-10-03', 100, 0, null ),
			'midweek|2030-10-07' => self::row( 'r2', 'midweek', '2030-10-07', '2030-10-10', 101, 0, null ),
			'midweek|2030-10-14' => self::row( 'r3', 'midweek', '2030-10-14', '2030-10-17', 0, 1, 'Skipped' ),
			'weekend|2030-09-30' => self::row( 'r4', 'weekend', '2030-09-30', '2030-10-06', 130, 0, null ),
			'midweek|2030-11-04' => self::row( 'r5', 'midweek', '2030-11-04', '2030-11-07', 90, 0, null ),
		);
		// A manually skipped row never stores a count; keep the double honest.
		$this->db->rows['midweek|2030-10-14']['attendance'] = null;

		$summary = Meeting_Attendance::summary( 2031 );

		self::assertSame( 2031, $summary['serviceYear'] );
		self::assertCount( 12, $summary['months'] );
		$october = $summary['months'][1];
		self::assertSame( 10, $october['month'] );
		$nothing = self::figures( 0, 0, null );
		self::assertSame( self::figures( 2, 201, 101 ) + array( 'inPerson' => $nothing, 'online' => $nothing ), $october['midweek'] );
		self::assertSame( self::figures( 1, 130, 130 ) + array( 'inPerson' => $nothing, 'online' => $nothing ), $october['weekend'] );
		self::assertNull( $summary['months'][0]['midweek']['average'] );
		self::assertSame( 96, $summary['averageAttendanceMonth']['midweek'] );
		self::assertSame( 130, $summary['averageAttendanceMonth']['weekend'] );
	}

	public function test_in_person_and_online_are_averaged_over_the_meetings_that_have_them(): void {
		$this->db->rows = self::splitRows();

		$months = Meeting_Attendance::summary( 2031 )['months'];

		// October's midweek meetings: 98 before the split, 80 + 11, 90 in person alone, 85 + 0.
		self::assertSame(
			self::figures( 4, 364, 91 ) + array(
				'inPerson' => self::figures( 3, 255, 85 ),
				// An online count of nought is a count; the meeting without one is not counted as nought.
				'online'   => self::figures( 2, 11, 6 ),
			),
			$months[1]['midweek']
		);
		// Only the online count of October's one weekend meeting was entered.
		self::assertSame( self::figures( 1, 14, 14 ) + array( 'inPerson' => self::figures( 0, 0, null ), 'online' => self::figures( 1, 14, 14 ) ), $months[1]['weekend'] );
		self::assertSame( array( 'meetings', 'total', 'average', 'inPerson', 'online' ), array_keys( $months[5]['weekend'] ) );
		self::assertNull( $months[5]['weekend']['online']['average'] );
	}

	public function test_the_two_counts_change_no_figure_on_the_s88_its_pdf_or_the_s10(): void {
		$split  = self::splitRows();
		$totals = array_map(
			static fn( array $row ): array => array_merge( $row, array( 'in_person_attendance' => null, 'online_attendance' => null ) ),
			$split
		);
		$read   = function ( array $rows ): array {
			$this->db->rows = $rows;
			$summary        = Meeting_Attendance::summary( 2031 );
			$yearly         = new ReflectionMethod( Analysis_Report::class, 'yearly_average' );
			return array(
				'summary' => $summary,
				'pdf'     => Attendance_Record_Export::html( Meeting_Attendance::summary( 2030 ), $summary ),
				's10'     => array( $yearly->invoke( null, $summary, 'midweek' ), $yearly->invoke( null, $summary, 'weekend' ) ),
			);
		};
		$with    = $read( $split );
		$without = $read( $totals );

		self::assertSame( $without['pdf'], $with['pdf'] );
		self::assertStringContainsString( '<td class="n">4</td><td class="n">364</td><td class="n">91</td>', $with['pdf'] );
		self::assertSame( array( 92, 14 ), $with['s10'] );
		self::assertSame( $without['s10'], $with['s10'] );
		self::assertSame( self::beforeTheSplit( $without['summary'] ), self::beforeTheSplit( $with['summary'] ) );
		// What summary() answered before plugin 0.1.311, in the same order: the new keys only add.
		self::assertSame(
			array(
				'serviceYear'            => 2031,
				'month'                  => array( 'month' => 10, 'year' => 2030, 'midweek' => self::figures( 4, 364, 91 ), 'weekend' => self::figures( 1, 14, 14 ) ),
				'averageAttendanceMonth' => array( 'midweek' => 92, 'weekend' => 14 ),
			),
			array(
				'serviceYear'            => $with['summary']['serviceYear'],
				'month'                  => self::beforeTheSplit( $with['summary'] )['months'][1],
				'averageAttendanceMonth' => $with['summary']['averageAttendanceMonth'],
			)
		);
	}

	public function test_save_validates_and_writes_inserts_updates_and_clears(): void {
		$GLOBALS['clm_test_session_token'] = 'attendance-session';
		$this->db->rows                    = array(
			'weekend|2030-09-30' => self::row( 'row-1', 'weekend', '2030-09-30', '2030-10-06', 120, 0, null ),
			'midweek|2030-10-07' => self::row( 'row-2', 'midweek', '2030-10-07', '2030-10-10', 98, 0, null ),
		);
		$entry = static fn( string $kind, string $week, ?int $count, bool $skipped = false, string $reason = '' ): array => array(
			'kind'       => $kind,
			'weekStart'  => $week,
			'attendance' => $count,
			'skipped'    => $skipped,
			'skipReason' => $reason,
		);
		foreach (
			array(
				'meeting_outside_month'   => array( $entry( 'midweek', '2030-11-04', 10 ) ),
				'duplicate_meeting'       => array( $entry( 'midweek', '2030-09-30', 10 ), $entry( 'midweek', '2030-09-30', 11 ) ),
				'skipped_with_attendance' => array( $entry( 'midweek', '2030-09-30', 10, true ) ),
			) as $code => $meetings
		) {
			try {
				Meeting_Attendance::save( array( 'month' => 10, 'year' => 2030, 'meetings' => $meetings ) );
				self::fail( "Accepted {$code}." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $code, $error->error_code() );
			}
		}
		self::assertSame( array(), $this->db->writes );

		Meeting_Attendance::save(
			array(
				'month'    => 10,
				'year'     => 2030,
				'meetings' => array(
					$entry( 'midweek', '2030-09-30', 104 ),
					$entry( 'weekend', '2030-09-30', 125 ),
					$entry( 'midweek', '2030-10-07', null ),
					$entry( 'weekend', '2030-10-07', null, true, 'Zoom only' ),
				),
			)
		);

		$ops = array();
		foreach ( $this->db->writes as $write ) {
			$ops[ $write['op'] ][] = $write['data'];
		}
		self::assertSame( array( 2, 1, 1 ), array( count( $ops['insert'] ), count( $ops['update'] ), count( $ops['delete'] ) ) );
		self::assertSame( array( 'id' => 'row-2' ), $ops['delete'][0] );
		self::assertArrayNotHasKey( 'midweek|2030-10-07', $this->db->rows );
		self::assertSame( array( '2030-10-03', 104 ), array( $this->db->rows['midweek|2030-09-30']['meeting_date'], $this->db->rows['midweek|2030-09-30']['attendance'] ) );
		self::assertSame( array( 'row-1', 125 ), array( $this->db->rows['weekend|2030-09-30']['id'], $this->db->rows['weekend|2030-09-30']['attendance'] ) );
		$skipped = $this->db->rows['weekend|2030-10-07'];
		self::assertSame( array( 1, 'Zoom only', null ), array( $skipped['skipped'], $skipped['skip_reason'], $skipped['attendance'] ) );
	}

	public function test_a_signed_phone_may_save_without_a_browser_session(): void {
		$GLOBALS['clm_test_session_token'] = '';
		$this->db->rows                    = array();
		$payload                           = array(
			'month'    => 10,
			'year'     => 2030,
			'meetings' => array(
				array(
					'kind'       => 'midweek',
					'weekStart'  => '2030-09-30',
					'attendance' => 104,
					'skipped'    => false,
					'skipReason' => '',
				),
			),
		);

		try {
			Meeting_Attendance::save( $payload );
			self::fail( 'A save without a browser session was accepted for the web route.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertStringContainsString( 'browser login', $error->getMessage() );
		}
		self::assertSame( array(), $this->db->writes );

		Meeting_Attendance::save( $payload, true );
		self::assertSame( array( 'insert' ), array_column( $this->db->writes, 'op' ) );
		self::assertSame( 104, $this->db->writes[0]['data']['attendance'] );
	}

	public function test_attendance_requires_congregation_wide_record_access(): void {
		$this->db->activeGroups = array( 3, 4 );
		$this->signIn();

		try {
			Meeting_Attendance::month( 10, 2030 );
			self::fail( 'Attendance opened without access to every active group.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
	}

	public function test_s88_pdf_redraws_both_meetings_for_two_service_years(): void {
		$this->db->rows = array(
			'midweek|2030-09-30' => self::row( 'r1', 'midweek', '2030-09-30', '2030-10-03', 100, 0, null ),
			'weekend|2030-09-30' => self::row( 'r2', 'weekend', '2030-09-30', '2030-10-06', 130, 0, null ),
		);

		$html = Attendance_Record_Export::html( Meeting_Attendance::summary( 2030 ), Meeting_Attendance::summary( 2031 ) );

		self::assertStringContainsString( 'CONGREGATION MEETING ATTENDANCE RECORD', $html );
		self::assertSame( 1, substr_count( $html, '<h2>Midweek Meeting</h2>' ) );
		self::assertSame( 1, substr_count( $html, '<h2>Weekend Meeting</h2>' ) );
		self::assertSame( 4, substr_count( $html, 'Average Attendance Each Month' ) );
		self::assertSame( 4, substr_count( $html, 'Average Attendance Each Week' ) );
		self::assertStringContainsString( 'Service Year<br><span>2030</span>', $html );
		self::assertStringContainsString( 'Service Year<br><span>2031</span>', $html );
		self::assertStringContainsString( 'S-88-E', $html );
		self::assertSame( 1, preg_match( '/split">October<\/td><td class="n">1<\/td><td class="n">100<\/td><td class="n">100<\/td>/', $html ) );
		self::assertStringStartsWith( '%PDF-', Form_Pdf::render( $html ) );
	}

	public function test_export_and_client_contracts(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame( 'attendance-record', $types['attendance-record-pdf']['dataset'] );
		self::assertSame( 'clm_manage_group_members', $types['attendance-record-pdf']['capability'] );

		$GLOBALS['clm_test_ssl'] = true;
		$context                 = new ReflectionMethod( Exports::class, 'authorize_context' );
		$error                   = $context->invoke( null, array( 'type' => 'attendance-record-pdf', 'serviceYear' => 2031, 'participantId' => 'person-1' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export', $error->get_error_code() );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/attendance', 'PUT', 'clm_manage_group_members'", $routes );
		self::assertStringContainsString( "self::route( '/attendance/service-year', 'GET', 'clm_manage_group_members'", $routes );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "tab('attendance', 'Meeting attendance (S-88)')", $source );
		self::assertStringContainsString( "if (recordsView === 'attendance' && config.canManageCongregationRecords === true) return renderAttendance();", $source );
		self::assertStringContainsString( 'if (config.canManageCongregationRecords !== true) return document.createDocumentFragment();', $source );
		self::assertStringContainsString( "PDF downloads, meeting attendance (S-88), and the analysis report (S-10) need access to every active group.", $source );
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin.php' );
		self::assertStringContainsString( "'canManageCongregationRecords'  => \$can_manage_congregation_records,", $admin );
		self::assertStringContainsString( 'Domain\\Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );', $admin );
		self::assertStringContainsString( "type: 'attendance-record-pdf'", $source );
		self::assertStringContainsString( 'cannot be both skipped and counted.', $source );
	}

	public function test_recent_meetings_cover_twelve_months_to_the_congregations_today_with_only_graph_fields(): void {
		// Friday 31 May 2030, late evening in Los Angeles: already 1 June in UTC.
		$GLOBALS['clm_test_timezone'] = 'America/Los_Angeles';
		$GLOBALS['clm_test_now']      = '2030-05-31 23:30:00';
		$this->db->events             = array(
			self::event( 'event-convention', 'convention', 'Regional convention', '2029-10-15', '2029-10-21' ),
			self::event( 'event-co', 'circuit-visit', 'Circuit overseer visit', '2030-03-18', '2030-03-24' ),
		);
		$this->db->rows               = array(
			'weekend|2029-05-28' => self::row( 'r1', 'weekend', '2029-05-28', '2029-06-03', 120, 0, null ),
			'midweek|2030-01-07' => self::row( 'r2', 'midweek', '2030-01-07', '2030-01-10', null, 1, 'Hall maintenance' ),
			'midweek|2030-03-18' => self::row( 'r3', 'midweek', '2030-03-18', '2030-03-19', 110, 0, null ),
			'midweek|2030-05-27' => self::split( self::row( 'r4', 'midweek', '2030-05-27', '2030-05-30', 104, 0, null ), 104, 0 ),
			'weekend|2030-05-13' => self::split( self::row( 'r5', 'weekend', '2030-05-13', '2030-05-19', 99, 0, null ), 99, null ),
		);

		$recent = Meeting_Attendance::recent();

		self::assertSame( array( 'today', 'from', 'to', 'meetings' ), array_keys( $recent ) );
		self::assertSame( '2030-05-31', $recent['today'] );
		self::assertSame( '2029-06-01', $recent['from'] );
		self::assertSame( '2030-05-31', $recent['to'] );
		// 53 Monday weeks; the Thursday before the window and the Sunday after today are left out.
		self::assertCount( 104, $recent['meetings'] );
		foreach ( $recent['meetings'] as $meeting ) {
			self::assertSame( array( 'kind', 'weekStart', 'date', 'attendance', 'inPersonAttendance', 'onlineAttendance', 'skipped', 'circuitVisit' ), array_keys( $meeting ) );
			self::assertGreaterThanOrEqual( '2029-06-01', $meeting['date'] );
			self::assertLessThanOrEqual( '2030-05-31', $meeting['date'], 'A meeting after the congregation’s today was listed.' );
		}
		$order  = array_map( static fn( array $m ): string => $m['date'] . ' ' . $m['kind'], $recent['meetings'] );
		$sorted = $order;
		sort( $sorted );
		self::assertSame( $sorted, $order );
		self::assertSame(
			array(
				'kind'               => 'weekend',
				'weekStart'          => '2029-05-28',
				'date'               => '2029-06-03',
				'attendance'         => 120,
				// A total from before the split: nobody guesses what it was made of.
				'inPersonAttendance' => null,
				'onlineAttendance'   => null,
				'skipped'            => false,
				'circuitVisit'       => false,
			),
			$recent['meetings'][0]
		);
		$last = $recent['meetings'][ count( $recent['meetings'] ) - 1 ];
		self::assertSame( array( 'midweek', '2030-05-30', 104, 104, 0 ), array( $last['kind'], $last['date'], $last['attendance'], $last['inPersonAttendance'], $last['onlineAttendance'] ) );

		$by_date = array_column( $recent['meetings'], null, 'date' );
		// A convention week is skipped automatically; a hand skip shows as skipped without its reason.
		self::assertTrue( $by_date['2029-10-18']['skipped'] );
		self::assertNull( $by_date['2029-10-18']['attendance'] );
		self::assertTrue( $by_date['2030-01-10']['skipped'] );
		self::assertStringNotContainsString( 'Hall maintenance', (string) wp_json_encode( $recent ) );
		self::assertStringNotContainsString( 'Regional convention', (string) wp_json_encode( $recent ) );
		// The circuit-visit week's midweek meeting moved to Tuesday.
		self::assertSame( array( '2030-03-18', 110, true ), array( $by_date['2030-03-19']['weekStart'], $by_date['2030-03-19']['attendance'], $by_date['2030-03-19']['circuitVisit'] ) );
		self::assertArrayNotHasKey( '2030-03-21', $by_date );
		self::assertSame( array( 99, 99, null ), array( $by_date['2030-05-19']['attendance'], $by_date['2030-05-19']['inPersonAttendance'], $by_date['2030-05-19']['onlineAttendance'] ) );
		self::assertStringNotContainsString( 'p-one', (string) wp_json_encode( $recent ), 'Who entered a count was answered.' );
		self::assertStringNotContainsString( 'p-one', (string) wp_json_encode( Meeting_Attendance::service_year( 2030 ) ), 'Who entered a count was answered.' );
		// Not recorded yet: no count, not skipped.
		self::assertSame( array( null, false ), array( $by_date['2030-05-26']['attendance'], $by_date['2030-05-26']['skipped'] ) );
	}

	public function test_the_recent_window_clamps_month_ends_and_leap_days_like_the_phones(): void {
		$GLOBALS['clm_test_now'] = '2028-02-29 10:00:00';
		$recent                  = Meeting_Attendance::recent();
		self::assertSame( array( '2027-03-01', '2028-02-29' ), array( $recent['from'], $recent['to'] ) );

		$start = new ReflectionMethod( Meeting_Attendance::class, 'recent_window_start' );
		foreach (
			array(
				array( '2026-11-15', 12, '2025-11-16' ),
				array( '2028-02-29', 12, '2027-03-01' ),
				array( '2027-02-28', 12, '2026-03-01' ),
				array( '2026-01-31', 12, '2025-02-01' ),
				// The 3- and 6-month cuts the apps make from the same answer.
				array( '2026-05-31', 3, '2026-03-01' ),
				array( '2026-08-31', 6, '2026-03-01' ),
				array( '2028-08-31', 6, '2028-03-01' ),
				array( '2026-12-31', 6, '2026-07-01' ),
				array( '2026-11-15', 3, '2026-08-16' ),
				array( '2026-03-31', 1, '2026-03-01' ),
			) as list( $end, $months, $expected )
		) {
			self::assertSame( $expected, $start->invoke( null, $end, $months ), "$end minus $months months" );
		}
	}

	/** What an administrator's Overview asks for: from the 1st of last month to yesterday. */
	public function test_meetings_to_enter_leave_out_today_older_months_and_meetings_that_were_not_held(): void {
		// Thursday 31 October 2030, before the meeting.
		$GLOBALS['clm_test_now'] = '2030-10-31 09:00:00';
		$this->db->events        = array(
			self::event( 'event-convention', 'convention', 'Regional convention', '2030-10-14', '2030-10-20' ),
			self::event( 'event-co', 'circuit-visit', 'Circuit overseer visit', '2030-10-21', '2030-10-27' ),
		);
		for ( $week = new DateTimeImmutable( '2030-08-26' ); $week < new DateTimeImmutable( '2030-10-14' ); $week = $week->modify( '+7 days' ) ) {
			$start                                = $week->format( 'Y-m-d' );
			$this->db->rows[ 'midweek|' . $start ] = self::row( 'm-' . $start, 'midweek', $start, $week->modify( '+3 days' )->format( 'Y-m-d' ), 100, 0, null );
			$this->db->rows[ 'weekend|' . $start ] = self::row( 'w-' . $start, 'weekend', $start, $week->modify( '+6 days' )->format( 'Y-m-d' ), 120, 0, null );
		}
		// Nobody counted on Thursday 29 August, which is too long ago to ask for.
		unset( $this->db->rows['midweek|2030-08-26'] );
		$this->db->rows['midweek|2030-10-07'] = self::row( 'm-2030-10-07', 'midweek', '2030-10-07', '2030-10-10', null, 1, 'Hall maintenance' );

		self::assertSame(
			array(
				'toEnter'         => 2,
				'latestDate'      => '2030-10-27',
				'latestWeekStart' => '2030-10-21',
			),
			Meeting_Attendance::to_enter()
		);

		// The midweek meeting of the visit was on the Tuesday.
		$this->db->rows['weekend|2030-10-21'] = self::row( 'w-2030-10-21', 'weekend', '2030-10-21', '2030-10-27', 130, 0, null );
		self::assertSame(
			array(
				'toEnter'         => 1,
				'latestDate'      => '2030-10-22',
				'latestWeekStart' => '2030-10-21',
			),
			Meeting_Attendance::to_enter()
		);

		// The next day the meeting of the 31st is over, and September is no longer asked for.
		unset( $this->db->rows['weekend|2030-09-16'] );
		$GLOBALS['clm_test_now'] = '2030-11-01 09:00:00';
		self::assertSame(
			array(
				'toEnter'         => 2,
				'latestDate'      => '2030-10-31',
				'latestWeekStart' => '2030-10-28',
			),
			Meeting_Attendance::to_enter()
		);
	}

	/** Save a headcount for every meeting of some kinds, in every week from one Monday to another. */
	private function counted( string $from, string $to, array $kinds = Meeting_Attendance::KINDS ): void {
		for ( $week = new DateTimeImmutable( $from ); $week <= new DateTimeImmutable( $to ); $week = $week->modify( '+7 days' ) ) {
			$start = $week->format( 'Y-m-d' );
			foreach ( $kinds as $kind ) {
				$this->db->rows[ $kind . '|' . $start ] = self::row( $kind . '-' . $start, $kind, $start, $week->modify( 'midweek' === $kind ? '+3 days' : '+6 days' )->format( 'Y-m-d' ), 100, 0, null );
			}
		}
	}

	/** @return array{toEnter:int,latestDate:string|null,latestWeekStart:string|null} */
	private static function to_enter_on( string $today ): array {
		$GLOBALS['clm_test_now'] = $today . ' 09:00:00';
		return Meeting_Attendance::to_enter();
	}

	/** Entered from paper a month at a time, the whole month is missing on the 1st, when it is due. */
	public function test_a_month_without_any_headcount_is_still_asked_for_in_the_next_one(): void {
		// Thursdays and Sundays. All of 2029 is entered, and nothing of January 2030.
		$this->counted( '2029-01-01', '2029-12-24' );
		$this->db->rows['midweek|2029-12-31'] = self::row( 'm-skipped', 'midweek', '2029-12-31', '2030-01-03', null, 1, 'Hall maintenance' );

		self::assertSame( array( 'toEnter' => 7, 'latestDate' => '2030-01-27', 'latestWeekStart' => '2030-01-21' ), self::to_enter_on( '2030-01-31' ) );
		$january = array( 'toEnter' => 8, 'latestDate' => '2030-01-31', 'latestWeekStart' => '2030-01-28' );
		self::assertSame( $january, self::to_enter_on( '2030-02-01' ) );
		// February's own meetings join them, and on 1 March January is no longer asked for.
		self::assertSame( 8 + 7, self::to_enter_on( '2030-02-28' )['toEnter'] );
		self::assertSame( 8, self::to_enter_on( '2030-03-01' )['toEnter'] );
	}

	public function test_meetings_from_before_the_first_headcount_are_not_asked_for(): void {
		// The first count ever is for Sunday 6 January 2030; the midweek meeting has none yet.
		$this->counted( '2029-12-31', '2029-12-31', array( 'weekend' ) );
		$nothing = array( 'toEnter' => 0, 'latestDate' => null, 'latestWeekStart' => null );
		self::assertSame( $nothing, self::to_enter_on( '2030-01-08' ) );
		self::assertSame( array( 'toEnter' => 1, 'latestDate' => '2030-01-13', 'latestWeekStart' => '2030-01-07' ), self::to_enter_on( '2030-01-14' ) );
	}

	public function test_a_kind_of_meeting_that_is_not_counted_here_is_not_asked_for(): void {
		$this->counted( '2029-09-03', '2030-01-14', array( 'weekend' ) );
		self::assertSame( array( 'toEnter' => 1, 'latestDate' => '2030-01-27', 'latestWeekStart' => '2030-01-21' ), self::to_enter_on( '2030-01-31' ) );
		// One saved midweek count, and that meeting is kept from its week on.
		$this->counted( '2030-01-14', '2030-01-14', array( 'midweek' ) );
		self::assertSame( array( 'toEnter' => 2, 'latestDate' => '2030-01-27', 'latestWeekStart' => '2030-01-21' ), self::to_enter_on( '2030-01-31' ) );
	}

	public function test_nothing_is_asked_for_without_a_saved_count_or_without_record_access(): void {
		$GLOBALS['clm_test_now'] = '2030-10-31 09:00:00';
		$nothing                 = array(
			'toEnter'         => 0,
			'latestDate'      => null,
			'latestWeekStart' => null,
		);
		// A meeting that was not held does not mean it is kept, and neither does a count of over 6 months ago.
		$this->db->rows = array(
			'midweek|2030-10-07' => self::row( 'r2', 'midweek', '2030-10-07', '2030-10-10', null, 1, 'Hall maintenance' ),
		);
		self::assertSame( $nothing, Meeting_Attendance::to_enter() );
		$this->counted( '2030-04-22', '2030-04-22' );
		self::assertSame( $nothing, Meeting_Attendance::to_enter() );
		// Ten days earlier it was not that old yet: 8 Sundays and 6 Thursdays since 1 September, without the one not held.
		self::assertSame( 14, self::to_enter_on( '2030-10-21' )['toEnter'] );

		$this->db->activeGroups = array( 3, 4 );
		$this->signIn();
		self::assertSame( 'congregation_scope_required', self::refusal( static fn(): array => Meeting_Attendance::to_enter() )->error_code() );
	}

	public function test_the_overview_asks_for_the_meetings_the_graphs_leave_a_gap_for(): void {
		$GLOBALS['clm_test_now'] = '2030-10-25 09:00:00';
		$this->db->rows          = self::splitRows();

		$gaps = array();
		foreach ( Meeting_Attendance::recent()['meetings'] as $meeting ) {
			$one_of_two = ( null === $meeting['inPersonAttendance'] ) !== ( null === $meeting['onlineAttendance'] );
			if ( $meeting['weekStart'] >= '2030-09-30' && ( null === $meeting['attendance'] || $one_of_two ) ) {
				$gaps[] = $meeting['date'];
			}
		}
		// Online alone on the 6th, in person alone on the 17th, and no count at all on two Sundays. The
		// 3rd has only a total, as before the two counts, and the 24th has nobody online: both are complete.
		self::assertSame( array( '2030-10-06', '2030-10-13', '2030-10-17', '2030-10-20' ), $gaps );
		self::assertSame( array( 'toEnter' => 4, 'latestDate' => '2030-10-20', 'latestWeekStart' => '2030-10-14' ), Meeting_Attendance::to_enter() );
	}

	public function test_attendance_graphs_need_congregation_wide_record_access_and_a_signed_phone(): void {
		foreach (
			array(
				'recent'       => static fn(): array => Mobile::attendance_recent(),
				'service year' => static fn(): array => Mobile::attendance_service_year( '2031' ),
			) as $label => $read
		) {
			self::assertSame( 401, self::refusal( $read )->status(), "$label without a phone" );
		}

		$this->db->activeGroups = array( 3, 4 );
		$this->signIn();
		self::signDevice( array( 'id' => 'device-admin', 'mode' => 'admin', 'scopes' => 'schedule:read attendance:read attendance:write' ) );
		foreach (
			array(
				'recent'               => static fn(): array => Meeting_Attendance::recent(),
				'phone recent'         => static fn(): array => Mobile::attendance_recent(),
				'phone service year'   => static fn(): array => Mobile::attendance_service_year( null ),
				'phone service year 2' => static fn(): array => Mobile::attendance_service_year( '2031' ),
			) as $label => $read
		) {
			$error = self::refusal( $read );
			self::assertSame( 403, $error->status(), $label );
			self::assertSame( 'congregation_scope_required', $error->error_code(), $label );
		}
	}

	public function test_the_phone_reads_a_service_year_like_wordpress_plus_the_current_one(): void {
		// 2 September 2030 falls in service year 2031 (September 2030 to August 2031).
		$GLOBALS['clm_test_now'] = '2030-09-02 08:00:00';
		$this->db->rows          = array(
			'midweek|2029-10-01' => self::row( 'r1', 'midweek', '2029-10-01', '2029-10-04', 100, 0, null ),
			'midweek|2030-09-30' => self::row( 'r2', 'midweek', '2030-09-30', '2030-10-03', 104, 0, null ),
		);
		self::signDevice( array( 'id' => 'device-admin', 'mode' => 'admin', 'scopes' => 'schedule:read attendance:read attendance:write' ) );

		foreach ( array( null, '' ) as $omitted ) {
			$current = Mobile::attendance_service_year( $omitted );
			self::assertSame( array( 'serviceYear', 'months', 'averageAttendanceMonth', 'currentServiceYear' ), array_keys( $current ) );
			self::assertSame( Meeting_Attendance::service_year( 2031 ) + array( 'currentServiceYear' => 2031 ), $current );
			self::assertSame( array( 9, 2030 ), array( $current['months'][0]['month'], $current['months'][0]['year'] ) );
			self::assertSame( array( 8, 2031 ), array( $current['months'][11]['month'], $current['months'][11]['year'] ) );
			self::assertSame( 104, $current['months'][1]['midweek']['average'] );
		}
		foreach ( array( '2030', 2030 ) as $chosen ) {
			$earlier = Mobile::attendance_service_year( $chosen );
			self::assertSame( Meeting_Attendance::service_year( 2030 ) + array( 'currentServiceYear' => 2031 ), $earlier );
			self::assertSame( 100, $earlier['averageAttendanceMonth']['midweek'] );
		}
		foreach ( array( '1999', '2201', 'abc', '2030.5', ' 2030', array( 2030 ), true ) as $invalid ) {
			$error = self::refusal( static fn(): array => Mobile::attendance_service_year( $invalid ) );
			self::assertSame( 400, $error->status(), var_export( $invalid, true ) );
			self::assertSame( 'invalid_request', $error->error_code(), var_export( $invalid, true ) );
		}
	}

	public function test_the_phones_month_answers_say_this_plugin_has_the_graphs(): void {
		self::signDevice( array( 'id' => 'device-admin', 'mode' => 'admin', 'scopes' => 'schedule:read attendance:read attendance:write' ) );
		$read = Mobile::attendance( '10', '2030' );
		self::assertSame( array( 'month', 'year', 'meetings', 'graphs', 'split' ), array_keys( $read ) );
		self::assertTrue( $read['graphs'] );
		self::assertSame( Meeting_Attendance::month( 10, 2030 ) + array( 'graphs' => true, 'split' => true ), $read );
		// WordPress's own page keeps its shape.
		self::assertSame( array( 'month', 'year', 'meetings' ), array_keys( Meeting_Attendance::month( 10, 2030 ) ) );

		$saved = Mobile::save_attendance(
			array(
				'month'    => 10,
				'year'     => 2030,
				'meetings' => array(
					array(
						'kind'       => 'midweek',
						'weekStart'  => '2030-09-30',
						'attendance' => 104,
						'skipped'    => false,
						'skipReason' => '',
					),
				),
			)
		);
		self::assertSame( array( 'month', 'year', 'meetings', 'graphs', 'split' ), array_keys( $saved ) );
		self::assertTrue( $saved['graphs'] );
		self::assertSame( array( 'insert' ), array_column( $this->db->writes, 'op' ) );
	}

	public function test_attendance_graph_answers_match_the_shared_contract_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-attendance-graphs-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		self::assertIsArray( $fixture );
		self::assertSame( array( 'description', 'monthFlag', 'serviceYear', 'recent' ), array_keys( $fixture ) );
		$GLOBALS['clm_test_now'] = $fixture['recent']['today'] . ' 12:00:00';
		self::signDevice( array( 'id' => 'device-admin', 'mode' => 'admin', 'scopes' => 'schedule:read attendance:read attendance:write' ) );

		// GET /attendance: the month answer with its graphs flag.
		$month = Mobile::attendance( (string) $fixture['monthFlag']['month'], (string) $fixture['monthFlag']['year'] );
		self::assertSame( array_keys( $fixture['monthFlag'] ), array_keys( $month ) );
		self::assertSame( $fixture['monthFlag']['graphs'], $month['graphs'] );
		self::assertSame( $fixture['monthFlag']['split'], $month['split'] );

		// GET /attendance/service-year: the fixture is a real server answer, not just its shape.
		// September: four Thursdays at 103 and four Sundays at 130; October: four Sundays at 135
		// and no midweek count; November so far: two of each, at 99 and 125.
		$rows    = array();
		$counted = static function ( string $kind, array $weeks, int $count ) use ( &$rows ): void {
			foreach ( $weeks as $week ) {
				// Thursday and Sunday meetings in Monday-start weeks.
				$date                  = ( new DateTimeImmutable( $week ) )->modify( 'midweek' === $kind ? '+3 days' : '+6 days' )->format( 'Y-m-d' );
				$rows[ "$kind|$week" ] = self::row( "$kind-$week", $kind, $week, $date, $count, 0, null );
			}
		};
		$counted( 'midweek', array( '2026-08-31', '2026-09-07', '2026-09-14', '2026-09-21' ), 103 );
		$counted( 'weekend', array( '2026-08-31', '2026-09-07', '2026-09-14', '2026-09-21' ), 130 );
		$counted( 'weekend', array( '2026-09-28', '2026-10-05', '2026-10-12', '2026-10-19' ), 135 );
		$counted( 'midweek', array( '2026-11-02', '2026-11-09' ), 99 );
		$counted( 'weekend', array( '2026-10-26', '2026-11-02' ), 125 );
		// The split began in October: until then only totals. One online count is still missing, and one is nought.
		foreach (
			array(
				'weekend|2026-10-12' => array( 120, 15 ),
				'weekend|2026-10-19' => array( 135, null ),
				'midweek|2026-11-02' => array( 90, 9 ),
				'midweek|2026-11-09' => array( 99, 0 ),
				'weekend|2026-10-26' => array( 110, 15 ),
				'weekend|2026-11-02' => array( 113, 12 ),
			) as $key => list( $in_person, $online )
		) {
			$rows[ $key ] = self::split( $rows[ $key ], $in_person, $online );
		}
		$this->db->rows = $rows;
		$service_year   = Mobile::attendance_service_year( (string) $fixture['serviceYear']['serviceYear'] );
		self::assertSame( array_keys( $fixture['serviceYear'] ), array_keys( $service_year ) );
		foreach ( $service_year['months'] as $index => $row ) {
			self::assertSame( array_keys( $fixture['serviceYear']['months'][ $index ] ), array_keys( $row ) );
			foreach ( Meeting_Attendance::KINDS as $kind ) {
				self::assertSame( array_keys( $fixture['serviceYear']['months'][ $index ][ $kind ] ), array_keys( $row[ $kind ] ) );
			}
		}
		self::assertSame( array_keys( $fixture['serviceYear']['averageAttendanceMonth'] ), array_keys( $service_year['averageAttendanceMonth'] ) );
		self::assertSame( $fixture['serviceYear'], $service_year );
		// The phones published before plugin 0.1.311 find every key they read, unchanged.
		$before = self::beforeTheSplit( $service_year )['months'];
		self::assertSame( array( 'month' => 9, 'year' => 2026, 'midweek' => self::figures( 4, 412, 103 ), 'weekend' => self::figures( 4, 520, 130 ) ), $before[0] );
		self::assertSame( array( 'month' => 11, 'year' => 2026, 'midweek' => self::figures( 2, 198, 99 ), 'weekend' => self::figures( 2, 250, 125 ) ), $before[2] );

		// GET /attendance/recent: the same keys at every level and the same window for that today.
		$recent = Mobile::attendance_recent();
		self::assertSame( array_keys( $fixture['recent'] ), array_keys( $recent ) );
		self::assertSame(
			array( $fixture['recent']['today'], $fixture['recent']['from'], $fixture['recent']['to'] ),
			array( $recent['today'], $recent['from'], $recent['to'] )
		);
		self::assertNotEmpty( $recent['meetings'] );
		foreach ( $fixture['recent']['meetings'] as $example ) {
			self::assertSame( array_keys( $example ), array_keys( $recent['meetings'][0] ) );
		}
		foreach ( $recent['meetings'] as $meeting ) {
			self::assertSame( array_keys( $fixture['recent']['meetings'][0] ), array_keys( $meeting ) );
		}
	}

	public function test_active_elders_can_view_and_save_attendance_from_the_android_app(): void {
		$GLOBALS['clm_test_now']             = '2030-10-05 10:00:00';
		$GLOBALS['clm_test_current_user_id'] = 0;
		$this->db->groups                    = array(
			3 => array( 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null ),
			4 => array( 'active' => 0, 'deleted_at' => null, 'merged_into_group_id' => null ),
		);
		$this->db->participants              = array(
			'p-elder'    => array( 'id' => 'p-elder', 'group_id' => 3, 'is_elder' => 1, 'active' => 1, 'leave_date' => null ),
			'p-ms'       => array( 'id' => 'p-ms', 'group_id' => 3, 'is_elder' => 0, 'active' => 1, 'leave_date' => null ),
			'p-inactive' => array( 'id' => 'p-inactive', 'group_id' => 3, 'is_elder' => 1, 'active' => 0, 'leave_date' => null ),
			'p-departed' => array( 'id' => 'p-departed', 'group_id' => 3, 'is_elder' => 1, 'active' => 1, 'leave_date' => '2030-10-04' ),
			'p-oldgroup' => array( 'id' => 'p-oldgroup', 'group_id' => 4, 'is_elder' => 1, 'active' => 1, 'leave_date' => null ),
		);
		$this->db->userLinks                 = array( 44 => 'p-elder' );

		$participantDevice = static fn( string $id, string $participantId ): array => array(
			'id'                 => $id,
			'participant_id'     => $participantId,
			'mode'               => 'participant',
			'scopes'             => 'schedule:read assignments:self',
			'access_expires_at'  => '2030-11-01 00:00:00',
			'refresh_expires_at' => '2030-12-01 00:00:00',
		);

		// Active elder in participant mode gets full attendance access without WP user caps.
		self::signDevice( $participantDevice( 'device-elder', 'p-elder' ) );
		$me = Mobile::me();
		self::assertTrue( $me['canViewAttendance'] );
		self::assertTrue( $me['canEditAttendance'] );
		self::assertTrue( Mobile::attendance( '10', '2030' )['graphs'] );
		self::assertArrayHasKey( 'currentServiceYear', Mobile::attendance_service_year( '2031' ) );
		self::assertArrayHasKey( 'meetings', Mobile::attendance_recent() );
		$saved = Mobile::save_attendance(
			array(
				'month'    => 10,
				'year'     => 2030,
				'meetings' => array(
					array(
						'kind'       => 'midweek',
						'weekStart'  => '2030-09-30',
						'attendance' => 108,
						'skipped'    => false,
						'skipReason' => '',
					),
				),
			)
		);
		self::assertTrue( $saved['graphs'] );
		self::assertCount( 1, $this->db->writes );
		self::assertNull( $this->db->writes[0]['data']['recorded_by'] );
		// With no WordPress user, the device is the only record of who saved.
		$saves = array_values( array_filter( $this->db->audits, static fn ( array $row ): bool => 'attendance.save' === ( $row['action_name'] ?? '' ) ) );
		self::assertCount( 1, $saves );
		self::assertSame( 'device-elder', json_decode( (string) $saves[0]['metadata'], true )['deviceId'] );

		// A Group Overseer territory-only admin phone linked to an active elder also gets attendance access.
		$overseerId                              = 44;
		$GLOBALS['clm_test_users'][ $overseerId ] = new WP_User( $overseerId, array( Capabilities::ROLE_GROUP_OVERSEER ), array() );
		$GLOBALS['clm_test_current_user_id']     = $overseerId;
		self::signDevice(
			array(
				'id'                 => 'device-overseer-elder',
				'wp_user_id'         => $overseerId,
				'participant_id'     => null,
				'mode'               => 'admin',
				'scopes'             => 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write',
				'access_expires_at'  => '2030-11-01 00:00:00',
				'refresh_expires_at' => '2030-12-01 00:00:00',
			)
		);
		$overseerMe = Mobile::me();
		self::assertTrue( $overseerMe['canViewAttendance'] );
		self::assertTrue( $overseerMe['canEditAttendance'] );
		self::assertTrue( Mobile::attendance( '10', '2030' )['graphs'] );

		// Non-elders and inactive/departed/inactive-group elders are refused.
		$GLOBALS['clm_test_current_user_id'] = 0;
		foreach ( array( 'p-ms', 'p-inactive', 'p-departed', 'p-oldgroup' ) as $participantId ) {
			self::signDevice( $participantDevice( 'device-' . $participantId, $participantId ) );
			$deniedMe = Mobile::me();
			self::assertFalse( $deniedMe['canViewAttendance'], $participantId );
			self::assertFalse( $deniedMe['canEditAttendance'], $participantId );
			foreach (
				array(
					'month'        => static fn(): array => Mobile::attendance( '10', '2030' ),
					'service year' => static fn(): array => Mobile::attendance_service_year( '2031' ),
					'recent'       => static fn(): array => Mobile::attendance_recent(),
					'save'         => static fn(): array => Mobile::save_attendance( array( 'month' => 10, 'year' => 2030, 'meetings' => array() ) ),
				) as $label => $attempt
			) {
				$error = self::refusal( $attempt );
				self::assertSame( 403, $error->status(), "$participantId $label" );
				self::assertSame( 'forbidden', $error->error_code(), "$participantId $label" );
			}
		}

		// A revoked elder phone is stopped under the write lock before any write runs.
		self::signDevice( $participantDevice( 'device-elder', 'p-elder' ) );
		$this->db->deviceRevoked = true;
		$revoked                 = self::refusal( static fn(): array => Mobile::save_attendance( array( 'month' => 10, 'year' => 2030, 'meetings' => array() ) ) );
		self::assertSame( 401, $revoked->status() );
		self::assertSame( 'mobile_auth_failed', $revoked->error_code() );
	}

	public function test_both_counts_are_stored_with_who_entered_them_and_the_total_the_s88_reads(): void {
		$GLOBALS['clm_test_session_token']                                  = 'attendance-session';
		$this->db->userLinks[ (int) $GLOBALS['clm_test_current_user_id'] ] = 'p-secretary';

		$month = Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-09-30', 71, 9 ), self::entry( 'weekend', '2030-09-30', 0, null ) ) ) );

		$row = $this->db->rows['midweek|2030-09-30'];
		self::assertSame( array( 80, 71, 9 ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'] ) );
		self::assertSame( array( 'p-secretary', 'p-secretary' ), array( $row['in_person_participant_id'], $row['online_participant_id'] ) );
		// Nought counted is a count, and the empty box beside it is not nought.
		$row = $this->db->rows['weekend|2030-09-30'];
		self::assertSame( array( 0, 0, null ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'] ) );
		self::assertNull( $row['online_participant_id'] );

		$first = $month['meetings'][0];
		self::assertSame(
			array( 'kind', 'weekStart', 'date', 'attendance', 'inPersonAttendance', 'onlineAttendance', 'skipped', 'manualSkip', 'skipReason', 'automaticSkip', 'automaticReason', 'circuitVisit', 'onlineExpected' ),
			array_keys( $first ),
			'Who entered a count is never answered.'
		);
		self::assertSame( array( 80, 71, 9 ), array( $first['attendance'], $first['inPersonAttendance'], $first['onlineAttendance'] ) );
		self::assertSame(
			self::figures( 1, 80, 80 ) + array( 'inPerson' => self::figures( 1, 71, 71 ), 'online' => self::figures( 1, 9, 9 ) ),
			Meeting_Attendance::summary( 2031 )['months'][1]['midweek']
		);

		// Both boxes emptied: nothing is left of the meeting.
		Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-09-30', null, null, array( 71, 9 ) ) ) ) );
		self::assertArrayNotHasKey( 'midweek|2030-09-30', $this->db->rows );
	}

	public function test_the_counts_need_each_other_what_was_shown_and_a_total_one_meeting_can_have(): void {
		$GLOBALS['clm_test_session_token'] = 'attendance-session';
		$entry                             = self::entry( 'midweek', '2030-09-30', 71, 9 );
		$without                           = static fn( string $key ): array => array_diff_key( $entry, array( $key => true ) );
		foreach (
			array(
				'attendance_incomplete'     => array( $without( 'inPersonAttendance' ), $without( 'onlineAttendance' ), $without( 'expected' ), array( 'expected' => 80 ) + $entry ),
				'attendance_total_too_high' => array( array( 'inPersonAttendance' => 9999, 'onlineAttendance' => 1 ) + $entry ),
				'skipped_with_attendance'   => array( array( 'skipped' => true ) + $entry ),
				'invalid_request'           => array( array( 'onlineAttendance' => 10000 ) + $entry, array( 'onlineAttendance' => -1 ) + $entry, array( 'recordedBy' => 'p-1' ) + $entry ),
			) as $code => $entries
		) {
			foreach ( $entries as $index => $invalid ) {
				$error = self::refusal( static fn(): array => Meeting_Attendance::save( self::batch( array( $invalid ) ) ) );
				self::assertSame( array( 400, $code ), array( $error->status(), $error->error_code() ), "$code $index" );
			}
		}
		self::assertSame( array(), $this->db->rows );
	}

	public function test_an_older_apps_total_keeps_a_split_it_agrees_with_and_replaces_one_it_does_not(): void {
		$GLOBALS['clm_test_session_token'] = 'attendance-session';
		$older                             = static fn( ?int $count, bool $skipped = false ): array => array(
			'kind'       => 'midweek',
			'weekStart'  => '2030-09-30',
			'attendance' => $count,
			'skipped'    => $skipped,
			'skipReason' => '',
		);
		$split                             = self::splitRow( 'midweek', '2030-09-30', '2030-10-03', 71, 9, 'p-one', 'p-two' );
		$this->db->rows                    = array( 'midweek|2030-09-30' => $split );

		Meeting_Attendance::save( self::batch( array( $older( 80 ) ) ) );
		$row = $this->db->rows['midweek|2030-09-30'];
		self::assertSame( array( 80, 71, 9, 'p-one', 'p-two' ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'], $row['in_person_participant_id'], $row['online_participant_id'] ) );

		Meeting_Attendance::save( self::batch( array( $older( 82 ) ) ) );
		$row = $this->db->rows['midweek|2030-09-30'];
		self::assertSame( array( 82, null, null, null, null ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'], $row['in_person_participant_id'], $row['online_participant_id'] ) );

		$this->db->rows = array( 'midweek|2030-09-30' => $split );
		Meeting_Attendance::save( self::batch( array( $older( null, true ) ) ) );
		$row = $this->db->rows['midweek|2030-09-30'];
		self::assertSame( array( null, null, null, 1 ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'], $row['skipped'] ) );

		$this->db->rows = array( 'midweek|2030-09-30' => $split );
		Meeting_Attendance::save( self::batch( array( $older( null ) ) ) );
		self::assertSame( array(), $this->db->rows );
	}

	public function test_an_old_total_can_be_kept_split_or_cleared(): void {
		$GLOBALS['clm_test_session_token'] = 'attendance-session';
		$total                             = array( 'weekend|2030-09-30' => self::row( 'row-1', 'weekend', '2030-09-30', '2030-10-06', 120, 0, null ) );
		$shown                             = array( null, null, 120 );
		$save                              = static fn( ?int $total, ?int $in_person, ?int $online ): array => Meeting_Attendance::save(
			self::batch( array( array( 'attendance' => $total ) + self::entry( 'weekend', '2030-09-30', $in_person, $online, $shown ) ) )
		);

		$this->db->rows = $total;
		$save( 121, null, null );
		self::assertSame( array( 121, null ), array( $this->db->rows['weekend|2030-09-30']['attendance'], $this->db->rows['weekend|2030-09-30']['in_person_attendance'] ) );

		$this->db->rows = $total;
		$save( 120, 100, 20 );
		self::assertSame( array( 120, 100, 20 ), array( $this->db->rows['weekend|2030-09-30']['attendance'], $this->db->rows['weekend|2030-09-30']['in_person_attendance'], $this->db->rows['weekend|2030-09-30']['online_attendance'] ) );

		$this->db->rows = $total;
		$save( null, null, null );
		self::assertSame( array(), $this->db->rows );
	}

	public function test_two_people_saving_one_meeting_never_overwrite_each_other_silently(): void {
		$GLOBALS['clm_test_session_token'] = 'attendance-session';
		$key                               = 'midweek|2030-09-30';
		$meanwhile                         = function ( ?array $row ) use ( $key ): void {
			$this->db->beforeLock = function () use ( $key, $row ): void {
				unset( $this->db->rows[ $key ] );
				if ( null !== $row ) {
					$this->db->rows[ $key ] = $row;
				}
			};
		};
		$theirs = static fn( ?int $in_person, ?int $online ): array => self::splitRow( 'midweek', '2030-09-30', '2030-10-03', $in_person, $online, null === $in_person ? null : 'p-one', null === $online ? null : 'p-one' );
		$counts = fn(): array => array( $this->db->rows[ $key ]['in_person_attendance'], $this->db->rows[ $key ]['online_attendance'], $this->db->rows[ $key ]['attendance'] );

		// One counts the hall while the other counts the people online: both stay.
		$meanwhile( $theirs( 71, null ) );
		Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-09-30', null, 9 ) ) ) );
		self::assertSame( array( 71, 9, 80 ), $counts() );
		self::assertSame( 'p-one', $this->db->rows[ $key ]['in_person_participant_id'] );

		// Both entered the same number: nothing to settle.
		$this->db->rows = array();
		$meanwhile( $theirs( 71, null ) );
		Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-09-30', 71, null ) ) ) );
		self::assertSame( array( 71, null, 71 ), $counts() );

		$skip = static fn( array $seen ): array => array(
			'attendance' => null,
			'skipped'    => true,
			'skipReason' => 'Hall maintenance',
		) + self::entry( 'midweek', '2030-09-30', null, null, $seen );
		foreach (
			array(
				'the same count'                => array( $theirs( 71, null ), self::entry( 'midweek', '2030-09-30', 70, null ) ),
				'a changed count was cleared'   => array( null, self::entry( 'midweek', '2030-09-30', 72, null, array( 71, null ) ) ),
				'a count under a skip'          => array( $theirs( 71, null ), $skip( array( null, null ) ) ),
				'a skip under a count'          => array( self::row( 'row-9', 'midweek', '2030-09-30', '2030-10-03', null, 1, null ), self::entry( 'midweek', '2030-09-30', 71, null ) ),
				'an old app total under counts' => array( self::row( 'row-9', 'midweek', '2030-09-30', '2030-10-03', 80, 0, null ), self::entry( 'midweek', '2030-09-30', 71, null ) ),
			) as $label => list( $stored, $entry )
		) {
			$this->db->rows   = array();
			$this->db->writes = array();
			$meanwhile( $stored );
			$error = self::refusal( static fn(): array => Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-10-07', 60, null ), $entry ) ) ) );
			self::assertSame( array( 409, 'attendance_changed' ), array( $error->status(), $error->error_code() ), $label );
			self::assertStringContainsString( 'midweek meeting of 3 October 2030', $error->getMessage() );
			// Nothing of the batch is kept: the other meeting's count neither.
			self::assertSame( null === $stored ? array() : array( $key => $stored ), $this->db->rows, $label );
		}

		// A count nobody changed on this screen is not written back over a newer one.
		$this->db->rows = array( $key => $theirs( 75, 9 ) );
		Meeting_Attendance::save( self::batch( array( self::entry( 'midweek', '2030-09-30', 71, 12, array( 71, 9 ) ) ) ) );
		self::assertSame( array( 75, 12, 87 ), $counts() );
	}

	public function test_an_online_count_is_expected_only_where_people_were_counted_online_recently(): void {
		$expected = static function (): array {
			return array_column( Meeting_Attendance::month( 10, 2030 )['meetings'], 'onlineExpected', 'date' );
		};
		$this->db->rows = array(
			'midweek|2030-09-30' => self::splitRow( 'midweek', '2030-09-30', '2030-10-03', 71, 0, null, null ),
			'weekend|2030-09-30' => self::row( 'row-1', 'weekend', '2030-09-30', '2030-10-06', 120, 0, null ),
		);
		self::assertSame( array( false ), array_values( array_unique( $expected() ) ), 'Nobody was ever counted online.' );

		// Eight weeks after Thursday 15 August is Thursday 10 October.
		$this->db->rows['midweek|2030-08-12'] = self::splitRow( 'midweek', '2030-08-12', '2030-08-15', 60, 5, null, null );
		$answer                               = $expected();
		self::assertTrue( $answer['2030-10-03'] );
		self::assertTrue( $answer['2030-10-10'] );
		self::assertFalse( $answer['2030-10-13'] );

		$this->db->rows['weekend|2030-10-14'] = self::splitRow( 'weekend', '2030-10-14', '2030-10-20', 80, 11, null, null );
		$answer                               = $expected();
		self::assertFalse( $answer['2030-10-17'], 'A later meeting asks nothing of an earlier one.' );
		self::assertTrue( $answer['2030-10-20'] );
		self::assertTrue( $answer['2030-10-31'] );
	}

	public function test_attendants_see_and_enter_only_this_weeks_and_last_weeks_counts(): void {
		// Friday 11 October 2030 in Los Angeles, already Saturday in UTC.
		$GLOBALS['clm_test_timezone'] = 'America/Los_Angeles';
		$GLOBALS['clm_test_now']      = '2030-10-11 21:00:00';
		$this->signInAttendants();
		$this->db->rows = array(
			'midweek|2030-09-23' => self::row( 'row-0', 'midweek', '2030-09-23', '2030-09-26', null, 1, 'A private reason' ),
			'midweek|2030-09-30' => self::splitRow( 'midweek', '2030-09-30', '2030-10-03', 71, 9, 'p-hall', 'p-sound' ),
			'weekend|2030-09-30' => self::row( 'row-1', 'weekend', '2030-09-30', '2030-10-06', null, 1, 'A private reason' ),
		);

		foreach ( array( 'p-hall', 'p-sound' ) as $participant ) {
			self::signParticipant( $participant );
			$me = Mobile::me();
			self::assertSame( array( false, false ), array( $me['canViewAttendance'], $me['canEditAttendance'] ), 'An older app must not show them its screen for totals.' );
			self::assertSame( array( 'from' => '2030-09-30', 'to' => '2030-10-11' ), $me['attendanceEntry'] );
		}
		self::signParticipant( 'p-sound' );
		$month = Mobile::attendance( '10', '2030' );
		self::assertSame( array( 'month', 'year', 'meetings', 'graphs', 'split', 'attendanceEntry' ), array_keys( $month ) );
		self::assertSame( array( false, true, array( 'from' => '2030-09-30', 'to' => '2030-10-11' ) ), array( $month['graphs'], $month['split'], $month['attendanceEntry'] ) );
		// Not Sunday the 13th, which is still to come.
		self::assertSame( array( '2030-10-03', '2030-10-06', '2030-10-10' ), array_column( $month['meetings'], 'date' ) );
		self::assertSame( array( true, true, false ), array_column( $month['meetings'], 'inPersonLocked' ) );
		self::assertSame( array( false, true, false ), array_column( $month['meetings'], 'onlineLocked' ) );
		self::assertStringNotContainsString( 'A private reason', (string) wp_json_encode( $month ) );
		self::assertStringNotContainsString( 'p-hall', (string) wp_json_encode( $month ) );
		self::assertSame( array(), Mobile::attendance( '9', '2030' )['meetings'] );
		self::assertSame( array(), Mobile::attendance( '3', '2024' )['meetings'] );
		foreach ( array( static fn(): array => Mobile::attendance_recent(), static fn(): array => Mobile::attendance_service_year( '2031' ) ) as $graph ) {
			self::assertSame( array( 403, 'forbidden' ), array( self::refusal( $graph )->status(), self::refusal( $graph )->error_code() ) );
		}

		foreach (
			array(
				'the week before last' => array( 9, self::entry( 'midweek', '2030-09-23', 60, null ) ),
				'a meeting to come'    => array( 10, self::entry( 'weekend', '2030-10-07', 60, null ) ),
			) as $label => list( $of, $entry )
		) {
			$error = self::refusal( static fn(): array => Mobile::save_attendance( self::batch( array( $entry ), $of ) ) );
			self::assertSame( array( 403, 'attendance_outside_days' ), array( $error->status(), $error->error_code() ), $label );
		}
		self::assertSame( array(), $this->db->writes );

		$saved = Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, null ) ) ) );
		self::assertSame( array( '2030-10-03', '2030-10-06', '2030-10-10' ), array_column( $saved['meetings'], 'date' ) );
		$row = $this->db->rows['midweek|2030-10-07'];
		self::assertSame( array( 66, 66, null, 'p-sound', null, null ), array( $row['attendance'], $row['in_person_attendance'], $row['online_attendance'], $row['in_person_participant_id'], $row['online_participant_id'], $row['recorded_by'] ) );
		$audit = json_decode( (string) $this->db->audits[ count( $this->db->audits ) - 1 ]['metadata'], true );
		self::assertSame( array( 1, 'device-p-sound', 'attendant' ), array( $audit['count'], $audit['deviceId'], $audit['source'] ) );
	}

	public function test_an_attendant_changes_only_empty_boxes_and_their_own_counts(): void {
		$GLOBALS['clm_test_now'] = '2030-10-13 15:00:00';
		$this->signInAttendants();
		$locked = function ( array $entry, string $label ): void {
			$before = $this->db->rows;
			$error  = self::refusal( static fn(): array => Mobile::save_attendance( self::batch( array( $entry ) ) ) );
			self::assertSame( array( 403, 'attendance_locked' ), array( $error->status(), $error->error_code() ), $label );
			self::assertSame( $before, $this->db->rows, $label );
		};
		$key    = 'midweek|2030-10-07';

		// One brother counts the hall, the other the people online.
		self::signParticipant( 'p-hall' );
		Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, null ) ) ) );
		self::signParticipant( 'p-sound' );
		Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, 8, array( 66, null ) ) ) ) );
		self::assertSame( array( 74, 'p-hall', 'p-sound' ), array( $this->db->rows[ $key ]['attendance'], $this->db->rows[ $key ]['in_person_participant_id'], $this->db->rows[ $key ]['online_participant_id'] ) );
		// Each corrects or clears their own count, and never the other's.
		$locked( self::entry( 'midweek', '2030-10-07', 67, 8, array( 66, 8 ) ), 'another attendant’s count' );
		$locked( self::entry( 'midweek', '2030-10-07', null, 8, array( 66, 8 ) ), 'clearing another attendant’s count' );
		Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, 7, array( 66, 8 ) ) ) ) );
		self::assertSame( 73, $this->db->rows[ $key ]['attendance'] );
		Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, null, array( 66, 7 ) ) ) ) );
		self::assertSame( array( 66, null, null ), array( $this->db->rows[ $key ]['attendance'], $this->db->rows[ $key ]['online_attendance'], $this->db->rows[ $key ]['online_participant_id'] ) );

		// A count whose person is unknown, a total, and "No meeting held" belong to the elders.
		$this->db->rows = array( $key => self::splitRow( 'midweek', '2030-10-07', '2030-10-10', 66, null, null, null ) );
		$locked( self::entry( 'midweek', '2030-10-07', 67, null, array( 66, null ) ), 'nobody’s count' );
		$this->db->rows = array( $key => self::row( 'row-1', 'midweek', '2030-10-07', '2030-10-10', 74, 0, null ) );
		$locked( self::entry( 'midweek', '2030-10-07', 66, 8, array( null, null, 74 ) ), 'a total' );
		$locked( array( 'attendance' => null ) + self::entry( 'midweek', '2030-10-07', null, null, array( null, null, 74 ) ), 'clearing a total' );
		$this->db->rows = array( $key => self::row( 'row-1', 'midweek', '2030-10-07', '2030-10-10', null, 1, 'A private reason' ) );
		$skipped        = array( 'skipped' => true, 'skipReason' => 'A private reason' ) + self::entry( 'midweek', '2030-10-07', null, null )['expected'];
		$locked( array( 'expected' => $skipped ) + self::entry( 'midweek', '2030-10-07', 66, 8 ), 'a meeting that was not held' );
		$this->db->rows = array();
		$locked( array( 'skipped' => true ) + self::entry( 'midweek', '2030-10-07', null, null ), 'saying a meeting was not held' );
		$locked( array( 'attendance' => 74 ) + self::entry( 'midweek', '2030-10-07', null, null ), 'a total from an attendant' );

		// Nor may a week that an event cancels be counted, until an elder has counted it.
		Support_Digests::reset_operational_week_cache();
		$this->db->events = array( self::event( 'event-convention', 'convention', 'Regional convention', '2030-10-07', '2030-10-13' ) );
		$locked( self::entry( 'midweek', '2030-10-07', 66, null ), 'a cancelled week' );
		$meeting = array_column( Mobile::attendance( '10', '2030' )['meetings'], null, 'date' )['2030-10-10'];
		self::assertSame( array( true, true, true, null ), array( $meeting['skipped'], $meeting['inPersonLocked'], $meeting['onlineLocked'], $meeting['automaticReason'] ) );
		$this->db->rows = array( $key => self::splitRow( 'midweek', '2030-10-07', '2030-10-10', 66, null, 'p-elder', null ) );
		Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, 8, array( 66, null ) ) ) ) );
		self::assertSame( 74, $this->db->rows[ $key ]['attendance'] );
		Support_Digests::reset_operational_week_cache();
		$this->db->events = array();

		// The older form would replace counts without having seen them.
		$error = self::refusal( static fn(): array => Mobile::save_attendance( self::batch( array( array( 'kind' => 'midweek', 'weekStart' => '2030-10-07', 'attendance' => 74, 'skipped' => false, 'skipReason' => '' ) ) ) ) );
		self::assertSame( array( 400, 'attendance_split_required' ), array( $error->status(), $error->error_code() ) );

		// An elder's phone changes any of them, and becomes the one who entered what it changed.
		self::signParticipant( 'p-elder' );
		$this->db->rows = array( $key => self::splitRow( 'midweek', '2030-10-07', '2030-10-10', 66, 8, 'p-hall', 'p-sound' ) );
		$month          = Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 70, 8, array( 66, 8 ) ) ) ) );
		self::assertSame( array( 78, 'p-elder', 'p-sound' ), array( $this->db->rows[ $key ]['attendance'], $this->db->rows[ $key ]['in_person_participant_id'], $this->db->rows[ $key ]['online_participant_id'] ) );
		self::assertArrayNotHasKey( 'attendanceEntry', $month );
		self::assertArrayNotHasKey( 'inPersonLocked', $month['meetings'][0] );
	}

	public function test_only_current_approved_attendants_get_in_and_the_approval_is_read_again_before_saving(): void {
		$GLOBALS['clm_test_now'] = '2030-10-13 15:00:00';
		$this->signInAttendants();
		foreach (
			array(
				'without an approval'    => array( 'is_approved_hall_attendant' => 0 ),
				'inactive'               => array( 'active' => 0 ),
				'left'                   => array( 'leave_date' => '2030-10-12' ),
				'in a group that closed' => array( 'group_id' => 4 ),
			) as $label => $change
		) {
			$this->db->participants['p-other'] = $change + $this->db->participants['p-hall'];
			self::signParticipant( 'p-other' );
			self::assertArrayNotHasKey( 'attendanceEntry', Mobile::me(), $label );
			foreach (
				array(
					static fn(): array => Mobile::attendance( '10', '2030' ),
					static fn(): array => Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, null ) ) ) ),
				) as $attempt
			) {
				self::assertSame( array( 403, 'forbidden' ), array( self::refusal( $attempt )->status(), self::refusal( $attempt )->error_code() ), $label );
			}
		}
		$this->db->participants['p-other'] = array( 'leave_date' => '2030-10-13' ) + $this->db->participants['p-hall'];
		self::signParticipant( 'p-other' );
		self::assertArrayHasKey( 'attendanceEntry', Mobile::me(), 'The last day still counts.' );

		// An account whose role has no records access has an attendant's rights through its linked publisher.
		$account                               = 984599;
		$GLOBALS['clm_test_users'][ $account ] = new WP_User( $account, array( Capabilities::ROLE_GROUP_OVERSEER ), array() );
		$GLOBALS['clm_test_current_user_id']   = $account;
		$this->db->userLinks                   = array( $account => 'p-hall' );
		foreach ( array( 'session:self territories:cards:read', 'schedule:read attendance:read attendance:write' ) as $scopes ) {
			$this->db->rows = array();
			self::signDevice(
				array(
					'id'                 => 'device-account',
					'wp_user_id'         => $account,
					'participant_id'     => null,
					'mode'               => 'admin',
					'scopes'             => $scopes,
					'access_expires_at'  => '2030-11-01 00:00:00',
					'refresh_expires_at' => '2030-12-01 00:00:00',
				)
			);
			self::assertArrayHasKey( 'attendanceEntry', Mobile::me(), $scopes );
			self::assertArrayHasKey( 'attendanceEntry', Mobile::attendance( '10', '2030' ), $scopes );
			Mobile::save_attendance( self::batch( array( self::entry( 'midweek', '2030-10-07', 66, null ) ) ) );
			self::assertSame( 'p-hall', $this->db->rows['midweek|2030-10-07']['in_person_participant_id'], $scopes );
		}
	}

	public function test_a_count_stays_when_the_person_who_entered_it_goes(): void {
		$GLOBALS['clm_test_now'] = '2030-10-13 15:00:00';
		$this->signInAttendants();
		$this->db->rows = array(
			'midweek|2030-09-30' => self::splitRow( 'midweek', '2030-09-30', '2030-10-03', 71, 9, 'p-hall', 'p-hall' ),
			'midweek|2030-10-07' => self::splitRow( 'midweek', '2030-10-07', '2030-10-10', 66, 8, 'p-hall', 'p-sound' ),
			'weekend|2030-10-07' => self::splitRow( 'weekend', '2030-10-07', '2030-10-13', 90, null, 'p-sound', null ),
		);
		self::assertSame( array( 'count' => 3, 'first' => '2030-10-03', 'last' => '2030-10-10' ), Meeting_Attendance::counts_entered_by( 'p-hall' ) );
		self::assertSame( array( 'count' => 0, 'first' => null, 'last' => null ), Meeting_Attendance::counts_entered_by( 'p-nobody' ) );

		Meeting_Attendance::release_counts( '' );
		Meeting_Attendance::release_counts( 'p-hall' );

		self::assertSame( array( 80, 74, 90 ), array_column( $this->db->rows, 'attendance' ) );
		self::assertSame( array( null, null, 'p-sound' ), array_column( $this->db->rows, 'in_person_participant_id' ) );
		self::assertSame( array( null, 'p-sound', null ), array_column( $this->db->rows, 'online_participant_id' ) );
		self::signParticipant( 'p-sound' );
		self::assertSame( array( true, false, true, false ), array_column( Mobile::attendance( '10', '2030' )['meetings'], 'inPersonLocked' ) );
	}

	public function test_the_month_and_save_match_the_shared_attendance_entry_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-attendance-entry-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		self::assertSame( array( 'description', 'attendantProfile', 'attendantMonth', 'attendantSave', 'elderMonth', 'elderSave' ), array_keys( $fixture ) );
		$GLOBALS['clm_test_now'] = '2026-11-15 14:00:00';
		$this->signInAttendants();
		$this->db->events = array( self::event( 'event-convention', 'convention', 'Regional convention', '2026-11-16', '2026-11-22' ) );
		$this->db->rows   = array(
			'weekend|2026-10-26' => self::row( 'row-1', 'weekend', '2026-10-26', '2026-11-01', null, 1, 'Hall maintenance' ),
			'midweek|2026-11-02' => self::splitRow( 'midweek', '2026-11-02', '2026-11-05', 71, 9, 'p-hall', 'p-sound' ),
			'weekend|2026-11-02' => self::row( 'row-2', 'weekend', '2026-11-02', '2026-11-08', 96, 0, null ),
			'midweek|2026-11-09' => self::splitRow( 'midweek', '2026-11-09', '2026-11-12', 68, null, 'p-hall', null ),
		);

		self::signParticipant( 'p-sound' );
		self::assertSame( $fixture['attendantProfile'], array_intersect_key( Mobile::me(), $fixture['attendantProfile'] ) );
		self::assertSame( $fixture['attendantMonth'], Mobile::attendance( '11', '2026' ) );
		self::signParticipant( 'p-elder' );
		self::assertSame( $fixture['elderMonth'], Mobile::attendance( '11', '2026' ) );

		self::signParticipant( 'p-sound' );
		Mobile::save_attendance( $fixture['attendantSave'] );
		self::assertSame( array( 68, 7, 75 ), self::counts( $this->db->rows['midweek|2026-11-09'] ) );
		self::assertSame( array( 88, 12, 100 ), self::counts( $this->db->rows['weekend|2026-11-09'] ) );
		self::signParticipant( 'p-elder' );
		Mobile::save_attendance( $fixture['elderSave'] );
		self::assertSame( array( 84, 14, 98 ), self::counts( $this->db->rows['weekend|2026-11-02'] ) );
		self::assertSame( array( 1, 'Power failure' ), array( $this->db->rows['midweek|2026-11-23']['skipped'], $this->db->rows['midweek|2026-11-23']['skip_reason'] ) );
	}

	/**
	 * Publishers for the attendant tests: one of each approval, and an elder.
	 */
	private function signInAttendants(): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		$this->db->groups                    = array(
			3 => array( 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null ),
			4 => array( 'active' => 0, 'deleted_at' => null, 'merged_into_group_id' => null ),
		);
		$person                              = array( 'group_id' => 3, 'is_elder' => 0, 'active' => 1, 'leave_date' => null );
		$this->db->participants              = array(
			'p-hall'  => array( 'id' => 'p-hall', 'is_approved_hall_attendant' => 1 ) + $person,
			'p-sound' => array( 'id' => 'p-sound', 'is_approved_sound_control' => 1 ) + $person,
			'p-elder' => array( 'id' => 'p-elder', 'is_elder' => 1 ) + $person,
		);
	}

	/** Connect as a publisher's own phone. */
	private static function signParticipant( string $participant_id ): void {
		self::signDevice(
			array(
				'id'                 => 'device-' . $participant_id,
				'participant_id'     => $participant_id,
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'access_expires_at'  => '2030-11-01 00:00:00',
				'refresh_expires_at' => '2030-12-01 00:00:00',
			)
		);
	}

	/**
	 * @param list<array<string,mixed>> $meetings
	 * @return array<string,mixed>
	 */
	private static function batch( array $meetings, int $month = 10 ): array {
		return array(
			'month'    => $month,
			'year'     => 2030,
			'meetings' => $meetings,
		);
	}

	/**
	 * One meeting as the apps send it since plugin 0.1.307.
	 *
	 * @param array{0:int|null,1:int|null,2?:int} $seen Shown in person, online, and total without a split.
	 * @return array<string,mixed>
	 */
	private static function entry( string $kind, string $week, ?int $in_person, ?int $online, array $seen = array( null, null ) ): array {
		return array(
			'kind'               => $kind,
			'weekStart'          => $week,
			'attendance'         => null,
			'inPersonAttendance' => $in_person,
			'onlineAttendance'   => $online,
			'skipped'            => false,
			'skipReason'         => '',
			'expected'           => array(
				'attendance'         => $seen[2] ?? null,
				'inPersonAttendance' => $seen[0],
				'onlineAttendance'   => $seen[1],
				'skipped'            => false,
				'skipReason'         => null,
			),
		);
	}

	/** @return array<string,mixed> */
	private static function splitRow( string $kind, string $week, string $date, ?int $in_person, ?int $online, ?string $in_person_by, ?string $online_by ): array {
		return array(
			'in_person_attendance'     => $in_person,
			'online_attendance'        => $online,
			'in_person_participant_id' => $in_person_by,
			'online_participant_id'    => $online_by,
		) + self::row( "row-$kind-$week", $kind, $week, $date, (int) $in_person + (int) $online, 0, null );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array{int|null,int|null,int|null}
	 */
	private static function counts( array $row ): array {
		return array( $row['in_person_attendance'], $row['online_attendance'], $row['attendance'] );
	}

	/** Set the signed phone the Mobile wrappers see, or clear it. */
	private static function signDevice( ?array $device ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $device );
	}

	private static function refusal( callable $attempt ): Domain_Error {
		try {
			$attempt();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'Expected the read to be refused.' );
	}

	private function signIn(): void {
		$userId                              = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( Capabilities::ROLE_SECRETARY ),
			array(
				Capabilities::ACCESS_CONSOLE       => true,
				Capabilities::VIEW_GROUP_MEMBERS   => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
	}

	/** An event that cancels one meeting leaves the other to be counted, and the S-88 averages only what was held. */
	public function test_an_event_that_cancels_one_meeting_leaves_the_other_expected(): void {
		$this->db->events = array(
			array(
				'cancels_midweek' => '0',
				'cancels_weekend' => '1',
			) + self::event( 'event-assembly', 'assembly', 'Circuit assembly', '2030-10-12', '2030-10-12' ),
			array(
				'cancels_midweek' => '1',
				'cancels_weekend' => '0',
			) + self::event( 'event-memorial', 'memorial', 'Memorial', '2030-10-16', '2030-10-16' ),
		);
		$this->db->rows   = array(
			'midweek|2030-10-07' => self::row( 'row-1', 'midweek', '2030-10-07', '2030-10-10', 60, 0, null ),
			'weekend|2030-10-14' => self::row( 'row-2', 'weekend', '2030-10-14', '2030-10-20', 90, 0, null ),
		);

		$skips = array();
		foreach ( Meeting_Attendance::month( 10, 2030 )['meetings'] as $meeting ) {
			if ( $meeting['date'] >= '2030-10-07' && $meeting['date'] <= '2030-10-20' ) {
				$skips[ $meeting['kind'] . ' ' . $meeting['date'] ] = array( $meeting['skipped'], $meeting['automaticReason'] );
			}
		}
		self::assertSame(
			array(
				'midweek 2030-10-10' => array( false, null ),
				'weekend 2030-10-13' => array( true, 'Circuit assembly' ),
				'midweek 2030-10-17' => array( true, 'Memorial' ),
				'weekend 2030-10-20' => array( false, null ),
			),
			$skips
		);
	}

	/** @return array<string,mixed> */
	private static function event( string $id, string $type, string $label, string $start, string $end ): array {
		return array(
			'id'                    => $id,
			'type'                  => $type,
			'label'                 => $label,
			'start_date'            => $start,
			'end_date'              => $end,
			'circuit_overseer_name' => null,
			'service_talk_title'    => null,
			'closing_song_number'   => null,
		);
	}

	/** @return array{meetings:int,total:int,average:int|null} */
	private static function figures( int $meetings, int $total, ?int $average ): array {
		return array( 'meetings' => $meetings, 'total' => $total, 'average' => $average );
	}

	/**
	 * The same row with its two counts, entered by p-one.
	 *
	 * @param array<string,mixed> $row Attendance row.
	 * @return array<string,mixed>
	 */
	private static function split( array $row, ?int $in_person, ?int $online ): array {
		return array_merge(
			$row,
			array(
				'in_person_attendance'     => $in_person,
				'online_attendance'        => $online,
				'in_person_participant_id' => null === $in_person ? null : 'p-one',
				'online_participant_id'    => null === $online ? null : 'p-one',
			)
		);
	}

	/**
	 * A service year with a total from before the split, both counts, one alone and an online count of nought.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function splitRows(): array {
		return array(
			'midweek|2030-09-30' => self::row( 's1', 'midweek', '2030-09-30', '2030-10-03', 98, 0, null ),
			'midweek|2030-10-07' => self::split( self::row( 's2', 'midweek', '2030-10-07', '2030-10-10', 91, 0, null ), 80, 11 ),
			'midweek|2030-10-14' => self::split( self::row( 's3', 'midweek', '2030-10-14', '2030-10-17', 90, 0, null ), 90, null ),
			'midweek|2030-10-21' => self::split( self::row( 's4', 'midweek', '2030-10-21', '2030-10-24', 85, 0, null ), 85, 0 ),
			'weekend|2030-09-30' => self::split( self::row( 's5', 'weekend', '2030-09-30', '2030-10-06', 14, 0, null ), null, 14 ),
			'midweek|2030-11-04' => self::split( self::row( 's6', 'midweek', '2030-11-04', '2030-11-07', 93, 0, null ), 81, 12 ),
		);
	}

	/**
	 * A service year as plugins before 0.1.311 answered it: without the two counts' own figures.
	 *
	 * @param array<string,mixed> $summary Service-year summary.
	 * @return array<string,mixed>
	 */
	private static function beforeTheSplit( array $summary ): array {
		foreach ( $summary['months'] as $index => $month ) {
			foreach ( Meeting_Attendance::KINDS as $kind ) {
				unset( $summary['months'][ $index ][ $kind ]['inPerson'], $summary['months'][ $index ][ $kind ]['online'] );
			}
		}
		return $summary;
	}

	/** @return array<string,mixed> */
	private static function row( string $id, string $kind, string $week, string $date, ?int $attendance, int $skipped, ?string $reason ): array {
		return array(
			'id'                       => $id,
			'meeting_kind'             => $kind,
			'week_start'               => $week,
			'meeting_date'             => $date,
			'attendance'               => $attendance,
			'in_person_attendance'     => null,
			'online_attendance'        => null,
			'in_person_participant_id' => null,
			'online_participant_id'    => null,
			'skipped'                  => $skipped,
			'skip_reason'              => $reason,
		);
	}
}
