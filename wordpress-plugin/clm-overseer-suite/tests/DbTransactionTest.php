<?php
/**
 * Transaction control must never hide an uncertain rollback.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Transaction_State_Uncertain;
use PHPUnit\Framework\TestCase;

/** Minimal transaction-control wpdb double. */
final class DbTransactionWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $failing_prefixes = array();
	/** @var list<string> */
	public array $throwing_prefixes = array();
	/** The open connection, which wpdb replaces without telling when it drops. */
	public ?object $dbh = null;
	public ?string $replaces_connection_at = null;
	public mixed $session_transaction_state = '1';
	public bool $fail_session_state_read = false;
	public bool $throw_session_state_read = false;

	public function prepare(string $query, mixed ...$args): string {
		foreach ($args as $argument) {
			$query = (string) preg_replace('/%[idsf]/', (string) $argument, $query, 1);
		}
		return $query;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if (null !== $this->replaces_connection_at && str_starts_with($query, $this->replaces_connection_at)) {
			$this->dbh = new stdClass();
		}
		foreach ($this->throwing_prefixes as $prefix) {
			if (str_starts_with($query, $prefix)) {
				throw new RuntimeException('forced transaction-control exception');
			}
		}
		foreach ($this->failing_prefixes as $prefix) {
			if (str_starts_with($query, $prefix)) {
				$this->last_error = 'forced transaction-control failure';
				return false;
			}
		}
		$this->last_error = '';
		return 0;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ($this->throw_session_state_read) {
			throw new RuntimeException('forced session-state exception');
		}
		if ($this->fail_session_state_read) {
			$this->last_error = 'forced session-state failure';
			return null;
		}
		$this->last_error = '';
		return $this->session_transaction_state;
	}
}

