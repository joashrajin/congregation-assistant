<?php

declare(strict_types=1);

use CLM\OverseerSuite\Abuse_Control_Store;
use PHPUnit\Framework\TestCase;

if (! function_exists('wp_cache_delete')) {
	/** Test sentinel: durable store transitions must never call an external cache. */
	function wp_cache_delete(string $key, string $group = ''): bool {
		unset($key, $group);
		++$GLOBALS['clm_test_wp_cache_delete_calls'];
		if (true === $GLOBALS['clm_test_wp_cache_delete_throw']) {
			throw new RuntimeException('forced external cache failure');
		}
		return true;
	}
}

/** Purpose-built direct-option and named-lock double for abuse-store behavior. */
final class AbuseControlStoreWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public string $database = 'clm_test';
	/** @var array<string,string> */
	public array $rows = array();
	/** @var list<array{operation:string,name:string,timeout?:int}> */
	public array $lockEvents = array();
	/** @var list<string> */
	public array $likePatterns = array();
	public bool $denyLocks = false;
	public bool $failLockRelease = false;
	public bool $failDatabase = false;
	public bool $failReads = false;
	public bool $failWrites = false;
	public bool $failDeletes = false;
	public bool $failListing = false;
	public bool $failBulkDelete = false;
	public bool $zeroAffectedWrites = false;
	public bool $zeroAffectedDeletes = false;
	/** @var array<string,list<mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*abuse-store-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			if ($this->failDatabase) {
				$this->last_error = 'forced database identity failure';
				return null;
			}
			return $this->database;
		}

		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'SELECT GET_LOCK(')) {
			$this->lockEvents[] = array(
				'operation' => 'acquire',
				'name' => (string) ($args[0] ?? ''),
				'timeout' => (int) ($args[1] ?? -1),
			);
			return $this->denyLocks ? '0' : '1';
		}
		if (str_contains($query, 'SELECT RELEASE_LOCK(')) {
			$this->lockEvents[] = array(
				'operation' => 'release',
				'name' => (string) ($args[0] ?? ''),
			);
			return $this->failLockRelease ? '0' : '1';
		}
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			if ($this->failReads) {
				$this->last_error = 'forced direct option read failure';
				return null;
			}
			return $this->rows[(string) ($args[1] ?? '')] ?? null;
		}
		return null;
	}

	/** @return list<array{option_name:string,option_value:string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		if (! str_contains($query, 'SELECT option_name, option_value FROM %i')) {
			return array();
		}
		if ($this->failListing) {
			$this->last_error = 'forced cleanup listing failure';
			return array();
		}

		$args = $this->prepared[$query] ?? array();
		$this->likePatterns[] = (string) ($args[1] ?? '');
		$now = (int) ($args[3] ?? time());
		$limit = (int) ($args[4] ?? 20);
		$rows = array();
		foreach ($this->rows as $name => $value) {
			if (
				str_starts_with($name, 'clm_overseer_abuse_timeout_')
				&& 1 === preg_match('/\A[0-9]{1,12}\z/', $value)
				&& (int) $value <= $now
			) {
				$rows[] = array('option_name' => $name, 'option_value' => $value);
			}
		}
		usort(
			$rows,
			static fn (array $left, array $right): int => strcmp($left['option_name'], $right['option_name'])
		);
		return array_slice($rows, 0, $limit);
	}

	public function query(string $query): int|false {
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			if ($this->failWrites) {
				$this->last_error = 'forced direct option write failure';
				return false;
			}
			$name = (string) ($args[1] ?? '');
			$value = (string) ($args[2] ?? '');
			$changed = ! array_key_exists($name, $this->rows) || $this->rows[$name] !== $value;
			$this->rows[$name] = $value;
			return $this->zeroAffectedWrites ? 0 : ($changed ? 1 : 0);
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name LIKE %s')) {
			$this->likePatterns[] = (string) ($args[1] ?? '');
			if ($this->failBulkDelete) {
				$this->last_error = 'forced bulk delete failure';
				return false;
			}
			$deleted = 0;
			foreach (array_keys($this->rows) as $name) {
				if (str_starts_with($name, 'clm_overseer_abuse_')) {
					unset($this->rows[$name]);
					++$deleted;
				}
			}
			return $this->zeroAffectedDeletes ? 0 : $deleted;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			if ($this->failDeletes) {
				$this->last_error = 'forced direct option delete failure';
				return false;
			}
			$name = (string) ($args[1] ?? '');
			$existed = array_key_exists($name, $this->rows);
			unset($this->rows[$name]);
			return $this->zeroAffectedDeletes ? 0 : ($existed ? 1 : 0);
		}
		return 0;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}
}

/** Durable abuse-control state and uninstall race regressions. */
final class AbuseControlStoreTest extends TestCase {
	private mixed $originalDb;
	private AbuseControlStoreWpdb $db;
	/** @var array<string,array<int,list<array{accepted_args:int,callback:callable}>>> */
	private array $originalActions;
	private mixed $originalCacheDeleteCalls;
	private mixed $originalCacheDeleteThrow;

