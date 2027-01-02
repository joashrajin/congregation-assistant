<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

/**
 * Stateful wpdb double for support-roster revision workflows.
 *
 * The dispatcher resolves fixed prepared-query shapes and mutates in-memory
 * tables, keeping the tests on the public domain API and real transaction,
 * authorization, hashing, checkpoint, restore, scrub, and audit paths.
 */
final class SupportRevisionWorkflowWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 100;
	/** @var list<array<string,mixed>> */
	public array $weeks = array();
	/** @var list<array<string,mixed>> */
	public array $assignments = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $meetingAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $revisions = array();
	/** @var list<array<string,mixed>> */
	public array $revisionAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<int> */
	public array $authorizedGroups = array( 1 );
	/** @var list<string> */
	public array $archivedMonths = array();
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
		return $query . ' /*clm-support-test:' . $id . '*/';
	}

	/** @return list<int|string> */
	public function get_col( string $query ): array {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );
		if ( str_starts_with( $sql, 'SELECT id FROM %i WHERE id IN (' ) ) {
			// Which of these ids the table still uses (Db::restored_ids()).
			return array_values( array_intersect( array_column( $this->assignments, 'id' ), array_slice( $args, 1 ) ) );
		}
		if ( str_ends_with( $table, 'overseer_groups' ) || str_ends_with( $table, 'groups' ) ) {
			return $this->authorizedGroups;
		}
		if ( str_ends_with( $table, 'support_revision_assignments' ) && str_contains( $sql, 'revision_id = %s' ) ) {
			$revision_id = (string) ( $args[1] ?? '' );
			$groups      = array();
			foreach ( $this->revisionAssignments as $row ) {
				if ( $revision_id === (string) ( $row['revision_id'] ?? '' ) ) {
					$groups[ (int) ( $row['group_id'] ?? 0 ) ] = true;
				}
			}
			unset( $groups[0] );
			$group_ids = array_map( 'intval', array_keys( $groups ) );
			sort( $group_ids, SORT_NUMERIC );
			return $group_ids;
		}
		return array();
	}

	public function get_var( string $query ): mixed {
		[$sql]            = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'SELECT DATABASE()' === $sql ) {
			return 'support_revision_test';
		}
		if ( str_contains( $sql, 'GET_LOCK(' ) || str_contains( $sql, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $format = ARRAY_A ): array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );

		if ( str_contains( $sql, 'SELECT mp.meeting_week_id,a.participant_id,a.role,mp.part_type' ) ) {
			$week_id = (string) ( $args[2] ?? '' );
			return array_values(
				array_map(
					static fn( array $row ): array => array(
						'meeting_week_id' => $row['meeting_week_id'],
						'participant_id'  => $row['participant_id'],
						'role'            => $row['role'],
						'part_type'       => $row['part_type'],
					),
					array_filter(
						$this->meetingAssignments,
						static fn( array $row ): bool => $week_id === (string) $row['meeting_week_id']
					)
				)
			);
		}
		if ( str_contains( $sql, 'SELECT r.id,r.month,r.year,r.action' ) ) {
			$month = (int) ( $args[3] ?? 0 );
			$year  = (int) ( $args[4] ?? 0 );
			$rows  = $this->revisionsForPeriod( $month, $year );
			foreach ( $rows as &$row ) {
				$revision_id           = (string) $row['id'];
				$row['auto_fill_count'] = count(
					array_filter(
						$this->revisionAssignments,
						static fn( array $detail ): bool =>
							$revision_id === (string) $detail['revision_id']
							&& 'auto_fill' === (string) $detail['assignment_source']
					)
				);
			}
			unset( $row );
			return $rows;
		}
		if ( str_ends_with( $table, 'support_revisions' ) ) {
			$month = (int) ( $args[1] ?? 0 );
			$year  = (int) ( $args[2] ?? 0 );
			$rows  = $this->revisionsForPeriod( $month, $year );
			return array_map( static fn( array $row ): array => array( 'id' => $row['id'] ), $rows );
		}
		if ( str_ends_with( $table, 'support_revision_assignments' ) ) {
			if ( str_contains( $sql, 'WHERE participant_id = %s' ) ) {
				$participant_id = (string) ( $args[1] ?? '' );
				return array_values(
					array_map(
						static fn( array $row ): array => array(
							'id'          => $row['id'],
							'revision_id' => $row['revision_id'],
						),
						array_filter(
							$this->revisionAssignments,
							static fn( array $row ): bool => $participant_id === (string) $row['participant_id']
						)
					)
				);
			}
			$revision_id = (string) ( $args[1] ?? '' );
			$rows        = array_values(
				array_filter(
					$this->revisionAssignments,
					static fn( array $row ): bool => $revision_id === (string) $row['revision_id']
				)
			);
			usort( $rows, static fn( array $left, array $right ): int => (string) $left['id'] <=> (string) $right['id'] );
			return $rows;
		}
		if ( str_ends_with( $table, 'meeting_weeks' ) ) {
			$minimum = (int) ( $args[1] ?? 0 );
			$maximum = (int) ( $args[2] ?? 0 );
			return array_values(
				array_filter(
					$this->weeks,
					static fn( array $row ): bool => (int) $row['year'] >= $minimum && (int) $row['year'] <= $maximum
				)
			);
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			$week_ids = array_map( 'strval', array_slice( $args, 1 ) );
			return array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool => in_array( (string) $row['meeting_week_id'], $week_ids, true )
				)
			);
		}
		if ( str_ends_with( $table, 'participants' ) ) {
			$participant_ids = array_map( 'strval', array_slice( $args, 1 ) );
			return array_values(
				array_filter(
					$this->participants,
					static fn( array $row ): bool => in_array( (string) $row['id'], $participant_ids, true )
				)
			);
		}
		if ( str_ends_with( $table, 'settings' ) && 'supportArchivedMonths' === ( $args[1] ?? '' ) && array() !== $this->archivedMonths ) {
			return array(
				array(
					'setting_value' => wp_json_encode( $this->archivedMonths ),
					'is_encrypted'  => 0,
				),
			);
		}
		if (
			str_ends_with( $table, 'congregation_events' )
			|| str_ends_with( $table, 'settings' )
			|| str_ends_with( $table, 'public_talks' )
		) {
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
		if ( str_ends_with( $table, 'support_revisions' ) ) {
			return $this->rowById( $this->revisions, $id );
		}
		if ( str_ends_with( $table, 'meeting_weeks' ) ) {
			return $this->rowById( $this->weeks, $id );
		}
		if ( str_ends_with( $table, 'participants' ) ) {
			return $this->rowById( $this->participants, $id );
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			$week_id = (string) ( $args[1] ?? '' );
			$role    = (string) ( $args[2] ?? '' );
			foreach ( $this->assignments as $assignment ) {
				if (
					$week_id === (string) $assignment['meeting_week_id']
					&& $role === (string) $assignment['role']
				) {
					return $assignment;
				}
			}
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
		if ( str_starts_with( $control, 'DELETE FROM %I WHERE MEETING_WEEK_ID IN (' ) ) {
			$source   = str_contains( $sql, 'assignment_source = %s' ) ? (string) end( $args ) : null;
			$week_ids = array_map( 'strval', array_slice( $args, 1, null === $source ? null : -1 ) );
			$before   = count( $this->assignments );
			$this->assignments = array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool =>
						! in_array( (string) $row['meeting_week_id'], $week_ids, true )
						|| ( null !== $source && $source !== (string) $row['assignment_source'] )
				)
			);
			return $before - count( $this->assignments );
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'support_revisions' ) ) {
			$this->revisions[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'support_revision_assignments' ) ) {
			$this->revisionAssignments[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'support_assignments' ) ) {
			$this->assignments[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'audit_log' ) ) {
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
		$property = match ( true ) {
			str_ends_with( $table, 'support_revisions' ) => 'revisions',
			str_ends_with( $table, 'support_assignments' ) => 'assignments',
			default => null,
		};
		if ( null === $property ) {
			return false;
		}
		$updated = 0;
		foreach ( $this->{$property} as &$row ) {
			$matches = true;
			foreach ( $where as $key => $value ) {
				if ( (string) ( $row[ $key ] ?? '' ) !== (string) $value ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				$row = array_merge( $row, $data );
				++$updated;
			}
		}
		unset( $row );
		return $updated;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		$property = match ( true ) {
			str_ends_with( $table, 'support_revision_assignments' ) => 'revisionAssignments',
			str_ends_with( $table, 'support_revisions' ) => 'revisions',
			str_ends_with( $table, 'support_assignments' ) => 'assignments',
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
		if ( 1 !== preg_match( '/\\/\\*clm-support-test:(\\d+)\\*\\/$/', $query, $match ) ) {
			return array( $query, array() );
		}
		$call = $this->prepared[ (int) $match[1] ];
		return array( $call['query'], $call['args'] );
	}

	/** @return list<array<string,mixed>> */
	private function revisionsForPeriod( int $month, int $year ): array {
		$rows = array_values(
			array_filter(
				$this->revisions,
				static fn( array $row ): bool => (int) $row['month'] === $month && (int) $row['year'] === $year
			)
		);
		usort(
			$rows,
			static fn( array $left, array $right ): int =>
				( (string) $right['created_at'] <=> (string) $left['created_at'] )
				?: ( (string) $right['id'] <=> (string) $left['id'] )
		);
		return $rows;
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return array<string,mixed>|null
	 */
	private function rowById( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( $id === (string) ( $row['id'] ?? '' ) ) {
				return $row;
			}
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function snapshot(): array {
		return array(
			'assignments'         => $this->assignments,
			'revisions'           => $this->revisions,
			'revisionAssignments' => $this->revisionAssignments,
			'audits'              => $this->audits,
			'insertId'            => $this->insert_id,
		);
	}

	/** @param array<string,mixed> $snapshot */
	private function restoreSnapshot( array $snapshot ): void {
		$this->assignments         = $snapshot['assignments'];
		$this->revisions           = $snapshot['revisions'];
		$this->revisionAssignments = $snapshot['revisionAssignments'];
		$this->audits              = $snapshot['audits'];
		$this->insert_id           = $snapshot['insertId'];
	}
}

final class SupportRevisionWorkflowTest extends TestCase {
	private const USER_ID = 941;

	private mixed $originalWpdb;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	private SupportRevisionWorkflowWpdb $wpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		foreach (
			array(
				'clm_test_current_user_id',
				'clm_test_users',
				'clm_test_ssl',
				'clm_test_session_token',
				'clm_test_auth_cookie_user_id',
				'clm_test_user_meta',
				'clm_test_user_meta_updates',
				'clm_test_uuid_counter',
				'clm_test_now',
				'clm_test_options',
				'current_user',
			) as $key
		) {
			$this->originalGlobals[ $key ] = $GLOBALS[ $key ] ?? null;
		}

		$this->wpdb = new SupportRevisionWorkflowWpdb();
		$this->seedRoster();
		$GLOBALS['wpdb']                             = $this->wpdb;
		$GLOBALS['clm_test_current_user_id']         = self::USER_ID;
		$GLOBALS['clm_test_users'][ self::USER_ID ]  = new WP_User(
			self::USER_ID,
			array( Capabilities::ROLE_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$GLOBALS['clm_test_users'][ self::USER_ID ]->display_name = 'Jonah Rowan';
		$GLOBALS['current_user']                    = $GLOBALS['clm_test_users'][ self::USER_ID ];
		$GLOBALS['clm_test_ssl']                    = true;
		$GLOBALS['clm_test_session_token']          = 'support-revision-session';
		$GLOBALS['clm_test_auth_cookie_user_id']    = self::USER_ID;
		$GLOBALS['clm_test_user_meta']              = array();
		$GLOBALS['clm_test_user_meta_updates']      = array();
		$GLOBALS['clm_test_uuid_counter']           = 0;
		$GLOBALS['clm_test_now']                    = '2026-07-29 12:00:00';
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$this->resetCaches();
		Access::refresh_user_groups( self::USER_ID );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		foreach ( $this->originalGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		$this->resetCaches();
	}

	public function test_history_exposes_only_opaque_state_metadata_and_the_actor(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);

		$history = Support_Roster::month_revisions( 8, 2026 );

		self::assertSame(
			array( 'month', 'year', 'assignmentCount', 'autoFillCount', 'stateToken', 'archived', 'readOnly', 'revisions' ),
			array_keys( $history )
		);
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $history['stateToken'] );
		self::assertSame( $reset['stateToken'], $history['stateToken'] );
		self::assertNotSame( $before['stateToken'], $history['stateToken'] );
		self::assertSame( 1, $history['assignmentCount'] );
		self::assertSame( 0, $history['autoFillCount'] );
		self::assertCount( 1, $history['revisions'] );
		self::assertSame(
			array(
				'id',
				'action',
				'assignmentCount',
				'autoFillCount',
				'actorName',
				'createdAt',
				'restorable',
				'restoredFromRevisionId',
			),
			array_keys( $history['revisions'][0] )
		);
		self::assertSame( 'Jonah Rowan', $history['revisions'][0]['actorName'] );
		self::assertSame( 'before_reset_auto_fill', $history['revisions'][0]['action'] );
		self::assertSame( 2, $history['revisions'][0]['assignmentCount'] );
		self::assertSame( 1, $history['revisions'][0]['autoFillCount'] );
		$encoded = (string) wp_json_encode( $history );
		self::assertStringNotContainsString( 'participant-one', $encoded );
		self::assertStringNotContainsString( 'participant-two', $encoded );
		self::assertStringNotContainsString( 'private roster note', $encoded );
		self::assertStringNotContainsString( 'alpha@example.test', $encoded );
		self::assertStringNotContainsString( (string) self::USER_ID, $encoded );
	}

	public function test_the_history_of_an_archived_month_is_read_only(): void {
		$this->wpdb->archivedMonths = array( '2026-07' );
		$open                       = Support_Roster::month_revisions( 8, 2026 );
		self::assertFalse( $open['archived'] );
		self::assertFalse( $open['readOnly'] );

		$this->wpdb->archivedMonths = array( '2026-08' );
		$archived                   = Support_Roster::month_revisions( 8, 2026 );
		self::assertTrue( $archived['archived'] );
		self::assertTrue( $archived['readOnly'] );
		self::assertSame( $open['stateToken'], $archived['stateToken'] );
	}

	public function test_reset_removes_only_auto_fill_rows_and_checkpoints_and_audits_the_month(): void {
		$metadata = Support_Roster::month_revisions( 8, 2026 );

		$result = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $metadata['stateToken'],
			)
		);

		self::assertSame( 1, $result['removed'] );
		self::assertNotNull( $result['revisionId'] );
		self::assertSame( array( 'support-manual' ), array_column( $this->wpdb->assignments, 'id' ) );
		self::assertSame( array( 'manual' ), array_column( $this->wpdb->assignments, 'assignment_source' ) );
		self::assertCount( 1, $this->wpdb->revisions );
		self::assertSame( 'before_reset_auto_fill', $this->wpdb->revisions[0]['action'] );
		self::assertSame( 2, $this->wpdb->revisions[0]['format_version'] );
		self::assertSame( 2, $this->wpdb->revisions[0]['assignment_count'] );
		self::assertEqualsCanonicalizing(
			array( 'manual', 'auto_fill' ),
			array_column( $this->wpdb->revisionAssignments, 'assignment_source' )
		);
		self::assertSame( 'support.month.reset_auto_fill', $this->wpdb->audits[0]['action_name'] );
		self::assertSame( self::USER_ID, $this->wpdb->audits[0]['actor_user_id'] );
	}

	public function test_stale_reset_token_is_rejected_without_any_write(): void {
		$before = $this->persistentState();

		try {
			Support_Roster::reset_auto_fill(
				array(
					'month'         => 8,
					'year'          => 2026,
					'expectedToken' => str_repeat( '0', 64 ),
				)
			);
			self::fail( 'Expected a stale support-roster month token to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'stale_support_month', $error->error_code() );
		}

		self::assertSame( $before, $this->persistentState() );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_revision_pruning_does_not_delete_versions_owned_by_a_deactivated_group(): void {
		$expected_token = Support_Roster::month_revisions( 8, 2026 )['stateToken'];
		for ( $index = 1; $index <= 31; ++$index ) {
			$revision_id          = sprintf( 'revision-%02d', $index );
			$this->wpdb->revisions[] = array(
				'id'                        => $revision_id,
				'month'                     => 8,
				'year'                      => 2026,
				'action'                    => 'before_auto_fill',
				'format_version'            => 2,
				'assignment_count'          => $index <= 2 ? 1 : 0,
				'structure_hash'            => str_repeat( 'a', 64 ),
				'state_token'               => str_repeat( 'b', 64 ),
				'restored_from_revision_id' => null,
				'created_by'                => self::USER_ID,
				'created_at'                => sprintf( '2025-01-%02d 00:00:00', $index ),
			);
			if ( $index <= 2 ) {
				$this->wpdb->revisionAssignments[] = array(
					'id'                    => $revision_id . '-detail',
					'revision_id'           => $revision_id,
					'assignment_id'         => 'saved-' . $index,
					'meeting_week_id'       => 'week-august',
					'participant_id'        => 'participant-one',
					'group_id'              => 2,
					'role'                  => 'hallAttendant',
					'assignment_source'     => 'manual',
					'assignment_created_by' => self::USER_ID,
					'assignment_created_at' => '2025-01-01 00:00:00',
					'assignment_updated_at' => null,
				);
			}
		}
		$before = $this->persistentState();

		try {
			Support_Roster::reset_auto_fill(
				array(
					'month'         => 8,
					'year'          => 2026,
					'expectedToken' => $expected_token,
				)
			);
			self::fail( 'Expected support revision pruning to reject an inaccessible historical owner.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}

		self::assertSame( $before, $this->persistentState() );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_restore_is_integrity_checked_and_its_checkpoint_can_undo_the_restore(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);

		$restored = Support_Roster::restore_month_revision(
			(string) $reset['revisionId'],
			array( 'expectedToken' => $reset['stateToken'] )
		);

		self::assertSame( 2, $restored['restored'] );
		self::assertNotNull( $restored['checkpointRevisionId'] );
		self::assertSame( $before['stateToken'], $restored['stateToken'] );
		self::assertEqualsCanonicalizing(
			array( 'manual', 'auto_fill' ),
			array_column( $this->wpdb->assignments, 'assignment_source' )
		);
		$checkpoint = $this->revisionById( (string) $restored['checkpointRevisionId'] );
		self::assertSame( 'before_restore', $checkpoint['action'] );
		self::assertSame( $reset['revisionId'], $checkpoint['restored_from_revision_id'] );
		self::assertSame( 1, $checkpoint['assignment_count'] );

		$undone = Support_Roster::restore_month_revision(
			(string) $restored['checkpointRevisionId'],
			array( 'expectedToken' => $restored['stateToken'] )
		);

		self::assertSame( 1, $undone['restored'] );
		self::assertSame( array( 'manual' ), array_column( $this->wpdb->assignments, 'assignment_source' ) );
		self::assertContains( 'support.month.revision.restore', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_restore_gives_every_restored_duty_its_saved_id(): void {
		// A publisher's open "can't do this part" notice names its duty by this id.
		$before = Support_Roster::month_revisions( 8, 2026 );
		$ids    = array_column( $this->wpdb->assignments, 'id' );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		self::assertNotEqualsCanonicalizing( $ids, array_column( $this->wpdb->assignments, 'id' ) );

		Support_Roster::restore_mobile_month_revision(
			(string) $reset['revisionId'],
			array( 'expectedToken' => $reset['stateToken'] )
		);

		self::assertEqualsCanonicalizing( $ids, array_column( $this->wpdb->assignments, 'id' ) );
	}

	public function test_signed_mobile_restore_keeps_the_wordpress_browser_session_gate(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$GLOBALS['clm_test_session_token'] = '';
		$afterReset                        = $this->wpdb->assignments;

		try {
			Support_Roster::restore_month_revision(
				(string) $reset['revisionId'],
				array( 'expectedToken' => $reset['stateToken'] )
			);
			self::fail( 'The ordinary WordPress restore accepted a request without its browser cookie.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}
		self::assertSame( $afterReset, $this->wpdb->assignments );

		$restored = Support_Roster::restore_mobile_month_revision(
			(string) $reset['revisionId'],
			array( 'expectedToken' => $reset['stateToken'] )
		);

		self::assertSame( 2, $restored['restored'] );
		self::assertSame( $before['stateToken'], $restored['stateToken'] );
		$audit = array_values(
			array_filter(
				$this->wpdb->audits,
				static fn( array $row ): bool => 'support.month.revision.restore' === $row['action_name']
			)
		);
		self::assertCount( 1, $audit );
		self::assertStringContainsString( '"source":"mobile"', (string) $audit[0]['metadata'] );
	}

	public function test_restore_allows_a_non_chairman_meeting_assignment_overlap(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$this->wpdb->meetingAssignments = array(
			array(
				'meeting_week_id' => 'week-august',
				'participant_id'  => 'participant-two',
				'role'            => 'student',
				'part_type'       => 'treasures',
			),
		);

		$restored = Support_Roster::restore_month_revision(
			(string) $reset['revisionId'],
			array( 'expectedToken' => $reset['stateToken'] )
		);

		self::assertSame( 2, $restored['restored'] );
		self::assertEqualsCanonicalizing(
			array( 'participant-one', 'participant-two' ),
			array_column( $this->wpdb->assignments, 'participant_id' )
		);
	}

	public function test_restore_rejects_a_chairman_meeting_assignment_overlap_without_writes(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$this->wpdb->meetingAssignments = array(
			array(
				'meeting_week_id' => 'week-august',
				'participant_id'  => 'participant-two',
				'role'            => 'chairman',
				'part_type'       => 'chairman',
			),
		);
		$baseline = $this->persistentState();

		try {
			Support_Roster::restore_month_revision(
				(string) $reset['revisionId'],
				array( 'expectedToken' => $reset['stateToken'] )
			);
			self::fail( 'Expected the restored chairman overlap to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'support_revision_participant_unavailable', $error->error_code() );
		}

		self::assertSame( $baseline, $this->persistentState() );
		self::assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	public function test_away_dates_stop_a_restore_only_for_somebody_who_newly_gets_the_duty(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$away   = '[{"start":"2026-08-03","end":"2026-08-09","days":"both","note":""}]';
		// The reset took the duty of the second brother; the first one still has his.
		$this->wpdb->participants[1]['away_periods'] = $away;
		$restore  = static fn(): array => Support_Roster::restore_month_revision( (string) $reset['revisionId'], array( 'expectedToken' => $reset['stateToken'] ) );
		$baseline = $this->persistentState();
		try {
			$restore();
			self::fail( 'A brother who is away was given a duty.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'support_revision_participant_unavailable', $error->error_code() );
			self::assertSame( 'This version can’t be restored. In the week of AUGUST 6, Beta Two no longer meets the current eligibility or availability rules.', $error->getMessage() );
		}
		self::assertSame( $baseline, $this->persistentState() );

		$this->wpdb->participants[1]['away_periods'] = '[]';
		$this->wpdb->participants[0]['away_periods'] = $away;
		// Every other rule still holds for the one who has his duty.
		$this->wpdb->participants[0]['is_approved_hall_attendant'] = 0;
		try {
			$restore();
			self::fail( 'A brother who is no longer approved was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertStringContainsString( 'Alpha One', $error->getMessage() );
		}
		$this->wpdb->participants[0]['is_approved_hall_attendant'] = 1;
		self::assertSame( 2, $restore()['restored'] );
	}

	public function test_restore_rejects_tampered_detail_count_and_authenticated_token_without_writes(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$revision_id = (string) $reset['revisionId'];
		$index       = $this->revisionIndex( $revision_id );
		$original    = $this->wpdb->revisions[ $index ];
		$baseline    = $this->persistentState();

		$this->wpdb->revisions[ $index ]['assignment_count'] = 3;
		try {
			Support_Roster::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $reset['stateToken'] )
			);
			self::fail( 'Expected a tampered support revision count to be rejected.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected support-roster revision is incomplete.', $error->getMessage() );
		}
		$this->wpdb->revisions[ $index ] = $original;
		self::assertSame( $baseline['assignments'], $this->wpdb->assignments );
		self::assertSame( $baseline['revisionAssignments'], $this->wpdb->revisionAssignments );
		self::assertSame( $baseline['audits'], $this->wpdb->audits );

		$this->wpdb->revisions[ $index ]['state_token'] = str_repeat( 'f', 64 );
		try {
			Support_Roster::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $reset['stateToken'] )
			);
			self::fail( 'Expected a tampered support revision token to be rejected.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected support-roster revision failed its integrity check.', $error->getMessage() );
		}
		self::assertSame( $baseline['assignments'], $this->wpdb->assignments );
		self::assertSame( $baseline['revisionAssignments'], $this->wpdb->revisionAssignments );
		self::assertSame( $baseline['audits'], $this->wpdb->audits );
	}

	public function test_current_group_change_does_not_reassign_historical_support_ownership(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );

		$this->wpdb->participants[0]['group_id'] = 2;
		$this->resetCaches();
		Access::refresh_user_groups( self::USER_ID );

		$after = Support_Roster::month_revisions( 8, 2026 );

		self::assertSame( $before['stateToken'], $after['stateToken'] );
		self::assertSame( 2, $after['assignmentCount'] );
		self::assertSame( array( 1, 1 ), array_column( $this->wpdb->assignments, 'group_id' ) );
	}

	public function test_converting_a_moved_participants_auto_assignment_to_manual_preserves_its_owner(): void {
		$this->wpdb->participants[1]['group_id'] = 2;
		$this->wpdb->authorizedGroups            = array( 1, 2 );
		$this->resetCaches();
		Access::refresh_user_groups( self::USER_ID );

		$result = Support_Roster::set(
			array(
				'meetingWeekId' => 'week-august',
				'role'          => 'parkingAttendant1',
				'participantId' => 'participant-two',
			)
		);

		$stored = array_column( $this->wpdb->assignments, null, 'id' )['support-auto'];
		self::assertSame( 'manual', $stored['assignment_source'] );
		self::assertSame( 1, $stored['group_id'] );
		self::assertSame( 1, $result['assignment']['participant']['groupId'] );
		self::assertNull( $result['assignment']['participant']['currentGroupId'] );
		self::assertFalse( $result['assignment']['participant']['isCurrentGroupMember'] );
		self::assertSame( 1, $this->wpdb->audits[0]['actor_group_id'] );

		$this->wpdb->participants[1]['group_id'] = 1;
		$this->resetCaches();
		Access::refresh_user_groups( self::USER_ID );
		$current = Support_Roster::set(
			array(
				'meetingWeekId' => 'week-august',
				'role'          => 'parkingAttendant1',
				'participantId' => 'participant-two',
			)
		);
		self::assertSame( 1, $current['assignment']['participant']['currentGroupId'] );
		self::assertTrue( $current['assignment']['participant']['isCurrentGroupMember'] );
	}

	public function test_restore_rejects_a_tampered_authenticated_group_owner_without_writes(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$revision_id = (string) $reset['revisionId'];
		$baseline    = $this->persistentState();
		foreach ( $this->wpdb->revisionAssignments as &$assignment ) {
			if ( $revision_id === (string) $assignment['revision_id'] ) {
				$assignment['group_id'] = 2;
				break;
			}
		}
		unset( $assignment );

		try {
			Support_Roster::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $reset['stateToken'] )
			);
			self::fail( 'Expected a tampered support assignment owner to be rejected.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected support-roster revision failed its integrity check.', $error->getMessage() );
		}

		self::assertSame( $baseline['assignments'], $this->wpdb->assignments );
		self::assertSame( $baseline['revisions'], $this->wpdb->revisions );
		self::assertSame( $baseline['audits'], $this->wpdb->audits );
	}

	public function test_participant_privacy_scrub_recomputes_the_saved_state_authenticator(): void {
		$before = Support_Roster::month_revisions( 8, 2026 );
		$reset  = Support_Roster::reset_auto_fill(
			array(
				'month'         => 8,
				'year'          => 2026,
				'expectedToken' => $before['stateToken'],
			)
		);
		$revision_id = (string) $reset['revisionId'];
		$prior_token = (string) $this->revisionById( $revision_id )['state_token'];

		$scrubbed = Db::transaction(
			static fn(): array => Support_Roster::scrub_participant_revisions_for_delete( 'participant-two' )
		);

		self::assertSame( array( $revision_id ), $scrubbed );
		$remaining = $this->revisionAssignmentsFor( $revision_id );
		self::assertCount( 1, $remaining );
		self::assertSame( 'participant-one', $remaining[0]['participant_id'] );
		$revision = $this->revisionById( $revision_id );
		self::assertSame( 1, $revision['assignment_count'] );
		self::assertNotSame( $prior_token, $revision['state_token'] );
		$state_rows = array_map(
			static fn( array $row ): array => array(
				'meeting_week_id'   => $row['meeting_week_id'],
				'role'              => $row['role'],
				'group_id'          => $row['group_id'],
				'participant_id'    => $row['participant_id'],
				'assignment_source' => $row['assignment_source'],
				'created_by'        => $row['assignment_created_by'],
				'created_at'        => $row['assignment_created_at'],
				'updated_at'        => $row['assignment_updated_at'],
			),
			$remaining
		);
		$token_method = new ReflectionMethod( Support_Roster::class, 'assignment_state_token' );
		$expected     = $token_method->invoke( null, $revision['structure_hash'], $state_rows );
		self::assertSame( $expected, $revision['state_token'] );

		$verified = Support_Roster::restore_month_revision(
			$revision_id,
			array( 'expectedToken' => $reset['stateToken'] )
		);
		self::assertNull( $verified['checkpointRevisionId'] );
		self::assertSame( 1, $verified['restored'] );
	}

	private function seedRoster(): void {
		$this->wpdb->weeks = array(
			array(
				'id'            => 'week-august',
				'week_date'     => 'AUGUST 6',
				'bible_reading' => 'PSALMS 60-62',
				'month'         => 8,
				'year'          => 2026,
				'created_at'    => '2026-01-01 00:00:00',
				'updated_at'    => null,
			),
		);
		$this->wpdb->participants = array(
			$this->participant( 'participant-one', 'Alpha', 'One' ),
			$this->participant( 'participant-two', 'Beta', 'Two' ),
		);
		$this->wpdb->assignments = array(
			$this->assignment( 'support-manual', 'hallAttendant', 'participant-one', 'manual' ),
			$this->assignment( 'support-auto', 'parkingAttendant1', 'participant-two', 'auto_fill' ),
		);
	}

	/** @return array<string,mixed> */
	private function participant( string $id, string $first_name, string $last_name ): array {
		return array(
			'id'                             => $id,
			'group_id'                       => 1,
			'first_name'                     => $first_name,
			'last_name'                      => $last_name,
			'email'                          => strtolower( $first_name ) . '@example.test',
			'gender'                         => 'M',
			'rating'                         => 5,
			'recommendation_percentage'      => 100,
			'active'                         => 1,
			'is_excluded_from_meeting_parts' => 0,
			'is_approved_hall_attendant'     => 1,
			'is_approved_parking_attendant'  => 1,
			'is_approved_roving_mic'         => 1,
			'is_approved_platform'           => 1,
			'is_approved_sound_control'      => 1,
			'away_periods'                   => '[]',
			'private_payload_encrypted'      => null,
			'notes'                          => 'private roster note',
			'join_date'                      => null,
			'leave_date'                     => null,
			'last_assigned_date'             => null,
		);
	}

	/** @return array<string,mixed> */
	private function assignment( string $id, string $role, string $participant_id, string $source ): array {
		return array(
			'id'                => $id,
			'meeting_week_id'   => 'week-august',
			'role'              => $role,
			'group_id'          => 1,
			'participant_id'    => $participant_id,
			'assignment_source' => $source,
			'created_by'        => self::USER_ID,
			'created_at'        => '2026-07-20 10:00:00',
			'updated_at'        => '2026-07-20 10:00:00',
		);
	}

	/** @return array<string,mixed> */
	private function persistentState(): array {
		return array(
			'assignments'         => $this->wpdb->assignments,
			'revisions'           => $this->wpdb->revisions,
			'revisionAssignments' => $this->wpdb->revisionAssignments,
			'audits'              => $this->wpdb->audits,
		);
	}

	/** @return array<string,mixed> */
	private function revisionById( string $revision_id ): array {
		return $this->wpdb->revisions[ $this->revisionIndex( $revision_id ) ];
	}

	private function revisionIndex( string $revision_id ): int {
		foreach ( $this->wpdb->revisions as $index => $revision ) {
			if ( $revision_id === (string) $revision['id'] ) {
				return $index;
			}
		}
		self::fail( 'Expected support revision was not found: ' . $revision_id );
	}

	/** @return list<array<string,mixed>> */
	private function revisionAssignmentsFor( string $revision_id ): array {
		return array_values(
			array_filter(
				$this->wpdb->revisionAssignments,
				static fn( array $row ): bool => $revision_id === (string) $row['revision_id']
			)
		);
	}

	private function resetCaches(): void {
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array() );
		Support_Digests::reset_operational_week_cache();
	}
}