final class DbTransactionTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->original_wpdb = $GLOBALS['wpdb'];
		(new ReflectionProperty(Db::class, 'transaction_depth'))->setValue(null, 0);
		(new ReflectionProperty(Db::class, 'transaction_poison'))->setValue(null, null);
	}

	protected function tearDown(): void {
		(new ReflectionProperty(Db::class, 'transaction_depth'))->setValue(null, 0);
		(new ReflectionProperty(Db::class, 'transaction_poison'))->setValue(null, null);
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	public function test_callback_failure_with_verified_rollback_rethrows_the_original_error(): void {
		$db = new DbTransactionWpdb();
		$GLOBALS['wpdb'] = $db;
		$original = new RuntimeException('callback failed');

		try {
			Db::transaction(static function () use ($original): never {
				throw $original;
			});
			self::fail('A failed transaction unexpectedly returned.');
		} catch (RuntimeException $error) {
			self::assertSame($original, $error);
		}

		self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->queries);
	}

	/** What ran on a new connection had no transaction around it, so neither COMMIT nor ROLLBACK says what is stored. */
	public function test_replaced_connection_makes_the_transaction_uncertain(): void {
		foreach (array('write then commit' => false, 'write then failure' => true) as $label => $fails) {
			$wpdb            = new DbTransactionWpdb();
			$wpdb->dbh       = new stdClass();
			$GLOBALS['wpdb'] = $wpdb;
			$ran             = false;
			$wpdb->replaces_connection_at = 'UPDATE';
			try {
				Db::transaction(static function () use ($wpdb, $fails, &$ran): void {
					Db::after_commit(static function () use (&$ran): void {
						$ran = true;
					});
					$wpdb->query('UPDATE something');
					if ($fails) {
						throw new DomainException('refused');
					}
				});
				self::fail($label);
			} catch (Transaction_State_Uncertain $error) {
				self::assertSame($fails, $error->getPrevious() instanceof DomainException, $label);
			}
			self::assertFalse($ran, $label);
			self::assertFalse(Db::in_transaction(), $label);
		}

		// A new connection for START TRANSACTION or only for ROLLBACK leaves nothing in doubt.
		$wpdb                         = new DbTransactionWpdb();
		$wpdb->dbh                    = new stdClass();
		$wpdb->replaces_connection_at = 'START';
		$GLOBALS['wpdb']              = $wpdb;
		self::assertSame('done', Db::transaction(static fn(): string => 'done'));
		$wpdb->replaces_connection_at = 'ROLLBACK';
		$this->expectException(DomainException::class);
		Db::transaction(static function (): void {
			throw new DomainException('refused');
		});
	}

	public function test_after_commit_keeps_a_released_sibling_savepoints_callbacks_when_a_later_savepoint_rolls_back(): void {
		$db = new DbTransactionWpdb();
		$GLOBALS['wpdb'] = $db;
		$ran = array();

		Db::transaction(static function () use (&$ran): void {
			// Row A: its own savepoint, with a nested domain transaction that
			// queues a callback two levels deeper, then is released.
			Db::transaction(static function () use (&$ran): void {
				Db::transaction(static function () use (&$ran): void {
					Db::after_commit(static function () use (&$ran): void {
						$ran[] = 'row-a';
					});
				});
			});
			// Row B: a sibling savepoint that queues a callback and then fails.
			try {
				Db::transaction(static function () use (&$ran): never {
					Db::after_commit(static function () use (&$ran): void {
						$ran[] = 'row-b';
					});
					throw new RuntimeException('row failed');
				});
			} catch (RuntimeException) {
				// The importer records a row error and carries on.
			}
			Db::after_commit(static function () use (&$ran): void {
				$ran[] = 'outer';
			});
			self::assertSame(array(), $ran, 'After-commit callbacks ran before COMMIT.');
		});

		self::assertSame(array('row-a', 'outer'), $ran);
		self::assertContains('ROLLBACK TO SAVEPOINT clm_sp_1', $db->queries);
		self::assertSame('COMMIT', $db->queries[count($db->queries) - 1]);
	}

	public function test_after_commit_drops_every_callback_when_the_outer_transaction_rolls_back(): void {
		$db = new DbTransactionWpdb();
		$GLOBALS['wpdb'] = $db;
		$ran = array();

		try {
			Db::transaction(static function () use (&$ran): never {
				Db::transaction(static function () use (&$ran): void {
					Db::after_commit(static function () use (&$ran): void {
						$ran[] = 'inner';
					});
				});
				throw new RuntimeException('batch failed');
			});
		} catch (RuntimeException) {
			// Expected.
		}

		self::assertSame(array(), $ran);
		Db::transaction(static function (): void {});
		self::assertSame(array(), $ran, 'A rolled-back callback leaked into the next transaction.');
	}

	public function test_after_commit_runs_immediately_outside_a_transaction(): void {
		$GLOBALS['wpdb'] = new DbTransactionWpdb();
		$ran = false;

		Db::after_commit(static function () use (&$ran): void {
			$ran = true;
		});

		self::assertTrue($ran);
	}

	public function test_require_transaction_trusts_managed_depth_without_a_session_probe(): void {
		$db = new DbTransactionWpdb();
		$GLOBALS['wpdb'] = $db;

		Db::transaction(static function (): void {
			Db::require_transaction();
		});

		self::assertSame(array('START TRANSACTION', 'COMMIT'), $db->queries);
	}

	public function test_require_transaction_proves_an_external_transaction_with_a_unique_savepoint_pair(): void {
		$db = new DbTransactionWpdb();
		$GLOBALS['wpdb'] = $db;

		Db::require_transaction();

		self::assertCount(2, $db->queries);
		self::assertMatchesRegularExpression('/^SAVEPOINT clm_external_tx_[a-f0-9]{16}$/', $db->queries[0]);
		self::assertSame('RELEASE ' . $db->queries[0], $db->queries[1]);
	}

	public function test_require_transaction_rejects_savepoint_or_release_failures_and_exceptions(): void {
		foreach (
			array(
				array('SAVEPOINT clm_external_tx_', false),
				array('SAVEPOINT clm_external_tx_', true),
				array('RELEASE SAVEPOINT clm_external_tx_', false),
				array('RELEASE SAVEPOINT clm_external_tx_', true),
			) as [$prefix, $throws]
		) {
			$db = new DbTransactionWpdb();
			if ($throws) {
				$db->throwing_prefixes = array($prefix);
			} else {
				$db->failing_prefixes = array($prefix);
			}
			$GLOBALS['wpdb'] = $db;
			try {
				Db::require_transaction();
				self::fail('A failed external-transaction savepoint proof was accepted.');
			} catch (LogicException $error) {
				self::assertStringContainsString('could not be verified', $error->getMessage());
				self::assertSame($throws, null !== $error->getPrevious());
			}
			self::assertCount(str_starts_with($prefix, 'RELEASE') ? 2 : 1, $db->queries);
		}
	}

	public function test_failed_top_level_rollback_marks_transaction_state_uncertain(): void {
		$db = new DbTransactionWpdb();
		$db->failing_prefixes = array('ROLLBACK');
		$GLOBALS['wpdb'] = $db;
		$original = new RuntimeException('callback failed');

		try {
			Db::transaction(static function () use ($original): never {
				throw $original;
			});
			self::fail('A failed rollback was treated as safe.');
		} catch (Transaction_State_Uncertain $error) {
			self::assertSame($original, $error->getPrevious());
		}
	}

	public function test_nested_rollback_release_failure_is_uncertain_and_outer_rollback_runs(): void {
		$db = new DbTransactionWpdb();
		$db->failing_prefixes = array('RELEASE SAVEPOINT clm_sp_1');
		$GLOBALS['wpdb'] = $db;

		try {
			Db::transaction(
				static fn () => Db::transaction(
					static function (): never {
						throw new RuntimeException('nested callback failed');
					}
				)
			);
			self::fail('A failed nested rollback release was treated as safe.');
		} catch (Transaction_State_Uncertain) {
			self::assertSame(
				array(
					'START TRANSACTION',
					'SAVEPOINT clm_sp_1',
					'ROLLBACK TO SAVEPOINT clm_sp_1',
					'RELEASE SAVEPOINT clm_sp_1',
					'ROLLBACK',
				),
				$db->queries
			);
		}
	}

	public function test_commit_failure_is_uncertain_even_when_diagnostic_rollback_succeeds(): void {
		$db = new DbTransactionWpdb();
		$db->failing_prefixes = array('COMMIT');
		$GLOBALS['wpdb'] = $db;

		try {
			Db::transaction(static fn (): string => 'must-not-return');
			self::fail('A failed commit returned success.');
		} catch (Transaction_State_Uncertain $error) {
			self::assertSame('Transaction commit outcome is uncertain.', $error->getMessage());
			self::assertSame('Commit failed.', $error->getPrevious()?->getMessage());
		}

		self::assertSame(array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), $db->queries);
	}

	public function test_thrown_commit_is_uncertain_even_when_diagnostic_rollback_succeeds(): void {
		$db = new DbTransactionWpdb();
		$db->throwing_prefixes = array('COMMIT');
		$GLOBALS['wpdb'] = $db;

		try {
			Db::transaction(static fn (): string => 'must-not-return');
			self::fail('A thrown COMMIT returned success.');
		} catch (Transaction_State_Uncertain $error) {
			self::assertSame('forced transaction-control exception', $error->getPrevious()?->getMessage());
		}

		self::assertSame(array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), $db->queries);
	}

	public function test_thrown_top_level_rollback_is_normalized_and_preserves_callback_error(): void {
		$db = new DbTransactionWpdb();
		$db->throwing_prefixes = array('ROLLBACK');
		$GLOBALS['wpdb'] = $db;
		$original = new RuntimeException('callback failed');

		try {
			Db::transaction(static function () use ($original): never {
				throw $original;
			});
			self::fail('A thrown rollback escaped without uncertainty.');
		} catch (Transaction_State_Uncertain $error) {
			self::assertSame($original, $error->getPrevious());
			self::assertStringContainsString('rollback threw', $error->getMessage());
		}
	}

	public function test_thrown_nested_rollback_controls_are_normalized(): void {
		foreach (array('ROLLBACK TO SAVEPOINT', 'RELEASE SAVEPOINT') as $control) {
			$db = new DbTransactionWpdb();
			$db->throwing_prefixes = array($control);
			$GLOBALS['wpdb'] = $db;
			$original = new RuntimeException('nested callback failed');

			try {
				Db::transaction(
					static fn () => Db::transaction(
						static function () use ($original): never {
							throw $original;
						}
					)
				);
				self::fail('A thrown nested rollback control escaped without uncertainty.');
			} catch (Transaction_State_Uncertain $error) {
				self::assertSame($original, $error->getPrevious(), $control);
				self::assertStringContainsString('rollback threw', $error->getMessage(), $control);
			}
		}
	}

	public function test_caught_nested_uncertainty_poison_prevents_outer_commit(): void {
		$db = new DbTransactionWpdb();
		$db->failing_prefixes = array('RELEASE SAVEPOINT clm_sp_1');
		$GLOBALS['wpdb'] = $db;

		try {
			Db::transaction(
				static function (): string {
					try {
						Db::transaction(
							static function (): never {
								throw new RuntimeException('nested callback failed');
							}
						);
					} catch (Transaction_State_Uncertain) {
						// A caller cannot make an uncertain savepoint safe by
						// catching it and returning normally.
					}
					return 'must-not-commit';
				}
			);
			self::fail('A poisoned outer transaction was committed.');
		} catch (Transaction_State_Uncertain $error) {
			self::assertSame(
				'Nested transaction control left the transaction state uncertain.',
				$error->getMessage()
			);
			self::assertInstanceOf(Transaction_State_Uncertain::class, $error->getPrevious());
		}

		self::assertSame(
			array(
				'START TRANSACTION',
				'SAVEPOINT clm_sp_1',
				'ROLLBACK TO SAVEPOINT clm_sp_1',
				'RELEASE SAVEPOINT clm_sp_1',
				'ROLLBACK',
			),
			$db->queries
		);
		self::assertNotContains('COMMIT', $db->queries);
	}
}
