<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Group_Visits;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * Delegating SQLite wpdb that simulates another database connection holding
 * the global clm_access_* advisory lock.
 */
final class ContendedAccessLockSqliteWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $options    = 'wp_options';
	public string $last_error = '';
	public int $insert_id     = 0;
	public int $rows_affected = 0;

	public bool $access_lock_contended = true;

	/** @var list<string> */
	public array $lock_queries = array();

	/** @var list<string> */
	public array $tx_queries = array();

	public SqliteWpdb $inner;

	public function __construct() {
		$this->inner = new SqliteWpdb();
	}

	public function reset_traces(): void {
		$this->lock_queries      = array();
		$this->tx_queries        = array();
		$this->inner->statements = array();
	}

	public function get_charset_collate(): string {
		return $this->inner->get_charset_collate();
	}

	public function esc_like( string $value ): string {
		return $this->inner->esc_like( $value );
	}

	public function prepare( string $query, mixed ...$args ): string {
		return $this->inner->prepare( $query, ...$args );
	}

	public function flush(): void {
		$this->last_error = '';
		$this->inner->flush();
	}

	public function query( string $sql ): int|bool {
		$trimmed = strtoupper( trim( $sql ) );
		if ( 1 === preg_match( '/^(?:START TRANSACTION|COMMIT$|ROLLBACK$)/', $trimmed ) ) {
			$this->tx_queries[] = $trimmed;
		}
		$this->inner->last_error = $this->last_error;
		$result                  = $this->inner->query( $sql );
		$this->last_error        = $this->inner->last_error;
		$this->insert_id         = $this->inner->insert_id;
		$this->rows_affected     = $this->inner->rows_affected;
		return $result;
	}

	/** @return list<array<string,string|null>> */
	public function get_results( string $sql, string $output = 'OBJECT' ): array {
		$this->inner->last_error = $this->last_error;
		$rows                    = $this->inner->get_results( $sql, $output );
		$this->last_error        = $this->inner->last_error;
		return $rows;
	}

	/** @return array<string,string|null>|null */
	public function get_row( string $sql, string $output = 'OBJECT' ): ?array {
		$this->inner->last_error = $this->last_error;
		$row                     = $this->inner->get_row( $sql, $output );
		$this->last_error        = $this->inner->last_error;
		return $row;
	}

	/** @return list<string|null> */
	public function get_col( string $sql ): array {
		$this->inner->last_error = $this->last_error;
		$col                     = $this->inner->get_col( $sql );
		$this->last_error        = $this->inner->last_error;
		return $col;
	}

	public function get_var( string $sql ): ?string {
		if ( str_contains( $sql, 'GET_LOCK(' ) ) {
			$this->lock_queries[] = $sql;
			if ( $this->access_lock_contended && str_contains( $sql, 'clm_access_' ) ) {
				return '0';
			}
			return '1';
		}
		if ( str_contains( $sql, 'RELEASE_LOCK(' ) ) {
			$this->lock_queries[] = $sql;
			return '1';
		}
		$this->inner->last_error = $this->last_error;
		$value                   = $this->inner->get_var( $sql );
		$this->last_error        = $this->inner->last_error;
		return $value;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		$this->inner->last_error = $this->last_error;
		$result                  = $this->inner->insert( $table, $data, $format );
		$this->last_error        = $this->inner->last_error;
		$this->insert_id         = $this->inner->insert_id;
		$this->rows_affected     = $this->inner->rows_affected;
		return $result;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		$this->inner->last_error = $this->last_error;
		$result                  = $this->inner->update( $table, $data, $where, $format, $where_format );
		$this->last_error        = $this->inner->last_error;
		$this->rows_affected     = $this->inner->rows_affected;
		return $result;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $where_format = null ): int|false {
		$this->inner->last_error = $this->last_error;
		$result                  = $this->inner->delete( $table, $where, $where_format );
		$this->last_error        = $this->inner->last_error;
		$this->rows_affected     = $this->inner->rows_affected;
		return $result;
	}
}

final class ReadOnlyProvisioningLockRegressionTest extends TestCase {
	private const USER_ID = 941;

	/** @var list<array{0:class-string,1:string}> */
	private const LOCK_FREE_READ_ENDPOINTS = array(
		array( Field_Service_Meetings::class, 'bundle' ),
		array( Field_Service_Meetings::class, 'for_export' ),
		array( Shepherding_Calls::class, 'bundle' ),
		array( Shepherding_Calls::class, 'overview' ),
		array( Group_Visits::class, 'bundle' ),
		array( Group_Visits::class, 'for_export' ),
		array( Service_Schedule::class, 'month' ),
		array( Service_Schedule::class, 'eligible_candidates_for_date' ),
		array( Service_Schedule::class, 'month_revisions' ),
		array( Public_Witnessing::class, 'bundle' ),
		array( Exports::class, 'prepare_group_roster_stream_export' ),
		array( Mobile::class, 'public_talk_programme' ),
	);

