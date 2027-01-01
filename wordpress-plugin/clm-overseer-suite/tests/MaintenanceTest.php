<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Maintenance;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Maintenance_Card_Export;
use PHPUnit\Framework\TestCase;

final class MaintenanceTestWpdb {
	public string $prefix     = 'wp_';
	public string $options    = 'wp_options';
	public string $last_error = '';
	public int $insert_id     = 0;

	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<int,list<int>> */
	public array $userGroups = array();
	/** @var list<array{wp_user_id:int,participant_id:string}> */
	public array $userLinks = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> */
	public array $settings = array();
	/** @var array<string,array<string,mixed>> */
	public array $cards = array();
	/** @var array<string,array<string,mixed>> */
	public array $assignments = array();
	/** @var array<string,array<string,mixed>> */
	public array $requests = array();
	/** @var list<array<string,mixed>> */
	public array $notifications = array();
	/** @var list<array<string,mixed>> */
	public array $audit = array();

	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array<string,mixed>|null */
	private ?array $snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'mt_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => array_values( $args ),
		);
		return $token;
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_test';
		}
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			$like = (string) ( $args[0] ?? '' );
			if ( str_contains( $like, 'clm_notifications' ) ) {
				return 'wp_clm_notifications';
			}
			return null;
		}
		if ( str_contains( $query, 'SELECT setting_key FROM %i WHERE setting_key = %s FOR UPDATE' ) ) {
			$key = (string) $args[1];
			return isset( $this->settings[ $key ] ) ? $key : null;
		}
		if ( str_contains( $query, 'SELECT COUNT(*) FROM %i WHERE congregation_id = %d AND active = 1 FOR UPDATE' ) ) {
			$cid   = (int) $args[1];
			$count = 0;
			foreach ( $this->cards as $card ) {
				if ( (int) ( $card['congregation_id'] ?? 0 ) === $cid && 1 === (int) ( $card['active'] ?? 1 ) ) {
					++$count;
				}
			}
			return (string) $count;
		}
		if ( str_contains( $query, "SELECT COUNT(*) FROM %i WHERE congregation_id = %d AND status IN ('assigned', 'in_progress') FOR UPDATE" ) ) {
			$cid   = (int) $args[1];
			$count = 0;
			foreach ( $this->assignments as $row ) {
				if ( (int) ( $row['congregation_id'] ?? 0 ) === $cid && in_array( (string) ( $row['status'] ?? '' ), array( 'assigned', 'in_progress' ), true ) ) {
					++$count;
				}
			}
			return (string) $count;
		}
		if ( str_contains( $query, 'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1' ) ) {
			$key = (string) $args[1];
			return $this->settings[ $key ]['setting_value'] ?? null;
		}
		if ( str_contains( $query, 'SELECT participant_id FROM %i WHERE wp_user_id = %d LIMIT 1' ) ) {
			$uid = (int) $args[1];
			foreach ( $this->userLinks as $link ) {
				if ( $link['wp_user_id'] === $uid ) {
					return $link['participant_id'];
				}
			}
			return null;
		}
		if ( str_contains( $query, "WHERE main_assignee_id = %s AND status IN ('assigned', 'in_progress') LIMIT 1" ) ) {
			$pid = (string) $args[1];
			foreach ( $this->assignments as $row ) {
				if ( (string) $row['main_assignee_id'] === $pid && in_array( (string) $row['status'], array( 'assigned', 'in_progress' ), true ) ) {
					return (string) $row['id'];
				}
			}
			return null;
		}
		throw new LogicException( 'Unexpected get_var: ' . $query );
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT og.group_id' ) ) {
			$uid = (int) end( $args );
			return array_values(
				array_filter(
					$this->userGroups[ $uid ] ?? array(),
					fn ( int $id ): bool => isset( $this->groups[ $id ] ) && 1 === (int) $this->groups[ $id ]['active'] && null === ( $this->groups[ $id ]['deleted_at'] ?? null )
				)
			);
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id' ) ) {
			$ids = array();
			foreach ( $this->groups as $g ) {
				if ( 1 === (int) $g['active'] && null === ( $g['deleted_at'] ?? null ) && null === ( $g['merged_into_group_id'] ?? null ) ) {
					$ids[] = (string) $g['id'];
				}
			}
			return $ids;
		}
		if ( str_contains( $query, "status IN ('completed', 'recorded', 'cancelled') AND updated_at < %s" ) ) {
			$cutoff = (string) $args[1];
			$out    = array();
			foreach ( $this->assignments as $row ) {
				if ( in_array( (string) $row['status'], array( 'completed', 'recorded', 'cancelled' ), true ) && (string) $row['updated_at'] < $cutoff ) {
					$out[] = (string) $row['id'];
				}
			}
			return $out;
		}
		if ( str_contains( $query, "WHERE main_assignee_id = %s AND status IN ('assigned', 'in_progress')" ) ) {
			$open = array_filter( $this->assignments, static fn ( array $row ): bool => (string) $row['main_assignee_id'] === (string) $args[1] && in_array( (string) $row['status'], array( 'assigned', 'in_progress' ), true ) );
			return array_keys( $open );
		}
		if ( str_contains( $query, 'SELECT wp_user_id FROM %i WHERE participant_id = %s' ) ) {
			$pid = (string) $args[1];
			$out = array();
			foreach ( $this->userLinks as $link ) {
				if ( $link['participant_id'] === $pid ) {
					$out[] = (string) $link['wp_user_id'];
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT p.id FROM %i p' ) ) {
			$ids = array_slice( $args, 2 );
			$out = array();
			foreach ( $this->participants as $p ) {
				if ( in_array( (string) $p['id'], $ids, true ) && 1 === (int) $p['active'] ) {
					$out[] = (string) $p['id'];
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE id IN' ) && str_contains( (string) ( $args[0] ?? '' ), 'participants' ) ) {
			$ids = array_slice( $args, 1 );
			$out = array();
			foreach ( $this->participants as $p ) {
				if ( in_array( (string) $p['id'], $ids, true ) && 1 === (int) $p['active'] ) {
					$out[] = (string) $p['id'];
				}
			}
			return $out;
		}
		throw new LogicException( 'Unexpected get_col: ' . $query );
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = ARRAY_A ): ?array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s LIMIT 1' ) ) {
			return $this->settings[ (string) $args[1] ] ?? null;
		}
		if ( str_contains( $query, 'clm_user_participant_links' ) || ( isset( $args[0] ) && str_ends_with( (string) $args[0], 'user_participant_links' ) ) ) {
			$uid = (int) ( $args[1] ?? 0 );
			foreach ( $this->userLinks as $link ) {
				if ( $link['wp_user_id'] === $uid ) {
					$p = $this->participants[ $link['participant_id'] ] ?? null;
					return array(
						'wp_user_id'     => $uid,
						'participant_id' => $link['participant_id'],
						'first_name'     => $p['first_name'] ?? '',
						'last_name'      => $p['last_name'] ?? '',
						'active'         => $p['active'] ?? 0,
						'leave_date'     => $p['leave_date'] ?? null,
						'group_id'       => $p['group_id'] ?? 1,
						'group_ok'       => 1,
					);
				}
			}
			return null;
		}
		if ( str_contains( $query, 'SELECT p.is_elder, p.is_ministerial_servant' ) ) {
			$pid   = (string) $args[2];
			$today = (string) $args[3];
			$p     = $this->participants[ $pid ] ?? null;
			if ( ! is_array( $p ) || 1 !== (int) $p['active'] ) {
				return null;
			}
			$g = $this->groups[ (int) $p['group_id'] ] ?? null;
			if ( ! is_array( $g ) || 1 !== (int) $g['active'] || null !== ( $g['deleted_at'] ?? null ) ) {
				return null;
			}
			$leave = $p['leave_date'] ?? null;
			if ( is_string( $leave ) && '' !== $leave && $leave < $today ) {
				return null;
			}
			return array(
				'is_elder'               => (int) ( $p['is_elder'] ?? 0 ),
				'is_ministerial_servant' => (int) ( $p['is_ministerial_servant'] ?? 0 ),
			);
		}
		if ( str_contains( $query, 'SELECT * FROM %i WHERE id = %s LIMIT 1' ) ) {
			$table = (string) $args[0];
			$id    = (string) $args[1];
			if ( str_ends_with( $table, 'maintenance_cards' ) ) {
				return $this->cards[ $id ] ?? null;
			}
			if ( str_ends_with( $table, 'maintenance_assignments' ) ) {
				return $this->assignments[ $id ] ?? null;
			}
			if ( str_ends_with( $table, 'maintenance_helper_requests' ) ) {
				return $this->requests[ $id ] ?? null;
			}
		}
		throw new LogicException( 'Unexpected get_row: ' . $query );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = ARRAY_A ): array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND id IN' ) ) {
			$ids = array_slice( $args, 1 );
			$out = array();
			foreach ( $this->participants as $p ) {
				if ( in_array( (string) $p['id'], $ids, true ) && 1 === (int) $p['active'] ) {
					$out[] = array( 'id' => (string) $p['id'] );
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT p.id, p.first_name, p.last_name' ) && str_contains( $query, 'group_ok' ) ) {
			$ids = array_slice( $args, 2 );
			$out = array();
			foreach ( $ids as $id ) {
				$p = $this->participants[ (string) $id ] ?? null;
				if ( ! is_array( $p ) ) {
					continue;
				}
				$g        = $this->groups[ (int) $p['group_id'] ] ?? null;
				$group_ok = is_array( $g ) && 1 === (int) $g['active'] && null === ( $g['deleted_at'] ?? null ) && null === ( $g['merged_into_group_id'] ?? null ) ? 1 : 0;
				$out[]    = array(
					'id'         => $p['id'],
					'first_name' => $p['first_name'],
					'last_name'  => $p['last_name'],
					'active'     => $p['active'],
					'leave_date' => $p['leave_date'],
					'group_ok'   => $group_ok,
				);
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT p.id, p.first_name, p.last_name' ) && str_contains( $query, 'ORDER BY p.last_name ASC' ) ) {
			$today = (string) $args[2];
			$out   = array();
			foreach ( $this->participants as $p ) {
				$g = $this->groups[ (int) $p['group_id'] ] ?? null;
				if ( ! is_array( $g ) || 1 !== (int) $g['active'] || null !== ( $g['deleted_at'] ?? null ) ) {
					continue;
				}
				$leave = $p['leave_date'] ?? null;
				if ( 1 !== (int) $p['active'] || ( is_string( $leave ) && '' !== $leave && $leave < $today ) ) {
					continue;
				}
				$out[] = array(
					'id'         => $p['id'],
					'first_name' => $p['first_name'],
					'last_name'  => $p['last_name'],
				);
			}
			return $out;
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'maintenance_cards' ) ) {
			$active_only = str_contains( $query, 'WHERE active = 1' );
			$out         = array_values(
				array_filter(
					$this->cards,
					static fn ( array $r ): bool => ! $active_only || 1 === (int) $r['active']
				)
			);
			usort(
				$out,
				static fn ( array $a, array $b ): int => ( (int) $b['active'] <=> (int) $a['active'] )
					?: ( (int) $a['sort_order'] <=> (int) $b['sort_order'] )
					?: strcmp( (string) $a['title'], (string) $b['title'] )
			);
			return $out;
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'maintenance_assignments' ) ) {
			if ( str_contains( $query, "status <> 'cancelled' AND (main_assignee_id = %s OR helper_ids_json LIKE %s)" ) ) {
				$pid = (string) $args[1];
				$out = array_values(
					array_filter(
						$this->assignments,
						static fn ( array $r ): bool => 'cancelled' !== $r['status'] && ( (string) $r['main_assignee_id'] === $pid || str_contains( (string) $r['helper_ids_json'], $pid ) )
					)
				);
				return $out;
			}
			if ( str_contains( $query, 'WHERE helper_ids_json LIKE %s OR checklist_state_json LIKE %s' ) ) {
				$needle = trim( (string) $args[1], '%' );
				return array_values(
					array_filter(
						$this->assignments,
						static fn ( array $r ): bool => str_contains( (string) $r['helper_ids_json'], $needle ) || str_contains( (string) $r['checklist_state_json'], $needle )
					)
				);
			}
			return array_values( $this->assignments );
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'maintenance_helper_requests' ) ) {
			if ( str_contains( $query, 'WHERE assignment_id IN' ) ) {
				$ids = array_slice( $args, 1 );
				return array_values(
					array_filter(
						$this->requests,
						static fn ( array $r ): bool => in_array( (string) $r['assignment_id'], $ids, true )
					)
				);
			}
			if ( str_contains( $query, 'WHERE requested_by_participant_id = %s OR requested_participant_ids_json LIKE %s' ) ) {
				$needle = trim( (string) $args[2], '%' );
				return array_values(
					array_filter(
						$this->requests,
						static fn ( array $r ): bool => (string) $r['requested_by_participant_id'] === (string) $args[1] || str_contains( (string) $r['requested_participant_ids_json'], $needle )
					)
				);
			}
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'user_participant_links' ) ) {
			$out = array();
			foreach ( $this->userLinks as $link ) {
				$p = $this->participants[ $link['participant_id'] ] ?? null;
				if ( is_array( $p ) ) {
					$out[] = array(
						'wp_user_id'     => $link['wp_user_id'],
						'participant_id' => $link['participant_id'],
						'first_name'     => $p['first_name'],
						'last_name'      => $p['last_name'],
						'active'         => $p['active'],
						'leave_date'     => $p['leave_date'],
						'group_id'       => $p['group_id'],
						'group_ok'       => 1,
					);
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT setting_key,setting_value,is_encrypted' ) ) {
			$keys = array_slice( $args, 1 );
			$out  = array();
			foreach ( $keys as $key ) {
				$k = (string) $key;
				if ( isset( $this->settings[ $k ] ) ) {
					$out[] = array(
						'setting_key'   => $k,
						'setting_value' => $this->settings[ $k ]['setting_value'],
						'is_encrypted'  => $this->settings[ $k ]['is_encrypted'] ?? 0,
					);
				}
			}
			return $out;
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'notifications' ) ) {
			return array();
		}
		throw new LogicException( 'Unexpected get_results: ' . $query );
	}

	public function query( string $token ): int {
		if ( 'START TRANSACTION' === $token ) {
			$this->snapshot = array(
				'cards'         => $this->cards,
				'assignments'   => $this->assignments,
				'requests'      => $this->requests,
				'settings'      => $this->settings,
				'notifications' => $this->notifications,
				'audit'         => $this->audit,
			);
			return 0;
		}
		if ( 'COMMIT' === $token ) {
			$this->snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $token ) {
			if ( null !== $this->snapshot ) {
				$this->cards         = $this->snapshot['cards'];
				$this->assignments   = $this->snapshot['assignments'];
				$this->requests      = $this->snapshot['requests'];
				$this->settings      = $this->snapshot['settings'];
				$this->notifications = $this->snapshot['notifications'];
				$this->audit         = $this->snapshot['audit'];
			}
			$this->snapshot = null;
			return 0;
		}
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'INSERT INTO %i (setting_key, setting_value, is_encrypted' ) ) {
			$key                    = (string) $args[1];
			$this->settings[ $key ] = array(
				'setting_key'   => $key,
				'setting_value' => (string) $args[2],
				'is_encrypted'  => str_contains( $query, ', 1, %s,' ) ? 1 : 0,
			);
			return 1;
		}
		if ( str_contains( $query, 'UPDATE %i SET handled_by_participant_id = NULL WHERE handled_by_participant_id = %s' ) ) {
			$pid = (string) $args[1];
			foreach ( $this->requests as &$r ) {
				if ( ( $r['handled_by_participant_id'] ?? null ) === $pid ) {
					$r['handled_by_participant_id'] = null;
				}
			}
			return 1;
		}
		if ( str_contains( $query, "UPDATE %i SET main_assignee_id = '' WHERE main_assignee_id = %s" ) ) {
			$pid = (string) $args[1];
			foreach ( $this->assignments as &$a ) {
				if ( ( $a['main_assignee_id'] ?? '' ) === $pid ) {
					$a['main_assignee_id'] = '';
				}
			}
			return 1;
		}
		foreach ( array( 'completed_by_participant_id', 'recorded_by_participant_id', 'created_by_participant_id' ) as $col ) {
			if ( str_contains( $query, "SET {$col} = NULL WHERE {$col} = %s" ) ) {
				$pid = (string) $args[1];
				foreach ( $this->assignments as &$a ) {
					if ( ( $a[ $col ] ?? null ) === $pid ) {
						$a[ $col ] = null;
					}
				}
				return 1;
			}
		}
		throw new LogicException( 'Unexpected query: ' . $query );
	}

	/** @param array<string,mixed> $data @param array<int,string> $format */
	public function insert( string $table, array $data, array $format = array() ): int {
		unset( $format );
		if ( str_ends_with( $table, 'maintenance_cards' ) ) {
			$this->cards[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'maintenance_assignments' ) ) {
			$this->assignments[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'maintenance_helper_requests' ) ) {
			$this->requests[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audit[] = $data;
			return 1;
		}
		throw new LogicException( 'Unexpected insert: ' . $table );
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where ): int {
		$id = (string) ( $where['id'] ?? '' );
		if ( str_ends_with( $table, 'maintenance_cards' ) && isset( $this->cards[ $id ] ) ) {
			$this->cards[ $id ] = array_merge( $this->cards[ $id ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'maintenance_assignments' ) && isset( $this->assignments[ $id ] ) ) {
			$this->assignments[ $id ] = array_merge( $this->assignments[ $id ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'maintenance_helper_requests' ) && isset( $this->requests[ $id ] ) ) {
			$this->requests[ $id ] = array_merge( $this->requests[ $id ], $data );
			return 1;
		}
		return 0;
	}

	/** @param array<string,mixed> $where @param array<int,string> $format */
	public function delete( string $table, array $where, array $format = array() ): int {
		unset( $format );
		$count = 0;
		if ( str_ends_with( $table, 'maintenance_helper_requests' ) ) {
			foreach ( $this->requests as $id => $row ) {
				$match = true;
				foreach ( $where as $k => $v ) {
					if ( ( $row[ $k ] ?? null ) !== $v ) {
						$match = false;
						break;
					}
				}
				if ( $match ) {
					unset( $this->requests[ $id ] );
					++$count;
				}
			}
			return $count;
		}
		if ( str_ends_with( $table, 'maintenance_assignments' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( isset( $this->assignments[ $id ] ) ) {
				unset( $this->assignments[ $id ] );
				return 1;
			}
			return 0;
		}
		return 0;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $token ): array {
		$entry = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		return array( $entry['query'], $entry['args'] );
	}
}

final class MaintenanceTest extends TestCase {
	private const COORDINATOR      = 701;
	private const SECRETARY        = 702;
	private const SERVICE_OVERSEER = 703;
	private const GROUP_OVERSEER   = 704;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MaintenanceTestWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb               = $GLOBALS['wpdb'];
		$this->originalNow                = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers              = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_now']          = '2026-12-10 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;

		$this->db               = new MaintenanceTestWpdb();
		$this->db->groups       = array(
			1 => array( 'id' => 1, 'label' => 'Group 1', 'display_order' => 1, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null ),
			2 => array( 'id' => 2, 'label' => 'Group 2', 'display_order' => 2, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null ),
		);
		$this->db->userGroups   = array(
			self::COORDINATOR      => array( 1, 2 ),
			self::SECRETARY        => array( 1, 2 ),
			self::SERVICE_OVERSEER => array( 1, 2 ),
			self::GROUP_OVERSEER   => array( 1 ),
		);
		$this->db->participants = array(
			'p-khc'      => array( 'id' => 'p-khc', 'first_name' => 'Casey', 'last_name' => 'Example', 'group_id' => 1, 'active' => 1, 'leave_date' => null, 'is_elder' => 0, 'is_ministerial_servant' => 1 ),
			'p-asst'     => array( 'id' => 'p-asst', 'first_name' => 'Jordan', 'last_name' => 'Example', 'group_id' => 1, 'active' => 1, 'leave_date' => null, 'is_elder' => 0, 'is_ministerial_servant' => 0 ),
			'p-elder'    => array( 'id' => 'p-elder', 'first_name' => 'Dana', 'last_name' => 'Example', 'group_id' => 1, 'active' => 1, 'leave_date' => null, 'is_elder' => 1, 'is_ministerial_servant' => 0 ),
			'p-pub'      => array( 'id' => 'p-pub', 'first_name' => 'Alex', 'last_name' => 'Example', 'group_id' => 2, 'active' => 1, 'leave_date' => null, 'is_elder' => 0, 'is_ministerial_servant' => 0 ),
			'p-helper'   => array( 'id' => 'p-helper', 'first_name' => 'Robin', 'last_name' => 'Example', 'group_id' => 2, 'active' => 1, 'leave_date' => null, 'is_elder' => 0, 'is_ministerial_servant' => 0 ),
			'p-inactive' => array( 'id' => 'p-inactive', 'first_name' => 'Gone', 'last_name' => 'Member', 'group_id' => 1, 'active' => 0, 'leave_date' => null, 'is_elder' => 0, 'is_ministerial_servant' => 0 ),
			'p-departed' => array( 'id' => 'p-departed', 'first_name' => 'Left', 'last_name' => 'Early', 'group_id' => 1, 'active' => 1, 'leave_date' => '2026-11-01', 'is_elder' => 0, 'is_ministerial_servant' => 0 ),
		);
		$this->db->userLinks    = array(
			array( 'wp_user_id' => self::GROUP_OVERSEER, 'participant_id' => 'p-khc' ),
		);

		$GLOBALS['wpdb']                                     = $this->db;
		$GLOBALS['clm_test_users'][ self::COORDINATOR ]      = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]        = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$GLOBALS['clm_test_users'][ self::SERVICE_OVERSEER ] = $this->account( self::SERVICE_OVERSEER, Capabilities::ROLE_SERVICE_OVERSEER );
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ]   = $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->signIn( self::COORDINATOR );

		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-maintenance-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		Congregation_Profile::reset();
	}

	public function test_contract_fixture_matches_plugin_constants(): void {
		self::assertSame( '1.0.95', Installer::SCHEMA_VERSION );
		self::assertContains( $this->fixture['inbox']['category'], Notifications::CATEGORIES );
		foreach ( $this->fixture['inbox']['kinds'] as $kind ) {
			self::assertContains( $kind, Notifications::KINDS );
		}
		$expected_categories = array_map(
			static fn ( string $key, string $label ): array => array(
				'key'   => $key,
				'label' => $label,
			),
			array_keys( Maintenance::CATEGORIES ),
			array_values( Maintenance::CATEGORIES )
		);
		self::assertSame( $expected_categories, $this->fixture['overview']['categories'] );
	}

	public function test_contacts_appointment_and_live_khc_authorization(): void {
		// Coordinator appoints KHC + Assistant.
		$saved = Maintenance::save_contacts(
			array(
				'khcId'       => 'p-khc',
				'assistantId' => 'p-asst',
			)
		);
		self::assertSame( 'p-khc', $saved['khcId'] );
		self::assertTrue( $saved['khcActive'] );
		self::assertSame( 'p-asst', $saved['assistantId'] );
		self::assertTrue( $saved['assistantActive'] );

		// Secretary can also update contacts.
		$this->signIn( self::SECRETARY );
		$updated = Maintenance::save_contacts(
			array(
				'khcId'       => 'p-khc',
				'assistantId' => 'p-asst',
			)
		);
		self::assertSame( 'Casey Example', $updated['khcName'] );

		// Service Overseer and Group Overseer (even linked to KHC) cannot choose contacts.
		$this->signIn( self::SERVICE_OVERSEER );
		$this->assertDomainError( 403, static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => null ) ) );
		$this->signIn( self::GROUP_OVERSEER );
		$this->assertDomainError( 403, static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => null ) ) );

		// Linked KHC CAN manage in WordPress, and participant-mode mobile KHC/Assistant manage with NO WP login.
		self::assertTrue( Maintenance::current_user_can_manage_wp() );
		$mobile_asst = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-asst', 'wp_user_id' => 0 ) );
		self::assertTrue( $mobile_asst['isManager'] );

		// Same publisher, inactive, and departed are rejected.
		$this->signIn( self::COORDINATOR );
		$this->assertDomainError( 422, static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => 'p-khc' ) ) );
		$this->assertDomainError( 422, static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-inactive', 'assistantId' => null ) ) );
		$this->assertDomainError( 422, static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-departed', 'assistantId' => null ) ) );

		// Live revocation when publisher becomes inactive.
		$this->db->participants['p-asst']['active'] = 0;
		$revoked                                    = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-asst', 'wp_user_id' => 0 ) );
		self::assertFalse( $revoked['isManager'] );
	}

	public function test_a_new_site_starts_with_an_empty_plan(): void {
		$console = Maintenance::console( 2026 );
		self::assertSame( array(), $console['cards'] );
		self::assertSame( array(), $console['dueCards'] );
		self::assertSame( array(), $this->db->cards, 'Opening Maintenance writes nothing.' );
		Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => null ) );
		self::assertSame( array(), Maintenance::mobile_overview( array( 'mode' => 'participant', 'participant_id' => 'p-khc', 'wp_user_id' => 0 ) )['cards'] );
		self::assertSame( array(), $this->db->cards );
		self::assertSame( 0, Maintenance::send_due_reminders() );
		self::assertStringContainsString( 'There are no task cards in the plan yet.', Maintenance_Card_Export::yearly_schedule_html( Maintenance::yearly_schedule( 2026, Maintenance::wp_actor() ) ) );
	}

	public function test_due_cards_have_the_fields_of_the_contract(): void {
		Maintenance::save_card( array( 'title' => 'Garden tap check', 'code' => 'EX-01', 'scheduledMonths' => array( 12 ) ), null, Maintenance::wp_actor() );
		$due = Maintenance::console( 2026 )['dueCards'];
		self::assertSame( array_keys( $this->fixture['overview']['dueCards'][0] ), array_keys( $due[0] ) );
		self::assertSame( array( false, '2026-12' ), array( $due[0]['overdue'], $due[0]['dueMonth'] ) );
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ) . (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertSame( 2, substr_count( $routes, "'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/skip-month'" ) );
		self::assertSame( 2, substr_count( $routes, "array( 'month', 'rowVersion' )" ) );
		self::assertSame( array( 'month', 'rowVersion' ), array_keys( $this->fixture['skipMonth']['body'] ) );
		self::assertSame( array_keys( $due[0] ), array_keys( $this->fixture['dueCardSomebodyHas'] ) );
		self::assertSame( 2, substr_count( $routes, 'array( \'' . implode( "', '", array_keys( $this->fixture['complete']['body'] ) ) . '\' )' ) );
		self::assertSame( 2, preg_match_all( "/cancel(?:_maintenance)?_assignment\\([^;]*?optional_body\\( \\$\\w+, array\\( 'rowVersion' \\), 1024 \\)/", $routes ) );
		self::assertSame( array( 'rowVersion' ), array_keys( $this->fixture['cancel']['body'] ) );
	}

	public function test_an_imported_card_answers_as_the_contract_says(): void {
		$import = $this->fixture['importCards'];
		$card   = $import['body']['cards'][0];
		$answer = Maintenance::import_cards_batch( array( 'cards' => array( array( 'sourcePdfBase64' => 'bm8=' ) + $card ) ), Maintenance::wp_actor() );
		self::assertSame( array_keys( $import['answer'] ), array_keys( $answer ) );
		self::assertSame( array_keys( $import['answer']['results'][0] ), array_keys( $answer['results'][0] ) );
		self::assertStringStartsWith( '“Example window check” was saved without its PDF: ', (string) $answer['pdfNotice'] );
		try {
			Maintenance::import_cards_batch( $import['body'], Maintenance::wp_actor() );
			self::fail( 'The code is taken.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( $import['conflict'], array( 'status' => $error->status(), 'code' => $error->error_code(), 'message' => $error->getMessage() ) );
		}
	}

	public function test_card_changes_and_batch_import_matching(): void {
		$actor = Maintenance::wp_actor();
		$gate  = Maintenance::save_card( array( 'title' => 'Example gate check', 'code' => 'EX-02' ), null, $actor );
		$tap   = Maintenance::save_card( array( 'title' => 'Garden taps & hoses', 'scheduledMonths' => array( 4, 10 ) ), null, $actor );

		// Update with valid rowVersion, reject stale version with 409.
		$edited = Maintenance::save_card( array( 'title' => 'Example gate check', 'code' => 'EX-02', 'rowVersion' => $gate['rowVersion'] ), $gate['id'], $actor );
		self::assertSame( 2, $edited['rowVersion'] );
		$this->assertDomainError( 409, static fn () => Maintenance::save_card( array( 'title' => 'Old', 'rowVersion' => 1 ), $gate['id'], $actor ) );

		// Batch import matches existing card by spaced code and normalized title.
		$batch = Maintenance::import_cards_batch(
			array(
				'cards' => array(
					array( 'title' => 'Example gate check, new', 'code' => 'E X - 0 2', 'reminders' => array( 'Made-up reminder.' ), 'checklist' => array() ),
					array( 'title' => 'Garden Tap and Hose', 'code' => '', 'reminders' => array(), 'checklist' => array() ),
				),
			),
			$actor
		);
		self::assertSame( array( 0, 2, 0 ), array( $batch['created'], $batch['updated'], $batch['pdfsStored'] ) );
		self::assertSame( array( $gate['id'], $tap['id'] ), array_column( $batch['results'], 'cardId' ) );

		// Archive and restore.
		self::assertFalse( Maintenance::set_card_active( $gate['id'], false, $actor )['active'] );
		self::assertTrue( Maintenance::set_card_active( $gate['id'], true, $actor )['active'] );
	}

	public function test_collaborative_checklist_completion_and_helper_privacy(): void {
		Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => 'p-asst' ) );
		$manager = Maintenance::wp_actor();
		$card    = Maintenance::save_card(
			array(
				'title'           => 'Example gate check',
				'code'            => 'EX-02',
				'category'        => 'civil',
				'frequencyMonths' => 12,
				'scheduledMonths' => array( 12 ),
				'isHighRisk'      => true,
				'reminders'       => array( 'Made-up reminder.' ),
				'checklist'       => array(
					array(
						'heading' => 'EXAMPLE SECTION',
						'items'   => array(
							array( 'id' => 's1-i1', 'text' => 'Open and close the example gate.' ),
							array( 'id' => 's1-i2', 'text' => 'Write down whether the example gate squeaks.' ),
						),
						'notes'   => array(),
					),
				),
			),
			null,
			$manager
		);

		$asg = Maintenance::create_assignment(
			array(
				'cardId'         => $card['id'],
				'mainAssigneeId' => 'p-pub',
				'helperIds'      => array( 'p-helper' ),
				'dueDate'        => '2026-12-31',
			),
			$manager
		);

		$main   = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-pub', 'wp_user_id' => 0 ) );
		$helper = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-helper', 'wp_user_id' => 0 ) );
		$other  = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-elder', 'wp_user_id' => 0 ) );

		// Outsider cannot tick.
		$this->assertDomainError( 403, static fn () => Maintenance::update_checklist_item( $asg['id'], array( 'itemId' => 's1-i1', 'status' => 'done' ), $other ) );

		// Main and helper tick different items without overwriting each other.
		$t1 = Maintenance::update_checklist_item( $asg['id'], array( 'itemId' => 's1-i1', 'status' => 'done' ), $main );
		self::assertSame( 1, $t1['progressTicked'] );
		$t2 = Maintenance::update_checklist_item( $asg['id'], array( 'itemId' => 's1-i2', 'status' => 'na' ), $helper );
		self::assertSame( 2, $t2['progressTicked'] );
		self::assertSame( 'in_progress', $t2['status'] );

		// Regular publisher main assignee gets 403 on /candidates AND requestedParticipantIds, succeeds with plain text.
		$this->assertDomainError( 403, static fn () => Maintenance::candidates( $main, $asg['id'] ) );
		$this->assertDomainError(
			403,
			static fn () => Maintenance::create_helper_request(
				$asg['id'],
				array(
					'requestedParticipantIds' => array( 'p-elder' ),
					'note'                    => 'Need help',
				),
				$main
			)
		);
		$req_ok = Maintenance::create_helper_request(
			$asg['id'],
			array(
				'requestedParticipantIds' => array(),
				'note'                    => 'Please add one more person to hold the gate.',
			),
			$main
		);
		self::assertCount( 1, $req_ok['helperRequests'] );

		// Helper cannot submit completion (403).
		$this->assertDomainError(
			403,
			static fn () => Maintenance::submit_completion(
				$asg['id'],
				array( 'completedDate' => '2026-12-09', 'repairNotes' => 'Loose hinge' ),
				$helper
			)
		);

		// Main assignee submits completion and rendered HTML contains stdClass ticks, high-risk badge, and repair notes.
		$done = Maintenance::submit_completion(
			$asg['id'],
			array(
				'completedDate'   => '2026-12-09',
				'durationMinutes' => 90,
				'volunteerCount'  => 2,
				'repairNotes'     => 'Put in a new hinge pin.',
			),
			$main
		);
		self::assertSame( 'completed', $done['status'] );
		$html = Maintenance_Card_Export::assignment_html( $done );
		self::assertStringContainsString( '&#10003;', $html );
		self::assertStringContainsString( 'High risk: take extra care with this task.', $html );
		self::assertStringContainsString( 'Put in a new hinge pin.', $html );

		// Manager marks recorded in the portal.
		$recorded = Maintenance::mark_recorded( $asg['id'], $manager );
		self::assertSame( 'recorded', $recorded['status'] );

		// Elder main assignee gets name-only candidates and can request named helpers.
		$asg_elder = Maintenance::create_assignment(
			array(
				'cardId'         => $card['id'],
				'mainAssigneeId' => 'p-elder',
				'helperIds'      => array(),
			),
			$manager
		);
		$elder = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-elder', 'wp_user_id' => 0 ) );
		$cands = Maintenance::candidates( $elder, $asg_elder['id'] )['candidates'];
		self::assertNotEmpty( $cands );
		self::assertSame( array( 'participantId', 'displayName' ), array_keys( $cands[0] ) );

		$with_req = Maintenance::create_helper_request(
			$asg_elder['id'],
			array(
				'requestedParticipantIds' => array( 'p-helper' ),
				'note'                    => 'Please add Robin.',
			),
			$elder
		);
		$req_id = $with_req['helperRequests'][0]['id'];
		$approved = Maintenance::handle_helper_request( $req_id, array( 'decision' => 'approve' ), $manager );
		self::assertSame( array( 'p-helper' ), array_column( $approved['helpers'], 'participantId' ) );

		// Yearly schedule HTML renders stdClass monthStates properly.
		$schedule = Maintenance::yearly_schedule( 2026, $manager );
		$sched_html = Maintenance_Card_Export::yearly_schedule_html( $schedule );
		self::assertStringContainsString( '&#10003;', $sched_html );
	}

	public function test_due_reminders_retention_and_participant_deletion(): void {
		Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => 'p-asst' ) );
		$manager = Maintenance::wp_actor();
		$card    = Maintenance::save_card(
			array(
				'title'           => 'Monthly Check',
				'code'            => '',
				'category'        => 'general',
				'frequencyMonths' => 1,
				'scheduledMonths' => array( 12 ),
				'checklist'       => array(),
			),
			null,
			$manager
		);

		self::assertSame( 1, Maintenance::send_due_reminders() );
		self::assertCount( 2, $this->db->notifications );
		self::assertSame( 'maintenance_due', $this->db->notifications[0]['kind'] );
		self::assertSame( 0, Maintenance::send_due_reminders() );

		// Retention removes recorded/cancelled assignments older than 18 months.
		$old = Maintenance::create_assignment( array( 'cardId' => $card['id'], 'mainAssigneeId' => 'p-pub', 'helperIds' => array( 'p-helper' ) ), $manager );
		$this->db->assignments[ $old['id'] ]['status']     = 'recorded';
		$this->db->assignments[ $old['id'] ]['updated_at'] = '2024-01-01 00:00:00';
		self::assertSame( 1, Maintenance::purge_retention() );
		self::assertArrayNotHasKey( $old['id'], $this->db->assignments );

		// Participant deletion clears KHC contact and scrubs assignment references.
		$active = Maintenance::create_assignment( array( 'cardId' => $card['id'], 'mainAssigneeId' => 'p-khc', 'helperIds' => array( 'p-helper' ) ), $manager );
		Maintenance::delete_for_participant( 'p-khc' );
		self::assertNull( Maintenance::contacts()['khcId'] );
		self::assertSame( '', $this->db->assignments[ $active['id'] ]['main_assignee_id'] );
		Maintenance::delete_for_participant( 'p-helper' );
		self::assertSame( '[]', $this->db->assignments[ $active['id'] ]['helper_ids_json'] );
	}

	public function test_shared_hall_other_congregation_cards_assignments_pdf_and_removal_guard(): void {
		$original_profile                         = $GLOBALS['clm_test_congregation_profile'] ?? null;
		$has_original                             = array_key_exists( 'clm_test_congregation_profile', $GLOBALS );
		$GLOBALS['clm_test_congregation_profile'] = array(
			'hallCongregations' => array(
				array( 'id' => 1, 'name' => 'Example East' ),
				array( 'id' => 2, 'name' => 'Example West' ),
			),
		);
		$this->db->settings['hallCongregations']  = array(
			'setting_key'   => 'hallCongregations',
			'setting_value' => '[{"id":1,"name":"Example East"},{"id":2,"name":"Example West"}]',
			'is_encrypted'  => 0,
		);
		Congregation_Profile::reset();
		try {
			Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => 'p-asst' ) );
			$manager = Maintenance::wp_actor();

			// Invalid congregationId is rejected.
			$this->assertDomainError(
				400,
				static fn () => Maintenance::save_card(
					array(
						'title'          => 'Bad Cong Card',
						'category'       => 'general',
						'congregationId' => 99,
					),
					null,
					$manager
				)
			);

			// Card assigned to Example East is excluded from dueCards and monthly Inbox reminders.
			$other_card = Maintenance::save_card(
				array(
					'title'           => 'Example frame dusting',
					'code'            => 'EX-03',
					'category'        => 'building',
					'frequencyMonths' => 12,
					'scheduledMonths' => array( 12 ),
					'congregationId'  => 1,
					'checklist'       => array(
						array(
							'heading' => 'EXAMPLE FRAME',
							'items'   => array( array( 'id' => 's1-i1', 'text' => 'Dust the example frame.' ) ),
							'notes'   => array(),
						),
					),
				),
				null,
				$manager
			);
			self::assertSame( 1, $other_card['congregationId'] );
			self::assertSame( 'Example East', $other_card['congregationName'] );

			$local_card = Maintenance::save_card(
				array(
					'title'           => 'Garden tap check',
					'code'            => 'EX-01',
					'category'        => 'building',
					'frequencyMonths' => 6,
					'scheduledMonths' => array( 12 ),
					'checklist'       => array(),
				),
				null,
				$manager
			);

			$console = Maintenance::console( 2026 );
			self::assertSame(
				array(
					array( 'id' => 1, 'name' => 'Example East' ),
					array( 'id' => 2, 'name' => 'Example West' ),
				),
				$console['congregations']
			);
			self::assertSame( array( $local_card['id'] ), array_column( $console['dueCards'], 'cardId' ) );
			self::assertSame( 1, Maintenance::send_due_reminders() );

			// Yearly schedule PDF and data display Example East under Assigned To.
			$schedule = Maintenance::yearly_schedule( 2026, $manager );
			$building = current( array_filter( $schedule['categories'], static fn ( array $g ): bool => 'building' === $g['key'] ) );
			$frame_row = current( array_filter( $building['cards'], static fn ( array $c ): bool => $c['cardId'] === $other_card['id'] ) );
			self::assertIsArray( $frame_row );
			self::assertSame( 1, $frame_row['congregationId'] );
			self::assertSame( 'Example East', $frame_row['currentAssigneeName'] );
			$sched_html = Maintenance_Card_Export::yearly_schedule_html( $schedule );
			self::assertStringContainsString( 'Example East (other congregation)', $sched_html );

			// Direct assignment to Example West skips local publisher requirement and sends no local assignment notice.
			$before_notifs = count( $this->db->notifications );
			$asg           = Maintenance::create_assignment(
				array(
					'cardId'         => $local_card['id'],
					'congregationId' => 2,
					'scheduledMonth' => '2026-12',
				),
				$manager
			);
			self::assertSame( 2, $asg['congregationId'] );
			self::assertSame( 'Example West', $asg['congregationName'] );
			self::assertSame( '', $asg['mainAssigneeId'] );
			self::assertSame( 'Example West', $asg['mainAssigneeName'] );
			self::assertFalse( $asg['canRequestHelp'] );
			self::assertCount( $before_notifs, $this->db->notifications );

			$pdf_html = Maintenance_Card_Export::assignment_html( $asg );
			self::assertStringContainsString( 'Example West (other congregation)', $pdf_html );

			// Helper request refused on other-congregation assignment.
			$pub = Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => 'p-pub', 'wp_user_id' => 0 ) );
			$this->assertDomainError(
				403,
				static fn () => Maintenance::create_helper_request( $asg['id'], array( 'note' => 'Need help' ), $pub )
			);

			// Settings removal guard blocks removing East (active card) and West (open assignment).
			$this->assertDomainError(
				409,
				static fn () => Maintenance::assert_congregations_removable( array( array( 'id' => 2, 'name' => 'Example West' ) ) )
			);
			$this->assertDomainError(
				409,
				static fn () => Maintenance::assert_congregations_removable( array( array( 'id' => 1, 'name' => 'Example East' ) ) )
			);

			// Switching the assignment back to a local publisher clears congregationId and allows removing West.
			$switched = Maintenance::update_assignment(
				$asg['id'],
				array(
					'congregationId' => null,
					'mainAssigneeId' => 'p-pub',
					'helperIds'      => array( 'p-helper' ),
					'rowVersion'     => $asg['rowVersion'],
				),
				$manager
			);
			self::assertNull( $switched['congregationId'] );
			self::assertSame( 'p-pub', $switched['mainAssigneeId'] );
			Maintenance::assert_congregations_removable( array( array( 'id' => 1, 'name' => 'Example East' ) ) );
		} finally {
			if ( $has_original ) {
				$GLOBALS['clm_test_congregation_profile'] = $original_profile;
			} else {
				unset( $GLOBALS['clm_test_congregation_profile'] );
			}
			Congregation_Profile::reset();
		}
	}

	/** @param callable(): mixed $fn */
	private function assertDomainError( int $status, callable $fn ): void {
		try {
			$fn();
			self::fail( "Expected Domain_Error with status {$status}" );
		} catch ( Domain_Error $error ) {
			self::assertSame( $status, $error->status() );
		}
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array( $role => true );
		foreach ( Capabilities::all() as $cap ) {
			$caps[ $cap ] = in_array( $cap, Capabilities::role_defaults( $role ), true );
		}
		return new WP_User( $id, array( $role ), $caps );
	}
}