	protected function setUp(): void {
		$this->originalDb = $GLOBALS['wpdb'];
		$this->originalActions = $GLOBALS['clm_test_actions'];
		$this->originalCacheDeleteCalls = $GLOBALS['clm_test_wp_cache_delete_calls'] ?? null;
		$this->originalCacheDeleteThrow = $GLOBALS['clm_test_wp_cache_delete_throw'] ?? null;
		$this->db = new AbuseControlStoreWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_transients'] = array();
		$GLOBALS['clm_test_wp_cache_delete_calls'] = 0;
		$GLOBALS['clm_test_wp_cache_delete_throw'] = false;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalDb;
		$GLOBALS['clm_test_actions'] = $this->originalActions;
		$GLOBALS['clm_test_wp_cache_delete_calls'] = $this->originalCacheDeleteCalls;
		$GLOBALS['clm_test_wp_cache_delete_throw'] = $this->originalCacheDeleteThrow;
	}

	public function test_direct_state_ignores_stale_transient_copies_and_uses_bounded_names(): void {
		$first = Abuse_Control_Store::reserve('test', 'source:one', 3, 900, 300, 3);
		$second = Abuse_Control_Store::reserve('test', 'source:one', 3, 900, 300, 3);
		self::assertIsString($first);
		self::assertIsString($second);
		self::assertNotSame($first, $second);

		$GLOBALS['clm_test_transients']['source:one'] = array(
			'value' => array('version' => 1, 'reservations' => array($first => time())),
			'expires_at' => time() + 900,
		);
		Abuse_Control_Store::release('test', 'source:one', $first, 3, 900, 300, 3);

		$state = $this->state('test', 'source:one');
		self::assertSame(array($second), array_keys($state['reservations']));
		$names = array_column($this->db->lockEvents, 'name');
		self::assertNotEmpty($names);
		self::assertCount(1, array_unique($names));
		self::assertLessThanOrEqual(64, strlen($names[0]));
		foreach (array_keys($this->db->rows) as $name) {
			self::assertLessThanOrEqual(191, strlen($name));
		}
	}

	public function test_database_identity_separates_store_locks_and_bucket_names(): void {
		self::assertIsString(Abuse_Control_Store::reserve('test', 'same-key', 2, 900, 300, 3));
		$firstState = $this->optionName('test', 'same-key', 'state');
		$firstLock = $this->firstAcquiredLock();

		$this->db->database = 'clm_other';
		self::assertIsString(Abuse_Control_Store::reserve('test', 'same-key', 2, 900, 300, 3));
		$secondState = $this->optionName('test', 'same-key', 'state');
		$acquired = array_values(array_filter(
			$this->db->lockEvents,
			static fn (array $event): bool => 'acquire' === $event['operation']
		));
		$secondLock = $acquired[array_key_last($acquired)]['name'];

		self::assertNotSame($firstState, $secondState);
		self::assertNotSame($firstLock, $secondLock);
		self::assertArrayHasKey($firstState, $this->db->rows);
		self::assertArrayHasKey($secondState, $this->db->rows);
	}

