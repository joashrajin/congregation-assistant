<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Database_Write_Failed;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Internal_Error_Log;
use CLM\OverseerSuite\Rest\Controller;
use PHPUnit\Framework\TestCase;

final class InternalErrorLogWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public mixed $dbh         = null;
	public int $insert_id     = 0;
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var (callable():void)|null */
	public $on_insert = null;

	/**
	 * @param array<string,mixed> $data
	 */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		if ( null !== $this->on_insert ) {
			( $this->on_insert )();
		}
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		$this->insert_id = count( $this->inserts );
		return 1;
	}
}

/**
 * Internal errors used to leave no trace: nothing listened to
 * clm_overseer_internal_error, so the refused Settings saves showed only "The
 * request could not be completed." and logged nothing anywhere.
 */
final class InternalErrorLogTest extends TestCase {
	private mixed $original_wpdb;
	private string $original_error_log;
	private string $log_file;

	protected function setUp(): void {
		$this->original_wpdb      = $GLOBALS['wpdb'] ?? null;
		$this->original_error_log = (string) ini_get( 'error_log' );
		$this->log_file           = (string) tempnam( sys_get_temp_dir(), 'clm-internal-error-' );
		ini_set( 'error_log', $this->log_file );
		$GLOBALS['wpdb']                 = new InternalErrorLogWpdb();
		$GLOBALS['clm_test_transients'] = array();
		Internal_Error_Log::reset();
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->original_error_log );
		@unlink( $this->log_file );
		$GLOBALS['wpdb'] = $this->original_wpdb;
		unset( $GLOBALS['clm_test_actions']['clm_overseer_internal_error'] );
		Internal_Error_Log::reset();
	}

	public function test_an_internal_error_leaves_one_log_line_and_one_audit_row(): void {
		Internal_Error_Log::record( 'authenticated_rest', 'Database_Write_Failed:wpdb_refused' );

		self::assertSame(
			array( 'Congregation Assistant internal error: stage=authenticated_rest source=Database_Write_Failed:wpdb_refused' ),
			$this->log_lines()
		);
		$rows = $GLOBALS['wpdb']->inserts;
		self::assertCount( 1, $rows );
		self::assertStringEndsWith( 'clm_audit_log', $rows[0]['table'] );
		self::assertSame( 'system.internal_error', $rows[0]['data']['action_name'] );
		self::assertSame( 'failure', $rows[0]['data']['outcome'] );
		self::assertSame( '{"stage":"authenticated_rest","source":"Database_Write_Failed:wpdb_refused"}', $rows[0]['data']['metadata'] );
	}

	public function test_personal_data_never_reaches_the_log_or_the_audit_row(): void {
		Internal_Error_Log::record( 'access_compensation_failed', 'scope_revoke:99362693' );
		Internal_Error_Log::record( 'stage', "Couldn't save Thandi Mokoena <thandi@example.com>" );
		Internal_Error_Log::record( array( 'secret' => 'value' ), new stdClass() );
		Internal_Error_Log::record( 'CLM\\OverseerSuite\\Domain\\Groups', 'RuntimeException' );

		$log = implode( "\n", $this->log_lines() );
		self::assertStringContainsString( 'stage=access_compensation_failed source=scope_revoke:N', $log );
		self::assertStringContainsString( 'stage=stage source=unrecognized', $log );
		self::assertStringContainsString( 'stage=unknown source=unknown', $log );
		self::assertStringContainsString( 'stage=Groups source=RuntimeException', $log );
		foreach ( array( '99362693', 'Thandi', 'Mokoena', 'example', 'secret', 'value', 'Couldn' ) as $private ) {
			self::assertStringNotContainsString( $private, $log, $private );
			self::assertStringNotContainsString( $private, (string) wp_json_encode( $GLOBALS['wpdb']->inserts ), $private );
		}
	}

	public function test_codes_are_bounded(): void {
		Internal_Error_Log::record( str_repeat( 'a', 500 ), 'RuntimeException' );

		self::assertSame( 'Congregation Assistant internal error: stage=' . str_repeat( 'a', 120 ) . ' source=RuntimeException', $this->log_lines()[0] );
	}

	public function test_one_request_records_each_error_once_and_at_most_twenty(): void {
		Internal_Error_Log::record( 'authenticated_rest', 'RuntimeException' );
		Internal_Error_Log::record( 'authenticated_rest', 'RuntimeException' );
		for ( $index = 0; $index < 30; ++$index ) {
			Internal_Error_Log::record( 'loop_' . $index, 'RuntimeException' );
		}

		self::assertCount( 20, $this->log_lines() );
	}

	public function test_audit_rows_for_the_same_error_are_throttled_across_requests(): void {
		Internal_Error_Log::record( 'authenticated_rest', 'RuntimeException' );
		Internal_Error_Log::reset();
		Internal_Error_Log::record( 'authenticated_rest', 'RuntimeException' );
		Internal_Error_Log::record( 'authenticated_rest_mutation', 'RuntimeException' );

		self::assertCount( 3, $this->log_lines(), 'Every request still logs its error.' );
		self::assertSame(
			array( 'authenticated_rest', 'authenticated_rest_mutation' ),
			array_map( static fn( array $row ): string => json_decode( (string) $row['data']['metadata'], true )['stage'], $GLOBALS['wpdb']->inserts )
		);
	}

	public function test_recording_never_throws_or_recurses(): void {
		// The audit write itself reports an internal error: no second line.
		$GLOBALS['wpdb']->on_insert = static function (): void {
			do_action( 'clm_overseer_internal_error', 'audit_write', 'RuntimeException' );
		};
		Internal_Error_Log::register();
		do_action( 'clm_overseer_internal_error', 'authenticated_rest', 'RuntimeException' );
		self::assertCount( 1, $this->log_lines() );

		// A broken database still leaves the log line and does not throw.
		Internal_Error_Log::reset();
		$GLOBALS['wpdb'] = null;
		Internal_Error_Log::record( 'authenticated_rest_mutation', 'TypeError' );
		self::assertStringContainsString( 'stage=authenticated_rest_mutation source=TypeError', implode( "\n", $this->log_lines() ) );
	}

	public function test_the_source_names_the_class_and_a_database_cause_but_never_the_message(): void {
		self::assertSame( 'Database_Write_Failed:wpdb_refused', Internal_Error_Log::source( new Database_Write_Failed( "Duplicate entry 'x'", 'wpdb_refused' ) ) );
		self::assertSame( 'RuntimeException', Internal_Error_Log::source( new RuntimeException( 'Thandi' ) ) );
		self::assertSame( 'Domain_Error', Internal_Error_Log::source( new Domain_Error( 'Thandi' ) ) );
	}

	public function test_a_failed_write_carries_its_cause_category_from_the_moment_it_failed(): void {
		$db = $GLOBALS['wpdb'];
		self::assertSame( 'no_error_reported', Db::failure_category() );
		$db->last_error = 'WordPress database error: Could not perform query because it contains invalid data.';
		self::assertSame( 'database_error', Db::failure_category(), 'Without a mysqli handle the cause is unknown.' );

		try {
			Db::assert_write( false );
			self::fail( 'A failed write must throw.' );
		} catch ( Database_Write_Failed $error ) {
			self::assertSame( 'database_error', $error->category() );
			self::assertSame( 'The record could not be saved.', $error->getMessage() );
		}

		$db->last_error = "Duplicate entry 'Thandi' for key 'slot'";
		$this->expectException( Domain_Error::class );
		Db::assert_write( false );
	}

	public function test_a_failed_rest_request_reports_the_database_cause_and_tells_the_caller_nothing_more(): void {
		$recorded = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $stage, string $source ) use ( &$recorded ): void {
				$recorded[] = array( $stage, $source );
			},
			10,
			2
		);

		$response = Controller::run(
			static function (): never {
				throw new Database_Write_Failed( 'The record could not be saved.', 'mysql_1213' );
			}
		);

		self::assertSame( array( array( 'authenticated_rest', 'Database_Write_Failed:mysql_1213' ) ), $recorded );
		self::assertInstanceOf( WP_Error::class, $response );
		self::assertSame( 'The request could not be completed.', $response->get_error_message() );
		self::assertStringNotContainsString( 'mysql', (string) wp_json_encode( $response->get_error_data() ) );
	}

	public function test_the_plugin_listens_from_load_and_every_rest_catch_reports_the_cause(): void {
		$root   = dirname( __DIR__ );
		$plugin = (string) file_get_contents( $root . '/clm-overseer-suite.php' );
		self::assertLessThan(
			strpos( $plugin, 'register_activation_hook(' ),
			strpos( $plugin, '\\CLM\\OverseerSuite\\Internal_Error_Log::register();' ),
			'The listener is registered before activation and boot, so installer errors are recorded too.'
		);

		$controller = (string) file_get_contents( $root . '/includes/Rest/Controller.php' );
		self::assertSame( 3, substr_count( $controller, "'clm_overseer_internal_error'" ) );
		self::assertSame( 3, substr_count( $controller, 'Internal_Error_Log::source( $error )' ) );
		self::assertStringNotContainsString( 'get_class( $error )', $controller );

		// Unexpected failures in public forms and exports are reported; a
		// person's invalid input or expired login is not an internal error.
		foreach ( array( 'includes/Public_Forms.php' => 1, 'includes/Exports.php' => 1 ) as $file => $count ) {
			$source = (string) file_get_contents( $root . '/' . $file );
			self::assertSame( $count, substr_count( $source, '! $error instanceof Domain\\Domain_Error' ), $file );
			self::assertSame( $count, substr_count( $source, 'Internal_Error_Log::source( $error )' ), $file );
		}

		// The access-compensation report no longer carries the user ID.
		self::assertStringNotContainsString( "\$stage . ':' . \$user_id", (string) file_get_contents( $root . '/includes/Rest/Oversight.php' ) );
	}

	/** @return list<string> */
	private function log_lines(): array {
		$lines = file( $this->log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$out   = array();
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			// PHP prefixes each line with a timestamp when it writes to a file.
			$out[] = (string) preg_replace( '/^\[[^\]]+\] /', '', $line );
		}
		return $out;
	}
}
