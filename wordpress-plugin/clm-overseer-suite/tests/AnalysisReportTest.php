<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Analysis_Report_Export;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Domain\Analysis_Report;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

/** wpdb double that routes S-10 source queries by table and shape. */
final class AnalysisReportWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<array<string,mixed>> */
	public array $windowRows = array();
	/** @var list<array<string,mixed>> */
	public array $firstRows = array();
	/** @var list<array<string,mixed>> */
	public array $leaveRows = array();
	/** @var list<array<string,mixed>> */
	public array $payloadRows = array();
	/** @var list<array<string,mixed>> */
	public array $attendanceRows = array();
	/** @var array<string,mixed> */
	public array $territoryRow = array(
		'total'    => 0,
		'unworked' => 0,
	);
	/** @var array<string,mixed>|null */
	public ?array $storedRow = null;
	/** @var list<array{op:string,data:array<string,mixed>}> */
	public array $writes = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'analysis_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		unset( $token );
		return array( 3 );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'field_service_reports' ) ) {
			return str_contains( $prepared['query'], 'MIN(' ) ? $this->firstRows : $this->windowRows;
		}
		if ( str_contains( $table, 'participants' ) ) {
			return str_contains( $prepared['query'], 'leave_date IS NOT NULL' ) ? $this->leaveRows : $this->payloadRows;
		}
		if ( str_contains( $table, 'meeting_attendance' ) ) {
			return $this->attendanceRows;
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$table = (string) ( $this->prepared[ $token ]['args'][0] ?? '' );
		if ( str_contains( $table, 'territory_assignments' ) ) {
			return $this->territoryRow;
		}
		if ( str_contains( $table, 'analysis_reports' ) ) {
			return $this->storedRow;
		}
		return null;
	}

	public function get_var( string $token ): mixed {
		$table = (string) ( $this->prepared[ $token ]['args'][0] ?? '' );
		return str_contains( $table, 'analysis_reports' ) && null !== $this->storedRow ? (string) $this->storedRow['service_year'] : null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'analysis_reports' ) ) {
			$this->writes[] = array( 'op' => 'insert', 'data' => $data );
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		unset( $where );
		if ( str_contains( $table, 'analysis_reports' ) ) {
			$this->writes[] = array( 'op' => 'update', 'data' => $data );
		}
		return 1;
	}
}

