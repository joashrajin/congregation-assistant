<?php
declare(strict_types=1);

use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The two assignment tables, answering and altering the way the database does. */
final class AssignmentClassroomUpgradeWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var array<string,array{columns:list<string>,keys:array<string,list<string>>}> */
	public array $tables = array();
	/** @var list<string> */
	public array $alters = array();
	/** The ALTER TABLE with this number (from 1) fails, as when the process stops there. */
	public int $failAlter  = 0;
	public bool $failReads = false;

	public function prepare( string $query, mixed ...$args ): string {
		return (string) preg_replace_callback(
			'/%[is]/',
			static function ( array $match ) use ( &$args ): string {
				$value = (string) array_shift( $args );
				return '%i' === $match[0] ? '`' . $value . '`' : "'" . $value . "'";
			},
			$query
		);
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = ARRAY_A ): array {
		unset( $output );
		if ( $this->failReads ) {
			$this->last_error = 'forced read failure';
			return array();
		}
		preg_match( "/TABLE_NAME = '([^']+)'/", $query, $table );
		$state = $this->tables[ $table[1] ] ?? array(
			'columns' => array(),
			'keys'    => array(),
		);
		if ( str_contains( $query, 'information_schema.COLUMNS' ) ) {
			return array_map( static fn( string $name ): array => array( 'COLUMN_NAME' => $name ), $state['columns'] );
		}
		preg_match( "/INDEX_NAME = '([^']+)'/", $query, $index );
		return array_map(
			static fn( string $name ): array => array(
				'COLUMN_NAME' => $name,
				'NON_UNIQUE'  => '0',
			),
			$state['keys'][ $index[1] ] ?? array()
		);
	}

	public function query( string $query ): int|bool {
		if ( 1 !== preg_match( '/^ALTER TABLE `([^`]+)` (.+)$/', $query, $match ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		$this->alters[] = $query;
		if ( count( $this->alters ) === $this->failAlter ) {
			$this->last_error = 'forced alter failure';
			return false;
		}
		$next = $this->tables[ $match[1] ];
		preg_match_all( '/ADD COLUMN (\w+)|DROP INDEX (\w+)|ADD UNIQUE KEY (\w+) \(([^)]*)\)/', $match[2], $clauses, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		foreach ( $clauses as $clause ) {
			if ( null !== $clause[1] ) {
				$next['columns'][] = $clause[1];
			} elseif ( null !== $clause[2] ) {
				unset( $next['keys'][ $clause[2] ] );
			} elseif ( isset( $next['keys'][ (string) $clause[3] ] ) ) {
				$this->last_error = "Duplicate key name '" . $clause[3] . "'";
				return false;
			} else {
				$next['keys'][ (string) $clause[3] ] = explode( ',', (string) $clause[4] );
			}
		}
		$this->tables[ $match[1] ] = $next;
		return true;
	}
}

final class AssignmentClassroomUpgradeTest extends TestCase {
	private const LIVE_KEY  = array( 'meeting_part_id', 'classroom', 'role' );
	private const SAVED_KEY = array( 'revision_id', 'meeting_part_id', 'classroom', 'role' );

	private mixed $originalWpdb;
	private AssignmentClassroomUpgradeWpdb $wpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->wpdb         = new AssignmentClassroomUpgradeWpdb();
		$GLOBALS['wpdb']    = $this->wpdb;
		$this->wpdb->tables = $this->oldTables();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
	}

	public function test_both_keys_are_replaced_in_one_statement_per_table(): void {
		self::assertTrue( $this->prepareKeys( '1.0.75' ) );

		self::assertSame(
			array(
				"ALTER TABLE `wp_clm_assignments` ADD COLUMN classroom varchar(16) NOT NULL DEFAULT 'main', DROP INDEX uniq_part_role, ADD UNIQUE KEY uniq_part_role (meeting_part_id,classroom,role)",
				"ALTER TABLE `wp_clm_schedule_revision_assignments` ADD COLUMN classroom varchar(16) NOT NULL DEFAULT 'main', DROP INDEX uniq_revision_slot, ADD UNIQUE KEY uniq_revision_slot (revision_id,meeting_part_id,classroom,role)",
			),
			$this->wpdb->alters
		);
		$this->assertFinished();

		// Started again, it finds nothing to do.
		self::assertTrue( $this->prepareKeys( '1.0.75' ) );
		self::assertCount( 2, $this->wpdb->alters );
	}

	/** @return iterable<string,array{list<string>,list<string>,list<string>,list<string>}> */
	public static function interruptedUpgrades(): iterable {
		$old_live  = array( 'meeting_part_id', 'role' );
		$old_saved = array( 'revision_id', 'meeting_part_id', 'role' );
		$columns   = array( 'id', 'meeting_part_id', 'role' );
		$with_room = array( 'id', 'meeting_part_id', 'role', 'classroom' );
		yield 'the failed upgrade added both columns and no key' => array( $with_room, $old_live, $with_room, $old_saved );
		yield 'only the first table was finished' => array( $with_room, self::LIVE_KEY, $columns, $old_saved );
		yield 'the keys are gone' => array( $with_room, array(), $columns, array() );
	}

	/**
	 * @param list<string> $live_columns
	 * @param list<string> $live_key
	 * @param list<string> $saved_columns
	 * @param list<string> $saved_key
	 */
	#[DataProvider( 'interruptedUpgrades' )]
	public function test_an_interrupted_upgrade_is_completed( array $live_columns, array $live_key, array $saved_columns, array $saved_key ): void {
		$this->wpdb->tables = array(
			'wp_clm_assignments'                   => array(
				'columns' => $live_columns,
				'keys'    => array_filter( array( 'uniq_part_role' => $live_key ) ),
			),
			'wp_clm_schedule_revision_assignments' => array(
				'columns' => $saved_columns,
				'keys'    => array_filter( array( 'uniq_revision_slot' => $saved_key ) ),
			),
		);

		self::assertTrue( $this->prepareKeys( '1.0.75' ) );
		$this->assertFinished();
	}

	public function test_a_refused_change_defers_the_upgrade_and_the_next_start_finishes_it(): void {
		$this->wpdb->failAlter = 2;
		self::assertFalse( $this->prepareKeys( '1.0.75' ) );
		self::assertSame( self::LIVE_KEY, $this->wpdb->tables['wp_clm_assignments']['keys']['uniq_part_role'] );
		self::assertSame( array( 'revision_id', 'meeting_part_id', 'role' ), $this->wpdb->tables['wp_clm_schedule_revision_assignments']['keys']['uniq_revision_slot'] );

		self::assertTrue( $this->prepareKeys( '1.0.75' ) );
		$this->assertFinished();

		$this->wpdb->failReads = true;
		self::assertFalse( $this->prepareKeys( '1.0.75' ) );
	}

	public function test_a_fresh_install_and_a_current_site_are_left_alone(): void {
		self::assertTrue( $this->prepareKeys( '0', true ) );
		self::assertTrue( $this->prepareKeys( Installer::SCHEMA_VERSION ) );
		self::assertSame( array(), $this->wpdb->alters );

		// Tables that do not exist yet are created complete by dbDelta.
		$this->wpdb->tables = array();
		self::assertTrue( $this->prepareKeys( '1.0.20' ) );
		self::assertSame( array(), $this->wpdb->alters );
	}

	/** After dbDelta it would be too late: dbDelta itself fails on the kept key names. */
	public function test_every_path_prepares_the_keys_before_dbdelta(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		foreach ( array( 'maybe_upgrade', 'install_site' ) as $name ) {
			$method = new ReflectionMethod( Installer::class, $name );
			$body   = implode( "\n", array_slice( explode( "\n", $source ), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
			$keys   = strpos( $body, 'self::prepare_assignment_classroom_keys( $installed, $fresh_install )' );
			$schema = strpos( $body, 'self::install_schema();' );
			self::assertIsInt( $keys, $name );
			self::assertIsInt( $schema, $name );
			self::assertLessThan( $schema, $keys, $name );
		}
		self::assertSame( 2, substr_count( $source, 'self::install_schema();' ) );
	}

	/** @return array<string,array{columns:list<string>,keys:array<string,list<string>>}> */
	private function oldTables(): array {
		return array(
			'wp_clm_assignments'                   => array(
				'columns' => array( 'id', 'meeting_part_id', 'role' ),
				'keys'    => array( 'uniq_part_role' => array( 'meeting_part_id', 'role' ) ),
			),
			'wp_clm_schedule_revision_assignments' => array(
				'columns' => array( 'id', 'revision_id', 'meeting_part_id', 'role' ),
				'keys'    => array( 'uniq_revision_slot' => array( 'revision_id', 'meeting_part_id', 'role' ) ),
			),
		);
	}

	private function prepareKeys( string $installed, bool $fresh = false ): bool {
		$this->wpdb->last_error = '';
		return ( new ReflectionMethod( Installer::class, 'prepare_assignment_classroom_keys' ) )->invoke( null, $installed, $fresh );
	}

	private function assertFinished(): void {
		$live  = $this->wpdb->tables['wp_clm_assignments'];
		$saved = $this->wpdb->tables['wp_clm_schedule_revision_assignments'];
		self::assertContains( 'classroom', $live['columns'] );
		self::assertContains( 'classroom', $saved['columns'] );
		self::assertSame( array( 'uniq_part_role' => self::LIVE_KEY ), $live['keys'] );
		self::assertSame( array( 'uniq_revision_slot' => self::SAVED_KEY ), $saved['keys'] );
	}
}
