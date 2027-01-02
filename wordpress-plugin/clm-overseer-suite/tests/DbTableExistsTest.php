<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use PHPUnit\Framework\TestCase;

/** Minimal wpdb test double for Db::table_exists(). */
final class DbTableExistsWpdb {
	public string $last_error = '';

	public bool $ready = true;

	/** @var array<string,bool> */
	public array $tables = array();

	/** @var list<string> */
	public array $queries = array();

	/** @var list<string> */
	public array $escaped_likes = array();

	public string $error_on_query = '';

	public bool $return_table_even_on_error = false;

	public function esc_like( string $text ): string {
		$this->escaped_likes[] = $text;
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$arg = isset( $args[0] ) && is_string( $args[0] ) ? $args[0] : '';
		return str_replace( '%s', "'" . $arg . "'", $query );
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( '' !== $this->error_on_query ) {
			$this->last_error = $this->error_on_query;
			if ( ! $this->return_table_even_on_error ) {
				return null;
			}
		}
		foreach ( $this->tables as $table => $exists ) {
			if ( $exists && str_contains( $query, $this->escape_for_match( $table ) ) ) {
				return $table;
			}
		}
		return null;
	}

	private function escape_for_match( string $table ): string {
		return addcslashes( $table, '_%\\' );
	}
}

final class DbTableExistsTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'] ?? null;
		Db::reset_table_exists_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		Db::reset_table_exists_cache();
	}

	public function test_positive_lookup_is_cached_and_reset_clears_cache(): void {
		$db                              = new DbTableExistsWpdb();
		$db->tables['wp_clm_notifications'] = true;
		$GLOBALS['wpdb']                 = $db;

		self::assertTrue( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertTrue( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertCount( 1, $db->queries );
		self::assertSame( array( 'wp_clm_notifications' ), $db->escaped_likes );

		Db::reset_table_exists_cache();
		self::assertTrue( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertCount( 2, $db->queries );
	}

	public function test_negative_lookup_is_not_cached(): void {
		$db              = new DbTableExistsWpdb();
		$GLOBALS['wpdb'] = $db;

		self::assertFalse( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertFalse( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertCount( 2, $db->queries );

		$db->tables['wp_clm_notifications'] = true;
		self::assertTrue( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertTrue( Db::table_exists( 'wp_clm_notifications' ) );
		self::assertCount( 3, $db->queries );
	}

	public function test_cache_is_keyed_by_wpdb_instance_and_table_name(): void {
		$db_one                              = new DbTableExistsWpdb();
		$db_one->tables['wp_clm_alpha']      = true;
		$db_one->tables['wp_clm_beta']       = true;
		$GLOBALS['wpdb']                     = $db_one;

		self::assertTrue( Db::table_exists( 'wp_clm_alpha' ) );
		self::assertTrue( Db::table_exists( 'wp_clm_beta' ) );
		self::assertCount( 2, $db_one->queries );

		$db_two                         = new DbTableExistsWpdb();
		$db_two->tables['wp_clm_alpha'] = true;
		$GLOBALS['wpdb']                = $db_two;

		self::assertTrue( Db::table_exists( 'wp_clm_alpha' ) );
		self::assertCount( 1, $db_two->queries );
	}

	public function test_uncached_lookup_bypasses_and_does_not_populate_cache(): void {
		$db                              = new DbTableExistsWpdb();
		$db->tables['wp_clm_settings']   = true;
		$GLOBALS['wpdb']                 = $db;

		self::assertTrue( Db::table_exists( 'wp_clm_settings', cached: false ) );
		self::assertTrue( Db::table_exists( 'wp_clm_settings', cached: false ) );
		self::assertCount( 2, $db->queries );

		// Cache was not populated by uncached calls, so first cached call queries once.
		self::assertTrue( Db::table_exists( 'wp_clm_settings', cached: true ) );
		self::assertCount( 3, $db->queries );

		// Uncached call still bypasses the populated cache.
		self::assertTrue( Db::table_exists( 'wp_clm_settings', cached: false ) );
		self::assertCount( 4, $db->queries );
	}

	public function test_database_error_returns_false_without_caching_when_not_throwing(): void {
		$db                              = new DbTableExistsWpdb();
		$db->tables['wp_clm_settings']   = true;
		$db->error_on_query              = 'MySQL server has gone away';
		$db->return_table_even_on_error  = true;
		$GLOBALS['wpdb']                 = $db;

		self::assertFalse( Db::table_exists( 'wp_clm_settings' ) );
		self::assertTrue( Db::has_error() );

		$db->error_on_query = '';
		self::assertTrue( Db::table_exists( 'wp_clm_settings' ) );
		self::assertFalse( Db::has_error() );
		self::assertCount( 2, $db->queries );
	}

	public function test_database_error_throws_runtime_exception_when_throw_on_error_is_true(): void {
		$db                 = new DbTableExistsWpdb();
		$db->error_on_query = 'Connection lost';
		$GLOBALS['wpdb']    = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Plugin table availability could not be verified.' );
		Db::table_exists( 'wp_clm_settings', cached: false, throw_on_error: true );
	}

	/** After a failed reconnect wpdb answers every query with nothing and sets no error. */
	public function test_a_database_wordpress_gave_up_on_is_not_a_missing_table(): void {
		$db              = new DbTableExistsWpdb();
		$db->ready       = false;
		$GLOBALS['wpdb'] = $db;

		self::assertFalse( Db::table_exists( 'wp_clm_settings' ) );
		$this->expectException( RuntimeException::class );
		Db::table_exists( 'wp_clm_settings', cached: false, throw_on_error: true );
	}

	public function test_clears_stale_error_before_query(): void {
		$db                            = new DbTableExistsWpdb();
		$db->tables['wp_clm_settings'] = true;
		$db->last_error                = 'Stale error from earlier query';
		$GLOBALS['wpdb']               = $db;

		self::assertTrue( Db::table_exists( 'wp_clm_settings', cached: false, throw_on_error: true ) );
		self::assertFalse( Db::has_error() );
	}

	public function test_guard_returns_false_when_wpdb_is_not_an_object(): void {
		$GLOBALS['wpdb'] = null;
		self::assertFalse( Db::table_exists( 'wp_clm_settings' ) );

		$GLOBALS['wpdb'] = 'not-an-object';
		self::assertFalse( Db::table_exists( 'wp_clm_settings', cached: false, throw_on_error: true ) );
	}

	public function test_guard_returns_false_when_wpdb_is_missing_required_methods(): void {
		$GLOBALS['wpdb'] = new stdClass();
		self::assertFalse( Db::table_exists( 'wp_clm_settings' ) );

		$GLOBALS['wpdb'] = new class() {
			public function get_var( string $query ): mixed {
				unset( $query );
				return 'wp_clm_settings';
			}

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}
		};
		self::assertFalse( Db::table_exists( 'wp_clm_settings' ) );
	}
}
