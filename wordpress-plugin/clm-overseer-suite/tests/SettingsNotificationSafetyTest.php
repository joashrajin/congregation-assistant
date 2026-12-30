<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsNotificationSafetyWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	public ?string $fail_key = null;
	/** @var list<string> */
	public array $queries = array();
	/** @var list<mixed> */
	private array $prepared_args = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args = $args;
		return $query;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		$key             = (string) ( $this->prepared_args[1] ?? '' );
		if ( $key === $this->fail_key ) {
			$this->last_error = 'forced notification-setting read failure';
			return null;
		}
		return $this->rows[ $key ] ?? null;
	}
}

final class SettingsNotificationSafetyTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_missing_rows_use_reviewed_defaults_under_a_row_lock(): void {
		$db             = new SettingsNotificationSafetyWpdb();
		$GLOBALS['wpdb'] = $db;

		$value = $this->read_locked( 'supportDigestEnabled', false );

		self::assertFalse( $value );
		self::assertCount( 1, $db->queries );
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );
	}

	public function test_partial_digest_write_aborts_when_existing_enabled_state_cannot_be_read(): void {
		$db             = new SettingsNotificationSafetyWpdb();
		$db->fail_key   = 'supportDigestEnabled';
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not be locked safely' );
		$this->read_state( array( 'supportDigestRecipientUserId' => 0 ) );
	}

	public function test_replaced_digest_field_still_aborts_when_its_row_lock_read_fails(): void {
		$db             = new SettingsNotificationSafetyWpdb();
		$db->fail_key   = 'supportDigestHour';
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not be locked safely' );
		$this->read_state( array( 'supportDigestHour' => 20 ) );
	}

	public function test_obsolete_stored_digest_hour_can_be_repaired_by_an_explicit_valid_value(): void {
		$db = new SettingsNotificationSafetyWpdb();
		$db->rows['supportDigestHour'] = array(
			'setting_value' => '23',
			'is_encrypted'  => 0,
		);
		$GLOBALS['wpdb'] = $db;

		$state = $this->read_state( array( 'supportDigestHour' => 20 ) );

		self::assertSame( 20, $state['digestConfig']['supportDigestHour'] );
	}

	public function test_explicit_replacement_can_repair_a_malformed_digest_field(): void {
		$db = new SettingsNotificationSafetyWpdb();
		$db->rows['supportDigestSections'] = array(
			'setting_value' => '{not-json',
			'is_encrypted'  => 1,
		);
		$GLOBALS['wpdb'] = $db;

		$state = $this->read_state( array( 'supportDigestSections' => array( 'sound' ) ) );

		self::assertSame( array( 'sound' ), $state['digestConfig']['supportDigestSections'] );
	}

	public function test_malformed_untouched_digest_field_still_aborts_the_merge(): void {
		$db = new SettingsNotificationSafetyWpdb();
		$db->rows['supportDigestSections'] = array(
			'setting_value' => '{not-json',
			'is_encrypted'  => 0,
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'stored notification setting is invalid' );
		$this->read_state( array( 'supportDigestHour' => 20 ) );
	}

	public function test_malformed_encrypted_and_wrong_shape_values_abort_partial_digest_merges(): void {
		$invalid_rows = array(
			array(
				'setting_value' => '{not-json',
				'is_encrypted'  => 0,
			),
			array(
				'setting_value' => 'true',
				'is_encrypted'  => 1,
			),
			array(
				'setting_value' => '"true"',
				'is_encrypted'  => 0,
			),
			array(
				'setting_value' => '{"security":true}',
				'is_encrypted'  => 0,
			),
		);

		foreach ( $invalid_rows as $index => $row ) {
			$db        = new SettingsNotificationSafetyWpdb();
			$key       = 3 === $index ? 'supportDigestSections' : 'supportDigestEnabled';
			$db->rows[ $key ] = $row;
			$GLOBALS['wpdb']  = $db;
			try {
				$this->read_state( array( 'supportDigestHour' => 10 ) );
				self::fail( 'Expected invalid persisted notification settings to abort the merge.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'stored notification setting is invalid', $error->getMessage() );
			}
		}
	}

	public function test_valid_stored_values_are_decoded_and_normalized_before_merge(): void {
		$db = new SettingsNotificationSafetyWpdb();
		$db->rows = array(
			'talkRemindersEnabled' => array(
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
			'supportDigestHour'     => array(
				'setting_value' => '12',
				'is_encrypted'  => 0,
			),
			'supportDigestSections' => array(
				'setting_value' => '["sound","security"]',
				'is_encrypted'  => 0,
			),
		);
		$GLOBALS['wpdb'] = $db;

		self::assertTrue( $this->read_locked( 'talkRemindersEnabled', false ) );
		self::assertSame( 12, $this->read_locked( 'supportDigestHour', 8 ) );
		self::assertSame(
			array( 'security', 'sound' ),
			$this->read_locked( 'supportDigestSections', array( 'security', 'sound' ) )
		);
	}

	public function test_reminder_toggle_uses_the_locked_previous_boolean_for_audit_state(): void {
		$db = new SettingsNotificationSafetyWpdb();
		$db->rows['talkRemindersEnabled'] = array(
			'setting_value' => 'true',
			'is_encrypted'  => 0,
		);
		$GLOBALS['wpdb'] = $db;

		$state = $this->read_state( array( 'talkRemindersEnabled' => false ) );

		self::assertTrue( $state['previousRemindersEnabled'] );
		self::assertFalse( $state['previousDigestEnabled'] );
	}

	public function test_put_reads_locked_notification_state_before_merging_and_writing(): void {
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
		$locked = strpos( $body, 'self::locked_notification_state(' );
		$merge  = strpos( $body, 'foreach ( $input as $key => $raw )' );
		$write  = strpos( $body, "'INSERT INTO %i (setting_key, setting_value" );

		self::assertIsInt( $locked );
		self::assertIsInt( $merge );
		self::assertIsInt( $write );
		self::assertTrue( $locked < $merge && $merge < $write );
	}

	private function read_locked( string $key, mixed $fallback ): mixed {
		return ( new ReflectionMethod( Settings::class, 'locked_notification_setting' ) )->invoke(
			null,
			'wp_clm_settings',
			$key,
			$fallback
		);
	}

	/**
	 * @param array<string,mixed> $input Partial settings request.
	 * @return array<string,mixed>
	 */
	private function read_state( array $input ): array {
		$state = ( new ReflectionMethod( Settings::class, 'locked_notification_state' ) )->invoke(
			null,
			'wp_clm_settings',
			$input
		);
		self::assertIsArray( $state );
		return $state;
	}
}
