<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Branch_Report;
use CLM\OverseerSuite\Domain\Congregation_Statistics;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Publisher_Records;
use PHPUnit\Framework\TestCase;

/** wpdb double for statistics reads. */
final class CongregationStatisticsWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<int> */
	public array $userGroups = array( 3 );
	/** @var list<int> */
	public array $activeGroups = array( 3 );
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $reports = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'statistics_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$haystack = $prepared['query'] . ' ' . implode( ' ', array_map( 'strval', $prepared['args'] ) );
		return str_contains( $haystack, 'overseer_groups' ) ? $this->userGroups : $this->activeGroups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		$table = (string) $prepared['args'][0];
		if ( str_contains( $table, 'participants' ) ) {
			return $this->participants;
		}
		$index = static fn( array $row ): int => (int) $row['year'] * 12 + (int) $row['month'] - 1;
		if ( str_contains( $prepared['query'], 'MAX(' ) ) {
			$last = array();
			foreach ( $this->reports as $row ) {
				if ( 1 === $row['ministry'] && $index( $row ) <= $prepared['args'][1] ) {
					$last[ $row['participant_id'] ] = max( $last[ $row['participant_id'] ] ?? 0, $index( $row ) );
				}
			}
			return array_map( static fn( string $id, int $value ): array => array( 'participant_id' => $id, 'last_index' => $value ), array_keys( $last ), $last );
		}
		[ , $from, $to ] = $prepared['args'];
		return array_values( array_filter( $this->reports, static fn( array $row ): bool => $index( $row ) >= $from && $index( $row ) <= $to ) );
	}

	public function get_var( string $token ): mixed {
		unset( $token );
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
		}
		return 1;
	}
}

