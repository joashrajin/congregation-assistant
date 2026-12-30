<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Roster;
use PHPUnit\Framework\TestCase;

final class GroupCombineReassignmentWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';

	/** @var array<string,list<array<string,mixed>>> */
	public array $tables = array();

	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();

	/** @var list<string> */
	public array $queries = array();

	/** @var array<string,int> */
	public array $overrideUpdateCounts = array();

	/** @var array<string,int> */
	public array $syntheticColCounts = array();

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . addslashes( (string) $value ) . "'",
				};
			},
			$query
		);
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		return 0;
	}

	/** @return list<string> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( ! preg_match( '/FROM `([^`]+)` WHERE group_id = (\d+)/', $query, $match ) ) {
			return array();
		}
		$table   = $match[1];
		$groupId = (int) $match[2];

		if ( isset( $this->syntheticColCounts[ $table ] ) && str_contains( $query, 'SELECT id FROM' ) ) {
			$ids = array();
			for ( $i = 1; $i <= $this->syntheticColCounts[ $table ]; $i++ ) {
				$ids[] = sprintf( 'row-%05d', $i );
			}
			return $ids;
		}

		$rows = array_values(
			array_filter(
				$this->tables[ $table ] ?? array(),
				static fn( array $row ): bool => (int) ( $row['group_id'] ?? 0 ) === $groupId
			)
		);

		if ( str_contains( $query, 'SELECT DISTINCT revision_id FROM' ) ) {
			$ids = array_values(
				array_unique(
					array_map(
						static fn( array $row ): string => (string) $row['revision_id'],
						$rows
					)
				)
			);
			sort( $ids, SORT_STRING );
			return $ids;
		}

		$ids = array_map( static fn( array $row ): string => (string) $row['id'], $rows );
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $output = ARRAY_A ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( ! preg_match( "/FROM `([^`]+)` WHERE id = '([^']+)'/", $query, $match ) ) {
			return null;
		}
		$table = $match[1];
		$id    = stripslashes( $match[2] );
		foreach ( $this->tables[ $table ] ?? array() as $row ) {
			if ( (string) ( $row['id'] ?? '' ) === $id ) {
				return $row;
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = ARRAY_A ): array {
		unset( $output );
		$this->queries[] = $query;
		if ( ! preg_match( "/FROM `([^`]+)` WHERE revision_id = '([^']+)'/", $query, $match ) ) {
			return array();
		}
		$table      = $match[1];
		$revisionId = stripslashes( $match[2] );
		$rows       = array_values(
			array_filter(
				$this->tables[ $table ] ?? array(),
				static fn( array $row ): bool => (string) ( $row['revision_id'] ?? '' ) === $revisionId
			)
		);
		usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $a['id'], (string) $b['id'] ) );
		return $rows;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		$this->updates[] = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);
		if ( array_key_exists( $table, $this->overrideUpdateCounts ) ) {
			return $this->overrideUpdateCounts[ $table ];
		}
		$count = 0;
		foreach ( $this->tables[ $table ] ?? array() as $index => $row ) {
			$matched = true;
			foreach ( $where as $column => $expected ) {
				if ( ! array_key_exists( $column, $row ) || (string) $row[ $column ] !== (string) $expected ) {
					$matched = false;
					break;
				}
			}
			if ( $matched ) {
				$this->tables[ $table ][ $index ] = array_merge( $row, $data );
				++$count;
			}
		}
		return $count;
	}
}

final class GroupCombineReassignmentTest extends TestCase {
	private mixed $previousWpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previousWpdb;
		parent::tearDown();
	}

	public function test_requires_active_transaction_with_domain_specific_messages(): void {
		try {
			Schedule::reassign_group_ownership_for_combine( 2, 1 );
			self::fail( 'Expected Schedule migration outside transaction to fail.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Meeting assignment group migration requires an active transaction.', $error->getMessage() );
		}

		try {
			Support_Roster::reassign_group_ownership_for_combine( 2, 1 );
			self::fail( 'Expected Support_Roster migration outside transaction to fail.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Support assignment group migration requires an active transaction.', $error->getMessage() );
		}
	}

	public function test_rejects_invalid_groups_with_domain_specific_messages(): void {
		$GLOBALS['wpdb'] = new GroupCombineReassignmentWpdb();

		foreach ( array( array( 0, 1 ), array( 2, 0 ), array( 2, 2 ) ) as $pair ) {
			try {
				Db::transaction( static fn (): array => Schedule::reassign_group_ownership_for_combine( $pair[0], $pair[1] ) );
				self::fail( 'Expected Schedule migration with invalid groups to fail.' );
			} catch ( \RuntimeException $error ) {
				self::assertSame( 'Meeting assignment group migration received invalid groups.', $error->getMessage() );
			}

			try {
				Db::transaction( static fn (): array => Support_Roster::reassign_group_ownership_for_combine( $pair[0], $pair[1] ) );
				self::fail( 'Expected Support_Roster migration with invalid groups to fail.' );
			} catch ( \RuntimeException $error ) {
				self::assertSame( 'Support assignment group migration received invalid groups.', $error->getMessage() );
			}
		}
	}

	public function test_schedule_reassigns_live_and_saved_rows_and_reauthenticates_only_group_bound_revisions(): void {
		$wpdb = new GroupCombineReassignmentWpdb();
		$wpdb->tables['wp_clm_assignments'] = array(
			array( 'id' => 'a-1', 'group_id' => 2 ),
			array( 'id' => 'a-2', 'group_id' => 2 ),
			array( 'id' => 'a-3', 'group_id' => 1 ),
		);
		$wpdb->tables['wp_clm_schedule_revisions'] = array(
			array(
				'id'               => 'rev-legacy',
				'format_version'   => 2,
				'structure_hash'   => 'hash-legacy',
				'assignment_count' => 1,
				'state_token'      => 'legacy-token',
			),
			array(
				'id'               => 'rev-modern',
				'format_version'   => 4,
				'structure_hash'   => 'hash-modern',
				'assignment_count' => 2,
				'state_token'      => 'old-token',
			),
		);
		$wpdb->tables['wp_clm_schedule_revision_assignments'] = array(
			array(
				'id'                          => 'd-1',
				'revision_id'                 => 'rev-legacy',
				'meeting_part_id'             => 'part-1',
				'participant_id'              => 'p-1',
				'group_id'                    => 2,
				'classroom'                   => 'main',
				'role'                        => 'student',
				'same_week_conflict_override' => 0,
				'assignment_created_by'       => 1,
				'assignment_created_at'       => '2026-01-01 00:00:00',
				'assignment_updated_at'       => null,
			),
			array(
				'id'                          => 'd-2',
				'revision_id'                 => 'rev-modern',
				'meeting_part_id'             => 'part-2',
				'participant_id'              => 'p-2',
				'group_id'                    => 2,
				'classroom'                   => 'aux_1',
				'role'                        => 'speaker',
				'same_week_conflict_override' => 1,
				'assignment_created_by'       => 1,
				'assignment_created_at'       => '2026-01-02 00:00:00',
				'assignment_updated_at'       => '2026-01-03 00:00:00',
			),
			array(
				'id'                          => 'd-3',
				'revision_id'                 => 'rev-modern',
				'meeting_part_id'             => 'part-3',
				'participant_id'              => 'p-3',
				'group_id'                    => 3,
				'classroom'                   => 'main',
				'role'                        => 'reader',
				'same_week_conflict_override' => 0,
				'assignment_created_by'       => 1,
				'assignment_created_at'       => '2026-01-02 00:00:00',
				'assignment_updated_at'       => null,
			),
		);
		$GLOBALS['wpdb'] = $wpdb;

		$result = Db::transaction( static fn (): array => Schedule::reassign_group_ownership_for_combine( 2, 1 ) );

		self::assertSame(
			array(
				'assignments' => 2,
				'revisions'   => 2,
			),
			$result
		);
		self::assertSame( 'legacy-token', $wpdb->tables['wp_clm_schedule_revisions'][0]['state_token'] );
		self::assertNotSame( 'old-token', $wpdb->tables['wp_clm_schedule_revisions'][1]['state_token'] );
		self::assertSame( 64, strlen( (string) $wpdb->tables['wp_clm_schedule_revisions'][1]['state_token'] ) );
		self::assertSame( 1, $wpdb->tables['wp_clm_schedule_revision_assignments'][1]['group_id'] );
		self::assertSame( 3, $wpdb->tables['wp_clm_schedule_revision_assignments'][2]['group_id'] );
	}

	public function test_support_roster_reassigns_live_and_saved_rows_and_reauthenticates_only_group_bound_revisions(): void {
		$wpdb = new GroupCombineReassignmentWpdb();
		$wpdb->tables['wp_clm_support_assignments'] = array(
			array( 'id' => 'sa-1', 'group_id' => 2 ),
		);
		$wpdb->tables['wp_clm_support_revisions'] = array(
			array(
				'id'               => 'srev-legacy',
				'format_version'   => 1,
				'structure_hash'   => 'shash-legacy',
				'assignment_count' => 1,
				'state_token'      => 'legacy-support-token',
			),
			array(
				'id'               => 'srev-modern',
				'format_version'   => 2,
				'structure_hash'   => 'shash-modern',
				'assignment_count' => 1,
				'state_token'      => 'old-support-token',
			),
		);
		$wpdb->tables['wp_clm_support_revision_assignments'] = array(
			array(
				'id'                    => 'sd-1',
				'revision_id'           => 'srev-legacy',
				'meeting_week_id'       => 'week-1',
				'role'                  => 'sound',
				'participant_id'        => 'p-1',
				'group_id'              => 2,
				'assignment_source'     => 'manual',
				'assignment_created_by' => 1,
				'assignment_created_at' => '2026-01-01 00:00:00',
				'assignment_updated_at' => null,
			),
			array(
				'id'                    => 'sd-2',
				'revision_id'           => 'srev-modern',
				'meeting_week_id'       => 'week-2',
				'role'                  => 'attendant',
				'participant_id'        => 'p-2',
				'group_id'              => 2,
				'assignment_source'     => 'auto_fill',
				'assignment_created_by' => 1,
				'assignment_created_at' => '2026-01-02 00:00:00',
				'assignment_updated_at' => null,
			),
		);
		$GLOBALS['wpdb'] = $wpdb;

		$result = Db::transaction( static fn (): array => Support_Roster::reassign_group_ownership_for_combine( 2, 1 ) );

		self::assertSame(
			array(
				'assignments' => 1,
				'revisions'   => 2,
			),
			$result
		);
		self::assertSame( 'legacy-support-token', $wpdb->tables['wp_clm_support_revisions'][0]['state_token'] );
		self::assertNotSame( 'old-support-token', $wpdb->tables['wp_clm_support_revisions'][1]['state_token'] );
		self::assertSame( 64, strlen( (string) $wpdb->tables['wp_clm_support_revisions'][1]['state_token'] ) );
	}

	public function test_enforces_5001_row_limit_and_exact_row_count_checks(): void {
		$wpdb = new GroupCombineReassignmentWpdb();
		$wpdb->syntheticColCounts['wp_clm_assignments'] = 5001;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::transaction( static fn (): array => Schedule::reassign_group_ownership_for_combine( 2, 1 ) );
			self::fail( 'Expected 5,001 live rows to exceed the group-combine limit.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Meeting assignments exceed the group-combine limit.', $error->getMessage() );
		}

		$wpdb = new GroupCombineReassignmentWpdb();
		$wpdb->tables['wp_clm_support_assignments'] = array(
			array( 'id' => 'sa-1', 'group_id' => 2 ),
			array( 'id' => 'sa-2', 'group_id' => 2 ),
		);
		$wpdb->overrideUpdateCounts['wp_clm_support_assignments'] = 1;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::transaction( static fn (): array => Support_Roster::reassign_group_ownership_for_combine( 2, 1 ) );
			self::fail( 'Expected live row count mismatch to fail.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Support assignments changed during the group combination.', $error->getMessage() );
		}
	}
}
