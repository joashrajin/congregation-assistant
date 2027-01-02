<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use PHPUnit\Framework\TestCase;

/**
 * Small stateful wpdb double for the month-level schedule revision workflows.
 *
 * Queries are dispatched from their fixed SQL shape plus the arguments captured
 * by prepare(). This keeps the tests exercising the public domain methods and
 * their real transaction, snapshot, restore, authorization, and audit paths.
 */
final class ScheduleRevisionWorkflowWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 100;
	/** @var list<array<string,mixed>> */
	public array $weeks = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var list<array<string,mixed>> */
	public array $parts = array();
	/** @var list<array<string,mixed>> */
	public array $assignments = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $revisions = array();
	/** @var list<array<string,mixed>> */
	public array $revisionAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $supportAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $supportRevisionAssignments = array();
	/** @var list<array<string,mixed>> Publishers' "can't do this part" notices. */
	public array $notices = array();
	/** @var list<array<string,mixed>> */
	public array $audits         = array();
	public bool $failAuditInsert = false;
	public bool $failEventRead = false;
	public bool $corruptRestoredAssignmentMetadata = false;
	/** @var list<string> */
	public array $archivedMonths = array();
	/** @var list<string> */
	public array $chairmanOrder = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{name:string,queryIndex:int}> */
	public array $lockAcquisitions = array();
	/** @var list<int> */
	public array $authorizedGroups = array( 1 );
	/** The saved classroomCount setting, or null when it was never saved. */
	public ?int $classroomCount = null;
	/** @var list<array<string,mixed>>|null Inbox rows, or null for a site without the inbox table. */
	public ?array $notifications = null;
	/** @var list<array<string,mixed>> Rows of schedule_publications: the months that were published. */
	public array $publications = array();
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array<string,mixed>|null */
	private ?array $transactionSnapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query . ' /*clm-test:' . $id . '*/';
	}

	/** @return list<int|string> */
	public function get_col( string $query ): array {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );
		if ( str_starts_with( $sql, 'SELECT id FROM %i WHERE id IN (' ) ) {
			// Which of these ids a table still uses (Db::restored_ids()).
			$rows = str_ends_with( $table, 'support_assignments' ) ? $this->supportAssignments : $this->assignments;
			return array_values( array_intersect( array_column( $rows, 'id' ), array_slice( $args, 1 ) ) );
		}
		if ( str_ends_with( $table, 'groups' ) || str_ends_with( $table, 'overseer_groups' ) ) {
			return $this->authorizedGroups;
		}
		if ( str_ends_with( $table, 'schedule_revision_assignments' ) ) {
			$rows = $this->revisionAssignments;
			if ( str_contains( $sql, 'INNER JOIN %i p' ) ) {
				$week_id = (string) ( $args[2] ?? '' );
				$rows    = array_values(
					array_filter(
						$rows,
						function ( array $row ) use ( $week_id ): bool {
							$part = $this->rowById( $this->parts, (string) ( $row['meeting_part_id'] ?? '' ) );
							return is_array( $part ) && $week_id === (string) ( $part['meeting_week_id'] ?? '' );
						}
					)
				);
			} elseif ( str_contains( $sql, 'INNER JOIN %i r' ) ) {
				$week_id = (string) ( $args[2] ?? '' );
				$rows    = array_values(
					array_filter(
						$rows,
						function ( array $row ) use ( $week_id ): bool {
							$revision = $this->rowById( $this->revisions, (string) ( $row['revision_id'] ?? '' ) );
							return is_array( $revision ) && $week_id === (string) ( $revision['meeting_week_id'] ?? '' );
						}
					)
				);
			} elseif ( str_contains( $sql, 'meeting_part_id = %s' ) ) {
				$part_id = (string) ( $args[1] ?? '' );
				$rows    = array_values(
					array_filter( $rows, static fn( array $row ): bool => $part_id === (string) ( $row['meeting_part_id'] ?? '' ) )
				);
			} elseif ( str_contains( $sql, 'revision_id = %s' ) ) {
				$revision_id = (string) ( $args[1] ?? '' );
				$rows        = array_values(
					array_filter( $rows, static fn( array $row ): bool => $revision_id === (string) ( $row['revision_id'] ?? '' ) )
				);
			}
			return $this->distinctGroupIds( $rows );
		}
		if ( str_ends_with( $table, 'support_revision_assignments' ) ) {
			$week_id = (string) ( $args[1] ?? '' );
			return $this->distinctGroupIds(
				array_values(
					array_filter(
						$this->supportRevisionAssignments,
						static fn( array $row ): bool => $week_id === (string) ( $row['meeting_week_id'] ?? '' )
					)
				)
			);
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			$week_id = (string) ( $args[1] ?? '' );
			return $this->distinctGroupIds(
				array_values(
					array_filter(
						$this->supportAssignments,
						static fn( array $row ): bool => $week_id === (string) ( $row['meeting_week_id'] ?? '' )
					)
				)
			);
		}
		if ( str_ends_with( $table, 'assignments' ) ) {
			$rows = $this->assignments;
			if ( str_contains( $sql, 'INNER JOIN %i p' ) ) {
				$week_id = (string) ( $args[2] ?? '' );
				$rows    = array_values(
					array_filter(
						$rows,
						function ( array $row ) use ( $week_id ): bool {
							$part = $this->rowById( $this->parts, (string) ( $row['meeting_part_id'] ?? '' ) );
							return is_array( $part ) && $week_id === (string) ( $part['meeting_week_id'] ?? '' );
						}
					)
				);
			} elseif ( str_contains( $sql, 'meeting_part_id = %s' ) ) {
				$part_id = (string) ( $args[1] ?? '' );
				$rows    = array_values(
					array_filter( $rows, static fn( array $row ): bool => $part_id === (string) ( $row['meeting_part_id'] ?? '' ) )
				);
			}
			return $this->distinctGroupIds( $rows );
		}
		return array();
	}

	public function get_var( string $query ): mixed {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'SELECT DATABASE()' === $sql ) {
			return 'schedule_revision_test';
		}
		if ( 'SHOW TABLES LIKE %s' === $sql ) {
			return null !== $this->notifications && str_ends_with( (string) $args[0], 'notifications' ) ? $args[0] : null;
		}
		if ( str_contains( $sql, 'GET_LOCK(' ) ) {
			$this->lockAcquisitions[] = array(
				'name'       => (string) ( $args[0] ?? '' ),
				'queryIndex' => count( $this->queries ) - 1,
			);
			return '1';
		}
		if ( str_contains( $sql, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		$table = (string) ( $args[0] ?? '' );
		if ( str_ends_with( $table, 'groups' ) && str_contains( $sql, 'active = 1' ) && str_contains( $sql, 'FOR UPDATE' ) ) {
			return (string) ( $args[1] ?? '' );
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			return null;
		}
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			if ( $this->failEventRead ) {
				$this->last_error = 'forced congregation-event read failure';
				return null;
			}
			$types       = array_map( 'strval', array_slice( $args, 1, -2 ) );
			$range_end   = (string) ( $args[ count( $args ) - 2 ] ?? '' );
			$range_start = (string) ( $args[ count( $args ) - 1 ] ?? '' );
			$events      = $this->matchingEvents( $types, $range_start, $range_end );
			return $events[0]['id'] ?? null;
		}
		if ( str_contains( $sql, 'SELECT MAX(a.created_at)' ) ) {
			$participantId = (string) ( $args[2] ?? '' );
			$dates         = array();
			foreach ( $this->assignments as $assignment ) {
				if ( (string) $assignment['participant_id'] !== $participantId ) {
					continue;
				}
				$part = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
				if (
					is_array( $part )
					&& 'chairman' === ( $assignment['role'] ?? null )
					&& in_array( $part['part_type'] ?? null, Schedule::CHAIRMAN_DERIVED_TYPES, true )
				) {
					continue;
				}
				$dates[] = (string) $assignment['created_at'];
			}
			rsort( $dates, SORT_STRING );
			return $dates[0] ?? null;
		}
		return null;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, string $format = ARRAY_A ): ?array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );

		// Assignment_Notices::open_for(): the open notices, the parts they name and the publishers' names.
		if ( str_ends_with( $table, 'assignment_notices' ) ) {
			$kinds = array_slice( $args, 2, -1 );
			return array_values(
				array_filter(
					$this->notices,
					static fn( array $notice ): bool => null === $notice['withdrawn_at'] && null === $notice['handled_at']
						&& $notice['occurrence_date'] >= $args[1] && in_array( $notice['kind'], $kinds, true )
				)
			);
		}
		if ( str_starts_with( $sql, 'SELECT a.participant_id, MAX(a.created_at) AS last_assigned_date' ) ) {
			$participantIds = array_map( 'strval', array_slice( $args, 2, -4 ) );
			$byParticipant  = array();
			foreach ( $this->assignments as $assignment ) {
				$pid = (string) $assignment['participant_id'];
				if ( ! in_array( $pid, $participantIds, true ) ) {
					continue;
				}
				$part = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
				if (
					is_array( $part )
					&& 'chairman' === ( $assignment['role'] ?? null )
					&& in_array( $part['part_type'] ?? null, Schedule::CHAIRMAN_DERIVED_TYPES, true )
				) {
					continue;
				}
				$created = (string) $assignment['created_at'];
				if ( ! isset( $byParticipant[ $pid ] ) || $created > $byParticipant[ $pid ] ) {
					$byParticipant[ $pid ] = $created;
				}
			}
			$rows = array();
			foreach ( $byParticipant as $pid => $lastDate ) {
				$rows[] = array(
					'participant_id'     => $pid,
					'last_assigned_date' => $lastDate,
				);
			}
			return $rows;
		}
		if ( str_starts_with( $sql, 'SELECT a.id,a.participant_id,a.role,p.title FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE a.id IN (' ) ) {
			$rows = array();
			foreach ( $this->assignments as $assignment ) {
				if ( in_array( $assignment['id'], array_slice( $args, 2 ), true ) ) {
					$rows[] = array(
						'id'             => $assignment['id'],
						'participant_id' => $assignment['participant_id'],
						'role'           => $assignment['role'],
						'title'          => (string) ( $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] )['title'] ?? '' ),
					);
				}
			}
			return $rows;
		}
		if ( str_starts_with( $sql, 'SELECT id,first_name,last_name FROM %i WHERE id IN (' ) ) {
			return array_values( array_filter( $this->participants, static fn( array $row ): bool => in_array( $row['id'], array_slice( $args, 1 ), true ) ) );
		}

		if ( str_ends_with( $table, 'congregation_events' ) ) {
			if ( $this->failEventRead ) {
				$this->last_error = 'forced congregation-event read failure';
				return null;
			}
			$types       = array_map( 'strval', array_slice( $args, 1, -2 ) );
			$range_start = (string) ( $args[ count( $args ) - 2 ] ?? '' );
			$range_end   = (string) ( $args[ count( $args ) - 1 ] ?? '' );
			return $this->matchingEvents( $types, $range_start, $range_end );
		}
		if ( str_ends_with( $table, 'settings' ) ) {
			if ( in_array( 'chairmanOrder', $args, true ) ) {
				return array() === $this->chairmanOrder
					? array()
					: array(
						array(
							'setting_key'   => 'chairmanOrder',
							'setting_value' => wp_json_encode( $this->chairmanOrder ),
							'is_encrypted'  => 0,
						),
					);
			}
			return array() === $this->archivedMonths
				? array()
				: array(
					array(
						'setting_key'   => 'scheduleArchivedMonths',
						'setting_value' => wp_json_encode( $this->archivedMonths ),
						'is_encrypted'  => 0,
					),
				);
		}
		if ( str_ends_with( $table, 'schedule_publications' ) ) {
			return array_values( array_filter( $this->publications, static fn( array $row ): bool => $row['month'] >= $args[1] && $row['month'] <= $args[2] ) );
		}
		if ( str_ends_with( $table, 'schedule_revisions' ) ) {
			if ( str_contains( $sql, 'meeting_week_id IS NULL' ) ) {
				$month = (int) ( $args[1] ?? 0 );
				$year  = (int) ( $args[2] ?? 0 );
				$rows  = array_values(
					array_filter(
						$this->revisions,
						static fn( array $row ): bool =>
							null === ( $row['meeting_week_id'] ?? null )
							&& (int) $row['month'] === $month
							&& (int) $row['year'] === $year
					)
				);
			} elseif ( str_contains( $sql, 'meeting_week_id = %s' ) ) {
				$weekId = (string) ( $args[1] ?? '' );
				$rows   = array_values(
					array_filter(
						$this->revisions,
						static fn( array $row ): bool => (string) ( $row['meeting_week_id'] ?? '' ) === $weekId
					)
				);
			} else {
				$rows = $this->revisions;
			}
			usort(
				$rows,
				static fn( array $left, array $right ): int =>
					( (string) $right['created_at'] <=> (string) $left['created_at'] )
					?: ( (string) $right['id'] <=> (string) $left['id'] )
			);
			if ( str_starts_with( ltrim( $sql ), 'SELECT id FROM' ) ) {
				return array_map( static fn( array $row ): array => array( 'id' => $row['id'] ), $rows );
			}
			return $rows;
		}
		if ( str_ends_with( $table, 'schedule_revision_assignments' ) ) {
			if ( str_contains( $sql, 'WHERE participant_id = %s' ) ) {
				$participantId = (string) ( $args[1] ?? '' );
				$rows          = array_values(
					array_filter(
						$this->revisionAssignments,
						static fn( array $row ): bool => (string) $row['participant_id'] === $participantId
					)
				);
				return array_map(
					static fn( array $row ): array => array(
						'id'          => $row['id'],
						'revision_id' => $row['revision_id'],
					),
					$rows
				);
			}
			$revisionId = (string) ( $args[1] ?? '' );
			$rows       = array_values(
				array_filter(
					$this->revisionAssignments,
					static fn( array $row ): bool => (string) $row['revision_id'] === $revisionId
				)
			);
			usort( $rows, static fn( array $left, array $right ): int => (string) $left['id'] <=> (string) $right['id'] );
			return $rows;
		}
		if ( str_ends_with( $table, 'meeting_weeks' ) ) {
			if ( str_contains( $sql, 'ORDER BY year,month,id LIMIT 12001' ) && ! str_contains( $sql, 'WHERE' ) ) {
				return $this->weeks;
			}
			if ( str_contains( $sql, 'ORDER BY year,month,id LIMIT 3001' ) && ! str_contains( $sql, 'WHERE' ) ) {
				return $this->weeks;
			}
			if ( str_contains( $sql, 'WHERE year BETWEEN' ) ) {
				$minimum = (int) ( $args[1] ?? 0 );
				$maximum = (int) ( $args[2] ?? 0 );
				return array_values(
					array_filter(
						$this->weeks,
						static fn( array $row ): bool => (int) $row['year'] >= $minimum && (int) $row['year'] <= $maximum
					)
				);
			}
			if ( str_contains( $sql, 'OR (month = %d AND year = %d)' ) ) {
				$firstMonth  = (int) ( $args[1] ?? 0 );
				$firstYear   = (int) ( $args[2] ?? 0 );
				$secondMonth = (int) ( $args[3] ?? 0 );
				$secondYear  = (int) ( $args[4] ?? 0 );
				return array_values(
					array_filter(
						$this->weeks,
						static fn( array $row ): bool =>
							( (int) $row['month'] === $firstMonth && (int) $row['year'] === $firstYear )
							|| ( (int) $row['month'] === $secondMonth && (int) $row['year'] === $secondYear )
					)
				);
			}
			$month = (int) ( $args[1] ?? 0 );
			$year  = (int) ( $args[2] ?? 0 );
			return $this->weeksForPeriod( $month, $year );
		}
		if ( str_ends_with( $table, 'meeting_parts' ) ) {
			if ( str_contains( $sql, 'meeting_week_id IN (' ) ) {
				$weekIds = array_map( 'strval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->parts,
						static fn( array $row ): bool => in_array( (string) $row['meeting_week_id'], $weekIds, true )
					)
				);
			}
			if ( str_contains( $sql, 'INNER JOIN %i w' ) ) {
				$month   = (int) ( $args[2] ?? 0 );
				$year    = (int) ( $args[3] ?? 0 );
				$weekIds = array_fill_keys( array_column( $this->weeksForPeriod( $month, $year ), 'id' ), true );
				return array_values(
					array_filter(
						$this->parts,
						static fn( array $row ): bool => isset( $weekIds[ (string) $row['meeting_week_id'] ] )
					)
				);
			}
			if ( str_contains( $sql, 'WHERE meeting_week_id = %s' ) ) {
				$weekId = (string) ( $args[1] ?? '' );
				return array_values(
					array_filter(
						$this->parts,
						static fn( array $row ): bool => (string) $row['meeting_week_id'] === $weekId
					)
				);
			}
		}
		if ( str_ends_with( $table, 'assignments' ) ) {
			if ( str_contains( $sql, 'SELECT a.participant_id,a.role,mp.meeting_week_id,mp.title,mp.part_number,p.first_name,p.last_name' ) ) {
				preg_match( '/mp\\.meeting_week_id IN \\(([^)]*)\\)/', $sql, $week_match );
				$week_count = substr_count( (string) ( $week_match[1] ?? '' ), '%s' );
				$week_ids   = array_map( 'strval', array_slice( $args, 3, $week_count ) );
				$group_ids  = array_map( 'intval', array_slice( $args, 3 + $week_count ) );
				$rows       = array();
				foreach ( $this->assignments as $assignment ) {
					$part        = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
					$participant = $this->rowById( $this->participants, (string) $assignment['participant_id'] );
					if (
						! is_array( $part )
						|| ! is_array( $participant )
						|| ! in_array( (string) $part['meeting_week_id'], $week_ids, true )
						|| ! in_array( (int) $assignment['group_id'], $group_ids, true )
						|| (
							str_contains( $sql, "mp.part_type IN ('openingComments','concludingComments','chairmanTalk')" )
							&& 'chairman' === (string) ( $assignment['role'] ?? '' )
							&& in_array( (string) ( $part['part_type'] ?? '' ), Schedule::CHAIRMAN_DERIVED_TYPES, true )
						)
					) {
						continue;
					}
					$rows[] = array(
						'participant_id' => $assignment['participant_id'],
						'role'           => $assignment['role'],
						'meeting_week_id' => $part['meeting_week_id'],
						'title'          => $part['title'],
						'part_number'    => $part['part_number'],
						'part_type'      => $part['part_type'],
						'first_name'     => $participant['first_name'],
						'last_name'      => $participant['last_name'],
					);
				}
				return $rows;
			}
			if ( str_contains( $sql, 'SELECT DISTINCT a.participant_id' ) ) {
				$weekIds = array_map( 'strval', array_slice( $args, 2 ) );
				$participantIds = array();
				foreach ( $this->assignments as $assignment ) {
					$part = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
					if ( is_array( $part ) && in_array( (string) $part['meeting_week_id'], $weekIds, true ) ) {
						$participantIds[ (string) $assignment['participant_id'] ] = true;
					}
				}
				$ids = array_keys( $participantIds );
				sort( $ids, SORT_STRING );
				return array_map( static fn( string $id ): array => array( 'participant_id' => $id ), $ids );
			}
			if ( str_contains( $sql, 'MAX(a.created_at) AS last_assigned_date' ) ) {
				preg_match( '/a\\.participant_id IN \\(([^)]*)\\)/', $sql, $participantMatch );
				preg_match( '/p\\.meeting_week_id NOT IN \\(([^)]*)\\)/', $sql, $cancelledMatch );
				$participantCount = substr_count( (string) ( $participantMatch[1] ?? '' ), '%s' );
				$cancelledCount   = substr_count( (string) ( $cancelledMatch[1] ?? '' ), '%s' );
				$participantIds   = array_map( 'strval', array_slice( $args, 3, $participantCount ) );
				$cancelledWeekIds = 0 === $cancelledCount
					? array()
					: array_map( 'strval', array_slice( $args, 3 + $participantCount + 1 + count( Schedule::CHAIRMAN_DERIVED_TYPES ), $cancelledCount ) );
				preg_match( '/p\.part_type = %s AND p\.meeting_week_id IN \(([^)]*)\)/', $sql, $circuitMatch );
				$circuitCount   = substr_count( (string) ( $circuitMatch[1] ?? '' ), '%s' );
				$circuitWeekIds = 0 === $circuitCount
					? array()
					: array_map( 'strval', array_slice( $args, -$circuitCount ) );
				$latest         = array();
				foreach ( $this->assignments as $assignment ) {
					$participantId = (string) $assignment['participant_id'];
					$part          = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
					if ( ! in_array( $participantId, $participantIds, true ) || ! is_array( $part ) ) {
						continue;
					}
					$week = $this->rowById( $this->weeks, (string) $part['meeting_week_id'] );
					if ( ! is_array( $week ) || in_array( (string) $part['meeting_week_id'], $cancelledWeekIds, true ) ) {
						continue;
					}
					if (
						'chairman' === ( $assignment['role'] ?? null )
						&& in_array( $part['part_type'] ?? null, Schedule::CHAIRMAN_DERIVED_TYPES, true )
					) {
						continue;
					}
					if ( 'cbs' === ( $part['part_type'] ?? null ) && in_array( (string) $part['meeting_week_id'], $circuitWeekIds, true ) ) {
						continue;
					}
					$createdAt = (string) $assignment['created_at'];
					if ( ! isset( $latest[ $participantId ] ) || $createdAt > $latest[ $participantId ] ) {
						$latest[ $participantId ] = $createdAt;
					}
				}
				return array_map(
					static fn( string $participantId, string $createdAt ): array => array(
						'participant_id'     => $participantId,
						'last_assigned_date' => $createdAt,
					),
					array_keys( $latest ),
					array_values( $latest )
				);
			}
			if ( str_contains( $sql, 'WHERE meeting_part_id = %s AND classroom = %s AND role = %s' ) ) {
				$partId    = (string) ( $args[1] ?? '' );
				$classroom = (string) ( $args[2] ?? 'main' );
				$role      = (string) ( $args[3] ?? '' );
				return array_values(
					array_filter(
						$this->assignments,
						static fn( array $row ): bool =>
							(string) $row['meeting_part_id'] === $partId
							&& (string) ( $row['classroom'] ?? 'main' ) === $classroom
							&& (string) $row['role'] === $role
					)
				);
			}
			if ( str_contains( $sql, 'WHERE meeting_part_id = %s AND role = %s' ) ) {
				$partId = (string) ( $args[1] ?? '' );
				$role   = (string) ( $args[2] ?? '' );
				return array_values(
					array_filter(
						$this->assignments,
						static fn( array $row ): bool =>
							(string) $row['meeting_part_id'] === $partId
							&& (string) $row['role'] === $role
					)
				);
			}
			if ( str_contains( $sql, 'meeting_part_id IN (' ) && ! str_contains( $sql, 'INNER JOIN' ) ) {
				$partIds = array_map( 'strval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->assignments,
						static fn( array $row ): bool => in_array( (string) $row['meeting_part_id'], $partIds, true )
					)
				);
			}
			if ( 1 === preg_match( '/^SELECT ([a-z_,]+) FROM %i WHERE meeting_part_id = %s ORDER BY/', $sql, $columns ) ) {
				$selected = array_flip( explode( ',', $columns[1] ) );
				return array_values(
					array_map(
						static fn( array $row ): array => array_intersect_key( $row, $selected ),
						array_filter( $this->assignments, static fn( array $row ): bool => (string) $row['meeting_part_id'] === (string) $args[1] )
					)
				);
			}
			if ( str_contains( $sql, 'INNER JOIN %i p' ) && str_contains( $sql, 'INNER JOIN %i w' ) ) {
				$month = (int) ( $args[3] ?? 0 );
				$year  = (int) ( $args[4] ?? 0 );
				return $this->assignmentsForPeriod( $month, $year );
			}
			if ( str_contains( $sql, 'p.meeting_week_id = %s' ) || str_contains( $sql, 'mp.meeting_week_id = %s' ) ) {
				$weekId             = str_contains( $sql, 'SELECT a.*, p.first_name' )
					? (string) ( $args[3] ?? '' )
					: (string) ( $args[2] ?? '' );
				$excludedAssignment = str_contains( $sql, 'a.id <> %s' )
					? (string) ( $args[3] ?? '' )
					: null;
				$rows               = $this->assignmentRowsForWeek( $weekId, $sql, $excludedAssignment );
				if ( str_contains( $sql, 'SELECT a.*, p.first_name' ) ) {
					return array_map(
						function ( array $assignment ): array {
							$participant = $this->rowById( $this->participants, (string) ( $assignment['participant_id'] ?? '' ) );
							return array_merge(
								$assignment,
								array(
									'first_name'       => $participant['first_name'] ?? null,
									'last_name'        => $participant['last_name'] ?? null,
									'gender'           => $participant['gender'] ?? null,
									'current_group_id' => $participant['group_id'] ?? null,
								)
							);
						},
						$rows
					);
				}
				return $rows;
			}
			if ( str_contains( $sql, 'p.meeting_week_id IN (' ) ) {
				preg_match( '/p\.meeting_week_id IN \(([^)]*)\)/', $sql, $weekMatch );
				$weekCount     = substr_count( (string) ( $weekMatch[1] ?? '' ), '%s' );
				$weekIds       = array_map( 'strval', array_slice( $args, 2, $weekCount ) );
				$participantIds = null;
				if ( str_contains( $sql, 'a.participant_id = %s' ) ) {
					$participantIds = array( (string) end( $args ) );
				} elseif ( preg_match( '/a\.participant_id IN \(([^)]*)\)/', $sql, $participantMatch ) ) {
					$participantCount = substr_count( (string) $participantMatch[1], '%s' );
					$participantIds   = array_map( 'strval', array_slice( $args, 2 + $weekCount, $participantCount ) );
				}
				$rows = array();
				foreach ( $this->assignments as $assignment ) {
					$part = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
					if ( ! is_array( $part ) || ! in_array( (string) $part['meeting_week_id'], $weekIds, true ) ) {
						continue;
					}
					if ( null !== $participantIds && ! in_array( (string) $assignment['participant_id'], $participantIds, true ) ) {
						continue;
					}
					$rows[] = ( str_contains( $sql, 'a.classroom' ) ? array( 'classroom' => $assignment['classroom'] ) : array() )
						+ ( str_contains( $sql, 'a.meeting_part_id' ) ? array( 'meeting_part_id' => $assignment['meeting_part_id'] ) : array() )
						+ array(
						'id'             => $assignment['id'],
						'assignment_id'  => $assignment['id'],
						'participant_id'  => $assignment['participant_id'],
						'role'            => $assignment['role'],
						'created_at'      => $assignment['created_at'],
						'part_type'       => $part['part_type'],
						'section'         => $part['section'],
						'part_number'     => $part['part_number'],
						'title'           => $part['title'],
						'meeting_week_id' => $part['meeting_week_id'],
					);
				}
				return $rows;
			}
		}
		if ( str_ends_with( $table, 'participants' ) ) {
			if ( str_contains( $sql, 'WHERE id IN (' ) ) {
				$ids  = array_map( 'strval', array_slice( $args, 1 ) );
				$rows = array_values(
					array_filter(
						$this->participants,
						static fn( array $row ): bool => in_array( (string) $row['id'], $ids, true )
					)
				);
				usort( $rows, static fn( array $left, array $right ): int => (string) $left['id'] <=> (string) $right['id'] );
				return $rows;
			}
			if ( str_contains( $sql, 'SELECT id FROM' ) && str_contains( $sql, 'group_id IN (' ) ) {
				$groupIds = array_map( 'intval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->participants,
						static fn( array $row ): bool => in_array( (int) $row['group_id'], $groupIds, true )
					)
				);
			}
			if ( str_contains( $sql, 'active = 1' ) && str_contains( $sql, 'recommendation_percentage > 0' ) ) {
				$groupIds = array_map( 'intval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->participants,
						static fn( array $row ): bool =>
						! empty( $row['active'] )
						&& (int) ( $row['recommendation_percentage'] ?? 0 ) > 0
						&& in_array( (int) $row['group_id'], $groupIds, true )
					)
				);
			}
			if ( str_contains( $sql, 'active = 1' ) && str_contains( $sql, 'group_id IN (' ) ) {
				$groupIds = array_map( 'intval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->participants,
						static fn( array $row ): bool =>
							! empty( $row['active'] )
							&& in_array( (int) $row['group_id'], $groupIds, true )
					)
				);
			}
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			if ( str_contains( $sql, 'meeting_week_id IN (' ) ) {
				$week_ids = array_map( 'strval', array_slice( $args, 1 ) );
				return array_values(
					array_filter(
						$this->supportAssignments,
						static fn( array $row ): bool => in_array( (string) ( $row['meeting_week_id'] ?? '' ), $week_ids, true )
					)
				);
			}
			return array();
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $format = ARRAY_A ): ?array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );
		$id              = (string) ( $args[1] ?? '' );
		if ( str_ends_with( $table, 'schedule_revisions' ) ) {
			return $this->rowById( $this->revisions, $id );
		}
		if ( str_ends_with( $table, 'meeting_weeks' ) ) {
			return $this->rowById( $this->weeks, $id );
		}
		if ( str_ends_with( $table, 'meeting_parts' ) ) {
			return $this->rowById( $this->parts, $id );
		}
		if ( str_ends_with( $table, 'participants' ) ) {
			return $this->rowById( $this->participants, $id );
		}
		if ( str_ends_with( $table, 'assignments' ) ) {
			$assignmentId = str_contains( $sql, 'INNER JOIN %i p' )
				? (string) ( $args[2] ?? '' )
				: $id;
			$assignment   = $this->rowById( $this->assignments, $assignmentId );
			if ( ! is_array( $assignment ) || ! str_contains( $sql, 'INNER JOIN %i p' ) ) {
				return $assignment;
			}
			$participant = $this->rowById( $this->participants, (string) $assignment['participant_id'] );
			return is_array( $participant )
				? array_merge(
					$assignment,
					array(
						'first_name' => $participant['first_name'],
						'last_name'  => $participant['last_name'],
						'gender'     => $participant['gender'],
						'current_group_id' => $participant['group_id'],
					)
				)
				: null;
		}
		if ( str_ends_with( $table, 'settings' ) ) {
			return null !== $this->classroomCount && 'classroomCount' === $id
				? array(
					'setting_value' => (string) $this->classroomCount,
					'is_encrypted'  => 0,
				)
				: null;
		}
		return null;
	}

	public function query( string $query ): int|false {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$control         = strtoupper( trim( $sql ) );
		if ( 'START TRANSACTION' === $control ) {
			$this->transactionSnapshot = $this->snapshot();
			return 1;
		}
		if ( 'COMMIT' === $control ) {
			$this->transactionSnapshot = null;
			return 1;
		}
		if ( 'ROLLBACK' === $control ) {
			if ( is_array( $this->transactionSnapshot ) ) {
				$this->restoreSnapshot( $this->transactionSnapshot );
			}
			$this->transactionSnapshot = null;
			return 1;
		}
		if (
			str_starts_with( $control, 'SAVEPOINT ' )
			|| str_starts_with( $control, 'RELEASE SAVEPOINT ' )
			|| str_starts_with( $control, 'ROLLBACK TO SAVEPOINT ' )
		) {
			return 1;
		}
		if ( str_starts_with( $control, 'DELETE FROM %I WHERE MEETING_PART_ID IN (' ) ) {
			$partIds          = array_map( 'strval', array_slice( $args, 1 ) );
			$before           = count( $this->assignments );
			$this->assignments = array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool => ! in_array( (string) $row['meeting_part_id'], $partIds, true )
				)
			);
			return $before - count( $this->assignments );
		}
		if ( str_starts_with( $control, 'DELETE A FROM %I A' ) ) {
			$month             = (int) ( $args[3] ?? 0 );
			$year              = (int) ( $args[4] ?? 0 );
			$before            = count( $this->assignments );
			$partIds           = array_fill_keys( array_column( $this->partsForPeriod( $month, $year ), 'id' ), true );
			$this->assignments = array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool => ! isset( $partIds[ (string) $row['meeting_part_id'] ] )
				)
			);
			return $before - count( $this->assignments );
		}
		if ( str_starts_with( $sql, 'UPDATE %i SET last_assigned_date = CASE id ' ) ) {
			$table = (string) ( $args[0] ?? '' );
			if ( ! str_ends_with( $table, 'participants' ) ) {
				return false;
			}
			preg_match_all( '/WHEN %s THEN (NULL|%s)/', $sql, $matches );
			$argIndex = 1;
			$updates  = array();
			foreach ( $matches[1] as $thenToken ) {
				$pid = (string) $args[ $argIndex++ ];
				if ( 'NULL' === $thenToken ) {
					$updates[ $pid ] = null;
				} else {
					$updates[ $pid ] = (string) $args[ $argIndex++ ];
				}
			}
			$updated = 0;
			foreach ( $this->participants as &$participant ) {
				$pid = (string) $participant['id'];
				if ( array_key_exists( $pid, $updates ) ) {
					$participant['last_assigned_date'] = $updates[ $pid ];
					++$updated;
				}
			}
			unset( $participant );
			return $updated;
		}
		if ( str_starts_with( $sql, 'INSERT INTO %i (id, meeting_part_id, participant_id, group_id, classroom, role, same_week_conflict_override, is_draft, created_by, created_at, updated_at) VALUES ' ) ) {
			$table = (string) ( $args[0] ?? '' );
			if ( ! str_ends_with( $table, 'assignments' ) ) {
				return false;
			}
			preg_match_all( '/\(%s, %s, %s, %d, %s, %s, %d, %d, (NULL|%d), %s, (NULL|%s)\)/', $sql, $matches, PREG_SET_ORDER );
			$argIndex = 1;
			$inserted = 0;
			foreach ( $matches as $tuple ) {
				$row = array(
					'id'                          => (string) $args[ $argIndex++ ],
					'meeting_part_id'             => (string) $args[ $argIndex++ ],
					'participant_id'              => (string) $args[ $argIndex++ ],
					'group_id'                    => (int) $args[ $argIndex++ ],
					'classroom'                   => (string) $args[ $argIndex++ ],
					'role'                        => (string) $args[ $argIndex++ ],
					'same_week_conflict_override' => (int) $args[ $argIndex++ ],
					'is_draft'                    => (int) $args[ $argIndex++ ],
				);
				if ( '%d' === $tuple[1] ) {
					$row['created_by'] = (int) $args[ $argIndex++ ];
				}
				$row['created_at'] = (string) $args[ $argIndex++ ];
				if ( '%s' === $tuple[2] ) {
					$row['updated_at'] = (string) $args[ $argIndex++ ];
				}
				if ( $this->corruptRestoredAssignmentMetadata ) {
					$row['updated_at'] = '2099-12-31 23:59:59';
				}
				$this->assignments[] = $row;
				++$inserted;
			}
			return $inserted;
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'schedule_revisions' ) ) {
			$this->revisions[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'schedule_revision_assignments' ) ) {
			$this->revisionAssignments[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'meeting_parts' ) ) {
			$this->parts[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'assignments' ) ) {
			if ( $this->corruptRestoredAssignmentMetadata ) {
				$data['updated_at'] = '2099-12-31 23:59:59';
			}
			$this->assignments[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'audit_log' ) ) {
			if ( $this->failAuditInsert ) {
				$this->last_error = 'forced audit insert failure';
				return false;
			}
			$this->audits[] = $data;
			++$this->insert_id;
			return 1;
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 * @param list<string>        $formats
	 * @param list<string>        $whereFormats
	 */
	public function update(
		string $table,
		array $data,
		array $where,
		array $formats = array(),
		array $whereFormats = array()
	): int|false {
		unset( $formats, $whereFormats );
		if ( str_ends_with( $table, 'schedule_revisions' ) ) {
			$updated = 0;
			foreach ( $this->revisions as &$revision ) {
				$matches = true;
				foreach ( $where as $key => $value ) {
					if ( (string) ( $revision[ $key ] ?? '' ) !== (string) $value ) {
						$matches = false;
						break;
					}
				}
				if ( $matches ) {
					$revision = array_merge( $revision, $data );
					++$updated;
				}
			}
			unset( $revision );
			return $updated;
		}
		if ( str_ends_with( $table, 'assignments' ) ) {
			foreach ( $this->assignments as &$assignment ) {
				if ( (string) $assignment['id'] === (string) ( $where['id'] ?? '' ) ) {
					$assignment = array_merge( $assignment, $data );
					unset( $assignment );
					return 1;
				}
			}
			unset( $assignment );
			return 0;
		}
		if ( str_ends_with( $table, 'meeting_parts' ) ) {
			$updated = 0;
			foreach ( $this->parts as &$part ) {
				$matches = true;
				foreach ( $where as $key => $value ) {
					if ( (string) ( $part[ $key ] ?? '' ) !== (string) $value ) {
						$matches = false;
						break;
					}
				}
				if ( $matches ) {
					$part = array_merge( $part, $data );
					++$updated;
				}
			}
			unset( $part );
			return $updated;
		}
		if ( ! str_ends_with( $table, 'participants' ) ) {
			return false;
		}
		foreach ( $this->participants as &$participant ) {
			if ( (string) $participant['id'] === (string) ( $where['id'] ?? '' ) ) {
				$participant = array_merge( $participant, $data );
				unset( $participant );
				return 1;
			}
		}
		unset( $participant );
		return 0;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		$property = match ( true ) {
			str_ends_with( $table, 'schedule_revision_assignments' ) => 'revisionAssignments',
			str_ends_with( $table, 'schedule_revisions' ) => 'revisions',
			str_ends_with( $table, 'assignments' ) => 'assignments',
			str_ends_with( $table, 'meeting_parts' ) => 'parts',
			default => null,
		};
		if ( null === $property ) {
			return false;
		}
		$before            = count( $this->{$property} );
		$this->{$property} = array_values(
			array_filter(
				$this->{$property},
				static function ( array $row ) use ( $where ): bool {
					foreach ( $where as $key => $value ) {
						if ( (string) ( $row[ $key ] ?? '' ) !== (string) $value ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		return $before - count( $this->{$property} );
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/\\/\\*clm-test:(\\d+)\\*\\/$/', $query, $match ) ) {
			return array( $query, array() );
		}
		$call = $this->prepared[ (int) $match[1] ];
		return array( $call['query'], $call['args'] );
	}

	/**
	 * @param list<string> $types Configured cancelling event types.
	 * @return list<array<string,mixed>>
	 */
	private function matchingEvents( array $types, string $rangeStart, string $rangeEnd ): array {
		$events = array_values(
			array_filter(
				$this->events,
				static fn( array $event ): bool =>
					in_array( (string) ( $event['type'] ?? '' ), $types, true )
					&& (string) ( $event['start_date'] ?? '' ) <= $rangeEnd
					&& (string) ( $event['end_date'] ?? '' ) >= $rangeStart
			)
		);
		usort(
			$events,
			static fn( array $left, array $right ): int =>
				( (string) $left['start_date'] <=> (string) $right['start_date'] )
				?: ( (string) $left['end_date'] <=> (string) $right['end_date'] )
				?: ( (string) $left['id'] <=> (string) $right['id'] )
		);
		return $events;
	}

	/** @return list<array<string,mixed>> */
	private function weeksForPeriod( int $month, int $year ): array {
		return array_values(
			array_filter(
				$this->weeks,
				static fn( array $row ): bool => (int) $row['month'] === $month && (int) $row['year'] === $year
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function partsForPeriod( int $month, int $year ): array {
		$weekIds = array_fill_keys( array_column( $this->weeksForPeriod( $month, $year ), 'id' ), true );
		return array_values(
			array_filter(
				$this->parts,
				static fn( array $row ): bool => isset( $weekIds[ (string) $row['meeting_week_id'] ] )
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function assignmentsForPeriod( int $month, int $year ): array {
		$partIds = array_fill_keys( array_column( $this->partsForPeriod( $month, $year ), 'id' ), true );
		return array_values(
			array_filter(
				$this->assignments,
				static fn( array $row ): bool => isset( $partIds[ (string) $row['meeting_part_id'] ] )
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function assignmentRowsForWeek( string $weekId, string $sql, ?string $excludedAssignment = null ): array {
		$partIds = array_fill_keys(
			array_column(
				array_values(
					array_filter(
						$this->parts,
						static fn( array $row ): bool => (string) $row['meeting_week_id'] === $weekId
					)
				),
				'id'
			),
			true
		);
		$rows    = array_values(
			array_filter(
				$this->assignments,
				static fn( array $row ): bool =>
					isset( $partIds[ (string) $row['meeting_part_id'] ] )
					&& ( null === $excludedAssignment || (string) $row['id'] !== $excludedAssignment )
			)
		);
		if ( str_contains( $sql, 'a.participant_id,a.role,p.part_type' ) || str_contains( $sql, 'mp.part_type' ) ) {
			return array_map(
				function ( array $assignment ) use ( $sql ): array {
					$part = $this->rowById( $this->parts, (string) $assignment['meeting_part_id'] );
					$row  = array(
						'id'              => $assignment['id'],
						'participant_id'  => $assignment['participant_id'],
						'role'            => $assignment['role'],
						'part_type'       => $part['part_type'],
						'section'         => $part['section'],
						'title'           => $part['title'],
						'meeting_week_id' => $part['meeting_week_id'],
					);
					// As in MySQL, only a query that asks for the classroom gets it.
					return str_contains( $sql, 'a.classroom' ) ? $row + array( 'classroom' => $assignment['classroom'] ) : $row;
				},
				$rows
			);
		}
		return $rows;
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return array<string,mixed>|null
	 */
	private function rowById( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( (string) ( $row['id'] ?? '' ) === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return list<int>
	 */
	private function distinctGroupIds( array $rows ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ (int) ( $row['group_id'] ?? 0 ) ] = true;
		}
		unset( $groups[0] );
		$group_ids = array_map( 'intval', array_keys( $groups ) );
		sort( $group_ids, SORT_NUMERIC );
		return $group_ids;
	}

	/** @return array<string,mixed> */
	private function snapshot(): array {
		return array(
			'parts'               => $this->parts,
			'assignments'         => $this->assignments,
			'supportAssignments'  => $this->supportAssignments,
			'supportRevisionAssignments' => $this->supportRevisionAssignments,
			'participants'        => $this->participants,
			'revisions'           => $this->revisions,
			'revisionAssignments' => $this->revisionAssignments,
			'audits'              => $this->audits,
		);
	}

	/** @param array<string,mixed> $snapshot */
	private function restoreSnapshot( array $snapshot ): void {
		$this->parts               = $snapshot['parts'];
		$this->assignments         = $snapshot['assignments'];
		$this->supportAssignments  = $snapshot['supportAssignments'];
		$this->supportRevisionAssignments = $snapshot['supportRevisionAssignments'];
		$this->participants        = $snapshot['participants'];
		$this->revisions           = $snapshot['revisions'];
		$this->revisionAssignments = $snapshot['revisionAssignments'];
		$this->audits              = $snapshot['audits'];
	}
}

final class ScheduleRevisionWorkflowTest extends TestCase {
	private const USER_ID        = 941;
	private const GENERATED_UUID = '123e4567-e89b-42d3-a456-426614174000';

	private mixed $originalWpdb;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	private ScheduleRevisionWorkflowWpdb $wpdb;
	private ReflectionMethod $monthStateHashes;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		foreach (
			array(
				'clm_test_current_user_id',
				'clm_test_users',
				'clm_test_filters',
				'clm_test_ssl',
				'clm_test_session_token',
				'clm_test_user_meta',
				'clm_test_user_meta_updates',
				'clm_test_uuid_counter',
				'clm_test_now',
			) as $key
		) {
			$this->originalGlobals[ $key ] = $GLOBALS[ $key ] ?? null;
		}

		$this->wpdb = new ScheduleRevisionWorkflowWpdb();
		$this->seedBaseSchedule();
		$GLOBALS['wpdb']                            = $this->wpdb;
		$GLOBALS['clm_test_current_user_id']        = self::USER_ID;
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array( Capabilities::ROLE_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE         => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			)
		);
		$GLOBALS['clm_test_ssl']                    = true;
		$GLOBALS['clm_test_session_token']          = 'schedule-revision-session';
		$GLOBALS['clm_test_uuid_counter']           = 0;
		Access::refresh_user_groups( self::USER_ID );
		$this->monthStateHashes = new ReflectionMethod( Schedule::class, 'month_state_hashes' );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		foreach ( $this->originalGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		unset( $GLOBALS['clm_test_uuid_counter'] );
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array() );
	}

	public function test_comparison_months_lists_sorted_canonical_active_periods_once(): void {
		$this->wpdb->weeks[] = $this->week( 'week-september-crossover', 'SEPTEMBER 3', 'PSALMS 85-87', 9, 2026 );
		$this->wpdb->weeks[] = $this->week( 'week-september', 'SEPTEMBER 10', 'PSALMS 88-89', 9, 2026 );
		$this->wpdb->weeks[] = $this->week( 'week-august-second', 'AUGUST 10-16', 'JEREMIAH 24-26', 8, 2026 );

		$result = Schedule::comparison_months();

		self::assertSame( array( '2026-07', '2026-08', '2026-09' ), $result['months'] );
		self::assertNotEmpty(
			array_filter(
				$this->wpdb->queries,
				static fn( string $query ): bool => str_contains(
					$query,
					'SELECT id,week_date,month,year FROM %i ORDER BY year,month,id LIMIT 12001'
				)
			)
		);
	}

	public function test_comparison_months_fails_closed_for_unresolved_or_excessive_week_history(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-invalid', 'NOT A WORKBOOK WEEK', 'UNKNOWN', 8, 2026 ),
		);
		try {
			Schedule::comparison_months();
			self::fail( 'Expected an unresolved week to abort schedule-month discovery.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'comparison month', $error->getMessage() );
		}

		$this->wpdb->weeks = array_fill(
			0,
			12001,
			$this->week( 'week-overflow', 'AUGUST 3-9', 'JEREMIAH 22-23', 8, 2026 )
		);
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'too large' );
		Schedule::comparison_months();
	}

	public function test_month_comparison_returns_scoped_minimized_archived_and_active_assignments(): void {
		$this->wpdb->archivedMonths = array( '2026-07' );
		$foreign_part               = $this->part( 'part-july-foreign', 'week-july', 5, 'Foreign assignment', 'talk', 'treasures' );
		$foreign_participant        = $this->participant( 'participant-foreign', 'Hidden', 'Person' );
		$foreign_participant['group_id'] = 2;
		$this->wpdb->parts[]             = $foreign_part;
		$this->wpdb->participants[]      = $foreign_participant;
		$foreign_assignment              = $this->liveAssignment(
			'assignment-foreign',
			'part-july-foreign',
			'participant-foreign',
			'speaker',
			self::USER_ID
		);
		$foreign_assignment['group_id']  = 2;
		$this->wpdb->assignments[]       = $foreign_assignment;
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['group_id'] = 2;
			}
		}
		unset( $participant );

		$result = Schedule::compare_months( '2026-07', '2026-08' );

		self::assertSame(
			array(
				'key'      => '2026-07',
				'label'    => 'July 2026',
				'archived' => true,
			),
			$result['left']
		);
		self::assertSame(
			array(
				'key'      => '2026-08',
				'label'    => 'August 2026',
				'archived' => false,
			),
			$result['right']
		);
		self::assertSame(
			array( 'participant-one', 'participant-two', 'participant-three' ),
			array_column( $result['participants'], 'id' )
		);
		self::assertSame( array( 'id', 'name', 'left', 'right' ), array_keys( $result['participants'][0] ) );
		self::assertSame(
			array(
				array(
					'date'      => '2026-07-09',
					'weekLabel' => 'JULY 6-12',
					'partTitle' => 'Bible Reading',
					'role'      => 'student',
				),
			),
			$result['participants'][0]['left']
		);
		self::assertSame( array(), $result['participants'][0]['right'] );
		self::assertSame( 'participant-one', $result['participants'][0]['id'], 'Historical ownership must survive a current group move.' );
		self::assertSame( 'Gamma Three', $result['participants'][2]['name'] );
		self::assertSame( '2026-08-06', $result['participants'][2]['right'][0]['date'] );
		self::assertNotContains( 'participant-foreign', array_column( $result['participants'], 'id' ) );
	}

	public function test_resaving_the_same_moved_assignee_preserves_the_assignment_owner(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['group_id'] = 2;
			}
		}
		unset( $participant );
		$this->wpdb->authorizedGroups = array( 1, 2 );
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array() );
		Access::refresh_user_groups( self::USER_ID );

		$result = Schedule::update_assignment(
			'assignment-july-manual',
			array( 'participantId' => 'participant-one' )
		);

		$stored = array_column( $this->wpdb->assignments, null, 'id' )['assignment-july-manual'];
		self::assertSame( 1, $stored['group_id'] );
		self::assertSame( 1, $result['participant']['groupId'] );
		self::assertNull( $result['participant']['currentGroupId'] );
		self::assertFalse( $result['participant']['isCurrentGroupMember'] );
		self::assertSame( 1, $this->wpdb->audits[0]['actor_group_id'] );

		$this->wpdb->participants[0]['group_id'] = 1;
		$cache->setValue( null, array() );
		Access::refresh_user_groups( self::USER_ID );
		$current = Schedule::assignment( 'assignment-july-manual' );
		self::assertSame( 1, $current['participant']['currentGroupId'] );
		self::assertTrue( $current['participant']['isCurrentGroupMember'] );
	}

	public function test_month_comparison_rejects_malformed_out_of_range_and_identical_periods(): void {
		foreach (
			array(
				array( '2026-7', '2026-08' ),
				array( '1999-12', '2026-08' ),
				array( '2026-08', '2026-08' ),
			) as $periods
		) {
			try {
				Schedule::compare_months( $periods[0], $periods[1] );
				self::fail( 'Expected invalid comparison periods to be rejected.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
	}

	public function test_month_comparison_collapses_synchronized_chairman_rows_into_one_duty(): void {
		$this->wpdb->parts = array(
			$this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-july-opening', 'week-july', 1, 'Opening Comments', 'openingComments', 'treasures' ),
			$this->part( 'part-july-concluding', 'week-july', 16, 'Concluding Comments', 'concludingComments', 'living' ),
		);
		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-july-chairman', 'part-july-chairman', 'participant-one', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-opening', 'part-july-opening', 'participant-one', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-concluding', 'part-july-concluding', 'participant-one', 'chairman', self::USER_ID ),
		);

		$result      = Schedule::compare_months( '2026-07', '2026-08' );
		$participant = $result['participants'][0];

		self::assertSame( 'participant-one', $participant['id'] );
		self::assertSame(
			array(
				array(
					'date'      => '2026-07-09',
					'weekLabel' => 'JULY 6-12',
					'partTitle' => 'Chairman',
					'role'      => 'chairman',
				),
			),
			$participant['left']
		);
		self::assertSame( array(), $participant['right'] );
	}

	/** The counselor is stored on the chairman part, but is not the chairman. */
	public function test_month_comparison_and_candidate_history_name_a_counselor_after_the_role(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-chairman', 'part-july-chairman', 'participant-two', 'chairman', self::USER_ID );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-three', 'counselor', self::USER_ID, 'aux_1' );

		$july = array_column( Schedule::compare_months( '2026-07', '2026-08' )['participants'], 'left', 'id' );
		self::assertSame( array( 'Auxiliary Classroom Counselor', 'counselor' ), array( $july['participant-three'][0]['partTitle'], $july['participant-three'][0]['role'] ) );
		self::assertSame( 'Chairman', $july['participant-two'][0]['partTitle'] );

		$candidates = array_column( Schedule::eligible_candidates( 'part-july-reading', 'student', true, 'aux_1' ), null, 'id' );
		self::assertSame(
			array(
				array(
					'title' => 'Auxiliary Classroom Counselor',
					'role'  => 'counselor',
				),
			),
			$candidates['participant-three']['assignmentContext']['currentWeek']
		);
	}

	public function test_month_comparison_excludes_assignments_from_cancelled_weeks(): void {
		$this->seedCancelledConventionSchedule();

		$result = Schedule::compare_months( '2026-08', '2026-09' );

		self::assertSame( array(), $result['participants'] );
	}

	public function test_month_comparison_uses_the_effective_circuit_visit_date_with_batched_event_reads(): void {
		$this->wpdb->weeks[] = $this->week( 'week-july-second', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 );
		$this->wpdb->parts[] = $this->part( 'part-july-second', 'week-july-second', 3, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-second',
			'part-july-second',
			'participant-three',
			'student',
			self::USER_ID
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit-visit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-07-06',
				'end_date'   => '2026-07-12',
			),
		);

		$result = Schedule::compare_months( '2026-07', '2026-08' );

		self::assertSame( '2026-07-07', $result['participants'][0]['left'][0]['date'] );
		self::assertSame( '2026-07-16', $result['participants'][2]['left'][0]['date'] );
		$event_queries = array_values(
			array_filter(
				$this->wpdb->queries,
				static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' )
			)
		);
		self::assertCount( 2, $event_queries );
	}

	public function test_month_comparison_omits_dormant_cbs_assignments_during_a_circuit_visit(): void {
		foreach ( $this->wpdb->parts as &$part ) {
			if ( 'part-july-reading' === $part['id'] ) {
				$part['part_type'] = 'cbs';
				$part['title']     = 'Congregation Bible Study';
			}
		}
		unset( $part );
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit-visit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-07-06',
				'end_date'   => '2026-07-12',
			),
		);

		$result = Schedule::compare_months( '2026-07', '2026-08' );

		self::assertNotContains( 'participant-one', array_column( $result['participants'], 'id' ) );
		self::assertContains( 'participant-two', array_column( $result['participants'], 'id' ) );
		self::assertContains( 'participant-three', array_column( $result['participants'], 'id' ) );
	}

	public function test_reset_snapshots_and_clears_every_selected_month_assignment_only(): void {
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		$result = Schedule::reset_month_assignments(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $expectedToken,
			)
		);

		self::assertSame( 2, $result['removed'] );
		self::assertSame( self::GENERATED_UUID, $result['revisionId'] );
		self::assertSame( array( 'assignment-august' ), array_column( $this->wpdb->assignments, 'id' ) );
		$monthRevisions = $this->monthRevisions( 7, 2026 );
		$weekRevisions  = $this->weekRevisions( 'week-july' );
		self::assertCount( 1, $monthRevisions );
		self::assertCount( 1, $weekRevisions );
		self::assertSame( 'before_reset', $monthRevisions[0]['action'] );
		self::assertSame( 'before_reset', $weekRevisions[0]['action'] );
		self::assertSame( 4, $monthRevisions[0]['format_version'] );
		self::assertSame( 2, $monthRevisions[0]['assignment_count'] );
		$monthRevisionAssignments = $this->revisionAssignmentsFor( (string) $monthRevisions[0]['id'] );
		self::assertEqualsCanonicalizing(
			array( 'assignment-july-manual', 'assignment-july-auto' ),
			array_column( $monthRevisionAssignments, 'assignment_id' )
		);
		self::assertSame( array( 0, 0 ), array_column( $monthRevisionAssignments, 'same_week_conflict_override' ) );
		self::assertSame( 'schedule.month.reset', $this->wpdb->audits[0]['action_name'] );

		$participantLock = null;
		$assignmentLock  = null;
		foreach ( $this->wpdb->queries as $index => $query ) {
			if ( null === $participantLock && str_contains( $query, 'WHERE id IN (' ) && str_contains( $query, 'FOR UPDATE' ) ) {
				$participantLock = $index;
			}
			if ( null === $assignmentLock && str_contains( $query, 'meeting_part_id IN (' ) && str_contains( $query, 'FOR UPDATE' ) ) {
				$assignmentLock = $index;
			}
		}
		self::assertNotNull( $participantLock );
		self::assertNotNull( $assignmentLock );
		self::assertTrue( $participantLock < $assignmentLock, 'Month writes must lock participants before assignment rows.' );
	}

	public function test_week_assignment_history_is_scoped_and_attributes_the_editor(): void {
		$GLOBALS['clm_test_users'][ self::USER_ID ]->display_name = 'Jonah Rowan';
		$augustAssignments = $this->assignmentsForWeek( 'week-august' );

		$result = Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			)
		);

		self::assertSame( 'participant-three', $result['participantId'] );
		self::assertSame( $augustAssignments, $this->assignmentsForWeek( 'week-august' ) );
		self::assertCount( 1, $this->weekRevisions( 'week-july' ) );
		self::assertCount( 0, $this->weekRevisions( 'week-august' ) );
		self::assertCount( 0, $this->monthRevisions( 7, 2026 ) );

		$history = Schedule::week_revisions( 'week-july' );
		self::assertSame( 'week-july', $history['weekId'] );
		self::assertSame( 2, $history['assignmentCount'] );
		self::assertCount( 1, $history['revisions'] );
		self::assertSame( 'before_reassign', $history['revisions'][0]['action'] );
		self::assertSame( 'Jonah Rowan', $history['revisions'][0]['actorName'] );
		self::assertTrue( $history['revisions'][0]['restorable'] );
		self::assertFalse( $history['archived'] );
		self::assertFalse( $history['readOnly'] );

		// Only its own month's archive locks a week.
		$this->wpdb->archivedMonths = array( '2026-08' );
		self::assertFalse( Schedule::week_revisions( 'week-july' )['readOnly'] );
		$this->wpdb->archivedMonths = array( '2026-07' );
		$archived                   = Schedule::week_revisions( 'week-july' );
		self::assertTrue( $archived['archived'] );
		self::assertTrue( $archived['readOnly'] );
		self::assertSame( $history['stateToken'], $archived['stateToken'] );
	}

	public function test_week_history_distinguishes_assigning_an_empty_slot_from_clearing_it(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-new-talk', 'week-july', 5, 'New Talk', 'talk', 'treasures' );

		$assignment = Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-new-talk',
				'participantId'         => 'participant-three',
				'role'                  => 'speaker',
				'expectedAssignmentId'  => null,
				'expectedParticipantId' => null,
			)
		);
		self::assertNotNull( $assignment );

		$result = Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-new-talk',
				'participantId'         => null,
				'role'                  => 'speaker',
				'expectedAssignmentId'  => $assignment['id'],
				'expectedParticipantId' => 'participant-three',
			)
		);

		self::assertNull( $result );
		self::assertEqualsCanonicalizing(
			array( 'before_assign', 'before_clear' ),
			array_column( $this->weekRevisions( 'week-july' ), 'action' )
		);
	}

	public function test_signed_mobile_clear_does_not_weaken_the_wordpress_browser_session_gate(): void {
		$input = array(
			'meetingPartId'         => 'part-july-reading',
			'participantId'         => null,
			'role'                  => 'student',
			'expectedAssignmentId'  => 'assignment-july-manual',
			'expectedParticipantId' => 'participant-one',
		);
		$GLOBALS['clm_test_session_token'] = '';

		try {
			Schedule::revisioned_set_assignment_slot( $input );
			self::fail( 'The ordinary WordPress clear path accepted a request without its browser cookie.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}
		self::assertContains( 'assignment-july-manual', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertSame( array(), $this->weekRevisions( 'week-july' ) );

		$result = Mobile::swap( $input );

		self::assertNull( $result );
		self::assertNotContains( 'assignment-july-manual', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertSame( array( 'before_clear' ), array_column( $this->weekRevisions( 'week-july' ), 'action' ) );
		self::assertContains( 'schedule.assignment.delete', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_mobile_swap_receipt_undoes_exactly_that_change_from_a_signed_device(): void {
		$original = $this->assignmentsForWeek( 'week-july' );
		$receipt  = null;
		Mobile::swap(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			),
			$receipt
		);
		$history = Schedule::week_revisions( 'week-july' );

		self::assertIsArray( $receipt );
		self::assertSame( 'week-july', $receipt['weekId'] );
		self::assertSame( $history['revisions'][0]['id'], $receipt['revisionId'] );
		self::assertSame( $history['stateToken'], $receipt['stateToken'] );

		$GLOBALS['clm_test_session_token'] = '';
		$changed                           = $this->wpdb->assignments;
		try {
			Schedule::restore_week_revision(
				'week-july',
				(string) $receipt['revisionId'],
				array( 'expectedToken' => $receipt['stateToken'] )
			);
			self::fail( 'The ordinary WordPress restore accepted a request without its browser cookie.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}
		self::assertSame( $changed, $this->wpdb->assignments );

		$result = Schedule::restore_mobile_week_revision(
			'week-july',
			(string) $receipt['revisionId'],
			array( 'expectedToken' => $receipt['stateToken'] )
		);

		self::assertSame( $receipt['revisionId'], $result['revisionId'] );
		self::assertNotNull( $result['checkpointRevisionId'] );
		self::assertEqualsCanonicalizing(
			array_map( fn( array $row ): array => $this->assignmentKey( $row ), $original ),
			array_map( fn( array $row ): array => $this->assignmentKey( $row ), $this->assignmentsForWeek( 'week-july' ) )
		);
		$restores = array_values(
			array_filter(
				$this->wpdb->audits,
				static fn( array $audit ): bool => 'schedule.week.revision.restore' === $audit['action_name']
			)
		);
		self::assertCount( 1, $restores );
		self::assertStringContainsString( '"source":"mobile"', (string) $restores[0]['metadata'] );
	}

	public function test_undo_gives_every_restored_row_its_saved_id(): void {
		// A publisher's open "can't do this part" notice names its part by this
		// id, so an undo of another change in the week must not renumber it.
		$original = array_column( $this->assignmentsForWeek( 'week-july' ), 'id', 'meeting_part_id' );
		self::assertNotSame( array(), $original );
		$receipt = null;
		Mobile::swap(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			),
			$receipt
		);
		self::assertIsArray( $receipt );

		Schedule::restore_mobile_week_revision( 'week-july', (string) $receipt['revisionId'], array( 'expectedToken' => $receipt['stateToken'] ) );

		self::assertSame( $original, array_column( $this->assignmentsForWeek( 'week-july' ), 'id', 'meeting_part_id' ) );
		// The ids were checked against the table after the week's rows were removed.
		self::assertNotSame( array(), preg_grep( '/^SELECT id FROM %i WHERE id IN \(/', $this->wpdb->queries ) );
	}

	public function test_a_publishers_open_notice_survives_an_undo_of_another_change_in_the_week(): void {
		$previous_now            = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_now'] = '2026-07-01 09:00:00';
		try {
			// Participant Two said they can't give the talk on Thursday 9 July.
			$this->wpdb->notices[] = array(
				'id'               => 'notice-1',
				'participant_id'   => 'participant-two',
				'kind'             => 'midweek',
				'assignment_id'    => 'assignment-july-auto',
				'occurrence'       => '',
				'occurrence_date'  => '2026-07-09',
				'reason_encrypted' => null,
				'created_at'       => '2026-06-30 08:00:00',
				'withdrawn_at'     => null,
				'handled_at'       => null,
			);
			$listed = static fn(): array => array_column( Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind ), 'id' );
			self::assertSame( array( 'notice-1' ), $listed() );

			// A scheduler changes another part of that week from a phone, then taps Undo.
			$receipt = null;
			Mobile::swap(
				array(
					'meetingPartId'         => 'part-july-reading',
					'participantId'         => 'participant-three',
					'role'                  => 'student',
					'expectedAssignmentId'  => 'assignment-july-manual',
					'expectedParticipantId' => 'participant-one',
				),
				$receipt
			);
			self::assertIsArray( $receipt );
			Schedule::restore_mobile_week_revision( 'week-july', (string) $receipt['revisionId'], array( 'expectedToken' => $receipt['stateToken'] ) );

			// The talk was deleted and inserted again by the undo, with its id: the notice is still listed.
			self::assertSame( array( 'notice-1' ), $listed() );
		} finally {
			$GLOBALS['clm_test_now'] = $previous_now;
		}
	}

	public function test_mobile_undo_receipt_cannot_overwrite_a_later_change(): void {
		$receipt = null;
		Mobile::swap(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			),
			$receipt
		);
		self::assertIsArray( $receipt );
		Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-one',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-three',
			)
		);
		$beforeAssignments = $this->wpdb->assignments;
		$beforeRevisions   = $this->wpdb->revisions;

		try {
			Schedule::restore_mobile_week_revision(
				'week-july',
				(string) $receipt['revisionId'],
				array( 'expectedToken' => $receipt['stateToken'] )
			);
			self::fail( 'An undo receipt overwrote a change made after it was issued.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'stale_schedule_week', $error->error_code() );
		}
		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertSame( $beforeRevisions, $this->wpdb->revisions );
	}

	public function test_mobile_clear_entry_point_rejects_assignment_requests(): void {
		$GLOBALS['clm_test_session_token'] = '';
		$before                            = $this->wpdb->assignments;

		try {
			Schedule::revisioned_clear_mobile_assignment_slot(
				array(
					'meetingPartId'         => 'part-july-reading',
					'participantId'         => 'participant-three',
					'role'                  => 'student',
					'expectedAssignmentId'  => 'assignment-july-manual',
					'expectedParticipantId' => 'participant-one',
				)
			);
			self::fail( 'The mobile clear entry point accepted a participant assignment.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'participant_not_allowed', $error->error_code() );
		}

		self::assertSame( $before, $this->wpdb->assignments );
		self::assertSame( array(), $this->weekRevisions( 'week-july' ) );
	}

	public function test_week_revision_restore_is_reversible_and_never_rewrites_another_week(): void {
		$augustAssignments = $this->assignmentsForWeek( 'week-august' );
		Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			)
		);
		$history    = Schedule::week_revisions( 'week-july' );
		$revisionId = (string) $history['revisions'][0]['id'];

		$result = Schedule::restore_week_revision(
			'week-july',
			$revisionId,
			array( 'expectedToken' => $history['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		self::assertSame( $revisionId, $result['revisionId'] );
		self::assertNotNull( $result['checkpointRevisionId'] );
		self::assertEqualsCanonicalizing(
			array(
				array( 'part-july-reading', 'participant-one', 'student' ),
				array( 'part-july-talk', 'participant-two', 'speaker' ),
			),
			array_map(
				static fn( array $row ): array => array(
					$row['meeting_part_id'],
					$row['participant_id'],
					$row['role'],
				),
				$this->assignmentsForWeek( 'week-july' )
			)
		);
		self::assertSame( $augustAssignments, $this->assignmentsForWeek( 'week-august' ) );
		self::assertCount( 2, $this->weekRevisions( 'week-july' ) );
		self::assertContains( 'schedule.week.revision.restore', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_week_revision_restore_rejects_stale_and_cross_week_requests(): void {
		Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			)
		);
		$staleHistory = Schedule::week_revisions( 'week-july' );
		$revisionId   = (string) $staleHistory['revisions'][0]['id'];

		Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-one',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-three',
			)
		);
		$beforeAssignments = $this->wpdb->assignments;
		$beforeRevisions   = $this->wpdb->revisions;

		try {
			Schedule::restore_week_revision(
				'week-july',
				$revisionId,
				array( 'expectedToken' => $staleHistory['stateToken'] )
			);
			self::fail( 'Expected stale weekly history to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'stale_schedule_week', $error->error_code() );
		}
		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertSame( $beforeRevisions, $this->wpdb->revisions );

		$augustHistory = Schedule::week_revisions( 'week-august' );
		try {
			Schedule::restore_week_revision(
				'week-august',
				$revisionId,
				array( 'expectedToken' => $augustHistory['stateToken'] )
			);
			self::fail( 'Expected a checkpoint owned by another week to be hidden.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
			self::assertSame( 'not_found', $error->error_code() );
		}
		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertSame( $beforeRevisions, $this->wpdb->revisions );
	}

	public function test_week_revision_with_changed_parts_is_visible_but_not_restorable(): void {
		Schedule::revisioned_set_assignment_slot(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-three',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			)
		);
		foreach ( $this->wpdb->parts as &$part ) {
			if ( 'part-july-reading' === $part['id'] ) {
				$part['title'] = 'Updated Bible Reading';
			}
		}
		unset( $part );

		$history = Schedule::week_revisions( 'week-july' );
		self::assertFalse( $history['revisions'][0]['restorable'] );
		$beforeAssignments = $this->wpdb->assignments;

		try {
			Schedule::restore_week_revision(
				'week-july',
				(string) $history['revisions'][0]['id'],
				array( 'expectedToken' => $history['stateToken'] )
			);
			self::fail( 'Expected a structurally incompatible weekly checkpoint to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'revision_structure_changed', $error->error_code() );
		}
		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
	}

	public function test_boundary_week_has_one_owner_across_board_state_reset_and_revision(): void {
		$this->wpdb->weeks[] = $this->week( 'week-september-3', 'SEPTEMBER 3', 'EZEKIEL 1-3', 9, 2026 );
		$this->wpdb->parts[] = $this->part( 'part-september-3', 'week-september-3', 3, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-september-3', 'part-september-3', 'participant-one', 'student', self::USER_ID );

		self::assertContains( 'week-september-3', array_column( Schedule::weeks( 8, 2026 ), 'id' ) );
		self::assertNotContains( 'week-september-3', array_column( Schedule::weeks( 9, 2026 ), 'id' ) );

		$august = Schedule::month_revisions( 8, 2026 );
		$september = Schedule::month_revisions( 9, 2026 );
		self::assertSame( 2, $august['assignmentCount'] );
		self::assertSame( 0, $september['assignmentCount'] );

		$result = Schedule::reset_month_assignments(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $august['stateToken'],
			)
		);

		self::assertSame( 2, $result['removed'] );
		self::assertNotContains( 'assignment-september-3', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertSame( 8, $this->wpdb->revisions[0]['month'] );
		self::assertSame( 2026, $this->wpdb->revisions[0]['year'] );
		self::assertContains( 'part-september-3', array_column( $this->wpdb->revisionAssignments, 'meeting_part_id' ) );
	}

	public function test_week_projections_batch_authoritative_cancellation_state(): void {
		$this->seedCancelledConventionSchedule();

		$weeks = array_column( Schedule::weeks( 8, 2026 ), null, 'id' );

		self::assertFalse( $weeks['week-august-20']['cancelled'] );
		self::assertTrue( $weeks['week-august-27']['cancelled'] );
		self::assertFalse( $weeks['week-september-3']['cancelled'] );
		self::assertCount(
			1,
			array_filter(
				$this->wpdb->queries,
				static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' )
			)
		);

		$this->wpdb->queries = array();
		$week                = Schedule::week( 'week-august-27' );

		self::assertTrue( $week['cancelled'] );
		self::assertCount(
			1,
			array_filter(
				$this->wpdb->queries,
				static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' )
			)
		);
	}

	public function test_circuit_week_surfaces_retained_bible_study_assignments_for_clear_only_recovery(): void {
		$this->wpdb->weeks        = array(
			$this->week( 'week-circuit-clear', 'OCTOBER 1', 'PROVERBS 1-2', 10, 2026 ),
		);
		$this->wpdb->events       = array(
			array(
				'id'                    => 'event-circuit-clear',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit overseer visit',
				'start_date'            => '2026-09-28',
				'end_date'              => '2026-10-04',
				'notes'                 => '',
				'circuit_overseer_name' => 'Visitor One',
				'service_talk_title'    => 'Strengthen Your Faith',
				'closing_song_number'   => null,
			),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-circuit-clear-cbs', 'week-circuit-clear', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-circuit-clear-conclusion', 'week-circuit-clear', 13, 'Concluding Comments', 'concludingComments', 'living' ),
			$this->part( 'part-circuit-clear-song', 'week-circuit-clear', 14, 'Song 56 and Prayer', 'song', 'living' ),
			$this->part( 'part-circuit-clear-prayer', 'week-circuit-clear', 15, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-circuit-conductor', 'Stored', 'Conductor' ),
		);
		$this->wpdb->assignments  = array(
			$this->liveAssignment(
				'assignment-circuit-conductor',
				'part-circuit-clear-cbs',
				'participant-circuit-conductor',
				'conductor',
				self::USER_ID
			),
		);

		$week = Schedule::week( 'week-circuit-clear' );

		self::assertFalse( $week['circuitVisitProgramInvalid'] );
		self::assertCount( 1, $week['dormantCircuitAssignments'] );
		self::assertSame( 'part-circuit-clear-cbs', $week['dormantCircuitAssignments'][0]['part']['id'] );
		self::assertSame( 'Stored', $week['dormantCircuitAssignments'][0]['assignment']['participant']['firstName'] );
		self::assertSame( 'conductor', $week['dormantCircuitAssignments'][0]['role'] );
		self::assertSame(
			array(),
			array_values(
				array_filter(
					$week['parts'],
					static fn( array $part ): bool => 'cbs' === ( $part['partType'] ?? null )
				)
			)
		);

		$result = Schedule::set_assignment_slot(
			array(
				'meetingPartId'         => 'part-circuit-clear-cbs',
				'participantId'         => null,
				'role'                  => 'conductor',
				'expectedAssignmentId'  => 'assignment-circuit-conductor',
				'expectedParticipantId' => 'participant-circuit-conductor',
			)
		);

		self::assertNull( $result );
		self::assertSame( array(), $this->wpdb->assignments );
		self::assertSame( array(), Schedule::week( 'week-circuit-clear' )['dormantCircuitAssignments'] );
	}

	public function test_week_projection_fails_closed_when_event_state_cannot_be_read(): void {
		$this->seedCancelledConventionSchedule();
		$this->wpdb->failEventRead = true;

		try {
			Schedule::weeks( 8, 2026 );
			self::fail( 'Expected the week projection to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Congregation events could not be checked safely.', $error->getMessage() );
		}

		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_cancelled_week_rejects_eligible_candidates_before_loading_the_pool(): void {
		$this->seedCancelledConventionSchedule();

		try {
			Schedule::eligible_candidates( 'part-cancelled-new', 'speaker' );
			self::fail( 'Expected the cancelled week candidate request to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'schedule_week_cancelled', $error->error_code() );
		}

		self::assertEmpty(
			array_filter(
				$this->wpdb->queries,
				static fn( string $query ): bool =>
					str_contains( $query, 'SELECT * FROM' )
					&& str_contains( $query, 'active = 1 AND group_id IN' )
			)
		);
	}

	public function test_cancelled_week_assignments_are_transparent_to_fairness_and_effective_recency(): void {
		$cancelledParticipant = $this->participant( 'participant-cancelled', 'Casey', 'Cancelled' );
		$cancelledParticipant['last_assigned_date'] = '2026-08-08 12:00:00';
		$operationalParticipant = $this->participant( 'participant-operational', 'Olivia', 'Operational' );
		$operationalParticipant['last_assigned_date'] = '2026-08-13 12:00:00';
		$this->wpdb->weeks = array(
			$this->week( 'week-cancelled', 'AUGUST 6', 'PSALMS 87-89', 8, 2026 ),
			$this->week( 'week-operational', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-empty', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-convention',
				'type'       => 'convention',
				'label'      => 'Convention',
				'start_date' => '2026-08-08',
				'end_date'   => '2026-08-09',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-cancelled', 'week-cancelled', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-operational', 'week-operational', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current', 'week-current', 4, 'Treasures Talk', 'talk', 'treasures' ),
		);
		$cancelledAssignment = $this->liveAssignment(
			'assignment-cancelled',
			'part-cancelled',
			'participant-cancelled',
			'speaker',
			self::USER_ID
		);
		$cancelledAssignment['created_at'] = '2026-08-08 12:00:00';
		$operationalAssignment = $this->liveAssignment(
			'assignment-operational',
			'part-operational',
			'participant-operational',
			'speaker',
			self::USER_ID
		);
		$operationalAssignment['created_at'] = '2026-08-13 12:00:00';
		$this->wpdb->participants = array( $cancelledParticipant, $operationalParticipant );
		$this->wpdb->assignments  = array( $cancelledAssignment, $operationalAssignment );

		$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
			null,
			$this->wpdb->weeks[3]
		);
		$typeKey  = 'participant-cancelled|talk:treasures';
		self::assertArrayNotHasKey( 'participant-cancelled', $history['total'] );
		self::assertArrayNotHasKey( 'participant-cancelled', $history['month'] );
		self::assertArrayNotHasKey( $typeKey, $history['type'] );
		self::assertArrayHasKey( 'participant-cancelled', $history['lastAssigned'] );
		self::assertNull( $history['lastAssigned']['participant-cancelled'] );
		self::assertSame( 1, $history['total']['participant-operational'] );
		self::assertSame( 1, $history['month']['participant-operational'] );
		self::assertSame( 1, $history['type']['participant-operational|talk:treasures'] );

		$candidates = Schedule::eligible_candidates( 'part-current', 'speaker' );
		self::assertSame( 'participant-cancelled', $candidates[0]['id'] );
		self::assertNull( $candidates[0]['lastAssignedDate'] );

		$result = Schedule::auto_assign( 'week-current' );
		$currentAssignment = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => 'part-current' === $assignment['meeting_part_id']
			)
		);
		self::assertSame( 1, $result['assigned'] );
		self::assertSame( 'participant-cancelled', $currentAssignment[0]['participant_id'] );
	}

	public function test_effective_recency_finds_cancelled_assignments_outside_the_fairness_window(): void {
		$cancelledParticipant = $this->participant( 'participant-old-cancelled', 'Casey', 'Cancelled' );
		$cancelledParticipant['last_assigned_date'] = '2026-08-25 12:00:00';
		$operationalParticipant = $this->participant( 'participant-recent-operational', 'Olivia', 'Operational' );
		$operationalParticipant['last_assigned_date'] = '2026-08-13 12:00:00';
		$this->wpdb->weeks = array(
			$this->week( 'week-old-cancelled', 'JUNE 1', '2 CHRONICLES 10-12', 6, 2023 ),
			$this->week( 'week-operational', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-empty', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-old-convention',
				'type'       => 'convention',
				'label'      => 'Old convention',
				'start_date' => '2023-06-03',
				'end_date'   => '2023-06-04',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-old-cancelled', 'week-old-cancelled', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-operational', 'week-operational', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$cancelledAssignment = $this->liveAssignment(
			'assignment-old-cancelled',
			'part-old-cancelled',
			'participant-old-cancelled',
			'speaker',
			self::USER_ID
		);
		$cancelledAssignment['created_at'] = '2026-08-25 12:00:00';
		$operationalAssignment = $this->liveAssignment(
			'assignment-operational',
			'part-operational',
			'participant-recent-operational',
			'student',
			self::USER_ID
		);
		$operationalAssignment['created_at'] = '2026-08-13 12:00:00';
		$this->wpdb->participants = array( $cancelledParticipant, $operationalParticipant );
		$this->wpdb->assignments  = array( $cancelledAssignment, $operationalAssignment );

		$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
			null,
			$this->wpdb->weeks[3]
		);
		self::assertArrayHasKey( 'participant-old-cancelled', $history['lastAssigned'] );
		self::assertNull( $history['lastAssigned']['participant-old-cancelled'] );

		$candidates = Schedule::eligible_candidates( 'part-current', 'prayer' );
		self::assertSame( 'participant-old-cancelled', $candidates[0]['id'] );
		self::assertNull( $candidates[0]['lastAssignedDate'] );
		self::assertSame( '2026-08-13 12:00:00', $candidates[1]['lastAssignedDate'] );
	}

	public function test_circuit_visit_cbs_assignments_are_transparent_to_fairness_and_effective_recency(): void {
		$dormant = $this->participant( 'participant-dormant-cbs', 'Casey', 'Conductor' );
		$dormant['last_assigned_date'] = '2026-08-20 12:00:00';
		$operational = $this->participant( 'participant-operational', 'Olivia', 'Operational' );
		$operational['last_assigned_date'] = '2026-08-13 12:00:00';
		$this->wpdb->weeks = array(
			$this->week( 'week-operational', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-circuit', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-08-17',
				'end_date'   => '2026-08-23',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-operational', 'week-operational', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-circuit-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$operational_assignment = $this->liveAssignment(
			'assignment-operational',
			'part-operational',
			'participant-operational',
			'speaker',
			self::USER_ID
		);
		$operational_assignment['created_at'] = '2026-08-13 12:00:00';
		$dormant_assignment = $this->liveAssignment(
			'assignment-circuit-cbs',
			'part-circuit-cbs',
			'participant-dormant-cbs',
			'conductor',
			self::USER_ID
		);
		$dormant_assignment['created_at'] = '2026-08-20 12:00:00';
		$this->wpdb->participants = array( $dormant, $operational );
		$this->wpdb->assignments  = array( $operational_assignment, $dormant_assignment );

		$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
			null,
			$this->wpdb->weeks[2]
		);

		self::assertArrayNotHasKey( 'participant-dormant-cbs', $history['total'] );
		self::assertArrayNotHasKey( 'participant-dormant-cbs', $history['month'] );
		self::assertArrayNotHasKey( 'participant-dormant-cbs|cbs:living', $history['type'] );
		self::assertArrayHasKey( 'participant-dormant-cbs', $history['lastAssigned'] );
		self::assertNull( $history['lastAssigned']['participant-dormant-cbs'] );

		$candidates = Schedule::eligible_candidates( 'part-current', 'prayer' );
		self::assertSame( 'participant-dormant-cbs', $candidates[0]['id'] );
		self::assertNull( $candidates[0]['lastAssignedDate'] );
		self::assertSame( '2026-08-13 12:00:00', $candidates[1]['lastAssignedDate'] );
	}

	public function test_recency_overrides_preserve_dec_to_jan_boundary_and_ignore_orphaned_assignments(): void {
		$participant = $this->participant( 'participant-boundary', 'Bella', 'Boundary' );
		$participant['last_assigned_date'] = '2026-01-01 12:00:00';
		$this->wpdb->weeks = array(
			$this->week( 'week-2022-operational', 'JUNE 2', '1 SAMUEL 23-24', 6, 2022 ),
			$this->week( 'week-dec-jan-cancelled', 'JANUARY 1', 'ISAIAH 14-16', 12, 2025 ),
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-jan-2026',
				'type'       => 'convention',
				'label'      => 'New Year Convention',
				'start_date' => '2026-01-02',
				'end_date'   => '2026-01-04',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-2022', 'week-2022-operational', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-dec-jan', 'week-dec-jan-cancelled', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-orphaned', 'week-deleted-orphan', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$operational = $this->liveAssignment( 'assign-2022', 'part-2022', 'participant-boundary', 'speaker', self::USER_ID );
		$operational['created_at'] = '2022-06-02 12:00:00';
		$cancelled = $this->liveAssignment( 'assign-dec-jan', 'part-dec-jan', 'participant-boundary', 'speaker', self::USER_ID );
		$cancelled['created_at'] = '2026-01-01 12:00:00';
		$orphaned = $this->liveAssignment( 'assign-orphan', 'part-orphaned', 'participant-boundary', 'speaker', self::USER_ID );
		$orphaned['created_at'] = '2026-05-01 12:00:00';
		$this->wpdb->participants = array( $participant );
		$this->wpdb->assignments  = array( $operational, $cancelled, $orphaned );
		$this->wpdb->queries      = array();

		$candidates = Schedule::eligible_candidates( 'part-current', 'prayer' );

		self::assertCount( 1, $candidates );
		self::assertSame( 'participant-boundary', $candidates[0]['id'] );
		self::assertSame( '2022-06-02 12:00:00', $candidates[0]['lastAssignedDate'] );
		self::assertTrue(
			array() !== array_filter(
				$this->wpdb->queries,
				static fn( string $sql ): bool => str_contains( $sql, 'INNER JOIN %i w ON w.id = p.meeting_week_id' )
					&& str_contains( $sql, 'p.meeting_week_id NOT IN (' )
			)
		);
	}

	public function test_hoisted_eligible_candidates_and_auto_assign_preserve_ranking_and_fail_closed(): void {
		$unreadable = $this->participant( 'participant-unreadable', 'Una', 'Unreadable' );
		$unreadable['away_periods'] = null;
		$unreadable['private_payload_encrypted'] = \CLM\OverseerSuite\Domain\Security::encrypt_json(
			array( 'awayPeriods' => 'corrupted-not-a-list' ),
			'participant.private',
			'participant-unreadable',
			1
		);
		$awayMidweek = $this->participant( 'participant-away-midweek', 'Alan', 'Away' );
		$awayMidweek['away_periods'] = wp_json_encode(
			array(
				array( 'start' => '2026-08-27', 'end' => '2026-08-27', 'days' => 'midweek', 'note' => 'Travel' ),
			)
		);
		$awayWeekendOnly = $this->participant( 'participant-weekend-only', 'Wendy', 'Weekend' );
		$awayWeekendOnly['gender'] = 'M';
		$awayWeekendOnly['last_assigned_date'] = '2026-01-10 12:00:00';
		$awayWeekendOnly['away_periods'] = wp_json_encode(
			array(
				array( 'start' => '2026-08-30', 'end' => '2026-08-30', 'days' => 'weekend', 'note' => 'Sunday trip' ),
			)
		);
		$older = $this->participant( 'participant-older', 'Oscar', 'Older' );
		$older['last_assigned_date'] = '2025-12-01 12:00:00';
		$newer = $this->participant( 'participant-newer', 'Noah', 'Newer' );
		$newer['last_assigned_date'] = '2026-06-01 12:00:00';

		$this->wpdb->weeks = array(
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->events = array();
		$this->wpdb->parts = array(
			$this->part( 'part-treasures', 'week-current', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array( $unreadable, $awayMidweek, $awayWeekendOnly, $older, $newer );
		$this->wpdb->assignments  = array();
		$this->wpdb->queries      = array();

		$candidates = Schedule::eligible_candidates( 'part-treasures', 'speaker' );
		self::assertSame(
			array( 'participant-older', 'participant-weekend-only', 'participant-newer' ),
			array_column( $candidates, 'id' )
		);

		$this->wpdb->queries = array();
		$result = Schedule::auto_assign( 'week-current' );
		self::assertSame( 2, $result['assigned'] );
		$assignedIds = array_column( $this->wpdb->assignments, 'participant_id' );
		self::assertNotContains( 'participant-unreadable', $assignedIds );
		self::assertNotContains( 'participant-away-midweek', $assignedIds );
		self::assertContains( 'participant-older', $assignedIds );
		self::assertContains( 'participant-weekend-only', $assignedIds );
	}

	public function test_effective_recency_fails_closed_on_an_unresolved_stored_week(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-unresolved', 'NOT A MEETING WEEK', 'UNKNOWN', 6, 2023 ),
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		// No cancelling or circuit-visit event exists: the damaged week must still stop the lookup.
		$this->wpdb->events = array();
		$this->wpdb->parts = array(
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->assignments  = array();
		$this->wpdb->participants = array(
			$this->participant( 'participant-one', 'Alpha', 'One' ),
		);

		$this->assertRecencyFailsClosedOnAnUnresolvedWeek();

		// An event years away from the damaged week changes nothing.
		$this->wpdb->events = array(
			array(
				'id'         => 'event-2026-convention',
				'type'       => 'convention',
				'label'      => '2026 Convention',
				'start_date' => '2026-07-03',
				'end_date'   => '2026-07-05',
			),
		);

		$this->assertRecencyFailsClosedOnAnUnresolvedWeek();
	}

	private function assertRecencyFailsClosedOnAnUnresolvedWeek(): void {
		foreach (
			array(
				'eligible_candidates' => static fn(): array => Schedule::eligible_candidates( 'part-current', 'prayer' ),
				'auto_assign'         => static fn(): array => Schedule::auto_assign( 'week-current' ),
			) as $label => $operation
		) {
			try {
				$operation();
				self::fail( "Expected malformed stored week history to fail closed in {$label}." );
			} catch ( RuntimeException $error ) {
				self::assertSame(
					'A stored meeting-week date could not be resolved for participant recency.',
					$error->getMessage(),
					$label
				);
			}
		}
		self::assertSame( array(), $this->wpdb->assignments );
	}

	public function test_effective_recency_ignores_an_invalid_event_outside_every_stored_week(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-current', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		// Old damaged rows that no stored week can overlap: main never read or validated them.
		$this->wpdb->events = array(
			array(
				'id'         => 'event-end-before-start',
				'type'       => 'convention',
				'label'      => 'Damaged 1990 Convention',
				'start_date' => '1990-05-10',
				'end_date'   => '1990-05-01',
			),
			array(
				'id'         => 'event-no-end-date',
				'type'       => 'circuit-visit',
				'label'      => 'Damaged 1991 Visit',
				'start_date' => '1991-03-05',
				'end_date'   => null,
			),
			array(
				'id'         => 'event-zero-dates',
				'type'       => 'assembly',
				'label'      => 'Damaged Assembly',
				'start_date' => '0000-00-00',
				'end_date'   => '0000-00-00',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->assignments  = array();
		$this->wpdb->participants = array(
			$this->participant( 'participant-one', 'Alpha', 'One' ),
		);
		$this->wpdb->queries      = array();

		$candidates = Schedule::eligible_candidates( 'part-current', 'prayer' );

		self::assertSame( array( 'participant-one' ), array_column( $candidates, 'id' ) );
		$event_reads = array_values(
			array_filter(
				$this->wpdb->queries,
				static fn( string $sql ): bool => str_contains( $sql, 'start_date,end_date' )
			)
		);
		self::assertNotSame( array(), $event_reads );
		foreach ( $event_reads as $sql ) {
			self::assertStringContainsString( 'AND end_date >= %s', $sql, 'Every event read on this path must be limited to a date range.' );
			self::assertStringContainsString( 'AND start_date <= %s', $sql, 'Every event read on this path must be limited to a date range.' );
		}

		self::assertSame( 1, Schedule::auto_assign( 'week-current' )['assigned'] );
	}

	public function test_cancelled_week_rejects_every_non_null_manual_assignment_path_without_writing(): void {
		$this->seedCancelledConventionSchedule();
		$before_assignments  = $this->wpdb->assignments;
		$before_participants = $this->wpdb->participants;
		$operations          = array(
			'create'   => static fn(): array => Schedule::create_assignment(
				array(
					'meetingPartId' => 'part-cancelled-new',
					'participantId' => 'participant-three',
					'role'          => 'speaker',
				)
			),
			'update'   => static fn(): array => Schedule::update_assignment(
				'assignment-cancelled-update',
				array( 'participantId' => 'participant-three' )
			),
			'set-slot' => static fn(): ?array => Schedule::set_assignment_slot(
				array(
					'meetingPartId'       => 'part-cancelled-clear',
					'participantId'       => 'participant-three',
					'role'                => 'speaker',
					'expectedAssignmentId' => 'assignment-cancelled-clear',
					'expectedParticipantId' => 'participant-two',
				)
			),
		);

		foreach ( $operations as $label => $operation ) {
			try {
				$operation();
				self::fail( 'Expected the cancelled week ' . $label . ' path to be rejected.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status(), $label );
				self::assertSame( 'schedule_week_cancelled', $error->error_code(), $label );
			}
			self::assertSame( $before_assignments, $this->wpdb->assignments, $label );
			self::assertSame( $before_participants, $this->wpdb->participants, $label );
			self::assertSame( array(), $this->wpdb->audits, $label );
		}
	}

	public function test_manual_assignment_fails_closed_when_event_state_cannot_be_read(): void {
		$this->seedCancelledConventionSchedule();
		$this->wpdb->failEventRead = true;
		$before_assignments        = $this->wpdb->assignments;

		try {
			Schedule::create_assignment(
				array(
					'meetingPartId' => 'part-cancelled-new',
					'participantId' => 'participant-three',
					'role'          => 'speaker',
				)
			);
			self::fail( 'Expected the manual assignment event read to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Congregation events could not be checked safely.', $error->getMessage() );
		}

		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_cancelled_week_create_part_cannot_insert_a_chairman_cascade(): void {
		$this->seedCancelledConventionSchedule();
		$before_parts       = $this->wpdb->parts;
		$before_assignments = $this->wpdb->assignments;

		try {
			Schedule::create_part(
				array(
					'meetingWeekId' => 'week-august-27',
					'section'       => 'living',
					'partNumber'    => 16,
					'title'         => 'Concluding Comments',
					'partType'      => 'concludingComments',
				)
			);
			self::fail( 'Expected chairman cascade creation to be rejected for the cancelled week.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'schedule_week_cancelled', $error->error_code() );
		}

		self::assertSame( $before_parts, $this->wpdb->parts );
		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_cancelled_week_update_part_cannot_repair_a_chairman_cascade(): void {
		$this->seedCancelledConventionSchedule();
		$before_parts       = $this->wpdb->parts;
		$before_assignments = $this->wpdb->assignments;

		try {
			Schedule::update_part(
				'part-cancelled-opening',
				array( 'title' => 'Updated Opening Comments' )
			);
			self::fail( 'Expected chairman cascade repair to be rejected for the cancelled week.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'schedule_week_cancelled', $error->error_code() );
		}

		self::assertSame( $before_parts, $this->wpdb->parts );
		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_cancelled_week_still_allows_an_existing_slot_to_be_cleared(): void {
		$this->seedCancelledConventionSchedule();

		$result = Schedule::set_assignment_slot(
			array(
				'meetingPartId'        => 'part-cancelled-clear',
				'participantId'        => null,
				'role'                 => 'speaker',
				'expectedAssignmentId' => 'assignment-cancelled-clear',
				'expectedParticipantId' => 'participant-two',
			)
		);

		self::assertNull( $result );
		self::assertNotContains( 'assignment-cancelled-clear', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertContains( 'assignment-cancelled-update', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertContains( 'schedule.assignment.delete', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_cancelled_week_still_allows_chairman_clear_and_derived_cleanup(): void {
		$this->seedCancelledConventionSchedule();

		$result = Schedule::set_assignment_slot(
			array(
				'meetingPartId'        => 'part-cancelled-chairman',
				'participantId'        => null,
				'role'                 => 'chairman',
				'expectedAssignmentId' => 'assignment-cancelled-chairman',
				'expectedParticipantId' => 'participant-three',
			)
		);

		self::assertNull( $result );
		self::assertNotContains( 'assignment-cancelled-chairman', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertNotContains( 'assignment-cancelled-opening', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertContains( 'assignment-cancelled-update', array_column( $this->wpdb->assignments, 'id' ) );
		self::assertContains( 'schedule.assignment.delete', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_circuit_visit_blocks_generic_mutation_of_managed_source_parts(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-circuit', 'OCTOBER 1', 'PROVERBS 1-2', 10, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-09-28',
				'end_date'   => '2026-10-04',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-transition-song', 'week-circuit', 13, 'Song 90', 'song', 'living' ),
			$this->part( 'part-concluding', 'week-circuit', 14, 'Concluding Comments', 'concludingComments', 'living' ),
			$this->part( 'part-closing-song', 'week-circuit', 15, 'Song 56 and Prayer', 'song', 'living' ),
			$this->part( 'part-closing-prayer', 'week-circuit', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$before = $this->wpdb->parts;

		foreach ( array( 'part-cbs', 'part-concluding', 'part-closing-song', 'part-closing-prayer' ) as $part_id ) {
			foreach ( array( 'update', 'delete' ) as $operation ) {
				try {
					if ( 'update' === $operation ) {
						Schedule::update_part( $part_id, array( 'title' => 'Bypassed change' ) );
					} else {
						Schedule::delete_part( $part_id );
					}
					self::fail( 'Expected the circuit-managed ' . $operation . ' to be rejected.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 409, $error->status() );
					self::assertSame( 'circuit_visit_part_managed', $error->error_code() );
				}
				self::assertSame( $before, $this->wpdb->parts );
			}
		}
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_circuit_visit_allows_duplicate_closing_prayer_repair_then_protects_the_sole_anchor(): void {
		$this->wpdb->weeks  = array(
			$this->week( 'week-circuit', 'OCTOBER 1', 'PROVERBS 1-2', 10, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-09-28',
				'end_date'   => '2026-10-04',
			),
		);
		$this->wpdb->parts  = array(
			$this->part( 'part-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-concluding', 'week-circuit', 14, 'Concluding Comments', 'concludingComments', 'living' ),
			$this->part( 'part-closing-song', 'week-circuit', 15, 'Song 56 and Prayer', 'song', 'living' ),
			$this->part( 'part-closing-prayer', 'week-circuit', 16, 'Closing Prayer', 'prayer', 'living' ),
			$this->part( 'part-closing-prayer-duplicate', 'week-circuit', 17, 'Closing Prayer', 'prayer', 'living' ),
		);

		Schedule::delete_part( 'part-closing-prayer-duplicate' );

		self::assertSame(
			array( 'part-cbs', 'part-concluding', 'part-closing-song', 'part-closing-prayer' ),
			array_column( $this->wpdb->parts, 'id' )
		);
		try {
			Schedule::delete_part( 'part-closing-prayer' );
			self::fail( 'Expected the repaired sole closing prayer anchor to be protected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'circuit_visit_part_managed', $error->error_code() );
		}
	}

	public function test_circuit_visit_allows_a_missing_closing_prayer_to_be_created_once(): void {
		$this->wpdb->weeks  = array(
			$this->week( 'week-circuit', 'OCTOBER 1', 'PROVERBS 1-2', 10, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-09-28',
				'end_date'   => '2026-10-04',
			),
		);
		$this->wpdb->parts  = array(
			$this->part( 'part-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-concluding', 'week-circuit', 14, 'Concluding Comments', 'concludingComments', 'living' ),
			$this->part( 'part-closing-song', 'week-circuit', 15, 'Song 56 and Prayer', 'song', 'living' ),
		);

		$created = Schedule::create_part(
			array(
				'meetingWeekId'     => 'week-circuit',
				'section'           => 'living',
				'partNumber'        => 16,
				'title'             => 'Closing Prayer',
				'partType'          => 'prayer',
				'duration'          => null,
				'songNumber'        => null,
				'startTimeOverride' => '',
			)
		);

		self::assertSame( 'prayer', $created['partType'] );
		self::assertSame( 16, $created['partNumber'] );
		try {
			Schedule::create_part(
				array(
					'meetingWeekId'     => 'week-circuit',
					'section'           => 'living',
					'partNumber'        => 17,
					'title'             => 'Another Closing Prayer',
					'partType'          => 'prayer',
					'duration'          => null,
					'songNumber'        => null,
					'startTimeOverride' => '',
				)
			);
			self::fail( 'Expected a second closing prayer anchor to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'circuit_visit_part_managed', $error->error_code() );
		}
	}

	public function test_month_autofill_bridges_a_convention_week_without_repeating_the_previous_meeting_pair(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-august-6', 'AUGUST 6', 'PSALMS 60-62', 8, 2026 ),
			$this->week( 'week-july-23', 'JULY 23', 'PSALMS 63-65', 7, 2026 ),
			$this->week( 'week-august-20', 'AUGUST 20', 'PSALMS 79-81', 8, 2026 ),
			$this->week( 'week-august-27', 'AUGUST 27', 'PSALMS 82-84', 8, 2026 ),
			$this->week( 'week-september-3', 'SEPTEMBER 3', 'PSALMS 85-87', 9, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-convention',
				'type'       => 'convention',
				'label'      => 'Eternal Happiness Convention',
				'start_date' => '2026-08-28',
				'end_date'   => '2026-08-30',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-august-6-talk', 'week-august-6', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-august-6-gems', 'week-august-6', 5, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
			$this->part( 'part-july-23-talk', 'week-july-23', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-july-23-gems', 'week-july-23', 5, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
			$this->part( 'part-august-20-talk', 'week-august-20', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-august-20-gems', 'week-august-20', 5, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
			$this->part( 'part-august-27-talk', 'week-august-27', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-august-27-gems', 'week-august-27', 5, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
			$this->part( 'part-september-3-talk', 'week-september-3', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-september-3-gems', 'week-september-3', 5, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
		);
		$previous_talk                              = $this->participant( 'participant-previous-talk', 'Previous', 'Talk' );
		$previous_gems                              = $this->participant( 'participant-previous-gems', 'Previous', 'Gems' );
		$fresh_alpha                                = $this->participant( 'participant-fresh-alpha', 'Fresh', 'Alpha' );
		$fresh_beta                                 = $this->participant( 'participant-fresh-beta', 'Fresh', 'Beta' );
		$previous_talk['is_approved_gems']          = 0;
		$previous_gems['is_approved_treasures']     = 0;
		$this->wpdb->participants = array( $previous_talk, $previous_gems, $fresh_alpha, $fresh_beta );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-august-6-talk', 'part-august-6-talk', 'participant-fresh-alpha', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-august-6-gems', 'part-august-6-gems', 'participant-fresh-beta', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-23-talk', 'part-july-23-talk', 'participant-fresh-beta', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-23-gems', 'part-july-23-gems', 'participant-fresh-alpha', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-august-20-talk', 'part-august-20-talk', 'participant-previous-talk', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-august-20-gems', 'part-august-20-gems', 'participant-previous-gems', 'speaker', self::USER_ID ),
		);

		$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
			null,
			$this->wpdb->weeks[4]
		);

		self::assertSame( 'week-august-20', $history['previousWeekId'] );
		self::assertSame( array( 'week-august-20' ), $history['adjacentWeekIds'] );
		self::assertEqualsCanonicalizing(
			array( 'participant-previous-gems', 'participant-previous-talk' ),
			array_keys( $history['previousWeek'] )
		);
		self::assertSame( array( 'talk' => true ), $history['adjacentTypes']['participant-previous-talk'] );
		self::assertSame( array( 'gems' => true ), $history['adjacentTypes']['participant-previous-gems'] );
		self::assertSame( 1, $history['month']['participant-previous-talk'] );
		self::assertSame( 1, $history['month']['participant-previous-gems'] );
		self::assertSame( 1, $history['month']['participant-fresh-alpha'] );
		self::assertSame( 1, $history['month']['participant-fresh-beta'] );
		self::assertSame(
			array(
				array(
					'title' => 'Treasures from God’s Word',
					'role'  => 'speaker',
				),
			),
			$history['assignmentContext']['participant-previous-talk']['previousWeek']
		);
		self::assertSame(
			array(
				array(
					'title' => 'Digging for Spiritual Gems',
					'role'  => 'speaker',
				),
			),
			$history['assignmentContext']['participant-previous-gems']['previousWeek']
		);

		$this->wpdb->queries          = array();
		$this->wpdb->lockAcquisitions = array();
		$result = Schedule::auto_assign_month(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'],
			)
		);
		$september_assignees = array_values(
			array_map(
				static fn( array $assignment ): string => (string) $assignment['participant_id'],
				array_filter(
					$this->wpdb->assignments,
					static fn( array $assignment ): bool => in_array(
						(string) $assignment['meeting_part_id'],
						array( 'part-september-3-talk', 'part-september-3-gems' ),
						true
					)
				)
			)
		);

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 1, $result['skippedEventWeeks'] );
		self::assertEqualsCanonicalizing(
			array( 'participant-fresh-alpha', 'participant-fresh-beta' ),
			$september_assignees
		);
		$digest_locks = array_values(
			array_filter(
				$this->wpdb->lockAcquisitions,
				static fn( array $lock ): bool => str_starts_with( $lock['name'], 'clm_support_digest_' )
			)
		);
		$event_query = array_search( true, array_map( static fn( string $query ): bool => str_contains( $query, 'SELECT id,type,label,start_date,end_date' ), $this->wpdb->queries ), true );
		$transaction_query = array_search( 'START TRANSACTION', array_map( static fn( string $query ): string => strtoupper( trim( $query ) ), $this->wpdb->queries ), true );
		self::assertCount( 1, $digest_locks );
		$lock_query = $digest_locks[0]['queryIndex'];
		self::assertIsInt( $event_query );
		self::assertIsInt( $transaction_query );
		self::assertLessThan( $event_query, $lock_query );
		self::assertLessThan( $transaction_query, $lock_query );
		self::assertEmpty(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => in_array(
					(string) $assignment['meeting_part_id'],
					array( 'part-august-27-talk', 'part-august-27-gems' ),
					true
				)
			)
		);
	}

	public function test_september_owns_october_crossover_and_archive_protects_boundary_week_owner(): void {
		$this->wpdb->weeks[] = $this->week( 'week-september-3', 'SEPTEMBER 3', 'EZEKIEL 1-3', 9, 2026 );
		$this->wpdb->weeks[] = $this->week( 'week-october-1', 'OCTOBER 1', 'EZEKIEL 20-21', 10, 2026 );
		$this->wpdb->parts[] = $this->part( 'part-october-1', 'week-october-1', 3, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-october-1', 'part-october-1', 'participant-one', 'student', self::USER_ID );

		$september = Schedule::month_revisions( 9, 2026 );
		self::assertSame( 1, $september['assignmentCount'] );
		self::assertContains( 'week-october-1', array_column( Schedule::weeks( 9, 2026 ), 'id' ) );
		self::assertNotContains( 'week-september-3', array_column( Schedule::weeks( 9, 2026 ), 'id' ) );

		$this->wpdb->archivedMonths = array( '2026-08' );
		try {
			Schedule::auto_assign( 'week-september-3' );
			self::fail( 'Expected the August-owned September meeting week to be archive-protected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'schedule_month_archived', $error->error_code() );
		}
	}

	public function test_december_period_owns_january_thursday_across_year_boundary(): void {
		$this->wpdb->weeks[] = $this->week( 'week-january-1', 'JANUARY 1', 'ISAIAH 1-2', 12, 2025 );
		$this->wpdb->weeks[] = $this->week( 'week-january-8', 'JANUARY 8', 'ISAIAH 3-5', 1, 2026 );

		self::assertContains( 'week-january-1', array_column( Schedule::weeks( 12, 2025 ), 'id' ) );
		self::assertNotContains( 'week-january-8', array_column( Schedule::weeks( 12, 2025 ), 'id' ) );
		self::assertNotContains( 'week-january-1', array_column( Schedule::weeks( 1, 2026 ), 'id' ) );
		self::assertContains( 'week-january-8', array_column( Schedule::weeks( 1, 2026 ), 'id' ) );
	}

	public function test_week_list_rejects_an_ambiguous_partial_period_filter(): void {
		try {
			Schedule::weeks( 8, null );
			self::fail( 'Expected a partial schedule-period filter to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertStringContainsString( 'Month and year must be supplied together', $error->getMessage() );
		}
	}

	public function test_revision_metadata_and_reset_allow_a_moved_participant_when_the_historical_owner_remains_authorized(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['group_id'] = 2;
			}
		}
		unset( $participant );

		$metadata = Schedule::month_revisions( 7, 2026 );
		self::assertSame( 2, $metadata['assignmentCount'] );

		$result = Schedule::reset_month_assignments(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $metadata['stateToken'],
			)
		);
		self::assertSame( 2, $result['removed'] );
		self::assertSame( array( 'assignment-august' ), array_column( $this->wpdb->assignments, 'id' ) );
	}

	public function test_revision_metadata_fails_closed_when_a_historical_owner_is_no_longer_authorized(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			$participant['group_id'] = 2;
		}
		unset( $participant );
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );

		foreach (
			array(
				static fn(): array => Schedule::month_revisions( 7, 2026 ),
				static fn(): array => Schedule::week_revisions( 'week-july' ),
			) as $operation
		) {
			try {
				$operation();
				self::fail( 'Expected inaccessible historical assignment ownership to fail closed.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'group_forbidden', $error->error_code() );
			}
		}
	}

	public function test_reset_does_not_delete_assignments_owned_by_a_deactivated_group(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			$participant['group_id'] = 2;
		}
		unset( $participant );
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );
		$beforeAssignments = $this->wpdb->assignments;

		try {
			Schedule::reset_month_assignments(
				array(
					'month'         => 7,
					'year'          => 2026,
					'expectedToken' => str_repeat( '0', 64 ),
				)
			);
			self::fail( 'Expected reset to reject an inaccessible historical assignment owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->revisions );
		self::assertSame( array(), $this->wpdb->revisionAssignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_update_week_does_not_invalidate_assignments_owned_by_a_deactivated_group(): void {
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );
		$before = array(
			'weeks'      => $this->wpdb->weeks,
			'parts'      => $this->wpdb->parts,
			'assignments' => $this->wpdb->assignments,
			'audits'     => $this->wpdb->audits,
		);

		try {
			Schedule::update_week( 'week-july', array( 'bibleReading' => 'UPDATED READING' ) );
			self::fail( 'Expected week update to reject an inaccessible historical assignment owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before['weeks'], $this->wpdb->weeks );
		self::assertSame( $before['parts'], $this->wpdb->parts );
		self::assertSame( $before['assignments'], $this->wpdb->assignments );
		self::assertSame( $before['audits'], $this->wpdb->audits );
	}

	public function test_update_week_rejects_moving_a_meeting_assignment_after_an_event_aware_departure_date(): void {
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$GLOBALS['clm_test_congregation_profile'] = array( 'circuitVisitMeetingDay' => 'friday' );
		try {
			$this->wpdb->events[] = array(
				'id'                    => 'event-july-circuit-visit',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit overseer visit',
				'start_date'            => '2026-07-13',
				'end_date'              => '2026-07-19',
				'circuit_overseer_name' => 'Visiting Overseer',
				'service_talk_title'    => 'Remain Faithful',
				'closing_song_number'   => null,
			);
			foreach ( $this->wpdb->participants as &$participant ) {
				if ( 'participant-one' === $participant['id'] ) {
					// The nominal Thursday remains the participant's inclusive last day,
					// but this circuit visit moves the meeting to Friday.
					$participant['leave_date'] = '2026-07-16';
				}
			}
			unset( $participant );
			$before = $this->wpdb->weeks;

			try {
				Schedule::update_week( 'week-july', array( 'weekDate' => 'JULY 13-19' ) );
				self::fail( 'Expected the event-aware meeting date to honor the assigned participant departure.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'participant_assignment_outside_membership', $error->error_code() );
			}

			self::assertSame( $before, $this->wpdb->weeks );
			self::assertSame( array(), $this->wpdb->audits );
			$participant_lock = null;
			$meeting_lock     = null;
			$support_lock     = null;
			foreach ( $this->wpdb->queries as $index => $query ) {
				if ( null === $participant_lock && str_contains( $query, 'SELECT * FROM %i WHERE id IN (' ) && str_contains( $query, 'FOR UPDATE' ) ) {
					$participant_lock = $index;
				}
				if ( null === $meeting_lock && str_contains( $query, 'SELECT a.id,a.participant_id FROM %i a' ) && str_contains( $query, 'FOR UPDATE' ) ) {
					$meeting_lock = $index;
				}
				if ( null === $support_lock && str_contains( $query, 'SELECT id,meeting_week_id,participant_id,role FROM %i' ) && str_contains( $query, 'FOR UPDATE' ) ) {
					$support_lock = $index;
				}
			}
			self::assertNotNull( $participant_lock );
			self::assertNotNull( $meeting_lock );
			self::assertNotNull( $support_lock );
			self::assertTrue( $participant_lock < $meeting_lock );
			self::assertTrue( $participant_lock < $support_lock );
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
		}
	}

	public function test_update_week_rejects_moving_a_weekend_only_support_duty_after_departure(): void {
		$previous_profile                      = $GLOBALS['clm_test_congregation_profile'];
		$support_roles                         = \CLM\OverseerSuite\Domain\Congregation_Profile::defaults()['supportRoles'];
		$support_roles['hallAttendant']['meetingScope'] = 'weekend';
		$GLOBALS['clm_test_congregation_profile']       = array( 'supportRoles' => $support_roles );
		try {
			$GLOBALS['clm_test_users'][ self::USER_ID ]->add_cap( Capabilities::MANAGE_SUPPORT_ROSTER );
			foreach ( $this->wpdb->participants as &$participant ) {
				if ( 'participant-three' === $participant['id'] ) {
					// The prospective Thursday is before departure; only the Sunday
					// meeting covered by this configured role falls afterward.
					$participant['leave_date'] = '2026-07-17';
				}
			}
			unset( $participant );
			$this->wpdb->supportAssignments[] = array(
				'id'              => 'support-july-weekend-only',
				'meeting_week_id' => 'week-july',
				'participant_id'  => 'participant-three',
				'group_id'        => 1,
				'role'            => 'hallAttendant',
				'created_at'      => '2026-01-01 00:00:00',
				'updated_at'      => null,
			);
			$before = $this->wpdb->weeks;

			try {
				Schedule::update_week( 'week-july', array( 'weekDate' => 'JULY 13-19' ) );
				self::fail( 'Expected the weekend-only duty date to honor the assigned participant departure.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'participant_assignment_outside_membership', $error->error_code() );
			}

			self::assertSame( $before, $this->wpdb->weeks );
			self::assertSame( array(), $this->wpdb->audits );
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
		}
	}

	public function test_update_week_rejects_moving_a_meeting_assignment_before_an_inclusive_join_date(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['join_date'] = '2026-07-03';
			}
		}
		unset( $participant );
		$before = $this->wpdb->weeks;

		try {
			Schedule::update_week( 'week-july', array( 'weekDate' => 'JUNE 29-JULY 5' ) );
			self::fail( 'Expected the meeting date to honor the assigned participant join date.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'participant_assignment_outside_membership', $error->error_code() );
		}

		self::assertSame( $before, $this->wpdb->weeks );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_update_week_rejects_moving_a_midweek_only_support_duty_before_join(): void {
		$previous_profile                            = $GLOBALS['clm_test_congregation_profile'];
		$support_roles                               = \CLM\OverseerSuite\Domain\Congregation_Profile::defaults()['supportRoles'];
		$support_roles['hallAttendant']['meetingScope'] = 'midweek';
		$GLOBALS['clm_test_congregation_profile']         = array( 'supportRoles' => $support_roles );
		try {
			$GLOBALS['clm_test_users'][ self::USER_ID ]->add_cap( Capabilities::MANAGE_SUPPORT_ROSTER );
			foreach ( $this->wpdb->participants as &$participant ) {
				if ( 'participant-three' === $participant['id'] ) {
					// The prospective Sunday is after joining; only the Thursday
					// meeting covered by this configured role falls beforehand.
					$participant['join_date'] = '2026-07-03';
				}
			}
			unset( $participant );
			$this->wpdb->supportAssignments[] = array(
				'id'              => 'support-july-midweek-only',
				'meeting_week_id' => 'week-july',
				'participant_id'  => 'participant-three',
				'group_id'        => 1,
				'role'            => 'hallAttendant',
				'created_at'      => '2026-01-01 00:00:00',
				'updated_at'      => null,
			);
			$before = $this->wpdb->weeks;

			try {
				Schedule::update_week( 'week-july', array( 'weekDate' => 'JUNE 29-JULY 5' ) );
				self::fail( 'Expected the midweek-only duty date to honor the assigned participant join date.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'participant_assignment_outside_membership', $error->error_code() );
			}

			self::assertSame( $before, $this->wpdb->weeks );
			self::assertSame( array(), $this->wpdb->audits );
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
		}
	}

	public function test_delete_part_does_not_remove_assignments_owned_by_a_deactivated_group(): void {
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );
		$before_parts       = $this->wpdb->parts;
		$before_assignments = $this->wpdb->assignments;

		try {
			Schedule::delete_part( 'part-july-reading' );
			self::fail( 'Expected part deletion to reject an inaccessible historical assignment owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before_parts, $this->wpdb->parts );
		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_delete_week_does_not_remove_assignments_owned_by_a_deactivated_group(): void {
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );
		$before_weeks      = $this->wpdb->weeks;
		$before_parts      = $this->wpdb->parts;
		$before_assignments = $this->wpdb->assignments;

		try {
			Schedule::delete_week( 'week-july' );
			self::fail( 'Expected week deletion to reject an inaccessible historical assignment owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before_weeks, $this->wpdb->weeks );
		self::assertSame( $before_parts, $this->wpdb->parts );
		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_delete_week_does_not_remove_support_assignments_owned_by_a_deactivated_group(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'part-august-reading' === (string) $row['meeting_part_id']
			)
		);
		$this->wpdb->supportAssignments = array(
			array(
				'id'              => 'support-july',
				'meeting_week_id' => 'week-july',
				'participant_id'  => 'participant-one',
				'group_id'        => 1,
				'role'            => 'hallAttendant',
			),
		);
		$GLOBALS['clm_test_users'][ self::USER_ID ]->caps[ Capabilities::MANAGE_SUPPORT_ROSTER ]    = true;
		$GLOBALS['clm_test_users'][ self::USER_ID ]->allcaps[ Capabilities::MANAGE_SUPPORT_ROSTER ] = true;
		$this->wpdb->authorizedGroups = array( 2 );
		Access::refresh_user_groups( self::USER_ID );
		$before = $this->wpdb->supportAssignments;

		try {
			Schedule::delete_week( 'week-july' );
			self::fail( 'Expected week deletion to reject an inaccessible support-assignment owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before, $this->wpdb->supportAssignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_restore_rejects_a_saved_participant_outside_the_current_active_group_scope(): void {
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['group_id'] = 2;
			}
		}
		unset( $participant );
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-inactive-group';
		$this->seedRevision(
			$revisionId,
			array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) )
		);
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected a saved participant outside active group scope to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( array( 'assignment-august' ), array_column( $this->wpdb->assignments, 'id' ) );
		self::assertSame( array( $revisionId ), array_column( $this->wpdb->revisions, 'id' ) );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_archived_month_rejects_reset_before_transaction_or_write(): void {
		$this->wpdb->archivedMonths = array( '2026-07' );
		$beforeAssignments          = $this->wpdb->assignments;
		$expectedToken              = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::reset_month_assignments(
				array(
					'month'         => 7,
					'year'          => 2026,
					'expectedToken' => $expectedToken,
				)
			);
			self::fail( 'Expected archived schedule month to reject mutation.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'schedule_month_archived', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertNotContains( 'START TRANSACTION', $this->wpdb->queries );
		self::assertCount( 0, $this->wpdb->revisions );
	}

	public function test_restore_of_empty_revision_clears_live_assignments_and_checkpoints_them(): void {
		$revisionId = 'revision-empty';
		$this->seedRevision( $revisionId, array() );
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		$result = Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );

		self::assertSame( 0, $result['restored'] );
		self::assertSame( self::GENERATED_UUID, $result['checkpointRevisionId'] );
		self::assertSame( array( 'assignment-august' ), array_column( $this->wpdb->assignments, 'id' ) );
		$checkpoint = $this->revisionById( self::GENERATED_UUID );
		self::assertSame( 'before_restore', $checkpoint['action'] );
		self::assertSame( 2, $checkpoint['assignment_count'] );
		self::assertCount(
			2,
			array_values(
				array_filter(
					$this->wpdb->revisionAssignments,
					static fn( array $row ): bool => (string) $row['revision_id'] === self::GENERATED_UUID
				)
			)
		);
	}

	public function test_restore_of_nonempty_revision_recreates_saved_slots(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$saved                   = array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) );
		$revisionId              = 'revision-nonempty';
		$this->seedRevision( $revisionId, $saved );
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		$result = Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );

		self::assertSame( 1, $result['restored'] );
		$julyAssignments = $this->assignmentsForMonth( 7, 2026 );
		self::assertCount( 1, $julyAssignments );
		self::assertSame( 'part-july-reading', $julyAssignments[0]['meeting_part_id'] );
		self::assertSame( 'participant-one', $julyAssignments[0]['participant_id'] );
		self::assertSame( 'student', $julyAssignments[0]['role'] );
		$checkpoint = $this->revisionById( self::GENERATED_UUID );
		self::assertSame( 0, $checkpoint['assignment_count'] );
		self::assertSame( 'schedule.month.revision.restore', $this->wpdb->audits[0]['action_name'] );
	}

	public function test_restore_of_current_revision_is_a_noop_without_an_extra_checkpoint(): void {
		$revisionId = 'revision-current';
		$this->seedRevision( $revisionId, $this->assignmentsForMonth( 7, 2026 ) );
		$beforeAssignments = $this->wpdb->assignments;
		$expectedToken     = $this->stateHashes( 7, 2026 )['stateToken'];

		$result = Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );

		self::assertNull( $result['checkpointRevisionId'] );
		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 1, $this->wpdb->revisions );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_stale_reset_token_rejects_before_snapshot_or_delete(): void {
		$beforeAssignments = $this->wpdb->assignments;

		try {
			Schedule::reset_month_assignments(
				array(
					'month'         => 7,
					'year'          => 2026,
					'expectedToken' => str_repeat( '0', 64 ),
				)
			);
			self::fail( 'Expected stale month state to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'stale_schedule_month', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->revisions );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_restore_rejects_revision_after_month_structure_changes(): void {
		$revisionId = 'revision-old-structure';
		$this->seedRevision( $revisionId, array() );
		foreach ( $this->wpdb->revisions as &$revision ) {
			if ( $revisionId === $revision['id'] ) {
				$revision['structure_hash'] = str_repeat( 'f', 64 );
			}
		}
		unset( $revision );
		$beforeAssignments = $this->wpdb->assignments;
		$expectedToken     = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected a structurally stale revision to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_structure_changed', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 1, $this->wpdb->revisions );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_rejects_a_count_preserving_corrupted_snapshot(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-corrupted';
		$this->seedRevision(
			$revisionId,
			array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) )
		);
		$this->wpdb->revisionAssignments[0]['participant_id'] = 'participant-two';
		$beforeAssignments                                   = $this->wpdb->assignments;
		$expectedToken                                       = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected a corrupted revision detail set to fail integrity validation.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected schedule revision failed its integrity check.', $error->getMessage() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_authenticates_saved_assignment_author_and_update_time(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$beforeAssignments = $this->wpdb->assignments;

		foreach (
			array(
				'assignment_created_by' => 999,
				'assignment_updated_at' => '2099-12-31 23:59:59',
			) as $field => $corruptValue
		) {
			$revisionId = 'revision-corrupted-' . $field;
			$this->seedRevision(
				$revisionId,
				array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) )
			);
			foreach ( $this->wpdb->revisionAssignments as &$detail ) {
				if ( $revisionId === $detail['revision_id'] ) {
					$detail[ $field ] = $corruptValue;
				}
			}
			unset( $detail );

			try {
				Schedule::restore_month_revision(
					$revisionId,
					array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
				);
				self::fail( 'Expected corrupted revision assignment metadata to fail integrity validation.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The selected schedule revision failed its integrity check.', $error->getMessage() );
			}
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_rolls_back_when_persisted_result_does_not_match_revision_token(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-final-state-drift';
		$this->seedRevision(
			$revisionId,
			array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) )
		);
		$beforeAssignments                            = $this->wpdb->assignments;
		$this->wpdb->corruptRestoredAssignmentMetadata = true;

		try {
			Schedule::restore_month_revision(
				$revisionId,
				array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
			);
			self::fail( 'Expected a non-exact restored state to roll back.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected schedule revision could not be restored exactly.', $error->getMessage() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_reapplies_current_participant_eligibility_rules(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-now-ineligible';
		$this->seedRevision(
			$revisionId,
			array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ) )
		);
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-one' === $participant['id'] ) {
				$participant['is_approved_bible_reading'] = 0;
			}
		}
		unset( $participant );
		$beforeAssignments = $this->wpdb->assignments;
		$expectedToken     = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected current assignment eligibility to be enforced.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_away_dates_stop_a_restore_only_for_somebody_who_newly_gets_the_part(): void {
		$talk_now = $this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-two', 'speaker' );
		foreach ( array( 'participant-one' => true, 'participant-two' => false ) as $holder => $restored ) {
			$this->wpdb->assignments = array_values( array_filter( $this->wpdb->assignments, static fn( array $row ): bool => 'assignment-august' === $row['id'] ) );
			$revision                = 'revision-holder-' . $holder;
			$this->seedRevision( $revision, array( $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ), $talk_now ) );
			// Now the reading is the only part of July that somebody has.
			$this->wpdb->assignments[] = array( 'id' => 'reading-now', 'meeting_part_id' => 'part-july-reading', 'participant_id' => $holder ) + $this->wpdb->assignments[0];
			foreach ( $this->wpdb->participants as &$participant ) {
				$participant['away_periods'] = 'participant-one' === $participant['id'] ? '[{"start":"2026-07-01","end":"2026-07-31","days":"both","note":""}]' : '[]';
			}
			unset( $participant );
			$before = $this->wpdb->assignments;
			try {
				$answer = Schedule::restore_month_revision( $revision, array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
				self::assertTrue( $restored, 'Somebody who is away was given a part.' );
				self::assertSame( 2, $answer['restored'] );
			} catch ( Domain_Error $error ) {
				self::assertFalse( $restored, $error->getMessage() );
				self::assertSame( 'revision_participant_unavailable', $error->error_code() );
				self::assertMatchesRegularExpression( '/^This version can’t be restored\. In the week of \S.*, \S.* no longer meets the current eligibility, availability, or conflict rules\.$/u', $error->getMessage() );
				self::assertSame( $before, $this->wpdb->assignments );
			}
		}
	}

	public function test_restore_rejects_same_week_role_conflicts_inside_the_snapshot(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-conflicting-week';
		$this->seedRevision(
			$revisionId,
			array(
				$this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' ),
				$this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-one', 'speaker' ),
			)
		);
		$beforeAssignments = $this->wpdb->assignments;
		$expectedToken     = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected same-week role conflicts in the revision to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_allows_the_configured_chairman_to_handle_local_needs_without_an_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-local-needs', 'week-july', 11, 'Local Needs', 'localNeeds', 'living' );
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$this->seedRevision(
			'revision-chairman-local-needs',
			array(
				$this->snapshotAssignment( 'saved-chairman', 'part-july-chairman', 'participant-one', 'chairman' ),
				$this->snapshotAssignment( 'saved-local-needs', 'part-july-local-needs', 'participant-one', 'speaker' ),
			),
			'2026-07-25 10:00:00',
			2
		);

		$result = Schedule::restore_month_revision(
			'revision-chairman-local-needs',
			array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		$julyRows = $this->assignmentsForMonth( 7, 2026 );
		self::assertSame(
			array( 'part-july-chairman', 'part-july-local-needs' ),
			array_column( $julyRows, 'meeting_part_id' )
		);
		self::assertSame( array( 0, 0 ), array_column( $julyRows, 'same_week_conflict_override' ) );
	}

	public function test_restore_allows_the_chairman_to_handle_what_would_you_say_without_an_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-what-would-you-say', 'week-july', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$this->wpdb->participants[0]['is_elder']                        = 1;
		$this->wpdb->participants[0]['is_ministerial_servant']          = 0;
		$this->wpdb->participants[0]['is_approved_what_would_you_say'] = 1;
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$this->seedRevision(
			'revision-chairman-what-would-you-say',
			array(
				$this->snapshotAssignment( 'saved-chairman', 'part-july-chairman', 'participant-one', 'chairman' ),
				$this->snapshotAssignment( 'saved-what-would-you-say', 'part-july-what-would-you-say', 'participant-one', 'speaker' ),
			),
			'2026-07-25 10:00:00',
			2
		);

		$result = Schedule::restore_month_revision(
			'revision-chairman-what-would-you-say',
			array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		$july_rows = $this->assignmentsForMonth( 7, 2026 );
		self::assertSame(
			array( 'part-july-chairman', 'part-july-what-would-you-say' ),
			array_column( $july_rows, 'meeting_part_id' )
		);
		self::assertSame( array( 0, 0 ), array_column( $july_rows, 'same_week_conflict_override' ) );
	}

	public function test_restore_rejects_a_third_non_prayer_duty_with_chairman_and_what_would_you_say(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-what-would-you-say', 'week-july', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$this->wpdb->parts[] = $this->part( 'part-july-extra-talk', 'week-july', 7, 'Extra Talk', 'talk', 'treasures' );
		$this->wpdb->participants[0]['is_elder']                        = 1;
		$this->wpdb->participants[0]['is_ministerial_servant']          = 0;
		$this->wpdb->participants[0]['is_approved_what_would_you_say'] = 1;
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$this->seedRevision(
			'revision-chairman-what-would-you-say-extra',
			array(
				$this->snapshotAssignment( 'saved-chairman', 'part-july-chairman', 'participant-one', 'chairman' ),
				$this->snapshotAssignment( 'saved-what-would-you-say', 'part-july-what-would-you-say', 'participant-one', 'speaker' ),
				$this->snapshotAssignment( 'saved-extra-talk', 'part-july-extra-talk', 'participant-one', 'speaker' ),
			),
			'2026-07-25 10:00:00',
			2
		);
		$before_assignments = $this->wpdb->assignments;

		try {
			Schedule::restore_month_revision(
				'revision-chairman-what-would-you-say-extra',
				array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
			);
			self::fail( 'Expected the additional same-week duty to remain a conflict.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_reapplies_an_authenticated_same_week_override_snapshot(): void {
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$reading = $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' );
		$talk    = $this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-one', 'speaker' );
		$talk['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-forced-week', array( $reading, $talk ), '2026-07-25 10:00:00', 2 );

		$result = Schedule::restore_month_revision(
			'revision-forced-week',
			array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		$byPart = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 0, $byPart['part-july-reading']['same_week_conflict_override'] );
		self::assertSame( 1, $byPart['part-july-talk']['same_week_conflict_override'] );
	}

	public function test_restore_does_not_let_one_slot_override_bless_unflagged_same_week_conflicts(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$reading = $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' );
		$talk    = $this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-one', 'speaker' );
		$cbs     = $this->snapshotAssignment( 'saved-cbs', 'part-july-cbs', 'participant-one', 'conductor' );
		$cbs['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-partial-forced-week', array( $reading, $talk, $cbs ), '2026-07-25 10:00:00', 2 );
		$beforeAssignments = $this->wpdb->assignments;

		try {
			Schedule::restore_month_revision(
				'revision-partial-forced-week',
				array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
			);
			self::fail( 'Expected unflagged same-week conflicts to remain invalid.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
	}

	public function test_v1_restore_does_not_report_noop_when_live_state_has_unauthenticated_override_bits(): void {
		$this->wpdb->assignments[0]['same_week_conflict_override'] = 1;
		$revisionAssignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => in_array( $row['meeting_part_id'], array( 'part-july-reading', 'part-july-talk' ), true )
			)
		);
		foreach ( $revisionAssignments as &$assignment ) {
			unset( $assignment['same_week_conflict_override'] );
		}
		unset( $assignment );
		$this->seedRevision( 'revision-v1-no-flags', $revisionAssignments );

		$result = Schedule::restore_month_revision(
			'revision-v1-no-flags',
			array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
		);

		self::assertNotNull( $result['checkpointRevisionId'] );
		$julyRows = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => in_array( $row['meeting_part_id'], array( 'part-july-reading', 'part-july-talk' ), true )
			)
		);
		self::assertSame( array( 0, 0 ), array_column( $julyRows, 'same_week_conflict_override' ) );
	}

	public function test_format_two_privacy_scrub_retains_and_reauthenticates_other_slot_overrides(): void {
		$reading = $this->snapshotAssignment( 'saved-reading', 'part-july-reading', 'participant-one', 'student' );
		$talk    = $this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-two', 'speaker' );
		$talk['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-privacy-format-two', array( $reading, $talk ), '2026-07-25 10:00:00', 2 );

		$scrubbed = Db::transaction(
			static fn(): array => Schedule::scrub_participant_revisions_for_delete( 'participant-one' )
		);

		self::assertSame( array( 'revision-privacy-format-two' ), $scrubbed );
		$remaining = array_values(
			array_filter(
				$this->wpdb->revisionAssignments,
				static fn( array $row ): bool => 'revision-privacy-format-two' === $row['revision_id']
			)
		);
		self::assertCount( 1, $remaining );
		self::assertSame( 1, $remaining[0]['same_week_conflict_override'] );
		$revision = $this->revisionById( 'revision-privacy-format-two' );
		self::assertSame( 1, $revision['assignment_count'] );
		self::assertSame( $this->stateHashes( 7, 2026, array( $talk ), true, false )['stateToken'], $revision['state_token'] );
	}

	public function test_restore_rejects_adjacent_week_repeat_conflicts_inside_the_snapshot(): void {
		$this->wpdb->weeks[] = $this->week( 'week-july-next', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 );
		$this->wpdb->parts[] = $this->part( 'part-july-next-reading', 'week-july-next', 3, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->wpdb->assignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => 'assignment-august' === $row['id']
			)
		);
		$revisionId = 'revision-adjacent-repeat';
		$this->seedRevision(
			$revisionId,
			array(
				$this->snapshotAssignment( 'saved-reading-one', 'part-july-reading', 'participant-one', 'student' ),
				$this->snapshotAssignment( 'saved-reading-two', 'part-july-next-reading', 'participant-one', 'student' ),
			)
		);
		$beforeAssignments = $this->wpdb->assignments;
		$expectedToken     = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::restore_month_revision( $revisionId, array( 'expectedToken' => $expectedToken ) );
			self::fail( 'Expected adjacent-week repeat conflicts in the revision to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_repeat_validation_bridges_a_cancelled_event_week(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-august-20', 'AUGUST 20', 'PSALMS 79-81', 8, 2026 ),
			$this->week( 'week-august-27', 'AUGUST 27', 'PSALMS 82-84', 8, 2026 ),
			$this->week( 'week-september-3', 'SEPTEMBER 3', 'PSALMS 85-87', 9, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-convention',
				'type'       => 'convention',
				'label'      => 'Eternal Happiness Convention',
				'start_date' => '2026-08-28',
				'end_date'   => '2026-08-30',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-august-20-talk', 'week-august-20', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-september-3-talk', 'week-september-3', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-repeat', 'Repeat', 'Speaker' ),
		);
		$this->wpdb->assignments = array();
		$revision_id             = 'revision-event-bridge-repeat';
		$this->seedRevision(
			$revision_id,
			array(
				$this->snapshotAssignment( 'saved-august-20-talk', 'part-august-20-talk', 'participant-repeat', 'speaker' ),
				$this->snapshotAssignment( 'saved-september-3-talk', 'part-september-3-talk', 'participant-repeat', 'speaker' ),
			),
			'2026-07-25 10:00:00',
			1,
			8,
			2026
		);

		try {
			Schedule::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'] )
			);
			self::fail( 'Expected repeat validation to bridge the cancelled convention week.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( array(), $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_rejects_assignments_saved_for_a_now_cancelled_week(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-august-27', 'AUGUST 27', 'PSALMS 82-84', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-convention',
				'type'       => 'convention',
				'label'      => 'Eternal Happiness Convention',
				'start_date' => '2026-08-28',
				'end_date'   => '2026-08-30',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-august-27-talk', 'week-august-27', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-saved', 'Saved', 'Speaker' ),
		);
		$this->wpdb->assignments = array();
		$revision_id = 'revision-cancelled-week';
		$this->seedRevision(
			$revision_id,
			array(
				$this->snapshotAssignment( 'saved-august-27-talk', 'part-august-27-talk', 'participant-saved', 'speaker' ),
			),
			'2026-07-25 10:00:00',
			1,
			8,
			2026
		);

		try {
			Schedule::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'] )
			);
			self::fail( 'Expected the cancelled event-week assignment to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
			self::assertStringContainsString( 'cancelled', strtolower( $error->getMessage() ) );
		}

		self::assertSame( array(), $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_restore_rejects_a_saved_cbs_assignment_for_a_now_active_circuit_visit(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-circuit', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-08-17',
				'end_date'   => '2026-08-23',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-circuit-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-conductor', 'Saved', 'Conductor' ),
		);
		$this->wpdb->assignments = array();
		$this->seedRevision(
			'revision-circuit-cbs',
			array( $this->snapshotAssignment( 'saved-circuit-cbs', 'part-circuit-cbs', 'participant-conductor', 'conductor' ) ),
			'2026-07-25 10:00:00',
			1,
			8,
			2026
		);

		try {
			Schedule::restore_month_revision(
				'revision-circuit-cbs',
				array( 'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'] )
			);
			self::fail( 'Expected the circuit-visit CBS snapshot to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'circuit_visit_cbs_revision_changed', $error->error_code() );
		}

		self::assertSame( array(), $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_month_restore_preserves_unchanged_dormant_cbs_and_restores_other_assignments(): void {
		$target = $this->seedCircuitRevisionRestoreFixture();
		$this->seedRevision( 'revision-circuit-month', $target, '2026-07-25 10:00:00', 3, 8, 2026 );

		$result = Schedule::restore_month_revision(
			'revision-circuit-month',
			array( 'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 'assignment-dormant-cbs', $by_part['part-circuit-cbs']['id'] );
		self::assertSame( 'participant-conductor', $by_part['part-circuit-cbs']['participant_id'] );
		self::assertSame( 'participant-saved-speaker', $by_part['part-circuit-talk']['participant_id'] );
	}

	public function test_week_restore_preserves_unchanged_dormant_cbs_and_restores_other_assignments(): void {
		$target = $this->seedCircuitRevisionRestoreFixture();
		$this->seedRevision( 'revision-circuit-week', $target, '2026-07-25 10:00:00', 3, 8, 2026, 'week-circuit' );

		$result = Schedule::restore_week_revision(
			'week-circuit',
			'revision-circuit-week',
			array( 'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'] )
		);

		self::assertSame( 2, $result['restored'] );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 'assignment-dormant-cbs', $by_part['part-circuit-cbs']['id'] );
		self::assertSame( 'participant-conductor', $by_part['part-circuit-cbs']['participant_id'] );
		self::assertSame( 'participant-saved-speaker', $by_part['part-circuit-talk']['participant_id'] );
	}

	public function test_reset_rolls_back_clear_and_snapshot_when_mandatory_audit_fails(): void {
		$beforeAssignments           = $this->wpdb->assignments;
		$expectedToken               = $this->stateHashes( 7, 2026 )['stateToken'];
		$this->wpdb->failAuditInsert = true;

		try {
			Schedule::reset_month_assignments(
				array(
					'month'         => 7,
					'year'          => 2026,
					'expectedToken' => $expectedToken,
				)
			);
			self::fail( 'Expected a mandatory-audit failure.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->revisions );
		self::assertCount( 0, $this->wpdb->revisionAssignments );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_autofill_can_reuse_the_chairman_for_what_would_you_say_without_preferring_him(): void {
		$chairman = $this->part( 'part-current-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' );
		$what_would_you_say = $this->part( 'part-current-what-would-you-say', 'week-current', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$only_candidate = $this->participant( 'participant-only', 'Only', 'Candidate' );
		$only_candidate['is_elder']                        = 1;
		$only_candidate['is_ministerial_servant']          = 0;
		$only_candidate['is_approved_what_would_you_say'] = 1;
		$this->wpdb->weeks = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array( $chairman, $what_would_you_say );
		$this->wpdb->participants = array( $only_candidate );
		$this->wpdb->assignments  = array();

		$result  = Schedule::auto_assign( 'week-current' );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'participant-only', $by_part['part-current-chairman']['participant_id'] );
		self::assertSame( 'participant-only', $by_part['part-current-what-would-you-say']['participant_id'] );
		self::assertSame( 0, (int) ( $by_part['part-current-chairman']['same_week_conflict_override'] ?? 0 ) );
		self::assertSame( 0, (int) ( $by_part['part-current-what-would-you-say']['same_week_conflict_override'] ?? 0 ) );

		$chair_candidate = $this->participant( 'participant-chair', 'Chair', 'Candidate' );
		$free_candidate  = $this->participant( 'participant-free', 'Free', 'Candidate' );
		$candidates      = array( $chair_candidate, $free_candidate );
		foreach ( $candidates as &$candidate ) {
			$candidate['is_elder']                        = 1;
			$candidate['is_ministerial_servant']          = 0;
			$candidate['is_approved_what_would_you_say'] = 1;
		}
		unset( $candidate );
		$this->wpdb->participants = $candidates;
		$this->wpdb->assignments  = array();

		$result  = Schedule::auto_assign( 'week-current' );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertNotSame(
			$by_part['part-current-chairman']['participant_id'],
			$by_part['part-current-what-would-you-say']['participant_id']
		);
	}

	public function test_autofill_can_assign_chairman_after_a_preassigned_what_would_you_say_duty(): void {
		$chairman = $this->part( 'part-current-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' );
		$what_would_you_say = $this->part( 'part-current-what-would-you-say', 'week-current', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$candidate = $this->participant( 'participant-candidate', 'Only', 'Candidate' );
		$candidate['is_elder']                        = 1;
		$candidate['is_ministerial_servant']          = 0;
		$candidate['is_approved_what_would_you_say'] = 1;
		$this->wpdb->weeks = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array( $chairman, $what_would_you_say );
		$this->wpdb->participants = array( $candidate );
		$this->wpdb->assignments  = array(
			$this->liveAssignment(
				'assignment-current-what-would-you-say',
				'part-current-what-would-you-say',
				'participant-candidate',
				'speaker',
				self::USER_ID
			),
		);

		$result  = Schedule::auto_assign( 'week-current' );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );

		self::assertSame( 1, $result['assigned'] );
		self::assertSame( 'participant-candidate', $by_part['part-current-chairman']['participant_id'] );
		self::assertSame( 0, (int) ( $by_part['part-current-chairman']['same_week_conflict_override'] ?? 0 ) );
	}

	public function test_autofill_prefers_a_complete_female_ministry_pair(): void {
		$part                       = $this->part( 'part-conversation', 'week-current', 4, 'Starting a Conversation', 'conversation', 'ministry' );
		$part['requires_assistant'] = 1;
		$female_a                   = $this->participant( 'participant-female-a', 'Fiona', 'Alpha' );
		$female_b                   = $this->participant( 'participant-female-b', 'Faith', 'Beta' );
		$male_a                     = $this->participant( 'participant-male-a', 'Mark', 'Alpha' );
		$male_b                     = $this->participant( 'participant-male-b', 'Mason', 'Beta' );
		$female_a['gender']         = 'F';
		$female_b['gender']         = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $male_a, $female_a, $male_b, $female_b );
		$this->wpdb->assignments    = array();

		$result       = Schedule::auto_assign( 'week-current' );
		$assignments  = array_column( $this->wpdb->assignments, null, 'role' );
		$participants = array_column( $this->wpdb->participants, null, 'id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'F', $participants[ $assignments['student']['participant_id'] ]['gender'] );
		self::assertSame( 'F', $participants[ $assignments['assistant']['participant_id'] ]['gender'] );
		self::assertNotSame( $assignments['student']['participant_id'], $assignments['assistant']['participant_id'] );
	}

	public function test_autofill_same_gender_pair_skips_away_join_and_leave_date_ineligible_candidates(): void {
		$part                       = $this->part( 'part-conversation', 'week-current', 4, 'Starting a Conversation', 'conversation', 'ministry' );
		$part['requires_assistant'] = 1;
		$away                       = $this->participant( 'participant-away', 'Fiona', 'Away' );
		$late_join                  = $this->participant( 'participant-late-join', 'Faye', 'Later' );
		$left                       = $this->participant( 'participant-left', 'Flora', 'Former' );
		$available_a                = $this->participant( 'participant-available-a', 'Faith', 'Alpha' );
		$available_b                = $this->participant( 'participant-available-b', 'Fern', 'Beta' );
		$away['gender']             = 'F';
		$late_join['gender']        = 'F';
		$left['gender']             = 'F';
		$available_a['gender']      = 'F';
		$available_b['gender']      = 'F';
		$away['away_periods']       = '[{"start":"2026-07-16","end":"2026-07-16","days":"thursday","note":"Away"}]';
		$late_join['join_date']      = '2026-07-17';
		$left['leave_date']         = '2026-07-15';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $away, $late_join, $left, $available_a, $available_b );
		$this->wpdb->assignments    = array();

		$result    = Schedule::auto_assign( 'week-current' );
		$assignees = array_column( $this->wpdb->assignments, 'participant_id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertEqualsCanonicalizing(
			array( 'participant-available-a', 'participant-available-b' ),
			$assignees
		);
	}

	public function test_autofill_does_not_use_a_male_pair_for_a_routine_ministry_demonstration(): void {
		$part                       = $this->part( 'part-follow-up', 'week-current', 5, 'Following Up', 'followUp', 'ministry' );
		$part['requires_assistant'] = 1;
		$female                     = $this->participant( 'participant-female', 'Fiona', 'Solo' );
		$male_a                     = $this->participant( 'participant-male-a', 'Mark', 'Alpha' );
		$male_b                     = $this->participant( 'participant-male-b', 'Mason', 'Beta' );
		$female['gender']           = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $female, $male_a, $male_b );
		$this->wpdb->assignments    = array();

		$result = Schedule::auto_assign( 'week-current' );

		self::assertSame( 0, $result['assigned'] );
		self::assertSame( 2, $result['skipped'] );
		self::assertSame( array(), $this->wpdb->assignments );
	}

	public function test_autofill_leaves_a_ministry_demonstration_empty_when_only_a_mixed_pair_exists(): void {
		$part                       = $this->part( 'part-making-disciples', 'week-current', 6, 'Making Disciples', 'makingDisciples', 'ministry' );
		$part['requires_assistant'] = 1;
		$female                     = $this->participant( 'participant-female', 'Fiona', 'Solo' );
		$male                       = $this->participant( 'participant-male', 'Mark', 'Solo' );
		$female['gender']           = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $female, $male );
		$this->wpdb->assignments    = array();

		$result = Schedule::auto_assign( 'week-current' );

		self::assertSame( 0, $result['assigned'] );
		self::assertSame( 2, $result['skipped'] );
		self::assertSame( array(), $this->wpdb->assignments );
	}

	public function test_autofill_can_use_a_male_pair_for_an_explaining_beliefs_demonstration(): void {
		$part                       = $this->part( 'part-explaining', 'week-current', 7, 'Explaining Your Beliefs', 'explainingBeliefs', 'ministry' );
		$part['requires_assistant'] = 1;
		$female                     = $this->participant( 'participant-female', 'Fiona', 'Solo' );
		$male_a                     = $this->participant( 'participant-male-a', 'Mark', 'Alpha' );
		$male_b                     = $this->participant( 'participant-male-b', 'Mason', 'Beta' );
		$female['gender']           = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $female, $male_a, $male_b );
		$this->wpdb->assignments    = array();

		$result       = Schedule::auto_assign( 'week-current' );
		$assignments  = array_column( $this->wpdb->assignments, null, 'role' );
		$participants = array_column( $this->wpdb->participants, null, 'id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'M', $participants[ $assignments['student']['participant_id'] ]['gender'] );
		self::assertSame( 'M', $participants[ $assignments['assistant']['participant_id'] ]['gender'] );
	}

	public function test_autofill_explaining_beliefs_pair_avoids_previous_week_work_as_a_complete_pair(): void {
		$current                      = $this->part( 'part-explaining', 'week-current', 7, 'Explaining Your Beliefs', 'explainingBeliefs', 'ministry' );
		$current['requires_assistant'] = 1;
		$previous                     = $this->part( 'part-previous-talk', 'week-previous', 4, 'Treasures Talk', 'talk', 'treasures' );
		$female_a                     = $this->participant( 'participant-female-a', 'Fiona', 'Alpha' );
		$female_b                     = $this->participant( 'participant-female-b', 'Faith', 'Beta' );
		$male_a                       = $this->participant( 'participant-male-a', 'Mark', 'Alpha' );
		$male_b                       = $this->participant( 'participant-male-b', 'Mason', 'Beta' );
		$female_a['gender']           = 'F';
		$female_b['gender']           = 'F';
		$this->wpdb->weeks            = array(
			$this->week( 'week-previous', 'JULY 6-12', 'JEREMIAH 13-15', 7, 2026 ),
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts            = array( $previous, $current );
		$this->wpdb->participants     = array( $female_a, $female_b, $male_a, $male_b );
		$this->wpdb->assignments      = array(
			$this->liveAssignment( 'assignment-previous', 'part-previous-talk', 'participant-female-b', 'speaker', self::USER_ID ),
		);

		$result       = Schedule::auto_assign( 'week-current' );
		$current_rows = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => 'part-explaining' === $assignment['meeting_part_id']
			)
		);
		$participants = array_column( $this->wpdb->participants, null, 'id' );

		self::assertSame( 2, $result['assigned'] );
		self::assertCount( 2, $current_rows );
		foreach ( $current_rows as $assignment ) {
			self::assertSame( 'M', $participants[ $assignment['participant_id'] ]['gender'] );
		}
		self::assertSame( 0, $result['consecutiveFallbacks'] );
	}

	public function test_autofill_keeps_a_solo_explaining_beliefs_talk_male_only(): void {
		$part                     = $this->part( 'part-explaining-talk', 'week-current', 7, 'Explaining Your Beliefs', 'explainingBeliefs', 'ministry' );
		$female                   = $this->participant( 'participant-female', 'Fiona', 'Alpha' );
		$male                     = $this->participant( 'participant-male', 'Mark', 'Alpha' );
		$female['gender']         = 'F';
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array( $part );
		$this->wpdb->participants = array( $female, $male );
		$this->wpdb->assignments  = array();

		$result = Schedule::auto_assign( 'week-current' );

		self::assertSame( 1, $result['assigned'] );
		self::assertCount( 1, $this->wpdb->assignments );
		self::assertSame( 'participant-male', $this->wpdb->assignments[0]['participant_id'] );
		self::assertSame( 'student', $this->wpdb->assignments[0]['role'] );
	}

	public function test_autofill_rotates_distinct_sisters_across_multiple_ministry_pairs(): void {
		$conversation                       = $this->part( 'part-conversation', 'week-current', 4, 'Starting a Conversation', 'conversation', 'ministry' );
		$follow_up                          = $this->part( 'part-follow-up', 'week-current', 5, 'Following Up', 'followUp', 'ministry' );
		$conversation['requires_assistant'] = 1;
		$follow_up['requires_assistant']    = 1;
		$participants                      = array();
		foreach ( array( 'a', 'b', 'c', 'd' ) as $suffix ) {
			$participant           = $this->participant( 'participant-' . $suffix, 'Sister', strtoupper( $suffix ) );
			$participant['gender'] = 'F';
			$participants[]        = $participant;
		}
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array( $conversation, $follow_up );
		$this->wpdb->participants = $participants;
		$this->wpdb->assignments  = array();

		$result    = Schedule::auto_assign( 'week-current' );
		$assignees = array_column( $this->wpdb->assignments, 'participant_id' );

		self::assertSame( 4, $result['assigned'] );
		self::assertCount( 4, array_unique( $assignees ) );
		foreach ( $this->wpdb->participants as $participant ) {
			self::assertNotNull( $participant['last_assigned_date'] );
		}
	}

	public function test_autofill_matches_a_preassigned_ministry_counterpart_and_preserves_manual_mixed_pairs(): void {
		$part                       = $this->part( 'part-conversation', 'week-current', 4, 'Starting a Conversation', 'conversation', 'ministry' );
		$part['requires_assistant'] = 1;
		$female_a                   = $this->participant( 'participant-female-a', 'Fiona', 'Alpha' );
		$female_b                   = $this->participant( 'participant-female-b', 'Faith', 'Beta' );
		$male_a                     = $this->participant( 'participant-male-a', 'Mark', 'Alpha' );
		$male_b                     = $this->participant( 'participant-male-b', 'Mason', 'Beta' );
		$female_a['gender']         = 'F';
		$female_b['gender']         = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $female_a, $female_b, $male_a, $male_b );
		$this->wpdb->assignments    = array(
			$this->liveAssignment( 'assignment-assistant', 'part-conversation', 'participant-male-a', 'assistant', self::USER_ID ),
		);

		$result      = Schedule::auto_assign( 'week-current' );
		$assignments = array_column( $this->wpdb->assignments, null, 'role' );

		self::assertSame( 1, $result['assigned'] );
		self::assertSame( 'participant-male-b', $assignments['student']['participant_id'] );

		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-student', 'part-conversation', 'participant-female-a', 'student', self::USER_ID ),
		);
		$result                  = Schedule::auto_assign( 'week-current' );
		$assignments             = array_column( $this->wpdb->assignments, null, 'role' );

		self::assertSame( 1, $result['assigned'] );
		self::assertSame( 'participant-female-b', $assignments['assistant']['participant_id'] );

		$this->wpdb->participants = array( $female_a, $male_a, $male_b );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-student', 'part-conversation', 'participant-female-a', 'student', self::USER_ID ),
		);
		$one_sided                = $this->wpdb->assignments;
		$result                   = Schedule::auto_assign( 'week-current' );

		self::assertSame( 0, $result['assigned'] );
		self::assertSame( 1, $result['skipped'] );
		self::assertSame( $one_sided, $this->wpdb->assignments );

		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-student', 'part-conversation', 'participant-female-a', 'student', self::USER_ID ),
			$this->liveAssignment( 'assignment-assistant', 'part-conversation', 'participant-male-a', 'assistant', self::USER_ID ),
		);
		$manual_mixed = $this->wpdb->assignments;

		$result = Schedule::auto_assign( 'week-current' );

		self::assertSame( 0, $result['assigned'] );
		self::assertSame( $manual_mixed, $this->wpdb->assignments );
	}

	public function test_manual_candidate_drawer_keeps_a_cross_gender_ministry_override_available(): void {
		$part                       = $this->part( 'part-conversation', 'week-current', 4, 'Starting a Conversation', 'conversation', 'ministry' );
		$part['requires_assistant'] = 1;
		$female                     = $this->participant( 'participant-female', 'Fiona', 'Student' );
		$male                       = $this->participant( 'participant-male', 'Mark', 'Assistant' );
		$female['gender']           = 'F';
		$this->wpdb->weeks          = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts          = array( $part );
		$this->wpdb->participants   = array( $female, $male );
		$this->wpdb->assignments    = array(
			$this->liveAssignment( 'assignment-student', 'part-conversation', 'participant-female', 'student', self::USER_ID ),
		);

		$candidates = Schedule::eligible_candidates( 'part-conversation', 'assistant' );

		self::assertContains( 'participant-male', array_column( $candidates, 'id' ) );
	}

	public function test_autofill_assigns_the_chairman_before_an_earlier_numbered_prayer_and_prefers_another_brother(): void {
		$chairman     = $this->participant( 'participant-chairman', 'Chris', 'Chairman' );
		$otherBrother = $this->participant( 'participant-other', 'Otto', 'Other' );
		$otherBrother['is_approved_chairman'] = 0;
		$this->wpdb->weeks        = array(
			$this->week( 'week-prior', 'JULY 6-12', 'JEREMIAH 13-15', 7, 2026 ),
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-prior', 'week-prior', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
			$this->part( 'part-prayer', 'week-current', 1, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-chairman', 'week-current', 99, 'Chairman', 'chairman', 'treasures' ),
		);
		$this->wpdb->participants = array( $chairman, $otherBrother );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-prior', 'part-prior', 'participant-other', 'student', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );

		$current = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => in_array( $assignment['meeting_part_id'], array( 'part-chairman', 'part-prayer' ), true )
			)
		);
		$byPart  = array_column( $current, null, 'meeting_part_id' );
		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 1, $result['consecutiveFallbacks'] );
		self::assertSame( 'participant-chairman', $byPart['part-chairman']['participant_id'] );
		self::assertSame( 'participant-other', $byPart['part-prayer']['participant_id'] );
	}

	public function test_autofill_uses_the_chairman_for_prayer_when_no_other_brother_is_eligible(): void {
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-prayer', 'week-current', 1, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-chairman', 'week-current', 99, 'Chairman', 'chairman', 'treasures' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-chairman', 'Chris', 'Chairman' ),
		);
		$this->wpdb->assignments  = array();

		$result = Schedule::auto_assign( 'week-current' );

		$current = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => in_array( $assignment['meeting_part_id'], array( 'part-chairman', 'part-prayer' ), true )
			)
		);
		$byPart  = array_column( $current, null, 'meeting_part_id' );
		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'participant-chairman', $byPart['part-chairman']['participant_id'] );
		self::assertSame( 'participant-chairman', $byPart['part-prayer']['participant_id'] );
	}

	public function test_autofill_preserves_a_manual_chairman_prayer_and_fills_only_the_empty_prayer(): void {
		$chairman     = $this->participant( 'participant-chairman', 'Chris', 'Chairman' );
		$otherBrother = $this->participant( 'participant-other', 'Otto', 'Other' );
		$otherBrother['is_approved_chairman'] = 0;
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-opening-prayer', 'week-current', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-closing-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array( $chairman, $otherBrother );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-chairman', 'part-chairman', 'participant-chairman', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-opening-prayer', 'part-opening-prayer', 'participant-chairman', 'prayer', self::USER_ID ),
		);
		$manualAssignments        = $this->wpdb->assignments;

		$result = Schedule::auto_assign( 'week-current' );

		$closingPrayer = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => 'part-closing-prayer' === $assignment['meeting_part_id']
			)
		);
		self::assertSame( 1, $result['assigned'] );
		self::assertSame( $manualAssignments, array_slice( $this->wpdb->assignments, 0, count( $manualAssignments ) ) );
		self::assertCount( 1, $closingPrayer );
		self::assertSame( 'participant-other', $closingPrayer[0]['participant_id'] );
	}

	public function test_autofill_keeps_the_chairman_off_both_prayers_when_two_other_brothers_are_eligible(): void {
		$chairman      = $this->participant( 'participant-chairman', 'Chris', 'Chairman' );
		$firstBrother  = $this->participant( 'participant-first', 'Frank', 'First' );
		$secondBrother = $this->participant( 'participant-second', 'Sam', 'Second' );
		$firstBrother['is_approved_chairman']  = 0;
		$secondBrother['is_approved_chairman'] = 0;
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-opening-prayer', 'week-current', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-closing-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array( $chairman, $firstBrother, $secondBrother );
		$this->wpdb->assignments  = array();

		$result = Schedule::auto_assign( 'week-current' );

		$prayerAssignees = array_column(
			array_values(
				array_filter(
					$this->wpdb->assignments,
					static fn( array $assignment ): bool => in_array( $assignment['meeting_part_id'], array( 'part-opening-prayer', 'part-closing-prayer' ), true )
				)
			),
			'participant_id'
		);
		self::assertSame( 3, $result['assigned'] );
		self::assertCount( 2, array_unique( $prayerAssignees ) );
		self::assertNotContains( 'participant-chairman', $prayerAssignees );
	}

	public function test_autofill_prefers_weekly_free_brothers_for_both_prayers_over_part_five_and_six_assignees(): void {
		$partFive                         = $this->participant( 'participant-part-five', 'Peter', 'Five' );
		$partSix                         = $this->participant( 'participant-part-six', 'Simon', 'Six' );
		$freeAlpha                       = $this->participant( 'participant-free-alpha', 'Aaron', 'Free' );
		$freeBeta                        = $this->participant( 'participant-free-beta', 'Brian', 'Free' );
		$partFive['is_approved_chairman'] = 0;
		$partFive['is_approved_gems']     = 0;
		$partSix['is_approved_chairman']  = 0;
		$partSix['is_approved_treasures'] = 0;
		$freeAlpha['is_approved_chairman']  = 0;
		$freeAlpha['is_approved_treasures'] = 0;
		$freeAlpha['is_approved_gems']      = 0;
		$freeBeta['is_approved_chairman']   = 0;
		$freeBeta['is_approved_treasures']  = 0;
		$freeBeta['is_approved_gems']       = 0;

		$this->wpdb->weeks = array(
			$this->week( 'week-old-alpha', 'JULY 2', 'PSALMS 47-50', 7, 2026 ),
			$this->week( 'week-old-beta', 'JULY 9', 'PSALMS 51-55', 7, 2026 ),
			$this->week( 'week-prior-empty', 'JULY 16', 'PSALMS 56-59', 7, 2026 ),
			$this->week( 'week-current', 'JULY 23', 'PSALMS 60-62', 7, 2026 ),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-old-alpha-prayer', 'week-old-alpha', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-old-beta-prayer', 'week-old-beta', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-opening-prayer', 'week-current', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-five', 'week-current', 5, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-six', 'week-current', 6, 'Digging for Spiritual Gems', 'gems', 'treasures' ),
			$this->part( 'part-closing-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array( $partFive, $partSix, $freeAlpha, $freeBeta );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-old-alpha-prayer', 'part-old-alpha-prayer', 'participant-free-alpha', 'prayer', self::USER_ID ),
			$this->liveAssignment( 'assignment-old-beta-prayer', 'part-old-beta-prayer', 'participant-free-beta', 'prayer', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );

		$currentAssignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => in_array(
					$assignment['meeting_part_id'],
					array( 'part-opening-prayer', 'part-five', 'part-six', 'part-closing-prayer' ),
					true
				)
			)
		);
		$byPart             = array_column( $currentAssignments, null, 'meeting_part_id' );
		$prayerAssignees    = array(
			$byPart['part-opening-prayer']['participant_id'],
			$byPart['part-closing-prayer']['participant_id'],
		);

		self::assertSame( 4, $result['assigned'] );
		self::assertSame( 'participant-part-five', $byPart['part-five']['participant_id'] );
		self::assertSame( 'participant-part-six', $byPart['part-six']['participant_id'] );
		self::assertEqualsCanonicalizing(
			array( 'participant-free-alpha', 'participant-free-beta' ),
			$prayerAssignees
		);
	}

	public function test_autofill_prefers_a_weekly_free_previous_week_candidate_over_a_current_part_assignee_for_closing_prayer(): void {
		$partAssignee                              = $this->participant( 'participant-part-five', 'Peter', 'Five' );
		$previousWeek                              = $this->participant( 'participant-previous-week', 'Paul', 'Previous' );
		$partAssignee['is_approved_chairman']      = 0;
		$previousWeek['is_approved_chairman']      = 0;
		$previousWeek['is_approved_treasures']     = 0;
		$previousWeek['is_approved_gems']          = 0;
		$this->wpdb->weeks                         = array(
			$this->week( 'week-prior', 'JULY 16', 'PSALMS 56-59', 7, 2026 ),
			$this->week( 'week-current', 'JULY 23', 'PSALMS 60-62', 7, 2026 ),
		);
		$this->wpdb->parts                         = array(
			$this->part( 'part-prior', 'week-prior', 10, 'Local Needs', 'localNeeds', 'living' ),
			$this->part( 'part-five', 'week-current', 5, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-closing-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants                  = array( $partAssignee, $previousWeek );
		$this->wpdb->assignments                   = array(
			$this->liveAssignment( 'assignment-prior', 'part-prior', 'participant-previous-week', 'speaker', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );

		$currentAssignments = array_column(
			array_values(
				array_filter(
					$this->wpdb->assignments,
					static fn( array $assignment ): bool => in_array(
						$assignment['meeting_part_id'],
						array( 'part-five', 'part-closing-prayer' ),
						true
					)
				)
			),
			null,
			'meeting_part_id'
		);

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'participant-part-five', $currentAssignments['part-five']['participant_id'] );
		self::assertSame( 'participant-previous-week', $currentAssignments['part-closing-prayer']['participant_id'] );
		self::assertSame( 1, $result['consecutiveFallbacks'] );
	}

	public function test_autofill_reuses_a_part_assignee_for_prayer_when_no_weekly_free_brother_is_eligible(): void {
		$onlyBrother                              = $this->participant( 'participant-only', 'Owen', 'Only' );
		$onlyBrother['is_approved_chairman']      = 0;
		$this->wpdb->weeks                        = array(
			$this->week( 'week-current', 'JULY 23', 'PSALMS 60-62', 7, 2026 ),
		);
		$this->wpdb->parts                        = array(
			$this->part( 'part-five', 'week-current', 5, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-closing-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants                 = array( $onlyBrother );
		$this->wpdb->assignments                  = array();

		$result = Schedule::auto_assign( 'week-current' );

		$currentAssignments = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 'participant-only', $currentAssignments['part-five']['participant_id'] );
		self::assertSame( 'participant-only', $currentAssignments['part-closing-prayer']['participant_id'] );
	}

	public function test_opening_and_closing_prayers_share_one_fairness_history(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-opening', 'JULY 2', 'PSALMS 47-50', 7, 2026 ),
			$this->week( 'week-closing', 'JULY 9', 'PSALMS 51-55', 7, 2026 ),
			$this->week( 'week-current', 'JULY 16', 'PSALMS 56-59', 7, 2026 ),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-opening', 'week-opening', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-closing', 'week-closing', 16, 'Closing Prayer', 'prayer', 'living' ),
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-prayer', 'Peter', 'Prayer' ),
		);
		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-opening', 'part-opening', 'participant-prayer', 'prayer', self::USER_ID ),
			$this->liveAssignment( 'assignment-closing', 'part-closing', 'participant-prayer', 'prayer', self::USER_ID ),
		);

		$history = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke(
			null,
			$this->wpdb->weeks[2]
		);

		self::assertSame( 2, $history['type']['participant-prayer|prayer'] );
		self::assertArrayNotHasKey( 'participant-prayer|prayer:treasures', $history['type'] );
		self::assertArrayNotHasKey( 'participant-prayer|prayer:living', $history['type'] );
	}

	public function test_closing_prayer_ranking_counts_a_previous_opening_prayer(): void {
		$previousPrayer                       = $this->participant( 'participant-previous-prayer', 'Peter', 'Prayer' );
		$previousOther                        = $this->participant( 'participant-previous-other', 'Owen', 'Other' );
		$previousPrayer['last_assigned_date'] = '2026-07-01 12:00:00';
		$previousOther['last_assigned_date']  = '2026-07-16 12:00:00';
		$this->wpdb->weeks                    = array(
			$this->week( 'week-opening', 'JULY 9', 'PSALMS 51-55', 7, 2026 ),
			$this->week( 'week-other', 'JULY 16', 'PSALMS 56-59', 7, 2026 ),
			$this->week( 'week-prior-empty', 'JULY 23', 'PSALMS 60-62', 7, 2026 ),
			$this->week( 'week-current', 'JULY 30', 'PSALMS 63-68', 7, 2026 ),
		);
		$this->wpdb->parts                    = array(
			$this->part( 'part-opening', 'week-opening', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-other', 'week-other', 10, 'Local Needs', 'localNeeds', 'living' ),
			$this->part( 'part-current', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
		);
		$this->wpdb->participants             = array( $previousPrayer, $previousOther );
		$this->wpdb->assignments              = array(
			$this->liveAssignment( 'assignment-opening', 'part-opening', 'participant-previous-prayer', 'prayer', self::USER_ID ),
			$this->liveAssignment( 'assignment-other', 'part-other', 'participant-previous-other', 'speaker', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );

		$currentAssignments = array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $assignment ): bool => 'part-current' === $assignment['meeting_part_id']
			)
		);
		self::assertSame( 1, $result['assigned'] );
		self::assertSame( 'participant-previous-other', $currentAssignments[0]['participant_id'] );
	}

	public function test_autofill_prefers_a_weekly_free_part_assignee_when_prayer_was_manually_assigned(): void {
		$prayerHolder                              = $this->participant( 'participant-prayer-holder', 'Peter', 'Prayer' );
		$weeklyFree                                = $this->participant( 'participant-weekly-free', 'Frank', 'Free' );
		$prayerHolder['is_approved_chairman']      = 0;
		$weeklyFree['is_approved_chairman']        = 0;
		$this->wpdb->weeks                         = array(
			$this->week( 'week-old', 'JULY 9', 'PSALMS 51-55', 7, 2026 ),
			$this->week( 'week-prior-empty', 'JULY 16', 'PSALMS 56-59', 7, 2026 ),
			$this->week( 'week-current', 'JULY 23', 'PSALMS 60-62', 7, 2026 ),
		);
		$this->wpdb->parts                         = array(
			$this->part( 'part-old', 'week-old', 5, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-opening-prayer', 'week-current', 2, 'Opening Prayer', 'prayer', 'treasures' ),
			$this->part( 'part-five', 'week-current', 5, 'Treasures from God’s Word', 'talk', 'treasures' ),
		);
		$this->wpdb->participants                  = array( $prayerHolder, $weeklyFree );
		$this->wpdb->assignments                   = array(
			$this->liveAssignment( 'assignment-old', 'part-old', 'participant-weekly-free', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-manual-prayer', 'part-opening-prayer', 'participant-prayer-holder', 'prayer', self::USER_ID ),
		);
		$manualPrayer                              = $this->wpdb->assignments[1];

		$result = Schedule::auto_assign( 'week-current' );

		$currentAssignments = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 1, $result['assigned'] );
		self::assertSame( $manualPrayer, $currentAssignments['part-opening-prayer'] );
		self::assertSame( 'participant-weekly-free', $currentAssignments['part-five']['participant_id'] );
	}

	public function test_month_autofill_follows_strict_chairman_order_and_skips_date_ineligible_people(): void {
		$order = array(
			'participant-late-join',
			'participant-rotation-a',
			'participant-rotation-b',
			'participant-rotation-c',
			'participant-rotation-d',
			'participant-rotation-e',
			'participant-rotation-f',
			'participant-rotation-g',
		);
		$this->wpdb->chairmanOrder = $order;
		$this->wpdb->weeks         = array(
			$this->week( 'week-july-30', 'JULY 30', 'PSALMS 83-86', 7, 2026 ),
			$this->week( 'week-august-6', 'AUGUST 6', 'PSALMS 87-89', 8, 2026 ),
			$this->week( 'week-august-13', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-august-20', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
			$this->week( 'week-august-27', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
			$this->week( 'week-september-3', 'SEPTEMBER 3', 'PSALMS 100-102', 9, 2026 ),
		);
		$this->wpdb->parts         = array(
			$this->part( 'part-july-chairman', 'week-july-30', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-july-talk', 'week-july-30', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-august-6-chairman', 'week-august-6', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-august-6-talk', 'week-august-6', 12, 'Living as Christians Talk', 'discussion', 'living' ),
			$this->part( 'part-august-13-chairman', 'week-august-13', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-august-20-chairman', 'week-august-20', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-august-27-chairman', 'week-august-27', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-september-3-chairman', 'week-september-3', 0, 'Chairman', 'chairman', 'treasures' ),
		);
		$this->wpdb->participants  = array_map(
			fn( string $id ): array => $this->participant( $id, ucfirst( str_replace( 'participant-', '', $id ) ), 'Rotation' ),
			$order
		);
		foreach ( $this->wpdb->participants as &$participant ) {
			if ( 'participant-late-join' === $participant['id'] ) {
				$participant['join_date'] = '2026-08-07';
			}
			if ( 'participant-rotation-b' === $participant['id'] ) {
				$participant['leave_date'] = '2026-08-01';
			}
			if ( 'participant-rotation-f' === $participant['id'] ) {
				$participant['away_periods'] = '[{"start":"2026-07-20","end":"2026-09-30","days":"both","note":"Holiday"}]';
			}
		}
		unset( $participant );
		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-july-chairman', 'part-july-chairman', 'participant-rotation-g', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-talk', 'part-july-talk', 'participant-rotation-a', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-august-6-talk', 'part-august-6-talk', 'participant-rotation-d', 'speaker', self::USER_ID ),
		);

		$result = Schedule::auto_assign_month(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $this->stateHashes( 8, 2026 )['stateToken'],
			)
		);

		$chairmanPartIds = array(
			'part-august-6-chairman',
			'part-august-13-chairman',
			'part-august-20-chairman',
			'part-august-27-chairman',
			'part-september-3-chairman',
		);
		$chairmen        = array();
		foreach ( $chairmanPartIds as $partId ) {
			$assignment = array_values(
				array_filter(
					$this->wpdb->assignments,
					static fn( array $row ): bool =>
						$partId === $row['meeting_part_id']
						&& 'chairman' === $row['role']
				)
			);
			$chairmen[] = $assignment[0]['participant_id'] ?? null;
		}

		self::assertSame( 5, $result['assigned'] );
		self::assertSame( 0, $result['consecutiveFallbacks'] );
		self::assertSame(
			array(
					'participant-rotation-a',
					'participant-rotation-c',
					'participant-rotation-d',
					'participant-rotation-e',
					'participant-rotation-g',
			),
			$chairmen
		);
	}

	public function test_chairman_rotation_uses_a_fresh_unlisted_fallback_when_configured_people_are_unavailable(): void {
		$configured = $this->participant( 'participant-configured', 'Configured', 'Chairman' );
		$configured['leave_date'] = '2026-08-01';
		$recent                   = $this->participant( 'participant-recent', 'Recent', 'Fallback' );
		$fresh                    = $this->participant( 'participant-fresh', 'Fresh', 'Fallback' );
		$this->wpdb->chairmanOrder = array( 'participant-configured' );
		$this->wpdb->weeks         = array(
			$this->week( 'week-previous', 'JULY 30', 'PSALMS 83-86', 7, 2026 ),
			$this->week( 'week-current', 'AUGUST 6', 'PSALMS 87-89', 8, 2026 ),
		);
		$this->wpdb->parts         = array(
			$this->part( 'part-previous-talk', 'week-previous', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' ),
		);
		$this->wpdb->participants  = array( $configured, $recent, $fresh );
		$this->wpdb->assignments   = array(
			$this->liveAssignment( 'assignment-previous-talk', 'part-previous-talk', 'participant-recent', 'speaker', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );
		$byPart = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );

		self::assertSame( 'participant-fresh', $byPart['part-current-chairman']['participant_id'] );
		self::assertSame( 0, $result['consecutiveFallbacks'] );
	}

	public function test_recent_unlisted_chairman_fallback_keeps_the_consecutive_assignment_warning(): void {
		$configured = $this->participant( 'participant-configured', 'Configured', 'Chairman' );
		$configured['away_periods'] = '[{"start":"2026-08-01","end":"2026-08-31","days":"thursday","note":"Away"}]';
		$recent                    = $this->participant( 'participant-recent', 'Recent', 'Fallback' );
		$this->wpdb->chairmanOrder = array( 'participant-configured' );
		$this->wpdb->weeks         = array(
			$this->week( 'week-previous', 'JULY 30', 'PSALMS 83-86', 7, 2026 ),
			$this->week( 'week-current', 'AUGUST 6', 'PSALMS 87-89', 8, 2026 ),
		);
		$this->wpdb->parts         = array(
			$this->part( 'part-previous-talk', 'week-previous', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' ),
		);
		$this->wpdb->participants  = array( $configured, $recent );
		$this->wpdb->assignments   = array(
			$this->liveAssignment( 'assignment-previous-talk', 'part-previous-talk', 'participant-recent', 'speaker', self::USER_ID ),
		);

		$result = Schedule::auto_assign( 'week-current' );
		$byPart = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );

		self::assertSame( 'participant-recent', $byPart['part-current-chairman']['participant_id'] );
		self::assertSame( 1, $result['consecutiveFallbacks'] );
	}

	public function test_eligible_candidates_include_exact_current_previous_and_next_week_parts(): void {
		$candidate = $this->participant( 'participant-candidate', 'Casey', 'Candidate' );
		$this->wpdb->weeks        = array(
			$this->week( 'week-previous', 'AUGUST 6', 'PSALMS 87-89', 8, 2026 ),
			$this->week( 'week-current', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-next', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-previous-chairman', 'week-previous', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-previous-opening', 'week-previous', 1, 'Opening Comments', 'openingComments', 'treasures' ),
			$this->part( 'part-previous-local-needs', 'week-previous', 11, 'Local Needs', 'localNeeds', 'living' ),
			$this->part( 'part-current-talk', 'week-current', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
			$this->part( 'part-next-reading', 'week-next', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
		);
		$this->wpdb->participants = array( $candidate );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-previous-chairman', 'part-previous-chairman', 'participant-candidate', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-previous-opening', 'part-previous-opening', 'participant-candidate', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-previous-local-needs', 'part-previous-local-needs', 'participant-candidate', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-current-talk', 'part-current-talk', 'participant-candidate', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-next-reading', 'part-next-reading', 'participant-candidate', 'student', self::USER_ID ),
		);

		$candidates = Schedule::eligible_candidates( 'part-current-prayer', 'prayer' );
		$byId       = array_column( $candidates, null, 'id' );

		self::assertArrayHasKey( 'participant-candidate', $byId );
		self::assertTrue( $byId['participant-candidate']['workedPreviousWeek'] );
		self::assertSame(
			array(
				'currentWeek' => array(
					array(
						'title' => 'Treasures Talk',
						'role'  => 'speaker',
					),
				),
				'previousWeek' => array(
					array(
						'title' => 'Chairman',
						'role'  => 'chairman',
					),
					array(
						'title' => 'Local Needs',
						'role'  => 'speaker',
					),
				),
				'nextWeek' => array(
					array(
						'title' => 'Bible Reading',
						'role'  => 'student',
					),
				),
			),
			$byId['participant-candidate']['assignmentContext']
		);
	}

	public function test_eligible_candidates_treat_the_adjacent_week_cbs_reader_and_conductor_as_different_duties(): void {
		$conductor                = $this->participant( 'participant-conductor', 'Conducting', 'Brother' );
		$reader                   = $this->participant( 'participant-reader', 'Reading', 'Brother' );
		$this->wpdb->weeks        = array(
			$this->week( 'week-current', 'SEPTEMBER 3', 'PSALMS 85-87', 9, 2026 ),
			$this->week( 'week-next', 'SEPTEMBER 10', 'PSALMS 88-90', 9, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-current-cbs', 'week-current', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-next-cbs', 'week-next', 12, 'Congregation Bible Study', 'cbs', 'living' ),
		);
		$this->wpdb->participants = array( $conductor, $reader );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-next-conductor', 'part-next-cbs', 'participant-conductor', 'conductor', self::USER_ID ),
			$this->liveAssignment( 'assignment-next-reader', 'part-next-cbs', 'participant-reader', 'reader', self::USER_ID ),
		);

		$readers    = array_column( Schedule::eligible_candidates( 'part-current-cbs', 'reader' ), 'id' );
		$conductors = array_column( Schedule::eligible_candidates( 'part-current-cbs', 'conductor' ), 'id' );

		// Conducting next week no longer hides someone from this week's reader
		// list, and reading next week still does.
		self::assertSame( array( 'participant-conductor' ), $readers );
		// The mirror image holds for the conductor slot.
		self::assertSame( array( 'participant-reader' ), $conductors );
	}

	public function test_candidate_context_does_not_label_distant_schedule_rows_as_adjacent_weeks(): void {
		$candidate = $this->participant( 'participant-candidate', 'Casey', 'Candidate' );
		$this->wpdb->weeks        = array(
			$this->week( 'week-distant-previous', 'JULY 30', 'PSALMS 83-86', 7, 2026 ),
			$this->week( 'week-current', 'AUGUST 13', 'PSALMS 90-92', 8, 2026 ),
			$this->week( 'week-distant-next', 'AUGUST 27', 'PSALMS 96-99', 8, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-distant-previous-talk', 'week-distant-previous', 4, 'Treasures Talk', 'talk', 'treasures' ),
			$this->part( 'part-current-prayer', 'week-current', 16, 'Closing Prayer', 'prayer', 'living' ),
			$this->part( 'part-distant-next-reading', 'week-distant-next', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
		);
		$this->wpdb->participants = array( $candidate );
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-distant-previous', 'part-distant-previous-talk', 'participant-candidate', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-distant-next', 'part-distant-next-reading', 'participant-candidate', 'student', self::USER_ID ),
		);

		$candidates = Schedule::eligible_candidates( 'part-current-prayer', 'prayer' );
		$byId       = array_column( $candidates, null, 'id' );

		self::assertArrayHasKey( 'participant-candidate', $byId );
		self::assertSame( array(), $byId['participant-candidate']['assignmentContext']['previousWeek'] );
		self::assertSame( array(), $byId['participant-candidate']['assignmentContext']['nextWeek'] );
	}

	public function test_forced_candidate_list_adds_only_same_week_conflicts_and_excludes_current_assignee(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$this->wpdb->parts[] = $this->part( 'part-july-ministry-talk', 'week-july', 7, 'Ministry Talk', 'talk', 'ministry' );
		$this->wpdb->participants[0]['is_elder']                 = 1;
		$this->wpdb->participants[1]['is_ministerial_servant']  = 1;
		$overridable_ms = $this->participant( 'participant-four', 'Delta', 'Four' );
		$overridable_ms['is_ministerial_servant'] = 1;
		$this->wpdb->participants[] = $overridable_ms;
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-cbs',
			'part-july-cbs',
			'participant-three',
			'conductor',
			self::USER_ID
		);
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-ministry-talk',
			'part-july-ministry-talk',
			'participant-four',
			'speaker',
			self::USER_ID
		);

		$free = $this->participant( 'participant-free', 'Free', 'Candidate' );
		$away = $this->participant( 'participant-away', 'Away', 'Candidate' );
		$away['away_periods'] = '[{"start":"2026-07-09","end":"2026-07-09","days":"thursday","note":"Holiday"}]';
		$unapproved = $this->participant( 'participant-unapproved', 'Unapproved', 'Candidate' );
		$unapproved['is_approved_cbs'] = 0;
		array_push( $this->wpdb->participants, $free, $away, $unapproved );

		$normal = Schedule::eligible_candidates( 'part-july-cbs', 'conductor' );
		$forced = Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true );

		self::assertSame( array( 'participant-free' ), array_column( $normal, 'id' ) );
		self::assertSame(
			array( 'participant-free', 'participant-four', 'participant-one' ),
			array_column( $forced, 'id' )
		);
		$byId = array_column( $forced, null, 'id' );
		self::assertFalse( $byId['participant-free']['sameWeekConflict'] );
		self::assertNull( $byId['participant-free']['sameWeekConflictToken'] );
		self::assertTrue( $byId['participant-one']['sameWeekConflict'] );
		self::assertTrue( $byId['participant-four']['sameWeekConflict'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $byId['participant-one']['sameWeekConflictToken'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $byId['participant-four']['sameWeekConflictToken'] );
		self::assertSame( 'elder', $byId['participant-one']['appointment'] );
		self::assertSame( 'ministerialServant', $byId['participant-four']['appointment'] );
		self::assertSame(
			array( array( 'title' => 'Bible Reading', 'role' => 'student' ) ),
			$byId['participant-one']['assignmentContext']['currentWeek']
		);
		self::assertSame(
			array( array( 'title' => 'Ministry Talk', 'role' => 'speaker' ) ),
			$byId['participant-four']['assignmentContext']['currentWeek']
		);
		// participant-two holds the Treasures talk, which is hard-blocked from CBS even with overrides enabled.
		self::assertArrayNotHasKey( 'participant-two', $byId );
		self::assertArrayNotHasKey( 'participant-three', $byId );
		self::assertArrayNotHasKey( 'participant-away', $byId );
		self::assertArrayNotHasKey( 'participant-unapproved', $byId );
	}

	public function test_major_teaching_parts_and_cbs_are_hard_blocked_in_both_directions_even_with_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-gems', 'week-july', 5, 'Spiritual Gems', 'gems', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-discussion', 'week-july', 9, 'Living as Christians', 'discussion', 'living' );
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );

		$cbs_conductor = $this->participant( 'participant-cbs-conductor', 'Cbs', 'Conductor' );
		$cbs_reader    = $this->participant( 'participant-cbs-reader', 'Cbs', 'Reader' );
		$gems_speaker  = $this->participant( 'participant-gems-speaker', 'Gems', 'Speaker' );
		$chairman      = $this->participant( 'participant-chair', 'Week', 'Chairman' );
		array_push( $this->wpdb->participants, $cbs_conductor, $cbs_reader, $gems_speaker, $chairman );

		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-july-cbs-cond', 'part-july-cbs', 'participant-cbs-conductor', 'conductor', self::USER_ID );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-july-cbs-read', 'part-july-cbs', 'participant-cbs-reader', 'reader', self::USER_ID );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-july-gems', 'part-july-gems', 'participant-gems-speaker', 'speaker', self::USER_ID );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-july-chair', 'part-july-chairman', 'participant-chair', 'chairman', self::USER_ID );

		// CBS conductor and CBS reader cannot appear for Spiritual Gems, Treasures talk, or Living discussion even with same-week override.
		foreach ( array( 'part-july-gems', 'part-july-talk', 'part-july-discussion' ) as $teaching_part_id ) {
			$forced_teaching = array_column( Schedule::eligible_candidates( $teaching_part_id, 'speaker', true ), null, 'id' );
			self::assertArrayNotHasKey( 'participant-cbs-conductor', $forced_teaching );
			self::assertArrayNotHasKey( 'participant-cbs-reader', $forced_teaching );
		}

		// Gems speaker, Treasures speaker (participant-two), and CBS counterpart cannot appear for CBS conductor or reader.
		$forced_cbs_conductor = array_column( Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true ), null, 'id' );
		$forced_cbs_reader    = array_column( Schedule::eligible_candidates( 'part-july-cbs', 'reader', true ), null, 'id' );
		self::assertArrayNotHasKey( 'participant-gems-speaker', $forced_cbs_conductor );
		self::assertArrayNotHasKey( 'participant-two', $forced_cbs_conductor );
		self::assertArrayNotHasKey( 'participant-cbs-reader', $forced_cbs_conductor );
		self::assertArrayNotHasKey( 'participant-gems-speaker', $forced_cbs_reader );
		self::assertArrayNotHasKey( 'participant-two', $forced_cbs_reader );
		self::assertArrayNotHasKey( 'participant-cbs-conductor', $forced_cbs_reader );

		// Chairman remains available for CBS via explicit same-week override.
		self::assertArrayHasKey( 'participant-chair', $forced_cbs_conductor );
		self::assertTrue( $forced_cbs_conductor['participant-chair']['sameWeekConflict'] );

		// Direct create/update with allowSameWeekConflict=true still refuses prohibited pairings with a clear 409 not_eligible error.
		$token_method = new ReflectionMethod( Schedule::class, 'same_week_conflict_token' );
		$history      = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke( null, $this->wpdb->weeks[0] );
		$gems_part    = array_column( $this->wpdb->parts, null, 'id' )['part-july-gems'];
		$cbs_part     = array_column( $this->wpdb->parts, null, 'id' )['part-july-cbs'];

		$gems_token = $token_method->invoke( null, $history, $cbs_conductor, $gems_part, 'speaker' );
		try {
			Schedule::update_assignment(
				'assignment-july-gems',
				array(
					'participantId'         => 'participant-cbs-conductor',
					'allowSameWeekConflict' => true,
					'sameWeekConflictToken' => $gems_token,
				)
			);
			self::fail( 'Expected CBS conductor to be blocked from Spiritual Gems even with override.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'not_eligible', $error->error_code() );
			self::assertStringContainsString( 'Congregation Bible Study', $error->getMessage() );
		}

		$reader_token = $token_method->invoke( null, $history, $cbs_conductor, $cbs_part, 'reader' );
		try {
			Schedule::update_assignment(
				'assignment-july-cbs-read',
				array(
					'participantId'         => 'participant-cbs-conductor',
					'allowSameWeekConflict' => true,
					'sameWeekConflictToken' => $reader_token,
				)
			);
			self::fail( 'Expected CBS conductor to be blocked from also reading CBS even with override.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'not_eligible', $error->error_code() );
			self::assertStringContainsString( 'both conduct and read', $error->getMessage() );
		}

		// Restoring a saved snapshot that pairs Spiritual Gems and CBS conductor is also refused.
		$saved_gems = $this->snapshotAssignment( 'saved-gems', 'part-july-gems', 'participant-one', 'speaker' );
		$saved_gems['same_week_conflict_override'] = 1;
		$saved_cbs  = $this->snapshotAssignment( 'saved-cbs', 'part-july-cbs', 'participant-one', 'conductor' );
		$this->seedRevision( 'revision-prohibited-cbs', array( $saved_gems, $saved_cbs ), '2026-07-25 10:00:00', 2 );
		try {
			Schedule::restore_month_revision(
				'revision-prohibited-cbs',
				array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
			);
			self::fail( 'Expected snapshot restore with Spiritual Gems + CBS to fail validation.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
			self::assertStringContainsString( 'JULY 6-12', $error->getMessage() );
			self::assertStringContainsString( 'Spiritual Gems', $error->getMessage() );
		}
	}

	public function test_restoring_a_pre_0_1_211_override_pairing_names_the_week_person_and_both_duties(): void {
		// Before 0.1.211 the manual same-week override could pair a Treasures
		// talk with the CBS reading; that rule can no longer be overridden.
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$saved_talk = $this->snapshotAssignment( 'saved-talk', 'part-july-talk', 'participant-one', 'speaker' );
		$saved_read = $this->snapshotAssignment( 'saved-cbs-reader', 'part-july-cbs', 'participant-one', 'reader' );
		$saved_read['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-old-override', array( $saved_talk, $saved_read ), '2026-07-25 10:00:00', 2 );
		$before = $this->wpdb->assignments;

		try {
			Schedule::restore_month_revision(
				'revision-old-override',
				array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] )
			);
			self::fail( 'Expected the old override pairing to stop the restore.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
			self::assertSame(
				'This version can’t be restored. In the week of JULY 6-12, Alpha One has both the Congregation Bible Study reading and the Treasures talk, which is no longer allowed. Change one of them in the schedule first.',
				$error->getMessage()
			);
		}
		self::assertSame( $before, $this->wpdb->assignments, 'A refused restore changes nothing.' );
	}

	public function test_chairman_is_a_normal_what_would_you_say_candidate_without_an_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-what-would-you-say', 'week-july', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$this->wpdb->parts[] = $this->part( 'part-july-extra-talk', 'week-july', 7, 'Extra Talk', 'talk', 'treasures' );
		$this->wpdb->participants[2]['is_elder']                        = 1;
		$this->wpdb->participants[2]['is_ministerial_servant']          = 0;
		$this->wpdb->participants[2]['is_approved_what_would_you_say'] = 1;
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-chairman',
			'part-july-chairman',
			'participant-three',
			'chairman',
			self::USER_ID
		);

		$normal   = array_column( Schedule::eligible_candidates( 'part-july-what-would-you-say', 'speaker' ), null, 'id' );
		$expanded = array_column( Schedule::eligible_candidates( 'part-july-what-would-you-say', 'speaker', true ), null, 'id' );

		self::assertArrayHasKey( 'participant-three', $normal );
		self::assertFalse( $normal['participant-three']['sameWeekConflict'] );
		self::assertNull( $normal['participant-three']['sameWeekConflictToken'] );
		self::assertFalse( $expanded['participant-three']['sameWeekConflict'] );

		Schedule::create_assignment(
			array(
				'meetingPartId' => 'part-july-what-would-you-say',
				'participantId' => 'participant-three',
				'role'          => 'speaker',
			)
		);

		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 0, $by_part['part-july-what-would-you-say']['same_week_conflict_override'] );
		self::assertSame( 'schedule.assignment.create', $this->wpdb->audits[0]['action_name'] );
		self::assertNull( $this->wpdb->audits[0]['metadata'] );

		$normal_extra   = array_column( Schedule::eligible_candidates( 'part-july-extra-talk', 'speaker' ), null, 'id' );
		$expanded_extra = array_column( Schedule::eligible_candidates( 'part-july-extra-talk', 'speaker', true ), null, 'id' );
		self::assertArrayNotHasKey( 'participant-three', $normal_extra );
		self::assertTrue( $expanded_extra['participant-three']['sameWeekConflict'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $expanded_extra['participant-three']['sameWeekConflictToken'] );
	}

	public function test_what_would_you_say_speaker_can_become_chairman_without_an_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[] = $this->part( 'part-july-what-would-you-say', 'week-july', 6, 'What Would You Say?', 'whatWouldYouSay', 'ministry' );
		$this->wpdb->participants[2]['is_elder']                        = 1;
		$this->wpdb->participants[2]['is_ministerial_servant']          = 0;
		$this->wpdb->participants[2]['is_approved_what_would_you_say'] = 1;
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-what-would-you-say',
			'part-july-what-would-you-say',
			'participant-three',
			'speaker',
			self::USER_ID
		);

		$normal   = array_column( Schedule::eligible_candidates( 'part-july-chairman', 'chairman' ), null, 'id' );
		$expanded = array_column( Schedule::eligible_candidates( 'part-july-chairman', 'chairman', true ), null, 'id' );

		self::assertArrayHasKey( 'participant-three', $normal );
		self::assertFalse( $normal['participant-three']['sameWeekConflict'] );
		self::assertNull( $normal['participant-three']['sameWeekConflictToken'] );
		self::assertFalse( $expanded['participant-three']['sameWeekConflict'] );

		Schedule::create_assignment(
			array(
				'meetingPartId' => 'part-july-chairman',
				'participantId' => 'participant-three',
				'role'          => 'chairman',
			)
		);

		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 0, $by_part['part-july-chairman']['same_week_conflict_override'] );
		self::assertSame( 0, $by_part['part-july-what-would-you-say']['same_week_conflict_override'] );
		self::assertSame( 'schedule.assignment.create', $this->wpdb->audits[0]['action_name'] );
		self::assertNull( $this->wpdb->audits[0]['metadata'] );
	}

	public function test_forced_create_requires_reviewed_token_and_persists_audited_override(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$forced              = Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true );
		$candidate           = array_column( $forced, null, 'id' )['participant-one'];

		try {
			Schedule::create_assignment(
				array(
					'meetingPartId' => 'part-july-cbs',
					'participantId' => 'participant-one',
					'role'          => 'conductor',
				)
			);
			self::fail( 'Expected the normal assignment path to reject a same-week conflict.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'not_eligible', $error->error_code() );
		}

		try {
			Schedule::create_assignment(
				array(
					'meetingPartId'        => 'part-july-cbs',
					'participantId'        => 'participant-one',
					'role'                 => 'conductor',
					'allowSameWeekConflict' => true,
				)
			);
			self::fail( 'Expected the forced path to require the reviewed state token.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'sameWeekConflictToken is required.', $error->getMessage() );
		}

		$result = Schedule::create_assignment(
			array(
				'meetingPartId'         => 'part-july-cbs',
				'participantId'         => 'participant-one',
				'role'                  => 'conductor',
				'allowSameWeekConflict' => true,
				'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
			)
		);

		self::assertSame( 'participant-one', $result['participantId'] );
		$byPart = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 1, $byPart['part-july-cbs']['same_week_conflict_override'] );
		self::assertSame( 'schedule.assignment.create', $this->wpdb->audits[0]['action_name'] );
		self::assertSame( '{"same_week_conflict_override":true}', $this->wpdb->audits[0]['metadata'] );
	}

	public function test_forced_replacement_persists_the_override_for_the_selected_slot(): void {
		$this->wpdb->parts[]       = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-cbs',
			'part-july-cbs',
			'participant-three',
			'conductor',
			self::USER_ID
		);
		$forced                    = Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true );
		$candidate                 = array_column( $forced, null, 'id' )['participant-one'];

		$result = Schedule::update_assignment(
			'assignment-july-cbs',
			array(
				'participantId'         => 'participant-one',
				'allowSameWeekConflict' => true,
				'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
			)
		);

		self::assertSame( 'participant-one', $result['participantId'] );
		$assignment = array_column( $this->wpdb->assignments, null, 'id' )['assignment-july-cbs'];
		self::assertSame( 1, $assignment['same_week_conflict_override'] );
		self::assertNotNull( $assignment['updated_at'] );
		self::assertSame( 'schedule.assignment.update', $this->wpdb->audits[0]['action_name'] );
		self::assertSame( '{"same_week_conflict_override":true}', $this->wpdb->audits[0]['metadata'] );
	}

	public function test_forced_assignment_rejects_a_stale_same_week_conflict_token(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$forced              = Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true );
		$candidate           = array_column( $forced, null, 'id' )['participant-one'];

		$this->wpdb->parts[]       = $this->part( 'part-july-local-needs', 'week-july', 11, 'Local Needs', 'localNeeds', 'living' );
		$this->wpdb->assignments[] = $this->liveAssignment(
			'assignment-july-local-needs',
			'part-july-local-needs',
			'participant-one',
			'speaker',
			self::USER_ID
		);
		$beforeAssignments = $this->wpdb->assignments;

		try {
			Schedule::create_assignment(
				array(
					'meetingPartId'         => 'part-july-cbs',
					'participantId'         => 'participant-one',
					'role'                  => 'conductor',
					'allowSameWeekConflict' => true,
					'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
				)
			);
			self::fail( 'Expected changed same-week details to require a fresh review.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'same_week_conflict_changed', $error->error_code() );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_forced_assignment_rolls_back_when_mandatory_audit_fails(): void {
		$this->wpdb->parts[] = $this->part( 'part-july-cbs', 'week-july', 12, 'Congregation Bible Study', 'cbs', 'living' );
		$forced              = Schedule::eligible_candidates( 'part-july-cbs', 'conductor', true );
		$candidate           = array_column( $forced, null, 'id' )['participant-one'];
		$beforeAssignments   = $this->wpdb->assignments;
		$beforeParticipants  = $this->wpdb->participants;
		$this->wpdb->failAuditInsert = true;

		try {
			Schedule::create_assignment(
				array(
					'meetingPartId'         => 'part-july-cbs',
					'participantId'         => 'participant-one',
					'role'                  => 'conductor',
					'allowSameWeekConflict' => true,
					'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
				)
			);
			self::fail( 'Expected the forced assignment to require its audit record.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'audit', strtolower( $error->getMessage() ) );
		}

		self::assertSame( $beforeAssignments, $this->wpdb->assignments );
		self::assertSame( $beforeParticipants, $this->wpdb->participants );
		self::assertCount( 0, $this->wpdb->audits );
	}

	public function test_successful_month_autofill_saves_the_pre_fill_revision(): void {
		$this->wpdb->parts       = array_values(
			array_filter(
				$this->wpdb->parts,
				static fn( array $row ): bool => in_array( $row['id'], array( 'part-july-reading', 'part-august-reading' ), true )
			)
		);
		$this->wpdb->assignments = array();
		$expectedToken           = $this->stateHashes( 7, 2026 )['stateToken'];

		$result = Schedule::auto_assign_month(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $expectedToken,
			)
		);

		self::assertSame( 1, $result['assigned'] );
		self::assertSame( self::GENERATED_UUID, $result['revisionId'] );
		self::assertCount( 1, $this->assignmentsForMonth( 7, 2026 ) );
		$monthRevisions = $this->monthRevisions( 7, 2026 );
		$weekRevisions  = $this->weekRevisions( 'week-july' );
		self::assertCount( 1, $monthRevisions );
		self::assertCount( 1, $weekRevisions );
		self::assertSame( 'before_auto_fill', $monthRevisions[0]['action'] );
		self::assertSame( 'before_auto_fill', $weekRevisions[0]['action'] );
		self::assertSame( 0, $monthRevisions[0]['assignment_count'] );
		self::assertSame( 0, $weekRevisions[0]['assignment_count'] );
		self::assertContains( 'schedule.month.auto_assign', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_month_autofill_locks_every_unassigned_candidate_before_nested_week_fill(): void {
		$this->wpdb->parts       = array_values(
			array_filter(
				$this->wpdb->parts,
				static fn( array $row ): bool => 'part-july-reading' === $row['id']
			)
		);
		$this->wpdb->assignments = array();
		$inactive                = $this->participant( 'participant-inactive', 'Inactive', 'Person' );
		$inactive['active']      = 0;
		$inactive['recommendation_percentage'] = 0;
		$this->wpdb->participants[]             = $inactive;
		$expectedToken           = $this->stateHashes( 7, 2026 )['stateToken'];

		Schedule::auto_assign_month(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $expectedToken,
			)
		);

		$groupLock       = null;
		$poolRead        = null;
		$monthWeekLock   = null;
		$participantLock = null;
		$nestedWeekLock  = null;
		foreach ( $this->wpdb->queries as $index => $query ) {
			if (
				null === $groupLock
				&& str_contains( $query, 'WHERE id = %d AND active = 1' )
				&& str_contains( $query, 'FOR UPDATE' )
			) {
				$groupLock = $index;
			}
			if (
				null === $poolRead
				&& str_contains( $query, 'SELECT id FROM %i WHERE group_id IN (' )
				&& ! str_contains( $query, 'FOR UPDATE' )
			) {
				$poolRead = $index;
			}
			if (
				null === $monthWeekLock
				&& str_contains( $query, 'WHERE year BETWEEN %d AND %d' )
				&& str_contains( $query, 'FOR UPDATE' )
			) {
				$monthWeekLock = $index;
			}
			if (
				null === $participantLock
				&& str_contains( $query, 'WHERE id IN (%s,%s,%s,%s)' )
				&& str_contains( $query, 'ORDER BY BINARY id FOR UPDATE' )
			) {
				$participantLock = $index;
			}
			if (
				null === $nestedWeekLock
				&& str_contains( $query, 'SELECT * FROM %i WHERE id = %s FOR UPDATE' )
			) {
				$nestedWeekLock = $index;
			}
		}

		self::assertNotNull( $groupLock );
		self::assertNotNull( $poolRead );
		self::assertNotNull( $monthWeekLock );
		self::assertNotNull( $participantLock, 'Every scoped participant, including active unassigned candidates and currently inactive people, must be included in the outer lock.' );
		self::assertNotNull( $nestedWeekLock );
		self::assertTrue( $groupLock < $poolRead, 'Group rows must lock before the participant pool is collected.' );
		self::assertTrue( $poolRead < $monthWeekLock, 'The frozen participant pool must be collected before month schedule rows are locked.' );
		self::assertTrue( $monthWeekLock < $participantLock, 'Month schedule rows must lock before the sorted participant union.' );
		self::assertTrue( $participantLock < $nestedWeekLock, 'The complete candidate pool must lock before nested weekly auto-fill.' );
	}

	public function test_autofill_bulk_conflict_queries_are_constant_and_follow_participant_lock_order(): void {
		$this->wpdb->parts       = array_values(
			array_filter(
				$this->wpdb->parts,
				static fn( array $row ): bool => 'part-july-reading' === $row['id']
			)
		);
		$this->wpdb->assignments = array();
		for ( $index = 1; $index <= 25; ++$index ) {
			$this->wpdb->participants[] = $this->participant(
				sprintf( 'participant-bulk-%02d', $index ),
				'Bulk',
				(string) $index
			);
		}
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		Schedule::auto_assign_month(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $expectedToken,
			)
		);

		$assignmentLocks = array();
		$supportLocks    = array();
		foreach ( $this->wpdb->queries as $queryIndex => $query ) {
			if (
				str_contains( $query, 'SELECT a.id,a.participant_id,a.role,a.classroom,p.part_type,p.meeting_week_id' )
				&& str_contains( $query, 'a.participant_id IN (' )
				&& str_contains( $query, 'ORDER BY BINARY a.id' )
				&& str_contains( $query, 'FOR UPDATE' )
			) {
				$assignmentLocks[] = $queryIndex;
			}
			if (
				str_contains( $query, 'SELECT id,participant_id,role FROM %i' )
				&& str_contains( $query, 'participant_id IN (' )
				&& str_contains( $query, 'ORDER BY BINARY id' )
				&& str_contains( $query, 'FOR UPDATE' )
			) {
				$supportLocks[] = $queryIndex;
			}
		}

		self::assertCount( 1, $assignmentLocks, 'Candidate assignment conflicts must use one bulk current read per week, regardless of pool size.' );
		self::assertCount( 1, $supportLocks, 'Candidate support conflicts must use one bulk current read per week, regardless of pool size.' );
		$assignmentLock = $assignmentLocks[0];
		$supportLock    = $supportLocks[0];
		$participantLocksBeforeBulk = array_filter(
			array_keys( $this->wpdb->queries ),
			fn( int $queryIndex ): bool =>
				$queryIndex < $assignmentLock
				&& str_contains( $this->wpdb->queries[ $queryIndex ], 'SELECT * FROM %i WHERE id = %s FOR UPDATE' )
		);
		self::assertNotEmpty( $participantLocksBeforeBulk );
		self::assertLessThan( $assignmentLock, max( $participantLocksBeforeBulk ) );
		self::assertLessThan( $supportLock, $assignmentLock );
		self::assertGreaterThanOrEqual( 29, substr_count( $this->wpdb->queries[ $assignmentLock ], '%s' ) );
		self::assertSame(
			0,
			count(
				array_filter(
					$this->wpdb->queries,
					static fn( string $query ): bool =>
						str_contains( $query, 'p.meeting_week_id IN (' )
						&& str_contains( $query, 'a.participant_id = %s' )
				)
			),
			'Auto-fill must not reintroduce a per-candidate assignment-conflict query.'
		);
		self::assertSame(
			0,
			count(
				array_filter(
					$this->wpdb->queries,
					static fn( string $query ): bool =>
						str_contains( $query, 'WHERE meeting_week_id = %s AND participant_id = %s' )
				)
			),
			'Auto-fill must not reintroduce a per-candidate support-conflict query.'
		);
	}

	public function test_reset_prunes_revision_history_to_thirty_versions(): void {
		for ( $index = 1; $index <= 31; ++$index ) {
			$this->seedRevision(
				sprintf( 'revision-%02d', $index ),
				array(),
				sprintf( '2025-01-%02d 00:00:00', $index )
			);
		}
		foreach ( $this->wpdb->revisions as &$revision ) {
			if ( 'revision-31' === $revision['id'] ) {
				$revision['restored_from_revision_id'] = 'revision-01';
			}
		}
		unset( $revision );
		$expectedToken = $this->stateHashes( 7, 2026 )['stateToken'];

		Schedule::reset_month_assignments(
			array(
				'month'         => 7,
				'year'          => 2026,
				'expectedToken' => $expectedToken,
			)
		);

		$monthRevisions = $this->monthRevisions( 7, 2026 );
		self::assertCount( 30, $monthRevisions );
		self::assertCount( 1, $this->weekRevisions( 'week-july' ) );
		self::assertContains( self::GENERATED_UUID, array_column( $monthRevisions, 'id' ) );
		self::assertNotContains( 'revision-01', array_column( $monthRevisions, 'id' ) );
		self::assertNotContains( 'revision-02', array_column( $monthRevisions, 'id' ) );
		self::assertContains( 'revision-31', array_column( $monthRevisions, 'id' ) );
		self::assertNull( $this->revisionById( 'revision-31' )['restored_from_revision_id'] );
	}

	public function test_revision_pruning_does_not_delete_versions_owned_by_a_deactivated_group(): void {
		$inaccessible = $this->snapshotAssignment( 'saved-inactive-owner', 'part-july-reading', 'participant-one', 'student' );
		$inaccessible['group_id'] = 2;
		for ( $index = 1; $index <= 31; ++$index ) {
			$this->seedRevision(
				sprintf( 'revision-%02d', $index ),
				$index <= 2 ? array( $inaccessible ) : array(),
				sprintf( '2025-01-%02d 00:00:00', $index ),
				3
			);
		}
		$before_assignments          = $this->wpdb->assignments;
		$before_revisions            = $this->wpdb->revisions;
		$before_revision_assignments = $this->wpdb->revisionAssignments;
		$expected_token              = $this->stateHashes( 7, 2026 )['stateToken'];

		try {
			Schedule::reset_month_assignments(
				array(
					'month'         => 7,
					'year'          => 2026,
					'expectedToken' => $expected_token,
				)
			);
			self::fail( 'Expected revision pruning to reject an inaccessible historical owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before_assignments, $this->wpdb->assignments );
		self::assertSame( $before_revisions, $this->wpdb->revisions );
		self::assertSame( $before_revision_assignments, $this->wpdb->revisionAssignments );
		self::assertSame( array(), $this->wpdb->audits );
	}

	public function test_revision_metadata_hides_preexisting_dangling_restore_lineage(): void {
		$this->seedRevision( 'revision-dangling', array() );
		$this->wpdb->revisions[0]['restored_from_revision_id'] = 'missing-revision';

		$metadata = Schedule::month_revisions( 7, 2026 );

		self::assertNull( $metadata['revisions'][0]['restoredFromRevisionId'] );
	}

	/** An app from before auxiliary classrooms sends no classroom and asks about the main hall. */
	public function test_mobile_candidates_without_a_classroom_are_the_main_halls(): void {
		$without = Mobile::candidates( 'part-july-reading', 'student' );

		self::assertSame( array( 'participant-three' ), array_column( $without, 'id' ) );
		self::assertSame( $without, Mobile::candidates( 'part-july-reading', 'student', false, 'main' ) );

		// In the other classroom the slot is still empty.
		$this->wpdb->classroomCount = 2;
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-july-aux', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		$this->wpdb->participants[] = $this->participant( 'participant-four', 'Delta', 'Four' );
		self::assertSame( array( 'participant-four' ), array_column( Mobile::candidates( 'part-july-reading', 'student' ), 'id' ) );
	}

	/**
	 * A save without a classroom means the main hall, whatever row the older
	 * app believed it was changing.
	 */
	public function test_mobile_save_without_a_classroom_never_touches_an_auxiliary_slot(): void {
		$this->wpdb->classroomCount = 2;
		$auxiliary                  = $this->liveAssignment( 'assignment-july-aux', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		$this->wpdb->assignments[]  = $auxiliary;
		$this->wpdb->participants[] = $this->participant( 'participant-four', 'Delta', 'Four' );
		$before                     = $this->wpdb->assignments;
		$slot                       = array(
			'meetingPartId'         => 'part-july-reading',
			'role'                  => 'student',
			'expectedAssignmentId'  => 'assignment-july-aux',
			'expectedParticipantId' => 'participant-three',
		);

		foreach ( array( 'participant-four', null ) as $participant_id ) {
			try {
				Mobile::swap( $slot + array( 'participantId' => $participant_id ) );
				self::fail( 'A save without a classroom changed the auxiliary classroom.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'stale_assignment', $error->error_code() );
			}
			self::assertSame( $before, $this->wpdb->assignments );
		}

		$saved = Mobile::swap(
			array(
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
				'participantId'         => 'participant-four',
			) + $slot
		);
		self::assertSame( 'main', $saved['classroom'] );
		$rows = array_column( $this->wpdb->assignments, null, 'id' );
		self::assertSame( $auxiliary, $rows['assignment-july-aux'] );
		self::assertSame( 'participant-four', $rows['assignment-july-manual']['participant_id'] );

		// The same save with the classroom changes that classroom only.
		$saved = Mobile::swap( $slot + array( 'participantId' => 'participant-one', 'classroom' => 'aux_1' ) );
		self::assertSame( 'aux_1', $saved['classroom'] );
		$rows = array_column( $this->wpdb->assignments, null, 'id' );
		self::assertSame( 'participant-one', $rows['assignment-july-aux']['participant_id'] );
		self::assertSame( 'participant-four', $rows['assignment-july-manual']['participant_id'] );
	}

	/**
	 * One person may have two student parts in a week when the overseer has
	 * reviewed it, but not in two classrooms that meet at the same time.
	 */
	public function test_a_second_student_part_is_blocked_only_in_another_classroom(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-conversation', 'week-july', 6, 'Starting a Conversation', 'conversation', 'ministry' );

		$same_room = array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', true, 'main' ), null, 'id' );
		self::assertArrayHasKey( 'participant-one', $same_room, 'The Bible reader is offered with his conflict shown.' );
		self::assertTrue( $same_room['participant-one']['sameWeekConflict'] );
		self::assertArrayNotHasKey( 'participant-one', array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', false, 'main' ), null, 'id' ) );
		$other_room = array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', true, 'aux_1' ), null, 'id' );
		self::assertArrayNotHasKey( 'participant-one', $other_room );
		self::assertArrayHasKey( 'participant-two', $other_room );

		$request = array(
			'meetingPartId'         => 'part-july-conversation',
			'participantId'         => 'participant-one',
			'role'                  => 'student',
			'allowSameWeekConflict' => true,
			'sameWeekConflictToken' => $same_room['participant-one']['sameWeekConflictToken'],
		);
		$this->assertSecondClassroomRefused( static fn(): array => Schedule::create_assignment( $request + array( 'classroom' => 'aux_1' ) ) );

		// It is the same the other way round.
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-july-aux', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		self::assertArrayNotHasKey( 'participant-three', array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', true, 'main' ), null, 'id' ) );
		self::assertArrayHasKey( 'participant-three', array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', true, 'aux_1' ), null, 'id' ) );

		$created = Schedule::create_assignment( $request );
		self::assertSame( 'main', $created['classroom'] );
		self::assertSame( 1, array_column( $this->wpdb->assignments, null, 'id' )[ $created['id'] ]['same_week_conflict_override'] );
	}

	/**
	 * A ministry talk has a speaker, not a student, but it runs in every classroom
	 * at the same time like the other student parts.
	 */
	public function test_a_student_talk_is_blocked_only_in_another_classroom(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-student-talk', 'week-july', 6, 'Talk', 'talk', 'ministry' );
		$offered                    = static fn( string $part_id, string $role, string $classroom ): array => array_column( Schedule::eligible_candidates( $part_id, $role, true, $classroom ), null, 'id' );

		// The Bible reader in the main hall may take the talk there after a review.
		$same_room = $offered( 'part-july-student-talk', 'speaker', 'main' );
		self::assertTrue( $same_room['participant-one']['sameWeekConflict'] );
		self::assertArrayNotHasKey( 'participant-one', $offered( 'part-july-student-talk', 'speaker', 'aux_1' ) );
		self::assertArrayHasKey( 'participant-two', $offered( 'part-july-student-talk', 'speaker', 'aux_1' ) );

		$request = array(
			'meetingPartId'         => 'part-july-student-talk',
			'participantId'         => 'participant-one',
			'role'                  => 'speaker',
			'allowSameWeekConflict' => true,
			'sameWeekConflictToken' => $same_room['participant-one']['sameWeekConflictToken'],
		);
		$this->assertSecondClassroomRefused( static fn(): array => Schedule::create_assignment( $request + array( 'classroom' => 'aux_1' ) ) );
		self::assertSame( 'main', Schedule::create_assignment( $request )['classroom'] );

		// The same talk, or the Bible reading, in the other classroom as well.
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-talk-aux', 'part-july-student-talk', 'participant-three', 'speaker', self::USER_ID, 'aux_1' );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-reading-aux', 'part-july-reading', 'participant-two', 'student', self::USER_ID, 'aux_1' );
		self::assertArrayNotHasKey( 'participant-three', $offered( 'part-july-student-talk', 'speaker', 'main' ) );
		self::assertArrayNotHasKey( 'participant-three', $offered( 'part-july-reading', 'student', 'main' ) );
		$in_aux = $offered( 'part-july-reading', 'student', 'aux_1' );
		self::assertTrue( $in_aux['participant-three']['sameWeekConflict'] );

		// Replacing by a swap follows the same rule.
		$swap = array(
			'participantId'         => 'participant-three',
			'allowSameWeekConflict' => true,
			'sameWeekConflictToken' => $in_aux['participant-three']['sameWeekConflictToken'],
		);
		$this->assertSecondClassroomRefused( static fn(): array => Schedule::update_assignment( 'assignment-july-manual', $swap ) );
		self::assertSame( 'participant-three', Schedule::update_assignment( 'assignment-reading-aux', $swap )['participantId'] );
	}

	/**
	 * A counselor sits in his classroom, and the chairman in the main hall, for
	 * all student parts.
	 */
	public function test_a_counselor_or_chairman_has_no_student_part_in_another_classroom(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[]        = $this->part( 'part-july-student-talk', 'week-july', 6, 'Talk', 'talk', 'ministry' );
		foreach ( $this->wpdb->participants as $index => $participant ) {
			$this->wpdb->participants[ $index ] = array(
				'is_elder'              => 1,
				'is_approved_counselor' => 1,
			) + $participant;
		}
		$offered = static fn( string $part_id, string $role, string $classroom ): array => array_column( Schedule::eligible_candidates( $part_id, $role, true, $classroom ), null, 'id' );

		// Participant one reads the Bible in the main hall.
		self::assertArrayNotHasKey( 'participant-one', $offered( 'part-july-chairman', 'counselor', 'aux_1' ) );
		self::assertTrue( $offered( 'part-july-chairman', 'chairman', 'main' )['participant-one']['sameWeekConflict'] );

		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-two', 'counselor', self::USER_ID, 'aux_1' );
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-chairman', 'part-july-chairman', 'participant-three', 'chairman', self::USER_ID );
		foreach ( array( 'participant-two' => 'aux_1', 'participant-three' => 'main' ) as $participant_id => $own_room ) {
			$other_room = 'main' === $own_room ? 'aux_1' : 'main';
			$same_room  = $offered( 'part-july-student-talk', 'speaker', $own_room );
			self::assertTrue( $same_room[ $participant_id ]['sameWeekConflict'], 'In his own classroom he is offered with his conflict shown.' );
			self::assertArrayNotHasKey( $participant_id, $offered( 'part-july-student-talk', 'speaker', $other_room ) );
			$this->assertSecondClassroomRefused(
				static fn(): array => Schedule::create_assignment(
					array(
						'meetingPartId'         => 'part-july-student-talk',
						'participantId'         => $participant_id,
						'role'                  => 'speaker',
						'classroom'             => $other_room,
						'allowSameWeekConflict' => true,
						'sameWeekConflictToken' => $same_room[ $participant_id ]['sameWeekConflictToken'],
					)
				)
			);
		}
	}

	/**
	 * The Treasures parts, Living as Christians and the Congregation Bible Study
	 * are in the main hall before or after the student parts. A counselor is there
	 * then, so he is offered with a warning, exactly as the chairman is.
	 */
	public function test_a_counselor_may_have_a_part_outside_the_student_parts_after_a_review(): void {
		$this->wpdb->classroomCount = 2;
		$this->seedCounselorWeek();
		$offered = static fn( string $part_id, string $role, bool $with_conflicts, string $classroom = 'main' ): array => array_column( Schedule::eligible_candidates( $part_id, $role, $with_conflicts, $classroom ), null, 'id' );
		$posts   = array(
			$this->liveAssignment( 'assignment-chairman', 'part-july-chairman', 'participant-three', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-one', 'counselor', self::USER_ID, 'aux_1' ),
		);
		foreach (
			array(
				array( 'part-july-talk', 'speaker' ),
				array( 'part-july-gems', 'speaker' ),
				array( 'part-july-living', 'speaker' ),
				array( 'part-july-cbs', 'conductor' ),
				array( 'part-july-cbs', 'reader' ),
			) as list( $part_id, $role )
		) {
			foreach ( array( 'participant-one', 'participant-three' ) as $participant_id ) {
				$this->wpdb->assignments = $posts;
				$message                 = "$participant_id as $role of $part_id";
				self::assertArrayNotHasKey( $participant_id, $offered( $part_id, $role, false ), $message );
				$candidate = $offered( $part_id, $role, true )[ $participant_id ] ?? null;
				self::assertIsArray( $candidate, $message );
				self::assertTrue( $candidate['sameWeekConflict'], $message );

				$slot = array(
					'meetingPartId' => $part_id,
					'participantId' => $participant_id,
					'role'          => $role,
				);
				try {
					Schedule::create_assignment( $slot );
					self::fail( 'The conflict was saved without a review.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 409, $error->status(), $message );
				}
				self::assertSame( $posts, $this->wpdb->assignments );

				$saved = Schedule::create_assignment(
					$slot + array(
						'allowSameWeekConflict' => true,
						'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
					)
				);
				self::assertSame( 1, array_column( $this->wpdb->assignments, null, 'id' )[ $saved['id'] ]['same_week_conflict_override'], $message );
			}
		}

		// The other way round, and by a swap from a phone.
		$this->wpdb->assignments   = $posts;
		$this->wpdb->assignments[] = $this->liveAssignment( 'assignment-cbs', 'part-july-cbs', 'participant-two', 'conductor', self::USER_ID );
		$candidate                 = array_column( Mobile::candidates( 'part-july-chairman', 'counselor', true, 'aux_1' ), null, 'id' )['participant-two'];
		self::assertTrue( $candidate['sameWeekConflict'] );
		$receipt = null;
		$saved   = Mobile::swap(
			array(
				'meetingPartId'         => 'part-july-chairman',
				'role'                  => 'counselor',
				'classroom'             => 'aux_1',
				'participantId'         => 'participant-two',
				'expectedAssignmentId'  => 'assignment-counselor',
				'expectedParticipantId' => 'participant-one',
				'allowSameWeekConflict' => true,
				'sameWeekConflictToken' => $candidate['sameWeekConflictToken'],
			),
			$receipt
		);
		self::assertSame( 'participant-two', array_column( $this->wpdb->assignments, null, 'id' )[ $saved['id'] ]['participant_id'] );

		// A version that holds the reviewed pair comes back whole.
		$pair = $this->assignmentsForWeek( 'week-july' );
		$this->seedRevision( 'revision-reviewed-pair', $pair, '2026-07-25 10:00:00', 4 );
		$this->wpdb->assignments = array();
		$result = Schedule::restore_month_revision( 'revision-reviewed-pair', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
		self::assertSame( 3, $result['restored'] );
	}

	/** Nobody can overrule these: the brother would be in two rooms during the student parts. */
	public function test_a_counselor_is_never_the_chairman_or_a_second_counselor(): void {
		$this->wpdb->classroomCount = 3;
		$this->seedCounselorWeek();
		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-chairman', 'part-july-chairman', 'participant-three', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-one', 'counselor', self::USER_ID, 'aux_1' ),
		);
		$before                  = $this->wpdb->assignments;
		$week                    = array_column( $this->wpdb->weeks, null, 'id' )['week-july'];
		$part                    = array_column( $this->wpdb->parts, null, 'id' )['part-july-chairman'];
		$history                 = ( new ReflectionMethod( Schedule::class, 'assignment_history' ) )->invoke( null, $week );
		$token                   = new ReflectionMethod( Schedule::class, 'same_week_conflict_token' );
		foreach (
			array(
				array( 'participant-one', 'counselor', 'aux_2', null ),
				array( 'participant-three', 'counselor', 'aux_2', null ),
				array( 'participant-one', 'chairman', 'main', 'assignment-chairman' ),
			) as list( $participant_id, $role, $classroom, $replaced )
		) {
			self::assertArrayNotHasKey( $participant_id, array_column( Schedule::eligible_candidates( 'part-july-chairman', $role, true, $classroom ), null, 'id' ) );
			$accepted = array(
				'participantId'         => $participant_id,
				'allowSameWeekConflict' => true,
				'sameWeekConflictToken' => $token->invoke( null, $history, array( 'id' => $participant_id ), $part, $role ),
			);
			try {
				if ( null !== $replaced ) {
					Schedule::update_assignment( $replaced, $accepted );
				} else {
					Schedule::create_assignment(
						$accepted + array(
							'meetingPartId' => 'part-july-chairman',
							'role'          => $role,
							'classroom'     => $classroom,
						)
					);
				}
				self::fail( "$participant_id was also made $role in $classroom." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'not_eligible', $error->error_code() );
				self::assertSame( 'An Auxiliary Classroom Counselor cannot also be the chairman or the counselor of another classroom in the same week.', $error->getMessage() );
			}
			self::assertSame( $before, $this->wpdb->assignments );
		}
	}

	/** A week with a part of every kind, and brothers who may have all of them. */
	private function seedCounselorWeek(): void {
		$this->wpdb->parts[]     = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->parts[]     = $this->part( 'part-july-gems', 'week-july', 2, 'Spiritual Gems', 'gems', 'treasures' );
		$this->wpdb->parts[]     = $this->part( 'part-july-living', 'week-july', 8, 'A Living Part', 'discussion', 'living' );
		$this->wpdb->parts[]     = $this->part( 'part-july-cbs', 'week-july', 9, 'Congregation Bible Study', 'cbs', 'living' );
		$this->wpdb->assignments = array();
		foreach ( $this->wpdb->participants as $index => $participant ) {
			$this->wpdb->participants[ $index ] = array(
				'is_elder'              => 1,
				'is_approved_counselor' => 1,
			) + $participant;
		}
	}

	/** Auto-fill leaves a slot empty rather than use one brother in two classrooms. */
	public function test_autofill_never_uses_one_brother_in_two_classrooms(): void {
		$this->wpdb->classroomCount = 2;
		$brother                    = array( 'is_elder' => 1, 'is_approved_chairman' => 0 ) + $this->participant( 'participant-only', 'Only', 'Brother' );
		$this->wpdb->weeks          = array( $this->week( 'week-current', 'JULY 13-19', 'JEREMIAH 16-17', 7, 2026 ) );
		$this->wpdb->parts          = array(
			$this->part( 'part-chairman', 'week-current', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-student-talk', 'week-current', 6, 'Talk', 'talk', 'ministry' ),
		);
		$this->wpdb->participants   = array( $brother );
		$this->wpdb->assignments    = array();

		self::assertSame( 1, Schedule::auto_assign( 'week-current' )['assigned'] );
		self::assertSame( array( 'main' ), array_column( $this->wpdb->assignments, 'classroom' ) );

		// The counselor of the auxiliary classroom gets no student part at all.
		$this->wpdb->participants = array( array( 'is_approved_counselor' => 1 ) + $brother );
		$this->wpdb->assignments  = array();
		self::assertSame( 1, Schedule::auto_assign( 'week-current' )['assigned'] );
		self::assertSame( array( 'counselor' ), array_column( $this->wpdb->assignments, 'role' ) );

		// The Treasures talk needs a review, so auto-fill doesn't give it to him, nor to the chairman.
		$this->wpdb->parts[1] = $this->part( 'part-treasures-talk', 'week-current', 1, 'Talk', 'talk', 'treasures' );
		foreach ( array( 'counselor' => 'is_approved_counselor', 'chairman' => 'is_approved_chairman' ) as $role => $approval ) {
			$this->wpdb->participants = array( array( $approval => 1 ) + $brother );
			$this->wpdb->assignments  = array();
			self::assertSame( 1, Schedule::auto_assign( 'week-current' )['assigned'] );
			self::assertSame( array( $role ), array_column( $this->wpdb->assignments, 'role' ) );
		}
	}

	/**
	 * A restored version or an import can hold names in a classroom that is no
	 * longer used. The week still lists them, and each one can be cleared.
	 */
	public function test_names_in_a_classroom_beyond_the_setting_are_listed_and_can_be_cleared(): void {
		$this->wpdb->classroomCount = 1;
		$this->wpdb->parts[]        = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-july-aux', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-two', 'counselor', self::USER_ID, 'aux_2' );

		$week = Schedule::week( 'week-july' );
		self::assertSame( 1, $week['classroomCount'] );
		foreach (
			array(
				array( 'part-july-reading', 'student', 'aux_1', 'assignment-july-aux', 'participant-three' ),
				array( 'part-july-chairman', 'counselor', 'aux_2', 'assignment-counselor', 'participant-two' ),
			) as list( $part_id, $role, $classroom, $assignment_id, $participant_id )
		) {
			$listed = array_column( array_column( $week['parts'], null, 'id' )[ $part_id ]['assignments'], null, 'id' );
			self::assertSame( $classroom, $listed[ $assignment_id ]['classroom'] );

			$slot = array(
				'meetingPartId' => $part_id,
				'role'          => $role,
				'classroom'     => $classroom,
			);
			self::assertNull(
				Schedule::revisioned_set_assignment_slot(
					$slot + array(
						'participantId'         => null,
						'expectedAssignmentId'  => $assignment_id,
						'expectedParticipantId' => $participant_id,
					)
				)
			);
			self::assertNotContains( $assignment_id, array_column( $this->wpdb->assignments, 'id' ) );

			// Once cleared it cannot be filled again.
			try {
				Schedule::revisioned_set_assignment_slot( $slot + array( 'participantId' => $participant_id ) );
				self::fail( 'A classroom that is not used took a new assignment.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_classroom', $error->error_code() );
			}
		}
		self::assertContains( 'assignment-july-manual', array_column( $this->wpdb->assignments, 'id' ) );
	}

	/**
	 * Before auxiliary classrooms a Counselor part had a speaker in the main hall.
	 * That name stays on the schedule, can be cleared, and comes back with an undo
	 * or with an older version.
	 */
	public function test_the_speaker_of_an_old_counselor_part_can_be_cleared_and_restored(): void {
		foreach ( array( 1, 2 ) as $classroom_count ) {
			$this->seedBaseSchedule();
			$this->wpdb->revisions           = array();
			$this->wpdb->revisionAssignments = array();
			$this->wpdb->classroomCount      = $classroom_count;
			$this->wpdb->parts[]             = $this->part( 'part-july-counselor', 'week-july', 5, 'Counselor', 'counselor', 'treasures' );
			$this->wpdb->assignments[]       = $this->liveAssignment( 'assignment-old-counselor', 'part-july-counselor', 'participant-three', 'speaker', self::USER_ID );
			$this->seedRevision( 'revision-old-counselor', $this->assignmentsForWeek( 'week-july' ), '2026-07-25 10:00:00', 4 );

			$parts = array_column( Schedule::week( 'week-july' )['parts'], null, 'id' );
			self::assertSame( array( 'assignment-old-counselor' ), array_column( $parts['part-july-counselor']['assignments'], 'id' ) );

			$slot    = array(
				'meetingPartId' => 'part-july-counselor',
				'role'          => 'speaker',
			);
			$receipt = null;
			$clear   = $slot + array(
				'participantId'         => null,
				'expectedAssignmentId'  => 'assignment-old-counselor',
				'expectedParticipantId' => 'participant-three',
			);
			Mobile::swap( $clear, $receipt );
			self::assertNotContains( 'assignment-old-counselor', array_column( $this->wpdb->assignments, 'id' ) );

			// Nobody new is put there, and clearing an empty slot is still refused.
			foreach ( array( 'participant-three', null ) as $participant_id ) {
				try {
					Schedule::revisioned_set_assignment_slot( $slot + array( 'participantId' => $participant_id ) );
					self::fail( 'A slot that no longer exists was accepted.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 'That role is not valid for this meeting part.', $error->getMessage() );
				}
			}

			// Undo on the phone brings the name back.
			self::assertIsArray( $receipt );
			Schedule::restore_mobile_week_revision( 'week-july', (string) $receipt['revisionId'], array( 'expectedToken' => $receipt['stateToken'] ) );
			self::assertContains( 'assignment-old-counselor', array_column( $this->wpdb->assignments, 'id' ) );

			// The board clears it as well, and the older version of the month brings it back.
			self::assertNull( Schedule::revisioned_set_assignment_slot( $clear + array( 'classroom' => 'main' ) ) );
			self::assertNotContains( 'part-july-counselor', array_column( $this->wpdb->assignments, 'meeting_part_id' ) );
			$result = Schedule::restore_month_revision( 'revision-old-counselor', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
			self::assertSame( 3, $result['restored'] );
			self::assertSame( 'participant-three', array_column( $this->wpdb->assignments, 'participant_id', 'meeting_part_id' )['part-july-counselor'] );
		}
	}

	/**
	 * A version from when there were more classrooms would put people into rooms
	 * that no longer exist, and tell them so. It is refused, whoever asks for it.
	 */
	public function test_a_version_with_people_in_a_closed_classroom_is_refused(): void {
		$this->wpdb->notifications = array();
		$this->wpdb->parts[]       = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$aux_1                     = $this->snapshotAssignment( 'saved-aux-1', 'part-july-reading', 'participant-three', 'student', 'aux_1' );
		$aux_2                     = $this->snapshotAssignment( 'saved-aux-2', 'part-july-reading', 'participant-two', 'student', 'aux_2' );
		$this->seedRevision( 'revision-month', array( $aux_1, $aux_2 ), '2026-07-25 10:00:00', 4 );
		$this->seedRevision( 'revision-week', array( $aux_1 ), '2026-07-25 11:00:00', 4, 7, 2026, 'week-july' );
		$before     = $this->wpdb->assignments;
		$week_token = static fn(): array => array( 'expectedToken' => Schedule::week_revisions( 'week-july' )['stateToken'] );
		$restores   = array(
			'month' => array( fn(): array => Schedule::restore_month_revision( 'revision-month', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) ), 'Auxiliary classroom 2', 3 ),
			'week'  => array( static fn(): array => Schedule::restore_week_revision( 'week-july', 'revision-week', $week_token() ), 'Auxiliary classroom 1', 2 ),
			'phone' => array( static fn(): array => Schedule::restore_mobile_week_revision( 'week-july', 'revision-week', $week_token() ), 'Auxiliary classroom 1', 2 ),
		);
		foreach ( $restores as $where => list( $restore, $room, $needed ) ) {
			foreach ( range( 1, $needed - 1 ) as $classroom_count ) {
				$this->wpdb->classroomCount = $classroom_count;
				try {
					$restore();
					self::fail( "The $where restore put people into a closed classroom." );
				} catch ( Domain_Error $error ) {
					self::assertSame( 409, $error->status() );
					self::assertSame( 'revision_classroom_closed', $error->error_code() );
					self::assertStringContainsString( "it has people in $room, which is no longer used. First set “Midweek classrooms” to $needed under Settings & Privacy in WordPress", $error->getMessage() );
				}
				self::assertSame( $before, $this->wpdb->assignments );
				self::assertSame( array(), $this->wpdb->notifications );
			}
		}

		// With the classrooms back in use the same version is restored.
		$this->wpdb->classroomCount = 3;
		self::assertSame( 2, $restores['month'][0]()['restored'] );
		self::assertSame( array( 'aux_1', 'aux_2' ), array_values( array_filter( array_column( $this->wpdb->assignments, 'classroom' ), static fn( string $room ): bool => 'main' !== $room ) ) );
	}

	/** A name that is still in a closed classroom doesn't stop the undo of another change. */
	public function test_an_undo_keeps_a_name_that_is_still_in_a_closed_classroom(): void {
		$this->wpdb->classroomCount = 1;
		$this->wpdb->participants[] = $this->participant( 'participant-four', 'Delta', 'Four' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-july-aux', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		$receipt                    = null;
		Mobile::swap(
			array(
				'meetingPartId'         => 'part-july-reading',
				'participantId'         => 'participant-four',
				'role'                  => 'student',
				'expectedAssignmentId'  => 'assignment-july-manual',
				'expectedParticipantId' => 'participant-one',
			),
			$receipt
		);
		self::assertIsArray( $receipt );

		Schedule::restore_mobile_week_revision( 'week-july', (string) $receipt['revisionId'], array( 'expectedToken' => $receipt['stateToken'] ) );

		$rows = array_column( $this->wpdb->assignments, null, 'id' );
		self::assertSame( 'participant-one', $rows['assignment-july-manual']['participant_id'] );
		self::assertSame( 'aux_1', $rows['assignment-july-aux']['classroom'] );
	}

	public function test_replacing_a_student_is_blocked_only_across_classrooms(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-conversation', 'week-july', 6, 'Starting a Conversation', 'conversation', 'ministry' );
		$this->wpdb->participants[] = $this->participant( 'participant-four', 'Delta', 'Four' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-main', 'part-july-conversation', 'participant-three', 'student', self::USER_ID );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-aux', 'part-july-conversation', 'participant-four', 'student', self::USER_ID, 'aux_1' );
		$candidates                 = array_column( Schedule::eligible_candidates( 'part-july-conversation', 'student', true, 'main' ), null, 'id' );
		$request                    = array(
			'participantId'         => 'participant-one',
			'allowSameWeekConflict' => true,
			'sameWeekConflictToken' => $candidates['participant-one']['sameWeekConflictToken'],
		);

		$this->assertSecondClassroomRefused( static fn(): array => Schedule::update_assignment( 'assignment-aux', $request ) );
		$replaced = Schedule::update_assignment( 'assignment-main', $request );
		self::assertSame( 'participant-one', $replaced['participantId'] );
	}

	public function test_restore_keeps_two_student_parts_in_one_classroom_but_not_in_two(): void {
		$this->wpdb->classroomCount = 2;
		$this->wpdb->parts[]        = $this->part( 'part-july-conversation', 'week-july', 6, 'Starting a Conversation', 'conversation', 'ministry' );
		$this->wpdb->parts[]        = $this->part( 'part-july-second', 'week-july', 7, 'Starting a Conversation', 'conversation', 'ministry' );
		$first                      = $this->snapshotAssignment( 'saved-first', 'part-july-conversation', 'participant-one', 'student' );

		// The two parts are alike, so only the classroom tells them apart.
		$auxiliary                                = $this->snapshotAssignment( 'saved-second', 'part-july-second', 'participant-one', 'student', 'aux_1' );
		$auxiliary['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-two-rooms', array( $first, $auxiliary ), '2026-07-25 10:00:00', 4 );
		$before = $this->wpdb->assignments;
		try {
			Schedule::restore_month_revision( 'revision-two-rooms', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
			self::fail( 'One person was restored into two classrooms at once.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
			self::assertStringContainsString( 'Alpha One is in two classrooms at the same time: Main hall and Auxiliary classroom 1', $error->getMessage() );
		}
		self::assertSame( $before, $this->wpdb->assignments );

		// A ministry talk has a speaker, not a student, and is refused just the same.
		$this->wpdb->parts[]                 = $this->part( 'part-july-student-talk', 'week-july', 8, 'Talk', 'talk', 'ministry' );
		$talk                                = $this->snapshotAssignment( 'saved-talk', 'part-july-student-talk', 'participant-one', 'speaker', 'aux_1' );
		$talk['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-talk-in-two-rooms', array( $first, $talk ), '2026-07-25 11:00:00', 4 );
		try {
			Schedule::restore_month_revision( 'revision-talk-in-two-rooms', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
			self::fail( 'One person was restored into two classrooms at once.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'revision_participant_unavailable', $error->error_code() );
			self::assertStringContainsString( 'in two classrooms at the same time', $error->getMessage() );
		}
		self::assertSame( $before, $this->wpdb->assignments );

		$second                                = $this->snapshotAssignment( 'saved-second', 'part-july-second', 'participant-one', 'student' );
		$second['same_week_conflict_override'] = 1;
		$this->seedRevision( 'revision-one-room', array( $first, $second ), '2026-07-26 10:00:00', 4 );
		$result = Schedule::restore_month_revision( 'revision-one-room', array( 'expectedToken' => $this->stateHashes( 7, 2026 )['stateToken'] ) );
		self::assertSame( 2, $result['restored'] );
		$by_part = array_column( $this->wpdb->assignments, null, 'meeting_part_id' );
		self::assertSame( 'participant-one', $by_part['part-july-conversation']['participant_id'] );
		self::assertSame( 'participant-one', $by_part['part-july-second']['participant_id'] );
	}

	/**
	 * What a publisher reads about a part that was taken away, given to them or
	 * moved names the classroom it is in, not the main hall.
	 */
	public function test_every_midweek_notice_names_the_classroom(): void {
		$GLOBALS['clm_test_now']    = '2026-06-15 12:00:00';
		$this->wpdb->classroomCount = 2;
		$this->wpdb->notifications  = array();
		$this->wpdb->publications[] = array(
			'kind'          => 'midweek',
			'month'         => '2026-07',
			'published_at'  => '2026-06-10 08:00:00',
			'reminded_for'  => null,
			'reminded_step' => null,
		);
		$this->wpdb->parts[]        = $this->part( 'part-july-chairman', 'week-july', 0, 'Chairman', 'chairman', 'treasures' );
		$this->wpdb->participants[] = $this->participant( 'participant-four', 'Delta', 'Four' );
		$this->wpdb->participants[] = $this->participant( 'participant-five', 'Epsilon', 'Five' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-aux-reading', 'part-july-reading', 'participant-three', 'student', self::USER_ID, 'aux_1' );
		$this->wpdb->assignments[]  = $this->liveAssignment( 'assignment-counselor', 'part-july-chairman', 'participant-five', 'counselor', self::USER_ID, 'aux_1' );
		$reading                    = 'Bible Reading — Auxiliary classroom 1';
		$counselor                  = 'Auxiliary Classroom Counselor (Auxiliary classroom 1)';

		// Someone else is chosen.
		Schedule::update_assignment( 'assignment-aux-reading', array( 'participantId' => 'participant-four' ) );
		self::assertSame(
			array(
				'participant-three' => $reading,
				'participant-four'  => $reading,
			),
			$this->takeNoticeLabels()
		);

		// The whole week is moved or removed.
		$dates = array(
			'meeting'   => '2026-07-09',
			'weekend'   => '2026-07-12',
			'cancelled' => false,
		);
		$all   = array(
			'participant-one'  => 'Bible Reading',
			'participant-two'  => 'Talk',
			'participant-four' => $reading,
			'participant-five' => $counselor,
		);
		foreach (
			array(
				( new ReflectionMethod( Schedule::class, 'week_notification_events_for_removal' ) )->invoke( null, 'week-july', $dates ),
				( new ReflectionMethod( Schedule::class, 'week_notification_events_for_move' ) )->invoke( null, 'week-july', $dates, array( 'meeting' => '2026-07-08' ) + $dates ),
			) as $events
		) {
			self::assertSame( $all, array_column( $events, 'label', 'recipientId' ) );
		}

		// One slot is cleared.
		Schedule::delete_assignment( 'assignment-counselor' );
		self::assertSame( array( 'participant-five' => $counselor ), $this->takeNoticeLabels() );

		// The part is deleted.
		Schedule::delete_part( 'part-july-reading' );
		self::assertSame(
			array(
				'participant-one'  => 'Bible Reading',
				'participant-four' => $reading,
			),
			$this->takeNoticeLabels()
		);
	}

	/** @return array<string,string> The part named in each new inbox item, by recipient. */
	private function takeNoticeLabels(): array {
		$labels = array();
		foreach ( $this->wpdb->notifications as $row ) {
			$payload = Security::decrypt_json( $row['payload_encrypted'], 'notifications.payload', $row['id'], null );
			self::assertIsArray( $payload );
			$labels[ $row['recipient_participant_id'] ] = preg_replace( '/^You are no longer assigned to | on \w+,? .*\.$/u', '', $payload['body'] );
		}
		$this->wpdb->notifications = array();
		return $labels;
	}

	private function assertSecondClassroomRefused( callable $save ): void {
		$before = $this->wpdb->assignments;
		try {
			$save();
			self::fail( 'One person was put in two classrooms at once.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'not_eligible', $error->error_code() );
			self::assertStringContainsString( 'two classrooms', $error->getMessage() );
		}
		self::assertSame( $before, $this->wpdb->assignments );
	}

	private function seedBaseSchedule(): void {
		$this->wpdb->weeks        = array(
			$this->week( 'week-july', 'JULY 6-12', 'JEREMIAH 13-15', 7, 2026 ),
			$this->week( 'week-august', 'AUGUST 3-9', 'JEREMIAH 22-23', 8, 2026 ),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-july-reading', 'week-july', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
			$this->part( 'part-july-talk', 'week-july', 4, 'Talk', 'talk', 'treasures' ),
			$this->part( 'part-august-reading', 'week-august', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-one', 'Alpha', 'One' ),
			$this->participant( 'participant-two', 'Beta', 'Two' ),
			$this->participant( 'participant-three', 'Gamma', 'Three' ),
		);
		$this->wpdb->assignments  = array(
			$this->liveAssignment( 'assignment-july-manual', 'part-july-reading', 'participant-one', 'student', self::USER_ID ),
			$this->liveAssignment( 'assignment-july-auto', 'part-july-talk', 'participant-two', 'speaker', null ),
			$this->liveAssignment( 'assignment-august', 'part-august-reading', 'participant-three', 'student', self::USER_ID ),
		);
	}

	/** @return list<array<string,mixed>> */
	private function seedCircuitRevisionRestoreFixture(): array {
		$this->wpdb->weeks        = array(
			$this->week( 'week-circuit', 'AUGUST 20', 'PSALMS 93-95', 8, 2026 ),
		);
		$this->wpdb->events       = array(
			array(
				'id'         => 'event-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Circuit overseer visit',
				'start_date' => '2026-08-17',
				'end_date'   => '2026-08-23',
			),
		);
		$this->wpdb->parts        = array(
			$this->part( 'part-circuit-cbs', 'week-circuit', 12, 'Congregation Bible Study', 'cbs', 'living' ),
			$this->part( 'part-circuit-talk', 'week-circuit', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-conductor', 'Stored', 'Conductor' ),
			$this->participant( 'participant-current-speaker', 'Current', 'Speaker' ),
			$this->participant( 'participant-saved-speaker', 'Saved', 'Speaker' ),
		);
		$dormant                  = $this->liveAssignment( 'assignment-dormant-cbs', 'part-circuit-cbs', 'participant-conductor', 'conductor', self::USER_ID );
		$this->wpdb->assignments  = array(
			$dormant,
			$this->liveAssignment( 'assignment-current-talk', 'part-circuit-talk', 'participant-current-speaker', 'speaker', self::USER_ID ),
		);

		return array(
			$dormant,
			$this->snapshotAssignment( 'saved-circuit-talk', 'part-circuit-talk', 'participant-saved-speaker', 'speaker' ),
		);
	}

	private function seedCancelledConventionSchedule(): void {
		$this->wpdb->weeks = array(
			$this->week( 'week-august-20', 'AUGUST 20', 'PSALMS 79-81', 8, 2026 ),
			$this->week( 'week-august-27', 'AUGUST 27', 'PSALMS 82-84', 8, 2026 ),
			$this->week( 'week-september-3', 'SEPTEMBER 3', 'PSALMS 85-87', 9, 2026 ),
		);
		$this->wpdb->events = array(
			array(
				'id'         => 'event-convention',
				'type'       => 'convention',
				'label'      => 'Eternal Happiness Convention',
				'start_date' => '2026-08-28',
				'end_date'   => '2026-08-30',
			),
		);
		$this->wpdb->parts = array(
			$this->part( 'part-cancelled-chairman', 'week-august-27', 0, 'Chairman', 'chairman', 'treasures' ),
			$this->part( 'part-cancelled-opening', 'week-august-27', 1, 'Opening Comments', 'openingComments', 'treasures' ),
			$this->part( 'part-cancelled-new', 'week-august-27', 4, 'Treasures from God’s Word', 'talk', 'treasures' ),
			$this->part( 'part-cancelled-update', 'week-august-27', 5, 'Local Needs', 'localNeeds', 'living' ),
			$this->part( 'part-cancelled-clear', 'week-august-27', 6, 'Service Talk', 'talk', 'treasures' ),
		);
		$this->wpdb->assignments = array(
			$this->liveAssignment( 'assignment-cancelled-chairman', 'part-cancelled-chairman', 'participant-three', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-cancelled-opening', 'part-cancelled-opening', 'participant-one', 'chairman', self::USER_ID ),
			$this->liveAssignment( 'assignment-cancelled-update', 'part-cancelled-update', 'participant-one', 'speaker', self::USER_ID ),
			$this->liveAssignment( 'assignment-cancelled-clear', 'part-cancelled-clear', 'participant-two', 'speaker', self::USER_ID ),
		);
	}

	/** @return array<string,mixed> */
	private function week( string $id, string $label, string $reading, int $month, int $year ): array {
		return array(
			'id'            => $id,
			'week_date'     => $label,
			'bible_reading' => $reading,
			'month'         => $month,
			'year'          => $year,
			'created_at'    => '2026-01-01 00:00:00',
			'updated_at'    => null,
		);
	}

	/** @return array<string,mixed> */
	private function part(
		string $id,
		string $weekId,
		int $number,
		string $title,
		string $type,
		string $section
	): array {
		return array(
			'id'                  => $id,
			'meeting_week_id'     => $weekId,
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => 4,
			'part_type'           => $type,
			'requires_assistant'  => 0,
			'min_rating'          => 1,
			'song_number'         => null,
			'delegated'           => 0,
			'start_time_override' => null,
			'is_placeholder'      => 0,
			'created_at'          => '2026-01-01 00:00:00',
			'updated_at'          => null,
		);
	}

	/** @return array<string,mixed> */
	private function participant( string $id, string $first, string $last ): array {
		return array(
			'id'                             => $id,
			'group_id'                       => 1,
			'first_name'                     => $first,
			'last_name'                      => $last,
			'gender'                         => 'M',
			'rating'                         => 5,
			'recommendation_percentage'      => 100,
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'is_approved_prayer'             => 1,
			'is_approved_chairman'           => 1,
			'is_approved_treasures'          => 1,
			'is_approved_gems'               => 1,
			'is_approved_bible_reading'      => 1,
			'is_approved_conversation'       => 1,
			'is_approved_follow_up'          => 1,
			'is_approved_talk'               => 1,
			'is_approved_explaining_beliefs' => 1,
			'is_approved_making_disciples'   => 1,
			'is_approved_cbs'                => 1,
			'is_approved_reader'             => 1,
			'is_approved_local_needs'        => 1,
			'away_periods'                   => '[]',
			'private_payload_encrypted'      => null,
			'notes'                          => '',
			'join_date'                      => null,
			'leave_date'                     => null,
			'last_assigned_date'             => null,
		);
	}

	/** @return array<string,mixed> */
	private function liveAssignment(
		string $id,
		string $partId,
		string $participantId,
		string $role,
		?int $createdBy,
		string $classroom = 'main'
	): array {
		return array(
			'id'              => $id,
			'meeting_part_id' => $partId,
			'participant_id'  => $participantId,
			'group_id'        => 1,
			'classroom'       => $classroom,
			'role'            => $role,
			'same_week_conflict_override' => 0,
			'created_by'      => $createdBy,
			'created_at'      => '2026-07-01 12:00:00',
			'updated_at'      => null,
		);
	}

	/** @return array<string,mixed> */
	private function snapshotAssignment(
		string $id,
		string $partId,
		string $participantId,
		string $role,
		string $classroom = 'main'
	): array {
		return $this->liveAssignment( $id, $partId, $participantId, $role, self::USER_ID, $classroom );
	}

	/**
	 * @param list<array<string,mixed>> $assignments
	 */
	private function seedRevision(
		string $id,
		array $assignments,
		string $createdAt = '2026-07-25 10:00:00',
		int $formatVersion = 1,
		int $month = 7,
		int $year = 2026,
		?string $meetingWeekId = null
	): void {
		$hashes                  = $this->stateHashes( $month, $year, $assignments, $formatVersion >= 2, $formatVersion >= 3, $formatVersion >= 4 );
		$this->wpdb->revisions[] = array(
			'id'                        => $id,
			'meeting_week_id'           => $meetingWeekId,
			'month'                     => $month,
			'year'                      => $year,
			'action'                    => 'before_auto_fill',
			'format_version'            => $formatVersion,
			'assignment_count'          => count( $assignments ),
			'structure_hash'            => $hashes['structureHash'],
			'state_token'               => $hashes['stateToken'],
			'restored_from_revision_id' => null,
			'created_by'                => self::USER_ID,
			'created_at'                => $createdAt,
		);
		foreach ( $assignments as $index => $assignment ) {
			$this->wpdb->revisionAssignments[] = array(
				'id'                    => $id . '-detail-' . $index,
				'revision_id'           => $id,
				'assignment_id'         => $assignment['id'],
				'meeting_part_id'       => $assignment['meeting_part_id'],
				'participant_id'        => $assignment['participant_id'],
				'group_id'              => $assignment['group_id'] ?? 1,
				'classroom'             => $assignment['classroom'] ?? 'main',
				'role'                  => $assignment['role'],
				'same_week_conflict_override' => (int) ( $assignment['same_week_conflict_override'] ?? 0 ),
				'assignment_created_by' => $assignment['created_by'] ?? null,
				'assignment_created_at' => $assignment['created_at'],
				'assignment_updated_at' => $assignment['updated_at'] ?? null,
			);
		}
	}

	/**
	 * @param list<array<string,mixed>>|null $assignments
	 * @return array{structureHash:string,stateToken:string}
	 */
	private function stateHashes( int $month, int $year, ?array $assignments = null, bool $includeConflictOverrides = true, bool $includeGroupOwnership = true, ?bool $includeClassroom = null ): array {
		$weeks   = array_values(
			array_filter(
				$this->wpdb->weeks,
				static fn( array $row ): bool => Schedule_Period::contains( $row, $month, $year )
			)
		);
		$weekIds = array_fill_keys( array_column( $weeks, 'id' ), true );
		$parts   = array_values(
			array_filter(
				$this->wpdb->parts,
				static fn( array $row ): bool => isset( $weekIds[ (string) $row['meeting_week_id'] ] )
			)
		);
		if ( null === $assignments ) {
			$partIds     = array_fill_keys( array_column( $parts, 'id' ), true );
			$assignments = array_values(
				array_filter(
					$this->wpdb->assignments,
					static fn( array $row ): bool => isset( $partIds[ (string) $row['meeting_part_id'] ] )
				)
			);
		}
		/** @var array{structureHash:string,stateToken:string} $hashes */
		$hashes = $this->monthStateHashes->invoke( null, $weeks, $parts, $assignments, $includeConflictOverrides, $includeGroupOwnership, $includeClassroom ?? $includeGroupOwnership );
		return $hashes;
	}

	/** @return list<array<string,mixed>> */
	private function assignmentsForMonth( int $month, int $year ): array {
		$weeks   = array_values(
			array_filter(
				$this->wpdb->weeks,
				static fn( array $row ): bool => Schedule_Period::contains( $row, $month, $year )
			)
		);
		$weekIds = array_fill_keys( array_column( $weeks, 'id' ), true );
		$partIds = array_fill_keys(
			array_column(
				array_values(
					array_filter(
						$this->wpdb->parts,
						static fn( array $row ): bool => isset( $weekIds[ (string) $row['meeting_week_id'] ] )
					)
				),
				'id'
			),
			true
		);
		return array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => isset( $partIds[ (string) $row['meeting_part_id'] ] )
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function assignmentsForWeek( string $weekId ): array {
		$partIds = array_fill_keys(
			array_column(
				array_values(
					array_filter(
						$this->wpdb->parts,
						static fn( array $row ): bool => (string) $row['meeting_week_id'] === $weekId
					)
				),
				'id'
			),
			true
		);
		return array_values(
			array_filter(
				$this->wpdb->assignments,
				static fn( array $row ): bool => isset( $partIds[ (string) $row['meeting_part_id'] ] )
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function monthRevisions( int $month, int $year ): array {
		return array_values(
			array_filter(
				$this->wpdb->revisions,
				static fn( array $row ): bool =>
					null === ( $row['meeting_week_id'] ?? null )
					&& (int) $row['month'] === $month
					&& (int) $row['year'] === $year
			)
		);
	}

	/** @return list<array<string,mixed>> */
	/**
	 * @param array<string,mixed> $row Assignment row.
	 * @return list<string>
	 */
	private function assignmentKey( array $row ): array {
		return array( (string) $row['meeting_part_id'], (string) $row['participant_id'], (string) $row['role'] );
	}

	private function weekRevisions( string $weekId ): array {
		return array_values(
			array_filter(
				$this->wpdb->revisions,
				static fn( array $row ): bool => (string) ( $row['meeting_week_id'] ?? '' ) === $weekId
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function revisionAssignmentsFor( string $revisionId ): array {
		return array_values(
			array_filter(
				$this->wpdb->revisionAssignments,
				static fn( array $row ): bool => (string) $row['revision_id'] === $revisionId
			)
		);
	}

	/**
	 * @dataProvider meetingDaysInJune
	 */
	public function test_last_on_this_part_and_paired_before_count_earlier_weeks_in_the_same_role( bool $visitInJune, string $june ): void {
		if ( $visitInJune ) {
			$this->wpdb->events = array(
				array(
					'id'         => 'visit',
					'type'       => 'circuit-visit',
					'label'      => 'Circuit overseer visit',
					'start_date' => '2026-06-16',
					'end_date'   => '2026-06-21',
				),
			);
		}
		$weeks = array( 'may' => 'MAY 11-17', 'june' => 'JUNE 15-21', 'now' => 'JULY 13-19', 'later' => 'AUGUST 3-9' );
		$month = array( 'may' => 5, 'june' => 6, 'now' => 7, 'later' => 8 );
		foreach ( $weeks as $week => $label ) {
			$this->wpdb->weeks[]                 = $this->week( $week, $label, 'ISAIAH 1-3', $month[ $week ], 2026 );
			$conversation                        = $this->part( "talk-$week", $week, 4, 'Starting a Conversation', 'conversation', 'ministry' );
			$conversation['requires_assistant'] = 1;
			$study                               = $this->part( "study-$week", $week, 9, 'Congregation Bible Study', 'cbs', 'living' );
			array_push( $this->wpdb->parts, $conversation, $study );
		}
		foreach ( array( 'sarah', 'hannah', 'rachel', 'miriam' ) as $id ) {
			$this->wpdb->participants[] = array( 'gender' => 'F' ) + $this->participant( $id, ucfirst( $id ), 'Sister' );
		}
		$this->wpdb->participants[] = array( 'is_elder' => 1 ) + $this->participant( 'daniel', 'Daniel', 'Elder' );
		$this->wpdb->assignments    = array(
			$this->liveAssignment( 'a1', 'talk-may', 'sarah', 'student', self::USER_ID ),
			$this->liveAssignment( 'a2', 'talk-may', 'hannah', 'assistant', self::USER_ID ),
			// The other way round is the same pair; the other classroom is not.
			$this->liveAssignment( 'a3', 'talk-june', 'hannah', 'student', self::USER_ID ),
			$this->liveAssignment( 'a4', 'talk-june', 'sarah', 'assistant', self::USER_ID ),
			$this->liveAssignment( 'a5', 'talk-june', 'miriam', 'assistant', self::USER_ID, 'aux_1' ),
			$this->liveAssignment( 'a6', 'study-june', 'daniel', 'reader', self::USER_ID ),
			$this->liveAssignment( 'a7', 'talk-now', 'sarah', 'student', self::USER_ID ),
			// A week after this one is not "last" yet.
			$this->liveAssignment( 'a8', 'talk-later', 'sarah', 'student', self::USER_ID ),
			$this->liveAssignment( 'a9', 'talk-later', 'rachel', 'assistant', self::USER_ID ),
		);
		$fields = array( 'lastAssignedForPartType', 'lastPairedWithCounterpartDate', 'counterpartPairCount' );
		$shown  = static function ( string $part, string $role ) use ( $fields ): array {
			$rows = array_column( Schedule::eligible_candidates( $part, $role ), null, 'id' );
			return array_map( static fn( array $row ): array => array_map( static fn( string $field ): mixed => $row[ $field ], $fields ), $rows );
		};

		$assistants = $shown( 'talk-now', 'assistant' );
		self::assertSame( array( '2026-05-14', $june, 2 ), $assistants['hannah'], 'as assistant in May; with Sarah in May and June' );
		self::assertSame( array( $june, null, 0 ), $assistants['miriam'] );
		self::assertSame( array( null, null, 0 ), $assistants['rachel'], 'only in a later week' );

		// The person on the slot now is left out; for the student's place there is no partner to compare with yet.
		$students = $shown( 'talk-now', 'student' );
		self::assertSame( array( $june, null, null ), $students['hannah'] );
		self::assertSame( array( null, null, null ), $students['miriam'], 'never the student' );

		// Reading the Bible study is not conducting it, and it is no part for two. A week with a visit has none.
		self::assertSame( array( $visitInJune ? null : $june, null, null ), $shown( 'study-now', 'reader' )['daniel'] );
		self::assertSame( array( null, null, null ), $shown( 'study-now', 'conductor' )['daniel'] );

		// The apps get the same, with the partner's name, in the shape both of them test against.
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-outline-and-part-history-v1.json' ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local contract fixture.
		$fields  = array_slice( array_keys( $fixture['candidates']['candidates'][0] ), -4 );
		$mobile  = static fn( string $role, string $id ): array => array_column( Mobile::candidates( 'talk-now', $role ), null, 'id' )[ $id ];
		self::assertSame( array_keys( $fixture['candidates']['candidates'][0] ), array_keys( $mobile( 'assistant', 'hannah' ) ) );
		self::assertSame( array_combine( $fields, array( '2026-05-14', $june, 2, 'Sarah Sister' ) ), array_slice( $mobile( 'assistant', 'hannah' ), -4 ) );
		self::assertSame( array_combine( $fields, array( null, null, 0, 'Sarah Sister' ) ), array_slice( $mobile( 'assistant', 'rachel' ), -4 ) );
		self::assertSame( array_combine( $fields, array( $june, null, null, null ) ), array_slice( $mobile( 'student', 'hannah' ), -4 ) );

		// A partner who has left the congregation since is not named; one whose last day is today still is.
		$people = $this->wpdb->participants;
		$today  = \CLM\OverseerSuite\Domain\Input::today();
		foreach (
			array(
				array( array( 'active' => 0 ), null ),
				array( array( 'leave_date' => gmdate( 'Y-m-d', (int) strtotime( $today . ' -1 day' ) ) ), null ),
				array( array( 'leave_date' => $today ), 'Sarah Sister' ),
			) as list( $values, $name )
		) {
			$this->wpdb->participants = array_map( static fn( array $person ): array => 'sarah' === $person['id'] ? $values + $person : $person, $people );
			self::assertSame( array_combine( $fields, array( '2026-05-14', $june, 2, $name ) ), array_slice( $mobile( 'assistant', 'hannah' ), -4 ) );
			$this->wpdb->participants = $people;
		}
	}

	/** @return array<string,array{bool,string}> */
	public static function meetingDaysInJune(): array {
		return array(
			'the usual Thursday'                          => array( false, '2026-06-18' ),
			"the Tuesday of the circuit overseer's visit" => array( true, '2026-06-16' ),
		);
	}

	/**
	 * Sarah has the other half of the part now. Hannah's last turn was longer ago than Rachel's, so
	 * Hannah is taken when nothing else tells them apart.
	 *
	 * @dataProvider autofillPartners
	 * @param list<array{string,string,string,3?:string}> $turns  Part, person, role and classroom.
	 * @param list<string>                                $people Who can be given a part.
	 */
	public function test_autofill_shares_the_parts_first_and_then_prefers_a_new_partner( array $turns, array $people, string $openRole, string $expected ): void {
		$weeks                    = array( 'may' => array( 'MAY 11-17', 5 ), 'june' => array( 'JUNE 15-21', 6 ), 'now' => array( 'JULY 13-19', 7 ), 'end' => array( 'JULY 27-AUGUST 2', 7 ) );
		$last                     = array( 'sarah' => '2026-06-01 12:00:00', 'hannah' => '2026-05-01 12:00:00', 'rachel' => '2026-06-25 12:00:00' );
		$this->wpdb->weeks        = array();
		$this->wpdb->parts        = array();
		$this->wpdb->participants = array();
		$this->wpdb->assignments  = array();
		foreach ( $weeks as $week => list( $label, $month ) ) {
			$this->wpdb->weeks[] = $this->week( $week, $label, 'ISAIAH 1-3', $month, 2026 );
			// Only the part of this week is open: the others are never filled.
			$this->wpdb->parts[] = array( 'requires_assistant' => 1 ) + $this->part( "talk-$week", $week, 4, 'Starting a Conversation', 'conversation', 'ministry' );
			if ( 'now' !== $week ) {
				$this->wpdb->parts[] = $this->part( "follow-$week", $week, 5, 'Following Up', 'followUp', 'ministry' );
			}
		}
		foreach ( $people as $id ) {
			$this->wpdb->participants[] = array( 'gender' => 'F', 'last_assigned_date' => $last[ $id ] ) + $this->participant( $id, ucfirst( $id ), 'Sister' );
		}
		$turns[] = array( 'talk-now', 'sarah', 'assistant' === $openRole ? 'student' : 'assistant' );
		foreach ( $turns as $number => $turn ) {
			$this->wpdb->assignments[] = $this->liveAssignment( "a$number", $turn[0], $turn[1], $turn[2], self::USER_ID, $turn[3] ?? 'main' );
		}

		self::assertSame( 1, Schedule::auto_assign( 'now' )['assigned'] );
		$chosen = array_filter( $this->wpdb->assignments, static fn( array $row ): bool => 'talk-now' === $row['meeting_part_id'] && $openRole === $row['role'] );
		self::assertSame( array( $expected ), array_column( $chosen, 'participant_id' ) );
	}

	/** @return array<string,array{list<array<int,string>>,list<string>,string,string}> */
	public static function autofillPartners(): array {
		$all  = array( 'sarah', 'hannah', 'rachel' );
		$june = array( array( 'talk-june', 'sarah', 'student' ), array( 'talk-june', 'hannah', 'assistant' ), array( 'talk-june', 'rachel', 'assistant', 'aux_1' ) );
		return array(
			'as much each: the new partner'               => array( $june, $all, 'assistant', 'rachel' ),
			'the same when the assistant came first'      => array( $june, $all, 'student', 'rachel' ),
			'nobody else is left: Hannah again, not none' => array( $june, array( 'sarah', 'hannah' ), 'assistant', 'hannah' ),
			'Rachel has done more in six months'          => array( array( ...$june, array( 'follow-may', 'rachel', 'student' ) ), $all, 'assistant', 'hannah' ),
			'Rachel has done more this month'             => array( array( ...$june, array( 'follow-end', 'rachel', 'student' ), array( 'follow-may', 'hannah', 'student' ) ), $all, 'assistant', 'hannah' ),
			'Rachel has had this kind of part more'       => array( array( ...$june, array( 'talk-may', 'rachel', 'student' ), array( 'follow-may', 'hannah', 'student' ) ), $all, 'assistant', 'hannah' ),
			'both were with Sarah: the one longer ago'    => array( array( $june[0], $june[1], array( 'talk-may', 'sarah', 'student' ), array( 'talk-may', 'rachel', 'assistant' ) ), $all, 'assistant', 'rachel' ),
		);
	}

	/** @return array<string,mixed> */
	private function revisionById( string $id ): array {
		foreach ( $this->wpdb->revisions as $revision ) {
			if ( $id === $revision['id'] ) {
				return $revision;
			}
		}
		self::fail( 'Expected schedule revision was not found: ' . $id );
	}
}