	private ContendedAccessLockSqliteWpdb $db;
	private string $export_nonce = '';
	private mixed $prev_wpdb;
	private mixed $prev_user_id;
	private mixed $prev_users;
	private mixed $prev_current_user;
	private mixed $prev_session;
	private mixed $prev_cookie_user;
	private mixed $prev_is_ssl;

	protected function setUp(): void {
		$this->prev_wpdb         = $GLOBALS['wpdb'] ?? null;
		$this->prev_user_id      = $GLOBALS['clm_test_current_user_id'] ?? null;
		$this->prev_users        = $GLOBALS['clm_test_users'] ?? null;
		$this->prev_current_user = $GLOBALS['current_user'] ?? null;
		$this->prev_session      = $GLOBALS['clm_test_session_token'] ?? null;
		$this->prev_cookie_user  = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$this->prev_is_ssl       = $GLOBALS['clm_test_is_ssl'] ?? null;

		$this->db        = new ContendedAccessLockSqliteWpdb();
		$GLOBALS['wpdb'] = $this->db;

		$now = '2026-09-01 00:00:00';
		$this->db->insert(
			'wp_clm_groups',
			array(
				'id'            => 1,
				'public_id'     => 'grp-1',
				'label'         => 'Group 1',
				'display_order' => 1,
				'active'        => 1,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$this->db->insert(
			'wp_clm_overseer_groups',
			array(
				'user_id'     => self::USER_ID,
				'group_id'    => 1,
				'assigned_at' => $now,
				'assigned_by' => self::USER_ID,
				'created_at'  => $now,
			)
		);
		$this->db->insert(
			'wp_clm_participants',
			array(
				'id'                     => 'elder-1',
				'group_id'               => 1,
				'first_name'             => 'Alex',
				'last_name'              => 'Elder',
				'gender'                 => 'M',
				'active'                 => 1,
				'is_elder'               => 1,
				'is_ministerial_servant' => 0,
				'is_baptized'            => 1,
				'created_at'             => $now,
				'updated_at'             => $now,
			)
		);

		$coordinator                             = new WP_User( self::USER_ID, array(), array() );
		$GLOBALS['clm_test_current_user_id']     = self::USER_ID;
		$GLOBALS['clm_test_users']               = array( self::USER_ID => $coordinator );
		Access::persist_exact_user_access_state(
			self::USER_ID,
			array(),
			array( Capabilities::ROLE_COORDINATOR ),
			Capabilities::coordinator_defaults()
		);
		$GLOBALS['current_user']                 = $coordinator;
		$GLOBALS['clm_test_session_token']       = 'read-only-regression-session';
		$GLOBALS['clm_test_auth_cookie_user_id'] = self::USER_ID;
		$GLOBALS['clm_test_is_ssl']              = true;

		Access::refresh_user_group_cache( self::USER_ID );

		$authorize      = new ReflectionMethod( Exports::class, 'authorize_context' );
		$nonce_act      = new ReflectionMethod( Exports::class, 'nonce_action' );
		$export_context = $authorize->invoke(
			null,
			array(
				'type'          => 'group-roster-pdf',
				'effectiveDate' => '2026-09-01',
			)
		);
		self::assertIsArray( $export_context );
		$this->export_nonce = wp_create_nonce( $nonce_act->invoke( null, $export_context ) );

		$this->db->reset_traces();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		if ( null === $this->prev_user_id ) {
			unset( $GLOBALS['clm_test_current_user_id'] );
		} else {
			$GLOBALS['clm_test_current_user_id'] = $this->prev_user_id;
		}
		if ( null === $this->prev_users ) {
			unset( $GLOBALS['clm_test_users'] );
		} else {
			$GLOBALS['clm_test_users'] = $this->prev_users;
		}
		if ( null === $this->prev_current_user ) {
			unset( $GLOBALS['current_user'] );
		} else {
			$GLOBALS['current_user'] = $this->prev_current_user;
		}
		if ( null === $this->prev_session ) {
			unset( $GLOBALS['clm_test_session_token'] );
		} else {
			$GLOBALS['clm_test_session_token'] = $this->prev_session;
		}
		if ( null === $this->prev_cookie_user ) {
			unset( $GLOBALS['clm_test_auth_cookie_user_id'] );
		} else {
			$GLOBALS['clm_test_auth_cookie_user_id'] = $this->prev_cookie_user;
		}
		if ( null === $this->prev_is_ssl ) {
			unset( $GLOBALS['clm_test_is_ssl'] );
		} else {
			$GLOBALS['clm_test_is_ssl'] = $this->prev_is_ssl;
		}
	}

	public function test_none_of_the_twelve_read_and_export_methods_call_with_provisioning_lock(): void {
		foreach ( self::LOCK_FREE_READ_ENDPOINTS as [ $class_name, $method_name ] ) {
			$method = new ReflectionMethod( $class_name, $method_name );
			$lines  = file( (string) $method->getFileName() );
			self::assertIsArray( $lines );
			$source = implode(
				'',
				array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 )
			);
			self::assertStringNotContainsString(
				'with_provisioning_lock(',
				$source,
				$class_name . '::' . $method_name . '() must not acquire the global access-provisioning lock.'
			);
		}
	}

	public function test_all_twelve_read_and_export_endpoints_succeed_while_clm_access_lock_is_held_by_another_connection(): void {
		// Confirm our test harness fails closed when a write path tries to acquire clm_access_*.
		try {
			Access::with_provisioning_lock( static fn(): bool => true );
			self::fail( 'Expected RuntimeException while clm_access_* is held elsewhere.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The access-provisioning lock is unavailable. Retry safely.', $error->getMessage() );
		}
		self::assertNotEmpty( $this->db->lock_queries );

		$endpoints = $this->endpoint_invokers();
		self::assertCount( 12, $endpoints );

		foreach ( $endpoints as $label => $invoke ) {
			// Clear audit rows between calls because tests/bootstrap.php stubs wp_generate_uuid4() with a constant UUID.
			$this->db->query( 'DELETE FROM wp_clm_audit_log' );
			$this->db->reset_traces();
			$result = $invoke();

			self::assertIsArray( $result, $label . ' must return its normal array payload.' );
			self::assertSame(
				array(),
				$this->db->lock_queries,
				$label . ' must not attempt GET_LOCK or RELEASE_LOCK.'
			);
			self::assertSame(
				array( 'START TRANSACTION', 'COMMIT' ),
				$this->db->tx_queries,
				$label . ' must read inside one snapshot transaction.'
			);
		}
	}

	public function test_all_twelve_read_and_export_endpoints_reject_immediately_when_capability_is_revoked(): void {
		// Leave the stale authorized WP_User in $GLOBALS['current_user'], while revoking
		// capabilities in the durable user store. Every endpoint must refresh and return 403.
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User( self::USER_ID, array( 'subscriber' ), array( 'subscriber' => true ) );

		$endpoints = $this->endpoint_invokers();
		self::assertCount( 12, $endpoints );

		foreach ( $endpoints as $label => $invoke ) {
			$this->db->reset_traces();
			try {
				$invoke();
				self::fail( $label . ' must reject a revoked user.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status(), $label . ' must return HTTP 403 on revocation.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Exports::prepare_group_roster_stream_export', $label );
				self::assertSame( 'Authorization failed.', $error->getMessage() );
			}
			self::assertSame(
				array(),
				$this->db->lock_queries,
				$label . ' must not acquire clm_access_* when rejecting a revoked user.'
			);
		}
	}

	public function test_all_twelve_read_and_export_endpoints_reject_immediately_when_group_scope_is_revoked(): void {
		// Revoke the user's authoritative group scope in the database while leaving the
		// request-local group cache primed from setUp().
		$this->db->update(
			'wp_clm_overseer_groups',
			array( 'revoked_at' => '2026-09-01 01:00:00' ),
			array( 'user_id' => self::USER_ID )
		);

		$endpoints = $this->endpoint_invokers();
		self::assertCount( 12, $endpoints );

		foreach ( $endpoints as $label => $invoke ) {
			$this->db->reset_traces();
			try {
				$invoke();
				self::fail( $label . ' must reject a user whose group scope was revoked.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status(), $label . ' must return HTTP 403 when group scope is revoked.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Exports::prepare_group_roster_stream_export', $label );
				self::assertSame( 'Authorization failed.', $error->getMessage() );
			}
			self::assertSame( array(), $this->db->lock_queries );
		}
	}

	public function test_db_read_snapshot_ends_after_success_and_failure_and_is_reentrant_inside_transaction(): void {
		$this->db->reset_traces();
		$value = Db::read_snapshot( static fn(): string => 'ok' );
		self::assertSame( 'ok', $value );
		self::assertFalse( Db::in_transaction() );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->db->tx_queries );

		$this->db->reset_traces();
		try {
			Db::read_snapshot(
				static function (): never {
					throw new Domain_Error( 'Denied', 403, 'forbidden' );
				}
			);
			self::fail( 'Expected Domain_Error to propagate.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertFalse( Db::in_transaction() );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->db->tx_queries );

		// Re-entrancy inside an active managed transaction must not start another one.
		$this->db->reset_traces();
		$nested = Db::transaction(
			static fn(): string => Db::read_snapshot( static fn(): string => 'nested' )
		);
		self::assertSame( 'nested', $nested );
		self::assertFalse( Db::in_transaction() );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->db->tx_queries );
	}

	/** A READ ONLY transaction would lose this record without a word. */
	public function test_a_contact_that_cannot_be_decrypted_is_still_recorded_while_it_is_read(): void {
		$now = '2026-09-01 00:00:00';
		$this->db->insert(
			'wp_clm_public_talk_visiting_speakers',
			array(
				'id'                => 'visitor-1',
				'name'              => 'Sam Example',
				'congregation'      => 'Example',
				'contact_encrypted' => 'not an encrypted value',
				'active'            => 1,
				'created_at'        => $now,
				'updated_at'        => $now,
			)
		);
		$this->db->query( 'DELETE FROM wp_clm_audit_log' );
		$this->db->reset_traces();

		$programme = Mobile::public_talk_programme();

		self::assertSame( '', $programme['visitingSpeakers'][0]['contact'] );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->db->tx_queries );
		self::assertSame(
			array( 'talk.visiting_contact_unreadable' ),
			$this->db->get_col( 'SELECT action_name FROM wp_clm_audit_log' )
		);
	}

	public function test_access_with_fresh_read_permission_runs_lock_free_and_fails_closed_when_revoked(): void {
		$this->db->reset_traces();
		$called = false;
		$result = Access::with_fresh_read_permission(
			Capabilities::EXPORT_GROUP_DATA,
			static function () use ( &$called ): string {
				$called = true;
				return 'snapshot';
			}
		);
		self::assertTrue( $called );
		self::assertSame( 'snapshot', $result );
		self::assertSame( array(), $this->db->lock_queries );

		// Revoke capability and confirm callback is never invoked.
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User( self::USER_ID, array( 'subscriber' ), array( 'subscriber' => true ) );
		$called                                     = false;
		$denied                                     = Access::with_fresh_read_permission(
			Capabilities::EXPORT_GROUP_DATA,
			static function () use ( &$called ): string {
				$called = true;
				return 'should-not-run';
			}
		);
		self::assertFalse( $called );
		self::assertInstanceOf( WP_Error::class, $denied );
		self::assertSame( 'clm_forbidden', $denied->get_error_code() );
		self::assertSame( array(), $this->db->lock_queries );
	}

	/**
	 * Build invokers for all 12 lock-free read-only and export endpoints.
	 *
	 * @return array<string,Closure():array<string,mixed>>
	 */
	private function endpoint_invokers(): array {
		$prepare      = new ReflectionMethod( Exports::class, 'prepare_group_roster_stream_export' );
		$export_input = array(
			'type'          => 'group-roster-pdf',
			'effectiveDate' => '2026-09-01',
		);
		$export_nonce = $this->export_nonce;

		$today      = Input::today();
		$today_dt   = new DateTimeImmutable( $today, new DateTimeZone( 'UTC' ) );
		$next_month = $today_dt->modify( '+14 days' )->format( 'Y-m-d' );
		$year       = (int) $today_dt->format( 'Y' );
		$month      = (int) $today_dt->format( 'n' );
		$weekday    = $today_dt->modify( 'next tuesday' )->format( 'Y-m-d' );

		return array(
			'Field_Service_Meetings::bundle'                 => static fn(): array => Field_Service_Meetings::bundle( $today, $next_month, '1', '1', '1' ),
			'Field_Service_Meetings::for_export'             => static fn(): array => Field_Service_Meetings::for_export( $today, $next_month ),
			'Shepherding_Calls::bundle'                      => static fn(): array => Shepherding_Calls::bundle( $today, $next_month, '1' ),
			'Shepherding_Calls::overview'                    => static fn(): array => Shepherding_Calls::overview(),
			'Group_Visits::bundle'                           => static fn(): array => Group_Visits::bundle( $today, $next_month ),
			'Group_Visits::for_export'                       => static fn(): array => Group_Visits::for_export( $today, $next_month ),
			'Service_Schedule::month'                        => static fn(): array => Service_Schedule::month( $month, $year ),
			'Service_Schedule::eligible_candidates_for_date' => static fn(): array => Service_Schedule::eligible_candidates_for_date( Service_Schedule::WEEKDAY_GROUP_LEAD, $weekday ),
			'Service_Schedule::month_revisions'              => static fn(): array => Service_Schedule::month_revisions( $month, $year ),
			'Public_Witnessing::bundle'                      => static fn(): array => Public_Witnessing::bundle( $today, $next_month ),
			'Exports::prepare_group_roster_stream_export'    => static function () use ( $prepare, $export_input, $export_nonce ): array {
				$out_context = null;
				/** @var array<string,mixed> $result */
				$result = $prepare->invokeArgs( null, array( $export_input, $export_nonce, &$out_context ) );
				return $result;
			},
			'Mobile::public_talk_programme'                  => static fn(): array => Mobile::public_talk_programme(),
		);
	}
}
