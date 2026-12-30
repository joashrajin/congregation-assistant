<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsSupportRoleScopeGuardWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var array<string,array<string,mixed>>|null */
	public ?array $stored_roles = null;
	/** @var list<string> */
	public array $assigned_roles = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<mixed> */
	public array $last_prepared_args = array();
	public bool $fail_settings_read = false;
	public bool $fail_assignment_read = false;

	public function prepare( string $query, mixed ...$args ): string {
		$this->last_prepared_args = $args;
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( $this->fail_settings_read ) {
			$this->last_error = 'forced support-role settings read failure';
			return null;
		}
		if ( null === $this->stored_roles ) {
			return array();
		}
		return array(
			array(
				'setting_value' => wp_json_encode( $this->stored_roles, JSON_THROW_ON_ERROR ),
				'is_encrypted'  => 0,
			),
		);
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( $this->fail_assignment_read ) {
			$this->last_error = 'forced support-role assignment read failure';
			return null;
		}
		$changed_roles = array_slice( $this->last_prepared_args, 1 );
		foreach ( $this->assigned_roles as $assigned_role ) {
			if ( in_array( $assigned_role, $changed_roles, true ) ) {
				return $assigned_role;
			}
		}
		return null;
	}
}

final class SettingsSupportRoleScopeSafetyTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_harmless_definition_edits_and_an_unassigned_new_role_remain_allowed(): void {
		$current                         = $this->default_roles();
		$proposed                        = $current;
		$proposed['hallAttendant']       = array_merge(
			$proposed['hallAttendant'],
			array(
				'label'         => 'Welcome attendant',
				'enabled'       => false,
				'approvalField' => 'is_approved_parking_attendant',
				'kind'          => 'welcome',
				'section'       => 'sound',
				'genders'       => array( 'M', 'F' ),
				'cooldownWeeks' => 6,
			)
		);
		$proposed['newrole']             = $proposed['hallAttendant'];
		$proposed['newrole']['enabled']  = true;
		$proposed['newrole']['meetingScope'] = 'midweek';

		$db                 = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles   = $current;
		$db->assigned_roles = array( 'hallAttendant' );

		$this->invoke_guard( $db, $proposed );

		self::assertCount( 2, $db->queries );
		self::assertStringContainsString( 'BINARY role IN', $db->queries[1] );
		self::assertContains( 'newrole', $db->last_prepared_args );
		self::assertNotContains( 'hallAttendant', array_slice( $db->last_prepared_args, 1 ) );
	}

	public function test_assigned_exact_role_rejects_an_effective_scope_change(): void {
		$current                                      = $this->default_roles();
		$proposed                                     = $current;
		$proposed['hallAttendant']['meetingScope']    = 'midweek';
		$db                                           = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles                             = $current;
		$db->assigned_roles                           = array( 'hallAttendant' );

		try {
			$this->invoke_guard( $db, $proposed );
			self::fail( 'Expected an assigned role scope change to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'support_role_scope_locked', $error->error_code() );
			self::assertStringContainsString( 'already has saved assignments', $error->getMessage() );
		}
	}

	public function test_unassigned_role_scope_change_remains_allowed(): void {
		$current                                   = $this->default_roles();
		$proposed                                  = $current;
		$proposed['hallAttendant']['meetingScope'] = 'weekend';
		$db                                        = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles                          = $current;
		$db->assigned_roles                        = array( 'soundControl1' );

		$this->invoke_guard( $db, $proposed );

		self::assertCount( 2, $db->queries );
	}

	public function test_removing_an_assigned_custom_role_cannot_restore_unknown_both_scope(): void {
		$current                                     = $this->default_roles();
		$current['customrole']                       = $current['hallAttendant'];
		$current['customrole']['meetingScope']       = 'midweek';
		$proposed                                    = $current;
		unset( $proposed['customrole'] );
		$db                                          = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles                            = $current;
		$db->assigned_roles                          = array( 'customrole' );

		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'already has saved assignments' );
		$this->invoke_guard( $db, $proposed );
	}

	public function test_reintroducing_an_assigned_unknown_role_with_narrower_scope_is_rejected_exactly(): void {
		$current                                      = $this->default_roles();
		$proposed                                     = $current;
		$proposed['historicalrole']                   = $current['hallAttendant'];
		$proposed['historicalrole']['meetingScope']   = 'weekend';

		$exact                 = new SettingsSupportRoleScopeGuardWpdb();
		$exact->stored_roles   = $current;
		$exact->assigned_roles = array( 'historicalrole' );
		try {
			$this->invoke_guard( $exact, $proposed );
			self::fail( 'Expected an exact historical role assignment to block reinterpretation.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'support_role_scope_locked', $error->error_code() );
		}

		$different_case                 = new SettingsSupportRoleScopeGuardWpdb();
		$different_case->stored_roles   = $current;
		$different_case->assigned_roles = array( 'historicalRole' );
		$this->invoke_guard( $different_case, $proposed );
	}

	public function test_unknown_role_reintroduced_with_both_scope_needs_no_assignment_probe(): void {
		$current                                    = $this->default_roles();
		$proposed                                   = $current;
		$proposed['historicalrole']                 = $current['hallAttendant'];
		$proposed['historicalrole']['meetingScope'] = 'both';
		$db                                         = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles                           = $current;
		$db->assigned_roles                         = array( 'historicalrole' );

		$this->invoke_guard( $db, $proposed );

		self::assertCount( 1, $db->queries );
	}

	public function test_assignment_probe_failure_aborts_the_scope_change(): void {
		$current                                   = $this->default_roles();
		$proposed                                  = $current;
		$proposed['hallAttendant']['meetingScope'] = 'midweek';
		$db                                        = new SettingsSupportRoleScopeGuardWpdb();
		$db->stored_roles                          = $current;
		$db->fail_assignment_read                  = true;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not be checked safely' );
		$this->invoke_guard( $db, $proposed );
	}

	public function test_put_runs_scope_guard_inside_transaction_before_setting_writes(): void {
		$reflection = new ReflectionMethod( Settings::class, 'put' );
		$source     = file( (string) $reflection->getFileName() );
		$body       = implode(
			'',
			array_slice(
				is_array( $source ) ? $source : array(),
				$reflection->getStartLine() - 1,
				$reflection->getEndLine() - $reflection->getStartLine() + 1
			)
		);
		$transaction = strpos( $body, 'Db::transaction(' );
		$guard       = strpos( $body, 'self::assert_support_role_scope_change_allowed( $input, $table )' );
		$write       = strpos( $body, "'INSERT INTO %i (setting_key, setting_value" );

		self::assertIsInt( $transaction );
		self::assertIsInt( $guard );
		self::assertIsInt( $write );
		self::assertTrue( $transaction < $guard && $guard < $write );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private function default_roles(): array {
		$roles = Congregation_Profile::defaults()['supportRoles'] ?? array();
		self::assertIsArray( $roles );
		return $roles;
	}

	/**
	 * @param SettingsSupportRoleScopeGuardWpdb   $db       Database double.
	 * @param array<string,array<string,mixed>>   $proposed Proposed support-role definitions.
	 */
	private function invoke_guard( SettingsSupportRoleScopeGuardWpdb $db, array $proposed ): void {
		$GLOBALS['wpdb'] = $db;
		( new ReflectionMethod( Settings::class, 'assert_support_role_scope_change_allowed' ) )->invoke(
			null,
			array( 'supportRoles' => $proposed ),
			'wp_clm_settings'
		);
	}
}
