<?php
/**
 * Mobile participant roster-write regression tests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participants;
use PHPUnit\Framework\TestCase;

/** Query-matching database double for mobile participant writes. */
final class MobileParticipantWriteWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<int> */
	public array $groupIds = array( 1 );
	/** @var array<string,mixed>|null */
	public ?array $participantRow = null;
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token = 'mobile_participant_' . count( $this->prepared );
		$this->prepared[ $token ] = array( 'query' => $query, 'args' => $args );
		return $token;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		if ( 'SELECT DATABASE()' === $prepared['query'] ) {
			return array( 'mobile_participant_write_test' );
		}
		return $this->groupIds;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'participants' ) ) {
			return $this->participantRow;
		}
		if ( str_contains( $table, 'groups' ) ) {
			return array( 'id' => 1, 'active' => 1, 'deleted_at' => null );
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output ): array {
		unset( $output, $token );
		return array();
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'mobile_participant_write_test';
		}
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		if ( str_contains( $prepared['query'], 'GET_LOCK(' ) || str_contains( $prepared['query'], 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'groups' ) ) {
			return 1;
		}
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		$this->inserts[] = array( 'table' => $table, 'data' => $data );
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
		return 1;
	}
}

final class MobileParticipantWriteTest extends TestCase {
	private mixed $original_wpdb;
	private array $original_users;
	private int $original_user_id;

	protected function setUp(): void {
		$this->original_wpdb    = $GLOBALS['wpdb'];
		$this->original_users   = $GLOBALS['clm_test_users'];
		$this->original_user_id = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->original_wpdb;
		$GLOBALS['clm_test_users']           = $this->original_users;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_mobile_create_returns_a_minimal_projection_without_private_fields(): void {
		$db                 = new MobileParticipantWriteWpdb();
		$db->participantRow = array(
			'id'         => 'person-new',
			'group_id'   => 1,
			'first_name' => 'New',
			'last_name'  => 'Publisher',
		);
		$user_id = 992101;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_group_members' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		$created = Participants::create(
			array(
				'firstName' => 'New',
				'lastName'  => 'Publisher',
				'groupId'   => 1,
				'gender'    => 'M',
			),
			true
		);

		self::assertSame( array( 'id', 'groupId', 'displayName' ), array_keys( $created ) );
		self::assertSame( 1, $created['groupId'] );
		self::assertSame( 'New Publisher', $created['displayName'] );
		$insert = null;
		foreach ( $db->inserts as $row ) {
			if ( str_contains( (string) $row['table'], 'participants' ) ) {
				$insert = $row['data'];
			}
		}
		self::assertIsArray( $insert );
		self::assertSame( 'New', $insert['first_name'] );
		self::assertSame( 1, $insert['group_id'] );
	}

	public function test_mobile_create_rejects_groups_outside_caller_scope(): void {
		$db      = new MobileParticipantWriteWpdb();
		$user_id = 992102;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_group_members' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		try {
			Participants::create(
				array(
					'firstName' => 'Elsewhere',
					'lastName'  => 'Publisher',
					'groupId'   => 9,
					'gender'    => 'F',
				),
				true
			);
			self::fail( 'A cross-group participant creation was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertSame( array(), $db->inserts );
	}

	public function test_mobile_update_changes_names_without_revealing_private_fields(): void {
		$db                 = new MobileParticipantWriteWpdb();
		$db->participantRow = array(
			'id'                        => 'person-1',
			'group_id'                  => 1,
			'first_name'                => 'Old',
			'last_name'                 => 'Name',
			'gender'                    => 'M',
			'active'                    => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
		$user_id = 992103;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_group_members' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		$updated = Participants::update( 'person-1', array( 'firstName' => 'New' ), true );

		self::assertSame( array( 'id', 'groupId', 'displayName' ), array_keys( $updated ) );
		self::assertSame( 'person-1', $updated['id'] );
	}

	public function test_a_phone_sending_the_stored_gender_back_changes_only_the_names(): void {
		$db = $this->signed_in_with_publisher( 992104, 'F' );

		// Older apps (0.25.1) send gender back with every edit.
		$updated = Participants::update( 'person-1', array( 'firstName' => 'New', 'gender' => 'F' ), true );

		self::assertSame( 'person-1', $updated['id'] );
		$write = $this->participant_write( $db );
		self::assertSame( 'New', $write['first_name'] );
		self::assertArrayNotHasKey( 'gender', $write );
	}

	public function test_a_phone_cannot_change_gender(): void {
		foreach ( array( 'M', 'X', null ) as $sent ) {
			$db = $this->signed_in_with_publisher( 992105, 'F' );
			try {
				Participants::update( 'person-1', array( 'firstName' => 'New', 'gender' => $sent ), true );
				self::fail( 'A phone changed a publisher\'s gender.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
				self::assertSame( 'gender_wordpress_only', $error->error_code() );
				self::assertSame( 'Gender can only be changed in WordPress.', $error->getMessage() );
			}
			self::assertNull( $this->participant_write( $db ), 'Nothing is written when the gender would change.' );
		}
	}

	public function test_the_signed_phone_edit_keeps_gender_and_still_takes_names_and_group(): void {
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue(
			null,
			array(
				'id'     => 'device-1',
				'mode'   => 'admin',
				'scopes' => 'participants:read participants:write',
			)
		);
		try {
			$db = $this->signed_in_with_publisher( 992106, 'M' );
			Mobile::update_participant( 'person-1', array( 'firstName' => 'New', 'lastName' => 'Name', 'groupId' => 1 ) );
			self::assertSame( 'New', $this->participant_write( $db )['first_name'] );

			$db = $this->signed_in_with_publisher( 992106, 'M' );
			Mobile::update_participant( 'person-1', array( 'firstName' => 'New', 'lastName' => 'Name', 'groupId' => 1, 'gender' => 'M' ) );
			self::assertArrayNotHasKey( 'gender', (array) $this->participant_write( $db ) );

			$db = $this->signed_in_with_publisher( 992106, 'M' );
			try {
				Mobile::update_participant( 'person-1', array( 'firstName' => 'New', 'lastName' => 'Name', 'groupId' => 1, 'gender' => 'F' ) );
				self::fail( 'The signed phone edit changed a publisher\'s gender.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'gender_wordpress_only', $error->error_code() );
			}
			self::assertNull( $this->participant_write( $db ) );
		} finally {
			$device->setValue( null, null );
		}
	}

	/** Sign in someone who manages group 1, which holds one publisher of this gender. */
	private function signed_in_with_publisher( int $user_id, string $gender ): MobileParticipantWriteWpdb {
		$db                 = new MobileParticipantWriteWpdb();
		$db->participantRow = array(
			'id'                        => 'person-1',
			'group_id'                  => 1,
			'first_name'                => 'Old',
			'last_name'                 => 'Name',
			'gender'                    => $gender,
			'active'                    => 1,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_group_members' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );
		return $db;
	}

	/**
	 * The values written to the publisher's row, if any.
	 *
	 * @return array<string,mixed>|null
	 */
	private function participant_write( MobileParticipantWriteWpdb $db ): ?array {
		foreach ( $db->updates as $update ) {
			if ( str_ends_with( (string) $update['table'], 'participants' ) && 'person-1' === ( $update['where']['id'] ?? null ) && ( array_key_exists( 'first_name', $update['data'] ) || array_key_exists( 'gender', $update['data'] ) ) ) {
				return $update['data'];
			}
		}
		return null;
	}
}
