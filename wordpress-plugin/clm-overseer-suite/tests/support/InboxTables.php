<?php
/**
 * The tables behind request notices, for a route test: the Inbox, the saved
 * choice, the publishers' last days, the territory requests and which web
 * apps wait for a push.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

/**
 * Answers the statements Notifications, Request_Notices and Web_Push make, as
 * SignedDeviceWpdb's first interceptor. Every other statement passes.
 */
final class InboxTables {
	/** @var array<string,array<string,mixed>> Inbox rows by id. */
	public array $items = array();
	/** @var array<string,string> Saved settings as stored, by key. */
	public array $settings = array();
	/** @var array<string,string> Publishers past or near their last day. */
	public array $leaveDates = array();
	/** @var array<string,int> Whether each publisher's web app waits for an inbox push, by publisher. */
	public array $waiting = array();
	/** @var array<int,string> Group names. */
	public array $groups = array(
		1 => 'Group 1',
		2 => 'Group 2',
	);
	/** A table whose reads and writes fail, by its ending. */
	public ?string $broken = null;

	public function __construct( private readonly SignedDeviceWpdb $db ) {
		array_unshift( $db->intercept, $this );
	}

	/** @param array<int,mixed> $hidden Items that do not count. */
	private function unread( string $participant_id, array $hidden ): bool {
		foreach ( $this->items as $id => $row ) {
			if ( $row['recipient_participant_id'] === $participant_id && null === $row['read_at'] && ! in_array( (string) $id, $hidden, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int,mixed> $args
	 * @param array<int,mixed> $call
	 */
	public function __invoke( string $method, string $query, array $args, array $call ): mixed {
		unset( $call );
		$table = 'insert' === $method || 'update' === $method ? $query : (string) ( $args[0] ?? '' );
		if ( null !== $this->broken && str_ends_with( $table, $this->broken ) && ! str_contains( $query, 'SHOW TABLES' ) ) {
			$this->db->last_error = 'The table is broken.';
			return 'get_results' === $method ? array() : false;
		}
		if ( 'get_var' === $method && str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			return str_replace( '\\_', '_', (string) $args[0] );
		}
		if ( str_ends_with( $table, 'clm_settings' ) && 'get_results' === $method ) {
			$rows = array();
			foreach ( array_slice( $args, 1 ) as $key ) {
				if ( isset( $this->settings[ $key ] ) ) {
					$rows[] = array(
						'setting_key'   => $key,
						'setting_value' => $this->settings[ $key ],
						'is_encrypted'  => '0',
					);
				}
			}
			return $rows;
		}
		if ( 'get_results' === $method && str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s)' ) ) {
			$today = (string) $args[1];
			return array_map(
				static fn ( string $id ): array => array( 'id' => $id ),
				array_values( array_filter( array_slice( $args, 2 ), fn ( string $id ): bool => in_array( $id, $this->db->currentPublishers, true ) && ( $this->leaveDates[ $id ] ?? $today ) >= $today ) )
			);
		}
		if ( 'get_col' === $method && str_contains( $query, 'WHERE p.is_territory_servant = 1' ) ) {
			return array_values( array_intersect( $this->db->servants, $this->db->currentPublishers ) );
		}
		if ( str_ends_with( $table, 'clm_web_push_subscriptions' ) && 'query' === $method ) {
			$marks = str_contains( $query, 'SET s.inbox_pending = 1' );
			if ( $marks || str_contains( $query, 'SET s.inbox_pending = 0' ) ) {
				foreach ( array_intersect( $args, array_keys( $this->waiting ) ) as $id ) {
					if ( $marks ) {
						$this->waiting[ $id ] = 1;
					} elseif ( ! $this->unread( $id, str_contains( $query, 'AND n.read_at IS NULL AND n.id NOT IN (' ) ? $args : array() ) ) {
						$this->waiting[ $id ] = 0;
					}
				}
				return 1;
			}
		}
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			return $this->inbox( $method, $query, $args );
		}
		// Some open notices by id, where SelfServiceWpdb answers only the list by kind.
		if ( 'get_results' === $method && str_ends_with( $table, 'clm_assignment_notices' ) && str_contains( $query, 'occurrence_date >= %s AND id IN (' ) ) {
			return array_values(
				array_filter(
					array_intersect_key( $this->db->inner->notices, array_flip( array_slice( $args, 2 ) ) ),
					static fn ( array $row ): bool => null === $row['withdrawn_at'] && null === $row['handled_at'] && $row['occurrence_date'] >= $args[1]
				)
			);
		}
		if ( 'get_results' === $method && str_ends_with( $table, 'clm_assignment_notices' ) && str_contains( $query, "SELECT id FROM %i WHERE occurrence_date = %s AND kind = 'public_talk' AND assignment_id = %s" ) ) {
			return array_values(
				array_filter(
					$this->db->inner->notices,
					static fn ( array $row ): bool => 'public_talk' === $row['kind'] && $row['occurrence_date'] === $args[1] && $row['assignment_id'] === $args[2] && null === $row['withdrawn_at'] && null === $row['handled_at']
				)
			);
		}
		return $this->territory_requests( $method, $query, $args );
	}

	/** @param array<int,mixed> $args */
	private function inbox( string $method, string $query, array $args ): mixed {
		if ( 'insert' === $method ) {
			$row = $args[0];
			if ( isset( $this->items[ $row['id'] ] ) ) {
				$this->db->last_error = 'Duplicate entry';
				return false;
			}
			$this->items[ $row['id'] ] = $row;
			return 1;
		}
		if ( 'update' === $method ) {
			$id = (string) $args[1]['id'];
			if ( ! isset( $this->items[ $id ] ) || ( array_key_exists( 'read_at', $args[1] ) && $args[1]['read_at'] !== $this->items[ $id ]['read_at'] ) ) {
				return 0;
			}
			$this->items[ $id ] = $args[0] + $this->items[ $id ];
			return 1;
		}
		$ids    = array_map( 'strval', array_slice( $args, 1 ) );
		$except = str_contains( $query, 'AND read_at IS NULL AND id NOT IN (' ) ? $ids : array();
		$unread = array_filter( $this->items, static fn ( array $row ): bool => null === $row['read_at'] && ! in_array( $row['id'], $except, true ) );
		if ( 'query' === $method ) {
			if ( str_contains( $query, 'DELETE FROM %i WHERE read_at IS NULL AND id IN (' ) ) {
				$gone        = array_intersect_key( $unread, array_flip( $ids ) );
				$this->items = array_diff_key( $this->items, $gone );
				return count( $gone );
			}
			if ( str_contains( $query, 'UPDATE %i SET read_at = %s WHERE recipient_participant_id = %s' ) ) {
				foreach ( $unread as $id => $row ) {
					if ( $row['recipient_participant_id'] === $args[2] ) {
						$this->items[ $id ]['read_at'] = $args[1];
					}
				}
				return 1;
			}
			return 1;
		}
		$mine  = static fn ( array $rows, string $who ): array => array_values( array_filter( $rows, static fn ( array $row ): bool => $row['recipient_participant_id'] === $who ) );
		$newer = static function ( array $rows ): array {
			usort( $rows, static fn ( array $a, array $b ): int => array( $b['created_at'], $b['id'] ) <=> array( $a['created_at'], $a['id'] ) );
			return $rows;
		};
		return match ( true ) {
			str_contains( $query, 'SELECT COUNT(*)' ) => (string) count( $mine( $unread, (string) $args[1] ) ),
			str_contains( $query, 'SELECT id FROM %i WHERE id IN (' ) || str_contains( $query, 'SELECT id, payload_encrypted FROM %i WHERE id IN (' ) => array_values( array_intersect_key( $this->items, array_flip( $ids ) ) ),
			str_contains( $query, 'WHERE id LIKE %s AND read_at IS NULL' ) => array_values( array_filter( $unread, static fn ( array $row ): bool => str_starts_with( $row['id'], rtrim( (string) $args[1], '%' ) ) ) ),
			str_contains( $query, 'WHERE recipient_participant_id IN (' ) => $newer( array_values( array_filter( $unread, static fn ( array $row ): bool => in_array( $row['recipient_participant_id'], $args, true ) && in_array( $row['kind'], $args, true ) ) ) ),
			str_contains( $query, 'WHERE read_at IS NULL AND kind IN (' ) => $newer( array_values( array_filter( $unread, static fn ( array $row ): bool => in_array( $row['kind'], $args, true ) ) ) ),
			str_contains( $query, 'WHERE id = %s AND recipient_participant_id = %s FOR UPDATE' ) => array_column( $mine( $this->items, (string) $args[2] ), null, 'id' )[ (string) $args[1] ] ?? null,
			'get_row' === $method => $newer( $mine( $this->items, (string) $args[1] ) )[0] ?? null,
			str_contains( $query, 'SELECT id, occurrence_date FROM %i WHERE recipient_participant_id = %s AND read_at IS NULL' ) => $newer( $mine( $unread, (string) $args[1] ) ),
			default => $newer( $mine( $this->items, (string) $args[1] ) ),
		};
	}

	/**
	 * The statements about territory requests that PublisherTerritoriesWpdb does not answer as WordPress would.
	 *
	 * @param array<int,mixed> $args
	 */
	private function territory_requests( string $method, string $query, array $args ): mixed {
		$requests = property_exists( $this->db->inner, 'requests' ) ? $this->db->inner->requests : null;
		if ( null === $requests || ! is_string( $args[0] ?? null ) || ! str_ends_with( $args[0], 'clm_territory_requests' ) ) {
			return SignedDeviceWpdb::pass();
		}
		$open = array_filter( $requests, static fn ( array $row ): bool => 'open' === $row['status'] );
		$row  = fn ( ?array $request ): ?array => null === $request ? null : $request + array(
			'participant_id'     => null,
			'requested_by'       => null,
			'group_label'        => $this->groups[ (int) $request['group_id'] ] ?? null,
			'territory_number'   => $this->db->inner->territories[ (string) ( $request['territory_id'] ?? '' ) ]['number'] ?? null,
			'territory_locality' => $this->db->inner->territories[ (string) ( $request['territory_id'] ?? '' ) ]['locality'] ?? null,
			'territory_type'     => $this->db->inner->territories[ (string) ( $request['territory_id'] ?? '' ) ]['territory_type'] ?? null,
		);
		return match ( true ) {
			str_contains( $query, 'SELECT r.group_id, r.participant_id, r.requested_by' ) => $row( $open[ (string) $args[3] ] ?? null ),
			str_contains( $query, "SELECT id FROM %i WHERE status = 'open' AND id IN (" ) => array_values( array_intersect_key( $open, array_flip( array_slice( $args, 1 ) ) ) ),
			str_contains( $query, 'LEFT JOIN %i t ON t.id = r.territory_id WHERE r.id = %s' ) => $row( $requests[ (string) $args[2] ] ?? null ),
			str_contains( $query, "WHERE participant_id = %s AND status = 'open'" ) => array_values( array_filter( $open, static fn ( array $request ): bool => ( $request['participant_id'] ?? null ) === $args[1] ) )[0]['id'] ?? null,
			str_contains( $query, 'WHERE territory_id IS NULL AND participant_id IS NULL AND group_id = %d' ) => array_values( array_filter( $open, static fn ( array $request ): bool => null === $request['territory_id'] && null === ( $request['participant_id'] ?? null ) && (int) $request['group_id'] === (int) $args[1] ) )[0]['id'] ?? null,
			str_contains( $query, 'WHERE territory_id = %s AND group_id = %d AND status = %s' ) => array_values( array_filter( $open, static fn ( array $request ): bool => $request['territory_id'] === $args[1] && (int) $request['group_id'] === (int) $args[2] ) )[0]['id'] ?? null,
			str_contains( $query, "WHERE r.status = 'open'" ) && 'get_results' === $method => array_map( $row, array_values( $open ) ),
			str_contains( $query, "WHERE r.status <> 'open'" ) => array(),
			default => SignedDeviceWpdb::pass(),
		};
	}
}
