<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** Stateful database double for immutable field-service report ownership. */
final class FieldServiceOwnershipWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public string $list_read_error = '';
	public string $participant_read_error = '';
	public string $report_read_error = '';
	/** When true the locking report read returns nothing, as if a stored row were out of its reach. */
	public bool $hide_reports_from_batch_read = false;
	public int $insert_id = 100;
	/** @var array<int,mixed>|null */
	public ?array $list_rows_override = null;
	/** @var list<int> */
	public array $scopes = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> */
	public array $reports = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var array<string,string> */
	public array $option_rows = array();
	/** The next audit event is not recorded. */
	public bool $fail_next_audit = false;
	/** Which lock request from now on is refused, once; 0 for none. */
	public int $refuse_lock_in = 0;

	/** @var array<int,array<string,mixed>> */
	public array $user_links = array();
	/** @var list<array<string,mixed>> */
	public array $notifications = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{sql:string,args:list<mixed>}> */
	public array $executed = array();
	/** @var array<string,list<string>> */
	public array $read_entry_errors = array();
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array( 'query' => $query, 'args' => $args );
		return $query . ' /*clm-field-owner-test:' . $id . '*/';
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $query ): mixed {
		[$sql, $args]     = $this->resolved( $query );
		$this->queries[]  = $sql;
		$this->executed[] = array( 'sql' => $sql, 'args' => $args );
		if ( str_contains( $sql, 'SELECT DATABASE()' ) ) {
			return 'clm_test';
		}
		if ( str_contains( $sql, 'GET_LOCK' ) && $this->refuse_lock_in > 0 && 0 === --$this->refuse_lock_in ) {
			return '0';
		}
		if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
			return (string) ( $args[0] ?? '' );
		}
		if ( str_contains( $sql, 'SELECT option_value FROM' ) ) {
			$name = (string) ( $args[1] ?? '' );
			return $this->option_rows[ $name ] ?? null;
		}
		return null;
	}

	/** @return list<int|string> */
	public function get_col( string $query ): array {
		[$sql, $args]     = $this->resolved( $query );
		$this->queries[]  = $sql;
		$this->executed[] = array( 'sql' => $sql, 'args' => $args );
		if ( str_contains( $sql, 'SELECT DISTINCT participant_id FROM %i WHERE revoked_at IS NULL' ) ) {
			return array_values( array_intersect( array_keys( $this->participants ), $args ) );
		}
		return $this->scopes;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $format = ARRAY_A ): array {
		unset( $format );
		[$sql, $args]     = $this->resolved( $query );
		$this->queries[]  = $sql;
		$this->executed[] = array( 'sql' => $sql, 'args' => $args );
		if ( str_contains( $sql, 'SELECT option_name, option_value FROM %i WHERE option_name IN' ) ) {
			$rows = array();
			foreach ( array_slice( $args, 1 ) as $name ) {
				$key = (string) $name;
				if ( array_key_exists( $key, $this->option_rows ) ) {
					$rows[] = array(
						'option_name'  => $key,
						'option_value' => $this->option_rows[ $key ],
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $sql, 'SELECT id, group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id IN' ) ) {
			$this->read_entry_errors['participant'][] = $this->last_error;
			if ( '' !== $this->participant_read_error ) {
				$this->last_error = $this->participant_read_error;
				return array();
			}
			$ids  = array_map( 'strval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $ids as $id ) {
				if ( isset( $this->participants[ $id ] ) ) {
					$rows[] = array( 'id' => $id ) + $this->participants[ $id ];
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $a['id'], (string) $b['id'] ) );
			return $rows;
		}
		if ( str_contains( $sql, 'SELECT * FROM %i WHERE participant_id IN' ) ) {
			$this->read_entry_errors['report'][] = $this->last_error;
			if ( '' !== $this->report_read_error ) {
				$this->last_error = $this->report_read_error;
				return array();
			}
			$year  = (int) ( $args[ count( $args ) - 1 ] ?? 0 );
			$month = (int) ( $args[ count( $args ) - 2 ] ?? 0 );
			$ids   = array_map( 'strtolower', array_map( 'strval', array_slice( $args, 1, -2 ) ) );
			$rows  = array();
			// Matched without regard to letter case, as a table whose id column had lost its
			// byte-exact (ascii_bin) collation would match them: the worst case put() must refuse.
			foreach ( $this->hide_reports_from_batch_read ? array() : $this->reports as $report ) {
				if ( in_array( strtolower( (string) $report['participant_id'] ), $ids, true ) && (int) $report['month'] === $month && (int) $report['year'] === $year ) {
					$rows[] = $report;
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $a['participant_id'], (string) $b['participant_id'] ) );
			return $rows;
		}
		if ( ! str_contains( $sql, 'LEFT JOIN %i r ON r.participant_id = p.id' ) ) {
			return array();
		}
		$this->read_entry_errors['list'][] = $this->last_error;
		if ( '' !== $this->list_read_error ) {
			$this->last_error = $this->list_read_error;
			return array();
		}
		if ( null !== $this->list_rows_override ) {
			return $this->list_rows_override;
		}

		$month         = (int) ( $args[2] ?? 0 );
		$year          = (int) ( $args[3] ?? 0 );
		$scope_args    = array_slice( $args, 4, -3 );
		$scope_count   = intdiv( count( $scope_args ), 2 );
		$report_scope  = array_map( 'intval', array_slice( $scope_args, 0, $scope_count ) );
		$current_scope = array_map( 'intval', array_slice( $scope_args, $scope_count ) );
		$month_end     = (string) ( $args[ count( $args ) - 3 ] ?? '' );
		$month_start   = (string) ( $args[ count( $args ) - 2 ] ?? '' );
		$rows          = array();
		foreach ( $this->participants as $participant_id => $participant ) {
			$report = $this->reports[ $participant_id ] ?? null;
			if ( is_array( $report ) && ( (int) $report['month'] !== $month || (int) $report['year'] !== $year ) ) {
				$report = null;
			}
			if ( is_array( $report ) ) {
				if ( ! in_array( (int) $report['group_id'], $report_scope, true ) ) {
					continue;
				}
				$row = $report;
			} else {
				$join             = $participant['join_date'] ?? null;
				$leave            = $participant['leave_date'] ?? null;
				$include_inactive = str_contains( $sql, '(p.active = 1 OR p.leave_date IS NULL)' );
				$active_eligible  = 1 === (int) $participant['active']
					|| ( $include_inactive && ( null === $leave || '' === (string) $leave ) );
				if (
					! $active_eligible
					|| ! in_array( (int) $participant['group_id'], $current_scope, true )
					|| ( null !== $join && (string) $join > $month_end )
					|| ( null !== $leave && (string) $leave < $month_start )
				) {
					continue;
				}
				$row = array(
					'id'                        => null,
					'group_id'                  => (int) $participant['group_id'],
					'month'                     => null,
					'year'                      => null,
					'ministry'                  => null,
					'bible_studies'             => null,
					'hours'                     => null,
					'pioneer_aux'               => null,
					'remarks'                   => null,
					'private_payload_encrypted' => null,
					'created_at'                => null,
					'updated_at'                => null,
				);
			}
			$rows[] = $row + array(
				'participant_id'     => $participant_id,
				'first_name'         => $participant['first_name'],
				'last_name'          => $participant['last_name'],
				'participant_active' => (int) ( $participant['active'] ?? 1 ),
			) + ( array_key_exists( 'pioneer_status', $participant ) ? array( 'pioneer_status' => $participant['pioneer_status'] ) : array() );
		}
		// The query's ORDER BY puts inactive publishers last only when it says p.active DESC.
		if ( str_contains( $sql, 'ORDER BY p.active DESC' ) ) {
			usort(
				$rows,
				static fn( array $a, array $b ): int => -(int) $a['participant_active'] <=> -(int) $b['participant_active']
			);
		}
		return $rows;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $format = ARRAY_A ): ?array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'FROM %i l' ) && str_contains( $sql, 'WHERE l.wp_user_id = %d' ) ) {
			$user_id = (int) ( $args[3] ?? 0 );
			return $this->user_links[ $user_id ] ?? null;
		}
		if ( str_contains( $sql, 'SELECT group_id, active, join_date, leave_date, pioneer_status FROM %i' ) ) {
			$this->read_entry_errors['participant'][] = $this->last_error;
			if ( '' !== $this->participant_read_error ) {
				$this->last_error = $this->participant_read_error;
				return null;
			}
			return $this->participants[ (string) ( $args[1] ?? '' ) ] ?? null;
		}
		if ( str_contains( $sql, 'SELECT * FROM %i WHERE participant_id = %s' ) ) {
			$this->read_entry_errors['report'][] = $this->last_error;
			if ( '' !== $this->report_read_error ) {
				$this->last_error = $this->report_read_error;
				return null;
			}
			$participant_id = (string) ( $args[1] ?? '' );
			$report         = $this->reports[ $participant_id ] ?? null;
			return is_array( $report )
				&& (int) $report['month'] === (int) ( $args[2] ?? 0 )
				&& (int) $report['year'] === (int) ( $args[3] ?? 0 )
					? $report
					: null;
		}
		return null;
	}

	public function query( string $query ): int|false {
		[$sql, $args]     = $this->resolved( $query );
		$this->queries[]  = $sql;
		$this->executed[] = array( 'sql' => $sql, 'args' => $args );
		if ( str_starts_with( $sql, 'INSERT INTO %i (option_name, option_value, autoload)' ) ) {
			$name                       = (string) ( $args[1] ?? '' );
			$value                      = (string) ( $args[2] ?? '' );
			$this->option_rows[ $name ] = $value;
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE FROM %i WHERE option_name =' ) ) {
			$name = (string) ( $args[1] ?? '' );
			unset( $this->option_rows[ $name ] );
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE FROM %i WHERE id IN' ) ) {
			$table = (string) ( $args[0] ?? '' );
			if ( ! str_ends_with( $table, 'field_service_reports' ) ) {
				return false;
			}
			$ids     = array_map( 'strval', array_slice( $args, 1 ) );
			$deleted = 0;
			foreach ( $this->reports as $participant_id => $report ) {
				if ( in_array( (string) $report['id'], $ids, true ) ) {
					unset( $this->reports[ $participant_id ] );
					++$deleted;
				}
			}
			return $deleted;
		}
		if ( str_starts_with( $sql, 'INSERT INTO %i (' ) ) {
			$table = (string) ( $args[0] ?? '' );
			$rows  = $this->parse_multi_insert( $sql, $args );
			if ( str_ends_with( $table, 'field_service_reports' ) ) {
				$upsert = str_contains( $sql, 'ON DUPLICATE KEY UPDATE' );
				foreach ( $rows as $row ) {
					// A row with the same id, or the same publisher (in any letter case, see
					// the report read above) and month, is a duplicate key.
					$duplicate = null;
					foreach ( $this->reports as $key => $stored ) {
						if (
							(string) $stored['id'] === (string) $row['id']
							|| ( 0 === strcasecmp( (string) $stored['participant_id'], (string) $row['participant_id'] ) && (int) $stored['month'] === (int) $row['month'] && (int) $stored['year'] === (int) $row['year'] )
						) {
							$duplicate = $key;
							break;
						}
					}
					if ( null !== $duplicate && ! $upsert ) {
						$this->last_error = "Duplicate entry '" . $row['participant_id'] . "' for key 'uniq_participant_period'";
						return false;
					}
					if ( null !== $duplicate ) {
						$this->reports[ $duplicate ] = array_merge(
							$this->reports[ $duplicate ],
							array(
								'ministry'                    => $row['ministry'],
								'bible_studies'               => $row['bible_studies'],
								'hours'                       => $row['hours'],
								'credit_hours'                => $row['credit_hours'],
								'pioneer_aux'                 => $row['pioneer_aux'],
								'remarks'                     => $row['remarks'],
								'private_payload_encrypted'   => $row['private_payload_encrypted'],
								'submitted_by_participant_id' => $row['submitted_by_participant_id'],
								'updated_at'                  => $row['updated_at'],
							)
						);
					} else {
						$this->reports[ (string) $row['participant_id'] ] = $row;
					}
				}
				return count( $rows );
			}
			if ( str_ends_with( $table, 'audit_log' ) ) {
				foreach ( $rows as $row ) {
					$this->audits[] = $row;
					++$this->insert_id;
				}
				return count( $rows );
			}
		}
		return 1;
	}

	/**
	 * Parse a multi-row prepared INSERT statement into associative row arrays.
	 *
	 * @param list<mixed> $args
	 * @return list<array<string,mixed>>
	 */
	private function parse_multi_insert( string $sql, array $args ): array {
		if ( 1 !== preg_match( '/^INSERT INTO %i \(([^)]+)\)\s+VALUES\s+(.*?)(?:\s+ON DUPLICATE KEY UPDATE.*)?$/s', $sql, $matches ) ) {
			return array();
		}
		$columns    = array_map( 'trim', explode( ',', $matches[1] ) );
		$values_sql = trim( $matches[2] );
		if ( 1 > preg_match_all( '/\(([^)]+)\)/', $values_sql, $tuple_matches ) ) {
			return array();
		}
		$rows      = array();
		$arg_index = 1;
		foreach ( $tuple_matches[1] as $tuple ) {
			$tokens = array_map( 'trim', explode( ',', $tuple ) );
			$row    = array();
			foreach ( $columns as $i => $column ) {
				$token = $tokens[ $i ] ?? 'NULL';
				if ( 'NULL' === $token ) {
					$row[ $column ] = null;
				} elseif ( '%d' === $token ) {
					$row[ $column ] = (int) ( $args[ $arg_index++ ] ?? 0 );
				} else {
					$row[ $column ] = (string) ( $args[ $arg_index++ ] ?? '' );
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'field_service_reports' ) ) {
			$this->reports[ (string) $data['participant_id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'audit_log' ) ) {
			if ( $this->fail_next_audit ) {
				$this->fail_next_audit = false;
				return false;
			}
			$this->audits[] = $data;
			return ++$this->insert_id;
		}
		if ( str_ends_with( $table, 'notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 * @param list<string>        $formats
	 * @param list<string>        $where_formats
	 */
	public function update(
		string $table,
		array $data,
		array $where,
		array $formats = array(),
		array $where_formats = array()
	): int|false {
		unset( $formats, $where_formats );
		if ( ! str_ends_with( $table, 'field_service_reports' ) ) {
			return false;
		}
		foreach ( $this->reports as $participant_id => $report ) {
			if ( (string) $report['id'] === (string) ( $where['id'] ?? '' ) ) {
				$this->reports[ $participant_id ] = array_merge( $report, $data );
				return 1;
			}
		}
		return 0;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		if ( ! str_ends_with( $table, 'field_service_reports' ) ) {
			return false;
		}
		foreach ( $this->reports as $participant_id => $report ) {
			if ( (string) $report['id'] === (string) ( $where['id'] ?? '' ) ) {
				unset( $this->reports[ $participant_id ] );
				return 1;
			}
		}
		return 0;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/\/\*clm-field-owner-test:(\d+)\*\/$/', $query, $matches ) ) {
			return array( $query, array() );
		}
		return array_values( $this->prepared[ (int) $matches[1] ] );
	}
}

final class FieldServiceOwnershipTest extends TestCase {
	private mixed $original_wpdb;
	/** @var array<int,WP_User> */
	private array $original_users;
	private int $original_user_id;
	private string $original_session;
	/** @var array<string,mixed> */
	private array $original_options;
	/** @var array<string,int> */
	private array $original_scheduled;
	/** @var array<int,list<int>> */
	private array $original_access_cache;
	private FieldServiceOwnershipWpdb $wpdb;
	private bool $had_uuid_counter = false;
	private mixed $original_uuid_counter = null;
	private int $user_id = 99401;

	protected function setUp(): void {
		$this->original_wpdb         = $GLOBALS['wpdb'];
		$this->original_users        = $GLOBALS['clm_test_users'];
		$this->original_user_id      = (int) $GLOBALS['clm_test_current_user_id'];
		$this->original_session      = (string) $GLOBALS['clm_test_session_token'];
		$this->original_options      = $GLOBALS['clm_test_options'];
		$this->original_scheduled    = $GLOBALS['clm_test_scheduled'] ?? array();
		$GLOBALS['clm_test_scheduled'] = array();
		$cache                       = new ReflectionProperty( Access::class, 'group_cache' );
		$this->original_access_cache = $cache->getValue();
		$cache->setValue( null, array() );

		// Each new report gets its own id, as in the database, where two rows
		// with one id are a duplicate key.
		$this->had_uuid_counter           = array_key_exists( 'clm_test_uuid_counter', $GLOBALS );
		$this->original_uuid_counter      = $GLOBALS['clm_test_uuid_counter'] ?? null;
		$GLOBALS['clm_test_uuid_counter'] = 0;

		$this->wpdb     = new FieldServiceOwnershipWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->user_id;
		$GLOBALS['clm_test_session_token']   = 'field-service-owner-session';
		$GLOBALS['clm_test_users'][ $this->user_id ] = new WP_User(
			$this->user_id,
			array(),
			array( Capabilities::MANAGE_FIELD_SERVICE => true )
		);
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
	}

	protected function tearDown(): void {
		if ( $this->had_uuid_counter ) {
			$GLOBALS['clm_test_uuid_counter'] = $this->original_uuid_counter;
		} else {
			unset( $GLOBALS['clm_test_uuid_counter'] );
		}
		$GLOBALS['wpdb']                       = $this->original_wpdb;
		$GLOBALS['clm_test_users']             = $this->original_users;
		$GLOBALS['clm_test_current_user_id']   = $this->original_user_id;
		$GLOBALS['clm_test_session_token']     = $this->original_session;
		$GLOBALS['clm_test_options']           = $this->original_options;
		$GLOBALS['clm_test_scheduled']         = $this->original_scheduled;
		$cache                                = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, $this->original_access_cache );
	}

	public function test_moved_participant_report_remains_owned_readable_and_editable_by_original_group(): void {
		$participant_id = 'participant-moved';
		$report_id      = 'report-before-move';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = array(
			'group_id'   => 2,
			'active'     => 1,
			'first_name' => 'Moved',
			'last_name'  => 'Publisher',
		);
		$this->wpdb->reports[ $participant_id ] = $this->report(
			$report_id,
			$participant_id,
			1,
			Security::encrypt_json( array( 'remarks' => 'Original note' ), 'field_service.private', $report_id, 1 )
		);

		$listed = Field_Service::list( 7, 2030 );
		self::assertCount( 1, $listed );
		self::assertSame( 1, $listed[0]['groupId'] );
		self::assertSame( 'Original note', $listed[0]['remarks'] );
		$list_query = $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' );
		self::assertStringContainsString( 'r.id IS NOT NULL AND r.group_id IN', $list_query );
		self::assertStringContainsString( 'r.id IS NULL AND (p.active = 1 OR p.leave_date IS NULL) AND p.group_id IN', $list_query );

		Field_Service::put(
			7,
			2030,
			array(
				array(
					'participantId' => $participant_id,
					'groupId'       => 1,
					'ministry'      => true,
					'bibleStudies'  => 2,
					'hours'         => 4.5,
					'pioneerAux'    => false,
					'remarks'       => 'Updated after move',
					'clear'         => false,
				),
			)
		);

		$stored = $this->wpdb->reports[ $participant_id ];
		self::assertSame( 1, $stored['group_id'], 'Existing report ownership must never follow current participant membership.' );
		self::assertSame(
			array( 'remarks' => 'Updated after move' ),
			Security::decrypt_json( (string) $stored['private_payload_encrypted'], 'field_service.private', $report_id, 1 )
		);
		$write_audits = array_values(
			array_filter( $this->wpdb->audits, static fn( array $row ): bool => 'field_service.write' === ( $row['action_name'] ?? null ) )
		);
		self::assertCount( 1, $write_audits );
		self::assertSame( 1, $write_audits[0]['actor_group_id'] );

		$this->wpdb->scopes = array( 2 );
		Access::refresh_user_groups( $this->user_id );
		self::assertSame( array(), Field_Service::list( 7, 2030 ), 'The current group must not gain access to an existing report owned by another group.' );
	}

	public function test_each_listed_publisher_carries_the_pioneer_status_that_decides_hours(): void {
		$this->wpdb->scopes = array( 2 );
		foreach ( array( 'publisher' => 'none', 'pioneer' => 'regular' ) as $participant_id => $status ) {
			$this->wpdb->participants[ $participant_id ] = array(
				'group_id'       => 2,
				'active'         => 1,
				'first_name'     => ucfirst( $participant_id ),
				'last_name'      => 'Example',
				'pioneer_status' => $status,
			);
		}

		$listed = array_column( Field_Service::list( 8, 2030 ), 'pioneerStatus', 'participantId' );

		self::assertSame( array( 'publisher' => 'none', 'pioneer' => 'regular' ), $listed );
		self::assertStringContainsString( 'p.first_name, p.last_name, p.pioneer_status', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ) );
		// The forms offer Hours only to pioneers, or once Auxiliary pioneer is ticked.
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( 'linkReportHours(hoursInput, auxiliaryInput, row.pioneerStatus);', $admin );
		self::assertStringContainsString( 'linkReportHours(hoursInput, auxiliaryInput, person.pioneerStatus);', $admin );
		self::assertStringContainsString( "return pioneerStatus !== 'none' || Boolean(auxiliary) || String(hours ?? '') !== '';", $admin );
		$ops = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-web-ops.mjs' );
		self::assertStringContainsString( "pioneerStatus: typeof raw.pioneerStatus === 'string' ? raw.pioneerStatus : null,", $ops );
		// Ticking Auxiliary pioneer offers Hours (since plugin 0.1.226 it also ticks the ministry on a leader's fill-in).
		self::assertMatchesRegularExpression( "/aux\\.input\\.addEventListener\\('change', (?:syncHours\\)|function \\(\\) \\{\\s*syncHours\\(\\);)/", $ops );
	}

	public function test_new_report_uses_current_participant_group_as_immutable_owner(): void {
		$participant_id = 'participant-current';
		$this->wpdb->scopes = array( 2 );
		$this->wpdb->participants[ $participant_id ] = array(
			'group_id'   => 2,
			'active'     => 1,
			'first_name' => 'Current',
			'last_name'  => 'Publisher',
		);

		$listed = Field_Service::list( 8, 2030 );
		self::assertCount( 1, $listed );
		self::assertNull( $listed[0]['id'] );
		self::assertSame( 2, $listed[0]['groupId'] );

		Field_Service::put(
			8,
			2030,
			array(
				array(
					'participantId' => $participant_id,
					'groupId'       => 2,
					'ministry'      => true,
					'bibleStudies'  => 0,
					'hours'         => null,
					'pioneerAux'    => false,
					'remarks'       => 'New report',
					'clear'         => false,
				),
			)
		);

		$stored = $this->wpdb->reports[ $participant_id ];
		self::assertSame( 2, $stored['group_id'] );
		self::assertSame(
			array( 'remarks' => 'New report' ),
			Security::decrypt_json( (string) $stored['private_payload_encrypted'], 'field_service.private', (string) $stored['id'], 2 )
		);
	}

	public function test_existing_report_with_missing_owner_never_falls_back_to_current_membership(): void {
		$participant_id = 'participant-invalid-owner';
		$this->wpdb->scopes = array( 2 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 2, true, 'Current', 'Publisher', null, null );
		$this->wpdb->reports[ $participant_id ]       = $this->report( 'report-invalid-owner', $participant_id, 1, '' );
		$this->wpdb->reports[ $participant_id ]['group_id'] = null;

		try {
			Field_Service::put( 7, 2030, array( $this->payload( $participant_id, 2 ) ) );
			self::fail( 'Expected missing historical ownership to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'invalid group ownership', $error->getMessage() );
		}

		self::assertNull( $this->wpdb->reports[ $participant_id ]['group_id'] );
		self::assertSame( array(), $this->wpdb->audits );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_blank_rows_use_inclusive_month_membership_while_historical_reports_remain_visible(): void {
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants = array(
			'joins-on-last-day' => $this->participant( 1, true, 'Joins', 'Boundary', '2030-07-31', null ),
			'leaves-on-first-day' => $this->participant( 1, true, 'Leaves', 'Boundary', null, '2030-07-01' ),
			'joins-after-month' => $this->participant( 1, true, 'Joins', 'Too Late', '2030-08-01', null ),
			'leaves-before-month' => $this->participant( 1, true, 'Leaves', 'Too Early', null, '2030-06-30' ),
			'historical-report' => $this->participant( 2, false, 'Historical', 'Publisher', '2030-08-01', null ),
		);
		$this->wpdb->reports['historical-report'] = $this->report(
			'report-historical',
			'historical-report',
			1,
			Security::encrypt_json( array( 'remarks' => 'Retained' ), 'field_service.private', 'report-historical', 1 )
		);

		$listed = Field_Service::list( 7, 2030 );
		$ids    = array_column( $listed, 'participantId' );
		sort( $ids );

		self::assertSame( array( 'historical-report', 'joins-on-last-day', 'leaves-on-first-day' ), $ids );
		$historical = array_values( array_filter( $listed, static fn( array $row ): bool => 'historical-report' === $row['participantId'] ) );
		self::assertSame( 1, $historical[0]['groupId'] );
		self::assertSame( 'Retained', $historical[0]['remarks'] );
		$query = $this->firstQueryContaining( 'p.join_date IS NULL' );
		self::assertStringContainsString( 'p.join_date <= %s', $query );
		self::assertStringContainsString( 'p.leave_date >= %s', $query );
	}

	public function test_new_reports_accept_inclusive_month_boundaries_and_reject_non_overlaps(): void {
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants = array(
			'joins-on-last-day' => $this->participant( 1, true, 'Joins', 'Boundary', '2030-07-31', null ),
			'leaves-on-first-day' => $this->participant( 1, true, 'Leaves', 'Boundary', null, '2030-07-01' ),
			'joins-after-month' => $this->participant( 1, true, 'Joins', 'Too Late', '2030-08-01', null ),
			'leaves-before-month' => $this->participant( 1, true, 'Leaves', 'Too Early', null, '2030-06-30' ),
		);

		$result = Field_Service::put(
			7,
			2030,
			array(
				$this->payload( 'joins-on-last-day' ),
				$this->payload( 'leaves-on-first-day' ),
			)
		);
		self::assertSame( array( 'saved' => 2, 'cleared' => 0 ), $result );
		self::assertArrayHasKey( 'joins-on-last-day', $this->wpdb->reports );
		self::assertArrayHasKey( 'leaves-on-first-day', $this->wpdb->reports );

		foreach ( array( 'joins-after-month', 'leaves-before-month' ) as $participant_id ) {
			try {
				Field_Service::put( 7, 2030, array( $this->payload( $participant_id ) ) );
				self::fail( 'Expected a non-overlapping membership window to reject a new report.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 404, $error->status() );
				self::assertSame( 'participant_not_found', $error->error_code() );
			}
			self::assertArrayNotHasKey( $participant_id, $this->wpdb->reports );
		}
	}

	public function test_historical_report_outside_current_membership_remains_editable_and_clearable(): void {
		$participant_id = 'historical-report';
		$report_id      = 'report-historical';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 2, false, 'Historical', 'Publisher', '2030-08-01', null );
		$this->wpdb->reports[ $participant_id ] = $this->report(
			$report_id,
			$participant_id,
			1,
			Security::encrypt_json( array( 'remarks' => 'Original' ), 'field_service.private', $report_id, 1 )
		);

		$updated = $this->payload( $participant_id, 1 );
		$updated['remarks'] = 'Updated';
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $updated ) ) );
		self::assertSame( 1, $this->wpdb->reports[ $participant_id ]['group_id'] );
		self::assertSame(
			array( 'remarks' => 'Updated' ),
			Security::decrypt_json( (string) $this->wpdb->reports[ $participant_id ]['private_payload_encrypted'], 'field_service.private', $report_id, 1 )
		);

		self::assertSame(
			array( 'saved' => 0, 'cleared' => 1 ),
			Field_Service::put( 7, 2030, array( array( 'participantId' => $participant_id, 'groupId' => 1, 'clear' => true ) ) )
		);
		self::assertArrayNotHasKey( $participant_id, $this->wpdb->reports );
	}

	public function test_saving_an_unchanged_report_leaves_it_with_the_publisher_who_sent_it(): void {
		$participant_id = 'publisher-sent';
		$report_id      = 'report-from-app';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = array(
			'group_id'   => 1,
			'active'     => 1,
			'first_name' => 'Ruth',
			'last_name'  => 'Moyo',
		);
		$sent_from_app = array_replace(
			$this->report( $report_id, $participant_id, 1, Security::encrypt_json( array( 'remarks' => "Line one\nLine two" ), 'field_service.private', $report_id, 1 ) ),
			array( 'submitted_by_participant_id' => $participant_id )
		);
		$same = array(
			'participantId' => $participant_id,
			'groupId'       => 1,
			'ministry'      => true,
			'bibleStudies'  => 1,
			'hours'         => '2.5',
			'pioneerAux'    => false,
			'remarks'       => "Line one\nLine two",
			'clear'         => false,
		);
		$writes = fn(): int => count( array_filter( $this->wpdb->audits, static fn( array $row ): bool => 'field_service.write' === ( $row['action_name'] ?? null ) ) );

		// A page that sends every row (the iPhone/iPad web app before 0.1.186) saves it unchanged.
		$this->wpdb->reports[ $participant_id ] = $sent_from_app;
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $same ) ) );
		self::assertSame( $sent_from_app, $this->wpdb->reports[ $participant_id ], 'The report, its sender and its time stay as they were.' );
		self::assertSame( 0, $writes() );

		// Any real change takes it over, as before, including a remark that lost its line break.
		$changes = array(
			'ministry'     => false,
			'bibleStudies' => 2,
			'hours'        => '2.75',
			'pioneerAux'   => true,
			'remarks'      => 'Line oneLine two',
		);
		foreach ( $changes as $key => $value ) {
			$this->wpdb->reports[ $participant_id ] = $sent_from_app;
			self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( array_replace( $same, array( $key => $value ) ) ) ), $key );
			self::assertNull( $this->wpdb->reports[ $participant_id ]['submitted_by_participant_id'], $key );
		}

		// A report from before encryption compares its plain remark; one that cannot be read is written again.
		$this->wpdb->reports[ $participant_id ] = array_replace( $sent_from_app, array( 'private_payload_encrypted' => null, 'remarks' => "Line one\nLine two" ) );
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $same ) ) );
		$this->wpdb->reports[ $participant_id ] = array_replace( $sent_from_app, array( 'private_payload_encrypted' => 'not a stored payload' ) );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $same ) ) );
	}

	public function test_a_report_sent_or_changed_since_the_page_was_loaded_is_not_replaced(): void {
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array(
			'sent-meanwhile' => $this->participant( 1, true, 'Ruth', 'Moyo', null, null ),
			'still-the-same' => $this->participant( 1, true, 'Sipho', 'Dlamini', null, null ),
			'still-missing'  => $this->participant( 1, true, 'Anele', 'Moyo', null, null ),
		);
		foreach ( array( 'sent-meanwhile', 'still-the-same' ) as $id ) {
			$this->wpdb->reports[ $id ] = array_replace(
				$this->report( 'report-' . $id, $id, 1, Security::encrypt_json( array( 'remarks' => 'Sent from the app' ), 'field_service.private', 'report-' . $id, 1 ) ),
				array( 'submitted_by_participant_id' => $id )
			);
		}
		$before = $this->wpdb->reports;
		$blank  = array_replace( $this->payload( 'sent-meanwhile' ), array( 'expectedUpdatedAt' => null ) );
		$same   = array_replace( $this->payload( 'still-the-same' ), array( 'expectedUpdatedAt' => '2030-07-31 10:00:00' ) );
		$new    = array_replace( $this->payload( 'still-missing' ), array( 'expectedUpdatedAt' => null ) );

		// The page showed no report for the first publisher, or an older one: nothing in the batch is saved.
		foreach (
			array(
				$blank,
				array_replace( $blank, array( 'expectedUpdatedAt' => '2030-07-31 09:59:59' ) ),
				array_replace( $blank, array( 'expectedUpdatedAt' => null, 'clear' => true, 'creditHours' => null ) ),
			) as $stale
		) {
			try {
				Field_Service::put( 7, 2030, array( $new, $stale, $same ) );
				self::fail( 'Expected the newer report to be kept.' );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'report_changed', $error->error_code() );
				self::assertSame( array( 'participantIds' => array( 'sent-meanwhile' ) ), $error->data() );
			}
			self::assertSame( $before, $this->wpdb->reports );
		}

		// A report that was cleared meanwhile does not come back either.
		try {
			Field_Service::put( 7, 2030, array( array_replace( $new, array( 'expectedUpdatedAt' => '2030-07-31 10:00:00' ) ) ) );
			self::fail( 'Expected the cleared report to be noticed.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 'report_changed', $error->error_code() );
		}

		// What the page did show is saved, under a version of its own.
		self::assertSame( array( 'saved' => 2, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $new, $same ) ) );
		self::assertNull( $this->wpdb->reports['still-the-same']['submitted_by_participant_id'] );
		self::assertNotSame( '2030-07-31 10:00:00', $this->wpdb->reports['still-the-same']['updated_at'] );

		// An older page sends no version, and saves as it always did.
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $this->payload( 'sent-meanwhile' ) ) ) );

		$this->expectException( \CLM\OverseerSuite\Domain\Domain_Error::class );
		$this->expectExceptionMessage( 'expectedUpdatedAt is invalid.' );
		Field_Service::put( 7, 2030, array( array_replace( $same, array( 'bibleStudies' => 7, 'expectedUpdatedAt' => 'yesterday' ) ) ) );
	}

	public function test_authoritative_reads_clear_stale_wpdb_errors(): void {
		$participant_id = 'participant-current';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 1, true, 'Current', 'Publisher', null, null );
		Security::current_user_groups();

		$this->wpdb->last_error = 'stale list error';
		self::assertCount( 1, Field_Service::list( 7, 2030 ) );
		self::assertSame( array( '' ), $this->wpdb->read_entry_errors['list'] );

		$this->wpdb->last_error = 'stale write error';
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Field_Service::put( 7, 2030, array( $this->payload( $participant_id ) ) ) );
		self::assertSame( array( '' ), $this->wpdb->read_entry_errors['participant'] );
		self::assertSame( array( '' ), $this->wpdb->read_entry_errors['report'] );
	}

	public function test_list_database_failure_is_not_treated_as_an_empty_result(): void {
		$this->wpdb->scopes          = array( 1 );
		$this->wpdb->list_read_error = 'forced field-service list failure';

		try {
			Field_Service::list( 7, 2030 );
			self::fail( 'Expected a failed field-service list read to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'could not be loaded safely', $error->getMessage() );
		}
		self::assertFalse( (bool) array_filter( $this->wpdb->audits, static fn( array $row ): bool => 'field_service.list_sensitive' === ( $row['action_name'] ?? null ) ) );
	}

	public function test_list_rejects_malformed_rows_and_results_beyond_its_bound(): void {
		$this->wpdb->scopes = array( 1 );
		foreach ( array( array( null ), array( array() ) ) as $malformed_rows ) {
			$this->wpdb->list_rows_override = $malformed_rows;
			try {
				Field_Service::list( 7, 2030 );
				self::fail( 'Expected a malformed field-service row to fail closed.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'could not be loaded safely', $error->getMessage() );
			}
		}

		$valid_row = $this->report( 'report-valid', 'participant-valid', 1, '' ) + array(
			'first_name' => 'Valid',
			'last_name'  => 'Publisher',
		);
		$valid_row['private_payload_encrypted'] = null;
		$valid_row['remarks']                   = '';
		foreach (
			array(
				array( 'group_id' => '1x' ),
				array( 'month' => '7x' ),
				array( 'year' => '2030x' ),
				array( 'participant_id' => str_repeat( 'p', 65 ) ),
				array( 'id' => 'invalid report id' ),
				array( 'ministry' => '0x' ),
				array( 'ministry' => 2 ),
				array( 'bible_studies' => '2x' ),
				array( 'bible_studies' => 1000 ),
				array( 'hours' => 'garbage' ),
				array( 'hours' => '1.234' ),
				array( 'pioneer_aux' => 2 ),
				array( 'remarks' => array() ),
				array( 'private_payload_encrypted' => '' ),
				array( 'created_at' => '2030-02-31 10:00:00' ),
				array( 'updated_at' => null ),
			) as $malformed_values
		) {
			$this->wpdb->list_rows_override = array( array_merge( $valid_row, $malformed_values ) );
			try {
				Field_Service::list( 7, 2030 );
				self::fail( 'Expected lossy or unbounded stored values to fail closed.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'could not be loaded safely', $error->getMessage() );
			}
		}

		$blank_row = array(
			'id'                        => null,
			'participant_id'            => 'participant-valid',
			'group_id'                  => 1,
			'month'                     => null,
			'year'                      => null,
			'ministry'                  => null,
			'bible_studies'             => null,
			'hours'                     => null,
			'pioneer_aux'               => null,
			'remarks'                   => null,
			'private_payload_encrypted' => null,
			'created_at'                => null,
			'updated_at'                => null,
			'first_name'                => 'Valid',
			'last_name'                 => 'Publisher',
		);
		$this->wpdb->list_rows_override = array( array_merge( $blank_row, array( 'ministry' => '0' ) ) );
		try {
			Field_Service::list( 7, 2030 );
			self::fail( 'Expected a blank LEFT JOIN row with report data to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'could not be loaded safely', $error->getMessage() );
		}

		$this->wpdb->list_rows_override = array_fill( 0, 5001, array() );
		try {
			Field_Service::list( 7, 2030 );
			self::fail( 'Expected an oversized field-service list to fail closed.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 413, $error->status() );
			self::assertSame( 'too_many_field_service_rows', $error->error_code() );
		}
		$query = $this->firstQueryContaining( 'LIMIT %d' );
		self::assertStringContainsString( 'ORDER BY p.active DESC, p.last_name, p.first_name, p.id LIMIT %d', $query );
	}

	public function test_list_rejects_a_decrypted_private_payload_with_a_non_string_remark(): void {
		$participant_id = 'participant-invalid-private';
		$report_id      = 'report-invalid-private';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 1, true, 'Invalid', 'Private', null, null );
		$this->wpdb->reports[ $participant_id ] = $this->report(
			$report_id,
			$participant_id,
			1,
			Security::encrypt_json( array( 'remarks' => array( 'not', 'text' ) ), 'field_service.private', $report_id, 1 )
		);

		try {
			Field_Service::list( 7, 2030 );
			self::fail( 'Expected malformed decrypted report data to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'private data is invalid', $error->getMessage() );
		}

		self::assertFalse( (bool) array_filter( $this->wpdb->audits, static fn( array $row ): bool => 'field_service.list_sensitive' === ( $row['action_name'] ?? null ) ) );
	}

	public function test_put_participant_database_failure_is_not_treated_as_not_found(): void {
		$participant_id = 'participant-current';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 1, true, 'Current', 'Publisher', null, null );
		$this->wpdb->participant_read_error = 'forced participant read failure';

		try {
			Field_Service::put( 7, 2030, array( $this->payload( $participant_id ) ) );
			self::fail( 'Expected a failed participant read to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'participant could not be read safely', $error->getMessage() );
		}
		self::assertSame( array(), $this->wpdb->reports );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
		self::assertNotContains( 'COMMIT', $this->wpdb->queries );
	}

	public function test_put_report_database_failure_is_not_treated_as_missing(): void {
		$participant_id = 'participant-current';
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants[ $participant_id ] = $this->participant( 1, true, 'Current', 'Publisher', null, null );
		$this->wpdb->report_read_error = 'forced report read failure';

		try {
			Field_Service::put( 7, 2030, array( $this->payload( $participant_id ) ) );
			self::fail( 'Expected a failed report read to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'existing field-service report could not be read safely', $error->getMessage() );
		}
		self::assertSame( array(), $this->wpdb->reports );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
		self::assertNotContains( 'COMMIT', $this->wpdb->queries );
	}

	/** @return array<string,mixed> */
	private function participant( int $group_id, bool $active, string $first_name, string $last_name, ?string $join_date, ?string $leave_date ): array {
		return array(
			'group_id'   => $group_id,
			'active'     => (int) $active,
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'join_date'  => $join_date,
			'leave_date' => $leave_date,
		);
	}

	public function test_mobile_calls_skip_browser_session_but_keep_group_scope(): void {
		$this->wpdb->scopes = array( 1 );
		$this->wpdb->participants['participant-mobile'] = array(
			'group_id'   => 1,
			'active'     => 1,
			'first_name' => 'Mobile',
			'last_name'  => 'Publisher',
		);
		$GLOBALS['clm_test_session_token'] = '';

		$listed = Field_Service::list( 7, 2030, null, true );
		self::assertCount( 1, $listed );
		self::assertSame( 'participant-mobile', $listed[0]['participantId'] );

		$result = Field_Service::put( 7, 2030, array( $this->payload( 'participant-mobile' ) ), true );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), $result );

		try {
			Field_Service::list( 7, 2030 );
			self::fail( 'The browser-session check was skipped for a cookie request.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertNotEmpty( $error->getMessage() );
		}
		try {
			Field_Service::put( 7, 2030, array( $this->payload( 'participant-mobile' ) ) );
			self::fail( 'The browser-session check was skipped for a cookie write.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertNotEmpty( $error->getMessage() );
		}
	}

	public function test_inactive_non_departed_publishers_appear_at_the_end_and_can_report_while_departed_remain_excluded(): void {
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array(
			'active-b'          => $this->participant( 1, true, 'Zane', 'Zulu', null, null ),
			'inactive-a'        => $this->participant( 1, false, 'Anna', 'Adams', null, null ),
			'inactive-reported' => $this->participant( 1, false, 'Ben', 'Brown', null, null ),
			'inactive-future'   => $this->participant( 1, false, 'Cara', 'Clark', '2030-08-01', null ),
			'departed-inactive' => $this->participant( 1, false, 'Dan', 'Departed', null, '2030-07-15' ),
		);
		$report_id                = 'report-inactive-saved';
		$this->wpdb->reports['inactive-reported'] = $this->report(
			$report_id,
			'inactive-reported',
			1,
			Security::encrypt_json( array( 'remarks' => 'Reported anyway' ), 'field_service.private', $report_id, 1 )
		);

		$listed = Field_Service::list( 7, 2030 );
		self::assertSame(
			array( 'active-b', 'inactive-a', 'inactive-reported' ),
			array_column( $listed, 'participantId' ),
			'Active publishers come first, then inactive non-departed publishers; departed and future-joined remain excluded.'
		);
		self::assertSame(
			array( true, false, false ),
			array_column( $listed, 'participantActive' )
		);

		self::assertStringContainsString( 'ORDER BY p.active DESC, p.last_name, p.first_name, p.id', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ) );

		$this->wpdb->queries     = array();
		$without_inactive_blanks = Field_Service::list( 7, 2030, null, false, null, false, false );
		self::assertStringContainsString( 'ORDER BY p.last_name, p.first_name, p.id', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ), 'Without inactive blank rows the list keeps plain surname order.' );
		self::assertSame(
			array( 'active-b', 'inactive-reported' ),
			array_column( $without_inactive_blanks, 'participantId' ),
			'Omitting unreported inactive publishers keeps saved inactive reports while dropping blank inactive rows.'
		);

		$result = Field_Service::put( 7, 2030, array( $this->payload( 'inactive-a' ) ) );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), $result );
		self::assertArrayHasKey( 'inactive-a', $this->wpdb->reports );
		self::assertSame(
			array( 'active-b', 'inactive-a', 'inactive-reported' ),
			array_column( Field_Service::list( 7, 2030, null, false, null, false, false ), 'participantId' ),
			'Once an inactive publisher saves a report, omitting blank inactive rows keeps their saved report.'
		);

		foreach ( array( 'departed-inactive', 'inactive-future' ) as $blocked_id ) {
			try {
				Field_Service::put( 7, 2030, array( $this->payload( $blocked_id ) ) );
				self::fail( "Expected {$blocked_id} to be rejected when creating a new report." );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 404, $error->status() );
				self::assertSame( 'participant_not_found', $error->error_code() );
			}
		}
	}

	/**
	 * Apps before 0.61.0 show no Inactive label, so a phone is sent inactive publishers who
	 * have not reported only when it asks (includeInactive=1); otherwise the answer is the one
	 * those apps always had: saved reports of inactive publishers included, in surname order
	 * (the double keeps insertion order unless the query says p.active DESC).
	 */
	public function test_phones_get_unreported_inactive_publishers_only_when_they_ask(): void {
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array(
			'active-b'          => $this->participant( 1, true, 'Zane', 'Zulu', null, null ),
			'inactive-a'        => $this->participant( 1, false, 'Anna', 'Adams', null, null ),
			'inactive-reported' => $this->participant( 1, false, 'Ben', 'Brown', null, null ),
			'departed-inactive' => $this->participant( 1, false, 'Dan', 'Departed', null, '2030-07-15' ),
		);
		$report_id                                = 'report-inactive-mobile';
		$this->wpdb->reports['inactive-reported'] = $this->report(
			$report_id,
			'inactive-reported',
			1,
			Security::encrypt_json( array( 'remarks' => '' ), 'field_service.private', $report_id, 1 )
		);
		$device   = new ReflectionProperty( Mobile::class, 'device' );
		$previous = $device->getValue();
		$GLOBALS['clm_test_session_token'] = '';
		try {
			$device->setValue(
				null,
				array(
					'id'             => 'device-1',
					'participant_id' => null,
					'mode'           => 'admin',
					'scopes'         => 'field-service:read field-service:write',
				)
			);
			$listed = static fn( array $answer ): array => array_column( $answer['reports'], 'participantActive', 'participantId' );

			foreach ( array( null, '', '0', 'false', 'yes' ) as $absent ) {
				$this->wpdb->queries = array();
				self::assertSame(
					array( 'active-b' => true, 'inactive-reported' => false ),
					$listed( Mobile::field_service( '7', '2030', null, $absent ) ),
					'Without includeInactive=1 the answer is the one older apps always had.'
				);
				self::assertStringContainsString( 'r.id IS NULL AND p.active = 1 AND p.group_id IN', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ) );
				self::assertStringContainsString( 'ORDER BY p.last_name, p.first_name, p.id', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ) );
			}

			foreach ( array( '1', 'true', 1, true ) as $asked ) {
				$this->wpdb->queries = array();
				self::assertSame(
					array( 'active-b' => true, 'inactive-a' => false, 'inactive-reported' => false ),
					$listed( Mobile::field_service( '7', '2030', null, $asked ) ),
					'With includeInactive=1 inactive non-departed publishers follow the active ones.'
				);
				self::assertStringContainsString( 'ORDER BY p.active DESC, p.last_name, p.first_name, p.id', $this->firstQueryContaining( 'CASE WHEN r.id IS NULL' ) );
			}
		} finally {
			$device->setValue( null, $previous );
		}

		// The route hands the query value to the handler; no new scope is needed for it.
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertStringContainsString( "Mobile::field_service( \$request->get_param( 'month' ), \$request->get_param( 'year' ), \$request->get_param( 'groupId' ), \$request->get_param( 'includeInactive' ) )", $routes );
	}

	public function test_put_batches_mixed_mutations_into_six_queries_with_ascending_lock_order(): void {
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array(
			'p-charlie' => $this->participant( 1, true, 'Charlie', 'C', null, null ),
			'p-alpha'   => $this->participant( 1, true, 'Alpha', 'A', null, null ),
			'p-delta'   => $this->participant( 1, true, 'Delta', 'D', null, null ),
			'p-bravo'   => $this->participant( 1, true, 'Bravo', 'B', null, null ),
		);
		$this->wpdb->reports      = array(
			'p-alpha'   => $this->report( 'r-alpha', 'p-alpha', 1, Security::encrypt_json( array( 'remarks' => 'Old' ), 'field_service.private', 'r-alpha', 1 ) ),
			'p-bravo'   => $this->report( 'r-bravo', 'p-bravo', 1, Security::encrypt_json( array( 'remarks' => 'Clear me' ), 'field_service.private', 'r-bravo', 1 ) ),
			'p-delta'   => $this->report( 'r-delta', 'p-delta', 1, Security::encrypt_json( array( 'remarks' => 'Same' ), 'field_service.private', 'r-delta', 1 ) ),
		);
		// Warm group scope cache so executed queries only reflect Field_Service::put().
		Security::current_user_groups();
		$this->wpdb->queries  = array();
		$this->wpdb->executed = array();

		$result = Field_Service::put(
			7,
			2030,
			array(
				// Unsorted participant IDs: insert (null hours), update (decimal hours), clear, unchanged no-op.
				$this->payload( 'p-charlie', 1 ),
				array_replace( $this->payload( 'p-alpha', 1 ), array( 'hours' => 12.5, 'remarks' => 'Updated' ) ),
				array( 'participantId' => 'p-bravo', 'groupId' => 1, 'clear' => true ),
				array(
					'participantId' => 'p-delta',
					'groupId'       => 1,
					'ministry'      => true,
					'bibleStudies'  => 1,
					'hours'         => '2.50',
					'pioneerAux'    => false,
					'remarks'       => 'Same',
					'clear'         => false,
				),
			)
		);

		self::assertSame( array( 'saved' => 2, 'cleared' => 1 ), $result );
		self::assertArrayHasKey( 'p-charlie', $this->wpdb->reports );
		self::assertNull( $this->wpdb->reports['p-charlie']['hours'] );
		self::assertNull( $this->wpdb->reports['p-charlie']['remarks'] );
		self::assertNull( $this->wpdb->reports['p-charlie']['submitted_by_participant_id'] );
		self::assertSame( '12.50', $this->wpdb->reports['p-alpha']['hours'] );
		self::assertArrayNotHasKey( 'p-bravo', $this->wpdb->reports );

		$tx_queries = $this->transactionQueries();
		self::assertCount( 6, $tx_queries, 'A mixed batch runs two reads, one delete, one change, one insert and one audit query.' );

		// Deadlock-safe ascending lock order: participants before field_service_reports.
		self::assertStringContainsString( 'ORDER BY id ASC FOR UPDATE', $tx_queries[0]['sql'] );
		self::assertSame( array( 'p-alpha', 'p-bravo', 'p-charlie', 'p-delta' ), array_slice( $tx_queries[0]['args'], 1 ) );
		self::assertStringContainsString( 'ORDER BY participant_id ASC FOR UPDATE', $tx_queries[1]['sql'] );
		self::assertSame( array( 'p-alpha', 'p-bravo', 'p-charlie', 'p-delta', 7, 2030 ), array_slice( $tx_queries[1]['args'], 1 ) );

		// DELETE first, then the stored report changed in place by its own id, then
		// the new report as a plain insert, then one audit insert for the batch.
		self::assertStringStartsWith( 'DELETE FROM %i WHERE id IN', $tx_queries[2]['sql'] );
		self::assertStringStartsWith( 'INSERT INTO %i (id, participant_id,', $tx_queries[3]['sql'] );
		self::assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $tx_queries[3]['sql'] );
		self::assertSame( 'r-alpha', $tx_queries[3]['args'][1] );
		self::assertSame( 1, substr_count( $tx_queries[3]['sql'], '(%s, %s,' ), 'Only the stored report may go through the upsert.' );
		self::assertStringStartsWith( 'INSERT INTO %i (id, participant_id,', $tx_queries[4]['sql'] );
		self::assertStringNotContainsString( 'ON DUPLICATE KEY UPDATE', $tx_queries[4]['sql'], 'A new report must be a plain insert, so a hidden duplicate is refused.' );
		self::assertSame( 'p-charlie', $tx_queries[4]['args'][2] );
		// Literal NULL emitted for null hours, remarks, and submitted_by_participant_id.
		self::assertStringContainsString( '%d, NULL, NULL, %d, NULL, %s, NULL, %s, %s)', $tx_queries[4]['sql'] );
		self::assertStringContainsString( '%d, %s, NULL, %d, NULL, %s, NULL, %s, %s)', $tx_queries[3]['sql'] );
		self::assertStringStartsWith( 'INSERT INTO %i (event_uuid, occurred_at,', $tx_queries[5]['sql'] );
		// The changed report keeps its id, owner and creation time.
		self::assertSame( 'r-alpha', $this->wpdb->reports['p-alpha']['id'] );
		self::assertSame( '2030-07-31 10:00:00', $this->wpdb->reports['p-alpha']['created_at'] );

		// 1 delete + 2 write + 1 batch_write = 4 audit rows in one query, sharing request_id and occurred_at.
		self::assertCount( 4, $this->wpdb->audits );
		self::assertSame(
			array( 'field_service.write', 'field_service.write', 'field_service.delete', 'field_service.batch_write' ),
			array_column( $this->wpdb->audits, 'action_name' )
		);
		self::assertCount( 1, array_unique( array_column( $this->wpdb->audits, 'request_id' ) ) );
		self::assertCount( 1, array_unique( array_column( $this->wpdb->audits, 'occurred_at' ) ) );
	}

	public function test_put_250_report_batch_runs_in_at_most_six_queries(): void {
		$this->wpdb->scopes = array( 1 );
		$batch              = array();
		for ( $i = 1; $i <= 250; $i++ ) {
			$pid                               = sprintf( 'p-%03d', $i );
			$this->wpdb->participants[ $pid ]  = $this->participant( 1, true, 'First' . $i, 'Last' . $i, null, null );
			if ( $i <= 50 ) {
				// Existing reports to clear.
				$rid                         = sprintf( 'r-%03d', $i );
				$this->wpdb->reports[ $pid ] = $this->report( $rid, $pid, 1, Security::encrypt_json( array( 'remarks' => '' ), 'field_service.private', $rid, 1 ) );
				$batch[]                     = array( 'participantId' => $pid, 'groupId' => 1, 'clear' => true );
			} elseif ( $i <= 150 ) {
				// Existing reports to update.
				$rid                         = sprintf( 'r-%03d', $i );
				$this->wpdb->reports[ $pid ] = $this->report( $rid, $pid, 1, Security::encrypt_json( array( 'remarks' => '' ), 'field_service.private', $rid, 1 ) );
				$batch[]                     = array_replace( $this->payload( $pid, 1 ), array( 'bibleStudies' => 3 ) );
			} else {
				// New reports to insert.
				$batch[] = $this->payload( $pid, 1 );
			}
		}
		Security::current_user_groups();
		$this->wpdb->queries  = array();
		$this->wpdb->executed = array();

		$result = Field_Service::put( 7, 2030, $batch );

		self::assertSame( array( 'saved' => 200, 'cleared' => 50 ), $result );
		self::assertCount( 200, $this->wpdb->reports );
		self::assertCount( 251, $this->wpdb->audits );

		$tx_queries = $this->transactionQueries();
		self::assertLessThanOrEqual(
			6,
			count( $tx_queries ),
			'A 250-report batch must run at most 6 SQL queries inside the transaction, however many reports it holds.'
		);
	}

	public function test_put_handles_duplicate_participant_ids_and_empty_batch(): void {
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array(
			'p-dup-clear-insert' => $this->participant( 1, true, 'Dup', 'One', null, null ),
			'p-dup-insert-clear' => $this->participant( 1, true, 'Dup', 'Two', null, null ),
			'p-dup-update-same'  => $this->participant( 1, true, 'Dup', 'Three', null, null ),
		);
		$this->wpdb->reports      = array(
			'p-dup-clear-insert' => $this->report( 'r-orig-1', 'p-dup-clear-insert', 1, Security::encrypt_json( array( 'remarks' => 'Old' ), 'field_service.private', 'r-orig-1', 1 ) ),
			'p-dup-update-same'  => $this->report( 'r-orig-3', 'p-dup-update-same', 1, Security::encrypt_json( array( 'remarks' => 'Old' ), 'field_service.private', 'r-orig-3', 1 ) ),
		);
		Security::current_user_groups();
		$this->wpdb->queries  = array();
		$this->wpdb->executed = array();

		$result = Field_Service::put(
			7,
			2030,
			array(
				// Clear then re-insert same participant.
				array( 'participantId' => 'p-dup-clear-insert', 'groupId' => 1, 'clear' => true ),
				array_replace( $this->payload( 'p-dup-clear-insert', 1 ), array( 'bibleStudies' => 4, 'remarks' => 'Fresh' ) ),
				// Insert then clear same participant (never persisted in DB).
				$this->payload( 'p-dup-insert-clear', 1 ),
				array( 'participantId' => 'p-dup-insert-clear', 'groupId' => 1, 'clear' => true ),
				// Update then repeat identical payload (second item is a no-op via stored_report_matches).
				array_replace( $this->payload( 'p-dup-update-same', 1 ), array( 'bibleStudies' => 5, 'remarks' => 'Changed' ) ),
				array_replace( $this->payload( 'p-dup-update-same', 1 ), array( 'bibleStudies' => 5, 'remarks' => 'Changed' ) ),
			)
		);

		self::assertSame( array( 'saved' => 3, 'cleared' => 2 ), $result );
		self::assertArrayHasKey( 'p-dup-clear-insert', $this->wpdb->reports );
		self::assertNotSame( 'r-orig-1', $this->wpdb->reports['p-dup-clear-insert']['id'] );
		self::assertSame( 4, (int) $this->wpdb->reports['p-dup-clear-insert']['bible_studies'] );
		self::assertArrayNotHasKey( 'p-dup-insert-clear', $this->wpdb->reports );
		self::assertSame( 5, (int) $this->wpdb->reports['p-dup-update-same']['bible_studies'] );

		// The cleared report is deleted before the same publisher's new report is
		// inserted; the changed report is an upsert by its own id, the re-added one
		// a plain insert under a new id.
		$tx_queries = $this->transactionQueries();
		self::assertCount( 6, $tx_queries );
		self::assertStringStartsWith( 'DELETE FROM %i WHERE id IN', $tx_queries[2]['sql'] );
		self::assertSame( array( 'r-orig-1' ), array_slice( $tx_queries[2]['args'], 1 ) );
		self::assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $tx_queries[3]['sql'] );
		self::assertSame( 'r-orig-3', $tx_queries[3]['args'][1] );
		self::assertStringStartsWith( 'INSERT INTO %i (id, participant_id,', $tx_queries[4]['sql'] );
		self::assertStringNotContainsString( 'ON DUPLICATE KEY UPDATE', $tx_queries[4]['sql'] );
		self::assertSame( 'p-dup-clear-insert', $tx_queries[4]['args'][2] );
		self::assertSame( 'r-orig-3', $this->wpdb->reports['p-dup-update-same']['id'] );

		// Empty batch skips all IN (...) queries and still writes field_service.batch_write.
		$this->wpdb->queries  = array();
		$this->wpdb->executed = array();
		$this->wpdb->audits   = array();

		$empty = Field_Service::put( 7, 2030, array() );
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), $empty );
		$empty_tx = $this->transactionQueries();
		self::assertCount( 1, $empty_tx );
		self::assertStringStartsWith( 'INSERT INTO %i (event_uuid, occurred_at,', $empty_tx[0]['sql'] );
		self::assertCount( 1, $this->wpdb->audits );
		self::assertSame( 'field_service.batch_write', $this->wpdb->audits[0]['action_name'] );
	}

	public function test_put_refuses_a_stored_report_whose_publisher_id_is_spelt_in_another_letter_case(): void {
		// The id columns are byte-exact, so this needs a column whose collation was
		// changed: the database then matches 'p-case' to a report stored for 'P-Case'.
		// It must not be taken for a missing report: a new id would be staged and its
		// private remark encrypted for that id, leaving the stored row unreadable.
		$this->wpdb->scopes                 = array( 1 );
		$this->wpdb->participants['p-case'] = $this->participant( 1, true, 'Casey', 'Case', null, null );
		$stored                             = $this->report( 'r-case', 'P-Case', 1, Security::encrypt_json( array( 'remarks' => 'Kept' ), 'field_service.private', 'r-case', 1 ) );
		$this->wpdb->reports['P-Case']      = $stored;

		foreach ( array( array_replace( $this->payload( 'p-case', 1 ), array( 'bibleStudies' => 9 ) ), array( 'participantId' => 'p-case', 'groupId' => 1, 'clear' => true ) ) as $item ) {
			$this->wpdb->executed = array();
			$this->wpdb->audits   = array();
			try {
				Field_Service::put( 7, 2030, array( $item ) );
				self::fail( 'A report matched only by letter case was accepted.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The existing field-service report could not be read safely.', $error->getMessage() );
			}
			self::assertSame( array( 'P-Case' => $stored ), $this->wpdb->reports );
			self::assertSame( array(), $this->wpdb->audits );
			self::assertContains( 'ROLLBACK', array_column( $this->wpdb->executed, 'sql' ) );
			foreach ( $this->wpdb->executed as $entry ) {
				self::assertStringStartsNotWith( 'INSERT INTO', $entry['sql'] );
				self::assertStringStartsNotWith( 'DELETE FROM', $entry['sql'] );
			}
		}
	}

	public function test_put_never_overwrites_a_stored_report_it_did_not_read(): void {
		// A new report is a plain insert. If a row the locking read did not return
		// already holds that publisher's month, the save is refused as a conflict
		// instead of changing that row through its unique key.
		$this->wpdb->scopes                   = array( 1 );
		$this->wpdb->participants['p-hidden'] = $this->participant( 1, true, 'Hidden', 'Row', null, null );
		$stored                               = $this->report( 'r-hidden', 'p-hidden', 1, Security::encrypt_json( array( 'remarks' => 'Kept' ), 'field_service.private', 'r-hidden', 1 ) );
		$this->wpdb->reports['p-hidden']      = $stored;
		$this->wpdb->hide_reports_from_batch_read = true;

		try {
			Field_Service::put( 7, 2030, array( array_replace( $this->payload( 'p-hidden', 1 ), array( 'bibleStudies' => 9, 'remarks' => 'New' ) ) ) );
			self::fail( 'A report that was not read was overwritten.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'slot_conflict', $error->error_code() );
		}
		self::assertSame( array( 'p-hidden' => $stored ), $this->wpdb->reports );
		self::assertSame( array(), $this->wpdb->audits );
		self::assertContains( 'ROLLBACK', array_column( $this->wpdb->executed, 'sql' ) );
	}

	public function test_a_page_that_does_not_know_credit_hours_never_erases_them(): void {
		$stored = array_replace(
			$this->report( 'r-alpha', 'p-alpha', 1, Security::encrypt_json( array( 'remarks' => 'Same' ), 'field_service.private', 'r-alpha', 1 ) ),
			array( 'credit_hours' => '6.50' )
		);
		$put    = static fn( array $item ): array => Field_Service::put( 7, 2030, array( $item ) );
		$old    = $this->payload( 'p-alpha', 1 );
		$credit = fn(): mixed => $this->wpdb->reports['p-alpha']['credit_hours'];
		$this->wpdb->scopes       = array( 1 );
		$this->wpdb->participants = array( 'p-alpha' => $this->participant( 1, true, 'Alpha', 'A', null, null ) );

		// A changed report without the key keeps the credit hours.
		$this->wpdb->reports = array( 'p-alpha' => $stored );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), $put( array_replace( $old, array( 'hours' => 9 ) ) ) );
		self::assertSame( 6.5, (float) $credit() );
		self::assertSame( 9.0, (float) $this->wpdb->reports['p-alpha']['hours'] );
		self::assertSame( 6.5, Field_Service::list( 7, 2030, 1 )[0]['creditHours'] );

		// An unchanged one without the key is still no change at all.
		$this->wpdb->reports = array( 'p-alpha' => $stored );
		self::assertSame( 0, $put( array_replace( $old, array( 'bibleStudies' => 1, 'hours' => 2.5, 'remarks' => 'Same' ) ) )['saved'] );
		self::assertSame( $stored, $this->wpdb->reports['p-alpha'] );

		// It cannot clear what it does not show either.
		$clear = array( 'participantId' => 'p-alpha', 'groupId' => 1, 'clear' => true );
		try {
			$put( $clear );
			self::fail( 'Credit hours were deleted by a page that does not show them.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( array( 409, 'report_has_credit' ), array( $error->status(), $error->error_code() ) );
		}
		self::assertSame( $stored, $this->wpdb->reports['p-alpha'] );

		// A page that shows them changes and clears them.
		self::assertSame( 1, $put( array_replace( $old, array( 'bibleStudies' => 1, 'hours' => 2.5, 'remarks' => 'Same', 'creditHours' => '7.25' ) ) )['saved'], 'Credit hours alone are a change.' );
		self::assertSame( 7.25, (float) $credit() );
		foreach ( array( null, '', 0 ) as $none ) {
			$this->wpdb->reports = array( 'p-alpha' => $stored );
			$put( $old + array( 'creditHours' => $none ) );
			self::assertNull( $credit(), var_export( $none, true ) );
		}
		$this->wpdb->reports = array( 'p-alpha' => $stored );
		self::assertSame( array( 'saved' => 0, 'cleared' => 1 ), $put( $clear + array( 'creditHours' => null ) ) );
		self::assertSame( array(), $this->wpdb->reports );

		foreach ( array( -1, 744.01, 1.234, 'abc' ) as $bad ) {
			try {
				$put( $old + array( 'creditHours' => $bad ) );
				self::fail( 'Accepted credit hours: ' . var_export( $bad, true ) );
			} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
	}

	public function test_remind_enforces_group_scope_open_period_skips_and_rate_limit(): void {
		\CLM\OverseerSuite\Domain\Notifications::reset_table_exists_cache();
		$open = \CLM\OverseerSuite\Domain\Self_Reports::open_periods()[0];
		$month = $open['month'];
		$year  = $open['year'];

		$this->wpdb->participants = array(
			'p-leader'   => array( 'group_id' => 1, 'active' => 1, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => 'Leader', 'last_name' => 'One' ),
			'p-missing'  => array( 'group_id' => 1, 'active' => 1, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => 'Sipho', 'last_name' => 'Zulu' ),
			'p-reported' => array( 'group_id' => 1, 'active' => 1, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => 'Thandi', 'last_name' => 'Dlamini' ),
			'p-inactive' => array( 'group_id' => 1, 'active' => 0, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => 'Old', 'last_name' => 'Member' ),
			'p-other'    => array( 'group_id' => 2, 'active' => 1, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => 'Other', 'last_name' => 'Group' ),
		);
		$this->wpdb->reports = array(
			'p-reported' => array(
				'id'                        => 'r-reported',
				'participant_id'            => 'p-reported',
				'group_id'                  => 1,
				'month'                     => $month,
				'year'                      => $year,
				'ministry'                  => 1,
				'bible_studies'             => 0,
				'hours'                     => null,
				'pioneer_aux'               => 0,
				'remarks'                   => null,
				'private_payload_encrypted' => Security::encrypt_json( array( 'remarks' => '' ), 'field_service.private', 'r-reported', 1 ),
				'created_at'                => '2026-01-01 00:00:00',
				'updated_at'                => '2026-01-01 00:00:00',
			),
		);

		// 1. Closed month is rejected with 409 report_month_closed.
		try {
			Field_Service::as_device_leader(
				'dev-leader',
				'p-leader',
				array( 1 => 'overseer' ),
				static fn(): array => Field_Service::remind( 1, 2020, array( 'p-missing' ), true )
			);
			self::fail( 'Expected closed month to be rejected.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'report_month_closed', $error->error_code() );
		}

		// 2. Publisher outside led group is rejected with 403 group_leader_outside_group.
		try {
			Field_Service::as_device_leader(
				'dev-leader',
				'p-leader',
				array( 1 => 'overseer' ),
				static fn(): array => Field_Service::remind( $month, $year, array( 'p-other' ), true )
			);
			self::fail( 'Expected outside group target to be rejected.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'group_leader_outside_group', $error->error_code() );
		}

		// 3. Unknown publisher is rejected with the same 403 group_leader_outside_group.
		try {
			Field_Service::as_device_leader(
				'dev-leader',
				'p-leader',
				array( 1 => 'overseer' ),
				static fn(): array => Field_Service::remind( $month, $year, array( 'p-unknown' ), true )
			);
			self::fail( 'Expected unknown target on leader path to be rejected.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'group_leader_outside_group', $error->error_code() );
		}

		// 4. Eligible target is sent; reported, inactive, and self targets are skipped cleanly.
		$first = Field_Service::as_device_leader(
			'dev-leader',
			'p-leader',
			array( 1 => 'overseer' ),
			static fn(): array => Field_Service::remind( $month, $year, array( 'p-missing', 'p-reported', 'p-inactive', 'p-leader' ), true )
		);
		self::assertSame( 1, $first['sent'] );
		self::assertSame( 3, $first['skipped'] );
		self::assertSame( 0, $first['rateLimited'] );
		self::assertSame(
			array(
				array( 'participantId' => 'p-missing', 'status' => 'sent' ),
				array( 'participantId' => 'p-reported', 'status' => 'already_reported' ),
				array( 'participantId' => 'p-inactive', 'status' => 'inactive' ),
				array( 'participantId' => 'p-leader', 'status' => 'self' ),
			),
			$first['results']
		);
		self::assertCount( 1, $this->wpdb->notifications );
		self::assertSame( 'p-missing', $this->wpdb->notifications[0]['recipient_participant_id'] );
		self::assertSame( 'report_reminder_nudge', $this->wpdb->notifications[0]['kind'] );

		$audit = end( $this->wpdb->audits );
		self::assertIsArray( $audit );
		self::assertSame( 'field_service.remind', $audit['action_name'] ?? null );
		$meta = json_decode( (string) ( $audit['metadata'] ?? '{}' ), true );
		self::assertSame( 'dev-leader', $meta['deviceId'] ?? null );
		self::assertSame( 'overseer', $meta['leaderRole'] ?? null );

		// 5. Repeat nudge within 24 hours is rate-limited cleanly without sending another notification.
		$second = Field_Service::as_device_leader(
			'dev-leader',
			'p-leader',
			array( 1 => 'overseer' ),
			static fn(): array => Field_Service::remind( $month, $year, array( 'p-missing' ), true )
		);
		self::assertSame( 0, $second['sent'] );
		self::assertSame( 0, $second['skipped'] );
		self::assertSame( 1, $second['rateLimited'] );
		self::assertSame(
			array( array( 'participantId' => 'p-missing', 'status' => 'rate_limited' ) ),
			$second['results']
		);
		self::assertCount( 1, $this->wpdb->notifications );

		// 6. A linked WP Admin user cannot remind themselves even when $leader is null,
		// and mark_remindable omits their own row while marking cooled-down rows as reminded.
		$this->wpdb->scopes                        = array( 1 );
		$this->wpdb->user_links[ $this->user_id ]  = array(
			'id'                 => 'link-' . $this->user_id,
			'wp_user_id'         => (string) $this->user_id,
			'participant_id'     => 'p-leader',
			'updated_at'         => '2026-01-01 00:00:00',
			'group_id'           => '1',
			'first_name'         => 'Leader',
			'last_name'          => 'One',
			'participant_active' => '1',
			'group_label'        => 'Group 1',
			'group_active'       => '1',
			'group_deleted_at'   => null,
		);
		$wp_admin_self = Field_Service::remind( $month, $year, array( 'p-leader' ), true );
		self::assertSame( 0, $wp_admin_self['sent'] );
		self::assertSame( 1, $wp_admin_self['skipped'] );
		self::assertSame(
			array( array( 'participantId' => 'p-leader', 'status' => 'self' ) ),
			$wp_admin_self['results']
		);
		$marked = Field_Service::mark_remindable(
			array(
				array( 'id' => null, 'participantId' => 'p-leader', 'participantActive' => true ),
				array( 'id' => null, 'participantId' => 'p-missing', 'participantActive' => true ),
			),
			$month,
			$year,
			Field_Service::current_user_participant_id()
		);
		self::assertArrayNotHasKey( 'canRemind', $marked[0] );
		self::assertArrayNotHasKey( 'remindStatus', $marked[0] );
		self::assertArrayNotHasKey( 'canRemind', $marked[1] );
		self::assertSame( 'reminded', $marked[1]['remindStatus'] ?? null );
	}

	public function test_a_reminder_that_failed_before_anybody_was_told_can_be_sent_again_at_once(): void {
		\CLM\OverseerSuite\Domain\Notifications::reset_table_exists_cache();
		$open  = \CLM\OverseerSuite\Domain\Self_Reports::open_periods()[0];
		$month = $open['month'];
		$year  = $open['year'];
		foreach ( array( 'p-first' => 'Sipho', 'p-second' => 'Naledi', 'p-third' => 'David' ) as $id => $first_name ) {
			$this->wpdb->participants[ $id ] = array( 'group_id' => 1, 'active' => 1, 'join_date' => '2020-01-01', 'leave_date' => null, 'pioneer_status' => 'none', 'first_name' => $first_name, 'last_name' => 'Example' );
		}
		$remind = static fn( array $ids ): array => Field_Service::as_device_leader(
			'dev-leader',
			'p-leader',
			array( 1 => 'overseer' ),
			static fn(): array => Field_Service::remind( $month, $year, $ids, true )
		);

		// Somebody else's reminder of today keeps its slot, whatever fails later.
		self::assertSame( 1, $remind( array( 'p-third' ) )['sent'] );
		$this->wpdb->notifications = array();

		$failures = array(
			'the audit event is not recorded' => function (): void {
				$this->wpdb->fail_next_audit = true;
			},
			'the store is busy at the second publisher' => function (): void {
				$this->wpdb->refuse_lock_in = 2;
			},
		);
		foreach ( $failures as $when => $fail ) {
			$fail();
			try {
				$remind( array( 'p-first', 'p-second', 'p-third' ) );
				self::fail( "The reminder must fail when $when." );
			} catch ( RuntimeException $error ) {
				self::assertNotInstanceOf( \CLM\OverseerSuite\Domain\Domain_Error::class, $error, $when );
			}
			self::assertSame( array(), $this->wpdb->notifications, $when );
		}

		$retry = $remind( array( 'p-first', 'p-second', 'p-third' ) );
		self::assertSame( array( 'sent', 'sent', 'rate_limited' ), array_column( $retry['results'], 'status' ) );
		self::assertSame( array( 'p-first', 'p-second' ), array_column( $this->wpdb->notifications, 'recipient_participant_id' ) );
	}

	/**
	 * Return non-transaction-control statements executed inside the last START TRANSACTION..COMMIT block.
	 *
	 * @return list<array{sql:string,args:list<mixed>}>
	 */
	private function transactionQueries(): array {
		$in_tx = false;
		$out   = array();
		foreach ( $this->wpdb->executed as $entry ) {
			if ( 'START TRANSACTION' === $entry['sql'] ) {
				$in_tx = true;
				$out   = array();
				continue;
			}
			if ( 'COMMIT' === $entry['sql'] || 'ROLLBACK' === $entry['sql'] ) {
				$in_tx = false;
				continue;
			}
			if ( $in_tx ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private function payload( string $participant_id, int $group_id = 1 ): array {
		return array(
			'participantId' => $participant_id,
			'groupId'       => $group_id,
			'ministry'      => true,
			'bibleStudies'  => 0,
			'hours'         => null,
			'pioneerAux'    => false,
			'remarks'       => '',
			'clear'         => false,
		);
	}

	/** @return array<string,mixed> */
	private function report( string $id, string $participant_id, int $group_id, string $encrypted ): array {
		return array(
			'id'                        => $id,
			'participant_id'            => $participant_id,
			'group_id'                  => $group_id,
			'month'                     => 7,
			'year'                      => 2030,
			'ministry'                  => 1,
			'bible_studies'             => 1,
			'hours'                     => '2.50',
			'pioneer_aux'               => 0,
			'remarks'                   => null,
			'private_payload_encrypted' => $encrypted,
			'created_at'                => '2030-07-31 10:00:00',
			'updated_at'                => '2030-07-31 10:00:00',
		);
	}

	private function firstQueryContaining( string $fragment ): string {
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( $query, $fragment ) ) {
				return $query;
			}
		}
		self::fail( 'Expected query fragment was not recorded: ' . $fragment );
	}
}
