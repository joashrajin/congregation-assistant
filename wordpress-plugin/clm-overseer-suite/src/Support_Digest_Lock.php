<?php
/**
 * Cross-request coordination for support-roster digests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Serialize digest claim and finalization state transitions with their source mutations. */
final class Support_Digest_Lock {
	/** Maximum time a request may wait for another digest operation. */
	private const TIMEOUT_SECONDS = 3;

	/**
	 * Whether this request already holds the site-specific coordination lock.
	 *
	 * @var bool
	 */
	private static bool $held = false;

	/**
	 * Execute work while holding the site-specific digest mutex.
	 *
	 * Mail callers acquire the access-provisioning lock first, then this lock,
	 * to snapshot roster data, resolve the authorized recipient, and claim
	 * notification state. Both locks are released before SMTP I/O, and only this
	 * lock is re-acquired afterward to finalize notification state. Source-data
	 * mutations acquire only this lock before opening their transaction. That
	 * order prevents deadlocks while protecting claim and finalization state
	 * transitions without blocking concurrent writes on external mail latency.
	 * If the lock stays busy after the mail handoff, the outcome is still stored:
	 * that update matches only the row and attempt the sender claimed.
	 *
	 * @template T
	 * @param callable $callback Work performed while the lock is held.
	 * @phpstan-param callable():T $callback
	 * @return mixed Callback result.
	 * @phpstan-return T
	 * @throws \RuntimeException When the coordination lock cannot be acquired.
	 */
	public static function with( callable $callback ): mixed {
		if ( self::$held ) {
			return $callback();
		}
		try {
			$name = self::name();
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'The support-digest coordination lock is unavailable.' );
		}

		return Db::with_advisory_lock(
			$name,
			self::TIMEOUT_SECONDS,
			static function () use ( $callback ): mixed {
				self::$held = true;
				try {
					// A request may have populated the read-only event cache before it
					// waited for this mutex. Drop those rows only at the outer lock
					// boundary so every authoritative transaction sees event commits
					// which completed while it was waiting, without disrupting nested
					// schedule operations that reuse the same lock.
					Domain\Support_Digests::reset_operational_week_cache();
					return $callback();
				} finally {
					self::$held = false;
				}
			},
			static function (): never {
				throw new \RuntimeException( 'The support-digest coordination lock is unavailable.' );
			},
			static function ( string $reason ): void {
				do_action( 'clm_overseer_internal_error', 'support_digest_lock_release', $reason );
			}
		);
	}

	/** Build a MySQL-compatible, site-specific lock name. */
	private static function name(): string {
		return Db::advisory_lock_name( 'clm_support_digest_', 43, 'support-digest' );
	}
}
