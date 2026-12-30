<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MeetingsWpdb.php';

/**
 * When each publisher was last visited: what counts as a visit, who is due,
 * who is listed, and what an elder is never told.
 */
final class ShepherdingOverviewTest extends TestCase {
	private const COORDINATOR = 801;
	private const SECRETARY   = 802;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MeetingsWpdb $db;
	private int $calls = 0;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalNow       = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers     = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_now'] = '2027-01-11 09:00:00';
		$this->db                = new MeetingsWpdb();
		$this->db->groups        = array(
			1 => MeetingsWpdb::group( 1, 'Group 1' ),
			2 => MeetingsWpdb::group( 2, 'Group 2' ),
		);
		$this->db->participants  = array(
			'participant-elder-1'     => MeetingsWpdb::person( 'participant-elder-1', 'Alan', 'Elder', 1, array( 'is_elder' => 1 ) ),
			'participant-household-7' => MeetingsWpdb::person( 'participant-household-7', 'Sam', 'Publisher', 1 ),
			'participant-household-8' => MeetingsWpdb::person( 'participant-household-8', 'Eve', 'Publisher', 2, array( 'gender' => 'F' ) ),
			'participant-household-9' => MeetingsWpdb::person( 'participant-household-9', 'Dora', 'Publisher', 1, array( 'gender' => 'F' ) ),
		);
		$this->db->userGroups    = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SECRETARY   => array( 1, 2 ),
		);
		$GLOBALS['wpdb']         = $this->db;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_users'][ self::COORDINATOR ] = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]   = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$this->signIn( self::COORDINATOR );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
	}

	public function test_the_answer_and_routes_match_the_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-shepherding-overview-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$this->call( '2026-01-10', 'completed', array( 'participant-household-9' ) );
		$this->call( '2026-01-11', 'completed', array( 'participant-household-8' ) );
		$this->call( '2027-01-14', 'planned', array( 'participant-household-9' ) );
		$this->call( null, 'planned', array( 'participant-household-9', 'participant-household-7' ) );
		$audit = $this->db->audit;
		self::assertSame( $fixture['overview'], Shepherding_Calls::overview() );
		self::assertSame( $audit, $this->db->audit, 'Reading it is not audited, as reading the calls is not.' );

		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertSame( '/clm-mobile/v1/shepherding-calls/overview', $fixture['routes']['overview']['path'] );
		self::assertSame( '/clm/v1/shepherding-calls/overview', $fixture['routes']['browserOverview']['path'] );
		self::assertStringContainsString( "'/shepherding-calls/overview',\n\t\t\t'GET',\n\t\t\tarray( '" . implode( "', '", $fixture['routes']['overview']['scopes'] ) . "' )", $mobile );
		$head = "'/shepherding-calls/overview',\n\t\t\t'GET',\n\t\t\tCapabilities::MANAGE_SHEPHERDING";
		self::assertStringContainsString( $head, $routes );
		self::assertStringContainsString( 'Security::require_browser_session();', substr( $routes, (int) strpos( $routes, $head ), 300 ) );

		// Skipping: the same scopes and the same capability, and no other key.
		$skip = $fixture['routes']['skip'];
		$path = str_replace( '{id}', '(?P<id>[A-Za-z0-9_-]{1,64})', $skip['path'] );
		$head = "'" . substr( $path, strlen( '/clm-mobile/v1' ) ) . "',\n\t\t\t'PUT',\n\t\t\tarray( '" . implode( "', '", $skip['scopes'] ) . "' )";
		self::assertStringContainsString( $head, $mobile );
		self::assertStringContainsString( "array( '" . implode( "', '", $skip['bodyKeys'] ) . "' )", substr( $mobile, (int) strpos( $mobile, $head ), 400 ) );
		self::assertSame( $skip['bodyKeys'], Shepherding_Calls::SKIP_KEYS );
		$head = "'" . substr( $path, strlen( '/clm-mobile/v1' ) ) . "',\n\t\t\t'PUT',\n\t\t\tCapabilities::MANAGE_SHEPHERDING";
		self::assertStringContainsString( $head, $routes );
		self::assertStringContainsString( 'Security::require_browser_session();', substr( $routes, (int) strpos( $routes, $head ), 300 ) );
	}

	public function test_skipping_and_undoing_it_match_the_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-shepherding-overview-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$skip    = $fixture['skip'];
		$this->call( '2026-01-10', 'completed', array( 'participant-household-9' ) );
		$this->call( '2026-01-11', 'completed', array( 'participant-household-8' ) );
		$this->call( '2027-01-14', 'planned', array( 'participant-household-9' ) );
		$this->call( null, 'planned', array( 'participant-household-9', 'participant-household-7' ) );
		$calls  = $this->db->tables['shepherding_calls'];
		$answer = Shepherding_Calls::set_skip( $skip['publisherId'], $skip['request'] );
		self::assertSame( Shepherding_Calls::overview(), $answer );
		self::assertSame( $skip['order'], array_column( $answer['publishers'], 'id' ) );
		$expected = $this->byId( $fixture['overview'] );
		$expected[ $skip['publisherId'] ] = array_replace( $expected[ $skip['publisherId'] ], $skip['publisher'] );
		self::assertEquals( $expected, $this->byId( $answer ), 'Nobody else changes.' );
		self::assertSame( $calls, $this->db->tables['shepherding_calls'], 'A skip never writes a visit.' );
		$row = array_values( $this->db->tables['shepherding_visit_skips'] )[0];
		self::assertSame( array( 'id', 'participant_id', 'skipped_until', 'created_by', 'created_at' ), array_keys( $row ) );
		self::assertSame( self::COORDINATOR, $row['created_by'] );

		self::assertSame( $fixture['overview'], Shepherding_Calls::set_skip( $skip['publisherId'], $skip['undoRequest'] ) );
		self::assertSame( array(), $this->db->tables['shepherding_visit_skips'] );

		// Audited by the row's own id: not who was skipped, nor until when.
		self::assertSame( array( 'shepherding.visit_skip', 'shepherding.visit_skip_undo' ), array_column( $this->db->audit, 'action_name' ) );
		$audit = (string) wp_json_encode( $this->db->audit );
		self::assertStringNotContainsString( $skip['publisherId'], $audit );
		self::assertStringNotContainsString( 'Sam', $audit );
		self::assertStringNotContainsString( '2028-01-11', $audit );
		self::assertSame( array( $row['id'], $row['id'] ), array_column( $this->db->audit, 'object_id' ) );
	}

	public function test_a_skip_ends_the_day_after_its_date_and_a_visit_counts_as_always(): void {
		$id = 'participant-household-7';
		Shepherding_Calls::set_skip( $id, array( 'skip' => true, 'skippedUntil' => '2028-01-11' ) );

		$GLOBALS['clm_test_now'] = '2028-01-11 09:00:00';
		self::assertSame( '2028-01-11', $this->byId( Shepherding_Calls::overview() )[ $id ]['skippedUntil'], 'The last day is still skipped.' );
		Shepherding_Calls::purge_skips();
		self::assertCount( 1, $this->db->tables['shepherding_visit_skips'] );
		$GLOBALS['clm_test_now'] = '2028-01-12 09:00:00';
		$after                   = $this->byId( Shepherding_Calls::overview() )[ $id ];
		self::assertTrue( $after['due'] );
		self::assertNull( $after['skippedUntil'] );
		// Skipped again: the old row makes room.
		$again = Shepherding_Calls::set_skip( $id, array( 'skip' => true, 'skippedUntil' => '2029-01-12' ) );
		self::assertSame( '2029-01-12', $this->byId( $again )[ $id ]['skippedUntil'] );
		self::assertCount( 1, $this->db->tables['shepherding_visit_skips'] );

		// A completed call makes it needless, and the next visit is due 12 months after it.
		$this->call( '2028-01-12', 'completed', array( $id ) );
		$visited = $this->byId( Shepherding_Calls::overview() )[ $id ];
		self::assertSame( array( '2028-01-12', false, null ), array( $visited['lastVisitDate'], $visited['due'], $visited['skippedUntil'] ) );
		$GLOBALS['clm_test_now'] = '2029-01-13 09:00:00';
		self::assertTrue( $this->byId( Shepherding_Calls::overview() )[ $id ]['due'] );
		Shepherding_Calls::purge_skips();
		self::assertSame( array(), $this->db->tables['shepherding_visit_skips'], 'The daily job removes it.' );
	}

	public function test_a_skip_lasts_twelve_calendar_months(): void {
		foreach ( array( '2026-12-25' => '2027-12-25', '2027-12-31' => '2028-12-31', '2028-02-29' => '2029-02-28', '2027-02-28' => '2028-02-28' ) as $today => $until ) {
			$GLOBALS['clm_test_now'] = $today . ' 09:00:00';
			self::assertSame( $until, Shepherding_Calls::overview()['skipUntil'], $today );
		}
	}

	public function test_two_people_at_once_and_a_repeated_request(): void {
		$id   = 'participant-household-7';
		$skip = array( 'skip' => true, 'skippedUntil' => '2028-01-11' );
		$undo = array( 'skip' => false, 'skippedUntil' => '2028-01-11' );
		Shepherding_Calls::set_skip( $id, $skip );
		$rows  = $this->db->tables['shepherding_visit_skips'];
		$audit = $this->db->audit;
		// The other elder did the same, or the answer was lost: nothing changes and nothing is audited.
		self::assertSame( '2028-01-11', $this->byId( Shepherding_Calls::set_skip( $id, $skip ) )[ $id ]['skippedUntil'] );
		self::assertSame( $rows, $this->db->tables['shepherding_visit_skips'] );
		self::assertSame( $audit, $this->db->audit );
		Shepherding_Calls::set_skip( $id, $undo );
		$audit = $this->db->audit;
		self::assertTrue( $this->byId( Shepherding_Calls::set_skip( $id, $undo ) )[ $id ]['due'] );
		self::assertSame( $audit, $this->db->audit );

		// Undoing a skip that is no longer the one shown.
		$GLOBALS['clm_test_now'] = '2027-01-12 09:00:00';
		Shepherding_Calls::set_skip( $id, array( 'skip' => true, 'skippedUntil' => '2028-01-12' ) );
		$this->assertRefused( 'stale_row', static fn() => Shepherding_Calls::set_skip( $id, $undo ) );
		Shepherding_Calls::set_skip( $id, array( 'skip' => false, 'skippedUntil' => '2028-01-12' ) );
		// The day shown is over, or any other day.
		foreach ( array( '2028-01-11', '2028-01-13', '2099-01-01' ) as $until ) {
			$this->assertRefused( 'stale_row', static fn() => Shepherding_Calls::set_skip( $id, array( 'skip' => true, 'skippedUntil' => $until ) ) );
		}
		// Someone recorded a visit while this request waited for its turn.
		$this->db->onLock = fn() => $this->call( '2027-01-11', 'completed', array( $id ) );
		$this->assertRefused( 'stale_row', static fn() => Shepherding_Calls::set_skip( $id, array( 'skip' => true, 'skippedUntil' => '2028-01-12' ) ) );
		self::assertSame( array(), $this->db->tables['shepherding_visit_skips'] );
	}

	public function test_a_skip_that_cannot_be_saved_or_audited_leaves_nothing(): void {
		$skip = array( 'skip' => true, 'skippedUntil' => '2028-01-11' );
		foreach ( array( 'shepherding_visit_skips', 'clm_audit_log' ) as $table ) {
			$this->db->failOn = $table;
			try {
				Shepherding_Calls::set_skip( 'participant-household-7', $skip );
				self::fail( $table );
			} catch ( RuntimeException $error ) {
				self::assertNotInstanceOf( Domain_Error::class, $error, $table );
			}
			$this->db->failOn     = '';
			$this->db->last_error = '';
			self::assertSame( array(), $this->db->tables['shepherding_visit_skips'], $table );
		}
		foreach ( array( array(), array( 'skip' => true ), array( 'skip' => 'yes', 'skippedUntil' => '2028-01-11' ), array( 'skip' => true, 'skippedUntil' => '2028-02-30' ), $skip + array( 'reason' => 'x' ) ) as $input ) {
			try {
				Shepherding_Calls::set_skip( 'participant-household-7', $input );
				self::fail( (string) wp_json_encode( $input ) );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
	}

	public function test_elders_skip_only_whom_they_see_and_all_share_the_answer(): void {
		$this->db->participants['wife'] = MeetingsWpdb::person( 'wife', 'Wilma', 'Elder', 1, array( 'gender' => 'F' ) );
		$this->db->familyMembers        = array(
			'participant-elder-1' => array( 'family_id' => 'family-elder' ),
			'wife'                => array( 'family_id' => 'family-elder' ),
		);
		$skip = array( 'skip' => true, 'skippedUntil' => '2028-01-11' );
		$this->connect( 0, $this->phone( 'participant-elder-1' ) );
		foreach ( array( 'participant-elder-1', 'wife', 'nobody' ) as $id ) {
			$this->assertRefused( 'not_found', static fn() => Mobile::skip_shepherding_visit( $id, $skip ) );
		}
		self::assertSame( array(), $this->db->tables['shepherding_visit_skips'] );
		$answer = Mobile::skip_shepherding_visit( 'participant-household-8', $skip );
		self::assertTrue( $answer['ownFamilyLeftOut'] );
		self::assertSame( '2028-01-11', $this->byId( $answer )['participant-household-8']['skippedUntil'] );
		$row = array_values( $this->db->tables['shepherding_visit_skips'] )[0];
		self::assertNull( $row['created_by'], 'A publisher phone has no account.' );
		self::assertStringContainsString( 'device-participant-elder-1', (string) wp_json_encode( $this->db->audit ) );

		// The Coordinator sees it, and may skip that elder and his family.
		$this->signIn( self::COORDINATOR );
		self::assertSame( '2028-01-11', $this->byId( Shepherding_Calls::overview() )['participant-household-8']['skippedUntil'] );
		Shepherding_Calls::set_skip( 'wife', $skip );

		// Which the elder does not learn.
		$this->connect( 0, $this->phone( 'participant-elder-1' ) );
		$this->assertRefused( 'not_found', static fn() => Mobile::skip_shepherding_visit( 'wife', array( 'skip' => false, 'skippedUntil' => '2028-01-11' ) ) );
		self::assertStringNotContainsString( 'wife', (string) wp_json_encode( Mobile::shepherding_overview() ) );

		// Nobody else, and nobody whose access ended while the request waited.
		$this->db->participants['servant'] = MeetingsWpdb::person( 'servant', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) );
		$this->connect( 0, $this->phone( 'servant' ) );
		$this->assertRefused( 'shepherding_forbidden', static fn() => Mobile::skip_shepherding_visit( 'participant-household-7', $skip ) );
		$this->signIn( self::SECRETARY );
		$this->assertRefused( 'shepherding_forbidden', static fn() => Shepherding_Calls::set_skip( 'participant-household-7', $skip ) );
		$this->connect( 0, $this->phone( 'participant-elder-1' ) );
		$this->db->onLock = function (): void {
			$this->db->participants['participant-elder-1']['is_elder'] = 0;
		};
		$this->assertRefused( 'shepherding_forbidden', static fn() => Mobile::skip_shepherding_visit( 'participant-household-7', $skip ) );
		self::assertCount( 2, $this->db->tables['shepherding_visit_skips'] );
	}

	public function test_a_skip_goes_with_the_publisher_and_by_the_daily_job(): void {
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$jobs         = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( 'Shepherding_Calls::remove_skip( $id );', $participants );
		self::assertStringNotContainsString( "array( 'shepherding_visit_skips'", $participants, 'A skip never keeps a publisher from being deleted.' );
		self::assertStringContainsString( 'Shepherding_Calls::purge_skips();', $jobs );
		self::assertSame( 'wp_clm_shepherding_visit_skips', Installer::table( 'shepherding_visit_skips' ) );
	}

	public function test_only_a_completed_call_with_a_date_up_to_today_counts_as_a_visit(): void {
		$this->call( '2026-06-01', 'completed', array( 'participant-household-8', 'participant-household-7' ) );
		$this->call( '2025-06-01', 'completed', array( 'participant-household-8' ) );
		$this->call( '2026-10-01', 'cancelled', array( 'participant-household-8' ) );
		$this->call( '2026-11-01', 'planned', array( 'participant-household-8' ) );
		$this->call( '2026-12-01', 'postponed', array( 'participant-household-8' ) );
		$this->call( '2027-01-12', 'completed', array( 'participant-household-8' ) );
		$this->call( null, 'postponed', array( 'participant-household-8' ) );
		$people = $this->byId( Shepherding_Calls::overview() );
		foreach ( array( 'participant-household-8', 'participant-household-7' ) as $id ) {
			self::assertSame( '2026-06-01', $people[ $id ]['lastVisitDate'], 'Everyone visited counts, not only the primary publisher.' );
			self::assertFalse( $people[ $id ]['due'] );
			self::assertFalse( $people[ $id ]['visitPlanned'], 'A past, cancelled or postponed call is not a planned visit.' );
		}
		self::assertNull( $people['participant-household-9']['lastVisitDate'] );
		self::assertTrue( $people['participant-household-9']['due'] );

		// A visit today counts today.
		$this->call( '2027-01-11', 'completed', array( 'participant-household-9' ) );
		self::assertSame( '2027-01-11', $this->byId( Shepherding_Calls::overview() )['participant-household-9']['lastVisitDate'] );
	}

	public function test_an_old_call_without_household_rows_counts_for_its_primary_publisher(): void {
		$this->call( '2023-03-05', 'completed', array( 'participant-household-7' ) );
		$this->db->tables['shepherding_call_households'] = array();
		$people = $this->byId( Shepherding_Calls::overview() );
		self::assertSame( '2023-03-05', $people['participant-household-7']['lastVisitDate'], 'Visits older than the listed year are still known.' );
		self::assertTrue( $people['participant-household-7']['due'] );
	}

	/** @return array<string,array{0:string,1:string,2:bool}> */
	public static function due_dates(): array {
		return array(
			'exactly 12 months'             => array( '2026-01-11', '2027-01-11 09:00:00', false ),
			'12 months and a day'           => array( '2026-01-10', '2027-01-11 09:00:00', true ),
			'over the end of a year'        => array( '2025-12-31', '2026-12-31 09:00:00', false ),
			'the day after New Year'        => array( '2025-12-31', '2027-01-01 09:00:00', true ),
			'366 days in a leap year'       => array( '2027-03-01', '2028-03-01 09:00:00', false ),
			'29 February, on 28 February'   => array( '2028-02-29', '2029-02-28 09:00:00', false ),
			'29 February, on 1 March'       => array( '2028-02-29', '2029-03-01 09:00:00', true ),
			'28 February, on 29 February'   => array( '2027-02-28', '2028-02-29 09:00:00', true ),
		);
	}

	#[DataProvider( 'due_dates' )]
	public function test_due_after_twelve_calendar_months( string $last, string $now, bool $due ): void {
		$GLOBALS['clm_test_now'] = $now;
		$this->call( $last, 'completed', array( 'participant-household-8' ) );
		self::assertSame( $due, $this->byId( Shepherding_Calls::overview() )['participant-household-8']['due'] );
	}

	public function test_only_people_in_the_congregation_now_are_listed(): void {
		$this->db->participants['left']     = MeetingsWpdb::person( 'left', 'Lou', 'Gone', 1, array( 'leave_date' => '2027-01-10' ) );
		$this->db->participants['leaving']  = MeetingsWpdb::person( 'leaving', 'Lea', 'Today', 1, array( 'leave_date' => '2027-01-11' ) );
		$this->db->participants['inactive'] = MeetingsWpdb::person( 'inactive', 'Ina', 'Active', 1, array( 'active' => 0 ) );
		$this->call( '2026-06-01', 'completed', array( 'left', 'inactive', 'leaving' ) );
		$ids = array_column( Shepherding_Calls::overview()['publishers'], 'id' );
		self::assertContains( 'leaving', $ids );
		self::assertNotContains( 'left', $ids );
		self::assertNotContains( 'inactive', $ids );
	}

	public function test_an_elder_learns_nothing_about_a_call_that_visits_him_or_his_family(): void {
		$this->db->participants['wife']  = MeetingsWpdb::person( 'wife', 'Wilma', 'Elder', 1, array( 'gender' => 'F' ) );
		$this->db->familyMembers         = array(
			'participant-elder-1'     => array( 'family_id' => 'family-elder' ),
			'wife'                    => array( 'family_id' => 'family-elder' ),
			'participant-household-7' => array( 'family_id' => 'family-other' ),
		);
		// A call that visits him together with someone else, and one that only lists him as primary.
		$this->call( '2026-12-20', 'completed', array( 'participant-household-8', 'participant-elder-1' ) );
		$this->call( '2027-01-20', 'planned', array( 'participant-elder-1', 'participant-household-9' ) );
		$this->call( '2026-05-01', 'completed', array( 'participant-household-7' ) );
		$this->call( '2026-04-01', 'completed', array( 'wife' ) );
		// One that visits his wife together with somebody else is as hidden as one that visits him.
		$this->call( '2026-11-11', 'completed', array( 'participant-household-9', 'wife' ) );

		// The Coordinator sees every call, as in the list.
		$all = $this->byId( Shepherding_Calls::overview() );
		self::assertSame( '2026-12-20', $all['participant-household-8']['lastVisitDate'] );
		self::assertSame( '2026-12-20', $all['participant-elder-1']['lastVisitDate'] );
		self::assertSame( '2027-01-20', $all['participant-household-9']['plannedVisitDate'] );

		$this->db->userLinks[ self::SECRETARY ] = 'participant-elder-1';
		foreach (
			array(
				0               => $this->phone( 'participant-elder-1' ),
				self::SECRETARY => array(
					'id'         => 'device-admin',
					'wp_user_id' => self::SECRETARY,
					'mode'       => 'admin',
					'scopes'     => 'schedule:read',
				),
			) as $user => $phone
		) {
			$this->connect( $user, $phone );
			$answer = Mobile::shepherding_overview();
			$people = $this->byId( $answer );
			self::assertTrue( $answer['ownFamilyLeftOut'] );
			self::assertSame( array( 'participant-household-9', 'participant-household-8', 'participant-household-7' ), array_keys( $people ), 'He and his family are left out.' );
			self::assertNull( $people['participant-household-8']['lastVisitDate'] );
			self::assertFalse( $people['participant-household-9']['visitPlanned'] );
			self::assertSame( '2026-05-01', $people['participant-household-7']['lastVisitDate'] );
			$json = (string) wp_json_encode( $answer );
			self::assertStringNotContainsString( '2026-12-20', $json );
			self::assertStringNotContainsString( '2027-01-20', $json );
			self::assertStringNotContainsString( '2026-04-01', $json );
			self::assertStringNotContainsString( '2026-11-11', $json );
		}

		// Without a family record only he is left out, and the page's sentence has to be true then too.
		$this->db->familyMembers = array();
		$alone                   = Mobile::shepherding_overview();
		self::assertSame( array( 'participant-household-8', 'participant-household-7', 'wife', 'participant-household-9' ), array_keys( $this->byId( $alone ) ) );
		self::assertTrue( $alone['ownFamilyLeftOut'] );
	}

	public function test_only_the_people_who_can_open_the_calls_may_read_it(): void {
		$this->signIn( self::SECRETARY );
		$this->assertRefused( 'shepherding_forbidden', static fn() => Shepherding_Calls::overview() );

		$this->db->participants['servant'] = MeetingsWpdb::person( 'servant', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) );
		$this->connect( 0, $this->phone( 'servant' ) );
		$this->assertRefused( 'shepherding_forbidden', static fn() => Mobile::shepherding_overview() );
		$this->connect( self::SECRETARY, array( 'id' => 'device-admin', 'wp_user_id' => self::SECRETARY, 'mode' => 'admin', 'scopes' => 'schedule:read' ) );
		$this->assertRefused( 'shepherding_forbidden', static fn() => Mobile::shepherding_overview() );

		// An elder whose phone was disconnected, or who stepped down, while the request waited.
		$this->connect( 0, $this->phone( 'participant-elder-1' ) );
		self::assertCount( 4, Mobile::shepherding_overview()['publishers'] );
		$this->db->onLock = function (): void {
			$this->db->participants['participant-elder-1']['is_elder'] = 0;
		};
		$this->assertRefused( 'shepherding_forbidden', static fn() => Mobile::shepherding_overview() );
		$this->db->participants['participant-elder-1']['is_elder'] = 1;
		$this->db->devices['device-participant-elder-1']           = '2027-01-11 08:59:00';
		$this->assertRefused( 'mobile_auth_failed', static fn() => Mobile::shepherding_overview() );
	}

	public function test_one_query_for_the_people_and_one_for_the_visits_and_no_notes(): void {
		foreach ( array( '2026-01-02', '2026-02-02', '2026-03-02' ) as $date ) {
			$this->call( $date, 'completed', array( 'participant-household-7', 'participant-household-8' ) );
		}
		$this->db->queries = array();
		Shepherding_Calls::overview();
		$reads = array_values( array_filter( $this->db->queries, static fn( string $query ): bool => str_contains( $query, 'visit_date' ) || str_contains( $query, 'g.label AS group_label' ) ) );
		self::assertCount( 2, $reads );
		self::assertCount( 1, array_filter( $this->db->queries, static fn( string $query ): bool => str_contains( $query, 'skipped_until' ) ) );
		self::assertStringNotContainsString( 'notes', implode( ' ', $reads ) );
		self::assertStringNotContainsString( 'c.*', implode( ' ', $reads ) );
	}

	/**
	 * Store a call as it is in the database, whatever its age.
	 *
	 * @param list<string> $households Visited publishers, the primary first.
	 */
	private function call( ?string $date, string $status, array $households ): void {
		$id = 'call-' . ++$this->calls;
		$this->db->tables['shepherding_calls'][ $id ] = array(
			'id'                       => $id,
			'visit_date'               => $date,
			'household_participant_id' => $households[0],
			'status'                   => $status,
			'notes_encrypted'          => 'never read',
			'row_version'              => 1,
		);
		foreach ( $households as $participant_id ) {
			$row = $id . '-' . $participant_id;
			$this->db->tables['shepherding_call_households'][ $row ] = array(
				'id'             => $row,
				'call_id'        => $id,
				'participant_id' => $participant_id,
			);
		}
	}

	/**
	 * @param array<string,mixed> $answer
	 * @return array<string,array<string,mixed>>
	 */
	private function byId( array $answer ): array {
		return array_column( $answer['publishers'], null, 'id' );
	}

	/** @return array<string,mixed> */
	private function phone( string $participant_id ): array {
		return array(
			'id'                 => 'device-' . $participant_id,
			'wp_user_id'         => 0,
			'participant_id'     => $participant_id,
			'mode'               => 'participant',
			'scopes'             => 'session:self assignments:self',
			'access_expires_at'  => '2027-01-10T10:00:00Z',
			'refresh_expires_at' => '2027-02-10T10:00:00Z',
		);
	}

	/** @param array<string,mixed> $phone */
	private function connect( int $user_id, array $phone ): void {
		$this->signIn( $user_id );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $phone );
		$this->db->devices[ (string) $phone['id'] ] = null;
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::role_defaults( $role ) as $capability ) {
			$caps[ $capability ] = true;
		}
		return new WP_User( $id, array( $role ), $caps + array( $role => true ) );
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function assertRefused( string $code, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			return;
		}
		self::fail( 'Expected ' . $code );
	}
}
