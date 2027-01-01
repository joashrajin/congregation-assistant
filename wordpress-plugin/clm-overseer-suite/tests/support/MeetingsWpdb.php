<?php

declare(strict_types=1);

/**
 * In-memory wpdb double for meetings for field service (with the "I can't make
 * it" notices about them) and shepherding calls.
 *
 * It answers exactly the queries Field_Service_Meetings, Shepherding_Calls,
 * Access, Groups::active_labels and Audit send, applying their WHERE clauses
 * the way MySQL would, and keeps a snapshot per transaction so a refused
 * write leaves nothing behind. A query it does not know fails the test.
 */
final class MeetingsWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<int,list<int>> */
	public array $userGroups = array();
	/** @var array<int,string> User id => participant_id */
	public array $userLinks = array();
	/** @var array<string,?string> Phone id => revoked_at. */
	public array $devices = array();
	/** @var array<string,array{family_id:string}> */
	public array $familyMembers = array();
	/** @var array<string,array{id:string,name:string}> */
	public array $families = array();
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $tables = array(
		'field_service_meeting_arrangements' => array(),
		'field_service_meeting_occurrences'  => array(),
		'field_service_meeting_rotations'    => array(),
		'field_service_meeting_group_turns'  => array(),
		'shepherding_calls'                  => array(),
		'shepherding_call_households'        => array(),
		'shepherding_call_visitors'          => array(),
		'shepherding_visit_skips'            => array(),
		'assignment_notices'                 => array(),
	);
	/** @var list<array<string,mixed>> */
	public array $audit = array();
	/** @var list<array<string,mixed>>|null Inbox notices written, kept once a test sets a list here. */
	public ?array $inbox = null;
	/**
	 * Runs once when the access lock is next taken, after the checks made
	 * before it: a change another request committed while this one waited.
	 *
	 * @var (Closure(): void)|null
	 */
	public ?Closure $onLock = null;
	/** A query containing this text reports a database error. */
	public string $failOn = '';
	/** @var list<string> Prepared queries, in order. */
	public array $queries = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array{tables:array<string,array<string,array<string,mixed>>>,audit:list<array<string,mixed>>}|null */
	private ?array $snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'meetings_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => array_values( $args ),
		);
		$this->queries[]          = $query;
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
		if ( null !== $this->inbox && 'SHOW TABLES LIKE %s' === $query ) {
			return $args[0];
		}
		if ( str_contains( $query, 'GET_LOCK(' ) && null !== $this->onLock ) {
			$on_lock      = $this->onLock;
			$this->onLock = null;
			$on_lock();
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'deleted_at IS NULL LIMIT 1 FOR UPDATE' ) && str_contains( $query, 'id = %d AND active = 1' ) ) {
			$group = $this->groups[ (int) $args[1] ] ?? null;
			return null !== $group && $this->groupActive( $group ) ? (string) $group['id'] : null;
		}
		if ( str_contains( $query, 'WHERE arrangement_id = %s AND occurrence_date = %s' ) ) {
			foreach ( $this->tables['field_service_meeting_occurrences'] as $row ) {
				if ( $row['arrangement_id'] === $args[1] && $row['occurrence_date'] === $args[2] ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s AND group_id = 0 LIMIT 1' ) ) {
			foreach ( $this->tables['field_service_meeting_occurrences'] as $row ) {
				if ( $row['arrangement_id'] === $args[1] && $row['occurrence_date'] >= $args[2] && 0 === (int) $row['group_id'] ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( str_contains( $query, 'SELECT COUNT(*) FROM %i a' ) ) {
			return (string) count(
				array_filter(
					$this->tables['field_service_meeting_arrangements'],
					fn( array $row ): bool => $this->meetingGroupVisible( (int) $row['group_id'] )
				)
			);
		}
		if ( str_contains( $query, 'SELECT COUNT(*) FROM %i WHERE visit_date IS NULL OR visit_date BETWEEN %s AND %s' ) ) {
			return (string) count(
				array_filter(
					$this->tables['shepherding_calls'],
					static fn( array $row ): bool => null === ( $row['visit_date'] ?? null ) || ( $row['visit_date'] >= $args[1] && $row['visit_date'] <= $args[2] )
				)
			);
		}
		if ( str_contains( $query, 'SELECT p.is_elder FROM %i p' ) ) {
			$pid   = (string) $args[2];
			$today = (string) $args[3];
			$row   = $this->participants[ $pid ] ?? null;
			if ( null === $row || 1 !== (int) ( $row['active'] ?? 0 ) ) {
				return null;
			}
			$leave = $row['leave_date'] ?? null;
			if ( null !== $leave && (string) $leave < $today ) {
				return null;
			}
			$group = $this->groups[ (int) ( $row['group_id'] ?? 0 ) ] ?? null;
			if ( null === $group || ! $this->groupActive( $group ) ) {
				return null;
			}
			return (string) (int) ( $row['is_elder'] ?? 0 );
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE participant_id = %s AND kind = %s AND assignment_id = %s AND occurrence = %s' ) ) {
			// A publisher's open notice, or the latest withdrawn one nobody handled.
			$withdrawn = str_contains( $query, 'withdrawn_at IS NOT NULL' );
			$found     = array_filter(
				$this->tables['assignment_notices'],
				static fn( array $row ): bool => array( $row['participant_id'], $row['kind'], $row['assignment_id'], $row['occurrence'] ) === array_slice( $args, 1 )
					&& null === $row['handled_at'] && $withdrawn === ( null !== $row['withdrawn_at'] )
			);
			usort( $found, static fn( array $a, array $b ): int => array( $b['withdrawn_at'], $a['id'] ) <=> array( $a['withdrawn_at'], $b['id'] ) );
			return $found[0]['id'] ?? null;
		}
		if ( str_contains( $query, 'SELECT participant_id FROM %i WHERE wp_user_id = %d' ) ) {
			return $this->userLinks[ (int) $args[1] ] ?? null;
		}
		throw new LogicException( 'Unexpected get_var: ' . $query );
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT og.group_id' ) ) {
			$user_id = (int) end( $args );
			return array_values(
				array_filter(
					$this->userGroups[ $user_id ] ?? array(),
					fn( int $id ): bool => $this->groupActive( $this->groups[ $id ] ?? null )
				)
			);
		}
		// Everyone in one publisher's Emergency family (Shepherding_Calls::own_ids()).
		if ( str_contains( $query, 'SELECT other.participant_id FROM %i me INNER JOIN %i other ON other.family_id = me.family_id WHERE me.participant_id = %s' ) ) {
			$family = $this->familyMembers[ (string) $args[2] ]['family_id'] ?? null;
			return array_map(
				'strval',
				array_keys( array_filter( $this->familyMembers, static fn( array $member ): bool => null !== $family && $member['family_id'] === $family ) )
			);
		}
		if ( str_contains( $query, 'SELECT DISTINCT group_id FROM %i WHERE arrangement_id = %s' ) ) {
			$ids = array();
			foreach ( $this->tables['field_service_meeting_occurrences'] as $row ) {
				if ( $row['arrangement_id'] === $args[1] && ( ! isset( $args[2] ) || $row['occurrence_date'] >= $args[2] ) ) {
					$ids[ (int) $row['group_id'] ] = (string) $row['group_id'];
				}
			}
			return array_values( $ids );
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id' ) ) {
			$ids = array();
			foreach ( $this->groups as $group ) {
				if ( $this->groupActive( $group ) ) {
					$ids[] = (string) $group['id'];
				}
			}
			return $ids;
		}
		throw new LogicException( 'Unexpected get_col: ' . $query );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = null ): array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( '' !== $this->failOn && str_contains( $query, $this->failOn ) ) {
			$this->last_error = 'Simulated failure';
			return array();
		}
		if ( str_contains( $query, 'SELECT id, label FROM %i WHERE id IN' ) ) {
			$ids  = array_map( 'intval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $this->groups as $group ) {
				if ( in_array( (int) $group['id'], $ids, true ) && 1 === (int) $group['active'] && null === $group['deleted_at'] ) {
					$rows[] = array(
						'id'    => (string) $group['id'],
						'label' => (string) $group['label'],
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'SELECT a.* FROM %i a' ) ) {
			$limit = (int) end( $args );
			$ids   = array_map( 'intval', array_slice( $args, 2, -1 ) );
			$rows  = array_filter(
				$this->tables['field_service_meeting_arrangements'],
				fn( array $row ): bool => in_array( (int) $row['group_id'], $ids, true ) && $this->meetingGroupVisible( (int) $row['group_id'] )
			);
			usort( $rows, static fn( array $a, array $b ): int => array( (int) $a['group_id'], (int) $a['weekday'], $a['start_time'], $a['id'] ) <=> array( (int) $b['group_id'], (int) $b['weekday'], $b['start_time'], $b['id'] ) );
			return array_slice( $rows, 0, $limit );
		}
		if ( str_contains( $query, 'SELECT o.* FROM %i o' ) ) {
			$limit        = (int) end( $args );
			$group_count  = substr_count( (string) preg_replace( '/^.*o\.group_id IN \(([^)]*)\).*$/s', '$1', $query ), '%d' );
			$from         = (string) $args[2];
			$to           = (string) $args[3];
			$group_ids    = array_map( 'intval', array_slice( $args, 4, $group_count ) );
			$arrangements = array_map( 'strval', array_slice( $args, 4 + $group_count, -1 ) );
			$rows         = array_filter(
				$this->tables['field_service_meeting_occurrences'],
				fn( array $row ): bool => $row['occurrence_date'] >= $from && $row['occurrence_date'] <= $to
					&& $this->meetingGroupVisible( (int) $row['group_id'] )
					&& ( in_array( (int) $row['group_id'], $group_ids, true ) || in_array( (string) $row['arrangement_id'], $arrangements, true ) )
			);
			usort( $rows, static fn( array $a, array $b ): int => array( $a['occurrence_date'], $a['start_time'], $a['id'] ) <=> array( $b['occurrence_date'], $b['start_time'], $b['id'] ) );
			return array_slice( $rows, 0, $limit );
		}
		if ( str_contains( $query, 'SELECT arrangement_id, position, participant_id FROM %i WHERE arrangement_id IN' ) ) {
			$ids  = array_map( 'strval', array_slice( $args, 1, -1 ) );
			$rows = array_filter(
				$this->tables['field_service_meeting_rotations'],
				static fn( array $row ): bool => in_array( (string) $row['arrangement_id'], $ids, true )
			);
			usort( $rows, static fn( array $a, array $b ): int => array( $a['arrangement_id'], (int) $a['position'] ) <=> array( $b['arrangement_id'], (int) $b['position'] ) );
			return array_slice( $rows, 0, (int) end( $args ) );
		}
		if ( str_contains( $query, 'SELECT id, group_id, first_name, last_name, gender, active, is_elder, is_ministerial_servant, join_date, leave_date, away_periods' ) ) {
			return array_values( array_intersect_key( $this->participants, array_flip( array_map( 'strval', array_slice( $args, 1 ) ) ) ) );
		}
		if ( preg_match( '/^SELECT (id, occurrence_date, group_id, [a-z_, ]+) FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s( AND status = %s AND details_changed = 1 AND conductor_participant_id IS NOT NULL)? ORDER BY occurrence_date LIMIT %d( FOR UPDATE)?$/', $query, $match ) ) {
			$stand_ins = '' !== ( $match[2] ?? '' );
			$rows      = array_filter(
				$this->tables['field_service_meeting_occurrences'],
				static fn( array $row ): bool => $row['arrangement_id'] === $args[1] && $row['occurrence_date'] >= $args[2]
					&& ( ! $stand_ins || ( $row['status'] === $args[3] && 1 === (int) $row['details_changed'] && null !== $row['conductor_participant_id'] ) )
			);
			usort( $rows, static fn( array $a, array $b ): int => $a['occurrence_date'] <=> $b['occurrence_date'] );
			$columns = array_flip( explode( ', ', $match[1] ) );
			return array_map(
				static fn( array $row ): array => array_replace( array_fill_keys( array_keys( $columns ), null ), array_intersect_key( $row, $columns ) ),
				array_slice( $rows, 0, (int) end( $args ) )
			);
		}
		if ( str_contains( $query, 'SELECT id, occurrence_date FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s ORDER BY occurrence_date LIMIT %d FOR UPDATE' ) ) {
			$rows = array_filter(
				$this->tables['field_service_meeting_occurrences'],
				static fn( array $row ): bool => $row['arrangement_id'] === $args[1] && $row['occurrence_date'] >= $args[2]
			);
			usort( $rows, static fn( array $a, array $b ): int => $a['occurrence_date'] <=> $b['occurrence_date'] );
			return array_map(
				static fn( array $row ): array => array(
					'id'              => $row['id'],
					'occurrence_date' => $row['occurrence_date'],
				),
				array_slice( $rows, 0, (int) $args[3] )
			);
		}
		if ( str_contains( $query, 'SELECT id, group_id, meeting_type, repeat_kind, weekday, month_week FROM %i WHERE id IN' ) ) {
			$ids  = array_map( 'strval', array_slice( $args, 1 ) );
			$rows = array();
			foreach ( $this->tables['field_service_meeting_arrangements'] as $row ) {
				if ( in_array( (string) $row['id'], $ids, true ) ) {
					$rows[] = array(
						'id'           => $row['id'],
						'group_id'     => $row['group_id'],
						'meeting_type' => $row['meeting_type'] ?? 'midweek',
						'repeat_kind'  => $row['repeat_kind'] ?? 'weekly',
						'weekday'      => $row['weekday'],
						'month_week'   => $row['month_week'] ?? 0,
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'SELECT p.id, p.group_id, p.first_name, p.last_name, p.is_elder' ) ) {
			$today = (string) $args[2];
			$rows  = array_filter(
				$this->participants,
				fn( array $row ): bool => 1 === (int) $row['active'] && 'M' === $row['gender']
					&& ( 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'] )
					&& ( null === $row['leave_date'] || $row['leave_date'] >= $today )
					&& $this->groupActive( $this->groups[ (int) $row['group_id'] ] ?? null )
			);
			return $this->byName( $rows );
		}
		if ( str_contains( $query, 'SELECT id, first_name, last_name FROM %i WHERE id IN' ) || str_contains( $query, 'SELECT id,first_name,last_name FROM %i WHERE id IN' ) ) {
			return array_values( array_intersect_key( $this->participants, array_flip( array_map( 'strval', array_slice( $args, 1 ) ) ) ) );
		}
		if ( str_contains( $query, 'SELECT c.*, p.first_name, p.last_name' ) ) {
			// Calls with no date only when the query asks for them (undated=1).
			$undated = str_contains( $query, 'WHERE c.visit_date IS NULL OR c.visit_date BETWEEN %s AND %s' );
			if ( ! $undated && ! str_contains( $query, 'WHERE c.visit_date BETWEEN %s AND %s' ) ) {
				throw new LogicException( 'Unexpected shepherding call query.' );
			}
			$rows = array();
			foreach ( $this->tables['shepherding_calls'] as $call ) {
				$visit_date = $call['visit_date'] ?? null;
				if ( null === $visit_date ? $undated : ( $visit_date >= $args[2] && $visit_date <= $args[3] ) ) {
					$rows[] = $call + $this->names( (string) $call['household_participant_id'] );
				}
			}
			usort(
				$rows,
				static fn( array $a, array $b ): int => array( null === ( $a['visit_date'] ?? null ) ? 0 : 1, $a['visit_date'] ?? '', $a['id'] )
					<=> array( null === ( $b['visit_date'] ?? null ) ? 0 : 1, $b['visit_date'] ?? '', $b['id'] )
			);
			return array_slice( $rows, 0, (int) $args[4] );
		}
		if ( str_contains( $query, 'SELECT h.call_id, h.participant_id' ) ) {
			$calls = array_map( 'strval', array_slice( $args, 2, -1 ) );
			$rows  = array();
			foreach ( $this->tables['shepherding_call_households'] as $household ) {
				if ( in_array( (string) $household['call_id'], $calls, true ) ) {
					$person = $this->participants[ (string) $household['participant_id'] ] ?? array();
					$rows[] = array(
						'call_id'        => $household['call_id'],
						'participant_id' => $household['participant_id'],
						'first_name'     => $person['first_name'] ?? null,
						'last_name'      => $person['last_name'] ?? null,
					);
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => array( $a['call_id'], (string) $a['last_name'], (string) $a['first_name'], $a['participant_id'] ) <=> array( $b['call_id'], (string) $b['last_name'], (string) $b['first_name'], $b['participant_id'] ) );
			return array_slice( $rows, 0, (int) end( $args ) );
		}
		if ( str_contains( $query, 'SELECT v.call_id, v.participant_id' ) ) {
			$calls = array_map( 'strval', array_slice( $args, 2, -1 ) );
			$rows  = array();
			foreach ( $this->tables['shepherding_call_visitors'] as $visitor ) {
				if ( in_array( (string) $visitor['call_id'], $calls, true ) ) {
					$person = $this->participants[ (string) $visitor['participant_id'] ] ?? array();
					$rows[] = array(
						'call_id'                => $visitor['call_id'],
						'participant_id'         => $visitor['participant_id'],
						'first_name'             => $person['first_name'] ?? null,
						'last_name'              => $person['last_name'] ?? null,
						'is_elder'               => $person['is_elder'] ?? null,
						'is_ministerial_servant' => $person['is_ministerial_servant'] ?? null,
					);
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => array( $a['call_id'], (string) $a['last_name'], (string) $a['first_name'], $a['participant_id'] ) <=> array( $b['call_id'], (string) $b['last_name'], (string) $b['first_name'], $b['participant_id'] ) );
			return array_slice( $rows, 0, (int) end( $args ) );
		}
		if ( str_contains( $query, 'SELECT c.id, c.visit_date, c.status, c.household_participant_id' ) ) {
			[ , , , $participant, $from, $to, $limit ] = $args;
			// Date TBD visits only when the query asks for them (undated=1), and then after the
			// dated ones under the limit, as MySQL orders (c.visit_date IS NULL).
			$undated  = str_contains( $query, '(c.visit_date IS NULL OR c.visit_date BETWEEN %s AND %s)' );
			$expected = $undated ? 'ORDER BY (c.visit_date IS NULL), c.visit_date, c.id' : 'ORDER BY c.visit_date, c.id';
			if ( ! str_contains( $query, $expected ) || ( ! $undated && str_contains( $query, 'IS NULL' ) ) ) {
				throw new LogicException( 'Unexpected shepherding visits query.' );
			}
			$rows = array();
			foreach ( $this->tables['shepherding_call_visitors'] as $visitor ) {
				$call = $this->tables['shepherding_calls'][ (string) $visitor['call_id'] ] ?? null;
				if ( null === $call || $visitor['participant_id'] !== $participant ) {
					continue;
				}
				$visit_date = $call['visit_date'] ?? null;
				if (
					in_array( $call['status'], array( 'planned', 'postponed' ), true )
					&& ( null === $visit_date ? $undated : ( $visit_date >= $from && $visit_date <= $to ) )
				) {
					$rows[] = array(
						'id'                       => $call['id'],
						'visit_date'               => $visit_date,
						'status'                   => $call['status'],
						'household_participant_id' => $call['household_participant_id'],
					) + $this->names( (string) $call['household_participant_id'] );
				}
			}
			usort(
				$rows,
				static fn( array $a, array $b ): int => array( null === ( $a['visit_date'] ?? null ) ? 1 : 0, $a['visit_date'] ?? '', $a['id'] )
					<=> array( null === ( $b['visit_date'] ?? null ) ? 1 : 0, $b['visit_date'] ?? '', $b['id'] )
			);
			return array_slice( $rows, 0, (int) $limit );
		}
		if ( str_contains( $query, 'AS last_visit_date' ) ) {
			return $this->lastVisits( $query, $args );
		}
		if ( str_contains( $query, "g.label AS group_label\n" ) && str_contains( $query, 'WHERE p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)' ) ) {
			$rows = array();
			foreach ( $this->participants as $row ) {
				if ( 1 === (int) $row['active'] && ( null === $row['leave_date'] || $row['leave_date'] >= $args[2] ) ) {
					$rows[] = $row + array( 'group_label' => $this->groups[ (int) $row['group_id'] ]['label'] ?? null );
				}
			}
			return array_slice( $this->byName( $rows ), 0, (int) $args[3] );
		}
		if ( str_contains( $query, 'g.label AS group_label' ) ) {
			$today = (string) $args[4];
			$rows  = array();
			foreach ( $this->participants as $row ) {
				if ( null === $row['leave_date'] || $row['leave_date'] >= $today ) {
					$member    = $this->familyMembers[ (string) $row['id'] ] ?? null;
					$family_id = null !== $member ? (string) $member['family_id'] : ( $row['family_id'] ?? null );
					$family    = is_string( $family_id ) ? ( $this->families[ $family_id ] ?? null ) : null;
					$rows[]    = $row + array(
						'group_label' => $this->groups[ (int) $row['group_id'] ]['label'] ?? null,
						'family_id'   => $family_id,
						'family_name' => null !== $family ? $family['name'] : ( $row['family_name'] ?? null ),
					);
				}
			}
			return $this->byName( $rows );
		}
		if ( str_contains( $query, 'SELECT id, first_name, last_name, is_elder, is_ministerial_servant' ) ) {
			$today = (string) $args[1];
			$rows  = array_filter(
				$this->participants,
				static fn( array $row ): bool => 1 === (int) $row['active'] && 'M' === $row['gender']
					&& ( 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'] )
					&& ( null === $row['leave_date'] || $row['leave_date'] >= $today )
			);
			return $this->byName( $rows );
		}
		if ( str_contains( $query, 'SELECT g.id, g.label, g.primary_participant_id, g.assistant_participant_id FROM %i g' ) ) {
			return array();
		}
		if (
			str_contains( $query, 'SELECT id, leave_date FROM %i WHERE id IN' )
			|| str_contains( $query, 'SELECT id, gender, active, is_elder, is_ministerial_servant, leave_date FROM %i WHERE id IN' )
		) {
			return array_values( array_intersect_key( $this->participants, array_flip( array_map( 'strval', array_slice( $args, 1 ) ) ) ) );
		}
		if ( isset( $args[0] ) && 'wp_clm_assignment_notices' === $args[0] ) {
			return $this->notices( $query, $args );
		}
		if ( 'SELECT id, participant_id, skipped_until FROM %i WHERE skipped_until >= %s' === $query ) {
			return array_values( array_filter( $this->tables['shepherding_visit_skips'], static fn( array $row ): bool => $row['skipped_until'] >= $args[1] ) );
		}
		throw new LogicException( 'Unexpected get_results: ' . $query );
	}

	/**
	 * The last and next visit per publisher, over every call; with an elder's
	 * id, without the calls that visit him.
	 *
	 * @param list<mixed> $args
	 * @return list<array<string,mixed>>
	 */
	private function lastVisits( string $query, array $args ): array {
		foreach (
			array(
				"MAX(CASE WHEN c.status = 'completed' AND c.visit_date <= %s THEN c.visit_date END) AS last_visit_date",
				"MIN(CASE WHEN c.status = 'planned' AND c.visit_date >= %s THEN c.visit_date END) AS next_visit_date",
				"(c.status = 'completed' AND c.visit_date <= %s)",
				"(c.status = 'planned' AND (c.visit_date IS NULL OR c.visit_date >= %s))",
				'LEFT JOIN %i h ON h.call_id = c.id',
			) as $part
		) {
			if ( ! str_contains( $query, $part ) ) {
				throw new LogicException( 'Unexpected last visits query.' );
			}
		}
		$own   = array();
		$today = (string) $args[0];
		if ( 1 === preg_match( '/c\.household_participant_id NOT IN \(([%s,]+)\) AND NOT EXISTS \(SELECT 1 FROM %i own WHERE own\.call_id = c\.id AND own\.participant_id IN \(\1\)\)/', $query, $marks ) ) {
			$own = array_map( 'strval', array_slice( $args, 6, substr_count( $marks[1], '%s' ) ) );
		}
		$out = array();
		foreach ( $this->tables['shepherding_calls'] as $call ) {
			$date    = $call['visit_date'] ?? null;
			$done    = 'completed' === $call['status'] && null !== $date && $date <= $today;
			$planned = 'planned' === $call['status'] && ( null === $date || $date >= $today );
			$ids     = array();
			foreach ( $this->tables['shepherding_call_households'] as $household ) {
				if ( $household['call_id'] === $call['id'] ) {
					$ids[] = (string) $household['participant_id'];
				}
			}
			$primary = (string) $call['household_participant_id'];
			if ( ( ! $done && ! $planned ) || array() !== array_intersect( $own, array( $primary, ...$ids ) ) ) {
				continue;
			}
			foreach ( array() === $ids ? array( $primary ) : $ids as $id ) {
				$row = $out[ $id ] ?? array(
					'visited_id'      => $id,
					'last_visit_date' => null,
					'next_visit_date' => null,
					'visit_planned'   => '0',
				);
				if ( $done ) {
					$row['last_visit_date'] = max( (string) $row['last_visit_date'], $date );
				}
				if ( $planned ) {
					$row['visit_planned'] = '1';
					if ( null !== $date ) {
						$row['next_visit_date'] = min( $row['next_visit_date'] ?? $date, $date );
					}
				}
				$out[ $id ] = $row;
			}
		}
		return array_values( $out );
	}

	/**
	 * The lists Assignment_Notices reads: a publisher's own, the open ones by
	 * kind or by id, and those handled lately.
	 *
	 * @param list<mixed> $args
	 * @return list<array<string,mixed>>
	 */
	private function notices( string $query, array $args ): array {
		$open = static fn( array $row ): bool => null === $row['withdrawn_at'] && null === $row['handled_at'];
		$keep = match ( true ) {
			str_contains( $query, 'handled_at IS NOT NULL AND handled_at >= %s' ) => static fn( array $row ): bool => null !== $row['handled_at'] && $row['handled_at'] >= $args[1] && in_array( $row['kind'], array_slice( $args, 2, -1 ), true ),
			str_contains( $query, 'WHERE participant_id = %s AND withdrawn_at IS NULL' ) => static fn( array $row ): bool => $row['participant_id'] === $args[1] && null === $row['withdrawn_at'] && $row['occurrence_date'] >= $args[2],
			str_contains( $query, 'occurrence_date >= %s AND id IN' ) => static fn( array $row ): bool => $open( $row ) && $row['occurrence_date'] >= $args[1] && in_array( $row['id'], array_slice( $args, 2 ), true ),
			str_contains( $query, 'occurrence_date >= %s AND kind IN' ) => static fn( array $row ): bool => $open( $row ) && $row['occurrence_date'] >= $args[1] && in_array( $row['kind'], array_slice( $args, 2, -1 ), true ),
			default => throw new LogicException( 'Unexpected notices query: ' . $query ),
		};
		$rows = array_values( array_filter( $this->tables['assignment_notices'], $keep ) );
		usort( $rows, static fn( array $a, array $b ): int => array( $a['occurrence_date'], $a['created_at'], $a['id'] ) <=> array( $b['occurrence_date'], $b['created_at'], $b['id'] ) );
		return $rows;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = null ): ?array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array_key_exists( (string) $args[1], $this->devices ) ? array( 'revoked_at' => $this->devices[ (string) $args[1] ] ) : null;
		}
		if ( str_contains( $query, 'SELECT * FROM %i WHERE id = %s' ) ) {
			if ( 'wp_clm_participants' === $args[0] ) {
				return $this->participants[ (string) $args[1] ] ?? null;
			}
			return $this->tables[ $this->table( (string) $args[0] ) ][ (string) $args[1] ] ?? null;
		}
		if (
			str_contains( $query, 'SELECT id, group_id, gender, active, is_elder' )
			|| str_contains( $query, 'SELECT id, leave_date FROM %i WHERE id = %s' )
			|| str_contains( $query, 'SELECT id, first_name, last_name FROM %i WHERE id = %s' )
		) {
			return $this->participants[ (string) $args[1] ] ?? null;
		}
		if ( str_contains( $query, 'SELECT c.*, p.first_name, p.last_name FROM %i c LEFT JOIN %i p' ) ) {
			$call = $this->tables['shepherding_calls'][ (string) $args[2] ] ?? null;
			return null === $call ? null : $call + $this->names( (string) $call['household_participant_id'] );
		}
		throw new LogicException( 'Unexpected get_row: ' . $query );
	}

	public function query( string $token ): int|false {
		if ( 'START TRANSACTION' === $token || 'START TRANSACTION READ ONLY' === $token ) {
			$this->snapshot = array(
				'tables' => $this->tables,
				'audit'  => $this->audit,
			);
			return 1;
		}
		if ( 'COMMIT' === $token ) {
			$this->snapshot = null;
			return 1;
		}
		if ( 'ROLLBACK' === $token ) {
			if ( null !== $this->snapshot ) {
				$this->tables = $this->snapshot['tables'];
				$this->audit  = $this->snapshot['audit'];
			}
			$this->snapshot = null;
			return 1;
		}
		[ $query, $args ] = $this->resolve( $token );
		if ( str_starts_with( $query, 'SAVEPOINT' ) || str_contains( $query, 'SAVEPOINT %i' ) ) {
			return 1;
		}
		$table = $this->table( (string) $args[0] );
		if ( 'DELETE FROM %i WHERE id = %s' === $query ) {
			if ( ! isset( $this->tables[ $table ][ (string) $args[1] ] ) ) {
				return 0;
			}
			unset( $this->tables[ $table ][ (string) $args[1] ] );
			return 1;
		}
		if ( 'UPDATE %i SET meeting_type = %s, row_version = row_version + 1, updated_at = %s WHERE arrangement_id = %s AND occurrence_date >= %s' === $query ) {
			$changed = 0;
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( $row['arrangement_id'] === $args[3] && $row['occurrence_date'] >= $args[4] ) {
					$this->tables[ $table ][ $id ]['meeting_type'] = (string) $args[1];
					$this->tables[ $table ][ $id ]['row_version']  = (int) $row['row_version'] + 1;
					$this->tables[ $table ][ $id ]['updated_at']   = (string) $args[2];
					++$changed;
				}
			}
			return $changed;
		}
		if ( 'UPDATE %i SET conductor_participant_id = NULL WHERE arrangement_id = %s AND occurrence_date >= %s AND conductor_participant_id IS NOT NULL' === $query ) {
			$changed = 0;
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( $row['arrangement_id'] === $args[1] && $row['occurrence_date'] >= $args[2] && null !== ( $row['conductor_participant_id'] ?? null ) ) {
					$this->tables[ $table ][ $id ]['conductor_participant_id'] = null;
					++$changed;
				}
			}
			return $changed;
		}
		if ( str_starts_with( $query, 'DELETE FROM %i WHERE arrangement_id = %s' ) ) {
			$removed = 0;
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( $row['arrangement_id'] === $args[1] && ( ! isset( $args[2] ) || $row['occurrence_date'] >= $args[2] ) ) {
					unset( $this->tables[ $table ][ $id ] );
					++$removed;
				}
			}
			return $removed;
		}
		if ( 'DELETE FROM %i WHERE participant_id = %s' === $query || 'DELETE FROM %i WHERE skipped_until < %s' === $query ) {
			$before                 = count( $this->tables[ $table ] );
			$this->tables[ $table ] = array_filter(
				$this->tables[ $table ],
				static fn( array $row ): bool => str_contains( $query, 'participant_id' ) ? $row['participant_id'] !== $args[1] : $row['skipped_until'] >= $args[1]
			);
			return $before - count( $this->tables[ $table ] );
		}
		if ( str_starts_with( $query, 'DELETE FROM %i WHERE call_id = %s' ) ) {
			$removed = 0;
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( $row['call_id'] === $args[1] ) {
					unset( $this->tables[ $table ][ $id ] );
					++$removed;
				}
			}
			return $removed;
		}
		if ( str_starts_with( $query, 'UPDATE %i SET group_id = %d, row_version = row_version + 1, updated_at = %s WHERE arrangement_id = %s' ) ) {
			$moved = 0;
			foreach ( $this->tables[ $table ] as $id => $row ) {
				if ( $row['arrangement_id'] === $args[3] && (int) $row['group_id'] === (int) $args[4] && $row['occurrence_date'] >= $args[5] ) {
					$this->tables[ $table ][ $id ]['group_id']     = (int) $args[1];
					$this->tables[ $table ][ $id ]['row_version'] = (int) $row['row_version'] + 1;
					++$moved;
				}
			}
			return $moved;
		}
		throw new LogicException( 'Unexpected query: ' . $query );
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		if ( '' !== $this->failOn && str_contains( $table, $this->failOn ) ) {
			$this->last_error = 'Simulated failure';
			return false;
		}
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audit[] = $data;
			return 1;
		}
		if ( null !== $this->inbox && str_ends_with( $table, 'clm_notifications' ) ) {
			$this->inbox[] = $data;
			return 1;
		}
		$name = $this->table( $table );
		if ( 'field_service_meeting_rotations' === $name || 'field_service_meeting_group_turns' === $name ) {
			$key = $data['arrangement_id'] . '|' . $data['position'];
			if ( isset( $this->tables[ $name ][ $key ] ) ) {
				$this->last_error = 'Duplicate entry';
				return false;
			}
			$this->tables[ $name ][ $key ] = $data;
			return 1;
		}
		if ( isset( $this->tables[ $name ][ (string) $data['id'] ] ) ) {
			$this->last_error = 'Duplicate entry';
			return false;
		}
		if ( 'field_service_meeting_occurrences' === $name && null !== $data['arrangement_id'] ) {
			foreach ( $this->tables[ $name ] as $row ) {
				if ( $row['arrangement_id'] === $data['arrangement_id'] && $row['occurrence_date'] === $data['occurrence_date'] ) {
					$this->last_error = 'Duplicate entry';
					return false;
				}
			}
		}
		if ( 'assignment_notices' === $name ) {
			$data += array(
				'withdrawn_at' => null,
				'handled_at'   => null,
				'handled_by'   => null,
			);
		}
		$this->tables[ $name ][ (string) $data['id'] ] = $data;
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		unset( $format, $where_format );
		$name = $this->table( $table );
		$id   = (string) $where['id'];
		if ( ! isset( $this->tables[ $name ][ $id ] ) ) {
			return 0;
		}
		$row = array_merge( $this->tables[ $name ][ $id ], $data );
		// A notice sent again gets a new id: keep the table keyed by id.
		unset( $this->tables[ $name ][ $id ] );
		$this->tables[ $name ][ (string) $row['id'] ] = $row;
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $format = null ): int|false {
		unset( $format );
		$name = $this->table( $table );
		$id   = (string) $where['id'];
		if ( ! isset( $this->tables[ $name ][ $id ] ) ) {
			return 0;
		}
		unset( $this->tables[ $name ][ $id ] );
		return 1;
	}

	/** Group 0 is the whole congregation, which has no group row. */
	private function meetingGroupVisible( int $group_id ): bool {
		return 0 === $group_id || $this->groupActive( $this->groups[ $group_id ] ?? null );
	}

	/** @param array<string,mixed>|null $group */
	private function groupActive( ?array $group ): bool {
		return null !== $group && 1 === (int) $group['active'] && null === $group['deleted_at'] && null === ( $group['merged_into_group_id'] ?? null );
	}

	/** @return array{first_name:?string,last_name:?string} */
	private function names( string $participant_id ): array {
		$person = $this->participants[ $participant_id ] ?? array();
		return array(
			'first_name' => $person['first_name'] ?? null,
			'last_name'  => $person['last_name'] ?? null,
		);
	}

	/**
	 * @param array<array-key,array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private function byName( array $rows ): array {
		$rows = array_values( $rows );
		usort( $rows, static fn( array $a, array $b ): int => array( $a['last_name'], $a['first_name'], $a['id'] ) <=> array( $b['last_name'], $b['first_name'], $b['id'] ) );
		return $rows;
	}

	private function table( string $name ): string {
		foreach ( array_keys( $this->tables ) as $logical ) {
			if ( 'wp_clm_' . $logical === $name ) {
				return $logical;
			}
		}
		throw new LogicException( 'Unexpected table: ' . $name );
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array( $token, array() );
		}
		if ( '' !== $this->failOn && str_contains( $prepared['query'], $this->failOn ) ) {
			$this->last_error = 'Simulated failure';
		}
		return array( $prepared['query'], $prepared['args'] );
	}

	/**
	 * A group row.
	 *
	 * @return array<string,mixed>
	 */
	public static function group( int $id, string $label, int $active = 1 ): array {
		return array(
			'id'                   => $id,
			'label'                => $label,
			'active'               => $active,
			'deleted_at'           => null,
			'merged_into_group_id' => null,
		);
	}

	/**
	 * A participant row.
	 *
	 * @param array<string,mixed> $overrides Column values.
	 * @return array<string,mixed>
	 */
	public static function person( string $id, string $first, string $last, int $group_id, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'                        => $id,
				'group_id'                  => $group_id,
				'first_name'                => $first,
				'last_name'                 => $last,
				'gender'                    => 'M',
				'active'                    => 1,
				'is_elder'                  => 0,
				'is_ministerial_servant'    => 0,
				'join_date'                 => null,
				'leave_date'                => null,
				'away_periods'              => null,
				'private_payload_encrypted' => null,
			),
			$overrides
		);
	}
}
