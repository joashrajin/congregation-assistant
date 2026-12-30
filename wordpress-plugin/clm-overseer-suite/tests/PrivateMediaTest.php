<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Private_Media;
use CLM\OverseerSuite\Public_Forms;
use PHPUnit\Framework\TestCase;

if (! function_exists('get_current_blog_id')) {
	function get_current_blog_id(): int {
		return 1;
	}
}

final class PrivateMediaTest extends TestCase {
	private string $directory;
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now'] = '2030-01-02 12:00:00';
		$this->resetQuotaLock();
		$this->directory = sys_get_temp_dir() . '/clm-private-media-' . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($this->directory, 0700));
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$this->resetQuotaLock();
		$entries = is_dir($this->directory) ? scandir($this->directory) : false;
		foreach (is_array($entries) ? $entries : array() as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}
			$path = $this->directory . '/' . $entry;
			if (is_link($path) || is_file($path)) {
				unlink($path);
			}
		}
		if (is_dir($this->directory)) {
			rmdir($this->directory);
		}
	}

	/** A host may disable fsync(); calling it then would fail every private upload. */
	public function test_media_sync_is_skipped_when_the_host_has_disabled_fsync(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Private_Media.php' );
		self::assertStringContainsString( "function_exists( 'fsync' ) && ! @fsync( \$handle )", $source );
	}

	public function test_configured_media_base_accepts_owner_only_current_user_directory(): void {
		if (! function_exists('posix_geteuid')) {
			$this->markTestSkipped('POSIX ownership checks are unavailable.');
		}
		$validate = new ReflectionMethod(Private_Media::class, 'validate_private_base_directory');

		self::assertSame(realpath($this->directory), $validate->invoke(null, $this->directory));
	}

	public function test_configured_media_base_rejects_symlink(): void {
		$link = $this->directory . '-link';
		if (! function_exists('symlink') || ! symlink($this->directory, $link)) {
			$this->markTestSkipped('Directory symlinks are unavailable.');
		}
		$validate = new ReflectionMethod(Private_Media::class, 'validate_private_base_directory');

		try {
			$validate->invoke(null, $link);
			self::fail('A symlinked private-media base was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('private-media-base-posix-required', $error->getMessage());
		} finally {
			unlink($link);
		}
	}

	public function test_configured_media_base_rejects_group_access_and_world_write(): void {
		if (! function_exists('posix_geteuid')) {
			$this->markTestSkipped('POSIX ownership checks are unavailable.');
		}
		$validate = new ReflectionMethod(Private_Media::class, 'validate_private_base_directory');

		try {
			foreach (array(0750, 0702) as $mode) {
				self::assertTrue(chmod($this->directory, $mode));
				try {
					$validate->invoke(null, $this->directory);
					self::fail('An accessible private-media base was accepted.');
				} catch (RuntimeException $error) {
					self::assertSame('private-media-base-permissions-unsafe', $error->getMessage());
				}
			}
		} finally {
			chmod($this->directory, 0700);
		}
	}

	public function test_configured_media_base_rejects_replaceable_ancestor(): void {
		if (! function_exists('posix_geteuid')) {
			$this->markTestSkipped('POSIX ownership checks are unavailable.');
		}
		$parent = sys_get_temp_dir() . '/clm-private-media-parent-' . bin2hex(random_bytes(8));
		$child = $parent . '/media';
		self::assertTrue(mkdir($parent, 0700));
		self::assertTrue(mkdir($child, 0700));
		self::assertTrue(chmod($parent, 0777));
		$validate = new ReflectionMethod(Private_Media::class, 'validate_private_base_directory');

		try {
			$validate->invoke(null, $child);
			self::fail('A private-media base below a replaceable ancestor was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('private-media-base-ancestor-replaceable', $error->getMessage());
		} finally {
			rmdir($child);
			chmod($parent, 0700);
			rmdir($parent);
		}
	}

	public function test_configured_media_base_rejects_foreign_leaf_owner_policy(): void {
		if (! function_exists('posix_geteuid')) {
			$this->markTestSkipped('POSIX ownership checks are unavailable.');
		}
		$stat = lstat($this->directory);
		self::assertIsArray($stat);
		$stat['uid'] = posix_geteuid() + 1;
		$assertComponent = new ReflectionMethod(Private_Media::class, 'assert_private_directory_component');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('private-media-base-owner-unsafe');
		$assertComponent->invoke(null, $stat, true, posix_geteuid());
	}

	public function test_media_fingerprint_survives_token_key_rotation(): void {
		$fingerprint = new ReflectionMethod(Private_Media::class, 'content_fingerprint');
		$token_key = new ReflectionProperty(Crypto::class, 'token_key');
		$original_token_key = $token_key->getValue();
		$before = $fingerprint->invoke(null, 'private media bytes');

		try {
			$token_key->setValue(null, str_repeat("\x5a", 32));
			$after = $fingerprint->invoke(null, 'private media bytes');
		} finally {
			$token_key->setValue(null, $original_token_key);
		}

		self::assertSame($before, $after);
		self::assertSame(64, strlen($before));
	}

	public function test_reconciliation_deletes_only_old_untracked_ciphertext_and_temp_files(): void {
		$retained = str_repeat('a', 48) . '.clmenc';
		$orphan = str_repeat('b', 48) . '.clmenc';
		$temp = '.' . str_repeat('c', 48) . '.tmp';
		$fresh = str_repeat('d', 48) . '.clmenc';
		$unexpected = 'operator-note.txt';
		foreach (array($retained, $orphan, $temp, $fresh, $unexpected) as $name) {
			self::assertNotFalse(file_put_contents($this->directory . '/' . $name, 'ciphertext'));
		}
		$old = time() - DAY_IN_SECONDS - 120;
		foreach (array($retained, $orphan, $temp, $unexpected) as $name) {
			self::assertTrue(touch($this->directory . '/' . $name, $old));
		}

		$reconcile = new ReflectionMethod(Private_Media::class, 'reconcile_storage_directory');
		$deleted = $reconcile->invoke(
			null,
			$this->directory,
			array($retained => true),
			100,
			time() - DAY_IN_SECONDS
		);

		self::assertSame(2, $deleted);
		self::assertFileExists($this->directory . '/' . $retained);
		self::assertFileDoesNotExist($this->directory . '/' . $orphan);
		self::assertFileDoesNotExist($this->directory . '/' . $temp);
		self::assertFileExists($this->directory . '/' . $fresh);
		self::assertFileExists($this->directory . '/' . $unexpected);
	}

	public function test_reconciliation_honours_delete_limit(): void {
		$first = str_repeat('e', 48) . '.clmenc';
		$second = str_repeat('f', 48) . '.clmenc';
		foreach (array($first, $second) as $name) {
			self::assertNotFalse(file_put_contents($this->directory . '/' . $name, 'ciphertext'));
			self::assertTrue(touch($this->directory . '/' . $name, time() - DAY_IN_SECONDS - 120));
		}

		$reconcile = new ReflectionMethod(Private_Media::class, 'reconcile_storage_directory');
		$deleted = $reconcile->invoke(null, $this->directory, array(), 1, time() - DAY_IN_SECONDS);

		self::assertSame(1, $deleted);
		$remaining = array_filter(array($first, $second), fn(string $name): bool => is_file($this->directory . '/' . $name));
		self::assertCount(1, $remaining);
	}

	public function test_storage_lock_wrapper_releases_mutex_when_operation_throws(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			/** @var list<string> */
			public array $events = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				if (str_contains($query, 'GET_LOCK')) {
					$this->events[] = 'acquire';
					return '1';
				}
				if (str_contains($query, 'RELEASE_LOCK')) {
					$this->events[] = 'release';
					return '1';
				}
				return null;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		$caught = null;
		try {
			Private_Media::with_site_storage_lock(
				static function () use ($wpdb): void {
					$wpdb->events[] = 'operation';
					throw new RuntimeException('expected-test-failure');
				}
			);
		} catch (RuntimeException $error) {
			$caught = $error;
		}

		self::assertInstanceOf(RuntimeException::class, $caught);
		self::assertSame('expected-test-failure', $caught->getMessage());
		self::assertSame(array('acquire', 'operation', 'release'), $wpdb->events);
	}

	public function test_public_media_rejects_past_or_non_invited_talks(): void {
		$available = new ReflectionMethod(Private_Media::class, 'talk_is_publicly_available');

		self::assertTrue($available->invoke(null, array('date' => '2030-01-02', 'status' => 'invited')));
		self::assertFalse($available->invoke(null, array('date' => '2030-01-01', 'status' => 'invited')));
		self::assertFalse($available->invoke(null, array('date' => '2030-01-03', 'status' => 'planned')));
		self::assertFalse($available->invoke(null, array('date' => '2030-02-31', 'status' => 'confirmed')));
	}

	public function test_pending_upload_lock_read_failure_rolls_back_without_database_or_file_mutation(): void {
		$sentinel = $this->directory . '/operator-sentinel';
		self::assertNotFalse(file_put_contents($sentinel, 'unchanged'));
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = 'stale error that must be cleared';
			public int $insertCalls = 0;
			public int $updateCalls = 0;
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
			}

			/** @return array<string,string> */
			public function get_row(string $query, string $output): array {
				unset($query, $output);
				return array('id' => 'talk-1', 'date' => '2030-01-03', 'status' => 'invited');
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($output);
				$this->queries[] = $query;
				$this->last_error = 'forced owner-row lock failure';
				return array();
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}

			public function insert(string $table, array $data): int|false {
				unset($table, $data);
				++$this->insertCalls;
				return 1;
			}

			public function update(string $table, array $data, array $where, array $format = array(), array $whereFormat = array()): int|false {
				unset($table, $data, $where, $format, $whereFormat);
				++$this->updateCalls;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$payload = $this->validPngPayload();

		try {
			Db::transaction(static function () use (&$payload): void {
				Private_Media::store_pending('talk-1', null, 'session-1', 'invite-1', $payload);
			});
			self::fail('A failed owner-row locking read was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-lock-query-failed', $error->getMessage());
		} finally {
			Private_Media::rollback_filesystem_changes();
		}

		self::assertSame(0, $wpdb->insertCalls);
		self::assertSame(0, $wpdb->updateCalls);
		self::assertContains('START TRANSACTION', $wpdb->queries);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
		self::assertTrue($this->queryListContains($wpdb->queries, 'LIMIT %d FOR UPDATE'));
		self::assertSame('unchanged', file_get_contents($sentinel));
		self::assertSame(array('.', '..', 'operator-sentinel'), scandir($this->directory));
	}

	public function test_pending_upload_quota_read_failure_rolls_back_before_database_or_file_mutation(): void {
		$sentinel = $this->directory . '/operator-sentinel';
		self::assertNotFalse(file_put_contents($sentinel, 'unchanged'));
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $insertCalls = 0;
			public int $updateCalls = 0;
			public int $rowReads = 0;
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
			}

			/** @return array<string,string> */
			public function get_row(string $query, string $output): array {
				unset($query, $output);
				++$this->rowReads;
				if (1 === $this->rowReads) {
					return array('id' => 'talk-1', 'date' => '2030-01-03', 'status' => 'invited');
				}
				$this->last_error = 'forced aggregate quota failure';
				return array('live_rows' => '0', 'live_bytes' => '0');
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($output);
				$this->queries[] = $query;
				return array();
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}

			public function insert(string $table, array $data): int|false {
				unset($table, $data);
				++$this->insertCalls;
				return 1;
			}

			public function update(string $table, array $data, array $where, array $format = array(), array $whereFormat = array()): int|false {
				unset($table, $data, $where, $format, $whereFormat);
				++$this->updateCalls;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$payload = $this->validPngPayload();

		try {
			Db::transaction(static function () use (&$payload): void {
				Private_Media::store_pending('talk-1', null, 'session-1', 'invite-1', $payload);
			});
			self::fail('A failed aggregate quota read was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-quota-unavailable', $error->getMessage());
		} finally {
			Private_Media::rollback_filesystem_changes();
		}

		self::assertSame(0, $wpdb->insertCalls);
		self::assertSame(0, $wpdb->updateCalls);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
		self::assertSame('unchanged', file_get_contents($sentinel));
		self::assertSame(array('.', '..', 'operator-sentinel'), scandir($this->directory));
	}

	public function test_activation_lock_read_failure_rolls_back_without_unlinking_or_tombstoning(): void {
		$sentinel = $this->directory . '/ciphertext-sentinel.clmenc';
		self::assertNotFalse(file_put_contents($sentinel, 'unchanged-ciphertext'));
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = 'stale error that must be cleared';
			public int $updateCalls = 0;
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($output);
				$this->queries[] = $query;
				$this->last_error = 'forced activation lock failure';
				return array();
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}

			public function update(string $table, array $data, array $where, array $format, array $whereFormat): int|false {
				unset($table, $data, $where, $format, $whereFormat);
				++$this->updateCalls;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::transaction(static function (): void {
				Private_Media::activate_for_confirmation('talk-1', null, 'session-1', 'invite-1', false);
			});
			self::fail('A failed activation locking read was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-lock-query-failed', $error->getMessage());
		}

		self::assertSame(0, $wpdb->updateCalls);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
		self::assertTrue($this->queryListContains($wpdb->queries, 'LIMIT %d FOR UPDATE'));
		self::assertSame('unchanged-ciphertext', file_get_contents($sentinel));
		self::assertSame(array('.', '..', 'ciphertext-sentinel.clmenc'), scandir($this->directory));
	}

	public function test_activation_cardinality_overflow_rolls_back_without_unlinking_or_tombstoning(): void {
		$sentinel = $this->directory . '/ciphertext-sentinel.clmenc';
		self::assertNotFalse(file_put_contents($sentinel, 'unchanged-ciphertext'));
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $updateCalls = 0;
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($output);
				$this->queries[] = $query;
				return array(array(), array(), array());
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}

			public function update(string $table, array $data, array $where, array $format, array $whereFormat): int|false {
				unset($table, $data, $where, $format, $whereFormat);
				++$this->updateCalls;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::transaction(static function (): void {
				Private_Media::activate_for_confirmation('talk-1', null, 'session-1', 'invite-1', false);
			});
			self::fail('An oversized activation lock set was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-lock-cardinality-exceeded', $error->getMessage());
		}

		self::assertSame(0, $wpdb->updateCalls);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
		self::assertSame('unchanged-ciphertext', file_get_contents($sentinel));
		self::assertSame(array('.', '..', 'ciphertext-sentinel.clmenc'), scandir($this->directory));
	}

	public function test_tombstone_aborts_when_talk_media_link_cannot_be_cleared(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return array<int,array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($query, $output);
				return array();
			}

			public function update(string $table, array $data, array $where, array $format, array $where_format): int|false {
				unset($table, $data, $where, $format, $where_format);
				return false;
			}
		};

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('talk-media-unlink-failed');
		Private_Media::tombstone_owner_in_transaction('talk-1', 'cancelled');
	}

	public function test_tombstone_media_lock_failure_rolls_back_without_clearing_the_talk_link(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $updateCalls = 0;
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_results(string $query, string $output): false {
				unset($query, $output);
				$this->last_error = 'Simulated private-media lock failure.';
				return false;
			}

			public function update(string $table, array $data, array $where, array $format, array $where_format): int|false {
				unset($table, $data, $where, $format, $where_format);
				++$this->updateCalls;
				return 1;
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Db::transaction(static function (): void {
				Private_Media::tombstone_owner_in_transaction('talk-1', 'deleted');
			});
			self::fail('A failed private-media locking read was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-lock-query-failed', $error->getMessage());
		}

		self::assertSame(0, $wpdb->updateCalls);
		self::assertContains('START TRANSACTION', $wpdb->queries);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
	}

	public function test_required_audit_failure_removes_staged_ciphertext(): void {
		$path = $this->directory . '/' . str_repeat('9', 48) . '.clmenc';
		self::assertNotFalse(file_put_contents($path, 'staged-ciphertext'));
		$queued = new ReflectionProperty(Private_Media::class, 'delete_after_rollback');
		$queued->setValue(null, array($path));
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public int $insert_id = 0;

			public function insert(string $table, array $data, array $formats = array()): int|false {
				unset($table, $data, $formats);
				return false;
			}
		};
		$required = new ReflectionMethod(Public_Forms::class, 'require_audit');

		try {
			$required->invoke(null, 'private_media.uploaded', 'private_media', 'media-1', null, array('bytes' => 17));
			self::fail('An unaudited media upload was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('required-audit-write-failed', $error->getMessage());
		} finally {
			Private_Media::rollback_filesystem_changes();
		}

		self::assertFileDoesNotExist($path);
	}

	public function test_storage_lock_wrapper_rejects_reentry_and_releases_outer_mutex(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $acquires = 0;
			public int $releases = 0;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				if (str_contains($query, 'GET_LOCK')) {
					++$this->acquires;
					return '1';
				}
				if (str_contains($query, 'RELEASE_LOCK')) {
					++$this->releases;
					return '1';
				}
				return null;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		$caught = null;
		try {
			Private_Media::with_site_storage_lock(
				static function (): void {
					Private_Media::with_site_storage_lock(static function (): void {});
				}
			);
		} catch (RuntimeException $error) {
			$caught = $error;
		}

		self::assertInstanceOf(RuntimeException::class, $caught);
		self::assertSame('media-storage-lock-reentrant', $caught->getMessage());
		self::assertSame(1, $wpdb->acquires);
		self::assertSame(1, $wpdb->releases);
	}

	public function test_storage_lock_wrapper_fails_before_operation_when_mutex_is_unavailable(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $releases = 0;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				if (str_contains($query, 'GET_LOCK')) {
					return '0';
				}
				if (str_contains($query, 'RELEASE_LOCK')) {
					++$this->releases;
				}
				return null;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$ran = false;

		try {
			Private_Media::with_site_storage_lock(
				static function () use (&$ran): void {
					$ran = true;
				}
			);
			self::fail('An unavailable mutex must abort the operation.');
		} catch (RuntimeException $error) {
			self::assertSame('media-quota-lock-unavailable', $error->getMessage());
		}

		self::assertFalse($ran);
		self::assertSame(0, $wpdb->releases);
	}

	public function test_verified_unlink_removes_ciphertext_and_is_idempotent(): void {
		$path = $this->directory . '/' . str_repeat('1', 48) . '.clmenc';
		self::assertNotFalse(file_put_contents($path, 'ciphertext'));
		$unlink = new ReflectionMethod(Private_Media::class, 'unlink_ciphertext_verified');

		$unlink->invoke(null, $path);
		self::assertFileDoesNotExist($path);
		$unlink->invoke(null, $path);
		self::assertFileDoesNotExist($path);
	}

	public function test_metadata_delete_is_bounded_and_refuses_live_rows(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $deleteQuery = '';

			public function prepare(string $query, mixed ...$args): string {
				$identifier = str_replace('`', '``', (string) ($args[0] ?? ''));
				return preg_replace('/%i/', '`' . $identifier . '`', $query, 1) ?? $query;
			}

			public function query(string $query): int|false {
				$this->deleteQuery = $query;
				return 0;
			}

			public function get_var(string $query): mixed {
				unset($query);
				return 'retained-live-row';
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$delete = new ReflectionMethod(Private_Media::class, 'hard_delete_tombstoned_metadata');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('media-metadata-delete-refused');
		try {
			$delete->invoke(null, 'media-row-id');
		} finally {
			self::assertStringContainsString("status IN ('replaced','deleted','rejected','cancelled','orphaned','purged')", $wpdb->deleteQuery);
			self::assertStringContainsString('LIMIT 1', $wpdb->deleteQuery);
		}
	}

	public function test_metadata_delete_accepts_an_already_absent_row(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';

			public function prepare(string $query, mixed ...$args): string {
				$identifier = str_replace('`', '``', (string) ($args[0] ?? ''));
				return preg_replace('/%i/', '`' . $identifier . '`', $query, 1) ?? $query;
			}

			public function query(string $query): int|false {
				unset($query);
				return 0;
			}

			public function get_var(string $query): mixed {
				unset($query);
				return '0';
			}
		};
		$delete = new ReflectionMethod(Private_Media::class, 'hard_delete_tombstoned_metadata');

		$delete->invoke(null, 'already-absent-media');
		$this->addToAssertionCount(1);
	}

	public function test_legacy_purged_row_is_deleted_without_path_decryption(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $deleteQuery = '';

			public function prepare(string $query, mixed ...$args): string {
				$identifier = str_replace('`', '``', (string) ($args[0] ?? ''));
				return preg_replace('/%i/', '`' . $identifier . '`', $query, 1) ?? $query;
			}

			public function query(string $query): int|false {
				$this->deleteQuery = $query;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$deleteRow = new ReflectionMethod(Private_Media::class, 'delete_row_file');

		$deleteRow->invoke(
			null,
			array(
				'id' => 'legacy-purged-media',
				'group_id' => null,
				'storage_ref_encrypted' => 'not-a-decryptable-envelope',
				'status' => 'purged',
			)
		);

		self::assertStringStartsWith('DELETE FROM `wp_clm_private_media`', $wpdb->deleteQuery);
	}

	public function test_authorized_uninstall_clears_metadata_after_ciphertext_is_absent(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $deleteQuery = '';

			public function prepare(string $query, mixed ...$args): string {
				$identifier = str_replace('`', '``', (string) ($args[0] ?? ''));
				return preg_replace('/%i/', '`' . $identifier . '`', $query, 1) ?? $query;
			}

			public function query(string $query): int|false {
				$this->deleteQuery = $query;
				return 3;
			}

			public function get_var(string $query): mixed {
				unset($query);
				return '0';
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$clear = new ReflectionMethod(Private_Media::class, 'clear_metadata_for_uninstall');

		$clear->invoke(null, 'wp_clm_private_media', true);

		self::assertSame('DELETE FROM `wp_clm_private_media`', $wpdb->deleteQuery);
	}

	public function test_failed_uninstall_metadata_delete_leaves_empty_root_for_retry(): void {
		$GLOBALS['wpdb'] = new class() {
			public function prepare(string $query, mixed ...$args): string {
				$identifier = str_replace('`', '``', (string) ($args[0] ?? ''));
				return preg_replace('/%i/', '`' . $identifier . '`', $query, 1) ?? $query;
			}

			public function query(string $query): int|false {
				unset($query);
				return false;
			}
		};
		$finalize = new ReflectionMethod(Private_Media::class, 'finalize_uninstall_storage');

		try {
			$finalize->invoke(null, $this->directory, 'wp_clm_private_media', true);
			self::fail('A failed metadata deletion was accepted.');
		} catch (ReflectionException $exception) {
			throw $exception;
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('metadata could not be removed', $exception->getMessage());
		}

		self::assertDirectoryExists($this->directory);
	}

	public function test_cleanup_failure_is_propagated_for_cron_health_tracking(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $insert_id = 1;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
			}

			public function query(string $query): int|false {
				return 'START TRANSACTION' === $query ? false : 1;
			}

			/** @param array<string,mixed> $data @param list<string> $formats */
			public function insert(string $table, array $data, array $formats = array()): int {
				unset($table, $data, $formats);
				return 1;
			}
		};

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('media-cleanup-failed');
		Private_Media::cleanup_orphans();
	}

	public function test_argumentless_cleanup_hook_uses_the_default_limit_under_wordpress_padding(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			/** @var list<string> */
			public array $queries = array();
			/** @var list<list<mixed>> */
			public array $preparedArgs = array();

			public function prepare(string $query, mixed ...$args): string {
				$this->preparedArgs[] = $args;
				return $query;
			}

			public function get_var(string $query): mixed {
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($query, $output);
				return array();
			}

			/** @return list<string> */
			public function get_col(string $query): array {
				unset($query);
				return array();
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['clm_test_actions'] = array();

		Private_Media::register();
		$callbacks = $GLOBALS['clm_test_actions']['clm_overseer_private_media_cleanup'][10] ?? array();
		self::assertCount(1, $callbacks);
		self::assertSame(0, $callbacks[0]['accepted_args']);

		// The bootstrap do_action() polyfill pads argument-less actions exactly as
		// WordPress does. accepted_args=0 must keep that value out of cleanup.
		do_action('clm_overseer_private_media_cleanup');

		self::assertContains('COMMIT', $wpdb->queries);
		$limits = array_values(array_filter(
			array_merge(...$wpdb->preparedArgs),
			static fn(mixed $value): bool => is_int($value)
		));
		self::assertSame(array(100, 100, 100), $limits, 'Deleted files, uploads never finished, and pieces of files not known.');
	}

	public function test_reconciliation_fails_closed_when_retained_metadata_cannot_be_read(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($query, $output);
				$this->last_error = 'forced retained-metadata failure';
				return array();
			}
		};
		$represented = new ReflectionMethod(Private_Media::class, 'represented_storage_refs');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('media-reconciliation-metadata-unavailable');
		$represented->invoke(null, 'wp_clm_private_media', $this->directory);
	}

	public function test_cleanup_attempts_every_tombstone_and_defers_only_the_failed_row(): void {
		$wpdb = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $insert_id = 1;
			public int $deleteCalls = 0;
			/** @var list<string> */
			public array $queries = array();
			private int $resultCalls = 0;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): mixed {
				$this->queries[] = $query;
				if ('SELECT DATABASE()' === $query) {
					return 'private_media_test';
				}
				return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, string $output): array {
				unset($output);
				$this->queries[] = $query;
				++$this->resultCalls;
				if (1 !== $this->resultCalls) {
					return array();
				}
				return array(
					array(
						'id' => 'failed-row',
						'group_id' => null,
						'storage_ref_encrypted' => 'legacy-marker',
						'status' => 'purged',
					),
					array(
						'id' => 'successful-row',
						'group_id' => null,
						'storage_ref_encrypted' => 'legacy-marker',
						'status' => 'purged',
					),
				);
			}

			public function query(string $query): int|false {
				$this->queries[] = $query;
				if (str_contains($query, 'DELETE FROM %i')) {
					++$this->deleteCalls;
					if (1 === $this->deleteCalls) {
						$this->last_error = 'forced row-specific delete failure';
						return false;
					}
				}
				return 1;
			}

			/** @param array<string,mixed> $data @param list<string> $formats */
			public function insert(string $table, array $data, array $formats = array()): int {
				unset($table, $data, $formats);
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Private_Media::cleanup_orphans(2);
			self::fail('A partial tombstone cleanup failure was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('media-cleanup-failed', $error->getMessage());
		}

		self::assertSame(2, $wpdb->deleteCalls);
		self::assertTrue($this->queryListContains($wpdb->queries, 'ORDER BY updated_at ASC,id ASC'));
		self::assertTrue($this->queryListContains($wpdb->queries, 'ORDER BY created_at ASC,id ASC'));
		self::assertSame(1, count(array_filter(
			$wpdb->queries,
			static fn(string $query): bool => str_contains($query, 'SET updated_at = %s')
		)));
	}

	/** @return array{fileName:string,mimeType:string,byteSize:int,contentBase64:string} */
	private function validPngPayload(): array {
		$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
		self::assertIsString($bytes);
		return array(
			'fileName' => 'evidence.png',
			'mimeType' => 'image/png',
			'byteSize' => strlen($bytes),
			'contentBase64' => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='),
		);
	}

	/** @param list<string> $queries */
	private function queryListContains(array $queries, string $needle): bool {
		foreach ($queries as $query) {
			if (str_contains($query, $needle)) {
				return true;
			}
		}
		return false;
	}

	private function resetQuotaLock(): void {
		$held = new ReflectionProperty(Private_Media::class, 'quota_lock_held');
		$held->setValue(null, false);
		$name = new ReflectionProperty(Private_Media::class, 'quota_lock_name');
		$name->setValue(null, null);
	}
}
