<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Territory_Record_Export;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Territory_Assignment_Record;
use PHPUnit\Framework\TestCase;

/** wpdb double for S-13 territory and assignment reads. */
final class TerritoryAssignmentRecordWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	/** @var list<int> */
	public array $activeGroups = array( 3 );
	/** @var list<array<string,mixed>> */
	public array $territories = array();
	/** @var list<array<string,mixed>> */
	public array $assignments = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $reads = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 's13_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array( 'query' => $token, 'args' => array() );
		$haystack = $prepared['query'] . ' ' . implode( ' ', array_map( 'strval', $prepared['args'] ) );
		return str_contains( $haystack, 'overseer_groups' ) ? array( 3 ) : $this->activeGroups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared      = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$this->reads[] = $prepared;
		if ( str_contains( $prepared['query'], 'last_completed' ) ) {
			return $this->territories;
		}
		if ( str_contains( (string) ( $prepared['args'][0] ?? '' ), 'territory_assignments' ) ) {
			return $this->assignments;
		}
		return array();
	}

	public function get_var( string $token ): mixed {
		unset( $token );
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}
}

final class TerritoryAssignmentRecordTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private string $originalNow;
	private TerritoryAssignmentRecordWpdb $db;
	private static int $nextUserId = 986800;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalSsl       = $GLOBALS['clm_test_ssl'] ?? null;
		$this->originalNow       = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_ssl'] = true;
		$this->db                = new TerritoryAssignmentRecordWpdb();
		$GLOBALS['wpdb']         = $this->db;
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_TERRITORIES => true ) );
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	public function test_service_year_follows_the_territory_start_month(): void {
		self::assertSame( array( 'start' => '2025-09-01', 'end' => '2026-08-31' ), Territory_Assignment_Record::range( 2026 ) );
		$GLOBALS['clm_test_now'] = '2026-08-31 12:00:00';
		self::assertSame( 2026, Territory_Assignment_Record::current_service_year() );
		$GLOBALS['clm_test_now'] = '2026-09-01 12:00:00';
		self::assertSame( 2027, Territory_Assignment_Record::current_service_year() );
	}

	public function test_record_groups_assignments_under_each_territory(): void {
		$this->db->territories = array(
			array( 'id' => 't1', 'number' => '1', 'locality' => 'North', 'last_completed' => '2025-06-14' ),
			array( 'id' => 't2', 'number' => '2', 'locality' => '', 'last_completed' => null ),
		);
		$this->db->assignments = array(
			array( 'id' => 'a1', 'territory_id' => 't1', 'assignee_type' => 'overseer', 'overseer_name' => 'Brother Smith', 'date_assigned' => '2025-09-03', 'date_completed' => '2025-10-01', 'allocation_purpose' => 'field_service' ),
			array( 'id' => 'a2', 'territory_id' => 't1', 'assignee_type' => 'circuit_overseer', 'overseer_name' => '', 'date_assigned' => '2025-10-05', 'date_completed' => null, 'allocation_purpose' => 'memorial_campaign' ),
		);

		$record = Territory_Assignment_Record::get( 2026 );

		self::assertSame( '2025-09-01', $record['start'] );
		self::assertCount( 2, $record['territories'] );
		self::assertSame( 1, $record['territories'][0]['number'] );
		self::assertSame( '2025-06-14', $record['territories'][0]['lastDateCompleted'] );
		self::assertCount( 2, $record['territories'][0]['assignments'] );
		self::assertSame( 'Brother Smith', $record['territories'][0]['assignments'][0]['assignedTo'] );
		self::assertNull( $record['territories'][0]['assignments'][1]['assignedTo'] );
		self::assertTrue( $record['territories'][0]['assignments'][1]['campaign'] );
		self::assertNull( $record['territories'][1]['locality'] );
		self::assertSame( array(), $record['territories'][1]['assignments'] );
		$assignmentRead = $this->db->reads[1];
		self::assertStringContainsString( 'date_assigned <= %s AND (date_completed IS NULL OR date_completed >= %s)', $assignmentRead['query'] );
		self::assertSame( array( '2026-08-31', '2025-09-01' ), array_slice( $assignmentRead['args'], 1, 2 ) );
	}

	public function test_record_requires_congregation_wide_territory_management(): void {
		$this->db->activeGroups = array( 3, 4 );
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_TERRITORIES => true ) );
		try {
			Territory_Assignment_Record::get( 2026 );
			self::fail( 'The S-13 opened without access to every active group.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertInstanceOf( WP_Error::class, Territory_Assignment_Record::screen_permission() );

		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_GROUP_MEMBERS => true ) );
		$this->expectException( Domain_Error::class );
		Territory_Assignment_Record::get( 2026 );
	}

	public function test_pdf_redraws_the_s13_with_continuation_rows(): void {
		$assignments = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$assignments[] = array( 'assigneeType' => 'overseer', 'assignedTo' => 'Brother ' . $i, 'dateAssigned' => sprintf( '2025-%02d-03', 9 + $i ), 'dateCompleted' => null, 'campaign' => false );
		}
		$html = Territory_Record_Export::html(
			array(
				'serviceYear' => 2026,
				'territories' => array(
					array( 'number' => 7, 'locality' => null, 'lastDateCompleted' => '2025-06-14', 'assignments' => $assignments ),
					array( 'number' => 8, 'locality' => null, 'lastDateCompleted' => null, 'assignments' => array( array( 'assigneeType' => 'circuit_overseer', 'assignedTo' => null, 'dateAssigned' => '2025-09-10', 'dateCompleted' => '2025-09-20', 'campaign' => true ) ) ),
				),
			)
		);

		self::assertStringContainsString( 'TERRITORY ASSIGNMENT RECORD', $html );
		self::assertStringContainsString( 'Service Year: <span>2026</span>', $html );
		self::assertSame( 4, substr_count( $html, '>Assigned to</th>' ) );
		self::assertStringContainsString( '>7 (cont.)<', $html );
		self::assertStringContainsString( '14 Jun 25', $html );
		self::assertStringContainsString( 'Brother 4', $html );
		self::assertStringContainsString( '[Campaign] Circuit overseer', $html );
		self::assertStringContainsString( '20 Sep 25', $html );
		self::assertStringContainsString( 'S-13-E', $html );
		self::assertStringStartsWith( '%PDF-', Form_Pdf::render( $html ) );
	}

	public function test_screen_route_and_export_contracts(): void {
		$modules = ( new ReflectionClass( Admin::class ) )->getConstant( 'MODULES' );
		self::assertSame( 'Territory Record (S-13)', $modules['territory-record']['title'] );
		self::assertSame( Capabilities::MANAGE_TERRITORIES, $modules['territory-record']['capability'] );
		self::assertSame( array( Territory_Assignment_Record::class, 'screen_permission' ), $modules['territory-record']['permission'] );

		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame(
			array(
				'dataset'    => 'territory-record',
				'format'     => 'pdf',
				'capability' => 'clm_manage_territories',
				'period'     => false,
			),
			$types['territory-record-pdf']
		);

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/territory-record', 'GET', 'clm_manage_territories'", $routes );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "'territory-record': renderTerritoryRecord", $source );
		self::assertStringContainsString( "type: 'territory-record-pdf'", $source );
		self::assertStringContainsString( 'assignment.campaign ? `[Campaign] ${name}` : name', $source, 'The screen and the PDF label campaign assignments alike.' );
		$domain = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Territory_Assignment_Record.php' );
		self::assertStringContainsString( "AND territory_id IN (SELECT id FROM %i WHERE status = \\'active\\' AND is_exception = 0)", $domain, 'Only listed territories count toward the assignment cap.' );
	}

	/**
	 * @param array<string,bool> $caps
	 */
	private function signIn( array $caps ): void {
		$userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User( $userId, array( Capabilities::ROLE_SERVICE_OVERSEER ), $caps );
		$GLOBALS['clm_test_current_user_id']  = $userId;
		Access::refresh_user_groups( $userId );
	}
}
