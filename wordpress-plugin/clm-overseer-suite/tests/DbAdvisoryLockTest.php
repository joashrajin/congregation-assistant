<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use PHPUnit\Framework\TestCase;

final class DbAdvisoryLockWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $databaseReads = 0;
	public bool $throwOnRead = false;
	public bool $errorOnRead = false;
	public mixed $acquireResult = '1';
	public mixed $releaseResult = '1';
	public bool $throwOnAcquire = false;
	public bool $throwOnRelease = false;
	public bool $errorOnAcquire = false;
	public bool $errorOnRelease = false;
	/** @var list<string> */
	public array $events = array();
	/** @var list<array{name:string,timeout:int}> */
	public array $acquires = array();
	/** @var list<string> */
	public array $releases = array();
	/** @var list<string> */
	public array $lastErrorBeforeAcquire = array();
	/** @var list<string> */
	public array $lastErrorBeforeRelease = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	public function __construct(public mixed $database = 'congregation_a') {}

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		return $query;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			++$this->databaseReads;
			if ($this->throwOnRead) {
				throw new LogicException('forced database identity exception');
			}
			if ($this->errorOnRead) {
				$this->last_error = 'forced database identity failure';
			}
			return $this->database;
		}
		if ('SELECT GET_LOCK(%s, %d)' === $query) {
			$this->lastErrorBeforeAcquire[] = $this->last_error;
			$this->events[] = 'acquire';
			$this->acquires[] = array(
				'name' => (string) ($this->preparedArgs[0] ?? ''),
				'timeout' => (int) ($this->preparedArgs[1] ?? -1),
			);
			if ($this->throwOnAcquire) {
				throw new LogicException('forced acquire exception');
			}
			if ($this->errorOnAcquire) {
				$this->last_error = 'forced acquire wpdb error';
			}
			return $this->acquireResult;
		}
		if ('SELECT RELEASE_LOCK(%s)' === $query) {
			$this->lastErrorBeforeRelease[] = $this->last_error;
			$this->events[] = 'release';
			$this->releases[] = (string) ($this->preparedArgs[0] ?? '');
			if ($this->throwOnRelease) {
				throw new LogicException('forced release exception');
			}
			if ($this->errorOnRelease) {
				$this->last_error = 'forced release wpdb error';
			}
			return $this->releaseResult;
		}
		return null;
	}
}

