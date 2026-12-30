<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use PHPUnit\Framework\TestCase;

/** Answers which ids a table still uses, as Db::restored_ids() asks. */
final class DbRestoredIdsWpdb {
	public string $last_error = '';
	/** @var list<string> */
	public array $existing = array();
	/** @var list<list<mixed>> */
	public array $asked = array();
	/** @var array<string,list<mixed>> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'restored_' . count( $this->prepared );
		$this->prepared[ $token ] = $args;
		return $token;
	}

	/** @return list<string> */
	public function get_col( string $token ): array {
		$args          = $this->prepared[ $token ];
		$this->asked[] = $args;
		// A case-insensitive column matches regardless of case.
		$wanted = array_map( 'strtolower', array_slice( $args, 1 ) );
		return array_values( array_filter( $this->existing, static fn( string $id ): bool => in_array( strtolower( $id ), $wanted, true ) ) );
	}
}

/**
 * A revision restore inserts its rows again with the ids they had, so that
 * anything naming a row (a publisher's open notice) still finds it.
 */
final class DbRestoredIdsTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb               = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_uuid_counter'] = 1;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		unset( $GLOBALS['clm_test_uuid_counter'] );
	}

	public function test_saved_ids_come_back_unless_unusable_or_taken(): void {
		$db               = new DbRestoredIdsWpdb();
		$db->existing     = array( 'kept-elsewhere' );
		$GLOBALS['wpdb'] = $db;

		$ids = Db::restored_ids( 'wp_clm_assignments', array( 'row-a', 'KEPT-ELSEWHERE', 'row-a', 'not valid!', '', 'row-b' ) );

		self::assertCount( 6, $ids );
		self::assertSame( 'row-a', $ids[0] );
		self::assertSame( 'row-b', $ids[5] );
		// Taken by a row the restore didn't replace, repeated, malformed or empty: a new id each.
		foreach ( array( 1, 2, 3, 4 ) as $index ) {
			self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ids[ $index ] );
		}
		self::assertCount( 6, array_unique( $ids ) );
		// One lookup for the usable ids, in that table.
		self::assertSame( array( array( 'wp_clm_assignments', 'row-a', 'KEPT-ELSEWHERE', 'row-b' ) ), $db->asked );
	}

	public function test_nothing_to_restore_reads_nothing(): void {
		$db              = new DbRestoredIdsWpdb();
		$GLOBALS['wpdb'] = $db;
		self::assertSame( array(), Db::restored_ids( 'wp_clm_assignments', array() ) );
		self::assertSame( array(), $db->asked );
	}
}