	public function test_zero_affected_rows_are_success_for_idempotent_direct_crud(): void {
		$this->db->zeroAffectedWrites = true;
		$this->db->zeroAffectedDeletes = true;
		$reservation = Abuse_Control_Store::reserve('test', 'zero-result', 1, 900, 300, 3);
		self::assertIsString($reservation);
		self::assertCount(1, $this->state('test', 'zero-result')['reservations']);

		Abuse_Control_Store::release('test', 'zero-result', $reservation, 1, 900, 300, 3);
		self::assertArrayNotHasKey($this->optionName('test', 'zero-result', 'state'), $this->db->rows);
		self::assertArrayNotHasKey($this->optionName('test', 'zero-result', 'timeout'), $this->db->rows);
	}

	public function test_state_writes_and_barrier_activation_never_touch_throwing_external_cache(): void {
		$GLOBALS['clm_test_wp_cache_delete_throw'] = true;
		$reservation = Abuse_Control_Store::reserve('test', 'cache-independent', 2, 900, 300, 3);
		self::assertIsString($reservation);
		self::assertCount(1, $this->state('test', 'cache-independent')['reservations']);

		Abuse_Control_Store::purge_all();
		self::assertSame(array('clm_overseer_uninstall_barrier' => '1'), $this->db->rows);
		Abuse_Control_Store::activate();
		self::assertSame(array(), $this->db->rows);
		self::assertSame(0, $GLOBALS['clm_test_wp_cache_delete_calls']);
	}

