<?php
/**
 * The shared fixture for the meeting cards on the administrator Overview.
 *
 * Both apps work out themselves, from GET /schedule, what is still open in a
 * meeting, and both test that against
 * contracts/fixtures/mobile-overview-meeting-cards-v1.json. That only means
 * something while the fixture's schedules are what WordPress sends, so here
 * they are asked for through the registered route, by the devices they are for.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestRouteHarness.php';
require_once __DIR__ . '/MobileBackendTest.php';

final class OverviewMeetingCardsTest extends TestCase {
	private const COORDINATOR = 977101;
	private const SECRETARY   = 977102;
	private const SERVICE     = 977103;
	/** The scopes of these accounts' phones that the schedule goes by (Mobile::admin_scopes()); none is linked to a publisher. */
	private const SCOPES = array(
		self::COORDINATOR => 'schedule:read schedule:candidates schedule:swap service-schedule:candidates service-schedule:swap public-talks:candidates public-talks:swap support-roster:candidates support-roster:swap field-service:read field-service:write attendance:read attendance:write',
		self::SECRETARY   => 'schedule:read schedule:candidates schedule:swap service-schedule:candidates service-schedule:swap field-service:read field-service:write attendance:read attendance:write',
		self::SERVICE     => 'schedule:read service-schedule:candidates service-schedule:swap field-service:read field-service:write',
	);

	/** @var array<string,array{bool,mixed}> */
	private array $globals = array();
	private mixed $previousWpdb;
	private MobileReadSafetyWpdb $schedule;
	private SignedDeviceWpdb $db;
	/** @var list<array<string,mixed>> */
	private array $notices = array();

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		foreach ( array( 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_now', 'clm_test_timezone', 'clm_test_registered_rest_routes', 'clm_test_congregation_profile' ) as $name ) {
			$this->globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_timezone']        = 'Africa/Johannesburg';
		// Tuesday 8 January 2030, two days before the Thursday meeting.
		$GLOBALS['clm_test_now']                  = '2030-01-08 08:30:00';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName'  => 'Riverside Congregation',
			// Saturday, so that a Sunday is a day with both of the week's meetings behind it.
			'weekendMeetingDay' => 'saturday',
			'supportRoles'      => self::support_roles(),
		);
		$_SERVER['REMOTE_ADDR']                   = '192.0.2.91';
		foreach (
			array(
				self::COORDINATOR => Capabilities::ROLE_COORDINATOR,
				self::SECRETARY   => Capabilities::ROLE_SECRETARY,
				self::SERVICE     => Capabilities::ROLE_SERVICE_OVERSEER,
			) as $user_id => $role
		) {
			$caps = array( $role => true );
			foreach ( Capabilities::all() as $capability ) {
				$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
			}
			$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), $caps );
		}
		$this->schedule = new MobileReadSafetyWpdb();
		$this->db       = new SignedDeviceWpdb( $this->schedule );
		foreach ( array_keys( self::SCOPES ) as $user_id ) {
			$this->db->userGroups[ $user_id ] = array( 1 );
		}
		$this->db->intercept[] = fn( string $method, string $query, array $args ): mixed => match ( $method ) {
			'get_results' => $this->notice_rows( $query, $args ),
			// Auxiliary_Pioneer::open_count(): one application is waiting.
			'get_var'     => str_contains( $query, "WHERE status = 'open' AND (year * 100 + month) >= %d" ) ? '1' : SignedDeviceWpdb::pass(),
			default       => SignedDeviceWpdb::pass(),
		};
		$GLOBALS['wpdb']       = $this->db;
		$this->congregation();
		$this->forget_request();
		RestRouteHarness::register();
	}

	protected function tearDown(): void {
		$this->forget_request();
		$GLOBALS['wpdb'] = $this->previousWpdb;
		foreach ( $this->globals as $name => [ $had, $value ] ) {
			if ( $had ) {
				$GLOBALS[ $name ] = $value;
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		Congregation_Profile::reset();
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	private function forget_request(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), self::SCOPES ) );
		Special_Assignments::clear_cache();
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	public function test_the_fixtures_schedules_are_what_wordpress_sends(): void {
		$fixture = self::fixture();
		$sent    = array(
			'coordinator'     => $this->schedule_for( self::COORDINATOR, '2030-01-07', '2030-03-31' ),
			'secretary'       => $this->schedule_for( self::SECRETARY, '2030-01-07', '2030-01-13' ),
			'serviceOverseer' => $this->schedule_for( self::SERVICE, '2030-01-07', '2030-01-13' ),
		);
		self::assertSame( array_keys( $sent ), array_keys( $fixture['schedules'] ) );
		foreach ( $sent as $account => $schedule ) {
			self::assertSame( $schedule, $fixture['schedules'][ $account ], $account );
		}
	}

	/** Every case is about a schedule in the fixture, and its cards are as the rules say. */
	public function test_the_fixtures_expected_cards_keep_its_own_rules(): void {
		$fixture      = self::fixture();
		$notes        = array_merge( array( null ), array_keys( $fixture['notes'] ) );
		$also_changes = array();
		self::assertNotSame( array(), $fixture['cases'] );
		foreach ( $fixture['cases'] as $case ) {
			$name = (string) $case['name'];
			// The mark says which cases an app that does not know livestreams leaves out.
			self::assertSame( array() !== array_filter( array_column( $case['replace']['publicTalks'] ?? array(), 'livestream' ) ), $case['livestream'] ?? false, $name );
			unset( $case['livestream'] );
			self::assertSame( array( 'name', 'schedule', 'today', 'replace', 'expected' ), array_keys( $case ), $name );
			self::assertArrayHasKey( $case['schedule'], $fixture['schedules'], $name );
			self::assertSame( array(), array_diff_key( $case['replace'], $fixture['schedules'][ $case['schedule'] ] ), $name );
			$expected = $case['expected'];
			self::assertSame( array( 'week', 'openParts', 'needsYou', 'cards' ), array_keys( $expected ), $name );
			$open       = array();
			$can_change = false;
			foreach ( $expected['cards'] as $card ) {
				self::assertSame( array( 'meeting', 'date', 'note', 'visitingSpeaker', 'rows' ), array_keys( $card ), $name );
				self::assertContains( $card['note'], $notes, $name );
				self::assertGreaterThanOrEqual( $case['today'], $card['date'], $name );
				foreach ( $card['rows'] as $row ) {
					self::assertSame( array( 'id', 'label', 'state', 'person', 'canChange', 'bothMeetings', 'alsoChanges' ), array_keys( $row ), $name );
					self::assertSame( 'cant_do' === $row['state'], null !== $row['person'], $name );
					$open[ $row['id'] ] = ( $open[ $row['id'] ] ?? 0 ) + 1;
					$can_change         = $can_change || $row['canChange'];
				}
			}
			self::assertNotSame( array(), $expected['cards'], $name );
			$roles    = $fixture['schedules'][ $case['schedule'] ]['supportRoles'];
			// Only the meetings that are held: a choice changes nothing at a cancelled one.
			$meetings = array_column( array_filter( $expected['cards'], static fn ( array $card ): bool => 'cancelled' !== $card['note'] ), 'meeting' );
			foreach ( $expected['cards'] as $card ) {
				$other = array_values( array_diff( $meetings, array( $card['meeting'] ) ) )[0] ?? null;
				foreach ( $card['rows'] as $row ) {
					self::assertSame( 2 === $open[ $row['id'] ], $row['bothMeetings'], $name );
					// One choice is for the whole week: a duty of both meetings that is open at this one only changes the other too.
					$scope = $roles[ preg_replace( '/^support:/', '', $row['id'] ) ]['meetingScope'] ?? '';
					$also  = 'both' === $scope && $row['canChange'] && ! $row['bothMeetings'] ? $other : null;
					self::assertSame( $also, $row['alsoChanges'], $name . ', ' . $row['label'] );
					$also_changes[] = $row['alsoChanges'];
				}
			}
			// A weekend without a public talk may add one.
			$missing_talk = $expected['openParts'] - count( $open );
			self::assertContains( $missing_talk, in_array( 'no_talk', array_column( $expected['cards'], 'note' ), true ) ? array( 0, 1 ) : array( 0 ), $name );
			self::assertSame( $can_change || 1 === $missing_talk, $expected['needsYou'], $name );
		}
		self::assertContains( 'midweek', $also_changes );
		self::assertContains( 'weekend', $also_changes );
		// The reason somebody gave is in the schedule (a case may replace its notices), and in no card.
		self::assertNotSame( array(), array_filter( array_column( $fixture['schedules']['coordinator']['publisherNotices'], 'reason' ) ) );
		self::assertStringNotContainsString( 'reason', (string) wp_json_encode( array_column( $fixture['cases'], 'expected' ) ) );
	}

	/** @return array<string,mixed> */
	private static function fixture(): array {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-overview-meeting-cards-v1.json' ), true, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		self::assertIsArray( $fixture );
		return $fixture;
	}

	/**
	 * GET /schedule as both apps ask for it, answered through the route.
	 *
	 * @return array<string,mixed>
	 */
	private function schedule_for( int $user_id, string $from, string $to ): array {
		$this->forget_request();
		// The events are read for these dates; the double answers with every row it has.
		$events                           = $this->schedule->specialEventRows;
		$this->schedule->specialEventRows = array_values( array_filter( $events, static fn( array $event ): bool => $event['end_date'] >= $from && $event['start_date'] <= $to ) );

		$device = RestRouteHarness::connect(
			$this->db,
			'device-' . $user_id,
			array(
				'mode'       => 'admin',
				'wp_user_id' => $user_id,
				'scopes'     => self::SCOPES[ $user_id ],
			)
		);
		$answer = RestRouteHarness::dispatch(
			RestRouteHarness::signed(
				$device,
				'GET',
				'/clm-mobile/v1/schedule',
				null,
				array(
					'classrooms' => '1',
					'slips'      => '1',
					'drafts'     => '1',
					'from'       => $from,
					'to'         => $to,
				)
			)
		);
		$this->schedule->specialEventRows = $events;
		$this->forget_request();
		self::assertSame( 200, $answer->status, $answer->errorCode . ' ' . $answer->errorMessage );
		return $answer->json;
	}

	/* ------------------------------------------------------------------
	 * The congregation: two classrooms, seven stored weeks.
	 * ---------------------------------------------------------------- */

	/**
	 * Three duties at both meetings, one at each meeting, and one switched off.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function support_roles(): array {
		$defaults = Congregation_Profile::defaults()['supportRoles'];
		$role     = static fn( string $id, string $label, string $scope, bool $enabled = true ): array => array(
			$id => array(
				'label'        => $label,
				'enabled'      => $enabled,
				'meetingScope' => $scope,
			) + $defaults[ $id ],
		);
		return $role( 'hallAttendant', 'Hall attendant', 'both' )
			+ $role( 'platform', 'Platform', 'both' )
			+ $role( 'soundControl1', 'Sound operator', 'both' )
			+ $role( 'rovingMicLeft', 'Roving microphone', 'midweek' )
			+ $role( 'parkingAttendant1', 'Parking attendant', 'weekend' )
			+ $role( 'soundControl2', 'Second sound operator', 'both', false );
	}

	private function congregation(): void {
		$this->schedule->classroomCount = 2;
		// Every name is published; what waits is in ScheduleDraftsMobileTest.
		$this->schedule->publishedMonths = array_fill_keys( array( 'midweek', 'support', 'service', 'publicTalks' ), array( '2030-01', '2030-02', '2030-03' ) );
		$all_support                     = array(
			'hallAttendant'     => 'Avery Example',
			'platform'          => 'Riley Example',
			'soundControl1'     => 'Cameron Example',
			'rovingMicLeft'     => 'Robin Example',
			'parkingAttendant1' => 'Dana Example',
		);

		// An ordinary week with something open in every way a part can be open.
		$this->week( 'w1', 'JANUARY 7-13', 1 );
		$this->part( 'w1', 0, 'chairman', 'treasures', 'Chairman', 'chairman', array( 'main|chairman' => 'Alex Example', 'aux_1|counselor' => 'Jordan Example' ) );
		$this->part( 'w1', 1, 'song', 'treasures', 'Song 12 and Prayer', 'song' );
		$this->part( 'w1', 2, 'opening-prayer', 'treasures', 'Opening Prayer', 'prayer', array( 'main|prayer' => 'Samuel Example' ) );
		$this->part( 'w1', 3, 'opening', 'treasures', 'Opening Comments', 'openingComments', array( 'main|chairman' => 'Alex Example' ) );
		$this->part( 'w1', 4, 'treasures', 'treasures', 'Treasures Talk', 'talk', array( 'main|speaker' => 'Taylor Example' ) );
		$this->part( 'w1', 5, 'gems', 'treasures', 'Spiritual Gems', 'gems', array( 'main|speaker' => 'Casey Example' ) );
		$this->part( 'w1', 6, 'reading', 'treasures', 'Bible Reading', 'bibleReading', array( 'main|student' => 'Leo Fischer', 'aux_1|student' => 'Robin Example' ) );
		$this->part( 'w1', 7, 'conversation', 'ministry', 'Starting a Conversation', 'conversation', array( 'main|student' => 'Thandi Test', 'main|assistant' => 'Nomsa Test', 'aux_1|student' => 'Lerato Test', 'aux_2|student' => 'Zola Test' ), 1 );
		$this->part( 'w1', 8, 'needs', 'living', 'Local Needs', 'localNeeds', array(), 0, 1 );
		$this->part( 'w1', 9, 'study', 'living', 'Congregation Bible Study', 'cbs', array( 'main|conductor' => 'Dana Example' ) );
		$this->part( 'w1', 10, 'concluding', 'living', 'Concluding Comments', 'concludingComments', array( 'main|chairman' => 'Alex Example' ) );
		$this->part( 'w1', 11, 'closing-song', 'living', 'Song 45 and Prayer', 'song' );
		$this->part( 'w1', 12, 'closing-prayer', 'living', 'Closing Prayer', 'prayer', array( 'main|prayer' => 'Avery Example' ) );
		$this->support( 'w1', array( 'hallAttendant' => null, 'soundControl2' => 'Taylor Example' ) + $all_support );
		$this->talk( 'w1', '2030-01-12', 'Peter Lang', false, 'Samuel Example', null );
		$this->notice( 'midweek', 'w1-reading-main-student', '', '2030-01-10', 'Leo Fischer', 'Night shift' );
		$this->notice( 'support', 'w1-platform', 'weekend', '2030-01-12', 'Riley Example', '' );

		// Two circuit overseer's visits: one without a Watchtower reader, one with a reader.
		foreach ( array( 'w2' => array( 'JANUARY 14-20', '2030-01-19', null ), 'w3' => array( 'JANUARY 21-27', '2030-01-26', 'Taylor Example' ) ) as $week => [ $label, $saturday, $reader ] ) {
			$this->week( $week, $label, 1 );
			$this->part( $week, 0, 'chairman', 'treasures', 'Chairman', 'chairman', array( 'main|chairman' => 'Alex Example' ) + ( 'w3' === $week ? array( 'aux_1|counselor' => 'Jordan Example' ) : array() ) );
			$this->part( $week, 6, 'reading', 'treasures', 'Bible Reading', 'bibleReading', array( 'main|student' => 'Leo Fischer', 'aux_1|student' => 'Robin Example' ) );
			$this->part( $week, 9, 'study', 'living', 'Congregation Bible Study', 'cbs' );
			$this->part( $week, 10, 'concluding', 'living', 'Concluding Comments', 'concludingComments', array( 'main|chairman' => 'Alex Example' ) );
			$this->part( $week, 11, 'closing-song', 'living', 'Song 45 and Prayer', 'song' );
			$this->part( $week, 12, 'closing-prayer', 'living', 'Closing Prayer', 'prayer', array( 'main|prayer' => 'Avery Example' ) );
			$this->support( $week, $all_support );
			$this->talk( $week, $saturday, 'Morgan Example', false, 'Samuel Example', $reader );
			$this->event( $week, 'circuit-visit', 'Circuit overseer’s visit', ( new DateTimeImmutable( $saturday ) )->modify( '-4 days' )->format( 'Y-m-d' ), ( new DateTimeImmutable( $saturday ) )->modify( '+1 day' )->format( 'Y-m-d' ), 'Morgan Example' );
		}

		// An assembly: nothing is open, whatever is still empty.
		$this->week( 'w4', 'JANUARY 28-FEBRUARY 3', 1 );
		$this->part( 'w4', 0, 'chairman', 'treasures', 'Chairman', 'chairman', array( 'main|chairman' => 'Alex Example' ) );
		$this->part( 'w4', 6, 'reading', 'treasures', 'Bible Reading', 'bibleReading' );
		$this->talk( 'w4', '2030-02-02', '', false, null, null );
		$this->event( 'w4', 'assembly', 'Circuit assembly', '2030-02-02', '2030-02-02' );

		// A week whose programme has not been added, and a visiting speaker still to be named.
		$this->week( 'w5', 'FEBRUARY 4-10', 2 );
		$this->support( 'w5', array( 'rovingMicLeft' => null ) + $all_support );
		$this->talk( 'w5', '2030-02-09', '', false, 'Samuel Example', 'Taylor Example' );
		$this->notice( 'support', 'w5-platform', 'midweek', '2030-02-07', 'Riley Example', '' );
		$this->notice( 'support', 'w5-platform', 'weekend', '2030-02-09', 'Riley Example', '' );
		$this->notice( 'public_talk', 'talk-w5', 'watchtower_reader', '2030-02-09', 'Taylor Example', '' );

		// No public talk: the one there was is cancelled.
		$this->week( 'w6', 'FEBRUARY 11-17', 2 );
		$this->part( 'w6', 0, 'chairman', 'treasures', 'Chairman', 'chairman', array( 'main|chairman' => 'Alex Example', 'aux_1|counselor' => 'Jordan Example' ) );
		$this->support( 'w6', $all_support );
		$this->talk( 'w6', '2030-02-16', 'Peter Lang', false, null, null, 'cancelled' );

		// Nothing open at all, with a speaker of our own. The talk is still dated on the Sunday,
		// from before the weekend meeting moved to Saturday.
		$this->week( 'w7', 'FEBRUARY 18-24', 2 );
		$this->part( 'w7', 0, 'chairman', 'treasures', 'Chairman', 'chairman', array( 'main|chairman' => 'Alex Example', 'aux_1|counselor' => 'Jordan Example' ) );
		$this->support( 'w7', $all_support );
		$this->talk( 'w7', '2030-02-24', 'Dana Example', true, 'Samuel Example', 'Taylor Example' );

		// A talk of our own without anybody yet, in a week that is not stored.
		$this->talk( 'w8', '2030-03-02', '', true, null, null );
	}

	private static function person_id( string $name ): string {
		return 'p-' . strtolower( explode( ' ', $name )[0] );
	}

	/** @return array{first_name:string,last_name:string} */
	private static function names( string $name ): array {
		[ $first, $last ] = explode( ' ', $name );
		return array(
			'first_name' => $first,
			'last_name'  => $last,
		);
	}

	private function week( string $id, string $label, int $month ): void {
		$this->schedule->weekRows[] = array(
			'id'            => $id,
			'week_date'     => $label,
			'month'         => $month,
			'year'          => 2030,
			'bible_reading' => 'Genesis 1-2',
			'updated_at'    => '2030-01-01 00:00:00',
		);
	}

	/** @param array<string,string> $holders Who has the part, by classroom and role. */
	private function part( string $week, int $number, string $id, string $section, string $title, string $type, array $holders = array(), int $assistant = 0, int $delegated = 0 ): void {
		$this->schedule->partRows[] = array(
			'id'                  => "$week-$id",
			'meeting_week_id'     => $week,
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => null,
			'part_type'           => $type,
			'requires_assistant'  => $assistant,
			'delegated'           => $delegated,
			'song_number'         => null,
			'start_time_override' => null,
		);
		foreach ( $holders as $slot => $name ) {
			[ $classroom, $role ]             = explode( '|', $slot );
			$this->schedule->assignmentRows[] = array(
				'id'              => "$week-$id-$classroom-$role",
				'meeting_part_id' => "$week-$id",
				'participant_id'  => self::person_id( $name ),
				'role'            => $role,
				'classroom'       => $classroom,
				'created_at'      => '2030-01-01 00:00:00',
			) + self::names( $name );
		}
	}

	/** @param array<string,string|null> $holders */
	private function support( string $week, array $holders ): void {
		foreach ( array_filter( $holders ) as $role => $name ) {
			$this->schedule->supportRows[] = array(
				'id'              => "$week-$role",
				'meeting_week_id' => $week,
				'role'            => $role,
				'participant_id'  => self::person_id( $name ),
			) + self::names( $name );
		}
	}

	private function talk( string $week, string $date, string $speaker, bool $local, ?string $chairman, ?string $reader, string $status = 'confirmed' ): void {
		$own = $local && '' !== $speaker;
		$row = array(
			'id'                     => 'talk-' . $week,
			'date'                   => $date,
			'talk_number'            => 12,
			'title'                  => 'Seek Peace and Pursue It',
			'is_local'               => $local ? 1 : 0,
			'speaker_name'           => $local ? '' : $speaker,
			'speaker_congregation'   => $local ? '' : 'Lakeside',
			'speaker_participant_id' => $own ? self::person_id( $speaker ) : null,
			'song_number'            => null,
			'status'                 => $status,
			'row_version'            => 1,
		);
		foreach (
			array(
				'linked_speaker'    => $own ? $speaker : null,
				'chairman'          => $chairman,
				'watchtower_reader' => $reader,
			) as $column => $name
		) {
			$names                          = null === $name ? null : self::names( $name );
			$row[ $column . '_first_name' ] = $names['first_name'] ?? null;
			$row[ $column . '_last_name' ]  = $names['last_name'] ?? null;
		}
		$row['chairman_participant_id']          = null === $chairman ? null : self::person_id( $chairman );
		$row['watchtower_reader_participant_id'] = null === $reader ? null : self::person_id( $reader );
		$this->schedule->publicTalkRows[]        = $row;
	}

	private function event( string $week, string $type, string $label, string $start, string $end, ?string $overseer = null ): void {
		$row                                = array(
			'id'         => 'event-' . $week,
			'type'       => $type,
			'label'      => $label,
			'start_date' => $start,
			'end_date'   => $end,
		);
		$this->schedule->specialEventRows[] = $row;
		$this->schedule->eventRows[]        = $row + array(
			'circuit_overseer_name' => $overseer,
			'service_talk_title'    => null,
			'closing_song_number'   => null,
		);
	}

	private function notice( string $kind, string $assignment_id, string $occurrence, string $date, string $name, string $reason ): void {
		$id              = 'notice-' . ( count( $this->notices ) + 1 );
		$this->notices[] = array(
			'id'               => $id,
			'kind'             => $kind,
			'assignment_id'    => $assignment_id,
			'occurrence'       => $occurrence,
			'occurrence_date'  => $date,
			'participant_id'   => self::person_id( $name ),
			'reason_encrypted' => '' === $reason ? null : Security::encrypt_json( array( 'reason' => $reason ), 'assignment_notice.reason', $id, null ),
			'created_at'       => '2030-01-07 09:00:00',
			'name'             => $name,
		);
	}

	/**
	 * What Assignment_Notices::open_for() reads: the open notices, the parts they
	 * are about, and who sent them.
	 *
	 * @param array<int,mixed> $args
	 */
	private function notice_rows( string $query, array $args ): mixed {
		if ( str_contains( $query, 'withdrawn_at IS NULL AND handled_at IS NULL' ) ) {
			return array_values( array_filter( $this->notices, static fn( array $notice ): bool => in_array( $notice['kind'], $args, true ) ) );
		}
		$ids = array_map( 'strval', array_slice( $args, 1 ) );
		if ( str_contains( $query, 'SELECT a.id,a.participant_id,a.role,p.title FROM %i a' ) ) {
			$titles = array_column( $this->schedule->partRows, 'title', 'id' );
			$rows   = array_filter( $this->schedule->assignmentRows, static fn( array $row ): bool => in_array( $row['id'], $ids, true ) );
			return array_values( array_map( static fn( array $row ): array => $row + array( 'title' => $titles[ $row['meeting_part_id'] ] ), $rows ) );
		}
		if ( str_contains( $query, 'SELECT id,participant_id,role FROM %i WHERE id IN' ) ) {
			return array_values( array_filter( $this->schedule->supportRows, static fn( array $row ): bool => in_array( $row['id'], $ids, true ) ) );
		}
		if ( str_contains( $query, 'SELECT id,title,talk_number,status,speaker_participant_id' ) ) {
			return array_values( array_filter( $this->schedule->publicTalkRows, static fn( array $row ): bool => in_array( $row['id'], $ids, true ) ) );
		}
		if ( str_contains( $query, 'SELECT id,first_name,last_name FROM %i WHERE id IN' ) ) {
			return array_map(
				static fn( array $notice ): array => array( 'id' => $notice['participant_id'] ) + self::names( (string) $notice['name'] ),
				array_values( array_filter( $this->notices, static fn( array $notice ): bool => in_array( $notice['participant_id'], $ids, true ) ) )
			);
		}
		return SignedDeviceWpdb::pass();
	}
}
