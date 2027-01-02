<?php
/**
 * Domain database transaction helper.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides nested transactions and normalized write failures. */
final class Db {
	/**
	 * Current nested transaction depth.
	 *
	 * @var int
	 */
	private static int $transaction_depth = 0;

	/**
	 * Uncertain nested transaction control poisons the containing transaction.
	 *
	 * @var Transaction_State_Uncertain|null
	 */
	private static ?Transaction_State_Uncertain $transaction_poison = null;

	/**
	 * Callbacks queued to run once the outermost transaction commits, in order.
	 *
	 * A savepoint remembers how many were queued when it started and, on
	 * rollback, drops only the ones queued after that mark, so callbacks from
	 * earlier sibling savepoints that were released survive.
	 *
	 * @var list<callable():void>
	 */
	private static array $after_commit_callbacks = array();

	/**
	 * Request-scoped positive cache for database table availability,
	 * keyed by wpdb instance ID and resolved table name.
	 *
	 * @var array<string,bool>
	 */
	private static array $table_exists_cache = array();

	/** Reset the request-scoped table availability cache (for tests). */
	public static function reset_table_exists_cache(): void {
		self::$table_exists_cache = array();
	}

	/**
	 * Check whether a database table exists.
	 *
	 * When caching is enabled, positive lookups are cached for the current PHP
	 * request, keyed by wpdb instance ID and table name. Missing tables and
	 * database errors are never cached.
	 *
	 * @param string $table          Fully qualified table name.
	 * @param bool   $cached         Whether to use the request-scoped positive cache.
	 * @param bool   $throw_on_error Whether to throw on database errors.
	 * @return bool Whether the table exists.
	 * @throws \RuntimeException When $throw_on_error is true and the lookup fails.
	 */
	public static function table_exists( string $table, bool $cached = true, bool $throw_on_error = false ): bool {
		global $wpdb;
		if (
			! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'get_var' )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'esc_like' )
		) {
			return false;
		}
		$cache_key = spl_object_id( $wpdb ) . ':' . $table;
		if ( $cached && isset( self::$table_exists_cache[ $cache_key ] ) ) {
			return true;
		}
		self::clear_error();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::has_error() || self::is_unavailable() ) {
			if ( $throw_on_error ) {
				throw new \RuntimeException( 'Plugin table availability could not be verified.' );
			}
			return false;
		}
		$exists = is_string( $found ) && $found === $table;
		if ( $cached && $exists ) {
			self::$table_exists_cache[ $cache_key ] = true;
		}
		return $exists;
	}

	/** Whether the current domain call stack is inside a managed transaction. */
	public static function in_transaction(): bool {
		return self::$transaction_depth > 0;
	}

	/**
	 * Queue a best-effort callback to run after the outermost transaction commits.
	 *
	 * When called outside a transaction, runs immediately. Callbacks queued inside
	 * a savepoint or outer transaction that later rolls back are discarded.
	 *
	 * @param callable(): void $callback Post-commit action.
	 */
	public static function after_commit( callable $callback ): void {
		if ( self::$transaction_depth <= 0 ) {
			try {
				$callback();
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'db_after_commit', 'failed' );
			}
			return;
		}
		self::$after_commit_callbacks[] = $callback;
	}

	/**
	 * Require the current connection to be inside a transaction.
	 *
	 * Managed domain transactions are trusted from their in-process depth. A
	 * narrow internal workflow may instead be called from an importer that owns
	 * the surrounding transaction directly. A unique savepoint followed by its
	 * release proves that portable MySQL/MariaDB transaction context without
	 * relying on a vendor-specific session variable. Either control failure is
	 * denied; this probe never starts, commits, or rolls back a transaction.
	 *
	 * @throws \LogicException When no transaction can be verified safely.
	 */
	public static function require_transaction(): void {
		global $wpdb;
		if ( self::in_transaction() ) {
			return;
		}
		try {
			$savepoint = 'clm_external_tx_' . bin2hex( random_bytes( 8 ) );
			self::clear_error();
			$saved = $wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $savepoint ) );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The database exception is chained as diagnostic state, never rendered.
			throw new \LogicException( 'An active database transaction could not be verified.', 0, $error );
		}
		if ( false === $saved || self::has_error() ) {
			throw new \LogicException( 'An active database transaction could not be verified.' );
		}
		try {
			self::clear_error();
			$released = $wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The database exception is chained as diagnostic state, never rendered.
			throw new \LogicException( 'An active database transaction could not be verified.', 0, $error );
		}
		if ( false === $released || self::has_error() ) {
			throw new \LogicException( 'An active database transaction could not be verified.' );
		}
	}

	/** Clear any stale wpdb error before a read whose empty result is valid. */
	public static function clear_error(): void {
		global $wpdb;
		$wpdb->last_error = '';
	}

	/**
	 * Whether the most recent wpdb operation reported an error.
	 *
	 * @phpstan-impure wpdb error state changes after every database operation.
	 */
	public static function has_error(): bool {
		global $wpdb;
		return '' !== trim( (string) $wpdb->last_error );
	}

	/**
	 * How many database errors WordPress has seen so far in this request.
	 *
	 * Each query clears wpdb's own error, so has_error() says nothing about the
	 * queries before the last one. WordPress also adds every error to its
	 * $EZSQL_ERROR list, shown or not. Comparing the count before and after a
	 * check that runs several queries tells whether one of them failed.
	 *
	 * @param array<int,string> $tables Count only errors of queries that name one
	 *                                  of these tables or table prefixes; an error
	 *                                  whose query is not known counts too. Empty
	 *                                  for all.
	 * @phpstan-impure The list grows with every failed query.
	 */
	public static function error_count( array $tables = array() ): int {
		$errors = $GLOBALS['EZSQL_ERROR'] ?? null;
		if ( ! is_array( $errors ) ) {
			return 0;
		}
		if ( array() === $tables ) {
			return count( $errors );
		}
		$count = 0;
		foreach ( $errors as $error ) {
			$query = is_array( $error ) && is_string( $error['query'] ?? null ) ? $error['query'] : '';
			if ( '' === trim( $query ) ) {
				++$count;
				continue;
			}
			foreach ( $tables as $table ) {
				if ( '' !== $table && str_contains( $query, $table ) ) {
					++$count;
					break;
				}
			}
		}
		return $count;
	}

	/**
	 * Whether WordPress has given up on the database for this request.
	 *
	 * After a reconnect that could not select the database, wpdb answers every
	 * query with false and sets no error, which reads as "nothing found".
	 *
	 * @phpstan-impure A reconnect can change it at any query.
	 */
	public static function is_unavailable(): bool {
		global $wpdb;
		return false === ( $wpdb->ready ?? null );
	}

	/**
	 * The open database connection, to notice that wpdb replaced it.
	 *
	 * When a connection drops, wpdb opens a new one and sends the same query
	 * again without telling. The open transaction is gone by then, and a query
	 * that had already been done is done twice. Each connection is an object of
	 * its own; see connection_was_replaced().
	 *
	 * @phpstan-impure A reconnect can change it at any query.
	 */
	public static function connection(): ?object {
		global $wpdb;
		$handle = $wpdb->dbh ?? null;
		return is_object( $handle ) ? $handle : null;
	}

	/**
	 * Whether wpdb has opened a new connection since connection() gave this one.
	 *
	 * @param object|null $before What connection() gave, null when it was not known.
	 * @phpstan-impure A reconnect can change it at any query.
	 */
	public static function connection_was_replaced( ?object $before ): bool {
		return null !== $before && self::connection() !== $before;
	}

	/**
	 * Build a bounded MySQL advisory-lock name for the selected database and site.
	 *
	 * MySQL named locks are server-wide, not database-local. Including the actual
	 * selected database in the hashed context prevents otherwise identical
	 * WordPress prefixes and blog IDs on a shared server from blocking each other.
	 *
	 * @param string $prefix        Fixed ASCII lock-name prefix, including separator.
	 * @param int    $digest_length Number of hexadecimal digest characters to append.
	 * @param string $purpose       Fixed purpose separator included only in the digest.
	 * @return string Opaque lock name of at most 64 bytes.
	 * @throws \RuntimeException When the database identity or fixed lock contract is invalid.
	 */
	public static function advisory_lock_name( string $prefix, int $digest_length, string $purpose ): string {
		global $wpdb;
		if (
			1 !== preg_match( '/\Aclm_[a-z0-9_]+_\z/', $prefix )
			|| $digest_length < 16
			|| strlen( $prefix ) + $digest_length > 64
			|| '' === $purpose
			|| strlen( $purpose ) > 64
			|| 1 !== preg_match( '//u', $purpose )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $purpose )
		) {
			throw new \RuntimeException( 'The advisory-lock contract is invalid.' );
		}

		try {
			self::clear_error();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection state is the authoritative database identity for a server-wide mutex.
			$database = $wpdb->get_var( 'SELECT DATABASE()' );
			if ( self::has_error() ) {
				throw new \RuntimeException( 'The selected database could not be read.' );
			}
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is chained for internal diagnostics and is never rendered.
			throw new \RuntimeException( 'The active database identity is unavailable.', 0, $error );
		}
		if (
			! is_string( $database )
			|| '' === $database
			|| trim( $database ) !== $database
			|| 1 !== preg_match( '//u', $database )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $database )
		) {
			throw new \RuntimeException( 'The active database identity is unavailable.' );
		}

		$context = $database
			. "\0" . (string) $wpdb->prefix
			. "\0" . (string) get_current_blog_id()
			. "\0" . $purpose;
		return $prefix . substr( hash( 'sha256', $context ), 0, $digest_length );
	}

	/**
	 * Execute a callback while holding a MySQL advisory lock.
	 *
	 * @template T
	 * @param string                                     $name               MySQL advisory lock name.
	 * @param int                                        $timeout            Maximum wait time in seconds.
	 * @param callable(): T                              $callback           Work performed while the lock is held.
	 * @param callable(?\Throwable): T                   $on_unavailable     Handler invoked when the lock cannot be acquired; may throw or return a fallback value.
	 * @param (callable(string, ?\Throwable): void)|null $on_release_failure Optional handler invoked with `'release_failed'` or `'database_error'` when releasing fails.
	 * @param bool                                       $check_db_error     Whether to clear and check wpdb error state around GET_LOCK and RELEASE_LOCK.
	 * @return T Callback or unavailable-handler result.
	 */
	public static function with_advisory_lock(
		string $name,
		int $timeout,
		callable $callback,
		callable $on_unavailable,
		?callable $on_release_failure = null,
		bool $check_db_error = false
	): mixed {
		global $wpdb;

		try {
			if ( $check_db_error ) {
				self::clear_error();
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock acquisition must hit the active database connection directly.
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) );
		} catch ( \Throwable $error ) {
			return $on_unavailable( $error );
		}
		if ( ( $check_db_error && self::has_error() ) || '1' !== (string) $acquired ) {
			return $on_unavailable( null );
		}

		try {
			return $callback();
		} finally {
			try {
				if ( $check_db_error ) {
					self::clear_error();
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock release must hit the active database connection directly.
				$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
				if ( ( $check_db_error && self::has_error() ) || '1' !== (string) $released ) {
					if ( null !== $on_release_failure ) {
						$on_release_failure( 'release_failed', null );
					}
				}
			} catch ( \Throwable $error ) {
				if ( null !== $on_release_failure ) {
					$on_release_failure( 'database_error', $error );
				}
			}
		}
	}

	/**
	 * Run a multi-query read on one unchanging view of the database, without a lock.
	 *
	 * For reads only. It is no READ ONLY transaction, because a stored text that
	 * cannot be decrypted is recorded in the audit log while it is read, and that
	 * record must stay, also when the read then fails.
	 *
	 * When already inside a managed transaction, runs the callback directly so
	 * MySQL/MariaDB does not implicitly commit the outer transaction.
	 *
	 * @template T
	 * @param callable(): T $callback The reads.
	 * @return T Callback result.
	 *
	 * @throws \RuntimeException When the snapshot transaction cannot be started or committed.
	 */
	public static function read_snapshot( callable $callback ): mixed {
		global $wpdb;
		if ( self::in_transaction() ) {
			return $callback();
		}
		self::clear_error();
		$started = $wpdb->query( 'START TRANSACTION' );
		if ( false === $started || self::has_error() ) {
			throw new \RuntimeException( 'Snapshot transaction could not be started.' );
		}
		++self::$transaction_depth;
		try {
			$result = $callback();
			--self::$transaction_depth;
			self::clear_error();
			$committed = $wpdb->query( 'COMMIT' );
			if ( false === $committed || self::has_error() ) {
				throw new \RuntimeException( 'Snapshot transaction could not be committed.' );
			}
			return $result;
		} catch ( \Throwable $error ) {
			self::$transaction_depth = 0;
			try {
				// Nothing to undo: only the record of a failed read may have been written.
				$wpdb->query( 'COMMIT' );
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'db_read_snapshot_end', 'failed' );
			}
			throw $error;
		}
	}

	/**
	 * Run work atomically, using savepoints for nested domain operations.
	 *
	 * @template T
	 * @param callable(): T $callback Transaction body.
	 * @return T Callback result.
	 *
	 * Callback failures are rethrown.
	 *
	 * @throws \RuntimeException When transaction control fails.
	 * @throws Transaction_State_Uncertain When rollback cannot be verified.
	 */
	public static function transaction( callable $callback ): mixed {
		global $wpdb;
		$level     = self::$transaction_depth;
		$savepoint = 'clm_sp_' . $level;
		$started   = 0 === $level
			? $wpdb->query( 'START TRANSACTION' )
			: $wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $savepoint ) );
		if ( false === $started ) {
			throw new \RuntimeException( 'Transaction could not be started.' );
		}
		$connection = self::connection();
		if ( 0 === $level ) {
			self::$transaction_poison     = null;
			self::$after_commit_callbacks = array();
		}
		$after_commit_mark = count( self::$after_commit_callbacks );
		++self::$transaction_depth;
		$commit_outcome_uncertain = false;
		try {
			$result = $callback();
			--self::$transaction_depth;
			if ( 0 === $level ) {
				if ( null !== self::$transaction_poison ) {
					throw new Transaction_State_Uncertain(
						'Nested transaction control left the transaction state uncertain.',
						0,
						self::$transaction_poison
					);
				}
				// Until a non-false response arrives, a transport exception or
				// failure may mean COMMIT succeeded server-side.
				$commit_outcome_uncertain = true;
				$committed                = $wpdb->query( 'COMMIT' );
				if ( false !== $committed && self::connection_was_replaced( $connection ) ) {
					// The connection was replaced on the way. The server dropped
					// the transaction with the old one, so this COMMIT had
					// nothing to store.
					$committed = false;
				}
				if ( false !== $committed ) {
					$commit_outcome_uncertain = false;
					self::$transaction_poison = null;
				}
			} else {
				$committed = $wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) );
			}
			if ( false === $committed ) {
				throw new \RuntimeException( 0 === $level ? 'Commit failed.' : 'Savepoint release failed.' );
			}
			if ( 0 === $level && array() !== self::$after_commit_callbacks ) {
				$callbacks                    = self::$after_commit_callbacks;
				self::$after_commit_callbacks = array();
				foreach ( $callbacks as $queued ) {
					try {
						$queued();
					} catch ( \Throwable ) {
						do_action( 'clm_overseer_internal_error', 'db_after_commit', 'failed' );
					}
				}
			}
			return $result;
		} catch ( \Throwable $error ) {
			self::$transaction_depth = $level;
			if ( 0 === $level ) {
				self::$after_commit_callbacks = array();
				// Asked before ROLLBACK, which can open a new connection itself;
				// that one is harmless, the server undid everything by then.
				$stored_outside = self::connection_was_replaced( $connection );
				try {
					$rolled_back = $wpdb->query( 'ROLLBACK' );
				} catch ( \Throwable $rollback_error ) {
					self::$transaction_poison = null;
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The original Throwable is chained as diagnostic state, never rendered.
					throw new Transaction_State_Uncertain( 'Transaction rollback threw an exception.', 0, $error );
				}
				self::$transaction_poison = null;
				if ( $commit_outcome_uncertain ) {
					// COMMIT may have reached the server even when wpdb reports
					// failure. A later ROLLBACK can be a successful no-op, so it
					// is diagnostic only and can never make this retry-safe.
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The original Throwable is chained as diagnostic state, never rendered.
					throw new Transaction_State_Uncertain( 'Transaction commit outcome is uncertain.', 0, $error );
				}
				if ( false === $rolled_back ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The original Throwable is chained as diagnostic state, never rendered.
					throw new Transaction_State_Uncertain( 'Transaction rollback failed.', 0, $error );
				}
				if ( $stored_outside ) {
					// What ran after the connection was replaced had no
					// transaction around it, so ROLLBACK could not undo it.
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The original Throwable is chained as diagnostic state, never rendered.
					throw new Transaction_State_Uncertain( 'The database connection was replaced during the transaction.', 0, $error );
				}
			} else {
				self::$after_commit_callbacks = array_slice( self::$after_commit_callbacks, 0, $after_commit_mark );
				$rollback_control_error       = null;
				try {
					$rolled_back = $wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $savepoint ) );
				} catch ( \Throwable $control_error ) {
					$rolled_back            = false;
					$rollback_control_error = $control_error;
				}
				try {
					$released = $wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) );
				} catch ( \Throwable $control_error ) {
					$released = false;

					$rollback_control_error ??= $control_error;
				}
				if ( false === $rolled_back || false === $released || null !== $rollback_control_error ) {
					$uncertainty = new Transaction_State_Uncertain(
						null === $rollback_control_error ?
							'Nested transaction rollback failed.' :
							'Nested transaction rollback threw an exception.',
						0,
						$error
					);

					self::$transaction_poison = $uncertainty;
					throw $uncertainty;
				}
			}
			throw $error;
		}
	}

	/**
	 * Require a WordPress database write to succeed.
	 *
	 * @param int|false $result  WordPress database result.
	 * @param string    $message Internal failure message.
	 * @throws Domain_Error When a unique slot is already occupied.
	 * @throws Database_Write_Failed For other write failures, with their cause category.
	 */
	public static function assert_write( int|false $result, string $message = 'The record could not be saved.' ): int {
		global $wpdb;
		if ( false !== $result ) {
			return $result;
		}
		if ( self::is_duplicate_error( (string) $wpdb->last_error ) ) {
			throw new Domain_Error( 'That slot is already filled.', 409, 'slot_conflict' );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This internal exception is logged as a category, never rendered as HTML.
		throw new Database_Write_Failed( $message, self::failure_category() );
	}

	/**
	 * Classify the last database failure without its text, which can quote
	 * row data (for example "Duplicate entry '<value>'").
	 *
	 * "wpdb_refused" means WordPress refused the query without sending it, for
	 * example text its charset check rejects or a value longer than its
	 * column. "mysql_<number>" is a MySQL error, such as 1205 (lock wait
	 * timeout), 1213 (deadlock) or 2006 (server gone away). Call it straight
	 * after the failing query: the next query clears wpdb's error.
	 */
	public static function failure_category(): string {
		global $wpdb;
		if ( '' === (string) ( $wpdb->last_error ?? '' ) ) {
			return 'no_error_reported';
		}
		$handle = $wpdb->dbh ?? null;
		if ( ! $handle instanceof \mysqli ) {
			return 'database_error';
		}
		$number = (int) $handle->errno;
		return 0 === $number ? 'wpdb_refused' : 'mysql_' . $number;
	}

	/**
	 * Whether the last query failed because the row was there already.
	 *
	 * The MySQL error number decides when there is one, because a server can be
	 * set to answer in another language. Call it straight after the query.
	 */
	public static function last_error_is_duplicate(): bool {
		global $wpdb;
		return 'mysql_1062' === self::failure_category()
			|| self::is_duplicate_error( (string) ( $wpdb->last_error ?? '' ) );
	}

	/**
	 * Detect a database duplicate-key error.
	 *
	 * @param string $message Database error message.
	 */
	public static function is_duplicate_error( string $message ): bool {
		return 1 === preg_match( '/duplicate|unique constraint/i', $message );
	}

	/**
	 * The ids a revision restore gives the rows it inserts again.
	 *
	 * A restore deletes the rows it replaces and inserts the saved ones. Each
	 * gets back the id it had when the revision was saved, so what refers to
	 * that row keeps finding it: a publisher's open "can't do this part" notice
	 * names its part by that id. An id that is malformed, repeated, or still
	 * used by a row the restore didn't replace gets a new one. Call it inside
	 * the restore's transaction, after the replaced rows are deleted.
	 *
	 * @param string   $table     Prefixed table name.
	 * @param string[] $saved_ids Each restored row's saved id, in insert order.
	 * @return list<string> The id to insert for each row, in the same order.
	 * @throws \RuntimeException When the table cannot be checked safely.
	 */
	public static function restored_ids( string $table, array $saved_ids ): array {
		global $wpdb;
		$candidates = array();
		foreach ( $saved_ids as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $id ) ) {
				$candidates[ strtolower( $id ) ] = $id;
			}
		}
		// Ids compare without case, as a case-insensitive column would.
		$taken = array();
		foreach ( array_chunk( array_values( $candidates ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			self::clear_error();
			$found = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
					"SELECT id FROM %i WHERE id IN ($placeholders)",
					$table,
					...$chunk
				)
			);
			if ( self::has_error() || ! is_array( $found ) ) {
				throw new \RuntimeException( 'The restored rows could not be checked safely.' );
			}
			foreach ( $found as $id ) {
				$taken[ strtolower( (string) $id ) ] = true;
			}
		}
		$out = array();
		foreach ( $saved_ids as $id ) {
			$key = is_string( $id ) ? strtolower( $id ) : '';
			if ( isset( $candidates[ $key ] ) && ! isset( $taken[ $key ] ) ) {
				$taken[ $key ] = true;
				$out[]         = $candidates[ $key ];
			} else {
				$out[] = Input::uuid();
			}
		}
		return $out;
	}
}
