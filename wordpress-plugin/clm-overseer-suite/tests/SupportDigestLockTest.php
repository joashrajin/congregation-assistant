<?php

declare(strict_types=1);

use CLM\OverseerSuite\Support_Digest_Lock;
use PHPUnit\Framework\TestCase;

final class SupportDigestLockTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
	}

	public function test_lock_is_site_scoped_request_reentrant_and_released_once(): void {
		$wpdb = new SupportDigestLockWpdb('wp_', 'congregation_one');
		$GLOBALS['wpdb'] = $wpdb;

		Support_Digest_Lock::with(
			static function () use ($wpdb): void {
				$wpdb->events[] = 'outer';
				Support_Digest_Lock::with(
					static function () use ($wpdb): void {
						$wpdb->events[] = 'inner';
					}
				);
			}
		);

		self::assertSame(array('acquire', 'outer', 'inner', 'release'), $wpdb->events);
		self::assertCount(1, $wpdb->names);
		self::assertSame($wpdb->names, $wpdb->releasedNames);
		self::assertLessThanOrEqual(64, strlen($wpdb->names[0]));
		self::assertStringStartsWith('clm_support_digest_', $wpdb->names[0]);
		self::assertStringNotContainsString('congregation_one', $wpdb->names[0]);

		$other = new SupportDigestLockWpdb('wp_', 'congregation_two');
		$GLOBALS['wpdb'] = $other;
		Support_Digest_Lock::with(static function (): void {});
		self::assertNotSame($wpdb->names[0], $other->names[0]);
	}

	public function test_refused_lock_never_runs_the_callback(): void {
		$wpdb = new SupportDigestLockWpdb('wp_', 'congregation_one', false);
		$GLOBALS['wpdb'] = $wpdb;
		$ran = false;

		try {
			Support_Digest_Lock::with(static function () use (&$ran): void {
				$ran = true;
			});
			self::fail('A refused lock must throw.');
		} catch (RuntimeException) {
			self::assertFalse($ran);
		}
		self::assertSame(array('refused'), $wpdb->events);
	}

	public function test_callback_exception_still_releases_the_lock(): void {
		$wpdb = new SupportDigestLockWpdb('wp_', 'congregation_one');
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Support_Digest_Lock::with(static function (): void {
				throw new LogicException('forced');
			});
			self::fail('The callback exception must propagate.');
		} catch (LogicException $error) {
			self::assertSame('forced', $error->getMessage());
		}
		self::assertSame(array('acquire', 'release'), $wpdb->events);
	}
}

final class SupportDigestLockWpdb {
	/** @var list<string> */
	public array $events = array();
	/** @var list<string> */
	public array $names = array();
	/** @var list<string> */
	public array $releasedNames = array();
	public string $last_error = '';
	private string $preparedName = '';

	public function __construct(
		public string $prefix,
		private readonly string $database,
		private readonly bool $available = true
	) {}

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedName = (string) ($args[0] ?? '');
		return $query;
	}

	public function get_var(string $query): string {
		if ('SELECT DATABASE()' === $query) {
			return $this->database;
		}
		if (str_contains($query, 'GET_LOCK')) {
			$this->names[] = $this->preparedName;
			$this->events[] = $this->available ? 'acquire' : 'refused';
			return $this->available ? '1' : '0';
		}
		$this->releasedNames[] = $this->preparedName;
		$this->events[] = 'release';
		return '1';
	}
}