final class AnalysisReportTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private AnalysisReportWpdb $db;
	private static int $nextUserId = 985700;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalSsl  = $GLOBALS['clm_test_ssl'] ?? null;
		$GLOBALS['clm_test_ssl'] = true;
		$this->db           = new AnalysisReportWpdb();
		$GLOBALS['wpdb']    = $this->db;
		$userId             = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( Capabilities::ROLE_SECRETARY ),
			array(
				Capabilities::ACCESS_CONSOLE       => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token']   = '';
	}

	public function test_publisher_figures_follow_the_s10_definitions(): void {
		// Service year 2026: window month 0 is September 2024, 12 is September 2025.
		$history = array(
			'steady'      => range( 0, 23 ),
			'already-out' => range( 0, 5 ),
			'went-quiet'  => range( 0, 15 ),
			'came-back'   => array_merge( range( 0, 3 ), range( 13, 23 ) ),
			'moved-away'  => range( 0, 14 ),
			'new'         => array( 22 ),
		);
		$origin = 2024 * 12 + 8;
		foreach ( $history as $id => $months ) {
			foreach ( $months as $index ) {
				$absolute                 = $origin + $index;
				$this->db->windowRows[]   = array(
					'participant_id' => $id,
					'year'           => intdiv( $absolute, 12 ),
					'month'          => $absolute % 12 + 1,
				);
			}
			$this->db->firstRows[] = array(
				'participant_id' => $id,
				'first_index'    => $origin + min( $months ),
			);
		}
		$this->db->leaveRows   = array(
			array(
				'id'         => 'moved-away',
				'leave_date' => '2026-01-15',
			),
		);
		$this->db->payloadRows = array(
			self::payload( 'p1', array( 'isDeaf' => true ) ),
			self::payload( 'p2', array( 'isBlind' => true, 'isIncarcerated' => true ) ),
			self::payload( 'p3', array() ),
		);
		$this->db->territoryRow   = array(
			'total'    => '54',
			'unworked' => '6',
		);
		$this->db->attendanceRows = array(
			self::attendance( 'midweek', '2025-09-29', '2025-10-02', 100 ),
			self::attendance( 'midweek', '2025-11-03', '2025-11-06', 110 ),
		);

		$computed = Analysis_Report::compute( 2026 );

		self::assertSame( 3, $computed['activePublishers'], 'steady, came-back, and new reported March-August.' );
		self::assertSame( 1, $computed['inactivePublishers'], 'Only went-quiet completed six empty months during the year.' );
		self::assertSame( 1, $computed['reactivatedPublishers'], 'Only came-back reported after six or more empty months.' );
		self::assertSame( 1, $computed['deafPublishers'] );
		self::assertSame( 1, $computed['blindPublishers'] );
		self::assertSame( 1, $computed['incarceratedPublishers'] );
		self::assertSame( 54, $computed['totalTerritories'] );
		self::assertSame( 6, $computed['unworkedTerritories'] );
		self::assertSame( 105, $computed['averageMidweekAttendance'] );
		self::assertNull( $computed['averageWeekendAttendance'] );

		// The counts in person and online, once entered, leave every S-10 figure as it is.
		$this->db->attendanceRows[0] += array(
			'in_person_attendance' => 85,
			'online_attendance'    => 15,
		);
		$this->db->attendanceRows[1] += array(
			'in_person_attendance' => 110,
			'online_attendance'    => null,
		);
		self::assertSame( $computed, Analysis_Report::compute( 2026 ) );
	}

	public function test_overrides_replace_calculated_figures_and_save_is_validated(): void {
		$GLOBALS['clm_test_session_token'] = 'analysis-session';
		$this->db->territoryRow            = array(
			'total'    => 40,
			'unworked' => 2,
		);
		$this->db->storedRow = array(
			'service_year'        => 2026,
			'congregation_number' => '12345',
			'congregation_name'   => null,
			'overrides'           => '{"deafPublishers":2}',
			'accept_assistance'   => 'yes',
			'secretary_name'      => 'Brother Example',
			'date_submitted'      => '2026-09-14',
			'updated_at'          => '2026-09-14 10:00:00',
		);

		$report = Analysis_Report::get( 2026 );
		self::assertSame( 0, $report['computed']['deafPublishers'] );
		self::assertSame( 2, $report['values']['deafPublishers'] );
		self::assertSame( 40, $report['values']['totalTerritories'] );
		self::assertSame( '12345', $report['congregationNumber'] );
		self::assertSame( 'yes', $report['acceptAssistance'] );

		$base = array(
			'serviceYear'        => 2026,
			'overrides'          => array( 'activePublishers' => 90, 'blindPublishers' => null ),
			'congregationNumber' => '12345',
			'congregationName'   => 'Northbridge',
			'acceptAssistance'   => 'no',
			'secretaryName'      => 'Brother Example',
			'dateSubmitted'      => '2026-09-15',
		);
		foreach ( array(
			array( 'overrides' => array( 'notAFigure' => 1 ) ),
			array( 'acceptAssistance' => 'maybe' ),
			array( 'overrides' => array( 'activePublishers' => -1 ) ),
			array( 'dateSubmitted' => '15/09/2026' ),
		) as $bad ) {
			try {
				Analysis_Report::save( array_merge( $base, $bad ) );
				self::fail( 'Accepted ' . wp_json_encode( $bad ) );
			} catch ( Domain_Error $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
		self::assertSame( array(), $this->db->writes );

		Analysis_Report::save( $base );
		self::assertSame( 'update', $this->db->writes[0]['op'] );
		self::assertSame( '{"activePublishers":90}', $this->db->writes[0]['data']['overrides'] );
		self::assertSame( 'no', $this->db->writes[0]['data']['accept_assistance'] );
		self::assertSame( '2026-09-15', $this->db->writes[0]['data']['date_submitted'] );
	}

	public function test_report_requires_congregation_wide_record_access(): void {
		$userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User( $userId, array( Capabilities::ROLE_SECRETARY ), array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_GROUP_MEMBERS => true ) );
		$GLOBALS['clm_test_current_user_id'] = $userId;

		$this->expectException( Domain_Error::class );
		Analysis_Report::get( 2026 );
	}

	public function test_pdf_redraws_the_s10_without_copying_the_instructions(): void {
		$html = Analysis_Report_Export::html(
			array(
				'serviceYear'        => 2026,
				'values'             => array(
					'averageWeekendAttendance' => 128,
					'averageMidweekAttendance' => 104,
					'activePublishers'         => 96,
					'inactivePublishers'       => 3,
					'reactivatedPublishers'    => 1,
					'deafPublishers'           => 0,
					'blindPublishers'          => 1,
					'incarceratedPublishers'   => 0,
					'totalTerritories'         => 54,
					'unworkedTerritories'      => 6,
				),
				'congregationNumber' => '12345',
				'congregationName'   => 'Northbridge <b>',
				'acceptAssistance'   => 'yes',
				'secretaryName'      => 'Brother Example',
				'dateSubmitted'      => '2026-09-14',
			)
		);

		self::assertStringContainsString( 'CONGREGATION ANALYSIS REPORT', $html );
		self::assertStringContainsString( 'Northbridge &lt;b&gt;', $html );
		foreach ( array( 'Weekend Meeting', 'Midweek Meeting', 'Active publishers', 'Inactive publishers', 'Reactivated publishers', 'Deaf publishers', 'Blind publishers', 'Incarcerated publishers', 'Total number of territories', '(Secretary)', '(Date submitted)', '14 September 2026', 'S-10-E' ) as $label ) {
			self::assertStringContainsString( $label, $html );
		}
		self::assertStringContainsString( Form_Pdf::BOX_CHECKED . '</span> Yes', $html );
		self::assertStringContainsString( Form_Pdf::BOX_UNCHECKED . '</span> No', $html );
		self::assertStringContainsString( '<td class="value">96</td>', $html );
		self::assertStringNotContainsString( 'submitted on JW Hub by', $html );
		self::assertStringNotContainsString( 'Preaching Needs Desk', $html );
		self::assertStringStartsWith( '%PDF-', Form_Pdf::render( $html ) );
	}

	public function test_route_export_and_client_contracts(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame( 'analysis-report', $types['analysis-report-pdf']['dataset'] );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/analysis-report', 'PUT', 'clm_manage_group_members'", $routes );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "tab('analysis', 'Analysis report (S-10)')", $source );
		self::assertStringContainsString( "if (recordsView === 'analysis' && config.canManageCongregationRecords === true) return renderAnalysisReport();", $source );
		self::assertStringContainsString( "type: 'analysis-report-pdf'", $source );
		self::assertStringContainsString( "overrides[key] = raw === '' ? null : Number(raw);", $source );
	}

	/**
	 * @param array<string,bool> $flags
	 * @return array<string,mixed>
	 */
	private static function payload( string $id, array $flags ): array {
		return array(
			'id'                        => $id,
			'group_id'                  => 3,
			'private_payload_encrypted' => Security::encrypt_json( array( 'notes' => '', 'awayPeriods' => array() ) + $flags, 'participant.private', $id, 3 ),
		);
	}

	/** @return array<string,mixed> */
	private static function attendance( string $kind, string $week, string $date, int $count ): array {
		return array(
			'id'           => $kind . $week,
			'meeting_kind' => $kind,
			'week_start'   => $week,
			'meeting_date' => $date,
			'attendance'   => $count,
			'skipped'      => 0,
			'skip_reason'  => null,
		);
	}
}
