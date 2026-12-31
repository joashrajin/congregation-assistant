<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MeetingsWpdb.php';

/**
 * Meetings for field service: the contract fixture, group scoping, the
 * conductor rules, optimistic locking and the encrypted details.
 */
final class FieldServiceMeetingsTest extends TestCase {
	private const SECRETARY      = 701;
	private const GROUP_OVERSEER = 702;
	private const GROUP_TWO_OVERSEER = 703;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MeetingsWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb  = $GLOBALS['wpdb'];
		$this->originalNow   = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		// Monday 11 January 2027, the fixture's today.
		$GLOBALS['clm_test_now'] = '2027-01-11 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db         = new MeetingsWpdb();
		$this->db->groups = array(
			1 => MeetingsWpdb::group( 1, 'Group 1' ),
			2 => MeetingsWpdb::group( 2, 'Group 2' ),
			3 => MeetingsWpdb::group( 3, 'Retired group', 0 ),
		);
		$this->db->participants = array(
			'participant-elder-1'   => MeetingsWpdb::person( 'participant-elder-1', 'Alan', 'Elder', 1, array( 'is_elder' => 1 ) ),
			'participant-servant-2' => MeetingsWpdb::person( 'participant-servant-2', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) ),
			'participant-elder-3'   => MeetingsWpdb::person( 'participant-elder-3', 'Carl', 'Elder', 2, array( 'is_elder' => 1 ) ),
			'participant-sister-4'  => MeetingsWpdb::person( 'participant-sister-4', 'Dora', 'Publisher', 1, array( 'gender' => 'F' ) ),
			'participant-pub-5'     => MeetingsWpdb::person( 'participant-pub-5', 'Evan', 'Publisher', 1 ),
		);
		$this->db->userGroups = array(
			self::SECRETARY      => array( 1, 2 ),
			self::GROUP_OVERSEER => array( 1 ),
		);
		$GLOBALS['wpdb']                             = $this->db;
		$GLOBALS['clm_test_users'][ self::SECRETARY ] = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ] = $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->signIn( self::SECRETARY );
		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		$this->resetGroupCache();
	}

	public function test_schema_declares_both_tables_without_a_territory_and_as_group_owned(): void {
		self::assertSame( '1.0.94', Installer::SCHEMA_VERSION );
		self::assertSame( 'wp_clm_field_service_meeting_arrangements', Installer::table( 'field_service_meeting_arrangements' ) );
		self::assertSame( 'wp_clm_field_service_meeting_occurrences', Installer::table( 'field_service_meeting_occurrences' ) );
		self::assertContains( 'field_service_meeting_arrangements', Installer::group_owned_tables() );
		self::assertContains( 'field_service_meeting_occurrences', Installer::group_owned_tables() );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringNotContainsString( 'territory_id varchar(64) NULL,' . "\n\t\t\tactive", $installer );
		$start = strpos( $installer, "CREATE TABLE {\$tables['field_service_meeting_arrangements']}" );
		$end   = strpos( $installer, "CREATE TABLE {\$tables['shepherding_calls']}" );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$ddl = substr( $installer, (int) $start, (int) $end - (int) $start );
		self::assertStringNotContainsString( 'territory', $ddl );
		self::assertStringContainsString( 'UNIQUE KEY uniq_arrangement_date (arrangement_id,occurrence_date)', $ddl );
		self::assertStringContainsString( 'location_label varchar(120) NOT NULL', $ddl );
		self::assertStringContainsString( "'field_service_meeting_occurrences'     => array( 'id', 'arrangement_id', 'conductor_participant_id' ),", $installer );
	}

	public function test_routes_scopes_and_body_keys_match_the_fixture_and_add_no_scope(): void {
		$mobile_routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$routes        = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$mobile        = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path = str_replace( '{id}', '(?P<id>[A-Za-z0-9_-]{1,64})', str_replace( '{overrideId}', '(?P<id>[A-Za-z0-9_-]{1,64})', (string) $route['path'] ) );
			if ( str_starts_with( $path, '/clm-mobile/v1' ) ) {
				$local = substr( $path, strlen( '/clm-mobile/v1' ) );
				self::assertMatchesRegularExpression(
					'#' . preg_quote( "'" . $local . "',\n\t\t\t'" . $route['method'] . "',\n\t\t\t'" . $route['scope'] . "'", '#' ) . '#',
					$mobile_routes,
					$name
				);
				if ( isset( $route['bodyKeys'] ) ) {
					$chunk = substr( $mobile_routes, (int) strpos( $mobile_routes, "'" . $local . "',\n\t\t\t'" . $route['method'] . "'" ), 900 );
					self::assertSame( 1, preg_match( '/Controller::body\(\s*\$request,\s*array\(([^)]*)\)/', $chunk, $keys ), $name );
					preg_match_all( "/'(\\w+)'/", $keys[1], $names );
					self::assertSame( $route['bodyKeys'], $names[1], $name );
				}
			} else {
				$local = substr( $path, strlen( '/clm/v1' ) );
				self::assertStringContainsString( "'" . $local . "',\n\t\t\t'" . $route['method'] . "',\n\t\t\tCapabilities::MANAGE_FIELD_SERVICE", $routes, $name );
			}
		}
		self::assertSame( $this->fixture['routes']['saveArrangement']['bodyKeys'], Field_Service_Meetings::ARRANGEMENT_KEYS );
		self::assertSame( $this->fixture['routes']['saveDate']['bodyKeys'], Field_Service_Meetings::DATE_KEYS );
		self::assertStringNotContainsString( 'field-service-meetings:', $mobile );
		self::assertStringNotContainsString( 'shepherding:', $mobile );
		self::assertStringNotContainsString( "'/field-service-meetings/occurrences'", $mobile_routes );
		// group_inactive comes from Security::lock_active_group_for_write().
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Field_Service_Meetings.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
			. (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Security.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach ( $this->fixture['errors'] as $code => $status ) {
			self::assertMatchesRegularExpression( "/{$status}, '{$code}'/", $source, $code );
		}
		self::assertSame( $this->fixture['limits']['statuses'], Field_Service_Meetings::STATUSES );
		self::assertSame( $this->fixture['limits']['maxRangeDays'], Field_Service_Meetings::MAX_RANGE_DAYS );
		self::assertSame( $this->fixture['limits']['maxArrangements'], Field_Service_Meetings::MAX_ARRANGEMENTS );
		self::assertSame( $this->fixture['limits']['maxMeetings'], Field_Service_Meetings::MAX_MEETINGS );
		self::assertSame( $this->fixture['limits']['locationLabelMaxChars'], Field_Service_Meetings::LOCATION_LABEL_MAX );
		self::assertSame( $this->fixture['limits']['zoomUrlMaxChars'], Field_Service_Meetings::ZOOM_URL_MAX );
		self::assertSame( $this->fixture['limits']['locationNotesMaxChars'], Field_Service_Meetings::LOCATION_NOTES_MAX );
		self::assertSame( $this->fixture['limits']['overviewDays'], Field_Service_Meetings::OVERVIEW_DAYS );
		self::assertSame( $this->fixture['limits']['overviewMaxMeetings'], Field_Service_Meetings::OVERVIEW_MAX_MEETINGS );
	}

	public function test_the_bundle_has_the_fixture_shape_and_keeps_cancelled_dates(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'locationNotes' => 'Use the back entrance' ) );
		self::assertSame( array_keys( self::ofOneGroup( $this->fixture['saveArrangementCreate']['response'] ) ), array_keys( $weekly ) );
		self::assertSame( 1, $weekly['rowVersion'] );
		self::assertSame( 'Alan Elder', $weekly['conductorName'] );
		$one_off = Field_Service_Meetings::save_date( array( 'date' => '2027-01-19', 'groupId' => 1, 'startTime' => '18:00', 'locationLabel' => "Brother Servant's home", 'conductorParticipantId' => 'participant-servant-2', 'zoomUrl' => 'https://zoom.example/j/123' ) );
		self::assertSame( 'scheduled', $one_off['status'] );
		self::assertTrue( $one_off['changed'] );
		self::assertNull( $one_off['arrangementId'] );
		self::assertSame( $one_off['overrideId'], $one_off['key'] );
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'status' => 'cancelled' ) );
		self::assertSame( $this->fixture['cancelDate']['responseStatus'], $cancel['status'] );
		self::assertSame( $this->fixture['cancelDate']['responseChanged'], $cancel['changed'] );
		self::assertSame( $weekly['id'] . '|2027-01-23', $cancel['key'] );

		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' );
		self::assertSame( array_keys( $this->fixture['bundle'] ), array_keys( $bundle ) );
		self::assertSame( array( 'today' => '2027-01-11', 'from' => '2027-01-11', 'to' => '2027-01-24' ), array_slice( $bundle, 0, 3 ) );
		self::assertTrue( $bundle['canManageAllGroups'] );
		self::assertSame( array( array( 'id' => 1, 'name' => 'Group 1' ), array( 'id' => 2, 'name' => 'Group 2' ) ), $bundle['groups'] );
		self::assertSame( array_keys( self::ofOneGroup( $this->fixture['bundle']['arrangements'][0] ) ), array_keys( $bundle['arrangements'][0] ) );
		self::assertSame( array_keys( $this->fixture['bundle']['candidates'][0] ), array_keys( $bundle['candidates'][0] ) );
		// Every group is the Secretary's own, so the brothers are in name order.
		self::assertSame( array( 'participant-elder-1', 'participant-elder-3', 'participant-servant-2' ), array_column( $bundle['candidates'], 'id' ) );
		self::assertSame( array( 'elder', 'elder', 'ministerial_servant' ), array_column( $bundle['candidates'], 'appointment' ) );
		foreach ( $bundle['meetings'] as $meeting ) {
			self::assertSame( array_keys( self::ofOneGroup( $this->fixture['bundle']['meetings'][0] ) ), array_keys( $meeting ) );
		}
		self::assertSame( array( '2027-01-16', '2027-01-19', '2027-01-23' ), array_column( $bundle['meetings'], 'date' ) );
		self::assertSame( array( 'scheduled', 'scheduled', 'cancelled' ), array_column( $bundle['meetings'], 'status' ) );
		self::assertSame( array( false, true, true ), array_column( $bundle['meetings'], 'changed' ) );
		self::assertSame( array_column( $this->fixture['bundle']['meetings'], 'detailsChanged' ), array_column( $bundle['meetings'], 'detailsChanged' ), 'A one-off is changed; a cancellation alone is not.' );
		self::assertNull( $bundle['meetings'][0]['overrideId'] );
		self::assertNull( $bundle['meetings'][0]['rowVersion'] );
		self::assertSame( 'Use the back entrance', $bundle['meetings'][0]['locationNotes'] );
		self::assertSame( 'Use the back entrance', $bundle['meetings'][2]['locationNotes'], 'A cancellation keeps the meeting it cancels.' );
		self::assertSame( 1, $bundle['meetings'][2]['rowVersion'] );

		// Removing the stored change brings the weekly meeting back.
		Field_Service_Meetings::remove_date( (string) $cancel['overrideId'], array( 'rowVersion' => 1 ) );
		$restored = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' )['meetings'];
		self::assertSame( array( 'scheduled', 'scheduled', 'scheduled' ), array_column( $restored, 'status' ) );
		self::assertFalse( $restored[2]['changed'] );
		self::assertFalse( $restored[2]['detailsChanged'] );
	}

	public function test_overview_items_have_the_assignments_shape_for_fourteen_days_only(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'status' => 'cancelled' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 3, 'startTime' => '09:00', 'locationLabel' => 'Other group' ) );

		$items = Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-1' );
		self::assertSame( array( '2027-01-16', '2027-01-23' ), array_column( $items, 'date' ), 'Today plus 13 days; the 30th is outside.' );
		self::assertSame( array( 'scheduled', 'cancelled' ), array_column( $items, 'status' ) );
		foreach ( $items as $item ) {
			self::assertSame( array_keys( $this->fixture['assignments']['fieldServiceMeetings'][0] ), array_keys( $item ) );
			self::assertSame( 'Group 1', $item['groupName'] );
		}
		self::assertSame( array(), Field_Service_Meetings::overview_for_group( 3, '2027-01-11', 'participant-1' ), 'A retired group shows nothing.' );
		self::assertSame( array(), Field_Service_Meetings::overview_for_group( 0, '2027-01-11', 'participant-1' ) );
	}

	public function test_overview_items_say_which_meetings_the_publisher_conducts(): void {
		$case  = $this->fixture['assignmentsYouConduct'];
		$plan  = array( 'groupId' => 1, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => $case['participantId'] );
		$items = array_column( $case['fieldServiceMeetings'], null, 'date' );
		foreach ( array( 'fsm-arr-sat-1' => 6, 'fsm-arr-wed-1' => 3 ) as $id => $weekday ) {
			$this->rename( Field_Service_Meetings::save_arrangement( array( 'weekday' => $weekday ) + $plan )['id'], $id );
		}
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-wed-1', 'date' => '2027-01-13', 'startTime' => '09:00', 'conductorParticipantId' => null ) );
		$items['2027-01-19']['key']          = Field_Service_Meetings::save_date( array( 'date' => '2027-01-19' ) + $plan )['key'];
		$items['2027-01-19']['noticeTarget'] = 'fsm:' . $items['2027-01-19']['key'] . ':2027-01-19';
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-wed-1', 'date' => '2027-01-20', 'status' => 'cancelled' ) );
		// This one date is given to another brother.
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-23', 'conductorParticipantId' => $case['otherParticipantId'] ) );

		$for = static fn( string $publisher ): array => array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', $publisher ), null, 'date' );
		$his = $for( $case['participantId'] );
		self::assertNull( $his['2027-01-13']['conductorName'] );
		self::assertFalse( $his['2027-01-13']['youConduct'], 'Nobody conducts it.' );
		self::assertSame( $items, array_intersect_key( $his, $items ) );
		// The brother who takes the changed date over gets that one, and nothing else of the list differs.
		$takes = $for( $case['otherParticipantId'] );
		self::assertSame( array( '2027-01-23' ), array_keys( array_filter( array_column( $takes, 'youConduct', 'date' ) ) ) );
		self::assertSame( array(), array_filter( array_column( $for( 'participant-servant-2' ), 'youConduct' ) ) );
		self::assertSame( array(), array_filter( array_column( $for( '' ), 'youConduct' ) ) );
		self::assertSame( array(), array_filter( array_column( $for( '' ), 'noticeTarget' ) ) );
		$without = static fn( array $rows ): array => array_map( static fn( array $row ): array => array_diff_key( $row, array( 'youConduct' => true, 'noticeTarget' => true ) ), $rows );
		self::assertSame( $without( $his ), $without( $takes ) );
		self::assertStringNotContainsString( 'participant-', (string) wp_json_encode( $his ), 'No publisher id is sent.' );

		// GET /assignments asks with the device's own publisher.
		$own = new ReflectionMethod( Mobile::class, 'own_field_service_meetings' );
		self::assertSame( array_values( $his ), $own->invoke( null, $case['participantId'], 1, '2027-01-11' ) );
	}

	public function test_a_group_overseer_manages_only_his_groups_meetings(): void {
		$other = Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 3, 'startTime' => '09:00', 'locationLabel' => 'Other group' ) );
		$own   = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$this->signIn( self::GROUP_OVERSEER );

		$bundle = Field_Service_Meetings::bundle();
		self::assertFalse( $bundle['canManageAllGroups'] );
		self::assertSame( array( 1 ), array_column( $bundle['groups'], 'id' ) );
		self::assertSame( array( $own['id'] ), array_column( $bundle['arrangements'], 'id' ) );
		self::assertSame( array( 1 ), array_values( array_unique( array_column( $bundle['meetings'], 'groupId' ) ) ) );
		// Brothers of any group may conduct; his own group's come first, as in the fixture.
		self::assertSame( array_column( $this->fixture['bundle']['candidates'], 'id' ), array_column( $bundle['candidates'], 'id' ) );

		// Taking over another group's meeting by naming his own group is refused.
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $other['id'], 'rowVersion' => 1, 'groupId' => 1 ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::retire_arrangement( $other['id'], array( 'rowVersion' => 1 ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $other['id'], 'date' => '2027-01-13', 'status' => 'cancelled' ) ) );
		// Nor may he move his own meeting, or add one, to another group.
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $own['id'], 'rowVersion' => 1, 'groupId' => 2 ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'date' => '2027-01-14', 'groupId' => 2, 'startTime' => '09:00', 'locationLabel' => 'Hall' ) ) );
		self::assertSame( 2, $this->db->tables['field_service_meeting_arrangements'][ $other['id'] ]['group_id'] );
		self::assertSame( array(), $this->db->tables['field_service_meeting_occurrences'] );

		// A retired group cannot get a meeting.
		$this->signIn( self::SECRETARY );
		$this->assertDomainError( 'group_inactive', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 3, 'weekday' => 1, 'startTime' => '09:00', 'locationLabel' => 'Hall' ) ) );
	}

	public function test_moving_a_meeting_takes_its_coming_changes_and_keeps_its_details_readable(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'zoomUrl' => 'Zoë — back door', 'locationNotes' => "Ring twice\nthen wait" ) );
		$change = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'startTime' => '09:00' ) );
		self::assertSame( 'Zoë — back door', $change['zoomUrl'], 'A change starts from the weekly meeting.' );

		$moved = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'groupId' => 2 ) );
		self::assertSame( 2, $moved['groupId'] );
		self::assertSame( 2, $moved['rowVersion'] );
		self::assertSame( 'Zoë — back door', $moved['zoomUrl'] );
		self::assertSame( "Ring twice\nthen wait", $moved['locationNotes'] );
		$stored = $this->db->tables['field_service_meeting_occurrences'][ (string) $change['overrideId'] ];
		self::assertSame( 2, $stored['group_id'] );
		self::assertSame( 2, $stored['row_version'] );

		// The details are bound to the row id with no group, so a group move never rewraps them.
		$envelope = (string) $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['details_encrypted'];
		self::assertSame( 'Zoë — back door', Security::decrypt_json( $envelope, 'field_service_meeting.details', $weekly['id'], null )['zoomUrl'] );
		$this->expectException( Throwable::class );
		Security::decrypt_json( $envelope, 'field_service_meeting.details', $weekly['id'], 1 );
	}

	public function test_absent_keys_keep_and_null_clears_only_the_clearable_fields(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'zoomUrl' => 'https://zoom.example/j/1', 'locationNotes' => 'Back entrance' ) );
		// Only the changed key is sent, as in the fixture.
		self::assertSame( array( 'id', 'rowVersion', 'startTime' ), array_keys( $this->fixture['saveArrangementUpdate']['request'] ) );
		$update = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:00' ) );
		self::assertSame( '09:00', $update['startTime'] );
		self::assertSame( 'https://zoom.example/j/1', $update['zoomUrl'] );
		self::assertSame( 'Back entrance', $update['locationNotes'] );
		self::assertSame( 'participant-elder-1', $update['conductorParticipantId'] );
		self::assertSame( 2, $update['rowVersion'] );

		$cleared = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'zoomUrl' => null, 'locationNotes' => '', 'conductorParticipantId' => null ) );
		self::assertNull( $cleared['zoomUrl'] );
		self::assertNull( $cleared['locationNotes'] );
		self::assertNull( $cleared['conductorParticipantId'] );
		self::assertNull( $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['details_encrypted'] );
		$this->assertDomainError( 'location_required', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'locationLabel' => null ) ) );
		$this->assertDomainError( 'location_required', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 2, 'startTime' => '09:00', 'locationLabel' => '   ' ) ) );
	}

	public function test_row_versions_are_required_compared_and_increased(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'startTime' => '09:00' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 7, 'startTime' => '09:00' ) ) );
		self::assertSame( '08:30', $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['start_time'] );
		$this->assertDomainError( 'not_found', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => 'missing', 'rowVersion' => 1, 'startTime' => '09:00' ) ) );

		$change = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'startTime' => '10:00' ) );
		self::assertSame( 1, $change['rowVersion'] );
		// A second client still thinks the date is unchanged.
		$this->assertDomainError( 'stale_row', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $change['overrideId'], 'rowVersion' => 5, 'status' => 'cancelled' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Field_Service_Meetings::remove_date( (string) $change['overrideId'], array( 'rowVersion' => 5 ) ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::remove_date( (string) $change['overrideId'], array() ) );
		$cancelled = Field_Service_Meetings::save_date( array( 'overrideId' => $change['overrideId'], 'rowVersion' => 1, 'status' => 'cancelled' ) );
		self::assertSame( 2, $cancelled['rowVersion'] );
		self::assertSame( '10:00', $cancelled['startTime'] );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $change['overrideId'], 'rowVersion' => 2, 'date' => '2027-01-17' ) ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-17' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 2 ) ) );
		Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 1 ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );
		self::assertSame( array(), $this->db->tables['field_service_meeting_occurrences'], 'Retiring removes the meeting\'s stored dates.' );
		$this->assertDomainError( 'not_found', static fn() => Field_Service_Meetings::remove_date( (string) $change['overrideId'], array( 'rowVersion' => 2 ) ) );
	}

	public function test_the_conductor_must_be_an_appointed_brother_who_is_there_but_a_cancellation_is_not_checked(): void {
		$base = array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'participant-sister-4' ) ) );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'participant-pub-5' ) ) );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'nobody' ) ) );
		// Any group's elder may conduct.
		$any = Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( 'Carl Elder', $any['conductorName'] );

		// Away for the whole of the next meeting date (Saturday 16 January).
		$this->db->participants['participant-elder-1']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-01-15', 'end' => '2027-01-17', 'days' => 'both', 'note' => '' ) ) );
		$this->assertDomainError( 'conductor_away', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'participant-elder-1' ) ) );
		// Away only from the weekend meeting is not away from field service.
		$this->db->participants['participant-elder-1']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-01-15', 'end' => '2027-01-17', 'days' => 'weekend', 'note' => '' ) ) );
		$weekly = Field_Service_Meetings::save_arrangement( $base + array( 'conductorParticipantId' => 'participant-elder-1' ) );

		// Joined later, or left before, the date.
		$this->db->participants['participant-elder-1']['join_date'] = '2027-01-20';
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'startTime' => '09:00' ) ) );
		// Cancelling the date never checks the conductor.
		$cancelled = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertSame( 'cancelled', $cancelled['status'] );
		// Bringing it back as scheduled does.
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $cancelled['overrideId'], 'rowVersion' => 1, 'status' => 'scheduled' ) ) );
		// An edit that keeps the conductor and weekday is not rechecked.
		$kept = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'locationLabel' => 'Hall annex' ) );
		self::assertSame( 'participant-elder-1', $kept['conductorParticipantId'] );
		$this->db->participants['participant-elder-1']['join_date'] = null;
		$this->db->participants['participant-elder-1']['leave_date'] = '2027-01-12';
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'date' => '2027-01-14', 'groupId' => 1, 'startTime' => '09:00', 'locationLabel' => 'Hall', 'conductorParticipantId' => 'participant-elder-1' ) ) );
	}

	public function test_values_and_limits_are_checked_with_character_counts(): void {
		$base = array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' );
		$this->assertDomainError( 'invalid_time', static fn() => Field_Service_Meetings::save_arrangement( array( 'startTime' => '24:00' ) + $base ) );
		$this->assertDomainError( 'invalid_time', static fn() => Field_Service_Meetings::save_arrangement( array( 'startTime' => '8:3' ) + $base ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'weekday' => 8 ) + $base ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'weekday' => 0 ) + $base ) );
		// 120 characters of two bytes each fit; 121 do not.
		$label = Field_Service_Meetings::save_arrangement( array( 'locationLabel' => str_repeat( 'é', 120 ) ) + $base );
		self::assertSame( 120, mb_strlen( $label['locationLabel'] ) );
		$this->assertDomainError( 'details_too_long', static fn() => Field_Service_Meetings::save_arrangement( array( 'locationLabel' => str_repeat( 'é', 121 ) ) + $base ) );
		$notes = Field_Service_Meetings::save_arrangement( array( 'locationNotes' => str_repeat( 'ë', 1000 ), 'zoomUrl' => str_repeat( 'ü', 500 ) ) + $base );
		self::assertSame( 1000, mb_strlen( (string) $notes['locationNotes'] ) );
		$this->assertDomainError( 'details_too_long', static fn() => Field_Service_Meetings::save_arrangement( array( 'locationNotes' => str_repeat( 'ë', 1001 ) ) + $base ) );
		$this->assertDomainError( 'details_too_long', static fn() => Field_Service_Meetings::save_arrangement( array( 'zoomUrl' => str_repeat( 'ü', 501 ) ) + $base ) );
		// The Zoom field is free text, not a validated URL, and keeps percent signs.
		$zoom = Field_Service_Meetings::save_arrangement( array( 'zoomUrl' => 'Meeting ID 123 456 — https://zoom.example/j/1?pwd=a%20b' ) + $base );
		self::assertSame( 'Meeting ID 123 456 — https://zoom.example/j/1?pwd=a%20b', $zoom['zoomUrl'] );
		$this->assertDomainError( 'range_too_long', static fn() => Field_Service_Meetings::bundle( '2027-01-01', '2027-06-01' ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'territoryId' => 't-1' ) + $base ) );
	}

	public function test_the_arrangement_limit_is_enforced(): void {
		for ( $i = 0; $i < Field_Service_Meetings::MAX_ARRANGEMENTS; $i++ ) {
			$id = 'fsm-' . $i;
			$this->db->tables['field_service_meeting_arrangements'][ $id ] = array(
				'id'                       => $id,
				'group_id'                 => 1 + ( $i % 2 ),
				'weekday'                  => 1 + ( $i % 7 ),
				'start_time'               => '09:00',
				'location_label'           => 'Hall',
				'details_encrypted'        => null,
				'conductor_participant_id' => null,
				'row_version'              => 1,
			);
		}
		$this->assertDomainError( 'too_many_arrangements', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) ) );
	}

	public function test_every_write_is_audited_with_the_real_signature_and_no_details(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'locationNotes' => 'Secret gate code 1234' ) );
		$change = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		Field_Service_Meetings::save_date( array( 'overrideId' => $change['overrideId'], 'rowVersion' => 1, 'status' => 'scheduled' ) );
		Field_Service_Meetings::remove_date( (string) $change['overrideId'], array( 'rowVersion' => 2 ) );
		Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 1 ) );
		self::assertSame(
			array(
				'field_service_meeting.arrangement_create',
				'field_service_meeting.date_create',
				'field_service_meeting.date_update',
				'field_service_meeting.date_remove',
				'field_service_meeting.arrangement_retire',
			),
			array_column( $this->db->audit, 'action_name' )
		);
		self::assertSame( array( 'success' ), array_values( array_unique( array_column( $this->db->audit, 'outcome' ) ) ) );
		self::assertSame( 1, $this->db->audit[0]['actor_group_id'] );
		self::assertStringNotContainsString( 'Secret', (string) wp_json_encode( $this->db->audit ) );
	}

	public function test_a_refused_write_changes_nothing(): void {
		$this->db->failOn = 'clm_audit_log';
		$this->assertThrows( static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );
	}

	public function test_without_the_capability_nothing_is_read_or_written(): void {
		$GLOBALS['clm_test_users'][ self::SECRETARY ]->caps[ Capabilities::MANAGE_FIELD_SERVICE ] = false;
		$this->assertThrows( static fn() => Field_Service_Meetings::bundle() );
		$this->assertThrows( static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );
	}

	public function test_the_assignments_lists_never_fail_the_assignments(): void {
		$this->db->failOn = 'SELECT a.* FROM %i a';
		$meetings         = new ReflectionMethod( Mobile::class, 'own_field_service_meetings' );
		self::assertSame( array(), $meetings->invoke( null, 'participant-elder-1', 1, '2027-01-11' ) );
		$this->db->failOn = 'SELECT c.id, c.visit_date';
		$visits           = new ReflectionMethod( Mobile::class, 'own_shepherding_visits' );
		self::assertSame( array(), $visits->invoke( null, 'participant-elder-1', '2027-01-11', '2027-02-11' ) );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( "\$field_service_meetings = self::own_field_service_meetings( \$participant_id, \$group_id, \$today );", $mobile );
		self::assertStringContainsString( "'fieldServiceMeetings' => \$field_service_meetings,", $mobile );
		self::assertStringContainsString( "\$schedule['canManageFieldServiceMeetings'] = self::device_can_manage( \$device, self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );", $mobile );
		self::assertStringNotContainsString( 'Field_Service_Meetings::between', $mobile );
		self::assertSame( 1, substr_count( $mobile, "'fieldServiceMeetings'" ), 'GET /schedule no longer carries a meetings list.' );
	}

	public function test_no_device_scope_is_added_and_history_blocks_deletion(): void {
		self::assertSame( array( 'schedule:read', 'assignments:self' ), ( new ReflectionClassConstant( Mobile::class, 'ANDROID_PARTICIPANT_SCOPE' ) )->getValue() );
		$contract = new ReflectionMethod( Mobile::class, 'admin_scope_contract_is_valid' );
		self::assertTrue( $contract->invoke( null, array( 'schedule:read', 'field-service:read', 'field-service:write' ) ) );
		foreach ( array( 'field-service-meetings:read', 'field-service-meetings:swap', 'shepherding:read', 'shepherding:swap' ) as $scope ) {
			self::assertFalse( $contract->invoke( null, array( 'schedule:read', $scope ) ), $scope );
		}
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach (
			array(
				"array( 'field_service_meeting_arrangements', 'conductor_participant_id' ),",
				"array( 'field_service_meeting_occurrences', 'conductor_participant_id' ),",
				"array( 'field_service_meeting_rotations', 'participant_id' ),",
				"array( 'shepherding_calls', 'household_participant_id' ),",
				"array( 'shepherding_call_visitors', 'participant_id' ),",
			) as $reference
		) {
			self::assertSame( 1, substr_count( $participants, $reference ), $reference );
		}
		$groups = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( "self::move_versioned_group_rows( 'field_service_meeting_arrangements', \$source_id, \$target_id, \$now );", $groups );
		self::assertStringContainsString( "self::move_versioned_group_rows( 'field_service_meeting_occurrences', \$source_id, \$target_id, \$now );", $groups );
	}

	public function test_details_changed_decides_how_a_cancelled_date_is_restored(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'locationNotes' => 'Use the back entrance' ) );
		// Only cancelled: removing the stored change restores it (fixture restoreDate).
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertTrue( $cancel['changed'] );
		self::assertFalse( $cancel['detailsChanged'] );
		// Sending the weekly meeting's own values changes nothing either.
		$same = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'status' => 'cancelled', 'startTime' => '8:30', 'locationLabel' => 'Kingdom Hall', 'locationNotes' => 'Use the back entrance' ) );
		self::assertFalse( $same['detailsChanged'] );

		// A date that was moved and then cancelled keeps its change...
		$moved = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-30', 'startTime' => '09:00', 'zoomUrl' => 'https://zoom.example/j/9' ) );
		self::assertTrue( $moved['detailsChanged'] );
		$cancelled = Field_Service_Meetings::save_date( array( 'overrideId' => $moved['overrideId'], 'rowVersion' => 1, 'status' => 'cancelled' ) );
		self::assertSame( array( 'cancelled', true ), array( $cancelled['status'], $cancelled['detailsChanged'] ) );
		// ...and is restored by saving it as scheduled (fixture restoreChangedDate): same row, change kept.
		self::assertSame( array( 'overrideId', 'rowVersion', 'status' ), array_keys( $this->fixture['restoreChangedDate']['request'] ) );
		$restored = Field_Service_Meetings::save_date( array( 'overrideId' => $moved['overrideId'], 'rowVersion' => 2, 'status' => 'scheduled' ) );
		self::assertSame( $this->fixture['restoreChangedDate']['responseStatus'], $restored['status'] );
		self::assertSame( $moved['overrideId'], $restored['overrideId'] );
		self::assertSame( array( '09:00', 'https://zoom.example/j/9', 'Use the back entrance', true, 3 ), array( $restored['startTime'], $restored['zoomUrl'], $restored['locationNotes'], $restored['detailsChanged'], $restored['rowVersion'] ) );

		// Saving a cancellation alone as scheduled keeps its row, still unchanged.
		$kept = Field_Service_Meetings::save_date( array( 'overrideId' => $cancel['overrideId'], 'rowVersion' => 1, 'status' => 'scheduled' ) );
		self::assertSame( array( 'scheduled', true, false ), array( $kept['status'], $kept['changed'], $kept['detailsChanged'] ) );
		// Re-sending the stored notes is no change; a new place is, and stays one.
		$notes = Field_Service_Meetings::save_date( array( 'overrideId' => $same['overrideId'], 'rowVersion' => 1, 'locationNotes' => 'Use the back entrance' ) );
		self::assertFalse( $notes['detailsChanged'] );
		$annex = Field_Service_Meetings::save_date( array( 'overrideId' => $cancel['overrideId'], 'rowVersion' => 2, 'locationLabel' => 'Hall annex' ) );
		self::assertTrue( $annex['detailsChanged'] );
		$back = Field_Service_Meetings::save_date( array( 'overrideId' => $cancel['overrideId'], 'rowVersion' => 3, 'locationLabel' => 'Kingdom Hall' ) );
		self::assertTrue( $back['detailsChanged'], 'Kept through later saves.' );
		self::assertSame( 1, $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ]['details_changed'] );
	}

	public function test_a_weekly_change_is_copied_into_its_coming_dates_but_for_their_own_changes(): void {
		$weekly  = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'zoomUrl' => 'https://zoom.example/j/1' ) );
		$cancel  = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		$changed = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'startTime' => '07:00', 'status' => 'cancelled' ) );
		// A past cancellation is history and is left as it was.
		$this->db->tables['field_service_meeting_occurrences']['past'] = array( 'id' => 'past', 'occurrence_date' => '2027-01-09', 'details_changed' => 0 ) + $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ];

		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:15', 'conductorParticipantId' => 'participant-servant-2', 'zoomUrl' => 'Zoë — https://zoom.example/j/2' ) );
		$meetings = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' )['meetings'], null, 'date' );
		$first    = $meetings['2027-01-16'];
		self::assertSame( array( 'cancelled', '09:15', 'participant-servant-2', 'Ben Servant', 'Zoë — https://zoom.example/j/2', 2, false ), array( $first['status'], $first['startTime'], $first['conductorParticipantId'], $first['conductorName'], $first['zoomUrl'], $first['rowVersion'], $first['detailsChanged'] ) );
		$second = $meetings['2027-01-23'];
		self::assertSame( array( '07:00', 'participant-servant-2', 'Zoë — https://zoom.example/j/2', 2, true ), array( $second['startTime'], $second['conductorParticipantId'], $second['zoomUrl'], $second['rowVersion'], $second['detailsChanged'] ), 'Only its time is its own.' );
		self::assertSame( '08:30', $this->db->tables['field_service_meeting_occurrences']['past']['start_time'] );
		// The copied details are bound to the date's own row.
		$envelope = (string) $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ]['details_encrypted'];
		self::assertSame( 'Zoë — https://zoom.example/j/2', Security::decrypt_json( $envelope, 'field_service_meeting.details', (string) $cancel['overrideId'], null )['zoomUrl'] );
		// Re-sending the same values copies nothing.
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'startTime' => '09:15', 'zoomUrl' => 'Zoë — https://zoom.example/j/2' ) );
		self::assertSame( 2, $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ]['row_version'] );
		self::assertSame( 2, $this->db->tables['field_service_meeting_occurrences'][ (string) $changed['overrideId'] ]['row_version'] );
	}

	public function test_a_date_with_another_conductor_moves_with_its_meeting_and_he_is_told(): void {
		$weekly  = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'zoomUrl' => 'https://zoom.example/j/1', 'locationNotes' => 'Back entrance' ) );
		$change  = static fn( string $date, array $values ): string => (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => $date ) + $values )['overrideId'];
		$carl    = $change( '2027-01-16', array( 'conductorParticipantId' => 'participant-elder-3' ) );
		$place   = $change( '2027-01-23', array( 'locationLabel' => 'Carl Elder’s home', 'locationNotes' => 'Ring twice' ) );
		$other   = $change( '2027-01-30', array( 'groupId' => 2, 'conductorParticipantId' => 'participant-elder-3' ) );
		$early   = $change( '2027-02-06', array( 'startTime' => '07:00', 'conductorParticipantId' => 'participant-elder-3' ) );
		$nobody  = $change( '2027-02-13', array( 'conductorParticipantId' => null ) );
		$off     = $change( '2027-02-20', array( 'conductorParticipantId' => 'participant-elder-3', 'status' => 'cancelled' ) );
		$one_off = (string) Field_Service_Meetings::save_date( array( 'date' => '2027-01-17', 'groupId' => 1, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) )['overrideId'];
		$row     = function ( string $id ): array {
			$stored = $this->db->tables['field_service_meeting_occurrences'][ $id ];
			$notes  = Security::decrypt_json( (string) $stored['details_encrypted'], 'field_service_meeting.details', $id, null );
			return array( $stored['start_time'], $stored['location_label'], $stored['conductor_participant_id'], $notes['zoomUrl'], $notes['locationNotes'], $stored['row_version'] );
		};

		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:15', 'locationLabel' => 'New Hall', 'conductorParticipantId' => 'participant-servant-2', 'locationNotes' => 'Front entrance' ) );
		self::assertSame( array( '09:15', 'New Hall', 'participant-elder-3', 'https://zoom.example/j/1', 'Front entrance', 2 ), $row( $carl ) );
		self::assertSame( array( '09:15', 'Carl Elder’s home', 'participant-servant-2', 'https://zoom.example/j/1', 'Ring twice', 2 ), $row( $place ) );
		self::assertSame( array( '08:30', 'Kingdom Hall', 'participant-elder-3', 'https://zoom.example/j/1', 'Back entrance', 1 ), $row( $other ), 'It is Group 2’s meeting.' );
		self::assertSame( array( '07:00', 'New Hall', 'participant-elder-3', 'https://zoom.example/j/1', 'Front entrance', 2 ), $row( $early ) );
		self::assertSame( array( '09:15', 'New Hall', null, 'https://zoom.example/j/1', 'Front entrance', 2 ), $row( $nobody ), 'Having no conductor is that date’s own.' );
		self::assertSame( array( '09:15', 'New Hall', 'participant-elder-3', 'https://zoom.example/j/1', 'Front entrance', 2 ), $row( $off ) );
		self::assertSame( 1, $this->db->tables['field_service_meeting_occurrences'][ $one_off ]['row_version'], 'A one-off follows nothing.' );
		$said = $this->inbox();
		self::assertSame( array( 'Assignment moved: Midweek — Group 1 on Sat 16 Jan 2027 is now at 09:15.' ), $said['participant-elder-3'] );
		self::assertCount( 1, $said['participant-elder-1'] );
		self::assertCount( 1, $said['participant-servant-2'] );

		// Nothing that he has to know changed.
		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'startTime' => '09:15', 'zoomUrl' => null ) );
		self::assertNull( $row( $carl )[3] );
		self::assertSame( array(), $this->db->inbox );

		// On another weekday, or without the meeting, his dates are gone: Group 2's among them.
		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'weekday' => 3 ) );
		self::assertSame(
			array(
				'Assignment removed: You are no longer assigned to Midweek — Group 1 on Sat 16 Jan 2027.',
				'Assignment removed: You are no longer assigned to Midweek — Group 2 on Sat 30 Jan 2027.',
				'Assignment removed: You are no longer assigned to Midweek — Group 1 on Sat 6 Feb 2027.',
			),
			$this->inbox()['participant-elder-3']
		);
		$change( '2027-01-20', array( 'conductorParticipantId' => 'participant-elder-3' ) );
		$this->db->inbox = array();
		Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 4 ) );
		self::assertSame( array( 'Assignment removed: You are no longer assigned to Midweek — Group 1 on Wed 20 Jan 2027.' ), $this->inbox()['participant-elder-3'] );
	}

	public function test_a_changed_date_of_a_rotating_meeting_keeps_only_a_brother_chosen_for_it(): void {
		$this->db->participants['participant-elder-4'] = MeetingsWpdb::person( 'participant-elder-4', 'Dan', 'Elder', 1, array( 'is_elder' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-16' ) );
		// Alan's turn, at another time; and Ben's turn, given to Carl.
		$early = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'startTime' => '07:00' ) )['overrideId'];
		$carl  = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-3' ) )['overrideId'];
		$rows  = fn(): array => array_map( fn( string $id ): array => array( $this->db->tables['field_service_meeting_occurrences'][ $id ]['conductor_participant_id'], $this->db->tables['field_service_meeting_occurrences'][ $id ]['start_time'] ), array( $early, $carl ) );
		self::assertSame( array( array( 'participant-elder-1', '07:00' ), array( 'participant-elder-3', '08:30' ) ), $rows() );

		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:15', 'conductorRotation' => array( 'participant-elder-4', 'participant-elder-1' ), 'rotationStartDate' => '2027-01-16' ) );
		self::assertSame( array( array( 'participant-elder-4', '07:00' ), array( 'participant-elder-3', '09:15' ) ), $rows() );
		// One brother instead of turns.
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'conductorParticipantId' => 'participant-servant-2', 'conductorRotation' => array() ) );
		self::assertSame( array( array( 'participant-servant-2', '07:00' ), array( 'participant-elder-3', '09:15' ) ), $rows() );
	}

	public function test_a_brother_taken_off_the_turns_still_hears_of_the_date_he_swapped_into(): void {
		$this->db->participants['participant-elder-4'] = MeetingsWpdb::person( 'participant-elder-4', 'Dan', 'Elder', 1, array( 'is_elder' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-16' ) );
		// Alan takes Ben's 23 January. His own 16 January is only at another place.
		$swap = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-1' ) )['overrideId'];
		$own  = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'locationLabel' => 'Carl Elder’s home' ) )['overrideId'];

		// While he stays one of its brothers, the meeting's own notice is enough.
		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:00' ) );
		self::assertCount( 1, $this->inbox()['participant-elder-1'] );

		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'startTime' => '09:15', 'conductorRotation' => array( 'participant-servant-2', 'participant-elder-4' ), 'rotationStartDate' => '2027-01-16' ) );
		$table = $this->db->tables['field_service_meeting_occurrences'];
		self::assertSame( array( 'participant-elder-1', '09:15' ), array( $table[ $swap ]['conductor_participant_id'], $table[ $swap ]['start_time'] ) );
		self::assertSame( 'participant-servant-2', $table[ $own ]['conductor_participant_id'] );
		self::assertSame(
			array(
				'Assignment removed: You are no longer assigned to Midweek — Group 1 (Saturdays at 09:00).',
				'Assignment moved: Midweek — Group 1 on Sat 23 Jan 2027 is now at 09:15.',
			),
			$this->inbox()['participant-elder-1']
		);
		self::assertCount( 1, $this->inbox()['participant-servant-2'] );
		self::assertCount( 1, $this->inbox()['participant-elder-4'] );
	}

	public function test_a_brother_taken_off_a_meeting_hears_which_of_its_dates_stay_his(): void {
		$this->db->participants['participant-elder-4'] = MeetingsWpdb::person( 'participant-elder-4', 'Dan', 'Elder', 1, array( 'is_elder' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-16' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-1' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-02-06', 'conductorParticipantId' => 'participant-elder-1', 'status' => 'cancelled' ) );
		$off = 'Assignment removed: You are no longer assigned to Midweek — Group 1 (Saturdays at 08:30).';

		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'conductorRotation' => array( 'participant-servant-2', 'participant-elder-4' ), 'rotationStartDate' => '2027-01-16' ) );
		self::assertSame( array( $off, 'New assignment: Midweek — Group 1 (still yours, at 08:30) on Sat 23 Jan 2027.' ), $this->inbox()['participant-elder-1'] );

		// Off the meeting already, he hears nothing more about a change that is not his.
		$this->db->inbox = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'conductorParticipantId' => 'participant-elder-4', 'conductorRotation' => array() ) );
		self::assertArrayNotHasKey( 'participant-elder-1', $this->inbox() );
		self::assertSame( array( $off ), $this->inbox()['participant-servant-2'] );
	}

	public function test_who_still_conducts_today_hears_of_the_new_time_though_he_is_off_the_meeting(): void {
		$this->db->participants['participant-elder-4'] = MeetingsWpdb::person( 'participant-elder-4', 'Dan', 'Elder', 1, array( 'is_elder' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '14:00', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-09' ) );
		$today  = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'locationLabel' => 'Carl Elder’s home' ) )['overrideId'];
		$GLOBALS['clm_test_now'] = '2027-01-16 10:00:00';
		$this->db->inbox         = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '15:00', 'conductorRotation' => array( 'participant-elder-1', 'participant-elder-4' ), 'rotationStartDate' => '2027-01-23' ) );
		$row = $this->db->tables['field_service_meeting_occurrences'][ $today ];
		self::assertSame( array( 'participant-servant-2', '15:00' ), array( $row['conductor_participant_id'], $row['start_time'] ) );
		self::assertSame(
			array(
				'Assignment removed: You are no longer assigned to Midweek — Group 1 (Saturdays at 14:00).',
				'Assignment moved: Midweek — Group 1 on Sat 16 Jan 2027 is now at 15:00.',
			),
			$this->inbox()['participant-servant-2']
		);
	}

	public function test_a_changed_date_already_held_today_stays_as_it_was(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		$ids    = array();
		foreach ( array( '2027-01-16', '2027-01-23' ) as $date ) {
			$ids[] = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => $date, 'conductorParticipantId' => 'participant-elder-3' ) )['overrideId'];
		}
		// Saturday 16 January at noon: Carl held the 08:30 meeting this morning.
		$GLOBALS['clm_test_now'] = '2027-01-16 12:00:00';
		$held                    = $this->db->tables['field_service_meeting_occurrences'][ $ids[0] ];
		$this->db->inbox         = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '14:15', 'locationLabel' => 'New Hall' ) );
		self::assertSame( $held, $this->db->tables['field_service_meeting_occurrences'][ $ids[0] ] );
		self::assertSame( '14:15', $this->db->tables['field_service_meeting_occurrences'][ $ids[1] ]['start_time'] );
		self::assertSame( array( 'Assignment moved: Midweek — Group 1 on Sat 23 Jan 2027 is now at 14:15.' ), $this->inbox()['participant-elder-3'] );
		$this->db->inbox = array();
		Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 2 ) );
		self::assertSame( array( 'Assignment removed: You are no longer assigned to Midweek — Group 1 on Sat 23 Jan 2027.' ), $this->inbox()['participant-elder-3'] );
	}

	public function test_a_meeting_moved_to_later_today_keeps_its_brother_when_the_turns_change(): void {
		$this->db->participants['participant-elder-4'] = MeetingsWpdb::person( 'participant-elder-4', 'Dan', 'Elder', 1, array( 'is_elder' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-09' ) );
		$today  = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'startTime' => '14:00' ) )['overrideId'];
		$row    = fn(): array => array( $this->db->tables['field_service_meeting_occurrences'][ $today ]['conductor_participant_id'], $this->db->tables['field_service_meeting_occurrences'][ $today ]['start_time'] );
		self::assertSame( array( 'participant-servant-2', '14:00' ), $row() );
		// 11:00 that Saturday: Dan joins the turns, which go on from next week.
		$GLOBALS['clm_test_now'] = '2027-01-16 11:00:00';
		$saved                   = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-4' ), 'rotationStartDate' => '2027-01-09' ) );
		self::assertSame( '2027-01-23', $saved['rotationStartDate'] );
		self::assertSame( array( 'participant-servant-2', '14:00' ), $row() );
	}

	public function test_todays_stand_in_hears_of_the_new_time_also_when_it_has_passed(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '14:00', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'conductorParticipantId' => 'participant-elder-3' ) );
		$GLOBALS['clm_test_now'] = '2027-01-16 12:00:00';
		$this->db->inbox         = array();
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:00' ) );
		self::assertSame( array( 'Assignment moved: Midweek — Group 1 on Sat 16 Jan 2027 is now at 09:00.' ), $this->inbox()['participant-elder-3'] );
	}

	public function test_a_date_whose_details_cannot_be_read_still_moves_with_its_meeting(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'zoomUrl' => 'https://zoom.example/j/1' ) );
		$changed = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'conductorParticipantId' => 'participant-elder-3' ) )['overrideId'];
		$table   = &$this->db->tables['field_service_meeting_occurrences'];
		$table[ $changed ]['details_encrypted'] = 'not-an-envelope';
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:00', 'zoomUrl' => 'https://zoom.example/j/2' ) );
		self::assertSame( array( '09:00', 'not-an-envelope' ), array( $table[ $changed ]['start_time'], $table[ $changed ]['details_encrypted'] ) );

		// The meeting's own cannot be read: nobody knows what the date took from it.
		$second   = (string) Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-3' ) )['overrideId'];
		$envelope = $table[ $second ]['details_encrypted'];
		$this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['details_encrypted'] = 'not-an-envelope';
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'startTime' => '09:30', 'zoomUrl' => 'https://zoom.example/j/3', 'locationNotes' => null ) );
		self::assertSame( array( '09:30', $envelope ), array( $table[ $second ]['start_time'], $table[ $second ]['details_encrypted'] ) );
	}

	/** @return array<string,list<string>> What the inbox got, by publisher. */
	private function inbox(): array {
		$out = array();
		foreach ( $this->db->inbox ?? array() as $row ) {
			$payload = Security::decrypt_json( (string) $row['payload_encrypted'], 'notifications.payload', (string) $row['id'], null );
			$out[ (string) $row['recipient_participant_id'] ][] = $payload['title'] . ': ' . $payload['body'];
		}
		return $out;
	}

	public function test_side_effects_on_another_groups_meeting_need_that_group(): void {
		$GLOBALS['clm_test_users'][ self::GROUP_TWO_OVERSEER ] = $this->account( self::GROUP_TWO_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->db->userGroups[ self::GROUP_TWO_OVERSEER ]      = array( 2 );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		// The Secretary gives one Saturday to Group 2.
		$moved = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'groupId' => 2 ) );
		self::assertTrue( $moved['detailsChanged'] );

		// Group 1's overseer may not remove Group 2's meeting by retiring or moving his own.
		$this->signIn( self::GROUP_OVERSEER );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 1 ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'weekday' => 3 ) ) );
		self::assertSame( 6, $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['weekday'] );
		self::assertCount( 1, $this->db->tables['field_service_meeting_occurrences'] );
		$timed = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'startTime' => '09:00' ) );
		self::assertSame( 2, $timed['rowVersion'], 'His other changes are fine.' );

		// Group 2's overseer manages Group 2's date, but removing it would bring Group 1's meeting back.
		$this->signIn( self::GROUP_TWO_OVERSEER );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::remove_date( (string) $moved['overrideId'], array( 'rowVersion' => 1 ) ) );
		$cancelled = Field_Service_Meetings::save_date( array( 'overrideId' => $moved['overrideId'], 'rowVersion' => 1, 'status' => 'cancelled' ) );
		self::assertSame( 'cancelled', $cancelled['status'] );

		// Once Group 2 is retired its dates no longer stand in the way.
		$this->db->groups[2]['active'] = 0;
		$this->signIn( self::GROUP_OVERSEER );
		Field_Service_Meetings::retire_arrangement( $weekly['id'], array( 'rowVersion' => 2 ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_occurrences'] );
	}

	public function test_unreadable_details_never_block_a_cancellation_and_are_never_half_replaced(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'zoomUrl' => 'https://zoom.example/j/1', 'locationNotes' => 'Back entrance' ) );
		$this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['details_encrypted'] = 'not-an-envelope';
		// The fixture's cancellation body works; the date starts with no details.
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'] ) + $this->fixture['cancelDate']['request'] );
		self::assertSame( array( 'cancelled', null, null ), array( $cancel['status'], $cancel['zoomUrl'], $cancel['locationNotes'] ) );
		// Changing one of the two would lose the other: refused, not a server error.
		$this->assertDomainError( 'details_unreadable', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'zoomUrl' => 'https://zoom.example/j/2' ) ) );
		self::assertSame( 'not-an-envelope', $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['details_encrypted'] );
		$both = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'zoomUrl' => 'https://zoom.example/j/2', 'locationNotes' => null ) );
		self::assertSame( array( 'https://zoom.example/j/2', null ), array( $both['zoomUrl'], $both['locationNotes'] ) );

		$override = (string) $cancel['overrideId'];
		$this->db->tables['field_service_meeting_occurrences'][ $override ]['details_encrypted'] = 'not-an-envelope';
		$version = (int) $this->db->tables['field_service_meeting_occurrences'][ $override ]['row_version'];
		$this->assertDomainError( 'details_unreadable', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $override, 'rowVersion' => $version, 'locationNotes' => 'Side door' ) ) );
		$restored = Field_Service_Meetings::save_date( array( 'overrideId' => $override, 'rowVersion' => $version, 'status' => 'scheduled' ) );
		self::assertSame( 'scheduled', $restored['status'], 'A status change never reads the details.' );
	}

	public function test_a_territory_only_group_overseer_phone_is_told_and_may_manage_his_meetings(): void {
		$scopes = ( new ReflectionClassConstant( Mobile::class, 'GROUP_OVERSEER_DEVICE_SCOPES' ) )->getValue();
		self::assertNotContains( 'schedule:read', $scopes, 'Such a phone never reads GET /schedule.' );
		self::assertContains( $this->fixture['routes']['bundle']['scope'], $scopes );
		self::assertContains( $this->fixture['routes']['saveDate']['scope'], $scopes );
		$this->signIn( self::GROUP_OVERSEER );
		$device = array(
			'id'     => 'device-go',
			'mode'   => 'admin',
			'scopes' => implode( ' ', $scopes ),
		);
		self::assertTrue( ( new ReflectionMethod( Mobile::class, 'device_can_manage' ) )->invoke( null, $device, 'field-service:write', Capabilities::MANAGE_FIELD_SERVICE ) );
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$property->setValue( null, $device );
		// Still connected: saving a weekly meeting rechecks the phone under the lock.
		$this->db->devices['device-go'] = null;
		try {
			$saved = Mobile::save_field_service_meeting_arrangement( array( 'groupId' => 1, 'weekday' => 3, 'startTime' => '09:15', 'locationLabel' => 'Kingdom Hall' ) );
			self::assertSame( array( 1 ), array_column( Mobile::field_service_meetings()['groups'], 'id' ) );
			self::assertSame( array( $saved['id'] ), array_column( Mobile::field_service_meetings()['arrangements'], 'id' ) );
		} finally {
			$property->setValue( null, null );
		}
		// GET /field-service, which that phone reads, carries the flag GET /schedule does.
		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$start   = (int) strpos( $mobile, 'public static function field_service(' );
		$handler = substr( $mobile, $start, (int) strpos( $mobile, 'public static function field_service_report_pdf(', $start ) - $start );
		self::assertStringContainsString( "\$answer['canManageFieldServiceMeetings'] = self::device_can_manage( \$device, self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );", $handler );
		self::assertArrayHasKey( 'canManageFieldServiceMeetings', $this->fixture['fieldServiceFlag'] );
	}

	public function test_a_phone_disconnected_meanwhile_cannot_retire_or_remove(): void {
		$weekly   = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$cancel   = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$property->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'admin',
				'scopes' => 'schedule:read field-service:read field-service:write',
			)
		);
		// Disconnected in WordPress after the request was authenticated.
		$this->db->devices['device-1'] = '2027-01-11 08:59:00';
		try {
			$this->assertDomainError( 'mobile_auth_failed', static fn() => Mobile::retire_field_service_meeting_arrangement( $weekly['id'], array( 'rowVersion' => 1 ) ) );
			$this->assertDomainError( 'mobile_auth_failed', static fn() => Mobile::remove_field_service_meeting_date( (string) $cancel['overrideId'], array( 'rowVersion' => 1 ) ) );
			// A weekday change removes the coming stored dates, so it is rechecked too.
			$this->assertDomainError(
				'mobile_auth_failed',
				static fn() => Mobile::save_field_service_meeting_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'weekday' => 3 ) )
			);
			self::assertSame( 6, (int) array_values( $this->db->tables['field_service_meeting_arrangements'] )[0]['weekday'] );
			self::assertCount( 1, $this->db->tables['field_service_meeting_arrangements'] );
			self::assertCount( 1, $this->db->tables['field_service_meeting_occurrences'] );
			$this->db->devices['device-1'] = null;
			self::assertSame( array( 'success' => true ), Mobile::remove_field_service_meeting_date( (string) $cancel['overrideId'], array( 'rowVersion' => 1 ) ) );
			self::assertSame( array( 'success' => true ), Mobile::retire_field_service_meeting_arrangement( $weekly['id'], array( 'rowVersion' => 1 ) ) );
			self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );
		} finally {
			$property->setValue( null, null );
		}
	}

	public function test_the_whole_congregation_and_rotation_limits_match_the_fixture(): void {
		$limits = $this->fixture['limits'];
		self::assertSame( $limits['wholeCongregationGroupId'], Field_Service_Meetings::WHOLE_CONGREGATION );
		self::assertSame( $limits['wholeCongregationName'], Field_Service_Meetings::WHOLE_CONGREGATION_NAME );
		self::assertSame( $limits['minRotationConductors'], Field_Service_Meetings::MIN_ROTATION_CONDUCTORS );
		self::assertSame( $limits['maxRotationConductors'], Field_Service_Meetings::MAX_ROTATION_CONDUCTORS );
		self::assertContains( 'wholeCongregation', $this->fixture['routes']['bundle']['queryKeys'] );
		self::assertContains( 'wholeCongregation', $this->fixture['routes']['browserBundle']['queryKeys'] );
		foreach ( array( '/includes/Rest/Mobile_Routes.php', '/includes/Rest/Routes.php' ) as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__ ) . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
			self::assertStringContainsString( "\$request->get_param( 'to' ), \$request->get_param( 'wholeCongregation' )", str_replace( '$r->', '$request->', $source ), $file );
		}
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertSame( 'wp_clm_field_service_meeting_rotations', Installer::table( 'field_service_meeting_rotations' ) );
		self::assertStringContainsString( 'PRIMARY KEY  (arrangement_id,position),', $installer );
		self::assertStringContainsString( "rotation_start_date date NULL,\n\t\t\tgroup_turns_start_date date NULL,\n\t\t\trow_version", $installer );
		self::assertStringContainsString( "'field_service_meeting_rotations'       => array( 'arrangement_id', 'participant_id' ),", $installer );
		self::assertNotContains( 'field_service_meeting_rotations', Installer::group_owned_tables() );
	}

	public function test_a_whole_congregation_meeting_with_a_rotation_has_the_fixture_shape(): void {
		$case    = $this->fixture['wholeCongregation']['saveArrangementCreate'];
		$created = Field_Service_Meetings::save_arrangement( $case['request'] );
		$expect  = self::ofOneGroup( $case['response'] );
		self::assertSame( array_keys( $expect ), array_keys( $created ) );
		$expect['id'] = $created['id'];
		self::assertSame( $expect, $created );
		self::assertSame( 0, $this->db->tables['field_service_meeting_arrangements'][ $created['id'] ]['group_id'] );
		self::assertCount( 3, $this->db->tables['field_service_meeting_rotations'] );

		// Older apps never see group 0: it is listed only when asked for.
		$old = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' );
		self::assertSame( array(), $old['arrangements'] );
		self::assertSame( array(), $old['meetings'] );
		$query  = $this->fixture['wholeCongregation']['bundleQuery'];
		$bundle = Field_Service_Meetings::bundle( $query['from'], $query['to'], $query['wholeCongregation'] );
		self::assertSame( array( 1, 2 ), array_column( $bundle['groups'], 'id' ), 'The groups list holds real groups only.' );
		self::assertSame( array( $created['id'] ), array_column( $bundle['arrangements'], 'id' ) );
		self::assertSame( array( '2027-01-17', '2027-01-24' ), array_column( $bundle['meetings'], 'date' ) );
		self::assertSame( array( 0, 0 ), array_column( $bundle['meetings'], 'groupId' ) );
		self::assertSame( array( 'Whole congregation', 'Whole congregation' ), array_column( $bundle['meetings'], 'groupName' ) );
		self::assertSame( array( 'Alan Elder', 'Ben Servant' ), array_column( $bundle['meetings'], 'conductorName' ) );
		self::assertSame( array( true, true ), array_column( $bundle['meetings'], 'conductorFromRotation' ) );
		foreach ( $bundle['meetings'] as $meeting ) {
			self::assertSame( array_keys( self::ofOneGroup( $this->fixture['rotation']['meetings'][0] ) ), array_keys( $meeting ) );
		}

		// Every publisher's Overview lists it with his own group's meetings, in date and time order.
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Group hall' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 5, 'startTime' => '08:30', 'locationLabel' => 'Other group' ) );
		$items = Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-1' );
		self::assertSame( array( '2027-01-16', '2027-01-17', '2027-01-23', '2027-01-24' ), array_column( $items, 'date' ) );
		self::assertSame( array( 'Group 1', 'Whole congregation', 'Group 1', 'Whole congregation' ), array_column( $items, 'groupName' ) );
		self::assertSame( array( '2027-01-17', '2027-01-24' ), array_column( Field_Service_Meetings::overview_for_group( 3, '2027-01-11', 'participant-1' ), 'date' ) );
	}

	public function test_only_a_manager_of_every_group_plans_whole_congregation_meetings(): void {
		$whole = Field_Service_Meetings::save_arrangement( array( 'groupId' => 0, 'weekday' => 7, 'startTime' => '09:30', 'locationLabel' => 'Kingdom Hall' ) );
		$one   = Field_Service_Meetings::save_date( array( 'date' => '2027-01-20', 'groupId' => 0, 'startTime' => '18:00', 'locationLabel' => 'Kingdom Hall' ) );
		$own   = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Group hall' ) );
		$this->signIn( self::GROUP_OVERSEER );

		// He sees them, read-only.
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24', '1' );
		self::assertFalse( $bundle['canManageAllGroups'] );
		self::assertSame( array( 1 ), array_column( $bundle['groups'], 'id' ) );
		self::assertSame( array( $whole['id'], $own['id'] ), array_column( $bundle['arrangements'], 'id' ) );
		self::assertContains( 0, array_column( $bundle['meetings'], 'groupId' ) );

		$code = $this->fixture['wholeCongregation']['forbiddenForGroupOverseer'];
		self::assertSame( 403, $code['status'] );
		$forbidden = array(
			static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 0, 'weekday' => 1, 'startTime' => '09:00', 'locationLabel' => 'Hall' ) ),
			static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $whole['id'], 'rowVersion' => 1, 'startTime' => '10:00' ) ),
			static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $own['id'], 'rowVersion' => 1, 'groupId' => 0 ) ),
			static fn() => Field_Service_Meetings::retire_arrangement( $whole['id'], array( 'rowVersion' => 1 ) ),
			static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $whole['id'], 'date' => '2027-01-17', 'status' => 'cancelled' ) ),
			static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $own['id'], 'date' => '2027-01-16', 'groupId' => 0 ) ),
			static fn() => Field_Service_Meetings::save_date( array( 'date' => '2027-01-21', 'groupId' => 0, 'startTime' => '18:00', 'locationLabel' => 'Hall' ) ),
			static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $one['overrideId'], 'rowVersion' => 1, 'status' => 'cancelled' ) ),
			static fn() => Field_Service_Meetings::remove_date( (string) $one['overrideId'], array( 'rowVersion' => 1 ) ),
		);
		foreach ( $forbidden as $callback ) {
			$this->assertDomainError( $code['code'], $callback );
		}
		self::assertSame( 1, $this->db->tables['field_service_meeting_arrangements'][ $own['id'] ]['group_id'] );
		self::assertCount( 1, $this->db->tables['field_service_meeting_occurrences'] );

		// The Secretary may move a group's meeting to the whole congregation and back.
		$this->signIn( self::SECRETARY );
		$moved = Field_Service_Meetings::save_arrangement( array( 'id' => $own['id'], 'rowVersion' => 1, 'groupId' => 0 ) );
		self::assertSame( array( 0, 'Whole congregation' ), array( $moved['groupId'], $moved['groupName'] ) );
		$back = Field_Service_Meetings::save_arrangement( array( 'id' => $own['id'], 'rowVersion' => 2, 'groupId' => 2 ) );
		self::assertSame( array( 2, 'Group 2' ), array( $back['groupId'], $back['groupName'] ) );
		Field_Service_Meetings::remove_date( (string) $one['overrideId'], array( 'rowVersion' => 1 ) );
		Field_Service_Meetings::retire_arrangement( $whole['id'], array( 'rowVersion' => 1 ) );
		self::assertArrayNotHasKey( $whole['id'], $this->db->tables['field_service_meeting_arrangements'] );
	}

	public function test_whole_congregation_meetings_count_towards_the_limit(): void {
		for ( $i = 0; $i < Field_Service_Meetings::MAX_ARRANGEMENTS; $i++ ) {
			$id = 'fsm-whole-' . $i;
			$this->db->tables['field_service_meeting_arrangements'][ $id ] = array(
				'id'                       => $id,
				'group_id'                 => 0,
				'weekday'                  => 1 + ( $i % 7 ),
				'start_time'               => '09:00',
				'location_label'           => 'Hall',
				'details_encrypted'        => null,
				'conductor_participant_id' => null,
				'rotation_start_date'      => null,
				'row_version'              => 1,
			);
		}
		$this->assertDomainError( 'too_many_arrangements', static fn() => Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) ) );
	}

	public function test_a_rotation_follows_the_calendar_and_flags_an_away_brother_without_replacing_him(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		// Away the whole week of 23 January: not checked for a rotation.
		$this->db->participants['participant-servant-2']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-01-22', 'end' => '2027-01-24', 'days' => 'both', 'note' => '' ) ) );
		$case    = $this->fixture['rotation']['saveArrangementRotation'];
		$request = array( 'id' => $weekly['id'], 'rowVersion' => 1 ) + array_diff_key( $case['request'], array_flip( array( 'id', 'rowVersion' ) ) );
		$saved   = Field_Service_Meetings::save_arrangement( $request );
		self::assertSame( $case['responseConductorParticipantId'], $saved['conductorParticipantId'] );
		self::assertSame( $case['responseRotationStartDate'], $saved['rotationStartDate'] );
		self::assertSame(
			array(
				array( 'participantId' => 'participant-elder-1', 'name' => 'Alan Elder' ),
				array( 'participantId' => 'participant-servant-2', 'name' => 'Ben Servant' ),
			),
			$saved['conductorRotation']
		);

		$meetings = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-30' )['meetings'];
		$keys     = array( 'date', 'status', 'changed', 'detailsChanged', 'conductorParticipantId', 'conductorName', 'conductorFromRotation', 'conductorAway' );
		$pick     = static fn( array $rows ): array => array_map( static fn( array $row ): array => array_intersect_key( $row, array_flip( $keys ) ), $rows );
		self::assertSame( $pick( $this->fixture['rotation']['meetings'] ), $pick( $meetings ) );

		// The Overview shows no conductor for the away brother's date.
		$items = array_column( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-servant-2' ), null, 'date' );
		$away  = $this->fixture['rotation']['assignmentsAwayDate'];
		self::assertSame( array_keys( $away ), array_keys( $items['2027-01-23'] ) );
		self::assertNull( $items['2027-01-23']['conductorName'] );
		self::assertSame( $away['youConduct'], $items['2027-01-23']['youConduct'], 'His turn, but he is away.' );
		self::assertSame( 'Alan Elder', $items['2027-01-16']['conductorName'] );
		self::assertFalse( $items['2027-01-16']['youConduct'] );
		self::assertTrue( Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-elder-1' )[0]['youConduct'], 'His turn in the rotation.' );

		// A cancelled week still uses its brother's turn.
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		self::assertSame( array( 'participant-elder-1', true, false ), array( $cancel['conductorParticipantId'], $cancel['conductorFromRotation'], $cancel['detailsChanged'] ) );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-30' )['meetings'], null, 'date' );
		self::assertSame( 'participant-servant-2', $listed['2027-01-23']['conductorParticipantId'] );

		// Changing the time alone of the away brother's date is refused; naming another brother is a change of its own.
		$this->assertDomainError( 'conductor_away', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'startTime' => '09:00' ) ) );
		$changed = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( array( 'participant-elder-3', 'Carl Elder', false, false, true ), array( $changed['conductorParticipantId'], $changed['conductorName'], $changed['conductorFromRotation'], $changed['conductorAway'], $changed['detailsChanged'] ) );
		// A dated change starts from that date's brother: naming him is no change.
		$same = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-30', 'conductorParticipantId' => 'participant-elder-1', 'status' => 'cancelled' ) );
		self::assertFalse( $same['detailsChanged'] );

		// Restoring the only-cancelled date checks him, but not for being away.
		$this->db->participants['participant-elder-1']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-01-16', 'end' => '2027-01-16', 'days' => 'both', 'note' => '' ) ) );
		$restored = Field_Service_Meetings::save_date( array( 'overrideId' => $cancel['overrideId'], 'rowVersion' => 1, 'status' => 'scheduled' ) );
		self::assertSame( array( 'scheduled', true, true, false ), array( $restored['status'], $restored['conductorFromRotation'], $restored['conductorAway'], $restored['detailsChanged'] ) );

		// A change to the rotation shows on the only-cancelled dates too.
		Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'conductorRotation' => array( 'participant-elder-3', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-16' ) );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-30' )['meetings'], null, 'date' );
		self::assertSame( array( 'participant-elder-3', 'participant-elder-3' ), array( $listed['2027-01-16']['conductorParticipantId'], $listed['2027-01-30']['conductorParticipantId'] ) );
		self::assertSame( 'participant-elder-3', $listed['2027-01-23']['conductorParticipantId'], 'The changed date keeps its own conductor.' );

		// Picking one conductor (an older app) replaces the rotation.
		$single = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( array( 'participant-elder-3', array(), null ), array( $single['conductorParticipantId'], $single['conductorRotation'], $single['rotationStartDate'] ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_rotations'] );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-30' )['meetings'], null, 'date' );
		self::assertSame( array( 'participant-elder-3', false ), array( $listed['2027-01-16']['conductorParticipantId'], $listed['2027-01-16']['conductorFromRotation'] ) );
	}

	public function test_a_rotation_is_validated_and_cleared(): void {
		$base = array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' );
		$two  = array( 'participant-elder-1', 'participant-servant-2' );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => $two, 'conductorParticipantId' => 'participant-elder-3' ) ) );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array( 'participant-elder-1' ) ) ) );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array( 'participant-elder-1', 'participant-elder-1' ) ) ) );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array_map( static fn( int $i ): string => 'p-' . $i, range( 1, 13 ) ) ) ) );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array( 'participant-elder-1', 7 ) ) ) );
		$this->assertDomainError( 'rotation_invalid', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'rotationStartDate' => '2027-01-16' ) ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => $two, 'rotationStartDate' => '2027-01-17' ) ) );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array( 'participant-elder-1', 'participant-sister-4' ) ) ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );
		self::assertSame( array(), $this->db->tables['field_service_meeting_rotations'] );

		// Absent, the first turn is the next meeting date on or after today.
		$saved = Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => $two ) );
		self::assertSame( '2027-01-16', $saved['rotationStartDate'] );
		$kept = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 1, 'locationLabel' => 'Hall annex' ) );
		self::assertSame( array( 2, '2027-01-16' ), array( count( $kept['conductorRotation'] ), $kept['rotationStartDate'] ), 'An absent key keeps the rotation.' );
		$cleared = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 2, 'conductorRotation' => array() ) );
		self::assertSame( array( array(), null, null ), array( $cleared['conductorRotation'], $cleared['rotationStartDate'], $cleared['conductorParticipantId'] ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_rotations'] );

		// Retiring a rotating meeting removes its rotation.
		$again = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 3, 'conductorRotation' => $two, 'rotationStartDate' => '2027-01-09' ) );
		self::assertSame( '2027-01-09', $again['rotationStartDate'], 'A first turn in the past is kept.' );
		self::assertCount( 2, $this->db->tables['field_service_meeting_rotations'] );
		// Changing the brothers of an older rotation moves its first turn to
		// the next meeting (16 January, Ben's turn). Ben is taken off, so the
		// next brother after him who stays (Alan) goes first. A brother who
		// joined after the old first turn is checked on the new one.
		$this->db->participants['participant-elder-3']['join_date'] = '2027-01-12';
		$reordered = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 4, 'conductorRotation' => array( 'participant-elder-3', 'participant-elder-1' ), 'rotationStartDate' => '2027-01-09' ) );
		self::assertSame( array( '2027-01-16', array( 'participant-elder-1', 'participant-elder-3' ) ), array( $reordered['rotationStartDate'], array_column( $reordered['conductorRotation'], 'participantId' ) ) );
		$this->db->participants['participant-elder-3']['join_date'] = null;
		Field_Service_Meetings::retire_arrangement( $saved['id'], array( 'rowVersion' => 5 ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_rotations'] );
		self::assertStringNotContainsString( 'participant-', (string) wp_json_encode( $this->db->audit ), 'Audit events record no brothers.' );
	}

	public function test_a_weekday_change_moves_the_first_turn_and_keeps_the_brother_due_next(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		// Saturdays from 9 January: on 16 January (the next date) it is Ben's turn.
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-09' ) );
		$moved  = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'weekday' => 3 ) );
		self::assertSame( '2027-01-13', $moved['rotationStartDate'] );
		self::assertSame( array( 'participant-servant-2', 'participant-elder-3', 'participant-elder-1' ), array_column( $moved['conductorRotation'], 'participantId' ) );
		$meetings = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' )['meetings'];
		self::assertSame( array( 'Ben Servant', 'Carl Elder' ), array_column( $meetings, 'conductorName' ) );
	}

	public function test_adding_a_brother_to_an_older_rotation_keeps_the_brother_due_next(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		// Saturdays from 2 January: 9 January was Ben's, 16 January is Carl's.
		$this->db->participants['participant-servant-6'] = MeetingsWpdb::person( 'participant-servant-6', 'Finn', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-02' ) );
		$added  = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3', 'participant-servant-6' ), 'rotationStartDate' => '2027-01-02' ) );
		self::assertSame( '2027-01-16', $added['rotationStartDate'] );
		self::assertSame( array( 'participant-elder-3', 'participant-servant-6', 'participant-elder-1', 'participant-servant-2' ), array_column( $added['conductorRotation'], 'participantId' ) );
		// A first turn chosen afresh is kept as sent.
		$chosen = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-23' ) );
		self::assertSame( array( '2027-01-23', $rotation ), array( $chosen['rotationStartDate'], array_column( $chosen['conductorRotation'], 'participantId' ) ) );
	}

	public function test_dates_before_a_future_first_turn_have_no_brother(): void {
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ), 'rotationStartDate' => '2027-01-23' ) );
		$meetings = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31' )['meetings'];
		self::assertSame( array( '2027-01-16', '2027-01-23', '2027-01-30' ), array_column( $meetings, 'date' ) );
		self::assertSame( array( null, 'Alan Elder', 'Ben Servant' ), array_column( $meetings, 'conductorName' ) );
	}

	public function test_moving_the_day_after_todays_meeting_counts_it_as_held(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		// Saturday 16 January at noon: Alan held the 08:30 meeting this morning.
		$GLOBALS['clm_test_now'] = '2027-01-16 12:00:00';
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-16' ) );
		$moved  = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'weekday' => 7 ) );
		self::assertSame( '2027-01-17', $moved['rotationStartDate'] );
		self::assertSame( array( 'participant-servant-2', 'participant-elder-3', 'participant-elder-1' ), array_column( $moved['conductorRotation'], 'participantId' ) );
	}

	// ---- Meeting types, monthly meetings and older apps (plugin 0.1.219) -------------------

	public function test_types_repeats_and_the_monthly_flag_match_the_fixture(): void {
		$limits = $this->fixture['limits'];
		self::assertSame( $limits['types'], Field_Service_Meetings::TYPES );
		self::assertSame( $limits['repeats'], Pattern::REPEATS );
		self::assertSame( $limits['meetingRepeats'], array_merge( array( Field_Service_Meetings::REPEAT_ONCE ), Pattern::REPEATS ) );
		self::assertSame( $this->fixture['types']['labels'], Field_Service_Meetings::TYPE_LABELS );
		self::assertSame( array_keys( Field_Service_Meetings::TYPE_LABELS ), Field_Service_Meetings::TYPES, 'The headings follow the types order.' );
		self::assertSame( $this->fixture['types']['default'], Field_Service_Meetings::TYPE_MIDWEEK );
		self::assertSame( array( 'type', 'repeat', 'monthWeek', 'groupTurns', 'groupTurnsStartDate' ), array_slice( Field_Service_Meetings::ARRANGEMENT_KEYS, -5 ) );
		self::assertSame( array( 'type', 'turnMovesOn', 'turnGroupId' ), array_slice( Field_Service_Meetings::DATE_KEYS, -3 ) );
		self::assertNotContains( 'repeat', Field_Service_Meetings::DATE_KEYS );
		self::assertCount( 16, $this->fixture['errors'], 'Types, monthly meetings and groups taking turns add no error code.' );
		foreach ( array( 'bundle', 'browserBundle' ) as $route ) {
			self::assertSame( array( 'from', 'to', 'wholeCongregation', 'monthly', 'groupTurns' ), $this->fixture['routes'][ $route ]['queryKeys'] );
		}
		foreach ( array( '/includes/Rest/Mobile_Routes.php', '/includes/Rest/Routes.php' ) as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__ ) . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
			self::assertStringContainsString( "\$request->get_param( 'wholeCongregation' ), \$request->get_param( 'monthly' ), \$request->get_param( 'groupTurns' )", str_replace( '$r->', '$request->', $source ), $file );
		}
		foreach ( array( 'schedulePdf', 'browserSchedulePdf' ) as $route ) {
			self::assertSame( array( 'month', 'year', 'months' ), $this->fixture['routes'][ $route ]['queryKeys'] );
			self::assertSame( 'GET', $this->fixture['routes'][ $route ]['method'] );
		}
		self::assertSame( 'field-service:read', $this->fixture['routes']['schedulePdf']['scope'], 'The PDF uses a scope every paired administrator phone already has.' );
		// The three key lists are the same list: the domain constants, the phone routes' literals and the fixture.
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( 'Controller::body( $r, Field_Service_Meetings::ARRANGEMENT_KEYS, 16384 )', $routes );
		self::assertStringContainsString( 'Controller::body( $r, Field_Service_Meetings::DATE_KEYS, 16384 )', $routes );
	}

	public function test_the_schema_adds_type_repeat_and_month_week_with_defaults_that_read_as_midweek_weekly(): void {
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$start     = (int) strpos( $installer, "CREATE TABLE {\$tables['field_service_meeting_arrangements']}" );
		$middle    = (int) strpos( $installer, "CREATE TABLE {\$tables['field_service_meeting_occurrences']}" );
		$end       = (int) strpos( $installer, "CREATE TABLE {\$tables['field_service_meeting_rotations']}" );
		$meetings  = substr( $installer, $start, $middle - $start );
		$dates     = substr( $installer, $middle, $end - $middle );
		self::assertStringContainsString( "weekday tinyint(3) unsigned NOT NULL,\n\t\t\tmeeting_type varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'midweek',\n\t\t\trepeat_kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'weekly',\n\t\t\tmonth_week tinyint(3) unsigned NOT NULL DEFAULT 0,\n", $meetings );
		self::assertStringContainsString( "details_changed tinyint(1) unsigned NOT NULL DEFAULT 0,\n\t\t\tmeeting_type varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'midweek',\n", $dates );
		self::assertStringNotContainsString( 'repeat_kind', $dates, 'A dated row has no pattern of its own.' );
		// REPEAT is a reserved word in MySQL: no column is called that.
		self::assertSame( 0, preg_match( '/^\s*repeat\s/m', $meetings ) );
		self::assertStringNotContainsString( 'migrate_field_service_meeting', $installer, 'The defaults do the upgrade: no migration is needed.' );

		// A row written before the columns existed reads as Midweek, weekly.
		$this->db->tables['field_service_meeting_arrangements']['fsm-old'] = array(
			'id'                       => 'fsm-old',
			'group_id'                 => 1,
			'weekday'                  => 6,
			'start_time'               => '08:30',
			'location_label'           => 'Kingdom Hall',
			'details_encrypted'        => null,
			'conductor_participant_id' => null,
			'rotation_start_date'      => null,
			'row_version'              => 1,
		);
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-24' );
		self::assertSame( array( 'midweek', 'weekly', null ), array( $bundle['arrangements'][0]['type'], $bundle['arrangements'][0]['repeat'], $bundle['arrangements'][0]['monthWeek'] ) );
		self::assertSame( array( 'midweek', 'midweek' ), array_column( $bundle['meetings'], 'type' ) );
		self::assertSame( array( 'weekly', 'weekly' ), array_column( $bundle['meetings'], 'repeat' ) );
		self::assertSame( 'midweek', Field_Service_Meetings::type_of( array( 'meeting_type' => 'something_else' ) ), 'An unknown stored type is never trusted.' );
		self::assertSame( 'cart_witnessing', Field_Service_Meetings::type_of( array( 'meeting_type' => 'cart_witnessing' ) ) );
	}

	public function test_a_start_time_typed_without_a_colon_is_stored_as_hh_mm(): void {
		$base  = array( 'groupId' => 1, 'weekday' => 6, 'locationLabel' => 'Kingdom Hall' );
		$input = $this->fixture['types']['startTimeInput'];
		self::assertGreaterThanOrEqual( 6, count( $input['accepted'] ) );
		foreach ( $input['accepted'] as $typed => $stored ) {
			$saved = Field_Service_Meetings::save_arrangement( array( 'startTime' => (string) $typed ) + $base );
			self::assertSame( $stored, $saved['startTime'], (string) $typed );
			self::assertSame( $stored, $this->db->tables['field_service_meeting_arrangements'][ $saved['id'] ]['start_time'] );
			$date = Field_Service_Meetings::save_date( array( 'date' => '2027-01-20', 'groupId' => 1, 'startTime' => ' ' . $typed . ' ', 'locationLabel' => 'Hall' ) );
			self::assertSame( $stored, $date['startTime'], (string) $typed );
		}
		$count = count( $this->db->tables['field_service_meeting_arrangements'] );
		foreach ( array_merge( $input['refused'], array( null, 830, '8:30 am', "8:30\n9" ) ) as $typed ) {
			$this->assertDomainMessage( 'invalid_time', 'Enter the start time, for example 08:30.', static fn() => Field_Service_Meetings::save_arrangement( array( 'startTime' => $typed ) + $base ) );
		}
		self::assertCount( $count, $this->db->tables['field_service_meeting_arrangements'] );
	}

	public function test_a_cart_witnessing_meeting_is_for_one_group_and_has_no_conductor(): void {
		$types   = $this->fixture['types'];
		$created = Field_Service_Meetings::save_arrangement( $types['saveCartCreate']['request'] );
		$expect  = self::ofOneGroup( $types['saveCartCreate']['response'] );
		self::assertSame( array_keys( $expect ), array_keys( $created ) );
		$expect['id'] = $created['id'];
		self::assertSame( $expect, $created );
		$stored = $this->db->tables['field_service_meeting_arrangements'][ $created['id'] ];
		self::assertSame( array( 'cart_witnessing', 'weekly', 0, null, null ), array( $stored['meeting_type'], $stored['repeat_kind'], $stored['month_week'], $stored['conductor_participant_id'], $stored['rotation_start_date'] ) );

		// Naming a conductor, brothers who take turns or a first turn is refused, not dropped.
		$base = $types['saveCartCreate']['request'];
		$this->assertDomainMessage( $types['cartWithConductor']['code'], 'Cart Witnessing has no conductor. Only the group is chosen.', static fn() => Field_Service_Meetings::save_arrangement( $types['cartWithConductor']['request'] ) );
		self::assertSame( 409, $types['cartWithConductor']['status'] );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ) ) ) );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'rotationStartDate' => '2027-01-16' ) ) );
		// The whole congregation is not one group.
		$this->assertDomainMessage( $types['cartWholeCongregation']['code'], 'Cart Witnessing is for one group. Choose a group, not the whole congregation.', static fn() => Field_Service_Meetings::save_arrangement( $types['cartWholeCongregation']['request'] ) );
		self::assertSame( 403, $types['cartWholeCongregation']['status'] );
		self::assertCount( 1, $this->db->tables['field_service_meeting_arrangements'], 'Nothing was saved by the refused requests.' );
		// "No conductor" said out loud is the same as saying nothing.
		$quiet = Field_Service_Meetings::save_arrangement( array( 'weekday' => 5, 'conductorParticipantId' => null, 'conductorRotation' => array(), 'rotationStartDate' => '' ) + $base );
		self::assertSame( array( 'cart_witnessing', null, array(), null ), array( $quiet['type'], $quiet['conductorParticipantId'], $quiet['conductorRotation'], $quiet['rotationStartDate'] ) );

		// Its dates: no conductor, no whole congregation, and they carry its type.
		$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-17' );
		self::assertSame( array( 'cart_witnessing', 'cart_witnessing' ), array_column( $bundle['meetings'], 'type' ) );
		self::assertSame( array( null, null ), array_column( $bundle['meetings'], 'conductorParticipantId' ) );
		self::assertSame( array( false, false ), array_column( $bundle['meetings'], 'conductorFromRotation' ) );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $created['id'], 'date' => '2027-01-16', 'conductorParticipantId' => 'participant-elder-1' ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'arrangementId' => $created['id'], 'date' => '2027-01-16', 'groupId' => 0 ) ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_occurrences'] );
		$changed = Field_Service_Meetings::save_date( array( 'arrangementId' => $created['id'], 'date' => '2027-01-16', 'startTime' => '10.00', 'conductorParticipantId' => null ) );
		self::assertSame( array( 'cart_witnessing', 'weekly', '10:00', null, true ), array( $changed['type'], $changed['repeat'], $changed['startTime'], $changed['conductorParticipantId'], $changed['detailsChanged'] ) );
		self::assertSame( 'cart_witnessing', $this->db->tables['field_service_meeting_occurrences'][ (string) $changed['overrideId'] ]['meeting_type'] );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $changed['overrideId'], 'rowVersion' => 1, 'conductorParticipantId' => 'participant-elder-1' ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $changed['overrideId'], 'rowVersion' => 1, 'groupId' => 0 ) ) );
		self::assertSame( 1, $this->db->tables['field_service_meeting_occurrences'][ (string) $changed['overrideId'] ]['row_version'] );

		// The publisher's Overview item is the fixture's, type included.
		Field_Service_Meetings::retire_arrangement( $quiet['id'], array( 'rowVersion' => 1 ) );
		Field_Service_Meetings::remove_date( (string) $changed['overrideId'], array( 'rowVersion' => 1 ) );
		$this->rename( $created['id'], 'fsm-arr-cart-1' );
		self::assertSame( $types['assignmentsCart'], Field_Service_Meetings::overview_for_group( 1, '2027-01-11', 'participant-1' )[0] );
	}

	public function test_changing_a_meeting_to_cart_witnessing_clears_its_conductors_and_gives_its_dates_the_type(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ) ) );
		$other  = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-23', 'conductorParticipantId' => 'participant-elder-3' ) );
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-30', 'status' => 'cancelled' ) );
		self::assertSame( 'participant-elder-3', $other['conductorParticipantId'] );

		// A type that keeps a conductor changes nothing else: the dates get the type.
		$afternoon = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'type' => 'afternoon_witnessing' ) );
		self::assertSame( array( 'afternoon_witnessing', 2, 2 ), array( $afternoon['type'], $afternoon['rowVersion'], count( $afternoon['conductorRotation'] ) ) );
		foreach ( array( $other, $cancel ) as $date ) {
			$row = $this->db->tables['field_service_meeting_occurrences'][ (string) $date['overrideId'] ];
			self::assertSame( array( 'afternoon_witnessing', 2 ), array( $row['meeting_type'], $row['row_version'] ) );
		}
		self::assertSame( 'participant-elder-3', $this->db->tables['field_service_meeting_occurrences'][ (string) $other['overrideId'] ]['conductor_participant_id'] );
		self::assertSame( array( 'afternoon_witnessing' ), array_values( array_unique( array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31' )['meetings'], 'type' ) ) ) );

		// Cart Witnessing: the rotation, and the conductor chosen for one date, go.
		$cart = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'type' => 'cart_witnessing' ) );
		self::assertSame( array( 'cart_witnessing', null, array(), null, 3 ), array( $cart['type'], $cart['conductorParticipantId'], $cart['conductorRotation'], $cart['rotationStartDate'], $cart['rowVersion'] ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_rotations'] );
		$stored = $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ];
		self::assertSame( array( null, null ), array( $stored['conductor_participant_id'], $stored['rotation_start_date'] ) );
		foreach ( array( $other, $cancel ) as $date ) {
			$row = $this->db->tables['field_service_meeting_occurrences'][ (string) $date['overrideId'] ];
			self::assertSame( array( 'cart_witnessing', null ), array( $row['meeting_type'], $row['conductor_participant_id'] ) );
		}
		foreach ( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31' )['meetings'] as $meeting ) {
			self::assertSame( array( 'cart_witnessing', null, null, false, false ), array( $meeting['type'], $meeting['conductorParticipantId'], $meeting['conductorName'], $meeting['conductorFromRotation'], $meeting['conductorAway'] ), $meeting['date'] );
		}
		// One conductor is cleared the same way, with the type sent beside other changes.
		$single = Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 3, 'startTime' => '09:00', 'locationLabel' => 'Hall', 'conductorParticipantId' => 'participant-elder-3' ) );
		$carted = Field_Service_Meetings::save_arrangement( array( 'id' => $single['id'], 'rowVersion' => 1, 'type' => 'cart_witnessing', 'startTime' => '10:00' ) );
		self::assertSame( array( 'cart_witnessing', null, '10:00' ), array( $carted['type'], $carted['conductorParticipantId'], $carted['startTime'] ) );
		// Back to Midweek: it may have a conductor again.
		$back = Field_Service_Meetings::save_arrangement( array( 'id' => $single['id'], 'rowVersion' => 2, 'type' => 'midweek', 'conductorParticipantId' => 'participant-elder-3' ) );
		self::assertSame( array( 'midweek', 'participant-elder-3' ), array( $back['type'], $back['conductorParticipantId'] ) );
		// And a type change with a conductor in the same request is refused for cart.
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $single['id'], 'rowVersion' => 3, 'type' => 'cart_witnessing', 'conductorParticipantId' => 'participant-elder-3' ) ) );
		self::assertSame( 'midweek', $this->db->tables['field_service_meeting_arrangements'][ $single['id'] ]['meeting_type'] );
	}

	public function test_a_meeting_cannot_become_cart_witnessing_while_a_coming_date_is_for_the_whole_congregation(): void {
		$case = $this->fixture['types']['cartWithWholeCongregationDate'];
		$this->stored( 'fsm-arr-sat-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		$whole = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'groupId' => 0 ) );
		self::assertSame( 0, $whole['groupId'] );

		$this->assertDomainMessage( $case['code'], $case['message'], static fn() => Field_Service_Meetings::save_arrangement( $case['request'] ) );
		self::assertSame( 403, $case['status'] );
		$stored = $this->db->tables['field_service_meeting_arrangements']['fsm-arr-sat-1'];
		self::assertSame( array( 'midweek', 1, 'participant-elder-1' ), array( $stored['meeting_type'], $stored['row_version'], $stored['conductor_participant_id'] ), 'Nothing was saved.' );
		self::assertSame( 'midweek', $this->db->tables['field_service_meeting_occurrences'][ (string) $whole['overrideId'] ]['meeting_type'] );

		// Once that date is the group's again, the meeting can change.
		Field_Service_Meetings::save_date( array( 'overrideId' => $whole['overrideId'], 'rowVersion' => 1, 'groupId' => 1 ) );
		$cart = Field_Service_Meetings::save_arrangement( $case['request'] );
		self::assertSame( array( 'cart_witnessing', 2 ), array( $cart['type'], $cart['rowVersion'] ) );
		self::assertSame( 'cart_witnessing', $this->db->tables['field_service_meeting_occurrences'][ (string) $whole['overrideId'] ]['meeting_type'] );
	}

	public function test_a_removed_or_past_whole_congregation_date_does_not_stop_a_meeting_becoming_cart_witnessing(): void {
		$case = $this->fixture['types']['cartWithWholeCongregationDate'];
		$this->stored( 'fsm-arr-sat-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$whole = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'groupId' => 0 ) );
		// A whole-congregation date before today is history: no screen lists it.
		$this->db->tables['field_service_meeting_occurrences']['past'] = array( 'id' => 'past', 'occurrence_date' => '2027-01-09' ) + $this->db->tables['field_service_meeting_occurrences'][ (string) $whole['overrideId'] ];
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( $case['request'] ) );
		Field_Service_Meetings::remove_date( (string) $whole['overrideId'], array( 'rowVersion' => 1 ) );
		$cart = Field_Service_Meetings::save_arrangement( $case['request'] );
		self::assertSame( 'cart_witnessing', $cart['type'] );
		// A past date keeps the type it had.
		self::assertSame( 'midweek', $this->db->tables['field_service_meeting_occurrences']['past']['meeting_type'] );

		// A date that the same save removes anyway does not count either: a
		// new weekday takes the coming dates with it.
		$this->stored( 'fsm-arr-sun-1', array( 'groupId' => 1, 'weekday' => 7, 'startTime' => '09:30', 'locationLabel' => 'Kingdom Hall' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sun-1', 'date' => '2027-01-17', 'groupId' => 0 ) );
		$moved = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sun-1', 'rowVersion' => 1, 'type' => 'cart_witnessing', 'weekday' => 5 ) );
		self::assertSame( array( 'cart_witnessing', 5 ), array( $moved['type'], $moved['weekday'] ) );
		// Moving the meeting itself from the whole congregation to a group takes its own dates along.
		$this->stored( 'fsm-arr-whole-1', array( 'groupId' => 0, 'weekday' => 4, 'startTime' => '09:30', 'locationLabel' => 'Kingdom Hall' ) );
		$cancelled = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-whole-1', 'date' => '2027-01-14', 'status' => 'cancelled' ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-whole-1', 'rowVersion' => 1, 'type' => 'cart_witnessing' ) ) );
		$grouped = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-whole-1', 'rowVersion' => 1, 'type' => 'cart_witnessing', 'groupId' => 2 ) );
		self::assertSame( array( 'cart_witnessing', 2 ), array( $grouped['type'], $grouped['groupId'] ) );
		self::assertSame( array( 2, 'cart_witnessing' ), array( $this->db->tables['field_service_meeting_occurrences'][ (string) $cancelled['overrideId'] ]['group_id'], $this->db->tables['field_service_meeting_occurrences'][ (string) $cancelled['overrideId'] ]['meeting_type'] ) );
	}

	public function test_a_type_change_by_a_group_overseer_is_not_blocked_by_a_past_date_of_another_group(): void {
		$GLOBALS['clm_test_users'][ self::GROUP_TWO_OVERSEER ] = $this->account( self::GROUP_TWO_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->db->userGroups[ self::GROUP_TWO_OVERSEER ]      = array( 2 );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		$coming = Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-16', 'conductorParticipantId' => 'participant-servant-2' ) );
		// Last month one Saturday went to the whole congregation, and one to Group 2: history no screen lists.
		$template = $this->db->tables['field_service_meeting_occurrences'][ (string) $coming['overrideId'] ];
		$this->db->tables['field_service_meeting_occurrences']['past-whole'] = array(
			'id'              => 'past-whole',
			'occurrence_date' => '2026-12-26',
			'group_id'        => 0,
		) + $template;
		$this->db->tables['field_service_meeting_occurrences']['past-two']   = array(
			'id'              => 'past-two',
			'occurrence_date' => '2027-01-02',
			'group_id'        => 2,
		) + $template;

		// Group 1's overseer changes the type: the past dates of groups he does not manage do not stand in the way.
		$this->signIn( self::GROUP_OVERSEER );
		$afternoon = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'type' => 'afternoon_witnessing' ) );
		self::assertSame( array( 'afternoon_witnessing', 2 ), array( $afternoon['type'], $afternoon['rowVersion'] ) );
		$rows = $this->db->tables['field_service_meeting_occurrences'];
		self::assertSame( array( 'afternoon_witnessing', 2 ), array( $rows[ (string) $coming['overrideId'] ]['meeting_type'], $rows[ (string) $coming['overrideId'] ]['row_version'] ) );
		foreach ( array( 'past-whole', 'past-two' ) as $past ) {
			self::assertSame( array( 'midweek', 1, 'participant-servant-2' ), array( $rows[ $past ]['meeting_type'], $rows[ $past ]['row_version'], $rows[ $past ]['conductor_participant_id'] ), $past );
		}
		// To Cart Witnessing: only the coming date loses its conductor; the past ones keep theirs.
		$cart = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'type' => 'cart_witnessing' ) );
		self::assertSame( 'cart_witnessing', $cart['type'] );
		$rows = $this->db->tables['field_service_meeting_occurrences'];
		self::assertSame( array( 'cart_witnessing', null ), array( $rows[ (string) $coming['overrideId'] ]['meeting_type'], $rows[ (string) $coming['overrideId'] ]['conductor_participant_id'] ) );
		foreach ( array( 'past-whole', 'past-two' ) as $past ) {
			self::assertSame( array( 'midweek', 'participant-servant-2' ), array( $rows[ $past ]['meeting_type'], $rows[ $past ]['conductor_participant_id'] ), $past );
		}

		// A coming date of another group still needs that group.
		$this->signIn( self::SECRETARY );
		Field_Service_Meetings::save_date( array( 'overrideId' => $coming['overrideId'], 'rowVersion' => 3, 'groupId' => 2 ) );
		$this->signIn( self::GROUP_OVERSEER );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'type' => 'midweek' ) ) );
		self::assertSame( 'cart_witnessing', $this->db->tables['field_service_meeting_arrangements'][ $weekly['id'] ]['meeting_type'] );
	}

	public function test_a_one_off_has_its_own_type_and_a_date_keeps_its_meetings_type(): void {
		$types = $this->fixture['types'];
		// A one-off with no type is Midweek, as an older app adds it.
		$plain = Field_Service_Meetings::save_date( $this->fixture['addOneOff']['request'] );
		self::assertSame( array( 'midweek', 'once', 'participant-servant-2' ), array( $plain['type'], $plain['repeat'], $plain['conductorParticipantId'] ) );
		self::assertSame( array_keys( self::ofOneGroup( $this->fixture['bundle']['meetings'][1] ) ), array_keys( $plain ) );
		$cart = Field_Service_Meetings::save_date( $types['addOneOffCart']['request'] );
		self::assertSame( array( $types['addOneOffCart']['responseType'], $types['addOneOffCart']['responseRepeat'], null ), array( $cart['type'], $cart['repeat'], $cart['conductorParticipantId'] ) );
		self::assertSame( 'cart_witnessing', $this->db->tables['field_service_meeting_occurrences'][ (string) $cart['overrideId'] ]['meeting_type'] );
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( $types['addOneOffCart']['request'] + array( 'conductorParticipantId' => 'participant-elder-1' ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'groupId' => 0 ) + $types['addOneOffCart']['request'] ) );
		$this->assertDomainMessage( 'invalid_request', 'Choose Midweek, Cart Witnessing or Afternoon Witnessing.', static fn() => Field_Service_Meetings::save_date( array( 'type' => 'evening' ) + $types['addOneOffCart']['request'] ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_date( array( 'type' => null ) + $types['addOneOffCart']['request'] ) );

		// A stored one-off may change type; becoming cart clears its conductor.
		$became = Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 1, 'type' => 'cart_witnessing' ) );
		self::assertSame( array( 'cart_witnessing', null, 2 ), array( $became['type'], $became['conductorParticipantId'], $became['rowVersion'] ) );
		// Without a type key the stored type's rules still hold (an older app).
		$this->assertDomainError( 'conductor_not_eligible', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 2, 'conductorParticipantId' => 'participant-elder-1' ) ) );
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 2, 'groupId' => 0 ) ) );
		$later = Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 2, 'startTime' => '19:00' ) );
		self::assertSame( array( 'cart_witnessing', '19:00' ), array( $later['type'], $later['startTime'] ) );
		$afternoon = Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 3, 'type' => 'afternoon_witnessing', 'conductorParticipantId' => 'participant-elder-1', 'groupId' => 0 ) );
		self::assertSame( array( 'afternoon_witnessing', 'participant-elder-1', 0, 'once' ), array( $afternoon['type'], $afternoon['conductorParticipantId'], $afternoon['groupId'], $afternoon['repeat'] ) );
		// A whole-congregation one-off cannot become cart.
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $plain['overrideId'], 'rowVersion' => 4, 'type' => 'cart_witnessing' ) ) );

		// One date of a repeating meeting keeps its meeting's type.
		$case = $types['dateOfRepeatingMeeting'];
		$this->stored( 'fsm-arr-sat-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$this->assertDomainMessage( $case['code'], 'One date keeps its meeting’s type. Change the meeting itself.', static fn() => Field_Service_Meetings::save_date( $case['request'] ) );
		self::assertSame( 400, $case['status'] );
		$same = Field_Service_Meetings::save_date( array( 'type' => 'midweek', 'status' => 'cancelled' ) + $case['request'] );
		self::assertSame( array( 'midweek', 'weekly', 'cancelled' ), array( $same['type'], $same['repeat'], $same['status'] ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $same['overrideId'], 'rowVersion' => 1, 'type' => 'afternoon_witnessing' ) ) );
		$kept = Field_Service_Meetings::save_date( array( 'overrideId' => $same['overrideId'], 'rowVersion' => 1, 'type' => 'midweek', 'status' => 'scheduled' ) );
		self::assertSame( array( 'midweek', 'scheduled' ), array( $kept['type'], $kept['status'] ) );
		$this->assertDomainMessage( 'invalid_request', 'A repeating meeting keeps its date. Cancel this date and add a one-off meeting instead.', static fn() => Field_Service_Meetings::save_date( array( 'overrideId' => $same['overrideId'], 'rowVersion' => 2, 'date' => '2027-01-17' ) ) );
	}

	public function test_an_older_app_is_held_to_the_stored_type_and_never_lists_a_monthly_meeting(): void {
		$older = $this->fixture['olderApps'];
		$this->storeOlderAppsState();
		$state = $this->db->tables;
		$reset = function () use ( $state ): void {
			$this->db->tables = $state;
		};

		// Its list: the weekly meetings of every type, and nothing of the monthly one.
		$query  = $older['bundleQuery'];
		$bundle = Field_Service_Meetings::bundle( $query['from'], $query['to'], $query['wholeCongregation'] );
		self::assertSame( $older['bundleHolds']['arrangementIds'], array_column( $bundle['arrangements'], 'id' ) );
		self::assertSame( array( 'midweek', 'cart_witnessing' ), array_column( $bundle['arrangements'], 'type' ), 'Types are never hidden.' );
		foreach ( $older['bundleHolds']['noMeetingOf'] as $hidden ) {
			self::assertNotContains( $hidden, array_column( $bundle['meetings'], 'arrangementId' ) );
			self::assertArrayHasKey( $hidden, $this->db->tables['field_service_meeting_arrangements'] );
		}
		self::assertSame( array( 'weekly' ), array_values( array_unique( array_column( $bundle['meetings'], 'repeat' ) ) ) );
		self::assertSame( array(), array_filter( $bundle['meetings'], static fn( array $meeting ): bool => 0 === $meeting['groupId'] ), 'The monthly meeting was the only whole-congregation one.' );
		// The app that asks sees it, with its stored cancelled date.
		$asked   = $this->fixture['monthly']['bundleQuery'];
		$full    = Field_Service_Meetings::bundle( $asked['from'], $asked['to'], $asked['wholeCongregation'], $asked['monthly'] );
		$monthly = array_values( array_filter( $full['meetings'], static fn( array $meeting ): bool => 'fsm-arr-month-1' === $meeting['arrangementId'] ) );
		self::assertContains( 'fsm-arr-month-1', array_column( $full['arrangements'], 'id' ) );
		self::assertSame( array( array( '2027-02-06', 'cancelled', 'monthly', 'afternoon_witnessing' ) ), array_map( static fn( array $meeting ): array => array( $meeting['date'], $meeting['status'], $meeting['repeat'], $meeting['type'] ), $monthly ) );

		// Adding a meeting sends no type and no repeat.
		$created = Field_Service_Meetings::save_arrangement( $older['create']['request'] );
		self::assertSame( array( $older['create']['responseType'], $older['create']['responseRepeat'], $older['create']['responseMonthWeek'] ), array( $created['type'], $created['repeat'], $created['monthWeek'] ) );

		// Every refused case leaves the cart meeting exactly as it was.
		foreach ( array( 'cartSetConductor', 'cartSetRotation', 'cartWholeCongregation' ) as $name ) {
			$reset();
			$case = $older[ $name ];
			self::assertSame( array( 'id', 'rowVersion' ), array_slice( array_keys( $case['request'] ), 0, 2 ), $name );
			foreach ( array( 'type', 'repeat', 'monthWeek' ) as $key ) {
				self::assertArrayNotHasKey( $key, $case['request'], $name );
			}
			$this->assertDomainError( $case['code'], static fn() => Field_Service_Meetings::save_arrangement( $case['request'] ) );
			self::assertSame( $this->fixture['errors'][ $case['code'] ], $case['status'], $name );
			self::assertSame( $state, $this->db->tables, $name . ' saved nothing' );
		}
		// What an older app shows for these two codes is fitting wording it already has.
		$this->assertDomainMessage( 'conductor_not_eligible', 'Cart Witnessing has no conductor. Only the group is chosen.', static fn() => Field_Service_Meetings::save_arrangement( $older['cartSetConductor']['request'] ) );
		$this->assertDomainMessage( 'group_forbidden', 'Cart Witnessing is for one group. Choose a group, not the whole congregation.', static fn() => Field_Service_Meetings::save_arrangement( $older['cartWholeCongregation']['request'] ) );

		// Every accepted case keeps the stored type and repeat.
		foreach ( array( 'cartNoConductor', 'cartEmptyRotation', 'cartTime', 'cartWeekday' ) as $name ) {
			$reset();
			$case  = $older[ $name ];
			$saved = Field_Service_Meetings::save_arrangement( $case['request'] );
			self::assertSame( array( $case['responseType'], $case['responseRepeat'], null, array(), 2 ), array( $saved['type'], $saved['repeat'], $saved['conductorParticipantId'], $saved['conductorRotation'], $saved['rowVersion'] ), $name );
			$stored = $this->db->tables['field_service_meeting_arrangements']['fsm-arr-cart-1'];
			self::assertSame( array( 'cart_witnessing', 'weekly', 0 ), array( $stored['meeting_type'], $stored['repeat_kind'], $stored['month_week'] ), $name );
		}
		self::assertSame( '09:30', Field_Service_Meetings::save_arrangement( array( 'rowVersion' => 2 ) + $older['cartTime']['request'] )['startTime'] );
		$reset();
		self::assertSame( 5, Field_Service_Meetings::save_arrangement( $older['cartWeekday']['request'] )['weekday'] );

		// One date of the cart meeting: cancelling keeps the type, a conductor is refused.
		$reset();
		$cancelled = Field_Service_Meetings::save_date( $older['cartCancelDate']['request'] );
		self::assertSame( array( 'cancelled', $older['cartCancelDate']['responseType'], $older['cartCancelDate']['responseRepeat'] ), array( $cancelled['status'], $cancelled['type'], $cancelled['repeat'] ) );
		self::assertSame( 'cart_witnessing', $this->db->tables['field_service_meeting_occurrences'][ (string) $cancelled['overrideId'] ]['meeting_type'] );
		$reset();
		$this->assertDomainError( $older['cartDateConductor']['code'], static fn() => Field_Service_Meetings::save_date( $older['cartDateConductor']['request'] ) );
		self::assertSame( $state, $this->db->tables );
	}

	public function test_a_list_from_before_a_meeting_became_monthly_cannot_change_the_wrong_thing(): void {
		$case = $this->fixture['olderApps']['becameMonthly'];
		$this->storeOlderAppsState();
		$became = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		self::assertSame( array( 'monthly', 1, 2 ), array( $became['repeat'], $became['monthWeek'], $became['rowVersion'] ) );
		$state = $this->db->tables;

		// Edit and Retire carry the version the stale list read.
		$this->assertDomainError( $case['edit']['code'], static fn() => Field_Service_Meetings::save_arrangement( $case['edit']['request'] ) );
		$this->assertDomainError( $case['retire']['code'], static fn() => Field_Service_Meetings::retire_arrangement( 'fsm-arr-sat-1', $case['retire']['request'] ) );
		self::assertSame( array( 409, 'stale_row' ), array( $case['edit']['status'], $case['retire']['code'] ) );
		// Cancel and Change carry no version: a date that is no longer one of the meeting's is refused...
		$this->assertDomainMessage( $case['cancelOtherSaturday']['code'], 'That date is not a day this meeting is held. Add a one-off meeting instead.', static fn() => Field_Service_Meetings::save_date( $case['cancelOtherSaturday']['request'] ) );
		self::assertSame( 400, $case['cancelOtherSaturday']['status'] );
		self::assertSame( $state, $this->db->tables );
		// ...and one that still is, is changed, which is what was asked.
		$cancelled = Field_Service_Meetings::save_date( $case['cancelFirstSaturday']['request'] );
		self::assertSame( array( 'cancelled', $case['cancelFirstSaturday']['responseRepeat'], '2027-02-06' ), array( $cancelled['status'], $cancelled['repeat'], $cancelled['date'] ) );
		self::assertSame( array_keys( self::ofOneGroup( $this->fixture['bundle']['meetings'][0] ) ), array_keys( $cancelled ), 'The save-date response of a monthly date has the meeting shape.' );
	}

	public function test_every_save_of_a_meeting_raises_its_row_version_also_for_type_repeat_or_week_alone(): void {
		$saved = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		self::assertSame( 1, $saved['rowVersion'] );
		$week = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 1, 'monthWeek' => 2 ) );
		self::assertSame( array( 2, 'monthly', 2 ), array( $week['rowVersion'], $week['repeat'], $week['monthWeek'] ) );
		$repeat = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 2, 'repeat' => 'weekly' ) );
		self::assertSame( array( 3, 'weekly', null ), array( $repeat['rowVersion'], $repeat['repeat'], $repeat['monthWeek'] ) );
		self::assertSame( 0, $this->db->tables['field_service_meeting_arrangements'][ $saved['id'] ]['month_week'] );
		$type = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 3, 'type' => 'afternoon_witnessing' ) );
		self::assertSame( array( 4, 'afternoon_witnessing' ), array( $type['rowVersion'], $type['type'] ) );
		// Monthly to weekly as the new clients send it, and back.
		$monthly = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 4, 'repeat' => 'monthly', 'monthWeek' => '5' ) );
		self::assertSame( array( 5, 'monthly', 5 ), array( $monthly['rowVersion'], $monthly['repeat'], $monthly['monthWeek'] ) );
		$weekly = Field_Service_Meetings::save_arrangement( array( 'id' => $saved['id'], 'rowVersion' => 5, 'repeat' => 'weekly', 'monthWeek' => null ) );
		self::assertSame( array( 6, 'weekly', null ), array( $weekly['rowVersion'], $weekly['repeat'], $weekly['monthWeek'] ) );
		// The audit trail says which repeat was saved, and names no one.
		$audit = (string) wp_json_encode( $this->db->audit );
		self::assertStringContainsString( 'monthly', $audit );
		self::assertStringNotContainsString( 'participant-', $audit );
	}

	public function test_the_repeat_and_week_of_the_month_are_validated_together(): void {
		$base = array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' );
		$this->assertDomainMessage( 'invalid_request', 'Choose weekly or monthly.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'yearly' ) ) );
		$this->assertDomainMessage( 'invalid_request', 'Choose weekly or monthly.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => null ) ) );
		$this->assertDomainMessage( 'invalid_request', 'Choose the first, second, third, fourth or last week of the month.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'monthly' ) ) );
		foreach ( array( 0, 6, '6', 'last', 1.5, null, true ) as $week ) {
			$this->assertDomainMessage( 'invalid_request', 'Choose the first, second, third, fourth or last week of the month.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'monthly', 'monthWeek' => $week ) ) );
		}
		$this->assertDomainMessage( 'invalid_request', 'Only a monthly meeting has a week of the month.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'monthWeek' => 2 ) ) );
		$this->assertDomainMessage( 'invalid_request', 'Only a monthly meeting has a week of the month.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'weekly', 'monthWeek' => 1 ) ) );
		$this->assertDomainMessage( 'invalid_request', 'Choose Midweek, Cart Witnessing or Afternoon Witnessing.', static fn() => Field_Service_Meetings::save_arrangement( $base + array( 'type' => 'Midweek' ) ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'weekday' => null, 'repeat' => 'monthly', 'monthWeek' => 1 ) + $base ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_arrangements'] );

		// Weekly with no week said out loud is fine; a stored weekly meeting needs the week to become monthly.
		$weekly = Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'weekly', 'monthWeek' => null ) );
		self::assertSame( array( 'weekly', null ), array( $weekly['repeat'], $weekly['monthWeek'] ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'repeat' => 'monthly' ) ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'monthWeek' => 3 ) ) );
		// A stored monthly meeting keeps its week when only something else changes.
		$monthly = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 3 ) );
		$timed   = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'startTime' => '09:00', 'repeat' => 'monthly' ) );
		self::assertSame( array( 'monthly', 3, 'monthly', 3 ), array( $monthly['repeat'], $monthly['monthWeek'], $timed['repeat'], $timed['monthWeek'] ) );
		$this->assertDomainError( 'invalid_request', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'repeat' => 'weekly', 'monthWeek' => 3 ) ) );
	}

	public function test_a_monthly_meeting_is_held_once_a_month_and_its_brothers_take_turns_month_by_month(): void {
		$monthly = $this->fixture['monthly'];
		$case    = $monthly['saveArrangementCreate'];
		$created = Field_Service_Meetings::save_arrangement( $case['request'] );
		$expect  = self::ofOneGroup( $case['response'] );
		self::assertSame( array_keys( $expect ), array_keys( $created ) );
		$expect['id'] = $created['id'];
		self::assertSame( $expect, $created );
		self::assertSame( $monthly['firstTurnDefault']['rotationStartDate'], $created['rotationStartDate'], 'Absent, the first turn is the next date the meeting is held.' );
		$stored = $this->db->tables['field_service_meeting_arrangements'][ $created['id'] ];
		self::assertSame( array( 'afternoon_witnessing', 'monthly', 1, 6 ), array( $stored['meeting_type'], $stored['repeat_kind'], $stored['month_week'], $stored['weekday'] ) );
		$this->rename( $created['id'], 'fsm-arr-month-1' );

		// The six weeks a managing screen asks for hold one date, the fixture's meeting.
		$query  = $monthly['bundleQuery'];
		$bundle = Field_Service_Meetings::bundle( $query['from'], $query['to'], $query['wholeCongregation'], $query['monthly'] );
		self::assertSame( array( self::ofOneGroup( $monthly['meeting'] ) ), $bundle['meetings'] );
		self::assertSame( array( 'monthly', 1 ), array( $bundle['arrangements'][0]['repeat'], $bundle['arrangements'][0]['monthWeek'] ) );
		// Four months: one meeting each, one brother each, across the year end.
		$meetings = Field_Service_Meetings::bundle( '2027-01-01', '2027-04-30', '1', '1' )['meetings'];
		self::assertSame( array( '2027-01-02', '2027-02-06', '2027-03-06', '2027-04-03' ), array_column( $meetings, 'date' ) );
		self::assertSame( array( null, 'Alan Elder', 'Ben Servant', 'Carl Elder' ), array_column( $meetings, 'conductorName' ), 'No brother before the first turn.' );
		self::assertSame( array( true, true, true, true ), array_column( $meetings, 'conductorFromRotation' ) );

		// A first turn must be a date the meeting is held, under the monthly rule too.
		$this->assertDomainMessage( 'invalid_weekday', 'The first turn must be on a day the meeting is held.', static fn() => Field_Service_Meetings::save_arrangement( array( 'rotationStartDate' => '2027-02-13' ) + $case['request'] ) );
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-month-1', 'rowVersion' => 1, 'conductorRotation' => $case['request']['conductorRotation'], 'rotationStartDate' => '2027-02-07' ) ) );
		// A date that is not an occurrence cannot be changed or cancelled.
		$refused = $monthly['notAnOccurrence'];
		$this->assertDomainMessage( $refused['code'], 'That date is not a day this meeting is held. Add a one-off meeting instead.', static fn() => Field_Service_Meetings::save_date( $refused['request'] ) );
		self::assertSame( 400, $refused['status'] );

		// A cancelled month still uses up its brother's turn, and an away brother is flagged, not replaced.
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-month-1', 'date' => '2027-02-06', 'status' => 'cancelled' ) );
		self::assertSame( array( 'cancelled', 'monthly', 'afternoon_witnessing', 'participant-elder-1', true ), array( $cancel['status'], $cancel['repeat'], $cancel['type'], $cancel['conductorParticipantId'], $cancel['conductorFromRotation'] ) );
		$this->db->participants['participant-servant-2']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-03-05', 'end' => '2027-03-07', 'days' => 'both', 'note' => '' ) ) );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-02-01', '2027-04-30', '1', '1' )['meetings'], null, 'date' );
		self::assertSame( array( 'participant-servant-2', true ), array( $listed['2027-03-06']['conductorParticipantId'], $listed['2027-03-06']['conductorAway'] ) );
		self::assertSame( array( 'participant-elder-3', false ), array( $listed['2027-04-03']['conductorParticipantId'], $listed['2027-04-03']['conductorAway'] ) );

		// Every publisher's Overview lists the monthly date like any other, on any app version.
		$items = Field_Service_Meetings::overview_for_group( 1, '2027-03-01', 'participant-1' );
		self::assertSame( array( '2027-03-06' ), array_column( $items, 'date' ) );
		self::assertSame( array_keys( $this->fixture['types']['assignmentsCart'] ), array_keys( $items[0] ) );
		self::assertSame( array( 'afternoon_witnessing', null, 'Whole congregation' ), array( $items[0]['type'], $items[0]['conductorName'], $items[0]['groupName'] ), 'The away brother is not named.' );
		self::assertSame( array(), Field_Service_Meetings::overview_for_group( 1, '2027-02-07', 'participant-1' ), 'Nothing in the two weeks after the first Saturday.' );
	}

	public function test_the_fixtures_turns_are_the_bundles_conductors(): void {
		$brothers = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		$checked  = 0;
		foreach ( $this->fixture['monthly']['turns'] as $index => $turn ) {
			$this->db->tables['field_service_meeting_arrangements'] = array(
				'fsm-turn' => array(
					'id'                       => 'fsm-turn',
					'group_id'                 => 1,
					'weekday'                  => $turn['weekday'],
					'meeting_type'             => 'midweek',
					'repeat_kind'              => $turn['repeat'],
					'month_week'               => $turn['monthWeek'] ?? 0,
					'start_time'               => '08:30',
					'location_label'           => 'Kingdom Hall',
					'details_encrypted'        => null,
					'conductor_participant_id' => null,
					'rotation_start_date'      => $turn['rotationStartDate'],
					'row_version'              => 1,
				),
			);
			$this->db->tables['field_service_meeting_rotations']    = array();
			foreach ( array_slice( $brothers, 0, $turn['brothers'] ) as $position => $participant_id ) {
				$this->db->tables['field_service_meeting_rotations'][ 'fsm-turn|' . $position ] = array(
					'arrangement_id' => 'fsm-turn',
					'position'       => $position,
					'participant_id' => $participant_id,
				);
			}
			$meetings = Field_Service_Meetings::bundle( $turn['date'], $turn['date'], '1', '1' )['meetings'];
			self::assertCount( 1, $meetings, "turns[{$index}] is a date of the meeting" );
			self::assertSame( null === $turn['index'] ? null : $brothers[ $turn['index'] ], $meetings[0]['conductorParticipantId'], "turns[{$index}]" );
			self::assertTrue( $meetings[0]['conductorFromRotation'] );
			// A dated change starts from the same brother.
			$change = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-turn', 'date' => $turn['date'], 'status' => 'cancelled' ) );
			self::assertSame( $meetings[0]['conductorParticipantId'], $change['conductorParticipantId'], "turns[{$index}] cancelled" );
			$this->db->tables['field_service_meeting_occurrences'] = array();
			++$checked;
		}
		self::assertGreaterThanOrEqual( 9, $checked );
	}

	public function test_a_change_of_repeat_or_week_keeps_the_stored_dates_that_still_fit(): void {
		$case = $this->fixture['monthly']['patternChangeKeepsFittingDates'];
		$this->stored( 'fsm-arr-sat-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-16', 'status' => 'cancelled' ) );
		$first = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-02-06', 'status' => 'cancelled' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-02-13', 'locationLabel' => 'Another place' ) );
		// A date before today is history and stays whatever the pattern becomes.
		$this->db->tables['field_service_meeting_occurrences']['past'] = array( 'id' => 'past', 'occurrence_date' => '2027-01-09' ) + $this->db->tables['field_service_meeting_occurrences'][ (string) $first['overrideId'] ];

		$saved = Field_Service_Meetings::save_arrangement( $case['request'] );
		self::assertSame( array( 'monthly', 1, 2 ), array( $saved['repeat'], $saved['monthWeek'], $saved['rowVersion'] ) );
		$coming = array_filter( $this->db->tables['field_service_meeting_occurrences'], static fn( array $row ): bool => $row['occurrence_date'] >= '2027-01-11' );
		self::assertSame( $case['storedDatesAfter'], array_values( array_column( $coming, 'occurrence_date' ) ) );
		foreach ( $case['statusAfter'] as $date => $status ) {
			self::assertSame( $status, array_column( $coming, 'status', 'occurrence_date' )[ $date ] );
		}
		self::assertArrayHasKey( 'past', $this->db->tables['field_service_meeting_occurrences'] );
		$meetings = Field_Service_Meetings::bundle( '2027-01-11', '2027-03-31', '1', '1' )['meetings'];
		self::assertSame( array( array( '2027-02-06', 'cancelled' ), array( '2027-03-06', 'scheduled' ) ), array_map( static fn( array $meeting ): array => array( $meeting['date'], $meeting['status'] ), $meetings ), 'The cancellation was not undone by the change.' );

		// First Saturday back to every Saturday: the cancelled first Saturday is still a date of the meeting.
		$weekly = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 2, 'repeat' => 'weekly', 'monthWeek' => null ) );
		self::assertSame( 'weekly', $weekly['repeat'] );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-02-14' )['meetings'], 'status', 'date' );
		self::assertSame( array( '2027-01-16' => 'scheduled', '2027-01-23' => 'scheduled', '2027-01-30' => 'scheduled', '2027-02-06' => 'cancelled', '2027-02-13' => 'scheduled' ), $listed );

		// Fourth to last: January has five Saturdays (the fourth is not the last), February four (it is).
		$fourth = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 3, 'repeat' => 'monthly', 'monthWeek' => 4 ) );
		self::assertSame( array( 'monthly', 4 ), array( $fourth['repeat'], $fourth['monthWeek'] ) );
		self::assertSame( array(), array_filter( $this->db->tables['field_service_meeting_occurrences'], static fn( array $row ): bool => $row['occurrence_date'] >= '2027-01-11' ), 'The first Saturday is not the fourth.' );
		$january  = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-23', 'status' => 'cancelled' ) );
		$february = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-02-27', 'locationLabel' => 'Another place' ) );
		$last     = Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 4, 'monthWeek' => 5 ) );
		self::assertSame( array( 'monthly', 5 ), array( $last['repeat'], $last['monthWeek'] ) );
		self::assertArrayNotHasKey( (string) $january['overrideId'], $this->db->tables['field_service_meeting_occurrences'] );
		self::assertSame( 'Another place', $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ]['location_label'] );
		$listed = array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-02-28', '1', '1' )['meetings'], 'locationLabel', 'date' );
		self::assertSame( array( '2027-01-30' => 'Kingdom Hall', '2027-02-27' => 'Another place' ), $listed );

		// A change to the meeting is still copied into a kept date that only cancels.
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-sat-1', 'date' => '2027-01-30', 'status' => 'cancelled' ) );
		Field_Service_Meetings::save_arrangement( array( 'id' => 'fsm-arr-sat-1', 'rowVersion' => 5, 'repeat' => 'weekly', 'monthWeek' => null, 'startTime' => '09:15' ) );
		self::assertSame( array( '09:15', 'cancelled' ), array( $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ]['start_time'], $this->db->tables['field_service_meeting_occurrences'][ (string) $cancel['overrideId'] ]['status'] ) );
		self::assertSame( array( '09:15', 'Another place' ), array( $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ]['start_time'], $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ]['location_label'] ), 'Only its place is its own.' );
	}

	public function test_a_kept_date_moves_with_its_meeting_when_the_week_and_the_group_change_together(): void {
		// Fourth Saturday, Group 1. February 2027 has four Saturdays, so the
		// 27th is the fourth and the last; January has five, so the 23rd is not.
		$monthly  = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 4 ) );
		$january  = Field_Service_Meetings::save_date( array( 'arrangementId' => $monthly['id'], 'date' => '2027-01-23', 'status' => 'cancelled' ) );
		$february = Field_Service_Meetings::save_date( array( 'arrangementId' => $monthly['id'], 'date' => '2027-02-27', 'status' => 'cancelled' ) );
		self::assertSame( 1, $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ]['group_id'] );

		// The last Saturday, and Group 2, in one save.
		$saved = Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 1, 'monthWeek' => 5, 'groupId' => 2 ) );
		self::assertSame( array( 'monthly', 5, 2 ), array( $saved['repeat'], $saved['monthWeek'], $saved['groupId'] ) );
		self::assertArrayNotHasKey( (string) $january['overrideId'], $this->db->tables['field_service_meeting_occurrences'], 'The fourth Saturday of January is not the last.' );
		$kept = $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ];
		self::assertSame( array( 2, 'cancelled', '2027-02-27' ), array( $kept['group_id'], $kept['status'], $kept['occurrence_date'] ), 'The cancelled date that still fits went to Group 2 with its meeting.' );
		$listed = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-28', '1', '1' )['meetings'];
		self::assertSame(
			array( array( '2027-01-30', 'scheduled', 2 ), array( '2027-02-27', 'cancelled', 2 ) ),
			array_map( static fn( array $meeting ): array => array( $meeting['date'], $meeting['status'], $meeting['groupId'] ), $listed )
		);

		// Monthly back to weekly with the group: the same for a change of repeat.
		$weekly = Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 2, 'repeat' => 'weekly', 'monthWeek' => null, 'groupId' => 1 ) );
		self::assertSame( array( 'weekly', 1 ), array( $weekly['repeat'], $weekly['groupId'] ) );
		$kept = $this->db->tables['field_service_meeting_occurrences'][ (string) $february['overrideId'] ];
		self::assertSame( array( 1, 'cancelled' ), array( $kept['group_id'], $kept['status'] ) );
	}

	public function test_a_new_weekday_removes_a_monthly_meetings_coming_dates_and_another_groups_date_needs_that_group(): void {
		$GLOBALS['clm_test_users'][ self::GROUP_TWO_OVERSEER ] = $this->account( self::GROUP_TWO_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->db->userGroups[ self::GROUP_TWO_OVERSEER ]      = array( 2 );
		$monthly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		// The Secretary gives the first Saturday of February to Group 2.
		$moved = Field_Service_Meetings::save_date( array( 'arrangementId' => $monthly['id'], 'date' => '2027-02-06', 'groupId' => 2 ) );

		// Group 1's overseer may not remove Group 2's date by changing when his meeting is held.
		$this->signIn( self::GROUP_OVERSEER );
		foreach ( array( array( 'weekday' => 3 ), array( 'monthWeek' => 2 ), array( 'repeat' => 'weekly', 'monthWeek' => null ) ) as $change ) {
			$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 1 ) + $change ) );
		}
		$stored = $this->db->tables['field_service_meeting_arrangements'][ $monthly['id'] ];
		self::assertSame( array( 6, 'monthly', 1, 1 ), array( $stored['weekday'], $stored['repeat_kind'], $stored['month_week'], $stored['row_version'] ) );
		self::assertCount( 1, $this->db->tables['field_service_meeting_occurrences'] );
		// Nor change its type, which would rewrite that date.
		$this->assertDomainError( 'group_forbidden', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 1, 'type' => 'afternoon_witnessing' ) ) );

		// Group 2's overseer lists that date only when his app knows monthly meetings.
		$this->signIn( self::GROUP_TWO_OVERSEER );
		$old = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1' );
		self::assertSame( array(), $old['arrangements'] );
		self::assertSame( array(), $old['meetings'], 'A stored date of another group\'s monthly meeting is hidden with it.' );
		$new = Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1', '1' );
		self::assertSame( array(), $new['arrangements'], 'The meeting itself is Group 1\'s.' );
		self::assertSame( array( array( $monthly['id'], '2027-02-06', 2, 'monthly', 'midweek' ) ), array_map( static fn( array $meeting ): array => array( $meeting['arrangementId'], $meeting['date'], $meeting['groupId'], $meeting['repeat'], $meeting['type'] ), $new['meetings'] ) );
		self::assertSame( $moved['overrideId'], $new['meetings'][0]['overrideId'] );

		// The Secretary moves the day: every coming stored date goes, as for a weekly meeting.
		$this->signIn( self::SECRETARY );
		$day = Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 1, 'weekday' => 7 ) );
		self::assertSame( array( 7, 'monthly', 1 ), array( $day['weekday'], $day['repeat'], $day['monthWeek'] ) );
		self::assertSame( array(), $this->db->tables['field_service_meeting_occurrences'] );
		self::assertSame( array( '2027-02-07' ), array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-02-21', '1', '1' )['meetings'], 'date' ) );
	}

	public function test_a_kept_rotation_is_turned_when_the_repeat_changes_and_one_sent_is_taken_as_sent(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		// Saturdays from 9 January: on 16 January (the next date) it is Ben's turn.
		$weekly  = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-09' ) );
		$monthly = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		self::assertSame( '2027-02-06', $monthly['rotationStartDate'], 'The first turn moves to the next meeting.' );
		self::assertSame( array( 'participant-servant-2', 'participant-elder-3', 'participant-elder-1' ), array_column( $monthly['conductorRotation'], 'participantId' ), 'The brother due next stays next.' );
		self::assertSame( array( 'Ben Servant', 'Carl Elder' ), array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-03-31', '1', '1' )['meetings'], 'conductorName' ) );

		// Another week of the month: still Ben first, on the new next date.
		$third = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 2, 'monthWeek' => 3 ) );
		self::assertSame( array( '2027-01-16', 'participant-servant-2' ), array( $third['rotationStartDate'], $third['conductorRotation'][0]['participantId'] ) );
		// Back to weekly with the rotation sent: taken as sent, checked against the new pattern.
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'repeat' => 'weekly', 'monthWeek' => null, 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-17' ) ) );
		$sent = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 3, 'repeat' => 'weekly', 'monthWeek' => null, 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-23' ) );
		self::assertSame( array( '2027-01-23', $rotation ), array( $sent['rotationStartDate'], array_column( $sent['conductorRotation'], 'participantId' ) ) );
		// A first turn valid for the old pattern but not the new one is refused when both are sent.
		$this->assertDomainError( 'invalid_weekday', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 4, 'repeat' => 'monthly', 'monthWeek' => 1, 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-01-23' ) ) );

		// One conductor is checked again on the new pattern's next date.
		$single = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Hall', 'conductorParticipantId' => 'participant-elder-3' ) );
		$this->db->participants['participant-elder-3']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-02-05', 'end' => '2027-02-07', 'days' => 'both', 'note' => '' ) ) );
		$this->assertDomainError( 'conductor_away', static fn() => Field_Service_Meetings::save_arrangement( array( 'id' => $single['id'], 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 1 ) ) );
		$timed = Field_Service_Meetings::save_arrangement( array( 'id' => $single['id'], 'rowVersion' => 1, 'startTime' => '09:00' ) );
		self::assertSame( 'participant-elder-3', $timed['conductorParticipantId'], 'A save that keeps the pattern does not recheck him.' );
	}

	public function test_changing_the_repeat_or_week_after_todays_meeting_counts_it_as_held(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		$turned   = array( 'participant-servant-2', 'participant-elder-3', 'participant-elder-1' );
		$base     = array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-02-06' );
		// Saturday 6 February at noon, the first Saturday of the month: Alan
		// held the 08:30 meeting this morning, so Ben is due next.
		$GLOBALS['clm_test_now'] = '2027-02-06 12:00:00';

		// Every Saturday becomes the first Saturday of the month: today's
		// meeting is over, so the next one is in March, not a week from today.
		$weekly  = Field_Service_Meetings::save_arrangement( $base );
		$monthly = Field_Service_Meetings::save_arrangement( array( 'id' => $weekly['id'], 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		self::assertSame( '2027-03-06', $monthly['rotationStartDate'], 'The first turn is a date of the monthly meeting.' );
		self::assertSame( $turned, array_column( $monthly['conductorRotation'], 'participantId' ) );
		self::assertSame( array( 'Ben Servant', 'Carl Elder' ), array_column( Field_Service_Meetings::bundle( '2027-02-07', '2027-04-30', '1', '1' )['meetings'], 'conductorName' ) );

		// The first Saturday becomes the last: the old pattern's next meeting
		// is 6 March (Ben's), and the new one is still to come this month.
		$first = Field_Service_Meetings::save_arrangement( $base + array( 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		$last  = Field_Service_Meetings::save_arrangement( array( 'id' => $first['id'], 'rowVersion' => 1, 'monthWeek' => 5 ) );
		self::assertSame( '2027-02-27', $last['rotationStartDate'] );
		self::assertSame( $turned, array_column( $last['conductorRotation'], 'participantId' ) );

		// Before the start time, today's meeting is still the next one.
		$GLOBALS['clm_test_now'] = '2027-02-06 08:00:00';
		$early = Field_Service_Meetings::save_arrangement( $base );
		$same  = Field_Service_Meetings::save_arrangement( array( 'id' => $early['id'], 'rowVersion' => 1, 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		self::assertSame( array( '2027-02-06', $rotation ), array( $same['rotationStartDate'], array_column( $same['conductorRotation'], 'participantId' ) ) );
	}

	public function test_changing_the_brothers_of_an_older_monthly_rotation_keeps_the_brother_due_next(): void {
		$rotation = array( 'participant-elder-1', 'participant-servant-2', 'participant-elder-3' );
		// First Saturdays from 5 December: 2 January was Ben's, 6 February (the next date) is Carl's.
		$monthly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 1, 'conductorRotation' => $rotation, 'rotationStartDate' => '2026-12-05' ) );
		self::assertSame( '2026-12-05', $monthly['rotationStartDate'] );
		$reordered = Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 1, 'conductorRotation' => array( 'participant-servant-2', 'participant-elder-1', 'participant-elder-3' ), 'rotationStartDate' => '2026-12-05' ) );
		self::assertSame( '2027-02-06', $reordered['rotationStartDate'], 'The first turn moves to the next meeting.' );
		// Counted month by month Carl is due; counted in weeks from 5 December it would be Alan.
		self::assertSame( array( 'participant-elder-3', 'participant-servant-2', 'participant-elder-1' ), array_column( $reordered['conductorRotation'], 'participantId' ) );
		self::assertSame( array( 'Carl Elder', 'Ben Servant', 'Alan Elder' ), array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-04-30', '1', '1' )['meetings'], 'conductorName' ) );
		// A first turn chosen afresh is kept as sent.
		$chosen = Field_Service_Meetings::save_arrangement( array( 'id' => $monthly['id'], 'rowVersion' => 2, 'conductorRotation' => $rotation, 'rotationStartDate' => '2027-03-06' ) );
		self::assertSame( array( '2027-03-06', $rotation ), array( $chosen['rotationStartDate'], array_column( $chosen['conductorRotation'], 'participantId' ) ) );
	}

	public function test_a_monthly_row_with_a_bad_week_is_weekly_everywhere_with_and_without_the_flag(): void {
		$this->db->tables['field_service_meeting_arrangements']['fsm-bad'] = array(
			'id'                       => 'fsm-bad',
			'group_id'                 => 1,
			'weekday'                  => 6,
			'meeting_type'             => 'midweek',
			'repeat_kind'              => 'monthly',
			'month_week'               => 9,
			'start_time'               => '08:30',
			'location_label'           => 'Kingdom Hall',
			'details_encrypted'        => null,
			'conductor_participant_id' => null,
			'rotation_start_date'      => null,
			'row_version'              => 1,
		);
		Field_Service_Meetings::save_arrangement( $this->fixture['types']['saveCartCreate']['request'] );
		foreach ( array( null, '1', 1, true, 'true' ) as $flag ) {
			$bundle = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31', '1', $flag );
			self::assertSame( array( array( 'fsm-bad', 'weekly', null ) ), array_map( static fn( array $row ): array => array( $row['id'], $row['repeat'], $row['monthWeek'] ), array_slice( $bundle['arrangements'], 0, 1 ) ) );
			self::assertSame( array( 'midweek', 'cart_witnessing' ), array_column( $bundle['arrangements'], 'type' ), 'A weekly cart meeting is listed both ways.' );
			self::assertCount( 6, $bundle['meetings'], 'Three Saturdays of each.' );
			self::assertSame( array( 'weekly' ), array_values( array_unique( array_column( $bundle['meetings'], 'repeat' ) ) ) );
		}
		// It is saved to as a weekly meeting too: any Saturday is a date of it.
		$cancel = Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-bad', 'date' => '2027-01-23', 'status' => 'cancelled' ) );
		self::assertSame( 'weekly', $cancel['repeat'] );
		// Anything but the opt-in values leaves monthly meetings out.
		$this->stored( 'fsm-arr-month-1', array( 'groupId' => 1, 'weekday' => 7, 'startTime' => '14:00', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 5 ) );
		foreach ( array( null, '', '0', 0, false, 'yes', 'monthly' ) as $flag ) {
			self::assertNotContains( 'fsm-arr-month-1', array_column( Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31', '1', $flag )['arrangements'], 'id' ) );
		}
		$with = Field_Service_Meetings::bundle( '2027-01-11', '2027-01-31', '1', '1' );
		self::assertContains( 'fsm-arr-month-1', array_column( $with['arrangements'], 'id' ) );
		self::assertContains( 'fsm-arr-month-1|2027-01-31', array_column( $with['meetings'], 'key' ) );
	}

	public function test_the_phone_passes_the_monthly_flag_and_an_older_phone_gets_no_monthly_meeting(): void {
		$this->stored( 'fsm-arr-month-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '14:00', 'locationLabel' => 'Kingdom Hall', 'repeat' => 'monthly', 'monthWeek' => 1 ) );
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$property->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'admin',
				'scopes' => 'schedule:read field-service:read field-service:write',
			)
		);
		try {
			self::assertSame( array(), Mobile::field_service_meetings( '2027-01-11', '2027-02-21', '1' )['arrangements'] );
			self::assertSame( array(), Mobile::field_service_meetings( '2027-01-11', '2027-02-21', '1' )['meetings'] );
			$new = Mobile::field_service_meetings( '2027-01-11', '2027-02-21', '1', '1' );
			self::assertSame( array( 'fsm-arr-month-1' ), array_column( $new['arrangements'], 'id' ) );
			self::assertSame( array( '2027-02-06' ), array_column( $new['meetings'], 'date' ) );
		} finally {
			$property->setValue( null, null );
		}
	}

	/**
	 * The state the fixture's olderApps section describes: a weekly Midweek
	 * meeting, a weekly Cart Witnessing meeting and a monthly meeting with one
	 * stored cancelled date, each under the id the fixture calls it by.
	 */
	private function storeOlderAppsState(): void {
		$this->stored( 'fsm-arr-sat-1', array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall' ) );
		$this->stored( 'fsm-arr-cart-1', $this->fixture['types']['saveCartCreate']['request'] );
		$this->stored( 'fsm-arr-month-1', $this->fixture['monthly']['saveArrangementCreate']['request'] );
		Field_Service_Meetings::save_date( array( 'arrangementId' => 'fsm-arr-month-1', 'date' => '2027-02-06', 'status' => 'cancelled' ) );
		foreach ( array( 'fsm-arr-sat-1', 'fsm-arr-cart-1' ) as $id ) {
			self::assertSame( 1, $this->db->tables['field_service_meeting_arrangements'][ $id ]['row_version'] );
		}
	}

	/**
	 * A meeting or a date of the fixture's older examples, as it is sent since
	 * groups can take turns: with a last key that says it has no such turns.
	 *
	 * @param array<string,mixed> $example
	 * @return array<string,mixed>
	 */
	private static function ofOneGroup( array $example ): array {
		return $example + array( array_key_exists( 'key', $example ) ? 'groupTurn' : 'groupTurns' => null );
	}

	/** Add a repeating meeting and give it the id the fixture calls it by. */
	private function stored( string $id, array $request ): void {
		$this->rename( Field_Service_Meetings::save_arrangement( $request )['id'], $id );
	}

	/** Give a stored meeting, its rotation and its dates another id. */
	private function rename( string $from, string $to ): void {
		$row       = $this->db->tables['field_service_meeting_arrangements'][ $from ];
		$row['id'] = $to;
		unset( $this->db->tables['field_service_meeting_arrangements'][ $from ] );
		$this->db->tables['field_service_meeting_arrangements'][ $to ] = $row;
		foreach ( $this->db->tables['field_service_meeting_rotations'] as $key => $entry ) {
			if ( $entry['arrangement_id'] === $from ) {
				unset( $this->db->tables['field_service_meeting_rotations'][ $key ] );
				$entry['arrangement_id'] = $to;
				$this->db->tables['field_service_meeting_rotations'][ $to . '|' . $entry['position'] ] = $entry;
			}
		}
		foreach ( $this->db->tables['field_service_meeting_occurrences'] as $key => $entry ) {
			if ( $entry['arrangement_id'] === $from ) {
				$this->db->tables['field_service_meeting_occurrences'][ $key ]['arrangement_id'] = $to;
			}
		}
	}

	private function assertDomainMessage( string $code, string $message, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			self::assertSame( $message, $error->getMessage() );
			self::assertSame( $this->fixture['errors'][ $code ] ?? $error->status(), $error->status(), $code );
			return;
		}
		self::fail( 'Expected ' . $code . ': ' . $message );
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
		$this->resetGroupCache();
	}

	private function resetGroupCache(): void {
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function assertDomainError( string $code, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			self::assertSame( $this->fixture['errors'][ $code ] ?? $error->status(), $error->status(), $code );
			return;
		}
		self::fail( 'Expected ' . $code );
	}

	private function assertThrows( callable $callback ): void {
		try {
			$callback();
		} catch ( Throwable ) {
			self::assertTrue( true );
			return;
		}
		self::fail( 'Expected the call to be refused.' );
	}
}
