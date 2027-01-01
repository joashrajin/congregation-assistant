<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

/**
 * Stateful wpdb double for service-schedule revision workflows.
 *
 * Prepared query arguments are retained so tests exercise the public domain
 * API, real authorization, transaction, hashing, checkpoint, restore, archive,
 * and privacy-scrub paths rather than calling isolated hashing helpers.
 */
final class ServiceScheduleRevisionWorkflowWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 100;
	/** @var list<array<string,mixed>> */
	public array $assignments = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $revisions = array();
	/** @var list<array<string,mixed>> */
	public array $revisionAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> */
	public array $archiveMonths = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array<string,mixed>|null */
	private ?array $transactionSnapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array( 'query' => $query, 'args' => $args );
		return $query . ' /*clm-service-revision-test:' . $id . '*/';
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );
		if ( str_starts_with( $sql, 'SELECT id FROM %i WHERE id IN (' ) ) {
			// Which of these ids the table still uses (Db::restored_ids()).
			return array_values( array_intersect( array_column( $this->assignments, 'id' ), array_slice( $args, 1 ) ) );
		}
		return str_ends_with( $table, 'overseer_groups' ) || str_ends_with( $table, 'groups' )
			? array( 1 )
			: array();
	}

	public function get_var( string $query ): mixed {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'SELECT DATABASE()' === $sql ) {
			return 'service_schedule_revision_test';
		}
		if ( str_contains( $sql, 'GET_LOCK(' ) || str_contains( $sql, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $sql, 'SELECT active FROM' ) || str_contains( $sql, 'SELECT id FROM' ) ) {
			return '1';
		}
		if ( str_contains( $sql, 'SELECT COUNT(*)' ) ) {
			$month = (int) ( $args[1] ?? 0 );
			$year  = (int) ( $args[2] ?? 0 );
			return (string) count( $this->revisionsForPeriod( $month, $year ) );
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $format = ARRAY_A ): array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );

		if ( str_ends_with( $table, 'settings' ) ) {
			return array() === $this->archiveMonths
				? array()
				: array(
					array(
						'setting_value' => wp_json_encode( $this->archiveMonths ),
						'is_encrypted'  => 0,
					),
				);
		}
		if ( str_ends_with( $table, 'service_schedule_assignments' ) ) {
			$start = (string) ( $args[1] ?? '' );
			$end   = (string) ( $args[2] ?? '' );
			return array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool =>
						(string) $row['assignment_date'] >= $start
						&& (string) $row['assignment_date'] < $end
				)
			);
		}
		if ( str_contains( $sql, 'SELECT id,month,year,action,assignment_count' ) ) {
			return $this->revisionsForPeriod( (int) ( $args[1] ?? 0 ), (int) ( $args[2] ?? 0 ) );
		}
		if ( str_ends_with( $table, 'service_schedule_revisions' ) ) {
			$rows = $this->revisionsForPeriod( (int) ( $args[1] ?? 0 ), (int) ( $args[2] ?? 0 ) );
			return array_map( static fn( array $row ): array => array( 'id' => $row['id'] ), $rows );
		}
		if ( str_ends_with( $table, 'service_schedule_revision_assignments' ) ) {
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
							static fn( array $row ): bool => (string) $row['participant_id'] === $participant_id
						)
					)
				);
			}
			$revision_id = (string) ( $args[1] ?? '' );
			return array_values(
				array_filter(
					$this->revisionAssignments,
					static fn( array $row ): bool => (string) $row['revision_id'] === $revision_id
				)
			);
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $format = ARRAY_A ): ?array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$table           = (string) ( $args[0] ?? '' );
		if ( str_ends_with( $table, 'service_schedule_assignments' ) ) {
			$kind = (string) ( $args[1] ?? '' );
			$slot = (string) ( $args[2] ?? '' );
			foreach ( $this->assignments as $row ) {
				if ( (string) $row['kind'] === $kind && (string) $row['slot_key'] === $slot ) {
					return $row;
				}
			}
			return null;
		}
		if ( str_ends_with( $table, 'service_schedule_revisions' ) ) {
			return $this->rowById( $this->revisions, (string) ( $args[1] ?? '' ) );
		}
		if ( str_ends_with( $table, 'participants' ) ) {
			return $this->rowById( $this->participants, (string) ( $args[1] ?? '' ) );
		}
		return null;
	}

	public function query( string $query ): int|false {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		$control         = strtoupper( trim( $sql ) );
		if ( 'START TRANSACTION' === $control || 'START TRANSACTION READ ONLY' === $control ) {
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
		if ( str_starts_with( $control, 'DELETE FROM %I WHERE ID IN (' ) ) {
			$ids                 = array_map( 'strval', array_slice( $args, 1 ) );
			$before              = count( $this->assignments );
			$this->assignments = array_values(
				array_filter(
					$this->assignments,
					static fn( array $row ): bool => ! in_array( (string) $row['id'], $ids, true )
				)
			);
			return $before - count( $this->assignments );
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		$property = match ( true ) {
			str_ends_with( $table, 'service_schedule_revision_assignments' ) => 'revisionAssignments',
			str_ends_with( $table, 'service_schedule_revisions' ) => 'revisions',
			str_ends_with( $table, 'service_schedule_assignments' ) => 'assignments',
			str_ends_with( $table, 'audit_log' ) => 'audits',
			default => null,
		};
		if ( null === $property ) {
			return false;
		}
		$this->{$property}[] = $data;
		if ( 'audits' === $property ) {
			++$this->insert_id;
		}
		return 1;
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
		$property = str_ends_with( $table, 'service_schedule_assignments' )
			? 'assignments'
			: ( str_ends_with( $table, 'service_schedule_revisions' ) ? 'revisions' : null );
		if ( null === $property ) {
			return false;
		}
		$updated = 0;
		foreach ( $this->{$property} as &$row ) {
			if ( $this->matches( $row, $where ) ) {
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
			str_ends_with( $table, 'service_schedule_revision_assignments' ) => 'revisionAssignments',
			str_ends_with( $table, 'service_schedule_revisions' ) => 'revisions',
			str_ends_with( $table, 'service_schedule_assignments' ) => 'assignments',
			default => null,
		};
		if ( null === $property ) {
			return false;
		}
		$before            = count( $this->{$property} );
		$this->{$property} = array_values(
			array_filter(
				$this->{$property},
				fn( array $row ): bool => ! $this->matches( $row, $where )
			)
		);
		return $before - count( $this->{$property} );
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/\\/\\*clm-service-revision-test:(\\d+)\\*\\/$/', $query, $match ) ) {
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

	/** @param list<array<string,mixed>> $rows @return array<string,mixed>|null */
	private function rowById( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( (string) $row['id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $where */
	private function matches( array $row, array $where ): bool {
		foreach ( $where as $key => $value ) {
			if ( (string) ( $row[ $key ] ?? '' ) !== (string) $value ) {
				return false;
			}
		}
		return true;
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

final class ServiceScheduleRevisionWorkflowTest extends TestCase {
	private const USER_ID = 974;

	private mixed $originalWpdb;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	private ServiceScheduleRevisionWorkflowWpdb $wpdb;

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

		$this->wpdb = new ServiceScheduleRevisionWorkflowWpdb();
		$this->wpdb->participants[] = array(
			'id'                        => 'brother-one',
			'group_id'                  => 1,
			'first_name'                => 'Brother',
			'last_name'                 => 'One',
			'active'                    => 1,
			'is_elder'                  => 1,
			'is_ministerial_servant'    => 0,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
		$GLOBALS['wpdb']                            = $this->wpdb;
		$GLOBALS['clm_test_current_user_id']        = self::USER_ID;
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array( Capabilities::ROLE_SERVICE_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE          => true,
				Capabilities::MANAGE_SERVICE_SCHEDULE => true,
			)
		);
		$GLOBALS['clm_test_users'][ self::USER_ID ]->display_name = 'Service Overseer';
		$GLOBALS['current_user']                   = $GLOBALS['clm_test_users'][ self::USER_ID ];
		$GLOBALS['clm_test_ssl']                   = true;
		$GLOBALS['clm_test_session_token']         = 'service-revision-session';
		$GLOBALS['clm_test_auth_cookie_user_id']   = self::USER_ID;
		$GLOBALS['clm_test_user_meta']             = array();
		$GLOBALS['clm_test_user_meta_updates']     = array();
		$GLOBALS['clm_test_uuid_counter']          = 0;
		$GLOBALS['clm_test_now']                   = '2030-06-20 10:00:00';
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		Congregation_Profile::reset();
		$this->resetAccessCache();
		Access::refresh_user_groups( self::USER_ID );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		foreach ( $this->originalGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		Congregation_Profile::reset();
		$this->resetAccessCache();
	}

	public function test_checkpoint_history_restore_and_undo_are_authenticated_and_attributed(): void {
		$empty   = Service_Schedule::month_revisions( 7, 2030 );
		$created = $this->putCart( '2030-07-06', 0, $empty['stateToken'] );
		$history = Service_Schedule::month_revisions( 7, 2030 );

		self::assertSame( 'before_create', $history['revisions'][0]['action'] );
		self::assertSame( 'Service Overseer', $history['revisions'][0]['actorName'] );
		self::assertSame( 0, $history['revisions'][0]['assignmentCount'] );
		self::assertSame( $created['revisionId'], $history['revisions'][0]['id'] );

		$restored = Service_Schedule::restore_month_revision(
			(string) $created['revisionId'],
			array( 'expectedToken' => $created['stateToken'] )
		);
		self::assertSame( 0, $restored['restored'] );
		self::assertNotNull( $restored['checkpointRevisionId'] );
		self::assertSame( $empty['stateToken'], $restored['stateToken'] );
		self::assertSame( array(), $this->wpdb->assignments );

		$undone = Service_Schedule::restore_month_revision(
			(string) $restored['checkpointRevisionId'],
			array( 'expectedToken' => $restored['stateToken'] )
		);
		self::assertSame( 1, $undone['restored'] );
		self::assertCount( 1, $this->wpdb->assignments );
		self::assertSame( $created['stateToken'], $undone['stateToken'] );
		self::assertContains( 'service_schedule.month.revision.restore', array_column( $this->wpdb->audits, 'action_name' ) );
	}

	public function test_undoing_a_restore_gives_the_duty_back_its_saved_id(): void {
		// A publisher's open "can't do this part" notice names its duty by this id.
		$empty    = Service_Schedule::month_revisions( 7, 2030 );
		$created  = $this->putCart( '2030-07-06', 0, $empty['stateToken'] );
		$ids      = array_column( $this->wpdb->assignments, 'id' );
		$restored = Service_Schedule::restore_mobile_month_revision(
			(string) $created['revisionId'],
			array( 'expectedToken' => $created['stateToken'] )
		);
		self::assertSame( array(), $this->wpdb->assignments );

		Service_Schedule::restore_mobile_month_revision(
			(string) $restored['checkpointRevisionId'],
			array( 'expectedToken' => $restored['stateToken'] )
		);

		self::assertCount( 1, $ids );
		self::assertSame( $ids, array_column( $this->wpdb->assignments, 'id' ) );
	}

	public function test_signed_mobile_restore_undoes_a_change_without_weakening_the_browser_gate(): void {
		$empty   = Service_Schedule::month_revisions( 7, 2030 );
		$created = $this->putCart( '2030-07-06', 0, $empty['stateToken'] );
		$GLOBALS['clm_test_session_token'] = '';

		try {
			Service_Schedule::restore_month_revision(
				(string) $created['revisionId'],
				array( 'expectedToken' => $created['stateToken'] )
			);
			self::fail( 'The ordinary WordPress restore accepted a request without its browser cookie.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}
		self::assertCount( 1, $this->wpdb->assignments );

		$restored = Service_Schedule::restore_mobile_month_revision(
			(string) $created['revisionId'],
			array( 'expectedToken' => $created['stateToken'] )
		);

		self::assertSame( $empty['stateToken'], $restored['stateToken'] );
		self::assertSame( array(), $this->wpdb->assignments );
		$audit = array_values(
			array_filter(
				$this->wpdb->audits,
				static fn( array $row ): bool => 'service_schedule.month.revision.restore' === $row['action_name']
			)
		);
		self::assertCount( 1, $audit );
		self::assertStringContainsString( '"source":"mobile"', (string) $audit[0]['metadata'] );
	}

	public function test_stale_token_and_archived_monday_owner_are_rejected_without_writes(): void {
		$empty = Service_Schedule::month_revisions( 7, 2030 );
		$this->putCart( '2030-07-06', 0, $empty['stateToken'] );
		$baseline = $this->persistentState();

		try {
			$this->putCart( '2030-07-13', 0, $empty['stateToken'] );
			self::fail( 'Expected stale month state to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'service_schedule_state_conflict', $error->error_code() );
		}
		self::assertSame( $baseline, $this->persistentState() );

		$this->wpdb->archiveMonths = array( '2030-07' );
		try {
			$this->putCart( '2030-08-03', 0, str_repeat( '0', 64 ) );
			self::fail( 'Expected the July-owned boundary week to be archived.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'service_schedule_month_archived', $error->error_code() );
		}
		self::assertSame( $baseline, $this->persistentState() );
	}

	public function test_legacy_away_participant_is_rejected_without_writes(): void {
		$this->wpdb->participants[0]['away_periods'] = wp_json_encode(
			array(
				array(
					'start' => '2030-07-01',
					'end'   => '2030-07-01',
					'days'  => 'both',
					'note'  => 'Private legacy absence',
				),
			)
		);
		$empty    = Service_Schedule::month_revisions( 7, 2030 );
		$baseline = $this->persistentState();

		try {
			$this->putWeekday( 0, (string) $empty['stateToken'] );
			self::fail( 'Expected a legacy away participant to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'participant_away', $error->error_code() );
		}

		self::assertSame( $baseline, $this->persistentState() );
		self::assertStringNotContainsString(
			'Private legacy absence',
			wp_json_encode( $this->wpdb->audits )
		);
	}

	public function test_tampered_detail_is_rejected_and_participant_scrub_reauthenticates_history(): void {
		$empty = Service_Schedule::month_revisions( 7, 2030 );
		$first = $this->putWeekday( 0, $empty['stateToken'] );
		$second = $this->putWeekday( 1, $first['stateToken'] );
		$revision_id = (string) $second['revisionId'];
		$detail_index = $this->revisionDetailIndex( $revision_id );
		$original_group = $this->wpdb->revisionAssignments[ $detail_index ]['group_id'];
		$this->wpdb->revisionAssignments[ $detail_index ]['group_id'] = 2;

		try {
			Service_Schedule::restore_month_revision(
				$revision_id,
				array( 'expectedToken' => $second['stateToken'] )
			);
			self::fail( 'Expected a tampered service revision to fail integrity.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The selected service-schedule revision failed its integrity check.', $error->getMessage() );
		}
		$this->wpdb->revisionAssignments[ $detail_index ]['group_id'] = $original_group;
		$prior_token = (string) $this->revisionById( $revision_id )['state_token'];

		$scrubbed = Db::transaction(
			static fn(): array => Service_Schedule::scrub_participant_revisions_for_delete( 'brother-one' )
		);
		self::assertSame( array( $revision_id ), $scrubbed );
		self::assertSame( 0, $this->revisionById( $revision_id )['assignment_count'] );
		self::assertNotSame( $prior_token, $this->revisionById( $revision_id )['state_token'] );
		self::assertSame(
			array(),
			array_values(
				array_filter(
					$this->wpdb->revisionAssignments,
					static fn( array $row ): bool => (string) $row['revision_id'] === $revision_id
				)
			)
		);
	}

	public function test_revision_retention_keeps_latest_thirty_and_prunes_their_details_exactly(): void {
		$empty   = Service_Schedule::month_revisions( 7, 2030 );
		$current = $this->putCart( '2030-07-06', 0, $empty['stateToken'] );
		$oldest_revision_id = (string) $current['revisionId'];
		$pruned_detail_revision_id = '';

		for ( $version = 1; $version <= 35; ++$version ) {
			$current = $this->putCart( '2030-07-06', $version, (string) $current['stateToken'] );
			if ( 1 === $version ) {
				$pruned_detail_revision_id = (string) $current['revisionId'];
			}
		}

		$latest_revision_id = (string) $current['revisionId'];
		$remaining_ids      = array_map( 'strval', array_column( $this->wpdb->revisions, 'id' ) );
		$remaining_map      = array_fill_keys( $remaining_ids, true );

		self::assertCount( 30, $this->wpdb->revisions );
		self::assertNotContains( $oldest_revision_id, $remaining_ids );
		self::assertNotContains( $pruned_detail_revision_id, $remaining_ids );
		self::assertContains( $latest_revision_id, $remaining_ids );
		self::assertFalse(
			(bool) array_filter(
				$this->wpdb->revisionAssignments,
				static fn( array $row ): bool => (string) $row['revision_id'] === $pruned_detail_revision_id
			)
		);
		self::assertCount( 30, $this->wpdb->revisionAssignments );
		foreach ( $this->wpdb->revisionAssignments as $detail ) {
			self::assertArrayHasKey( (string) $detail['revision_id'], $remaining_map );
		}

		$history = Service_Schedule::month_revisions( 7, 2030 );
		self::assertCount( 30, $history['revisions'] );
		self::assertSame( $latest_revision_id, $history['revisions'][0]['id'] );
		self::assertSame( $current['stateToken'], $history['stateToken'] );
	}

	/** @return array<string,mixed> */
	private function putCart( string $date, int $version, string $token ): array {
		return Service_Schedule::put(
			array(
				'kind'            => Service_Schedule::CART_GROUP,
				'date'            => $date,
				'groupId'         => 1,
				'expectedVersion' => $version,
				'expectedToken'   => $token,
			)
		);
	}

	/** @return array<string,mixed> */
	private function putWeekday( int $version, string $token ): array {
		return Service_Schedule::put(
			array(
				'kind'            => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'date'            => '2030-07-01',
				'groupId'         => 1,
				'participantId'   => 'brother-one',
				'expectedVersion' => $version,
				'expectedToken'   => $token,
			)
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
		foreach ( $this->wpdb->revisions as $revision ) {
			if ( (string) $revision['id'] === $revision_id ) {
				return $revision;
			}
		}
		self::fail( 'Expected service schedule revision was not found.' );
	}

	private function revisionDetailIndex( string $revision_id ): int {
		foreach ( $this->wpdb->revisionAssignments as $index => $row ) {
			if ( (string) $row['revision_id'] === $revision_id ) {
				return $index;
			}
		}
		self::fail( 'Expected service schedule revision detail was not found.' );
	}

	private function resetAccessCache(): void {
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array() );
	}
}
