<?php
/**
 * GET /overview/admin: the numbers on an administrator's Overview and More
 * screens, asked for through the registered route by every kind of account.
 *
 * The counting is SQL, so the statements run on a real (SQLite) database, and
 * the reports are compared with the list the Field service screens count.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestRouteHarness.php';

/** The tables the numbers come from, in a real database. */
final class AdminOverviewWpdb {
	public string $prefix     = 'wp_';
	public string $options    = 'wp_options';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** A table whose reads fail, such as clm_announcements; '' for none. */
	public string $unreadable = '';
	/** @var list<array<string,mixed>> Audit records written. */
	public array $audits = array();
	/** @var list<string> Every statement sent. */
	public array $statements = array();
	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		// wpdb answers with text.
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		foreach (
			array(
				'participants'                   => 'id, group_id, active, join_date, leave_date, first_name, last_name, pioneer_status, is_elder, is_ministerial_servant, is_continuous_auxiliary',
				'groups'                         => 'id, label, active, display_order, deleted_at, merged_into_group_id',
				'user_links'                     => 'wp_user_id, participant_id',
				'field_service_reports'          => 'id, participant_id, group_id, month, year, ministry, bible_studies, hours, credit_hours, pioneer_aux, remarks, private_payload_encrypted, submitted_by_participant_id, created_at, updated_at',
				'auxiliary_pioneer_applications' => 'id, participant_id, month, year, status',
				'meeting_attendance'             => 'meeting_kind, week_start, meeting_date, attendance, in_person_attendance, online_attendance, in_person_participant_id, online_participant_id, skipped, skip_reason',
				'congregation_events'            => 'id, type, label, start_date, end_date, circuit_overseer_name, service_talk_title, closing_song_number, public_talk_title, concluding_talk_title, weekend_closing_song_number, cancels_midweek, cancels_weekend',
				'announcements'                  => 'id, title, body, category, is_pinned, audience_type, audience_group_id, author_user_id, author_participant_id, author_name, created_at, updated_at, expires_at, disabled_at',
				'announcement_proposals'         => 'id, kind, announcement_id, author_participant_id, author_user_id, author_name, title, body, status, created_at, resolved_at',
				'private_media'                  => 'id, owner_id, owner_type, group_id, metadata_encrypted, mime_type, byte_size, status, created_at, deleted_at',
				'settings'                       => 'setting_key, setting_value, is_encrypted',
			) as $table => $columns
		) {
			// Numeric affinity compares a stored number with a number, as MariaDB does; text stays text.
			$this->pdo->exec( "CREATE TABLE wp_clm_$table (" . str_replace( ', ', ' NUMERIC, ', $columns ) . ' NUMERIC)' );
		}
	}

	/** @param array<string,mixed> $row */
	public function add( string $table, array $row ): void {
		$insert = $this->pdo->prepare( "INSERT INTO wp_clm_$table (" . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')' );
		$insert->execute( array_values( $row ) );
	}

	public function run( string $sql ): void {
		$this->pdo->exec( $sql );
	}

	public function prepare( string $query, mixed ...$args ): string {
		return (string) preg_replace_callback(
			'/%[isdf]/',
			function ( array $token ) use ( &$args ): string {
				$value = array_shift( $args );
				return match ( $token[0] ) {
					'%i'    => '`' . $value . '`',
					'%s'    => $this->pdo->quote( (string) $value ),
					'%d'    => (string) (int) $value,
					default => (string) (float) $value,
				};
			},
			$query
		);
	}

	/** @return list<array<string,mixed>>|null */
	private function rows( string $sql ): ?array {
		$this->statements[] = $sql;
		$this->last_error   = '';
		if ( '' !== $this->unreadable && str_contains( $sql, "`wp_{$this->unreadable}`" ) ) {
			$this->last_error = 'The table cannot be read.';
			return null;
		}
		try {
			return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $sql, mixed $output = null ): ?array {
		unset( $output );
		return $this->rows( $sql );
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $sql, mixed $output = null ): ?array {
		unset( $output );
		return $this->rows( $sql )[0] ?? null;
	}

	public function get_var( string $sql ): mixed {
		$row = $this->rows( $sql )[0] ?? array();
		return array() === $row ? null : reset( $row );
	}

	/** @return list<mixed> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): mixed => reset( $row ), $this->rows( $sql ) ?? array() );
	}

	public function query( string $sql ): int {
		$this->statements[] = $sql;
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $format );
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audits[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int {
		unset( $table, $data, $where, $format, $where_format );
		return 1;
	}
}

final class AdminOverviewMobileTest extends TestCase {
	private const ROUTE       = '/clm-mobile/v1/overview/admin';
	private const COORDINATOR = 978101;
	private const SECRETARY   = 978102;
	private const SERVICE     = 978103;
	private const OVERSEER    = 978104;
	private const ROLES       = array(
		self::COORDINATOR => Capabilities::ROLE_COORDINATOR,
		self::SECRETARY   => Capabilities::ROLE_SECRETARY,
		self::SERVICE     => Capabilities::ROLE_SERVICE_OVERSEER,
		self::OVERSEER    => Capabilities::ROLE_GROUP_OVERSEER,
	);

	/** @var array<string,array{bool,mixed}> */
	private array $globals = array();
	private mixed $previousWpdb;
	private AdminOverviewWpdb $tables;
	private SignedDeviceWpdb $db;
	/** @var list<string> Internal errors noted. */
	private array $errors = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
			self::markTestSkipped( 'PDO SQLite is required to run the counting statements.' );
		}
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		foreach ( array( 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_now', 'clm_test_timezone', 'clm_test_registered_rest_routes', 'clm_test_congregation_profile', 'clm_test_session_token', 'clm_test_actions' ) as $name ) {
			$this->globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_timezone']        = 'Africa/Johannesburg';
		// Tuesday 8 January 2030: December's reports are due.
		$GLOBALS['clm_test_now'] = '2030-01-08 10:00:00';
		$_SERVER['REMOTE_ADDR']  = '192.0.2.92';
		foreach ( self::ROLES as $user_id => $role ) {
			$caps = array( $role => true );
			foreach ( Capabilities::all() as $capability ) {
				$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
			}
			$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), $caps );
		}
		add_action(
			'clm_overseer_internal_error',
			function ( string $where, string $what ): void {
				$this->errors[] = "$where:$what";
			},
			10,
			2
		);
		$this->congregation();
		$this->forget_request();
		RestRouteHarness::register();
	}

	protected function tearDown(): void {
		$this->forget_request();
		$GLOBALS['wpdb'] = $this->previousWpdb ?? null;
		foreach ( $this->globals as $name => [ $had, $value ] ) {
			if ( $had ) {
				$GLOBALS[ $name ] = $value;
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	private function forget_request(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), self::ROLES ) );
		Special_Assignments::clear_cache();
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	/**
	 * Two groups with 79 active publishers for December, 61 of whose reports
	 * are in; 12 and 9 of them are Group 1's. Around them, everybody who must
	 * not be counted.
	 */
	private function congregation(): void {
		$this->tables           = new AdminOverviewWpdb();
		$this->db               = new SignedDeviceWpdb( $this->tables );
		$this->db->activeGroups = array( 1, 2 );
		$this->db->userGroups   = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SECRETARY   => array( 1, 2 ),
			self::SERVICE     => array( 1, 2 ),
			self::OVERSEER    => array( 1 ),
		);
		$GLOBALS['wpdb']        = $this->db;
		foreach ( array( 1, 2 ) as $group_id ) {
			$this->tables->add( 'groups', array( 'id' => $group_id, 'label' => 'Group ' . $group_id, 'active' => 1 ) );
		}

		$this->publisher( 'p-ada', 1, true );
		$this->publisher( 'p-ben', 1, false );
		// Left in the middle of the month: December's report is still wanted.
		$this->publisher( 'p-dan', 1, false, array( 'leave_date' => '2029-12-15' ) );
		// Reported in Group 1, then moved to Group 2: the report stays Group 1's.
		$this->publisher( 'p-hana', 2, true, array(), 1 );
		// Not counted: came after the month, left before it, inactive with and without a report.
		$this->publisher( 'p-cleo', 1, false, array( 'join_date' => '2030-01-05' ) );
		$this->publisher( 'p-eve', 1, false, array( 'leave_date' => '2029-11-30' ) );
		$this->publisher( 'p-gil', 1, true, array( 'active' => 0 ) );
		$this->publisher( 'p-finn', 1, false, array( 'active' => 0 ) );
		// November's report is not December's.
		$this->report( 'p-ben', 1, 11 );
		for ( $number = 1; $number <= 8; ++$number ) {
			$this->publisher( 'p-one-' . $number, 1, $number <= 7 );
		}
		for ( $number = 1; $number <= 67; ++$number ) {
			$this->publisher( 'p-two-' . $number, 2, $number <= 52 );
		}

		// The meetings of December and January's first: Thursdays and Sundays, all counted but the last Sunday.
		foreach (
			array(
				'weekend 2029-11-26' => 120,
				'midweek 2029-12-03' => 90,
				'weekend 2029-12-03' => 121,
				'midweek 2029-12-17' => 91,
				'weekend 2029-12-17' => 122,
				'midweek 2029-12-24' => null,
				'weekend 2029-12-24' => 118,
				'midweek 2029-12-31' => 88,
			) as $meeting => $count
		) {
			[ $kind, $week ] = explode( ' ', $meeting );
			$this->attendance( $kind, $week, $count );
		}
		$this->tables->add( 'congregation_events', array( 'id' => 'event-assembly', 'type' => 'assembly', 'label' => 'Circuit assembly', 'start_date' => '2029-12-15', 'end_date' => '2029-12-15' ) );

		$this->notice( 'n-all' );
		$this->notice( 'n-pinned', array( 'is_pinned' => 1 ) );
		$this->notice( 'n-group-2', array( 'audience_type' => 'group', 'audience_group_id' => 2 ) );
		$this->notice( 'n-over', array( 'expires_at' => '2020-01-01 00:00:00' ) );
		$this->notice( 'n-taken-down', array( 'disabled_at' => '2020-01-02 00:00:00' ) );
		// One elder's notice waits for approval; the others were answered or taken back.
		foreach ( array( 'open', 'approved', 'declined', 'withdrawn' ) as $status ) {
			$this->tables->add(
				'announcement_proposals',
				array(
					'id'                    => "proposal-$status",
					'kind'                  => 'new',
					'author_participant_id' => 'p-elder',
					'author_name'           => 'Eli Elder',
					'title'                 => 'Convention lifts',
					'body'                  => 'Who needs a lift?',
					'status'                => $status,
					'created_at'            => '2030-01-07 08:00:00',
				)
			);
		}
	}

	/** @param array<string,mixed> $fields */
	private function publisher( string $id, int $group_id, bool $reported, array $fields = array(), ?int $report_group_id = null ): void {
		$this->tables->add(
			'participants',
			$fields + array(
				'id'                      => $id,
				'group_id'                => $group_id,
				'active'                  => 1,
				'first_name'              => ucfirst( substr( $id, 2 ) ),
				'last_name'               => 'Example',
				'pioneer_status'          => 'none',
				'is_elder'                => 0,
				'is_ministerial_servant'  => 0,
				'is_continuous_auxiliary' => 0,
			)
		);
		if ( $reported ) {
			$this->report( $id, $report_group_id ?? $group_id, 12 );
		}
	}

	private function report( string $participant_id, int $group_id, int $month ): void {
		$this->tables->add(
			'field_service_reports',
			array(
				'id'             => "r-$month-$participant_id",
				'participant_id' => $participant_id,
				'group_id'       => $group_id,
				'month'          => $month,
				'year'           => 2029,
				'ministry'       => 1,
				'bible_studies'  => 1,
				'pioneer_aux'    => 0,
				'remarks'        => 'Private remark',
				'created_at'     => '2030-01-02 08:00:00',
				'updated_at'     => '2030-01-02 08:00:00',
			)
		);
	}

	/** A saved meeting on its Thursday or Sunday: a headcount, or null for one marked as not held. */
	private function attendance( string $kind, string $week_start, ?int $count, ?int $in_person = null, ?int $online = null ): void {
		$this->tables->add(
			'meeting_attendance',
			array(
				'meeting_kind'         => $kind,
				'week_start'           => $week_start,
				'meeting_date'         => ( new DateTimeImmutable( $week_start ) )->modify( 'midweek' === $kind ? '+3 days' : '+6 days' )->format( 'Y-m-d' ),
				'attendance'           => $count,
				'in_person_attendance' => $in_person,
				'online_attendance'    => $online,
				'skipped'              => null === $count ? 1 : 0,
				'skip_reason'          => null === $count ? 'Hall maintenance' : null,
			)
		);
	}

	/** @param array<string,mixed> $fields */
	private function notice( string $id, array $fields = array() ): void {
		$this->tables->add(
			'announcements',
			$fields + array(
				'id'            => $id,
				'title'         => 'Hall cleaning',
				'body'          => 'Please bring your own gloves.',
				'category'      => 'general',
				'is_pinned'     => 0,
				'audience_type' => 'all',
				'author_name'   => 'Alex Example',
				'created_at'    => '2030-01-03 08:00:00',
				'updated_at'    => '2030-01-03 08:00:00',
			)
		);
	}

	/**
	 * An administrator's phone or web app with the scopes WordPress gives the
	 * account, linked to a publisher or not.
	 *
	 * @param list<string>|null $scopes Other scopes, as an older connection holds.
	 */
	private function admin_device( int $user_id, string $platform = 'android', ?string $participant_id = null, ?array $scopes = null ): SignedDevice {
		if ( null === $scopes ) {
			$GLOBALS['clm_test_current_user_id'] = $user_id;
			$scopes                              = ( new ReflectionMethod( Mobile::class, 'admin_scopes' ) )->invoke( null, null !== $participant_id );
			$this->forget_request();
		}
		if ( null !== $participant_id ) {
			$this->db->currentPublishers[] = $participant_id;
			$this->db->links[ $user_id ]   = array(
				'participant_id' => $participant_id,
				'group_id'       => 1,
				'first_name'     => 'Alex',
				'last_name'      => 'Example',
			);
			$this->tables->add( 'user_links', array( 'wp_user_id' => $user_id, 'participant_id' => $participant_id ) );
		}
		return RestRouteHarness::connect(
			$this->db,
			"device-$platform-$user_id",
			array(
				'mode'           => 'admin',
				'platform'       => $platform,
				'wp_user_id'     => $user_id,
				'participant_id' => $participant_id,
				'scopes'         => implode( ' ', $scopes ),
			)
		);
	}

	private function send( SignedDevice $device, string $route = self::ROUTE, array $query = array() ): RouteAnswer {
		$this->forget_request();
		$answer = RestRouteHarness::dispatch( RestRouteHarness::signed( $device, 'GET', $route, null, $query ) );
		$this->forget_request();
		return $answer;
	}

	/** @return array<string,mixed> */
	private function overview( SignedDevice $device ): array {
		$answer = $this->send( $device );
		self::assertSame( 200, $answer->status, $answer->errorCode . ' ' . $answer->errorMessage );
		return $answer->json;
	}

	/** @return array<string,mixed> */
	private static function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-admin-overview-v1.json' ), true, 16, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
	}

	public function test_each_account_gets_the_shared_fixtures_answer(): void {
		$fixture = self::fixture();
		// Nobody is linked to a publisher here.
		self::assertSame( $fixture['administrator'], $this->overview( $this->admin_device( self::COORDINATOR ) ) );
		self::assertSame( $fixture['administrator'], $this->overview( $this->admin_device( self::COORDINATOR, 'web' ) ) );
		self::assertSame( $fixture['administrator'], $this->overview( $this->admin_device( self::SECRETARY ) ) );
		self::assertSame( $fixture['groupOverseer'], $this->overview( $this->admin_device( self::OVERSEER ) ) );
		self::assertSame( $fixture['neitherReportsNorAttendance'], $this->overview( $this->admin_device( self::OVERSEER, 'web', null, array( 'schedule:read' ) ) ) );
		// The Service Overseer manages every group's reports, but not Congregation Records, and approves no notices.
		$service = array_diff_key( $fixture['administrator'], array( 'attendance' => true ) );
		unset( $service['notices']['waiting'] );
		self::assertSame( $service, $this->overview( $this->admin_device( self::SERVICE ) ) );
		self::assertSame( array(), $this->errors, 'Not allowed is not a fault.' );
	}

	public function test_the_fixture_names_the_route_and_its_exact_keys(): void {
		$fixture = self::fixture();
		$routes  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertSame( 1, preg_match( "/self::mobile_route\\(\\s*'\\/overview\\/admin',\\s*'GET',\\s*array\\( '([a-z:]+)', '([a-z:]+)' \\),/", $routes, $match ) );
		self::assertSame( array( 'GET', self::ROUTE, array( $match[1], $match[2] ) ), array( $fixture['route']['method'], $fixture['route']['path'], $fixture['route']['scopes'] ) );

		$answer = $this->overview( $this->admin_device( self::COORDINATOR ) );
		self::assertSame( $fixture['keys']['answer'], array_keys( $answer ) );
		foreach ( array( 'reports', 'attendance' ) as $block ) {
			self::assertSame( $fixture['keys'][ $block ], array_keys( $answer[ $block ] ), $block );
		}
		// How many notices wait is only for the two who approve them.
		self::assertSame( $fixture['keys']['noticesForWhoApproves'], array_keys( $answer['notices'] ) );
		self::assertSame( $fixture['keys']['noticesForWhoApproves'], array_keys( $this->overview( $this->admin_device( self::SECRETARY ) )['notices'] ) );
		foreach ( array( self::SERVICE, self::OVERSEER ) as $user_id ) {
			self::assertSame( $fixture['keys']['notices'], array_keys( $this->overview( $this->admin_device( $user_id ) )['notices'] ) );
		}
	}

	public function test_nothing_left_to_do_is_a_zero_and_not_a_missing_block(): void {
		$this->tables->run( 'DELETE FROM wp_clm_announcements' );
		$this->tables->run( "UPDATE wp_clm_announcement_proposals SET status = 'approved' WHERE status = 'open'" );
		$this->attendance( 'weekend', '2029-12-31', 119 );
		foreach ( array( 'p-ben', 'p-dan', 'p-one-8' ) as $id ) {
			$this->report( $id, 1, 12 );
		}
		for ( $number = 53; $number <= 67; ++$number ) {
			$this->report( 'p-two-' . $number, 2, 12 );
		}
		self::assertSame( self::fixture()['nothingToDo'], $this->overview( $this->admin_device( self::COORDINATOR ) ) );
	}

	public function test_a_block_that_cannot_be_read_is_left_out_and_the_others_still_arrive(): void {
		$device = $this->admin_device( self::COORDINATOR );
		$whole  = $this->overview( $device );
		foreach (
			array(
				'clm_field_service_reports'  => 'reports',
				'clm_meeting_attendance'     => 'attendance',
				'clm_announcements'          => 'notices',
				// A count of the board without what waits would look as if nothing did.
				'clm_announcement_proposals' => 'notices',
			) as $table => $block
		) {
			$this->errors             = array();
			$this->tables->unreadable = $table;
			self::assertSame( array_diff_key( $whole, array( $block => true ) ), $this->overview( $device ), $block );
			self::assertSame( array( "mobile_admin_overview:{$block}_unreadable" ), $this->errors, $block );
		}
	}

	public function test_nothing_readable_leaves_only_the_date(): void {
		$device                   = $this->admin_device( self::COORDINATOR, 'android', null, array( 'schedule:read' ) );
		$this->tables->unreadable = 'clm_announcements';
		self::assertSame( self::fixture()['nothingReadable'], $this->overview( $device ) );
	}

	/** The number on More and the one on the Field service screen are the same. */
	public function test_the_reports_are_the_field_service_screens_x_of_y(): void {
		foreach ( array( self::COORDINATOR, self::SERVICE, self::OVERSEER ) as $user_id ) {
			$reports = $this->overview( $this->admin_device( $user_id ) )['reports'];

			$GLOBALS['clm_test_current_user_id'] = $user_id;
			$listed                              = Field_Service::list( 12, 2029, null, true );
			$this->forget_request();
			self::assertGreaterThan( $reports['expected'], count( $listed ), 'The list also has the inactive publishers.' );
			$active = array_filter( $listed, static fn( array $row ): bool => true === $row['participantActive'] );
			self::assertCount( $reports['expected'], $active );
			self::assertCount( $reports['received'], array_filter( $active, static fn( array $row ): bool => null !== $row['id'] ) );
		}
	}

	public function test_the_answer_reads_no_report_and_leaves_no_audit_record(): void {
		$device = $this->admin_device( self::COORDINATOR );
		$answer = $this->send( $device );
		self::assertSame( array(), $this->tables->audits );
		foreach ( $this->tables->statements as $statement ) {
			self::assertStringNotContainsString( 'remarks', $statement );
			self::assertStringNotContainsString( 'private_payload', $statement );
			self::assertStringNotContainsString( 'first_name', $statement );
		}
		// Numbers, dates and nulls, and nothing else.
		$overview = $answer->json;
		array_walk_recursive(
			$overview,
			static fn( mixed $value, string $key ): mixed => self::assertTrue( null === $value || is_int( $value ) || 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', (string) $value ), $key )
		);

		// Reading the list is what leaves the record.
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		Field_Service::list( 12, 2029, null, true );
		self::assertCount( 1, $this->tables->audits );
	}

	public function test_the_notices_are_the_ones_on_the_notice_board(): void {
		foreach ( array( self::COORDINATOR, self::OVERSEER ) as $user_id ) {
			$device = $this->admin_device( $user_id );
			$board  = $this->send( $device, '/clm-mobile/v1/messages', array( 'board' => '1' ) );
			self::assertSame( 200, $board->status, $board->errorCode );
			self::assertSame( count( $board->json['messages'] ), $this->overview( $device )['notices']['showing'] );
		}
	}

	/** Publishers' devices hold these scopes too, an elder's included; the figures are the administrators'. */
	public function test_a_publishers_device_is_refused_before_anything_is_read(): void {
		$this->publisher( 'p-elder', 1, true, array( 'is_elder' => 1 ) );
		$this->db->currentPublishers = array( 'p-ada', 'p-elder' );
		foreach (
			array(
				array( 'p-ada', 'android', 'schedule:read assignments:self' ),
				array( 'p-ada', 'web', 'session:self assignments:self' ),
				array( 'p-elder', 'android', 'schedule:read assignments:self' ),
			) as [ $participant_id, $platform, $scopes ]
		) {
			$device                   = RestRouteHarness::connect(
				$this->db,
				"device-$platform-$participant_id",
				array(
					'mode'           => 'participant',
					'platform'       => $platform,
					'participant_id' => $participant_id,
					'scopes'         => $scopes,
				)
			);
			$this->tables->statements = array();
			$answer                   = $this->send( $device );
			$refusal                  = self::fixture()['errors']['publisherDevice'];
			self::assertSame( array( $refusal['status'], $refusal['code'], $refusal['message'] ), array( $answer->status, $answer->errorCode, $answer->errorMessage ), $platform );
			foreach ( $this->tables->statements as $statement ) {
				self::assertDoesNotMatchRegularExpression( '/clm_(?:field_service_reports|meeting_attendance|announcements|announcement_proposals)/', $statement );
			}
		}
	}

	public function test_attendance_follows_what_the_attendance_screens_allow(): void {
		$attendance = self::fixture()['administrator']['attendance'];
		// A Service Overseer who is an elder enters attendance.
		$this->publisher( 'p-sid', 1, true, array( 'is_elder' => 1 ) );
		self::assertSame( $attendance, $this->overview( $this->admin_device( self::SERVICE, 'android', 'p-sid' ) )['attendance'] );

		// A device that may write but whose read is refused has nothing to enter either.
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'     => 'device-write-only',
				'mode'   => 'admin',
				'scopes' => 'schedule:read attendance:write',
			)
		);
		self::assertSame( array( 'contractVersion', 'today', 'notices' ), array_keys( Mobile::admin_overview() ) );
		self::assertSame( array(), $this->errors, 'A refusal is not a fault.' );
	}

	public function test_attendance_is_not_asked_for_where_the_congregation_does_not_keep_it(): void {
		$this->tables->run( 'DELETE FROM wp_clm_meeting_attendance WHERE attendance IS NOT NULL' );
		self::assertSame( self::fixture()['nothingToDo']['attendance'], $this->overview( $this->admin_device( self::COORDINATOR ) )['attendance'] );
	}

	/**
	 * A meeting with one of its two counts is still to enter, exactly where the
	 * attendance pages say that the other is not entered yet.
	 */
	public function test_attendance_is_to_enter_while_one_of_the_two_counts_is_missing(): void {
		$device   = $this->admin_device( self::COORDINATOR );
		$enter    = function ( ?int $count, ?int $in_person, ?int $online ) use ( $device ): array {
			$this->tables->run( "DELETE FROM wp_clm_meeting_attendance WHERE meeting_kind = 'weekend' AND week_start = '2029-12-31'" );
			$this->attendance( 'weekend', '2029-12-31', $count, $in_person, $online );
			return $this->overview( $device )['attendance'];
		};
		$nothing  = self::fixture()['nothingToDo']['attendance'];
		$sunday   = self::fixture()['administrator']['attendance'];
		$expected = function () use ( $device ): bool {
			$month = $this->send( $device, '/clm-mobile/v1/attendance', array( 'month' => '1', 'year' => '2030' ) )->json['meetings'];
			return array_column( $month, 'onlineExpected', 'date' )['2030-01-06'];
		};

		self::assertSame( $nothing, $enter( 119, null, null ), 'One total, as before plugin 0.1.307.' );
		self::assertSame( $nothing, $enter( null, null, null ), 'Not held.' );
		self::assertSame( $nothing, $enter( 119, 119, null ), 'Nobody is counted online here.' );
		self::assertFalse( $expected() );
		self::assertSame( $sunday, $enter( 9, null, 9 ), 'Online only.' );
		self::assertSame( $sunday, $enter( 0, null, 0 ), 'Online only, and nobody was.' );
		self::assertSame( $nothing, $enter( 119, 110, 9 ), 'Both.' );
		self::assertSame( $nothing, $enter( 110, 110, 0 ), 'Both, and nobody was online.' );

		// People were online on Thursday 6 December: a Sunday with a count in person only misses the other.
		$this->tables->run( "UPDATE wp_clm_meeting_attendance SET in_person_attendance = 80, online_attendance = 10 WHERE meeting_kind = 'midweek' AND week_start = '2029-12-03'" );
		self::assertSame( $sunday, $enter( 119, 119, null ), 'In person only.' );
		self::assertTrue( $expected() );
		// The totals of the other meetings, before that Thursday and after it, stay entered.
		self::assertSame( $nothing, $enter( 119, null, null ) );
		self::assertSame( $nothing, $enter( 119, 110, 9 ) );

		// Counted online more than eight weeks before that Sunday, and not since: no longer asked for.
		$this->tables->run( "UPDATE wp_clm_meeting_attendance SET in_person_attendance = NULL, online_attendance = NULL WHERE meeting_kind = 'midweek'" );
		$this->attendance( 'weekend', '2029-10-29', 100, 95, 5 );
		self::assertSame( $nothing, $enter( 119, 119, null ), 'Too long ago.' );
		self::assertFalse( $expected() );
	}

	/** Zero of zero, not a fault. */
	public function test_a_group_without_active_publishers_has_no_reports_to_wait_for(): void {
		$device = $this->admin_device( self::OVERSEER );
		$this->tables->run( 'UPDATE wp_clm_participants SET active = 0' );
		$reports = $this->overview( $device )['reports'];
		self::assertSame( array( 0, 0 ), array( $reports['received'], $reports['expected'] ) );
		self::assertSame( array(), $this->errors );
	}
}
