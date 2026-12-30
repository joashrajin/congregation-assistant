<?php

declare(strict_types=1);

use CLM\OverseerSuite\Talk_Reminder_Lock;
use PHPUnit\Framework\TestCase;

final class TalkReminderLockTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$held = new ReflectionProperty(Talk_Reminder_Lock::class, 'held');
		$held->setValue(null, array());
	}

	public function test_same_talk_on_separate_databases_uses_distinct_opaque_bounded_locks(): void {
		$first = new TalkReminderLockWpdb('congregation_alpha');
		$GLOBALS['wpdb'] = $first;
		Talk_Reminder_Lock::with('talk-cloned', static function (): void {});

		$second = new TalkReminderLockWpdb('congregation_beta');
		$GLOBALS['wpdb'] = $second;
		Talk_Reminder_Lock::with('talk-cloned', static function (): void {});

		self::assertCount(1, $first->acquiredNames);
		self::assertCount(1, $second->acquiredNames);
		self::assertNotSame($first->acquiredNames[0], $second->acquiredNames[0]);
		foreach (array($first, $second) as $database) {
			$name = $database->acquiredNames[0];
			self::assertStringStartsWith('clm_talk_rem_', $name);
			self::assertLessThanOrEqual(64, strlen($name));
			self::assertStringNotContainsString('talk-cloned', $name);
			self::assertStringNotContainsString($database->database, $name);
			self::assertSame(array($name), $database->releasedNames);
		}
	}

	public function test_missing_database_identity_fails_before_lock_or_work(): void {
		$database = new TalkReminderLockWpdb(null);
		$GLOBALS['wpdb'] = $database;
		$worked = false;

		try {
			Talk_Reminder_Lock::with(
				'talk-cloned',
				static function () use (&$worked): void {
					$worked = true;
				}
			);
			self::fail('An unverifiable database identity must stop talk-lock work.');
		} catch (RuntimeException $error) {
			self::assertSame('The public-talk coordination lock is unavailable.', $error->getMessage());
		}

		self::assertFalse($worked);
		self::assertSame(array(), $database->acquiredNames);
		self::assertSame(array(), $database->releasedNames);
	}
}

final class TalkReminderLockWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $acquiredNames = array();
	/** @var list<string> */
	public array $releasedNames = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	public function __construct(public mixed $database) {}

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		return $query;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return $this->database;
		}
		if (str_contains($query, 'GET_LOCK(')) {
			$this->acquiredNames[] = (string) ($this->preparedArgs[0] ?? '');
			return '1';
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			$this->releasedNames[] = (string) ($this->preparedArgs[0] ?? '');
			return '1';
		}
		return null;
	}
}
