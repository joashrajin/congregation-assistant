<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Territory_Record_Export;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use CLM\OverseerSuite\Domain\Territory_Servants;
use PHPUnit\Framework\TestCase;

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

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * Capture one REST route, as RoleAuthorizationMatrixTest does, for running this file alone.
	 *
	 * @param array<string,mixed> $args
	 */
	function register_rest_route( string $namespace, string $route, array $args = array(), bool $override = false ): bool {
		unset( $override );
		$GLOBALS['clm_test_registered_rest_routes'][] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/** Wrap a REST callback's result, as WordPress does. */
	function rest_ensure_response( mixed $response ): WP_REST_Response {
		return $response instanceof WP_REST_Response ? $response : new WP_REST_Response( $response );
	}
}

/**
 * In-memory wpdb double for the territory servant tick, its WordPress account
 * link, the territory cards and requests, and the servant phone routes.
 */
final class TerritoryServantWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<int,array{label:string,active:int}> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<int,string> Publisher linked to each WordPress account. */
	public array $links = array();
	/** @var array<int,list<int>> Group scope of each WordPress account. */
	public array $scopes = array();
	/** @var array<string,array<string,mixed>> */
	public array $territories = array();
	/** @var array<string,array<string,mixed>> */
	public array $assignments = array();
	/** @var array<string,array<string,mixed>> */
	public array $requests = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> */
	public array $writes = array();
	/** @var list<string> Each read of a request row, marked when it runs inside a transaction. */
	public array $requestReads = array();
	/** @var list<array{user_id:int,assignment:string}> Special-duty rows (before schema 1.0.61). */
	public array $special = array();
	/** A query whose text or arguments contain this fails, as a database error would. */
	public ?string $failQuery = null;
	public bool $failAudit = false;
	public bool $deviceRevoked = false;
	/** Runs once when the access lock is taken: another request changing things meanwhile. */
	public ?Closure $onAccessLock = null;
	/** Runs once when a group row is locked for a write. */
	public ?Closure $onGroupLock = null;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'servant_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array{query:string,args:list<mixed>} */
	private function statement( string $token ): array {
		return $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
	}

	/** @return list<int> */
	public function active_group_ids(): array {
		$ids = array();
		foreach ( $this->groups as $id => $group ) {
			if ( 1 === $group['active'] ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		return $ids;
	}

	private function participant_is_current( string $id, string $today ): bool {
		$row = $this->participants[ $id ] ?? null;
		return is_array( $row )
			&& 1 === (int) $row['active']
			&& ( null === $row['leave_date'] || $row['leave_date'] >= $today )
			&& 1 === ( $this->groups[ (int) $row['group_id'] ]['active'] ?? 0 );
	}

	/** Whether a statement is the one a test told to fail; sets last_error as wpdb would. */
	private function fails( string $query, array $args ): bool {
		$this->last_error = '';
		if ( null === $this->failQuery ) {
			return false;
		}
		$text = $query . ' ' . implode( ' ', array_map( static fn ( mixed $arg ): string => is_scalar( $arg ) ? (string) $arg : '', $args ) );
		if ( ! str_contains( $text, $this->failQuery ) ) {
			return false;
		}
		$this->last_error = 'forced failure';
		return true;
	}

	public function get_var( string $token ): mixed {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) ) {
			if ( str_contains( (string) ( $args[0] ?? '' ), 'clm_access_' ) && null !== $this->onAccessLock ) {
				$hook               = $this->onAccessLock;
				$this->onAccessLock = null;
				$hook( $this );
			}
			return '1';
		}
		if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SELECT p.is_territory_servant FROM' ) ) {
			$id = (string) $args[2];
			return $this->participant_is_current( $id, (string) $args[3] ) ? (string) $this->participants[ $id ]['is_territory_servant'] : null;
		}
		if ( str_contains( $query, 'SELECT wp_user_id FROM %i WHERE participant_id = %s' ) ) {
			$user = array_search( (string) $args[1], $this->links, true );
			return false === $user ? null : (string) $user;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE' ) ) {
			if ( null !== $this->onGroupLock ) {
				$hook              = $this->onGroupLock;
				$this->onGroupLock = null;
				$hook( $this );
			}
			return 1 === ( $this->groups[ (int) $args[1] ]['active'] ?? 0 ) ? (string) $args[1] : null;
		}
		if ( str_contains( $query, 'SELECT label FROM %i WHERE id = %d LIMIT 1' ) ) {
			return $this->groups[ (int) $args[1] ]['label'] ?? null;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE territory_id = %s AND date_completed IS NULL FOR UPDATE' ) ) {
			return $this->open_assignment( (string) $args[1] )['id'] ?? null;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE id = %s FOR UPDATE' ) && str_ends_with( (string) $args[0], 'clm_territories' ) ) {
			return isset( $this->territories[ (string) $args[1] ] ) ? (string) $args[1] : null;
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( str_contains( $query, 'FROM %i og' ) ) {
			$user = (int) end( $args );
			return array_values( array_intersect( $this->scopes[ $user ] ?? array(), $this->active_group_ids() ) );
		}
		if ( str_contains( $query, 'is_territory_servant = 1' ) ) {
			$today = (string) end( $args );
			$out   = array();
			foreach ( $this->links as $user => $participant ) {
				if ( in_array( $user, $args, true ) && $this->participant_is_current( $participant, $today ) && 1 === (int) $this->participants[ $participant ]['is_territory_servant'] ) {
					$out[] = $user;
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1' ) ) {
			return $this->active_group_ids();
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		$table                                 = (string) ( $args[0] ?? '' );
		if ( str_contains( $query, 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array( 'revoked_at' => $this->deviceRevoked ? '2030-01-01 11:00:00' : null );
		}
		if ( str_contains( $query, 'SELECT id, group_id, is_territory_servant FROM %i WHERE id = %s FOR UPDATE' ) ) {
			if ( $this->fails( $query, $args ) ) {
				return null;
			}
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array(
				'id'                   => $row['id'],
				'group_id'             => (string) $row['group_id'],
				'is_territory_servant' => (string) $row['is_territory_servant'],
			);
		}
		if ( str_contains( $query, 'FROM %i l' ) && str_contains( $query, 'l.wp_user_id = %d' ) ) {
			$user        = (int) end( $args );
			$participant = $this->links[ $user ] ?? null;
			if ( null === $participant || ! isset( $this->participants[ $participant ] ) ) {
				return null;
			}
			$row   = $this->participants[ $participant ];
			$group = $this->groups[ (int) $row['group_id'] ] ?? array(
				'label'  => '',
				'active' => 0,
			);
			return array(
				'id'                 => 'link-' . $user,
				'wp_user_id'         => $user,
				'participant_id'     => $participant,
				'updated_at'         => '2029-01-01 00:00:00',
				'group_id'           => $row['group_id'],
				'first_name'         => $row['first_name'],
				'last_name'          => $row['last_name'],
				'participant_active' => $row['active'],
				'group_label'        => $group['label'],
				'group_active'       => $group['active'],
				'group_deleted_at'   => null,
			);
		}
		if ( str_ends_with( $table, 'clm_territory_requests' ) ) {
			$request              = $this->requests[ (string) end( $args ) ] ?? null;
			$this->requestReads[] = $query . ( array() === $this->snapshots ? '' : ' [in transaction]' );
			if ( str_contains( $query, 'SELECT territory_id FROM' ) ) {
				return null === $request ? null : array( 'territory_id' => $request['territory_id'] );
			}
			if ( null === $request ) {
				return null;
			}
			if ( str_contains( $query, 'SELECT r.*' ) ) {
				$territory = null === $request['territory_id'] ? null : $this->territories[ $request['territory_id'] ];
				return $request + array(
					'territory_number'   => $territory['number'] ?? null,
					'territory_locality' => $territory['locality'] ?? null,
					'territory_type'     => $territory['territory_type'] ?? null,
				);
			}
			return $request;
		}
		if ( str_ends_with( $table, 'clm_territories' ) ) {
			return $this->territories[ (string) end( $args ) ] ?? null;
		}
		if ( str_ends_with( $table, 'clm_territory_assignments' ) ) {
			if ( str_contains( $query, 'WHERE a.id = %s' ) ) {
				$assignment = $this->assignments[ (string) end( $args ) ] ?? null;
				if ( null === $assignment ) {
					return null;
				}
				$territory = $this->territories[ $assignment['territory_id'] ];
				return $assignment + array(
					'territory_number'   => $territory['number'],
					'territory_locality' => $territory['locality'],
					'territory_type'     => $territory['territory_type'] ?? 'house_to_house',
				);
			}
			if ( str_contains( $query, 'WHERE territory_id = %s AND date_completed IS NULL' ) ) {
				return $this->open_assignment( (string) $args[1] );
			}
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	private function open_assignment( string $territory_id ): ?array {
		foreach ( $this->assignments as $assignment ) {
			if ( $assignment['territory_id'] === $territory_id && null === $assignment['date_completed'] ) {
				return $assignment;
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query, $args ) ) {
			return null;
		}
		if ( str_contains( $query, 'FROM %i s' ) && str_contains( $query, 'WHERE s.assignment = %s' ) ) {
			$rows = array();
			foreach ( $this->special as $row ) {
				$participant = $this->links[ $row['user_id'] ] ?? null;
				if ( $row['assignment'] === $args[4] && null !== $participant && $this->participant_is_current( $participant, (string) $args[5] ) ) {
					$rows[] = array(
						'user_id'              => (string) $row['user_id'],
						'participant_id'       => $participant,
						'group_id'             => (string) $this->participants[ $participant ]['group_id'],
						'is_territory_servant' => (string) $this->participants[ $participant ]['is_territory_servant'],
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'SELECT id, label FROM %i WHERE id IN' ) ) {
			$rows = array();
			foreach ( $this->active_group_ids() as $id ) {
				if ( in_array( $id, $args, true ) ) {
					$rows[] = array(
						'id'    => (string) $id,
						'label' => $this->groups[ $id ]['label'],
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'card_present' ) ) {
			return array_map(
				fn ( array $territory ): array => array(
					'territory_id'                         => $territory['id'],
					'static_group_id'                      => $territory['group_id'],
					'number'                               => (string) $territory['number'],
					'locality'                             => $territory['locality'],
					'allocation_type'                      => $territory['allocation_type'],
					'allocation_group_id'                  => $territory['allocation_group_id'],
					'allocation_purpose'                   => $territory['allocation_purpose'],
					'allocation_assigned_date'             => $territory['allocation_assigned_date'],
					'allocation_estimated_completion_date' => $territory['allocation_estimated_completion_date'],
					'allocation_group_label'               => null === $territory['allocation_group_id'] ? null : ( $this->groups[ $territory['allocation_group_id'] ]['label'] ?? null ),
					'card_group_id'                        => $territory['group_id'],
					'card_present'                         => $territory['has_card'] ? '1' : '0',
				) + ( str_contains( $query, 't.territory_type' ) ? array( 'territory_type' => $territory['territory_type'] ) : array() ),
				$this->current_territories()
			);
		}
		if ( str_contains( $query, 'active_allocation_group_id' ) ) {
			$rows = array();
			foreach ( $this->current_territories() as $territory ) {
				$group      = $territory['allocation_group_id'];
				$assignment = $this->open_assignment( $territory['id'] );
				$rows[]     = array(
					'territory_id'               => $territory['id'],
					'allocation_type'            => $territory['allocation_type'],
					'allocation_group_id'        => null === $group ? null : (string) $group,
					'active_allocation_group_id' => null !== $group && 1 === ( $this->groups[ $group ]['active'] ?? 0 ) ? (string) $group : null,
					'assignment_id'              => $assignment['id'] ?? null,
					'assignee_type'              => $assignment['assignee_type'] ?? null,
					'overseer_user_id'           => $assignment['overseer_user_id'] ?? null,
					'overseer_name'              => $assignment['overseer_name'] ?? null,
					'date_assigned'              => $assignment['date_assigned'] ?? null,
				);
			}
			return $rows;
		}
		if ( str_contains( $query, "WHERE r.status = 'open'" ) ) {
			$rows = array_filter( $this->requests, static fn ( array $request ): bool => 'open' === $request['status'] );
			usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
			return array_map( array( $this, 'request_row' ), $rows );
		}
		if ( str_contains( $query, "WHERE r.status <> 'open' AND r.resolved_at >= %s" ) ) {
			$since = (string) $args[2];
			$rows  = array_filter( $this->requests, static fn ( array $request ): bool => 'open' !== $request['status'] && $request['resolved_at'] >= $since );
			usort( $rows, static fn ( array $a, array $b ): int => array( $b['resolved_at'], $b['id'] ) <=> array( $a['resolved_at'], $a['id'] ) );
			return array_map( array( $this, 'request_row' ), array_slice( $rows, 0, (int) $args[3] ) );
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	private function current_territories(): array {
		$rows = array_filter( $this->territories, static fn ( array $territory ): bool => 'active' === $territory['status'] && 0 === $territory['is_exception'] );
		usort( $rows, static fn ( array $a, array $b ): int => array( $a['number'], $a['id'] ) <=> array( $b['number'], $b['id'] ) );
		return array_values( $rows );
	}

	/**
	 * @param array<string,mixed> $request
	 * @return array<string,mixed>
	 */
	public function request_row( array $request ): array {
		$territory = null === $request['territory_id'] ? null : $this->territories[ $request['territory_id'] ];
		return $request + array(
			'territory_number'   => null === $territory ? null : (string) $territory['number'],
			'territory_locality' => $territory['locality'] ?? null,
			'territory_type'     => $territory['territory_type'] ?? null,
		);
	}

	public function query( string $token ): int|false {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		// Transactions and savepoints keep a snapshot, so a refused write leaves nothing behind.
		if ( 'START TRANSACTION' === $query || str_starts_with( $query, 'SAVEPOINT' ) ) {
			$this->snapshots[] = array( $this->assignments, $this->requests, $this->participants );
			return 1;
		}
		if ( 'COMMIT' === $query || str_starts_with( $query, 'RELEASE SAVEPOINT' ) ) {
			array_pop( $this->snapshots );
			return 1;
		}
		if ( 'ROLLBACK' === $query || str_starts_with( $query, 'ROLLBACK TO SAVEPOINT' ) ) {
			[ $this->assignments, $this->requests, $this->participants ] = end( $this->snapshots );
			if ( 'ROLLBACK' === $query ) {
				array_pop( $this->snapshots );
			}
			return 1;
		}
		if ( $this->fails( $query, $args ) ) {
			return false;
		}
		if ( str_contains( $query, 'SET is_territory_servant = 1 WHERE id = %s AND is_territory_servant = 0' ) ) {
			$id = (string) $args[1];
			if ( ! isset( $this->participants[ $id ] ) || 1 === (int) $this->participants[ $id ]['is_territory_servant'] ) {
				return 0;
			}
			$this->participants[ $id ]['is_territory_servant'] = 1;
			$this->writes[]                                   = 'tick ' . $id;
			return 1;
		}
		if ( str_starts_with( ltrim( $query ), 'DELETE FROM %i WHERE assignment = %s' ) ) {
			$before        = count( $this->special );
			$this->special = array_values( array_filter( $this->special, static fn ( array $row ): bool => $row['assignment'] !== $args[1] ) );
			return $before - count( $this->special );
		}
		if ( str_starts_with( ltrim( $query ), 'UPDATE' ) ) {
			$this->writes[] = $query;
		}
		return 1;
	}

	/** @var list<array{0:array<string,array<string,mixed>>,1:array<string,array<string,mixed>>,2:array<string,array<string,mixed>>}> */
	private array $snapshots = array();

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		++$this->insert_id;
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			if ( $this->failAudit ) {
				$this->last_error = 'forced audit failure';
				return false;
			}
			$this->audits[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_territory_assignments' ) ) {
			$this->assignments[ (string) $data['id'] ] = $data;
			$this->writes[]                           = 'insert assignment ' . $data['territory_id'];
			return 1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		if ( str_ends_with( $table, 'clm_participants' ) && isset( $this->participants[ (string) $where['id'] ] ) ) {
			if ( null !== $this->failQuery && str_contains( 'update participant', $this->failQuery ) ) {
				$this->last_error = 'forced failure';
				return false;
			}
			$this->participants[ (string) $where['id'] ] = array_merge( $this->participants[ (string) $where['id'] ], $data );
			$this->writes[]                             = 'update participant ' . $where['id'];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_territory_assignments' ) && isset( $this->assignments[ (string) $where['id'] ] ) ) {
			$this->assignments[ (string) $where['id'] ] = array_merge( $this->assignments[ (string) $where['id'] ], $data );
			$this->writes[]                            = 'update assignment ' . $where['id'];
			return 1;
		}
		if ( str_ends_with( $table, 'clm_territory_requests' ) ) {
			$request = $this->requests[ (string) $where['id'] ] ?? null;
			if ( null === $request || ( isset( $where['status'] ) && $request['status'] !== $where['status'] ) ) {
				return 0;
			}
			$this->requests[ (string) $where['id'] ] = array_merge( $request, $data );
			$this->writes[]                         = 'update request ' . $where['id'] . ' ' . ( $data['status'] ?? '' );
			return 1;
		}
		return 0;
	}
}

final class TerritoryServantTest extends TestCase {
	public const SERVICE_ID   = 991002;
	private const REQUEST_GLOBALS = array( 'clm_test_ssl', 'clm_test_session_token', 'clm_test_registered_rest_routes', 'current_user' );
	private const COORDINATOR = 991001;
	private const SERVICE     = 991002;
	private const SECRETARY   = 991003;
	private const OVERSEER    = 991004;

	private mixed $originalWpdb;
	private mixed $originalTimezone;
	/** @var array<string,mixed> Request globals the route tests change, restored as found. */
	private array $originalRequestGlobals = array();
	/** @var array<int,mixed> */
	private array $originalUsers;
	private TerritoryServantWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb     = $GLOBALS['wpdb'];
		$this->originalUsers    = $GLOBALS['clm_test_users'];
		$this->originalTimezone = $GLOBALS['clm_test_timezone'] ?? 'UTC';
		$this->originalRequestGlobals = array_intersect_key( $GLOBALS, array_flip( self::REQUEST_GLOBALS ) );
		$this->db            = new TerritoryServantWpdb();
		$GLOBALS['wpdb']     = $this->db;
		$GLOBALS['clm_test_now']                  = '2030-01-01 12:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => 'Riverside Demo Congregation' );
		$GLOBALS['clm_test_session_destructions'] = array();
		// Every new assignment gets its own ID.
		$GLOBALS['clm_test_uuid_counter'] = 1;
		Congregation_Profile::reset();
		Special_Assignments::clear_cache();
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-territory-servant-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
		$this->seed();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                          = $this->originalWpdb;
		$GLOBALS['clm_test_users']                = $this->originalUsers;
		$GLOBALS['clm_test_timezone']             = $this->originalTimezone;
		foreach ( self::REQUEST_GLOBALS as $name ) {
			if ( array_key_exists( $name, $this->originalRequestGlobals ) ) {
				$GLOBALS[ $name ] = $this->originalRequestGlobals[ $name ];
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		$GLOBALS['clm_test_current_user_id']      = 0;
		$GLOBALS['clm_test_congregation_profile'] = array();
		$GLOBALS['clm_test_session_destructions'] = array();
		unset( $GLOBALS['clm_test_uuid_counter'] );
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response_owner' ) )->setValue( null, null );
		Congregation_Profile::reset();
		Special_Assignments::clear_cache();
	}

	// ---- schema, migration and the duty's new home ---------------------------------

	public function test_the_tick_is_a_participant_column_in_schema_1_0_61(): void {
		self::assertSame( '1.0.94', Installer::SCHEMA_VERSION );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( "is_cleaning_coordinator tinyint(1) unsigned NOT NULL DEFAULT 0,\n\t\t\tis_territory_servant tinyint(1) unsigned NOT NULL DEFAULT 0,", $installer );
	}

	public function test_the_upgrade_ticks_only_duties_that_were_in_force_audits_each_tick_and_removes_every_duty_row(): void {
		$migrate = new ReflectionMethod( Installer::class, 'move_territory_servant_duty' );
		// Two roles at once: the old duty gave nothing.
		$GLOBALS['clm_test_users'][991005] = new WP_User( 991005, array( Capabilities::ROLE_SECRETARY, Capabilities::ROLE_GROUP_OVERSEER ), $this->exactCaps( Capabilities::ROLE_SECRETARY ) );
		$this->db->links[991005]           = 'p-plain';
		$this->db->scopes[991005]          = array( 1, 2 );
		// Already ticked: left alone, and not audited again.
		$GLOBALS['clm_test_users'][991006] = new WP_User( 991006, array( Capabilities::ROLE_SECRETARY ), $this->exactCaps( Capabilities::ROLE_SECRETARY ) );
		$this->db->links[991006]           = 'p-servant';
		$this->db->scopes[991006]          = array( 1, 2 );
		// An inactive publisher is never ticked.
		$this->db->participants['p-service']['active'] = 0;
		$this->db->special = array(
			array( 'user_id' => self::SECRETARY, 'assignment' => 'territory_servant' ),
			array( 'user_id' => self::SECRETARY, 'assignment' => 'public_talk_coordinator' ),
			// Stale: his groups are no longer every active group.
			array( 'user_id' => self::OVERSEER, 'assignment' => 'territory_servant' ),
			array( 'user_id' => 991005, 'assignment' => 'territory_servant' ),
			array( 'user_id' => 991006, 'assignment' => 'territory_servant' ),
			array( 'user_id' => self::SERVICE, 'assignment' => 'territory_servant' ),
			// No linked publisher.
			array( 'user_id' => 991007, 'assignment' => 'territory_servant' ),
		);
		$ticks = fn (): array => array_map( static fn ( array $row ): int => (int) $row['is_territory_servant'], $this->db->participants );

		self::assertTrue( $migrate->invoke( null, '1.0.60', false ) );
		self::assertSame(
			array( 'p-servant' => 1, 'p-plain' => 0, 'p-secretary' => 1, 'p-overseer' => 0, 'p-coordinator' => 0, 'p-service' => 0 ),
			$ticks()
		);
		$migrated = array_values( array_filter( $this->db->audits, static fn ( array $audit ): bool => 'participant.territory_servant_migrated' === $audit['action_name'] ) );
		self::assertCount( 1, $migrated );
		self::assertSame( 'p-secretary', $migrated[0]['object_id'] );
		self::assertSame( 1, $migrated[0]['actor_group_id'] );
		self::assertSame( array( 'assigned' => true, 'userId' => self::SECRETARY ), json_decode( (string) $migrated[0]['metadata'], true ) );
		// Every duty row goes, valid or not; Public Talk Coordinator rows stay.
		self::assertSame( array( array( 'user_id' => self::SECRETARY, 'assignment' => 'public_talk_coordinator' ) ), $this->db->special );

		// Running it again changes nothing.
		$before = $ticks();
		$audits = count( $this->db->audits );
		self::assertTrue( $migrate->invoke( null, '1.0.60', false ) );
		self::assertSame( $before, $ticks() );
		self::assertCount( $audits, $this->db->audits );

		// A current schema or a new site has nothing to move.
		$this->db->special = array( array( 'user_id' => self::OVERSEER, 'assignment' => 'territory_servant' ) );
		self::assertTrue( $migrate->invoke( null, '1.0.61', false ) );
		self::assertTrue( $migrate->invoke( null, '0', true ) );
		self::assertCount( 1, $this->db->special );

		// A tick that cannot be audited is undone, and the upgrade waits with the rows kept.
		$this->db->participants['p-secretary']['is_territory_servant'] = 0;
		$this->db->special   = array( array( 'user_id' => self::SECRETARY, 'assignment' => 'territory_servant' ) );
		$this->db->failAudit = true;
		self::assertFalse( $migrate->invoke( null, '1.0.60', false ) );
		self::assertSame( 0, (int) $this->db->participants['p-secretary']['is_territory_servant'] );
		self::assertCount( 1, $this->db->special );
		$this->db->failAudit = false;
		// So does a failed read of the duty rows, or a failed tick.
		foreach ( array( 'WHERE s.assignment = %s', 'SET is_territory_servant = 1' ) as $failing ) {
			$this->db->failQuery = $failing;
			self::assertFalse( $migrate->invoke( null, '1.0.60', false ), $failing );
			self::assertSame( 0, (int) $this->db->participants['p-secretary']['is_territory_servant'], $failing );
			self::assertCount( 1, $this->db->special, $failing );
		}
		$this->db->failQuery = null;
		self::assertTrue( $migrate->invoke( null, '1.0.60', false ) );
		self::assertSame( 1, (int) $this->db->participants['p-secretary']['is_territory_servant'] );
		self::assertSame( array(), $this->db->special );

		foreach ( array( 'maybe_upgrade', 'install_site' ) as $method ) {
			$reflection = new ReflectionMethod( Installer::class, $method );
			$lines      = (array) file( (string) $reflection->getFileName() );
			$source     = implode( '', array_slice( $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );
			$move       = strpos( $source, 'if ( ! self::move_territory_servant_duty( $installed, $fresh_install ) )' );
			$persist    = strpos( $source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION' );
			self::assertIsInt( $move, $method );
			self::assertIsInt( $persist, $method );
			self::assertLessThan( $persist, $move, $method );
		}
	}

	public function test_territory_servant_is_no_longer_granted_as_a_special_duty(): void {
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$GLOBALS['clm_test_user_can_overrides'][ self::COORDINATOR ][ Capabilities::MANAGE_ACCESS ] = true;
		try {
			foreach ( array( 'assign', 'unassign' ) as $change ) {
				try {
					Special_Assignments::$change( self::SECRETARY, Special_Assignments::TERRITORY_SERVANT );
					self::fail( "$change must be refused." );
				} catch ( Domain_Error $error ) {
					self::assertSame( 409, $error->status() );
					self::assertSame( 'assignment_moved_to_publisher', $error->error_code() );
				}
			}
		} finally {
			unset( $GLOBALS['clm_test_user_can_overrides'][ self::COORDINATOR ] );
		}
		self::assertSame( array( Special_Assignments::TALK_COORDINATOR ), Special_Assignments::editable_assignments() );
	}

	// ---- who may tick, and what the tick gives in WordPress ------------------------

	public function test_only_the_coordinator_or_service_overseer_may_tick_a_territory_servant(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		// The Secretary's publisher is ticked, so his login manages territories through the tick.
		$this->db->participants['p-secretary']['is_territory_servant'] = 1;
		$GLOBALS['clm_test_current_user_id']                         = self::SECRETARY;
		self::assertTrue( true === Access::permission( Capabilities::MANAGE_TERRITORIES ), 'The tick gives the linked login territory management.' );

		foreach ( array( 'Coordinator' => self::COORDINATOR, 'Service Overseer' => self::SERVICE ) as $who => $user ) {
			$GLOBALS['clm_test_current_user_id'] = $user;
			Special_Assignments::clear_cache();
			self::assertTrue( Territory_Servants::current_user_can_choose(), $who );
			self::assertSame( 1, $validated->invoke( null, array( 'isTerritoryServant' => true ), false, array( 'is_territory_servant' => '0' ) )['is_territory_servant'], $who );
			self::assertSame( 0, $validated->invoke( null, array( 'isTerritoryServant' => false ), false, array( 'is_territory_servant' => '1' ) )['is_territory_servant'], $who );
			// An edit without the ticks keeps both as stored (the WordPress form
			// leaves out ticks it did not change, so a tick changed from the list
			// meanwhile is not undone); only a new publisher starts unticked.
			$kept = $validated->invoke( null, array( 'firstName' => 'Ann' ), false, array( 'is_territory_servant' => '1', 'is_cleaning_coordinator' => '1' ) );
			self::assertArrayNotHasKey( 'is_territory_servant', $kept, $who );
			self::assertArrayNotHasKey( 'is_cleaning_coordinator', $kept, $who );
		}
		// Choosing needs every active group as well as the role.
		$this->db->scopes[ self::SERVICE ] = array( 1 );
		$GLOBALS['clm_test_current_user_id'] = self::SERVICE;
		self::assertFalse( Territory_Servants::current_user_can_choose() );

		foreach ( array( 'territory servant (by the tick)' => self::SECRETARY, 'Group Overseer' => self::OVERSEER ) as $who => $user ) {
			$GLOBALS['clm_test_current_user_id'] = $user;
			Special_Assignments::clear_cache();
			self::assertFalse( Territory_Servants::current_user_can_choose(), $who );
			// Sending the stored value back is fine; changing it is not.
			self::assertSame( 1, $validated->invoke( null, array( 'isTerritoryServant' => true ), false, array( 'is_territory_servant' => '1' ) )['is_territory_servant'], $who );
			self::assertArrayNotHasKey( 'is_territory_servant', $validated->invoke( null, array( 'firstName' => 'Ann' ), false, array( 'is_territory_servant' => '1' ) ), $who );
			foreach ( array( array( true, '0' ), array( false, '1' ) ) as [ $value, $stored ] ) {
				try {
					$validated->invoke( null, array( 'isTerritoryServant' => $value ), false, array( 'is_territory_servant' => $stored ) );
					self::fail( "$who must not change the tick." );
				} catch ( Domain_Error $error ) {
					self::assertSame( 403, $error->status(), $who );
					self::assertSame( 'forbidden', $error->error_code(), $who );
					self::assertSame( 'Only the Coordinator or Service Overseer can choose territory servants.', $error->getMessage(), $who );
				}
			}
		}
		// A new publisher starts unticked; ticking at once needs the same right.
		self::assertSame( 0, $this->createdTick( array() ) );
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		self::assertSame( 1, $this->createdTick( array( 'isTerritoryServant' => true ) ) );

		// Not in bulk edits, and allowed through WordPress's participant routes.
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		self::assertSame( 1, preg_match( "/assert_exact_keys\\( \\\$patch, array\\(([^)]*)\\), 'patch' \\)/", $participants, $bulk ) );
		self::assertStringNotContainsString( 'isTerritoryServant', $bulk[1] );
		$fields = new ReflectionMethod( \CLM\OverseerSuite\Rest\Routes::class, 'participant_fields' );
		self::assertContains( 'isTerritoryServant', $fields->invoke( null ) );
		self::assertContains( 'isTerritoryServant', $fields->invoke( null, true ) );
	}

	public function test_wordpress_shows_the_tick_on_the_publisher_record_and_no_longer_in_roles_and_access(): void {
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "checkbox('isTerritoryServant', 'Territory servant', Boolean(row?.isTerritoryServant))", $admin );
		self::assertStringContainsString( 'if (config.canChooseTerritoryServants !== true) {', $admin );
		self::assertStringContainsString( 'div({ class: \'clm-check-grid\' }, [elderItem, ministerialServantItem, cleaningCoordinatorItem, territoryServantItem])', $admin );
		self::assertSame( 2, substr_count( $admin, "row?.isTerritoryServant ? badge('Territory servant') : null" ) );
		// Roles & Access: only the talk duty is chosen there; a ticked account still shows its badge.
		self::assertStringContainsString( "const specialAssignmentLabels = {\n\t\tpublic_talk_coordinator: 'Public Talk Coordinator'\n\t};", $admin );
		self::assertStringContainsString( "territory_servant: 'Territory servant'", $admin );
		self::assertStringContainsString( 'Territory servant is now set on the publisher record, under Participants.', $admin );
		self::assertStringNotContainsString( 'Territory Servant — cards, assigning, and the S-13', $admin );
		$config = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin.php' );
		self::assertStringContainsString( "'canChooseTerritoryServants'    => \$can_choose_territory_servants,", $config );
		self::assertStringContainsString( '$can_choose_territory_servants = Domain\\Territory_Servants::current_user_can_choose();', $config );
	}

	public function test_the_publisher_list_shows_the_tick(): void {
		$shape = new ReflectionMethod( Participants::class, 'shape_summary' );
		$row   = array(
			'id'         => 'p-1',
			'group_id'   => 1,
			'first_name' => 'Ann',
			'last_name'  => 'Lee',
			'gender'     => 'F',
			'rating'     => 1,
		);
		self::assertFalse( $shape->invoke( null, $row )['isTerritoryServant'] );
		self::assertTrue( $shape->invoke( null, $row + array( 'is_territory_servant' => '1' ) )['isTerritoryServant'] );
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		self::assertStringContainsString( 'is_cleaning_coordinator, is_territory_servant, active', $participants );
	}

	public function test_a_linked_login_manages_territories_through_the_tick_only_while_every_condition_holds(): void {
		$GLOBALS['clm_test_current_user_id'] = self::SECRETARY;
		$manages                             = function (): bool {
			Special_Assignments::clear_cache();
			return true === Access::permission( Capabilities::MANAGE_TERRITORIES );
		};
		self::assertFalse( $manages(), 'Unticked.' );
		$this->db->participants['p-secretary']['is_territory_servant'] = 1;
		self::assertTrue( $manages(), 'Ticked, active, with every group.' );
		self::assertTrue( Special_Assignments::is_assigned( self::SECRETARY, Special_Assignments::TERRITORY_SERVANT ) );
		self::assertSame( array( self::SECRETARY => array( Special_Assignments::TERRITORY_SERVANT ) ), Special_Assignments::assignments_for_users( array( self::SECRETARY, self::OVERSEER ) ) );
		self::assertTrue( Territories::assigned_cards_permission() );
		self::assertTrue( \CLM\OverseerSuite\Domain\Territory_Assignment_Record::screen_permission() );
		self::assertTrue( Special_Assignments::current_user_can_export( Capabilities::MANAGE_TERRITORIES ) );

		$this->db->scopes[ self::SECRETARY ] = array( 1 );
		self::assertFalse( $manages(), 'Not without every group.' );
		$this->db->scopes[ self::SECRETARY ] = array( 1, 2 );

		$this->db->participants['p-secretary']['active'] = 0;
		self::assertFalse( $manages(), 'Not while the publisher is inactive.' );
		$this->db->participants['p-secretary']['active'] = 1;

		$this->db->participants['p-secretary']['leave_date'] = '2029-12-31';
		self::assertFalse( $manages(), 'Not once the publisher has left.' );
		$this->db->participants['p-secretary']['leave_date'] = '2030-01-01';
		self::assertTrue( $manages(), 'Still on the last day.' );

		$this->db->participants['p-secretary']['is_territory_servant'] = 0;
		self::assertFalse( $manages(), 'Not once unticked.' );
		self::assertFalse( Special_Assignments::is_assigned( self::SECRETARY, Special_Assignments::TERRITORY_SERVANT ) );
	}

	public function test_changing_the_tick_closes_the_linked_login_s_sessions_and_phones_only_when_its_power_changes(): void {
		// A Secretary with every group gains territory management with the tick.
		$before = Territory_Servants::linked_account_state( 'p-secretary' );
		self::assertSame( array( 'userId' => self::SECRETARY, 'valid' => false ), $before );
		// The phones are revoked in the tick's own transaction, so a failure undoes the tick.
		try {
			Territory_Servants::revoke_after_tick_change( $before );
			self::fail( 'Outside the tick\'s transaction it must refuse.' );
		} catch ( LogicException ) {
			self::assertSame( array(), $this->db->writes );
		}
		$this->db->participants['p-secretary']['is_territory_servant'] = 1;
		self::assertTrue( Db::transaction( static fn (): bool => Territory_Servants::revoke_after_tick_change( $before ) ) );
		self::assertCount( 2, $this->db->writes );
		foreach ( $this->db->writes as $write ) {
			// Only the account's own pairings and administrator phones; the publisher's own phones stay.
			self::assertStringContainsString( 'wp_user_id = %d', $write );
			self::assertStringNotContainsString( 'participant_id', $write );
		}
		self::assertSame( 'access.territory_servant_changed', end( $this->db->audits )['action_name'] );
		// Browser sessions are closed after the commit, by the caller.
		self::assertSame( array(), $GLOBALS['clm_test_session_destructions'] );
		Territory_Servants::close_sessions( self::SECRETARY );
		self::assertSame( array( array( 'user_id' => self::SECRETARY, 'method' => 'destroy_all' ) ), $GLOBALS['clm_test_session_destructions'] );

		// A Group Overseer of some groups gains nothing in WordPress: nothing is closed.
		$this->db->writes = array();
		$before           = Territory_Servants::linked_account_state( 'p-overseer' );
		self::assertSame( array( 'userId' => self::OVERSEER, 'valid' => false ), $before );
		$this->db->participants['p-overseer']['is_territory_servant'] = 1;
		self::assertFalse( Db::transaction( static fn (): bool => Territory_Servants::revoke_after_tick_change( $before ) ) );
		self::assertSame( array(), $this->db->writes );

		// The Coordinator and Service Overseer manage territories by role; the tick changes nothing for them.
		self::assertNull( Territory_Servants::linked_account_state( 'p-coordinator' ) );
		// A publisher without a login has nothing to close.
		self::assertNull( Territory_Servants::linked_account_state( 'p-servant' ) );

		// The publisher edit does the same: state under the lock, then in one
		// transaction the write, the tick's audit and the revocation, and the
		// sessions only after the commit.
		$participants = new ReflectionMethod( Participants::class, 'update' );
		$lines        = (array) file( (string) $participants->getFileName() );
		$source       = implode( '', array_slice( $lines, $participants->getStartLine() - 1, $participants->getEndLine() - $participants->getStartLine() + 1 ) );
		$state        = strpos( $source, 'Territory_Servants::linked_account_state( $id )' );
		$transaction  = strpos( $source, 'Db::transaction(' );
		$write        = strpos( $source, 'self::update_row(' );
		$record       = strpos( $source, 'self::record_territory_servant_change(' );
		$audit        = strpos( $source, "'participant.update'" );
		$sessions     = strpos( $source, 'Territory_Servants::close_sessions( $servant_account[\'userId\'] )' );
		foreach ( array( $state, $transaction, $write, $record, $audit, $sessions ) as $position ) {
			self::assertIsInt( $position );
		}
		self::assertTrue( $state < $transaction && $transaction < $write && $write < $record && $record < $audit && $audit < $sessions );
		$record_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		self::assertStringContainsString( "Security::require_audit(\n\t\t\t'participant.territory_servant_changed',", $record_source );
		self::assertStringContainsString( 'return null !== $servant_account && Territory_Servants::revoke_after_tick_change( $servant_account );', $record_source );
	}

	public function test_a_servant_leaving_or_becoming_inactive_disconnects_the_linked_login_as_unticking_does(): void {
		// A ticked Secretary with every group manages territories through the tick.
		$this->db->participants['p-secretary']['is_territory_servant'] = 1;
		$before = Territory_Servants::linked_account_state( 'p-secretary' );
		self::assertSame( array( 'userId' => self::SECRETARY, 'valid' => true ), $before );
		// Made inactive (the tick itself unchanged): the power ends, so the phones go too.
		$this->db->participants['p-secretary']['active'] = 0;
		self::assertTrue( Db::transaction( static fn (): bool => Territory_Servants::revoke_after_tick_change( $before ) ) );
		self::assertCount( 2, $this->db->writes );
		self::assertSame( 'access.territory_servant_changed', end( $this->db->audits )['action_name'] );

		// The publisher edit reads that state for the tick and for leaving, becoming
		// inactive or moving group, and revokes in the same transaction when the
		// tick itself did not change.
		$participants = new ReflectionMethod( Participants::class, 'update' );
		$lines        = (array) file( (string) $participants->getFileName() );
		$source       = implode( '', array_slice( $lines, $participants->getStartLine() - 1, $participants->getEndLine() - $participants->getStartLine() + 1 ) );
		self::assertStringContainsString( "array_flip( array( 'isTerritoryServant', 'active', 'leaveDate', 'groupId' ) )", $source );
		$record = strpos( $source, 'self::record_territory_servant_change(' );
		$revoke = strpos( $source, '$sessions_closed = Territory_Servants::revoke_after_tick_change( $servant_account );' );
		self::assertIsInt( $record );
		self::assertIsInt( $revoke );
		self::assertTrue( $record < $revoke );
	}

	// ---- the tick's own route: the Coordinator and the Service Overseer ---------------

	public function test_the_service_overseer_ticks_and_unticks_through_the_tick_s_own_route(): void {
		$this->useBrowser( self::SERVICE );
		[ $permission, $callback ] = $this->tickRoute();
		self::assertTrue( $permission( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) );

		$response = $callback( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) );
		self::assertInstanceOf( WP_REST_Response::class, $response );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( 'id' => 'p-plain', 'isTerritoryServant' => true ), $this->responseData( $response ) );
		self::assertSame( 1, (int) $this->db->participants['p-plain']['is_territory_servant'] );
		// Only the tick (and the time) is written.
		self::assertSame( array( 'update participant p-plain' ), $this->db->writes );
		$audit = end( $this->db->audits );
		self::assertSame( 'participant.territory_servant_changed', $audit['action_name'] );
		self::assertSame( 'p-plain', $audit['object_id'] );
		self::assertSame( self::SERVICE, $audit['actor_user_id'] );
		self::assertSame( array( 'assigned' => true ), json_decode( (string) $audit['metadata'], true ) );
		// The publisher's phone has the tools at once.
		$this->useParticipantDevice( 'p-plain' );
		self::assertTrue( Mobile::territory_servant_state()['isTerritoryServant'] );

		// Sending the same value again changes and audits nothing.
		$this->useBrowser( self::SERVICE );
		$audits = count( $this->db->audits );
		$this->db->writes = array();
		self::assertSame( array( 'id' => 'p-plain', 'isTerritoryServant' => true ), $this->responseData( $callback( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) ) );
		self::assertSame( array(), $this->db->writes );
		self::assertCount( $audits, $this->db->audits );

		$response = $callback( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => false ) ) );
		self::assertSame( array( 'id' => 'p-plain', 'isTerritoryServant' => false ), $this->responseData( $response ) );
		self::assertSame( 0, (int) $this->db->participants['p-plain']['is_territory_servant'] );
		self::assertSame( array( 'assigned' => false ), json_decode( (string) end( $this->db->audits )['metadata'], true ) );
		$this->useParticipantDevice( 'p-plain' );
		self::assertFalse( Mobile::territory_servant_state()['isTerritoryServant'] );

		// The Coordinator may as well.
		$this->useBrowser( self::COORDINATOR );
		self::assertTrue( $permission( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) );
		self::assertSame( array( 'id' => 'p-plain', 'isTerritoryServant' => true ), $this->responseData( $callback( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) ) );

		// Exactly {isTerritoryServant: bool}.
		$this->useBrowser( self::SERVICE );
		foreach (
			array(
				'an extra field' => array( 'isTerritoryServant' => true, 'firstName' => 'Ann' ),
				'no tick'        => array(),
				'not a boolean'  => array( 'isTerritoryServant' => 'yes' ),
			) as $case => $body
		) {
			$error = $callback( $this->tickRequest( 'p-plain', $body ) );
			self::assertInstanceOf( WP_Error::class, $error, $case );
			self::assertSame( 400, $error->get_error_data()['status'], $case );
		}
		$missing = $callback( $this->tickRequest( 'p-nobody', array( 'isTerritoryServant' => true ) ) );
		self::assertInstanceOf( WP_Error::class, $missing );
		self::assertSame( 'clm_not_found', $missing->get_error_code() );
	}

	public function test_a_secretary_or_a_login_that_is_only_a_territory_servant_cannot_tick(): void {
		[ $permission, $callback ] = $this->tickRoute();
		foreach (
			array(
				'Secretary'                       => static function (): void {},
				'territory servant by the tick'   => function (): void {
					$this->db->participants['p-secretary']['is_territory_servant'] = 1;
				},
			) as $who => $arrange
		) {
			$arrange();
			$this->useBrowser( self::SECRETARY );
			$refused = $permission( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) );
			self::assertInstanceOf( WP_Error::class, $refused, $who );
			self::assertSame( 403, $refused->get_error_data()['status'], $who );
			// The domain checks again under the lock, whatever the route allowed.
			$this->assertRefused( 403, 'forbidden', static fn () => Participants::set_territory_servant( 'p-plain', array( 'isTerritoryServant' => true ) ), $who );
			self::assertSame( 0, (int) $this->db->participants['p-plain']['is_territory_servant'], $who );
		}
		// A Group Overseer too, and a Service Overseer who lost a group.
		$this->useBrowser( self::OVERSEER );
		self::assertInstanceOf( WP_Error::class, $permission( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) );
		$this->db->scopes[ self::SERVICE ] = array( 2 );
		$this->useBrowser( self::SERVICE );
		self::assertInstanceOf( WP_Error::class, $permission( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) ) );
		// Removed between the route's check and the lock: refused under the lock.
		$this->db->scopes[ self::SERVICE ] = array( 1, 2 );
		$this->db->onAccessLock            = static function ( TerritoryServantWpdb $db ): void {
			$db->scopes[ TerritoryServantTest::SERVICE_ID ] = array( 2 );
		};
		$refused = $callback( $this->tickRequest( 'p-plain', array( 'isTerritoryServant' => true ) ) );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 403, $refused->get_error_data()['status'] );
		self::assertSame( 0, (int) $this->db->participants['p-plain']['is_territory_servant'] );
		// Without a browser login (an application password, say), nothing changes.
		$this->db->scopes[ self::SERVICE ]   = array( 1, 2 );
		$GLOBALS['clm_test_session_token'] = '';
		try {
			Participants::set_territory_servant( 'p-plain', array( 'isTerritoryServant' => true ) );
			self::fail( 'A tick needs the browser login.' );
		} catch ( \CLM\OverseerSuite\Domain\Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}
		self::assertSame( 0, (int) $this->db->participants['p-plain']['is_territory_servant'] );
	}

	public function test_the_tick_s_route_disconnects_a_linked_login_whose_power_changes_or_changes_nothing(): void {
		$this->useBrowser( self::SERVICE );
		[ , $callback ] = $this->tickRoute();
		// A revocation that fails undoes the tick; saving again does it all.
		$this->db->failQuery = 'mobile_devices';
		$failed              = $callback( $this->tickRequest( 'p-secretary', array( 'isTerritoryServant' => true ) ) );
		self::assertInstanceOf( WP_Error::class, $failed );
		self::assertSame( 500, $failed->get_error_data()['status'] );
		self::assertSame( 0, (int) $this->db->participants['p-secretary']['is_territory_servant'] );
		self::assertSame( array(), $GLOBALS['clm_test_session_destructions'] );
		$this->db->failQuery = null;
		$this->db->writes    = array();

		$callback( $this->tickRequest( 'p-secretary', array( 'isTerritoryServant' => true ) ) );
		self::assertSame( 1, (int) $this->db->participants['p-secretary']['is_territory_servant'] );
		self::assertSame( 'update participant p-secretary', $this->db->writes[0] );
		self::assertCount( 3, $this->db->writes, 'The tick, then the login\'s pairings and phones.' );
		self::assertSame(
			array( 'participant.territory_servant_changed', 'access.territory_servant_changed' ),
			array_slice( array_column( $this->db->audits, 'action_name' ), -2 )
		);
		self::assertSame( array( array( 'user_id' => self::SECRETARY, 'method' => 'destroy_all' ) ), $GLOBALS['clm_test_session_destructions'] );

		// An audit that cannot be saved undoes the tick too.
		$this->db->failAudit = true;
		$failed              = $callback( $this->tickRequest( 'p-overseer', array( 'isTerritoryServant' => true ) ) );
		self::assertInstanceOf( WP_Error::class, $failed );
		self::assertSame( 0, (int) $this->db->participants['p-overseer']['is_territory_servant'] );
		$this->db->failAudit = false;

		// A Group Overseer's login gains nothing in WordPress: his sessions and phones stay.
		$GLOBALS['clm_test_session_destructions'] = array();
		$this->db->writes                         = array();
		$callback( $this->tickRequest( 'p-overseer', array( 'isTerritoryServant' => true ) ) );
		self::assertSame( array( 'update participant p-overseer' ), $this->db->writes );
		self::assertSame( array(), $GLOBALS['clm_test_session_destructions'] );
		self::assertSame( 'participant.territory_servant_changed', end( $this->db->audits )['action_name'] );
	}

	public function test_both_participant_lists_offer_the_tick_to_whoever_may_choose(): void {
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "await api(`participants/\${encodeURIComponent(row.id)}/territory-servant`, {\n\t\t\t\tmethod: 'PUT', body: JSON.stringify({ isTerritoryServant: next })\n\t\t\t});", $admin );
		self::assertStringContainsString( "if (config.canChooseTerritoryServants !== true) return;", $admin );
		// The read-only list (the Service Overseer's) opens Edit participant; no inline Make/Remove territory servant buttons on rows.
		self::assertStringContainsString( "config.canChooseTerritoryServants === true ? div({ class: 'clm-actions clm-actions-compact' }, [button('Edit', () => editParticipantTerritoryServant(row), true)]) : ''", $admin );
		self::assertStringNotContainsString( 'Make territory servant', $admin );
		self::assertStringNotContainsString( 'Remove territory servant', $admin );
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "Participants::set_territory_servant( (string) \$r['id'], Controller::body( \$r, array( 'isTerritoryServant' ), 1024 ) )", $routes );
		self::assertStringContainsString( "Controller::permission_with( 'clm_access_console', static fn(): bool => Territory_Servants::current_user_can_choose() )", $routes );
	}

	// ---- who is a servant on a phone ---------------------------------------------

	public function test_a_publisher_s_phone_follows_the_tick_on_every_request(): void {
		$this->useParticipantDevice( 'p-plain' );
		self::assertSame( $this->fixture['notServant'], Mobile::territory_servant_state() );
		$this->assertEveryServantRouteIsRefused();

		$this->useParticipantDevice( 'p-servant' );
		$state = Mobile::territory_servant_state();
		self::assertTrue( $state['isTerritoryServant'] );

		// Unticked (or departed), the very next request is refused.
		$this->db->participants['p-servant']['is_territory_servant'] = 0;
		self::assertSame( $this->fixture['notServant'], Mobile::territory_servant_state() );
		$this->assertEveryServantRouteIsRefused();
		$this->db->participants['p-servant']['is_territory_servant'] = 1;
		$this->db->participants['p-servant']['leave_date']           = '2029-12-31';
		self::assertSame( $this->fixture['notServant'], Mobile::territory_servant_state() );
	}

	public function test_the_servant_payload_matches_the_contract_fixture(): void {
		// The fixture's site is in South Africa (Africa/Johannesburg).
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$this->useParticipantDevice( 'p-servant' );
		$state = Mobile::territory_servant_state();
		self::assertSame( $this->fixture['servant'], $state );
		self::assertSame( array_keys( $this->fixture['servant'] ), array_keys( $state ) );
		self::assertSame( array_keys( $this->fixture['servant']['portfolio'] ), array_keys( $state['portfolio'] ) );
		self::assertSame( array_column( $state['portfolio']['cards'], 'territoryId' ), array_column( $state['cardStates'], 'territoryId' ) );
		$audit = end( $this->db->audits );
		self::assertSame( 'mobile.territory_servant.state', $audit['action_name'] );
		self::assertNull( $audit['actor_user_id'] );
		self::assertSame( 'device-p-servant', json_decode( (string) $audit['metadata'], true )['deviceId'] );

		// The portfolio is exactly what GET /territory-cards gives the Coordinator (access "all", every active group).
		self::assertSame( Territory_Map_Cards::mobile_cards( 'all', array( 1, 2 ) ), $state['portfolio']['cards'] );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( 'Territory_Map_Cards::mobile_cards( $context[\'accessMode\'], $context[\'groupIds\'] )', $mobile );

		// The site's time zone as WordPress gives it, for showing request times (UTC) as
		// site dates: a zone name, or a fixed offset for a site set to a UTC offset.
		// Every value passes the clients' strict check (MOBILE-API.md).
		$offset = '/^[+-](0\d|1[0-4]):[0-5]\d$/';
		$name   = '~^[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+)*$~';
		foreach ( array( 'UTC', 'Africa/Johannesburg', 'America/Argentina/Buenos_Aires', 'Etc/GMT+5', '+02:00', '-05:30', '+14:00', '-12:00', '+00:00' ) as $zone ) {
			$GLOBALS['clm_test_timezone'] = $zone;
			$state                        = Mobile::territory_servant_state();
			self::assertSame( $zone, $state['timeZone'], $zone );
			self::assertLessThanOrEqual( 64, strlen( $state['timeZone'] ), $zone );
			self::assertSame( 1, preg_match( $offset, $state['timeZone'] ) + preg_match( $name, $state['timeZone'] ), $zone );
		}
		// A daylight-saving zone is sent by name whatever the date, so each request
		// time is shown with the offset of its own date.
		$GLOBALS['clm_test_timezone'] = 'Europe/London';
		self::assertSame( 'Europe/London', Mobile::territory_servant_state()['timeZone'] );
		$GLOBALS['clm_test_now'] = '2030-07-01 12:00:00';
		self::assertSame( 'Europe/London', Mobile::territory_servant_state()['timeZone'] );
		self::assertStringContainsString( "'timeZone'           => wp_timezone_string(),", $mobile );
		self::assertStringContainsString( "Territory_Map_Cards::mobile_cards( 'all', \$groups )", $mobile );
	}

	public function test_the_coordinator_s_and_a_linked_group_overseer_s_phones_are_servant_phones(): void {
		$this->useAdminDevice( self::COORDINATOR, array( 'schedule:read', 'assignments:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage' ), 'p-coordinator' );
		self::assertTrue( Mobile::device_is_territory_servant( $this->device() ) );
		self::assertTrue( Mobile::territory_servant_state()['isTerritoryServant'] );
		// Without territories:manage (a phone paired before), the Coordinator's own publisher decides.
		$this->useAdminDevice( self::COORDINATOR, array( 'schedule:read', 'assignments:self' ), 'p-coordinator' );
		self::assertFalse( Mobile::device_is_territory_servant( $this->device() ) );

		// A Group Overseer's territory-only phone has no publisher: his account's link decides.
		$territory_only = ( new ReflectionClass( Mobile::class ) )->getConstant( 'GROUP_OVERSEER_DEVICE_SCOPES' );
		$this->useAdminDevice( self::OVERSEER, $territory_only, null );
		self::assertFalse( Mobile::device_is_territory_servant( $this->device() ) );
		$this->db->participants['p-overseer']['is_territory_servant'] = 1;
		self::assertTrue( Mobile::device_is_territory_servant( $this->device() ) );
		$state = Mobile::territory_servant_state();
		self::assertTrue( $state['isTerritoryServant'] );
		// The whole congregation, though his own groups are fewer.
		self::assertCount( 4, $state['portfolio']['cards'] );
		$issued = Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) );
		self::assertSame( 'terr-3', $issued['assignment']['territoryId'] );
	}

	// ---- give out, mark returned, approve, decline ------------------------------------

	public function test_a_servant_gives_out_a_card_to_its_group_or_the_circuit_overseer(): void {
		$this->useParticipantDevice( 'p-servant' );
		$issued = Mobile::territory_servant_issue( 'terr-3', $this->fixture['issueGroupRequest'] );
		self::assertSame( array_keys( $this->fixture['issueResponse'] ), array_keys( $issued ) );
		self::assertSame( array_keys( $this->fixture['issueResponse']['assignment'] ), array_keys( $issued['assignment'] ) );
		$expected = $this->fixture['issueResponse']['assignment'];
		foreach ( array( 'territoryId', 'groupId', 'allocationPurpose', 'territoryNumber', 'territoryLocality', 'assigneeType', 'overseerUserId', 'overseerName', 'serviceYear', 'dateAssigned', 'dateCompleted' ) as $key ) {
			self::assertSame( $expected[ $key ], $issued['assignment'][ $key ], $key );
		}
		$audit = end( $this->db->audits );
		self::assertSame( 'territory.assignment.create', $audit['action_name'] );
		self::assertNull( $audit['actor_user_id'] );
		self::assertSame( 'device-p-servant', json_decode( (string) $audit['metadata'], true )['deviceId'] );

		// The same card again: it is already out.
		$this->assertRefused( 409, 'slot_conflict', fn () => Mobile::territory_servant_issue( 'terr-3', $this->fixture['issueGroupRequest'] ) );

		$this->useParticipantDevice( 'p-servant' );
		unset( $this->db->assignments[ $issued['assignment']['id'] ] );
		$co = Mobile::territory_servant_issue( 'terr-3', $this->fixture['issueCircuitOverseerRequest'] );
		self::assertSame( 'circuit_overseer', $co['assignment']['assigneeType'] );
		self::assertSame( 'Brother Visiting', $co['assignment']['overseerName'] );
		unset( $this->db->assignments[ $co['assignment']['id'] ] );

		// The date defaults to today and gives the service year; September starts a new one.
		$GLOBALS['clm_test_now'] = '2030-09-02 08:00:00';
		$today                   = Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) );
		self::assertSame( '2030-09-02', $today['assignment']['dateAssigned'] );
		self::assertSame( '2031', $today['assignment']['serviceYear'] );
		unset( $this->db->assignments[ $today['assignment']['id'] ] );

		foreach (
			array(
				'a named overseer'  => array( 422, 'overseer_in_wordpress', array( 'assigneeType' => 'overseer' ) ),
				'a future date'     => array( 422, 'invalid_assignment_date', array( 'assigneeType' => 'group', 'dateAssigned' => '2030-09-03' ) ),
				'no name for CO'    => array( 400, 'invalid_request', array( 'assigneeType' => 'circuit_overseer' ) ),
				'an unknown field'  => array( 400, 'invalid_request', array( 'assigneeType' => 'group', 'overseerUserId' => 4 ) ),
			) as $case => [ $status, $code, $body ]
		) {
			$this->assertRefused( $status, $code, fn () => Mobile::territory_servant_issue( 'terr-3', $body ), $case );
		}
		// A card no service group is responsible for cannot be given out.
		$this->assertRefused( 409, 'territory_unassigned', fn () => Mobile::territory_servant_issue( 'terr-4', array( 'assigneeType' => 'group' ) ) );
	}

	public function test_a_servant_marks_any_given_out_card_returned(): void {
		$this->useParticipantDevice( 'p-servant' );
		// Held by the circuit overseer: returned all the same.
		$returned = Mobile::territory_servant_return( 'terr-2', $this->fixture['returnRequest'] );
		self::assertSame( array_keys( $this->fixture['returnResponse']['assignment'] ), array_keys( $returned['assignment'] ) );
		self::assertSame( '2030-01-01', $returned['assignment']['dateCompleted'] );
		self::assertSame( 'asg-2', $returned['assignment']['id'] );
		$audit = end( $this->db->audits );
		self::assertSame( 'territory.assignment.return', $audit['action_name'] );
		self::assertSame( 'device-p-servant', json_decode( (string) $audit['metadata'], true )['deviceId'] );

		$this->assertRefused( 409, 'territory_not_issued', fn () => Mobile::territory_servant_return( 'terr-2', array() ) );
		$this->assertRefused( 409, 'territory_not_issued', fn () => Mobile::territory_servant_return( 'terr-3', array() ) );
		$this->assertRefused( 422, 'invalid_completion_date', fn () => Mobile::territory_servant_return( 'terr-1', array( 'dateCompleted' => '2030-01-02' ) ), 'future' );
		$this->assertRefused( 422, 'invalid_completion_date', fn () => Mobile::territory_servant_return( 'terr-1', array( 'dateCompleted' => '2029-11-01' ) ), 'before it was given out' );
		self::assertNull( $this->db->assignments['asg-1']['date_completed'] );
		// Today by default.
		self::assertSame( '2030-01-01', Mobile::territory_servant_return( 'terr-1', array( 'dateCompleted' => null ) )['assignment']['dateCompleted'] );
	}

	public function test_a_servant_approves_both_kinds_of_request_and_declines(): void {
		$this->addFifthCard();
		$this->useParticipantDevice( 'p-servant' );
		// A request for any card of group 2: the servant chooses a free one.
		$this->assertRefused( 422, 'territory_required', fn () => Mobile::territory_servant_approve( 'req-1', array( 'assigneeType' => 'group' ) ) );
		$this->assertRefused( 409, 'request_group_mismatch', fn () => Mobile::territory_servant_approve( 'req-1', array( 'assigneeType' => 'group', 'territoryId' => 'terr-5' ) ), 'a card of another group' );
		self::assertSame( 'open', $this->db->requests['req-1']['status'] );
		$approved = Mobile::territory_servant_approve( 'req-1', $this->fixture['approveOpenEndedRequest'] );
		self::assertSame( array_keys( $this->fixture['approveResponse']['assignment'] ), array_keys( $approved['assignment'] ) );
		self::assertSame( 'terr-3', $approved['assignment']['territoryId'] );
		self::assertSame( 2, $approved['assignment']['groupId'] );
		self::assertSame( 'approved', $this->db->requests['req-1']['status'] );
		self::assertNull( $this->db->requests['req-1']['resolved_by'], 'A phone without a WordPress account resolves as nobody.' );
		$audits = array_column( $this->db->audits, 'action_name' );
		self::assertContains( 'territory.request.approve', $audits );
		$this->assertRefused( 409, 'request_not_open', fn () => Mobile::territory_servant_approve( 'req-1', $this->fixture['approveOpenEndedRequest'] ) );

		// A request naming a card: that card, or nothing, may be sent.
		$this->db->requests['req-4'] = $this->request( 'req-4', 'terr-5', 1, 'open', '2029-12-31 10:00:00' );
		$this->assertRefused( 422, 'territory_not_allowed', fn () => Mobile::territory_servant_approve( 'req-4', array( 'assigneeType' => 'group', 'territoryId' => 'terr-3' ) ) );
		$named = Mobile::territory_servant_approve( 'req-4', $this->fixture['approveSpecificCardRequest'] );
		self::assertSame( 'terr-5', $named['assignment']['territoryId'] );

		// Decline.
		unset( $this->db->assignments[ $approved['assignment']['id'] ] );
		$declined = Mobile::territory_servant_decline( 'req-2' );
		self::assertSame( array_keys( $this->fixture['declineResponse'] ), array_keys( $declined ) );
		self::assertSame( array_keys( $this->fixture['declineResponse']['request'] ), array_keys( $declined['request'] ) );
		self::assertSame( 'declined', $declined['request']['status'] );
		$audit = end( $this->db->audits );
		self::assertSame( 'territory.request.decline', $audit['action_name'] );
		self::assertSame( 'device-p-servant', json_decode( (string) $audit['metadata'], true )['deviceId'] );
		$this->assertRefused( 409, 'request_not_open', fn () => Mobile::territory_servant_decline( 'req-2' ) );
	}

	public function test_the_device_mode_never_outlives_its_callback(): void {
		$flag = new ReflectionProperty( Territories::class, 'device_servant' );
		try {
			Territories::as_device_servant(
				'device-1',
				static function (): void {
					throw new RuntimeException( 'stop' );
				}
			);
		} catch ( RuntimeException ) {
			// Expected.
		}
		self::assertNull( $flag->getValue() );
		self::assertSame( 'inside', Territories::as_device_servant( 'device-1', static fn (): string => 'inside' ) );
		self::assertNull( $flag->getValue() );
		// Without it, a WordPress account still needs territory management.
		$GLOBALS['clm_test_current_user_id'] = self::OVERSEER;
		$this->assertRefused( 403, 'forbidden', static fn () => Territories::issue_card( 'terr-3', array( 'assigneeType' => 'group' ) ) );
		$this->assertRefused( 403, 'forbidden', static fn () => Territories::return_card( 'terr-1', array() ) );
		$this->assertRefused( 403, 'forbidden', static fn () => Territories::servant_requests() );
		$this->assertRefused( 403, 'forbidden', static fn () => Territories::servant_card_states( array( 'terr-1' ) ) );
	}

	public function test_a_give_out_return_or_decline_whose_audit_fails_is_undone(): void {
		$this->useParticipantDevice( 'p-servant' );
		$this->db->failAudit = true;
		try {
			Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) );
			self::fail( 'A give-out that cannot be audited must fail.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
		}
		self::assertSame( array( 'asg-1', 'asg-2' ), array_keys( $this->db->assignments ), 'The card is not given out.' );
		try {
			Mobile::territory_servant_return( 'terr-1', array( 'dateCompleted' => null ) );
			self::fail( 'A return that cannot be audited must fail.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
		}
		self::assertNull( $this->db->assignments['asg-1']['date_completed'], 'The card is still out.' );
		// An approval was already undone with its audit; it still is.
		try {
			Mobile::territory_servant_approve( 'req-2', array( 'assigneeType' => 'group' ) );
			self::fail( 'An approval that cannot be audited must fail.' );
		} catch ( RuntimeException ) {
			self::assertSame( 'open', $this->db->requests['req-2']['status'] );
			self::assertCount( 2, $this->db->assignments );
		}
		// A decline is undone with its audit too, so no decline is left without its device.
		$this->db->requestReads = array();
		try {
			Mobile::territory_servant_decline( 'req-2' );
			self::fail( 'A decline that cannot be audited must fail.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
		}
		self::assertSame( 'open', $this->db->requests['req-2']['status'] );
		self::assertNull( $this->db->requests['req-2']['resolved_at'] );
		// The request row is locked before it is checked, inside the decline's transaction.
		self::assertSame( 'SELECT * FROM %i WHERE id = %s FOR UPDATE [in transaction]', $this->db->requestReads[0] ?? null );
		// Once the audit can be saved, trying again works.
		$this->db->failAudit = false;
		self::assertSame( 'terr-3', Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) )['assignment']['territoryId'] );
		self::assertSame( '2030-01-01', Mobile::territory_servant_return( 'terr-1', array( 'dateCompleted' => null ) )['assignment']['dateCompleted'] );
		$declined = Mobile::territory_servant_decline( 'req-2' );
		self::assertSame( 'declined', $declined['request']['status'] );
		self::assertSame( 'declined', $this->db->requests['req-2']['status'] );
		$audit = end( $this->db->audits );
		self::assertSame( 'territory.request.decline', $audit['action_name'] );
		self::assertSame( 'device-p-servant', json_decode( (string) $audit['metadata'], true )['deviceId'] );
	}

	public function test_a_servant_write_checks_the_tick_and_the_phone_again_under_the_access_lock(): void {
		$this->useParticipantDevice( 'p-servant' );
		// Unticked while the request waited for the lock.
		$this->db->onAccessLock = static function ( TerritoryServantWpdb $db ): void {
			$db->participants['p-servant']['is_territory_servant'] = 0;
		};
		$this->assertRefused( 403, 'territory_servant_required', static fn () => Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) ) );
		self::assertCount( 2, $this->db->assignments );
		$this->db->participants['p-servant']['is_territory_servant'] = 1;
		// Disconnected meanwhile.
		$this->db->onAccessLock = static function ( TerritoryServantWpdb $db ): void {
			$db->deviceRevoked = true;
		};
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::territory_servant_return( 'terr-1', array() ) );
		self::assertNull( $this->db->assignments['asg-1']['date_completed'] );
		$this->db->deviceRevoked = false;
		$this->db->onAccessLock  = static function ( TerritoryServantWpdb $db ): void {
			$db->participants['p-servant']['leave_date'] = '2029-12-31';
		};
		$this->assertRefused( 403, 'territory_servant_required', static fn () => Mobile::territory_servant_decline( 'req-2' ) );
		self::assertSame( 'open', $this->db->requests['req-2']['status'] );
	}

	public function test_a_return_is_refused_when_the_card_changed_or_its_group_closed_meanwhile(): void {
		$this->useParticipantDevice( 'p-servant' );
		// Returned and given out again by someone else between the read and the lock.
		$this->db->onGroupLock = static function ( TerritoryServantWpdb $db ): void {
			$db->assignments['asg-1']['date_completed'] = '2030-01-01';
			$db->assignments['asg-9']                   = array_merge( $db->assignments['asg-1'], array( 'id' => 'asg-9', 'date_completed' => null ) );
		};
		$this->assertRefused( 409, 'stale_assignment', static fn () => Mobile::territory_servant_return( 'terr-1', array() ) );
		self::assertSame( array(), $this->db->writes, 'Nothing is marked returned.' );
		// The card's group was closed.
		$this->db->groups[1]['active'] = 0;
		$this->assertRefused( 409, 'group_inactive', static fn () => Mobile::territory_servant_return( 'terr-1', array() ) );
		self::assertSame( array(), $this->db->writes );
		self::assertNull( $this->db->assignments['asg-1']['date_completed'] );
	}

	public function test_the_servant_tools_never_get_more_than_500_requests(): void {
		$requests = static fn (): array => Territories::as_device_servant( 'device-p-servant', static fn (): array => Territories::servant_requests() );
		// Answered in the last 30 days: the newest 50.
		for ( $n = 10; $n < 70; $n++ ) {
			$this->db->requests[ 'old-' . $n ] = array_merge( $this->request( 'old-' . $n, 'terr-1', 1, 'approved', '2029-12-10 07:00:00' ), array( 'resolved_at' => '2029-12-' . $n % 20 + 10 . ' 0' . $n % 10 . ':00:00' ) );
		}
		$list = $requests();
		self::assertCount( 52, $list );
		self::assertSame( array( 'req-1', 'req-2' ), array_column( array_slice( $list, 0, 2 ), 'id' ) );
		// Open requests come first; answered ones fill only the room left under 500.
		for ( $n = 0; $n < 496; $n++ ) {
			$this->db->requests[ sprintf( 'open-%03d', $n ) ] = $this->request( sprintf( 'open-%03d', $n ), null, 1, 'open', '2029-12-31 10:00:00' );
		}
		$list = $requests();
		self::assertCount( 500, $list );
		self::assertCount( 498, array_filter( $list, static fn ( array $request ): bool => 'open' === $request['status'] ) );
		$this->db->requests['open-496'] = $this->request( 'open-496', null, 1, 'open', '2029-12-31 10:00:00' );
		$this->db->requests['open-497'] = $this->request( 'open-497', null, 1, 'open', '2029-12-31 10:00:00' );
		$list                           = $requests();
		self::assertCount( 500, $list );
		self::assertSame( array( 'open' ), array_values( array_unique( array_column( $list, 'status' ) ) ) );
		// More than 500 open: refused with a clear error, as the apps expect.
		$this->db->requests['open-498'] = $this->request( 'open-498', null, 1, 'open', '2029-12-31 10:00:00' );
		$this->assertRefused( 413, 'too_many_territory_requests', $requests );
		self::assertSame( array( 'status' => 413, 'code' => 'too_many_territory_requests' ), $this->fixture['errors']['tooManyRequests'] );
		self::assertSame( 500, $this->fixture['limits']['maxRequests'] );
	}

	public function test_a_card_held_by_the_phone_s_own_login_shows_as_yours(): void {
		$this->db->assignments['asg-3'] = array_merge( $this->assignment( 'asg-3', 'terr-3', 2, 'overseer', 'Coordinator', '2029-12-20' ), array( 'overseer_user_id' => (string) self::COORDINATOR ) );
		$this->db->assignments['asg-2'] = array_merge( $this->db->assignments['asg-2'], array( 'assignee_type' => 'overseer', 'overseer_name' => 'Service', 'overseer_user_id' => (string) self::SERVICE ) );
		$this->useAdminDevice( self::COORDINATOR, array( 'schedule:read', 'assignments:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage' ), 'p-coordinator' );
		$holders = array_column( Mobile::territory_servant_state()['cardStates'], 'holder', 'territoryId' );
		self::assertTrue( $holders['terr-3']['isYou'] );
		self::assertFalse( $holders['terr-2']['isYou'] );
		self::assertFalse( $holders['terr-1']['isYou'], 'A group holds it.' );
		// A publisher's phone has no login, so nothing is "yours".
		$this->useParticipantDevice( 'p-servant' );
		$holders = array_column( Mobile::territory_servant_state()['cardStates'], 'holder', 'territoryId' );
		self::assertFalse( $holders['terr-3']['isYou'] );
	}

	public function test_the_service_year_follows_the_congregation_s_start_month_and_old_dates_are_refused(): void {
		$this->useParticipantDevice( 'p-servant' );
		self::assertSame( '2030', Territories::service_year_for_date( '2029-09-01' ) );
		self::assertSame( '2029', Territories::service_year_for_date( '2029-08-31' ) );
		// A congregation counting from January.
		$GLOBALS['clm_test_congregation_profile']['territoryServiceYearStartMonth'] = 1;
		self::assertSame( '2029', Territories::service_year_for_date( '2029-12-31' ) );
		self::assertSame( '2030', Territories::service_year_for_date( '2030-01-01' ) );
		$issued = Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group', 'dateAssigned' => '2029-12-15' ) );
		self::assertSame( '2029', $issued['assignment']['serviceYear'] );
		self::assertSame( 2030, Mobile::territory_servant_state()['currentServiceYear'] );
		unset( $this->db->assignments[ $issued['assignment']['id'] ], $GLOBALS['clm_test_congregation_profile']['territoryServiceYearStartMonth'] );

		// A date in service year 1999 or before (a typo, say) is a date error, not a service-year one.
		foreach ( array( '1999-05-01', '0202-05-01', '1999-08-31' ) as $date ) {
			$this->assertRefused( 422, 'invalid_assignment_date', static fn () => Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group', 'dateAssigned' => $date ) ), $date );
			$this->assertRefused( 422, 'invalid_assignment_date', static fn () => Mobile::territory_servant_approve( 'req-2', array( 'assigneeType' => 'group', 'dateAssigned' => $date ) ), $date );
		}
		self::assertCount( 2, $this->db->assignments );
		self::assertSame( 'open', $this->db->requests['req-2']['status'] );
		// With the September start, 1 September 1999 is in service year 2000.
		self::assertSame( '2000', Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group', 'dateAssigned' => '1999-09-01' ) )['assignment']['serviceYear'] );
		self::assertSame( array( 'status' => 422, 'code' => 'invalid_assignment_date' ), $this->fixture['errors']['badAssignmentDate'] );
	}

	// ---- routes and the S-13 -------------------------------------------------------

	public function test_every_servant_route_reuses_the_existing_scopes(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path = str_replace( '/clm-mobile/v1', '', (string) $route['path'] );
			$path = str_replace( array( '{territoryId}', '{requestId}' ), '(?P<id>[A-Za-z0-9_-]{1,64})', $path );
			self::assertSame(
				1,
				preg_match( '#' . preg_quote( "'" . $path . "',", '#' ) . "\\s*'" . $route['method'] . "',\\s*array\\( 'schedule:read', 'session:self' \\),#", $routes ),
				"$name must use schedule:read or session:self: a new scope would erase older apps' pairings."
			);
		}
		foreach ( array( 'issue' => "'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned'", 'return' => "'dateCompleted'", 'approve' => "'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned', 'territoryId'" ) as $name => $keys ) {
			self::assertSame( $this->fixture['routes'][ $name ]['bodyKeys'], array_map( static fn ( string $key ): string => trim( $key, "' " ), explode( ',', $keys ) ) );
			self::assertStringContainsString( "Controller::body( \$request, array( $keys ), 4096 )", $routes, $name );
		}
		self::assertStringContainsString( "Mobile::territory_servant_record( \$request->get_param( 'serviceYear' ) )", $routes );
		$audit = ( new ReflectionClass( \CLM\OverseerSuite\Audit::class ) )->getConstant( 'ALLOWED_METADATA' );
		self::assertContains( 'deviceId', $audit );
		// Every error the fixture promises is one the server gives, with that status.
		$server = '';
		foreach ( array( 'includes/Mobile.php', 'includes/Domain/Territories.php', 'includes/Territory_Record_Export.php' ) as $file ) {
			$server .= (string) file_get_contents( dirname( __DIR__ ) . '/' . $file );
		}
		foreach ( $this->fixture['errors'] as $name => $error ) {
			self::assertMatchesRegularExpression( '/' . $error['status'] . ", '" . preg_quote( $error['code'], '/' ) . "'/", $server, $name );
		}
	}

	public function test_the_s13_route_measures_then_spends_the_pdf_allowance_and_serves_once_on_its_exact_route(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( 'Territory_Record_Export::record( $service_year, Territory_Record_Export::MAX_PHONE_PAGES )', $mobile );
		self::assertStringContainsString( "'mobile.territory_record.pdf'", $mobile );
		$record = strpos( $mobile, 'public static function territory_servant_record(' );
		self::assertIsInt( $record );
		$servant = strpos( $mobile, 'self::require_territory_servant_device()', $record );
		$measure = strpos( $mobile, 'Territory_Record_Export::record(', $record );
		$budget  = strpos( $mobile, 'self::reserve_rolling_budget( self::report_pdf_request_key( $device_id ), self::REPORT_PDF_LIMIT )', $record );
		$build   = strpos( $mobile, 'Territory_Record_Export::render(', $record );
		$audit   = strpos( $mobile, "'mobile.territory_record.pdf'", $record );
		$serve   = strpos( $mobile, 'return self::pdf_attachment( $export );', $record );
		// A record refused as too long spends no allowance; the allowance still comes before drawing.
		self::assertTrue(
			$servant < $measure && $measure < $budget && $budget < $build && $build < $audit && $audit < $serve,
			'Servant check, length check, allowance, drawing, audit, then the bytes.'
		);
		self::assertSame( 60, Territory_Record_Export::MAX_PHONE_PAGES );

		// A publisher who is not a servant is refused before any allowance is spent.
		$this->useParticipantDevice( 'p-plain' );
		$this->assertRefused( 403, 'territory_servant_required', static fn () => Mobile::territory_servant_record( 2030 ) );
		// A servant gets the S-13 that WordPress exports, held back for the exact route.
		$this->useParticipantDevice( 'p-servant' );
		$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::territory_servant_record( 1999 ) );
		$response = Mobile::territory_servant_record( '2030' );
		self::assertSame( 200, $response->get_status() );
		$pending = ( new ReflectionProperty( Mobile::class, 'binary_response' ) )->getValue();
		self::assertIsString( $pending );
		self::assertStringStartsWith( '%PDF-', $pending );
		$audit = end( $this->db->audits );
		self::assertSame( 'mobile.territory_record.pdf', $audit['action_name'] );
		self::assertNull( $audit['actor_user_id'] );
		$metadata = json_decode( (string) $audit['metadata'], true );
		self::assertSame( 'device-p-servant', $metadata['deviceId'] );
		self::assertSame( 2030, $metadata['year'] );
		$disposition = ( new ReflectionProperty( WP_REST_Response::class, 'headers' ) )->getValue( $response )['Content-Disposition'];
		self::assertSame( 'attachment; filename="' . $this->fixture['recordFileName'] . '"', $disposition );
		self::assertMatchesRegularExpression( '/' . $this->fixture['routes']['record']['fileNamePattern'] . '/', $this->fixture['recordFileName'] );
		// The current service year by default.
		Mobile::territory_servant_record( null );
		self::assertSame( 2030, json_decode( (string) end( $this->db->audits )['metadata'], true )['year'] );

		$binary   = new ReflectionProperty( Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\ns13\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		foreach ( array( '/clm-mobile/v1/territory-servant/record', '/clm-mobile/v1/territory-servant/cards/terr-1/preview' ) as $route ) {
			$binary->setValue( null, $bytes );
			$owner->setValue( null, $response );
			ob_start();
			$served = Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', $route ), null );
			self::assertTrue( $served, $route );
			self::assertSame( $bytes, ob_get_clean(), $route );
			self::assertNull( $binary->getValue() );
		}
		// Never for another route, and only once.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse( Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/territory-servant' ), null ) );
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	public function test_an_s13_too_long_for_a_phone_is_refused_before_it_is_drawn(): void {
		$record = static fn ( array $assignments_per_territory ): array => array(
			'serviceYear' => 2030,
			'territories' => array_map( static fn ( int $count ): array => array( 'assignments' => array_fill( 0, $count, array() ) ), $assignments_per_territory ),
		);
		self::assertSame( 1, Territory_Record_Export::estimated_pages( $record( array() ) ) );
		self::assertSame( 1, Territory_Record_Export::estimated_pages( $record( array_fill( 0, 20, 0 ) ) ) );
		self::assertSame( 2, Territory_Record_Export::estimated_pages( $record( array_fill( 0, 21, 0 ) ) ) );
		// Five assignments take two rows.
		self::assertSame( 2, Territory_Record_Export::estimated_pages( $record( array_fill( 0, 11, 5 ) ) ) );
		self::assertSame( 60, Territory_Record_Export::estimated_pages( $record( array_fill( 0, 1200, 0 ) ) ) );
		self::assertSame( 61, Territory_Record_Export::estimated_pages( $record( array_fill( 0, 1201, 0 ) ) ) );

		$original        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}

			/** @return list<array<string,mixed>> */
			public function get_results( string $query, string $output = 'OBJECT' ): array {
				unset( $output );
				if ( str_contains( $query, 'last_completed' ) ) {
					return array_map(
						static fn ( int $n ): array => array(
							'id'             => 't-' . $n,
							'number'         => (string) $n,
							'locality'       => null,
							'last_completed' => null,
						),
						range( 1, 1201 )
					);
				}
				return array();
			}
		};
		try {
			Territory_Record_Export::build( 2030, Territory_Record_Export::MAX_PHONE_PAGES );
			self::fail( 'A 61-page S-13 must be refused on a phone.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 413, $error->status() );
			self::assertSame( 'record_too_large', $error->error_code() );
			self::assertSame( 'This S-13 is too long for a phone. Download it in WordPress.', $error->getMessage() );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	// ---- helpers ---------------------------------------------------------------

	private function seed(): void {
		$this->db->groups       = array(
			1 => array( 'label' => 'Group 1', 'active' => 1 ),
			2 => array( 'label' => 'Group 2', 'active' => 1 ),
		);
		$this->db->participants = array();
		foreach ( array( 'p-servant' => 2, 'p-plain' => 1, 'p-secretary' => 1, 'p-overseer' => 2, 'p-coordinator' => 1, 'p-service' => 2 ) as $id => $group ) {
			$this->db->participants[ $id ] = array(
				'id'                   => $id,
				'group_id'             => $group,
				'first_name'           => 'Test',
				'last_name'            => $id,
				'active'               => 1,
				'leave_date'           => null,
				'is_territory_servant' => 'p-servant' === $id ? 1 : 0,
			);
		}
		$this->db->links  = array(
			self::COORDINATOR => 'p-coordinator',
			self::SERVICE     => 'p-service',
			self::SECRETARY   => 'p-secretary',
			self::OVERSEER    => 'p-overseer',
		);
		$this->db->scopes = array(
			self::COORDINATOR => array( 1, 2 ),
			self::SERVICE     => array( 1, 2 ),
			self::SECRETARY   => array( 1, 2 ),
			self::OVERSEER    => array( 2 ),
		);
		$GLOBALS['clm_test_users'][ self::COORDINATOR ] = new WP_User( self::COORDINATOR, array( Capabilities::ROLE_COORDINATOR ), $this->exactCaps( Capabilities::ROLE_COORDINATOR ) );
		$GLOBALS['clm_test_users'][ self::SERVICE ]     = new WP_User( self::SERVICE, array( Capabilities::ROLE_SERVICE_OVERSEER ), $this->exactCaps( Capabilities::ROLE_SERVICE_OVERSEER ) );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]   = new WP_User( self::SECRETARY, array( Capabilities::ROLE_SECRETARY ), $this->exactCaps( Capabilities::ROLE_SECRETARY ) );
		$GLOBALS['clm_test_users'][ self::OVERSEER ]    = new WP_User( self::OVERSEER, array( Capabilities::ROLE_GROUP_OVERSEER ), $this->exactCaps( Capabilities::ROLE_GROUP_OVERSEER ) );

		// The fixture's four cards, plus a fifth in group 1.
		$this->db->territories = array();
		foreach (
			array(
				array( 'terr-1', 1, 'Hollybank', 'service_group', 1, '2029-09-01', null, true ),
				array( 'terr-2', 2, 'Westbrook', 'service_group', 2, '2029-09-01', '2030-03-01', false ),
				array( 'terr-3', 3, 'Knoll', 'service_group', 2, null, null, false ),
				array( 'terr-4', 4, 'Greenway', 'unassigned', null, null, null, false ),
			) as [ $id, $number, $locality, $type, $group, $assigned, $estimate, $card ]
		) {
			$this->db->territories[ $id ] = $this->territory( $id, $number, $locality, $type, $group, $assigned, $estimate, $card );
		}
		$this->db->assignments = array(
			'asg-1' => $this->assignment( 'asg-1', 'terr-1', 1, 'group', 'Group 1', '2029-11-02' ),
			'asg-2' => $this->assignment( 'asg-2', 'terr-2', 2, 'circuit_overseer', 'Brother Visiting', '2029-12-15' ),
		);
		$this->db->requests    = array(
			'req-1' => $this->request( 'req-1', null, 2, 'open', '2029-12-30 08:00:00', "Need a card for Saturday\nNorth side please" ),
			'req-2' => $this->request( 'req-2', 'terr-3', 2, 'open', '2029-12-31 09:30:00' ),
			'req-3' => array_merge( $this->request( 'req-3', 'terr-1', 1, 'declined', '2029-12-18 07:00:00' ), array( 'updated_at' => '2029-12-20 10:00:00', 'resolved_at' => '2029-12-20 10:00:00' ) ),
			// Answered more than 30 days ago: no longer shown.
			'req-0' => array_merge( $this->request( 'req-0', 'terr-2', 2, 'approved', '2029-10-01 07:00:00' ), array( 'updated_at' => '2029-11-20 10:00:00', 'resolved_at' => '2029-11-20 10:00:00' ) ),
		);
	}

	/** Add a fifth card, in group 1, once a test needs one beyond the fixture's portfolio. */
	private function addFifthCard(): void {
		$this->db->territories['terr-5'] = $this->territory( 'terr-5', 5, 'Ashwood', 'service_group', 1, null, null, false );
	}

	/** @return array<string,mixed> */
	private function territory( string $id, int $number, string $locality, string $type, ?int $group, ?string $assigned, ?string $estimate, bool $card ): array {
		return array(
			'id'                                   => $id,
			'group_id'                             => null,
			'number'                               => $number,
			'locality'                             => $locality,
			'territory_type'                       => 'Knoll' === $locality ? 'business' : 'house_to_house',
			'status'                               => 'active',
			'is_exception'                         => 0,
			'allocation_type'                      => $type,
			'allocation_group_id'                  => $group,
			'allocation_purpose'                   => 'field_service',
			'allocation_assigned_date'             => $assigned,
			'allocation_estimated_completion_date' => $estimate,
			'has_card'                             => $card,
		);
	}

	/** @return array<string,mixed> */
	private function assignment( string $id, string $territory, int $group, string $type, string $name, string $date ): array {
		return array(
			'id'                 => $id,
			'territory_id'       => $territory,
			'group_id'           => $group,
			'allocation_purpose' => 'field_service',
			'assignee_type'      => $type,
			'overseer_user_id'   => null,
			'overseer_name'      => $name,
			'service_year'       => '2030',
			'date_assigned'      => $date,
			'date_completed'     => null,
			'created_at'         => $date . ' 08:00:00',
			'updated_at'         => $date . ' 08:00:00',
		);
	}

	/** @return array<string,mixed> */
	private function request( string $id, ?string $territory, int $group, string $status, string $created, ?string $note = null ): array {
		return array(
			'id'           => $id,
			'territory_id' => $territory,
			'group_id'     => $group,
			'requested_by' => null,
			'resolved_by'  => null,
			'note'         => $note,
			'status'       => $status,
			'created_at'   => $created,
			'updated_at'   => $created,
			'resolved_at'  => null,
		);
	}

	/** @return array<string,bool> */
	private function exactCaps( string $role ): array {
		$caps = array( $role => true );
		foreach ( Capabilities::all() as $capability ) {
			$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
		}
		return $caps;
	}

	/** Sign a WordPress account in through its browser, over HTTPS. */
	private function useBrowser( int $user_id ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_session_token']   = 'territory-servant-session-' . $user_id;
		Special_Assignments::clear_cache();
	}

	/**
	 * The registered PUT /participants/{id}/territory-servant route.
	 *
	 * @return array{0:callable,1:callable} Its permission check and its (serialized) callback.
	 */
	private function tickRoute(): array {
		$GLOBALS['clm_test_registered_rest_routes'] = array();
		\CLM\OverseerSuite\Rest\Routes::routes();
		foreach ( (array) $GLOBALS['clm_test_registered_rest_routes'] as $route ) {
			$args = (array) ( $route['args'] ?? array() );
			if ( 'clm/v1' === ( $route['namespace'] ?? null ) && '/participants/(?P<id>[A-Za-z0-9_-]{1,64})/territory-servant' === ( $route['route'] ?? null ) && 'PUT' === ( $args['methods'] ?? null ) ) {
				return array( $args['permission_callback'], $args['callback'] );
			}
		}
		self::fail( 'PUT /participants/{id}/territory-servant is not registered.' );
	}

	/** @param array<string,mixed> $body */
	private function tickRequest( string $participant_id, array $body ): WP_REST_Request {
		$request = new WP_REST_Request( 'PUT', '/clm/v1/participants/' . $participant_id . '/territory-servant' );
		$request['id'] = $participant_id;
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) json_encode( (object) $body ) );
		return $request;
	}

	private function responseData( mixed $response ): mixed {
		self::assertInstanceOf( WP_REST_Response::class, $response, $response instanceof WP_Error ? $response->get_error_code() . ': ' . $response->get_error_message() : '' );
		return ( new ReflectionProperty( WP_REST_Response::class, 'data' ) )->getValue( $response );
	}

	private function useParticipantDevice( string $participant_id ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-' . $participant_id,
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
				'participant_id' => $participant_id,
				'wp_user_id'     => null,
			)
		);
	}

	/** @param list<string> $scopes */
	private function useAdminDevice( int $user_id, array $scopes, ?string $participant_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		Special_Assignments::clear_cache();
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-admin-' . $user_id,
				'mode'           => 'admin',
				'scopes'         => implode( ' ', $scopes ),
				'participant_id' => $participant_id,
				'wp_user_id'     => $user_id,
			)
		);
	}

	/** @return array<string,mixed> */
	private function device(): array {
		$device = ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue();
		self::assertIsArray( $device );
		return $device;
	}

	private function assertEveryServantRouteIsRefused(): void {
		$writes = count( $this->db->writes );
		foreach (
			array(
				'card'    => static fn () => Mobile::territory_servant_card( 'terr-1' ),
				'preview' => static fn () => Mobile::territory_servant_card_preview( 'terr-1' ),
				'issue'   => static fn () => Mobile::territory_servant_issue( 'terr-3', array( 'assigneeType' => 'group' ) ),
				'return'  => static fn () => Mobile::territory_servant_return( 'terr-1', array() ),
				'approve' => static fn () => Mobile::territory_servant_approve( 'req-2', array( 'assigneeType' => 'group' ) ),
				'decline' => static fn () => Mobile::territory_servant_decline( 'req-2' ),
				'record'  => static fn () => Mobile::territory_servant_record( null ),
			) as $route => $call
		) {
			$this->assertRefused( 403, 'territory_servant_required', $call, $route );
		}
		self::assertSame( $writes, count( $this->db->writes ) );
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

	/** The tick a newly created publisher is stored with. */
	private function createdTick( array $input ): int {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$data      = $validated->invoke( null, $input + array( 'firstName' => 'New', 'lastName' => 'Publisher', 'gender' => 'F' ), true, array() );
		return (int) $data['is_territory_servant'];
	}
}
