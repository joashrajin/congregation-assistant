<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Controller;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb double for the privacy notice: the settings row that holds
 * it, the table of who has read it, and the few reads GET /me and the
 * WordPress screen make around them.
 */
final class PrivacyNoticeWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<string,array{group_id:int,first_name:string,last_name:string,active:int,leave_date:?string}> */
	public array $participants = array();
	/** @var array<int,string> Active group labels by id. */
	public array $groups = array();
	/** @var list<int> Group scope of the signed-in WordPress account. */
	public array $scopes = array();
	/** @var array<string,string> Settings rows: key => stored JSON. */
	public array $settings = array();
	/** @var list<array<string,mixed>> Rows of privacy_notice_reads. */
	public array $reads = array();
	/** @var list<array<string,mixed>> Rows of mobile_devices. */
	public array $devices = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> Every statement, in order. */
	public array $queries = array();
	/** A statement whose text contains this fails, as a database error would. */
	public ?string $failQuery = null;
	/** Runs once just before the next record is inserted: the person's other device getting there first. */
	public ?Closure $beforeInsert = null;
	public bool $deviceRevoked    = false;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'notice_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/** @return array{query:string,args:list<mixed>} */
	private function statement( string $token ): array {
		$statement       = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$this->queries[] = $statement['query'];
		return $statement;
	}

	private function fails( string $query ): bool {
		$this->last_error = '';
		if ( null !== $this->failQuery && str_contains( $query, $this->failQuery ) ) {
			$this->last_error = 'forced failure';
			return true;
		}
		return false;
	}

	public function get_var( string $token ): mixed {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( 'SELECT id FROM %i WHERE id = %s FOR UPDATE' === $query ) {
			return isset( $this->participants[ (string) $args[1] ] ) ? (string) $args[1] : null;
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ 'query' => $query ] = $this->statement( $token );
		if ( str_contains( $query, 'FROM %i og' ) ) {
			return array_map( 'strval', $this->scopes );
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL' ) ) {
			return array_map( 'strval', array_keys( $this->groups ) );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_contains( $query, 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array( 'revoked_at' => $this->deviceRevoked ? '2026-12-12 09:00:00' : null );
		}
		if ( str_contains( $query, 'SELECT id, first_name, last_name FROM %i WHERE id = %s' ) ) {
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array(
				'id'         => (string) $args[1],
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
			);
		}
		if ( str_contains( $query, 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1' ) ) {
			$key = (string) $args[1];
			return isset( $this->settings[ $key ] ) ? array(
				'setting_value' => $this->settings[ $key ],
				'is_encrypted'  => '0',
			) : null;
		}
		if ( str_contains( $query, 'FROM %i WHERE participant_id = %s AND revision = %d' ) ) {
			foreach ( $this->reads as $read ) {
				if ( $read['participant_id'] === $args[1] && (int) $read['revision'] === (int) $args[2] ) {
					return array(
						'id'              => $read['id'],
						'acknowledged_at' => $read['acknowledged_at'],
					);
				}
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_contains( $query, 'WHERE revoked_at IS NULL AND participant_id IN (' ) ) {
			$ids  = array_map( 'strval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $this->devices as $device ) {
				if (
					! empty( $device['revoked_at'] )
					|| ! in_array( (string) ( $device['participant_id'] ?? '' ), $ids, true )
				) {
					continue;
				}
				$rows[] = $device;
			}
			usort(
				$rows,
				static fn ( array $a, array $b ): int => array( (string) ( $b['last_seen_at'] ?? '' ), (string) ( $b['created_at'] ?? '' ), (string) ( $b['id'] ?? '' ) )
					<=> array( (string) ( $a['last_seen_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ), (string) ( $a['id'] ?? '' ) )
			);
			return $rows;
		}
		if ( ! str_contains( $query, 'LEFT JOIN %i r ON r.participant_id = p.id AND r.revision = %d' ) ) {
			return array();
		}
		$revision = (int) $args[3];
		$today    = (string) $args[ count( $args ) - 2 ];
		$groups   = array_map( 'intval', array_slice( $args, 4, -2 ) );
		$rows     = array();
		foreach ( $this->participants as $id => $person ) {
			if ( 1 !== $person['active'] || ! in_array( $person['group_id'], $groups, true ) || ( null !== $person['leave_date'] && $person['leave_date'] < $today ) ) {
				continue;
			}
			$read = null;
			foreach ( $this->reads as $candidate ) {
				if ( $candidate['participant_id'] === $id && (int) $candidate['revision'] === $revision ) {
					$read = $candidate;
				}
			}
			$rows[] = array(
				'id'              => $id,
				'group_id'        => (string) $person['group_id'],
				'first_name'      => $person['first_name'],
				'last_name'       => $person['last_name'],
				'group_label'     => $this->groups[ $person['group_id'] ] ?? null,
				'acknowledged_at' => $read['acknowledged_at'] ?? null,
				'platform'        => $read['platform'] ?? null,
			);
		}
		usort( $rows, static fn ( array $a, array $b ): int => array( $a['last_name'], $a['first_name'] ) <=> array( $b['last_name'], $b['first_name'] ) );
		return $rows;
	}

	public function query( string $token ): int|false {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return false;
		}
		if ( str_contains( $query, 'INSERT INTO %i (setting_key,setting_value' ) ) {
			// wpdb refuses a raw query on this table unless it is all ASCII.
			if ( 1 !== preg_match( '/\A[\x00-\x7F]*\z/', (string) $args[2] ) ) {
				$this->last_error = 'Could not perform query because it contains invalid data.';
				return false;
			}
			$this->settings[ (string) $args[1] ] = (string) $args[2];
			return 1;
		}
		if ( 'DELETE FROM %i WHERE participant_id = %s' === $query && str_ends_with( (string) $args[0], 'clm_privacy_notice_reads' ) ) {
			$before      = count( $this->reads );
			$this->reads = array_values( array_filter( $this->reads, static fn ( array $read ): bool => $read['participant_id'] !== $args[1] ) );
			return $before - count( $this->reads );
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		$this->last_error = '';
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audits[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_privacy_notice_reads' ) ) {
			$this->queries[] = 'INSERT privacy_notice_reads';
			if ( null !== $this->failQuery && str_contains( 'INSERT privacy_notice_reads', $this->failQuery ) ) {
				$this->last_error = 'forced failure';
				return false;
			}
			if ( null !== $this->beforeInsert ) {
				$hook               = $this->beforeInsert;
				$this->beforeInsert = null;
				$hook( $this );
			}
			foreach ( $this->reads as $read ) {
				if ( $read['participant_id'] === $data['participant_id'] && (int) $read['revision'] === (int) $data['revision'] ) {
					$this->last_error = "Duplicate entry for key 'uniq_participant_revision'";
					return false;
				}
			}
			$this->reads[] = $data;
			return 1;
		}
		return 1;
	}
}

final class PrivacyNoticeTest extends TestCase {
	private const SECRETARY   = 991301;
	private const OVERSEER    = 991302;
	private const COORDINATOR = 991303;

	private PrivacyNoticeWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	/** @var array<int,list<int>> */
	private array $originalAccessCache = array();
	private string $person;

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_session_token', 'clm_test_auth_cookie_user_id', 'clm_test_invalid_session_tokens', 'clm_test_user_meta', 'clm_test_options', 'clm_test_now', 'clm_test_actions', 'current_user' ) as $key ) {
			$this->originalGlobals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$cache                     = new ReflectionProperty( Access::class, 'group_cache' );
		$this->originalAccessCache = $cache->getValue();
		$cache->setValue( null, array() );
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-privacy-notice-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
		$this->person  = (string) $this->fixture['mePending']['participant']['participantId'];

		$this->db               = new PrivacyNoticeWpdb();
		$this->db->groups       = array(
			1 => 'Group 1',
			2 => 'Group 2',
		);
		$this->db->participants = array(
			$this->person => $this->participant( 1, 'Jordan', 'Ellis' ),
			'p-amahle'    => $this->participant( 1, 'Amahle', 'Khumalo' ),
			'p-ben'       => $this->participant( 2, 'Ben', 'Naidoo' ),
			'p-left'      => $this->participant( 1, 'Lena', 'Past', 1, '2026-11-30' ),
			'p-inactive'  => $this->participant( 2, 'Ivan', 'Quiet', 0 ),
		);
		$GLOBALS['wpdb']                            = $this->db;
		$GLOBALS['clm_test_now']                    = '2026-12-12 08:30:00';
		$GLOBALS['clm_test_ssl']                    = true;
		$GLOBALS['clm_test_session_token']          = 'privacy-notice-session';
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_user_meta']              = array();
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]   = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults() );
		$GLOBALS['clm_test_users'][ self::OVERSEER ]    = $this->account( self::OVERSEER, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults() );
		$GLOBALS['clm_test_users'][ self::COORDINATOR ] = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults() );
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
	}

	protected function tearDown(): void {
		foreach ( $this->originalGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->originalAccessCache );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Special_Assignments::clear_cache();
	}

	// ---- the contract ----------------------------------------------------------------

	public function test_the_fixture_states_the_limits_and_default_the_server_uses(): void {
		self::assertSame( Privacy_Notice::TEXT_MAX_LENGTH, $this->fixture['limits']['textMaxLength'] );
		self::assertSame( Privacy_Notice::BUTTON_LABEL_MAX_LENGTH, $this->fixture['limits']['buttonLabelMaxLength'] );
		self::assertSame( 1, $this->fixture['limits']['revisionMin'] );
		self::assertSame( Privacy_Notice::REVISION_MAX, $this->fixture['limits']['revisionMax'] );
		self::assertSame( Privacy_Notice::DEFAULT_BUTTON_LABEL, $this->fixture['defaultButtonLabel'] );
		self::assertSame( array( 'method' => 'GET', 'path' => '/clm-mobile/v1/me' ), $this->fixture['routes']['me'] );
		self::assertSame( array( 'method' => 'POST', 'path' => '/clm-mobile/v1/privacy-notice/acknowledgement' ), $this->fixture['routes']['acknowledge'] );
	}

	public function test_the_route_reuses_the_scopes_of_me_and_adds_none(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame(
			1,
			preg_match( "#self::mobile_route\\(\\s*'/privacy-notice/acknowledgement',\\s*'POST',\\s*array\\( 'schedule:read', 'session:self' \\),#", $routes ),
			'Every connected device holds schedule:read or session:self, as for GET /me.'
		);
		self::assertStringContainsString( "Mobile::acknowledge_privacy_notice( Controller::body( \$request, array( 'revision' ), 256 ) )", $routes );
		self::assertStringContainsString( "self::mobile_route( '/me', 'GET', array( 'schedule:read', 'session:self' ),", $routes );

		// A new scope would disconnect every app already installed.
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z:-]+)'/", $mobile . $routes, $scopes );
		foreach ( array_unique( $scopes[1] ) as $scope ) {
			self::assertStringNotContainsString( 'privacy', $scope );
			self::assertStringNotContainsString( 'notice', $scope );
		}
	}

	// ---- GET /me ---------------------------------------------------------------------

	public function test_me_carries_the_pending_notice_exactly_as_the_fixture(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$me = Mobile::me();
		foreach ( $this->fixture['mePending'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertSame( array( 'revision', 'text', 'buttonLabel' ), array_keys( $me['privacyNotice'] ) );
		self::assertIsInt( $me['privacyNotice']['revision'] );
	}

	public function test_me_leaves_the_notice_out_once_the_person_has_read_it(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] );
		$me = Mobile::me();
		self::assertArrayNotHasKey( 'privacyNotice', $me, 'Absent, never null.' );
		foreach ( $this->fixture['meAcknowledged'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertArrayNotHasKey( 'privacyNotice', $this->fixture['meAcknowledged'] );

		// Once for all their devices: the web app is not asked again.
		$this->usePublisherDevice( 'web-device', 'web', 'session:self assignments:self' );
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me() );

		// A new revision asks again; the earlier record stays as history.
		$this->storeNotice( array( 'revision' => 4 ) );
		self::assertSame( 4, Mobile::me()['privacyNotice']['revision'] );
		self::assertCount( 1, $this->db->reads );
	}

	public function test_me_leaves_the_notice_out_while_it_is_off_or_was_never_written(): void {
		$this->usePublisherDevice();
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me(), 'No notice has ever been saved.' );

		$this->storeNotice( array( 'enabled' => false ) );
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me(), 'Switched off.' );

		$this->storeNotice( array( 'text' => '' ) );
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me(), 'Nothing to show.' );
	}

	public function test_me_leaves_the_notice_out_on_a_device_with_no_person(): void {
		$this->storeFixtureNotice();
		$this->useAdminDevice( null );
		$me = Mobile::me();
		self::assertArrayNotHasKey( 'privacyNotice', $me );
		self::assertNull( $me['participant']['participantId'] );

		// An administrator device linked to a publisher is asked like any other.
		$this->useAdminDevice( $this->person );
		self::assertSame( $this->fixture['mePending']['privacyNotice'], Mobile::me()['privacyNotice'] );
	}

	public function test_me_still_answers_when_the_notice_cannot_be_read(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$logged = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $area, string $detail ) use ( &$logged ): void {
				$logged[] = array( $area, $detail );
			},
			10,
			2
		);
		foreach ( array( 'setting_key = %s LIMIT 1', 'WHERE participant_id = %s AND revision = %d' ) as $unreadable ) {
			$this->db->failQuery = $unreadable;
			$me                  = Mobile::me();
			self::assertArrayNotHasKey( 'privacyNotice', $me, $unreadable );
			self::assertSame( $this->fixture['mePending']['deviceId'], $me['deviceId'] );
		}
		self::assertContains( array( 'mobile_me', 'privacy_notice_unreadable' ), $logged );

		// A row that is not a notice is left out too.
		$this->db->failQuery                                 = null;
		$this->db->settings[ Privacy_Notice::SETTING_KEY ] = '{"enabled":true,"text":"Hello","buttonLabel":"","revision":"3"}';
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me() );
	}

	// ---- POST /privacy-notice/acknowledgement ----------------------------------------

	public function test_reading_the_notice_is_recorded_once_for_the_person(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$answer = Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] );
		self::assertSame( $this->fixture['acknowledged'], $answer );

		self::assertCount( 1, $this->db->reads );
		$read = $this->db->reads[0];
		self::assertSame( array( 'id', 'participant_id', 'revision', 'text_hash', 'acknowledged_at', 'device_id', 'platform' ), array_keys( $read ), 'No free text is stored.' );
		self::assertSame( $this->person, $read['participant_id'] );
		self::assertSame( 3, $read['revision'] );
		self::assertSame( hash( 'sha256', $this->fixture['mePending']['privacyNotice']['text'] ), $read['text_hash'] );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $read['acknowledged_at'], 'UTC, in database format.' );
		self::assertSame( $this->fixture['mePending']['deviceId'], $read['device_id'] );
		self::assertSame( 'android', $read['platform'] );

		$audits = $this->auditsNamed( 'privacy_notice.read' );
		self::assertCount( 1, $audits );
		self::assertSame( 'privacy_notice', $audits[0]['object_type'] );
		self::assertSame( $this->person, $audits[0]['object_id'] );
		self::assertSame(
			array(
				'revision' => 3,
				'deviceId' => $this->fixture['mePending']['deviceId'],
			),
			json_decode( (string) $audits[0]['metadata'], true )
		);

		// Sending it again, from this device or another of theirs, changes nothing.
		self::assertSame( $this->fixture['acknowledged'], Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );
		$this->usePublisherDevice( 'web-device', 'web', 'session:self assignments:self' );
		self::assertSame( $this->fixture['acknowledged'], Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );
		self::assertCount( 1, $this->db->reads );
		self::assertCount( 1, $this->auditsNamed( 'privacy_notice.read' ) );
	}

	public function test_two_devices_of_one_person_at_once_leave_one_record(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$person                 = $this->person;
		$this->db->beforeInsert = static function ( PrivacyNoticeWpdb $db ) use ( $person ): void {
			$db->reads[] = array(
				'id'              => 'other-device-row',
				'participant_id'  => $person,
				'revision'        => 3,
				'text_hash'       => str_repeat( 'a', 64 ),
				'acknowledged_at' => '2026-12-12 08:29:59',
				'device_id'       => 'web-device',
				'platform'        => 'web',
			);
		};
		self::assertSame( $this->fixture['acknowledged'], Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );
		self::assertCount( 1, $this->db->reads );
		self::assertSame( 'other-device-row', $this->db->reads[0]['id'] );

		// The person's row is locked before the record is looked for, under the access lock.
		$lock   = array_search( 'SELECT id FROM %i WHERE id = %s FOR UPDATE', $this->db->queries, true );
		$insert = array_search( 'INSERT privacy_notice_reads', $this->db->queries, true );
		self::assertIsInt( $lock );
		self::assertIsInt( $insert );
		self::assertLessThan( $insert, $lock );
		self::assertStringContainsString( 'UNIQUE KEY uniq_participant_revision (participant_id,revision)', (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ) );
	}

	public function test_a_notice_that_changed_or_is_off_answers_the_fixture_s_409(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$stale = array( 'revision' => 2 );
		$this->assertRefusedLikeFixture( 'changedRefusal', static fn () => Mobile::acknowledge_privacy_notice( $stale ) );
		$newer = array( 'revision' => 4 );
		$this->assertRefusedLikeFixture( 'changedRefusal', static fn () => Mobile::acknowledge_privacy_notice( $newer ) );

		$this->storeNotice( array( 'enabled' => false ) );
		$this->assertRefusedLikeFixture( 'changedRefusal', fn () => Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );

		unset( $this->db->settings[ Privacy_Notice::SETTING_KEY ] );
		$this->assertRefusedLikeFixture( 'changedRefusal', fn () => Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );

		self::assertSame( array(), $this->db->reads );
		self::assertSame( array(), $this->auditsNamed( 'privacy_notice.read' ) );
	}

	public function test_a_device_with_no_person_answers_the_fixture_s_403(): void {
		$this->storeFixtureNotice();
		$this->useAdminDevice( null );
		$this->assertRefusedLikeFixture( 'noPersonRefusal', fn () => Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );

		// A person deleted since the device signed the request has no row to lock.
		$this->usePublisherDevice();
		unset( $this->db->participants[ $this->person ] );
		$this->assertRefusedLikeFixture( 'noPersonRefusal', fn () => Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );
		self::assertSame( array(), $this->db->reads );
	}

	public function test_the_body_is_exactly_one_whole_number(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		foreach (
			array(
				'missing'    => array(),
				'text'       => array( 'revision' => '3' ),
				'fraction'   => array( 'revision' => 3.0 ),
				'zero'       => array( 'revision' => 0 ),
				'too large'  => array( 'revision' => 1000000 ),
				'extra key'  => array( 'revision' => 3, 'text' => 'x' ),
				'null'       => array( 'revision' => null ),
			) as $case => $body
		) {
			try {
				Mobile::acknowledge_privacy_notice( $body );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
				self::assertSame( 'invalid_request', $error->error_code(), $case );
			}
		}
		self::assertSame( array(), $this->db->reads );
	}

	public function test_a_disconnected_device_and_a_failed_write_record_nothing(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		$this->db->deviceRevoked = true;
		try {
			Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] );
			self::fail( 'A disconnected device must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 401, $error->status() );
		}
		$this->db->deviceRevoked = false;
		$this->db->failQuery     = 'INSERT privacy_notice_reads';
		$answer                  = Controller::run( fn () => Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] ) );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 'clm_internal_error', $answer->get_error_code() );
		self::assertSame( array(), $this->db->reads );
		self::assertSame( array(), $this->auditsNamed( 'privacy_notice.read' ) );
	}

	// ---- saving the notice in WordPress ----------------------------------------------

	public function test_the_revision_starts_at_one_and_only_ask_again_raises_it(): void {
		$saved = Privacy_Notice::save( $this->input( array( 'text' => '', 'enabled' => false ) ) );
		self::assertSame( 0, $saved['notice']['revision'], 'Nothing to read yet.' );

		$saved = Privacy_Notice::save( $this->input( array( 'text' => 'How we use your information.' ) ) );
		self::assertSame( 1, $saved['notice']['revision'], 'The first notice with text is revision 1.' );

		$saved = Privacy_Notice::save( $this->input( array( 'text' => 'How we use your informaton, corrected.' ) ) );
		self::assertSame( 1, $saved['notice']['revision'], 'A correction does not ask everyone again.' );
		self::assertSame( 'How we use your informaton, corrected.', $saved['notice']['text'] );

		$saved = Privacy_Notice::save( $this->input( array( 'text' => 'Something new.', 'askAgain' => true ) ) );
		self::assertSame( 2, $saved['notice']['revision'] );

		$saved = Privacy_Notice::save( $this->input( array( 'text' => 'Something new.', 'enabled' => false ) ) );
		self::assertSame( 2, $saved['notice']['revision'], 'Switching it off keeps the revision.' );
		self::assertFalse( $saved['notice']['enabled'] );

		// askAgain may be left out, and counts as false.
		$body = $this->input( array( 'text' => 'Something new.' ) );
		unset( $body['askAgain'] );
		self::assertSame( 2, Privacy_Notice::save( $body )['notice']['revision'] );
	}

	public function test_the_first_save_with_ask_again_is_still_revision_one(): void {
		$saved = Privacy_Notice::save( $this->input( array( 'askAgain' => true ) ) );
		self::assertSame( 1, $saved['notice']['revision'] );
	}

	public function test_a_notice_needs_text_before_it_is_switched_on_or_sent_again(): void {
		foreach (
			array(
				'on with no text'        => array( 'text' => '', 'enabled' => true ),
				'on with only spaces'    => array( 'text' => " \n\t ", 'enabled' => true ),
				'ask again with no text' => array( 'text' => '', 'enabled' => false, 'askAgain' => true ),
			) as $case => $change
		) {
			try {
				Privacy_Notice::save( $this->input( $change ) );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
				self::assertSame( 'privacy_notice_text_required', $error->error_code(), $case );
			}
		}
		self::assertSame( array(), $this->db->settings );
		self::assertSame( array(), $this->db->audits );
	}

	public function test_text_and_label_are_plain_bounded_and_stored_as_ascii_json(): void {
		$saved = Privacy_Notice::save(
			$this->input(
				array(
					'text'        => "  Line one — with a dash\r\nLine <b>two</b>\rLine\tthree \u{200E}\u{1F64F}  ",
					'buttonLabel' => '  ',
				)
			)
		);
		// Plain text: nothing is removed for looking like markup (the apps never show it as HTML).
		self::assertSame( "Line one — with a dash\nLine <b>two</b>\nLine three \u{1F64F}", $saved['notice']['text'] );
		self::assertSame( Privacy_Notice::DEFAULT_BUTTON_LABEL, $saved['notice']['buttonLabel'], 'An empty label falls back to the default.' );
		$stored = $this->db->settings[ Privacy_Notice::SETTING_KEY ];
		self::assertMatchesRegularExpression( '/\A[\x00-\x7F]*\z/', $stored, 'wpdb refuses other characters in a raw settings write.' );
		self::assertSame( $saved['notice'], json_decode( $stored, true, 8, JSON_THROW_ON_ERROR ) );

		// The limits are the contract's, measured the way the apps measure them.
		$longest = str_repeat( 'a', 6000 );
		self::assertSame( $longest, Privacy_Notice::save( $this->input( array( 'text' => $longest ) ) )['notice']['text'] );
		foreach (
			array(
				'text one too long'       => array( 'text' => $longest . 'a' ),
				'emoji count as two'      => array( 'text' => str_repeat( "\u{1F64F}", 3001 ) ),
				'label one too long'      => array( 'buttonLabel' => str_repeat( 'b', 41 ) ),
				'label emoji count as two' => array( 'buttonLabel' => str_repeat( "\u{1F64F}", 21 ) ),
				'text is not text'        => array( 'text' => array( 'x' ) ),
				'enabled is not a tick'   => array( 'enabled' => 'yes' ),
			) as $case => $change
		) {
			try {
				Privacy_Notice::save( $this->input( $change ) );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
			}
		}
		self::assertSame( str_repeat( 'b', 40 ), Privacy_Notice::save( $this->input( array( 'buttonLabel' => str_repeat( 'b', 40 ) ) ) )['notice']['buttonLabel'] );
	}

	public function test_the_notice_is_stored_as_the_secretary_typed_it(): void {
		// The WordPress sanitizers would drop the address, turn "<16" into "&lt;16" and
		// delete "%20", all without an error. The apps show plain text, so it all stays.
		$typed = "To ask what we hold, write to the secretary <secretary@example.org>.\nChildren <16 need a parent & 100% care.\nhttps://example.org/privacy%20policy?a=1&b=2 <script>x</script> &lt; &amp;";
		$saved = Privacy_Notice::save( $this->input( array( 'text' => $typed, 'buttonLabel' => 'Read <3 & 100%20' ) ) );
		self::assertSame( $typed, $saved['notice']['text'] );
		self::assertSame( 'Read <3 & 100%20', $saved['notice']['buttonLabel'] );

		// The device is sent the same text, and the record's hash is of that text.
		$this->usePublisherDevice();
		self::assertSame( $typed, Mobile::me()['privacyNotice']['text'] );
		Mobile::acknowledge_privacy_notice( array( 'revision' => 1 ) );
		self::assertSame( hash( 'sha256', $typed ), $this->db->reads[0]['text_hash'] );

		// A one-line label: line breaks and runs of spaces become one space.
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		self::assertSame( 'I have read it', Privacy_Notice::save( $this->input( array( 'buttonLabel' => "I have\r\nread \t it" ) ) )['notice']['buttonLabel'] );

		foreach (
			array(
				'text that is not valid UTF-8'  => array( 'text' => "Broken \xC3\x28 text" ),
				'label that is not valid UTF-8' => array( 'buttonLabel' => "Read \xFF" ),
				'a number for the text'         => array( 'text' => 12 ),
				'a number for the label'        => array( 'buttonLabel' => 12 ),
			) as $case => $change
		) {
			try {
				Privacy_Notice::save( $this->input( $change ) );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
			}
		}
	}

	public function test_white_space_the_apps_trim_never_makes_a_notice_no_device_shows(): void {
		// JavaScript's trim() and Kotlin's isBlank() count these as white space; PHP's trim() does not.
		$spaces = "\u{00A0}\u{3000}\u{2003}\u{202F}\u{FEFF}";
		foreach (
			array(
				'on with only no-break spaces'        => array( 'text' => $spaces, 'enabled' => true ),
				'ask again with only no-break spaces' => array( 'text' => $spaces, 'enabled' => false, 'askAgain' => true ),
			) as $case => $change
		) {
			try {
				Privacy_Notice::save( $this->input( $change ) );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'privacy_notice_text_required', $error->error_code(), $case );
			}
		}
		$saved = Privacy_Notice::save( $this->input( array( 'text' => $spaces . "Kept\u{00A0}inside" . $spaces, 'buttonLabel' => $spaces ) ) );
		self::assertSame( "Kept\u{00A0}inside", $saved['notice']['text'] );
		self::assertSame( Privacy_Notice::DEFAULT_BUTTON_LABEL, $saved['notice']['buttonLabel'], 'A label of only no-break spaces is an empty label.' );
		self::assertSame( 'Read it', Privacy_Notice::save( $this->input( array( 'buttonLabel' => "\u{00A0}Read\u{3000}it\u{00A0}" ) ) )['notice']['buttonLabel'] );
	}

	public function test_text_written_after_the_notice_was_emptied_is_a_new_revision(): void {
		Privacy_Notice::save( $this->input( array( 'text' => 'The first notice.' ) ) );
		$this->usePublisherDevice();
		Mobile::acknowledge_privacy_notice( array( 'revision' => 1 ) );
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me() );

		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		$emptied = Privacy_Notice::save( $this->input( array( 'text' => '', 'enabled' => false ) ) );
		self::assertSame( 1, $emptied['notice']['revision'], 'Emptying it keeps the revision.' );

		// A different notice months later, without "ask again": the old records must not hide it.
		$rewritten = Privacy_Notice::save( $this->input( array( 'text' => 'A different notice.' ) ) );
		self::assertSame( 2, $rewritten['notice']['revision'] );
		self::assertSame( 0, $rewritten['counts']['read'] );
		$this->usePublisherDevice();
		self::assertSame( 2, Mobile::me()['privacyNotice']['revision'] );
		self::assertSame( 'A different notice.', Mobile::me()['privacyNotice']['text'] );

		// With "ask again" as well it still goes up by one, not two.
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		Privacy_Notice::save( $this->input( array( 'text' => '', 'enabled' => false ) ) );
		self::assertSame( 3, Privacy_Notice::save( $this->input( array( 'text' => 'A third notice.', 'askAgain' => true ) ) )['notice']['revision'] );
	}

	public function test_a_save_from_a_page_opened_before_the_revision_moved_on_is_refused(): void {
		$opened = Privacy_Notice::save( $this->input( array( 'text' => 'The notice.', 'expectedRevision' => 0 ) ) )['notice']['revision'];
		self::assertSame( 1, $opened );
		// The Coordinator sends new wording out again; the Secretary's page still holds revision 1.
		$this->signIn( self::COORDINATOR, array( 1, 2 ) );
		$newer = array( 'text' => 'New wording.', 'askAgain' => true, 'expectedRevision' => 1 );
		self::assertSame( 2, Privacy_Notice::save( $this->input( $newer ) )['notice']['revision'] );
		$stored = $this->db->settings[ Privacy_Notice::SETTING_KEY ];
		$audits = count( $this->db->audits );

		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		foreach (
			array(
				'the stale page'                    => array( 'text' => 'The notice.', 'expectedRevision' => 1 ),
				'the same request sent a second time' => $newer,
			) as $case => $change
		) {
			try {
				Privacy_Notice::save( $this->input( $change ) );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status(), $case );
				self::assertSame( 'privacy_notice_out_of_date', $error->error_code(), $case );
			}
		}
		self::assertSame( $stored, $this->db->settings[ Privacy_Notice::SETTING_KEY ], 'Nothing was overwritten, and the revision did not go up twice.' );
		self::assertCount( $audits, $this->db->audits );

		// From the reloaded page it saves.
		self::assertSame( 'The notice.', Privacy_Notice::save( $this->input( array( 'text' => 'The notice.', 'expectedRevision' => 2 ) ) )['notice']['text'] );
		foreach ( array( '2', 2.0, -1, 1000000, null ) as $bad ) {
			try {
				Privacy_Notice::save( $this->input( array( 'expectedRevision' => $bad ) ) );
				self::fail( 'expectedRevision must be a whole number in range.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}

		// The route lets the key through, and the WordPress page always sends it.
		self::assertStringContainsString( "array( 'enabled', 'text', 'buttonLabel', 'askAgain', 'expectedRevision' )", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ) );
		self::assertStringContainsString( 'expectedRevision: revision', (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' ) );
	}

	public function test_the_record_names_the_text_wordpress_held_when_the_button_was_pressed(): void {
		// The phone loaded revision 1 with a typo; the Secretary corrects it without asking
		// again, so the revision stays; the phone then confirms the revision it was shown.
		Privacy_Notice::save( $this->input( array( 'text' => 'How we use your informaton.' ) ) );
		$this->usePublisherDevice();
		$shown = Mobile::me()['privacyNotice'];
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		Privacy_Notice::save( $this->input( array( 'text' => 'How we use your information.' ) ) );
		$this->usePublisherDevice();
		Mobile::acknowledge_privacy_notice( array( 'revision' => $shown['revision'] ) );
		self::assertSame( hash( 'sha256', 'How we use your information.' ), $this->db->reads[0]['text_hash'] );
		self::assertNotSame( hash( 'sha256', $shown['text'] ), $this->db->reads[0]['text_hash'] );

		// So nothing may claim the hash is of the text on that screen.
		$root = dirname( __DIR__ );
		foreach (
			array(
				$root . '/docs/PRIVACY-SECURITY.md',
				$root . '/docs/MOBILE-API.md',
				$root . '/src/Installer.php',
				$root . '/includes/Domain/Privacy_Notice.php',
				dirname( __DIR__, 3 ) . '/docs/WORDPRESS-ARCHITECTURE.md',
			) as $file
		) {
			$source = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $file ) );
			self::assertDoesNotMatchRegularExpression( '/(?:hash|SHA-256) of the (?:notice )?text (?:as it was )?shown/i', $source, $file );
		}
		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PRIVACY-SECURITY.md' ) );
		self::assertStringContainsString( 'its record carries the hash of the corrected text, not of the wording on that screen', $security );
		// The lengths: the server counts UTF-16 units, the apps code points.
		$api = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/MOBILE-API.md' ) );
		self::assertStringContainsString( 'The apps count code points (an emoji counts as one)', $api );
		self::assertStringNotContainsString( 'the way the apps count them', $api );
	}

	public function test_the_review_demo_site_seed_switches_the_notice_off_again(): void {
		$seed  = (string) file_get_contents( dirname( __DIR__ ) . '/bin/wp-demo-site-seed.php' );
		$start = (int) strpos( $seed, '$notice_switched_off = false;' );
		self::assertGreaterThan( 0, $start );
		$block = substr( $seed, $start, (int) strpos( $seed, '// The Kingdom Hall is shared' ) - $start );
		self::assertStringContainsString( 'class_exists( Privacy_Notice::class )', $block, 'The demo site may still run an older plugin.' );
		self::assertStringContainsString( "if ( true === \$notice_now['enabled'] )", $block );
		self::assertMatchesRegularExpression( "/Privacy_Notice::save\(\s*array\(\s*'enabled'\s*=> false,\s*'text'\s*=> \\\$notice_now\['text'\],\s*'buttonLabel'\s*=> \\\$notice_now\['buttonLabel'\],\s*'askAgain'\s*=> false,/", $block );

		// What that call does: off, with the text, the revision and the records kept.
		$this->storeFixtureNotice();
		$this->db->reads[] = array( 'participant_id' => $this->person, 'revision' => 3, 'acknowledged_at' => '2026-12-01 10:00:00', 'platform' => 'android' );
		$now               = Privacy_Notice::console()['notice'];
		$after             = Privacy_Notice::save(
			array(
				'enabled'          => false,
				'text'             => $now['text'],
				'buttonLabel'      => $now['buttonLabel'],
				'askAgain'         => false,
				'expectedRevision' => $now['revision'],
			)
		);
		self::assertSame( array( 'enabled' => false ) + $now, $after['notice'] );
		self::assertCount( 1, $this->db->reads );
		$this->db->participants['p-new'] = $this->participant( 1, 'Next', 'Reviewer' );
		$this->person                    = 'p-new';
		$this->usePublisherDevice();
		self::assertArrayNotHasKey( 'privacyNotice', Mobile::me(), 'The next reviewer is not met by the notice.' );
	}

	public function test_every_save_is_audited_without_the_text(): void {
		Privacy_Notice::save( $this->input( array( 'text' => 'Private wording.' ) ) );
		Privacy_Notice::save( $this->input( array( 'text' => 'Private wording.', 'enabled' => false, 'askAgain' => true ) ) );
		$audits = $this->auditsNamed( 'privacy_notice.update' );
		self::assertCount( 2, $audits );
		self::assertSame( array( 'revision' => 1, 'status' => 'on' ), json_decode( (string) $audits[0]['metadata'], true ) );
		self::assertSame( array( 'revision' => 2, 'status' => 'off' ), json_decode( (string) $audits[1]['metadata'], true ) );
		self::assertSame( self::SECRETARY, $audits[0]['actor_user_id'] );
		self::assertSame( 'global', $audits[0]['object_id'] );
		self::assertStringNotContainsString( 'Private wording', (string) json_encode( $audits ) );

		// The audit allowlist drops unknown keys silently, so pin the ones used.
		$allowed = ( new ReflectionClass( Audit::class ) )->getConstant( 'ALLOWED_METADATA' );
		foreach ( array( 'revision', 'status', 'deviceId' ) as $key ) {
			self::assertContains( $key, $allowed );
		}
		self::assertNotContains( 'version', $allowed );
	}

	// ---- who may manage it -----------------------------------------------------------

	public function test_the_secretary_and_the_coordinator_hold_the_capability_and_other_roles_do_not(): void {
		self::assertSame( Capabilities::MANAGE_GROUP_MEMBERS, Privacy_Notice::CAPABILITY, 'An existing capability: no new one was added.' );
		self::assertContains( Privacy_Notice::CAPABILITY, Capabilities::secretary_defaults() );
		self::assertContains( Privacy_Notice::CAPABILITY, Capabilities::coordinator_defaults() );
		self::assertNotContains( Privacy_Notice::CAPABILITY, Capabilities::overseer_defaults() );
		self::assertNotContains( Privacy_Notice::CAPABILITY, Capabilities::service_overseer_defaults() );
		self::assertNotContains( Capabilities::MANAGE_SECURITY, Capabilities::secretary_defaults(), 'Why the notice is not part of Settings & Privacy.' );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/privacy-notice', 'GET', Privacy_Notice::CAPABILITY,", $routes );
		self::assertStringContainsString( "self::route( '/privacy-notice', 'PUT', Privacy_Notice::CAPABILITY,", $routes );
		self::assertStringContainsString( "Controller::body( \$r, array( 'enabled', 'text', 'buttonLabel', 'askAgain', 'expectedRevision' ), 32768 )", $routes );

		$modules = ( new ReflectionClass( \CLM\OverseerSuite\Admin::class ) )->getConstant( 'MODULES' );
		self::assertSame(
			array(
				'title'      => 'Privacy Notice',
				'capability' => 'clm_manage_group_members',
			),
			$modules['privacy-notice']
		);
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "'privacy-notice': renderPrivacyNotice", $admin );
	}

	public function test_the_coordinator_saves_and_a_group_overseer_cannot_read_or_save(): void {
		$this->signIn( self::COORDINATOR, array( 1, 2 ) );
		self::assertSame( 1, Privacy_Notice::save( $this->input() )['notice']['revision'] );

		$this->signIn( self::OVERSEER, array( 1 ) );
		$before = $this->db->settings;
		foreach (
			array(
				'read' => static fn () => Privacy_Notice::console(),
				'save' => fn () => Privacy_Notice::save( $this->input( array( 'text' => 'Changed by someone else.' ) ) ),
			) as $case => $call
		) {
			try {
				$call();
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status(), $case );
				self::assertSame( 'forbidden', $error->error_code(), $case );
			}
		}
		self::assertSame( $before, $this->db->settings );
	}

	public function test_saving_needs_every_group_and_the_browser_login(): void {
		// A Secretary who looks after one of two groups reads their group but cannot change the congregation's notice.
		$this->signIn( self::SECRETARY, array( 1 ) );
		$screen = Privacy_Notice::console();
		self::assertFalse( $screen['canSave'] );
		try {
			Privacy_Notice::save( $this->input() );
			self::fail( 'A congregation-wide notice needs every group.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'congregation_scope_required', $error->error_code() );
		}
		self::assertSame( array(), $this->db->settings );

		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		self::assertTrue( Privacy_Notice::console()['canSave'] );
		$GLOBALS['clm_test_session_token'] = '';
		foreach ( array( static fn () => Privacy_Notice::console(), fn () => Privacy_Notice::save( $this->input() ) ) as $call ) {
			try {
				$call();
				self::fail( 'The browser login is required.' );
			} catch ( Sensitive_Domain_Error ) {
				self::assertSame( array(), $this->db->settings );
			}
		}
	}

	// ---- the WordPress list ----------------------------------------------------------

	public function test_the_list_shows_current_publishers_of_the_viewer_s_groups_with_counts(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] );
		$this->signIn( self::SECRETARY, array( 1, 2 ) );

		$screen = Privacy_Notice::console();
		self::assertEquals( $this->fixture['mePending']['privacyNotice'] + array( 'enabled' => true ), $screen['notice'] );
		self::assertSame( array( 'read' => 1, 'notRead' => 2, 'total' => 3 ), $screen['counts'] );
		self::assertSame(
			array(
				array(
					'participantId'   => $this->person,
					'name'            => 'Jordan Ellis',
					'groupId'         => 1,
					'groupLabel'      => 'Group 1',
					'readAt'          => $this->db->reads[0]['acknowledged_at'],
					'platform'        => 'android',
					'connectedDevice' => null,
				),
				array(
					'participantId'   => 'p-amahle',
					'name'            => 'Amahle Khumalo',
					'groupId'         => 1,
					'groupLabel'      => 'Group 1',
					'readAt'          => null,
					'platform'        => null,
					'connectedDevice' => null,
				),
				array(
					'participantId'   => 'p-ben',
					'name'            => 'Ben Naidoo',
					'groupId'         => 2,
					'groupLabel'      => 'Group 2',
					'readAt'          => null,
					'platform'        => null,
					'connectedDevice' => null,
				),
			),
			$screen['publishers'],
			'Someone past their leave date and someone inactive are not listed.'
		);
		self::assertSame( Privacy_Notice::DEFAULT_BUTTON_LABEL, $screen['defaultButtonLabel'] );
		self::assertSame( array( 'textMaxLength' => 6000, 'buttonLabelMaxLength' => 40 ), $screen['limits'] );

		// Only the viewer's groups.
		$this->signIn( self::SECRETARY, array( 2 ) );
		$screen = Privacy_Notice::console();
		self::assertSame( array( 'p-ben' ), array_column( $screen['publishers'], 'participantId' ) );
		self::assertSame( array( 'read' => 0, 'notRead' => 1, 'total' => 1 ), $screen['counts'] );

		// After everyone is asked again, the earlier reading no longer counts.
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		$screen = Privacy_Notice::save( $this->input( array( 'text' => 'A new notice.', 'askAgain' => true ) ) );
		self::assertSame( 4, $screen['notice']['revision'] );
		self::assertSame( array( 'read' => 0, 'notRead' => 3, 'total' => 3 ), $screen['counts'] );
		self::assertCount( 1, $this->db->reads, 'The earlier record stays as history.' );
	}

	public function test_the_list_loads_the_latest_connected_device_for_unread_people_in_one_query(): void {
		$this->storeFixtureNotice();
		$this->db->participants['p-admin-only'] = array(
			'group_id'   => 1,
			'first_name' => 'David',
			'last_name'  => 'Mokoena',
			'active'     => 1,
			'leave_date' => null,
		);
		$this->db->participants['p-both'] = array(
			'group_id'   => 1,
			'first_name' => 'Farah',
			'last_name'  => 'Patel',
			'active'     => 1,
			'leave_date' => null,
		);
		$this->db->participants['p-revoked'] = array(
			'group_id'   => 1,
			'first_name' => 'Elena',
			'last_name'  => 'Venter',
			'active'     => 1,
			'leave_date' => null,
		);
		$this->db->devices = array(
			// Two participant devices for Amahle: pick the most recently used.
			array(
				'id'             => 'dev-amahle-old',
				'participant_id' => 'p-amahle',
				'mode'           => 'participant',
				'platform'       => 'web',
				'app_version'    => '0.1.318',
				'last_seen_at'   => '2026-12-20 08:00:00',
				'created_at'     => '2026-12-01 08:00:00',
				'revoked_at'     => null,
			),
			array(
				'id'             => 'dev-amahle-new',
				'participant_id' => 'p-amahle',
				'mode'           => 'participant',
				'platform'       => 'android',
				'app_version'    => '0.87.2',
				'last_seen_at'   => '2026-12-23 10:00:00',
				'created_at'     => '2026-12-02 08:00:00',
				'revoked_at'     => null,
			),
			// Revoked device must not count.
			array(
				'id'             => 'dev-revoked',
				'participant_id' => 'p-revoked',
				'mode'           => 'participant',
				'platform'       => 'android',
				'app_version'    => '0.88.0',
				'last_seen_at'   => '2026-12-23 12:00:00',
				'created_at'     => '2026-12-01 08:00:00',
				'revoked_at'     => '2026-12-24 01:00:00',
			),
			// Linked administrator device counts too.
			array(
				'id'             => 'dev-admin',
				'participant_id' => 'p-admin-only',
				'mode'           => 'admin',
				'platform'       => 'android',
				'app_version'    => '0.88.0',
				'last_seen_at'   => '2026-12-23 12:00:00',
				'created_at'     => '2026-12-01 08:00:00',
				'revoked_at'     => null,
			),
			// Both modes connected: pick the most recently used one.
			array(
				'id'             => 'dev-both-participant',
				'participant_id' => 'p-both',
				'mode'           => 'participant',
				'platform'       => 'web',
				'app_version'    => '0.1.318',
				'last_seen_at'   => '2026-12-21 09:00:00',
				'created_at'     => '2026-12-01 08:00:00',
				'revoked_at'     => null,
			),
			array(
				'id'             => 'dev-both-admin',
				'participant_id' => 'p-both',
				'mode'           => 'admin',
				'platform'       => 'web',
				'app_version'    => '0.1.319',
				'last_seen_at'   => '2026-12-23 14:00:00',
				'created_at'     => '2026-12-02 08:00:00',
				'revoked_at'     => null,
			),
			// Disallowed group (group 2) device stays hidden when viewer only sees group 1.
			array(
				'id'             => 'dev-ben',
				'participant_id' => 'p-ben',
				'mode'           => 'participant',
				'platform'       => 'web',
				'app_version'    => '0.1.319',
				'last_seen_at'   => '2026-12-23 12:00:00',
				'created_at'     => '2026-12-01 08:00:00',
				'revoked_at'     => null,
			),
		);

		$this->signIn( self::SECRETARY, array( 1 ) );
		$this->db->queries = array();
		$screen            = Privacy_Notice::console();
		$deviceQueries     = array_values(
			array_filter(
				$this->db->queries,
				static fn ( string $query ): bool => str_contains( $query, 'WHERE revoked_at IS NULL AND participant_id IN (' )
			)
		);
		self::assertCount( 1, $deviceQueries, 'All unread publishers must be resolved in one mobile_devices query.' );

		$byId = array();
		foreach ( $screen['publishers'] as $publisher ) {
			$byId[ $publisher['participantId'] ] = $publisher;
		}
		self::assertArrayNotHasKey( 'p-ben', $byId, 'A person in a group the viewer may not see stays hidden.' );
		self::assertSame(
			array(
				'platform'        => 'android',
				'appVersionLabel' => 'Older than 0.88.0',
			),
			$byId['p-amahle']['connectedDevice']
		);
		self::assertSame(
			array(
				'platform'        => 'android',
				'appVersionLabel' => '0.88.0',
			),
			$byId['p-admin-only']['connectedDevice']
		);
		self::assertSame(
			array(
				'platform'        => 'web',
				'appVersionLabel' => '0.1.319',
			),
			$byId['p-both']['connectedDevice']
		);
		self::assertNull( $byId['p-revoked']['connectedDevice'] );
		self::assertNull( $byId[ $this->person ]['connectedDevice'] );
	}

	public function test_the_wordpress_screen_explains_that_it_is_a_notice_that_was_read(): void {
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		$start = (int) strpos( $admin, 'const privacyNoticeStarterText' );
		$end   = (int) strpos( $admin, 'const renderers = {' );
		self::assertGreaterThan( 0, $start );
		$screen = substr( $admin, $start, $end - $start );
		foreach (
			array(
				"api('privacy-notice')",
				"api('privacy-notice', { method: 'PUT', body: JSON.stringify(payload) })",
				"checkbox('askAgain', 'Ask everyone to read it again', false)",
				"'Not yet read'",
				'`Read on ${date} (${device})`',
				"'iPhone or iPad'",
				'older version of the Android app',
				'people who do not use the app',
				'placeholder: privacyNoticeStarterText',
				// Said only when the save really asks people again, and not while the notice is off.
				"const asksAgain = (Number(savedNotice.revision) || 0) > revision && revision >= 1;",
				"'Privacy notice saved. It is off, so nobody is asked yet. Everyone will be asked to read it again once you switch it on.'",
				// The suggested wording says what the apps really show to everyone.
				'Everyone who uses the app can see the meeting, duty and field service schedules, with the names of those assigned.',
				"current.enabled === true",
			) as $expected
		) {
			self::assertStringContainsString( $expected, $screen );
		}
		self::assertStringNotContainsString( 'Only the brothers who need this information for their assignment can see it', $screen );
		// A notice that was read, never agreement or consent.
		foreach ( array( $screen, (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Privacy_Notice.php' ) ) as $source ) {
			self::assertDoesNotMatchRegularExpression( '/\bagree|\bconsent/i', $source );
		}
	}

	// ---- storage ---------------------------------------------------------------------

	public function test_the_table_is_part_of_the_schema_and_holds_no_free_text(): void {
		self::assertSame( 'wp_clm_privacy_notice_reads', Installer::table( 'privacy_notice_reads' ) );
		self::assertSame( '1.0.93', Installer::SCHEMA_VERSION );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertSame( 1, preg_match( "/CREATE TABLE \\{\\\$tables\\['privacy_notice_reads'\\]\\} \\((.*?)\\) \\\$collate;/s", $installer, $table ) );
		$columns = array_values( array_filter( array_map( 'trim', explode( "\n", $table[1] ) ) ) );
		self::assertSame(
			array(
				'id varchar(64) NOT NULL,',
				'participant_id varchar(64) NOT NULL,',
				'revision int(10) unsigned NOT NULL,',
				'text_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,',
				'acknowledged_at datetime NOT NULL,',
				'device_id varchar(64) NULL,',
				'platform varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,',
				'PRIMARY KEY  (id),',
				'UNIQUE KEY uniq_participant_revision (participant_id,revision),',
				'KEY revision_read (revision,acknowledged_at)',
			),
			$columns
		);
		self::assertStringContainsString( "'privacy_notice_reads'                  => array( 'id', 'participant_id', 'device_id' ),", $installer );
		// The table has no group column, so it is not one a group move rewrites.
		self::assertNotContains( 'privacy_notice_reads', Installer::group_owned_tables() );
		// Uninstalling drops every table the registry names.
		self::assertArrayHasKey( 'privacy_notice_reads', Installer::tables() );
	}

	public function test_deleting_a_person_removes_their_records_and_never_blocks(): void {
		$this->storeFixtureNotice();
		$this->usePublisherDevice();
		Mobile::acknowledge_privacy_notice( $this->fixture['acknowledgeRequest'] );
		$this->db->reads[] = array(
			'id'              => 'someone-else',
			'participant_id'  => 'p-ben',
			'revision'        => 3,
			'text_hash'       => str_repeat( 'b', 64 ),
			'acknowledged_at' => '2026-12-11 10:00:00',
			'device_id'       => null,
			'platform'        => 'web',
		);
		Privacy_Notice::delete_for_participant( $this->person );
		self::assertSame( array( 'p-ben' ), array_column( $this->db->reads, 'participant_id' ) );

		$this->db->failQuery = 'DELETE FROM %i WHERE participant_id = %s';
		try {
			Privacy_Notice::delete_for_participant( 'p-ben' );
			self::fail( 'A failed removal must stop the deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Participant privacy notice records could not be removed.', $error->getMessage() );
		}

		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		$delete       = substr( $participants, (int) strpos( $participants, 'private static function delete_row(' ), 6000 );
		$cleanup      = strpos( $delete, 'Privacy_Notice::delete_for_participant( $id );' );
		$removed      = strpos( $delete, '$wpdb->delete( $participant_table' );
		self::assertIsInt( $cleanup );
		self::assertIsInt( $removed );
		self::assertLessThan( $removed, $cleanup, 'Inside the deletion, before the person goes.' );
		self::assertStringNotContainsString( "array( 'privacy_notice_reads'", $delete, 'A record that a notice was read is not history that keeps a person.' );
	}

	// ---- helpers ---------------------------------------------------------------------

	/** @return array{group_id:int,first_name:string,last_name:string,active:int,leave_date:?string} */
	private function participant( int $group, string $first, string $last, int $active = 1, ?string $leave = null ): array {
		return array(
			'group_id'   => $group,
			'first_name' => $first,
			'last_name'  => $last,
			'active'     => $active,
			'leave_date' => $leave,
		);
	}

	/** @param list<string> $capabilities */
	private function account( int $id, string $role, array $capabilities ): WP_User {
		return new WP_User( $id, array( $role ), array( $role => true ) + array_fill_keys( $capabilities, true ) );
	}

	/** @param list<int> $groups */
	private function signIn( int $user_id, array $groups ): void {
		$GLOBALS['clm_test_current_user_id']     = $user_id;
		$GLOBALS['clm_test_auth_cookie_user_id'] = $user_id;
		$GLOBALS['clm_test_session_token']       = 'privacy-notice-session';
		$GLOBALS['current_user']                 = $GLOBALS['clm_test_users'][ $user_id ];
		$this->db->scopes                        = $groups;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		Special_Assignments::clear_cache();
	}

	/** @param array<string,mixed> $change */
	private function storeNotice( array $change = array() ): void {
		$this->db->settings[ Privacy_Notice::SETTING_KEY ] = (string) json_encode(
			$change + array( 'enabled' => true ) + $this->fixture['mePending']['privacyNotice'],
			JSON_THROW_ON_ERROR
		);
	}

	private function storeFixtureNotice(): void {
		$this->storeNotice();
	}

	/**
	 * @param array<string,mixed> $change
	 * @return array<string,mixed>
	 */
	private function input( array $change = array() ): array {
		return $change + array(
			'enabled'     => true,
			'text'        => 'How the congregation uses your information.',
			'buttonLabel' => Privacy_Notice::DEFAULT_BUTTON_LABEL,
			'askAgain'    => false,
		);
	}

	private function usePublisherDevice( ?string $device_id = null, string $platform = 'android', string $scopes = 'schedule:read assignments:self' ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => $device_id ?? $this->fixture['mePending']['deviceId'],
				'mode'               => 'participant',
				'scopes'             => $scopes,
				'participant_id'     => $this->person,
				'wp_user_id'         => null,
				'platform'           => $platform,
				'access_expires_at'  => '2026-12-12 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	private function useAdminDevice( ?string $participant_id ): void {
		$this->signIn( self::SECRETARY, array( 1, 2 ) );
		$GLOBALS['clm_test_session_token'] = '';
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => 'device-admin',
				'mode'               => 'admin',
				'scopes'             => 'schedule:read' . ( null === $participant_id ? '' : ' assignments:self' ),
				'participant_id'     => $participant_id,
				'wp_user_id'         => self::SECRETARY,
				'platform'           => 'android',
				'access_expires_at'  => '2026-12-12 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	/** The route's real answer (Controller::run) equals the fixture's refusal, and nothing was written. */
	private function assertRefusedLikeFixture( string $name, callable $call ): void {
		$expected = $this->fixture[ $name ];
		$answer   = Controller::run( $call );
		self::assertInstanceOf( WP_Error::class, $answer, $name );
		self::assertSame( $expected['body']['code'], $answer->get_error_code(), $name );
		self::assertSame( $expected['body']['message'], $answer->get_error_message(), $name );
		self::assertSame( $expected['body']['data'], $answer->get_error_data(), $name );
		self::assertSame( $expected['status'], $answer->get_error_data()['status'], $name );
	}

	/** @return list<array<string,mixed>> */
	private function auditsNamed( string $action ): array {
		return array_values( array_filter( $this->db->audits, static fn ( array $audit ): bool => $action === $audit['action_name'] ) );
	}
}
