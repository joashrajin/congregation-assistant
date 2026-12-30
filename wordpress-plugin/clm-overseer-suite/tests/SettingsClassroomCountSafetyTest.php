<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsClassroomCountGuardWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** Stored classroomCount JSON, or null when the setting was never saved. */
	public ?string $stored    = null;
	/** @var list<array{classroom:string,id:string,week_date:string,month:int,year:int}> */
	public array $assigned    = array();
	/** @var list<string> */
	public array $queries     = array();
	public string $fail_query = '';
	/** @var list<mixed> */
	private array $prepared_args = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args = $args;
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		if ( str_contains( $query, 'SELECT setting_value,is_encrypted' ) ) {
			$this->queries[] = $query;
			if ( 'setting' === $this->fail_query ) {
				$this->last_error = 'forced setting read failure';
				return null;
			}
			return null === $this->stored ? array() : array(
				array(
					'setting_value' => $this->stored,
					'is_encrypted'  => '0',
				),
			);
		}
		if ( str_contains( $query, 'a.classroom IN' ) ) {
			$this->queries[] = $query;
			if ( 'assignments' === $this->fail_query ) {
				$this->last_error = 'forced assignment read failure';
				return null;
			}
			$weeks = array();
			foreach ( $this->assigned as $row ) {
				if ( in_array( $row['classroom'], array_slice( $this->prepared_args, 3 ), true ) ) {
					$weeks[ $row['id'] ] = array_diff_key( $row, array( 'classroom' => true ) );
				}
			}
			return array_values( $weeks );
		}
		// The congregation profile: no saved settings, so the default meeting days.
		return array();
	}
}

