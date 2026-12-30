<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Public_Forms;
use PHPUnit\Framework\TestCase;

/** Database double for the household emergency record on a publisher's own phone. */
final class EmergencySelfInfoWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> Keyed by participant id. */
	public array $members = array();
	/** @var array<string,array<string,mixed>> */
	public array $families = array();
	/** @var array<string,array<string,mixed>> */
	public array $records = array();
	/** @var list<array<string,mixed>> */
	public array $audit_rows = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $writes = array();
	public ?string $fail_read_table = null;
	/** @var array<string,mixed>|null */
	private ?array $snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i' => '`' . (string) $value . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace( "'", "''", (string) $value ) . "'",
				};
			},
			$query
		);
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( 'SELECT DATABASE()' === $query ) {
			return 'emergency_self_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $query;
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, '`wp_clm_emergency_family_members` m INNER JOIN `wp_clm_emergency_families` f' ) ) {
			if ( 'emergency_family_members' === $this->fail_read_table ) {
				$this->last_error = 'forced member read failure';
				return null;
			}
			$member = $this->members[ (string) $this->value( $query, 'm.participant_id' ) ] ?? null;
			if ( null === $member ) {
				return null;
			}
			$family = $this->families[ (string) $member['family_id'] ];
			return array(
				'family_id'             => $member['family_id'],
				'is_primary_contact'    => $member['is_primary_contact'],
				'can_report_for_family' => $member['can_report_for_family'],
				'family_name'           => $family['name'],
				'group_id'              => $family['group_id'],
			);
		}
		if ( str_contains( $query, 'FROM `wp_clm_participants`' ) ) {
			return $this->participants[ (string) $this->value( $query, 'id' ) ] ?? null;
		}
		if ( str_contains( $query, 'FROM `wp_clm_emergency_records`' ) ) {
			if ( 'emergency_records' === $this->fail_read_table ) {
				$this->last_error = 'forced record read failure';
				return null;
			}
			$family_id = $this->value( $query, 'family_id' );
			foreach ( $this->records as $record ) {
				if ( $family_id !== (string) $record['family_id'] ) {
					continue;
				}
				if ( 1 === preg_match( '/group_id = (\d+)/', $query, $group ) && (int) $group[1] !== (int) $record['group_id'] ) {
					continue;
				}
				if ( str_contains( $query, 'deleted_at IS NULL' ) && null !== $record['deleted_at'] ) {
					continue;
				}
				return $record;
			}
			return null;
		}
		return null;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( 'START TRANSACTION' === $query ) {
			$this->snapshot = array(
				'records'  => $this->records,
				'families' => $this->families,
				'members'  => $this->members,
			);
		} elseif ( 'ROLLBACK' === $query && null !== $this->snapshot ) {
			$this->records  = $this->snapshot['records'];
			$this->families = $this->snapshot['families'];
			$this->members  = $this->snapshot['members'];
			$this->snapshot = null;
		} elseif ( 'COMMIT' === $query ) {
			$this->snapshot = null;
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $formats = null ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audit_rows[] = $data;
			$this->insert_id    = count( $this->audit_rows );
			return 1;
		}
		$this->writes[] = 'insert:' . $table;
		if ( 'wp_clm_emergency_records' === $table ) {
			$this->records[ (string) $data['id'] ] = $data;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|false {
		unset( $formats, $where_formats );
		$this->writes[] = 'update:' . $table;
		if ( 'wp_clm_emergency_records' !== $table || ! isset( $this->records[ (string) $where['id'] ] ) ) {
			return 0;
		}
		$this->records[ (string) $where['id'] ] = array_merge( $this->records[ (string) $where['id'] ], $data );
		return 1;
	}

	private function value( string $query, string $column ): ?string {
		return 1 === preg_match( '/' . preg_quote( $column, '/' ) . " = '([^']*)'/", $query, $match ) ? $match[1] : null;
	}
}

/** Publishers read and update their household emergency record on their own phone. */
final class EmergencySelfInfoTest extends TestCase {
	private object $original_wpdb;
	private EmergencySelfInfoWpdb $db;
	/** @var array<string,mixed> */
	private static array $fixture;

	public static function setUpBeforeClass(): void {
		self::$fixture = json_decode(
			(string) file_get_contents( __DIR__ . '/../../../contracts/fixtures/mobile-self-emergency-info-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		$this->db            = new EmergencySelfInfoWpdb();
		$GLOBALS['wpdb']     = $this->db;
		foreach ( array( 'ruth', 'thabo', 'naledi', 'sipho' ) as $id ) {
			$this->db->participants[ $id ] = array(
				'id'         => $id,
				'group_id'   => 3,
				'active'     => 1,
				'leave_date' => null,
			);
		}
		$this->db->families['family-1'] = array(
			'id'       => 'family-1',
			'name'     => 'Moyo family',
			'group_id' => 3,
		);
		$this->db->members['ruth']      = self::member( 1, 0 );
		$this->db->members['thabo']     = self::member( 0, 0 );
		$this->db->members['naledi']    = self::member( 0, 1 );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_the_primary_contact_reads_the_record_exactly_as_the_contract_pins_it(): void {
		$this->seedPublicFormRecord();

		self::assertSame( self::$fixture['response'], Emergency::get_self_emergency_info( 'ruth' ) );

		$audit = $this->db->audit_rows[0];
		self::assertSame( 'mobile.emergency.self_read', $audit['action_name'] );
		self::assertSame( 'family-1', $audit['object_id'] );
		self::assertSame( '{"hasRecord":true,"canEdit":true}', $audit['metadata'], 'The audit row records the read, never the content.' );
	}

	public function test_a_member_ticked_to_report_for_the_family_may_also_read_it(): void {
		$this->seedPublicFormRecord();

		$info = Emergency::get_self_emergency_info( 'naledi' );

		self::assertTrue( $info['canEdit'] );
		self::assertSame( self::$fixture['response']['payload'], $info['payload'] );
	}

	public function test_another_family_member_learns_only_that_a_record_exists(): void {
		$this->seedPublicFormRecord();

		self::assertSame( self::$fixture['responseNotPrimary'], Emergency::get_self_emergency_info( 'thabo' ) );
		self::assertSame( '{"hasRecord":true,"canEdit":false}', $this->db->audit_rows[0]['metadata'] );
	}

	public function test_a_publisher_in_no_family_gets_the_no_family_shape(): void {
		self::assertSame( self::$fixture['responseNoFamily'], Emergency::get_self_emergency_info( 'sipho' ) );
	}

	public function test_a_record_in_another_group_or_waiting_for_deletion_is_not_shown(): void {
		$this->seedPublicFormRecord();
		$this->db->records['record-1']['group_id'] = 9;
		self::assertFalse( Emergency::get_self_emergency_info( 'ruth' )['hasRecord'] );

		$this->db->records['record-1']['group_id']   = 3;
		$this->db->records['record-1']['deleted_at'] = '2026-04-01 00:00:00';
		$info = Emergency::get_self_emergency_info( 'ruth' );
		self::assertFalse( $info['hasRecord'] );
		self::assertNull( $info['payload'] );
		self::assertNull( $info['updatedAt'] );
	}

	public function test_a_failed_record_read_is_an_error_not_an_empty_record(): void {
		$this->seedPublicFormRecord();
		$this->db->fail_read_table = 'emergency_records';

		$this->expectException( RuntimeException::class );
		Emergency::get_self_emergency_info( 'ruth' );
	}

	public function test_a_publisher_who_has_left_or_is_inactive_can_neither_read_nor_save(): void {
		$this->seedPublicFormRecord();
		$this->db->participants['ruth']['leave_date'] = '2020-01-01';
		$this->assertDomainError( 403, 'participant_required', null, static fn() => Emergency::get_self_emergency_info( 'ruth' ) );
		$this->assertDomainError( 403, 'participant_required', null, fn() => Emergency::save_self_emergency_info( 'ruth', self::$fixture['saveRequest'] ) );

		$this->db->participants['ruth']['leave_date'] = null;
		$this->db->participants['ruth']['active']     = 0;
		$this->assertDomainError( 403, 'participant_required', null, static fn() => Emergency::get_self_emergency_info( 'ruth' ) );
		self::assertSame( array(), $this->db->audit_rows );
	}

	public function test_saving_without_a_family_never_creates_one(): void {
		$request = self::$fixture['saveRequest'];
		$request['expectedUpdatedAt'] = null;

		$this->assertDomainError( 409, 'emergency_no_family', self::$fixture['errors']['emergency_no_family']['message'], static fn() => Emergency::save_self_emergency_info( 'sipho', $request ) );
		self::assertSame( array(), $this->db->writes );
		self::assertCount( 1, $this->db->families );
	}

	public function test_only_the_primary_contact_or_a_family_reporter_may_save(): void {
		$this->seedPublicFormRecord();
		$before = $this->db->records;

		$this->assertDomainError( 403, 'emergency_not_primary', self::$fixture['errors']['emergency_not_primary']['message'], static fn() => Emergency::save_self_emergency_info( 'thabo', self::$fixture['saveRequest'] ) );
		self::assertSame( $before, $this->db->records );

		Emergency::save_self_emergency_info( 'naledi', self::$fixture['saveRequest'] );
		self::assertSame( 'publisher_app', $this->db->records['record-1']['source'] );
	}

	public function test_a_save_against_a_version_that_changed_is_refused(): void {
		$this->seedPublicFormRecord();
		$before  = $this->db->records;
		$message = self::$fixture['errors']['stale_row']['message'];

		$stale = self::$fixture['saveRequest'];
		$stale['expectedUpdatedAt'] = '2026-03-29 09:00:00';
		$this->assertDomainError( 409, 'stale_row', $message, static fn() => Emergency::save_self_emergency_info( 'ruth', $stale ) );

		$stale['expectedUpdatedAt'] = null;
		$this->assertDomainError( 409, 'stale_row', $message, static fn() => Emergency::save_self_emergency_info( 'ruth', $stale ) );
		self::assertSame( $before, $this->db->records );

		unset( $stale['expectedUpdatedAt'] );
		$this->assertDomainError( 400, 'invalid_request', null, static fn() => Emergency::save_self_emergency_info( 'ruth', $stale ) );
	}

	public function test_a_first_record_expects_no_version_and_the_next_save_must_name_the_new_one(): void {
		$request = self::$fixture['saveRequest'];
		$request['expectedUpdatedAt'] = '2026-03-30 10:00:00';
		$this->assertDomainError( 409, 'stale_row', null, static fn() => Emergency::save_self_emergency_info( 'ruth', $request ) );

		$request['expectedUpdatedAt'] = null;
		$saved                        = Emergency::save_self_emergency_info( 'ruth', $request );

		self::assertSame( array_keys( self::$fixture['response'] ), array_keys( $saved ) );
		self::assertSame( self::$fixture['response']['payload'], $saved['payload'] );
		self::assertTrue( $saved['hasRecord'] );
		self::assertTrue( $saved['canEdit'] );
		$record = array_values( $this->db->records )[0];
		self::assertSame( 'publisher_app', $record['source'] );
		self::assertNull( $record['consent_hash'] );
		self::assertSame( $record['updated_at'], $saved['updatedAt'] );

		$request['expectedUpdatedAt'] = $saved['updatedAt'];
		$again                        = Emergency::save_self_emergency_info( 'ruth', $request );
		self::assertNotSame( $saved['updatedAt'], $again['updatedAt'], 'Every save gets a new version, even within one second.' );
		$this->assertDomainError( 409, 'stale_row', null, static fn() => Emergency::save_self_emergency_info( 'ruth', $request ) );
	}

	public function test_editing_a_public_form_record_keeps_its_consent_and_invitations_still_work(): void {
		$this->seedPublicFormRecord();
		$request                  = self::$fixture['saveRequest'];
		$request['contactPhone']  = '+27 82 999 9999';

		$saved = Emergency::save_self_emergency_info( 'ruth', $request );

		self::assertSame( '+27 82 999 9999', $saved['payload']['contactPhone'] );
		$record = $this->db->records['record-1'];
		self::assertSame( 'publisher_app', $record['source'] );
		self::assertSame( 'emergency-v3', $record['consent_version'] );
		self::assertSame( str_repeat( 'a', 64 ), $record['consent_hash'] );
		self::assertSame( '2026-03-30 10:00:00', $record['consented_at'] );
		$stored = Security::decrypt_json( (string) $record['encrypted_payload'], 'emergency_record', 'record-1', 3 );
		self::assertSame( 'Ruth Moyo', $stored['consentName'] );
		self::assertTrue( $stored['consentAccepted'] );
		self::assertSame( 'publisher_app', $stored['entrySource'] );
		self::assertSame( 'mobile.emergency.self_write', end( $this->db->audit_rows )['action_name'] );
		self::assertStringNotContainsString( '999', (string) json_encode( $this->db->audit_rows ) );

		// A correction invitation may still replace the household's own record.
		( new ReflectionMethod( Public_Forms::class, 'assert_public_record_replaceable' ) )->invoke( null, (object) $record );
		// The overseer's manual editor still may not erase the consent evidence.
		try {
			( new ReflectionMethod( Emergency::class, 'locked_record_for_manual_update' ) )->invoke( null, 'family-1' );
			self::fail( 'Expected the consented record to stay out of the manual editor.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'public_record_immutable', $error->error_code() );
		}
	}

	public function test_editing_a_manual_record_leaves_it_with_the_overseer_and_open_to_invitations(): void {
		$this->seedRecord( 'overseer_entry', null );

		Emergency::save_self_emergency_info( 'ruth', self::$fixture['saveRequest'] );

		$record = $this->db->records['record-1'];
		self::assertSame( 'publisher_app', $record['source'] );
		self::assertNull( $record['consent_version'] );
		self::assertNull( $record['consent_hash'] );
		self::assertNull( $record['consented_at'] );
		$locked = ( new ReflectionMethod( Emergency::class, 'locked_record_for_manual_update' ) )->invoke( null, 'family-1' );
		self::assertSame( 'record-1', $locked['id'] );
		( new ReflectionMethod( Public_Forms::class, 'assert_public_record_replaceable' ) )->invoke( null, (object) $record );
	}

	public function test_the_route_takes_the_contract_body_under_the_self_scope(): void {
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );

		self::assertMatchesRegularExpression( "#'/self-emergency-info',\\s*'GET',\\s*'assignments:self'#", $routes );
		self::assertMatchesRegularExpression( "#'/self-emergency-info',\\s*'PUT',\\s*'assignments:self'#", $routes );
		$start = (int) strpos( $routes, "'/self-emergency-info',\n\t\t\t'PUT'" );
		$route = substr( $routes, $start, 900 );
		self::assertSame( 1, preg_match( '/Controller::body\(\s*\$request,\s*array\(([^)]*)\)/', $route, $match ) );
		$allowed = array_map( static fn( string $key ): string => trim( $key, " '\t\n" ), explode( ',', $match[1] ) );
		self::assertSame( array_keys( self::$fixture['saveRequest'] ), $allowed );
	}

	/** @return array<string,mixed> */
	private static function member( int $primary, int $reports ): array {
		return array(
			'family_id'             => 'family-1',
			'is_primary_contact'    => $primary,
			'can_report_for_family' => $reports,
		);
	}

	private function seedPublicFormRecord(): void {
		$this->seedRecord( 'public_form', str_repeat( 'a', 64 ) );
	}

	private function seedRecord( string $source, ?string $consent_hash ): void {
		$payload = self::$fixture['response']['payload'];
		if ( null !== $consent_hash ) {
			$payload += array(
				'consentName'       => 'Ruth Moyo',
				'consentAccepted'   => true,
				'consentVersion'    => 'emergency-v3',
				'consentNoticeHash' => $consent_hash,
				'receivedAt'        => '2026-03-30T10:00:00+00:00',
			);
		}
		$this->db->records['record-1'] = array(
			'id'                => 'record-1',
			'family_id'         => 'family-1',
			'group_id'          => 3,
			'encrypted_payload' => Security::encrypt_json( $payload, 'emergency_record', 'record-1', 3 ),
			'source'            => $source,
			'consent_version'   => null === $consent_hash ? null : 'emergency-v3',
			'consent_hash'      => $consent_hash,
			'consented_at'      => null === $consent_hash ? null : '2026-03-30 10:00:00',
			'submitted_at'      => '2026-03-30 10:00:00',
			'deleted_at'        => null,
			'created_at'        => '2026-03-30 10:00:00',
			'updated_at'        => '2026-03-30 10:00:00',
		);
	}

	private function assertDomainError( int $status, string $code, ?string $message, callable $call ): void {
		try {
			$call();
			self::fail( "Expected $code." );
		} catch ( Domain_Error $error ) {
			self::assertSame( $status, $error->status() );
			self::assertSame( $code, $error->error_code() );
			if ( null !== $message ) {
				self::assertSame( $message, $error->getMessage() );
			}
		}
	}
}
