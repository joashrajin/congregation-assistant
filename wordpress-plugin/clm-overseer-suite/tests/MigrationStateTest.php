<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Migration_State;
use PHPUnit\Framework\TestCase;

/** Minimal settings-table database double for migration checkpoint tests. */
final class MigrationStateWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var array<string,mixed>|null */
	public ?array $row = null;
	/** @var list<string> */
	public array $queries = array();
	public int $insertCalls = 0;
	public int $updateCalls = 0;
	public bool $failRead = false;
	public bool $failInsert = false;
	public bool $failUpdate = false;

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return match ($match[0]) {
					'%i' => '`' . str_replace('`', '``', (string) $value) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace("'", "''", (string) $value) . "'",
				};
			},
			$query
		);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		if ($this->failRead) {
			$this->last_error = 'forced checkpoint read failure';
			return null;
		}
		$this->last_error = '';
		return $this->row;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($table, $formats);
		++$this->insertCalls;
		if ($this->failInsert) {
			$this->last_error = 'forced checkpoint insert failure';
			return false;
		}
		$this->last_error = '';
		$this->row = $data;
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($table, $formats, $whereFormats);
		++$this->updateCalls;
		if ($this->failUpdate || null === $this->row || 'migration.participant_group_stage.v1' !== ($where['setting_key'] ?? null)) {
			$this->last_error = 'forced checkpoint update failure';
			return false;
		}
		$this->last_error = '';
		$this->row = array_merge($this->row, $data);
		return 1;
	}
}

