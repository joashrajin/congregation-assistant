<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Roles;
use PHPUnit\Framework\TestCase;

final class SettingsCalendarGuardWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var array<string,mixed> */
	public array $settings = array();
	/** @var array<string,list<array<string,mixed>>> */
	public array $table_rows = array();
	/** @var list<string> */
	public array $checked_tables = array();
	/** @var list<array<string,mixed>> */
	public array $assigned_schedule_weeks = array();
	/** @var list<array<string,mixed>> */
	public array $support_rows = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	public ?string $fail_table = null;
	public bool $fail_settings_read = false;
	/** @var list<mixed> */
	private array $prepared_args = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args = $args;
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		if ( $this->fail_settings_read ) {
			$this->last_error = 'forced settings read failure';
			return null;
		}
		if ( str_contains( $query, 'AS support_midweek' ) ) {
			$weeks = array();
			foreach ( $this->support_rows as $row ) {
				$id = (string) ( $row['id'] ?? '' );
				if ( ! isset( $weeks[ $id ] ) ) {
					$weeks[ $id ] = $row + array( 'support_midweek' => 0 );
				}
				if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'midweek' ) ) {
					$weeks[ $id ]['support_midweek'] = 1;
				}
			}
			ksort( $weeks, SORT_STRING );
			return array_slice( array_values( $weeks ), 0, 1001 );
		}
		if ( str_contains( $query, 'INNER JOIN %i sa' ) ) {
			return $this->support_rows;
		}
		if ( str_contains( $query, 'WHERE EXISTS' ) ) {
			return $this->assigned_schedule_weeks;
		}
		if ( str_contains( $query, 'WHERE end_date >= %s' ) ) {
			return $this->events;
		}
		$rows = array();
		foreach ( array_slice( $this->prepared_args, 1 ) as $key ) {
			if ( is_string( $key ) && array_key_exists( $key, $this->settings ) ) {
				$rows[] = array(
					'setting_key'   => $key,
					'setting_value' => wp_json_encode( $this->settings[ $key ], JSON_THROW_ON_ERROR ),
					'is_encrypted'  => 0,
				);
			}
		}
		return $rows;
	}

	public function get_var( string $query ): mixed {
		unset( $query );
		$table                  = (string) ( $this->prepared_args[0] ?? '' );
		$this->checked_tables[] = $table;
		if ( $table === $this->fail_table ) {
			$this->last_error = 'forced dependent-data read failure';
			return null;
		}
		$row = $this->table_rows[ $table ][0] ?? null;
		return is_array( $row ) ? ( $row['id'] ?? null ) : null;
	}
}

final class SettingsCalendarSafetyTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		Congregation_Profile::reset();
	}

	public function test_partial_put_ignores_unrelated_keys_and_unchanged_days(): void {
		$db           = new SettingsCalendarGuardWpdb();
		$db->settings = array(
			'midweekMeetingDay'      => 'thursday',
			'circuitVisitMeetingDay' => 'tuesday',
			'weekendMeetingDay'      => 'sunday',
		);

		$this->invoke_guard( $db, array( 'congregationName' => 'Example' ) );
		self::assertSame( array(), $db->checked_tables );

		$this->invoke_guard( $db, array( 'midweekMeetingDay' => 'thursday' ) );
		self::assertSame( array(), $db->checked_tables );
	}

	public function test_missing_default_rows_are_unchanged_without_schedule_probes(): void {
		$db = new SettingsCalendarGuardWpdb();

		$this->invoke_guard(
			$db,
			array(
				'midweekMeetingDay'      => 'thursday',
				'circuitVisitMeetingDay' => 'tuesday',
				'weekendMeetingDay'      => 'sunday',
			)
		);

		self::assertSame( array(), $db->checked_tables );
	}

	public function test_legacy_weekend_tuesday_profile_can_resave_its_visible_fallback_with_existing_weeks(): void {
		$db           = new SettingsCalendarGuardWpdb();
		$db->settings = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'tuesday',
		);
		$db->table_rows['wp_clm_meeting_weeks'] = array( array( 'id' => 'week-existing' ) );

		$this->invoke_guard(
			$db,
			array(
				'midweekMeetingDay'      => 'thursday',
				'circuitVisitMeetingDay' => 'thursday',
				'weekendMeetingDay'      => 'tuesday',
			)
		);

		self::assertSame( array(), $db->checked_tables );
	}

	public function test_fresh_install_can_configure_both_meeting_days(): void {
		$db = new SettingsCalendarGuardWpdb();

		$this->invoke_guard(
			$db,
			array(
				'midweekMeetingDay'      => 'tuesday',
				'circuitVisitMeetingDay' => 'wednesday',
				'weekendMeetingDay'      => 'saturday',
			)
		);

		self::assertSame(
			array(
				'wp_clm_meeting_weeks',
				'wp_clm_support_assignments',
				'wp_clm_public_talks',
			),
			$db->checked_tables
		);
	}

	public function test_existing_single_date_and_range_weeks_block_calendar_changes(): void {
		foreach ( array( 'SEPTEMBER 3', 'AUGUST 31–SEPTEMBER 6' ) as $week_date ) {
			$db = new SettingsCalendarGuardWpdb();
			$db->table_rows['wp_clm_meeting_weeks'] = array(
				array(
					'id'        => 'week-existing',
					'week_date' => $week_date,
				),
			);

			try {
				$this->invoke_guard( $db, array( 'midweekMeetingDay' => 'tuesday' ) );
				self::fail( 'Expected persisted meeting-week data to lock meeting days.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'meeting_days_locked', $error->error_code() );
				self::assertStringContainsString( 'cannot be changed', $error->getMessage() );
			}
		}
	}

	public function test_existing_unassigned_schedule_allows_new_circuit_visit_day_configuration(): void {
		$db = new SettingsCalendarGuardWpdb();
		$db->table_rows['wp_clm_meeting_weeks'] = array( array( 'id' => 'week-existing' ) );

		$this->invoke_guard( $db, array( 'circuitVisitMeetingDay' => 'wednesday' ) );
		self::assertSame( array(), $db->checked_tables );
	}

	public function test_assigned_circuit_visit_week_blocks_operational_day_change(): void {
		$db = new SettingsCalendarGuardWpdb();
		$db->assigned_schedule_weeks = array(
			array(
				'id'        => 'week-assigned',
				'week_date' => 'AUGUST 5-11',
				'month'     => 8,
				'year'      => 2030,
			),
		);
		$db->events = array(
			array(
				'id'         => 'visit-1',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit visit',
				'start_date' => '2030-08-05',
				'end_date'   => '2030-08-11',
			),
		);

		try {
			$this->invoke_guard( $db, array( 'circuitVisitMeetingDay' => 'wednesday' ) );
			self::fail( 'Expected an assigned circuit-visit week to retain its operational date.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
			self::assertSame(
				'The midweek meeting on Tuesday 6 August 2030 would move to Wednesday 7 August 2030, but people are still assigned in its programme. Remove them there first, then try again.',
				$error->getMessage()
			);
		}
	}

	public function test_cancelling_type_change_cannot_reinterpret_an_assigned_event_week(): void {
		$db = new SettingsCalendarGuardWpdb();
		$db->assigned_schedule_weeks = array(
			array(
				'id'        => 'week-assigned',
				'week_date' => 'AUGUST 5-11',
				'month'     => 8,
				'year'      => 2030,
			),
		);
		$db->events = array(
			array(
				'id'         => 'special-week',
				'type'       => 'other',
				'label'      => 'Special week',
				'start_date' => '2030-08-05',
				'end_date'   => '2030-08-11',
			),
		);

		try {
			$this->invoke_guard(
				$db,
				array( 'cancellingEventTypes' => array( 'assembly', 'convention', 'other' ) )
			);
			self::fail( 'Expected cancellation policy changes to protect saved assignments.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
	}

	public function test_support_data_blocks_both_days_and_public_talks_block_weekend_only(): void {
		$support = new SettingsCalendarGuardWpdb();
		$support->table_rows['wp_clm_support_assignments'] = array( array( 'id' => 'support-existing' ) );
		try {
			$this->invoke_guard( $support, array( 'midweekMeetingDay' => 'tuesday' ) );
			self::fail( 'Expected persisted support data to lock meeting days.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'meeting_days_locked', $error->error_code() );
		}

		$talk = new SettingsCalendarGuardWpdb();
		$talk->table_rows['wp_clm_public_talks'] = array( array( 'id' => 'talk-existing' ) );
		try {
			$this->invoke_guard( $talk, array( 'weekendMeetingDay' => 'saturday' ) );
			self::fail( 'Expected persisted public-talk data to lock the weekend day.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'meeting_days_locked', $error->error_code() );
		}

		$midweek_only = new SettingsCalendarGuardWpdb();
		$midweek_only->table_rows['wp_clm_public_talks'] = array( array( 'id' => 'talk-existing' ) );
		$this->invoke_guard( $midweek_only, array( 'midweekMeetingDay' => 'tuesday' ) );
		self::assertSame(
			array( 'wp_clm_meeting_weeks', 'wp_clm_support_assignments' ),
			$midweek_only->checked_tables
		);

		$circuit_only = new SettingsCalendarGuardWpdb();
		$circuit_only->table_rows['wp_clm_public_talks'] = array( array( 'id' => 'talk-existing' ) );
		$this->invoke_guard( $circuit_only, array( 'circuitVisitMeetingDay' => 'wednesday' ) );
		self::assertSame( array(), $circuit_only->checked_tables );
	}

	public function test_dependent_data_checks_fail_closed(): void {
		$db             = new SettingsCalendarGuardWpdb();
		$db->fail_table = 'wp_clm_support_assignments';

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not be checked safely' );
		$this->invoke_guard( $db, array( 'midweekMeetingDay' => 'tuesday' ) );
	}

	public function test_put_runs_guard_inside_transaction_before_any_setting_write(): void {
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
		$digest      = strpos( $body, 'Support_Digest_Lock::with(' );
		$profile     = strpos( $body, 'Congregation_Profile::reset()', $digest ?: 0 );
		$transaction = strpos( $body, 'Db::transaction(' );
		$guard       = strpos( $body, 'self::assert_calendar_day_change_allowed( $input, $table )' );
		$write       = strpos( $body, "'INSERT INTO %i (setting_key, setting_value" );

		self::assertIsInt( $digest );
		self::assertIsInt( $profile );
		self::assertIsInt( $transaction );
		self::assertIsInt( $guard );
		self::assertIsInt( $write );
		self::assertTrue( $digest < $profile && $profile < $transaction );
		self::assertTrue( $transaction < $guard && $guard < $write );
	}

	/**
	 * Invoke the transactional meeting-day guard.
	 *
	 * @param SettingsCalendarGuardWpdb $db    Database double.
	 * @param array<string,mixed>       $input Partial settings payload.
	 */
	private function invoke_guard( SettingsCalendarGuardWpdb $db, array $input ): void {
		$GLOBALS['wpdb'] = $db;
		( new ReflectionMethod( Settings::class, 'assert_calendar_day_change_allowed' ) )->invoke(
			null,
			$input,
			'wp_clm_settings'
		);
	}
}
