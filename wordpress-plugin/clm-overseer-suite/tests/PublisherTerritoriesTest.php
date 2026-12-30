<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestRouteHarness.php';

/**
 * In-memory wpdb double for publisher territory checkout, self-return, and due reminders.
 */
final class PublisherTerritoriesWpdb {
	/**
	 * The card's type, only for a statement that reads it: one that forgets the column fails here
	 * as it would on a site, instead of showing every card as house-to-house.
	 *
	 * @return array<string,string>
	 */
	private function type_column( string $sql, array $territory ): array {
		return str_contains( $sql, 't.territory_type' ) ? array( 'territory_type' => (string) $territory['territory_type'] ) : array();
	}

	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	public bool $refuse_notifications = false;
	public int $fail_notification_insert_on_call = 0;
	private int $notification_insert_calls = 0;
	/**
	 * Runs just before a card's claim UPDATE is applied, with the column, the
	 * card and the stamp the claiming run writes: another run can step in here.
	 *
	 * @var (\Closure(string, string, string): void)|null
	 */
	public ?\Closure $before_claim = null;
	/** @var (\Closure(): void)|null Runs just before a notification INSERT is applied. */
	public ?\Closure $before_notification_insert = null;
	/** @var list<string> */
	public array $queries = array();

	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> */
	public array $territories = array();
	/** @var array<string,array<string,mixed>> */
	public array $assignments = array();
	/** @var array<string,array<string,mixed>> */
	public array $requests = array();
	/** @var array<string,array<string,mixed>> */
	public array $map_cards = array();
	/** @var array<string,array<string,mixed>> */
	public array $notifications = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<array<string,mixed>> */
	public array $push_queue = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'pub_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array{query:string,args:list<mixed>,resolved:string} */
	private function statement( string $token ): array {
		$stmt = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$index    = 0;
		$args     = $stmt['args'];
		$resolved = (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i'    => (string) $value,
					'%d'    => (string) (int) $value,
					default => "'" . (string) $value . "'",
				};
			},
			$stmt['query']
		);
		return array(
			'query'    => $stmt['query'],
			'args'     => $args,
			'resolved' => $resolved,
		);
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $query ): mixed {
		$stmt            = $this->statement( $query );
		$sql             = $stmt['resolved'];
		$args            = $stmt['args'];
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
			return $args[0] ?? 'wp_clm_notifications';
		}
		if ( str_contains( $sql, 'SELECT DATABASE()' ) ) {
			return 'clm_test';
		}
		if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		if ( str_contains( $sql, 'FROM wp_clm_groups' ) && str_contains( $sql, 'FOR UPDATE' ) ) {
			$gid = (int) ( $args[1] ?? 0 );
			return isset( $this->groups[ $gid ] ) && 1 === (int) ( $this->groups[ $gid ]['active'] ?? 0 ) ? $gid : null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_assignments' ) && str_contains( $sql, 'assignee_type =' ) ) {
			foreach ( $this->assignments as $row ) {
				if ( 'publisher' === ( $row['assignee_type'] ?? '' ) ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_assignments' ) && str_contains( $sql, 'date_completed IS NULL' ) ) {
			$tid = (string) ( $args[1] ?? '' );
			foreach ( $this->assignments as $row ) {
				if ( $row['territory_id'] === $tid && null === $row['date_completed'] ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'SELECT COUNT(*)' ) && str_contains( $sql, 'clm_territory_requests' ) ) {
			return count( $this->requests );
		}
		if ( str_contains( $sql, 'SELECT COUNT(*)' ) && str_contains( $sql, 'clm_notifications' ) ) {
			$pid = (string) ( $args[0] ?? '' );
			return count(
				array_filter(
					$this->notifications,
					static fn( array $row ): bool => $row['recipient_participant_id'] === $pid && null === $row['read_at']
				)
			);
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$stmt            = $this->statement( $query );
		$sql             = $stmt['resolved'];
		$args            = $stmt['args'];
		$this->queries[] = $sql;

		if ( str_contains( $sql, 'FROM wp_clm_groups' ) ) {
			$id  = (int) ( $args[1] ?? $args[0] ?? 0 );
			$row = $this->groups[ $id ] ?? null;
			return is_array( $row ) && 1 === (int) ( $row['active'] ?? 1 ) && null === ( $row['deleted_at'] ?? null ) ? $row : null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_participants' ) ) {
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) && isset( $this->participants[ $arg ] ) ) {
					$row = $this->participants[ $arg ];
					if ( str_contains( $sql, 'active = 1' ) && 1 !== (int) ( $row['active'] ?? 0 ) ) {
						return null;
					}
					return $row;
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territories' ) ) {
			$id = (string) ( $args[1] ?? $args[0] ?? '' );
			return $this->territories[ $id ] ?? null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_assignments' ) ) {
			if ( str_contains( $sql, 'participant_id =' ) && str_contains( $sql, 'date_completed IS NULL' ) ) {
				foreach ( $this->assignments as $row ) {
					if (
						in_array( $row['territory_id'], $args, true )
						&& in_array( $row['participant_id'] ?? null, $args, true )
						&& null === $row['date_completed']
						&& 'publisher' === ( $row['assignee_type'] ?? '' )
					) {
						$t = $this->territories[ $row['territory_id'] ] ?? array();
						return array_merge(
							$row,
							array(
								'assignment_id'       => $row['id'],
								'territory_number'    => $t['number'] ?? 0,
								'territory_locality'  => $t['locality'] ?? null,
								'allocation_group_id' => $t['allocation_group_id'] ?? 1,
								'allocation_type'     => $t['allocation_type'] ?? 'service_group',
								'allocation_purpose'  => $t['allocation_purpose'] ?? 'field_service',
							)
						);
					}
				}
				return null;
			}
			if ( str_contains( $sql, 'date_completed IS NULL' ) ) {
				foreach ( $this->assignments as $row ) {
					if ( $row['territory_id'] === (string) ( $args[1] ?? '' ) && null === $row['date_completed'] ) {
						return $row;
					}
				}
				return null;
			}
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) && isset( $this->assignments[ $arg ] ) ) {
					$row = $this->assignments[ $arg ];
					$t   = $this->territories[ $row['territory_id'] ] ?? array();
					return array_merge(
						$row,
						array(
							'territory_number'   => $t['number'] ?? 0,
							'territory_locality' => $t['locality'] ?? null,
							'allocation_group_id' => $t['allocation_group_id'] ?? 1,
							'allocation_type'    => $t['allocation_type'] ?? 'service_group',
							'allocation_purpose' => $t['allocation_purpose'] ?? 'field_service',
						) + $this->type_column( $sql, $t )
					);
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_map_cards' ) ) {
			$id = (string) ( $args[1] ?? $args[0] ?? '' );
			return $this->map_cards[ $id ] ?? null;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_requests' ) ) {
			$id = (string) ( $args[1] ?? $args[0] ?? '' );
			return $this->requests[ $id ] ?? null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		unset( $output );
		$stmt            = $this->statement( $query );
		$sql             = $stmt['resolved'];
		$args            = $stmt['args'];
		$this->queries[] = $sql;

		if ( str_contains( $sql, 'FROM wp_clm_participants' ) && str_contains( $sql, 'is_territory_servant = 1' ) ) {
			return array_values(
				array_filter(
					$this->participants,
					static fn( array $p ): bool => 1 === (int) ( $p['is_territory_servant'] ?? 0 )
						&& 1 === (int) ( $p['active'] ?? 0 )
						&& null === ( $p['deleted_at'] ?? null )
				)
			);
		}
		if ( str_contains( $sql, 'FROM wp_clm_participants' ) ) {
			$wanted = array_values( array_filter( $args, fn( mixed $arg ): bool => is_string( $arg ) && isset( $this->participants[ $arg ] ) ) );
			return array_values(
				array_filter(
					$this->participants,
					static fn( array $p ): bool => 1 === (int) ( $p['active'] ?? 0 )
						&& null === ( $p['deleted_at'] ?? null )
						&& ( array() === $wanted || in_array( (string) $p['id'], $wanted, true ) )
				)
			);
		}
		if ( str_contains( $sql, 'a.holder_left_notice_sent_at IS NULL' ) ) {
			$today = (string) ( $args[3] ?? '' );
			$rows  = array();
			foreach ( $this->assignments as $a ) {
				if (
					'publisher' !== ( $a['assignee_type'] ?? '' )
					|| null !== $a['date_completed']
					|| null !== ( $a['holder_left_notice_sent_at'] ?? null )
					|| $this->is_current_holder( (string) ( $a['participant_id'] ?? '' ), $today )
				) {
					continue;
				}
				$t      = $this->territories[ $a['territory_id'] ];
				$rows[] = array(
					'id'                 => $a['id'],
					'participant_id'     => $a['participant_id'],
					'date_assigned'      => $a['date_assigned'],
					'overseer_name'      => $a['overseer_name'],
					'territory_number'   => $t['number'],
					'territory_locality' => $t['locality'],
				);
			}
			return $rows;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_assignments a' ) && str_contains( $sql, 'INNER JOIN wp_clm_territories t' ) ) {
			$rows = array();
			if ( str_contains( $sql, 'a.participant_id =' ) && ! str_contains( $sql, 'reminder_120d_sent_at' ) ) {
				$pid = '';
				foreach ( $args as $arg ) {
					if ( is_string( $arg ) && isset( $this->participants[ $arg ] ) ) {
						$pid = $arg;
						break;
					}
				}
				foreach ( $this->assignments as $a ) {
					if (
						'publisher' !== ( $a['assignee_type'] ?? '' )
						|| ( $a['participant_id'] ?? null ) !== $pid
						|| null !== $a['date_completed']
					) {
						continue;
					}
					$t = $this->territories[ $a['territory_id'] ] ?? null;
					if ( ! is_array( $t ) || 'active' !== ( $t['status'] ?? 'active' ) ) {
						continue;
					}
					$mc     = $this->map_cards[ $a['territory_id'] ] ?? null;
					$rows[] = array(
						'assignment_id'       => $a['id'],
						'territory_id'        => $t['id'],
						'number'              => $t['number'],
						'locality'            => $t['locality'],
						'group_id'            => $t['group_id'],
						'group_label'         => $this->groups[ (int) $t['group_id'] ]['label'] ?? 'Group 1',
						'allocation_purpose'  => $t['allocation_purpose'] ?? 'regular',
						'date_assigned'       => $a['date_assigned'],
						'card_present'        => is_array( $mc ) ? 1 : 0,
					) + $this->type_column( $sql, $t );
				}
				return $rows;
			}
			// Due personal reminder scan.
			$cutoff_120 = (string) ( $args[5] ?? '' );
			$cutoff_90  = (string) ( $args[6] ?? '' );
			foreach ( $this->assignments as $a ) {
				if (
					'publisher' !== ( $a['assignee_type'] ?? '' )
					|| null === ( $a['participant_id'] ?? null )
					|| null !== $a['date_completed']
				) {
					continue;
				}
				$assigned = (string) ( $a['date_assigned'] ?? '' );
				$is_120   = '' !== $cutoff_120 && $assigned <= $cutoff_120 && null === ( $a['reminder_120d_sent_at'] ?? null );
				$is_90    = '' !== $cutoff_90 && $assigned <= $cutoff_90 && $assigned > $cutoff_120 && null === ( $a['reminder_90d_sent_at'] ?? null );
				if ( ! $is_120 && ! $is_90 ) {
					continue;
				}
				$t = $this->territories[ $a['territory_id'] ] ?? null;
				$p = $this->participants[ (string) $a['participant_id'] ] ?? null;
				if ( ! is_array( $t ) || 1 !== (int) ( $t['active'] ?? 1 ) || ! is_array( $p ) || ! $this->is_current_holder( (string) $a['participant_id'], current_datetime()->format( 'Y-m-d' ) ) ) {
					continue;
				}
				$rows[] = array(
					'id'                    => $a['id'],
					'territory_id'          => $t['id'],
					'territory_number'      => $t['number'],
					'territory_locality'    => $t['name'],
					'participant_id'        => $a['participant_id'],
					'overseer_name'         => $a['overseer_name'] ?? $p['name'],
					'date_assigned'         => $a['date_assigned'],
					'reminder_90d_sent_at'  => $a['reminder_90d_sent_at'] ?? null,
					'reminder_120d_sent_at' => $a['reminder_120d_sent_at'] ?? null,
				);
			}
			return $rows;
		}
		if ( str_contains( $sql, 't.allocation_group_id group_id' ) || str_contains( $sql, 'active_allocation_group_id' ) ) {
			$rows = array();
			foreach ( $this->territories as $t ) {
				$held = null;
				foreach ( $this->assignments as $a ) {
					if ( $a['territory_id'] === $t['id'] && null === $a['date_completed'] ) {
						$held = $a;
					}
				}
				$rows[] = array(
					'territory_id'               => $t['id'],
					'territory_number'           => $t['number'],
					'territory_locality'         => $t['locality'],
					'group_id'                   => 1,
					'allocation_type'            => $t['allocation_type'],
					'allocation_group_id'        => 1,
					'active_allocation_group_id' => 1,
					'assignment_id'              => $held['id'] ?? null,
					'assignee_type'              => $held['assignee_type'] ?? null,
					'overseer_user_id'           => null,
					'overseer_name'              => $held['overseer_name'] ?? null,
					'date_assigned'              => $held['date_assigned'] ?? null,
					'open_requests'              => 0,
				) + $this->type_column( $sql, $t );
			}
			return $rows;
		}
		if ( str_contains( $sql, 'FROM wp_clm_territories t' ) && str_contains( $sql, 'allocation_group_label' ) ) {
			return array_values(
				array_map(
					fn( array $t ): array => array(
						'territory_id'                         => $t['id'],
						'static_group_id'                      => 1,
						'number'                               => $t['number'],
						'locality'                             => $t['locality'],
						'allocation_type'                      => $t['allocation_type'],
						'allocation_group_id'                  => 1,
						'allocation_purpose'                   => $t['allocation_purpose'],
						'allocation_assigned_date'             => null,
						'allocation_estimated_completion_date' => null,
						'allocation_group_label'               => 'Group 1',
						'card_group_id'                        => null,
					) + $this->type_column( $sql, $t ),
					$this->territories
				)
			);
		}
		if ( str_contains( $sql, 'FROM wp_clm_territory_requests' ) ) {
			$pid = str_contains( $sql, 'r.participant_id =' ) ? (string) ( $args[2] ?? '' ) : '';
			$out = array();
			foreach ( $this->requests as $r ) {
				if ( str_contains( $sql, 'r.participant_id IS NULL' ) && null !== ( $r['participant_id'] ?? null ) ) {
					continue;
				}
				if ( '' !== $pid && ( $r['participant_id'] ?? null ) !== $pid ) {
					continue;
				}
				$g     = $this->groups[ (int) $r['group_id'] ] ?? array( 'label' => 'Group ' . $r['group_id'] );
				$t     = null !== ( $r['territory_id'] ?? null ) ? ( $this->territories[ $r['territory_id'] ] ?? null ) : null;
				$out[] = array_merge(
					$r,
					array(
						'group_label'      => $g['label'] ?? null,
						'territory_number' => is_array( $t ) ? $t['number'] : null,
						'territory_name'   => is_array( $t ) ? $t['name'] : null,
					) + ( is_array( $t ) ? $this->type_column( $sql, $t ) : array() )
				);
			}
			return $out;
		}
		return array();
	}

	/** @return list<mixed> */
	public function get_col( string $query ): array {
		$stmt            = $this->statement( $query );
		$sql             = $stmt['resolved'];
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'clm_overseer_groups' ) ) {
			return array( 1 );
		}
		if ( str_contains( $sql, 'is_territory_servant = 1' ) ) {
			$ids = array();
			foreach ( $this->participants as $p ) {
				if ( 1 === (int) ( $p['is_territory_servant'] ?? 0 ) && 1 === (int) ( $p['active'] ?? 0 ) && null === ( $p['deleted_at'] ?? null ) ) {
					$ids[] = (string) $p['id'];
				}
			}
			return $ids;
		}
		return array();
	}

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		$this->queries[] = 'INSERT INTO ' . $table;
		if ( str_contains( $table, 'clm_territory_assignments' ) ) {
			$this->assignments[ (string) $data['id'] ] = array_merge(
				array(
					'date_completed'        => null,
					'reminder_90d_sent_at'  => null,
					'reminder_120d_sent_at' => null,
				),
				$data
			);
			return 1;
		}
		if ( str_contains( $table, 'clm_territory_requests' ) ) {
			$this->requests[ (string) $data['id'] ] = array_merge(
				array(
					'resolved_at'      => null,
					'resolved_by_name' => null,
					'decision_note'    => null,
				),
				$data
			);
			return 1;
		}
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			if ( $this->refuse_notifications ) {
				return false;
			}
			$this->notifications[] = array_merge(
				array( 'read_at' => null ),
				$data
			);
			return 1;
		}
		if ( str_contains( $table, 'clm_audit_log' ) ) {
			$this->audits[] = $data;
			return 1;
		}
		if ( str_contains( $table, 'clm_web_push_queue' ) ) {
			$this->push_queue[] = $data;
			return 1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $format
	 * @param list<string>|null   $where_format
	 */
	public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
		unset( $format, $where_format );
		$this->queries[] = 'UPDATE ' . $table;
		if ( str_contains( $table, 'clm_territory_requests' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			$this->requests[ $id ] = array_merge( $this->requests[ $id ], $data );
			return 1;
		}
		if ( str_contains( $table, 'clm_territory_assignments' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( isset( $this->assignments[ $id ] ) ) {
				$this->assignments[ $id ] = array_merge( $this->assignments[ $id ], $data );
				return 1;
			}
			return 0;
		}
		return 1;
	}

	private function is_current_holder( string $id, string $today ): bool {
		$p = $this->participants[ $id ] ?? null;
		return is_array( $p ) && 1 === (int) ( $p['active'] ?? 0 ) && ( null === ( $p['leave_date'] ?? null ) || $p['leave_date'] >= $today );
	}

	public function query( string $query ): int|bool {
		$stmt            = $this->statement( $query );
		$sql             = $stmt['query'];
		$args            = $stmt['args'];
		$this->queries[] = $stmt['resolved'];
		if ( str_contains( $sql, 'INSERT INTO %i (id, recipient_participant_id, kind, category, subject_participant_id, occurrence_date, payload_encrypted, created_at, read_at) VALUES ' ) ) {
			++$this->notification_insert_calls;
			if ( null !== $this->before_notification_insert ) {
				( $this->before_notification_insert )();
			}
			if ( $this->refuse_notifications ) {
				return false;
			}
			if ( $this->fail_notification_insert_on_call > 0 && $this->notification_insert_calls === $this->fail_notification_insert_on_call ) {
				return false;
			}
			$row_args = array_slice( $args, 1 );
			$inserted = 0;
			foreach ( array_chunk( $row_args, 8 ) as $chunk ) {
				if ( 8 !== count( $chunk ) ) {
					continue;
				}
				$this->notifications[] = array(
					'id'                       => (string) $chunk[0],
					'recipient_participant_id' => (string) $chunk[1],
					'kind'                     => (string) $chunk[2],
					'category'                 => (string) $chunk[3],
					'subject_participant_id'   => (string) $chunk[4],
					'occurrence_date'          => (string) $chunk[5],
					'payload_encrypted'        => (string) $chunk[6],
					'created_at'               => (string) $chunk[7],
					'read_at'                  => null,
				);
				++$inserted;
			}
			return $inserted;
		}
		if ( str_contains( $sql, 'SET s.inbox_pending = 1' ) ) {
			$this->push_queue[] = array(
				'participant_ids' => array_map( 'strval', array_slice( $args, 3 ) ),
			);
			return 1;
		}
		if ( str_contains( $sql, 'SET a.holder_left_notice_sent_at = NULL' ) ) {
			foreach ( $this->assignments as $id => $a ) {
				if ( null === $a['date_completed'] && $this->is_current_holder( (string) ( $a['participant_id'] ?? '' ), (string) $args[2] ) ) {
					$this->assignments[ $id ]['holder_left_notice_sent_at'] = null;
				}
			}
			return 1;
		}
		if ( str_contains( $sql, 'UPDATE %i SET %i = NULL WHERE id IN (' ) && str_contains( $sql, 'AND %i = %s' ) ) {
			$count   = count( $args );
			$col     = (string) ( $args[1] ?? '' );
			$ts      = (string) ( $args[ $count - 1 ] ?? '' );
			$ids     = array_map( 'strval', array_slice( $args, 2, $count - 4 ) );
			$changed = 0;
			foreach ( $ids as $id ) {
				if ( isset( $this->assignments[ $id ] ) && ( $this->assignments[ $id ][ $col ] ?? null ) === $ts ) {
					$this->assignments[ $id ][ $col ] = null;
					++$changed;
				}
			}
			return $changed;
		}
		if ( str_contains( $sql, 'SET holder_left_notice_sent_at = %s' ) ) {
			if ( null !== ( $this->assignments[ (string) $args[2] ]['holder_left_notice_sent_at'] ?? null ) ) {
				return 0;
			}
			$this->assignments[ (string) $args[2] ]['holder_left_notice_sent_at'] = $args[1];
			return 1;
		}
		if ( str_contains( $sql, 'SET holder_left_notice_sent_at = NULL' ) ) {
			$this->assignments[ (string) $args[1] ]['holder_left_notice_sent_at'] = null;
			return 1;
		}
		if ( 'UPDATE %i SET %i = NULL WHERE id = %s' === $sql ) {
			$this->assignments[ (string) $args[2] ][ (string) $args[1] ] = null;
			return 1;
		}
		if ( str_contains( $sql, 'START TRANSACTION' ) || str_contains( $sql, 'COMMIT' ) || str_contains( $sql, 'ROLLBACK' ) ) {
			return true;
		}
		if ( str_contains( $sql, 'UPDATE %i SET %i = %s WHERE id = %s AND date_completed IS NULL AND %i IS NULL' ) ) {
			$col = (string) ( $args[1] ?? '' );
			$ts  = (string) ( $args[2] ?? '' );
			$id  = (string) ( $args[3] ?? '' );
			if ( null !== $this->before_claim ) {
				( $this->before_claim )( $col, $id, $ts );
			}
			if (
				isset( $this->assignments[ $id ] )
				&& null === ( $this->assignments[ $id ]['date_completed'] ?? null )
				&& null === ( $this->assignments[ $id ][ $col ] ?? null )
			) {
				$this->assignments[ $id ][ $col ] = $ts;
				return 1;
			}
			return 0;
		}
		return 1;
	}
}

final class PublisherTerritoriesTest extends TestCase {
	private PublisherTerritoriesWpdb $db;
	private mixed $previousWpdb;
	private mixed $previousNow;
	private mixed $previousTimezone;

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb     = $GLOBALS['wpdb'] ?? null;
		$this->previousNow      = $GLOBALS['clm_test_now'] ?? null;
		$this->previousTimezone = $GLOBALS['clm_test_timezone'] ?? null;
		// Midday: reminders and notices about cards are only sent in the daytime.
		$GLOBALS['clm_test_now']      = '2030-01-01 12:00:00';
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$this->db           = new PublisherTerritoriesWpdb();
		$GLOBALS['wpdb']    = $this->db;
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_cron_spawns']     = 0;
		$GLOBALS['clm_test_current_user_id'] = 42;
		$GLOBALS['clm_test_users'][42]       = new WP_User( 42, array( 'clm_coordinator' ), array( Capabilities::MANAGE_TERRITORIES => true ) );
		$GLOBALS['clm_test_user_can_overrides'][42][ Capabilities::MANAGE_TERRITORIES ] = true;

		$this->db->groups = array(
			1 => array( 'id' => 1, 'label' => 'Group 1', 'active' => 1, 'deleted_at' => null ),
		);
		$this->db->participants = array(
			'p-pub1' => array(
				'id'                   => 'p-pub1',
				'name'                 => 'Sam Publisher',
				'first_name'           => 'Sam',
				'last_name'            => 'Publisher',
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'is_territory_servant' => 0,
			),
			'p-pub2' => array(
				'id'                   => 'p-pub2',
				'name'                 => 'Other Publisher',
				'first_name'           => 'Other',
				'last_name'            => 'Publisher',
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'is_territory_servant' => 0,
			),
			'p-inactive' => array(
				'id'                   => 'p-inactive',
				'name'                 => 'Former Publisher',
				'first_name'           => 'Former',
				'last_name'            => 'Publisher',
				'group_id'             => 1,
				'active'               => 0,
				'deleted_at'           => null,
				'is_territory_servant' => 0,
			),
			'p-servant' => array(
				'id'                   => 'p-servant',
				'name'                 => 'Tom Servant',
				'first_name'           => 'Tom',
				'last_name'            => 'Servant',
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'is_territory_servant' => 1,
			),
		);
		$this->db->territories = array(
			'terr-1' => array(
				'id'                  => 'terr-1',
				'number'              => 10,
				'name'                => 'Oak Ridge',
				'locality'            => 'Oak Ridge',
				'territory_type'      => 'house_to_house',
				'type'                => 'residential',
				'area'                => 'North',
				'group_id'            => 1,
				'allocation_group_id' => 1,
				'allocation_type'     => 'service_group',
				'allocation_purpose'  => 'field_service',
				'status'              => 'active',
				'is_exception'        => 0,
				'active'              => 1,
				'notes'               => 'PRIVATE OFFICE NOTE - DO NOT EXPOSE',
				'boundary_geojson'    => '{"type":"Polygon","coordinates":[[[0,0],[1,1]]]}',
				'created_at'          => '2029-01-01 00:00:00',
				'updated_at'          => '2029-01-01 00:00:00',
			),
		);
		$this->db->map_cards = array(
			'terr-1' => array(
				'territory_id'      => 'terr-1',
				'updated_at'        => '2029-12-01 08:00:00',
				'highlighted_roads' => '["Oak Street","Pine Avenue"]',
				'roads_json'        => '["Oak Street","Pine Avenue"]',
			),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previousWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_users'][42], $GLOBALS['clm_test_user_can_overrides'][42] );
		foreach ( array( 'clm_test_now' => $this->previousNow, 'clm_test_timezone' => $this->previousTimezone ) as $name => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $name ] );
			} else {
				$GLOBALS[ $name ] = $value;
			}
		}
		parent::tearDown();
	}

	public function test_schema_and_constants_support_publisher_assignments_and_reminders(): void {
		self::assertSame( '1.0.93', Installer::SCHEMA_VERSION );
		$ref = new ReflectionClass( Territories::class );
		self::assertContains( 'publisher', (array) $ref->getConstant( 'ASSIGNEE_TYPES' ) );
		self::assertContains( 'publisher', (array) $ref->getConstant( 'SERVANT_ASSIGNEE_TYPES' ) );
		self::assertContains( 'territory_due_soon', Notifications::KINDS );
		self::assertContains( 'territory_overdue', Notifications::KINDS );
		self::assertContains( 'territory', Notifications::CATEGORIES );

		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( 'reminder_90d_sent_at', $installer );
		self::assertStringContainsString( 'reminder_120d_sent_at', $installer );
		self::assertStringContainsString( 'holder_left_notice_sent_at', $installer );
		self::assertStringContainsString( "'territory_requests'                    => array( 'id', 'territory_id', 'participant_id' )", $installer );

		$jobs = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' );
		self::assertStringContainsString( 'Territories::send_due_personal_reminders(', $jobs );
	}

	public function test_creating_publisher_assignment_snapshots_name_enforces_single_open_and_rejects_inactive(): void {
		$created = Territories::create_assignment(
			array(
				'territoryId'   => 'terr-1',
				'serviceYear'   => '2030',
				'assigneeType'  => 'publisher',
				'participantId' => 'p-pub1',
				'dateAssigned'  => '2030-01-01',
			)
		);

		self::assertSame( 'publisher', $created['assigneeType'] );
		self::assertSame( 'p-pub1', $created['participantId'] );
		self::assertSame( 'Sam Publisher', $created['overseerName'] );

		// Second open assignment on same card must fail with 409 slot_conflict.
		try {
			Territories::create_assignment(
				array(
					'territoryId'   => 'terr-1',
					'serviceYear'   => '2030',
					'assigneeType'  => 'publisher',
					'participantId' => 'p-pub2',
					'dateAssigned'  => '2030-01-02',
				)
			);
			self::fail( 'Expected single-open-assignment conflict.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 409, $e->status() );
			self::assertSame( 'slot_conflict', $e->error_code() );
		}

		// Inactive publisher is rejected with 409 publisher_not_eligible.
		$this->db->assignments = array();
		try {
			Territories::create_assignment(
				array(
					'territoryId'   => 'terr-1',
					'serviceYear'   => '2030',
					'assigneeType'  => 'publisher',
					'participantId' => 'p-inactive',
					'dateAssigned'  => '2030-01-02',
				)
			);
			self::fail( 'Expected inactive publisher rejection.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 409, $e->status() );
			self::assertSame( 'publisher_not_eligible', $e->error_code() );
		}
	}

	public function test_personal_territories_enforce_ownership_minimized_payload_and_self_return_revocation(): void {
		$today        = current_datetime();
		$assigned     = $today->modify( '-95 days' )->format( 'Y-m-d' );
		$expected_due = $today->modify( '+25 days' )->format( 'Y-m-d' );
		$today_str    = $today->format( 'Y-m-d' );

		Territories::create_assignment(
			array(
				'territoryId'   => 'terr-1',
				'serviceYear'   => Territories::service_year_for_date( $assigned ),
				'assigneeType'  => 'publisher',
				'participantId' => 'p-pub1',
				'dateAssigned'  => $assigned,
			)
		);

		$list = Territories::participant_cards( 'p-pub1' );
		self::assertCount( 1, $list['cards'] );
		$card = $list['cards'][0];
		self::assertSame( 'terr-1', $card['territoryId'] );
		self::assertSame( $assigned, $card['dateAssigned'] );
		self::assertSame( $expected_due, $card['dueDate'] );
		self::assertTrue( $card['isDueSoon'] );
		self::assertFalse( $card['isOverdue'] );
		self::assertArrayNotHasKey( 'notes', $card );
		self::assertArrayNotHasKey( 'boundary_geojson', $card );
		self::assertArrayNotHasKey( 'boundaryGeojson', $card );

		// Another publisher cannot list or inspect p-pub1's card.
		self::assertSame( array(), Territories::participant_cards( 'p-pub2' )['cards'] );
		try {
			Territories::participant_card( 'p-pub2', 'terr-1' );
			self::fail( 'Expected 404 for another publisher.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 404, $e->status() );
		}

		// Self-return closes assignment and immediately denies card access.
		$returned = Territories::participant_return_card( 'p-pub1', 'dev-1', 'terr-1', array( 'dateCompleted' => $today_str ) );
		self::assertSame( $today_str, $returned['dateCompleted'] );
		self::assertSame( array(), Territories::participant_cards( 'p-pub1' )['cards'] );
		try {
			Territories::participant_card( 'p-pub1', 'terr-1' );
			self::fail( 'Expected 404 immediately after self-return.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 404, $e->status() );
		}
	}

	public function test_due_personal_reminders_notify_publisher_and_servants_once_at_90_and_120_days(): void {
		$today = current_datetime();
		$d89   = $today->modify( '-89 days' )->format( 'Y-m-d' );
		$d90   = $today->modify( '-90 days' )->format( 'Y-m-d' );
		$d120  = $today->modify( '-120 days' )->format( 'Y-m-d' );

		$this->db->assignments['asg-90'] = array(
			'id'                    => 'asg-90',
			'territory_id'          => 'terr-1',
			'group_id'              => 1,
			'assignee_type'         => 'publisher',
			'participant_id'        => 'p-pub1',
			'overseer_name'         => 'Sam Publisher',
			'date_assigned'         => $d89,
			'date_completed'        => null,
			'reminder_90d_sent_at'  => null,
			'reminder_120d_sent_at' => null,
		);

		// Day 89: no reminders.
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 0, $this->db->notifications );

		// Day 90: due_soon sent to publisher and Territory Servant.
		$this->db->assignments['asg-90']['date_assigned'] = $d90;
		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 2, $this->db->notifications );
		$recipients = array_values( array_map( static fn( array $n ): string => (string) $n['recipient_participant_id'], $this->db->notifications ) );
		sort( $recipients );
		self::assertSame( array( 'p-pub1', 'p-servant' ), $recipients );
		foreach ( $this->db->notifications as $notif ) {
			self::assertSame( 'territory_due_soon', $notif['kind'] );
			self::assertSame( 'territory', $notif['category'] );
			$payload = Security::decrypt_json( (string) $notif['payload_encrypted'], 'notifications.payload', (string) $notif['id'], null );
			self::assertSame( 'assignments', $payload['targetTab'] );
		}

		// Re-running must be deduplicated.
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 2, $this->db->notifications );

		// Day 120: overdue sent to publisher and Territory Servant.
		$this->db->assignments['asg-90']['date_assigned'] = $d120;
		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 4, $this->db->notifications );
		$overdueNotifs = array_filter( $this->db->notifications, static fn( array $n ): bool => 'territory_overdue' === $n['kind'] );
		self::assertCount( 2, $overdueNotifs );

		// Re-running must be deduplicated.
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 4, $this->db->notifications );
	}

	private function give_card( string $date ): void {
		Territories::create_assignment(
			array(
				'territoryId'   => 'terr-1',
				'serviceYear'   => Territories::service_year_for_date( $date ),
				'assigneeType'  => 'publisher',
				'participantId' => 'p-pub1',
				'dateAssigned'  => $date,
			)
		);
	}

	private function connect_publisher( ?array $device ): void {
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$property->setValue( null, $device );
	}

	/** Read as the territory servant's phone, which WordPress has already checked. */
	private function as_servant( callable $read ): mixed {
		$property = new ReflectionProperty( Territories::class, 'device_servant' );
		$property->setValue( null, 'dev-servant' );
		try {
			return $read();
		} finally {
			$property->setValue( null, null );
		}
	}

	/** Same keys, in any order, and the same JSON type for every value; null stands for "nothing". */
	private function assert_same_shape( mixed $expected, mixed $actual, string $path ): void {
		if ( is_array( $expected ) ) {
			self::assertIsArray( $actual, $path );
			if ( array_is_list( $expected ) ) {
				foreach ( $actual as $index => $entry ) {
					$this->assert_same_shape( $expected[0], $entry, "$path[$index]" );
				}
				return;
			}
			self::assertEqualsCanonicalizing( array_keys( $expected ), array_keys( $actual ), $path );
			foreach ( $expected as $key => $value ) {
				$this->assert_same_shape( $value, $actual[ $key ], "$path.$key" );
			}
			return;
		}
		self::assertSame( get_debug_type( $expected ), get_debug_type( $actual ), $path );
	}

	public function test_servants_alone_are_told_once_when_a_card_holder_is_no_longer_current(): void {
		$this->give_card( current_datetime()->modify( '-95 days' )->format( 'Y-m-d' ) );
		$id    = (string) array_key_first( $this->db->assignments );
		$today = current_datetime()->format( 'Y-m-d' );
		$gone  = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );

		// Current, including on the last day: nothing to say.
		$this->db->participants['p-pub1']['leave_date'] = $today;
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
		self::assertCount( 0, $this->db->notifications );

		// The day after, the servants hear of it, and only they.
		$this->db->participants['p-pub1']['leave_date'] = $gone;
		self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 1, $this->db->notifications );
		$notice = array_values( $this->db->notifications )[0];
		self::assertSame( 'p-servant', $notice['recipient_participant_id'] );
		self::assertSame( 'territory_holder_left', $notice['kind'] );
		$payload = Security::decrypt_json( (string) $notice['payload_encrypted'], 'notifications.payload', (string) $notice['id'], null );
		self::assertStringContainsString( 'Sam Publisher', $payload['body'] );
		self::assertMatchesRegularExpression( '/^Territory \d+/', $payload['body'] );

		// Back again, then made inactive: told again.
		$this->db->participants['p-pub1']['leave_date'] = null;
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
		$this->db->participants['p-pub1']['active'] = 0;
		self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
		self::assertCount( 2, $this->db->notifications );

		// A removed record counts too; a returned card does not.
		unset( $this->db->participants['p-pub1'] );
		$this->db->assignments[ $id ]['holder_left_notice_sent_at'] = null;
		$this->db->assignments[ $id ]['date_completed']             = $today;
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
	}

	public function test_a_leaver_notice_that_could_not_be_recorded_is_tried_again(): void {
		$this->give_card( current_datetime()->format( 'Y-m-d' ) );
		$id = (string) array_key_first( $this->db->assignments );
		$this->db->participants['p-pub1']['active'] = 0;
		$this->db->refuse_notifications            = true;
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
		self::assertNull( $this->db->assignments[ $id ]['holder_left_notice_sent_at'] );
		$this->db->refuse_notifications = false;
		self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
	}

	public function test_server_answers_match_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-personal-territories-v1.json' ), true, 16, JSON_THROW_ON_ERROR );
		$this->give_card( current_datetime()->modify( '-95 days' )->format( 'Y-m-d' ) );
		$this->connect_publisher(
			array(
				'id'             => 'dev-1',
				'mode'           => 'participant',
				'participant_id' => 'p-pub1',
			)
		);
		try {
			$requested = Mobile::my_territory_create_request( $fixture['requestBody'] );
			$this->assert_same_shape( $fixture['requested'], $requested, 'requested' );
			$list = Mobile::my_territories();
			$this->assert_same_shape( $fixture['list'], $list, 'list' );
			self::assertSame( 10, $list['cards'][0]['number'] );
			self::assertSame( 95, $list['cards'][0]['daysOut'] );
			self::assertSame( 'Sam Publisher', $list['requests'][0]['requesterName'] );
			$card = Mobile::my_territory_card( 'terr-1' );
			$this->assert_same_shape( $fixture['card'], $card, 'card' );
			$returned = Mobile::my_territory_return( 'terr-1', array( 'dateCompleted' => current_datetime()->format( 'Y-m-d' ) ) );
			$this->assert_same_shape( $fixture['returned'], $returned, 'returned' );
			$this->assert_same_shape( $fixture['publishers'], $this->as_servant( static fn(): array => Territories::servant_publishers() ), 'publishers' );
		} finally {
			$this->connect_publisher( null );
		}
	}

	public function test_nothing_is_offered_until_a_card_has_been_given_to_a_publisher(): void {
		self::assertFalse( Territories::personal_territories_in_use() );
		$this->connect_publisher(
			array(
				'id'             => 'dev-1',
				'mode'           => 'participant',
				'participant_id' => 'p-pub1',
			)
		);
		try {
			Mobile::my_territories();
			self::fail( 'Expected the routes to be off.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 'personal_territories_off', $e->error_code() );
		} finally {
			$this->connect_publisher( null );
		}
		$this->give_card( current_datetime()->format( 'Y-m-d' ) );
		self::assertTrue( Territories::personal_territories_in_use() );
	}

	public function test_apps_that_do_not_know_publisher_cards_are_told_a_named_overseer(): void {
		$this->give_card( current_datetime()->format( 'Y-m-d' ) );
		$holder = $this->as_servant( static fn(): array => Territories::servant_card_states( array( 'terr-1' ) ) )[0]['holder'];
		self::assertSame( 'overseer', $holder['type'] );
		self::assertSame( 'Sam Publisher', $holder['name'] );
		self::assertFalse( $holder['isYou'] );

		$mapped = ( new ReflectionMethod( Mobile::class, 'mobile_assignment' ) )->invoke( null, array( 'assigneeType' => 'publisher' ) );
		self::assertSame( 'overseer', $mapped['assigneeType'] );
	}

	public function test_a_publishers_request_can_only_give_the_card_to_that_publisher(): void {
		$request = Territories::participant_create_request( 'p-pub1', 'dev-1', array() );
		foreach ( array(
			array( 'assigneeType' => 'circuit_overseer', 'circuitOverseerName' => 'Visitor' ),
			array( 'assigneeType' => 'publisher', 'participantId' => 'p-pub2' ),
		) as $other ) {
			try {
				Territories::servant_approve_request( $request['id'], $other + array( 'territoryId' => 'terr-1' ) );
				self::fail( 'Expected the other holder to be refused.' );
			} catch ( Domain_Error $e ) {
				self::assertSame( 'request_for_publisher', $e->error_code() );
			}
		}
		self::assertSame( array(), $this->db->assignments );

		// What apps installed before this version send.
		$assignment = Territories::servant_approve_request(
			$request['id'],
			array(
				'assigneeType' => 'group',
				'territoryId'  => 'terr-1',
			)
		);
		self::assertSame( 'publisher', $assignment['assigneeType'] );
		self::assertSame( 'p-pub1', $assignment['participantId'] );
		self::assertSame( 'approved', $this->db->requests[ $request['id'] ]['status'] );
	}

	public function test_the_publishers_map_picture_is_written_for_its_own_route(): void {
		$binary   = new ReflectionProperty( Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( Mobile::class, 'binary_response_owner' );
		$bytes    = "\xFF\xD8\xFFs12\xFF\xD9";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/my-territories/terr-1/preview' ), null );
		} finally {
			$written = ob_get_clean();
		}
		self::assertTrue( $served );
		self::assertSame( $bytes, $written );
		self::assertNull( $binary->getValue() );
		// Never for the card's details or the list, which answer in JSON.
		foreach ( array( '/clm-mobile/v1/my-territories/terr-1', '/clm-mobile/v1/my-territories', '/clm-mobile/v1/my-territories/terr-1/return' ) as $route ) {
			$binary->setValue( null, $bytes );
			$owner->setValue( null, $response );
			ob_start();
			try {
				$served = Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', $route ), null );
			} finally {
				$written = ob_get_clean();
			}
			self::assertFalse( $served, $route );
			self::assertSame( '', $written, $route );
		}
	}

	public function test_a_group_overseers_request_list_leaves_out_publishers_own_requests(): void {
		$personal = Territories::participant_create_request( 'p-pub1', 'dev-1', array( 'note' => 'Near my home, please.' ) );
		self::assertSame( 1, (int) $this->db->requests[ $personal['id'] ]['group_id'] );
		$this->db->requests['req-group'] = array_merge(
			$this->db->requests[ $personal['id'] ],
			array(
				'id'             => 'req-group',
				'participant_id' => null,
				'note'           => null,
			)
		);

		// The overseer of Group 1, on an administrator phone or the admin web app.
		$overseer                              = 970523;
		$GLOBALS['clm_test_users'][ $overseer ] = new WP_User(
			$overseer,
			array( Capabilities::ROLE_GROUP_OVERSEER ),
			array_fill_keys( Capabilities::overseer_defaults(), true )
		);
		$GLOBALS['clm_test_current_user_id']   = $overseer;
		try {
			\CLM\OverseerSuite\Access::refresh_user_groups( $overseer );
			$listed = Territories::mobile_requests();
		} finally {
			unset( $GLOBALS['clm_test_users'][ $overseer ] );
			$GLOBALS['clm_test_current_user_id'] = 42;
		}
		self::assertSame( array( 'req-group' ), array_column( $listed, 'id' ) );
		self::assertArrayNotHasKey( 'requesterName', $listed[0] );
		// The publisher and the territory servants still see the personal one.
		self::assertSame( array( $personal['id'] ), array_column( Territories::participant_requests( 'p-pub1' ), 'id' ) );
	}

	public function test_a_reminder_that_could_not_be_recorded_is_tried_again_and_a_new_date_restarts_it(): void {
		$this->give_card( current_datetime()->modify( '-91 days' )->format( 'Y-m-d' ) );
		$id = (string) array_key_first( $this->db->assignments );
		$this->db->refuse_notifications = true;
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertNull( $this->db->assignments[ $id ]['reminder_90d_sent_at'] );
		$this->db->refuse_notifications = false;
		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		self::assertNotNull( $this->db->assignments[ $id ]['reminder_90d_sent_at'] );

		Territories::update_assignment( $id, array( 'dateAssigned' => current_datetime()->modify( '-92 days' )->format( 'Y-m-d' ) ) );
		self::assertNull( $this->db->assignments[ $id ]['reminder_90d_sent_at'] );
	}

	public function test_reminders_and_the_leaver_notice_wait_for_the_daytime(): void {
		$previous = $GLOBALS['clm_test_now'];
		try {
			$GLOBALS['clm_test_now'] = '2030-06-01 12:00:00';
			$this->give_card( '2030-03-02' );
			$due = (string) array_key_first( $this->db->assignments );
			// A second card, whose holder has left.
			$this->db->territories['terr-2']    = array_merge(
				$this->db->territories['terr-1'],
				array(
					'id'     => 'terr-2',
					'number' => 11,
				)
			);
			$this->db->assignments['asg-left']  = array_merge(
				$this->db->assignments[ $due ],
				array(
					'id'             => 'asg-left',
					'territory_id'   => 'terr-2',
					'participant_id' => 'p-inactive',
					'overseer_name'  => 'Former Publisher',
					'date_assigned'  => '2030-05-20',
				)
			);
			// A third, whose holder came back after the servants were told.
			$this->db->territories['terr-3']    = array_merge(
				$this->db->territories['terr-1'],
				array(
					'id'     => 'terr-3',
					'number' => 12,
				)
			);
			$this->db->assignments['asg-back']  = array_merge(
				$this->db->assignments[ $due ],
				array(
					'id'                         => 'asg-back',
					'territory_id'               => 'terr-3',
					'participant_id'             => 'p-pub2',
					'overseer_name'              => 'Other Publisher',
					'date_assigned'              => '2030-05-20',
					'holder_left_notice_sent_at' => '2030-05-25 09:00:00',
				)
			);

			// Day 91 began at midnight; nothing is said before 07:00 or from 21:00.
			foreach ( array( '2030-06-01 00:10:00', '2030-06-01 06:59:59', '2030-06-01 21:00:00', '2030-06-01 23:59:59' ) as $night ) {
				$GLOBALS['clm_test_now'] = $night;
				self::assertSame( 0, Territories::send_due_personal_reminders( 50 ), $night );
				self::assertSame( 0, Territories::send_holder_left_notices( 50 ), $night );
				self::assertCount( 0, $this->db->notifications, $night );
				// Nothing was claimed, so nothing is lost.
				self::assertNull( $this->db->assignments[ $due ]['reminder_90d_sent_at'], $night );
				self::assertNull( $this->db->assignments['asg-left']['holder_left_notice_sent_at'] ?? null, $night );
			}
			// Re-arming tells nobody anything, so it did not wait.
			self::assertNull( $this->db->assignments['asg-back']['holder_left_notice_sent_at'] );

			// The first daytime pass sends both; the last daytime minute counts too.
			$GLOBALS['clm_test_now'] = '2030-06-01 07:00:00';
			self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
			self::assertNotNull( $this->db->assignments[ $due ]['reminder_90d_sent_at'] );
			$GLOBALS['clm_test_now'] = '2030-06-01 20:59:59';
			self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
			self::assertNotNull( $this->db->assignments['asg-left']['holder_left_notice_sent_at'] );
			$kinds = array_column( $this->db->notifications, 'kind' );
			sort( $kinds );
			self::assertSame( array( 'territory_due_soon', 'territory_due_soon', 'territory_holder_left' ), $kinds );

			// A card that reaches 120 days during the night is sent the next morning.
			$this->db->assignments[ $due ]['date_assigned'] = '2030-02-01';
			$GLOBALS['clm_test_now']                        = '2030-06-01 22:00:00';
			self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
			$GLOBALS['clm_test_now'] = '2030-06-02 07:30:00';
			self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
			self::assertNotNull( $this->db->assignments[ $due ]['reminder_120d_sent_at'] );
		} finally {
			$GLOBALS['clm_test_now'] = $previous;
		}
	}

	public function test_a_publishers_own_request_takes_a_free_card_of_any_group_and_a_groups_request_does_not(): void {
		$this->db->groups[2]                          = array(
			'id'         => 2,
			'label'      => 'Group 2',
			'active'     => 1,
			'deleted_at' => null,
		);
		$this->db->participants['p-pub1']['group_id'] = 2;
		// The publisher is in Group 2, and the only free card is allocated to Group 1.
		$personal = Territories::participant_create_request( 'p-pub1', 'dev-1', array() );
		self::assertSame( 2, (int) $this->db->requests[ $personal['id'] ]['group_id'] );
		self::assertSame( 1, (int) $this->db->territories['terr-1']['allocation_group_id'] );

		// Group 2's own request for any card keeps the rule: one of its own cards.
		$this->db->requests['req-group'] = array_merge(
			$this->db->requests[ $personal['id'] ],
			array(
				'id'             => 'req-group',
				'participant_id' => null,
			)
		);
		try {
			$this->as_servant(
				static fn(): array => Territories::servant_approve_request(
					'req-group',
					array(
						'assigneeType'        => 'circuit_overseer',
						'circuitOverseerName' => 'Brother Visiting',
						'territoryId'         => 'terr-1',
					)
				)
			);
			self::fail( 'Expected a card of another group to be refused for a group request.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 409, $e->status() );
			self::assertSame( 'request_group_mismatch', $e->error_code() );
		}
		self::assertSame( 'open', $this->db->requests['req-group']['status'] );
		// The double keeps what a rolled-back transaction wrote.
		$this->db->assignments = array();

		$assignment = $this->as_servant(
			static fn(): array => Territories::servant_approve_request(
				$personal['id'],
				array(
					'assigneeType'  => 'publisher',
					'participantId' => 'p-pub1',
					'territoryId'   => 'terr-1',
				)
			)
		);
		self::assertSame( 'publisher', $assignment['assigneeType'] );
		self::assertSame( 'p-pub1', $assignment['participantId'] );
		self::assertSame( 'terr-1', $assignment['territoryId'] );
		self::assertSame( 1, $assignment['groupId'], 'The card stays with the group it is allocated to.' );
		self::assertSame( 'approved', $this->db->requests[ $personal['id'] ]['status'] );
	}

	public function test_with_no_territory_servant_the_coordinator_and_service_overseer_are_told(): void {
		$this->db->participants['p-servant']['is_territory_servant'] = 0;
		foreach ( array( 'p-coordinator' => 'Cara Coordinator', 'p-service' => 'Sid Service', 'p-secretary' => 'Sue Secretary', 'p-partial' => 'Pat Partial' ) as $id => $name ) {
			[ $first, $last ]              = explode( ' ', $name );
			$this->db->participants[ $id ] = array_merge(
				$this->db->participants['p-pub2'],
				array(
					'id'         => $id,
					'name'       => $name,
					'first_name' => $first,
					'last_name'  => $last,
				)
			);
		}
		$accounts = array(
			970601 => array( Capabilities::ROLE_COORDINATOR, 'p-coordinator', array( 1 ) ),
			970602 => array( Capabilities::ROLE_SERVICE_OVERSEER, 'p-service', array( 1 ) ),
			// Not a territory role.
			970603 => array( Capabilities::ROLE_SECRETARY, 'p-secretary', array( 1 ) ),
			// The role, but no longer over every group.
			970604 => array( Capabilities::ROLE_SERVICE_OVERSEER, 'p-partial', array() ),
			// The role, with no publisher linked.
			970605 => array( Capabilities::ROLE_COORDINATOR, null, array( 1 ) ),
		);
		$world    = new SignedDeviceWpdb( $this->db );
		foreach ( $accounts as $user_id => [ $role, $participant_id, $groups ] ) {
			$caps = array( $role => true );
			foreach ( Capabilities::all() as $capability ) {
				$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
			}
			$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), $caps );
			$world->userGroups[ $user_id ]         = $groups;
			if ( null !== $participant_id ) {
				$world->links[ $user_id ] = array(
					'participant_id' => $participant_id,
					'group_id'       => 1,
					'first_name'     => $this->db->participants[ $participant_id ]['first_name'],
					'last_name'      => $this->db->participants[ $participant_id ]['last_name'],
				);
			}
		}
		$world->currentPublishers = array( 'p-pub1', 'p-pub2', 'p-servant', 'p-coordinator', 'p-service', 'p-secretary', 'p-partial' );
		$GLOBALS['wpdb']          = $world;
		try {
			self::assertSame( array( 'p-coordinator', 'p-service' ), \CLM\OverseerSuite\Domain\Territory_Servants::reminder_recipient_participant_ids() );

			// The 90-day reminder: the publisher, and a copy for each of the two.
			$this->give_card( current_datetime()->modify( '-91 days' )->format( 'Y-m-d' ) );
			$id = (string) array_key_first( $this->db->assignments );
			self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
			$told = array_column( $this->db->notifications, 'recipient_participant_id' );
			sort( $told );
			self::assertSame( array( 'p-coordinator', 'p-pub1', 'p-service' ), $told );

			// The holder leaves: the same two are told, once.
			$this->db->notifications                    = array();
			$this->db->participants['p-pub1']['active'] = 0;
			self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
			self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
			$told = array_column( $this->db->notifications, 'recipient_participant_id' );
			sort( $told );
			self::assertSame( array( 'p-coordinator', 'p-service' ), $told );
			self::assertSame( array( 'territory_holder_left' ), array_values( array_unique( array_column( $this->db->notifications, 'kind' ) ) ) );

			// Nobody to tell at all: the card stays unclaimed, and the next person ticked is told.
			$this->db->notifications                                = array();
			$this->db->assignments[ $id ]['holder_left_notice_sent_at'] = null;
			$world->links                                           = array();
			self::assertSame( array(), \CLM\OverseerSuite\Domain\Territory_Servants::reminder_recipient_participant_ids() );
			self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
			self::assertNull( $this->db->assignments[ $id ]['holder_left_notice_sent_at'] );
			$this->db->participants['p-servant']['is_territory_servant'] = 1;
			self::assertSame( array( 'p-servant' ), \CLM\OverseerSuite\Domain\Territory_Servants::reminder_recipient_participant_ids() );
			self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
			self::assertSame( array( 'p-servant' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		} finally {
			$GLOBALS['wpdb'] = $this->db;
			foreach ( array_keys( $accounts ) as $user_id ) {
				unset( $GLOBALS['clm_test_users'][ $user_id ] );
			}
		}
	}

	#[RunInSeparateProcess]
	public function test_full_batch_hourly_territory_reminders_claim_each_card_record_groups_of_ten_and_skip_spawn_cron_under_doing_cron(): void {
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_cron_spawns'] = 0;

		$today = current_datetime();
		$d95   = $today->modify( '-95 days' )->format( 'Y-m-d' );
		$d125  = $today->modify( '-125 days' )->format( 'Y-m-d' );
		$gone  = $today->modify( '-2 days' )->format( 'Y-m-d' );

		// 3 active Territory Servants.
		$this->db->participants = array();
		for ( $s = 1; $s <= 3; $s++ ) {
			$sid                            = sprintf( 'p-servant-%d', $s );
			$this->db->participants[ $sid ] = array(
				'id'                   => $sid,
				'name'                 => "Servant $s",
				'first_name'           => 'Servant',
				'last_name'            => (string) $s,
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'is_territory_servant' => 1,
			);
		}

		// 50 due personal cards (25 due soon at 95d, 25 overdue at 125d).
		for ( $i = 1; $i <= 50; $i++ ) {
			$pid                            = sprintf( 'p-due-%02d', $i );
			$tid                            = sprintf( 'terr-due-%02d', $i );
			$aid                            = sprintf( 'asg-due-%02d', $i );
			$date_assigned                  = $i <= 25 ? $d95 : $d125;
			$this->db->participants[ $pid ] = array(
				'id'                   => $pid,
				'name'                 => "Publisher $i",
				'first_name'           => 'Publisher',
				'last_name'            => (string) $i,
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'is_territory_servant' => 0,
			);
			$this->db->territories[ $tid ]  = array(
				'id'                  => $tid,
				'number'              => 100 + $i,
				'name'                => "Area $i",
				'locality'            => "Area $i",
				'territory_type'      => 'house_to_house',
				'group_id'            => 1,
				'allocation_group_id' => 1,
				'allocation_type'     => 'service_group',
				'allocation_purpose'  => 'field_service',
				'status'              => 'active',
				'is_exception'        => 0,
				'active'              => 1,
			);
			$this->db->assignments[ $aid ]  = array(
				'id'                         => $aid,
				'territory_id'               => $tid,
				'group_id'                   => 1,
				'assignee_type'              => 'publisher',
				'participant_id'             => $pid,
				'overseer_name'              => "Publisher $i",
				'date_assigned'              => $date_assigned,
				'date_completed'             => null,
				'reminder_90d_sent_at'       => null,
				'reminder_120d_sent_at'      => null,
				'holder_left_notice_sent_at' => null,
			);
		}

		// 50 departed-holder personal cards.
		for ( $j = 1; $j <= 50; $j++ ) {
			$pid                            = sprintf( 'p-left-%02d', $j );
			$tid                            = sprintf( 'terr-left-%02d', $j );
			$aid                            = sprintf( 'asg-left-%02d', $j );
			$this->db->participants[ $pid ] = array(
				'id'                   => $pid,
				'name'                 => "Former $j",
				'first_name'           => 'Former',
				'last_name'            => (string) $j,
				'group_id'             => 1,
				'active'               => 1,
				'leave_date'           => $gone,
				'deleted_at'           => null,
				'is_territory_servant' => 0,
			);
			$this->db->territories[ $tid ]  = array(
				'id'                  => $tid,
				'number'              => 200 + $j,
				'name'                => "Zone $j",
				'locality'            => "Zone $j",
				'territory_type'      => 'house_to_house',
				'group_id'            => 1,
				'allocation_group_id' => 1,
				'allocation_type'     => 'service_group',
				'allocation_purpose'  => 'field_service',
				'status'              => 'active',
				'is_exception'        => 0,
				'active'              => 1,
			);
			$this->db->assignments[ $aid ]  = array(
				'id'                         => $aid,
				'territory_id'               => $tid,
				'group_id'                   => 1,
				'assignee_type'              => 'publisher',
				'participant_id'             => $pid,
				'overseer_name'              => "Former $j",
				'date_assigned'              => $d95,
				'date_completed'             => null,
				'reminder_90d_sent_at'       => null,
				'reminder_120d_sent_at'      => null,
				'holder_left_notice_sent_at' => null,
			);
		}

		$this->db->queries    = array();
		$this->db->push_queue = array();

		self::assertSame( 50, Territories::send_due_personal_reminders( 50 ) );
		self::assertSame( 50, Territories::send_holder_left_notices( 50 ) );

		// Full batch (N=50, M=50, S=3): each card is claimed with its own
		// conditional UPDATE and never read back by its stamp; the notices of
		// each group of ten are written together, with one wake-up per group.
		$claims  = array_filter( $this->db->queries, static fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_clm_territory_assignments SET ' ) && str_contains( $sql, ' WHERE id = ' ) && str_contains( $sql, 'AND date_completed IS NULL AND' ) );
		$inserts = array_filter( $this->db->queries, static fn( string $sql ): bool => str_starts_with( $sql, 'INSERT INTO wp_clm_notifications' ) );
		self::assertCount( 100, $claims );
		self::assertCount( 10, $inserts );
		foreach ( $this->db->queries as $sql ) {
			self::assertStringNotContainsString( 'WHERE id IN (', $sql, 'No bulk claim, verification read or release is needed when every notice is recorded.' );
		}
		// One claim per card, at most three more statements per group of ten
		// (active recipients, notices, wake-ups) and a few to start each job.
		self::assertLessThanOrEqual( 100 + 3 * 10 + 10, count( $this->db->queries ), 'Queries executed: ' . implode( "\n", $this->db->queries ) );
		self::assertSame( 0, $GLOBALS['clm_test_cron_spawns'] );
		self::assertCount( 10, $this->db->push_queue, 'Web_Push::queue_inbox_updates() should run once per group of ten cards.' );

		// 50 due cards * (1 publisher + 3 servants) = 200; 50 departed cards * 3 servants = 150.
		self::assertCount( 350, $this->db->notifications );
		$expected_due_95  = ( new DateTimeImmutable( $d95, new DateTimeZone( 'UTC' ) ) )->modify( '+120 days' )->format( 'Y-m-d' );
		$expected_due_125 = ( new DateTimeImmutable( $d125, new DateTimeZone( 'UTC' ) ) )->modify( '+120 days' )->format( 'Y-m-d' );
		$counts_by_kind   = array();
		foreach ( $this->db->notifications as $notif ) {
			$kind                    = (string) $notif['kind'];
			$counts_by_kind[ $kind ] = ( $counts_by_kind[ $kind ] ?? 0 ) + 1;
			self::assertSame( 'territory', $notif['category'] );
			$payload = Security::decrypt_json( (string) $notif['payload_encrypted'], 'notifications.payload', (string) $notif['id'], null );
			self::assertSame( 'assignments', $payload['targetTab'] );
			if ( 'territory_due_soon' === $kind ) {
				self::assertSame( $expected_due_95, $payload['occurrenceDate'] );
			} elseif ( 'territory_overdue' === $kind ) {
				self::assertSame( $expected_due_125, $payload['occurrenceDate'] );
			} elseif ( 'territory_holder_left' === $kind ) {
				self::assertSame( $today->format( 'Y-m-d' ), $payload['occurrenceDate'] );
			}
		}
		self::assertSame( 100, $counts_by_kind['territory_due_soon'] ?? 0 );
		self::assertSame( 100, $counts_by_kind['territory_overdue'] ?? 0 );
		self::assertSame( 150, $counts_by_kind['territory_holder_left'] ?? 0 );
	}

	public function test_a_card_another_run_claimed_first_is_never_this_runs_even_in_the_same_second(): void {
		$d95 = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$this->add_personal_cards( array( 'asg-1' => 'p-pub1', 'asg-2' => 'p-pub2' ), $d95 );

		// Two runs that start in the same second write the same stamp. The other
		// run claims asg-1 just before this one tries to.
		$db                     = $this->db;
		$this->db->before_claim = static function ( string $col, string $id, string $ts ) use ( $db ): void {
			if ( 'asg-1' === $id ) {
				$db->assignments[ $id ][ $col ] = $ts;
			}
		};

		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		// Only asg-2 (p-pub2 + p-servant) is told by this run: asg-1 is the other run's.
		self::assertCount( 2, $this->db->notifications );
		self::assertSame( array( 'p-pub2' ), array_values( array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ) ) );
		self::assertNotNull( $this->db->assignments['asg-1']['reminder_90d_sent_at'] );
		self::assertSame( $this->db->assignments['asg-2']['reminder_90d_sent_at'], $this->db->assignments['asg-1']['reminder_90d_sent_at'] );

		// The same for a card whose holder has left.
		$this->db->notifications                    = array();
		$this->db->participants['p-pub1']['active'] = 0;
		$this->db->participants['p-pub2']['active'] = 0;
		self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
		self::assertSame( array( 'p-pub2' ), array_values( array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ) ) );
		self::assertSame( $this->db->assignments['asg-2']['holder_left_notice_sent_at'], $this->db->assignments['asg-1']['holder_left_notice_sent_at'] );
	}

	public function test_two_overlapping_runs_tell_each_card_once(): void {
		$d95                              = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$this->db->participants['p-pub3'] = array_merge( $this->db->participants['p-pub2'], array( 'id' => 'p-pub3', 'name' => 'Third Publisher' ) );
		$this->add_personal_cards( array( 'asg-a' => 'p-pub1', 'asg-b' => 'p-pub2', 'asg-c' => 'p-pub3' ), $d95 );

		// The cron run has claimed asg-a when a second run (a loopback spawn, most
		// likely in the same second) starts and takes everything still unclaimed.
		$db                     = $this->db;
		$second_run             = null;
		$this->db->before_claim = static function ( string $col, string $id ) use ( $db, &$second_run ): void {
			unset( $col );
			if ( 'asg-b' === $id ) {
				$db->before_claim = null;
				$second_run       = Territories::send_due_personal_reminders( 50 );
			}
		};

		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		self::assertSame( 2, $second_run );
		$told = array_count_values( array_column( $this->db->notifications, 'subject_participant_id' ) );
		ksort( $told );
		// Each card once: its publisher and the territory servant.
		self::assertSame(
			array(
				'p-pub1' => 2,
				'p-pub2' => 2,
				'p-pub3' => 2,
			),
			$told
		);
	}

	public function test_a_failed_record_gives_back_only_the_cards_this_run_claimed(): void {
		$d95 = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$this->add_personal_cards( array( 'asg-1' => 'p-pub1', 'asg-2' => 'p-pub2' ), $d95 );

		// Another run claims asg-1 in the same second and tells its people; this
		// run then cannot record anything.
		$db                     = $this->db;
		$this->db->before_claim = static function ( string $col, string $id, string $ts ) use ( $db ): void {
			if ( 'asg-1' === $id ) {
				$db->assignments[ $id ][ $col ] = $ts;
				$db->refuse_notifications       = true;
			}
		};
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 0, $this->db->notifications );
		// Only this run's own card is given back; the other run's stamp stays.
		self::assertNotNull( $this->db->assignments['asg-1']['reminder_90d_sent_at'] );
		self::assertNull( $this->db->assignments['asg-2']['reminder_90d_sent_at'] );

		// The next pass sends asg-2 only: asg-1 is not sent a second time.
		$this->db->before_claim         = null;
		$this->db->refuse_notifications = false;
		self::assertSame( 1, Territories::send_due_personal_reminders( 50 ) );
		self::assertSame( array( 'p-pub2' ), array_values( array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ) ) );

		// The same for a card whose holder has left.
		$this->db->notifications                    = array();
		$this->db->participants['p-pub1']['active'] = 0;
		$this->db->participants['p-pub2']['active'] = 0;
		$this->db->before_claim                     = static function ( string $col, string $id, string $ts ) use ( $db ): void {
			if ( 'asg-1' === $id ) {
				$db->assignments[ $id ][ $col ] = $ts;
				$db->refuse_notifications       = true;
			}
		};
		self::assertSame( 0, Territories::send_holder_left_notices( 50 ) );
		self::assertNotNull( $this->db->assignments['asg-1']['holder_left_notice_sent_at'] );
		self::assertNull( $this->db->assignments['asg-2']['holder_left_notice_sent_at'] );
		$this->db->before_claim         = null;
		$this->db->refuse_notifications = false;
		self::assertSame( 1, Territories::send_holder_left_notices( 50 ) );
		self::assertSame( array( 'p-pub2' ), array_values( array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ) ) );
	}

	public function test_each_group_of_ten_cards_is_recorded_before_the_next_is_claimed(): void {
		$d95   = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$cards = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$pid                                = sprintf( 'p-card-%02d', $i );
			$cards[ sprintf( 'asg-%02d', $i ) ] = $pid;
			$this->db->participants[ $pid ]     = array_merge( $this->db->participants['p-pub2'], array( 'id' => $pid, 'name' => "Publisher $i" ) );
		}
		$this->add_personal_cards( $cards, $d95 );

		foreach ( array( 'reminder_90d_sent_at', 'holder_left_notice_sent_at' ) as $stamp_col ) {
			$this->db->notifications = array();
			$this->db->queries       = array();
			// Were the run to stop just before it writes a group's notices, the
			// cards marked as sent with nobody told would be that group alone.
			$db                                   = $this->db;
			$stranded                             = array();
			$this->db->before_notification_insert = static function () use ( $db, $stamp_col, &$stranded ): void {
				$stamped    = count( array_filter( $db->assignments, static fn( array $a ): bool => null !== ( $a[ $stamp_col ] ?? null ) ) );
				$told       = count( array_unique( array_column( $db->notifications, 'subject_participant_id' ) ) );
				$stranded[] = $stamped - $told;
			};

			if ( 'reminder_90d_sent_at' === $stamp_col ) {
				self::assertSame( 25, Territories::send_due_personal_reminders( 50 ) );
			} else {
				foreach ( $cards as $pid ) {
					$this->db->participants[ $pid ]['active'] = 0;
				}
				self::assertSame( 25, Territories::send_holder_left_notices( 50 ) );
			}
			self::assertSame( array( 10, 10, 5 ), $stranded, $stamp_col );

			// C = one card claimed, I = one group's notices written.
			$order = '';
			foreach ( $this->db->queries as $sql ) {
				if ( str_starts_with( $sql, "UPDATE wp_clm_territory_assignments SET $stamp_col = " ) ) {
					$order .= 'C';
				} elseif ( str_starts_with( $sql, 'INSERT INTO wp_clm_notifications' ) ) {
					$order .= 'I';
				}
			}
			self::assertSame( str_repeat( 'C', 10 ) . 'I' . str_repeat( 'C', 10 ) . 'I' . str_repeat( 'C', 5 ) . 'I', $order, $stamp_col );
			self::assertCount( 25, array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ) );
		}
	}

	public function test_inside_a_transaction_the_whole_pass_waits_for_the_commit(): void {
		$d95   = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$cards = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$pid                                = sprintf( 'p-card-%02d', $i );
			$cards[ sprintf( 'asg-%02d', $i ) ] = $pid;
			$this->db->participants[ $pid ]     = array_merge( $this->db->participants['p-pub2'], array( 'id' => $pid, 'name' => "Publisher $i" ) );
		}
		$this->add_personal_cards( $cards, $d95 );
		$db = $this->db;

		foreach ( array( 'reminder_90d_sent_at', 'holder_left_notice_sent_at' ) as $stamp_col ) {
			$this->db->notifications = array();
			$this->db->queries       = array();
			if ( 'holder_left_notice_sent_at' === $stamp_col ) {
				foreach ( $cards as $pid ) {
					$this->db->participants[ $pid ]['active'] = 0;
				}
			}
			Db::transaction(
				static function () use ( $db, $stamp_col ): void {
					$sent = 'reminder_90d_sent_at' === $stamp_col
						? Territories::send_due_personal_reminders( 50 )
						: Territories::send_holder_left_notices( 50 );
					self::assertSame( 0, $sent );
					// Nothing is claimed while the notices would have to wait for the commit.
					self::assertSame( array(), array_filter( array_column( $db->assignments, $stamp_col ) ), $stamp_col );
					self::assertSame( array(), $db->notifications, $stamp_col );
				}
			);
			// After the commit, the cards were claimed and told a group at a time.
			self::assertCount( 12, array_filter( array_column( $this->db->assignments, $stamp_col ) ), $stamp_col );
			self::assertCount( 12, array_unique( array_column( $this->db->notifications, 'subject_participant_id' ) ), $stamp_col );
			$order = '';
			foreach ( $this->db->queries as $sql ) {
				if ( str_starts_with( $sql, "UPDATE wp_clm_territory_assignments SET $stamp_col = " ) ) {
					$order .= 'C';
				} elseif ( str_starts_with( $sql, 'INSERT INTO wp_clm_notifications' ) ) {
					$order .= 'I';
				}
			}
			self::assertSame( str_repeat( 'C', 10 ) . 'I' . str_repeat( 'C', 2 ) . 'I', $order, $stamp_col );
		}
	}

	public function test_a_group_that_could_not_be_recorded_gives_back_only_its_own_cards(): void {
		$d95   = current_datetime()->modify( '-95 days' )->format( 'Y-m-d' );
		$cards = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$pid                                = sprintf( 'p-card-%02d', $i );
			$cards[ sprintf( 'asg-%02d', $i ) ] = $pid;
			$this->db->participants[ $pid ]     = array_merge( $this->db->participants['p-pub2'], array( 'id' => $pid, 'name' => "Publisher $i" ) );
		}
		$this->add_personal_cards( $cards, $d95 );

		// The second group's notices cannot be written; the first and third are.
		$this->db->fail_notification_insert_on_call = 2;
		$reports  = array();
		$listener = static function ( mixed $stage, mixed $source ) use ( &$reports ): void {
			$reports[] = array( $stage, $source );
		};
		add_action( 'clm_overseer_internal_error', $listener, 10, 2 );
		try {
			self::assertSame( 15, Territories::send_due_personal_reminders( 50 ) );
		} finally {
			remove_action( 'clm_overseer_internal_error', $listener, 10 );
		}
		self::assertSame( array( array( 'notifications_record', 'territory_reminder_failed' ) ), $reports );
		foreach ( array_keys( $cards ) as $index => $id ) {
			if ( $index >= 10 && $index < 20 ) {
				self::assertNull( $this->db->assignments[ $id ]['reminder_90d_sent_at'], $id );
			} else {
				self::assertNotNull( $this->db->assignments[ $id ]['reminder_90d_sent_at'], $id );
			}
		}
		self::assertCount( 30, $this->db->notifications );

		// The next pass sends the second group, and nobody is told twice.
		self::assertSame( 10, Territories::send_due_personal_reminders( 50 ) );
		$told = array_count_values( array_column( $this->db->notifications, 'subject_participant_id' ) );
		ksort( $told );
		self::assertSame( array_fill_keys( array_values( $cards ), 2 ), $told );
	}

	/**
	 * Give each publisher an open personal card, on a territory of its own, assigned on the same date.
	 *
	 * @param array<string,string> $cards Assignment id => publisher participant id.
	 */
	private function add_personal_cards( array $cards, string $date_assigned ): void {
		$number = 100;
		foreach ( $cards as $assignment_id => $participant_id ) {
			$territory_id                           = 'terr-' . $assignment_id;
			$this->db->territories[ $territory_id ] = array_merge(
				$this->db->territories['terr-1'],
				array(
					'id'       => $territory_id,
					'number'   => ++$number,
					'name'     => "Area $number",
					'locality' => "Area $number",
				)
			);
			$this->db->assignments[ $assignment_id ] = array(
				'id'                         => $assignment_id,
				'territory_id'               => $territory_id,
				'group_id'                   => 1,
				'assignee_type'              => 'publisher',
				'participant_id'             => $participant_id,
				'overseer_name'              => (string) $this->db->participants[ $participant_id ]['name'],
				'date_assigned'              => $date_assigned,
				'date_completed'             => null,
				'reminder_90d_sent_at'       => null,
				'reminder_120d_sent_at'      => null,
				'holder_left_notice_sent_at' => null,
			);
		}
	}

	public function test_failed_batch_reminder_insert_releases_claimed_stamps_for_retry(): void {
		$today = current_datetime();
		$d95   = $today->modify( '-95 days' )->format( 'Y-m-d' );
		$d125  = $today->modify( '-125 days' )->format( 'Y-m-d' );

		$this->db->territories['terr-2'] = array_merge( $this->db->territories['terr-1'], array( 'id' => 'terr-2', 'number' => 11, 'name' => 'Pine Hill', 'locality' => 'Pine Hill' ) );
		$this->db->assignments['asg-90'] = array(
			'id'                    => 'asg-90',
			'territory_id'          => 'terr-1',
			'group_id'              => 1,
			'assignee_type'         => 'publisher',
			'participant_id'        => 'p-pub1',
			'overseer_name'         => 'Sam Publisher',
			'date_assigned'         => $d95,
			'date_completed'        => null,
			'reminder_90d_sent_at'  => null,
			'reminder_120d_sent_at' => null,
		);
		$this->db->assignments['asg-120'] = array(
			'id'                    => 'asg-120',
			'territory_id'          => 'terr-2',
			'group_id'              => 1,
			'assignee_type'         => 'publisher',
			'participant_id'        => 'p-pub2',
			'overseer_name'         => 'Other Publisher',
			'date_assigned'         => $d125,
			'date_completed'        => null,
			'reminder_90d_sent_at'  => null,
			'reminder_120d_sent_at' => null,
		);

		$this->db->refuse_notifications = true;
		self::assertSame( 0, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 0, $this->db->notifications );
		self::assertNull( $this->db->assignments['asg-90']['reminder_90d_sent_at'] );
		self::assertNull( $this->db->assignments['asg-120']['reminder_120d_sent_at'] );

		$this->db->refuse_notifications = false;
		self::assertSame( 2, Territories::send_due_personal_reminders( 50 ) );
		self::assertCount( 4, $this->db->notifications );
		self::assertNotNull( $this->db->assignments['asg-90']['reminder_90d_sent_at'] );
		self::assertNotNull( $this->db->assignments['asg-120']['reminder_120d_sent_at'] );
	}
}
