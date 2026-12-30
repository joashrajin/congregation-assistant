<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MeetingsWpdb.php';

/**
 * Shepherding calls: the contract fixture, the visitor rules, optimistic
 * locking, the encrypted notes and what a visiting brother sees.
 */
final class ShepherdingCallsTest extends TestCase {
	private const COORDINATOR = 801;
	private const SECRETARY   = 802;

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
		$GLOBALS['clm_test_now']          = '2027-01-11 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db                         = new MeetingsWpdb();
		$this->db->groups                 = array(
			1 => MeetingsWpdb::group( 1, 'Group 1' ),
			2 => MeetingsWpdb::group( 2, 'Group 2' ),
		);
		$this->db->participants = array(
			'participant-elder-1'     => MeetingsWpdb::person( 'participant-elder-1', 'Alan', 'Elder', 1, array( 'is_elder' => 1 ) ),
			'participant-servant-2'   => MeetingsWpdb::person( 'participant-servant-2', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) ),
			'participant-elder-3'     => MeetingsWpdb::person( 'participant-elder-3', 'Carl', 'Elder', 2, array( 'is_elder' => 1 ) ),
			'participant-household-8' => MeetingsWpdb::person( 'participant-household-8', 'Eve', 'Publisher', 2, array( 'gender' => 'F' ) ),
			'participant-household-9' => MeetingsWpdb::person( 'participant-household-9', 'Dora', 'Publisher', 1, array( 'gender' => 'F', 'active' => 0 ) ),
			'participant-left-10'     => MeetingsWpdb::person( 'participant-left-10', 'Lou', 'Gone', 1, array( 'leave_date' => '2027-01-05' ) ),
			'participant-sister-11'   => MeetingsWpdb::person( 'participant-sister-11', 'Sue', 'Sister', 1, array( 'gender' => 'F' ) ),
		);
		$this->db->userGroups = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SECRETARY   => array( 1, 2 ),
		);
		$GLOBALS['wpdb']                                = $this->db;
		$GLOBALS['clm_test_users'][ self::COORDINATOR ] = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]   = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$this->signIn( self::COORDINATOR );
		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-shepherding-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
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
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	public function test_schema_routes_and_limits_match_the_fixture(): void {
		self::assertSame( 'wp_clm_shepherding_calls', Installer::table( 'shepherding_calls' ) );
		self::assertSame( 'wp_clm_shepherding_call_households', Installer::table( 'shepherding_call_households' ) );
		self::assertSame( 'wp_clm_shepherding_call_visitors', Installer::table( 'shepherding_call_visitors' ) );
		self::assertNotContains( 'shepherding_calls', Installer::group_owned_tables() );
		$mobile_routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$routes        = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path = str_replace( '{id}', '(?P<id>[A-Za-z0-9_-]{1,64})', (string) $route['path'] );
			if ( str_starts_with( $path, '/clm-mobile/v1' ) ) {
				$local      = substr( $path, strlen( '/clm-mobile/v1' ) );
				$scope_code = isset( $route['scopes'] )
					? "array( '" . implode( "', '", $route['scopes'] ) . "' )"
					: "'" . $route['scope'] . "'";
				$head       = "'" . $local . "',\n\t\t\t'" . $route['method'] . "',\n\t\t\t" . $scope_code;
				self::assertStringContainsString( $head, $mobile_routes, $name );
				if ( isset( $route['queryKeys'] ) ) {
					$chunk = substr( $mobile_routes, (int) strpos( $mobile_routes, $head ), 400 );
					foreach ( $route['queryKeys'] as $key ) {
						self::assertStringContainsString( "\$request->get_param( '{$key}' )", $chunk, $name . ' ' . $key );
					}
				}
				if ( isset( $route['bodyKeys'] ) ) {
					$chunk = substr( $mobile_routes, (int) strpos( $mobile_routes, $head ), 900 );
					self::assertSame( 1, preg_match( '/Controller::body\(\s*\$request,\s*array\(([^)]*)\)/', $chunk, $keys ), $name );
					preg_match_all( "/'(\\w+)'/", $keys[1], $names );
					self::assertSame( $route['bodyKeys'], $names[1], $name );
				}
			} else {
				$local = substr( $path, strlen( '/clm/v1' ) );
				$head  = "'" . $local . "',\n\t\t\t'" . $route['method'] . "',\n\t\t\tCapabilities::MANAGE_SHEPHERDING";
				self::assertStringContainsString( $head, $routes, $name );
				$chunk = substr( $routes, (int) strpos( $routes, $head ), 600 );
				foreach ( $route['queryKeys'] ?? array() as $key ) {
					self::assertStringContainsString( "\$r->get_param( '{$key}' )", $chunk, $name . ' ' . $key );
				}
			}
		}
		self::assertSame( $this->fixture['routes']['save']['bodyKeys'], Shepherding_Calls::SAVE_KEYS );
		$limits = $this->fixture['limits'];
		self::assertSame( $limits['maxRangeDays'], Shepherding_Calls::MAX_RANGE_DAYS );
		self::assertSame( $limits['defaultPastDays'], Shepherding_Calls::DEFAULT_PAST_DAYS );
		self::assertSame( $limits['defaultFutureDays'], Shepherding_Calls::DEFAULT_FUTURE_DAYS );
		self::assertSame( $limits['maxCalls'], Shepherding_Calls::MAX_CALLS );
		self::assertSame( $limits['minVisitors'], Shepherding_Calls::MIN_VISITORS );
		self::assertSame( $limits['maxVisitors'], Shepherding_Calls::MAX_VISITORS );
		self::assertSame( $limits['maxStoredVisitors'], Shepherding_Calls::MAX_STORED_VISITORS );
		self::assertSame( $limits['maxHouseholds'], Shepherding_Calls::MAX_HOUSEHOLDS );
		self::assertSame( $limits['notesMaxChars'], Shepherding_Calls::NOTES_MAX );
		self::assertSame( $limits['statuses'], Shepherding_Calls::STATUSES );
		self::assertSame( $limits['overviewStatuses'], Shepherding_Calls::OVERVIEW_STATUSES );
		self::assertSame( $limits['overviewMaxVisits'], Shepherding_Calls::OVERVIEW_MAX_VISITS );
		self::assertSame( $limits['householdNameMaxChars'], Shepherding_Calls::HOUSEHOLD_NAME_MAX );
		self::assertSame( $limits['undatedStatuses'], Shepherding_Calls::UNDATED_STATUSES );
		self::assertSame( array( 'key' => 'undated', 'value' => '1' ), array_intersect_key( $this->fixture['routes']['bundle']['undatedQuery'], array_flip( array( 'key', 'value' ) ) ) );
		self::assertSame( $this->fixture['routes']['browserBundle']['undatedQuery'], array( 'key' => 'undated', 'value' => '1' ) );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Shepherding_Calls.php' ) . (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach ( $this->fixture['errors'] as $code => $status ) {
			if ( 'group_inactive' === $code ) {
				// Listed for clients that share one error map; a shepherding
				// call has no group, so this server never sends it here.
				continue;
			}
			self::assertMatchesRegularExpression( "/{$status}, '{$code}'/", $source, $code );
		}
	}

	public function test_the_bundle_and_a_saved_call_have_the_fixture_shape(): void {
		$saved = Shepherding_Calls::save( $this->fixture['saveCreate']['request'] );
		self::assertSame( $this->fixture['saveCreate']['responseKeys'], array_keys( $saved ) );
		self::assertSame( 1, $saved['rowVersion'] );
		self::assertSame( 'planned', $saved['status'] );
		self::assertSame( 'Eve Publisher', $saved['householdName'] );
		self::assertSame( array( 'participant-household-8' ), array_column( $saved['households'], 'participantId' ) );
		self::assertNull( $saved['notes'], 'Empty notes are no notes.' );
		self::assertSame( array( 'participant-elder-3', 'participant-servant-2' ), array_column( $saved['visitors'], 'participantId' ) );
		self::assertSame( array_keys( $this->fixture['bundle']['calls'][0]['visitors'][0] ), array_keys( $saved['visitors'][0] ) );

		$bundle = Shepherding_Calls::bundle();
		self::assertSame( array_keys( $this->fixture['bundle'] ), array_keys( $bundle ) );
		self::assertSame( array( $this->fixture['bundle']['today'], $this->fixture['bundle']['from'], $this->fixture['bundle']['to'] ), array( $bundle['today'], $bundle['from'], $bundle['to'] ), 'Today - 365 to today + 180 days.' );
		self::assertSame( array_keys( $this->fixture['bundle']['calls'][0] ), array_keys( $bundle['calls'][0] ) );
		self::assertSame( array_keys( $this->fixture['bundle']['households'][0] ), array_keys( $bundle['households'][0] ) );
		self::assertSame( array_keys( $this->fixture['bundle']['visitors'][0] ), array_keys( $bundle['visitors'][0] ) );
		// Inactive publishers can be visited; someone who has left cannot be picked.
		self::assertContains( 'participant-household-9', array_column( $bundle['households'], 'id' ) );
		self::assertNotContains( 'participant-left-10', array_column( $bundle['households'], 'id' ) );
		self::assertSame( array( 'participant-elder-1', 'participant-elder-3', 'participant-servant-2' ), array_column( $bundle['visitors'], 'id' ) );
		self::assertSame( array( 'elder', 'elder', 'ministerial_servant' ), array_column( $bundle['visitors'], 'appointment' ) );
		self::assertCount( 1, Shepherding_Calls::bundle( '2026-01-01', '2027-07-05' )['calls'], '550 days fit.' );
		$this->assertDomainError( 'range_too_long', static fn() => Shepherding_Calls::bundle( '2026-01-01', '2027-07-06' ) );
	}

	public function test_a_ministerial_servant_may_visit_only_with_an_elder(): void {
		$this->db->participants['participant-servant-4'] = MeetingsWpdb::person( 'participant-servant-4', 'Dan', 'Servant', 2, array( 'is_ministerial_servant' => 1 ) );
		$base = array(
			'visitDate'               => '2027-01-20',
			'householdParticipantIds' => array( 'participant-household-8' ),
		);
		$this->assertDomainError( 'elder_required', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-servant-2', 'participant-servant-4' ) ) ) );
		$this->assertDomainError( 'visitors_required', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1' ) ) ) );
		$this->assertDomainError( 'visitors_required', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-1' ) ) ) );
		$this->assertDomainError( 'visitors_required', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array() ) ) );
		$this->assertDomainError( 'visitors_required', static fn() => Shepherding_Calls::save( $base ) );
		$this->assertDomainError( 'too_many_visitors', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3', 'participant-servant-2' ) ) ) );
		// Every wrong count says the rule itself, so an older app that words only its
		// code still has the server's message to fall back on.
		foreach ( array( array(), array( 'participant-elder-1' ), array( 'participant-elder-1', 'participant-elder-3', 'participant-servant-2' ), null ) as $wrong ) {
			try {
				Shepherding_Calls::save( $base + ( null === $wrong ? array() : array( 'visitorParticipantIds' => $wrong ) ) );
				self::fail( 'A wrong number of visitors was saved.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'Choose two visiting brothers.', $error->getMessage() );
				self::assertSame( 400, $error->status() );
			}
		}
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-sister-11' ) ) ) );
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-left-10' ) ) ) );
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'nobody' ) ) ) );
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( array( 'householdParticipantIds' => array( 'participant-elder-1' ) ) + $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		$this->assertDomainError( 'household_not_found', static fn() => Shepherding_Calls::save( array( 'householdParticipantIds' => array( 'nobody' ) ) + $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		$this->assertDomainError( 'household_unavailable', static fn() => Shepherding_Calls::save( array( 'householdParticipantIds' => array( 'participant-left-10' ) ) + $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		$this->assertDomainError( 'invalid_status', static fn() => Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ), 'status' => 'done' ) ) );
		self::assertSame( array(), $this->db->tables['shepherding_calls'] );

		$call = Shepherding_Calls::save( $base + array( 'visitorParticipantIds' => array( 'participant-servant-2', 'participant-elder-1', 'participant-elder-1' ) ) );
		self::assertCount( 2, $call['visitors'] );
		self::assertSame( array( 'elder', 'ministerial_servant' ), array_column( $call['visitors'], 'appointment' ) );
		// An inactive publisher's household can be visited, and two elders may visit together.
		$inactive = Shepherding_Calls::save( array( 'householdParticipantIds' => array( 'participant-household-9' ) ) + $base + array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		self::assertSame( 'Dora Publisher', $inactive['householdName'] );
	}

	public function test_visitors_are_rechecked_only_when_the_date_or_the_list_changes(): void {
		$call = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-servant-2' ), 'notes' => 'Bring the new brochure' ) );
		// The elder steps down after the visit was planned.
		$this->db->participants['participant-elder-1']['is_elder'] = 0;
		// Marking a visit done sends only the status, as in the fixture.
		self::assertSame( array( 'id', 'rowVersion', 'status' ), array_keys( $this->fixture['saveUpdate']['request'] ) );
		self::assertSame( $this->fixture['saveUpdate']['request']['rowVersion'] + 1, $this->fixture['saveUpdate']['responseRowVersion'] );
		$done = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'status' => 'completed' ) );
		self::assertSame( 'completed', $done['status'] );
		self::assertSame( 2, $done['rowVersion'] );
		self::assertSame( 'Bring the new brochure', $done['notes'], 'Absent notes are kept.' );
		self::assertSame( array( 'publisher', 'ministerial_servant' ), array_column( $done['visitors'], 'appointment' ), 'Shown as he is now.' );
		// Moving the date checks the list again: he is no longer appointed.
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'visitDate' => '2027-01-21' ) ) );
		$this->assertDomainError( 'visitors_required', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'visitorParticipantIds' => array( 'participant-servant-2' ) ) ) );
		$moved = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'visitDate' => '2027-01-21', 'visitorParticipantIds' => array( 'participant-elder-3', 'participant-servant-2' ) ) );
		self::assertSame( array( 'participant-elder-3', 'participant-servant-2' ), array_column( $moved['visitors'], 'participantId' ) );
		self::assertSame( 3, $moved['rowVersion'] );

		// Legacy stored calls with 1 visitor remain readable and can still be marked completed.
		$this->db->tables['shepherding_calls']['legacy-call'] = array(
			'id'                       => 'legacy-call',
			'visit_date'               => '2027-01-12',
			'household_participant_id' => 'participant-household-8',
			'status'                   => 'planned',
			'notes_encrypted'          => null,
			'row_version'              => 1,
		);
		$this->db->tables['shepherding_call_visitors']['legacy-v1'] = array(
			'id'             => 'legacy-v1',
			'call_id'        => 'legacy-call',
			'participant_id' => 'participant-elder-3',
		);
		// A date change alone keeps the stored list of one: the count is checked only when the list is sent.
		$legacyMoved = Shepherding_Calls::save( array( 'id' => 'legacy-call', 'rowVersion' => 1, 'visitDate' => '2027-01-13' ) );
		self::assertSame( array( 'participant-elder-3' ), array_column( $legacyMoved['visitors'], 'participantId' ) );
		$legacyDone = Shepherding_Calls::save( array( 'id' => 'legacy-call', 'rowVersion' => 2, 'status' => 'completed' ) );
		self::assertSame( 'completed', $legacyDone['status'] );
		self::assertSame( array( 'participant-elder-3' ), array_column( $legacyDone['visitors'], 'participantId' ) );
		// Setting a dated call to Date TBD is a date change: the elder rule is checked against today.
		$this->db->participants['participant-elder-3']['is_elder']               = 0;
		$this->db->participants['participant-elder-3']['is_ministerial_servant'] = 1;
		$this->assertDomainError( 'elder_required', static fn() => Shepherding_Calls::save( array( 'id' => 'legacy-call', 'rowVersion' => 3, 'visitDate' => null, 'status' => 'planned' ) ) );
	}

	public function test_row_versions_and_deletion(): void {
		$call = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		$this->assertDomainError( 'invalid_request', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'status' => 'completed' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'status' => 'completed' ) ) );
		$this->assertDomainError( 'not_found', static fn() => Shepherding_Calls::save( array( 'id' => 'missing', 'rowVersion' => 1, 'status' => 'completed' ) ) );
		$this->assertDomainError( 'stale_row', static fn() => Shepherding_Calls::delete( $call['id'], array( 'rowVersion' => 3 ) ) );
		self::assertSame( array( 'rowVersion' ), array_keys( $this->fixture['remove']['request'] ) );

		$audit = count( $this->db->audit );
		$this->assertDomainError( 'not_found', static fn() => Shepherding_Calls::delete( 'missing', array( 'rowVersion' => 1 ) ) );
		self::assertCount( $audit, $this->db->audit, 'Deleting an unknown call writes no audit row.' );

		Shepherding_Calls::delete( $call['id'], array( 'rowVersion' => 1 ) );
		self::assertSame( array(), $this->db->tables['shepherding_calls'] );
		self::assertSame( array(), $this->db->tables['shepherding_call_households'] );
		self::assertSame( array(), $this->db->tables['shepherding_call_visitors'] );
		self::assertSame( array( 'shepherding.call_create', 'shepherding.call_delete' ), array_column( $this->db->audit, 'action_name' ) );
	}

	public function test_notes_are_encrypted_bound_to_the_call_with_no_group_and_never_audited(): void {
		$call = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ), 'notes' => 'Zoë — back door' ) );
		self::assertSame( 'Zoë — back door', $call['notes'] );
		$envelope = (string) $this->db->tables['shepherding_calls'][ $call['id'] ]['notes_encrypted'];
		self::assertStringNotContainsString( 'back door', $envelope );
		self::assertSame( array( 'notes' => 'Zoë — back door' ), Security::decrypt_json( $envelope, 'shepherding.notes', $call['id'], null ) );
		self::assertStringNotContainsString( 'back door', (string) wp_json_encode( $this->db->audit ) );

		// 4000 characters of two bytes each fit; 4001 do not.
		$long = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'notes' => str_repeat( 'é', 4000 ) ) );
		self::assertSame( 4000, mb_strlen( (string) $long['notes'] ) );
		$this->assertDomainError( 'notes_too_long', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'notes' => str_repeat( 'é', 4001 ) ) ) );
		$cleared = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'notes' => null ) );
		self::assertNull( $cleared['notes'] );
		self::assertNull( $this->db->tables['shepherding_calls'][ $call['id'] ]['notes_encrypted'] );
	}

	public function test_only_a_shepherding_manager_reads_or_writes_calls(): void {
		$this->signIn( self::SECRETARY );
		$this->assertDomainError( 'shepherding_forbidden', static fn() => Shepherding_Calls::bundle() );
		// WordPress still accepts only the Coordinator, and says so, even to an elder's account.
		try {
			Shepherding_Calls::bundle();
			self::fail( 'Expected shepherding_forbidden' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'Only the Coordinator can manage shepherding calls.', $error->getMessage() );
		}
		$this->assertDomainError( 'shepherding_forbidden', static fn() => Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		$this->assertDomainError( 'shepherding_forbidden', static fn() => Shepherding_Calls::delete( 'any', array( 'rowVersion' => 1 ) ) );
		// A Coordinator without every active group is refused too.
		$this->signIn( self::COORDINATOR );
		$this->db->userGroups[ self::COORDINATOR ] = array( 1 );
		$this->assertDomainError( 'shepherding_forbidden', static fn() => Shepherding_Calls::bundle() );
		self::assertSame( array(), $this->db->tables['shepherding_calls'] );

		// A phone needs administrator mode; the scope alone is not enough.
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'participant',
				'scopes' => 'schedule:read assignments:self',
			)
		);
		try {
			$this->assertDomainError( 'shepherding_forbidden', static fn() => Mobile::shepherding_calls() );
		} finally {
			$device->setValue( null, null );
		}
	}

	public function test_a_visiting_brother_sees_his_own_coming_visits_without_notes(): void {
		$planned = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantIds' => array( 'participant-household-9', 'participant-household-8' ), 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-servant-2' ), 'notes' => 'Private' ) );
		Shepherding_Calls::save( array( 'visitDate' => '2027-01-15', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ), 'status' => 'completed' ) );
		Shepherding_Calls::save( array( 'visitDate' => '2027-01-10', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		$postponed = Shepherding_Calls::save( array( 'visitDate' => '2027-02-01', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ), 'status' => 'postponed' ) );
		Shepherding_Calls::save( array( 'visitDate' => '2027-03-01', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );

		$visits = Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11' );
		self::assertSame( array( $planned['id'], $postponed['id'] ), array_column( $visits, 'id' ), 'Planned and postponed, today to the range end.' );
		self::assertSame( array_keys( $this->fixture['assignments']['shepherdingVisits'][0] ), array_keys( $visits[0] ) );
		self::assertSame( 'Dora Publisher and Eve Publisher', $visits[0]['householdName'] );
		self::assertSame( array( 'Ben Servant' ), $visits[0]['otherVisitors'] );
		self::assertSame( array( 'Carl Elder' ), $visits[1]['otherVisitors'] );
		self::assertStringNotContainsString( 'Private', (string) wp_json_encode( $visits ) );
		self::assertSame( array( 'Alan Elder' ), Shepherding_Calls::visits_for_visitor( 'participant-servant-2', '2027-01-11', '2027-02-11' )[0]['otherVisitors'] );
		// The household sees nothing.
		self::assertSame( array(), Shepherding_Calls::visits_for_visitor( 'participant-household-9', '2027-01-11', '2027-02-11' ) );
		self::assertSame( array(), Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-01-10' ) );
	}

	public function test_the_household_is_never_a_visitor_even_when_only_the_household_changes(): void {
		$call = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-9', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-servant-2' ) ) );
		// Only the household is sent, as the console and the phone do.
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'householdParticipantId' => 'participant-servant-2' ) ) );
		self::assertSame( 'participant-household-9', $this->db->tables['shepherding_calls'][ $call['id'] ]['household_participant_id'] );
		self::assertSame( array(), Shepherding_Calls::visits_for_visitor( 'participant-household-9', '2027-01-11', '2027-02-11' ) );
		// Even on a call whose elder has since stepped down, which is not rechecked otherwise.
		$this->db->participants['participant-elder-1']['is_elder'] = 0;
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'householdParticipantId' => 'participant-elder-1' ) ) );
		$moved = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'householdParticipantId' => 'participant-household-8' ) );
		self::assertSame( 'Eve Publisher', $moved['householdName'] );
	}

	public function test_a_visit_date_stays_inside_the_window_every_screen_lists(): void {
		$base  = array(
			'householdParticipantId' => 'participant-household-8',
			'visitorParticipantIds'  => array( 'participant-elder-1', 'participant-elder-3' ),
		);
		$first = Shepherding_Calls::save( array( 'visitDate' => '2026-01-11' ) + $base );
		$last  = Shepherding_Calls::save( array( 'visitDate' => '2027-07-10' ) + $base );
		self::assertSame( array( $this->fixture['bundle']['from'], $this->fixture['bundle']['to'] ), array( $first['visitDate'], $last['visitDate'] ), 'Today - 365 and today + 180 days are the edges.' );
		$this->assertDomainError( 'date_out_of_range', static fn() => Shepherding_Calls::save( array( 'visitDate' => '2026-01-10' ) + $base ) );
		$this->assertDomainError( 'date_out_of_range', static fn() => Shepherding_Calls::save( array( 'visitDate' => '2027-07-11' ) + $base ) );
		$this->assertDomainError( 'date_out_of_range', static fn() => Shepherding_Calls::save( array( 'id' => $first['id'], 'rowVersion' => 1, 'visitDate' => '2028-01-01' ) ) );
		self::assertCount( 2, $this->db->tables['shepherding_calls'] );
		self::assertSame( array( $first['id'], $last['id'] ), array_column( Shepherding_Calls::bundle()['calls'], 'id' ), 'Both are in the default bundle.' );

		// A call that has aged out of the window can still be changed if a screen asks for it.
		$GLOBALS['clm_test_now'] = '2027-03-01 09:00:00';
		$done                    = Shepherding_Calls::save( array( 'id' => $first['id'], 'rowVersion' => 1, 'status' => 'completed' ) );
		self::assertSame( 'completed', $done['status'] );
		$this->assertDomainError( 'date_out_of_range', static fn() => Shepherding_Calls::save( array( 'id' => $first['id'], 'rowVersion' => 2, 'visitDate' => '2026-01-12' ) ) );
	}

	public function test_the_room_check_counts_the_same_window(): void {
		for ( $i = 0; $i < Shepherding_Calls::MAX_CALLS; $i++ ) {
			$id = 'call-' . $i;
			$this->db->tables['shepherding_calls'][ $id ] = array(
				'id'                       => $id,
				'visit_date'               => 0 === $i % 2 ? '2026-01-11' : '2027-07-10',
				'household_participant_id' => 'participant-household-8',
				'status'                   => 'completed',
				'notes_encrypted'          => null,
				'row_version'              => 1,
			);
		}
		$this->assertDomainError( 'too_many_calls', static fn() => Shepherding_Calls::save( array( 'visitDate' => '2027-01-20', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		$this->db->tables['shepherding_calls']['call-0']['visit_date'] = '2026-01-10';
		$saved = Shepherding_Calls::save( array( 'visitDate' => '2027-01-20', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		self::assertSame( 1, $saved['rowVersion'] );
	}

	public function test_moving_a_call_inside_a_full_window_is_never_refused_for_room(): void {
		$call = Shepherding_Calls::save( array( 'visitDate' => '2027-01-20', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		for ( $i = 1; $i < Shepherding_Calls::MAX_CALLS; $i++ ) {
			$id = 'call-' . $i;
			$this->db->tables['shepherding_calls'][ $id ] = array(
				'id'                       => $id,
				'visit_date'               => '2026-06-01',
				'household_participant_id' => 'participant-household-8',
				'status'                   => 'completed',
				'notes_encrypted'          => null,
				'row_version'              => 1,
			);
		}
		// The window is full: a new call is refused...
		$this->assertDomainError( 'too_many_calls', static fn() => Shepherding_Calls::save( array( 'visitDate' => '2027-01-21', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		// ...but postponing one inside it never changes how many it holds.
		$moved = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'visitDate' => '2027-01-27', 'status' => 'postponed' ) );
		self::assertSame( '2027-01-27', $moved['visitDate'] );
		self::assertSame( 2, $moved['rowVersion'] );
	}

	public function test_too_many_people_to_list_has_its_own_code(): void {
		for ( $i = 0; $i < 2001; $i++ ) {
			$id = sprintf( 'participant-many-%04d', $i );
			$this->db->participants[ $id ] = MeetingsWpdb::person( $id, 'Many', sprintf( 'Brother %04d', $i ), 1, array( 'is_elder' => 1 ) );
		}
		$this->assertDomainError( 'too_many_people', static fn() => Shepherding_Calls::bundle() );
		self::assertSame( 413, $this->fixture['errors']['too_many_people'] );
		self::assertSame( 400, $this->fixture['errors']['too_many_visitors'], 'too_many_visitors stays the save refusal.' );
	}

	public function test_a_phone_disconnected_meanwhile_cannot_delete_a_call(): void {
		$call     = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14', 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$property->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'admin',
				'scopes' => 'schedule:read',
			)
		);
		$this->db->devices['device-1'] = '2027-01-11 08:59:00';
		try {
			$this->assertDomainError( 'mobile_auth_failed', static fn() => Mobile::delete_shepherding_call( $call['id'], array( 'rowVersion' => 1 ) ) );
			self::assertCount( 1, $this->db->tables['shepherding_calls'] );
			$this->db->devices['device-1'] = null;
			self::assertSame( $this->fixture['remove']['response'], Mobile::delete_shepherding_call( $call['id'], array( 'rowVersion' => 1 ) ) );
			self::assertSame( array(), $this->db->tables['shepherding_calls'] );
		} finally {
			$property->setValue( null, null );
		}
	}

	public function test_date_tbd_calls_and_multi_publisher_households(): void {
		$this->db->families      = array( 'fam-pub' => array( 'id' => 'fam-pub', 'name' => 'Publisher Family' ) );
		$this->db->familyMembers = array(
			'participant-household-8' => array( 'family_id' => 'fam-pub' ),
			'participant-household-9' => array( 'family_id' => 'fam-pub' ),
		);
		$dated = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		$tbd   = Shepherding_Calls::save(
			array(
				'visitDate'               => null,
				'householdParticipantIds' => array( 'participant-household-8', 'participant-household-9', 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		self::assertNull( $tbd['visitDate'] );
		self::assertSame( 'participant-household-8', $tbd['householdParticipantId'] );
		self::assertSame( 'Dora Publisher and Eve Publisher', $tbd['householdName'] );
		self::assertSame( array( 'participant-household-9', 'participant-household-8' ), array_column( $tbd['households'], 'participantId' ) );

		$this->assertDomainError( 'invalid_request', static fn() => Shepherding_Calls::save( array( 'visitDate' => 'not-a-date', 'householdParticipantIds' => array( 'participant-household-8' ), 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );

		// TBD calls appear first in the admin bundle that asks for them and on the visiting brother's overview.
		$bundle = Shepherding_Calls::bundle( null, null, '1' );
		self::assertSame( array( $tbd['id'], $dated['id'] ), array_column( $bundle['calls'], 'id' ) );
		$byId = array_column( $bundle['households'], null, 'id' );
		self::assertSame( 'fam-pub', $byId['participant-household-8']['familyId'] );
		self::assertSame( 'Publisher Family', $byId['participant-household-8']['familyName'] );
		$visits = Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11', true );
		self::assertSame( array( $tbd['id'], $dated['id'] ), array_column( $visits, 'id' ) );
		self::assertNull( $visits[0]['visitDate'] );
		self::assertSame( array( $dated['id'] ), array_column( Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11' ), 'id' ) );

		// Scheduling a TBD call gives it a date; clearing the date makes it TBD again.
		$scheduled = Shepherding_Calls::save( array( 'id' => $tbd['id'], 'rowVersion' => 1, 'visitDate' => '2027-01-18' ) );
		self::assertSame( '2027-01-18', $scheduled['visitDate'] );
		$cleared = Shepherding_Calls::save( array( 'id' => $tbd['id'], 'rowVersion' => 2, 'visitDate' => null ) );
		self::assertNull( $cleared['visitDate'] );

		// Visiting brothers still cannot be included among the visited publishers.
		$this->assertDomainError(
			'visitor_not_eligible',
			static fn() => Shepherding_Calls::save(
				array(
					'id'                      => $tbd['id'],
					'rowVersion'              => 3,
					'householdParticipantIds' => array( 'participant-household-8', 'participant-servant-2' ),
				)
			)
		);
	}

	public function test_date_tbd_calls_reach_only_clients_that_ask_for_them(): void {
		$base  = array(
			'householdParticipantIds' => array( 'participant-household-8' ),
			'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-3' ),
		);
		$dated = Shepherding_Calls::save( array( 'visitDate' => '2027-01-20' ) + $base );
		$tbd   = Shepherding_Calls::save( array( 'visitDate' => null ) + $base );
		// Clients from before 0.1.232 send no undated key and cannot read a call with no date.
		self::assertSame( array( $dated['id'] ), array_column( Shepherding_Calls::bundle()['calls'], 'id' ) );
		foreach ( array( '0', '', 'true', 'yes', '01', ' 1', 1, true, array( '1' ) ) as $other ) {
			self::assertSame( array( $dated['id'] ), array_column( Shepherding_Calls::bundle( null, null, $other )['calls'], 'id' ), wp_json_encode( $other ) );
		}
		$asked = Shepherding_Calls::bundle( null, null, '1' );
		self::assertSame( array( $tbd['id'], $dated['id'] ), array_column( $asked['calls'], 'id' ) );
		self::assertNull( $asked['calls'][0]['visitDate'] );
		self::assertSame( array( $dated['id'] ), array_column( Shepherding_Calls::bundle( '2027-01-01', '2027-01-31' )['calls'], 'id' ) );
		self::assertSame( array( $tbd['id'], $dated['id'] ), array_column( Shepherding_Calls::bundle( '2027-01-01', '2027-01-31', '1' )['calls'], 'id' ) );

		// The phone route passes the query on.
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'admin',
				'scopes' => 'schedule:read',
			)
		);
		$this->db->devices['device-1'] = null;
		try {
			self::assertSame( array( $dated['id'] ), array_column( Mobile::shepherding_calls()['calls'], 'id' ) );
			self::assertSame( array( $tbd['id'], $dated['id'] ), array_column( Mobile::shepherding_calls( null, null, '1' )['calls'], 'id' ) );
		} finally {
			$device->setValue( null, null );
		}
	}

	public function test_date_tbd_visits_reach_only_overviews_that_ask_and_never_push_out_dated_ones(): void {
		$base   = array(
			'householdParticipantIds' => array( 'participant-household-8' ),
			'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-3' ),
		);
		$later  = Shepherding_Calls::save( array( 'visitDate' => '2027-01-20' ) + $base );
		$sooner = Shepherding_Calls::save( array( 'visitDate' => '2027-01-14' ) + $base );
		$tbd    = array();
		for ( $i = 0; $i < Shepherding_Calls::OVERVIEW_MAX_VISITS; $i++ ) {
			$tbd[] = Shepherding_Calls::save( array( 'visitDate' => null ) + $base )['id'];
		}
		sort( $tbd, SORT_STRING );

		// GET /assignments without undated=1 (Android 0.63/0.64, older iPhone/iPad pages): dated visits only.
		$plain = Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11' );
		self::assertSame( array( $sooner['id'], $later['id'] ), array_column( $plain, 'id' ) );
		self::assertNotContains( null, array_column( $plain, 'visitDate' ) );

		// With undated=1 the dated visits keep their place under the limit, and Date TBD comes first.
		$asked = Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11', true );
		self::assertCount( Shepherding_Calls::OVERVIEW_MAX_VISITS, $asked );
		$kept_tbd = array_slice( $tbd, 0, Shepherding_Calls::OVERVIEW_MAX_VISITS - 2 );
		self::assertSame( array_merge( $kept_tbd, array( $sooner['id'], $later['id'] ) ), array_column( $asked, 'id' ) );
		self::assertSame(
			array_merge( array_fill( 0, Shepherding_Calls::OVERVIEW_MAX_VISITS - 2, null ), array( '2027-01-14', '2027-01-20' ) ),
			array_column( $asked, 'visitDate' )
		);

		// The phone route reads undated=1 exactly, as GET /shepherding-calls does.
		$own = new ReflectionMethod( Mobile::class, 'own_shepherding_visits' );
		self::assertSame( $plain, $own->invoke( null, 'participant-elder-1', '2027-01-11', '2027-02-11' ) );
		self::assertSame( $asked, $own->invoke( null, 'participant-elder-1', '2027-01-11', '2027-02-11', true ) );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( "public static function self_assignments( mixed \$from = null, mixed \$to = null, mixed \$undated = null, mixed \$compact = null ): array {", $mobile );
		self::assertStringContainsString( "'shepherdingVisits'    => self::own_shepherding_visits( \$participant_id, \$today, \$range_to, '1' === \$undated ),", $mobile );
		self::assertSame( array( 'from', 'to', 'undated', 'compact' ), $this->fixture['routes']['assignments']['queryKeys'] );
		self::assertSame( array( 'key' => 'undated', 'value' => '1' ), $this->fixture['routes']['assignments']['undatedQuery'] );
	}

	public function test_a_save_that_leaves_the_publishers_alone_keeps_the_primary(): void {
		$this->db->participants['participant-household-12'] = MeetingsWpdb::person( 'participant-household-12', 'Gus', 'Publisher', 1, array( 'gender' => 'F' ) );
		$this->db->participants['participant-household-13'] = MeetingsWpdb::person( 'participant-household-13', 'Hal', 'Visited', 2 );
		$call = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-9', 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		// An older client puts Hal Visited (last by surname) in place of the primary, Dora.
		$moved = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'householdParticipantId' => 'participant-household-13' ) );
		self::assertSame( 'participant-household-13', $moved['householdParticipantId'] );
		self::assertNotSame( 'participant-household-13', $moved['households'][0]['participantId'], 'Not first by surname.' );
		// A notes-only save and Mark done (status alone) keep him primary.
		$noted = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'notes' => 'Bring the map' ) );
		self::assertSame( 'participant-household-13', $noted['householdParticipantId'] );
		$done = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 3, 'status' => 'completed' ) );
		self::assertSame( 'participant-household-13', $done['householdParticipantId'] );
		self::assertSame( 'participant-household-13', $this->db->tables['shepherding_calls'][ $call['id'] ]['household_participant_id'] );
		self::assertSame( array( 'participant-household-8', 'participant-household-13' ), array_column( $done['households'], 'participantId' ) );
		// The older client's next change still replaces that primary, and only him.
		$changed = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 4, 'householdParticipantId' => 'participant-household-12' ) );
		self::assertSame( 'participant-household-12', $changed['householdParticipantId'] );
		$ids = array_column( $changed['households'], 'participantId' );
		sort( $ids, SORT_STRING );
		self::assertSame( array( 'participant-household-12', 'participant-household-8' ), $ids );
	}

	public function test_the_room_check_counts_every_date_tbd_call(): void {
		for ( $i = 0; $i < Shepherding_Calls::MAX_CALLS; $i++ ) {
			$id = 'call-' . $i;
			$this->db->tables['shepherding_calls'][ $id ] = array(
				'id'                       => $id,
				'visit_date'               => 0 === $i % 2 ? null : '2027-01-12',
				'household_participant_id' => 'participant-household-8',
				'status'                   => 'planned',
				'notes_encrypted'          => null,
				'row_version'              => 1,
			);
		}
		$this->assertDomainError( 'too_many_calls', static fn() => Shepherding_Calls::save( array( 'visitDate' => null, 'householdParticipantId' => 'participant-household-8', 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) ) );
		self::assertCount( Shepherding_Calls::MAX_CALLS / 2, Shepherding_Calls::bundle()['calls'] );
		self::assertCount( Shepherding_Calls::MAX_CALLS, Shepherding_Calls::bundle( null, null, '1' )['calls'] );
	}

	public function test_a_call_with_no_date_is_never_done_or_cancelled(): void {
		$base = array(
			'householdParticipantIds' => array( 'participant-household-8' ),
			'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-3' ),
		);
		foreach ( array( 'completed', 'cancelled' ) as $status ) {
			$this->assertDomainError( 'date_required', static fn() => Shepherding_Calls::save( array( 'visitDate' => null, 'status' => $status ) + $base ) );
			$this->assertDomainError( 'date_required', static fn() => Shepherding_Calls::save( array( 'status' => $status ) + $base ) );
		}
		self::assertSame( array(), $this->db->tables['shepherding_calls'] );
		$postponed = Shepherding_Calls::save( array( 'visitDate' => null, 'status' => 'postponed' ) + $base );
		self::assertSame( 'postponed', $postponed['status'] );

		// "Mark done" sends the status alone: refused while the call has no date.
		try {
			Shepherding_Calls::save( array( 'id' => $postponed['id'], 'rowVersion' => 1, 'status' => 'completed' ) );
			self::fail( 'A call with no date was marked done.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'date_required', $error->error_code() );
			self::assertSame( 'Choose the visit date before marking the call done or cancelled.', $error->getMessage() );
			self::assertSame( 400, $error->status() );
		}
		$this->assertDomainError( 'date_required', static fn() => Shepherding_Calls::save( array( 'id' => $postponed['id'], 'rowVersion' => 1, 'status' => 'cancelled' ) ) );
		self::assertSame( 'postponed', $this->db->tables['shepherding_calls'][ $postponed['id'] ]['status'] );
		// With a date in the same save it is done.
		$done = Shepherding_Calls::save( array( 'id' => $postponed['id'], 'rowVersion' => 1, 'visitDate' => '2027-01-10', 'status' => 'completed' ) );
		self::assertSame( array( '2027-01-10', 'completed' ), array( $done['visitDate'], $done['status'] ) );
		// A finished call cannot lose its date, unless it is planned again.
		$this->assertDomainError( 'date_required', static fn() => Shepherding_Calls::save( array( 'id' => $postponed['id'], 'rowVersion' => 2, 'visitDate' => null ) ) );
		$again = Shepherding_Calls::save( array( 'id' => $postponed['id'], 'rowVersion' => 2, 'visitDate' => null, 'status' => 'planned' ) );
		self::assertSame( array( null, 'planned' ), array( $again['visitDate'], $again['status'] ) );
	}

	public function test_the_household_name_stays_short_enough_for_older_clients(): void {
		$summary = new ReflectionMethod( Shepherding_Calls::class, 'households_summary' );
		foreach ( $this->fixture['householdNameSummary']['examples'] as $example ) {
			$people = array_map( static fn( string $name ): array => array( 'participantId' => md5( $name ), 'name' => $name ), $example['names'] );
			self::assertSame( $example['householdName'], $summary->invoke( null, $people, array() ) );
			self::assertLessThanOrEqual( Shepherding_Calls::HOUSEHOLD_NAME_MAX, mb_strlen( $example['householdName'] ) );
		}
		$people = static fn( array $names ): array => array_map( static fn( string $name ): array => array( 'participantId' => md5( $name ), 'name' => $name ), $names );
		// Exactly 200 characters still shows every name; one more counts the last.
		$a = str_repeat( 'a', 97 );
		$b = str_repeat( 'b', 98 );
		self::assertSame( "{$a} and {$b}", $summary->invoke( null, $people( array( $a, $b ) ), array() ) );
		self::assertSame( "{$a} and 1 other", $summary->invoke( null, $people( array( $a, $b . 'b' ) ), array() ) );
		// One name is shown as it is; a first name too long for the count is shortened.
		$long = str_repeat( 'é', 201 );
		self::assertSame( $long, $summary->invoke( null, $people( array( $long ) ), array() ) );
		$short = (string) $summary->invoke( null, $people( array( $long, 'Bob Smith', 'Carl Smith' ) ), array() );
		self::assertSame( Shepherding_Calls::HOUSEHOLD_NAME_MAX, mb_strlen( $short ) );
		self::assertStringEndsWith( "\u{2026} and 2 others", $short );

		// End to end: a call to twelve publishers, in the bundle and on the Overview.
		$ids = array();
		foreach ( $this->fixture['householdNameSummary']['examples'][3]['names'] as $i => $name ) {
			[ $first, $last ]                = explode( ' ', $name, 2 );
			$id                              = sprintf( 'participant-many-%02d', $i );
			$this->db->participants[ $id ] = MeetingsWpdb::person( $id, $first, $last, 1, array( 'gender' => 'F' ) );
			$ids[]                           = $id;
		}
		$call     = Shepherding_Calls::save( array( 'visitDate' => '2027-01-20', 'householdParticipantIds' => $ids, 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-elder-3' ) ) );
		$expected = $this->fixture['householdNameSummary']['examples'][3]['householdName'];
		self::assertSame( $expected, $call['householdName'] );
		self::assertCount( 12, $call['households'], 'The full list is still sent.' );
		self::assertSame( $expected, Shepherding_Calls::bundle()['calls'][0]['householdName'] );
		self::assertSame( $expected, Shepherding_Calls::visits_for_visitor( 'participant-elder-1', '2027-01-11', '2027-02-11' )[0]['householdName'] );
	}

	public function test_an_older_client_changing_the_publisher_keeps_the_others(): void {
		$this->db->participants['participant-household-12'] = MeetingsWpdb::person( 'participant-household-12', 'Gus', 'Publisher', 1, array( 'gender' => 'F' ) );
		$this->db->participants['participant-household-13'] = MeetingsWpdb::person( 'participant-household-13', 'Hal', 'Visited', 2 );
		$call = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8', 'participant-household-9', 'participant-household-12' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		self::assertSame( 'participant-household-8', $call['householdParticipantId'] );
		// Android 0.63/0.64 and older web pages send only the changed primary publisher.
		$moved = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 1, 'householdParticipantId' => 'participant-household-13' ) );
		self::assertSame( 'participant-household-13', $moved['householdParticipantId'] );
		self::assertSame( array( 'participant-household-9', 'participant-household-12', 'participant-household-13' ), array_column( $moved['households'], 'participantId' ) );
		self::assertSame( 'participant-household-13', $this->db->tables['shepherding_calls'][ $call['id'] ]['household_participant_id'] );
		// Choosing one of the others makes him the primary and drops the copy.
		$other = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 2, 'householdParticipantId' => 'participant-household-9' ) );
		self::assertSame( 'participant-household-9', $other['householdParticipantId'] );
		self::assertSame( array( 'participant-household-9', 'participant-household-12' ), array_column( $other['households'], 'participantId' ) );
		self::assertCount( 2, $this->db->tables['shepherding_call_households'] );
		// The usual checks apply to the new publisher.
		$this->assertDomainError( 'visitor_not_eligible', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 3, 'householdParticipantId' => 'participant-servant-2' ) ) );
		$this->assertDomainError( 'household_unavailable', static fn() => Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 3, 'householdParticipantId' => 'participant-left-10' ) ) );
		// A new client's full list still replaces the whole set.
		$whole = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 3, 'householdParticipantIds' => array( 'participant-household-13' ) ) );
		self::assertSame( array( 'participant-household-13' ), array_column( $whole['households'], 'participantId' ) );
		// A one-publisher call is replaced as before.
		$single = Shepherding_Calls::save( array( 'id' => $call['id'], 'rowVersion' => 4, 'householdParticipantId' => 'participant-household-8' ) );
		self::assertSame( array( 'participant-household-8' ), array_column( $single['households'], 'participantId' ) );
	}

	public function test_active_elders_can_view_completed_and_add_or_edit_calls_while_delete_stays_coordinator_only(): void {
		$this->signIn( self::COORDINATOR );
		$completed = Shepherding_Calls::save(
			array(
				'visitDate'               => '2026-12-15',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-3' ),
				'status'                  => 'completed',
				'notes'                   => 'Encouraged her warmly',
			)
		);

		$device = new ReflectionProperty( Mobile::class, 'device' );
		// Coordinator sees canDelete: true.
		$device->setValue(
			null,
			array(
				'id'         => 'device-coord',
				'wp_user_id' => self::COORDINATOR,
				'mode'       => 'admin',
				'scopes'     => 'schedule:read',
			)
		);
		$this->db->devices['device-coord'] = null;
		self::assertTrue( Mobile::shepherding_calls( null, null, '1' )['canDelete'] );

		// Participant-mode active elder (non-WP overseer) sees canManageShepherding, can read all calls
		// including completed + notes, and can create & update calls, but gets canDelete: false and
		// 403 shepherding_forbidden on delete.
		$this->signIn( 0 );
		$device->setValue(
			null,
			array(
				'id'                 => 'device-elder',
				'wp_user_id'         => 0,
				'participant_id'     => 'participant-elder-3',
				'mode'               => 'participant',
				'scopes'             => 'session:self assignments:self',
				'access_expires_at'  => '2027-01-10T10:00:00Z',
				'refresh_expires_at' => '2027-02-10T10:00:00Z',
			)
		);
		$this->db->devices['device-elder'] = null;

		$me = Mobile::me();
		self::assertTrue( $me['canManageShepherding'] );

		$elder_bundle = Mobile::shepherding_calls( null, null, '1' );
		self::assertFalse( $elder_bundle['canDelete'] );
		self::assertCount( 1, $elder_bundle['calls'] );
		self::assertSame( $completed['id'], $elder_bundle['calls'][0]['id'] );
		self::assertSame( 'completed', $elder_bundle['calls'][0]['status'] );
		self::assertSame( 'Encouraged her warmly', $elder_bundle['calls'][0]['notes'] );

		$added = Mobile::save_shepherding_call(
			array(
				'visitDate'               => '2027-01-18',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
				'status'                  => 'planned',
				'notes'                   => 'Added by elder',
			)
		);
		self::assertSame( 'Added by elder', $added['notes'] );
		$done = Mobile::save_shepherding_call(
			array(
				'id'         => $added['id'],
				'rowVersion' => 1,
				'status'     => 'completed',
			)
		);
		self::assertSame( 'completed', $done['status'] );
		// With no WordPress account behind the phone, the audit rows name the device.
		$elder_rows = array_slice( $this->db->audit, -2 );
		self::assertSame( array( 'shepherding.call_create', 'shepherding.call_update' ), array_column( $elder_rows, 'action_name' ) );
		foreach ( $elder_rows as $row ) {
			self::assertNull( $row['actor_user_id'] );
			self::assertSame( 'device-elder', json_decode( (string) $row['metadata'], true )['deviceId'] ?? null );
		}

		$this->assertDomainError(
			'shepherding_forbidden',
			static fn(): array => Mobile::delete_shepherding_call( $added['id'], array( 'rowVersion' => 2 ) )
		);

		// A ministerial servant (not an elder) is refused.
		$device->setValue(
			null,
			array(
				'id'                 => 'device-ms',
				'wp_user_id'         => 0,
				'participant_id'     => 'participant-servant-2',
				'mode'               => 'participant',
				'scopes'             => 'session:self assignments:self',
				'access_expires_at'  => '2027-01-10T10:00:00Z',
				'refresh_expires_at' => '2027-02-10T10:00:00Z',
			)
		);
		$this->db->devices['device-ms'] = null;
		self::assertFalse( Mobile::me()['canManageShepherding'] );
		$this->assertDomainError( 'shepherding_forbidden', static fn(): array => Mobile::shepherding_calls() );

		$device->setValue( null, null );
	}

	public function test_an_elder_never_sees_adds_or_changes_a_call_that_visits_him(): void {
		$this->db->participants['participant-elder-5'] = MeetingsWpdb::person( 'participant-elder-5', 'Ed', 'Elder', 1, array( 'is_elder' => 1 ) );
		$about_him = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8', 'participant-elder-3' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
				'notes'                   => 'About Carl',
			)
		);
		$primary_him = Shepherding_Calls::save(
			array(
				'visitDate'              => '2027-01-21',
				'householdParticipantId' => 'participant-elder-3',
				'visitorParticipantIds'  => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		$other = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-22',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-5' ),
			)
		);
		self::assertCount( 3, Shepherding_Calls::bundle( null, null, '1' )['calls'], 'The Coordinator still sees every call.' );

		$device = new ReflectionProperty( Mobile::class, 'device' );
		$cases  = array(
			'participant device' => array(
				'user'   => 0,
				'device' => array(
					'id'                 => 'device-carl',
					'wp_user_id'         => 0,
					'participant_id'     => 'participant-elder-3',
					'mode'               => 'participant',
					'scopes'             => 'session:self assignments:self',
					'access_expires_at'  => '2027-01-10T10:00:00Z',
					'refresh_expires_at' => '2027-02-10T10:00:00Z',
				),
			),
			'administrator device linked to him' => array(
				'user'   => self::SECRETARY,
				'device' => array(
					'id'         => 'device-carl-admin',
					'wp_user_id' => self::SECRETARY,
					'mode'       => 'admin',
					'scopes'     => 'schedule:read',
				),
			),
		);
		$this->db->userLinks[ self::SECRETARY ] = 'participant-elder-3';
		try {
			foreach ( $cases as $name => $case ) {
				$this->signIn( $case['user'] );
				$device->setValue( null, $case['device'] );
				$this->db->devices[ (string) $case['device']['id'] ] = null;

				$bundle = Mobile::shepherding_calls( null, null, '1' );
				self::assertFalse( $bundle['canDelete'], $name );
				self::assertSame( array( $other['id'] ), array_column( $bundle['calls'], 'id' ), $name );
				self::assertStringNotContainsString( 'About Carl', (string) wp_json_encode( $bundle ), $name );
				self::assertNotContains( 'participant-elder-3', array_column( $bundle['households'], 'id' ), $name );
				self::assertContains( 'participant-household-8', array_column( $bundle['households'], 'id' ), $name );

				$audit = count( $this->db->audit );
				// A call that visits him, whatever is sent.
				foreach ( array( $about_him, $primary_him ) as $call ) {
					$this->assertOwnCallRefused(
						static fn(): array => Mobile::save_shepherding_call(
							array(
								'id'         => $call['id'],
								'rowVersion' => $call['rowVersion'],
								'status'     => 'completed',
							)
						)
					);
				}
				// A new call that visits him.
				$this->assertOwnCallRefused(
					static fn(): array => Mobile::save_shepherding_call(
						array(
							'visitDate'               => '2027-01-25',
							'householdParticipantIds' => array( 'participant-elder-3' ),
							'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
						)
					)
				);
				// Adding him to a call he can see, or making him its primary (older clients).
				foreach (
					array(
						array( 'householdParticipantIds' => array( 'participant-household-8', 'participant-elder-3' ) ),
						array( 'householdParticipantId' => 'participant-elder-3' ),
					) as $change
				) {
					$this->assertOwnCallRefused(
						static fn(): array => Mobile::save_shepherding_call(
							array(
								'id'         => $other['id'],
								'rowVersion' => $other['rowVersion'],
							) + $change
						)
					);
				}
				self::assertCount( $audit, $this->db->audit, $name . ': nothing was written.' );
			}

			// The administrator-mode elder adds and changes other calls, but never deletes.
			$added = Mobile::save_shepherding_call(
				array(
					'visitDate'               => '2027-01-26',
					'householdParticipantIds' => array( 'participant-household-8' ),
					'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-5' ),
				)
			);
			self::assertSame( 'device-carl-admin', json_decode( (string) end( $this->db->audit )['metadata'], true )['deviceId'] ?? null );
			self::assertSame( self::SECRETARY, (int) end( $this->db->audit )['actor_user_id'] );
			$this->assertDomainError(
				'shepherding_forbidden',
				static fn(): array => Mobile::delete_shepherding_call( $added['id'], array( 'rowVersion' => 1 ) )
			);
		} finally {
			$device->setValue( null, null );
		}
	}

	/** Since plugin 0.1.333 an elder's Emergency family is as private from him as he is himself, notes included. */
	public function test_an_elder_never_sees_adds_or_changes_a_call_that_visits_his_family(): void {
		$this->db->familyMembers = array(
			'participant-elder-3'     => array( 'family_id' => 'family-carl' ),
			'participant-household-8' => array( 'family_id' => 'family-carl' ),
			'participant-sister-11'   => array( 'family_id' => 'family-other' ),
			'participant-elder-1'     => array( 'family_id' => 'family-other' ),
		);
		$visitors = array( 'visitorParticipantIds' => array( 'participant-elder-1', 'participant-servant-2' ) );
		$wife     = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'notes'                   => 'About his wife',
			) + $visitors
		);
		$together = Shepherding_Calls::save(
			array(
				'visitDate'               => null,
				'householdParticipantIds' => array( 'participant-sister-11', 'participant-household-8' ),
			) + $visitors
		);
		$other    = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-22',
				'householdParticipantIds' => array( 'participant-sister-11' ),
			) + $visitors
		);
		$ids      = static fn( array $bundle ): array => array_column( $bundle['calls'], 'id' );
		self::assertCount( 3, $ids( Shepherding_Calls::bundle( null, null, '1' ) ), 'The Coordinator still sees every call.' );

		$phone  = static fn( string $person ): array => array(
			'id'                 => 'device-' . $person,
			'wp_user_id'         => 0,
			'participant_id'     => $person,
			'mode'               => 'participant',
			'scopes'             => 'session:self assignments:self',
			'access_expires_at'  => '2027-01-10T10:00:00Z',
			'refresh_expires_at' => '2027-02-10T10:00:00Z',
		);
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$this->db->userLinks[ self::SECRETARY ] = 'participant-elder-3';
		try {
			foreach (
				array(
					0               => $phone( 'participant-elder-3' ),
					self::SECRETARY => array(
						'id'         => 'device-carl-admin',
						'wp_user_id' => self::SECRETARY,
						'mode'       => 'admin',
						'scopes'     => 'schedule:read',
					),
				) as $user => $row
			) {
				$this->signIn( $user );
				$device->setValue( null, $row );
				$this->db->devices[ $row['id'] ] = null;

				$bundle = Mobile::shepherding_calls( null, null, '1' );
				self::assertSame( array( $other['id'] ), $ids( $bundle ) );
				self::assertStringNotContainsString( 'About his wife', (string) wp_json_encode( $bundle ) );
				$offered = array_column( $bundle['households'], 'id' );
				self::assertNotContains( 'participant-elder-3', $offered );
				self::assertNotContains( 'participant-household-8', $offered );
				self::assertContains( 'participant-sister-11', $offered );

				$audit = count( $this->db->audit );
				foreach (
					array(
						// Changing one that visits her, also when it would no longer.
						array( 'id' => $wife['id'], 'rowVersion' => $wife['rowVersion'], 'notes' => 'Changed' ),
						array( 'id' => $wife['id'], 'rowVersion' => $wife['rowVersion'], 'householdParticipantIds' => array( 'participant-sister-11' ) ),
						array( 'id' => $together['id'], 'rowVersion' => $together['rowVersion'], 'visitDate' => '2027-01-23' ),
						// Adding one, and adding her to one he can see (also as older clients do).
						array( 'visitDate' => '2027-01-25', 'householdParticipantIds' => array( 'participant-household-8' ) ) + $visitors,
						array( 'id' => $other['id'], 'rowVersion' => $other['rowVersion'], 'householdParticipantIds' => array( 'participant-sister-11', 'participant-household-8' ) ),
						array( 'id' => $other['id'], 'rowVersion' => $other['rowVersion'], 'householdParticipantId' => 'participant-household-8' ),
					) as $save
				) {
					$this->assertOwnCallRefused( static fn(): array => Mobile::save_shepherding_call( $save ) );
				}
				self::assertCount( $audit, $this->db->audit, 'Nothing was written.' );
			}

			// Another elder keeps those calls, and sees none about his own family.
			$this->signIn( 0 );
			$device->setValue( null, $phone( 'participant-elder-1' ) );
			$this->db->devices['device-participant-elder-1'] = null;
			$bundle = Mobile::shepherding_calls( null, null, '1' );
			self::assertSame( array( $wife['id'] ), $ids( $bundle ) );
			self::assertSame( 'About his wife', $bundle['calls'][0]['notes'] );

			// Without a family record only his own calls are kept from him, as before.
			$this->db->familyMembers = array();
			$device->setValue( null, $phone( 'participant-elder-3' ) );
			$this->db->devices['device-participant-elder-3'] = null;
			self::assertCount( 3, $ids( Mobile::shepherding_calls( null, null, '1' ) ) );
		} finally {
			$device->setValue( null, null );
		}
	}

	public function test_departed_inactive_or_disconnected_elders_and_servants_are_refused(): void {
		$call   = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$this->signIn( 0 );
		$read  = static fn(): array => Mobile::shepherding_calls( null, null, '1' );
		$write = static fn(): array => Mobile::save_shepherding_call(
			array(
				'id'         => $call['id'],
				'rowVersion' => 1,
				'status'     => 'postponed',
			)
		);
		$phone = static fn( string $participant_id ): array => array(
			'id'                 => 'device-' . $participant_id,
			'wp_user_id'         => 0,
			'participant_id'     => $participant_id,
			'mode'               => 'participant',
			'scopes'             => 'session:self assignments:self',
			'access_expires_at'  => '2027-01-10T10:00:00Z',
			'refresh_expires_at' => '2027-02-10T10:00:00Z',
		);
		$elder  = $this->db->participants['participant-elder-3'];
		$groups = $this->db->groups;
		$cases  = array(
			'left yesterday'      => static function ( ShepherdingCallsTest $test ): void {
				$test->db()->participants['participant-elder-3']['leave_date'] = '2027-01-10';
			},
			'inactive'            => static function ( ShepherdingCallsTest $test ): void {
				$test->db()->participants['participant-elder-3']['active'] = 0;
			},
			'in an inactive group' => static function ( ShepherdingCallsTest $test ): void {
				$test->db()->groups[2]['active'] = 0;
			},
			'no longer an elder'  => static function ( ShepherdingCallsTest $test ): void {
				$test->db()->participants['participant-elder-3']['is_elder'] = 0;
			},
		);
		try {
			foreach ( $cases as $name => $change ) {
				$this->db->participants['participant-elder-3'] = $elder;
				$this->db->groups                              = $groups;
				$change( $this );
				$device->setValue( null, $phone( 'participant-elder-3' ) );
				$this->db->devices['device-participant-elder-3'] = null;
				foreach ( array( $read, $write ) as $operation ) {
					try {
						$operation();
						self::fail( $name . ': expected shepherding_forbidden' );
					} catch ( Domain_Error $error ) {
						self::assertSame( 'shepherding_forbidden', $error->error_code(), $name );
						self::assertSame( 403, $error->status(), $name );
					}
				}
			}
			$this->db->participants['participant-elder-3'] = $elder;
			$this->db->groups                              = $groups;

			// A ministerial servant may not change a call either.
			$device->setValue( null, $phone( 'participant-servant-2' ) );
			$this->db->devices['device-participant-servant-2'] = null;
			$this->assertDomainError( 'shepherding_forbidden', $write );

			// A phone disconnected while the request waited for the access lock.
			$device->setValue( null, $phone( 'participant-elder-3' ) );
			$this->db->devices['device-participant-elder-3'] = '2027-01-11 08:59:00';
			$this->assertDomainError( 'mobile_auth_failed', $read );
			$this->assertDomainError( 'mobile_auth_failed', $write );
			$this->signIn( self::COORDINATOR );
			self::assertSame( 1, Shepherding_Calls::bundle( null, null, '1' )['calls'][0]['rowVersion'], 'Nothing was changed.' );
		} finally {
			$device->setValue( null, null );
		}
	}

	public function test_an_elder_who_departs_or_stops_being_an_elder_while_waiting_for_the_lock_is_refused(): void {
		$call   = Shepherding_Calls::save(
			array(
				'visitDate'               => '2027-01-20',
				'householdParticipantIds' => array( 'participant-household-8' ),
				'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-servant-2' ),
			)
		);
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$this->signIn( 0 );
		$elder      = $this->db->participants['participant-elder-3'];
		$operations = array(
			'read'   => static fn(): array => Mobile::shepherding_calls( null, null, '1' ),
			'change' => static fn(): array => Mobile::save_shepherding_call(
				array(
					'id'         => $call['id'],
					'rowVersion' => 1,
					'status'     => 'postponed',
					'notes'      => 'Changed by a departed elder',
				)
			),
			'add'    => static fn(): array => Mobile::save_shepherding_call(
				array(
					'visitDate'               => '2027-01-27',
					'householdParticipantIds' => array( 'participant-household-8' ),
					'visitorParticipantIds'   => array( 'participant-elder-1', 'participant-elder-3' ),
				)
			),
		);
		$changes = array(
			'departed' => array( 'leave_date' => '2027-01-10' ),
			'no longer an elder' => array( 'is_elder' => 0 ),
		);
		try {
			foreach ( $changes as $name => $change ) {
				foreach ( $operations as $kind => $operation ) {
					$label                                         = $name . ' (' . $kind . ')';
					$this->db->participants['participant-elder-3'] = $elder;
					$device->setValue(
						null,
						array(
							'id'                 => 'device-carl',
							'wp_user_id'         => 0,
							'participant_id'     => 'participant-elder-3',
							'mode'               => 'participant',
							'scopes'             => 'session:self assignments:self',
							'access_expires_at'  => '2027-01-10T10:00:00Z',
							'refresh_expires_at' => '2027-02-10T10:00:00Z',
						)
					);
					$this->db->devices['device-carl'] = null;
					$tables                           = $this->db->tables;
					$audit                            = count( $this->db->audit );
					$flipped                          = false;
					// He was an active elder at the first check; the change
					// committed while this request waited for the access lock.
					$this->db->onLock = function () use ( $change, &$flipped ): void {
						$this->db->participants['participant-elder-3'] = $change + $this->db->participants['participant-elder-3'];
						$flipped = true;
					};
					try {
						$operation();
						self::fail( $label . ': expected shepherding_forbidden' );
					} catch ( Domain_Error $error ) {
						self::assertSame( 'shepherding_forbidden', $error->error_code(), $label . ': ' . $error->getMessage() );
						self::assertSame( 403, $error->status(), $label );
					}
					self::assertTrue( $flipped, $label . ': the change landed after the first check.' );
					self::assertSame( $tables, $this->db->tables, $label . ': nothing was written.' );
					self::assertCount( $audit, $this->db->audit, $label . ': nothing was audited.' );
				}
			}
		} finally {
			$this->db->onLock = null;
			$device->setValue( null, null );
		}
	}

	/** The fake database, for the test cases above. */
	public function db(): MeetingsWpdb {
		return $this->db;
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

	/**
	 * A save of a call that visits the elder: 409 shepherding_own_call with
	 * the server's message, never 403 (which clients read as access lost).
	 */
	private function assertOwnCallRefused( callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( 'shepherding_own_call', $error->error_code(), $error->getMessage() );
			self::assertSame( 409, $error->status() );
			self::assertSame( $this->fixture['errors']['shepherding_own_call'], $error->status() );
			self::assertSame( 'Another elder must arrange a call that visits you or your family.', $error->getMessage() );
			return;
		}
		self::fail( 'Expected shepherding_own_call' );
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
}
