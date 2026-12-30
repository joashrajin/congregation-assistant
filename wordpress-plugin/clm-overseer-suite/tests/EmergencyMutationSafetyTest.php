<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use PHPUnit\Framework\TestCase;

/** Transaction-aware database double for destructive emergency workflows. */
final class EmergencyMutationSafetyWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<int> */
	public array $scopes = array( 1 );
	/** @var array<string,array<string,mixed>> */
	public array $families = array();
	/** @var array<string,array<string,mixed>> */
	public array $records = array();
	/** @var array<string,array<string,mixed>> */
	public array $invites = array();
	/** @var array<string,array<string,mixed>> */
	public array $deletion_requests = array();
	/** @var array<string,array<string,mixed>> */
	public array $family_members = array();
	/** @var array<string,array<string,mixed>> */
	public array $sessions = array();
	/** @var list<array<string,mixed>> */
	public array $audit_rows = array();
	/** @var list<string> */
	public array $queries = array();
	public ?string $fail_locked_read_table = null;
	public ?string $fail_initial_read_table = null;
	public ?int $forced_root_mutation_count = null;
	public bool $fail_audit = false;
	public bool $expire_session_on_access_lock = false;
	public bool $revoke_capability_on_access_lock = false;
	/** @var array{collection:string,id:string,groupId:int}|null */
	public ?array $move_on_access_lock = null;
	/** @var array<string,mixed>|null */
	private ?array $transaction_snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace( "'", "''", (string) $value ) . "'",
				};
			},
			$query
		);
	}

	/** @return list<int|string> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, '`wp_clm_emergency_invites`' ) && str_contains( $query, 'family_id' ) && str_contains( $query, 'FOR UPDATE' ) ) {
			if ( 'emergency_invites' === $this->fail_locked_read_table ) {
				$this->last_error = 'forced locked emergency invitation collection failure';
				return array();
			}
			$family_id = $this->query_value( $query, 'family_id' );
			return array_values(
				array_map(
					'strval',
					array_keys(
						array_filter(
							$this->invites,
							static fn( array $invite ): bool => $family_id === (string) ( $invite['family_id'] ?? '' )
						)
					)
				)
			);
		}
		return $this->scopes;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( 'SELECT DATABASE()' === $query ) {
			return 'emergency_mutation_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) ) {
			$this->apply_access_lock_changes();
			return '1';
		}
		if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		$table = $this->query_table( $query );
		$id    = $this->query_value( $query, 'id' );
		if ( null === $table || null === $id ) {
			return null;
		}
		$locked = str_contains( $query, 'FOR UPDATE' );
		if ( $locked && $table === $this->fail_locked_read_table ) {
			$this->last_error = 'forced locked emergency read failure';
			return null;
		}
		if ( ! $locked && $table === $this->fail_initial_read_table ) {
			$this->last_error = 'forced initial emergency read failure';
			return null;
		}
		$collection = $this->collection_for_table( $table );
		return null === $collection ? null : ( $this->{$collection}[ $id ] ?? null );
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( 'START TRANSACTION' === $query ) {
			$this->transaction_snapshot = $this->snapshot();
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			$this->transaction_snapshot = null;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			if ( null !== $this->transaction_snapshot ) {
				$this->restore( $this->transaction_snapshot );
			}
			$this->transaction_snapshot = null;
			return 1;
		}
		if ( str_contains( $query, '`wp_clm_public_sessions`' ) && str_starts_with( $query, 'DELETE FROM' ) ) {
			$target_id = $this->query_value( $query, 'target_id' );
			$deleted   = 0;
			foreach ( $this->sessions as $id => $session ) {
				if ( 'emergency' === (string) ( $session['purpose'] ?? '' ) && $target_id === (string) ( $session['target_id'] ?? '' ) ) {
					unset( $this->sessions[ $id ] );
					++$deleted;
				}
			}
			return $deleted;
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, array $where_formats = array() ): int|false {
		unset( $where_formats );
		$collection = $this->collection_for_table( $this->normalize_table( $table ) );
		if ( null === $collection ) {
			return 0;
		}
		if ( null !== $this->forced_root_mutation_count && in_array( $collection, array( 'families', 'records' ), true ) && isset( $where['id'] ) ) {
			return $this->forced_root_mutation_count;
		}
		$deleted = 0;
		foreach ( $this->{$collection} as $id => $row ) {
			if ( $this->matches( $row, $where ) ) {
				unset( $this->{$collection}[ $id ] );
				++$deleted;
			}
		}
		return $deleted;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where, array $formats = array(), array $where_formats = array() ): int|false {
		unset( $formats, $where_formats );
		$collection = $this->collection_for_table( $this->normalize_table( $table ) );
		if ( 'invites' !== $collection ) {
			return 0;
		}
		if ( null !== $this->forced_root_mutation_count ) {
			return $this->forced_root_mutation_count;
		}
		$updated = 0;
		foreach ( $this->invites as $id => $row ) {
			if ( $this->matches( $row, $where ) ) {
				$this->invites[ $id ] = array_merge( $row, $data );
				++$updated;
			}
		}
		return $updated;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( ! str_ends_with( $table, 'clm_audit_log' ) ) {
			return 1;
		}
		if ( $this->fail_audit ) {
			$this->last_error = 'forced emergency audit failure';
			return false;
		}
		$this->audit_rows[] = $data;
		$this->insert_id    = count( $this->audit_rows );
		return 1;
	}

	private function apply_access_lock_changes(): void {
		if ( $this->expire_session_on_access_lock ) {
			$this->expire_session_on_access_lock = false;
			$GLOBALS['clm_test_invalid_session_tokens'][] = (string) $GLOBALS['clm_test_session_token'];
		}
		if ( $this->revoke_capability_on_access_lock ) {
			$this->revoke_capability_on_access_lock = false;
			$user_id = (int) $GLOBALS['clm_test_current_user_id'];
			$user    = $GLOBALS['clm_test_users'][ $user_id ];
			$user->caps[ Capabilities::MANAGE_EMERGENCY ]    = false;
			$user->allcaps[ Capabilities::MANAGE_EMERGENCY ] = false;
		}
		if ( null !== $this->move_on_access_lock ) {
			$move                      = $this->move_on_access_lock;
			$this->move_on_access_lock = null;
			$collection                = $move['collection'];
			$id                        = $move['id'];
			if ( isset( $this->{$collection}[ $id ] ) ) {
				$this->{$collection}[ $id ]['group_id'] = $move['groupId'];
			}
		}
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $where */
	private function matches( array $row, array $where ): bool {
		foreach ( $where as $column => $value ) {
			if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	private function query_table( string $query ): ?string {
		return 1 === preg_match( '/FROM `wp_clm_([a-z_]+)`/', $query, $match ) ? (string) $match[1] : null;
	}

	private function query_value( string $query, string $column ): ?string {
		return 1 === preg_match( "/`?" . preg_quote( $column, '/' ) . "`? = '([^']+)'/", $query, $match )
			? str_replace( "''", "'", (string) $match[1] )
			: null;
	}

	private function normalize_table( string $table ): string {
		return str_starts_with( $table, 'wp_clm_' ) ? substr( $table, strlen( 'wp_clm_' ) ) : $table;
	}

	private function collection_for_table( string $table ): ?string {
		return match ( $table ) {
			'emergency_families'          => 'families',
			'emergency_records'           => 'records',
			'emergency_invites'           => 'invites',
			'emergency_deletion_requests' => 'deletion_requests',
			'emergency_family_members'    => 'family_members',
			default                       => null,
		};
	}

	/** @return array<string,mixed> */
	private function snapshot(): array {
		return array(
			'families'         => $this->families,
			'records'          => $this->records,
			'invites'          => $this->invites,
			'deletionRequests' => $this->deletion_requests,
			'familyMembers'    => $this->family_members,
			'sessions'         => $this->sessions,
			'auditRows'        => $this->audit_rows,
			'insertId'         => $this->insert_id,
		);
	}

	/** @param array<string,mixed> $snapshot */
	private function restore( array $snapshot ): void {
		$this->families         = $snapshot['families'];
		$this->records          = $snapshot['records'];
		$this->invites          = $snapshot['invites'];
		$this->deletion_requests = $snapshot['deletionRequests'];
		$this->family_members    = $snapshot['familyMembers'];
		$this->sessions          = $snapshot['sessions'];
		$this->audit_rows        = $snapshot['auditRows'];
		$this->insert_id         = $snapshot['insertId'];
	}
}

final class EmergencyMutationSafetyTest extends TestCase {
	private mixed $original_wpdb;
	private EmergencyMutationSafetyWpdb $db;
	private static int $next_user_id = 18000;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		$this->db            = new EmergencyMutationSafetyWpdb();
		$GLOBALS['wpdb']      = $this->db;
		$GLOBALS['clm_test_users']                  = array();
		$GLOBALS['clm_test_user_meta']              = array();
		$GLOBALS['clm_test_user_meta_updates']      = array();
		$GLOBALS['clm_test_clean_user_cache_calls'] = array();
		$GLOBALS['clm_test_current_user_id']        = ++self::$next_user_id;
		$GLOBALS['clm_test_session_token']          = 'emergency-mutation-session';
		$GLOBALS['clm_test_auth_cookie_user_id']    = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_ssl']                    = true;
		$user_id = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array( Capabilities::ROLE_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE      => true,
				Capabilities::MANAGE_EMERGENCY    => true,
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                            = $this->original_wpdb;
		$GLOBALS['clm_test_current_user_id']        = 0;
		$GLOBALS['clm_test_session_token']          = '';
		$GLOBALS['clm_test_auth_cookie_user_id']    = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
	}

	public function test_destructive_mutations_reauthorize_the_locked_group_after_the_access_wait(): void {
		$resources = array(
			'record' => array( 'records', 'record-1' ),
			'invite' => array( 'invites', 'invite-1' ),
			'family' => array( 'families', 'family-1' ),
		);
		foreach ( $resources as $kind => [ $collection, $id ] ) {
			$this->reset_rows();
			$this->seed_kind( $kind );
			$this->db->move_on_access_lock = array(
				'collection' => $collection,
				'id'         => $id,
				'groupId'    => 2,
			);

			try {
				$this->mutate_kind( $kind );
				self::fail( 'Expected the moved ' . $kind . ' to be reauthorized against its locked group.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'group_forbidden', $error->error_code() );
			}

			self::assertSame( 2, $this->db->{$collection}[ $id ]['group_id'] );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			self::assertSame( array(), $this->db->audit_rows );
		}
	}

	public function test_revoke_invite_rechecks_the_browser_session_after_the_access_wait(): void {
		$this->db->invites['invite-1'] = self::invite_row( 'invite-1', 1 );
		$this->db->expire_session_on_access_lock = true;

		try {
			Emergency::revoke_invite( 'invite-1' );
			self::fail( 'Expected an expired browser session to stop invite revocation.' );
		} catch ( Sensitive_Domain_Error $error ) {
			self::assertSame( 'clm_cookie_session_required', $error->wp_error()->get_error_code() );
		}

		self::assertSame( 0, $this->db->invites['invite-1']['disabled'] );
		self::assertContains( 'ROLLBACK', $this->db->queries );
		self::assertSame( array(), $this->db->audit_rows );
	}

	public function test_delete_family_rechecks_the_fresh_capability_after_the_access_wait(): void {
		$this->db->families['family-1'] = self::owned_row( 'family-1', 1 );
		$this->db->revoke_capability_on_access_lock = true;

		try {
			Emergency::delete_family( 'family-1' );
			self::fail( 'Expected a revoked capability to stop family deletion.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'forbidden', $error->error_code() );
		}

		self::assertArrayHasKey( 'family-1', $this->db->families );
		self::assertContains( 'ROLLBACK', $this->db->queries );
		self::assertSame( array(), $this->db->audit_rows );
	}

	public function test_delete_family_locks_invitations_before_the_family_and_removes_them(): void {
		$this->seed_kind( 'family' );

		Emergency::delete_family( 'family-1' );

		$invite_lock = $this->first_query_index_containing_all( array( 'FROM `wp_clm_emergency_invites` WHERE family_id', 'FOR UPDATE' ) );
		$family_lock = $this->first_query_index_containing_all( array( 'FROM `wp_clm_emergency_families` WHERE id', 'FOR UPDATE' ) );
		self::assertLessThan( $family_lock, $invite_lock );
		self::assertArrayNotHasKey( 'invite-dependent', $this->db->invites );
	}

	public function test_delete_family_fails_closed_when_its_invitation_range_cannot_be_locked(): void {
		$this->seed_kind( 'family' );
		$this->db->fail_locked_read_table = 'emergency_invites';

		try {
			Emergency::delete_family( 'family-1' );
			self::fail( 'Expected the failed invitation range lock to abort family deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'invitations could not be locked', $error->getMessage() );
		}

		self::assertArrayHasKey( 'family-1', $this->db->families );
		self::assertArrayHasKey( 'invite-dependent', $this->db->invites );
		self::assertContains( 'ROLLBACK', $this->db->queries );
	}

	public function test_delete_family_refuses_an_invitation_collection_beyond_its_lock_bound(): void {
		$this->seed_kind( 'family' );
		for ( $index = 0; $index < 1000; ++$index ) {
			$id = 'invite-extra-' . $index;
			$this->db->invites[ $id ] = array(
				'id'        => $id,
				'family_id' => 'family-1',
				'group_id'  => 1,
			);
		}

		try {
			Emergency::delete_family( 'family-1' );
			self::fail( 'Expected an oversized invitation collection to abort family deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'invitations could not be locked', $error->getMessage() );
		}

		self::assertArrayHasKey( 'family-1', $this->db->families );
		self::assertCount( 1001, $this->db->invites );
		self::assertContains( 'ROLLBACK', $this->db->queries );
	}

	public function test_revoke_invite_is_idempotent_after_the_invite_is_already_disabled(): void {
		$this->db->invites['invite-1']               = self::invite_row( 'invite-1', 1 );
		$this->db->invites['invite-1']['disabled']   = 1;
		$this->db->invites['invite-1']['revoked_at'] = '2026-08-26 10:00:00';

		Emergency::revoke_invite( 'invite-1' );

		self::assertSame( 1, $this->db->invites['invite-1']['disabled'] );
		self::assertSame( '2026-08-26 10:00:00', $this->db->invites['invite-1']['revoked_at'] );
		self::assertSame( array(), $this->db->audit_rows );
		self::assertContains( 'COMMIT', $this->db->queries );
		$lock_query = $this->db->queries[ $this->first_query_index_containing_all( array( 'FROM `wp_clm_emergency_invites`', 'FOR UPDATE' ) ) ];
		self::assertStringContainsString( 'SELECT id, group_id, disabled, revoked_at', $lock_query );
	}

	public function test_locked_read_failures_abort_every_destructive_emergency_mutation(): void {
		foreach ( array( 'record', 'invite', 'family' ) as $kind ) {
			$this->reset_rows();
			$table = $this->seed_kind( $kind );
			$this->db->fail_locked_read_table = $table;

			try {
				$this->mutate_kind( $kind );
				self::fail( 'Expected the locked ' . $kind . ' read failure to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'could not be locked', $error->getMessage() );
			}

			self::assertTrue( $this->kind_exists( $kind ) );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			self::assertSame( array(), $this->db->audit_rows );
			if ( 'family' === $kind ) {
				self::assertArrayHasKey( 'record-dependent', $this->db->records );
				self::assertArrayHasKey( 'session-1', $this->db->sessions );
			}
		}
	}

	public function test_initial_read_failures_are_not_misreported_as_missing_rows(): void {
		foreach ( array( 'record', 'invite', 'family' ) as $kind ) {
			$this->reset_rows();
			$table = $this->seed_kind( $kind );
			$this->db->fail_initial_read_table = $table;

			try {
				$this->mutate_kind( $kind );
				self::fail( 'Expected the initial ' . $kind . ' read failure to abort.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'could not be read', $error->getMessage() );
			}

			self::assertTrue( $this->kind_exists( $kind ) );
			self::assertNotContains( 'START TRANSACTION', $this->db->queries );
			self::assertSame( array(), $this->db->audit_rows );
		}
	}

	public function test_zero_row_root_mutations_roll_back_without_a_success_audit(): void {
		foreach ( array( 'record', 'invite', 'family' ) as $kind ) {
			$this->reset_rows();
			$this->seed_kind( $kind );
			$this->db->forced_root_mutation_count = 0;

			try {
				$this->mutate_kind( $kind );
				self::fail( 'Expected a zero-row ' . $kind . ' mutation to fail closed.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'exactly once', $error->getMessage() );
			}

			self::assertTrue( $this->kind_exists( $kind ) );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			self::assertSame( array(), $this->db->audit_rows );
			if ( 'family' === $kind ) {
				self::assertArrayHasKey( 'record-dependent', $this->db->records );
				self::assertArrayHasKey( 'session-1', $this->db->sessions );
			}
		}
	}

	public function test_audit_failure_rolls_back_every_destructive_emergency_mutation(): void {
		foreach ( array( 'record', 'invite', 'family' ) as $kind ) {
			$this->reset_rows();
			$this->seed_kind( $kind );
			$this->db->fail_audit = true;

			try {
				$this->mutate_kind( $kind );
				self::fail( 'Expected the failed ' . $kind . ' audit to roll back.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
			}

			self::assertTrue( $this->kind_exists( $kind ) );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			self::assertSame( array(), $this->db->audit_rows );
			if ( 'family' === $kind ) {
				self::assertArrayHasKey( 'record-dependent', $this->db->records );
				self::assertArrayHasKey( 'session-1', $this->db->sessions );
			}
		}
	}

	public function test_successful_destructive_mutations_commit_one_matching_audit(): void {
		$actions = array(
			'record' => 'emergency.record.delete',
			'invite' => 'emergency.invite.revoke',
			'family' => 'emergency.family.delete',
		);
		foreach ( $actions as $kind => $action ) {
			$this->reset_rows();
			$this->seed_kind( $kind );
			$this->mutate_kind( $kind );

			if ( 'invite' === $kind ) {
				self::assertSame( 1, $this->db->invites['invite-1']['disabled'] );
			} else {
				self::assertFalse( $this->kind_exists( $kind ) );
			}
			if ( 'family' === $kind ) {
				self::assertArrayNotHasKey( 'record-dependent', $this->db->records );
				self::assertArrayNotHasKey( 'session-1', $this->db->sessions );
			}
			self::assertContains( 'COMMIT', $this->db->queries );
			self::assertCount( 1, $this->db->audit_rows );
			self::assertSame( $action, $this->db->audit_rows[0]['action_name'] );
		}
	}

	private function reset_rows(): void {
		$this->db->families                  = array();
		$this->db->records                   = array();
		$this->db->invites                   = array();
		$this->db->deletion_requests         = array();
		$this->db->family_members            = array();
		$this->db->sessions                  = array();
		$this->db->audit_rows                = array();
		$this->db->queries                   = array();
		$this->db->last_error                = '';
		$this->db->insert_id                 = 0;
		$this->db->fail_locked_read_table    = null;
		$this->db->fail_initial_read_table   = null;
		$this->db->forced_root_mutation_count = null;
		$this->db->fail_audit                = false;
	}

	private function seed_kind( string $kind ): string {
		if ( 'record' === $kind ) {
			$this->db->records['record-1'] = self::owned_row( 'record-1', 1 );
			return 'emergency_records';
		}
		if ( 'invite' === $kind ) {
			$this->db->invites['invite-1'] = self::invite_row( 'invite-1', 1 );
			return 'emergency_invites';
		}
		$this->db->families['family-1'] = self::owned_row( 'family-1', 1 );
		$this->db->records['record-dependent'] = array(
			'id'        => 'record-dependent',
			'family_id' => 'family-1',
			'group_id'  => 1,
		);
		$this->db->sessions['session-1'] = array(
			'id'        => 'session-1',
			'purpose'   => 'emergency',
			'target_id' => 'family-1',
		);
		$this->db->invites['invite-dependent'] = array(
			'id'         => 'invite-dependent',
			'family_id'  => 'family-1',
			'group_id'   => 1,
			'disabled'   => 0,
			'revoked_at' => null,
			'updated_at' => '2026-08-01 00:00:00',
		);
		return 'emergency_families';
	}

	private function mutate_kind( string $kind ): void {
		match ( $kind ) {
			'record' => Emergency::delete_record( 'record-1' ),
			'invite' => Emergency::revoke_invite( 'invite-1' ),
			'family' => Emergency::delete_family( 'family-1' ),
		};
	}

	private function kind_exists( string $kind ): bool {
		return match ( $kind ) {
			'record' => isset( $this->db->records['record-1'] ),
			'invite' => isset( $this->db->invites['invite-1'] ) && 0 === (int) $this->db->invites['invite-1']['disabled'],
			'family' => isset( $this->db->families['family-1'] ),
		};
	}

	/** @return array<string,mixed> */
	private static function owned_row( string $id, int $group_id ): array {
		return array(
			'id'       => $id,
			'group_id' => $group_id,
		);
	}

	/** @return array<string,mixed> */
	private static function invite_row( string $id, int $group_id ): array {
		return array(
			'id'         => $id,
			'group_id'   => $group_id,
			'disabled'   => 0,
			'revoked_at' => null,
			'updated_at' => '2026-08-01 00:00:00',
		);
	}

	/** @param list<string> $fragments */
	private function first_query_index_containing_all( array $fragments ): int {
		foreach ( $this->db->queries as $index => $query ) {
			$matches = true;
			foreach ( $fragments as $fragment ) {
				if ( ! str_contains( $query, $fragment ) ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				return $index;
			}
		}
		self::fail( 'Expected query fragments were not recorded: ' . implode( ', ', $fragments ) );
	}
}
