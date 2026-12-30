<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsRotationWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<list<array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<list<mixed>> */
	public array $prepared_args = array();
	public bool $fail_results = false;
	/** @var list<string> */
	public array $writes = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	public int $insert_id = 0;

	/**
	 * Bind arguments to placeholders in order, as wpdb::prepare does, so a test
	 * sees the SQL the database would run; a count mismatch fails loudly.
	 */
	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args[] = $args;
		if ( preg_match_all( '/%[isd]/', $query ) !== count( $args ) ) {
			throw new LogicException( 'Placeholder and argument counts differ.' );
		}
		$index = 0;
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ];
				return match ( $match[0] ) {
					'%i' => '`' . (string) $value . '`',
					'%d' => (string) (int) $value,
					default => "'" . addslashes( (string) $value ) . "'",
				};
			},
			$query
		);
	}

	public function query( string $query ): int|false {
		if ( ! in_array( $query, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			$this->writes[] = $query;
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $format );
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		return ++$this->insert_id;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( $this->fail_results ) {
			$this->last_error = 'forced settings read failure';
			return null;
		}
		return array_shift( $this->result_sets ) ?? array();
	}
}

final class SettingsRotationTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_rotation_candidates_are_minimal_and_retain_anonymous_stale_placeholders(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array(
			array(
				'id'                    => 'chair-a',
				'first_name'            => 'Alex',
				'last_name'             => 'Able',
				'group_label'           => 'Group 1',
				'is_approved_chairman'  => 1,
				'is_approved_cbs'       => 0,
				'notes'                 => 'must never be returned',
			),
			array(
				'id'                    => 'cbs-a',
				'first_name'            => 'Ben',
				'last_name'             => 'Baker',
				'group_label'           => 'Group 2',
				'is_approved_chairman'  => 0,
				'is_approved_cbs'       => 1,
				'away_periods'          => '[{"start":"2030-01-01"}]',
			),
		);
		$GLOBALS['wpdb'] = $db;

		$candidates = ( new ReflectionMethod( Settings::class, 'assignment_rotation_candidates' ) )->invoke(
			null,
			array( 'chair-a', 'stale-chair' ),
			array( 'cbs-a', 'stale-cbs' )
		);

		self::assertSame( array( 'chair-a', 'cbs-a', 'stale-chair', 'stale-cbs' ), array_column( $candidates, 'id' ) );
		self::assertSame( 'Alex', $candidates[0]['firstName'] );
		self::assertTrue( $candidates[0]['isApprovedChairman'] );
		self::assertTrue( $candidates[1]['isApprovedCbs'] );
		self::assertFalse( $candidates[2]['active'] );
		self::assertSame( '', $candidates[2]['firstName'] );
		self::assertSame(
			array( 'id', 'firstName', 'lastName', 'groupLabel', 'active', 'isApprovedChairman', 'isApprovedCbs', 'isApprovedCounselor' ),
			array_keys( $candidates[0] )
		);
		self::assertStringContainsString( 'g.active = 1', $db->queries[0] );
		self::assertStringContainsString( 'g.deleted_at IS NULL', $db->queries[0] );
		self::assertStringContainsString( 'LIMIT 3001', $db->queries[0] );
		// A departure date is the inclusive last day, compared with the site's today.
		self::assertStringContainsString( "(p.leave_date IS NULL OR p.leave_date >= '2030-01-01')", $db->queries[0] );
	}

	public function test_rotation_candidate_read_fails_closed_on_database_error_and_overflow(): void {
		$db                 = new SettingsRotationWpdb();
		$db->fail_results   = true;
		$GLOBALS['wpdb']    = $db;
		$method             = new ReflectionMethod( Settings::class, 'assignment_rotation_candidates' );

		try {
			$method->invoke( null, array(), array() );
			self::fail( 'Expected a failed candidate read to abort.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'could not be read safely', $error->getMessage() );
		}

		$db                 = new SettingsRotationWpdb();
		$db->result_sets[]  = array_fill( 0, 3001, array( 'id' => 'person' ) );
		$GLOBALS['wpdb']    = $db;
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'too large' );
		$method->invoke( null, array(), array() );
	}

	public function test_cbs_order_validation_is_unique_active_approved_and_active_group_scoped(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array(
			array( 'id' => 'cbs-b' ),
			array( 'id' => 'cbs-a' ),
		);
		$GLOBALS['wpdb'] = $db;
		$method          = new ReflectionMethod( Settings::class, 'participant_order' );
		$result          = $method->invoke(
			null,
			array( 'cbs-a', 'cbs-b', 'cbs-a' ),
			'cbsConductorOrder',
			'is_approved_cbs',
			'CBS conductor order contains an ineligible participant.'
		);

		self::assertSame( array( 'cbs-a', 'cbs-b' ), $result );
		self::assertStringContainsString( 'p.is_approved_cbs = 1', $db->queries[0] );
		self::assertStringContainsString( 'p.active = 1', $db->queries[0] );
		self::assertStringContainsString( 'g.active = 1', $db->queries[0] );
		self::assertSame( array( 'wp_clm_participants', 'wp_clm_groups', 'cbs-a', 'cbs-b', '2030-01-01' ), $db->prepared_args[0] );
		// Someone past their departure date cannot be saved into a rotation.
		self::assertStringContainsString( "p.id IN ('cbs-a','cbs-b')", $db->queries[0] );
		self::assertStringContainsString( "(p.leave_date IS NULL OR p.leave_date >= '2030-01-01')", $db->queries[0] );
	}

	public function test_a_save_with_someone_who_left_asks_for_a_refresh(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array( array( 'id' => 'chair-a' ) );
		$GLOBALS['wpdb']   = $db;

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'no longer available. Refresh the page' );
		( new ReflectionMethod( Settings::class, 'chairman_order' ) )->invoke( null, array( 'chair-a', 'departed' ) );
	}

	public function test_removing_people_keeps_everyone_else_in_order_and_is_audited(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array(
			array( 'setting_key' => 'chairmanOrder', 'setting_value' => '["a","gone","b"]', 'is_encrypted' => 0 ),
			array( 'setting_key' => 'cbsConductorOrder', 'setting_value' => '["gone","c"]', 'is_encrypted' => '0' ),
		);
		$GLOBALS['wpdb'] = $db;

		Settings::remove_from_rotations( array( 'gone' ), 'participant_delete' );

		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );
		self::assertCount( 2, $db->writes );
		self::assertStringContainsString( "VALUES ('chairmanOrder', '[\\\"a\\\",\\\"b\\\"]'", $db->writes[0] );
		self::assertStringContainsString( "VALUES ('cbsConductorOrder', '[\\\"c\\\"]'", $db->writes[1] );
		self::assertCount( 1, $db->inserts );
		self::assertSame( 'settings.assignment_rotations.cleanup', $db->inserts[0]['data']['action_name'] );
		$metadata = json_decode( (string) $db->inserts[0]['data']['metadata'], true );
		self::assertSame( array( 'chairmanOrder', 'cbsConductorOrder' ), $metadata['keys'] );
		self::assertSame( 2, $metadata['removed_count'] );
		self::assertSame( 'participant_delete', $metadata['source'] );
		// The new revision is the one a fresh page load computes, so older tabs must refresh.
		self::assertSame(
			( new ReflectionMethod( Settings::class, 'assignment_rotation_revision' ) )->invoke( null, array( 'a', 'b' ), array( 'c' ) ),
			$metadata['revision']
		);
	}

	public function test_removing_someone_outside_both_rotations_or_from_damaged_storage_writes_nothing(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array(
			array( 'setting_key' => 'chairmanOrder', 'setting_value' => '["a","bad id"]', 'is_encrypted' => 0 ),
			array( 'setting_key' => 'cbsConductorOrder', 'setting_value' => '["c"]', 'is_encrypted' => 0 ),
		);
		$GLOBALS['wpdb'] = $db;

		// 'a' is in the damaged chairman list, which is left for an administrator.
		Settings::remove_from_rotations( array( 'a', 'nobody' ), 'participant_departure' );

		self::assertSame( array(), $db->writes );
		self::assertSame( array(), $db->inserts );
	}

	public function test_daily_cleanup_removes_only_people_who_have_left(): void {
		$stored            = array(
			array( 'setting_key' => 'chairmanOrder', 'setting_value' => '["stay","left","closed-group"]', 'is_encrypted' => 0 ),
			array( 'setting_key' => 'cbsConductorOrder', 'setting_value' => '["deleted","stay"]', 'is_encrypted' => 0 ),
		);
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = $stored;
		// Still active and not past their last day (a closed group is not a departure).
		$db->result_sets[] = array( array( 'id' => 'stay' ), array( 'id' => 'closed-group' ) );
		$db->result_sets[] = $stored;
		$GLOBALS['wpdb']   = $db;

		Settings::remove_departed_from_rotations();

		self::assertStringContainsString( "id IN ('stay','left','closed-group','deleted')", $db->queries[1] );
		self::assertStringContainsString( "p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= '2030-01-01')", $db->queries[1] );
		self::assertCount( 2, $db->writes );
		self::assertStringContainsString( "'chairmanOrder', '[\\\"stay\\\",\\\"closed-group\\\"]'", $db->writes[0] );
		self::assertStringContainsString( "'cbsConductorOrder', '[\\\"stay\\\"]'", $db->writes[1] );
		self::assertSame( 'daily_departures', json_decode( (string) $db->inserts[0]['data']['metadata'], true )['source'] );
	}

	public function test_departures_deletions_and_the_daily_job_clear_the_rotations(): void {
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		$jobs         = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' );

		// The same condition that disconnects a departed participant's phones.
		$revoke = (int) strpos( $participants, "\\CLM\\OverseerSuite\\Mobile::revoke_participant_devices( \$id );\n\t\t\t\t// Someone who has left" );
		self::assertGreaterThan( 0, $revoke );
		self::assertGreaterThan( $revoke, (int) strpos( $participants, "Settings::remove_from_rotations( array( \$id ), 'participant_departure' );" ) );
		// Deletion clears the rotations before the participant row goes.
		$scrub  = (int) strpos( $participants, "Settings::remove_from_rotations( array( \$id ), 'participant_delete' );" );
		$delete = (int) strpos( $participants, "\$wpdb->delete( \$participant_table, array( 'id' => \$id ), array( '%s' ) )" );
		self::assertGreaterThan( 0, $scrub );
		self::assertLessThan( $delete, $scrub );
		self::assertStringContainsString( "'rotation_departures'     => static function (): void {", $jobs );
		self::assertStringContainsString( 'Settings::remove_departed_from_rotations();', $jobs );
	}

	public function test_order_validation_rejects_any_missing_or_ineligible_id(): void {
		$db                = new SettingsRotationWpdb();
		$db->result_sets[] = array( array( 'id' => 'eligible' ) );
		$GLOBALS['wpdb']   = $db;

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'ineligible participant' );
		( new ReflectionMethod( Settings::class, 'participant_order' ) )->invoke(
			null,
			array( 'eligible', 'inactive' ),
			'cbsConductorOrder',
			'is_approved_cbs',
			'CBS conductor order contains an ineligible participant.'
		);
	}

	public function test_rule_order_decoder_accepts_only_a_bounded_unique_id_list(): void {
		$method = new ReflectionMethod( Settings::class, 'assignment_order_value_for_rules' );

		self::assertSame( array( 'person-a', 'person-b' ), $method->invoke( null, '["person-a","person-b"]' ) );

		foreach (
			array(
				'["person-a","person-a"]',
				'{"not":"a list"}',
				'["valid","bad id"]',
				'{broken',
				wp_json_encode( array_fill( 0, 101, 'person-a' ), JSON_THROW_ON_ERROR ),
			) as $encoded
		) {
			try {
				$method->invoke( null, $encoded );
				self::fail( 'Expected malformed assignment rotation storage to fail closed.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'storage is invalid', $error->getMessage() );
			}
		}
	}

	public function test_assignment_rotation_revision_is_stable_and_order_sensitive(): void {
		$method = new ReflectionMethod( Settings::class, 'assignment_rotation_revision' );
		$first  = $method->invoke( null, array( 'chair-a', 'chair-b' ), array( 'cbs-a' ) );

		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $first );
		self::assertSame( $first, $method->invoke( null, array( 'chair-a', 'chair-b' ), array( 'cbs-a' ) ) );
		self::assertNotSame( $first, $method->invoke( null, array( 'chair-b', 'chair-a' ), array( 'cbs-a' ) ) );
		self::assertNotSame( $first, $method->invoke( null, array( 'chair-a', 'chair-b' ), array( 'cbs-b' ) ) );
	}

	public function test_general_settings_writer_rejects_independently_managed_rotations(): void {
		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'independently managed' );
		Settings::put( array( 'chairmanOrder' => array() ) );
	}

	public function test_settings_and_route_contracts_include_both_rotation_orders(): void {
		$settings = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Settings.php' );
		$routes   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );

		self::assertStringContainsString( "'cbsConductorOrder'", $settings );
		self::assertStringContainsString( "\$out['assignmentRotationCandidates']", $settings );
		self::assertStringContainsString( "\$out['assignmentRotationRevision']", $settings );
		self::assertStringContainsString( 'public static function put_assignment_rotations', $settings );
		self::assertStringContainsString( 'public static function assignment_orders_for_rules()', $settings );
		self::assertMatchesRegularExpression( "/'chairman'\\s+=> array\\(\\)/", $settings );
		self::assertStringContainsString( "'cbsConductor' => array()", $settings );
		self::assertStringContainsString( "'/settings/assignment-rotations'", $routes );
		self::assertStringContainsString( "'chairmanOrder', 'cbsConductorOrder', 'counselorOrder', 'expectedRevision'", $routes );
	}
}
