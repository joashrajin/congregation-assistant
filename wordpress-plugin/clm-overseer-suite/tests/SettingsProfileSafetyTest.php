<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsProfileSafetyWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<array<string,mixed>> */
	public array $profile_rows = array();
	public int $fail_result_call = 0;
	public int $result_calls     = 0;
	/** @var list<mixed> */
	private array $prepared_args = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args = $args;
		return $query;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		unset( $query );
		return array( 1 );
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $query, $output );
		++$this->result_calls;
		if ( $this->fail_result_call === $this->result_calls ) {
			$this->last_error = 'forced settings read failure';
			return null;
		}

		$keys = array_slice( $this->prepared_args, 1 );
		return in_array( 'midweekMeetingDay', $keys, true ) ? $this->profile_rows : array();
	}
}

final class SettingsProfileSafetyTest extends TestCase {
	private mixed $original_wpdb;
	private mixed $original_profile_override;
	private bool $had_profile_override;
	private int $original_user_id;
	private const USER_ID = 9917;

	protected function setUp(): void {
		$this->original_wpdb             = $GLOBALS['wpdb'];
		$this->had_profile_override      = array_key_exists( 'clm_test_congregation_profile', $GLOBALS );
		$this->original_profile_override = $GLOBALS['clm_test_congregation_profile'] ?? null;
		$this->original_user_id          = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		unset( $GLOBALS['clm_test_congregation_profile'] );
		Congregation_Profile::reset();

		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array(
				'clm_manage_security' => true,
				'clm_access_console'  => true,
			)
		);
		$GLOBALS['clm_test_current_user_id'] = self::USER_ID;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->original_wpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ] );
		if ( $this->had_profile_override ) {
			$GLOBALS['clm_test_congregation_profile'] = $this->original_profile_override;
		} else {
			unset( $GLOBALS['clm_test_congregation_profile'] );
		}
		Congregation_Profile::reset();
	}

	public function test_settings_get_fails_when_the_non_profile_database_read_fails(): void {
		$db                   = new SettingsProfileSafetyWpdb();
		$db->fail_result_call = 2;
		$GLOBALS['wpdb']      = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Settings could not be read safely.' );
		Settings::get();
	}

	public function test_settings_get_rejects_an_encrypted_profile_row(): void {
		$db               = new SettingsProfileSafetyWpdb();
		$db->profile_rows = array(
			array(
				'setting_key'   => 'midweekMeetingDay',
				'setting_value' => '"thursday"',
				'is_encrypted'  => 1,
			),
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'not stored safely' );
		Settings::get();
	}

	public function test_mail_metadata_retention_has_an_explicit_ninety_day_default(): void {
		$GLOBALS['wpdb'] = new SettingsProfileSafetyWpdb();

		$settings = Settings::get();

		self::assertSame( 90, $settings['mailMetadataRetentionDays'] );
	}

	public function test_mail_metadata_retention_validation_uses_the_documented_bounds(): void {
		$validate = new ReflectionMethod( Settings::class, 'validate' );
		self::assertSame( 90, $validate->invoke( null, 'mailMetadataRetentionDays', 90 ) );
		self::assertSame( 3650, $validate->invoke( null, 'mailMetadataRetentionDays', 3650 ) );

		try {
			$validate->invoke( null, 'mailMetadataRetentionDays', 89 );
			self::fail( 'Expected the mail metadata retention lower bound to be enforced.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'invalid_request', $error->error_code() );
		}
	}

	public function test_settings_exposes_and_validates_the_current_circuit_overseer_profile_value(): void {
		$GLOBALS['wpdb'] = new SettingsProfileSafetyWpdb();
		$settings        = Settings::get();

		self::assertArrayHasKey( 'circuitOverseerName', $settings );
		self::assertSame( '', $settings['circuitOverseerName'] );

		$validate = new ReflectionMethod( Settings::class, 'validate' );
		self::assertSame( 'Current Overseer', $validate->invoke( null, 'circuitOverseerName', ' Current Overseer ' ) );

		$this->expectException( Domain_Error::class );
		$validate->invoke( null, 'circuitOverseerName', array( 'not', 'text' ) );
	}

	public function test_current_circuit_overseer_is_wired_through_settings_rest_and_admin_contracts(): void {
		$plugin = dirname( __DIR__ );
		$routes = (string) file_get_contents( $plugin . '/includes/Rest/Routes.php' );
		$client = (string) file_get_contents( $plugin . '/assets/admin-app.js' );

		self::assertStringContainsString( "'congregationName', 'circuitOverseerName'", $routes );
		self::assertStringContainsString( "input('circuitOverseerName', data.circuitOverseerName || ''", $client );
		self::assertStringContainsString( 'circuitOverseerName: form.elements.circuitOverseerName.value', $client );
		self::assertStringContainsString( 'New circuit-visit events copy this name into their own program details', $client );
	}

	public function test_territory_map_starting_view_is_wired_through_settings_rest_and_admin_contracts(): void {
		$GLOBALS['wpdb'] = new SettingsProfileSafetyWpdb();
		$settings        = Settings::get();
		self::assertArrayHasKey( 'territoryMapDefaultView', $settings );
		self::assertNull( $settings['territoryMapDefaultView'] );

		$validate = new ReflectionMethod( Settings::class, 'validate' );
		self::assertSame(
			array( 'lat' => 6.5244, 'lng' => 3.3792, 'zoom' => 12 ),
			$validate->invoke( null, 'territoryMapDefaultView', array( 'lat' => 6.5244, 'lng' => 3.3792, 'zoom' => 12 ) )
		);
		self::assertNull( $validate->invoke( null, 'territoryMapDefaultView', null ) );

		$plugin = dirname( __DIR__ );
		$routes = (string) file_get_contents( $plugin . '/includes/Rest/Routes.php' );
		$client = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		self::assertStringContainsString( "'hallCongregations', 'territoryMapDefaultView' ), 65536", $routes );
		self::assertStringContainsString( "input('territoryMapLatitude', territoryMapStartingView?.lat ?? ''", $client );
		self::assertStringContainsString( "input('territoryMapLongitude', territoryMapStartingView?.lng ?? ''", $client );
		self::assertStringContainsString( "input('territoryMapZoom', territoryMapStartingView?.zoom ?? 13", $client );
		self::assertStringContainsString( "\t\t\t\tterritoryMapDefaultView,\n", $client );

		$this->expectException( Domain_Error::class );
		$validate->invoke( null, 'territoryMapDefaultView', array( 'lat' => 0, 'lng' => 0 ) );
	}

	public function test_mail_metadata_retention_is_wired_through_the_rest_and_admin_contracts(): void {
		$plugin = dirname( __DIR__ );
		$routes = (string) file_get_contents( $plugin . '/includes/Rest/Routes.php' );
		$client = (string) file_get_contents( $plugin . '/assets/admin-app.js' );

		self::assertStringContainsString( "'auditRetentionDays', 'mailMetadataRetentionDays', 'inviteRetentionDays'", $routes );
		self::assertStringContainsString( "input('mailMetadataRetentionDays', data.mailMetadataRetentionDays ?? 90", $client );
		self::assertStringContainsString( 'mailMetadataRetentionDays: Number(form.elements.mailMetadataRetentionDays.value)', $client );
	}

	public function test_ui_preferences_rejects_a_malformed_profile_row(): void {
		$db               = new SettingsProfileSafetyWpdb();
		$db->profile_rows = array(
			array(
				'setting_key'   => 'weekendMeetingDay',
				'setting_value' => '{not-json',
				'is_encrypted'  => 0,
			),
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'workflow setting is invalid' );
		Settings::ui_preferences();
	}

	public function test_ui_preferences_fails_when_its_database_read_fails(): void {
		$db                   = new SettingsProfileSafetyWpdb();
		$db->fail_result_call = 2;
		$GLOBALS['wpdb']      = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'preferences could not be read safely' );
		Settings::ui_preferences();
	}

	public function test_partial_profile_update_merges_fresh_stored_values_before_checking_invariants(): void {
		$db               = new SettingsProfileSafetyWpdb();
		$db->profile_rows = $this->meeting_day_rows( 'thursday', 'sunday' );
		$GLOBALS['wpdb']  = $db;

		// Prime the request-local cache, then simulate a completed write from another
		// request before this settings mutation acquires its coordination lock.
		Congregation_Profile::values();
		$db->profile_rows = $this->meeting_day_rows( 'tuesday', 'saturday' );

		try {
			( new ReflectionMethod( Settings::class, 'assert_profile_update_valid' ) )->invoke(
				null,
				array( 'weekendMeetingDay' => 'tuesday' )
			);
			self::fail( 'Expected the partial update to overlap the freshly stored midweek day.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'meeting_days_overlap', $error->error_code() );
		}

		self::assertSame( 2, $db->result_calls );
	}

	public function test_put_checks_merged_profile_before_calendar_guard_and_setting_writes(): void {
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
		$profile = strpos( $body, 'self::assert_profile_update_valid( $input )' );
		$guard   = strpos( $body, 'self::assert_calendar_day_change_allowed( $input, $table )' );
		$write   = strpos( $body, "'INSERT INTO %i (setting_key, setting_value" );

		self::assertIsInt( $profile );
		self::assertIsInt( $guard );
		self::assertIsInt( $write );
		self::assertTrue( $profile < $guard && $guard < $write );
	}

	/**
	 * @return list<array{setting_key:string,setting_value:string,is_encrypted:int}>
	 */
	private function meeting_day_rows( string $midweek, string $weekend ): array {
		return array(
			array(
				'setting_key'   => 'midweekMeetingDay',
				'setting_value' => wp_json_encode( $midweek, JSON_THROW_ON_ERROR ),
				'is_encrypted'  => 0,
			),
			array(
				'setting_key'   => 'weekendMeetingDay',
				'setting_value' => wp_json_encode( $weekend, JSON_THROW_ON_ERROR ),
				'is_encrypted'  => 0,
			),
		);
	}
}