final class MigrationStateTest extends TestCase {
	private mixed $originalWpdb;
	private int $originalUserId;
	private MigrationStateWpdb $wpdb;
	private string $fingerprint;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUserId = (int) ($GLOBALS['clm_test_current_user_id'] ?? 0);
		$this->wpdb = new MigrationStateWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$GLOBALS['clm_test_current_user_id'] = 77;
		$this->fingerprint = hash('sha256', 'frozen-source-v1');
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
	}

	public function test_stage_stores_only_canonical_hashes_and_inspect_does_not_lock(): void {
		$status = Migration_State::stage($this->fingerprint, array(7, 2, 7), 2, array('person-b', 'person-a', 'person-a'));

		self::assertSame(array('status' => 'pending', 'pending' => 2), $status);
		self::assertSame(1, $this->wpdb->insertCalls);
		self::assertIsArray($this->wpdb->row);
		self::assertSame('migration.participant_group_stage.v1', $this->wpdb->row['setting_key']);
		self::assertSame(0, $this->wpdb->row['is_encrypted']);
		self::assertNull($this->wpdb->row['key_id']);
		self::assertSame(77, $this->wpdb->row['updated_by']);

		$encoded = (string) $this->wpdb->row['setting_value'];
		self::assertStringNotContainsString('person-a', $encoded);
		self::assertStringNotContainsString('person-b', $encoded);
		$document = $this->document();
		$expectedHashes = array(
			Crypto::token_hash('person-a', 'migration-participant-stage'),
			Crypto::token_hash('person-b', 'migration-participant-stage'),
		);
		sort($expectedHashes, SORT_STRING);
		self::assertSame(array(2, 7), $document['sourceGroups']);
		self::assertSame($expectedHashes, $document['participantHashes']);
		self::assertSame($expectedHashes, $document['pendingHashes']);
		self::assertSame(77, $document['stagedBy']);

		$this->wpdb->queries = array();
		self::assertSame(
			array('status' => 'pending', 'pending' => 2),
			Migration_State::inspect($this->fingerprint, array(2, 7), 2, array('person-a', 'person-b'))
		);
		self::assertCount(1, $this->wpdb->queries);
		self::assertStringNotContainsString('FOR UPDATE', $this->wpdb->queries[0]);
	}

	public function test_pending_stage_retry_preserves_confirmations_and_raw_lookup_is_bounded(): void {
		Migration_State::stage($this->fingerprint, array(1, 9), 1, array('p-2', 'p-1'));
		self::assertSame(1, Migration_State::confirm_participants(array('p-1', 'not-staged')));
		self::assertStringContainsString('FOR UPDATE', implode("\n", $this->wpdb->queries));
		$updates = $this->wpdb->updateCalls;

		$status = Migration_State::stage($this->fingerprint, array(9, 1), 1, array('p-1', 'p-2'));

		self::assertSame(array('status' => 'pending', 'pending' => 1), $status);
		self::assertSame($updates, $this->wpdb->updateCalls, 'An idempotent stage retry must not reset or rewrite confirmations.');
		self::assertSame(array('p-2' => true), Migration_State::pending_for_ids(array('p-1', 'p-2', 'not-staged')));
		self::assertSame(0, Migration_State::confirm_participants(array('p-1', 'not-staged')));
	}

	public function test_ready_checkpoint_completes_once_and_cannot_be_restaged(): void {
		Migration_State::stage($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'));

		try {
			Migration_State::require_ready($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'));
			self::fail('A checkpoint with pending participants must not be ready.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('pending review', $error->getMessage());
		}

		self::assertSame(2, Migration_State::confirm_participants(array('p-b', 'p-a')));
		self::assertSame(
			array('status' => 'pending', 'pending' => 0),
			Migration_State::require_ready($this->fingerprint, array(4, 2), 2, array('p-b', 'p-a'))
		);
		self::assertSame(
			array('status' => 'complete', 'pending' => 0),
			Migration_State::complete($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'))
		);
		$updates = $this->wpdb->updateCalls;
		self::assertSame(
			array('status' => 'complete', 'pending' => 0),
			Migration_State::complete($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'))
		);
		self::assertSame($updates, $this->wpdb->updateCalls, 'Completion retry should be idempotent.');
		self::assertSame(
			array('status' => 'complete', 'pending' => 0),
			Migration_State::require_ready($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'))
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('cannot be restaged');
		Migration_State::stage($this->fingerprint, array(2, 4), 2, array('p-a', 'p-b'));
	}

	public function test_missing_and_mismatched_checkpoints_fail_closed(): void {
		self::assertSame(
			array('status' => 'missing', 'pending' => 0),
			Migration_State::inspect($this->fingerprint, array(1, 3), 1, array('p-1'))
		);
		self::assertSame(array(), Migration_State::pending_for_ids(array('p-1')));
		self::assertSame(0, Migration_State::confirm_participants(array('p-1')));
		$this->assertRuntimeException(
			static fn(): array => Migration_State::require_ready(hash('sha256', 'frozen-source-v1'), array(1, 3), 1, array('p-1')),
			'missing'
		);

		Migration_State::stage($this->fingerprint, array(1, 3), 1, array('p-1'));
		$cases = array(
			array(hash('sha256', 'different-source'), array(1, 3), 1, array('p-1')),
			array($this->fingerprint, array(1, 2, 3), 1, array('p-1')),
			array($this->fingerprint, array(1, 3), 3, array('p-1')),
			array($this->fingerprint, array(1, 3), 1, array('p-1', 'p-2')),
		);
		foreach ($cases as [$fingerprint, $groups, $default, $participants]) {
			$this->assertRuntimeException(
				static fn(): array => Migration_State::inspect($fingerprint, $groups, $default, $participants),
				'does not match'
			);
		}
	}

	public function test_checkpoint_document_and_storage_shape_are_strictly_validated(): void {
		Migration_State::stage($this->fingerprint, array(1, 2), 1, array('p-1'));
		$validRow = $this->wpdb->row;
		$valid = $this->document();
		self::assertIsArray($validRow);

		$documents = array();
		$documents[] = array_merge($valid, array('unexpected' => true));
		$documents[] = array_merge($valid, array('status' => 'unknown'));
		$documents[] = array_merge($valid, array('sourceGroups' => array(2, 1)));
		$documents[] = array_merge($valid, array('pendingHashes' => array(str_repeat('a', 64))));
		$documents[] = array_merge($valid, array('status' => 'complete'));
		$documents[] = array_merge($valid, array('updatedAt' => 'not-a-time'));

		foreach ($documents as $document) {
			$this->wpdb->row = array_merge($validRow, array('setting_value' => json_encode($document, JSON_THROW_ON_ERROR)));
			$this->assertRuntimeException(
				fn(): array => Migration_State::inspect($this->fingerprint, array(1, 2), 1, array('p-1'))
			);
		}

		$this->wpdb->row = array_merge($validRow, array('setting_value' => '{'));
		$this->assertRuntimeException(
			fn(): array => Migration_State::pending_for_ids(array('p-1')),
			'not valid JSON'
		);
		$this->wpdb->row = array_merge($validRow, array('is_encrypted' => 1));
		$this->assertRuntimeException(
			fn(): array => Migration_State::pending_for_ids(array('p-1')),
			'storage format'
		);
	}

	public function test_invalid_inputs_and_unauthenticated_writes_fail_closed(): void {
		$this->assertRuntimeException(
			fn(): array => Migration_State::stage(str_repeat('A', 64), array(1), 1, array('p-1')),
			'fingerprint'
		);
		$this->assertRuntimeException(
			fn(): array => Migration_State::stage($this->fingerprint, array(2), 1, array('p-1')),
			'default group'
		);
		$this->assertRuntimeException(
			fn(): array => Migration_State::stage($this->fingerprint, array(1), 1, array(' p-1 ')),
			'identifier'
		);

		$GLOBALS['clm_test_current_user_id'] = 0;
		$this->assertRuntimeException(
			fn(): array => Migration_State::stage($this->fingerprint, array(1), 1, array('p-1')),
			'authenticated'
		);
	}

	public function test_read_and_write_failures_are_never_reported_as_success(): void {
		$this->wpdb->failRead = true;
		$this->assertRuntimeException(
			fn(): array => Migration_State::inspect($this->fingerprint, array(1), 1, array('p-1')),
			'could not be read'
		);

		$this->wpdb->failRead = false;
		$this->wpdb->failInsert = true;
		$this->assertRuntimeException(
			fn(): array => Migration_State::stage($this->fingerprint, array(1), 1, array('p-1')),
			'could not be created'
		);

		$this->wpdb->failInsert = false;
		Migration_State::stage($this->fingerprint, array(1), 1, array('p-1'));
		$this->wpdb->failUpdate = true;
		$this->assertRuntimeException(
			fn(): int => Migration_State::confirm_participants(array('p-1')),
			'could not be updated'
		);

		$this->wpdb->failUpdate = false;
		self::assertSame(1, Migration_State::confirm_participants(array('p-1')));
		$this->wpdb->failUpdate = true;
		$this->assertRuntimeException(
			fn(): array => Migration_State::complete($this->fingerprint, array(1), 1, array('p-1')),
			'could not be updated'
		);
	}

	/** @return array<string,mixed> */
	private function document(): array {
		self::assertIsArray($this->wpdb->row);
		$document = json_decode((string) $this->wpdb->row['setting_value'], true, 16, JSON_THROW_ON_ERROR);
		self::assertIsArray($document);
		return $document;
	}

	private function assertRuntimeException(callable $callback, string $message = ''): void {
		try {
			$callback();
			self::fail('Expected the migration checkpoint operation to fail closed.');
		} catch (RuntimeException $error) {
			if ('' !== $message) {
				self::assertStringContainsString($message, $error->getMessage());
			}
		}
	}
}
