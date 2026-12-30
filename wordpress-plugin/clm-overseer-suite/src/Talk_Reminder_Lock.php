<?php
/**
 * Cross-request coordination for public-talk mutations and reminder delivery.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Serialize reminder claim and finalization state transitions with mutations of the same public talk. */
final class Talk_Reminder_Lock {
	/** Maximum time a request may wait for another talk operation. */
	private const TIMEOUT_SECONDS = 3;

	/**
	 * Request-local re-entrancy markers keyed by the deterministic lock name.
	 *
	 * @var array<string,true>
	 */
	private static array $held = array();

	/**
	 * Execute work while holding the site- and talk-specific database lock.
	 *
	 * Every caller acquires this lock before transaction or reminder-claim row
	 * locks. Mail callers hold it only during the claim and finalization state
	 * transitions and release it before SMTP I/O. That shared ordering prevents
	 * a reschedule or deletion from racing a claim or finalization transition
	 * without blocking talk mutations on external mail latency. If the lock
	 * stays busy after the mail handoff, the outcome is still stored: those
	 * updates match only the row and attempt the sender claimed.
	 *
	 * @template T
	 *
	 * @param string   $talk_id  Public-talk identifier.
	 * @param callable $callback Work performed while the lock is held.
	 * @phpstan-param callable():T $callback
	 *
	 * @return mixed Callback result.
	 * @phpstan-return T
	 * @throws \RuntimeException When the coordination lock cannot be acquired.
	 */
	public static function with( string $talk_id, callable $callback ): mixed {
		if ( '' === $talk_id ) {
			throw new \RuntimeException( 'The public-talk coordination lock is unavailable.' );
		}
		try {
			$name = self::name( $talk_id );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is chained for internal diagnostics and is never rendered.
			throw new \RuntimeException( 'The public-talk coordination lock is unavailable.', 0, $error );
		}
		if ( isset( self::$held[ $name ] ) ) {
			return $callback();
		}

		return Db::with_advisory_lock(
			$name,
			self::TIMEOUT_SECONDS,
			static function () use ( $name, $callback ): mixed {
				self::$held[ $name ] = true;
				try {
					return $callback();
				} finally {
					unset( self::$held[ $name ] );
				}
			},
			static function (): never {
				throw new \RuntimeException( 'The public-talk coordination lock is unavailable.' );
			},
			static function ( string $reason ): void {
				do_action( 'clm_overseer_internal_error', 'talk_reminder_lock_release', $reason );
			}
		);
	}

	/**
	 * Build a MySQL-compatible lock name without exposing the talk identifier.
	 *
	 * @param string $talk_id Public-talk identifier.
	 *
	 * @return string Deterministic lock name of at most 64 bytes.
	 */
	private static function name( string $talk_id ): string {
		return Db::advisory_lock_name( 'clm_talk_rem_', 48, $talk_id );
	}
}
