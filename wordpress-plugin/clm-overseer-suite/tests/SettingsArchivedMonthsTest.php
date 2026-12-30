<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

final class SettingsArchivedMonthsTestWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var array<string,list<array<string,mixed>>> */
	public array $rows_by_key = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared    = array();
	public bool $fail_query   = false;
	public bool $return_null  = false;
	/** @var list<mixed> */
	private array $last_args  = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->last_args  = array_values( $args );
		$this->prepared[] = array(
			'query' => $query,
			'args'  => $this->last_args,
		);
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $query, $output );
		if ( $this->fail_query ) {
			$this->last_error = 'forced archive read failure';
			return null;
		}
		if ( $this->return_null ) {
			return null;
		}
		$key = is_string( $this->last_args[1] ?? null ) ? $this->last_args[1] : '';
		return $this->rows_by_key[ $key ] ?? array();
	}
}

final class SettingsArchivedMonthsTest extends TestCase {
	private mixed $original_wpdb;
	private mixed $original_user_id;

	protected function setUp(): void {
		$this->original_wpdb    = $GLOBALS['wpdb'] ?? null;
		$this->original_user_id = $GLOBALS['clm_test_current_user_id'] ?? null;
		// Verify reader never requires clm_access_console.
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->original_wpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
	}

	public function test_rejects_non_allowlisted_setting_keys_without_querying_database(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$GLOBALS['wpdb'] = $db;

		foreach ( array( '', 'congregationName', 'supportSecurityPhone', 'scheduleArchivedMonths ', 'unknownKey' ) as $key ) {
			try {
				Settings::archived_months( $key );
				self::fail( 'Expected RuntimeException for key: ' . $key );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Archive setting key is not allowed.', $error->getMessage() );
			}
		}

		self::assertSame( array(), $db->prepared );
	}