/** The site date is Tuesday, 1 January 2030. */
final class SettingsClassroomCountSafetyTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		Congregation_Profile::reset();
	}

	public function test_fewer_classrooms_are_refused_while_this_or_a_coming_week_uses_one_of_them(): void {
		$db           = new SettingsClassroomCountGuardWpdb();
		$db->stored   = '3';
		$db->assigned = array(
			$this->week( 'aux_2', 'w-3', 'JANUARY 14-20', 1, 2030 ),
			$this->week( 'aux_1', 'w-1', 'DECEMBER 31–JANUARY 6', 1, 2030 ),
			$this->week( 'aux_1', 'w-0', 'DECEMBER 24-30', 12, 2029 ),
		);

		$error = $this->refusal( $db, 1 );
		self::assertSame( 409, $error->status() );
		self::assertSame( 'classrooms_in_use', $error->error_code() );
		// This week comes first, the coming one after it, and the week that is over is left out.
		self::assertSame(
			'There are still assignments in a classroom you are removing, in the weeks of DECEMBER 31–JANUARY 6, JANUARY 14-20. Clear them in the schedule first, then choose fewer classrooms.',
			$error->getMessage()
		);
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );

		// Keeping the first auxiliary classroom only asks about the second.
		self::assertStringContainsString( 'in the week of JANUARY 14-20. Clear', $this->refusal( $db, 2 )->getMessage() );
		array_shift( $db->assigned );
		$this->invoke_guard( $db, array( 'classroomCount' => 2 ) );
	}

	public function test_a_long_list_of_weeks_is_cut_short(): void {
		$db         = new SettingsClassroomCountGuardWpdb();
		$db->stored = '2';
		for ( $year = 2031; $year <= 2040; ++$year ) {
			$monday         = new DateTimeImmutable( 'first monday of march ' . $year );
			$db->assigned[] = $this->week( 'aux_1', 'w-' . $year, 'MARCH ' . $monday->format( 'j' ) . '-' . $monday->modify( '+6 days' )->format( 'j' ), 3, $year );
		}

		$message = $this->refusal( $db, 1 )->getMessage();
		self::assertSame( 8, substr_count( $message, 'MARCH' ) );
		self::assertStringContainsString( ' and 2 more. Clear', $message );
	}

	public function test_weeks_that_are_over_or_have_no_readable_date_do_not_hold_the_setting(): void {
		$db           = new SettingsClassroomCountGuardWpdb();
		$db->stored   = '3';
		$db->assigned = array(
			$this->week( 'aux_1', 'w-0', 'DECEMBER 24-30', 12, 2029 ),
			$this->week( 'aux_2', 'w-x', 'to be decided', 2, 2030 ),
		);

		$this->invoke_guard( $db, array( 'classroomCount' => 1 ) );
		self::assertCount( 2, $db->queries );
	}

	public function test_a_save_that_does_not_lower_the_count_never_asks_about_assignments(): void {
		// The settings page sends every setting, so a leftover may not block an unrelated change.
		foreach ( array( array( '2', 2 ), array( '2', 3 ), array( null, 1 ), array( '"broken', 1 ), array( '9', 1 ) ) as list( $stored, $proposed ) ) {
			$db           = new SettingsClassroomCountGuardWpdb();
			$db->stored   = $stored;
			$db->assigned = array( $this->week( 'aux_2', 'w-3', 'JANUARY 14-20', 1, 2030 ) );
			$this->invoke_guard( $db, array( 'classroomCount' => $proposed ) );
			self::assertCount( 1, $db->queries );
		}

		$db         = new SettingsClassroomCountGuardWpdb();
		$db->stored = '3';
		$this->invoke_guard( $db, array( 'congregationName' => 'Riverside' ) );
		self::assertSame( array(), $db->queries );
	}

	public function test_a_failed_read_refuses_the_change(): void {
		foreach ( array( 'setting', 'assignments' ) as $query ) {
			$db             = new SettingsClassroomCountGuardWpdb();
			$db->stored     = '2';
			$db->fail_query = $query;
			try {
				$this->invoke_guard( $db, array( 'classroomCount' => 1 ) );
				self::fail( 'Expected the change to be refused after a failed read.' );
			} catch ( RuntimeException $error ) {
				self::assertNotInstanceOf( Domain_Error::class, $error );
				self::assertStringContainsString( 'safely', $error->getMessage() );
			}
		}
	}

	public function test_put_checks_under_the_locks_that_assigning_uses_and_before_any_write(): void {
		$body        = $this->source( Settings::class, 'put' );
		$access      = strpos( $body, 'Access::with_provisioning_lock(' );
		$digest      = strpos( $body, 'Support_Digest_Lock::with(' );
		$transaction = strpos( $body, 'Db::transaction(' );
		$guard       = strpos( $body, 'self::assert_classroom_count_change_allowed( $input, $table )' );
		$write       = strpos( $body, "'INSERT INTO %i (setting_key, setting_value" );
		foreach ( array( $access, $digest, $transaction, $guard, $write ) as $position ) {
			self::assertIsInt( $position );
		}
		self::assertTrue( $access < $digest && $digest < $transaction && $transaction < $guard && $guard < $write );

		$schedule = $this->source( \CLM\OverseerSuite\Domain\Schedule::class, 'with_schedule_write_lock' );
		self::assertStringContainsString( 'Access::with_provisioning_lock(', $schedule );
		self::assertStringContainsString( 'Support_Digest_Lock::with(', $schedule );
	}

	/** @return array{classroom:string,id:string,week_date:string,month:int,year:int} */
	private function week( string $classroom, string $id, string $week_date, int $month, int $year ): array {
		return compact( 'classroom', 'id', 'week_date', 'month', 'year' );
	}

	private function refusal( SettingsClassroomCountGuardWpdb $db, int $count ): Domain_Error {
		try {
			$this->invoke_guard( $db, array( 'classroomCount' => $count ) );
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'Expected fewer classrooms to be refused.' );
	}

	/** @param array<string,mixed> $input Partial settings payload. */
	private function invoke_guard( SettingsClassroomCountGuardWpdb $db, array $input ): void {
		$GLOBALS['wpdb'] = $db;
		( new ReflectionMethod( Settings::class, 'assert_classroom_count_change_allowed' ) )->invoke( null, $input, 'wp_clm_settings' );
	}

	/** @param class-string $class Class to read. */
	private function source( string $class, string $method ): string {
		$reflection = new ReflectionMethod( $class, $method );
		$source     = file( (string) $reflection->getFileName() );
		return implode( '', array_slice( is_array( $source ) ? $source : array(), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );
	}
}
