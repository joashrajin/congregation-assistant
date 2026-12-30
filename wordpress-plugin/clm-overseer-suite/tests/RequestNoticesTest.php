<?php
/**
 * Telling the people who can answer a request that it arrived (plugin
 * 0.1.297): who is told, who is not, and that the notice goes again.
 *
 * Requests are sent exactly as each client sends them, through the registered
 * routes, and the Inbox is read by the recipients' own devices.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Request_Notices;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestRouteHarness.php';
require_once __DIR__ . '/support/InboxTables.php';
require_once __DIR__ . '/SelfServiceAwayAndNoticesTest.php';
require_once __DIR__ . '/PublisherTerritoriesTest.php';
require_once __DIR__ . '/ReminderAndTerritoryRoutesEndToEndTest.php';

final class RequestNoticesTest extends TestCase {
	private const MOBILE      = '/clm-mobile/v1';
	private const CONSOLE     = '/clm/v1';
	private const COORDINATOR = 976201;
	private const SERVICE     = 976202;
	private const SECRETARY   = 976203;
	private const OVERSEER    = 976204;

	/** @var array<string,array{bool,mixed}> */
	private array $globals = array();
	private mixed $previousWpdb;
	private SignedDeviceWpdb $db;
	private InboxTables $inbox;
	/** @var list<string> */
	private array $errors = array();

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		foreach ( array( 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_now', 'clm_test_timezone', 'clm_test_options', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_registered_rest_routes', 'clm_test_transients', 'clm_test_congregation_profile', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions', 'clm_test_scheduled', 'clm_test_single_events', 'clm_test_cron_spawns' ) as $name ) {
			$this->globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_timezone']        = 'Africa/Johannesburg';
		// Monday 7 January 2030. Thursday 24 January is more than a week away.
		$GLOBALS['clm_test_now']           = '2030-01-07 10:00:00';
		$GLOBALS['clm_test_uuid_counter']  = 1;
		$GLOBALS['clm_test_scheduled']     = array();
		$GLOBALS['clm_test_single_events'] = array();
		$GLOBALS['clm_test_cron_spawns']   = 0;
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$_SERVER['REMOTE_ADDR']            = '192.0.2.78';
		$GLOBALS['clm_test_users']         = array();
		foreach (
			array(
				self::COORDINATOR => Capabilities::ROLE_COORDINATOR,
				self::SERVICE     => Capabilities::ROLE_SERVICE_OVERSEER,
				self::SECRETARY   => Capabilities::ROLE_SECRETARY,
				self::OVERSEER    => Capabilities::ROLE_GROUP_OVERSEER,
			) as $user_id => $role
		) {
			$this->account( $user_id, array( $role ) );
		}
		add_action(
			'clm_overseer_internal_error',
			function ( string $where, string $what ): void {
				$this->errors[] = "$where:$what";
			},
			10,
			2
		);
		$this->errors = array();
		$this->forgetRequestState();
		RestRouteHarness::register();
	}

	protected function tearDown(): void {
		$this->forgetRequestState();
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['wpdb'] = $this->previousWpdb;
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

	private function forgetRequestState(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Territories::class, 'device_servant' ) )->setValue( null, null );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		Special_Assignments::clear_cache();
		Congregation_Profile::reset();
	}

	/** @param list<string> $roles */
	private function account( int $user_id, array $roles ): void {
		$caps = array_fill_keys( $roles, true );
		foreach ( Capabilities::all() as $capability ) {
			$caps[ $capability ] = array() !== array_filter( $roles, static fn ( string $role ): bool => in_array( $capability, Capabilities::role_defaults( $role ), true ) );
		}
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, $roles, $caps );
	}

	/**
	 * Two groups. Cora is the Coordinator, Sid the Service Overseer, Sue the Secretary and
	 * Gus the overseer of Group 1, each linked to their account. Tess is a territory servant
	 * without an account. Ada and Ben are publishers.
	 */
	private function people( object $inner ): void {
		$this->db                    = new SignedDeviceWpdb( $inner );
		$this->inbox                 = new InboxTables( $this->db );
		$this->db->activeGroups      = array( 1, 2 );
		$this->db->currentPublishers = array( 'p-ada', 'p-ben', 'p-cora', 'p-sid', 'p-sue', 'p-gus', 'p-tess' );
		$this->db->servants          = array( 'p-tess' );
		$this->db->userGroups        = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SERVICE     => array( 1, 2 ),
			self::SECRETARY   => array( 1, 2 ),
			self::OVERSEER    => array( 1 ),
		);
		$this->link( self::COORDINATOR, 'p-cora' );
		$this->link( self::SERVICE, 'p-sid' );
		$this->link( self::SECRETARY, 'p-sue' );
		$this->link( self::OVERSEER, 'p-gus' );
		foreach ( array( 'p-ada', 'p-ben', 'p-cora', 'p-sid', 'p-sue', 'p-gus', 'p-tess' ) as $id ) {
			$inner->participants[ $id ] = array(
				'id'                        => $id,
				'name'                      => ucfirst( substr( $id, 2 ) ) . ' Example',
				'first_name'                => ucfirst( substr( $id, 2 ) ),
				'last_name'                 => 'Example',
				'group_id'                  => 1,
				'active'                    => 1,
				'deleted_at'                => null,
				'leave_date'                => null,
				'is_territory_servant'      => 'p-tess' === $id ? 1 : 0,
				'private_payload_encrypted' => null,
			);
		}
		$GLOBALS['wpdb'] = $this->db;
	}

	private function link( int $user_id, string $participant_id ): void {
		$this->db->links[ $user_id ] = array(
			'participant_id' => $participant_id,
			'group_id'       => 1,
			'first_name'     => ucfirst( substr( $participant_id, 2 ) ),
			'last_name'      => 'Example',
		);
	}

	/** Ada holds one part of every kind, and the Coordinator and Sid one field service part each. */
	private function partsWorld(): SelfServiceWpdb {
		$inner               = new SelfServiceWpdb();
		$inner->weeks        = array(
			'week-3' => array(
				'week_date' => 'JANUARY 21-27',
				'month'     => 1,
				'year'      => 2030,
			),
		);
		$inner->meetingParts = array(
			'a1' => array(
				'id'             => 'a1',
				'participant_id' => 'p-ada',
				'role'           => 'student',
				'title'          => 'Bible Reading',
				'week_id'        => 'week-3',
			),
		);
		$inner->support      = array(
			's1' => array(
				'id'             => 's1',
				'participant_id' => 'p-ada',
				'role'           => 'hallAttendant',
				'week_id'        => 'week-3',
			),
		);
		foreach ( array( 'v1' => 'p-ada', 'v2' => 'p-cora', 'v3' => 'p-sid' ) as $id => $holder ) {
			$inner->service[ $id ] = array(
				'id'              => $id,
				'participant_id'  => $holder,
				'kind'            => 'weekday_group_lead',
				'assignment_date' => '2030-01-24',
			);
		}
		$inner->talks = array(
			't1' => array(
				'id'                               => 't1',
				'date'                             => '2030-01-27',
				'title'                            => 'Seek Peace',
				'talk_number'                      => 8,
				'status'                           => 'confirmed',
				'speaker_participant_id'           => 'p-ada',
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => null,
			),
		);
		$this->people( $inner );
		return $inner;
	}

	/** Two groups with one free card each; somebody has had a card, so publishers may ask. */
	private function territoryWorld(): PublisherTerritoriesWpdb {
		$inner = new PublisherTerritoriesWpdb();
		foreach ( array( 1, 2 ) as $group_id ) {
			$inner->groups[ $group_id ]             = array(
				'id'         => $group_id,
				'label'      => 'Group ' . $group_id,
				'active'     => 1,
				'deleted_at' => null,
			);
			$inner->territories[ 'terr-' . $group_id ] = array(
				'id'                  => 'terr-' . $group_id,
				'number'              => 10 + $group_id,
				'name'                => 'Oak Ridge',
				'locality'            => 'Oak Ridge',
				'territory_type'      => 'house_to_house',
				'group_id'            => $group_id,
				'allocation_group_id' => $group_id,
				'allocation_type'     => 'service_group',
				'allocation_purpose'  => 'field_service',
				'status'              => 'active',
				'is_exception'        => 0,
				'active'              => 1,
				'notes'               => 'PRIVATE OFFICE NOTE',
				'boundary_geojson'    => '{}',
				'created_at'          => '2029-01-01 00:00:00',
				'updated_at'          => '2029-01-01 00:00:00',
			);
		}
		$inner->assignments['old'] = array(
			'id'             => 'old',
			'territory_id'   => 'terr-old',
			'assignee_type'  => 'publisher',
			'participant_id' => 'p-ben',
			'date_assigned'  => '2029-01-01',
			'date_completed' => '2029-03-01',
		);
		$this->people( $inner );
		return $inner;
	}

	private function publisherDevice( string $participant_id, string $platform = 'android' ): SignedDevice {
		return RestRouteHarness::connect(
			$this->db,
			"device-$platform-$participant_id",
			array(
				'mode'           => 'participant',
				'participant_id' => $participant_id,
				'platform'       => $platform,
				'scopes'         => 'web' === $platform ? 'session:self assignments:self' : 'schedule:read assignments:self',
			)
		);
	}

	private function adminDevice( int $user_id, string $platform = 'android' ): SignedDevice {
		$scopes = match ( $user_id ) {
			self::COORDINATOR => 'schedule:read assignments:self schedule:candidates schedule:swap service-schedule:candidates service-schedule:swap public-talks:candidates public-talks:swap support-roster:candidates support-roster:swap field-service:read field-service:write territories:cards:read territories:request territories:complete territories:manage',
			self::SERVICE     => 'schedule:read assignments:self service-schedule:candidates service-schedule:swap field-service:read field-service:write territories:cards:read territories:request territories:complete territories:manage',
			self::SECRETARY   => 'schedule:read assignments:self schedule:candidates schedule:swap service-schedule:candidates service-schedule:swap',
			// A Group Overseer's phone is not bound to a publisher.
			default           => 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write',
		};
		return RestRouteHarness::connect(
			$this->db,
			"device-$platform-$user_id",
			array(
				'mode'           => 'admin',
				'platform'       => $platform,
				'wp_user_id'     => $user_id,
				'participant_id' => self::OVERSEER === $user_id ? null : $this->db->links[ $user_id ]['participant_id'],
				'scopes'         => $scopes,
			)
		);
	}

	private function signIn( int $user_id ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_session_token']   = $user_id > 0 ? 'request-notices-session-' . $user_id : '';
		Special_Assignments::clear_cache();
	}

	/** A phone or web app request; `$body` is the exact text the client sends. */
	private function send( SignedDevice $device, string $method, string $path, ?string $body = null ): RouteAnswer {
		$this->signIn( 0 );
		$answer = RestRouteHarness::dispatch( RestRouteHarness::signed( $device, $method, self::MOBILE . $path, $body ) );
		$this->signIn( 0 );
		return $answer;
	}

	private function browser( int $user_id, string $method, string $path, ?string $body = null ): RouteAnswer {
		$this->signIn( $user_id );
		$answer = RestRouteHarness::dispatch( RestRouteHarness::request( $method, self::CONSOLE . $path, $body ) );
		$this->signIn( 0 );
		return $answer;
	}

	private static function ok( RouteAnswer $answer, int $status = 200 ): RouteAnswer {
		self::assertSame( $status, $answer->status, $answer->errorCode . ' ' . $answer->errorMessage );
		return $answer;
	}

	/** What MobileApiClient.sendAssignmentNotice() and the web app's "I can't do it" send. */
	private function cannotDo( SignedDevice $device, string $target, string $reason = 'I have an operation that week' ): string {
		self::ok( $this->send( $device, 'POST', '/assignment-notices', (string) json_encode( array( 'reason' => $reason, 'target' => $target ) ) ), 201 );
		return (string) array_key_last( $this->db->inner->notices );
	}

	/** Who has an item about a request, read or not. @return list<string> */
	private function told(): array {
		$who = array_values( array_column( $this->inbox->items, 'recipient_participant_id' ) );
		sort( $who );
		return $who;
	}

	/** @param array<string,list<string>> $choice */
	private function choose( array $choice ): void {
		$this->inbox->settings[ Request_Notices::SETTING ] = (string) json_encode( $choice + Request_Notices::OFFERED );
	}

	/* ------------------------------------------------------------------
	 * "I can't do this part"
	 * ---------------------------------------------------------------- */

	public function test_a_publishers_notice_reaches_exactly_those_chosen_who_can_open_and_answer_it(): void {
		$this->partsWorld();
		$ada     = $this->publisherDevice( 'p-ada' );
		$devices = array(
			'p-cora' => $this->adminDevice( self::COORDINATOR ),
			'p-sid'  => $this->adminDevice( self::SERVICE, 'web' ),
		);
		foreach (
			array(
				'meeting:a1'         => array( array( 'p-cora' ), 'midweek_part', 'Ada Example can’t do Bible Reading (Student) on Thu 24 Jan 2030.', '2030-01-24' ),
				'support:s1:weekend' => array( array( 'p-cora' ), 'support_duty', 'Ada Example can’t do Hall attendant on Sun 27 Jan 2030.', '2030-01-27' ),
				'service:v1'         => array( array( 'p-cora', 'p-sid' ), 'field_service_meeting', 'Ada Example can’t do Weekday group lead on Thu 24 Jan 2030.', '2030-01-24' ),
				'talk:t1:speaker'    => array( array( 'p-cora' ), 'public_talk', 'Ada Example can’t do No. 8 Seek Peace (Speaker) on Sun 27 Jan 2030.', '2030-01-27' ),
			) as $target => [ $expected, $category, $body, $date ]
		) {
			$this->inbox->items = array();
			$notice_id          = $this->cannotDo( $ada, $target );
			self::assertSame( $expected, $this->told(), $target );
			self::assertSame( array(), $this->errors, $target );

			foreach ( $devices as $who => $device ) {
				// The same people find it under More > Requests, and nobody else is told.
				$requests = self::ok( $this->send( $device, 'GET', '/assignment-notices' ) )->json;
				$listed   = array_column( $requests['publisherNotices'], null, 'id' );
				self::assertSame( in_array( $who, $expected, true ), isset( $listed[ $notice_id ] ), "$target $who" );

				$inbox = self::ok( $this->send( $device, 'GET', '/inbox' ) )->json;
				if ( ! in_array( $who, $expected, true ) ) {
					self::assertSame( array( array(), 0 ), array( $inbox['items'], $inbox['unreadCount'] ), "$target $who" );
					continue;
				}
				self::assertSame( 1, $inbox['unreadCount'] );
				$item = $inbox['items'][0];
				self::assertMatchesRegularExpression( '/^[a-f0-9]{31}-[a-f0-9]{32}$/', $item['id'] );
				self::assertSame(
					array( 'publisher_request', $category, 'A publisher can’t do a part', $body, 'assignments', $date, null, null ),
					array( $item['kind'], $item['category'], $item['title'], $item['body'], $item['targetTab'], $item['occurrenceDate'], $item['previousDate'], $item['readAt'] ),
					"$target $who"
				);
				// No reason, nor that there is one, and nothing the apps do not know.
				self::assertStringNotContainsString( 'operation', (string) json_encode( $inbox ) );
				self::assertArrayNotHasKey( 'requestId', $item );
			}
		}
	}

	public function test_only_the_account_that_holds_the_capability_in_every_group_is_told_about_a_part(): void {
		$this->partsWorld();
		$ada = $this->publisherDevice( 'p-ada', 'web' );

		// A Coordinator whose account covers one of the two groups cannot open the Requests list.
		$this->db->userGroups[ self::COORDINATOR ] = array( 1 );
		$this->cannotDo( $ada, 'service:v1' );
		self::assertSame( array( 'p-sid' ), $this->told() );

		// Nor can one whose account has lost the capability, whatever its role is called.
		$this->inbox->items                                                                  = array();
		$this->db->userGroups[ self::COORDINATOR ]                                           = array( 1, 2 );
		$GLOBALS['clm_test_users'][ self::COORDINATOR ]->caps[ Capabilities::MANAGE_MEETING_PROGRAM ] = false;
		$this->cannotDo( $ada, 'meeting:a1' );
		self::assertSame( array(), $this->told() );
	}

	public function test_a_service_overseer_who_is_also_the_talk_coordinator_hears_about_public_talks(): void {
		$this->partsWorld();
		// The duty is read from the database, as when he opens the Requests list himself.
		( new ReflectionProperty( Special_Assignments::class, 'validity_cache' ) )->setValue( null, array() );
		$this->db->intercept[] = static function ( string $method, string $query, array $args ): mixed {
			if ( ! is_string( $args[0] ?? null ) || ! str_ends_with( $args[0], 'clm_assignment_notices' ) ) {
				return SignedDeviceWpdb::pass();
			}
			// Answered just before the notice is saved, after the access lock cleared earlier answers.
			( new ReflectionProperty( Special_Assignments::class, 'validity_cache' ) )->setValue( null, array( self::SERVICE => array( Special_Assignments::TALK_COORDINATOR => true ) ) );
			return SignedDeviceWpdb::pass();
		};
		$this->cannotDo( $this->publisherDevice( 'p-ada' ), 'talk:t1:speaker' );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
	}

	public function test_the_person_who_asked_is_never_told_and_nobody_is_told_twice(): void {
		$this->partsWorld();
		// The Coordinator can't do his own part: the Service Overseer hears of it, he does not.
		$this->cannotDo( $this->adminDevice( self::COORDINATOR, 'web' ), 'service:v2' );
		self::assertSame( array( 'p-sid' ), $this->told() );
		// And the other way round, on the same device kind that sends it.
		$this->inbox->items = array();
		$this->cannotDo( $this->adminDevice( self::SERVICE ), 'service:v3' );
		self::assertSame( array( 'p-cora' ), $this->told() );

		// One account with both roles, and a second account linked to the same person.
		$this->inbox->items = array();
		$this->account( self::COORDINATOR, array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER ) );
		$this->link( self::SERVICE, 'p-cora' );
		$this->cannotDo( $this->publisherDevice( 'p-ada' ), 'service:v1' );
		self::assertSame( array( 'p-cora' ), $this->told() );
	}

	public function test_an_unlinked_account_and_someone_who_left_or_is_inactive_get_nothing(): void {
		$inner = $this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		unset( $this->db->links[ self::COORDINATOR ] );
		$this->cannotDo( $ada, 'service:v1' );
		self::assertSame( array( 'p-sid' ), $this->told() );

		$this->inbox->items = array();
		$this->link( self::COORDINATOR, 'p-cora' );
		// Her last day was yesterday; his is today, so he is still told.
		$this->inbox->leaveDates = array(
			'p-cora' => '2030-01-06',
			'p-sid'  => '2030-01-07',
		);
		$inner->notices = array();
		$this->cannotDo( $ada, 'service:v1' );
		self::assertSame( array( 'p-sid' ), $this->told() );

		$this->inbox->items          = array();
		$this->inbox->leaveDates     = array();
		$this->db->currentPublishers = array_values( array_diff( $this->db->currentPublishers, array( 'p-sid' ) ) );
		$inner->notices              = array();
		$this->cannotDo( $ada, 'service:v1' );
		self::assertSame( array( 'p-cora' ), $this->told() );
	}

	public function test_each_box_turns_one_person_off_and_no_box_turns_the_kind_off(): void {
		$inner = $this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		foreach (
			array(
				array( array( 'coordinator', 'serviceOverseer' ), array( 'p-cora', 'p-sid' ) ),
				array( array( 'coordinator' ), array( 'p-cora' ) ),
				array( array( 'serviceOverseer' ), array( 'p-sid' ) ),
				array( array(), array() ),
			) as [ $chosen, $expected ]
		) {
			$this->inbox->items = array();
			$inner->notices     = array();
			$this->choose( array( Request_Notices::PUBLISHER_REQUESTS => $chosen ) );
			$this->cannotDo( $ada, 'service:v1' );
			self::assertSame( $expected, $this->told(), implode( ',', $chosen ) );
		}
		// What cannot be read as a choice counts as none made: everyone offered.
		foreach ( array( '{', '"nobody"', '{"publisherRequests":["secretary"],"territoryRequests":[]}', '{"publisherRequests":[]}' ) as $stored ) {
			$this->inbox->items    = array();
			$inner->notices        = array();
			$this->inbox->settings = array( Request_Notices::SETTING => $stored );
			$this->cannotDo( $ada, 'service:v1' );
			self::assertSame( array( 'p-cora', 'p-sid' ), $this->told(), $stored );
		}
	}

	public function test_sending_again_tells_nobody_twice_and_a_new_notice_is_told_anew(): void {
		$this->partsWorld();
		$ada       = $this->publisherDevice( 'p-ada' );
		$notice_id = $this->cannotDo( $ada, 'service:v1' );
		$items     = $this->inbox->items;

		// The phone sends again because the answer was lost.
		$again = $this->send( $ada, 'POST', '/assignment-notices', '{"reason":"I have an operation that week","target":"service:v1"}' );
		self::assertSame( array( 409, 'clm_notice_exists' ), array( $again->status, $again->errorCode ) );
		self::assertSame( $items, $this->inbox->items );
		// Even a second pass over the same notice changes nothing.
		Request_Notices::publisher_request_sent( $notice_id );
		self::assertSame( $items, $this->inbox->items );
		self::assertSame( array(), $this->errors );

		// Taken back and sent once more: a new notice, and one unread item each.
		self::ok( $this->send( $ada, 'POST', "/assignment-notices/$notice_id/withdraw" ) );
		self::assertSame( array(), $this->inbox->items );
		self::assertNotSame( $notice_id, $this->cannotDo( $ada, 'service:v1' ) );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
	}

	public function test_an_unread_notice_goes_when_it_is_withdrawn_or_handled_and_a_read_one_stays(): void {
		$this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada', 'web' );
		$cora  = $this->adminDevice( self::COORDINATOR );
		$sid   = $this->adminDevice( self::SERVICE, 'web' );
		$first = $this->cannotDo( $ada, 'service:v1' );
		$other = $this->cannotDo( $ada, 'meeting:a1' );

		// Sid reads his before Ada takes it back; Cora had not.
		$item = self::ok( $this->send( $sid, 'GET', '/inbox' ) )->json['items'][0];
		self::ok( $this->send( $sid, 'POST', '/inbox/' . $item['id'] . '/read', '{}' ) );
		self::ok( $this->send( $ada, 'POST', "/assignment-notices/$first/withdraw", '{}' ) );
		$his = self::ok( $this->send( $sid, 'GET', '/inbox' ) )->json;
		self::assertSame( array( array( $item['id'] ), 0 ), array( array_column( $his['items'], 'id' ), $his['unreadCount'] ) );
		$hers = self::ok( $this->send( $cora, 'GET', '/inbox' ) )->json;
		self::assertSame( array( 1, 1 ), array( count( $hers['items'] ), $hers['unreadCount'] ) );
		self::assertSame( 'midweek_part', $hers['items'][0]['category'] );

		// Handled on another administrator's phone: the Secretary schedules midweek parts too.
		$before = Notifications::version_for_participant( 'p-cora' );
		self::ok( $this->send( $this->adminDevice( self::SECRETARY ), 'POST', "/assignment-notices/$other/handled" ) );
		self::assertSame( array(), self::ok( $this->send( $cora, 'GET', '/inbox' ) )->json['items'] );
		// The phone's unsigned check sees that something changed, so it takes its alert down.
		self::assertNotSame( $before, Notifications::version_for_participant( 'p-cora' ) );
		// A phone still showing it is told it is gone.
		$gone = $this->send( $cora, 'POST', '/inbox/' . $hers['items'][0]['id'] . '/read' );
		self::assertSame( array( 404, 'clm_not_found' ), array( $gone->status, $gone->errorCode ) );

		// Handled in WordPress.
		$third = $this->cannotDo( $ada, 'support:s1:weekend' );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
		self::ok( $this->browser( self::COORDINATOR, 'POST', "/assignment-notices/$third/handled", '{}' ) );
		self::assertSame( array( 'p-sid' ), $this->told() );
		self::assertSame( array(), $this->errors );
	}

	/** What one administrator's Inbox shows: the categories listed, and the number on the badge. */
	private function inboxOf( SignedDevice $device ): array {
		$inbox = self::ok( $this->send( $device, 'GET', '/inbox' ) )->json;
		return array( array_column( $inbox['items'], 'category' ), $inbox['unreadCount'] );
	}

	public function test_a_notice_is_left_out_while_someone_else_has_the_part_and_shows_again_unread_when_it_goes_back(): void {
		$inner = $this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		$cora  = $this->adminDevice( self::COORDINATOR );
		$sid   = $this->adminDevice( self::SERVICE, 'web' );
		$this->cannotDo( $ada, 'service:v1' );
		$this->cannotDo( $ada, 'meeting:a1' );
		$this->inbox->waiting = array(
			'p-cora' => 1,
			'p-sid'  => 1,
		);
		$before = Notifications::version_for_participant( 'p-sid' );
		$stored = $this->inbox->items;

		// The part is given to Ben by a wrong pick: nothing is written about the notice, and the Requests list hides it.
		$inner->service['v1']['participant_id'] = 'p-ben';
		// The phone's unsigned check sees it before anyone opens the Inbox, and takes its alert down; it writes nothing.
		$hidden = Notifications::version_for_participant( 'p-sid' );
		self::assertNotSame( $before, $hidden );
		self::assertSame( array( array( 'midweek_part' ), 1 ), $this->inboxOf( $cora ) );
		self::assertSame( array( array(), 0 ), $this->inboxOf( $sid ) );
		self::assertSame( $hidden, self::ok( $this->send( $sid, 'GET', '/inbox' ) )->json['version'] );
		// "Mark all read" does not count what it did not show.
		self::assertSame( 0, self::ok( $this->send( $sid, 'POST', '/inbox/read-all' ) )->json['unreadCount'] );
		// Nobody is alerted to an Inbox with nothing new in it; Cora still has the other one.
		self::assertSame(
			array(
				'p-cora' => 1,
				'p-sid'  => 0,
			),
			$this->inbox->waiting
		);
		$this->inbox->waiting['p-sid'] = 1;
		self::assertSame( 0, Notifications::retire_closed_requests(), 'Nothing is deleted while the request is open.' );
		self::assertSame( 0, $this->inbox->waiting['p-sid'] );
		self::assertSame( $stored, $this->inbox->items );

		// The change is undone: the request is open again, and Sid, who never read it, has it again.
		$inner->service['v1']['participant_id'] = 'p-ada';
		self::assertSame( $before, Notifications::version_for_participant( 'p-sid' ) );
		self::assertSame( array( array( 'field_service_meeting' ), 1 ), $this->inboxOf( $sid ) );
		self::assertSame( 2, $this->inboxOf( $cora )[1] );

		// The same while the part itself is gone; its row keeps its id when a revision brings it back.
		$part = $inner->service['v1'];
		unset( $inner->service['v1'] );
		self::assertSame( array( array(), 0 ), $this->inboxOf( $sid ) );
		$inner->service['v1'] = $part;
		self::assertSame( array( array( 'field_service_meeting' ), 1 ), $this->inboxOf( $sid ) );

		// Withdrawn while Ben has it: closed for good, for everyone who had not read it.
		$inner->service['v1']['participant_id'] = 'p-ben';
		self::assertSame( 0, $this->inboxOf( $sid )[1] );
		$notice = array_key_first( $inner->notices );
		$inner->service['v1']['participant_id'] = 'p-ada';
		self::ok( $this->send( $ada, 'POST', "/assignment-notices/$notice/withdraw" ) );
		self::assertSame( array( array(), 0 ), $this->inboxOf( $sid ) );
		self::assertSame( array( 'p-cora' ), $this->told() );
		self::assertSame( array(), $this->errors );
	}

	public function test_a_notice_whose_day_has_passed_leaves_the_inbox(): void {
		$inner = $this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		$this->cannotDo( $ada, 'service:v1' );
		$this->cannotDo( $ada, 'meeting:a1' );
		$this->cannotDo( $ada, 'talk:t1:speaker' );
		$this->inbox->waiting                   = array( 'p-sid' => 1 );
		$inner->service['v1']['participant_id'] = 'p-ben';
		self::assertSame( array( 'p-cora', 'p-cora', 'p-cora', 'p-sid' ), $this->told() );

		// The hourly job finds them in Inboxes nobody opened, the hidden one too, and their alert is not sent.
		$hourly = ( new ReflectionMethod( Jobs::class, 'run_hourly' ) )->getFileName();
		self::assertStringContainsString( 'Notifications::retire_closed_requests()', (string) file_get_contents( (string) $hourly ) );
		$GLOBALS['clm_test_now'] = '2030-01-25 08:00:00';
		self::assertSame( 3, Notifications::retire_closed_requests() );
		self::assertSame( array( 'p-cora' ), $this->told() );
		self::assertSame( array( 'p-sid' => 0 ), $this->inbox->waiting );
		self::assertSame( 0, Notifications::retire_closed_requests() );

		// Reading the Inbox finds one too.
		$GLOBALS['clm_test_now'] = '2030-01-28 08:00:00';
		self::assertSame( array( array(), 0 ), $this->inboxOf( $this->adminDevice( self::COORDINATOR ) ) );
		self::assertSame( array(), $this->told() );
		self::assertSame( array(), $this->errors );
	}

	public function test_an_inbox_still_opens_when_the_requests_behind_it_cannot_be_read(): void {
		$this->partsWorld();
		$this->cannotDo( $this->publisherDevice( 'p-ada' ), 'service:v1' );
		$sid                 = $this->adminDevice( self::SERVICE );
		$this->inbox->broken = 'clm_assignment_notices';
		self::assertSame( array( array( 'field_service_meeting' ), 1 ), $this->inboxOf( $sid ) );
		self::assertNotSame( '', Notifications::version_for_participant( 'p-sid' ) );
		self::assertSame( 0, Notifications::retire_closed_requests() );
		self::assertSame( array( 'notifications_retire:closed_requests_failed' ), array_values( array_unique( $this->errors ) ) );
	}

	public function test_an_unread_notice_follows_a_public_talk_to_its_new_day_and_nobody_is_told_again(): void {
		$inner = $this->partsWorld();
		( new ReflectionProperty( Special_Assignments::class, 'validity_cache' ) )->setValue( null, array() );
		// Sid holds the talk coordinator's duty when Ada's notice is sent, so both are told.
		$this->account( self::SERVICE, array( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_COORDINATOR ) );
		$cora      = $this->adminDevice( self::COORDINATOR );
		$notice_id = $this->cannotDo( $this->publisherDevice( 'p-ada' ), 'talk:t1:speaker' );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
		$item = array_values( array_filter( $this->inbox->items, static fn ( array $row ): bool => 'p-cora' === $row['recipient_participant_id'] ) )[0]['id'];
		self::ok( $this->send( $cora, 'POST', "/inbox/$item/read" ) );
		$ids                           = array_keys( $this->inbox->items );
		$GLOBALS['clm_test_scheduled'] = array();
		$versions                      = static fn (): array => array_map( static fn ( string $who ): string => Notifications::version_for_participant( $who ), array( 'p-sid', 'p-cora' ) );
		$before                        = $versions();
		// Turned off since: the items that are there still follow the talk.
		$this->choose( array( Request_Notices::PUBLISHER_REQUESTS => array() ) );

		$move = static function ( string $from, string $to ) use ( $inner ): void {
			Db::transaction(
				static function () use ( $inner, $from, $to ): void {
					$inner->talks['t1']['date'] = $to;
					Assignment_Notices::move_with_talk( 't1', $from, $to );
				}
			);
		};
		$move( '2030-01-27', '2030-02-03' );
		// The unsigned check of a phone that shows the old day sees that it changed; Cora's has nothing to read again.
		$moved = $versions();
		self::assertNotSame( '', $moved[0] );
		self::assertNotSame( $before[0], $moved[0] );
		self::assertSame( $before[1], $moved[1] );
		self::assertSame( $moved[0], self::ok( $this->send( $this->adminDevice( self::SERVICE ), 'GET', '/inbox' ) )->json['version'] );
		$texts = fn (): array => array_map(
			fn ( SignedDevice $device ): array => array_map( static fn ( array $row ): array => array( $row['body'], $row['occurrenceDate'] ), self::ok( $this->send( $device, 'GET', '/inbox' ) )->json['items'] ),
			array( $this->adminDevice( self::SERVICE ), $cora )
		);
		$said  = static fn ( string $day, string $date ): array => array( array( "Ada Example can’t do No. 8 Seek Peace (Speaker) on $day.", $date ) );
		self::assertSame( array( $said( 'Sun 3 Feb 2030', '2030-02-03' ), $said( 'Sun 27 Jan 2030', '2030-01-27' ) ), $texts(), 'What Cora read stays as she read it.' );
		self::assertSame( '2030-02-03', $this->inbox->items[ array_values( array_diff( $ids, array( $item ) ) )[0] ]['occurrence_date'] );
		self::assertSame( $ids, array_keys( $this->inbox->items ) );
		self::assertSame( array(), $GLOBALS['clm_test_scheduled'], 'No second alert.' );

		// Moved while somebody else is down to speak, and then given back to Ada: still the right day.
		$inner->talks['t1']['speaker_participant_id'] = 'p-ben';
		$move( '2030-02-03', '2030-02-10' );
		self::assertSame( array( array(), $said( 'Sun 27 Jan 2030', '2030-01-27' ) ), $texts() );
		$inner->talks['t1']['speaker_participant_id'] = 'p-ada';
		self::assertSame( $said( 'Sun 10 Feb 2030', '2030-02-10' ), $texts()[0] );
		self::assertSame( '2030-02-10', $inner->notices[ $notice_id ]['occurrence_date'] );
		self::assertSame( array(), $this->errors );

		// An Inbox that cannot be written never undoes the change to the talk.
		$this->inbox->broken = 'clm_notifications';
		$move( '2030-02-10', '2030-02-17' );
		$this->inbox->broken = null;
		self::assertSame( '2030-02-17', $inner->notices[ $notice_id ]['occurrence_date'] );
		self::assertSame( array( 'notifications_rewrite:publisher_request_failed' ), $this->errors );
	}

	public function test_a_notice_that_cannot_be_recorded_never_fails_the_publishers_own_request(): void {
		$inner = $this->partsWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		foreach ( array( 'clm_notifications', 'clm_settings' ) as $broken ) {
			$this->errors         = array();
			$inner->notices       = array();
			$this->inbox->broken  = $broken;
			$answer               = $this->send( $ada, 'POST', '/assignment-notices', '{"reason":"","target":"service:v1"}' );
			$this->inbox->broken  = null;
			self::assertSame( 201, $answer->status, $broken . ' ' . $answer->errorMessage );
			self::assertSame( array( 'service:v1' ), array_column( $answer->json['notices'], 'target' ) );
			self::assertSame( array( 'notifications_record:publisher_request_failed' ), $this->errors, $broken );
			self::assertSame( array(), $this->inbox->items, 'Nobody is told against a choice that could not be read.' );
		}
		// The people cannot be read.
		$this->errors                         = array();
		$inner->notices                       = array();
		$GLOBALS['clm_test_get_users_error']  = 'Users are unreadable.';
		$this->db->userGroups                 = array();
		$answer                               = $this->send( $ada, 'POST', '/assignment-notices', '{"reason":"","target":"service:v1"}' );
		unset( $GLOBALS['clm_test_get_users_error'] );
		self::assertSame( 201, $answer->status );

		// Nor does withdrawing it fail when the Inbox cannot be tidied.
		$this->errors        = array();
		$this->inbox->broken = 'clm_notifications';
		self::ok( $this->send( $ada, 'POST', '/assignment-notices/' . array_key_last( $inner->notices ) . '/withdraw' ) );
		self::assertSame( array( 'notifications_retire:publisher_request_failed' ), $this->errors );
	}

	public function test_a_request_that_is_not_saved_tells_nobody(): void {
		$inner                 = $this->partsWorld();
		$ada                   = $this->publisherDevice( 'p-ada' );
		$this->db->intercept[] = static fn ( string $method, string $table, array $args ): mixed => 'insert' === $method && str_ends_with( $table, 'clm_audit_log' ) && 'assignment_notice.send' === ( $args[0]['action_name'] ?? '' ) ? false : SignedDeviceWpdb::pass();
		self::assertSame( 500, $this->send( $ada, 'POST', '/assignment-notices', '{"reason":"","target":"service:v1"}' )->status );
		self::assertSame( array(), $this->inbox->items );

		// Nothing is written while the request's own transaction is still open.
		$inner->notices = array();
		array_pop( $this->db->intercept );
		$inside                = null;
		$this->db->intercept[] = static function ( string $method, string $table ) use ( &$inside ): mixed {
			if ( 'insert' === $method && str_ends_with( $table, 'clm_notifications' ) ) {
				$inside = Db::in_transaction();
			}
			return SignedDeviceWpdb::pass();
		};
		array_unshift( $this->db->intercept, array_pop( $this->db->intercept ) );
		$this->cannotDo( $ada, 'service:v1' );
		self::assertFalse( $inside );
	}

	/* ------------------------------------------------------------------
	 * Territory requests
	 * ---------------------------------------------------------------- */

	public function test_a_publishers_territory_request_reaches_the_three_who_can_answer_it(): void {
		$this->territoryWorld();
		$ada = $this->publisherDevice( 'p-ada' );
		// MobileApiClient.requestPersonalTerritory() with a note.
		$asked = self::ok( $this->send( $ada, 'POST', '/my-territories/requests', '{"note":"Near my house, 12 Oak Street"}' ), 201 );
		$id    = (string) $asked->json['request']['id'];
		self::assertSame( array( 'p-cora', 'p-sid', 'p-tess' ), $this->told() );
		self::assertSame( array(), $this->errors );

		foreach (
			array(
				'Coordinator'       => $this->adminDevice( self::COORDINATOR ),
				'Service Overseer'  => $this->adminDevice( self::SERVICE, 'web' ),
				'territory servant' => $this->publisherDevice( 'p-tess', 'web' ),
			) as $who => $device
		) {
			// Each of them has the request in their Territories list, where the item opens.
			$state = self::ok( $this->send( $device, 'GET', '/territory-servant' ) )->json;
			self::assertTrue( $state['isTerritoryServant'], $who );
			self::assertSame( array( $id ), array_column( $state['requests'], 'id' ), $who );
			$inbox = self::ok( $this->send( $device, 'GET', '/inbox' ) )->json;
			self::assertSame( 1, $inbox['unreadCount'], $who );
			$item = $inbox['items'][0];
			self::assertSame(
				array( 'territory_request', 'territory', 'Territory card request', 'Ada Example asked for a territory card.', 'assignments', null ),
				array( $item['kind'], $item['category'], $item['title'], $item['body'], $item['targetTab'], $item['occurrenceDate'] ),
				$who
			);
			self::assertStringNotContainsString( 'Oak Street', (string) json_encode( $inbox ) );
		}
		// The Secretary, the group's overseer and Ada herself hear nothing.
		self::assertSame( array(), self::ok( $this->send( $ada, 'GET', '/inbox' ) )->json['items'] );
		// A second request while one is open is refused, and tells nobody.
		$again = $this->send( $ada, 'POST', '/my-territories/requests', '{}' );
		self::assertSame( array( 409, 'clm_request_exists' ), array( $again->status, $again->errorCode ) );
		self::assertCount( 3, $this->inbox->items );
	}

	public function test_a_groups_request_names_the_group_and_its_card_and_goes_only_to_managers_of_that_group(): void {
		$this->territoryWorld();
		$gus = $this->adminDevice( self::OVERSEER );
		// MobileApiClient.requestTerritory() for a named card.
		self::ok( $this->send( $gus, 'POST', '/territory-requests', '{"groupId":1,"note":"For Saturday","territoryId":"terr-1"}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-sid', 'p-tess' ), $this->told() );
		$item = self::ok( $this->send( $this->publisherDevice( 'p-tess' ), 'GET', '/inbox' ) )->json['items'][0];
		self::assertSame( 'Group 1 asked for Territory 11 (Oak Ridge).', $item['body'] );
		self::assertNull( array_values( $this->inbox->items )[0]['subject_participant_id'] );

		// A Service Overseer whose account covers Group 2 only cannot open Group 1's request.
		$this->inbox->items                    = array();
		$this->db->userGroups[ self::SERVICE ] = array( 2 );
		self::ok( $this->send( $gus, 'POST', '/territory-requests', '{"groupId":1,"note":""}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-tess' ), $this->told() );
		// He can open Group 2's, in WordPress, so he is told about that one.
		$this->inbox->items                     = array();
		$this->db->userGroups[ self::OVERSEER ] = array( 2 );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		self::ok( $this->send( $gus, 'POST', '/territory-requests', '{"groupId":2,"note":""}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-sid', 'p-tess' ), $this->told() );
		self::assertContains( 'territory_request', array_column( $this->inbox->items, 'kind' ) );
		self::assertSame( array(), $this->errors );
	}

	public function test_someone_who_answers_card_requests_is_not_told_about_their_own(): void {
		$this->territoryWorld();
		// The territory servant asks for a card of her own.
		self::ok( $this->send( $this->publisherDevice( 'p-tess', 'web' ), 'POST', '/my-territories/requests', '{}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
		// The Service Overseer asks for his group's, from his WordPress account.
		$this->inbox->items = array();
		self::ok( $this->send( $this->adminDevice( self::SERVICE ), 'POST', '/territory-requests', '{"groupId":1,"note":""}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-tess' ), $this->told() );
		// The Coordinator is ticked Territory servant as well: one item.
		$this->inbox->items = array();
		$this->db->servants = array( 'p-tess', 'p-cora' );
		self::ok( $this->send( $this->publisherDevice( 'p-ada' ), 'POST', '/my-territories/requests', '{}' ), 201 );
		self::assertSame( array( 'p-cora', 'p-sid', 'p-tess' ), $this->told() );
	}

	public function test_each_territory_box_is_its_own_and_no_box_turns_territory_requests_off(): void {
		$inner = $this->territoryWorld();
		$ada   = $this->publisherDevice( 'p-ada' );
		foreach (
			array(
				'coordinator'      => array( 'p-cora' ),
				'serviceOverseer'  => array( 'p-sid' ),
				'territoryServant' => array( 'p-tess' ),
				''                 => array(),
			) as $only => $expected
		) {
			$inner->requests    = array();
			$this->inbox->items = array();
			$this->choose( array( Request_Notices::TERRITORY_REQUESTS => '' === $only ? array() : array( $only ) ) );
			self::ok( $this->send( $ada, 'POST', '/my-territories/requests', '{}' ), 201 );
			self::assertSame( $expected, $this->told(), $only );
		}
		// Only the territory servants chosen, and nobody ticked: the overseers are not told instead.
		$inner->requests = array();
		$this->choose( array( Request_Notices::TERRITORY_REQUESTS => array( 'territoryServant' ) ) );
		$this->db->servants = array();
		self::ok( $this->send( $ada, 'POST', '/my-territories/requests', '{}' ), 201 );
		self::assertSame( array(), $this->told() );
	}

	public function test_an_unread_territory_notice_goes_when_the_request_is_answered_on_any_client(): void {
		$inner   = $this->territoryWorld();
		$ada     = $this->publisherDevice( 'p-ada' );
		$tess    = $this->publisherDevice( 'p-tess' );
		$sid     = $this->adminDevice( self::SERVICE );
		$ask     = function () use ( $ada ): string {
			$id = (string) self::ok( $this->send( $ada, 'POST', '/my-territories/requests', '{}' ), 201 )->json['request']['id'];
			self::assertSame( array( 'p-cora', 'p-sid', 'p-tess' ), $this->told() );
			return $id;
		};
		$answers = array(
			'servant tools decline'     => fn ( string $id ): RouteAnswer => $this->send( $tess, 'POST', "/territory-servant/requests/$id/decline" ),
			'servant tools approve'     => fn ( string $id ): RouteAnswer => $this->send( $tess, 'POST', "/territory-servant/requests/$id/approve", '{"assigneeType":"publisher","dateAssigned":"2030-01-07","participantId":"p-ada","territoryId":"terr-1"}' ),
			'administrator phone'       => fn ( string $id ): RouteAnswer => $this->send( $sid, 'POST', "/territory-requests/$id/decline" ),
			'WordPress declines'        => fn ( string $id ): RouteAnswer => $this->browser( self::COORDINATOR, 'POST', "/territory-requests/$id/decline" ),
			'WordPress gives the card'  => fn ( string $id ): RouteAnswer => $this->browser( self::COORDINATOR, 'POST', "/territory-requests/$id/approve", '{"assigneeType":"publisher","serviceYear":"2030","dateAssigned":"2030-01-07","participantId":"p-ada","territoryId":"terr-2"}' ),
		);
		foreach ( $answers as $how => $answer ) {
			$id = $ask();
			self::ok( $answer( $id ) );
			self::assertNotSame( 'open', $inner->requests[ $id ]['status'], $how );
			self::assertSame( array(), $this->inbox->items, $how );
		}
		self::assertSame( array(), $this->errors );

		// What somebody read stays with them; the others' copies go.
		$id   = $ask();
		$item = self::ok( $this->send( $tess, 'GET', '/inbox' ) )->json['items'][0]['id'];
		self::ok( $this->send( $tess, 'POST', "/inbox/$item/read" ) );
		self::ok( $this->send( $sid, 'POST', "/territory-requests/$id/decline" ) );
		self::assertSame( array( 'p-tess' ), $this->told() );
		self::assertSame( 0, self::ok( $this->send( $tess, 'GET', '/inbox' ) )->json['unreadCount'] );

		// An answer the Inbox could not follow is caught when the person opens it.
		$this->inbox->items  = array();
		$id                  = $ask();
		$this->inbox->broken = 'clm_notifications';
		self::ok( $this->send( $sid, 'POST', "/territory-requests/$id/decline" ) );
		$this->inbox->broken = null;
		self::assertSame( array( 'notifications_retire:territory_request_failed' ), $this->errors );
		self::assertSame( array( array(), 0 ), array_values( array_intersect_key( self::ok( $this->send( $tess, 'GET', '/inbox' ) )->json, array_flip( array( 'items', 'unreadCount' ) ) ) ) );
		self::assertSame( array( 'p-cora', 'p-sid' ), $this->told() );
	}

	public function test_what_the_apps_are_sent_matches_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-inbox-v1.json' ), true, 16, JSON_THROW_ON_ERROR )['requestNotices']['items'];
		$this->partsWorld();
		$this->cannotDo( $this->publisherDevice( 'p-ada' ), 'meeting:a1' );
		$sent = self::ok( $this->send( $this->adminDevice( self::COORDINATOR ), 'GET', '/inbox' ) )->json['items'];
		$this->territoryWorld();
		self::ok( $this->send( $this->adminDevice( self::OVERSEER ), 'POST', '/territory-requests', '{"groupId":1,"note":"","territoryId":"terr-1"}' ), 201 );
		$sent = array_merge( $sent, self::ok( $this->send( $this->adminDevice( self::COORDINATOR ), 'GET', '/inbox' ) )->json['items'] );
		self::assertCount( 2, $sent );
		foreach ( $fixture as $index => $expected ) {
			self::assertSame( array_keys( $expected ), array_keys( $sent[ $index ] ) );
			self::assertSame( strlen( $expected['id'] ), strlen( $sent[ $index ]['id'] ) );
			// The id and the time are the site's own.
			unset( $expected['id'], $expected['createdAt'], $sent[ $index ]['id'], $sent[ $index ]['createdAt'] );
			self::assertSame( $expected, $sent[ $index ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Alerts, audit and the setting
	 * ---------------------------------------------------------------- */

	public function test_requests_made_one_after_the_other_give_one_alert_and_one_taken_back_gives_none(): void {
		$this->partsWorld();
		$this->inbox->waiting = array(
			'p-ada'  => 0,
			'p-cora' => 0,
			'p-sid'  => 0,
		);
		$ada    = $this->publisherDevice( 'p-ada', 'web' );
		$before = time();
		$first  = $this->cannotDo( $ada, 'service:v1' );
		// The alert waits two minutes, and the request itself starts no cron run.
		$due = (int) $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ];
		self::assertGreaterThanOrEqual( $before + 120, $due );
		self::assertLessThanOrEqual( time() + 120, $due );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'] );
		$this->cannotDo( $ada, 'meeting:a1' );
		$this->cannotDo( $ada, 'support:s1:weekend' );
		self::assertSame( array( Web_Push::INBOX_HOOK ), $GLOBALS['clm_test_single_events'], 'One event sends them all.' );
		self::assertSame(
			array(
				'p-ada'  => 0,
				'p-cora' => 1,
				'p-sid'  => 1,
			),
			$this->inbox->waiting
		);

		// Taken back before the alert went: Sid has nothing to open, Cora still has.
		self::ok( $this->send( $ada, 'POST', "/assignment-notices/$first/withdraw", '{}' ) );
		self::assertSame( array( 1, 0 ), array( $this->inbox->waiting['p-cora'], $this->inbox->waiting['p-sid'] ) );

		// Any other Inbox update is sent at once, as before, though the requests' event still waits: the
		// part is given to Ada within those two minutes, say. The requests' alerts go along.
		self::assertSame( $due, $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		Web_Push::queue_inbox_updates( array( 'p-ada' ) );
		self::assertLessThanOrEqual( time(), $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		self::assertSame( 1, $GLOBALS['clm_test_cron_spawns'] );
		self::assertSame( 1, $this->inbox->waiting['p-ada'] );
		// One that is due is left alone, also by a request.
		$now = $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ];
		Web_Push::queue_inbox_updates( array( 'p-ada' ) );
		$this->cannotDo( $ada, 'talk:t1:speaker' );
		self::assertSame( $now, $GLOBALS['clm_test_scheduled'][ Web_Push::INBOX_HOOK ] );
		self::assertCount( 2, $GLOBALS['clm_test_single_events'] );
	}

	public function test_a_request_nobody_has_to_answer_any_more_is_not_alerted_when_the_waiting_alerts_go(): void {
		$inner                = $this->partsWorld();
		$this->inbox->waiting = array(
			'p-cora' => 0,
			'p-sid'  => 0,
		);
		$ada = $this->publisherDevice( 'p-ada', 'web' );
		$this->cannotDo( $ada, 'service:v1' );
		$this->cannotDo( $ada, 'meeting:a1' );
		self::assertSame( array( 1, 1 ), array_values( $this->inbox->waiting ) );
		// The Coordinator gives the part to Ben at once, and Ben's own alert starts the delivery.
		$inner->service['v1']['participant_id'] = 'p-ben';
		Web_Push::run_inbox_delivery();
		self::assertSame( 0, $this->inbox->waiting['p-sid'] );
		self::assertSame( array( 'p-cora', 'p-cora', 'p-sid' ), $this->told() );
	}

	public function test_the_audit_log_names_neither_the_people_told_nor_what_they_were_told(): void {
		$inner     = $this->partsWorld();
		$notice_id = $this->cannotDo( $this->publisherDevice( 'p-ada' ), 'service:v1' );
		self::assertSame( array( 'assignment_notice.send' ), array_column( $inner->auditRows, 'action_name' ) );
		self::ok( $this->send( $this->adminDevice( self::COORDINATOR ), 'POST', "/assignment-notices/$notice_id/handled" ) );
		$logged = (string) json_encode( $inner->auditRows );
		foreach ( array( 'Ada', 'Example', 'operation', 'p-sid', 'p-cora', 'Weekday' ) as $private ) {
			self::assertStringNotContainsString( $private, $logged );
		}
		self::assertSame( array( 'assignment_notice.send', 'assignment_notice.handled' ), array_column( $inner->auditRows, 'action_name' ) );
	}

	public function test_wordpress_saves_who_is_told_and_says_how_many_that_is(): void {
		$inner = new RouteEndToEndSettingsWpdb();
		$db    = new SignedDeviceWpdb( $inner );
		$db->activeGroups      = array( 1, 2 );
		$db->userGroups        = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SERVICE     => array( 1, 2 ),
		);
		$db->currentPublishers = array( 'p-cora', 'p-tess', 'p-tom' );
		$db->servants          = array( 'p-tess', 'p-tom' );
		$this->db              = $db;
		// Nobody but the Coordinator is linked to a publisher.
		$this->link( self::COORDINATOR, 'p-cora' );
		$tables          = new InboxTables( $db );
		$db->intercept   = array(
			static fn ( string $method, string $query, array $args, array $call ): mixed => is_string( $args[0] ?? null ) && str_ends_with( $args[0], 'clm_settings' ) ? SignedDeviceWpdb::pass() : $tables( $method, $query, $args, $call ),
		);
		$GLOBALS['wpdb'] = $db;
		$everyone        = array(
			'publisherRequests' => array( 'coordinator', 'serviceOverseer' ),
			'territoryRequests' => array( 'coordinator', 'serviceOverseer', 'territoryServant' ),
		);

		// A site that upgrades has saved nothing: every box is ticked.
		$read = self::ok( $this->browser( self::COORDINATOR, 'GET', '/settings' ) )->json;
		self::assertSame( $everyone, $read['requestNotices'] );
		self::assertSame(
			array(
				'publisherRequests' => array(
					'coordinator'     => 1,
					'serviceOverseer' => 0,
				),
				'territoryRequests' => array(
					'coordinator'      => 1,
					'serviceOverseer'  => 0,
					'territoryServant' => 2,
				),
			),
			$read['requestNoticeRecipients']
		);

		// The form sends both rows; the order it ticks them in does not matter.
		$chosen = '{"requestNotices":{"territoryRequests":["territoryServant","coordinator"],"publisherRequests":[]}}';
		$saved  = self::ok( $this->browser( self::COORDINATOR, 'PUT', '/settings', $chosen ) )->json;
		$kept   = array(
			'publisherRequests' => array(),
			'territoryRequests' => array( 'coordinator', 'territoryServant' ),
		);
		self::assertSame( $kept, $saved['requestNotices'] );
		self::assertSame( $kept, self::ok( $this->browser( self::COORDINATOR, 'GET', '/settings' ) )->json['requestNotices'] );
		self::assertSame( $kept, Request_Notices::chosen() );
		self::assertSame( 0, $inner->rows['requestNotices']['is_encrypted'] );
		// The audit event names the setting, not the choice.
		$audit = array_values( array_filter( $inner->audits, static fn ( array $row ): bool => 'settings.update' === $row['action_name'] ) );
		self::assertCount( 1, $audit );
		self::assertStringContainsString( 'requestNotices', (string) json_encode( $audit ) );
		self::assertStringNotContainsString( 'territoryServant', (string) json_encode( $audit ) );

		// A Settings page opened before the upgrade saves its own fields and leaves the choice alone.
		self::ok( $this->browser( self::COORDINATOR, 'PUT', '/settings', '{"reportReminderHour":18}' ) );
		self::assertSame( $kept, Request_Notices::chosen() );

		foreach (
			array(
				'a role nobody offers'         => '{"publisherRequests":["secretary"],"territoryRequests":[]}',
				'servants for publisher parts' => '{"publisherRequests":["territoryServant"],"territoryRequests":[]}',
				'one row missing'              => '{"publisherRequests":[]}',
				'a row nobody knows'           => '{"publisherRequests":[],"territoryRequests":[],"awayDates":[]}',
				'a name instead of a list'     => '{"publisherRequests":"coordinator","territoryRequests":[]}',
				'a switch'                     => 'false',
			) as $case => $value
		) {
			self::assertSame( 400, $this->browser( self::COORDINATOR, 'PUT', '/settings', '{"requestNotices":' . $value . '}' )->status, $case );
		}
		self::assertSame( $kept, Request_Notices::chosen() );
		self::assertSame( 403, $this->browser( self::SERVICE, 'PUT', '/settings', $chosen )->status );

		// The people cannot be read: the page still opens, without numbers.
		$db->userGroups = array( self::COORDINATOR => array( 1, 2 ) );
		$db->intercept[] = static fn ( string $method, string $query ): mixed => SignedDeviceWpdb::pass();
		array_unshift( $db->intercept, static function ( string $method, string $query ) use ( $db ): mixed {
			if ( 'get_results' === $method && str_contains( $query, 'WHERE l.participant_id IS NOT NULL AND l.wp_user_id IN (' ) ) {
				$db->last_error = 'The links are unreadable.';
				return null;
			}
			return SignedDeviceWpdb::pass();
		} );
		$read = self::ok( $this->browser( self::COORDINATOR, 'GET', '/settings' ) )->json;
		self::assertNull( $read['requestNoticeRecipients'] );
		self::assertSame( $kept, $read['requestNotices'] );
	}

	public function test_settings_counts_nobody_for_publishers_requests_who_lacks_one_of_the_groups(): void {
		$db                    = new SignedDeviceWpdb( new RouteEndToEndSettingsWpdb() );
		$db->activeGroups      = array( 1, 2 );
		$db->userGroups        = array( self::SERVICE => array( 1, 2 ) );
		$db->currentPublishers = array( 'p-sid' );
		$this->db              = $db;
		$this->link( self::SERVICE, 'p-sid' );
		$db->intercept   = array( new InboxTables( $db ) );
		$GLOBALS['wpdb'] = $db;
		$counted         = static fn (): array => array_column( Request_Notices::recipient_counts() ?? array(), 'serviceOverseer' );
		self::assertSame( array( 1, 1 ), $counted() );
		// Without Group 2 no publisher's request of any kind reaches him; Group 1's card requests still do.
		$db->userGroups = array( self::SERVICE => array( 1 ) );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		self::assertSame( array( 0, 1 ), $counted() );
	}

	public function test_version_for_participant_uses_indexed_request_id_without_decrypting_and_falls_back_for_legacy_rows(): void {
		$this->partsWorld();
		$ada       = $this->publisherDevice( 'p-ada', 'android' );
		$notice_id = $this->cannotDo( $ada, 'meeting:a1' );

		$cora_items = array_values( array_filter( $this->inbox->items, static fn ( array $row ): bool => 'p-cora' === $row['recipient_participant_id'] ) );
		self::assertCount( 1, $cora_items );
		self::assertSame( $notice_id, $cora_items[0]['request_id'] );
		$item_id = (string) $cora_items[0]['id'];

		// Baseline version hash from legacy row (request_id IS NULL -> decrypt fallback).
		$this->inbox->items[ $item_id ]['request_id'] = null;
		$legacy_version                               = Notifications::version_for_participant( 'p-cora' );
		self::assertNotSame( '', $legacy_version );

		// Migrated row (request_id populated) returns the exact same hash and never decrypts payload_encrypted.
		$this->inbox->items[ $item_id ]['request_id']        = $notice_id;
		$saved_ciphertext                                    = $this->inbox->items[ $item_id ]['payload_encrypted'];
		$this->inbox->items[ $item_id ]['payload_encrypted'] = 'corrupted-ciphertext-would-fail-decryption';

		$queries = array();
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( &$queries ): mixed {
				$queries[] = $query;
				unset( $method, $args );
				return SignedDeviceWpdb::pass();
			}
		);
		$indexed_version = Notifications::version_for_participant( 'p-cora' );
		self::assertSame( $legacy_version, $indexed_version );
		self::assertSame( array(), $this->errors );

		// The unread-request SELECT must not even request payload_encrypted when request_id is populated.
		$unread_selects = array_values(
			array_filter(
				$queries,
				static fn ( string $q ): bool => str_contains( $q, 'WHERE recipient_participant_id IN (' ) && str_contains( $q, 'AND kind IN (' )
			)
		);
		self::assertCount( 1, $unread_selects );
		self::assertStringContainsString( 'request_id', $unread_selects[0] );
		self::assertStringNotContainsString( 'payload_encrypted', $unread_selects[0] );

		// Restore valid ciphertext and verify legacy row with request_id NULL and omitted payload_encrypted batch-fetches it.
		$this->inbox->items[ $item_id ]['payload_encrypted'] = $saved_ciphertext;
		$this->inbox->items[ $item_id ]['request_id']        = null;
		$inbox                                               = $this->inbox;
		$batch_fetched                                       = 0;
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( $inbox, &$batch_fetched ): mixed {
				if ( 'get_results' === $method && str_contains( $query, 'SELECT id, recipient_participant_id, kind, request_id FROM %i WHERE recipient_participant_id IN (' ) ) {
					$rows = $inbox( $method, $query, $args, array() );
					return array_map(
						static fn ( array $r ): array => array(
							'id'                       => $r['id'],
							'recipient_participant_id' => $r['recipient_participant_id'],
							'kind'                     => $r['kind'],
							'request_id'               => $r['request_id'],
						),
						$rows
					);
				}
				if ( 'get_results' === $method && str_contains( $query, 'SELECT id, payload_encrypted FROM %i WHERE id IN (' ) ) {
					++$batch_fetched;
				}
				return SignedDeviceWpdb::pass();
			}
		);
		self::assertSame( $legacy_version, Notifications::version_for_participant( 'p-cora' ) );
		self::assertSame( 1, $batch_fetched );
	}

	public function test_open_requests_checks_all_four_kinds_without_joining_meeting_parts_or_querying_participants(): void {
		$inner = $this->partsWorld();
		// Add a cart_group service assignment and a cancelled public talk to verify exact held semantics.
		$inner->service['v-cart']  = array(
			'id'              => 'v-cart',
			'participant_id'  => 'p-ada',
			'kind'            => \CLM\OverseerSuite\Domain\Service_Schedule::CART_GROUP,
			'assignment_date' => '2030-01-24',
		);
		$inner->talks['t-cancel']  = array(
			'id'                               => 't-cancel',
			'date'                             => '2030-01-27',
			'title'                            => 'Cancelled Talk',
			'talk_number'                      => 9,
			'status'                           => 'cancelled',
			'speaker_participant_id'           => 'p-ada',
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
		$inner->meetingParts['a2'] = array(
			'id'             => 'a2',
			'participant_id' => 'p-ben',
			'role'           => 'student',
			'title'          => 'Initial Call',
			'week_id'        => 'week-3',
		);

		$inner->notices = array(
			'n-midweek-held'      => array(
				'id'              => 'n-midweek-held',
				'participant_id'  => 'p-ada',
				'kind'            => 'midweek',
				'assignment_id'   => 'a1',
				'occurrence'      => '',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-midweek-hidden'    => array(
				'id'              => 'n-midweek-hidden',
				'participant_id'  => 'p-ada',
				'kind'            => 'midweek',
				'assignment_id'   => 'a2',
				'occurrence'      => '',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-support-held'      => array(
				'id'              => 'n-support-held',
				'participant_id'  => 'p-ada',
				'kind'            => 'support',
				'assignment_id'   => 's1',
				'occurrence'      => 'midweek',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-service-held'      => array(
				'id'              => 'n-service-held',
				'participant_id'  => 'p-ada',
				'kind'            => 'service',
				'assignment_id'   => 'v1',
				'occurrence'      => '',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-service-cart'      => array(
				'id'              => 'n-service-cart',
				'participant_id'  => 'p-ada',
				'kind'            => 'service',
				'assignment_id'   => 'v-cart',
				'occurrence'      => '',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-talk-held'         => array(
				'id'              => 'n-talk-held',
				'participant_id'  => 'p-ada',
				'kind'            => 'public_talk',
				'assignment_id'   => 't1',
				'occurrence'      => 'speaker',
				'occurrence_date' => '2030-01-27',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-talk-cancelled'    => array(
				'id'              => 'n-talk-cancelled',
				'participant_id'  => 'p-ada',
				'kind'            => 'public_talk',
				'assignment_id'   => 't-cancel',
				'occurrence'      => 'speaker',
				'occurrence_date' => '2030-01-27',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			),
			'n-closed-withdrawn'  => array(
				'id'              => 'n-closed-withdrawn',
				'participant_id'  => 'p-ada',
				'kind'            => 'midweek',
				'assignment_id'   => 'a1',
				'occurrence'      => '',
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => '2030-01-07 10:05:00',
				'handled_at'      => null,
			),
		);

		$ids      = array_keys( $inner->notices );
		$expected = array_map( static fn ( array $n ): bool => $n['held'], Assignment_Notices::open_by_id( $ids ) );

		$executed = array();
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( &$executed ): mixed {
				$executed[] = array(
					'query' => $query,
					'args'  => $args,
				);
				unset( $method );
				return SignedDeviceWpdb::pass();
			}
		);

		$actual = Request_Notices::open_requests( Notifications::PUBLISHER_REQUEST, $ids );
		self::assertSame( $expected, $actual );
		self::assertSame(
			array(
				'n-midweek-held'   => true,
				'n-midweek-hidden' => false,
				'n-support-held'   => true,
				'n-service-held'   => true,
				'n-service-cart'   => false,
				'n-talk-held'      => true,
				'n-talk-cancelled' => false,
			),
			$actual
		);

		foreach ( $executed as $entry ) {
			$joined = $entry['query'] . ' ' . implode( ' ', array_map( 'strval', $entry['args'] ) );
			self::assertStringNotContainsString( 'clm_meeting_parts', $joined, 'open_requests() must not join meeting_parts.' );
			self::assertStringNotContainsString( 'clm_participants', $joined, 'open_requests() must not query participants.' );
		}
	}

	public function test_retire_closed_requests_mark_all_read_and_push_delivery_check_open_requests_at_most_once(): void {
		$inner                = $this->partsWorld();
		$this->inbox->waiting = array(
			'p-cora' => 0,
			'p-sid'  => 0,
		);
		$ada                  = $this->publisherDevice( 'p-ada', 'web' );
		$this->cannotDo( $ada, 'service:v1' );
		$this->cannotDo( $ada, 'meeting:a1' );
		// Reassign service:v1 so one request is hidden.
		$inner->service['v1']['participant_id'] = 'p-ben';

		$open_checks = 0;
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( &$open_checks ): mixed {
				$table = (string) ( $args[0] ?? '' );
				if ( 'get_results' === $method && str_ends_with( $table, 'clm_assignment_notices' ) && str_contains( $query, 'occurrence_date >= %s AND id IN (' ) ) {
					++$open_checks;
				}
				return SignedDeviceWpdb::pass();
			}
		);

		// 1. Notifications::retire_closed_requests() runs not_waiting() once.
		$open_checks = 0;
		Notifications::retire_closed_requests();
		self::assertSame( 1, $open_checks, 'retire_closed_requests() should evaluate open requests once.' );

		// 2. Web_Push::run_inbox_delivery() runs not_waiting() once (not twice with forget_read_inboxes()).
		$this->inbox->waiting['p-cora'] = 1;
		$this->inbox->waiting['p-sid']  = 1;
		$open_checks                    = 0;
		Web_Push::run_inbox_delivery();
		self::assertSame( 1, $open_checks, 'Web_Push::run_inbox_delivery() should evaluate open requests once.' );
		self::assertSame( 0, $this->inbox->waiting['p-sid'] );

		// 3. Notifications::mark_all_read() runs left_out() / not_waiting() once.
		$open_checks = 0;
		Notifications::mark_all_read( 'p-cora' );
		self::assertSame( 1, $open_checks, 'mark_all_read() should evaluate open requests once.' );
	}

	public function test_benchmark_200_unread_request_notifications_zero_polling_decryptions_and_fewer_queries(): void {
		$inner = $this->partsWorld();
		$count = 200;
		$ids   = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$notice_id = sprintf( 'bench-req-%03d', $i );
			$ids[]     = $notice_id;
			$kind_mod  = $i % 4;
			if ( 0 === $kind_mod ) {
				$kind          = 'midweek';
				$assignment_id = 'a1';
				$occurrence    = '';
			} elseif ( 1 === $kind_mod ) {
				$kind          = 'support';
				$assignment_id = 's1';
				$occurrence    = 'midweek';
			} elseif ( 2 === $kind_mod ) {
				$kind          = 'service';
				$assignment_id = 'v1';
				$occurrence    = '';
			} else {
				$kind          = 'public_talk';
				$assignment_id = 't1';
				$occurrence    = 'speaker';
			}
			$inner->notices[ $notice_id ] = array(
				'id'              => $notice_id,
				'participant_id'  => 'p-ada',
				'kind'            => $kind,
				'assignment_id'   => $assignment_id,
				'occurrence'      => $occurrence,
				'occurrence_date' => '2030-01-24',
				'withdrawn_at'    => null,
				'handled_at'      => null,
			);
			$item_id                      = sprintf( 'bench-notif-%03d', $i );
			$payload                      = array(
				'title'          => 'Publisher request',
				'body'           => 'Ada Example cannot do part.',
				'targetTab'      => 'assignments',
				'occurrenceDate' => '2030-01-24',
				'previousDate'   => null,
				'month'          => null,
				'year'           => null,
				'requestId'      => $notice_id,
			);
			$this->inbox->items[ $item_id ] = array(
				'id'                       => $item_id,
				'recipient_participant_id' => 'p-cora',
				'kind'                     => Notifications::PUBLISHER_REQUEST,
				'category'                 => 'request',
				'subject_participant_id'   => 'p-ada',
				'occurrence_date'          => '2030-01-24',
				'request_id'               => null,
				'payload_encrypted'        => \CLM\OverseerSuite\Domain\Security::encrypt_json( $payload, Notifications::AEAD_PURPOSE, $item_id, null ),
				'created_at'               => sprintf( '2030-01-07 10:%02d:%02d', intdiv( $i, 60 ), $i % 60 ),
				'read_at'                  => null,
			);
		}

		$query_log = array();
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( &$query_log ): mixed {
				$query_log[] = $query . ' ' . implode( ' ', array_map( 'strval', $args ) );
				unset( $method );
				return SignedDeviceWpdb::pass();
			}
		);

		// Baseline measurement: legacy rows (request_id IS NULL -> 200 decryptions) + open_by_id() (joins meeting_parts & queries participants).
		$query_log      = array();
		$baseline_start = hrtime( true );
		$baseline_dec   = 0;
		foreach ( $this->inbox->items as $row ) {
			$decoded = \CLM\OverseerSuite\Domain\Security::decrypt_json( (string) $row['payload_encrypted'], Notifications::AEAD_PURPOSE, (string) $row['id'], null );
			self::assertIsString( $decoded['requestId'] );
			++$baseline_dec;
		}
		Assignment_Notices::open_by_id( $ids );
		$baseline_version = Notifications::version_for_participant( 'p-cora' );
		$baseline_ms      = ( hrtime( true ) - $baseline_start ) / 1e6;
		$baseline_queries = count( $query_log );
		$baseline_joins   = count( array_filter( $query_log, static fn ( string $q ): bool => str_contains( $q, 'clm_meeting_parts' ) || str_contains( $q, 'clm_participants' ) ) );

		// Patched measurement: migrated rows (request_id populated -> 0 decryptions) + open_held_by_id().
		foreach ( $this->inbox->items as $item_id => $row ) {
			$index                                               = (int) substr( (string) $item_id, -3 );
			$this->inbox->items[ $item_id ]['request_id']        = sprintf( 'bench-req-%03d', $index );
			$this->inbox->items[ $item_id ]['payload_encrypted'] = 'corrupted-ciphertext-proving-zero-decryptions';
		}
		$query_log     = array();
		$patched_start = hrtime( true );
		$patched_ver   = Notifications::version_for_participant( 'p-cora' );
		$patched_ms    = ( hrtime( true ) - $patched_start ) / 1e6;
		$patched_q     = count( $query_log );
		$patched_joins = count( array_filter( $query_log, static fn ( string $q ): bool => str_contains( $q, 'clm_meeting_parts' ) || str_contains( $q, 'clm_participants' ) ) );

		self::assertSame( $baseline_version, $patched_ver );
		self::assertSame( $count, $baseline_dec );
		self::assertGreaterThan( 0, $baseline_joins );
		self::assertSame( 0, $patched_joins );
		self::assertLessThan( $baseline_queries, $patched_q );
		self::assertGreaterThan( 0.0, $baseline_ms );
		self::assertGreaterThan( 0.0, $patched_ms );
		self::assertSame( array(), $this->errors );
	}

	public function test_pre_migration_schema_without_request_id_column_falls_back_safely(): void {
		$this->partsWorld();
		$db = $this->db;
		array_unshift(
			$this->db->intercept,
			static function ( string $method, string $query, array $args ) use ( $db ): mixed {
				$table = in_array( $method, array( 'insert', 'update' ), true ) ? $query : (string) ( $args[0] ?? '' );
				if ( str_ends_with( $table, 'clm_notifications' ) ) {
					if ( 'insert' === $method && array_key_exists( 'request_id', $args[0] ?? array() ) ) {
						$db->last_error = "Unknown column 'request_id' in 'field list'";
						return false;
					}
					if ( 'get_results' === $method && str_contains( $query, 'request_id' ) ) {
						$db->last_error = "Unknown column 'request_id' in 'field list'";
						return null;
					}
				}
				return SignedDeviceWpdb::pass();
			}
		);

		$ada = $this->publisherDevice( 'p-ada', 'android' );
		$this->cannotDo( $ada, 'meeting:a1' );
		self::assertNotEmpty( $this->inbox->items );
		foreach ( $this->inbox->items as $row ) {
			self::assertArrayNotHasKey( 'request_id', $row );
		}

		$version = Notifications::version_for_participant( 'p-cora' );
		self::assertNotSame( '', $version );
		self::assertSame( 0, Notifications::retire_closed_requests() );
		self::assertSame( array(), $this->errors );
	}
}
