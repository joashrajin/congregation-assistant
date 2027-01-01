<?php

declare(strict_types=1);

use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

/** In-memory wpdb double for the schema 1.0.63 hall migration. */
final class HallMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,string> Setting key => stored JSON. */
	public array $settings = array();
	/** @var list<array{week_start:string,duty:string,group_id:?int,congregation_id:?int}> */
	public array $duties = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'migration_' . count( $this->prepared );
		$this->prepared[ $token ] = array( 'query' => $query, 'args' => $args );
		return $token;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ];
		$rows     = array();
		foreach ( array_slice( $prepared['args'], 1 ) as $key ) {
			if ( isset( $this->settings[ $key ] ) ) {
				$rows[] = array( 'setting_key' => $key, 'setting_value' => $this->settings[ $key ] );
			}
		}
		return $rows;
	}

	public function get_var( string $token ): string {
		unset( $token );
		return (string) count( array_filter( $this->duties, static fn( array $row ): bool => null === $row['group_id'] && null === $row['congregation_id'] ) );
	}

	public function query( string $query ): int|false {
		$prepared = $this->prepared[ $query ] ?? null;
		if ( null === $prepared ) {
			return 1;
		}
		$args = $prepared['args'];
		if ( str_starts_with( $prepared['query'], 'INSERT INTO' ) ) {
			$this->settings[ (string) $args[1] ] = (string) $args[2];
			return 1;
		}
		if ( str_starts_with( $prepared['query'], 'UPDATE' ) ) {
			$moved = 0;
			foreach ( $this->duties as $index => $row ) {
				if ( null === $row['group_id'] && null === $row['congregation_id'] ) {
					$this->duties[ $index ]['congregation_id'] = (int) $args[1];
					++$moved;
				}
			}
			return $moved;
		}
		if ( str_starts_with( $prepared['query'], 'DELETE' ) ) {
			$existed = isset( $this->settings[ (string) $args[1] ] );
			unset( $this->settings[ (string) $args[1] ] );
			return $existed ? 1 : 0;
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
		}
		return 1;
	}
}

final class HallCongregationsMigrationTest extends TestCase {
	private mixed $originalWpdb;
	private HallMigrationWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->db           = new HallMigrationWpdb();
		$GLOBALS['wpdb']    = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
	}

	public function test_live_riverton_south_weeks_become_the_first_listed_congregations(): void {
		// As on Northbridge's site: the old single name, some group weeks and
		// some weeks saved as "shared".
		$this->db->settings = array( 'hallSharedCongregation' => '"Riverton South"' );
		$this->db->duties   = array(
			array( 'week_start' => '2026-11-16', 'duty' => 'cleaning', 'group_id' => 2, 'congregation_id' => null ),
			array( 'week_start' => '2026-11-16', 'duty' => 'gardening', 'group_id' => null, 'congregation_id' => null ),
			array( 'week_start' => '2026-11-23', 'duty' => 'cleaning', 'group_id' => null, 'congregation_id' => null ),
		);

		self::assertTrue( $this->migrate( '1.0.61' ) );

		self::assertSame( array( 'hallCongregations' => '[{"id":1,"name":"Riverton South"}]' ), $this->db->settings );
		self::assertSame( array( 2, null, null ), array_column( $this->db->duties, 'group_id' ) );
		self::assertSame( array( null, 1, 1 ), array_column( $this->db->duties, 'congregation_id' ) );
		self::assertSame( 'hall_duties.congregations_migrated', $this->db->auditRows[0]['action_name'] );

		// Running it again changes nothing.
		$settings = $this->db->settings;
		$duties   = $this->db->duties;
		self::assertTrue( $this->migrate( '1.0.61' ) );
		self::assertSame( $settings, $this->db->settings );
		self::assertSame( $duties, $this->db->duties );
	}

	public function test_shared_weeks_without_a_name_get_the_old_fallback_name(): void {
		$this->db->duties = array(
			array( 'week_start' => '2026-11-16', 'duty' => 'gardening', 'group_id' => null, 'congregation_id' => null ),
		);
		self::assertTrue( $this->migrate( '1.0.60' ) );
		self::assertSame( '[{"id":1,"name":"Other congregation"}]', $this->db->settings['hallCongregations'] );
		self::assertSame( 1, $this->db->duties[0]['congregation_id'] );
	}

	public function test_a_hall_nobody_shared_starts_with_an_empty_list(): void {
		$this->db->settings = array( 'hallSharedCongregation' => '""' );
		$this->db->duties   = array(
			array( 'week_start' => '2026-11-16', 'duty' => 'cleaning', 'group_id' => 1, 'congregation_id' => null ),
		);
		self::assertTrue( $this->migrate( '1.0.61' ) );
		self::assertSame( array( 'hallCongregations' => '[]' ), $this->db->settings );
		self::assertNull( $this->db->duties[0]['congregation_id'] );
	}

	public function test_an_empty_list_saved_during_a_deferred_upgrade_still_takes_the_shared_weeks(): void {
		// Settings saved [] while the upgrade waited on another step.
		$this->db->settings = array(
			'hallSharedCongregation' => '"Riverton South"',
			'hallCongregations'      => '[]',
			'hallCongregationLastId' => '3',
		);
		$this->db->duties   = array(
			array( 'week_start' => '2026-11-16', 'duty' => 'gardening', 'group_id' => null, 'congregation_id' => null ),
		);
		self::assertTrue( $this->migrate( '1.0.62' ) );
		self::assertSame( '[{"id":4,"name":"Riverton South"}]', $this->db->settings['hallCongregations'] );
		self::assertArrayNotHasKey( 'hallSharedCongregation', $this->db->settings );
		self::assertSame( 4, $this->db->duties[0]['congregation_id'] );
	}

	public function test_a_fresh_or_current_site_is_left_alone(): void {
		$this->db->settings = array( 'hallSharedCongregation' => '"Riverton South"' );
		self::assertTrue( $this->migrate( '1.0.63' ) );
		self::assertTrue( $this->migrate( '0', true ) );
		self::assertSame( array( 'hallSharedCongregation' => '"Riverton South"' ), $this->db->settings );
	}

	public function test_the_upgrade_runs_the_migration_and_the_schema_moves_on(): void {
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( "public const SCHEMA_VERSION          = '1.0.95';", $installer );
		self::assertStringContainsString( "if ( ! self::migrate_hall_congregations( \$installed, \$fresh_install ) ) {", $installer );
	}

	private function migrate( string $installed, bool $fresh = false ): bool {
		return ( new ReflectionMethod( Installer::class, 'migrate_hall_congregations' ) )->invoke( null, $installed, $fresh );
	}
}
