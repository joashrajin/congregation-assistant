<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Special_Assignments;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/** Minimal REST response, as MobileBackendTest declares it, for running this file alone. */
	class WP_REST_Response {
		/** @var array<string,string> */
		private array $headers = array();

		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function header( string $name, string $value ): void {
			$this->headers[ $name ] = $value;
		}
	}
}

/**
 * In-memory wpdb double for group leadership, the month's field-service rows,
 * report writes, the access lock, inbox alerts and audit events.
 */
final class GroupLeaderWpdb {
	public string $prefix     = 'wp_';
	public string $options    = 'wp_options';
	public string $last_error = '';
	public int $insert_id     = 100;
	/** @var array<int,array{label:string,order:int,active:int,deleted_at:?string,merged_into_group_id:?int,primary_participant_id:?string,assistant_participant_id:?string}> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> Reports keyed by participant ID (one month in these tests). */
	public array $reports = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<array<string,mixed>> */
	public array $notifications = array();
	/** @var list<int> Group scope of the WordPress account on administrator-path tests. */
	public array $scopes = array();
	/** @var list<string> Every statement, in order. */
	public array $queries = array();
	/** A statement whose text contains this fails, as a database error would. */
	public ?string $failQuery = null;
	public bool $deviceRevoked = false;
	/** @var array<string,list<string>> Report_Delegates::subjects_for(): delegate => the people he may report for. */
	public array $reportsFor = array();
	/** @var array<string,list<string>> Publishers with an approved auxiliary pioneer application, by 'YYYY-MM'. */
	public array $approvedAuxiliary = array();
	/** @var list<string> Publishers with a connected app or web app. */
	public array $connected = array();
	/** @var array<string,string> Rolling reservations of Abuse_Control_Store. */
	public array $optionRows = array();
	/** Runs once when the access lock is taken: another request changing things meanwhile. */
	public ?Closure $onAccessLock = null;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var list<array<string,array<string,mixed>>> */
	private array $snapshots = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'leader_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/** @return array{query:string,args:list<mixed>} */
	private function statement( string $token ): array {
		$statement       = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$this->queries[] = $statement['query'];
		return $statement;
	}

	private function fails( string $query ): bool {
		$this->last_error = '';
		if ( null !== $this->failQuery && str_contains( $query, $this->failQuery ) ) {
			$this->last_error = 'forced failure';
			return true;
		}
		return false;
	}