	public function test_malformed_state_and_direct_database_errors_fail_closed(): void {
		self::assertIsString(Abuse_Control_Store::reserve('test', 'malformed', 2, 900, 300, 3));
		$this->db->rows[$this->optionName('test', 'malformed', 'state')] = '{';
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'malformed', 2, 900, 300, 3)
		);

		$this->db->failReads = true;
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'read-error', 2, 900, 300, 3)
		);
		$this->db->failReads = false;
		$this->db->failWrites = true;
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'write-error', 2, 900, 300, 3)
		);
		$this->db->failWrites = false;
		$this->db->failDatabase = true;
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'database-error', 2, 900, 300, 3)
		);
	}

	public function test_lock_timeout_fails_closed_and_throwing_observer_cannot_escape_release_cleanup(): void {
		$this->db->denyLocks = true;
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'lock-error', 2, 900, 300, 3)
		);
		self::assertSame(array(), $this->db->rows);

		$this->db->denyLocks = false;
		$this->db->failLockRelease = true;
		add_action(
			'clm_overseer_internal_error',
			static function (): void {
				throw new RuntimeException('observer failure');
			},
			10,
			3
		);
		self::assertIsString(Abuse_Control_Store::reserve('test', 'release-observer', 2, 900, 300, 3));
		self::assertCount(1, $this->state('test', 'release-observer')['reservations']);
	}

	public function test_cleanup_is_bounded_repairs_live_timeouts_and_escapes_prefixes(): void {
		for ($index = 0; $index < 5; ++$index) {
			$digest = str_pad(dechex($index + 1), 52, '0', STR_PAD_LEFT);
			$this->seedState($digest, time() - 120, time() - 60);
		}
		$liveDigest = str_repeat('f', 52);
		$liveExpiry = time() + 600;
		$this->seedState($liveDigest, time(), $liveExpiry, time() - 1);
		$lookalike = 'clmXoverseerXabuseXtimeout_' . str_repeat('a', 52);
		$this->db->rows[$lookalike] = (string) (time() - 1);

		Abuse_Control_Store::purge_expired(2);
		self::assertCount(4, $this->stateNames(), 'Only two of five expired authoritative rows may be removed in one bounded pass.');
		self::assertArrayHasKey('clm_overseer_abuse_state_' . $liveDigest, $this->db->rows);

		Abuse_Control_Store::purge_expired(10);
		self::assertSame(array('clm_overseer_abuse_state_' . $liveDigest), $this->stateNames());
		self::assertSame((string) $liveExpiry, $this->db->rows['clm_overseer_abuse_timeout_' . $liveDigest]);
		self::assertArrayHasKey($lookalike, $this->db->rows);
		self::assertContains('clm\\_overseer\\_abuse\\_timeout\\_%', $this->db->likePatterns);

		Abuse_Control_Store::purge_all();
		self::assertArrayHasKey($lookalike, $this->db->rows, 'Escaped bulk cleanup must not delete wildcard lookalikes.');
		self::assertArrayHasKey('clm_overseer_uninstall_barrier', $this->db->rows);
		self::assertContains('clm\\_overseer\\_abuse\\_%', $this->db->likePatterns);
	}

	public function test_uninstall_barrier_blocks_write_after_purge_until_successful_reactivation(): void {
		$reservation = Abuse_Control_Store::reserve('test', 'interleaving', 2, 900, 300, 3);
		self::assertIsString($reservation);
		Abuse_Control_Store::purge_all();

		self::assertSame(array('clm_overseer_uninstall_barrier' => '1'), $this->db->rows);
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'interleaving', 2, 900, 300, 3)
		);
		$this->assertRuntimeFailure(
			static function () use ($reservation): void {
				Abuse_Control_Store::release('test', 'interleaving', $reservation, 2, 900, 300, 3);
			}
		);
		self::assertSame(array('clm_overseer_uninstall_barrier' => '1'), $this->db->rows);

		Abuse_Control_Store::activate();
		self::assertArrayNotHasKey('clm_overseer_uninstall_barrier', $this->db->rows);
		self::assertIsString(Abuse_Control_Store::reserve('test', 'interleaving', 2, 900, 300, 3));
		self::assertCount(1, $this->state('test', 'interleaving')['reservations']);
	}

	public function test_failed_purge_leaves_barrier_set_and_retryable(): void {
		self::assertIsString(Abuse_Control_Store::reserve('test', 'purge-failure', 2, 900, 300, 3));
		$this->db->failBulkDelete = true;
		$this->assertRuntimeFailure(
			static function (): void {
				Abuse_Control_Store::purge_all();
			}
		);
		self::assertSame('1', $this->db->rows['clm_overseer_uninstall_barrier'] ?? null);

		$this->db->failBulkDelete = false;
		$this->assertRuntimeFailure(
			static fn (): string|false => Abuse_Control_Store::reserve('test', 'purge-failure', 2, 900, 300, 3)
		);
		Abuse_Control_Store::purge_all();
		self::assertSame(array('clm_overseer_uninstall_barrier' => '1'), $this->db->rows);
	}

	public function test_counted_reservations_report_active_slots_and_share_the_plain_bucket(): void {
		$first = Abuse_Control_Store::reserve_counted('test', 'counted', 3, 900, 300, 3);
		self::assertIsArray($first);
		self::assertSame(1, $first['active']);
		self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $first['reservation']);

		self::assertIsString(Abuse_Control_Store::reserve('test', 'counted', 3, 900, 300, 3));
		$third = Abuse_Control_Store::reserve_counted('test', 'counted', 3, 900, 300, 3);
		self::assertIsArray($third);
		self::assertSame(3, $third['active']);
		self::assertFalse(Abuse_Control_Store::reserve_counted('test', 'counted', 3, 900, 300, 3));

		Abuse_Control_Store::release('test', 'counted', $first['reservation'], 3, 900, 300, 3);
		$again = Abuse_Control_Store::reserve_counted('test', 'counted', 3, 900, 300, 3);
		self::assertIsArray($again);
		self::assertSame(3, $again['active']);
		self::assertCount(3, $this->state('test', 'counted')['reservations']);
	}

	public function test_active_count_reads_without_locking_writing_or_reserving(): void {
		self::assertSame(0, Abuse_Control_Store::active_count('test', 'peek', 3, 900, 300));
		self::assertSame(array(), $this->db->rows, 'Counting an empty bucket must not create it.');

		self::assertIsString(Abuse_Control_Store::reserve('test', 'peek', 3, 900, 300, 3));
		self::assertIsString(Abuse_Control_Store::reserve('test', 'peek', 3, 900, 300, 3));
		$rows = $this->db->rows;
		$locks = count($this->db->lockEvents);
		for ($read = 0; $read < 5; ++$read) {
			self::assertSame(2, Abuse_Control_Store::active_count('test', 'peek', 3, 900, 300));
		}
		self::assertSame($rows, $this->db->rows);
		self::assertCount($locks, $this->db->lockEvents, 'Counting must not take the store lock.');
		$third = Abuse_Control_Store::reserve_counted('test', 'peek', 3, 900, 300, 3);
		self::assertIsArray($third);
		self::assertSame(3, $third['active'], 'Counting must not have reserved a slot.');

		// Expired reservations are not counted, and the read leaves cleanup to
		// the locked writers.
		$digest = (new ReflectionMethod(Abuse_Control_Store::class, 'digest'))->invoke(null, 'test', 'expired-peek');
		self::assertIsString($digest);
		$this->seedState($digest, time() - 1000, time() - 100);
		$expiredRows = $this->db->rows;
		self::assertSame(0, Abuse_Control_Store::active_count('test', 'expired-peek', 3, 900, 300));
		self::assertSame($expiredRows, $this->db->rows);

		$this->db->rows[$this->optionName('test', 'peek', 'state')] = '{';
		$this->assertRuntimeFailure(
			static fn (): int => Abuse_Control_Store::active_count('test', 'peek', 3, 900, 300)
		);
		$this->db->failReads = true;
		$this->assertRuntimeFailure(
			static fn (): int => Abuse_Control_Store::active_count('test', 'read-error', 3, 900, 300)
		);
	}

	/** @return array{version:int,expiresAt:int,reservations:array<string,int>} */
	private function state(string $scope, string $key): array {
		$raw = $this->db->rows[$this->optionName($scope, $key, 'state')] ?? null;
		self::assertIsString($raw);
		$state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		self::assertIsArray($state);
		return $state;
	}

	private function optionName(string $scope, string $key, string $kind): string {
		$digest = (new ReflectionMethod(Abuse_Control_Store::class, 'digest'))->invoke(null, $scope, $key);
		self::assertIsString($digest);
		return 'clm_overseer_abuse_' . $kind . '_' . $digest;
	}

	private function firstAcquiredLock(): string {
		foreach ($this->db->lockEvents as $event) {
			if ('acquire' === $event['operation']) {
				return $event['name'];
			}
		}
		self::fail('No store lock was acquired.');
	}

	private function seedState(string $digest, int $timestamp, int $expiry, ?int $timeout = null): void {
		$reservation = substr($digest, 0, 32);
		$this->db->rows['clm_overseer_abuse_state_' . $digest] = (string) json_encode(
			array(
				'version' => 1,
				'expiresAt' => $expiry,
				'reservations' => array($reservation => $timestamp),
			),
			JSON_THROW_ON_ERROR
		);
		$this->db->rows['clm_overseer_abuse_timeout_' . $digest] = (string) ($timeout ?? $expiry);
	}

	/** @return list<string> */
	private function stateNames(): array {
		$names = array_values(array_filter(
			array_keys($this->db->rows),
			static fn (string $name): bool => str_starts_with($name, 'clm_overseer_abuse_state_')
		));
		sort($names);
		return $names;
	}

	private function assertRuntimeFailure(callable $callback): void {
		try {
			$callback();
			self::fail('Expected the abuse-control operation to fail closed.');
		} catch (RuntimeException) {
			self::assertTrue(true);
		}
	}
}