final class DbAdvisoryLockTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
	}

	public function test_lock_name_separates_identical_sites_in_different_databases(): void {
		$first = new DbAdvisoryLockWpdb('congregation_alpha');
		$GLOBALS['wpdb'] = $first;
		$firstName = Db::advisory_lock_name('clm_access_', 40, 'access-provisioning');

		$second = new DbAdvisoryLockWpdb('congregation_beta');
		$GLOBALS['wpdb'] = $second;
		$secondName = Db::advisory_lock_name('clm_access_', 40, 'access-provisioning');

		self::assertNotSame($firstName, $secondName);
		self::assertStringStartsWith('clm_access_', $firstName);
		self::assertLessThanOrEqual(64, strlen($firstName));
		self::assertStringNotContainsString('congregation_alpha', $firstName);
		self::assertSame(1, $first->databaseReads);
		self::assertSame(1, $second->databaseReads);
	}

	public function test_lock_name_fails_closed_when_database_identity_is_missing_or_errored(): void {
		foreach (array(null, '', "bad\0database") as $database) {
			$GLOBALS['wpdb'] = new DbAdvisoryLockWpdb($database);
			try {
				Db::advisory_lock_name('clm_media_', 40, 'private-media-quota');
				self::fail('An invalid selected database must be rejected.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('database identity', $error->getMessage());
			}
		}

		$errored = new DbAdvisoryLockWpdb('congregation_alpha');
		$errored->last_error = 'stale error';
		$GLOBALS['wpdb'] = $errored;
		self::assertSame(
			51,
			strlen(Db::advisory_lock_name('clm_access_', 40, 'access-provisioning')),
			'A stale wpdb error must be cleared before the identity read.'
		);

		foreach (array('errorOnRead', 'throwOnRead') as $failure) {
			$failed = new DbAdvisoryLockWpdb('congregation_alpha');
			$failed->{$failure} = true;
			$GLOBALS['wpdb'] = $failed;
			try {
				Db::advisory_lock_name('clm_media_', 40, 'private-media-quota');
				self::fail('A failed database identity read must be normalized and rejected.');
			} catch (RuntimeException $error) {
				self::assertSame('The active database identity is unavailable.', $error->getMessage());
			}
		}
	}

	public function test_multibyte_database_identity_is_hashed_without_a_byte_length_restriction(): void {
		$wpdb = new DbAdvisoryLockWpdb(str_repeat('é', 64));
		$GLOBALS['wpdb'] = $wpdb;

		$name = Db::advisory_lock_name('clm_access_', 40, 'access-provisioning');

		self::assertSame(51, strlen($name));
		self::assertStringNotContainsString('é', $name);
	}

	public function test_invalid_fixed_lock_contract_is_rejected_before_database_access(): void {
		$wpdb = new DbAdvisoryLockWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::advisory_lock_name('raw-prefix-', 60, 'access-provisioning');
			self::fail('An invalid fixed lock contract must be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('lock contract', $error->getMessage());
		}
		self::assertSame(0, $wpdb->databaseReads);
	}

	public function test_with_advisory_lock_acquires_runs_callback_and_releases(): void {
		$wpdb = new DbAdvisoryLockWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$releaseFailures = array();

		$result = Db::with_advisory_lock(
			'clm_test_lock_name',
			4,
			static function () use ($wpdb): string {
				$wpdb->events[] = 'work';
				return 'done';
			},
			static function (): never {
				throw new RuntimeException('unexpected unavailable');
			},
			static function (string $reason, ?Throwable $error) use (&$releaseFailures): void {
				$releaseFailures[] = array($reason, $error);
			}
		);

		self::assertSame('done', $result);
		self::assertSame(array('acquire', 'work', 'release'), $wpdb->events);
		self::assertSame(array(array('name' => 'clm_test_lock_name', 'timeout' => 4)), $wpdb->acquires);
		self::assertSame(array('clm_test_lock_name'), $wpdb->releases);
		self::assertSame(array(), $releaseFailures);
	}

	public function test_with_advisory_lock_handles_refusal_and_acquire_exception_without_running_callback_or_release(): void {
		$wpdb = new DbAdvisoryLockWpdb();
		$wpdb->acquireResult = '0';
		$GLOBALS['wpdb'] = $wpdb;
		$ran = false;
		$receivedError = 'unset';

		$fallback = Db::with_advisory_lock(
			'clm_test_refused',
			2,
			static function () use (&$ran): string {
				$ran = true;
				return 'work';
			},
			static function (?Throwable $error) use (&$receivedError): string {
				$receivedError = $error;
				return 'locked';
			}
		);

		self::assertSame('locked', $fallback);
		self::assertFalse($ran);
		self::assertNull($receivedError);
		self::assertSame(array('acquire'), $wpdb->events);

		$throwing = new DbAdvisoryLockWpdb();
		$throwing->throwOnAcquire = true;
		$GLOBALS['wpdb'] = $throwing;
		$ran = false;

		try {
			Db::with_advisory_lock(
				'clm_test_throw',
				5,
				static function () use (&$ran): string {
					$ran = true;
					return 'work';
				},
				static function (?Throwable $error): never {
					throw new RuntimeException('lock unavailable', 0, $error);
				}
			);
			self::fail('An acquire exception must delegate to the unavailable handler.');
		} catch (RuntimeException $error) {
			self::assertSame('lock unavailable', $error->getMessage());
			self::assertInstanceOf(LogicException::class, $error->getPrevious());
			self::assertSame('forced acquire exception', $error->getPrevious()->getMessage());
		}

		self::assertFalse($ran);
		self::assertSame(array('acquire'), $throwing->events);
	}

	public function test_with_advisory_lock_propagates_callback_exception_after_releasing(): void {
		$wpdb = new DbAdvisoryLockWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::with_advisory_lock(
				'clm_test_callback_throw',
				3,
				static function () use ($wpdb): never {
					$wpdb->events[] = 'work';
					throw new LogicException('callback boom');
				},
				static function (): never {
					throw new RuntimeException('unexpected unavailable');
				}
			);
			self::fail('Callback exception must propagate.');
		} catch (LogicException $error) {
			self::assertSame('callback boom', $error->getMessage());
		}

		self::assertSame(array('acquire', 'work', 'release'), $wpdb->events);
		self::assertSame(array('clm_test_callback_throw'), $wpdb->releases);
	}

	public function test_with_advisory_lock_reports_release_failures_and_exceptions(): void {
		$wpdb = new DbAdvisoryLockWpdb();
		$wpdb->releaseResult = '0';
		$GLOBALS['wpdb'] = $wpdb;
		$reported = array();

		$value = Db::with_advisory_lock(
			'clm_test_release_zero',
			3,
			static fn (): string => 'ok',
			static function (): never {
				throw new RuntimeException('unexpected unavailable');
			},
			static function (string $reason, ?Throwable $error) use (&$reported): void {
				$reported[] = array($reason, $error);
			}
		);

		self::assertSame('ok', $value);
		self::assertCount(1, $reported);
		self::assertSame('release_failed', $reported[0][0]);
		self::assertNull($reported[0][1]);

		$throwing = new DbAdvisoryLockWpdb();
		$throwing->throwOnRelease = true;
		$GLOBALS['wpdb'] = $throwing;
		$reported = array();

		$value = Db::with_advisory_lock(
			'clm_test_release_throw',
			3,
			static fn (): string => 'ok-after-throw',
			static function (): never {
				throw new RuntimeException('unexpected unavailable');
			},
			static function (string $reason, ?Throwable $error) use (&$reported): void {
				$reported[] = array($reason, $error);
			}
		);

		self::assertSame('ok-after-throw', $value);
		self::assertCount(1, $reported);
		self::assertSame('database_error', $reported[0][0]);
		self::assertInstanceOf(LogicException::class, $reported[0][1]);
		self::assertSame('forced release exception', $reported[0][1]->getMessage());
	}

	public function test_with_advisory_lock_supports_optional_wpdb_error_checks(): void {
		$stale = new DbAdvisoryLockWpdb();
		$stale->last_error = 'stale error';
		$GLOBALS['wpdb'] = $stale;
		$reported = array();

		$result = Db::with_advisory_lock(
			'clm_test_clear_stale',
			3,
			static function () use ($stale): string {
				$stale->last_error = 'callback error';
				return 'ok';
			},
			static function (): never {
				throw new RuntimeException('unexpected unavailable');
			},
			static function (string $reason) use (&$reported): void {
				$reported[] = $reason;
			},
			true
		);

		self::assertSame('ok', $result);
		self::assertSame(array(''), $stale->lastErrorBeforeAcquire);
		self::assertSame(array(''), $stale->lastErrorBeforeRelease);
		self::assertSame(array(), $reported);

		$acquireErrored = new DbAdvisoryLockWpdb();
		$acquireErrored->errorOnAcquire = true;
		$GLOBALS['wpdb'] = $acquireErrored;
		$ran = false;

		$fallback = Db::with_advisory_lock(
			'clm_test_acquire_wpdb_error',
			3,
			static function () use (&$ran): string {
				$ran = true;
				return 'work';
			},
			static fn (): string => 'unavailable',
			null,
			true
		);

		self::assertSame('unavailable', $fallback);
		self::assertFalse($ran);
		self::assertSame(array('acquire'), $acquireErrored->events);

		$releaseErrored = new DbAdvisoryLockWpdb();
		$releaseErrored->errorOnRelease = true;
		$GLOBALS['wpdb'] = $releaseErrored;
		$reported = array();

		Db::with_advisory_lock(
			'clm_test_release_wpdb_error',
			3,
			static fn (): string => 'ok',
			static function (): never {
				throw new RuntimeException('unexpected unavailable');
			},
			static function (string $reason) use (&$reported): void {
				$reported[] = $reason;
			},
			true
		);

		self::assertSame(array('release_failed'), $reported);
	}
}