	public function get_var( string $token ): mixed {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) ) {
			if ( str_contains( (string) ( $args[0] ?? '' ), 'clm_access_' ) ) {
				$this->queries[] = 'ACCESS LOCK';
				if ( null !== $this->onAccessLock ) {
					$hook               = $this->onAccessLock;
					$this->onAccessLock = null;
					$hook( $this );
				}
			}
			return '1';
		}
		if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SELECT option_value FROM' ) ) {
			return $this->optionRows[ (string) $args[1] ] ?? null;
		}
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			return str_ends_with( (string) $args[0], 'clm_notifications' ) ? (string) $args[0] : null;
		}
		if ( str_contains( $query, 'SELECT group_id FROM %i WHERE id = %s' ) ) {
			return isset( $this->participants[ (string) $args[1] ] ) ? (string) $this->participants[ (string) $args[1] ]['group_id'] : null;
		}
		if ( str_contains( $query, 'SELECT p.is_elder FROM' ) ) {
			$row = $this->participants[ (string) $args[2] ] ?? null;
			return null === $row ? null : (string) $row['is_elder'];
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( str_contains( $query, 'FROM %i og' ) ) {
			return $this->scopes;
		}
		if ( str_contains( $query, 'SELECT DISTINCT participant_id FROM %i WHERE revoked_at IS NULL' ) ) {
			return $this->fails( $query ) ? array() : array_values( array_intersect( $this->connected, $args ) );
		}
		if ( str_contains( $query, 'd.delegate_participant_id = %s' ) ) {
			return $this->fails( $query ) ? array() : ( $this->reportsFor[ (string) $args[2] ] ?? array() );
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND leave_date IS NOT NULL AND leave_date < %s' ) ) {
			return $this->fails( $query ) ? array() : array_keys( array_filter( $this->participants, static fn ( array $row ): bool => 1 === (int) $row['active'] && null !== $row['leave_date'] && $row['leave_date'] < (string) $args[1] ) );
		}
		if ( str_contains( $query, "SELECT participant_id FROM %i WHERE year = %d AND month = %d AND status = 'approved'" ) ) {
			return $this->fails( $query ) ? array() : ( $this->approvedAuxiliary[ sprintf( '%04d-%02d', (int) $args[1], (int) $args[2] ) ] ?? array() );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_contains( $query, 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array( 'revoked_at' => $this->deviceRevoked ? '2026-12-03 09:00:00' : null );
		}
		if ( str_contains( $query, 'SELECT id, first_name, last_name FROM %i WHERE id = %s' ) ) {
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array(
				'id'         => (string) $args[1],
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
			);
		}
		if ( str_contains( $query, 'SELECT group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id = %s FOR UPDATE' ) ) {
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array(
				'group_id'       => null === $row['group_id'] ? null : (string) $row['group_id'],
				'active'         => (string) $row['active'],
				'join_date'      => null,
				'leave_date'     => $row['leave_date'],
				'pioneer_status' => $row['pioneer_status'] ?? 'none',
			);
		}
		if ( str_contains( $query, 'SELECT * FROM %i WHERE participant_id = %s AND month = %d AND year = %d FOR UPDATE' ) ) {
			$report = $this->reports[ (string) $args[1] ] ?? null;
			return is_array( $report ) && (int) $report['month'] === (int) $args[2] && (int) $report['year'] === (int) $args[3] ? $report : null;
		}
		if ( str_contains( $query, 'SELECT primary_participant_id, assistant_participant_id FROM %i WHERE id = %d' ) ) {
			$group = $this->groups[ (int) $args[1] ] ?? null;
			return null === $group || 1 !== $group['active'] ? null : array(
				'primary_participant_id'   => $group['primary_participant_id'],
				'assistant_participant_id' => $group['assistant_participant_id'],
			);
		}
		if ( str_contains( $query, 'SELECT first_name, last_name, gender FROM %i WHERE id = %s' ) ) {
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array(
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
				'gender'     => 'M',
			);
		}
		return null;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_contains( $query, 'INNER JOIN %i p ON p.id = %s AND p.group_id = g.id' ) ) {
			return $this->led_group_rows( (string) $args[2], (string) $args[5] );
		}
		if ( str_contains( $query, 'SELECT id, label FROM %i WHERE id IN' ) ) {
			$ids  = array_map( 'intval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $this->groups as $id => $group ) {
				if ( in_array( $id, $ids, true ) && 1 === $group['active'] && null === $group['deleted_at'] ) {
					$rows[] = array(
						'id'    => (string) $id,
						'label' => $group['label'],
						'order' => $group['order'],
					);
				}
			}
			usort( $rows, static fn ( array $a, array $b ): int => array( $a['order'], $a['label'] ) <=> array( $b['order'], $b['label'] ) );
			return array_map(
				static fn ( array $row ): array => array(
					'id'    => $row['id'],
					'label' => $row['label'],
				),
				$rows
			);
		}
		if ( str_contains( $query, 'LEFT JOIN %i r ON r.participant_id = p.id' ) ) {
			return $this->month_rows( $query, $args );
		}
		if ( str_contains( $query, 'SELECT id, group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id IN' ) ) {
			$ids  = array_map( 'strval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $ids as $id ) {
				$row = $this->participants[ $id ] ?? null;
				if ( null !== $row ) {
					$rows[] = array(
						'id'             => $id,
						'group_id'       => null === $row['group_id'] ? null : (string) $row['group_id'],
						'active'         => (string) $row['active'],
						'join_date'      => null,
						'leave_date'     => $row['leave_date'],
						'pioneer_status' => $row['pioneer_status'] ?? 'none',
					);
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $a['id'], (string) $b['id'] ) );
			return $rows;
		}
		if ( str_contains( $query, 'SELECT * FROM %i WHERE participant_id IN' ) ) {
			$year  = (int) ( $args[ count( $args ) - 1 ] ?? 0 );
			$month = (int) ( $args[ count( $args ) - 2 ] ?? 0 );
			$ids   = array_map( 'strval', array_slice( $args, 1, -2 ) );
			$rows  = array();
			foreach ( $ids as $id ) {
				$report = $this->reports[ $id ] ?? null;
				if ( is_array( $report ) && (int) $report['month'] === $month && (int) $report['year'] === $year ) {
					$rows[] = $report;
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $a['participant_id'], (string) $b['participant_id'] ) );
			return $rows;
		}
		if ( str_contains( $query, 'SELECT option_name, option_value FROM %i WHERE option_name IN' ) ) {
			$out = array();
			foreach ( array_slice( $args, 1 ) as $name ) {
				$key = (string) $name;
				if ( array_key_exists( $key, $this->optionRows ) ) {
					$out[] = array(
						'option_name'  => $key,
						'option_value' => $this->optionRows[ $key ],
					);
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND id IN' ) ) {
			$out = array();
			foreach ( array_slice( $args, 1 ) as $id ) {
				if ( 1 === (int) ( $this->participants[ (string) $id ]['active'] ?? 0 ) ) {
					$out[] = array( 'id' => (string) $id );
				}
			}
			return $out;
		}
		return array();
	}

	/**
	 * The leadership query, read as SQL would: every condition of Groups::led_groups().
	 *
	 * @return list<array<string,mixed>>
	 */
	private function led_group_rows( string $participant_id, string $today ): array {
		$rows        = array();
		$participant = $this->participants[ $participant_id ] ?? null;
		foreach ( $this->groups as $id => $group ) {
			if (
				null === $participant
				|| 1 !== $group['active']
				|| null !== $group['deleted_at']
				|| null !== $group['merged_into_group_id']
				|| ( $participant_id !== $group['primary_participant_id'] && $participant_id !== $group['assistant_participant_id'] )
				|| (int) $participant['group_id'] !== $id
				|| 1 !== (int) $participant['active']
				|| ( null !== $participant['leave_date'] && $participant['leave_date'] < $today )
				|| ( 1 !== (int) $participant['is_elder'] && 1 !== (int) $participant['is_ministerial_servant'] )
			) {
				continue;
			}
			$rows[] = array(
				'id'                       => (string) $id,
				'label'                    => $group['label'],
				'primary_participant_id'   => $group['primary_participant_id'],
				'assistant_participant_id' => $group['assistant_participant_id'],
			);
		}
		return $rows;
	}

	/**
	 * The month's report rows, as Field_Service::list()'s query returns them.
	 *
	 * @param list<mixed> $args
	 * @return list<array<string,mixed>>
	 */
	private function month_rows( string $query, array $args ): array {
		$month         = (int) $args[2];
		$year          = (int) $args[3];
		$scope_args    = array_slice( $args, 4, -3 );
		$scope_count   = intdiv( count( $scope_args ), 2 );
		$report_scope  = array_map( 'intval', array_slice( $scope_args, 0, $scope_count ) );
		$current_scope = array_map( 'intval', array_slice( $scope_args, $scope_count ) );
		$month_start   = (string) $args[ count( $args ) - 2 ];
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
				$include_inactive = str_contains( $query, '(p.active = 1 OR p.leave_date IS NULL)' );
				$eligible         = 1 === (int) $participant['active'] || ( $include_inactive && null === $participant['leave_date'] );
				if ( ! $eligible || ! in_array( (int) $participant['group_id'], $current_scope, true ) || ( null !== $participant['leave_date'] && $participant['leave_date'] < $month_start ) ) {
					continue;
				}
				$row = array(
					'id'                          => null,
					'group_id'                    => (string) $participant['group_id'],
					'month'                       => null,
					'year'                        => null,
					'ministry'                    => null,
					'bible_studies'               => null,
					'hours'                       => null,
					'pioneer_aux'                 => null,
					'remarks'                     => null,
					'private_payload_encrypted'   => null,
					'submitted_by_participant_id' => null,
					'created_at'                  => null,
					'updated_at'                  => null,
				);
			}
			$rows[] = $row + array(
				'participant_id'         => $participant_id,
				'first_name'             => $participant['first_name'],
				'last_name'              => $participant['last_name'],
				'pioneer_status'         => 'none',
				'participant_active'     => (string) $participant['active'],
				'is_elder'               => (string) $participant['is_elder'],
				'is_ministerial_servant' => (string) $participant['is_ministerial_servant'],
			);
		}
		usort( $rows, static fn ( array $a, array $b ): int => array( $a['last_name'], $a['first_name'] ) <=> array( $b['last_name'], $b['first_name'] ) );
		return $rows;
	}

	public function query( string $token ): int|false {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		// Transactions and savepoints keep a snapshot, so a refused batch leaves nothing behind.
		if ( 'START TRANSACTION' === $query || str_starts_with( $query, 'SAVEPOINT' ) ) {
			$this->snapshots[] = $this->reports;
			return 1;
		}
		if ( 'COMMIT' === $query || str_starts_with( $query, 'RELEASE SAVEPOINT' ) ) {
			array_pop( $this->snapshots );
			return 1;
		}
		if ( 'ROLLBACK' === $query || str_starts_with( $query, 'ROLLBACK TO SAVEPOINT' ) ) {
			$this->reports = (array) end( $this->snapshots );
			if ( 'ROLLBACK' === $query ) {
				array_pop( $this->snapshots );
			}
			return 1;
		}
		if ( $this->fails( $query ) ) {
			return false;
		}
		if ( str_starts_with( $query, 'INSERT INTO %i (option_name, option_value, autoload)' ) ) {
			$this->optionRows[ (string) $args[1] ] = (string) $args[2];
			return 1;
		}
		if ( str_starts_with( $query, 'DELETE FROM %i WHERE option_name =' ) ) {
			unset( $this->optionRows[ (string) $args[1] ] );
			return 1;
		}
		if ( str_starts_with( $query, 'DELETE FROM %i WHERE id IN' ) ) {
			$table = (string) ( $args[0] ?? '' );
			if ( ! str_ends_with( $table, 'clm_field_service_reports' ) ) {
				return 0;
			}
			$ids     = array_map( 'strval', array_slice( $args, 1 ) );
			$deleted = 0;
			foreach ( $this->reports as $participant_id => $report ) {
				if ( in_array( (string) $report['id'], $ids, true ) ) {
					unset( $this->reports[ $participant_id ] );
					$this->queries[] = 'DELETE REPORT ' . $participant_id;
					++$deleted;
				}
			}
			return $deleted;
		}
		if ( str_starts_with( $query, 'INSERT INTO %i (' ) ) {
			$table = (string) ( $args[0] ?? '' );
			$rows  = $this->parse_multi_insert( $query, $args );
			if ( str_ends_with( $table, 'clm_field_service_reports' ) ) {
				$upsert = str_contains( $query, 'ON DUPLICATE KEY UPDATE' );
				foreach ( $rows as $row ) {
					$participant_id = (string) $row['participant_id'];
					$existing       = $this->reports[ $participant_id ] ?? null;
					$duplicate      = is_array( $existing ) && (int) $existing['month'] === (int) $row['month'] && (int) $existing['year'] === (int) $row['year'];
					if ( $duplicate && ! $upsert ) {
						// A plain insert never changes a stored report, as in the database.
						$this->last_error = "Duplicate entry '" . $participant_id . "' for key 'uniq_participant_period'";
						return false;
					}
					if ( $duplicate ) {
						$this->reports[ $participant_id ] = array_merge(
							$existing,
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
						$this->queries[] = 'UPDATE REPORT ' . $participant_id;
					} else {
						$this->reports[ $participant_id ] = $row;
						$this->queries[]                  = 'INSERT REPORT ' . $participant_id;
					}
				}
				return count( $rows );
			}
			if ( str_ends_with( $table, 'clm_audit_log' ) ) {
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

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		$this->last_error = '';
		++$this->insert_id;
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audits[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_field_service_reports' ) ) {
			$this->reports[ (string) $data['participant_id'] ] = $data;
			$this->queries[]                                  = 'INSERT REPORT ' . $data['participant_id'];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		$this->last_error = '';
		if ( ! str_ends_with( $table, 'clm_field_service_reports' ) ) {
			return 1;
		}
		foreach ( $this->reports as $participant_id => $report ) {
			if ( (string) $report['id'] === (string) $where['id'] ) {
				$this->reports[ $participant_id ] = array_merge( $report, $data );
				$this->queries[]                 = 'UPDATE REPORT ' . $participant_id;
				return 1;
			}
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $format
	 */
	public function delete( string $table, array $where, ?array $format = null ): int|false {
		unset( $format );
		$this->last_error = '';
		foreach ( $this->reports as $participant_id => $report ) {
			if ( str_ends_with( $table, 'clm_field_service_reports' ) && (string) $report['id'] === (string) $where['id'] ) {
				unset( $this->reports[ $participant_id ] );
				$this->queries[] = 'DELETE REPORT ' . $participant_id;
				return 1;
			}
		}
		return 0;
	}
}

/**
 * Group overseers' and assistant overseers' reports on their ordinary
 * publisher connection (plugin 0.1.226): live leadership, /me groupLeader,
 * the leader paths of GET/PUT /field-service and GET /field-service/report,
 * and contracts/fixtures/mobile-group-leader-v1.json.
 */
final class GroupLeaderReportsTest extends TestCase {
	private const ADMIN = 991201;

	private mixed $originalWpdb;
	/** @var array<int,mixed> */
	private array $originalUsers;
	private int $originalUserId;
	private string $originalSession;
	private string $originalTimezone;
	/** @var array<string,mixed> */
	private array $originalOptions;
	/** @var array<int,list<int>> */
	private array $originalAccessCache;
	private GroupLeaderWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb        = $GLOBALS['wpdb'];
		$this->originalUsers       = $GLOBALS['clm_test_users'];
		$this->originalUserId      = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSession     = (string) $GLOBALS['clm_test_session_token'];
		$this->originalTimezone    = (string) $GLOBALS['clm_test_timezone'];
		$this->originalOptions     = $GLOBALS['clm_test_options'];
		$cache                     = new ReflectionProperty( Access::class, 'group_cache' );
		$this->originalAccessCache = $cache->getValue();
		$cache->setValue( null, array() );
		$this->db                             = new GroupLeaderWpdb();
		$GLOBALS['wpdb']                      = $this->db;
		$GLOBALS['clm_test_now']              = '2026-12-03 10:00:00';
		$GLOBALS['clm_test_uuid_counter']     = 1;
		$GLOBALS['clm_test_session_token']    = '';
		$GLOBALS['clm_test_current_user_id']  = 0;
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-group-leader-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
		$this->seed();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_session_token']   = $this->originalSession;
		$GLOBALS['clm_test_options']         = $this->originalOptions;
		$GLOBALS['clm_test_now']             = '2030-01-01 12:00:00';
		$GLOBALS['clm_test_timezone']        = $this->originalTimezone;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->originalAccessCache );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response_owner' ) )->setValue( null, null );
		Special_Assignments::clear_cache();
	}

	// ---- who leads a group, read live ------------------------------------------------

	public function test_the_overseer_and_the_assistant_lead_their_group(): void {
		self::assertSame( array( array( 'id' => 3, 'label' => 'Group 2', 'role' => 'overseer' ) ), Groups::led_groups( 'p-philip' ) );
		self::assertSame( array( array( 'id' => 3, 'label' => 'Group 2', 'role' => 'assistant' ) ), Groups::led_groups( 'p-assist' ) );
		self::assertSame( array(), Groups::led_groups( 'p-ruth' ) );
		self::assertSame( array(), Groups::led_groups( 'p-thandi' ) );
		self::assertSame( array(), Groups::led_groups( '' ) );

		// The query names every condition of the contract's leaderRule.
		$sql = $this->lastQueryContaining( 'INNER JOIN %i p ON p.id = %s AND p.group_id = g.id' );
		foreach (
			array(
				'g.active = 1',
				'g.deleted_at IS NULL',
				'g.merged_into_group_id IS NULL',
				'(g.primary_participant_id = %s OR g.assistant_participant_id = %s)',
				'p.active = 1',
				'(p.leave_date IS NULL OR p.leave_date >= %s)',
				'(p.is_elder = 1 OR p.is_ministerial_servant = 1)',
			) as $condition
		) {
			self::assertStringContainsString( $condition, $sql );
		}
		self::assertSame( array( 'overseer', 'assistant' ), $this->fixture['leaderRule']['roles'] );
	}

	public function test_leadership_ends_the_moment_any_condition_fails(): void {
		$cases = array(
			'departed yesterday'                => static fn ( GroupLeaderWpdb $db ) => $db->participants['p-philip']['leave_date'] = '2026-12-02',
			'inactive'                          => static fn ( GroupLeaderWpdb $db ) => $db->participants['p-philip']['active'] = 0,
			'no longer an elder or MS'          => static fn ( GroupLeaderWpdb $db ) => $db->participants['p-philip']['is_elder'] = 0,
			'moved to another group'            => static fn ( GroupLeaderWpdb $db ) => $db->participants['p-philip']['group_id'] = 4,
			'group inactive'                    => static fn ( GroupLeaderWpdb $db ) => $db->groups[3]['active'] = 0,
			'group deleted'                     => static fn ( GroupLeaderWpdb $db ) => $db->groups[3]['deleted_at'] = '2026-12-01 00:00:00',
			'group merged'                      => static fn ( GroupLeaderWpdb $db ) => $db->groups[3]['merged_into_group_id'] = 4,
			'no longer named overseer'          => static fn ( GroupLeaderWpdb $db ) => $db->groups[3]['primary_participant_id'] = null,
		);
		foreach ( $cases as $case => $change ) {
			$this->seed();
			$this->db->failQuery = null;
			$change( $this->db );
			$this->usePublisherDevice( 'p-philip' );
			self::assertSame( array(), Groups::led_groups( 'p-philip' ), $case );
			self::assertArrayNotHasKey( 'groupLeader', Mobile::me(), $case );
			$this->assertNoLeaderAccess( $case );
		}

		// Leaving today still leads today (site time), as everywhere else.
		$this->seed();
		$this->db->failQuery                          = null;
		$this->db->participants['p-philip']['leave_date'] = '2026-12-03';
		self::assertCount( 1, Groups::led_groups( 'p-philip' ) );
		// A ministerial servant leads as an elder does.
		$this->db->participants['p-philip']['is_elder']               = 0;
		$this->db->participants['p-philip']['is_ministerial_servant'] = 1;
		self::assertCount( 1, Groups::led_groups( 'p-philip' ) );
	}

	public function test_leadership_that_cannot_be_read_is_an_error_never_a_refusal(): void {
		$this->usePublisherDevice( 'p-philip' );
		$this->db->failQuery = 'INNER JOIN %i p ON p.id = %s AND p.group_id = g.id';
		try {
			Groups::led_groups( 'p-philip' );
			self::fail( 'An unreadable leadership read must throw.' );
		} catch ( RuntimeException $error ) {
			self::assertNotInstanceOf( Domain_Error::class, $error );
		}

		// GET /me and the field-service routes answer 500 clm_internal_error: never
		// a /me without groupLeader or a 403 group_leader_required, which both tell
		// the apps he no longer leads. Nothing is written.
		$reports = $this->db->reports;
		foreach (
			array(
				'me'     => static fn () => Mobile::me(),
				'list'   => static fn () => Mobile::field_service( '11', '2026' ),
				'report' => static fn () => Mobile::field_service_report_pdf( '11', '2026', null ),
				'save'   => fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ),
			) as $route => $call
		) {
			$answer = \CLM\OverseerSuite\Rest\Controller::run( $call );
			self::assertInstanceOf( WP_Error::class, $answer, $route );
			self::assertSame( 'clm_internal_error', $answer->get_error_code(), $route );
			self::assertSame( array( 'status' => 500 ), $answer->get_error_data(), $route );
			self::assertNotSame( $this->fixture['errors']['notLeader']['code'], $answer->get_error_code(), $route );
		}
		self::assertSame( $reports, $this->db->reports );
		self::assertSame( array(), $this->db->notifications );
		self::assertStringContainsString( 'the field-service routes and GET /me answer 500 clm_internal_error, never 403 group_leader_required and never a /me without groupLeader', $this->fixture['errorNotes'][0] );

		// Once the read works again, /me carries groupLeader.
		$this->db->failQuery = null;
		self::assertArrayHasKey( 'groupLeader', Mobile::me() );

		// The save reads leadership again under the access lock: a failure there is a 500 too.
		$this->db->failQuery    = null;
		$this->db->onAccessLock = static function ( GroupLeaderWpdb $db ): void {
			$db->failQuery = 'INNER JOIN %i p ON p.id = %s AND p.group_id = g.id';
		};
		$answer = \CLM\OverseerSuite\Rest\Controller::run( fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ) );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 'clm_internal_error', $answer->get_error_code() );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
	}

	// ---- GET /me ---------------------------------------------------------------------

	public function test_me_says_what_a_leader_may_do_exactly_as_the_fixture(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$me = Mobile::me();
		foreach ( $this->fixture['meLeader'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}

		$this->usePublisherDevice( 'p-assist' );
		self::assertSame(
			array(
				'groups'                 => array( array( 'id' => 3, 'label' => 'Group 2', 'role' => 'assistant' ) ),
				'canReadReports'         => true,
				'canEnterMissingReports' => true,
			),
			Mobile::me()['groupLeader']
		);
	}

	public function test_me_leaves_group_leader_out_for_everyone_else(): void {
		$this->usePublisherDevice( 'p-ruth', 'dev-ruth' );
		$me = Mobile::me();
		self::assertArrayNotHasKey( 'groupLeader', $me, 'Absent, never null or empty.' );
		foreach ( $this->fixture['meNotLeader'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertArrayNotHasKey( 'groupLeader', $this->fixture['meNotLeader'] );

		// Always absent on administrator devices, even one linked to a leader.
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		self::assertArrayNotHasKey( 'groupLeader', Mobile::me() );
	}

	// ---- GET /field-service ----------------------------------------------------------

	public function test_the_list_marks_a_month_an_approved_auxiliary_pioneer_application_covers(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$plain = Mobile::field_service( '11', '2026', null, '1' );
		foreach ( $plain['reports'] as $row ) {
			self::assertArrayNotHasKey( 'auxiliaryApproved', $row, 'Left out, never false.' );
		}

		// Sipho's application for November was approved; December's is for another month, and
		// someone outside the leader's group is not in his list at all.
		$this->db->approvedAuxiliary = array(
			'2026-11' => array( 'p-sipho', 'p-someone-else' ),
			'2026-12' => array( 'p-thandi' ),
		);
		$marked = Mobile::field_service( '11', '2026', null, '1' );
		$rows   = array_column( $marked['reports'], null, 'participantId' );
		self::assertTrue( $rows['p-sipho']['auxiliaryApproved'] );
		self::assertFalse( $rows['p-sipho']['pioneerAux'], 'The tick itself is only set when the report is saved.' );
		self::assertNull( $rows['p-sipho']['id'], 'Approval writes no report.' );
		foreach ( array( 'p-thandi', 'p-philip', 'p-assist' ) as $other ) {
			self::assertArrayNotHasKey( 'auxiliaryApproved', $rows[ $other ], $other );
		}
		// Nothing else in the list changed.
		unset( $rows['p-sipho']['auxiliaryApproved'] );
		self::assertSame( array_column( $plain['reports'], null, 'participantId' ), $rows );

		// The list still loads when the applications cannot be read.
		$this->db->failQuery = "AND status = 'approved'";
		self::assertSame( $plain['reports'], Mobile::field_service( '11', '2026', null, '1' )['reports'] );
	}

	public function test_a_leader_reads_only_his_group_s_month_in_the_fixture_s_shape(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$this->db->connected = array( 'p-sipho' );
		$answer              = Mobile::field_service( '11', '2026', null, '1' );

		$expected = $this->fixture['leaderList'];
		$keys = static function ( array $value ): array {
			$names = array_keys( $value );
			sort( $names );
			return $names;
		};
		self::assertSame( $keys( $expected ), $keys( $answer ) );
		foreach ( array( 'month', 'year', 'groups', 'ownParticipantId', 'ownGroupId', 'canManageFieldServiceMeetings', 'groupLeaderAccess' ) as $key ) {
			self::assertSame( $expected[ $key ], $answer[ $key ], $key );
		}
		self::assertSame( array( 'p-thandi', 'p-philip', 'p-assist', 'p-sipho' ), array_column( $answer['reports'], 'participantId' ) );
		$rows = array_column( $answer['reports'], null, 'participantId' );
		self::assertSame( $expected['reports'][1], $rows['p-sipho'], 'A row with no saved report, exactly as the fixture.' );
		$saved = $expected['reports'][0];
		foreach ( $saved as $key => $value ) {
			if ( 'submittedBy' === $key ) {
				// The plugin's existing label: who sent it, never a name.
				self::assertSame( 'self', $rows['p-thandi'][ $key ] );
				continue;
			}
			self::assertSame( $value, $rows['p-thandi'][ $key ], $key );
		}
		self::assertSame( array_keys( $saved ), array_keys( $rows['p-thandi'] ) );
		self::assertFalse( $rows['p-thandi']['canEdit'], 'A saved report is read-only for him.' );
		self::assertTrue( $rows['p-sipho']['canEdit'] );

		// The disclosure is audited with the device and his role, and no account.
		$audit = $this->lastAudit( 'field_service.list_sensitive' );
		self::assertNull( $audit['actor_user_id'] );
		self::assertSame( array( 'groups' => array( 3 ), 'count' => 4, 'deviceId' => 'dev-philip', 'leaderRole' => 'overseer' ), json_decode( (string) $audit['metadata'], true ) );

		// His own group by ID, but never another.
		self::assertSame( array( 3 ), array_values( array_unique( array_column( Mobile::field_service( '11', '2026', '3' )['reports'], 'groupId' ) ) ) );
		$audits = count( $this->db->audits );
		$this->assertRefused( 403, 'group_leader_outside_group', static fn () => Mobile::field_service( '11', '2026', '4' ) );
		self::assertCount( $audits, $this->db->audits, 'Nothing was read for another group.' );

		// The assistant overseer sees the same month.
		$this->usePublisherDevice( 'p-assist' );
		self::assertSame( array( 'p-thandi', 'p-philip', 'p-assist', 'p-sipho' ), array_column( Mobile::field_service( '11', '2026' )['reports'], 'participantId' ) );
		self::assertSame( 'assistant', json_decode( (string) $this->lastAudit( 'field_service.list_sensitive' )['metadata'], true )['leaderRole'] );
	}

	public function test_the_administrator_path_is_unchanged_apart_from_can_edit_on_every_row(): void {
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		$answer = Mobile::field_service( '11', '2026' );
		self::assertArrayNotHasKey( 'groupLeaderAccess', $answer );
		self::assertSame( array( array( 'id' => 3, 'label' => 'Group 2' ) ), $answer['groups'] );
		self::assertSame( array( true ), array_values( array_unique( array_column( $answer['reports'], 'canEdit' ) ) ) );
		$metadata = json_decode( (string) $this->lastAudit( 'field_service.list_sensitive' )['metadata'], true );
		self::assertArrayNotHasKey( 'deviceId', $metadata );
		self::assertArrayNotHasKey( 'leaderRole', $metadata );
		self::assertSame( self::ADMIN, $this->lastAudit( 'field_service.list_sensitive' )['actor_user_id'] );

		// A congregation save still takes a report over, with no sender.
		$result = Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-thandi', array( 'bibleStudies' => 3 ) ) ) ) );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), $result );
		self::assertNull( $this->db->reports['p-thandi']['submitted_by_participant_id'] );
		self::assertSame( array(), $this->db->notifications );
	}

	public function test_the_route_table_describes_can_edit_on_both_paths(): void {
		$docs = (string) file_get_contents( dirname( __DIR__ ) . '/docs/MOBILE-API.md' );
		$row  = '';
		foreach ( explode( "\n", $docs ) as $line ) {
			if ( str_starts_with( $line, '| `GET /field-service[' ) ) {
				$row = $line;
			}
		}
		self::assertNotSame( '', $row, 'The GET /field-service route row.' );
		self::assertStringNotContainsString( 'always `true` here', $row );
		self::assertStringContainsString( 'always `true` on the administrator path; on a group leader\'s path `true` only for a row with no saved report, `id` null', $row );
	}

	public function test_publishers_who_lead_no_group_are_refused_everywhere(): void {
		$this->usePublisherDevice( 'p-ruth' );
		$this->assertNoLeaderAccess( 'not a leader' );
		self::assertSame( array(), $this->auditsNamed( 'field_service.list_sensitive' ) );
	}

	public function test_an_administrator_device_that_matched_only_assignments_self_is_refused(): void {
		// Linked to Philip, but the account's phone has no field-service scope.
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self' ), 'p-philip' );
		$this->assertNoLeaderAccess( 'administrator without field-service scopes' );

		// Reading but not writing: the save matched only assignments:self.
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read' ), 'p-philip' );
		$this->assertRefused( 403, 'group_leader_required', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
	}

	// ---- PUT /field-service ----------------------------------------------------------

	public function test_a_leader_fills_in_a_missing_report_as_its_sender_under_the_access_lock(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$body   = $this->fixture['leaderSave']['body'];
		$result = Mobile::save_field_service( $body );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), $result );

		$stored = $this->db->reports['p-sipho'];
		self::assertSame( 'p-philip', $stored['submitted_by_participant_id'], 'Recorded as sent by him.' );
		self::assertSame( 3, $stored['group_id'] );
		self::assertSame( 1, $stored['ministry'] );
		self::assertSame( array( 'remarks' => '' ), Security::decrypt_json( (string) $stored['private_payload_encrypted'], 'field_service.private', (string) $stored['id'], 3 ) );

		// The leadership read again under the access lock, before the report was written.
		$lock      = array_search( 'ACCESS LOCK', $this->db->queries, true );
		$recheck   = $this->lastIndexContaining( 'INNER JOIN %i p ON p.id = %s AND p.group_id = g.id' );
		$connected = $this->lastIndexContaining( 'SELECT revoked_at FROM %i WHERE id = %s' );
		$write     = array_search( 'INSERT REPORT p-sipho', $this->db->queries, true );
		self::assertIsInt( $lock );
		self::assertIsInt( $write );
		self::assertTrue( $lock < $connected && $connected < $recheck && $recheck < $write, 'Lock, phone, leadership, then the write.' );

		foreach ( array( 'field_service.write', 'field_service.batch_write' ) as $action ) {
			$audit    = $this->lastAudit( $action );
			$metadata = json_decode( (string) $audit['metadata'], true );
			self::assertNull( $audit['actor_user_id'], $action );
			self::assertSame( 'dev-philip', $metadata['deviceId'], $action );
			self::assertSame( 'overseer', $metadata['leaderRole'], $action );
		}

		// The report alert goes to the other leader only: never to him or the publisher.
		self::assertSame( array( 'p-assist' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		self::assertSame( 'p-sipho', $this->db->notifications[0]['subject_participant_id'] );
		// It names him, as the fixture says, rather than saying the publisher sent it.
		self::assertSame( 'Philip Palmer filled in Sipho Zulu\'s report for November 2026.', $this->alertBody( 0 ) );
		self::assertStringContainsString( "('" . $this->alertBody( 0 ) . "')", implode( ' ', $this->fixture['leaderSave']['notes'] ) );

		// The publisher's own app and WordPress then show it as sent for him.
		$row = array_column( Mobile::field_service( '11', '2026' )['reports'], null, 'participantId' )['p-sipho'];
		self::assertSame( 'someone-else', $row['submittedBy'] );
		self::assertFalse( $row['canEdit'], 'Once saved, it is read-only for him too.' );
	}

	public function test_the_assistant_fills_in_too_and_the_overseer_is_told(): void {
		$this->usePublisherDevice( 'p-assist' );
		Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) );
		self::assertSame( 'p-assist', $this->db->reports['p-sipho']['submitted_by_participant_id'] );
		self::assertSame( 'assistant', json_decode( (string) $this->lastAudit( 'field_service.write' )['metadata'], true )['leaderRole'] );
		self::assertSame( array( 'p-philip' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		self::assertSame( 'Assist Reddy filled in Sipho Zulu\'s report for November 2026.', $this->alertBody( 0 ) );
	}

	public function test_his_fill_in_carries_no_remarks(): void {
		$this->usePublisherDevice( 'p-philip' );
		self::assertContains( 'remarks_not_allowed', $this->fixture['errors']['fillInRules']['codes'] );
		foreach ( array( 'a comment' => 'Needs a shepherding call', 'a line break' => "\nAsked twice" ) as $case => $remarks ) {
			$this->assertRefused( 400, 'remarks_not_allowed', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', array( 'remarks' => $remarks ) ) ) ) ), $case );
			// Even for his own report; the batch is refused whole.
			$this->assertRefused( 400, 'remarks_not_allowed', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ), $this->item( 'p-philip', array( 'remarks' => $remarks ) ) ) ) ), "$case, own report" );
		}
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
		self::assertArrayNotHasKey( 'p-philip', $this->db->reports );
		self::assertSame( array(), $this->db->notifications );
		try {
			Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', array( 'remarks' => 'x' ) ) ) ) );
			self::fail( 'remarks_not_allowed expected' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'Comments can\'t be added to a report you fill in. Tell the secretary directly.', $error->getMessage() );
		}

		// Blank remarks (empty, or only spaces) are a fill-in with none, stored as from an app.
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', array( 'remarks' => '   ' ) ) ) ) ) );
		$stored = $this->db->reports['p-sipho'];
		self::assertSame( array( 'remarks' => '' ), Security::decrypt_json( (string) $stored['private_payload_encrypted'], 'field_service.private', (string) $stored['id'], 3 ) );

		// A saved report whose values (remarks included) already match is still skipped without an error.
		$this->db->reports['p-thandi']['private_payload_encrypted'] = Security::encrypt_json( array( 'remarks' => 'Sent from her app' ), 'field_service.private', 'r-thandi', 3 );
		$before = $this->db->reports['p-thandi'];
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-thandi', array( 'bibleStudies' => 1, 'remarks' => 'Sent from her app' ) ) ) ) ) );
		self::assertSame( $before, $this->db->reports['p-thandi'] );

		// The administrator path still saves remarks, as before.
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-assist', array( 'remarks' => 'Recorded by the secretary' ) ) ) ) );
		$stored = $this->db->reports['p-assist'];
		self::assertSame( array( 'remarks' => 'Recorded by the secretary' ), Security::decrypt_json( (string) $stored['private_payload_encrypted'], 'field_service.private', (string) $stored['id'], 3 ) );
	}

	public function test_his_own_and_his_family_s_rows_follow_get_reports_remarks_rule(): void {
		self::assertStringContainsString( "his own row and on the rows of people he may report for from his own app follow GET /reports' rule", implode( ' ', $this->fixture['listNotes'] ) );
		// Philip reports for his wife from his own app (family, or Report for someone else).
		$this->db->participants['p-wife'] = $this->participant( 3, 'Wife', 'Palmer', 0, 0 );
		$this->db->reportsFor             = array( 'p-philip' => array( 'p-wife' ) );
		$this->db->reports               += array(
			// Recorded by the secretary in WordPress, with her notes.
			'p-philip' => $this->reportWithRemarks( 'r-philip', 'p-philip', null, 'Note PP' ),
			'p-wife'   => $this->reportWithRemarks( 'r-wife', 'p-wife', null, 'Note WP' ),
			// Sent from an app, with remarks.
			'p-assist' => $this->reportWithRemarks( 'r-assist', 'p-assist', 'p-assist', 'Sent by Assist' ),
			'p-sipho'  => $this->reportWithRemarks( 'r-sipho', 'p-sipho', null, 'Note SZ' ),
		);
		$remarks = static fn ( array $answer ): array => array_column( $answer['reports'], 'remarks', 'participantId' );

		// On his device: no secretary notes on his own row or his wife's; other rows unchanged.
		$this->usePublisherDevice( 'p-philip' );
		$mine = $remarks( Mobile::field_service( '11', '2026' ) );
		self::assertNull( $mine['p-philip'] );
		self::assertNull( $mine['p-wife'] );
		self::assertSame( 'Sent by Assist', $mine['p-assist'] );
		self::assertSame( 'Note SZ', $mine['p-sipho'] );

		// Remarks he or his wife sent from an app still come back to him.
		$this->db->reports['p-wife'] = $this->reportWithRemarks( 'r-wife', 'p-wife', 'p-wife', 'Sent by his wife' );
		self::assertSame( 'Sent by his wife', $remarks( Mobile::field_service( '11', '2026' ) )['p-wife'] );
		$this->db->reports['p-wife'] = $this->reportWithRemarks( 'r-wife', 'p-wife', null, 'Note WP' );

		// His PDF leaves them out too, and prints the others.
		Mobile::field_service_report_pdf( '11', '2026', null );
		$pdf = $this->pdfText();
		self::assertStringNotContainsString( 'NOTE PP', $pdf );
		self::assertStringNotContainsString( 'NOTE WP', $pdf );
		self::assertStringContainsString( 'NOTE SZ', $pdf );
		self::assertStringContainsString( 'SENT BY ASSIST', $pdf );

		// The assistant overseer, who reports for neither, sees every remark, as WordPress does.
		$this->usePublisherDevice( 'p-assist' );
		$theirs = $remarks( Mobile::field_service( '11', '2026' ) );
		self::assertSame( 'Note PP', $theirs['p-philip'] );
		self::assertSame( 'Note WP', $theirs['p-wife'] );
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		$admin = $remarks( Mobile::field_service( '11', '2026' ) );
		self::assertSame( 'Note PP', $admin['p-philip'] );
		self::assertSame( 'Note WP', $admin['p-wife'] );

		// When his report permissions cannot be read, the list is a 500, never his secretary notes.
		$this->usePublisherDevice( 'p-philip' );
		$this->db->failQuery = 'd.delegate_participant_id = %s';
		$answer              = \CLM\OverseerSuite\Rest\Controller::run( static fn () => Mobile::field_service( '11', '2026' ) );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 'clm_internal_error', $answer->get_error_code() );
	}

	public function test_his_own_or_his_family_s_report_reads_as_an_ordinary_report_sent(): void {
		$this->db->participants['p-wife'] = $this->participant( 3, 'Wife', 'Palmer', 0, 0 );
		$this->db->reportsFor             = array( 'p-philip' => array( 'p-wife' ) );
		$this->usePublisherDevice( 'p-philip' );
		self::assertSame( array( 'saved' => 3, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-philip' ), $this->item( 'p-wife' ), $this->item( 'p-sipho' ) ) ) ) );
		self::assertSame( 'p-philip', $this->db->reports['p-philip']['submitted_by_participant_id'] );
		self::assertSame( 'p-philip', $this->db->reports['p-wife']['submitted_by_participant_id'] );
		self::assertSame( array( 'p-assist', 'p-assist', 'p-assist' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		self::assertSame( 'Philip Palmer sent his report for November 2026.', $this->alertBody( 0 ) );
		self::assertSame( 'Wife Palmer sent his report for November 2026.', $this->alertBody( 1 ), 'The test double reads every publisher as a brother.' );
		self::assertSame( 'Philip Palmer filled in Sipho Zulu\'s report for November 2026.', $this->alertBody( 2 ) );
	}

	public function test_a_saved_report_is_read_only_for_him(): void {
		$this->usePublisherDevice( 'p-philip' );
		$before = $this->db->reports['p-thandi'];
		$this->assertRefused( 409, 'report_already_sent', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-thandi', array( 'bibleStudies' => 2 ) ) ) ) ) );
		self::assertSame( $before, $this->db->reports['p-thandi'] );

		// The same values again are skipped without an error, as before.
		$same = $this->item(
			'p-thandi',
			array(
				'ministry'     => true,
				'bibleStudies' => 1,
			)
		);
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $same ) ) ) );
		self::assertSame( $before, $this->db->reports['p-thandi'] );

		// A batch with one saved report changes nothing at all.
		$this->assertRefused( 409, 'report_already_sent', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ), $this->item( 'p-thandi', array( 'remarks' => 'Changed' ) ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
		self::assertSame( array(), $this->db->notifications );
	}

	public function test_a_leader_never_clears_a_report(): void {
		$this->usePublisherDevice( 'p-philip' );
		$this->assertRefused( 409, 'report_already_sent', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-thandi', array( 'clear' => true ) ) ) ) ) );
		self::assertArrayHasKey( 'p-thandi', $this->db->reports );
		self::assertSame( array(), $this->queriesStartingWith( 'DELETE REPORT' ) );
		// With nothing saved there is nothing to do.
		self::assertSame( array( 'saved' => 0, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', array( 'clear' => true ) ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
	}

	public function test_a_publisher_outside_his_group_is_refused(): void {
		$this->usePublisherDevice( 'p-philip' );
		foreach ( array( 'p-zanele' => 'no report', 'p-ruth' => 'saved report' ) as $participant => $case ) {
			$this->assertRefused( 403, 'group_leader_outside_group', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( $participant ) ) ) ), $case );
		}
		// Even a clear, and even mixed with a publisher of his own group.
		$this->assertRefused( 403, 'group_leader_outside_group', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-ruth', array( 'clear' => true ) ) ) ) ) );
		$this->assertRefused( 403, 'group_leader_outside_group', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ), $this->item( 'p-zanele' ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
		self::assertArrayNotHasKey( 'p-zanele', $this->db->reports );
		self::assertArrayHasKey( 'p-ruth', $this->db->reports );
		self::assertSame( array(), $this->db->notifications );
	}

	public function test_an_unknown_or_groupless_publisher_looks_the_same_as_another_group_s(): void {
		$this->usePublisherDevice( 'p-philip' );
		$this->db->participants['p-nogroup'] = array( 'group_id' => null ) + $this->participant( 3, 'No', 'Group', 0, 0 );
		foreach ( array( 'p-unknown' => 'unknown publisher', 'p-nogroup' => 'publisher with no group', 'p-zanele' => 'another group' ) as $participant => $case ) {
			$this->assertRefused( 403, 'group_leader_outside_group', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( $participant ) ) ) ), $case );
			$this->assertRefused( 403, 'group_leader_outside_group', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( $participant, array( 'clear' => true ) ) ) ) ), "$case, clear" );
		}
		self::assertArrayNotHasKey( 'p-unknown', $this->db->reports );
		self::assertArrayNotHasKey( 'p-nogroup', $this->db->reports );
		self::assertSame( array(), $this->db->notifications );
	}

	public function test_his_fill_in_meets_the_rules_of_a_report_sent_from_an_app(): void {
		$this->usePublisherDevice( 'p-philip' );
		$cases = array(
			'studies without ministry'     => array( array( 'ministry' => false, 'bibleStudies' => 3 ), 400, 'report_needs_ministry' ),
			'auxiliary without ministry'   => array( array( 'ministry' => false, 'pioneerAux' => true ), 400, 'report_needs_ministry' ),
			'hours from a non-pioneer'     => array( array( 'hours' => 5 ), 400, 'hours_not_reported' ),
			'credit from a non-pioneer'    => array( array( 'creditHours' => 5 ), 400, 'credit_not_reported' ),
			'credit from an auxiliary'     => array( array( 'hours' => 30, 'pioneerAux' => true, 'creditHours' => 5 ), 400, 'credit_not_reported' ),
			'more hours than in a month'   => array( array( 'hours' => 5000, 'pioneerAux' => true ), 400, 'invalid_request' ),
		);
		foreach ( $cases as $case => [ $values, $status, $code ] ) {
			$this->assertRefused( $status, $code, fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', $values ) ) ) ), $case );
			self::assertArrayNotHasKey( 'p-sipho', $this->db->reports, $case );
		}
		self::assertSame( array(), $this->db->notifications );

		// An auxiliary pioneer month and a regular pioneer report hours, as from their own app.
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho', array( 'hours' => 30, 'pioneerAux' => true ) ) ) ) ) );
		self::assertSame( 30.0, (float) $this->db->reports['p-sipho']['hours'] );
		$this->db->participants['p-assist']['pioneer_status'] = 'regular';
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-assist', array( 'hours' => 744, 'creditHours' => 12 ) ) ) ) ) );
		self::assertSame( 12.0, (float) $this->db->reports['p-assist']['credit_hours'] );
	}

	public function test_a_leader_fills_in_only_last_month_or_this_month_in_the_site_s_time_zone(): void {
		self::assertSame( 409, $this->fixture['errors']['monthClosed']['status'] );
		self::assertSame( 'report_month_closed', $this->fixture['errors']['monthClosed']['code'] );
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$this->usePublisherDevice( 'p-philip' );

		// 3 December 2026: November and December are open.
		$closed = array(
			'next month'         => array( 1, 2027 ),
			'two months ago'     => array( 10, 2026 ),
			'a long-closed year' => array( 3, 2024 ),
		);
		foreach ( $closed as $case => [ $month, $year ] ) {
			$queries = count( $this->db->queries );
			$this->assertRefused( 409, 'report_month_closed', fn () => Mobile::save_field_service( $this->monthBody( $month, $year, array( $this->item( 'p-sipho' ) ) ) ), $case );
			// Refused before any publisher or report was read, let alone written.
			foreach ( array_slice( $this->db->queries, $queries ) as $query ) {
				self::assertStringNotContainsString( 'FOR UPDATE', $query, $case );
			}
			// Even a clear, and even for a publisher outside his groups: the month is refused first.
			$this->assertRefused( 409, 'report_month_closed', fn () => Mobile::save_field_service( $this->monthBody( $month, $year, array( $this->item( 'p-sipho', array( 'clear' => true ) ), $this->item( 'p-zanele' ) ) ) ), "$case, clear" );
			// Every row of that month is read-only for him.
			$rows = Mobile::field_service( (string) $month, (string) $year )['reports'];
			self::assertNotSame( array(), $rows, $case );
			self::assertSame( array( false ), array_values( array_unique( array_column( $rows, 'canEdit' ) ) ), $case );
		}
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
		self::assertSame( array(), $this->db->notifications );

		// This month and last month are open; only rows with no saved report are his to fill in.
		foreach ( array( array( 12, 2026 ), array( 11, 2026 ) ) as [ $month, $year ] ) {
			$rows = array_column( Mobile::field_service( (string) $month, (string) $year )['reports'], 'canEdit', 'participantId' );
			self::assertTrue( $rows['p-sipho'], "$month/$year" );
		}
		self::assertFalse( array_column( Mobile::field_service( '11', '2026' )['reports'], 'canEdit', 'participantId' )['p-thandi'] );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->monthBody( 12, 2026, array( $this->item( 'p-sipho' ) ) ) ) );
		self::assertSame( 12, $this->db->reports['p-sipho']['month'] );

		// Around the turn of the year, in the site's time zone.
		$this->seed();
		$GLOBALS['clm_test_now'] = '2026-12-31 23:59:00';
		$this->assertRefused( 409, 'report_month_closed', fn () => Mobile::save_field_service( $this->monthBody( 1, 2027, array( $this->item( 'p-sipho' ) ) ) ), 'January before it starts' );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->monthBody( 11, 2026, array( $this->item( 'p-sipho' ) ) ) ), 'November on its last open day' );
		$this->seed();
		$GLOBALS['clm_test_now'] = '2027-01-01 00:01:00';
		$this->assertRefused( 409, 'report_month_closed', fn () => Mobile::save_field_service( $this->monthBody( 11, 2026, array( $this->item( 'p-sipho' ) ) ) ), 'November once January starts' );
		self::assertFalse( array_column( Mobile::field_service( '11', '2026' )['reports'], 'canEdit', 'participantId' )['p-sipho'] );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->monthBody( 1, 2027, array( $this->item( 'p-sipho' ) ) ) ), 'January from its first minute' );

		// The administrator path is unchanged: any month, every row editable.
		$this->seed();
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		self::assertSame( array( true ), array_values( array_unique( array_column( Mobile::field_service( '3', '2026' )['reports'], 'canEdit' ) ) ) );
		self::assertSame( array( 'saved' => 1, 'cleared' => 0 ), Mobile::save_field_service( $this->monthBody( 10, 2026, array( $this->item( 'p-sipho' ) ) ) ) );
	}

	public function test_a_write_checks_leadership_and_the_phone_again_under_the_lock(): void {
		$this->usePublisherDevice( 'p-philip' );
		// Removed as overseer while the request waited for the lock.
		$this->db->onAccessLock = static function ( GroupLeaderWpdb $db ): void {
			$db->groups[3]['primary_participant_id'] = null;
		};
		$this->assertRefused( 403, 'group_leader_required', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );

		// Disconnected meanwhile.
		$this->seed();
		$this->db->onAccessLock = static function ( GroupLeaderWpdb $db ): void {
			$db->deviceRevoked = true;
		};
		$this->assertRefused( 401, 'mobile_auth_failed', fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ) );
		self::assertArrayNotHasKey( 'p-sipho', $this->db->reports );
	}

	public function test_the_leader_mode_never_outlives_its_callback(): void {
		$scope = static fn (): array => Field_Service::scope_groups();
		try {
			Field_Service::as_device_leader(
				'dev-philip',
				'p-philip',
				array( 3 => 'overseer' ),
				static function () use ( $scope ): void {
					self::assertSame( array( 3 ), $scope() );
					throw new RuntimeException( 'stop' );
				}
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'stop', $error->getMessage() );
		}
		self::assertSame( array(), $scope(), 'Back to the (absent) WordPress account.' );
		foreach ( array( array( '', 'p', array( 3 => 'overseer' ) ), array( 'd', '', array( 3 => 'overseer' ) ), array( 'd', 'p', array() ), array( 'd', 'p', array( 3 => 'elder' ) ) ) as [ $device, $participant, $roles ] ) {
			try {
				Field_Service::as_device_leader( $device, $participant, $roles, static fn () => null );
				self::fail( 'An incomplete leader context was accepted.' );
			} catch ( InvalidArgumentException ) {
				self::assertSame( array(), $scope() );
			}
		}
	}

	// ---- GET /field-service/report ---------------------------------------------------

	public function test_the_pdf_holds_only_the_groups_he_leads(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$response = Mobile::field_service_report_pdf( '11', '2026', null );
		self::assertSame( 200, $response->get_status() );
		$bytes = ( new ReflectionProperty( Mobile::class, 'binary_response' ) )->getValue();
		self::assertIsString( $bytes );
		$text = '';
		foreach ( ( new Parser() )->parseContent( $bytes )->getPages() as $page ) {
			$text .= $page->getText();
		}
		$text = strtoupper( $text );
		self::assertStringContainsString( 'GROUP 2', $text );
		self::assertStringContainsString( 'DLAMINI THANDI', $text );
		self::assertStringContainsString( 'ZULU SIPHO', $text );
		self::assertStringNotContainsString( 'GROUP 3', $text );
		self::assertStringNotContainsString( 'MKHIZE ZANELE', $text );
		self::assertStringNotContainsString( 'MOYO RUTH', $text );

		self::assertSame( array( 3 ), json_decode( (string) $this->lastAudit( 'field_service.list_sensitive' )['metadata'], true )['groups'] );
		$audit    = $this->lastAudit( 'mobile.field_service.report_pdf' );
		$metadata = json_decode( (string) $audit['metadata'], true );
		self::assertNull( $audit['actor_user_id'] );
		self::assertSame( 'dev-philip', $metadata['deviceId'] );
		self::assertSame( 'overseer', $metadata['leaderRole'] );
		self::assertSame( '2026-11', $metadata['period'] );

		// His group by ID, never another (refused before anything is read).
		Mobile::field_service_report_pdf( '11', '2026', '3' );
		$audits = count( $this->db->audits );
		$this->assertRefused( 403, 'group_leader_outside_group', static fn () => Mobile::field_service_report_pdf( '11', '2026', '4' ) );
		self::assertCount( $audits, $this->db->audits );
	}

	// ---- POST /field-service/remind --------------------------------------------------

	/** @return list<string> The publishers whose rows offer Remind. */
	private function remindable( string $month, string $year = '2026' ): array {
		$rows = Mobile::field_service( $month, $year, null, '1' )['reports'];
		foreach ( $rows as $row ) {
			self::assertTrue( ! array_key_exists( 'canRemind', $row ) || true === $row['canRemind'], 'True or absent, never false.' );
		}
		return array_values( array_column( array_filter( $rows, static fn ( array $row ): bool => isset( $row['canRemind'] ) ), 'participantId' ) );
	}

	public function test_remind_is_offered_only_for_missing_reports_of_the_month_that_is_due(): void {
		$this->usePublisherDevice( 'p-philip' );
		$this->db->participants['p-sipho']['active'] = 1;
		$this->db->connected                         = array( 'p-assist', 'p-sipho' );
		self::assertSame( array( 'p-assist', 'p-sipho' ), $this->remindable( '11' ), 'Not who has reported, and not himself.' );
		self::assertSame( array(), $this->remindable( '12' ), 'The month is not over yet.' );
		self::assertSame( array(), $this->remindable( '10' ), 'The secretary\'s.' );

		// Offline publisher gets remindStatus: no_app and no canRemind.
		$this->db->connected = array( 'p-assist' );
		self::assertSame( array( 'p-assist' ), $this->remindable( '11' ), 'Offline publisher never gets canRemind.' );
		$rows_by_id = array_column( Mobile::field_service( '11', '2026', null, '1' )['reports'], null, 'participantId' );
		self::assertSame( 'no_app', $rows_by_id['p-sipho']['remindStatus'] ?? null );
		self::assertArrayNotHasKey( 'canRemind', $rows_by_id['p-sipho'] );
		self::assertSame( 'ready', $rows_by_id['p-assist']['remindStatus'] ?? null );
		self::assertArrayNotHasKey( 'remindStatus', $rows_by_id['p-philip'], 'Own row omits remindStatus.' );
		self::assertArrayNotHasKey( 'remindStatus', $rows_by_id['p-thandi'], 'Reported row omits remindStatus.' );

		$this->db->connected                         = array( 'p-assist', 'p-sipho' );
		$this->db->participants['p-sipho']['active'] = 0;
		self::assertSame( array( 'p-assist' ), $this->remindable( '11' ), 'Not an inactive publisher.' );
		$this->db->participants['p-sipho']['active'] = 1;

		// Today is 3 December 2026. He left yesterday: his November report is still missing on the list, but WordPress reminds only who is here.
		$this->db->participants['p-sipho']['leave_date'] = '2026-12-02';
		self::assertContains( 'p-sipho', array_column( Mobile::field_service( '11', '2026' )['reports'], 'participantId' ) );
		self::assertSame( array( 'p-assist' ), $this->remindable( '11' ), 'Not who has left.' );
		$this->db->participants['p-sipho']['leave_date'] = '2026-12-03';
		self::assertSame( array( 'p-assist', 'p-sipho' ), $this->remindable( '11' ), 'His last day is today.' );
		$this->db->participants['p-sipho']['leave_date'] = null;

		// The same on an administrator's phone, whose canEdit is true in every month.
		$this->useAdminDevice( array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write' ), 'p-philip' );
		self::assertSame( array( 'p-assist', 'p-sipho' ), $this->remindable( '11' ) );
		self::assertSame( array(), $this->remindable( '12' ) );
		self::assertSame( array(), $this->remindable( '3' ) );
	}

	public function test_a_leader_reminds_a_publisher_once_a_day_and_hears_when_nobody_will_see_it(): void {
		$this->usePublisherDevice( 'p-philip', 'dev-philip' );
		$body = $this->fixture['leaderRemind']['body'];

		// No connected app: nothing is recorded, and it does not use up the day's reminder.
		$answer = Mobile::remind_field_service( $body );
		self::assertSame( array( 0, 1, 0, 'no_app' ), array( $answer['sent'], $answer['skipped'], $answer['rateLimited'], $answer['results'][0]['status'] ) );
		self::assertSame( array(), $this->db->notifications );

		$this->db->connected = array( 'p-sipho' );
		self::assertSame( $this->fixture['leaderRemind']['answer'], Mobile::remind_field_service( $body ) );
		self::assertSame( array( 'p-sipho' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		self::assertStringContainsString( "'" . $this->alertBody( 0 ) . "'", implode( ' ', $this->fixture['leaderRemind']['notes'] ) );
		$audit = $this->lastAudit( 'field_service.remind' );
		self::assertNull( $audit['actor_user_id'] );
		self::assertSame(
			array( 'groups' => array( 3 ), 'period' => '2026-11', 'count' => 1, 'skipped' => 0, 'deviceId' => 'dev-philip', 'leaderRole' => 'overseer' ),
			json_decode( (string) $audit['metadata'], true )
		);

		// Nobody reminds him of it again that day, the assistant neither, and reloading
		// as the assistant immediately reports remindStatus: reminded without canRemind.
		$this->usePublisherDevice( 'p-assist' );
		$reloaded = array_column( Mobile::field_service( '11', '2026', null, '1' )['reports'], null, 'participantId' );
		self::assertSame( 'reminded', $reloaded['p-sipho']['remindStatus'] ?? null );
		self::assertArrayNotHasKey( 'canRemind', $reloaded['p-sipho'] );
		$answer = Mobile::remind_field_service( $body );
		self::assertSame( array( 0, 1, 'rate_limited' ), array( $answer['sent'], $answer['rateLimited'], $answer['results'][0]['status'] ) );
		self::assertCount( 1, $this->db->notifications );
	}

	public function test_a_reminder_is_refused_for_another_month_or_another_group(): void {
		$this->usePublisherDevice( 'p-philip' );
		$this->db->connected = array( 'p-sipho', 'p-assist' );
		$body                = $this->fixture['leaderRemind']['body'];
		foreach ( array( 10, 12 ) as $month ) {
			$this->assertRefused( 409, 'report_month_closed', static fn () => Mobile::remind_field_service( array( 'month' => $month ) + $body ) );
		}
		$outside = array_values( array_keys( array_filter( $this->db->participants, static fn ( array $row ): bool => 3 !== (int) $row['group_id'] ) ) );
		self::assertNotSame( array(), $outside );
		foreach ( array( $outside[0], 'p-unknown' ) as $id ) {
			// One name outside his group stops the whole request before anybody is reminded.
			$this->assertRefused( 403, 'group_leader_outside_group', static fn () => Mobile::remind_field_service( array( 'participantIds' => array( 'p-sipho', $id ) ) + $body ) );
		}
		self::assertSame( array(), $this->db->notifications );
		self::assertSame( array(), $this->auditsNamed( 'field_service.remind' ) );

		// Connections that cannot be read are an error, not "no app".
		$this->db->failQuery = 'SELECT DISTINCT participant_id FROM %i WHERE revoked_at IS NULL';
		try {
			Mobile::remind_field_service( $body );
			self::fail( 'Unreadable connections must throw.' );
		} catch ( RuntimeException $error ) {
			self::assertNotInstanceOf( Domain_Error::class, $error );
		}
		self::assertSame( array(), $this->db->notifications );
	}

	// ---- the contract ----------------------------------------------------------------

	public function test_the_routes_accept_the_fixture_s_scopes_with_the_administrator_scope_first(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		foreach ( array( 'list', 'report', 'save', 'remind' ) as $name ) {
			$route  = $this->fixture['routes'][ $name ];
			$path   = str_replace( '/clm-mobile/v1', '', (string) $route['path'] );
			$scopes = $this->fixture['acceptedScopes'][ $name ];
			self::assertStringStartsWith( 'field-service:', $scopes[0], "$name: an administrator phone must match its field-service scope first." );
			$list = "array( '" . implode( "', '", $scopes ) . "' )";
			self::assertSame(
				1,
				preg_match( '#' . preg_quote( "'" . $path . "',", '#' ) . '\s*' . preg_quote( "'" . $route['method'] . "',", '#' ) . '\s*' . preg_quote( $list, '#' ) . ',#', $routes ),
				"$name must accept exactly $list."
			);
		}
		// The query parameters the fixture names reach the handlers.
		self::assertStringContainsString( "Mobile::field_service( \$request->get_param( 'month' ), \$request->get_param( 'year' ), \$request->get_param( 'groupId' ), \$request->get_param( 'includeInactive' ) )", $routes );
		self::assertStringContainsString( "Mobile::field_service_report_pdf( \$request->get_param( 'month' ), \$request->get_param( 'year' ), \$request->get_param( 'groupId' ) )", $routes );
		self::assertSame( array( 'month', 'year', 'groupId', 'includeInactive' ), $this->fixture['routes']['list']['query'] );
		self::assertSame( array( 'month', 'year', 'groupId' ), $this->fixture['routes']['report']['query'] );

		// Every error the fixture promises is one the server gives, with that status.
		$server = '';
		foreach ( array( 'includes/Mobile.php', 'includes/Domain/Field_Service.php' ) as $file ) {
			$server .= (string) file_get_contents( dirname( __DIR__ ) . '/' . $file );
		}
		foreach ( $this->fixture['errors'] as $name => $error ) {
			foreach ( $error['codes'] ?? array( $error['code'] ) as $code ) {
				self::assertMatchesRegularExpression( '/' . $error['status'] . ", '" . preg_quote( $code, '/' ) . "'/", $server, $name . ' ' . $code );
			}
		}
		$audit = ( new ReflectionClass( \CLM\OverseerSuite\Audit::class ) )->getConstant( 'ALLOWED_METADATA' );
		self::assertContains( 'deviceId', $audit );
		self::assertContains( 'leaderRole', $audit );
	}

	public function test_no_scope_changes_for_publisher_devices(): void {
		$mobile = new ReflectionClass( Mobile::class );
		self::assertSame( array( 'schedule:read', 'assignments:self' ), $mobile->getConstant( 'ANDROID_PARTICIPANT_SCOPE' ) );
		self::assertSame( array( 'session:self', 'assignments:self' ), $mobile->getConstant( 'WEB_PARTICIPANT_SCOPE' ) );
		self::assertSame( $this->fixture['meLeader']['scopes'], $mobile->getConstant( 'ANDROID_PARTICIPANT_SCOPE' ) );
		self::assertSame(
			array( 'session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write' ),
			$mobile->getConstant( 'GROUP_OVERSEER_DEVICE_SCOPES' ),
			'WordPress Group Overseer phones keep working exactly as now.'
		);
	}

	// ---- helpers ---------------------------------------------------------------------

	private function seed(): void {
		$this->db->groups        = array(
			3 => $this->group( 'Group 2', 2, 'p-philip', 'p-assist' ),
			4 => $this->group( 'Group 3', 3, 'p-other', null ),
		);
		$this->db->participants  = array(
			'p-philip' => $this->participant( 3, 'Philip', 'Palmer', 1, 0 ),
			'p-assist' => $this->participant( 3, 'Assist', 'Reddy', 0, 1 ),
			'p-thandi' => $this->participant( 3, 'Thandi', 'Dlamini', 0, 0 ),
			'p-sipho'  => $this->participant( 3, 'Sipho', 'Zulu', 0, 0 ),
			'p-ruth'   => $this->participant( 4, 'Ruth', 'Moyo', 0, 0 ),
			'p-zanele' => $this->participant( 4, 'Zanele', 'Mkhize', 0, 0 ),
			'p-other'  => $this->participant( 4, 'Other', 'Overseer', 1, 0 ),
		);
		$this->db->reports       = array(
			'p-thandi' => $this->report( 'r-thandi', 'p-thandi', 3 ),
			'p-ruth'   => $this->report( 'r-ruth', 'p-ruth', 4 ),
		);
		$this->db->audits        = array();
		$this->db->notifications = array();
		$this->db->queries       = array();
		$this->db->deviceRevoked = false;
		$this->db->onAccessLock  = null;
		$this->db->reportsFor    = array();
		$this->db->scopes        = array( 3 );
		$GLOBALS['clm_test_users'][ self::ADMIN ] = new WP_User(
			self::ADMIN,
			array( Capabilities::ROLE_GROUP_OVERSEER ),
			array(
				Capabilities::ROLE_GROUP_OVERSEER => true,
				Capabilities::ACCESS_CONSOLE      => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);
	}

	/** @return array{label:string,order:int,active:int,deleted_at:?string,merged_into_group_id:?int,primary_participant_id:?string,assistant_participant_id:?string} */
	private function group( string $label, int $order, ?string $primary, ?string $assistant ): array {
		return array(
			'label'                    => $label,
			'order'                    => $order,
			'active'                   => 1,
			'deleted_at'               => null,
			'merged_into_group_id'     => null,
			'primary_participant_id'   => $primary,
			'assistant_participant_id' => $assistant,
		);
	}

	/** @return array<string,mixed> */
	private function participant( int $group, string $first, string $last, int $elder, int $ms ): array {
		return array(
			'group_id'               => $group,
			'first_name'             => $first,
			'last_name'              => $last,
			'active'                 => 1,
			'leave_date'             => null,
			'is_elder'               => $elder,
			'is_ministerial_servant' => $ms,
		);
	}

	/** @return array<string,mixed> A saved report sent from the publisher's own app, as the fixture's. */
	private function report( string $id, string $participant, int $group ): array {
		return array(
			'id'                          => $id,
			'participant_id'              => $participant,
			'group_id'                    => (string) $group,
			'month'                       => '11',
			'year'                        => '2026',
			'ministry'                    => '1',
			'bible_studies'               => '1',
			'hours'                       => null,
			'pioneer_aux'                 => '0',
			'remarks'                     => null,
			'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => '' ), 'field_service.private', $id, $group ),
			'submitted_by_participant_id' => $participant,
			'created_at'                  => '2026-12-01 08:10:00',
			'updated_at'                  => '2026-12-01 08:10:00',
		);
	}

	/** @return array<string,mixed> A saved November report with remarks, sent from an app by $sender or (null) recorded in WordPress. */
	private function reportWithRemarks( string $id, string $participant, ?string $sender, string $remarks ): array {
		return array(
			'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, 3 ),
			'submitted_by_participant_id' => $sender,
		) + $this->report( $id, $participant, 3 );
	}

	/** The upper-cased text of the last PDF the device was sent. */
	private function pdfText(): string {
		$bytes = ( new ReflectionProperty( Mobile::class, 'binary_response' ) )->getValue();
		self::assertIsString( $bytes );
		$text = '';
		foreach ( ( new Parser() )->parseContent( $bytes )->getPages() as $page ) {
			$text .= $page->getText();
		}
		return strtoupper( $text );
	}

	/**
	 * @param list<array<string,mixed>> $reports
	 * @return array<string,mixed>
	 */
	private function saveBody( array $reports ): array {
		return array(
			'month'   => 11,
			'year'    => 2026,
			'reports' => $reports,
		);
	}

	/**
	 * @param list<array<string,mixed>> $reports
	 * @return array<string,mixed>
	 */
	private function monthBody( int $month, int $year, array $reports ): array {
		return array(
			'month'   => $month,
			'year'    => $year,
			'reports' => $reports,
		);
	}

	/**
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	private function item( string $participant, array $values = array() ): array {
		return $values + array(
			'participantId' => $participant,
			'ministry'      => true,
			'bibleStudies'  => 0,
			'hours'         => null,
			'pioneerAux'    => false,
			'remarks'       => '',
		);
	}

	private function usePublisherDevice( string $participant_id, ?string $device_id = null ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => $device_id ?? 'device-' . $participant_id,
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'participant_id'     => $participant_id,
				'wp_user_id'         => null,
				'access_expires_at'  => '2026-12-03 11:00:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	/** @param list<string> $scopes */
	private function useAdminDevice( array $scopes, ?string $participant_id ): void {
		$GLOBALS['clm_test_current_user_id'] = self::ADMIN;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		Special_Assignments::clear_cache();
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => 'device-admin',
				'mode'               => 'admin',
				'scopes'             => implode( ' ', $scopes ),
				'participant_id'     => $participant_id,
				'wp_user_id'         => self::ADMIN,
				'access_expires_at'  => '2026-12-03 11:00:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	/** The three report routes refuse the current device with 403 group_leader_required and write nothing. */
	private function assertNoLeaderAccess( string $case ): void {
		$reports = $this->db->reports;
		foreach (
			array(
				'list'   => static fn () => Mobile::field_service( '11', '2026' ),
				'report' => static fn () => Mobile::field_service_report_pdf( '11', '2026', null ),
				'save'   => fn () => Mobile::save_field_service( $this->saveBody( array( $this->item( 'p-sipho' ) ) ) ),
				'remind' => fn () => Mobile::remind_field_service( $this->fixture['leaderRemind']['body'] ),
			) as $route => $call
		) {
			$this->assertRefused( $this->fixture['errors']['notLeader']['status'], $this->fixture['errors']['notLeader']['code'], $call, "$case: $route" );
		}
		self::assertSame( $reports, $this->db->reports, $case );
	}

	private function assertRefused( int $status, string $code, callable $call, string $case = '' ): void {
		try {
			$call();
			self::fail( "$case must be refused with $code." );
		} catch ( Domain_Error $error ) {
			self::assertSame( $status, $error->status(), $case . ': ' . $error->getMessage() );
			self::assertSame( $code, $error->error_code(), $case );
		}
	}

	/** @return array<string,mixed> */
	private function lastAudit( string $action ): array {
		$audits = $this->auditsNamed( $action );
		self::assertNotSame( array(), $audits, "No $action audit event." );
		return end( $audits );
	}

	/** @return list<array<string,mixed>> */
	private function auditsNamed( string $action ): array {
		return array_values( array_filter( $this->db->audits, static fn ( array $audit ): bool => $action === $audit['action_name'] ) );
	}

	/** The decrypted text of one recorded report alert. */
	private function alertBody( int $index ): string {
		$row = $this->db->notifications[ $index ];
		return (string) Security::decrypt_json( (string) $row['payload_encrypted'], 'notifications.payload', (string) $row['id'], null )['body'];
	}

	private function lastQueryContaining( string $fragment ): string {
		$index = $this->lastIndexContaining( $fragment );
		return $this->db->queries[ $index ];
	}

	private function lastIndexContaining( string $fragment ): int {
		$found = null;
		foreach ( $this->db->queries as $index => $query ) {
			if ( str_contains( $query, $fragment ) ) {
				$found = $index;
			}
		}
		self::assertIsInt( $found, "No query contains $fragment." );
		return $found;
	}

	/** @return list<string> */
	private function queriesStartingWith( string $prefix ): array {
		return array_values( array_filter( $this->db->queries, static fn ( string $query ): bool => str_starts_with( $query, $prefix ) ) );
	}
}