final class CongregationStatisticsTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;
	private string $originalTimezone;
	private mixed $originalSsl;
	private string $originalSession;
	private CongregationStatisticsWpdb $db;
	private static int $nextUserId = 988400;

	protected function setUp(): void {
		$this->originalWpdb           = $GLOBALS['wpdb'];
		$this->originalNow            = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone       = (string) $GLOBALS['clm_test_timezone'];
		$this->originalSsl            = $GLOBALS['clm_test_ssl'] ?? null;
		$this->originalSession        = (string) ( $GLOBALS['clm_test_session_token'] ?? '' );
		$GLOBALS['clm_test_ssl']      = true;
		$GLOBALS['clm_test_session_token'] = 'statistics-session';
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now']      = '2030-03-15 10:00:00';
		$this->db                     = new CongregationStatisticsWpdb();
		$GLOBALS['wpdb']              = $this->db;
		$this->db->participants       = array(
			self::person( 'reg', 'Ruth', 'Ndlovu', 'regular' ),
			self::person( 'aux', 'Ayanda', 'Zulu' ),
			self::person( 'quiet', 'Quinn', 'Mokoena' ),
			self::person( 'new', 'Neo', 'Khumalo', 'none', '2030-01-10' ),
			self::person( 'left', 'Lerato', 'Dube', 'special', null, '2030-01-31' ),
			array_replace( self::person( 'off', 'Off', 'Line' ), array( 'active' => 0 ) ),
			self::person( 'ghost', 'Gail', 'Hlongwane' ),
		);
		$reports = array();
		foreach ( array( array( 9, 2029 ), array( 10, 2029 ), array( 11, 2029 ), array( 12, 2029 ), array( 1, 2030 ), array( 2, 2030 ) ) as [ $month, $year ] ) {
			$reports[] = self::report( 'reg', $month, $year, 2 === $month ? '60.00' : '50.00', 0, 1 );
			if ( 11 !== $month ) {
				$reports[] = self::report( 'aux', $month, $year, 10 === $month ? '30.00' : null, 10 === $month ? 1 : 0 );
			}
		}
		$reports[]           = self::report( 'quiet', 1, 2029, null, 0 );
		$reports[]           = self::report( 'new', 1, 2030, null, 0 );
		$reports[]           = self::report( 'new', 2, 2030, null, 0 );
		$reports[]           = self::report( 'left', 9, 2029, '100.00', 0, 3 );
		$reports[]           = array_replace( self::report( 'quiet', 9, 2029, null, 0 ), array( 'ministry' => 0 ) );
		$this->db->reports   = $reports;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_timezone']        = $this->originalTimezone;
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['clm_test_session_token']   = $this->originalSession;
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	public function test_monthly_totals_tell_pioneer_months_from_auxiliary_months(): void {
		$stats = Congregation_Statistics::compute( 2030, current_datetime() );

		self::assertSame( array( 'month' => 2, 'year' => 2030 ), $stats['asOf'], 'The current month is still reporting.' );
		$september = $stats['months'][0];
		self::assertSame( array( 'month' => 9, 'year' => 2029 ), array( 'month' => $september['month'], 'year' => $september['year'] ) );
		self::assertSame( 3, $september['publishers'], 'Departed publishers still count in past months; a report without ministry does not.' );
		self::assertSame( 2, $september['pioneers'] );
		self::assertSame( 150.0, $september['pioneerHours'] );
		self::assertSame( 4, $september['bibleStudies'] );
		$october = $stats['months'][1];
		self::assertSame( 1, $october['auxiliaryPioneers'] );
		self::assertSame( 30.0, $october['auxiliaryHours'] );
		self::assertSame( 1, $october['pioneers'] );
		self::assertSame( 0, $stats['months'][11]['publishers'] );
	}

	public function test_pioneer_progress_lists_current_pioneers_with_months_left(): void {
		$stats = Congregation_Statistics::compute( 2030, current_datetime() );

		self::assertSame( array( 'reg' ), array_column( $stats['pioneers'], 'id' ), 'Departed pioneers are left out.' );
		$ruth = $stats['pioneers'][0];
		self::assertSame( 'regular', $ruth['status'] );
		self::assertSame( 310.0, $ruth['totalHours'] );
		self::assertSame( 6, $ruth['monthsReported'] );
		self::assertSame( 51.7, $ruth['averageHours'] );
		self::assertSame( 6, $ruth['monthsRemaining'] );
		self::assertSame( array( 50.0, 50.0, 50.0, 50.0, 50.0, 60.0, null, null, null, null, null, null ), $ruth['hours'] );

		self::assertSame( array( 'aux' ), array_column( $stats['auxiliary'], 'id' ) );
		self::assertSame( array( array( 'month' => 10, 'year' => 2029 ) ), $stats['auxiliary'][0]['months'] );
		self::assertSame( 30.0, $stats['auxiliary'][0]['totalHours'] );
	}

	public function test_credit_hours_stand_beside_the_hours(): void {
		$this->db->reports = array(
			array_replace( self::report( 'reg', 9, 2029, '50', 0 ), array( 'credit_hours' => '12.50' ) ),
			array_replace( self::report( 'reg', 10, 2029, null, 0 ), array( 'credit_hours' => '5.00', 'ministry' => 0 ) ),
		);
		$stats = Congregation_Statistics::compute( 2030, current_datetime() );

		self::assertSame( array( 50.0, 12.5 ), array( $stats['months'][0]['pioneerHours'], $stats['months'][0]['creditHours'] ) );
		self::assertSame( array( 0, 5.0 ), array( $stats['months'][1]['publishers'], $stats['months'][1]['creditHours'] ), 'A month of credit alone still counts its credit.' );
		$ruth = $stats['pioneers'][0];
		self::assertSame( array( 50.0, 17.5, 1, 50.0 ), array( $ruth['totalHours'], $ruth['totalCreditHours'], $ruth['monthsReported'], $ruth['averageHours'] ) );
		self::assertSame( array( 12.5, 5.0, null ), array_slice( $ruth['creditHours'], 0, 3 ) );
	}

	public function test_activity_uses_the_last_six_completed_months_since_joining(): void {
		$activity = Congregation_Statistics::compute( 2030, current_datetime() )['activity'];

		self::assertSame( array( 'month' => 9, 'year' => 2029 ), $activity['from'] );
		self::assertSame( array( 'month' => 2, 'year' => 2030 ), $activity['to'] );
		self::assertSame( 2, $activity['regular'], 'Ruth, and Neo who joined in January and shared since.' );
		self::assertSame( array( 'aux' ), array_column( $activity['irregular'], 'id' ) );
		self::assertSame( 5, $activity['irregular'][0]['monthsShared'] );
		self::assertSame( 6, $activity['irregular'][0]['monthsExpected'] );
		self::assertSame( array( 'quiet' ), array_column( $activity['inactive'], 'id' ) );
		self::assertSame( array( 'ghost' ), array_column( $activity['never'], 'id' ), 'Someone who never reported is not called inactive.' );
		self::assertSame( array( 'month' => 1, 'year' => 2029 ), $activity['inactive'][0]['lastShared'], 'The last report is found even before the six months.' );
	}

	public function test_a_future_service_year_has_no_activity_yet(): void {
		$stats = Congregation_Statistics::compute( 2031, current_datetime() );

		self::assertNull( $stats['asOf'] );
		self::assertNull( $stats['activity'] );
		self::assertSame( 12, $stats['pioneers'][0]['monthsRemaining'] );
	}

	public function test_statistics_need_congregation_wide_record_access_and_are_audited(): void {
		$this->signIn();
		$stats = Congregation_Statistics::get( 2030 );
		self::assertSame( 2030, $stats['serviceYear'] );
		self::assertSame( array( 'statistics.view' ), array_column( $this->db->auditRows, 'action_name' ) );

		$this->db->activeGroups = array( 3, 4 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		try {
			Congregation_Statistics::get( 2030 );
			self::fail( 'A group-scoped overseer read congregation statistics.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'congregation_scope_required', $error->error_code() );
		}

		$this->db->activeGroups = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$GLOBALS['clm_test_ssl'] = false;
		try {
			Congregation_Statistics::get( 2030 );
			self::fail( 'Statistics were read without HTTPS.' );
		} catch ( \Throwable $error ) {
			self::assertStringContainsString( 'HTTPS', $error->getMessage() );
		}
	}

	/** The Service Overseer reads the page for every group; it is written to the audit log as anyone's. */
	public function test_the_service_overseer_reads_the_statistics_and_no_other_record(): void {
		$this->signIn( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults() );
		self::assertSame( 2030, Congregation_Statistics::get( 2030 )['serviceYear'] );
		self::assertSame( array( 'statistics.view' ), array_column( $this->db->auditRows, 'action_name' ) );
		self::assertTrue( Congregation_Statistics::screen_permission() );
		$this->assertRefused( static fn() => Branch_Report::get( 2, 2030 ), 'forbidden', 'the branch report' );
		$this->assertRefused( static fn() => Publisher_Records::list( 2030 ), 'forbidden', 'the publisher records' );
		self::assertInstanceOf( WP_Error::class, Publisher_Records::records_permission() );

		// Not while one active group is missing.
		$this->db->activeGroups = array( 3, 4 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->assertRefused( static fn() => Congregation_Statistics::get( 2030 ), 'congregation_scope_required', 'a missing group' );
		self::assertInstanceOf( WP_Error::class, Congregation_Statistics::screen_permission() );
	}

	/** A group overseer who looks after every group has the same groups, and still not this page. */
	public function test_a_group_overseer_is_refused_even_with_every_group(): void {
		$this->signIn( Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults() );
		$this->assertRefused( static fn() => Congregation_Statistics::get( 2030 ), 'congregation_scope_required', 'a group overseer' );
		self::assertInstanceOf( WP_Error::class, Congregation_Statistics::screen_permission() );

		// Nor an account with a Service Overseer's role and other rights than that role has.
		$this->signIn( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::overseer_defaults() );
		$this->assertRefused( static fn() => Congregation_Statistics::get( 2030 ), 'congregation_scope_required', 'an altered account' );
		self::assertSame( array(), $this->db->auditRows );
	}

	public function test_the_coordinator_and_the_secretary_share_the_statistics_hub_tab(): void {
		foreach ( array(
			Capabilities::ROLE_COORDINATOR => Capabilities::coordinator_defaults(),
			Capabilities::ROLE_SECRETARY   => Capabilities::secretary_defaults(),
		) as $role => $capabilities ) {
			$this->db->activeGroups = array( 3 );
			$this->signIn( $role, $capabilities );
			self::assertSame( 2030, Congregation_Statistics::get( 2030 )['serviceYear'], $role );
			self::assertTrue( Publisher_Records::records_permission(), $role );
			self::assertTrue( Congregation_Statistics::screen_permission(), 'Top-level Statistics tab for the ' . $role );

			// Not while one active group is missing.
			$this->db->activeGroups = array( 3, 4 );
			Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
			self::assertInstanceOf( WP_Error::class, Congregation_Statistics::screen_permission(), 'Refused without every active group for ' . $role );
		}
	}

	private function assertRefused( callable $read, string $code, string $who ): void {
		try {
			$read();
		} catch ( Domain_Error $error ) {
			self::assertSame( array( $code, 403 ), array( $error->error_code(), $error->status() ), $who );
			return;
		}
		self::fail( 'Not refused: ' . $who );
	}

	public function test_route_and_screen_contract(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/statistics', 'GET', 'clm_manage_field_service'", $routes );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringNotContainsString( "tab('statistics', 'Statistics')", $source );
		self::assertStringNotContainsString( "recordsView === 'statistics'", $source );
		self::assertStringNotContainsString( "recordsTabs('statistics')", $source );
		self::assertStringContainsString( 'statistics: renderStatistics', $source, 'Top-level Statistics hub tab.' );
		self::assertStringContainsString( "field('Regular pioneer goal for the year (hours)', goalInput)", $source );
		self::assertStringContainsString( 'pioneerGoal = value;
					preserveFocusAcrossRedraw(mount, render);', $source, 'Changing the goal recalculates without another audited read.' );
	}

	/** @param list<string>|null $capabilities */
	private function signIn( string $role = Capabilities::ROLE_SECRETARY, ?array $capabilities = null ): void {
		$userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( $role ),
			array_merge(
				array_fill_keys( Capabilities::all(), false ),
				array_fill_keys(
					$capabilities ?? array(
						Capabilities::ACCESS_CONSOLE,
						Capabilities::VIEW_GROUP_MEMBERS,
						Capabilities::MANAGE_GROUP_MEMBERS,
						Capabilities::MANAGE_FIELD_SERVICE,
					),
					true
				)
			)
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
	}

	/** @return array<string,mixed> */
	private static function person( string $id, string $first, string $last, string $pioneer = 'none', ?string $join = null, ?string $leave = null ): array {
		return array(
			'id'                      => $id,
			'group_id'                => 3,
			'first_name'              => $first,
			'last_name'               => $last,
			'active'                  => 1,
			'join_date'               => $join,
			'leave_date'              => $leave,
			'pioneer_status'          => $pioneer,
			'is_continuous_auxiliary' => 0,
		);
	}

	/** @return array<string,mixed> */
	private static function report( string $id, int $month, int $year, ?string $hours, int $aux, int $studies = 0 ): array {
		return array(
			'participant_id' => $id,
			'year'           => $year,
			'month'          => $month,
			'ministry'       => 1,
			'bible_studies'  => $studies,
			'hours'          => $hours,
			'pioneer_aux'    => $aux,
		);
	}
}