	public function test_reads_allowlisted_keys_lazily_and_returns_deduplicated_sorted_months(): void {
		$db                              = new SettingsArchivedMonthsTestWpdb();
		$db->rows_by_key                 = array(
			'scheduleArchivedMonths'        => array(
				array(
					'setting_value' => '["2030-11","2030-02","2030-11","2029-12"]',
					'is_encrypted'  => '0',
				),
			),
			'supportArchivedMonths'         => array(
				array(
					'setting_value' => '["2031-03","2028-09","2031-03"]',
					'is_encrypted'  => 0,
				),
			),
			'serviceScheduleArchivedMonths' => array(
				array(
					'setting_value' => '["2200-12","2000-01"]',
					'is_encrypted'  => '0',
				),
			),
		);
		$GLOBALS['wpdb']                 = $db;

		self::assertSame( array( '2029-12', '2030-02', '2030-11' ), Settings::archived_months( 'scheduleArchivedMonths' ) );
		self::assertSame( array( '2028-09', '2031-03' ), Settings::archived_months( 'supportArchivedMonths' ) );
		self::assertSame( array( '2000-01', '2200-12' ), Settings::archived_months( 'serviceScheduleArchivedMonths' ) );

		self::assertCount( 3, $db->prepared );
		foreach ( array( 'scheduleArchivedMonths', 'supportArchivedMonths', 'serviceScheduleArchivedMonths' ) as $index => $key ) {
			self::assertSame( 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 2', $db->prepared[ $index ]['query'] );
			self::assertSame( array( 'wp_clm_settings', $key ), $db->prepared[ $index ]['args'] );
		}
	}

	public function test_missing_row_returns_empty_array(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$GLOBALS['wpdb'] = $db;

		self::assertSame( array(), Settings::archived_months( 'scheduleArchivedMonths' ) );
		self::assertSame( array(), Settings::archived_months( 'supportArchivedMonths' ) );
		self::assertSame( array(), Settings::archived_months( 'serviceScheduleArchivedMonths' ) );
	}

	public function test_fails_closed_on_database_error_or_duplicate_rows(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$GLOBALS['wpdb'] = $db;

		$db->fail_query = true;
		try {
			Settings::archived_months( 'scheduleArchivedMonths' );
			self::fail( 'Expected RuntimeException on database error.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Archived schedule state could not be read safely.', $error->getMessage() );
		}

		$db->fail_query  = false;
		$db->last_error  = '';
		$db->return_null = true;
		try {
			Settings::archived_months( 'supportArchivedMonths' );
			self::fail( 'Expected RuntimeException on null result.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Support roster archive state could not be read safely.', $error->getMessage() );
		}

		$db->return_null = false;
		$db->rows_by_key = array(
			'serviceScheduleArchivedMonths' => array(
				array( 'setting_value' => '["2030-01"]', 'is_encrypted' => '0' ),
				array( 'setting_value' => '["2030-02"]', 'is_encrypted' => '0' ),
			),
		);
		try {
			Settings::archived_months( 'serviceScheduleArchivedMonths' );
			self::fail( 'Expected RuntimeException on duplicate rows.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Service schedule archive state could not be read safely.', $error->getMessage() );
		}
	}

	public function test_fails_closed_when_row_is_encrypted_or_flag_is_invalid(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$GLOBALS['wpdb'] = $db;

		foreach ( array( 1, '1', null, false, 'yes' ) as $flag ) {
			$db->rows_by_key = array(
				'supportArchivedMonths' => array(
					array(
						'setting_value' => '["2030-01"]',
						'is_encrypted'  => $flag,
					),
				),
			);
			try {
				Settings::archived_months( 'supportArchivedMonths' );
				self::fail( 'Expected RuntimeException for invalid is_encrypted flag.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Support roster archive state is not readable safely.', $error->getMessage() );
			}
		}
	}

	public function test_fails_closed_on_malformed_json_invalid_months_or_oversized_list(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$GLOBALS['wpdb'] = $db;

		$too_many = array();
		for ( $i = 0; $i < 121; ++$i ) {
			$year       = 2000 + intdiv( $i, 12 );
			$month      = ( $i % 12 ) + 1;
			$too_many[] = sprintf( '%04d-%02d', $year, $month );
		}

		$bad_payloads = array(
			'{not-json',
			'{"2030-01":true}',
			'["2030-13"]',
			'["1999-12"]',
			'["2201-01"]',
			'[203001]',
			json_encode( $too_many, JSON_THROW_ON_ERROR ),
		);

		foreach ( $bad_payloads as $payload ) {
			$db->rows_by_key = array(
				'serviceScheduleArchivedMonths' => array(
					array(
						'setting_value' => $payload,
						'is_encrypted'  => '0',
					),
				),
			);
			try {
				Settings::archived_months( 'serviceScheduleArchivedMonths' );
				self::fail( 'Expected RuntimeException for invalid archive payload.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Service schedule archive state is invalid.', $error->getMessage() );
				self::assertInstanceOf( Throwable::class, $error->getPrevious() );
			}
		}
	}

	public function test_domain_and_mobile_callers_delegate_and_receive_sorted_months(): void {
		$db              = new SettingsArchivedMonthsTestWpdb();
		$db->rows_by_key = array(
			'serviceScheduleArchivedMonths' => array(
				array( 'setting_value' => '["2030-09","2030-01","2030-09"]', 'is_encrypted' => '0' ),
			),
			'scheduleArchivedMonths'        => array(
				array( 'setting_value' => '["2030-08","2030-02","2030-08"]', 'is_encrypted' => '0' ),
			),
			'supportArchivedMonths'         => array(
				array( 'setting_value' => '["2030-07","2030-03","2030-07"]', 'is_encrypted' => '0' ),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$service_reader = new ReflectionMethod( Service_Schedule::class, 'archived_months' );
		$mobile_reader  = new ReflectionMethod( Mobile::class, 'schedule_archived_months' );
		$support_reader = new ReflectionMethod( Support_Roster::class, 'archived_support_months' );

		self::assertSame( array( '2030-01', '2030-09' ), $service_reader->invoke( null ) );
		self::assertSame( array( '2030-02', '2030-08' ), $mobile_reader->invoke( null ) );
		self::assertSame( array( '2030-03', '2030-07' ), $support_reader->invoke( null ) );
	}
}
